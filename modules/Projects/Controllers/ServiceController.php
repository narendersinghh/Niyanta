<?php
namespace Modules\Projects\Controllers;
use Core\{Audit, Controller, DB, Response, Session};
use Modules\Ai\Services\AiException;
use Modules\Projects\Services\{ProjectAccess as PA, ProjectService as PS, ReadyTasks, ServiceCatalog as SC, TaskSuggest};

/** Services catalogue: list, add, edit, archive / restore, delete unused, and the ready task list of a service. */
final class ServiceController extends Controller {
  public function index(): Response {
    $tab = $this->request->str('tab') === 'archived' ? 'archived' : 'active';
    $all = SC::all();
    $n = SC::counts(); /* linked projects per service in one query: open (active / on hold), total and clients */
    $tabCounts = ['active' => 0, 'archived' => 0];
    foreach ($all as $s) { $tabCounts[$s['status']]++; }
    return $this->view('projects::services/index', ['title' => 'Services', 'services' => array_values(array_filter($all, static fn ($s) => $s['status'] === $tab)), 'np' => SC::newProject($all),
      'n' => $n, 'tab' => $tab, 'tabCounts' => $tabCounts, 'crm' => feature_on('clients'), 'styles' => ['css/projects.css'], 'scripts' => ['js/projects.js']]); }

  public function store(): Response {
    SC::save(null, $this->request->all(), $this->uid());
    $this->flash('Service added.');
    return $this->redirect('/services'); }

  public function update(int $id): Response {
    $old = $this->findOr404('services', $id);
    SC::save($old, $this->request->all(), $this->uid());
    $this->flash('Service updated.');
    return $this->redirect('/services'.($old['status'] === 'archived' ? '?tab=archived' : '')); }

  /** The ready task list: the tasks every new project of this service starts with. */
  public function tasks(int $id): Response {
    $s = $this->findOr404('services', $id);
    [$w, $p] = PA::scope($this->user(), 'p.id');
    return $this->view('projects::services/tasks', ['title' => 'Ready tasks: '.$s['name'], 's' => $s, 'rows' => ReadyTasks::lists([$id])[$id] ?? [], 'people' => PS::users(), 'ai' => TaskSuggest::on(),
      'projects' => DB::pairs("SELECT p.id, p.name FROM projects p WHERE $w AND EXISTS (SELECT 1 FROM tasks t WHERE t.project_id=p.id) ORDER BY EXISTS (SELECT 1 FROM project_service_links l WHERE l.project_id=p.id AND l.service_id=?) DESC, p.name", [...$p, $id]), 'styles' => ['css/projects.css'], 'scripts' => ['js/projects.js']]); }

  public function saveTasks(int $id): Response {
    $s = $this->findOr404('services', $id);
    $n = ReadyTasks::save($id, $this->request->input('tasks', []), $this->uid());
    $this->flash($n ? plural($n, 'ready task').' saved for '.$s['name'].'.' : 'The task list of '.$s['name'].' is empty now.');
    return $this->redirect('/services'.($s['status'] === 'archived' ? '?tab=archived' : '')); }

  /** The tasks of a project the person can see, for the form (JSON). */
  public function copyTasks(int $id): Response {
    $this->findOr404('services', $id); $pid = $this->request->int('project');
    if (!PA::canSee($this->user(), $pid)) { return $this->json(['error' => 'Choose a project.'], 404); }
    return $this->json(['rows' => ReadyTasks::fromProject($pid)]); }

  /** A list proposed by Goraiya, for the form (JSON). */
  public function suggestTasks(int $id): Response {
    $s = $this->findOr404('services', $id);
    if (!TaskSuggest::on()) { return $this->json(['error' => 'The AI assistant is not available.'], 403); }
    Session::release(); /* the answer can take a while: other tabs must not wait on the session lock */
    try { return $this->json(['rows' => TaskSuggest::run($this->uid(), $s['name'], (string) $s['description'])]); }
    catch (AiException $e) { return $this->json(['error' => $e->getMessage()], match ($e->status) { 'blocked' => 429, 'disabled' => 503, 'invalid' => 422, default => 502 }); } }

  /** Archive (hidden from pickers, existing projects keep it) or restore. */
  public function status(int $id): Response {
    $s = $this->findOr404('services', $id);
    $to = $this->request->str('status');
    if (SC::setStatus($s, $to)) { $this->flash($s['name'].($to === 'archived' ? ' archived. Its projects keep the service.' : ' restored.')); }
    return $this->redirect('/services'.($to === 'archived' ? '' : '?tab=archived')); }

  /** Delete a service no project uses (otherwise archive it, so reports and filters keep working). */
  public function destroy(int $id): Response {
    $s = $this->findOr404('services', $id);
    if (SC::used($id)) { $this->flash('This service has projects, so it was not deleted. Archive it instead.', 'error'); return $this->redirect('/services'); }
    DB::delete('services', 'id=?', [$id]);
    Audit::log('projects.service.delete', 'service', $id, ['name' => $s['name']]);
    $this->flash('Service deleted.');
    return $this->redirect('/services'.($s['status'] === 'archived' ? '?tab=archived' : '')); } }
