<?php
namespace Modules\Hr\Services;
use Core\{Auth, DB, Gate, View};
use Modules\Admin\Services\Accounts;

/** The page of one person: everything about them under one header with the same section tabs (Login & security of your own page is /account). */
final class ProfilePage {
  public const TYPES = ['full_time' => 'Full-time', 'part_time' => 'Part-time', 'contract' => 'Contract', 'intern' => 'Intern', 'consultant' => 'Consultant'];

  public static function person(int $id): ?array {
    $u = DB::first('SELECT u.*, r.name AS role_name, r.slug AS role_slug, m.name AS manager_name FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN users m ON m.id=u.manager_id WHERE u.id=?', [$id]);
    unset($u['password_hash']);
    return $u; }

  public static function record(int $id): array { return DB::first('SELECT * FROM employee_profiles WHERE user_id=?', [$id]) ?? ['user_id' => $id, 'employment_type' => 'full_time']; }

  /** Pay is for the person and for payroll roles; other viewers of the profile do not get it at all. */
  public static function seesPay(int $id): bool { return feature_on('payroll') && ($id === Auth::id() || Gate::allows('payroll.manage') || Gate::allows('payroll.compensation.manage')); }

  /** Sections the signed-in user may open: key => [label, icon, address]. */
  public static function tabs(array $emp): array {
    $id = (int) $emp['id']; $self = $id === Auth::id(); $base = '/hr/employees/'.$id;
    $t = ['overview' => ['Details', 'user', $base], 'schedule' => [feature_on('leave') ? 'Work & leave' : 'Work hours', 'clock', $base.'?tab=schedule']];
    if (self::seesPay($id)) { $t['salary'] = ['Salary', 'wallet', $base.'?tab=salary']; }
    if (HrAccess::canViewDocuments($id)) { $t['documents'] = ['Documents', 'shield', $base.'?tab=documents']; }
    if (feature_on('notices') && (Gate::allows('notices.view') || Gate::allows('notices.manage'))) { $t['notices'] = ['Notices & guides', 'megaphone', $base.'?tab=notices']; }
    $t['checklists'] = ['Onboarding & exit', 'clipboard', $base.'?tab=checklists'];
    if ($self) { $t['account'] = ['Login & security', 'lock', '/account']; }
    elseif (Accounts::canEdit($emp)) { $t['login'] = ['Login & security', 'lock', $base.'?tab=login']; }
    return $t; }

  /** Page head, header card and section tabs. */
  public static function head(array $emp, array $prof, string $tab): string {
    $id = (int) $emp['id'];
    return View::partial('hr::employees/_head', ['emp' => $emp, 'prof' => $prof, 'tab' => $tab, 'tabs' => self::tabs($emp), 'self' => $id === Auth::id(), 'types' => self::TYPES, 'schedule' => LeaveService::scheduleFor($id), 'onLeave' => feature_on('leave') && LeaveService::onLeave($id, date('Y-m-d'))]); } }
