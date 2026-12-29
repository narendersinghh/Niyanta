<?php
use Modules\Mcp\Controllers\{AppsController, McpController, OAuthController};
use Modules\Mcp\Services\Tokens;

return [
  'key' => 'mcp', 'name' => 'AI apps (MCP)', 'icon' => 'link', 'order' => 61, 'version' => '1.0.0',
  'description' => 'Remote MCP server: use Niyanta from Claude, ChatGPT and other AI apps (personal access tokens or OAuth connectors), each person within their own role(s). Salary, payslips and bank or tax details are never sent to AI apps.',
  'permissions' => [
    'mcp.use' => ['label' => 'Connect own AI apps (MCP); they can only see and do what this person may', 'roles' => ['manager', 'hr', 'employee']],
  ],
  'nav' => [
    ['label' => 'AI apps (MCP)', 'icon' => 'link', 'color' => '#0966F4', 'url' => '/admin/ai-apps', 'perm' => '__super_admin', 'section' => 'system', 'order' => 7],
  ],
  'routes' => function (Core\Router $r): void {
    /* machine endpoints: bearer token or public OAuth, no session or CSRF (see App::runHttp) */
    $api = ['auth' => false, 'csrf' => false, 'throttle' => [600, 60]];
    $r->post('/mcp', [McpController::class, 'handle'], $api);
    $r->get('/mcp', [McpController::class, 'stream'], $api);
    $wk = ['auth' => false, 'csrf' => false, 'throttle' => [120, 60]];
    $r->get('/.well-known/oauth-protected-resource', [OAuthController::class, 'resource'], $wk);
    $r->get('/.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'resource'], $wk);
    $r->get('/.well-known/oauth-authorization-server', [OAuthController::class, 'metadata'], $wk);
    $r->post('/oauth/register', [OAuthController::class, 'register'], ['auth' => false, 'csrf' => false, 'throttle' => [20, 3600]]);
    $r->post('/oauth/token', [OAuthController::class, 'token'], ['auth' => false, 'csrf' => false, 'throttle' => [60, 60]]);
    $r->post('/oauth/revoke', [OAuthController::class, 'revoke'], ['auth' => false, 'csrf' => false, 'throttle' => [60, 60]]);
    /* consent page: the normal sign-in session (signed-out people go to /login and come back) */
    $r->get('/oauth/authorize', [OAuthController::class, 'show'], ['throttle' => [60, 60]]);
    $r->post('/oauth/authorize', [OAuthController::class, 'decide'], ['throttle' => [30, 60]]);
    $r->get('/account/ai-apps', [AppsController::class, 'index'], 'mcp.use');
    $r->post('/account/ai-apps/tokens', [AppsController::class, 'store'], ['perm' => 'mcp.use', 'throttle' => [10, 300]]);
    $r->post('/account/ai-apps/tokens/{id}/revoke', [AppsController::class, 'revokeToken'], 'mcp.use');
    $r->post('/account/ai-apps/apps/{id}/revoke', [AppsController::class, 'revokeApp'], 'mcp.use');
    $sa = ['perm' => '__super_admin'];
    $r->get('/admin/ai-apps', [AppsController::class, 'admin'], $sa);
    $r->post('/admin/ai-apps/tokens/{id}/revoke', [AppsController::class, 'adminRevokeToken'], $sa);
    $r->post('/admin/ai-apps/apps/{id}/revoke', [AppsController::class, 'adminRevokeApp'], $sa);
  },
  'cron' => [
    'prune' => ['daily' => '03:50', 'run' => [Tokens::class, 'prune']],
  ],
];
