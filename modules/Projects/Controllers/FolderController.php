<?php
namespace Modules\Projects\Controllers;
use Core\{Audit, Controller, Response};
use Modules\Projects\Services\{Folders, ProjectAccess as PA};

/** Folders in the Files tab of a project. New folder: whoever may upload; changing, deleting and showing to the client: people who manage the project or its tasks. */
final class FolderController extends Controller {
  private function manager(int $id): bool { return PA::canManageTasks($this->user(), $id) || PA::canManageProject($this->user(), $id); }

  private function check(int $id, bool $manager = true): void {
    if (!PA::canSee($this->user(), $id)) { $this->abort(404, 'Project not found.'); }
    if ($manager ? !$this->manager($id) : !PA::canUpload($this->user(), $id)) { $this->abort(403, $manager ? 'You cannot change folders in this project.' : 'You cannot add folders to this project.'); } }

  private function folder(int $id, int $folder): array { return Folders::find($id, $folder) ?? $this->abort(404, 'Folder not found.'); }

  private function toTab(int $id, ?int $folder = null): Response { return $this->redirect('/projects/'.$id.'?tab=files'.($folder ? '&folder='.$folder : '')); }

  public function store(int $id): Response {
    $this->check($id, false);
    $show = $this->request->str('client_visible') === '1' && $this->manager($id);
    $fid = Folders::create($id, $this->request->str('name'), $show, $this->uid());
    Audit::log('projects.folder.create', 'project', $id, ['folder_id' => $fid, 'client_visible' => $show]);
    $this->flash('Folder created.');
    return $this->toTab($id, $fid); }

  public function save(int $id, int $folder_id): Response {
    $this->check($id);
    $f = $this->folder($id, $folder_id);
    $show = $this->request->has('client_visible') ? $this->request->str('client_visible') === '1' : (bool) $f['client_visible'];
    Folders::save($f, $this->request->str('name'), $show);
    Audit::log('projects.folder.update', 'project', $id, ['folder_id' => $folder_id, 'client_visible' => ['before' => (bool) $f['client_visible'], 'after' => $show]]);
    $this->flash($show && !$f['client_visible'] ? 'The client can now see this folder.' : 'Folder saved.');
    return $this->toTab($id, $folder_id); }

  public function destroy(int $id, int $folder_id): Response {
    $this->check($id);
    $f = $this->folder($id, $folder_id);
    $n = Folders::delete($f);
    Audit::log('projects.folder.delete', 'project', $id, ['folder_id' => $folder_id, 'name' => $f['name'], 'files_kept' => $n]);
    $this->flash('Folder deleted.'.($n ? ' '.plural($n, 'file').' moved to Files.' : ''));
    return $this->toTab($id); }

  /** Selected files into another folder; people who do not manage the project move only what they uploaded. */
  public function move(int $id): Response {
    $this->check($id, false);
    $to = Folders::chosen($id, $this->request->int('folder_id'));
    $n = Folders::move($id, $this->request->arr('ids'), $to, $this->manager($id) ? null : $this->uid());
    if ($n) { Audit::log('projects.files.move', 'project', $id, ['folder_id' => $to ? (int) $to['id'] : null, 'files' => $n]); }
    $this->flash($n ? plural($n, 'file').' moved to '.($to ? '“'.$to['name'].'”' : 'Files').'.' : 'No file was moved. You can only move files you uploaded.', $n ? 'success' : 'error');
    return $this->toTab($id, $to ? (int) $to['id'] : null); } }
