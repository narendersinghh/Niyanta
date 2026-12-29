<?php
namespace Modules\Mcp\Services;
use Core\{Audit, DB};

/**
 * MCP credentials, stored as SHA-256 hashes only (the plain value is shown once): personal access tokens (nym_), OAuth
 * authorization codes (nymc_, 10 min, single use), access tokens (nyma_, 1 h) and rotating refresh tokens (nymr_, 30 days).
 * Every token belongs to one user; OAuth tokens also to a grant (one app allowed by one person), revoked together with it.
 */
final class Tokens {
  public const CODE_TTL = 600, ACCESS_TTL = 3600, REFRESH_TTL = 2592000, MAX_PAT = 10;
  public const EXPIRY = ['30' => '30 days', '90' => '90 days', '365' => '1 year', '0' => 'Never'];
  private const PREFIX = ['pat' => 'nym_', 'code' => 'nymc_', 'access' => 'nyma_', 'refresh' => 'nymr_'];

  public static function hash(string $plain): string { return hash('sha256', $plain); }
  /** Does $plain look like a token of $kind (cheap check before any query)? */
  public static function looks(string $plain, string $kind): bool { return (bool) preg_match('/^'.self::PREFIX[$kind].'[a-f0-9]{48}$/', $plain); }

  /** Store a new token and return its plain value (never stored). $x: grant_id, name, redirect_uri, challenge, expires_at. */
  public static function issue(string $kind, int $uid, array $x = []): string {
    $plain = self::PREFIX[$kind].bin2hex(random_bytes(24));
    DB::insert('mcp_tokens', $x + ['user_id' => $uid, 'kind' => $kind, 'token_hash' => self::hash($plain), 'created_at' => date('Y-m-d H:i:s')]);
    return $plain; }

  /** New personal access token: [plain, id]. $days 0 = never expires. */
  public static function createPat(int $uid, string $name, int $days): array {
    $name = mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $name) ?? ''), 0, 100);
    if ($name === '') { throw new \DomainException('Give the token a name, e.g. "Claude on my laptop".'); }
    if (!isset(self::EXPIRY[(string) $days])) { throw new \DomainException('Choose when the token expires.'); }
    if ((int) DB::value("SELECT COUNT(*) FROM mcp_tokens WHERE user_id=? AND kind='pat' AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at>?)", [$uid, date('Y-m-d H:i:s')]) >= self::MAX_PAT) { throw new \DomainException('You can have at most '.self::MAX_PAT.' tokens. Revoke one you no longer use first.'); }
    $plain = self::issue('pat', $uid, ['name' => $name, 'expires_at' => $days ? date('Y-m-d H:i:s', time() + $days * 86400) : null]);
    $id = (int) DB::pdo()->lastInsertId();
    Audit::log('mcp.token_create', 'mcp_token', $id, ['name' => $name, 'days' => $days, 'source' => 'mcp'], $uid);
    return [$plain, $id]; }

  /** Revoke a personal access token ($owner: only that user's). */
  public static function revokePat(int $id, ?int $owner = null): bool {
    $n = DB::query("UPDATE mcp_tokens SET revoked_at=? WHERE id=? AND kind='pat' AND revoked_at IS NULL".($owner ? ' AND user_id='.(int) $owner : ''), [date('Y-m-d H:i:s'), $id])->rowCount();
    if ($n) { Audit::log('mcp.token_revoke', 'mcp_token', $id, ['source' => 'mcp']); }
    return $n > 0; }

  /** Disconnect an authorized app: the grant and all its codes and tokens ($owner: only that user's grant). */
  public static function revokeGrant(int $id, ?int $owner = null, string $why = 'revoked'): bool {
    $now = date('Y-m-d H:i:s');
    $n = DB::query('UPDATE mcp_grants SET revoked_at=? WHERE id=? AND revoked_at IS NULL'.($owner ? ' AND user_id='.(int) $owner : ''), [$now, $id])->rowCount();
    DB::query('UPDATE mcp_tokens SET revoked_at=? WHERE grant_id=? AND revoked_at IS NULL', [$now, $id]);
    if ($n) { Audit::log('mcp.app_'.$why, 'mcp_grant', $id, ['source' => 'mcp']); }
    return $n > 0; }

  /** Everything of one user: password changed, signed out everywhere or account switched off. Returns how many tokens and apps. */
  public static function revokeAll(int $uid): int {
    $now = date('Y-m-d H:i:s');
    $n = DB::query('UPDATE mcp_grants SET revoked_at=? WHERE user_id=? AND revoked_at IS NULL', [$now, $uid])->rowCount();
    $n += (int) DB::value("SELECT COUNT(*) FROM mcp_tokens WHERE user_id=? AND kind='pat' AND revoked_at IS NULL", [$uid]);
    DB::query('UPDATE mcp_tokens SET revoked_at=? WHERE user_id=? AND revoked_at IS NULL', [$now, $uid]);
    if ($n) { Audit::log('mcp.revoke_all', 'user', $uid, ['count' => $n, 'source' => 'mcp']); }
    return $n; }

  /** Load an active user with role for token checks, or null. */
  public static function account(int $uid): ?array {
    $u = DB::first("SELECT u.*, r.slug AS role_slug, r.name AS role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.status='active' LIMIT 1", [$uid]);
    if ($u) { unset($u['password_hash']); }
    return $u; }

  /**
   * The active user behind a bearer token (personal or OAuth access token), with mcp_token_id, mcp_kind and mcp_client
   * (the app's name, or the token's name), or null. One query; last use is written at most once a minute.
   */
  public static function user(string $bearer, string $ip): ?array {
    if (!self::looks($bearer, 'pat') && !self::looks($bearer, 'access')) { return null; }
    $now = date('Y-m-d H:i:s');
    $u = DB::first("SELECT u.*, r.slug AS role_slug, r.name AS role_name, t.id AS mcp_token_id, t.kind AS mcp_kind, t.last_used_at AS mcp_used, COALESCE(c.name, t.name) AS mcp_client FROM mcp_tokens t JOIN users u ON u.id=t.user_id JOIN roles r ON r.id=u.role_id LEFT JOIN mcp_grants g ON g.id=t.grant_id LEFT JOIN mcp_clients c ON c.id=g.client_id
      WHERE t.token_hash=? AND t.kind IN ('pat','access') AND t.revoked_at IS NULL AND (t.expires_at IS NULL OR t.expires_at>?) AND u.status='active' AND (t.grant_id IS NULL OR g.revoked_at IS NULL) LIMIT 1", [self::hash($bearer), $now]);
    if (!$u) { return null; }
    unset($u['password_hash']);
    if (!$u['mcp_used'] || strtotime((string) $u['mcp_used']) < time() - 60) { DB::update('mcp_tokens', ['last_used_at' => $now, 'last_ip' => mb_substr($ip, 0, 45)], 'id=?', [(int) $u['mcp_token_id']]); }
    return $u; }

  /** Personal tokens and authorized apps of one user ($uid) or everyone (null), newest first, for the token pages. */
  public static function pats(?int $uid): array {
    return DB::all("SELECT t.id, t.user_id, t.name, t.created_at, t.last_used_at, t.last_ip, t.expires_at, u.name AS user_name, u.email FROM mcp_tokens t JOIN users u ON u.id=t.user_id WHERE t.kind='pat' AND t.revoked_at IS NULL AND (t.expires_at IS NULL OR t.expires_at>?)".($uid ? ' AND t.user_id='.(int) $uid : '').' ORDER BY t.id DESC LIMIT 500', [date('Y-m-d H:i:s')]); }

  public static function apps(?int $uid): array {
    return DB::all("SELECT g.id, g.user_id, g.created_at, c.name AS client_name, c.redirect_uris, u.name AS user_name, u.email, (SELECT MAX(t.last_used_at) FROM mcp_tokens t WHERE t.grant_id=g.id) AS last_used_at FROM mcp_grants g JOIN mcp_clients c ON c.id=g.client_id JOIN users u ON u.id=g.user_id WHERE g.revoked_at IS NULL".($uid ? ' AND g.user_id='.(int) $uid : '').' ORDER BY g.id DESC LIMIT 500'); }

  /** Nightly: drop used or expired codes and access tokens, old refresh tokens, long-revoked rows and clients nobody ever authorized. */
  public static function prune(): string {
    $now = date('Y-m-d H:i:s'); $day = date('Y-m-d H:i:s', time() - 86400);
    $n = DB::delete('mcp_tokens', "kind IN ('code','access','refresh') AND (expires_at<? OR revoked_at<?)", [$day, $day]);
    $n += DB::delete('mcp_tokens', "kind='pat' AND (revoked_at<? OR expires_at<?)", [date('Y-m-d H:i:s', time() - 90 * 86400), date('Y-m-d H:i:s', time() - 90 * 86400)]);
    $c = DB::delete('mcp_clients', 'created_at<? AND NOT EXISTS (SELECT 1 FROM mcp_grants g WHERE g.client_id=mcp_clients.id)', [date('Y-m-d H:i:s', strtotime($now) - 7 * 86400)]);
    return "$n tokens, $c unused clients removed"; } }
