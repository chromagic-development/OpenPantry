// Brother QL-1100 label printing straight over USB (WebUSB), with no print
// dialog and no printer driver: the page draws the label on a canvas, this file
// turns it into Brother raster commands and sends them down the cable. Chrome
// (Android or desktop) only; other browsers have no navigator.usb.
//
// The byte layout follows Brother's QL raster command reference as implemented
// by the brother_ql Python library (pklaus/brother_ql): models.py gives the
// QL-1100 162 bytes (1296 pins) per raster line and a 44-dot extra right
// offset; labels.py gives DK-1202 (62 x 100 mm die-cut) a 696 x 1109 dot
// printable area and a 12-dot right offset.
//
// Usage:
//   QL1100.onchange = (state) => …     // state: {status, message, media}
//   QL1100.init()                      // reconnects a printer allowed before
//   QL1100.choose()                    // from a tap: Chrome's device picker
//   QL1100.check()                     // re-reads the printer's status
//   await QL1100.print(canvas)         // canvas is LABEL_W x LABEL_H
(function () {
  'use strict';

  const BROTHER_VENDOR = 0x04f9;
  const BYTES_PER_ROW  = 162;            // QL-1100: 1296 pins
  const LABEL_W = 696, LABEL_H = 1109;   // DK-1202 printable dots at 300 dpi
  const MEDIA_W_MM = 62, MEDIA_L_MM = 100;
  const RIGHT_OFFSET = 12 + 44;          // label offset_r + model offset
  const DARK_BELOW = 180;                // luminance under this prints black
  const STATUS_LEN = 32;

  const ERR1 = ['No media', 'End of labels', 'Cutter jam', '', 'Printer busy',
                'Printer turned off', '', 'Fan error'];
  const ERR2 = ['Wrong labels loaded', 'Buffer full', 'Communication error',
                'Buffer full', 'Cover open', 'Cancelled', 'Labels cannot be fed',
                'System error'];

  const st = {
    device: null, epIn: 0, epOut: 0, gen: 0,
    buf: [], waiters: [],
    status: 'disconnected', message: '', media: '',
  };

  const api = {
    LABEL_W, LABEL_H,
    onchange: null,
    supported: () => !!(navigator.usb && navigator.usb.getDevices),
    ready: () => st.status === 'ready',
    connected: () => !!st.device,
    state: () => ({ status: st.status, message: st.message, media: st.media }),
    init, choose, attach, check, print, buildJob,
  };
  window.QL1100 = api;

  function setState(status, message, media) {
    st.status = status;
    st.message = message || '';
    if (media !== undefined) st.media = media;
    if (api.onchange) api.onchange(api.state());
  }

  // ── Connecting ───────────────────────────────────────────────────────────
  async function init() {
    if (!api.supported()) { setState('unsupported'); return; }
    navigator.usb.addEventListener('connect', (e) => {
      if (e.device.vendorId === BROTHER_VENDOR && !st.device) attach(e.device);
    });
    navigator.usb.addEventListener('disconnect', (e) => {
      if (e.device === st.device) drop('Printer unplugged or turned off.');
    });
    const devs = (await navigator.usb.getDevices())
      .filter((d) => d.vendorId === BROTHER_VENDOR);
    if (devs.length) await attach(devs[0]);
    else setState('disconnected');
  }

  // Must run from a tap or click: Chrome only shows its picker for one.
  async function choose() {
    let dev;
    try {
      dev = await navigator.usb.requestDevice({ filters: [{ vendorId: BROTHER_VENDOR }] });
    } catch (e) {
      return; // picker closed without a choice
    }
    await attach(dev);
  }

  async function attach(dev) {
    if (st.device && st.device !== dev) await release();
    setState('connecting', 'Connecting to the printer…');
    try {
      if (!dev.opened) await dev.open();
      if (!dev.configuration) await dev.selectConfiguration(1);
      // The printer-class interface (class 7) and its two bulk endpoints.
      let iface = null;
      for (const i of dev.configuration.interfaces) {
        if (i.alternates.some((a) => a.interfaceClass === 7)) { iface = i; break; }
      }
      if (!iface) iface = dev.configuration.interfaces[0];
      const alt = iface.alternates.find((a) => a.interfaceClass === 7) || iface.alternates[0];
      try {
        await dev.claimInterface(iface.interfaceNumber);
      } catch (e) {
        throw new Error('Another program holds the printer (on a PC, its printer '
                      + 'driver does), so labels go through the print dialog instead.');
      }
      if (alt.alternateSetting) await dev.selectAlternateInterface(iface.interfaceNumber, alt.alternateSetting);
      const bulk = (dir) => alt.endpoints.find((ep) => ep.type === 'bulk' && ep.direction === dir);
      if (!bulk('out')) throw new Error('This USB device is not a label printer.');
      st.device = dev;
      st.epOut  = bulk('out').endpointNumber;
      st.epIn   = bulk('in') ? bulk('in').endpointNumber : 0;
      st.buf = [];
      const gen = ++st.gen;
      if (st.epIn) readLoop(dev, gen);
      setState('ready', '', '');
      await check(); // reports the loaded labels, or what is wrong
    } catch (e) {
      st.device = null;
      try { if (dev.opened) await dev.close(); } catch (e2) { /* already gone */ }
      setState('error', e.message || String(e));
    }
  }

  function drop(message) {
    st.gen++;
    st.device = null;
    rejectWaiters(new Error(message));
    setState('disconnected', message, '');
  }

  async function release() {
    const dev = st.device;
    st.gen++;
    st.device = null;
    try { if (dev && dev.opened) await dev.close(); } catch (e) { /* ignore */ }
  }

  // ── Status replies ───────────────────────────────────────────────────────
  // One read is always outstanding; 32-byte status packets from it go to
  // whoever is waiting for one. A printer with nothing to say may answer reads
  // with empty packets, so an empty one pauses the loop briefly.
  async function readLoop(dev, gen) {
    while (st.gen === gen) {
      let r;
      try {
        r = await dev.transferIn(st.epIn, 64);
      } catch (e) {
        if (st.gen === gen) drop('Lost the printer connection.');
        return;
      }
      if (st.gen !== gen) return;
      if (r.status === 'stall') {
        try { await dev.clearHalt('in', st.epIn); } catch (e) { /* ignore */ }
        continue;
      }
      const n = r.data ? r.data.byteLength : 0;
      if (!n) { await sleep(100); continue; }
      for (let i = 0; i < n; i++) st.buf.push(r.data.getUint8(i));
      for (;;) {
        const at = findHeader(st.buf);
        if (at < 0) { st.buf = st.buf.slice(-2); break; }
        if (st.buf.length - at < STATUS_LEN) { st.buf = st.buf.slice(at); break; }
        const pkt = st.buf.slice(at, at + STATUS_LEN);
        st.buf = st.buf.slice(at + STATUS_LEN);
        deliver(parseStatus(pkt));
      }
    }
  }

  function findHeader(b) {
    for (let i = 0; i + 2 < b.length; i++) {
      if (b[i] === 0x80 && b[i + 1] === 0x20 && b[i + 2] === 0x42) return i;
    }
    return -1;
  }

  function parseStatus(p) {
    const e1 = p[8], e2 = p[9];
    const errors = [];
    for (let b = 0; b < 8; b++) {
      if ((e1 & (1 << b)) && ERR1[b]) errors.push(ERR1[b]);
      if ((e2 & (1 << b)) && ERR2[b]) errors.push(ERR2[b]);
    }
    return {
      errors,
      mediaWidth: p[10], mediaType: p[11], mediaLength: p[17],
      type: p[18],   // 0 reply, 1 printing done, 2 error, 5 notice, 6 phase change
      phase: p[19],  // 0 waiting, 1 printing
    };
  }

  function deliver(s) {
    const w = st.waiters.find((x) => x.want(s));
    if (!w) return;
    st.waiters.splice(st.waiters.indexOf(w), 1);
    clearTimeout(w.timer);
    w.resolve(s);
  }

  // Resolves with the next status packet that `want` accepts, or null after
  // `ms` without one.
  function waitStatus(want, ms) {
    return new Promise((resolve, reject) => {
      const w = { want, resolve, reject };
      w.timer = setTimeout(() => {
        st.waiters.splice(st.waiters.indexOf(w), 1);
        resolve(null);
      }, ms);
      st.waiters.push(w);
    });
  }

  function rejectWaiters(err) {
    const ws = st.waiters.splice(0);
    ws.forEach((w) => { clearTimeout(w.timer); w.reject(err); });
  }

  function mediaText(s) {
    if (!s.mediaWidth) return 'no labels loaded';
    return s.mediaLength
      ? s.mediaWidth + ' × ' + s.mediaLength + ' mm labels'
      : s.mediaWidth + ' mm continuous tape';
  }

  // What stops a DK-1202 label printing now, or '' if nothing does.
  function problem(s) {
    if (s.errors.length) return s.errors.join(', ');
    if (s.mediaWidth !== MEDIA_W_MM || s.mediaLength !== MEDIA_L_MM) {
      return 'Load DK-1202 (62 × 100 mm) labels — the printer has ' + mediaText(s) + '.';
    }
    return '';
  }

  // Ask the printer for its status. Returns the parsed reply, or null if it
  // has no status channel or didn't answer.
  async function check() {
    if (!st.device || !st.epIn) return null;
    const reply = waitStatus((s) => s.type === 0x00, 2000);
    const req = new Uint8Array(200 + 2 + 3);
    req.set([0x1B, 0x40, 0x1B, 0x69, 0x53], 200); // invalidate, ESC @, ESC i S
    await send(req);
    const s = await reply;
    if (s) {
      const bad = problem(s);
      setState(bad ? 'error' : 'ready', bad, mediaText(s));
    }
    return s;
  }

  async function send(bytes) {
    const CHUNK = 16384;
    for (let i = 0; i < bytes.length; i += CHUNK) {
      const r = await st.device.transferOut(st.epOut, bytes.subarray(i, i + CHUNK));
      if (r.status !== 'ok') throw new Error('USB transfer ' + r.status);
    }
  }

  // ── Printing ─────────────────────────────────────────────────────────────
  // Prints one label from a LABEL_W x LABEL_H canvas. Resolves to
  // {ok: true} once the printer reports it printed (or, if it never reports,
  // once the data is sent), or {ok: false, error} saying what went wrong.
  async function print(canvas) {
    if (!st.device) return { ok: false, error: 'The label printer is not connected.' };
    try {
      const before = await check();
      if (before && problem(before)) return { ok: false, error: problem(before) };
      const img = canvas.getContext('2d').getImageData(0, 0, LABEL_W, LABEL_H);
      const done = st.epIn
        ? waitStatus((s) => s.type === 0x01 || s.type === 0x02 || s.errors.length > 0, 20000)
        : Promise.resolve(null);
      await send(buildJob(img));
      const s = await done;
      if (s && (s.type === 0x02 || s.errors.length)) {
        const why = problem(s) || 'Printer error';
        setState('error', why, mediaText(s));
        return { ok: false, error: why };
      }
      setState('ready', '', st.media);
      return { ok: true, confirmed: !!s };
    } catch (e) {
      return { ok: false, error: e.message || String(e) };
    }
  }

  // The full raster job for one DK-1202 label from RGBA pixels (LABEL_W x
  // LABEL_H), in brother_ql's order: mode switch, invalidate, initialize, mode
  // switch, print information, auto cut, cut every label, expanded mode, feed
  // margin, raster lines, print. No compression.
  function buildJob(img) {
    const head = [0x1B, 0x69, 0x61, 0x01];                   // ESC i a 1: raster mode
    for (let i = 0; i < 200; i++) head.push(0x00);          // invalidate
    head.push(0x1B, 0x40);                                  // ESC @: initialize
    head.push(0x1B, 0x69, 0x61, 0x01);                      // ESC i a 1
    head.push(0x1B, 0x69, 0x7A,                             // ESC i z: print information
              0xCE,                                         //   recover | kind | width | length | quality
              0x0B, MEDIA_W_MM, MEDIA_L_MM,                 //   die-cut, 62 mm, 100 mm
              LABEL_H & 0xFF, (LABEL_H >> 8) & 0xFF, 0, 0,  //   raster lines, little-endian
              0x00, 0x00);                                  //   first page
    head.push(0x1B, 0x69, 0x4D, 0x40);                      // ESC i M: auto cut on
    head.push(0x1B, 0x69, 0x41, 0x01);                      // ESC i A: cut every label
    head.push(0x1B, 0x69, 0x4B, 0x08);                      // ESC i K: cut at end
    head.push(0x1B, 0x69, 0x64, 0x00, 0x00);                // ESC i d: no feed margin (die-cut)

    const out = new Uint8Array(head.length + LABEL_H * (3 + BYTES_PER_ROW) + 1);
    out.set(head);
    let p = head.length;
    const px = img.data;
    for (let y = 0; y < LABEL_H; y++) {
      out[p++] = 0x67; out[p++] = 0x00; out[p++] = BYTES_PER_ROW;   // g: one raster line
      // Lines go out mirrored: label column x sits at pin RIGHT_OFFSET + (LABEL_W-1-x),
      // pin 0 being the high bit of the first byte. A set bit prints black.
      for (let x = 0; x < LABEL_W; x++) {
        const i = (y * LABEL_W + x) * 4;
        const lum = 0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2];
        if (lum < DARK_BELOW) {
          const k = RIGHT_OFFSET + (LABEL_W - 1 - x);
          out[p + (k >> 3)] |= 0x80 >> (k & 7);
        }
      }
      p += BYTES_PER_ROW;
    }
    out[p] = 0x1A;                                          // print, last page
    return out;
  }

  function sleep(ms) { return new Promise((r) => setTimeout(r, ms)); }
})();
