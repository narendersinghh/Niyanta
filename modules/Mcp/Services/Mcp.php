<?php
namespace Modules\Mcp\Services;
use Core\{Gate, Modules, Settings};

/** MCP server switches (Settings › AI apps) and the public URLs handed to AI apps. */
final class Mcp {
  /** Supported MCP protocol versions, newest first (the first is offered when a client asks for an unknown one). */
  public const PROTOCOLS = ['2025-06-18', '2025-03-26'];
  public const SCOPE = 'niyanta';

  /** May this person connect AI apps? One of their roles needs mcp.use (checked on every request, token exchange and consent page). What a tool shows or does follows their other permissions. */
  public static function allowed(?array $u): bool { return $u !== null && Gate::allows('mcp.use', $u); }
  public static function enabled(): bool { return Modules::enabled('mcp') && Settings::bool('mcp.enabled', true); }
  /** Read + write (default) or read-only for the whole workspace. */
  public static function writable(): bool { return Settings::get('mcp.mode', 'write') !== 'read'; }
  /** Changes AI apps may make per person per hour (Settings › AI apps). */
  public static function perHour(): int { return max(10, min(5000, (int) Settings::get('mcp.writes_per_hour', '300'))); }
  public static function url(): string { return absolute_url('/mcp'); }
  /** OAuth issuer: the site's base URL without a trailing slash. */
  public static function issuer(): string { return rtrim(absolute_url('/'), '/'); }
  public static function resourceMetadata(): string { return absolute_url('/.well-known/oauth-protected-resource'); }

  /** scheme://host[:port] of a URL (default ports dropped), or '' when it has no scheme and host. */
  public static function origin(string $u): string {
    $p = parse_url(trim($u));
    if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) { return ''; }
    $s = strtolower($p['scheme']); $port = (int) ($p['port'] ?? 0);
    return $s.'://'.strtolower($p['host']).($port && !($s === 'https' && $port === 443) && !($s === 'http' && $port === 80) ? ':'.$port : ''); } }
