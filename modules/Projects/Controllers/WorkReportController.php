<?php
namespace Modules\Projects\Controllers;
use Core\{Audit, Controller, DB, Notify, Response, Validator};
use Modules\Projects\Services\{DayUpdate, ProjectAccess as PA, ProjectService as PS, WorkReports as WR};

/**
 * Daily / weekly work reports. Authors see their own; approvers see reports of direct reports and of members of
 * projects they manage (Super Admin / projects.view_all: everyone).
 */
final class WorkReportController extends Controller {
  private function reviewScope(): array { return WR::scope($this->user()); }

  private function canReview(array $r): bool {
    [$w, $p] = $this->reviewScope();
    return (bool) DB::value("SELECT 1 FROM work_reports w JOIN users a ON a.id=w.user_id WHERE w.id=? AND $w", [(int) $r['id'], ...$p]); }

  private function report(int $id): array {
    $r = DB::first('SELECT w.*, a.name AS author, a.avatar AS author_avatar, a.designation, p.name AS project_name, rv.name AS reviewer FROM work_reports w JOIN users a ON a.id=w.user_id LEFT JOIN projects p ON p.id=w.project_id LEFT JOIN users rv ON rv.id=w.reviewed_by WHERE w.id=?', [$id]);
    if (!$r || ((int) $r['user_id'] !== $this->uid() && !$this->canReview($r))) { $this->abort(404, 'Report not found.'); }
    return $r; }

  private function own(int $id): array {
    $r = $this->report($id);
    if ((int) $r['user_id'] !== $this->uid()) { $this->abort(403, 'You can only change your own reports.'); }
    if ($r['status'] === 'approved') { $this->abort(422, 'Approved reports can no longer be changed.'); }
    return $r; }

  public function index(): Response {
    $uid = $this->uid();
    $canApprove = $this->can('projects.reports.approve');
    $canSubmit = $this->can('projects.reports.submit');
    $tab = $canApprove && ($this->request->str('tab') === 'team' || !$canSubmit) ? 'team' : 'mine';
    [$rw, $rp] = $this->reviewScope();
    $sql = 'SELECT w.id, w.type, w.period_start, w.period_end, w.summary, w.hours, w.status, w.created_at, w.review_note, a.name AS author, a.avatar, p.name AS project FROM work_reports w JOIN users a ON a.id=w.user_id LEFT JOIN projects p ON p.id=w.project_id WHERE ';
    [$sql, $p] = $tab === 'team' ? [$sql.$rw, $rp] : [$sql.'w.user_id=?', [$uid]];
    $status = $this->request->str('status'); $type = $this->request->str('type'); $author = $this->request->int('user');
    if (in_array($status, ['submitted', 'approved', 'rejected'], true)) { $sql .= ' AND w.status=?'; $p[] = $status; }
    if (in_array($type, ['daily', 'weekly'], true)) { $sql .= ' AND w.type=?'; $p[] = $type; }
    if ($tab === 'team' && $author) { $sql .= ' AND w.user_id=?'; $p[] = $author; }
    $page = DB::paginate($sql." ORDER BY w.status='submitted' DESC, w.period_start DESC, w.id DESC", $p, 15);
    $mon = date('Y-m-d', strtotime('monday this week'));
    $stats = ['pending' => $canApprove ? (int) DB::value("SELECT COUNT(*) FROM work_reports w JOIN users a ON a.id=w.user_id WHERE $rw AND w.status='submitted'", $rp) : 0,
      'mine' => DB::pairs('SELECT status, COUNT(*) FROM work_reports WHERE user_id=? GROUP BY status', [$uid]),
      'week' => PS::on('time') ? PS::userSeconds($uid, $mon, date('Y-m-d')) : 0, 'submittedToday' => (bool) DB::value("SELECT 1 FROM work_reports WHERE user_id=? AND type='daily' AND period_start=?", [$uid, date('Y-m-d')])];
    $people = $tab === 'team' ? DB::pairs("SELECT DISTINCT a.id, a.name FROM work_reports w JOIN users a ON a.id=w.user_id WHERE $rw ORDER BY a.name", $rp) : [];
    return $this->view('projects::reports/index', ['title' => 'Work reports', 'p' => $page, 'tab' => $tab, 'canApprove' => $canApprove, 'canSubmit' => $canSubmit, 'summary' => $canApprove && \Modules\Projects\Services\Morning::allowed($this->user()), 'stats' => $stats, 'missed' => $canSubmit && $tab === 'mine' ? DayUpdate::missed($this->user()) : null, 'people' => $people, 'styles' => ['css/projects.css']]); }

  /** Visible, open projects for the report's project picker. */
  private function projectOptions(): array {
    [$w, $p] = PA::scope($this->user(), 'p.id');
    return DB::pairs("SELECT p.id, p.name FROM projects p WHERE $w AND p.status IN ('active','on_hold') AND ".PS::activeSql('p').' ORDER BY p.name', $p); }

  public function create(): Response {
    $type = $this->request->str('type') === 'weekly' ? 'weekly' : 'daily';
    [$s, $e] = WR::period($type, date('Y-m-d'));
    $pid = $this->request->int('project');
    $r = ['id' => null, 'type' => $type, 'period_start' => $s, 'period_end' => $e, 'project_id' => $pid && PA::canSee($this->user(), $pid) ? $pid : null, 'hours' => PS::on('time') ? (round(PS::userSeconds($this->uid(), $s, $e) / 3600, 2) ?: null) : null];
    return $this->view('projects::reports/form', ['title' => 'New work report', 'r' => $r, 'projects' => $this->projectOptions(), 'styles' => ['css/projects.css'], 'scripts' => ['js/projects.js']]); }

  public function edit(int $id): Response {
    $r = $this->own($id);
    return $this->view('projects::reports/form', ['title' => 'Edit work report', 'r' => $r, 'projects' => $this->projectOptions(), 'styles' => ['css/projects.css'], 'scripts' => ['js/projects.js']]); }

  /** JSON: hours logged in time entries for a report period (prefill). */
  public function hours(): Response {
    $type = $this->request->str('type') === 'weekly' ? 'weekly' : 'daily';
    $start = $this->request->str('start');
    if (!Validator::isDate($start)) { return $this->json(['error' => 'Invalid date'], 422); }
    [$s, $e] = WR::period($type, $start);
    return $this->json(['start' => $s, 'end' => $e, 'label' => fdate($s).($s !== $e ? ' – '.fdate($e) : ''), 'hours' => PS::on('time') ? round(PS::userSeconds($this->uid(), $s, $e) / 3600, 2) : null]); }

  public function store(): Response {
    WR::save($this->user(), $this->request->all());
    $this->flash('Report submitted. Nice work!');
    return $this->redirect('/work-reports'); }

  public function update(int $id): Response {
    $r = $this->own($id);
    WR::save($this->user(), $this->request->all(), $r);
    $this->flash($r['status'] === 'rejected' ? 'Report resubmitted.' : 'Report updated.');
    return $this->redirect('/work-reports/'.$id); }

  public function destroy(int $id): Response {
    $this->own($id);
    DB::delete('work_reports', 'id=?', [$id]);
    Audit::log('projects.report.delete', 'work_report', $id);
    $this->flash('Report deleted.');
    return $this->redirect('/work-reports'); }

  public function show(int $id): Response {
    $r = $this->report($id);
    $mine = (int) $r['user_id'] === $this->uid();
    /* tasks worked on or finished in the period, only those of projects the reader may see */
    $p = [(int) $r['user_id'], $r['period_start'].' 00:00:00', date('Y-m-d', strtotime($r['period_end'].' +1 day')).' 00:00:00']; [$w, $wp] = PA::scope($this->user(), 't.project_id'); $time = PS::on('time');
    $sec = $time ? DB::pairs("SELECT IFNULL(task_id,0), SUM(duration_seconds) FROM time_entries WHERE user_id=? AND started_at>=? AND started_at<? AND status NOT IN ('rejected','pending') GROUP BY IFNULL(task_id,0)", $p) : []; $logged = $time ? (int) array_sum($sec) : null; unset($sec[0]);
    $tasks = !feature_on('projects') ? [] : DB::all("SELECT t.id, t.title, t.project_id, p.name AS project, t.assignee_id=? AND t.status='done' AND t.completed_at>=? AND t.completed_at<? AS done FROM tasks t JOIN projects p ON p.id=t.project_id WHERE $w AND t.id IN (SELECT id FROM tasks WHERE assignee_id=? AND status='done' AND completed_at>=? AND completed_at<?".($sec ? ' UNION SELECT id FROM tasks WHERE id IN '.DB::in($sec) : '').') LIMIT 60', [...$p, ...$wp, ...$p, ...array_keys($sec)]);
    foreach ($tasks as &$t) { $t['seconds'] = (int) ($sec[(int) $t['id']] ?? 0); } unset($t);
    usort($tasks, static fn ($a, $b) => [$b['seconds'], $b['done']] <=> [$a['seconds'], $a['done']]);
    return $this->view('projects::reports/show', ['title' => 'Work report', 'r' => $r, 'mine' => $mine, 'canReview' => !$mine && $r['status'] === 'submitted' && $this->can('projects.reports.approve') && $this->canReview($r), 'logged' => $logged, 'tasks' => $tasks, 'notes' => $mine ? (array) \Core\Session::getFlash('day_tasks', []) : [], 'styles' => ['css/projects.css']]); }

  public function review(int $id): Response {
    $r = $this->report($id);
    if ((int) $r['user_id'] === $this->uid() || !$this->canReview($r)) { $this->abort(403, 'You cannot review this report.'); }
    if ($r['status'] !== 'submitted') { $this->flash(\Core\AlreadyDone::by('report', $r['status'], $r['reviewed_by'] ?? null, $r['reviewed_at'] ?? null)->getMessage(), 'info'); return $this->redirect('/work-reports/'.$id); }
    $d = $this->validate(['decision' => 'required|in:approved,rejected', 'review_note' => ($this->request->str('decision') === 'rejected' ? 'required' : 'nullable').'|max:500'], ['review_note' => 'Note']);
    DB::update('work_reports', ['status' => $d['decision'], 'reviewed_by' => $this->uid(), 'reviewed_at' => date('Y-m-d H:i:s'), 'review_note' => $d['review_note']], 'id=?', [$id]);
    Audit::log('projects.report.'.$d['decision'], 'work_report', $id);
    Notify::user((int) $r['user_id'], 'Your '.$r['type'].' work report was '.$d['decision'], ($d['review_note'] ? $this->user()['name'].': '.$d['review_note'] : 'Reviewed by '.$this->user()['name']), '/work-reports/'.$id, $d['decision'] === 'rejected', $d['decision'] === 'approved' ? 'check-circle' : 'alert');
    $this->flash('Report '.$d['decision'].'.');
    return $this->redirect('/work-reports?tab=team'); } }
