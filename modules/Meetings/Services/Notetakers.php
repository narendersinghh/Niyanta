<?php
namespace Modules\Meetings\Services;
use Core\{Audit, Crypto, DB, Notify, Settings, ValidationException};

/**
 * Meeting note-taker connections (Fireflies, Fathom, tl;dv): every team member connects their own accounts under Meetings › Connections
 * (several per provider; keys stored encrypted in meeting_connections), plus an optional company-wide key per provider in Settings › Meeting notes.
 * One cron job syncs every active connection: a per-provider minimum interval, back-off on 429 / 5xx / network errors / rejected keys,
 * and external ids ("fathom:<recording id>") so a meeting is imported once. Arrivals go through MeetingService::ingest like every other source,
 * owned by the connection's owner (company keys: no owner, so meetings managers sort them).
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
  public static function companyKey(string $p): ?string { $k = (string) Settings::get('meetings.'.$p.'_key', ''); return $k !== '' ? $k : null; }
  public static function companyState(string $p): array { return Settings::json('meetings.'.$p.'_company_state'); }

  /** The user's connections of every provider (no keys). */
  public static function forUser(int $uid): array { return DB::all('SELECT id, user_id, provider, label, last_sync_at, last_status, state, backoff_until, fail_count, created_at FROM meeting_connections WHERE user_id=? ORDER BY provider, id', [$uid]); }

  /** One of the user's own connections (with the encrypted key) or null. */
  public static function own(int $id, int $uid): ?array { return DB::first('SELECT * FROM meeting_connections WHERE id=? AND user_id=?', [$id, $uid]); }

  /** The user's first key for a provider. */
  public static function userKey(int $uid, string $p): ?string { $enc = DB::value('SELECT api_key_enc FROM meeting_connections WHERE user_id=? AND provider=? ORDER BY id LIMIT 1', [$uid, $p]); return $enc ? Crypto::decrypt((string) $enc) : null; }

  /** Add an account, or update the one with the same key (its state is reset). Returns the connection id. */
  public static function save(int $uid, string $p, string $key, ?string $label = null): int {
    $h = self::hash($p, $key); $now = date('Y-m-d H:i:s'); $label = $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 190) : null;
    $rows = DB::all('SELECT id, api_key_enc, key_hash FROM meeting_connections WHERE user_id=? AND provider=?', [$uid, $p]);
    $reset = ['api_key_enc' => Crypto::encrypt($key), 'key_hash' => $h, 'last_status' => null, 'state' => null, 'backoff_until' => null, 'fail_count' => 0, 'updated_at' => $now] + ($label ? ['label' => $label] : []);
    foreach ($rows as $r) { if ($r['key_hash'] === $h || ($r['key_hash'] === null && Crypto::decrypt((string) $r['api_key_enc']) === $key)) { DB::update('meeting_connections', $reset, 'id=?', [$r['id']]); return (int) $r['id']; } }
    if (count($rows) >= self::MAX_PER_USER) { throw new ValidationException(['api_key_'.$p => 'You can connect up to '.self::MAX_PER_USER.' '.self::label($p).' accounts. Disconnect one first.']); }
    return DB::insert('meeting_connections', $reset + ['user_id' => $uid, 'provider' => $p, 'label' => $label, 'created_at' => $now]); }

  /** Admin overview: people and accounts per provider, failing accounts, newest sync. */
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

  /** Cron: every connection of active users (all providers, or one), then the company keys. Stops after RUN_SECONDS; the rest run next time. */
  public static function syncAll(bool $force = false, ?string $only = null): string {
    $t0 = microtime(true); $out = []; $left = 0; self::$users = [];
    $p = $only ? [$only] : array_keys(self::PROVIDERS);
    $rows = DB::all("SELECT c.* FROM meeting_connections c JOIN users u ON u.id=c.user_id WHERE u.status='active' AND c.provider IN (".implode(',', array_fill(0, count($p), '?')).') ORDER BY c.last_sync_at IS NOT NULL, c.last_sync_at, c.id', $p);
    if ($ids = array_values(array_unique(array_map('intval', array_column($rows, 'user_id'))))) {
      foreach (DB::all('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id IN ('.implode(',', array_fill(0, count($ids), '?')).')', $ids) as $u) { self::$users[(int) $u['id']] = $u; } }
    foreach ($rows as $c) {
      if (microtime(true) - $t0 > self::RUN_SECONDS) { $left++; continue; }
      try { $out[] = self::sync($c['provider'], $c, $force); }
      catch (\Throwable $e) { $out[] = self::label($c['provider']).' user '.$c['user_id'].': failed ('.mb_substr($e->getMessage(), 0, 120).')'; error_log('Meetings note-taker sync failed: '.$e); } }
    foreach ($p as $k) {
      if (!isset(self::PROVIDERS[$k]) || !self::companyKey($k)) { continue; }
      if (microtime(true) - $t0 > self::RUN_SECONDS) { $left++; continue; }
      try { $out[] = self::sync($k, null, $force); }
      catch (\Throwable $e) { $out[] = self::label($k).' company key: failed ('.mb_substr($e->getMessage(), 0, 120).')'; error_log('Meetings note-taker sync failed: '.$e); } }
    if ($left) { $out[] = "$left left for the next run"; }
    return $out ? implode('; ', $out) : 'no note-taker connections'; }

  /**
   * Sync one connection (a meeting_connections row, or null for the provider's company key). Respects the minimum interval (unless forced) and any back-off.
   * Returns "<Provider> user <id>: <status>" (the status is also stored on the connection).
   */
  public static function sync(string $p, ?array $c, bool $force = false, ?array $user = null): string {
    $cls = self::cls($p) ?? throw new \InvalidArgumentException('Unknown note-taker '.$p);
    $m = $cls::meta();
    $state = $c ?? self::companyState($p);
    $who = $m['label'].' '.($c ? 'user '.$c['user_id'] : 'company key');
    if (!empty($state['backoff_until']) && strtotime($state['backoff_until']) > time()) { return "$who: ".match ($state['state'] ?? null) { 'auth' => 'waiting: the API key was rejected', 'server', 'network', 'error' => 'waiting after an error', default => 'waiting after rate limit' }; }
    if (!$force && !empty($state['last_sync_at']) && strtotime($state['last_sync_at']) > time() - $m['interval'] * 60 + 30) { return "$who: synced recently"; }
    $key = $c ? Crypto::decrypt((string) $c['api_key_enc']) : self::companyKey($p);
    if (!$key) { return "$who: no key"; }
    $owner = $c ? (int) $c['user_id'] : null;
    if ($owner && !$user) { $user = self::$users[$owner] ??= DB::first('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$owner]); }
    $since = $state['synced_until'] ?? $state['last_sync_at'] ?? null;
    $new = 0; $dup = 0; $logs = 0; $done = 0; $more = false; $until = date('Y-m-d H:i:s');
    try {
      $items = $cls::since($key, $since ? date('Y-m-d H:i:s', strtotime($since) - 86400) : date('Y-m-d H:i:s', strtotime('-14 days')));
      $ids = array_values(array_unique(array_filter(array_column($items, 'id'))));
      $known = $ids ? array_flip(DB::column('SELECT external_id FROM meeting_transcripts WHERE external_id IN ('.implode(',', array_fill(0, count($ids), '?')).')', $ids)) : [];
      foreach ($items as $it) {
        if (empty($it['id'])) { continue; }
        if (isset($known[$it['id']])) { $dup++; continue; }
        if ($done >= $m['max']) { $more = true; $until = $it['at'] ?: $until; break; }
        $done++; $known[$it['id']] = true;
        $doc = $cls::doc($key, $it);
        if (!$doc || (trim((string) $doc['text']) === '' && trim((string) $doc['summary']) === '')) { continue; }
        $r = MeetingService::ingest($doc, ['source' => $p, 'owner_id' => $owner, 'user' => $user, 'auto' => true]);
        $r['duplicate'] ? $dup++ : $new++; $logs += (int) $r['created_log']; }
      $status = 'OK, '.$new.' new'.($dup ? ", $dup already here" : '').($logs ? ", $logs logged" : '').($more ? ', more next run' : '');
      self::state($p, $c, ['last_sync_at' => date('Y-m-d H:i:s'), 'synced_until' => $until, 'last_status' => $status, 'state' => 'ok', 'backoff_until' => null, 'fail_count' => 0]);
      return "$who: $status"; }
    catch (NotetakerError $e) {
      $fails = (int) ($state['fail_count'] ?? 0) + 1;
      $mins = match ($e->kind) { 'rate' => $m['backoff'], 'auth' => self::AUTH_BACKOFF, default => min(self::AUTH_BACKOFF, 15 * 2 ** min(5, $fails - 1)) };
      self::state($p, $c, ['last_status' => mb_substr($e->getMessage(), 0, 250), 'state' => $e->kind === 'missing' ? 'error' : $e->kind, 'backoff_until' => date('Y-m-d H:i:s', time() + $mins * 60), 'fail_count' => min(255, $fails)]);
      if ($e->kind === 'auth' && $c) {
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

  private static function state(string $p, ?array $c, array $set): void {
    if ($c) { DB::update('meeting_connections', $set + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$c['id']]); return; }
    Settings::set('meetings.'.$p.'_company_state', array_filter($set + self::companyState($p), static fn ($v) => $v !== null)); } }
