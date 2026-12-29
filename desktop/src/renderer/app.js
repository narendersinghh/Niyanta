/* Niyanta Tracker renderer. Talks to the main process only through window.tracker (preload bridge); the status / counter logic
   is shared with the checks (../shared/status.js, window.NyStatus). */
(() => {
  'use strict';
  const T = window.tracker;
  const S = window.NyStatus;
  const $ = id => document.getElementById(id);
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const every = s => !s ? '' : (s % 60 ? (s > 60 ? `${Math.floor(s / 60)} min ${s % 60} s` : `${s} s`) : (s === 60 ? 'minute' : `${s / 60} min`));
  const icon = (id, cls = '') => `<svg class="ic ${cls}"><use href="#i-${id}"/></svg>`;
  /* 12-hour clock unless the workspace chose 24-hour (Settings › General › Time format in the web app) */
  const time = v => new Date(v).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', hour12: !(ui && ui.account && ui.account.workspace && ui.account.workspace.clock === 24) }).replace(/\s?([AP]M)$/i, (m, x) => ' ' + x.toLowerCase());
  const { hms, hm, mmss } = S;
  let ui = null;
  let noticeShown = 0;
  const N = window.NyNotices;
  let noteOpen = null;  /* the message whose Details popup is open */
  const notes = {};     /* the messages on screen with details, by their place */
  let pickerKey = '';
  let modalKind = null;
  let modalKey = '';
  let modalReturn = null;
  let consentLater = false;
  let promptLater = '';
  let pomoDirty = false;
  let pomoBusy = false;
  let pomoTimer = null;
  let pomoMsg = '';
  let pomoMsgTimer = null;
  let sheetReturn = null;
  let meetBusy = false;
  let wsOpen = false;
  let pwOpen = false;
  let uninstallAsk = false;
  let signoutAsk = false;  /* signing out offline would delete what was not sent yet: ask first */
  /* tracking runs on another computer: {kind: 'takeover' (Start here) | 'pause', device} while the window asks first */
  let remoteAsk = null;
  const hostOf = u => { try { return u ? new URL(/^https?:\/\//i.test(u) ? u : 'https://' + u).host : ''; } catch (e) { return ''; } };

  window.addEventListener('error', e => T.reportError({ message: e.message, stack: e.error && e.error.stack }));
  window.addEventListener('unhandledrejection', e => T.reportError({ message: 'Unhandled rejection: ' + (e.reason && e.reason.message || e.reason), stack: e.reason && e.reason.stack }));

  /* ---------- rendering ---------- */

  function render(next) {
    if (!next || !next.screen) return;
    /* the project list comes only when it changed (main.js send()); otherwise the one we have stays */
    if (next && next.projects === undefined) {
      if (ui && ui.projects && ui.projectsRev === next.projectsRev) next.projects = ui.projects;
      else { next.projects = []; T.getState().then(full => { if (full && full.projects) render(full); }); } }
    ui = next;
    $('signin').classList.toggle('hide', ui.screen !== 'signin');
    $('tracker').classList.toggle('hide', ui.screen !== 'tracker');
    if (ui.screen === 'signin') renderSignin(); else renderTracker();
    renderSheet();
    renderModal();
    cover();
    tick(); }

  /* Sign in: the big "Sign in with your browser" button; the workspace field only when no workspace is known yet or after
     Change; email and password stay available behind "Use email and password instead". */
  function renderSignin() {
    if (!$('si-url').value && ui.login.url) $('si-url').value = ui.login.url;
    if (!$('si-email').value && ui.login.email) $('si-email').value = ui.login.email;
    const cn = ui.connect || {};
    const host = hostOf(ui.login.url);
    const field = wsOpen || !host;
    const show = (id, on) => $(id).classList.toggle('hide', !on);
    show('si-intro', !host && !cn.phase);
    show('si-ws-field', field && cn.phase !== 'waiting');
    show('si-ws-line', !field || cn.phase === 'waiting');
    $('si-host').textContent = $('si-host').title = (cn.phase && cn.host) || host;
    show('si-change-wrap', cn.phase !== 'waiting');
    $('si-change').setAttribute('aria-expanded', String(field));
    show('si-browser', cn.phase !== 'waiting');
    show('si-wait', cn.phase === 'waiting');
    const working = cn.phase === 'working';
    $('si-browser').disabled = ui.busy || working;
    $('si-browser-label').textContent = working ? 'Connecting...' : 'Sign in with your browser';
    const msg = cn.message || (!pwOpen && ui.error ? { text: ui.error, kind: 'error' } : null);
    show('si-cn-msg', !!msg);
    signinNote('si-cn-msg', 'si-cn-text', 'signin', msg);
    show('si-retry', !!(cn.message && cn.retry));
    show('si-form', pwOpen);
    $('si-pw-toggle').setAttribute('aria-expanded', String(pwOpen));
    $('si-pw-toggle').textContent = pwOpen ? 'Hide email and password' : 'Use email and password instead';
    $('si-submit').disabled = ui.busy || working;
    $('si-submit').textContent = ui.busy && !working ? 'Signing in...' : 'Sign in';
    signinNote('si-error', 'si-error-text', 'password', pwOpen && ui.error ? { text: ui.error, kind: 'error' } : null); }

  /** A message on the sign-in screen: colour and icon by kind, the short text and Details. */
  function signinNote(box, text, key, msg) {
    const n = msg ? N.describe(msg.text, msg.kind, { signin: true }) : null, el = $(box);
    el.className = 'alert ' + (n ? n.kind : 'hide');
    if (!n) { setHtml(text, ''); return; }
    el.querySelector('use').setAttribute('href', '#i-' + KIND_ICON[n.kind]);
    setHtml(text, noteText(key, n)); }

  function renderTracker() {
    const st = ui.state || { state: 'not_started', totals: {}, day: {} };
    const acc = ui.account;
    $('ws-name').textContent = $('ws-name').title = acc ? acc.workspace.name : '';
    $('ws-user').textContent = acc ? acc.name : '';
    $('ws-user').title = acc ? acc.email : '';
    $('avatar').textContent = acc ? (acc.initials || (acc.name || '?').slice(0, 1)).toUpperCase() : '';
    $('today').textContent = new Date().toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' });
    renderPickers(st);
    const s = st.state;
    const remote = !!ui.remote;
    const show = (id, on) => $(id).classList.toggle('hide', !on);
    /* tracking on another computer: the normal not-tracking look here; Start asks, then moves tracking to this computer */
    show('btn-start', ['not_started', 'ended'].includes(s) || remote);
    show('btn-pause', s === 'tracking' && !remote);
    show('btn-resume', s === 'paused' || s === 'stopped');
    show('meet', !remote);
    renderMeeting(st);
    renderBanners(st);
    setHtml('update-slot', updateCard());
    revealNotices();
    document.querySelectorAll('[data-pc]').forEach(el => { el.style.width = el.dataset.pc + '%'; });
    renderMonitoring();
    const sync = $('sync');
    sync.classList.toggle('off', !!ui.offline); sync.classList.toggle('busy', !ui.offline && !!ui.pending);
    $('sync-text').textContent = `v${ui.version} · ` + (ui.offline ? `Offline, ${ui.pending} waiting` : (ui.pending ? `Syncing ${ui.pending}...` : 'All changes synced')); }

  /** How much offline time the workspace counts: no internet (settings.offline_minutes) or the workspace not answering (server_down_minutes). */
  function offlineNote() {
    const s = ui.settings || {}; const m = Math.max(10, +(ui.noServer ? s.server_down_minutes || 30 : s.offline_minutes || 15));
    const t = m >= 60 ? `${Math.floor(m / 60)} h${m % 60 ? ' ' + (m % 60) + ' min' : ''}` : `${m} minutes`;
    return `Up to ${t} offline is counted when you are back online; after that, time is not counted.`; }

  function renderPickers(st) {
    const on = ui.projectsEnabled;
    $('pickers').classList.toggle('hide', !on);
    if (!on) { closePick(); return; }
    const sel = ui.selection || {};
    const key = JSON.stringify([ui.projectsRev, (ui.projects || []).length, sel]);
    if (key !== pickerKey) {
      pickerKey = key;
      fillProjects(sel.project_id);
      fillTasks(sel.task_id);
      if (pickOpen) drawPick(true); } }

  /* Project and Task: a button that opens a list with a search box on top (#picker, shared by both) */
  const picked = { project: '', task: '' };
  let pickOpen = null;
  let pickAt = -1;
  const curProject = () => ui.projects.find(x => String(x.id) === picked.project);
  const pickItems = kind => kind === 'project' ? ui.projects.map(p => ({ id: String(p.id), name: p.name })) : ((curProject() || {}).tasks || []).map(t => ({ id: String(t.id), name: t.title, mine: t.mine }));

  function fillProjects(pid) {
    picked.project = pid ? String(pid) : '';
    const p = curProject();
    setText('project-val', p ? p.name : 'No project'); $('project').title = p ? p.name : ''; }

  function fillTasks(taskId) {
    const p = curProject(), tasks = p ? p.tasks : [], t = tasks.find(x => String(x.id) === String(taskId || ''));
    picked.task = t ? String(t.id) : '';
    setText('task-val', t ? t.title : (p ? (tasks.length ? 'No specific task' : 'No open tasks') : 'Select a project first'));
    $('task').title = t ? t.title : '';
    $('task').disabled = !p || !tasks.length;
    if (pickOpen === 'task' && $('task').disabled) closePick(); }

  /** Entries with every searched word in their name; without a search also "No project" / "No specific task". */
  function drawPick(keep) {
    const words = $('picker-q').value.trim().toLowerCase().split(/\s+/).filter(Boolean), cur = picked[pickOpen];
    const list = pickItems(pickOpen).filter(x => { const n = x.name.toLowerCase(); return words.every(w => n.includes(w)); });
    if (!words.length) list.unshift({ id: '', name: pickOpen === 'project' ? 'No project' : 'No specific task', none: true });
    $('picker-list').innerHTML = list.map((x, i) => `<li id="pick-${i}" role="option" data-id="${esc(x.id)}" aria-selected="${x.id === cur}"${x.none ? ' class="none"' : ''}><span>${esc(x.name)}</span>${x.mine ? '<small>mine</small>' : ''}${x.id === cur ? icon('check', 'sm') : ''}</li>`).join('') || `<li class="empty" role="presentation">No ${pickOpen} matches</li>`;
    markPick(keep ? Math.min(pickAt, list.length - 1) : (words.length ? (list.length ? 0 : -1) : Math.max(0, list.findIndex(x => x.id === cur)))); }

  function markPick(i) {
    pickAt = i;
    document.querySelectorAll('#picker-list [role=option]').forEach((el, n) => { el.classList.toggle('at', n === i); if (n === i) el.scrollIntoView({ block: 'nearest' }); });
    if (i < 0) $('picker-q').removeAttribute('aria-activedescendant'); else $('picker-q').setAttribute('aria-activedescendant', 'pick-' + i); }

  function openPick(kind) {
    if (pickOpen) closePick();
    pickOpen = kind;
    const q = $('picker-q'), box = $('picker'), r = $(kind).getBoundingClientRect(), c = $('pickers').getBoundingClientRect();
    q.value = ''; q.placeholder = kind === 'project' ? 'Search projects…' : 'Search tasks…'; q.setAttribute('aria-label', q.placeholder.slice(0, -1));
    const below = innerHeight - r.bottom - 12, above = r.top - 12, down = below >= 240 || below >= above;
    Object.assign(box.style, { left: c.left + 'px', width: c.width + 'px', maxHeight: Math.min(320, down ? below : above) + 'px', top: down ? r.bottom + 4 + 'px' : 'auto', bottom: down ? 'auto' : innerHeight - r.top + 4 + 'px' });
    box.classList.remove('hide'); $(kind).setAttribute('aria-expanded', 'true');
    drawPick(); q.focus(); }

  function closePick(back) {
    if (!pickOpen) return;
    const k = pickOpen; pickOpen = null;
    $('picker').classList.add('hide'); $(k).setAttribute('aria-expanded', 'false');
    if (back) $(k).focus(); }

  function choosePick(id) {
    const kind = pickOpen, same = picked[kind] === id;
    closePick(true);
    if (same) return;
    if (kind === 'project') { fillProjects(id); fillTasks(null); } else fillTasks(id);
    T.select(currentSel()); }

  function currentSel() { return { project_id: +picked.project || null, task_id: +picked.task || null }; }

  /** Meeting mode switch: on while tracking; switching it on when not tracking starts (or resumes) tracking first. */
  function renderMeeting(st) {
    const on = !!ui.meeting;
    $('meet-on').checked = on;
    $('meet-on').disabled = meetBusy;
    $('meet').classList.toggle('on', on);
    $('meet-left').classList.toggle('hide', !on);
    const mins = Math.round(S.MEETING_MS / 60000);
    /* "Auto off in 30 min." never breaks inside (no lone "min." on a line of its own) */
    const off = `Auto\u00a0off\u00a0in\u00a0${mins}\u00a0min.`;
    setText('meet-hint', on ? 'Turn it off when the meeting ends.' : (st.state === 'tracking' ? `Activity not counted. ${off}` : `Starts tracking, activity not counted. ${off}`)); }

  /** The x that closes a notice (main.js tracker:dismiss, ids in guard.DISMISS_IDS). */
  const closeX = id => `<button class="x-btn" type="button" data-close="${id}" aria-label="Dismiss" title="Dismiss">${icon('x', 'sm')}</button>`;
  const KIND_ICON = { info: 'info', warn: 'warn', error: 'error' };
  /** Short text of a message plus its Details link (popup); keeps the message for the popup under `key`. */
  function noteText(key, n) { notes[key] = n; return `${esc(n.title)}${N.more(n) ? ` <button class="more" type="button" data-more="${key}">Details</button>` : ''}`; }
  /** One message: icon and colour by kind (blue notice, orange warning, red error), one short line, Details. */
  function note(key, n, actions = '', id = null) { return banner(n.kind, `${icon(KIND_ICON[n.kind], 'sm')}<span>${noteText(key, n)}</span>`, actions, id); }
  function banner(kind, html, actions = '', id = null) { return `<div class="alert ${kind}" role="status"><div class="grow">${html}</div>${actions}${id ? closeX(id) : ''}</div>`; }
  /** Banner with its buttons on a row below the text (pomodoro). */
  function stackBanner(kind, html, actions, id = null) { return `<div class="alert stack ${kind}" role="status"><div>${html}${id ? closeX(id) : ''}</div><div class="acts">${actions}</div></div>`; }

  function pomodoroBanners(st) {
    const p = ui.pomodoro;
    if (!p || !p.on) return [];
    if (p.due && st.state === 'tracking') return [stackBanner('ok', `${icon('coffee', 'sm')} <span><b>Time for a ${+p.brk}-minute break</b><br>You have tracked ${+p.work} minutes without a break.</span>`, '<button class="btn" data-pomo="break">Take a break</button><button class="btn" data-pomo="snooze">Snooze 10 min</button>', 'pomodoro')];
    if (p.breakUntil && st.state === 'paused' && !p.breakHidden) return [stackBanner('info', `${icon('coffee', 'sm')} <span><b>On a ${+p.breakMinutes}-minute break</b><br>Tracking is paused. <span data-countdown="${+p.breakUntil}">${mmss(p.breakUntil - Date.now())}</span> left.</span>`, '<button class="btn" data-resume>Resume now</button>', 'pomodoro')];
    if (p.over && st.state === 'paused') return [stackBanner('ok', `${icon('coffee', 'sm')} <span><b>Break over</b><br>Resume tracking when you are ready.</span>`, '<button class="btn" data-resume>Resume</button><button class="btn" data-pomo="dismiss">Not yet</button>', 'pomodoro')];
    return []; }

  function renderBanners(st) {
    const b = [];
    const dis = ui.dismissed || {};
    if (ui.remote) b.push(stackBanner('info', `${icon('monitor', 'sm')} <span><b>Tracking on ${esc(ui.remote.device || 'another computer')}</b><br>This computer is not recording.</span>`, '<button class="btn" data-takeover>Track on this computer instead</button><button class="btn" data-remote-pause>Pause</button>'));
    if (ui.notice && ui.notice.id !== noticeShown) b.push(note('notice', N.describe(ui.notice.text, ui.notice.kind), ui.notice.action === 'meeting-on' ? `<button class="btn" data-meeting-on="${ui.notice.id}">Turn back on</button>` : '', 'notice'));
    b.push(...pomodoroBanners(st));
    if (ui.idlePause && ui.idlePause.back && !ui.idlePause.dismissed && st.state === 'paused') b.push(banner('info', `${icon('coffee', 'sm')}<span>Paused after ${+ui.idlePause.minutes} min without activity</span>`, '<button class="btn" data-resume>Resume</button>', 'idle'));
    if (ui.offline && !dis.offline) {
      const net = ui.netReason ? N.describe(ui.netReason, 'warn') : { detail: [], steps: [], code: '' };
      b.push(note('offline', { kind: 'warn', title: ui.noServer ? 'Workspace is not answering' : 'Offline, your work is saved', detail: [ui.noServer ? 'The internet works, but your workspace does not answer. Your work is saved and sent by itself later.' : 'Your actions are saved on this computer and sent by themselves when the internet is back.', offlineNote(), ...(ui.noServer ? net.detail.slice(0, 1) : [])], steps: ui.noServer ? net.steps : [], code: net.code }, '', 'offline')); }
    const perm = ui.monitoring && ui.monitoring.permission;
    if (ui.monitoring && ui.settings.screenshots_enabled && ui.consent && ui.consent.given && (perm === 'denied' || perm === 'reallow') && !dis.permission) b.push(note('permission', perm === 'reallow'
      ? { kind: 'warn', title: 'Allow screen recording again', detail: ['macOS asks for this permission again after an update. Your time is still tracked, only screenshots are missing.'], steps: ['Choose Allow when macOS asks.', 'Then choose Quit & Reopen.'] }
      : { kind: 'warn', title: 'Screenshots are blocked', detail: ['Your workspace uses screenshots, but this Mac does not let the app take them. Your time is still tracked.'], steps: ['Choose Open settings.', 'Turn on Niyanta Tracker under Screen Recording.', 'Restart the app.'] }, '<button class="btn" data-open="permissions">Open settings</button>', 'permission'));
    if (ui.consent && ui.consent.needed && st.state === 'tracking' && !ui.remote && modalKind !== 'consent' && !dis.consent) b.push(note('consent', { kind: 'warn', title: 'Please review the screen monitoring notice' }, '<button class="btn" data-consent>Review</button>', 'consent'));
    setHtml('banners', b.join('')); }

  /* A notice that appears while Settings is open (e.g. after Check for updates) would be hidden behind the drawer: close
     the drawer so it is seen. Keys are the notices' text without numbers, so a ticking countdown or progress is not "new". */
  let noticeKeys = null;
  function revealNotices() {
    const keys = [...document.querySelectorAll('#banners .alert, #update-slot .upd-head')].map(el => el.textContent.replace(/\d+/g, '#').replace(/\s+/g, ' ').trim().slice(0, 80));
    const fresh = noticeKeys !== null && keys.some(k => !noticeKeys.includes(k));
    noticeKeys = keys;
    if (fresh && !$('sheet').classList.contains('hide')) closeSheet(); }

  const BUSY = ['downloading', 'verifying', 'ready', 'installing'];
  /** Short steps after the installer was saved to Downloads (fallback, .deb, development builds). */
  const MANUAL = {
    windows: ['The installer opened. If you do not see it, click <b>Open installer</b>.', 'Follow it to the end: it replaces this version and keeps your sign-in.', 'Niyanta Tracker starts again by itself.'],
    msi: ['The MSI installer opened. If you do not see it, click <b>Open installer</b>.', 'Quit Niyanta Tracker (tray icon › <b>Quit</b>), then follow the installer: it replaces this version and keeps your sign-in.', 'Leave <b>Run Niyanta Tracker</b> ticked on its last page.'],
    mac: ['The disk image opened. Quit Niyanta Tracker (menu bar icon › <b>Quit</b>).', 'Drag <b>Niyanta Tracker</b> onto <b>Applications</b> and choose <b>Replace</b>.', 'Open it from Applications. The download has no quarantine flag, so macOS opens it without warnings.'],
    linux: ['The new AppImage is in your Downloads folder and is already executable.', 'Quit Niyanta Tracker, then double-click the new AppImage.', 'You can delete the old AppImage afterwards.'],
    deb: ['The new package opened in your software installer: click <b>Install</b>.', 'Or run the command below in a terminal.', 'Then click <b>Restart app</b>. Tracking continues.'] };

  /** The update card at the top: "Niyanta Tracker X is available" with Update now, its progress, the manual download and its steps. */
  function updateCard() {
    const up = ui.update;
    if (!up || !(up.available || up.manual)) return '';
    const busy = up.want && BUSY.includes(up.status);
    /* closed with its x: gone for this version (Settings › Version still has it); never while an update is running */
    if (up.dismissed && !busy) return '';
    const v = esc(up.latest || '');
    const head = (title, sub) => `<div class="upd-head">${icon('download')}<div class="grow"><b>${title}</b>${sub ? `<small>${sub}</small>` : ''}</div>${busy ? '' : closeX('update')}</div>`;
    const card = (cls, inner) => `<section class="upd ${cls}" aria-live="polite">${inner}</section>`;
    if (up.status === 'manual' && up.manual) {
      const m = up.manual;
      const steps = (MANUAL[m.kind] || MANUAL.windows).map(x => `<li>${x}</li>`).join('');
      const cmd = m.command ? `<div class="upd-cmd"><code>${esc(m.command)}</code><button class="btn sm" data-copy-text="${esc(m.command)}">Copy</button></div>` : '';
      const acts = (m.kind === 'linux' ? '<button class="btn sm" data-installer>Show in folder</button>' : '<button class="btn sm" data-installer>Open installer</button>') + (m.kind === 'deb' ? '<button class="btn primary sm" data-restart-app>Restart app</button>' : '');
      return card('ok', head(`Version ${v} downloaded`, `Saved to ${esc(m.folder)}`) + `<ol class="upd-steps">${steps}</ol>${cmd}<div class="acts">${acts}</div>`); }
    if (up.want && BUSY.includes(up.status)) {
      const pc = up.status === 'downloading' ? Math.max(2, +up.percent || 0) : 100;
      const msi = up.mode === 'msi';
      const label = { downloading: `Downloading${up.auto && up.mode !== 'deb' && !msi ? '' : ' the installer'}... ${+up.percent || 0}%`, verifying: 'Checking the download...', ready: msi ? 'Opening the installer. The app closes in a moment.' : 'Installing. The app restarts in a moment.', installing: msi ? 'Opening the installer. The app closes in a moment.' : 'Installing. The app restarts in a moment.' }[up.status];
      return card('info', head(`Updating to Niyanta Tracker ${v}`, up.auto ? 'Keep working. Tracking pauses for the restart and continues by itself.' : '') + `<div class="upd-bar" role="progressbar" aria-label="Update progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pc}"><span data-pc="${pc}"></span></div><small class="upd-label">${label}</small>`); }
    if (up.status === 'error') {
      const n = N.describe(up.error || 'The automatic update did not work.', 'warn');
      notes.update = { kind: 'warn', title: 'The automatic update did not work', detail: (n.detail.length ? n.detail : [n.title]).concat('Your current version keeps working and your time is safe.'), steps: up.mode === 'portable' ? ['Download the new zip from your workspace.', 'Extract it and use it instead of this folder.'] : ['Choose Download: it downloads inside the app and opens the installer.', 'Follow the installer to the end. It keeps your sign-in.'], code: n.code };
      return card('warn', head(`Version ${v} was not installed`, 'Automatic update failed. <button class="more" type="button" data-more="update">Details</button>') + '<div class="acts"><button class="btn primary sm" data-download-installer>Download</button>' + (up.auto ? '<button class="btn sm" data-install-update>Try again</button>' : '') + '</div>'); }
    const list = up.notes && up.notes.length ? `<ul class="upd-notes">${up.notes.map(n => `<li>${esc(n)}</li>`).join('')}</ul>` : '';
    const sub = up.mode === 'portable' ? 'This is the portable version: get the new zip from your workspace, extract it and use it instead of this folder.'
      : up.mode === 'msi' ? 'Downloads the new MSI installer and opens it; the app closes so it can be replaced. Click through the installer, then tracking continues.'
      : up.auto ? (up.mode === 'deb' ? 'Downloads the new package and opens your software installer.' : 'One click: it downloads, installs and restarts. Tracking continues.') : 'Downloads the installer inside the app and opens it.';
    notes.new = { kind: 'info', title: `Updating to version ${up.latest || ''}`, detail: [sub, 'Your sign-in and your tracked time stay as they are.'], steps: [] };
    return card('hot', head(`Version ${v} is available`, `You have ${esc(up.current)}. <button class="more" type="button" data-more="new">Details</button>`) + list + `<div class="acts">${up.auto ? '<button class="btn light" data-install-update>Update now</button>' : '<button class="btn light" data-download-installer>Download the new version</button>'}</div>`); }

  /** One quiet line about screen monitoring (screenshots themselves are never shown in the app) and the last activity level. */
  function renderMonitoring() {
    const m = ui.monitoring || {};
    const last = ui.activity && ui.activity.last;
    const a = last && ui.state && ui.state.state === 'tracking' && !ui.remote ? (last.meeting ? `Last ${esc(every(last.seconds))}: meeting` : `Activity ${+last.pct}% (last ${esc(every(last.seconds))})`) : '';
    const mon = !ui.settings.screenshots_enabled ? '' : (m.on ? `Screenshots every ${esc(every(m.interval))}${a ? '' : ' while tracking'}` : 'Screen monitoring is on: please review the notice');
    const line = [mon, a].filter(Boolean).join(' · ');
    setHtml('mon-info', line ? `${icon(mon ? 'camera' : 'check', 'sm')} <span title="${line}">${line}</span>` : ''); }

  function renderSheet() {
    if (!ui || ui.screen !== 'tracker') { $('sheet').classList.add('hide'); return; }
    /* closed: nothing to update (openSheet renders it) */
    if ($('sheet').classList.contains('hide')) return;
    $('p-launch').checked = !!ui.prefs.launchAtLogin;
    $('p-tone').checked = ui.prefs.tone !== false;
    $('p-notify').checked = !!ui.prefs.notify;
    $('p-notify').disabled = !ui.prefs.notifyAllowed;
    $('p-notify').closest('.switch-row').classList.toggle('locked', !ui.prefs.notifyAllowed);
    setHtml('p-notify-hint', ui.prefs.notifyAllowed ? 'Show a small notice each time a screenshot is taken.' : `${icon('lock', 'sm')} ${ui.prefs.notify ? 'Your workspace keeps this notice on for everyone.' : 'Your workspace has turned this notice off.'}`);
    renderPomodoroForm();
    const m = ui.monitoring || {};
    $('p-monitor').textContent = !ui.settings.screenshots_enabled ? 'Screenshots are off in your workspace. Only your tracked time and activity level (not what you type) are recorded.'
      : (ui.consent.given ? `Screenshots of all screens every ${every(m.interval)} while tracking. You can see them in the web app and revoke consent there.` : 'Screenshots are on in your workspace, but you have not accepted the notice yet.')
      + ' Activity is whether there was keyboard or mouse input in each 12-second block, read from the system every second: never what you type, and nothing is counted.'
      + ' Meeting mode keeps tracking but leaves that time out of your activity average.';
    $('p-perm').classList.toggle('hide', ui.platform !== 'darwin');
    $('p-version').textContent = ui.version;
    const up = ui.update;
    const busy = up && up.want && BUSY.includes(up.status);
    $('p-update-state').textContent = !up ? 'not checked yet' : (busy ? `updating to ${up.latest} (${+up.percent || 0}%)` : (up.available ? `version ${up.latest} available` : 'up to date'));
    $('p-download').classList.toggle('hide', !(up && up.available && !busy));
    $('p-download').lastChild.textContent = up && up.auto && up.status !== 'error' ? ' Update now' : ' Download the new version';
    $('p-account').textContent = ui.account ? `${ui.account.name} · ${ui.account.email} · ${ui.account.workspace.url}${ui.prefs.tokenProtected ? ' · sign-in stored in the system keychain' : ''}` : ''; }

  /* Pomodoro settings save themselves (like the other switches): the switch at once, the minutes as soon as they are
     valid (a short pause after typing, or leaving the field). pomoDirty only protects a field while it is being edited. */
  function renderPomodoroForm(force = false) {
    const p = ui.pomodoro;
    if (!p) return;
    if (!pomoBusy) $('pomo-on').checked = !!p.on;
    if (!pomoDirty || force) { $('pomo-work').value = p.work; $('pomo-brk').value = p.brk; }
    pomoState(); }

  /** Field validity and the status line under the pomodoro fields. */
  function pomoState(msg) {
    const work = +$('pomo-work').value, brk = +$('pomo-brk').value;
    const okW = Number.isInteger(work) && work >= 1 && work <= 600, okB = Number.isInteger(brk) && brk >= 1 && brk <= 120;
    $('pomo-work').setAttribute('aria-invalid', okW ? 'false' : 'true'); $('pomo-brk').setAttribute('aria-invalid', okB ? 'false' : 'true');
    $('pomo-form').classList.toggle('off', !$('pomo-on').checked);
    const p = ui && ui.pomodoro;
    const text = msg || pomoMsg || (!okW ? 'Working time: 1 to 600 minutes.' : !okB ? 'Break: 1 to 120 minutes.'
      : (p && p.on ? `On: a ${p.brk}-minute break after ${p.work} minutes of tracking.` : 'Off: no break reminders.'));
    setText('pomo-msg', text);
    $('pomo-msg').classList.toggle('bad', !okW || !okB);
    return okW && okB; }

  /** Save what the form shows; invalid minutes keep the saved ones (the switch alone always saves). */
  async function savePomodoro() {
    clearTimeout(pomoTimer);
    const p = ui.pomodoro || {};
    const valid = pomoState();
    const prefs = { on: $('pomo-on').checked, work: valid ? +$('pomo-work').value : p.work, brk: valid ? +$('pomo-brk').value : p.brk };
    pomoBusy = true;
    let r = null;
    try { r = await T.setPomodoro(prefs); } catch (e) { r = null; } finally { pomoBusy = false; }
    if (r && r.ok) {
      pomoDirty = false;
      ui.pomodoro = Object.assign({}, ui.pomodoro, r.prefs);
      pomoFlash(r.prefs.on ? `Saved. A ${r.prefs.brk}-minute break after ${r.prefs.work} minutes of tracking.` : 'Saved. Break reminders are off.');
      renderPomodoroForm(!$('pomo-form').contains(document.activeElement) || document.activeElement === $('pomo-on')); }
    else { $('pomo-on').checked = !!p.on; pomoFlash('Could not save. Please try again.'); } }

  function pomoFlash(text) { pomoMsg = text; pomoState(); clearTimeout(pomoMsgTimer); pomoMsgTimer = setTimeout(() => { pomoMsg = ''; if (ui) pomoState(); }, 4000); }

  /** What lies behind Settings or a message is out of reach for the keyboard and screen readers. */
  function cover() {
    const m = !!modalKind, s = !$('sheet').classList.contains('hide');
    $('signin').inert = m; $('tracker').inert = m || s; $('sheet').inert = m; }

  /* ---------- modals: sync before quitting > consent notice > update prompt (once per version) ---------- */

  function wantedModal() {
    if (ui.uninstall && (ui.uninstall.step || ui.uninstall.error)) return 'uninstall';
    if (ui.quitSync) return 'sync';
    if (uninstallAsk) return 'uninstall-ask';
    if (signoutAsk && ui.screen === 'tracker' && ui.offline && ui.pending) return 'signout';
    signoutAsk = false;
    if (ui.connect && ui.connect.phase === 'confirm') return 'connect';
    if (noteOpen) return 'note';
    if (ui.screen !== 'tracker') return null;
    if (remoteAsk && !(remoteAsk.kind === 'pause' && !ui.remote)) return 'remote';
    if (ui.consent && ui.consent.needed && (modalKind === 'consent' || (ui.state && ui.state.state === 'tracking' && !ui.remote && !consentLater))) return 'consent';
    if (ui.update && ui.update.prompt && promptLater !== ui.update.latest) return 'update';
    return null; }

  function renderModal() {
    const kind = wantedModal();
    const was = modalKind;
    modalKind = kind;
    $('modal').classList.toggle('hide', !kind);
    cover();
    if (!kind) { modalKey = ''; if (was && modalReturn && document.contains(modalReturn)) modalReturn.focus(); modalReturn = null; return; }
    if (!was) modalReturn = document.activeElement;
    const key = kind + '|' + (kind === 'note' ? noteOpen.title : kind === 'remote' ? remoteAsk.kind + '|' + remoteAsk.device : kind === 'update' ? ui.update.latest : kind === 'signout' ? ui.pending : kind === 'connect' ? ui.connect.host + '|' + ui.connect.switching : kind === 'uninstall' ? (ui.uninstall.step || '') + '|' + (ui.uninstall.error || '') : '');
    const fresh = key !== modalKey;
    modalKey = key;
    if (kind === 'sync') { renderSync(fresh); return; }
    if (!fresh) return;
    if (kind === 'uninstall-ask') {
      $('m-art').innerHTML = `<div class="bubble danger">${icon('x')}</div>`;
      $('m-title').textContent = 'Uninstall Niyanta Tracker?';
      $('m-body').className = 'm-body';
      $('m-body').innerHTML = `<p>This is what happens:</p><ul><li>Tracking stops and your data is synced to the server first.</li><li>You are signed out on this device.</li><li>The app and all its data on this computer are removed.${ui && ui.platform === 'win32' ? ' Windows then shows the Niyanta Tracker uninstaller: click <b>Uninstall</b> to finish.' : ''}</li></ul><p class="note">Your tracked time, timesheets and screenshots stay in your workspace.</p>`;
      $('m-actions').innerHTML = '<button class="btn ghost" data-uninstall="cancel">Cancel</button><button class="btn danger" data-uninstall="confirm">Uninstall</button>';
      setTimeout(() => { const b = $('m-actions').querySelector('.ghost'); if (b) b.focus(); }, 0);
      return; }
    if (kind === 'signout') {
      $('m-art').innerHTML = `<div class="bubble warn">${icon('warn')}</div>`;
      $('m-title').textContent = 'Sign out while offline?';
      $('m-body').className = 'm-body center';
      $('m-body').innerHTML = `<p>${+ui.pending} ${+ui.pending === 1 ? 'item was' : 'items were'} not sent to your workspace yet. Signing out now deletes ${+ui.pending === 1 ? 'it' : 'them'}, and that time may not be counted.</p>`;
      $('m-actions').innerHTML = '<button class="btn primary" data-signout="cancel">Stay signed in</button><button class="btn danger" data-signout="ok">Sign out</button>'; }
    if (kind === 'uninstall') {
      const u = ui.uninstall;
      $('m-art').innerHTML = u.error ? `<div class="bubble danger">${icon('x')}</div>` : `<div class="bubble spin">${icon('sync')}</div>`;
      $('m-title').textContent = u.error ? 'Niyanta Tracker was not fully removed' : 'Removing Niyanta Tracker...';
      $('m-body').className = 'm-body' + (u.error ? '' : ' center');
      $('m-body').innerHTML = u.error ? `<p>${esc(u.error)}</p>${u.left && u.left.length ? `<p>Still on this computer:</p><ul>${u.left.map(x => `<li>${esc(x)}</li>`).join('')}</ul>` : ''}` : `<p role="status" aria-live="polite">${esc(u.step)}</p><p class="note">The app closes by itself when it is done.</p>`;
      $('m-actions').innerHTML = u.error ? '<button class="btn primary" data-uninstall="ok">OK</button>' : '';
      setTimeout(() => { const b = $('m-actions').querySelector('button'); if (b) b.focus(); }, 0);
      return; }
    if (kind === 'note') {
      const n = noteOpen;
      $('m-art').innerHTML = `<div class="bubble ${n.kind}">${icon(KIND_ICON[n.kind])}</div>`;
      $('m-title').textContent = n.title;
      $('m-body').className = 'm-body long';
      $('m-body').innerHTML = (n.detail || []).map(x => `<p>${esc(x)}</p>`).join('') + (n.steps && n.steps.length ? `<div class="m-steps"><b>What to do</b><ol>${n.steps.map(x => `<li>${esc(x)}</li>`).join('')}</ol></div>` : '') + (n.code ? `<div class="m-code"><span><b>Error code</b>${esc(n.code)}</span><button class="btn sm soft" data-copy-text="${esc(n.title + ' (' + n.code + ')')}">Copy</button></div>` : '');
      $('m-actions').innerHTML = '<button class="btn primary" data-note-ok>OK</button>'; }
    if (kind === 'remote') {
      const dev = esc(remoteAsk.device || 'another computer');
      const pause = remoteAsk.kind === 'pause';
      $('m-art').innerHTML = `<div class="bubble">${icon(pause ? 'pause' : 'monitor')}</div>`;
      $('m-title').textContent = pause ? 'Pause tracking?' : 'Track on this computer?';
      $('m-body').className = 'm-body center';
      $('m-body').innerHTML = pause ? `<p>Tracking runs on <b>${dev}</b>. Pausing stops it there.</p>` : `<p>Tracking runs on <b>${dev}</b>. It stops there and continues here on the same project.</p>`;
      $('m-actions').innerHTML = `<button class="btn ghost" data-remote-ask="cancel">Cancel</button><button class="btn primary" data-remote-ask="ok">${pause ? 'Pause' : 'Track here'}</button>`; }
    if (kind === 'consent') {
      const p = ui.consent.policy || { points: [] };
      $('m-art').innerHTML = `<div class="bubble">${icon('shield')}</div>`;
      $('m-title').textContent = p.title || 'Screen monitoring notice';
      $('m-body').className = 'm-body';
      $('m-body').innerHTML = `<p>Your workspace uses screenshots while you track time (policy ${esc(p.version)}):</p><ul>${p.points.map(x => `<li>${esc(x)}</li>`).join('')}</ul>`;
      $('m-actions').innerHTML = '<button class="btn ghost" data-consent-later>Not now</button><button class="btn primary" data-consent-accept>I accept</button>'; }
    if (kind === 'connect') {
      const c = ui.connect;
      $('m-art').innerHTML = `<div class="bubble">${icon('shield')}</div>`;
      $('m-title').textContent = c.switching ? 'Switch workspace?' : 'Connect this computer?';
      $('m-body').className = 'm-body center';
      $('m-body').innerHTML = `<p>Connect to <b>${esc(c.host)}</b> as the person signed in on that website?</p>`
        + (c.switching ? `<p>You are signed in to <b>${esc(c.current)}</b>. Tracking there is paused and this computer is signed out of it first.</p>` : '')
        + '<p class="note">Only continue if you just clicked Connect the desktop app on that website.</p>';
      $('m-actions').innerHTML = `<button class="btn ghost" data-cn="decline">Cancel</button><button class="btn primary" data-cn="confirm">${c.switching ? 'Switch' : 'Connect'}</button>`; }
    if (kind === 'update') {
      const up = ui.update;
      $('m-art').innerHTML = `<div class="bubble">${icon('download')}</div>`;
      $('m-title').textContent = `Niyanta Tracker ${up.latest} is available`;
      $('m-body').className = 'm-body center';
      const notes = up.notes && up.notes.length ? `<ul>${up.notes.map(n => `<li>${esc(n)}</li>`).join('')}</ul>` : '';
      const how = up.mode === 'portable' ? 'This is the portable version: Download opens your workspace page with the new zip.' : up.mode === 'msi' ? 'Update now downloads the new MSI installer and opens it, then the app closes so it can be replaced. Your tracking continues where you left off.'
        : up.auto ? 'Update now downloads and installs it, then the app restarts by itself. Your tracking continues where you left off.' : 'Download the new version: the app saves the installer and opens it.';
      $('m-body').innerHTML = `${notes}<p>${how}</p><p class="note">You have version ${esc(up.current)}.</p>`;
      $('m-actions').innerHTML = `<button class="btn ghost" data-prompt-later>Later</button><button class="btn primary" data-prompt-update>${up.auto ? 'Update now' : 'Download'}</button>`; }
    setTimeout(() => { const b = $('m-actions').querySelector('.primary'); if (b) b.focus({ preventScroll: true }); $('m-body').scrollTop = 0; }, 0); }

  function renderSync(fresh) {
    const q = ui.quitSync;
    if (fresh) {
      $('m-art').innerHTML = `<div class="bubble mint spin">${icon('sync')}</div>`;
      $('m-title').textContent = 'Syncing your data';
      $('m-body').className = 'm-body center';
      $('m-body').innerHTML = '<p><b>Syncing your data to the server. The app will close by itself when done.</b></p><div class="pbar" role="progressbar" aria-label="Sync progress" aria-valuemin="0" aria-valuemax="100"><span id="sync-bar"></span></div><p id="sync-line" class="note" role="status" aria-live="polite"></p><p class="note">Quit anyway keeps what is left on this computer; it is sent the next time you open Niyanta Tracker.</p>';
      $('m-actions').innerHTML = '<button class="btn ghost" data-quit-anyway>Quit anyway</button>';
      setTimeout(() => { const b = $('m-actions').querySelector('button'); if (b) b.focus(); }, 0); }
    syncProgress(); }

  function syncProgress() {
    const q = ui && ui.quitSync;
    if (!q || !$('sync-bar')) return;
    const total = Math.max(1, +q.total || 1), sent = Math.max(0, total - (+q.left || 0));
    const pc = Math.round(100 * sent / total);
    $('sync-bar').style.width = Math.max(4, pc) + '%';
    $('sync-bar').parentElement.setAttribute('aria-valuenow', String(pc));
    const left = Math.max(0, Math.ceil((+q.until - Date.now()) / 1000));
    $('sync-line').textContent = `${sent} of ${total} sent` + (q.offline ? '. No connection, trying again.' : '.') + ` Closes in ${left} s at the latest.`; }

  /* ---------- live clock ---------- */

  /* Only the texts that changed are written back to the DOM (no layout work when the second did not change a value). */
  const shown = new Map();
  const setText = (id, v) => { if (shown.get(id) !== v) { shown.set(id, v); $(id).textContent = v; } };
  const setHtml = (id, v) => { if (shown.get('#' + id) !== v) { shown.set('#' + id, v); $(id).innerHTML = v; } };

  function tick() {
    if (!ui || ui.screen !== 'tracker' || !ui.state) return;
    const st = ui.state;
    const cur = S.current(ui);
    const live = cur.ticking ? Math.max(0, (Date.now() - ui.at) / 1000) : 0;
    const kind = ui.offline && st.state === 'tracking' ? 'offline' : cur.kind;
    if ($('hero').dataset.kind !== kind) $('hero').dataset.kind = kind;
    /* tracker off: the counter shows today's tracked time, frozen and dimmed; the "Today" line would only repeat it */
    const frozen = cur.ticking ? '0' : '1';
    if ($('hero').dataset.frozen !== frozen) { $('hero').dataset.frozen = frozen; $('day-line').classList.toggle('hide', !cur.ticking); }
    setText('chip-label', cur.label);
    setText('clock', hms(cur.seconds));
    const aria = cur.ticking ? `${cur.label}: ${hm(cur.seconds)}` : `${cur.label}. Tracked today: ${hm(cur.seconds)}`;
    if (shown.get('clock-aria') !== aria) { shown.set('clock-aria', aria); $('clock').setAttribute('aria-label', aria); }
    setText('day-total', hms(cur.total));
    const r = ui.remote ? null : st.running;
    const proj = r && ui.projectsEnabled ? (r.project || 'No project') + (r.task ? ' · ' + r.task : '') : '';
    setText('hero-proj', proj); if ($('hero-proj').title !== proj) $('hero-proj').title = proj;
    /* nothing under the divider (tracker off, no project): no empty strip */
    const foot = cur.ticking || proj ? '1' : '0';
    if (shown.get('hero-foot') !== foot) { shown.set('hero-foot', foot); document.querySelector('.hero-foot').classList.toggle('hide', foot === '0'); }
    /* the status dot beats with the clock: dimmed every other second while time counts */
    const beat = cur.ticking && (kind === 'tracking' || kind === 'meeting') && Math.floor(Date.now() / 1000) % 2 ? '1' : '0';
    if ($('hero').dataset.beat !== beat) $('hero').dataset.beat = beat;
    const since = cur.since ? `<b>${esc(time(cur.since))}</b>` : '';
    const pomo = ui.pomodoro && ui.pomodoro.breakUntil && st.state === 'paused' ? ui.pomodoro : null;
    setHtml('caption', {
      tracking: since ? `Current session since ${since}` : 'Current session',
      idle: ui.idleSince ? `Idle since <b>${esc(time(ui.idleSince))}</b>. The timer keeps running.` : 'Idle. The timer keeps running.',
      meeting: `Meeting mode, ends in <b>${mmss(cur.meetingLeft || 0)}</b>`,
      paused: pomo ? `On a break, <b>${mmss(pomo.breakUntil - Date.now())}</b> left. Not counting.` : (since ? `Paused since ${since}. Not counting.` : 'Paused. Not counting.'),
      stopped: 'Not tracking, not counting. Press Resume.',
      remote: 'Not tracking on this computer.',
      ended: 'Not tracking. Press Start to track again.',
      not_started: 'Press Start when you begin working.' }[cur.kind] || '');
    if (ui.meeting) setText('meet-left', mmss(cur.meetingLeft || 0));
    document.querySelectorAll('[data-countdown]').forEach(el => { const v = mmss(+el.dataset.countdown - Date.now()); if (el.textContent !== v) el.textContent = v; });
    const t = st.totals || {};
    setText('t-total', hm(cur.total));
    setText('t-active', hm(ui.remote ? Math.min(+t.active || 0, cur.total) : (+t.active || 0) + (ui.idle ? 0 : live)));
    setText('t-idle', hm((+t.idle || 0) + (ui.idle ? live : 0)));
    const act = Number.isFinite(t.activity) ? t.activity : (Number.isFinite(ui.dayActivity) ? ui.dayActivity : null);
    setText('t-act', act === null ? '-' : act + '%');
    const bar = (act || 0) + '%';
    if (shown.get('t-act-bar') !== bar) { shown.set('t-act-bar', bar); $('t-act-bar').style.width = bar; }
    if (ui.quitSync) syncProgress(); }
  /* the clock runs only while the window is visible (hidden in the tray nothing is painted); it catches up on show */
  let ticker = null;
  function startTicker() { if (!ticker) ticker = setInterval(tick, 1000); tick(); }
  function stopTicker() { clearInterval(ticker); ticker = null; }
  document.addEventListener('visibilitychange', () => { if (document.hidden) stopTicker(); else startTicker(); });
  if (!document.hidden) startTicker();

  /* ---------- events ---------- */

  $('si-form').addEventListener('submit', async e => {
    e.preventDefault();
    const url = $('si-url').value.trim(), email = $('si-email').value.trim(), password = $('si-pass').value;
    if (!url || !email || !password) { if (!url) { wsOpen = true; renderSignin(); } signinNote('si-error', 'si-error-text', 'password', { text: 'Enter your workspace address, email and password.', kind: 'error' }); return; }
    const r = await T.signIn({ url, email, password });
    if (r && r.ok) $('si-pass').value = ''; });

  $('si-browser').addEventListener('click', () => {
    const url = $('si-url').value.trim() || ui.login.url;
    if (!url) { wsOpen = true; renderSignin(); $('si-url').focus(); signinNote('si-cn-msg', 'si-cn-text', 'signin', { text: 'Enter your workspace address first.', kind: 'error' }); return; }
    T.connect('browser', url); });
  $('si-url').addEventListener('keydown', e => { if (e.key === 'Enter' && !pwOpen) { e.preventDefault(); $('si-browser').click(); } });
  $('si-cancel').addEventListener('click', () => T.connect('cancel'));
  $('si-retry').addEventListener('click', () => T.connect('retry', $('si-url').value.trim()));
  $('si-change').addEventListener('click', () => { wsOpen = true; renderSignin(); $('si-url').focus(); $('si-url').select(); });
  $('si-pw-toggle').addEventListener('click', () => { pwOpen = !pwOpen; renderSignin(); if (pwOpen) $(!$('si-url').value ? 'si-url' : !$('si-email').value ? 'si-email' : 'si-pass').focus(); });

  ['project', 'task'].forEach(k => {
    $(k).addEventListener('click', () => { if (pickOpen === k) closePick(true); else openPick(k); });
    $(k).addEventListener('keydown', e => { if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); openPick(k); } }); });
  $('picker-q').addEventListener('input', () => drawPick());
  $('picker-q').addEventListener('keydown', e => {
    const n = document.querySelectorAll('#picker-list [role=option]').length;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); if (n) markPick((pickAt + (e.key === 'ArrowDown' ? 1 : -1) + n) % n); }
    else if (e.key === 'Enter') { e.preventDefault(); const el = $('pick-' + pickAt); if (el) choosePick(el.dataset.id); }
    else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closePick(true); }
    else if (e.key === 'Tab') closePick(true); });
  /* mousedown keeps the focus in the search box */
  $('picker-list').addEventListener('mousedown', e => e.preventDefault());
  $('picker-list').addEventListener('click', e => { const el = e.target.closest('[role=option]'); if (el) choosePick(el.dataset.id); });
  document.addEventListener('pointerdown', e => { if (pickOpen && !e.target.closest('#picker,#' + pickOpen)) closePick(); });
  document.querySelectorAll('.screen').forEach(el => el.addEventListener('scroll', () => closePick()));
  window.addEventListener('resize', () => closePick());
  /* Start / Resume while tracking runs on another computer (known, or the server says so): ask, then move it here */
  const askRemote = (kind, r) => { remoteAsk = { kind, device: (r && r.device) || (ui.remote && ui.remote.device) || null }; renderModal(); };
  const started = p => Promise.resolve(p).then(r => { if (r && r.remote) askRemote('takeover', r.remote); });
  $('btn-start').addEventListener('click', () => { if (ui && ui.remote) askRemote('takeover'); else started(T.startDay(currentSel())); });
  $('btn-pause').addEventListener('click', () => T.pause());
  $('btn-resume').addEventListener('click', () => started(T.resume(currentSel())));
  $('meet-on').addEventListener('change', async e => {
    meetBusy = true; e.target.disabled = true;
    try { await T.setMeeting(e.target.checked); } finally { meetBusy = false; e.target.disabled = false; } });
  /* settings sheet: focus moves into it, Tab stays inside, Escape or the backdrop closes it and focus goes back */
  const focusables = root => [...root.querySelectorAll('button,input,select,[href]')].filter(el => !el.disabled && el.offsetParent !== null);
  function trap(root, e) {
    if (e.key !== 'Tab') return;
    const f = focusables(root); if (!f.length) return;
    const first = f[0], last = f[f.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); } }
  function openSheet() { sheetReturn = document.activeElement; pomoDirty = false; pomoMsg = ''; $('sheet').classList.remove('hide'); cover(); renderSheet(); renderPomodoroForm(true); $('sheet').querySelector('.sheet-card').focus(); }
  function closeSheet() {
    if ($('sheet').classList.contains('hide')) return;
    /* minutes typed but not saved yet (the short pause after typing had not passed): saved now, when valid */
    if (pomoDirty && pomoState()) savePomodoro();
    $('sheet').classList.add('hide'); cover(); pomoDirty = false;
    if (sheetReturn && document.contains(sheetReturn)) sheetReturn.focus(); else $('open-settings').focus(); }
  $('open-settings').addEventListener('click', openSheet);
  $('close-settings').addEventListener('click', closeSheet);
  $('sheet').addEventListener('click', e => { if (e.target.id === 'sheet') closeSheet(); });
  $('sheet').addEventListener('keydown', e => trap($('sheet'), e));
  $('modal').addEventListener('keydown', e => trap($('modal'), e));
  $('p-launch').addEventListener('change', e => T.setPref('launchAtLogin', e.target.checked));
  $('p-notify').addEventListener('change', e => T.setPref('notify', e.target.checked));
  $('p-tone').addEventListener('change', e => { T.setPref('tone', e.target.checked); if (e.target.checked) chime(); });
  $('pomo-on').addEventListener('change', () => savePomodoro());
  for (const id of ['pomo-work', 'pomo-brk']) {
    $(id).addEventListener('input', () => { pomoDirty = true; pomoMsg = ''; clearTimeout(pomoTimer); if (pomoState()) pomoTimer = setTimeout(savePomodoro, 700); });
    $(id).addEventListener('change', () => { if (pomoDirty && pomoState()) savePomodoro(); }); }
  $('pomo-form').addEventListener('submit', e => { e.preventDefault(); if (pomoState()) savePomodoro(); });
  $('p-check').addEventListener('click', () => T.checkUpdates());
  $('p-download').addEventListener('click', () => { const up = ui && ui.update; closeSheet(); if (up && up.auto && up.status !== 'error') T.installUpdate(); else T.downloadInstaller(); });
  $('p-perm').addEventListener('click', () => T.open('permissions'));
  $('p-shots').addEventListener('click', () => T.open('screenshots'));
  $('p-logs').addEventListener('click', () => T.open('logs'));
  $('p-signout').addEventListener('click', () => { closeSheet(); if (ui.offline && ui.pending) { signoutAsk = true; renderModal(); } else T.signOut(); });
  $('p-uninstall').addEventListener('click', () => { closeSheet(); uninstallAsk = true; renderModal(); });
  $('open-web').addEventListener('click', () => T.open('time'));
  document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    if (modalKind === 'note') { noteOpen = null; renderModal(); return; }
    if (modalKind === 'update') { laterPrompt(); return; }
    if (modalKind === 'connect') { T.connect('decline'); return; }
    if (modalKind === 'uninstall-ask') { uninstallAsk = false; renderModal(); return; }
    if (modalKind === 'signout') { signoutAsk = false; renderModal(); return; }
    if (modalKind === 'remote') { remoteAsk = null; renderModal(); return; }
    closeSheet(); });

  /** The answer to the monitoring notice did not reach the workspace: said in the window that is open. */
  function consentFailed(text) {
    if (modalKind !== 'consent') return;
    let el = $('m-err'); if (!el) { el = document.createElement('div'); el.id = 'm-err'; el.className = 'alert error'; el.setAttribute('role', 'alert'); $('m-body').append(el); }
    el.innerHTML = `${icon('error', 'sm')}<span class="grow">${esc(N.describe(text, 'error').title)}. Not saved, please try again.</span>`; el.scrollIntoView({ block: 'nearest' }); }

  function laterPrompt() { const v = ui.update && ui.update.latest; promptLater = v || ''; T.updatePrompted(v); renderModal(); }

  document.addEventListener('click', e => {
    const t = e.target.closest('button');
    if (!t) return;
    if (t.dataset.close) { if (t.dataset.close === 'notice' && ui.notice) noticeShown = ui.notice.id; t.closest('.alert,.upd').classList.add('hide'); T.dismiss(t.dataset.close); }
    if (t.dataset.more) { noteOpen = notes[t.dataset.more] || null; renderModal(); }
    if ('noteOk' in t.dataset) { noteOpen = null; renderModal(); }
    if (t.dataset.meetingOn) { noticeShown = +t.dataset.meetingOn; t.disabled = true; T.setMeeting(true); renderBanners(ui.state || {}); }
    if (t.dataset.open) T.open(t.dataset.open);
    if ('installUpdate' in t.dataset) { t.disabled = true; T.installUpdate(); }
    if ('downloadInstaller' in t.dataset) { t.disabled = true; T.downloadInstaller(); }
    if ('installer' in t.dataset) T.openInstaller();
    if ('restartApp' in t.dataset) { t.disabled = true; T.restartApp(); }
    if (t.dataset.copyText) { T.copy(t.dataset.copyText); t.textContent = 'Copied'; }
    if ('resume' in t.dataset) started(T.resume(currentSel()));
    if ('takeover' in t.dataset) { t.disabled = true; T.takeOver().then(r => { if (!r || !r.ok) t.disabled = false; }); }
    if ('remotePause' in t.dataset) askRemote('pause');
    if (t.dataset.remoteAsk) { const a = remoteAsk; remoteAsk = null; renderModal(); if (a && t.dataset.remoteAsk === 'ok') { if (a.kind === 'pause') T.pauseRemote(); else T.takeOver(); } }
    if (t.dataset.pomo === 'break') { t.disabled = true; T.takeBreak(); }
    if (t.dataset.pomo === 'snooze') T.snoozeBreak();
    if (t.dataset.pomo === 'dismiss') T.dismissBreakOver();
    if ('consent' in t.dataset) { consentLater = false; modalKind = 'consent'; modalKey = ''; renderModal(); }
    if ('consentLater' in t.dataset) { consentLater = true; modalKind = null; renderModal(); renderBanners(ui.state || {}); }
    if ('consentAccept' in t.dataset) { t.disabled = true; T.acceptConsent().then(r => { if (r && r.ok) return; t.disabled = false; consentFailed((r && r.error) || 'It could not be saved. Please try again.'); }); }
    if (t.dataset.signout) { signoutAsk = false; renderModal(); if (t.dataset.signout === 'ok') T.signOut(); }
    if ('promptLater' in t.dataset) laterPrompt();
    if ('promptUpdate' in t.dataset) { const up = ui.update; promptLater = up.latest; T.updatePrompted(up.latest); if (up.auto) T.installUpdate(); else T.downloadInstaller(); renderModal(); }
    if (t.dataset.cn) { t.disabled = true; T.connect(t.dataset.cn); }
    if (t.dataset.uninstall === 'cancel') { uninstallAsk = false; renderModal(); }
    if (t.dataset.uninstall === 'confirm') { uninstallAsk = false; t.disabled = true; T.uninstall().then(r => { if (r && !r.ok) render(Object.assign({}, ui, { uninstall: { step: null, error: r.error || 'Uninstall did not start.' } })); }); }
    if (t.dataset.uninstall === 'ok') { ui.uninstall = null; T.uninstallDismiss().then(() => T.getState()).then(render); renderModal(); }
    if ('quitAnyway' in t.dataset) { t.disabled = true; t.textContent = 'Closing...'; T.quitAnyway(); } });

  /* "Message alert tone": a short two-note chime (Web Audio, no sound file) */
  let audio = null;
  function chime() {
    try {
      audio = audio || new AudioContext();
      if (audio.state === 'suspended') audio.resume();
      const t0 = audio.currentTime + 0.02;
      [[880, 0], [1318.5, 0.13]].forEach(([f, at]) => {
        const o = audio.createOscillator(), g = audio.createGain();
        o.type = 'sine'; o.frequency.value = f;
        g.gain.setValueAtTime(0.0001, t0 + at); g.gain.exponentialRampToValueAtTime(0.12, t0 + at + 0.015); g.gain.exponentialRampToValueAtTime(0.0001, t0 + at + 0.24);
        o.connect(g).connect(audio.destination); o.start(t0 + at); o.stop(t0 + at + 0.26); }); }
    catch (e) { /* no audio device */ } }
  if (T.onTone) T.onTone(chime);

  T.onState(render);
  T.getState().then(render);
})();
