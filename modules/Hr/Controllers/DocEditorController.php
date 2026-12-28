<?php
namespace Modules\Hr\Controllers;
use Core\{Controller, DB, Gate, Html, Response, Storage, ValidationException};
use Modules\Hr\Services\{CompanyDocs, DocPdf, DocWriter};

/** Writing company documents: the editor saves a working copy by itself (JSON), Publish makes it the document everyone reads. All routes need hr.company_docs.manage. */
final class DocEditorController extends Controller {
  private function doc(int $id): array {
    $d = CompanyDocs::find($id, true);
    return $d && $d['source'] === 'written' ? $d : $this->abort(404, 'Document not found.'); }

  private function editor(?array $d): Response {
    $c = $this->request->str('category');
    $w = $d ? CompanyDocs::working($d) : ['title' => '', 'category' => isset(CompanyDocController::CATS[$c]) ? $c : 'policy', 'description' => '', 'html' => ''];
    if ($w['title'] === CompanyDocs::UNTITLED) { $w['title'] = ''; }
    return $this->view('hr::documents/edit', ['title' => $w['title'] ?: 'Write a document', 'd' => $d, 'w' => $w, 'cats' => CompanyDocController::CATS, 'pdf' => DocPdf::check($w['title'], $w['html'], $w['description']), 'byGoraiya' => $d && !$d['version'] && DB::value("SELECT 1 FROM company_doc_jobs WHERE document_id=? AND status='done' LIMIT 1", [(int) $d['id']]),
      'audience' => count(Gate::usersWith('hr.company_docs.view')), 'acks' => $d && (int) $d['requires_ack'] ? (int) DB::value('SELECT COUNT(*) FROM company_document_acks WHERE document_id=?', [(int) $d['id']]) : 0, 'confirm' => DocWriter::CONFIRM, 'styles' => ['css/hr.css', 'css/editor.css', 'css/docs.css'], 'scripts' => ['js/editor.js', 'js/docs.js']]); }

  public function create(): Response { return $this->editor(null); }
  public function edit(int $id): Response { return $this->editor($this->doc($id)); }

  /** Title, category, description and text from the editor. A title may still be missing while someone writes. */
  private function input(): array {
    $html = $this->request->input('body');
    if (!is_string($html)) { throw new ValidationException(['body' => 'Nothing to save.']); }
    $m = $this->validate(['title' => 'nullable|max:190', 'category' => 'required|in:'.implode(',', array_keys(CompanyDocController::CATS)), 'description' => 'nullable|max:2000']);
    return [$m, $html]; }

  private function saved(int $id, array $r, array $m): Response {
    return $this->json(['ok' => true, 'id' => $id, 'changed' => $r['changed'], 'version' => $r['rev'], 'html' => $r['html'], 'by' => $this->user()['name'], 'at' => date('Y-m-d H:i:s'), 'ago' => 'just now', 'pdf' => DocPdf::check((string) $m['title'], $r['html'], (string) $m['description']),
      'open' => substr_count(mb_strtolower($r['html']), DocWriter::CONFIRM), 'base' => 'hr/documents/'.$id, 'edit' => url('/hr/documents/'.$id.'/edit')]); }

  /** First save of a new document: makes the draft and tells the editor where to save from now on. */
  public function store(): Response {
    [$m, $html] = $this->input();
    try { $id = CompanyDocs::create($m, $html, $this->uid()); } catch (\LengthException $e) { throw new ValidationException(['body' => $e->getMessage()]); }
    if (!$this->request->wantsJson()) { $this->flash('Draft saved.'); return $this->redirect('/hr/documents/'.$id.'/edit'); }
    return $this->saved($id, ['rev' => 1, 'html' => (string) DB::value('SELECT draft_html FROM company_documents WHERE id=?', [$id]), 'changed' => true], $m); }

  /** Save the working copy (autosave and Ctrl+S). */
  public function draft(int $id): Response {
    $d = $this->doc($id); [$m, $html] = $this->input();
    try { $r = CompanyDocs::saveDraft($d, $m, $html, $this->request->int('version'), (bool) $this->request->int('force'), $this->uid()); }
    catch (\LengthException $e) { throw new ValidationException(['body' => $e->getMessage()]); }
    if (!$r) {
      $msg = $d['draft_at'] ? ($d['draft_name'] ?? 'Someone').' saved this document '.ago($d['draft_at']).', after you opened it.' : 'This document was published or changed after you opened it.';
      if ($this->request->wantsJson()) { return $this->json(['error' => $msg, 'conflict' => true], 409); }
      $this->flash($msg.' Open it again to see the changes.', 'error');
      return $this->redirect('/hr/documents/'.$id.'/edit'); }
    if ($this->request->wantsJson()) { return $this->saved($id, $r, $m); }
    $this->flash('Draft saved.');
    return $this->redirect('/hr/documents/'.$id.'/edit'); }

  /** Image for the text (stored privately with the document). */
  public function image(int $id): Response {
    $this->doc($id);
    $file = $this->request->file('file') ?? throw new ValidationException(['file' => 'Choose an image.']);
    $fid = Storage::attach($file, 'hr', 'company_doc', $id, 'doc_image', Storage::IMAGES);
    $f = DB::find('files', $fid); Storage::reencodeImage(Storage::path($f['disk_path']), 1800, 86);
    return $this->json(['id' => $fid, 'name' => $f['original_name'], 'size' => (int) $f['size'], 'image' => true, 'url' => url('/files/'.$fid.'/view'), 'download' => url('/files/'.$fid)]); }

  public function publish(int $id): Response {
    $d = $this->doc($id); $w = CompanyDocs::working($d);
    $o = $this->validate(['requires_ack' => 'boolean', 'requires_signature' => 'boolean', 'notify' => 'boolean', 'reset_acks' => 'boolean', 'note' => 'nullable|max:255']);
    $err = $w['title'] === CompanyDocs::UNTITLED ? 'Give the document a title before publishing.' : (Html::isEmpty($w['html']) ? 'The document is still empty. Write something before publishing.' : ($this->request->int('rev') !== (int) $d['draft_rev'] ? 'The document was changed after you opened it. Please check it once more, then publish.' : null));
    if ($err) { $this->flash($err, 'error'); return $this->redirect('/hr/documents/'.$id.'/edit'); }
    $x = CompanyDocs::publish($d, $o, $this->uid());
    $this->flash('“'.$w['title'].'” is published'.($x['new'] ? ' as version '.$x['version'] : '').($x['reset'] ? '. Everyone has been asked to read it again.' : '.'));
    return $this->redirect('/hr/documents/'.$id); }

  /** Drop the unpublished changes of a published document. */
  public function discard(int $id): Response {
    CompanyDocs::discard($this->doc($id));
    $this->flash('The unpublished changes were removed.');
    return $this->redirect('/hr/documents/'.$id); }

  public function unpublish(int $id): Response {
    $d = $this->doc($id);
    if ($d['status'] === 'published') { CompanyDocs::unpublish($d, $this->uid()); $this->flash('“'.$d['title'].'” is a draft again. The team can no longer open it.'); }
    return $this->redirect('/hr/documents/'.$id); }

  /** History: all versions, one of them (?v=N) shown in full. */
  public function versions(int $id): Response {
    $d = $this->doc($id); $list = CompanyDocs::versions($id); $n = $this->request->int('v') ?: (int) ($list[0]['version'] ?? 0); $vid = array_column($list, 'id', 'version')[$n] ?? null;
    $v = $vid ? CompanyDocs::version($id, (int) $vid) : null;
    if (!$v && $this->request->int('v')) { $this->abort(404, 'Version not found.'); }
    return $this->view('hr::documents/versions', ['title' => 'History of '.$d['title'], 'd' => $d, 'list' => $list, 'v' => $v, 'pdf' => $v ? DocPdf::check($v['title'], $v['body_html'], (string) $v['description']) : null, 'styles' => ['css/hr.css', 'css/editor.css', 'css/docs.css'], 'scripts' => ['js/docs.js']]); }

  /** Put an old version into the editor. The published document stays as it is until someone publishes. */
  public function restore(int $id, int $version_id): Response {
    $d = $this->doc($id); $v = CompanyDocs::version($id, $version_id) ?? $this->abort(404, 'Version not found.');
    CompanyDocs::restore($d, $v, $this->uid());
    $this->flash('Version '.(int) $v['version'].' is in the editor. Check it, then publish to make it live.');
    return $this->redirect('/hr/documents/'.$id.'/edit'); } }
