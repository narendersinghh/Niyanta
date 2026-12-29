<?php
namespace Modules\Meetings\Controllers;
use Core\{Audit, Controller, DB, Response, ValidationException};
use Modules\Crm\Services\ClientAccess;
use Modules\Meetings\Services\{Attach, Filter, Google, GoogleCalendar, MeetingAccess as MA, Schedule, Summarizer, Upcoming};
use Modules\Projects\Services\ProjectAccess;

/** New meeting dialog (Meetings, client and project pages), the meeting page, answers to invitations, edit / reschedule / cancel, Google Calendar "Try again", "My meetings" and "Add notes / transcript" on a planned meeting. */
final class PlanController extends Controller {
  /** A visible meeting or 404 (attendees always see it). */
  private function meeting(int $id): array {
    $a = Schedule::find($id);
    if (!$a || !Schedule::canSee($this->user(), $a)) { $this->abort(404, 'Meeting not found.'); }
    return $a; }

  private function editable(int $id): array { $a = $this->meeting($id); if (!Schedule::canEdit($this->user(), $a)) { $this->abort(403, 'You cannot change this meeting.'); } return $a; }

  /** Validated [client id, project id]: the project decides the client; both visible and writable for the user. Neither: an internal meeting. */
  private function target(): array { return MA::target($this->user(), $this->request->int('client_id') ?: null, $this->request->int('project_id') ?: null, false); }

  private function input(): array {
    [$cid, $pid] = $this->target();
    return Schedule::fields($this->request->all()) + ['client_id' => $cid, 'project_id' => $pid, 'users' => $this->request->arr('users'), 'contacts' => $this->request->arr('contacts'), 'google' => $this->request->int('google'), 'invite_team' => $this->request->int('invite_team'), 'invite_contacts' => $this->request->int('invite_contacts')]; }

  /** The meeting is saved: send it to Google now and show what happened. A Google problem only adds a line to the message. */
  private function saved(int $id, string $msg): void {
    [$ok, $g] = GoogleCalendar::push($id);
    $this->flash($msg.($g === '' ? '' : ($ok ? ' '.$g : ' Saved in Niyanta, but not in Google Calendar: '.$g.' Open the meeting to try again.')), $ok ? 'success' : 'error'); }

  /** Where the dialog was opened: back there (Meetings page, client Journey, project Client log). */
  private function back2(string $ret, ?int $cid, ?int $pid): Response {
    return $this->redirect(match (true) { $ret === 'client' && $cid => '/clients/'.$cid.'#overview', $ret === 'project' && $pid => '/projects/'.$pid.'?tab=log', default => '/meetings?tab=upcoming' }); }

  public function store(): Response {
    $d = $this->input();
    $id = Schedule::create($d, $this->user());
    $n = count(array_filter(array_map('intval', $d['users']), fn ($x) => $x !== $this->uid()));
    $future = strtotime($d['occurred_at']) > time();
    $this->saved($id, ($future ? 'Meeting scheduled for '.Schedule::when(Schedule::find($id)) : 'Meeting logged').'.'.($n ? ' '.$n.' team member'.($n === 1 ? ' was' : 's were').' notified.' : ''));
    if ($this->request->int('notes_later')) { return $this->redirect('/meetings/event/'.$id.'#notes'); }
    return $this->back2($this->request->str('return'), $d['client_id'], $d['project_id']); }

  public function show(int $id): Response {
    $u = $this->user();
    $a = $this->meeting($id);
    $edit = Schedule::canEdit($u, $a);
    $people = Schedule::attendees($id); $uid = (int) $u['id']; $org = (int) $a['user_id'];
    $me = array_values(array_filter($people, static fn ($p) => $p['kind'] === 'user' && (int) $p['id'] === $uid))[0] ?? null;
    /* pages behind the meeting are linked only for people who may open them (an invited member may not see the client) */
    $t = $a['transcript_id'] ? DB::first('SELECT id, owner_id, client_id, project_id, activity_id FROM meeting_transcripts WHERE id=?', [$a['transcript_id']]) : null;
    $data = ['title' => $a['title'], 'a' => $a, 'people' => $people, 'me' => $me, 'part' => $me || $org === $uid, 'isOrg' => $org === $uid, 'seeNotes' => $t && $this->can('meetings.use') && MA::canSee($u, $t), 'gReady' => Google::configured(), 'google' => $org ? Google::status($org) : null, 'canEdit' => $edit, 'ai' => Summarizer::available(),
      'seeClient' => $a['client_id'] && $this->can('crm.clients.view') && ClientAccess::canSee($u, (int) $a['client_id']), 'seeProject' => $a['project_id'] && feature_on('projects') && ProjectAccess::canSee($u, (int) $a['project_id']), 'logUrl' => Attach::logUrl($a), 'styles' => ['css/crm.css', 'css/meetings.css'], 'scripts' => ['js/meetings.js']];
    if ($edit) { $data['form'] = Schedule::formData($u, $a['client_id'] ? (int) $a['client_id'] : null, $a['project_id'] ? (int) $a['project_id'] : null); }
    return $this->view('meetings::event', $data); }

  public function update(int $id): Response {
    $a = $this->editable($id);
    $d = $this->input();
    if ($a['transcript_id'] && ((int) $d['client_id'] !== (int) $a['client_id'] || (int) $d['project_id'] !== (int) $a['project_id'])) { DB::update('meeting_transcripts', ['client_id' => $d['client_id'], 'project_id' => $d['project_id']], 'activity_id=?', [$id]); }
    [$moved, $added] = Schedule::update($id, $d, $this->user());
    $this->saved($id, ($moved ? 'Meeting rescheduled to '.Schedule::when(Schedule::find($id)).'.' : 'Meeting updated.').($added ? ' '.count($added).' new attendee'.(count($added) === 1 ? '' : 's').' notified.' : ''));
    return $this->redirect('/meetings/event/'.$id); }

  public function cancel(int $id): Response {
    $a = $this->editable($id);
    $was = $a['meeting_status'] === 'cancelled'; $do = $this->request->str('do'); $restore = $do !== '' ? $do === 'restore' : $was;
    if ($restore !== $was) { $this->flash($was ? 'This meeting is already cancelled.' : 'This meeting is already planned.', 'info'); return $this->redirect('/meetings/event/'.$id); } /* sent twice, or changed by someone else meanwhile */
    Schedule::cancel($id, mb_substr($this->request->str('note'), 0, 500), $this->user(), $restore);
    $this->saved($id, $restore ? 'Meeting is back on. Attendees were told.' : 'Meeting cancelled. Attendees were told.');
    return $this->redirect('/meetings/event/'.$id); }

  /** Delete a planned meeting without notes. One still to come is cancelled first, so everyone invited hears about it and it leaves Google Calendar. */
  public function destroy(int $id): Response {
    $a = $this->editable($id);
    if ($a['transcript_id']) { $this->flash('This meeting has notes. Delete it on the page of the notes.', 'info'); return $this->redirect('/meetings/event/'.$id); }
    $over = strtotime($a['ends_at'] ?: $a['occurred_at']) <= time();
    if (!$over && $a['meeting_status'] !== 'cancelled') { Schedule::cancel($id, '', $this->user()); }
    if ($over) { DB::delete('meeting_plans', 'activity_id=?', [$id]); } /* a past event stays in Google Calendar; a coming one is taken off by the calendar job */
    DB::delete('client_activities', "id=? AND type='meeting'", [$id]);
    Audit::log('meetings.schedule.delete', 'meeting_log', $id, ['title' => $a['title'], 'at' => $a['occurred_at']]);
    $this->flash('Meeting deleted.');
    return $this->redirect('/meetings?tab=upcoming'); }

  /** "Try again" after a Google problem, or put a meeting saved without Google on the organiser's calendar. */
  public function google(int $id): Response {
    $a = $this->editable($id);
    if ($a['meeting_status'] === 'cancelled' && !$a['google_event_id']) { $this->flash('This meeting is cancelled.', 'info'); return $this->redirect('/meetings/event/'.$id); }
    if (!GoogleCalendar::queue($a, true)) { $this->flash(strtotime($a['ends_at'] ?: $a['occurred_at']) <= time() ? 'This meeting is over.' : 'The organiser has not connected Google Calendar.', 'info'); return $this->redirect('/meetings/event/'.$id); }
    [$ok, $msg] = GoogleCalendar::push($id);
    $this->flash($msg, $ok ? 'success' : 'error');
    return $this->redirect('/meetings/event/'.$id); }

  /** An invited team member answers: yes, maybe or no. */
  public function respond(int $id): Response {
    $a = $this->meeting($id); $r = $this->request->str('response');
    if (!in_array($r, ['yes', 'maybe', 'no'], true) || !Schedule::isAttendee($id, $this->uid())) { $this->abort(404, 'Invitation not found.'); }
    if ($a['meeting_status'] === 'cancelled') { $this->flash('This meeting was cancelled.', 'info'); return $this->back(); }
    Schedule::respond($a, $this->user(), $r);
    $this->flash(['yes' => 'Great, you are going.', 'maybe' => 'Noted as maybe.', 'no' => 'Noted. The organiser was told you can\'t join.'][$r]);
    return $this->back(); }

  /** Own upcoming meetings, for members who are invited but do not work with the Meetings page. */
  public function mine(): Response {
    if ($this->can('meetings.use')) { return $this->redirect('/meetings?tab=upcoming'); }
    $f = Filter::from($this->request); $u = $this->user();
    return $this->view('meetings::my', ['title' => 'My meetings', 'rows' => Upcoming::mine($u, 50, $f), 'f' => $f, 'options' => $f->options($u, true), 'styles' => ['css/meetings.css']]); }

  /** "Add notes / transcript": the same pipeline as the Log activity dialog (paste, upload, Fireflies), linked to this meeting. */
  public function notes(int $id): Response {
    $u = $this->user();
    $a = $this->editable($id);
    $doc = Attach::fromRequest($this->request, $u) ?? throw new ValidationException(['mt_text' => 'Paste notes, choose a file or pick a Fireflies meeting.']);
    if (empty($doc['meeting_at'])) { $doc['meeting_at'] = $a['occurred_at']; }
    $doc['title'] = $a['title'];
    if ($dup = Attach::duplicateLog($doc, $u, $id)) { $this->flash('These notes are already logged as "'.$dup['title'].'". Opened them instead.', 'info'); return $this->redirect('/meetings/'.$dup['transcript_id']); }
    $msg = Attach::save($doc, $u, $id, $a['client_id'] ? (int) $a['client_id'] : null, $a['project_id'] ? (int) $a['project_id'] : null);
    Audit::log('meetings.schedule.notes', 'meeting_log', $id);
    $this->flash($msg);
    $tid = (int) DB::value('SELECT MIN(id) FROM meeting_transcripts WHERE activity_id=?', [$id]);
    return $this->redirect($tid ? '/meetings/'.$tid : '/meetings/event/'.$id); } }
