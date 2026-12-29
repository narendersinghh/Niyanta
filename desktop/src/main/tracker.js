'use strict';
/*
 * Niyanta Tracker state machine. The server is the source of truth (modules/Attendance/Services/Tracker.php); the app keeps
 * an optimistic local projection so the UI reacts instantly and keeps working offline:
 *   not_started --start--> tracking --pause--> paused --resume--> tracking   (switch: tracking -> tracking, no gap)
 * There is no "end day": the day ends at midnight (workspace time zone). A running entry is closed at 00:00 and tracking
 * continues in the new day on the same project/task; a paused day simply ends and the next Start begins the new day.
 * Activity (activity.js + meter.js): the system idle time is read every second (whether there was keyboard or mouse input,
 * nothing is counted); tracked seconds are grouped in 12-second blocks, a block is active when it had input (rules and
 * constants in meter.js: grace, bridging a short pause, locked screen inactive, the block after waking ignored). Seconds are summed per slot (the screenshot interval, aligned to the
 * workspace's midnight): activity % = active / tracked seconds of the slot (paused time excluded); each slot is reported to
 * /api/agent/activity and the screenshot taken at its end carries that %.
 * Idle: after idle_minutes without input the person is idle from the last input; the timer keeps running and the span is saved
 * as idle time automatically (heartbeat idle_seconds + idle_spans). Idle up to idle_auto_pause_minutes (from the last input)
 * pauses tracking at last input + that maximum; on return a short message offers Resume. Nothing is ever asked.
 * Meeting mode (setMeeting): time is tracked as usual (screenshots as configured) but idle detection is off and the slots it
 * mostly covers are sent with meeting: 1, so the server keeps their activity without counting it in any average. It turns
 * off by itself after 30 minutes (MEETING_MS; the notice offers Turn back on), on Pause, or when switched off.
 * Pomodoro (pomodoro.js, optional, local only): after N minutes tracked without a break a reminder offers a break (pause +
 * countdown, "Break over" offers Resume) or a 10-minute snooze.
 * Heartbeats (at most every 60 s) keep the running entry alive on the server; the local session (tracking or not, last alive
 * time, the open slot) is saved every 15 s so a crash or power cut is recovered on the next start (see recover()).
 * Clock: everything is timed on this computer's clock and sent on the server's (srv(), api.js clockSkew), so a computer whose
 * clock is minutes off neither starts entries early nor sends heartbeats the server takes for old ones; the day changes at
 * the workspace's midnight. A clock that is set back while the app runs moves every pending time with it (clockBack()).
 * Two computers, one login: only the device that started (resumed, took over) tracking tracks; the server says so in every
 * state answer (running.here; older servers do not send it and nothing changes). On the other computer the state is 'remote': no timer, no activity sampling,
 * heartbeats, screenshots, idle auto-pause or meeting mode; a notice "Tracking on <device>" offers "Track on this computer
 * instead" (takeover()) and Pause (pauseRemote(), pauses the person wherever it runs). Start there asks first (renderer).
 * The computer that was tracking stops locally as soon as an answer says the entry moved (movedAway()).
 */
const os = require('os');
const path = require('path');
const { EventEmitter } = require('events');
const { app, net } = require('electron');
const { Api, ApiError, lastNetText, takeNetFailures } = require('./api');
const { Queue, TRACKING } = require('./queue');
const store = require('./store');
/* loaded on first use (the first screenshot, the first update check): not needed to show the window */
const lazy = name => { let m = null; const f = () => (m = m || require(name)); f.loaded = () => !!m; return f; };
const capture = lazy('./capture'), toast = lazy('./toast');
const { Updater } = require('./updater');
const { cmpVersion, macAppPath } = require('./selfupdate');
const { Activity } = require('./activity');
const meter = require('./meter');
const { Pomodoro } = require('./pomodoro');
const errors = require('./errors');
const permfix = require('./permfix');
const { MEETING_MS } = require('../shared/status');

const same = (a, b) => (a.project_id || null) === (b.project_id || null) && (a.task_id || null) === (b.task_id || null);
const ACTIONS = { start: 'day/start', pause: 'pause', resume: 'resume', switch: 'switch' };
const SAVE_MS = 15000;
/* update checks: shortly after start, then every 5 hours; after waking or unlocking at most once per 15 minutes */
const UPDATE_EVERY_MS = 5 * 60 * 60000;
const UPDATE_FIRST_MS = 8000;
const UPDATE_WAKE_GAP_MS = 15 * 60000;
const UPDATE_RETRY_MS = 30 * 60000;
const STATE_EVERY_MS = 60000;
const STATE_FULL_MS = 5 * 60000;
const STATE_OFFLINE_MAX_MS = 5 * 60000;
const BOOT_EVERY_MS = 15 * 60000;
const QUIT_SYNC_MS = 60000;
const SIGNOUT_SYNC_MS = 8000;
const BEAT_WAIT_MS = 3000;
/** 403 from the agent API: time tracking is off for the workspace, or the person's role may not track. */
const noAccess = e => !!e && e.status === 403 && ['disabled', 'forbidden'].includes(e.code);
const iso = ms => new Date(ms).toISOString();
/* Intl formatters are costly to build; one per time zone is kept (the tracker asks every second). */
const fmtCache = new Map();
function fmt(kind, tz) {
  const k = kind + '|' + (tz || '');
  let f = fmtCache.get(k);
  if (!f) { f = kind === 'day' ? new Intl.DateTimeFormat('en-CA', { timeZone: tz || undefined, year: 'numeric', month: '2-digit', day: '2-digit' }) : new Intl.DateTimeFormat('en-GB', { timeZone: tz || undefined, hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' }); fmtCache.set(k, f); }
  return f; }
/* 12-hour clock unless the workspace chose 24-hour (boot.workspace.clock, from Settings › General › Time format) */
let clock24 = false;
const clock = ms => new Date(ms).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', hour12: !clock24 });

class Tracker extends EventEmitter {
  constructor(report) {
    super();
    this.report = report;
    this.api = new Api();
    this.queue = new Queue(this.api);
    this.boot = null;          /* bootstrap payload: user, workspace, settings, projects, consent, policy */
    this.snap = null;          /* last server state */
    this.snapAt = 0;           /* Date.now() the snap is valid for */
    this.offline = false;
    this.busy = false;
    this.error = null;
    this.notice = null;
    this.idleFrom = 0;         /* ms of the last input while an idle span is open, else 0 */
    this.lockedSince = 0;      /* ms the screen was locked (counts as no input) */
    this.spans = [];           /* closed idle spans [{from, to}] (ISO) for the next heartbeat */
    this.idlePause = null;     /* {at, minutes, back}: tracking was paused automatically after the maximum idle time */
    this.activity = new Activity(errors.log);
    this.pomo = new Pomodoro(store.get('pomodoro'));
    this.pomo.on('due', m => { errors.log(`pomodoro: break reminder (${m} min)`); this.emit('pomodoro', 'due', m); this.changed(); });
    this.pomo.on('over', m => { if (this.state === 'tracking') return; this.emit('pomodoro', 'over', m); this.changed(); });
    this.slot = null;          /* meter.slot(): {start, len, tracked, active, meet, ...block state}: the open activity slot */
    this.away = false;         /* screen locked or the system suspended (power events): activity blocks are inactive */
    this.lastSlot = null;
    this.beatSlots = [];       /* closed activity slots waiting for the next heartbeat (servers with settings.heartbeat_slots) */
    this.activityApi = true;   /* false when the server has no /api/agent/activity (older workspace) */
    this.trackingSince = 0;
    this.hb = { a: 0, i: 0 };
    this.lastTick = Date.now();
    this.nextHeartbeat = 0;
    this.savedAt = 0;
    this.day = null;
    this.update = null;
    this.updater = new Updater(report);
    this.updater.on('change', () => this.changed());
    this.updater.on('available', v => this.emit('update-available', v));
    this.updater.on('restart', () => this.emit('update-restart'));
    this.updater.on('download-page', () => this.emit('download-page'));
    this.autoPaused = false;
    /* tracking actions sent straight to the server (not through the queue) and when the last one started: a state answer to
       a request sent before it (heartbeat, GET /state, bootstrap) is out of date and must not undo it (fresh()) */
    this.inflight = 0; this.actionSeq = 0;
    this.permission = process.platform === 'darwin' ? capture().screenPermission() : 'granted';
    /* macOS: Screen Recording is reset once per version after an update that changed the app's code identity (ad-hoc
       builds) or a capture failing while "granted" (permfix.js); builds signed with the project's own certificate keep it */
    this.permFix = permfix.create({ platform: process.platform, packaged: app.isPackaged, version: app.getVersion(), store, reset: () => capture().resetPermission(), log: errors.log });
    if (process.platform === 'darwin' && app.isPackaged) capture().codeIdentity().then(dr => { errors.log(`code identity: ${dr || 'unknown'}`); this.permFix.atStart(dr); }, () => this.permFix.atStart(null));
    else this.permFix.atStart(null);
    this.loops = [];
    this.lastCaptureError = 0;
    this.selection = { project_id: null, task_id: null };
    this.meeting = null;       /* {since, until} (ms) while meeting mode is on */
    this.idleFloor = 0;        /* ms: idle never starts before this (the end of the last meeting) */
    this.quitSync = null;      /* {total, left, startedAt, until, shown}: sending the offline queue before quitting */
    this.dismissed = { offline: false, permission: false, consent: false };  /* banners closed with their x (this run) */
    this.queue.on('change', () => this.changed());
    this.queue.on('online', on => { if (this.offline === !on) return; this.offline = !on; this.changed(); if (on) this.refreshState(); });
    this.netUp = true;         /* the computer has a network connection (net.isOnline(), polled every tick) */
    this.snapCap = 0;          /* a snapshot restored from the cache counts on locally at most up to this time (ms) */
    this.queue.on('unauthorized', () => this.signedOutRemotely());
    this.queue.on('done', (job, res) => { if (this.signedIn && (job.type === 'action' || job.type === 'heartbeat' || job.type === 'idle') && res && res.state && !this.inflight && !this.queue.jobs.some(j => j.type === 'action')) { this.setSnap(res.state); this.reconcile(); } });
    this.queue.on('rejected', (job, err) => this.onRejected(job, err));
    /* only a server that keeps failing is worth a report: no network or a timeout just waits (the data stays queued on disk) */
    this.queue.on('stuck', (job, err) => { if (err.status >= 500 && ![502, 503, 504].includes(err.status)) this.report('queue', err, { job: job.type, path: job.path, tries: job.tries, status: err.status }, 'warning'); });
    this.queue.on('dropped', (job, why) => this.report('queue', new Error(`Queued ${job.type} dropped (${why})`), { path: job.path }, 'warning')); }

  /* ---------- session ---------- */

  /** A request got an HTTP answer (any status): the connection works, so not offline, and the queue is sent now. */
  reached() {
    this.queue.nudge(); if (this.offline) { this.offline = false; this.changed(); }
    /* the exact network errors seen while the workspace could not be reached go to its error log (Audit log › Error logs) */
    for (const f of takeNetFailures()) errors.report('network', new Error(f.message), { code: f.code, first: f.first, last: f.last, times: f.count, guest: !this.signedIn }, 'warning'); }
  /** Result of a request that failed: offline only when no HTTP answer came back (a 503 or 500 is the server, not the network). */
  failed(e) { if (e && e.offline) { if (!this.offline) { this.offline = true; this.changed(); } } else this.reached(); }

  get signedIn() { return !!(this.boot && this.api.token); }
  get settings() { return (this.boot && this.boot.settings) || {}; }
  get staleMs() { return Math.max(5, this.settings.stale_minutes || 10) * 60000; }
  get beatMs() { return Math.min(60, Math.max(15, this.settings.heartbeat_seconds || 60)) * 1000; }
  idleThreshold() { return Math.max(1, +this.settings.idle_minutes || 5) * 60; }
  /** Seconds from the last input until tracking pauses by itself (always more than the idle threshold). */
  maxIdle() { return Math.max(this.idleThreshold() + 60, Math.min(240, +this.settings.idle_auto_pause_minutes || 15) * 60); }
  slotLen() { return Math.max(10, Math.min(3600, +this.settings.screenshot_interval_seconds || 180)); }
  /** Start (ms) of the activity slot containing `ms`: slots of slotLen() seconds counted from the workspace's midnight. */
  slotStart(ms) { const sec = ms - ms % 1000; return sec - (this.secondsIntoDay(sec) % this.slotLen()) * 1000; }

  async restore() {
    const url = store.get('workspaceUrl'); const token = store.getToken();
    if (!url || !token) { this.changed(); return false; }
    if (this._session === undefined) this._session = store.get('session') || null; /* read before anything overwrites it */
    this.api.configure(url, token);
    try { this.applyBoot(await this.api.get('bootstrap')); }
    catch (e) {
      /* signed out only when the token is dead (401: revoked, expired, account deactivated) or access is gone for good
         (403 disabled / forbidden); never because of the website session, a proxy page or a server error */
      if (e.status === 401 || (e.status === 403 && ['disabled', 'forbidden'].includes(e.code))) { this.signOutLocal(e.message); return false; }
      const cached = store.get('bootCache');
      if (!cached) { this.error = e.message; this.offline = !!e.offline; this.changed(); clearTimeout(this._restoreRetry); this._restoreRetry = setTimeout(() => { if (!this.signedIn) this.restore(); }, 15000); return false; }
      this.offline = !!e.offline;
      const own = this.ownState(cached.user, +cached.savedAt || Date.parse((cached.state && cached.state.server_time) || '') || 0);
      this.applyBoot(own ? Object.assign({}, cached, { state: own.snap }) : cached, own ? own.at : true); }
    const live = !this.offline;
    this.start();
    /* started from the cache: a full refresh soon after the connection is back */
    if (!live) this.nextBoot = Date.now() + STATE_EVERY_MS;
    this.recover(this._session);
    this._session = null;
    this.afterUpdateRestart();
    return true; }

  /** What this app last showed (saved with the session) when it is this person's and newer than `after` (ms), else null. */
  ownState(user, after = 0) {
    const s = this._session;
    return s && s.snap && user && s.user === user.id && +s.snapAt > 0 && (+s.aliveAt || 0) >= after ? { snap: s.snap, at: +s.snapAt } : null; }

  async signIn({ url, email, password }) {
    this.busy = true; this.error = null; this.changed();
    try {
      this.api.configure(url, null);
      const res = await this.api.post('login', { email, password, device_name: (os.hostname() || 'Computer').slice(0, 90), os: osLabel(), app_version: app.getVersion() }, { auth: false });
      this.adopt(this.api.base, res, email);
      return { ok: true }; }
    catch (e) {
      this.error = e.message;
      if (e.status >= 500) this.report('signin', e, { status: e.status }, 'warning'); /* wrong credentials, no network or a timeout: shown to the person, not an app error */
      return { ok: false, error: e.message }; }
    finally { this.busy = false; this.changed(); } }

  /** The answer of /login or /connect (token + bootstrap): keep the token in the keychain, the workspace, start tracking. */
  adopt(base, res, email) {
    if (!validLogin(res)) throw new ApiError('Unexpected answer from the server.', 0, { code: 'not_json' });
    store.set('workspaceUrl', base); store.set('email', email || res.user.email || ''); store.setToken(res.token); store.set('session', undefined);
    this.api.configure(base, res.token);
    this.queue.clear(); this.queue.resume();
    this.applyBoot(res);
    this.start();
    this.emit('signed-in'); }

  /**
   * "Sign in with your browser": trade a one-time code (and the PKCE verifier when the app started it) at POST
   * <ws>/api/agent/connect, on a separate client (the current session is untouched until it worked). The answer is the
   * login answer. Signed in to another workspace: that one is signed out first (tracking paused, token revoked).
   * A failure never signs anyone out; it returns {ok: false, error, code}.
   */
  async connect(ws, body) {
    this.busy = true; this.error = null; this.changed();
    try {
      const api = new Api(); api.configure(ws, null);
      const res = await api.post('connect', Object.assign({ device_os: osLabel(), app_version: app.getVersion() }, body), { auth: false, timeout: 30000 });
      if (!validLogin(res)) throw new ApiError('Unexpected answer from the server.', 0, { code: 'not_json' });
      if (this.signedIn) await this.signOut();
      this.adopt(api.base, res, res.user.email);
      return { ok: true, user: { name: String(res.user.name || ''), email: String(res.user.email || '') } }; }
    catch (e) {
      if (!(e.status && e.status < 500) && e.body && e.body.code !== 'input') this.report('connect', e, { status: e.status });
      return { ok: false, error: e.message, code: (e.body && typeof e.body.code === 'string' && e.body.code.slice(0, 40)) || null, status: e.status }; }
    finally { this.busy = false; this.changed(); } }

  /**
   * Sign out: tracking is paused first and the pause is sent before anything is cleared (signOutLocal empties the queue, so a
   * queued pause would be lost); the logout carries its time too, so the server stops this device's entry even when the
   * pause could not be sent. Offline: the server stops the entry at its last heartbeat (the app is gone).
   */
  async signOut() {
    this.closeSlot(false);
    if (this.state === 'tracking') await this.action('pause', {}, { quiet: true, durable: 8000 });
    else this.flushHeartbeat(Date.now(), true);
    /* everything else that still waits (heartbeats, activity, screenshots) goes out before the queue is emptied */
    if (this.queue.size && !this.offline) await this.queue.flush(SIGNOUT_SYNC_MS);
    try { await this.api.post('logout', { at: this.srv() }, { timeout: 5000 }); } catch (e) { /* token is dropped locally anyway */ }
    this.signOutLocal(null); }

  signOutLocal(message) {
    this.stop();
    store.setToken(null); store.set('bootCache', undefined); store.set('session', undefined); store.set('updateRestart', undefined);
    this.queue.clear();
    store.resetQueueKey();
    this.activity.stop();
    this.boot = null; this.snap = null; this.idlePause = null; this.spans = []; this.beatSlots = []; this.idleFrom = 0; this.slot = null; this.lastSlot = null; this.meeting = null;
    /* nothing of this person's day carries over to the next sign-in (preferences stay: they belong to this computer) */
    this.dayAct = null; this.autoPaused = false; this.localTracking = false; this.hb = { a: 0, i: 0 }; this.update = null;
    clearTimeout(this._autoResume); clearTimeout(this._wakeCheck); this.dismissed = { offline: false, permission: false, consent: false };
    this.pomo.resumed(); this.selection = { project_id: null, task_id: null };
    this.api.configure(store.get('workspaceUrl'), null);
    this.updater.configure(null, null);
    this.error = message; this.notice = null;
    this.changed();
    this.emit('signed-out'); }

  /** A 401 from the server: only while signed in (a job that was in flight during a sign-out must not show "signed out"). */
  signedOutRemotely() { if (!this.signedIn) return; this.signOutLocal('You were signed out (this device was disconnected or your access changed). Please sign in again.'); }

  applyBoot(b, cached = false) {
    this.boot = { user: b.user, workspace: b.workspace, permissions: b.permissions, settings: b.settings, consent: b.consent, policy: b.policy, projects: b.projects || [] };
    clock24 = !!(b.workspace && b.workspace.clock === 24);
    if (!cached) store.set('bootCache', Object.assign({}, this.boot, { state: b.state, savedAt: Date.now() }));
    /* the window gets the project list again only when it changed (main.js send()) */
    const sig = JSON.stringify(this.boot.projects);
    if (sig !== this.projectsSig) { this.projectsSig = sig; this.projectsRev = (this.projectsRev || 0) + 1; }
    /* tracking actions still waiting in the queue: the local projection stays (the server has not seen them yet) */
    const waiting = this.queue.jobs.some(j => j.type === 'action');
    /* the same on a start with such actions (a pause from quitting offline): what the app showed then, until they are sent */
    const own = !cached && waiting && !this.snap ? this.ownState(b.user) : null;
    if (own) this.setSnap(own.snap, own.at);
    else if (b.state && !(this.snap && waiting)) this.setSnap(b.state, cached);
    if (this.selection.project_id === null) {
      const cur = this.snap && (this.snap.running || this.snap.last);
      const saved = store.get('selection');
      if (cur) this.selection = { project_id: cur.project_id || null, task_id: cur.task_id || null };
      else if (saved && b.user && saved.user === b.user.id && this.projectById(saved.project_id)) this.selection = { project_id: saved.project_id, task_id: saved.task_id || null }; }
    this.changed(); }

  /* ---------- the workspace's clock and day ---------- */

  get skew() { return this.api.skew || 0; }
  /** A time of this computer (ms) as the server's clock shows it, for everything that is sent. */
  srv(ms = Date.now()) { return iso(ms + this.skew); }

  /** Calendar date (YYYY-MM-DD) in the workspace time zone (the server's day), or the computer's when that is unknown. */
  dayKey(ms = Date.now()) {
    ms += this.skew;
    const tz = this.boot && this.boot.workspace && this.boot.workspace.timezone;
    try { return fmt('day', tz).format(ms); }
    catch (e) { const d = new Date(ms); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; } }

  /** Seconds since midnight in the workspace time zone. */
  secondsIntoDay(ms = Date.now()) {
    ms += this.skew;
    const tz = this.boot && this.boot.workspace && this.boot.workspace.timezone;
    try {
      const p = {}; fmt('time', tz).formatToParts(ms).forEach(x => { p[x.type] = +x.value; });
      return (p.hour % 24) * 3600 + p.minute * 60 + p.second; }
    catch (e) { const d = new Date(ms); return d.getHours() * 3600 + d.getMinutes() * 60 + d.getSeconds(); } }

  /**
   * The date changed (midnight passed, or the computer woke up on a later day). Tracking: the server closes the running entry
   * and the old day at 00:00 and continues on the same project/task (Tracker::settle, run by the heartbeat sent now). If the
   * computer slept across midnight the server stops the entry at its last heartbeat instead and reconcile() resumes tracking
   * in the new day. Paused or not tracking: the day is over; Start begins the new one.
   */
  newDay(day) {
    const s = this.snap;
    if (!s) return;
    if (this.remote) { this.refreshState(); return; }
    const into = this.secondsIntoDay();
    const zero = { tracked: 0, active: 0, idle: 0, paused: 0, entries: 0 };
    if (s.state === 'tracking') {
      const start = Date.now() - into * 1000;
      const run = Object.assign({}, s.running || {}, { id: null, started_at: iso(start), elapsed: 0, idle_seconds: 0 });
      this.setSnap(Object.assign({}, s, { day: { date: day, clock_in: iso(start), clock_out: null, paused_since: null }, running: run, totals: Object.assign(zero, { entries: 1 }), server_time: iso(start) }));
      this.snapAt = start;
      this.flash('A new day has started: yesterday was closed at midnight and tracking continues.', 'info');
      this.flushHeartbeat(); }
    else {
      const last = s.running ? { project_id: s.running.project_id, project: s.running.project, task_id: s.running.task_id, task: s.running.task, description: s.running.description } : s.last;
      this.setSnap(Object.assign({}, s, { state: 'not_started', label: 'Not started', day: { date: day, clock_in: null, clock_out: null, paused_since: null }, running: null, last, totals: zero, server_time: iso(Date.now()) }));
      this.refreshState(); } }

  /* ---------- server state & local projection ---------- */

  /**
   * A snapshot from the cache (started without a connection) is from the last bootstrap, maybe days ago: from an earlier day
   * it becomes an empty today; tracking counts on at most until the app was last seen running (else 10 minutes after the
   * snapshot), never over the hours or days the app was closed, which the server does not count either.
   */
  fromCache(state, takenAt = 0) {
    const s = JSON.parse(JSON.stringify(state)); const today = this.dayKey();
    if (s.day && s.day.date && s.day.date !== today) {
      const last = s.running ? { project_id: s.running.project_id, project: s.running.project, task_id: s.running.task_id, task: s.running.task, description: s.running.description } : s.last;
      return [Object.assign(s, { state: 'not_started', label: 'Not started', day: { date: today, clock_in: null, clock_out: null, paused_since: null }, running: null, last: last || null, totals: { tracked: 0, active: 0, idle: 0, paused: 0, entries: 0 } }), Date.now(), 0]; }
    const at = takenAt || Date.parse(s.server_time || '') || Date.now(); const ss = this._session;
    const alive = ss && this.boot && this.boot.user && ss.user === this.boot.user.id ? +ss.aliveAt || 0 : 0;
    return [s, Math.min(at, Date.now()), Math.min(Date.now(), Math.max(at, alive || at + this.staleMs))]; }

  setSnap(state, cached = false) {
    const was = this.state;
    if (cached) { [this.snap, this.snapAt, this.snapCap] = this.fromCache(state, cached === true ? 0 : cached); }
    else { this.snap = JSON.parse(JSON.stringify(state)); this.snapAt = Date.now(); this.snapCap = 0; }
    if (this.state !== 'tracking' && this.idleFrom) this.closeIdle(Date.now());
    if (was === 'tracking' && this.state === 'remote') this.movedAway(this.quietMove);
    if (was !== 'tracking' && this.state === 'tracking') { this.trackingSince = Date.now(); this.pomo.resumed(); }
    else if (was === 'tracking' && this.state !== 'tracking') this.pomo.rest();
    if (this.state !== 'paused') this.idlePause = null;
    if (was !== this.state) this.saveSession(true);
    this.showRunning();
    this.changed(); }

  get state() { return this.snap ? (this.remote ? 'remote' : this.snap.state) : 'not_started'; }

  /** The running entry is on another computer (the server said running.here = false): this one only shows it. */
  get remote() { const s = this.snap; return !!(s && s.state === 'tracking' && s.running && s.running.here === false); }
  remoteInfo() { const r = this.remote && this.snap.running; return r ? { device: r.device ? String(r.device).slice(0, 100) : null, os: r.device_os || null, project: r.project || null, task: r.task || null } : null; }

  /**
   * The server says tracking runs on another computer while this one was tracking (it was moved there): stop everything
   * local at once (meeting mode, the open activity slot, idle) and say so. quiet: a Start this computer sent while the entry
   * was already elsewhere (nothing was tracked here, the slot of that moment is dropped).
   */
  movedAway(quiet) {
    this.meeting = null; this.idlePause = null; this.autoPaused = false; clearTimeout(this._autoResume);
    if (quiet) this.slot = null; else this.closeSlot(false);
    this.hb = { a: 0, i: 0 };
    this.localTracking = false;
    const r = this.remoteInfo();
    errors.log(`tracking runs on another device${quiet ? ' (start refused)' : ''}`);
    if (!quiet) this.flash(`Tracking moved to ${r && r.device ? r.device : 'another computer'}. This computer stopped tracking.`, 'info'); }

  /**
   * The snapshot rolled forward to `until` (default now; tracking time keeps counting locally, also while idle). A pause with
   * an earlier time (idle auto-pause, after a sleep or a crash) is projected from that time, so the seconds after it never count.
   */
  view(until = Date.now()) {
    const s = this.snap ? JSON.parse(JSON.stringify(this.snap)) : null;
    if (this.snapCap) until = Math.min(until, this.snapCap);
    const dt = Math.max(0, Math.round((until - this.snapAt) / 1000));
    if (s && s.state === 'tracking') {
      const idle = this.idleFrom ? Math.min(dt, Math.max(0, Math.round((until - Math.max(this.snapAt, this.idleFrom)) / 1000))) : 0;
      s.totals.tracked += dt; s.totals.active += dt - idle; s.totals.idle += idle;
      if (s.running) s.running.elapsed += dt; }
    else if (s && s.state === 'paused' && s.day && s.day.paused_since) s.totals.paused += dt;
    return s; }

  /** Optimistic local transition, so the UI is instant and offline actions still make sense. */
  project(name, body) {
    const now = body.at || new Date().toISOString();
    const s = this.view(Math.min(Date.now(), Date.parse(now) || Date.now())) || { state: 'not_started', day: {}, totals: { tracked: 0, active: 0, idle: 0, paused: 0, entries: 0 }, running: null, last: null };
    const pj = this.projectById(body.project_id);
    const task = pj && body.task_id ? (pj.tasks || []).find(t => t.id === body.task_id) : null;
    const entry = src => ({ id: null, started_at: now, elapsed: 0, idle_seconds: 0, project_id: src.project_id || null, project: src.project_id ? (src.project || (this.projectById(src.project_id) || {}).name || null) : null, task_id: src.task_id || null, task: src.task || (task && task.title) || null, description: src.description || null, device: os.hostname() });
    s.day = s.day || {};
    if (s.running) s.last = { project_id: s.running.project_id, project: s.running.project, task_id: s.running.task_id, task: s.running.task, description: s.running.description };
    if (name === 'start') { s.state = 'tracking'; s.day = Object.assign({}, s.day, { clock_in: s.day.clock_in || now, clock_out: null, paused_since: null }); s.running = entry(body); }
    if (name === 'pause') { s.state = 'paused'; s.running = null; s.day.paused_since = now; }
    if (name === 'resume') { s.state = 'tracking'; s.day = Object.assign({}, s.day, { clock_in: s.day.clock_in || now, clock_out: null, paused_since: null }); s.running = entry(body.project_id !== undefined ? body : (s.last || {})); }
    if (name === 'switch') { s.state = 'tracking'; s.running = entry(body); }
    s.label = { tracking: 'Tracking', paused: 'Paused' }[s.state] || s.label;
    s.server_time = now;
    this.setSnap(s); }

  projectById(id) { return id && this.boot ? this.boot.projects.find(p => p.id === id) || null : null; }

  /**
   * Run a tracking action: optimistic update, then send now (or queue with its client time when offline). durable (ms): the
   * job is written to the queue on disk first and then sent, waiting up to that long (quit, shutdown, sleep, sign-out: a
   * request cut off by the process ending or the system suspending is not lost, it is replayed with its real time).
   */
  async action(name, body = {}, { quiet = false, at = null, durable = 0 } = {}) {
    if (!ACTIONS[name] || !this.signedIn) return { ok: false };
    /* tracking runs on another computer: Start / Resume ask first and move it here (takeover), a switch belongs to that
       computer, an automatic pause of this one (quit, sleep, lock) must not stop it; only pauseRemote() pauses there */
    if (this.remote && name !== 'pause') return { ok: false, remote: this.remoteInfo() };
    if (this.remote && !body.anywhere) return { ok: true, skipped: true };
    /* a project picked while paused counts for every way to resume */
    if (name === 'resume' && this.picked && body.project_id === undefined) body = Object.assign({}, this.selection, body);
    body = Object.assign({}, body, { at: at || new Date().toISOString() });
    const atMs = Math.min(Date.now(), Date.parse(body.at) || Date.now());
    if (name === 'pause' && this.idleFrom) this.closeIdle(Math.max(this.idleFrom, atMs));
    if (name === 'pause') this.endMeeting('pause');
    if (name === 'pause') this.flushHeartbeat(atMs, !!durable);
    const before = [this.snap, this.snapAt, this.snapCap];
    this.project(name, body);
    this.actionSeq++;
    this.localTracking = this.state === 'tracking';
    this.saveSession(true);
    if (name !== 'pause') { this.autoPaused = false; this.idlePause = null; }
    if ((name === 'start' || name === 'resume') && this.consentNeeded()) this.emit('consent-needed');
    const job = { type: 'action', path: ACTIONS[name], json: Object.assign({}, body, { at: this.srv(atMs) }) };
    if (durable) { const j = this.queue.add(job); const sent = await this.queue.sent(j.id, durable); return { ok: true, queued: !sent }; }
    if (this.queue.size) { this.queue.add(job); return { ok: true, queued: true }; }
    this.inflight++;
    /* one after another: a Resume pressed right after Pause, and the Pause itself after the heartbeat sent just before it (its
       seconds would be ignored once the entry is stopped), at most BEAT_WAIT_MS */
    const turn = this.sending || Promise.resolve(); let done; this.sending = new Promise(r => { done = r; });
    try {
      await turn;
      if (this.beating) { let w; await Promise.race([this.beating, new Promise(r => { w = setTimeout(r, BEAT_WAIT_MS); })]); clearTimeout(w); }
      if (!this.signedIn) return { ok: false };
      if (this.queue.size) { this.queue.add(job); return { ok: true, queued: true }; }
      const res = await this.api.post(job.path, job.json);
      this.reached(); this.actionSeq++;
      if (res.state) { this.quietMove = name !== 'pause'; try { this.setSnap(res.state); } finally { this.quietMove = false; } }
      /* Start / Resume while the entry was already on another computer (this one did not know yet): nothing changed there */
      if (this.remote && name !== 'pause') return { ok: false, remote: this.remoteInfo() };
      return { ok: true }; }
    catch (e) {
      if (e.retryable) { this.queue.add(job); this.failed(e); this.changed(); return { ok: true, queued: true }; }
      if (e.status === 401) { this.signedOutRemotely(); return { ok: false }; }
      [this.snap, this.snapAt, this.snapCap] = before; this.changed();
      if (!this.denied(e) && !quiet) this.flash(e.message, 'error');
      this.localTracking = this.state === 'tracking';
      this.refreshState();
      return { ok: false, error: e.message }; }
    finally { this.inflight--; done(); } }

  /** May a state answer to a request sent at action sequence `seq` be applied? Not while a tracking action is on its way, nor when one started or finished after it was sent. */
  fresh(seq) { return !this.inflight && seq === this.actionSeq; }

  /**
   * The periodic GET /state (every 60 s) is skipped while heartbeats (which answer with the same state) are flowing, except
   * for a full refresh (settings, consent) every 5 minutes; while offline the interval doubles up to 5 minutes so a computer
   * without a network does not try every minute.
   */
  stateDue(now) {
    if (now < this.nextState) return false;
    if (this.offline) { this.stateWait = Math.min(this.netUp ? STATE_EVERY_MS : STATE_OFFLINE_MAX_MS, (this.stateWait || STATE_EVERY_MS) * 2); this.nextState = now + this.stateWait; return true; }
    this.stateWait = STATE_EVERY_MS; this.nextState = now + STATE_EVERY_MS;
    return !(this.state === 'tracking' && now - this.lastBeatAt < STATE_EVERY_MS && now - this.lastFullState < STATE_FULL_MS); }

  async refreshState() {
    if (!this.signedIn || this.refreshing) return;
    this.refreshing = true;
    const sentAt = this.actionSeq;
    try {
      const r = await this.api.get('state', { timeout: 15000 });
      this.reached(); this.lastFullState = Date.now(); this.stateWait = STATE_EVERY_MS;
      /* not while tracking jobs wait in the queue: the server has not seen them (replayed offline beats may still extend the entry) */
      const ok = this.fresh(sentAt) && !this.queue.jobs.some(j => TRACKING.has(j.type));
      if (ok) this.setSnap(r.state);
      const had = !!(this.boot && this.boot.consent);
      if (!this.boot) return;
      if (r.settings && typeof r.settings === 'object') this.boot.settings = r.settings;
      if (had && !r.consent) { this.boot.consent = null; this.queue.dropScreenshots(); this.flash('Screen monitoring consent was revoked. No more screenshots are taken.', 'info'); }
      if (!had && r.consent) this.refreshBoot();
      if (ok) this.reconcile();
      this.changed(); }
    catch (e) {
      if (e.status === 401) return this.signedOutRemotely();
      this.failed(e); this.denied(e); }
    finally { this.refreshing = false; } }

  /**
   * 403 while signed in: time tracking was switched off for the workspace or this person's role may not track any more. The
   * server takes nothing from now on, so the app stops here and says why (the sign-in stays: Start works again once allowed).
   */
  denied(e) {
    if (!noAccess(e)) return false;
    if (this.signedIn && this.state === 'tracking') {
      this.meeting = null; this.autoPaused = false; this.hb = { a: 0, i: 0 }; this.spans = []; this.localTracking = false; this.slot = null;
      const v = this.view(); this.idleFrom = 0;
      this.setSnap(Object.assign(v, { state: 'stopped', label: 'Not tracking', last: v.running || v.last, running: null, server_time: iso(Date.now()) }));
      this.flash(`${e.message} Tracking has stopped.`, 'error'); }
    return true; }

  async refreshBoot() {
    if (!this.signedIn) return;
    const sentAt = this.actionSeq;
    try { const b = await this.api.get('bootstrap'); this.reached(); const ok = this.fresh(sentAt); if (!ok) delete b.state; this.applyBoot(b); if (ok) this.reconcile(); }
    catch (e) { if (e.status === 401) this.signedOutRemotely(); else this.failed(e); } }

  /**
   * The server stopped our entry while we were tracking (no heartbeat for 10 minutes: offline, asleep; or a new day after
   * sleeping across midnight): tell the person and continue tracking (resume also starts the new day when needed).
   */
  reconcile() {
    if (!this.snap || this.queue.jobs.some(j => j.type === 'action')) return;
    if (this.localTracking && ['stopped', 'not_started'].includes(this.state)) {
      this.flash(this.state === 'stopped' ? `Tracking was interrupted: your workspace heard nothing from this computer for over ${Math.round(this.staleMs / 60000)} minutes (no connection, the connection was blocked, or the computer was asleep). That time is not counted; tracking continues now.${lastNetText() ? ' Last problem: ' + lastNetText() : ''}` : 'Tracking stopped while this computer was asleep and the day changed. Tracking continues in the new day.', 'info');
      this.localTracking = false;
      this.action('resume', {}, { quiet: true }); }
    else if (this.localTracking && this.state === 'ended') this.flash('Your day was closed on another device. Press Start to track again.', 'info');
    else if (this.localTracking && this.state === 'paused') this.flash('Tracking was paused from another device. Press Resume to track on this computer.', 'info');
    this.localTracking = this.state === 'tracking'; }

  /* ---------- crash / power-off resilience ---------- */

  /** Saved every 15 s and on every state change: whether we are tracking, the last moment the app was alive and what it showed. */
  saveSession(force = false) {
    const now = Date.now();
    if (!this.signedIn || (!force && now - this.savedAt < SAVE_MS)) return;
    this.savedAt = now;
    store.set('session', { user: this.boot.user.id, tracking: this.state === 'tracking', aliveAt: now, day: this.day || this.dayKey(now), device: os.hostname().slice(0, 90), slot: this.slot, meeting: this.meeting, snap: this.snap, snapAt: this.snapAt }); }

  /**
   * Start-up after the app was killed or the computer was switched off while tracking (a clean quit pauses first and saves
   * tracking=false). The running entry is never stretched over the time the app was not running:
   * - back within the stale window (10 min, e.g. a crash or a quick restart): the entry is closed at the last moment the app
   *   was alive (saved every 15 s) and tracking resumes at once on the same project/task (in the new day if it changed);
   * - later: a heartbeat tells the server the app was gone, so it closes the entry at its last heartbeat (at most 60 s old);
   *   the app then shows the normal not-tracking state with a note, and the person presses Resume (or Start in a new day).
   */
  recover(s) {
    if (!s || !this.boot) return;
    /* the activity slot that was open: continue it when it is still the current slot, else report it */
    if (s.slot && s.user === this.boot.user.id && s.slot.tracked >= 1) {
      const sl = Object.assign(meter.slot(s.slot.start, s.slot.len), { tracked: +s.slot.tracked || 0, active: +s.slot.active || 0, meet: +s.slot.meet || 0 });
      if (s.slot.start === this.slotStart(Date.now() - 500) && s.slot.len === this.slotLen()) { this.slot = sl; meter.wake(sl, Date.now()); }
      else { this.slot = sl; this.closeSlot(false); } }
    if (!s.tracking || s.user !== this.boot.user.id) { this.saveSession(true); return; }
    const run = this.snap && this.snap.running;
    /* tracking runs on another computer (older servers without running.here: judged by the device name) */
    if (this.remote || (this.state === 'tracking' && run && run.here === undefined && run.device && s.device && run.device !== s.device)) { this.saveSession(true); return; }
    const gap = Date.now() - (+s.aliveAt || 0);
    if (gap <= this.staleMs) {
      if (this.state === 'tracking') this.action('pause', {}, { quiet: true, at: iso(s.aliveAt) }).then(() => this.action('resume', {}, { quiet: true })).then(() => this.restoreMeeting(s.meeting));
      else if (['stopped', 'not_started'].includes(this.state)) { this.action('resume', {}, { quiet: true }); this.restoreMeeting(s.meeting); }
      else return;
      this.flash(`Niyanta Tracker was closed unexpectedly at ${clock(s.aliveAt)}. The time it was not running is not counted; tracking continues.`, 'info');
      return; }
    if (this.state === 'tracking') {
      this.localTracking = false;
      this.setSnap(Object.assign({}, this.view(), { state: 'stopped', label: 'Not tracking', running: null }));
      this.sendHeartbeat({ active_seconds: 0, idle_seconds: 0, at: this.srv() }); }
    this.flash(`Niyanta Tracker was not running since ${clock(s.aliveAt)} (the computer was switched off or the app was closed). Tracking stopped at that time. Press ${this.dayKey() === s.day ? 'Resume' : 'Start'} to continue.`, 'info');
    this.saveSession(true); }

  /**
   * The system is shutting down or logging out (Windows may end the process right after this): the pause is written to the
   * queue on disk at once (synchronously) and sent if there is still time; otherwise it is replayed with this time on the
   * next start. The session is saved as not tracking.
   */
  onShutdown() {
    if (!this.signedIn) return;
    this.closeSlot(false);
    if (this.state === 'tracking') this.action('pause', {}, { quiet: true, durable: 3000 }); else this.flushHeartbeat(Date.now(), true);
    this.saveSession(true); this.queue.persist(); }

  /* ---------- loops: activity, heartbeat, screenshots, polling ---------- */

  start() {
    this.stop();
    this.lastTick = Date.now();
    this.day = this.dayKey();
    this.nextHeartbeat = Date.now() + this.beatMs;
    this.localTracking = this.state === 'tracking';
    this.activity.start();
    /* one timer drives everything: the activity sample every second; state, bootstrap and update refreshes when due */
    this.nextState = Date.now() + STATE_EVERY_MS; this.nextBoot = Date.now() + BOOT_EVERY_MS;
    /* start() runs again on sign-in and after a reconnect: the update schedule is kept, only the first start checks soon */
    if (!this.nextUpdate) this.nextUpdate = Date.now() + UPDATE_FIRST_MS;
    this.lastBeatAt = 0; this.lastFullState = Date.now(); this.stateWait = STATE_EVERY_MS;
    this.loops.push(setInterval(() => this.tick(), 1000));
    this.queue.resume();
    this.reconcile(); }

  stop() { this.loops.forEach(clearInterval); this.loops = []; }

  tick() {
    const now = Date.now();
    const gap = (now - this.lastTick) / 1000;
    const dt = Math.min(5, Math.max(0, gap));
    const prev = this.lastTick;
    this.lastTick = now;
    if (!this.signedIn) return;
    if (gap < -2) this.clockBack(now - prev); else if (gap > 30) this.onWake(prev);
    const up = this.netUp; try { this.netUp = net.isOnline(); } catch (e) { this.netUp = true; }
    if (this.netUp && !up) { this.queue.nudge(); if (this.offline) this.nextState = 0; }
    if (this.stateDue(now)) this.refreshState();
    /* due while offline: looked at again every 30 to 90 s, so both run soon after the connection is back (not everybody in the same second) */
    const later = () => now + 30000 + Math.random() * 60000;
    if (now >= this.nextBoot) { this.nextBoot = this.offline ? later() : now + BOOT_EVERY_MS; if (!this.offline) this.refreshBoot(); }
    if (now >= this.nextUpdate) { this.nextUpdate = this.offline ? later() : now + UPDATE_EVERY_MS; if (!this.offline) this.checkUpdates(); }  /* checkUpdates() moves nextUpdate too */
    const day = this.dayKey(now);
    if (this.day && day !== this.day) { this.day = day; this.newDay(day); }
    this.day = day;
    this.localTracking = this.state === 'tracking';
    if (this.localTracking) this.saveSession();
    /* tracking on another computer: nothing is sampled, counted or sent here */
    if (this.remote) { this.idleFrom = 0; this.pomo.tick(now, 0); return; }
    const thr = this.idleThreshold();
    const input = this.activity.sample(now);
    const wasLocked = this.locked; this.locked = !!input.locked;
    /* Linux has no lock and unlock events: the change is seen here */
    if (process.platform === 'linux' && !!wasLocked !== this.locked) this.onPower(this.locked ? 'lock-screen' : 'unlock-screen');
    /* a locked screen means nobody is at the computer, even where the system idle time stays 0 (some Linux desktops) */
    if (this.locked && !this.lockedSince) this.lockedSince = now; else if (!this.locked) this.lockedSince = 0;
    if (this.lockedSince) input.idle = Math.max(input.idle, Math.floor((now - this.lockedSince) / 1000));
    if (this.meeting && (this.state !== 'tracking' || now >= this.meeting.until)) this.endMeeting(now >= this.meeting.until ? 'timeout' : 'stopped');
    /* meeting mode: nobody types in a meeting, so idle detection (and the automatic pause) is off; afterwards idle counts from its end */
    const idleSec = this.meeting ? 0 : Math.min(input.idle, Math.max(0, Math.floor((now - this.idleFloor) / 1000)));
    /* back at the computer after the automatic pause: the message (and a notification) offers Resume, nothing is asked */
    if (this.idlePause && !this.idlePause.back && idleSec < 3) { this.idlePause.back = true; this.changed(); this.emit('idle-return', this.idlePause); }
    const tracking = this.state === 'tracking';
    this.slotTick(now, tracking && gap <= 30 ? dt : 0, input);
    if (!tracking) { this.pomo.tick(now, 0); return; }
    if (this.pomo.brk) this.pomo.resumed();
    if (!this.idleFrom && idleSec >= thr) {
      /* no input for the threshold: idle since the last input (not before tracking started); those seconds move to idle */
      this.idleFrom = Math.max(now - idleSec * 1000, this.trackingSince || 0, this.idleFloor);
      const back = Math.round((now - this.idleFrom) / 1000);
      this.hb.i += back; this.hb.a = Math.max(0, this.hb.a - back);
      this.changed(); }
    else if (this.idleFrom && idleSec < thr) this.closeIdle(now - idleSec * 1000);
    if (this.idleFrom && now - this.idleFrom >= this.maxIdle() * 1000) { this.autoPauseIdle(); return; }
    this.hb[this.idleFrom ? 'i' : 'a'] += dt;
    /* pomodoro: only time worked counts; idle at least as long as the break is a break */
    if (this.idleFrom && now - this.idleFrom >= this.pomo.prefs.brk * 60000) this.pomo.rest();
    this.pomo.tick(now, this.idleFrom || gap > 30 ? 0 : dt);
    if (now >= this.nextHeartbeat) this.flushHeartbeat(); }

  /**
   * The computer's clock was set back by -d ms while the app runs: every time kept here moves with it. Otherwise heartbeats and
   * saves would wait until the clock has caught up (the server would stop the entry meanwhile) and the counter would freeze.
   */
  clockBack(d) {
    errors.log(`the computer's clock was set back by ${Math.round(-d / 1000)} s`);
    if (this.api.skew !== null && this.api.skew !== undefined) this.api.skew -= Math.round(d / 1000) * 1000;
    for (const k of ['nextHeartbeat', 'nextState', 'nextBoot', 'nextUpdate', 'savedAt', 'snapAt', 'snapCap', 'idleFrom', 'idleFloor', 'lockedSince', 'trackingSince', 'wokeAt', 'lastBeatAt', 'lastFullState', 'lastUpdateCheck', 'lastCaptureError']) if (this[k]) this[k] += d;
    for (const [o, keys] of [[this.meeting, ['since', 'until']], [this.slot, ['start', 'seen', 'floor', 'ignoreUntil']], [this.pomo, ['snoozeUntil']], [this.pomo.brk, ['until']]]) if (o) for (const k of keys) if (o[k]) o[k] += d;
    this.day = this.dayKey();
    this.nextHeartbeat = Math.min(this.nextHeartbeat, Date.now()); this.saveSession(true); this.changed(); }

  /**
   * The event loop did not run (sleep, hibernate; the suspend event is not reliable on every system): an open idle span ends
   * where the sleep began and idle counts again from the wake-up (input from before the sleep is not idle time). Tracking
   * across it: the entry is closed where the sleep began (pause with that time, before the heartbeat) and tracking continues
   * now, so the sleep is never counted, here or on the server, however short or long it was.
   */
  onWake(sleptAt) {
    const now = Date.now();
    this.wokeAt = now; meter.wake(this.slot, this.wokeAt);
    if (this.idleFrom) this.closeIdle(sleptAt);
    if (now - sleptAt >= this.pomo.prefs.brk * 60000) this.pomo.rest();
    this.idleFloor = Math.max(this.idleFloor, now);
    if (this.state === 'tracking' && this.signedIn) {
      const meeting = this.meeting;
      errors.log(`asleep from ${iso(sleptAt)} to ${iso(now)}: not counted`);
      const p = this.action('pause', {}, { quiet: true, at: iso(sleptAt), durable: 5000 });
      /* woke up behind the lock screen: stay paused, the unlock resumes (autoResume) */
      if (this.activity.sample().locked) { this.autoPaused = true; p.then(() => { this.autoPaused = true; }); this.flash(`Paused while this computer was asleep (since ${clock(sleptAt)}). Tracking continues when you unlock it.`, 'info'); }
      else { p.then(() => this.action('resume', {}, { quiet: true })).then(() => this.restoreMeeting(meeting)); this.flash(`This computer was asleep from ${clock(sleptAt)} to ${clock(now)}. That time is not counted; tracking continues.`, 'info'); } }
    this.nextHeartbeat = 0; }

  /** Send the activity since the last beat, stamped `at` (ms, default now); queued: through the queue on disk (quit, shutdown). */
  flushHeartbeat(at = Date.now(), queued = false) {
    this.nextHeartbeat = Date.now() + this.beatMs;
    const slots = this.beatSlots; this.beatSlots = [];
    if (!this.signedIn || (this.state !== 'tracking' && !this.hb.a && !this.hb.i && !this.spans.length)) { if (this.signedIn && slots.length) this.queue.add({ type: 'activity', path: 'activity', json: { slots } }); return; }
    const json = { active_seconds: Math.round(this.hb.a), idle_seconds: Math.round(this.hb.i), at: this.srv(at) };
    if (this.spans.length) json.idle_spans = this.spans;
    if (slots.length) json.slots = slots;
    this.hb = { a: 0, i: 0 }; this.spans = [];
    this.saveSession(true);
    this.sendHeartbeat(json, queued); }

  sendHeartbeat(json, queued = false) {
    /* queued while offline: say why, so the server applies the right allowance (no internet, or the workspace not answering) */
    if (this.offline) json.offline = this.netUp ? 'server' : 'network';
    if (this.queue.size || queued) { this.queue.add({ type: 'heartbeat', path: 'heartbeat', json }); return; }
    const sentAt = this.actionSeq;
    this.beating = this.api.post('heartbeat', json, { timeout: 15000 }).then(r => {
      this.reached(); this.lastBeatAt = Date.now();
      if (r.state && this.signedIn && this.fresh(sentAt) && !this.queue.jobs.some(j => j.type === 'action')) { this.setSnap(r.state); this.reconcile(); } }).catch(e => {
      if (e.status === 401) return this.signedOutRemotely();
      this.failed(e); this.denied(e);
      if (e.retryable && this.signedIn) { json.offline = e.offline && !this.netUp ? 'network' : 'server'; this.queue.add({ type: 'heartbeat', path: 'heartbeat', json }); }
      this.changed(); }); }

  /* ---------- idle: saved automatically, automatic pause after the maximum ---------- */

  /** Close the open idle span at `to` (ms); it goes to the server with the next heartbeat (sent now) as idle time. */
  closeIdle(to) {
    const from = this.idleFrom;
    this.idleFrom = 0;
    if (!from || to - from < 1000) { this.changed(); return; }
    const last = this.spans[this.spans.length - 1];
    if (last && from + this.skew <= Date.parse(last.to) + 1000) last.to = iso(Math.max(Date.parse(last.to), to + this.skew)); else this.spans.push({ from: this.srv(from), to: this.srv(to) });
    this.flushHeartbeat();
    this.changed(); }

  /** Idle up to the maximum: keep that idle time and pause at last input + maximum (nothing after it is tracked). */
  autoPauseIdle() {
    const at = this.idleFrom + this.maxIdle() * 1000;
    this.closeIdle(at);
    this.idlePause = { at: iso(at), minutes: Math.round(this.maxIdle() / 60), back: false };
    errors.log(`paused automatically after ${this.idlePause.minutes} min idle (at ${this.idlePause.at})`);
    this.action('pause', {}, { quiet: true, at: iso(at) }); }

  /* ---------- activity slots ---------- */

  /**
   * Add this tick (the dt tracked seconds before `now`, 0 while not tracking) to the slot it falls in; a slot that is over is
   * closed (its last second included) and reported.
   */
  slotTick(now, dt, input) {
    const start = this.slotStart(now - 500);
    if (this.slot && (this.slot.start !== start || this.slot.len !== this.slotLen())) this.closeSlot(this.slot.len === this.slotLen() && now - (this.slot.start + this.slot.len * 1000) < 5000);
    if (dt) {
      if (!this.slot) { this.slot = meter.slot(start, this.slotLen()); if (this.wokeAt && now - this.wokeAt < meter.BLOCK_S * 1000) meter.wake(this.slot, this.wokeAt); }
      const s = this.slot;
      const added = meter.tick(s, now, dt, input.last, { input: input.input, away: this.away || input.locked });
      if (this.meeting) s.meet = Math.min(s.tracked, (s.meet || 0) + added); }
    if (this.slot && now >= this.slot.start + this.slot.len * 1000) this.closeSlot(true); }

  /** Report the open slot (and, at the natural end of a slot while tracking, take the screenshot that carries its activity; not after a sleep). */
  closeSlot(natural) {
    const s = this.slot;
    this.slot = null;
    if (!s || s.tracked < 1) return null;
    meter.finish(s);
    const secs = Math.min(s.len, Math.round(s.tracked));
    const rec = { slot_start: this.srv(s.start), slot_seconds: secs, active_seconds: Math.min(secs, Math.round(s.active)), meeting: meter.meetingSlot(s) ? 1 : 0 };
    const pct = Math.round(100 * rec.active_seconds / Math.max(1, secs));
    this.lastSlot = { start: iso(s.start), seconds: secs, pct, meeting: !!rec.meeting };
    if (!rec.meeting && this.dayKey(s.start) === this.dayKey()) { const d = this.dayAct && this.dayAct.day === this.dayKey() ? this.dayAct : { day: this.dayKey(), tracked: 0, active: 0 }; d.tracked += secs; d.active += rec.active_seconds; this.dayAct = d; }
    /* one request less per slot: a slot that ends while tracking goes with the next heartbeat (at most a minute later) */
    if (this.activityApi) { if (natural && this.state === 'tracking' && this.settings.heartbeat_slots) this.beatSlots.push(rec); else this.queue.add({ type: 'activity', path: 'activity', json: { slots: [rec] } }); }
    if (natural && this.state === 'tracking' && secs >= Math.min(10, s.len) && this.captureAllowed()) this.screenshot(pct, rec);
    this.changed();
    return rec; }

  /** Activity % of the open slot so far (null before the first tracked second). */
  slotPct() { return this.slot && this.slot.tracked >= 1 ? Math.round(100 * Math.min(this.slot.active, this.slot.tracked) / this.slot.tracked) : null; }

  /* ---------- screenshots & consent ---------- */

  consentNeeded() { return !!(this.settings.screenshots_enabled && this.boot && !this.boot.consent); }

  /** Screenshots only with monitoring on, the person's consent, while tracking and never while the screen is locked or the computer asleep. */
  captureAllowed() {
    if (!this.settings.screenshots_enabled || !this.boot || !this.boot.consent || this.state !== 'tracking' || this.away || this.locked) return false;
    this.permission = capture().screenPermission();
    return this.permission === 'granted' || this.permission === 'unknown' || this.permission === 'not-determined'; }

  async acceptConsent() {
    try {
      const r = await this.api.post('consent', { agree: true, policy_version: this.boot.policy && this.boot.policy.version });
      this.boot.consent = r.consent;
      this.changed();
      return { ok: true }; }
    catch (e) { return { ok: false, error: e.message }; } }  /* the window that asks shows the error */

  /**
   * Is the "Screenshot taken" notice on? The workspace decides first: notice off (screenshot_notify false) means off for
   * everyone, whatever was chosen on this computer before; notice on and people may not turn it off means on. Only when
   * the workspace has it on and lets people choose does this computer's choice count (on until it is turned off). Settings
   * come from the latest bootstrap / state answer, or the cached bootstrap while offline; nothing before the first one.
   */
  notifyOn() { return notifyDecision(this.settings, store.get('notifyScreenshots')); }

  /** May the person change the notice here (the switch in Settings)? */
  notifyChoice() { return !!(this.settings.screenshot_notify && this.settings.screenshot_notify_user_can_disable); }

  /**
   * Capture and queue the upload with the activity of the slot that just ended. Screenshots are not shown in the app; only
   * the small capture notice appears (if enabled).
   */
  async screenshot(activity, slot) {
    let shots;
    const notify = this.notifyOn();
    /* a notice still on screen from the last capture is never in the next one */
    if (toast.loaded()) toast().hideNow();
    try { shots = await capture().captureAll({ thumb: notify }); }
    catch (e) {
      this.permission = capture().screenPermission();
      /* macOS says "granted" but capture fails: the permission belongs to an older signature of the app: reset it (once per
         version), the next capture makes macOS ask again */
      this.captureStale = process.platform === 'darwin' && this.permission === 'granted';
      this.permFix.failed(this.permission);
      /* empty frames with the permission granted (Windows/Linux): the display was off, the secure desktop (UAC, Ctrl+Alt+Del) or a
         full-screen protected video was on screen; Windows also answers "Failed to get sources" while the screen is locked or switching.
         Nothing is wrong with the app: logged here only, the next capture works */
      const passing = /empty images|Failed to get sources/.test(String(e && e.message)) && this.permission === 'granted' && process.platform !== 'darwin';
      if (passing) errors.log('capture: empty frames (display off or secure desktop), skipped');
      else if (Date.now() - this.lastCaptureError > 10 * 60000) { this.lastCaptureError = Date.now(); this.report('capture', e, { permission: this.permission, displays: require('electron').screen.getAllDisplays().length }); }
      this.changed();
      return; }
    this.captureStale = false; this.permFix.worked();
    const at = this.srv();
    for (const s of shots) this.queue.addScreenshot(s.jpeg, { activity_pct: activity, meeting: slot.meeting ? 1 : 0, display: s.index, captured_at: at });
    if (notify && this.notifyOn()) { toast().show({ title: 'Screenshot taken', body: `${shots.length > 1 ? shots.length + ' screens · ' : ''}${clock(Date.now())} · ${slot.meeting ? 'meeting' : 'activity ' + activity + '%'}`, thumb: shots[0].thumb }); }
    this.changed(); }

  onRejected(job, err) {
    if (job.type === 'activity' && (err.status === 404 || err.status === 405)) { this.activityApi = false; return; }
    if (job.type === 'screenshot' && /consent|turned off/i.test(err.message)) { this.queue.dropScreenshots(); this.refreshState(); return; }
    if (this.denied(err)) return;
    if (job.type === 'action') { this.flash(err.message, 'error'); this.refreshState(); return; }
    if (job.type !== 'error' && !/too quickly|only accepted while/i.test(err.message)) this.report('sync', err, { path: job.path, status: err.status }, 'warning'); }

  /* ---------- tracking on another computer ---------- */

  /**
   * "Track on this computer instead": the server stops the other computer's entry now and starts one here with the same
   * project/task (POST takeover). Only online (never queued: a move replayed later would cut time the other computer really
   * tracked); with nothing running any more it resumes here.
   */
  async takeover() {
    if (!this.signedIn) return { ok: false };
    if (!this.remote) return this.state === 'tracking' ? { ok: true } : this.action(['not_started', 'ended'].includes(this.state) ? 'start' : 'resume', this.selection);
    this.busy = true; this.changed();
    try {
      this.actionSeq++;
      const res = await this.api.post('takeover', { at: this.srv() }, { timeout: 20000 });
      this.reached(); this.actionSeq++;
      this.autoPaused = false; this.idlePause = null;
      if (res.state) this.setSnap(res.state);
      const r = this.snap && this.snap.running;
      if (r && this.state === 'tracking') this.setSelection({ project_id: r.project_id || null, task_id: r.task_id || null });
      this.localTracking = this.state === 'tracking';
      this.nextHeartbeat = Date.now() + this.beatMs;
      if (this.state === 'tracking' && this.consentNeeded()) this.emit('consent-needed');
      errors.log('tracking moved to this computer');
      return { ok: this.state === 'tracking' }; }
    catch (e) {
      if (e.status === 401) { this.signedOutRemotely(); return { ok: false }; }
      this.failed(e);
      const msg = e.retryable ? 'No connection to your workspace. Tracking can move to this computer only while online.' : e.message;
      this.flash(msg, 'error');
      return { ok: false, error: msg }; }
    finally { this.busy = false; this.changed(); } }

  /** Pause on the read-only view: pauses the person wherever tracking runs (queued like any pause when offline). */
  pauseRemote() { return this.remote ? this.action('pause', { anywhere: true }) : (this.state === 'tracking' ? this.action('pause') : { ok: false }); }

  /* ---------- meeting mode ---------- */

  /**
   * Meeting mode on: tracking continues as usual (starts or resumes it when needed), idle detection is off and the slots it
   * mostly covers are flagged as meeting (their activity is not averaged). Off after MEETING_MS, on Pause or when switched off.
   */
  async setMeeting(on) {
    if (!this.signedIn) return { ok: false };
    if (!on) { this.endMeeting('off'); return { ok: true }; }
    if (this.remote) return { ok: false, remote: this.remoteInfo() };
    if (this.state !== 'tracking') {
      const r = await this.action(['not_started', 'ended'].includes(this.state) ? 'start' : 'resume', this.selection);
      if (!r.ok || this.state !== 'tracking') return { ok: false }; }
    const now = Date.now();
    if (this.idleFrom) this.closeIdle(now);
    this.meeting = { since: now, until: now + MEETING_MS };
    errors.log('meeting mode on');
    this.saveSession(true); this.changed();
    return { ok: true }; }

  endMeeting(why) {
    if (!this.meeting) return;
    this.meeting = null;
    this.idleFloor = Date.now();
    errors.log(`meeting mode off (${why})`);
    if (why === 'timeout') this.flash(`Meeting mode turned off after ${Math.round(MEETING_MS / 60000)} minutes. Activity counts again.`, 'info', 'meeting-on');
    this.saveSession(true); this.changed(); }

  /** After a crash or an update restart: meeting mode continues until its original end. */
  restoreMeeting(m) { if (m && +m.until > Date.now() && this.state === 'tracking') { this.meeting = { since: +m.since, until: +m.until }; this.changed(); } }

  /* ---------- in-app notices: the x on each banner ---------- */

  /**
   * The person closed a banner (guard.DISMISS_IDS). Each stays closed for what it is about: the message (notice), this
   * break reminder (the next one comes after another full working period), this break's countdown, this automatic pause,
   * this offline spell (it comes back the next time the connection drops), the Screen Recording and consent reminders
   * until the next start (consent is still asked before screenshots), and the update card for this version (stored, so it
   * does not come back on every refresh; Settings › Version still offers it, and a newer version shows again).
   */
  dismiss(id) {
    const d = this.dismissed;
    if (id === 'notice') this.notice = null;
    else if (id === 'pomodoro') { if (this.pomo.due) this.pomo.rest(); else if (this.pomo.over) this.pomo.dismissOver(); else if (this.pomo.brk) this.pomo.brk.hidden = true; }
    else if (id === 'idle') { if (this.idlePause) this.idlePause.dismissed = true; }
    else if (id === 'update') { const u = this.updateUi(); if (u && u.latest) store.set('updateDismissed', String(u.latest).slice(0, 40)); }
    else if (id === 'offline') d.offline = !!this.offline;
    else d[id] = true;
    this.changed();
    return { ok: true }; }

  /* ---------- pomodoro break reminder ---------- */

  /** Save the reminder settings (this device only). */
  setPomodoro(p) { const prefs = this.pomo.configure(p); store.set('pomodoro', prefs); this.changed(); return { ok: true, prefs }; }

  /** "Take a break": pause now and count the break down; "Break over" then offers Resume (never resumes by itself). */
  async takeBreak() {
    if (this.state !== 'tracking') return { ok: false };
    this.pomo.takeBreak(Date.now());
    const r = await this.action('pause');
    this.changed();
    return r; }

  snoozeBreak() { this.pomo.snooze(Date.now()); this.changed(); return { ok: true }; }

  dismissBreakOver() { this.pomo.dismissOver(); this.changed(); return { ok: true }; }

  /* ---------- power events ---------- */

  onPower(kind) {
    if (!this.signedIn) return;
    /* locked or asleep: activity blocks are inactive at once; after waking the first block is left out (meter.js) */
    if (kind === 'suspend' || kind === 'lock-screen') this.away = true;
    if (kind === 'unlock-screen') this.away = false;
    if (kind === 'resume') { this.away = false; }
    if (kind === 'resume' || kind === 'unlock-screen') { this.queue.nudge(); if (this.offline) this.nextState = 0; }
    if ((kind === 'suspend' || kind === 'lock-screen') && this.settings.auto_pause_on_lock && this.state === 'tracking') {
      this.autoPaused = true;
      /* durable: written to disk before the system suspends, replayed with this time if the request did not get out */
      this.action('pause', {}, { quiet: true, durable: 4000 }).then(() => { this.autoPaused = true; });
      this.flash(kind === 'suspend' ? 'Paused while the computer was asleep.' : 'Paused while the screen was locked.', 'info'); }
    else if ((kind === 'resume' || kind === 'unlock-screen') && this.autoPaused) this.autoResume(kind === 'resume' ? 4000 : 500);
    if (kind === 'suspend') this.saveSession(true);
    if (kind === 'resume') { this.tick(); setTimeout(() => this.refreshState(), 6000); }
    /* back from sleep or the lock screen: look for an update (the loop timer may have been asleep for hours) */
    if (kind === 'resume' || kind === 'unlock-screen') { clearTimeout(this._wakeCheck); this._wakeCheck = setTimeout(() => { if (this.updateCheckDue(Date.now())) this.checkUpdates(); }, 15000); } }

  /** After waking or unlocking: only when the last check is at least UPDATE_WAKE_GAP_MS old (frequent lock / unlock never spams the server). */
  updateCheckDue(now) { return now - (this.lastUpdateCheck || 0) >= UPDATE_WAKE_GAP_MS; }

  /**
   * Resume after the automatic pause on lock or sleep, once the person is back: not while the screen is still locked (a
   * computer that wakes up by itself, or the lid opened behind the lock screen); then the unlock resumes it. Pressing Start,
   * Resume or Pause meanwhile (any action clears autoPaused) cancels it.
   */
  autoResume(ms) {
    clearTimeout(this._autoResume);
    this._autoResume = setTimeout(() => {
      if (!this.autoPaused || this.state !== 'paused' || !this.signedIn) return;
      if (this.activity.sample().locked) return;
      this.autoPaused = false;
      this.action('resume', {}, { quiet: true }); }, ms); }

  /**
   * Quitting with data still in the offline queue (actions, heartbeats, activity, screenshots): send it first. The window
   * shows "Syncing your data to the server..." with progress (main.js shows it after 1.2 s, so a quick sync is invisible) and
   * the app quits when the queue is empty, after QUIT_SYNC_MS, or when the person clicks Quit anyway (the rest stays queued
   * on disk and is sent on the next start). Resolves {done, left}.
   */
  async syncBeforeQuit(ms = QUIT_SYNC_MS) {
    if (!this.signedIn || !this.queue.size) return { done: true, left: 0 };
    this.stop();
    const now = Date.now();
    this.quitSync = { total: this.queue.size, left: this.queue.size, startedAt: now, until: now + ms, shown: false };
    const show = setTimeout(() => { if (this.quitSync) { this.quitSync.shown = true; this.emit('quit-sync-show'); this.changed(); } }, 1200);
    this.changed();
    const r = await this.queue.flush(ms, left => { if (this.quitSync) { this.quitSync.total = Math.max(this.quitSync.total, left); this.quitSync.left = left; } });
    clearTimeout(show);
    errors.log(`quit: ${r.done ? 'all data synced' : r.left + ' item(s) left queued for the next start'}`);
    this.quitSync = null;
    return r; }

  /** "Quit anyway": stop waiting; what is left stays in the queue for the next start. */
  quitAnyway() { if (this.queue.abortFlush) this.queue.abortFlush(); return { ok: true }; }

  /**
   * Pause before the app quits, so the server never counts the time the app is not running: the heartbeat and the pause go
   * through the queue on disk (durable), so a pause that cannot be sent in `wait` ms is replayed with the quit time on the
   * next start (the server also stops an entry without heartbeats at its last one).
   */
  async beforeQuit(wait = 4000) {
    if (this.signedIn) this.closeSlot(false);
    if (this.signedIn && this.state === 'tracking') await this.action('pause', {}, { quiet: true, durable: wait });
    else if (this.signedIn) this.flushHeartbeat(Date.now(), true);
    this.activity.stop();
    this.saveSession(true);
    this.queue.persist(); }

  /* ---------- updates ---------- */

  /**
   * Shortly after start, every 5 hours and 15 s after waking up or unlocking (at most once per 15 minutes; a manual check in
   * Settings is immediate and every check moves the next periodic one 5 hours out): GET /api/agent/version (what the workspace offers); when it is newer, the updater finds out
   * what one click installs (updater.js). The window shows the update card and main.js one notification per version.
   */
  async checkUpdates(manual = false) {
    if (!this.signedIn) return;
    this.lastUpdateCheck = Date.now(); this.nextUpdate = this.lastUpdateCheck + UPDATE_EVERY_MS;
    try {
      const r = await this.api.get('version', { timeout: 15000 });
      this.update = { available: !!r.update_available, latest: r.latest, url: r.download_page, checkedAt: new Date().toISOString() };
      if (r.update_available) { this.updater.configure(this.api.base, this.api.token); await this.updater.check({ latest: r.latest, files: r.files || {} }); this.emit('update-available', this.updater.state.version || r.latest); }
      if (manual) this.flash(!r.update_available ? (r.latest ? 'You have the latest version.' : 'No version is available from your workspace yet.') : `Niyanta Tracker ${r.latest} is available. Click Update now to install it.`, 'info'); }
    catch (e) { if (e.retryable) this.nextUpdate = Date.now() + UPDATE_RETRY_MS; if (manual) this.flash('Could not check for updates: ' + e.message, 'error'); }
    this.changed(); }

  /** "Update now": download and verify; the updater then asks main.js to restart (pause first, resume after). */
  updateNow() { if (!this.update || !this.update.available) return { ok: false }; this.updater.configure(this.api.base, this.api.token); return this.updater.updateNow(); }

  /** Fallback: save the installer for this computer to Downloads and open it. */
  async downloadInstaller() {
    this.updater.configure(this.api.base, this.api.token);
    try { return await this.updater.manualDownload(); }
    catch (e) { this.updater.fail(e.message, e); return { ok: false, error: e.message }; } }

  /**
   * Just before the update restart: remember whether we were tracking (main.js then pauses, as on every quit). The pause is
   * sent with the click's time; after the restart afterUpdateRestart() resumes, so the restart itself is never counted.
   */
  markUpdateRestart() {
    if (!this.signedIn) return;
    store.set('updateRestart', { user: this.boot.user.id, tracking: this.state === 'tracking', meeting: this.meeting, at: Date.now(), from: app.getVersion(), to: this.updater.state.version || (this.update && this.update.latest) || null, exe: process.execPath }); }

  /** First start after an update restart: resume tracking if it was on (within 30 minutes) and say what happened. */
  afterUpdateRestart() {
    const r = store.get('updateRestart');
    if (!r) return;
    store.set('updateRestart', undefined);
    if (!this.boot || r.user !== this.boot.user.id) return;
    const resume = r.tracking && Date.now() - (+r.at || 0) < 30 * 60000;
    if (resume) {
      /* the pause did not reach the server before the restart: close the entry at the click, then resume */
      if (this.state === 'tracking') this.action('pause', {}, { quiet: true, at: iso(r.at) }).then(() => this.action('resume', {}, { quiet: true })).then(() => this.restoreMeeting(r.meeting));
      else if (['paused', 'stopped', 'not_started'].includes(this.state)) { this.action('resume', {}, { quiet: true }); this.restoreMeeting(r.meeting); } }
    const updated = cmpVersion(app.getVersion(), r.from) > 0;
    if (!updated) this.updater.notInstalled(r.to);
    /* macOS: the old folder was not writable, so the new version went to ~/Applications (login item follows the new path) */
    const moved = updated && process.platform === 'darwin' && r.exe && r.exe !== process.execPath ? (macAppPath(process.execPath) || process.execPath) : null;
    if (moved) this.emit('app-moved');
    this.flash(updated ? `Updated to version ${app.getVersion()}.${resume ? ' Tracking continues where you left off.' : ''}${moved ? ` It is now in ${path.dirname(moved)}; you can delete the old copy in ${path.dirname(macAppPath(r.exe) || r.exe)}.` : ''}` : `The update to ${r.to || 'the new version'} could not be installed automatically. Use Download the new version below.${resume ? ' Tracking continues.' : ''}`, updated ? 'info' : 'error'); }

  /* ---------- UI ---------- */

  /** A message for the window; action: one extra button on it ('meeting-on': Turn back on). */
  flash(text, kind = 'info', action = null) { this.notice = { text, kind, id: Date.now(), action }; this.emit('alert', kind); this.changed(); }

  changed() {
    if (this._t) return;
    this._t = setTimeout(() => { this._t = null; this.emit('change', this.ui()); }, 30); }

  /**
   * available: a newer version is on the workspace; auto: one click installs it (else the manual download); status: idle |
   * available | downloading | verifying | ready | installing | manual (installer saved to Downloads) | error; want: the
   * person clicked Update now (progress is shown and the app restarts when ready).
   */
  updateUi() {
    const u = this.updater.state;
    if (!this.update && !u.manual) return null;
    const cur = app.getVersion();
    const latest = u.version && cmpVersion(u.version, cur) > 0 ? u.version : (this.update && this.update.latest) || null;
    const available = !!(this.update && this.update.available) || !!(u.version && cmpVersion(u.version, cur) > 0);
    return { available, latest, current: cur, url: this.update && this.update.url, notes: u.notes || [], mode: u.mode, auto: this.updater.auto, status: u.status,
      percent: u.percent || 0, error: u.error, want: !!u.want, manual: u.manual, platform: process.platform, checkedAt: this.update && this.update.checkedAt,
      prompt: available && !!latest && !u.want && !['manual', 'error'].includes(u.status) && store.get('updatePrompted') !== latest,
      dismissed: !!latest && store.get('updateDismissed') === latest && !u.want }; }

  /** The update prompt was answered (Update now or Later): it is shown once per version; the card stays. */
  updatePrompted(v) { if (v) store.set('updatePrompted', String(v).slice(0, 40)); this.changed(); return { ok: true }; }

  /** The project / task picked in the window; remembered (per person) for the next start when the server has no last entry. */
  setSelection(sel) {
    if (same(this.selection, sel)) return;
    this.selection = { project_id: sel.project_id || null, task_id: sel.task_id || null };
    if (this.boot && this.boot.user) store.set('selection', Object.assign({ user: this.boot.user.id }, this.selection)); }

  /**
   * Picked in the window: while tracking here the timer moves to it at once, no gap and no extra button. Picks follow one
   * another (project, then its task): each waits for the one before, and only the newest is sent. Refused by the server:
   * the window goes back to what is really running. While paused it is what every Resume (window, tray, automatic) continues.
   */
  choose(sel) {
    this.setSelection(sel);
    if (this.state !== 'tracking') this.picked = true;
    this.changed();
    this.choosing = (this.choosing || Promise.resolve()).then(() => this.follow());
    return this.choosing; }
  async follow() {
    const run = this.state === 'tracking' && this.snap.running;
    if (!run || same(run, this.selection)) return { ok: true };
    this.following = true;
    try { return await this.action('switch', { project_id: this.selection.project_id, task_id: this.selection.task_id }); }
    catch (e) { return { ok: false }; }
    finally { this.following = false; this.showRunning(); } }
  /** The pickers show what is running here (not while a pick is on its way). */
  showRunning() { const r = !this.following && this.state === 'tracking' && this.snap.running; if (r) { this.picked = false; if (!same(r, this.selection)) { this.selection = { project_id: r.project_id || null, task_id: r.task_id || null }; this.changed(); } } }

  ui() {
    const v = this.view();
    const st = this.state;
    const idle = st === 'tracking' && !!this.idleFrom;
    const chip = this.offline && this.signedIn ? 'offline' : (idle ? 'idle' : st);
    if (!this.offline) this.dismissed.offline = false;
    return {
      screen: this.signedIn ? 'tracker' : 'signin',
      version: app.getVersion(), platform: process.platform,
      busy: this.busy, error: this.error, notice: this.notice,
      login: { url: store.get('workspaceUrl') || '', email: store.get('email') || '' }, connect: this.connectUi ? this.connectUi() : null,
      account: this.boot ? { name: this.boot.user.name, email: this.boot.user.email, initials: this.boot.user.initials, workspace: this.boot.workspace } : null,
      state: v, chip, idle, offline: this.offline, noServer: !!(this.offline && this.netUp), netReason: this.offline ? lastNetText() : '', remote: this.remoteInfo(), pending: this.queue.size, pendingShots: this.queue.pendingShots,
      skew: this.snap && this.snap.server_time ? Date.parse(this.snap.server_time) - this.snapAt : 0,
      meeting: this.meeting && this.state === 'tracking' ? this.meeting : null, quitSync: this.quitSync && this.quitSync.shown ? Object.assign({ offline: this.offline }, this.quitSync) : null,
      dayActivity: this.dayAct && this.dayAct.day === this.dayKey() && this.dayAct.tracked ? Math.round(100 * this.dayAct.active / this.dayAct.tracked) : null,
      projectsEnabled: !!this.settings.projects_enabled, projects: this.boot ? this.boot.projects : [], projectsRev: this.boot ? this.projectsRev || 0 : -2, selection: this.selection,
      settings: this.settings, consent: this.boot ? { given: !!this.boot.consent, needed: this.consentNeeded(), policy: this.boot.policy } : null,
      monitoring: { on: !!this.settings.screenshots_enabled && !!(this.boot && this.boot.consent), interval: this.settings.screenshot_interval_seconds, permission: this.permFix.waiting || (this.captureStale && this.permission === 'granted') ? 'reallow' : this.permission },
      idlePause: this.idlePause, activity: { source: this.activity.source, slot: this.slotPct(), last: this.lastSlot }, update: this.updateUi(),
      tracking: st === 'tracking' && !idle, idleSince: idle ? this.idleFrom : null,
      prefs: { launchAtLogin: store.get('launchAtLogin', true), notify: this.notifyOn(), notifyAllowed: this.notifyChoice(), tone: store.get('alertTone', true), tokenProtected: store.tokenProtected() },
      pomodoro: this.pomo.view(),
      uninstall: this.uninstall || null, dismissed: Object.assign({}, this.dismissed),
      at: Date.now() }; } }

/** The notice decision (pure, checked by scripts/prefs-check.js): settings from the server, pref = this computer's choice. */
function notifyDecision(settings, pref) {
  const s = settings || {};
  if (!s.screenshot_notify) return false;
  if (!s.screenshot_notify_user_can_disable) return true;
  return pref !== false; }

function osName() { return { win32: 'Windows', darwin: 'macOS', linux: 'Linux' }[process.platform] || process.platform; }
/** A login / connect answer: a printable token and the bootstrap's user and workspace. */
function validLogin(res) { return !!res && typeof res.token === 'string' && /^[\x21-\x7e]{16,200}$/.test(res.token) && !!res.user && typeof res.user === 'object' && !!res.workspace && typeof res.workspace === 'object'; }
function osLabel() { return `${osName()} ${os.release()}`.slice(0, 40); }

module.exports = { Tracker, ApiError, osName, notifyDecision, UPDATE_EVERY_MS, UPDATE_WAKE_GAP_MS };
