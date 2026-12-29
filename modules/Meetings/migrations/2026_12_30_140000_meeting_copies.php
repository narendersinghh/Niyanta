<?php
/* Every member whose own note-taker recorded the meeting (one record per meeting, several copies) and the key of its video link. meeting_gone: hashes of deleted meetings, so the next fetch does not bring them back. dismissed_at: when notes were set aside (deleted 30 days later). References of all copies are kept as hashes in meeting_hashes. */
$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
return ['up' => [
"CREATE TABLE meeting_copies (transcript_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, tool VARCHAR(30) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (transcript_id, user_id), KEY idx_mcp_user (user_id), CONSTRAINT fk_mcp_t FOREIGN KEY (transcript_id) REFERENCES meeting_transcripts(id) ON DELETE CASCADE, CONSTRAINT fk_mcp_u FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)$t",
"ALTER TABLE meeting_transcripts ADD COLUMN link_key VARCHAR(120) NULL, ADD COLUMN dismissed_at DATETIME NULL, ADD KEY idx_mt_created (created_at)",
"CREATE TABLE meeting_gone (hash CHAR(64) NOT NULL PRIMARY KEY, deleted_at DATETIME NOT NULL, KEY idx_mgo_at (deleted_at))$t",
"UPDATE meeting_transcripts SET dismissed_at=NOW() WHERE status='dismissed'",
"DELETE FROM settings WHERE `key`='meetings.retention_days'",
"INSERT IGNORE INTO meeting_hashes (hash, transcript_id) SELECT SHA2(CONCAT('id:', external_id), 256), id FROM meeting_transcripts WHERE external_id IS NOT NULL",
], 'down' => ['DROP TABLE IF EXISTS meeting_copies, meeting_gone', 'ALTER TABLE meeting_transcripts DROP COLUMN link_key, DROP COLUMN dismissed_at, DROP KEY idx_mt_created']];
