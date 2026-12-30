<?php
namespace Modules\Crm\Controllers;
use Core\{Controller, DB};
use Modules\Crm\Services\{ClientAccess, Documents};

/** Shared record-level scoping for every CRM controller. */
abstract class CrmController extends Controller {
  /** [sql, params] restricting a client-id column to clients the current user may see. */
  protected function scope(string $col = 'c.id'): array { return ClientAccess::where($this->user(), $col); }

  /** A visible client or 404 (hidden clients are indistinguishable from missing ones). */
  protected function client(int $id): array {
    if (!ClientAccess::canSee($this->user(), $id)) { $this->abort(404, 'Client not found.'); }
    return $this->findOr404('clients', $id); }

  /** Visible clients as id => label for selects. */
  protected function clientOptions(): array {
    [$w, $p] = $this->scope();
    return DB::pairs("SELECT c.id, CASE WHEN c.company IS NULL OR c.company='' THEN c.name ELSE CONCAT(c.company, ' (', c.name, ')') END FROM clients c WHERE $w AND c.status<>'inactive' ORDER BY COALESCE(NULLIF(c.company,''), c.name) LIMIT 2000", $p); }

  /** Load a quotation/invoice joined to its client, enforcing client visibility. */
  protected function doc(string $table, int $id): array { return Documents::find($this->user(), $table, $id) ?? $this->abort(404, 'Record not found.'); }

  /** Lookups for the quotation/invoice form. */
  protected function formLookups(int $project = 0): array {
    $clients = $this->clientOptions();
    return ['clients' => $clients, 'projects' => \Modules\Crm\Services\Finance::projects(array_map('intval', array_keys($clients)), $this->user(), $project), 'taxRate' => (float) setting('crm.default_tax_rate', 0), 'styles' => ['css/crm.css'], 'scripts' => ['js/crm.js']]; }

  protected function now(): string { return date('Y-m-d H:i:s'); }

  /* ---------- meeting transcripts attached from the Log activity dialog (Meetings feature) ---------- */

  /** Parsed transcript / notes posted with a Meeting entry, or null (feature off, no permission, other type, nothing attached). */
  protected function meetingInput(string $type): ?array {
    if ($type !== 'meeting' || !feature_on('meetings') || !$this->can('meetings.use') || !class_exists(\Modules\Meetings\Services\Attach::class)) { return null; }
    return \Modules\Meetings\Services\Attach::fromRequest($this->request, $this->user()); }

  /** Redirect to the existing log when the attached meeting was already logged (manual upload, email or Fireflies), else null. */
  protected function meetingDuplicate(array $doc, ?int $activityId): ?\Core\Response {
    $dup = \Modules\Meetings\Services\Attach::duplicateLog($doc, $this->user(), $activityId);
    if (!$dup) { return null; }
    $this->flash('This meeting is already logged as "'.$dup['title'].'". Opened the existing entry instead of creating a second one.', 'info');
    return $this->redirect($dup['url']); }

  /** Store the transcript on the saved entry; returns a short note for the flash message. */
  protected function meetingSave(array $doc, int $activityId, ?int $clientId, ?int $projectId): string { return \Modules\Meetings\Services\Attach::save($doc, $this->user(), $activityId, $clientId, $projectId); } }
