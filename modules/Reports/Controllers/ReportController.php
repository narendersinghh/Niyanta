<?php
namespace Modules\Reports\Controllers;
use Core\{Audit, Controller, DB, Response};
use Modules\Reports\Services\{Download, Metrics, Notes, Period, ReportPdf, Reports, Tiles};

/** Company Reports: four tabs, their detail pages and downloads. Everything here needs reports.view, which covers the whole company. */
final class ReportController extends Controller {
  private function period(): Period { return Period::make(['p' => $this->request->str('p'), 'd' => $this->request->str('d'), 'from' => $this->request->str('from'), 'to' => $this->request->str('to')]); }
  /** Which projects the Projects tab lists. */
  private function projectFilter(): string { $s = $this->request->str('show'); return in_array($s, ['completed', 'all'], true) ? $s : 'open'; }
  private function known(string $tab): void { if (!isset(Reports::tabs()[$tab])) { $this->abort(404, 'This report is switched off.'); } }
  private function assets(): array { return ['styles' => ['css/reports.css'], 'scripts' => ['js/reports.js']]; }
  /** Lists of the note dialog: who can get one and what it can be about. $on: the open report page. */
  private function noteLists(Period $p, string $on = '', array $tiles = []): array {
    return ['noteDialog' => ['p' => $p, 'on' => $on, 'tiles' => $tiles, 'people' => array_diff_key(DB::pairs("SELECT id, name FROM users WHERE status='active' ORDER BY name"), [$this->uid() => 1]), 'projects' => feature_on('projects') ? Reports::names('projects', str_starts_with($on, 'projects/') ? (int) substr($on, 9) : 0) : [], 'clients' => feature_on('clients') ? Reports::names('clients', str_starts_with($on, 'clients/') ? (int) substr($on, 8) : 0) : []]]; }

  public function index(): Response { return $this->tab((string) array_key_first(Reports::tabs())); }

  public function tab(string $tab): Response {
    $this->known($tab);
    $p = $this->period(); $show = $this->projectFilter();
    if ($id = $this->request->int('id')) { return $this->redirect('/reports/'.$tab.'/'.$id.'?'.http_build_query($p->query())); } /* the "choose one" menu */
    $rows = Reports::rows($tab, $p, $show);
    return $this->view('reports::index', ['title' => 'Company Reports', 'tab' => $tab, 'p' => $p, 'show' => $show, 'rows' => $rows, 'totals' => Reports::totals($tab, $p, $rows), 'trend' => Metrics::trend($p, Reports::scope($tab, 0, $show)),
      'notes' => in_array($tab, ['managers', 'members'], true) ? Notes::unreadBy() : [], 'names' => Reports::names($tab)] + $this->noteLists($p) + $this->assets()); }

  public function show(string $tab, int $id): Response {
    $this->known($tab);
    $p = $this->period(); $d = Reports::detail($tab, $id, $p);
    if (!$d && $tab === 'managers' && Reports::members($p, $id)) { return $this->redirect('/reports/members/'.$id.'?'.http_build_query($p->query())); } /* no longer manages anything */
    if (!$d) { $this->abort(404, 'There is no report for this page.'); }
    $person = $tab === 'managers' || $tab === 'members';
    return $this->view('reports::show', ['title' => $d['row']['name'].' report', 'tab' => $tab, 'id' => $id, 'p' => $p, 'd' => $d, 'r' => $d['row'], 'person' => $person, 'notes' => $person ? Notes::about($id) : Notes::on(rtrim($tab, 's'), $id), 'names' => Reports::names($tab, $id), 'tiles' => $tiles = Tiles::detail($tab, $d, $p)] + $this->noteLists($p, $tab.'/'.$id, $tiles) + $this->assets()); }

  public function csv(string $tab): Response {
    $this->known($tab);
    $p = $this->period(); [$head, $rows] = Download::table($tab, Reports::rows($tab, $p, $this->projectFilter()));
    return Response::csv($head, $rows, 'company-report-'.$tab.'-'.$p->slug().'.csv', null, static fn (int $n) => Audit::log('reports.report.export', null, null, ['report' => $tab, 'format' => 'csv', 'period' => $p->slug(), 'rows' => $n])); }

  public function pdf(string $tab): Response {
    $this->known($tab);
    $p = $this->period(); $show = $this->projectFilter(); $rows = Reports::rows($tab, $p, $show);
    $pdf = ReportPdf::tab($tab, $p, $rows, Reports::totals($tab, $p, $rows), Metrics::trend($p, Reports::scope($tab, 0, $show)));
    Audit::log('reports.report.export', null, null, ['report' => $tab, 'format' => 'pdf', 'period' => $p->slug(), 'rows' => count($rows)]);
    return Response::download($pdf, 'company-report-'.$tab.'-'.$p->slug().'.pdf', 'application/pdf'); }

  public function showPdf(string $tab, int $id): Response {
    $this->known($tab);
    $p = $this->period(); $d = Reports::detail($tab, $id, $p) ?? $this->abort(404, 'There is no report for this page.');
    Audit::log('reports.report.export', $tab === 'projects' ? 'project' : ($tab === 'clients' ? 'client' : 'user'), $id, ['report' => $tab, 'format' => 'pdf', 'period' => $p->slug()]);
    return Response::download(ReportPdf::detail($tab, $p, $d), trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($d['row']['name'])), '-').'-report-'.$p->slug().'.pdf', 'application/pdf'); } }
