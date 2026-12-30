<?php
// App-level settings: OpenAI key, default lead time, safety Z, velocity window.
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../event/event_types.php'; // event-type helpers
require_once __DIR__ . '/../delivery/db.php';       // delivery group/city helpers
require_once __DIR__ . '/../reports/order_report/report_lib.php'; // OP_ALERT_EMAIL_MIN_HOURS
require_once __DIR__ . '/../mailer.php';                          // op_split_recipients()
requireLogin();
$db = getDB();

// A supervisor session (Settings -> Supervisor Password) reaches every page an
// administrator does, but on THIS page it may only set the primary Public IPv4 Address
// and the Tare — the two things that change with the room and the scale rather
// than with how the pantry itself is configured. Everything else renders
// read-only, and the POST guard below refuses every other action so the lock
// doesn't depend on the browser honoring it.
$isSupervisor = fpIsSupervisor();

$msg = null;
$sysSaved = null;
$sysError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['fs_action'] ?? '';
    if ($isSupervisor && $action !== 'save_ip' && $action !== 'save_tare') {
        // The only two things a supervisor may change here. Note this also
        // catches the unnamed fall-through action at the end of the chain,
        // which is what saves the OpenAI key and the par-level defaults.
        $sysError = 'Supervisor access: only the primary Public IPv4 Address and the Tare can be changed on this page.';
    } elseif ($action === 'save_pantry_info') {
        // Food Pantry Name + optional logo upload. The name is saved
        // regardless; the logo is only replaced when a file is supplied.
        $name = trim((string)($_POST['food_pantry_name'] ?? ''));
        if (strlen($name) > 120) $name = substr($name, 0, 120);
        setSetting('food_pantry_name', $name);

        $logoMsg = '';
        if (!empty($_FILES['logo']['name'])) {
            $f = $_FILES['logo'];
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $sysError = 'Logo upload failed (code ' . (int)($f['error'] ?? -1) . ').';
            } elseif (!is_uploaded_file($f['tmp_name'])) {
                $sysError = 'Logo upload rejected.';
            } elseif (($f['size'] ?? 0) > 5 * 1024 * 1024) {
                $sysError = 'Logo is larger than 5 MB.';
            } else {
                // Confirm it's actually an image before overwriting logo.jpg.
                $info = @getimagesize($f['tmp_name']);
                if ($info === false) {
                    $sysError = 'That file is not a recognizable image.';
                } elseif (!move_uploaded_file($f['tmp_name'], __DIR__ . '/../logo.jpg')) {
                    $sysError = 'Could not save the new logo (check folder permissions).';
                } else {
                    $logoMsg = ' New logo uploaded.';
                }
            }
        }
        if ($sysError === null) {
            $sysSaved = 'Food pantry information saved.' . $logoMsg;
        }
    } elseif ($action === 'save_ip') {
        // The primary address — the one a supervisor may re-point at today's
        // WiFi. Deliberately its own action so the supervisor guard above can
        // let this through while refusing the extras below.
        $ip = trim($_POST['allowed_ip'] ?? '');
        if ($isSupervisor && $ip === '') {
            // Blank removes the address from the gate, and with the extras
            // blank too it turns the gate off. Re-pointing it is a supervisor's
            // job; removing it is the administrator's.
            $sysError = 'Enter an IP address. Only the administrator can leave it blank, '
                      . 'because that can turn off the network restriction.';
        } else {
            setSetting('allowed_ip', $ip);
            $sysSaved = 'IP address updated.';
        }
    } elseif ($action === 'save_ip_extra') {
        // The two optional extras (a backup line, a second site). Administrator
        // only: this action is NOT in the supervisor whitelist above, so a
        // supervisor posting it lands on the refusal. Blanks are stored as
        // blanks and simply drop out of the gate — see fpAllowedIPs().
        foreach (['allowed_ip2', 'allowed_ip3'] as $ipKey) {
            setSetting($ipKey, trim($_POST[$ipKey] ?? ''));
        }
        $sysSaved = 'Additional IP addresses updated.';
    } elseif ($action === 'save_access_schedule') {
        // Weekly allowed-hours window. Persisted as one JSON blob; the gate
        // helpers in auth.php (fpAccessSchedule / fpAccessTimeAllowed) read
        // it back. Times are normalized to HH:MM; an unparseable value
        // becomes '' which the gate treats as "no window that day".
        $enabled  = isset($_POST['schedule_enabled']) ? 1 : 0;
        $startArr = $_POST['day_start'] ?? [];
        $endArr   = $_POST['day_end']   ?? [];
        $onArr    = $_POST['day_on']    ?? [];
        $days = [];
        for ($w = 0; $w <= 6; $w++) {
            $days[(string)$w] = [
                'on'    => isset($onArr[$w]) ? 1 : 0,
                'start' => fpNormalizeTime((string)($startArr[$w] ?? '')),
                'end'   => fpNormalizeTime((string)($endArr[$w] ?? '')),
            ];
        }
        setSetting('access_schedule', json_encode(['enabled' => $enabled, 'days' => $days]));
        $sysSaved = 'Allowed-hours schedule updated.';
    } elseif ($action === 'save_admin_password') {
        // The email always saves. The password only changes when both fields
        // are filled (leave them blank to update just the email). The email
        // field accepts several addresses separated by commas or semicolons;
        // reminders go to all of them. Stored normalized as a comma list.
        $email = trim($_POST['admin_email'] ?? '');
        $parts = op_split_recipients($email);
        if ($email !== '' && (!empty($parts['invalid']) || empty($parts['valid']))) {
            $bad = !empty($parts['invalid']) ? $parts['invalid'] : [$email];
            $sysError = 'These email addresses are not valid: ' . implode(', ', $bad);
        } else {
            setSetting('admin_email', implode(', ', $parts['valid']));
            $newPw     = trim($_POST['new_password']     ?? '');
            $confirmPw = trim($_POST['confirm_password'] ?? '');
            $currentPw = trim($_POST['current_password'] ?? '');
            if ($newPw === '' && $confirmPw === '') {
                $sysSaved = 'Administrator email saved.';
            } elseif ($newPw !== $confirmPw) {
                $sysError = 'Passwords do not match.';
            } elseif (!fpVerifyAdminPassword($currentPw, (string)(setting('admin_password', 'admin') ?? 'admin'))) {
                // Rotating the shared admin password requires proving knowledge
                // of the current one, so a walk-up at an unattended session (or
                // a stolen auth cookie) can't silently change the password and
                // lock everyone else out.
                $sysError = 'The current password is incorrect. Your password was not changed.';
            } else {
                // Store a one-way hash, never the plaintext. The session cookie
                // token derives from the stored value (the hash), so set it from
                // the hash to keep the current session valid after rotation.
                $pwHash = fpHashAdminPassword($newPw);
                setSetting('admin_password', $pwHash);
                fpSetAuthCookie($pwHash, FP_COOKIE_TTL);
                $sysSaved = 'Administrator email address and password updated.';
            }
        }
    } elseif ($action === 'save_supervisor_password' || $action === 'remove_supervisor_password') {
        // Setting or clearing the supervisor password is an administrator act,
        // so it takes the CURRENT ADMINISTRATOR password — not the supervisor
        // one. That keeps a supervisor (or a walk-up at an unattended admin
        // session) from minting or moving a second key to the building.
        $adminStored = (string)(setting('admin_password', 'admin') ?? 'admin');
        $curAdmin    = trim((string)($_POST['sup_admin_password'] ?? ''));
        if (!fpVerifyAdminPassword($curAdmin, $adminStored)) {
            $sysError = 'The administrator password is incorrect. The supervisor password was not changed.';
        } elseif ($action === 'remove_supervisor_password') {
            setSetting('supervisor_password', '');
            $sysSaved = 'Supervisor password removed. Supervisor logins are now turned off.';
        } else {
            $newSup  = trim((string)($_POST['supervisor_new_password'] ?? ''));
            $confSup = trim((string)($_POST['supervisor_confirm_password'] ?? ''));
            if ($newSup === '' || $confSup === '') {
                $sysError = 'Enter the new supervisor password in both boxes.';
            } elseif ($newSup !== $confSup) {
                $sysError = 'Supervisor passwords do not match.';
            } elseif (fpVerifyAdminPassword($newSup, $adminStored)) {
                // Logins test the admin password first, so an identical
                // supervisor password would just be an admin login — the
                // restricted role would be unreachable.
                $sysError = 'The supervisor password must be different from the administrator password.';
            } else {
                // Stored as a one-way hash, like the admin password. Any
                // supervisor currently signed in is logged out by the change,
                // because the cookie token derives from this stored value.
                setSetting('supervisor_password', fpHashAdminPassword($newSup));
                $sysSaved = 'Supervisor password saved.';
            }
        }
    } elseif ($action === 'save_smtp') {
        // Outbound-email transport for reorder reminders. Leaving SMTP Host
        // blank makes op_send_mail() fall back to PHP mail(). The recipient
        // address lives in the Administrator Email Address & Password card (admin_email)
        // and is intentionally NOT touched here.
        setSetting('smtp_host',      trim($_POST['smtp_host'] ?? ''));
        setSetting('smtp_port',      trim($_POST['smtp_port'] ?? ''));
        $sec = $_POST['smtp_security'] ?? 'tls';
        setSetting('smtp_security',  in_array($sec, ['', 'ssl', 'tls'], true) ? $sec : 'tls');
        setSetting('smtp_user',      trim($_POST['smtp_user'] ?? ''));
        // Only overwrite the stored password when a new one is typed, so
        // re-saving the form doesn't wipe it (the field renders blank).
        $pw = (string)($_POST['smtp_pass'] ?? '');
        if ($pw !== '') setSetting('smtp_pass', $pw);
        setSetting('smtp_from',      trim($_POST['smtp_from'] ?? ''));
        setSetting('smtp_from_name', trim($_POST['smtp_from_name'] ?? ''));
        setSetting('smtp_insecure',  isset($_POST['smtp_insecure']) ? '1' : '0');
        $sysSaved = 'Email notification settings saved.';
    } elseif ($action === 'add_event_type') {
        $t = trim((string)($_POST['event_name'] ?? ''));
        if ($t !== '' && mb_strlen($t) > 40) $t = mb_substr($t, 0, 40);
        if ($t === '') {
            $sysError = 'Enter an event name.';
        } elseif (in_array($t, eventTypes(), true)) {
            $sysError = 'That event already exists.';
        } else {
            $types = eventTypes(); $types[] = $t; setEventTypes($types);
            $sysSaved = 'Event added.';
        }
    } elseif ($action === 'remove_event_type') {
        $t = (string)($_POST['event_name'] ?? '');
        $types = array_values(array_filter(eventTypes(), function ($x) use ($t) { return $x !== $t; }));
        if ($types === []) { $sysError = 'At least one event is required.'; }
        else { setEventTypes($types); $sysSaved = 'Event removed.'; }
    } elseif ($action === 'add_group') {
        $g = trim((string)($_POST['group_name'] ?? ''));
        if ($g !== '' && mb_strlen($g) > 20) $g = mb_substr($g, 0, 20);
        if ($g === '') {
            $sysError = 'Enter a group name.';
        } elseif (in_array($g, deliveryGroups(), true)) {
            $sysError = 'That group already exists.';
        } else {
            $groups = deliveryGroups(); $groups[] = $g; setDeliveryGroups($groups);
            $sysSaved = 'Group added.';
        }
    } elseif ($action === 'remove_group') {
        $g = (string)($_POST['group_name'] ?? '');
        $groups = array_values(array_filter(deliveryGroups(), function ($x) use ($g) { return $x !== $g; }));
        if ($groups === []) {
            $sysError = 'At least one group is required.';
        } else {
            setDeliveryGroups($groups);
            $map = deliveryGroupCities();
            if (isset($map[$g])) { unset($map[$g]); setDeliveryGroupCities($map); }
            $sysSaved = 'Group removed. Existing clients keep their group.';
        }
    } elseif ($action === 'add_city') {
        $c = trim((string)($_POST['city_name'] ?? ''));
        if ($c !== '' && mb_strlen($c) > 40) $c = mb_substr($c, 0, 40);
        if ($c === '') {
            $sysError = 'Enter a city name.';
        } elseif (in_array($c, deliveryCities(), true)) {
            $sysError = 'That city already exists.';
        } else {
            $cs = deliveryCities(); $cs[] = $c; setDeliveryCities($cs);
            $sysSaved = 'City added.';
        }
    } elseif ($action === 'remove_city') {
        $c = (string)($_POST['city_name'] ?? '');
        $cs = array_values(array_filter(deliveryCities(), function ($x) use ($c) { return $x !== $c; }));
        if ($cs === []) {
            $sysError = 'At least one city is required.';
        } else {
            setDeliveryCities($cs);
            $map = deliveryGroupCities();
            $changed = false;
            foreach ($map as $g => $list) {
                $new = array_values(array_filter($list, function ($x) use ($c) { return $x !== $c; }));
                if ($new !== $list) { $map[$g] = $new; $changed = true; }
            }
            if ($changed) setDeliveryGroupCities($map);
            $sysSaved = 'City removed. Existing clients keep their city.';
        }
    } elseif ($action === 'save_group_cities') {
        $posted = $_POST['map'] ?? [];
        $cs = deliveryCities();
        $map = [];
        foreach (deliveryGroups() as $g) {
            $sel = (is_array($posted) && isset($posted[$g]) && is_array($posted[$g])) ? $posted[$g] : [];
            $map[$g] = array_values(array_intersect($cs, $sel));
        }
        setDeliveryGroupCities($map);
        $sysSaved = 'Group–city mapping saved.';
    } elseif ($action === 'save_tare') {
        // Tare (in ounces) subtracted from each produce weight entered on the
        // scan pages. Stored as a non-negative number; blank/invalid → 0.
        $t = trim((string)($_POST['tare_oz'] ?? ''));
        $tareOz = (is_numeric($t) && (float)$t > 0) ? (float)$t : 0.0;
        setSetting('tare_oz', (string)$tareOz);
        $sysSaved = 'Tare weight saved.';
    } elseif ($action === 'save_ignore_unknown') {
        // What the scan station does with a UPC that neither the lookup cache
        // nor Open Food Facts can name. Off: it opens the "Identify this item"
        // window and waits for a generic name. On: it says the item can be
        // skipped and records nothing — what a pantry wants during a donation
        // run of goods it will never order by UPC.
        setSetting('ignore_unknown_items', isset($_POST['ignore_unknown_items']) ? '1' : '0');
        $sysSaved = 'Unknown-item handling saved.';
    } elseif ($action === 'save_delivery_ignore_stock') {
        // Whether the delivery menus need stock. Off: an item is offered only
        // while its inventory count is above zero. On: every Deliverable
        // inventory item is offered whatever its count (deliveryIgnoresStock
        // in delivery/db.php).
        setSetting('delivery_ignore_stock', isset($_POST['delivery_ignore_stock']) ? '1' : '0');
        $sysSaved = 'Delivery stock requirement saved.';
    } else {
        // Free-text fields: stored as typed.
        foreach (['openai_api_key', 'openai_model'] as $k) {
            if (isset($_POST[$k])) setSetting($k, trim((string)$_POST[$k]));
        }

        // Par-level numerics. The inputs' min/max attributes are client-side only,
        // so anything reaching here has to be checked again: these feed the demand
        // model directly, and a bad value degrades it silently rather than erroring.
        // A non-numeric safety_z casts to 0.0 in report_lib and wipes out every
        // safety stock; a negative one inverts the buffer. Out-of-range values are
        // clamped, unparseable ones leave the stored setting alone and are named in
        // the banner so a typo can't quietly change how the pantry orders.
        $numeric = [
            'default_lead_time' => ['min' => 1.0, 'max' => 365.0, 'int' => true,  'label' => 'Default Lead Time'],
            'safety_z'          => ['min' => 0.0, 'max' => 4.0,   'int' => false, 'label' => 'Safety Stock Z'],
            'velocity_window'   => ['min' => 7.0, 'max' => 365.0, 'int' => true,  'label' => 'Velocity Window'],
            // 0 is meaningful here rather than merely permitted: it's how the
            // capacity check is turned off. The Order Report still totals the
            // cubic feet, it just has nothing to compare them against.
            'max_storage_crates'=> ['min' => 0.0, 'max' => 100000.0, 'int' => true, 'label' => 'Max Storage (cu ft)'],
        ];
        $rejected = [];
        foreach ($numeric as $k => $spec) {
            if (!isset($_POST[$k])) continue;
            $raw = trim((string)$_POST[$k]);
            if (!is_numeric($raw)) { $rejected[] = $spec['label']; continue; }
            $v = max($spec['min'], min($spec['max'], (float)$raw));
            setSetting($k, $spec['int'] ? (string)(int)round($v) : (string)$v);
        }

        // Demand History Start: blank clears it (the model learns from all
        // history); otherwise it must be a real calendar date. A malformed
        // value is refused rather than stored, since forecast.php would
        // silently read it as blank and the admin would think it had applied.
        if (isset($_POST['demand_history_start'])) {
            $raw = trim((string)$_POST['demand_history_start']);
            $d = $raw === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
            if ($raw === '') {
                setSetting('demand_history_start', '');
            } elseif ($d !== false && $d->format('Y-m-d') === $raw) {
                setSetting('demand_history_start', $raw);
            } else {
                $badDate = true;
            }
        }

        $msg = 'Settings saved';
        $why = [];
        if ($rejected) {
            $why[] = implode(' and ', $rejected) . ' — not a number';
        }
        if (!empty($badDate)) {
            $why[] = 'Demand History Start — not a valid date';
        }
        $msg .= $why ? ', except ' . implode('; ', $why) . ', left unchanged.' : '.';
    }
}

$pantryName = setting('food_pantry_name', '') ?? '';
$logoFile   = __DIR__ . '/../logo.jpg';
$logoVer    = is_file($logoFile) ? ('?v=' . filemtime($logoFile)) : '';

$allowedIp  = setting('allowed_ip', '') ?? '';
$allowedIp2 = setting('allowed_ip2', '') ?? '';
$allowedIp3 = setting('allowed_ip3', '') ?? '';
$schedule  = fpAccessSchedule();
$dayNames  = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
$nowDow    = (int)date('w');
$nowHm     = date('H:i');

$key      = setting('openai_api_key', '');
$model    = setting('openai_model', 'gpt-4o-mini');
$lt       = setting('default_lead_time', '14');
$z        = setting('safety_z', '1.65');
$vw       = setting('velocity_window', '30');
$maxCr    = setting('max_storage_crates', '0');
$histFrom = setting('demand_history_start', '') ?? '';
$lastErr  = setting('last_openai_error', '');
$hasCurl  = function_exists('curl_init');
$tareOz   = setting('tare_oz', '0');
$ignoreUnknown = (setting('ignore_unknown_items', '0') ?? '0') === '1';
$deliveryIgnoreStock = (setting('delivery_ignore_stock', '0') ?? '0') === '1';

$supervisorSet = fpSupervisorEnabled();

// Administrator email + outbound-email (SMTP) settings.
$adminEmail   = setting('admin_email', '') ?? '';
$smtpHost     = setting('smtp_host', '') ?? '';
$smtpPort     = setting('smtp_port', '') ?? '';
$smtpSecurity = setting('smtp_security', 'tls') ?? 'tls';
$smtpUser     = setting('smtp_user', '') ?? '';
$smtpHasPass  = (setting('smtp_pass', '') ?? '') !== '';
$smtpFrom     = setting('smtp_from', '') ?? '';
$smtpFromName = setting('smtp_from_name', '') ?? '';
$smtpInsecure = (setting('smtp_insecure', '0') ?? '0') === '1';

// Management lists for the Manage Events / Groups / Cities sections.
$eventTypeList = eventTypes();
$groupList     = deliveryGroups();
$cityList      = deliveryCities();
$groupCities   = deliveryGroupCities();

renderHead('Settings');
renderNav('settings');
?>
<div class="container">
  <?php if ($msg): ?><div class="banner success">✅ <?= htmlspecialchars($msg) ?></div><?php endif; ?>

  <?php if ($isSupervisor): ?>
    <div class="banner warn">
      <div style="font-size:1.2rem;">🔑</div>
      <div>
        <strong>Supervisor sign-in — this page is nearly all read-only.</strong>
        You can set the primary <strong>Public IPv4 Address</strong> under
        Secure Network Access (the <em>Use My Current IP</em> and <em>Set IP
        Address</em> buttons) and the <strong>Tare</strong>; every other
        setting here is shown for reference only. Sign in with the
        administrator password to change them.
      </div>
    </div>
  <?php endif; ?>

  <!-- Security status. The admin password is always one-way hashed. The OpenAI
       key, allowed IP, and client address/city/phones/notes are encrypted at rest with
       libsodium — but only when the PHP `sodium` extension is present (7.2+). -->
  <?php if (!fsCryptoAvailable()): ?>
    <div class="banner warn">
      <div style="font-size:1.2rem;">🔓</div>
      <div>
        <strong>Field encryption is OFF.</strong> The PHP <code>sodium</code>
        extension isn't available, so the OpenAI key, allowed IP, and client
        address/city/phones/notes are stored as <em>plain text</em>. (The admin password
        is one-way hashed regardless, so it's protected either way.) Switch this
        site to <strong>PHP 7.2 or newer</strong> (cPanel → “Select PHP Version”)
        to turn on field encryption — existing values are encrypted automatically
        on the next page load.
      </div>
    </div>
  <?php endif; ?>

  <!-- ── Food Pantry Information ───────────────────────────────── -->
  <?php if ($sysSaved): ?>
    <div class="banner success">✅ <?= htmlspecialchars($sysSaved) ?></div>
  <?php elseif ($sysError): ?>
    <div class="banner error">⚠ <?= htmlspecialchars($sysError) ?></div>
  <?php endif; ?>

  <div class="card">
    <h2>Food Pantry Information</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Your pantry's name appears in places like the order email subject. The
      logo shows in the header on every page.
    </p>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="fs_action" value="save_pantry_info">
      <div style="margin-bottom:14px;">
        <label for="food_pantry_name">Food Pantry Name</label>
        <input type="text" id="food_pantry_name" name="food_pantry_name"
               value="<?= htmlspecialchars($pantryName) ?>"
               placeholder="e.g. Footprints Food Pantry">
      </div>
      <div style="margin-bottom:14px;">
        <label for="logo">Logo</label>
        <div style="display:flex; align-items:center; gap:16px; flex-wrap:wrap;">
          <img src="../logo.jpg<?= $logoVer ?>" alt="Current logo"
               style="height:56px; border:1px solid var(--border); border-radius:6px; background:#fff; padding:4px;">
          <input type="file" id="logo" name="logo" accept="image/*" style="flex:1 1 240px;">
        </div>
        <p style="font-size:.75rem; color:#777; margin-top:6px;">
          JPG recommended, up to 5 MB. Leave empty to keep the current logo.
        </p>
      </div>
      <button type="submit" class="btn btn-primary">Save Food Pantry Info</button>
    </form>
  </div>

  <div class="card">
    <h2>Generic-Name Mapping (OpenAI)</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Used the first time a UPC is scanned, after Open Food Facts returns a
      branded product name. The result is cached forever in the UPC lookup table,
      so this only runs once per new product. If the key is blank, the raw branded
      name is used as the generic and you can clean it up under Lookup Tables.
    </p>
    <?php if ($lastErr): ?>
      <div class="banner error">
        <div style="font-size:1.2rem;">⚠️</div>
        <div><strong>Last OpenAI error:</strong> <?= htmlspecialchars($lastErr) ?></div>
      </div>
    <?php endif; ?>
    <?php if (!$hasCurl): ?>
      <div class="banner warn">
        PHP cURL extension is not loaded — falling back to <code>file_get_contents</code>,
        which often fails on Windows due to missing CA bundle. Enable
        <code>extension=curl</code> in php.ini for reliable OpenAI calls.
      </div>
    <?php endif; ?>

    <form method="post" id="openaiForm">
      <div style="margin-bottom:12px;">
        <label for="key">OpenAI API Key</label>
        <input type="password" id="key" name="openai_api_key" value="<?= htmlspecialchars($key) ?>" placeholder="sk-...">
      </div>
      <div style="margin-bottom:12px;">
        <label for="model">Model</label>
        <input type="text" id="model" name="openai_model" value="<?= htmlspecialchars($model) ?>">
        <p style="font-size:.75rem; color:#777; margin-top:4px;">
          Known good: <code>gpt-4o-mini</code>, <code>gpt-4o</code>, <code>gpt-4.1-mini</code>.
        </p>
      </div>
      <div style="margin-bottom:16px;">
        <button type="button" id="btnTest" class="btn btn-secondary">Test API Key</button>
        <span id="testResult" style="margin-left:10px; font-size:.9rem;"></span>
      </div>

      <h2 style="margin-top:24px;">Par Level Defaults</h2>
      <div class="row">
        <div>
          <label for="lt" title="How many days of demand each order has to cover. Ordering on a fixed schedule with quick delivery: days between orders + days to deliver (weekly, delivered next day = 8). Ordering as needed from a slower supplier: days from placing the order to delivery.">Default Lead Time (days)</label>
          <input type="number" id="lt" name="default_lead_time" min="1" max="365" value="<?= htmlspecialchars($lt) ?>">
        </div>
        <div>
          <label for="z">Safety Stock Z</label>
          <input type="number" id="z" name="safety_z" step="0.01" min="0" max="4" value="<?= htmlspecialchars($z) ?>">
        </div>
        <div>
          <label for="vw">Velocity Window (days)</label>
          <input type="number" id="vw" name="velocity_window" min="7" max="365" value="<?= htmlspecialchars($vw) ?>">
        </div>
        <div>
          <label for="mxc" title="How many cubic feet of storage the pantry can hold. The Order Report adds up the cubic feet an order needs — from each item's Cu Ft/Case on the Inventory page — and warns when the total goes over. 0 turns the check off.">Max Storage (cu ft)</label>
          <input type="number" id="mxc" name="max_storage_crates" min="0" max="100000" value="<?= htmlspecialchars($maxCr) ?>">
        </div>
        <div>
          <label for="dhs" title="The first day of scan history the demand model learns growth, today's level and variability from. Leave blank to use all history.">Demand History Start</label>
          <input type="date" id="dhs" name="demand_history_start" value="<?= htmlspecialchars($histFrom) ?>">
        </div>
      </div>
      <p style="color:#777; font-size:.8rem; margin-top:8px;">
        Common Z values: 1.28 (90%), 1.65 (95%), 2.33 (99%).
      </p>
      <p style="color:#777; font-size:.8rem; margin-top:4px;">
        <strong>Max Storage (cu ft)</strong> is the working capacity — what fits
        with room left to move around, not what fits packed solid. Enter it in
        cubic feet, the same unit used for every item's
        <strong>Cu Ft/Case</strong> on the
        <a href="../inventory/">Inventory</a> page. 0 = no limit, and the Order
        Report just reports the total without warning about it.
      </p>
      <p style="color:#777; font-size:.8rem; margin-top:4px;">
        <strong>Demand History Start</strong> is the first day the Order
        Report's demand model learns from. Set it to the day scanning first
        covered every visit, so weeks when only some visits were scanned don't
        look like growing demand. Each item needs 10 full weeks of history after
        this date before the model fits it; until then the report uses the
        recent average over the Velocity Window. Blank = use all history.
      </p>

      <div style="margin-top:18px;">
        <input type="hidden" name="fs_action" value="save_app_settings">
        <button class="btn btn-primary">Save Settings</button>
      </div>
    </form>
  </div>

  <!-- ── Ignore Unknown Items ──────────────────────── -->
  <div class="card">
    <h2>Ignore Unknown Items</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Normally the station opens the <em>Identify this item</em> window and waits for
      someone to type a generic name when a barcode can't be identified. Turn this on and it instead
      records the item as <strong>“Unidentified”</strong> and moves on — no window, no beep, nothing to
      type. Useful for donated goods the pantry never orders with an unknown barcode. Just put them
      in the bag.
    </p>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      The item still counts: it goes on the household's order and into the reports under the name
      <strong>Unidentified</strong>, so the pantry can see how much of its volume is unlisted stock
      instead of losing it. Turn this back off and the next scan of one of those barcodes opens the
      <em>Identify this item</em> window, where the name you type replaces
      <strong>Unidentified</strong> for that barcode <em>and</em> renames its own past scans. Other
      unidentified barcodes are left alone.
    </p>
    <style>
      /* Sliding switch. Still a plain checkbox underneath — it posts, it takes
         focus and the space bar, and the supervisor read-only script disables
         it — but stretched invisibly over the track so the whole switch is its
         hit area, with the visible parts drawn by the two spans behind it. */
      .switch-row { display: flex; align-items: center; gap: 12px; cursor: pointer;
                    text-transform: none; font-size: .95rem; font-weight: 400;
                    color: #333; margin-bottom: 16px; }
      .switch { position: relative; flex: 0 0 auto; width: 52px; height: 28px; }
      .switch input[type="checkbox"] { position: absolute; top: 0; left: 0;
                    width: 100%; height: 100%; margin: 0; opacity: 0; cursor: pointer; }
      .switch-track { position: absolute; top: 0; left: 0; right: 0; bottom: 0;
                    background: #fff; border: 2px solid var(--border); border-radius: 999px;
                    pointer-events: none; transition: background .18s ease, border-color .18s ease; }
      .switch-track::before { content: ""; position: absolute; top: 2px; left: 2px;
                    width: 20px; height: 20px; border-radius: 50%; background: var(--border);
                    transition: transform .18s ease, background .18s ease; }
      .switch input[type="checkbox"]:checked + .switch-track { background: var(--green); border-color: var(--green); }
      .switch input[type="checkbox"]:checked + .switch-track::before { background: #fff; transform: translateX(24px); }
      .switch input[type="checkbox"]:focus-visible + .switch-track { outline: 2px solid var(--blue); outline-offset: 2px; }
      .switch input[type="checkbox"]:disabled { cursor: not-allowed; }
      .switch input[type="checkbox"]:disabled + .switch-track { opacity: .5; }
      /* Respect a reduced-motion preference: the knob jumps instead of sliding. */
      @media (prefers-reduced-motion: reduce) {
        .switch-track, .switch-track::before { transition: none; }
      }
    </style>
    <form method="post" id="ignoreUnknownForm">
      <input type="hidden" name="fs_action" value="save_ignore_unknown">
      <label class="switch-row" for="ignoreUnknownItems">
        <span class="switch">
          <input type="checkbox" name="ignore_unknown_items" value="1" id="ignoreUnknownItems"
                 <?= $ignoreUnknown ? 'checked' : '' ?>>
          <span class="switch-track" aria-hidden="true"></span>
        </span>
        <span>Skip unidentified items instead of asking for a name</span>
      </label>
      <button type="submit" class="btn btn-primary" id="ignoreUnknownSave">Save Unknown-Item Handling</button>
    </form>
  </div>

  <!-- ── Tare ──────────────────────────────────────────────────── -->
  <div class="card">
    <h2>Tare</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Container weight, in ounces, subtracted from the value entered in the
      “Weight required” window when adding an item to an order. Set to 0 for
      no tare. Weights the scale sends by itself are left alone — the scale is
      zeroed on its own container, so subtracting this again would double-count
      it.
    </p>
    <form method="post" id="tareForm">
      <input type="hidden" name="fs_action" value="save_tare">
      <div class="row" style="align-items:flex-end;">
        <div>
          <label for="tare_oz">Tare (ounces)</label>
          <input type="number" id="tare_oz" name="tare_oz" min="0" step="0.01"
                 value="<?= htmlspecialchars($tareOz) ?>">
        </div>
        <div style="flex:0 0 140px;">
          <label>&nbsp;</label>
          <button type="submit" class="btn btn-primary btn-block">Save Tare</button>
        </div>
      </div>
    </form>
  </div>

  <!-- ── PantryPrep System Configuration ─────────────────────────
       (system save/error banner is rendered once at the top of the page) -->

  <div class="card">
    <h2>🌐 Secure Network Access</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Restricts the PantryPrep order form and FoodScan scanning stations to up to
      three public IPv4 addresses (your pantry's WiFi, plus any backup line or
      second site). Leave them all blank to disable the check.
      Your current detected IP is <strong><?= htmlspecialchars($_SERVER['REMOTE_ADDR'] ?? '') ?></strong>.
    </p>
    <?php $myIp = $_SERVER['REMOTE_ADDR'] ?? ''; ?>
    <!-- The primary address lives in its own form because a supervisor may
         change it; the two extras below are a separate, administrator-only
         form (see the POST guard at the top of this file). -->
    <form method="post" id="ipForm">
      <input type="hidden" name="fs_action" value="save_ip">
      <label for="allowed_ip">Public IPv4 Address</label>
      <div class="row">
        <input type="text" id="allowed_ip" name="allowed_ip"
               value="<?= htmlspecialchars($allowedIp) ?>"
               placeholder="<?= htmlspecialchars($myIp) ?>"
               <?= $isSupervisor ? 'required' : '' ?>
               style="font-family:monospace;">
        <button type="submit" class="btn btn-primary">Set IP Address</button>
        <button type="button" class="btn btn-secondary"
                onclick="document.getElementById('allowed_ip').value='<?= htmlspecialchars($myIp) ?>'">
          Use My Current IP
        </button>
      </div>
    </form>

    <form method="post" id="ipExtraForm" style="margin-top:18px;">
      <input type="hidden" name="fs_action" value="save_ip_extra">
      <?php
      $ipExtras = [
          ['allowed_ip2', 'Additional Public IPv4 Address (optional)', $allowedIp2],
          ['allowed_ip3', 'Additional Public IPv4 Address (optional)', $allowedIp3],
      ];
      foreach ($ipExtras as $i => $f):
          list($fId, $fLabel, $fVal) = $f;
      ?>
        <label for="<?= $fId ?>"<?= $i ? ' style="margin-top:12px;"' : '' ?>><?= htmlspecialchars($fLabel) ?></label>
        <div class="row">
          <input type="text" id="<?= $fId ?>" name="<?= $fId ?>"
                 value="<?= htmlspecialchars($fVal) ?>"
                 placeholder="<?= htmlspecialchars($myIp) ?>"
                 style="font-family:monospace;">
          <button type="button" class="btn btn-secondary" style="flex:0 0 170px;"
                  onclick="document.getElementById('<?= $fId ?>').value='<?= htmlspecialchars($myIp) ?>'">
            Use My Current IP
          </button>
        </div>
      <?php endforeach; ?>
      <div class="row" style="margin-top:14px;">
        <button type="submit" class="btn btn-primary" style="flex:0 0 220px;">Set Additional Addresses</button>
      </div>
    </form>
    <?php if ($isSupervisor): ?>
      <p style="color:#777; font-size:.85rem; margin-top:10px;">
        The two additional addresses are administrator-only. Sign in with the
        administrator password to change them.
      </p>
    <?php endif; ?>

    <!-- ── Allowed Hours ──────────────────────────────────────────
         An optional time-of-day gate layered on top of the IP check.
         When enabled, the same pages that honor the IP restriction are
         only reachable during each day's start–end window (server time).
         The Settings page itself is NOT gated, so an admin can always
         get back in here to adjust or disable the schedule. -->
    <hr style="border:none; border-top:1px solid var(--border); margin:24px 0 18px;">
    <h3 style="font-size:.95rem; color:var(--brown); margin-bottom:8px;">⏰ Allowed Hours</h3>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Optionally limit the gated pages to set hours on each day of the week.
      Times use the server clock (currently
      <strong><?= htmlspecialchars($dayNames[$nowDow]) ?> <?= htmlspecialchars($nowHm) ?></strong>).
      Uncheck a day to block it entirely; an overnight window (end earlier than
      start, e.g. 22:00–06:00) is allowed.
    </p>
    <form method="post" id="scheduleForm">
      <input type="hidden" name="fs_action" value="save_access_schedule">
      <label style="display:flex; align-items:center; gap:8px; cursor:pointer; text-transform:none; font-size:.95rem; margin-bottom:14px;">
        <input type="checkbox" name="schedule_enabled" value="1" id="schedEnabled"
               style="width:auto;"<?= $schedule['enabled'] ? ' checked' : '' ?>>
        Limit access to the hours below
      </label>
      <table class="data" id="schedTable" style="max-width:520px;">
        <thead><tr>
          <th>Day</th>
          <th style="text-align:center;">Allowed</th>
          <th>Start</th>
          <th>End</th>
        </tr></thead>
        <tbody>
          <?php for ($w = 0; $w <= 6; $w++):
            $d = $schedule['days'][$w];
          ?>
          <tr<?= $w === $nowDow ? ' style="background:#fafaf5;"' : '' ?>>
            <td><strong><?= htmlspecialchars($dayNames[$w]) ?></strong><?= $w === $nowDow ? ' <span style="color:#777; font-size:.75rem;">(today)</span>' : '' ?></td>
            <td style="text-align:center;">
              <input type="checkbox" name="day_on[<?= $w ?>]" value="1"
                     class="sched-field" style="width:auto;"<?= $d['on'] ? ' checked' : '' ?>>
            </td>
            <td>
              <input type="time" name="day_start[<?= $w ?>]" class="sched-field"
                     value="<?= htmlspecialchars($d['start']) ?>" style="width:130px;">
            </td>
            <td>
              <input type="time" name="day_end[<?= $w ?>]" class="sched-field"
                     value="<?= htmlspecialchars($d['end']) ?>" style="width:130px;">
            </td>
          </tr>
          <?php endfor; ?>
        </tbody>
      </table>
      <div style="margin-top:16px;">
        <button type="submit" class="btn btn-primary">Save Allowed Hours</button>
      </div>
    </form>
  </div>

  <?php if (!$isSupervisor): // password cards are administrator-only ?>
  <div class="card">
    <h2>🔑 Administrator Email Address &amp; Password</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      The email address is where reorder reminders are sent when an alert's
      Email box is ticked on the Order Report. The password is the shared login
      for PantryPrep admin and FoodScan; default is
      <code style="background:#EEE8D5;padding:2px 6px;border-radius:4px;">admin</code>
      — change it after first setup. Leave the password boxes blank to save
      only the email; to change it, enter your current password and the new
      one twice.
    </p>
    <form method="post">
      <input type="hidden" name="fs_action" value="save_admin_password">
      <div style="margin-bottom:12px;">
        <label for="admin_email">Administrator Email Address</label>
        <input type="text" id="admin_email" name="admin_email"
               value="<?= htmlspecialchars($adminEmail) ?>"
               placeholder="e.g. manager@yourpantry.org" oninput="checkPwMatch()">
        <p style="font-size:.75rem; color:#777; margin-top:4px;">
          Separate multiple recipients with a comma or semicolon — reminders go to all of them.
        </p>
      </div>
      <div style="margin-bottom:12px;">
        <label for="current_password">Current Password</label>
        <input type="password" id="current_password" name="current_password"
               placeholder="Required only to change the password" oninput="checkPwMatch()">
      </div>
      <div style="margin-bottom:12px;">
        <label for="new_password">New Password</label>
        <input type="password" id="new_password" name="new_password"
               placeholder="Leave blank to keep current" oninput="checkPwMatch()">
      </div>
      <div style="margin-bottom:12px;">
        <label for="confirm_password">Retype Password</label>
        <input type="password" id="confirm_password" name="confirm_password"
               placeholder="Retype new password" oninput="checkPwMatch()">
      </div>
      <div class="row" style="align-items:center;">
        <button type="submit" id="pwSubmitBtn" class="btn btn-primary">Save</button>
        <span id="pwMatchMsg" style="font-size:.85rem;"></span>
      </div>
    </form>
  </div>

  <!-- ── Supervisor Password ───────────────────────────────────────
       A second shared password with the same reach as the administrator
       one, minus the ability to change anything on this page except the
       primary Public IPv4 Address. Meant for the person who opens the pantry:
       they
       can re-point Secure Network Access at today's WiFi address without
       being handed the keys to the OpenAI key, the email settings, or the
       passwords themselves. -->
  <div class="card">
    <h2>🔑 Supervisor Password</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      An optional second login. A supervisor reaches every page and report the
      administrator password opens — PantryPrep, FoodScan, Inventory, Delivery,
      the reports — but on this Settings page they can only use
      <strong>Use My Current IP</strong> and <strong>Set IP Address</strong>
      under Secure Network Access — the two additional addresses below it are
      administrator-only. Everything else here is read-only for them.
      Leave it unset to turn supervisor logins off entirely.
    </p>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Status:
      <?php if ($supervisorSet): ?>
        <strong style="color:#276437;">A supervisor password is set.</strong>
        Saving a new one below replaces it and signs out anyone currently using it.
      <?php else: ?>
        <strong>No supervisor password is set</strong> — supervisor sign-in is off.
      <?php endif; ?>
    </p>
    <form method="post">
      <div style="margin-bottom:12px;">
        <label for="sup_admin_password">Current Administrator Password</label>
        <input type="password" id="sup_admin_password" name="sup_admin_password"
               placeholder="Required to set or remove the supervisor password"
               autocomplete="off" oninput="checkSupMatch()">
      </div>
      <div style="margin-bottom:12px;">
        <label for="supervisor_new_password">New Supervisor Password</label>
        <input type="password" id="supervisor_new_password" name="supervisor_new_password"
               placeholder="<?= $supervisorSet ? 'Leave blank to keep the current one' : 'Choose a supervisor password' ?>"
               autocomplete="new-password" oninput="checkSupMatch()">
      </div>
      <div style="margin-bottom:12px;">
        <label for="supervisor_confirm_password">Retype Supervisor Password</label>
        <input type="password" id="supervisor_confirm_password" name="supervisor_confirm_password"
               placeholder="Retype supervisor password"
               autocomplete="new-password" oninput="checkSupMatch()">
      </div>
      <div class="row" style="align-items:center;">
        <button type="submit" name="fs_action" value="save_supervisor_password"
                id="supSubmitBtn" class="btn btn-primary">Save Supervisor Password</button>
        <?php if ($supervisorSet): ?>
          <button type="submit" name="fs_action" value="remove_supervisor_password"
                  class="btn btn-secondary"
                  onclick="return confirm('Remove the supervisor password? Supervisor sign-in will be turned off and anyone signed in that way is logged out.');">
            Remove Supervisor Password
          </button>
        <?php endif; ?>
        <span id="supMatchMsg" style="font-size:.85rem;"></span>
      </div>
    </form>
  </div>
  <?php endif; // !$isSupervisor ?>

  <!-- ── Email Notifications (SMTP) ─────────────────────────────────
       Outbound email for reorder reminders. Leave SMTP Host blank to use
       PHP's built-in mail(); fill it in to send authenticated SMTP from a
       real mailbox (more deliverable on shared cPanel hosting). The actual
       sending happens in the scheduled cron job (cron_reorder_alerts.php). -->
  <div class="card">
    <h2>📧 Email Notifications</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      How reorder-reminder emails are sent. Leave <strong>SMTP Host</strong>
      blank to use the server's built-in mail (simplest, but more likely to be
      filtered as spam). Fill it in to send authenticated SMTP from a real
      mailbox — recommended on shared/cPanel hosting.
    </p>
    <form method="post">
      <input type="hidden" name="fs_action" value="save_smtp">
      <p style="font-size:.8rem; color:#777; margin-bottom:14px;">
        Reminders are sent to
        <strong><?= htmlspecialchars($adminEmail !== '' ? $adminEmail : '— no address set —') ?></strong>.
        Change the recipient in <em>Administrator Email &amp; Password</em> above.
      </p>
      <div class="row">
        <div style="flex:2 1 240px;">
          <label for="smtp_host">SMTP Host</label>
          <input type="text" id="smtp_host" name="smtp_host"
                 value="<?= htmlspecialchars($smtpHost) ?>"
                 placeholder="e.g. mail.yourpantry.org (blank = use PHP mail())">
        </div>
        <div style="flex:0 0 110px;">
          <label for="smtp_port">Port</label>
          <input type="number" id="smtp_port" name="smtp_port" min="1" max="65535"
                 value="<?= htmlspecialchars($smtpPort) ?>" placeholder="auto">
        </div>
        <div style="flex:0 0 160px;">
          <label for="smtp_security">Security</label>
          <select id="smtp_security" name="smtp_security">
            <option value="tls"<?= $smtpSecurity === 'tls' ? ' selected' : '' ?>>STARTTLS (587)</option>
            <option value="ssl"<?= $smtpSecurity === 'ssl' ? ' selected' : '' ?>>SSL/TLS (465)</option>
            <option value=""<?= $smtpSecurity === '' ? ' selected' : '' ?>>None</option>
          </select>
        </div>
      </div>
      <div class="row" style="margin-top:12px;">
        <div>
          <label for="smtp_user">SMTP Username</label>
          <input type="text" id="smtp_user" name="smtp_user"
                 value="<?= htmlspecialchars($smtpUser) ?>"
                 placeholder="usually the full mailbox address" autocomplete="off">
        </div>
        <div>
          <label for="smtp_pass">SMTP Password</label>
          <input type="password" id="smtp_pass" name="smtp_pass"
                 placeholder="<?= $smtpHasPass ? '•••••• (saved — leave blank to keep)' : 'mailbox password' ?>"
                 autocomplete="new-password">
        </div>
      </div>
      <div class="row" style="margin-top:12px;">
        <div>
          <label for="smtp_from">From Address</label>
          <input type="text" id="smtp_from" name="smtp_from"
                 value="<?= htmlspecialchars($smtpFrom) ?>"
                 placeholder="blank = SMTP username">
        </div>
        <div>
          <label for="smtp_from_name">From Name</label>
          <input type="text" id="smtp_from_name" name="smtp_from_name"
                 value="<?= htmlspecialchars($smtpFromName) ?>"
                 placeholder="blank = food pantry name">
        </div>
      </div>
      <label style="display:flex; align-items:flex-start; gap:8px; cursor:pointer; text-transform:none; font-size:.85rem; color:#555; margin-top:14px;">
        <input type="checkbox" name="smtp_insecure" value="1" style="width:auto; margin-top:3px;"<?= $smtpInsecure ? ' checked' : '' ?>>
        <span>Allow mismatched / self-signed certificate. Tick this if the test
          fails to connect on shared/cPanel hosting — the mail server's
          certificate is usually issued for the server's own hostname, not for
          <code><?= htmlspecialchars($smtpHost !== '' ? $smtpHost : 'mail.yourdomain') ?></code>.
          The connection stays encrypted; only the certificate <em>name</em> isn't verified.</span>
      </label>
      <div style="margin-top:16px; display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
        <button type="submit" class="btn btn-primary">Save Email Settings</button>
        <button type="button" id="btnTestEmail" class="btn btn-secondary">Send Test Email</button>
        <span id="testEmailResult" style="font-size:.9rem;"></span>
      </div>
      <p style="font-size:.75rem; color:#777; margin-top:10px;">
        Save first, then test — the test uses the saved settings.
      </p>
    </form>

    <hr style="border:none; border-top:1px solid var(--border); margin:20px 0 16px;">
    <h3 style="font-size:.95rem; color:var(--brown); margin-bottom:8px;">⏱ Scheduling the reminder email (cPanel Cron)</h3>
    <p style="color:#777; font-size:.85rem; margin-bottom:8px;">
      Reminders are emailed by <code>cron_reorder_alerts.php</code>. In cPanel →
      <strong>Cron Jobs</strong>, add a job that runs it on whatever cadence you
      like (e.g. once each morning). Use the PHP CLI binary and the full path to
      this script:
    </p>
    <pre style="background:#2d2d2d; color:#f0f0f0; padding:12px 14px; border-radius:6px; overflow-x:auto; font-size:.8rem;">0 7 * * *  /usr/local/bin/php /home/USERNAME/public_html/openpantry/cron_reorder_alerts.php</pre>
    <p style="color:#777; font-size:.78rem; margin-top:6px;">
      Replace <code>USERNAME</code> (and adjust the path) to match your account.
      In cPanel, the absolute path is shown in the File Manager address bar, or
      run <code>pwd</code> in Terminal from the app folder.
    </p>
    <p style="color:#777; font-size:.78rem; margin-top:8px;">
      It emails one digest of every <em>currently triggered</em> alert that has
      its Email box ticked, and won't re-send the same alert more than once every
      <?= OP_ALERT_EMAIL_MIN_HOURS ?> hours. Path/PHP binary may differ on your
      host — check cPanel's “Cron Jobs” help for the exact PHP command.
    </p>
  </div>

  <style>
    .mgmt-section { margin-top: 18px; padding-top: 14px; border-top: 1px solid var(--border); }
    .mgmt-section.first { margin-top: 0; padding-top: 0; border-top: none; }
    .mgmt-label { display: block; font-size: .8rem; font-weight: 700; text-transform: uppercase; color: var(--brown); margin: 0 0 8px; }
    .mgmt-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
    .mgmt-chips:empty { display: none; }
    .mgmt-chip { display: inline-flex; align-items: center; gap: 4px; background: var(--cat-bg); border: 1px solid var(--border); border-radius: 14px; padding: 4px 6px 4px 12px; font-size: .85rem; font-weight: 700; color: var(--brown); }
    .mgmt-chip-x { border: none; background: none; cursor: pointer; color: #8B1A1A; font-size: 1.05rem; line-height: 1; padding: 0 4px; border-radius: 50%; }
    .mgmt-chip-x:hover { background: rgba(139,26,26,.12); }
    .mgmt-add { display: flex; gap: 8px; max-width: 380px; }
    .mgmt-add input { flex: 1; }
    .gc-map-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    table.gc-map { border-collapse: collapse; font-size: .85rem; }
    table.gc-map th, table.gc-map td { border: 1px solid var(--border); padding: 6px 12px; white-space: nowrap; }
    table.gc-map th { background: var(--cat-bg); color: var(--brown); font-weight: 700; }
    table.gc-map td:first-child { text-align: left; }
    table.gc-map input[type="checkbox"] { width: auto; cursor: pointer; }
  </style>

  <!-- ── Delivery Menu Stock ───────────────────────────────────── -->
  <div class="card">
    <h2>Delivery Menu Stock</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Normally an item is offered on the delivery menu only while its inventory count is above
      zero. Turn this on to offer every inventory item marked <strong>Deliverable</strong>,
      whatever its count: on the Client Delivery Menu, the printed Delivery Order Forms, and the
      upload of completed menus. Useful when deliveries are packed from stock that hasn't been
      counted in yet.
    </p>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Items still need <strong>Deliverable</strong> turned on in Inventory. Delivering an item
      with no stock records it on the order as usual and leaves its count at 0.
    </p>
    <form method="post" id="deliveryIgnoreStockForm">
      <input type="hidden" name="fs_action" value="save_delivery_ignore_stock">
      <label class="switch-row" for="deliveryIgnoreStock">
        <span class="switch">
          <input type="checkbox" name="delivery_ignore_stock" value="1" id="deliveryIgnoreStock"
                 <?= $deliveryIgnoreStock ? 'checked' : '' ?>>
          <span class="switch-track" aria-hidden="true"></span>
        </span>
        <span>Offer delivery items even when they are out of stock</span>
      </label>
      <button type="submit" class="btn btn-primary" id="deliveryIgnoreStockSave">Save Delivery Stock Requirement</button>
    </form>
  </div>

  <!-- ── Manage Events ─────────────────────────────────────────── -->
  <div class="card">
    <h2>Manage Events</h2>
    <p style="color:#777; font-size:.85rem; margin-bottom:14px;">
      Add or remove selectable event types on the Events page and reports.
    </p>
    <div class="mgmt-chips">
      <?php foreach ($eventTypeList as $t): ?>
        <span class="mgmt-chip">
          <span><?= htmlspecialchars($t) ?></span>
          <form method="post" style="display:inline; margin:0;"
                onsubmit="return confirm('Remove this event from the picker? Past event orders keep their type.');">
            <input type="hidden" name="fs_action" value="remove_event_type">
            <input type="hidden" name="event_name" value="<?= htmlspecialchars($t) ?>">
            <button type="submit" class="mgmt-chip-x" title="Remove event" aria-label="Remove event">×</button>
          </form>
        </span>
      <?php endforeach; ?>
    </div>
    <form method="post" class="mgmt-add">
      <input type="hidden" name="fs_action" value="add_event_type">
      <input type="text" name="event_name" maxlength="40" required
             placeholder="New event (e.g. Holiday Meal)" autocomplete="off">
      <button type="submit" class="btn btn-secondary">＋ Add Event</button>
    </form>
  </div>

  <!-- ── Delivery Groups & Cities ──────────────────────────────── -->
  <div class="card">
    <h2>Delivery Groups &amp; Cities</h2>

    <div class="mgmt-section first">
      <label class="mgmt-label">Manage Groups</label>
      <div class="mgmt-chips">
        <?php foreach ($groupList as $g): ?>
          <span class="mgmt-chip">
            <span><?= htmlspecialchars($g) ?></span>
            <form method="post" style="display:inline; margin:0;"
                  onsubmit="return confirm('Remove this group? Existing clients keep their group.');">
              <input type="hidden" name="fs_action" value="remove_group">
              <input type="hidden" name="group_name" value="<?= htmlspecialchars($g) ?>">
              <button type="submit" class="mgmt-chip-x" title="Remove group" aria-label="Remove group">×</button>
            </form>
          </span>
        <?php endforeach; ?>
      </div>
      <form method="post" class="mgmt-add">
        <input type="hidden" name="fs_action" value="add_group">
        <input type="text" name="group_name" maxlength="20" required
               placeholder="New group (e.g. K-3)" autocomplete="off">
        <button type="submit" class="btn btn-secondary">＋ Add Group</button>
      </form>
    </div>

    <div class="mgmt-section">
      <label class="mgmt-label">Manage Cities</label>
      <div class="mgmt-chips">
        <?php foreach ($cityList as $c): ?>
          <span class="mgmt-chip">
            <span><?= htmlspecialchars($c) ?></span>
            <form method="post" style="display:inline; margin:0;"
                  onsubmit="return confirm('Remove this city? Existing clients keep their city.');">
              <input type="hidden" name="fs_action" value="remove_city">
              <input type="hidden" name="city_name" value="<?= htmlspecialchars($c) ?>">
              <button type="submit" class="mgmt-chip-x" title="Remove city" aria-label="Remove city">×</button>
            </form>
          </span>
        <?php endforeach; ?>
      </div>
      <form method="post" class="mgmt-add">
        <input type="hidden" name="fs_action" value="add_city">
        <input type="text" name="city_name" maxlength="40" required
               placeholder="New city (e.g. York, ME)" autocomplete="off">
        <button type="submit" class="btn btn-secondary">＋ Add City</button>
      </form>
    </div>

    <div class="mgmt-section">
      <label class="mgmt-label">Group → Cities</label>
      <p style="font-size:.8rem; color:#777; margin:-4px 0 10px;">
        Choose which cities each group serves. On the Add Client form, picking a
        group narrows the City list to its cities (a group with none checked
        offers all cities).
      </p>
      <form method="post">
        <input type="hidden" name="fs_action" value="save_group_cities">
        <div class="gc-map-wrap">
          <table class="gc-map">
            <thead>
              <tr>
                <th>Group</th>
                <?php foreach ($cityList as $c): ?><th><?= htmlspecialchars($c) ?></th><?php endforeach; ?>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($groupList as $g): $mapped = $groupCities[$g] ?? []; ?>
              <tr>
                <td><strong><?= htmlspecialchars($g) ?></strong></td>
                <?php foreach ($cityList as $c): ?>
                  <td style="text-align:center;">
                    <input type="checkbox" name="map[<?= htmlspecialchars($g) ?>][]"
                           value="<?= htmlspecialchars($c) ?>"<?= in_array($c, $mapped, true) ? ' checked' : '' ?>>
                  </td>
                <?php endforeach; ?>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <button type="submit" class="btn btn-secondary" style="margin-top:10px;">💾 Save Group–City Mapping</button>
      </form>
    </div>
  </div>

  <!-- ── Consolidate Names ─────────────────────────────────────────
       A bare button rather than a card: it opens a page of its own, so there
       is nothing here to set. What the tool does lives in its tooltip and on
       the page it opens. Administrator-only — a supervisor sees it disabled
       so the tool stays discoverable from here.

       Monitor Uptime sits beside it: also a page of its own, open to either
       login, and opened in the same tab like Consolidate Names. Its own
       Settings button brings the operator back here. Documentation follows
       the same pattern: open to either login, PDFs served only through it. -->
  <div style="margin-bottom:20px; display:flex; gap:10px; flex-wrap:wrap;">
    <?php if ($isSupervisor): ?>
      <button type="button" class="btn btn-secondary" disabled
              title="Sign in with the administrator password to consolidate names">🔀 Consolidate Names</button>
    <?php else: ?>
      <a class="btn btn-secondary" href="../deduplicate/deduplicate.php"
         style="text-decoration:none;"
         title="Merge duplicate spellings of the same item, and clear out inventory rows nothing points at any more">🔀 Consolidate Names</a>
    <?php endif; ?>
    <a class="btn btn-secondary" href="../monitor.php"
       style="text-decoration:none;"
       title="Open a dashboard that watches the server and both order databases, alerts when they can't be reached, and logs every outage and recovery">📡 Monitor Uptime</a>
    <a class="btn btn-secondary" href="../docs/"
       style="text-decoration:none;"
       title="Read the handbooks, quick-setup sheets and printable barcode sheets">📚 Documentation</a>
  </div>
</div>
<script>
function checkPwMatch() {
  var cur = document.getElementById('current_password').value;
  var pw1 = document.getElementById('new_password').value;
  var pw2 = document.getElementById('confirm_password').value;
  var btn = document.getElementById('pwSubmitBtn');
  var msg = document.getElementById('pwMatchMsg');
  // Both blank → saving the email only (password unchanged): allow, no message.
  if (!pw1 && !pw2) { msg.textContent = ''; btn.disabled = false; return; }
  if (pw1 !== pw2) {
    msg.textContent = '✗ Passwords do not match'; msg.style.color = '#8B1A1A'; btn.disabled = true;
  } else if (!cur) {
    msg.textContent = '🔑 Enter your current password to change it'; msg.style.color = '#8B1A1A'; btn.disabled = true;
  } else {
    msg.textContent = '✅ Passwords match'; msg.style.color = '#276437'; btn.disabled = false;
  }
}

// Same live check for the Supervisor Password card. Both boxes must match and
// the administrator password is required before the Save button unlocks. The
// card is absent for a supervisor session, hence the null guard.
function checkSupMatch() {
  var adm = document.getElementById('sup_admin_password');
  var p1  = document.getElementById('supervisor_new_password');
  var p2  = document.getElementById('supervisor_confirm_password');
  var btn = document.getElementById('supSubmitBtn');
  var msg = document.getElementById('supMatchMsg');
  if (!adm || !p1 || !p2 || !btn || !msg) return;
  if (!p1.value && !p2.value) { msg.textContent = ''; btn.disabled = true; return; }
  if (p1.value !== p2.value) {
    msg.textContent = '✗ Passwords do not match'; msg.style.color = '#8B1A1A'; btn.disabled = true;
  } else if (!adm.value) {
    msg.textContent = '🔑 Enter the administrator password to save'; msg.style.color = '#8B1A1A'; btn.disabled = true;
  } else {
    msg.textContent = '✅ Passwords match'; msg.style.color = '#276437'; btn.disabled = false;
  }
}

// Send Test Email: posts to api_send_test_email.php, which uses the saved
// SMTP / admin-email settings. Save the form first so a just-typed address is
// what gets used.
document.getElementById('btnTestEmail').addEventListener('click', async () => {
  var res = document.getElementById('testEmailResult');
  res.textContent = 'Sending…'; res.style.color = '#777';
  try {
    var r = await fetch('../api_send_test_email.php', { method: 'POST', credentials: 'same-origin' })
              .then(function (x) { return x.json(); });
    if (r.ok) {
      res.textContent = '✅ Sent to ' + r.to + ' (' + r.via + ').';
      res.style.color = '#276437';
    } else {
      res.textContent = '❌ ' + r.error;
      res.style.color = '#8B1A1A';
    }
  } catch (e) {
    res.textContent = '❌ ' + e.message;
    res.style.color = '#8B1A1A';
  }
});
// Dim the per-day schedule rows when the master toggle is off. The fields
// stay enabled (disabled inputs wouldn't POST, which would wipe the saved
// times on the next save) — this is purely a visual cue.
(function () {
  var master = document.getElementById('schedEnabled');
  var table  = document.getElementById('schedTable');
  if (!master || !table) return;
  function sync() { table.style.opacity = master.checked ? '1' : '.5'; }
  master.addEventListener('change', sync);
  sync();
})();

document.getElementById('btnTest').addEventListener('click', async () => {
  const res = document.getElementById('testResult');
  res.textContent = 'Testing…'; res.style.color = '#777';
  // Save the form first so any pending key/model change is what we test.
  const fd = new FormData(document.getElementById('openaiForm'));
  await fetch('', { method: 'POST', body: fd });
  const r = await fetch('../api_openai_test.php', { method: 'POST' }).then(r => r.json());
  if (r.ok) {
    res.textContent = '✅ OK — "' + r.sample + '" → "' + r.generic + '" (model: ' + r.model + ')';
    res.style.color = '#276437';
  } else {
    res.textContent = '❌ ' + r.error;
    res.style.color = '#8B1A1A';
  }
});

<?php if (!$isSupervisor): ?>
// Ignore Unknown Items is a single switch, and a switch reads as "takes effect
// now" — flip it, see green, walk away. With a Save button next to it the card
// would show the setting as on while the scan stations carried on asking for a
// name. So the switch itself is the commit: changing it posts the form, and the
// usual "saved" banner at the top of the page confirms it.
//
// The Save button stays in the markup and is only hidden here, so the card
// still works if this script never runs. Skipped entirely for a supervisor
// session, whose read-only view keeps the disabled switch and disabled button
// like every other card on this page.
// Delivery Menu Stock is the same kind of single switch and works the same way.
[['ignoreUnknownForm',       'ignoreUnknownItems',  'ignoreUnknownSave'],
 ['deliveryIgnoreStockForm', 'deliveryIgnoreStock', 'deliveryIgnoreStockSave']
].forEach(function (ids) {
  var form = document.getElementById(ids[0]);
  var box  = document.getElementById(ids[1]);
  var btn  = document.getElementById(ids[2]);
  if (!form || !box || !btn || box.disabled) return;
  btn.style.display = 'none';
  var sent = false;
  box.addEventListener('change', function () {
    // One navigation, not a stack of them, if the switch is flipped twice
    // before the page reloads. The reload re-renders from the database, so
    // whatever actually saved is what the switch shows afterwards.
    if (sent) return;
    sent = true;
    form.submit();
  });
});
<?php endif; ?>
</script>
<?php if ($isSupervisor): ?>
<script>
// Supervisor session: the Public IPv4 Address and Tare forms are the only
// editable things on this page. Disabling the rest is a courtesy so nobody
// types into a field that won't save — settings.php refuses every action but
// save_ip and save_tare regardless.
(function () {
  var forms = document.querySelectorAll('form');
  for (var i = 0; i < forms.length; i++) {
    if (forms[i].id === 'ipForm' || forms[i].id === 'tareForm') continue;
    var fields = forms[i].querySelectorAll('input, select, textarea, button');
    for (var j = 0; j < fields.length; j++) fields[j].disabled = true;
    forms[i].addEventListener('submit', function (e) { e.preventDefault(); });
  }
})();
</script>
<?php endif; ?>
<?php renderFoot(); ?>
