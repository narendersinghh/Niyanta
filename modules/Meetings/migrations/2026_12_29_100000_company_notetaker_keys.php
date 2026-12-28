<?php
/* The company-wide note-taker keys (Settings › Meeting notes) are gone: every connection belongs to a person now. A stored key (same encrypted value, never decrypted here)
   becomes a normal connection of the first active Super Admin, with the last sync times so nothing is imported twice or missed. The key hash stays NULL: the next sync fills it in
   (Notetakers::claim) and removes the row if that person had already connected the same key. An encrypted empty value is 60 characters, so anything longer holds a key. */
$at = static fn (string $k): string => "SUBSTRING_INDEX(SUBSTRING_INDEX(st.`value`, '\"$k\":\"', -1), '\"', 1)";
$when = static fn (string $k): string => 'CASE WHEN '.$at($k)." REGEXP '^20[0-9][0-9]-[0-9][0-9]-[0-9][0-9] [0-9][0-9]:[0-9][0-9]:[0-9][0-9]$' THEN ".$at($k).' ELSE NULL END';
$admin = "SELECT MIN(u.id) AS id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug='super_admin' AND u.status='active'";
$up = $down = [];
foreach (['fireflies', 'fathom', 'tldv'] as $p) {
  $up[] = "INSERT INTO meeting_connections (user_id, provider, label, api_key_enc, last_sync_at, synced_until, created_at, updated_at)
    SELECT a.id, '$p', 'Company account', s.`value`, ".$when('last_sync_at').', '.$when('synced_until').", NOW(), NOW()
    FROM settings s JOIN ($admin) a ON a.id IS NOT NULL LEFT JOIN settings st ON st.`key`='meetings.{$p}_company_state' WHERE s.`key`='meetings.{$p}_key' AND CHAR_LENGTH(s.`value`)>60";
  $down[] = "INSERT INTO settings (`key`, `value`, updated_at) SELECT 'meetings.{$p}_key', c.api_key_enc, NOW() FROM meeting_connections c WHERE c.provider='$p' AND c.label='Company account' ORDER BY c.id LIMIT 1 ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)";
  $down[] = "DELETE FROM meeting_connections WHERE provider='$p' AND label='Company account'"; }
$up[] = "DELETE FROM settings WHERE `key` IN ('meetings.fireflies_key','meetings.fathom_key','meetings.tldv_key','meetings.fireflies_company_state','meetings.fathom_company_state','meetings.tldv_company_state') AND EXISTS (SELECT 1 FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug='super_admin' AND u.status='active')";
return ['up' => $up, 'down' => $down];
