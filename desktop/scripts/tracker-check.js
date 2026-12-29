'use strict';
/*
 * "Tracker off = no time accrues" checks for the real state machine (src/main/tracker.js), run by npm run check without
 * Electron: electron and the modules that need it are stubbed, the clock is fake (Date), the server is a recorder that can go
 * offline or fail. Each scenario checks what reaches the server (path + the `at` the pause carries) and what the window shows
 * (src/shared/status.js on the tracker's ui()): the counter never moves while the tracker is off.
 *   pause online / offline (queued with its real time, replayed later), a Pause queued behind a failing screenshot upload,
 *   quit (durable pause written to disk before the app exits), system shutdown, sleep (closed where the sleep began, on
 *   every platform, also without the suspend event), wake-up behind the lock screen, sign-out with a busy queue, idle
 *   auto-pause, locked screen where the system idle time stays 0, meeting mode and the pomodoro break.
 * Two computers, one login: the computer that does not run the entry (state running.here = false) never samples activity,
 * sends heartbeats or activity, captures, auto-pauses or turns meeting mode on, shows no timer; Start asks and takes over;
 * the computer that was tracking stops locally on the first answer that says the entry moved; offline queues stay right.
 */
const fs = require('fs');
const os = require('os');
const path = require('path');
const Module = require('module');
const { EventEmitter } = require('events');
const root = path.join(__dirname, '..');
const S = require(path.join(root, 'src', 'shared', 'status.js'));

let bad = 0, n = 0;
const ok = (c, m) => { n++; if (!c) { bad++; console.error('FAIL ' + m); } };
const eq = (a, b, m) => ok(JSON.stringify(a) === JSON.stringify(b), `${m}: expected ${JSON.stringify(b)}, got ${JSON.stringify(a)}`);

/* ---------- fake clock ---------- */
const RealDate = Date;
let clock = RealDate.UTC(2026, 10, 9, 10, 0, 0);
class FakeDate extends RealDate { constructor(...a) { if (a.length) super(...a); else super(clock); } static now() { return clock; } }
global.Date = FakeDate;
const iso = ms => new RealDate(ms).toISOString();
const wait = (ms = 0) => new Promise(r => setTimeout(r, ms));
const flush = async () => { for (let i = 0; i < 8; i++) await wait(0); await wait(40); };

/* ---------- stubs ---------- */
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'ny-tracker-'));
const sys = { idle: 0, locked: false, captures: 0 };
const memStore = {};
const store = { get: (k, d) => (memStore[k] === undefined ? d : memStore[k]), set: (k, v) => { if (v === undefined) delete memStore[k]; else memStore[k] = JSON.parse(JSON.stringify(v)); }, getToken: () => memStore.token || null, setToken: t => { memStore.token = t; }, tokenProtected: () => true, getQueueKey: () => Buffer.alloc(32, 7), resetQueueKey: () => {} };
class Updater extends EventEmitter { constructor() { super(); this.state = {}; this.auto = false; } configure() {} check() {} }
const stubs = {
  electron: { app: { getPath: () => tmp, getVersion: () => '1.4.1' }, powerMonitor: { getSystemIdleTime: () => sys.idle, getSystemIdleState: () => (sys.locked ? 'locked' : 'active') }, screen: { getAllDisplays: () => [] } },
  './store': store, './capture': { screenPermission: () => 'granted', captureAll: async () => { sys.captures++; return []; } }, './toast': { show() {} },
  './updater': { Updater }, './selfupdate': { cmpVersion: () => 0, macAppPath: () => null }, './errors': { log() {}, report() {} } };
class ApiError extends Error { constructor(m, status, body) { super(m); this.status = status || 0; this.body = body || {}; this.code = this.body.code || null; this.offline = !status; } get retryable() { return this.offline || this.status >= 500; } }
/* the server: records every request; offline / failing paths answer like the network or a 500 would */
const server = { online: true, fail: new Set(), log: [], state: null, answer: null };
class Api {
  constructor() { this.base = 'https://ws.test'; this.token = null; }
  configure(b, t) { this.base = b; this.token = t; }
  async request(method, p, o = {}) {
    if (!server.online) throw new ApiError('offline', 0);
    if (server.fail.has(p)) throw new ApiError('server error', 500);
    server.log.push({ path: p, json: o.json ? JSON.parse(JSON.stringify(o.json)) : null, sentAt: clock });
    const st = server.answer ? server.answer(p, o.json) : server.state;
    return { ok: true, state: st ? JSON.parse(JSON.stringify(st)) : undefined }; }
  get(p, o) { return this.request('GET', p, o); }
  post(p, json, o = {}) { return this.request('POST', p, Object.assign({}, o, { json })); } }
stubs['./api'] = { Api, ApiError, lastNetText: () => '', takeNetFailures: () => [] };
const load = Module._load;
Module._load = function (req, parent, ...rest) {
  if (req === 'electron') return stubs.electron;
  if (parent && parent.filename && parent.filename.startsWith(path.join(root, 'src', 'main')) && stubs[req] && req !== 'electron') return stubs[req];
  return load.call(this, req, parent, ...rest); };
const { Tracker, UPDATE_EVERY_MS } = require(path.join(root, 'src', 'main', 'tracker.js'));
/* the stubs stay in place: tracker.js loads capture.js and toast.js on first use (the first screenshot) */

/* ---------- helpers ---------- */
function tracking(t, since = clock - 1800000) {
  const st = { state: 'tracking', label: 'Tracking', server_time: iso(clock), day: { date: '2026-11-09', clock_in: iso(since), clock_out: null, paused_since: null },
    running: { id: 1, started_at: iso(since), elapsed: Math.round((clock - since) / 1000), idle_seconds: 0, project_id: null, device: os.hostname() }, last: null,
    totals: { tracked: Math.round((clock - since) / 1000), active: Math.round((clock - since) / 1000), idle: 0, paused: 0, entries: 1 } };
  t.setSnap(st); return st; }
let prev = null;
function make(settings = {}) {
  /* the previous scenario's tracker is silenced (its queue would send into this one) */
  if (prev) { prev.stop(); prev.queue.paused = true; clearTimeout(prev.queue.timer); clearTimeout(prev._autoResume); }
  server.online = true; server.fail = new Set(); server.log = []; server.state = null; server.answer = null; sys.idle = 0; sys.locked = false; sys.captures = 0;
  for (const k of Object.keys(memStore)) delete memStore[k];
  try { fs.rmSync(path.join(tmp, 'queue.json'), { force: true }); } catch (e) { /* none */ }
  const t = new Tracker(() => {});
  t.api.configure('https://ws.test', 'nyt_test');
  t.boot = { user: { id: 7, name: 'Emp', email: 'e@x' }, workspace: { name: 'W', timezone: 'UTC', clock: 12 }, settings: Object.assign({ heartbeat_seconds: 60, idle_minutes: 5, idle_auto_pause_minutes: 15, auto_pause_on_lock: false, stale_minutes: 10, screenshot_interval_seconds: 180 }, settings), consent: null, policy: null, projects: [] };
  t.day = t.dayKey(); t.lastTick = clock; t.nextState = Infinity; t.nextBoot = Infinity; t.nextUpdate = Infinity; t.nextHeartbeat = clock + 60000;
  tracking(t);
  return prev = t; }
/* advance the clock second by second, like the 1-second loop (input: whether there was keyboard/mouse input each second) */
function run(t, secs, input = true) { for (let i = 0; i < secs; i++) { clock += 1000; sys.idle = input ? 0 : sys.idle + 1; t.tick(); } }
const counter = (t, at = clock) => { const ui = t.ui(); return S.current(ui, at); };
const pauses = () => server.log.filter(r => r.path === 'pause');
const shot = () => { const f = path.join(tmp, 'pending-' + Math.random().toString(36).slice(2) + '.jpg'); fs.writeFileSync(f, 'jpeg'); return f; };
const onDisk = () => { try { return JSON.parse(fs.readFileSync(path.join(tmp, 'queue.json'), 'utf8')); } catch (e) { return []; } };

async function main() {
  /* 1. pause online: sent at once with the time it was pressed; nothing ticks afterwards */
  let t = make();
  run(t, 10);
  const pressed = clock;
  await t.action('pause'); await flush();
  eq(pauses().map(r => r.json.at), [iso(pressed)], 'pause online: sent with its time');
  let c0 = counter(t); clock += 3600000; let c1 = counter(t);
  eq([c0.kind, c1.seconds === c0.seconds, c1.total === c0.total, c1.ticking], ['paused', true, true, false], 'paused: the counter and the day total stay frozen an hour later');
  ok(server.log.every(r => r.path !== 'heartbeat' || r.json.at <= iso(pressed)), 'no heartbeat after the pause');
  t.stop();

  /* 2. pause offline: queued on disk with its real time and replayed with that time when the network is back */
  t = make(); run(t, 5);
  server.online = false;
  const offAt = clock;
  await t.action('pause'); await flush();
  eq([t.state, onDisk().filter(j => j.path === 'pause').map(j => j.json.at)], ['paused', [iso(offAt)]], 'pause offline: paused locally, queued on disk with its time');
  clock += 2 * 3600000; server.online = true; t.queue.kick(0); await flush();
  eq(pauses().map(r => r.json.at), [iso(offAt)], 'replayed two hours later with the real pause time');
  t.stop();

  /* 3. a Pause is never stuck behind an upload the server keeps refusing (500) */
  t = make(); run(t, 5);
  server.fail.add('screenshot');
  t.queue.paused = true; t.queue.add({ type: 'screenshot', path: 'screenshot', form: {}, filePath: shot(), bytes: 1 }); t.queue.paused = false;
  await t.action('pause'); await flush();
  eq(pauses().length, 1, 'pause sent before the failing screenshot');
  eq(t.queue.jobs.map(j => j.type), ['screenshot'], 'the screenshot waits for its retry');
  t.queue.clear(); t.stop();

  /* 4. quit while tracking: the pause is on disk before the app goes away; online it is sent before quitting */
  t = make(); run(t, 5);
  server.online = false;
  let quitAt = clock;
  await t.beforeQuit(150);
  eq([t.state, onDisk().filter(j => j.path === 'pause').map(j => j.json.at), memStore.session && memStore.session.tracking], ['paused', [iso(quitAt)], false], 'quit offline: pause queued on disk with the quit time, session saved as not tracking');
  t.stop();
  t = make(); run(t, 5); quitAt = clock;
  await t.beforeQuit(2000); await flush();
  eq([pauses().map(r => r.json.at), onDisk().length], [[iso(quitAt)], 0], 'quit online: pause sent before quitting');
  t.stop();

  /* 5. system shutdown (Windows session-end may end the process at once): written to disk synchronously */
  t = make(); run(t, 5);
  server.online = false;
  const downAt = clock;
  t.onShutdown();
  eq(onDisk().filter(j => j.path === 'pause').map(j => j.json.at), [iso(downAt)], 'shutdown: pause on disk before anything is awaited');
  ok(onDisk().findIndex(j => j.path === 'heartbeat') < onDisk().findIndex(j => j.path === 'pause'), 'the last heartbeat goes first');
  t.queue.clear(); t.stop();

  /* 6. sleep for 40 minutes without any power event (lid closed, Linux): closed where the sleep began, tracking continues */
  t = make(); run(t, 30);
  const before = counter(t).total, sleptAt = clock;
  clock += 40 * 60000; t.tick(); await flush(); await flush();
  eq(pauses().map(r => r.json.at), [iso(sleptAt)], 'sleep: pause with the time the sleep began');
  eq(server.log.filter(r => r.path === 'resume').length, 1, 'and tracking resumes now');
  const hb = server.log.filter(r => r.path === 'heartbeat').pop();
  ok(hb && hb.json.at === iso(sleptAt), 'the heartbeat before the pause carries the time the sleep began: ' + (hb && hb.json.at));
  ok(counter(t).total - before <= 2, `the sleep is not added to the day total (+${counter(t).total - before} s)`);
  t.stop();

  /* 7. woke up behind the lock screen (auto pause on lock): stays paused until the unlock */
  t = make({ auto_pause_on_lock: true }); run(t, 5);
  sys.locked = true; t.onPower('lock-screen'); t.onPower('suspend'); await flush();
  eq(t.state, 'paused', 'locked + asleep: paused');
  clock += 3600000; t.onPower('resume'); await wait(4200); await flush();
  eq([t.state, server.log.filter(r => r.path === 'resume').length], ['paused', 0], 'woke up behind the lock screen: not resumed');
  ok(counter(t).ticking === false, 'nothing ticks behind the lock screen');
  sys.locked = false; t.onPower('unlock-screen'); await wait(700); await flush();
  eq(t.state, 'tracking', 'unlocked: tracking continues');
  t.stop();

  /* 8. sign-out with a busy queue: the pause reaches the server before the queue is cleared, the logout carries the time */
  t = make(); run(t, 5);
  server.fail.add('screenshot');
  t.queue.paused = true; t.queue.add({ type: 'screenshot', path: 'screenshot', form: {}, filePath: shot(), bytes: 1 }); t.queue.paused = false;
  const outAt = clock;
  await t.signOut();
  eq(server.log.filter(r => r.path === 'pause' || r.path === 'logout').map(r => [r.path, r.json.at]), [['pause', iso(outAt)], ['logout', iso(outAt)]], 'sign-out: pause first, then logout, both with the time');
  ok(!t.signedIn, 'signed out');
  t.stop();

  /* 9. idle: after the maximum idle time the pause carries last input + maximum; nothing after it is counted */
  t = make({ idle_minutes: 5, idle_auto_pause_minutes: 15 }); run(t, 10);
  const lastInput = clock;
  run(t, 16 * 60, false); await flush();
  const p = pauses()[0];
  ok(p && Math.abs(RealDate.parse(p.json.at) - (lastInput + 15 * 60000)) <= 2000, 'idle auto-pause at last input + 15 min: ' + (p && p.json.at));
  c0 = counter(t); clock += 1800000;
  eq([t.state, counter(t).total === c0.total], ['paused', true], 'idle auto-paused: the day total stays frozen');
  t.stop();

  /* 10. locked screen where the system idle time stays 0 (some Linux desktops): still auto-paused after the maximum */
  t = make({ idle_minutes: 5, idle_auto_pause_minutes: 15 }); run(t, 10);
  const lockAt = clock; sys.locked = true;
  for (let i = 0; i < 16 * 60; i++) { clock += 1000; sys.idle = 0; t.tick(); }
  await flush();
  const lp = pauses()[0];
  ok(t.state === 'paused' && lp && Math.abs(RealDate.parse(lp.json.at) - (lockAt + 15 * 60000)) <= 2000, 'locked with idle time 0: paused at lock + 15 min: ' + (lp && lp.json.at));
  sys.locked = false; t.stop();

  /* 11. meeting mode: Pause ends it and nothing keeps counting; a pomodoro break is a pause */
  t = make(); run(t, 5);
  await t.setMeeting(true);
  run(t, 60);
  ok(counter(t).kind === 'meeting' && counter(t).ticking, 'meeting: counting while tracking');
  await t.action('pause'); await flush();
  c0 = counter(t); run(t, 600, false);
  eq([t.meeting, c0.kind, counter(t).total === c0.total, counter(t).meetingLeft], [null, 'paused', true, null], 'meeting ended by Pause: frozen, no countdown');
  eq(server.log.filter(r => r.path === 'resume' || r.path === 'day/start').length, 0, 'meeting mode does not start tracking again by itself');
  t.stop();
  /* meeting mode turns off by itself after 30 minutes; the notice offers Turn back on */
  t = make(); run(t, 5);
  await t.setMeeting(true);
  eq(S.MEETING_MS, 30 * 60000, 'meeting mode: 30 minutes');
  run(t, 30 * 60 - 2); ok(!!t.meeting, 'still on just before 30 minutes');
  run(t, 3);
  eq([t.meeting, t.state, t.notice && t.notice.text, t.notice && t.notice.action], [null, 'tracking', 'Meeting mode turned off after 30 minutes. Activity counts again.', 'meeting-on'], 'off after 30 minutes, tracking continues, notice with Turn back on');
  await t.setMeeting(true);
  ok(t.meeting && t.meeting.until - clock === 30 * 60000, 'Turn back on: another 30 minutes');
  t.stop();
  t = make(); t.setPomodoro({ on: true, work: 1, brk: 1 }); run(t, 65);
  await t.takeBreak(); await flush();
  c0 = counter(t); run(t, 120);
  eq([t.state, counter(t).total === c0.total, server.log.filter(r => r.path === 'resume').length], ['paused', true, 0], 'pomodoro break: paused, frozen, never resumes by itself');
  t.stop()

  /* 12. update checks: shortly after start, then every 5 hours; a reconnect (start() again) keeps the schedule; after waking or unlocking at most once per 15 minutes */
  const restart = () => { t.start(); t.stop(); t.nextBoot = Infinity; t.nextState = Infinity; };
  t = make(); t.nextUpdate = undefined; restart();
  const versions = () => server.log.filter(r => r.path === 'version').length;
  eq(UPDATE_EVERY_MS, 5 * 3600000, 'periodic update check every 5 hours');
  for (let i = 0; i < 10; i++) { clock += 1000; t.tick(); }
  await flush();
  eq(versions(), 1, 'one check shortly after start');
  restart(); run(t, 3600); await flush();
  eq(versions(), 1, 'no check on a reconnect or within the next hour');
  clock += 5 * 3600000; t.lastTick = clock - 1000; t.tick(); await flush();
  eq(versions(), 2, 'the next one 5 hours later');
  ok(!t.updateCheckDue(clock + 60000) && t.updateCheckDue(clock + 15 * 60000), 'after unlock or wake: skipped when the last check is less than 15 minutes old');
  await t.checkUpdates(true); await flush();
  eq(versions(), 3, 'Check for updates in Settings is immediate');
  t.stop();

  /* 13. two computers, one login: B (the entry runs on "Office PC") is read-only and sends nothing */
  const shots = { screenshots_enabled: true, screenshot_interval_seconds: 60, auto_pause_on_lock: true };
  const remoteSt = (device = 'Office PC', since = clock - 1800000) => { const st = { state: 'tracking', label: 'Tracking', server_time: iso(clock), day: { date: '2026-11-09', clock_in: iso(since), clock_out: null, paused_since: null },
    running: { id: 9, started_at: iso(since), elapsed: Math.round((clock - since) / 1000), idle_seconds: 0, project_id: 3, task_id: 4, project: 'Alpha', device, here: false }, last: null,
    totals: { tracked: 7200, active: 7000, idle: 200, paused: 0, entries: 3 } }; return st; };
  const hereSt = () => { const st = remoteSt(os.hostname(), clock); st.running.here = true; st.running.elapsed = 0; return st; };
  const sent = (...paths) => server.log.filter(r => paths.includes(r.path));
  t = make(shots); t.boot.consent = { policy_version: 'x' };
  server.state = remoteSt(); t.setSnap(server.state);
  let samples = 0; const sample = t.activity.sample.bind(t.activity); t.activity.sample = (...a) => { samples++; return sample(...a); };
  eq([t.state, t.remote, t.ui().remote && t.ui().remote.device, t.ui().tracking], ['remote', true, 'Office PC', false], 'B: remote, read-only');
  c0 = counter(t);
  eq([c0.kind, c0.ticking, c0.seconds, c0.label], ['remote', false, 7200 - 1800, 'Not tracking'], 'B: no timer of the other computer (frozen, without its session)');
  run(t, 600); run(t, 20 * 60, false); await flush();
  eq([counter(t).seconds, samples, sys.captures, sent('heartbeat', 'activity', 'screenshot', 'pause', 'resume', 'day/start').length], [c0.seconds, 0, 0, 0], 'B, 30 minutes (input, then idle): no sampling, heartbeats, activity, captures or idle pause');
  sys.locked = true; t.onPower('lock-screen'); t.onPower('suspend'); clock += 3600000; t.tick(); t.onPower('resume'); sys.locked = false; t.onPower('unlock-screen'); await wait(600); await flush();
  await t.beforeQuit(100); t.onShutdown(); await flush();
  eq([t.state, sent('pause', 'resume', 'heartbeat').length], ['remote', 0], 'B: lock, sleep, quit and shutdown send nothing');
  eq([(await t.setMeeting(true)).ok, t.meeting], [false, null], 'B: meeting mode stays off');
  let r = await t.action('start', {}); await flush();
  eq([r.ok, r.remote && r.remote.device, sent('day/start').length], [false, 'Office PC', 0], 'B: Start is not sent, the window asks first');
  /* takeover: the server moves the entry here; B tracks from now on */
  server.answer = p => (p === 'takeover' ? (server.state = hereSt()) : server.state);
  r = await t.takeover(); await flush();
  eq([r.ok, t.state, t.selection, sent('takeover').length], [true, 'tracking', { project_id: 3, task_id: 4 }, 1], 'Track on this computer instead: tracking here on the same project');
  samples = 0; run(t, 130); await flush();
  ok(samples >= 120 && sent('heartbeat').reduce((n, x) => n + x.json.active_seconds + x.json.idle_seconds, 0) >= 100 && sent('activity').length >= 1 && sys.captures >= 1, `B tracks after the takeover (samples ${samples}, beats ${JSON.stringify(sent('heartbeat').map(x => x.json.active_seconds))}, captures ${sys.captures})`);
  t.stop();

  /* 14. A was tracking: the first answer that says the entry moved stops it locally, and it stays quiet afterwards */
  t = make(shots); t.boot.consent = { policy_version: 'x' };
  run(t, 30); await t.setMeeting(true); run(t, 20);
  server.answer = p => (p === 'heartbeat' ? remoteSt('Home laptop') : null);
  run(t, 15); await flush();
  eq([t.state, t.meeting, t.notice && t.notice.text], ['remote', null, 'Tracking moved to Home laptop. This computer stopped tracking.'], 'A: moved away, meeting off, told');
  const mark = server.log.length, caps = sys.captures;
  run(t, 600); run(t, 20 * 60, false); await t.beforeQuit(100); await flush();
  eq([server.log.slice(mark).map(x => x.path), sys.captures - caps], [[], 0], 'A: nothing sent or captured after the move (no heartbeat, activity, screenshot, idle or quit pause)');
  t.stop();

  /* 15. offline: B's Pause (wherever it runs) is queued with anywhere and replayed; A replays its queued beats and stops on the answer */
  t = make(); server.state = remoteSt(); t.setSnap(server.state);
  server.online = false;
  r = await t.pauseRemote(); await flush();
  eq([r.ok, r.queued, t.state, onDisk().filter(j => j.path === 'pause').map(j => j.json.anywhere)], [true, true, 'paused', [true]], 'B offline: Pause queued with anywhere');
  server.online = true; t.queue.kick(0); await flush();
  eq(sent('pause').map(x => x.json.anywhere), [true], 'replayed with anywhere');
  t.stop();
  t = make(); run(t, 10);
  server.online = false; run(t, 130); await flush();
  ok(t.queue.jobs.some(j => j.type === 'heartbeat') && t.state === 'tracking', 'A offline: heartbeats queued, still tracking');
  server.answer = p => (p === 'heartbeat' ? remoteSt('Home laptop') : null);
  server.online = true; t.queue.kick(0); await flush();
  eq(t.state, 'remote', 'A back online: the replayed beat says the entry moved, A stops');
  const m2 = server.log.length; run(t, 300); await flush();
  eq(server.log.slice(m2).map(x => x.path), [], 'and sends nothing more');
  t.stop();

  /* 16. a status answer sent before Resume but arriving after it (unlock / wake): it is out of date, never "paused from another device" */
  t = make();
  const pausedSt = st => Object.assign(JSON.parse(JSON.stringify(st)), { state: 'paused', label: 'Paused', running: null });
  const trackSt = tracking(t); t.setSnap(pausedSt(trackSt)); t.localTracking = false;
  const flashes = []; t.flash = m => flashes.push(m);
  let release; const slow = new Promise(r => { release = r; });
  const realGet = t.api.get.bind(t.api);
  t.api.get = (p, o) => (p === 'state' ? slow.then(() => ({ ok: true, state: pausedSt(trackSt) })) : realGet(p, o));
  const poll = t.refreshState();
  server.answer = () => trackSt;
  await t.action('resume'); await flush();
  eq(t.state, 'tracking', 'resumed');
  release(); await poll; await flush();
  eq(t.state, 'tracking', 'the late "paused" answer is ignored');
  ok(!flashes.some(m => /another device/.test(m)), 'no "paused from another device" notice: ' + JSON.stringify(flashes));
  const late = t.api.post.bind(t.api); let hbRelease; const hbSlow = new Promise(r => { hbRelease = r; });
  t.api.post = (p, j, o) => (p === 'heartbeat' ? hbSlow.then(() => ({ ok: true, state: pausedSt(trackSt) })) : late(p, j, o));
  t.setSnap(pausedSt(trackSt)); t.localTracking = false; t.sendHeartbeat({ active_seconds: 1, idle_seconds: 0, at: iso(clock) });
  await t.action('resume'); hbRelease(); await flush();
  eq(t.state, 'tracking', 'a heartbeat answer from before Resume is ignored too');
  ok(!flashes.some(m => /another device/.test(m)), 'still no notice');
  t.api.get = realGet; server.answer = () => pausedSt(trackSt); await t.refreshState(); await flush();
  ok(flashes.some(m => /another device/.test(m)), 'a real pause elsewhere (answer sent after Resume) still shows the notice');
  t.stop();

  /* 17. started without a connection from a snapshot two days old: today starts empty, never 46 hours */
  t = make(); const old = tracking(t, clock - 3600000); t.stop();
  clock += 2 * 86400000; t._session = { user: 7, aliveAt: clock - 2 * 86400000, tracking: true };
  t.setSnap(Object.assign({}, old, { server_time: iso(clock - 2 * 86400000) }), true);
  let cv = t.view();
  eq([cv.state, cv.totals.tracked, cv.running, cv.day.date], ['not_started', 0, null, t.dayKey()], 'cached snapshot of an earlier day: today is empty');
  /* the same day, app closed 5 hours ago: counts on only until the app was last seen */
  t = make(); const st5 = tracking(t, clock - 3600000); st5.day.date = t.dayKey(); const seen = clock + 600000; clock += 5 * 3600000; t._session = { user: 7, aliveAt: seen, tracking: true };
  t.setSnap(st5, true); cv = t.view();
  eq(cv.totals.tracked, 3600 + 600, 'cached snapshot of today: the hours the app was closed are not counted');
  t.stop();

  /* 18. offline is cleared by any answer: a 503 is the server, not the network, and the queue is sent at once */
  t = make(); run(t, 5);
  server.online = false; await t.action('pause'); await flush();
  ok(t.offline && t.queue.jobs.some(j => j.path === 'pause'), 'offline: pause queued ' + JSON.stringify([t.offline, t.queue.jobs.map(j => j.path)]));
  t.queue.failures = 6; clearTimeout(t.queue.timer); t.queue.timer = setTimeout(() => {}, 1e9);
  server.online = true; server.fail.add('state'); await t.refreshState(); await flush();
  eq([t.offline, t.queue.jobs.some(j => j.path === 'pause'), pauses().length], [false, false, 1], 'a 503 on state: online again, the queued pause is sent without waiting for the backoff');
  t.stop();

  /* 19. fewer requests: with settings.heartbeat_slots a finished slot goes with the next heartbeat, never as its own POST /activity */
  t = make({ heartbeat_slots: true }); run(t, 7 * 60); await flush();
  const hs = server.log.filter(r => r.path === 'heartbeat' && r.json.slots);
  eq([server.log.filter(r => r.path === 'activity').length, hs.reduce((k, r) => k + r.json.slots.length, 0) >= 2], [0, true], 'activity slots ride on heartbeats (no separate activity requests)');
  await t.action('pause'); await flush();
  ok(!t.beatSlots.length, 'nothing left waiting after a pause');
  t.stop();
  /* an older server (no heartbeat_slots): slots still go as POST /activity */
  t = make(); run(t, 4 * 60); await flush();
  ok(server.log.some(r => r.path === 'activity'), 'older server: activity is posted on its own');
  t.stop();

  /* 20. choosing a project or task while tracking moves the timer at once; the newest pick wins; a refusal goes back */
  const PJ = [{ id: 3, name: 'A', tasks: [{ id: 4, title: 'T' }] }, { id: 5, name: 'B', tasks: [] }], sw = () => server.log.filter(r => r.path === 'switch').map(r => [r.json.project_id, r.json.task_id]);
  t = make(); t.boot.projects = PJ; run(t, 5);
  server.answer = (p, j) => (p === 'switch' ? Object.assign(JSON.parse(JSON.stringify(t.snap)), { running: { id: 9, started_at: iso(clock), elapsed: 0, idle_seconds: 0, project_id: j.project_id, task_id: j.task_id, device: os.hostname() } }) : null);
  t.choose({ project_id: 3, task_id: null }); eq([t.ui().selection.project_id], [3], 'the window shows the pick at once'); await flush();
  eq([sw(), t.snap.running.project_id, t.state], [[[3, null]], 3, 'tracking'], 'choosing a project switches the running timer without a button');
  await t.choose({ project_id: 3, task_id: null }); eq(sw().length, 1, 'the same project again sends nothing');
  t.choose({ project_id: 5, task_id: null }); t.choose({ project_id: 3, task_id: 4 }); await flush();
  eq([sw().pop(), t.snap.running.task_id, t.selection], [[3, 4], 4, { project_id: 3, task_id: 4 }], 'quick picks one after another: the last one runs');
  server.online = false; await t.choose({ project_id: 5, task_id: null }); await flush();
  eq([t.snap.running.project_id, onDisk().filter(j => j.path === 'switch').length], [5, 1], 'offline: switched here, sent later'); t.queue.clear(); server.online = true; t.offline = false;
  const post = t.api.post; t.api.post = async (p, j, o) => { if (p === 'switch') throw new ApiError('You cannot log time on that project.', 422); return post.call(t.api, p, j, o); };
  await t.choose({ project_id: 3, task_id: null }); eq([t.snap.running.project_id, t.selection.project_id], [5, 5], 'refused by the server: the window goes back to the running project'); t.api.post = post;
  await t.action('pause'); await flush(); server.log = []; server.answer = null; await t.choose({ project_id: 3, task_id: 4 }); eq(sw().length, 0, 'paused: only remembered');
  await t.action('resume', {}); await flush(); eq(server.log.filter(r => r.path === 'resume').map(r => [r.json.project_id, r.json.task_id]), [[3, 4]], 'resume from the tray continues on the picked project');
  t.stop();

  /* 21. the computer's clock is wrong: everything is sent on the server's clock (api.skew), the day changes at the server's midnight */
  t = make(); t.api.skew = 900000; /* this computer is 15 minutes behind */
  run(t, 65); await flush();
  let beat = server.log.filter(r => r.path === 'heartbeat').pop();
  ok(beat && Math.abs(RealDate.parse(beat.json.at) - (beat.sentAt + 900000)) < 1000, 'clock 15 min behind: heartbeats carry the server time: ' + (beat && beat.json.at));
  run(t, 400, false); await flush(); run(t, 5); await flush();
  const span = server.log.filter(r => r.path === 'heartbeat' && r.json.idle_spans).pop().json.idle_spans[0];
  ok(Math.abs(RealDate.parse(span.to) - (clock + 900000)) < 10000, 'idle spans too: ' + JSON.stringify(span));
  const at21 = clock; await t.action('pause'); await flush();
  eq([pauses().pop().json.at, t.snap.day.paused_since], [iso(at21 + 900000), iso(at21)], 'the pause is sent on the server clock, shown on this one');
  const slots21 = server.log.filter(r => r.path === 'activity').flatMap(r => r.json.slots);
  ok(slots21.length > 1 && slots21.every(s => RealDate.parse(s.slot_start) % 180000 === 0), 'activity slots start on the server clock: ' + slots21.map(s => s.slot_start));
  eq(t.dayKey(RealDate.UTC(2026, 10, 9, 23, 50)), '2026-11-10', 'the day changes at the midnight of the server');
  t.stop();
  const { clockSkew } = require(path.join(root, 'src', 'main', 'api.js'));
  eq([clockSkew(null, 5000000, 4999000, 5000500), clockSkew(null, 5900000, 4999000, 5000000), clockSkew(900000, 5901000, 4999000, 5001500), clockSkew(900000, 5001000, 5000000, 5001500), clockSkew(null, 4400000, 5000000, 5000500), clockSkew(60000, NaN, 1, 2), clockSkew(null, NaN, 1, 2)],
    [0, 900000, 900000, 0, -600000, 60000, null], 'clock offset: right clock 0, behind, kept while it fits, corrected, ahead, answers without a time');

  /* 22. the clock is set back an hour while tracking: heartbeats, saves and the counter go on, nothing is counted twice or lost */
  t = make(); run(t, 90); await flush(); await t.setMeeting(true);
  const tot22 = counter(t).total; const mark22 = server.log.length;
  clock -= 3600000; run(t, 65); await flush();
  const beats22 = server.log.slice(mark22).filter(r => r.path === 'heartbeat');
  ok(beats22.length >= 2 && beats22.every(r => r.json.at <= iso(clock)), 'clock set back: heartbeats continue ' + JSON.stringify(beats22.map(r => r.json.at)));
  ok(Math.abs(counter(t).total - tot22 - 65) <= 2, `the counter goes on (+${counter(t).total - tot22} s in 65 s)`);
  ok(memStore.session.aliveAt <= clock && t.meeting.until - clock < 30 * 60000, 'the saved session and the meeting moved with the clock');
  eq(pauses().length, 0, 'tracking was not interrupted');
  const secs22 = server.log.filter(r => r.path === 'heartbeat').reduce((a, r) => a + r.json.active_seconds + r.json.idle_seconds, 0);
  ok(secs22 >= 100 && secs22 <= 156, 'seconds sent once: ' + secs22);
  t.stop();

  /* 23. the screen is locked during an idle stretch (no pause on lock): those idle seconds are sent once */
  t = make({ idle_minutes: 5, idle_auto_pause_minutes: 60 }); run(t, 30);
  run(t, 400, false); sys.locked = true; t.onPower('lock-screen'); run(t, 300, false);
  sys.locked = false; t.onPower('unlock-screen'); sys.idle = 0; run(t, 61); await flush();
  const hb23 = server.log.filter(r => r.path === 'heartbeat').map(r => r.json), idle23 = hb23.reduce((a, j) => a + j.idle_seconds, 0);
  ok(Math.abs(idle23 - 700) <= 5, 'idle then locked: 700 idle seconds sent once: ' + idle23);
  eq(hb23.filter(j => j.idle_spans).flatMap(j => j.idle_spans).length, 1, 'one idle span');
  t.stop();
  /* idle, then locked with pause on lock: the pause closes the idle stretch */
  t = make({ idle_minutes: 5, idle_auto_pause_minutes: 60, auto_pause_on_lock: true }); run(t, 30); run(t, 400, false);
  sys.locked = true; t.onPower('lock-screen'); await flush();
  const hb23b = server.log.filter(r => r.path === 'heartbeat').map(r => r.json);
  eq([t.state, Math.abs(hb23b.reduce((a, j) => a + j.idle_seconds, 0) - 400) <= 5, hb23b.filter(j => j.idle_spans).length], ['paused', true, 1], 'paused on lock: the idle time before it is sent once');
  t.stop();

  /* 24. Linux tells nothing about lock and unlock: seen from the idle state, pauses and continues like the others */
  if (process.platform === 'linux') {
    t = make({ auto_pause_on_lock: true }); run(t, 10);
    sys.locked = true; run(t, 2); await flush();
    eq([t.state, pauses().length], ['paused', 1], 'Linux: paused when the screen locks');
    clock += 3600000; t.tick(); await flush(); eq(t.state, 'paused', 'still paused behind the lock screen');
    sys.locked = false; run(t, 2); await wait(700); await flush();
    eq(t.state, 'tracking', 'Linux: continues after the unlock'); }
  t.stop();

  /* 25. the app is started again: what it showed last wins over the older cached start data and over a server that has not seen the queued actions yet */
  const again = async (old, online, serverState) => {
    old.stop(); old.queue.paused = true; clearTimeout(old.queue.timer); old.queue.persist();
    const keep = JSON.parse(JSON.stringify(memStore));
    server.online = online; server.log = []; server.answer = null; sys.idle = 0;
    const x = new Tracker(() => {}); prev = x;
    Object.assign(memStore, keep, { workspaceUrl: 'https://ws.test', token: 'nyt_test' });
    const get = x.api.get.bind(x.api);
    x.api.get = async (p, o) => (p === 'bootstrap' && server.online ? Object.assign({}, old.boot, { state: JSON.parse(JSON.stringify(serverState)) }) : get(p, o));
    x.queue.paused = true;
    const notices = []; const fl = x.flash.bind(x); x.flash = (m, ...a) => { notices.push(m); fl(m, ...a); };
    await x.restore(); x.loops.forEach(clearInterval); x.nextBoot = x.nextState = x.nextUpdate = Infinity;
    return Object.assign(x, { notices }); };
  /* paused, quit, then started offline: the cached start data is from before the pause */
  clock = RealDate.UTC(2026, 10, 9, 10, 0, 0);
  t = make(); let base = JSON.parse(JSON.stringify(t.snap)); store.set('bootCache', Object.assign({}, t.boot, { state: base, savedAt: clock }));
  run(t, 60); await t.action('pause'); await flush(); const tot25 = counter(t).total; await t.beforeQuit(100);
  clock += 600000; t = await again(t, false);
  eq([t.state, counter(t).total, counter(t).ticking], ['paused', tot25, false], 'paused, quit, started offline: still paused with the same day total');
  t.stop(); t.queue.clear();
  /* started (not in the cached data), crashed, started offline: the work is there and tracking continues */
  t = make(); base = Object.assign(JSON.parse(JSON.stringify(t.snap)), { state: 'paused', label: 'Paused', running: null }); t.setSnap(base); store.set('bootCache', Object.assign({}, t.boot, { state: base, savedAt: clock }));
  run(t, 5); await t.action('resume'); const from25 = counter(t).total; run(t, 300); await flush();
  clock += 20000; t = await again(t, false); await flush();
  eq([t.state, Math.abs(counter(t).total - from25 - 300) <= 16], ['tracking', true], `crashed while tracking, started offline: tracking, day total +${counter(t).total - from25} s`);
  eq(t.queue.jobs.filter(j => j.type === 'action').map(j => j.path), ['pause', 'resume'], 'the gap is cut out (pause and resume queued)');
  t.stop(); t.queue.clear();
  /* quit offline: the pause waits in the queue; started online before it is sent: paused, no wrong message */
  t = make(); base = JSON.parse(JSON.stringify(t.snap)); run(t, 30); server.online = false; await t.beforeQuit(100); const tot25b = counter(t).total;
  clock += 300000; t = await again(t, true, base);
  eq([t.state, counter(t).total], ['paused', tot25b], 'quit offline, started online with the pause still queued: paused');
  run(t, 30); eq([counter(t).total, t.hb], [tot25b, { a: 0, i: 0 }], 'nothing is counted meanwhile');
  server.answer = () => Object.assign({}, base, { state: 'paused', label: 'Paused', running: null }); t.queue.paused = false; t.queue.kick(0); await flush();
  eq([t.state, t.queue.size, t.notices], ['paused', 0, []], 'after it was sent: paused, no notice about another device');
  t.stop();

  /* 26. the last heartbeat, a Pause and a Resume reach the server in the order they happened, also when the first is slow */
  t = make(); run(t, 30); server.answer = null;
  const direct = t.api.post.bind(t.api); let slowBeat = 1;
  t.api.post = async (p, j, o) => { if (p === 'heartbeat' && slowBeat-- > 0) await wait(120); if (p === 'pause') await wait(60); return direct(p, j, o); };
  t.action('pause'); clock += 2000; await t.action('resume'); await flush();
  eq(server.log.map(r => r.path), ['heartbeat', 'pause', 'resume'], 'slow heartbeat, then Pause and Resume: sent in order');
  eq(t.state, 'tracking', 'and tracking'); t.stop();
  /* the heartbeat fails on the way: it goes into the queue first and the Pause behind it */
  t = make(); run(t, 30); server.online = false; await t.action('pause'); await flush();
  eq(t.queue.jobs.map(j => j.path), ['heartbeat', 'pause'], 'offline: heartbeat queued before the Pause'); t.queue.clear(); t.stop();
  /* refused by the server: the counter goes on from where it was, no jump */
  t = make(); run(t, 30); const c26 = counter(t).total;
  t.api.post = async p => { if (p === 'pause') { clock += 20000; t.lastTick = clock; throw new ApiError('The day is locked.', 422); } return { ok: true }; };
  await t.action('pause'); eq([t.state, counter(t).total], ['tracking', c26 + 20], 'refused Pause: still tracking, the counter has not lost the time'); t.stop();

  /* 27. time tracking switched off (or the role may not track) while tracking: stops here with the reason, once, and Start works later */
  t = make(); run(t, 30); const said = []; t.flash = (m, k) => said.push([m, k]);
  const off27 = new ApiError('Your role is not allowed to track time.', 403, { code: 'forbidden' }), realReq = t.api.request.bind(t.api);
  t.api.request = async () => { throw off27; };
  run(t, 40); await flush(); await t.refreshState(); run(t, 120); await flush();
  eq([t.state, t.localTracking, said], ['stopped', false, [['Your role is not allowed to track time. Tracking has stopped.', 'error']]], '403 forbidden: stopped and told once');
  const c27 = counter(t); run(t, 60); eq([c27.ticking, counter(t).total], [false, c27.total], 'nothing counts afterwards'); ok(t.signedIn, 'still signed in');
  t.api.request = realReq; await t.action('resume'); eq(t.state, 'tracking', 'allowed again: Resume works'); t.stop();

  /* 28. sign-out sends what still waits; an answer that comes after the queue was emptied changes nothing in the next session */
  t = make(); run(t, 30); t.queue.paused = true; t.queue.add({ type: 'activity', path: 'activity', json: { slots: [{ slot_start: iso(clock), slot_seconds: 60, active_seconds: 30 }] } }); t.queue.paused = false;
  await t.signOut(); await flush();
  ok(server.log.some(r => r.path === 'activity') && server.log[server.log.length - 1].path === 'logout', 'sign-out: waiting activity sent, then the logout'); t.stop();
  t = make(); run(t, 5); let refuse; const evs = []; t.queue.on('done', j => evs.push(j.path)); t.queue.on('unauthorized', () => evs.push('401'));
  t.api.request = () => new Promise((res, rej) => { refuse = () => rej(new ApiError('Signed out.', 401)); });
  t.queue.add({ type: 'activity', path: 'activity', json: { slots: [] } }); await flush(); t.queue.clear(); refuse(); await flush();
  eq([evs, t.queue.paused, t.signedIn], [[], false, true], 'a 401 for a job of the session before is ignored'); t.stop();

  /* 29. due while offline: the full refresh and the update check run soon after the connection is back, not hours later */
  t = make(); run(t, 5); t.offline = true; t.nextBoot = t.nextUpdate = clock; t.nextState = Infinity; run(t, 60);
  eq(server.log.filter(r => ['bootstrap', 'version'].includes(r.path)).length, 0, 'offline: neither is tried'); t.offline = false; t.refreshBoot = async () => { server.log.push({ path: 'bootstrap' }); }; run(t, 95); await flush();
  eq(['bootstrap', 'version'].map(p => server.log.filter(r => r.path === p).length), [1, 1], 'both within 90 seconds after the connection is back');
  t.stop(); }

main().catch(e => { bad++; console.error('FAIL ' + (e && e.stack || e)); }).then(() => {
  global.Date = RealDate;
  try { fs.rmSync(tmp, { recursive: true, force: true }); } catch (e) { /* temp */ }
  console.log(`tracker off checks (pause, offline, quit, shutdown, sleep, lock, sign-out, idle, meeting, pomodoro, update schedule, two computers): ${n - bad}/${n} OK`);
  process.exit(bad ? 1 : 0); });
