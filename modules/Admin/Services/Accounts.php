<?php
namespace Modules\Admin\Services;
use Core\{Audit, Auth, Crypto, DB, Gate, HttpException, Mailer, Request, ValidationException, Validator};

/**
 * The account part of a person (name, sign-in email, roles, status, manager, password), shared by the employee form and the user form.
 * HR may manage non-admin accounts; only a Super Admin can create or edit Super Admins. Nobody else can give a role with more access
 * than their own, or change the sign-in email or password of someone who has one (Gate::roleAbove()).
 */
final class Accounts {
  private const LABELS = ['manager_id' => 'Reporting manager', 'whatsapp' => 'WhatsApp number', 'joined_on' => 'Joined on'];

  /** May the signed-in user manage this account? $u needs role_id. */
  public static function canEdit(array $u): bool { return Gate::allows('admin.users.manage') && (Auth::isSuperAdmin() || (int) $u['role_id'] !== self::superRole()); }

  private static function superRole(): int { return (int) DB::value("SELECT id FROM roles WHERE slug='super_admin'"); }

  public static function guard(?array $u, ?int $roleId = null): void {
    if (Auth::isSuperAdmin()) { return; }
    $sa = self::superRole();
    if (($u && (int) $u['role_id'] === $sa) || $roleId === $sa) { throw new HttpException(403, 'Only a Super Admin can manage Super Admin accounts.'); } }

  /** Roles this person has that give more access than the signed-in user has: id => name. They stay as they are, and so do the email and password. */
  public static function locked(array $u): array {
    if (Auth::isSuperAdmin()) { return []; }
    $has = [(int) $u['role_id'] => (string) DB::value('SELECT name FROM roles WHERE id=?', [$u['role_id']])] + array_map(static fn ($r) => $r[1], Gate::extraRoles((int) $u['id']));
    return array_filter($has, static fn ($id) => Gate::roleAbove((int) $id), ARRAY_FILTER_USE_KEY); }

  /** Choices of the account fields. The current reporting manager stays selectable after leaving (saving must not clear it). */
  public static function formData(?array $u): array {
    $roles = DB::pairs('SELECT id, name FROM roles ORDER BY id');
    if (!Auth::isSuperAdmin()) { $roles = array_filter($roles, static fn ($id) => !Gate::roleAbove((int) $id), ARRAY_FILTER_USE_KEY); }
    return ['roles' => $roles, 'managers' => DB::pairs("SELECT id, name FROM users WHERE status='active' OR id=? ORDER BY name", [(int) ($u['manager_id'] ?? 0)]),
      'has' => $u ? [(int) $u['role_id'], ...array_keys(Gate::extraRoles((int) $u['id']))] : [], 'locked' => $u ? self::locked($u) : []]; }

  /** Checked account fields of the request, for create() or save(): [columns, extra role ids, password]. */
  public static function input(Request $r, ?array $u): array {
    $id = $u ? (int) $u['id'] : 0;
    $d = Validator::make($r->all(), ['name' => 'required|max:150', 'email' => 'required|email|max:190|unique:users,email'.($id ? ",$id" : ''), 'phone' => 'nullable|phone', 'whatsapp' => 'nullable|phone', 'status' => 'required|in:active,inactive',
      'designation' => 'nullable|max:120', 'department' => 'nullable|max:120', 'manager_id' => 'nullable|integer|exists:users,id', 'employee_code' => 'nullable|max:40|unique:users,employee_code'.($id ? ",$id" : ''), 'joined_on' => 'nullable|date'], self::LABELS);
    [$d['role_id'], $extra] = self::pickedRoles($r, $u);
    $pass = (string) $r->input('password', '');
    if ($u) {
      $had = array_keys(Gate::extraRoles($id));
      if ($id === Auth::id() && ($d['role_id'] !== (int) $u['role_id'] || $d['status'] !== 'active' || (!Auth::isSuperAdmin() && (array_diff($extra, $had) || array_diff($had, $extra))))) { throw new HttpException(422, 'You cannot change your own roles or deactivate yourself.'); }
      if ((int) $d['manager_id'] === $id) { $d['manager_id'] = null; }
      if ($id !== Auth::id() && ($pass !== '' || strcasecmp($d['email'], $u['email']) !== 0) && self::locked($u)) {
        Audit::logLimited('access.denied', 'user', $id, ['area' => 'user.sign_in']);
        throw new ValidationException([$pass !== '' ? 'password' : 'email' => $u['name'].' has more access than you. Only a Super Admin can change their sign-in email or password.']); } }
    if ($pass !== '' && ($e = Auth::validatePassword($pass))) { throw new ValidationException(['password' => $e]); }
    return [$d, $extra, $pass]; }

  /** [main role id, extra role ids] from the Roles field. Super Admin always leads; otherwise the current main role stays while it is still chosen. */
  private static function pickedRoles(Request $r, ?array $u): array {
    $all = array_map('intval', DB::pairs('SELECT slug, id FROM roles')); $sa = $all['super_admin'];
    $ids = array_values(array_intersect(array_unique(array_map('intval', $r->arr('roles') ?: [$r->int('role_id')])), $all));
    if (!$ids) { throw new ValidationException(['roles' => 'Choose at least one role.']); }
    $locked = $u ? array_keys(self::locked($u)) : [];
    if (!in_array($sa, $ids, true) && (!$u || (int) $u['id'] !== Auth::id())) { /* own roles: refused in input() */
      foreach (array_diff($ids, $locked) as $x) { if (Gate::roleAbove($x)) { Audit::logLimited('access.denied', 'user', $u ? (int) $u['id'] : null, ['area' => 'user.roles', 'role_id' => $x]); throw new ValidationException(['roles' => 'This role has more access than you have. Ask a Super Admin to give it.']); } }
      $ids = array_values(array_unique([...$locked, ...$ids])); }
    $main = in_array($sa, $ids, true) ? $sa : ($u && in_array((int) $u['role_id'], $ids, true) ? (int) $u['role_id'] : $ids[0]);
    self::guard($u, $main);
    return [$main, array_values(array_diff($ids, [$main]))]; }

  /** New account from input(); without a password an invitation is emailed. Returns the user id. */
  public static function create(array $in): int {
    [$d, $extra, $pass] = $in; $now = date('Y-m-d H:i:s'); $invite = $pass === '';
    $id = DB::insert('users', $d + ['password_hash' => Auth::hash($invite ? bin2hex(random_bytes(24)) : $pass), 'created_at' => $now, 'updated_at' => $now]);
    Gate::setExtraRoles($id, $d['role_id'], $extra);
    if ($invite) { self::invite($id, $d['email'], $d['name']); }
    Audit::log('user.create', 'user', $id, ['role_id' => $d['role_id'], 'extra_roles' => array_keys(Gate::extraRoles($id)), 'invited' => $invite]);
    return $id; }

  /** Saves input() of an existing account; a new password, main role or status signs the person out. */
  public static function save(array $u, array $in): void {
    [$d, $extra, $pass] = $in; $id = (int) $u['id'];
    if ($pass !== '') { $d['password_hash'] = Auth::hash($pass); }
    DB::update('users', $d + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
    if ($pass !== '' || $d['status'] !== 'active' || (int) $d['role_id'] !== (int) $u['role_id']) { Auth::bumpSessions($id); }
    if ($pass !== '') { Auth::revokeDevices($id); }
    if ($pass !== '' || $d['status'] !== 'active') { Auth::revokeApps($id); }
    if ($pass !== '' || strcasecmp($d['email'], $u['email']) !== 0) { DB::delete('password_resets', 'user_id=?', [$id]); } /* links sent before, maybe to a wrong address */
    $roles = Gate::setExtraRoles($id, $d['role_id'], $extra);
    $changed = array_keys(array_diff_assoc(array_map('strval', array_intersect_key($d, $u)), array_map('strval', array_intersect_key($u, $d))));
    if ($changed || $roles || $pass !== '') { Audit::log('user.update', 'user', $id, ($roles ? ['extra_roles' => array_keys(Gate::extraRoles($id))] : []) + ['changed' => array_values(array_unique($pass !== '' ? [...$changed, 'password_hash'] : $changed))]); } }

  private static function invite(int $id, string $email, string $name): void {
    $token = Crypto::token(32);
    DB::insert('password_resets', ['user_id' => $id, 'token_hash' => hash('sha256', $token), 'expires_at' => date('Y-m-d H:i:s', time() + 7 * 86400), 'created_at' => date('Y-m-d H:i:s')]);
    $app = company_name();
    Mailer::queue($email, "You're invited to $app", Mailer::template("Welcome to $app", '<p>Hi '.e($name).',</p><p>An account has been created for you. Set your password to get started (link valid for 7 days).</p>', absolute_url('/reset-password/'.$token), 'Set my password'), $name); } }
