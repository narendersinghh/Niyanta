<?php
// Grace time is counted per day from December 2026 on (setting payroll.day_grace_minutes, 10 by default). day_minutes: an employee's own minutes per day
// (NULL company setting, 0 off), taken over from the monthly minutes in the same proportion (90 a month = 10 a day). grace_minutes stays for older months.
return ['up' => ['ALTER TABLE payroll_employee_settings ADD COLUMN day_minutes SMALLINT UNSIGNED NULL AFTER grace_minutes', 'UPDATE payroll_employee_settings SET day_minutes=IF(grace_minutes=0, 0, LEAST(120, GREATEST(1, ROUND(grace_minutes/9)))) WHERE grace_minutes IS NOT NULL']];
