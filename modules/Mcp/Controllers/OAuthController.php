<?php
namespace Modules\Mcp\Controllers;
use Core\{Controller, Gate, Response, View};
use Modules\Mcp\Services\{Mcp, OAuth};

/**
 * OAuth for AI app connectors: discovery metadata (RFC 9728, RFC 8414), dynamic client registration (RFC 7591), the
 * consent page (signed in, CSRF) and the token and revocation endpoints. Machine endpoints answer JSON without a session.
 */
final class OAuthController extends Controller {
  private static function json(array $body, int $status = 200): Response { return new Response((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache', 'Access-Control-Allow-Origin' => '*']); }
  private static function off(): Response { return self::json(['error' => 'not_found', 'error_description' => 'The MCP server is switched off in this workspace.'], 404); }
  /** Form fields (RFC 6749) or, from lenient clients, a JSON body. */
  private function input(): array { return $_POST ?: (McpController::$body !== null ? (json_decode(McpController::$body, true) ?: []) : $this->request->json()); }

  public function resource(): Response { return Mcp::enabled() ? self::json(OAuth::resource())->header('Cache-Control', 'public, max-age=3600') : self::off(); }
  public function metadata(): Response { return Mcp::enabled() ? self::json(OAuth::metadata())->header('Cache-Control', 'public, max-age=3600') : self::off(); }

  public function register(): Response {
    if (!Mcp::enabled()) { return self::off(); }
    [$status, $body] = OAuth::register(McpController::$body !== null ? (json_decode(McpController::$body, true) ?: []) : $this->request->json(), $this->request->ip());
    return self::json($body, $status); }

  public function token(): Response {
    if (!Mcp::enabled()) { return self::off(); }
    [$status, $body] = OAuth::token($this->input());
    return self::json($body, $status); }

  public function revoke(): Response {
    if (Mcp::enabled()) { OAuth::revoke($this->input()); }
    return self::json([]); }

  /** Consent or error page; the CSP's form-action also allows the app's redirect origin (browsers apply it to the redirect after Allow). */
  private function page(array $d, int $status = 200, string $redirect = ''): Response {
    $r = new Response(View::render('mcp::consent', $d + ['title' => 'Connect an AI app', 'styles' => ['css/mcp.css'], 'u' => $this->user(), 'self' => $this->request->uri()], 'layouts/blank'), $status, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY']);
    $o = Mcp::origin($redirect);
    $o = $o !== '' && preg_match('#^https?://[a-z0-9.\-\[\]:]+$#', $o) ? ' '.$o : '';
    return $r->header('Content-Security-Policy', str_replace(["form-action 'self'", "frame-ancestors 'self'"], ["form-action 'self'".$o, "frame-ancestors 'none'"], Response::securityHeaders($this->request)['Content-Security-Policy'])); }

  /** Problems that stop the flow before the app is shown: switched off, no permission, bad request. */
  private function check(): array {
    if (!Mcp::enabled()) { return [null, 'Connecting AI apps is switched off in this workspace. Ask an administrator.', null]; }
    if (!Gate::allows('mcp.use', $this->user())) { return [null, 'Your role may not connect AI apps to this workspace. Ask an administrator.', null]; }
    return OAuth::request($this->request->all()); }

  public function show(): Response {
    [$p, $err, $back] = $this->check();
    if ($err) { return $back ? $this->redirect($back) : $this->page(['error' => $err], 400); }
    return $this->page(['p' => $p], 200, $p['redirect_uri']); }

  public function decide(): Response {
    [$p, $err, $back] = $this->check();
    if ($err) { return $back ? $this->redirect($back) : $this->page(['error' => $err], 400); }
    if ($this->request->body('decision') !== 'allow') { return $this->redirect(OAuth::redirect($p['redirect_uri'], ['error' => 'access_denied', 'error_description' => 'The person declined.', 'state' => $p['state'], 'iss' => Mcp::issuer()])); }
    return $this->redirect(OAuth::approve($this->user(), $p)); } }
