<?php
// Files of earlier versions that no version since uses: updates only copied files over the app and never took old ones away. Exactly these are removed, nothing else;
// the update made a copy of the code before, so a failed update brings them back. Then the files of this package are noted, and from the next update on
// UpdateService::removeOld() takes away what a new version no longer has (this update still runs with the UpdateService of the version before).
return ['up' => static function (): void {
  if (!is_dir(NY_ROOT.'/.git')) {
    $old = ['assets/js/attendance-bg.js', 'modules/Admin/views/modules/index.php', 'modules/Attendance/views/settings_page.php', 'modules/Attendance/views/timesheets/approvals.php', 'modules/Projects/views/projects/task_modal.php', 'modules/Projects/views/services/bulk_dialog.php', 'tools/.htaccess', 'tools/illustrations/lib.py', 'tools/illustrations/scenes.py'];
    foreach (['modules/Ai/Controllers/' => 'ActionController AssistantController SearchController', 'modules/Ai/Services/' => 'AiClient Context HttpProvider Json MockProvider NlSearch OpenAiProvider OpenRouterProvider Prompts ProviderInterface',
      'modules/Ai/tests/' => 'ai_test', 'modules/Ai/views/' => 'actions/index actions/show disabled index partials/widget search settings_page', 'modules/Attendance/views/partials/' => 'installers ts_summary',
      'modules/Hr/views/' => 'employees/edit employees/tab_leave leave/_history widgets/docs_ack'] as $dir => $names) { foreach (explode(' ', $names) as $n) { $old[] = $dir.$n.'.php'; } }
    foreach ($old as $f) { if (is_file(NY_ROOT.'/'.$f)) { @unlink(NY_ROOT.'/'.$f); } }
    foreach (['modules/Admin/views/modules', 'modules/Ai/views/actions', 'modules/Ai/views/partials', 'modules/Attendance/views/timesheets', 'modules/Attendance/views/partials', 'tools/illustrations', 'tools'] as $d) { if (is_dir(NY_ROOT.'/'.$d)) { @rmdir(NY_ROOT.'/'.$d); } } }
  $s = glob(NY_ROOT.'/storage/updates/staging-*', GLOB_ONLYDIR) ?: [];
  if (count($s) === 1) {
    $l = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($s[0], FilesystemIterator::SKIP_DOTS)) as $f) { if ($f->isFile()) { $l[] = str_replace('\\', '/', substr($f->getPathname(), strlen($s[0]) + 1)); } }
    @file_put_contents(NY_ROOT.'/storage/updates/files.json', json_encode($l, JSON_UNESCAPED_SLASHES)); } }, 'down' => []];
