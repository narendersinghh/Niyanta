<?php
use Core\{DB, Settings};
use Modules\Attendance\Services\TimeService as T;

/** Offline allowance (attendance.offline_minutes): replayed heartbeats reopen an entry stopped for silence, up to the limit. */
function ot_entry(int $uid, int $startAgo, int $beatAgo): int {
  $now = time();
  return DB::insert('time_entries', ['user_id' => $uid, 'started_at' => date('Y-m-d H:i:s', $now - $startAgo), 'last_heartbeat_at' => date('Y-m-d H:i:s', $now - $beatAgo), 'online_at' => date('Y-m-d H:i:s', $now - $beatAgo),
    'is_running' => 1, 'status' => 'draft', 'source' => 'desktop', 'billable' => 1, 'created_at' => date('Y-m-d H:i:s', $now - $startAgo)]); }
function ot_row(int $id): array { return DB::first('SELECT * FROM time_entries WHERE id=?', [$id]); }
/** The person's newest entry: after midnight the tracked time goes on in a new entry of the new day. */
function ot_last(int $uid): array { return DB::first('SELECT * FROM time_entries WHERE user_id=? ORDER BY started_at DESC, id DESC LIMIT 1', [$uid]); }

return [
  'a beat sent again after a lost answer does not add its idle time twice' => function () {
    $u = make_user('employee', 'twice@otunit.test'); $id = ot_entry($u, 1800, 400); $at = date('c', time() - 100);
    T::heartbeat($u, 180, 120, $at); T::heartbeat($u, 180, 120, $at);
    assert_eq(120, (int) ot_row($id)['idle_seconds'], 'counted once');
    T::heartbeat($u, 40, 20, date('c', time() - 40));
    assert_eq(140, (int) ot_row($id)['idle_seconds'], 'the next beat counts');
    T::stop($u); },
  'offline tracking: within the allowance the offline time is added back once the app reconnects' => function () {
    $u = make_user('employee', 'off1@otunit.test');
    Settings::set('attendance.offline_minutes', '120');
    assert_eq(7200, T::offlineCap());
    $id = ot_entry($u, 3 * 3600, 2 * 3600 - 30); /* 30 s under the limit: the test itself takes time */
    T::staleTimers();
    $r = ot_row($id);
    assert_true(!$r['is_running'] && $r['stale_at'], 'stopped for silence, marked stale');
    $hb = T::heartbeat($u, 3600, 0, date('c', time() - 3600));
    assert_true($hb !== null, 'the replayed beat reopens the entry');
    T::heartbeat($u, 3540, 60, date('c'));
    $r = ot_last($u);
    assert_true($r['is_running'] && !$r['stale_at'], 'running again');
    assert_true(abs(strtotime($r['last_heartbeat_at']) - time()) <= 5 && abs(strtotime($r['online_at']) - time()) <= 5, 'extended to now, live again');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='time.offline_resume' AND entity_id=?", [$id]), 'audited');
    T::stop($u); },

  'offline tracking: defaults 15 min without internet, 30 min when the workspace does not answer; a longer stretch counts up to the limit' => function () {
    $u = make_user('employee', 'off2@otunit.test');
    Settings::set('attendance.offline_minutes', null); Settings::set('attendance.server_down_minutes', null);
    assert_eq(900, T::offlineCap(), 'no internet: 15 minutes'); assert_eq(900, T::offlineCap('network')); assert_eq(1800, T::offlineCap('server'), 'server not answering: 30 minutes');
    $id = ot_entry($u, 3 * 3600, 2 * 3600);
    T::staleTimers();
    assert_true(T::heartbeat($u, 3600, 0, date('c', time() - 3600), null, 'network') === null && !ot_row($id)['is_running'], 'an hour without internet is not reopened');
    $s = ot_entry($u, 1800, 1500);
    T::staleTimers();
    assert_true(T::heartbeat($u, 1200, 0, date('c', time() - 300), null, 'server') !== null && ot_last($u)['is_running'], '20 minutes while the workspace did not answer: reopened and counted');
    T::stop($u);
    Settings::set('attendance.offline_minutes', '30');
    $u = make_user('employee', 'off2b@otunit.test');
    ot_entry($u, 3600, 3600);
    $live = time() - 3600;
    assert_true(T::heartbeat($u, 3600, 0, date('c')) === null, 'over the limit: stopped');
    $r = ot_last($u);
    assert_true(!$r['is_running'] && abs(strtotime($r['ended_at']) - ($live + 1800)) <= 5, 'counted 30 minutes of the hour offline: ended '.$r['ended_at']);
    assert_true(!$r['stale_at'], 'a stop at the limit is never reopened');
    Settings::set('attendance.offline_minutes', null); },

  'offline tracking: a beat after the app was not running (a gap) never reopens' => function () {
    $u = make_user('employee', 'off3@otunit.test');
    Settings::set('attendance.offline_minutes', '240');
    $id = ot_entry($u, 4 * 3600, 3 * 3600);
    T::staleTimers();
    assert_true(T::heartbeat($u, 60, 0, date('c')) === null, 'a beat covering only the last minute');
    assert_true(!ot_row($id)['is_running'], 'stays stopped: the hours before were not covered');
    Settings::set('attendance.offline_minutes', null); },
];
