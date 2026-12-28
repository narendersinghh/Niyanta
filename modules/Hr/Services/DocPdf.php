<?php
namespace Modules\Hr\Services;
use Core\{App, DB, Html, Storage};

/**
 * The PDF of a written company document, made from its text on the company letterhead (RichPdf). A published version is made once and kept in
 * storage/cache/docs (private); the file name holds a fingerprint of the text and the company details, so a change of either makes a new file.
 * Drafts are always made fresh and never kept.
 */
final class DocPdf {
  private static function dir(): string { return NY_ROOT.'/storage/cache/docs'; }
  private static function prefix(int $id): string { return self::dir().'/'.substr(md5((string) App::config('db.name', '')), 0, 6).'-'.$id.'-'; }

  /** Can the text be printed as a PDF? See RichPdf::check(). */
  public static function check(string $title, string $html, string $about = ''): array { return RichPdf::check($title.' '.$about.' '.company_name().' '.Html::text($html)); }

  private static function brand(): string { $c = (string) (setting('appearance.primary_color') ?: setting('branding.primary_color', '#5B4CF5')); return preg_match('/^#[0-9a-f]{6}$/i', $c) ? $c : '#5B4CF5'; }

  /** Everything that is printed around the text. $v: version number, 0 = draft. */
  private static function options(array $d, int $v, ?string $at): array {
    $logo = setting('branding.logo') ? NY_ROOT.'/assets/uploads/branding/'.basename((string) setting('branding.logo')) : null;
    $addr = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) setting('company.address', '')) ?: []), 'strlen'));
    if (count($addr) > 2) { $addr = [$addr[0], implode(', ', array_map(static fn ($l) => rtrim($l, ', '), array_slice($addr, 1)))]; }
    $line = $v ? 'Version '.$v.' · Published '.fdate($at) : 'Draft of '.fdate(date('Y-m-d'));
    return ['company' => company_name(), 'contact' => [...$addr, implode(' · ', array_filter([(string) setting('company.email', ''), (string) setting('company.phone', '')], 'strlen'))], 'logo' => $logo && is_file($logo) ? $logo : null, 'brand' => self::brand(),
      'kicker' => \Modules\Hr\Controllers\CompanyDocController::CATS[$d['category']][0] ?? 'Document', 'title' => $d['title'], 'about' => (string) ($d['description'] ?? ''), 'meta' => $line, 'footer' => company_name().' · '.$d['title'].' · '.($v ? 'Version '.$v.', '.fdate($at) : 'draft'), 'draft' => !$v]; }

  private static function render(int $id, string $html, array $o): string {
    $files = null;
    return RichPdf::render($html, $o + ['abs' => static fn (string $u): string => str_starts_with($u, '/') ? absolute_url($u) : $u,
      'file' => static function (int $fid) use ($id, &$files): ?string { $files ??= DB::pairs("SELECT id, disk_path FROM files WHERE module='hr' AND entity_type='company_doc' AND entity_id=?", [$id]); return isset($files[$fid]) ? Storage::path($files[$fid]) : null; }]); }

  /** Path of the kept PDF of a published version ($d: id, title, category, description, body_html, version, published_at). */
  public static function path(array $d): string {
    $id = (int) $d['id']; $v = max(1, (int) $d['version']); $o = self::options($d, $v, $d['published_at']);
    $path = self::prefix($id).'v'.$v.'-'.substr(hash('sha256', RichPdf::REV.json_encode($o).($o['logo'] ? filemtime($o['logo']) : '').$d['body_html']), 0, 20).'.pdf';
    if (is_file($path)) { return $path; }
    if (!is_dir(self::dir())) { @mkdir(self::dir(), 0775, true); }
    foreach (glob(self::prefix($id).'v'.$v.'-*.pdf') ?: [] as $old) { @unlink($old); }
    $tmp = $path.'.'.bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, self::render($id, (string) $d['body_html'], $o)) === false || !@rename($tmp, $path)) { @unlink($tmp); throw new \RuntimeException('The PDF could not be saved: storage/cache/docs is not writable.'); }
    return $path; }

  /** PDF of the working copy ($w from CompanyDocs::working()). */
  public static function draft(int $id, array $w): string { return self::render($id, $w['html'], self::options($w, 0, null)); }

  public static function name(string $title, int $v = 0): string { return mb_substr(trim((string) preg_replace('/[\/\\\\:*?"<>|\x00-\x1f]+/u', ' ', $title)), 0, 120).($v > 1 ? ' v'.$v : ($v ? '' : ' draft')).'.pdf'; }
  public static function forget(int $id): void { foreach (glob(self::prefix($id).'v*.pdf') ?: [] as $f) { @unlink($f); } } }
