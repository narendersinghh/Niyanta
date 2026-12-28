<?php
namespace Modules\Hr\Controllers;
use Core\{App, Controller, DB, Response, Session, ValidationException};
use Modules\Hr\Services\DocWriter;

/** "Create with Goraiya": super admins choose topics, Goraiya writes one draft after the other. */
final class DocWriterController extends Controller {
  private function only(): void { if (!DocWriter::allowed()) { $this->abort(403, 'Only super admins can create documents with Goraiya.'); } }

  /** The queue as the page shows it. */
  private function state(): array {
    $jobs = array_map(static fn ($j) => ['id' => (int) $j['id'], 'title' => $j['title'], 'status' => $j['status'], 'error' => (string) $j['error'], 'published' => $j['doc_status'] === 'published', 'secs' => $j['status'] === 'writing' ? max(0, time() - strtotime((string) $j['started_at'])) : 0, 'url' => $j['document_id'] ? url('/hr/documents/'.$j['document_id'].($j['doc_status'] === 'published' ? '' : '/edit')) : null], DocWriter::jobs());
    $c = array_count_values(array_column($jobs, 'status'));
    return ['jobs' => $jobs, 'open' => ($c['queued'] ?? 0) + ($c['writing'] ?? 0), 'writing' => $c['writing'] ?? 0]; }

  public function index(): Response {
    $this->only();
    return $this->view('hr::documents/goraiya', ['title' => 'Create with Goraiya', 'topics' => DocWriter::topics(), 'facts' => DocWriter::facts('own'), 'have' => DB::pairs('SELECT LOWER(title), id FROM company_documents'), 'ai' => DocWriter::status(), 'state' => $this->state(), 'confirm' => DocWriter::CONFIRM, 'styles' => ['css/hr.css', 'css/docs.css'], 'scripts' => ['js/docs.js']]); }

  public function store(): Response {
    $this->only();
    $d = $this->validate(['own' => 'nullable|max:150', 'extra' => 'nullable|max:3000'], ['own' => 'Own topic', 'extra' => 'Extra wishes']);
    [$ok, $why] = DocWriter::status();
    if (!$ok) { throw new ValidationException(['topics' => $why]); }
    $topics = $this->request->arr('topics');
    if (!$topics && trim((string) $d['own']) === '') { throw new ValidationException(['topics' => 'Choose at least one document or type your own topic.']); }
    $n = DocWriter::queue($topics, (string) $d['own'], (string) $d['extra'], $this->uid());
    $this->flash($n ? 'Goraiya is writing '.($n === 1 ? 'the document' : $n.' documents').'. You can leave this page, the drafts will be waiting for you.' : 'These documents are already being written.', $n ? 'success' : 'info');
    return $this->redirect('/hr/documents/goraiya#progress'); }

  public function status(): Response { $this->only(); return $this->json($this->state()); }

  /** Write the next document. Where the server allows it the answer goes out at once and writing goes on after it; the page follows the status. */
  public function run(): Response {
    $this->only(); Session::release(); ignore_user_abort(true);
    App::defer(static function (): void { DocWriter::runNext(); });
    return $this->json($this->state()); }

  private function done(): Response { return $this->request->wantsJson() ? $this->json($this->state()) : $this->redirect('/hr/documents/goraiya#progress'); }
  public function retry(int $id): Response { $this->only(); DocWriter::retry($id); return $this->done(); }
  public function dismiss(int $id): Response { $this->only(); DocWriter::dismiss($id); return $this->done(); } }
