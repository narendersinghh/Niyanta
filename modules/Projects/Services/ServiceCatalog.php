<?php
namespace Modules\Projects\Services;
use Core\{Audit, DB};

/** Services the company sells (SEO, Website development...). A project is one service delivered to one client: "<Client> – <Service>". */
final class ServiceCatalog {
  public const STATUSES = ['active' => 'Active', 'archived' => 'Archived'];
  /** Open work: a client + service pair with one of these projects is not created again by the bulk flow. */
  public const OPEN = "('active','on_hold')";
  public const MAX_BULK = 200;

  /** Every service, active first then by name (one query; the list filter, pills and pickers all read from it). */
  public static function all(): array { return DB::all("SELECT id, name, description, color, status FROM services ORDER BY status='archived', name"); }

  /** Active services, plus $keep (the project's current one even when archived): [id => row]. */
  public static function options(?int $keep = null): array { return array_column(DB::all("SELECT id, name, description, color, status FROM services WHERE status='active' OR id=? ORDER BY name", [(int) $keep]), null, 'id'); }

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
   * One project per service × client combination, skipping pairs that already have an open project (active or on hold),
   * archived services and inactive clients. Queries: services, clients, open pairs, names, then one insert per project.
   * @return array{created: int[], skipped: int}
   */
  public static function bulkCreate(array $serviceIds, array $clientIds, int $uid): array {
    $sids = array_values(array_unique(array_filter(array_map('intval', $serviceIds)))); $cids = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
    if (!$sids || !$cids) { return ['created' => [], 'skipped' => 0]; }
    $svc = array_column(DB::all("SELECT id, name, description, color FROM services WHERE status='active' AND id IN ".DB::in($sids), $sids), null, 'id');
    $cli = DB::pairs("SELECT id, name FROM clients WHERE status<>'inactive' AND id IN ".DB::in($cids), $cids);
    if (!$svc || !$cli) { return ['created' => [], 'skipped' => count($sids) * count($cids)]; }
    $sk = array_keys($svc); $ck = array_keys($cli);
    $open = [];
    foreach (DB::all('SELECT DISTINCT service_id, client_id FROM projects WHERE status IN '.self::OPEN.' AND service_id IN '.DB::in($sk).' AND client_id IN '.DB::in($ck), [...$sk, ...$ck]) as $r) { $open[$r['service_id'].':'.$r['client_id']] = true; }
    $todo = [];
    foreach ($svc as $s) { foreach ($cli as $cid => $cn) { if (!isset($open[$s['id'].':'.$cid])) { $todo[] = [$s, (int) $cid, self::projectName($cn, $s['name'])]; } } }
    $skipped = count($sids) * count($cids) - count($todo);
    if (count($todo) > self::MAX_BULK) { throw new \Core\ValidationException(['client_ids' => 'Choose at most '.self::MAX_BULK.' combinations at once.']); }
    if (!$todo) { return ['created' => [], 'skipped' => $skipped]; }
    $names = self::uniqueNames(array_column($todo, 2));
    $now = date('Y-m-d H:i:s'); $today = date('Y-m-d');
    $ids = DB::transaction(static function () use ($todo, $names, $uid, $now, $today) {
      $ids = [];
      foreach ($todo as $i => [$s, $cid]) {
        $ids[] = DB::insert('projects', ['client_id' => $cid, 'service_id' => (int) $s['id'], 'name' => $names[$i], 'description' => $s['description'], 'status' => 'active', 'priority' => 'medium', 'billing_type' => 'fixed',
          'color' => in_array($s['color'], ProjectService::COLORS, true) ? $s['color'] : 'lav', 'manager_id' => $uid, 'start_date' => $today, 'created_by' => $uid, 'created_at' => $now, 'updated_at' => $now]); }
      return $ids; });
    ProjectAccess::flush();
    Audit::log('projects.project.bulk_create', 'project', count($ids) === 1 ? $ids[0] : null, ['projects' => $ids, 'services' => $sk, 'clients' => $ck, 'skipped' => $skipped]);
    return ['created' => $ids, 'skipped' => $skipped]; }

  /** Safe in-app return path for forms posted from projects, services or a client page. */
  public static function back(string $ret, string $fallback): string {
    return preg_match('#^/(projects|services|clients/\d+)(?:[/?][^\s]*)?$#', $ret) && !str_contains($ret, '//') ? $ret : $fallback; } }
