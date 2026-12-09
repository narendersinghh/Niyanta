<?php
// Offline tracking allowance (Settings › Attendance › Count offline time up to): online_at = the last heartbeat that arrived
// live, stale_at = when the server stopped the entry for lack of heartbeats (replayed offline beats may reopen it).
return ['up' => [
"ALTER TABLE time_entries ADD COLUMN IF NOT EXISTS online_at DATETIME NULL AFTER last_heartbeat_at, ADD COLUMN IF NOT EXISTS stale_at DATETIME NULL AFTER online_at",
], 'down' => [
"ALTER TABLE time_entries DROP COLUMN IF EXISTS stale_at, DROP COLUMN IF EXISTS online_at",
]];
