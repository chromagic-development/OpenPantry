<?php
// Delivery client manager. Lets staff build and maintain a reusable list of
// delivery clients — each carrying the same fields as the "New Delivery" form
// (first name, adults, children, group, address, city, phone) plus an alternate
// phone, notes and an "enabled" flag. The delivery menu (../index.php) cycles through the enabled
// clients that haven't yet had a packing list printed.
//
// Administrator-password protected (this manager edits the client roster, so it
// sits behind the shared admin login). CRUD happens via plain POST + the
// Post/Redirect/Get pattern.
$GLOBALS['FS_PREFIX'] = '../../';
require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../db.php';
requireLogin();

$db     = getDB();           // openpantry.db
$cities = deliveryCities();

// ── Weekly auto-reset ───────────────────────────────────────────────────────
// The delivery rotation runs one round at a time, ending 11:00 PM on the
// delivery day picked below ("For"; deliveryRoundRollover in
// ../db.php), after that day's deliveries. The first load after that clears
// every client's delivered_at so the whole roster is pending again
// ("↺ Reset all for delivery" still does it by hand).
deliveryRoundRollover($db);

// ── Mutations (Post/Redirect/Get so refresh doesn't re-submit) ──────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    // "For" day picker: the delivery day of the week. Sets the
    // date on the printed sheets and when the weekly reset happens.
    if ($action === 'delivery_day') {
        deliverySetDay((string)($_POST['day'] ?? ''));
        header('Location: client.php');
        exit;
    }

    if ($action === 'save') {
        $id       = (int)($_POST['id'] ?? 0);
        $name     = trim((string)($_POST['name'] ?? ''));
        $adults   = max(1, min(6, (int)($_POST['adults']   ?? 1)));
        $children = max(0, min(6, (int)($_POST['children'] ?? 0)));
        $grp      = trim((string)($_POST['grp'] ?? ''));
        // When editing, fetch the client's current group + (decrypted) city so
        // we can keep them valid even if those values were later removed from
        // the pickers — removing an option must never silently change a saved
        // client's group/city.
        $curGrp = $curCity = '';
        if ($id > 0) {
            $curStmt = $db->prepare("SELECT grp, city FROM delivery_clients WHERE id=?");
            $curStmt->execute([$id]);
            $curRow  = $curStmt->fetch(PDO::FETCH_ASSOC) ?: ['grp' => '', 'city' => ''];
            $curGrp  = (string)$curRow['grp'];
            $curCity = fsDecrypt((string)$curRow['city']);
        }
        // Group: must be a current group, or the client's existing one.
        $allowedGroups = deliveryGroups();
        if ($curGrp !== '' && !in_array($curGrp, $allowedGroups, true)) $allowedGroups[] = $curGrp;
        if (!in_array($grp, $allowedGroups, true)) {
            $grp = $allowedGroups[0] ?? 'E-1';
        }
        $address  = trim((string)($_POST['address'] ?? ''));
        // City: must be a current city, or the client's existing one. Anything
        // else is cleared (treated as "no city").
        $city = (string)($_POST['city'] ?? '');
        $allowedCities = $cities;
        if ($curCity !== '' && !in_array($curCity, $allowedCities, true)) $allowedCities[] = $curCity;
        if ($city !== '' && !in_array($city, $allowedCities, true)) $city = '';
        $phone    = trim((string)($_POST['phone'] ?? ''));
        $altPhone = trim((string)($_POST['alt_phone'] ?? ''));
        // Capped (as on the form) so a note can't crowd the printed sheets.
        $notes    = str_replace("\r\n", "\n", trim((string)($_POST['notes'] ?? '')));
        $notes    = mb_substr($notes, 0, 300);
        // Volunteer (required): the id of a row on the Volunteers card.
        $volunteerId = (int)($_POST['volunteer_id'] ?? 0);
        if (!array_key_exists($volunteerId, deliveryVolunteers($db))) $volunteerId = 0;
        $enabled  = isset($_POST['enabled']) ? 1 : 0;
        // OrderAhead: out of the delivery rotation for good (status Ignored);
        // listed only on Print OrderAhead Delivery Barcodes.
        $orderAhead = isset($_POST['orderahead']) ? 1 : 0;

        if ($name === '') {
            header('Location: client.php?err=name' . ($id ? '&edit=' . $id : ''));
            exit;
        }
        if ($volunteerId === 0) {
            header('Location: client.php?err=volunteer' . ($id ? '&edit=' . $id : ''));
            exit;
        }

        // Encrypt PII at rest. Validation above (e.g. city against the allowed
        // list) ran on the plaintext; these vars aren't read again after the
        // write, so reassigning them in place is safe.
        $address = fsMaybeEncrypt($address);
        $city    = fsMaybeEncrypt($city);
        $phone   = fsMaybeEncrypt($phone);
        $altPhone = fsMaybeEncrypt($altPhone);
        $notes    = fsMaybeEncrypt($notes);

        if ($id > 0) {
            $db->prepare(
                "UPDATE delivery_clients
                    SET name=?, adults=?, children=?, grp=?, address=?, city=?, phone=?, alt_phone=?, notes=?, volunteer_id=?, enabled=?, orderahead=?
                  WHERE id=?"
            )->execute([$name, $adults, $children, $grp, $address, $city, $phone, $altPhone, $notes, $volunteerId, $enabled, $orderAhead, $id]);
            // An OrderAhead client has no delivery state; clear any, so
            // unticking OrderAhead later brings them back as Pending.
            if ($orderAhead) $db->prepare("UPDATE delivery_clients SET delivered_at=NULL WHERE id=?")->execute([$id]);
        } else {
            $nextSort = (int)$db->query("SELECT COALESCE(MAX(sort_order),0)+1 FROM delivery_clients")->fetchColumn();
            $db->prepare(
                "INSERT INTO delivery_clients
                    (name, adults, children, grp, address, city, phone, alt_phone, notes, volunteer_id, enabled, orderahead, sort_order, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$name, $adults, $children, $grp, $address, $city, $phone, $altPhone, $notes, $volunteerId, $enabled, $orderAhead, $nextSort, now()]);
        }
        header('Location: client.php?saved=1');
        exit;
    }

    if ($action === 'toggle') {
        $id      = (int)($_POST['id'] ?? 0);
        $enabled = isset($_POST['enabled']) ? 1 : 0;
        $db->prepare("UPDATE delivery_clients SET enabled=? WHERE id=?")->execute([$enabled, $id]);
        header('Location: client.php');
        exit;
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $db->prepare("DELETE FROM delivery_clients WHERE id=?")->execute([$id]);
        header('Location: client.php?deleted=1');
        exit;
    }

    if ($action === 'reset') {
        // Put one client back into the delivery rotation.
        $id = (int)($_POST['id'] ?? 0);
        $db->prepare("UPDATE delivery_clients SET delivered_at=NULL WHERE id=?")->execute([$id]);
        header('Location: client.php?reset=1');
        exit;
    }

    if ($action === 'reset_all') {
        // Start a fresh delivery round — everyone pending again.
        $db->exec("UPDATE delivery_clients SET delivered_at=NULL");
        header('Location: client.php?reset_all=1');
        exit;
    }

    // ── Volunteers card: add, rename, delete ────────────────────────────────
    // Names are encrypted in delivery_volunteers. Each answers with
    // ?vol=<code> and lands back on the card. BEGIN IMMEDIATE so two people
    // adding the same name at once can't both pass the duplicate check.
    if ($action === 'vol_delete') {
        // Delete a volunteer and take them off every client they had, in one
        // transaction. Those clients become unassigned: they print under
        // "Unassigned (no volunteer)" and need a volunteer chosen when edited.
        $id = (int)($_POST['vol_id'] ?? 0);
        $n  = 0;
        $db->exec('BEGIN IMMEDIATE');
        try {
            $del = $db->prepare("DELETE FROM delivery_volunteers WHERE id=?");
            $del->execute([$id]);
            if ($del->rowCount() > 0) {
                $clr = $db->prepare("UPDATE delivery_clients SET volunteer_id=NULL WHERE volunteer_id=?");
                $clr->execute([$id]);
                $n = $clr->rowCount();
            }
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
        header('Location: client.php?vol=' . ($del->rowCount() > 0 ? 'deleted&n=' . $n : 'gone') . '#volunteers');
        exit;
    }

    if ($action === 'vol_add' || $action === 'vol_rename') {
        $code = 'added';
        $name = deliveryVolunteerClean((string)($_POST['vol_name'] ?? ''));
        $db->exec('BEGIN IMMEDIATE');
        try {
            $list = deliveryVolunteers($db);
            $id   = (int)($_POST['vol_id'] ?? 0);
            if ($name === '') {
                $code = 'empty';
            } elseif ($action === 'vol_rename' && !array_key_exists($id, $list)) {
                $code = 'gone';
            } elseif (deliveryVolunteerFind($list, $name, $action === 'vol_rename' ? $id : 0) !== null) {
                $code = 'dup';
            } elseif ($action === 'vol_add') {
                $db->prepare("INSERT INTO delivery_volunteers (name, created_at) VALUES (?, ?)")
                   ->execute([fsMaybeEncrypt($name), now()]);
            } else {
                $db->prepare("UPDATE delivery_volunteers SET name=? WHERE id=?")
                   ->execute([fsMaybeEncrypt($name), $id]);
                $code = 'renamed';
            }
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
        header('Location: client.php?vol=' . $code . '#volunteers');
        exit;
    }

    if ($action === 'reorder') {
        // Drag-and-drop reorder of the client list. The JS posts the new
        // ordering as order[]=<id>&order[]=<id>… and we rewrite each row's
        // sort_order to its 1-based position. Wrapped in a transaction so a
        // partial failure doesn't leave the list half-renumbered.
        $ids = $_POST['order'] ?? [];
        if (is_array($ids) && $ids) {
            $db->beginTransaction();
            $stmt = $db->prepare("UPDATE delivery_clients SET sort_order=? WHERE id=?");
            foreach ($ids as $i => $id) {
                $iid = (int)$id;
                if ($iid > 0) $stmt->execute([(int)$i + 1, $iid]);
            }
            $db->commit();
        }
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
        exit;
    }
}

// ── Load ────────────────────────────────────────────────────────────────────
// Decrypt the PII columns for display / the edit-form prefill ($edit is taken
// from this list below).
$volunteerList = deliveryVolunteers($db); // id => name, A-Z
$clients = deliveryAttachVolunteers(array_map('fsDecryptClientFields', $db->query(
    "SELECT id, name, adults, children, grp, address, city, phone, alt_phone, notes, volunteer_id, enabled, orderahead, delivered_at
       FROM delivery_clients
      ORDER BY sort_order, id"
)->fetchAll()), $volunteerList);

// OrderAhead clients are never in the rotation: they count as neither
// pending nor delivered, and show as Ignored.
$pendingCount   = 0;
$deliveredCount = 0;
$orderAheadClients = []; // for the Print OrderAhead Delivery Barcodes picker, A-Z
foreach ($clients as $c) {
    if ((int)$c['orderahead'] === 1) { $orderAheadClients[] = $c; continue; }
    if ($c['delivered_at']) $deliveredCount++;
    elseif ((int)$c['enabled'] === 1) $pendingCount++;
}
usort($orderAheadClients, function ($a, $b) {
    return strcasecmp($a['name'], $b['name']) ?: ((int)$a['id'] <=> (int)$b['id']);
});

// Volunteers for the Print Delivery Menus picker: the ones assigned to a
// client a menu would print for (enabled, not yet delivered, not OrderAhead),
// as id => name, A-Z. Clients with no volunteer yet (saved before it was
// required) get an Unassigned option when there are any.
$menuVolunteers = [];
$menuUnassigned = false;
foreach ($clients as $c) {
    if ($c['delivered_at'] || (int)$c['enabled'] !== 1 || (int)$c['orderahead'] === 1) continue;
    $vid = (int)($c['volunteer_id'] ?? 0);
    if (!isset($volunteerList[$vid])) { $menuUnassigned = true; continue; }
    $menuVolunteers[$vid] = $volunteerList[$vid];
}
uasort($menuVolunteers, fn($x, $y) => strcasecmp($x, $y));

// How many clients each volunteer has (Volunteers card).
$volunteerCounts = [];
foreach ($clients as $c) {
    $vid = (int)($c['volunteer_id'] ?? 0);
    if ($vid) $volunteerCounts[$vid] = ($volunteerCounts[$vid] ?? 0) + 1;
}

// If editing, pull the row to pre-fill the form.
$editId = (int)($_GET['edit'] ?? 0);
$edit   = null;
if ($editId > 0) {
    foreach ($clients as $c) {
        if ((int)$c['id'] === $editId) { $edit = $c; break; }
    }
}

// Form field defaults (edit row or blank new client).
$fName     = $edit['name']     ?? '';
$fAdults   = (int)($edit['adults']   ?? 1);
$fChildren = (int)($edit['children'] ?? 0);
$fGrp      = $edit['grp']      ?? '';
$fAddress  = $edit['address']  ?? '';
$fCity     = $edit['city']     ?? '';
$fPhone     = $edit['phone']     ?? '';
$fAltPhone  = $edit['alt_phone'] ?? '';
$fNotes     = $edit['notes']     ?? '';
$fVolunteerId = (int)($edit['volunteer_id'] ?? 0);
$fEnabled   = $edit ? (int)$edit['enabled'] === 1 : true;
$fOrderAhead = $edit ? (int)$edit['orderahead'] === 1 : false;

// Selectable groups for the dropdowns. When editing a client whose group was
// removed from the picker, keep it as an option so saving doesn't lose it.
$groupList   = deliveryGroups();
$groupCities = deliveryGroupCities(); // group => [cities] for the City filter
$formGroups  = $groupList;
if ($fGrp !== '' && !in_array($fGrp, $formGroups, true)) {
    $formGroups[] = $fGrp;
}
// City options for the form. Keep an editing client's city even if it was
// removed from the picker so it isn't lost on save.
$formCities = $cities;
if ($fCity !== '' && !in_array($fCity, $formCities, true)) {
    $formCities[] = $fCity;
}

$deliveryDay = deliveryDay(); // "For" picker

renderHead('Delivery Clients');
renderNav('delivery'); // full app menu + Log out, with Deliveries highlighted
?>
<div class="container">

  <!-- Row 1: the kiosk link on its own, with the pending/delivered tally. -->
  <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px;">
    <a href="../" class="btn btn-secondary" style="text-decoration:none;"
       target="_blank" rel="noopener">Client Delivery Menu</a>

    <!-- Delivery day: dates the Delivery Order Form, Packing & Delivery List
         and Call Sheet, and sets the weekly reset (11:00 PM that day). Each
         option carries its next date so the date beside it updates at once;
         the change then saves itself. -->
    <form method="post" action="client.php" id="deliveryDayForm"
          style="display:flex; align-items:center; gap:8px; margin:0;">
      <input type="hidden" name="action" value="delivery_day">
      <label for="deliveryDay"
             style="margin:0; text-transform:none; font-size:.9rem; font-weight:600;">
        for
      </label>
      <select id="deliveryDay" name="day" style="width:auto;"
              onchange="deliveryDayChanged(this)">
        <?php foreach (DELIVERY_DAYS as $d): ?>
          <option value="<?= $d ?>" data-date="<?= date('M j', deliveryRoundEnd(null, $d)) ?>"
                  <?= $d === $deliveryDay ? 'selected' : '' ?>><?= $d ?></option>
        <?php endforeach; ?>
      </select>
      <span style="font-size:.9rem; font-weight:600; color:var(--brown);">
        <span id="deliveryDate"><?= date('M j', deliveryRoundEnd()) ?></span>
      </span>
    </form>

    <div style="margin-left:auto; font-size:.85rem; color:#777;">
      <strong style="color:var(--green);"><?= $pendingCount ?></strong> pending ·
      <strong style="color:var(--brown);"><?= $deliveredCount ?></strong> for delivery
    </div>
  </div>

  <!-- Row 2: what the menu offers (an inventory item reaches the delivery
       menu only while its Deliverable flag is on, on the Inventory page),
       then the Delivery Menus printed from it (by group or by volunteer). Each Print button toggles its own picker that drops in
       under the rows; only one picker is visible at a time. -->
  <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px;">
    <a href="../../inventory/inventory.php" class="btn btn-secondary"
       style="text-decoration:none;" target="_blank" rel="noopener">✅ Enable/Disable Deliverable Items</a>

    <button type="button" class="btn btn-secondary"
            onclick="togglePrintMenus()" aria-controls="printMenusForm">
      🖨 Print Delivery Menus
    </button>
  </div>

  <!-- Row 3: Print OrderAhead Delivery Barcodes, then Upload Completed
       Delivery Menus (PDF -> AI -> orders), then Print Packing & Delivery
       Lists, in workflow order: make calls +
       collect completed menus, upload to AI, print packing lists for
       delivery. -->
  <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px;">
    <button type="button" class="btn btn-secondary btn-compact"
            onclick="togglePrintOrderAhead()" aria-controls="printOrderAheadForm">
      🏷 Print OrderAhead Delivery Barcodes
    </button>

    <a href="../process_upload.php" class="btn btn-secondary btn-compact"
       style="text-decoration:none;">
      📤 Upload Completed Delivery Menus
    </a>

    <button type="button" class="btn btn-secondary btn-compact"
            onclick="togglePrintPacking()" aria-controls="printPackingForm">
      🧾 Print Packing &amp; Delivery Lists
    </button>
  </div>

  <!-- Group-picker forms. Each lives in its own row and is hidden
       until the matching Print button is clicked. Clicking the other
       Print button swaps which one is shown so the user never sees both
       at once. -->
  <form id="printMenusForm" method="get" action="../print_menus.php"
        target="_blank" rel="noopener"
        style="display:none; align-items:center; gap:8px;
               margin:0 0 16px 0; padding:10px 14px;
               background:var(--cat-bg); border:1px solid var(--border);
               border-radius:8px;">
    <strong style="font-size:.85rem; color:var(--brown);">Print Delivery Menus —</strong>
    <label for="pm_pick"
           style="margin:0; text-transform:none; font-size:.9rem; font-weight:600;">
      Group/Volunteer:
    </label>
    <!-- One picker for both: "group:K-1", "volunteer:Mary Smith" (or the
         unassigned marker), or all. print_menus.php reads ?pick=. -->
    <select id="pm_pick" name="pick" style="width:auto;">
      <option value="all">All groups</option>
      <optgroup label="Groups">
        <?php foreach ($groupList as $g): ?>
          <option value="group:<?= htmlspecialchars($g) ?>"><?= htmlspecialchars($g) ?></option>
        <?php endforeach; ?>
      </optgroup>
      <?php if ($menuVolunteers || $menuUnassigned): ?>
        <optgroup label="Volunteers">
          <?php foreach ($menuVolunteers as $vid => $v): ?>
            <option value="volunteer:<?= (int)$vid ?>"><?= htmlspecialchars($v) ?></option>
          <?php endforeach; ?>
          <?php if ($menuUnassigned): ?>
            <option value="volunteer:<?= CALL_SHEET_UNASSIGNED ?>">Unassigned (no volunteer)</option>
          <?php endif; ?>
        </optgroup>
      <?php endif; ?>
    </select>
    <button type="submit" class="btn btn-primary"
            style="padding:6px 14px; font-size:.85rem;">Print</button>
  </form>


  <form id="printOrderAheadForm" method="get" action="../print_orderahead_barcodes.php"
        target="_blank" rel="noopener"
        style="display:none; align-items:center; gap:8px;
               margin:0 0 16px 0; padding:10px 14px;
               background:var(--cat-bg); border:1px solid var(--border);
               border-radius:8px;">
    <strong style="font-size:.85rem; color:var(--brown);">Print OrderAhead Delivery Barcodes —</strong>
    <?php if (!$orderAheadClients): ?>
      <span style="font-size:.85rem; color:#777;">No OrderAhead clients yet. Tick OrderAhead on a client to list them here.</span>
    <?php else: ?>
      <label for="oa_client"
             style="margin:0; text-transform:none; font-size:.9rem; font-weight:600;">
        Client:
      </label>
      <select id="oa_client" name="client" style="width:auto;">
        <option value="all">All clients</option>
        <?php foreach ($orderAheadClients as $oc): ?>
          <option value="<?= (int)$oc['id'] ?>"><?= htmlspecialchars($oc['name'] . ' (' . $oc['grp'] . ')') ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary"
              style="padding:6px 14px; font-size:.85rem;">Print</button>
    <?php endif; ?>
  </form>

  <form id="printPackingForm" method="get" action="../print_packing_lists.php"
        target="_blank" rel="noopener"
        style="display:none; align-items:center; gap:8px;
               margin:0 0 16px 0; padding:10px 14px;
               background:var(--cat-bg); border:1px solid var(--border);
               border-radius:8px;">
    <strong style="font-size:.85rem; color:var(--brown);">Print Packing &amp; Delivery Lists —</strong>
    <label for="pp_group"
           style="margin:0; text-transform:none; font-size:.9rem; font-weight:600;">
      Group:
    </label>
    <select id="pp_group" name="group" style="width:auto;">
      <option value="all">All groups</option>
      <?php foreach ($groupList as $g): ?>
        <option value="<?= htmlspecialchars($g) ?>"><?= htmlspecialchars($g) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-primary"
            style="padding:6px 14px; font-size:.85rem;">Print</button>
  </form>

  <?php if (isset($_GET['saved'])): ?>
    <div class="banner success">✅ Client saved.</div>
  <?php elseif (isset($_GET['deleted'])): ?>
    <div class="banner success">🗑 Client deleted.</div>
  <?php elseif (isset($_GET['reset'])): ?>
    <div class="banner success">↺ Client returned to the delivery rotation.</div>
  <?php elseif (isset($_GET['reset_all'])): ?>
    <div class="banner success">↺ All clients returned to the delivery rotation.</div>
  <?php elseif (isset($_GET['err']) && $_GET['err'] === 'name'): ?>
    <div class="banner error">⚠ A name is required.</div>
  <?php elseif (isset($_GET['err']) && $_GET['err'] === 'volunteer'): ?>
    <div class="banner error">⚠ Choose a volunteer for the client. Add names on the Volunteers card at the bottom of the page.</div>
  <?php endif; ?>

  <!-- Add / edit form ------------------------------------------------------ -->
  <div class="card">
    <h2><?= $edit ? 'Edit Client' : 'Add Client' ?></h2>
    <form method="post" action="client.php">
      <input type="hidden" name="action" value="save">
      <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>

      <div class="row" style="align-items:end;">
        <div style="flex:2 1 200px;">
          <label for="name">Name</label>
          <input type="text" id="name" name="name" required autocomplete="off"
                 placeholder="Client name or initials" value="<?= htmlspecialchars($fName) ?>">
        </div>
        <div style="flex:1 1 110px;">
          <label for="adults">Adults</label>
          <select id="adults" name="adults">
            <?php for ($i = 1; $i <= 6; $i++): ?>
              <option value="<?= $i ?>"<?= $i === $fAdults ? ' selected' : '' ?>><?= $i ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div style="flex:1 1 110px;">
          <label for="children">Children</label>
          <select id="children" name="children">
            <?php for ($i = 0; $i <= 6; $i++): ?>
              <option value="<?= $i ?>"<?= $i === $fChildren ? ' selected' : '' ?>><?= $i ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div style="flex:1 1 120px;">
          <label for="grp">Group</label>
          <select id="grp" name="grp" required>
            <option value="" disabled<?= $fGrp === '' ? ' selected' : '' ?>>Select group…</option>
            <?php foreach ($formGroups as $g): ?>
              <option value="<?= htmlspecialchars($g) ?>"<?= $g === $fGrp ? ' selected' : '' ?>><?= htmlspecialchars($g) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="row" style="margin-top:14px; align-items:end;">
        <div style="flex:3 1 280px;">
          <label for="address">Address</label>
          <input type="text" id="address" name="address" autocomplete="off"
                 placeholder="Street" value="<?= htmlspecialchars($fAddress) ?>">
        </div>
        <div style="flex:1 1 200px;">
          <label for="city">City</label>
          <select id="city" name="city">
            <option value=""<?= $fCity === '' ? ' selected' : '' ?>>Select city…</option>
            <?php foreach ($formCities as $c): ?>
              <option value="<?= htmlspecialchars($c) ?>"<?= $c === $fCity ? ' selected' : '' ?>><?= htmlspecialchars($c) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="flex:1 1 160px;">
          <label for="phone">Phone</label>
          <input type="text" id="phone" name="phone" autocomplete="off"
                 placeholder="(555) 123-4567" value="<?= htmlspecialchars($fPhone) ?>">
        </div>
      </div>

      <!-- Volunteer spans the Address + City columns above, so Alt Phone sits
           directly under Phone. -->
      <div class="row" style="margin-top:14px; align-items:start;">
        <div style="flex:4 1 490px;">
          <label for="volunteer">Volunteer</label>
          <select id="volunteer" name="volunteer_id" required>
            <option value=""<?= isset($volunteerList[$fVolunteerId]) ? '' : ' selected' ?>>Select volunteer…</option>
            <?php foreach ($volunteerList as $vid => $v): ?>
              <option value="<?= (int)$vid ?>"<?= $vid === $fVolunteerId ? ' selected' : '' ?>><?= htmlspecialchars($v) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (!$volunteerList): ?>
            <div style="font-size:.8rem; color:#a05a00; margin-top:4px;">
              No volunteers yet. Add one on the <a href="#volunteers">Volunteers</a> card at the bottom of the page.
            </div>
          <?php endif; ?>
        </div>
        <div style="flex:1 1 160px;">
          <label for="alt_phone">Alt Phone</label>
          <input type="text" id="alt_phone" name="alt_phone" autocomplete="off"
                 placeholder="(555) 123-4567" value="<?= htmlspecialchars($fAltPhone) ?>">
        </div>
      </div>

      <div style="margin-top:14px;">
        <label for="notes">Notes</label>
        <textarea id="notes" name="notes" rows="2" maxlength="300" autocomplete="off"
                  placeholder="Printed on the Delivery Order Form and the Packing &amp; Delivery List"><?= htmlspecialchars($fNotes) ?></textarea>
      </div>

      <div style="display:flex; align-items:center; gap:18px; margin-top:16px; flex-wrap:wrap;">
        <label style="display:flex; align-items:center; gap:8px; text-transform:none; font-size:.95rem; margin:0; cursor:pointer;">
          <input type="checkbox" name="enabled" value="1" style="width:auto;"<?= $fEnabled ? ' checked' : '' ?>>
          Enabled
        </label>
        <label style="display:flex; align-items:center; gap:8px; text-transform:none; font-size:.95rem; margin:0; cursor:pointer;"
               title="OrderAhead clients are left out of the Client Delivery Menu, Print Delivery Menus and Print Packing &amp; Delivery Lists, and always show as Ignored. They appear on Print OrderAhead Delivery Barcodes.">
          <input type="checkbox" name="orderahead" value="1" style="width:auto;"<?= $fOrderAhead ? ' checked' : '' ?>>
          OrderAhead
        </label>
        <div style="margin-left:auto; display:flex; gap:10px;">
          <?php if ($edit): ?>
            <a href="client.php" class="btn btn-secondary" style="text-decoration:none;">Cancel</a>
          <?php endif; ?>
          <button type="submit" class="btn btn-primary"><?= $edit ? '💾 Save Changes' : '＋ Add Client' ?></button>
        </div>
      </div>
    </form>
  </div>

  <!-- Client list ---------------------------------------------------------- -->
  <div class="card">
    <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:6px;">
      <h2 style="margin:0; border:0; padding:0;">Clients (<?= count($clients) ?>)</h2>
      <?php if ($deliveredCount > 0): ?>
        <form method="post" action="client.php" style="margin-left:auto;"
              onsubmit="return confirm('Return ALL clients to the pending delivery rotation?');">
          <input type="hidden" name="action" value="reset_all">
          <button type="submit" class="btn btn-secondary" style="padding:6px 12px; font-size:.8rem;">↺ Reset all for delivery</button>
        </form>
      <?php endif; ?>
    </div>

    <?php if (!$clients): ?>
      <p style="color:#777; padding:10px 0;">No clients yet. Add one above to start a delivery rotation.</p>
    <?php else: ?>
    <div class="dc-table-wrap">
    <table class="data dc-table">
      <thead><tr>
        <th class="dc-drag-th" aria-label="Drag handle"></th>
        <th>Name</th>
        <th class="num">Adults</th>
        <th class="num">Children</th>
        <th>Group</th>
        <th>Address</th>
        <th>City</th>
        <th>Phone</th>
        <th>Volunteer</th>
        <th>Enabled</th>
        <th>Status</th>
        <th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($clients as $c): ?>
        <tr data-client-id="<?= (int)$c['id'] ?>"<?= (int)$c['enabled'] === 1 ? '' : ' style="opacity:.55;"' ?>>
          <td class="dc-drag-cell" draggable="true" title="Drag to reorder" aria-label="Drag to reorder">⋮⋮</td>
          <td><strong><?= htmlspecialchars($c['name']) ?></strong></td>
          <td class="num"><?= (int)$c['adults'] ?></td>
          <td class="num"><?= (int)$c['children'] ?></td>
          <td><?= htmlspecialchars($c['grp']) ?></td>
          <td><?= htmlspecialchars($c['address']) ?></td>
          <td><?= htmlspecialchars($c['city']) ?></td>
          <td><?= htmlspecialchars($c['phone']) ?></td>
          <td><?= htmlspecialchars($c['volunteer'] ?? '') ?></td>
          <td>
            <form method="post" action="client.php" style="margin:0;">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
              <input type="checkbox" name="enabled" value="1" style="width:auto;"
                     onchange="this.form.submit()"<?= (int)$c['enabled'] === 1 ? ' checked' : '' ?>>
            </form>
          </td>
          <td>
            <?php if ((int)$c['orderahead'] === 1): ?>
              <span style="color:#777; font-size:.78rem;" title="OrderAhead client: not in the delivery rotation">Ignored</span>
            <?php elseif ($c['delivered_at']): ?>
              <span style="color:var(--brown); font-size:.78rem;">✓ For Delivery</span>
            <?php else: ?>
              <span style="color:var(--green); font-size:.78rem;">Pending</span>
            <?php endif; ?>
          </td>
          <td>
            <div class="dc-actions">
              <a href="client.php?edit=<?= (int)$c['id'] ?>" class="btn btn-secondary">Edit</a>
              <?php if ($c['delivered_at'] && (int)$c['orderahead'] !== 1): ?>
                <form method="post" action="client.php">
                  <input type="hidden" name="action" value="reset">
                  <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                  <button class="btn btn-secondary">↺ Reset</button>
                </form>
              <?php endif; ?>
              <form method="post" action="client.php"
                    onsubmit="return confirm('Delete <?= htmlspecialchars(addslashes($c['name'])) ?>?');">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <button class="btn btn-danger">Delete</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
  </div>

  <!-- Volunteers: the names the Volunteer dropdown offers, encrypted in the
       delivery_volunteers table. Renaming changes the name on every client
       assigned to it; deleting also removes it from those clients, leaving
       them unassigned. ----------------------------------------------------- -->
  <div class="card" id="volunteers">
    <h2>Volunteers (<?= count($volunteerList) ?>)</h2>
    <?php
      $volN = (int)($_GET['n'] ?? 0);
      $volMsg = [
        'deleted' => ['success', '🗑 Volunteer deleted' . ($volN
                       ? " and removed from $volN " . ($volN === 1 ? 'client' : 'clients')
                         . '. Choose a new volunteer for ' . ($volN === 1 ? 'that client' : 'them') . ' when you next edit.'
                       : '.')],
        'added'   => ['success', '✅ Volunteer added.'],
        'renamed' => ['success', '✅ Volunteer renamed. Their clients show the new name.'],
        'empty'   => ['error',   '⚠ Enter a volunteer name.'],
        'dup'     => ['error',   '⚠ That volunteer is already on the list.'],
        'gone'    => ['error',   '⚠ That volunteer was not found. Reload the page and try again.'],
      ][(string)($_GET['vol'] ?? '')] ?? null;
    ?>
    <?php if ($volMsg): ?>
      <div class="banner <?= $volMsg[0] ?>"><?= htmlspecialchars($volMsg[1]) ?></div>
    <?php endif; ?>

    <?php if (!$volunteerList): ?>
      <p style="color:#777; padding:4px 0 10px;">No volunteers yet. Add the first one below.</p>
    <?php else: ?>
    <table class="data vol-table">
      <thead><tr><th>Name</th><th class="num">Clients</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($volunteerList as $vid => $v): ?>
        <tr>
          <td>
            <span class="vol-name" id="volName<?= (int)$vid ?>"><?= htmlspecialchars($v) ?></span>
            <form method="post" action="client.php" class="vol-rename" id="volRename<?= (int)$vid ?>" style="display:none;">
              <input type="hidden" name="action" value="vol_rename">
              <input type="hidden" name="vol_id" value="<?= (int)$vid ?>">
              <input type="text" name="vol_name" maxlength="60" required autocomplete="off"
                     value="<?= htmlspecialchars($v) ?>" aria-label="New name for <?= htmlspecialchars($v) ?>">
              <button type="submit" class="btn btn-primary">Save</button>
              <button type="button" class="btn btn-secondary" onclick="volRename(<?= (int)$vid ?>, false)">Cancel</button>
            </form>
          </td>
          <td class="num"><?= (int)($volunteerCounts[$vid] ?? 0) ?></td>
          <td>
            <?php $vn = (int)($volunteerCounts[$vid] ?? 0); ?>
            <div class="vol-actions" id="volActions<?= (int)$vid ?>">
              <button type="button" class="btn btn-secondary"
                      onclick="volRename(<?= (int)$vid ?>, true)">Rename</button>
              <form method="post" action="client.php" style="margin:0;"
                    data-name="<?= htmlspecialchars($v) ?>" data-clients="<?= $vn ?>"
                    onsubmit="return volConfirmDelete(this);">
                <input type="hidden" name="action" value="vol_delete">
                <input type="hidden" name="vol_id" value="<?= (int)$vid ?>">
                <button type="submit" class="btn btn-danger">Delete</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>

    <form method="post" action="client.php" class="vol-add">
      <input type="hidden" name="action" value="vol_add">
      <input type="text" name="vol_name" maxlength="60" required autocomplete="off"
             placeholder="New volunteer's name" aria-label="New volunteer's name">
      <button type="submit" class="btn btn-secondary">＋ Add Volunteer</button>
    </form>
  </div>

</div>
<style>
  /* Smaller buttons for the less-used actions (OrderAhead barcodes, Upload,
     Print Packing & Delivery Lists): about two-thirds the base .btn size. */
  .btn.btn-compact { padding: 7px 12px; font-size: .85rem; }
  /* Volunteers card */
  table.vol-table { width: 100%; margin-bottom: 12px; }
  table.vol-table td { vertical-align: middle; }
  table.vol-table .btn { padding: 5px 12px; font-size: .8rem; }
  .vol-rename { display: flex; gap: 6px; align-items: center; margin: 0; }
  .vol-rename input[type=text] { max-width: 260px; padding: 5px 8px; }
  .vol-actions { display: flex; gap: 6px; justify-content: flex-end; }
  .vol-add { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin: 0; }
  .vol-add input[type=text] { max-width: 300px; }
  /* Make the 11-column client table fit the card without horizontal scroll
     by shrinking cell padding + font compared to the base `.data` styles
     (8px 10px / .9rem). Selectors are written as `table.dc-table` so they
     beat the base `table.data th, table.data td` specificity. Long phone
     digit strings get broken with `overflow-wrap` so they can't anchor a
     wide column. */
  .dc-table-wrap { width: 100%; }
  table.dc-table { width: 100%; table-layout: auto; }
  table.dc-table th, table.dc-table td {
    padding: 5px 5px; font-size: .78rem; overflow-wrap: anywhere;
  }
  table.dc-table th { font-size: .65rem; }
  table.dc-table td:last-child { width: 1%; white-space: nowrap; }
  /* Drag-and-drop reorder handle (first column). The handle is narrow and
     uses `cursor: grab`; making only the handle cell `draggable` keeps the
     row's inline checkbox + action buttons fully clickable. The dragged
     row dims via `.dc-dragging` so the user can see where it'll land. */
  table.dc-table th.dc-drag-th, table.dc-table td.dc-drag-cell {
    width: 18px; text-align: center; padding: 5px 2px;
  }
  table.dc-table td.dc-drag-cell {
    cursor: grab; color: #aaa; font-weight: 700;
    user-select: none; -webkit-user-select: none;
    letter-spacing: -1px; line-height: 1;
  }
  table.dc-table td.dc-drag-cell:active { cursor: grabbing; color: var(--brown); }
  table.dc-table tr.dc-dragging { opacity: .35; }
  table.dc-table tr.dc-dragging td { background: var(--cat-bg); }
  /* Stack the per-row action buttons vertically so a third (Reset) button
     drops in cleanly under the others without pushing Delete past the card
     edge. Buttons keep their natural compact width (no stretch) so the
     action column stays as narrow as the widest button. */
  .dc-actions { display: flex; flex-direction: column; gap: 6px; align-items: flex-end; }
  .dc-actions form { margin: 0; }
  .dc-actions .btn { padding: 4px 10px; font-size: .78rem; text-decoration: none; white-space: nowrap; }
  .dc-table td:last-child { width: 1%; white-space: nowrap; }
</style>
<script>
// Reveal the group-picker row underneath the button row. Only one picker
// is shown at a time — opening any of them auto-closes the others, and
// clicking the same Print button again closes its picker.
function _showOnly(meId, otherIds) {
  var me = document.getElementById(meId);
  if (!me) return;
  otherIds.forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.style.display = 'none';
  });
  me.style.display = (me.style.display === 'flex') ? 'none' : 'flex';
}
// Volunteers card: swap a row's name for its rename form (and back).
function volRename(i, on) {
  document.getElementById('volName' + i).style.display = on ? 'none' : '';
  document.getElementById('volActions' + i).style.display = on ? 'none' : '';
  var f = document.getElementById('volRename' + i);
  f.style.display = on ? 'flex' : 'none';
  if (on) { var inp = f.querySelector('input[name=vol_name]'); inp.focus(); inp.select(); }
  else f.reset();
}

// Delete confirmation, naming how many clients lose this volunteer.
function volConfirmDelete(form) {
  var name = form.dataset.name, n = parseInt(form.dataset.clients, 10) || 0;
  var msg = 'Delete volunteer "' + name + '"?';
  if (n > 0) msg += '\n\n' + name + ' will also be removed from ' + n + (n === 1 ? ' client' : ' clients') +
                    ', who will then have no volunteer until one is chosen.';
  return confirm(msg);
}

var PRINT_PICKERS = ['printMenusForm', 'printOrderAheadForm', 'printPackingForm'];
function _togglePicker(id) { _showOnly(id, PRINT_PICKERS.filter(function (p) { return p !== id; })); }
function togglePrintMenus()      { _togglePicker('printMenusForm'); }
function togglePrintOrderAhead() { _togglePicker('printOrderAheadForm'); }
function togglePrintPacking()    { _togglePicker('printPackingForm'); }

// "For": show the picked day's next date, then save the day.
function deliveryDayChanged(sel) {
  var opt = sel.options[sel.selectedIndex];
  document.getElementById('deliveryDate').textContent = opt.getAttribute('data-date');
  sel.form.submit();
}

// Drag-and-drop reorder of the clients table.
// Only the leading drag-handle cell is `draggable`, so dragging never
// starts when the user clicks the Enabled checkbox or an action button.
// The dragstart sets the drag image to the parent row (so the user sees
// the whole row floating), and dragover live-reorders the DOM. The new
// ordering is POSTed once on drop via fetch — no full-page reload, so the
// reorder feels instant and the rest of the UI state is preserved.
(function () {
  var tbody = document.querySelector('.dc-table tbody');
  if (!tbody) return;
  var dragRow = null;

  tbody.querySelectorAll('.dc-drag-cell').forEach(function (handle) {
    handle.addEventListener('dragstart', function (e) {
      dragRow = handle.closest('tr');
      if (!dragRow) return;
      e.dataTransfer.effectAllowed = 'move';
      // Some browsers (notably Firefox) won't start a drag without data.
      try { e.dataTransfer.setData('text/plain', dragRow.dataset.clientId || ''); } catch (_) {}
      // Use the full row as the drag image rather than just the handle cell.
      try { e.dataTransfer.setDragImage(dragRow, 20, 12); } catch (_) {}
      // Apply the dim class on the next tick so the drag image snapshot
      // captures the row at full opacity before we dim it.
      setTimeout(function () { if (dragRow) dragRow.classList.add('dc-dragging'); }, 0);
    });
    handle.addEventListener('dragend', function () {
      if (!dragRow) return;
      dragRow.classList.remove('dc-dragging');
      saveOrder();
      dragRow = null;
    });
  });

  // Find the row whose vertical midpoint is just below the cursor — the
  // dragged row gets inserted before it. Returns null when the cursor is
  // past the last row, meaning "append to end".
  function getDragAfterElement(y) {
    var rows = Array.prototype.slice.call(
      tbody.querySelectorAll('tr:not(.dc-dragging)')
    );
    var closest = { offset: Number.NEGATIVE_INFINITY, element: null };
    rows.forEach(function (row) {
      var box = row.getBoundingClientRect();
      var offset = y - box.top - box.height / 2;
      if (offset < 0 && offset > closest.offset) {
        closest = { offset: offset, element: row };
      }
    });
    return closest.element;
  }

  tbody.addEventListener('dragover', function (e) {
    if (!dragRow) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    var afterEl = getDragAfterElement(e.clientY);
    if (afterEl == null) {
      if (tbody.lastElementChild !== dragRow) tbody.appendChild(dragRow);
    } else if (afterEl !== dragRow) {
      tbody.insertBefore(dragRow, afterEl);
    }
  });

  function saveOrder() {
    var ids = Array.prototype.slice
      .call(tbody.querySelectorAll('tr[data-client-id]'))
      .map(function (tr) { return tr.dataset.clientId; });
    if (!ids.length) return;
    var fd = new FormData();
    fd.append('action', 'reorder');
    ids.forEach(function (id) { fd.append('order[]', id); });
    fetch('client.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .catch(function () { /* user can drag again if it fails */ });
  }
})();

// When the Group changes, narrow the City dropdown to the cities that group
// serves (the admin-managed Group → Cities mapping). A group with no mapping
// (or an empty one) offers all cities. Fires only on user change, so an
// existing client's saved city isn't disturbed when the edit form first loads.
var GROUP_CITIES = <?= json_encode($groupCities, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
var ALL_CITIES   = <?= json_encode(array_values($cities), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
(function () {
  var grp  = document.getElementById('grp');
  var city = document.getElementById('city');
  if (!grp || !city) return;

  function citiesForGroup(g) {
    var mapped = GROUP_CITIES[g];
    return (mapped && mapped.length) ? mapped : ALL_CITIES;
  }

  grp.addEventListener('change', function () {
    var current = city.value;
    var list = citiesForGroup(grp.value).slice();
    // Preserve a previously-chosen city that isn't in the group's list (e.g.
    // editing a client whose city the group doesn't serve) so it isn't lost.
    if (current && list.indexOf(current) === -1) list.unshift(current);

    city.innerHTML = '';
    var ph = document.createElement('option');
    ph.value = ''; ph.textContent = 'Select city…';
    city.appendChild(ph);
    list.forEach(function (c) {
      var o = document.createElement('option');
      o.value = c; o.textContent = c;
      if (c === current) o.selected = true;
      city.appendChild(o);
    });
    // If the group serves exactly one city and nothing was chosen yet,
    // auto-select it (mirrors the old single-city auto-fill).
    if (!current && list.length === 1) city.value = list[0];
  });
})();
</script>
<?php renderFoot(); ?>
