<?php /* Dialogs of the Notes page; lists are filled by assets/js/notes.js when opened. */
$head = static fn (string $id, string $t, string $sub = '') => '<div class="modal-head"><div><h3 id="'.$id.'-t">'.e($t).'</h3>'.($sub ? '<p class="xs muted mb0">'.e($sub).'</p>' : '').'</div><button type="button" class="btn icon sm ghost" data-close aria-label="Close">'.icon('x', 'sm').'</button></div>'; ?>
<dialog class="modal nt-dlg" id="nt-share" aria-labelledby="nt-share-t"><?= $head('nt-share', 'Share this note', 'Only the people you choose here can see it.') ?>
  <form class="modal-body form" data-nt-form="share">
    <div data-nt-access class="nt-access"></div>
    <div class="field"><label for="nt-pq">Add team members</label><input type="search" id="nt-pq" data-nt-pq placeholder="Search people" autocomplete="off"><div class="nt-people" data-nt-people><p class="small muted">Loading…</p></div></div>
    <div class="nt-perm" role="radiogroup" aria-label="Permission"><label class="nt-opt"><input type="radio" name="can_edit" value="0" checked><span><?= icon('eye', 'sm') ?><b>Can view</b><small>Reads it</small></span></label><label class="nt-opt"><input type="radio" name="can_edit" value="1"><span><?= icon('edit', 'sm') ?><b>Can edit</b><small>Changes it and ticks items</small></span></label></div>
    <div class="field"><label for="nt-msg">Message <span class="muted">(optional)</span></label><input type="text" id="nt-msg" name="message" maxlength="300" placeholder="Please check the second point"></div>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Close</button><button class="btn primary" data-nt-share-go disabled><?= icon('send', 'sm') ?> <span>Share</span></button></div>
  </form></dialog>
<dialog class="modal nt-dlg sm" id="nt-labels" aria-labelledby="nt-labels-t"><?= $head('nt-labels', 'Labels', 'Your own labels, nobody else sees them.') ?>
  <div class="modal-body form"><div class="nt-lablist" data-nt-lablist></div>
    <form class="nt-addlab" data-nt-form="label" data-no-lock="1"><input type="text" name="name" maxlength="40" placeholder="New label" aria-label="New label" autocomplete="off"><button class="btn sm soft"><?= icon('plus', 'sm') ?> Add</button></form></div></dialog>
<dialog class="modal nt-dlg sm" id="nt-remind" aria-labelledby="nt-remind-t"><?= $head('nt-remind', 'Remind me', 'You get a notification that opens this note.') ?>
  <form class="modal-body form" data-nt-form="remind"><div class="chips" data-nt-quick></div>
    <div class="field"><label for="nt-at">Date and time</label><input type="datetime-local" id="nt-at" name="value" required></div>
    <div class="form-actions"><button type="button" class="btn ghost" data-nt-noremind>No reminder</button><button class="btn primary"><?= icon('check', 'sm') ?> Set reminder</button></div></form></dialog>
<?php if ($canLink): ?><dialog class="modal nt-dlg sm" id="nt-link" aria-labelledby="nt-link-t"><?= $head('nt-link', 'Link a project or client', 'Find the note by their name later. People you share it with only see the link if they may see the record.') ?>
  <form class="modal-body form" data-nt-form="link"><div class="field"><label for="nt-lp">Project</label><select id="nt-lp" name="project_id"></select></div><div class="field"><label for="nt-lc">Client</label><select id="nt-lc" name="client_id"></select></div>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('check', 'sm') ?> Save</button></div></form></dialog><?php endif ?>
<?php if ($canTask): ?><dialog class="modal nt-dlg sm" id="nt-task" aria-labelledby="nt-task-t"><?= $head('nt-task', 'Make a task') ?>
  <form class="modal-body form" data-nt-form="task"><div class="field"><label for="nt-tt">Task</label><input type="text" id="nt-tt" name="title" maxlength="255" required></div>
    <div class="form-grid"><div class="field"><label for="nt-td">Due date</label><input type="date" id="nt-td" name="due_date"></div><div class="field"><label for="nt-ta">Assign to</label><select id="nt-ta" name="assignee_id" data-find></select></div></div>
    <div class="form-actions"><button type="button" class="btn ghost" data-close>Cancel</button><button class="btn primary"><?= icon('check', 'sm') ?> Add task</button></div></form></dialog><?php endif ?>
<dialog class="modal wide nt-dlg" id="nt-hist" aria-labelledby="nt-hist-t"><?= $head('nt-hist', 'Version history', 'A version is kept about every 10 minutes of work, the last '.\Modules\Notes\Services\NoteStore::KEEP.'.') ?>
  <div class="modal-body nt-hist"><div class="nt-vers" data-nt-vers></div><div class="nt-vprev"><div class="rte-doc" data-nt-vdoc></div><div class="form-actions"><button type="button" class="btn primary" data-nt-vrestore hidden><?= icon('refresh', 'sm') ?> Restore this version</button></div></div></div></dialog>
<dialog class="modal wide nt-dlg" id="nt-clash" aria-labelledby="nt-clash-t"><div class="modal-head"><div><h3 id="nt-clash-t">This note was changed in two places</h3><p class="xs muted mb0">Nothing is lost. Choose what to keep.</p></div></div>
  <div class="modal-body"><div class="nt-two"><section><h4>Your version</h4><div class="rte-doc" data-nt-mine></div></section><section><h4 data-nt-by></h4><div class="rte-doc" data-nt-theirs></div></section></div>
    <div class="form-actions"><button type="button" class="btn ghost" data-nt-pick="theirs">Use the other version</button><button type="button" class="btn ghost" data-nt-pick="mine">Use my version</button><button type="button" class="btn primary" data-nt-pick="both"><?= icon('copy', 'sm') ?> Keep both</button></div></div></dialog>
