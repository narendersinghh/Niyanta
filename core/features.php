<?php
/**
 * Product structure: 3 bundles, each with switchable features. A feature owns permission
 * prefixes; disabling a feature (or its whole bundle) denies those permissions for everyone,
 * hides navigation/widgets and blocks the routes, data is never deleted. 'url' is the feature's main page (linked from
 * Settings › Features and the feature's settings section). 'requires' lists features it depends on: it is off while any of them is off.
 */
return [
  'people' => ['name' => 'HR & Employee Management', 'icon' => 'users', 'color' => '#12B5A0', 'description' => 'Employees, attendance & time, leave & holidays, payroll, reimbursements and company documents.', 'features' => [
    'employees' => ['name' => 'Employee directory & records', 'module' => 'hr', 'url' => '/hr/employees', 'icon' => 'id-card', 'perms' => ['hr.directory', 'hr.employees', 'hr.documents'], 'description' => 'Profiles, secure ID proofs & agreements, onboarding/offboarding.'],
    'attendance' => ['name' => 'Attendance & time tracking', 'module' => 'attendance', 'url' => '/time', 'icon' => 'timer', 'perms' => ['attendance'], 'description' => 'Desktop time tracker (Windows, macOS, Linux), attendance, timesheets and activity monitoring.'],
    'leave' => ['name' => 'Leave & holidays', 'module' => 'hr', 'url' => '/hr/leave', 'icon' => 'umbrella', 'perms' => ['hr.leave'], 'description' => 'Fixed & optional holidays, leave requests, balances and approvals.'],
    'payroll' => ['name' => 'Salary & payroll', 'module' => 'payroll', 'url' => '/payroll', 'icon' => 'wallet', 'perms' => ['payroll.view_own', 'payroll.manage', 'payroll.payslips', 'payroll.compensation'], 'description' => 'Compensation, payroll runs and payslips.'],
    'reimbursements' => ['name' => 'Reimbursements', 'module' => 'payroll', 'url' => '/reimbursements', 'icon' => 'receipt', 'perms' => ['payroll.reimbursements'], 'description' => 'Expense claims with receipts and approvals.'],
    'notices' => ['name' => 'Team notes', 'module' => 'notices', 'url' => '/notices', 'icon' => 'megaphone', 'perms' => ['notices'], 'description' => 'Notices, SOPs, guidelines or anything else people should be able to look up. Admins write for everyone, managers for their team.'],
    'company_docs' => ['name' => 'Company documents', 'module' => 'hr', 'url' => '/hr/documents', 'icon' => 'book', 'perms' => ['hr.company_docs'], 'description' => 'Policies, handbooks and forms shared with the team.']]],
  'work' => ['name' => 'Team & Work Management', 'icon' => 'folder', 'color' => '#0966F4', 'description' => 'Tasks & routines, projects, Kanban, milestones, change requests and work reports.', 'features' => [
    'todos' => ['name' => 'Tasks & routines', 'module' => 'todos', 'url' => '/todos', 'icon' => 'check-square', 'perms' => ['todos'], 'description' => 'Assignable one-time tasks and daily, weekly or monthly routines, no project needed.'],
    'notes' => ['name' => 'Notes', 'module' => 'notes', 'url' => '/notes', 'icon' => 'file-text', 'perms' => ['notes'], 'description' => 'Private notes and checklists for every team member, saved automatically and shared only with the people they choose.'],
    'projects' => ['name' => 'Projects & tasks', 'module' => 'projects', 'url' => '/projects', 'icon' => 'kanban', 'perms' => ['projects.view', 'projects.view_all', 'projects.manage', 'projects.delete', 'projects.tasks', 'projects.change_requests'], 'description' => 'Projects, services catalogue, milestones, Kanban, tasks, dependencies and change requests.'],
    'work_reports' => ['name' => 'Work reports', 'module' => 'projects', 'url' => '/work-reports', 'icon' => 'clipboard', 'perms' => ['projects.reports'], 'description' => 'Daily and weekly reports with manager approval.'],
    'company_reports' => ['name' => 'Company reports', 'module' => 'reports', 'url' => '/reports', 'icon' => 'trend-up', 'perms' => ['reports'], 'description' => 'How project managers, team members, projects and clients are doing, with charts, downloads and notes to people.']]],
  'clients' => ['name' => 'Client Management', 'icon' => 'briefcase', 'color' => '#FE8A29', 'description' => 'Clients and their journey, quotations, invoices, payments and financial reports.', 'features' => [
    'clients' => ['name' => 'Clients & journey', 'module' => 'crm', 'url' => '/clients', 'icon' => 'briefcase', 'perms' => ['crm.clients', 'crm.documents'], 'description' => 'Client profiles, contacts, timeline and documents.'],
    'client_links' => ['name' => 'Private client link', 'module' => 'crm', 'url' => '/client-requests', 'icon' => 'link', 'perms' => [], 'requires' => ['clients'], 'description' => 'A private page for each client, without a login: they send requests, photos, videos and files, see the status and the folders you share. Needs Clients & journey.'],
    'quotations' => ['name' => 'Quotations', 'module' => 'crm', 'url' => '/quotations', 'icon' => 'file-text', 'perms' => ['crm.quotations'], 'description' => 'Estimates that convert to invoices.'],
    'invoices' => ['name' => 'Invoices & payments', 'module' => 'crm', 'url' => '/invoices', 'icon' => 'receipt', 'perms' => ['crm.finance'], 'description' => 'Invoices, partial payments, PDFs and reminders.'],
    'finance_reports' => ['name' => 'Financial reports', 'module' => 'crm', 'url' => '/crm/reports', 'icon' => 'chart', 'perms' => ['crm.reports'], 'description' => 'Collections, aging and project financials.'],
    'meetings' => ['name' => 'Meeting notes & AI summaries', 'module' => 'meetings', 'url' => '/meetings', 'icon' => 'message', 'perms' => ['meetings'], 'requires' => ['clients'], 'description' => 'Transcripts and notes from any meeting platform (upload, notes inbox, Fireflies, Fathom, tl;dv) become client logs with Goraiya AI summaries. Never records audio. Needs Clients & journey.']]],
];
