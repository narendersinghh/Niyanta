<?= partial($payEdit ? 'payroll::employees/_pay' : 'payroll::employees/_own', ['emp' => $emp, 'self' => $self] + $pay) ?>
