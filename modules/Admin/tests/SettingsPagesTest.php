<?php
use Modules\Admin\Services\SettingsSchema;
use Core\Notify;

return [
  'settings: every page sits in one of the four groups, no option is on two pages, moved pages redirect' => function () {
    act_as($GLOBALS['ADMIN_ID']); $seen = [];
    foreach (SettingsSchema::tabs() as $k => $t) {
      assert_true(isset(SettingsSchema::GROUPS[$t[5]]), "$k has a group");
      foreach (SettingsSchema::fields($k) as $f) { assert_true(!isset($seen[$f['key']]), $f['key'].' is only on one page'); $seen[$f['key']] = $k; } }
    foreach (SettingsSchema::ADVANCED as $k) { assert_true(isset($seen[$k]) || !str_starts_with($k, 'hr.') && !str_starts_with($k, 'attendance.'), "$k exists"); }
    foreach (SettingsSchema::MOVED as $old => $new) { $r = http('GET', '/admin/settings/'.$old); assert_true($r->status() === 302 || $r->status() === 301, "$old redirects"); } },

  'settings: the overview search lists every option with a link to it, and the option is on that page' => function () {
    act_as($GLOBALS['ADMIN_ID']); $home = http('GET', '/admin/settings')->body(); $ix = SettingsSchema::searchIndex();
    assert_true(str_contains($home, 'data-set-find') && substr_count($home, 'data-k="') === count($ix), 'one row per option');
    $labels = array_column($ix, 0);
    foreach (['Grace period', 'Minimum password length', 'Error log'] as $l) { assert_true(in_array($l, $labels, true), "$l can be found"); }
    foreach (['payroll', 'leave', 'attendance', 'email', 'users', 'general', 'mcp'] as $tab) {
      if (!isset(SettingsSchema::tabs()[$tab])) { continue; }
      $body = http('GET', '/admin/settings/'.$tab)->body();
      foreach (SettingsSchema::fields($tab) as $f) { $id = 'f-'.str_replace('.', '-', $f['key']); assert_true(str_contains($body, 'id="'.$id), "$tab: $id is on the page"); } } },

  'settings: long texts keep every word (first sentence, rest behind More)' => function () {
    foreach (SettingsSchema::tabs() as $k => $t) { foreach (SettingsSchema::fields($k) as $f) { [$a, $b] = SettingsSchema::short($f['hint'] ?? ''); assert_eq(preg_replace('/\s+/', ' ', $f['hint'] ?? ''), preg_replace('/\s+/', ' ', trim($a.' '.$b)), $f['key']); } } },

  'settings: email kinds of switched-off features are not offered' => function () {
    assert_true(isset(Notify::kinds()['reimbursements'], Notify::kinds()['tasks'], Notify::kinds()['other']));
    \Core\Features::set('feature:reimbursements', false);
    try { assert_true(!isset(Notify::kinds()['reimbursements']) && isset(Notify::kinds()['leave'])); }
    finally { \Core\Features::set('feature:reimbursements', true); } },
];
