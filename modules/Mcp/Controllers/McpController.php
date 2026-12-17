<?php
namespace Modules\Mcp\Controllers;
use Core\{Auth, Controller, Gate, Response};
use Modules\Mcp\Services\{Mcp, Server, Tokens};

/**
 * POST /mcp: the MCP endpoint (Streamable HTTP, JSON responses, stateless). No session and no CSRF: every request carries
 * a bearer token (personal access token or OAuth access token) and then runs as that token's user.
 */
final class McpController extends Controller {
  /** Request body override for tests (php://input cannot be set in CLI). */
  public static ?string $body = null;
  private const MAX_BODY = 1048576;

  private static function reply(mixed $body, int $status, array $h = []): Response {
    return new Response($body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $status, $h + ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']); }

  /** 401 with the RFC 9728 pointer that starts the OAuth flow in claude.ai, ChatGPT and other clients. */
  public static function unauthorized(bool $tokenSent): Response {
    return self::reply(['error' => $tokenSent ? 'invalid_token' : 'unauthorized', 'error_description' => $tokenSent ? 'The access token is invalid, expired or revoked.' : 'Sign in: send "Authorization: Bearer <token>".'], 401,
      ['WWW-Authenticate' => 'Bearer realm="Niyanta", resource_metadata="'.Mcp::resourceMetadata().'", scope="'.Mcp::SCOPE.'"'.($tokenSent ? ', error="invalid_token"' : '')]); }

  public static function bearer(\Core\Request $r): string {
    $h = (string) ($r->header('Authorization') ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    return preg_match('/^Bearer\s+(\S+)$/i', trim($h), $m) ? $m[1] : ''; }

  public function handle(): Response {
    if (!Mcp::enabled()) { return self::reply(Server::error(null, -32000, 'The MCP server is switched off in this workspace.'), 403); }
    $origin = (string) $this->request->header('Origin');
    if ($origin !== '' && $origin !== 'null' && Mcp::origin($origin) !== Mcp::origin(Mcp::issuer())) { return self::reply(Server::error(null, -32000, 'Origin not allowed.'), 403); }
    $v = $this->request->header('MCP-Protocol-Version');
    if ($v !== null && !in_array($v, Mcp::PROTOCOLS, true)) { return self::reply(Server::error(null, -32600, 'Unsupported MCP-Protocol-Version: use '.implode(' or ', Mcp::PROTOCOLS).'.'), 400); }
    $token = self::bearer($this->request);
    $u = $token !== '' ? Tokens::user($token, $this->request->ip()) : null;
    if (!$u) { return self::unauthorized($token !== ''); }
    if (!Gate::allows('mcp.use', $u)) { return self::reply(Server::error(null, -32000, 'Your role may not use AI apps in this workspace. Ask an administrator.'), 403); }
    Auth::actAs($u);
    $raw = self::$body ?? (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
    if (strlen($raw) > self::MAX_BODY) { return self::reply(Server::error(null, -32600, 'Request too large.'), 413); }
    $msg = json_decode($raw, true, 64);
    if (json_last_error() !== JSON_ERROR_NONE) { return self::reply(Server::error(null, -32700, 'Parse error'), 400); }
    [$status, $body] = Server::handle($msg, $u);
    return self::reply($body, $body === null ? 202 : $status); }

  /** No server-initiated stream (SSE) is offered. */
  public function stream(): Response { return new Response('', 405, ['Allow' => 'POST', 'Cache-Control' => 'no-store']); } }
