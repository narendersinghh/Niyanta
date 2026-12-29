<?php
namespace Modules\Hr\Services;

/**
 * PDF of a rich text document (sanitised HTML from Core\Html): A4, company letterhead on the first page, headings with bookmarks, paragraphs,
 * bold / italic / underline / strikethrough / code, links, bulleted, numbered and check lists (nested), quotes, tables (rows split over pages,
 * the head repeated), images, page breaks and a footer with version, date and page numbers. No library: it uses the standard PDF fonts
 * (Windows-1252 letters) plus a small drawn font for signs those fonts lack (rupee, arrows, ticks). Text in other scripts cannot be shaped
 * here: ask check() first and offer the browser's print view when it says so. Core\Pdf (invoices, payslips) is separate and untouched.
 */
final class RichPdf {
  /** Raise when the look changes: cached files are made again. */
  public const REV = 1;
  private const W = 595.28, H = 841.89, L = 56.0, R = 539.28, TOP = 56.0, BOTTOM = 776.0;
  private const B = 1, I = 2, U = 4, S = 8, C = 16;
  private const INK = '#1f1f22', MUTED = '#6d6d70', RULE = '#dcdcdf', SOFT = '#f5f5fb';
  private const HELV = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,350,556,350,222,556,333,1000,556,556,333,1000,667,333,1000,350,611,350,350,222,222,333,333,350,556,1000,333,1000,500,333,944,350,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500];
  private const BOLD = [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,350,556,350,278,556,500,1000,556,556,333,1000,667,333,1000,350,611,350,350,278,278,500,500,350,556,1000,333,1000,556,333,944,350,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556];
  /** Windows-1252 bytes 0x80-0x9F. */
  private const CP = [0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85, 0x2020 => 0x86, 0x2021 => 0x87, 0x02C6 => 0x88, 0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C, 0x017D => 0x8E, 0x2018 => 0x91, 0x2019 => 0x92, 0x201C => 0x93, 0x201D => 0x94, 0x2022 => 0x95, 0x2013 => 0x96, 0x2014 => 0x97, 0x02DC => 0x98, 0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B, 0x0153 => 0x9C, 0x017E => 0x9E, 0x0178 => 0x9F];
  /** Characters printed as a near equivalent. */
  private const LIKE = ['−' => '–', '‐' => '-', '‑' => '-', '‒' => '–', '―' => '—', '′' => "'", '″' => '"', '‛' => "'", '⁄' => '/', '∙' => '·', '⋅' => '·', '●' => '•', '◦' => '•', '▪' => '•', '■' => '•', '‣' => '•', '⁃' => '-', '✔' => '✓', '✅' => '✓', '☑' => '✓', '✘' => '✗', '❌' => '✗', '☒' => '✗', '⇒' => '→', '➔' => '→', '➜' => '→', '⟶' => '→', '➡' => '→', '₨' => 'Rs', 'ﬁ' => 'fi', 'ﬂ' => 'fl', '№' => 'No.',
    "\u{2002}" => ' ', "\u{2003}" => ' ', "\u{2004}" => ' ', "\u{2005}" => ' ', "\u{2006}" => ' ', "\u{2007}" => ' ', "\u{2008}" => ' ', "\u{2009}" => ' ', "\u{200A}" => ' ', "\u{202F}" => "\u{A0}", "\u{200B}" => '', "\u{200C}" => '', "\u{200D}" => '', "\u{200E}" => '', "\u{200F}" => '', "\u{2060}" => '', "\u{FEFF}" => '', "\u{FE0E}" => '', "\u{FE0F}" => '', "\u{AD}" => ''];
  /** Drawn signs: char => [code, width, stroke path in 1/1000 em]. */
  private const SYM = ['₹' => [65, 556, '70 w 80 670 m 480 670 l S 80 515 m 480 515 l S 80 670 m 200 670 l 365 670 365 350 200 350 c 90 350 l 390 0 l S'], '→' => [66, 940, '65 w 70 300 m 840 300 l S 620 480 m 850 300 l 620 120 l S'], '←' => [67, 940, '65 w 100 300 m 870 300 l S 320 480 m 90 300 l 320 120 l S'],
    '≥' => [68, 584, '62 w 60 560 m 510 375 l 60 190 l S 60 60 m 510 60 l S'], '≤' => [69, 584, '62 w 510 560 m 60 375 l 510 190 l S 60 60 m 510 60 l S'], '≠' => [70, 584, '62 w 50 420 m 530 420 l S 50 220 m 530 220 l S 170 50 m 410 590 l S'], '✓' => [71, 760, '95 w 90 330 m 290 110 l 670 620 l S'], '✗' => [72, 700, '90 w 110 90 m 590 590 l S 110 590 m 590 90 l S'],
    '☐' => [73, 760, '55 w 90 20 580 580 re S'], '★' => [74, 860, '430 700 m 530 440 l 800 425 l 590 255 l 660 0 l 430 145 l 200 0 l 270 255 l 60 425 l 330 440 l h f']];
  private const SCRIPTS = ['Devanagari' => 'Hindi or Marathi', 'Bengali' => 'Bengali', 'Gurmukhi' => 'Punjabi', 'Gujarati' => 'Gujarati', 'Oriya' => 'Odia', 'Tamil' => 'Tamil', 'Telugu' => 'Telugu', 'Kannada' => 'Kannada', 'Malayalam' => 'Malayalam', 'Arabic' => 'Arabic or Urdu', 'Hebrew' => 'Hebrew', 'Cyrillic' => 'Cyrillic', 'Greek' => 'Greek', 'Thai' => 'Thai', 'Han' => 'Chinese', 'Hiragana' => 'Japanese', 'Katakana' => 'Japanese', 'Hangul' => 'Korean'];

  private array $pages = [];
  private array $annots = [];
  private array $marks = [];
  private array $imgs = [];
  private string $cur = '';
  private float $y = self::TOP;
  /** Bands painted behind every line while inside a quote or code block: [kind, x, width, colour]. */
  private array $bands = [];
  /** @var callable(int): ?string */
  private $file;
  /** @var callable(string): string */
  private $abs;

  private function __construct(private array $m) { $this->file = $m['file'] ?? static fn (int $id): ?string => null; $this->abs = $m['abs'] ?? static fn (string $u): string => $u; }

  /** Can this text be printed? ['ok' => bool, 'language' => name of the script that cannot, 'dropped' => signs (emoji) that are left out]. */
  public static function check(string $text): array {
    preg_match_all('/[^\x00-\x7F]/u', self::nfc($text), $x);
    $dropped = []; $lang = null; $ok = true;
    foreach (array_unique($x[0]) as $c) {
      if (self::encode($c) !== null) { continue; }
      if (!preg_match('/[\p{L}\p{M}\p{Nd}]/u', $c) || preg_match('/[\x{0300}-\x{036F}\x{20D0}-\x{20FF}]/u', $c)) { $dropped[] = $c; continue; }
      $ok = false;
      if (!$lang) { foreach (self::SCRIPTS as $s => $l) { if (preg_match('/\p{'.$s.'}/u', $c)) { $lang = $l; break; } } } }
    return ['ok' => $ok, 'language' => $lang, 'dropped' => $dropped]; }

  /**
   * $m: company, contact (lines), logo (path or null), brand (#hex), kicker, title, meta (line under the title), about, footer (left part), lang,
   * draft (bool), file (fn(int $fileId): ?string path of an image), abs (fn(string $href): string absolute address).
   */
  public static function render(string $html, array $m): string {
    $p = new self($m);
    $p->letterhead();
    $doc = new \DOMDocument('1.0', 'UTF-8');
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'.self::nfc($html).'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    if ($b = $doc->getElementsByTagName('body')->item(0)) { $p->blocks($b, self::L, self::R - self::L); }
    $p->pages[] = $p->cur;
    return $p->output(); }

  private static function nfc(string $s): string { return class_exists(\Normalizer::class) ? (\Normalizer::normalize($s, \Normalizer::FORM_C) ?: $s) : $s; }

  /** One character as [drawn?, bytes], or null when there is no way to print it. */
  private static function encode(string $c): ?array {
    static $memo = [];
    if (array_key_exists($c, $memo)) { return $memo[$c]; }
    $r = null; $o = mb_ord($c, 'UTF-8');
    if (isset(self::LIKE[$c])) { $t = self::LIKE[$c]; $r = isset(self::SYM[$t]) ? [true, chr(self::SYM[$t][0])] : [false, implode('', array_map(static fn ($x) => self::encode($x)[1] ?? '', $t === '' ? [] : mb_str_split($t)))]; }
    elseif ($o < 0x80 || ($o >= 0xA0 && $o <= 0xFF)) { $r = [false, chr($o)]; }
    elseif (isset(self::CP[$o])) { $r = [false, chr(self::CP[$o])]; }
    elseif (isset(self::SYM[$c])) { $r = [true, chr(self::SYM[$c][0])]; }
    elseif (preg_match('/\p{Latin}/u', $c)) { /* letters with marks outside Windows-1252: the plain letter */
      $b = ['ł' => 'l', 'Ł' => 'L', 'đ' => 'd', 'Đ' => 'D', 'ı' => 'i', 'ħ' => 'h', 'Ħ' => 'H'][$c] ?? (class_exists(\Normalizer::class) ? mb_substr((string) \Normalizer::normalize($c, \Normalizer::FORM_D), 0, 1) : (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $c));
      if (preg_match('/^[A-Za-z]{1,2}$/', $b)) { $r = [false, $b]; } }
    return $memo[$c] = $r; }

  /** UTF-8 text as runs [drawn?, bytes]. */
  private static function runs(string $s): array {
    if (!preg_match('/[^\x20-\x7E]/', $s)) { return $s === '' ? [] : [[false, $s]]; }
    $out = [];
    foreach (mb_str_split($s) as $c) {
      $e = $c < ' ' ? [false, ' '] : self::encode($c);
      if (!$e || $e[1] === '') { continue; }
      $n = count($out) - 1;
      if ($n >= 0 && $out[$n][0] === $e[0]) { $out[$n][1] .= $e[1]; } else { $out[] = $e; } }
    return $out; }

  private static function width(string $s, int $st, float $size): float {
    static $sym = null; $sym ??= array_column(self::SYM, 1, 0);
    $w = 0; $t = $st & self::B ? self::BOLD : self::HELV;
    foreach (self::runs($s) as [$d, $b]) {
      if ($d) { foreach (str_split($b) as $c) { $w += $sym[ord($c)]; } }
      elseif ($st & self::C) { $w += 600 * strlen($b); }
      else { for ($i = 0, $n = strlen($b); $i < $n; $i++) { $w += $t[ord($b[$i]) - 32] ?? 0; } } }
    return $w * $size / 1000; }

  private static function rgb(string $hex): string { $h = ltrim($hex, '#'); return implode(' ', array_map(static fn ($i) => rtrim(rtrim(sprintf('%.3F', hexdec(substr($h, $i, 2)) / 255), '0'), '.') ?: '0', [0, 2, 4])); }
  private static function str(string $b): string { return '('.strtr($b, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']).')'; }

  /** Text at a baseline; returns its width. */
  private function put(float $x, float $base, string $s, int $st, float $size, string $color, string $align = 'left'): float {
    $w = self::width($s, $st, $size); $x -= $align === 'right' ? $w : ($align === 'center' ? $w / 2 : 0); $x0 = $x;
    $f = $st & self::C ? ($st & self::B ? 'F6' : 'F5') : ['F1', 'F2', 'F3', 'F4'][$st & 3]; $c = self::rgb($color);
    foreach (self::runs($s) as [$d, $b]) {
      $this->cur .= sprintf("BT %s rg %s/%s %.2F Tf %.2F %.2F Td %s Tj ET\n", $c, $d ? $c.' RG ' : '', $d ? 'F7' : $f, $size, $x, self::H - $base, self::str($b));
      $x += $d ? array_sum(array_map(static fn ($k) => array_column(self::SYM, 1, 0)[ord($k)], str_split($b))) * $size / 1000 : self::bytes($b, $st, $size); }
    if ($st & self::U) { $this->line($x0, $base + $size * .13, $x0 + $w, $base + $size * .13, $color, $size * .055); }
    if ($st & self::S) { $this->line($x0, $base - $size * .26, $x0 + $w, $base - $size * .26, $color, $size * .055); }
    return $w; }

  private static function bytes(string $b, int $st, float $size): float { if ($st & self::C) { return .6 * strlen($b) * $size; } $t = $st & self::B ? self::BOLD : self::HELV; $w = 0; for ($i = 0, $n = strlen($b); $i < $n; $i++) { $w += $t[ord($b[$i]) - 32] ?? 0; } return $w * $size / 1000; }
  private function rect(float $x, float $y, float $w, float $h, ?string $fill, ?string $stroke = null, float $lw = .6): void { $this->cur .= ($fill ? self::rgb($fill).' rg ' : '').($stroke ? self::rgb($stroke).' RG '.sprintf('%.2F w ', $lw) : '').sprintf("%.2F %.2F %.2F %.2F re %s\n", $x, self::H - $y - $h, $w, $h, $fill && $stroke ? 'B' : ($fill ? 'f' : 'S')); }
  private function line(float $x1, float $y1, float $x2, float $y2, string $color = self::RULE, float $lw = .6): void { $this->cur .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", self::rgb($color), $lw, $x1, self::H - $y1, $x2, self::H - $y2); }

  /* ---- pages ---- */
  private function newPage(): void { $this->pages[] = $this->cur; $this->cur = ''; $this->y = self::TOP; }
  private function need(float $h): bool { if ($this->y + $h <= self::BOTTOM || $this->y <= self::TOP + 1) { return false; } $this->newPage(); return true; }
  /** Move down, painting the bands of the quote or code block we are in. */
  private function advance(float $h): void {
    foreach ($this->bands as [$k, $x, $w, $c]) { if ($k === 'bg') { $this->rect($x, $this->y, $w, $h + .3, $c); } else { $this->rect($x, $this->y, 3, $h + .3, $c); } }
    $this->y += $h; }
  private function gap(float $h): void { if ($this->y <= self::TOP + 1) { return; } if ($this->y + $h > self::BOTTOM) { $this->newPage(); return; } $this->advance($h); }

  private function letterhead(): void {
    $m = $this->m; $brand = $m['brand']; $x = self::L; $y = 40.0; $h = 40.0;
    $img = !empty($m['logo']) ? $this->image((string) $m['logo'], 700, true) : null;
    if ($img) { $k = min($h / $img[2], 150 / $img[1]); $w = $img[1] * $k; $ih = $img[2] * $k; $this->cur .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $w, $ih, $x, self::H - $y - ($h + $ih) / 2, $img[0]); $x += $w + 12; }
    else { $this->rect($x, $y, $h, $h, $brand); $this->put($x + $h / 2, $y + 27, mb_strtoupper(mb_substr($m['company'], 0, 1)), self::B, 19, '#ffffff', 'center'); $x += $h + 12; }
    $contact = array_slice(array_values(array_filter($m['contact'] ?? [], 'strlen')), 0, 4); $cw = 0;
    foreach ($contact as $l) { $cw = max($cw, self::width($l, 0, 8)); }
    $cw = min($cw, 210); $cy = $y + 20 - count($contact) * 5.5 + 7.5;
    foreach ($contact as $l) { $this->put(self::R, $cy, $this->fit($l, 0, 8, 210), 0, 8, self::MUTED, 'right'); $cy += 11; }
    $size = 15.0; $room = self::R - $x - $cw - 16;
    while ($size > 10 && self::width($m['company'], self::B, $size) > $room) { $size -= .5; }
    $this->put($x, $y + 25, $this->fit($m['company'], self::B, $size, $room), self::B, $size, self::INK);
    $this->rect(self::L, 92, self::R - self::L, 2, $brand);
    $this->y = 116;
    $k = mb_strtoupper((string) ($m['kicker'] ?? '')); $this->put(self::L, $this->y + 6, $k, self::B, 8, $brand);
    if (!empty($m['draft'])) { $this->put(self::R, $this->y + 6, 'DRAFT, NOT PUBLISHED', self::B, 8, '#c42626', 'right'); }
    $this->y += 14;
    foreach ($this->wrap([['t' => $m['title'], 's' => self::B, 'h' => null]], 21, self::R - self::L) as $l) { $this->draw($l, self::L, 21, 27, self::INK); }
    if (($m['meta'] ?? '') !== '') { $this->put(self::L, $this->y + 11, $m['meta'], 0, 9, self::MUTED); $this->y += 17; }
    if (trim((string) ($m['about'] ?? '')) !== '') { $this->y += 5; foreach ($this->wrap([['t' => preg_replace('/\s+/u', ' ', trim($m['about'])), 's' => 0, 'h' => null]], 10.5, self::R - self::L) as $l) { $this->draw($l, self::L, 10.5, 15.5, self::MUTED); } }
    $this->y += 8; $this->line(self::L, $this->y, self::R, $this->y); $this->y += 14; }

  /** Shorten to a width with an ellipsis. */
  private function fit(string $s, int $st, float $size, float $max): string { if (self::width($s, $st, $size) <= $max) { return $s; } while ($s !== '' && self::width($s.'…', $st, $size) > $max) { $s = mb_substr($s, 0, -1); } return rtrim($s).'…'; }

  /* ---- inline text ---- */
  /** Inline content as tokens: ['t' => text, 's' => style, 'h' => href], ['br' => 1], ['img' => path]; block children end up in $blocks when given. */
  private function inline(\DOMNode $n, int $st = 0, ?string $href = null, bool $flat = false): array {
    $out = [];
    foreach ($n->childNodes as $c) {
      if ($c instanceof \DOMText) { if ($c->data !== '') { $out[] = ['t' => $c->data, 's' => $st, 'h' => $href]; } continue; }
      if (!$c instanceof \DOMElement) { continue; }
      $t = strtolower($c->nodeName);
      if ($t === 'br') { $out[] = ['br' => 1]; continue; }
      if ($t === 'img') { if (preg_match('#/files/(\d+)/view$#', $c->getAttribute('src'), $x) && ($p = ($this->file)((int) $x[1]))) { $out[] = ['img' => $p]; } elseif ($c->getAttribute('alt') !== '') { $out[] = ['t' => '['.$c->getAttribute('alt').']', 's' => $st | self::I, 'h' => $href]; } continue; }
      if ($flat && in_array($t, ['p', 'h2', 'h3', 'h4', 'li', 'pre', 'blockquote', 'ul', 'ol'], true)) { /* blocks inside a table cell */
        if ($out && !isset(end($out)['br'])) { $out[] = ['br' => 1]; }
        if ($t === 'li') { $k = 0; $ol = strtolower($c->parentNode->nodeName) === 'ol'; if ($ol) { for ($q = $c; $q; $q = $q->previousSibling) { $k += $q instanceof \DOMElement ? 1 : 0; } } $out[] = ['t' => $ol ? $k.'. ' : ($c->hasAttribute('data-checked') ? ($c->getAttribute('data-checked') === 'true' ? '✓ ' : '☐ ') : '• '), 's' => $st, 'h' => null]; }
        array_push($out, ...$this->inline($c, $st | ($t[0] === 'h' ? self::B : 0) | ($t === 'pre' ? self::C : 0), $href, true)); $out[] = ['br' => 1]; continue; }
      $s = $st | match ($t) { 'strong', 'b' => self::B, 'em', 'i' => self::I, 'u' => self::U, 's', 'del' => self::S, 'code' => self::C, default => 0 };
      array_push($out, ...$this->inline($c, $s, $t === 'a' ? ($this->abs)($c->getAttribute('href')) : $href, $flat)); }
    return $out; }

  /** Break tokens into lines of at most $max: each line = [segments [x, text, style, href, width], width]. */
  private function wrap(array $tokens, float $size, float $max, bool $pre = false): array {
    $lines = []; $segs = []; $x = 0.0; $word = []; $ww = 0.0; $space = null;
    $flush = static function () use (&$lines, &$segs, &$x, &$space): void { $lines[] = [$segs, $x]; $segs = []; $x = 0.0; $space = null; };
    $add = static function (array $s, float $w) use (&$segs, &$x): void { $n = count($segs) - 1; if ($n >= 0 && $segs[$n][2] === $s[1] && $segs[$n][3] === $s[2]) { $segs[$n][1] .= $s[0]; $segs[$n][4] += $w; } else { $segs[] = [$x, $s[0], $s[1], $s[2], $w]; } $x += $w; };
    $end = static function () use (&$word, &$ww, &$x, &$space, &$segs, $max, $size, $flush, $add): void {
      if (!$word) { return; }
      $sp = $space && $segs ? self::width(' ', $space[1], $size) : 0.0;
      if ($segs && $x + $sp + $ww > $max) { $flush(); $sp = 0.0; }
      if ($sp) { $both = $segs[count($segs) - 1][2] & $word[0][1]; $add([' ', $space[1] & ($both | ~(self::U | self::S)), $segs[count($segs) - 1][3] === $word[0][2] ? $word[0][2] : null], $sp); }
      foreach ($word as $s) { $w = self::width($s[0], $s[1], $size);
        if ($ww <= $max) { $add($s, $w); continue; }
        foreach (mb_str_split($s[0]) as $c) { $cw = self::width($c, $s[1], $size); if ($x + $cw > $max && $segs) { $flush(); } $add([$c, $s[1], $s[2]], $cw); } }
      $word = []; $ww = 0.0; $space = null; };
    foreach ($tokens as $t) {
      if (isset($t['br'])) { $end(); $flush(); continue; }
      if (!isset($t['t'])) { continue; }
      if ($pre) { foreach (explode("\n", str_replace(["\r", "\t"], ['', '  '], $t['t'])) as $i => $l) { if ($i) { $end(); $flush(); } if ($l !== '') { foreach (mb_str_split(str_replace(' ', "\u{A0}", $l)) as $c) { $cw = self::width($c, $t['s'], $size); if ($x + $cw > $max && $segs) { $flush(); } $add([$c, $t['s'], $t['h']], $cw); } } } continue; }
      foreach (preg_split('/([ \t\r\n]+)/', $t['t'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $p) {
        if (trim($p, " \t\r\n") === '') { $end(); $space ??= [' ', $t['s'], $t['h']]; continue; }
        $word[] = [$p, $t['s'], $t['h']]; $ww += self::width($p, $t['s'], $size); } }
    $end();
    if ($segs) { $flush(); }
    return $lines; }

  /** Draw the segments of one line at the current y (no page check), then move down $lh. */
  private function draw(array $line, float $x, float $size, float $lh, string $color): void { $y = $this->y; $this->advance($lh); $this->segs($line, $x, $y + $lh / 2 + $size * .2555, $size, $color); }
  private function segs(array $line, float $x, float $base, float $size, string $color): void {
    foreach ($line[0] as [$sx, $s, $st, $href, $w]) {
      if ($st & self::C) { $this->rect($x + $sx - 1, $base - $size * .82, $w + 2, $size * 1.1, '#ededf5'); }
      $this->put($x + $sx, $base, $s, $href ? $st | self::U : $st, $size, $href ? '#0966f4' : $color);
      if ($href) { $this->annots[count($this->pages)][] = [$x + $sx, $base - $size * .8, $w, $size * 1.1, $href]; } } }

  /** A paragraph of inline tokens (images become blocks of their own). */
  private function para(array $tokens, float $x, float $w, float $size = 10.5, float $lh = 15.6, string $color = self::INK, bool $pre = false): void {
    $run = [];
    $flush = function () use (&$run, $x, $w, $size, $lh, $color, $pre): void {
      while ($run && isset(end($run)['br'])) { array_pop($run); }
      $lines = $run ? $this->wrap($run, $size, $w, $pre) : []; $n = count($lines); $run = [];
      foreach ($lines as $i => $l) { /* never one line alone at the bottom or top of a page */
        $this->need(($i === 0 && $n > 1) || $i === $n - 2 ? $lh * 2 : $lh);
        $this->draw($l, $x, $size, $lh, $color); } };
    foreach ($tokens as $t) { if (isset($t['img'])) { $flush(); $this->picture($t['img'], $x, $w); } else { $run[] = $t; } }
    $flush(); }

  /* ---- blocks ---- */
  private function blocks(\DOMNode $n, float $x, float $w, int $depth = 0): void {
    $loose = new \ArrayObject();
    $flush = function () use ($loose, $x, $w): void { if (!count($loose)) { return; } $d = $loose[0]->ownerDocument->createElement('p'); foreach ($loose as $c) { $d->appendChild($c->cloneNode(true)); } $loose->exchangeArray([]); if (trim($d->textContent) !== '' || $d->getElementsByTagName('img')->length) { $this->para($this->inline($d), $x, $w); $this->gap(3); } };
    foreach (iterator_to_array($n->childNodes) as $c) {
      $t = $c instanceof \DOMElement ? strtolower($c->nodeName) : '';
      if (!in_array($t, ['p', 'h2', 'h3', 'h4', 'ul', 'ol', 'blockquote', 'pre', 'hr', 'table'], true)) { if ($c instanceof \DOMText || $t !== '') { $loose[] = $c; } continue; }
      $flush();
      match ($t) {
        'p' => $this->p($c, $x, $w), 'h2', 'h3', 'h4' => $this->heading($c, (int) $t[1], $x, $w), 'ul', 'ol' => $this->items($c, $x, $w, $depth),
        'blockquote' => $this->quote($c, $x, $w, $depth), 'pre' => $this->pre($c, $x, $w), 'hr' => $this->rule($c, $x, $w), 'table' => $this->table($c, $x, $w) }; }
    $flush(); }

  private function p(\DOMElement $c, float $x, float $w): void { $t = $this->inline($c); if (trim(str_replace("\u{A0}", ' ', $c->textContent)) === '' && !array_filter($t, static fn ($k) => isset($k['img']))) { $this->gap(9); return; } $this->para($t, $x, $w); $this->gap(7); }

  private function heading(\DOMElement $c, int $lvl, float $x, float $w): void {
    [$size, $lh, $before, $after] = [2 => [15.0, 20.0, 13.0, 4.0], 3 => [12.5, 17.0, 9.0, 3.0], 4 => [11.0, 15.5, 7.0, 2.0]][$lvl];
    $tok = array_map(static fn ($t) => isset($t['t']) ? ['s' => $t['s'] | self::B] + $t : $t, array_filter($this->inline($c), static fn ($t) => !isset($t['img'])));
    $lines = $this->wrap($tok, $size, $w);
    if (!$lines) { return; }
    $this->gap($before); $this->need(count($lines) * $lh + $after + 32);
    if ($lvl < 4) { $this->marks[] = [trim(preg_replace('/\s+/u', ' ', $c->textContent)), count($this->pages), $this->y, $lvl]; }
    foreach ($lines as $l) { $this->draw($l, $x, $size, $lh, self::INK); }
    $this->gap($after); }

  private function items(\DOMElement $list, float $x, float $w, int $depth): void {
    $ol = strtolower($list->nodeName) === 'ol'; $check = $list->hasAttribute('data-checklist'); $k = 0; $ind = $ol ? 22.0 : 17.0;
    foreach ($list->childNodes as $li) {
      if (!$li instanceof \DOMElement) { continue; }
      if (strtolower($li->nodeName) !== 'li') { $this->items($li, $x + $ind, $w - $ind, $depth + 1); continue; }
      $k++; $this->need(31.2); $y = $this->y; $page = count($this->pages); $base = $y + 7.8 + 10.5 * .2555; $done = $li->getAttribute('data-checked') === 'true';
      if ($check) { $this->rect($x + 1, $base - 8.6, 9.2, 9.2, $done ? $this->m['brand'] : null, $done ? $this->m['brand'] : '#8d8d90', .9); if ($done) { $this->put($x + 2, $base - 1, '✓', 0, 9.4, '#ffffff'); } }
      elseif ($ol) { $this->put($x + $ind - 6, $base, $k.'.', 0, 10.5, self::INK, 'right'); }
      else { $this->put($x + 4, $base, $depth % 2 ? '–' : '•', 0, 10.5, $this->m['brand']); }
      $run = []; $any = false;
      $flush = function () use (&$run, &$any, $li, $x, $w, $ind, $done): void {
        if (!$run) { return; }
        $d = $li->ownerDocument->createElement('p'); foreach ($run as $c) { $d->appendChild($c->cloneNode(true)); } $run = [];
        if (trim($d->textContent) === '' && !$d->getElementsByTagName('img')->length) { return; }
        $this->para($this->inline($d), $x + $ind, $w - $ind, 10.5, 15.6, $done ? self::MUTED : self::INK); $any = true; };
      foreach (iterator_to_array($li->childNodes) as $c) {
        $t = $c instanceof \DOMElement ? strtolower($c->nodeName) : '';
        if ($t === 'ul' || $t === 'ol') { $flush(); if (!$any) { $this->advance(15.6); $any = true; } $this->items($c, $x + $ind, $w - $ind, $depth + 1); }
        elseif (in_array($t, ['p', 'blockquote', 'pre', 'table', 'h2', 'h3', 'h4'], true)) { $flush(); if ($t === 'p') { $this->para($this->inline($c), $x + $ind, $w - $ind); $any = true; } else { $this->blocks(self::only($c), $x + $ind, $w - $ind, $depth + 1); $any = true; } }
        else { $run[] = $c; } }
      $flush();
      if (!$any && $this->y === $y && count($this->pages) === $page) { $this->advance(15.6); }
      $this->gap(2.2); }
    if (!$depth) { $this->gap(5); } }

  /** A parent holding just this element, so blocks() can lay it out. */
  private static function only(\DOMElement $c): \DOMElement { $d = $c->ownerDocument->createElement('div'); $d->appendChild($c->cloneNode(true)); return $d; }

  private function quote(\DOMElement $c, float $x, float $w, int $depth): void {
    $this->need(36); $this->bands[] = ['bg', $x, $w, self::SOFT]; $this->bands[] = ['bar', $x, 3, $this->m['brand']];
    $this->advance(6); $this->blocks($c, $x + 14, $w - 26, $depth); $this->gap(2);
    array_splice($this->bands, -2); $this->gap(9); }

  private function pre(\DOMElement $c, float $x, float $w): void {
    $this->need(34); $this->bands[] = ['bg', $x, $w, self::SOFT]; $this->advance(6);
    /* spaces keep their width: the text is laid out character by character, without the grey box of inline code */
    $tok = [['t' => rtrim($c->textContent), 's' => self::C, 'h' => null]];
    foreach ($this->wrap($tok, 9, $w - 20, true) as $l) { $this->need(13); $y = $this->y; $this->advance(13); foreach ($l[0] as [$sx, $s]) { $this->put($x + 10 + $sx, $y + 9, $s, self::C, 9, self::INK); } }
    $this->gap(6); array_pop($this->bands); $this->gap(9); }

  private function rule(\DOMElement $c, float $x, float $w): void {
    if ($c->hasAttribute('data-break')) { if ($this->y > self::TOP + 1) { $this->newPage(); } return; }
    $this->gap(6); $this->line($x, $this->y, $x + $w, $this->y, self::RULE, 1); $this->gap(10); }

  private function picture(string $path, float $x, float $w): void {
    $i = $this->image($path, 1400);
    if (!$i) { return; }
    $k = min(.75, $w / $i[1], 430 / $i[2]); $iw = $i[1] * $k; $ih = $i[2] * $k;
    $this->need($ih + 8); $this->advance(3); $y = $this->y; $this->advance($ih + 5);
    $this->cur .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $iw, $ih, $x, self::H - $y - $ih, $i[0]); }

  /** Register an image as JPEG: [name, width, height] or null. With GD everything is redrawn on white, without GD only plain JPEGs work. */
  private function image(string $path, int $max, bool $logo = false): ?array {
    if (isset($this->imgs[$path])) { return $this->imgs[$path] ? array_slice($this->imgs[$path], 0, 3) : null; }
    $this->imgs[$path] = null; $s = is_file($path) ? @getimagesize($path) : false;
    if (!$s || $s[0] < 1 || $s[1] < 1 || $s[0] * $s[1] > 40000000) { return null; }
    if (function_exists('imagecreatefromstring') && ($src = @imagecreatefromstring((string) file_get_contents($path)))) {
      $k = min(1, $max / max($s[0], $s[1])); $w = max(1, (int) round($s[0] * $k)); $h = max(1, (int) round($s[1] * $k));
      $dst = imagecreatetruecolor($w, $h); imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $s[0], $s[1]);
      ob_start(); imagejpeg($dst, null, $logo ? 95 : 86); $bin = (string) ob_get_clean(); imagedestroy($src); imagedestroy($dst); $cs = 'DeviceRGB'; }
    elseif ($s[2] === IMAGETYPE_JPEG && in_array($s['channels'] ?? 3, [1, 3], true)) { [$w, $h] = $s; $bin = (string) file_get_contents($path); $cs = ($s['channels'] ?? 3) === 1 ? 'DeviceGray' : 'DeviceRGB'; }
    else { return null; }
    if ($bin === '') { return null; }
    return array_slice($this->imgs[$path] = ['I'.count($this->imgs), $w, $h, $bin, $cs], 0, 3); }

  /* ---- tables ---- */
  private function table(\DOMElement $t, float $x, float $w): void {
    $grid = []; $head = 0; $cols = 0; $r = 0;
    foreach ($t->getElementsByTagName('tr') as $tr) {
      $hd = strtolower($tr->parentNode->nodeName) === 'thead'; $c = 0; $grid[$r] ??= []; $th = 0; $n = 0;
      foreach ($tr->childNodes as $td) {
        if (!$td instanceof \DOMElement) { continue; }
        while (isset($grid[$r][$c])) { $c++; }
        $cs = max(1, min(20, (int) $td->getAttribute('colspan'))); $rs = max(1, min(50, (int) $td->getAttribute('rowspan'))); $isH = strtolower($td->nodeName) === 'th'; $th += $isH ? 1 : 0; $n++;
        $tok = $this->inline($td, $isH ? self::B : 0, null, true); while ($tok && isset(end($tok)['br'])) { array_pop($tok); }
        for ($i = 0; $i < $rs; $i++) { for ($j = 0; $j < $cs; $j++) { $grid[$r + $i][$c + $j] = $i || $j ? ['part' => $i ? 'row' : 'col', 'h' => $isH] : ['tok' => array_values(array_filter($tok, static fn ($k) => !isset($k['img']))), 'cs' => $cs, 'h' => $isH, 'more' => $rs - 1]; } }
        $c += $cs; }
      if ($r === $head && ($hd || ($r === 0 && $n && $th === $n))) { $head++; }
      $r++; }
    $grid = array_slice($grid, 0, $r); $grid = array_values(array_filter($grid)); /* rows a rowspan pointed at but that do not exist are dropped */
    foreach ($grid as $row) { $cols = max($cols, max(array_keys($row)) + 1); }
    if (!$cols) { return; }
    $cols = min($cols, 16); $size = $cols > 7 ? 8.0 : 9.5; $lh = $size * 1.42; $px = $cols > 7 ? 4.0 : 6.5; $py = 4.5;
    /* column widths: at least the longest word, the rest shared by how much text a column holds */
    $min = array_fill(0, $cols, 2 * $px + 14); $want = $min;
    foreach ($grid as $row) { foreach ($row as $c => $cell) { if ($c >= $cols || !isset($cell['tok']) || $cell['cs'] > 1) { continue; }
      $lw = 0.0; foreach ($cell['tok'] as $k) { if (isset($k['br'])) { $want[$c] = max($want[$c], min(330, $lw + 2 * $px + 1)); $lw = 0.0; continue; } $lw += self::width($k['t'], $k['s'], $size); foreach (preg_split('/\s+/', $k['t']) as $wd) { $min[$c] = max($min[$c], min(150, self::width($wd, $k['s'], $size) + 2 * $px + 1)); } }
      $want[$c] = max($want[$c], min(330, $lw + 2 * $px + 1)); } }
    $sm = array_sum($min); $cw = [];
    if ($sm >= $w) { foreach ($min as $c => $v) { $cw[$c] = $v * $w / $sm; } }
    else { $extra = array_map(static fn ($a, $b) => max(1, $a - $b), $want, $min); $se = array_sum($extra); foreach ($min as $c => $v) { $cw[$c] = $v + ($w - $sm) * $extra[$c] / $se; } }
    $at = []; $sx = $x; foreach ($cw as $c => $v) { $at[$c] = $sx; $sx += $v; }
    $lay = [];
    foreach ($grid as $i => $row) { $ht = 1;
      foreach ($row as $c => $cell) { if ($c >= $cols || !isset($cell['tok'])) { continue; } $span = array_sum(array_slice($cw, $c, $cell['cs'])); $lay[$i][$c] = [$this->wrap($cell['tok'], $size, $span - 2 * $px), $span, $cell]; $ht = max($ht, $cell['more'] ? 1 : count($lay[$i][$c][0])); }
      foreach ($row as $c => $cell) { if ($c < $cols && ($cell['part'] ?? '') === 'row') { $lay[$i][$c] = [[], $cw[$c], $cell]; } }
      $lay[$i]['n'] = $ht; }
    /* a cell over several rows: the last of its rows grows when its text needs more room than the rows have */
    foreach ($grid as $i => $row) { foreach ($row as $c => $cell) { if (!empty($cell['more']) && $c < $cols) { $last = min(count($grid) - 1, $i + $cell['more']); $have = 0; for ($k = $i; $k <= $last; $k++) { $have += $lay[$k]['n']; } $lay[$last]['n'] += max(0, count($lay[$i][$c][0]) - $have); } } }
    $hh = 0; for ($i = 0; $i < $head; $i++) { $hh += $lay[$i]['n'] * $lh + 2 * $py; }
    $drawRow = function (int $i, int $from, int $take) use (&$lay, $at, $cw, $cols, $size, $lh, $px, $py, $head): void {
      $h = $take * $lh + 2 * $py; $y = $this->y; $this->advance($h);
      foreach ($lay[$i] as $c => $cell) { if ($c === 'n') { continue; } [$lines, $span, $src] = $cell;
        if ($i < $head || !empty($src['h'])) { $this->rect($at[$c], $y, $span, $h, '#f5f6f8'); } }
      $right = $at[$cols - 1] + $cw[$cols - 1];
      $this->line($at[0], $y, $at[0], $y + $h); $this->line($right, $y, $right, $y + $h);
      foreach ($lay[$i] as $c => $cell) { if ($c === 'n') { continue; } [$lines, $span, $src] = $cell;
        if ($c) { $this->line($at[$c], $y, $at[$c], $y + $h); }
        if (($src['part'] ?? '') !== 'row' && !$from) { $this->line($at[$c], $y, $at[$c] + $span, $y); }
        foreach (array_slice($lines, $from, !empty($src['more']) ? null : $take) as $k => $l) { $this->segs($l, $at[$c] + $px, $y + $py + $k * $lh + $lh / 2 + $size * .2555, $size, self::INK); } } };
    $close = function () use ($at, $cw, $cols): void { $this->line($at[0], $this->y, $at[$cols - 1] + $cw[$cols - 1], $this->y); };
    $page = self::BOTTOM - self::TOP - $hh;
    $this->gap(2); $this->need($hh + ($lay[$head]['n'] ?? 0) * $lh + 2 * $py > $page ? $hh + 60 : $hh + ($lay[$head]['n'] ?? 0) * $lh + 2 * $py);
    foreach (array_keys($grid) as $i) {
      $n = $lay[$i]['n']; $h = $n * $lh + 2 * $py; $from = 0;
      if ($this->y + $h > self::BOTTOM) {
        if ($h <= $page) { $close(); $this->newPage(); for ($k = 0; $k < $head && $i >= $head; $k++) { $drawRow($k, 0, $lay[$k]['n']); } $this->line($at[0], $this->y, $at[$cols - 1] + $cw[$cols - 1], $this->y); }
        else { while ($n - $from > 0) { $fit = (int) floor((self::BOTTOM - $this->y - 2 * $py) / $lh); if ($fit < 2) { $close(); $this->newPage(); for ($k = 0; $k < $head && $i >= $head; $k++) { $drawRow($k, 0, $lay[$k]['n']); } continue; } $take = min($fit, $n - $from); $drawRow($i, $from, $take); $from += $take; if ($from < $n) { $close(); $this->newPage(); for ($k = 0; $k < $head && $i >= $head; $k++) { $drawRow($k, 0, $lay[$k]['n']); } } } continue; } }
      $drawRow($i, 0, $n); }
    $close(); $this->gap(11); }

  /* ---- file ---- */
  private static function utf16(string $s): string { return '<FEFF'.strtoupper(bin2hex(mb_convert_encoding($s, 'UTF-16BE', 'UTF-8'))).'>'; }

  private function output(): string {
    $o = [1 => '']; $new = static function (string $s) use (&$o): int { $o[] = $s; return count($o); };
    $stream = static fn (string $d, string $x = ''): string => '<< '.$x.'/Length '.strlen($c = (string) gzcompress($d, 6))." /Filter /FlateDecode >>\nstream\n".$c."\nendstream";
    $f = []; foreach (['Helvetica', 'Helvetica-Bold', 'Helvetica-Oblique', 'Helvetica-BoldOblique', 'Courier', 'Courier-Bold'] as $i => $n) { $f[] = '/F'.($i + 1).' '.$new('<< /Type /Font /Subtype /Type1 /BaseFont /'.$n.' /Encoding /WinAnsiEncoding >>').' 0 R'; }
    /* the drawn signs (Type 3 font), with their Unicode so copying and searching work */
    $procs = ''; $diff = ''; $wd = array_fill(65, 10, 0); $map = '';
    foreach (self::SYM as $ch => [$code, $w, $path]) { $wd[$code] = $w; $diff .= ' /g'.$code; $procs .= '/g'.$code.' '.$new($stream("$w 0 0 -50 $w 750 d1\n1 J 1 j $path\n")).' 0 R '; $map .= sprintf("<%02X> <%s>\n", $code, strtoupper(bin2hex(mb_convert_encoding($ch, 'UTF-16BE', 'UTF-8')))); }
    $uni = $new($stream("/CIDInit /ProcSet findresource begin 12 dict begin begincmap /CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def /CMapName /NySym def /CMapType 2 def\n1 begincodespacerange <00> <FF> endcodespacerange\n".count(self::SYM)." beginbfchar\n{$map}endbfchar\nendcmap CMapName currentdict /CMap defineresource pop end end"));
    $f[] = '/F7 '.$new('<< /Type /Font /Subtype /Type3 /FontBBox [0 -50 1000 750] /FontMatrix [0.001 0 0 0.001 0 0] /CharProcs << '.$procs.'>> /Encoding << /Type /Encoding /Differences [65'.$diff.'] >> /FirstChar 65 /LastChar 74 /Widths ['.implode(' ', $wd).'] /Resources << >> /ToUnicode '.$uni.' 0 R >>').' 0 R';
    $xo = ''; foreach (array_filter($this->imgs) as [$n, $w, $h, $bin, $cs]) { $xo .= '/'.$n.' '.$new("<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /$cs /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($bin)." >>\nstream\n".$bin."\nendstream").' 0 R '; }
    $res = $new('<< /Font << '.implode(' ', $f).' >>'.($xo !== '' ? ' /XObject << '.$xo.'>>' : '').' >>');
    $tree = $new(''); $kids = []; $total = count($this->pages);
    foreach ($this->pages as $i => $c) {
      $this->cur = ''; $this->line(self::L, 797, self::R, 797);
      $pg = 'Page '.($i + 1).' of '.$total; $room = self::R - self::L - self::width($pg, 0, 8) - 24;
      $this->put(self::L, 811, $this->fit((!empty($this->m['draft']) ? 'DRAFT · ' : '').($this->m['footer'] ?? ''), 0, 8, $room), 0, 8, self::MUTED); $this->put(self::R, 811, $pg, 0, 8, self::MUTED, 'right');
      $an = [];
      foreach ($this->annots[$i] ?? [] as [$x, $y, $w, $h, $u]) { $u = preg_replace_callback('/[^\x21-\x7E]/', static fn ($k) => rawurlencode($k[0]), $u); $an[] = $new(sprintf('<< /Type /Annot /Subtype /Link /Border [0 0 0] /Rect [%.2F %.2F %.2F %.2F] /A << /S /URI /URI %s >> >>', $x, self::H - $y - $h, $x + $w, self::H - $y, self::str($u))).' 0 R'; }
      $kids[] = $new('<< /Type /Page /Parent '.$tree.' 0 R /MediaBox [0 0 '.self::W.' '.self::H.'] /Resources '.$res.' 0 R /Contents '.$new($stream($c.$this->cur)).' 0 R'.($an ? ' /Annots ['.implode(' ', $an).']' : '').' >>'); }
    $o[$tree] = '<< /Type /Pages /Kids ['.implode(' ', array_map(static fn ($k) => $k.' 0 R', $kids)).'] /Count '.$total.' >>';
    /* bookmarks: H2 with the H3 below it */
    $root = 0;
    if ($this->marks) {
      $top = []; foreach ($this->marks as $mk) { if ($mk[3] === 2 || !$top) { $top[] = ['m' => $mk, 'sub' => []]; } else { $top[count($top) - 1]['sub'][] = ['m' => $mk, 'sub' => []]; } }
      $root = $new(''); $add = function (array $list, int $parent) use (&$add, &$o, $new, $kids): array { $ids = array_map(static fn () => $new(''), $list);
        foreach ($list as $i => $n) { $sub = $n['sub'] ? $add($n['sub'], $ids[$i]) : []; $o[$ids[$i]] = '<< /Title '.self::utf16($n['m'][0]).' /Parent '.$parent.' 0 R /Dest ['.$kids[$n['m'][1]].' 0 R /XYZ null '.sprintf('%.2F', self::H - $n['m'][2] + 6).' null]'.($i ? ' /Prev '.$ids[$i - 1].' 0 R' : '').(isset($ids[$i + 1]) ? ' /Next '.$ids[$i + 1].' 0 R' : '').($sub ? ' /First '.$sub[0].' 0 R /Last '.end($sub).' 0 R /Count -'.count($sub) : '').' >>'; }
        return $ids; };
      $ids = $add($top, $root); $o[$root] = '<< /Type /Outlines /First '.$ids[0].' 0 R /Last '.end($ids).' 0 R /Count '.count($ids).' >>'; }
    $info = $new('<< /Title '.self::utf16($this->m['title']).' /Author '.self::utf16($this->m['company']).' /Producer (Niyanta) /CreationDate (D:'.date('YmdHis').') >>');
    $o[1] = '<< /Type /Catalog /Pages '.$tree.' 0 R /Lang ('.preg_replace('/[^a-z-]/i', '', $this->m['lang'] ?? 'en').') /ViewerPreferences << /DisplayDocTitle true >>'.($root ? ' /Outlines '.$root.' 0 R' : '').' >>';
    $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $off = [];
    foreach ($o as $i => $b) { $off[$i] = strlen($out); $out .= "$i 0 obj\n$b\nendobj\n"; }
    $x = strlen($out); $n = count($o) + 1; $out .= "xref\n0 $n\n0000000000 65535 f \n";
    foreach ($off as $p) { $out .= sprintf("%010d 00000 n \n", $p); }
    return $out."trailer << /Size $n /Root 1 0 R /Info $info 0 R >>\nstartxref\n$x\n%%EOF"; } }
