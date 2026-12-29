<?php
namespace Modules\Hr\Services;

/**
 * Documents Goraiya writes are finished texts: nothing in them waits for a person to fill it in. has() finds gaps ([to confirm], [date], ____, {name}, XX,
 * "to be decided", "not set in Niyanta"); strip() takes them out with the sentence, list item, table row or column, and heading that is empty without them.
 */
final class DocGaps {
  private const BRACKET = '\[(?:[^\[\]<]|</?(?:strong|em)>){1,200}\]';
  private const GAP = '~'.self::BRACKET.'|_{3,}|\.{5,}|…{2,}|\{\{?[^{}<]{1,60}\}\}?|&lt;[^&<]{2,60}&gt;|\bX{2,}\b|\bTB[ACD]\b|(?i:\b(?:is|are|still|yet) to be (?:confirmed|decided|determined|announced)\b|\bnot (?:yet )?(?:set|set up|defined|specified|recorded|entered) in Niyanta\b)~u';

  public static function has(string $html): bool { return (bool) preg_match(self::GAP, $html); }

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
    if ($cols > 1 && $x->query('./td|./th', reset($rows)[0])->length < 2) { $t->parentNode->removeChild($t); } } }
