<?php
namespace Modules\Ai\Services;

/**
 * JSON POST transport for model providers. HTTPS is required except for loopback / private-network hosts
 * (Ollama, LM Studio). TLS is verified, redirects are not followed, keys never reach logs.
 * Returns ['code' => int, 'json' => ?array, 'raw' => string].
 */
final class Http {
  /**
   * True when the URL may be used as a base URL: https://any-host, plus http:// on localhost / private ranges when
   * $allowLocal (self-hosted models such as Ollama; AI addresses are set by a Super Admin only). With $allowLocal false the
   * host may not be loopback, private, link-local or reserved at all (use for anything a non-admin can point the server at).
   */
  public static function allowedUrl(string $url, bool $allowLocal = true): bool {
    $p = parse_url($url);
    if (!$p || empty($p['host']) || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || isset($p['user']) || isset($p['pass'])) { return false; }
    if (!$allowLocal) { return $p['scheme'] === 'https' && !self::isLocal($p['host']); }
    return $p['scheme'] === 'https' || self::isLocal($p['host']); }

  /** Loopback, private (10/8, 172.16/12, 192.168/16, 100.64/10, fc00::/7), link-local (169.254/16, fe80::/10), reserved and *.local / *.localhost names. */
  public static function isLocal(string $host): bool {
    $host = trim(strtolower($host), '[]');
    if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || $host === '0.0.0.0') { return true; }
    if (preg_match('/^\d+$/', $host) || preg_match('/^0x[0-9a-f]+$/', $host)) { return true; }
    if (!filter_var($host, FILTER_VALIDATE_IP)) { return false; }
    return !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || $host === '::1' || str_starts_with($host, '169.254.') || str_starts_with($host, 'fe80:') || str_starts_with($host, '::ffff:') || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && (ip2long($host) & 0xFFC00000) === 0x64400000); }

  /** Addresses of $host when every one is public; [] when it does not resolve or any address is loopback, private, link-local or reserved. */
  public static function publicAddrs(string $host): array {
    $host = trim(strtolower($host), '[]');
    if ($host === '' || self::isLocal($host)) { return []; }
    if (filter_var($host, FILTER_VALIDATE_IP)) { return [$host]; }
    $ips = gethostbynamel($host) ?: [];
    foreach ((function_exists('dns_get_record') ? @dns_get_record($host, DNS_AAAA) : []) ?: [] as $r) { if (!empty($r['ipv6'])) { $ips[] = $r['ipv6']; } }
    foreach ($ips as $ip) { if (self::isLocal($ip)) { return []; } }
    return $ips; }

  /** $body: an array is sent as JSON; a string as it is, with the Content-Type of $headers. */
  public static function post(string $url, array $headers, array|string $body, int $timeout = 50): array {
    if (!self::allowedUrl($url)) { throw new AiException('The AI model address is not allowed. Use https:// (or http:// only for a local server).', 'Blocked URL'); }
    if (!function_exists('curl_init')) { throw new AiException('The server cannot reach AI providers (PHP cURL extension is missing).', 'curl missing'); }
    $local = parse_url($url, PHP_URL_SCHEME) === 'http';
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array_merge(is_array($body) ? ['Content-Type: application/json', 'Accept: application/json'] : ['Accept: application/json'], $headers),
      CURLOPT_POSTFIELDS => is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : $body, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => max(5, $timeout),
      CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => $local ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'Niyanta-AI/2.0']);
    \Core\DB::release(); /* no connection held while waiting on the remote service */
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false || $raw === '') { throw new AiException(str_contains(strtolower($err), 'timed out') ? 'The AI provider took too long to answer. Please try again with a shorter question.' : 'Could not reach the AI provider. Please check the server connection and try again.', 'Network error: '.$err); }
    $j = json_decode((string) $raw, true);
    return ['code' => $code, 'json' => is_array($j) ? $j : null, 'raw' => (string) $raw]; }

  /** JSON GET (HTTPS only, no redirects) for read-only APIs such as meeting note-takers; same return shape as post(). */
  public static function get(string $url, array $headers, int $timeout = 30): array {
    if (!self::allowedUrl($url, false)) { throw new AiException('The address is not allowed. Use https://.', 'Blocked URL'); }
    if (!function_exists('curl_init')) { throw new AiException('The server cannot reach external APIs (PHP cURL extension is missing).', 'curl missing'); }
    /* the name must resolve to public addresses only, and curl connects to the address checked here (no DNS rebinding to an internal service) */
    $host = (string) parse_url($url, PHP_URL_HOST); $ips = self::publicAddrs($host);
    if (!$ips) { throw new AiException('The address is not allowed. Use https://.', 'Blocked URL: '.$host.' does not resolve to a public address'); }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RESOLVE => [$host.':'.((int) parse_url($url, PHP_URL_PORT) ?: 443).':'.(str_contains($ips[0], ':') ? '['.$ips[0].']' : $ips[0])], CURLOPT_HTTPGET => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers), CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => max(5, $timeout),
      CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'Niyanta/2.0']);
    \Core\DB::release(); /* no connection held while waiting on the remote service */
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false || ($raw === '' && $code === 0)) { throw new AiException('Could not reach the service. Please try again later.', 'Network error: '.$err); }
    $j = json_decode((string) $raw, true);
    return ['code' => $code, 'json' => is_array($j) ? $j : null, 'raw' => (string) $raw]; }

  public static function friendly(int $code): string {
    return match (true) {
      $code === 401, $code === 403 => 'The AI provider rejected the API key. Ask an administrator to check Settings › AI assistant.',
      $code === 404 => 'The configured AI model or address was not found. Ask an administrator to check Settings › AI assistant.',
      $code === 429 => 'The AI provider is rate limiting or out of credit right now. Please try again in a little while.',
      $code === 400, $code === 413, $code === 422 => 'The AI provider could not process this request. Try a shorter question or start a new chat.',
      $code >= 500 => 'The AI provider is temporarily unavailable. Please try again shortly.',
      default => 'The AI provider returned an unexpected response. Please try again.' }; } }
