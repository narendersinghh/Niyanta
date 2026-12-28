<?php
namespace Modules\Hr\Controllers;
use Core\{Audit, Auth, Controller, DB, Gate, Notify, Response, Storage, ValidationException};
use Modules\Hr\Services\{CompanyDocs, DocPdf, DocWriter, ProcessService};

/**
 * Company-wide documents (policies, handbook, forms): everyone with hr.company_docs.view reads them, HR publishes; optional read acknowledgement;
 * whoever disagrees can contact their manager or an admin. Documents are written in Niyanta (DocEditorController, served as a page and a PDF) or uploaded.
 */
final class CompanyDocController extends Controller {
  public const CATS = ['policy' => ['Policy', 'shield', 'lav'], 'handbook' => ['Handbook', 'book', 'mint'], 'forms' => ['Forms & templates', 'clipboard', 'lemon'], 'benefits' => ['Benefits', 'gift', 'pink'], 'other' => ['Other', 'folder', 'sky']];

  /** Active people expected to read company documents: [id => name]. */
  private function audience(): array { return array_column(Gate::usersWith('hr.company_docs.view'), 'name', 'id'); }

  public function index(): Response {
    $q = $this->request->str('q'); $uid = $this->uid(); $manage = $this->can('hr.company_docs.manage'); $cat = $this->request->str('category'); $show = $this->request->str('show');
    $all = DB::all('SELECT '.CompanyDocs::COLS.', f.original_name, f.size, u.name AS author, a.acknowledged_at AS my_ack, r.read_at, r.version AS read_version'.($q !== '' ? ', (d.title LIKE ? OR d.description LIKE ? OR (d.status=\'published\' AND d.body_text LIKE ?)) AS hit' : ', 1 AS hit').' FROM company_documents d LEFT JOIN files f ON f.id=d.file_id LEFT JOIN users u ON u.id=d.created_by LEFT JOIN company_document_acks a ON a.document_id=d.id AND a.user_id=? LEFT JOIN company_document_reads r ON r.document_id=d.id AND r.user_id=? WHERE '.CompanyDocs::visible($manage).' ORDER BY COALESCE(d.published_at, d.updated_at, d.created_at) DESC, d.id DESC',
      [...($q !== '' ? [DB::like($q), DB::like($q), DB::like($q)] : []), $uid, $uid]);
    $counts = array_fill_keys(array_keys(self::CATS), 0); $n = ['all' => 0, 'pending' => 0, 'new' => 0, 'draft' => 0]; $docs = [];
    foreach ($all as $d) {
      $d['state'] = CompanyDocs::status($d); $k = isset(self::CATS[$d['category']]) ? $d['category'] : 'other'; $draft = $d['status'] === 'draft';
      if ($draft) { $n['draft']++; } else { $n['all']++; $counts[$k]++; $n['pending'] += $d['state'][0] === 'todo' ? 1 : 0; $n['new'] += $d['state'][0] === 'new' ? 1 : 0; }
      if ((int) $d['hit'] && (!isset(self::CATS[$cat]) || $k === $cat) && match ($show) { 'pending' => $d['state'][0] === 'todo', 'new' => $d['state'][0] === 'new', 'draft' => $draft, default => true }) { $docs[] = ['category' => $k] + $d; } }
    $progress = []; $audience = [];
    if ($manage) {
      $audience = $this->audience();
      $ackDocs = array_map('intval', array_column(array_filter($docs, static fn ($d) => (int) $d['requires_ack'] === 1 && $d['status'] === 'published'), 'id'));
      if ($ackDocs) { foreach (DB::all('SELECT document_id, user_id, acknowledged_at FROM company_document_acks WHERE document_id IN '.DB::in($ackDocs), $ackDocs) as $a) { if (isset($audience[(int) $a['user_id']])) { $progress[(int) $a['document_id']][(int) $a['user_id']] = $a['acknowledged_at']; } } } }
    return $this->view('hr::documents/index', ['title' => 'Company documents', 'docs' => $docs, 'cats' => self::CATS, 'cat' => $cat, 'q' => $q, 'show' => $show, 'counts' => $counts, 'n' => $n, 'manage' => $manage, 'progress' => $progress, 'audience' => $audience, 'super' => $super = $manage && DocWriter::allowed(), 'ai' => $super ? DocWriter::status() : [false, null],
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
    $ack = (int) $d['requires_ack'] ? DB::value('SELECT acknowledged_at FROM company_document_acks WHERE document_id=? AND user_id=?', [$id, $uid]) : null;
    return $this->view('hr::documents/show', ['title' => $w['title'], 'd' => $d, 'w' => $w, 'html' => $html, 'toc' => $toc, 'draft' => $draft, 'pdf' => $pdf, 'ack' => $ack, 'manage' => $manage, 'cats' => self::CATS, 'pageUrl' => '/hr/documents/'.$id, 'note' => $d['version'] && !$draft ? DB::value('SELECT note FROM company_document_versions WHERE document_id=? AND version=?', [$id, (int) $d['version']]) : null,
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

  private function data(): array {
    $d = $this->validate(['title' => 'required|max:190', 'category' => 'required|in:'.implode(',', array_keys(self::CATS)), 'description' => 'nullable|max:2000', 'requires_ack' => 'boolean'], ['requires_ack' => 'Acknowledgement']);
    $d['requires_ack'] = (int) (bool) $d['requires_ack'];
    return $d; }

  public function store(): Response {
    $d = $this->data();
    $file = $this->request->file('file') ?? throw new ValidationException(['file' => 'Choose the document file to upload.']);
    $id = DB::transaction(function () use ($d, $file): int {
      $id = DB::insert('company_documents', $d + ['created_by' => $this->uid(), 'created_at' => date('Y-m-d H:i:s')]);
      DB::update('company_documents', ['file_id' => Storage::attach($file, 'hr', 'company_doc', $id, 'company_doc')], 'id=?', [$id]);
      Audit::log('hr.company_doc.create', 'company_doc', $id, ['title' => $d['title'], 'category' => $d['category'], 'requires_ack' => $d['requires_ack']]);
      return $id; });
    if ($d['requires_ack'] && $this->request->input('notify')) { Notify::permission('hr.company_docs.view', 'Please read: '.$d['title'], 'A new company document needs your acknowledgement.', '/hr/documents?show=pending'); }
    $this->flash('“'.$d['title'].'” published.');
    return $this->redirect('/hr/documents#doc-'.$id); }

  public function update(int $id): Response {
    $doc = $this->findOr404('company_documents', $id);
    if ($doc['source'] === 'written') { return $this->redirect('/hr/documents/'.$id.'/edit'); }
    $d = $this->data();
    $file = $this->request->file('file');
    $reset = $file && $d['requires_ack'] && $this->request->input('reset_acks');
    DB::transaction(function () use ($id, $d, $file, $doc, $reset): void {
      $d['updated_at'] = date('Y-m-d H:i:s');
      if ($file) { $d['file_id'] = Storage::attach($file, 'hr', 'company_doc', $id, 'company_doc'); }
      DB::update('company_documents', $d, 'id=?', [$id]);
      if ($reset) { DB::delete('company_document_acks', 'document_id=?', [$id]); }
      Audit::log('hr.company_doc.update', 'company_doc', $id, ['title' => $d['title'], 'category' => $d['category'], 'requires_ack' => $d['requires_ack'], 'file_replaced' => (bool) $file, 'acks_reset' => $reset]); });
    if ($file && $doc['file_id']) { Storage::remove((int) $doc['file_id']); }
    if ($reset) { Notify::permission('hr.company_docs.view', 'Updated: '.$d['title'], 'This document was updated. Please read it again and acknowledge.', '/hr/documents?show=pending'); }
    $this->flash('Document updated'.($file ? ' with the new file' : '').($reset ? ', everyone has been asked to acknowledge again.' : '.'));
    return $this->redirect('/hr/documents#doc-'.$id); }

  public function destroy(int $id): Response {
    $doc = $this->findOr404('company_documents', $id);
    CompanyDocs::delete($doc);
    $this->flash('“'.$doc['title'].'” deleted.');
    return $this->redirect('/hr/documents'); }

  /** "I have read this", only for documents that ask for acknowledgement. Idempotent. */
  public function acknowledge(int $id): Response {
    $doc = $this->published($id);
    if (!(int) $doc['requires_ack']) { $this->abort(422, 'This document does not need an acknowledgement.'); }
    if (DB::query('INSERT IGNORE INTO company_document_acks (document_id, user_id, acknowledged_at) VALUES (?,?,?)', [$id, $this->uid(), date('Y-m-d H:i:s')])->rowCount()) { Audit::log('hr.company_doc.ack', 'company_doc', $id, ['title' => $doc['title']]); }
    if (feature_on('employees')) { ProcessService::syncAck($this->uid(), $id); }
    if ($this->request->wantsJson()) { return $this->json(['ok' => true]); }
    $this->flash('Thanks, your acknowledgement of “'.$doc['title'].'” was recorded.');
    return $this->back(); }

  /** "I disagree": a message to the person's manager or the admins. */
  public function contact(int $id): Response {
    $doc = $this->published($id); $u = $this->user(); $to = CompanyDocs::contacts($u);
    $d = $this->validate(['to' => 'required|in:'.implode(',', array_keys($to) ?: ['-']), 'message' => 'required|max:900'], ['to' => 'Send to', 'message' => 'Message']);
    CompanyDocs::contact($doc, $u, $d['to'], $to[$d['to']][2], $d['message']);
    $this->flash('Your message was sent to '.$to[$d['to']][1].'.');
    return $this->back(); }

  private function published(int $id): array { return DB::first("SELECT * FROM company_documents WHERE id=? AND status='published'", [$id]) ?? $this->abort(404, 'Document not found.'); }

  /** Dashboard widget: documents still awaiting the user's acknowledgement. */
  public static function pendingFor(int $uid, int $limit = 4): array {
    return DB::all("SELECT d.id, d.title, d.category, d.source, COALESCE(d.published_at, d.updated_at, d.created_at) AS at FROM company_documents d LEFT JOIN company_document_acks a ON a.document_id=d.id AND a.user_id=? WHERE d.requires_ack=1 AND d.status='published' AND a.user_id IS NULL ORDER BY COALESCE(d.published_at, d.updated_at, d.created_at) DESC LIMIT ".max(1, $limit), [$uid]); } }
