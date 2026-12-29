<?php
namespace Core;

/** Session authentication with lockout, rate limiting and idle timeout. */
final class Auth {
  private static ?array $user = null;
  private static bool $loaded = false;
  /** The Super Admin behind the session while logged in as a team member (id, name), else null. */
  private static ?array $by = null;
  /** What only the person may do, never someone logged in as them: password, tokens, connected accounts and devices, monitoring consent, read confirmations and messages about documents (any method for private notes). */
  private const OWN = '#^(POST /(account/password|account/ai-apps/|oauth/|time/consent|time/desktop/connect|time/tokens/|hr/documents/\d+/contact$|hr/process-tasks/\d+/ack$|reports/my-notes/)|[A-Z]+ /(notes|meetings/(google|connections?))(/|$))#';

  public static function user(): ?array {
    if (self::$loaded) { return self::$user; }
    self::$loaded = true; self::$by = null;
    $id = (int) Session::get('uid', 0);
    if (!$id) { return null; }
    $idle = max(5, (int) Settings::get('security.session_idle_minutes', 10080)) * 60;
    $absolute = max(1, (int) Settings::get('security.session_absolute_hours', 168)) * 3600;
    if (time() - (int) Session::get('last_seen', 0) > $idle || time() - (int) Session::get('login_at', 0) > $absolute || Session::get('fp') !== self::fingerprint()) { self::logout(); return null; }
    $u = DB::first('SELECT u.*, r.slug AS role_slug, r.name AS role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.status=\'active\' LIMIT 1', [$id]);
    if ($u) { $u['role_name'] = Gate::roleNames($u); }
    $as = Session::get('as');
    if ($as) {
      /* logged in as a team member: only while the Super Admin behind it is still one, and signed in */
      $by = DB::first("SELECT u.id, u.name, u.session_version FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.status='active' AND r.slug='super_admin' LIMIT 1", [(int) $as['uid']]);
      if (!$by || (int) $by['session_version'] !== (int) $as['sv']) { self::logout(); return null; }
      if (!$u || (int) $u['session_version'] !== (int) Session::get('sv', -1)) { self::leaveUser(); return self::user(); } /* the member was deactivated or signed out everywhere meanwhile: back to the own account */
      self::$by = ['id' => (int) $by['id'], 'name' => $by['name']]; }
    if (!$u || (int) $u['session_version'] !== (int) Session::get('sv', -1)) { self::logout(); return null; }
    /* refreshed at most once a minute: an unchanged session is not rewritten (session.lazy_write), saving a disk write per request */
    if (time() - (int) Session::get('last_seen', 0) >= 60) { Session::put('last_seen', time()); }
    unset($u['password_hash']);
    return self::$user = $u; }

  /** Act as $u for the rest of this request without a session (bearer-token APIs such as the MCP server): Gate, Audit and services then see this user. */
  public static function actAs(array $u): void { unset($u['password_hash']); self::$user = $u; self::$loaded = true; self::$by = null; }

  /** Reset the per-request user cache (used by tests and after login). */
  public static function forget(): void { self::$user = null; self::$loaded = false; self::$by = null; }

  public static function impersonator(): ?array { return self::$by; }
  /** Is this request something only the member may do themselves? (checked by the router while a Super Admin is logged in as them) */
  public static function ownOnly(string $method, string $path): bool { return self::$by !== null && preg_match(self::OWN, $method.' '.$path) === 1; }

  /**
   * "Log in as": this session continues as the team member until leaveUser(). Super Admin only; no password is needed, read or
   * changed, the member's own sessions, devices and last sign-in stay untouched, and every activity logged meanwhile names the Super Admin.
   */
  public static function loginAs(int $id): void {
    $me = self::user();
    if (!$me || $me['role_slug'] !== 'super_admin') { throw new HttpException(403, 'Only a Super Admin can log in as a team member.'); }
    if (self::$by) { throw new \DomainException('You are already logged in as '.$me['name'].'. Go back to your account first.'); }
    if ($id === (int) $me['id']) { throw new \DomainException('This is your own account.'); }
    $u = DB::first('SELECT id, name, status, session_version FROM users WHERE id=?', [$id]) ?? throw new HttpException(404, 'User not found.');
    if ($u['status'] !== 'active') { throw new \DomainException($u['name'].' is not active, so nobody can log in to this account.'); }
    Audit::log('user.login_as', 'user', $id, ['name' => $u['name']], (int) $me['id']);
    Session::regenerate();
    Session::put('as', ['uid' => (int) $me['id'], 'sv' => (int) $me['session_version']]);
    self::become($id, (int) $u['session_version']); }

  /** Back to the Super Admin's own account; false when nobody is logged in as someone else. */
  public static function leaveUser(): bool {
    if (!($as = Session::get('as'))) { return false; }
    $id = (int) Session::get('uid', 0);
    Session::forget('as'); self::$by = null;
    Session::regenerate();
    self::become((int) $as['uid'], (int) $as['sv']);
    Audit::log('user.login_as_end', 'user', $id, [], (int) $as['uid']);
    return true; }

  /** Point the session at another account; the sign-in time stays (the absolute limit keeps counting), forms opened before stop working. */
  private static function become(int $id, int $sv): void { Session::put('uid', $id); Session::put('sv', $sv); unset($_SESSION['_csrf']); self::forget(); }

  public static function check(): bool { return self::user() !== null; }
  public static function id(): ?int { return self::user()['id'] ?? null; }
  public static function role(): ?string { return self::user()['role_slug'] ?? null; }
  public static function isSuperAdmin(): bool { return self::role() === 'super_admin'; }

  /* browser family without version numbers: an automatic browser update must not sign people out */
  private static function fingerprint(): string { return hash('sha256', preg_replace('/[\d._]+/', '', Request::current()->userAgent())); }

  /** @return string|null error message, null on success */
  public static function attempt(string $email, string $password): ?string {
    [$u, $err] = self::verify($email, $password);
    if ($err !== null) { return $err; }
    self::login((int) $u['id'], (int) $u['session_version']);
    return null; }

  /**
   * Check credentials with the web sign-in's rate limits and lockout, without starting a session (also used by the desktop
   * tracker). @return array{0: ?array, 1: ?string} [user (id, status, session_version), error message]
   */
  public static function loginKey(string $email): string { return 'login:'.strtolower(trim($email)); }

  /** Clear a person's sign-in lock and failed-attempt counter (Users › Unlock sign-in). */
  public static function unlock(int $userId): void {
    $email = (string) DB::value('SELECT email FROM users WHERE id=?', [$userId]);
    DB::update('users', ['failed_logins' => 0, 'locked_until' => null], 'id=?', [$userId]);
    if ($email !== '') { RateLimiter::clear(self::loginKey($email)); } }

  public static function verify(string $email, string $password): array {
    $req = Request::current();
    /* Only wrong passwords count: successful sign-ins never block anyone, and a whole office behind one IP is only
       blocked after many failures (a password-guessing attack), not after normal use. */
    $key = self::loginKey($email); $ipKey = 'login-ip:'.$req->ip();
    $max = max(3, (int) Settings::get('security.login_max_attempts', 5));
    if (RateLimiter::blocked($key, $max)) { return [null, 'Too many wrong passwords. Try again in 15 minutes or ask an administrator to unlock your account.']; }
    if (RateLimiter::blocked($ipKey, 100)) { return [null, 'Too many wrong passwords from your network. Try again later.']; }
    $u = DB::first('SELECT id, password_hash, status, locked_until, failed_logins, session_version FROM users WHERE email=? LIMIT 1', [strtolower(trim($email))]);
    if (!$u || !password_verify($password, $u['password_hash'])) {
      if (!$u) { password_verify($password, self::decoy()); }
      else {
        $f = (int) $u['failed_logins'] + 1;
        DB::update('users', ['failed_logins' => $f, 'locked_until' => $f >= 10 ? date('Y-m-d H:i:s', time() + 1800) : null], 'id=?', [$u['id']]);
        Audit::log('auth.failed', 'user', (int) $u['id'], [], (int) $u['id']); }
      RateLimiter::hit($key, $max, 900); RateLimiter::hit($ipKey, 100, 900);
      return [null, 'Invalid email or password.']; }
    /* the lock is only told to someone who knows the password, so the message cannot be used to find accounts */
    if ($u['locked_until'] && strtotime($u['locked_until']) > time()) { return [null, 'Account temporarily locked. Try again later.']; }
    if ($u['status'] !== 'active') { return [null, 'Your account is not active. Contact your administrator.']; }
    if (password_needs_rehash($u['password_hash'], self::algo(), self::algoOptions())) { DB::update('users', ['password_hash' => self::hash($password)], 'id=?', [$u['id']]); }
    RateLimiter::clear($key);
    if ((int) $u['failed_logins'] || $u['locked_until']) { DB::update('users', ['failed_logins' => 0, 'locked_until' => null], 'id=?', [$u['id']]); }
    unset($u['password_hash']);
    return [$u, null]; }

  public static function login(int $id, int $sv): void {
    Session::regenerate();
    Session::forget('as');
    Session::put('uid', $id);
    Session::put('sv', $sv);
    Session::put('fp', self::fingerprint());
    Session::put('last_seen', time());
    Session::put('login_at', time());
    unset($_SESSION['_csrf']);
    DB::update('users', ['last_login_at' => date('Y-m-d H:i:s'), 'last_login_ip' => Request::current()->ip(), 'failed_logins' => 0, 'locked_until' => null], 'id=?', [$id]);
    self::$loaded = false;
    Audit::log('auth.login', 'user', $id, [], $id); }

  public static function logout(): void {
    if ($id = (int) (Session::get('as')['uid'] ?? Session::get('uid', 0))) { Audit::log('auth.logout', 'user', $id, [], $id); }
    self::$user = null; self::$by = null;
    Session::destroy(); }

  /** Invalidate all sessions of a user (password change, deactivation). */
  public static function bumpSessions(int $uid): void { DB::query('UPDATE users SET session_version=session_version+1 WHERE id=?', [$uid]); }

  /** Disconnect every desktop tracker of a user (password reset or change, "sign out everywhere"): device tokens do not follow the web session. A running entry of the device is paused by the Attendance service. Returns the count. */
  public static function revokeDevices(int $uid): int {
    try {
      $n = 0;
      foreach (DB::column('SELECT id FROM agent_tokens WHERE user_id=? AND revoked_at IS NULL', [$uid]) as $tid) {
        if (class_exists(\Modules\Attendance\Services\Monitoring::class) ? \Modules\Attendance\Services\Monitoring::revokeToken($uid, (int) $tid) : DB::update('agent_tokens', ['revoked_at' => date('Y-m-d H:i:s')], 'id=? AND revoked_at IS NULL', [(int) $tid]) > 0) { $n++; } }
      return $n; }
    catch (\Throwable $e) { error_log('Auth::revokeDevices: '.$e->getMessage()); return 0; } }

  /** Disconnect every AI app (tokens and connectors, module Mcp) of a user: like device tokens they do not follow the web session. Returns the count. */
  public static function revokeApps(int $uid): int {
    try { return class_exists(\Modules\Mcp\Services\Tokens::class) ? \Modules\Mcp\Services\Tokens::revokeAll($uid) : 0; }
    catch (\Throwable $e) { error_log('Auth::revokeApps: '.$e->getMessage()); return 0; } }

  /** Argon2id when PHP was built with it (most hosts), otherwise bcrypt at cost 12. Old hashes are upgraded on the next successful sign-in. */
  public static function algo(): string { return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT; }
  public static function algoOptions(): array { return defined('PASSWORD_ARGON2ID') ? ['memory_cost' => 65536, 'time_cost' => 3, 'threads' => 1] : ['cost' => 12]; }
  /** A hash nothing matches, as costly as a real one: an unknown address takes as long as a wrong password. */
  public static function decoy(): string { $o = self::algoOptions(); return isset($o['memory_cost']) ? "\$argon2id\$v=19\$m={$o['memory_cost']},t={$o['time_cost']},p={$o['threads']}$".str_repeat('a', 21).'A$'.str_repeat('a', 42).'A' : '$2y$12$abcdefghijklmnopqrstuuJ2yd7JEcoQqfMv0bwjVbHn6NDj2D1Ga'; }
  public static function hash(string $password): string { return password_hash($password, self::algo(), self::algoOptions()); }

  public static function validatePassword(string $p): ?string {
    $min = max(8, (int) Settings::get('security.password_min_length', 10));
    if (strlen($p) < $min) { return "Password must be at least $min characters."; }
    if (strlen($p) > 1024) { return 'Password is too long.'; }
    if (!preg_match('/[A-Za-z]/', $p) || !preg_match('/\d/', $p)) { return 'Password must contain letters and numbers.'; }
    if (in_array(strtolower($p), ['password1', 'password123', 'admin12345', 'qwerty123', '12345678a', 'welcome123', 'letmein123', 'niyanta123'], true)) { return 'That password is too common. Choose something harder to guess.'; }
    return null; } }
