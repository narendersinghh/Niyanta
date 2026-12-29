<?php
use Core\DB;
use Core\Controllers\NotificationController;

/** Dashboard: what needs action first, only for the person it concerns; the number on the bell. */
function db_items(int $uid): array {
  act_as($uid); $r = http('GET', '/'); assert_eq(200, $r->status(), 'dashboard opens');
  preg_match_all('#<a class="attn-(i|p)" href="([^"]+)"[^>]*>(.*?)</a>#s', (string) $r->body(), $m, PREG_SET_ORDER);
  return array_map(static function ($x) { $red = $x[1] === 'i'; preg_match($red ? '#attn-n">([^<]+)</span>.*?<b>([^<]+)</b>#s' : '#</svg>\s*()([^<]+?)\s*<i>([^<]+)</i>#s', $x[3], $p); return ['red' => $red, 'url' => html_entity_decode($x[2]), 'n' => $red ? $p[1] : $p[3], 'label' => html_entity_decode($p[2])]; }, $m); }
return [
  'needs attention: overdue first in red, then due today; only the person concerned; caught up without any' => function () {
    $now = date('Y-m-d H:i:s'); $mgr = make_user('manager', 'mgr@dash.test'); $emp = make_user('employee', 'emp@dash.test'); $other = make_user('employee', 'other@dash.test');
    $pid = DB::insert('projects', ['name' => 'Dash Site', 'status' => 'active', 'manager_id' => $mgr, 'deadline' => date('Y-m-d', strtotime('-2 days')), 'created_at' => $now, 'updated_at' => $now]);
    DB::insert('project_members', ['project_id' => $pid, 'user_id' => $emp]);
    foreach ([['-3 days', 'Dash late'], ['today', 'Dash today'], ['+9 days', 'Dash later']] as [$d, $t]) { DB::insert('tasks', ['project_id' => $pid, 'title' => $t, 'assignee_id' => $emp, 'status' => 'todo', 'priority' => 'medium', 'due_date' => date('Y-m-d', strtotime($d)), 'created_at' => $now, 'updated_at' => $now]); }
    $i = db_items($emp);
    assert_eq([['Overdue project task', '1', true], ['Project task due today', '1', false]], array_map(static fn ($x) => [$x['label'], $x['n'], $x['red']], $i), 'late in red before today');
    assert_eq([], db_items($other), 'nothing of somebody else');
    assert_true(str_contains((string) http('GET', '/')->body(), 'Nothing urgent right now'), 'caught up');
    assert_true(in_array('Project past its deadline', array_column(db_items($mgr), 'label'), true), 'the project manager sees the late project');
    foreach ([$emp, $mgr] as $u) { foreach (db_items($u) as $x) { assert_eq(200, http('GET', $x['url'])->status(), $x['url'].' opens'); } } },

  'welcome section: date, greeting and illustration first, then what needs attention' => function () {
    act_as((int) DB::value("SELECT id FROM users WHERE email='emp@dash.test'")); $b = (string) http('GET', '/')->body(); $i = strpos($b, 'dash-hero'); $j = strpos($b, 'Needs your attention');
    assert_true($i !== false && $j > $i, 'before the attention section'); $h = substr($b, $i, $j - $i);
    assert_true(str_contains($h, date('l, d F Y')) && str_contains($h, 'class="illus') && str_contains($h, 'happening across your workspace'), 'date, picture and sentence'); },

  'layout: the timer beside the greeting, attention and numbers above the work cards' => function () {
    act_as(make_user('employee', 'layout@dash.test')); $b = (string) http('GET', '/')->body(); $t = strpos($b, 'side-timer');
    assert_true($t > strpos($b, 'dash-hero') && $t < strpos($b, 'class="grid g-side"') && !str_contains($b, 'dash-top one'), 'timer in the first row'); assert_eq(1, substr_count($b, 'side-timer'), 'only once'); },

  'cards: work waiting before information, empty cards last' => function () {
    act_as((int) DB::value("SELECT id FROM users WHERE email='emp@dash.test'")); $b = (string) http('GET', '/')->body();
    preg_match_all('#<div class="dw" style="order:(\d+)">#', $b, $m); $o = array_map('intval', $m[1]);
    assert_true(count($o) > 2 && strpos($b, 'Needs your attention') < strpos($b, 'kpi-row') && strpos($b, 'kpi-row') < strpos($b, 'class="dw"'), 'attention, numbers, cards');
    assert_true(str_contains($b, 'order:15"') && !str_contains($b, 'order:85"'), 'my tasks moves up while something is due');
    act_as((int) DB::value("SELECT id FROM users WHERE email='other@dash.test'"));
    assert_true(str_contains((string) http('GET', '/')->body(), 'order:85"'), 'and down when empty'); },

  'bell: red number of unread notifications, 99+ from 100, hidden at 0' => function () {
    $u = make_user('employee', 'bell@dash.test'); $now = date('Y-m-d H:i:s'); act_as($u);
    $bell = static function (): string { preg_match('#data-notif-n( hidden)?>([^<]*)<#', (string) http('GET', '/')->body(), $m); return ($m[1] ?? '').($m[2] ?? '?'); };
    assert_eq(' hidden0', $bell(), 'none');
    DB::insertMany('notifications', array_fill(0, 7, ['user_id' => $u, 'title' => 'x', 'url' => '/', 'created_at' => $now]));
    assert_eq('7', $bell()); assert_eq(7, json_decode((string) http('GET', '/notifications/feed')->body(), true)['unread'], 'the menu counts the same');
    DB::insertMany('notifications', array_fill(0, 95, ['user_id' => $u, 'title' => 'x', 'url' => null, 'created_at' => $now]));
    assert_eq('99+', $bell()); http('POST', '/notifications/read', ['all' => 1]); assert_eq(0, NotificationController::badge($u), 'read'); },
];
