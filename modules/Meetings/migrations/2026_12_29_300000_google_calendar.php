<?php
/* Google Calendar, meeting links and invitation answers.
   meeting_plans: one row per planned meeting (join link, Google options, the event on the organiser's calendar and its sync state, last reminder). No foreign key on activity_id
   on purpose: when a log entry is deleted the row stays until the cron job has also removed the Google event.
   meeting_google: one Google connection per member (tokens encrypted). meeting_google_events: the member's own next events (details encrypted, only ever read for that member). */
$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
return ['up' => [
"CREATE TABLE meeting_plans (activity_id INT UNSIGNED NOT NULL PRIMARY KEY, join_url VARCHAR(500) NULL, join_auto TINYINT(1) NOT NULL DEFAULT 0, invite_team TINYINT(1) NOT NULL DEFAULT 0, invite_contacts TINYINT(1) NOT NULL DEFAULT 0,
  google_user_id INT UNSIGNED NULL, google_event_id VARCHAR(100) NULL, google_link VARCHAR(500) NULL, google_guests TEXT NULL, google_hash CHAR(32) NULL, google_state VARCHAR(10) NULL, google_error VARCHAR(255) NULL, google_tries TINYINT UNSIGNED NOT NULL DEFAULT 0, google_next_at DATETIME NULL,
  reminded_for DATETIME NULL, updated_at DATETIME NULL, KEY idx_mp_queue (google_state, google_next_at), KEY idx_mp_guser (google_user_id, google_event_id))$t",
"ALTER TABLE meeting_attendees ADD COLUMN response VARCHAR(5) NULL, ADD COLUMN responded_at DATETIME NULL",
"CREATE TABLE meeting_google (user_id INT UNSIGNED NOT NULL PRIMARY KEY, email VARCHAR(190) NULL, refresh_enc TEXT NOT NULL, access_enc TEXT NULL, access_until DATETIME NULL, state VARCHAR(10) NOT NULL DEFAULT 'ok', last_sync_at DATETIME NULL, last_error VARCHAR(255) NULL, etag VARCHAR(190) NULL, etag_day DATE NULL, backoff_until DATETIME NULL, fail_count TINYINT UNSIGNED NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, updated_at DATETIME NULL,
  KEY idx_mg_sync (state, last_sync_at), CONSTRAINT fk_mg_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)$t",
"CREATE TABLE meeting_google_events (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, event_id VARCHAR(190) NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, data_enc TEXT NOT NULL, KEY idx_mge_user (user_id, ends_at), CONSTRAINT fk_mge_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)$t",
], 'down' => ['DROP TABLE IF EXISTS meeting_google_events, meeting_google, meeting_plans', 'ALTER TABLE meeting_attendees DROP COLUMN response, DROP COLUMN responded_at']];
