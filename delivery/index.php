<?php
// Delivery menu form. Staff fills in customer details, picks items from
// what's currently in stock (config_items ∪ inventory), and clicks "DONE".
// That logs a closed order in openpantry.db (order number + one scans row
// per item, inventory decremented) and reloads the page so the rotation
// advances to the next pending client. Customer name/address/city are NOT
// persisted — only the order number, items, and counts.
//
// The DONE button does NOT print anything. Per-client Packing & Delivery
// Lists are printed in bulk later from client/client.php via the
// "🧾 Print Packing & Delivery Lists" button, which pulls the persisted
// scan rows for each delivered client.
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/db.php';
requireAllowedIP();

$db   = getDB();           // openpantry.db
$pdb  = picklistDB();      // picklist.db (read-only; may be null)

// Category reorder (see "Reorder Categories" below). The kiosk itself needs no
// login, but this control is administrator only: it shows, and this handler
// answers, only for the administrator's auth cookie — not a supervisor's.
// The new order also drives the printed Delivery Order Form and the
// Packing & Delivery List (deliveryCategoryOrder in db.php).
$isAdmin = (fpAuthRole() === 'admin');
if (($_POST['action'] ?? '') === 'reorder_categories') {
    header('Content-Type: application/json');
    if (!$isAdmin) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Only the administrator can reorder categories. Sign in with the administrator password and reload.']);
        exit;
    }
    if (!$pdb) {
        echo json_encode(['ok' => false, 'error' => 'The PantryPrep database (picklist.db) was not found.']);
        exit;
    }
    $shown = $_POST['order'] ?? [];
    try {
        saveDeliveryCategoryOrder($pdb, is_array($shown) ? $shown : []);
        echo json_encode(['ok' => true]);
    } catch (InvalidArgumentException $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    } catch (\Throwable $e) {
        error_log('OpenPantry: delivery category reorder failed — ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => 'The new order could not be saved. Please try again.']);
    }
    exit;
}

// "Add Split" (administrator only, like the reorder): the category that starts
// a new page on the printed Delivery Order Form and Packing & Delivery List;
// an empty category removes the split. See deliveryFormSplitCategory() in db.php.
if (($_POST['action'] ?? '') === 'set_form_split') {
    header('Content-Type: application/json');
    if (!$isAdmin) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Only the administrator can set the split. Sign in with the administrator password and reload.']);
        exit;
    }
    $cat   = trim((string)($_POST['category'] ?? ''));
    $known = deliveryCategoryOrder(buildDeliveryItems($db, $pdb));
    if ($cat !== '' && !in_array($cat, $known, true)) {
        echo json_encode(['ok' => false, 'error' => "“{$cat}” is not on the delivery menu. Reload the page."]);
        exit;
    }
    if ($cat !== '' && $cat === ($known[0] ?? null)) {
        echo json_encode(['ok' => false, 'error' => 'A new page can\'t begin with the first category: the page before it would have no items.']);
        exit;
    }
    setSetting('delivery_form_split', $cat);
    echo json_encode(['ok' => true, 'category' => $cat]);
    exit;
}

$items     = buildDeliveryItems($db, $pdb);
// "in stock", or "available" when Settings -> Delivery Menu Stock offers
// items whatever their count.
$availWord = deliveryIgnoresStock() ? 'available' : 'in stock';
$catOrder  = deliveryCategoryOrder($items);
$totalCnt  = array_sum(array_map('count', $items));
$splitCat  = $isAdmin ? deliveryFormSplitCategory() : '';

$cities = deliveryCities();

// Weekly reset at 11:00 PM on the delivery day (db.php), so the rotation
// starts over here even if the client manager hasn't been opened since.
deliveryRoundRollover($db);

// Saved clients still awaiting a delivery this round: enabled, not yet printed.
// The form cycles through these to pre-fill the "New Delivery" fields.
$clients = deliveryAttachVolunteers(array_map('fsDecryptClientFields', $db->query(
    "SELECT id, name, adults, children, grp, address, city, phone, volunteer_id
       FROM delivery_clients
      WHERE enabled = 1 AND orderahead = 0 AND delivered_at IS NULL
      ORDER BY sort_order, id"
)->fetchAll()), deliveryVolunteers($db));

// Group options for the kiosk picker: the admin-managed list, plus any group
// a pending client carries that was later removed from the list — otherwise
// loading that client couldn't pre-select their group and the delivery would
// submit the wrong one.
$kioskGroups = deliveryGroups();
foreach ($clients as $c) {
    if ($c['grp'] !== '' && !in_array($c['grp'], $kioskGroups, true)) {
        $kioskGroups[] = $c['grp'];
    }
}

// Same idea for cities: include any pending client's city that was later
// removed from the list, so loading that client can pre-select it.
$kioskCities = deliveryCities();
foreach ($clients as $c) {
    $cc = (string)($c['city'] ?? '');
    if ($cc !== '' && !in_array($cc, $kioskCities, true)) {
        $kioskCities[] = $cc;
    }
}

renderHead('Deliveries');
// Menu/subnav intentionally omitted — the delivery menu is a focused kiosk flow.
?>
<div class="container">

<div id="formError" class="banner error" style="display:none;"></div>

<form method="POST" action="submit_delivery.php" id="deliveryForm" novalidate>
  <input type="hidden" id="client_id" name="client_id" value="">

  <!-- Customer + group ------------------------------------------------ -->
  <div class="card">
    <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:6px;">
      <h2 style="margin:0; border:0; padding:0;">New Delivery</h2>
    </div>

    <!-- Client rotation navigator: steps through enabled, not-yet-printed
         saved clients and pre-fills the fields below. Hidden when none remain. -->
    <div id="clientNav" class="dp-client-nav" style="display:none;">
      <button type="button" id="clientPrev" class="btn btn-secondary dp-nav-btn" aria-label="Previous client">◀</button>
      <div class="dp-nav-info">
        <div class="dp-nav-name" id="clientNavName">—</div>
        <div class="dp-nav-pos" id="clientNavPos"></div>
      </div>
      <button type="button" id="clientNext" class="btn btn-secondary dp-nav-btn" aria-label="Next client">▶</button>
    </div>

    <div class="row" style="align-items:end;">
      <div style="flex:2 1 200px;">
        <label for="cust_name">First Name</label>
        <input type="text" id="cust_name" name="name" required autocomplete="off" placeholder="First name only">
      </div>
      <div style="flex:1 1 110px;">
        <label for="adults">Adults</label>
        <select id="adults" name="adults">
          <?php for ($i = 1; $i <= 6; $i++): ?>
            <option value="<?= $i ?>"<?= $i === 1 ? ' selected' : '' ?>><?= $i ?></option>
          <?php endfor; ?>
        </select>
      </div>
      <div style="flex:1 1 110px;">
        <label for="children">Children</label>
        <select id="children" name="children" onchange="updateChildrenOnly()">
          <?php for ($i = 0; $i <= 6; $i++): ?>
            <option value="<?= $i ?>"<?= $i === 0 ? ' selected' : '' ?>><?= $i ?></option>
          <?php endfor; ?>
        </select>
      </div>
      <div class="dp-group-col">
        <label for="groupSelect">Group</label>
        <select id="groupSelect" name="group" class="dp-group-select">
          <?php foreach ($kioskGroups as $g): ?>
            <option value="<?= htmlspecialchars($g) ?>"><?= htmlspecialchars($g) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div class="row" style="margin-top:14px;">
      <div style="flex:3 1 280px;">
        <label for="address">Address</label>
        <input type="text" id="address" name="address" required autocomplete="off" placeholder="Street">
      </div>
      <div style="flex:1 1 200px;">
        <label for="city">City</label>
        <select id="city" name="city" required>
          <option value="" selected disabled>Select city…</option>
          <?php foreach ($kioskCities as $c): ?>
            <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="flex:1 1 160px;">
        <label for="phone">Phone</label>
        <input type="text" id="phone" name="phone" required autocomplete="off" placeholder="(555) 123-4567">
      </div>
    </div>

    <div class="row" style="margin-top:14px;">
      <div style="flex:1 1 280px;">
        <label for="volunteer">Volunteer
          <span style="font-weight:400; color:#777; text-transform:none; font-size:.75rem;">
            (optional)
          </span>
        </label>
        <input type="text" id="volunteer" name="volunteer" autocomplete="off"
               placeholder="Name of the volunteer assigned to this client">
      </div>
    </div>
  </div>

  <!-- Items ----------------------------------------------------------- -->
  <div class="card">
    <div class="dp-items-header">
      <h2 style="margin:0;">Available Items</h2>
      <input type="search" id="itemSearch" class="dp-search"
             placeholder="🔍 Filter items by name…" oninput="applyVisibility()" autocomplete="off">
      <span id="itemCount" style="font-size:.8rem; color:#777;"><?= $totalCnt ?> <?= $availWord ?></span>
      <?php if ($isAdmin && count($catOrder) > 1): ?>
        <div class="dp-admin-btns">
          <button type="button" id="reorderBtn" class="btn btn-secondary dp-reorder-btn"
                  onclick="toggleCategoryReorder()"
                  title="Administrator: drag categories into a new order">↕ Reorder Categories</button>
          <button type="button" id="splitBtn" class="btn btn-secondary dp-reorder-btn"
                  onclick="toggleSplitPick()"
                  title="Administrator: choose the category that starts a new page on the printed Delivery Order Form and Packing &amp; Delivery List"><?= $splitCat !== '' ? '✂ Change Split' : '✂ Add Split' ?></button>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($isAdmin): ?>
      <div id="reorderHint" class="dp-reorder-hint" style="display:none;">
        Drag a category by its <strong>⋮⋮</strong> handle. Each move saves right away and
        also sets the order on the printed Delivery Order Form and Packing &amp; Delivery List.
        <span id="reorderStatus" class="dp-reorder-status"></span>
      </div>
      <div id="splitHint" class="dp-reorder-hint" style="display:none;">
        Click the category that should start a <strong>new page</strong> on the printed
        Delivery Order Form and Packing &amp; Delivery List. Every client's sheets then
        break there, and run on to more pages only if a part is too long for one.
        <span id="splitNow"></span>
        <button type="button" id="splitRemove" class="btn btn-secondary dp-split-remove"
                onclick="saveFormSplit('')"<?= $splitCat === '' ? ' style="display:none;"' : '' ?>>Remove Split</button>
        <span id="splitStatus" class="dp-reorder-status"></span>
      </div>
    <?php endif; ?>

    <?php if ($totalCnt === 0): ?>
      <p style="color:#777; padding:14px 0;"><?= deliveryIgnoresStock()
        ? 'No items are marked Deliverable. Turn on Deliverable in Inventory before taking deliveries.'
        : 'No items currently in stock. Add inventory before taking deliveries.' ?></p>
    <?php endif; ?>

    <?php
      // Categories the reorder can store: the ones in PantryPrep's categories
      // list. Any other name an item carries always lists last, so it gets no
      // drag handle.
      $orderable = array_flip(deliveryCategoryTableOrder($pdb) ?? []);
    ?>
    <div id="dpCats">
    <?php foreach ($catOrder as $cat): ?>
      <div class="dp-cat<?= $splitCat === $cat ? ' dp-split-at' : '' ?>" data-category="<?= htmlspecialchars($cat) ?>"
           <?= isset($orderable[$cat]) ? 'data-orderable="1"' : '' ?>>
        <h3 class="dp-cat-h">
          <?php if ($isAdmin): ?>
            <?php if (isset($orderable[$cat])): ?>
              <span class="dp-drag" draggable="true" title="Drag to reorder" aria-label="Drag to reorder <?= htmlspecialchars($cat) ?>">⋮⋮</span>
            <?php else: ?>
              <span class="dp-drag dp-drag-off" title="Not in the PantryPrep categories list, so it always lists last">·</span>
            <?php endif; ?>
          <?php endif; ?>
          <?= htmlspecialchars($cat) ?>
        </h3>
        <div class="dp-grid">
          <?php foreach ($items[$cat] as $idx => $it):
            $rid = 'opt_' . preg_replace('/[^A-Za-z0-9]/', '_', $it['key']) . '_' . $idx;
            $kidsOnly = !empty($it['has_factor']) && $it['use_children'] && !$it['use_adults'];
            // Include the size options in the search text so e.g. "salted"
            // still finds the "Butter" item.
            $searchText = strtolower($it['name'] . (empty($it['sizes']) ? '' : ' ' . implode(' ', $it['sizes'])));
          ?>
            <div class="dp-item"
                 data-name="<?= htmlspecialchars($searchText) ?>"
                 <?= $kidsOnly ? 'data-kids-only="1" style="display:none;"' : '' ?>
                 <?= !empty($it['has_detail']) ? 'data-has-size="1"' : '' ?>>
              <input type="checkbox" id="<?= $rid ?>" name="item[]"
                     value="<?= htmlspecialchars($it['key']) ?>">
              <label for="<?= $rid ?>"><?= htmlspecialchars($it['name']) ?></label>
              <?php if (!empty($it['has_detail'])): ?>
                <select class="dp-size" name="size[<?= htmlspecialchars($it['key']) ?>]"
                        aria-label="<?= htmlspecialchars($it['detail_label']) ?>">
                  <?php foreach ($it['sizes'] as $sz): ?>
                    <option value="<?= htmlspecialchars($sz) ?>"><?= htmlspecialchars($it['detail_label'] . ': ' . $sz) ?></option>
                  <?php endforeach; ?>
                </select>
              <?php endif; ?>
              <?php
                // The amount panel (see refreshAmounts): what goes on the
                // Packing & Delivery List for this item, worked out the same
                // way as deliveryItemQuantity(), and adjustable by hand.
                $byWeight = !empty($it['has_factor']) && ($it['unit'] ?? 'each') === 'lb';
              ?>
              <div class="dp-amt"
                   data-key="<?= htmlspecialchars($it['key']) ?>"
                   data-by-weight="<?= $byWeight ? '1' : '0' ?>"
                   data-has-factor="<?= !empty($it['has_factor']) ? '1' : '0' ?>"
                   data-factor="<?= htmlspecialchars((string)(float)($it['family_factor'] ?? 1)) ?>"
                   data-use-adults="<?= (int)($it['use_adults'] ?? 0) ?>"
                   data-use-children="<?= (int)($it['use_children'] ?? 0) ?>"
                   data-lb-each="<?= htmlspecialchars((string)(float)($it['lb_per_each'] ?? 0)) ?>">
                <div class="dp-amt-calc"></div>
                <div class="dp-amt-row">
                  <input type="number" class="dp-amt-in" inputmode="decimal"
                         min="<?= $byWeight ? '0.01' : '1' ?>" max="<?= $byWeight ? '500' : '999' ?>"
                         step="<?= $byWeight ? '0.01' : '1' ?>"
                         aria-label="<?= $byWeight ? 'Weight in pounds' : 'Quantity' ?> for <?= htmlspecialchars($it['name']) ?>">
                  <span class="dp-amt-unit"><?= $byWeight ? 'lb' : 'count' ?></span>
                  <button type="button" class="dp-amt-reset" title="Back to the calculated amount">↺</button>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
    </div>

    <div class="dp-submit-row">
      <!-- Mirrors the PantryPrep counter form's "DONE" button: the click
           POSTs the order silently (no packing-list overlay, no print
           dialog) and reloads so the rotation advances to the next
           pending client. Each client's packing list is printed later
           in bulk from client/client.php via "Print Packing & Delivery
           Lists" — so this button is just a fast handoff between
           deliveries. -->
      <button type="submit" id="doneBtn" class="dp-done-btn">📋 DONE</button>
    </div>
  </div>
</form>
</div>

<style>
  /* Client rotation navigator */
  .dp-client-nav {
    display: flex; align-items: center; gap: 12px;
    background: var(--cat-bg); border: 1px solid var(--border);
    border-radius: 10px; padding: 10px 14px; margin: 4px 0 16px;
  }
  .dp-nav-btn {
    flex: 0 0 auto; min-width: 56px; font-size: 1.3rem; padding: 10px 14px;
  }
  .dp-nav-info { flex: 1 1 auto; text-align: center; line-height: 1.2; }
  .dp-nav-name { font-size: 1.15rem; font-weight: 800; color: var(--brown); }
  .dp-nav-pos { font-size: .75rem; color: #777; text-transform: uppercase; letter-spacing: .5px; }

  /* Locked client fields (populated from the saved roster, edited via the
     client manager). Read-only inputs and disabled selects share one look. */
  #deliveryForm input[readonly],
  #deliveryForm select:disabled {
    background: #efe9dd; color: var(--text); cursor: not-allowed;
    opacity: 1; -webkit-text-fill-color: var(--text);
  }

  .dp-group-col { flex: 0 0 200px; }
  .dp-group-select {
    width: 100%;
    font-size: 2.4rem !important;
    font-weight: 800 !important;
    text-align: center;
    text-align-last: center;
    color: var(--brown);
    height: auto;
    padding: 6px 14px !important;
    background: #fff;
  }

  .dp-items-header {
    display:flex; align-items:center; gap:14px; flex-wrap: wrap;
    padding-bottom: 10px; border-bottom: 2px solid var(--cat-bg); margin-bottom: 12px;
  }
  .dp-search { flex: 1 1 240px; max-width: 360px; }

  .dp-cat { margin-top: 16px; }
  .dp-cat-h {
    font-size: .85rem; font-weight: 800; text-transform: uppercase;
    color: var(--brown); border-bottom: 2px solid var(--cat-bg);
    padding-bottom: 4px; margin-bottom: 10px;
  }

  .dp-grid {
    display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
    gap: 10px; align-items: start;
  }
  .dp-item { position: relative; display: flex; flex-direction: column; gap: 6px; }
  .dp-item input[type="checkbox"] { position: absolute; opacity: 0; }
  .dp-item label {
    display: flex; align-items: center; justify-content: center;
    padding: 12px 14px; background: #fff;
    border: 2px solid var(--border); border-radius: 8px;
    cursor: pointer; font-size: .9rem; font-weight: 700; color: var(--text);
    transition: all .15s; min-height: 50px; text-align: center;
    box-shadow: 0 1px 3px rgba(0,0,0,.05);
  }
  .dp-item input[type="checkbox"]:checked + label {
    background: var(--green); border-color: var(--green); color: #fff;
  }
  .dp-size { display: none; font-size: .85rem; padding: 8px; }
  /* Amount panel: drops down under a selected item. */
  .dp-amt {
    display: none; padding: 8px 10px; border: 1px solid var(--border);
    border-radius: 8px; background: #fff; font-size: .8rem; color: #555;
  }
  .dp-item input[type="checkbox"]:checked ~ .dp-amt { display: block; }
  .dp-amt-calc { line-height: 1.3; margin-bottom: 6px; }
  .dp-amt-row { display: flex; align-items: center; gap: 6px; }
  .dp-amt-in { width: 6.5em !important; font-size: 1rem !important; font-weight: 700; padding: 6px 8px !important; }
  .dp-amt-unit { font-weight: 700; color: var(--text); }
  .dp-amt-reset { margin-left: auto; padding: 4px 9px; font-size: .9rem; cursor: pointer;
    border: 1px solid var(--border); border-radius: 6px; background: var(--cat-bg); visibility: hidden; }
  .dp-amt.manual { border-color: #D9A400; background: #FFF8E1; }
  .dp-amt.manual .dp-amt-reset { visibility: visible; }
  .dp-amt-note { color: #8a6d00; font-weight: 700; }

  .dp-submit-row {
    padding: 18px 20px 0; margin-top: 14px;
    border-top: 2px solid var(--border);
  }
  /* PantryPrep-style DONE button: full-width green pill with a clipboard
     icon. Matches `.btn-submit` over in foodscan/menucounter/index.php so
     both order forms feel like the same control. */
  .dp-done-btn {
    background: var(--green); color: #fff;
    border: none; border-radius: 7px;
    padding: 16px; font-size: 1.15rem; font-weight: 700;
    width: 100%; cursor: pointer;
  }
  .dp-done-btn:disabled { opacity: .6; cursor: progress; }

  /* Administrator category reorder. Outside reorder mode the handles are
     hidden; inside it every category collapses to its heading (all of them,
     even ones the search or kids-only filter would hide) so they are short
     enough to drag, and the form below is out of the way. */
  .dp-reorder-btn { margin-left: auto; padding: 6px 12px; font-size: .82rem; }
  /* Reorder Categories with Add Split below it, the same width. */
  .dp-admin-btns { margin-left: auto; display: flex; flex-direction: column; gap: 6px; }
  .dp-admin-btns .dp-reorder-btn { margin-left: 0; }
  .dp-split-remove { padding: 3px 10px; font-size: .78rem; margin-left: 6px; }
  /* The administrator's split: a dashed line above the category that starts a
     new page on the printed form and packing list. A pseudo-element, so it
     travels with the category when it is dragged to a new place. */
  .dp-cat.dp-split-at::before {
    content: '✂ A new printed page starts here (order form and packing list)';
    display: block; margin: 4px 0 10px; padding-top: 6px;
    border-top: 2px dashed var(--brown); color: var(--brown);
    font-size: .75rem; font-weight: 700;
  }
  /* Choosing the split: categories collapse to their headings as in reorder
     mode, and each heading is a button. The first can't start a new page. */
  #dpCats.dp-splitting .dp-cat { display: block !important; margin-top: 6px; }
  #dpCats.dp-splitting .dp-grid { display: none; }
  #dpCats.dp-splitting .dp-cat-h {
    margin: 0; padding: 10px 12px; background: #fff; cursor: pointer;
    border: 2px solid var(--border); border-radius: 8px;
  }
  #dpCats.dp-splitting .dp-cat-h:hover { border-color: var(--brown); }
  #dpCats.dp-splitting .dp-cat:first-child .dp-cat-h { cursor: not-allowed; color: #aaa; }
  #dpCats.dp-splitting .dp-cat:first-child .dp-cat-h:hover { border-color: var(--border); }
  .dp-split-mode .dp-submit-row { display: none; }
  .dp-reorder-hint {
    background: var(--cat-bg); border: 1px solid var(--border); border-radius: 8px;
    padding: 8px 12px; font-size: .82rem; color: #555; margin-bottom: 8px;
  }
  .dp-reorder-status { font-weight: 700; margin-left: 6px; }
  .dp-drag { display: none; }
  #dpCats.dp-reordering .dp-cat { display: block !important; margin-top: 6px; }
  #dpCats.dp-reordering .dp-grid { display: none; }
  #dpCats.dp-reordering .dp-cat-h {
    display: flex; align-items: center; gap: 10px; margin: 0;
    padding: 10px 12px; background: #fff;
    border: 2px solid var(--border); border-radius: 8px;
  }
  #dpCats.dp-reordering .dp-drag {
    display: inline-block; cursor: grab; color: #999;
    font-size: 1.1rem; padding: 0 4px; user-select: none;
  }
  #dpCats.dp-reordering .dp-drag:active { cursor: grabbing; color: var(--brown); }
  #dpCats.dp-reordering .dp-drag-off { cursor: default; color: #ccc; }
  #dpCats .dp-cat.dp-dragging { opacity: .35; }
  .dp-reorder-mode .dp-submit-row { display: none; }
</style>

<script>
function esc(s) {
  return String(s == null ? '' : s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

// ── Client rotation ───────────────────────────────────────────────────────
// Enabled clients that haven't yet been delivered this round. The navigator
// steps through them, pre-filling the form; the hidden client_id is posted
// so submit_delivery.php can mark that client delivered. Clicking DONE
// reloads the page, which then auto-loads the next pending client (the
// just-delivered one is no longer in the list).
var DP_CLIENTS = <?= json_encode($clients, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
var dpClientIdx = 0;

function setSelectValue(id, value) {
  var sel = document.getElementById(id);
  if (!sel) return;
  var v = String(value);
  for (var i = 0; i < sel.options.length; i++) {
    if (sel.options[i].value === v) { sel.value = v; return; }
  }
}

// Customer fields that come from the saved client roster. When a client is
// loaded these are locked: text inputs become readonly (still submit) and
// selects become disabled (re-enabled just before submit so they POST too).
// Editing a client's details is done in the client manager, not here.
var DP_LOCK_INPUTS  = ['cust_name', 'address', 'phone', 'volunteer'];
var DP_LOCK_SELECTS = ['adults', 'children', 'groupSelect', 'city'];

function lockClientFields(locked) {
  DP_LOCK_INPUTS.forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.readOnly = locked;
  });
  DP_LOCK_SELECTS.forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.disabled = locked;
  });
}

function populateClient(idx) {
  if (!DP_CLIENTS.length) return;
  if (idx < 0) idx = 0;
  if (idx > DP_CLIENTS.length - 1) idx = DP_CLIENTS.length - 1;
  dpClientIdx = idx;
  var c = DP_CLIENTS[idx];

  document.getElementById('client_id').value = c.id;
  document.getElementById('cust_name').value = c.name || '';
  document.getElementById('address').value   = c.address || '';
  document.getElementById('phone').value     = c.phone || '';
  document.getElementById('volunteer').value = c.volunteer || '';
  setSelectValue('adults',   c.adults);
  setSelectValue('children', c.children);
  setSelectValue('groupSelect', c.grp);
  setSelectValue('city', c.city || '');

  document.getElementById('clientNavName').textContent = c.name || '(unnamed)';
  document.getElementById('clientNavPos').textContent  = 'Client ' + (idx + 1) + ' of ' + DP_CLIENTS.length;
  document.getElementById('clientPrev').disabled = (idx === 0);
  document.getElementById('clientNext').disabled = (idx === DP_CLIENTS.length - 1);

  // A hand-adjusted amount was for the previous household: back to calculated.
  document.querySelectorAll('.dp-amt.manual').forEach(function (p) { setManual(p, false); });

  // Children count drives which kids-only items are visible (and, through
  // applyVisibility, every item's calculated amount).
  if (typeof updateChildrenOnly === 'function') updateChildrenOnly();

  // Lock the populated client fields — they're edited in the client manager.
  lockClientFields(true);
}

function initClientNav() {
  if (!DP_CLIENTS.length) return;          // no saved clients pending — manual entry
  document.getElementById('clientNav').style.display = 'flex';
  document.getElementById('clientPrev').addEventListener('click', function () { populateClient(dpClientIdx - 1); });
  document.getElementById('clientNext').addEventListener('click', function () { populateClient(dpClientIdx + 1); });
  populateClient(0);
}

// Single source of truth for item visibility: an item shows when it matches
// the search box AND (it isn't a children-only item, or Children > 0).
function applyVisibility() {
  var q = (document.getElementById('itemSearch').value || '').trim().toLowerCase();
  var childrenN = parseInt(document.getElementById('children').value, 10) || 0;
  var perCat = {};
  document.querySelectorAll('.dp-item').forEach(function (it) {
    var kidsOnly = it.hasAttribute('data-kids-only');
    var hideForKids = kidsOnly && childrenN === 0;
    var name = it.getAttribute('data-name') || '';
    var matchesSearch = !q || name.indexOf(q) !== -1;
    var visible = !hideForKids && matchesSearch;
    it.style.display = visible ? '' : 'none';
    if (hideForKids) {
      var cb = it.querySelector('input[type="checkbox"]');
      if (cb) cb.checked = false;
      var sel = it.querySelector('.dp-size');
      if (sel) sel.style.display = 'none';
    }
    if (visible) {
      var cat = it.closest('.dp-cat').getAttribute('data-category');
      perCat[cat] = (perCat[cat] || 0) + 1;
    }
  });
  document.querySelectorAll('.dp-cat').forEach(function (c) {
    var cat = c.getAttribute('data-category');
    c.style.display = perCat[cat] ? '' : 'none';
  });
  refreshAmounts();
  var total = Object.keys(perCat).reduce(function (s, k) { return s + perCat[k]; }, 0);
  document.getElementById('itemCount').textContent = q ? (total + ' matching') : (total + ' ' + <?= json_encode($availWord) ?>);
}

// Children select change re-evaluates which kids-only items are shown.
function updateChildrenOnly() { applyVisibility(); }

// ── Amount panel ──────────────────────────────────────────────────────────
// Selecting an item drops down the amount it adds to the Packing & Delivery
// List, worked out from the household exactly as deliveryItemQuantity() in
// db.php does on the server, with the working shown. The amount can be
// typed over: the field is only named (amt[key], posted) once it has been,
// so an untouched item is left to the server's own calculation. ↺ puts the
// calculated amount back. Changing Adults/Children recalculates untouched
// items; moving to another client clears the hand adjustments.
function fmtNum(n) { return String(Math.round(n * 100) / 100); }

function calcAmount(p, adults, children) {
  adults = Math.max(1, adults);
  children = Math.max(0, children);
  var family = Math.min(adults + children / 2, 5);
  if (family < 1) family = 1;
  var factor = parseFloat(p.getAttribute('data-factor')) || 0;
  if (factor <= 0) factor = 1;
  if (p.getAttribute('data-has-factor') !== '1') {
    return { value: 1, text: '1 per delivery' };
  }
  if (p.getAttribute('data-by-weight') === '1') {
    var people = Math.max(1, adults + children / 2); // a child counts as half
    var w = Math.round(factor * people * 100) / 100;
    if (w <= 0) w = factor;
    return { value: w, text: fmtNum(factor) + ' lb × family size ' + fmtNum(people) + ' = ' + fmtNum(w) + ' lb' };
  }
  var useA = p.getAttribute('data-use-adults') === '1';
  var useC = p.getAttribute('data-use-children') === '1';
  var count, what;
  if (useC && !useA)      { count = children; what = children + (children === 1 ? ' child' : ' children'); }
  else if (useA && !useC) { count = adults;   what = adults + (adults === 1 ? ' adult' : ' adults'); }
  else                    { count = family;   what = 'family size ' + fmtNum(family); }
  if (count < 1) count = 1;
  var qty = Math.ceil(count * factor);
  if (qty < 1) qty = 1;
  return { value: qty, text: what + ' × ' + fmtNum(factor) + ', rounded up = ' + qty + ' count' };
}

// "or N count" for a weight, when the item has an Avg Wt (deliveryWeightLabel).
function eachNote(p, lbs) {
  var lbEach = parseFloat(p.getAttribute('data-lb-each')) || 0;
  if (p.getAttribute('data-by-weight') !== '1' || lbEach <= 0 || !(lbs > 0)) return '';
  return ' (about ' + Math.max(1, Math.round(lbs / lbEach)) + ' count)';
}

function setManual(p, on) {
  var inp = p.querySelector('.dp-amt-in');
  p.classList.toggle('manual', on);
  if (on) inp.name = 'amt[' + p.getAttribute('data-key') + ']';
  else inp.removeAttribute('name');
}

function showAmount(p) {
  var adults   = parseInt(document.getElementById('adults').value, 10) || 1;
  var children = parseInt(document.getElementById('children').value, 10) || 0;
  var c   = calcAmount(p, adults, children);
  var inp = p.querySelector('.dp-amt-in');
  if (!p.classList.contains('manual')) inp.value = c.value;
  var calc = p.querySelector('.dp-amt-calc');
  calc.textContent = 'Calculated: ' + c.text + eachNote(p, c.value);
  if (p.classList.contains('manual')) {
    var note = document.createElement('div');
    note.className = 'dp-amt-note';
    note.textContent = 'Adjusted by hand' + eachNote(p, parseFloat(inp.value));
    calc.appendChild(note);
  }
}

function refreshAmounts() { document.querySelectorAll('.dp-amt').forEach(showAmount); }

document.querySelectorAll('.dp-amt').forEach(function (p) {
  var inp = p.querySelector('.dp-amt-in');
  inp.addEventListener('input', function () { setManual(p, true); showAmount(p); });
  // Typing in the panel shouldn't toggle the item (it sits inside .dp-item).
  inp.addEventListener('click', function (e) { e.stopPropagation(); });
  p.querySelector('.dp-amt-reset').addEventListener('click', function (e) {
    e.stopPropagation();
    setManual(p, false);
    showAmount(p);
  });
});
document.getElementById('adults').addEventListener('change', refreshAmounts);

// Reveal the size dropdown when an item with sizes is selected.
document.querySelectorAll('.dp-item[data-has-size] input[type="checkbox"]').forEach(function (cb) {
  cb.addEventListener('change', function () {
    var sel = this.closest('.dp-item').querySelector('.dp-size');
    if (sel) sel.style.display = this.checked ? 'block' : 'none';
  });
});

// Inline validation messaging — shown at the top of the form, no popups.
function showFormError(msg) {
  var b = document.getElementById('formError');
  b.textContent = '⚠ ' + msg;
  b.style.display = 'flex';
  window.scrollTo({ top: 0, behavior: 'smooth' });
}
function clearFormError() {
  var b = document.getElementById('formError');
  b.style.display = 'none';
  b.textContent = '';
}

function validateForm() {
  clearFormError();
  var required = [
    ['cust_name', 'first name'],
    ['address',   'address'],
    ['city',      'city'],
    ['phone',     'phone number'],
  ];
  for (var i = 0; i < required.length; i++) {
    var el = document.getElementById(required[i][0]);
    if (!el.value.trim()) {
      showFormError('Please enter the ' + required[i][1] + '.');
      el.focus();
      return false;
    }
  }
  if (document.querySelectorAll('input[name="item[]"]:checked').length === 0) {
    showFormError('Select at least one item before submitting.');
    return false;
  }
  // Hand-adjusted amounts on selected items must be usable numbers.
  var bad = null;
  document.querySelectorAll('.dp-item').forEach(function (it) {
    var cb = it.querySelector('input[name="item[]"]');
    var p  = it.querySelector('.dp-amt.manual');
    if (bad || !cb || !cb.checked || !p) return;
    var inp = p.querySelector('.dp-amt-in');
    var v = parseFloat(inp.value);
    var byW = p.getAttribute('data-by-weight') === '1';
    if (!(v > 0) || v > (byW ? 500 : 999) || (!byW && Math.round(v) !== v)) bad = { it: it, inp: inp, byW: byW };
  });
  if (bad) {
    var nm = bad.it.querySelector('label').textContent.trim();
    showFormError('Enter ' + (bad.byW ? 'a weight above 0 (up to 500 lb)' : 'a whole number from 1 to 999') + ' for ' + nm + ', or tap ↺ for the calculated amount.');
    bad.inp.focus();
    return false;
  }
  return true;
}

// DONE submit: POST silently to submit_delivery.php (which writes the order,
// scans rows, decrements inventory, and stamps delivered_at on the saved
// client), then reload the page. The just-delivered client drops out of
// the rotation server-side, so the reload naturally lands on the next
// pending client. No packing-list overlay and no print dialog — those
// lists are printed in bulk later via client/client.php → "Print Packing
// & Delivery Lists".
document.getElementById('deliveryForm').addEventListener('submit', function (e) {
  e.preventDefault();
  if (!validateForm()) return;
  var btn = document.getElementById('doneBtn');
  btn.disabled = true;
  btn.textContent = 'Saving…';
  // Disabled <select>s don't POST — re-enable the locked client selects so the
  // group/adults/children/city values are included in the submission.
  DP_LOCK_SELECTS.forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.disabled = false;
  });
  var fd = new FormData(this);
  fetch('submit_delivery.php', { method: 'POST', body: fd })
    .then(function (r) { return r.json(); })
    .then(function (data) {
      if (!data.ok) {
        btn.disabled = false;
        btn.textContent = '📋 DONE';
        showFormError(data.error || 'Could not save the delivery.');
        return;
      }
      clearFormError();
      // Server-side rotation has advanced — reload to pick up the new pending list.
      window.location.href = 'index.php';
    })
    .catch(function (err) {
      btn.disabled = false;
      btn.textContent = '📋 DONE';
      showFormError('Network error: ' + err.message);
    });
});

// ── Category reorder (administrator only) ─────────────────────────────────
// Same drag pattern as the client list in client/client.php: only the ⋮⋮
// handle is draggable, dragover live-reorders the blocks, and the new order
// is POSTed once on drop. The server answers this only for the administrator
// (index.php top), so the button below only renders for them too.
var DP_IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;

function toggleCategoryReorder() {
  var cats = document.getElementById('dpCats');
  var on   = !cats.classList.contains('dp-reordering');
  if (on && cats.classList.contains('dp-splitting')) toggleSplitPick();
  cats.classList.toggle('dp-reordering', on);
  document.getElementById('deliveryForm').classList.toggle('dp-reorder-mode', on);
  document.getElementById('reorderHint').style.display = on ? '' : 'none';
  document.getElementById('reorderStatus').textContent = '';
  var btn = document.getElementById('reorderBtn');
  btn.textContent = on ? '✓ Done Reordering' : '↕ Reorder Categories';
  // Leaving reorder mode hands visibility back to the search / kids filters.
  if (!on) applyVisibility();
}

(function () {
  if (!DP_IS_ADMIN) return;
  var box = document.getElementById('dpCats');
  if (!box) return;
  var dragCat = null;

  box.querySelectorAll('.dp-drag[draggable="true"]').forEach(function (handle) {
    handle.addEventListener('dragstart', function (e) {
      if (!box.classList.contains('dp-reordering')) { e.preventDefault(); return; }
      dragCat = handle.closest('.dp-cat');
      e.dataTransfer.effectAllowed = 'move';
      // Some browsers (notably Firefox) won't start a drag without data.
      try { e.dataTransfer.setData('text/plain', dragCat.getAttribute('data-category') || ''); } catch (_) {}
      try { e.dataTransfer.setDragImage(dragCat, 20, 12); } catch (_) {}
      setTimeout(function () { if (dragCat) dragCat.classList.add('dp-dragging'); }, 0);
    });
    handle.addEventListener('dragend', function () {
      if (!dragCat) return;
      dragCat.classList.remove('dp-dragging');
      dragCat = null;
      saveCategoryOrder();
    });
  });

  // The orderable block whose midpoint is just below the cursor; the dragged
  // block goes before it. Null past the last one: drop after the last
  // orderable block, so categories that can't be ordered stay at the end.
  function blockAfter(y) {
    var closest = { offset: Number.NEGATIVE_INFINITY, el: null };
    box.querySelectorAll('.dp-cat[data-orderable]:not(.dp-dragging)').forEach(function (el) {
      var r = el.getBoundingClientRect();
      var off = y - r.top - r.height / 2;
      if (off < 0 && off > closest.offset) closest = { offset: off, el: el };
    });
    return closest.el;
  }

  box.addEventListener('dragover', function (e) {
    if (!dragCat) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    var after = blockAfter(e.clientY);
    if (after) {
      if (after !== dragCat && after.previousElementSibling !== dragCat) box.insertBefore(dragCat, after);
    } else {
      var ord  = box.querySelectorAll('.dp-cat[data-orderable]');
      var last = ord[ord.length - 1];
      if (last && last !== dragCat) box.insertBefore(dragCat, last.nextElementSibling);
    }
  });

  var lastSaved = currentOrder().join('\n');
  function currentOrder() {
    return Array.prototype.map.call(
      box.querySelectorAll('.dp-cat[data-orderable]'),
      function (el) { return el.getAttribute('data-category'); }
    );
  }

  function saveCategoryOrder() {
    var order = currentOrder();
    if (order.join('\n') === lastSaved) return; // dropped where it started
    var status = document.getElementById('reorderStatus');
    status.style.color = '#777';
    status.textContent = 'Saving…';
    var fd = new FormData();
    fd.append('action', 'reorder_categories');
    order.forEach(function (c) { fd.append('order[]', c); });
    fetch('index.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.ok) throw new Error(data.error || 'Save failed');
        lastSaved = order.join('\n');
        status.style.color = 'var(--green)';
        status.textContent = '✓ Saved';
      })
      .catch(function (err) {
        status.style.color = '#C62828';
        status.textContent = '⚠ ' + err.message + ' Reload to see the saved order.';
      });
  }
})();

// ── Add Split (administrator only) ────────────────────────────────────────
// Click a category heading to make it start a new page on the printed Delivery
// Order Form (print_menus.php) and Packing & Delivery List
// (print_packing_lists.php); it saves right away. "Remove Split" clears it.
var DP_SPLIT = <?= json_encode($splitCat) ?>;

function toggleSplitPick() {
  var cats = document.getElementById('dpCats');
  var on   = !cats.classList.contains('dp-splitting');
  if (on && cats.classList.contains('dp-reordering')) toggleCategoryReorder();
  cats.classList.toggle('dp-splitting', on);
  document.getElementById('deliveryForm').classList.toggle('dp-split-mode', on);
  document.getElementById('splitHint').style.display = on ? '' : 'none';
  document.getElementById('splitStatus').textContent = '';
  showSplitState();
  if (!on) applyVisibility();
}

function showSplitState() {
  var cats = document.getElementById('dpCats');
  var btn  = document.getElementById('splitBtn');
  if (btn) {
    btn.textContent = cats.classList.contains('dp-splitting') ? '✓ Done'
                    : (DP_SPLIT ? '✂ Change Split' : '✂ Add Split');
  }
  document.getElementById('splitNow').textContent = DP_SPLIT
    ? 'A new page now begins with ' + DP_SPLIT + '.'
    : 'No split is set: a client\'s sheet takes another page only when the last one is full.';
  document.getElementById('splitRemove').style.display = DP_SPLIT ? '' : 'none';
  cats.querySelectorAll('.dp-cat').forEach(function (c) {
    c.classList.toggle('dp-split-at', !!DP_SPLIT && c.getAttribute('data-category') === DP_SPLIT);
  });
}

function saveFormSplit(cat) {
  var status = document.getElementById('splitStatus');
  status.style.color = '#777';
  status.textContent = 'Saving…';
  var fd = new FormData();
  fd.append('action', 'set_form_split');
  fd.append('category', cat);
  fetch('index.php', { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (data) {
      if (!data.ok) throw new Error(data.error || 'Save failed');
      DP_SPLIT = data.category;
      showSplitState();
      status.style.color = 'var(--green)';
      status.textContent = '✓ Saved';
    })
    .catch(function (err) {
      status.style.color = '#C62828';
      status.textContent = '⚠ ' + err.message;
    });
}

(function () {
  if (!DP_IS_ADMIN) return;
  var box = document.getElementById('dpCats');
  if (!box) return;
  box.addEventListener('click', function (e) {
    if (!box.classList.contains('dp-splitting')) return;
    var h = e.target.closest('.dp-cat-h');
    if (!h) return;
    var cat = h.closest('.dp-cat');
    if (cat === box.firstElementChild) {
      var status = document.getElementById('splitStatus');
      status.style.color = '#C62828';
      status.textContent = '⚠ A new page can\'t begin with the first category.';
      return;
    }
    saveFormSplit(cat.getAttribute('data-category'));
  });
})();

// Initial state: children defaults to 0, so kids-only items start hidden
// (also rendered with inline display:none server-side to avoid a flash).
applyVisibility();

// Load the first pending saved client (if any) into the form.
initClientNav();
</script>
<?php renderFoot(); ?>
