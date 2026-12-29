<?php $srcC = ['server' => ['lav', 'server'], 'browser' => ['sky', 'globe'], 'desktop' => ['peach', 'monitor']]; ?>
<?= partial('partials/page_head', ['title' => 'Error logs', 'subtitle' => 'Errors from the server, browsers and the desktop tracker. Repeats are grouped; resolved errors reopen if they happen again.', 'crumbs' => [['System'], ['Audit log', '/admin/audit'], ['Error logs']],
  'actions' => '<a class="btn ghost" href="'.e(url('/admin/audit/errors/export?'.http_build_query(array_filter($f, static fn ($v) => $v !== '')))).'" title="Download the errors matching the current filters as a text file">'.icon('download', 'sm').' Download .txt</a>'.(user()['role_slug'] === 'super_admin' ? '<form method="post" action="'.e(url('/admin/audit/errors/clear')).'" data-confirm="Permanently delete all resolved errors?">'.csrf_field().'<button class="btn ghost">'.icon('trash', 'sm').' Clear resolved</button></form>' : '')]) ?>
<?= partial('admin::audit/_tabs', ['active' => 'errors']) ?>
<div class="grid g4 mb">
  <div class="tile dark"><span class="tile-ic"><?= icon('alert') ?></span><div><div class="num"><?= (int) $stats['open'] ?></div><div class="lbl">Open errors</div></div></div>
  <div class="tile bg-lav"><span class="tile-ic"><?= icon('server') ?></span><div><div class="num"><?= (int) $stats['server'] ?></div><div class="lbl">Server</div></div></div>
  <div class="tile bg-sky"><span class="tile-ic"><?= icon('globe') ?></span><div><div class="num"><?= (int) $stats['browser'] ?></div><div class="lbl">Browser</div></div></div>
  <div class="tile bg-peach"><span class="tile-ic"><?= icon('monitor') ?></span><div><div class="num"><?= (int) $stats['desktop'] ?></div><div class="lbl">Desktop tracker</div></div></div>
</div>
<div class="card">
  <form class="filters" method="get">
    <input type="search" name="q" aria-label="Search the errors" value="<?= e($f['q']) ?>" placeholder="Search message, file or page">
    <select name="source" aria-label="Source" data-autosubmit><option value="">All sources</option><?php foreach ($srcC as $k => $_): ?><option value="<?= $k ?>"<?= selected($k, $f['source']) ?>><?= ucfirst($k) ?></option><?php endforeach ?></select>
    <select name="state" aria-label="State" data-autosubmit><option value="open"<?= selected('open', $f['state']) ?>>Open</option><option value="resolved"<?= selected('resolved', $f['state']) ?>>Resolved</option><option value="all"<?= selected('all', $f['state']) ?>>All</option></select>
    <?= per_page_select(25, 'errors') ?>
    <button class="btn ghost sm"><?= icon('filter', 'sm') ?> Filter</button>
  </form>
  <?php if (!$p['items']): ?><?= empty_state($f['state'] === 'open' ? 'No open errors' : 'Nothing here', 'When something goes wrong in the app or the desktop tracker it shows up here.', 'celebrate') ?><?php else: ?>
  <?php $bulk = $f['state'] !== 'resolved'; if ($bulk): ?>
  <form id="err-bulk" method="post" action="<?= e(url('/admin/audit/errors/resolve')) ?>" class="err-bulk"><?= csrf_field() ?>
    <label class="err-check"><input type="checkbox" data-check-all="err-bulk" aria-label="Select all errors on this page"> <span class="small">Select all</span></label>
    <span class="xs muted"><b data-check-count="err-bulk">0</b> selected</span>
    <button class="btn sm mint" data-check-need="err-bulk" disabled><?= icon('check', 'sm') ?> Mark selected resolved</button>
    <?php if ($p['total'] > count($p['items'])): ?><button class="btn sm ghost" name="all" value="1" formnovalidate data-confirm="Mark all <?= (int) $p['total'] ?> open errors matching these filters as resolved?"><?= icon('check', 'sm') ?> Resolve all <?= (int) $p['total'] ?> matching</button><?php endif ?>
    <?php foreach (['source', 'q'] as $k): if ($f[$k] !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= e($f[$k]) ?>"><?php endif; endforeach ?><input type="hidden" name="state" value="open">
  </form>
  <?php endif ?>
  <div class="err-list">
  <?php foreach ($p['items'] as $r): [$c, $ic] = $srcC[$r['source']] ?? ['gray', 'alert']; $ctx = json_decode((string) $r['context'], true) ?: []; ?>
    <div class="err-row"><?php if ($bulk): ?><label class="err-check"><input type="checkbox" name="ids[]" value="<?= (int) $r['id'] ?>" form="err-bulk"<?= $r['resolved_at'] ? ' disabled' : '' ?> aria-label="Select this error"></label><?php endif ?>
    <details class="err-item">
      <summary>
        <span class="err-ic" style="--c:var(--<?= $c ?>)"><?= icon($ic, 'sm') ?></span>
        <div class="grow"><b class="err-msg"><?= e($r['message']) ?></b><div class="err-meta"><span class="pill pill-<?= $c ?>"><?= e(ucfirst($r['source'])) ?></span><span><?= e(ucfirst($r['level'])) ?></span><?php if ($r['file']): ?><span class="mono"><?= e($r['file'].($r['line'] ? ':'.(int) $r['line'] : '')) ?></span><?php endif ?><?php if ($r['user_name']): ?><span><?= e($r['user_name']) ?></span><?php endif ?></div></div>
        <div class="err-when"><span class="pill pill-<?= $r['occurrences'] > 9 ? 'red' : 'gray' ?>" title="Times it happened"><?= number_format((int) $r['occurrences']) ?>×</span><span><?= e(ago($r['last_seen'])) ?></span></div><span class="err-arr"><?= icon('chevron-down', 'sm') ?></span>
      </summary>
      <div class="err-body">
        <h4 class="err-h">Full message</h4><p class="err-full"><?= e($r['message']) ?></p>
        <dl class="kv small"><dt>First seen</dt><dd><?= e(fdatetime($r['first_seen'])) ?></dd><dt>Last seen</dt><dd><?= e(fdatetime($r['last_seen'])) ?></dd><dt>Page / request</dt><dd class="mono"><?= e($r['url'] ?: '-') ?></dd><dt>User</dt><dd><?= e($r['user_name'] ?: 'Guest / system') ?></dd><dt>Version</dt><dd><?= e($r['app_version'] ?: '-') ?></dd><dt>Client</dt><dd class="xs muted"><?= e($r['user_agent'] ?: '-') ?> · <?= e($r['ip'] ?: '-') ?></dd></dl>
        <?php foreach (['trace' => 'Stack trace', 'stack' => 'Stack trace'] as $k => $lbl): if (!empty($ctx[$k])): ?><h4 class="err-h"><?= $lbl ?></h4><pre class="err-pre"><?= e($ctx[$k]) ?></pre><?php endif; endforeach ?>
        <?php $extra = array_diff_key($ctx, ['trace' => 1, 'stack' => 1]); if ($extra): ?><h4 class="err-h">Details</h4><pre class="err-pre"><?= e(json_encode($extra, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre><?php endif ?>
        <?php if (!$r['resolved_at']): ?><form method="post" action="<?= e(url('/admin/audit/errors/'.$r['id'].'/resolve')) ?>"><?= csrf_field() ?><button class="btn sm mint"><?= icon('check', 'sm') ?> Mark resolved</button></form><?php else: ?><span class="pill pill-mint">Resolved <?= e(ago($r['resolved_at'])) ?></span><?php endif ?>
      </div>
    </details></div>
  <?php endforeach ?>
  </div>
  <?= pager($p) ?>
  <?php endif ?>
</div>
