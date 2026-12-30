<?php
use Core\{DB, Request, Response, Storage, ValidationException};
use Modules\Projects\Services\{Folders, ProjectAccess};

/** Folders and media in the Files tab: who may do what, nothing is lost, nothing crosses projects; parts of a file for players. */
function pfo_up(string $name, string $bytes): array { $f = tempnam(sys_get_temp_dir(), 'pf'); file_put_contents($f, $bytes); return ['name' => $name, 'type' => '', 'tmp_name' => $f, 'error' => 0, 'size' => strlen($bytes)]; }
function pfo_png(): string { return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='); }
function pfo_post(int $uid, string $path, array $post, array $files): Response {
  act_as($uid); $_FILES = ['files' => array_map(static fn ($k) => array_column($files, $k), array_combine($k = ['name', 'type', 'tmp_name', 'error', 'size'], $k))];
  $r = http('POST', $path, $post); $_FILES = [];
  return $r; }
function pfo_fx(): array {
  static $f = null; if ($f) { return $f; }
  $n = date('Y-m-d H:i:s'); $lead = make_user('manager', 'lead@folders.test'); $emp = make_user('employee', 'emp@folders.test'); $out = make_user('employee', 'out@folders.test');
  $mk = static fn (string $name) => DB::insert('projects', ['name' => $name, 'manager_id' => $lead, 'status' => 'active', 'created_by' => $GLOBALS['ADMIN_ID'], 'color' => 'lav', 'created_at' => $n, 'updated_at' => $n]);
  $p = $mk('Folders A'); $q = $mk('Folders B'); DB::insert('project_members', ['project_id' => $p, 'user_id' => $emp]); ProjectAccess::flush();
  return $f = compact('lead', 'emp', 'out', 'p', 'q'); }
function pfo_files(int $p, ?int $folder): array { return DB::column("SELECT original_name FROM files WHERE module='projects' AND entity_type='project' AND entity_id=? AND folder_id <=> ? ORDER BY id", [$p, $folder]); }

return [
  'folders: create, rename, show to the client, delete keeps the files; members create but do not manage' => function () {
    ['lead' => $lead, 'emp' => $emp, 'out' => $out, 'p' => $p, 'q' => $q] = pfo_fx();
    act_as($emp); assert_eq(302, http('POST', "/projects/$p/folders", ['name' => ' Photos ', 'client_visible' => '1'])->status()); $d = DB::first('SELECT * FROM project_folders WHERE project_id=?', [$p]); assert_true($d['name'] === 'Photos' && !$d['client_visible'], 'off, a member cannot open it for the client');
    foreach (['' => ['name' => 'X', 'client_visible' => '1'], '/delete' => []] as $x => $in) { assert_eq(403, http('POST', "/projects/$p/folders/{$d['id']}$x", $in)->status()); }
    act_as($out); assert_eq(404, http('POST', "/projects/$p/folders", ['name' => 'Mine'])->status()); assert_eq(404, http('GET', "/projects/$p?tab=files")->status());
    act_as($lead); http('POST', "/projects/$p/folders", ['name' => 'photos']); assert_eq(1, (int) DB::value('SELECT COUNT(*) FROM project_folders WHERE project_id=?', [$p]), 'no second folder of the same name'); assert_eq(404, http('POST', "/projects/$q/folders/{$d['id']}", ['name' => 'X'])->status(), 'folder of another project');
    http('POST', "/projects/$p/folders/{$d['id']}", ['name' => 'Site photos', 'client_visible' => '1']); $d = Folders::find($p, (int) $d['id']); assert_true($d['name'] === 'Site photos' && $d['client_visible']);
    pfo_post($lead, "/projects/$p/files", ['folder_id' => $d['id']], [pfo_up('keep.png', pfo_png())]); assert_eq(['keep.png'], pfo_files($p, (int) $d['id'])); act_as($lead); http('POST', "/projects/$p/folders/{$d['id']}/delete"); assert_true(!Folders::find($p, (int) $d['id']) && in_array('keep.png', pfo_files($p, null), true)); },

  'upload several files into a folder: a bad one is named, the others arrive; another project\'s folder is refused' => function () {
    ['lead' => $lead, 'emp' => $emp, 'out' => $out, 'p' => $p, 'q' => $q] = pfo_fx(); $d = Folders::create($p, 'Several', false, $lead); $far = Folders::create($q, 'Far', false, $lead);
    pfo_post($emp, "/projects/$p/files", ['folder_id' => $d], [pfo_up('a.png', pfo_png()), pfo_up('b.php', '<?php'), pfo_up('c.txt', 'words')]); assert_eq(['a.png', 'c.txt'], pfo_files($p, $d)); assert_true(str_contains(json_encode($_SESSION, JSON_UNESCAPED_SLASHES), 'b.php'));
    pfo_post($emp, "/projects/$p/files", ['folder_id' => $far], [pfo_up('lost.png', pfo_png())]); assert_true(!DB::value("SELECT 1 FROM files WHERE original_name='lost.png'")); assert_true(in_array(pfo_post($out, "/projects/$p/files", ['folder_id' => $d], [pfo_up('x.png', pfo_png())])->status(), [403, 404], true));
    act_as($emp); $b = http('GET', "/projects/$p?tab=files&folder=$d")->body(); assert_true(str_contains($b, 'a.png') && str_contains($b, 'loading="lazy"')); assert_true(str_contains(http('GET', "/projects/$p?tab=files&q=c.tx")->body(), 'c.txt'), 'search in all folders'); },

  'move: managers move everything, others only their own files, never across projects' => function () {
    ['lead' => $lead, 'emp' => $emp, 'p' => $p, 'q' => $q] = pfo_fx(); $d = Folders::create($p, 'Target', false, $lead); $far = Folders::create($q, 'Far target', false, $lead); pfo_post($lead, "/projects/$p/files", [], [pfo_up('boss.png', pfo_png())]); pfo_post($emp, "/projects/$p/files", [], [pfo_up('mine.png', pfo_png())]); pfo_post($lead, "/projects/$q/files", [], [pfo_up('other.png', pfo_png())]);
    $ids = DB::column("SELECT id FROM files WHERE original_name IN ('boss.png','mine.png','other.png')");
    act_as($emp); http('POST', "/projects/$p/files/move", ['ids' => $ids, 'folder_id' => $d]); assert_eq(['mine.png'], pfo_files($p, $d)); act_as($lead); http('POST', "/projects/$p/files/move", ['ids' => $ids, 'folder_id' => $far]); assert_eq(['mine.png'], pfo_files($p, $d));
    http('POST', "/projects/$p/files/move", ['ids' => [...$ids, ['x'], "1' OR 1=1"], 'folder_id' => $d]); assert_eq(['boss.png', 'mine.png'], pfo_files($p, $d)); assert_eq([], pfo_files($q, $far)); http('POST', "/projects/$p/files/move", ['ids' => $ids, 'folder_id' => 0]); assert_eq([], pfo_files($p, $d)); },

  'videos and sound only in projects, checked by content' => function () {
    ['lead' => $lead, 'p' => $p] = pfo_fx(); $mp4 = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom".str_repeat("\0", 40);
    pfo_post($lead, "/projects/$p/files", [], [pfo_up('clip.mp4', $mp4), pfo_up('fake.mp4', '<html><script>x</script></html>'), pfo_up('fake.mov', 'plain words')]); assert_eq(['video/mp4'], DB::column("SELECT mime FROM files WHERE original_name IN ('clip.mp4','fake.mp4','fake.mov')"));
    assert_throws(ValidationException::class, fn () => Storage::store(pfo_up('clip.mp4', $mp4), 'tasks'), 'elsewhere as before'); assert_eq(['video', 'image', 'audio', '', ''], array_map(Storage::kind(...), ['video/mp4', 'image/png', 'audio/mpeg', 'application/pdf', 'image/heic'])); },

  'parts of a file (Range): start, middle, end, impossible and unclear ranges' => function () {
    $f = tempnam(sys_get_temp_dir(), 'rg'); file_put_contents($f, '0123456789'); $get = static function (?string $range, string $if = '') use ($f): array {
      $was = $_SERVER; $_SERVER['REQUEST_METHOD'] = 'GET'; unset($_SERVER['HTTP_RANGE'], $_SERVER['HTTP_IF_RANGE']); if ($range !== null) { $_SERVER['HTTP_RANGE'] = $range; } if ($if) { $_SERVER['HTTP_IF_RANGE'] = $if; }
      Request::capture(); $r = Response::file($f, 'v.mp4', 'video/mp4', true); $_SERVER = $was; $h = $r->headers(); return [$r->status(), $h['Content-Range'] ?? '', $h['Content-Length'] ?? '', $h['ETag'] ?? '']; };
    foreach ([[null, 200, '', '10'], ['bytes=0-3', 206, 'bytes 0-3/10', '4'], ['bytes=4-', 206, 'bytes 4-9/10', '6'], ['bytes=-2', 206, 'bytes 8-9/10', '2'], ['bytes=8-99', 206, 'bytes 8-9/10', '2'], ['bytes=10-', 416, 'bytes */10', ''], ['bytes=5-2', 416, 'bytes */10', ''], ['bytes=0-1,4-5', 200, '', '10'], ['bytes=-', 200, '', '10'], ['lines=1-2', 200, '', '10']] as [$q, $s, $cr, $len]) { assert_eq([$s, $cr, $len], array_slice($get($q), 0, 3), (string) $q); }
    assert_eq(200, $get('bytes=0-3', '"old"')[0], 'file changed meanwhile'); assert_eq(206, $get('bytes=0-3', $get(null)[3])[0]); unlink($f); },
];
