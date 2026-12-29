<?= \Modules\Hr\Services\ProfilePage::head($emp, $prof, $tab) ?>
<?= partial('hr::employees/tab_'.$tab, get_defined_vars()) ?>
