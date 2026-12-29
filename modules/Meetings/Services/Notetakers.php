<?php
namespace Modules\Meetings\Services;
use Core\{Audit, Crypto, DB, ErrorLog, Notify, ValidationException};

/**
 * Meeting note-taker connections (Fireflies, Fathom, tl;dv): every team member connects their own accounts under Meetings › Connections
 * (several per provider; keys stored encrypted in meeting_connections). There is no company-wide key: a migration moved the old ones to a Super Admin's connections.
 * One cron job syncs every active connection: a per-provider minimum interval, back-off on 429 / 5xx / network errors / rejected keys,
 * and external ids ("fathom:<recording id>") so a meeting is imported once. Arrivals go through MeetingService::ingest like every other source,
 * owned by the connection's owner.
 */
final class Notetakers {
  public const PROVIDERS = ['fireflies' => Fireflies::class, 'fathom' => Fathom::class, 'tldv' => Tldv::class];
  public const MAX_PER_USER = 5;
  public const AUTH_BACKOFF = 360;
  public const RUN_SECONDS = 100;
  private static array $users = [];

  /** @return class-string<Notetaker>|null */
  public static function cls(string $p): ?string { return self::PROVIDERS[$p] ?? null; }
  public static function meta(string $p): array { return (self::PROVIDERS[$p])::meta(); }
  public static function all(): array { $o = []; foreach (self::PROVIDERS as $k => $c) { $o[$k] = $c::meta(); } return $o; }
  public static function label(string $p): string { return isset(self::PROVIDERS[$p]) ? self::meta($p)['label'] : $p; }

  public static function hash(string $p, string $key): string { return bin2hex(Crypto::sign('meetings.notetaker', $p.':'.$key)); }

  /** The user's connections of every provider (no keys). */
  public static function forUser(int $uid): array { return DB::all('SELECT id, user_id, provider, label, last_sync_at, last_status, state, backoff_until, fail_count, created_at FROM meeting_connections WHERE user_id=? ORDER BY provider, id', [$uid]); }

  /** One of the user's own connections (with the encrypted key) or null. */
  public static function own(int $id, int $uid): ?array { return DB::first('SELECT * FROM meeting_connections WHERE id=? AND user_id=?', [$id, $uid]); }

  /** The user's first key for a provider. */
  public static function userKey(int $uid, string $p): ?string { $enc = DB::value('SELECT api_key_enc FROM meeting_connections WHERE user_id=? AND provider=? ORDER BY id LIMIT 1', [$uid, $p]); return $enc ? Crypto::decrypt((string) $enc) : null; }

  /** Add an account, or update the one with the same key (its state is reset); a new key for an account whose key was rejected replaces the old key. Returns the connection id. */
  public static function save(int $uid, string $p, string $key, ?string $label = null, int $replace = 0): int {
    $h = self::hash($p, $key); $now = date('Y-m-d H:i:s'); $label = $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 190) : null;
    $rows = DB::all('SELECT id, label, state, api_key_enc, key_hash FROM meeting_connections WHERE user_id=? AND provider=? ORDER BY id', [$uid, $p]);
    $reset = ['api_key_enc' => Crypto::encrypt($key), 'key_hash' => $h, 'last_status' => null, 'state' => null, 'backoff_until' => null, 'fail_count' => 0, 'updated_at' => $now] + ($label ? ['label' => $label] : []);
    foreach ($rows as $r) { if ($r['key_hash'] === $h || ($r['key_hash'] === null && Crypto::decrypt((string) $r['api_key_enc']) === $key)) { DB::update('meeting_connections', $reset, 'id=?', [$r['id']]); return (int) $r['id']; } }
    foreach ($rows as $r) { if ((int) $r['id'] === $replace || (!$replace && $r['state'] === 'auth' && (!$r['label'] || !$label || $r['label'] === $label))) { DB::update('meeting_connections', $reset, 'id=?', [$r['id']]); return (int) $r['id']; } }
    if (count($rows) >= self::MAX_PER_USER) { throw new ValidationException(['api_key' => 'You can connect up to '.self::MAX_PER_USER.' '.self::label($p).' accounts. Disconnect one first.']); }
    return DB::insert('meeting_connections', $reset + ['user_id' => $uid, 'provider' => $p, 'label' => $label, 'created_at' => $now]); }

  /** A connection saved before keys had a hash gets it now; false when it turns out to be the same key as another connection of that person (the extra one is removed). */
  private static function claim(array $c): bool {
    if ($c['key_hash'] !== null || !($key = Crypto::decrypt((string) $c['api_key_enc']))) { return true; }
    $h = self::hash($c['provider'], $key);
    if (DB::value('SELECT id FROM meeting_connections WHERE user_id=? AND provider=? AND key_hash=? AND id<>?', [$c['user_id'], $c['provider'], $h, $c['id']])) { DB::delete('meeting_connections', 'id=?', [$c['id']]); return false; }
    DB::update('meeting_connections', ['key_hash' => $h], 'id=?', [$c['id']]);
    return true; }

  /** Overview for meetings managers: people and accounts per provider, failing accounts, newest sync. */
  public static function stats(): array {
    $o = [];
    foreach (DB::all("SELECT provider, COUNT(DISTINCT user_id) AS people, COUNT(*) AS accounts, COALESCE(SUM(state IN ('auth','error','server','network')),0) AS failing, MAX(last_sync_at) AS last_sync FROM meeting_connections GROUP BY provider") as $r) { $o[$r['provider']] = $r; }
    return $o; }

  /** HTTP result to JSON, or NotetakerError (rate / auth / server / missing / error). */
  public static function check(string $label, array $r): array {
    $c = (int) ($r['code'] ?? 0); $j = $r['json'] ?? null;
    if ($c === 429) { throw new NotetakerError("$label is rate limiting requests. Niyanta waits and tries again later.", 'rate'); }
    if ($c === 401 || $c === 403) { throw new NotetakerError("$label rejected the API key. Check it under Meetings › Connections.", 'auth'); }
    if ($c >= 500) { throw new NotetakerError("$label is temporarily unavailable (HTTP $c). Niyanta tries again later.", 'server'); }
    if ($c >= 400 || !is_array($j)) {
      $m = is_array($j) ? ($j['message'] ?? $j['error'] ?? $j['detail'] ?? '') : '';
      throw new NotetakerError("$label returned an error".(is_string($m) && $m !== '' ? ': '.mb_substr($m, 0, 160) : ' (HTTP '.$c.')').'.', $c === 404 ? 'missing' : 'error'); }
    return $j; }

  /** [speaker|null, text] pairs to transcript text, consecutive lines of one speaker merged. */
  public static function lines(array $pairs): string {
    $out = [];
    foreach ($pairs as [$who, $text]) {
      $who = trim((string) $who) ?: null; $text = trim((string) $text);
      if ($text === '') { continue; }
      $n = count($out);
      if ($n && $out[$n - 1][0] === $who) { $out[$n - 1][1] .= ' '.$text; } else { $out[] = [$who, $text]; } }
    return implode("\n", array_map(static fn ($l) => ($l[0] !== null ? $l[0].': ' : '').$l[1], $out)); }

  /** Items sorted oldest first (unknown dates first). */
  public static function oldestFirst(array $items): array { usort($items, static fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at'])); return $items; }

  /** Cron: every connection of active users (all providers, or one). Stops after RUN_SECONDS; the rest run next time. */
  public static function syncAll(bool $force = false, ?string $only = null): string {
    $t0 = microtime(true); $out = []; $left = 0; self::$users = [];
    $p = $only ? [$only] : array_keys(self::PROVIDERS);
    $rows = DB::all("SELECT c.* FROM meeting_connections c JOIN users u ON u.id=c.user_id WHERE u.status='active' AND c.provider IN (".implode(',', array_fill(0, count($p), '?')).') ORDER BY c.last_sync_at IS NOT NULL, c.last_sync_at, c.id', $p);
    if ($ids = array_values(array_unique(array_map('intval', array_column($rows, 'user_id'))))) {
      foreach (DB::all('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id IN ('.implode(',', array_fill(0, count($ids), '?')).')', $ids) as $u) { self::$users[(int) $u['id']] = $u; } }
    foreach ($rows as $c) {
      if (microtime(true) - $t0 > self::RUN_SECONDS) { $left++; continue; }
      try { if (self::claim($c)) { $out[] = self::sync($c['provider'], $c, $force); } }
      catch (\Throwable $e) { $out[] = self::label($c['provider']).' user '.$c['user_id'].': failed ('.mb_substr($e->getMessage(), 0, 120).')'; error_log('Meetings note-taker sync failed: '.$e); } }
    if ($left) { $out[] = "$left left for the next run"; }
    return $out ? implode('; ', $out) : 'no note-taker connections'; }

  /**
   * Sync one connection (a meeting_connections row). Respects the minimum interval (unless forced) and any back-off.
   * Returns "<Provider> user <id>: <status>" (the status is also stored on the connection).
   */
  public static function sync(string $p, array $c, bool $force = false, ?array $user = null): string {
    $cls = self::cls($p) ?? throw new \InvalidArgumentException('Unknown note-taker '.$p);
    $m = $cls::meta();
    $who = $m['label'].' user '.$c['user_id'];
    if (!empty($c['backoff_until']) && strtotime($c['backoff_until']) > time()) { return "$who: ".match ($c['state'] ?? null) { 'auth' => 'waiting: the API key was rejected', 'server', 'network', 'error' => 'waiting after an error', default => 'waiting after rate limit' }; }
    if (!$force && !empty($c['last_sync_at']) && strtotime($c['last_sync_at']) > time() - $m['interval'] * 60 + 30) { return "$who: synced recently"; }
    $key = Crypto::decrypt((string) $c['api_key_enc']);
    if (!$key) { return "$who: no key"; }
    $owner = (int) $c['user_id'];
    if (!$user) { $user = self::$users[$owner] ??= DB::first('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$owner]); }
    $since = $c['synced_until'] ?? $c['last_sync_at'] ?? null;
    $new = 0; $dup = 0; $logs = 0; $done = 0; $more = false; $until = date('Y-m-d H:i:s');
    try {
      $items = $cls::since($key, $since ? date('Y-m-d H:i:s', strtotime($since) - 86400) : date('Y-m-d H:i:s', strtotime('-14 days')));
      $ids = array_values(array_unique(array_filter(array_column($items, 'id'))));
      $known = Same::known($ids);
      Same::copies(array_values(array_unique(array_filter($known))), $owner, $p); /* recorded by several members: each keeps access to the one record */
      foreach ($items as $it) {
        if (empty($it['id'])) { continue; }
        if (isset($known[$it['id']])) { $dup++; continue; }
        if ($done >= $m['max']) { $more = true; $until = $it['at'] ?: $until; break; }
        $done++; $known[$it['id']] = true;
        /* one recording that cannot be read must not hold up the later ones */
        try {
          $doc = $cls::doc($key, $it);
          if (!$doc || (trim((string) $doc['text']) === '' && trim((string) $doc['summary']) === '')) { continue; }
          $r = MeetingService::ingest($doc, ['source' => $p, 'owner_id' => $owner, 'user' => $user, 'auto' => true]); }
        catch (\InvalidArgumentException) { continue; } /* nothing in it, or deleted in Niyanta */
        catch (\Throwable $e) { if ($e instanceof NotetakerError || DB::transient($e)) { throw $e; } ErrorLog::exception($e); continue; }
        $r['duplicate'] ? $dup++ : $new++; $logs += (int) $r['created_log']; }
      $status = 'OK, '.$new.' new'.($dup ? ", $dup already here" : '').($logs ? ", $logs logged" : '').($more ? ', more next run' : '');
      self::state($c, ['last_sync_at' => date('Y-m-d H:i:s'), 'synced_until' => $until, 'last_status' => $status, 'state' => 'ok', 'backoff_until' => null, 'fail_count' => 0]);
      return "$who: $status"; }
    catch (NotetakerError $e) {
      $fails = (int) ($c['fail_count'] ?? 0) + 1;
      $mins = match ($e->kind) { 'rate' => $m['backoff'], 'auth' => self::AUTH_BACKOFF, default => min(self::AUTH_BACKOFF, 15 * 2 ** min(5, $fails - 1)) };
      self::state($c, ['last_status' => mb_substr($e->getMessage(), 0, 250), 'state' => $e->kind === 'missing' ? 'error' : $e->kind, 'backoff_until' => date('Y-m-d H:i:s', time() + $mins * 60), 'fail_count' => min(255, $fails)]);
      if ($e->kind === 'auth') {
        Audit::log('meetings.'.$p.'.auth_failed', 'user', (int) $c['user_id'], [], null);
        if (($c['state'] ?? null) !== 'auth') { Notify::user((int) $c['user_id'], $m['label'].' stopped syncing', $m['label'].' rejected your API key. Paste a new key under Meetings › Connections.', '/meetings?tab=connections', false, 'alert'); } }
      return "$who: ".$e->getMessage(); } }

  /** Check a stored connection's key now; updates its label and state. Returns [ok, message]. */
  public static function test(array $c): array {
    $cls = self::cls($c['provider']); $m = $cls::meta();
    try {
      $acct = $cls::test((string) Crypto::decrypt((string) $c['api_key_enc']));
      DB::update('meeting_connections', ['state' => 'ok', 'backoff_until' => null, 'fail_count' => 0, 'updated_at' => date('Y-m-d H:i:s')] + ($acct !== '' && !$c['label'] ? ['label' => mb_substr($acct, 0, 190)] : []), 'id=?', [$c['id']]);
      return [true, $m['label'].' connection works'.($acct !== '' ? ' ('.$acct.')' : '').'.']; }
    catch (NotetakerError $e) {
      if ($e->kind === 'auth') { DB::update('meeting_connections', ['state' => 'auth', 'last_status' => mb_substr($e->getMessage(), 0, 250), 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$c['id']]); }
      return [$e->kind === 'rate', $e->getMessage()]; } }

  private static function state(array $c, array $set): void { DB::update('meeting_connections', $set + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$c['id']]); } }
