<?php
/* AI apps (MCP) are for Super Admins only: drop the mcp.use permission from every role and revoke the tokens and connected apps of everyone else. */
return [
  'up' => static function (PDO $pdo): void {
    $now = date('Y-m-d H:i:s');
    $pdo->exec("DELETE FROM role_permissions WHERE permission='mcp.use'");
    $pdo->exec("DELETE FROM permissions WHERE `key`='mcp.use'");
    $other = "user_id IN (SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug<>'super_admin')";
    $pdo->exec("UPDATE mcp_tokens SET revoked_at='$now' WHERE revoked_at IS NULL AND $other");
    $pdo->exec("UPDATE mcp_grants SET revoked_at='$now' WHERE revoked_at IS NULL AND $other");
    try { foreach ($pdo->query('SELECT id FROM roles')->fetchAll(PDO::FETCH_COLUMN) as $id) { \Core\Cache::forget('perms_role_'.$id); } }
    catch (\Throwable) {} },
  'down' => [],
];
