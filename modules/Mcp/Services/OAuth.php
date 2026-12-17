<?php
namespace Modules\Mcp\Services;
use Core\{Audit, DB, Gate};

/**
 * OAuth 2.1 authorization server for AI app connectors (claude.ai, ChatGPT...): public clients only, dynamic client
 * registration (RFC 7591), authorization code with mandatory PKCE S256, short-lived access tokens and rotating refresh
 * tokens (a refresh or code used twice revokes the whole grant). The person approves each connection on a consent page
 * while signed in to Niyanta; the app then acts with exactly that person's permissions.
 */
final class OAuth {
  /** https anywhere, or http on the local machine (desktop and CLI clients); no fragment, no whitespace or quotes. */
  public static function validRedirect(mixed $u): bool {
    if (!is_string($u) || $u === '' || strlen($u) > 500 || preg_match('/[\s"<>\\\\`]|#/', $u)) { return false; }
    $p = parse_url($u);
    if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) { return false; }
    $s = strtolower($p['scheme']);
    return $s === 'https' || ($s === 'http' && in_array(strtolower(trim($p['host'], '[]')), ['localhost', '127.0.0.1', '::1'], true)); }

  /** base64url(sha256(verifier)) as PKCE S256 defines it. */
  public static function challenge(string $verifier): string { return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='); }

  private static function fail(string $err, string $desc, int $status = 400): array { return [$status, ['error' => $err, 'error_description' => $desc]]; }

  /** POST /oauth/register. Returns [status, body]. Every client is public (token_endpoint_auth_method none). */
  public static function register(array $in, string $ip): array {
    $uris = $in['redirect_uris'] ?? null;
    if (!is_array($uris) || !$uris || count($uris) > 10 || !array_is_list($uris)) { return self::fail('invalid_redirect_uri', 'redirect_uris must list 1 to 10 URLs.'); }
    foreach ($uris as $u) { if (!self::validRedirect($u)) { return self::fail('invalid_redirect_uri', 'Redirect URIs must use https (or http on localhost / 127.0.0.1).'); } }
    foreach (['grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']] as $k => $ok) {
      if (isset($in[$k]) && (!is_array($in[$k]) || array_diff($in[$k], $ok))) { return self::fail('invalid_client_metadata', $k.' may only contain '.implode(', ', $ok).'.'); } }
    $name = is_string($in['client_name'] ?? null) ? mb_substr(trim(preg_replace('/[\x00-\x1f\x7f<>]+/u', ' ', $in['client_name']) ?? ''), 0, 100) : '';
    $name = $name !== '' ? $name : 'AI app';
    $cid = 'nymcl_'.bin2hex(random_bytes(16)); $now = time();
    DB::insert('mcp_clients', ['client_id' => $cid, 'name' => $name, 'redirect_uris' => json_encode(array_values(array_unique($uris)), JSON_UNESCAPED_SLASHES), 'created_ip' => mb_substr($ip, 0, 45), 'created_at' => date('Y-m-d H:i:s', $now)]);
    return [201, ['client_id' => $cid, 'client_id_issued_at' => $now, 'client_name' => $name, 'redirect_uris' => array_values(array_unique($uris)), 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none', 'scope' => Mcp::SCOPE]]; }

  public static function client(mixed $clientId): ?array {
    if (!is_string($clientId) || !preg_match('/^nymcl_[a-f0-9]{32}$/', $clientId)) { return null; }
    $c = DB::first('SELECT * FROM mcp_clients WHERE client_id=? LIMIT 1', [$clientId]);
    if ($c) { $c['uris'] = json_decode((string) $c['redirect_uris'], true) ?: []; }
    return $c; }

  /**
   * Check an authorization request. Returns [params, null, null] or [null, error message, redirect URL]: the redirect is set
   * only once client and redirect_uri are known to be valid (never redirect to an unverified URL).
   */
  public static function request(array $in): array {
    $c = self::client($in['client_id'] ?? null);
    if (!$c) { return [null, 'This app is not registered with this workspace. Remove the connector in the app and add it again.', null]; }
    $uri = $in['redirect_uri'] ?? (count($c['uris']) === 1 ? $c['uris'][0] : null);
    if (!is_string($uri) || !in_array($uri, $c['uris'], true)) { return [null, 'The app sent a return address it did not register. Remove the connector in the app and add it again.', null]; }
    $state = is_string($in['state'] ?? null) ? $in['state'] : null;
    if ($state !== null && strlen($state) > 1000) { $state = null; }
    $back = static fn (string $e, string $d) => [null, $d, self::redirect($uri, ['error' => $e, 'error_description' => $d, 'state' => $state])];
    if (($in['response_type'] ?? '') !== 'code') { return $back('unsupported_response_type', 'Only response_type=code is supported.'); }
    $ch = $in['code_challenge'] ?? '';
    if (($in['code_challenge_method'] ?? '') !== 'S256' || !is_string($ch) || !preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $ch)) { return $back('invalid_request', 'PKCE with code_challenge_method=S256 is required.'); }
    $res = $in['resource'] ?? null;
    if ($res !== null && (!is_string($res) || !in_array(rtrim($res, '/'), [Mcp::url(), Mcp::issuer()], true))) { return $back('invalid_target', 'Unknown resource: use '.Mcp::url()); }
    return [['client' => $c, 'redirect_uri' => $uri, 'challenge' => $ch, 'state' => $state, 'resource' => $res], null, null]; }

  /** $uri with query parameters appended (nulls left out). */
  public static function redirect(string $uri, array $q): string { $q = array_filter($q, static fn ($v) => $v !== null); return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($q, '', '&', PHP_QUERY_RFC3986); }

  /** The person allowed the app: (re)activate their grant and return the redirect URL carrying a one-time code. */
  public static function approve(array $u, array $p): string {
    $now = date('Y-m-d H:i:s'); $cid = (int) $p['client']['id'];
    DB::query('INSERT INTO mcp_grants (user_id, client_id, created_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id), revoked_at=NULL', [(int) $u['id'], $cid, $now]);
    $gid = (int) DB::pdo()->lastInsertId();
    $code = Tokens::issue('code', (int) $u['id'], ['grant_id' => $gid, 'redirect_uri' => $p['redirect_uri'], 'challenge' => $p['challenge'], 'expires_at' => date('Y-m-d H:i:s', time() + Tokens::CODE_TTL)]);
    DB::update('mcp_clients', ['last_used_at' => $now], 'id=?', [$cid]);
    Audit::log('mcp.app_authorize', 'mcp_grant', $gid, ['client' => $p['client']['name'], 'source' => 'mcp'], (int) $u['id']);
    return self::redirect($p['redirect_uri'], ['code' => $code, 'state' => $p['state'], 'iss' => Mcp::issuer()]); }

  /** POST /oauth/token (authorization_code or refresh_token). Returns [status, body]. */
  public static function token(array $in): array {
    $gt = $in['grant_type'] ?? '';
    if ($gt !== 'authorization_code' && $gt !== 'refresh_token') { return self::fail('unsupported_grant_type', 'Use authorization_code or refresh_token.'); }
    $kind = $gt === 'authorization_code' ? 'code' : 'refresh';
    $plain = (string) ($in[$gt === 'authorization_code' ? 'code' : 'refresh_token'] ?? '');
    if (!Tokens::looks($plain, $kind)) { return self::fail('invalid_grant', 'The '.($kind === 'code' ? 'authorization code' : 'refresh token').' is invalid.'); }
    $t = DB::first('SELECT t.*, c.client_id AS client_key, g.revoked_at AS grant_revoked FROM mcp_tokens t JOIN mcp_grants g ON g.id=t.grant_id JOIN mcp_clients c ON c.id=g.client_id WHERE t.token_hash=? AND t.kind=? LIMIT 1', [Tokens::hash($plain), $kind]);
    if (!$t) { return self::fail('invalid_grant', 'The '.($kind === 'code' ? 'authorization code' : 'refresh token').' is invalid.'); }
    $gid = (int) $t['grant_id'];
    /* replay of a used code or a rotated refresh token: someone else may hold it, so the whole connection is closed */
    if ($t['revoked_at']) { if (!$t['grant_revoked']) { Tokens::revokeGrant($gid, null, 'replay_revoked'); } return self::fail('invalid_grant', 'This '.($kind === 'code' ? 'code' : 'refresh token').' was already used. Connect the app again.'); }
    if ($t['grant_revoked'] || ($t['expires_at'] && strtotime((string) $t['expires_at']) <= time())) { return self::fail('invalid_grant', 'The '.($kind === 'code' ? 'authorization code' : 'refresh token').' has expired. Connect the app again.'); }
    if (isset($in['client_id']) && $in['client_id'] !== $t['client_key']) { return self::fail('invalid_grant', 'This grant was issued to another client.'); }
    if ($kind === 'code') {
      if (!isset($in['client_id'])) { return self::fail('invalid_request', 'client_id is required.'); }
      if (isset($in['redirect_uri']) && $in['redirect_uri'] !== $t['redirect_uri']) { return self::fail('invalid_grant', 'redirect_uri does not match the authorization request.'); }
      $v = $in['code_verifier'] ?? '';
      if (!is_string($v) || !preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $v) || !hash_equals((string) $t['challenge'], self::challenge($v))) { return self::fail('invalid_grant', 'PKCE verification failed (code_verifier).'); } }
    /* single use: only the request that flips revoked_at continues (two parallel requests cannot both succeed) */
    if (!DB::query('UPDATE mcp_tokens SET revoked_at=? WHERE id=? AND revoked_at IS NULL', [date('Y-m-d H:i:s'), (int) $t['id']])->rowCount()) { return self::fail('invalid_grant', 'This grant was already used.'); }
    $u = Tokens::account((int) $t['user_id']);
    if (!$u || !Gate::allows('mcp.use', $u)) { Tokens::revokeGrant($gid, null, 'access_lost'); return self::fail('invalid_grant', 'This person can no longer use AI apps in this workspace.'); }
    return [200, self::pair((int) $u['id'], $gid)]; }

  /** A new access token and refresh token for a grant. */
  private static function pair(int $uid, int $gid): array {
    $access = Tokens::issue('access', $uid, ['grant_id' => $gid, 'expires_at' => date('Y-m-d H:i:s', time() + Tokens::ACCESS_TTL)]);
    $refresh = Tokens::issue('refresh', $uid, ['grant_id' => $gid, 'expires_at' => date('Y-m-d H:i:s', time() + Tokens::REFRESH_TTL)]);
    return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => Tokens::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => Mcp::SCOPE]; }

  /** POST /oauth/revoke (RFC 7009): revokes an access or refresh token of the client; always answers 200. */
  public static function revoke(array $in): void {
    $plain = (string) ($in['token'] ?? '');
    foreach (['access', 'refresh'] as $k) {
      if (!Tokens::looks($plain, $k)) { continue; }
      $t = DB::first('SELECT t.id, t.grant_id, c.client_id AS client_key FROM mcp_tokens t JOIN mcp_grants g ON g.id=t.grant_id JOIN mcp_clients c ON c.id=g.client_id WHERE t.token_hash=? LIMIT 1', [Tokens::hash($plain)]);
      if ($t && (!isset($in['client_id']) || $in['client_id'] === $t['client_key'])) { $k === 'refresh' ? Tokens::revokeGrant((int) $t['grant_id'], null, 'disconnected') : DB::update('mcp_tokens', ['revoked_at' => date('Y-m-d H:i:s')], 'id=? AND revoked_at IS NULL', [(int) $t['id']]); } } }

  /** RFC 8414 metadata. */
  public static function metadata(): array {
    return ['issuer' => Mcp::issuer(), 'authorization_endpoint' => absolute_url('/oauth/authorize'), 'token_endpoint' => absolute_url('/oauth/token'), 'registration_endpoint' => absolute_url('/oauth/register'), 'revocation_endpoint' => absolute_url('/oauth/revoke'),
      'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code', 'refresh_token'], 'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['none'], 'revocation_endpoint_auth_methods_supported' => ['none'],
      'scopes_supported' => [Mcp::SCOPE], 'authorization_response_iss_parameter_supported' => true, 'service_documentation' => absolute_url('/account/ai-apps')]; }

  /** RFC 9728 protected resource metadata of /mcp. */
  public static function resource(): array {
    return ['resource' => Mcp::url(), 'authorization_servers' => [Mcp::issuer()], 'bearer_methods_supported' => ['header'], 'scopes_supported' => [Mcp::SCOPE], 'resource_name' => company_name().' (Niyanta)', 'resource_documentation' => absolute_url('/account/ai-apps')]; } }
