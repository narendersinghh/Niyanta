<?php /* Employee grace time fields in the salary form: $g (stored setting: null company, 0 off, N minutes), $id (field id suffix), optional $stack (one column). Mode default = company setting, custom = minutes below, off. */
use Modules\Payroll\Services\PayrollService;
$g = $g ?? null; $mode = old('grace_mode', $g === null ? 'default' : ($g === 0 ? 'off' : 'custom')); $def = PayrollService::graceDefault(); ?>
<div class="<?= empty($stack) ? 'form-grid' : 'stack' ?>">
  <div class="field"><label for="grace-mode-<?= e($id) ?>">Grace time</label><select id="grace-mode-<?= e($id) ?>" name="grace_mode"><option value="default"<?= selected('default', $mode) ?>>Company setting (<?= $def ? $def.' min a day' : 'off' ?>)</option><option value="custom"<?= selected('custom', $mode) ?>>Own minutes</option><option value="off"<?= selected('off', $mode) ?>>Off for this employee</option></select><?= error_for('grace_mode') ?></div>
  <div class="field"><label for="grace-min-<?= e($id) ?>">Own minutes per day</label><div class="pay-unit"><input id="grace-min-<?= e($id) ?>" type="number" name="grace_minutes" min="1" max="120" step="1" value="<?= e(old('grace_minutes', $mode === 'custom' ? (string) (int) $g : '')) ?>" placeholder="<?= (int) ($def ?: 10) ?>"><span>min a day</span></div><div class="hint">Used when Own minutes is chosen.</div><?= error_for('grace_minutes') ?></div>
</div>
