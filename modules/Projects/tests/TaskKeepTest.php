<?php
use Core\DB;
use Modules\Projects\Services\{ProjectAccess, ProjectWrite, TaskWrite};

/** Saving a task or project must not drop people who left the team or whose account is off. */
function tk_fx(): array {
  static $f = null;
  if ($f) { return $f; }
  $now = date('Y-m-d H:i:s'); $sa = (int) $GLOBALS['ADMIN_ID'];
  $mgr = make_user('manager', 'mgr@taskkeep.test'); $gone = make_user('employee', 'gone@taskkeep.test', ['name' => 'Gita Gone']); $emp = make_user('employee', 'emp@taskkeep.test');
  $p = DB::insert('projects', ['name' => 'Keepers', 'status' => 'active', 'manager_id' => $mgr, 'created_by' => $sa, 'budget' => 1000, 'color' => 'lav', 'created_at' => $now, 'updated_at' => $now]);
  foreach ([$gone, $emp] as $m) { DB::insert('project_members', ['project_id' => $p, 'user_id' => $m]); }
  ProjectAccess::flush();
  $t = TaskWrite::create($p, ['title' => 'Keep me', 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => (string) $gone], $sa);
  return $f = compact('sa', 'mgr', 'gone', 'emp', 'p', 't'); }

return [
  'task of someone who left: the form still shows them, saving keeps them, nobody else outside the team can be chosen' => function () {
    $f = tk_fx(); act_as($f['sa']); DB::update('users', ['status' => 'inactive'], 'id=?', [$f['gone']]);
    assert_true(str_contains((string) http('GET', '/tasks/'.$f['t'])->body(), '<option value="'.$f['gone'].'" selected>Gita Gone (no longer on the team)'), 'offered');
    $in = ['title' => 'Kept'] + TaskWrite::input(TaskWrite::find($f['t']));
    assert_eq(null, TaskWrite::update(TaskWrite::find($f['t']), $in, $f['sa'])); assert_eq(['Kept', $f['gone']], array_values(DB::first('SELECT title, assignee_id FROM tasks WHERE id=?', [$f['t']])));
    $out = make_user('employee', 'out@taskkeep.test'); assert_throws(Core\ValidationException::class, fn () => TaskWrite::update(TaskWrite::find($f['t']), ['assignee_id' => (string) $out] + $in, $f['sa']));
    TaskWrite::update(TaskWrite::find($f['t']), ['assignee_id' => '0', 'milestone_id' => '0'] + $in, $f['sa']); assert_eq(null, DB::value('SELECT assignee_id FROM tasks WHERE id=?', [$f['t']]), '0 = nobody'); },

  'project form: a manager and members whose account is off stay on the project' => function () {
    $f = tk_fx(); act_as($f['sa']); DB::query("UPDATE users SET status='inactive' WHERE id IN (?,?)", [$f['gone'], $f['mgr']]);
    assert_true((bool) preg_match('#<option value="'.$f['mgr'].'" selected>[^<]*\(inactive\)#', (string) http('GET', '/projects/'.$f['p'].'/edit')->body()), 'manager offered');
    ProjectWrite::update(DB::find('projects', $f['p']), ['name' => 'Keepers 2', 'status' => 'active', 'priority' => 'medium', 'billing_type' => 'fixed', 'color' => 'lav', 'budget' => '1000', 'manager_id' => (string) $f['mgr'], 'members' => []], $f['sa']);
    $m = array_map('intval', DB::column('SELECT user_id FROM project_members WHERE project_id=?', [$f['p']]));
    assert_true(in_array($f['gone'], $m, true) && !in_array($f['emp'], $m, true), 'inactive member kept, unticked one removed'); },

  'change request approved twice changes the plan once' => function () {
    $f = tk_fx(); act_as($f['sa']);
    $c = DB::insert('change_requests', ['project_id' => $f['p'], 'title' => 'More pages', 'cost_impact' => 500, 'status' => 'pending', 'created_by' => $f['sa'], 'created_at' => date('Y-m-d H:i:s')]);
    foreach ([1, 2] as $x) { http('POST', '/change-requests/'.$c.'/status', ['status' => 'approved', 'apply' => '1']); }
    assert_eq(1500.0, (float) DB::value('SELECT budget FROM projects WHERE id=?', [$f['p']])); assert_eq('approved', DB::value('SELECT status FROM change_requests WHERE id=?', [$c])); },

  'the client of a project is a link only for people who can open that client' => function () {
    $f = tk_fx(); $m = make_user('manager', 'link@taskkeep.test'); $now = date('Y-m-d H:i:s'); $c = DB::insert('clients', ['name' => 'Linkcheck Client', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $p = DB::insert('projects', ['name' => 'Linkcheck', 'status' => 'active', 'client_id' => $c, 'manager_id' => $m, 'created_by' => $f['sa'], 'color' => 'lav', 'created_at' => $now, 'updated_at' => $now]);
    foreach ([[$m, false], [$f['sa'], true]] as [$u, $link]) { act_as($u); ProjectAccess::flush(); assert_eq($link ? 200 : 404, http('GET', '/clients/'.$c)->status());
      foreach (['/projects', '/projects/'.$p, '/projects/'.$p.'?tab=log'] as $x) { $b = (string) http('GET', $x)->body(); assert_true(str_contains($b, 'Linkcheck Client'), $x); assert_eq($link, str_contains($b, '/clients/'.$c.'"'), $x.' as '.$u); } } },
];
