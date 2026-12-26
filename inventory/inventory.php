<?php
// Manual inventory count entry. Lists every generic_name we've ever seen
// (from upc_lookup, produce_lookup, and prior scans) and lets the user
// enter a current count. Save writes to the `inventory` table.
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../delivery/db.php'; // addDeliverableItemsToOrderForm()
requireLogin();
$db = getDB();

// Build the master list of generic names FIRST so the POST handler can
// upsert the Deliverable flag for every row on the form, including rows
// that don't have an inventory record yet (no current count entered).
$names = [];
$kinds = [];
foreach ($db->query("SELECT DISTINCT generic_name FROM upc_lookup") as $r) {
    $names[$r['generic_name']] = 'each';
    $kinds[$r['generic_name']] = 'packaged';
}
foreach ($db->query("SELECT DISTINCT generic_name, unit FROM produce_lookup") as $r) {
    $names[$r['generic_name']] = $r['unit'];
    $kinds[$r['generic_name']] = 'produce';
}
foreach ($db->query("SELECT DISTINCT generic_name, kind FROM scans") as $r) {
    if (!isset($names[$r['generic_name']])) {
        $names[$r['generic_name']] = ($r['kind'] === 'produce') ? 'lb' : 'each';
    }
    if (!isset($kinds[$r['generic_name']])) {
        $kinds[$r['generic_name']] = $r['kind'];
    }
}
ksort($names, SORT_NATURAL | SORT_FLAG_CASE);

// Items listed in the Order Report's "Reorder Alerts" card — every row of the
// alerts table, on or off, exactly as that card shows them. Drives the
// "Reorder Alerts Only" filter and the Remove Reorder Alerts Stock button.
$alertNames = [];
foreach ($db->query("SELECT DISTINCT generic_name FROM alerts") as $r) {
    $alertNames[$r['generic_name']] = true;
}

$saved = false;
$addedToOrderForm = [];      // names newly listed in Admin -> Manage Items by this save
$orderFormAddFailed = false;
$produceCleared = false;
$alertsCleared = false;
// Purchased rows saved with an Order Unit but no Avg Wt to convert by
// (see the save loop).
$needsWeight = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'remove_produce') {
        // Zero out the current count for every produce item (any generic_name
        // present in produce_lookup). Only touches inventory rows that already
        // exist; never-counted produce is already effectively zero.
        $clr = $db->prepare(
            "UPDATE inventory SET count = 0, updated_at = ?
             WHERE generic_name IN (SELECT generic_name FROM produce_lookup)"
        );
        $clr->execute([now()]);
        $produceCleared = true;
    } elseif (($_POST['action'] ?? '') === 'remove_alerts') {
        // Same as Remove Produce Stock, but for every item listed in the Order
        // Report's Reorder Alerts card. Never-counted items are already zero.
        $clr = $db->prepare(
            "UPDATE inventory SET count = 0, updated_at = ?
             WHERE generic_name IN (SELECT generic_name FROM alerts)"
        );
        $clr->execute([now()]);
        $alertsCleared = true;
    } else {
        // Normalize the submission into one $rows list. Primary path: a single
        // JSON blob serialized by JS at submit time. This exists because PHP's
        // max_input_vars (1000 on typical shared hosting) silently DROPS every
        // POST variable past the first 1000 — with 350+ items × 3-4 fields per
        // row, every item alphabetically past the cutoff was never saved at
        // all. One JSON field sidesteps the limit entirely.
        $rows = [];
        $json = (string)($_POST['rows_json'] ?? '');
        if ($json !== '') {
            foreach ((array)json_decode($json, true) as $r) {
                if (!is_array($r) || !isset($r['name'])) continue;
                $rows[] = [
                    'name'  => (string)$r['name'],
                    // Absent when the count wasn't edited on the page (see the
                    // submit script): '' leaves the stored count alone.
                    'count' => (string)($r['count'] ?? ''),
                    'unit'  => (string)($r['unit'] ?? ''),
                    // null = field absent (never true on the JS path, which
                    // always sends the case value, possibly '').
                    'case'  => array_key_exists('case', $r) ? (string)$r['case'] : null,
                    'ounit' => array_key_exists('ounit', $r) ? (string)$r['ounit'] : null,
                    'lbea'  => array_key_exists('lbea', $r)  ? (string)$r['lbea']  : null,
                    'alt'   => array_key_exists('alt', $r)   ? (string)$r['alt']   : null,
                    'crt'   => array_key_exists('crt', $r)   ? (string)$r['crt']   : null,
                    'del'   => !empty($r['del']),
                ];
            }
        } else {
            // No-JS fallback: per-field arrays keyed by numeric row index with
            // the generic name as a hidden field *value* (values round-trip
            // intact even for names with brackets or odd characters). Still
            // subject to max_input_vars truncation on very large item lists.
            $postNames  = $_POST['name']       ?? [];
            $counts     = $_POST['count']      ?? [];
            $units      = $_POST['unit']       ?? [];
            $caseCounts = $_POST['case_count'] ?? [];
            $orderUnits = $_POST['order_unit']  ?? [];
            $lbPerEachs = $_POST['lb_per_each'] ?? [];
            $altCases   = $_POST['alt_case']    ?? [];
            $cratesPer  = $_POST['crates_per_case'] ?? [];
            // Deliverable: unchecked boxes don't submit at all, so default
            // every submitted row to 0 and flip the ones the browser DID send.
            $deliverablePost = $_POST['deliverable'] ?? [];
            foreach ($postNames as $i => $name) {
                $rows[] = [
                    'name'  => (string)$name,
                    'count' => (string)($counts[$i] ?? ''),
                    'unit'  => (string)($units[$i] ?? ''),
                    'case'  => array_key_exists($i, $caseCounts) ? (string)$caseCounts[$i] : null,
                    'ounit' => array_key_exists($i, $orderUnits) ? (string)$orderUnits[$i] : null,
                    'lbea'  => array_key_exists($i, $lbPerEachs) ? (string)$lbPerEachs[$i] : null,
                    'alt'   => array_key_exists($i, $altCases)   ? (string)$altCases[$i]   : null,
                    'crt'   => array_key_exists($i, $cratesPer)  ? (string)$cratesPer[$i]  : null,
                    'del'   => isset($deliverablePost[$i]),
                ];
            }
        }
        $upd = $db->prepare(
            "INSERT INTO inventory (generic_name, count, unit, updated_at)
             VALUES (?, ?, ?, ?)
             ON CONFLICT(generic_name) DO UPDATE SET
               count = excluded.count, unit = excluded.unit, updated_at = excluded.updated_at"
        );
        // A changed unit on a row whose count wasn't edited.
        $updUnit = $db->prepare(
            "UPDATE inventory SET unit = ?, updated_at = ? WHERE generic_name = ? AND unit <> ?"
        );
        // Separate upsert for deliverable so it can be persisted independently
        // of count (rows with no current count still need the flag stored).
        $updDel = $db->prepare(
            "INSERT INTO inventory (generic_name, count, unit, updated_at, deliverable)
             VALUES (?, 0, ?, ?, ?)
             ON CONFLICT(generic_name) DO UPDATE SET deliverable = excluded.deliverable"
        );
        // The five ordering fields, also independent of count and written
        // together because they only mean anything as a set: Count/Case is a
        // number of Order Units, Order Unit is only honoured when Avg Wt
        // supplies the conversion, Alt Case renames the case the other three
        // add up to, and Cu Ft/Case says how much floor that same case takes.
        // 0 / '' = "not set", which the Order Report renders as "—" in its Case
        // Request column, treats as "order in the stock unit", reads as the
        // plain word "case(s)", and leaves out of the capacity total.
        $updOrder = $db->prepare(
            "INSERT INTO inventory (generic_name, count, unit, updated_at, count_per_case, order_unit, lb_per_each, alt_case, crates_per_case)
             VALUES (?, 0, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(generic_name) DO UPDATE SET
               count_per_case  = excluded.count_per_case,
               order_unit      = excluded.order_unit,
               lb_per_each     = excluded.lb_per_each,
               alt_case        = excluded.alt_case,
               crates_per_case = excluded.crates_per_case"
        );
        // Deliverable as stored before this save, so a box newly ticked (a row
        // stored as 0, or a name with no inventory row yet) can be told apart
        // from one that was already on.
        $wasDeliverable = [];
        foreach ($db->query("SELECT generic_name, deliverable FROM inventory") as $c) {
            $wasDeliverable[$c['generic_name']] = (int)$c['deliverable'];
        }
        $newlyDeliverable = [];
        // Current ordering fields, so a submission that omits one of the five
        // (a truncated or hand-rolled POST) preserves it instead of zeroing it.
        // (restocked_purchased comes along for the Avg Wt warning, which only
        // concerns items the pantry actually buys — see the flag below.)
        $curOrder = [];
        foreach ($db->query("SELECT generic_name, count_per_case, order_unit, lb_per_each, alt_case, crates_per_case, restocked_purchased FROM inventory") as $c) {
            $curOrder[$c['generic_name']] = $c;
        }
        // The unit also lives in produce_lookup, so keep it in sync — otherwise
        // changing a produce item's unit here (e.g. lb -> each) leaves the
        // lookup table stale. The UPDATE is a harmless no-op for non-produce names.
        $updProduce = $db->prepare("UPDATE produce_lookup SET unit = ? WHERE generic_name = ?");

        foreach ($rows as $r) {
            $name = $r['name'];
            // Only accept names that are in the server-built master list, so a
            // crafted POST can't write arbitrary inventory rows.
            if (!isset($names[$name])) continue;
            $u   = ($r['unit'] === 'lb' || $r['unit'] === 'each')
                 ? $r['unit']
                 : (($names[$name] === 'lb') ? 'lb' : 'each');
            $del = $r['del'] ? 1 : 0;
            if ($del === 1 && ($wasDeliverable[$name] ?? 0) === 0) $newlyDeliverable[] = $name;
            $updProduce->execute([$u, $name]);
            // Always persist deliverable (independent of count).
            $updDel->execute([$name, $u, now(), $del]);
            // Persist the ordering fields whenever any of them was submitted.
            // An emptied field maps back to 0 / '' ("not set") so a stale case
            // size or order unit can be cleared; a field the POST left out
            // entirely keeps its stored value.
            if ($r['case'] !== null || $r['ounit'] !== null || $r['lbea'] !== null
                || $r['alt'] !== null || $r['crt'] !== null) {
                $cur = $curOrder[$name] ?? [];
                $cpc = $r['case'] !== null
                     ? ((is_numeric($r['case']) && (float)$r['case'] > 0) ? (float)$r['case'] : 0.0)
                     : (float)($cur['count_per_case'] ?? 0);
                $ou  = $r['ounit'] !== null
                     ? (($r['ounit'] === 'lb' || $r['ounit'] === 'each') ? $r['ounit'] : '')
                     : (string)($cur['order_unit'] ?? '');
                $lbe = $r['lbea'] !== null
                     ? ((is_numeric($r['lbea']) && (float)$r['lbea'] > 0) ? (float)$r['lbea'] : 0.0)
                     : (float)($cur['lb_per_each'] ?? 0);
                // Free text, so only collapse the whitespace — the wording is
                // the vendor's and goes into the order email verbatim. Newlines
                // would break the one-line-per-item email format.
                // (?? falls back when the subject isn't valid UTF-8, which
                // makes preg_replace return null rather than a string.)
                $alt = $r['alt'] !== null
                     ? trim(preg_replace('/\s+/u', ' ', $r['alt']) ?? $r['alt'])
                     : (string)($cur['alt_case'] ?? '');
                if (mb_strlen($alt) > 200) $alt = mb_substr($alt, 0, 200);
                // Cu Ft/Case: same "0 = not set" convention as Count/Case, and
                // the Order Report leans on it — an item with no factor is left
                // out of the capacity total rather than counted as zero space.
                $crt = $r['crt'] !== null
                     ? ((is_numeric($r['crt']) && (float)$r['crt'] > 0) ? (float)$r['crt'] : 0.0)
                     : (float)($cur['crates_per_case'] ?? 0);
                // Picking the stock unit as the order unit is just "no
                // override" — store it as such so the report never has to
                // special-case the two being equal.
                if ($ou === $u) $ou = '';
                // Set to order in the other unit with no average weight to
                // convert by: the Order Report falls back to the stock unit, so
                // flag it rather than let the row look configured. Items that
                // have never been restocked as purchased (Bought column shows
                // "—" or 0%) arrive by donation and are never ordered, so the
                // missing weight costs them nothing — don't nag about those.
                if ($ou !== '' && $lbe <= 0
                    && (float)($cur['restocked_purchased'] ?? 0) > 0) {
                    $needsWeight[] = $name;
                }
                $updOrder->execute([$name, $u, now(), $cpc, $ou, $lbe, $alt, $crt]);
            }
            // Persist count + unit only if the user actually entered a value.
            if ($r['count'] === '') {
                $updUnit->execute([$u, now(), $name, $u]);
                continue;
            }
            $upd->execute([$name, (float)$r['count'], $u, now()]);
        }
        // A newly Deliverable item joins PantryPrep's item list (Admin ->
        // Manage Items) with On unticked and no category, so a category can
        // be chosen for it there before the delivery menu offers it. Names
        // already on that list are skipped, so nothing is listed twice.
        if ($newlyDeliverable && ($pdb = picklistDB())) {
            try {
                $addedToOrderForm = addDeliverableItemsToOrderForm($pdb, $newlyDeliverable);
            } catch (\Throwable $e) {
                error_log('OpenPantry: adding Deliverable items to the order form failed — ' . $e->getMessage());
                $orderFormAddFailed = true;
            }
        }
        $saved = true;
    }
}

$inv = [];
foreach ($db->query(
    "SELECT generic_name, count, unit, updated_at, deliverable,
            restocked_purchased, restocked_donated, count_per_case,
            order_unit, lb_per_each, alt_case, crates_per_case
       FROM inventory") as $r) {
    $inv[$r['generic_name']] = $r;
}

// Per-row Purchased % display. Lifetime ratio of items added via the
// Restock page (purchased / (purchased + donated)). Rows that have never
// been touched by Restock have both counters at 0 → no ratio defined →
// rendered as "—" so the column doesn't mislead with a fake 0%.
function purchasedPctDisplay(?array $row): string {
    if (!$row) return '—';
    $p = (float)($row['restocked_purchased'] ?? 0);
    $d = (float)($row['restocked_donated']   ?? 0);
    $t = $p + $d;
    if ($t <= 0) return '—';
    return (string)((int)round(($p / $t) * 100)) . '%';
}

renderHead('Inventory');
renderNav('inventory');
?>
<div class="container">
  <?php if ($saved): ?>
    <div class="banner success">✅ Inventory updated.</div>
  <?php endif; ?>
  <?php if ($addedToOrderForm): ?>
    <div class="banner success">
      <span>➕ Added to the order-form item list with On unticked:
      <?= htmlspecialchars(implode(', ', $addedToOrderForm)) ?>.
      Choose <?= count($addedToOrderForm) === 1 ? 'its' : 'their' ?> category under
      <a href="../menucounter/admin/admin.php" target="_blank" rel="noopener">Add/Remove Delivery Items</a>
      before <?= count($addedToOrderForm) === 1 ? 'it appears' : 'they appear' ?> on the delivery menu.</span>
    </div>
  <?php endif; ?>
  <?php if ($orderFormAddFailed): ?>
    <div class="banner warn">⚠ Deliverable was saved, but the newly ticked items could not be added to the order-form item list. Add them under Add/Remove Delivery Items.</div>
  <?php endif; ?>
  <?php if ($needsWeight): ?>
    <div class="banner warn">
      ⚠ Set an <strong>Avg Wt</strong> for
      <?= htmlspecialchars(implode(', ', $needsWeight)) ?> —
      without a weight per piece there's nothing to convert by, so the Order
      Report will keep ordering <?= count($needsWeight) === 1 ? 'it' : 'them' ?>
      in the pantry's own unit and ignore the Order Unit.
    </div>
  <?php endif; ?>
  <?php if ($produceCleared): ?>
    <div class="banner success">✅ Produce stock removed (all produce counts set to zero).</div>
  <?php endif; ?>
  <?php if ($alertsCleared): ?>
    <div class="banner success">✅ Reorder Alerts stock removed (all Reorder Alerts item counts set to zero).</div>
  <?php endif; ?>

  <div class="card">
    <h2>Latest Inventory Count</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Enter your current estimated count for each generic item.
      The Order Report uses these to compute <em>Total Order Request = Par Level − Latest Inventory Count</em>.
    </p>

    <?php if (!$names): ?>
      <p style="color:#777;">No items in the lookup tables yet. Scan a few barcodes first or add entries under Lookup Tables.</p>
    <?php else: ?>
    <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-bottom:12px;">
      <select id="invKind" onchange="applyInvFilter()" style="width:210px;">
        <option value="">All Types</option>
        <option value="packaged">Packaged Only</option>
        <option value="produce">Produce Only</option>
        <option value="alerts">Reorder Alerts Only</option>
      </select>
      <input type="search" id="invSearch" placeholder="🔍 Filter by generic name…"
             oninput="applyInvFilter()"
             style="max-width:340px; flex:1 1 200px;">
      <span id="invCount" style="font-size:.8rem; color:#777;"><?= count($names) ?> items</span>
      <button type="button" class="btn btn-secondary" style="margin-left:auto;"
              onclick="printInventory()">🖨 Print Inventory Report</button>
      <form method="post" style="display:inline; margin:0;"
            onsubmit="return confirm('Set every produce item\'s current count to zero? This cannot be undone.');">
        <input type="hidden" name="action" value="remove_produce">
        <button type="submit" class="btn btn-secondary">Remove Produce Stock</button>
      </form>
      <form method="post" style="display:inline; margin:0;"
            onsubmit="return confirm('Set the current count of every item listed under Reorder Alerts to zero? This cannot be undone.');">
        <input type="hidden" name="action" value="remove_alerts">
        <button type="submit" class="btn btn-secondary">Remove Reorder Alerts Stock</button>
      </form>
      <button type="submit" form="invForm" class="btn btn-primary">Save All</button>
    </div>
    <!-- autocomplete="off" stops the browser refilling old values on a reload,
         which the submit script would take for edits. -->
    <form method="post" id="invForm" autocomplete="off">
      <!-- Filled by JS on submit with the whole table as one JSON blob so the
           POST stays at ~1 variable instead of 4 per row (max_input_vars). -->
      <input type="hidden" name="rows_json" id="rowsJson" value="">
      <div class="inv-table-wrap">
      <table class="data" id="invTable">
        <!-- Percentage widths + table-layout:fixed keep all eleven columns
             inside the card no matter how long a generic name runs, so the
             table never needs to scroll sideways on a desktop screen. -->
        <colgroup>
          <col class="c-name"><col class="c-del"><col class="c-count">
          <col class="c-unit"><col class="c-ounit"><col class="c-lbea">
          <col class="c-cpc"><col class="c-crt"><col class="c-alt">
          <col class="c-pct"><col class="c-upd">
        </colgroup>
        <thead><tr>
          <th>Generic<br>Name</th>
          <th class="del-th" title="Show this item on the client delivery menu (does not affect the PantryPrep counter form)">Deliver&shy;able
            <input type="checkbox" id="delAll" class="inv-check del-all"
                   title="Select or deselect Deliverable for every item the filters are showing. Click Save All to keep the change."
                   aria-label="Select or deselect Deliverable for all shown items"
                   onchange="setAllDeliverable(this.checked)"></th>
          <th class="num">Current<br>Count</th>
          <th>Unit</th>
          <th title="The unit the wholesale vendor quotes this item's case in, when it differs from the unit the pantry stocks it in — loose avocados weighed in lb but bought by the 48-count case. Needs an Avg Wt to convert by.">Order<br>Unit</th>
          <th class="num" title="Average weight of one piece, in pounds. This is what converts between the two units: the Order Report divides by it to place the order in pieces and multiplies by it to book the delivery back into pounds.">Avg Wt<br>(lb ea)</th>
          <th class="num" title="How many Order Units one supplier case holds — used for the Case Request column on the Order Report">CtWt/<br>Case</th>
          <th class="num" title="How many cubic feet one supplier case takes up on the floor. The Order Report adds these up across the checked items and warns when the order won't fit the Max Storage (cu ft) set under Settings. Measure every item the same way. Blank = not set, and the item is left out of that total.">Cu Ft/<br>Case</th>
          <th title="The vendor's own wording for this item's pack. When filled in, the Order Report's Email Order and Print Order lines read &quot;4 89-100 ct case(s), least expensive variety - Apples&quot; in place of the default &quot;4 cases - Apples (40 lb)&quot;: it replaces the word case(s) and the pack-size note in parentheses. Only the first few characters fit the column; the whole entry is stored and used.">Alt<br>Case</th>
          <th class="num" title="Lifetime % of this item's restocked amount that was purchased rather than donated">Bought</th>
          <th>Last<br>Updated</th>
        </tr></thead>
        <tbody>
        <?php $i = 0; foreach ($names as $name => $defaultUnit): $i++;
            $row = $inv[$name] ?? null;
            $count = $row['count'] ?? '';
            $unit  = $row['unit']  ?? $defaultUnit;
            // 'each' items can only be counted in whole units; show 21 not 21.0.
            if ($count !== '' && $unit === 'each') {
                $count = (string)(int)round((float)$count);
            } elseif ($count !== '') {
                // 'lb' items: trim pointless trailing zeros (21.50 -> 21.5, 21.0 -> 21).
                $count = rtrim(rtrim(number_format((float)$count, 2, '.', ''), '0'), '.');
            }
            $isEach = ($unit === 'each');
            // A name with no inventory row yet starts NOT Deliverable; ticking
            // it lists it in Admin -> Manage Items (see the save handler).
            $deliverable = ($row === null) ? 0 : (int)($row['deliverable'] ?? 0);
            // Count/Case: 0 = unset → blank field. Trim trailing zeros for display.
            $cpc = (float)($row['count_per_case'] ?? 0);
            $cpcDisplay = $cpc > 0
                ? rtrim(rtrim(number_format($cpc, 2, '.', ''), '0'), '.')
                : '';
            // Order unit: '' = same as the stock unit (the common case).
            $orderUnit = (string)($row['order_unit'] ?? '');
            // Avg weight per piece: 0 = unset → blank. Three decimals, since a
            // small piece of produce can weigh well under a tenth of a pound.
            $lbEach = (float)($row['lb_per_each'] ?? 0);
            $lbEachDisplay = $lbEach > 0
                ? rtrim(rtrim(number_format($lbEach, 3, '.', ''), '0'), '.')
                : '';
            // Alt Case: free text, '' = unset. The field is only ~10 characters
            // wide, so the full entry lives in the title tooltip too.
            $altCase = (string)($row['alt_case'] ?? '');
            // Cu Ft/Case: 0 = unset → blank field, same as Count/Case. Two
            // decimals is plenty — these are eyeball figures like 1.5 or 2.
            $crt = (float)($row['crates_per_case'] ?? 0);
            $crtDisplay = $crt > 0
                ? rtrim(rtrim(number_format($crt, 2, '.', ''), '0'), '.')
                : '';
        ?>
          <tr data-name="<?= htmlspecialchars(strtolower($name)) ?>" data-kind="<?= htmlspecialchars($kinds[$name] ?? 'packaged') ?>" data-alert="<?= isset($alertNames[$name]) ? '1' : '0' ?>">
            <td class="inv-name">
              <input type="hidden" name="name[<?= $i ?>]" value="<?= htmlspecialchars($name) ?>">
              <?= htmlspecialchars($name) ?>
            </td>
            <td style="text-align:center;">
              <input type="checkbox"
                     name="deliverable[<?= $i ?>]"
                     value="1"<?= $deliverable === 1 ? ' checked' : '' ?>
                     class="inv-check">
            </td>
            <td class="num">
              <input type="number"
                     step="<?= $isEach ? '1' : '0.01' ?>"
                     min="0"
                     class="inv-count-input"
                     name="count[<?= $i ?>]"
                     value="<?= htmlspecialchars((string)$count) ?>">
            </td>
            <td>
              <select name="unit[<?= $i ?>]" onchange="syncStep(this)">
                <option value="each" <?= $unit==='each'?'selected':'' ?>>each</option>
                <option value="lb"   <?= $unit==='lb'  ?'selected':'' ?>>lb</option>
              </select>
            </td>
            <td>
              <select name="order_unit[<?= $i ?>]" title="The unit this item is ordered in. &quot;same&quot; means the vendor quotes it in the pantry's own stock unit.">
                <option value="" <?= $orderUnit===''    ?'selected':'' ?>>same</option>
                <option value="each" <?= $orderUnit==='each'?'selected':'' ?>>each</option>
                <option value="lb"   <?= $orderUnit==='lb'  ?'selected':'' ?>>lb</option>
              </select>
            </td>
            <td class="num">
              <input type="number" step="any" min="0" placeholder="—"
                     name="lb_per_each[<?= $i ?>]"
                     value="<?= htmlspecialchars($lbEachDisplay) ?>">
            </td>
            <td class="num">
              <input type="number" step="any" min="0" placeholder="—"
                     name="case_count[<?= $i ?>]"
                     value="<?= htmlspecialchars($cpcDisplay) ?>">
            </td>
            <td class="num">
              <input type="number" step="any" min="0" placeholder="—"
                     name="crates_per_case[<?= $i ?>]"
                     value="<?= htmlspecialchars($crtDisplay) ?>">
            </td>
            <td>
              <input type="text" class="inv-alt" maxlength="200" placeholder="—"
                     name="alt_case[<?= $i ?>]"
                     value="<?= htmlspecialchars($altCase) ?>"
                     title="<?= $altCase === ''
                         ? 'Vendor wording for this pack, used in place of &quot;case(s)&quot; on the order email and print sheet'
                         : htmlspecialchars($altCase) ?>">
            </td>
            <td class="num" style="font-variant-numeric: tabular-nums;"><?= htmlspecialchars(purchasedPctDisplay($row)) ?></td>
            <td class="inv-updated"><?= htmlspecialchars($row['updated_at'] ?? '—') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <div style="margin-top:16px;">
        <button type="submit" class="btn btn-primary">Save All</button>
      </div>
    </form>
    <?php endif; ?>
  </div>
</div>
<style>
  /* All nine columns are sized as a percentage of the card so the table fits
     the page width and never scrolls sideways on a desktop screen. The wrapper
     keeps overflow-x only as the phone fallback, where the controls would
     otherwise be squeezed below a usable size (see min-width on the table). */
  .inv-table-wrap { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
  /* min-width is the phone floor: below it the wrapper scrolls rather than
     squeezing the selects and the count field down to unusable slivers. Any
     card wider than this (every desktop and tablet width) fits with no scroll. */
  #invTable { table-layout: fixed; min-width: 760px; }
  /* Percentages total 100 — the widths below are the whole budget. */
  #invTable .c-name  { width: 20%; }
  #invTable .c-del   { width:  8%; }
  #invTable .c-count { width: 10%; }
  #invTable .c-unit  { width:  7%; }
  #invTable .c-ounit { width:  8%; }
  #invTable .c-lbea  { width:  7%; }
  #invTable .c-cpc   { width:  7%; }
  #invTable .c-crt   { width:  7%; }
  #invTable .c-alt   { width: 10%; }
  #invTable .c-pct   { width:  7%; }
  #invTable .c-upd   { width:  9%; }
  /* Tighter than the shared table.data rhythm: at 18px root the default
     8px/10px padding alone costs ~220px across eleven columns. */
  #invTable th, #invTable td { padding: 6px 5px; font-size: .8rem; }
  #invTable th { font-size: .62rem; line-height: 1.25; hyphens: auto; }
  #invTable .inv-name { overflow-wrap: anywhere; }
  #invTable .inv-updated { color: #777; font-size: .68rem; line-height: 1.3; }
  #invTable .inv-check { width: 20px; height: 20px; cursor: pointer; }
  /* Select-all box under the Deliverable heading. */
  #invTable th.del-th { text-align: center; }
  #invTable .del-all { display: block; margin: 4px auto 0; }
  /* Controls fill their column instead of carrying fixed pixel widths. */
  #invTable select,
  #invTable input[type=number],
  #invTable input[type=text] {
    width: 100%; padding: 6px 4px;
    font-size: .85rem; border-width: 1px;
  }
  /* Alt Case holds a sentence in a ~10-character slot: smaller type, and the
     caret scrolls through the rest of the entry (the full text is in the
     field's tooltip). */
  #invTable .inv-alt { font-size: .7rem; text-overflow: ellipsis; }
  #invTable input[type=number] { text-align: right; }
  /* Spinner arrows cost ~15px per number field across eight number columns,
     so drop them — these fields are typed into. */
  #invTable input[type=number]::-webkit-outer-spin-button,
  #invTable input[type=number]::-webkit-inner-spin-button {
    -webkit-appearance: none; margin: 0;
  }
  #invTable input[type=number] { -moz-appearance: textfield; }
  /* The count is the one figure being entered on every row, so it is set a
     touch larger than the rest of the fields. */
  #invTable .inv-count-input { font-size: .9rem; padding: 6px 4px; text-align: right; }
</style>
<script>
// When the unit dropdown flips between each/lb, retune the count input's
// step so the spinner moves in whole units for 'each' and 0.01 for 'lb',
// and round any visible value to match.
function syncStep(sel) {
  // Target the count field by class — the row also holds Avg Wt and Count/Case
  // number inputs, and neither should be re-stepped by the unit dropdown.
  var input = sel.closest('tr').querySelector('.inv-count-input');
  if (!input) return;
  if (sel.value === 'each') {
    input.step = '1';
    if (input.value !== '') input.value = String(Math.round(parseFloat(input.value) || 0));
  } else {
    input.step = '0.01';
  }
}

// Has this control been changed since the page was loaded?
function invEdited(el) {
  if (!el) return false;
  if (el.type === 'checkbox') return el.checked !== el.defaultChecked;
  if (el.tagName === 'SELECT') {
    var was = 0;
    for (var i = 0; i < el.options.length; i++) if (el.options[i].defaultSelected) was = i;
    return el.selectedIndex !== was;
  }
  return el.value !== el.defaultValue;
}

// Only edited rows are sent, and a row's count only when the count itself was
// edited. The other counts on screen are as old as the page: posting them back
// would undo every order, delivery and restock recorded since it was opened.
//
// Serialize the edited rows into ONE hidden JSON field at submit time, then disable
// the per-field inputs so they are excluded from the POST. Without this the
// submission has 3-4 variables per item and PHP's max_input_vars (1000 on
// most shared hosts) silently drops every row past the first ~250-330 items —
// items late in the alphabet were never saved.
var invForm = document.getElementById('invForm');
if (invForm) invForm.addEventListener('submit', function() {
  var rows = document.querySelectorAll('#invTable tbody tr');
  var data = [];
  rows.forEach(function(tr) {
    var nameInput = tr.querySelector('input[type=hidden][name^="name["]');
    if (!nameInput) return;
    var cnt     = tr.querySelector('.inv-count-input');
    var unitSel = tr.querySelector('select[name^="unit["]');
    var caseIn  = tr.querySelector('input[name^="case_count["]');
    var ounitSel= tr.querySelector('select[name^="order_unit["]');
    var lbeaIn  = tr.querySelector('input[name^="lb_per_each["]');
    var altIn   = tr.querySelector('input[name^="alt_case["]');
    var crtIn   = tr.querySelector('input[name^="crates_per_case["]');
    var delCb   = tr.querySelector('input[type=checkbox][name^="deliverable["]');
    if (![cnt, unitSel, caseIn, ounitSel, lbeaIn, altIn, crtIn, delCb].some(invEdited)) return;
    data.push({
      name:   nameInput.value,
      count:  invEdited(cnt) ? cnt.value : '',
      unit:   unitSel ? unitSel.value : '',
      'case': caseIn ? caseIn.value : '',
      ounit:  ounitSel ? ounitSel.value : '',
      lbea:   lbeaIn ? lbeaIn.value : '',
      alt:    altIn ? altIn.value : '',
      crt:    crtIn ? crtIn.value : '',
      del:    !!(delCb && delCb.checked)
    });
  });
  document.getElementById('rowsJson').value = JSON.stringify(data);
  // Disabled controls don't submit; keeps the POST tiny. The page reloads on
  // response, so leaving them disabled for the request's duration is fine.
  this.querySelectorAll('#invTable [name]').forEach(function(el) { el.disabled = true; });
});

function applyInvFilter() {
  var q    = (document.getElementById('invSearch').value || '').toLowerCase().trim();
  var kind = document.getElementById('invKind').value;
  var rows = document.querySelectorAll('#invTable tbody tr');
  var shown = 0;
  rows.forEach(function(tr) {
    var name    = tr.getAttribute('data-name') || '';
    var rowKind = tr.getAttribute('data-kind') || '';
    var matchesName = !q    || name.includes(q);
    // "alerts" isn't a kind: it matches rows listed in the Order Report's
    // Reorder Alerts card, whatever their type.
    var matchesKind = !kind
      || (kind === 'alerts' ? tr.getAttribute('data-alert') === '1' : rowKind === kind);
    var visible = matchesName && matchesKind;
    tr.style.display = visible ? '' : 'none';
    if (visible) shown++;
  });
  var filtered = (q || kind);
  document.getElementById('invCount').textContent =
    shown + (filtered ? ' of ' + rows.length : ' items');
  syncDeliverableAll();
}

// ── Deliverable select / deselect all ─────────────────────────────────────
// The box under the Deliverable heading sets every row the filters are
// showing (Type + name search) and leaves hidden rows alone. Like any other
// edit here, nothing is stored until Save All. The box reads checked when
// every shown row is Deliverable, empty when none is, and dashed
// (indeterminate) when some are.
function shownDeliverableBoxes() {
  var out = [];
  document.querySelectorAll('#invTable tbody tr').forEach(function(tr) {
    if (tr.style.display === 'none') return;
    var cb = tr.querySelector('input[type=checkbox][name^="deliverable["]');
    if (cb) out.push(cb);
  });
  return out;
}

function setAllDeliverable(on) {
  shownDeliverableBoxes().forEach(function(cb) { cb.checked = on; });
  syncDeliverableAll();
}

function syncDeliverableAll() {
  var all = document.getElementById('delAll');
  if (!all) return;
  var boxes = shownDeliverableBoxes();
  var on = boxes.filter(function(cb) { return cb.checked; }).length;
  all.disabled      = boxes.length === 0;
  all.checked       = boxes.length > 0 && on === boxes.length;
  all.indeterminate = on > 0 && on < boxes.length;
}

// A single row's box changes the summary too.
document.querySelectorAll('#invTable tbody input[type=checkbox][name^="deliverable["]')
  .forEach(function(cb) { cb.addEventListener('change', syncDeliverableAll); });
syncDeliverableAll();

function escHtml(s) {
  return String(s).replace(/[&<>"']/g, function(ch) {
    return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[ch];
  });
}

// Build a compact, paper-saving printout of the current inventory. Reads the
// on-screen values (so any unsaved edits are reflected), lays the items out in
// multiple narrow columns, and opens the browser print dialog. The whole
// inventory is included regardless of the on-screen filter.
function printInventory() {
  var rows  = document.querySelectorAll('#invTable tbody tr');
  var items = [];
  rows.forEach(function(tr) {
    var nameIn   = tr.querySelector('input[type="hidden"][name^="name["]');
    var input    = tr.querySelector('.inv-count-input');
    var unitSel  = tr.querySelector('select[name^="unit"]');
    if (!nameIn || !input) return;
    items.push({
      name:  (nameIn.value || '').trim(),
      count: (input.value || '').trim(),
      unit:  unitSel ? unitSel.value : ''
    });
  });
  if (!items.length) { alert('No inventory items to print.'); return; }

  var now = new Date();
  var dateStr = now.toLocaleDateString() + ' ' +
    now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

  var listHtml = items.map(function(it) {
    var c = (it.count === '') ? '—' : it.count;
    return '<div class="ir"><span class="n">' + escHtml(it.name) +
           '</span><span class="c">' + escHtml(c) +
           (it.unit ? ' ' + escHtml(it.unit) : '') + '</span></div>';
  }).join('');

  var doc =
    '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Inventory Report</title><style>' +
    '@page { margin: 10mm; }' +
    '* { box-sizing: border-box; }' +
    'body { font-family: Arial, Helvetica, sans-serif; color:#000; margin:0; }' +
    'h1 { font-size:14px; margin:0 0 2px; }' +
    '.meta { font-size:10px; color:#444; margin:0 0 8px; }' +
    '.list { column-count: 3; column-gap: 16px; }' +
    '@media (max-width: 640px) { .list { column-count: 2; } }' +
    '.ir { display:flex; justify-content:space-between; gap:8px; font-size:10px;' +
    ' line-height:1.5; padding:1px 0; border-bottom:1px dotted #bbb;' +
    ' break-inside:avoid; -webkit-column-break-inside:avoid; }' +
    '.ir .n { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }' +
    '.ir .c { font-weight:700; white-space:nowrap; }' +
    '</style></head><body>' +
    '<h1>Inventory Report</h1>' +
    '<div class="meta">' + items.length + ' items &middot; ' + escHtml(dateStr) + '</div>' +
    '<div class="list">' + listHtml + '</div>' +
    '</body></html>';

  var win = window.open('', '_blank');
  if (!win) { alert('Pop-up blocked. Allow pop-ups for this site to print the report.'); return; }
  win.document.open();
  win.document.write(doc);
  win.document.close();
  win.focus();
  // Let the column layout render before invoking print.
  setTimeout(function() { try { win.print(); } catch (e) {} }, 250);
}
</script>
<?php renderFoot(); ?>
