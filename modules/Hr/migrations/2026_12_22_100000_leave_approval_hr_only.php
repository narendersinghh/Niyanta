<?php
// Leave is approved by HR and Super Admins only: reporting managers (the Manager role) no longer get the approve permission.
return ['up' => ["DELETE rp FROM role_permissions rp JOIN roles r ON r.id=rp.role_id WHERE rp.permission='hr.leave.approve' AND r.slug NOT IN ('hr','super_admin') AND NOT EXISTS (SELECT 1 FROM (SELECT role_id FROM role_permissions WHERE permission='hr.leave.manage') m WHERE m.role_id=rp.role_id)"], 'down' => []];
