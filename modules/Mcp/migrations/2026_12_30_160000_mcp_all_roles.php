<?php
/* AI apps are open to every role again, own ones included, each within its permissions: syncPermissions() adds the permission itself afterwards. */
return [
  'up' => static function (PDO $pdo): void {
    $pdo->exec("INSERT IGNORE INTO role_permissions (role_id, permission) SELECT id, 'mcp.use' FROM roles WHERE slug<>'super_admin'");
    try { foreach ($pdo->query('SELECT id FROM roles')->fetchAll(PDO::FETCH_COLUMN) as $id) { \Core\Cache::forget('perms_role_'.$id); } }
    catch (\Throwable) {} },
  'down' => [],
];
