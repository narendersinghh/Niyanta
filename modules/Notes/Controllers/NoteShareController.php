<?php
namespace Modules\Notes\Controllers;
use Core\{Controller, DB, Response, ValidationException};
use Modules\Notes\Services\{Notes, NoteStore as Store};

/** Sharing a note (owner), leaving a shared one (receiver) and personal folders. */
final class NoteShareController extends Controller {
  private function own(int $id): array {
    $n = Notes::get($this->uid(), $id) ?? $this->abort(404, 'This note does not exist, or it is no longer shared with you.');
    if (!$n['mine']) { $this->abort(403, 'Only the owner can share this note.'); }
    if ($n['state'] === 'trash') { $this->abort(422, 'Restore this note from the trash to share it.'); }
    return $n; }

  /** POST /notes/{id}/share: user_ids (comma separated), can_edit, message. */
  public function share(int $id): Response {
    $n = $this->own($id);
    $added = Store::share($n, $this->user(), explode(',', $this->request->str('user_ids')), $this->request->int('can_edit') === 1, $this->request->str('message'));
    return $this->json(['ok' => true, 'message' => $added ? 'Shared with '.$added.' '.($added === 1 ? 'person' : 'people').'.' : 'Sharing updated.', 'shares' => Notes::shares($id)]); }

  /** POST /notes/{id}/share/{user_id}: can_edit=0|1, or remove=1 to stop sharing. */
  public function person(int $id, int $user_id): Response {
    $this->own($id);
    if ($this->request->int('remove') === 1) { Store::unshare($id, $user_id); } else { Store::setEdit($id, $user_id, $this->request->int('can_edit') === 1); }
    return $this->json(['ok' => true, 'message' => $this->request->int('remove') === 1 ? 'No longer shared.' : 'Saved.', 'shares' => Notes::shares($id)]); }

  /** POST /notes/{id}/leave: take a note shared with me off my list. */
  public function leave(int $id): Response {
    $n = Notes::get($this->uid(), $id) ?? $this->abort(404, 'This note does not exist, or it is no longer shared with you.');
    if ($n['mine']) { $this->abort(422, 'This is your own note. Move it to the trash instead.'); }
    Store::unshare($id, $this->uid());
    return $this->json(['ok' => true, 'message' => 'Removed from your notes.']); }

  /** The name and colour sent for a folder; another folder of the person with the same name is an error, or (new folder) the answer. */
  private function folderInput(): array {
    $s = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $this->request->str('name'))), 0, 40); $c = $this->request->str('color');
    return [$s !== '' ? $s : throw new ValidationException(['name' => 'Give the folder a name.']), $c !== '' && isset(Notes::COLORS[$c]) ? $c : '']; }

  private function folders(array $x = []): Response { return $this->json(['ok' => true] + $x + ['folders' => Notes::folders($this->uid()), 'loose' => Notes::loose($this->uid())]); }

  public function addFolder(): Response {
    $uid = $this->uid(); [$name, $color] = $this->folderInput(); $n = (int) DB::value('SELECT COUNT(*) FROM note_labels WHERE user_id=?', [$uid]);
    if ($id = DB::value('SELECT id FROM note_labels WHERE user_id=? AND name=?', [$uid, $name])) { return $this->folders(['id' => (int) $id, 'existing' => true]); }
    if ($n >= 50) { throw new ValidationException(['name' => 'You already have 50 folders.']); }
    $colors = array_values(array_filter(array_keys(Notes::COLORS)));
    return $this->folders(['id' => DB::insert('note_labels', ['user_id' => $uid, 'name' => $name, 'color' => $color ?: $colors[($n + 3) % count($colors)]])]); }

  public function editFolder(int $id): Response {
    $uid = $this->uid(); [$name, $color] = $this->folderInput();
    if (DB::value('SELECT 1 FROM note_labels WHERE user_id=? AND name=? AND id<>?', [$uid, $name, $id])) { throw new ValidationException(['name' => 'You already have a folder with this name.']); }
    DB::update('note_labels', ['name' => $name] + ($color !== '' ? ['color' => $color] : []), 'id=? AND user_id=?', [$id, $uid]);
    return $this->folders(); }

  /** The notes in it stay, without a folder. */
  public function deleteFolder(int $id): Response {
    DB::delete('note_labels', 'id=? AND user_id=?', [$id, $this->uid()]);
    return $this->folders(); }

  /** POST /notes/folders/{id}/notes: several notes at once. */
  public function fillFolder(int $id): Response {
    if ($id < 1 || !($n = Store::fill(explode(',', $this->request->str('note_ids')), $this->uid(), $id))) { throw new ValidationException(['note_ids' => 'Choose at least one note.']); }
    return $this->folders(['message' => $n === 1 ? 'Note added to the folder.' : $n.' notes added to the folder.']); } }
