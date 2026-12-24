<?php
// Delivery address-label station. Scan (or type) a client's address barcode
// and the client's address label prints straight away for a Brother DK-1202
// die-cut shipping label (2.4" x 3.9"). The label is the same one "Print with
// address labels" puts four to a sheet: the group, large in a box, over the
// client's name and address.
//
// The barcode is the client's own: "C" and the client id (C12, captioned
// CLIENT #12), printed on the Delivery Order Form, the Packing & Delivery List
// and the OrderAhead barcode sheet. It maps straight to the client's saved
// address, so it prints whatever the client's delivery state. A plain number
// is read the old way, as an order number off a Packing & Delivery List
// printed before the client barcode, and still prints only for that client's
// current delivery.
//
// Gated like the delivery kiosk (../index.php): the pantry network and access
// hours, no login.
//
// Printing: with a Brother QL-1100 on the station's USB (an Android tablet
// through a USB-C hub, in Chrome), the label goes straight to the printer with
// no dialog. This page draws the label on a canvas at the printer's 300 dpi;
// ql1100.js sends it as Brother raster data over WebUSB. Chrome asks once
// which USB device to allow ("Connect printer"); after that the page
// reconnects by itself. Without a connected printer (another browser, a PC
// whose driver holds the printer, or the cable out) the label falls back to the
// browser's print dialog on a 2.4" x 3.9" page.
$GLOBALS['FS_PREFIX'] = '../../';
require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../db.php';

// ── Lookup: POST code=C12 (or a legacy order number) → the client, as JSON ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAllowedIPAPI();
    header('Content-Type: application/json');
    $code = (string)($_POST['code'] ?? $_POST['order'] ?? '');
    echo json_encode(deliveryLabelLookupCode(getDB(), $code));
    exit;
}

// A scanned or typed code: "C12" / "CLIENT #12" (any case and spacing) is a
// client; digits alone are an order number from an older printout.
function deliveryLabelLookupCode(PDO $db, string $raw): array {
    $raw = trim($raw);
    if (preg_match('/^C(?:LIENT)?\s*#?\s*(\d{1,9})$/i', $raw, $m)) {
        return deliveryLabelLookupClient($db, (int)$m[1]);
    }
    return deliveryLabelLookup($db, $raw);
}

// A client barcode: the client's saved name, group and address. Refused only
// for a client no longer on the list, or one disabled there (an OrderAhead
// client prints either way: Enabled is about the delivery rotation, which an
// OrderAhead client is never in).
function deliveryLabelLookupClient(PDO $db, int $clientId): array {
    $st = $db->prepare(
        "SELECT id, name, grp, address, city, enabled, orderahead
           FROM delivery_clients WHERE id = ?"
    );
    $st->execute([$clientId]);
    $c = $st->fetch();
    if (!$c) {
        return ['ok' => false, 'error' => "Client #{$clientId} is not on the client list."];
    }
    if (!(int)$c['enabled'] && !(int)$c['orderahead']) {
        return ['ok' => false, 'error' => "Client #{$clientId} ({$c['name']}) is disabled on the client list."];
    }
    $c = fsDecryptClientFields($c);
    return [
        'ok'      => true,
        'ref'     => 'Client #' . $clientId,
        'name'    => (string)$c['name'],
        'group'   => (string)$c['grp'],
        'address' => (string)$c['address'],
        'city'    => (string)$c['city'],
    ];
}

// Legacy: an order number from a Packing & Delivery List printed before the
// client barcode. Prints only for that saved client's current delivery.
function deliveryLabelLookup(PDO $db, string $raw): array {
    $raw = trim($raw);
    if (!preg_match('/^\d{1,9}$/', $raw)) {
        return ['ok' => false, 'error' => 'Not a client barcode: ' . $raw];
    }
    $orderId = (int)$raw;

    $st = $db->prepare("SELECT id, note FROM orders WHERE id = ?");
    $st->execute([$orderId]);
    $order = $st->fetch();
    if (!$order) {
        return ['ok' => false, 'error' => "Order #{$orderId} was not found."];
    }
    // persistDeliveryOrder() notes a saved client's order as
    // "DELIVERY · Client #N · Group … · …".
    if (!preg_match('/^DELIVERY · Client #(\d+) · /u', (string)$order['note'], $m)) {
        return ['ok' => false, 'error' => "Order #{$orderId} is not a delivery for a saved client."];
    }
    $clientId = (int)$m[1];

    $st = $db->prepare(
        "SELECT id, name, grp, address, city, enabled, delivered_at
           FROM delivery_clients WHERE id = ?"
    );
    $st->execute([$clientId]);
    $c = $st->fetch();
    if (!$c) {
        return ['ok' => false, 'error' => "Order #{$orderId}'s client is no longer on the client list."];
    }
    if (!(int)$c['enabled']) {
        return ['ok' => false, 'error' => "Order #{$orderId}: {$c['name']} is disabled on the client list."];
    }
    if ($c['delivered_at'] === null || $c['delivered_at'] === '') {
        return ['ok' => false, 'error' => "Order #{$orderId}: {$c['name']} has been reset — no label printed."];
    }
    // Same rule as the packing lists: the client's newest delivery order is
    // the current one, so a slip left over from an earlier round prints nothing.
    $st = $db->prepare("SELECT MAX(id) FROM orders WHERE note LIKE ?");
    $st->execute(['DELIVERY · Client #' . $clientId . ' · %']);
    $latest = (int)$st->fetchColumn();
    if ($latest !== $orderId) {
        return ['ok' => false,
                'error' => "Order #{$orderId} is an old order for {$c['name']}; their current order is #{$latest}."];
    }

    $c = fsDecryptClientFields($c);
    return [
        'ok'       => true,
        'ref'      => 'Order #' . $orderId,
        'order_id' => $orderId,
        'name'     => (string)$c['name'],
        'group'    => (string)$c['grp'],
        'address'  => (string)$c['address'],
        'city'     => (string)$c['city'],
    ];
}

requireAllowedIP();
renderHead('Delivery Labels');
// Menu/subnav intentionally omitted — like the scan station, this is a
// focused kiosk flow.
?>
<style>
  .lbl-station { max-width: 640px; margin: 30px auto; padding: 0 16px; }
  #orderInput {
    width: 100%; font-size: 2rem; font-family: monospace; letter-spacing: 3px;
    padding: 12px 14px; border: 2px solid var(--border); border-radius: 8px;
  }
  #orderInput:focus { outline: none; border-color: var(--green); }
  #printerBar {
    display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
    padding: 10px 14px; margin-bottom: 14px; border-radius: 8px;
    font-weight: 700; border: 1px solid var(--border); background: var(--cat-bg);
  }
  #printerBar.ok  { background: #D4EDDA; border-color: #A8D8B9; color: #276437; }
  #printerBar.bad { background: #F8D7DA; border-color: #F1AEB5; color: #8B1A1A; }
  #printerBar button { margin-left: auto; font-size: .9rem; }
  #scanNotReady { cursor: pointer; font-weight: 700; }
  .lbl-result { display: flex; gap: 16px; align-items: flex-start; margin-top: 16px; }
  #status { flex: 1; font-size: 1.1rem; font-weight: 700; }
  #preview {
    flex: 0 0 auto; width: 1.2in; height: auto; display: none;
    border: 1px solid #999; border-radius: 6px; background: #fff;
  }
  #history { list-style: none; margin-top: 14px; font-size: .9rem; color: #555; }
  #history li { padding: 4px 0; border-bottom: 1px solid var(--border); }
  #history li.err { color: var(--red); }

  /* Print-dialog fallback: the label alone on a 2.4" x 3.9" (DK-1202) page.
     Hidden on screen except while fitLabel() measures it off to the side. */
  @page { size: 2.4in 3.9in; margin: 0; }
  #label {
    display: none; flex-direction: column; justify-content: center;
    gap: 0.15in; width: 2.4in; height: 3.9in; box-sizing: border-box;
    padding: 0.15in; overflow: hidden; background: #fff;
    font-family: Arial, Helvetica, sans-serif; color: #000;
    text-align: center; line-height: 1.2; overflow-wrap: break-word;
  }
  #label.measuring { display: flex; position: fixed; left: -10in; top: 0; }
  @media print {
    html, body { background: #fff; margin: 0; padding: 0; min-height: 0; }
    /* Only the label prints: no site header, station card or footer. */
    body > *:not(#label) { display: none !important; }
    #label { display: flex; break-inside: avoid; }
  }
  /* The rectangle hugs the group, about one font size tall. */
  #label .lbl-grp {
    align-self: center; max-width: 100%; box-sizing: border-box;
    overflow: hidden; padding: 0.1em 0.3em; line-height: 1;
    border: 3px solid #000; border-radius: 8px;
    font-size: 48pt; font-weight: 800; white-space: nowrap;
  }
  #label .lbl-name { font-size: 16pt; font-weight: 700; }
  #label .lbl-addr { font-size: 16pt; }
</style>

<div class="lbl-station">
  <div id="scanNotReady" class="banner error" role="alert" style="display:none;">
    ⚠ This page is not receiving the scanner — tap here, then scan again.
  </div>
  <div id="printerBar">
    <span id="printerText">Checking for the label printer…</span>
    <button type="button" id="printerBtn" class="btn btn-secondary" style="display:none;"></button>
  </div>
  <div class="card">
    <h2>Delivery Address Labels</h2>
    <label for="orderInput">Scan the client barcode from the Delivery Order Form, the Packing &amp; Delivery List or the OrderAhead barcode sheet, or type it (C12)</label>
    <input type="text" id="orderInput" autocomplete="off"
           autocapitalize="characters" autocorrect="off" spellcheck="false"
           placeholder="Client barcode (C12)" autofocus>
    <div class="lbl-result">
      <div id="status" role="status" aria-live="polite"></div>
      <canvas id="preview" width="696" height="1109" aria-label="Last label printed"></canvas>
    </div>
    <ul id="history"></ul>
  </div>
</div>

<div id="label" aria-hidden="true">
  <div class="lbl-grp"></div>
  <div class="lbl-name"></div>
  <div class="lbl-addr"></div>
</div>

<script src="ql1100.js?v=<?= (int)@filemtime(__DIR__ . '/ql1100.js') ?>"></script>
<script>
const input   = document.getElementById('orderInput');
const status  = document.getElementById('status');
const history = document.getElementById('history');
const label   = document.getElementById('label');
const preview = document.getElementById('preview');
const notReady = document.getElementById('scanNotReady');
const queue = [];     // codes scanned, waiting their turn to print
let working = false;  // queue is being worked through

// ── Keeping the scanner's keystrokes in the order field ───────────────────
// The scanner is a USB keyboard: its digits and Enter only count if they land
// in the field. Same three guards as the scan station (scan/scan.php):
// focus kept on the field, stray keys steered into it, and the field's link
// to the keyboard re-made when the tablet wakes (Chrome on Android can drop it
// while still reporting the field focused).
function refocus() {
  if (document.activeElement !== input) input.focus();
}
function resetFocus() { input.blur(); input.focus(); }
document.addEventListener('click', refocus);
document.addEventListener('focusin', (e) => { if (e.target !== input) setTimeout(refocus, 0); });
window.addEventListener('load', refocus);
setInterval(() => {
  refocus();
  notReady.style.display = document.hasFocus() ? 'none' : '';
}, 500);
notReady.addEventListener('click', resetFocus);

function onWake() { setTimeout(resetFocus, 150); keepAwake(); }
document.addEventListener('visibilitychange', () => { if (!document.hidden) onWake(); });
window.addEventListener('focus', (e) => { if (e.target === window) onWake(); });
window.addEventListener('pageshow', (e) => { if (e.persisted) onWake(); });

const keyTimes = [];       // recent character keydowns, any target
let lastTerminatorAt = 0;  // the last Enter/Tab anywhere
// Character keys in a scanner-speed burst just now, with nothing in the field
// to show for them: the scan went astray. 'Unidentified' / 229 is how Chrome on
// Android reports a key its keyboard layer took over.
function looksLikeLostBurst() {
  const now = Date.now();
  const recent = keyTimes.filter((t) => t > Math.max(lastTerminatorAt, now - 1000));
  return recent.length >= 3 && now - recent[recent.length - 1] < 300;
}
window.addEventListener('keydown', (e) => {
  if (e.ctrlKey || e.altKey || e.metaKey) return;
  const k = e.key || '';
  if (k.length === 1 || k === 'Unidentified' || e.keyCode === 229) {
    keyTimes.push(Date.now());
    if (keyTimes.length > 64) keyTimes.shift();
  }
  if (e.target === input) return; // the field's own handler has it
  if (k === 'Enter' || k === 'Tab') {
    if (input.value.trim()) { e.preventDefault(); submitOrder(); }
    else lastTerminatorAt = Date.now();
    return;
  }
  // A stray character: into the field, and focus with it for the rest.
  if (k.length === 1 && k !== ' ') {
    e.preventDefault();
    refocus();
    const a = input.selectionStart ?? input.value.length;
    const b = input.selectionEnd ?? input.value.length;
    input.setRangeText(k, a, b, 'end');
  }
}, true);

input.addEventListener('keydown', (e) => {
  // Scanners end a read with Enter (or Tab, if so configured).
  if (e.key !== 'Enter' && e.key !== 'Tab') return;
  e.preventDefault();
  if (!input.value.trim() && looksLikeLostBurst()) {
    show('A scan reached this page but not the order box, so nothing printed. Scan it again.', false);
    resetFocus();
  }
  lastTerminatorAt = Date.now();
  submitOrder();
});

// Keep the tablet's screen on: a sleeping tablet can power down its USB port,
// which drops both the scanner and the printer.
let wakeLock = null;
async function keepAwake() {
  try {
    if (navigator.wakeLock && !wakeLock && !document.hidden) {
      wakeLock = await navigator.wakeLock.request('screen');
      wakeLock.addEventListener('release', () => { wakeLock = null; });
    }
  } catch (e) { /* not allowed here; the screen may sleep */ }
}
keepAwake();

function show(msg, ok) {
  status.textContent = msg;
  status.style.color = ok ? '#276437' : 'var(--red)';
  const li = document.createElement('li');
  li.textContent = new Date().toLocaleTimeString() + ' — ' + msg;
  if (!ok) li.className = 'err';
  history.prepend(li);
  while (history.children.length > 10) history.lastChild.remove();
}

// ── Label printer status ───────────────────────────────────────────────────
const printerBar  = document.getElementById('printerBar');
const printerText = document.getElementById('printerText');
const printerBtn  = document.getElementById('printerBtn');

QL1100.onchange = (s) => {
  let text, cls = '', btn = '';
  switch (s.status) {
    case 'unsupported':
      text = 'This browser can’t reach a USB label printer — labels open the print dialog. '
           + 'Use Chrome to print without it.';
      break;
    case 'connecting':
      text = 'Connecting to the label printer…';
      break;
    case 'ready':
      text = '✓ Label printer ready' + (s.media ? ' · ' + s.media : '');
      cls = 'ok';
      break;
    case 'error':
      text = '⚠ ' + s.message;
      cls = 'bad';
      btn = QL1100.connected() ? 'Check again' : 'Connect printer';
      break;
    default: // disconnected
      text = (s.message ? s.message + ' ' : '')
           + 'Label printer not connected — labels open the print dialog until it is.';
      cls = 'bad';
      btn = 'Connect printer';
  }
  printerText.textContent = text;
  printerBar.className = cls;
  printerBtn.textContent = btn;
  printerBtn.style.display = btn ? '' : 'none';
};
printerBtn.addEventListener('click', () => {
  if (QL1100.connected()) QL1100.check();
  else QL1100.choose();
});
QL1100.init();

// ── The label, drawn for the printer ──────────────────────────────────────
// Same layout as the print-dialog label and the address-label sheet: the
// group large in a box, over the name (bold) and the address. Drawn at the
// printer's 300 dpi on the DK-1202's printable area; sizes in points are the
// sheet's, converted to dots.
const PT = 300 / 72;
const FONT = 'Arial, Helvetica, sans-serif';

function wrapLines(ctx, text, maxW) {
  const lines = [];
  let line = '';
  const push = (w) => {
    // A word too long for a line on its own breaks between characters.
    while (ctx.measureText(w).width > maxW && w.length > 1) {
      let n = w.length - 1;
      while (n > 1 && ctx.measureText(w.slice(0, n)).width > maxW) n--;
      lines.push(w.slice(0, n));
      w = w.slice(n);
    }
    return w;
  };
  // Words break at spaces, and after a hyphen ("Fitzgerald-" / "Montgomery").
  for (const word of String(text).split(/\s+/).filter(Boolean)) {
    word.split(/(?<=-)(?=.)/).forEach((part, j) => {
      const sep = (line && j === 0) ? ' ' : '';
      const tryLine = line + sep + part;
      if (ctx.measureText(tryLine).width <= maxW) { line = tryLine; return; }
      if (line) lines.push(line);
      line = push(part);
    });
  }
  if (line) lines.push(line);
  return lines;
}

function drawLabel(canvas, c) {
  const W = canvas.width, H = canvas.height;
  const ctx = canvas.getContext('2d');
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, W, H);
  ctx.fillStyle = ctx.strokeStyle = '#000';

  const pad = 20, innerW = W - 2 * pad, innerH = H - 2 * pad;
  const border = 9, radius = 25, gap = Math.round(0.15 * 300);

  // Group: 48pt, stepped down (to 16pt) until its box fits the width.
  let gs = 48 * PT;
  const boxW = () => ctx.measureText(c.group).width + 0.6 * gs + 2 * border;
  for (;;) {
    ctx.font = 'bold ' + gs + 'px ' + FONT;
    if (boxW() <= innerW || gs <= 16 * PT) break;
    gs -= 2 * PT;
  }
  const gw = Math.min(innerW, boxW());
  const gh = gs * 1.2 + 2 * border;

  // Name and address: 16pt, stepped down (to 9pt) until everything fits.
  const addrParts = [c.address, c.city].filter((s) => String(s || '').trim() !== '');
  let ts = 16 * PT, nameLines, addrLines, total;
  for (;;) {
    ctx.font = 'bold ' + ts + 'px ' + FONT;
    nameLines = wrapLines(ctx, c.name, innerW);
    ctx.font = ts + 'px ' + FONT;
    addrLines = [].concat(...addrParts.map((s) => wrapLines(ctx, s, innerW)));
    const lh = ts * 1.2;
    total = gh + gap + nameLines.length * lh + (addrLines.length ? gap + addrLines.length * lh : 0);
    if (total <= innerH || ts <= 9 * PT) break;
    ts -= PT;
  }
  const lh = ts * 1.2;
  let y = Math.max(pad, (H - total) / 2);

  // The group box, text centred on its ink rather than its em box.
  const gx = (W - gw) / 2;
  ctx.lineWidth = border;
  ctx.beginPath();
  if (ctx.roundRect) ctx.roundRect(gx + border / 2, y + border / 2, gw - border, gh - border, radius);
  else ctx.rect(gx + border / 2, y + border / 2, gw - border, gh - border);
  ctx.stroke();
  ctx.font = 'bold ' + gs + 'px ' + FONT;
  ctx.textAlign = 'center';
  ctx.textBaseline = 'alphabetic';
  const m = ctx.measureText(c.group);
  ctx.save();
  ctx.beginPath();
  ctx.rect(gx + border, y, gw - 2 * border, gh);
  ctx.clip(); // a group still too wide at 16pt is cut at the box, as on the sheet
  ctx.fillText(c.group, W / 2,
    y + gh / 2 + (m.actualBoundingBoxAscent - m.actualBoundingBoxDescent) / 2);
  ctx.restore();
  y += gh + gap;

  ctx.textBaseline = 'middle';
  ctx.font = 'bold ' + ts + 'px ' + FONT;
  for (const ln of nameLines) { ctx.fillText(ln, W / 2, y + lh / 2); y += lh; }
  if (addrLines.length) y += gap;
  ctx.font = ts + 'px ' + FONT;
  for (const ln of addrLines) { ctx.fillText(ln, W / 2, y + lh / 2); y += lh; }
}

// ── The label, for the print dialog (no printer connected) ────────────────
// Step the group's font down from 48pt until a long group name fits the label
// width (16pt floor, the name size), then shrink the whole label's type if a
// long name or address would run off the bottom.
function fitLabel() {
  const grp = label.querySelector('.lbl-grp');
  grp.style.fontSize = '';
  label.querySelectorAll('.lbl-name, .lbl-addr').forEach((el) => { el.style.fontSize = ''; });
  for (let pt = 48; pt > 16 && grp.scrollWidth > grp.clientWidth; pt -= 2) {
    grp.style.fontSize = (pt - 2) + 'pt';
  }
  for (let pt = 16; pt > 9 && label.scrollHeight > label.clientHeight; pt -= 1) {
    label.querySelectorAll('.lbl-name, .lbl-addr').forEach((el) => { el.style.fontSize = (pt - 1) + 'pt'; });
  }
}

// Resolves when the print dialog closes (printed or cancelled).
function printDialog(c) {
  label.querySelector('.lbl-grp').textContent  = c.group;
  label.querySelector('.lbl-name').textContent = c.name;
  const addr = label.querySelector('.lbl-addr');
  addr.textContent = c.address;
  if (c.city) { addr.appendChild(document.createElement('br')); addr.appendChild(document.createTextNode(c.city)); }
  // Measure at print size, off-screen for a moment while fitLabel() checks it.
  label.classList.add('measuring');
  fitLabel();
  label.classList.remove('measuring');
  return new Promise((resolve) => {
    const done = () => { clearTimeout(t); resolve(); };
    // Fallback for browsers that never fire afterprint.
    const t = setTimeout(() => { window.removeEventListener('afterprint', done); resolve(); }, 3000);
    window.addEventListener('afterprint', done, { once: true });
    window.print();
  });
}

// ── Client barcodes → labels ──────────────────────────────────────────────
// Scans queue up, so a second sheet scanned while a label is still printing
// waits its turn instead of being lost. "C12" is a client; digits alone are an
// order number off an older Packing & Delivery List (the server sorts it out).
function submitOrder() {
  const raw = input.value.trim().toUpperCase().replace(/\s+/g, '');
  input.value = '';
  if (raw === '') return;
  queue.push(raw);
  if (working) show(raw + ' is next in line.', true);
  else workQueue();
}

async function workQueue() {
  working = true;
  while (queue.length) {
    await printOrder(queue.shift());
    refocus();
  }
  working = false;
}

async function printOrder(raw) {
  let d;
  try {
    const r = await fetch(location.pathname, {
      method: 'POST', body: new URLSearchParams({ code: raw }), credentials: 'same-origin',
    });
    d = await r.json();
  } catch (e) {
    show(raw + ': lookup failed — ' + e.message, false);
    return;
  }
  if (!d.ok) { show(d.error || 'Lookup failed.', false); return; }

  const who = d.name + ' — ' + d.group + ' (' + d.ref + ')';
  drawLabel(preview, d);
  preview.style.display = 'block';
  if (QL1100.connected()) {
    status.textContent = 'Printing label for ' + who + '…';
    status.style.color = '#555';
    const res = await QL1100.print(preview);
    if (res.ok) show('Printed label for ' + who, true);
    else show('Label NOT printed for ' + who + ': ' + res.error, false);
  } else {
    show('Label for ' + who + ' sent to the print dialog', true);
    await printDialog(d);
  }
}
</script>
<?php renderFoot(); ?>
