<?php
// Laser-scanner page. The hardware acts as a keyboard wedge: it types the
// barcode digits then sends Enter. The first scan auto-creates a new order;
// the End / Cancel buttons close or discard it respectively.
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
requireAllowedIP();
// activeScanOrder(), not currentOpenOrder(): this station may be assisting an
// order another station started (team scanning), in which case that shared
// order is the one this page scans into.
$myStation = currentStationId();
// Sticky assist: a station left in assist mode joins the next open order by
// itself. Runs before the order is resolved, so a reload between households
// paints the new order rather than an idle bar it would have to poll out of.
autoJoinNextAssist();
$order     = activeScanOrder();
$isAssist  = $order ? (bool)$order['is_assist'] : false;
// On until Leave Assist, whether or not there is an order to help right now.
$assistMode = assistModeOn();
// In assist mode between orders: no order, but not free either — the bar shows
// Leave Assist and the next scan joins the next order instead of starting one.
$waiting    = !$order && $assistMode;
// This station's own sliding switch: does it sound the scan tone when it
// records an item while assisting? Per station and persistent (station_prefs),
// so it is remembered the next time this device assists. Defaults to on.
$scanBeepOn = stationScanBeep();
// The scan table is rendered client-side, so a mid-order refresh would
// otherwise show an empty list with no ✕ buttons — leaving the operator no way
// to remove a mistake short of ending the order. Ship the open order's existing
// scans to the client and let appendRow() hydrate them on load. Same rows the
// sync poll returns, so hydration and live redraw can't drift apart.
$bootScans   = $order ? orderScanRows((int)$order['id']) : [];
$assistCount = $order ? orderAssistCount((int)$order['id']) : 0;
// Orders on other stations this one could offer to help with. Only computed
// when idle — a station already working an order isn't free to assist.
$assistable  = $order ? [] : assistableOrders();
// The scan page is gated by IP rather than by password, so most stations have
// nobody signed in. When someone is — administrator or supervisor — the Assist
// card also offers End and Cancel for each of those orders. That is the only
// way to clear an order whose station has gone away (laptop closed, tablet
// carried off): its owner is the only station allowed to close it, and the
// owner is exactly what is missing, so it stays open forever, keeps showing up
// as assistable, and keeps being re-joined by any station in sticky assist
// mode. See 'remote_end' / 'remote_cancel' in api_order.php.
$authRole       = fpAuthRole();
$canRemoteClose = $authRole !== '';
// Tare (ounces) subtracted from each entered produce weight; converted to lb
// for the client-side weight math.
$tareLbs = (float)(setting('tare_oz', '0') ?? 0) / 16.0;
// Settings → Ignore Unknown Items. On, a packaged UPC that can't be named is
// waved past instead of opening the "Identify this item" window.
$ignoreUnknown = (setting('ignore_unknown_items', '0') ?? '0') === '1';
// End/Cancel reload the page with these params so the confirmation survives
// the refresh. Only honored when no order is open (a new scan supersedes it).
$closedMsg = '';
if (!$order) {
  if (!empty($_GET['closed'])) {
    $closedMsg = 'Order #' . (int)$_GET['closed'] . ' closed'
               . (!empty($_GET['at']) ? ' at ' . htmlspecialchars($_GET['at']) : '');
  } elseif (!empty($_GET['cancelled'])) {
    $closedMsg = 'Order #' . (int)$_GET['cancelled'] . ' cancelled — scans discarded';
  }
}
renderHead('Scan');
// Menu/subnav intentionally omitted — the scan station is a focused kiosk flow.
?>
<div class="container scan-page">
 <div class="scan-layout">
  <div class="scan-col">
  <div id="orderBar" class="card" style="display:flex; align-items:center; gap:14px; flex-wrap:wrap;">
    <div style="flex:1 1 200px;">
      <div style="font-size:.75rem; text-transform:uppercase; color:#777;">
        <span id="orderBarEyebrow"><?= $isAssist ? 'Assisting Order' : ($waiting ? 'Assist Mode' : 'Current Order') ?></span>
        <!-- Owner-side team indicator. Hidden until a helper actually joins, so
             a single-station pantry never sees it. -->
        <span id="teamPill" class="team-pill"
              style="<?= (!$isAssist && $assistCount > 0) ? '' : 'display:none;' ?>">👥
          <span id="teamPillCount"><?= (int)$assistCount ?></span> assisting</span>
      </div>
      <div id="orderNumLabel" style="font-size:1.8rem; font-weight:800; color:var(--brown);">
        <?= $order ? '#' . (int)$order['id'] : ($waiting ? '— waiting —' : '— not started —') ?>
      </div>
      <div id="orderStartLabel" style="font-size:.8rem; color:#777;">
        <?php if ($order && $isAssist): ?>
          Started <?= htmlspecialchars($order['started_at']) ?> on another station
        <?php elseif ($order): ?>
          Started <?= htmlspecialchars($order['started_at']) ?>
        <?php elseif ($waiting): ?>
          Waiting for the next order to assist
        <?php else: ?>
          <?= $closedMsg ?: 'Scan an item to begin a new order' ?>
        <?php endif; ?>
      </div>
    </div>
    <!-- Owner controls. A helper never gets these: ending or cancelling the
         shared order stays with the station that started it. -->
    <div id="ownerControls" style="display:<?= ($isAssist || $waiting) ? 'none' : 'flex' ?>; gap:8px;">
      <button id="btnEnd"    class="btn btn-primary" <?= ($order && !$isAssist) ? '' : 'disabled' ?>>■ End Order</button>
      <button id="btnCancel" class="btn btn-danger"  <?= ($order && !$isAssist) ? '' : 'disabled' ?>>✕ Cancel Order</button>
    </div>
    <!-- Helper-side controls. The beep switch is here because the beep is
         here: an assisting station confirms each item out loud on its own
         speaker, and its operator is the one who decides whether they want
         that. -->
    <div id="assistControls" style="display:<?= ($isAssist || $waiting) ? 'flex' : 'none' ?>; gap:12px; align-items:center;">
      <label class="switch-row" for="beepSwitch"
             title="Sound a scan tone on this station each time you scan an item.">
        <span class="switch">
          <input type="checkbox" id="beepSwitch" <?= $scanBeepOn ? 'checked' : '' ?>>
          <span class="switch-track" aria-hidden="true"></span>
        </span>
        <span>🔔 Beep on each scan</span>
      </label>
      <button id="btnLeaveAssist" class="btn btn-secondary">⎋ Leave Assist</button>
    </div>
  </div>

  <!-- ── Team scanning: offer to help an order open on another station ──
       Rendered only when this station is idle and another one is mid-order, so
       a pantry running a single scanner never sees it. Kept in sync (shown,
       hidden, refreshed) by the sync poll. -->
  <div id="assistCard" class="card" style="<?= $assistable ? '' : 'display:none;' ?>">
    <div style="font-size:.75rem; text-transform:uppercase; color:#777; margin-bottom:8px;">
      Another station is scanning
    </div>
    <!-- Shown only to a signed-in administrator or supervisor, since only they
         get the End / Cancel buttons on the rows below. -->
    <div id="assistAdminNote" class="assist-note"
         style="<?= $canRemoteClose ? '' : 'display:none;' ?>">
      Signed in as <?= $authRole === 'supervisor' ? 'supervisor' : 'administrator' ?> —
      you can close one of these orders from here if the station that started it
      is no longer in use.
    </div>
    <div id="assistList"><?php foreach ($assistable as $a): ?>
      <div class="assist-row">
        <div>
          <div class="assist-order">Order #<?= (int)$a['id'] ?></div>
          <div class="assist-meta">
            started <?= htmlspecialchars(date('g:i A', strtotime($a['started_at']))) ?>
            · <?= (int)$a['scan_count'] ?> item<?= (int)$a['scan_count'] === 1 ? '' : 's' ?>
            <?= (int)$a['assist_count'] > 0 ? ' · ' . (int)$a['assist_count'] . ' assisting' : '' ?>
          </div>
        </div>
        <div class="assist-actions">
          <button type="button" class="btn btn-secondary btn-assist"
                  data-order-id="<?= (int)$a['id'] ?>">+ Assist</button>
          <?php if ($canRemoteClose): ?>
          <button type="button" class="btn btn-primary btn-sm btn-remote-end"
                  data-order-id="<?= (int)$a['id'] ?>"
                  data-scan-count="<?= (int)$a['scan_count'] ?>"
                  title="Close order #<?= (int)$a['id'] ?> from here and deduct its items from inventory.">■ End</button>
          <button type="button" class="btn btn-danger btn-sm btn-remote-cancel"
                  data-order-id="<?= (int)$a['id'] ?>"
                  data-scan-count="<?= (int)$a['scan_count'] ?>"
                  title="Discard order #<?= (int)$a['id'] ?> and everything scanned into it.">✕ Cancel</button>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?></div>
  </div>

  <div class="card" id="scanCard">
    <h2>Scan Barcode</h2>
    <!-- One line only: the longer explanation cost ~110px of the left column
         every load, and the placeholder below already says the field takes a
         typed name as well as a barcode. -->
    <div class="banner info" id="scannerHint">
      <span style="font-size:1.2rem;">📷</span>
      <div><strong>Scanner ready</strong> — scan a barcode, or weigh produce
           first and scan its PLU once the weight is held.</div>
    </div>

    <!-- USB scale (HID POS). Hidden entirely on browsers without WebHID, so a
         station using the keyboard-wedge cable never sees a control it can't
         use. Shown by initScale() once support is confirmed. -->
    <div id="scaleBar" class="scale-bar" style="display:none;">
      <span id="scaleStatus" class="scale-status"></span>
      <button id="scaleConnect" type="button" class="btn btn-secondary scale-btn">⚖ Connect Scale</button>
    </div>

    <!-- A weight the scale has captured and is holding for its PLU. A strip on
         the page rather than a window, so it never takes the keyboard: the
         scanner goes on typing into the barcode field, other items can be
         scanned while the weight waits, and the first produce-by-the-pound
         code scanned (or name picked) is recorded with it. -->
    <div id="heldWeight" class="held-weight" role="status" style="display:none;">
      <div class="held-text">
        <strong>⚖ Weight held: <span id="heldWeightLbs">—</span></strong>
        <span>Scan its PLU or type its name when ready — other items can be
              scanned first.</span>
      </div>
      <button id="heldEnter" type="button" class="btn btn-secondary scale-btn">⌨ Enter PLU</button>
      <button id="heldDiscard" type="button" class="btn btn-secondary scale-btn">Discard Weight</button>
    </div>

    <!-- The other order of the same pair: a by-the-pound item identified before
         the scale has a weight for it. Same reasoning, same strip — the item
         waits here for the scale instead of in a window that would catch the
         next scan in its weight field. Stations with no USB scale connected
         still get the window, since typing is their only way to give a weight. -->
    <div id="waitProduce" class="held-weight" role="status" style="display:none;">
      <div class="held-text">
        <strong>⚖ <span id="waitProduceName">—</span> — waiting for the scale</strong>
        <span>It records when its weight settles — other items can be scanned
              meanwhile.</span>
      </div>
      <button id="waitType" type="button" class="btn btn-secondary scale-btn">⌨ Type Weight</button>
      <button id="waitCancel" type="button" class="btn btn-secondary scale-btn">Cancel Item</button>
    </div>

    <!-- Up whenever this page can't hear the scanner: another window or a
         system dialog has the keyboard, so a scan would go nowhere without a
         sound. Tapping anywhere on the page (this included) takes it back. -->
    <div id="scanNotReady" class="banner error" role="alert"
         style="display:none; cursor:pointer; font-weight:700;">
      ⚠ This page is not receiving the scanner — tap here, then scan again.
    </div>

    <label for="barcodeInput">Barcode or Item Name</label>
    <input type="text" id="barcodeInput" autocomplete="off" autocapitalize="off"
           autocorrect="off" spellcheck="false"
           placeholder="Scan or type barcode/item name…"
           style="font-size:1.4rem; font-family:monospace; letter-spacing:2px;"
           autofocus>

    <!-- Type-ahead results when the operator types a name instead of a barcode -->
    <div id="nameMatches" style="display:none;"></div>

    <div id="lastScanWrap" style="display:none; margin-top:12px;">
      <div style="font-size:.75rem; text-transform:uppercase; color:#777;">Last scan</div>
      <div id="lastScan" style="font-size:1.4rem; font-weight:800; color:var(--brown);"></div>
      <div id="lastScanMeta" style="font-size:.8rem; color:#777;"></div>
    </div>

  </div>
  </div><!-- /.scan-col -->

  <!-- Right pane: the live order. Height-capped so the table scrolls inside
       itself and the newest row (with its ✕) is always on screen. -->
  <div class="card" id="thisOrderCard">
    <div class="order-head">
      <h2 style="margin:0;">This Order</h2>
      <div class="order-head-btns">
        <button id="camStart" class="btn btn-primary">Start Camera</button>
        <button id="camStop"  class="btn btn-secondary" disabled>Stop Camera</button>
        <button id="btnRecipe" class="btn btn-secondary" <?= $order ? '' : 'disabled' ?>>🍲 Suggest Recipe</button>
      </div>
    </div>
    <!-- Camera viewfinder. html5-qrcode injects a <video> here on start; the
         div stays empty and hidden until then, so the laser station's layout is
         unchanged. Sits directly under its buttons and above the scan list, so
         on a phone the item you just scanned appears right below the preview. -->
    <div id="reader" style="display:none;"></div>
    <div class="stat-grid" style="margin-bottom:12px;">
      <div class="stat"><div class="v" id="statCount">0</div><div class="k">Items Scanned</div></div>
      <div class="stat"><div class="v" id="statUnique">0</div><div class="k">Unique Generics</div></div>
      <div class="stat"><div class="v" id="statWeight">0.0</div><div class="k">Produce lbs</div></div>
    </div>
    <div id="scanTableWrap">
      <table class="data" id="scanTable">
        <!-- The "Who" column only earns its space once two stations share the
             order; it is hidden (via .team-on on the wrapper) until then. -->
        <thead><tr>
          <th>Time</th><th>Generic</th><th>Kind</th><th class="col-who">Who</th><th class="num">Qty</th><th class="num">Lbs</th><th>Barcode</th><th class="col-x"></th>
        </tr></thead>
        <tbody></tbody>
      </table>
    </div>
  </div>
 </div><!-- /.scan-layout -->

  <!-- ── Unknown-UPC name-entry modal (blocks until save or cancel) ── -->
  <div id="namePrompt" class="wt-overlay" style="display:none;" aria-hidden="true">
    <div class="wt-modal" role="dialog" aria-modal="true" aria-labelledby="nameTitle">
      <div class="wt-header">
        <div id="nameEyebrow" class="wt-eyebrow">⚠ Unknown UPC</div>
        <h2 id="nameTitle" class="wt-title">Identify this item</h2>
        <div style="font-family:monospace; font-size:1rem; color:var(--brown); margin-top:6px;">
          <span id="nameUpc">—</span>
        </div>
      </div>
      <div class="wt-body">
        <p id="nameStdNote" style="font-size:.85rem; color:#777; margin-bottom:14px;">
          Open Food Facts has no record of this UPC. Enter a generic name
          to add it to the cache so future scans recognize it automatically.
        </p>
        <!-- Shown instead of the note above for a store-printed item label,
             where what gets saved is deliberately not the barcode on the
             package. Filled in by openNameModal(). -->
        <p id="nameStoreNote" style="display:none; font-size:.85rem; color:#777; margin-bottom:14px;"></p>
        <div style="margin-bottom:14px;">
          <label for="nameBrand" class="wt-label">Branded Name <span style="font-weight:400; color:#999;">(optional)</span></label>
          <input type="text" id="nameBrand" autocomplete="off" autocapitalize="words"
                 placeholder="e.g. Bumble Bee Solid White Tuna">
        </div>
        <div>
          <label for="nameGeneric" class="wt-label">Generic Name</label>
          <input type="text" id="nameGeneric" autocomplete="off" autocapitalize="words"
                 placeholder="e.g. Canned Tuna">
        </div>
      </div>
      <div class="wt-actions">
        <button id="nameCancel" type="button" class="btn btn-secondary wt-btn">Cancel</button>
        <button id="nameSubmit" type="button" class="btn btn-primary wt-btn wt-btn-primary">💾 Save &amp; Record</button>
      </div>
    </div>
  </div>

  <!-- ── Product-recall modal ──────────────────────────────────────────
       A recalled item is the one case where the right outcome is for the
       volunteer to stop, so this blocks rather than flashing a banner: a
       4-second message at the top of the card is missed by an operator who is
       looking at the cart, and the item would go home with the household. It
       has to be dismissed, and it names the item so the right package comes
       back out. -->
  <div id="recallPrompt" class="wt-overlay recall-overlay" style="display:none;" aria-hidden="true">
    <div class="wt-modal recall-modal" role="alertdialog" aria-modal="true" aria-labelledby="recallTitle">
      <div class="wt-header recall-header">
        <div class="wt-eyebrow">🚨 Recalled Product</div>
        <h2 id="recallTitle" class="wt-title">Remove this item from the cart immediately - it has been recalled!</h2>
      </div>
      <div class="wt-body">
        <div class="recall-item" id="recallItem">—</div>
        <div class="recall-meta" id="recallMeta">—</div>
        <p class="wt-hint">
          Take this package out of the household's cart and set it aside for
          disposal. It has <strong>not</strong> been added to the order, and it
          cannot be scanned until the recall is cleared under Lookup Tables.
        </p>
      </div>
      <div class="wt-actions">
        <button id="recallAck" type="button" class="btn btn-danger wt-btn wt-btn-primary">✓ Item Removed</button>
      </div>
    </div>
  </div>

  <!-- ── Connection-lost window ───────────────────────────────────────────
       Raised by connectionLost() the moment a request can't reach the server
       (or the server's network wall turns this station away), and lowered by
       the recovery probe on its own — there is nothing here for the operator
       to press, because the only fix is waiting or fixing the network. The
       falling notes sound once, when it opens. Topmost of all the windows: a held weight or an open recall is
       still there underneath when it lifts, but nothing behind it can be
       saved until it does. -->
  <div id="netPrompt" class="wt-overlay net-overlay" style="display:none;" aria-hidden="true">
    <div class="wt-modal net-modal" role="alertdialog" aria-modal="true"
         aria-labelledby="netTitle" aria-describedby="netBody">
      <div class="wt-header net-header">
        <div id="netEyebrow" class="wt-eyebrow">⚠ Connection problem — stop scanning</div>
        <h2 id="netTitle" class="wt-title">Connection lost</h2>
      </div>
      <div class="wt-body">
        <p id="netBody" class="net-body"></p>
        <div id="netLost" class="net-lost" style="display:none;"></div>
        <p class="wt-hint">
          This page is checking the connection every few seconds and will tell
          you, with a rising chime, when you can scan again. Scans made while
          this window is up are refused with a buzz and are
          <strong>not</strong> recorded.
        </p>
        <div id="netStatus" class="net-status"></div>
      </div>
    </div>
  </div>

  <!-- ── Weight-entry modal (blocks the operator until they save or cancel) ── -->
  <div id="weightPrompt" class="wt-overlay" style="display:none;" aria-hidden="true">
    <div class="wt-modal" role="dialog" aria-modal="true" aria-labelledby="wtTitle">
      <div class="wt-header">
        <div class="wt-eyebrow">⚖ Weight required</div>
        <h2 id="wtTitle" class="wt-title"><span id="weightItem"></span></h2>
      </div>
      <div class="wt-body">
        <label for="weightInput" class="wt-label">Weight in pounds and ounces</label>
        <div class="wt-input-wrap">
          <!-- Two entry modes share this field:
               • Adding-machine (manual): 1st digit = whole pounds, next 2 =
                 ounces. Typing 514 shows "5 lb 14 oz". Backspace pops a digit.
               • Scale (HID): a connected scale auto-types decimal pounds like
                 " 1.120lb" + Enter; the '.' switches to decimal-pounds mode. -->
          <input type="text" id="weightInput" inputmode="numeric"
                 autocomplete="off" autocapitalize="off" autocorrect="off"
                 spellcheck="false" placeholder="0 lb 00 oz" class="wt-input"
                 style="padding-right:20px;">
        </div>
        <p class="wt-hint">
          Place the item on the scale and it records automatically. Or type by
          hand: 1 digit for pounds, then 2 digits for ounces —
          e.g. <code>514</code> = 5 lb 14 oz. Backspace to correct;
          Enter or <em>Save Weight</em> records it.
        </p>
        <p id="wtError" class="wt-error" style="display:none;"></p>
      </div>
      <div class="wt-actions">
        <button id="weightCancel" type="button" class="btn btn-secondary wt-btn">Cancel</button>
        <button id="weightSubmit" type="button" class="btn btn-primary wt-btn wt-btn-primary">💾 Save Weight</button>
      </div>
    </div>
  </div>

  <!-- ── PLU-entry modal (scale-first mode: weight is already captured) ── -->
  <div id="pluPrompt" class="wt-overlay" style="display:none;" aria-hidden="true">
    <div class="wt-modal" role="dialog" aria-modal="true" aria-labelledby="pluTitle">
      <div class="wt-header">
        <div class="wt-eyebrow">⚖ Weighed — PLU required</div>
        <h2 id="pluTitle" class="wt-title"><span id="pluWeight">—</span></h2>
      </div>
      <div class="wt-body">
        <label for="pluInput" class="wt-label">Scan or type the produce PLU — or its name</label>
        <div class="wt-input-wrap">
          <!-- Weight payloads are intercepted here too: a scale that sends its
               reading twice would otherwise have the repeat typed in as a PLU. -->
          <input type="text" id="pluInput" inputmode="numeric"
                 autocomplete="off" autocapitalize="off" autocorrect="off"
                 spellcheck="false" placeholder="e.g. 4011" class="wt-input">
        </div>
        <!-- Type-ahead over weighed produce names, so an operator who knows the
             item but not its code can pick it instead of hunting a PLU sheet. -->
        <div id="pluMatches" style="display:none;"></div>
        <!-- inputmode="numeric" gives a touch keypad with no letters on it, so
             a name can't be typed until this switches the field to text. -->
        <button id="pluNameMode" type="button" class="plu-name-mode">🔤 Type a name instead</button>
        <p class="wt-hint">
          The weight above is held until you identify the item. Scan the PLU (or
          type it and press Enter), then <strong>clear the platform</strong> —
          the scale only sends the next weight after it returns to zero.
          Typing letters searches produce sold by the pound — pick a match and
          its PLU is recorded for you.
        </p>
        <p id="pluError" class="wt-error" style="display:none;"></p>
      </div>
      <div class="wt-actions">
        <button id="pluCancel" type="button" class="btn btn-secondary wt-btn">Discard Weight</button>
        <button id="pluSubmit" type="button" class="btn btn-primary wt-btn wt-btn-primary">💾 Record</button>
      </div>
    </div>
  </div>

  <style>
    .wt-overlay {
      position: fixed; top: 0; right: 0; bottom: 0; left: 0;
      background: rgba(20, 14, 0, .62);
      align-items: center; justify-content: center;
      z-index: 9999; padding: 20px;
    }
    /* Capped and column-flexed so a tall body (the PLU window's match list) can
       never push Record/Discard off the bottom of a short screen — the header
       and the buttons stay put and the body scrolls between them. */
    .wt-modal {
      background: #fff; border: 1px solid var(--border);
      border-radius: 14px; width: 100%; max-width: 560px;
      max-height: calc(100vh - 40px);
      display: flex; flex-direction: column;
      box-shadow: 0 20px 60px rgba(0,0,0,.35); overflow: hidden;
      animation: wtPop .18s ease;
    }
    @keyframes wtPop { from { transform: scale(.94); opacity:0 } to { transform: scale(1); opacity:1 } }
    .wt-header { padding: 22px 28px 16px; background: var(--cat-bg); border-bottom: 1px solid var(--border); }
    .wt-eyebrow { font-size:.78rem; text-transform:uppercase; letter-spacing:.5px;
                  color: var(--brown); font-weight:700; }
    .wt-title { font-size: 2rem; color: var(--brown); margin-top: 6px;
                line-height: 1.1; word-break: break-word; }
    .wt-body { padding: 22px 28px 8px; overflow-y: auto; }
    .wt-label { font-size:.85rem; text-transform:uppercase; color: var(--brown);
                font-weight: 700; letter-spacing:.5px; margin-bottom: 10px; display:block; }
    .wt-input-wrap { position: relative; }
    /* `input.wt-input` (not bare `.wt-input`) so the type-attribute selector
       in common.php doesn't override our padding/font-size. */
    input.wt-input {
      width: 100%; font-size: 2.8rem; font-family: monospace;
      letter-spacing: 4px; text-align: right;
      padding: 16px 90px 16px 20px;
      border: 2px solid var(--border); border-radius: 10px;
      background: #fafaf5;
    }
    input.wt-input:focus { outline: none; border-color: var(--green);
                           box-shadow: 0 0 0 4px rgba(139,175,58,.22); }
    /* >3 digits in the buffer = invalid input. Outline red so the operator
       sees the overrun before pressing Enter (which then clears the field). */
    input.wt-input.wt-overflow,
    input.wt-input.wt-overflow:focus {
      border-color: var(--red); color: var(--red);
      box-shadow: 0 0 0 4px rgba(200, 60, 60, .20);
    }
    .wt-unit { position: absolute; right: 20px; top: 50%; transform: translateY(-50%);
               font-size: 1.15rem; color:#777; font-weight: 700; }
    .wt-hint { font-size:.78rem; color:#777; margin-top: 10px; }
    .wt-error { font-size:.95rem; color: var(--red); font-weight:700; margin-top: 10px; }
    .wt-actions { padding: 16px 24px 22px; display:flex; gap: 12px;
                  justify-content: flex-end; background: #fafaf5; border-top: 1px solid var(--border); }
    .wt-btn { font-size: 1.05rem; padding: 14px 26px; min-width: 130px; }
    .wt-btn-primary { min-width: 180px; }

    /* ── Recall window ── */
    /* Above the PLU window's z-index: a held weight does not get to sit in
       front of a recall, and acknowledging returns to the PLU window with the
       weight still held. */
    .recall-overlay { z-index: 10000; background: rgba(48, 4, 0, .86); }
    .recall-modal { border: 3px solid var(--red); }
    .recall-header { background: #F8D7DA; border-bottom: 1px solid #F1AEB5; }
    .recall-header .wt-eyebrow, .recall-header .wt-title { color: #8B1A1A; }
    .recall-header .wt-title { font-size: 1.6rem; }
    /* Pulses so the window reads as an alarm from across the counter, where
       the beep may be all the operator has noticed. */
    .recall-modal { animation: wtPop .18s ease, recallPulse 1s ease-in-out infinite; }
    @keyframes recallPulse {
      0%, 100% { box-shadow: 0 20px 60px rgba(0,0,0,.35), 0 0 0 0 rgba(177,69,42,.55); }
      50%      { box-shadow: 0 20px 60px rgba(0,0,0,.35), 0 0 0 14px rgba(177,69,42,0); }
    }
    /* ── Connection-lost window ── */
    /* Above the recall window: while the server can't be reached nothing
       behind this can be saved, a recall acknowledgement included. */
    .net-overlay { z-index: 10001; background: rgba(40, 8, 0, .80); }
    .net-modal { border: 3px solid var(--red); }
    .net-header { background: #F8D7DA; border-bottom: 1px solid #F1AEB5; }
    .net-header .wt-eyebrow, .net-header .wt-title { color: #8B1A1A; }
    .net-header .wt-title { font-size: 1.7rem; }
    .net-body { font-size: 1.05rem; color: #333; line-height: 1.45; }
    .net-lost { margin-top: 14px; padding: 10px 14px; border-radius: 8px;
                background: #FFF3CD; border: 1px solid #FFE69C; color: #806000;
                font-weight: 700; }
    .net-status { margin: 12px 0 18px; font-size: .8rem; color: #777;
                  font-family: monospace; }
    .recall-item { font-size: 1.5rem; font-weight: 800; color: var(--brown); }
    .recall-meta { font-family: monospace; font-size: .85rem; color: #777; margin-top: 4px; }

    /* ── Name type-ahead suggestion list ── */
    #nameMatches { border: 1px solid var(--border); border-radius: 10px;
                   margin-top: 8px; overflow: hidden; background: #fff; }
    .nm-row { display: flex; align-items: center; gap: 12px;
              padding: 10px 14px; cursor: pointer;
              border-top: 1px solid var(--border); }
    .nm-row:first-child { border-top: none; }
    .nm-row:hover { background: var(--cat-bg); }
    .nm-name { font-weight: 700; color: var(--brown); }
    /* The match Enter/Tab will take: the top one until the arrow keys move it.
       Tinted and at 2× size, so it reads from a step back and is a big, easy
       tap target (name and PLU lists). */
    .nm-row.nm-sel { background: rgba(139,175,58,.14); }
    #nameMatches .nm-row.nm-sel .nm-name,
    #pluMatches .nm-row.nm-sel .nm-name { font-size: 2em; line-height: 1.1; }
    .nm-brand { font-size: .75rem; color: #777; }
    .nm-code { font-family: monospace; color: #777; margin-left: auto; }
    .nm-hint { padding: 8px 14px; font-size: .75rem; color: #777;
               background: #fafaf5; border-top: 1px solid var(--border); }
    .nm-hint:first-child { border-top: none; }

    /* ── Same list inside the PLU window ── */
    /* No cap of its own: .wt-body scrolls, so the list is bounded by the modal
       and there is only ever one scrollbar to chase. */
    #pluMatches { border: 1px solid var(--border); border-radius: 10px;
                  margin-top: 10px; background: #fff; text-align: left; }
    /* Letters in the PLU field: the digit styling (right-aligned, 2.8rem,
       4px letter-spacing) makes a typed word unreadable, so relax it. */
    input.wt-input.wt-text {
      font-size: 1.5rem; letter-spacing: normal; text-align: left;
      font-family: inherit; padding-right: 20px;
    }
    .plu-name-mode { display: block; margin-top: 10px; background: none;
                     border: none; padding: 0; cursor: pointer;
                     font-size: .8rem; font-weight: 700; color: var(--brown);
                     text-decoration: underline; }

    /* ── Scan-table rows ── */
    /* Generic-name links open AI prep tips; dotted underline + help cursor
       so they read as "more info" rather than navigation. */
    /* ── USB scale strip ── */
    .scale-bar { display: flex; align-items: center; gap: 10px;
                 margin: 10px 0 4px; flex-wrap: wrap; }
    .scale-status { flex: 1 1 220px; font-size: .9rem; font-weight: 700;
                    padding: 8px 12px; border-radius: 8px;
                    border: 1px solid var(--border); background: var(--cat-bg);
                    color: var(--brown); }
    .scale-status.ok   { border-color: var(--green); }
    /* The idle/fault state has to survive a glance from across the counter —
       the operator is looking at the scale, not the screen. */
    .scale-status.warn { border-color: var(--red); color: var(--red);
                         background: #fdf3f3; }
    .scale-btn { padding: 8px 14px; font-size: .9rem; }
    /* Has to be seen from the scale: it is the only sign a weight is waiting. */
    .held-weight { display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
                   margin: 6px 0 4px; padding: 10px 12px; border-radius: 8px;
                   border: 2px solid var(--green); background: #f4f8e8;
                   color: var(--brown); }
    .held-weight .held-text { flex: 1 1 240px; font-size: .9rem; }
    .held-weight .held-text strong { display: block; font-size: 1.15rem; }

    .prep-link { color: var(--brown); font-weight: 600;
                 text-decoration: underline dotted; text-underline-offset: 3px;
                 cursor: help; }
    .prep-link:hover { color: var(--green); }
    /* Wide on purpose: removing a mis-scan is the one corrective action on this
       page, so it gets a target that's hard to miss in a hurry. The column
       width is set in CSS (.col-x) rather than inline so it tracks the
       narrower short-screen size below. */
    .btn-x { background: var(--red); color: #fff; border: none;
             border-radius: 8px; width: 132px; height: 44px;
             font-size: 1.3rem; font-weight: 800; cursor: pointer;
             line-height: 1; padding: 0; }
    #scanTable th.col-x { width: 148px; }
    .btn-x:hover { filter: brightness(1.1); }
    .btn-x:active { transform: scale(.96); }
    .btn-x:disabled { opacity: .4; cursor: not-allowed; }

    /* ── Team scanning ────────────────────────────────────────────────────
       The Who column is dead weight on a solo station, so it stays hidden
       until a second station joins the order (.team-on, set by the sync
       poll). Hiding the cells rather than not rendering them keeps
       appendRow() and the recomputeOrderStats() cell indices identical in
       both modes — one row shape, no branching. */
    #scanTable th.col-who, #scanTable td.col-who { display: none; }
    #thisOrderCard.team-on #scanTable th.col-who,
    #thisOrderCard.team-on #scanTable td.col-who { display: table-cell; }
    #scanTable th.col-who { width: 52px; }
    /* Filled = this station, outline = the teammate's. Distinguishable at a
       glance across the table without reading the number. */
    .who-badge { display: inline-block; min-width: 22px; padding: 1px 6px;
                 border-radius: 999px; font-size: .78rem; font-weight: 800;
                 text-align: center; border: 2px solid var(--green);
                 color: var(--green); background: transparent; }
    .who-badge.who-me { background: var(--green); color: #fff; }

    .team-pill { display: inline-block; margin-left: 6px; padding: 1px 8px;
                 border-radius: 999px; background: var(--green); color: #fff;
                 font-size: .68rem; font-weight: 800; letter-spacing: .3px;
                 text-transform: none; vertical-align: 1px; }

    /* Sliding switch — same construction as the one on the Settings page: a
       plain checkbox stretched invisibly over the track, so it keeps focus,
       the space bar and the whole switch as its hit area, with the visible
       parts drawn by the two spans behind it. Sized down a little: it shares
       the order bar with the Leave Assist button. */
    .switch-row { display: flex; align-items: center; gap: 8px; cursor: pointer;
                  font-size: .82rem; font-weight: 600; color: #555;
                  white-space: nowrap; }
    .switch { position: relative; flex: 0 0 auto; width: 44px; height: 24px; }
    .switch input[type="checkbox"] { position: absolute; top: 0; left: 0;
                  width: 100%; height: 100%; margin: 0; opacity: 0; cursor: pointer; }
    .switch-track { position: absolute; top: 0; left: 0; right: 0; bottom: 0;
                  background: #fff; border: 2px solid var(--border); border-radius: 999px;
                  pointer-events: none; transition: background .18s ease, border-color .18s ease; }
    .switch-track::before { content: ""; position: absolute; top: 2px; left: 2px;
                  width: 16px; height: 16px; border-radius: 50%; background: var(--border);
                  transition: transform .18s ease, background .18s ease; }
    .switch input[type="checkbox"]:checked + .switch-track { background: var(--green); border-color: var(--green); }
    .switch input[type="checkbox"]:checked + .switch-track::before { background: #fff; transform: translateX(20px); }
    .switch input[type="checkbox"]:focus-visible + .switch-track { outline: 2px solid var(--blue); outline-offset: 2px; }
    .switch input[type="checkbox"]:disabled { cursor: not-allowed; }
    .switch input[type="checkbox"]:disabled + .switch-track { opacity: .5; }
    /* Respect a reduced-motion preference: the knob jumps instead of sliding. */
    @media (prefers-reduced-motion: reduce) {
      .switch-track, .switch-track::before { transition: none; }
    }

    .assist-row { display: flex; align-items: center; justify-content: space-between;
                  gap: 12px; flex-wrap: wrap; padding: 8px 0;
                  border-top: 1px solid #eee; }
    .assist-row:first-child { border-top: none; padding-top: 0; }
    .assist-order { font-size: 1.15rem; font-weight: 800; color: var(--brown); }
    .assist-meta  { font-size: .8rem; color: #777; }
    .assist-note  { font-size: .8rem; color: #8a6d3b; background: #fcf8e3;
                    border: 1px solid #f0e3b8; border-radius: 6px;
                    padding: 6px 10px; margin-bottom: 10px; }
    .assist-actions { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    /* End / Cancel sit next to + Assist in a row that already carries the order
       number and its counts, so they are sized down to keep the row on one
       line — and to read as the secondary action they are. */
    .btn-sm { padding: 8px 12px; font-size: .85rem; }
    .btn-assist:disabled, .btn-sm:disabled { opacity: .5; cursor: not-allowed; }

    /* ── Two-column kiosk layout ──────────────────────────────────────────
       The scan station is data-dense and runs on a wide laptop screen, so it
       overrides the shared 980px .container. Scan controls sit on the left,
       the live order list on the right in its own scroll pane — the operator
       never has to scroll the page to reach a row's ✕ button. */
    .container.scan-page { max-width: 1400px; margin: 14px auto 0; }

    /* 42% keeps the End/Cancel buttons on one line with the order number at
       1366px — at 38% they wrapped and cost the left column ~70px of height. */
    .scan-layout {
      display: grid;
      grid-template-columns: minmax(420px, 42%) 1fr;
      gap: 16px;
      align-items: start;
    }
    /* The modals are position:fixed and the <style> block is display:none, so
       neither becomes a grid item — only .scan-col and #thisOrderCard do. */
    .scan-col > .card:last-child { margin-bottom: 0; }

    /* Height-capped so the table scrolls inside itself instead of pushing the
       page down. 210 = site header (87) + container margin (14) + footer
       (40 margin + 63) + slack. Measured at 1920×955. */
    #thisOrderCard {
      display: flex; flex-direction: column;
      max-height: calc(100vh - 210px);
      margin-bottom: 0;
    }
    .order-head { display: flex; align-items: center; justify-content: space-between;
                  gap: 10px; flex-wrap: wrap; margin-bottom: 16px; }
    .order-head-btns { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

    /* ── Camera scanning ──────────────────────────────────────────────────
       Capped so the viewfinder can't push the scan list off a phone screen;
       html5-qrcode sizes the <video> it injects to the container width. */
    #reader { width: 100%; max-width: 420px; margin: 0 auto 14px;
              border-radius: 10px; overflow: hidden; }
    /* Capped so a tall portrait stream can't fill the screen on its own. The
       decoder reads the camera stream, not this element, so trimming the
       preview costs no scanning accuracy. */
    #reader video { display: block; width: 100%; max-height: 300px; object-fit: cover; }
    #scanTableWrap { flex: 1 1 auto; min-height: 0; overflow-y: auto; }
    /* Pinned header row — the table body scrolls under it. */
    #scanTable thead th { position: sticky; top: 0; z-index: 2; }

    /* 1366×768 and other short laptop screens: reclaim vertical space so more
       scan rows fit. On a 635px-tall viewport the site chrome alone eats ~24%
       of the screen, so the header and footer get trimmed too — this <style>
       only loads on scan.php, so no other page is affected. */
    @media (max-height: 850px) {
      html { font-size: 16px; }
      .site-header { padding: 8px 24px; }
      .site-header img { height: 40px; }
      /* renderFoot() sets these inline, so they need !important to trim. */
      .site-footer { margin-top: 12px !important; padding: 8px 16px !important; }
      .container.scan-page { margin-top: 10px; }
      .card { padding: 14px; margin-bottom: 12px; }
      .stat { padding: 5px 8px; }
      .stat .v { font-size: 1.15rem; }
      .stat .k { font-size: .68rem; }
      table.data th, table.data td { padding: 5px 8px; }
      /* The ✕ button's height, not the text, sets the row height — 30px here
         roughly doubles how many rows fit versus the 44px touch target. Width
         stays 3× the height, matching the full-size button's proportions. */
      .btn-x { width: 90px; height: 30px; font-size: 1rem; border-radius: 6px; }
      #scanTable th.col-x { width: 106px; }
      .order-head { margin-bottom: 8px; }
      #btnRecipe { padding: 8px 14px; font-size: .9rem; }
      /* 114 = trimmed header (59) + container margin (10) + trimmed footer
         (12 margin + 31) + 2px slack. Measured at 1366×635. */
      #thisOrderCard { max-height: calc(100vh - 114px); }
    }

    /* Below ~1100px there isn't room for two usable columns — fall back to the
       familiar single-column stack, table still internally scrolled. */
    @media (max-width: 1100px) {
      .scan-layout { grid-template-columns: 1fr; }
      .scan-col > .card:last-child { margin-bottom: 20px; }
      #thisOrderCard { max-height: 55vh; }
      /* Phone with the camera open: viewfinder + stats would leave the scan
         list a few pixels tall inside a 55vh box. Drop the cap and let the
         page scroll — the natural gesture on a phone anyway. */
      #thisOrderCard.cam-on { max-height: none; }
    }
  </style>

</div>

<!-- Camera barcode decoding. Loaded from a CDN with a second host as fallback;
     if both fail the Start Camera button reports it rather than throwing, and
     the rest of the page (laser scanner, manual entry) is unaffected. -->
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"
        onerror="this.onerror=null;this.src='https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js'"></script>
<script>
const state = {
  orderId: <?= $order ? (int)$order['id'] : 'null' ?>,
  // 'owner' (this station started the order), 'assist' (helping another
  // station's order), or 'idle'. Drives which controls the order bar shows.
  role: <?= json_encode($order ? ($isAssist ? 'assist' : 'owner') : 'idle') ?>,
  assistCount: <?= (int)$assistCount ?>,  // helper stations on this order
  // Sticky assist: on until Leave Assist. While it is on and role is 'idle',
  // this station is *between* orders — it joins the next one rather than
  // starting an order of its own.
  assistMode: <?= json_encode($assistMode) ?>,
  // Administrator or supervisor signed in here? Only then does the Assist card
  // draw End / Cancel for another station's order. The server checks the cookie
  // again on the action itself — this only decides what is offered.
  canClose: <?= json_encode($canRemoteClose) ?>,
  // The beep switch in the assist controls: should this station sound the scan
  // tone as it records items while assisting? Server-held per station, so it is
  // the same switch the next time this device assists.
  scanBeep: <?= json_encode($scanBeepOn) ?>,
  pendingProduce:    null,  // { barcode, generic_name } awaiting weight entry
  pendingUnknownUPC: null,  // { barcode } awaiting manual generic name
  weightDigits:      '',    // adding-machine buffer (manual lb+oz entry)
  weightDecimal:     null,  // decimal-pounds string when in scale/decimal mode
  pendingWeight:     null,  // lbs from the scale, awaiting a PLU (scale-first)
  heldNewest:        false, // nothing recorded since a weight / waiting item was held
  lastScaleLbs:      null,  // last accepted scale reading, for repeat detection
  lastScaleAt:       0,     // ms timestamp of that reading
  scanner:           null,  // Html5Qrcode instance while the camera is running
  camPaused:         false, // post-decode cooldown, so one barcode reads once
  lastCamCode:       null,  // last decoded value, for repeat suppression
  lastCamAt:         0,     // ms timestamp of that decode
};

// Tare (in pounds) subtracted from each entered produce weight; set on the
// Settings page in ounces.
const TARE_LBS = <?= json_encode($tareLbs) ?>;

// Settings → Ignore Unknown Items. When true, a packaged UPC that neither the
// lookup cache nor Open Food Facts can name is recorded under the placeholder
// name "Unidentified" instead of opening the name-entry window: the item is
// counted, the barcode is cached against the placeholder, and the volunteer
// bags it and moves on. lookupBarcode() does that work and answers ok=true with
// unidentified=true, so the station only has to say what happened.
//
// The naming is not lost, only deferred: with the switch off, a scan of a UPC
// still carrying the placeholder opens the Identify window (see openNameModal),
// and the name typed there replaces it for that UPC and takes that UPC's scan
// history with it.
const IGNORE_UNKNOWN = <?= json_encode($ignoreUnknown) ?>;

// Scans already recorded against the open order, so a page refresh restores the
// list (and its ✕ buttons) instead of showing an empty table. Ascending id
// order — appendRow prepends, so replaying them yields newest-on-top.
const BOOT_SCANS = <?= json_encode($bootScans, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;

// This device's station token, so a scan row can be marked as mine vs. my
// teammate's without the server having to say which.
const MY_STATION = <?= json_encode($myStation) ?>;

// Audible alerts for operator-action-required events, rendered with Web
// Audio so no asset file is needed. Two distinct sounds so the operator can
// tell them apart without looking at the screen:
//   alertBeep()  — rising two-tone chirp: produce weight entry.
//   errorBeep()  — harsh descending buzz: something the operator must fix.
//   identifyBeep() — that buzz three times back to back: the Identify window.
//   weightScanBeep() — the chirp three times: a barcode scanned into the
//                  Weight required window.
//   ignoreBeep() — rising swoop: unknown UPC skipped, nothing to do.
//   alarmBeep()  — repeating two-tone siren: a recalled item was scanned.
//   readyBeep()  — soft short tick: platform clear, take the next item.
//   lostBeep()   — three long falling notes: the server can't be reached.
//   restoredBeep() — the same three notes rising: connection back, carry on.
//   warnBeep()   — two bursts of loud honks: assist station scanned with no order.
let audioCtx = null;

// Chrome will not let an AudioContext start until the page has seen a real
// user gesture. A scan station that has only been *loaded* — auto-reconnected
// to its scale, nobody having clicked anything yet — therefore drops its first
// beeps silently, which is worst for the one alert that fires without anyone
// touching the page: "make sure scale is on". Unlock on the first gesture of
// any kind, including the barcode scanner's own keystrokes.
function unlockAudio() {
  try {
    if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)();
    if (audioCtx.state === 'suspended') audioCtx.resume();
  } catch (e) { /* audio unavailable — fail silently */ }
}
['pointerdown', 'keydown', 'touchstart'].forEach((ev) =>
  window.addEventListener(ev, unlockAudio, { once: true, capture: true }));

function playTones(tones, level) {
  const peak = level || 0.30;
  try {
    if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)();
    if (audioCtx.state === 'suspended') audioCtx.resume();
    const t0 = audioCtx.currentTime;
    for (const [offset, freq, dur, type] of tones) {
      const osc  = audioCtx.createOscillator();
      const gain = audioCtx.createGain();
      osc.type = type || 'square';
      osc.frequency.value = freq;
      const start = t0 + offset;
      gain.gain.setValueAtTime(0, start);
      gain.gain.linearRampToValueAtTime(peak, start + 0.012);
      gain.gain.setValueAtTime(peak, start + dur - 0.02);
      gain.gain.linearRampToValueAtTime(0, start + dur);
      osc.connect(gain); gain.connect(audioCtx.destination);
      osc.start(start); osc.stop(start + dur + 0.01);
    }
  } catch (e) { /* audio unavailable — fail silently */ }
}
const ALERT_TONES = [[0, 880, 0.18], [0.22, 1175, 0.22]];
function alertBeep() {
  playTones(ALERT_TONES);
}
const ERROR_TONES = [[0, 330, 0.16, 'sawtooth'], [0.20, 220, 0.34, 'sawtooth']];
function errorBeep() {
  playTones(ERROR_TONES);
}
// Plays `tones` three times, `period` seconds apart. `guard` is a per-sound
// { until } holder: a call while that sound's triple is still playing is
// dropped, so a burst of several scans can't stack one triple on another.
function tripleTones(tones, period, guard) {
  const now = Date.now();
  if (now < guard.until) return;
  guard.until = now + 3 * period * 1000;
  const out = [];
  for (let i = 0; i < 3; i++) {
    for (const [offset, freq, dur, type] of tones) {
      out.push([i * period + offset, freq, dur, type]);
    }
  }
  playTones(out);
}
// errorBeep() three times with a short gap: the Identify this item window is
// the one buzz that stops the line until someone types a name, and a single
// buzz was easy to miss at a busy counter. Kept as the same notes, not a new
// sound, so it still means "unknown item" — just louder in insistence. The
// rest of the error banners keep the single buzz.
//
// It also replays when a barcode is scanned into the window's fields, as the
// reminder to stop scanning. A burst of several scans would otherwise stack
// one triple buzz on top of the next, so a call while one is still sounding
// is dropped: the one already playing says the same thing.
const identifyGuard = { until: 0 };
function identifyBeep() {
  tripleTones(ERROR_TONES, 0.60, identifyGuard);   // one buzz (0.54s) + 0.06s gap
}
// alertBeep() three times: a barcode scanned into the Weight required window,
// the reminder to stop scanning and weigh the item. The window itself still
// opens with the single alertBeep(); the triple is only for the scan.
const weightScanGuard = { until: 0 };
function weightScanBeep() {
  tripleTones(ALERT_TONES, 0.50, weightScanGuard);  // one chirp (0.44s) + 0.06s gap
}
// Falling pair — alertBeep() played backwards. Something came back off the
// order, which is not an error (nothing went wrong, the operator asked for it)
// and not a save, so it can't share a sound with either.
function removeBeep() {
  playTones([[0, 1175, 0.12], [0.14, 880, 0.18]]);
}
// One short tick: the platform is clear and the station will take the next item.
// It sounds once per weighed item, so it stays a single note rather than a
// phrase — punctuation, not an announcement.
//
// The gain looks high next to alertBeep()'s 0.30 and is not: three things stack
// up to make the same number quieter here. A triangle wave carries about half a
// square's RMS at equal peak, and almost none of its upper harmonics, which is
// the band the ear is most sensitive to. A 0.10s note also reads quieter than a
// 0.18s one, because hearing integrates energy over roughly the first 200ms.
// 0.22 and 70ms together landed this a good 10dB under the sound that opens the
// weight window — inaudible across a room. 0.50 and 0.10s puts it back in
// range while keeping the rounder timbre that tells it apart from every other
// sound here, all of which are square or sawtooth.
function readyBeep() {
  playTones([[0, 523, 0.10, 'triangle']], 0.50);
}
// Rising glide — the arcade "jump" swoop. Deliberately unlike errorBeep()'s
// descending buzz: nothing went wrong and nothing is owed, the operator can
// set the item aside and scan the next one. playTones() holds each note at a
// fixed pitch, so this glide needs its own oscillator with a frequency ramp.
function ignoreBeep() {
  try {
    if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)();
    if (audioCtx.state === 'suspended') audioCtx.resume();
    const t0  = audioCtx.currentTime;
    const dur = 0.22;
    const osc  = audioCtx.createOscillator();
    const gain = audioCtx.createGain();
    osc.type = 'square';
    osc.frequency.setValueAtTime(330, t0);                        // ~E4
    osc.frequency.exponentialRampToValueAtTime(1320, t0 + dur);   // ~E6, two octaves up
    gain.gain.setValueAtTime(0, t0);
    gain.gain.linearRampToValueAtTime(0.30, t0 + 0.012);
    gain.gain.setValueAtTime(0.30, t0 + dur - 0.06);
    gain.gain.linearRampToValueAtTime(0, t0 + dur);
    osc.connect(gain); gain.connect(audioCtx.destination);
    osc.start(t0); osc.stop(t0 + dur + 0.01);
  } catch (e) { /* audio unavailable — fail silently */ }
}
// Single crisp tone: the camera registered a barcode. A laser scanner beeps on
// its own; the camera has no hardware feedback, so this stands in for it.
function scanBeep() {
  playTones([[0, 1046, 0.12]]);   // ~C6
}
// Emergency two-tone siren: a recalled item is on the counter. Six alternating
// high notes over ~1.4s. The Identify window's triple buzz (identifyBeep) runs
// about as long, so the two are told apart by pitch and timbre instead: this
// is a bright siren swinging between E5 and B5, that is a low sawtooth buzz
// falling to A3. That one asks for a name, this one means stop and take the
// package back. Louder too: the
// operator may be several feet from the screen with the modal behind them.
function alarmBeep() {
  const tones = [];
  for (let i = 0; i < 6; i++) {
    tones.push([i * 0.24, i % 2 ? 660 : 990, 0.22]);   // E5 / B5, alternating
  }
  playTones(tones, 0.45);
}
// Three long falling notes, a "power-down": the server can't be reached. Slower
// and lower than the recall siren, since it asks the operator to stop and wait
// rather than to act on the package in hand, and longer than errorBeep()'s
// two-note buzz so it can't be heard as one more rejected item.
function lostBeep() {
  playTones([[0, 784, 0.30], [0.36, 587, 0.30], [0.72, 392, 0.55]], 0.40);   // G5 D5 G4
}
// The same three steps climbing, in the rounder triangle voice the ready tick
// uses: the connection is back and scanning can resume.
function restoredBeep() {
  playTones([[0, 523, 0.16, 'triangle'], [0.18, 659, 0.16, 'triangle'],
             [0.36, 784, 0.34, 'triangle']], 0.55);                          // C5 E5 G5
}
// Two bursts of three loud, low sawtooth honks — "no, no, no": an assist station
// in assist mode scanned an item with no order to put it on (the station it
// helps hasn't scanned its first item yet), so the item was NOT recorded. The
// operator is usually on the far side of the cart with the screen out of
// sight, so this is meant to carry across a room and not be mistaken for an
// item that went through.
// Low and steady rather than errorBeep()'s falling pair, and slower and lower
// than alarmBeep()'s alternating siren, so the recall alarm stays unique. It
// sounds whatever the Beep on each scan switch says: that switch silences the
// confirmation of items that did record, never a warning that one didn't.
function warnBeep() {
  const tones = [];
  for (let i = 0; i < 6; i++) {
    tones.push([i * 0.17 + (i >= 3 ? 0.20 : 0), 247, 0.13, 'sawtooth']);   // B3
  }
  playTones(tones, 0.60);
}

const $ = (id) => document.getElementById(id);
const barcodeInput = $('barcodeInput');

function modalOpen() {
  return $('weightPrompt').style.display !== 'none'
      || $('namePrompt').style.display   !== 'none'
      || $('pluPrompt').style.display    !== 'none'
      || $('recallPrompt').style.display !== 'none';
}
function refocus() {
  // Never while the camera is running: on a phone, focusing a text input opens
  // the soft keyboard, which covers the viewfinder the operator is aiming. The
  // camera is the input in that mode, so the field doesn't need focus at all.
  if (!modalOpen() && !state.scanner) {
    barcodeInput.focus();
    barcodeInput.select();
  }
}
// Re-grab focus aggressively so the scanner always lands in the right field,
// even after the user clicks Start Order, scrolls, or taps elsewhere.
document.addEventListener('click', refocus);
document.addEventListener('focusin', (e) => {
  const safe = e.target === barcodeInput
            || e.target.closest('#weightPrompt')
            || e.target.closest('#namePrompt')
            || e.target.closest('#pluPrompt')
            || e.target.closest('#recallPrompt')
            || e.target.closest('#orderBar')
            || e.target.closest('#assistCard')
            || e.target.tagName === 'A';
  if (!safe) setTimeout(refocus, 0);
});
window.addEventListener('load', refocus);

// Periodic safety net — some scanners send a fast burst right after page load
// or after Start Order while focus is still on the button. Only a field that
// takes typing keeps focus from it; the beep switch is an <input> too, and
// exempting every <input> let a tapped switch hold focus indefinitely.
setInterval(() => {
  if (document.activeElement !== barcodeInput
      && !modalOpen()
      && !isTextEntry(document.activeElement)) {
    refocus();
  }
  updateScanReady();
}, 500);

// Outstanding non-sync requests. The team-sync poll skips a tick while any are
// in flight, so a redraw can never land in the middle of a record, a delete, or
// a lookup the operator is waiting on. Counted here rather than at each call
// site so a new endpoint can't forget to opt in.
let inFlight = 0;

// ── Connection watch ─────────────────────────────────────────────────────
// Every request goes through postJson(), so this is where an outage is caught.
// Without it a dead connection was silent: a failed fetch threw past every
// caller into the console, and a stalled one (Wi-Fi up, internet down) never
// settled at all — each scan quietly queued another request that went nowhere,
// with no banner and no buzz, and the barcode field already cleared.
//
// Now any request that can't get an answer out of the server stops the line:
// the connection-lost window goes up with its own sound, scans are refused
// with a buzz until it lifts, and a probe asks the server every few seconds
// until it answers. "Answer" means a JSON reply of any status — a 500 carrying
// {ok:false} is the app refusing one action, which callers already report.
// A failed connection, a timeout, or anything that isn't JSON (a host error
// page, CloudLinux's 508, a Wi-Fi login page) is an outage. So is the
// network-wall 403 (access_denied): the server is fine, but it will refuse
// every scan this station makes until someone changes Settings or the hours
// open, so it gets the same window with its own explanation.
const NET_TIMEOUT_MS   = 8000;    // scans, lookups, records, everything ordinary
const SYNC_TIMEOUT_MS  = 5000;    // the background team-sync poll
const AI_TIMEOUT_MS    = 90000;   // api_kitchen waits on an AI model
const PROBE_EVERY_MS   = 3000;    // recovery check cadence while down
const PROBE_TIMEOUT_MS = 5000;

// Raised by postJson() for every outage, so a caller can tell "the connection
// is gone" from an ordinary {ok:false}. `action` is the API action that failed,
// which decides whether an item is known lost or only possibly lost.
class NetError extends Error {
  constructor(kind, message, action, extra) {
    super(message);
    this.name     = 'NetError';
    this.kind     = kind;        // 'unreachable' | 'refused'
    this.action   = action || null;
    this.timedOut = !!(extra && extra.timedOut);
    this.deniedBy = (extra && extra.deniedBy) || null;   // 'network' | 'hours'
    // Refused here because the line was already down: never left the page,
    // so whatever it was carrying certainly wasn't saved.
    this.notSent  = !!(extra && extra.notSent);
  }
}

const net = {
  down:      false,
  kind:      null,     // 'unreachable' | 'refused'
  where:     null,     // unreachable only: 'internet' | 'server' | null (still checking)
  reason:    '',       // what failed, in words
  deniedBy:  null,     // refused only: 'network' | 'hours'
  since:     0,        // ms timestamp the line stopped
  checks:    0,        // probes made during this outage
  lastCheck: 0,
  notRecorded: [],     // barcodes known not to have been saved
  maybe:       [],     // barcodes whose save may or may not have landed
  probing:   false,
  probeTimer: null,
  syncFails:  0,       // consecutive failed polls (one is a blip, two an outage)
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

// opts.timeout   — override the default timeout
// opts.escalate  — false: throw NetError without raising the window (the
//                  sync poll decides for itself; the probe is already in it)
// opts.probe     — the recovery probe: allowed through while the line is down
// opts.soft      — a timeout alone isn't an outage (the AI calls, which can
//                  simply be slow); a failed connection still is
async function postJson(url, body, opts) {
  opts = opts || {};
  const action = (body && body.action) || null;
  const isSync = action === 'sync';
  // While the line is stopped, nothing but the probe talks to the server:
  // letting requests pile up behind a dead connection is what used to make
  // the page look frozen, and each one would land in a heap on reconnect.
  if (net.down && !opts.probe) {
    throw new NetError(net.kind, 'The connection is down', action, { notSent: true });
  }
  const timeoutMs = opts.timeout || (isSync ? SYNC_TIMEOUT_MS : NET_TIMEOUT_MS);
  if (!isSync) inFlight++;
  try {
    let r, text;
    try {
      // The timeout covers reading the body too, as AbortSignal.timeout did.
      [r, text] = await withTimeout(timeoutMs, async (signal) => {
        const res = await fetch(url, {
          method: 'POST',
          headers: {'Content-Type':'application/json'},
          body: JSON.stringify(body),
          cache: 'no-store',
          credentials: 'same-origin',   // Safari < 12.1 sent no cookies by default
          signal,
        });
        return [res, await res.text()];
      });
    } catch (e) {
      const timedOut = !!e && e.name === 'TimeoutError';
      throw new NetError('unreachable',
        timedOut ? 'no reply within ' + Math.round(timeoutMs / 1000) + ' seconds'
                 : 'the connection failed',
        action, { timedOut });
    }
    let d;
    try { d = JSON.parse(text); } catch (e) {
      throw new NetError('unreachable', 'it returned an error page, HTTP ' + r.status, action);
    }
    if (d && d.access_denied) {
      throw new NetError('refused', d.error || 'Access denied', action, { deniedBy: d.access_denied });
    }
    return d;
  } catch (e) {
    if (e instanceof NetError && !opts.probe && opts.escalate !== false
        && !(opts.soft && e.timedOut)) {
      connectionLost(e);
    }
    throw e;
  } finally {
    if (!isSync) inFlight--;
  }
}

// Callers that don't catch a NetError (End, Cancel, the name search, the ✕)
// have nothing left to do once the window is up, so their rejection is
// expected rather than a bug — keep it out of the console.
window.addEventListener('unhandledrejection', (e) => {
  if (e.reason instanceof NetError) e.preventDefault();
});

// Stop the line. Safe to call again while already down: a refusal arriving
// after an unreachable (or the reverse) just updates what the window says.
function connectionLost(err) {
  if (net.down) {
    if (err.kind !== net.kind) {
      net.kind = err.kind;
      net.reason = err.message;
      net.deniedBy = err.deniedBy;
      renderNetPrompt();
    }
    return;
  }
  Object.assign(net, {
    down: true, kind: err.kind, reason: err.message, deniedBy: err.deniedBy,
    where: err.kind === 'unreachable' && navigator.onLine === false ? 'internet' : null,
    since: Date.now(), checks: 0, lastCheck: 0,
    notRecorded: [], maybe: [], syncFails: 0,
  });
  const m = $('netPrompt');
  m.style.display = 'flex';
  m.setAttribute('aria-hidden', 'false');
  renderNetPrompt();
  lostBeep();   // once per outage — the window, not the sound, carries it after that
  // Work out straight away whether it's this station's internet or the server,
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
// tell a volunteer whether the problem is at their end. Two well-known hosts
// raced: Google's connectivity-check URL (the one Chrome itself uses) and the
// CDN this page already loads its camera library from. no-cors: the answer is
// opaque and unreadable, but that it arrived at all is the whole question.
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

// One recovery check: the same sync call the poll makes, so a success also
// hands back the server's own record of this order to redraw from. The
// internet check runs alongside it, so a failed probe can say which side of
// the connection is at fault without waiting another round.
async function probe() {
  net.probeTimer = null;
  if (!net.down || net.probing) return;
  net.probing = true;
  let d = null, err = null, internetOk = null;
  try {
    [d, internetOk] = await Promise.all([
      postJson('../api_order.php', {action: 'sync'}, {probe: true, timeout: PROBE_TIMEOUT_MS})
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
  const lost  = net.notRecorded.slice();
  const maybe = net.maybe.slice();
  net.down = false;
  net.syncFails = 0;
  clearTimeout(net.probeTimer);
  const m = $('netPrompt');
  m.style.display = 'none';
  m.setAttribute('aria-hidden', 'true');
  restoredBeep();
  // Redraw from the probe's reply: it is the server's own list of what landed
  // on this order, which is exactly what the operator now needs to check. Not
  // while a request is still settling (it would append its row on top of the
  // redraw) — then the next poll redraws instead.
  if (d.ok && inFlight === 0) applySync(d);
  else lastFingerprint = null;
  let msg = 'Connection restored — you can scan again.';
  if (lost.length) {
    msg += ' NOT recorded, scan again: ' + lost.join(', ') + '.';
  }
  if (maybe.length) {
    msg += ' Check This Order for ' + maybe.join(', ')
         + ' — the connection dropped while saving, so scan it again only if it is not listed.';
  }
  flash(msg, 'info', { style: 'success', ms: (lost.length || maybe.length) ? 30000 : 10000 });
  refocus();
}

// Record a barcode the outage cost. `maybe`: the save request itself failed,
// so it may have reached the server before the reply was lost — the operator
// must check rather than re-scan blind, or the item is counted twice.
function noteLostItem(code, maybe) {
  if (!code || /^99000[1-3]$/.test(code)) return;   // command codes aren't items
  const list = maybe ? net.maybe : net.notRecorded;
  if (!list.includes(code)) list.push(code);
  showLast(maybe ? '⚠ May not have saved — connection lost' : '⚠ NOT RECORDED — connection lost',
           code, maybe ? 'check This Order after reconnecting' : 'scan again after reconnecting');
  renderNetPrompt();
}

// A scan while the line is stopped: refused outright, never queued.
function refuseWhileDown(code) {
  errorBeep();
  noteLostItem(code, false);
}

function fmtClock(ms) { return new Date(ms).toLocaleTimeString(); }

function renderNetPrompt() {
  let title, body;
  if (net.kind === 'refused') {
    title = 'The server refused this station';
    body = net.deniedBy === 'hours'
      ? 'The pantry server is reachable, but it refused this station: “'
        + net.reason + '.” Scanning is closed outside the Allowed Hours set in '
        + 'Settings. This window lifts by itself when the permitted hours begin, '
        + 'or an administrator can change the hours.'
      : 'The pantry server is reachable, but it refused this station: “'
        + net.reason + '.” The pantry\'s internet address has probably changed '
        + '— this often happens after the router or internet service restarts. '
        + 'A supervisor or administrator needs to update Settings → Secure '
        + 'Network Access with the new address. This window lifts by itself once '
        + 'they do.';
  } else if (net.where === 'internet') {
    title = 'No internet connection';
    body = (navigator.onLine === false
             ? 'This computer is not connected to any network. '
             : 'This station can\'t reach the internet. ')
         + 'Nothing can be saved until it can. Check the Wi-Fi or network cable, '
         + 'and that the pantry\'s router and modem are working.';
  } else if (net.where === 'server') {
    title = 'The pantry server isn\'t responding';
    body = 'This station\'s internet connection is working, but the OpenPantry '
         + 'server is not working (' + net.reason + '). This is a problem with '
         + 'the hosting server, not the pantry\'s network — restarting the router '
         + 'won\'t help. If it lasts more than a few minutes, contact whoever '
         + 'looks after the OpenPantry website.';
  } else {
    title = 'Connection lost';
    body = 'This station can\'t reach the OpenPantry server (' + net.reason
         + '). Checking whether it\'s the internet or the server…';
  }
  $('netTitle').textContent = title;
  $('netBody').textContent  = body;

  const parts = [];
  if (net.notRecorded.length) {
    parts.push('NOT recorded — set aside and scan again once connected: '
             + net.notRecorded.join(', '));
  }
  if (net.maybe.length) {
    parts.push('May or may not have been saved — check This Order once connected: '
             + net.maybe.join(', '));
  }
  $('netLost').textContent = parts.join('\n');
  $('netLost').style.whiteSpace = 'pre-line';
  $('netLost').style.display = parts.length ? 'block' : 'none';

  $('netStatus').textContent = 'Stopped at ' + fmtClock(net.since)
    + (net.checks ? ' · checked ' + net.checks + ' time' + (net.checks === 1 ? '' : 's')
                    + ', last at ' + fmtClock(net.lastCheck) + ' — still down'
                  : ' · checking…');
}

// Backdrop click does nothing: the window lifts when the connection is back.
$('netPrompt').addEventListener('click', (e) => {
  if (e.target === $('netPrompt')) e.stopPropagation();
});
// Chrome reports the network adapter going away at once, which beats waiting
// for a request to fail. The reverse isn't trustworthy — 'online' fires when
// Wi-Fi reconnects whether or not the internet came with it — so it only
// brings the next probe forward; the probe decides.
window.addEventListener('offline', () => {
  connectionLost(new NetError('unreachable', 'this computer has no network connection', null));
});
window.addEventListener('online', () => { if (net.down) scheduleProbe(0); });

// One 'start' at a time. Several quick scans on an idle station each reach
// here before the first reply comes back; without this, each asked the server
// for an order of its own. The later ones wait on the first one's answer.
let startingOrder = null;

async function startOrderIfNeeded() {
  // Non-null while assisting too, so a helper's scans go to the shared order
  // instead of silently opening a competing one.
  if (state.orderId) return true;
  // In assist mode between orders: this item belongs to the next order, not to
  // one of this station's own. Join now — usually the poll has already done it
  // and this never runs, but an operator can beat the 2.5s tick. The server
  // refuses 'start' in this state anyway; this turns that refusal into the
  // join the operator meant.
  if (state.assistMode) return await joinNextOrderToAssist({ forItem: true });
  if (!startingOrder) {
    startingOrder = (async () => {
      const r = await postJson('../api_order.php', {action:'start'});
      if (!r.ok) { flash('Could not start order: ' + (r.error || 'unknown'), 'error'); return false; }
      state.orderId = r.order_id;
      $('assistCard').style.display = 'none';   // this station is no longer free
      applyRole('owner', r.order_id, r.started_at, 0);
      resetTable();
      return true;
    })().finally(() => { startingOrder = null; });
  }
  return await startingOrder;
}

// After ending or cancelling, reload the page so the "This Order" table and
// stats start from a clean slate. The query params carry the confirmation
// message across the refresh (rendered server-side into #orderStartLabel).
$('btnEnd').addEventListener('click', async () => {
  const r = await postJson('../api_order.php', {action:'end'});
  if (!r.ok) { alert(r.error || 'Could not end order'); return; }
  location.href = location.pathname
    + '?closed=' + encodeURIComponent(r.order_id)
    + '&at=' + encodeURIComponent(r.ended_at || '');
});

$('btnCancel').addEventListener('click', async () => {
  const r = await postJson('../api_order.php', {action:'cancel'});
  if (!r.ok) { alert(r.error || 'Could not cancel order'); return; }
  location.href = location.pathname + '?cancelled=' + encodeURIComponent(r.order_id);
});

// The confirmation is already rendered into the page, so drop the query
// params — a later manual refresh shouldn't re-show a stale message.
if (location.search) history.replaceState(null, '', location.pathname);

// ── Camera scanning ────────────────────────────────────────────────────────
// A phone pointed at a barcode, feeding the same handleScan() the laser
// scanner feeds — so the 990001/990002/990003 command codes, auto-start, the unknown-UPC
// prompt and the produce-weight flow all work identically from the camera.
// Mainly for team scanning: a volunteer with a phone can assist an order
// running on the wired station.

// The camera needs a secure context (https, or localhost). Say so up front
// rather than letting getUserMedia fail with a bare "NotAllowedError".
function cameraAvailable() {
  if (typeof Html5Qrcode === 'undefined') {
    flash('Camera library did not load — check the network connection, then reload.', 'error');
    return false;
  }
  if (!window.isSecureContext) {
    flash('The camera needs a secure (https) connection on this device.', 'error');
    return false;
  }
  return true;
}

$('camStart').addEventListener('click', async () => {
  if (state.scanner) return;
  if (!cameraAvailable()) return;
  $('camStart').disabled = true;   // pre-disable: starting takes a moment
  const reader = $('reader');
  reader.style.display = 'block';
  try {
    const scanner = new Html5Qrcode('reader');
    await scanner.start(
      { facingMode: 'environment' },   // rear camera on a phone
      {
        fps: 10,
        qrbox: { width: 280, height: 160 },
        // Retail barcodes only. Narrowing the formats measurably improves both
        // decode speed and the false-read rate versus scanning everything.
        formatsToSupport: [
          Html5QrcodeSupportedFormats.UPC_A,
          Html5QrcodeSupportedFormats.UPC_E,
          Html5QrcodeSupportedFormats.EAN_13,
          Html5QrcodeSupportedFormats.EAN_8,
          Html5QrcodeSupportedFormats.CODE_128,
        ],
      },
      onCameraDecode,
      () => {}   // per-frame "no barcode in view" — expected, so swallow it
    );
    // Only now is the camera actually live; setting state.scanner earlier would
    // suppress refocus() while the laser field was still the only input.
    state.scanner = scanner;
    $('thisOrderCard').classList.add('cam-on');
    $('camStop').disabled = false;
    // The soft keyboard would cover the viewfinder — let the camera be the input.
    barcodeInput.blur();
    flash('Camera on — point it at a barcode.', 'info');
  } catch (e) {
    reader.style.display = 'none';
    $('camStart').disabled = false;
    flash('Could not start the camera: ' + (e && e.message ? e.message : e), 'error');
  }
});

async function stopCamera() {
  const scanner = state.scanner;
  if (!scanner) return;
  // Cleared first so refocus() is free again even if stop() throws.
  state.scanner = null;
  try { await scanner.stop(); } catch (_) {}
  try { scanner.clear(); } catch (_) {}
  $('reader').style.display = 'none';
  $('thisOrderCard').classList.remove('cam-on');
  $('camStart').disabled = false;
  $('camStop').disabled  = true;
}

$('camStop').addEventListener('click', async () => {
  $('camStop').disabled = true;
  await stopCamera();
  refocus();   // hand the laser scanner its field back
});

// Release the camera on navigation (End / Cancel reload the page). Best effort:
// stop() is async and may not finish, but the browser tears the stream down
// with the document anyway — this just makes the indicator light go out sooner.
window.addEventListener('pagehide', () => { if (state.scanner) stopCamera(); });

function onCameraDecode(text) {
  if (state.camPaused) return;
  // A modal is a question the operator is answering — a weight, or the name of
  // an unknown UPC. The camera stays live behind it (stopping and restarting
  // the stream is slow and drops the preview), but its reads are ignored until
  // the answer is in, so a barcode still in frame can't record a second item.
  if (modalOpen()) return;
  const code = String(text).trim();
  if (!code) return;
  // A camera re-decodes the same barcode many times a second while it stays in
  // frame. Pause briefly after each accepted read, and additionally suppress an
  // identical code for 1.5s, so one item is recorded once.
  const now = Date.now();
  if (state.lastCamCode === code && (now - state.lastCamAt) < 1500) return;
  state.lastCamCode = code;
  state.lastCamAt   = now;
  state.camPaused   = true;
  setTimeout(() => { state.camPaused = false; }, 1500);
  scanBeep();
  handleScan(code);
}

// ── AI kitchen help: recipe from the order / prep tips per item ──────────
// Both features fetch text from api_kitchen.php and route it to the printer
// through a hidden iframe on this page, so no tab or window opens and the
// maximized scan page keeps focus. The browser's print dialog still appears
// unless the station's browser runs with --kiosk-printing.
function printText(title, text) {
  const frame = document.createElement('iframe');
  frame.setAttribute('aria-hidden', 'true');
  // Zero-size rather than display:none — some browsers print a blank page
  // from an undisplayed frame.
  frame.style.cssText = 'position:fixed; right:0; bottom:0; width:0; height:0; border:0;';
  document.body.appendChild(frame);
  const w = frame.contentWindow;
  w.document.open();
  w.document.write('<!doctype html><html><head><title>' + escape(title) + '</title><style>'
    + 'body { font: 15px/1.6 Georgia, serif; color: #222; margin: 40px auto; max-width: 680px; }'
    + 'h1 { font-size: 1.5rem; margin-bottom: 4px; }'
    + '.meta { font-size: .8rem; color: #777; margin-bottom: 20px; }'
    + 'pre { white-space: pre-wrap; font: inherit; }'
    + '.foot { font-size: .75rem; color: #777; border-top: 1px solid #ccc; margin-top: 24px; padding-top: 8px; }'
    + '</style></head><body>'
    + '<h1>' + escape(title) + '</h1>'
    + '<div class="meta">' + new Date().toLocaleString() + '</div>'
    + '<pre>' + escape(text) + '</pre>'
    + '<div class="foot">AI-generated suggestion — use your judgment on quantities and cooking times.</div>'
    + '</body></html>');
  w.document.close();
  // The dialog closing (printed or cancelled) is when the barcode field can
  // take focus back; the frame is single-use, so drop it then too.
  w.addEventListener('afterprint', () => {
    setTimeout(() => frame.remove(), 0);
    refocus();
  }, {once: true});
  // Same-origin about:blank renders synchronously after close(); the short
  // delay just lets fonts/layout settle before the print dialog opens.
  setTimeout(() => {
    try { w.print(); } catch (e) { frame.remove(); refocus(); }
  }, 300);
}

$('btnRecipe').addEventListener('click', async () => {
  if (!state.orderId) { flash('No open order — scan items first.', 'info'); return; }
  const btn = $('btnRecipe');
  const label = btn.textContent;
  btn.disabled = true;
  btn.textContent = '⏳ Asking the AI…';
  try {
    const r = await postJson('../api_kitchen.php', {action: 'recipe'},
                             {timeout: AI_TIMEOUT_MS, soft: true});
    if (!r.ok) { flash(r.error || 'Could not get a recipe', 'error'); return; }
    printText('Recipe Suggestion — Order #' + r.order_id, r.text);
  } catch (e) {
    flash('Recipe request failed: ' + e.message, 'error');
  } finally {
    btn.textContent = label;
    btn.disabled = false;
    refocus();
  }
});

// Delegated: rows are re-rendered per scan, so listen on the table instead of
// binding each link.
$('scanTable').addEventListener('click', async (e) => {
  const a = e.target.closest('a.prep-link');
  if (!a) return;
  e.preventDefault();
  const name = a.dataset.name;
  flash('Asking the AI how to prepare ' + name + '…', 'info');
  try {
    const r = await postJson('../api_kitchen.php', {action: 'prepare', generic_name: name},
                             {timeout: AI_TIMEOUT_MS, soft: true});
    if (!r.ok) { flash(r.error || 'Could not get preparation tips', 'error'); return; }
    printText('How to Prepare & Serve: ' + name, r.text);
  } catch (e2) {
    flash('Preparation-tips request failed: ' + e2.message, 'error');
  } finally {
    refocus();
  }
});

// The barcode field's own keys. The stray-key catcher below also hands it a
// terminator that arrived while focus was elsewhere, so it works from the
// field's value alone and never assumes the field has focus.
async function onBarcodeKeydown(e) {
  if (e.key === 'Escape') {
    barcodeInput.value = '';
    hideNameMatches();
    return;
  }
  // ↑/↓ choose which match Enter will take. Only while a list of matches is
  // showing — otherwise the keys keep their usual meaning in the field.
  if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && nameMatches.length) {
    e.preventDefault();
    nameSel = moveMatchSel(nameBox, nameSel, nameMatches.length,
                           e.key === 'ArrowDown' ? 1 : -1);
    return;
  }
  // Accept either Enter or Tab as the scanner's terminator.
  if (e.key !== 'Enter' && e.key !== 'Tab') return;
  e.preventDefault();
  const code = barcodeInput.value.trim();
  // Judged before this terminator is marked, so it sees the burst it ends.
  const lost = looksLikeLostBurst();
  lastTerminatorAt = Date.now();
  if (!code) {
    if (lost) scanLostOnTheWay();
    return;
  }
  // A scale transmission lands in this field whenever no modal has focus. It
  // always carries a unit suffix ("1.120lb"), and no barcode or lookup name
  // looks like that, so it can be split off before the name-query branch.
  if (isScaleTransmission(code)) {
    barcodeInput.value = '';
    hideNameMatches();
    await handleScaleWeight(code);
    return;
  }
  // One or two digits on their own: a count for the item just added (see
  // handleCount). No barcode or PLU is that short, so nothing else wants this
  // text — except the tail of a scan whose first digits were swallowed, which
  // must buzz as a lost scan rather than multiply the previous item.
  if (isCountEntry(code)) {
    barcodeInput.value = '';
    hideNameMatches();
    if (lost) { lastAdded = null; scanLostOnTheWay(); return; }
    await handleCount(Number(code));
    return;
  }
  // Letters present → this is a name query, not a barcode. Accept the
  // selected match — the top one unless the arrow keys moved it.
  if (isNameQuery(code)) {
    await tryAcceptName(code);
    return;
  }
  barcodeInput.value = '';
  hideNameMatches();
  await handleScan(code);
}
barcodeInput.addEventListener('keydown', onBarcodeKeydown);

// ── Keeping the scanner connected ────────────────────────────────────────
// A USB laser scanner is a keyboard: it types the digits and presses Enter,
// and the scan only counts if those keystrokes land in the barcode field. Where
// they land instead, nothing happens — no buzz, no banner, no row — which is
// how a helper tablet could stop adding items with nothing on either screen to
// say so. Three guards, one per way the keystrokes can go astray:
//
//  1. Focus somewhere else on the page. The catcher below sends a stray
//     character into the field and a stray Enter/Tab through the field's own
//     handler, so the scan records wherever focus happened to be.
//  2. The field holds focus but its typing doesn't arrive. Chrome on Android
//     can lose the link between a hardware keyboard and the focused field —
//     after the screen sleeps, or the scanner re-enumerates on the USB port —
//     while still reporting the field as focused, so the safety net above sees
//     nothing to fix. Waking the page drops focus and takes it again, which
//     re-makes that link. If the digits are swallowed anyway but the Enter gets
//     through, looksLikeLostBurst() catches it and buzzes.
//  3. The page itself has lost the keyboard to another window or a system
//     dialog. Nothing in a page can take that back, so #scanNotReady says it
//     plainly until someone taps.
//
// None of this reaches a scanner Android itself has stopped hearing (a USB port
// powered down in sleep): those keystrokes never arrive at the browser at all.

const LOST_BURST_KEYS   = 4;      // character keys that make a burst a scan
const LOST_BURST_MS     = 1000;   // a scanner types a whole code inside this
const LOST_BURST_GAP_MS = 300;    // ...and presses Enter this soon after it
let keyTimes = [];                // recent character keydowns, any target
let lastTerminatorAt = 0;         // the last Enter/Tab/Escape anywhere

// A control that takes typing, as opposed to a button or a switch. Keys aimed
// at one of these are the operator's, not stray scanner output.
function isTextEntry(el) {
  if (!el) return false;
  if (el.isContentEditable || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') return true;
  return el.tagName === 'INPUT'
      && !/^(checkbox|radio|button|submit|reset|range|color|file|image)$/i.test(el.type);
}

// Did character keys arrive in a scanner-speed burst ending just now, with
// nothing in the field to show for them? 'Unidentified' / 229 is what Chrome on
// Android reports for a key the keyboard layer took over, so those count too.
// The gap test keeps it to scanners: a person who tapped a name match and then
// pressed Enter on the emptied field took longer than that.
function looksLikeLostBurst() {
  const now = Date.now();
  const since = Math.max(lastTerminatorAt, now - LOST_BURST_MS);
  const recent = keyTimes.filter((t) => t > since);
  return recent.length >= LOST_BURST_KEYS
      && now - recent[recent.length - 1] < LOST_BURST_GAP_MS;
}

function scanLostOnTheWay() {
  flash('A scan reached this page but not the barcode box, so nothing was '
      + 'recorded. Scan that item again.', 'error');
  resetScanFocus();
}

// Drop focus and take it again: re-makes the keyboard's link to the field
// (guard 2) without touching what is typed in it.
function resetScanFocus() {
  if (modalOpen() || state.scanner) return;
  barcodeInput.blur();
  barcodeInput.focus();
}

function updateScanReady() {
  // With the camera running the laser scanner isn't this page's input.
  const lost = !document.hasFocus() && !state.scanner;
  $('scanNotReady').style.display = lost ? '' : 'none';
}

window.addEventListener('keydown', (e) => {
  if (e.ctrlKey || e.altKey || e.metaKey) return;
  const k = e.key || '';
  if (k.length === 1 || k === 'Unidentified' || e.keyCode === 229) {
    keyTimes.push(Date.now());
    if (keyTimes.length > 64) keyTimes.shift();
  }
  if (k === 'Escape') { lastTerminatorAt = Date.now(); return; }
  if (e.target === barcodeInput) return;   // the field's own handler has it
  const terminator = k === 'Enter' || k === 'Tab';
  // A modal's field, or anywhere else text is typed: the operator's keys.
  if (modalOpen() || isTextEntry(e.target)) {
    if (terminator) lastTerminatorAt = Date.now();
    return;
  }
  if (terminator) {
    // Only with a code waiting: a bare Enter on a focused button still
    // presses it, but one ending a scan must not press End Order.
    if (barcodeInput.value.trim()) onBarcodeKeydown(e);
    else lastTerminatorAt = Date.now();
    return;
  }
  // A stray character: into the field it goes, and focus with it so the rest
  // of the burst lands there natively. Not a space — barcodes have none, and
  // a space on a focused button or switch is someone pressing it.
  if (k.length === 1 && k !== ' ') {
    e.preventDefault();
    refocus();
    const start = barcodeInput.selectionStart ?? barcodeInput.value.length;
    const end   = barcodeInput.selectionEnd   ?? barcodeInput.value.length;
    barcodeInput.setRangeText(k, start, end, 'end');
    barcodeInput.dispatchEvent(new Event('input', { bubbles: true }));
  }
}, true);

// Guard 2: coming back from a sleeping screen, another app, or the back-
// forward cache. The short delay lets Chrome finish restoring the page first.
function onScanPageWake() {
  updateScanReady();
  setTimeout(resetScanFocus, 150);
}
document.addEventListener('visibilitychange', () => { if (!document.hidden) onScanPageWake(); });
window.addEventListener('focus', (e) => { if (e.target === window) onScanPageWake(); });
window.addEventListener('blur',  (e) => { if (e.target === window) updateScanReady(); });
window.addEventListener('pageshow', (e) => { if (e.persisted) onScanPageWake(); });

// ── Add-by-name type-ahead ───────────────────────────────────────────────
// Typing letters into the barcode field searches the lookup-table names
// (produce codes + cached UPCs). Enter or Tab records the selected match — the
// one printed large, the top one until ↑/↓ move it — via its PLU/UPC, same as
// a scan. A scanner burst is all digits, so it never triggers this path.
let nameMatches = [];      // matches currently rendered in the list
let nameTotal = 0;         // total distinct names matched (may exceed list)
let nameShownQ = null;     // query the rendered list answers
let nameSel = 0;           // index of the row Enter will take
let nameSearchTimer = null;
let nameSearchSeq = 0;     // discard out-of-order responses
const nameBox = $('nameMatches');

function isNameQuery(v) { return /[a-z]/i.test(v); }

function hideNameMatches() {
  nameBox.style.display = 'none';
  nameBox.innerHTML = '';
  nameMatches = [];
  nameTotal = 0;
  nameShownQ = null;
  nameSel = 0;
}

// Move the selected row of a match list (name or PLU) by `step`, stopping at
// either end, and return the new index. Only the classes change — the rows
// themselves stay put, so a tap still lands on the row under the finger.
function moveMatchSel(box, sel, count, step) {
  const next = Math.max(0, Math.min(count - 1, sel + step));
  const rows = box.querySelectorAll('.nm-row');
  rows.forEach((r, k) => r.classList.toggle('nm-sel', k === next));
  if (rows[next]) rows[next].scrollIntoView({ block: 'nearest' });
  return next;
}

barcodeInput.addEventListener('input', () => {
  const v = barcodeInput.value.trim();
  clearTimeout(nameSearchTimer);
  // "1.120lb" arrives one keystroke at a time; its last two characters are
  // letters, which would otherwise fire a name search for a half-typed weight.
  if (isScaleTyping(v)) { hideNameMatches(); return; }
  if (!isNameQuery(v) || v.length < 2) { hideNameMatches(); return; }
  nameSearchTimer = setTimeout(async () => {
    const seq = ++nameSearchSeq;
    const r = await postJson('../api_scan.php', {action:'search', q: v});
    if (seq !== nameSearchSeq) return;                       // superseded
    if (!isNameQuery(barcodeInput.value.trim())) return;     // cleared/scanned meanwhile
    if (!r.ok) {
      // Distinguish a server/API failure from a genuine zero-match result —
      // e.g. a stale api_scan.php without the search action answers
      // "Missing barcode", which must not read as "no such item".
      nameMatches = [];
      nameTotal = 0;
      nameShownQ = null;
      nameBox.innerHTML = '<div class="nm-hint">⚠ Name search unavailable: '
        + escape(r.error || 'server error') + '</div>';
      nameBox.style.display = 'block';
      return;
    }
    nameMatches = r.matches || [];
    nameTotal   = r.total || nameMatches.length;
    nameShownQ  = v;
    nameSel     = 0;      // new text, new list: back to the best match
    renderNameMatches();
  }, 200);
});

function renderNameMatches() {
  if (!nameTotal) {
    nameBox.innerHTML = '<div class="nm-hint">No matching names in the lookup tables.</div>';
    nameBox.style.display = 'block';
    return;
  }
  const unique = nameTotal === 1;
  nameBox.innerHTML = nameMatches.map((m, i) =>
    `<div class="nm-row${i === nameSel ? ' nm-sel' : ''}" onclick="acceptNameMatch(${i})">
       <div>
         <div class="nm-name">${escape(m.name)}</div>
         ${m.brand ? '<div class="nm-brand">' + escape(m.brand) + '</div>' : ''}
       </div>
       <div class="nm-code">${escape(codeLabel(m.code))}</div>
     </div>`).join('')
    + `<div class="nm-hint">${unique
        ? '↵ Press Enter or Tab to add this item'
        : '↵ Enter adds the large item — ↑↓ to choose another, keep typing, or tap one ('
          + nameTotal + ' matches).'}</div>`;
  nameBox.style.display = 'block';
}

// Enter/Tab on a name query accepts the selected match. When the list on
// screen answers exactly this text, the large row is what the operator is
// looking at — and may have picked with the arrows — so take it as shown.
// Otherwise the list is stale (Enter beat the debounce) or absent; re-query
// and take the top of the fresh result instead.
async function tryAcceptName(q) {
  clearTimeout(nameSearchTimer);
  if (q === nameShownQ && nameMatches.length) {
    await acceptNameMatch(nameSel);
    return;
  }
  const r = await postJson('../api_scan.php', {action:'search', q});
  if (!r.ok) { flash(r.error || 'Name search failed', 'error'); return; }
  nameMatches = r.matches || [];
  nameTotal   = r.total || nameMatches.length;
  if (!nameMatches.length) {
    // Dead end — flash('error') buzzes and clears the field, so the next
    // scan starts clean instead of appending to the failed query.
    flash('No lookup names match "' + q + '".', 'error');
    return;
  }
  await acceptNameMatch(0);
}

async function acceptNameMatch(i) {
  const m = nameMatches[i];
  if (!m) return;
  barcodeInput.value = '';
  hideNameMatches();
  await handleScan(m.code);   // records via the item's PLU/UPC, same as a scan
  refocus();
}

// ── Count after an item: "Canned Beets", then 6 ──────────────────────────
// A number from 1 to 15 entered on its own right after an item is scanned or
// added by name means "this many of it in all". The item already went in once,
// so the number less one more are added — each its own row, exactly as if the
// item had been scanned that many times. One request writes them all or none.
//
// A count applies once, to the item this station added last: another scan or
// command code, a removal of that row (here, by 990003, or by a teammate), or
// the end of the order all leave nothing for a number to multiply. Weighed
// produce is refused — every one of those is weighed on its own.
const COUNT_MAX = 15;
let lastAdded = null;   // { barcode, name, kind, scanId, orderId } — see afterRecord

function isCountEntry(v) { return /^\d{1,2}$/.test(v); }

async function handleCount(n) {
  if (n < 1 || n > COUNT_MAX) {
    // Not taken as a count, so the item stays available for the right number.
    flash('Enter a count from 1 to ' + COUNT_MAX + ' right after an item.', 'error');
    return;
  }
  const last = lastAdded;
  lastAdded = null;
  const row = last && last.scanId
    && $('scanTable').querySelector('tbody tr[data-scan-id="' + last.scanId + '"]');
  if (!last || last.orderId !== state.orderId || !row) {
    flash('Scan or enter an item first, then enter how many of it in all.', 'error');
    return;
  }
  if (last.kind === 'produce') {
    flash(last.name + ' is weighed — weigh each one instead of entering a count.', 'error');
    return;
  }
  if (n === 1) {
    flash('1 ' + last.name + ' — already on this order.', 'info');
    return;
  }
  const label = n + ' × ' + last.name;
  if (net.down) { refuseWhileDown(label); return; }
  let rec;
  try {
    rec = await postJson('../api_scan.php',
      {action: 'record', barcode: last.barcode, copies: n - 1});
  } catch (e) {
    if (!(e instanceof NetError)) throw e;
    // All-or-none on the server, so "maybe" means all of them or none.
    noteLostItem(label, e.action === 'record' && !e.notSent);
    return;
  }
  if (!rec.ok) { afterRecord(rec); return; }
  if (state.role === 'assist' && state.scanBeep && !state.scanner) scanBeep();
  const items = rec.items || [rec.item];
  items.forEach((it) => appendRow(it));
  bumpStats(rec.item, rec.scan_count);
  showLast(last.name, last.barcode, n + ' in all');
  flash('Added ' + (n - 1) + ' more ' + last.name + ' — ' + n + ' in all.', 'info',
        { style: 'success' });
}

// Visual indicator: highlight the input when it has focus so the operator
// instantly knows the scanner will land in the right place.
barcodeInput.addEventListener('focus', () => {
  barcodeInput.style.borderColor = 'var(--green)';
  barcodeInput.style.boxShadow = '0 0 0 3px rgba(139,175,58,.25)';
});
barcodeInput.addEventListener('blur', () => {
  barcodeInput.style.borderColor = '';
  barcodeInput.style.boxShadow = '';
});

// ── Weighed produce: either half may arrive first ────────────────────────
// A weighed produce entry is a PLU plus a weight, and the operator can supply
// them in either order — no setting picks one, because the two are told apart
// by what arrives. The scale types decimal pounds with an "lb" suffix; a PLU is
// bare digits. Nothing else on this page looks like either.
//
//   PLU first  → the "Weight required" window opens and the scale (or the
//                keypad) fills it in, exactly as it always has.
//   Scale first→ the reading is held on a strip above the barcode field — no
//                window, so scanning other items carries on undisturbed — and
//                is recorded with the first by-the-pound code scanned.
//
// Either way the platform then has to be cleared: the scale only re-arms after
// it returns to zero, so one item can't be sent twice.
const SCALE_LB_RE    = /^-?\d*\.?\d+\s*(lb|lbs)\.?$/i;
const SCALE_OTHER_RE = /^-?\d*\.?\d+\s*(kg|g|oz)\.?$/i;
// Two readings this close together are the same settled weight sent twice, not
// two items — clearing the platform and settling a new item takes far longer.
const SCALE_ECHO_MS  = 3000;
const SCALE_ECHO_LBS = 0.0005;

function isScaleTransmission(v) { return SCALE_LB_RE.test(v) || SCALE_OTHER_RE.test(v); }
// Partial transmission still being typed: digits first, letters only at the end.
function isScaleTyping(v) { return /^-?[\d.]+\s*[a-z]*\.?$/i.test(v) && /\d/.test(v); }

function parseScaleWeight(v) {
  if (!SCALE_LB_RE.test(String(v).trim())) return null;
  const n = parseFloat(v);
  return isFinite(n) ? n : null;
}

// Pounds shown back to the operator both ways: decimal pounds is what gets
// stored, lb + oz is what they can check against the scale's own display.
function fmtLbs(lbs) {
  const whole = Math.floor(lbs);
  return lbs.toFixed(2) + ' lb  (' + whole + ' lb ' + ((lbs - whole) * 16).toFixed(1) + ' oz)';
}

function isScaleEcho(lbs) {
  return state.lastScaleLbs !== null
      && Math.abs(lbs - state.lastScaleLbs) < SCALE_ECHO_LBS
      && (Date.now() - state.lastScaleAt) < SCALE_ECHO_MS;
}

async function handleScaleWeight(raw) {
  // Wrong unit on the scale. Recording a kilogram reading as pounds would
  // understate produce by more than half, so refuse it outright.
  if (SCALE_OTHER_RE.test(raw)) {
    flash('Scale sent "' + raw + '" — switch the scale to pounds (lb). '
        + 'Weights are recorded in pounds.', 'error');
    return;
  }
  const lbs = parseScaleWeight(raw);
  if (lbs === null) return;
  if (lbs <= 0) {
    flash('Scale sent ' + raw + ' — place the item on the platform and let the '
        + 'reading settle.', 'error');
    return;
  }
  await acceptScaleWeight(lbs, { echoCheck: true });
}

// Everything a captured weight goes through, whichever way it arrived: typed
// by a keyboard-wedge cable, or decoded from a WebHID scale report. Keeping
// this transport-agnostic is what lets a USB scale reuse the whole scale-first
// flow — PLU window, mismatch handling, recording — without duplicating it.
//
// `echoCheck` guards the wedge path, where one settled reading is sometimes
// transmitted twice. The HID path passes false: it already refuses to capture
// again until the platform returns to zero, which is a stronger rule, and the
// time-based echo window would wrongly swallow a second item that happens to
// weigh the same.
async function acceptScaleWeight(lbs, opts) {
  const echoCheck = !opts || opts.echoCheck !== false;
  // A scanned item is already waiting for its weight — the reading belongs to
  // that item, so complete it rather than starting a second entry. Through the
  // weight window if the operator has opened it, otherwise straight from the
  // strip the item is waiting on.
  if (state.pendingProduce) {
    if ($('weightPrompt').style.display !== 'none') {
      state.weightDigits  = '';
      state.weightDecimal = String(lbs);
      renderWeight();
      await submitWeight();
    } else {
      await recordWaitingProduce(lbs);
    }
    return;
  }
  if (echoCheck && isScaleEcho(lbs)) {
    state.lastScaleAt = Date.now();   // keep the echo window alive
    return;
  }
  // A weight is already held, waiting for its PLU. Replacing it would beep for
  // a second item and silently drop the first. The held entry has to be
  // finished or discarded first — this is the last line of defence, and the
  // HID path refuses earlier so it can explain itself on the strip.
  //
  // A wedge scale is the exception: it sends when its own key is pressed, so a
  // second, different reading is the operator re-weighing the item they are
  // still identifying, and the newer value is the one they mean.
  if (state.pendingWeight !== null) {
    if (!echoCheck) return;
    state.pendingWeight = lbs;
    state.lastScaleLbs  = lbs;
    state.lastScaleAt   = Date.now();
    renderHeldWeight();
    $('pluWeight').textContent = fmtLbs(lbs);
    flash('Reading updated — ' + lbs.toFixed(2) + ' lb is the weight that will '
        + 'be recorded.', 'info');
    return;
  }
  // First item of a session can be a weighed one, so open the order here too.
  if (!(await startOrderIfNeeded())) return;
  // Held, not asked for. Nothing opens and focus stays where it is: the
  // operator may be halfway through scanning a package, and a window taking the
  // keyboard at that moment splits the scan between two fields. The weight
  // waits on the strip until a produce-by-the-pound code arrives (scanItem).
  state.pendingWeight = lbs;
  state.heldNewest    = true;
  state.lastScaleLbs  = lbs;
  state.lastScaleAt   = Date.now();
  renderHeldWeight();
  // No scale connected over WebHID, so this reading was typed by a keyboard-
  // wedge scale — sent when the operator pressed its key, with their attention
  // on this item. Those stations keep the PLU window they have always had. It
  // sounds the same chirp itself.
  if (!hid.device) openPluModal(lbs);
  else alertBeep();
}

// The strip for an item waiting on the scale, kept in step with
// state.pendingProduce. Hidden while the weight window is open over the same
// item, so the two never both ask for it.
function renderWaitingProduce() {
  const p = state.pendingProduce;
  const show = !!p && $('weightPrompt').style.display === 'none';
  $('waitProduce').style.display = show ? 'flex' : 'none';
  if (p) $('waitProduceName').textContent = p.generic_name;
}

function cancelWaitingProduce() {
  const p = state.pendingProduce;
  state.pendingProduce = null;
  state.weightDigits = '';
  state.weightDecimal = null;
  closeWeightModal();
  renderWaitingProduce();
  if (p) flash(p.generic_name + ' cancelled — it was not recorded.', 'info');
  refocus();
}

// The scale has settled with an item waiting on the strip: record the pair.
// Nothing here touches focus or the barcode field — a scan may be in progress.
async function recordWaitingProduce(lbs) {
  const p = state.pendingProduce;
  // Out of the wait before the save, so a second reading or a second code
  // arriving mid-save cannot record this item twice.
  state.pendingProduce = null;
  renderWaitingProduce();
  let rec;
  try {
    rec = await postJson('../api_scan.php', {
      action: 'record', barcode: p.barcode, weight_lbs: lbs,
    });
  } catch (e) {
    if (!(e instanceof NetError)) throw e;
    if (e.notSent) {
      // Never sent. The item goes back to waiting, but the reading is spent —
      // the scale will not send it again until the platform has been cleared.
      if (!state.pendingProduce) { state.pendingProduce = p; renderWaitingProduce(); }
      flash(p.generic_name + ' was not recorded — no connection. Lift it off '
          + 'the scale and set it down again once the connection is back.', 'error');
      return;
    }
    noteLostItem(p.barcode, true);   // may or may not have landed
    return;
  }
  afterRecord(rec);
  if (rec.ok) {
    // The operator is usually scanning something else by now and not looking
    // here, so say it out loud: the weight is taken and the item can come off
    // the scale. Same chirp as a weight captured ahead of its PLU. Skipped
    // where afterRecord() has just played the assist station's per-item beep —
    // two tones at once would only blur.
    const assistBeeped = state.role === 'assist' && state.scanBeep && !state.scanner;
    if (!assistBeeped) alertBeep();
    flash('Recorded ' + lbs.toFixed(2) + ' lb of ' + p.generic_name
        + ' — clear the platform for the next item.', 'info');
  }
}

// The strip that shows a held weight, kept in step with state.pendingWeight —
// call it after every change to that.
function renderHeldWeight() {
  const held = state.pendingWeight !== null;
  $('heldWeight').style.display = held ? 'flex' : 'none';
  if (held) $('heldWeightLbs').textContent = fmtLbs(state.pendingWeight);
}

// ── USB scale over WebHID (DYMO M25 and other HID POS scales) ─────────────
// Postal/shipping scales that work with USPS postage software implement the
// HID Point of Sale "Scale" usage page (0x8D). They are not keyboards and they
// type nothing: they stream input reports carrying a status byte, a unit, a
// power-of-ten exponent and a 16-bit raw weight. So there is no focus to
// manage, no text to parse, no terminator to worry about, and the scale itself
// reports when the reading has settled — no software settle detection needed.
//
// Because the report layout is a published standard rather than a vendor
// format, any HID-compliant scale works with this code, not just the M25.
const HID_SCALE_USAGE_PAGE = 0x8d;

// HID POS scale status codes.
const HID_ST_FAULT      = 1;
const HID_ST_ZERO       = 2;   // stable at centre of zero — platform is clear
const HID_ST_MOTION     = 3;
const HID_ST_STABLE     = 4;   // settled with weight on the platform
const HID_ST_UNDER_ZERO = 5;
const HID_ST_OVER_LIMIT = 6;
const HID_ST_NEEDS_CAL  = 7;
const HID_ST_NEEDS_ZERO = 8;

// HID POS weight-unit codes → multiplier into pounds. Whatever unit the
// operator leaves the scale in, we store pounds — so unlike the wedge path
// there is no "scale left in kilograms" failure to guard against.
//
// These codes are 1-based and easy to get wrong by one, which is not a
// harmless slip: mistaking ounce (11) for troy ounce inflates every weight by
// about 10% and nothing on screen looks broken. Anchor points from the DYMO
// implementations — 0x02 is gram and 0x0B is ounce.
// Deliberately partial: carats, taels and tons can't come off a pantry scale,
// and an unmapped code raises a visible error rather than a silent wrong
// number.
const HID_UNIT_TO_LBS = {
  1:  1 / 453592.37,    // milligram
  2:  1 / 453.59237,    // gram
  3:  2.20462262,       // kilogram
  6:  1 / 7000,         // grain
  10: 1 / 14.5833333,   // troy ounce
  11: 1 / 16,           // ounce
  12: 1,                // pound
};

// Below this the platform counts as empty: idle readings are ignored and the
// scale is rearmed for the next item.
const HID_MIN_CAPTURE_LBS = 0.02;

// A single "stable" report is not enough to trust. Scales in this class raise
// the stable flag while the reading is still creeping — produce settling in a
// bag, a platform rebounding after an item lands, a shopper's hand still
// resting on it — so capturing on the first stable report banks a weight that
// is still moving. Instead the reading has to hold near where it started, for
// a sustained window and across several reports, before it counts as final.
//
// There are two settle paths, because the evidence differs in strength:
//
//   • Every report sits inside a band one division wide (HID_SETTLE_PARK_LBS)
//     — the value is parked, which is what a genuinely settled item looks
//     like. Capture quickly.
//   • The value jitters wider, inside the tolerance — weaker evidence. Hold
//     longer.
//
// A creeping weight leaves any fixed band by definition, so it can never
// qualify for the fast path. That is what lets this be responsive without
// giving anything back on accuracy: speed is granted only to readings that
// have actually stopped.
//
// Raise these if weights still land low; the cost is only a later beep.
//
// The fast path's hold is measured from when the reading last showed a value
// the run had not seen, not from when the window opened: a value that moved
// 100 ms ago has not been parked for the window's whole age, however old the
// window is.
const HID_SETTLE_FAST_MS = 400;     // how long a parked reading must hold
const HID_SETTLE_MS      = 700;     // hold when the value is still jittering
// A reading already caught creeping (two steps the same way) has to sit still
// for about the one-second gap the input stream alone used to demand. Creep
// slows as it ends, and its tail can pause longer than FAST_MS between steps;
// this keeps the quick capture for items that never moved, not ones that just
// stopped looking like they were moving. Under 1000 so that two parked
// one-second input frames still qualify despite timer jitter.
const HID_SETTLE_TREND_MS = 900;
// How far apart the readings in a parked run may be: one M25 division, 0.1 oz.
// Requiring them to be *identical* sent every item whose last digit flickers —
// a division either way, which is just the scale rounding a weight that sits
// near a step — off the fast path and onto the jittery one, which on
// one-second reports takes two to three seconds or more. The band is measured
// across the whole run (highest minus lowest), not reading to reading: steps of
// one division the same way are each within 0.1 oz of the last, but the second
// one leaves the band, so a creep still cannot pass as parked. The epsilon
// absorbs float error in the decoded pounds, so exactly one division counts.
const HID_SETTLE_PARK_LBS = 0.1 / 16 + 1e-9;
// Minimum samples either path must see. Measured on a DYMO M25: it emits one
// input report per second for a stationary item, so on input reports alone
// each sample costs a full second, and this — not the timers above — is what
// you wait for. Two means the reading must hold unchanged across a one-second
// gap (within HID_SETTLE_PARK_LBS); three was two seconds of it and felt broken. One would be no
// confirmation at all — that is the setting that let a still-creeping weight
// get recorded.
//
// That one-second wait is why the scale is also *polled* while an item is
// settling (see HID_POLL_MS): once the feature report has proven it carries
// live readings, samples arrive about every 100 ms, the counts below are met
// almost at once, and the timers become the real gate — so capture lands a
// little under half a second after the reading stops moving, instead of one
// to two seconds after.
const HID_SETTLE_REPORTS = 2;
// The jittery path needs one more, because its evidence is weaker: the value is
// changing, just not by much. At 1 Hz two samples cannot tell a settled reading
// from a slow creep — a weight climbing under the drift tolerance would sail
// through on the second report. Three forces the creep to accumulate past the
// tolerance and restart the window, which is what stops it.
const HID_SETTLE_REPORTS_JITTER = 3;
// Drift allowed from the anchor before the window restarts. At one division
// (0.00625 lb on an M25) a reading flickering a division either side of centre
// spans two divisions and restarts the window constantly, which is a stall
// dressed up as caution. Two-and-a-bit divisions absorbs that flicker while
// still catching creep: real creep runs far faster than 0.015 lb per window.
const HID_SETTLE_TOL_LBS = 0.015;
// Smallest change that counts as "the weight moved", for the idle watchdog.
// Comfortably above the M25's 0.1 oz division so a jittering last digit does
// not read as activity.
const HID_CHANGE_LBS = 0.005;
// The M25 powers itself down to save its batteries, and a scale that has shut
// off looks exactly like one nobody has touched — both simply stop changing.
// After three quiet minutes, say so out loud rather than letting a volunteer
// set produce on a dead scale and wonder why nothing happens.
const SCALE_IDLE_MS = 180000;
// Separately: a scale that has produced no usable reading at all since the page
// connected to it is almost always simply switched off. That deserves an answer
// in seconds — nobody opening the page should sit through the three-minute idle
// timeout to be told the scale isn't on.
const SCALE_STARTUP_MS = 12000;
// Rearming is passive: it waits for an input report that shows the platform
// empty. On a scale that frames once a second, that means the platform has to
// stay empty across a frame boundary — and an operator who lifts one item and
// sets the next one down inside that second never produces an empty frame at
// all. The clearance happened between two reports and was never seen, so the
// station goes on waiting for one that has already been and gone.
//
// So while disarmed, ask instead of waiting. HID POS scales carry the same five
// bytes as a feature report, and reading it is a round trip on demand rather
// than a wait for the next scheduled frame, which brings the clear-the-platform
// pause down from about a second to about a tenth of one.
//
// The same poll runs while an item is settling on an armed platform, for the
// same reason: the settle check needs two matching readings, and waiting a
// second for the second one is most of the pause after the display settles.
// It only feeds the settle check once the feature report is proven live,
// though — a scale that answers it from a cached copy of its last input report
// would hand back the same number ten times a second, which looks exactly like
// a parked reading and would capture a creeping weight early. The proof is a
// polled reading the input stream never sent (see notePolledSample), which a
// cache cannot produce.
const HID_POLL_MS = 100;
// How long after the weight last changed an armed, empty platform keeps being
// polled. Waiting for an input frame to show an item has landed would start
// the poll up to a second late — after the item has mostly settled, which is
// both the delay this exists to remove and the motion the liveness proof needs
// to see. So the poll keeps running through a stretch of weighing, and stops
// only once the scale has sat untouched for this long, between customers.
const HID_POLL_ACTIVE_MS = 30000;

const hid = {
  device:       null,
  lastLbs:      null,   // last reported weight, for change detection
  lastChangeAt: 0,      // ms timestamp of the last change
  idleWarned:   false,  // the "make sure scale is on" message is showing
  armed:        true,   // false after a capture, until the platform clears
  settleAnchor: null,   // weight the current settle window opened at
  settleSince:  0,      // when it opened
  settleCount:  0,      // stable reports seen inside it
  settleLast:   null,   // previous reading, for spotting identical repeats
  settleExact:  0,      // consecutive reports inside the parked band
  exactSince:   0,      // when that parked run began
  parkLo:       null,   // lowest reading in the parked run
  parkHi:       null,   // highest reading in the parked run
  settleSign:   0,      // direction of the last change: +1, -1, or 0
  settleMono:   0,      // consecutive changes in that same direction
  connectedAt:  0,      // when this device was opened
  everRead:     false,  // a usable weight has arrived since connecting
  motionStreak: 0,      // consecutive non-stable reports
  capturedLbs:  null,   // weight that disarmed the platform, for swap detection
  readyOwed:    false,  // a capture happened; the ready tick is owed once clear
  reportId:     0,      // report ID the scale streams on, for the clearance poll
  polling:      false,  // a clearance poll is in flight
  pollBroken:   false,  // this scale answers no feature reads — stop asking
  pollLive:     false,  // feature reads proven live — polled samples may settle
  pollUnseen:   new Set(),  // polled readings not (yet) seen on the input stream
  inputKey:     null,   // status + raw weight of the last input report
  inputSeq:     0,      // input reports received, to spot a poll overtaken
};


// Any reading that isn't stable-and-holding drops the settle window, so a
// half-settled weight can never carry over into the next item's.
function resetSettle() {
  hid.settleAnchor = null;
  hid.settleSince  = 0;
  hid.settleCount  = 0;
  hid.settleLast   = null;
  hid.settleExact  = 0;
  hid.exactSince   = 0;
  hid.parkLo       = null;
  hid.parkHi       = null;
  hid.settleSign   = 0;
  hid.settleMono   = 0;
}

// Begin a parked run at this reading.
function startParkedRun(lbs, now) {
  hid.settleExact = 1;
  hid.exactSince  = now;
  hid.parkLo      = lbs;
  hid.parkHi      = lbs;
}

// Identity of a reading for the liveness proof: status and raw weight together,
// since a cached report would repeat both.
function scaleSampleKey(r) { return r.status * 65536 + r.raw; }

// A polled reading that differs from the last input report is a candidate
// proof that the feature report is live — but only a candidate. A cache that
// updates the instant the scale queues an input report can be read in the gap
// before that report reaches us. So the proof completes only when the *next*
// input report turns out not to be that value either: the poll saw a reading
// the input stream never carried, which a cache of that stream cannot do.
//
// Every candidate since the last frame is kept, not just the latest. An item
// landing produces its in-between readings first and its settled one last, and
// by the next frame the latest poll is that settled value — the one reading
// the frame is bound to match.
function notePolledSample(r) {
  if (hid.pollLive) return;
  const key = scaleSampleKey(r);
  if (key !== hid.inputKey) hid.pollUnseen.add(key);
}

function noteInputSample(r) {
  const key = scaleSampleKey(r);
  for (const k of hid.pollUnseen) if (k !== key) { hid.pollLive = true; break; }
  hid.pollUnseen.clear();
  hid.inputKey = key;
  hid.inputSeq++;
}

function scaleSupported() { return 'hid' in navigator; }

function setScaleStatus(text, kind) {
  const el = $('scaleStatus');
  if (!el) return;
  el.textContent = text || '';
  el.className = 'scale-status' + (kind ? ' ' + kind : '');
}

// Per-report status text. While "make sure scale is on" is showing, a sleeping
// scale's own frames must not paint over it — that message is the answer to
// what those frames mean, and it stays until a real weight change clears it.
function setScaleStatusLive(text, kind) {
  if (hid.idleWarned) return;
  setScaleStatus(text, kind);
}

function parseHidScaleReport(data) {
  // status, unit, exponent, weight LSB, weight MSB. The report ID is carried
  // separately by the event, so byte 0 here is already the status.
  if (!data || data.byteLength < 5) return null;
  const status = data.getUint8(0);
  const unit   = data.getUint8(1);
  const exp    = data.getInt8(2);
  const raw    = data.getUint16(3, true);
  const factor = HID_UNIT_TO_LBS[unit];
  // `raw` is carried through so the caller can tell an empty frame from a real
  // measurement in a unit we don't map — they need very different answers.
  if (factor === undefined) return { status: status, unit: unit, raw: raw, lbs: null };
  return { status: status, unit: unit, raw: raw,
           lbs: raw * Math.pow(10, exp) * factor };
}

// Only a *changed* weight proves someone is using the scale, and that is what
// resets the idle countdown — a scale sitting untouched is about to sleep.
//
// A report we cannot turn into a weight is not activity. A scale that has
// powered itself down keeps emitting empty frames, and counting those as use
// would hold the countdown open forever, so the "make sure scale is on" message
// could never appear — which is exactly the state it exists to report.
function scaleHeartbeat(lbs) {
  if (lbs === null) return;
  hid.everRead = true;   // the scale is on and talking sense
  const changed = (hid.lastLbs === null)
               || Math.abs(lbs - hid.lastLbs) >= HID_CHANGE_LBS;
  hid.lastLbs = lbs;
  if (!changed) return;
  hid.lastChangeAt = Date.now();
  if (hid.idleWarned) {
    hid.idleWarned = false;
    setScaleStatus('⚖ Scale ready', 'ok');
  }
}

// The platform is clear — take the next item. Shared with the clearance poll
// below, which reaches this same conclusion over the feature-report channel
// instead of waiting for the next input frame.
function rearmScale() {
  hid.armed        = true;
  hid.motionStreak = 0;
  hid.capturedLbs  = null;
  resetSettle();
  setScaleStatusLive('⚖ Scale ready', 'ok');
}

async function onScaleReport(e) {
  const r = parseHidScaleReport(e.data);
  if (!r) return;
  // Remembered for the clearance poll: the same report ID carries the scale's
  // feature report, and nothing else tells us what that ID is.
  hid.reportId = e.reportId;
  noteInputSample(r);
  scaleHeartbeat(r.lbs);

  // A scale that has powered itself down keeps the USB connection up and emits
  // empty frames — status 0, unit 0, weight 0. Those are neither a fault nor a
  // reading, so say nothing about them and let the idle watchdog be the thing
  // that speaks. Reading them as a unit problem is what used to put "set it to
  // lb or oz" on screen every time the scale went to sleep.
  if (!r.status || r.status > HID_ST_NEEDS_ZERO) return;

  if (r.status === HID_ST_OVER_LIMIT) {
    setScaleStatusLive('⚠ Over capacity — take the item off the scale.', 'warn');
    return;
  }
  if (r.status === HID_ST_FAULT || r.status === HID_ST_NEEDS_CAL) {
    setScaleStatusLive('⚠ Scale fault — switch it off and on again.', 'warn');
    return;
  }
  if (r.status === HID_ST_NEEDS_ZERO || r.status === HID_ST_UNDER_ZERO) {
    setScaleStatusLive('⚠ Scale needs re-zeroing — clear the platform and press its Tare/Zero key.', 'warn');
    return;
  }
  // An unconvertible reading of *zero* is an empty frame — a scale that is off
  // or asleep, which reports a unit of 0 and no weight. There is no unit for
  // the operator to change, so saying "set it to lb or oz" is both wrong and
  // the only thing they'd see on a freshly opened page. Stay quiet and let the
  // watchdog below report what is actually wrong: the scale isn't on.
  //
  // A non-zero value we cannot convert is a real measurement in a unit we
  // don't map, and that IS worth saying — the operator can fix it on the
  // scale's keypad.
  if (r.lbs === null) {
    if (r.raw > 0) {
      setScaleStatusLive('⚠ Scale is reporting an unrecognized unit ('
        + r.unit + ') — set it to lb or oz.', 'warn');
    }
    return;
  }
  // Platform clear → rearm for the next item. This is the HID equivalent of
  // "clear the platform", and it is why the wedge path's timed echo window is
  // not needed here.
  if (r.status === HID_ST_ZERO || r.lbs < HID_MIN_CAPTURE_LBS) {
    rearmScale();
    return;
  }
  if (r.status !== HID_ST_STABLE) {
    // One stray non-stable report in the middle of settling is normal — these
    // scales flicker in and out of "stable" as an item beds in. Throwing the
    // whole window away on a single blip is how a one-second settle turns into
    // five: it restarts over and over and never finishes. Two in a row means
    // the item really is moving.
    hid.motionStreak++;
    if (hid.motionStreak >= 2) {
      resetSettle();
      setScaleStatusLive('⚖ Weighing…', '');
    }
    return;
  }
  hid.motionStreak = 0;
  if (!hid.armed) {
    // A reading was already taken for whatever is sitting here — or refused,
    // above. Once the pending entry is resolved, say what has to happen next
    // instead of leaving a stale message on screen with the platform loaded.
    if (state.pendingWeight === null) {
      // Which of two things is sitting there decides what to say. A weight
      // matching the one that disarmed us is the same item, not yet lifted, so
      // the message is only a reminder. A *different* weight means a new item
      // landed before the scale rearmed — the clearance this station waits for
      // happened between two reports and was never seen — and that has to be
      // said plainly, because the item sitting there is not being weighed and
      // nothing will change until it is lifted off and set down again.
      //
      // Said, not sounded. readyBeep() is what paces the operator, and an item
      // put on early means they were not working to it; a second sound scolding
      // them for that buys nothing this message does not already say, and every
      // sound added here is one more to tell apart across a noisy room.
      const swapped = hid.capturedLbs === null
                   || Math.abs(r.lbs - hid.capturedLbs) > HID_SETTLE_TOL_LBS;
      setScaleStatusLive(
        swapped ? '⚠ Put on too soon — lift the item off and set it down again.'
                : '⚖ Clear the platform to weigh the next item.',
        swapped ? 'warn' : '');
    }
    return;
  }
  await settleScaleSample(r);
}

// One stable, loaded reading on an armed platform, from either source: an
// input report, or a clearance-style poll once the feature report is proven
// live. Both feed the same window, so a poll and the scheduled frame that
// follows it simply count as two samples.
async function settleScaleSample(r) {
  const now = Date.now();
  // Stable — but hold it. Comparing against the anchor rather than the previous
  // report is what stops a slow creep from settling: drifting a division per
  // report keeps restarting the window instead of quietly accumulating.
  if (hid.settleAnchor === null
      || Math.abs(r.lbs - hid.settleAnchor) > HID_SETTLE_TOL_LBS) {
    hid.settleAnchor = r.lbs;
    hid.settleSince  = now;
    hid.settleCount  = 1;
    hid.settleLast   = r.lbs;
    hid.settleSign   = 0;
    hid.settleMono   = 0;
    startParkedRun(r.lbs, now);
    setScaleStatusLive('⚖ Settling…', '');
    return;
  }
  hid.settleCount++;
  // Track which way the reading moved: a reading that keeps stepping the same
  // direction is creeping, however small each step is, while a flickering last
  // digit reverses. That direction — not the size of the step — is what tells
  // the two apart when there are barely any samples to judge from.
  //
  // The direction survives identical readings in between. Polled ten times a
  // second, a creep shows as a step, several repeats, then another step the
  // same way — clearing the direction on every repeat would hide the trend
  // completely. (Identical raw counts decode to identical floats, so !== is
  // exact here.)
  if (r.lbs !== hid.settleLast) {
    const sign = r.lbs > hid.settleLast ? 1 : -1;
    hid.settleMono  = (sign === hid.settleSign) ? hid.settleMono + 1 : 1;
    hid.settleSign  = sign;
  }
  hid.settleLast  = r.lbs;
  // Separately, is the value parked — has every reading since the run began
  // stayed inside one division of every other? A reading that widens the band
  // past that starts a new run from itself. A run broken by a polled motion
  // sample (pollScaleSettle) restarts here too.
  //
  // A reading that widens the band *within* the division — a value the run
  // has not shown before — keeps the run but restarts its hold. Otherwise the
  // first step of a creep would join the run with the hold already part-served
  // and capture a division or two short of where the creep ends. A flicker pays
  // this once, the first time it shows its second value; returning to a value
  // already seen widens nothing and costs nothing.
  if (hid.settleExact === 0) {
    startParkedRun(r.lbs, now);
  } else {
    const lo = Math.min(hid.parkLo, r.lbs);
    const hi = Math.max(hid.parkHi, r.lbs);
    if (hi - lo <= HID_SETTLE_PARK_LBS) {
      if (lo !== hid.parkLo || hi !== hid.parkHi) hid.exactSince = now;
      hid.settleExact++;
      hid.parkLo = lo;
      hid.parkHi = hi;
    } else {
      startParkedRun(r.lbs, now);
    }
  }

  // Two steps the same way is a trend, not noise — hold, whatever the timers say.
  const trending = hid.settleMono >= 2;
  const held    = now - hid.settleSince;
  const parked  = hid.settleExact >= HID_SETTLE_REPORTS
               && now - hid.exactSince
                  >= (trending ? HID_SETTLE_TREND_MS : HID_SETTLE_FAST_MS);
  const jittery = !trending
               && hid.settleCount >= HID_SETTLE_REPORTS_JITTER
               && held >= HID_SETTLE_MS;
  if (!parked && !jittery) {
    setScaleStatusLive('⚖ Settling…', '');
    return;
  }
  // Refuse to start a second weighing while one is still waiting for its PLU.
  // Removing the item and putting a new one on rearms the platform, so without
  // this the station would happily beep for item after item, each one quietly
  // replacing the weight the operator was in the middle of identifying.
  //
  // The reading is *discarded*, not queued, and the scale is disarmed with it:
  // this item went on by mistake, and springing a second PLU window on the
  // operator the instant they finish the first is how one mistake becomes two.
  // Weighing it for real means taking it off and putting it back on.
  if (state.pendingWeight !== null) {
    hid.armed       = false;
    hid.capturedLbs = r.lbs;
    hid.readyOwed   = true;
    setScaleStatusLive('⚠ No PLU entered.', 'warn');
    return;
  }
  hid.armed       = false;
  hid.capturedLbs = r.lbs;
  hid.readyOwed   = true;
  resetSettle();
  setScaleStatus('⚖ Total weight at ' + r.lbs.toFixed(2) + ' lb.', 'ok');
  await acceptScaleWeight(r.lbs, { echoCheck: false });
}

// Checked often enough to feel prompt, cheap enough to ignore.
setInterval(() => {
  if (!hid.device || hid.idleWarned) return;
  // Nothing usable since we connected — the scale is switched off, not merely
  // idle. Same thing to tell the operator, but answered in seconds: nobody
  // opening this page should wait out the three-minute idle timeout to be told
  // the scale isn't on.
  if (!hid.everRead) {
    if (Date.now() - hid.connectedAt < SCALE_STARTUP_MS) return;
    hid.idleWarned = true;
    errorBeep();
    setScaleStatus('⚠ Make sure scale is on.', 'warn');
    return;
  }
  if (!hid.lastChangeAt || Date.now() - hid.lastChangeAt < SCALE_IDLE_MS) return;
  hid.idleWarned = true;
  errorBeep();
  setScaleStatus('⚠ Make sure scale is on.', 'warn');
}, 5000);

// A polled sample on an armed platform. Only stable, loaded readings go to the
// settle window; anything else just breaks its run of identical readings, so a
// parked value has to be seen again before it can capture. The rest — motion
// streaks, faults, wrong units, rearming — stays with the input stream, which
// sees every frame the scale sends rather than whichever one a snapshot caught.
async function pollScaleSettle(r) {
  if (r.status === HID_ST_STABLE && r.lbs !== null && r.lbs >= HID_MIN_CAPTURE_LBS) {
    await settleScaleSample(r);
    return;
  }
  hid.settleExact = 0;
}

// Ask the scale rather than waiting for it to speak: whether the platform has
// been cleared yet while disarmed, and what an item settling on it reads while
// armed. Armed with nothing on the platform there is nothing to learn, and this
// costs a USB round trip ten times a second, so it stays quiet then.
setInterval(async () => {
  if (!hid.device) return;
  // "Take the next item." The platform disarmed for a capture and has since come
  // back to clear with its entry finished — the one moment the operator is
  // actually waiting on, and the reason they were watching this strip at all.
  //
  // Edge-triggered through readyOwed rather than fired off `armed`, because the
  // input path rearms on *every* empty frame: a scale sitting idle between
  // customers would otherwise tick once a second forever. And `armed` cannot
  // flicker into a double tick, because the only thing that clears it is a
  // capture, which takes a full settle to reach.
  //
  // Both orderings land here. Lift the item and then enter the PLU, or enter
  // the PLU and then lift the item — whichever comes second completes the pair,
  // and neither alone means the station can take another item. Ticking on the
  // lift alone would invite exactly the mistake this is meant to prevent: a new
  // item set down while the last one is still waiting to be identified, whose
  // reading is then thrown away with a buzz.
  if (hid.readyOwed && hid.armed && state.pendingWeight === null) {
    hid.readyOwed = false;
    readyBeep();
  }
  if (hid.pollBroken || hid.polling) return;
  if (!hid.reportId) return;   // nothing has streamed yet — no ID to ask on
  // Armed, the poll is worth its round trips only while the scale is in use:
  // something on the platform, or weighing recently enough that the next item
  // is probably on its way (HID_POLL_ACTIVE_MS). Before the feature report is
  // proven live these samples settle nothing — they are gathering that proof,
  // which the motion of an item landing on the platform supplies.
  const armed = hid.armed;
  if (armed
      && !(hid.lastLbs !== null && hid.lastLbs >= HID_MIN_CAPTURE_LBS)
      && Date.now() - hid.lastChangeAt >= HID_POLL_ACTIVE_MS) return;
  const seq = hid.inputSeq;
  hid.polling = true;
  let raw = null;
  try {
    raw = await hid.device.receiveFeatureReport(hid.reportId);
  } catch (err) {
    // Plenty of scales in this class expose no readable feature report. That is
    // not worth reporting — the station simply falls back to the passive rearm
    // it has always used — but asking every tenth of a second for the rest of
    // the shift would be.
    hid.pollBroken = true;
  }
  hid.polling = false;
  // A feature report carries its ID as byte 0, where an input report's travels
  // on the event instead, so drop it and the same parser applies.
  if (!raw || raw.byteLength < 6) return;
  const r = parseHidScaleReport(
    new DataView(raw.buffer, raw.byteOffset + 1, raw.byteLength - 1));
  if (!r) return;
  notePolledSample(r);
  // Armed or disarmed changed while we awaited — a capture or a rearm got there
  // first, and this sample answers a question nobody is asking any more.
  if (hid.armed !== armed) return;
  if (armed) {
    // An input frame that landed during the round trip is newer than this
    // sample; feeding the older one in after it would read as a change.
    if (!hid.pollLive || hid.inputSeq !== seq) return;
    await pollScaleSettle(r);
    return;
  }
  // Disarmed, this answers one question — is the platform clear — and nothing
  // else. Faults, wrong units and the motion streak all stay with the input
  // stream, which sees every frame the scale sends rather than whichever one
  // this snapshot happened to catch. A re-zero or under-zero status is
  // excluded for the same reason it is on the input path: it is a reading to
  // complain about, not a clearance to act on.
  const clear = r.status === HID_ST_ZERO
             || ((r.status === HID_ST_MOTION || r.status === HID_ST_STABLE)
                 && r.lbs !== null && r.lbs < HID_MIN_CAPTURE_LBS);
  if (clear) rearmScale();
}, HID_POLL_MS);

// Every path that can open the scale funnels through here, and they overlap:
// the load-time auto-connect, its two retry timers, the visibilitychange
// handler, a 'connect' event and the Connect button can all be in flight at
// once. Unserialized, two of them clear the `hid.device` check while the first
// is still awaiting getDevices(), both reach device.open(), and the loser's
// InvalidStateError paints "Could not open the scale" over a scale that just
// connected perfectly well. One chain, so they queue instead of collide.
let scaleOpenChain = Promise.resolve();
function openScale(device, opportunistic) {
  const run = async () => {
    // Re-checked here, not at the call site: a queued caller may have been
    // waiting behind the one that actually connected. The Connect button passes
    // opportunistic=false, because an operator picking a device from the picker
    // means switch to it even if something is already open.
    if (opportunistic && hid.device) return true;
    return await openScaleNow(device);
  };
  const next = scaleOpenChain.then(run, run);
  scaleOpenChain = next.catch(() => {});
  return next;
}

async function openScaleNow(device) {
  try {
    if (!device.opened) await device.open();
  } catch (err) {
    setScaleStatus('⚠ Could not open the scale: ' + err.message, 'warn');
    return false;
  }
  hid.device       = device;
  hid.lastLbs      = null;
  // Start the idle clock now, so a scale that is connected but already asleep
  // still raises the message instead of waiting forever for a first report.
  hid.lastChangeAt = Date.now();
  hid.idleWarned   = false;
  hid.armed        = true;
  hid.connectedAt  = Date.now();
  hid.everRead     = false;
  hid.capturedLbs  = null;
  hid.readyOwed    = false;
  // Cleared per device, not per page: the report ID and whether feature reads
  // work are facts about *this* scale, and carrying either over from the one
  // that was unplugged would poll the new one on the wrong ID, or not at all.
  hid.reportId     = 0;
  hid.polling      = false;
  hid.pollBroken   = false;
  hid.pollLive     = false;
  hid.pollUnseen.clear();
  hid.inputKey     = null;
  resetSettle();
  device.addEventListener('inputreport', onScaleReport);
  // Not "ready" yet — nothing has been heard from it. Claiming ready before a
  // single reading is what made a switched-off scale look fine on page load.
  setScaleStatus('⚖ Scale connected — waiting for a reading…', '');
  $('scaleConnect').style.display = 'none';
  return true;
}

async function connectScale() {
  let devices;
  try {
    devices = await navigator.hid.requestDevice({
      filters: [{ usagePage: HID_SCALE_USAGE_PAGE }],
    });
  } catch (err) {
    setScaleStatus('⚠ Scale not connected: ' + err.message, 'warn');
    return;
  }
  if (!devices || !devices.length) return;   // operator dismissed the picker
  await openScale(devices[0], false);
}

// Walk child collections too, not just the top level: plenty of devices hang
// the scale usage off a nested collection, and a top-level-only test then
// fails to recognize a scale the operator has already granted — which shows up
// as being asked to pick it from the list on every single visit.
function isScaleDevice(d) {
  if (!d || !d.collections) return false;
  const hit = (cols) => (cols || []).some(
    c => c.usagePage === HID_SCALE_USAGE_PAGE || hit(c.children));
  return hit(d.collections);
}

// A device we cannot classify either way: some platforms report an empty
// collections list until the device has been opened, and refusing those would
// strand a scale the operator has already picked. A device that *does* publish
// collections with no scale usage among them is not the same thing — that is a
// positive answer of "not the weight interface", and it gets no benefit of the
// doubt.
function couldBeScale(d) {
  if (!d) return false;
  if (isScaleDevice(d)) return true;
  return !d.collections || d.collections.length === 0;
}

// Chrome splits some scales into one HIDDevice per interface, and getDevices()
// returns every entry this origin was granted — so "granted" does not mean "the
// interface that reports weight". Take a positive usage-page match first and
// settle for an unclassifiable device only when nothing matched. Opening the
// wrong interface of the right scale looks exactly like a scale that is
// switched off, except that openScale() has already hidden the Connect button
// and set hid.device, so nothing left on the page can recover from it.
function pickGrantedScale(devices) {
  return devices.find(isScaleDevice) || devices.find(couldBeScale) || null;
}

async function autoConnectScale() {
  if (hid.device) return true;
  let granted;
  try {
    granted = await navigator.hid.getDevices();
  } catch (err) {
    setScaleStatus('⚠ Could not read the saved scale permission: '
      + err.message, 'warn');
    return false;
  }
  const scale = pickGrantedScale(granted);
  if (!scale) return false;
  return await openScale(scale, true);
}

// A device the operator has already granted comes back through getDevices()
// with no prompt, so the station reconnects silently on every later page load.
// The Connect button is only ever needed once per browser profile.
async function initScale() {
  if (!scaleSupported()) return;   // keyboard-wedge stations never see the bar
  $('scaleBar').style.display = 'flex';
  setScaleStatus('⚖ Scale not connected', '');
  $('scaleConnect').addEventListener('click', connectScale);

  navigator.hid.addEventListener('disconnect', (e) => {
    if (!hid.device || e.device !== hid.device) return;
    hid.device = null;
    hid.idleWarned = false;
    setScaleStatus('⚠ Scale disconnected — check its USB cable and power.', 'warn');
    $('scaleConnect').style.display = '';
  });
  // A granted device appearing on USB is the scale being switched on or plugged
  // in — but Chrome fires one event per HIDDevice, so a multi-interface scale
  // announces its non-weight interfaces here too, and whichever arrives first
  // wins. Opening the wrong one is unrecoverable (see pickGrantedScale), so the
  // usage-page test has to happen on this path as well, not just on the
  // getDevices() one.
  navigator.hid.addEventListener('connect', async (e) => {
    if (hid.device || !couldBeScale(e.device)) return;
    await openScale(e.device, true);
  });

  // Try now, then twice more. getDevices() can populate a beat after load on
  // some platforms, and a scale switched on while the page is still opening
  // arrives later still. Each call is a no-op once connected.
  await autoConnectScale();
  setTimeout(autoConnectScale, 1500);
  setTimeout(autoConnectScale, 5000);

  // Returning to a backgrounded kiosk tab shouldn't need a click either.
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) autoConnectScale();
  });
}
initScale();

// Messages inside the PLU window. Every rejection buzzes: the operator is
// looking at the scale and the item, not at the screen, so a silent red line
// is a rejection they don't notice until the order comes up short. pluNote()
// is the exception — it confirms something rather than refusing it, so it
// stays quiet and doesn't wear the error styling.
function pluMessage(msg, kind) {
  const e = $('pluError');
  if (!msg) { e.style.display = 'none'; e.textContent = ''; e.style.color = ''; return; }
  e.textContent = msg;
  e.style.color = (kind === 'note') ? 'var(--brown)' : '';
  e.style.display = 'block';
  if (kind !== 'note') errorBeep();
}
function pluError(msg) { pluMessage(msg, 'error'); }
function pluNote(msg)  { pluMessage(msg, 'note'); }

// With a WebHID scale connected this opens only for the operator, from the
// held-weight strip's Enter PLU button — never for the scale, whose reading can
// land at any moment and would take the keyboard from a scan in progress. It is
// the touch-station route there: a numeric keypad, and a name search limited to
// produce sold by the pound. A keyboard-wedge scale's reading still opens it
// directly (acceptScaleWeight). `beep` false opens it without the chirp.
function openPluModal(lbs, beep) {
  $('pluWeight').textContent = fmtLbs(lbs);
  $('pluInput').value = '';
  resetPluEntry();
  pluError('');
  const m = $('pluPrompt');
  m.style.display = 'flex';
  m.setAttribute('aria-hidden', 'false');
  if (beep !== false) alertBeep();
  // Defer focus until after the layout settles so iOS Safari accepts it.
  setTimeout(() => $('pluInput').focus(), 0);
}

function closePluModal() {
  const m = $('pluPrompt');
  m.style.display = 'none';
  m.setAttribute('aria-hidden', 'true');
  $('pluInput').value = '';
  resetPluEntry();
  pluError('');
}

// Drop the held weight and put the station back in its resting state.
function clearPendingWeight() {
  state.pendingWeight = null;
  closePluModal();
  renderHeldWeight();
}

function discardHeldWeight() {
  clearPendingWeight();
  flash('Weight discarded — clear the platform before weighing again.', 'info');
  refocus();
}
$('heldDiscard').addEventListener('click', discardHeldWeight);
$('heldEnter').addEventListener('click', () => {
  if (state.pendingWeight !== null) openPluModal(state.pendingWeight, false);
});

async function submitPlu() {
  if (state.pendingWeight === null) { closePluModal(); refocus(); return; }
  const raw = $('pluInput').value.trim();
  if (!raw) {
    pluError('Scan or type the PLU for the item on the scale.');
    $('pluInput').focus();
    return;
  }
  // The scale sending its reading a second time would otherwise be typed in
  // here and treated as a PLU. Re-weighing the item takes the newer value.
  // Checked before the name branch: "1.120lb" has letters in it too.
  if (isScaleTransmission(raw)) {
    $('pluInput').value = '';
    resetPluEntry();
    const again = parseScaleWeight(raw);
    if (again !== null && again > 0 && !isScaleEcho(again)) {
      state.pendingWeight = again;
      state.lastScaleLbs  = again;
      state.lastScaleAt   = Date.now();
      renderHeldWeight();
      $('pluWeight').textContent = fmtLbs(again);
      pluNote('Reading updated — this is the weight that will be recorded.');
    }
    $('pluInput').focus();
    return;
  }
  // A name, not a code — resolve it through the type-ahead. The text stays in
  // the field so a query that matched several items can be narrowed.
  if (isNameQuery(raw)) {
    await tryAcceptPluName(raw);
    return;
  }
  $('pluInput').value = '';
  hidePluMatches();
  await handleScan(raw);   // consumes state.pendingWeight
  refocus();
}

$('pluInput').addEventListener('keydown', (e) => {
  // Enter and Tab both terminate a scan, same as the main barcode field.
  if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); submitPlu(); return; }
  // ↑/↓ choose which name match Enter will take, as in the scan box.
  if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && pluMatches.length) {
    e.preventDefault();
    pluSel = moveMatchSel(pluBox, pluSel, pluMatches.length,
                          e.key === 'ArrowDown' ? 1 : -1);
    return;
  }
  if (e.key === 'Escape') {
    e.preventDefault();
    $('pluInput').value = '';
    resetPluEntry();
    pluError('');
  }
});
$('pluSubmit').addEventListener('click', submitPlu);
$('pluCancel').addEventListener('click', discardHeldWeight);
// Backdrop click does not dismiss: a held weight is only released by recording
// an item or by pressing Discard Weight.
$('pluPrompt').addEventListener('click', (e) => {
  if (e.target === $('pluPrompt')) {
    e.stopPropagation();
    $('pluInput').focus();
  }
});

// ── PLU window: add-by-name type-ahead ───────────────────────────────────
// The same affordance the scan box has, scoped to produce sold by the pound:
// a weight is already held here, so an item counted by the each can never be
// the right answer, and a cached UPC never carries a PLU. Picking a match puts
// its code in the field and records it exactly as a scanned code would.
let pluMatches = [];       // matches currently rendered in the list
let pluTotal = 0;          // total distinct names matched (may exceed list)
let pluShownQ = null;      // query the rendered list answers
let pluSel = 0;            // index of the row Enter will take
let pluSearchTimer = null;
let pluSearchSeq = 0;      // discard out-of-order responses
const pluBox   = $('pluMatches');
const pluInput = $('pluInput');

function hidePluMatches() {
  pluBox.style.display = 'none';
  pluBox.innerHTML = '';
  pluMatches = [];
  pluTotal = 0;
  pluShownQ = null;
  pluSel = 0;
}

// Back to a bare numeric field: no list, digit styling, keypad keyboard.
function resetPluEntry() {
  hidePluMatches();
  pluInput.classList.remove('wt-text');
  pluInput.setAttribute('inputmode', 'numeric');
  $('pluNameMode').style.display = '';
}

// Touch stations only: the numeric keypad has no letters, so the field has to
// be switched before a name can be typed at all. A hardware keyboard ignores
// inputmode, so operators there can just start typing and never press this.
$('pluNameMode').addEventListener('click', () => {
  pluInput.setAttribute('inputmode', 'text');
  $('pluNameMode').style.display = 'none';
  pluInput.blur();          // force the on-screen keyboard to re-open as text
  setTimeout(() => pluInput.focus(), 0);
});

pluInput.addEventListener('input', () => {
  const v = pluInput.value.trim();
  clearTimeout(pluSearchTimer);
  // A scale reading is typed in one character at a time and ends in letters —
  // without this, "1.120lb" would look like a name to both the search and the
  // styling on its way past.
  if (isScaleTyping(v)) { pluInput.classList.remove('wt-text'); hidePluMatches(); return; }
  pluInput.classList.toggle('wt-text', isNameQuery(v));
  if (!isNameQuery(v) || v.length < 2) { hidePluMatches(); return; }
  pluSearchTimer = setTimeout(async () => {
    const seq = ++pluSearchSeq;
    const r = await postJson('../api_scan.php', {action:'search', q: v, scope:'weighed'});
    if (seq !== pluSearchSeq) return;                    // superseded
    if (!isNameQuery(pluInput.value.trim())) return;     // cleared/scanned meanwhile
    if (!r.ok) {
      // A server error must not read as "no such item" — say which it is.
      pluMatches = [];
      pluTotal = 0;
      pluShownQ = null;
      pluBox.innerHTML = '<div class="nm-hint">⚠ Name search unavailable: '
        + escape(r.error || 'server error') + '</div>';
      pluBox.style.display = 'block';
      return;
    }
    pluMatches = r.matches || [];
    pluTotal   = r.total || pluMatches.length;
    pluShownQ  = v;
    pluSel     = 0;       // new text, new list: back to the best match
    renderPluMatches();
  }, 200);
});

function renderPluMatches() {
  if (!pluTotal) {
    pluBox.innerHTML = '<div class="nm-hint">No produce sold by the pound matches that name.</div>';
    pluBox.style.display = 'block';
    return;
  }
  const unique = pluTotal === 1;
  pluBox.innerHTML = pluMatches.map((m, i) =>
    `<div class="nm-row${i === pluSel ? ' nm-sel' : ''}" onclick="acceptPluMatch(${i})">
       <div class="nm-name">${escape(m.name)}</div>
       <div class="nm-code">${escape(m.code)}</div>
     </div>`).join('')
    + `<div class="nm-hint">${unique
        ? '↵ Press Enter to record this item with the weight above'
        : '↵ Enter records the large item — ↑↓ to choose another, keep typing, or tap one ('
          + pluTotal + ' matches).'}</div>`;
  pluBox.style.display = 'block';
}

async function acceptPluMatch(i) {
  const m = pluMatches[i];
  if (!m) return;
  hidePluMatches();
  pluInput.classList.remove('wt-text');
  pluInput.value = m.code;   // show the PLU that was chosen, then record it
  await submitPlu();
}

// Enter on a name accepts the selected match — as shown when the list on
// screen answers exactly this text, otherwise the top of a fresh query (see
// tryAcceptName).
async function tryAcceptPluName(q) {
  clearTimeout(pluSearchTimer);
  if (q === pluShownQ && pluMatches.length) { await acceptPluMatch(pluSel); return; }
  const r = await postJson('../api_scan.php', {action:'search', q, scope:'weighed'});
  if (!r.ok) {
    pluError(r.error || 'Name search failed — scan or type the PLU instead.');
    pluInput.focus();
    return;
  }
  pluMatches = r.matches || [];
  pluTotal   = r.total || pluMatches.length;
  if (!pluMatches.length) {
    // Buzzes: the operator is looking at the scale, not the screen. The list is
    // dropped so the same "no matches" line isn't stacked twice.
    hidePluMatches();
    pluError('No produce sold by the pound matches "' + q + '" — scan or type '
           + 'the PLU instead.');
    pluInput.focus();
    return;
  }
  await acceptPluMatch(0);
}

// Every scan comes through here — the barcode field, the camera, the PLU window
// and the add-by-name list — so this is the one place an outage is turned into
// "which item was lost". scanItem() below does the actual work.
async function handleScan(code) {
  if (net.down) { refuseWhileDown(code); return; }
  try {
    await scanItem(code);
  } catch (e) {
    if (!(e instanceof NetError)) throw e;
    // A failed 'record' may have landed before its reply was lost; anything
    // earlier (start, lookup) certainly wrote nothing for this item.
    noteLostItem(code, e.action === 'record' && !e.notSent);
  }
}

async function scanItem(code) {
  // Whatever this turns out to be — another item, a command code, a mis-scan —
  // a count typed after it no longer means the item before it.
  lastAdded = null;
  // Reserved command barcode: 990001 acts as the End Order trigger so the
  // operator can finish an order without touching the screen.
  if (code === '990001') {
    if (state.orderId) {
      clearPendingWeight();   // ending the order abandons any held weight
      $('btnEnd').click();
    } else {
      flash('No open order to end.', 'info');
    }
    return;
  }
  // Reserved command barcode: 990002 is the "+ Assist" button in barcode form,
  // so a helper station can join a teammate's order with the scanner alone.
  // Must stay above startOrderIfNeeded() — a station about to assist is idle,
  // and auto-starting an order of its own would block the join outright.
  if (code === '990002') {
    await joinNextOrderToAssist();
    return;
  }
  // Reserved command barcode: 990003 is the ✕ on the newest row of This Order,
  // in barcode form. A mis-scan is usually noticed with the next package
  // already in hand, and reaching across the counter to tap a small button is
  // the one thing in this flow that makes an operator put the scanner down.
  // Above startOrderIfNeeded() like its siblings: undoing a scan must never be
  // the thing that opens an order.
  if (code === '990003') {
    await removeNewestScan();
    return;
  }
  // First scan of a session auto-creates a new order; no Start button needed.
  if (!(await startOrderIfNeeded())) return;
  // Look up first so we know whether to ask for weight.
  const lk = await postJson('../api_scan.php', {action:'lookup', barcode: code});
  if (!lk.ok) {
    // Recall first, ahead of every other not-found handling. The code resolved
    // perfectly well — the refusal is deliberate — so none of the branches
    // below apply: there is nothing to re-scan, nothing to name, and nothing
    // to wave past, whichever station this is and whatever Ignore Unknown
    // Items is set to. A held weight stays held: the PLU window is still
    // behind this one, and the operator releases it with Discard Weight once
    // the recalled package is out of the cart.
    if (lk.recalled) {
      openRecallModal(code, lk);
      return;
    }
    // With a weight held, a code that is not a packaged UPC was meant as its
    // PLU: keep the weight — the operator only mis-scanned, and re-weighing the
    // item would be busywork. An unknown *packaged* UPC is another item scanned
    // while the weight waits, so it falls through to the usual handling below —
    // unless the PLU window is open, where flash('error') keeps the message
    // inside that window rather than stacking a second one on it.
    if (state.pendingWeight !== null
        && (lk.kind !== 'packaged' || $('pluPrompt').style.display !== 'none')) {
      flash('Nothing found for ' + code + '. Scan the PLU again, or press '
          + 'Discard Weight to start this item over.', 'error');
      return;
    }
    // Packaged UPC that OFF couldn't resolve — prompt the operator for a
    // generic (and optional brand) so the scan can still be recorded and
    // future scans of this UPC hit the cache.
    if (lk.kind === 'packaged') {
      // Settings → Ignore Unknown Items, fallback path. With the switch on
      // the resolver normally answers ok=true and the item records under the
      // placeholder, so getting here means the placeholder row itself couldn't
      // be written — a locked database, a failed insert. Fall back to the old
      // behaviour rather than stopping the line: banner, Unknown last-scan
      // line, cleared field, no scan row — green and swooping up rather than
      // red and buzzing down, because there is still nothing for the operator
      // to fix. Checked ahead of the assist guard: with the item being skipped
      // outright, "must be scanned by primary station" would send a helper on
      // an errand that ends the same way at the other station.
      if (IGNORE_UNKNOWN) {
        flash('No scan required for this item.', 'error',
              { beep: ignoreBeep, style: 'success' });
        showLast('Unknown', code, '');
        return;
      }
      // Naming a UPC writes a pantry-wide lookup row, so it is the owner's
      // call, not a helper's. A helper gets the same treatment as a barcode
      // that doesn't parse: buzz, banner, and an Unknown last-scan line —
      // no modal, so the assisting station can move straight to the next item.
      if (state.role === 'assist') {
        flash('This item must be scanned by primary station', 'error');
        showLast('Unknown', code, '');
        return;
      }
      openNameModal(code, lk);
      return;
    }
    flash(lk.error || 'Unknown barcode: ' + code, 'error');
    showLast('Unknown', code, '');
    return;
  }
  if (lk.kind === 'produce' && lk.needs_weight) {
    // Scale-first: the weight is already in hand, so record both halves now.
    // The scale is zeroed on its own container, so the reading is already net
    // and the configured tare is not subtracted again.
    if (state.pendingWeight !== null) {
      const w = state.pendingWeight;
      // Out of the hold before the save, not after: scanning carries on while
      // this is in flight, and a second produce code arriving mid-save must not
      // be recorded against the same weight.
      state.pendingWeight = null;
      closePluModal();
      renderHeldWeight();
      // Back into the hold when the save did not happen, so that costs a retry
      // rather than a trip back to the scale — unless the scale has captured
      // another item meanwhile, which is then the one being held.
      const restore = () => {
        if (state.pendingWeight !== null) return;
        state.pendingWeight = w;
        renderHeldWeight();
      };
      let rec;
      try {
        rec = await postJson('../api_scan.php', {
          action: 'record', barcode: code, weight_lbs: w,
        });
      } catch (e) {
        // Unlike a refused save, a lost connection leaves it unknown whether
        // this landed, so the weight is released rather than held for a retry
        // that could record the item twice. handleScan() lists it to check.
        if (!(e instanceof NetError) || e.notSent) restore();
        throw e;
      }
      if (!rec.ok) {
        restore();
        flash((rec.error || 'Save failed') + ' — the weight is still held; '
            + 'scan the PLU again to retry.', 'error');
        return;
      }
      afterRecord(rec);
      flash('Recorded ' + w.toFixed(2) + ' lb of ' + lk.generic_name
          + ' — clear the platform for the next item.', 'info');
      return;
    }
    // No weight yet. An item already waiting is replaced: with nothing weighed
    // in between, a second by-the-pound code is the operator correcting the
    // first, and one reading cannot be recorded against both.
    const replaced = state.pendingProduce;
    state.pendingProduce = { barcode: code, generic_name: lk.generic_name };
    state.heldNewest = true;
    state.weightDigits = '';
    state.weightDecimal = null;
    $('weightItem').textContent = lk.generic_name;
    // With a USB scale connected and awake, the weight is on its way: wait on
    // the strip, where scanning other items carries on. Otherwise — a wedge
    // scale, no scale, or one that has gone to sleep — ask in the window,
    // because typing may be the only way this station can answer.
    if (hid.device && !hid.idleWarned) {
      renderWaitingProduce();
      alertBeep();
      if (replaced && replaced.barcode !== code) {
        flash('Now waiting for the scale: ' + lk.generic_name + ' — '
            + replaced.generic_name + ' was dropped.', 'info');
      }
    } else {
      openWeightModal();
    }
    return;
  }
  // Packaged or count-based produce: record immediately. A held weight is left
  // exactly as it is — this is another item scanned while the produce on the
  // scale waits for its PLU, and the weight goes on waiting on its strip until
  // a by-the-pound code arrives or Discard Weight is pressed.
  const rec = await postJson('../api_scan.php', {action:'record', barcode: code});
  afterRecord(rec);
  // Recorded, but under the placeholder name: Ignore Unknown Items is on and
  // nothing could name this barcode. Say so plainly — the item IS on the order
  // and IS counted, which is the whole difference from the old "no scan
  // required" — and say it in green with no beep at all. Nothing is owed here:
  // the volunteer bags it and scans the next one, and the naming happens later
  // with the switch off.
  if (rec.ok && rec.item && rec.item.unidentified) {
    flash('Recorded as Unidentified — this barcode has no name yet.', 'info',
          { style: 'success' });
  }
}

// ── Weight entry: adding-machine (manual) OR decimal pounds (scale) ──────
// Two entry paths share this field:
//
//  1. Adding-machine (manual keypad): digits accumulate in state.weightDigits.
//       1st digit  → whole pounds
//       2nd-3rd    → ounces (00-99)
//     Backspace pops the rightmost digit. The buffer may grow past 3 so a
//     >3-digit Enter can be detected and rejected (clear, start over).
//
//  2. Decimal pounds (HID scale): a scale placed on the line auto-types the
//     weight as decimal pounds ending in "lb" + Enter, e.g. " 0.054lb" or
//     " 1.120lb". The '.' switches us into decimal mode: state.weightDecimal
//     holds the raw pounds string, parsed as a float on submit. The leading
//     space and the trailing "lb" letters are ignored keystrokes.
const WEIGHT_VALID_DIGITS = 3;  // 1 lb digit + 2 oz digits
const WEIGHT_BUFFER_LIMIT = 10; // hard cap to prevent runaway typing

function renderWeight() {
  const el = $('weightInput');
  // Decimal / scale mode: show the raw pounds value with an "lb" suffix.
  if (state.weightDecimal !== null) {
    el.classList.remove('wt-overflow');
    el.value = state.weightDecimal ? state.weightDecimal + ' lb' : '';
    return;
  }
  const d = state.weightDigits;
  if (!d) {
    el.value = '';
    el.classList.remove('wt-overflow');
    return;
  }
  if (d.length > WEIGHT_VALID_DIGITS) {
    // Show the raw run-on digits so the operator can see the overrun before
    // pressing Enter. Visual warning via the .wt-overflow style.
    el.value = d;
    el.classList.add('wt-overflow');
    return;
  }
  el.classList.remove('wt-overflow');
  const padded = d.padStart(3, '0');
  el.value = padded.slice(0, 1) + ' lb ' + padded.slice(1) + ' oz';
}

// Inline error shown inside the weight modal (a flash() banner would render
// behind the modal's dark overlay). Cleared as soon as fresh input arrives.
function weightError(msg) {
  const e = $('wtError');
  if (!msg) { e.style.display = 'none'; e.textContent = ''; return; }
  e.textContent = msg;
  e.style.display = 'block';
}

function appendWeightDigit(ch) {
  weightError('');
  if (state.weightDecimal !== null) {
    if (state.weightDecimal.length >= WEIGHT_BUFFER_LIMIT) return;
    state.weightDecimal += ch;
    renderWeight();
    return;
  }
  if (state.weightDigits.length >= WEIGHT_BUFFER_LIMIT) return;
  // Don't accumulate leading zeros (so "0" stays empty until a real digit).
  if (state.weightDigits === '' && ch === '0') return;
  state.weightDigits += ch;
  renderWeight();
}

// A '.' (from a scale, or typed manually) starts decimal-pounds mode. Any
// digits already in the adding-machine buffer become the whole-pounds part.
function startWeightDecimal() {
  weightError('');
  if (state.weightDecimal !== null) return;  // already decimal; ignore extra dots
  state.weightDecimal = (state.weightDigits || '0') + '.';
  state.weightDigits = '';
  renderWeight();
}

function popWeightDigit() {
  weightError('');
  if (state.weightDecimal !== null) {
    state.weightDecimal = state.weightDecimal.slice(0, -1);
    if (state.weightDecimal === '') state.weightDecimal = null;
    renderWeight();
    return;
  }
  if (!state.weightDigits.length) return;
  state.weightDigits = state.weightDigits.slice(0, -1);
  renderWeight();
}

$('weightInput').addEventListener('keydown', (e) => {
  // Enter accepts the input. submitWeight() itself clears the field if the
  // buffer is empty or invalid, so a stray scanner burst still can't
  // auto-submit a bad weight.
  if (e.key === 'Enter') { e.preventDefault(); submitWeight(); return; }
  if (e.key === 'Backspace' || e.key === 'Delete') { e.preventDefault(); popWeightDigit(); return; }
  if (e.key === '.') { e.preventDefault(); startWeightDecimal(); return; }
  if (e.key >= '0' && e.key <= '9') { e.preventDefault(); appendWeightDigit(e.key); return; }
  // Ignore everything else — including the scale's leading space and trailing
  // "lb" letters, and any paste shortcut that would bypass the buffer.
  if (e.key.length === 1 && !e.ctrlKey && !e.metaKey) e.preventDefault();
});
// Mobile soft-keyboards fire `input` events without keydown — sync from there
// by re-reading whatever the browser put in the field and rebuilding the buffer.
$('weightInput').addEventListener('input', () => {
  const val = $('weightInput').value;
  if (val.includes('.')) {
    // Decimal / scale-style value: keep the digits and the point.
    state.weightDecimal = (val.match(/[\d.]/g) || []).join('').slice(0, WEIGHT_BUFFER_LIMIT);
    renderWeight();
    return;
  }
  state.weightDecimal = null;
  const digits = (val.match(/\d/g) || []).join('').replace(/^0+/, '');
  state.weightDigits = digits.slice(0, WEIGHT_BUFFER_LIMIT);
  renderWeight();
});

// ── Product-recall modal ────────────────────────────────────────────────
// Raised whenever the resolver refuses a code because its upc_lookup row is
// flagged recalled. Nothing was written — the server declined before the
// insert — so there is no scan to undo here; the only outstanding action is
// physical, and it belongs to the volunteer standing at the cart.
function openRecallModal(code, lk) {
  const name = (lk && lk.generic_name) || 'Recalled item';
  const key  = (lk && lk.store_key) || null;
  $('recallItem').textContent = name;
  // The store key as well as the scanned label when they differ: the recall
  // covers every package of that item, not just the one in hand.
  $('recallMeta').textContent = key ? key + ' · scanned ' + code : code;
  const m = $('recallPrompt');
  m.style.display = 'flex';
  m.setAttribute('aria-hidden', 'false');
  alarmBeep();
  // The last-scan line normally reads as a receipt for what went onto the
  // order, so say plainly that this one did not.
  showLast('⚠ RECALLED — ' + name, code, 'not recorded');
  setTimeout(() => $('recallAck').focus(), 0);
}
function closeRecallModal() {
  const m = $('recallPrompt');
  m.style.display = 'none';
  m.setAttribute('aria-hidden', 'true');
}
$('recallAck').addEventListener('click', () => {
  closeRecallModal();
  // Straight back to the field the scanner types into — unless the PLU window
  // is still up behind this one, in which case refocus() leaves it alone and
  // the held weight is still waiting there.
  barcodeInput.value = '';
  hideNameMatches();
  if ($('pluPrompt').style.display !== 'none') { $('pluInput').focus(); return; }
  refocus();
});
// Backdrop click does not dismiss: acknowledging a recall is deliberate.
$('recallPrompt').addEventListener('click', (e) => {
  if (e.target === $('recallPrompt')) { e.stopPropagation(); $('recallAck').focus(); }
});

// ── Unknown-UPC name-entry modal ────────────────────────────────────────
function openNameModal(barcode, lk) {
  state.pendingUnknownUPC = { barcode };
  const storeKey = (lk && lk.store_key) || null;
  // Scanned before while Ignore Unknown Items was on, so it is already on the
  // shelf and already in the scan history under the placeholder name. The
  // window is the same one — the operator's job is identical, type a generic
  // name — but the eyebrow and the note say which situation this is, because
  // the consequence differs: saving here also renames this barcode's past
  // scans, and "Open Food Facts has no record of this UPC" would be a
  // misleading thing to read while doing it.
  const wasUnidentified = !!(lk && lk.unidentified);
  $('nameEyebrow').textContent = wasUnidentified
    ? '⚠ Unidentified Item'
    : (storeKey ? '⚠ Unknown Store Label' : '⚠ Unknown UPC');
  $('nameUpc').textContent = storeKey ? storeKey + ' · scanned ' + barcode : barcode;
  $('nameStdNote').style.display = (storeKey && !wasUnidentified) ? 'none' : 'block';
  $('nameStoreNote').style.display  = storeKey ? 'block' : 'none';
  if (wasUnidentified) {
    $('nameStdNote').textContent =
      'This barcode was scanned before while Ignore Unknown Items was on, so '
      + 'it was recorded as "Unidentified". Name it now and every past scan of '
      + 'this one barcode is renamed with it — other unidentified items are '
      + 'left alone.';
  } else {
    $('nameStdNote').textContent =
      'Open Food Facts has no record of this UPC. Enter a generic name to add '
      + 'it to the cache so future scans recognize it automatically.';
  }
  if (storeKey) {
    $('nameStoreNote').textContent =
      'This is a store-printed item label. The name is saved against '
      + 'item ' + storeKey + ' only — the last five digits hold the price or '
      + 'weight of this one package and change with every package, so one '
      + 'name covers all of them.';
  }
  $('nameBrand').value = '';
  $('nameGeneric').value = '';
  const m = $('namePrompt');
  m.style.display = 'flex';
  m.setAttribute('aria-hidden', 'false');
  identifyBeep();
  setTimeout(() => $('nameGeneric').focus(), 0);
}
function closeNameModal() {
  state.pendingUnknownUPC = null;
  const m = $('namePrompt');
  m.style.display = 'none';
  m.setAttribute('aria-hidden', 'true');
}
$('nameCancel').addEventListener('click', () => {
  closeNameModal();
  refocus();
});
// Backdrop click does not dismiss — operator must use the buttons.
$('namePrompt').addEventListener('click', (e) => {
  if (e.target === $('namePrompt')) {
    e.stopPropagation();
    $('nameGeneric').focus();
  }
});
// Capitalize the start of every word typed into the two name fields, so
// "bumble bee tuna" is saved as "Bumble Bee Tuna" and matches the Title Case
// the rest of the item names already use. generic_name is a case-sensitive key
// (it is the inventory table's primary key), so a lower-case spelling typed at
// the station would otherwise sit beside the capitalized one as a second item
// with its own count and its own scan history.
//
// Only the FIRST letter of each word is touched; the rest is left exactly as
// typed, so DEL MONTE, V8 and 2% survive being re-cased. A word starts at the
// beginning of the field or after a space, hyphen, slash or opening bracket —
// not after an apostrophe, which would give "Bob'S".
function capitalizeWords(s) {
  return s.replace(/(^[\s\-/([]*|[\s\-/([]+)(\S)/g, (m, sep, ch) => sep + ch.toUpperCase());
}
['nameBrand', 'nameGeneric'].forEach((id) => {
  $(id).addEventListener('input', (e) => {
    const el = e.target;
    const next = capitalizeWords(el.value);
    if (next === el.value) return;
    // Re-casing a letter doesn't change the string's length, so the caret goes
    // back exactly where it was instead of jumping to the end mid-word. The
    // min() is only a guard for the rare character that lengthens when upper-
    // cased.
    const pos = Math.min(el.selectionStart, next.length);
    el.value = next;
    el.setSelectionRange(pos, pos);
  });
});

// Enter in either field. The scanner types a barcode's digits into whichever
// field has focus and ends with Enter, so an operator who keeps scanning while
// the window is up sends exactly that. Real names never hold four digits in a
// row ("V8", "Pack Of 12" stop short), while every PLU (4–5 digits) and
// UPC/store label (8–13) does — so a run of 4+ digits ANYWHERE in the field is
// a scan. Anywhere, not only at the end: an operator who clicked into the
// middle of a name to fix a typo and then scanned gets the digits mid-word.
//
//   Digits found: play the window's triple buzz again — the reminder to stop
//     scanning and name the item — and strip only the digits, so a name
//     already typed around them survives. Never saves.
//   Otherwise, in Generic Name: save, same as Save & Record (which itself
//     refuses an empty name and puts the cursor back here).
//   Otherwise, in Branded Name: the brand is optional and the generic name is
//     required, so move on to Generic Name — or save if it's already filled.
function stripScannedDigits(el) {
  if (!/\d{4,}/.test(el.value)) return false;
  el.value = el.value.replace(/\d{4,}/g, '').replace(/ {2,}/g, ' ');
  const end = el.value.length;
  el.setSelectionRange(end, end);
  return true;
}
['nameBrand', 'nameGeneric'].forEach((id) => {
  $(id).addEventListener('keydown', (e) => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    if (stripScannedDigits(e.target)) {
      identifyBeep();
      return;
    }
    if (id === 'nameBrand' && !$('nameGeneric').value.trim()) {
      $('nameGeneric').focus();
      return;
    }
    $('nameSubmit').click();
  });
});
// Set while a save is on its way to the server. Enter makes a second save
// easy — a held key auto-repeats, a quick double press sends two — and each
// one would record the item again, so later presses are ignored until the
// first answers.
let nameSaving = false;
$('nameSubmit').addEventListener('click', async () => {
  if (!state.pendingUnknownUPC || nameSaving) return;
  // The Enter path strips scanned digits before it gets here; a click on the
  // button doesn't, so do it for both. A scan that landed in a field and was
  // never followed by Enter must not be saved as part of the name.
  const hadGen = stripScannedDigits($('nameGeneric'));
  const hadBrand = stripScannedDigits($('nameBrand'));
  if (hadGen || hadBrand) { identifyBeep(); return; }
  const generic = capitalizeWords($('nameGeneric').value.trim());
  if (!generic) { $('nameGeneric').focus(); return; }
  const brand = capitalizeWords($('nameBrand').value.trim());
  const barcode = state.pendingUnknownUPC.barcode;
  let rec;
  nameSaving = true;
  try {
    rec = await postJson('../api_scan.php', {
      action: 'record',
      barcode: barcode,
      brand_name: brand,
      generic_name: generic,
    });
  } catch (e) {
    if (!(e instanceof NetError)) throw e;
    // Pressed while the line was down: nothing was sent, so leave the window
    // and its typed names up for a Save once the connection is back.
    if (e.notSent) { errorBeep(); return; }
    // May or may not have saved — close rather than invite a second Save.
    closeNameModal();
    noteLostItem(barcode, true);
    return;
  } finally {
    nameSaving = false;
  }
  closeNameModal();
  afterRecord(rec);
  refocus();
});

function openWeightModal() {
  const m = $('weightPrompt');
  m.style.display = 'flex';
  m.setAttribute('aria-hidden', 'false');
  weightError('');
  renderWeight();
  renderWaitingProduce();   // the window has the item now, not the strip
  alertBeep();
  // Defer focus until after the layout settles so iOS Safari accepts it.
  setTimeout(() => $('weightInput').focus(), 0);
}
function closeWeightModal() {
  const m = $('weightPrompt');
  m.style.display = 'none';
  m.setAttribute('aria-hidden', 'true');
}

$('weightSubmit').addEventListener('click', submitWeight);
$('weightCancel').addEventListener('click', cancelWaitingProduce);
$('waitCancel').addEventListener('click', cancelWaitingProduce);
$('waitType').addEventListener('click', () => {
  if (state.pendingProduce) openWeightModal();
});
// Block clicks on the dark backdrop from doing anything — operator must
// explicitly Save or Cancel so the weight prompt cannot be dismissed by
// accident while a produce scan is pending.
$('weightPrompt').addEventListener('click', (e) => {
  if (e.target === $('weightPrompt')) {
    e.stopPropagation();
    $('weightInput').focus();
  }
});

async function submitWeight() {
  if (!state.pendingProduce) return;
  const fromScale = state.weightDecimal !== null;
  let gross;
  if (fromScale) {
    // Decimal pounds straight from the scale (e.g. "1.120" → 1.12 lb).
    gross = parseFloat(state.weightDecimal);
    if (!isFinite(gross) || gross <= 0) {
      weightError('Scale weight must be greater than 0. Re-weigh the item.');
      state.weightDecimal = null;
      renderWeight();
      $('weightInput').focus();
      return;
    }
  } else {
    // Empty buffer OR more than 3 digits → reject and reset so the operator
    // can re-enter. The backend never sees the bad value.
    if (!state.weightDigits || state.weightDigits.length > WEIGHT_VALID_DIGITS) {
      // 4+ digits then Enter is what a scanner sends — every PLU is 4–5
      // digits and every UPC 12 — so it is most likely a barcode scanned
      // while the window waits for a weight: triple chirp, the reminder to
      // stop scanning and weigh.
      if (state.weightDigits) weightScanBeep();
      weightError(state.weightDigits ? 'Too many digits — enter 1 lb digit + 2 oz digits (e.g. 514).'
                                     : 'Enter a weight first.');
      state.weightDigits = '';
      renderWeight();
      $('weightInput').focus();
      return;
    }
    // Convert 1–3 buffer digits into decimal pounds:
    //   buffer "514" → 5 lb 14 oz → 5 + 14/16 = 5.875 lb
    // Inventory keeps storing pure lb so totals stay in a single unit.
    const padded = state.weightDigits.padStart(3, '0');
    const lbs = parseInt(padded.slice(0, 1), 10);
    const oz  = parseInt(padded.slice(1),    10);
    gross = lbs + (oz / 16);
  }
  // A HID scale is zeroed at the hardware, so its reading is already the net
  // produce weight. Only manual (keypad) entries have the configured container
  // tare removed here — subtracting it from a scale reading would double-count.
  const w = fromScale ? gross : gross - TARE_LBS;
  if (!w || w <= 0) {
    weightError('Weight after tare must be greater than 0. Check the Settings tare.');
    $('weightInput').focus();
    return;
  }
  const barcode = state.pendingProduce.barcode;
  let rec;
  try {
    rec = await postJson('../api_scan.php', {
      action: 'record', barcode: barcode, weight_lbs: w,
    });
  } catch (e) {
    if (!(e instanceof NetError)) throw e;
    if (e.notSent) { errorBeep(); return; }   // never sent — Save again once connected
    // Same as the name window: unknown whether it landed, so don't leave Save
    // Weight sitting there to be pressed a second time.
    state.pendingProduce = null;
    state.weightDigits = '';
    state.weightDecimal = null;
    closeWeightModal();
    renderWaitingProduce();
    noteLostItem(barcode, true);
    return;
  }
  state.pendingProduce = null;
  state.weightDigits = '';
  state.weightDecimal = null;
  closeWeightModal();
  renderWaitingProduce();
  afterRecord(rec);
  refocus();
}

function afterRecord(rec) {
  // The item was flagged recalled between this page's lookup and its record —
  // an admin ticking the box mid-order, or a page open since before it was
  // ticked. The server refused the insert either way; raise the same alarm the
  // lookup path does rather than letting it read as an ordinary save failure.
  if (!rec.ok && rec.recalled) {
    openRecallModal(rec.barcode || '', rec);
    return;
  }
  if (!rec.ok) { flash(rec.error || 'Save failed', 'error'); return; }
  // Assist stations confirm each item out loud. A helper is often the one on
  // the far side of the cart with a phone, where the wired scanner's own beep
  // isn't audible and the screen isn't being watched — this says the item
  // landed on the shared order. Owner stations stay as they were: their
  // hardware scanner already beeps for them.
  //
  // Not while the camera is running: it beeps on decode (onCamDecode), so
  // beeping again on the record would double every item.
  if (state.role === 'assist' && state.scanBeep && !state.scanner) scanBeep();
  state.heldNewest = false;   // see removeNewestScan
  const it = rec.item;
  showLast(it.generic_name, it.barcode,
    it.kind === 'produce' ? it.weight_lbs + ' lb' : 'qty ' + it.quantity);
  appendRow(it);
  bumpStats(it, rec.scan_count);
  lastAdded = { barcode: it.barcode, name: it.generic_name, kind: it.kind,
                scanId: it.id, orderId: rec.order_id };
  if (rec.warning) flash('AI mapping skipped: ' + rec.warning + '. Saved as raw name — edit under Lookup Tables.', 'warn');
}

function showLast(name, code, qtyText) {
  $('lastScanWrap').style.display = 'block';
  $('lastScan').textContent = name;
  $('lastScanMeta').textContent = codeLabel(code) + ' · ' + qtyText;
}

// How a code reads on screen. An item added on Lookup Tables with No barcode is
// keyed internally (lookup.php NO_BARCODE_PREFIX); say so instead of showing it.
function codeLabel(code) {
  return String(code || '').indexOf('nobarcode-') === 0 ? 'no barcode' : String(code || '');
}

const tableState = { rows: [], unique: new Set(), totalWeight: 0, count: 0 };
function resetTable() {
  tableState.rows = [];
  tableState.unique = new Set();
  tableState.totalWeight = 0;
  tableState.count = 0;
  $('scanTable').querySelector('tbody').innerHTML = '';
  $('statCount').textContent = '0';
  $('statUnique').textContent = '0';
  $('statWeight').textContent = '0.0';
}
// timeLabel is supplied only when replaying BOOT_SCANS, so a hydrated row keeps
// its original scan time instead of showing the page-load time.
function appendRow(it, timeLabel) {
  const tb = $('scanTable').querySelector('tbody');
  const tr = document.createElement('tr');
  const t = timeLabel || new Date().toLocaleTimeString();
  tr.dataset.scanId = it.id || '';
  // Who scanned it. The cell is always rendered (hidden by CSS on a solo
  // station) so the row shape never varies; `mine` fills the badge in.
  const mine  = it.station ? it.station === MY_STATION : true;
  const label = it.station_label || '';
  const who = label
    ? `<span class="who-badge${mine ? ' who-me' : ''}"
             title="${mine ? 'This station' : 'Other station'}">${escape(label)}</span>`
    : '';
  tr.innerHTML = `<td>${t}</td>
    <td><a href="#" class="prep-link" title="How do I prepare this item?"
           data-name="${escape(it.generic_name)}">${escape(it.generic_name)}</a></td>
    <td>${it.kind}</td>
    <td class="col-who">${who}</td>
    <td class="num">${it.quantity || ''}</td>
    <td class="num">${it.weight_lbs ? Number(it.weight_lbs).toFixed(2) : ''}</td>
    <td>${escape(it.barcode)}</td>
    <td><button type="button" class="btn-x" aria-label="Remove scan"
                onclick="removeScan(this, ${it.id || 0})">✕</button></td>`;
  tb.prepend(tr);
}

async function removeScan(btn, scanId) {
  if (!scanId) return false;
  btn.disabled = true;
  const r = await postJson('../api_scan.php', {action:'delete', scan_id: scanId});
  if (!r.ok) {
    btn.disabled = false;
    flash(r.error || 'Could not remove scan', 'error');
    return false;
  }
  const tr = btn.closest('tr');
  if (tr) tr.remove();
  recomputeOrderStats(r.scan_count);
  refocus();
  return true;
}

// The scanner-only form of that ✕, reached by command barcode 990003. Rows are
// prepended, so the first row in the table is the newest scan — the same row
// the top ✕ sits on, and on a team-scanned order it may be a teammate's, just
// as it is when the button is tapped. The server scopes either delete to the
// open order.
async function removeNewestScan() {
  if (!state.orderId) { flash('No open order — nothing to remove.', 'info'); return; }
  // "Undo" takes back the newest thing. A weight held since the last item was
  // recorded is that thing: nothing has been written for it yet, so it is
  // released — the same as Discard Weight — and the previous item stays on the
  // order. Once something has been recorded after the weight was held, the
  // newest thing is that scan, and the weight goes on waiting.
  if (state.pendingWeight !== null && state.heldNewest) {
    discardHeldWeight();
    return;
  }
  // Likewise an item still waiting for the scale: it is the newest thing and
  // nothing has been written for it.
  if (state.pendingProduce && state.heldNewest) {
    cancelWaitingProduce();
    return;
  }
  const row = $('scanTable').querySelector('tbody tr');
  if (!row) { flash('Nothing scanned yet on this order.', 'info'); return; }
  const scanId = Number(row.dataset.scanId || 0);
  // A row with no id was never persisted, so there is nothing for the server to
  // delete and the ✕ on it is dead too. Say so rather than failing silently.
  if (!scanId) { flash('That row cannot be removed — reload the page.', 'error'); return; }
  const name = row.children[1].textContent;
  const btn  = row.querySelector('.btn-x');
  if (!btn || !(await removeScan(btn, scanId))) return;
  // The operator is looking at the cart, not the screen: say what left the
  // order out loud, and correct the last-scan line, which still reads as a
  // receipt for the item just removed.
  removeBeep();
  flash('Removed ' + name + ' from this order.', 'info');
  showLast(name, row.children[6].textContent, 'removed');
}

// Recompute the visible "This Order" stats from whatever rows remain.
// Cheap because the table is per-order, not historical.
function recomputeOrderStats(scanCount) {
  const rows = document.querySelectorAll('#scanTable tbody tr');
  const unique = new Set();
  let totalWeight = 0;
  // Cell indices: 0 Time, 1 Generic, 2 Kind, 3 Who, 4 Qty, 5 Lbs, 6 Barcode.
  // The Who cell is always present in the DOM (CSS hides it on a solo
  // station), so these indices hold in both modes.
  rows.forEach(tr => {
    const cells = tr.children;
    unique.add(cells[1].textContent);
    if (cells[2].textContent === 'produce') {
      const lbs = parseFloat(cells[5].textContent);
      if (lbs) totalWeight += lbs;
    }
  });
  $('statCount').textContent  = scanCount;
  $('statUnique').textContent = unique.size;
  $('statWeight').textContent = totalWeight.toFixed(1);
  // Resync the running totals so subsequent scans append correctly.
  tableState.unique      = unique;
  tableState.totalWeight = totalWeight;
}
function bumpStats(it, scanCount) {
  tableState.unique.add(it.generic_name);
  if (it.kind === 'produce' && it.weight_lbs) tableState.totalWeight += Number(it.weight_lbs);
  $('statCount').textContent = scanCount;
  $('statUnique').textContent = tableState.unique.size;
  $('statWeight').textContent = tableState.totalWeight.toFixed(1);
}
function escape(s) { return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
// opts lets a caller keep the 'error' handling — the cleared barcode field and
// the routing into the PLU window — while replacing the parts that say
// something went wrong: opts.beep swaps the buzz, opts.style swaps the banner
// color. For a message that is informational rather than a fault. opts.ms
// keeps the banner up longer than the usual 4s, for a message that has to
// survive the operator looking away (the connection-restored notice).
function flash(msg, kind, opts) {
  opts = opts || {};
  // With the PLU window up, a banner would render behind its dark overlay.
  // Errors go inside that window instead, where the operator is looking, and
  // the held weight survives so a mis-scan doesn't cost a re-weigh.
  if (kind === 'error' && $('pluPrompt').style.display !== 'none') {
    pluError(msg);   // buzzes on its own
    $('pluInput').value = '';
    hidePluMatches();
    $('pluInput').focus();
    return;
  }
  // Every error banner also buzzes and empties the barcode field. An operator
  // who misses the banner otherwise keeps scanning into the leftover text —
  // each burst appends to it, so every following scan is rejected too.
  if (kind === 'error') {
    (opts.beep || errorBeep)();
    barcodeInput.value = '';
    hideNameMatches();
  }
  const b = document.createElement('div');
  b.className = 'banner ' + (opts.style || kind || 'info');
  b.textContent = msg;
  $('scanCard').prepend(b);
  setTimeout(() => b.remove(), opts.ms || 4000);
}

// ── Team scanning: assist another station, and stay in sync with it ─────────
// Every station polls api_order.php `sync`. Idle stations poll so the Assist
// card appears the moment a teammate starts an order; teamed stations poll to
// pick up each other's scans and removals. The payload is the whole scan list
// rather than a delta, because a delta can't express "the other station
// deleted row 41" — and an order is only ever a few dozen rows.

const SYNC_MS = 2500;
let lastFingerprint = null;

// Point the order bar at whatever role the server just reported.
function applyRole(role, orderId, startedAt, assistCount) {
  state.role        = role;
  state.assistCount = assistCount || 0;
  const owner  = role === 'owner';
  const assist = role === 'assist';
  // Idle *and* in assist mode: between orders. Keeps Leave Assist (the only
  // way out) and never offers End / Cancel, which would belong to an order
  // this station doesn't have.
  const waiting = !owner && !assist && state.assistMode;

  $('orderBarEyebrow').textContent =
    assist ? 'Assisting Order' : (waiting ? 'Assist Mode' : 'Current Order');
  $('ownerControls').style.display  = (assist || waiting) ? 'none' : 'flex';
  $('assistControls').style.display = (assist || waiting) ? 'flex' : 'none';
  $('btnEnd').disabled    = !owner;
  $('btnCancel').disabled = !owner;
  $('btnRecipe').disabled = !(owner || assist);

  $('orderNumLabel').textContent =
    orderId ? '#' + orderId : (waiting ? '— waiting —' : '— not started —');
  if (orderId) {
    $('orderStartLabel').textContent =
      'Started ' + startedAt + (assist ? ' on another station' : '');
  }

  // The team pill and the Who column both mean "more than one station is on
  // this order", so they light up together.
  const teamed = (owner && state.assistCount > 0) || assist;
  $('teamPill').style.display = (owner && state.assistCount > 0) ? '' : 'none';
  $('teamPillCount').textContent = state.assistCount;
  $('thisOrderCard').classList.toggle('team-on', teamed);
}

// Replace the scan table with the server's list. Full replacement (rather than
// diffing) keeps deletions on the other station correct for free; the table
// holds no editable state worth preserving. Scroll position is restored around
// it — the pane is height-capped and scrolls internally, so a long order would
// otherwise jump to the top every time the teammate scanned.
function redrawScans(scans, scanCount) {
  const wrap = $('scanTableWrap');
  const top  = wrap.scrollTop;
  resetTable();
  scans.forEach(s => appendRow(s, s.time_label));
  recomputeOrderStats(scanCount);
  wrap.scrollTop = Math.min(top, Math.max(0, wrap.scrollHeight - wrap.clientHeight));
}

function renderAssistable(list) {
  const card = $('assistCard');
  if (!list || !list.length) { card.style.display = 'none'; return; }
  $('assistAdminNote').style.display = state.canClose ? '' : 'none';
  $('assistList').innerHTML = list.map(a => `
    <div class="assist-row">
      <div>
        <div class="assist-order">Order #${a.id}</div>
        <div class="assist-meta">started ${escape(a.time_label)}
          · ${a.scan_count} item${a.scan_count === 1 ? '' : 's'}${
            a.assist_count > 0 ? ' · ' + a.assist_count + ' assisting' : ''}</div>
      </div>
      <div class="assist-actions">
        <button type="button" class="btn btn-secondary btn-assist"
                data-order-id="${a.id}">+ Assist</button>${state.canClose ? `
        <button type="button" class="btn btn-primary btn-sm btn-remote-end"
                data-order-id="${a.id}" data-scan-count="${a.scan_count}"
                title="Close order #${a.id} from here and deduct its items from inventory.">■ End</button>
        <button type="button" class="btn btn-danger btn-sm btn-remote-cancel"
                data-order-id="${a.id}" data-scan-count="${a.scan_count}"
                title="Discard order #${a.id} and everything scanned into it.">✕ Cancel</button>` : ''}
      </div>
    </div>`).join('');
  card.style.display = '';
}

// Apply a sync/assist_join/assist_leave payload to the whole page.
function applySync(d) {
  lastFingerprint = d.fingerprint;
  // The server is the authority on the mode, and applyRole() reads it, so it
  // has to land before anything repaints.
  state.assistMode = !!d.assist_mode;
  // Signing in (or out) in another tab changes what the card may offer, and the
  // idle fingerprint carries the flag so a poll actually reaches this line.
  if (typeof d.can_close === 'boolean') state.canClose = d.can_close;
  // Same for the switch: a reload, or the page in another tab, finds it where
  // the operator left it rather than where this copy of the page last drew it.
  if (typeof d.scan_beep === 'boolean') {
    state.scanBeep = d.scan_beep;
    $('beepSwitch').checked = d.scan_beep;
  }
  if (d.role === 'idle') {
    // Falling out of an order we were assisting means the owner ended or
    // cancelled it — say so, since nothing on this station caused it. In assist
    // mode the station isn't done, only between households: the server joins
    // the next order on a later poll (or the next scan does it).
    if (state.role === 'assist' && state.orderId) {
      flash(state.assistMode
        ? 'Order #' + state.orderId + ' closed — waiting for the next order to assist'
        : 'Order #' + state.orderId + ' was closed by the other station', 'info');
    }
    state.orderId = null;
    applyRole('idle', null, null, 0);
    $('orderStartLabel').textContent = state.assistMode
      ? 'Waiting for the next order to assist'
      : 'Scan an item to begin a new order';
    resetTable();
    renderAssistable(d.assistable);
    return;
  }
  $('assistCard').style.display = 'none';
  state.orderId = d.order.id;
  applyRole(d.role, d.order.id, d.order.started_at, d.assist_count);
  redrawScans(d.scans, d.scan_count);
}

let syncBusy = false;   // a slow poll must not have the next one stacked on it

async function syncTick() {
  // While the line is stopped the recovery probe does the polling.
  if (net.down || syncBusy) return;
  // Never redraw under an open modal or a request that owns the table.
  if (inFlight > 0 || modalOpen()) return;
  // A held scale weight, or an item waiting for the scale, does not stop the
  // poll: each sits on its own strip, a redraw does not touch it, and it can
  // wait through many scans, which a team station has to keep seeing. (The
  // weight window, when open, is covered by modalOpen() above.)
  let d;
  syncBusy = true;
  try {
    d = await postJson('../api_order.php', {action:'sync'}, {escalate: false});
    net.syncFails = 0;
  } catch (e) {
    // This poll is how an idle station notices an outage before anyone scans
    // into it. One failure is a blip and the next tick retries; two in a row
    // (5–15s) stops the line. A refusal is never a blip.
    if (e instanceof NetError && (e.kind === 'refused' || ++net.syncFails >= 2)) {
      connectionLost(e);
    }
    return;
  } finally {
    syncBusy = false;
  }
  if (!d || !d.ok) return;
  // Re-check the guards: they may have changed during the round trip.
  if (inFlight > 0 || modalOpen()) return;
  if (d.fingerprint === lastFingerprint) return;
  applySync(d);
}
setInterval(syncTick, SYNC_MS);

// Close an order this station doesn't own — the escape hatch for an order
// whose station has gone away. Confirmed rather than immediate: this reaches
// across the room into someone else's order, and Cancel throws away scans that
// are not this station's to throw away.
async function remoteClose(btn, cancel) {
  const id    = Number(btn.dataset.orderId);
  const items = Number(btn.dataset.scanCount || 0);
  const what  = items + ' item' + (items === 1 ? '' : 's');
  const msg = cancel
    ? 'Cancel order #' + id + ' on the other station? The ' + what
      + ' scanned into it will be discarded, and this cannot be undone.'
    : 'End order #' + id + ' on the other station? Its ' + what
      + ' will be deducted from inventory, exactly as if that station had'
      + ' pressed End Order itself.';
  if (!window.confirm(msg)) { refocus(); return; }
  btn.disabled = true;
  const r = await postJson('../api_order.php',
    {action: cancel ? 'remote_cancel' : 'remote_end', order_id: id});
  if (!r.ok) {
    btn.disabled = false;
    // Usually the owner came back and closed it during the 2.5s the card was
    // stale. Clear the fingerprint so the next tick redraws from fresh state.
    lastFingerprint = null;
    flash(r.error || 'Could not close that order', 'error');
    return;
  }
  applySync(r);
  flash(cancel
    ? 'Order #' + id + ' cancelled — its scans were discarded'
    : 'Order #' + id + ' ended — its items were deducted from inventory', 'info');
  refocus();
}

// Delegated so it survives renderAssistable() replacing the list.
$('assistCard').addEventListener('click', async (e) => {
  const endBtn = e.target.closest('.btn-remote-end');
  if (endBtn) return await remoteClose(endBtn, false);
  const cancelBtn = e.target.closest('.btn-remote-cancel');
  if (cancelBtn) return await remoteClose(cancelBtn, true);
  const btn = e.target.closest('.btn-assist');
  if (!btn) return;
  btn.disabled = true;
  const r = await postJson('../api_order.php',
    {action:'assist_join', order_id: Number(btn.dataset.orderId)});
  if (!r.ok) {
    btn.disabled = false;
    // Usually "already closed" — the picker was drawn up to 2.5s ago. Clear
    // the fingerprint so the next tick redraws the card from fresh state.
    lastFingerprint = null;
    flash(r.error || 'Could not join that order', 'error');
    return;
  }
  applySync(r);
  refocus();
});

// Join an order with the server picking which (see api_order.php
// 'assist_auto'), and report what it decided — the operator is looking at the
// scanner, not the Assist card. Used by command barcode 990002 and, in assist
// mode, by the first scan of the next order. Returns whether this station came
// out of it attached to an order.
//
// opts.forItem: called because an item was scanned or weighed (assist mode,
// between orders), not by the 990002 command code. A refusal then means a real
// package was dropped on the floor, so it gets warnBeep() and says so plainly.
async function joinNextOrderToAssist(opts) {
  const forItem = !!(opts && opts.forItem);
  const r = await postJson('../api_order.php', {action: 'assist_auto'});
  if (!r.ok) {
    // Either no other station has an order open yet (usually: it hasn't
    // scanned its first item), several are, or the one candidate closed
    // between the last poll and the scan. Clear the fingerprint so the next
    // tick redraws the card from fresh state either way.
    lastFingerprint = null;
    const msg = r.error || 'Could not join an order';
    if (forItem) {
      flash('Item NOT recorded — ' + msg, 'error', { beep: warnBeep, ms: 7000 });
    } else {
      flash(msg, 'error');
    }
    return false;
  }
  applySync(r);
  // The same rising chirp that asks for a weight: nothing is wrong, but the
  // order bar just changed under the operator and is worth a glance.
  alertBeep();
  flash((r.already ? 'Already assisting order #' : 'Now assisting order #') + r.order.id, 'info');
  refocus();
  return true;
}

// The beep switch. Saved per station, so it outlives this order, this assist
// and this browser session. The checkbox is already in its new position when
// this fires, so a refused save has to put it back — a switch that lies about
// what the station will do is worse than no switch.
$('beepSwitch').addEventListener('change', async (e) => {
  const on = e.target.checked;
  let r = null;
  try {
    r = await postJson('../api_order.php', {action:'scan_beep', on: on});
  } catch (err) {
    e.target.checked = !on;   // the connection window already says why
    return;
  }
  if (!r || !r.ok) {
    e.target.checked = !on;
    flash('Could not save the beep setting', 'error');
    return;
  }
  state.scanBeep = on;
  flash(on ? 'This station will beep on each item you scan'
           : 'This station will stay quiet as you scan', 'info');
  refocus();
});

// The one way out of assist mode: it ends both the current assist (if any) and
// the standing offer to pick up the next order.
$('btnLeaveAssist').addEventListener('click', async () => {
  const r = await postJson('../api_order.php', {action:'assist_leave'});
  if (!r.ok) { flash(r.error || 'Could not leave assist', 'error'); return; }
  // Leaving is this station's own doing, so skip applySync's "closed by the
  // other station" notice by dropping the assist role first.
  state.role = 'idle';
  applySync(r);
  flash('Left assist — this station is idle', 'info');
  refocus();
});

// ── Hydrate the open order's existing scans (page refresh mid-order) ────────
// MUST stay at the very bottom. recomputeOrderStats() writes to `tableState`,
// which is a `const` declared above — running this any earlier hits it in the
// temporal dead zone and throws, which would silently abort every
// addEventListener call below the throw (End/Cancel/Recipe, the barcode field,
// the modal buttons). Only the ✕ button would still work, since it is the
// page's one inline onclick.
if (BOOT_SCANS.length) {
  // Ascending id order + prepend = newest on top, matching live scanning.
  BOOT_SCANS.forEach(s => appendRow(s, s.time_label));
  recomputeOrderStats(BOOT_SCANS.length);
}
// Show the Who column from the first paint when this order is already teamed,
// rather than waiting up to SYNC_MS for the first poll to switch it on.
if (state.role === 'assist' || (state.role === 'owner' && state.assistCount > 0)) {
  $('thisOrderCard').classList.add('team-on');
}
</script>
<?php renderFoot(); ?>
