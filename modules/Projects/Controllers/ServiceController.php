<?php
namespace Modules\Projects\Controllers;
use Core\{Audit, Controller, DB, Response, ValidationException};
use Modules\Projects\Services\ServiceCatalog as SC;

/** Services catalogue: list, add, edit, archive / restore, delete unused, and create projects per service × client. */
final class ServiceController extends Controller {
  public function index(): Response {
    $tab = $this->request->str('tab') === 'archived' ? 'archived' : 'active';
    $all = SC::all();
    $n = SC::counts(); /* linked projects per service in one query: open (active / on hold), total and clients */
    $tabCounts = ['active' => 0, 'archived' => 0];
    foreach ($all as $s) { $tabCounts[$s['status']]++; }
    $crm = feature_on('clients');
    return $this->view('projects::services/index', ['title' => 'Services', 'services' => array_values(array_filter($all, static fn ($s) => $s['status'] === $tab)), 'active' => array_values(array_filter($all, static fn ($s) => $s['status'] === 'active')),
      'n' => $n, 'tab' => $tab, 'tabCounts' => $tabCounts, 'clients' => $crm ? SC::clients() : [], 'crm' => $crm, 'styles' => ['css/projects.css'], 'scripts' => ['js/projects.js']]); }

  public function store(): Response {
    SC::save(null, $this->request->all(), $this->uid());
    $this->flash('Service added.');
    return $this->redirect('/services'); }

  public function update(int $id): Response {
    $old = $this->findOr404('services', $id);
    SC::save($old, $this->request->all(), $this->uid());
    $this->flash('Service updated.');
    return $this->redirect('/services'.($old['status'] === 'archived' ? '?tab=archived' : '')); }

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
    return $this->redirect('/services'.($s['status'] === 'archived' ? '?tab=archived' : '')); }

  /** Create one project per selected service × client (skips pairs with an open project). One project opens it. */
  public function bulk(): Response {
    $sids = $this->request->arr('service_ids'); $cids = $this->request->arr('client_ids');
    if (!array_filter($sids)) { throw new ValidationException(['service_ids' => 'Choose at least one service.']); }
    if (!array_filter($cids)) { throw new ValidationException(['client_ids' => 'Choose at least one client.']); }
    ['created' => $ids, 'skipped' => $skip] = SC::bulkCreate($sids, $cids, $this->uid());
    $n = count($ids);
    $sk = $skip ? ' Skipped '.$skip.($skip === 1 ? ' combination that already has' : ' combinations that already have').' an open project.' : '';
    if ($n === 1) { $this->flash('Project created.'.$sk); return $this->redirect('/projects/'.$ids[0]); }
    $this->flash($n ? $n.' projects created.'.$sk : 'No projects created.'.$sk, $n ? 'success' : 'error');
    return $this->redirect(SC::back($this->request->str('return'), '/projects')); } }
