<?php
use Core\{Auth, Crypto, DB, Settings};
use Modules\Attendance\Services\{DesktopApp, DesktopInstall};

/** A mirrored tracker release in a temp folder (manifest + update files with real sha512), like DesktopApp::sync() leaves it. */
function inst_mirror(bool $winExtras = true): array {
  $root = sys_get_temp_dir().'/ny-install-'.bin2hex(random_bytes(4));
  $v = '1.4.0'; $dir = "$root/$v"; mkdir($dir, 0775, true);
  $bin = ['niyanta-tracker-1.4.0-win-x64.exe' => 'MZ'.str_repeat('w', 200), 'niyanta-tracker-1.4.0-mac-arm64.zip' => 'PKarm', 'niyanta-tracker-1.4.0-mac-x64.zip' => 'PKx64', 'niyanta-tracker-1.4.0-mac-arm64.dmg' => 'dmg',
    'niyanta-tracker-1.4.0-linux-x86_64.AppImage' => "\x7fELF".str_repeat('a', 100)];
  if ($winExtras) { $bin += ['niyanta-tracker-1.4.0-win-x64.msi' => "\xd0\xcf\x11\xe0".str_repeat('m', 3 * 1048576), 'niyanta-tracker-1.4.0-win-x64.zip' => 'PK'.str_repeat('z', 2 * 1048576)]; }
  $sha = static fn (string $n): string => base64_encode(hash('sha512', $bin[$n], true));
  $yml = static fn (array $names): string => "version: $v\nfiles:\n".implode('', array_map(static fn ($n) => "  - url: $n\n    sha512: ".$sha($n)."\n    size: ".strlen($bin[$n])."\n", $names))."path: {$names[0]}\n";
  $bin['latest.yml'] = $yml(['niyanta-tracker-1.4.0-win-x64.exe']);
  $bin['latest-mac.yml'] = $yml(['niyanta-tracker-1.4.0-mac-x64.zip', 'niyanta-tracker-1.4.0-mac-arm64.zip']);
  $bin['latest-linux.yml'] = $yml(['niyanta-tracker-1.4.0-linux-x86_64.AppImage']);
  $files = [];
  foreach ($bin as $n => $c) { file_put_contents("$dir/$n", $c); $files[$n] = ['size' => strlen($c)] + (DesktopApp::classify($n) ?? []); }
  file_put_contents("$dir/manifest.json", json_encode(['version' => $v, 'tag' => 'tracker-v'.$v, 'name' => 'Niyanta Tracker v'.$v, 'published_at' => '2026-11-01T08:00:00Z', 'synced_at' => date('Y-m-d H:i:s'), 'files' => $files]));
  DesktopApp::$root = $root; DesktopApp::forget();
  return ['root' => $root, 'bin' => $bin]; }

function inst_cleanup(string $root): void { DesktopApp::$root = null; DesktopApp::forget(); exec('rm -rf '.escapeshellarg($root)); }

/** Fetch a public install route as a guest (no session), like curl / PowerShell do. */
function inst_get(string $path): Core\Response { act_as(null); unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_ACCEPT']); return http('GET', $path, [], false); }

return [
  'install keys: signed per user, 2 hours, bound to purpose, session version, status and permission' => function () {
    $emp = make_user('employee', 'emp@install.test');
    $now = time();
    $k = DesktopInstall::key($emp, $now);
    assert_true((bool) preg_match('/^'.$emp.'-\d{10}-[A-Za-z0-9_-]{32}$/', $k), 'key format: '.$k);
    assert_eq($now + 7200, DesktopInstall::expires($k), 'expires in 2 hours');
    assert_eq($emp, (int) (DesktopInstall::user($k)['id'] ?? 0), 'valid key');
    assert_true(!isset(DesktopInstall::user($k)['password_hash']), 'no password hash');
    [$uid, $exp, $sig] = explode('-', $k, 3);
    $flip = $sig[0] === 'A' ? 'B' : 'A';
    assert_eq(null, DesktopInstall::user("$uid-$exp-".$flip.substr($sig, 1)), 'tampered signature');
    assert_eq(null, DesktopInstall::user("$uid-".($exp + 60)."-$sig"), 'longer expiry needs a new signature');
    $other = make_user('employee', 'other@install.test');
    assert_eq(null, DesktopInstall::user("$other-$exp-$sig"), 'not transferable to another user');
    assert_eq(null, DesktopInstall::user($k, $now + 7201), 'expired after 2 hours');
    assert_eq(null, DesktopInstall::user(DesktopInstall::key($emp, $now + 3 * 3600), $now), 'not valid longer than 2 hours ahead');
    foreach (['', 'abc', "$emp-$exp", "$emp-$exp-$sig-x", "0-$exp-$sig", "$emp-$exp-".str_repeat('a', 31).'!'] as $bad) { assert_eq(null, DesktopInstall::user($bad), 'malformed: '.$bad); }
    $raw = substr(Crypto::sign('other-purpose', "$emp|$exp|".DB::value('SELECT session_version FROM users WHERE id=?', [$emp])), 0, 24);
    assert_eq(null, DesktopInstall::user("$emp-$exp-".rtrim(strtr(base64_encode($raw), '+/', '-_'), '=')), 'a signature for another purpose does not verify');
    Auth::bumpSessions($emp);
    assert_eq(null, DesktopInstall::user($k), 'sign out everywhere / password change revokes it');
    $k = DesktopInstall::key($emp);
    DB::update('users', ['status' => 'inactive'], 'id=?', [$emp]);
    assert_eq(null, DesktopInstall::user($k), 'inactive user');
    DB::update('users', ['status' => 'active'], 'id=?', [$emp]);
    $role = DB::insert('roles', ['slug' => 'contractor_inst', 'name' => 'Contractor', 'created_at' => date('Y-m-d H:i:s')]);
    $con = make_user('contractor_inst', 'con@install.test');
    assert_eq(null, DesktopInstall::user(DesktopInstall::key($con)), 'role without attendance.track');
    assert_true(DesktopInstall::user($k) !== null, 'still valid for the employee'); },

  'one-line install: scripts and files work with the key only, are safe, verified, throttled and audited' => function () {
    $emp = (int) DB::value("SELECT id FROM users WHERE email='emp@install.test'");
    ['root' => $root, 'bin' => $bin] = inst_mirror();
    $oldTok = (string) Settings::get('updates.github_token', '');
    Settings::set('updates.github_token', 'github_pat_SECRETunitTOKEN123');
    try {
      act_as($emp);
      $html = (string) http('GET', '/time')->body();
      assert_true(str_contains($html, 'Install with one command') && str_contains($html, 'No security warnings') && str_contains($html, 'data-ol="windows"') && str_contains($html, 'data-ol="mac"'), 'commands on the download card');
      assert_true((bool) preg_match('#curl -fsSL &quot;http://localhost/time/desktop/install\.sh\?k=('.$emp.'-\d{10}-[A-Za-z0-9_-]{32})&quot; \| bash#', $html, $m), 'curl | bash command with a personal key');
      $k = $m[1];
      // Windows: the browser download first, a readable two-step PowerShell command second, never irm | iex
      $raw = html_entity_decode($html, ENT_QUOTES);
      assert_true(str_contains($html, 'Download for Windows') && str_contains($html, '/time/desktop/download/niyanta-tracker-1.4.0-win-x64.exe') && str_contains($html, '<b>More info</b>, then <b>Run anyway</b>'), 'Windows: browser download with SmartScreen steps');
      assert_true(!preg_match('/\birm\b|\biex\b|Invoke-Expression|install\.ps1/i', $raw), 'no download cradle on the page');
      $win = '$f = "$env:USERPROFILE\\Downloads\\niyanta-tracker-1.4.0-win-x64.exe"; Invoke-WebRequest -Uri \'http://localhost/time/desktop/get/niyanta-tracker-1.4.0-win-x64.exe?k='.$k.'\' -OutFile $f -UseBasicParsing; if (-not (Test-Path -LiteralPath $f)) { Write-Host \'Windows Security blocked the setup. Open Windows Security, Protection history, choose the Niyanta Tracker entry, Actions, Allow on device, then run the command again.\' } elseif ((Get-FileHash -Algorithm SHA512 -LiteralPath $f).Hash -eq \''.strtoupper(hash('sha512', $bin['niyanta-tracker-1.4.0-win-x64.exe'])).'\') { Start-Process -FilePath $f }';
      assert_true(str_contains($raw, $win), 'PowerShell: save to Downloads, check sha512, open');
      assert_eq('$f = "$env:USERPROFILE\\Downloads\\a.exe"; Invoke-WebRequest -Uri \'http://localhost/time/desktop/get/a.exe?k=K\' -OutFile $f -UseBasicParsing; if (-not (Test-Path -LiteralPath $f)) { Write-Host \'Windows Security blocked the setup. Open Windows Security, Protection history, choose the Niyanta Tracker entry, Actions, Allow on device, then run the command again.\' } else { Start-Process -FilePath $f }', DesktopInstall::windowsCommand('K', ['name' => "a.ex\"';e", 'sha512' => '']), 'no checksum: download and open; the file name cannot break out of the quotes');
      assert_true(!str_contains($html, 'SECRETunitTOKEN'), 'GitHub token never on the page');
      // Windows Security quarantines the setup: the MSI installer and the portable zip, with sizes, after the main download
      $alt = strpos($html, 'If Windows Security blocks the setup');
      assert_true($alt !== false && $alt > strpos($html, 'Download for Windows'), 'alternatives after the main Windows download');
      assert_true(str_contains($html, '/time/desktop/download/niyanta-tracker-1.4.0-win-x64.msi') && (bool) preg_match('#Download the MSI installer <span class="muted">3 MB</span>#', $html), 'MSI with its size');
      assert_true(str_contains($html, '/time/desktop/download/niyanta-tracker-1.4.0-win-x64.zip') && (bool) preg_match('#Portable version \(\.zip\) <span class="muted">2 MB</span>#', $html) && str_contains($html, 'Niyanta Tracker.exe</span>, no installation'), 'portable zip with its size and how to run it');
      assert_eq(1, substr_count($html, 'Download for Windows'), 'one main Windows button (the setup), not one per file');
      assert_true(str_contains($html, 'choose <b>Keep</b>') && !preg_match('/\x{2014}/u', $html), 'Keep / SmartScreen guidance, no em dashes');
      foreach (['niyanta-tracker-1.4.0-win-x64.msi', 'niyanta-tracker-1.4.0-win-x64.zip'] as $n) {
        $r = http('GET', '/time/desktop/download/'.$n);
        assert_true($r->status() === 200 && str_starts_with((string) ($r->headers()['Content-Disposition'] ?? ''), 'attachment;') && ($r->headers()['Content-Length'] ?? '') === (string) strlen($bin[$n]), $n.' downloads: '.$r->status()); }
      act_as((int) $GLOBALS['ADMIN_ID']); http('POST', "/login-as/$emp"); \Core\Auth::forget(); \Core\Gate::flush();
      assert_true(\Core\Auth::id() === $emp && !str_contains($h2 = (string) http('GET', '/time')->body(), 'install.sh?k=') && !str_contains($h2, '?k='), 'no personal key for a Super Admin logged in as the person');
      act_as($emp);
      $f = DesktopInstall::files();
      assert_true($f['windows_msi']['sha512'] === hash('sha512', $bin['niyanta-tracker-1.4.0-win-x64.msi']) && $f['windows_zip']['sha512'] === hash('sha512', $bin['niyanta-tracker-1.4.0-win-x64.zip']), 'MSI and zip sha512 although no update file lists them');

      // bash script (macOS + Linux)
      $r = inst_get('/time/desktop/install.sh?k='.$k);
      $sh = $r->body();
      assert_true($r->status() === 200 && str_starts_with((string) ($r->headers()['Content-Type'] ?? ''), 'text/plain') && str_contains((string) ($r->headers()['Cache-Control'] ?? ''), 'no-store'), 'plain text, not cached');
      assert_true(str_starts_with($sh, "#!/usr/bin/env bash\n") && str_contains($sh, "set -euo pipefail\n") && str_ends_with($sh, "main \"\$@\"\n"), 'strict mode, everything inside main()');
      assert_true(str_contains($sh, "BASE='http://localhost/time/desktop/get/'") && str_contains($sh, "KEY='$k'") && str_contains($sh, "VERSION='1.4.0'"), 'workspace URL, key and version');
      $hex = static fn (string $n): string => hash('sha512', $bin[$n]);
      assert_true(str_contains($sh, "MAC_ARM64='niyanta-tracker-1.4.0-mac-arm64.zip'") && str_contains($sh, "MAC_ARM64_SHA='".$hex('niyanta-tracker-1.4.0-mac-arm64.zip')."'") && str_contains($sh, "MAC_X64_SHA='".$hex('niyanta-tracker-1.4.0-mac-x64.zip')."'"), 'macOS zips with sha512 (hex)');
      assert_true(str_contains($sh, "LINUX='niyanta-tracker-1.4.0-linux-x86_64.AppImage'") && str_contains($sh, "LINUX_SHA='".$hex('niyanta-tracker-1.4.0-linux-x86_64.AppImage')."'"), 'Linux AppImage with sha512');
      assert_true(str_contains($sh, 'ditto -x -k') && str_contains($sh, 'xattr -cr "$dest"') && str_contains($sh, '/Applications') && str_contains($sh, '$HOME/Applications') && str_contains($sh, '.local/bin') && str_contains($sh, 'niyanta-tracker.desktop'), 'extracts, clears quarantine, user folders');
      assert_true(!str_contains($sh, 'SECRETunitTOKEN') && !str_contains($sh, 'github.com') && !preg_match('/[^\x09\x0a\x20-\x7e]/', $sh), 'no token, no GitHub, ASCII only');
      $tmp = tempnam(sys_get_temp_dir(), 'inst'); file_put_contents($tmp, $sh);
      exec('bash -n '.escapeshellarg($tmp).' 2>&1', $o, $rc); assert_eq(0, $rc, 'bash -n: '.implode("\n", $o));
      assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='tracker.install_script' AND user_id=? AND meta LIKE '%\"sh\"%'", [$emp]), 'script fetch audited for the key owner');

      // PowerShell script (Windows)
      $ps = inst_get('/time/desktop/install.ps1?k='.$k)->body();
      assert_true(str_starts_with($ps, '# Niyanta Tracker installer for Windows') && str_contains($ps, "& {\n") && str_ends_with(rtrim($ps), '}'), 'runs in a script block');
      assert_true(str_contains($ps, "\$url = 'http://localhost/time/desktop/get/niyanta-tracker-1.4.0-win-x64.exe?k=$k'") && str_contains($ps, "\$sha = '".strtoupper($hex('niyanta-tracker-1.4.0-win-x64.exe'))."'"), 'installer url and sha512');
      assert_true(str_contains($ps, 'Invoke-WebRequest -Uri $url -OutFile $out -UseBasicParsing') && str_contains($ps, "Join-Path \$env:USERPROFILE 'Downloads'") && str_contains($ps, 'Get-FileHash -Algorithm SHA512') && str_contains($ps, 'Start-Process -FilePath $out'), 'downloads to Downloads without a browser, checks, opens the setup');
      assert_true(!str_contains($ps, '/S') && !preg_match('/-Wait|-WindowStyle|Hidden|Unblock-File|SecurityProtocol|ExecutionPolicy|env:TEMP|DownloadString|FromBase64/i', $ps), 'no silent install, hidden window or download-cradle patterns antivirus flags');
      assert_true(!preg_match('/^\s*exit\b/mi', $ps) && !str_contains($ps, 'SECRETunitTOKEN') && !preg_match('/[^\x09\x0a\x20-\x7e]/', $ps), 'never exits the window, no token, ASCII only');
      assert_eq(substr_count($ps, '{'), substr_count($ps, '}'), 'balanced braces');
      assert_true(str_contains($ps, 'WindowsBuiltInRole]::Administrator') && str_contains($ps, 'Win32_ComputerSystem') && str_contains($ps, 'not Run as administrator'), 'an administrator window of another account is refused (the per-user setup would land in its profile)');
      assert_true(str_contains($ps, "'virus|potentially unwanted'") && str_contains($ps, 'Smart App Control'), 'Defender and Smart App Control blocks are explained');

      // expired or forged keys: a script that only explains
      foreach (['/time/desktop/install.sh?k=', '/time/desktop/install.sh?k='.$emp.'-'.(time() - 10).'-'.substr($k, -32)] as $p) {
        $b = inst_get($p)->body();
        assert_true(str_contains($b, 'expired or is not valid') && str_contains($b, 'exit 1') && !str_contains($b, 'BASE='), 'invalid: explains only'); }
      assert_true(str_contains(inst_get('/time/desktop/install.ps1?k=nope')->body(), 'expired or is not valid'), 'ps1 invalid');

      // installer files
      $r = inst_get('/time/desktop/get/niyanta-tracker-1.4.0-mac-arm64.zip?k='.$k);
      assert_true($r->status() === 200 && ($r->headers()['Content-Length'] ?? '') === '5' && str_starts_with((string) ($r->headers()['Content-Disposition'] ?? ''), 'attachment;'), 'zip served: '.$r->status());
      assert_true((bool) DB::value("SELECT 1 FROM audit_logs WHERE action='tracker.download' AND user_id=? AND meta LIKE '%install command%'", [$emp]), 'download audited');
      assert_eq(403, inst_get('/time/desktop/get/niyanta-tracker-1.4.0-mac-arm64.zip?k=bad')->status(), 'needs the key');
      assert_eq(403, inst_get('/time/desktop/get/niyanta-tracker-1.4.0-mac-arm64.zip')->status(), 'no key');
      foreach (['latest-mac.yml', 'manifest.json', '..%2Fmanifest.json', 'niyanta-tracker-9.9.9-win-x64.exe'] as $n) { assert_eq(404, inst_get('/time/desktop/get/'.$n.'?k='.$k)->status(), 'only installers: '.$n); }

      // throttled per address
      for ($i = 0; $i < 310 && ($s = inst_get('/time/desktop/install.ps1?k='.$k)->status()) === 200; $i++) { }
      assert_eq(429, $s, 'throttled');
      DB::query("DELETE FROM rate_limits"); }
    finally { Settings::set('updates.github_token', $oldTok); inst_cleanup($root); } },

  'Windows alternatives: a release without the MSI and the zip shows only the setup; Settings › Updates lists every file' => function () {
    $emp = (int) DB::value("SELECT id FROM users WHERE email='emp@install.test'");
    ['root' => $root] = inst_mirror(false);
    try {
      act_as($emp);
      $html = (string) http('GET', '/time')->body();
      assert_true(str_contains($html, 'Download for Windows') && !str_contains($html, 'If Windows Security blocks the setup') && !str_contains($html, '.msi'), 'older release: no alternatives block');
      inst_cleanup($root);
      ['root' => $root] = inst_mirror();
      act_as((int) $GLOBALS['ADMIN_ID']);
      $html = (string) http('GET', '/admin/updates')->body();
      assert_true(str_contains($html, 'niyanta-tracker-1.4.0-win-x64.msi</span> · Windows MSI installer · 3 MB') && str_contains($html, 'niyanta-tracker-1.4.0-win-x64.zip</span> · Windows portable (.zip) · 2 MB') && str_contains($html, 'niyanta-tracker-1.4.0-mac-x64.zip</span> · macOS zip') && str_contains($html, '7 installers'), 'mirror status lists the MSI and the portable zip'); }
    finally { inst_cleanup($root); } },

  'one-line install: nothing mirrored yet, and plain-HTTP workspaces get no commands' => function () {
    $emp = (int) DB::value("SELECT id FROM users WHERE email='emp@install.test'");
    $root = sys_get_temp_dir().'/ny-install-empty-'.bin2hex(random_bytes(4));
    DesktopApp::$root = $root; DesktopApp::forget();
    try {
      $k = DesktopInstall::key($emp);
      assert_true(str_contains(inst_get('/time/desktop/install.sh?k='.$k)->body(), 'not available on this workspace yet'), 'nothing to install');
      act_as($emp);
      assert_true(!str_contains((string) http('GET', '/time')->body(), 'Install with one command'), 'no commands without a release');
      $cfg = \Core\App::config('app_url');
      \Core\App::setConfig(['app_url' => 'http://team.example.com'] + \Core\App::config());
      assert_true(!DesktopInstall::available(), 'http workspace: no curl | bash');
      \Core\App::setConfig(['app_url' => 'https://team.example.com'] + \Core\App::config());
      assert_true(DesktopInstall::available(), 'https workspace');
      \Core\App::setConfig(['app_url' => $cfg] + \Core\App::config()); }
    finally { inst_cleanup($root); } },
  'install: a Microsoft Store link in settings makes the Store the default Windows install, the direct download a fallback, no PowerShell' => function () {
    $u = (int) \Core\DB::value("SELECT id FROM users WHERE status='active' LIMIT 1");
    act_as($u);
    \Core\Settings::set('attendance.tracker_store_url', 'https://apps.microsoft.com/detail/9TESTAPP');
    $h = http('GET', '/time')->body();
    assert_true(str_contains($h, 'Get it from Microsoft Store') && str_contains($h, 'https://apps.microsoft.com/detail/9TESTAPP') && !str_contains($h, 'Or use PowerShell'), 'Store first');
    \Core\Settings::set('attendance.tracker_store_url', '');
    $h = (string) http('GET', '/time')->body();
    assert_true(!str_contains($h, 'Get it from Microsoft Store'), 'no Store button without a link');
    assert_true(str_contains($h, 'Smart App Control blocked an app') && str_contains($h, 'Ask your administrator') && str_contains($h, 'Allow on device'), 'help for Smart App Control and Defender blocks'); },
];
