<?php
use Core\{DB, Settings, ValidationException};
use Modules\Crm\Services\{ClientAccess, Documents, Finance, Journey};

/** Clients, quotations and invoices saved from an old page, twice, or with odd values. */
function ss_fx(): array {
  static $f = null;
  if ($f) { act_as($f['sa']); return $f; }
  $now = date('Y-m-d H:i:s'); $sa = (int) $GLOBALS['ADMIN_ID'];
  $c = DB::insert('clients', ['name' => 'Sana', 'company' => 'Safesave Foods', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
  ClientAccess::flush(); act_as($sa);
  return $f = compact('sa', 'c'); }
function ss_doc(string $kind, int $client, array $x = []): array { return $x + ['client_id' => $client, 'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+10 days')), 'valid_until' => date('Y-m-d', strtotime('+10 days')), 'currency' => 'INR', 'items' => [['description' => 'Work', 'quantity' => '1', 'unit_price' => '1000', 'tax_rate' => '0']]]; }
function ss_u(): array { return DB::first("SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?", [(int) $GLOBALS['ADMIN_ID']]); }
function ss_invoice(int $client, array $x = []): int { http('POST', '/invoices', ss_doc('invoice', $client, $x)); return (int) DB::value('SELECT MAX(id) FROM invoices'); }

return [
  'follow-up: a new date on a finished follow-up opens it again, other edits keep it done (client journey and project log)' => function () {
    $f = ss_fx();
    $d = ['type' => 'call', 'title' => 'Follow me', 'body' => null, 'occurred_at' => date('Y-m-d H:i:s'), 'follow_up_at' => '2027-01-10 10:00:00', 'is_internal' => 0, 'project_id' => null];
    $id = Journey::save($f['c'], null, $d, $f['sa']); $done = static fn () => (int) DB::value('SELECT follow_up_done FROM client_activities WHERE id=?', [$id]);
    DB::update('client_activities', ['follow_up_done' => 1], 'id=?', [$id]);
    Journey::save($f['c'], $id, ['title' => 'Follow me, renamed'] + $d, $f['sa']); assert_eq(1, $done(), 'same date stays done');
    Journey::save($f['c'], $id, ['follow_up_at' => '2027-02-01 10:00:00'] + $d, $f['sa']); assert_eq(0, $done(), 'new date is open');
    $p = DB::insert('projects', ['name' => 'Safesave internal', 'status' => 'active', 'manager_id' => $f['sa'], 'created_by' => $f['sa'], 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]); \Modules\Projects\Services\ProjectAccess::flush();
    $in = ['type' => 'call', 'title' => 'Internal call', 'occurred_at' => date('Y-m-d\TH:i'), 'follow_up_at' => '2027-01-10T10:00'];
    http('POST', '/projects/'.$p.'/activities', $in); $id = (int) DB::value('SELECT MAX(id) FROM client_activities');
    DB::update('client_activities', ['follow_up_done' => 1], 'id=?', [$id]);
    http('POST', '/projects/'.$p.'/activities/'.$id, ['follow_up_at' => '2027-03-01T10:00'] + $in); assert_eq('2027-03-01 10:00:00', DB::value('SELECT follow_up_at FROM client_activities WHERE id=?', [$id])); assert_eq(0, $done()); },

  'invoices: paid or cancelled meanwhile = an old edit page changes nothing; a total too large for the books is refused' => function () {
    $f = ss_fx(); $id = ss_invoice($f['c']); $doc = DB::find('invoices', $id);
    $in = ss_doc('invoice', $f['c'], ['items' => [['description' => 'Less', 'quantity' => '1', 'unit_price' => '5', 'tax_rate' => '0']]]);
    DB::update('invoices', ['status' => 'cancelled'], 'id=?', [$id]);
    assert_throws(ValidationException::class, fn () => Documents::update(ss_u(), 'invoice', $doc, $in)); assert_eq(1000.0, (float) DB::value('SELECT total FROM invoices WHERE id=?', [$id]));
    assert_throws(ValidationException::class, fn () => Finance::totals([['amount' => 999999999999.0, 'tax_rate' => 18]], 0)); },

  'quotation converted meanwhile: neither its lines nor its status change any more' => function () {
    $f = ss_fx(); http('POST', '/quotations', ss_doc('quotation', $f['c'])); $id = (int) DB::value('SELECT MAX(id) FROM quotations'); $doc = DB::find('quotations', $id);
    $in = ss_doc('quotation', $f['c'], ['items' => [['description' => 'More', 'quantity' => '1', 'unit_price' => '9000', 'tax_rate' => '0']]]);
    DB::update('quotations', ['invoice_id' => ss_invoice($f['c'])], 'id=?', [$id]);
    assert_throws(ValidationException::class, fn () => Documents::update(ss_u(), 'quotation', $doc, $in)); assert_throws(ValidationException::class, fn () => Documents::quoteStatus($doc, 'rejected'));
    assert_eq(1000.0, (float) DB::value('SELECT total FROM quotations WHERE id=?', [$id])); assert_eq($doc['status'], DB::value('SELECT status FROM quotations WHERE id=?', [$id])); },

  'numbers: a shorter prefix does not read the year of the old one as a number' => function () {
    $f = ss_fx(); $old = Settings::get('crm.invoice_prefix');
    Settings::set('crm.invoice_prefix', 'SSV-2026-'); $a = ss_invoice($f['c']); $b = ss_invoice($f['c']);
    Settings::set('crm.invoice_prefix', 'SSV-'); $c = ss_invoice($f['c']); $d = ss_invoice($f['c']); Settings::set('crm.invoice_prefix', $old ?? 'INV-');
    assert_eq(['SSV-2026-00001', 'SSV-2026-00002', 'SSV-00001', 'SSV-00002'], array_map(static fn ($i) => DB::value('SELECT number FROM invoices WHERE id=?', [$i]), [$a, $b, $c, $d])); },

  'impossible dates and page numbers in the address are ignored' => function () {
    $f = ss_fx();
    foreach (['/invoices?from=2026-02-31&to=2026-13-45', '/invoices?q[]=x&from[]=1', '/clients/'.$f['c'].'?jp=99999999999999999999'] as $u) { assert_eq(200, http('GET', $u)->status(), $u); } },
];
