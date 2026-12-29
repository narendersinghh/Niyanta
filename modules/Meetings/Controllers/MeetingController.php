<?php
namespace Modules\Meetings\Controllers;
use Core\{Audit, Controller, DB, Gate, Notify, Response, Session, ValidationException};
use Modules\Crm\Services\ClientAccess;
use Modules\Meetings\Services\{Attach, Detector, Filter, Fireflies, FirefliesError, Inbox, MeetingAccess as MA, MeetingService, NotetakerError, Notetakers, Parser, Recap, Same, Schedule, Summarizer, Ui, Upcoming};
use Modules\Projects\Services\{ProjectAccess as PA, ProjectService as PS};

/** Meetings page (Upcoming, Meetings with To sort beside it, Connections; filtered by Services\Filter), transcript detail, upload preview, sorting (incl. quick-assign to a planned meeting), summaries, action items and connections. */
final class MeetingController extends Controller {
  private const TABS = ['upcoming', 'all', 'connections'], OLD = ['sort' => 'all', 'recent' => 'all']; /* older notifications link to the two former tabs */

  /** A visible transcript or 404. */
  private function transcript(int $id): array {
    $t = DB::first('SELECT mt.*, a.title AS log_title, a.client_id AS log_client, a.project_id AS log_project, COALESCE(NULLIF(c.company,\'\'), c.name) AS client_name, p.name AS project_name, o.name AS owner_name FROM meeting_transcripts mt LEFT JOIN client_activities a ON a.id=mt.activity_id LEFT JOIN clients c ON c.id=mt.client_id LEFT JOIN projects p ON p.id=mt.project_id LEFT JOIN users o ON o.id=mt.owner_id WHERE mt.id=?', [$id]);
    if (!$t || !MA::canSee($this->user(), $t)) { $this->abort(404, 'Meeting not found.'); }
    return $t; }

  private function editable(int $id): array { $t = $this->transcript($id); if (!MA::canEdit($this->user(), $t)) { $this->abort(403, 'You cannot change this meeting.'); } return $t; }

  /** Visible clients and projects for the sort / upload selects. */
  private function targets(): array {
    $u = $this->user();
    [$w, $p] = ClientAccess::where($u, 'c.id');
    $clients = $this->can('crm.clients.manage') ? DB::pairs("SELECT c.id, COALESCE(NULLIF(c.company,''), c.name) FROM clients c WHERE $w AND c.status<>'inactive' ORDER BY 2 LIMIT 2000", $p) : [];
    $projects = [];
    if (feature_on('projects') && $this->can('crm.clients.manage')) { [$pw, $pp] = PA::scope($u, 'p.id'); $projects = DB::all("SELECT p.id, p.name, p.client_id FROM projects p WHERE $pw AND p.status NOT IN ('completed','inactive') AND ".PS::activeSql('p').' ORDER BY p.name LIMIT 2000', $pp); }
    return ['clientOptions' => $clients, 'projectRows' => array_values(array_filter($projects, static fn ($r) => !$r['client_id'] || isset($clients[$r['client_id']])))]; }

  /** Validated [client id, project id]: the project decides the client; both must be visible and writable for the user. */
  private function target(?int $cid, ?int $pid, bool $required): array { return MA::target($this->user(), $cid, $pid, $required); }

  public function index(): Response {
    $u = $this->user();
    [$w, $p] = MA::scope($u, 'mt');
    $cols = "SELECT mt.id, mt.title, mt.source, mt.tool, mt.meeting_at, mt.created_at, mt.duration_min, mt.status, mt.confidence, mt.reasons, mt.summary_status, mt.summary_error, mt.client_id, mt.project_id, mt.activity_id, mt.chars, mt.owner_id, mt.reviewed_at, mt.dismissed_at, mt.participants, mt.summary, mt.actions, COALESCE(NULLIF(c.company,''), c.name) AS client_name, p.name AS project_name, o.name AS owner_name";
    $from = " FROM meeting_transcripts mt LEFT JOIN clients c ON c.id=mt.client_id LEFT JOIN projects p ON p.id=mt.project_id LEFT JOIN users o ON o.id=mt.owner_id WHERE $w";
    $sel = $cols.$from;
    $f = Filter::from($this->request); [$fw, $fp] = $f->notes(); $p = [...$p, ...$fp]; $sel .= $fw;
    $counts = array_map('intval', DB::first("SELECT COALESCE(SUM(mt.status='to_sort'),0) AS sort, COALESCE(SUM(".Filter::REVIEW."),0) AS review, COALESCE(SUM(mt.status='linked' AND mt.reviewed_at IS NOT NULL),0) AS done, COALESCE(SUM(mt.status='dismissed'),0) AS dismissed, COALESCE(SUM(mt.status<>'to_sort'),0) AS total FROM meeting_transcripts mt WHERE $w$fw", $p));
    $upcoming = Schedule::upcoming($u, null, null, 30, false, $f->planned());
    $counts['upcoming'] = count($upcoming);
    $t = $this->request->str('tab'); $t = self::OLD[$t] ?? $t;
    $tab = in_array($t, self::TABS, true) ? $t : ($counts['sort'] + $counts['review'] || $f->active() ? 'all' : 'upcoming');
    $data = ['title' => 'Meetings', 'tab' => $tab, 'f' => $f, 'options' => $tab === 'connections' ? [] : $f->options($u), 'counts' => $counts, 'newDialog' => Ui::newDialog(['return' => 'meetings']), 'canPlan' => Schedule::canPlan($u), 'conns' => Notetakers::forUser((int) $u['id']), 'providers' => Notetakers::all(), 'manager' => MA::manager($u), 'ai' => Summarizer::available(), 'styles' => ['css/crm.css', 'css/meetings.css'], 'scripts' => ['js/meetings.js']] + $this->targets();
    if ($tab === 'upcoming') { $data['upcoming'] = $upcoming; $data['needsNotes'] = Schedule::needsNotes($u, 20, $f->planned()); }
    elseif ($tab === 'all') {
      $data['toSort'] = $counts['sort'] ? DB::all("$sel AND mt.status='to_sort' ORDER BY mt.id DESC LIMIT 50", $p) : [];
      $data['planned'] = $this->can('crm.clients.manage') ? Schedule::candidates($u, $data['toSort']) : [];
      $sql = $sel.match ($f->state) { 'new' => ' AND '.Filter::REVIEW, 'done' => " AND mt.status='linked' AND mt.reviewed_at IS NOT NULL", 'dismissed' => " AND mt.status='dismissed'", default => " AND mt.status<>'to_sort'" };
      if ($f->source !== '') { $sql .= ' AND mt.source=?'; $p[] = $f->source; }
      $data['p'] = DB::paginate($sql.' ORDER BY COALESCE(mt.meeting_at, mt.created_at) DESC, mt.id DESC', $p, 25);
      $data['who'] = Filter::people([...$data['p']['items'], ...$data['toSort']]); }
    else {
      $data['google'] = Upcoming::googleCard($u, false, true);
      $data['team'] = $data['manager'] ? Notetakers::stats() : [];
      $data['inbox'] = Inbox::address(); $data['inboxState'] = \Core\Settings::json('meetings.inbox_state'); $data['inboxOn'] = Inbox::configured();
      $data['stats'] = $data['manager'] ? Inbox::stats() : [];
      $data['dropped'] = $data['manager'] ? DB::all("SELECT from_email, subject, reason, created_at FROM meeting_mail_log WHERE outcome='dropped' ORDER BY id DESC LIMIT 8") : []; }
    return $this->view('meetings::index', $data); }

  public function show(int $id): Response {
    $u = $this->user();
    $t = $this->transcript($id);
    if (!$t['reviewed_at'] && $t['status'] === 'linked' && in_array($t['summary_status'], ['done', 'failed'], true) && ((int) $t['owner_id'] === (int) $u['id'] || MA::manager($u))) { DB::update('meeting_transcripts', ['reviewed_at' => date('Y-m-d H:i:s')], 'id=?', [$id]); }
    $pid = $t['project_id'] ? (int) $t['project_id'] : null;
    $taskOk = $pid && feature_on('projects') && PA::canManageTasks($u, $pid);
    $todoOk = feature_on('todos') && class_exists(\Modules\Todos\Services\Todos::class) && \Modules\Todos\Services\Todos::canCreate($u);
    return $this->view('meetings::show', ['title' => $t['title'], 't' => $t, 'summary' => json_decode((string) $t['summary'], true), 'people' => json_decode((string) $t['participants'], true) ?: [], 'reasons' => json_decode((string) $t['reasons'], true) ?: [], 'others' => Same::others($id),
      'actions' => json_decode((string) $t['actions'], true) ?: [], 'canEdit' => MA::canEdit($u, $t), 'canDelete' => $del = MA::canDelete($u, $t), 'delLog' => $del && self::logDeletable($u, $t), 'keep' => MeetingService::keepDays(), 'ai' => Summarizer::available(),
      'taskOk' => $taskOk, 'team' => $taskOk ? PS::team($pid) : [], 'todoOk' => $todoOk, 'assignable' => $todoOk ? \Modules\Todos\Services\Todos::assignable($u) : [],
      'logUrl' => $t['activity_id'] ? Attach::logUrl(['id' => $t['activity_id'], 'client_id' => $t['log_client'], 'project_id' => $t['log_project']]) : null, 'styles' => ['css/crm.css', 'css/meetings.css'], 'scripts' => ['js/meetings.js']] + ($t['status'] === 'to_sort' ? $this->targets() : [])); }

  /** AJAX preview of an upload / paste / Fireflies pick: parsed details and the detected client + project with reasons (JSON). */
  public function preview(): Response {
    $u = $this->user();
    $doc = Attach::fromRequest($this->request, $u);
    if (!$doc) { return $this->json(['error' => 'Paste notes, choose a file or pick a Fireflies meeting first.'], 422); }
    $cid = $this->request->int('mt_ctx_client') ?: null; $pid = $this->request->int('mt_ctx_project') ?: null;
    if ($cid && !ClientAccess::canSee($u, $cid)) { $cid = null; }
    if ($pid && !(feature_on('projects') && PA::canSee($u, $pid))) { $pid = null; }
    $emails = array_values(array_filter(array_column($doc['participants'], 'email')));
    $free = Detector::detect(['user' => $u, 'title' => $doc['title'], 'text' => $doc['text'], 'emails' => $emails]);
    $det = $pid || $cid ? Detector::detect(['user' => $u, 'project_id' => $pid, 'client_id' => $cid, 'title' => $doc['title'], 'text' => $doc['text'], 'emails' => $emails, 'explicit_reason' => $pid ? 'Logged from this project' : 'Logged on this client']) : $free;
    if ($det !== $free && $free['client_id'] && (int) $free['client_id'] === (int) $det['client_id']) { $det['reasons'] = array_values(array_unique([...$free['reasons'], ...array_slice($det['reasons'], 1)])); }
    $warn = [];
    if (!$pid && $cid && $free['client_id'] && (int) $free['client_id'] !== $cid && $free['confidence'] !== 'low') { $warn[] = 'These notes look like they belong to '.$free['client_name'].' ('.implode('; ', $free['reasons']).'). Saving here logs them on this client.'; }
    if ($pid && $free['project_id'] && (int) $free['project_id'] !== $pid && $free['confidence'] === 'high') { $warn[] = 'These notes look like project '.$free['project_name'].'. Saving here logs them on this project.'; }
    $dup = Attach::duplicateLog($doc, $u);
    $at = $doc['meeting_at'] ? date('Y-m-d\TH:i', strtotime($doc['meeting_at'])) : null;
    return $this->json(['ok' => true, 'title' => $doc['title'], 'meeting_at' => $at, 'meeting_label' => $doc['meeting_at'] ? fdatetime($doc['meeting_at']) : null, 'duration_min' => $doc['duration_min'],
      'participants' => array_slice(array_map(static fn ($x) => $x['name'] ? $x['name'].($x['email'] ? ' <'.$x['email'].'>' : '') : $x['email'], $doc['participants']), 0, 12), 'participant_count' => count($doc['participants']),
      'format' => $doc['format'], 'tool' => Recap::label($doc['tool'] ?? null, $doc['source']), 'chars' => mb_strlen((string) $doc['text']),
      'client' => $det['client_id'] ? ['id' => (int) $det['client_id'], 'name' => $det['client_name']] : null, 'project' => $det['project_id'] ? ['id' => (int) $det['project_id'], 'name' => $det['project_name']] : null,
      'confidence' => $det['confidence'], 'reasons' => $det['reasons'], 'warnings' => $warn, 'duplicate' => $dup ? ['title' => $dup['title'], 'url' => url($dup['url'])] : null,
      'ai' => Summarizer::available(), 'notice' => Summarizer::available() ? 'Goraiya writes the summary into the log after saving.' : 'AI summaries are off: the notes are attached without a summary.']); }

  /** Standalone upload on the Meetings page: logged now when a client or project is chosen, else kept in To sort. */
  public function upload(): Response {
    $u = $this->user();
    $doc = Attach::fromRequest($this->request, $u) ?? throw new ValidationException(['mt_text' => 'Paste notes, choose a file or pick a Fireflies meeting.']);
    $r = MeetingService::upload($u, $doc, $this->request->all());
    if (isset($r['logged'])) { $this->flash('This meeting is already logged as "'.$r['logged']['title'].'". Opened it instead.', 'info'); return $this->redirect('/meetings/'.$r['logged']['transcript_id']); }
    if ($r['duplicate'] && !MA::canSee($u, DB::find('meeting_transcripts', $r['id']))) { $this->flash('A colleague already added the notes of this meeting. Yours were merged with that copy.', 'info'); return $this->toList(); }
    $this->flash($r['duplicate'] ? 'Merged with the copy of this meeting that arrived earlier.' : ($r['created_log'] ? 'Meeting logged.' : 'Saved to To sort: pick the client and project.'));
    return $this->redirect('/meetings/'.$r['id']); }

  /** To sort > pick client / project (or non-project activity of a client) and create the log. */
  public function assign(int $id): Response {
    $u = $this->user();
    $t = $this->editable($id);
    if ($t['status'] === 'linked' && $t['activity_id']) { $this->flash('This meeting is already logged.'); return $this->redirect('/meetings/'.$id); }
    if ($aid = $this->request->int('activity_id')) {
      $a = Schedule::find($aid);
      if (!$a || !Schedule::canSee($u, $a) || !Schedule::canEdit($u, $a)) { throw new ValidationException(['client_id' => 'Choose one of your meetings.']); }
      if ($a['transcript_id']) { throw new ValidationException(['client_id' => 'That meeting already has notes.']); }
      MeetingService::link($t, $aid);
      if ($t['summary_status'] === 'skipped') { MeetingService::fillBody(DB::find('meeting_transcripts', $id)); }
      Audit::log('meetings.transcript.assign', 'meeting', $id, ['client_id' => $a['client_id'], 'project_id' => $a['project_id'], 'activity_id' => $aid, 'planned' => true]);
      $this->flash('Notes attached to the meeting "'.$a['title'].'".');
      return $this->request->str('return') === 'list' ? $this->toList() : $this->redirect('/meetings/'.$id); }
    $d = $this->validate(['client_id' => 'nullable|integer', 'project_id' => 'nullable|integer']);
    [$cid, $pid] = $this->target($d['client_id'] ?: null, $d['project_id'] ?: null, true);
    DB::update('meeting_transcripts', ['client_id' => $cid, 'project_id' => $pid, 'confidence' => 'high', 'reasons' => json_encode(['Sorted by '.$u['name']]), 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
    $aid = MeetingService::createLog(DB::find('meeting_transcripts', $id));
    if ($t['summary_status'] === 'skipped') { MeetingService::fillBody(DB::find('meeting_transcripts', $id)); }
    Audit::log('meetings.transcript.assign', 'meeting', $id, ['client_id' => $cid, 'project_id' => $pid, 'activity_id' => $aid]);
    $this->flash('Meeting logged'.($pid ? ' on the project.' : ' as non-project activity.'));
    return $this->request->str('return') === 'list' ? $this->toList() : $this->redirect('/meetings/'.$id); }

  public function dismiss(int $id): Response {
    $t = $this->editable($id);
    if (!in_array($t['status'], ['to_sort', 'dismissed'], true)) { $this->flash('These notes are already in a meeting log.', 'info'); return $this->toList(); } /* sorted meanwhile, e.g. from an old page */
    DB::update('meeting_transcripts', ['status' => $t['status'] === 'dismissed' ? 'to_sort' : 'dismissed', 'dismissed_at' => $t['status'] === 'dismissed' ? null : date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
    Audit::log('meetings.transcript.dismiss', 'meeting', $id);
    $this->flash($t['status'] === 'dismissed' ? 'Back in To sort.' : 'Dismissed. It is deleted after '.MeetingService::DISMISSED_DAYS.' days; until then you find it under Meetings.');
    return $this->toList(); }

  /** Back to the list the user came from, with its filters and page. */
  private function toList(): Response {
    $ref = (string) ($_SERVER['HTTP_REFERER'] ?? ''); $q = [];
    if (str_ends_with((string) parse_url($ref, PHP_URL_PATH), '/meetings')) { parse_str((string) parse_url($ref, PHP_URL_QUERY), $q); $q = array_filter(array_intersect_key($q, array_flip(['q', 'client', 'project', 'person', 'state', 'source', 'page'])), 'is_string'); }
    return $this->redirect('/meetings?'.http_build_query(['tab' => 'all'] + $q)); }

  /** Queue (or re-run) the Goraiya summary. */
  public function summarise(int $id): Response {
    $t = $this->editable($id);
    if (!Summarizer::available()) { $this->flash('AI summaries are off or no AI model is set up (Settings › AI assistant).', 'error'); return $this->redirect('/meetings/'.$id); }
    if ($t['summary_status'] === 'summarising') { $this->flash('The summary is being written right now.'); return $this->redirect('/meetings/'.$id); }
    if (!$t['transcript'] && !$t['source_summary']) { $this->flash('The transcript text was removed by the retention policy.', 'error'); return $this->redirect('/meetings/'.$id); }
    DB::update('meeting_transcripts', ['summary_status' => 'new', 'summary_error' => null, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
    Audit::log('meetings.summary.queue', 'meeting', $id);
    $this->flash('Summary queued. Goraiya writes it in the background within a minute or two.');
    return $this->redirect('/meetings/'.$id); }

  /** Ticked action items become project tasks (needs task rights on the project) or to-dos (Todos module), with assignee and due date; the steps go into the description. With "one" all ticked items become a single task (assignee and kind of the first). */
  public function actions(int $id): Response {
    $u = $this->user();
    $t = $this->editable($id);
    $s = json_decode((string) $t['summary'], true);
    $items = $s['action_items'] ?? [];
    $done = json_decode((string) $t['actions'], true) ?: [];
    $pick = $this->request->arr('items');
    if (!$pick) { throw new ValidationException(['items' => 'Tick at least one action item.']); }
    $pid = $t['project_id'] ? (int) $t['project_id'] : null;
    $now = date('Y-m-d H:i:s'); $made = [];
    $jobs = [];
    foreach ($pick as $i => $row) {
      $i = (int) $i;
      if (!isset($items[$i]) || isset($done[$i]) || !is_array($row) || empty($row['on'])) { continue; }
      $jobs[] = ['of' => [$i], 'kind' => ($row['kind'] ?? 'task') === 'todo' ? 'todo' : 'task', 'who' => (int) ($row['assignee'] ?? 0) ?: null, 'text' => trim((string) preg_replace('/\s+/u', ' ', (string) ($row['title'] ?? ''))) ?: $items[$i]['text'],
        'steps' => array_values(array_filter((array) ($items[$i]['steps'] ?? []), 'is_string')), 'owner' => (string) ($items[$i]['owner'] ?? ''), 'due' => preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/', is_string($row['due'] ?? null) ? $row['due'] : '', $dm) && checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1]) ? $row['due'] : '']; }
    if (count($jobs) > 1 && $this->request->str('one') !== '') { $jobs = [['of' => array_merge(...array_column($jobs, 'of'))] + Summarizer::combine($jobs) + $jobs[0]]; }
    DB::transaction(function () use ($jobs, &$done, $pid, $u, $now, &$made, $t) {
      $made = ['task' => 0, 'todo' => 0];
      $done = json_decode((string) DB::value('SELECT actions FROM meeting_transcripts WHERE id=? FOR UPDATE', [$t['id']]), true) ?: []; /* sent twice: the second request sees what the first one made */
      $jobs = array_filter($jobs, static fn ($j) => !array_intersect($j['of'], array_keys($done)));
      foreach ($jobs as $j) {
        $kind = $j['kind']; $who = $j['who']; $due = $j['due'] ?: null; $title = mb_substr($j['text'], 0, 255);
        $desc = ($j['steps'] ? "Steps:\n- ".implode("\n- ", $j['steps'])."\n\n" : '').'From the meeting "'.$t['title'].'"'.($t['meeting_at'] ? ' on '.fdate($t['meeting_at']) : '').'. '.url('/meetings/'.$t['id']);
        if ($kind === 'task') {
          if (!$pid || !feature_on('projects') || !PA::canManageTasks($u, $pid)) { throw new ValidationException(['items' => 'You cannot add tasks to this project. Create to-dos instead.']); }
          if ($who && !isset(PS::team($pid)[$who])) { throw new ValidationException(['items' => 'Task assignees must be members of the project.']); }
          $tid = DB::insert('tasks', ['project_id' => $pid, 'title' => $title, 'description' => $desc, 'status' => 'todo', 'priority' => 'medium', 'assignee_id' => $who, 'due_date' => $due, 'billable' => 0, 'position' => (int) DB::value('SELECT IFNULL(MAX(position),0)+1 FROM tasks WHERE project_id=? AND status=\'todo\'', [$pid]), 'created_by' => (int) $u['id'], 'created_at' => $now, 'updated_at' => $now]);
          PS::notifyAssignee(['id' => $tid, 'project_id' => $pid, 'title' => $title, 'assignee_id' => $who, 'due_date' => $due], (int) $u['id']);
          Audit::log('projects.task.create', 'task', $tid, ['project_id' => $pid, 'title' => $title, 'from' => 'meeting '.$t['id']]);
          $made['task']++; }
        else {
          if (!feature_on('todos') || !class_exists(\Modules\Todos\Services\Todos::class) || !\Modules\Todos\Services\Todos::canCreate($u)) { throw new ValidationException(['items' => 'To-dos are not available to you.']); }
          $who = $who ?: (int) $u['id'];
          if (!isset(\Modules\Todos\Services\Todos::assignable($u)[$who])) { throw new ValidationException(['items' => 'You cannot assign to-dos to that person.']); }
          $tid = DB::insert('todos', ['title' => $title, 'description' => $desc, 'priority' => 'medium', 'assignee_id' => $who, 'created_by' => (int) $u['id'], 'due_date' => $due, 'status' => 'open', 'created_at' => $now, 'updated_at' => $now]);
          if ($who !== (int) $u['id']) { Notify::user($who, 'New task from '.$u['name'].': '.$title, $due ? 'Due '.fdate($due).'.' : '', '/todos', false, 'check-square'); }
          Audit::log('todos.create', 'todo', $tid, ['assignee_id' => $who, 'from' => 'meeting '.$t['id']]);
          $made['todo']++; }
        foreach ($j['of'] as $i) { $done[$i] = [$kind, $tid, $title]; } }
      DB::update('meeting_transcripts', ['actions' => json_encode($done), 'updated_at' => $now], 'id=?', [$t['id']]); });
    if ($made['task']) { PS::recalcProgress($pid); }
    $this->flash(trim(($made['task'] ? $made['task'].' task'.($made['task'] === 1 ? '' : 's').' created. ' : '').($made['todo'] ? $made['todo'].' to-do'.($made['todo'] === 1 ? '' : 's').' created.' : '')) ?: 'Nothing new to create.');
    return $this->redirect('/meetings/'.$id.'#actions'); }

  /** Delete the transcript (managers or its owner). The meeting log and its summary stay. */
  /** Delete a meeting for everyone: notes, transcript and summary. "log" also removes its entry in the client or project log (whoever may write there). */
  public function destroy(int $id): Response {
    $u = $this->user(); $t = $this->transcript($id);
    if (!MA::canDelete($u, $t)) { $this->abort(403, 'Only the person who added this meeting or a meetings manager can delete it.'); }
    $log = $t['activity_id'] && $this->request->int('log') && self::logDeletable($u, $t);
    Same::delete([$id]);
    if ($log) { DB::delete('client_activities', "id=? AND type='meeting'", [(int) $t['activity_id']]); }
    Audit::log('meetings.transcript.delete', 'meeting', $id, ['title' => $t['title'], 'activity_id' => $t['activity_id'], 'log' => $log]);
    $this->flash('Meeting deleted.'.($t['activity_id'] && !$log ? ' Its entry in the log stays.' : ''));
    return $this->toList(); }

  /** The log entry may go with the meeting: for whoever may delete entries there. A coming meeting is cancelled, not deleted. */
  private static function logDeletable(array $u, array $t): bool { return $t['activity_id'] && ($a = Schedule::find((int) $t['activity_id'])) && strtotime($a['occurred_at']) <= time() && Schedule::canSee($u, $a) && Schedule::canEdit($u, $a); }

  /* ---------- note-taker connections (each person manages only their own) ---------- */

  private function provider(string $p): string { if (!Notetakers::cls($p)) { $this->abort(404, 'Unknown note-taker.'); } return $p; }
  private function conn(int $id): array { return Notetakers::own($id, $this->uid()) ?? $this->abort(404, 'Connection not found.'); }
  private function toConnections(): Response { return $this->redirect('/meetings?tab=connections'); }

  /** The one "Connect note taker" dialog: the picked note taker and its API key. */
  public function connect(): Response { return $this->saveConnection($this->request->str('provider')); }

  /** Back to the open dialog with the message; the key itself is never kept in the session. */
  private function connectError(string $p, string $msg): Response { Session::flash('errors', ['api_key' => $msg]); Session::flash('old', ['provider' => $p, 'replace' => $this->request->int('replace')]); return $this->toConnections(); }

  /** Connect an account (or update the one with the same key): the key is checked with one request first. */
  public function saveConnection(string $provider): Response {
    $p = $this->provider($provider); $m = Notetakers::meta($p);
    $key = trim($this->request->str('api_key')); $label = mb_substr(trim($this->request->str('label')), 0, 100);
    if (!preg_match('/^[A-Za-z0-9._\-:=+\/]{16,300}$/', $key)) { return $this->connectError($p, 'That does not look like a '.$m['label'].' API key. Copy the whole key and paste it here.'); }
    $acct = '';
    try { $acct = (Notetakers::cls($p))::test($key); }
    catch (NotetakerError $e) { if ($e->kind !== 'rate') { return $this->connectError($p, $e->kind === 'auth' ? $m['label'].' did not accept this key. Check that you copied the whole key.' : $e->getMessage()); } }
    try { $id = Notetakers::save($this->uid(), $p, $key, $label !== '' ? $label : ($acct ?: null), $this->request->int('replace')); }
    catch (ValidationException $e) { return $this->connectError($p, (string) reset($e->errors)); }
    Audit::log('meetings.'.$p.'.connect', 'user', $this->uid(), ['connection' => $id]);
    $this->flash($m['label'].' connected'.($acct !== '' ? ' ('.$acct.')' : '').'. New meetings arrive every '.$m['interval'].' minutes, or use Fetch now.');
    return $this->toConnections(); }

  public function testConnection(int $id): Response {
    [$ok, $msg] = Notetakers::test($this->conn($id));
    $this->flash($msg, $ok ? 'success' : 'error');
    return $this->toConnections(); }

  public function fetchConnection(int $id): Response {
    $c = $this->conn($id);
    $s = Notetakers::sync($c['provider'], $c, true, $this->user());
    $this->flash(preg_replace('/^.+? user \d+: /', Notetakers::label($c['provider']).': ', $s), str_contains($s, ': OK') ? 'success' : 'error');
    return $this->toConnections(); }

  public function deleteConnection(int $id): Response {
    $c = $this->conn($id);
    DB::delete('meeting_connections', 'id=? AND user_id=?', [$id, $this->uid()]);
    Audit::log('meetings.'.$c['provider'].'.disconnect', 'user', $this->uid(), ['connection' => $id]);
    $this->flash(Notetakers::label($c['provider']).' account disconnected. Meetings already imported stay.');
    return $this->toConnections(); }

  /** All of the user's accounts of a provider (kept for /meetings/connections/fireflies/delete). */
  public function deleteProvider(string $provider): Response {
    $p = $this->provider($provider);
    DB::delete('meeting_connections', 'user_id=? AND provider=?', [$this->uid(), $p]);
    Audit::log('meetings.'.$p.'.disconnect', 'user', $this->uid());
    $this->flash(Notetakers::label($p).' disconnected. Meetings already imported stay.');
    return $this->toConnections(); }

  /** Fetch now for all of the user's accounts of a provider. */
  public function fetchProvider(string $provider): Response {
    $p = $this->provider($provider); $u = $this->user(); $out = [];
    foreach (DB::all('SELECT * FROM meeting_connections WHERE user_id=? AND provider=? ORDER BY id', [(int) $u['id'], $p]) as $c) { $out[] = Notetakers::sync($p, $c, true, $u); }
    $l = Notetakers::label($p);
    $this->flash($out ? $l.': '.implode('; ', array_map(static fn ($s) => preg_replace('/^.+? user \d+: /', '', $s), $out)) : 'Connect '.$l.' first.', $out ? 'success' : 'error');
    return $this->toConnections(); }

  /** Recent Fireflies meetings for the dialog picker (JSON). */
  public function fireflyRecent(): Response {
    $key = Fireflies::keyFor($this->user());
    if (!$key) { return $this->json(['error' => 'Connect Fireflies under Meetings › Connections first.'], 422); }
    try { return $this->json(['items' => array_map(static fn ($t) => $t + ['label' => $t['date'] ? fdatetime($t['date']) : ''], Fireflies::recent($key))]); }
    catch (FirefliesError $e) { return $this->json(['error' => $e->getMessage()], 422); } }

  /** Read the notes inbox now (meetings managers). */
  public function checkInbox(): Response {
    try { $msg = Inbox::run(); $this->flash('Notes inbox: '.$msg.'.'); }
    catch (\Throwable $e) { $this->flash($e->getMessage(), 'error'); }
    return $this->redirect($this->request->str('return') === 'settings' && \Core\Auth::isSuperAdmin() ? '/admin/settings/meetings' : '/meetings?tab=connections'); } }
