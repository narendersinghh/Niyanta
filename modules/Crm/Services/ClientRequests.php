<?php
namespace Modules\Crm\Services;
use Core\{AlreadyDone, Audit, DB, Gate, Notify, ValidationException};
use Modules\Projects\Services\{Folders, ProjectAccess as PA, TaskWrite};

/**
 * Requests clients sent through their private page, for the team. Who sees one: people who see the client, and people who manage tasks
 * in its project. Once a task was made the state follows the task (STATE), nothing has to be kept in step.
 */
final class ClientRequests {
  /** State of a request r with its task t (LEFT JOIN): new, accepted (in progress), done or declined. A deleted task makes it new again. */
  public const STATE = "(CASE WHEN r.status<>'accepted' THEN r.status WHEN t.id IS NULL THEN 'new' WHEN t.status='done' THEN 'done' ELSE 'accepted' END)";
  public const STATES = ['new' => 'New', 'accepted' => 'In progress', 'done' => 'Done', 'declined' => 'Declined'];
  /** Permissions that open the page (any of them). */
  public const PERMS = ['crm.clients.view', 'projects.tasks.manage'];
  private const FROM = ' FROM client_requests r JOIN clients c ON c.id=r.client_id LEFT JOIN tasks t ON t.id=r.task_id LEFT JOIN projects p ON p.id=r.project_id';

  /** SQL condition for the sent requests a person may see: [sql, params]. */
  public static function scope(array $u): array {
    $or = []; $p = [];
    if (feature_on('clients') && Gate::allows('crm.clients.view', $u)) { [$w, $x] = ClientAccess::where($u, 'r.client_id'); $or[] = $w; array_push($p, ...$x); }
    if (feature_on('projects') && Gate::allows('projects.tasks.manage', $u)) { [$w, $x] = PA::scope($u, 'r.project_id'); $or[] = '(r.project_id IS NOT NULL AND '.$w.')'; array_push($p, ...$x); }
    return [$or ? '(r.sent_at IS NOT NULL AND ('.implode(' OR ', $or).'))' : '1=0', $p]; }

  public static function find(array $u, int $id): ?array {
    [$w, $p] = self::scope($u);
    return $id > 0 ? DB::first('SELECT r.*, c.name AS client, c.company, c.status AS client_status, p.id AS pid, p.name AS project, p.client_id AS project_client, '.self::STATE.' AS state'.self::FROM." WHERE r.id=? AND $w", [$id, ...$p]) : null; }

  /** One page of requests with their files. $f: state, client, project; recent: open ones first and, of the others, only the last two weeks (cards on client and project pages). */
  public static function page(array $u, array $f, int $per = 20): array {
    [$w, $p] = self::scope($u);
    [$fw, $fp] = self::filter($f);
    $st = isset(self::STATES[$f['state'] ?? '']) ? ' AND '.self::STATE."='".$f['state']."'" : (empty($f['recent']) ? '' : " AND (r.sent_at>'".date('Y-m-d H:i:s', time() - 14 * 86400)."' OR ".self::STATE." IN ('new','accepted'))");
    $page = DB::paginate('SELECT r.id, r.client_id, r.project_id, r.body, r.task_id, r.decline_note, r.decided_at, r.sent_at, c.name AS client, c.company, c.logo, p.name AS project, t.title AS task, t.status AS task_status, d.name AS decided, '.self::STATE.' AS state'.self::FROM." LEFT JOIN users d ON d.id=r.decided_by WHERE $w$fw$st ORDER BY ".(empty($f['recent']) ? '' : 'FIELD('.self::STATE.",'accepted','new') DESC, ").'r.sent_at DESC, r.id DESC', [...$p, ...$fp], $per);
    $files = self::files(array_column($page['items'], 'id'));
    foreach ($page['items'] as &$r) { $r['files'] = $files[$r['id']] ?? []; }
    unset($r);
    return $page; }

  /** Requests for AI apps, without files: [total, rows]. */
  public static function slice(array $u, string $state, int $limit, int $offset): array {
    [$w, $p] = self::scope($u); $st = isset(self::STATES[$state]) ? ' AND '.self::STATE."='".$state."'" : '';
    return [(int) DB::value('SELECT COUNT(*)'.self::FROM." WHERE $w$st", $p), DB::all('SELECT r.id, r.body, r.task_id, r.sent_at, c.name AS client, p.name AS project, t.title AS task, (SELECT COUNT(*) FROM client_request_files x WHERE x.request_id=r.id) AS files, '.self::STATE.' AS state'.self::FROM." WHERE $w$st ORDER BY r.sent_at DESC, r.id DESC LIMIT $limit OFFSET $offset", $p)]; }

  private static function filter(array $f): array {
    $w = ''; $p = [];
    foreach (['client', 'project'] as $k) { if (!empty($f[$k])) { $w .= " AND r.{$k}_id=?"; $p[] = (int) $f[$k]; } }
    return [$w, $p]; }

  /** Requests per state for the tabs. */
  public static function counts(array $u, array $f = []): array {
    [$w, $p] = self::scope($u); [$fw, $fp] = self::filter($f);
    return array_map('intval', DB::pairs('SELECT '.self::STATE.' AS rq_state, COUNT(*)'.self::FROM." WHERE $w$fw GROUP BY rq_state", [...$p, ...$fp])) + array_fill_keys(array_keys(self::STATES), 0); }

  /** New requests this person sees (menu badge, dashboard). */
  public static function waiting(array $u): int {
    if (!ClientLink::on()) { return 0; }
    [$w, $p] = self::scope($u);
    return $w === '1=0' ? 0 : (int) DB::value('SELECT COUNT(*) FROM client_requests r LEFT JOIN tasks t ON t.id=r.task_id'." WHERE r.status IN ('new','accepted') AND ".self::STATE."='new' AND $w", $p); }

  /** All new requests with the managers of their clients, to count for many people without a query each (openFor). */
  public static function allOpen(): array {
    if (!ClientLink::on()) { return []; }
    $rows = DB::all('SELECT r.id, r.client_id, r.project_id FROM client_requests r LEFT JOIN tasks t ON t.id=r.task_id'." WHERE r.status IN ('new','accepted') AND r.sent_at IS NOT NULL AND ".self::STATE."='new'"); $m = [];
    $ids = array_values(array_unique(array_column($rows, 'client_id')));
    foreach ($ids ? DB::all('SELECT client_id, user_id FROM client_managers WHERE client_id IN '.DB::in($ids), $ids) : [] as $x) { $m[(int) $x['client_id']][(int) $x['user_id']] = true; }
    return array_map(static fn ($r) => ['project' => (int) $r['project_id'], 'managers' => $m[(int) $r['client_id']] ?? []], $rows); }

  /** How many of allOpen() this person sees (the rule of scope()). $projects: null = all projects, else [id => true]. */
  public static function openFor(array $u, array $open, ?array $projects): int {
    if (!$open) { return 0; }
    $crm = feature_on('clients') && Gate::allows('crm.clients.view', $u); $all = $crm && ClientAccess::unrestricted($u); $tasks = feature_on('projects') && Gate::allows('projects.tasks.manage', $u);
    return count(array_filter($open, static fn ($r) => $all || ($crm && isset($r['managers'][(int) $u['id']])) || ($tasks && $r['project'] && ($projects === null || isset($projects[$r['project']]))))); }

  /** Files of requests: [request id => rows]. */
  public static function files(array $ids): array {
    $out = [];
    foreach ($ids ? DB::all('SELECT x.request_id, f.id, f.original_name, f.mime, f.size FROM client_request_files x JOIN files f ON f.id=x.file_id WHERE x.request_id IN '.DB::in($ids).' ORDER BY f.id', array_values($ids)) : [] as $f) { $out[$f['request_id']][] = $f; }
    return $out; }

  /** The request behind a task with its files (task page; the reader sees the project, so also its files), or null. */
  public static function forTask(int $task): ?array {
    if (!ClientLink::on() || !($r = DB::first('SELECT r.id, r.sent_at, c.name AS client FROM client_requests r JOIN clients c ON c.id=r.client_id WHERE r.task_id=? ORDER BY r.id LIMIT 1', [$task]))) { return null; }
    return $r + ['files' => self::files([(int) $r['id']])[$r['id']] ?? []]; }

  /** May this person decline a request or mark it done? People who edit the client or manage tasks of its project. */
  public static function canAnswer(array $u, array $r): bool {
    return (Gate::allows('crm.clients.manage', $u) && ClientAccess::canSee($u, (int) $r['client_id'])) || ($r['project_id'] && PA::canManageTasks($u, (int) $r['project_id'])); }

  /** Projects a task for this request can go to: its own, else open projects of the same client and internal ones (never another client's). */
  public static function projects(array $u, array $r): array {
    if (!feature_on('projects') || !Gate::allows('projects.tasks.manage', $u)) { return []; }
    [$w, $p] = PA::scope($u);
    if ($r['project_id']) { $own = DB::pairs("SELECT p.id, p.name FROM projects p WHERE p.id=? AND (p.client_id=? OR p.client_id IS NULL) AND $w", [(int) $r['project_id'], (int) $r['client_id'], ...$p]); if ($own) { return $own; } }
    return DB::pairs("SELECT p.id, p.name FROM projects p WHERE (p.client_id=? OR p.client_id IS NULL) AND p.status IN ('active','on_hold') AND $w ORDER BY p.client_id IS NULL, p.name", [(int) $r['client_id'], ...$p]); }

  /** First words of the text as a task title. */
  public static function title(array $r): string {
    $t = trim(preg_replace('/\s+/u', ' ', strtok(trim((string) $r['body']), "\n") ?: '') ?? '');
    if ($t === '') { return 'Files from '.$r['client']; }
    if (preg_match('/^(.{12,80}?[.!?])\s/u', $t, $m)) { $t = rtrim($m[1], '.'); }
    return mb_strlen($t) <= 80 ? $t : rtrim(preg_replace('/\s+\S*$/u', '', mb_substr($t, 0, 80)) ?? '', ' ,;:-').'…'; }

  /** Lock an open request for a decision; a second person gets a note instead of a second answer. */
  private static function open(int $id): void {
    $s = DB::value('SELECT '.self::STATE.' FROM client_requests r LEFT JOIN tasks t ON t.id=r.task_id WHERE r.id=? FOR UPDATE', [$id]);
    if ($s !== 'new') { throw new AlreadyDone($s === 'declined' ? 'This request was already declined.' : ($s === 'done' ? 'This request is already done.' : 'There is already a task for this request.')); } }

  /** Make the task ($in: title, project_id, assignee_id, due_date) and put files that had no project into it. $r: find(). Returns the task id. */
  public static function makeTask(array $u, array $r, array $in): int {
    $pid = (int) ($in['project_id'] ?? 0) ?: (int) $r['project_id'];
    if (!$pid || !isset(self::projects($u, $r)[$pid]) || !PA::canManageTasks($u, $pid)) { throw new ValidationException(['project_id' => 'Choose a project for this task.']); }
    $id = (int) $r['id'];
    $text = trim((string) $r['body']);
    $tid = DB::transaction(static function () use ($id, $r, $pid, $in, $text, $u) {
      self::open($id);
      $tid = TaskWrite::create($pid, ['title' => trim((string) ($in['title'] ?? '')) ?: self::title($r), 'description' => ($text !== '' ? $text."\n\n" : '').'Request from '.$r['client'].', '.fdate($r['sent_at']), 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => $in['assignee_id'] ?? '', 'due_date' => $in['due_date'] ?? '',
        'billable' => DB::value("SELECT billing_type<>'non_billable' FROM projects WHERE id=?", [$pid]) ? '1' : '0'], (int) $u['id']);
      self::set($id, ['status' => 'accepted', 'task_id' => $tid, 'project_id' => $pid], (int) $u['id']);
      if (DB::value("SELECT 1 FROM files WHERE module='crm' AND entity_type='client_request' AND entity_id=? LIMIT 1", [$id])) {
        DB::update('files', ['module' => 'projects', 'entity_type' => 'project', 'entity_id' => $pid, 'folder_id' => Folders::inbox($pid)], "module='crm' AND entity_type='client_request' AND entity_id=?", [$id]); }
      return $tid; });
    Audit::log('crm.client_request.task', 'client', (int) $r['client_id'], ['request_id' => $id, 'task_id' => $tid, 'project_id' => $pid]);
    return $tid; }

  /** Decline (with an optional text the client reads) or mark as done without a task. $r: find(). */
  public static function close(array $u, array $r, string $status, string $note = ''): void {
    $note = trim($note);
    if (mb_strlen($note) > 500) { throw new ValidationException(['note' => 'Use at most 500 characters.']); }
    DB::transaction(static function () use ($r, $status, $note, $u) {
      self::open((int) $r['id']);
      self::set((int) $r['id'], ['status' => $status, 'task_id' => null, 'decline_note' => $status === 'declined' && $note !== '' ? $note : null], (int) $u['id']); });
    Audit::log('crm.client_request.'.$status, 'client', (int) $r['client_id'], ['request_id' => (int) $r['id']]); }

  private static function set(int $id, array $d, int $uid): void { $now = date('Y-m-d H:i:s'); DB::update('client_requests', $d + ['decided_by' => $uid, 'decided_at' => $now, 'updated_at' => $now], 'id=?', [$id]); }

  /** Who hears about a new request: the project manager, else the client's managers, else people who see all clients; only people who can open it. */
  public static function recipients(array $r): array {
    $cols = 'SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id';
    $steps = [fn () => $r['project_id'] ? DB::all($cols." JOIN projects p ON p.manager_id=u.id WHERE p.id=? AND u.status='active'", [(int) $r['project_id']]) : [],
      fn () => DB::all($cols." JOIN client_managers cm ON cm.user_id=u.id WHERE cm.client_id=? AND u.status='active'", [(int) $r['client_id']]),
      fn () => ($ids = array_column(Gate::usersWith('crm.clients.view_all'), 'id')) ? DB::all($cols.' WHERE u.id IN '.DB::in($ids), $ids) : []];
    foreach ($steps as $get) { if ($to = array_filter($get(), static fn ($u) => Gate::any(self::PERMS, $u) && self::find($u, (int) $r['id']))) { return array_map('intval', array_column($to, 'id')); } }
    return []; }

  /** One notification per person for a request that has arrived. */
  public static function announce(int $id): void {
    $r = DB::first('SELECT r.id, r.client_id, r.project_id, r.body, c.name AS client, p.name AS project, (SELECT COUNT(*) FROM client_request_files x WHERE x.request_id=r.id) AS files FROM client_requests r JOIN clients c ON c.id=r.client_id LEFT JOIN projects p ON p.id=r.project_id WHERE r.id=?', [$id]);
    if (!$r) { return; }
    $body = implode(' · ', array_filter([$r['body'] ? '“'.str_limit(preg_replace('/\s+/u', ' ', $r['body']), 120).'”' : '', $r['files'] ? plural((int) $r['files'], 'file') : '', (string) $r['project']]));
    foreach (self::recipients($r) as $uid) { Notify::user($uid, $r['client'].' sent a request', $body, '/client-requests?r='.$id.'#r'.$id, false, 'message'); } } }
