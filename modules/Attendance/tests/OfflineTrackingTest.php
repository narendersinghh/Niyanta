<?php
use Core\{DB, Settings};
use Modules\Attendance\Services\TimeService as T;

/** Offline allowance (attendance.offline_minutes): replayed heartbeats reopen an entry stopped for silence, up to the limit. */
function ot_entry(int $uid, int $startAgo, int $beatAgo): int {
  $now = time();
  return DB::insert('time_entries', ['user_id' => $uid, 'started_at' => date('Y-m-d H:i:s', $now - $startAgo), 'last_heartbeat_at' => date('Y-m-d H:i:s', $now - $beatAgo), 'online_at' => date('Y-m-d H:i:s', $now - $beatAgo),
    'is_running' => 1, 'status' => 'draft', 'source' => 'desktop', 'billable' => 1, 'created_at' => date('Y-m-d H:i:s', $now - $startAgo)]); }
function ot_row(int $id): array { return DB::first('SELECT * FROM time_entries WHERE id=?', [$id]); }

return [
  'offline tracking: within the allowance the offline time is added back once the app reconnects' => function () {
    $u = make_user('employee', 'off1@otunit.test');
    Settings::set('attendance.offline_minutes', '120');
    assert_eq(7200, T::offlineCap());
    $id = ot_entry($u, 3 * 3600, 2 * 3600);
    T::staleTimers();
    $r = ot_row($id);
    assert_true(!$r['is_running'] && $r['stale_at'], 'stopped for silence, marked stale');
    $hb = T::heartbeat($u, 3600, 0, date('c', time() - 3600));
    assert_true($hb !== null && (int) $hb['id'] === $id, 'the replayed beat reopens the same entry');
    T::heartbeat($u, 3540, 60, date('c'));
    $r = ot_row($id);
    assert_true($r['is_running'] && !$r['stale_at'], 'running again');
    assert_true(abs(strtotime($r['last_heartbeat_at']) - time()) <= 5 && abs(strtotime($r['online_at']) - time()) <= 5, 'extended to now, live again');
    assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='time.offline_resume' AND entity_id=?", [$id]), 'audited');
    T::stop($u); },

  'offline tracking: the default (10 minutes) never reopens; a longer stretch counts up to the limit and stops there' => function () {
    $u = make_user('employee', 'off2@otunit.test');
    Settings::set('attendance.offline_minutes', null);
    assert_eq(600, T::offlineCap(), 'default 10 minutes');
    $id = ot_entry($u, 3 * 3600, 2 * 3600);
    T::staleTimers();
    assert_true(T::heartbeat($u, 3600, 0, date('c', time() - 3600)) === null && !ot_row($id)['is_running'], 'not reopened with the default');
    Settings::set('attendance.offline_minutes', '30');
    $id2 = ot_entry($u, 3600, 3600);
    $live = time() - 3600;
    assert_true(T::heartbeat($u, 3600, 0, date('c')) === null, 'over the limit: stopped');
    $r = ot_row($id2);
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
