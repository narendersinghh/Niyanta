<?php
namespace Core;

/** Private file storage outside the web root's reach (storage/ is denied by .htaccess). */
final class Storage {
  public const DOCS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'zip'];
  public const IMAGES = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
  /** Videos, sound and phone photos, for project folders and what clients send. MEDIA_TYPES: what they are served as. */
  public const MEDIA = ['mp4', 'm4v', 'mov', 'webm', 'mp3', 'm4a', 'wav', 'ogg', 'heic'];
  public const PROJECT = [...self::DOCS, ...self::MEDIA];
  private const MEDIA_TYPES = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'heic' => 'image/heic'];
  /** Types a browser may show itself, never run (with nosniff); everything else is a download. */
  public const INLINE = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'image/gif', 'video/mp4', 'video/quicktime', 'video/webm', 'audio/mpeg', 'audio/mp4', 'audio/wav', 'audio/ogg'];
  private const MIMES = ['pdf' => ['application/pdf'], 'png' => ['image/png'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'webp' => ['image/webp'], 'gif' => ['image/gif'], 'svg' => ['image/svg+xml', 'text/xml', 'text/plain'], 'ico' => ['image/x-icon', 'image/vnd.microsoft.icon'], 'txt' => ['text/plain'], 'csv' => ['text/plain', 'text/csv', 'application/csv'], 'zip' => ['application/zip'],
    'doc' => ['application/msword', 'application/octet-stream'], 'xls' => ['application/vnd.ms-excel', 'application/octet-stream'], 'ppt' => ['application/vnd.ms-powerpoint', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'], 'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'], 'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
    'mp4' => ['video/mp4', 'video/x-m4v', 'video/quicktime', 'video/3gpp', 'audio/mp4', 'audio/x-m4a'], 'm4v' => ['video/x-m4v', 'video/mp4', 'video/quicktime'], 'mov' => ['video/quicktime', 'video/mp4'], 'webm' => ['video/webm', 'audio/webm', 'video/x-matroska'],
    'mp3' => ['audio/mpeg', 'audio/mp3'], 'm4a' => ['audio/x-m4a', 'audio/mp4', 'video/mp4'], 'wav' => ['audio/x-wav', 'audio/wav', 'audio/vnd.wave'], 'ogg' => ['audio/ogg', 'application/ogg', 'video/ogg'], 'heic' => ['image/heic', 'image/heif', 'image/heic-sequence']];

  /** Never stored whatever a caller allows: anything a web server or browser could execute or render as a page. */
  public const DENIED = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps', 'pht', 'inc', 'cgi', 'pl', 'py', 'sh', 'bash', 'exe', 'bat', 'cmd', 'com', 'msi', 'scr', 'js', 'mjs', 'html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'xsl', 'swf', 'jar', 'htaccess', 'ini'];

  /** Decoding takes 4 bytes per pixel outside PHP's memory limit: a small file can hold a picture that uses up the server's memory. */
  private const MAX_PIXELS = 50000000;

  public static function root(): string { return NY_ROOT.'/storage/uploads'; }
  public static function path(string $rel): string {
    $rel = str_replace(['..', '\\', "\0"], '', $rel);
    return self::root().'/'.ltrim($rel, '/'); }

  /** Profile photo or logo: image only, 2 MB max, re-encoded to 512px (drops metadata and anything hidden in the file). Returns the stored path. */
  public static function avatar(array $file): string {
    $s = self::store($file, 'avatars', self::IMAGES, 2 * 1048576);
    self::reencodeImage(self::path($s['path']), 512);
    return $s['path']; }

  /**
   * Re-encode a raster image with GD when available (strips embedded scripts, EXIF and polyglot payloads) and cap its longer
   * side at $max pixels. Returns false when GD is missing or the file is not a decodable image. Animated GIFs lose animation.
   */
  public static function reencodeImage(string $path, int $max = 1024, int $quality = 85): bool {
    if (!function_exists('imagecreatefromstring')) { return false; }
    $raw = @file_get_contents($path);
    $img = $raw !== false && $raw !== '' ? @imagecreatefromstring($raw) : false;
    if (!$img) { return false; }
    $img = self::upright($img, $raw);
    $w = imagesx($img); $h = imagesy($img);
    $scale = min(1, $max / max(1, max($w, $h)));
    $nw = max(1, (int) round($w * $scale)); $nh = max(1, (int) round($h * $scale));
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $out = imagecreatetruecolor($nw, $nh);
    if ($ext !== 'jpg' && $ext !== 'jpeg') { imagealphablending($out, false); imagesavealpha($out, true); imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127)); }
    imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $tmp = $path.'.tmp';
    $ok = match ($ext) { 'png' => imagepng($out, $tmp, 6), 'gif' => imagegif($out, $tmp), 'webp' => function_exists('imagewebp') ? imagewebp($out, $tmp, $quality) : imagepng($out, $tmp, 6), default => imagejpeg($out, $tmp, $quality) };
    imagedestroy($img); imagedestroy($out);
    if ($ok && is_file($tmp) && filesize($tmp) > 0) { return rename($tmp, $path); }
    @unlink($tmp);
    return false; }

  /** Phones save photos lying on their side with a note how to turn them (EXIF orientation); the note is dropped on saving, so the picture itself is turned. */
  private static function upright(\GdImage $img, string $raw): \GdImage {
    if (!function_exists('exif_read_data') || !str_starts_with($raw, "\xFF\xD8")) { return $img; }
    $h = fopen('php://memory', 'r+b'); fwrite($h, $raw); rewind($h);
    $o = (int) ((@exif_read_data($h) ?: [])['Orientation'] ?? 1); fclose($h);
    if (in_array($o, [2, 4, 5, 7], true)) { imageflip($img, $o === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL); }
    $deg = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$o] ?? 0;
    return $deg ? (imagerotate($img, $deg, 0) ?: $img) : $img; }

  /** Largest file for project folders and client uploads in bytes: the setting, never above what PHP accepts here. */
  public static function mediaMax(): int {
    $ini = array_filter([ini_parse_quantity((string) ini_get('upload_max_filesize')), max(0, ini_parse_quantity((string) ini_get('post_max_size')) - 1048576)]);
    return min(max((int) Settings::get('storage.max_media_mb', 100), (int) Settings::get('storage.max_upload_mb', 10)) * 1048576, ...array_values($ini)); }

  /** What a browser can show in a page: image, video, audio or '' (a download, also HEIC photos and PDF). */
  public static function kind(string $mime): string { $k = strstr($mime, '/', true) ?: ''; return $mime !== 'application/pdf' && in_array($mime, self::INLINE, true) ? $k : ''; }

  /** Would the server still have 1 GB free after storing $bytes? (unknown counts as yes) */
  public static function room(int $bytes): bool { $free = @disk_free_space(is_dir(self::root()) ? self::root() : NY_ROOT); return $free === false || $free - $bytes > 1073741824; }

  /** Recordings with a rare brand or header are "application/octet-stream" to finfo: their own first bytes decide. */
  private static function mediaHead(string $ext, string $file): bool {
    $h = (string) file_get_contents($file, false, null, 0, 16); $box = substr($h, 4, 4);
    return match ($ext) { 'mp4', 'm4v', 'm4a' => $box === 'ftyp', 'mov' => in_array($box, ['ftyp', 'moov', 'mdat', 'wide', 'free', 'skip'], true), 'heic' => $box === 'ftyp' && in_array(substr($h, 8, 4), ['heic', 'heix', 'hevc', 'heim', 'heis', 'mif1', 'msf1'], true),
      'mp3' => str_starts_with($h, 'ID3') || strlen($h) > 1 && $h[0] === "\xFF" && (ord($h[1]) & 0xE0) === 0xE0, default => false }; }

  /** Validate & move an uploaded file. Returns [rel_path, original_name, mime, size]. */
  public static function store(array $file, string $dir, array $allowed = self::DOCS, ?int $maxBytes = null): array {
    $maxBytes ??= (int) Settings::get('storage.max_upload_mb', 10) * 1048576;
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) && PHP_SAPI !== 'cli') { throw new ValidationException(['file' => 'Upload failed. Please try again.']); }
    if ($file['size'] > $maxBytes) { throw new ValidationException(['file' => 'File is too large (max '.round($maxBytes / 1048576).' MB).']); }
    $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true) || in_array($ext, self::DENIED, true)) { throw new ValidationException(['file' => 'File type not allowed. Allowed: '.implode(', ', array_diff($allowed, self::DENIED))]); }
    $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'application/octet-stream';
    if ($mime === 'application/octet-stream' && isset(self::MEDIA_TYPES[$ext]) && self::mediaHead($ext, $file['tmp_name'])) { $mime = self::MIMES[$ext][0]; }
    if (isset(self::MIMES[$ext]) && !in_array($mime, self::MIMES[$ext], true)) { throw new ValidationException(['file' => 'File content does not match its extension.']); }
    if (in_array($ext, self::IMAGES, true)) {
      $i = @getimagesize($file['tmp_name']);
      if (!$i) { throw new ValidationException(['file' => 'The image could not be read.']); }
      if ($i[0] * $i[1] > self::MAX_PIXELS) { throw new ValidationException(['file' => 'The image is too large (max '.(self::MAX_PIXELS / 1000000).' megapixels). Make it smaller and try again.']); } }
    if (in_array($mime, ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/x-httpd-php', 'text/x-php', 'application/x-sh', 'text/x-shellscript'], true) || ($ext === 'txt' || $ext === 'csv') && preg_match('/<\?php|<script\b|<html\b/i', (string) file_get_contents($file['tmp_name'], false, null, 0, 65536))) { throw new ValidationException(['file' => 'This file looks like a script or web page and cannot be uploaded.']); }
    $dir = trim(preg_replace('/[^a-z0-9_\/-]/i', '', $dir), '/').'/'.date('Y/m');
    $abs = self::root().'/'.$dir;
    if (!is_dir($abs) && !mkdir($abs, 0775, true) && !is_dir($abs)) { throw new \RuntimeException('Cannot create upload directory'); }
    $name = bin2hex(random_bytes(16)).'.'.$ext;
    $ok = PHP_SAPI === 'cli' ? rename($file['tmp_name'], "$abs/$name") : move_uploaded_file($file['tmp_name'], "$abs/$name");
    if (!$ok) { throw new \RuntimeException('Could not save uploaded file'); }
    return ['path' => "$dir/$name", 'original_name' => mb_substr(basename((string) $file['name']), 0, 190), 'mime' => self::MEDIA_TYPES[$ext] ?? $mime, 'size' => (int) $file['size']]; }

  /** Store an upload and register it in the files table against an entity. $extra: more columns (folder_id), $meta: more for the audit entry. */
  public static function attach(array $file, string $module, string $type, int $entityId, string $category = 'general', array $allowed = self::DOCS, ?int $maxBytes = null, array $extra = [], array $meta = []): int {
    $s = self::store($file, $module, $allowed, $maxBytes);
    $id = DB::insert('files', ['module' => $module, 'entity_type' => $type, 'entity_id' => $entityId, 'category' => $category, 'disk_path' => $s['path'], 'original_name' => $s['original_name'], 'mime' => $s['mime'], 'size' => $s['size'], 'uploaded_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')] + $extra);
    Audit::log('file.upload', $type, $entityId, ['file_id' => $id, 'name' => $s['original_name']] + $meta);
    return $id; }

  public static function files(string $type, int $entityId, ?string $category = null): array {
    $sql = 'SELECT f.*, u.name AS uploader FROM files f LEFT JOIN users u ON u.id=f.uploaded_by WHERE f.entity_type=? AND f.entity_id=?';
    $p = [$type, $entityId];
    if ($category) { $sql .= ' AND f.category=?'; $p[] = $category; }
    return DB::all($sql.' ORDER BY f.id DESC', $p); }

  public static function remove(int $fileId): void {
    $f = DB::find('files', $fileId);
    if (!$f) { return; }
    @unlink(self::path($f['disk_path']));
    DB::delete('files', 'id=?', [$fileId]);
    Audit::log('file.delete', $f['entity_type'], (int) $f['entity_id'], ['file_id' => $fileId, 'name' => $f['original_name']]); }

  public static function dirSize(string $dir): int {
    $s = 0;
    if (!is_dir($dir)) { return 0; }
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) { $s += $f->getSize(); }
    return $s; } }
