<?php
require_once '../db.php';
require_once __DIR__ . '/../../ratelimit.php'; // progressive login throttle + soft-lock
$db = getDB();

// admin_password lives in openpantry.db now — see foodscanSetting() in db.php.
$adminPassword = foodscanSetting('admin_password', 'admin');
$clientIp      = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

// ── Persistent auth cookie (2 months) ────────────────────────────────────────
// Uses header() directly for maximum PHP/server compatibility.
// Token is a SHA-256 hash of the password — auto-invalidates on password change.
define('AUTH_COOKIE', 'fp_admin_auth');
$twoMonths = 60 * 60 * 24 * 60;

function makeAuthToken($password) {
    return hash('sha256', 'fp_admin_' . $password);
}

function setAuthCookie($password, $duration) {
    $token   = makeAuthToken($password);
    $expires = gmdate('D, d M Y H:i:s T', time() + $duration);
    header('Set-Cookie: ' . AUTH_COOKIE . '=' . $token
           . '; Expires=' . $expires
           . '; Max-Age=' . $duration
           . '; Path=/'
           . '; HttpOnly'
           . '; SameSite=Lax', false);
    $_COOKIE[AUTH_COOKIE] = $token;
}

function clearAuthCookie() {
    header('Set-Cookie: ' . AUTH_COOKIE . '='
           . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
           . '; Max-Age=0'
           . '; Path=/'
           . '; HttpOnly'
           . '; SameSite=Lax', false);
    unset($_COOKIE[AUTH_COOKIE]);
}

// Either the administrator or the supervisor password (Settings -> Supervisor
// Password) may hold this session — both open the PantryPrep admin panel.
// foodscanAuthSeed() (../db.php) reports WHICH stored value the cookie was
// issued for, so the renewal below re-issues the same one.
function isAuthenticated() {
    return foodscanAuthCookieValid();
}

// Handle login form submission. admin_password is a one-way hash in
// openpantry.db; fpVerifyAdminPassword (crypto.php, included via ../db.php)
// checks the submitted password against it. The cookie token still derives
// from the stored hash, so setAuthCookie keeps using $adminPassword.
// Attempts run through the shared progressive throttle (ratelimit.php):
// flagged IPs wait, soft-locked IPs must also supply the emailed code.
if (isset($_POST['action']) && $_POST['action'] === 'login') {
    $gate = fpLoginGate($clientIp, false);
    if ($gate['mode'] === 'wait') {
        $loginError = 'Too many failed attempts. ' . fpThrottleWaitText($gate['wait']);
    } else {
        $submitted  = (string)($_POST['password'] ?? '');
        $passOk     = fpVerifyAdminPassword($submitted, $adminPassword);
        $cookieSeed = $adminPassword;
        if (!$passOk && foodscanVerifySupervisorPassword($submitted)) {
            $passOk     = true;
            $cookieSeed = foodscanSupervisorStored();
        }
        $otpOk  = ($gate['mode'] !== 'otp')
               || fpLoginOtpCheck($clientIp, trim((string)($_POST['otp'] ?? '')));
        if ($passOk && $otpOk) {
            fpLoginRecordSuccess($clientIp);
            setAuthCookie($cookieSeed, $twoMonths);
        } else {
            fpLoginRecordFailure($clientIp);
            $loginError = ($gate['mode'] === 'otp')
                ? 'Incorrect password or security code.'
                : 'Incorrect password.';
        }
    }
}

// Add / rename / remove / reorder the order-form categories (the Categories card). These
// write at once rather than waiting for Save All Changes, and live here rather
// than in ../api.php so they sit behind this page's auth cookie. Every reply
// carries the full category list so the page can redraw from it.
// Administrator only: unlike the rest of this page, a supervisor session is
// refused here (the card renders read-only for them, too).
if (isset($_POST['action']) && in_array($_POST['action'], ['add_category', 'rename_category', 'remove_category', 'reorder_categories'], true)) {
    header('Content-Type: application/json');
    if (!isAuthenticated()) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Your session has expired. Reload the page and log in again.']);
        exit;
    }
    if (foodscanIsSupervisor()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Changing categories requires the administrator password. Log out and sign in as the administrator.']);
        exit;
    }
    try {
        $name = (string)($_POST['name'] ?? '');
        if ($_POST['action'] === 'add_category') {
            $name = addMenuCategory($db, $name);
        } elseif ($_POST['action'] === 'rename_category') {
            $name = renameMenuCategory($db, $name, (string)($_POST['new_name'] ?? ''));
        } elseif ($_POST['action'] === 'reorder_categories') {
            $order = json_decode((string)($_POST['order'] ?? ''), true);
            if (!is_array($order)) throw new InvalidArgumentException('No category order was sent.');
            reorderMenuCategories($db, $order);
        } else {
            removeMenuCategory($db, $name);
        }
        echo json_encode(['success' => true, 'name' => $name, 'categories' => menuCategories($db)]);
    } catch (InvalidArgumentException $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (Exception $e) {
        error_log('OpenPantry: category ' . $_POST['action'] . ' failed — ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'The database could not be updated. Please try again.']);
    }
    exit;
}

// Handle logout
if (isset($_GET['logout'])) {
    clearAuthCookie();
    header('Location: admin.php');
    exit;
}

// Refresh cookie expiry on each authenticated visit, re-issuing the token from
// the same stored password it was minted with (admin or supervisor).
$authSeed = foodscanAuthSeed();
if ($authSeed !== null) {
    setAuthCookie($authSeed, $twoMonths);
}

// Which password holds this session. A supervisor may only turn items On or
// Off and mark them Unavailable (api.php save_config enforces it); the rest of
// the items table, the Categories card and the Remap Names tool are read-only
// for them -- see foodscanIsSupervisor() in ../db.php.
$isSupervisor = foodscanIsSupervisor();

// Show login wall if not authenticated
if (!isAuthenticated()) {
    // Rendering the wall is the one moment a soft-locked IP may trigger the
    // (paced) security-code email — see fpLoginGate's $allowSend.
    $gate   = fpLoginGate($clientIp, true);
    $notice = $gate['note'];
    if ($gate['mode'] === 'wait' && $notice === '') {
        $notice = 'Too many failed attempts. ' . fpThrottleWaitText($gate['wait']);
    }
?><!DOCTYPE html>
<html lang="en">
<head>
<link rel="icon" type="image/x-icon" href="../favicon.ico">
<link rel="apple-touch-icon" href="../../apple-touch-icon.png">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Footprints – Admin Login</title>
<style>
  :root { --brown:#6B4C11; --green:#8BAF3A; --light:#F5F0E8; --border:#D4C9A8; }
  * { box-sizing:border-box; margin:0; padding:0; }
  body { font-family:Arial,sans-serif; background:var(--light); display:flex; align-items:center; justify-content:center; min-height:100vh; }
  .login-card { background:#fff; border:1px solid var(--border); border-radius:12px; padding:36px 40px; width:100%; max-width:360px; box-shadow:0 4px 16px rgba(0,0,0,.1); }
  .login-card h1 { font-size:1.1rem; color:var(--brown); margin-bottom:6px; }
  .login-card p  { font-size:.82rem; color:#888; margin-bottom:24px; }
  label { display:block; font-size:.78rem; font-weight:700; text-transform:uppercase; letter-spacing:.4px; color:var(--brown); margin-bottom:6px; }
  input[type="password"], input[type="text"] { width:100%; border:1px solid var(--border); border-radius:6px; padding:9px 12px; font-size:.95rem; margin-bottom:16px; background:#fafaf5; }
  input[type="password"]:focus, input[type="text"]:focus { outline:none; border-color:var(--green); }
  .btn-login { width:100%; background:var(--brown); color:#fff; border:none; border-radius:7px; padding:11px; font-size:1rem; font-weight:700; cursor:pointer; }
  .btn-login:hover { background:#8B6420; }
  .error { background:#F8D7DA; border:1px solid #F1AEB5; color:#8B1A1A; border-radius:6px; padding:10px 14px; font-size:.85rem; margin-bottom:16px; }
  .notice { background:#FFF3CD; border:1px solid #E6D9A8; color:#6B5B11; border-radius:6px; padding:10px 14px; font-size:.85rem; margin-bottom:16px; }
</style>
</head>
<body>
<div class="login-card">
  <h1>⚙ Admin Login</h1>
  <p>Enter the <?= foodscanSupervisorStored() !== '' ? 'administrator or supervisor' : 'administrator' ?> password to continue.</p>
  <?php if (!empty($loginError)): ?>
    <div class="error">⚠ <?= htmlspecialchars($loginError) ?></div>
  <?php endif; ?>
  <?php if ($notice !== ''): ?>
    <div class="notice">🔐 <?= htmlspecialchars($notice) ?></div>
  <?php endif; ?>
  <form method="POST">
    <input type="hidden" name="action" value="login">
    <label for="password">Password</label>
    <input type="password" id="password" name="password" autofocus placeholder="Enter password">
    <?php if ($gate['mode'] === 'otp'): ?>
      <label for="otp">Security Code</label>
      <input type="text" id="otp" name="otp" inputmode="numeric"
             autocomplete="one-time-code" maxlength="6" placeholder="6-digit emailed code">
    <?php endif; ?>
    <button type="submit" class="btn-login">Log In</button>
  </form>
</div>
</body>
</html>
<?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<link rel="icon" type="image/x-icon" href="../favicon.ico">
<link rel="apple-touch-icon" href="../../apple-touch-icon.png">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Footprints – Admin: Manage Items</title>
<style>
  :root { --brown:#6B4C11; --green:#8BAF3A; --light:#F5F0E8; --border:#D4C9A8; }
  * { box-sizing:border-box; margin:0; padding:0; }
  body { font-family:Arial,sans-serif; background:var(--light); color:#333; }
  /* Shared OpenPantry header (matches foodscan/index.php). Page actions live
     on the right, restyled as light secondary buttons. No subnav. */
  .site-header {
    background:#fff; border-bottom:3px solid var(--green);
    padding:14px 24px; display:flex; align-items:center; gap:16px;
    box-shadow:0 2px 6px rgba(0,0,0,.08);
  }
  .site-header img { height:56px; display:block; }
  .site-header .header-text h1 { font-size:1.1rem; color:var(--brown); font-weight:700; text-transform:uppercase; margin:0; }
  .site-header .header-text p { font-size:.8rem; color:#777; margin:0; }
  .site-header .header-actions { margin-left:auto; display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
  .site-header .header-actions a, .site-header .header-actions button {
    color:var(--brown); text-decoration:none; background:#fff;
    border:2px solid var(--border); border-radius:7px;
    padding:8px 14px; font-size:.84rem; font-weight:700; cursor:pointer; font-family:inherit;
  }
  .site-header .header-actions a:hover, .site-header .header-actions button:hover { background:#EEE8D5; }

  .container { max-width:1500px; margin:30px auto 60px; padding:0 16px; }
  h1 { font-size:1.3rem; color:var(--brown); margin-bottom:6px; }
  .subtitle { font-size:.84rem; color:#777; margin-bottom:20px; }

  .card { background:#fff; border:1px solid var(--border); border-radius:10px; overflow:visible; box-shadow:0 2px 8px rgba(0,0,0,.06); }
  .table-scroll { overflow-x:auto; -webkit-overflow-scrolling:touch; }
  .card-header { padding:14px 20px; background:#F0EBD8; border-bottom:1px solid var(--border); display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; }
  .card-header h2 { font-size:.9rem; font-weight:800; text-transform:uppercase; letter-spacing:.5px; color:var(--brown); }
  .item-search {
    border: 1px solid var(--border); border-radius: 6px;
    padding: 6px 12px; font-size: .85rem; font-family: inherit;
    background: #fff; color: #333; outline: none;
    width: 220px;
  }
  .item-search:focus { border-color: var(--green); }
  .item-search::placeholder { color: #bbb; }

  #itemsTable { width:100%; border-collapse:collapse; }
  #itemsTable th { text-align:left; padding:9px 12px; font-size:.75rem; text-transform:uppercase; letter-spacing:.5px; background:#F5F0E8; color:var(--brown); border-bottom:1px solid var(--border); }
  #itemsTable td { padding:8px 12px; border-bottom:1px solid #F0EBD8; vertical-align:middle; font-size:.88rem; }
  #itemsTable tr:hover td { background:#FAFAF5; }
  #itemsTable input[type="text"], #itemsTable select {
    border:1px solid var(--border); border-radius:4px; padding:5px 8px;
    font-size:.85rem; width:100%; background:#fafaf5;
  }
  #itemsTable input[type="text"]:focus, #itemsTable select:focus {
    outline:none; border-color:var(--green);
  }
  .toggle-active { cursor:pointer; font-size:1.1rem; }
  .drag-handle { cursor:grab; color:#bbb; font-size:1.1rem; padding:0 4px; }
  .drag-handle:active { cursor:grabbing; }
  .row-dragging { opacity:.4; background:#EEE0C0 !important; }

  .btn { border:none; border-radius:6px; padding:8px 18px; font-size:.85rem; font-weight:700; cursor:pointer; transition:background .2s; }
  .btn-green  { background:var(--green); color:#fff; }
  .btn-green:hover  { background:#6F9430; }
  .btn-brown  { background:var(--brown); color:#fff; }
  .btn-brown:hover  { background:#8B6420; }
  .btn-red    { background:transparent; color:#C62828; border:1px solid #C62828; }
  .btn-red:hover    { background:#C62828; color:#fff; }

  .btn-row { padding:16px 20px; display:flex; justify-content:space-between; flex-wrap:wrap; gap:10px; border-top:1px solid var(--border); background:#F5F0E8; }

  .toast { position:fixed; bottom:24px; right:24px; background:#222; color:#fff; padding:12px 20px; border-radius:8px; font-size:.88rem; font-weight:600; transform:translateY(80px); opacity:0; transition:all .3s; pointer-events:none; z-index:999; }
  .toast.show { transform:translateY(0); opacity:1; }

  /* ── Modal (the Add Item dialog) ──────────── */
  .pw-overlay {
    display:none; position:fixed; top:0; right:0; bottom:0; left:0;
    background:rgba(0,0,0,.45); z-index:1000;
    align-items:center; justify-content:center;
  }
  .pw-overlay.open { display:flex; }
  .pw-modal {
    background:#fff; border-radius:10px; padding:28px 32px;
    box-shadow:0 8px 32px rgba(0,0,0,.2); width:100%; max-width:340px;
  }
  .pw-modal h3 { font-size:1rem; color:var(--brown); margin-bottom:6px; }
  .pw-modal p  { font-size:.82rem; color:#666; margin-bottom:16px; }
  .pw-modal .pw-error { color:#C62828; font-size:.78rem; min-height:18px; margin-bottom:10px; }
  .pw-modal .pw-btns { display:flex; gap:10px; justify-content:flex-end; }

  /* Item Name is view-only (chosen from inventory with + Add Item). */
  #itemsTable .item-name { font-weight:600; color:#333; }
  #itemsTable tr.row-added td { background:#F1F8E9; }
  #itemsTable tr.drag-other { opacity:.4; }
  #itemsTable .not-in-inv { display:inline-block; margin-left:6px; padding:1px 6px; border-radius:8px;
                            background:#FFEBEE; color:#C62828; font-size:.72rem; font-weight:600;
                            white-space:nowrap; cursor:help; }

  /* ── Add Item modal ───────────────────────── */
  .add-modal { max-width:440px; }
  .add-modal label { display:block; font-size:.72rem; font-weight:700; text-transform:uppercase;
                     letter-spacing:.5px; color:var(--brown); margin:12px 0 4px; }
  .add-modal input[type="text"], .add-modal select {
    width:100%; border:1px solid var(--border); border-radius:6px;
    padding:8px 10px; font-size:.9rem; background:#fafaf5; font-family:inherit;
  }
  .add-modal select[size] { padding:4px; }
  .add-modal select[size] option { padding:4px 6px; }
  .add-modal .add-on { display:flex; align-items:center; gap:8px; margin-top:14px;
                       font-size:.9rem; font-weight:600; color:#333; text-transform:none; letter-spacing:0; }
  .add-modal .add-on input { width:16px; height:16px; accent-color:var(--green); }
  .add-modal .add-empty { font-size:.82rem; color:#777; padding:8px 2px; }
  .add-modal p a { color:var(--brown); }

  /* ── Categories card ─────────────────────── */
  /* An item with no category yet (added from Inventory's Deliverable box). */
  #itemsTable select.cat-missing { border-color:#D9A400; background:#FFF8E1; }
  .cat-list { list-style:none; }
  .cat-list li {
    display:flex; align-items:center; gap:12px;
    padding:8px 20px; border-bottom:1px solid #F0EBD8; font-size:.88rem;
  }
  .cat-list li:hover { background:#FAFAF5; }
  /* Drag handle + drop feedback for reordering (administrator only). */
  .cat-list .cat-handle { cursor:grab; color:#bbb; font-size:1rem; line-height:1; user-select:none; padding:0 2px; }
  .cat-list li[draggable="true"] { cursor:grab; }
  .cat-list li.cat-dragging { opacity:.4; }
  .cat-list li.cat-drop-before { box-shadow:inset 0 3px 0 var(--green); }
  .cat-list li.cat-drop-after  { box-shadow:inset 0 -3px 0 var(--green); }
  .cat-list .cat-name { font-weight:700; color:var(--brown); flex:1 1 auto; }
  .cat-list .cat-count { font-size:.78rem; color:#999; }
  .cat-list .cat-empty { padding:14px 20px; color:#999; font-size:.85rem; }
  .cat-add { padding:14px 20px; display:flex; gap:10px; flex-wrap:wrap; align-items:center; background:#F5F0E8; border-top:1px solid var(--border); }
  .cat-add input[type="text"] {
    flex:0 1 280px; border:1px solid var(--border); border-radius:6px;
    padding:8px 12px; font-size:.9rem; background:#fff; text-transform:uppercase;
  }
  .cat-add input[type="text"]::placeholder { text-transform:none; }
  .cat-list .cat-rename {
    flex:1 1 auto; max-width:320px; border:1px solid var(--green); border-radius:6px;
    padding:6px 10px; font-size:.88rem; font-weight:700; color:var(--brown);
    background:#fff; text-transform:uppercase;
  }
  .cat-list .cat-rename:focus { outline:none; }
  .btn-outline { background:#fff; color:var(--brown); border:1px solid var(--border); }
  .btn-outline:hover { background:#EEE8D5; }
  .cat-add input[type="text"]:focus { outline:none; border-color:var(--green); }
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
    <a href="../orders">← Orders</a>
    <a href="../" target="_blank" rel="noopener noreferrer">📋 Order Form</a>
    <a href="../reports/">📊 Report</a>
    <a href="../admin?logout=1">🔒 Log Out</a>
  </div>
</header>

<div class="container">
  <div class="card" style="margin-bottom:20px;">
    <div style="padding:16px 20px; display:flex; align-items:flex-end; gap:12px; flex-wrap:wrap;">
      <div style="flex:1 1 320px;">
        <label for="clientNotes" style="display:block; font-size:.78rem; font-weight:700; text-transform:uppercase; letter-spacing:.4px; color:var(--brown); margin-bottom:6px;">Announcement</label>
        <input type="text" id="clientNotes"
               placeholder="Optional note shown at the top of the order form — leave blank to show nothing"
               style="width:100%; border:1px solid var(--border); border-radius:6px; padding:8px 12px; font-size:.9rem; background:#fafaf5;">
      </div>
      <button class="btn btn-brown" onclick="saveClientNotes()">💾 Save Note</button>
    </div>
  </div>

  <h1>Configure Order Form Items</h1>
  <p class="subtitle">Add, remove, reorder, or toggle items that appear on the customer order form. Drag rows to reorder them within their category. Changes take effect immediately for new orders.</p>
  <?php if ($isSupervisor): ?>
  <p class="subtitle">🔒 Signed in as supervisor: you can turn items On or Off and tick Unavailable?, then click Save All Changes. Everything else here needs the administrator password (log out and sign in again).</p>
  <?php endif; ?>

  <div class="card">
    <div class="card-header">
      <h2>Active Items</h2>
      <input type="text" class="item-search" id="itemSearch"
             placeholder="🔍 Filter by item name…"
             oninput="filterItems(this.value)">
      <div style="display:flex;gap:10px;margin-left:auto;">
        <?php if (!$isSupervisor): ?><button class="btn btn-green" onclick="addRow()">+ Add Item</button><?php endif; ?>
        <button class="btn btn-brown" onclick="saveItems()">💾 Save All Changes</button>
      </div>
    </div>
    <div class="table-scroll">
    <table id="itemsTable">
      <thead>
        <tr>
          <th style="width:30px;"></th>
          <th style="width:40px;">On</th>
          <th style="width:90px;">Unavailable?</th>
          <th style="width:120px;">Category</th>
          <th style="min-width:160px;">Item Name</th>
          <th style="width:80px;">Subtype?</th>
          <th style="width:100px;">Subtype Label</th>
          <th style="min-width:320px;">Subtype Selections</th>
          <th style="width:90px;">Family Factor</th>
          <th style="width:60px;">Adults</th>
          <th style="width:70px;">Children</th>
          <th style="width:60px;">Remove</th>
        </tr>
      </thead>
      <tbody id="itemsTbody"></tbody>
    </table>
    </div>
    <div class="btn-row">
      <div style="display:flex;gap:10px;align-items:center;">
        <?php if (!$isSupervisor): ?><button class="btn btn-green" onclick="addRow()">+ Add Item</button><?php endif; ?>
        <button class="btn btn-brown" onclick="saveItems()">💾 Save All Changes</button>
        <a class="btn btn-brown" href="../deduplicate/deduplicate.php"
           style="display:inline-flex; align-items:center; text-decoration:none;"
           title="<?= $isSupervisor
                     ? 'Opens read-only — sign in with the administrator password to apply a remap'
                     : 'Merge duplicate or renamed spellings of the same item on past order rows' ?>">🔀 Remap Names</a>
        <?php if ($isSupervisor): ?>
          <span style="font-size:.78rem;color:#999;">read-only</span>
        <?php endif; ?>
      </div>
      <span style="font-size:.78rem;color:#999;">Changes are saved to the database when you click Save All Changes</span>
    </div>
  </div>

  <div class="card" style="margin-top:20px;">
    <div class="card-header">
      <h2>Categories</h2>
      <span style="font-size:.78rem;color:#777;">The order form lists categories in this order<?= $isSupervisor ? '' : ' — drag ⋮⋮ to reorder' ?>. Changes here save at once.</span>
    </div>
    <ul class="cat-list" id="catList"></ul>
    <div class="cat-add">
      <?php if ($isSupervisor): ?>
        <span style="font-size:.82rem;color:#777;">🔒 Read-only: only the administrator can add, rename, reorder or remove categories. Log out and sign in with the administrator password to change them.</span>
      <?php else: ?>
        <input type="text" id="newCatName" maxlength="40" placeholder="New category name"
               onkeydown="if(event.key==='Enter')addCategory()">
        <button class="btn btn-green" onclick="addCategory()">+ Add Category</button>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- ── Add Item Modal ── -->
<!-- Item names come only from inventory: the list offers each Generic Name
     not already on the item list (or covered by a sized item, e.g. "Diapers
     Small" under Diapers with a Small size). Nothing is saved until Save All
     Changes. -->
<div class="pw-overlay" id="addOverlay">
  <div class="pw-modal add-modal" role="dialog" aria-modal="true" aria-labelledby="addTitle">
    <h3 id="addTitle">Add Item</h3>
    <p>Choose a Generic Name from inventory. It is added when you click Save All Changes.
       <strong>Add any new item not appearing in inventory to <a href="../../lookup_admin/lookup_admin.php" target="_blank" rel="noopener">Lookup Tables</a>
       manually or by <a href="../../scan/scan.php" target="_blank" rel="noopener">scanning</a> it and then refresh this page.</strong></p>
    <label for="addFilter">Filter</label>
    <input type="text" id="addFilter" placeholder="🔍 Type to narrow the list…" autocomplete="off"
           oninput="addFilterList()" onkeydown="addFilterKey(event)">
    <label for="addName">Generic Name</label>
    <select id="addName" size="8" ondblclick="addConfirm()"></select>
    <div class="add-empty" id="addEmpty" style="display:none;"></div>
    <label for="addCat">Category <span style="color:#C62828;" title="Required">*</span></label>
    <select id="addCat" required></select>
    <label class="add-on"><input type="checkbox" id="addOn"> On (show it on the order form)</label>
    <div class="pw-error" id="addError" style="margin-top:10px;"></div>
    <div class="pw-btns">
      <button class="btn btn-outline" onclick="addClose()">Cancel</button>
      <button class="btn btn-green" onclick="addConfirm()">Add Item</button>
    </div>
  </div>
</div>

<div class="toast" id="toast"></div>

<script>
// Category names in menu order, from the menu_categories table. Reassigned
// from the server's reply whenever the Categories card adds or removes one.
let CATS = <?= json_encode(menuCategories($db), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
// Supervisor session: the Categories card is read-only (no Remove buttons, no
// add box). The server refuses their category writes regardless.
const CATS_READONLY = <?= $isSupervisor ? 'true' : 'false' ?>;
// Supervisor session: in the items table only On and Unavailable? can change
// (no Add, Remove, drag or other fields). api.php refuses anything else.
const ITEMS_LIMITED = <?= $isSupervisor ? 'true' : 'false' ?>;
// Every Generic Name in inventory: the only names + Add Item offers.
const INVENTORY_NAMES = <?= json_encode(foodscanInventoryGenericNames(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
let items = [];
let savedItems = [];  // the items as last loaded from the server
let dragSrc = null;

async function loadItems() {
  const res  = await fetch('../api.php?action=get_config');
  const data = await res.json();
  // On a refusal (the login expired) keep the table as it is.
  if (!data.success) { showToast('⚠ Could not load items: ' + (data.error || 'unknown error')); return; }
  items = data.items || [];
  groupItems();
  savedItems = items.map(o => Object.assign({}, o));
  document.getElementById('clientNotes').value = data.client_notes || '';
  renderTable();
}

async function saveClientNotes() {
  try {
    const res  = await fetch('../api.php?action=save_notes', {
      method: 'POST',
      body: new URLSearchParams({ notes: document.getElementById('clientNotes').value })
    });
    const data = await res.json();
    if (!data.success) throw new Error(data.error);
    showToast('✅ Client note saved!');
  } catch(e) {
    showToast('⚠ Save failed: ' + e.message);
  }
}

function renderTable() {
  const tbody = document.getElementById('itemsTbody');
  const LOCK = ITEMS_LIMITED ? ' disabled' : '';   // fields a supervisor can't change
  tbody.innerHTML = items.map((item, i) => `
    <tr id="row_${i}" draggable="${ITEMS_LIMITED ? 'false' : 'true'}"
        data-item-name="${escHtml((item.item_name||'').toLowerCase())}"${item.isNew ? ' data-new="1"' : ''}
        ondragstart="dragStart(event,${i})" ondragover="dragOver(event,${i})"
        ondrop="dragDrop(event,${i})" ondragend="dragEnd(event)">
      <td>${ITEMS_LIMITED ? '' : '<span class="drag-handle" title="Drag to reorder within its category">⠿</span>'}</td>
      <td>
        <span class="toggle-active" onclick="toggleActive(${i})" title="Toggle active">
          ${item.active=='1'||item.active===1 ? '✅' : '⬜'}
        </span>
      </td>
      <td style="text-align:center;">
        <input type="checkbox" title="Check if this item is currently unavailable"
               ${item.unavailable==1?'checked':''}
               onchange="items[${i}].unavailable=this.checked?1:0"
               style="accent-color:#C62828;width:16px;height:16px;">
      </td>
      <td>
        <select data-row="${i}" data-field="category"${LOCK}${String(item.category||'').trim() ? '' : ' class="cat-missing" title="No category yet: choose one before turning this item On or offering it for delivery"'}
                onchange="setField(this, ${i}, 'category')">
          ${categoryOptions(item.category)}
        </select>
      </td>
      <td><span class="item-name" title="Item names come from inventory Generic Names and can't be edited here">${escHtml(item.item_name)}</span>${inInventory(item) ? '' : '<span class="not-in-inv" title="No inventory Generic Name matches this item, so the delivery menus can\'t offer it. Renames and merges made on the Lookup Tables or Deduplicate pages update this list automatically; an item left over from before can be removed here and added again with + Add Item.">Not in inventory</span>'}</td>
      <td style="text-align:center;">
        <input type="checkbox" ${item.has_detail==1?'checked':''}${LOCK}
               onchange="setCheckbox(this, ${i}, 'has_detail')">
      </td>
      <td>
        ${item.has_detail==1 ? `<input type="text" value="${escHtml(item.detail_label||'Size')}"${LOCK} onchange="setField(this, ${i}, 'detail_label')" placeholder="Label">` : '<span style="color:#ccc">—</span>'}
      </td>
      <td>
        ${item.has_detail==1 ? `<input type="text" value="${escHtml(item.size_options||'')}"${LOCK} onchange="setField(this, ${i}, 'size_options')" placeholder="e.g. Small,Medium,Large" title="Comma-separated list of size options">` : '<span style="color:#ccc">—</span>'}
      </td>
      <td>
        <input type="number" value="${parseFloat(item.family_factor||1).toFixed(2)}"${LOCK}
               min="0.01" step="0.01"
               title="Multiply family size (max 5) by this factor then round up to get item quantity"
               onchange="setField(this, ${i}, 'family_factor')"
               style="width:70px;text-align:center;">
      </td>
      <td style="text-align:center;">
        <input type="checkbox" title="Use only Adults count in calculation"
               ${item.use_adults==1?'checked':''}${LOCK}
               onchange="setCheckbox(this, ${i}, 'use_adults')"
               style="accent-color:#6B4C11;width:16px;height:16px;">
      </td>
      <td style="text-align:center;">
        <input type="checkbox" title="Use only Children count in calculation"
               ${item.use_children==1?'checked':''}${LOCK}
               onchange="setCheckbox(this, ${i}, 'use_children')"
               style="accent-color:#4A90D9;width:16px;height:16px;">
      </td>
      <td>
        ${ITEMS_LIMITED ? '' : `<button class="btn btn-red" style="padding:5px 10px;" onclick="removeRow(${i})">✕</button>`}
      </td>
    </tr>
  `).join('');

  // Re-apply active search filter after render (only if user has typed something)
  var searchEl = document.getElementById('itemSearch');
  if (searchEl && searchEl.value.trim()) filterItems(searchEl.value);

  // Item counts on the Categories card follow the table, unsaved edits included.
  renderCategories();
}

// The Category dropdown for one row. A name the categories table no longer
// holds is still offered for the row that uses it, so the select never shows a
// different category than the one the item will be saved with.
function categoryOptions(current) {
  const list = CATS.slice();
  if (current && !list.some(c => sameCat(c, current))) list.push(current);
  let html = current ? '' : '<option value="" selected disabled>Choose…</option>';
  html += list.map(c =>
    `<option value="${escHtml(c)}" ${sameCat(c, current)?'selected':''}>${escHtml(c)}</option>`
  ).join('');
  return html;
}

// Category names compare case-insensitively, as the database does.
function sameCat(a, b) {
  return String(a||'').toUpperCase() === String(b||'').toUpperCase();
}

// The table lists items grouped by category in the Categories card order --
// the order the order form shows them in -- and, inside a category, in the
// order they were dragged into (Save All Changes stores it as sort_order).
// Items with no category yet come first, since they need one; a category the
// card no longer lists comes last. The server returns items sorted by category
// name, so this runs on every load.
function catRank(c) {
  if (!String(c||'').trim()) return -1;
  const k = CATS.findIndex(x => sameCat(x, c));
  return k === -1 ? CATS.length : k;
}

// Re-sort items into their groups, keeping the current order inside each
// group. `moved`, when given, goes to the end of its group (an item whose
// category was just changed, or one just added).
function groupItems(moved) {
  const pos = new Map(items.map((o, k) => [o, o === moved ? Infinity : k]));
  items.sort((a, b) => {
    const ra = catRank(a.category), rb = catRank(b.category);
    if (ra !== rb) return ra - rb;
    if (ra === CATS.length && !sameCat(a.category, b.category)) {
      return String(a.category).toUpperCase() < String(b.category).toUpperCase() ? -1 : 1;
    }
    return pos.get(a) - pos.get(b);
  });
}

function itemsInCategory(name) {
  return items.filter(o => sameCat(o.category, name)).length;
}

// ── Categories card ─────────────────────────────────────────────────
function renderCategories() {
  const ul = document.getElementById('catList');
  if (!CATS.length) {
    ul.innerHTML = '<li class="cat-empty">No categories yet.'
      + (CATS_READONLY ? '' : ' Add one below before adding items.') + '</li>';
    return;
  }
  ul.innerHTML = CATS.map((c, i) => {
    const n = itemsInCategory(c);
    const count = `<span class="cat-count">${n} item${n===1?'':'s'}</span>`;
    if (i === renamingCat) {
      return `<li>
        <input type="text" class="cat-rename" id="catRenameInput" maxlength="40"
               value="${escHtml(c)}" aria-label="New name for ${escHtml(c)}"
               onkeydown="if(event.key==='Enter')renameCategory(${i});else if(event.key==='Escape')cancelRename();">
        ${count}
        <button class="btn btn-brown" style="padding:5px 12px;" onclick="renameCategory(${i})">Save</button>
        <button class="btn btn-outline" style="padding:5px 12px;" onclick="cancelRename()">Cancel</button>
      </li>`;
    }
    const drag = !CATS_READONLY && renamingCat < 0;
    return `<li${drag ? ` draggable="true" data-cat-index="${i}"` : ''}>
      ${drag ? '<span class="cat-handle" title="Drag to reorder" aria-hidden="true">⋮⋮</span>' : ''}
      <span class="cat-name">${escHtml(c)}</span>
      ${count}
      ${CATS_READONLY ? '' : `
        <button class="btn btn-outline" style="padding:5px 12px;" onclick="startRename(${i})">Rename</button>
        <button class="btn btn-red" style="padding:5px 12px;" onclick="removeCategory(${i})">Remove</button>`}
    </li>`;
  }).join('');
}

// ── Reorder (drag and drop) ─────────────────────────────────────────
// Drop a row above or below another (whichever half of the row the pointer
// is over). The new order saves at once — no password, like dragging item
// rows — and the item table's category dropdowns follow it. If the save
// fails the list snaps back to the server's order.
let catDragFrom = null;

(function wireCategoryDrag() {
  const ul = document.getElementById('catList');
  if (!ul || CATS_READONLY) return;
  const rowOf = e => e.target.closest && e.target.closest('li[data-cat-index]');
  const clearMarks = () => ul.querySelectorAll('.cat-drop-before,.cat-drop-after')
    .forEach(li => li.classList.remove('cat-drop-before', 'cat-drop-after'));
  const below = (e, li) => { const r = li.getBoundingClientRect(); return e.clientY > r.top + r.height / 2; };

  ul.addEventListener('dragstart', e => {
    const li = rowOf(e);
    if (!li) return;
    catDragFrom = +li.dataset.catIndex;
    li.classList.add('cat-dragging');
    e.dataTransfer.effectAllowed = 'move';
    try { e.dataTransfer.setData('text/plain', CATS[catDragFrom]); } catch (_) {}
  });
  ul.addEventListener('dragover', e => {
    const li = rowOf(e);
    if (catDragFrom === null || !li) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    clearMarks();
    li.classList.add(below(e, li) ? 'cat-drop-after' : 'cat-drop-before');
  });
  ul.addEventListener('dragleave', e => { if (!ul.contains(e.relatedTarget)) clearMarks(); });
  ul.addEventListener('drop', e => {
    const li = rowOf(e);
    if (catDragFrom === null || !li) return;
    e.preventDefault();
    let to = +li.dataset.catIndex + (below(e, li) ? 1 : 0);
    const from = catDragFrom;
    catDragFrom = null;
    clearMarks();
    if (to > from) to--;               // the row leaves its old slot first
    if (to === from) { renderCategories(); return; }
    const before = CATS.slice();
    const moved = CATS.splice(from, 1)[0];
    CATS.splice(to, 0, moved);
    groupItems();                      // the table follows the new category order
    renderTable();                     // redraw the card and the dropdowns now
    postCategory('reorder_categories', '', { order: JSON.stringify(CATS) })
      .then(() => showToast('✅ Category order saved.'))
      .catch(err => {
        CATS = before;
        groupItems();
        renderTable();
        showToast('⚠ ' + err.message);
      });
  });
  ul.addEventListener('dragend', () => {
    catDragFrom = null;
    clearMarks();
    ul.querySelectorAll('.cat-dragging').forEach(li => li.classList.remove('cat-dragging'));
  });
})();

// ── Rename ──────────────────────────────────────────────────────────
// Rename turns the row's name into a text box; Save (or Enter) writes at once
// (administrator only: the server refuses a supervisor session). The items in the category and
// past orders filed under it take the new name on the server; the table here
// is relabelled in place so unsaved item edits survive.
let renamingCat = -1;  // index into CATS of the row being renamed, or -1

function startRename(i) {
  renamingCat = i;
  renderCategories();
  const inp = document.getElementById('catRenameInput');
  if (inp) { inp.focus(); inp.select(); }
}

function cancelRename() {
  renamingCat = -1;
  renderCategories();
}

function renameCategory(i) {
  const oldName = CATS[i];
  const inp = document.getElementById('catRenameInput');
  if (oldName === undefined || !inp) return;
  const newName = inp.value.trim().replace(/\s+/g, ' ');
  if (!newName) { inp.focus(); return; }
  if (newName.toUpperCase() === oldName) { cancelRename(); return; }
  const clash = CATS.find(c => sameCat(c, newName) && !sameCat(c, oldName));
  if (clash) {
    showToast('⚠ There is already a category named ' + clash + '.');
    inp.select();
    return;
  }
  (async function() {
    try {
      const data = await postCategory('rename_category', oldName, { new_name: newName }, function(stored) {
        // Relabel the table (and the saved baseline, so the rename doesn't
        // count as an unsaved item edit) before it is redrawn.
        const relabel = o => { if (sameCat(o.category, oldName)) o.category = stored; };
        items.forEach(relabel);
        savedItems.forEach(relabel);
        renamingCat = -1;
      });
      showToast('✅ Category ' + oldName + ' renamed to ' + data.name + '.');
    } catch (e) {
      showToast('⚠ ' + e.message);
    }
  })();
}

// beforeRedraw(name), when given, runs with the server's stored name after a
// successful write and before the table and card are redrawn.
async function postCategory(action, name, extra, beforeRedraw) {
  const res  = await fetch('admin.php', {
    method: 'POST',
    body: new URLSearchParams(Object.assign({ action: action, name: name }, extra || {}))
  });
  const data = await res.json();
  if (!data.success) throw new Error(data.error || 'Request failed');
  CATS = data.categories || [];
  // Any open rename box points at a row index the new list may have moved.
  renamingCat = -1;
  if (beforeRedraw) beforeRedraw(data.name);
  // Redraw from the in-page items so unsaved item edits survive.
  groupItems();
  renderTable();
  return data;
}

async function addCategory() {
  const input = document.getElementById('newCatName');
  const name  = input.value.trim().replace(/\s+/g, ' ');
  if (!name) { input.focus(); return; }
  if (CATS.some(c => sameCat(c, name))) {
    showToast('⚠ There is already a category named ' + name.toUpperCase() + '.');
    input.select();
    return;
  }
  try {
    const data = await postCategory('add_category', name);
    input.value = '';
    showToast('✅ Category ' + data.name + ' added.');
  } catch (e) {
    showToast('⚠ ' + e.message);
  }
  input.focus();
}

// A category in use can't go: its items would point at a name the dropdown no
// longer offers. The server checks the saved items again, so a category whose
// items were moved here but not yet saved is refused there with its own message.
function removeCategory(i) {
  const name = CATS[i];
  if (name === undefined) return;
  const n = itemsInCategory(name);
  if (n > 0) {
    alert(n + (n===1 ? ' item in the table still uses ' : ' items in the table still use ') + name + '. '
        + 'Move ' + (n===1?'it':'them') + ' to another category or remove '
        + (n===1?'it':'them') + ', click Save All Changes, then remove the category.');
    return;
  }
  if (!confirm('Remove the category ' + name + '? It is removed at once.')) return;
  (async function() {
    try {
      await postCategory('remove_category', name);
      showToast('✅ Category ' + name + ' removed.');
    } catch (e) {
      showToast('⚠ ' + e.message);
    }
  })();
}

// A row added with + Add Item stays visible whatever the filter says until
// Save All Changes, so the new row can be seen and set up.
function filterItems(term) {
  var q = term.trim().toLowerCase();
  document.querySelectorAll('#itemsTbody tr').forEach(function(row) {
    if (!q || row.hasAttribute('data-new')) {
      row.style.display = '';
    } else {
      var name = row.getAttribute('data-item-name') || '';
      row.style.display = name.includes(q) ? '' : 'none';
    }
  });
}

// ── + Add Item ───────────────────────────────────────────────────────
// Edits, additions and removals only change the table in the page. Nothing
// reaches the database until Save All Changes (see saveItems).

// Names compare ignoring capitals and spacing, as the server does.
function normName(n) { return String(n || '').trim().replace(/\s+/g, ' ').toLowerCase(); }

// True when an inventory Generic Name matches the item (or, for a sized item,
// any "Name Size" of it). A row that fails is flagged "Not in inventory": the
// delivery menus can't offer it. Rows added from inventory pass by definition.
var inventoryKeys = null;   // var, built on first use: renderTable() can run before this line
function inInventory(o) {
  if (!inventoryKeys) inventoryKeys = new Set(INVENTORY_NAMES.map(normName));
  if (o.isNew || !inventoryKeys.size) return true;
  const base = normName(o.item_name);
  if (inventoryKeys.has(base)) return true;
  return String(o.size_options || '').split(',').map(s => s.trim()).filter(Boolean)
    .some(sz => inventoryKeys.has(normName(base + ' ' + sz)));
}

// Inventory Generic Names not yet on the item list (unsaved rows included).
// A sized item covers "Name Size" too: Diapers with sizes Small,Large covers
// "Diapers Small" and "Diapers Large".
function availableInventoryNames() {
  const taken = new Set();
  items.forEach(o => {
    const base = normName(o.item_name);
    taken.add(base);
    String(o.size_options || '').split(',').map(s => s.trim()).filter(Boolean)
      .forEach(sz => taken.add(normName(base + ' ' + sz)));
  });
  return INVENTORY_NAMES.filter(n => !taken.has(normName(n)));
}

function addRow() {
  const avail = availableInventoryNames();
  document.getElementById('addFilter').value = '';
  document.getElementById('addOn').checked = false;
  document.getElementById('addError').textContent = '';
  document.getElementById('addCat').innerHTML =
    '<option value="" selected disabled>Choose…</option>' +
    CATS.map(c => `<option value="${escHtml(c)}">${escHtml(c)}</option>`).join('');
  addFilterList();
  document.getElementById('addOverlay').classList.add('open');
  setTimeout(() => document.getElementById('addFilter').focus(), 50);
}

// Rebuild the name list from the filter, selecting the first match.
function addFilterList() {
  const q = normName(document.getElementById('addFilter').value);
  const avail = availableInventoryNames();
  const shown = avail.filter(n => !q || normName(n).includes(q));
  const sel = document.getElementById('addName');
  sel.innerHTML = shown.map(n => `<option value="${escHtml(n)}">${escHtml(n)}</option>`).join('');
  if (shown.length) sel.selectedIndex = 0;
  const empty = document.getElementById('addEmpty');
  sel.style.display = shown.length ? '' : 'none';
  empty.style.display = shown.length ? 'none' : '';
  empty.textContent = !INVENTORY_NAMES.length ? 'No Generic Names were found in inventory.'
    : !avail.length ? 'Every Generic Name in inventory is already on the item list.'
    : 'No Generic Name matches "' + document.getElementById('addFilter').value.trim() + '".';
}

// Arrow keys in the filter move through the list; Enter adds.
function addFilterKey(e) {
  const sel = document.getElementById('addName');
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault();
    const n = sel.options.length;
    if (!n) return;
    sel.selectedIndex = Math.max(0, Math.min(n - 1, sel.selectedIndex + (e.key === 'ArrowDown' ? 1 : -1)));
  } else if (e.key === 'Enter') {
    e.preventDefault();
    addConfirm();
  } else if (e.key === 'Escape') {
    addClose();
  }
}

function addClose() { document.getElementById('addOverlay').classList.remove('open'); }

function addConfirm() {
  const sel  = document.getElementById('addName');
  const name = sel.value;
  const cat  = document.getElementById('addCat').value;
  const on   = document.getElementById('addOn').checked;
  const err  = document.getElementById('addError');
  if (!name) { err.textContent = 'Choose a Generic Name from the list.'; return; }
  if (!cat) { err.textContent = 'Choose a category for ' + name + '.'; document.getElementById('addCat').focus(); return; }
  const added = { category:cat, item_name:name, has_detail:0, detail_label:'', size_options:'', family_factor:0.10,
                  active:on ? 1 : 0, unavailable:0, use_adults:0, use_children:0, sort_order:items.length, isNew:true };
  items.push(added);
  groupItems(added);                   // at the end of its category's group
  addClose();
  renderTable();
  const last = document.getElementById('row_' + items.indexOf(added));
  if (last) { last.classList.add('row-added'); last.scrollIntoView({ block:'center' }); }
  showToast('➕ ' + name + ' added. Click Save All Changes to keep it.');
}

document.getElementById('addOverlay').addEventListener('click', function(e) {
  if (e.target === this) addClose();
});

function setField(el, i, field) {
  items[i][field] = field === 'family_factor' ? (parseFloat(el.value) || 1) : el.value;
  if (field === 'category') {
    // The row moves to the end of its new category's group.
    const item = items[i];
    groupItems(item);
    renderTable();
    const row = document.getElementById('row_' + items.indexOf(item));
    if (row) row.scrollIntoView({ block:'nearest' });
  }
}

function setCheckbox(el, i, field) {
  items[i][field] = el.checked ? 1 : 0;
  // Subtype? shows/hides the label and selections inputs, so re-render
  if (field === 'has_detail') renderTable();
}

// A ✕ sits on every row and takes the row out of view at once, so a stray
// click gets a plain confirmation.
function removeRow(i) {
  if (!confirm('Remove "' + (items[i].item_name || 'this item') + '"? It is deleted when you click Save All Changes.')) return;
  items.splice(i, 1);
  renderTable();
}

function toggleActive(i) {
  items[i].active = (items[i].active==1||items[i].active===true) ? 0 : 1;
  renderTable();
}

// Drag-to-reorder
// Drag-to-reorder moves an item within its own category only: the table is
// grouped by category (see groupItems), so a row dropped among another
// category's rows would jump back on the next load. While dragging, the other
// categories' rows are dimmed; to move an item to one, change its Category.
function dragStart(e, i) {
  dragSrc = i;
  e.currentTarget.classList.add('row-dragging');
  document.querySelectorAll('#itemsTbody tr').forEach((tr, k) => {
    if (items[k] && !sameCat(items[k].category, items[i].category)) tr.classList.add('drag-other');
  });
}
function dragOver(e, i)  { e.preventDefault(); }
function dragDrop(e, i)  {
  e.preventDefault();
  if (dragSrc === null || dragSrc === i) return;
  if (!sameCat(items[dragSrc].category, items[i].category)) {
    const cat = String(items[dragSrc].category||'').trim();
    showToast('⚠ Drag ' + items[dragSrc].item_name + ' within ' + (cat || 'the items with no category')
              + '. To move it to another category, change its Category.');
    return;
  }
  const moved = items.splice(dragSrc, 1)[0];
  items.splice(i, 0, moved);
  renderTable();
}
function dragEnd(e) {
  e.currentTarget.classList.remove('row-dragging');
  document.querySelectorAll('#itemsTbody tr.drag-other').forEach(tr => tr.classList.remove('drag-other'));
  dragSrc = null;
}

function saveItems() {
  // Validate
  for (let i=0; i<items.length; i++) {
    if (!items[i].item_name.trim()) {
      alert('Item name cannot be empty (row '+(i+1)+')');
      return;
    }
    // An item with On unticked may wait without a category: items ticked
    // Deliverable on the Inventory page arrive that way. One the order form
    // shows needs a category to be listed under.
    const on = items[i].active == 1 || items[i].active === true;
    if (on && !String(items[i].category||'').trim()) {
      alert(ITEMS_LIMITED
        ? '"' + items[i].item_name + '" (row '+(i+1)+') has no category yet, so it can\'t be turned On. The administrator needs to choose one first.'
        : 'Choose a category for "' + items[i].item_name + '" (row '+(i+1)+') before turning it On.');
      return;
    }
  }
  // No password here: only a signed-in session reaches this page, and the
  // server (api.php save_config) checks what that session may change -- the
  // administrator anything, a supervisor only On and Unavailable.
  writeItems();
}

async function writeItems() {
  try {
    const res  = await fetch('../api.php?action=save_config', {
      method: 'POST',
      headers: {'Content-Type':'application/json'},
      // known_ids: the items this page loaded. The server deletes only those
      // that are gone from the table, so an item added since (by ticking
      // Deliverable on the Inventory page) isn't wiped by this save.
      body: JSON.stringify({ items, known_ids: savedItems.map(o => o.id) })
    });
    const data = await res.json();
    if (!data.success) throw new Error(data.error);
    showToast('✅ Items saved successfully!');
    await loadItems();
  } catch(e) {
    showToast('⚠ Save failed: ' + e.message);
  }
}

function escHtml(str) {
  return String(str||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

let toastTimer;
function showToast(msg) {
  const t = document.getElementById('toast');
  t.textContent = msg;
  t.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove('show'), 3500);
}

loadItems();
</script>

<footer style="text-align:center; padding:24px 16px; font-size:.78rem; color:#999; border-top:1px solid var(--border); margin-top:40px;">
  &copy; 2026 <strong>Chromagic Development</strong> &mdash;
  <strong>Bruce Alexander</strong>.
  Released under the
  <a href="../../LICENSE" style="color:var(--brown); text-decoration:none;">MIT License</a>.
</footer>

</body>
</html>
