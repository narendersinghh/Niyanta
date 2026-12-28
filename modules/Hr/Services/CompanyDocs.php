<?php
namespace Modules\Hr\Services;
use Core\{Audit, Auth, DB, Gate, Html, Notify, Storage};

/**
 * Company documents written in Niyanta (source = written). A document is a draft or published. The published text is body_html (with body_text for
 * search and version = 1, 2, ...); the editor works on a copy: a draft keeps it in the row itself (title, category, description) and draft_html,
 * a published one in draft_html + draft_meta, so readers only see a change after Publish. draft_rev counts saves (a stale editor gets a conflict).
 * Uploaded documents (source = file) have none of this. Only people with hr.company_docs.manage see drafts, working copies and old versions.
 */
final class CompanyDocs {
  public const UNTITLED = 'Untitled document';
  /** A document counts as new for people who have not opened it for this many days. */
  public const NEW_DAYS = 30;
  /** Read by everyone who may see company documents; the working copy columns are left out so they cannot leak. */
  public const COLS = 'd.id, d.title, d.category, d.source, d.status, d.description, d.file_id, d.requires_ack, d.version, d.published_at, d.created_by, d.created_at, d.updated_at, d.draft_at, d.draft_rev';

  public static function canManage(?array $u = null): bool { return Gate::allows('hr.company_docs.manage', $u); }

  /** SQL condition for documents a person may see. */
  public static function visible(bool $manage, string $a = 'd'): string { return $manage ? '1=1' : "$a.status='published'"; }

  /** A document the person may see, else null (a draft does not exist for people who cannot manage documents). */
  public static function find(int $id, bool $manage): ?array {
    return DB::first('SELECT d.*, u.name AS author, w.name AS draft_name FROM company_documents d LEFT JOIN users u ON u.id=d.created_by LEFT JOIN users w ON w.id=d.draft_by WHERE d.id=? AND '.self::visible($manage), [$id]); }

  /** What the editor shows: the working copy when there is one, else the published text. */
  public static function working(array $d): array {
    $m = $d['status'] === 'published' && $d['draft_meta'] ? (json_decode((string) $d['draft_meta'], true) ?: []) : [];
    return ['title' => (string) ($m['title'] ?? $d['title']), 'category' => (string) ($m['category'] ?? $d['category']), 'description' => (string) ($m['description'] ?? $d['description']), 'html' => (string) ($d['draft_html'] ?? $d['body_html'])]; }

  /** Images and file links may only point at this document's own files. */
  public static function fileGuard(int $id): callable {
    $ok = [];
    return static function (int $fid) use ($id, &$ok): bool { return $ok[$fid] ??= (bool) DB::value("SELECT 1 FROM files WHERE id=? AND module='hr' AND entity_type='company_doc' AND entity_id=?", [$fid, $id]); }; }

  /** Title, category and description as stored. */
  private static function meta(array $m): array {
    $one = static fn ($v) => trim((string) preg_replace('/\s+/u', ' ', mb_scrub((string) $v)));
    return ['title' => mb_substr($one($m['title'] ?? ''), 0, 190) ?: self::UNTITLED, 'category' => (string) ($m['category'] ?? 'policy'), 'description' => mb_substr(trim(mb_scrub((string) ($m['description'] ?? ''))), 0, 2000)]; }

  /** New draft. Returns its id. */
  public static function create(array $meta, string $html, ?int $uid): int {
    $m = self::meta($meta); $now = date('Y-m-d H:i:s');
    $id = DB::insert('company_documents', $m + ['source' => 'written', 'status' => 'draft', 'draft_html' => Html::clean($html, static fn () => false), 'draft_rev' => 1, 'draft_at' => $now, 'draft_by' => $uid, 'created_by' => $uid, 'created_at' => $now]);
    Audit::log('hr.company_doc.draft', 'company_doc', $id, ['title' => $m['title'], 'category' => $m['category']], $uid);
    return $id; }

  /**
   * Save the working copy. Returns null when someone else saved after $rev (unless $force), else ['rev' =>, 'html' =>, 'changed' => bool].
   * No notification and no audit entry: this runs while someone types.
   */
  public static function saveDraft(array $d, array $meta, string $html, int $rev, bool $force, int $uid): ?array {
    $id = (int) $d['id']; $m = self::meta($meta); $clean = Html::clean($html, self::fileGuard($id)); $cur = self::working($d);
    if (!$force && $rev !== (int) $d['draft_rev']) { return null; }
    if ($cur === ['title' => $m['title'], 'category' => $m['category'], 'description' => $m['description'], 'html' => $clean]) { return ['rev' => (int) $d['draft_rev'], 'html' => $clean, 'changed' => false]; }
    $row = ['draft_html' => $clean, 'draft_rev' => (int) $d['draft_rev'] + 1, 'draft_at' => date('Y-m-d H:i:s'), 'draft_by' => $uid] + ($d['status'] === 'draft' ? $m : ['draft_meta' => json_encode($m, JSON_UNESCAPED_UNICODE)]);
    if (!DB::update('company_documents', $row, 'id=? AND draft_rev=? AND status=?', [$id, (int) $d['draft_rev'], $d['status']])) { return null; }
    return ['rev' => $row['draft_rev'], 'html' => $clean, 'changed' => true]; }

  /**
   * Make the working copy the published document. A changed title or text makes a new version (kept in the history); other changes do not.
   * $o: requires_ack, notify, reset_acks, note. Returns ['version' =>, 'new' => bool, 'first' => bool, 'reset' => bool].
   */
  public static function publish(array $d, array $o, int $uid): array {
    $id = (int) $d['id']; $w = self::working($d); $now = date('Y-m-d H:i:s');
    $last = (int) DB::value('SELECT MAX(version) FROM company_document_versions WHERE document_id=?', [$id]);
    $first = !$last; $new = $first || $w['html'] !== (string) $d['body_html'] || $w['title'] !== $d['title'] && $d['status'] === 'published' || $d['status'] === 'draft' && self::changedSince($id, $last, $w);
    $v = $new ? $last + 1 : $last; $ack = (int) !empty($o['requires_ack']); $reset = $ack && !$first && !empty($o['reset_acks']);
    DB::transaction(static function () use ($id, $d, $w, $o, $uid, $now, $first, $new, $v, $ack, $reset): void {
      $ok = DB::update('company_documents', ['title' => $w['title'], 'category' => $w['category'], 'description' => $w['description'], 'status' => 'published', 'body_html' => $w['html'], 'body_text' => Html::text($w['html']), 'version' => $v, 'published_at' => $new || !$d['published_at'] ? $now : $d['published_at'],
        'draft_html' => null, 'draft_meta' => null, 'draft_rev' => (int) $d['draft_rev'] + 1, 'draft_at' => null, 'draft_by' => null, 'requires_ack' => $ack, 'updated_at' => $now], 'id=? AND draft_rev=?', [$id, (int) $d['draft_rev']]);
      if (!$ok) { throw new \Core\ValidationException(['body' => 'Someone else changed this document just now. Open it again and check before publishing.']); }
      if ($new) { DB::insert('company_document_versions', ['document_id' => $id, 'version' => $v, 'title' => $w['title'], 'description' => $w['description'], 'body_html' => $w['html'], 'note' => mb_substr(trim((string) ($o['note'] ?? '')), 0, 255) ?: null, 'user_id' => $uid, 'created_at' => $now]); }
      if ($reset) { DB::delete('company_document_acks', 'document_id=?', [$id]); }
      Audit::log('hr.company_doc.publish', 'company_doc', $id, ['title' => $w['title'], 'category' => $w['category'], 'version' => $v, 'requires_ack' => $ack, 'acks_reset' => $reset]); });
    DocPdf::forget($id);
    if ($reset || !empty($o['notify']) && ($new || $d['status'] === 'draft')) { self::tell($id, $w['title'], $first, $ack, $reset); }
    return ['version' => $v, 'new' => $new, 'first' => $first, 'reset' => $reset]; }

  /** For a document that was taken offline: does the working copy differ from the last version? */
  private static function changedSince(int $id, int $version, array $w): bool { $l = DB::first('SELECT title, body_html FROM company_document_versions WHERE document_id=? AND version=?', [$id, $version]); return !$l || $l['title'] !== $w['title'] || $l['body_html'] !== $w['html']; }

  private static function tell(int $id, string $title, bool $first, int $ack, bool $reset): void {
    [$t, $b] = match (true) {
      $reset => ['Updated: ', 'This document was updated. Please read it again and acknowledge.'],
      $first && (bool) $ack => ['Please read: ', 'A new company document needs your acknowledgement.'],
      $first => ['New document: ', 'A new company document was published.'],
      default => ['Updated: ', 'There is a new version of this company document.'] };
    Notify::permission('hr.company_docs.view', $t.$title, $b, '/hr/documents/'.$id); }

  /** Throw away the working copy of a published document. */
  public static function discard(array $d): void {
    if ($d['status'] !== 'published') { return; }
    DB::update('company_documents', ['draft_html' => null, 'draft_meta' => null, 'draft_rev' => (int) $d['draft_rev'] + 1, 'draft_at' => null, 'draft_by' => null], 'id=?', [(int) $d['id']]);
    Audit::log('hr.company_doc.discard', 'company_doc', (int) $d['id'], ['title' => $d['title']]); }

  /** Take a published document offline: it becomes a draft again (versions and acknowledgements stay). */
  public static function unpublish(array $d, int $uid): void {
    $w = self::working($d);
    DB::update('company_documents', ['title' => $w['title'], 'category' => $w['category'], 'description' => $w['description'], 'status' => 'draft', 'draft_html' => $w['html'], 'draft_meta' => null, 'draft_rev' => (int) $d['draft_rev'] + 1, 'draft_at' => date('Y-m-d H:i:s'), 'draft_by' => $uid], 'id=?', [(int) $d['id']]);
    Audit::log('hr.company_doc.unpublish', 'company_doc', (int) $d['id'], ['title' => $d['title'], 'version' => (int) $d['version']]); }

  public static function versions(int $id): array { return DB::all('SELECT v.id, v.version, v.title, v.note, v.created_at, v.user_id, u.name AS user_name FROM company_document_versions v LEFT JOIN users u ON u.id=v.user_id WHERE v.document_id=? ORDER BY v.version DESC', [$id]); }
  public static function version(int $id, int $vid): ?array { return DB::first('SELECT v.*, u.name AS user_name FROM company_document_versions v LEFT JOIN users u ON u.id=v.user_id WHERE v.id=? AND v.document_id=?', [$vid, $id]); }

  /** Copy an old version into the working copy; the live document changes only when it is published again. */
  public static function restore(array $d, array $v, int $uid): void {
    $w = self::working($d); $w['title'] = $v['title']; $w['description'] = (string) $v['description'];
    self::saveDraft($d, $w, (string) $v['body_html'], (int) $d['draft_rev'], true, $uid);
    Audit::log('hr.company_doc.restore', 'company_doc', (int) $d['id'], ['title' => $v['title'], 'version' => (int) $v['version']]); }

  /** Remember that this person opened the current version (not while a super admin is logged in as them). */
  public static function markRead(array $d, int $uid): void {
    if ($d['status'] !== 'published' || Auth::impersonator()) { return; }
    DB::query('INSERT INTO company_document_reads (document_id, user_id, version, read_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE version=VALUES(version), read_at=VALUES(read_at)', [(int) $d['id'], $uid, (int) $d['version'], date('Y-m-d H:i:s')]); }

  /** One status word for the viewer: [key, label, colour]. $d needs my_ack, read_at and read_version. */
  public static function status(array $d): array {
    if ($d['status'] === 'draft') { return ['draft', 'Draft', 'gray']; }
    if ((int) $d['requires_ack'] && !$d['my_ack']) { return ['todo', 'To read', 'lemon']; }
    $since = $d['published_at'] ?? $d['updated_at'] ?? $d['created_at'];
    if ($d['read_at'] && (int) $d['read_version'] < (int) $d['version'] && !$d['my_ack']) { return ['new', 'Updated', 'sky']; }
    if ($d['read_at'] || $d['my_ack']) { return ['read', 'Read', 'mint']; }
    return $since && strtotime((string) $since) > time() - self::NEW_DAYS * 86400 ? ['new', 'New', 'lav'] : ['none', '', '']; }

  /** Who a person can contact when they disagree with a document: [key => [label, names, [user ids]]]. Never themselves, only active accounts. */
  public static function contacts(array $u): array {
    $m = !empty($u['manager_id']) && (int) $u['manager_id'] !== (int) $u['id'] ? DB::first("SELECT id, name FROM users WHERE id=? AND status='active'", [(int) $u['manager_id']]) : null;
    $a = DB::pairs("SELECT u.id, u.name FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug='super_admin' AND u.status='active' AND u.id<>? ORDER BY u.name", [(int) $u['id']]);
    return array_filter(['manager' => $m ? ['My manager', $m['name'], [(int) $m['id']]] : null, 'admin' => $a ? ['Admin', implode(', ', $a), array_map('intval', array_keys($a))] : null]); }

  /** Send a disagreement to the chosen people. The activity log keeps who was contacted, never the message. */
  public static function contact(array $d, array $u, string $to, array $ids, string $message): void {
    $url = $d['source'] === 'written' ? '/hr/documents/'.$d['id'] : '/hr/documents#doc-'.$d['id'];
    foreach ($ids as $id) { Notify::user($id, $u['name'].' disagrees with: '.$d['title'], $message, $url, false, 'message'); }
    Audit::log('hr.company_doc.contact', 'company_doc', (int) $d['id'], ['title' => $d['title'], 'to' => $to]); }

  /** Headings with anchors: [html with ids, [[level, id, text], ...]]. */
  public static function toc(string $html): array {
    $list = [];
    $html = (string) preg_replace_callback('#<h([23])>(.*?)</h\1>#su', static function (array $m) use (&$list): string {
      $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<br>', ' ', $m[2])), ENT_QUOTES | ENT_HTML5, 'UTF-8'))); $id = 's-'.(count($list) + 1); $list[] = [(int) $m[1], $id, $t];
      return '<h'.$m[1].' id="'.$id.'">'.$m[2].'</h'.$m[1].'>'; }, $html);
    return [$html, $list]; }

  /** Remove a document with its files and generated PDFs (rows in other tables go with their foreign keys). */
  public static function delete(array $d): void {
    $id = (int) $d['id'];
    $files = DB::column("SELECT id FROM files WHERE module='hr' AND entity_type='company_doc' AND entity_id=?", [$id]);
    DB::transaction(static function () use ($id, $d): void {
      DB::delete('company_documents', 'id=?', [$id]);
      Audit::log('hr.company_doc.delete', 'company_doc', $id, ['title' => $d['title']]); });
    foreach (array_unique(array_filter([...array_map('intval', $files), (int) $d['file_id']])) as $f) { Storage::remove($f); }
    DocPdf::forget($id); }

  /** May a person open a file of a company document? Managers: all; others: the uploaded file or an image of the published text. */
  public static function fileVisible(int $id, array $file, array $user, string $mode): bool {
    if (self::canManage($user)) { return true; }
    if ($mode === 'delete' || !Gate::allows('hr.company_docs.view', $user)) { return false; }
    if (!$file) { return (bool) DB::value("SELECT 1 FROM company_documents WHERE id=? AND status='published'", [$id]); }
    $fid = (int) ($file['id'] ?? 0);
    return (bool) DB::value("SELECT 1 FROM company_documents WHERE id=? AND status='published' AND (file_id=? OR body_html LIKE ? OR body_html LIKE ?)", [$id, $fid, '%/files/'.$fid.'/view"%', '%/files/'.$fid.'"%']); } }
