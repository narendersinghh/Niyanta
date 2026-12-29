<?php
namespace Modules\Notes\Controllers;
use Core\{Controller, Response, ValidationException, View};
use Modules\Notes\Services\{Notes, NoteStore as Store};
use Modules\Todos\Services\Todos;

/** The Notes page and everything the editor does to one note. Each action loads the note through note(): not yours and not shared with you = 404, for every role. */
final class NoteController extends Controller {
  /** $need: view | edit | own */
  private function note(int $id, string $need = 'view'): array {
    $n = Notes::get($this->uid(), $id) ?? $this->abort(404, 'This note does not exist, or it is no longer shared with you.');
    if ($need === 'own' && !$n['mine']) { $this->abort(403, 'Only the owner of this note can do that.'); }
    if ($need === 'edit' && !$n['can_edit']) { $this->abort(403, $n['state'] === 'trash' ? 'Restore this note from the trash to change it.' : 'You can view this note, not change it.'); }
    return $n; }

  /** One list row, for the page to put back after a change. */
  private function row(int $id): string { [$rows] = Notes::rows($this->user(), ['id' => $id]); return $rows ? View::partial('notes::partials/row', ['n' => $rows[0]]) : ''; }
  private function data(int $id): array { $u = $this->user(); return ['note' => Notes::payload($u, Notes::get((int) $u['id'], $id)), 'row' => $this->row($id)]; }

  private function filters(): array {
    $v = $this->request->str('view');
    return ['view' => isset(Notes::VIEWS[$v]) ? $v : 'all', 'folder' => max(-1, $this->request->int('folder')), 'q' => mb_substr($this->request->str('q'), 0, 100), 'offset' => max(0, $this->request->int('offset'))]; }

  /** GET /notes: the page, or (JSON) one page of list rows. */
  public function index(): Response {
    $u = $this->user(); $f = $this->filters();
    if ($f['folder'] > 0 && !$this->request->wantsJson() && !in_array($f['folder'], array_column(Notes::folders((int) $u['id']), 'id'), true)) { $f['folder'] = 0; }
    if ($f['folder']) { $f['view'] = 'all'; }
    [$rows, $more] = Notes::rows($u, $f);
    if ($this->request->wantsJson()) { return $this->json(['html' => implode('', array_map(static fn ($n) => View::partial('notes::partials/row', ['n' => $n]), $rows)), 'count' => count($rows), 'more' => $more, 'unread' => Notes::unread((int) $u['id'])]); }
    return $this->page($rows, $more, $f); }

  /** GET /notes/{id}: the page with this note open, or (JSON) the note itself. ?since=REV answers {same:true} while nothing changed. Opening marks it as read. */
  public function show(int $id): Response {
    $n = $this->note($id); $u = $this->user();
    if ($this->request->wantsJson()) {
      if ($this->request->int('since') === (int) $n['rev']) { return $this->json(['same' => true, 'edit' => $n['can_edit'], 'state' => $n['state']]); }
      Store::seen($n, (int) $u['id']);
      return $this->json(['note' => Notes::payload($u, $n)]); }
    Store::seen($n, (int) $u['id']);
    $f = ['view' => $n['state'] === 'active' || !$n['mine'] ? 'all' : $n['state'], 'folder' => 0, 'q' => '', 'offset' => 0];
    [$rows, $more] = Notes::rows($u, $f);
    return $this->page($rows, $more, $f, Notes::payload($u, $n)); }

  private function page(array $rows, bool $more, array $f, ?array $open = null): Response {
    $uid = $this->uid();
    return $this->view('notes::index', ['title' => 'Notes', 'rows' => $rows, 'more' => $more, 'f' => $f, 'open' => $open, 'folders' => Notes::folders($uid), 'loose' => Notes::loose($uid), 'unread' => Notes::unread($uid), 'uid' => $uid, 'canTask' => feature_on('todos') && Todos::canCreate($this->user()), 'canLink' => feature_on('projects') && ($this->can('projects.view') || $this->can('projects.view_all')) || feature_on('clients') && $this->can('crm.clients.view'),
      'styles' => ['css/editor.css', 'css/notes.css'], 'scripts' => ['js/editor.js', 'js/notes.js']]); }

  /** POST /notes: first save of a new note (the browser only sends it once there is something in it). */
  public function store(): Response {
    $this->writer();
    [$id, $old] = Store::create($this->uid(), $this->request->str('title'), $this->html(), $this->request->str('ckey'), $this->request->str('color'), $this->request->str('tok'), $this->request->int('bye') === 1);
    if (!$old && ($f = $this->request->int('folder')) > 0) { Store::file([$id], $this->uid(), $f); }
    return $this->json(['ok' => true, 'existing' => $old] + $this->data($id)); }

  /** The page says whose text it is: after signing in as somebody else in another tab, nothing may land in the wrong account. */
  private function writer(): void { if ($this->request->int('uid') && $this->request->int('uid') !== $this->uid()) { $this->abort(401, 'You are signed in with another account now.'); } }

  /** The text; missing altogether (the server cut off a request that was too large) is an error, never an empty note. */
  private function html(): string {
    $h = $this->request->body('body');
    return is_string($h) ? $h : throw new ValidationException(['body' => 'Nothing to save.']); }

  /** POST /notes/{id}: autosave. 409 with the other version when the note changed since the editor's revision. */
  public function save(int $id): Response {
    $this->writer();
    $n = $this->note($id, 'edit'); $uid = $this->uid();
    $r = Store::save($n, $uid, $this->request->str('title'), $this->html(), $this->request->int('rev'), $this->request->str('tok'), array_slice(explode(',', $this->request->str('prev')), 0, 10), $this->request->int('snap') === 1, $this->request->int('bye') === 1, $this->request->str('last'));
    if ($r['ok']) { return $this->json($r); }
    $n = $this->note($id);
    return $this->json(['error' => 'This note was changed meanwhile.', 'conflict' => true, 'theirs' => ['title' => $n['title'], 'html' => $n['body_html'], 'rev' => (int) $n['rev'], 'by' => (int) $n['edited_by'] === $uid ? 'You, in another window or device' : ($n['editor_name'] ?? 'Someone'), 'ago' => ago($n['updated_at'])]], 409); }

  /** POST /notes/{id}/meta: field = pin | folder (own list, also for shared notes), color | remind | link (owner). */
  public function meta(int $id): Response {
    $field = $this->request->str('field'); $uid = $this->uid(); $u = $this->user();
    $n = $this->note($id, in_array($field, ['pin', 'folder'], true) ? 'view' : 'own');
    if ($n['state'] === 'trash') { $this->abort(422, 'Restore this note from the trash to change it.'); }
    if ($field === 'pin') { Store::pin($n, $uid, $this->request->int('value') === 1); }
    elseif ($field === 'folder') { if (!Store::file([$id], $uid, max(0, $this->request->int('value')))) { $this->abort(422, 'This folder does not exist any more.'); } }
    elseif ($field === 'color') { $c = $this->request->str('value'); \Core\DB::update('notes', ['color' => isset(Notes::COLORS[$c]) ? $c : ''], 'id=?', [$id]); }
    elseif ($field === 'remind') {
      $at = $this->validate(['value' => 'nullable|datetime'], ['value' => 'Reminder'])['value'];
      if ($at && $at <= date('Y-m-d H:i:s')) { throw new ValidationException(['value' => 'Pick a time in the future.']); }
      \Core\DB::update('notes', ['remind_at' => $at], 'id=?', [$id]); }
    elseif ($field === 'link') {
      $set = [];
      foreach (['project', 'client'] as $w) {
        $x = $this->request->int($w.'_id');
        if ($x && $x !== (int) $n[$w.'_id'] && !Notes::canLink($u, $w, $x)) { throw new ValidationException([$w.'_id' => 'You cannot link this '.$w.'.']); }
        $set[$w.'_id'] = $x ?: null; }
      \Core\DB::update('notes', $set, 'id=?', [$id]); }
    else { $this->abort(422, 'Nothing to change.'); }
    return $this->json(['ok' => true] + $this->data($id)); }

  /** POST /notes/{id}/state: archive | restore | trash | purge | discard (an emptied new note). */
  public function state(int $id): Response {
    $n = $this->note($id, 'own'); $do = $this->request->str('do');
    if ($do === 'discard') { $x = Store::discardEmpty($n); return $this->json(['ok' => true, 'gone' => $x !== ''] + ($x === 'trash' ? ['message' => 'The empty note is in the trash, with its older text in the version history.'] : [])); }
    if ($do === 'purge') {
      if ($n['state'] !== 'trash') { $this->abort(422, 'Move the note to the trash first.'); }
      Store::purge([$id]); \Core\Audit::log('notes.delete', 'note', $id);
      return $this->json(['ok' => true, 'gone' => true, 'message' => 'Note deleted for good.']); }
    $to = ['archive' => 'archived', 'restore' => 'active', 'trash' => 'trash'][$do] ?? $this->abort(422, 'Unknown action.');
    Store::state($n, $to);
    return $this->json(['ok' => true, 'message' => ['archived' => 'Note archived.', 'active' => 'Note is back in your notes.', 'trash' => 'Moved to trash. It is deleted after '.Notes::TRASH_DAYS.' days.'][$to]] + $this->data($id)); }

  public function emptyTrash(): Response {
    $n = Store::purge(\Core\DB::column("SELECT id FROM notes WHERE user_id=? AND state='trash'", [$this->uid()]));
    if ($n) { \Core\Audit::log('notes.empty_trash', null, null, ['notes' => $n]); }
    return $this->json(['ok' => true, 'message' => $n ? 'Trash emptied.' : 'The trash is already empty.']); }

  /** POST /notes/{id}/duplicate: my own copy; body/title = my unsaved version after a conflict ("Keep both"). */
  public function duplicate(int $id): Response {
    $n = $this->note($id); $mine = $this->request->int('mine') === 1;
    if (!$mine && $this->request->str('x') === '') { throw new ValidationException(['body' => 'Nothing to copy.']); }
    return $this->json(['ok' => true, 'message' => 'Copy created.'] + $this->data(Store::duplicate($n, $this->uid(), $mine ? $this->html() : null, $mine ? $this->request->str('title') : null))); }

  /** Version history is for the owner only: old versions may hold text that was removed before sharing. */
  public function versions(int $id): Response { $this->note($id, 'own'); return $this->json(['items' => Store::versions($id)]); }

  public function version(int $id, int $version_id): Response {
    $this->note($id, 'own');
    $v = Store::version($id, $version_id) ?? $this->abort(404, 'Version not found.');
    return $this->json(['title' => $v['title'], 'html' => $v['body_html']]); }

  public function restoreVersion(int $id, int $version_id): Response {
    $n = $this->note($id, 'own');
    if (!$n['can_edit']) { $this->abort(422, 'Restore this note from the trash first.'); }
    $v = Store::version($id, $version_id) ?? $this->abort(404, 'Version not found.');
    if (!Store::restoreVersion($n, $this->uid(), $v)['ok']) { $this->abort(409, 'The note was changed at the same moment. Please try again.'); }
    return $this->json(['ok' => true, 'message' => 'Version restored. The text from before is in the history.'] + $this->data($id)); }

  /** POST /notes/{id}/files: an image pasted, dropped or chosen in the editor. */
  public function upload(int $id): Response {
    $this->note($id, 'edit');
    return $this->json(Store::image($id, $this->uid(), $this->request->file('file') ?? throw new ValidationException(['file' => 'Choose an image.']))); }

  /** GET /notes/options?what=people|links|assignees|folders|fill: lists for the dialogs, loaded when needed. */
  public function options(): Response {
    $u = $this->user();
    return $this->json(match ($this->request->str('what')) {
      'people' => ['people' => array_map(static fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'sub' => (string) $p['designation'], 'av' => avatar($p['name'], $p['avatar'], 'sm')], Notes::people((int) $u['id']))],
      'links' => Notes::linkOptions($u),
      'folders' => ['folders' => Notes::folders((int) $u['id']), 'loose' => Notes::loose((int) $u['id'])],
      'fill' => ['notes' => Notes::fillOptions($u, $this->request->int('folder'))],
      'assignees' => ['assignees' => feature_on('todos') && Todos::canCreate($u) ? array_map(null, array_keys($a = Todos::assignable($u)), array_values($a)) : []],
      default => $this->abort(404, 'Unknown list.') }); }

  /** POST /notes/{id}/task: a to-do from a checklist line, the selected text or the title. */
  public function task(int $id): Response {
    $this->note($id); $u = $this->user();
    if (!feature_on('todos') || !Todos::canCreate($u)) { $this->abort(403, 'You cannot create tasks.'); }
    $to = $this->request->int('assignee_id') ?: (int) $u['id'];
    $d = Todos::input($u, ['title' => $this->request->str('title'), 'priority' => $this->request->str('priority', 'medium'), 'due_date' => $this->request->str('due_date'), 'assignee_id' => $to, 'description' => $to === (int) $u['id'] ? 'From my note: '.absolute_url('/notes/'.$id) : ''], 'todo');
    Todos::createOnce($u, $d);
    return $this->json(['ok' => true, 'message' => $to === (int) $u['id'] ? 'Added to My Tasks.' : 'Task assigned.']); } }
