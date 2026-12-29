/*
 * How messages are shown to people: one short line and, when there is more to say, a "Details" popup. Pure (no Electron, no
 * DOM): the renderer loads it as a plain script (window.NyNotices), scripts/status-check.js through require().
 *   info  (blue)   something happened, nothing to do
 *   warn  (orange) the app keeps working, but something needs attention or time was not counted
 *   error (red)    something the person asked for did not work
 * describe(text, kind, opts) -> {kind, title, detail: [paragraphs], steps: [..], code}; the texts are plain, the caller escapes.
 * opts.signin: on the sign-in screen, where an unreachable workspace blocks the person (error instead of warn).
 */
(function (root, factory) { if (typeof module === 'object' && module.exports) module.exports = factory(); else root.NyNotices = factory(); }(typeof self !== 'undefined' ? self : this, function () {
  'use strict';
  const MAX = 64;
  const SAVED = 'Your actions are saved on this computer and are sent by themselves when the connection is back.';
  const NOT_COUNTED = 'If you were working then, add the time by hand on the Time Tracking page.';
  const AGAIN = ['Open your Niyanta workspace in the browser and check that you can sign in there.', 'Come back here and choose Sign in with your browser.'];
  const NET = ['Check that your workspace opens in the browser.', 'If it does, allow Niyanta Tracker in your firewall, antivirus and VPN.'];
  const up = s => s ? s[0].toUpperCase() + s.slice(1) : s;
  const dot = s => { s = String(s || '').trim(); return !s || /[.!?]$/.test(s) ? s : s + '.'; };
  const W = (title, detail, steps) => ({ kind: 'warn', title, detail, steps });
  const I = (title, detail, steps) => ({ kind: 'info', title, detail, steps });
  const E = (title, detail, steps) => ({ kind: 'error', title, detail, steps });

  /* refused while the app was tracking (tracker.js denied()) */
  const HALT = t => /Tracking has stopped/.test(t) ? ' Tracking on this computer has stopped.' : '';

  /* [pattern, (match, opts) => message]; the first match wins */
  const RULES = [
    [/^Could not check for updates: (.*)$/s, m => W('Could not check for updates', [dot(split(m[1]).text), 'The app keeps working and checks again by itself.'])],
    [/^Tracking was interrupted: .*?over (\d+) minutes/s, (m, o, t) => W('Tracking was interrupted', [`No contact with your workspace for over ${m[1]} minutes: no internet, a blocked connection, or the computer was asleep.`, 'Tracking runs again, but that time is not counted. ' + NOT_COUNTED].concat((/Last problem: (.*)$/s.exec(t) || [])[1] ? ['Last problem: ' + dot(split(/Last problem: (.*)$/s.exec(t)[1]).text.replace(/^Cannot reach your workspace: /, ''))] : []), ['Keep the computer awake while you work.', 'If it happens often while you are online, allow Niyanta Tracker in your firewall, antivirus and VPN.'])],
    [/^Cannot reach your workspace: (.*?)\.?\s*(?:\(Error: .*)?$/s, (m, o) => (o.signin ? E : W)('Cannot reach your workspace', [dot(up(m[1]))].concat(o.signin ? [] : [SAVED]), NET)],
    [/^The workspace (?:did not answer within|stopped answering after) (\d+) seconds/, (m, o) => (o.signin ? E : W)('Your workspace is slow to answer', [`It did not answer within ${m[1]} seconds. The internet may be slow or the server busy.`].concat(o.signin ? [] : [SAVED]), ['Wait a minute and try again.', 'If your workspace opens quickly in the browser, allow Niyanta Tracker in your antivirus and firewall.'])],
    [/^The connection was interrupted/, (m, o) => (o.signin ? E : W)('The connection was interrupted', ['The answer from your workspace was cut off.'].concat(o.signin ? [] : [SAVED]), ['Try again in a moment.'])],
    [/^No connection to your workspace\. Tracking can move/, () => W('Tracking cannot move while you are offline', ['Tracking runs on your other computer. To continue here, this computer has to reach your workspace.'], ['Check your internet connection.', 'Then choose Track on this computer instead again.'])],
    [/^Tracking stopped while this computer was asleep and the day changed/, () => I('A new day has started', ['Tracking stopped while this computer was asleep and the day changed. It continues in the new day.'])],
    [/^A new day has started/, () => I('A new day has started', ['Yesterday was closed at midnight. Tracking continues in the new day, nothing is lost.'])],
    [/^Your day was closed on another device/, () => I('Your day was closed on another device', ['The day was ended from the website or another computer, so this app stopped too.', 'Press Start to track again.'])],
    [/^Tracking was paused from another device/, () => I('Paused from another device', ['Tracking was paused from the website or another computer.', 'Press Resume to track on this computer.'])],
    [/^Niyanta Tracker was closed unexpectedly at (.*?)\. The time/, m => W(`The app closed by itself at ${m[1]}`, ['Tracking runs again on the same project. The time the app was not running is not counted.', NOT_COUNTED])],
    [/^Niyanta Tracker was not running since (.*?) \(.*Press (\w+) to continue/s, m => W(`Tracking stopped at ${m[1]}`, ['The computer was switched off or the app was closed, so tracking stopped at that time.', NOT_COUNTED], [`Press ${m[2]} to continue.`])],
    [/^Paused while this computer was asleep \(since (.*?)\)/, m => I(`Paused since ${m[1]}, computer asleep`, ['Time asleep is not counted. Tracking continues when you unlock the computer.'])],
    [/^This computer was asleep from (.*?) to (.*?)\. That time/, m => I(`Asleep ${m[1]} to ${m[2]}`, ['The computer was asleep, so this time is not counted. Tracking continues.', NOT_COUNTED])],
    [/^Paused while the computer was asleep/, () => I('Paused while the computer was asleep')],
    [/^Paused while the screen was locked/, () => I('Paused while the screen was locked')],
    [/^Meeting mode turned off after (\d+) minutes/, m => I('Meeting mode is off, activity counts again', [`Meeting mode turns off by itself after ${m[1]} minutes, so it is not left on by mistake.`, 'Still in the meeting? Turn it back on.'])],
    [/^Screen monitoring consent was revoked/, () => I('Screenshots are off', ['Your consent to screen monitoring was withdrawn. No more screenshots are taken, and those not sent yet were deleted from this computer.'])],
    [/^Niyanta Tracker (\S+) is available\. Click/, m => I(`Version ${m[1]} is available`)],
    [/^Updated to version (.*?)\.(?: (.*))?$/s, m => I(`Updated to version ${m[1]}`, m[2] ? [m[2]] : [])],
    [/^The update to (.*?) could not be installed automatically/, m => W(`Version ${m[1]} was not installed`, ['The automatic update did not work, so you still have the version you had. Tracking is not affected.'], ['Choose Download below.', 'Follow the installer to the end. It keeps your sign-in.'])],
    [/^Tracking moved to (.*?)\. This computer stopped/, m => I(`Tracking moved to ${m[1]}`, ['It runs there now, and this computer stopped tracking. Only one computer tracks at a time.'])],
    [/^Already connected to (.*?)( as .*)?\. To use another account/, m => I(`Already connected to ${m[1]}`, [`You are signed in${m[2] || ''}.`, 'To use another account, sign out in Settings first.'])],
    [/^Nothing came back from your browser/, () => W('The sign-in was not finished', ['Nothing came back from your browser within 10 minutes.'], ['Choose Try again.', 'Sign in on the page that opens and allow the browser to open Niyanta Tracker.'])],
    [/^Ignored a sign-in link/, () => W('That sign-in link was not used', ['It was not started from this app, so it was ignored to keep your account safe.'], ['If you just signed in, choose Sign in with your browser again.'])],
    [/^This sign-in (?:link|request).*expired|^This sign-in link was already used/, () => W('This sign-in link has expired', ['Each sign-in link works once and only for a few minutes.'], ['Choose Try again to get a new one.'])],
    [/^This sign-in link is not valid/, () => E('This sign-in link is not valid', ['The link is not complete or was changed.'], AGAIN)],
    [/^This sign-in was started on another computer/, () => W('This sign-in belongs to another computer', ['It was started on another computer or in another app.'], ['Choose Try again to sign in from here.'])],
    [/^Could not open your browser/, () => E('Could not open your browser', ['The app could not open the sign-in page.'], ['Check that a default browser is set on this computer.', 'Or choose Use email and password instead.'])],
    [/^Time tracking is turned off for this workspace/, (m, o, t) => E('Time tracking is turned off', ['It is turned off for your whole workspace.' + HALT(t)], ['Ask your administrator to turn it on in Settings.'])],
    [/^Your role is not allowed to track time/, (m, o, t) => E('Your role cannot track time', ['Your account may sign in, but its role has no time tracking.' + HALT(t)], ['Ask your administrator to allow it for your role.'])],
    [/^Too many sign-in attempts/, () => W('Too many attempts, wait 15 minutes', ['Sign-in is locked for a short time to protect your account.'], ['Wait 15 minutes and try again.', 'Forgot your password? Reset it on your workspace page.'])],
    [/^Your workspace did not allow the download/, () => W('The download was not allowed', ['Your workspace did not accept this sign-in for the download.'], ['Sign out in Settings and sign in again.', 'Then try the update again.'])],
    [/^macOS refused the automatic update/, () => W('macOS refused the automatic update', ['macOS did not accept the new version by itself. Your current version keeps working.'], ['Choose Download.', 'Drag it onto Applications and choose Replace.'])]];

  /** "text (Error: code)" -> {text, code} */
  function split(text) { const m = /^(.*?)\s*\(Error: ([^()]*)\)\.?\s*$/s.exec(String(text || '').trim()); return m ? { text: m[1], code: m[2] } : { text: String(text || '').trim(), code: '' }; }

  function describe(text, kind, opts) {
    const o = opts || {}, raw = String(text || '').replace(/\s+/g, ' ').trim(), s = split(raw), codeIn = (/\(Error: ([^()]*)\)/.exec(raw) || [])[1] || '';
    for (const [re, make] of RULES) { const m = re.exec(raw); if (m) { const r = make(m, o, raw); return { kind: r.kind, title: r.title, detail: r.detail || [], steps: r.steps || [], code: codeIn }; } }
    const k = kind === 'error' || kind === 'warn' ? kind : 'info';
    if (s.text.length <= MAX) return { kind: k, title: s.text, detail: [], steps: [], code: s.code };
    /* unknown and long: the first sentence when it is short, else its first words; the popup has all of it */
    const first = (/^.*?[.!?](?=\s|$)/.exec(s.text) || [''])[0];
    const title = first && first.length <= MAX ? first.replace(/\.$/, '') : s.text.slice(0, MAX - 8).replace(/\s+\S*$/, '') + '…';
    return { kind: k, title, detail: [s.text], steps: [], code: s.code }; }

  const more = n => !!(n && ((n.detail && n.detail.length) || (n.steps && n.steps.length) || n.code));
  return { describe, more, MAX }; }));
