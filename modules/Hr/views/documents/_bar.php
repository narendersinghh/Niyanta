<?php
/* $skip (optional): commands to leave out. Editor toolbar for company documents (the commands of assets/js/editor.js plus a page break). [command, label, glyph or svg path, shortcut]; '|' separates groups */
$svg = static fn (string $d) => '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="'.$d.'"/></svg>';
$tools = [
  ['block:p', 'Paragraph', '<span class="rte-g">P</span>', ''], ['block:h2', 'Heading', '<span class="rte-g">H2</span>', ''], ['block:h3', 'Smaller heading', '<span class="rte-g">H3</span>', ''], '|',
  ['bold', 'Bold', '<span class="rte-g"><b>B</b></span>', 'Ctrl+B'], ['italic', 'Italic', '<span class="rte-g"><i>I</i></span>', 'Ctrl+I'], ['underline', 'Underline', '<span class="rte-g"><u>U</u></span>', 'Ctrl+U'], ['strikeThrough', 'Strikethrough', '<span class="rte-g"><s>S</s></span>', ''], '|',
  ['ul', 'Bulleted list', $svg('M8 5h9M8 10h9M8 15h9M3.5 5h.01M3.5 10h.01M3.5 15h.01'), ''], ['ol', 'Numbered list', $svg('M9 5h8M9 10h8M9 15h8M3 3.5h1.2v3.5M2.8 12.2c.4-.6 2-.7 2 .3 0 .8-2 1.6-2 2.8h2.2'), ''], ['check', 'Checklist', $svg('M2.5 3.5h4v4h-4zM2.5 12.5h4v4h-4zM3.4 14.4l.9.9 1.6-1.8M10 5.5h7.5M10 14.5h7.5'), 'Ctrl+Enter toggles'], '|',
  ['quote', 'Quote', $svg('M4 6h4.5v4.5H6.2L4.5 14M11.5 6H16v4.5h-2.3L12 14'), ''], ['link', 'Link', $svg('M8.5 11.5a3.5 3.5 0 0 0 5 0l2.5-2.5a3.5 3.5 0 0 0-5-5l-1 1M11.5 8.5a3.5 3.5 0 0 0-5 0L4 11a3.5 3.5 0 0 0 5 5l1-1'), 'Ctrl+K'], ['image', 'Insert image', $svg('M3 4h14v12H3zM3 13l4-4 3 3 2-2 5 5M12.5 7.5h.01'), ''], ['table', 'Insert table', $svg('M3 4h14v12H3zM3 8h14M3 12h14M10 4v12'), ''],
  ['hr', 'Horizontal line', $svg('M2.5 10h15M6 5.5h8M6 14.5h8'), ''], ['break', 'Page break (the PDF starts a new page here)', $svg('M5 2.5V7h10V2.5M5 17.5V13h10v4.5M2.5 10h2M7 10h2M11 10h2M15.5 10h2'), ''], '|',
  ['clear', 'Clear formatting', $svg('M5 4.5h10M10 4.5 7.5 15.5M3.5 3.5l13 13'), ''], ['undo', 'Undo', $svg('M7 4 3 8l4 4M3 8h8.5a4.5 4.5 0 0 1 0 9H9'), 'Ctrl+Z'], ['redo', 'Redo', $svg('M13 4l4 4-4 4M17 8H8.5a4.5 4.5 0 0 0 0 9H11'), 'Ctrl+Y']];
$plain = ['image', 'hr', 'break', 'table', 'clear', 'undo', 'redo', 'link'];
?>
<div class="rte-bar" role="toolbar" aria-label="Formatting" aria-controls="rte-area">
  <?php foreach ($tools as $t): ?><?php if ($t === '|'): ?><span class="rte-sep" aria-hidden="true"></span><?php elseif (!in_array($t[0], $skip ?? [], true)): [$cmd, $label, $glyph, $kbd] = $t; ?><button type="button" class="rte-b" data-cmd="<?= e($cmd) ?>" aria-label="<?= e($label) ?>" title="<?= e($label.($kbd ? ' ('.$kbd.')' : '')) ?>"<?= in_array($cmd, $plain, true) ? '' : ' aria-pressed="false"' ?> tabindex="-1"><?= $glyph ?></button><?php endif ?><?php endforeach ?>
  <span class="rte-tbl" data-rte-table hidden><span class="rte-sep" aria-hidden="true"></span><?php foreach (['row+' => ['Add row below', '+ Row'], 'col+' => ['Add column right', '+ Col'], 'row-' => ['Delete row', '− Row'], 'col-' => ['Delete column', '− Col']] as $c => [$l, $g]): ?><button type="button" class="rte-b rte-t" data-cmd="<?= $c ?>" aria-label="<?= $l ?>" title="<?= $l ?>" tabindex="-1"><?= $g ?></button><?php endforeach ?></span>
</div>
