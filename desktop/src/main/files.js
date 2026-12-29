'use strict';
/* Safe file writes for the store and the offline queue (no Electron needed). */
const fs = require('fs');
const path = require('path');

/** Sleep without the event loop (only between rename retries, a few ms). */
function pause(ms) { try { Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms); } catch (e) { /* no wait */ } }

/** Write `text` to `f` atomically when possible; returns true when it is on disk. */
function writeFile(f, text) {
  fs.mkdirSync(path.dirname(f), { recursive: true, mode: 0o700 });
  const tmp = f + '.tmp';
  try {
    fs.writeFileSync(tmp, text, { mode: 0o600 });
    for (let i = 0; i < 6; i++) {
      try { fs.renameSync(tmp, f); return true; }
      catch (e) { if (!['EPERM', 'EBUSY', 'EACCES', 'ENOTEMPTY', 'EEXIST'].includes(e.code) || i === 5) throw e; pause(15 * (i + 1)); } } }
  catch (e) {
    /* the rename keeps failing (the file is held open): write in place, a plain write is allowed while another reader has it */
    try { fs.writeFileSync(f, text, { mode: 0o600 }); try { fs.rmSync(tmp, { force: true }); } catch (x) { /* left over */ } return true; }
    catch (x) { console.error('store: write failed', f, x.code || x.message); return false; } }
  return false; }

module.exports = { writeFile };
