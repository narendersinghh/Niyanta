<?php
use Core\{DB, Settings};
use Modules\Admin\Services\UpdateService;

/** Updates run after the response (no 504 on slow hosts): the start, the guard, the status endpoint the page polls; the pre-update backup is database-only. */
return [
  'updates: apply needs a check first; begin creates a running row; the page polls its JSON status' => function () {
    $admin = (int) DB::value("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug='super_admin' LIMIT 1");
    act_as($admin);
    Settings::set('updates.last_check', []);
    $before = (int) DB::value('SELECT COUNT(*) FROM update_logs');
    http('POST', '/admin/updates/apply', ['confirm' => 'UPDATE']);
    assert_eq($before, (int) DB::value('SELECT COUNT(*) FROM update_logs'), 'nothing started without a check');
    $id = UpdateService::begin('release', '9.9.9', 'v9.9.9', $admin);
    $j = json_decode(http('GET', '/admin/updates/'.$id.'?format=json')->body(), true);
    assert_true($j['status'] === 'running' && !$j['finished'] && str_contains($j['log'], 'continues in the background'), 'running with a log');
    $page = http('GET', '/admin/updates/'.$id)->body();
    assert_true(str_contains($page, 'data-update-poll') && str_contains($page, 'refreshes by itself'), 'the page follows it');
    DB::update('update_logs', ['status' => 'success', 'finished_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
    assert_true(!str_contains(http('GET', '/admin/updates/'.$id)->body(), 'data-update-poll'), 'no polling once finished');
    DB::update('update_logs', ['status' => 'running', 'finished_at' => null, 'started_at' => date('Y-m-d H:i:s', time() - 3600)], 'id=?', [$id]);
    assert_true(str_contains(http('GET', '/admin/updates/'.$id)->body(), 'probably stopped'), 'a stuck update is explained');
    DB::delete('update_logs', 'id=?', [$id]);
    assert_true(str_contains((string) file_get_contents(NY_ROOT.'/modules/Admin/Services/UpdateService.php'), "BackupService::create('database'"), 'pre-update backup is database only'); },

  'updates page: the history is closed and lists the last 15; settings overview links every settings page once' => function () {
    act_as((int) DB::value("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.slug='super_admin' AND u.status='active' LIMIT 1")); $now = date('Y-m-d H:i:s');
    DB::insertMany('update_logs', array_map(static fn ($i) => ['from_version' => '0.0.'.$i, 'to_version' => '0.0.'.($i + 1), 'channel' => 'release', 'ref' => 'hist', 'status' => 'success', 'started_at' => $now], range(1, 18)));
    $b = (string) http('GET', '/admin/updates')->body(); DB::delete('update_logs', "ref='hist'", []);
    assert_true(str_contains($b, '<details class="card fold"><summary><h3>Update history'), 'closed'); assert_eq(15, substr_count($b, '<span class="mono">hist</span>'), 'last 15'); assert_true(str_contains($b, 'Last 15'), 'says so');
    preg_match_all('#<section class="card sl">.*?</section>#s', (string) http('GET', '/admin/settings')->body(), $m); preg_match_all('#<a href="([^"]+)"#', implode('', $m[0]), $l);
    assert_true(count($l[1]) > 8 && count($l[1]) === count(array_unique($l[1])), 'each page once');
    foreach ($l[1] as $u) { assert_eq(200, http('GET', $u)->status(), $u); } },

  'an update takes away files the new version no longer has, only its own, and a rollback brings them back' => function () {
    $dir = UpdateService::dir(); $had = is_file($dir.'/files.json') ? file_get_contents($dir.'/files.json') : null; $w = static function (string $f): void { @mkdir(dirname(NY_ROOT.'/'.$f), 0775, true); file_put_contents(NY_ROOT.'/'.$f, 'old'); };
    $own = 'modules/Zzown/keep.txt'; $gone = 'modules/Zzold/views/a.txt'; $up = 'assets/uploads/zz-logo.txt'; $still = 'core/version.php'; $git = is_dir(NY_ROOT.'/.git'); foreach ([$own, $gone, $up] as $f) { $w($f); }
    try {
      @unlink($dir.'/files.json'); assert_eq([], UpdateService::removeOld([$still], []), 'nothing without a list of the version before');
      file_put_contents($dir.'/files.json', json_encode([$gone, $up, $still, 'README.md', 'config/config.php', 'modules/../index.php', 'modules/Zzold/missing.txt', 5]));
      assert_eq([], UpdateService::removeOld([], []), 'nothing for an empty package');
      $zip = $dir.'/zz-test.zip'; $z = new ZipArchive(); $z->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE); $z->addFile(NY_ROOT.'/'.$gone, $gone); $z->close();
      if ($git) { assert_eq([], UpdateService::removeOld([$still], [])); }
      else {
        assert_eq([$gone], UpdateService::removeOld([$still], ['modules/Kept'])); assert_true(!is_dir(NY_ROOT.'/modules/Zzold') && is_dir(NY_ROOT.'/modules'), 'empty folders go too');
        foreach ([$own, $up, $still, 'README.md', 'index.php'] as $f) { assert_true(is_file(NY_ROOT.'/'.$f), $f.' stays'); }
        UpdateService::rollback($zip, []); assert_true(is_file(NY_ROOT.'/'.$gone), 'back after a rollback'); } }
    finally { foreach ([$own, $gone, $up] as $f) { @unlink(NY_ROOT.'/'.$f); } foreach (['modules/Zzown', 'modules/Zzold/views', 'modules/Zzold'] as $d) { @rmdir(NY_ROOT.'/'.$d); } @unlink($dir.'/zz-test.zip'); @unlink($dir.'/files.json'); if ($had !== null) { file_put_contents($dir.'/files.json', $had); } } },

  'the clean-up of 1.10.1 removes exactly the leftovers of older versions and notes the files of the package' => function () {
    if (is_dir(NY_ROOT.'/.git')) { return; }
    $up = (require NY_ROOT.'/modules/Admin/migrations/2026_12_31_100000_remove_old_files.php')['up']; $dir = UpdateService::dir();
    $old = ['modules/Ai/views/actions/show.php', 'modules/Ai/Services/Json.php', 'modules/Hr/views/leave/_history.php', 'assets/js/attendance-bg.js', 'tools/illustrations/lib.py', 'modules/Admin/views/modules/index.php'];
    $keep = ['modules/Ai/views/drawer.php', 'modules/Hr/views/leave/_balances.php', 'assets/uploads/zz-logo.txt', 'modules/Ai/views/own.php'];
    foreach (array_merge($old, array_slice($keep, 2)) as $x) { assert_true(!is_file(NY_ROOT.'/'.$x), $x.' is no file of this version'); @mkdir(dirname(NY_ROOT.'/'.$x), 0775, true); file_put_contents(NY_ROOT.'/'.$x, 'old'); }
    $all = count(UpdateService::fileList(NY_ROOT.'/modules')); @mkdir($dir.'/staging-9/core', 0775, true); file_put_contents($dir.'/staging-9/core/a.php', 'x');
    try {
      $up(); foreach ($old as $x) { assert_true(!is_file(NY_ROOT.'/'.$x), $x.' is gone'); } foreach ($keep as $x) { assert_true(is_file(NY_ROOT.'/'.$x), $x.' stays'); }
      assert_true(!is_dir(NY_ROOT.'/tools') && !is_dir(NY_ROOT.'/modules/Ai/views/actions'), 'empty folders'); assert_eq($all - 4, count(UpdateService::fileList(NY_ROOT.'/modules')), 'nothing else'); assert_eq(['core/a.php'], json_decode((string) file_get_contents($dir.'/files.json'), true)); }
    finally { UpdateService::rrmdir($dir.'/staging-9'); @unlink($dir.'/files.json'); foreach (array_slice($keep, 2) as $x) { @unlink(NY_ROOT.'/'.$x); } } },
];
