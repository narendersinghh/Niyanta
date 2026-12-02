<?php
use Core\{DB, ErrorLog};

/** Error logs download as a text file, with the page's filters; employees' Reimbursements page renders without warnings. */
return [
  'error logs: Download .txt exports the filtered errors with their details, audit-logged; employees cannot' => function () {
    ErrorLog::record('desktop', 'warning', 'updater: net::ERR_TEST_EXPORT', 'updater.js', 12, ['feed' => 'https://x.test/'], 'desktop:updater', '1.4.10');
    ErrorLog::record('server', 'error', 'Other server failure for export', 'x.php', 3);
    $admin = (int) DB::value("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug='super_admin' LIMIT 1");
    act_as($admin);
    $page = http('GET', '/admin/audit/errors')->body();
    assert_true(str_contains($page, '/admin/audit/errors/export') && str_contains($page, 'Download .txt'), 'button on the page');
    $r = http('GET', '/admin/audit/errors/export?source=desktop&state=all');
    $t = $r->body();
    assert_true(str_contains($t, 'updater: net::ERR_TEST_EXPORT') && str_contains($t, '"feed": "https://x.test/"') && str_contains($t, 'Version:') && !str_contains($t, 'Other server failure for export'), 'desktop errors only, with details');
    assert_true(str_contains((string) ($r->headers()['Content-Type'] ?? ''), 'text/plain') && str_contains((string) ($r->headers()['Content-Disposition'] ?? ''), '.txt'), 'a .txt download');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='error_log.export' LIMIT 1"), 'audit');
    $emp = make_user('employee', 'zz-export@unit.test', ['name' => 'Zz Export']);
    act_as($emp);
    assert_eq(403, http('GET', '/admin/audit/errors/export')->status(), 'employees cannot');
    DB::update('users', ['status' => 'inactive'], 'id=?', [$emp]); },

  'reimbursements: an employee without the approval queue sees My Pay without a PHP warning' => function () {
    $emp = make_user('employee', 'zz-reimb@unit.test', ['name' => 'Zz Reimb']);
    act_as($emp);
    $before = (int) DB::value("SELECT COUNT(*) FROM error_logs WHERE file LIKE '%reimbursements/index.php'");
    assert_eq(200, http('GET', '/reimbursements?tab=mine')->status(), 'page loads');
    assert_eq($before, (int) DB::value("SELECT COUNT(*) FROM error_logs WHERE file LIKE '%reimbursements/index.php'"), 'no warning logged');
    DB::update('users', ['status' => 'inactive'], 'id=?', [$emp]); },
  'error logs: tick several and mark them resolved, or resolve all matching the filters; desktop network blips are not logged' => function () {
    foreach (['A', 'B', 'C'] as $x) { ErrorLog::record('server', 'error', 'Bulk resolve test '.$x, 'bulk.php', 1); }
    ErrorLog::record('browser', 'error', 'Bulk resolve other source', 'b.js', 1);
    $id = static fn (string $m): int => (int) DB::value('SELECT id FROM error_logs WHERE message=?', [$m]);
    $admin = (int) DB::value("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug='super_admin' LIMIT 1");
    act_as($admin);
    $b = (string) http('GET', '/admin/audit/errors')->body();
    assert_true(str_contains($b, 'data-check-all="err-bulk"') && str_contains($b, 'name="ids[]" value="'.$id('Bulk resolve test A').'" form="err-bulk"') && str_contains($b, '<select name="per"'), 'checkboxes, select all, rows per page');
    http('POST', '/admin/audit/errors/resolve', ['ids' => [$id('Bulk resolve test A'), $id('Bulk resolve test B')]]);
    $open = static fn (string $m): bool => (bool) DB::value('SELECT 1 FROM error_logs WHERE message=? AND resolved_at IS NULL', [$m]);
    assert_true(!$open('Bulk resolve test A') && !$open('Bulk resolve test B') && $open('Bulk resolve test C'), 'only the ticked ones');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='error_log.resolve_bulk' LIMIT 1"), 'audit');
    http('POST', '/admin/audit/errors/resolve', ['all' => '1', 'state' => 'open', 'source' => 'server', 'q' => 'Bulk resolve']);
    assert_true(!$open('Bulk resolve test C') && $open('Bulk resolve other source'), 'all matching the filters, nothing else');
    ErrorLog::record('server', 'error', 'Bulk resolve test A', 'bulk.php', 1);
    assert_true($open('Bulk resolve test A'), 'reopens when it happens again');
    assert_true(Modules\Attendance\Controllers\AgentController::noise('queue: Cannot reach your workspace. Check your connection.', []) && Modules\Attendance\Controllers\AgentController::noise('process: Utility process gone: killed', ['exitCode' => 1]), 'network blips and killed helpers are noise');
    assert_true(!Modules\Attendance\Controllers\AgentController::noise('queue: Server error', ['status' => 500]) && !Modules\Attendance\Controllers\AgentController::noise('main: Object has been destroyed', []), 'real faults are kept');
    $emp = make_user('employee', 'zz-bulk@unit.test', ['name' => 'Zz Bulk']);
    act_as($emp);
    assert_eq(403, http('POST', '/admin/audit/errors/resolve', ['all' => '1'])->status(), 'employees cannot');
    DB::update('users', ['status' => 'inactive'], 'id=?', [$emp]); },
];
