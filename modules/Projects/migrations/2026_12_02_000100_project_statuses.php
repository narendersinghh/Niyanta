<?php
/* Project statuses are the client ones plus Completed: Active, On hold, Inactive, Completed. Planning becomes Active and
   Cancelled becomes Inactive (both kept apart from active work exactly as before). New projects start Active. */
return ['up' => [
"ALTER TABLE projects MODIFY status ENUM('planning','active','on_hold','inactive','completed','cancelled') NOT NULL DEFAULT 'active'",
"UPDATE projects SET status='active' WHERE status='planning'",
"UPDATE projects SET status='inactive' WHERE status='cancelled'",
"ALTER TABLE projects MODIFY status ENUM('active','on_hold','inactive','completed') NOT NULL DEFAULT 'active'",
], 'down' => [
"ALTER TABLE projects MODIFY status ENUM('planning','active','on_hold','inactive','completed','cancelled') NOT NULL DEFAULT 'planning'",
"UPDATE projects SET status='cancelled' WHERE status='inactive'",
"ALTER TABLE projects MODIFY status ENUM('planning','active','on_hold','completed','cancelled') NOT NULL DEFAULT 'planning'",
]];
