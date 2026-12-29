'use strict';
/* Offline queue: everything that must reach the server (tracking actions, heartbeats with idle spans, activity slots,
   screenshots, error reports) goes through here. Jobs are persisted to userData/queue.json (mode 600); screenshots are
   files in userData/pending (mode 600, AES-256-GCM with a key kept in the OS keychain, see store.js), deleted as soon as
   they are uploaded, at most MAX_SHOTS / MAX_SHOT_BYTES / 24 h (oldest first). Tracking jobs (actions, heartbeats, idle)
   are sent first, in their own order, so a Pause never waits behind a screenshot or activity upload the server keeps
   failing; everything else follows in order. Retried with exponential backoff and jitter while the network or the server
   is unavailable. */
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { EventEmitter } = require('events');
const { app } = require('electron');
const guard = require('./guard');
const { writeFile } = require('./files');

const MAX_JOBS = 2000;
const MAX_AGE_MS = 24 * 3600 * 1000;
const MAX_SHOTS = 400;
const MAX_SHOT_BYTES = 120 * 1048576;
const GAP_MS = 120000;
const MAX_SLOTS = 200;
/** Job types that change or extend the tracked time: sent before everything else. */
const TRACKING = new Set(['action', 'heartbeat', 'idle']);

/** Does heartbeat b follow on from heartbeat a (the seconds b covers start no later than 2 minutes after a was sent)? */
function contiguous(a, b) {
  if (!a.at || !b.at) return true;
  return Date.parse(b.at) - (b.active_seconds + b.idle_seconds) * 1000 - Date.parse(a.at) <= GAP_MS; }

const rmQuiet = p => { if (p) { try { fs.rmSync(p, { force: true }); } catch (e) { /* already gone */ } } };

class Queue extends EventEmitter {
  constructor(api, opts = {}) {
    super();
    this.api = api;
    this.dir = path.join(app.getPath('userData'), 'pending');
    this.file = path.join(app.getPath('userData'), 'queue.json');
    this.keyFn = opts.key || (() => require('./store').getQueueKey());
    this.jobs = [];
    this.running = false;
    this.timer = null;
    this.failures = 0;
    this.paused = false;
    this.online = true;
    this.flushing = false;
    this.abortFlush = null;
    try { const j = JSON.parse(fs.readFileSync(this.file, 'utf8')); this.jobs = Array.isArray(j) ? j.filter(x => x && typeof x === 'object' && typeof x.type === 'string' && typeof x.path === 'string') : []; } catch (e) { this.jobs = []; }
    /* only files that belong to a queued screenshot may stay in pending/: anything else (a crash between the write and the
       persist, an old plain .jpg) is deleted */
    this.sweep(); }

  key() { try { return this.keyFn(); } catch (e) { return null; } }

  sweep() {
    try {
      if (!fs.existsSync(this.dir)) return;
      const keep = new Set(this.jobs.map(j => j.filePath && path.basename(j.filePath)).filter(Boolean));
      for (const name of fs.readdirSync(this.dir)) if (!keep.has(name)) rmQuiet(path.join(this.dir, name));
    } catch (e) { /* best effort */ } }

  /** Written like the store's files: mode 600, retried and then written in place when Windows has the old file open. */
  persist() { try { writeFile(this.file, JSON.stringify(this.jobs)); } catch (e) { console.error('queue persist failed', e); } }

  get size() { return this.jobs.length; }
  get pendingShots() { return this.jobs.filter(j => j.type === 'screenshot').length; }

  /**
   * Add a job. Consecutive heartbeats are merged so a long offline period stays one small request: the merged beat keeps the
   * newest time (`at`), the summed seconds and all idle spans, so the server still sees one continuous stretch. A beat that
   * does not follow on from the previous one (the app was not running in between) is kept separate, so the server can see
   * that gap. Consecutive activity reports are merged into one batch (up to 200 slots).
   */
  add(job) {
    job = Object.assign({ id: crypto.randomBytes(6).toString('hex'), createdAt: Date.now(), tries: 0 }, job);
    const last = this.jobs[this.jobs.length - 1];
    if (job.type === 'heartbeat' && last && last.type === 'heartbeat' && !this.running && contiguous(last.json, job.json)) {
      last.json.active_seconds += job.json.active_seconds;
      last.json.idle_seconds += job.json.idle_seconds;
      if (job.json.at) last.json.at = job.json.at;
      if (job.json.idle_spans) last.json.idle_spans = (last.json.idle_spans || []).concat(job.json.idle_spans);
      /* activity slots carried by the beats: past MAX_SLOTS the earlier ones go on as their own activity report */
      if (job.json.slots) { const sl = (last.json.slots || []).concat(job.json.slots); if (sl.length > MAX_SLOTS) { this.jobs.push(Object.assign({}, job, { id: crypto.randomBytes(6).toString('hex'), type: 'activity', path: 'activity', json: { slots: last.json.slots } })); last.json.slots = job.json.slots; } else last.json.slots = sl; }
      /* why it was queued: no internet in any part wins (the smaller allowance); a live beat adds no reason */
      const why = [last.json.offline, job.json.offline];
      if (why.includes('network')) last.json.offline = 'network'; else if (why.includes('server')) last.json.offline = 'server'; }
    else if (job.type === 'activity' && last && last.type === 'activity' && (!this.running || this.jobs.length > 1) && last.json.slots.length + job.json.slots.length <= MAX_SLOTS) last.json.slots = last.json.slots.concat(job.json.slots);
    else this.jobs.push(job);
    this.trim();
    this.persist();
    this.emit('change');
    this.kick();
    return job; }

  /** Encrypt the screenshot, store it on disk (mode 600) and queue the upload. Without a usable key nothing is stored. */
  addScreenshot(buffer, form) {
    const key = this.key();
    if (!key) { this.emit('dropped', { type: 'screenshot', path: 'screenshot' }, 'no-key'); return null; }
    fs.mkdirSync(this.dir, { recursive: true, mode: 0o700 });
    const filePath = path.join(this.dir, Date.now() + '-' + crypto.randomBytes(4).toString('hex') + '.enc');
    fs.writeFileSync(filePath, guard.encrypt(key, buffer), { mode: 0o600 });
    return this.add({ type: 'screenshot', path: 'screenshot', form, filePath, bytes: buffer.length }); }

  trim() {
    const now = Date.now();
    const drop = (j, why) => { rmQuiet(j.filePath); this.emit('dropped', j, why); };
    this.jobs = this.jobs.filter(j => { const keep = now - j.createdAt < MAX_AGE_MS; if (!keep) drop(j, 'expired'); return keep; });
    const shots = this.jobs.filter(j => j.type === 'screenshot');
    let bytes = shots.reduce((n, j) => n + (+j.bytes || 0), 0);
    while (shots.length > MAX_SHOTS || (bytes > MAX_SHOT_BYTES && shots.length > 1)) { const j = shots.shift(); bytes -= +j.bytes || 0; drop(j, 'over-limit'); this.jobs.splice(this.jobs.indexOf(j), 1); }
    /* over the limit: the oldest job that is not a tracking action goes first (a queued Pause is kept to the end) */
    while (this.jobs.length > MAX_JOBS) { const i = this.jobs.findIndex(j => j.type !== 'action'); drop(this.jobs.splice(i >= 0 ? i : 0, 1)[0], 'over-limit'); } }

  clear() {
    for (const j of this.jobs) rmQuiet(j.filePath);
    this.jobs = [];
    this.persist();
    this.sweep();
    this.emit('change'); }

  /** Remove queued screenshots (consent revoked or monitoring switched off). */
  dropScreenshots() {
    const before = this.jobs.length;
    this.jobs = this.jobs.filter(j => { if (j.type === 'screenshot') { rmQuiet(j.filePath); return false; } return true; });
    if (before !== this.jobs.length) { this.persist(); this.emit('change'); } }

  /**
   * Send everything now (quitting with unsynced data): retries every 2 s instead of the normal backoff. Resolves
   * {done, left} when the queue is empty, after `ms`, on a sign-out (401) or when abort() is called (the jobs stay queued
   * and persisted for the next start). onProgress(left) runs on every change.
   */
  flush(ms = 60000, onProgress = () => {}) {
    if (!this.jobs.length) return Promise.resolve({ done: true, left: 0 });
    return new Promise(resolve => {
      const finish = () => {
        if (!this.flushing) return;
        this.flushing = false; clearTimeout(timer); this.off('change', change); this.off('unauthorized', finish); this.abortFlush = null;
        this.persist();
        resolve({ done: !this.jobs.length, left: this.jobs.length }); };
      const change = () => { onProgress(this.jobs.length); if (!this.jobs.length) finish(); };
      const timer = setTimeout(finish, ms);
      this.flushing = true; this.abortFlush = finish;
      this.on('change', change); this.on('unauthorized', finish);
      this.paused = false; this.failures = 0;
      this.kick(0); }); }

  /** Resolves true once the job with this id has left the queue (sent, or refused for good), false after `ms`. */
  sent(id, ms = 5000) {
    if (!this.jobs.some(j => j.id === id)) return Promise.resolve(true);
    return new Promise(resolve => {
      const done = v => { clearTimeout(timer); this.off('change', check); resolve(v); };
      const check = () => { if (!this.jobs.some(j => j.id === id)) done(true); };
      const timer = setTimeout(() => done(false), ms);
      this.on('change', check); }); }

  /** The job to send next: the oldest tracking job, else the oldest job. */
  next() { return this.jobs.find(j => TRACKING.has(j.type)) || this.jobs[0]; }

  pause() { this.paused = true; }
  resume() { this.paused = false; this.kick(); }

  kick(delay = 0) {
    if (this.timer) { clearTimeout(this.timer); this.timer = null; }
    this.timer = setTimeout(() => { this.timer = null; this.run(); }, delay); }

  /** Reported after every attempt (the tracker keeps its own offline flag in step with it, whatever set that flag). */
  setOnline(on) { this.online = on; this.emit('online', on); }

  /** The network or the server is back (another request got an answer, the network came up, the computer woke): send now
      instead of waiting out a backoff of up to 5 minutes. */
  /* after the server itself failed (busy, too many connections) every app hears it is back at about the same moment, so
     each waits a random 0-30 s first (after a network outage: at once) instead of all retrying in the same second */
  nudge() { if (this.jobs.length && !this.running && !this.paused && (this.failures || !this.online)) { const busy = this.busy; this.failures = 0; this.kick(busy && !this.flushing ? Math.random() * 30000 : 0); } }

  /** Current retry delay: 3 s doubling up to 5 min (from 15 s when the server answered busy / 5xx), spread over 50-150% so many
      clients do not retry in step; 2 s while flushing. */
  backoff() { return this.flushing ? 2000 : Math.min(300000, Math.max(this.busy ? 15000 : 0, 3000 * Math.pow(2, Math.min(this.failures, 7)))) * (0.5 + Math.random()); }

  async run() {
    if (this.running || this.paused || !this.jobs.length) return;
    this.running = true;
    try {
      while (this.jobs.length && !this.paused) {
        const job = this.next();
        const drop = () => { const i = this.jobs.indexOf(job); if (i >= 0) this.jobs.splice(i, 1); };
        /* emptied while this job was on its way (sign-out): its answer says nothing about what is queued now */
        const gone = () => !this.jobs.includes(job);
        try {
          const res = await this.send(job);
          if (gone()) continue;
          drop();
          rmQuiet(job.filePath);
          this.failures = 0; this.busy = false;
          this.setOnline(true);
          this.persist();
          this.emit('done', job, res);
          this.emit('change');
        } catch (err) {
          if (gone()) continue;
          if (err.status === 401) { this.paused = true; this.emit('unauthorized', err); break; }
          if (err.retryable) {
            job.tries++;
            this.failures++;
            this.busy = !err.offline;
            this.setOnline(!err.offline);
            this.persist();
            if (job.tries === 5) this.emit('stuck', job, err);
            this.kick(this.backoff());
            break; }
          /* 4xx rule violation: the server refused this job for good (e.g. consent revoked); drop it and tell the app */
          drop();
          rmQuiet(job.filePath);
          this.persist();
          this.emit('rejected', job, err);
          this.emit('change'); } }
    } finally { this.running = false; } }

  async send(job) {
    if (job.type === 'screenshot') {
      let data;
      try {
        const blob = fs.readFileSync(job.filePath);
        if (guard.isEncrypted(blob)) { const key = this.key(); if (!key) return { skipped: true }; data = guard.decrypt(key, blob); }
        else data = blob; }
      catch (e) { return { skipped: true }; }
      return this.api.request('POST', job.path, { form: job.form, file: { field: 'screenshot', name: path.basename(job.filePath, path.extname(job.filePath)) + '.jpg', type: 'image/jpeg', data }, timeout: 60000 }); }
    return this.api.request(job.method || 'POST', job.path, { json: job.json, auth: job.auth !== false }); } }

module.exports = { Queue, MAX_SHOTS, MAX_SHOT_BYTES, MAX_JOBS, MAX_AGE_MS, TRACKING };
