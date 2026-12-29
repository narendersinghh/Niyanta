<?php
namespace Modules\Admin\Controllers;
use Core\{Storage, Audit, Auth, Controller, DB, Gate, Modules, Response};
use Modules\Admin\Services\Accounts;

/** Users & access: the list, the account form (when HR records are off) and account actions. The rules are in Services\Accounts. */
final class UserController extends Controller {
  public function index(): Response {
    $q = $this->request->str('q'); $role = $this->request->int('role'); $status = $this->request->str('status');
    $sql = 'SELECT u.id, u.name, u.email, u.phone, u.status, u.failed_logins, u.locked_until, u.avatar, u.designation, u.department, u.last_login_at, r.name AS role_name, r.slug AS role_slug, m.name AS manager_name FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN users m ON m.id=u.manager_id WHERE 1=1';
    $p = [];
    if ($q !== '') { $sql .= ' AND (u.name LIKE ? OR u.email LIKE ? OR u.employee_code LIKE ?)'; array_push($p, DB::like($q), DB::like($q), DB::like($q)); }
    if ($role) { $sql .= ' AND '.Gate::roleSql('u', '?'); array_push($p, $role, $role); }
    if (in_array($status, ['active', 'inactive', 'invited'], true)) { $sql .= ' AND u.status=?'; $p[] = $status; }
    $page = DB::paginate($sql.' ORDER BY u.status=\'active\' DESC, u.name', $p, 20);
    $roleStats = DB::all("SELECT r.id, r.name, r.slug, COUNT(u.id) AS n FROM roles r LEFT JOIN users u ON u.status<>'inactive' AND ".Gate::roleSql()." GROUP BY r.id, r.name, r.slug ORDER BY r.id");
    return $this->view('admin::users/index', ['title' => 'Users', 'p' => $page, 'roles' => array_column($roleStats, 'name', 'id'), 'roleStats' => $roleStats, 'total' => (int) DB::value("SELECT COUNT(*) FROM users WHERE status<>'inactive'"), 'f' => ['q' => $q, 'role' => $role, 'status' => $status], 'styles' => ['css/admin.css'], 'scripts' => ['js/admin.js']]); }

  /** One form for everything about a person: the employee form, for those who may edit HR records too. */
  private function employeeForm(string $path): ?Response { return feature_on('employees') && Modules::enabled('hr') && $this->can('hr.employees.manage') ? $this->redirect('/hr/employees/'.$path) : null; }

  public function create(): Response { return $this->employeeForm('create') ?? $this->form('Add user', null); }

  public function edit(int $id): Response {
    $u = $this->findOr404('users', $id);
    Accounts::guard($u);
    return $this->employeeForm($id.'/edit') ?? $this->form('Edit '.$u['name'], $u); }

  private function form(string $title, ?array $u): Response { return $this->view('admin::users/form', ['title' => $title, 'u' => $u ?? ['id' => null, 'status' => 'active'], 'styles' => ['css/admin.css'], 'scripts' => ['js/admin.js']] + Accounts::formData($u)); }

  public function store(): Response {
    $in = Accounts::input($this->request, null);
    DB::transaction(static fn () => Accounts::create($in));
    $this->flash($in[2] === '' ? 'User created and invitation email queued.' : 'User created.');
    return $this->redirect('/admin/users'); }

  public function update(int $id): Response {
    $u = $this->findOr404('users', $id);
    $in = Accounts::input($this->request, $u);
    DB::transaction(static fn () => Accounts::save($u, $in));
    $this->flash('User updated.');
    return $this->redirect('/admin/users'); }

  public function toggleStatus(int $id): Response {
    $u = $this->findOr404('users', $id);
    Accounts::guard($u);
    if ($id === Auth::id()) { $this->abort(422, 'You cannot deactivate yourself.'); }
    $new = $u['status'] === 'active' ? 'inactive' : 'active';
    DB::update('users', ['status' => $new], 'id=?', [$id]);
    Auth::bumpSessions($id); if ($new !== 'active') { Auth::revokeApps($id); }
    Audit::log('user.status', 'user', $id, ['status' => $new]);
    $this->flash("User marked $new.");
    return $this->back(); }

  /**
   * Permanently delete a user (Super Admin only). Their own records (attendance, time, leave, claims, files, screenshots) go
   * with them; refused for yourself, the last Super Admin and anyone with payslips (payroll history must be kept: deactivate instead).
   */
  public function destroy(int $id): Response {
    $u = $this->findOr404('users', $id);
    if ($id === Auth::id()) { $this->abort(422, 'You cannot delete your own account.'); }
    $sa = (int) DB::value("SELECT id FROM roles WHERE slug='super_admin'");
    if ((int) $u['role_id'] === $sa && (int) DB::value("SELECT COUNT(*) FROM users WHERE role_id=? AND status='active' AND id<>?", [$sa, $id]) === 0) { $this->abort(422, 'This is the last Super Admin and cannot be deleted.'); }
    if ($this->request->str('confirm') !== 'DELETE') { $this->flash('Type DELETE to confirm.', 'error'); return $this->back(); }
    $has = static fn (string $t): bool => (bool) DB::value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$t]);
    if ($has('payslips') && DB::value('SELECT 1 FROM payslips WHERE user_id=? LIMIT 1', [$id])) { $this->flash($u['name'].' has payslips that must be kept for payroll records. Deactivate the account instead.', 'error'); return $this->back(); }
    $files = DB::column("SELECT id FROM files WHERE entity_type IN ('employee','user') AND entity_id=?", [$id]);
    $shots = $has('screenshots') ? DB::column('SELECT disk_path FROM screenshots WHERE user_id=?', [$id]) : [];
    DB::transaction(static function () use ($id, $files): void {
      foreach ($files as $f) { Storage::remove((int) $f); }
      DB::delete('users', 'id=?', [$id]); });
    foreach ($shots as $rel) { $p = Storage::path((string) $rel); if (is_file($p)) { @unlink($p); } }
    Auth::bumpSessions($id);
    Audit::log('user.delete', 'user', $id, ['name' => $u['name'], 'email' => $u['email']]);
    $this->flash($u['name'].' was deleted.');
    return $this->redirect('/admin/users'); }

  public function unlock(int $id): Response {
    $u = $this->findOr404('users', $id);
    Accounts::guard($u);
    Auth::unlock($id);
    Audit::log('user.unlock', 'user', $id);
    $this->flash($u['name'].' can sign in again.');
    return $this->back(); }

  public function revokeSessions(int $id): Response {
    $u = $this->findOr404('users', $id);
    Accounts::guard($u);
    Auth::bumpSessions($id);
    $dev = Auth::revokeDevices($id); $apps = Auth::revokeApps($id);
    Audit::log('user.sessions_revoked', 'user', $id, ['devices' => $dev, 'ai_apps' => $apps]);
    $this->flash('All sessions for this user were signed out.');
    return $this->back(); } }
