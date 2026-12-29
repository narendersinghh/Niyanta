<?php
/** One person, several roles: the rights of all roles add up, everywhere roles are asked for; Super Admin is never an extra role. */
use Core\{Auth, DB, Gate};

function ur_role(string $slug): int { return (int) DB::value('SELECT id FROM roles WHERE slug=?', [$slug]); }
function ur_user(int $id): array { return DB::first('SELECT u.*, r.slug AS role_slug, r.name AS role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]); }
function ur_form(int $id, array $x): array { $u = ur_user($id); return $x + ['name' => $u['name'], 'email' => $u['email'], 'roles' => ['0', (string) $u['role_id']], 'status' => 'active']; }

return [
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
  'a role in use as an extra role cannot be deleted' => function () {
    act_as((int) $GLOBALS['ADMIN_ID']); $r = DB::insert('roles', ['slug' => 'ur_lead', 'name' => 'Team lead', 'is_system' => 0, 'created_at' => date('Y-m-d H:i:s')]); $id = make_user('employee', 'lead@roles.test'); Gate::setExtraRoles($id, ur_role('employee'), [$r]);
    assert_eq(422, http('POST', "/admin/roles/$r/delete")->status()); Gate::setExtraRoles($id, ur_role('employee'), []); http('POST', "/admin/roles/$r/delete"); assert_eq(null, DB::value('SELECT id FROM roles WHERE id=?', [$r])); },
  'many roles with the same name, long names and names without Latin letters can be added' => function () {
    act_as((int) $GLOBALS['ADMIN_ID']); $n = (int) DB::value('SELECT COUNT(*) FROM roles');
    for ($i = 0; $i < 40; $i++) { assert_eq(302, http('POST', '/admin/roles', ['name' => 'भूमिका'])->status()); }
    foreach ([1, 2] as $i) { assert_eq(302, http('POST', '/admin/roles', ['name' => str_repeat('Long name ', 10)])->status()); }
    assert_eq($n + 42, (int) DB::value('SELECT COUNT(*) FROM roles')); DB::delete('roles', "slug LIKE 'role%' OR slug LIKE 'long_name%'"); },
];
