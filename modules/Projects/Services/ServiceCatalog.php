<?php
namespace Modules\Projects\Services;
use Core\{Audit, DB, ValidationException, Validator};

/**
 * Services the company sells (SEO, Website development...). A project is service work delivered to one client: "<Client> – <Service>".
 * A project may carry several services (project_service_links); projects.service_id is the main one (the first linked, kept in sync, NULL
 * without services), so older readers keep working. The optional default price is for reference only: it does not flow into quotations or invoices.
 */
final class ServiceCatalog {
  public const STATUSES = ['active' => 'Active', 'archived' => 'Archived'];
  /** Open work: a client + service pair with one of these projects is not created again by bulkCreate(). */
  public const OPEN = "('active','on_hold')";
  public const MAX_BULK = 200;

  /** Every service, active first then by name (one query; the list filter, pills and pickers all read from it). */
  public static function all(): array { return DB::all("SELECT id, name, description, price, color, status FROM services ORDER BY status='archived', name"); }

  /** Active services, plus the ids in $keep (a project's current ones, even when archived): [id => row]. */
  public static function options(array $keep = []): array {
    $keep = array_values(array_filter(array_map('intval', $keep)));
    return array_column(DB::all("SELECT id, name, description, color, status FROM services WHERE status='active'".($keep ? ' OR id IN '.DB::in($keep) : '').' ORDER BY name', $keep), null, 'id'); }

  /** Linked services of many projects, main service first then by name (one query): [project_id => [['id','name','color','status'], ...]]. */
  public static function linked(array $projectIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $projectIds))));
    if (!$ids) { return []; }
    $out = [];
    foreach (DB::all('SELECT l.project_id, s.id, s.name, s.color, s.status FROM project_service_links l JOIN services s ON s.id=l.service_id JOIN projects p ON p.id=l.project_id WHERE l.project_id IN '.DB::in($ids).' ORDER BY l.project_id, l.service_id<>p.service_id, s.name', $ids) as $r) { $out[(int) $r['project_id']][] = ['id' => (int) $r['id'], 'name' => $r['name'], 'color' => $r['color'], 'status' => $r['status']]; }
    return $out; }

  /** Linked service ids of one project, main first. */
  public static function linkedIds(int $projectId): array { return array_column(self::linked([$projectId])[$projectId] ?? [], 'id'); }

  /**
   * Link exactly $sids to the project, in order (the first is the main service); links not listed are removed. projects.service_id
   * follows unless $sync is false (the caller writes the project row itself). Validation and access are the caller's.
   */
  public static function setLinks(int $projectId, array $sids, bool $sync = true): void {
    $sids = array_values(array_unique(array_filter(array_map('intval', $sids))));
    DB::query('DELETE FROM project_service_links WHERE project_id=?'.($sids ? ' AND service_id NOT IN '.DB::in($sids) : ''), [$projectId, ...$sids]);
    $now = date('Y-m-d H:i:s');
    if ($sids) { $v = []; foreach ($sids as $s) { array_push($v, $projectId, $s, $now); } DB::query('INSERT IGNORE INTO project_service_links (project_id, service_id, created_at) VALUES '.implode(',', array_fill(0, count($sids), '(?,?,?)')), $v); }
    if ($sync) { DB::update('projects', ['service_id' => $sids[0] ?? null, 'updated_at' => $now], 'id=?', [$projectId]); } }

  /**
   * Validated, de-duplicated service ids for a project (order kept, the first is the main service). Archived services are refused
   * unless already linked ($current), so saving a project never detaches them. Throws ValidationException (field service_ids).
   */
  public static function validIds(mixed $raw, array $current = []): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', array_filter((array) $raw, 'is_scalar')))));
    if (!$ids) { return []; }
    if (count($ids) > 30) { throw new ValidationException(['service_ids' => 'Link at most 30 services to a project.']); }
    $rows = DB::pairs('SELECT id, status FROM services WHERE id IN '.DB::in($ids), $ids);
    foreach ($ids as $i) {
      if (!isset($rows[$i])) { throw new ValidationException(['service_ids' => 'Service #'.$i.' does not exist.']); }
      if ($rows[$i] !== 'active' && !in_array($i, array_map('intval', $current), true)) { throw new ValidationException(['service_ids' => 'Choose active services (service #'.$i.' is archived).']); } }
    return $ids; }

  /** Linked, open (active / on hold) and per-client counts per service (services page, one query): [service_id => row]. */
  public static function counts(): array { return array_column(DB::all('SELECT l.service_id, COUNT(*) AS total, SUM(p.status IN '.self::OPEN.') AS open, COUNT(DISTINCT p.client_id) AS clients FROM project_service_links l JOIN projects p ON p.id=l.project_id GROUP BY l.service_id'), null, 'service_id'); }

  /**
   * Data of the "New project" dialog: active services ($all: rows already read by the page), active clients and the "client:service" pairs
   * with an open project (the dialog warns before a second one) and the size of the ready task lists. $fixed [id, name, label]: a client page, only that client.
   */
  public static function newProject(?array $all = null, ?array $fixed = null): array {
    $crm = feature_on('clients'); $c = (int) ($fixed['id'] ?? 0);
    $svc = array_values(array_filter($all ?? self::options(), static fn ($s) => $s['status'] === 'active'));
    return ['crm' => $crm, 'fixed' => $fixed, 'services' => $svc, 'clients' => $crm && !$fixed ? self::clients() : [], 'ready' => ReadyTasks::totals(),
      'pairs' => $crm && $svc ? DB::column("SELECT DISTINCT CONCAT(p.client_id,':',l.service_id) FROM project_service_links l JOIN projects p ON p.id=l.project_id WHERE p.client_id IS NOT NULL AND p.status IN ".self::OPEN.($c ? ' AND p.client_id='.$c : '')) : []]; }

  /** Is the service used by any project (linked, or as a main service)? */
  public static function used(int $id): bool { return (bool) DB::value('SELECT 1 FROM project_service_links WHERE service_id=? UNION ALL SELECT 1 FROM projects WHERE service_id=? LIMIT 1', [$id, $id]); }

  /**
   * Add ($old null) or edit a service from form-style input (name, description, price, color). Names are unique ignoring case: a clash
   * names the existing service. 'tasks' (rows, see ReadyTasks::valid) replaces the ready task list. Audited. Returns the service id.
   */
  public static function save(?array $old, array $in, int $uid): int {
    $d = Validator::make($in, ['name' => 'required|max:120', 'description' => 'nullable|max:5000', 'price' => 'nullable|numeric|min:0|max:9999999999', 'color' => 'required|in:'.implode(',', ProjectService::COLORS)], ['name' => 'Service name', 'price' => 'Default price']);
    $id = (int) ($old['id'] ?? 0);
    if (isset($in['tasks'])) { ReadyTasks::valid($in['tasks']); }
    if ($dup = DB::first('SELECT id, name FROM services WHERE LOWER(name)=LOWER(?) AND id<>? LIMIT 1', [$d['name'], $id])) { throw new ValidationException(['name' => 'A service called "'.$dup['name'].'" already exists (service #'.$dup['id'].').']); }
    if ($d['price'] !== null) { $d['price'] = number_format((float) $d['price'], 2, '.', ''); }
    $now = date('Y-m-d H:i:s');
    if (!$old) {
      $id = DB::insert('services', $d + ['status' => 'active', 'created_by' => $uid, 'created_at' => $now, 'updated_at' => $now]);
      Audit::log('projects.service.create', 'service', $id, ['name' => $d['name']]);
      if (isset($in['tasks'])) { ReadyTasks::save($id, $in['tasks'], $uid); }
      return $id; }
    DB::update('services', $d + ['updated_at' => $now], 'id=?', [$id]);
    Audit::log('projects.service.update', 'service', $id, ['changed' => array_keys(array_diff_assoc(array_map('strval', $d), array_map('strval', array_intersect_key($old, $d))))]);
    if (isset($in['tasks'])) { ReadyTasks::save($id, $in['tasks'], $uid); }
    return $id; }

  /** Archive (hidden from pickers, projects keep it) or restore. Returns false when the status was already $to. */
  public static function setStatus(array $s, string $to): bool {
    if (!isset(self::STATUSES[$to])) { throw new ValidationException(['status' => 'Choose a valid status.']); }
    if ($to === $s['status']) { return false; }
    DB::update('services', ['status' => $to, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [(int) $s['id']]);
    Audit::log('projects.service.status', 'service', (int) $s['id'], ['before' => $s['status'], 'after' => $to]);
    return true; }

  /** Active clients for pickers: [id => ['name', 'label']] (label adds the company). */
  public static function clients(?int $keep = null): array {
    $out = [];
    foreach (DB::all("SELECT id, name, company FROM clients WHERE status<>'inactive' OR id=? ORDER BY name", [(int) $keep]) as $c) { $out[(int) $c['id']] = ['name' => $c['name'], 'label' => $c['name'].($c['company'] ? ', '.$c['company'] : '')]; }
    return $out; }

  /** Suggested project name: "<Client name> – <Service name>", or the service alone for internal work. */
  public static function projectName(?string $client, string $service): string { return mb_substr(($client !== null && $client !== '' ? $client.' – ' : '').$service, 0, 180); }

  /** Make each name unique against existing projects and each other by adding " (2)", " (3)"... One query for the whole list. */
  public static function uniqueNames(array $names): array {
    if (!$names) { return []; }
    $bases = array_values(array_unique($names));
    $w = implode(' OR ', array_fill(0, count($bases), '(name=? OR name LIKE ?)')); $p = [];
    foreach ($bases as $b) { array_push($p, $b, addcslashes($b, '%_\\').' (%)'); }
    $taken = array_fill_keys(array_map('mb_strtolower', DB::column("SELECT name FROM projects WHERE $w", $p)), true);
    $out = [];
    foreach ($names as $k => $n) {
      $c = $n; $i = 1;
      while (isset($taken[mb_strtolower($c)])) { $c = $n.' ('.(++$i).')'; }
      $taken[mb_strtolower($c)] = true; $out[$k] = $c; }
    return $out; }

  /**
   * One project per service × client combination, skipping pairs that already have an open project (active or on hold) linked to the
   * service in any slot, archived services and inactive clients. The ready tasks of the service are created with each project unless $ready is false.
   * Queries: services, clients, open pairs, names, one insert per project, links, the tasks of all projects together.
   * @return array{created: int[], skipped: int}
   */
  public static function bulkCreate(array $serviceIds, array $clientIds, int $uid, bool $ready = true): array {
    $sids = array_values(array_unique(array_filter(array_map('intval', $serviceIds)))); $cids = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
    if (!$sids || !$cids) { return ['created' => [], 'skipped' => 0]; }
    $svc = array_column(DB::all("SELECT id, name, description, color FROM services WHERE status='active' AND id IN ".DB::in($sids), $sids), null, 'id');
    $cli = DB::pairs("SELECT id, name FROM clients WHERE status<>'inactive' AND id IN ".DB::in($cids), $cids);
    if (!$svc || !$cli) { return ['created' => [], 'skipped' => count($sids) * count($cids)]; }
    $sk = array_keys($svc); $ck = array_keys($cli);
    $open = [];
    foreach (DB::all('SELECT DISTINCT l.service_id, p.client_id FROM project_service_links l JOIN projects p ON p.id=l.project_id WHERE p.status IN '.self::OPEN.' AND l.service_id IN '.DB::in($sk).' AND p.client_id IN '.DB::in($ck), [...$sk, ...$ck]) as $r) { $open[$r['service_id'].':'.$r['client_id']] = true; }
    $todo = [];
    foreach ($svc as $s) { foreach ($cli as $cid => $cn) { if (!isset($open[$s['id'].':'.$cid])) { $todo[] = [$s, (int) $cid, self::projectName($cn, $s['name'])]; } } }
    $skipped = count($sids) * count($cids) - count($todo);
    if (count($todo) > self::MAX_BULK) { throw new \Core\ValidationException(['client_ids' => 'Choose at most '.self::MAX_BULK.' combinations at once.']); }
    if (!$todo) { return ['created' => [], 'skipped' => $skipped]; }
    $names = self::uniqueNames(array_column($todo, 2));
    $now = date('Y-m-d H:i:s'); $today = date('Y-m-d');
    [$ids, $added] = DB::transaction(static function () use ($todo, $names, $uid, $now, $today, $ready) {
      $ids = [];
      foreach ($todo as $i => [$s, $cid]) {
        $ids[] = DB::insert('projects', ['client_id' => $cid, 'service_id' => (int) $s['id'], 'name' => $names[$i], 'description' => $s['description'], 'status' => 'active', 'priority' => 'medium', 'billing_type' => 'fixed',
          'color' => in_array($s['color'], ProjectService::COLORS, true) ? $s['color'] : 'lav', 'manager_id' => $uid, 'start_date' => $today, 'created_by' => $uid, 'created_at' => $now, 'updated_at' => $now]); }
      DB::insertMany('project_service_links', array_map(static fn ($i, $pid) => ['project_id' => $pid, 'service_id' => (int) $todo[$i][0]['id'], 'created_at' => $now], array_keys($ids), $ids));
      $jobs = []; foreach ($ready ? $ids : [] as $i => $pid) { $jobs[$pid] = ['name' => $names[$i], 'services' => [(int) $todo[$i][0]['id']], 'start' => $today, 'billable' => true, 'manager' => $uid, 'new' => true]; }
      return [$ids, $jobs ? ReadyTasks::add($jobs, $uid) : []]; });
    ProjectAccess::flush();
    Audit::log('projects.project.bulk_create', 'project', count($ids) === 1 ? $ids[0] : null, ['projects' => $ids, 'services' => $sk, 'clients' => $ck, 'skipped' => $skipped] + ($added ? ['ready_tasks' => array_sum(array_column($added, 'tasks'))] : []));
    ReadyTasks::notify($added, $uid);
    return ['created' => $ids, 'skipped' => $skipped]; } }
