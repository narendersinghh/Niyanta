<?php
namespace Modules\Crm\Controllers;
use Core\Response;
use Modules\Crm\Services\{ClientLink, ClientRequests as CR};
use Modules\Projects\Services\ProjectService as PS;

/** For the team: the private link of a client, and the requests clients sent through it. */
final class ClientRequestController extends CrmController {
  /** Copyable link: people who edit the client. New link: the old address stops at once. */
  public function renew(int $id): Response {
    $this->client($id); ClientLink::renew($id, $this->uid());
    $this->flash('New link made. The old one does not work any more.');
    return $this->redirect('/clients/'.$id.'#link'); }

  public function toggle(int $id): Response {
    $this->client($id); $on = $this->request->str('on') === '1';
    ClientLink::get($id, $this->uid()); ClientLink::enable($id, $on);
    $this->flash($on ? 'The private link works again.' : 'The private link is switched off.');
    return $this->redirect('/clients/'.$id.'#link'); }

  /** ?state=new|accepted|done|declined, ?client=, ?project=; ?make=<id> opens the "Make task" dialog of a request. */
  public function index(): Response {
    $u = $this->user(); $r = $this->request;
    $f = ['client' => $r->int('client'), 'project' => $r->int('project')];
    $one = ($x = $r->int('r')) ? CR::find($u, $x) : null; /* from a notification: the tab the request is in now */
    $f['state'] = isset(CR::STATES[$s = $r->str('state')]) ? $s : ($one['state'] ?? 'new');
    $page = CR::page($u, $f);
    $make = ($id = $r->int('make')) ? CR::find($u, $id) : null; $mk = null;
    if ($make && $make['state'] === 'new') {
      $projects = CR::projects($u, $make);
      $pid = (int) old('project_id', 0) ?: ($make['project_id'] && isset($projects[$make['project_id']]) ? (int) $make['project_id'] : (count($projects) === 1 ? (int) array_key_first($projects) : 0));
      if (!isset($projects[$pid])) { $pid = 0; }
      $mk = ['r' => $make, 'projects' => $projects, 'pid' => $pid, 'team' => $pid ? PS::team($pid) : [], 'title' => CR::title($make)]; }
    $name = $f['client'] ? \Core\DB::value('SELECT name FROM clients WHERE id=?', [$f['client']]) : ($f['project'] ? \Core\DB::value('SELECT name FROM projects WHERE id=?', [$f['project']]) : null);
    return $this->view('crm::requests/index', ['title' => 'Client requests', 'p' => $page, 'f' => $f, 'counts' => CR::counts($u, $f), 'mk' => $mk, 'only' => $page['items'] ? $name : null, 'styles' => ['css/crm.css', 'css/projects.css', 'css/files.css'], 'scripts' => ['js/files.js', 'js/taskdialog.js']]); }

  private function item(int $id): array { return CR::find($this->user(), $id) ?? $this->abort(404, 'Request not found.'); }

  public function task(int $id): Response {
    $tid = CR::makeTask($this->user(), $this->item($id), $this->request->only(['title', 'project_id', 'assignee_id', 'due_date']));
    $this->flash('Task created. The client sees the request as “In progress”.');
    return $this->redirect('/tasks/'.$tid); }

  private function close(int $id, string $status, string $msg): Response {
    $r = $this->item($id);
    if (!CR::canAnswer($this->user(), $r)) { $this->abort(403, 'You cannot answer this request.'); }
    CR::close($this->user(), $r, $status, $this->request->str('note'));
    $this->flash($msg);
    return $this->redirect('/client-requests'); }

  public function decline(int $id): Response { return $this->close($id, 'declined', 'Request declined.'); }
  public function done(int $id): Response { return $this->close($id, 'done', 'Request marked as done.'); } }
