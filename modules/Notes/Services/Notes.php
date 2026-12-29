<?php
namespace Modules\Notes\Services;
use Core\{Auth, DB, Gate, Notify, View};
use Modules\Crm\Services\ClientAccess;
use Modules\Projects\Services\ProjectAccess as PA;

/**
 * Personal notes, reading side: who may open a note, the list, the editor's data, dashboard and search hooks.
 * Strictly private: only the owner and the people it is shared with. There is no role or Super Admin bypass anywhere in this module,
 * and notes stay out of the AI assistant, MCP and (title or text) the activity log.
 */
final class Notes {
  public const COLORS = ['' => 'No colour', 'lemon' => 'Yellow', 'mint' => 'Green', 'sky' => 'Blue', 'lav' => 'Purple', 'pink' => 'Pink', 'peach' => 'Coral'];
  public const VIEWS = ['all' => ['All', 'file-text'], 'pinned' => ['Pinned', 'pin'], 'with_me' => ['Shared with me', 'users'], 'by_me' => ['Shared by me', 'send'], 'archived' => ['Archived', 'package'], 'trash' => ['Trash', 'trash']];
  public const PER = 40;
  public const TRASH_DAYS = 30;

  /** Sprite icon, plus two only used here (drawn inline, so the shared sprite stays untouched). */
  public static function icon(string $name, string $class = 'sm'): string {
    $own = ['pin' => '<path d="M9 3h6l-1 6 4 4v2H6v-2l4-4z"/><path d="M12 15v6"/>', 'note-plus' => '<path d="M20 11V5a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h6"/><path d="M8 8h8M8 12h4M17.5 14.5v7M14 18h7"/>'];
    return isset($own[$name]) ? '<svg class="ic '.e($class).'" viewBox="0 0 24 24" aria-hidden="true">'.$own[$name].'</svg>' : icon($name, $class); }

  /* ---------- access ---------- */

  /** The note when $uid owns it or it is shared with them (a trashed note only for its owner), else null. mine, can_edit and share_* say what they may do. */
  public static function get(int $uid, int $id): ?array {
    $n = DB::first('SELECT n.*, u.name AS owner_name, u.avatar AS owner_avatar, u.status AS owner_status, e.name AS editor_name, s.id AS share_id, s.can_edit AS share_edit, s.message AS share_message, s.pinned AS share_pinned, s.seen_rev AS share_seen, p.name AS project_name, c.name AS client_name
      FROM notes n JOIN users u ON u.id=n.user_id LEFT JOIN note_shares s ON s.note_id=n.id AND s.user_id=? LEFT JOIN users e ON e.id=n.edited_by LEFT JOIN projects p ON p.id=n.project_id LEFT JOIN clients c ON c.id=n.client_id WHERE n.id=?', [$uid, $id]);
    if (!$n) { return null; }
    $n['mine'] = (int) $n['user_id'] === $uid;
    if (!$n['mine'] && (!$n['share_id'] || $n['state'] === 'trash')) { return null; }
    $n['can_edit'] = $n['state'] !== 'trash' && ($n['mine'] || (int) $n['share_edit'] === 1);
    return $n; }

  /** File access hook (images in a note): like the note itself, also for Super Admins ('file_private' in the manifest). Never deletable through /files. */
  public static function fileAccess(array $user, int $noteId, array $file, string $mode = 'view'): bool { return $mode !== 'delete' && Gate::allows('notes.use', $user) && self::get((int) $user['id'], $noteId) !== null; }

  /** People a note can be shared with: active, may use notes (through any of their roles), not $uid. */
  public static function people(int $uid): array {
    return DB::all("SELECT u.id, u.name, u.avatar, u.designation FROM users u JOIN roles r ON r.id=u.role_id WHERE u.status='active' AND u.id<>? AND ".Gate::holdsSql().' ORDER BY u.name', [$uid, 'notes.use']); }

  /** Condition + params on a joined project/client column for records $u may see. */
  private static function linkScope(array $u, string $what): array {
    if ($what === 'project') { return feature_on('projects') ? PA::scope($u, 'p.id') : ['1=0', []]; }
    return feature_on('clients') ? ClientAccess::where($u, 'c.id') : ['1=0', []]; }

  public static function canLink(array $u, string $what, int $id): bool {
    return $what === 'project' ? feature_on('projects') && PA::canSee($u, $id) : feature_on('clients') && ClientAccess::canSee($u, $id); }

  /** Is the linked record of a joined row visible to $u? No query: the join already proved it exists. */
  private static function linkVisible(array $u, string $what, int $id): bool {
    if (!feature_on($what.'s')) { return false; }
    $ids = $what === 'project' ? PA::visibleProjectIds($u) : ClientAccess::visibleClientIds($u);
    return $ids === null || in_array($id, $ids, true); }

  /** Projects and clients the person may link a note to: [[id, name], ...]. */
  public static function linkOptions(array $u): array {
    [$pw, $pp] = self::linkScope($u, 'project'); [$cw, $cp] = self::linkScope($u, 'client');
    $list = static fn (array $rows): array => array_map(static fn ($r) => [(int) $r['id'], $r['name']], $rows);
    return ['projects' => $pw === '1=0' ? [] : $list(DB::all("SELECT p.id, p.name FROM projects p WHERE $pw ORDER BY p.name", $pp)), 'clients' => $cw === '1=0' ? [] : $list(DB::all("SELECT c.id, c.name FROM clients c WHERE $cw ORDER BY c.name", $cp))]; }

  /* ---------- list ---------- */

  /** Ids of a view as a derived table: [sql, params]. Uses idx_notes_list and idx_note_share_user; the note bodies are never read here. */
  private static function source(int $uid, string $view, bool $searching): array {
    $shared = "SELECT s0.note_id AS id FROM note_shares s0 JOIN notes n1 ON n1.id=s0.note_id WHERE s0.user_id=? AND n1.state<>'trash'";
    return match ($view) {
      'pinned' => ["SELECT n0.id FROM notes n0 WHERE n0.user_id=? AND n0.state='active' AND n0.pinned=1 UNION ALL $shared AND s0.pinned=1", [$uid, $uid]],
      'with_me' => [$shared, [$uid]],
      'by_me' => ["SELECT n0.id FROM notes n0 WHERE n0.user_id=? AND n0.state<>'trash' AND EXISTS (SELECT 1 FROM note_shares s1 WHERE s1.note_id=n0.id)", [$uid]],
      'archived', 'trash' => ['SELECT n0.id FROM notes n0 WHERE n0.user_id=? AND n0.state=?', [$uid, $view]],
      default => ['SELECT n0.id FROM notes n0 WHERE n0.user_id=? AND n0.state'.($searching ? "<>'trash'" : "='active'")." UNION ALL $shared", [$uid, $uid]] }; }

  /** Rows of the list, newest edit first (pinned on top), without bodies. $o: view, folder (id, -1 = in no folder), q, offset, limit, id (one note). Returns [rows, more]. */
  public static function rows(array $u, array $o = []): array {
    $uid = (int) $u['id']; $q = trim((string) ($o['q'] ?? '')); $limit = (int) ($o['limit'] ?? self::PER);
    $view = isset(self::VIEWS[$o['view'] ?? '']) ? $o['view'] : 'all';
    [$src, $p] = !empty($o['id']) ? ['SELECT n0.id FROM notes n0 WHERE n0.id=?', [(int) $o['id']]] : self::source($uid, $view, $q !== '');
    $w = '(n.user_id=? OR s.id IS NOT NULL)'; $wp = [$uid];
    $fid = (int) ($o['folder'] ?? 0);
    if ($fid) { $w .= ' AND '.($fid < 0 ? 'NOT ' : '').'EXISTS (SELECT 1 FROM note_label_map m JOIN note_labels l ON l.id=m.label_id WHERE m.note_id=n.id AND l.user_id=?'.($fid > 0 ? ' AND l.id=?' : '').')'; array_push($wp, ...($fid > 0 ? [$uid, $fid] : [$uid])); }
    if ($q !== '') {
      $like = DB::like(mb_substr($q, 0, 100)); [$pw, $pp] = self::linkScope($u, 'project'); [$cw, $cp] = self::linkScope($u, 'client');
      $w .= " AND (n.title LIKE ? OR n.body_text LIKE ? OR (p.name LIKE ? AND $pw) OR (c.name LIKE ? AND $cw))"; array_push($wp, $like, $like, $like, ...[...$pp, $like, ...$cp]); }
    $rows = DB::all("SELECT n.id, n.user_id, n.title, n.excerpt, n.color, n.pinned, n.state, n.rev, n.seen_rev, n.checks_total, n.checks_done, n.project_id, n.client_id, n.remind_at, n.updated_at, n.trashed_at, u.name AS owner_name, u.avatar AS owner_avatar, e.name AS editor_name, s.id AS share_id, s.pinned AS share_pinned, s.seen_rev AS share_seen, p.name AS project_name, c.name AS client_name
      FROM ($src) x JOIN notes n ON n.id=x.id JOIN users u ON u.id=n.user_id LEFT JOIN note_shares s ON s.note_id=n.id AND s.user_id=? LEFT JOIN users e ON e.id=n.edited_by LEFT JOIN projects p ON p.id=n.project_id LEFT JOIN clients c ON c.id=n.client_id
      WHERE $w ORDER BY CASE WHEN s.id IS NULL THEN n.pinned ELSE s.pinned END DESC, n.updated_at DESC, n.id DESC LIMIT ".($limit + 1).' OFFSET '.max(0, (int) ($o['offset'] ?? 0)), [...$p, $uid, ...$wp]);
    $more = count($rows) > $limit;
    return [self::decorate($u, array_slice($rows, 0, $limit)), $more]; }

  /** Folders, people it is shared with, link visibility and the new/updated mark, with one query each for the whole page of rows. */
  private static function decorate(array $u, array $rows): array {
    if (!$rows) { return []; }
    $uid = (int) $u['id']; $ids = array_column($rows, 'id'); $folders = $shares = [];
    foreach (DB::all('SELECT m.note_id, l.id, l.name, l.color FROM note_label_map m JOIN note_labels l ON l.id=m.label_id WHERE l.user_id=? AND m.note_id IN '.DB::in($ids).' ORDER BY l.name', [$uid, ...$ids]) as $l) { $folders[$l['note_id']][] = $l; }
    $mine = array_column(array_filter($rows, static fn ($r) => (int) $r['user_id'] === $uid), 'id');
    if ($mine) { foreach (DB::all('SELECT s.note_id, u.name, u.avatar FROM note_shares s JOIN users u ON u.id=s.user_id WHERE s.note_id IN '.DB::in($mine).' ORDER BY s.id', $mine) as $s) { $shares[$s['note_id']][] = $s; } }
    foreach ($rows as &$r) {
      $r['mine'] = (int) $r['user_id'] === $uid; $r['folders'] = $folders[$r['id']] ?? []; $r['shares'] = $shares[$r['id']] ?? [];
      $r['is_pinned'] = (int) ($r['mine'] ? $r['pinned'] : $r['share_pinned']) === 1;
      $r['mark'] = $r['mine'] ? ((int) $r['seen_rev'] < (int) $r['rev'] ? 'updated' : '') : ($r['share_seen'] === null ? 'new' : ((int) $r['share_seen'] < (int) $r['rev'] ? 'updated' : ''));
      if ($r['project_id'] && !self::linkVisible($u, 'project', (int) $r['project_id'])) { $r['project_name'] = null; }
      if ($r['client_id'] && !self::linkVisible($u, 'client', (int) $r['client_id'])) { $r['client_name'] = null; } }
    return $rows; }

  /** What the list shows for a note: [heading, preview]. Without a title its first line is the heading. */
  public static function heading(string $title, string $excerpt): array {
    [$first, $rest] = array_pad(explode("\n", $excerpt, 2), 2, '');
    return $title !== '' ? [$title, trim($first.' '.$rest)] : [$first !== '' ? str_limit($first, 90) : 'Untitled note', $rest]; }

  /** Own folders (tables note_labels and note_label_map) with the number of notes the list shows in each: [{id, name, color, n}, ...]. Folders are personal, also for notes shared with the person. */
  public static function folders(int $uid): array {
    return array_map(static fn ($f) => ['id' => (int) $f['id'], 'n' => (int) $f['n']] + $f, DB::all("SELECT l.id, l.name, l.color, COUNT(n.id) AS n FROM note_labels l LEFT JOIN note_label_map m ON m.label_id=l.id LEFT JOIN notes n ON n.id=m.note_id AND (n.state='active' OR (n.state='archived' AND n.user_id<>l.user_id)) WHERE l.user_id=? GROUP BY l.id, l.name, l.color ORDER BY l.name", [$uid])); }

  /** How many notes of the "All" list are in no folder. */
  public static function loose(int $uid): int {
    [$src, $p] = self::source($uid, 'all', false);
    return (int) DB::value("SELECT COUNT(*) FROM ($src) x WHERE NOT EXISTS (SELECT 1 FROM note_label_map m JOIN note_labels l ON l.id=m.label_id WHERE m.note_id=x.id AND l.user_id=?)", [...$p, $uid]); }

  /** Notes that can still be put into a folder, for the "Add notes" dialog: [[id, title, folder it is in now], ...]. */
  public static function fillOptions(array $u, int $folder): array {
    [$rows] = self::rows($u, ['limit' => 300]); $out = [];
    foreach ($rows as $r) { if (!in_array($folder, array_map('intval', array_column($r['folders'], 'id')), true)) { $out[] = [(int) $r['id'], self::heading($r['title'], $r['excerpt'])[0], implode(', ', array_column($r['folders'], 'name'))]; } }
    return $out; }

  /** Shared notes never opened (sidebar badge). */
  public static function unread(int $uid): int { return (int) DB::value("SELECT COUNT(*) FROM note_shares s JOIN notes n ON n.id=s.note_id WHERE s.user_id=? AND s.seen_rev IS NULL AND n.state<>'trash'", [$uid]); }
  public static function badge(): int { return self::unread((int) Auth::id()); }

  /* ---------- editor ---------- */

  /** People with access to a note, for its owner (who opened it and when). */
  public static function shares(int $noteId): array {
    return array_map(static fn ($s) => ['id' => (int) $s['user_id'], 'name' => $s['name'], 'av' => avatar($s['name'], $s['avatar'], 'sm'), 'edit' => (int) $s['can_edit'] === 1, 'off' => $s['status'] !== 'active', 'seen' => $s['seen_at'] ? 'Opened '.ago($s['seen_at']) : 'Not opened yet'],
      DB::all('SELECT s.user_id, s.can_edit, s.seen_at, u.name, u.avatar, u.status FROM note_shares s JOIN users u ON u.id=s.user_id WHERE s.note_id=? ORDER BY u.name', [$noteId])); }

  /** Everything the editor needs for one note (get() row). */
  public static function payload(array $u, array $n): array {
    $id = (int) $n['id']; $mine = $n['mine'];
    $link = static fn (string $w): ?array => $n[$w.'_id'] && self::linkVisible($u, $w, (int) $n[$w.'_id']) ? ['id' => (int) $n[$w.'_id'], 'name' => $n[$w.'_name'], 'url' => url('/'.$w.'s/'.$n[$w.'_id'])] : null;
    return ['id' => $id, 'title' => $n['title'], 'html' => $n['body_html'], 'rev' => (int) $n['rev'], 'tok' => (int) $n['edited_by'] === (int) $u['id'] ? (string) $n['save_tok'] : '', 'toks' => array_values(array_filter(explode(',', $n['left_toks']))), 'color' => $n['color'], 'state' => $n['state'], 'pinned' => (int) ($mine ? $n['pinned'] : $n['share_pinned']) === 1, 'mine' => $mine, 'edit' => $n['can_edit'],
      'folders' => array_map('intval', DB::column('SELECT m.label_id FROM note_label_map m JOIN note_labels l ON l.id=m.label_id WHERE m.note_id=? AND l.user_id=?', [$id, (int) $u['id']])),
      'project' => $link('project'), 'client' => $link('client'), 'remind' => $mine && $n['remind_at'] ? ['at' => substr(str_replace(' ', 'T', $n['remind_at']), 0, 16), 'label' => fdatetime($n['remind_at'])] : null,
      'owner' => $mine ? null : ['name' => $n['owner_name'], 'av' => avatar($n['owner_name'], $n['owner_avatar'], 'sm'), 'message' => (string) $n['share_message']], 'shares' => $mine ? self::shares($id) : [],
      'by' => $n['edited_by'] && (int) $n['edited_by'] !== (int) $u['id'] ? (string) $n['editor_name'] : '', 'ago' => ago($n['updated_at']), 'edited' => fdatetime($n['updated_at']), 'created' => fdate($n['created_at']), 'left' => $n['state'] === 'trash' ? self::daysLeft($n['trashed_at']) : null]; }

  /** Days until a trashed note is deleted for good. */
  public static function daysLeft(?string $trashedAt): int { return max(0, self::TRASH_DAYS - intdiv(max(0, time() - strtotime((string) $trashedAt)), 86400)); }

  /* ---------- hooks ---------- */

  /** Dashboard: notes shared with me that are new or changed since I opened them; nothing when all are read. */
  public static function sharedWidget(array $u): string {
    $rows = DB::all("SELECT n.id, n.title, n.excerpt, n.color, n.updated_at, s.message, s.seen_rev, s.created_at, u.name AS owner_name, u.avatar AS owner_avatar FROM note_shares s JOIN notes n ON n.id=s.note_id JOIN users u ON u.id=n.user_id WHERE s.user_id=? AND n.state<>'trash' AND (s.seen_rev IS NULL OR s.seen_rev<n.rev) ORDER BY CASE WHEN s.seen_rev IS NULL THEN 0 ELSE 1 END, n.updated_at DESC LIMIT 5", [(int) $u['id']]);
    return $rows ? View::partial('notes::widgets/shared', ['rows' => $rows]) : ''; }

  /** Dashboard: my pinned notes (own only), titles only. */
  public static function pinnedWidget(array $u): string {
    $rows = DB::all("SELECT id, title, excerpt, color, checks_total, checks_done, updated_at FROM notes WHERE user_id=? AND state='active' AND pinned=1 ORDER BY updated_at DESC LIMIT 5", [(int) $u['id']]);
    return $rows ? View::partial('notes::widgets/pinned', ['rows' => $rows]) : ''; }

  /** Global search in the top bar: own notes and notes shared with me. Not used by the AI assistant or MCP (Ai\Services\Tools skips this module). */
  public static function search(string $q, array $u): array {
    if (!Gate::allows('notes.use', $u)) { return []; }
    [$rows] = self::rows($u, ['q' => $q, 'limit' => 8]);
    return ['Notes' => array_map(static function (array $r): array {
      [$h] = self::heading($r['title'], $r['excerpt']);
      return ['title' => $h, 'meta' => ($r['mine'] ? ($r['state'] === 'archived' ? 'Archived · ' : '') : 'From '.$r['owner_name'].' · ').'edited '.ago($r['updated_at']), 'url' => '/notes/'.$r['id'], 'icon' => 'file-text']; }, $rows)]; }

  /** Bell and notifications page ('notices' hook): stored notifications about notes never hold a title or text; both are added here, for the person themselves only. Returns [row index => [title, body]]. */
  public static function notices(array $rows): array {
    $ids = [];
    foreach ($rows as $i => $r) { if (preg_match('#^/notes/(\d+)$#', (string) $r['url'], $m)) { $ids[$i] = (int) $m[1]; } }
    if (!$ids || !Gate::allows('notes.use')) { return []; }
    $uid = (int) Auth::id(); $in = array_values(array_unique($ids)); $out = [];
    $n = array_column(DB::all("SELECT n.id, n.title, n.excerpt, s.message FROM notes n LEFT JOIN note_shares s ON s.note_id=n.id AND s.user_id=? WHERE n.id IN ".DB::in($in)." AND n.state<>'trash' AND (n.user_id=? OR s.id IS NOT NULL)", [$uid, ...$in, $uid]), null, 'id');
    foreach ($ids as $i => $id) {
      if (!isset($n[$id])) { continue; }
      [$h, $rest] = self::heading($n[$id]['title'], $n[$id]['excerpt']);
      $out[$i] = $rows[$i]['icon'] === 'clock' ? ['title' => 'Reminder: '.$h, 'body' => str_limit($rest, 160)] : ['title' => $rows[$i]['title'].': '.$h] + ((string) $n[$id]['message'] !== '' ? ['body' => '“'.$n[$id]['message'].'”'] : []); }
    return $out; }

  /** Cron: due reminders, each claimed first so two runs never send it twice. */
  public static function remind(?string $now = null): string {
    $now ??= date('Y-m-d H:i:s'); $sent = 0;
    foreach (DB::all("SELECT n.id, n.user_id, n.remind_at FROM notes n JOIN users u ON u.id=n.user_id AND u.status='active' WHERE n.remind_at<=? AND n.state<>'trash' ORDER BY n.remind_at LIMIT 200", [$now]) as $n) {
      if (!DB::update('notes', ['remind_at' => null], 'id=? AND remind_at=?', [(int) $n['id'], $n['remind_at']])) { continue; }
      /* neutral on purpose, see notices() */
      Notify::user((int) $n['user_id'], 'Reminder about one of your notes', 'Open it to read it.', '/notes/'.$n['id'], false, 'clock'); $sent++; }
    return "reminders $sent"; } }
