<?php
namespace Modules\Crm\Services;
use Core\{Audit, DB, Notify, ValidationException, Validator};

/** Client create / edit shared by the web form (ClientController) and the MCP tools: validation, tags, account team (journey entry + notifications), audit. */
final class Clients {
  /** Active users who may be account managers: manager / super admin roles or anyone holding crm.clients.manage. */
  public static function managerCandidates(): array {
    return DB::pairs("SELECT u.id, u.name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.status='active' AND (r.slug='manager' OR ".\Core\Gate::holdsSql().') ORDER BY u.name', ['crm.clients.manage']); }

  /** Validated [client columns, tag names, manager ids] from form input ($in['tags'] comma separated, $in['managers'] user ids). */
  public static function input(array $u, array $in): array {
    $d = Validator::make($in, ['name' => 'required|max:150', 'company' => 'nullable|max:190', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|phone', 'whatsapp' => 'nullable|phone', 'website' => 'nullable|max:255', 'industry' => 'nullable|max:120',
      'address' => 'nullable|max:1000', 'city' => 'nullable|max:100', 'state' => 'nullable|max:100', 'country' => 'nullable|max:100', 'postal_code' => 'nullable|max:20', 'tax_id' => 'nullable|max:60', 'status' => 'required|in:lead,active,on_hold,inactive',
      'source' => 'nullable|max:100', 'notes' => 'nullable|max:5000', 'currency' => 'nullable|regex:/^[A-Za-z]{3}$/'], ['tax_id' => 'Tax ID', 'whatsapp' => 'WhatsApp']);
    if ($d['website']) {
      if (!preg_match('#^https?://#i', $d['website'])) { $d['website'] = 'https://'.$d['website']; }
      if (!filter_var($d['website'], FILTER_VALIDATE_URL)) { throw new ValidationException(['website' => 'Website must be a valid URL.']); } }
    if ($d['currency']) { $d['currency'] = strtoupper($d['currency']); }
    $tags = [];
    foreach (explode(',', is_string($in['tags'] ?? null) ? trim($in['tags']) : '') as $t) {
      $t = trim(preg_replace('/\s+/', ' ', $t));
      if ($t === '') { continue; }
      if (mb_strlen($t) > 60) { throw new ValidationException(['tags' => 'Tags may not exceed 60 characters each.']); }
      $tags[mb_strtolower($t)] = $t; }
    if (count($tags) > 15) { throw new ValidationException(['tags' => 'Use at most 15 tags.']); }
    $allowed = array_map('intval', array_keys(self::managerCandidates()));
    $mgrs = array_values(array_intersect(array_unique(array_map('intval', is_array($in['managers'] ?? null) ? $in['managers'] : [])), $allowed));
    // A user who only sees assigned clients must stay assigned, otherwise they would lose access to what they just saved.
    if (!ClientAccess::unrestricted($u) && !in_array((int) $u['id'], $mgrs, true)) { $mgrs[] = (int) $u['id']; }
    return [$d, array_values($tags), $mgrs]; }

  /** Create a client as $u; returns its id. */
  public static function create(array $u, array $in): int {
    [$d, $tags, $mgrs] = self::input($u, $in);
    $uid = (int) $u['id']; $now = date('Y-m-d H:i:s');
    $id = DB::transaction(static function () use ($d, $tags, $mgrs, $uid, $now) {
      $id = DB::insert('clients', $d + ['created_by' => $uid, 'created_at' => $now, 'updated_at' => $now]);
      self::syncTags($id, $tags);
      self::syncManagers($id, $mgrs, [], $uid);
      return $id; });
    ClientAccess::flush();
    Audit::log('crm.client.create', 'client', $id, ['name' => $d['name']]);
    return $id; }

  /** Update client $old (a visible row) as $u. Returns the changed column names. */
  public static function update(array $u, array $old, array $in): array {
    [$d, $tags, $mgrs] = self::input($u, $in);
    $id = (int) $old['id']; $uid = (int) $u['id'];
    $before = array_map('intval', DB::column('SELECT user_id FROM client_managers WHERE client_id=?', [$id]));
    DB::transaction(static function () use ($id, $d, $tags, $mgrs, $before, $uid) {
      DB::update('clients', $d + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
      self::syncTags($id, $tags);
      self::syncManagers($id, $mgrs, $before, $uid); });
    ClientAccess::flush();
    $changed = array_keys(array_diff_assoc(array_map('strval', $d), array_map('strval', array_intersect_key($old, $d))));
    Audit::log('crm.client.update', 'client', $id, ['changed' => $changed]);
    return $changed; }

  /** Set only the account team of a visible client, as $u. False when it was that already. */
  public static function setTeam(array $u, int $id, array $mgrs): bool {
    $before = array_map('intval', DB::column('SELECT user_id FROM client_managers WHERE client_id=?', [$id])); $mgrs = array_values(array_unique(array_map('intval', $mgrs)));
    if (!array_diff($mgrs, $before) && !array_diff($before, $mgrs)) { return false; }
    DB::transaction(static fn () => self::syncManagers($id, $mgrs, $before, (int) $u['id']));
    ClientAccess::flush();
    Audit::log('crm.client.update', 'client', $id, ['changed' => ['account_team']]);
    return true; }

  /** Another client with the same company name or e-mail (case-insensitive), or null. */
  public static function duplicate(?string $company, ?string $email, int $except = 0): ?array {
    $w = []; $p = [$except];
    if (($company = trim((string) $company)) !== '') { $w[] = 'company=?'; $p[] = $company; }
    if (($email = trim((string) $email)) !== '') { $w[] = 'email=?'; $p[] = strtolower($email); }
    return $w ? DB::first('SELECT id, name, company, email FROM clients WHERE id<>? AND ('.implode(' OR ', $w).') ORDER BY id LIMIT 1', $p) : null; }

  private static function syncTags(int $id, array $names): void {
    DB::delete('client_tags', 'client_id=?', [$id]);
    if (!$names) { return; }
    $colors = ['lav', 'mint', 'lemon', 'peach', 'sky', 'pink'];
    foreach ($names as $n) { DB::query('INSERT IGNORE INTO tags (name, color) VALUES (?,?)', [$n, $colors[crc32(mb_strtolower($n)) % 6]]); }
    $tagIds = DB::column('SELECT id FROM tags WHERE name IN '.DB::in($names), $names);
    DB::insertMany('client_tags', array_map(static fn ($t) => ['client_id' => $id, 'tag_id' => (int) $t], array_unique($tagIds))); }

  private static function syncManagers(int $id, array $new, array $before, int $by): void {
    DB::delete('client_managers', 'client_id=?', [$id]);
    DB::insertMany('client_managers', array_map(static fn ($u) => ['client_id' => $id, 'user_id' => $u], $new));
    $added = array_values(array_diff($new, $before));
    $removed = array_values(array_diff($before, $new));
    if (!$added && !$removed) { return; }
    $names = DB::pairs('SELECT id, name FROM users WHERE id IN '.DB::in([...$added, ...$removed]), [...$added, ...$removed]);
    $client = DB::value("SELECT COALESCE(NULLIF(company,''), name) FROM clients WHERE id=?", [$id]);
    $parts = [];
    if ($added) { $parts[] = 'Assigned: '.implode(', ', array_map(static fn ($u) => $names[$u] ?? '#'.$u, $added)); }
    if ($removed) { $parts[] = 'Unassigned: '.implode(', ', array_map(static fn ($u) => $names[$u] ?? '#'.$u, $removed)); }
    $now = date('Y-m-d H:i:s');
    DB::insert('client_activities', ['client_id' => $id, 'type' => 'assignment', 'title' => 'Account team updated', 'body' => implode("\n", $parts), 'is_internal' => 1, 'occurred_at' => $now, 'user_id' => $by, 'created_at' => $now]);
    foreach ($added as $u) { if ($u !== $by) { Notify::user($u, 'You were assigned to '.$client, 'You are now an account manager for this client.', '/clients/'.$id, false, 'briefcase'); } } } }
