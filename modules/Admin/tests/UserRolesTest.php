<?php
/** One person, several roles: the rights of all roles add up, everywhere roles are asked for; Super Admin is never an extra role. */
use Core\{Auth, DB, Gate};

function ur_role(string $slug): int { return (int) DB::value('SELECT id FROM roles WHERE slug=?', [$slug]); }
function ur_user(int $id): array { return DB::first('SELECT u.*, r.slug AS role_slug, r.name AS role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]); }
function ur_form(int $id, array $x): array { $u = ur_user($id); return $x + ['name' => $u['name'], 'email' => $u['email'], 'roles' => ['0', (string) $u['role_id']], 'status' => 'active']; }

return [
  'reset to default: built-in roles get the shipped permissions back, own roles stay, only for Super Admins' => function () {
    $all = static fn (): array => DB::pairs("SELECT r.slug, GROUP_CONCAT(rp.permission ORDER BY rp.permission) FROM roles r JOIN role_permissions rp ON rp.role_id=r.id WHERE r.slug IN ('hr','manager','employee') GROUP BY r.slug");
    $adm = (int) $GLOBALS['ADMIN_ID']; $hr = ur_role('hr'); $emp = ur_role('employee'); act_as($adm);
    $own = DB::insert('roles', ['slug' => 'ur_reset', 'name' => 'Own role', 'is_system' => 0, 'created_at' => date('Y-m-d H:i:s')]); DB::insert('role_permissions', ['role_id' => $own, 'permission' => 'admin.audit.view']);
    $keep = $all(); http('POST', '/admin/roles/reset', ['roles' => [$hr, ur_role('manager'), $emp]]); $def = $all();
    foreach (array_intersect_key(\Core\Modules::defaultGrants(), $def) as $slug => $p) { $k = array_keys($p); sort($k); $has = explode(',', $def[$slug]); sort($has); assert_eq($k, $has, $slug); }
    DB::query("DELETE FROM role_permissions WHERE role_id=? AND permission='admin.users.view'", [$hr]); DB::insert('role_permissions', ['role_id' => $emp, 'permission' => 'admin.audit.view']); \Core\Gate::flush();
    $h = http('GET', '/admin/roles')->body(); assert_true(str_contains($h, 'Reset to default') && substr_count($h, '1 change<') === 2, 'the dialog names the differences');
    $m = make_user('hr', 'reset@roles.test'); act_as($m); assert_eq(403, http('POST', '/admin/roles/reset', ['roles' => [$emp]])->status(), 'not for HR'); act_as($adm);
    http('POST', '/admin/roles/reset', ['roles' => [$hr, $own, ur_role('super_admin')]]);
    assert_eq($def['hr'], $all()['hr'], 'HR reset'); assert_true($all()['employee'] !== $def['employee'], 'a role that was not chosen stays'); assert_eq(['admin.audit.view'], DB::column('SELECT permission FROM role_permissions WHERE role_id=?', [$own]), 'own role untouched');
    http('POST', '/admin/roles/reset', ['roles' => [$emp]]); assert_eq($def, $all());
    foreach ($keep as $slug => $l) { $id = ur_role($slug); DB::delete('role_permissions', 'role_id=?', [$id]); DB::insertMany('role_permissions', array_map(static fn ($k) => ['role_id' => $id, 'permission' => $k], explode(',', $l))); }
    DB::delete('roles', 'id=?', [$own]); \Core\Gate::flush(); },
  'Manager + HR: the rights of both roles, in checks, lists and notifications; taking the role away ends it at once' => function () {
    $id = make_user('manager', 'both@roles.test', ['name' => 'Bo Both']); $u = ur_user($id); $hr = array_diff(DB::column('SELECT permission FROM role_permissions WHERE role_id=?', [ur_role('hr')]), DB::column('SELECT permission FROM role_permissions WHERE role_id=?', [ur_role('manager')]));
    $hr = array_values(array_filter($hr, static fn ($p) => \Core\Features::permEnabled($p))); assert_true(count($hr) > 0); $p = $hr[0];
    assert_true(!Gate::allows($p, $u) && !Gate::hasRole($u, 'hr') && !\Modules\Hr\Services\HrAccess::seesAllLeave($u));
    act_as((int) $GLOBALS['ADMIN_ID']); assert_eq(302, http('POST', "/admin/users/$id", ur_form($id, ['roles' => ['0', (string) ur_role('manager'), (string) ur_role('hr')]]))->status());
    foreach ($hr as $x) { assert_true(Gate::allows($x, $u), $x); } assert_true(Gate::hasRole($u, 'hr') && Gate::hasRole($u, 'manager') && Gate::roleNames($u) === 'Manager, HR' && \Modules\Hr\Services\HrAccess::seesAllLeave($u));
    assert_true(in_array($id, array_map('intval', array_column(Gate::usersWith($p), 'id')), true), 'told like every HR');
    act_as($id); assert_true(http('GET', '/hr/employees')->status() === 200 && str_contains(http('GET', '/account')->body(), 'Manager, HR'));
    act_as((int) $GLOBALS['ADMIN_ID']); $b = http('GET', '/admin/users?role='.ur_role('hr'))->body(); assert_true(str_contains($b, 'Bo Both'), 'listed under HR too'); assert_true(str_contains(http('GET', '/admin/users?role='.ur_role('manager'))->body(), 'Bo Both'));
    http('POST', "/admin/users/$id", ur_form($id, ['roles' => ['0']])); assert_true(Gate::hasRole($u, 'hr'), 'at least one role is needed'); assert_true(isset($_SESSION['_flash_next']['errors']['roles']));
    http('POST', "/admin/users/$id", ur_form($id, [])); assert_true(!Gate::allows($p, $u) && Gate::extraRoles($id) === [], 'removed'); },
  'the main role stays while chosen, Super Admin always leads, and nobody but a Super Admin hands it out or changes their own roles' => function () {
    $id = make_user('employee', 'extra@roles.test'); $sa = ur_role('super_admin'); act_as((int) $GLOBALS['ADMIN_ID']);
    http('POST', "/admin/users/$id", ur_form($id, ['roles' => [(string) ur_role('manager'), (string) ur_role('employee'), (string) ur_role('manager'), '99999']])); assert_true(ur_user($id)['role_slug'] === 'employee' && array_keys(Gate::extraRoles($id)) === [ur_role('manager')]);
    DB::insert('user_roles', ['user_id' => $id, 'role_id' => $sa]); Gate::flushExtra(); assert_true(!Gate::hasRole(ur_user($id), 'super_admin') && !Gate::allows('admin.settings.manage', ur_user($id)), 'even when it is in the table');
    http('POST', "/admin/users/$id", ur_form($id, ['roles' => [(string) ur_role('manager')]])); assert_true(ur_user($id)['role_slug'] === 'manager' && Gate::extraRoles($id) === [], 'the remaining role is the main role');
    http('POST', "/admin/users/$id", ur_form($id, ['roles' => [(string) ur_role('manager'), (string) $sa]])); assert_true(ur_user($id)['role_slug'] === 'super_admin' && Gate::hasRole(ur_user($id), 'manager'), 'Super Admin and project manager'); http('POST', "/admin/users/$id", ur_form($id, ['roles' => [(string) ur_role('manager')]]));
    $me = make_user('hr', 'self@roles.test'); act_as($me);
    if (Gate::allows('admin.users.manage')) { assert_eq(422, http('POST', "/admin/users/$me", ur_form($me, ['roles' => [(string) ur_role('hr'), (string) ur_role('manager')]]))->status()); assert_eq(403, http('POST', "/admin/users/$id", ur_form($id, ['roles' => [(string) ur_role('manager'), (string) $sa]]))->status(), 'HR cannot make a Super Admin'); } assert_eq([], Gate::extraRoles($me)); },
  'HR adds employees and HR people, but cannot hand out or take over more access than HR has' => function () {
    $hr = make_user('hr', 'limit@roles.test'); $m = make_user('manager', 'boss@roles.test', ['name' => 'Bea Boss']); $e = make_user('employee', 'staff@roles.test'); act_as($hr);
    $new = static fn (string $mail, string $role) => http('POST', '/admin/users', ['name' => 'New One', 'email' => $mail, 'roles' => ['0', (string) ur_role($role)], 'status' => 'active', 'password' => 'Abcdef12345x']);
    foreach (['employee' => true, 'hr' => true, 'manager' => false] as $role => $ok) { $new("new-$role@roles.test", $role); assert_eq($ok ? 1 : 0, (int) DB::value('SELECT COUNT(*) FROM users WHERE email=?', ["new-$role@roles.test"]), $role); }
    http('POST', "/admin/users/$e", ur_form($e, ['roles' => [(string) ur_role('employee'), (string) ur_role('manager')]])); assert_eq([], Gate::extraRoles($e), 'Manager is not given'); assert_true(isset($_SESSION['_flash_next']['errors']['roles']));
    http('POST', "/admin/users/$e", ur_form($e, ['email' => 'staff2@roles.test', 'password' => 'Abcdef12345x'])); assert_eq('staff2@roles.test', ur_user($e)['email'], 'an employee as before');
    $was = ur_user($m);
    foreach ([['password' => 'Abcdef12345x'], ['email' => 'mine@roles.test']] as $x) { http('POST', "/admin/users/$m", ur_form($m, $x)); $now = ur_user($m); assert_eq([$was['email'], $was['password_hash']], [$now['email'], $now['password_hash']], key($x)); assert_true(isset($_SESSION['_flash_next']['errors'][key($x)])); }
    http('POST', "/admin/users/$m", ur_form($m, ['designation' => 'Delivery Head', 'roles' => ['0', (string) ur_role('hr')]])); $now = ur_user($m);
    assert_true($now['designation'] === 'Delivery Head' && $now['role_slug'] === 'manager' && Gate::hasRole($now, 'hr'), 'work details are saved, the Manager role stays');
    $b = (string) http('GET', "/hr/employees/$m/edit")->body(); assert_true(str_contains($b, 'rf-fix') && !str_contains($b, 'name="password"') && !str_contains($b, 'data-role-on="'.ur_role('manager').'"'));
    act_as((int) $GLOBALS['ADMIN_ID']); $b = (string) http('GET', "/hr/employees/$m/edit")->body(); assert_true(!str_contains($b, 'rf-fix') && str_contains($b, 'name="password"'));
    http('POST', "/admin/users/$m", ur_form($m, ['email' => 'boss2@roles.test'])); assert_eq('boss2@roles.test', ur_user($m)['email'], 'a Super Admin still can');
    Gate::setExtraRoles($hr, ur_role('hr'), [ur_role('manager')]); act_as($hr); $new('new-m2@roles.test', 'manager'); assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM users WHERE email='new-m2@roles.test'"), 'someone who is HR and Manager may give both'); },
  'a role in use as an extra role cannot be deleted' => function () {
    act_as((int) $GLOBALS['ADMIN_ID']); $r = DB::insert('roles', ['slug' => 'ur_lead', 'name' => 'Team lead', 'is_system' => 0, 'created_at' => date('Y-m-d H:i:s')]); $id = make_user('employee', 'lead@roles.test'); Gate::setExtraRoles($id, ur_role('employee'), [$r]);
    assert_eq(422, http('POST', "/admin/roles/$r/delete")->status()); Gate::setExtraRoles($id, ur_role('employee'), []); http('POST', "/admin/roles/$r/delete"); assert_eq(null, DB::value('SELECT id FROM roles WHERE id=?', [$r])); },
  'many roles with the same name, long names and names without Latin letters can be added' => function () {
    act_as((int) $GLOBALS['ADMIN_ID']); $n = (int) DB::value('SELECT COUNT(*) FROM roles');
    for ($i = 0; $i < 40; $i++) { assert_eq(302, http('POST', '/admin/roles', ['name' => 'भूमिका'])->status()); }
    foreach ([1, 2] as $i) { assert_eq(302, http('POST', '/admin/roles', ['name' => str_repeat('Long name ', 10)])->status()); }
    assert_eq($n + 42, (int) DB::value('SELECT COUNT(*) FROM roles')); DB::delete('roles', "slug LIKE 'role%' OR slug LIKE 'long_name%'"); },
];
