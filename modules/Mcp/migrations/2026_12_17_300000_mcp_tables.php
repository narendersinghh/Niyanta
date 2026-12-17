<?php
/* AI apps (MCP server): OAuth clients registered by Claude, ChatGPT and other MCP clients (RFC 7591), the apps each person allowed (grants),
   and every token as a SHA-256 hash only: personal access tokens, authorization codes, access and refresh tokens. The module is switched on and
   mcp.use is granted to every existing role except Super Admin (who holds every permission); new installs get it from module.php. */
$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
return [
  'up' => static function (PDO $pdo) use ($t): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_clients (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, client_id VARCHAR(64) NOT NULL, name VARCHAR(100) NOT NULL, redirect_uris TEXT NOT NULL, created_ip VARCHAR(45) NULL, created_at DATETIME NOT NULL, last_used_at DATETIME NULL, UNIQUE KEY uq_mcpc_client (client_id), KEY idx_mcpc_created (created_at))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_grants (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL, revoked_at DATETIME NULL, UNIQUE KEY uq_mcpg_user_client (user_id, client_id), KEY idx_mcpg_client (client_id), CONSTRAINT fk_mcpg_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_mcpg_client FOREIGN KEY (client_id) REFERENCES mcp_clients(id) ON DELETE CASCADE)$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_tokens (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, grant_id INT UNSIGNED NULL, kind ENUM('pat','code','access','refresh') NOT NULL, name VARCHAR(100) NULL, token_hash CHAR(64) NOT NULL, redirect_uri VARCHAR(500) NULL, challenge VARCHAR(128) NULL, expires_at DATETIME NULL, last_used_at DATETIME NULL, last_ip VARCHAR(45) NULL, created_at DATETIME NOT NULL, revoked_at DATETIME NULL, UNIQUE KEY uq_mcpt_hash (token_hash), KEY idx_mcpt_user (user_id, kind, revoked_at), KEY idx_mcpt_grant (grant_id), KEY idx_mcpt_expires (expires_at), CONSTRAINT fk_mcpt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_mcpt_grant FOREIGN KEY (grant_id) REFERENCES mcp_grants(id) ON DELETE CASCADE)$t");
    $pdo->exec("INSERT INTO modules (`key`, enabled, updated_at) VALUES ('mcp', 1, '".date('Y-m-d H:i:s')."') ON DUPLICATE KEY UPDATE `key`=`key`");
    $pdo->exec("INSERT IGNORE INTO role_permissions (role_id, permission) SELECT id, 'mcp.use' FROM roles WHERE slug<>'super_admin'");
    try { \Core\Cache::forget('modules_state'); foreach ($pdo->query('SELECT id FROM roles')->fetchAll(PDO::FETCH_COLUMN) as $id) { \Core\Cache::forget('perms_role_'.$id); } }
    catch (\Throwable) {} },
  'down' => ['DROP TABLE IF EXISTS mcp_tokens, mcp_grants, mcp_clients', "DELETE FROM role_permissions WHERE permission LIKE 'mcp.%'", "DELETE FROM permissions WHERE `key` LIKE 'mcp.%'", "DELETE FROM modules WHERE `key`='mcp'"],
];
