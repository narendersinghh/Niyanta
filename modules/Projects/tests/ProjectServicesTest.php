<?php
use Core\DB;
use Modules\Projects\Services\ServiceCatalog;

/** Services catalogue: manage (create / edit / archive / delete), project from service + client (auto name, numbered duplicates), bulk create, list filter, pills. */
function ps_fx(): array {
  static $f = null;
  if ($f) { return $f; }
  $now = date('Y-m-d H:i:s');
  $mgr = make_user('manager', 'mgr@svc.test', ['name' => 'Zz Svc Manager']); $emp = make_user('employee', 'emp@svc.test', ['name' => 'Zz Svc Member']);
  $cl = static fn (string $n, string $st = 'active') => DB::insert('clients', ['name' => $n, 'status' => $st, 'created_at' => $now, 'updated_at' => $now]);
  $acme = $cl('Svc Acme'); $beta = $cl('Svc Beta'); $gone = $cl('Svc Gone', 'inactive');
  $seo = DB::insert('services', ['name' => 'Svc SEO', 'description' => 'Monthly SEO retainer.', 'color' => 'mint', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  $web = DB::insert('services', ['name' => 'Svc Web', 'color' => 'sky', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  $old = DB::insert('services', ['name' => 'Svc Old', 'color' => 'pink', 'status' => 'archived', 'created_at' => $now, 'updated_at' => $now]);
  return $f = compact('mgr', 'emp', 'acme', 'beta', 'gone', 'seo', 'web', 'old'); }

/** Insert a project linked to its main service (as the app saves it). */
function ps_proj(array $row): int {
  $now = date('Y-m-d H:i:s');
  $id = DB::insert('projects', $row + ['created_at' => $now, 'updated_at' => $now]);
  if (!empty($row['service_id'])) { DB::insert('project_service_links', ['project_id' => $id, 'service_id' => $row['service_id'], 'created_at' => $now]); }
  return $id; }

/** Minimal valid project form. */
function ps_form(array $x): array { return $x + ['name' => '', 'status' => 'active', 'priority' => 'medium', 'billing_type' => 'fixed', 'color' => 'lav', 'manager_id' => ps_fx()['mgr']]; }

return [
  'migration: link table (cascade both ways) and services.price' => function () {
    $c = DB::first("SHOW COLUMNS FROM services LIKE 'price'");
    assert_true($c && $c['Null'] === 'YES' && str_starts_with(strtolower($c['Type']), 'decimal(12,2)'), 'services.price DECIMAL(12,2) NULL');
    $f = ps_fx(); $now = date('Y-m-d H:i:s');
    $s = DB::insert('services', ['name' => 'Svc Link temp', 'color' => 'lav', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $p = ps_proj(['name' => 'Svc link temp project', 'service_id' => $s, 'status' => 'active']);
    DB::delete('services', 'id=?', [$s]);
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM project_service_links WHERE project_id=?', [$p]), 'links go with the service');
    DB::insert('project_service_links', ['project_id' => $p, 'service_id' => $f['web'], 'created_at' => $now]);
    DB::delete('projects', 'id=?', [$p]);
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM project_service_links WHERE project_id=?', [$p]), 'links go with the project'); },

  'migration: services table and projects.service_id (nullable, ON DELETE SET NULL)' => function () {
    $c = DB::first("SHOW COLUMNS FROM projects LIKE 'service_id'");
    assert_true($c && $c['Null'] === 'YES', 'projects.service_id nullable');
    assert_true((bool) DB::first("SHOW INDEX FROM projects WHERE Key_name='idx_proj_service'"), 'index');
    $f = ps_fx(); $now = date('Y-m-d H:i:s');
    $s = DB::insert('services', ['name' => 'Svc Temp', 'color' => 'lav', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $p = DB::insert('projects', ['name' => 'Svc temp project', 'service_id' => $s, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    DB::delete('services', 'id=?', [$s]);
    assert_eq(null, DB::value('SELECT service_id FROM projects WHERE id=?', [$p]), 'set null on delete');
    DB::delete('projects', 'id=?', [$p]); },

  'services page: managers add, edit, archive, restore; duplicate names rejected; delete only when unused; employees 403' => function () {
    $f = ps_fx();
    act_as($f['emp']);
    assert_eq(403, http('GET', '/services')->status(), 'employee cannot open services');
    assert_eq(403, http('POST', '/services', ['name' => 'Svc Nope', 'color' => 'lav'])->status(), 'employee cannot add');
    act_as($f['mgr']);
    $b = (string) http('GET', '/services')->body();
    assert_true(str_contains($b, 'Svc SEO') && str_contains($b, 'Svc Web') && !str_contains($b, 'Svc Old'), 'active tab lists active services');
    assert_true(str_contains((string) http('GET', '/services?tab=archived')->body(), 'Svc Old'), 'archived tab');
    http('POST', '/services', ['name' => 'Svc Social', 'description' => 'Posts', 'color' => 'peach']);
    $id = (int) DB::value("SELECT id FROM services WHERE name='Svc Social'");
    assert_true($id > 0 && DB::value('SELECT color FROM services WHERE id=?', [$id]) === 'peach', 'created');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='projects.service.create' AND entity_id=?", [$id]), 'audit');
    http('POST', '/services', ['name' => 'Svc Social', 'color' => 'lav']);
    assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM services WHERE name='Svc Social'"), 'duplicate name rejected');
    http('POST', '/services', ['name' => 'Svc Bad colour', 'color' => 'neon']);
    assert_eq(0, (int) DB::value("SELECT COUNT(*) FROM services WHERE name='Svc Bad colour'"), 'colour must be a project colour');
    http('POST', '/services/'.$id, ['name' => 'Svc Social media', 'description' => '', 'color' => 'pink']);
    assert_eq(['name' => 'Svc Social media', 'description' => null, 'color' => 'pink'], DB::first('SELECT name, description, color FROM services WHERE id=?', [$id]), 'edited');
    http('POST', '/services/'.$id.'/status', ['status' => 'archived']);
    assert_eq('archived', DB::value('SELECT status FROM services WHERE id=?', [$id]));
    http('POST', '/services/'.$id.'/status', ['status' => 'active']);
    assert_eq('active', DB::value('SELECT status FROM services WHERE id=?', [$id]), 'restored');
    $now = date('Y-m-d H:i:s');
    $p = DB::insert('projects', ['name' => 'Svc used', 'service_id' => $id, 'status' => 'completed', 'manager_id' => $f['mgr'], 'created_at' => $now, 'updated_at' => $now]);
    http('POST', '/services/'.$id.'/delete');
    assert_eq(1, (int) DB::value('SELECT COUNT(*) FROM services WHERE id=?', [$id]), 'used service is not deleted');
    DB::delete('projects', 'id=?', [$p]);
    http('POST', '/services/'.$id.'/delete');
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM services WHERE id=?', [$id]), 'unused service deleted'); },

  'project from service + client: name "Client – Service" fills in, numbered when taken, description and service saved; archived services refused' => function () {
    $f = ps_fx();
    act_as($f['mgr']);
    $b = (string) http('GET', '/projects/create?service_id='.$f['seo'].'&client_id='.$f['acme'])->body();
    assert_true(str_contains($b, 'value="Svc Acme – Svc SEO"') && str_contains($b, 'Monthly SEO retainer.') && str_contains($b, 'id="p-service"') && str_contains($b, 'data-name="Svc Acme"'), 'form prefilled');
    assert_true(!str_contains($b, '>Svc Old'), 'archived service not offered');
    $r = http('POST', '/projects', ps_form(['client_id' => $f['acme'], 'service_id' => $f['seo']]));
    $p1 = DB::first('SELECT * FROM projects WHERE client_id=? AND service_id=? ORDER BY id DESC', [$f['acme'], $f['seo']]);
    assert_true($p1 && $p1['name'] === 'Svc Acme – Svc SEO' && $p1['description'] === 'Monthly SEO retainer.', 'auto name + default description: '.json_encode($p1));
    assert_true(str_ends_with((string) ($r->headers()['Location'] ?? ''), '/projects/'.$p1['id']), 'opens the project');
    http('POST', '/projects', ps_form(['name' => 'Svc Acme – Svc SEO', 'client_id' => $f['acme'], 'service_id' => $f['seo'], 'description' => 'Own text']));
    $p2 = DB::first('SELECT * FROM projects WHERE client_id=? AND service_id=? ORDER BY id DESC', [$f['acme'], $f['seo']]);
    assert_true($p2['id'] !== $p1['id'] && $p2['name'] === 'Svc Acme – Svc SEO (2)' && $p2['description'] === 'Own text', 'duplicate numbered, own description kept');
    http('POST', '/projects', ps_form(['name' => 'Custom name', 'client_id' => $f['beta'], 'service_id' => $f['web']]));
    assert_eq('Custom name', DB::value('SELECT name FROM projects WHERE client_id=? AND service_id=?', [$f['beta'], $f['web']]), 'custom name kept');
    $n = (int) DB::value('SELECT COUNT(*) FROM projects');
    http('POST', '/projects', ps_form(['client_id' => $f['acme'], 'service_id' => $f['old']]));
    http('POST', '/projects', ps_form(['client_id' => $f['acme']]));
    assert_eq($n, (int) DB::value('SELECT COUNT(*) FROM projects'), 'archived service refused; no service needs a name');
    /* edit: change the service; an archived service stays on its own project */
    http('POST', '/projects/'.$p2['id'], ps_form(['name' => $p2['name'], 'client_id' => $f['acme'], 'service_id' => $f['web']]));
    assert_eq($f['web'], (int) DB::value('SELECT service_id FROM projects WHERE id=?', [$p2['id']]), 'service changed in edit');
    DB::update('services', ['status' => 'archived'], 'id=?', [$f['web']]);
    try {
      assert_true(str_contains((string) http('GET', '/projects/'.$p2['id'].'/edit')->body(), 'Svc Web (archived)'), 'archived current service listed');
      http('POST', '/projects/'.$p2['id'], ps_form(['name' => 'Renamed', 'client_id' => $f['acme'], 'service_id' => $f['web']]));
      assert_eq('Renamed', DB::value('SELECT name FROM projects WHERE id=?', [$p2['id']]), 'saving keeps the archived service'); }
    finally { DB::update('services', ['status' => 'active'], 'id=?', [$f['web']]); }
    $b = (string) http('GET', '/projects/'.$p1['id'])->body();
    assert_true(str_contains($b, 'svc-pill') && str_contains($b, 'Svc SEO') && str_contains($b, '/projects?service='.$f['seo']), 'service pill on the project page'); },

  'uniqueNames numbers duplicates against projects and within the batch in one go' => function () {
    $now = date('Y-m-d H:i:s');
    $a = DB::insert('projects', ['name' => 'Svc Uniq', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $b = DB::insert('projects', ['name' => 'Svc Uniq (2)', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    assert_eq(['Svc Uniq (3)', 'Svc Uniq (4)', 'Svc 100%_x'], ServiceCatalog::uniqueNames(['Svc Uniq', 'Svc Uniq', 'Svc 100%_x']));
    assert_eq('Svc Acme – Svc SEO', ServiceCatalog::projectName('Svc Acme', 'Svc SEO'));
    assert_eq('Svc SEO', ServiceCatalog::projectName(null, 'Svc SEO'));
    DB::delete('projects', 'id IN (?, ?)', [$a, $b]); },

  'bulk: one project per service × client, skipping open pairs, inactive clients and archived services; one project opens it' => function () {
    $f = ps_fx();
    act_as($f['emp']);
    assert_eq(403, http('POST', '/projects/bulk', ['service_ids' => [$f['seo']], 'client_ids' => [$f['beta']]])->status(), 'employee 403');
    act_as($f['mgr']);
    DB::delete('projects', 'service_id IN (?, ?)', [$f['seo'], $f['web']]);
    $now = date('Y-m-d H:i:s');
    ps_proj(['name' => 'Svc existing', 'client_id' => $f['acme'], 'service_id' => $f['seo'], 'status' => 'on_hold', 'manager_id' => $f['mgr']]);
    ps_proj(['name' => 'Svc finished', 'client_id' => $f['beta'], 'service_id' => $f['seo'], 'status' => 'completed', 'manager_id' => $f['mgr']]);
    $r = http('POST', '/projects/bulk', ['service_ids' => [$f['seo'], $f['web'], $f['old']], 'client_ids' => [$f['acme'], $f['beta'], $f['gone']], 'return' => '/services']);
    assert_true(str_ends_with((string) ($r->headers()['Location'] ?? ''), '/services'), 'back to the services page');
    $rows = DB::all('SELECT name, client_id, service_id, status, color, manager_id, description FROM projects WHERE service_id IN (?, ?) AND created_by=? ORDER BY service_id, client_id', [$f['seo'], $f['web'], $f['mgr']]);
    assert_eq(['Svc Beta – Svc SEO', 'Svc Acme – Svc Web', 'Svc Beta – Svc Web'], array_column($rows, 'name'), 'created 3, acme × SEO skipped (on hold), completed one does not block');
    assert_true($rows[0]['color'] === 'mint' && $rows[0]['status'] === 'active' && (int) $rows[0]['manager_id'] === $f['mgr'] && $rows[0]['description'] === 'Monthly SEO retainer.', 'defaults from the service');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='projects.project.bulk_create' ORDER BY id DESC LIMIT 1"), 'audit');
    $n = (int) DB::value('SELECT COUNT(*) FROM projects');
    http('POST', '/projects/bulk', ['service_ids' => [$f['seo'], $f['web']], 'client_ids' => [$f['acme'], $f['beta']]]);
    assert_eq($n, (int) DB::value('SELECT COUNT(*) FROM projects'), 'second run creates nothing');
    DB::update('projects', ['status' => 'completed'], 'client_id=? AND service_id=?', [$f['acme'], $f['web']]);
    $r = http('POST', '/projects/bulk', ['service_ids' => [$f['web']], 'client_ids' => [$f['acme']], 'return' => '/clients/'.$f['acme']]);
    $id = (int) DB::value('SELECT MAX(id) FROM projects');
    assert_true(str_ends_with((string) ($r->headers()['Location'] ?? ''), '/projects/'.$id) && DB::value('SELECT name FROM projects WHERE id=?', [$id]) === 'Svc Acme – Svc Web (2)', 'single project opens, name numbered');
    $r = http('POST', '/projects/bulk', ['service_ids' => [$f['seo']], 'client_ids' => []]);
    assert_eq(302, $r->status(), 'no clients: validation error, back'); },

  'projects list: service filter with tabs, view and pagination; pills on cards and a Service column in the table' => function () {
    $f = ps_fx();
    act_as($f['mgr']);
    $now = date('Y-m-d H:i:s');
    $plain = DB::insert('projects', ['name' => 'Svc plain internal', 'status' => 'active', 'manager_id' => $f['mgr'], 'created_at' => $now, 'updated_at' => $now]);
    $hold = ps_proj(['name' => 'Svc held SEO', 'client_id' => $f['beta'], 'service_id' => $f['seo'], 'status' => 'on_hold', 'manager_id' => $f['mgr']]);
    $b = (string) http('GET', '/projects?view=cards&service='.$f['seo'])->body();
    assert_true(str_contains($b, 'Svc Beta – Svc SEO') && !str_contains($b, 'Svc Acme – Svc Web') && !str_contains($b, 'Svc plain internal'), 'only SEO projects');
    assert_true(!str_contains($b, '<select name="service"') && str_contains($b, '>All services</a>') && str_contains($b, '>No service</a>') && str_contains($b, 'svc-pill'), 'filter pills instead of a dropdown, pills on cards');
    assert_eq(1, preg_match_all('/<a class="chip on"[^>]*service='.$f['seo'].'[^>]*aria-current="true"/', $b), 'chosen service is the highlighted pill');
    assert_true(str_contains($b, '<input type="hidden" name="service" value="'.$f['seo'].'">'), 'searching keeps the service');
    assert_true(str_contains($b, e('tab=on_hold')) && str_contains($b, e('service='.$f['seo'])) && (bool) preg_match('/href="[^"]*tab=on_hold[^"]*service='.$f['seo'].'|href="[^"]*service='.$f['seo'].'[^"]*tab=on_hold/', $b), 'tab links keep the service');
    $b = (string) http('GET', '/projects?tab=on_hold&service='.$f['seo'])->body();
    assert_true(str_contains($b, 'Svc held SEO') && !str_contains($b, 'Svc Beta – Svc SEO'), 'combines with the status tab');
    $b = (string) http('GET', '/projects?view=table&service=none')->body();
    assert_true(str_contains($b, 'Svc plain internal') && !str_contains($b, 'Svc Beta – Svc SEO') && str_contains($b, '<th>Services</th>'), 'no-service filter, table column');
    $b = (string) http('GET', '/projects?service=999999')->body();
    assert_true(str_contains($b, 'Svc plain internal') && str_contains($b, 'Svc Beta – Svc SEO'), 'unknown service ignored');
    assert_true(str_contains($b, 'data-modal="svc-bulk"') && str_contains($b, 'id="svc-bulk"') && str_contains($b, '/services'), 'bulk dialog and services link for managers');
    act_as($f['emp']);
    assert_true(!str_contains((string) http('GET', '/projects')->body(), 'id="svc-bulk"'), 'no bulk dialog without projects.manage');
    DB::delete('projects', 'id IN (?, ?)', [$plain, $hold]); },

  'several services per project: form, main service in sync, filter by any slot, pills, counts, bulk skips any slot, price' => function () {
    $f = ps_fx();
    act_as($f['mgr']);
    http('POST', '/projects', ps_form(['name' => 'Svc Multi', 'client_id' => $f['beta'], 'service_ids' => ['', $f['web'], $f['seo'], $f['web']]]));
    $id = (int) DB::value("SELECT id FROM projects WHERE name='Svc Multi'");
    assert_eq($f['web'], (int) DB::value('SELECT service_id FROM projects WHERE id=?', [$id]), 'empty main: first ticked service is main');
    assert_eq([$f['web'], $f['seo']], ServiceCatalog::linkedIds($id), 'both linked, main first, duplicates dropped');
    $b = (string) http('GET', '/projects?view=table&tab=active&service='.$f['seo'])->body();
    assert_true(str_contains($b, 'Svc Multi') && substr_count($b, 'svc-pill') >= 2, 'listed under its second service with all pills');
    assert_true(!str_contains((string) http('GET', '/projects?service=none&q=Svc+Multi')->body(), 'Svc Multi'), 'not in "no service"');
    $e = (string) http('GET', '/projects/'.$id.'/edit')->body();
    assert_true((bool) preg_match('/name="service_ids\[\]" value="'.$f['seo'].'" checked/', $e), 'edit form ticks the other service');
    http('POST', '/projects/'.$id, ps_form(['name' => 'Svc Multi', 'client_id' => $f['beta'], 'service_ids' => [$f['seo']]]));
    assert_eq([$f['seo']], ServiceCatalog::linkedIds($id), 'unlinked in edit');
    assert_eq($f['seo'], (int) DB::value('SELECT service_id FROM projects WHERE id=?', [$id]), 'main follows');
    http('POST', '/projects/'.$id, ps_form(['name' => 'Svc Multi', 'client_id' => $f['beta'], 'service_ids' => ['']]));
    assert_eq(null, DB::value('SELECT service_id FROM projects WHERE id=?', [$id]), 'no services: main NULL');
    http('POST', '/projects/'.$id, ps_form(['name' => 'Svc Multi', 'client_id' => $f['beta'], 'service_ids' => [$f['seo'], $f['web']]]));
    DB::delete('projects', "client_id=? AND id<>? AND status IN ('active','on_hold')", [$f['beta'], $id]);
    ['created' => $c] = ServiceCatalog::bulkCreate([$f['web']], [$f['beta']], $f['mgr']);
    assert_eq([], $c, 'Beta has an open project with Web in its second slot');
    assert_true((int) (ServiceCatalog::counts()[$f['web']]['open'] ?? 0) >= 1, 'services page counts linked projects');
    http('POST', '/services/'.$f['web'], ['name' => 'Svc Web', 'description' => '', 'price' => '1500.5', 'color' => 'sky']);
    assert_eq('1500.50', DB::value('SELECT price FROM services WHERE id=?', [$f['web']]), 'default price saved');
    assert_true(str_contains((string) http('GET', '/services')->body(), 'Default price'), 'price column and field');
    http('POST', '/services', ['name' => 'svc seo', 'color' => 'lav']);
    assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM services WHERE LOWER(name)='svc seo'"), 'duplicate ignoring case refused');
    DB::delete('projects', 'id=?', [$id]); },

  'client page offers "From services" with open services marked' => function () {
    $f = ps_fx();
    act_as($GLOBALS['ADMIN_ID']);
    $b = (string) http('GET', '/clients/'.$f['acme'])->body();
    assert_true(str_contains($b, 'data-modal="svc-bulk"') && str_contains($b, 'name="client_ids[]" value="'.$f['acme'].'"'), 'dialog with the client fixed');
    assert_true((bool) preg_match('/<label class="svc-opt is-off"[^>]*><input type="checkbox" name="service_ids\[\]" value="'.$f['seo'].'" disabled>/', $b), 'SEO has an open project for Acme');
    assert_true(!str_contains((string) http('GET', '/clients/'.$f['gone'])->body(), 'id="svc-bulk"'), 'not for inactive clients'); },
];
