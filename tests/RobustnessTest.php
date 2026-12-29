<?php
use Core\{App, DB, Mailer};
use Modules\Attendance\Services\TimeService;

/** Regressions from production logs: unsigned arithmetic in the timer SQL, the default mail sender from cron. */
return [
  'a phone photo stored on its side is turned upright, the turn note is gone' => function () {
    if (!function_exists('exif_read_data')) { return; }
    $im = imagecreatetruecolor(120, 80); imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 255)); imagefilledrectangle($im, 0, 40, 30, 79, imagecolorallocate($im, 255, 0, 0));
    ob_start(); imagejpeg($im, null, 95); $raw = (string) ob_get_clean();
    $tiff = "II*\0".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, 6, 0).pack('V', 0); $app = "Exif\0\0".$tiff; /* 6: turn a quarter to the right */
    $f = sys_get_temp_dir().'/ny-exif-'.bin2hex(random_bytes(4)).'.jpg'; file_put_contents($f, "\xFF\xD8\xFF\xE1".pack('n', strlen($app) + 2).$app.substr($raw, 2));
    assert_eq(6, (int) (exif_read_data($f)['Orientation'] ?? 0), 'the sample carries the note');
    assert_true(\Core\Storage::reencodeImage($f, 512)); $o = imagecreatefromjpeg($f); $c = imagecolorsforindex($o, imagecolorat($o, 10, 10));
    assert_eq([80, 120], [imagesx($o), imagesy($o)]); assert_true($c['red'] > 200 && $c['blue'] < 80, 'the bottom left corner is now top left');
    assert_true(!isset((@exif_read_data($f) ?: [])['Orientation'])); unlink($f); },
  'timer seconds: discarded idle larger than the elapsed time never breaks a query (BIGINT UNSIGNED out of range)' => function () {
    $u = make_user('employee', 'robust@unit.test', ['name' => 'Zz Robust']);
    DB::insert('time_entries', ['user_id' => $u, 'started_at' => date('Y-m-d H:i:s', time() - 60), 'last_heartbeat_at' => date('Y-m-d H:i:s'), 'is_running' => 1, 'discarded_seconds' => 600, 'source' => 'agent', 'status' => 'draft', 'created_at' => date('Y-m-d H:i:s')]);
    assert_eq(0, TimeService::secondsForUser($u, date('Y-m-d'), date('Y-m-d')), 'counts as 0, no SQL error');
    DB::update('users', ['status' => 'inactive'], 'id=?', [$u]); },

  'mail sender: no-reply@ the site domain from app_url, never localhost (cron has no HTTP_HOST)' => function () {
    $host = $_SERVER['HTTP_HOST'] ?? null; unset($_SERVER['HTTP_HOST']);
    $d = Mailer::domain();
    assert_true($d !== '' && $d !== 'localhost', 'a real domain: '.$d);
    $url = (string) App::config('app_url', '');
    if ($url !== '' && ($h = parse_url($url, PHP_URL_HOST)) && $h !== 'localhost' && !filter_var($h, FILTER_VALIDATE_IP)) { assert_eq(preg_replace('/^www\./', '', $h), $d, 'from app_url'); }
    if ($host !== null) { $_SERVER['HTTP_HOST'] = $host; } },

  'odd input: a list sent for a single field, endless numbers and broken UTF-8 are handled, never a server error' => function () {
    foreach ([['n' => ['x']], ['n' => '1e999']] as $in) { assert_throws(Core\ValidationException::class, fn () => Core\Validator::make($in, ['n' => 'required|numeric'])); }
    assert_throws(Core\ValidationException::class, fn () => Core\Validator::make(['t' => ['a' => 'b']], ['t' => 'nullable|max:20']));
    assert_eq(['l' => ['a']], Core\Validator::make(['l' => ['a']], ['l' => 'array']), 'lists stay lists');
    $_POST = ['t' => "caf\xE9 \xF0\x9F\x98", 'a' => ['b' => "ok \xFF"], 'n' => 'नमस्ते']; $_GET = [];
    $r = Core\Request::capture(); $_POST = [];
    assert_true(mb_check_encoding($r->str('t'), 'UTF-8') && str_starts_with($r->str('t'), 'caf') && mb_check_encoding($r->arr('a')['b'], 'UTF-8'), 'scrubbed'); assert_eq('नमस्ते', $r->str('n'));
    assert_eq('', e(['x'])); assert_eq('', selected(['x'], 'x'));
    assert_true(Core\Validator::isDate('2028-02-29') && !Core\Validator::isDate('2026-02-31') && !Core\Validator::isDate('')); },

  'database: a deadlock runs the transaction again, any other error does not' => function () {
    $dead = static function (int $code): PDOException { $e = new PDOException('x'); $e->errorInfo = ['40001', $code, 'x']; return $e; };
    $n = 0;
    $id = DB::transaction(static function () use (&$n, $dead) { $n++; $id = DB::insert('tags', ['name' => 'dead'.$n]); if ($n < 3) { throw $dead(1213); } return $id; });
    assert_eq(3, $n); assert_eq(1, (int) DB::value("SELECT COUNT(*) FROM tags WHERE name LIKE 'dead%'"), 'undone tries leave nothing'); assert_eq('dead3', DB::value('SELECT name FROM tags WHERE id=?', [$id]));
    $n = 0; assert_throws(PDOException::class, function () use (&$n, $dead) { DB::transaction(static function () use (&$n, $dead) { $n++; throw $dead(1062); }); }); assert_eq(1, $n);
    $n = 0; assert_throws(PDOException::class, function () use (&$n, $dead) { DB::transaction(static function () use (&$n, $dead) { $n++; throw $dead(1213); }); }); assert_eq(3, $n, 'gives up');
    DB::delete('tags', "name LIKE 'dead%'"); },

  'cron: a daily job is noted before it starts, so one the server kills does not start again every minute' => function () {
    $m = new ReflectionMethod(Core\Cron::class, 'due');
    Core\Cron::run(true, 'core.cleanup');
    $r = DB::first("SELECT * FROM cron_jobs WHERE name='core.cleanup'");
    assert_eq('success', $r['last_status']);
    DB::query("UPDATE cron_jobs SET last_status='running', last_run_at=? WHERE name='core.cleanup'", [date('Y-m-d 12:00:00')]); /* killed at noon */
    assert_true(!$m->invoke(null, ['daily' => '03:10'], strtotime(date('Y-m-d 12:00:00')), strtotime(date('Y-m-d 12:01:00'))), 'not again today');
 },
];
