<?php
// Extra working hours in a month credited as leave: a new ledger kind 'extra_hours' (period = the worked month Y-m).
return [
  'up' => ["ALTER TABLE leave_ledger MODIFY kind ENUM('opening','allocation','accrual','adjustment','usage','carry_forward','expiry','shortage','reversal','extra_hours') NOT NULL"],
  'down' => ["DELETE FROM leave_ledger WHERE kind='extra_hours'", "ALTER TABLE leave_ledger MODIFY kind ENUM('opening','allocation','accrual','adjustment','usage','carry_forward','expiry','shortage','reversal') NOT NULL"]];
