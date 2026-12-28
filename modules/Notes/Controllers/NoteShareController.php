<?php
namespace Modules\Notes\Controllers;
use Core\{Controller, DB, Response, ValidationException};
use Modules\Notes\Services\{Notes, NoteStore as Store};

/** Sharing a note (owner), leaving a shared one (receiver) and personal labels. */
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

  private function labelName(): string {
    $s = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $this->request->str('name'))), 0, 40);
    return $s !== '' ? $s : throw new ValidationException(['name' => 'Give the label a name.']); }

  public function addLabel(): Response {
    $uid = $this->uid(); $name = $this->labelName(); $all = Notes::labels($uid);
    foreach ($all as $l) { if (mb_strtolower($l['name']) === mb_strtolower($name)) { return $this->json(['ok' => true, 'id' => (int) $l['id'], 'labels' => $all]); } }
    if (count($all) >= 50) { throw new ValidationException(['name' => 'You already have 50 labels.']); }
    $colors = array_values(array_filter(array_keys(Notes::COLORS)));
    $id = DB::insert('note_labels', ['user_id' => $uid, 'name' => $name, 'color' => $colors[(count($all) + 3) % count($colors)]]);
    return $this->json(['ok' => true, 'id' => $id, 'labels' => Notes::labels($uid)]); }

  public function editLabel(int $id): Response {
    $uid = $this->uid(); $name = $this->labelName();
    foreach (Notes::labels($uid) as $l) { if ((int) $l['id'] !== $id && mb_strtolower($l['name']) === mb_strtolower($name)) { throw new ValidationException(['name' => 'You already have a label with this name.']); } }
    DB::update('note_labels', ['name' => $name], 'id=? AND user_id=?', [$id, $uid]);
    return $this->json(['ok' => true, 'labels' => Notes::labels($uid)]); }

  public function deleteLabel(int $id): Response {
    DB::delete('note_labels', 'id=? AND user_id=?', [$id, $this->uid()]);
    return $this->json(['ok' => true, 'labels' => Notes::labels($this->uid())]); } }
