<?php
namespace Modules\Projects\Services;
use Core\{Audit, DB, Notify, ValidationException, Validator};

/**
 * Create and edit projects: one code path for the web form (ProjectController) and AI apps (MCP) with the same validation, members,
 * linked services, notifications and audit. Access (projects.manage and visibility, PA::canManageProject) is the caller's check.
 */
final class ProjectWrite {
  private const FIELDS = ['name', 'code', 'client_id', 'description', 'scope', 'deliverables', 'status', 'priority', 'start_date', 'deadline', 'budget', 'billing_type', 'hourly_rate', 'estimated_hours', 'color', 'manager_id'];

  /** A project's current values as form input (fields, members, service_ids main first), to change only some of them and save with update(). */
  public static function input(array $p): array {
    $in = array_map(static fn ($v) => $v === null ? '' : (string) $v, array_intersect_key($p, array_flip(self::FIELDS)));
    $in['members'] = array_map('intval', DB::column('SELECT user_id FROM project_members WHERE project_id=?', [(int) $p['id']]));
    $in['service_ids'] = ServiceCatalog::linkedIds((int) $p['id']);
    return $in; }

  /**
   * Validated fields and service ids [fields, service ids]. The first service is the main one (projects.service_id); with a service the
   * name may be empty: it becomes "<Client> – <Service>" (numbered when taken). $current: services already on the project (archived ones stay allowed).
   */
  public static function data(?int $id, array $in, array $current = []): array {
    $sids = ServiceCatalog::validIds($in['service_ids'] ?? [], $current);
    $main = $sids[0] ?? null;
    $d = Validator::make($in, ['name' => ($main ? 'nullable' : 'required').'|max:190', 'code' => 'nullable|max:30|regex:/^[A-Za-z0-9._-]+$/|unique:projects,code'.($id ? ",$id" : ''), 'client_id' => 'nullable|integer|exists:clients,id',
      'description' => 'nullable|max:20000', 'scope' => 'nullable|max:20000', 'deliverables' => 'nullable|max:20000', 'status' => 'required|in:'.implode(',', array_keys(ProjectService::STATUSES)), 'priority' => 'required|in:'.implode(',', array_keys(ProjectService::PRIORITIES)),
      'start_date' => 'nullable|date', 'deadline' => 'nullable|date', 'budget' => 'nullable|numeric|min:0|max:999999999999', 'billing_type' => 'required|in:'.implode(',', array_keys(ProjectService::BILLING)), 'hourly_rate' => 'nullable|numeric|min:0|max:99999999',
      'estimated_hours' => 'nullable|numeric|min:0|max:99999999', 'color' => 'required|in:'.implode(',', ProjectService::COLORS), 'manager_id' => 'nullable|integer|exists:users,id'], ['client_id' => 'Client', 'manager_id' => 'Project manager']);
    if ($d['start_date'] && $d['deadline'] && $d['deadline'] < $d['start_date']) { throw new ValidationException(['deadline' => 'Deadline must be on or after the start date.']); }
    if ($d['code'] !== null) { $d['code'] = strtoupper($d['code']); }
    $d['service_id'] = $main;
    if ($main) {
      $svc = DB::first('SELECT s.name, s.description, (SELECT c.name FROM clients c WHERE c.id=?) AS client_name FROM services s WHERE s.id=?', [(int) $d['client_id'], $main]);
      $auto = ServiceCatalog::projectName($svc['client_name'], $svc['name']);
      if ($d['name'] === null || (!$id && $d['name'] === $auto)) { $d['name'] = $id ? $auto : ServiceCatalog::uniqueNames([$auto])[0]; }
      if (!$id && $d['description'] === null) { $d['description'] = $svc['description']; } }
    return [$d, $sids]; }

  /** Active users among the given ids. */
  public static function memberIds(mixed $raw): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', array_filter((array) $raw, 'is_scalar')))));
    return $ids ? array_map('intval', DB::column("SELECT id FROM users WHERE status='active' AND id IN ".DB::in($ids), $ids)) : []; }

  /** New project from form input (members[], service_ids[] main first), with the ready tasks of its services unless ready_tasks is 0. Notifies the people added. Returns the project id. */
  public static function create(array $in, int $uid): int {
    [$d, $sids] = self::data(null, $in);
    $members = self::memberIds($in['members'] ?? []);
    $now = date('Y-m-d H:i:s');
    $ready = $sids && (string) ($in['ready_tasks'] ?? '1') !== '0' && in_array($d['status'], ['active', 'on_hold'], true);
    [$id, $added] = DB::transaction(static function () use ($d, $sids, $members, $uid, $now, $ready) {
      $id = DB::insert('projects', $d + ['completed_on' => $d['status'] === 'completed' ? substr($now, 0, 10) : null, 'created_by' => $uid, 'created_at' => $now, 'updated_at' => $now]);
      DB::insertMany('project_members', array_map(static fn ($m) => ['project_id' => $id, 'user_id' => $m, 'role' => null], $members));
      ServiceCatalog::setLinks($id, $sids, false);
      return [$id, $ready ? ReadyTasks::add([$id => ['name' => $d['name'], 'services' => $sids, 'start' => $d['start_date'] ?: substr($now, 0, 10), 'billable' => $d['billing_type'] !== 'non_billable', 'manager' => (int) $d['manager_id'], 'new' => true]], $uid) : []]; });
    ProjectAccess::flush();
    Audit::log('projects.project.create', 'project', $id, ['name' => $d['name'], 'members' => count($members)] + ($sids ? ['services' => $sids] : []) + ($added ? ['ready_tasks' => $added[$id]['tasks']] : []));
    self::notifyAdded($id, $d['name'], array_diff(array_unique([...$members, (int) $d['manager_id']]), array_keys($added[$id]['people'] ?? [])), $uid); /* people with tasks get one message, about their tasks */
    ReadyTasks::notify($added, $uid);
    return $id; }

  /**
   * Save a project from complete form input (the edit form, or input() with some values changed). Without service_ids the linked services
   * stay. Members added and a new manager are notified. Returns the changed field names (plus members / services).
   */
  public static function update(array $old, array $in, int $uid): array {
    $id = (int) $old['id'];
    $svcBefore = ServiceCatalog::linkedIds($id);
    $in += ['service_ids' => $svcBefore];
    [$d, $sids] = self::data($id, $in, [...$svcBefore, (int) ($old['service_id'] ?? 0)]);
    $members = self::memberIds($in['members'] ?? []);
    $before = array_map('intval', DB::column('SELECT user_id FROM project_members WHERE project_id=?', [$id]));
    if ($off = array_diff($before, $members)) { $members = [...$members, ...array_map('intval', DB::column("SELECT id FROM users WHERE status<>'active' AND id IN ".DB::in($off), array_values($off)))]; } /* the form cannot show them, so saving must not remove them */
    $svcChanged = $sids !== $svcBefore;
    $fin = $d['status'] !== 'completed' ? ['completed_on' => null] : ($old['status'] === 'completed' ? [] : ['completed_on' => date('Y-m-d')]);
    $newClient = (int) $d['client_id'] !== (int) $old['client_id'];
    DB::transaction(static function () use ($id, $d, $fin, $members, $before, $sids, $svcChanged, $newClient) {
      DB::update('projects', $d + $fin + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
      if ($newClient) { Folders::closeToClient($id); }
      if ($gone = array_values(array_diff($before, $members))) { DB::query('DELETE FROM project_members WHERE project_id=? AND user_id IN '.DB::in($gone), [$id, ...$gone]); }
      DB::insertMany('project_members', array_map(static fn ($m) => ['project_id' => $id, 'user_id' => $m, 'role' => null], array_values(array_diff($members, $before))));
      if ($svcChanged) { ServiceCatalog::setLinks($id, $sids, false); } });
    ProjectAccess::flush();
    $added = array_diff($members, $before);
    if ((int) $d['manager_id'] && (int) $d['manager_id'] !== (int) $old['manager_id']) { $added[] = (int) $d['manager_id']; }
    self::notifyAdded($id, $d['name'], array_unique($added), $uid);
    $changed = array_keys(array_diff_assoc(array_map('strval', array_diff_key($d, ['service_id' => 1])), array_map('strval', array_intersect_key($old, $d))));
    $mIn = array_values(array_diff($members, $before)); $mOut = array_values(array_diff($before, $members));
    Audit::log('projects.project.update', 'project', $id, ['changed' => $changed, 'members_added' => $mIn, 'members_removed' => $mOut] + ($svcChanged ? ['services_before' => $svcBefore, 'services_after' => $sids] : []));
    return [...$changed, ...($mIn || $mOut ? ['members'] : []), ...($svcChanged ? ['services'] : [])]; }

  /**
   * Set a project's linked services to $sids (validated, order kept, the first is the main service) outside the edit form, e.g. bulk
   * linking. Audited with $meta (e.g. source mcp); the project manager is told unless they made the change (Notify::muted silences it).
   * Returns false when nothing changed.
   */
  public static function linkServices(array $p, array $sids, int $uid, array $meta = []): bool {
    $id = (int) $p['id'];
    $before = ServiceCatalog::linkedIds($id);
    $sids = ServiceCatalog::validIds($sids, [...$before, (int) ($p['service_id'] ?? 0)]);
    if ($sids === $before && (int) ($p['service_id'] ?? 0) === (int) ($sids[0] ?? 0)) { return false; }
    DB::transaction(static fn () => ServiceCatalog::setLinks($id, $sids));
    Audit::log('projects.project.services', 'project', $id, ['before' => $before, 'after' => $sids] + $meta, $uid);
    $mgr = (int) ($p['manager_id'] ?? 0);
    if ($mgr && $mgr !== $uid && !Notify::isMuted()) {
      $ids = array_values(array_unique([...$sids, ...$before]));
      $names = DB::pairs('SELECT id, name FROM services WHERE id IN '.DB::in($ids), $ids);
      $lines = [...array_map(static fn ($s) => 'Added: '.$names[$s], array_diff($sids, $before)), ...array_map(static fn ($s) => 'Removed: '.$names[$s], array_diff($before, $sids))];
      Notify::user($mgr, 'Services changed on '.$p['name'], implode("\n", $lines ?: ['Main service: '.($sids ? $names[$sids[0]] : 'none')]), '/projects/'.$id, false, 'layers'); }
    return true; }

  private static function notifyAdded(int $id, string $name, array $uids, int $actor): void {
    foreach ($uids as $uid) { if ($uid && $uid !== $actor) { Notify::user($uid, 'You were added to project '.$name, 'Open the project to see tasks and milestones.', '/projects/'.$id, false, 'folder'); } } } }
