<?php
namespace Core;

/** In-app notifications with optional email. */
final class Notify {
  private static int $muted = 0;

  /** Run $fn with every notification (in-app and email) switched off, e.g. a bulk change the actor chose not to announce. Returns $fn's result. */
  public static function muted(callable $fn): mixed { self::$muted++; try { return $fn(); } finally { self::$muted--; } }
  public static function isMuted(): bool { return self::$muted > 0; }

  /** Email kinds (Settings, Emails & notifications: email.notify.<kind>, all off until switched on). The in-app notification is always sent. */
  public const KINDS = ['leave' => ['Leave', 'Requests, approvals, rejections, cancellations and reminders to HR.'], 'tasks' => ['Tasks & to-dos', 'Assigned, due, reviews and comments.'], 'projects' => ['Projects', 'Added to a project, change requests and status changes.'], 'time' => ['Time & attendance', 'Manual time approvals and rejected entries.'], 'work_reports' => ['Work reports', 'Submitted and reviewed reports.'], 'reimbursements' => ['Reimbursements', 'Claims submitted and reviewed.'], 'payroll' => ['Payroll & payslips', 'Draft runs and published payslips.'], 'hr' => ['HR processes & documents', 'Onboarding, exit, uploads and deletion requests.'], 'notices' => ['Team notes', 'New and changed team notes.'], 'meetings' => ['Meetings', 'Scheduled, rescheduled and cancelled meetings, notes.'], 'crm' => ['Clients & follow-ups', 'Follow-ups, overdue client actions.'], 'billing' => ['Invoices & quotations', 'Internal alerts about invoices and quotations.'], 'other' => ['Everything else', 'Any other notification.']];

  /** The kinds of switched-on features (settings page). */
  public static function kinds(): array {
    $f = ['leave' => 'leave', 'projects' => 'projects', 'time' => 'attendance', 'work_reports' => 'work_reports', 'reimbursements' => 'reimbursements', 'payroll' => 'payroll', 'hr' => 'employees', 'notices' => 'notices', 'meetings' => 'meetings', 'crm' => 'clients'];
    return array_filter(self::KINDS, static fn ($k) => match ($k) { 'tasks' => feature_on('todos') || feature_on('projects'), 'billing' => feature_on('invoices') || feature_on('quotations'), default => !isset($f[$k]) || feature_on($f[$k]) }, ARRAY_FILTER_USE_KEY); }

  /** The email kind of a notification, from the page it points to. */
  public static function kind(?string $url): string {
    $p = strtok((string) $url, '?#') ?: ''; $s = explode('/', trim($p, '/'));
    return match ($s[0] ?? '') {
      'hr' => match ($s[1] ?? '') { 'leave' => 'leave', default => 'hr' },
      'tasks', 'todos' => 'tasks', 'projects' => str_contains((string) $url, 'task=') ? 'tasks' : 'projects',
      'time', 'timesheets', 'attendance' => 'time', 'work-reports' => 'work_reports', 'reimbursements' => 'reimbursements',
      'payroll', 'payslips', 'my-pay' => 'payroll', 'meetings' => 'meetings', 'notices' => 'notices', 'clients', 'crm', 'leads' => 'crm', 'invoices', 'quotations' => 'billing', default => 'other' }; }

  /** Is the email copy of this kind switched on? */
  public static function emailOn(string $kind): bool { return Settings::bool('email.notifications', true) && Settings::bool('email.notify.'.$kind, false); }

  /** Notifications pointing at a page of a switched-off feature are not sent. $email: true = the kind follows the page, or name a kind. */
  public static function user(int $uid, string $title, string $body = '', ?string $url = null, bool|string $email = false, string $icon = 'bell'): void {
    if (self::$muted || ($url && !route_on($url))) { return; }
    DB::insert('notifications', ['user_id' => $uid, 'title' => mb_substr($title, 0, 190), 'body' => mb_substr($body, 0, 1000), 'url' => $url, 'icon' => $icon, 'created_at' => date('Y-m-d H:i:s')]);
    if ($email && self::emailOn(is_string($email) ? $email : self::kind($url)) && ($u = DB::first('SELECT name, email FROM users WHERE id=? AND status=\'active\'', [$uid]))) {
      Mailer::queue($u['email'], $title, Mailer::template($title, nl2br(e($body)), $url ? absolute_url($url) : null, 'View in '.app_name()), $u['name']); } }

  /** Notify every user holding a permission (e.g. approvers), except the actor. */
  public static function permission(string $perm, string $title, string $body = '', ?string $url = null, bool|string $email = false): void {
    if (self::$muted) { return; }
    foreach (Gate::usersWith($perm) as $u) { if ((int) $u['id'] !== Auth::id()) { self::user((int) $u['id'], $title, $body, $url, $email); } } } }
