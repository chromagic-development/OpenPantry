<?php
require_once '../db.php';
require_once '../../auth.php'; // fpRenderAccessDenied() — shared styled Access Denied wall
$db = getDB();

$allowedIps = foodscanAllowedIPs();

$visitor_ip = $_SERVER['REMOTE_ADDR'];

// Render the same styled "🔒 Access Denied" wall the delivery and scan kiosks
// show, mirroring auth.php's requireAllowedIP() reasons (network first).
if ($allowedIps && !in_array($visitor_ip, $allowedIps, true)) {
    // This appears if the device is NOT on the WiFi
    fpRenderAccessDenied('');
}

// Allowed-hours gate (Settings → Secure Network Access), same schedule and
// evaluation the FoodScan pages use.
if (!fsScheduleAllowsNow(foodscanSetting('access_schedule', ''))) {
    fpRenderAccessDenied('Access is closed right now. Please try again during the permitted hours.');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<link rel="icon" type="image/x-icon" href="../favicon.ico">
<link rel="apple-touch-icon" href="../../apple-touch-icon.png">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Footprints – Orders</title>
<style>
  :root {
    --brown:  #6B4C11;
    --green:  #8BAF3A;
    --light:  #F5F0E8;
    --border: #D4C9A8;
    --text:   #333;
    --done:   #2E7D32;
    --warn:   #C62828;
  }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: Arial, sans-serif; background: var(--light); color: var(--text); }

  /* ── Top bar ─────────────────────────── */
  /* OpenPantry header (matches foodscan/index.php). Fixed height so the
     full-viewport queue layout below can subtract it. Stats + actions sit
     on the right, restyled for the light bar. */
  .site-header {
    background: #fff; border-bottom: 3px solid var(--green);
    padding: 14px 24px; display: flex; align-items: center; gap: 16px;
    height: 88px; position: sticky; top: 0; z-index: 100;
    box-shadow: 0 2px 6px rgba(0,0,0,.08);
  }
  .site-header img { height: 56px; display: block; }
  .site-header .header-text h1 { font-size: 1.1rem; color: var(--brown); font-weight: 700; text-transform: uppercase; margin: 0; }
  .site-header .header-text p { font-size: .8rem; color: #777; margin: 0; }
  .site-header .header-actions { margin-left: auto; display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
  .site-header .stats { display: flex; gap: 12px; align-items: center; font-size: .85rem; }
  .site-header .stat-pill {
    background: var(--light); color: var(--brown); border: 1px solid var(--border);
    border-radius: 20px; padding: 4px 14px; font-weight: 700;
  }
  .site-header .stat-pill span { color: #777; font-weight: 400; }
  .btn-refresh {
    background: var(--green); color: #fff;
    border: none; border-radius: 7px; padding: 8px 18px;
    font-size: .85rem; font-weight: 700; cursor: pointer;
    transition: background .2s;
  }
  .btn-refresh:hover { background: #6F9430; }
  .btn-config {
    background: #fff; color: var(--brown);
    border: 2px solid var(--border); border-radius: 7px; padding: 8px 14px;
    font-size: .84rem; font-weight: 700; cursor: pointer; transition: background .2s; text-decoration: none;
  }
  .btn-config:hover { background: #EEE8D5; }

  /* ── Layout ──────────────────────────── */
  .layout { display: flex; height: calc(100vh - 88px); }

  /* ── Sidebar queue ───────────────────── */
  .sidebar {
    width: 280px;
    min-width: 240px;
    background: #fff;
    border-right: 2px solid var(--border);
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }
  .sidebar-header {
    padding: 14px 16px;
    background: var(--light);
    border-bottom: 1px solid var(--border);
    font-weight: 700;
    font-size: .85rem;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: var(--brown);
    display: flex;
    align-items: center;
    justify-content: space-between;
  }
  .queue-list {
    flex: 1;
    overflow-y: auto;
    padding: 8px;
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .queue-card {
    background: #fafaf5;
    border: 2px solid var(--border);
    border-radius: 8px;
    padding: 10px 12px;
    cursor: pointer;
    transition: border-color .15s, background .15s, transform .1s;
    position: relative;
  }
  .queue-card:hover { background: #F0EBD8; border-color: var(--green); transform: translateX(2px); }
  .queue-card.active { border-color: var(--brown); background: #EEE0C0; }
  .queue-card.all-done { border-color: var(--done); background: #E8F5E9; }
  .qc-name { font-weight: 700; font-size: .92rem; color: var(--brown); margin-bottom: 3px; }
  .qc-meta { font-size: .75rem; color: #777; margin-bottom: 5px; }
  .qc-progress { font-size: .72rem; font-weight: 600; }
  .progress-bar {
    height: 5px; background: #ddd; border-radius: 3px; margin-top: 5px; overflow: hidden;
  }
  .progress-fill {
    height: 100%; background: var(--green); border-radius: 3px;
    transition: width .3s;
  }
  .progress-fill.complete { background: var(--done); }
  .qc-time { font-size: .68rem; color: #aaa; margin-top: 4px; }
  .badge-new {
    position: absolute; top: 8px; right: 8px;
    background: var(--green); color: #fff;
    font-size: .6rem; font-weight: 700; padding: 2px 6px;
    border-radius: 10px; text-transform: uppercase;
  }

  /* ── Main panel ──────────────────────── */
  .main-panel {
    flex: 1;
    overflow-y: auto;
    padding: 0;
    display: flex;
    flex-direction: column;
    min-height: 0;
  }

  /* ── Empty state ─────────────────────── */
  .empty-state {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 16px;
    color: #aaa;
    padding: 40px;
  }
  .empty-state .big-icon { font-size: 4rem; }
  .empty-state h2 { font-size: 1.2rem; color: #888; }
  .empty-state p  { font-size: .88rem; text-align: center; max-width: 320px; }

  /* ── Order detail panel ──────────────── */
  .order-detail { display: none; flex-direction: column; flex: 1; min-height: 0; }
  .order-detail.visible { display: flex; }

  .detail-header {
    padding: 16px 24px;
    background: #fff;
    border-bottom: 2px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px;
    position: sticky;
    top: 0;
    z-index: 10;
  }
  .detail-header .order-info h2 { font-size: 1.3rem; color: var(--brown); }
  .detail-header .order-info .meta { font-size: .82rem; color: #666; margin-top: 2px; }
  .detail-header .order-actions { display: flex; gap: 10px; flex-wrap: wrap; }

  .btn-complete {
    background: var(--done); color: #fff;
    border: none; border-radius: 7px; padding: 10px 22px;
    font-size: .9rem; font-weight: 700; cursor: pointer;
    transition: background .2s;
  }
  .btn-complete:hover { background: #1B5E20; }
  .btn-complete:disabled { background: #aaa; cursor: not-allowed; }
  .btn-delete {
    background: transparent; color: var(--warn);
    border: 2px solid var(--warn); border-radius: 7px; padding: 9px 18px;
    font-size: .88rem; font-weight: 700; cursor: pointer;
    transition: all .2s;
  }
  .btn-delete:hover { background: var(--warn); color: #fff; }

  /* ── Progress summary bar ────────────── */
  .progress-summary {
    padding: 10px 24px;
    background: var(--light);
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 14px;
  }
  .prog-label { font-size: .82rem; font-weight: 700; color: var(--brown); white-space: nowrap; }
  .prog-bar-wrap { flex: 1; }
  .prog-bar-bg  { height: 10px; background: #ddd; border-radius: 5px; overflow: hidden; }
  .prog-bar-fill { height: 100%; background: var(--green); border-radius: 5px; transition: width .3s; }
  .prog-bar-fill.done { background: var(--done); }
  .prog-count { font-size: .82rem; color: #555; white-space: nowrap; }

  /* ── Item list ───────────────────────── */
  .items-container { padding: 20px 24px 160px; }
  .cat-section { margin-bottom: 24px; }
  .cat-title {
    font-size: .8rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .8px;
    color: var(--brown);
    padding: 5px 0 8px;
    border-bottom: 2px solid var(--border);
    margin-bottom: 10px;
    display: flex;
    align-items: center;
    gap: 8px;
  }
  .cat-icon { font-size: 1rem; }

.pick-item {
    display: flex;
    align-items: center;
    /* Removed padding/cursor from here so the 'dead zone' doesn't click */
    border-radius: 8px;
    margin-bottom: 6px;
    background: #fff;
    border: 2px solid var(--border);
    transition: all .15s;
    user-select: none;
    padding-right: 14px; /* Keeps the 'x' button away from the right edge */
  }
  
  /* The new clickable zone for marking items complete */
  .pick-click-region {
    display: flex;
    align-items: center;
    gap: 12px;
    flex: 1;
    padding: 10px 14px;
    cursor: pointer;
    margin-right: 36px; /* The 36px 'dead zone' to the left of the + button */
  }
  .pick-click-region:hover { background: #F5FAE8; border-radius: 6px 0 0 6px; }

  .pick-item.picked {
    background: #E8F5E9;
    border-color: var(--done);
    opacity: .75;
  }
  
  /* ── Item Action Buttons ──────────────────── */
  .btn-remove-item {
    background: #f4f4f4; border: 1px solid #d4d4d4; color: #555;
    font-size: 1rem; cursor: pointer; padding: 6px 12px;
    border-radius: 6px; flex-shrink: 0; line-height: 1;
    transition: all .15s;
    box-shadow: 0 1px 2px rgba(0,0,0,0.05);
  }
  .btn-remove-item:hover { color: #fff; background: var(--warn); border-color: var(--warn); }
  
  .btn-duplicate-item {
    background: #f4f4f4; border: 1px solid #d4d4d4; color: #555;
    font-size: 1rem; cursor: pointer; padding: 6px 12px;
    border-radius: 6px; flex-shrink: 0; line-height: 1;
    transition: all .15s;
    margin-right: 12px; /* Doubles the default 12px flex gap to 24px */
    box-shadow: 0 1px 2px rgba(0,0,0,0.05);
  }
  .btn-duplicate-item:hover { color: #fff; background: var(--green); border-color: var(--green); }
  
  /* ── Notes box ───────────────────────── */
  .notes-box {
    margin: 16px 24px;
    padding: 12px 16px;
    background: #FFF9E6;
    border: 1px solid #F0DC82;
    border-radius: 8px;
  }
  .notes-box h4 { font-size: .78rem; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; color: #7A6010; margin-bottom: 4px; }
  .notes-box p  { font-size: .85rem; color: #555; }

  /* ── Auto-refresh indicator ──────────── */
  .refresh-dot {
    width: 8px; height: 8px; border-radius: 50%;
    background: var(--green); display: inline-block; margin-right: 6px;
    animation: pulse 2s infinite;
  }
  @keyframes pulse { 0%,100%{opacity:1} 50%{opacity:.3} }

  /* ── Toast ───────────────────────────── */
  .toast {
    position: fixed; bottom: 24px; right: 24px;
    background: #222; color: #fff;
    padding: 12px 20px; border-radius: 8px;
    font-size: .88rem; font-weight: 600;
    transform: translateY(80px); opacity: 0;
    transition: all .3s; pointer-events: none; z-index: 999;
  }
  .toast.show { transform: translateY(0); opacity: 1; }
  /* The connection-restored notice: larger and green, and held long enough to
     be read by someone who walked away from the screen during the outage. */
  .toast.ok { background: var(--done); font-size: 1rem; max-width: 520px; line-height: 1.4; }

  /* The dot beside Refresh stops pulsing and turns red while the server
     can't be reached, so the header says so even behind the window below. */
  .refresh-dot.down { background: var(--warn); animation: none; }

  /* ── Connection-lost window ──────────── */
  .net-overlay {
    position: fixed; top: 0; right: 0; bottom: 0; left: 0;   /* not inset: Safari < 14.1 ignores it */
    z-index: 1000; padding: 20px;
    background: rgba(40, 8, 0, .80);
    display: none; align-items: center; justify-content: center;
  }
  .net-overlay.show { display: flex; }
  .net-modal {
    background: #fff; border: 3px solid var(--warn); border-radius: 14px;
    width: 100%; max-width: 560px; max-height: calc(100vh - 40px);
    display: flex; flex-direction: column; overflow: hidden;
    box-shadow: 0 20px 60px rgba(0,0,0,.35);
  }
  .net-header { padding: 20px 26px 14px; background: #F8D7DA; border-bottom: 1px solid #F1AEB5; }
  .net-eyebrow { font-size: .78rem; text-transform: uppercase; letter-spacing: .5px;
                 font-weight: 700; color: #8B1A1A; }
  .net-title { font-size: 1.6rem; color: #8B1A1A; margin-top: 6px; line-height: 1.15; }
  .net-body { padding: 18px 26px 6px; overflow-y: auto; }
  .net-body p { font-size: 1rem; line-height: 1.45; }
  .net-hint { font-size: .8rem !important; color: #777; margin-top: 12px; }
  .net-lost { margin-top: 14px; padding: 10px 14px; border-radius: 8px;
              background: #FFF3CD; border: 1px solid #FFE69C; color: #806000;
              font-weight: 700; font-size: .9rem; white-space: pre-line; display: none; }
  .net-status { margin: 12px 0 18px; font-size: .8rem; color: #777; font-family: monospace; }

  /* ── Responsive ──────────────────────── */
  @media (max-width: 700px) {
    .sidebar { width: 220px; min-width: 180px; }
    .site-header .stats { display: none; }
  }
  @media (max-width: 500px) {
    .layout { flex-direction: column; }
    .sidebar { width: 100%; height: 180px; border-right: none; border-bottom: 2px solid var(--border); }
    .queue-list { flex-direction: row; overflow-x: auto; padding: 8px; flex-wrap: nowrap; }
    .queue-card { min-width: 180px; }
  }
</style>
</head>
<body>

<header class="site-header">
  <img src="../../logo.jpg" alt="Logo">
  <div class="header-text">
    <h1><span style="color:var(--green);">Open</span>Pantry</h1>
    <p>Inventory tracking management</p>
  </div>
  <div class="header-actions">
    <div class="stats" id="statsBar">
      <div class="stat-pill"><span>Pending: </span><span id="statPending">–</span></div>
      <div class="stat-pill"><span>Items Left: </span><span id="statItems">–</span></div>
    </div>
    <span class="refresh-dot" id="refreshDot" title="Auto-refreshing every 5s"></span>
    <button class="btn-refresh" onclick="loadOrders(true)">↺ Refresh</button>
    <a href="../admin" class="btn-config">⚙ Manage Items</a>
  </div>
</header>

<div class="layout">

  <div class="sidebar">
    <div class="sidebar-header">
      <span>📋 Order Queue</span>
      <span id="queueCount" style="background:var(--brown);color:#fff;border-radius:12px;padding:1px 8px;font-size:.75rem;">0</span>
    </div>
    <div class="queue-list" id="queueList">
      <div style="padding:20px;color:#aaa;font-size:.82rem;text-align:center;">Loading...</div>
    </div>
  </div>

  <div class="main-panel" id="mainPanel">
    <div class="empty-state" id="emptyState">
      <div class="big-icon">🛒</div>
      <h2>No Order Selected</h2>
      <p>Select an order from the queue to see its picklist, or wait for new orders to arrive.</p>
    </div>
    <div class="order-detail" id="orderDetail">
      </div>
  </div>

</div>

<div class="toast" id="toast"></div>

<!-- Connection-lost window. Raised by connectionLost() when the server can't be
     reached and lowered by the recovery probe on its own. It has no controls,
     because the fix is waiting or fixing the network, and its falling notes
     sound once, when it opens. It covers the whole page on purpose: a tick
     made now would look saved and not be. -->
<div class="net-overlay" id="netPrompt" aria-hidden="true">
  <div class="net-modal" role="alertdialog" aria-modal="true"
       aria-labelledby="netTitle" aria-describedby="netBody">
    <div class="net-header">
      <div class="net-eyebrow">⚠ Connection problem — stop picking</div>
      <h2 class="net-title" id="netTitle">Connection lost</h2>
    </div>
    <div class="net-body">
      <p id="netBody"></p>
      <div class="net-lost" id="netLost"></div>
      <p class="net-hint">
        This page is checking the connection every few seconds and will tell
        you, with a rising chime, when you can carry on. When it does, the
        picklist is reloaded from the server so every tick shows what was
        really saved.
      </p>
      <div class="net-status" id="netStatus"></div>
    </div>
  </div>
</div>

<footer style="text-align:center; padding:24px 16px; font-size:.78rem; color:#999; border-top:1px solid var(--border); margin-top:40px;">
  &copy; 2026 <strong>Chromagic Development</strong> &mdash;
  <strong>Bruce Alexander</strong>.
  Released under the
  <a href="../../LICENSE" style="color:var(--brown); text-decoration:none;">MIT License</a>.
</footer>

<script>
let orders = [];
let activeOrderId = null;
let previousOrdersJson = ''; // Cache the last known state to prevent redraw blinking
const CAT_ICONS = {
  'DAIRY': '🥛', 'FROZEN ITEMS': '🧊', 'SPECIALS': '☕',
  'DRY GOODS': '🥫', 'PRODUCE': '🥬', 'OTHER ITEMS': '📦'
};

// ── Sounds ──────────────────────────────────────────────────────────
// Rendered with Web Audio, so no asset file is needed; the same two sounds the
// scan station uses for the same two events.
//   lostBeep()     — three long falling notes: the server can't be reached.
//   restoredBeep() — the same three notes rising: connection back, carry on.
let audioCtx = null;

// Chrome won't start an AudioContext until the page has had a real gesture,
// so a dashboard nobody has clicked since it loaded would lose its first
// alert. Unlock on the first gesture of any kind.
function unlockAudio() {
  try {
    if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)();
    if (audioCtx.state === 'suspended') audioCtx.resume();
  } catch (e) { /* audio unavailable — fail silently */ }
}
['pointerdown', 'keydown', 'touchstart'].forEach((ev) =>
  window.addEventListener(ev, unlockAudio, { once: true, capture: true }));

function playTones(tones, level) {
  try {
    unlockAudio();
    const t0 = audioCtx.currentTime;
    for (const [offset, freq, dur, type] of tones) {
      const osc  = audioCtx.createOscillator();
      const gain = audioCtx.createGain();
      osc.type = type || 'square';
      osc.frequency.value = freq;
      const start = t0 + offset;
      gain.gain.setValueAtTime(0, start);
      gain.gain.linearRampToValueAtTime(level, start + 0.012);
      gain.gain.setValueAtTime(level, start + dur - 0.02);
      gain.gain.linearRampToValueAtTime(0, start + dur);
      osc.connect(gain); gain.connect(audioCtx.destination);
      osc.start(start); osc.stop(start + dur + 0.01);
    }
  } catch (e) { /* audio unavailable — fail silently */ }
}
function lostBeep() {
  playTones([[0, 784, 0.30], [0.36, 587, 0.30], [0.72, 392, 0.55]], 0.40);   // G5 D5 G4
}
function restoredBeep() {
  playTones([[0, 523, 0.16, 'triangle'], [0.18, 659, 0.16, 'triangle'],
             [0.36, 784, 0.34, 'triangle']], 0.55);                          // C5 E5 G5
}

// ── Connection watch ────────────────────────────────────────────────
// Every request goes through apiFetch(), so this is where an outage is caught.
// Before it, a dead connection was nearly silent here: a failed request showed
// a small grey toast for 3.5 seconds, and a stalled one (Wi-Fi up, internet
// down) never settled at all — a tick stayed green on screen without ever
// reaching the server, and the 5-second refresh kept stacking more requests
// behind it.
//
// Now any request that can't get an answer out of the server raises the
// connection-lost window, and a probe asks the server every few seconds until
// it answers. "Answer" means a JSON reply: {success:false} is the app refusing
// one action, which the callers already report. A failed connection, a
// timeout, or anything that isn't JSON (a host error page, CloudLinux's 508, a
// Wi-Fi login page) is an outage.
const NET_TIMEOUT_MS   = 8000;    // item ticks, duplicates, removals, complete/cancel
const POLL_TIMEOUT_MS  = 5000;    // the 5-second queue refresh
const PROBE_EVERY_MS   = 3000;    // recovery check cadence while down
const PROBE_TIMEOUT_MS = 5000;

// Raised by apiFetch() for every outage, so a caller can tell "the connection
// is gone" from an ordinary {success:false}.
class NetError extends Error {
  constructor(kind, message, extra) {
    super(message);
    this.name     = 'NetError';
    this.kind     = kind;        // 'unreachable' | 'refused'
    this.deniedBy = (extra && extra.deniedBy) || null;
    // Refused here because the line was already down: never left the page,
    // so whatever it carried certainly wasn't saved.
    this.notSent  = !!(extra && extra.notSent);
  }
}

const net = {
  down:      false,
  kind:      null,     // 'unreachable' | 'refused'
  where:     null,     // unreachable only: 'internet' | 'server' | null (still checking)
  reason:    '',
  deniedBy:  null,
  since:     0,
  checks:    0,
  lastCheck: 0,
  notSaved:  [],       // changes known not to have reached the server
  maybe:     [],       // changes whose request failed mid-flight
  probing:   false,
  probeTimer: null,
  pollFails:  0,       // consecutive failed refreshes (one is a blip, two an outage)
};

// ── Old-Safari shims ────────────────────────────────────────────────
// AbortSignal.timeout() is Safari 16+ and Promise.any Safari 14+; an older
// iPad has neither, and the missing timeout made every request fail before
// it was sent. withTimeout() runs run(signal) and rejects with a
// TimeoutError after ms, aborting the request where AbortController exists
// (Safari 11.1+) and simply abandoning it where it doesn't.
function withTimeout(ms, run) {
  const ctl = window.AbortController ? new AbortController() : null;
  let timer;
  const timeout = new Promise((_, reject) => {
    timer = setTimeout(() => {
      if (ctl) ctl.abort();
      const e = new Error('timed out');
      e.name = 'TimeoutError';
      reject(e);
    }, ms);
  });
  return Promise.race([run(ctl ? ctl.signal : undefined), timeout]).then(
    (v) => { clearTimeout(timer); return v; },
    (e) => { clearTimeout(timer); throw e; });
}

// Promise.any: the first to fulfil wins; rejects only if all reject.
function firstFulfilled(promises) {
  return new Promise((resolve, reject) => {
    let left = promises.length;
    promises.forEach((p) => Promise.resolve(p).then(resolve, () => {
      if (--left === 0) reject(new Error('all failed'));
    }));
  });
}

// opts.body     — FormData to POST (GET without it)
// opts.timeout  — override the default timeout
// opts.escalate — false: throw without raising the window (the refresh poll
//                 decides for itself)
// opts.probe    — the recovery probe: allowed through while the line is down
async function apiFetch(url, opts) {
  opts = opts || {};
  if (net.down && !opts.probe) {
    throw new NetError(net.kind, 'the connection is down', { notSent: true });
  }
  const timeoutMs = opts.timeout || NET_TIMEOUT_MS;
  try {
    let r, text;
    try {
      // The timeout covers reading the body too, as AbortSignal.timeout did.
      [r, text] = await withTimeout(timeoutMs, async (signal) => {
        const res = await fetch(url, {
          method: opts.body ? 'POST' : 'GET',
          body: opts.body,
          cache: 'no-store',
          credentials: 'same-origin',   // Safari < 12.1 sent no cookies by default
          signal,
        });
        return [res, await res.text()];
      });
    } catch (e) {
      throw new NetError('unreachable', e && e.name === 'TimeoutError'
        ? 'no reply within ' + Math.round(timeoutMs / 1000) + ' seconds'
        : 'the connection failed');
    }
    let d;
    try { d = JSON.parse(text); } catch (e) {
      throw new NetError('unreachable', 'it returned an error page, HTTP ' + r.status);
    }
    // menucounter/api.php applies this page's network + allowed-hours wall to
    // every queue action and reports a refusal the way auth.php's
    // requireAllowedIPAPI() does (HTTP 403 with `access_denied`).
    if (d && d.access_denied) {
      throw new NetError('refused', d.error || 'Access denied', { deniedBy: d.access_denied });
    }
    return d;
  } catch (e) {
    if (e instanceof NetError && !opts.probe && opts.escalate !== false) connectionLost(e);
    throw e;
  }
}

// Stop the page. Safe to call again while already down.
function connectionLost(err) {
  if (net.down) return;
  Object.assign(net, {
    down: true, kind: err.kind, reason: err.message, deniedBy: err.deniedBy,
    where: err.kind === 'unreachable' && navigator.onLine === false ? 'internet' : null,
    since: Date.now(), checks: 0, lastCheck: 0,
    notSaved: [], maybe: [], pollFails: 0,
  });
  document.getElementById('netPrompt').classList.add('show');
  document.getElementById('netPrompt').setAttribute('aria-hidden', 'false');
  document.getElementById('refreshDot').classList.add('down');
  renderNetPrompt();
  lostBeep();   // once per outage — the window, not the sound, carries it after that
  // Say straight away whether it's this computer's internet or the server,
  // rather than leaving "checking…" up for a whole probe interval.
  if (net.kind === 'unreachable' && net.where === null) {
    internetReachable().then((ok) => {
      if (net.down && net.kind === 'unreachable' && net.where === null) {
        net.where = ok ? 'server' : 'internet';
        renderNetPrompt();
      }
    });
  }
  scheduleProbe(PROBE_EVERY_MS);
}

// Is the wider internet up? Asked only once the pantry server has failed, to
// tell a volunteer whether the problem is at their end. Google's
// connectivity-check URL (the one Chrome itself uses) raced against a public
// CDN. no-cors: the reply is opaque, but that it arrived at all is the answer.
async function internetReachable() {
  if (navigator.onLine === false) return false;
  const ping = (u) => withTimeout(4000, (signal) =>
    fetch(u, { mode: 'no-cors', cache: 'no-store', signal }));
  try {
    await firstFulfilled([
      ping('https://www.gstatic.com/generate_204'),
      ping('https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/package.json'),
    ]);
    return true;
  } catch (e) {
    return false;
  }
}

function scheduleProbe(ms) {
  clearTimeout(net.probeTimer);
  net.probeTimer = setTimeout(probe, ms);
}

// One recovery check: the same get_orders call the refresh makes, so a success
// also hands back the queue to redraw from. The internet check runs alongside
// it, so a failed probe can say which side is at fault straight away.
async function probe() {
  net.probeTimer = null;
  if (!net.down || net.probing) return;
  net.probing = true;
  let d = null, err = null, internetOk = null;
  try {
    [d, internetOk] = await Promise.all([
      apiFetch('../api.php?action=get_orders', { probe: true, timeout: PROBE_TIMEOUT_MS })
        .catch((e) => { err = e; return null; }),
      internetReachable(),
    ]);
  } finally {
    net.probing = false;
  }
  if (!net.down) return;
  net.checks++;
  net.lastCheck = Date.now();
  if (d) { connectionRestored(d); return; }
  if (err instanceof NetError) {
    net.kind     = err.kind;
    net.reason   = err.message;
    net.deniedBy = err.deniedBy;
  }
  net.where = net.kind === 'unreachable' ? (internetOk ? 'server' : 'internet') : null;
  renderNetPrompt();
  scheduleProbe(PROBE_EVERY_MS);
}

function connectionRestored(d) {
  const notSaved = net.notSaved.slice();
  const maybe    = net.maybe.slice();
  net.down = false;
  net.pollFails = 0;
  clearTimeout(net.probeTimer);
  document.getElementById('netPrompt').classList.remove('show');
  document.getElementById('netPrompt').setAttribute('aria-hidden', 'true');
  document.getElementById('refreshDot').classList.remove('down');
  restoredBeep();
  // Redraw everything from the probe's reply, even if it matches the cached
  // copy: ticks made just before the drop were drawn optimistically, and only
  // the server knows which of them landed.
  if (d.success) {
    previousOrdersJson = '';
    applyOrders(d);
  }
  let msg = '✅ Connection restored — the picklist has been reloaded from the server.';
  if (notSaved.length) msg += ' NOT saved, do again: ' + notSaved.join('; ') + '.';
  if (maybe.length) {
    msg += ' Check these — the connection dropped while saving: ' + maybe.join('; ') + '.';
  }
  showToast(msg, { ok: true, ms: (notSaved.length || maybe.length) ? 30000 : 8000 });
}

// Record a change the outage may have cost, for the window and the
// restored notice. `err.notSent`: refused before it left, so certainly lost.
function noteAffected(desc, err) {
  const list = err.notSent ? net.notSaved : net.maybe;
  if (!list.includes(desc)) list.push(desc);
  renderNetPrompt();
}

function fmtClock(ms) { return new Date(ms).toLocaleTimeString(); }

function renderNetPrompt() {
  let title, body;
  if (net.kind === 'refused') {
    title = 'The server refused this computer';
    body = 'The pantry server is reachable, but it refused this computer: “'
         + net.reason + '.” A supervisor or administrator needs to check '
         + 'Settings → Secure Network Access. This window lifts by itself once '
         + 'the server accepts this computer again.';
  } else if (net.where === 'internet') {
    title = 'No internet connection';
    body = (navigator.onLine === false
             ? 'This computer is not connected to any network. '
             : 'This computer can\'t reach the internet. ')
         + 'Nothing can be saved until it can, and new orders won\'t appear. '
         + 'Check the Wi-Fi or network cable, and that the pantry\'s router and '
         + 'modem are working.';
  } else if (net.where === 'server') {
    title = 'The pantry server isn\'t responding';
    body = 'This computer\'s internet connection is working, but the OpenPantry '
         + 'server is not working (' + net.reason + '). This is a problem with '
         + 'the hosting server, not the pantry\'s network — restarting the router '
         + 'won\'t help. If it lasts more than a few minutes, contact whoever '
         + 'looks after the OpenPantry website.';
  } else {
    title = 'Connection lost';
    body = 'This computer can\'t reach the OpenPantry server (' + net.reason
         + '). Checking whether it\'s the internet or the server…';
  }
  document.getElementById('netTitle').textContent = title;
  document.getElementById('netBody').textContent  = body;

  const parts = [];
  if (net.notSaved.length) parts.push('NOT saved — do again once connected:\n' + net.notSaved.join('\n'));
  if (net.maybe.length)    parts.push('May or may not have saved — check once connected:\n' + net.maybe.join('\n'));
  const lost = document.getElementById('netLost');
  lost.textContent = parts.join('\n\n');
  lost.style.display = parts.length ? 'block' : 'none';

  document.getElementById('netStatus').textContent = 'Stopped at ' + fmtClock(net.since)
    + (net.checks ? ' · checked ' + net.checks + ' time' + (net.checks === 1 ? '' : 's')
                    + ', last at ' + fmtClock(net.lastCheck) + ' — still down'
                  : ' · checking…');
}

// Chrome reports the network adapter going away at once, which beats waiting
// for a request to fail. 'online' isn't trustworthy — it fires when Wi-Fi
// reconnects whether or not the internet came with it — so it only brings the
// next probe forward; the probe decides.
window.addEventListener('offline', () => {
  connectionLost(new NetError('unreachable', 'this computer has no network connection'));
});
window.addEventListener('online', () => { if (net.down) scheduleProbe(0); });

// ── Load orders from API ────────────────────────────────────────────
// `manual`: the Refresh button. While the page is down it asks the probe to
// check now instead, and a manual refresh that fails raises the window at
// once rather than waiting for a second failure.
let pollBusy = false;   // a slow refresh must not have the next one stacked on it

async function loadOrders(manual) {
  if (net.down) { if (manual) scheduleProbe(0); return; }
  if (pollBusy) return;
  pollBusy = true;
  try {
    const data = await apiFetch('../api.php?action=get_orders',
                                { timeout: POLL_TIMEOUT_MS, escalate: false });
    net.pollFails = 0;
    if (!data.success) throw new Error(data.error);
    applyOrders(data);
  } catch(e) {
    // This refresh is how an idle dashboard notices an outage before anyone
    // ticks an item. One failure is a blip and the next refresh retries; two
    // in a row (10–15s) raises the window. A refusal is never a blip.
    if (e instanceof NetError) {
      if (e.kind === 'refused' || manual || ++net.pollFails >= 2) connectionLost(e);
      return;
    }
    showToast('⚠ Refresh failed: ' + e.message);
  } finally {
    pollBusy = false;
  }
}

function applyOrders(data) {
    // Check if the server data is actually different from what we are showing
    const currentOrdersJson = JSON.stringify(data.orders);
    if (currentOrdersJson === previousOrdersJson) {
      return; // No actual changes, don't trigger layout-disturbing renders!
    }

    // New data found. Update cache.
    previousOrdersJson = currentOrdersJson;
    orders = data.orders;

    // Save scroll positions before redrawing
    const queueListEl = document.getElementById('queueList');
    const queueScroll = queueListEl ? queueListEl.scrollTop : 0;

    let itemScroll = 0;
    let activeItemsEl = null;
    if (activeOrderId) {
      activeItemsEl = document.getElementById('itemsContainer_' + activeOrderId);
      if (activeItemsEl) {
        itemScroll = activeItemsEl.scrollTop;
      }
    }

    // Execute renders
    renderQueue();
    updateStats();
    
    // Re-render active order if still present
    if (activeOrderId) {
      const still = orders.find(o => o.id == activeOrderId);
      if (still) renderDetail(still);
      else showEmpty();
    }

    // Restore scroll positions after redrawing
    if (queueListEl) queueListEl.scrollTop = queueScroll;
    if (activeOrderId && activeItemsEl) {
      const newItemsEl = document.getElementById('itemsContainer_' + activeOrderId);
      if (newItemsEl) newItemsEl.scrollTop = itemScroll;
    }
}

// ── Render the sidebar queue ────────────────────────────────────────
function renderQueue() {
  const list = document.getElementById('queueList');
  document.getElementById('queueCount').textContent = orders.length;

  if (orders.length === 0) {
    list.innerHTML = `<div style="padding:30px 12px;text-align:center;color:#aaa;font-size:.82rem;">
      ✅ All orders complete!<br><br>Queue is empty.
    </div>`;
    showEmpty();
    return;
  }

  list.innerHTML = orders.map(o => {
    const total    = parseInt(o.total_items) || 0;
    const done     = parseInt(o.completed_items) || 0;
    const pct      = total > 0 ? Math.round((done/total)*100) : 0;
    const allDone  = total > 0 && done === total;
    const isNew    = (Date.now() - new Date(o.created_at.replace(' ', 'T') + 'Z').getTime()) < 120000;
    const timeStr  = formatTime(o.created_at);
    return `<div class="queue-card ${allDone ? 'all-done' : ''} ${o.id == activeOrderId ? 'active' : ''}"
                 onclick="selectOrder(${o.id})" id="qc_${o.id}">
      ${isNew ? '<span class="badge-new">New</span>' : ''}
      <div class="qc-name">👤 ${escHtml(o.name)}</div>
      <div class="qc-meta">
        ${o.adults > 0 ? o.adults + ' adult' + (o.adults!=1?'s':'') : ''}
        ${o.children > 0 ? ' · ' + o.children + ' child' + (o.children!=1?'ren':'') : ''}
        &nbsp;| ${total} item${total!=1?'s':''}
      </div>
      <div class="qc-progress" style="color:${allDone?'var(--done)':'var(--brown)'}">
        ${done}/${total} picked ${allDone ? '✓' : ''}
      </div>
      <div class="progress-bar">
        <div class="progress-fill ${allDone?'complete':''}" style="width:${pct}%"></div>
      </div>
      <div class="qc-time">${timeStr}</div>
    </div>`;
  }).join('');
}

// ── Select an order ─────────────────────────────────────────────────
function selectOrder(id) {
  activeOrderId = id;
  const order = orders.find(o => o.id == id);
  if (!order) return;
  // Update active state in sidebar
  document.querySelectorAll('.queue-card').forEach(c => c.classList.remove('active'));
  const card = document.getElementById('qc_' + id);
  if (card) card.classList.add('active');
  renderDetail(order);
}

// ── Render the detail panel ─────────────────────────────────────────
function renderDetail(order) {
  const panel = document.getElementById('orderDetail');
  panel.classList.add('visible');
  document.getElementById('emptyState').style.display = 'none';

  const total   = parseInt(order.total_items) || 0;
  const done    = parseInt(order.completed_items) || 0;
  const pct     = total > 0 ? Math.round((done/total)*100) : 0;
  const allDone = total > 0 && done === total;

  // Group items by category (sorted to keep duplicates together)
  const cats = {};
  
  // 1. Create a copy and sort by Name, then ID
  const sortedItems = [...(order.items || [])].sort((a, b) => {
    const nameA = (a.item_name || "").toLowerCase();
    const nameB = (b.item_name || "").toLowerCase();
    if (nameA < nameB) return -1;
    if (nameA > nameB) return 1;
    return a.id - b.id; // Secondary sort by ID to keep them in creation order
  });

  // 2. Group the sorted items into categories
  sortedItems.forEach(item => {
    if (!cats[item.category]) cats[item.category] = [];
    cats[item.category].push(item);
  });

  // The order form's category order (Admin -> Categories); any other name an
  // item carries follows after it.
  const catOrder = <?= json_encode(menuCategories($db), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
  const sortedCats = [...new Set([...catOrder, ...Object.keys(cats)])].filter(c => cats[c]);

  panel.innerHTML = `
    <div class="detail-header">
      <div class="order-info">
        <h2>Order #${order.id} — ${escHtml(order.name)}</h2>
        <div class="meta">
          ${order.adults > 0 ? order.adults + ' Adult' + (order.adults!=1?'s':'') : ''}
          ${order.children > 0 ? ' · ' + order.children + ' Child' + (order.children!=1?'ren':'') : ''}
          &nbsp;|&nbsp; Week: ${escHtml(order.week_date || '—')}
          &nbsp;|&nbsp; Received: ${formatTime(order.created_at)}
        </div>
      </div>
      <div class="order-actions">
        <button class="btn-delete" onclick="deleteOrder(${order.id})">🗑 Cancel</button>
        <button class="btn-complete" id="btnComplete_${order.id}"
                onclick="completeOrder(${order.id})"
                ${allDone ? '' : 'disabled'}>
          ✅ Mark Complete
        </button>
      </div>
    </div>

    <div class="progress-summary">
      <span class="prog-label">Progress</span>
      <div class="prog-bar-wrap">
        <div class="prog-bar-bg">
          <div class="prog-bar-fill ${allDone?'done':''}" id="progFill_${order.id}" style="width:${pct}%"></div>
        </div>
      </div>
      <span class="prog-count" id="progCount_${order.id}">${done} / ${total} items</span>
    </div>

    ${order.notes ? `<div class="notes-box"><h4>📝 Notes</h4><p>${escHtml(order.notes)}</p></div>` : ''}

    <div class="items-container" id="itemsContainer_${order.id}">
      ${sortedCats.map(cat => `
        <div class="cat-section" id="catSec_${order.id}_${escHtml(cat.replace(/\s+/g,'_'))}">
          <div class="cat-title">
            <span class="cat-icon">${CAT_ICONS[cat] || '📦'}</span>
            ${escHtml(cat)}
          </div>
          ${cats[cat].map(item => `
            <div class="pick-item ${item.completed=='1'?'picked':''}" id="pi_${item.id}">
              
              <div class="pick-click-region" onclick="toggleItem(${item.id}, ${order.id})">
                <div class="pick-checkbox">${item.completed=='1' ? '✓' : ''}</div>
                <div class="pick-item-text">
                  <div class="pick-item-name">${escHtml(item.item_name)}</div>
                  ${item.item_detail ? `<div class="pick-item-detail"><i>Size/Type:</i> <b>${escHtml(item.item_detail)}</b></div>` : ''}
                </div>
              </div>

              <button class="btn-duplicate-item" title="Duplicate this item in the order"
                      onclick="event.stopPropagation(); duplicateOrderItem(${item.id}, ${order.id})">＋</button>
              <button class="btn-remove-item" title="Remove this item from the order"
                      onclick="event.stopPropagation(); removeOrderItem(${item.id}, ${order.id})">✕</button>
            </div>
          `).join('')}
        </div>
      `).join('')}
    </div>
  `;
}

function showEmpty() {
  activeOrderId = null;
  document.getElementById('emptyState').style.display = '';
  const panel = document.getElementById('orderDetail');
  panel.classList.remove('visible');
  panel.innerHTML = '';
}

// "Milk (2%) — Order #12, Smith", for the list of changes an outage affected.
function describeItem(orderId, itemId, fallbackName) {
  const order = orders.find(o => o.id == orderId);
  const item  = order && (order.items || []).find(i => i.id == itemId);
  const name  = item ? item.item_name + (item.item_detail ? ' (' + item.item_detail + ')' : '')
                     : (fallbackName || 'item');
  return name + ' — Order #' + orderId + (order ? ', ' + order.name : '');
}
function describeOrder(orderId) {
  const order = orders.find(o => o.id == orderId);
  return 'Order #' + orderId + (order ? ', ' + order.name : '');
}

// ── Toggle a single item ────────────────────────────────────────────
async function toggleItem(itemId, orderId) {
  const el = document.getElementById('pi_' + itemId);
  const isPicked = el.classList.contains('picked');
  const newVal = isPicked ? 0 : 1;

  // Optimistic UI
  el.classList.toggle('picked', !isPicked);
  el.querySelector('.pick-checkbox').textContent = newVal ? '✓' : '';

  try {
    const fd = new FormData();
    fd.append('action', 'toggle_item');
    fd.append('item_id', itemId);
    fd.append('completed', newVal);
    const data = await apiFetch('../api.php', { body: fd });
    if (!data.success) throw new Error(data.error);

    // Update local order data
    const order = orders.find(o => o.id == orderId);
    if (order) {
      const item = (order.items||[]).find(i => i.id == itemId);
      if (item) {
        item.completed = newVal;
        order.completed_items = data.completed;
      }
      // Update progress bar
      const total  = parseInt(order.total_items) || 0;
      const done   = data.completed;
      const pct    = total > 0 ? Math.round((done/total)*100) : 0;
      const allDone = done === total && total > 0;

      const fill = document.getElementById('progFill_' + orderId);
      const cnt  = document.getElementById('progCount_' + orderId);
      const btn  = document.getElementById('btnComplete_' + orderId);
      if (fill) { fill.style.width = pct + '%'; fill.classList.toggle('done', allDone); }
      if (cnt)  cnt.textContent = done + ' / ' + total + ' items';
      if (btn)  btn.disabled = !allDone;

      // Update sidebar card
      updateSidebarCard(order);

      if (allDone) showToast('🎉 All items picked for ' + order.name + '! Ready to complete.');
    }
  } catch(e) {
    // Revert on error
    el.classList.toggle('picked', isPicked);
    el.querySelector('.pick-checkbox').textContent = isPicked ? '✓' : '';
    // The window is already up and says why; list the tick instead. If it did
    // land, the reload on reconnect puts the check mark back.
    if (e instanceof NetError) {
      noteAffected((newVal ? 'Tick ' : 'Untick ') + describeItem(orderId, itemId), e);
      return;
    }
    showToast('⚠ Error: ' + e.message);
  }
}

// The buttons pass only ids. Names and sizes are free text, and escHtml()
// can't make them safe inside an onclick: the browser decodes the attribute
// before running it as script, so an apostrophe would end the string.
function findOrderItem(orderId, itemId) {
  const order = orders.find(o => o.id == orderId);
  return (order && (order.items || []).find(i => i.id == itemId))
      || { item_name: 'Item', item_detail: '', category: '' };
}

// ── Duplicate a single item in an order ─────────────────────────────
async function duplicateOrderItem(itemId, orderId) {
  const { item_name: itemName, item_detail: itemDetail, category } = findOrderItem(orderId, itemId);
  try {
    const fd = new FormData();
    fd.append('action', 'duplicate_order_item');
    fd.append('item_id', itemId);
    fd.append('order_id', orderId);
    const data = await apiFetch('../api.php', { body: fd });
    if (!data.success) throw new Error(data.error);

	// Update local order data
    const order = orders.find(o => o.id == orderId);
    if (order) {
      const newItem = { id: data.new_id, category: category, item_name: itemName, item_detail: itemDetail, completed: '0' };
      order.items = order.items || [];
      
      // Find the index of the original item
      const srcIdx = order.items.findIndex(i => i.id == itemId);
      if (srcIdx >= 0) {
        // Insert directly after the original item
        order.items.splice(srcIdx + 1, 0, newItem);
      } else {
        order.items.push(newItem);
      }

      order.total_items = data.total;
      order.completed_items = data.completed;

      renderDetail(order); // Re-render immediately
      // Re-mark active sidebar card
      document.querySelectorAll('.queue-card').forEach(c => c.classList.remove('active'));
      const card = document.getElementById('qc_' + orderId);
      if (card) card.classList.add('active');
      updateSidebarCard(order);
    }

    showToast('＋ "' + itemName + '" duplicated in order.');
  } catch(e) {
    if (e instanceof NetError) {
      noteAffected('Duplicate ' + describeItem(orderId, itemId, itemName), e);
      return;
    }
    showToast('⚠ Error: ' + e.message);
  }
}

// ── Remove a single item from an order ──────────────────────────────
async function removeOrderItem(itemId, orderId) {
  const itemName = findOrderItem(orderId, itemId).item_name;
  try {
    const fd = new FormData();
    fd.append('action', 'remove_order_item');
    fd.append('item_id', itemId);
    fd.append('order_id', orderId);
    const data = await apiFetch('../api.php', { body: fd });
    if (!data.success) throw new Error(data.error);

    // Remove the element from the DOM
    const el = document.getElementById('pi_' + itemId);
    if (el) el.remove();

    // Update local order data
    const order = orders.find(o => o.id == orderId);
    if (order) {
      order.items = (order.items || []).filter(i => i.id != itemId);
      order.total_items     = data.total;
      order.completed_items = data.completed;

      // Update progress bar
      const total   = data.total;
      const done    = data.completed;
      const pct     = total > 0 ? Math.round((done/total)*100) : 0;
      const allDone = total > 0 && done === total;

      const fill = document.getElementById('progFill_' + orderId);
      const cnt  = document.getElementById('progCount_' + orderId);
      const btn  = document.getElementById('btnComplete_' + orderId);
      if (fill) { fill.style.width = pct + '%'; fill.classList.toggle('done', allDone); }
      if (cnt)  cnt.textContent = done + ' / ' + total + ' items';
      if (btn)  btn.disabled = !allDone;

      updateSidebarCard(order);

      // Remove empty category sections
      document.querySelectorAll('.cat-section').forEach(function(sec) {
        if (sec.querySelectorAll('.pick-item').length === 0) sec.remove();
      });
    }

    showToast('✕ "' + itemName + '" removed from order.');
  } catch(e) {
    if (e instanceof NetError) {
      noteAffected('Remove ' + describeItem(orderId, itemId, itemName), e);
      return;
    }
    showToast('⚠ Error: ' + e.message);
  }
}

// ── Complete an order ───────────────────────────────────────────────
async function completeOrder(orderId) {
  const order = orders.find(o => o.id == orderId);
  try {
    const fd = new FormData();
    fd.append('action', 'complete_order');
    fd.append('order_id', orderId);
    const data = await apiFetch('../api.php', { body: fd });
    if (!data.success) throw new Error(data.error);

    showToast('✅ Order completed!');
    orders = orders.filter(o => o.id != orderId);
    renderQueue();
    updateStats();
    showEmpty();
  } catch(e) {
    if (e instanceof NetError) { noteAffected('Mark complete: ' + describeOrder(orderId), e); return; }
    showToast('⚠ Error: ' + e.message);
  }
}

// ── Delete / cancel an order ────────────────────────────────────────
async function deleteOrder(orderId) {
  const order = orders.find(o => o.id == orderId);
  try {
    const fd = new FormData();
    fd.append('action', 'delete_order');
    fd.append('order_id', orderId);
    const data = await apiFetch('../api.php', { body: fd });
    if (!data.success) throw new Error(data.error);

    showToast('🗑 Order cancelled.');
    orders = orders.filter(o => o.id != orderId);
    renderQueue();
    updateStats();
    showEmpty();
  } catch(e) {
    if (e instanceof NetError) { noteAffected('Cancel ' + describeOrder(orderId), e); return; }
    showToast('⚠ Error: ' + e.message);
  }
}

// ── Helpers ─────────────────────────────────────────────────────────
function updateSidebarCard(order) {
  const total   = parseInt(order.total_items) || 0;
  const done    = parseInt(order.completed_items) || 0;
  const pct     = total > 0 ? Math.round((done/total)*100) : 0;
  const allDone = total > 0 && done === total;
  const card    = document.getElementById('qc_' + order.id);
  if (!card) return;
  card.classList.toggle('all-done', allDone);
  const progBar  = card.querySelector('.progress-fill');
  const progText = card.querySelector('.qc-progress');
  if (progBar)  { progBar.style.width = pct + '%'; progBar.classList.toggle('complete', allDone); }
  if (progText) progText.textContent = done + '/' + total + ' picked ' + (allDone ? '✓' : '');
}

function updateStats() {
  let pending = orders.length;
  let itemsLeft = orders.reduce((sum, o) => sum + (parseInt(o.total_items)||0) - (parseInt(o.completed_items)||0), 0);
  document.getElementById('statPending').textContent = pending;
  document.getElementById('statItems').textContent  = itemsLeft;
}

function formatTime(dtStr) {
  if (!dtStr) return '';
  const d = new Date(dtStr.replace(' ','T') + 'Z');
  return d.toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) + ' ' + d.toLocaleDateString([], {month:'short',day:'numeric'});
}

function escHtml(str) {
  return String(str||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

// opts.ok: the green connection-restored style; opts.ms: stay up longer
// than the usual 3.5s.
let toastTimer;
function showToast(msg, opts) {
  opts = opts || {};
  const t = document.getElementById('toast');
  t.textContent = msg;
  t.classList.toggle('ok', !!opts.ok);
  t.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove('show'), opts.ms || 3500);
}

// ── Init ─────────────────────────────────────────────────────────────
loadOrders();
// Auto-refresh every 5 seconds
setInterval(loadOrders, 5000);
</script>
</body>
</html>