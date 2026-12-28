<?php
namespace Modules\Meetings\Services;
use Core\{Audit, Auth, Crypto, DB, Notify, Settings};

/**
 * Google sign-in for calendars: OAuth 2 authorization code flow with PKCE, a session-bound state and offline access, over plain cURL. A Super Admin saves the company's OAuth client
 * (Settings › Meeting notes), then every member connects their own account (one row in meeting_google, tokens encrypted with Core\Crypto, never logged or shown).
 * Only the calendar events scope is asked for, never the mailbox. A revoked or expired grant turns the connection into "reconnect" and tells the member once.
 */
final class Google {
  public const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';
  public const TOKEN = 'https://oauth2.googleapis.com/token';
  public const REVOKE = 'https://oauth2.googleapis.com/revoke';
  public const API = 'https://www.googleapis.com/calendar/v3';
  public const SCOPE = 'https://www.googleapis.com/auth/calendar.events';
  /** Tests: fn(method, url, headers, body|null, timeout): ['code' => int, 'raw' => string]; throws GoogleError('…', 'network') when unreachable. */
  public static ?\Closure $transport = null;

  public static function configured(): bool { return trim((string) Settings::get('meetings.google_client_id', '')) !== '' && (string) Settings::get('meetings.google_client_secret', '') !== ''; }
  public static function redirectUri(): string { return absolute_url('/meetings/google/callback'); }
  private static function client(): array { return ['client_id' => trim((string) Settings::get('meetings.google_client_id', '')), 'client_secret' => trim((string) Settings::get('meetings.google_client_secret', ''))]; }

  /** False while a Super Admin is logged in as the member: the own calendar and its connection are for the real person only. */
  public static function personal(): bool { return Auth::impersonator() === null; }

  /** The member's connection without its tokens, or null. */
  public static function status(int $uid): ?array { return DB::first('SELECT user_id, email, state, last_sync_at, last_error, created_at FROM meeting_google WHERE user_id=?', [$uid]); }
  public static function row(int $uid): ?array { return DB::first('SELECT * FROM meeting_google WHERE user_id=?', [$uid]); }
  /** Connected and usable right now? */
  public static function active(int $uid): bool { return self::configured() && (self::status($uid)['state'] ?? '') === 'ok'; }

  /** [consent page URL, verifier]. $state ties the answer to this browser session, the S256 challenge ties the code to the verifier kept there. */
  public static function authUrl(string $state, string $hint = ''): array {
    $v = Crypto::token(48);
    return [self::AUTH.'?'.http_build_query(['client_id' => self::client()['client_id'], 'redirect_uri' => self::redirectUri(), 'response_type' => 'code', 'scope' => 'openid email '.self::SCOPE, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
      'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $v, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256'] + ($hint !== '' ? ['login_hint' => $hint] : []), '', '&', PHP_QUERY_RFC3986), $v]; }

  /** Swap the code for tokens and store the connection. Returns the Google e-mail. */
  public static function connect(int $uid, string $code, string $verifier): string {
    $t = self::token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirectUri(), 'code_verifier' => $verifier]);
    if (!in_array(self::SCOPE, explode(' ', (string) ($t['scope'] ?? '')), true)) { self::revoke((string) ($t['refresh_token'] ?? $t['access_token'])); throw new GoogleError('Google was connected without calendar access. Connect again and tick the calendar permission.', 'auth'); }
    if (empty($t['refresh_token'])) { throw new GoogleError('Google did not allow a lasting connection. Please connect again.', 'auth'); }
    $email = self::email((string) ($t['id_token'] ?? ''));
    $old = self::row($uid); $now = date('Y-m-d H:i:s');
    if ($old && $old['email'] && $email !== '' && strcasecmp($old['email'], $email) !== 0) { self::revoke((string) Crypto::decrypt($old['refresh_enc'])); DB::delete('meeting_google_events', 'user_id=?', [$uid]); }
    DB::query("INSERT INTO meeting_google (user_id, email, refresh_enc, access_enc, access_until, state, created_at, updated_at) VALUES (?,?,?,?,?,'ok',?,?)
      ON DUPLICATE KEY UPDATE email=VALUES(email), refresh_enc=VALUES(refresh_enc), access_enc=VALUES(access_enc), access_until=VALUES(access_until), state='ok', last_error=NULL, etag=NULL, backoff_until=NULL, fail_count=0, updated_at=VALUES(updated_at)",
      [$uid, $email !== '' ? mb_substr($email, 0, 190) : null, Crypto::encrypt((string) $t['refresh_token']), Crypto::encrypt((string) $t['access_token']), self::until($t), $now, $now]);
    DB::query("UPDATE meeting_plans SET google_next_at=?, google_tries=0 WHERE google_user_id=? AND google_state='error'", [$now, $uid]); /* what failed while disconnected goes out with the next run */
    Audit::log('meetings.google.connect', 'user', $uid);
    return $email; }

  /** Revoke at Google (best effort), then delete the tokens and every cached event. */
  public static function disconnect(int $uid): void {
    if (!$c = self::row($uid)) { return; }
    self::revoke((string) Crypto::decrypt($c['refresh_enc']));
    DB::delete('meeting_google_events', 'user_id=?', [$uid]); DB::delete('meeting_google', 'user_id=?', [$uid]);
    Audit::log('meetings.google.disconnect', 'user', $uid); }

  private static function revoke(string $token): void { if ($token !== '') { try { self::http('POST', self::REVOKE, ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['token' => $token]), 8); } catch (GoogleError) { /* the tokens are deleted here in any case */ } } }

  private static function until(array $t): string { return date('Y-m-d H:i:s', time() + max(60, (int) ($t['expires_in'] ?? 3600))); }

  /** E-mail from the ID token. It came straight from Google over TLS (not through the browser), so only issuer and audience are checked. */
  private static function email(string $jwt): string {
    $p = json_decode((string) base64_decode(strtr(explode('.', $jwt)[1] ?? '', '-_', '+/')), true);
    return is_array($p) && in_array($p['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true) && ($p['aud'] ?? '') === self::client()['client_id'] && filter_var($p['email'] ?? '', FILTER_VALIDATE_EMAIL) ? (string) $p['email'] : ''; }

  /** Token endpoint: code exchange and refresh. */
  private static function token(array $body): array {
    if (!self::configured()) { throw new GoogleError('Google Calendar is not set up for your company yet.', 'setup'); }
    $r = self::http('POST', self::TOKEN, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query($body + self::client(), '', '&', PHP_QUERY_RFC3986), 12);
    $j = json_decode($r['raw'], true); $err = is_array($j) && is_string($j['error'] ?? null) ? $j['error'] : '';
    if ($r['code'] === 200 && !empty($j['access_token'])) { return $j; }
    throw match (true) {
      in_array($err, ['invalid_grant', 'unauthorized_client'], true) => new GoogleError('Google no longer accepts this connection. Connect Google Calendar again.', 'auth'),
      in_array($err, ['invalid_client', 'redirect_uri_mismatch'], true) => new GoogleError('The company\'s Google setup does not work. A Super Admin should check the client ID, secret and redirect URL.', 'setup'),
      $r['code'] === 429 => new GoogleError('Google asks to slow down. Try again in a few minutes.', 'rate'),
      $r['code'] >= 500 => new GoogleError('Google is not available right now. Try again in a few minutes.', 'server'),
      default => new GoogleError('Google did not accept the sign-in. Please try again.', 'error') }; }

  /** A valid access token. One request at a time refreshes it: the others wait for the lock and use the new one. */
  private static function access(int $uid, ?string $stale = null): string {
    $use = static function (?array $c) use ($stale): ?string {
      if (!$c) { throw new GoogleError('Google Calendar is not connected.', 'auth'); }
      if ($c['state'] !== 'ok') { throw new GoogleError('Google Calendar needs to be connected again.', 'auth'); }
      $t = $c['access_until'] && strtotime($c['access_until']) > time() + 60 ? Crypto::decrypt($c['access_enc']) : null;
      return $t !== null && $t !== '' && $t !== $stale ? $t : null; };
    return $use(self::row($uid)) ?? self::locked('token'.$uid, 10, static function () use ($uid, $use): string {
      $c = self::row($uid);
      if ($t = $use($c)) { return $t; }
      $refresh = (string) Crypto::decrypt($c['refresh_enc']);
      try { $t = $refresh !== '' ? self::token(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]) : throw new GoogleError('Google Calendar needs to be connected again.', 'auth'); }
      catch (GoogleError $e) { if ($e->kind === 'auth') { self::lost($uid); } throw $e; }
      DB::update('meeting_google', ['access_enc' => Crypto::encrypt((string) $t['access_token']), 'access_until' => self::until($t), 'updated_at' => date('Y-m-d H:i:s')] + (!empty($t['refresh_token']) ? ['refresh_enc' => Crypto::encrypt((string) $t['refresh_token'])] : []), 'user_id=?', [$uid]);
      return (string) $t['access_token']; }); }

  /** The grant is gone: mark the connection and tell the member, once. */
  private static function lost(int $uid): void {
    if (DB::update('meeting_google', ['state' => 'reconnect', 'access_enc' => null, 'access_until' => null, 'updated_at' => date('Y-m-d H:i:s')], "user_id=? AND state='ok'", [$uid])) {
      Notify::user($uid, 'Google Calendar needs to be connected again', 'Google ended the connection, so new meetings do not reach your calendar. Connect it again, it takes a few seconds.', '/account#google-calendar', false, 'calendar'); } }

  /** Calendar API call for a member: decoded JSON ([] for 204, ['_unchanged' => true] for 304). A rejected access token is refreshed once. */
  public static function api(int $uid, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): array {
    $url = self::API.$path.($query ? '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    $json = $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;
    $send = static fn (string $t): array => self::http($method, $url, ['Authorization: Bearer '.$t, 'Accept: application/json', ...($json !== null ? ['Content-Type: application/json'] : []), ...$headers], $json, 15);
    $r = $send($t = self::access($uid));
    if ($r['code'] === 401) { $r = $send(self::access($uid, $t)); if ($r['code'] === 401) { self::lost($uid); throw new GoogleError('Google Calendar needs to be connected again.', 'auth'); } }
    if ($r['code'] === 304) { return ['_unchanged' => true]; }
    $j = json_decode($r['raw'], true); $j = is_array($j) ? $j : [];
    if ($r['code'] >= 200 && $r['code'] < 300) { return $j; }
    $err = is_array($j['error'] ?? null) ? $j['error'] : [];
    $why = array_filter([...array_column((array) ($err['errors'] ?? []), 'reason'), ...array_column(array_filter((array) ($err['details'] ?? []), 'is_array'), 'reason')], 'is_string');
    if ($r['code'] === 403 && array_intersect($why, ['insufficientPermissions', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT'])) { self::lost($uid); throw new GoogleError('Google Calendar was connected without calendar access. Connect it again and tick the calendar permission.', 'auth'); }
    throw match (true) {
      $r['code'] === 429, $r['code'] === 403 && (bool) array_intersect($why, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded', 'dailyLimitExceeded', 'RATE_LIMIT_EXCEEDED']) => new GoogleError('Google asks to slow down. Try again in a few minutes.', 'rate'),
      $r['code'] === 403 && (bool) array_intersect($why, ['accessNotConfigured', 'SERVICE_DISABLED']) => new GoogleError('The Google Calendar API is switched off in the company\'s Google project. A Super Admin should enable it.', 'setup'),
      $r['code'] === 403 => new GoogleError('Google does not allow this change on the calendar.', 'forbidden'),
      in_array($r['code'], [404, 410], true) => new GoogleError('The event is no longer in Google Calendar.', 'missing'),
      $r['code'] === 409 => new GoogleError('Google already has this event.', 'conflict'),
      $r['code'] >= 500 => new GoogleError('Google Calendar is not available right now. Try again in a few minutes.', 'server'),
      default => new GoogleError('Google Calendar did not accept the meeting'.(is_string($err['message'] ?? null) ? ': '.mb_substr($err['message'], 0, 140) : ' (HTTP '.$r['code'].')').'.', 'error') }; }

  private static function http(string $method, string $url, array $headers, ?string $body, int $timeout): array {
    if (self::$transport) { return (self::$transport)($method, $url, $headers, $body, $timeout); }
    if (!function_exists('curl_init')) { throw new GoogleError('The server cannot reach Google (the PHP cURL extension is missing).', 'setup'); }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => $timeout, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'Niyanta/2.0']
      + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : ($method === 'POST' ? [CURLOPT_POSTFIELDS => ''] : [])));
    DB::release(); /* no connection held while waiting on Google */
    $raw = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false || $code === 0) { throw new GoogleError('Google could not be reached. Try again in a few minutes.', 'network'); }
    return ['code' => $code, 'raw' => (string) $raw]; }

  /** Run $fn while holding a file lock (waits up to $wait seconds, then GoogleError busy). A file lock because the database connection is handed back during requests, which would drop a MySQL lock. */
  public static function locked(string $name, int $wait, callable $fn): mixed {
    $h = @fopen(NY_ROOT.'/storage/cache/google-'.preg_replace('/\W/', '', $name).'.lock', 'c');
    if (!$h) { return $fn(); }
    try {
      for ($end = microtime(true) + $wait; !flock($h, LOCK_EX | LOCK_NB); usleep(150000)) { if (microtime(true) >= $end) { throw new GoogleError('Google Calendar is being updated right now. Try again in a moment.', 'busy'); } }
      return $fn(); }
    finally { flock($h, LOCK_UN); fclose($h); } } }
