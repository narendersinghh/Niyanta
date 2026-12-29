<?php
namespace Modules\Crm\Services;
use Core\{Audit, DB, Mailer, ValidationException, Validator};

/** Quotation & invoice writes shared by the web controllers and the MCP tools: input, create, update, send (status) and the invoice e-mail. Totals always come from Finance. */
final class Documents {
  /** A quotation / invoice joined to its client (and project name), when $u may see the client; else null. */
  public static function find(array $u, string $table, int $id): ?array {
    [$w, $p] = ClientAccess::where($u, 'd.client_id');
    $proj = feature_on('projects') ? ', pr.name AS project_name' : ', NULL AS project_name';
    $join = feature_on('projects') ? ' LEFT JOIN projects pr ON pr.id=d.project_id' : '';
    return DB::first('SELECT d.*, c.name AS client_name, c.company AS client_company, c.email AS client_email'.$proj.' FROM '.DB::id($table).' d JOIN clients c ON c.id=d.client_id'.$join.' WHERE d.id=? AND '.$w, [$id, ...$p]); }

  /** Validated header + items with totals recalculated on the server: [columns, items]. $in['items'] = [[description, quantity, unit_price, tax_rate]]. */
  public static function input(array $u, string $kind, array $in): array {
    $rules = ['client_id' => 'required|integer', 'project_id' => 'nullable|integer', 'title' => 'nullable|max:190', 'issue_date' => 'required|date', 'currency' => 'nullable|regex:/^[A-Za-z]{3}$/', 'discount' => 'nullable|numeric|min:0', 'notes' => 'nullable|max:5000', 'terms' => 'nullable|max:5000'];
    $rules += $kind === 'invoice' ? ['due_date' => 'nullable|date'] : ['valid_until' => 'nullable|date'];
    $d = Validator::make($in, $rules, ['client_id' => 'Client', 'project_id' => 'Project', 'valid_until' => 'Valid until']);
    if (!ClientAccess::canSee($u, (int) $d['client_id'])) { throw new ValidationException(['client_id' => 'Choose one of your clients.']); }
    if ($d['project_id'] && !isset(Finance::projects([(int) $d['client_id']])[(int) $d['project_id']])) { throw new ValidationException(['project_id' => 'That project does not belong to the selected client.']); }
    $d['project_id'] = $d['project_id'] ?: null;
    $end = $kind === 'invoice' ? 'due_date' : 'valid_until';
    if ($d[$end] && $d[$end] < $d['issue_date']) { throw new ValidationException([$end => ($kind === 'invoice' ? 'Due date' : 'Valid until').' cannot be before the issue date.']); }
    $items = Finance::items(is_array($in['items'] ?? null) ? $in['items'] : []);
    $t = Finance::totals($items, $d['discount']);
    $d['currency'] = strtoupper((string) ($d['currency'] ?: setting('general.currency_code', 'INR')));
    unset($d['discount']);
    return [$t + $d, $items]; }

  /** New draft quotation / invoice (numbered race-safely); returns its id. */
  public static function create(array $u, string $kind, array $in): int {
    [$d, $items] = self::input($u, $kind, $in);
    [$table, $itemTable, $fk] = self::tables($kind);
    $uid = (int) $u['id']; $now = date('Y-m-d H:i:s');
    $id = Finance::numbered(static function () use ($d, $items, $kind, $table, $itemTable, $fk, $uid, $now) {
      $id = DB::insert($table, $d + ['number' => Finance::nextNumber($table, Finance::prefix($kind)), 'status' => 'draft', 'created_by' => $uid, 'created_at' => $now, 'updated_at' => $now] + ($kind === 'invoice' ? ['amount_paid' => 0] : []));
      Finance::saveItems($itemTable, $fk, $id, $items);
      return $id; });
    Audit::log('crm.'.$kind.'.create', $kind, $id, ['client_id' => $d['client_id'], 'total' => $d['total']]);
    return $id; }

  /** Update $doc (a row from find(); callers check it is still editable). Invoices keep their payments consistent. */
  public static function update(array $u, string $kind, array $doc, array $in): void {
    [$d, $items] = self::input($u, $kind, $in);
    $id = (int) $doc['id'];
    if ($kind === 'invoice') {
      if ((float) $doc['amount_paid'] > 0 && (int) $d['client_id'] !== (int) $doc['client_id']) { throw new ValidationException(['client_id' => 'The client cannot be changed after payments were recorded.']); }
      DB::transaction(static function () use ($id, $d, $items) {
        $inv = DB::first('SELECT status, amount_paid FROM invoices WHERE id=? FOR UPDATE', [$id]); $paid = (float) ($inv['amount_paid'] ?? 0);
        if (!$inv || in_array($inv['status'], ['paid', 'cancelled'], true)) { throw new ValidationException(['items' => 'This invoice was paid or cancelled meanwhile and can no longer be edited.']); }
        if ($d['total'] + 0.004 < $paid) { throw new ValidationException(['items' => 'The new total ('.money($d['total']).') is lower than the amount already paid ('.money($paid).').']); }
        DB::update('invoices', $d + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
        DB::update('payments', ['client_id' => $d['client_id']], 'invoice_id=?', [$id]);
        Finance::saveItems('invoice_items', 'invoice_id', $id, $items);
        Finance::refreshInvoice($id); }); }
    else {
      DB::transaction(static function () use ($id, $d, $items) {
        self::openQuote($id);
        DB::update('quotations', $d + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
        Finance::saveItems('quotation_items', 'quotation_id', $id, $items); }); }
    Audit::log('crm.'.$kind.'.update', $kind, $id, ['total' => $d['total']]); }

  /** Lock a quotation (inside a transaction); refused when it became an invoice meanwhile, so the two never differ. */
  private static function openQuote(int $id): void { if (DB::value('SELECT invoice_id FROM quotations WHERE id=? FOR UPDATE', [$id])) { throw new ValidationException(['items' => 'This quotation was converted to an invoice meanwhile. Nothing was changed.']); } }

  /** Quotation status change (Mark as sent / accepted / ...); callers check the status is valid and the quotation not converted. */
  public static function quoteStatus(array $doc, string $s): void {
    DB::transaction(static function () use ($doc, $s): void { self::openQuote((int) $doc['id']); DB::update('quotations', ['status' => $s, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [(int) $doc['id']]); });
    Audit::log('crm.quotation.status', 'quotation', (int) $doc['id'], ['from' => $doc['status'], 'to' => $s]); }

  /** Mark a draft invoice as sent (sent / partial / paid / overdue from its payments and due date). Returns the new status, or null when it was not a draft. */
  public static function markSent(int $id): ?string {
    $st = DB::transaction(static function () use ($id) {
      $inv = DB::first('SELECT * FROM invoices WHERE id=? FOR UPDATE', [$id]);
      if (!$inv || $inv['status'] !== 'draft') { return null; }
      $s = Finance::statusFor('sent', (float) $inv['total'], (float) $inv['amount_paid'], $inv['due_date']);
      DB::update('invoices', ['status' => $s, 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
      return $s; });
    if ($st !== null) { Audit::log('crm.invoice.sent', 'invoice', $id, ['status' => $st]); }
    return $st; }

  /** Recipient for the invoice e-mail: the client's e-mail, else its primary contact's. */
  public static function contactEmail(int $clientId): ?string {
    return DB::value("SELECT COALESCE(NULLIF(c.email,''), (SELECT cc.email FROM client_contacts cc WHERE cc.client_id=c.id AND cc.email IS NOT NULL AND cc.email<>'' ORDER BY cc.is_primary DESC, cc.id LIMIT 1)) FROM clients c WHERE c.id=?", [$clientId]) ?: null; }

  /** Queue the invoice e-mail with a signed PDF link (no attachment); a draft becomes sent and the client journey records it. $in: to, message. Returns the recipient. */
  public static function emailInvoice(array $u, array $doc, array $in): string {
    if ($doc['status'] === 'cancelled') { throw new ValidationException(['to' => 'Cancelled invoices cannot be e-mailed.']); }
    $d = Validator::make($in, ['to' => 'required|email|max:190', 'message' => 'nullable|max:2000'], ['to' => 'Recipient']);
    $id = (int) $doc['id'];
    $link = absolute_url('/shared/invoice/'.$id.'/'.Finance::shareToken($doc));
    $bal = max(0, (float) $doc['total'] - (float) $doc['amount_paid']);
    $body = '<p>Hello '.e($doc['client_company'] ?: $doc['client_name']).',</p>'.($d['message'] ? '<p>'.nl2br(e($d['message'])).'</p>' : '<p>Please find your invoice <b>'.e($doc['number']).'</b> below.</p>')
      .'<table style="border-collapse:collapse;margin:12px 0"><tr><td style="padding:4px 16px 4px 0;color:#777">Invoice</td><td><b>'.e($doc['number']).'</b></td></tr><tr><td style="padding:4px 16px 4px 0;color:#777">Total</td><td>'.e(money($doc['total'])).'</td></tr><tr><td style="padding:4px 16px 4px 0;color:#777">Balance due</td><td><b>'.e(money($bal)).'</b></td></tr><tr><td style="padding:4px 16px 4px 0;color:#777">Due date</td><td>'.e(fdate($doc['due_date'])).'</td></tr></table>';
    Mailer::queue($d['to'], 'Invoice '.$doc['number'].' from '.company_name(), Mailer::template('Invoice '.$doc['number'], $body, $link, 'Download invoice (PDF)'), $doc['client_company'] ?: $doc['client_name']);
    $uid = (int) $u['id'];
    DB::transaction(static function () use ($id, $doc, $d, $uid) {
      $now = date('Y-m-d H:i:s');
      if ($doc['status'] === 'draft') { $inv = DB::first('SELECT * FROM invoices WHERE id=? FOR UPDATE', [$id]); DB::update('invoices', ['status' => Finance::statusFor('sent', (float) $inv['total'], (float) $inv['amount_paid'], $inv['due_date']), 'updated_at' => $now], 'id=?', [$id]); }
      DB::insert('client_activities', ['client_id' => $doc['client_id'], 'project_id' => $doc['project_id'], 'type' => 'email', 'title' => 'Invoice '.$doc['number'].' e-mailed', 'body' => 'Sent to '.$d['to'], 'is_internal' => 0, 'occurred_at' => $now, 'user_id' => $uid, 'created_at' => $now]); });
    Audit::log('crm.invoice.email', 'invoice', $id, ['to' => $d['to']]);
    return $d['to']; }

  /** [table, item table, item foreign key] of a document kind. */
  private static function tables(string $kind): array { return $kind === 'invoice' ? ['invoices', 'invoice_items', 'invoice_id'] : ['quotations', 'quotation_items', 'quotation_id']; } }
