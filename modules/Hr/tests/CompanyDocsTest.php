<?php
/**
 * Company documents written in Niyanta: drafts nobody else sees, autosave with conflicts, publishing, versions and restore, the PDF and
 * its cache, uploads that keep working, readers of the tables (search, Goraiya tools, files), and Create with Goraiya with a fake transport.
 */
use Core\{Auth, DB, Html, Modules, Settings};
use Modules\Hr\Services\{CompanyDocs, DocFacts, DocGaps, DocPdf, DocWriter, RichPdf};

function cdoc_fx(): array {
  static $f = null;
  unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT']); $_FILES = [];
  if ($f) { return $f; }
  $GLOBALS['cdoc_was'] = ['company.name' => (string) Settings::get('company.name', ''), 'company.address' => (string) Settings::get('company.address', ''), 'company.email' => (string) Settings::get('company.email', '')];
  Settings::setMany(['company.name' => 'Cedar Sample Studio', 'company.address' => "12 Lake Road\nPune", 'company.email' => 'hello@cedar.test']);
  return $f = ['hr' => make_user('hr', 'hr@cdocunit.test', ['name' => 'Hana Cdoc']), 'emp' => make_user('employee', 'emp@cdocunit.test', ['name' => 'Emil Cdoc']), 'other' => make_user('employee', 'other@cdocunit.test', ['name' => 'Olga Cdoc'])]; }

/** JSON request like the editor sends it. */
function cdoc_ajax(string $method, string $path, array $post = []): array {
  $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest'; $_SERVER['HTTP_ACCEPT'] = 'application/json';
  try { $r = http($method, $path, $post); } finally { unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT']); }
  return [$r->status(), json_decode((string) $r->body(), true) ?: []]; }

/** A written document; published unless $draft. */
function cdoc_make(int $by, string $title, string $html, array $o = [], bool $draft = false): int {
  $id = CompanyDocs::create(['title' => $title, 'category' => 'policy', 'description' => 'About '.$title], $html, $by);
  if (!$draft) { CompanyDocs::publish(CompanyDocs::find($id, true), $o, $by); }
  return $id; }
function cdoc_row(int $id): array { return DB::find('company_documents', $id); }
/** Status word the list shows to a person. */
function cdoc_state(int $id, int $uid): string { return CompanyDocs::status(DB::first('SELECT d.*, r.read_at, r.version AS read_version FROM company_documents d LEFT JOIN company_document_reads r ON r.document_id=d.id AND r.user_id=? WHERE d.id=?', [$uid, $id]))[0]; }
function cdoc_user(int $id): array { return DB::first('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]); }
function cdoc_ai(bool $on): void {
  DB::query('DELETE FROM ai_models'); DB::query('DELETE FROM company_doc_jobs'); DocWriter::$transport = null;
  if ($on) { DB::insert('ai_models', ['label' => 'Mock', 'preset' => 'mock', 'provider' => 'mock', 'model' => 'mock-openai', 'is_default' => 1, 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]); }
  Settings::setMany(['ai.enabled' => $on ? '1' : '0', 'ai.monthly_token_budget' => '0']); }
/** Answer of an OpenAI compatible model. */
function cdoc_answer(string $text, string $stop = 'stop'): array { return ['code' => 200, 'json' => ['model' => 'mock-openai', 'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => $stop]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50]], 'raw' => '']; }

return [
  'writing: first save makes a draft, autosave, conflict, sanitised text, no notification' => function () {
    ['hr' => $hr, 'emp' => $emp] = cdoc_fx();
    act_as($emp);
    assert_eq(403, http('GET', '/hr/documents/write')->status(), 'employees do not write'); assert_eq(403, http('POST', '/hr/documents/write', ['title' => 'x', 'category' => 'policy', 'body' => '<p>x</p>'])->status());
    act_as($hr);
    assert_eq(200, http('GET', '/hr/documents/write')->status());
    [$st, $j] = cdoc_ajax('POST', '/hr/documents/write', ['title' => '', 'category' => 'policy', 'description' => '', 'body' => '<p>Hello</p><script>alert(1)</script><p onclick="x()">there <a href="javascript:alert(1)">link</a></p>']);
    assert_eq(200, $st, 'saved'); $id = $j['id']; assert_eq(1, $j['version']); assert_true(!str_contains($j['html'], 'script') && !str_contains($j['html'], 'onclick') && !str_contains($j['html'], 'javascript'), 'sanitised');
    $d = cdoc_row($id); assert_eq(['written', 'draft', CompanyDocs::UNTITLED], [$d['source'], $d['status'], $d['title']]);
    [$st, $j] = cdoc_ajax('POST', "/hr/documents/$id/draft", ['title' => 'Zebra rules', 'category' => 'handbook', 'description' => 'd', 'body' => '<h2>One</h2><p>Text</p><hr data-break><p>Next</p>', 'version' => 1]);
    assert_eq([200, 2], [$st, $j['version']]); assert_true(str_contains($j['html'], '<hr data-break>'), 'page break kept');
    [$st, $j] = cdoc_ajax('POST', "/hr/documents/$id/draft", ['title' => 'Old tab', 'category' => 'handbook', 'body' => '<p>old</p>', 'version' => 1]);
    assert_eq([409, true], [$st, $j['conflict'] ?? false], 'a stale editor gets a conflict'); assert_eq('Zebra rules', cdoc_row($id)['title']);
    [$st, $j] = cdoc_ajax('POST', "/hr/documents/$id/draft", ['title' => 'Zebra rules', 'category' => 'handbook', 'description' => 'd', 'body' => '<h2>One</h2><p>Forced</p>', 'version' => 1, 'force' => 1]);
    assert_eq([200, 3], [$st, $j['version']]);
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM notifications WHERE url LIKE ?', ['/hr/documents/'.$id.'%']), 'saving tells nobody');
    assert_eq(200, http('GET', "/hr/documents/$id/edit")->status()); },

  'a draft does not exist for the team: page, PDF, list, search, tools, files' => function () {
    ['hr' => $hr, 'emp' => $emp] = cdoc_fx();
    $id = cdoc_make($hr, 'Quokka secret plan', '<p>Wombat inside</p>', [], true);
    act_as($emp);
    foreach (["/hr/documents/$id", "/hr/documents/$id?draft=1", "/hr/documents/$id/pdf", "/hr/documents/$id?peek=1"] as $u) { assert_eq(404, http('GET', $u)->status(), $u); }
    foreach (["/hr/documents/$id/edit", "/hr/documents/$id/versions"] as $u) { assert_eq(403, http('GET', $u)->status(), $u); }
    foreach (['publish', 'draft', 'discard', 'unpublish', 'delete'] as $a) { assert_eq(403, http('POST', "/hr/documents/$id/$a")->status(), $a); }
    assert_eq(404, http('POST', "/hr/documents/$id/ack")->status());
    assert_true(!str_contains((string) http('GET', '/hr/documents')->body(), 'Quokka') && !str_contains((string) http('GET', '/hr/documents?q=Quokka')->body(), "doc-$id"), 'not in the list');
    $search = Modules::get('hr')['search']; assert_true(!str_contains(json_encode($search('Quokka', cdoc_user($emp))), 'secret plan') && !str_contains(json_encode($search('Wombat', cdoc_user($emp))), 'secret plan'), 'not in search');
    $tool = static fn (string $q) => \Modules\Ai\Services\Tools::run(cdoc_user($emp), 'company_documents', ['query' => $q]);
    assert_true(!str_contains($tool('Quokka'), 'secret plan') && !str_contains($tool('Wombat'), 'Wombat inside'), 'not in the assistant');
    $fid = DB::insert('files', ['module' => 'hr', 'entity_type' => 'company_doc', 'entity_id' => $id, 'category' => 'doc_image', 'disk_path' => 'x/none.png', 'original_name' => 'none.png', 'mime' => 'image/png', 'size' => 1, 'uploaded_by' => $hr, 'created_at' => date('Y-m-d H:i:s')]);
    $cb = Modules::get('hr')['file_access']['company_doc']; $f = DB::find('files', $fid);
    assert_true(!$cb(cdoc_user($emp), $id, $f, 'view') && $cb(cdoc_user($hr), $id, $f, 'view'), 'images of a draft');
    CompanyDocs::saveDraft(CompanyDocs::find($id, true), ['title' => 'Quokka secret plan', 'category' => 'policy'], '<p>Wombat inside <img src="'.url('/files/'.$fid.'/view').'" alt="pic"></p>', 1, true, $hr); CompanyDocs::publish(CompanyDocs::find($id, true), [], $hr);
    assert_true($cb(cdoc_user($emp), $id, $f, 'view') && !$cb(cdoc_user($emp), $id, $f, 'delete'), 'images of the published text');
    assert_eq(200, http('GET', "/hr/documents/$id")->status(), 'readable once published');
    assert_true(str_contains(json_encode($search('Wombat', cdoc_user($emp))), 'secret plan'), 'found by its text'); assert_true(str_contains($tool('Wombat'), 'Wombat inside'), 'the assistant can read it'); },

  'publishing: versions, private changes, history and restore; no read confirmation' => function () {
    ['hr' => $hr, 'emp' => $emp, 'other' => $other] = cdoc_fx();
    $id = cdoc_make($hr, 'Badger policy', '<h2>First</h2><p>Version one text</p>', [], true); act_as($hr);
    http('POST', "/hr/documents/$id/publish", ['rev' => 99]); assert_eq('draft', cdoc_row($id)['status'], 'a stale page does not publish');
    assert_eq(302, http('POST', "/hr/documents/$id/publish", ['rev' => 1, 'notify' => 1])->status());
    $d = cdoc_row($id); assert_eq(['published', 1], [$d['status'], $d['version']]);
    assert_eq(1, (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id=? AND url=?', [$emp, "/hr/documents/$id"]), 'team told once');
    foreach ([$emp, $other] as $u) { act_as($u); assert_eq('new', cdoc_state($id, $u)); $r = http('GET', "/hr/documents/$id"); assert_eq(200, $r->status()); assert_true(!str_contains((string) $r->body(), 'have read this'), 'nothing to confirm'); assert_eq(404, http('POST', "/hr/documents/$id/ack")->status()); assert_eq('read', cdoc_state($id, $u)); }
    act_as($hr);
    cdoc_ajax('POST', "/hr/documents/$id/draft", ['title' => 'Badger policy', 'category' => 'policy', 'description' => 'About Badger policy', 'body' => '<h2>First</h2><p>Version two text</p>', 'version' => (int) $d['draft_rev']]);
    act_as($emp); $b = (string) http('GET', "/hr/documents/$id?draft=1")->body(); assert_true(str_contains($b, 'Version one text') && !str_contains($b, 'Version two text') && !str_contains($b, 'unpublished changes'), 'changes stay private');
    act_as($hr); assert_true(str_contains((string) http('GET', "/hr/documents/$id?draft=1")->body(), 'Version two text'));
    http('POST', "/hr/documents/$id/publish", ['rev' => (int) cdoc_row($id)['draft_rev'], 'notify' => 1, 'note' => 'New second rule']);
    assert_eq(2, (int) cdoc_row($id)['version']); assert_eq('new', cdoc_state($id, $emp), 'marked as updated');
    assert_true((bool) DB::value("SELECT 1 FROM notifications WHERE user_id=? AND url=? AND title LIKE 'Updated:%'", [$emp, "/hr/documents/$id"]), 'told in Niyanta');
    http('POST', "/hr/documents/$id/publish", ['rev' => (int) cdoc_row($id)['draft_rev']]); assert_eq(2, (int) cdoc_row($id)['version'], 'no change, no new version');
    $b = (string) http('GET', "/hr/documents/$id/versions?v=1")->body(); assert_true(str_contains($b, 'Version one text') && str_contains($b, 'New second rule'));
    assert_eq(404, http('GET', "/hr/documents/$id/versions?v=9")->status());
    $v1 = (int) DB::value('SELECT id FROM company_document_versions WHERE document_id=? AND version=1', [$id]); $foreign = cdoc_make($hr, 'Foreign', '<p>x</p>');
    assert_eq(404, http('POST', "/hr/documents/$foreign/versions/$v1/restore")->status(), 'versions belong to their document');
    assert_eq(302, http('POST', "/hr/documents/$id/versions/$v1/restore")->status());
    $d = cdoc_row($id); assert_true(str_contains($d['draft_html'], 'Version one') && str_contains($d['body_html'], 'Version two'), 'restored into the editor only');
    http('POST', "/hr/documents/$id/discard"); assert_eq(null, cdoc_row($id)['draft_html']);
    http('POST', "/hr/documents/$id/unpublish"); act_as($emp); assert_eq(404, http('GET', "/hr/documents/$id")->status(), 'offline'); act_as($hr);
    http('POST', "/hr/documents/$id/publish", ['rev' => (int) cdoc_row($id)['draft_rev']]); assert_eq(['published', 2], [cdoc_row($id)['status'], (int) cdoc_row($id)['version']], 'back online, same version');
    http('POST', "/hr/documents/$id/delete"); assert_true(!DB::value('SELECT 1 FROM company_documents WHERE id=?', [$id])); },

  'nobody writes or reads for somebody else while logged in as them' => function () {
    ['hr' => $hr, 'emp' => $emp] = cdoc_fx(); $id = cdoc_make($hr, 'Heron policy', '<p>Heron</p>');
    act_as($GLOBALS['ADMIN_ID']); assert_eq(302, http('POST', "/login-as/$emp")->status()); Auth::forget(); \Core\Gate::flush(); $_SESSION['_csrf'] = 'test-token';
    $b = (string) http('GET', "/hr/documents/$id")->body(); assert_true(str_contains($b, 'Heron'));
    assert_eq(403, http('POST', "/hr/documents/$id/contact", ['to' => 'admin', 'message' => 'x'])->status()); assert_true(!str_contains($b, 'data-cd-contact='), 'no contact button');
    assert_true(!DB::value('SELECT 1 FROM company_document_reads WHERE document_id=? AND user_id=?', [$id, $emp]), 'opening it does not count as read'); },

  'disagree: a message to the manager or the admins, not to everybody; signing is gone' => function () {
    ['hr' => $hr, 'emp' => $emp] = cdoc_fx(); $id = cdoc_make($hr, 'Magpie policy', '<p>Magpie</p>'); $adm = (int) $GLOBALS['ADMIN_ID'];
    $boss = make_user('manager', 'boss@cdocunit.test', ['name' => 'Bodhi Cdoc']); $got = static fn (int $u): array => DB::all("SELECT title, body, url FROM notifications WHERE user_id=? AND icon='message'", [$u]);
    act_as($emp); $b = (string) http('GET', "/hr/documents/$id")->body(); assert_true(str_contains($b, 'Contact manager or admin') && !str_contains($b, 'My manager') && !str_contains($b, 'name="file"'), 'no manager yet: admins only, no upload');
    http('POST', "/hr/documents/$id/contact", ['to' => 'manager', 'message' => 'x']); http('POST', "/hr/documents/$id/contact", ['to' => 'admin', 'message' => ' ']); assert_eq([0, 0], [count($got($boss)), count($got($adm))], 'needs a listed receiver and a message');
    DB::update('users', ['manager_id' => $boss], 'id=?', [$emp]); act_as($emp); assert_true(str_contains((string) http('GET', "/hr/documents/$id")->body(), 'Bodhi Cdoc'));
    assert_eq(302, http('POST', "/hr/documents/$id/contact", ['to' => 'manager', 'message' => 'The notice is too long <b>'])->status());
    $m = $got($boss); assert_eq([1, 0, 0], [count($m), count($got($adm)), count($got($hr))], 'only the manager'); assert_true($m[0]['body'] === 'The notice is too long <b>' && str_ends_with($m[0]['title'], 'disagrees with: Magpie policy') && $m[0]['url'] === "/hr/documents/$id");
    http('POST', "/hr/documents/$id/contact", ['to' => 'admin', 'message' => 'Please check']); assert_eq([1, 1], [count($got($boss)), count($got($adm))]);
    assert_true(!DB::value("SELECT 1 FROM audit_logs WHERE action='hr.company_doc.contact' AND meta LIKE '%notice%'"), 'the log keeps no message'); assert_eq(404, http('POST', "/hr/documents/$id/sign")->status());
    act_as($hr); http('POST', "/hr/documents/$id/unpublish"); act_as($emp); assert_eq(404, http('POST', "/hr/documents/$id/contact", ['to' => 'admin', 'message' => 'x'])->status(), 'a draft does not exist for the team'); },

  'HR as an extra role: may write, but Create with Goraiya stays with super admins' => function () {
    ['hr' => $hr] = cdoc_fx(); $two = make_user('employee', 'two@cdocunit.test', ['name' => 'Tara Cdoc']);
    act_as($two); assert_eq(403, http('GET', '/hr/documents/write')->status());
    \Core\Gate::setExtraRoles($two, (int) DB::value('SELECT role_id FROM users WHERE id=?', [$two]), [(int) DB::value("SELECT id FROM roles WHERE slug='hr'")]); \Core\Gate::flush(); act_as($two);
    assert_eq(200, http('GET', '/hr/documents/write')->status()); $dr = cdoc_make($hr, 'Two hats', '<p>x</p>', [], true); assert_eq(200, http('GET', "/hr/documents/$dr/edit")->status()); assert_eq(403, http('GET', '/hr/documents/goraiya')->status());
    http('POST', "/hr/documents/$dr/publish", ['rev' => 1]); assert_eq('published', cdoc_row($dr)['status']); },

  'PDF: made from the text, kept per version, new after a change, print view for other scripts' => function () {
    ['hr' => $hr, 'emp' => $emp] = cdoc_fx();
    $id = cdoc_make($hr, 'Otter policy', '<h2>Money</h2><p>Up to ₹1,500 “per day” – <strong>bold</strong></p><ul><li>One</li></ul><table><tr><th>A</th></tr><tr><td>B</td></tr></table>'); act_as($emp);
    $r = http('GET', "/hr/documents/$id/pdf"); assert_eq(200, $r->status());
    $d = cdoc_row($id); $p = DocPdf::path($d); assert_true(str_starts_with((string) file_get_contents($p), '%PDF-1.4'), 'a PDF'); assert_true(str_contains($p, '/storage/cache/docs/'), 'private'); clearstatcache(); $t = filemtime($p); touch($p, $t - 100);
    assert_eq($p, DocPdf::path($d), 'kept'); clearstatcache(); assert_eq($t - 100, filemtime($p), 'not made again');
    Settings::set('company.address', "99 Hill Street\nPune"); $p2 = DocPdf::path($d); assert_true($p2 !== $p && !is_file($p), 'new letterhead, new file');
    Settings::set('company.address', "12 Lake Road\nPune");
    act_as($hr); $dr = cdoc_make($hr, 'Draft otter', '<p>x</p>', [], true); assert_true(str_starts_with((string) http('GET', "/hr/documents/$dr/pdf?draft=1")->body(), '%PDF')); assert_eq([], glob(NY_ROOT.'/storage/cache/docs/*-'.$dr.'-*'), 'drafts are not kept');
    $c = RichPdf::check('नमस्ते team'); assert_eq([false, 'Hindi or Marathi'], [$c['ok'], $c['language']]); assert_true(RichPdf::check('₹ – “x” • → ✓ é ł')['ok']); assert_eq(['🙂'], RichPdf::check('Hi 🙂')['dropped']);
    $hi = cdoc_make($hr, 'Hindi note', '<p>नमस्ते</p>'); act_as($emp); $r = http('GET', "/hr/documents/$hi/pdf"); assert_eq(302, $r->status(), 'no broken PDF'); assert_true(str_contains((string) http('GET', "/hr/documents/$hi")->body(), 'Print or save as PDF'));
    assert_eq(404, http('GET', "/hr/documents/$id/pdf?v=7")->status()); DocPdf::forget($id); assert_true(!is_file($p2)); },

  'uploaded documents stay as they were, without a file nothing breaks' => function () {
    ['hr' => $hr, 'emp' => $emp] = cdoc_fx();
    $id = DB::insert('company_documents', ['title' => 'Uploaded form', 'category' => 'forms', 'created_by' => $hr, 'created_at' => date('Y-m-d H:i:s')]); $w = cdoc_make($hr, 'Written ask', '<p>x</p>');
    assert_eq(['file', 'published'], [cdoc_row($id)['source'], cdoc_row($id)['status']]); act_as($emp);
    assert_eq(302, http('GET', "/hr/documents/$id")->status(), 'uploads open in the list'); assert_eq(404, http('GET', "/hr/documents/$id/pdf")->status());
    $b = (string) http('GET', '/hr/documents')->body(); assert_true(str_contains($b, 'Uploaded form') && !str_contains($b, "/hr/documents/$id/ack") && str_contains($b, 'Written ask'));
    assert_eq(200, http('GET', '/')->status(), 'dashboard');
    act_as($hr); assert_eq(200, http('GET', '/hr/documents')->status()); assert_eq(404, http('GET', "/hr/documents/$id/edit")->status(), 'no editor for uploads');
    http('POST', "/hr/documents/$w", ['title' => 'Hijack', 'category' => 'other']); assert_eq('Written ask', cdoc_row($w)['title'], 'the upload form does not touch written documents'); },

  'facts for Goraiya: real settings, no secrets or people' => function () {
    ['hr' => $hr] = cdoc_fx();
    $t = DocFacts::text(DocWriter::facts('handbook')); assert_true(str_contains($t, 'Cedar Sample Studio') && str_contains($t, 'Standard working day') && str_contains($t, 'Leave type'));
    foreach (['Hana Cdoc', 'hello@cedar.test', '@', 'sk-'] as $no) { assert_true(!str_contains($t, $no), 'must not contain '.$no); }
    DB::insert('holidays', ['holiday_date' => date('Y').'-07-14', 'name' => 'Founders sample day', 'optional' => 0]); assert_true(str_contains(DocFacts::text(DocWriter::facts('holidays')), '14 July '.date('Y')), 'holiday dates'); },

  'Create with Goraiya: super admins only, drafts, retry after a cut answer, errors in words' => function () {
    ['hr' => $hr, 'emp' => $emp] = cdoc_fx(); $sa = (int) $GLOBALS['ADMIN_ID'];
    cdoc_ai(false); act_as($sa); $b = (string) http('GET', '/hr/documents/goraiya')->body(); assert_true(str_contains($b, 'switched off') && !str_contains($b, 'name="topics[]"'), 'off: a hint, no form'); assert_true(!str_contains((string) http('GET', '/hr/documents')->body(), '/hr/documents/goraiya"'), 'off: no button');
    cdoc_ai(true);
    foreach ([$hr, $emp] as $u) { act_as($u); foreach ([['GET', ''], ['POST', ''], ['GET', '/status'], ['POST', '/run']] as [$m, $p]) { assert_eq(403, http($m, '/hr/documents/goraiya'.$p, ['topics' => ['leave']])->status(), "$m $p"); } }
    act_as($sa); assert_eq(200, http('GET', '/hr/documents/goraiya')->status());
    assert_eq(302, http('POST', '/hr/documents/goraiya', ['topics' => ['leave', 'nonsense'], 'own' => 'Pets at work', 'extra' => 'Notice is 30 days.'])->status());
    assert_eq(2, (int) DB::value("SELECT COUNT(*) FROM company_doc_jobs WHERE status='queued'")); http('POST', '/hr/documents/goraiya', ['topics' => ['leave']]); assert_eq(2, (int) DB::value('SELECT COUNT(*) FROM company_doc_jobs'), 'not twice');
    $long = '<h2>Leave policy</h2><h2>Purpose</h2><p>'.str_repeat('You ask for leave in Niyanta. ', 12).'</p><p>Notice — [To be confirmed] <a href="https://evil.example">x</a></p><script>1</script>'; $calls = [];
    DocWriter::$transport = static function (string $url, array $h, ?array $b) use (&$calls, $long): array { $calls[] = $b; return count($calls) === 1 ? cdoc_answer('<h2>Purp', 'length') : cdoc_answer("```html\n".$long."\n```"); };
    [$st, $j] = cdoc_ajax('POST', '/hr/documents/goraiya/run'); assert_eq(200, $st);
    $job = DB::first("SELECT * FROM company_doc_jobs WHERE topic='leave'"); assert_eq('done', $job['status']); $d = cdoc_row((int) $job['document_id']);
    assert_eq(['draft', 'written', 'Leave policy'], [$d['status'], $d['source'], $d['title']], 'only a draft'); assert_true(str_starts_with($d['draft_html'], '<h2>Purpose') && !preg_match('/—|evil|script|\[|confirm|Notice/', $d['draft_html']), 'tidied');
    assert_eq(2, count($calls), 'asked again after a cut answer'); $msg = json_encode($calls[1], JSON_UNESCAPED_UNICODE); assert_true(str_contains($msg, DocWriter::MARK) && str_contains($msg, 'Notice is 30 days.') && str_contains($msg, 'Cedar Sample Studio') && !str_contains($msg, 'Hana'), 'prompt');
    assert_true((bool) DB::value("SELECT 1 FROM ai_usage WHERE feature='company_doc' AND status='ok'"), 'usage logged');
    DocWriter::$transport = static fn (): array => ['code' => 503, 'json' => ['error' => ['message' => 'down']], 'raw' => '']; DocWriter::cron();
    $own = DB::first("SELECT * FROM company_doc_jobs WHERE topic='own'"); assert_eq('failed', $own['status']); assert_true(strlen((string) $own['error']) > 10 && !$own['document_id'], 'reason in words');
    [$st, $j] = cdoc_ajax('POST', '/hr/documents/goraiya/'.$own['id'].'/retry'); assert_eq([200, 1], [$st, $j['open']]); DocWriter::$transport = static fn (): array => cdoc_answer($long); assert_eq((int) $own['id'], DocWriter::runNext()); assert_eq('Pets at work', cdoc_row((int) DB::value('SELECT document_id FROM company_doc_jobs WHERE id=?', [$own['id']]))['title']);
    DB::update('company_doc_jobs', ['status' => 'writing', 'started_at' => date('Y-m-d H:i:s', time() - 3600), 'attempts' => 1], 'id=?', [$own['id']]); DocWriter::runNext(); assert_eq('done', DB::value('SELECT status FROM company_doc_jobs WHERE id=?', [$own['id']]), 'a run that died is picked up again');
    cdoc_ajax('POST', '/hr/documents/goraiya/'.$own['id'].'/dismiss'); assert_true(!DB::value('SELECT 1 FROM company_doc_jobs WHERE id=?', [$own['id']]));
    cdoc_ai(false); },

  'finished texts: gaps go with their sentence, item, row, column and heading, the rest stays' => function () {
    foreach (['[to confirm]', '[Response time to confirm]', '[<strong>date</strong>]', 'Call ____ first', '{{name}}', 'XX days', 'The limit is to be decided.', 'It is not set in Niyanta.', '&lt;Company name&gt;', 'TBD'] as $g) { assert_true(DocGaps::has("<p>$g</p>"), $g); assert_eq('', DocGaps::strip("<h2>A</h2><p>$g</p>"), $g); }
    foreach (['<p>Requests need to be confirmed by HR.</p>', '<p>Days off (2.25 a month) &amp; more…</p>', '<table><tbody><tr><td>-</td></tr></tbody></table>'] as $ok) { assert_eq($ok, DocGaps::strip($ok)); }
    $h = DocGaps::strip('<h2>Purpose</h2><p>Ask HR. [to confirm] Plan <strong>early</strong>. The notice is [to confirm].</p><h2>Costs</h2><h3>Limits</h3><p>The limits are [to confirm].</p><h2>Contacts</h2><p>You can reach:</p><ul><li>[to confirm]</li></ul><h2>Steps</h2><ul><li>warning</li><li>suspension [to confirm]</li><li><strong>Listen.</strong> We listen. [Time to confirm]</li></ul>'
      .'<table><thead><tr><th>Type</th><th>Paid</th><th>Limit</th></tr></thead><tbody><tr><td>Paid leave</td><td>Yes</td><td>[to confirm]</td></tr><tr><td>Sick leave</td><td>[to confirm]</td><td>[to confirm]</td></tr></tbody></table>');
    assert_eq('<h2>Purpose</h2><p>Ask HR. Plan <strong>early</strong>.</p><h2>Steps</h2><ul><li>warning</li><li><strong>Listen.</strong> We listen.</li></ul><table><thead><tr><th>Type</th><th>Paid</th></tr></thead><tbody><tr><td>Paid leave</td><td>Yes</td></tr></tbody></table>', $h);
    foreach (array_keys(DocWriter::TOPICS) as $k) { assert_true(!DocGaps::has(DocFacts::text(DocWriter::facts($k))), 'facts of '.$k); } },

  'Goraiya leaves no gaps: asked once more, then taken out; drafts nobody edited are written again in place' => function () {
    ['hr' => $hr] = cdoc_fx(); $sa = (int) $GLOBALS['ADMIN_ID']; cdoc_ai(true); act_as($sa); $good = '<h2>Purpose</h2><p>'.str_repeat('We treat each other with respect. ', 12).'</p>'; $gap = $good.'<h2>Contact</h2><p>Write to [to confirm].</p>'; $calls = []; $answers = [];
    DocWriter::$transport = static function (string $u, array $h, ?array $b) use (&$calls, &$answers): array { $calls[] = json_encode($b); return cdoc_answer(array_shift($answers)); };
    $answers = [$gap, $good]; assert_eq($good, DocWriter::write('conduct', 'Code of conduct', '', $sa)); assert_eq(2, count($calls)); assert_true(!str_contains($calls[0], 'had gaps') && str_contains($calls[1], 'had gaps'), 'told why');
    $answers = [$gap, $gap]; assert_eq($good, DocWriter::write('conduct', 'Code of conduct', '', $sa), 'still gaps: taken out'); $answers = [$gap, 'no']; assert_eq($good, DocWriter::write('conduct', 'Code of conduct', '', $sa), 'second answer useless');
    $job = static fn (int $doc) => DB::insert('company_doc_jobs', ['topic' => 'conduct', 'title' => 'Code of conduct', 'category' => 'policy', 'status' => 'done', 'document_id' => $doc, 'user_id' => $sa, 'created_at' => date('Y-m-d H:i:s')]);
    $new = static fn () => CompanyDocs::create(['title' => 'Code of conduct', 'category' => 'policy'], $gap, $sa); [$a, $b, $c] = [$new(), $new(), $new()]; $j = array_map($job, [$a, $b, $c]);
    $up = require NY_ROOT.'/modules/Hr/migrations/2026_12_30_100000_company_doc_no_gaps.php'; DB::query($up['up'][0]); assert_eq(3, (int) DB::value("SELECT COUNT(*) FROM company_doc_jobs WHERE status='queued' AND id IN ".DB::in($j), $j), 'queued again');
    $n = (int) DB::value('SELECT COUNT(*) FROM company_documents'); $answers = [str_replace('respect', 'care', $good)]; assert_true(DocWriter::run($j[0])); assert_true(str_contains(cdoc_row($a)['draft_html'], 'care') && (int) cdoc_row($a)['draft_rev'] === 2, 'new text in the same draft');
    CompanyDocs::saveDraft(cdoc_row($b), CompanyDocs::working(cdoc_row($b)), '<p>My own text</p>', 1, false, $sa); $k = count($calls); assert_true(DocWriter::run($j[1])); assert_eq(['<p>My own text</p>', $k], [cdoc_row($b)['draft_html'], count($calls)], 'an edited draft is left alone');
    DocWriter::$transport = static fn (): array => ['code' => 503, 'json' => ['error' => ['message' => 'down']], 'raw' => '']; assert_true(DocWriter::run($j[2])); assert_eq($good, cdoc_row($c)['draft_html'], 'no AI: the gaps go'); assert_eq($n, (int) DB::value('SELECT COUNT(*) FROM company_documents'), 'no copies');
    $b = (string) http('GET', "/hr/documents/$a/edit")->body(); assert_true(str_contains($b, 'Goraiya wrote this draft') && !str_contains($b, 'to confirm'), 'nothing to fill in');
    DB::query('DELETE FROM company_doc_jobs WHERE id IN '.DB::in($j), $j); cdoc_ai(false); },

  'markdown answers become clean HTML' => function () {
    $h = DocWriter::tidy("Sure, here it is:\n\n# Leave\n\nSome **bold** text.\n\n- One\n- Two\n\n| A | B |\n|---|---|\n| 1 | 2 |\n\n1. First\n");
    foreach (['<h2>Leave</h2>', '<strong>bold</strong>', '<ul><li>One</li><li>Two</li></ul>', '<th>A</th>', '<td>2</td>', '<ol><li>First</li></ol>'] as $x) { assert_true(str_contains($h, $x), $x.' in '.$h); } },

  'clean up' => function () {
    cdoc_fx(); foreach (DB::column("SELECT d.id FROM company_documents d JOIN users u ON u.id=d.created_by WHERE u.email LIKE '%@cdocunit.test' OR d.source='written'") as $id) { CompanyDocs::delete(cdoc_row((int) $id)); }
    assert_eq([], glob(NY_ROOT.'/storage/cache/docs/*.pdf') ?: [], 'no PDF left'); Settings::setMany($GLOBALS['cdoc_was']); DB::query('DELETE FROM holidays WHERE name=?', ['Founders sample day']); }];
