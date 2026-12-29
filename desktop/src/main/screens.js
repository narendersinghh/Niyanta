'use strict';
/* Window geometry on the displays (pure, no Electron; checked by scripts/prefs-check.js). Rectangles are {x, y, width,
   height} in device-independent pixels, as Electron's screen module reports work areas. */

/** Overlap of two rectangles: {w, h} (0 when apart). */
const overlap = (a, b) => ({ w: Math.max(0, Math.min(a.x + a.width, b.x + b.width) - Math.max(a.x, b.x)), h: Math.max(0, Math.min(a.y + a.height, b.y + b.height) - Math.max(a.y, b.y)) });

/** The window's size limits on a work area: a small screen or a high Windows scaling (1366x768 at 150% leaves 911x464) gets a
    shorter window that fits instead of one whose title bar or buttons are outside the screen. */
function sizeFor(size, area) {
  const w = v => Math.min(v, area.width), h = v => Math.min(v, area.height);
  return Object.assign({}, size, { width: w(size.width), minWidth: w(size.minWidth), height: h(size.height), minHeight: h(size.minHeight) }); }

/**
 * The main window after a display change: unchanged (null) while at least a grab-able corner of it (80 x 60) is on some work
 * area; otherwise centred on `near` (the work area it overlaps most, or the primary one), no larger than that area. Taller
 * than that area, or the title bar above every screen: moved and shrunk to fit it.
 */
function fitWindow(b, areas, near) {
  if (!b || !Array.isArray(areas) || !areas.length) return null;
  const a = near || areas[0];
  if (areas.some(r => { const o = overlap(b, r); return o.w >= 80 && o.h >= 60; })) {
    const bar = { x: b.x, y: b.y, width: b.width, height: 30 };
    if (b.height <= a.height && areas.some(r => overlap(bar, r).h > 0 && overlap(bar, r).w > 0)) return null;
    const height = Math.min(b.height, a.height);
    return { x: b.x, y: Math.round(Math.min(Math.max(b.y, a.y), a.y + a.height - height)), width: b.width, height }; }
  const width = Math.min(b.width, a.width), height = Math.min(b.height, a.height);
  return { x: Math.round(a.x + (a.width - width) / 2), y: Math.round(a.y + (a.height - height) / 2), width, height }; }

/** The capture notice: bottom-right of the work area, `margin` from its edges, whole pixels, never outside it. */
function noticeBounds(a, w, h, margin = 16) {
  const width = Math.min(w, a.width), height = Math.min(h, a.height);
  return { x: Math.round(Math.max(a.x, a.x + a.width - width - margin)), y: Math.round(Math.max(a.y, a.y + a.height - height - margin)), width: Math.round(width), height: Math.round(height) }; }

module.exports = { sizeFor, fitWindow, noticeBounds, overlap };
