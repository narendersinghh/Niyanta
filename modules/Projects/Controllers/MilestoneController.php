<?php
namespace Modules\Projects\Controllers;
use Core\{Audit, Controller, DB, Response};
use Modules\Projects\Services\{Milestones, ProjectAccess as PA, ProjectService as PS};

/** Milestones CRUD (projects.manage within visible projects). */
final class MilestoneController extends Controller {
  private function project(int $pid): void { if (!PA::canManageProject($this->user(), $pid)) { $this->abort(404, 'Project not found.'); } }

  private function milestone(int $id): array {
    $m = DB::find('milestones', $id) ?? $this->abort(404, 'Milestone not found.');
    $this->project((int) $m['project_id']);
    return $m; }

  public function store(int $id): Response {
    $this->project($id);
    Milestones::create($id, $this->request->all());
    $this->flash('Milestone added.');
    return $this->redirect('/projects/'.$id.'?tab=milestones'); }

  public function update(int $id): Response {
    $m = $this->milestone($id);
    Milestones::update($m, $this->request->all());
    $this->flash('Milestone updated.');
    return $this->redirect('/projects/'.$m['project_id'].'?tab=milestones'); }

  public function complete(int $id): Response {
    $m = $this->milestone($id);
    $done = $m['status'] !== 'completed';
    if ($done && ($open = (int) DB::value("SELECT COUNT(*) FROM tasks WHERE milestone_id=? AND parent_id IS NULL AND status<>'done'", [$id])) && !$this->request->int('force')) {
      $this->flash('This milestone still has '.plural($open, 'open task').'. Complete '.((int) $open === 1 ? 'it' : 'them').' first.', 'error');
      return $this->redirect(PS::returnPath($this->request, '/projects/'.$m['project_id'].'?tab=milestones')); }
    DB::update('milestones', ['status' => $done ? 'completed' : 'in_progress', 'completed_at' => $done ? date('Y-m-d H:i:s') : null], 'id=?', [$id]);
    Audit::log('projects.milestone.'.($done ? 'complete' : 'reopen'), 'project', (int) $m['project_id'], ['milestone_id' => $id]);
    $this->flash($done ? 'Milestone completed 🎉' : 'Milestone reopened.');
    return $this->redirect(PS::returnPath($this->request, '/projects/'.$m['project_id'].'?tab=milestones')); }

  public function destroy(int $id): Response {
    $m = $this->milestone($id);
    DB::delete('milestones', 'id=?', [$id]);
    Audit::log('projects.milestone.delete', 'project', (int) $m['project_id'], ['milestone_id' => $id, 'title' => $m['title']]);
    $this->flash('Milestone deleted.');
    return $this->redirect('/projects/'.$m['project_id'].'?tab=milestones'); } }
