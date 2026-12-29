<?php
namespace Modules\Admin\Controllers;
use Core\{Storage, Audit, Auth, Controller, DB, Gate, Mailer, Modules, Response};

/**
 * User management. HR may manage non-admin users; only a Super Admin can create or edit Super Admins. Nobody else can give a role with
 * more access than their own, or change the sign-in email or password of someone who has one (Gate::roleAbove()).
 */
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

  public function create(): Response { return $this->view('admin::users/form', ['title' => 'Add user', 'u' => ['id' => null, 'status' => 'active', 'role_id' => null, 'manager_id' => null], 'styles' => ['css/admin.css'], 'scripts' => ['js/admin.js'], 'has' => []] + $this->lookups()); }

  public function edit(int $id): Response {
    $u = $this->findOr404('users', $id);
    $this->guardTarget($u);
    return $this->view('admin::users/form', ['title' => 'Edit '.$u['name'], 'u' => $u, 'styles' => ['css/admin.css'], 'scripts' => ['js/admin.js'], 'has' => [(int) $u['role_id'], ...array_keys(Gate::extraRoles($id))], 'locked' => $this->lockedRoles($u), 'hrLinks' => $this->hrLinks($id)] + $this->lookups((int) $u['manager_id'])); }

  /** Account | HR profile | Work & pay tab bar: only the pages the viewer can open. */
  private function hrLinks(int $id): array {
    if (!feature_on('employees') || !Modules::enabled('hr')) { return []; }
    $l = [];
    if ($this->can('hr.employees.manage')) { $l['hr'] = '/hr/employees/'.$id.'/edit'; $l['work'] = '/hr/employees/'.$id.'/edit#work'; }
    if ($this->can('hr.employees.view')) { $l['view'] = '/hr/employees/'.$id; }
    return $l; }

  /** $manager: the current reporting manager stays selectable after leaving (saving must not clear it). */
  private function lookups(?int $manager = null): array {
    $roles = Auth::isSuperAdmin() ? DB::pairs('SELECT id, name FROM roles ORDER BY id') : array_filter(DB::pairs('SELECT id, name FROM roles ORDER BY id'), static fn ($id) => !Gate::roleAbove((int) $id), ARRAY_FILTER_USE_KEY);
    return ['roles' => $roles, 'managers' => DB::pairs("SELECT id, name FROM users WHERE status='active' OR id=? ORDER BY name", [(int) $manager])]; }

  /** Roles this person has that give more access than the signed-in user has: id => name. They stay as they are, and so do the email and password. */
  private function lockedRoles(array $u): array {
    if (Auth::isSuperAdmin()) { return []; }
    $has = [(int) $u['role_id'] => (string) DB::value('SELECT name FROM roles WHERE id=?', [$u['role_id']])] + array_map(static fn ($r) => $r[1], Gate::extraRoles((int) $u['id']));
    return array_filter($has, static fn ($id) => Gate::roleAbove((int) $id), ARRAY_FILTER_USE_KEY); }

  private function guardTarget(?array $u, ?int $roleId = null): void {
    if (Auth::isSuperAdmin()) { return; }
    $sa = (int) DB::value("SELECT id FROM roles WHERE slug='super_admin'");
    if (($u && (int) $u['role_id'] === $sa) || $roleId === $sa) { $this->abort(403, 'Only a Super Admin can manage Super Admin accounts.'); } }

  private function rules(?int $id): array {
    return ['name' => 'required|max:150', 'email' => 'required|email|max:190|unique:users,email'.($id ? ",$id" : ''), 'phone' => 'nullable|phone', 'whatsapp' => 'nullable|phone', 'status' => 'required|in:active,inactive',
      'designation' => 'nullable|max:120', 'department' => 'nullable|max:120', 'manager_id' => 'nullable|integer|exists:users,id', 'employee_code' => 'nullable|max:40|unique:users,employee_code'.($id ? ",$id" : ''), 'joined_on' => 'nullable|date']; }

  /** [main role id, extra role ids] from the Roles field. Super Admin always leads; otherwise the current main role stays while it is still chosen. */
  private function pickedRoles(?array $u): array {
    $all = array_map('intval', DB::pairs('SELECT slug, id FROM roles')); $sa = $all['super_admin'];
    $ids = array_values(array_intersect(array_unique(array_map('intval', $this->request->arr('roles') ?: [$this->request->int('role_id')])), $all));
    if (!$ids) { throw new \Core\ValidationException(['roles' => 'Choose at least one role.']); }
    $locked = $u ? array_keys($this->lockedRoles($u)) : [];
    if (!in_array($sa, $ids, true) && (!$u || (int) $u['id'] !== Auth::id())) { /* own roles: refused in update() */
      foreach (array_diff($ids, $locked) as $r) { if (Gate::roleAbove($r)) { Audit::logLimited('access.denied', 'user', $u ? (int) $u['id'] : null, ['area' => 'user.roles', 'role_id' => $r]); throw new \Core\ValidationException(['roles' => 'This role has more access than you have. Ask a Super Admin to give it.']); } }
      $ids = array_values(array_unique([...$locked, ...$ids])); }
    $main = in_array($sa, $ids, true) ? $sa : ($u && in_array((int) $u['role_id'], $ids, true) ? (int) $u['role_id'] : $ids[0]);
    $this->guardTarget($u, $main);
    return [$main, array_values(array_diff($ids, [$main]))]; }

  public function store(): Response {
    $d = $this->validate($this->rules(null), ['manager_id' => 'Reporting manager', 'whatsapp' => 'WhatsApp number']);
    [$d['role_id'], $extra] = $this->pickedRoles(null);
    $pass = (string) $this->request->input('password', '');
    $invite = $pass === '';
    if (!$invite && ($e = Auth::validatePassword($pass))) { throw new \Core\ValidationException(['password' => $e]); }
    $now = date('Y-m-d H:i:s');
    $id = DB::insert('users', $d + ['password_hash' => Auth::hash($invite ? bin2hex(random_bytes(24)) : $pass), 'created_at' => $now, 'updated_at' => $now]);
    Gate::setExtraRoles($id, $d['role_id'], $extra);
    if ($invite) { $this->sendInvite($id); }
    Audit::log('user.create', 'user', $id, ['role_id' => $d['role_id'], 'extra_roles' => array_keys(Gate::extraRoles($id)), 'invited' => $invite]);
    $this->flash($invite ? 'User created and invitation email queued.' : 'User created.');
    return $this->redirect('/admin/users'); }

  public function update(int $id): Response {
    $u = $this->findOr404('users', $id);
    $d = $this->validate($this->rules($id), ['manager_id' => 'Reporting manager', 'whatsapp' => 'WhatsApp number']);
    [$d['role_id'], $extra] = $this->pickedRoles($u);
    $had = array_keys(Gate::extraRoles($id));
    if ($id === Auth::id() && ($d['role_id'] !== (int) $u['role_id'] || $d['status'] !== 'active' || (!Auth::isSuperAdmin() && (array_diff($extra, $had) || array_diff($had, $extra))))) { $this->abort(422, 'You cannot change your own roles or deactivate yourself.'); }
    if ((int) $d['manager_id'] === $id) { $d['manager_id'] = null; }
    $pass = (string) $this->request->input('password', '');
    if ($id !== Auth::id() && ($pass !== '' || strcasecmp($d['email'], $u['email']) !== 0) && $this->lockedRoles($u)) {
      Audit::logLimited('access.denied', 'user', $id, ['area' => 'user.sign_in']);
      throw new \Core\ValidationException([$pass !== '' ? 'password' : 'email' => $u['name'].' has more access than you. Only a Super Admin can change their sign-in email or password.']); }
    if ($pass !== '') {
      if ($e = Auth::validatePassword($pass)) { throw new \Core\ValidationException(['password' => $e]); }
      $d['password_hash'] = Auth::hash($pass); }
    DB::update('users', $d + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
    if ($pass !== '' || $d['status'] !== 'active' || (int) $d['role_id'] !== (int) $u['role_id']) { Auth::bumpSessions($id); }
    if ($pass !== '') { Auth::revokeDevices($id); }
    if ($pass !== '' || strcasecmp($d['email'], $u['email']) !== 0) { DB::delete('password_resets', 'user_id=?', [$id]); } /* links sent before, maybe to a wrong address */
    $roles = Gate::setExtraRoles($id, $d['role_id'], $extra);
    Audit::log('user.update', 'user', $id, ($roles ? ['extra_roles' => array_keys(Gate::extraRoles($id))] : []) + ['changed' => array_keys(array_diff_assoc(array_map('strval', array_intersect_key($d, $u)), array_map('strval', array_intersect_key($u, $d))))]);
    $this->flash('User updated.');
    return $this->redirect('/admin/users'); }

  public function toggleStatus(int $id): Response {
    $u = $this->findOr404('users', $id);
    $this->guardTarget($u);
    if ($id === Auth::id()) { $this->abort(422, 'You cannot deactivate yourself.'); }
    $new = $u['status'] === 'active' ? 'inactive' : 'active';
    DB::update('users', ['status' => $new], 'id=?', [$id]);
    Auth::bumpSessions($id);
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
    $this->guardTarget($u);
    Auth::unlock($id);
    Audit::log('user.unlock', 'user', $id);
    $this->flash($u['name'].' can sign in again.');
    return $this->back(); }

  public function revokeSessions(int $id): Response {
    $u = $this->findOr404('users', $id);
    $this->guardTarget($u);
    Auth::bumpSessions($id);
    $dev = Auth::revokeDevices($id);
    Audit::log('user.sessions_revoked', 'user', $id, ['devices' => $dev]);
    $this->flash('All sessions for this user were signed out.');
    return $this->back(); }

  private function sendInvite(int $id): void {
    $u = DB::find('users', $id);
    $token = \Core\Crypto::token(32);
    DB::insert('password_resets', ['user_id' => $id, 'token_hash' => hash('sha256', $token), 'expires_at' => date('Y-m-d H:i:s', time() + 7 * 86400), 'created_at' => date('Y-m-d H:i:s')]);
    $app = company_name();
    Mailer::queue($u['email'], "You're invited to $app", Mailer::template("Welcome to $app", '<p>Hi '.e($u['name']).',</p><p>An account has been created for you. Set your password to get started (link valid for 7 days).</p>', absolute_url('/reset-password/'.$token), 'Set my password'), $u['name']); } }
