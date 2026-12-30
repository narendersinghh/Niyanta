<?php
namespace Modules\Projects\Services;
use Core\{Auth, DB, Storage, ValidationException};

/**
 * Folders for project files (one level; files.folder_id NULL = no folder). A folder with client_visible is shown on the client's
 * private page, so every reader of that page goes through visibleTo(). The inbox ("From client") takes what clients send.
 * Access to the project is the caller's check.
 */
final class Folders {
  public const INBOX = 'From client';
  private const MEDIA = "(f.mime IN ('image/png','image/jpeg','image/webp','image/gif') OR f.mime LIKE 'video/%')";

  /** Folders of a project with file count and size, the client's inbox first. */
  public static function all(int $project): array {
    return DB::all("SELECT d.*, COUNT(f.id) AS n, COALESCE(SUM(f.size),0) AS size FROM project_folders d LEFT JOIN files f ON f.folder_id=d.id AND f.module='projects' AND f.entity_type='project' WHERE d.project_id=? GROUP BY d.id ORDER BY d.is_inbox DESC, d.name", [$project]); }

  public static function find(int $project, int $id): ?array { return $id > 0 ? DB::first('SELECT * FROM project_folders WHERE id=? AND project_id=?', [$id, $project]) : null; }

  /** The folder asked for, null for "no folder"; a folder of another project is refused. */
  public static function chosen(int $project, int $id): ?array { return $id <= 0 ? null : self::find($project, $id) ?? throw new ValidationException(['folder_id' => 'This folder does not exist any more.']); }

  private static function name(int $project, string $name, int $id = 0): string {
    $name = trim(preg_replace('/[\p{Cc}\s]+/u', ' ', $name) ?? '');
    if ($name === '') { throw new ValidationException(['name' => 'Enter a folder name.']); }
    if (mb_strlen($name) > 80) { throw new ValidationException(['name' => 'Use at most 80 characters.']); }
    if (DB::value('SELECT 1 FROM project_folders WHERE project_id=? AND name=? AND id<>?', [$project, $name, $id])) { throw new ValidationException(['name' => 'There is already a folder with this name.']); }
    return $name; }

  public static function create(int $project, string $name, bool $visible, ?int $uid = null): int {
    return DB::insert('project_folders', ['project_id' => $project, 'name' => self::name($project, $name), 'client_visible' => (int) $visible, 'created_by' => $uid ?? Auth::id(), 'created_at' => date('Y-m-d H:i:s')]); }

  public static function save(array $folder, string $name, bool $visible): void {
    DB::update('project_folders', ['name' => self::name((int) $folder['project_id'], $name, (int) $folder['id']), 'client_visible' => (int) $visible], 'id=?', [(int) $folder['id']]); }

  /** Delete a folder; its files stay in the project, without a folder. Returns how many. */
  public static function delete(array $folder): int {
    return DB::transaction(static function () use ($folder) {
      $n = DB::query('UPDATE files SET folder_id=NULL WHERE folder_id=?', [(int) $folder['id']])->rowCount();
      DB::delete('project_folders', 'id=?', [(int) $folder['id']]);
      return $n; }); }

  /** Move files of the project into a folder (null: no folder). $owner: only files this person uploaded. Returns how many. */
  public static function move(int $project, array $ids, ?array $folder, ?int $owner = null): int {
    $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($ids, 'is_scalar')))));
    if (!$ids) { return 0; }
    return DB::query("UPDATE files SET folder_id=? WHERE module='projects' AND entity_type='project' AND entity_id=? AND id IN ".DB::in($ids).($owner ? ' AND uploaded_by=?' : ''), [$folder ? (int) $folder['id'] : null, $project, ...$ids, ...($owner ? [$owner] : [])])->rowCount(); }

  /** The folder for what the client sends, made when first needed. A folder the team named the same but keeps to itself is not used. */
  public static function inbox(int $project): int {
    if ($id = DB::value('SELECT id FROM project_folders WHERE project_id=? AND is_inbox=1 ORDER BY id LIMIT 1', [$project])) { return (int) $id; }
    if ($id = DB::value('SELECT id FROM project_folders WHERE project_id=? AND name=? AND client_visible=1', [$project, self::INBOX])) { DB::update('project_folders', ['is_inbox' => 1], 'id=?', [(int) $id]); return (int) $id; }
    for ($i = 1; $i < 50; $i++) {
      $name = self::INBOX.($i > 1 ? ' ('.$i.')' : '');
      if (DB::query('INSERT IGNORE INTO project_folders (project_id, name, client_visible, is_inbox, created_at) VALUES (?,?,1,1,?)', [$project, $name, date('Y-m-d H:i:s')])->rowCount()) { return (int) DB::value('SELECT id FROM project_folders WHERE project_id=? AND name=?', [$project, $name]); }
      /* the name is taken: by another upload a moment ago (use that one) or by a folder of the team (next number) */
      if ($id = DB::value('SELECT id FROM project_folders WHERE project_id=? AND is_inbox=1 ORDER BY id LIMIT 1', [$project])) { return (int) $id; } }
    throw new \RuntimeException('No free folder name'); }

  /** The project got another client: what the old client could see is closed for the new one, and nothing more lands in the old inbox. */
  public static function closeToClient(int $project): void { DB::query('UPDATE project_folders SET client_visible=0, is_inbox=0 WHERE project_id=?', [$project]); }

  /** One page of project files: a folder, the files without a folder, or ($q or $kind) a search in the whole project. */
  public static function files(int $project, ?array $folder, string $q = '', string $kind = '', int $per = 48): array {
    $sql = "SELECT f.id, f.original_name, f.mime, f.size, f.category, f.created_at, f.uploaded_by, f.folder_id, u.name AS uploader, d.name AS folder FROM files f LEFT JOIN users u ON u.id=f.uploaded_by LEFT JOIN project_folders d ON d.id=f.folder_id WHERE f.module='projects' AND f.entity_type='project' AND f.entity_id=?"; $p = [$project];
    if ($folder) { $sql .= ' AND f.folder_id=?'; $p[] = (int) $folder['id']; } elseif ($q === '' && $kind === '') { $sql .= ' AND f.folder_id IS NULL'; }
    if ($q !== '') { $sql .= ' AND f.original_name LIKE ?'; $p[] = DB::like($q); }
    if ($kind !== '') { $sql .= ' AND '.($kind === 'media' ? '' : 'NOT ').self::MEDIA; }
    return DB::paginate($sql.' ORDER BY '.self::MEDIA.' DESC, f.id DESC', $p, $per); }

  /** Can this server and setting take the file? Checked before it is stored. */
  public static function checkRoom(int $bytes): void { if (!Storage::room($bytes)) { throw new ValidationException(['file' => 'There is no space left on the server for this file. Please tell the administrator.']); } } }
