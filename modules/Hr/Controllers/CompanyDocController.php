<?php
namespace Modules\Hr\Controllers;
use Core\{Audit, Auth, Controller, DB, Gate, Response, Storage, ValidationException};
use Modules\Hr\Services\{CompanyDocs, DocPdf, DocWriter};

/**
 * Company-wide documents (policies, handbook, forms): everyone with hr.company_docs.view reads them, HR publishes;
 * whoever disagrees can contact their manager or an admin. Documents are written in Niyanta (DocEditorController, served as a page and a PDF) or uploaded.
 */
final class CompanyDocController extends Controller {
  public const CATS = ['policy' => ['Policy', 'shield', 'lav'], 'handbook' => ['Handbook', 'book', 'mint'], 'forms' => ['Forms & templates', 'clipboard', 'lemon'], 'benefits' => ['Benefits', 'gift', 'pink'], 'other' => ['Other', 'folder', 'sky']];

  public function index(): Response {
    $q = $this->request->str('q'); $uid = $this->uid(); $manage = $this->can('hr.company_docs.manage'); $cat = $this->request->str('category'); $show = $this->request->str('show');
    $all = DB::all('SELECT '.CompanyDocs::COLS.', f.original_name, f.size, u.name AS author, r.read_at, r.version AS read_version'.($q !== '' ? ', (d.title LIKE ? OR d.description LIKE ? OR (d.status=\'published\' AND d.body_text LIKE ?)) AS hit' : ', 1 AS hit').' FROM company_documents d LEFT JOIN files f ON f.id=d.file_id LEFT JOIN users u ON u.id=d.created_by LEFT JOIN company_document_reads r ON r.document_id=d.id AND r.user_id=? WHERE '.CompanyDocs::visible($manage).' ORDER BY COALESCE(d.published_at, d.updated_at, d.created_at) DESC, d.id DESC',
      [...($q !== '' ? [DB::like($q), DB::like($q), DB::like($q)] : []), $uid]);
    $counts = array_fill_keys(array_keys(self::CATS), 0); $n = ['all' => 0, 'new' => 0, 'draft' => 0]; $docs = [];
    foreach ($all as $d) {
      $d['state'] = CompanyDocs::status($d); $k = isset(self::CATS[$d['category']]) ? $d['category'] : 'other'; $draft = $d['status'] === 'draft';
      if ($draft) { $n['draft']++; } else { $n['all']++; $counts[$k]++; $n['new'] += $d['state'][0] === 'new' ? 1 : 0; }
      if ((int) $d['hit'] && (!isset(self::CATS[$cat]) || $k === $cat) && match ($show) { 'new' => $d['state'][0] === 'new', 'draft' => $draft, default => true }) { $docs[] = ['category' => $k] + $d; } }
    return $this->view('hr::documents/index', ['title' => 'Company documents', 'docs' => $docs, 'cats' => self::CATS, 'cat' => $cat, 'q' => $q, 'show' => $show, 'counts' => $counts, 'n' => $n, 'manage' => $manage, 'super' => $super = $manage && DocWriter::allowed(), 'ai' => $super ? DocWriter::status() : [false, null],
      'styles' => ['css/hr.css', 'css/editor.css', 'css/docs.css'], 'scripts' => ['js/hr.js', 'js/docs.js']] + ['contacts' => Auth::impersonator() ? [] : CompanyDocs::contacts($this->user())]); }

  /** Reading page of a written document. Managers can look at the working copy (?draft=1). ?peek=1 answers with the text for the quick view. */
  public function show(int $id): Response {
    $manage = $this->can('hr.company_docs.manage'); $uid = $this->uid();
    $d = CompanyDocs::find($id, $manage) ?? $this->abort(404, 'Document not found.');
    if ($d['source'] !== 'written') { return $this->redirect('/hr/documents#doc-'.$id); }
    $draft = $d['status'] === 'draft' || $manage && $d['draft_html'] !== null && $this->request->int('draft');
    $w = $draft ? CompanyDocs::working($d) : ['title' => $d['title'], 'category' => $d['category'], 'description' => (string) $d['description'], 'html' => (string) $d['body_html']];
    if (!$draft) { CompanyDocs::markRead($d, $uid); }
    $pdf = DocPdf::check($w['title'], $w['html'], $w['description']);
    if ($this->request->int('peek')) { return $this->json(['title' => $w['title'], 'html' => $w['html'], 'meta' => $draft ? 'Draft' : 'Version '.(int) $d['version'].' · '.fdate($d['published_at']), 'url' => url('/hr/documents/'.$id), 'pdf' => $pdf['ok'] ? url('/hr/documents/'.$id.'/pdf'.($draft ? '?draft=1' : '')) : null]); }
    [$html, $toc] = CompanyDocs::toc($w['html']);
    return $this->view('hr::documents/show', ['title' => $w['title'], 'd' => $d, 'w' => $w, 'html' => $html, 'toc' => $toc, 'draft' => $draft, 'pdf' => $pdf, 'manage' => $manage, 'cats' => self::CATS, 'pageUrl' => '/hr/documents/'.$id, 'note' => $d['version'] && !$draft ? DB::value('SELECT note FROM company_document_versions WHERE document_id=? AND version=?', [$id, (int) $d['version']]) : null,
      'styles' => ['css/hr.css', 'css/editor.css', 'css/docs.css'], 'scripts' => ['js/docs.js']] + ['contacts' => $draft || Auth::impersonator() ? [] : CompanyDocs::contacts($this->user())]); }

  /** PDF in the browser, or as a download (?download=1). Uploaded documents open their file. Managers: ?draft=1 working copy, ?v=N an older version. */
  public function pdf(int $id): Response {
    $manage = $this->can('hr.company_docs.manage');
    $d = CompanyDocs::find($id, $manage) ?? $this->abort(404, 'Document not found.');
    $down = (bool) $this->request->int('download'); $v = $this->request->int('v');
    if ($d['source'] !== 'written') {
      if (!$d['file_id']) { $this->abort(404, 'This document has no file.'); }
      CompanyDocs::markRead($d, $this->uid());
      return $this->redirect('/files/'.(int) $d['file_id'].($down ? '' : '/view')); }
    if ($manage && !$v && ($d['status'] === 'draft' || $d['draft_html'] !== null && $this->request->int('draft'))) {
      $w = CompanyDocs::working($d);
      if (!DocPdf::check($w['title'], $w['html'], $w['description'])['ok']) { return $this->redirect('/hr/documents/'.$id.'?draft=1&print=1'); }
      $name = DocPdf::name($w['title']);
      return new Response(DocPdf::draft($id, $w), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => ($down ? 'attachment' : 'inline').'; filename="'.preg_replace('/[^\w.\- ]+/', '_', $name).'"; filename*=UTF-8\'\''.rawurlencode($name), 'Cache-Control' => 'private, no-store']); }
    if ($v && ($v !== (int) $d['version'] || $d['status'] === 'draft')) {
      $old = $manage ? DB::first('SELECT * FROM company_document_versions WHERE document_id=? AND version=?', [$id, $v]) : null;
      if (!$old) { $this->abort(404, 'Version not found.'); }
      $d = ['title' => $old['title'], 'description' => $old['description'], 'body_html' => $old['body_html'], 'version' => $v, 'published_at' => $old['created_at']] + $d; }
    else { CompanyDocs::markRead($d, $this->uid()); }
    if (!DocPdf::check($d['title'], (string) $d['body_html'], (string) $d['description'])['ok']) { return $this->redirect('/hr/documents/'.$id.($v ? '/versions?v='.$v.'&print=1' : '?print=1')); }
    if ($down) { Audit::logLimited('hr.company_doc.download', 'company_doc', $id, ['title' => $d['title'], 'version' => (int) $d['version']]); }
    return Response::file(DocPdf::path($d), DocPdf::name($d['title'], (int) $d['version']), 'application/pdf', !$down); }

  private function data(): array { return $this->validate(['title' => 'required|max:190', 'category' => 'required|in:'.implode(',', array_keys(self::CATS)), 'description' => 'nullable|max:2000']); }

  public function store(): Response {
    $d = $this->data();
    $file = $this->request->file('file') ?? throw new ValidationException(['file' => 'Choose the document file to upload.']);
    $id = DB::transaction(function () use ($d, $file): int {
      $id = DB::insert('company_documents', $d + ['created_by' => $this->uid(), 'created_at' => date('Y-m-d H:i:s')]);
      DB::update('company_documents', ['file_id' => Storage::attach($file, 'hr', 'company_doc', $id, 'company_doc')], 'id=?', [$id]);
      Audit::log('hr.company_doc.create', 'company_doc', $id, ['title' => $d['title'], 'category' => $d['category']]);
      return $id; });
    if ($this->request->input('notify')) { CompanyDocs::tell('/hr/documents#doc-'.$id, $d['title'], true); }
    $this->flash('“'.$d['title'].'” published.');
    return $this->redirect('/hr/documents#doc-'.$id); }

  public function update(int $id): Response {
    $doc = $this->findOr404('company_documents', $id);
    if ($doc['source'] === 'written') { return $this->redirect('/hr/documents/'.$id.'/edit'); }
    $d = $this->data();
    $file = $this->request->file('file');
    DB::transaction(function () use ($id, $d, $file, $doc): void {
      $d['updated_at'] = date('Y-m-d H:i:s');
      if ($file) { $d['file_id'] = Storage::attach($file, 'hr', 'company_doc', $id, 'company_doc'); }
      DB::update('company_documents', $d, 'id=?', [$id]);
      Audit::log('hr.company_doc.update', 'company_doc', $id, ['title' => $d['title'], 'category' => $d['category'], 'file_replaced' => (bool) $file]); });
    if ($file && $doc['file_id']) { Storage::remove((int) $doc['file_id']); }
    if ($file && $this->request->input('notify')) { CompanyDocs::tell('/hr/documents#doc-'.$id, $d['title'], false); }
    $this->flash('Document updated'.($file ? ' with the new file' : '').'.');
    return $this->redirect('/hr/documents#doc-'.$id); }

  public function destroy(int $id): Response {
    $doc = $this->findOr404('company_documents', $id);
    CompanyDocs::delete($doc);
    $this->flash('“'.$doc['title'].'” deleted.');
    return $this->redirect('/hr/documents'); }

  /** "I disagree": a message to the person's manager or the admins. */
  public function contact(int $id): Response {
    $doc = $this->published($id); $u = $this->user(); $to = CompanyDocs::contacts($u);
    $d = $this->validate(['to' => 'required|in:'.implode(',', array_keys($to) ?: ['-']), 'message' => 'required|max:900'], ['to' => 'Send to', 'message' => 'Message']);
    CompanyDocs::contact($doc, $u, $d['to'], $to[$d['to']][2], $d['message']);
    $this->flash('Your message was sent to '.$to[$d['to']][1].'.');
    return $this->back(); }

  private function published(int $id): array { return DB::first("SELECT * FROM company_documents WHERE id=? AND status='published'", [$id]) ?? $this->abort(404, 'Document not found.'); } }
