<?php
namespace Modules\Crm\Services;
use Core\{Audit, DB, HttpException, RateLimiter, Storage, ValidationException};
use Modules\Projects\Services\Folders;

/**
 * What a client can see and send on the private page. Every query starts from the client id of the link, and files are found only
 * through folder -> project -> client: never add tasks, people, hours, prices, comments or other files here.
 */
final class Portal {
  /** Per link and day. */
  public const DAY = ['requests' => 50, 'files' => 300, 'mb' => 3072];
  /** Everything a client may keep here through the link, in GB; deleting files makes room again. */
  public const TOTAL_GB = 20;
  public const TEXT = 5000;
  public const VIA = ['source' => 'client link'];
  /** Open projects of the client, the ones a request can be for. */
  public static function projects(int $client): array {
    return feature_on('projects') ? DB::pairs("SELECT id, name FROM projects WHERE client_id=? AND status IN ('active','on_hold') ORDER BY FIELD(status,'active','on_hold'), name", [$client]) : []; }

  private const FOLDERS = 'FROM project_folders d JOIN projects p ON p.id=d.project_id AND p.client_id=? WHERE d.client_visible=1';

  /** Folders shown to the client, with the number of files. */
  public static function folders(int $client): array {
    return feature_on('projects') ? DB::all("SELECT d.id, d.name, d.is_inbox, d.project_id, p.name AS project, (SELECT COUNT(*) FROM files f WHERE f.folder_id=d.id AND f.module='projects' AND f.entity_type='project' AND f.entity_id=p.id) AS n ".self::FOLDERS.' ORDER BY p.id DESC, d.is_inbox, d.name', [$client]) : []; }

  public static function folder(int $client, int $id): ?array {
    return feature_on('projects') ? DB::first('SELECT d.id, d.name, d.is_inbox, d.project_id, p.name AS project, p.status '.self::FOLDERS.' AND d.id=?', [$client, $id]) : null; }

  public static function folderName(array $d): string { return $d['is_inbox'] ? 'Sent by you' : $d['name']; }

  /** One page of files of a folder from folder(). */
  public static function files(array $folder): array {
    return DB::paginate("SELECT f.id, f.original_name, f.mime, f.size, f.created_at FROM files f WHERE f.module='projects' AND f.entity_type='project' AND f.entity_id=? AND f.folder_id=? ORDER BY (f.mime LIKE 'image/%' OR f.mime LIKE 'video/%') DESC, f.id DESC", [(int) $folder['project_id'], (int) $folder['id']], 48); }

  /** A file the client may open: in a folder shown to the client, in a project of this client. */
  public static function file(int $client, int $id): ?array {
    return feature_on('projects') ? DB::first("SELECT f.id, f.original_name, f.mime, f.disk_path FROM files f JOIN project_folders d ON d.id=f.folder_id AND d.client_visible=1 JOIN projects p ON p.id=d.project_id AND p.client_id=? WHERE f.id=? AND f.module='projects' AND f.entity_type='project' AND f.entity_id=p.id", [$client, $id]) : null; }

  /** Requests of the client, newest first; the project is named only while it is still theirs. */
  public static function requests(int $client, int $limit = 20): array {
    return DB::all('SELECT r.id, r.body, r.decline_note, r.sent_at, p.name AS project, '.ClientRequests::STATE.' AS state, (SELECT COUNT(*) FROM client_request_files x WHERE x.request_id=r.id) AS files FROM client_requests r LEFT JOIN tasks t ON t.id=r.task_id LEFT JOIN projects p ON p.id=r.project_id AND p.client_id=r.client_id WHERE r.client_id=? AND r.sent_at IS NOT NULL ORDER BY r.sent_at DESC, r.id DESC LIMIT '.$limit, [$client]); }

  private static function limit(int $client, string $what, int $by, string $msg): void {
    if (!RateLimiter::hit('portal-day:'.$what.':'.$client, self::DAY[$what], 86400, $by)) { throw new ValidationException(['file' => $msg]); } }

  /** Plain text of the client: line breaks kept, control characters dropped. */
  private static function text(string $t): string {
    $t = trim(preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/', '', str_replace(["\r\n", "\r"], "\n", $t)) ?? '');
    if (mb_strlen($t) > self::TEXT) { throw new ValidationException(['text' => 'This text is too long. Please use at most '.number_format(self::TEXT).' characters, or send it as a file.']); }
    return $t; }

  /** Start a request ($files: files will follow); it reaches the team with send(). Returns its id. */
  public static function create(array $client, string $text, int $project, int $folder, bool $files): int {
    $cid = (int) $client['id'];
    $text = self::text($text);
    if ($text === '' && !$files) { throw new ValidationException(['text' => 'Write what you need or add a file.']); }
    if ($folder) {
      $d = self::folder($cid, $folder);
      if (!$d || ($project && (int) $d['project_id'] !== $project)) { throw new ValidationException(['folder_id' => 'Please choose a folder of this project.']); }
      $project = (int) $d['project_id']; }
    if ($project && !isset(self::projects($cid)[$project])) { throw new ValidationException(['project_id' => 'Please choose a project from the list.']); }
    self::limit($cid, 'requests', 1, 'You have sent many requests today. Please try again tomorrow, or contact us directly.');
    $now = date('Y-m-d H:i:s');
    return DB::insert('client_requests', ['client_id' => $cid, 'project_id' => $project ?: null, 'folder_id' => $folder ?: null, 'body' => $text !== '' ? $text : null, 'created_at' => $now, 'updated_at' => $now]); }

  /** Bytes of all files the client sent through the link. */
  private static function stored(int $client): int { return (int) DB::value('SELECT SUM(f.size) FROM client_requests r JOIN client_request_files x ON x.request_id=r.id JOIN files f ON f.id=x.file_id WHERE r.client_id=?', [$client]); }

  /** Add one uploaded file to a request the client started today. Returns the file id. */
  public static function addFile(array $client, int $request, array $file): int {
    $cid = (int) $client['id'];
    $r = DB::first("SELECT id, project_id, folder_id FROM client_requests WHERE id=? AND client_id=? AND status='new' AND created_at>?", [$request, $cid, date('Y-m-d H:i:s', time() - 86400)]) ?? throw new HttpException(404);
    if (($file['error'] ?? 0) === UPLOAD_ERR_OK) {
      if (!Storage::room((int) $file['size']) || self::stored($cid) + (int) $file['size'] > self::TOTAL_GB * 1073741824) { throw new ValidationException(['file' => 'We cannot take this file right now. Please contact us directly.']); }
      $msg = 'You have sent a lot today. Please send the rest tomorrow, or contact us directly.';
      self::limit($cid, 'files', 1, $msg);
      self::limit($cid, 'mb', max(1, (int) ceil((int) $file['size'] / 1048576)), $msg); }
    /* the project may have changed since the request was started: files never land in a project that is not theirs */
    $pid = (int) $r['project_id'];
    if ($pid && !DB::value('SELECT 1 FROM projects WHERE id=? AND client_id=?', [$pid, $cid])) { $pid = 0; }
    $folder = $pid ? ($r['folder_id'] && self::folder($cid, (int) $r['folder_id']) ? (int) $r['folder_id'] : Folders::inbox($pid)) : null;
    $id = Storage::attach($file, $pid ? 'projects' : 'crm', $pid ? 'project' : 'client_request', $pid ?: $request, 'general', Storage::PROJECT, Storage::mediaMax(), ['folder_id' => $folder], self::VIA + ['client_id' => $cid]);
    DB::insert('client_request_files', ['request_id' => $request, 'file_id' => $id]);
    DB::update('client_requests', ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$request]);
    return $id; }

  /** Everything has arrived: hand the request to the team, once. $text: the words may have been changed while files were uploading. */
  public static function send(array $client, int $request, ?string $text = null): void {
    $cid = (int) $client['id'];
    $r = DB::first('SELECT id, sent_at, body, (SELECT COUNT(*) FROM client_request_files x WHERE x.request_id=r.id) AS files FROM client_requests r WHERE id=? AND client_id=?', [$request, $cid]) ?? throw new HttpException(404);
    if ($r['sent_at']) { return; }
    $text = $text === null ? (string) $r['body'] : self::text($text);
    if (!$r['files'] && $text === '') { throw new ValidationException(['file' => 'No file has arrived yet. Please try again.']); }
    if ($text !== (string) $r['body']) { DB::update('client_requests', ['body' => $text !== '' ? $text : null], 'id=? AND sent_at IS NULL', [$request]); }
    self::deliver($request, $cid, (int) $r['files']); }

  private static function deliver(int $request, int $cid, int $files): bool {
    $now = date('Y-m-d H:i:s');
    if (!DB::query('UPDATE client_requests SET sent_at=?, updated_at=? WHERE id=? AND sent_at IS NULL', [$now, $now, $request])->rowCount()) { return false; }
    Audit::log('crm.client_request.send', 'client', $cid, self::VIA + ['request_id' => $request, 'files' => $files]);
    ClientRequests::announce($request);
    return true; }

  /** Every 15 minutes: requests whose sender closed the page while files were uploading. With text or a file they are delivered, empty ones removed. */
  public static function finishOpen(): string {
    $rows = DB::all('SELECT r.id, r.client_id, r.body, COUNT(x.file_id) AS files FROM client_requests r LEFT JOIN client_request_files x ON x.request_id=r.id WHERE r.sent_at IS NULL AND r.updated_at<? GROUP BY r.id LIMIT 200', [date('Y-m-d H:i:s', time() - 3600)]);
    $n = $gone = 0;
    foreach ($rows as $r) {
      if ($r['files'] || (string) $r['body'] !== '') { $n += (int) self::deliver((int) $r['id'], (int) $r['client_id'], (int) $r['files']); }
      else { $gone += DB::delete('client_requests', 'id=? AND sent_at IS NULL AND NOT EXISTS (SELECT 1 FROM client_request_files x WHERE x.request_id=client_requests.id)', [(int) $r['id']]); } }
    return "delivered $n, removed $gone"; } }
