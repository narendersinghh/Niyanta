<?php
namespace Modules\Attendance\Controllers;
use Core\{Controller, Response};

/** Shared helpers: run an action and answer with JSON (fetch) or flash + redirect (forms). */
abstract class BaseController extends Controller {
  /** JSON callers get a 422 {error} directly (works around core Router's JSON validation path). */
  protected function validate(array $rules, array $labels = [], ?array $data = null): array {
    try { return \Core\Validator::make($data ?? $this->request->all(), $rules, $labels); }
    catch (\Core\ValidationException $e) {
      if (!$this->request->wantsJson()) { throw $e; }
      throw new \Core\HttpException(422, (string) (array_values($e->errors)[0] ?? 'Invalid input.')); } }

  protected function act(callable $fn, ?string $redirect = null): Response {
    try { $res = $fn(); }
    catch (\DomainException $e) {
      $done = $e instanceof \Core\AlreadyDone;
      if ($this->request->wantsJson()) { return $this->json($done ? ['ok' => true, 'already' => true, 'message' => $e->getMessage()] : ['error' => $e->getMessage()], $done ? 200 : 422); }
      $this->flash($e->getMessage(), $done ? 'info' : 'error');
      return $redirect ? $this->redirect($redirect) : $this->back(); }
    $msg = is_array($res) ? ($res['message'] ?? 'Done.') : (string) $res;
    if ($this->request->wantsJson()) { return $this->json(is_array($res) ? $res + ['ok' => true] : ['ok' => true, 'message' => $msg]); }
    $this->flash($msg);
    return $redirect ? $this->redirect($redirect) : $this->back(); }

  protected function weekParam(): string { return \Modules\Attendance\Services\TimeService::weekStart(preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $this->request->query('week', '')) ? $this->request->query('week') : null); }

  protected function dateParam(string $k, string $d): string { $v = (string) $this->request->query($k, ''); return self::isDay($v) ? $v : $d; }
  /** A date that exists: MySQL refuses the others ("2026-02-31") with an error. */
  public static function isDay(string $v): bool { return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && (int) $m[1] > 0 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]); }

  /**
   * Time hub member scope: the person shown (?user=, default self) and the people the viewer may pick.
   * $perm is the permission that grants access to other people's data (with Team scoping); denied requests are audited.
   */
  protected function member(string $perm, string $area): array {
    $u = $this->user(); $self = (int) $u['id'];
    $target = $this->request->int('user', $self) ?: $self;
    $can = $this->can($perm);
    $people = $can ? \Modules\Attendance\Services\Team::people($u, true) : [];
    /* Organization view without a member picked: start with the first teammate */
    if ($target === $self && $this->request->query('scope') === 'org' && ($first = array_key_first(array_diff_key($people, [$self => 1])))) { $target = (int) $first; }
    if ($target !== $self && !($can && \Modules\Attendance\Services\Team::includes($u, $target))) { \Core\Audit::logLimited('access.denied', 'user', $target, ['area' => $area]); $this->abort(403, 'You cannot view this person\'s time.'); }
    $name = $target === $self ? $u['name'] : (string) \Core\DB::value('SELECT name FROM users WHERE id=?', [$target]);
    if ($target !== $self && $name === '') { $this->abort(404, 'Person not found.'); }
    return [$target, $name, $people]; }

  /**
   * The day's device split (Services\Devices::day: empty for a single-device day) and the device picked by ?device= (ignored unless it is
   * one of them). With a device, $day is replaced by that device's day.
   */
  protected function devices(int $uid, string $date, array &$day): array {
    $list = \Modules\Attendance\Services\Devices::day($uid, $date, $day['entries']);
    $dev = \Modules\Attendance\Services\Devices::pick($list, $this->request->query('device'));
    if ($dev) { $day = self::day($uid, $date, $dev); }
    return [$list, $dev]; }

  /**
   * One person's day: entries (with project/task) and the summary strip (clock in/out, total, active, idle, paused, activity %
   * without meeting-mode slots, meeting = seconds tracked in meeting mode). With $dev (Services\Devices::day item) only that device's
   * entries count: start and end come from them and activity is the device's own.
   */
  protected static function day(int $uid, string $date, ?array $dev = null): array {
    $next = date('Y-m-d', strtotime($date.' +1 day'));
    $rows = \Core\DB::all('SELECT te.*, p.name AS project_name, p.color AS project_color, t.title AS task_title, r.name AS reviewer_name FROM time_entries te LEFT JOIN projects p ON p.id=te.project_id LEFT JOIN tasks t ON t.id=te.task_id LEFT JOIN users r ON r.id=te.reviewed_by WHERE te.user_id=? AND te.started_at>=? AND te.started_at<? ORDER BY te.started_at', [$uid, $date.' 00:00:00', $next.' 00:00:00']);
    $att = \Core\DB::first('SELECT clock_in, clock_out, break_seconds FROM attendance WHERE user_id=? AND work_date=? LIMIT 1', [$uid, $date]);
    if ($dev) { $rows = array_values(array_filter($rows, static fn ($r) => \Modules\Attendance\Services\Devices::owns($r, $dev['key']))); $att = ['break_seconds' => $att['break_seconds'] ?? 0]; }
    $da = $dev ? ['pct' => $dev['act'], 'meeting' => 0] : \Modules\Attendance\Services\TimeService::dayActivity($uid, $date);
    $act = $da['pct'];
    $total = 0; $idle = 0; $first = null; $last = null;
    foreach ($rows as &$r) {
      $r['dur'] = \Modules\Attendance\Services\TimeService::elapsed($r);
      $r['idle'] = min($r['dur'], max(0, (int) $r['idle_seconds'] - (int) $r['discarded_seconds']));
      $r['end'] = $r['is_running'] || !$r['ended_at'] ? date('Y-m-d H:i:s') : $r['ended_at'];
      if ($r['status'] !== 'pending') { $total += $r['dur']; $idle += $r['idle']; } /* manual time waiting for approval is shown, not counted */
      $first ??= $r['started_at']; $last = max((string) $last, $r['end']); }
    unset($r);
    $active = $total - $idle;
    /* attendance record HR added, edited or imported beyond the tracked time (whole day only, not per device) */
    $added = $dev ? null : \Modules\Attendance\Services\AttendanceService::addedTime($uid, $date, $date)[$date] ?? null;
    $total += $added['secs'] ?? 0;
    return ['entries' => $rows, 'added' => $added, 'sum' => ['date' => $date, 'clock_in' => $att['clock_in'] ?? $first, 'clock_out' => $att['clock_out'] ?? ($rows && !end($rows)['is_running'] ? $last : null), 'running' => (bool) array_filter($rows, static fn ($r) => $r['is_running']),
      'total' => $total, 'active' => $active, 'idle' => $idle, 'paused' => (int) ($att['break_seconds'] ?? 0), 'activity' => $act ?? ($total && !$da['meeting'] ? (int) round(100 * $active / $total) : 0), 'meeting' => $da['meeting']]]; } }
