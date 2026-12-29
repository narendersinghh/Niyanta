<?php
namespace Modules\Notes\Services;
use Core\{Audit, DB, Html, Notify, Storage, ValidationException};

/**
 * Personal notes, writing side: autosave with a revision check, versions, sharing, trash and images. Callers pass a Notes::get() row, so access is already checked.
 * The activity log only gets ids and counts, never a title or text.
 */
final class NoteStore {
  public const KEEP = 20;
  /** Seconds between two snapshots in the version history (another person's edit is kept after a minute). */
  public const SNAP = 600;

  private static function now(): string { return date('Y-m-d H:i:s'); }

  /** Images and file links in a note may only point at the note's own files. */
  private static function clean(int $noteId, #[\SensitiveParameter] string $html): string {
    $ok = [];
    try { return Html::clean($html, static function (int $fid) use ($noteId, &$ok): bool { return $ok[$fid] ??= (bool) DB::value("SELECT 1 FROM files WHERE id=? AND module='notes' AND entity_type='note' AND entity_id=?", [$fid, $noteId]); }); }
    catch (\LengthException) { throw new ValidationException(['body' => 'This note is too long to save. Split it into two notes.']); } }

  /** Columns derived from title and body: search text, list excerpt (first line, then the rest on one line) and checklist progress. */
  public static function derive(#[\SensitiveParameter] string $title, #[\SensitiveParameter] string $html): array {
    $text = Html::text($html); [$first, $rest] = array_pad(explode("\n", $text, 2), 2, '');
    $done = substr_count($html, '<li data-checked="true">');
    return ['title' => $title, 'body_html' => $html, 'body_text' => $text, 'excerpt' => rtrim(str_limit(trim($first), 120)."\n".str_limit(trim((string) preg_replace('/\s+/u', ' ', $rest)), 190)),
      'checks_total' => min(65535, $done + substr_count($html, '<li data-checked="false">')), 'checks_done' => min(65535, $done)]; }

  public static function title(#[\SensitiveParameter] string $t): string { return mb_substr(trim((string) preg_replace('/\s+/u', ' ', mb_scrub($t, 'UTF-8'))), 0, 190); }

  /** New note. $ckey is the browser's own key for it: sending the same key again returns the same note (existing = true). Returns [id, existing]. */
  public static function create(int $uid, #[\SensitiveParameter] string $title, #[\SensitiveParameter] string $html, string $ckey = '', string $color = '', string $tok = '', bool $bye = false): array {
    $ckey = preg_match('/^[a-z0-9]{8,24}$/', $ckey) ? $ckey : null;
    if ($ckey && ($id = DB::value('SELECT id FROM notes WHERE user_id=? AND ckey=?', [$uid, $ckey]))) { return [(int) $id, true]; }
    $now = self::now();
    try { return [DB::insert('notes', self::derive(self::title($title), self::clean(0, $html)) + ['user_id' => $uid, 'ckey' => $ckey, 'save_tok' => self::tok($tok), 'left_toks' => $bye ? (string) self::tok($tok) : '', 'color' => isset(Notes::COLORS[$color]) ? $color : '', 'edited_by' => $uid, 'versioned_at' => $now, 'created_at' => $now, 'updated_at' => $now]), false]; }
    catch (\PDOException $e) { if ($ckey && ($id = DB::value('SELECT id FROM notes WHERE user_id=? AND ckey=?', [$uid, $ckey]))) { return [(int) $id, true]; } throw $e; } }

  private static function tok(string $t): ?string { return preg_match('/^[a-z0-9]{6,24}$/', $t) ? $t : null; }

  private static function left(array $n, string $tok): string { return implode(',', array_slice([...array_filter(explode(',', $n['left_toks'])), $tok], -8)); }

  /**
   * Autosave. $base = the revision the editor started from; $tok marks this save, $prev lists the editor's saves whose answer never arrived.
   * Returns ['ok' => true, rev, ...] or ['ok' => false] when somebody else (or another tab) changed the note meanwhile: nothing is overwritten.
   * $snap keeps the current text in the version history first (used when the person chose their version over the other one).
   * $bye: sent while the page was closing, so its answer is never read. $last: such a save of this text; when it did arrive there is nothing left to do.
   */
  public static function save(array $n, int $uid, #[\SensitiveParameter] string $title, #[\SensitiveParameter] string $html, int $base, string $tok = '', array $prev = [], bool $snap = false, bool $bye = false, string $last = ''): array {
    $id = (int) $n['id']; $rev = (int) $n['rev']; $d = self::derive(self::title($title), self::clean($id, $html));
    $same = $d['title'] === $n['title'] && $d['body_html'] === $n['body_html'];
    if (!$same && $last !== '' && in_array($last, explode(',', $n['left_toks']), true)) { $same = true; $d = self::derive($n['title'], $n['body_html']); }
    if (!$same && $base !== $rev && !($n['save_tok'] && (int) $n['edited_by'] === $uid && in_array($n['save_tok'], $prev, true))) { return ['ok' => false]; }
    if (!$same) {
      $now = self::now(); $age = time() - strtotime($n['versioned_at']);
      $keep = trim($n['title'].$n['body_html']) !== '' && ($snap || $age >= self::SNAP || ($age >= 60 && $n['edited_by'] !== null && (int) $n['edited_by'] !== $uid) || self::wiped($n, $d));
      $tok = self::tok($tok); if ($bye && $tok) { $d['left_toks'] = self::left($n, $tok); }
      $done = DB::transaction(static function () use ($n, $id, $rev, $uid, $d, $now, $keep, $tok): bool {
        if (!DB::update('notes', $d + ['rev' => $rev + 1, 'save_tok' => $tok, 'edited_by' => $uid, 'updated_at' => $now] + ($n['mine'] ? ['seen_rev' => $rev + 1] : []) + ($keep ? ['versioned_at' => $now] : []), 'id=? AND rev=?', [$id, $rev])) { return false; }
        if (!$n['mine']) { DB::update('note_shares', ['seen_rev' => $rev + 1, 'seen_at' => $now], 'note_id=? AND user_id=?', [$id, $uid]); }
        if ($keep) { self::snapshot($n); }
        return true; });
      if (!$done) { return ['ok' => false]; }
      $rev++; }
    /* the same text came just before (a save already on its way when the page closed): only remember this one arrived */
    elseif ($bye && self::tok($tok)) { DB::update('notes', ['left_toks' => self::left($n, $tok)], 'id=?', [$id]); }
    [$h, $x] = Notes::heading($d['title'], $d['excerpt']);
    return ['ok' => true, 'id' => $id, 'rev' => $rev, 'heading' => $h, 'excerpt' => $x, 'checks' => $d['checks_total'] ? $d['checks_done'].'/'.$d['checks_total'] : '', 'ago' => 'just now']; }

  /** Most of the text is gone at once (select all and one wrong key): the text from before goes to the history, whatever the time. */
  private static function wiped(array $n, array $d): bool {
    $old = mb_strlen($n['title'].$n['body_text']); $new = mb_strlen($d['title'].$d['body_text']);
    return $old >= 20 && $new === 0 || $old >= 200 && $new < $old / 2; }

  /** Keep the text of row $n as a version (dated when it was last edited); only the last KEEP stay. */
  private static function snapshot(array $n): void {
    $id = (int) $n['id'];
    DB::insert('note_versions', ['note_id' => $id, 'user_id' => $n['edited_by'], 'title' => $n['title'], 'body_html' => $n['body_html'], 'created_at' => $n['updated_at']]);
    $old = DB::value('SELECT id FROM note_versions WHERE note_id=? ORDER BY id DESC LIMIT 1 OFFSET '.self::KEEP, [$id]);
    if ($old) { DB::delete('note_versions', 'note_id=? AND id<=?', [$id, (int) $old]); } }

  public static function versions(int $noteId): array {
    return array_map(static fn ($v) => ['id' => (int) $v['id'], 'at' => fdatetime($v['created_at']), 'ago' => ago($v['created_at']), 'by' => $v['name'] ?? 'Removed user', 'title' => $v['title']],
      DB::all('SELECT v.id, v.title, v.created_at, u.name FROM note_versions v LEFT JOIN users u ON u.id=v.user_id WHERE v.note_id=? ORDER BY v.id DESC LIMIT '.self::KEEP, [$noteId])); }

  public static function version(int $noteId, int $vid): ?array { return DB::first('SELECT id, title, body_html, created_at FROM note_versions WHERE id=? AND note_id=?', [$vid, $noteId]); }

  /** Put an old version back; the current text becomes a version itself, so this can be undone. */
  public static function restoreVersion(array $n, int $uid, array $v): array { return self::save($n, $uid, $v['title'], $v['body_html'], (int) $n['rev'], '', [], true); }

  /** Opened by $uid: the note counts as read up to its current revision. */
  public static function seen(array $n, int $uid): void {
    $rev = (int) $n['rev'];
    if ($n['mine']) { if ((int) $n['seen_rev'] < $rev) { DB::update('notes', ['seen_rev' => $rev], 'id=?', [(int) $n['id']]); } return; }
    if ($n['share_seen'] === null || (int) $n['share_seen'] < $rev) { DB::update('note_shares', ['seen_rev' => $rev, 'seen_at' => self::now()], 'note_id=? AND user_id=?', [(int) $n['id'], $uid]); } }

  /* ---------- organise ---------- */

  public static function pin(array $n, int $uid, bool $on): void {
    if ($n['mine']) { DB::update('notes', ['pinned' => (int) $on], 'id=?', [(int) $n['id']]); } else { DB::update('note_shares', ['pinned' => (int) $on], 'note_id=? AND user_id=?', [(int) $n['id'], $uid]); } }

  /** Put notes into one of the person's own folders, out of the one they were in; 0 = no folder. false when the folder is not theirs. */
  public static function file(array $noteIds, int $uid, int $folder): bool {
    if ($folder && !DB::value('SELECT 1 FROM note_labels WHERE id=? AND user_id=?', [$folder, $uid])) { return false; }
    $ids = array_values(array_unique(array_map('intval', $noteIds)));
    if ($ids) { DB::transaction(static function () use ($ids, $uid, $folder): void {
      DB::query('DELETE m FROM note_label_map m JOIN note_labels l ON l.id=m.label_id WHERE l.user_id=? AND m.note_id IN '.DB::in($ids), [$uid, ...$ids]);
      if ($folder) { DB::insertMany('note_label_map', array_map(static fn ($n) => ['label_id' => $folder, 'note_id' => $n], $ids)); } }); }
    return true; }

  /** Several notes at once ("Add notes"): only the ones the person has. Returns how many. */
  public static function fill(array $noteIds, int $uid, int $folder): int {
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $noteIds)))), 0, 300);
    if ($ids) { $ids = DB::column("SELECT n.id FROM notes n LEFT JOIN note_shares s ON s.note_id=n.id AND s.user_id=? WHERE n.id IN ".DB::in($ids)." AND n.state<>'trash' AND (n.user_id=? OR s.id IS NOT NULL)", [$uid, ...$ids, $uid]); }
    return $ids && self::file($ids, $uid, $folder) ? count($ids) : 0; }

  /** active | archived | trash. Unpins on the way out; a trashed note disappears for the people it is shared with until it is restored. */
  public static function state(array $n, string $to): void {
    DB::update('notes', ['state' => $to, 'trashed_at' => $to === 'trash' ? self::now() : null] + ($to === 'active' ? [] : ['pinned' => 0]), 'id=?', [(int) $n['id']]); }

  /** A note without any text left goes when its writer leaves it: 'purged', or 'trash' when its history still holds text. '' = it stays (not empty, or shared). */
  public static function discardEmpty(array $n): string {
    if (!$n['mine'] || $n['state'] === 'trash' || $n['title'] !== '' || $n['body_html'] !== '' || DB::value('SELECT 1 FROM note_shares WHERE note_id=? LIMIT 1', [(int) $n['id']])) { return ''; }
    if (DB::value('SELECT 1 FROM note_versions WHERE note_id=? LIMIT 1', [(int) $n['id']])) { self::state($n, 'trash'); return 'trash'; }
    self::purge([(int) $n['id']]);
    return 'purged'; }

  /** Delete notes for good: images on disk, share notifications, then the rows (shares, folder places and versions cascade). */
  public static function purge(array $ids): int {
    if (!$ids) { return 0; }
    $ids = array_map('intval', $ids);
    self::removeFiles(DB::all("SELECT id, disk_path FROM files WHERE module='notes' AND entity_type='note' AND entity_id IN ".DB::in($ids), $ids));
    $who = array_map('intval', DB::column('SELECT user_id FROM notes WHERE id IN '.DB::in($ids).' UNION SELECT user_id FROM note_shares WHERE note_id IN '.DB::in($ids), [...$ids, ...$ids]));
    if ($who) { DB::delete('notifications', 'user_id IN '.DB::in($who).' AND url IN '.DB::in($ids), [...$who, ...array_map(static fn ($i) => '/notes/'.$i, $ids)]); }
    return DB::delete('notes', 'id IN '.DB::in($ids), $ids); }

  /** Own file removal: Storage::remove would write the file name to the activity log. */
  private static function removeFiles(array $files): void {
    foreach ($files as $f) { @unlink(Storage::path($f['disk_path'])); }
    if ($files) { $f = array_map('intval', array_column($files, 'id')); DB::delete('files', 'id IN '.DB::in($f), $f); } }

  /** Cron: trash older than 30 days, empty leftovers and images whose note is gone (e.g. with a deleted account). */
  public static function cleanup(): string {
    $trash = self::purge(DB::column("SELECT id FROM notes WHERE state='trash' AND trashed_at<? LIMIT 500", [date('Y-m-d H:i:s', strtotime('-'.Notes::TRASH_DAYS.' days'))]));
    $empty = self::purge(DB::column("SELECT n.id FROM notes n WHERE n.title='' AND n.excerpt='' AND n.body_html='' AND n.updated_at<? AND NOT EXISTS (SELECT 1 FROM note_shares s WHERE s.note_id=n.id) AND NOT EXISTS (SELECT 1 FROM note_versions v WHERE v.note_id=n.id) LIMIT 500", [date('Y-m-d H:i:s', strtotime('-1 day'))]));
    $orphans = DB::all("SELECT f.id, f.disk_path FROM files f LEFT JOIN notes n ON n.id=f.entity_id WHERE f.module='notes' AND f.entity_type='note' AND n.id IS NULL LIMIT 500");
    self::removeFiles($orphans);
    return "trash $trash, empty $empty, images ".count($orphans); }

  /* ---------- images and copies ---------- */

  /** Store a pasted, dropped or chosen image for a note. Photos are re-encoded (drops location data) and capped at 2000 px. */
  public static function image(int $noteId, int $uid, array $upload): array {
    $s = Storage::store($upload, 'notes', Storage::IMAGES);
    if ($s['mime'] !== 'image/gif') { $p = Storage::path($s['path']); Storage::reencodeImage($p, 2000); clearstatcache(true, $p); $s['size'] = (int) filesize($p); }
    $id = DB::insert('files', ['module' => 'notes', 'entity_type' => 'note', 'entity_id' => $noteId, 'category' => 'image', 'disk_path' => $s['path'], 'original_name' => $s['original_name'], 'mime' => $s['mime'], 'size' => $s['size'], 'uploaded_by' => $uid, 'created_at' => self::now()]);
    return ['id' => $id, 'name' => $s['original_name'], 'size' => $s['size'], 'image' => true, 'url' => url('/files/'.$id.'/view'), 'download' => url('/files/'.$id)]; }

  /** A copy of the note that belongs to $uid (own note or one shared with them), images included. Returns the new id. */
  public static function duplicate(array $n, int $uid, #[\SensitiveParameter] ?string $html = null, #[\SensitiveParameter] ?string $title = null): int {
    $html = $html === null ? $n['body_html'] : self::clean((int) $n['id'], $html); $title = self::title($title ?? $n['title']);
    [$id] = self::create($uid, $title === '' ? '' : mb_substr($title, 0, 183).' (copy)', '', '', $n['color']);
    $map = [];
    foreach (DB::all("SELECT * FROM files WHERE module='notes' AND entity_type='note' AND entity_id=?", [(int) $n['id']]) as $f) {
      if (!str_contains($html, '/files/'.$f['id'].'/view"') && !str_contains($html, '/files/'.$f['id'].'"')) { continue; }
      $to = dirname($f['disk_path']).'/'.bin2hex(random_bytes(16)).'.'.pathinfo($f['disk_path'], PATHINFO_EXTENSION);
      if (@copy(Storage::path($f['disk_path']), Storage::path($to))) { $map[(int) $f['id']] = DB::insert('files', ['entity_id' => $id, 'disk_path' => $to, 'uploaded_by' => $uid, 'created_at' => self::now()] + array_diff_key($f, ['id' => 1])); } }
    if ($map) { $html = (string) preg_replace_callback('#(/files/)(\d+)(?=/view"|")#', static fn ($m) => $m[1].($map[(int) $m[2]] ?? $m[2]), $html); }
    DB::update('notes', self::derive($title === '' ? '' : mb_substr($title, 0, 183).' (copy)', self::clean($id, $html)), 'id=?', [$id]);
    DB::query('INSERT INTO note_label_map (label_id, note_id) SELECT m.label_id, ? FROM note_label_map m JOIN note_labels l ON l.id=m.label_id WHERE l.user_id=? AND m.note_id=?', [$id, $uid, (int) $n['id']]);
    return $id; }

  /* ---------- sharing ---------- */

  /** Share with people (Notes::people rows only); somebody who already has it only gets the new permission. Returns how many were added. */
  public static function share(array $n, array $me, array $userIds, bool $edit, string $message): int {
    $id = (int) $n['id']; $ok = array_column(Notes::people((int) $me['id']), 'name', 'id'); $now = self::now(); $added = [];
    $ids = array_values(array_filter(array_unique(array_map('intval', $userIds)), static fn ($x) => isset($ok[$x])));
    if (!$ids) { throw new ValidationException(['user_ids' => 'Choose at least one team member.']); }
    $message = mb_substr(trim($message), 0, 300);
    $have = array_map('intval', DB::column('SELECT user_id FROM note_shares WHERE note_id=?', [$id]));
    DB::transaction(static function () use ($id, $ids, $have, $edit, $message, $now, &$added): void {
      $added = [];
      foreach ($ids as $x) {
        if (in_array($x, $have, true)) { DB::update('note_shares', ['can_edit' => (int) $edit], 'note_id=? AND user_id=?', [$id, $x]); continue; }
        DB::insert('note_shares', ['note_id' => $id, 'user_id' => $x, 'can_edit' => (int) $edit, 'message' => $message, 'created_at' => $now]); $added[] = $x; } });
    /* neutral on purpose: Notes::notices adds the title and message only when the person looks at it */
    foreach ($added as $x) { Notify::user($x, $me['name'].' shared a note with you', $edit ? 'You can view and edit it.' : 'You can view it.', '/notes/'.$id, false, 'file-text'); }
    Audit::log('notes.share', 'note', $id, ['people' => count($ids), 'can_edit' => $edit]);
    return count($added); }

  public static function setEdit(int $noteId, int $userId, bool $edit): void {
    if (DB::update('note_shares', ['can_edit' => (int) $edit], 'note_id=? AND user_id=?', [$noteId, $userId])) { Audit::log('notes.share_change', 'note', $noteId, ['user_id' => $userId, 'can_edit' => $edit]); } }

  /** Stop sharing with one person (by the owner) or remove a shared note from one's own list: it leaves their folder and the notification goes too. */
  public static function unshare(int $noteId, int $userId): bool {
    if (!DB::delete('note_shares', 'note_id=? AND user_id=?', [$noteId, $userId])) { return false; }
    DB::query('DELETE FROM note_label_map WHERE note_id=? AND label_id IN (SELECT id FROM note_labels WHERE user_id=?)', [$noteId, $userId]);
    DB::delete('notifications', 'user_id=? AND url=?', [$userId, '/notes/'.$noteId]);
    Audit::log('notes.unshare', 'note', $noteId, ['user_id' => $userId]);
    return true; } }
