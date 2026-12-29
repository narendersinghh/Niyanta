<?php
namespace Core;

/**
 * Text written by an AI model, made ready to use (company documents, texts Goraiya writes in any editor). tidy() turns the answer into clean HTML.
 * Such texts are finished: nothing in them waits for a person to fill it in. has() finds gaps ([to confirm], [date], ____, {name}, XX, "to be decided",
 * "not set in Niyanta"); strip() takes them out with the sentence, list item, table row or column, and heading that is empty without them; stripText() does it for plain text.
 */
final class DraftText {
  private const BRACKET = '\[(?:[^\[\]<]|</?(?:strong|em)>){1,200}\]';
  private const BOX = '/^\[[ xX]?\]$/';
  private const GAP = '~'.self::BRACKET.'|_{3,}|\.{5,}|…{2,}|\{\{?[^{}<]{1,60}\}\}?|&lt;[^&<]{2,60}&gt;|\bX{2,}\b|\bTB[ACD]\b|(?i:\b(?:is|are|still|yet) to be (?:confirmed|decided|determined|announced)\b|\bnot (?:yet )?(?:set|set up|defined|specified|recorded|entered) in Niyanta\b)~u';

  public static function has(string $html): bool { return (bool) preg_match(self::GAP, $html); }

  /** $s with every gap replaced by $fn(gap); tick boxes of plain text ([ ] and [x]) are no gaps. */
  public static function replace(string $s, callable $fn): string { return (string) preg_replace_callback(self::GAP, static fn (array $m): string => preg_match(self::BOX, $m[0]) ? $m[0] : $fn($m[0]), $s); }

  /** Plain text without its gaps: the sentence goes, and the line when nothing else is on it. */
  public static function stripText(string $s): string {
    $out = [];
    foreach (preg_split('/\R/u', $s) ?: [] as $l) {
      preg_match('/^(\s*(?:(?:[-*•]|\d{1,3}[.)])\s+)?(?:(?:\[[ xX]?\]|⟦box-\d⟧)\s*)?)(.*)$/su', $l, $m);
      if (!self::has($m[2] ?? '')) { $out[] = $l; continue; }
      if (($t = self::sentences($m[2])) !== '') { $out[] = $m[1].$t; } }
    return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $out))); }

  /** Clean document HTML without its gaps. */
  public static function strip(string $html): string {
    if (!self::has($html)) { return $html; }
    $d = new \DOMDocument(); $was = libxml_use_internal_errors(true); $d->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>', LIBXML_NONET); libxml_clear_errors(); libxml_use_internal_errors($was);
    $root = $d->getElementsByTagName('div')->item(0); $x = new \DOMXPath($d);
    foreach (iterator_to_array($x->query('.//td|.//th|.//li|.//p|.//blockquote|.//h2|.//h3|.//h4', $root)) as $n) { self::block($d, $n); }
    foreach (iterator_to_array($x->query('.//table', $root)) as $t) { self::table($x, $t); }
    /* what is empty now goes, from the inside out; a line that announced a list or table goes with it */
    foreach (array_reverse(iterator_to_array($x->query('.//li|.//ul|.//ol|.//p|.//blockquote|.//h2|.//h3|.//h4', $root))) as $n) {
      if (trim($n->textContent, " \t\n\r\u{00A0}.,;:") === '' && !$x->query('.//img|.//table', $n)->length) { $n->parentNode->removeChild($n); } }
    foreach (array_reverse(iterator_to_array($x->query('./p|./h2|./h3|./h4', $root))) as $n) {
      $next = $x->query('following-sibling::*[1]', $n)->item(0); $h = static fn ($e) => $e && preg_match('/^h([2-4])$/', $e->nodeName, $m) ? (int) $m[1] : 0; $l = $h($n);
      if ($l ? !$next || $h($next) && $h($next) <= $l : str_ends_with(rtrim($n->textContent), ':') && (!$next || $h($next))) { $n->parentNode->removeChild($n); } }
    foreach ($x->query('.//*[@data-gap]', $root) as $n) { $n->removeAttribute('data-gap'); }
    $out = ''; foreach ($root->childNodes as $c) { $out .= $d->saveHTML($c); }
    return trim($out); }

  /** The text of one block (runs of inline nodes, nested lists are blocks of their own) without the sentences that have a gap. */
  private static function block(\DOMDocument $d, \DOMElement $n): void {
    $runs = [[]];
    foreach (iterator_to_array($n->childNodes) as $c) { if ($c instanceof \DOMElement && in_array($c->nodeName, ['ul', 'ol', 'p', 'table', 'blockquote'], true)) { $runs[] = []; } else { $runs[count($runs) - 1][] = $c; } }
    foreach (array_filter($runs) as $run) {
      $s = implode('', array_map(static fn ($c) => $d->saveHTML($c), $run));
      if (!self::has($s)) { continue; }
      $t = new \DOMDocument(); $was = libxml_use_internal_errors(true); $t->loadHTML('<?xml encoding="UTF-8"><div>'.self::sentences($s).'</div>', LIBXML_NONET); libxml_clear_errors(); libxml_use_internal_errors($was);
      foreach (iterator_to_array($t->getElementsByTagName('div')->item(0)->childNodes) as $c) { $n->insertBefore($d->importNode($c, true), $run[0]); }
      foreach ($run as $c) { $n->removeChild($c); }
      $n->setAttribute('data-gap', '1'); } }

  private static function sentences(string $s): string {
    $s = (string) preg_replace('~(^|[.!?](?:</(?:strong|em)>)*)\s*'.self::BRACKET.'\.?(?=\s|<|$)~u', '$1', trim($s)); /* a mark behind a finished sentence: only the mark */
    preg_match_all('~.+?(?:[.!?]+(?:</(?:strong|em)>)*(?=\s|$)|$)~su', $s, $m);
    return trim(implode(' ', array_map('trim', array_filter($m[0], static fn ($p) => !self::has($p))))); }

  /** Rows and columns that only held gaps go; a single gap in a useful row becomes "-". */
  private static function table(\DOMXPath $x, \DOMElement $t): void {
    if (!$x->query('.//*[@data-gap]', $t)->length) { return; }
    $rows = []; $empty = static fn ($c) => trim($c->textContent) === '';
    foreach ($x->query('.//tr', $t) as $tr) { $rows[] = [$tr, iterator_to_array($x->query('./td|./th', $tr))]; }
    $head = $rows && !$x->query('./td', $rows[0][0])->length ? array_shift($rows) : null; $cols = max([0, ...array_map(static fn ($r) => count($r[1]), $rows)]);
    foreach ($rows as $i => [$tr, $c]) {
      $rest = array_slice($c, 1);
      if ($x->query('./*[@data-gap]', $tr)->length && ($empty($c[0]) || $rest && count(array_filter($rest, $empty)) === count($rest))) { $tr->parentNode->removeChild($tr); unset($rows[$i]); } }
    if (!$rows) { $t->parentNode->removeChild($t); return; }
    for ($k = 0; $k < $cols; $k++) {
      $cells = array_filter(array_map(static fn ($r) => $r[1][$k] ?? null, $rows)); $gone = array_filter($cells, $empty);
      if ($cells && count($gone) === count($cells) && !$x->query('.//*[@colspan or @rowspan]', $t)->length) { foreach ([...$cells, $head[1][$k] ?? null] as $c) { $c?->parentNode->removeChild($c); } continue; }
      foreach ($gone as $c) { if ($c->hasAttribute('data-gap')) { $c->textContent = '-'; } } }
    if ($cols > 1 && $x->query('./td|./th', reset($rows)[0])->length < 2) { $t->parentNode->removeChild($t); } }

  /** Model answer to clean document HTML: fences, chatter around it, links, images, em dashes and a repeated title are taken out; markdown is converted. */
  public static function tidy(string $s, string $title = ''): string {
    $s = trim((string) preg_replace('/^\s*```[a-z]*\s*|\s*```\s*$/i', '', trim(mb_scrub($s))));
    if (!preg_match('#</(?:p|h[1-4]|li|td)>#i', $s)) { $s = self::markdown($s); }
    if (($a = preg_match('/<(?:h[1-4]|p|ul|ol|table|blockquote|pre)\b/i', $s, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : 0) > 0) { $s = substr($s, $a); }
    if (preg_match('#^(.*</(?:p|h[1-4]|ul|ol|table|blockquote|pre|div|section|article|body|html)>)#is', $s, $m)) { $s = $m[1]; }
    $s = (string) preg_replace(['#</?a\b[^>]*>#i', '#<img\b[^>]*>#i', '#<hr\b[^>]*>#i'], '', $s);
    $s = str_replace([' — ', '—'], [', ', '-'], str_replace(['&mdash;', '&#8212;', '&#x2014;'], '—', $s));
    $html = Html::clean($s, static fn () => false);
    if ($title !== '' && preg_match('#^<h[2-4]>(.*?)</h[2-4]>#su', $html, $m) && mb_strtolower(trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) === mb_strtolower($title)) { $html = trim(substr($html, strlen($m[0]))); }
    return $html; }

  /** The small part of markdown models fall back to: headings, lists, tables, quotes, bold and italic. */
  private static function markdown(string $s): string {
    $in = static fn (string $t): string => (string) preg_replace(['/\*\*(.+?)\*\*/u', '/__(.+?)__/u', '/(?<![\w*])\*([^*\s][^*]*?)\*(?![\w*])/u'], ['<strong>$1</strong>', '<strong>$1</strong>', '<em>$1</em>'], htmlspecialchars(trim($t), ENT_NOQUOTES, 'UTF-8'));
    $out = ''; $list = ''; $para = []; $table = [];
    $end = static function () use (&$out, &$list, &$para, &$table, $in): void {
      if ($para) { $out .= '<p>'.implode(' ', array_map($in, $para)).'</p>'; $para = []; }
      if ($list !== '') { $out .= "</$list>"; $list = ''; }
      if ($table) { $rows = array_map(static fn ($r) => array_map('trim', explode('|', trim($r, " \t|"))), array_values(array_filter($table, static fn ($r) => !preg_match('/^[\s|:\-]+$/', $r)))); $table = [];
        foreach ($rows as $i => $c) { $g = $i ? 'td' : 'th'; $out .= ($i ? ($i === 1 ? '<tbody>' : '') : '<table><thead>').'<tr>'.implode('', array_map(static fn ($x) => "<$g>".$in($x)."</$g>", $c)).'</tr>'.($i ? '' : '</thead>'); } $out .= (count($rows) > 1 ? '</tbody>' : '').'</table>'; } };
    foreach (preg_split('/\R/u', $s) ?: [] as $l) {
      if (trim($l) === '') { $end(); continue; }
      if (preg_match('/^\s*\|.*\|\s*$/', $l)) { if (!$table) { $end(); } $table[] = $l; continue; }
      if (preg_match('/^(#{1,6})\s+(.*)$/', trim($l), $m)) { $end(); $h = strlen($m[1]) > 2 ? 'h3' : 'h2'; $out .= "<$h>".$in(rtrim($m[2], '# '))."</$h>"; continue; }
      if (preg_match('/^\s*(?:([-*•])|\d{1,3}[.)])\s+(.*)$/u', $l, $m)) { $g = $m[1] !== '' ? 'ul' : 'ol'; if ($list !== $g) { $end(); $out .= "<$g>"; $list = $g; } $out .= '<li>'.$in($m[2]).'</li>'; continue; }
      if (preg_match('/^>\s?(.*)$/', trim($l), $m)) { $end(); $out .= '<blockquote>'.$in($m[1]).'</blockquote>'; continue; }
      if ($list !== '' || $table) { $end(); }
      $para[] = $l; }
    $end();
    return $out; } }
