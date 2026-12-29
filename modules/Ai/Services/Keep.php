<?php
namespace Modules\Ai\Services;
use Core\{DraftText, Html};

/**
 * Parts of a text the model may move but never rewrite: links, images, page breaks, ticks of check lists, web addresses, marks the person typed ([name], ____)
 * and, when private details are masked, emails, phone numbers and secrets. The model sees short names (<a href="link-1">, ⟦phone-1⟧); restoring puts the real thing back.
 * The answer is read in this order: tokens() on the raw answer, then DraftText::tidy() and strip(), then checks(), lost() and html() or text().
 */
final class Keep {
  private const KINDS = 'link|image|line|check|url|mark|secret|email|phone|card-number|account-number|ifsc|tax-id';
  private const URL = '~\b(?:https?://|www\.)[^\s<>"\'⟦⟧]*[^\s<>"\'⟦⟧.,;:!?)\]]~iu';
  /** id => [real value, text of a link or list of an item, words of an item] */
  private array $map = [];
  private array $count = [];

  public function __construct(private readonly bool $html, private readonly bool $mask) {}

  /** The name for a value; the same value gets the same name again. */
  private function put(string $kind, string $value, string $more = '', bool $same = true): string {
    if ($same) { foreach ($this->map as $id => $v) { if ($v[0] === $value && str_starts_with($id, $kind.'-')) { return $id; } } }
    $id = $kind.'-'.($this->count[$kind] = ($this->count[$kind] ?? 0) + 1); $this->map[$id] = [$value, $more];
    return $id; }

  private static function plain(string $s): string { return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
  /** The brackets of the names are ours: typed ones become normal brackets. */
  private static function free(string $s): string { return str_replace(['⟦', '⟧'], ['[[', ']]'], $s); }

  /** A title or a request: addresses in it can become links of the new text. */
  public function words(string $s): string {
    $s = (string) preg_replace_callback(self::URL, fn ($m) => '⟦'.$this->put($this->html ? 'link' : 'url', $m[0], $m[0]).'⟧', self::free($s));
    return $this->mask ? Redactor::redact($s, fn (string $k, string $v): string => '⟦'.$this->put($k, $v).'⟧') : $s; }

  /** The plain text to work on. */
  public function source(string $s): string { return $this->part(self::free($s), false); }

  /** The clean HTML to work on. */
  public function sourceHtml(string $s): string {
    $s = self::free($s);
    if (str_contains($s, 'data-checked=')) {
      [$d, $x, $root] = self::dom($s);
      foreach ($x->query('.//li[@data-checked]', $root) as $li) { $li->setAttribute('id', $this->put('check', $li->getAttribute('data-checked'), $li->parentNode->getNodePath(), false)); }
      $s = self::inner($d, $root); }
    $s = (string) preg_replace_callback('#<a href="([^"]*)"[^>]*>(.*?)</a>#s', fn ($m) => '<a href="'.$this->put('link', self::plain($m[1]), self::plain(strip_tags($m[2])), false).'">'.$m[2].'</a>', $s);
    $s = (string) preg_replace_callback('#<img\b[^>]*>#', fn ($m) => '<img src="'.$this->put('image', $m[0], '', false).'">', $s);
    $s = (string) preg_replace_callback('#<hr\b[^>]*>#', fn ($m) => '<hr id="'.$this->put('line', $m[0], '', false).'">', $s);
    $s = implode('', array_map(fn ($p) => str_starts_with($p, '<') ? $p : $this->part($p, true), preg_split('/(<[^>]*>)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: []));
    if (isset($this->count['check'])) { [$d, $x, $root] = self::dom($s); foreach ($x->query('.//li[@id]', $root) as $li) { $this->map[$li->getAttribute('id')][2] = $this->tokens(self::inner($d, $li)); } } /* the words of an item, should it get lost */
    return $s; }

  /** Addresses, marks and private details of a piece of text. */
  private function part(string $s, bool $html): string {
    $put = fn (string $k, string $v): string => '⟦'.$this->put($k, $html ? self::plain($v) : $v).'⟧';
    $s = (string) preg_replace_callback(self::URL, static fn ($m) => $put('url', $m[0]), $s);
    for ($i = 0; $i < 3 && DraftText::has($s); $i++) { $s = DraftText::replace($s, static fn (string $g): string => $put('mark', $g)); } /* again for [[marks in marks]] */
    return $this->mask ? Redactor::redact($s, $put) : $s; }

  /** Names in the form ⟦link-1⟧text⟦/link-1⟧, whatever way the model wrote them. */
  public function tokens(string $s): string {
    $k = self::KINDS; $s = (string) preg_replace_callback('~⟦\s*(/?(?:'.$k.')-\d+)\s*⟧|[〚\[]{1,2}\s*(/?(?:'.$k.')-\d+)\s*[〛\]]{1,2}(?!\()~iu', fn ($m) => isset($this->map[ltrim($id = strtolower($m[2] ?? $m[1]), '/')]) ? '⟦'.$id.'⟧' : $m[0], $s);
    $s = (string) preg_replace('~!\[[^\]]*\]\(⟦?(image-\d+)⟧?\)~u', '⟦$1⟧', $s);
    $s = (string) preg_replace('~\[([^\[\]\n]+)\]\(⟦?((?:link|url)-\d+)⟧?\)~u', '⟦$2⟧$1⟦/$2⟧', $s);
    if (!$this->html) { return $s; }
    $s = (string) preg_replace('~<a\b[^>]*?\bhref\s*=\s*["\']?⟦?((?:link|url)-\d+)⟧?["\']?[^>]*>(.*?)</a>~isu', '⟦$1⟧$2⟦/$1⟧', $s);
    $s = (string) preg_replace(['~<img\b[^>]*?\b(image-\d+)\b[^>]*>~i', '~<hr\b[^>]*?\b(line-\d+)\b[^>]*>~i', '~<li\b[^>]*?\bid\s*=\s*["\']?(check-\d+)\b[^>]*>~i'], ['⟦$1⟧', '⟦$1⟧', '<li>⟦$1⟧'], $s);
    return (string) preg_replace('~(^|</(?:p|h[1-4]|ul|ol|table|blockquote|pre)>)\s*((?:⟦(?:image|line)-\d+⟧\s*)+)~u', '$1<p>$2</p>', $s); }

  /** Check lists of the answer get their ticks back. With $all, items the model left out are put back in as well. */
  public function checks(string $html, bool $all = false): string {
    $ids = array_filter(array_keys($this->map), static fn ($id) => str_starts_with($id, 'check-'));
    if (!$ids) { return $html; }
    [$d, $x, $root] = self::dom($html); $at = []; $lists = [];
    foreach ($ids as $id) { $lists[$this->map[$id][1]][] = $id; }
    $of = static fn (\DOMNode $li): ?string => preg_match('/^\s*⟦(check-\d+)⟧/u', $li->textContent, $m) ? $m[1] : null;
    $items = static fn (\DOMNode $l): array => iterator_to_array($x->query('./li', $l));
    /* same list, but the names are gone: go by the order */
    foreach ($lists as $list) {
      if (array_filter($list, static fn ($id) => str_contains($html, '⟦'.$id.'⟧'))) { continue; }
      foreach ($x->query('.//ul|.//ol', $root) as $l) { $li = $items($l); if (count($li) === count($list) && !array_filter($li, $of)) { foreach ($li as $i => $n) { $n->insertBefore($d->createTextNode('⟦'.$list[$i].'⟧'), $n->firstChild); } break; } } }
    foreach (iterator_to_array($x->query('.//ul|.//ol', $root)) as $l) {
      $li = $items($l); if (!array_filter($li, $of)) { continue; }
      if ($l->nodeName === 'ol') { $u = $d->createElement('ul'); while ($l->firstChild) { $u->appendChild($l->firstChild); } $l->parentNode->replaceChild($u, $l); $l = $u; }
      $l->setAttribute('data-checklist', '');
      foreach ($li as $n) { $id = $of($n); if ($id !== null && isset($this->map[$id])) { $n->setAttribute('data-checked', $this->map[$id][0]); $at[$id] ??= $n; } elseif (!$n->hasAttribute('data-checked')) { $n->setAttribute('data-checked', 'false'); } } }
    if ($all) {
      foreach ($lists as $list) {
        $prev = null; $next = null; foreach ($list as $id) { $next ??= $at[$id] ?? null; }
        foreach ($list as $id) {
          if (isset($at[$id])) { $prev = $at[$id]; continue; }
          $li = $d->createElement('li'); $li->setAttribute('data-checked', $this->map[$id][0]); $li->appendChild($d->createTextNode('⟦'.$id.'⟧'));
          foreach (self::dom($this->map[$id][2] ?? '')[2]->childNodes as $c) { $li->appendChild($d->importNode($c, true)); }
          foreach ($x->query('.//li', $li) as $n) { if (($i = $of($n)) !== null && isset($this->map[$i])) { $n->setAttribute('data-checked', $this->map[$i][0]); $at[$i] ??= $n; } }
          if ($prev) { $prev->parentNode->insertBefore($li, $prev->nextSibling); }
          elseif ($next) { $next->parentNode->insertBefore($li, $next); }
          else { $ul = $d->createElement('ul'); $ul->setAttribute('data-checklist', ''); $root->appendChild($ul)->appendChild($li); }
          $prev = $at[$id] = $li; } } }
    return self::inner($d, $root); }

  /** Names that were in $sent and are not in the answer. */
  public function lost(string $sent, string $answer): array {
    return array_values(array_filter(array_keys($this->map), static fn ($id) => (str_contains($sent, '⟦'.$id.'⟧') || str_contains($sent, '"'.$id.'"')) && !str_contains($answer, '⟦'.$id.'⟧'))); }

  /** A lost link, image or address as a line of its own for the end of the text; other names have no place without their sentence. */
  public function append(string $answer, array $lost): string {
    foreach ($lost as $id) {
      if (!preg_match('/^(link|image|url)-/', $id) && !str_contains($this->map[$id][0], '⟦url-') || str_starts_with($id, 'url-') && in_array($this->map[$id][0], array_column(array_filter($this->map, static fn ($k) => str_starts_with($k, 'link-'), ARRAY_FILTER_USE_KEY), 1), true)) { continue; } /* an address that is the text of a link comes with the link */
      $answer .= $this->html ? '<p>⟦'.$id.'⟧</p>' : "\n".'⟦'.$id.'⟧'; }
    return $answer; }

  /** What was lost, in words for the model. */
  public function names(array $lost): string { return implode(', ', array_map(fn ($id) => $id.(str_starts_with($id, 'link-') && $this->map[$id][1] !== '' && !$this->mask ? ' ('.mb_substr($this->map[$id][1], 0, 60).')' : ''), $lost)); }

  /** The answer with the real links, images and details, cleaned once more. */
  public function html(string $s): string {
    $one = function (string $s, bool $link) use (&$one): string {
      return (string) preg_replace_callback('~⟦([a-z\-]+?)-(\d+)⟧~u', function (array $m) use (&$one, $link): string {
        [$v, $text] = $this->map[$m[1].'-'.$m[2]] ?? ['', ''];
        return match ($m[1]) {
          'link' => $link ? self::a($v, $text) : htmlspecialchars($text ?: $v, ENT_NOQUOTES, 'UTF-8'),
          'image', 'line' => $v, 'check' => '',
          default => $one(htmlspecialchars($v, ENT_NOQUOTES, 'UTF-8'), $link) }; }, $s); };
    $s = (string) preg_replace_callback('~⟦((?:link|url)-\d+)⟧((?:(?!⟦\1⟧).)*?)⟦/\1⟧~su', fn ($m) => isset($this->map[$m[1]]) ? self::a($this->map[$m[1]][0], '', $one($m[2], false) ?: htmlspecialchars($this->map[$m[1]][1] ?: $this->map[$m[1]][0], ENT_NOQUOTES, 'UTF-8')) : $m[2], $s);
    return Html::clean((string) preg_replace('~⟦/?[a-z\-]+\d+⟧~u', '', $one($s, true))); }

  private static function a(string $url, string $text, string $inner = ''): string {
    return '<a href="'.htmlspecialchars(preg_match('~^www\.~i', $url) ? 'https://'.$url : $url, ENT_QUOTES, 'UTF-8').'">'.($inner !== '' ? $inner : htmlspecialchars($text !== '' ? $text : $url, ENT_NOQUOTES, 'UTF-8')).'</a>'; }

  public function text(string $s): string {
    $s = (string) preg_replace('~⟦(url-\d+)⟧([^⟦⟧]+)⟦/\1⟧~u', '$2 (⟦$1⟧)', $s);
    for ($i = 0; $i < 6 && str_contains($s, '⟦'); $i++) { $s = (string) preg_replace_callback('~⟦(/?)([a-z\-]+-\d+)⟧~u', fn ($m) => $m[1] ? '' : ($this->map[$m[2]][0] ?? ''), $s); }
    return $s; }

  /** @return array{0:\DOMDocument,1:\DOMXPath,2:\DOMElement} */
  private static function dom(string $html): array {
    $d = new \DOMDocument(); $was = libxml_use_internal_errors(true); $d->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>', LIBXML_NONET); libxml_clear_errors(); libxml_use_internal_errors($was);
    return [$d, new \DOMXPath($d), $d->getElementsByTagName('div')->item(0)]; }
  private static function inner(\DOMDocument $d, \DOMNode $n): string { $s = ''; foreach ($n->childNodes as $c) { $s .= $d->saveHTML($c); } return $s; } }
