<?php
namespace Modules\Reports\Controllers;
use Core\{Controller, DB, Gate, Response, ValidationException};
use Modules\Reports\Services\{Notes, Period};

/** Notes to people: written on the report pages (reports.view), read and answered by the person on /reports/my-notes. */
final class NoteController extends Controller {
  public function store(): Response {
    $d = $this->validate(['user_id' => 'required|integer', 'type' => 'required|in:'.implode(',', array_keys(Notes::TYPES)), 'body' => 'required|max:3000', 'about' => 'nullable|max:80', 'on' => 'nullable|max:40'], ['user_id' => 'Person', 'body' => 'Note', 'about' => 'About']);
    $to = DB::first("SELECT id, name FROM users WHERE id=? AND status='active'", [$d['user_id']]) ?? throw new ValidationException(['user_id' => 'Choose a person with an active account.']);
    if ((int) $to['id'] === $this->uid()) { throw new ValidationException(['user_id' => 'You cannot write a note to yourself.']); }
    $about = null;
    if ($d['about']) { $about = Notes::subject($d['about'], (string) $d['on'], (int) $to['id'], Period::make(['p' => $this->request->str('p'), 'd' => $this->request->str('d'), 'from' => $this->request->str('from'), 'to' => $this->request->str('to')])) ?? throw new ValidationException(['about' => 'Choose what the note is about from the list.']); }
    Notes::add($this->user(), (int) $to['id'], $d['type'], $d['body'], $about);
    $this->flash('Note sent. '.$to['name'].' has been notified.');
    return $this->redirect(local_path($this->request->input('return'), '/reports')); }

  public function destroy(int|string $id): Response {
    $n = DB::find('report_notes', (int) $id);
    if (!$n || ((int) $n['author_id'] !== $this->uid() && ($this->user()['role_slug'] ?? '') !== 'super_admin')) { $this->abort(404, 'Note not found.'); }
    Notes::withdraw($n) ? $this->flash('Note taken back') : $this->flash('This note has already been read, so it stays.', 'error');
    return $this->redirect(local_path($this->request->input('return'), '/reports')); }

  public function mine(): Response { return $this->view('reports::my_notes', ['title' => 'Notes for me', 'p' => Notes::mine($this->user()), 'open' => $this->request->int('note'), 'viewer' => Gate::allows('reports.view'), 'styles' => ['css/reports.css'], 'scripts' => ['js/reports.js']]); }

  /** Only the person the note is about; anyone else gets 404, also report readers. */
  private function own(int $id): array { return DB::first('SELECT * FROM report_notes WHERE id=? AND user_id=?', [$id, $this->uid()]) ?? $this->abort(404, 'Note not found.'); }

  public function read(int|string $id): Response {
    $n = $this->own((int) $id); Notes::read($this->uid(), (int) $n['id']);
    DB::query('UPDATE notifications SET read_at=NOW() WHERE user_id=? AND url=? AND read_at IS NULL', [$this->uid(), '/reports/my-notes?note='.(int) $n['id']]);
    $this->flash('Marked as read');
    return $this->redirect('/reports/my-notes'); }

  public function reply(int|string $id): Response {
    $n = $this->own((int) $id);
    $d = $this->validate(['reply' => 'required|max:1000'], ['reply' => 'Reply']);
    Notes::reply($this->user(), $n, $d['reply']);
    $this->flash('Reply sent');
    return $this->redirect('/reports/my-notes'); } }
