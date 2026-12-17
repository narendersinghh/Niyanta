<?php
namespace Modules\Projects\Controllers;
use Core\{Audit, Controller, DB, Response, ValidationException};
use Modules\Projects\Services\{ProjectService as PS, ServiceCatalog as SC};

/** Services catalogue: list, add, edit, archive / restore, delete unused, and create projects per service × client. */
final class ServiceController extends Controller {
  public function index(): Response {
    $tab = $this->request->str('tab') === 'archived' ? 'archived' : 'active';
    $all = SC::all();
    /* project counts per service in one query: open (active / on hold) and total */
    $n = array_column(DB::all("SELECT service_id, COUNT(*) AS total, SUM(status IN ".SC::OPEN.") AS open, COUNT(DISTINCT client_id) AS clients FROM projects WHERE service_id IS NOT NULL GROUP BY service_id"), null, 'service_id');
    $tabCounts = ['active' => 0, 'archived' => 0];
    foreach ($all as $s) { $tabCounts[$s['status']]++; }
    $crm = feature_on('clients');
    return $this->view('projects::services/index', ['title' => 'Services', 'services' => array_values(array_filter($all, static fn ($s) => $s['status'] === $tab)), 'active' => array_values(array_filter($all, static fn ($s) => $s['status'] === 'active')),
      'n' => $n, 'tab' => $tab, 'tabCounts' => $tabCounts, 'clients' => $crm ? SC::clients() : [], 'crm' => $crm, 'styles' => ['css/projects.css'], 'scripts' => ['js/projects.js']]); }

  private function data(?int $id): array {
    $d = $this->validate(['name' => 'required|max:120|unique:services,name'.($id ? ",$id" : ''), 'description' => 'nullable|max:5000', 'color' => 'required|in:'.implode(',', PS::COLORS)], ['name' => 'Service name']);
    return $d + ['updated_at' => date('Y-m-d H:i:s')]; }

  public function store(): Response {
    $d = $this->data(null);
    $id = DB::insert('services', $d + ['status' => 'active', 'created_by' => $this->uid(), 'created_at' => $d['updated_at']]);
    Audit::log('projects.service.create', 'service', $id, ['name' => $d['name']]);
    $this->flash('Service added.');
    return $this->redirect('/services'); }

  public function update(int $id): Response {
    $old = $this->findOr404('services', $id);
    $d = $this->data($id);
    DB::update('services', $d, 'id=?', [$id]);
    Audit::log('projects.service.update', 'service', $id, ['changed' => array_keys(array_diff_assoc(array_map('strval', array_diff_key($d, ['updated_at' => 1])), array_map('strval', array_intersect_key($old, $d))))]);
    $this->flash('Service updated.');
    return $this->redirect('/services'.($old['status'] === 'archived' ? '?tab=archived' : '')); }

  /** Archive (hidden from pickers, existing projects keep it) or restore. */
  public function status(int $id): Response {
    $s = $this->findOr404('services', $id);
    $to = $this->request->str('status');
    if (!isset(SC::STATUSES[$to])) { throw new ValidationException(['status' => 'Choose a valid status.']); }
    if ($to !== $s['status']) {
      DB::update('services', ['status' => $to, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
      Audit::log('projects.service.status', 'service', $id, ['before' => $s['status'], 'after' => $to]);
      $this->flash($s['name'].($to === 'archived' ? ' archived. Its projects keep the service.' : ' restored.')); }
    return $this->redirect('/services'.($to === 'archived' ? '' : '?tab=archived')); }

  /** Delete a service no project uses (otherwise archive it, so reports and filters keep working). */
  public function destroy(int $id): Response {
    $s = $this->findOr404('services', $id);
    if (DB::value('SELECT 1 FROM projects WHERE service_id=? LIMIT 1', [$id])) { $this->flash('This service has projects, so it was not deleted. Archive it instead.', 'error'); return $this->redirect('/services'); }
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
