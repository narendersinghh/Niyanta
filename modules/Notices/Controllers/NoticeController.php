<?php
namespace Modules\Notices\Controllers;
use Core\{Audit, Auth, Controller, DB, Html, Response, Storage, ValidationException};
use Modules\Notices\Services\Notices as N;

/** Notices, SOPs and guidelines: one list for everybody, writing for admins (everyone) and team leads (their team members). */
final class NoticeController extends Controller {
  private const MAX_FILES = 10;

  private function notice(int $id, bool $edit = false): array {
    $n = N::find($id, $this->user()) ?? $this->abort(404, 'This notice was removed or is not meant for you.');
    if ($edit && !N::canEdit($n)) { $this->abort(403, 'Only the person who wrote it or an admin can change this.'); }
    return $n; }

  public function index(): Response {
    $me = $this->uid(); [$w, $p] = N::scope($this->user());
    $kind = $this->request->str('kind'); $q = mb_substr($this->request->str('q'), 0, 100); $mine = N::writes() && $this->request->str('by') === 'me';
    if ($q !== '') { $w .= ' AND (n.title LIKE ? OR n.body_text LIKE ?)'; $l = DB::like($q); array_push($p, $l, $l); }
    if ($mine) { $w .= ' AND n.created_by=?'; $p[] = $me; }
    $counts = array_map('intval', DB::pairs("SELECT n.kind, COUNT(*) FROM notices n WHERE $w GROUP BY n.kind", $p));
    if (isset(N::KINDS[$kind])) { $w .= ' AND n.kind=?'; $p[] = $kind; } else { $kind = ''; }
    [$sql, $p] = N::listSql($me, $w, $p);
    return $this->view('notices::index', ['title' => 'Notices & guides', 'list' => DB::paginate($sql, $p, per_page(20)), 'counts' => $counts, 'kind' => $kind, 'q' => $q, 'mine' => $mine, 'writes' => N::writes(), 'styles' => ['css/notices.css']]); }

  public function show(int $id): Response {
    $n = $this->notice($id); $edit = N::canEdit($n); $me = $this->uid(); $to = $edit ? N::recipients($n) : [];
    if (!Auth::impersonator()) { N::markRead($id, $me); }
    return $this->view('notices::show', ['title' => $n['title'], 'n' => $n + ['people' => $n['audience'] === 'people' ? count($to) : 0], 'edit' => $edit, 'me' => $me, 'files' => Storage::files('notice', $id), 'to' => $to,
      'opened' => $to ? (int) DB::value('SELECT COUNT(*) FROM notice_reads WHERE notice_id=? AND user_id IN '.DB::in($to), [$id, ...$to]) : 0,
      'names' => $edit && $n['audience'] === 'people' && $to ? DB::all('SELECT id, name, avatar FROM users WHERE id IN '.DB::in($to).' ORDER BY name', $to) : [], 'styles' => ['css/editor.css', 'css/notices.css']]); }

  public function create(): Response { return $this->form(null); }

  public function edit(int $id): Response { return $this->form($this->notice($id, true)); }

  private function form(?array $n): Response {
    $people = N::people($this->user()); $sel = $n ? array_map('intval', DB::column('SELECT user_id FROM notice_people WHERE notice_id=?', [(int) $n['id']])) : array_filter([$this->request->int('person')]);
    if (!$n && !$people) { $this->flash('You have no team members yet. A notice needs someone to read it.', 'error'); return $this->redirect('/notices'); }
    if ($gone = array_diff($sel, array_keys($people))) { $people += $n ? DB::pairs('SELECT id, name FROM users WHERE id IN '.DB::in($gone), array_values($gone)) : []; }
    return $this->view('notices::form', ['title' => $n ? 'Edit '.$n['title'] : 'Add a notice or guide', 'n' => $n, 'people' => $people, 'sel' => $sel, 'audiences' => $this->audiences($n), 'kind' => isset(N::KINDS[$k = $this->request->str('kind')]) ? $k : 'notice', 'files' => $n ? Storage::files('notice', (int) $n['id']) : [],
      'styles' => ['css/editor.css', 'css/projects.css', 'css/notices.css'], 'scripts' => ['js/editor.js', 'js/projects.js', 'js/notices.js']]); }

  /** Choices of "Who is it for?": everyone (admins), the author's team, chosen people. */
  private function audiences(?array $n): array {
    $own = !$n || (int) $n['created_by'] === $this->uid(); $team = $n && !$own ? $n['audience'] === 'team' : (bool) \Modules\Attendance\Services\Team::ids($this->uid());
    return (N::manages() ? ['all' => 'Everyone'] : []) + ($team ? ['team' => $own ? 'My whole team' : explode(' ', (string) $n['author'])[0]."'s team"] : []) + ['people' => 'Chosen people']; }

  public function store(): Response { return $this->save(null); }

  public function update(int $id): Response { return $this->save($this->notice($id, true)); }

  private function save(?array $n): Response {
    $aud = $this->audiences($n);
    $d = $this->validate(['kind' => 'required|in:'.implode(',', array_keys(N::KINDS)), 'title' => 'required|max:190', 'audience' => 'required|in:'.implode(',', array_keys($aud))], ['audience' => 'Who is it for']);
    try { $d['body_html'] = Html::clean($this->request->str('body'), static fn (): bool => false); } catch (\LengthException $e) { throw new ValidationException(['body' => $e->getMessage()]); }
    $d['body_text'] = Html::text($d['body_html']); $d['pinned'] = $this->request->input('pinned') ? 1 : 0;
    $up = $this->request->files('files'); $drop = array_map('intval', $this->request->arr('drop')); $id = (int) ($n['id'] ?? 0);
    $had = $id ? array_map('intval', array_column(Storage::files('notice', $id), 'id')) : []; $drop = array_intersect($had, $drop);
    if ($d['body_html'] === '' && !$up && count($had) === count($drop)) { throw new ValidationException(['body' => 'Write something or attach a file.']); }
    if (count($up) + count($had) - count($drop) > self::MAX_FILES) { throw new ValidationException(['files' => 'At most '.self::MAX_FILES.' files.']); }
    $was = $id ? array_map('intval', DB::column('SELECT user_id FROM notice_people WHERE notice_id=?', [$id])) : []; $ids = [];
    if ($d['audience'] === 'people') {
      $ids = array_values(array_intersect(array_unique(array_map('intval', $this->request->arr('people'))), [...array_keys(N::people($this->user())), ...$was]));
      if (!$ids) { throw new ValidationException(['people' => 'Choose at least one person.']); } }
    $before = $n ? N::recipients($n) : []; $now = date('Y-m-d H:i:s'); $tell = (bool) $this->request->input('notify');
    $id = DB::transaction(function () use ($n, $id, $d, $ids, $tell, $now, $up): int {
      if ($n) { DB::update('notices', $d + ['updated_at' => $now], 'id=?', [$id]); DB::delete('notice_people', 'notice_id=?', [$id]); if ($tell) { DB::delete('notice_reads', 'notice_id=?', [$id]); } }
      else { $id = DB::insert('notices', $d + ['created_by' => $this->uid(), 'created_at' => $now, 'updated_at' => $now]); }
      if ($ids) { DB::insertMany('notice_people', array_map(static fn ($u) => ['notice_id' => $id, 'user_id' => $u], $ids)); }
      foreach ($up as $f) { try { Storage::attach($f, 'notices', 'notice', $id); } catch (ValidationException $e) { throw new ValidationException(['files' => $f['name'].': '.implode(' ', $e->errors)]); } }
      return $id; });
    foreach ($drop as $f) { Storage::remove($f); }
    $row = N::find($id, $this->user()); $to = $row ? N::recipients($row) : [];
    if ($n) { if ($tell) { N::tell($row, array_values(array_intersect($to, $before)), true); } N::tell($row, array_values(array_diff($to, $before))); }
    elseif ($tell) { N::tell($row, $to); }
    Audit::log($n ? 'notice.update' : 'notice.create', 'notice', $id, ['title' => $d['title'], 'kind' => $d['kind'], 'audience' => $d['audience'], 'people' => count($to)]);
    $this->flash($n ? 'Changes saved.' : N::KINDS[$d['kind']][0].' added for '.(count($to) === 1 ? 'one person' : count($to).' people').'.');
    return $this->redirect('/notices/'.$id); }

  public function destroy(int $id): Response {
    $n = $this->notice($id, true); $files = Storage::files('notice', $id);
    DB::delete('notices', 'id=?', [$id]);
    foreach ($files as $f) { Storage::remove((int) $f['id']); }
    DB::delete('notifications', 'url=?', ['/notices/'.$id]);
    Audit::log('notice.delete', 'notice', $id, ['title' => $n['title']]);
    $this->flash(N::KINDS[$n['kind']][0].' deleted.');
    return $this->redirect('/notices'); } }
