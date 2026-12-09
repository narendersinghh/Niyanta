<?php
// Monthly limit on manual time: entries over the limit wait as 'pending' until a project manager, reviewer, HR or super admin
// approves or rejects them (Services/ManualTime.php). Pending time is not counted anywhere until approved.
return ['up' => [
"ALTER TABLE time_entries MODIFY status ENUM('draft','submitted','approved','rejected','pending') NOT NULL DEFAULT 'draft'",
], 'down' => [
"UPDATE time_entries SET status='approved' WHERE status='pending'",
"ALTER TABLE time_entries MODIFY status ENUM('draft','submitted','approved','rejected') NOT NULL DEFAULT 'draft'",
]];
