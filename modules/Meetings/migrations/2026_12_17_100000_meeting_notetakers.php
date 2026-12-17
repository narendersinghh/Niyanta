<?php
/* Meeting note-takers (Fireflies, Fathom, tl;dv): several accounts per person and provider. The key hash (HMAC, never the key) keeps one row per key;
   existing Fireflies rows keep a NULL hash and are matched by their decrypted key when saved again. state / fail_count / synced_until drive the shared sync and back-off. */
return ['up' => [
"ALTER TABLE meeting_connections ADD COLUMN label VARCHAR(190) NULL AFTER provider, ADD COLUMN key_hash CHAR(64) NULL AFTER api_key_enc, ADD COLUMN synced_until DATETIME NULL AFTER last_sync_at, ADD COLUMN state VARCHAR(10) NULL AFTER last_status, ADD COLUMN fail_count TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER state, ADD KEY idx_mconn_user (user_id, provider), ADD KEY idx_mconn_provider (provider, last_sync_at)",
"ALTER TABLE meeting_connections DROP INDEX uq_mconn_user, ADD UNIQUE KEY uq_mconn_key (user_id, provider, key_hash)",
"UPDATE meeting_connections SET state='ok' WHERE last_status LIKE 'OK%'",
], 'down' => [
"DELETE c FROM meeting_connections c JOIN meeting_connections d ON d.user_id=c.user_id AND d.provider=c.provider AND d.id<c.id",
"ALTER TABLE meeting_connections ADD UNIQUE KEY uq_mconn_user (user_id, provider), DROP INDEX uq_mconn_key",
"ALTER TABLE meeting_connections DROP INDEX idx_mconn_user, DROP INDEX idx_mconn_provider, DROP COLUMN label, DROP COLUMN key_hash, DROP COLUMN synced_until, DROP COLUMN state, DROP COLUMN fail_count",
]];
