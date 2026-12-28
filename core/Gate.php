<?php
namespace Core;

/**
 * Role-based permission checks. Super Admin implicitly holds every permission. A person has one main role (users.role_id) and may have
 * extra roles (user_roles, e.g. Manager + HR): the permissions of all of them add up.
 */
final class Gate {
  private static array $perms = [];
  private static ?array $extra = null;

  /** Extra roles of a user: role id => [slug, name]. All of them are read once and cached, so checks cost no query. */
  public static function extraRoles(int $uid): array {
    if (self::$extra === null) {
      $all = Cache::get('user_roles');
      if (!is_array($all)) {
        try { $all = []; foreach (DB::all("SELECT ur.user_id, r.id, r.slug, r.name FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE r.slug<>'super_admin' ORDER BY r.id") as $r) { $all[(int) $r['user_id']][(int) $r['id']] = [$r['slug'], $r['name']]; } Cache::put('user_roles', $all, 3600); }
        catch (\PDOException) { $all = []; } /* the table arrives with the update that brings this code */ }
      self::$extra = $all; }
    return self::$extra[$uid] ?? []; }

  /** Does the user have this role, as main or extra role? */
  public static function hasRole(?array $user, string $slug): bool {
    return $user && (($user['role_slug'] ?? '') === $slug || in_array($slug, array_column(self::extraRoles((int) ($user['id'] ?? 0)), 0), true)); }

  /** "Manager, HR": main role name plus the extra ones. */
  public static function roleNames(array $user): string { return implode(', ', array_filter([$user['role_name'] ?? '', ...array_column(self::extraRoles((int) ($user['id'] ?? 0)), 1)])); }

  /** Set the extra roles (the main role and Super Admin are ignored); true when something changed. */
  public static function setExtraRoles(int $uid, int $main, array $ids): bool {
    $ids = array_values(array_diff(array_unique(array_map('intval', $ids)), [$main]));
    $sa = (int) DB::value("SELECT id FROM roles WHERE slug='super_admin'");
    $new = $ids && $main !== $sa ? array_map('intval', DB::column('SELECT id FROM roles WHERE id<>? AND id IN '.DB::in($ids).' ORDER BY id', [$sa, ...$ids])) : [];
    $old = array_map('intval', DB::column('SELECT role_id FROM user_roles WHERE user_id=? ORDER BY role_id', [$uid]));
    if ($new === $old) { return false; }
    DB::transaction(static function () use ($uid, $new): void { DB::delete('user_roles', 'user_id=?', [$uid]); if ($new) { DB::insertMany('user_roles', array_map(static fn ($r) => ['user_id' => $uid, 'role_id' => $r], $new)); } });
    self::flushExtra(); return true; }

  public static function flushExtra(): void { self::$extra = null; Cache::forget('user_roles'); }

  /** SQL condition "holds this permission through any role" (one ? for the permission) for users alias $u joined with roles alias $r. */
  public static function holdsSql(string $u = 'u', string $r = 'r'): string { return "($r.slug='super_admin' OR EXISTS (SELECT 1 FROM role_permissions rph WHERE rph.permission=? AND (rph.role_id=$u.role_id OR rph.role_id IN (SELECT urh.role_id FROM user_roles urh WHERE urh.user_id=$u.id))))"; }

  /** SQL condition "has the role alias $r as main or extra role" for users alias $u. */
  public static function roleSql(string $u = 'u', string $role = 'r.id'): string { return "($u.role_id=$role OR EXISTS (SELECT 1 FROM user_roles urr WHERE urr.user_id=$u.id AND urr.role_id=$role))"; }

  public static function permissionsFor(int $roleId): array {
    return self::$perms[$roleId] ??= Cache::remember('perms_role_'.$roleId, 3600, static fn () => array_fill_keys(DB::column('SELECT permission FROM role_permissions WHERE role_id=?', [$roleId]), true)); }

  public static function allows(string $perm, ?array $user = null): bool {
    $user ??= Auth::user();
    if (!$user) { return false; }
    if (!Features::permEnabled($perm)) { return false; }
    /* manifest 'own_only' (personal notes): nobody logged in as this person may use it, Super Admin rights included */
    if (Auth::impersonator() && !empty(Modules::get((string) strstr($perm, '.', true))['own_only'])) { return false; }
    if ($user['role_slug'] === 'super_admin') { return true; }
    $mod = strstr($perm, '.', true);
    if ($mod && Modules::exists($mod) && !Modules::enabled($mod)) { return false; }
    if (isset(self::permissionsFor((int) $user['role_id'])[$perm])) { return true; }
    foreach (self::extraRoles((int) ($user['id'] ?? 0)) as $rid => $x) { if (isset(self::permissionsFor($rid)[$perm])) { return true; } }
    return false; }

  public static function any(array $perms, ?array $user = null): bool {
    foreach ($perms as $p) { if (self::allows($p, $user)) { return true; } }
    return false; }

  public static function authorize(string $perm): void { if (!self::allows($perm)) { throw new HttpException(403, 'You do not have permission to perform this action.'); } }

  public static function flush(): void { self::$perms = []; self::flushExtra(); foreach (DB::column('SELECT id FROM roles') as $id) { Cache::forget('perms_role_'.$id); } }

  /** Users holding a permission (for notifications / approver lists). */
  public static function usersWith(string $perm): array {
    return DB::all("SELECT u.id, u.name, u.email FROM users u JOIN roles r ON r.id=u.role_id WHERE u.status='active' AND ".self::holdsSql(), [$perm]); } }
