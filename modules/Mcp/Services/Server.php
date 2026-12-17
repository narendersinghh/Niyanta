<?php
namespace Modules\Mcp\Services;
use Modules\Ai\Services\Tools;

/**
 * MCP JSON-RPC 2.0 over Streamable HTTP, stateless and JSON only (no SSE): initialize, ping, tools/list, tools/call;
 * notifications and client responses are accepted with 202. Read tools are the AI assistant's permission-scoped tools
 * (Modules\Ai\Services\Tools), write tools are WriteTools (only in read + write mode). Errors never carry stack traces.
 */
final class Server {
  /** Handle a decoded request body for $u. Returns [HTTP status, body] where a null body means 202 Accepted. */
  public static function handle(mixed $msg, array $u): array {
    if (is_array($msg) && $msg !== [] && array_is_list($msg)) {
      $out = [];
      foreach (array_slice($msg, 0, 20) as $m) { if (($r = self::one($m, $u)) !== null) { $out[] = $r; } }
      return $out ? [200, $out] : [202, null]; }
    $r = self::one($msg, $u);
    return $r === null ? [202, null] : [200, $r]; }

  public static function error(mixed $id, int $code, string $msg): array { return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]]; }

  private static function one(mixed $m, array $u): ?array {
    if (!is_array($m) || ($m['jsonrpc'] ?? null) !== '2.0' || array_is_list($m)) { return self::error(null, -32600, 'Invalid Request'); }
    if (!array_key_exists('method', $m)) { return null; } /* a response to a server request (we send none): nothing to answer */
    $id = $m['id'] ?? null;
    if (!is_string($m['method']) || (array_key_exists('id', $m) && !is_string($id) && !is_int($id))) { return self::error(is_string($id) || is_int($id) ? $id : null, -32600, 'Invalid Request'); }
    if (!array_key_exists('id', $m)) { return null; } /* notification (notifications/initialized, notifications/cancelled...) */
    $p = $m['params'] ?? [];
    if (!is_array($p)) { return self::error($id, -32602, 'Invalid params'); }
    $res = match ($m['method']) {
      'initialize' => self::initialize($p, $u),
      'ping' => new \stdClass(),
      'tools/list' => ['tools' => self::tools($u)],
      'tools/call' => self::call($p, $u),
      default => null };
    if ($res === null) { return self::error($id, -32601, 'Method not found: '.mb_substr($m['method'], 0, 60)); }
    if (is_array($res) && isset($res['_error'])) { return self::error($id, $res['_error'][0], $res['_error'][1]); }
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $res]; }

  private static function initialize(array $p, array $u): array {
    $v = $p['protocolVersion'] ?? '';
    return ['protocolVersion' => in_array($v, Mcp::PROTOCOLS, true) ? $v : Mcp::PROTOCOLS[0], 'capabilities' => ['tools' => ['listChanged' => false]],
      'serverInfo' => ['name' => 'Niyanta', 'title' => 'Niyanta', 'version' => defined('NY_VERSION') ? NY_VERSION : '1.0.0'],
      'instructions' => 'Niyanta is the work management app of '.company_name().'. You act as '.$u['name'].' ('.$u['role_name'].') with exactly their permissions: records they cannot see do not exist for you. Today is '.date('Y-m-d (l)').', timezone '.date_default_timezone_get().'. '
        .(Mcp::writable() ? 'Write tools change real data and notify colleagues: confirm with the user before creating or changing anything. ' : 'This workspace allows reading only. ').'Salary, payslips, bank details and tax or ID numbers are never available here. Results link to the Niyanta pages; share those links.']; }

  /** Tool definitions for $u: read tools, then write tools when the workspace allows writing. */
  public static function tools(array $u): array {
    $out = [];
    foreach (Tools::forUser($u) as $t) {
      if (Redact::tool($t['name'])) { continue; }
      $title = Tools::label($t['name']);
      $out[] = ['name' => $t['name'], 'title' => $title, 'description' => $t['description'], 'inputSchema' => $t['schema'], 'annotations' => ['title' => $title, 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false]]; }
    return Mcp::writable() ? [...$out, ...array_values(array_filter([...WriteTools::forUser($u), ...ActionTools::forUser($u)], static fn ($t) => !Redact::tool($t['name'])))] : $out; }

  private static function call(array $p, array $u): array {
    $name = $p['name'] ?? null; $args = $p['arguments'] ?? [];
    if (!is_string($name) || !preg_match('/^[a-z_]{1,64}$/', $name)) { return ['_error' => [-32602, 'Invalid params: name']]; }
    if (!is_array($args) || ($args !== [] && array_is_list($args))) { return ['_error' => [-32602, 'Invalid params: arguments must be an object']]; }
    if (Redact::tool($name)) { return ['_error' => [-32602, 'Unknown tool: '.$name]]; }
    if (WriteTools::exists($name)) { [$text, $err] = Mcp::writable() ? WriteTools::run($u, $name, $args) : [json_encode(['error' => 'AI apps may only read in this workspace (an administrator chose read-only).']), true]; }
    elseif (ActionTools::exists($name)) { [$text, $err] = Mcp::writable() ? ActionTools::run($u, $name, $args) : [json_encode(['error' => 'AI apps may only read in this workspace (an administrator chose read-only).']), true]; }
    elseif (method_exists(Tools::class, 't_'.$name)) { $text = Tools::run($u, $name, $args); $j = json_decode($text, true); $err = is_array($j) && isset($j['error']); }
    else { return ['_error' => [-32602, 'Unknown tool: '.$name]]; }
    return ['content' => [['type' => 'text', 'text' => Redact::json($text)]], 'isError' => $err]; } }
