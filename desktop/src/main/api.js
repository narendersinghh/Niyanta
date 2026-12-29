'use strict';
/* HTTP client for the Niyanta Tracker API (modules/Attendance/AGENT_API.md). Uses Electron's network stack (net.request),
   so system proxies and certificate stores apply; certificate errors are never ignored (main.js). Every request carries the
   device token and the app version. Redirects are followed only within the workspace's own origin, so the token never
   travels to another site; responses are capped in size and time. */
const { net, app } = require('electron');
const crypto = require('crypto');
const { sameOrigin } = require('./guard');

const MAX_JSON = 4 * 1048576;
const MAX_REDIRECTS = 5;

class ApiError extends Error {
  constructor(message, status, body) {
    super(message);
    this.status = status || 0;
    this.body = body || {};
    this.code = (body && body.code) || null;
    /* no answer from Niyanta: network down, DNS, TLS, timeout, or something in between (firewall, proxy, Wi-Fi login page, hosting
       firewall) answered instead (foreign): kept and retried, never thrown away as if the workspace had refused it */
    this.offline = (!status && !['input', 'redirect'].includes(this.code)) || !!(body && body.foreign); }
  get retryable() { return this.offline || this.status === 408 || this.status === 429 || this.status >= 500; } }

/**
 * The exact network error (Chromium's net::ERR_ code, or Node's error code) and what to do about it, for messages people see.
 * netError(e) → {code, hint}; netMessage(e) → "Cannot reach your workspace: <hint> (<code>)".
 */
const NET_HINTS = [
  [/ERR_CERT_DATE_INVALID/, 'the date or time on this computer is wrong. Correct it in Windows Settings › Time & language, then try again'],
  [/ERR_CERT_|ERR_SSL_|ERR_BAD_SSL|ERR_CERTIFICATE/, 'the secure connection was rejected. Antivirus "HTTPS / web scanning" or a company proxy is intercepting it: allow Niyanta Tracker or your workspace address there'],
  [/ERR_PROXY|ERR_TUNNEL_CONNECTION_FAILED|ERR_MANDATORY_PROXY|ERR_PAC_/, 'the proxy set on this computer refused the connection. Check Windows Settings › Network › Proxy'],
  [/ERR_NAME_NOT_RESOLVED|ERR_NAME_RESOLUTION_FAILED|ENOTFOUND|EAI_AGAIN/, 'the workspace address could not be found (DNS). Check the address and your internet connection'],
  [/ERR_INTERNET_DISCONNECTED|ERR_NETWORK_CHANGED|ERR_ADDRESS_UNREACHABLE|ENETUNREACH/, 'this computer is not connected to the internet'],
  [/ERR_NETWORK_ACCESS_DENIED|ERR_BLOCKED_BY_|EACCES/, 'a firewall or security app on this computer is blocking Niyanta Tracker. Allow it in Windows Security › Firewall and in your antivirus'],
  [/ERR_CONNECTION_REFUSED|ERR_CONNECTION_RESET|ERR_CONNECTION_CLOSED|ERR_CONNECTION_ABORTED|ERR_CONNECTION_FAILED|ERR_EMPTY_RESPONSE|ECONNRESET|ECONNREFUSED/, 'the connection was cut off. A firewall, antivirus or VPN on this computer may be blocking Niyanta Tracker'],
  [/ERR_CONNECTION_TIMED_OUT|ERR_TIMED_OUT|ETIMEDOUT/, 'the connection timed out. A firewall, antivirus or VPN may be blocking Niyanta Tracker, or the network is very slow']];
function netError(e) {
  const raw = String((e && (e.message || e.code)) || e || '');
  const code = (raw.match(/net::ERR_[A-Z0-9_]+/) || raw.match(/\bE[A-Z]{3,}\b/) || [raw.slice(0, 80) || 'unknown'])[0];
  const hit = NET_HINTS.find(([re]) => re.test(code));
  return { code, hint: hit ? hit[1] : 'check your internet connection' }; }
function netMessage(e) { const { code, hint } = netError(e); return `Cannot reach your workspace: ${hint}. (Error: ${code})`; }
let lastNet = { code: '', at: 0 }; let lastText = ''; const pendingNet = new Map();
/** Network failures since the last time the workspace answered (sent to its error log once it does), and clears them. */
function takeNetFailures() { const out = [...pendingNet.values()]; pendingNet.clear(); return out; }
/** The last network failure as shown to people (for the offline banner). */
function lastNetText() { return lastText; }
/** Local log line for a network failure (once per code every 10 minutes, so an offline day does not fill the log). */
function logNet(url, e, text) {
  const { code } = text ? { code: String(e) } : netError(e); const now = Date.now();
  lastText = text || netMessage(e);
  const f = pendingNet.get(code) || { code, message: lastText, first: new Date(now).toISOString(), count: 0 };
  f.count++; f.last = new Date(now).toISOString(); pendingNet.set(code, f);
  if (pendingNet.size > 5) pendingNet.delete(pendingNet.keys().next().value);
  if (code === lastNet.code && now - lastNet.at < 600000) return;
  lastNet = { code, at: now };
  try { require('./errors').log(`network: ${code} on ${String(url).replace(/[?#].*$/, '')} (${String(e && e.message || e).slice(0, 200)})`); } catch (x) { /* logging never breaks a request */ } }

function normaliseUrl(input) {
  let u = String(input || '').trim();
  if (!u) throw new ApiError('Enter your workspace address, for example https://team.example.com', 0, { code: 'input' });
  if (/^[a-z][a-z0-9+.-]*:/i.test(u) && !/^https?:\/\//i.test(u)) throw new ApiError('Use an https:// address for your workspace.', 0, { code: 'input' });
  if (!/^https?:\/\//i.test(u)) u = 'https://' + u;
  let parsed;
  try { parsed = new URL(u); } catch (e) { throw new ApiError('That workspace address does not look right.', 0, { code: 'input' }); }
  if (parsed.protocol !== 'https:' && !['localhost', '127.0.0.1', '::1', '[::1]'].includes(parsed.hostname)) {
    throw new ApiError('Use an https:// address so your password and screenshots are encrypted in transit.', 0, { code: 'input' }); }
  if (parsed.username || parsed.password) throw new ApiError('The workspace address must not contain a user name or password.', 0, { code: 'input' });
  parsed.hash = ''; parsed.search = '';
  return parsed.toString().replace(/\/+$/, '') + '/'; }

function multipart(fields, file) {
  const boundary = '----niyanta' + crypto.randomBytes(12).toString('hex');
  const parts = [];
  const clean = s => String(s).replace(/[\r\n"]/g, '');
  for (const [k, v] of Object.entries(fields || {})) {
    if (v === undefined || v === null) continue;
    parts.push(Buffer.from(`--${boundary}\r\nContent-Disposition: form-data; name="${clean(k)}"\r\n\r\n${v}\r\n`)); }
  if (file) {
    parts.push(Buffer.from(`--${boundary}\r\nContent-Disposition: form-data; name="${clean(file.field)}"; filename="${clean(file.name)}"\r\nContent-Type: ${clean(file.type)}\r\n\r\n`));
    parts.push(file.data);
    parts.push(Buffer.from('\r\n')); }
  parts.push(Buffer.from(`--${boundary}--\r\n`));
  return { body: Buffer.concat(parts), type: `multipart/form-data; boundary=${boundary}` }; }

function userAgent() { return `NiyantaTracker/${app.getVersion()} (${process.platform}; ${process.arch})`; }

/**
 * One HTTP request through Electron's network stack. Resolves {status, headers, res, req} when the response headers are in
 * (the body is still streaming from `res`); rejects with an ApiError (offline) on network errors, on the connect timeout
 * and on a redirect that leaves the origin of `url`. Same-origin redirects are followed (at most MAX_REDIRECTS).
 */
function rawRequest(url, { method = 'GET', headers = {}, body, timeout = 20000 } = {}) {
  return new Promise((resolve, reject) => {
    let done = false; let hops = 0;
    const req = net.request({ url, method, redirect: 'manual', cache: 'no-store', useSessionCookies: false });
    const timer = setTimeout(() => { fail(new ApiError(`The workspace did not answer within ${Math.round(timeout / 1000)} seconds. (Error: timeout)`, 0, { code: 'timeout' })); req.abort(); }, timeout);
    const fail = err => { if (done) return; done = true; clearTimeout(timer); reject(err); };
    for (const [k, v] of Object.entries(headers)) if (v !== undefined && v !== null) req.setHeader(k, String(v));
    req.on('redirect', (status, _m, to) => {
      if (sameOrigin(url, to) && ++hops <= MAX_REDIRECTS) { req.followRedirect(); return; }
      req.abort();
      fail(new ApiError(hops > MAX_REDIRECTS ? 'The workspace redirects too many times.' : 'The workspace redirects to another site. Enter the final address of your workspace.', 0, { code: 'redirect', detail: String(to).slice(0, 200) })); });
    req.on('error', e => { logNet(url, e); fail(new ApiError(netMessage(e), 0, { detail: String(e && e.message || e).slice(0, 200), net: netError(e).code })); });
    req.on('response', res => {
      if (done) { res.resume(); return; }
      done = true; clearTimeout(timer);
      const h = {};
      for (const [k, v] of Object.entries(res.headers || {})) h[k.toLowerCase()] = Array.isArray(v) ? v.join(', ') : String(v);
      resolve({ status: res.statusCode, headers: h, res, req }); });
    if (body !== undefined && body !== null) req.write(body);
    req.end(); }); }

/** The whole body as a Buffer, at most `max` bytes, within `timeout` ms; otherwise the request is aborted and it rejects. */
function readBody(r, max, timeout = 20000) {
  return new Promise((resolve, reject) => {
    const chunks = []; let size = 0; let done = false;
    const finish = (err, out) => { if (done) return; done = true; clearTimeout(timer); if (err) { try { r.req.abort(); } catch (e) { /* already closed */ } reject(err); } else resolve(out); };
    const timer = setTimeout(() => finish(new ApiError(`The workspace stopped answering after ${Math.round(timeout / 1000)} seconds. (Error: timeout)`, 0, { code: 'timeout' })), timeout);
    r.res.on('data', c => { size += c.length; if (size > max) return finish(new ApiError('The server sent an answer that is too large.', r.status, { code: 'too_large' })); chunks.push(c); });
    r.res.on('end', () => finish(null, Buffer.concat(chunks)));
    r.res.on('error', e => finish(new ApiError(`The connection was interrupted. (Error: ${netError(e).code})`, 0, { detail: String(e && e.message || e).slice(0, 200) })));
    r.res.on('aborted', () => finish(new ApiError('The connection was interrupted.', 0, { code: 'aborted' }))); }); }

/**
 * The server's clock minus this computer's (ms) after an answer whose `server` time (ms, whole seconds) was taken between
 * `sentAt` and `gotAt` on this computer's clock. The known offset stays while it explains the answer (2 s of tolerance), so
 * a slow answer never moves it back and forth; a clock that is right gives 0. Whole seconds; null = nothing known yet.
 */
function clockSkew(known, server, sentAt, gotAt) {
  if (!Number.isFinite(server) || gotAt < sentAt) return known;
  const fits = off => server - off >= sentAt - 2000 && server - off <= gotAt + 2000;
  if (known && fits(known)) return known;
  return fits(0) ? 0 : Math.round((server > gotAt ? server - gotAt : server - sentAt) / 1000) * 1000; }

class Api {
  constructor() { this.base = null; this.token = null; this.skew = null; /* ms the server's clock is ahead of this computer's (clockSkew) */ }
  configure(base, token) { this.base = base ? normaliseUrl(base) : null; this.token = token || null; }

  headers(auth = true) {
    const h = { Accept: 'application/json', 'X-App-Version': app.getVersion(), 'User-Agent': userAgent() };
    if (auth && this.token) { h.Authorization = 'Bearer ' + this.token; h['X-Agent-Token'] = this.token; }
    return h; }

  async request(method, path, { json, form, file, timeout = 20000, auth = true } = {}) {
    if (!this.base) throw new ApiError('Not connected to a workspace.', 0, { code: 'input' });
    const headers = this.headers(auth);
    let body;
    if (file || form) { const m = multipart(form, file); body = m.body; headers['Content-Type'] = m.type; }
    else if (json !== undefined) { body = JSON.stringify(json); headers['Content-Type'] = 'application/json'; }
    const url = this.base + 'api/agent/' + String(path).replace(/^\/+/, '');
    const sentAt = Date.now();
    const r = await rawRequest(url, { method, headers, body, timeout });
    const gotAt = Date.now();
    const text = (await readBody(r, MAX_JSON, timeout)).toString('utf8');
    let data = null;
    try { data = text ? JSON.parse(text) : {}; } catch (e) { data = null; }
    const bad = r.status < 200 || r.status >= 300;
    /* not Niyanta's answer (an HTML page, or an error without Niyanta's message): something between this computer and the
       workspace answered. Treated like no connection (status 0, offline): the data stays queued and is sent later. */
    if (r.status < 500 && (data === null || (bad && r.status !== 408 && r.status !== 429 && !(data && typeof data.error === 'string')))) {
      /* the hosting CDN's own firewall (Hostinger: server hcdn / x-hcdn-request-id) refused the request before it reached Niyanta,
         usually because the address it came from (a free VPN exit, a shared mobile address) has a bad reputation */
      const cdn = !!(r.headers['x-hcdn-request-id'] || /hcdn|cloudflare/i.test(r.headers.server || '')) && r.status === 403;
      const code = cdn ? 'HTTP_403_HOSTING_FIREWALL' : `HTTP_${r.status}${data === null ? '_PAGE' : ''}`;
      const msg = cdn ? `Cannot reach your workspace: the hosting firewall refused the address this computer connects from. This happens with free VPNs and some shared networks. Turn the VPN off or switch its location; tracking data is kept and sent when it gets through. (Error: ${code})` : r.status === 404 && !this.token ? 'This address is not a Niyanta workspace (or time tracking is not installed).' : `Cannot reach your workspace: something between this computer and the server (firewall, antivirus, proxy, a Wi-Fi login page or the hosting firewall) answered instead of Niyanta. Tracking data is kept and sent when it gets through. (Error: ${code})`;
      logNet(url, code, msg);
      throw new ApiError(msg, 0, { code: 'not_json', foreign: true, http: r.status, detail: text.slice(0, 200) }); }
    if (!data || typeof data !== 'object' || Array.isArray(data)) data = {};
    if (bad || data.ok === false) throw new ApiError(typeof data.error === 'string' ? data.error.slice(0, 300) : `Request failed (HTTP ${r.status}).`, r.status, data);
    this.skew = clockSkew(this.skew, Date.parse(data.server_time || (data.state && data.state.server_time) || ''), sentAt, gotAt);
    return data; }

  get(path, opts) { return this.request('GET', path, opts); }
  post(path, json, opts) { return this.request('POST', path, Object.assign({ json }, opts)); } }

module.exports = { Api, ApiError, netError, netMessage, lastNetText, takeNetFailures, normaliseUrl, clockSkew, rawRequest, readBody, userAgent, MAX_REDIRECTS };
