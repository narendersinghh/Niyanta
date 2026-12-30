<?php
namespace Modules\Projects\Controllers;
use Core\{Controller, DB, Response, Session, ValidationException};
use Modules\Projects\Services\{DayUpdate as DU, ProjectService as PS};

/** The day update: today's work report, prepared; only ever the person's own. */
final class DayUpdateController extends Controller {
  public function show(): Response {
    $u = $this->user(); $uid = $this->uid(); $day = DU::day($this->request->str('date')); $r = DU::report($uid, $day); $change = $r && $this->request->str('change') === '1';
    if ($r && (!$change || $r['status'] === 'approved')) { if ($t = Session::getFlash('toast')) { Session::flash('toast', $t); } return $this->redirect('/work-reports/'.$r['id']); }
    if ($r && !str_starts_with($url = DU::editUrl($r), '/work-reports/day')) { return $this->redirect($url); }
    $f = DU::facts($u, $day); $text = $plain = DU::text($f); $ai = ''; $at = '';
    if ($r) { foreach (DU::FIELDS as $k => $c) { $text[$k] = (string) $r[$c]; } }
    elseif ($text['did'] !== '' && !errors() && DU::aiOn($u)) {
      [$kept, $fresh, $busy] = DU::kept($uid, $f); $ai = $kept ? ($fresh ? 'kept' : 'old') : ($busy ? 'idle' : 'auto'); $at = $kept['at'] ?? '';
      if ($ai === 'kept') { foreach ($text as $k => $_) { $text[$k] = (string) ($kept[$k] ?? ''); } } }
    $missed = $day === date('Y-m-d') ? DU::missed($u) : null;
    $to = (int) ($u['manager_id'] ?? 0) ? (string) DB::value("SELECT name FROM users WHERE id=? AND status='active'", [(int) $u['manager_id']]) : '';
    return $this->view('projects::reports/day', ['title' => DU::label($day), 'day' => $day, 'f' => $f, 'text' => $text, 'plain' => array_values($plain), 'r' => $r, 'ai' => $ai, 'at' => $at, 'missed' => $missed, 'to' => $to, 'write' => !$f['empty'] || $r || $this->request->str('write') === '1' || old('did') !== '' || errors(), 'time' => PS::on('time'), 'styles' => ['css/projects.css'], 'scripts' => ['js/projects.js']]); }

  public function send(): Response {
    $u = $this->user(); $day = DU::day($d = $this->request->str('date')); $r = DU::report($this->uid(), $day); $id = $this->request->int('report');
    if ($d !== $day) { throw new ValidationException(['did' => 'This page was open for too long. Please send it again: it now counts for today.']); }
    if ($r && ($id !== (int) $r['id'] || $r['status'] === 'approved')) { $this->flash($r['status'] === 'approved' ? 'This update was already approved. Nothing was changed.' : 'This update was already sent. Nothing was changed.', 'info'); return $this->redirect('/work-reports/'.$r['id']); }
    try { [$rid, $n, $bad] = DU::send($u, $day, $this->request->all(), $r); }
    catch (ValidationException $e) { if (isset($e->errors['period_start'])) { return $this->redirect('/work-reports/day?date='.$day); } throw $e; }
    $this->flash(($r ? 'Update saved.' : 'Update sent. Well done!').($n ? ' '.plural($n, 'task').' changed.' : ''));
    if ($bad) { Session::flash('day_tasks', $bad); }
    return $this->redirect('/work-reports/'.$rid); }

  /** JSON: Goraiya's wording of the person's own facts of the day; ok=false = keep the plain text. */
  public function text(): Response {
    $t = DU::word($this->user(), DU::day($this->request->str('date')), $this->request->str('again') === '1');
    return $this->json($t ? ['ok' => true, 'did' => $t['did'], 'stuck' => $t['stuck'], 'next' => $t['next']] : ['ok' => false]); } }
