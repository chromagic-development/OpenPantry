<?php
// Read a setting out of openpantry.db (one folder up). Lives here so PantryPrep
// pages can fetch `admin_password` / `allowed_ip` from FoodScan's settings
// table without including foodscan/db.php (which would collide on getDB()).
require_once __DIR__ . '/../paths.php';  // database locations (OPENPANTRY_DB_DIR)
require_once __DIR__ . '/../crypto.php'; // shared field-level decryption + access-schedule eval

// Match the FoodScan side (common.php) so date()-based logic — notably the
// allowed-hours access gate — reads Eastern wall-clock time on every page.
date_default_timezone_set('America/New_York');

// $stored = true returns the value exactly as stored, still encrypted.
function foodscanSetting(string $key, ?string $default = null, bool $stored = false): ?string {
    static $fdb = null;
    static $missing = false;
    if ($missing) return $default;
    if ($fdb === null) {
        $path = fsDbPath('openpantry.db');
        if (!file_exists($path)) { $missing = true; return $default; }
        try {
            $fdb = new PDO('sqlite:' . $path);
            $fdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $missing = true;
            return $default;
        }
    }
    try {
        $s = $fdb->prepare('SELECT value FROM settings WHERE key = ?');
        $s->execute([$key]);
        $v = $s->fetchColumn();
        if ($v === false) return $default;
        // Settings are encrypted at rest (admin_password stays a plain
        // password_hash). fsDecrypt passes legacy plaintext through untouched.
        if (!$stored && fsSettingIsEncrypted($key)) {
            return fsDecrypt((string)$v);
        }
        return (string)$v;
    } catch (\PDOException $e) {
        return $default;
    }
}

// Every Generic Name in FoodScan's inventory (openpantry.db), trimmed, one
// per spelling that differs only in capitals or spacing, A-Z. The order-form
// item list may only gain names from here (admin.php's Add Item picker;
// api.php save_config checks it). [] when the database can't be read.
function foodscanInventoryGenericNames(): array {
    $path = fsDbPath('openpantry.db');
    if (!file_exists($path)) return [];
    try {
        $fdb = new PDO('sqlite:' . $path);
        $fdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $rows = $fdb->query("SELECT generic_name FROM inventory WHERE TRIM(COALESCE(generic_name, '')) <> ''")
                    ->fetchAll(PDO::FETCH_COLUMN);
    } catch (\PDOException $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $n) {
        $n = trim(preg_replace('/\s+/u', ' ', (string)$n) ?? '');
        $k = function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
        if ($n !== '') $out[$k] ??= $n;
    }
    $out = array_values($out);
    usort($out, 'strcasecmp');
    return $out;
}

// The public IPv4 addresses the network gate accepts — the primary one plus
// the two optional extras (Settings -> Secure Network Access). Mirrors
// fpAllowedIPs() in auth.php, read through this app's own settings reader.
function foodscanAllowedIPs(): array {
    $ips = [];
    foreach (['allowed_ip', 'allowed_ip2', 'allowed_ip3'] as $key) {
        $ip = fsGateIp((string)foodscanSetting($key, '', true));
        if ($ip !== '') $ips[] = $ip;
    }
    return $ips;
}

// Which station-wide wall the visitor is behind: 'network' when allowed IPs are
// set and REMOTE_ADDR isn't one of them, 'hours' outside the Allowed Hours
// schedule, '' when both pass. The same two checks, in the same order, that
// index.php and orders/orders.php make before rendering -- for the endpoints
// those pages post to, so neither is easier to reach than its page.
function foodscanAccessDenial(): string {
    $allowed = foodscanAllowedIPs();
    if ($allowed && !in_array($_SERVER['REMOTE_ADDR'] ?? '', $allowed, true)) return 'network';
    if (!fsScheduleAllowsNow(foodscanSetting('access_schedule', ''))) return 'hours';
    return '';
}

// ── Shared admin/supervisor auth cookie ──────────────────────────────────────
// The PantryPrep pages here trust the same `fp_admin_auth` cookie FoodScan
// issues (auth.php). Two passwords can mint it: `admin_password` and the
// optional `supervisor_password` (Settings -> Supervisor Password), which
// opens the same pages. The token is a SHA-256 of the STORED value — the
// password_hash, not the typed password — so rotating either one invalidates
// the sessions it issued.
function fpMcAuthToken(string $stored): string {
    return hash('sha256', 'fp_admin_' . $stored);
}

function foodscanSupervisorStored(): string {
    return (string)foodscanSetting('supervisor_password', '');
}

function foodscanVerifySupervisorPassword(string $submitted): bool {
    $stored = foodscanSupervisorStored();
    return $stored !== '' && fpVerifyAdminPassword($submitted, $stored);
}

// The stored value the current cookie was issued for, or null when the cookie
// is missing or stale. Callers re-issue the cookie from this so a sliding
// renewal keeps a supervisor session a supervisor session. Null rather than ''
// because an empty stored password is itself a (legacy) valid seed.
function foodscanAuthSeed(): ?string {
    $cookie = fpAuthCookieValue(); // ../crypto.php
    if ($cookie === '') return null;
    $admin = (string)foodscanSetting('admin_password', 'admin');
    if (hash_equals(fpMcAuthToken($admin), $cookie)) return $admin;
    $sup = foodscanSupervisorStored();
    if ($sup !== '' && hash_equals(fpMcAuthToken($sup), $cookie)) return $sup;
    return null;
}

function foodscanAuthCookieValid(): bool {
    return foodscanAuthSeed() !== null;
}

// 'admin', 'supervisor', or '' when the cookie is missing or stale. Mirrors
// fpAuthRole() in ../../auth.php. Admin is tested first, so a supervisor
// password set equal to the administrator's reads as an admin session.
function foodscanAuthRole(): string {
    $seed = foodscanAuthSeed();
    if ($seed === null) return '';
    $admin = (string)foodscanSetting('admin_password', 'admin');
    if (hash_equals($admin, $seed)) return 'admin';
    return 'supervisor';
}

// True when the visitor holds the cookie the SUPERVISOR password minted. Pages
// here use it the way settings.php does: show the tool, withhold the writes.
function foodscanIsSupervisor(): bool {
    return foodscanAuthRole() === 'supervisor';
}

// One connection per request, opened on first use. Every page here calls
// getDB() once, but the order-form kiosks poll api.php every few seconds, so
// each avoided reconnect is one less connection contending for the file.
function getDB() {
    static $db = null;
    if ($db !== null) return $db;
    try {
        return $db = openPicklistDb();
    } catch (\PDOException $e) {
        // A locked or unreadable picklist.db used to surface as a bare 500 with
        // nothing written anywhere. Log the real SQLite message, then rethrow
        // something a caller can show a human — api.php catches Exception and
        // returns it as JSON.
        error_log('OpenPantry: picklist.db unavailable (' . fsDbPath('picklist.db') . ') — ' . $e->getMessage());
        throw new \RuntimeException(
            'The pantry database is busy or unavailable. Please try again in a moment.',
            0,
            $e
        );
    }
}

function openPicklistDb(): PDO {
    $dbPath = fsDbPath('picklist.db');
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // Set the busy timeout before any pragma that can itself need a lock: until
    // it is set, a contended statement fails with SQLITE_BUSY instantly and
    // gets no retry window at all.
    $db->exec("PRAGMA busy_timeout = 5000"); // wait up to 5 seconds before failing on lock
    // Only *assign* journal_mode when it is actually wrong. Reading it takes no
    // lock; converting the file to WAL needs an exclusive one, which is
    // unobtainable while a kiosk is polling. WAL is persistent in the database
    // header, so on a healthy install this branch never runs.
    if (strtolower((string)$db->query("PRAGMA journal_mode")->fetchColumn()) !== 'wal') {
        $db->exec("PRAGMA journal_mode = WAL");
    }
    // Per-connection, never persistent — see the matching note in db.php. NORMAL
    // is the recommended WAL setting: crash-safe, only a power cut can lose the
    // most recent commits.
    $db->exec("PRAGMA synchronous = NORMAL");
    $db->exec("PRAGMA foreign_keys = ON");
    // Overwrite deleted content with zeros, so a client name blanked when its
    // order completes (or deleted when it is cancelled) does not linger in the
    // file's free space. Per-connection, like the two above.
    $db->exec("PRAGMA secure_delete = ON");

    // Migrate: add unavailable column if it doesn't exist yet
    try { $db->exec("ALTER TABLE config_items ADD COLUMN unavailable INTEGER DEFAULT 0"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE config_items ADD COLUMN size_options TEXT DEFAULT ''"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE config_items ADD COLUMN family_factor REAL DEFAULT 1.0"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE order_items ADD COLUMN config_item_id INTEGER DEFAULT NULL"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE config_items ADD COLUMN use_adults INTEGER DEFAULT 0"); } catch (Exception $e) {}
    try { $db->exec("ALTER TABLE config_items ADD COLUMN use_children INTEGER DEFAULT 0"); } catch (Exception $e) {}

    $db->exec("CREATE TABLE IF NOT EXISTS orders (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        adults INTEGER DEFAULT 0,
        children INTEGER DEFAULT 0,
        week_date TEXT,
        notes TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        status TEXT DEFAULT 'pending'
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS order_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id INTEGER NOT NULL,
        category TEXT NOT NULL,
        item_name TEXT NOT NULL,
        item_detail TEXT DEFAULT '',
        completed INTEGER DEFAULT 0,
        FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS config_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        category TEXT NOT NULL,
        item_name TEXT NOT NULL,
        has_detail INTEGER DEFAULT 0,
        detail_label TEXT DEFAULT '',
        active INTEGER DEFAULT 1,
        sort_order INTEGER DEFAULT 0
    )");

    // Every order_items lookup is by order_id — the kitchen dashboard's 5-second
    // poll alone runs one COUNT per pending order plus a LEFT JOIN across the
    // whole table — and without an index SQLite rebuilds a throwaway "AUTOMATIC
    // COVERING INDEX" over every row on each one. Completed orders are never
    // purged, so that scan grows for the life of the install: measured at 64ms
    // per poll over 32k item rows and 221ms over 95k, against 3ms once this
    // index exists.
    $db->exec("CREATE INDEX IF NOT EXISTS idx_order_items_order ON order_items(order_id)");

    // Menucounter-local settings (key/value). Currently just `client_notes`,
    // the optional "Special Notes to Clients" line shown on the order form.
    $db->exec("CREATE TABLE IF NOT EXISTS menu_settings (
        key TEXT PRIMARY KEY,
        value TEXT DEFAULT ''
    )");

    // Order-form categories, in menu order (Admin -> Categories). They used to
    // be a fixed list repeated in admin.php, index.php and delivery/db.php.
    // config_items.category still holds the category NAME, so this table only
    // says which names exist and the order the order form shows them in.
    // Created and seeded once: the lookup below is a read of sqlite_master,
    // so the kiosk polls pay nothing further, and an admin who removes every
    // category does not get the defaults back on the next request.
    $hasCats = $db->query(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'menu_categories'"
    )->fetchColumn();
    if (!$hasCats) {
        $db->exec("CREATE TABLE IF NOT EXISTS menu_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE COLLATE NOCASE,
            sort_order INTEGER DEFAULT 0,
            delivery_sort_order INTEGER DEFAULT NULL
        )");
        // The six categories that were hard-coded, in the order form's order,
        // then any other name an existing item already uses so none is lost.
        $seed = ['DAIRY', 'DRY GOODS', 'FROZEN ITEMS', 'SPECIALS', 'PRODUCE', 'OTHER ITEMS'];
        foreach ($db->query("SELECT DISTINCT category FROM config_items ORDER BY category")
                    ->fetchAll(PDO::FETCH_COLUMN) as $used) {
            $used = trim((string)$used);
            if ($used !== '') $seed[] = $used;
        }
        // INSERT OR IGNORE: duplicates in $seed, and a second request racing
        // this one through the same seed, both fall to the UNIQUE constraint.
        $ins = $db->prepare("INSERT OR IGNORE INTO menu_categories (name, sort_order) VALUES (?, ?)");
        foreach ($seed as $i => $name) {
            $ins->execute([$name, $i]);
        }
    }
    // The delivery menu's own category order (drag-and-drop on
    // delivery/index.php, administrator only), used by the delivery kiosk, the
    // printed Delivery Order Form and the Packing & Delivery List. NULL until
    // someone reorders there, which leaves the delivery side following
    // sort_order above. Added after the table first shipped, hence the ALTER.
    try { $db->exec("ALTER TABLE menu_categories ADD COLUMN delivery_sort_order INTEGER DEFAULT NULL"); } catch (Exception $e) {}

    // (admin_password / allowed_ip moved to openpantry.db — see foodscanSetting().)

    // Seed default items if table is empty
    $count = $db->query("SELECT COUNT(*) FROM config_items")->fetchColumn();
    if ($count == 0) {
        $items = [
            ['DAIRY',        'Salted Butter',               0, '',     1, 1],
            ['DAIRY',        'Unsalted Butter',              0, '',     1, 2],
            ['DAIRY',        'Eggs',                        0, '',     1, 3],
            ['DRY GOODS',    'Canned Tuna',                 0, '',     1, 1],
            ['DRY GOODS',    'Canned Chicken',              0, '',     1, 2],
            ['DRY GOODS',    'Almond Milk',                 0, '',     1, 3],
            ['DRY GOODS',    "Kid's Snacks (16 and Under)", 0, '',     1, 4],
            ['FROZEN ITEMS', 'Ground Beef',                 0, '',     1, 1],
            ['FROZEN ITEMS', 'Fish Nuggets',                0, '',     1, 2],
            ['FROZEN ITEMS', 'Whole Turkey',                0, '',     1, 3],
            ['SPECIALS',     'Coffee',                      0, '',     1, 1],
            ['SPECIALS',     'Tea',                         0, '',     1, 2],
            ['OTHER ITEMS',  'Diapers (Child)',             1, 'Size', 1, 1],
            ['OTHER ITEMS',  'Diapers (Adult) Male/Female', 1, 'Size', 1, 2],
        ];
        $stmt = $db->prepare(
            "INSERT INTO config_items (category, item_name, has_detail, detail_label, active, sort_order)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        foreach ($items as $row) {
            $stmt->execute($row);
        }
    }

    return $db;
}

// Read a menucounter-local setting from picklist.db (menu_settings table).
function menuSetting(PDO $db, string $key, string $default = ''): string {
    try {
        $s = $db->prepare('SELECT value FROM menu_settings WHERE key = ?');
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return $v === false ? $default : (string)$v;
    } catch (\PDOException $e) {
        return $default;
    }
}

function setMenuSetting(PDO $db, string $key, string $value): void {
    $db->prepare('INSERT OR REPLACE INTO menu_settings (key, value) VALUES (?, ?)')
       ->execute([$key, $value]);
}

// ── Order-form categories (menu_categories) ──────────────────────────────────

// Category names in menu order.
function menuCategories(PDO $db): array {
    return $db->query("SELECT name FROM menu_categories ORDER BY sort_order, id")
              ->fetchAll(PDO::FETCH_COLUMN);
}

// The menu's category order for a set of items grouped by category: the
// categories table first, then any name an item uses that is not in it (a
// category removed while an item still pointed at it), so no item is dropped.
function menuCategoryOrder(PDO $db, array $grouped): array {
    $out = [];
    foreach (menuCategories($db) as $c) {
        if (isset($grouped[$c])) $out[] = $c;
    }
    foreach (array_keys($grouped) as $c) {
        $c = (string)$c; // PHP turns a numeric-string key into an int
        if (!in_array($c, $out, true)) $out[] = $c;
    }
    return $out;
}

// How many config items use each category name, keyed by name.
function menuCategoryItemCounts(PDO $db): array {
    $out = [];
    foreach ($db->query("SELECT category, COUNT(*) AS n FROM config_items GROUP BY category")
                ->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['category']] = (int)$r['n'];
    }
    return $out;
}

// A typed category name as stored: trimmed, inner whitespace collapsed, and
// upper-cased to match the existing ones. Throws InvalidArgumentException
// (message fit to show the admin) when empty or over 40 characters.
function normalizeMenuCategoryName(string $name): string {
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    $name = function_exists('mb_strtoupper') ? mb_strtoupper($name, 'UTF-8') : strtoupper($name);
    if ($name === '') {
        throw new InvalidArgumentException('Type a category name first.');
    }
    if ((function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name)) > 40) {
        throw new InvalidArgumentException('Category names can be at most 40 characters.');
    }
    return $name;
}

// The stored spelling of a category name, matched case-insensitively (the
// column is COLLATE NOCASE), or null when there is none.
function findMenuCategory(PDO $db, string $name): ?string {
    $s = $db->prepare("SELECT name FROM menu_categories WHERE name = ?");
    $s->execute([$name]);
    $v = $s->fetchColumn();
    return $v === false ? null : (string)$v;
}

// Add a category at the end of the menu. Returns the stored name; throws
// InvalidArgumentException with a message fit to show the admin.
function addMenuCategory(PDO $db, string $name): string {
    $name = normalizeMenuCategoryName($name);
    if (findMenuCategory($db, $name) !== null) {
        throw new InvalidArgumentException('There is already a category named ' . $name . '.');
    }
    $next = (int)$db->query("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM menu_categories")->fetchColumn();
    $db->prepare("INSERT INTO menu_categories (name, sort_order) VALUES (?, ?)")->execute([$name, $next]);
    return $name;
}

// Put the categories in a new menu order. $names is every category, in the
// order wanted (any spelling; names are matched case-insensitively). Refused
// when it isn't exactly the current set, which means the list changed in
// another tab since the page loaded. Only the order form's sort_order moves:
// the delivery menu keeps its own order (delivery_sort_order).
function reorderMenuCategories(PDO $db, array $names): void {
    $current = menuCategories($db);
    $byLc = [];
    foreach ($current as $c) $byLc[strtolower($c)] = $c;
    $ordered = [];
    foreach ($names as $n) {
        $lc = strtolower(trim((string)$n));
        if (!isset($byLc[$lc]) || isset($ordered[$lc])) {
            throw new InvalidArgumentException('The categories changed since this page loaded. Reload the page and try again.');
        }
        $ordered[$lc] = $byLc[$lc];
    }
    if (count($ordered) !== count($current)) {
        throw new InvalidArgumentException('The categories changed since this page loaded. Reload the page and try again.');
    }
    $db->beginTransaction();
    try {
        $upd = $db->prepare("UPDATE menu_categories SET sort_order = ? WHERE name = ?");
        $i = 0;
        foreach ($ordered as $name) $upd->execute([$i++, $name]);
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

// Rename a category, keeping its place in the menu. Carried everywhere the
// name is stored, in one transaction:
//   * config_items.category — the items in it move with it;
//   * order_items.category  — past and pending orders, both the rows linked
//     to those items (as Save All Changes already does when an item's category
//     changes) and older unlinked rows filed under the same name, so reports
//     don't split the category's history across two names.
// Renaming onto another existing category is refused rather than merged.
// Returns the new stored name.
function renameMenuCategory(PDO $db, string $old, string $new): string {
    $stored = findMenuCategory($db, $old);
    if ($stored === null) {
        throw new InvalidArgumentException('There is no category named ' . $old . '.');
    }
    $new = normalizeMenuCategoryName($new);
    if ($new === $stored) {
        throw new InvalidArgumentException('That is already the name of this category.');
    }
    $other = findMenuCategory($db, $new);
    if ($other !== null && strcasecmp($other, $stored) !== 0) {
        throw new InvalidArgumentException('There is already a category named ' . $other . '.');
    }

    $db->beginTransaction();
    try {
        // order_items first: the linked rows are found through config_items,
        // which still carries the old name at this point.
        $db->prepare(
            "UPDATE order_items SET category = :new
              WHERE category = :old COLLATE NOCASE
                 OR config_item_id IN (SELECT id FROM config_items WHERE category = :old2 COLLATE NOCASE)"
        )->execute([':new' => $new, ':old' => $stored, ':old2' => $stored]);
        $db->prepare("UPDATE config_items SET category = ? WHERE category = ? COLLATE NOCASE")
           ->execute([$new, $stored]);
        $db->prepare("UPDATE menu_categories SET name = ? WHERE name = ?")
           ->execute([$new, $stored]);
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $new;
}

// Remove a category. Refused while any item still uses it: those items would
// otherwise point at a name the admin dropdown no longer offers. Past orders
// keep their own copy of the name (order_items.category), so reports and the
// order queue are unaffected.
function removeMenuCategory(PDO $db, string $name): void {
    $used = $db->prepare("SELECT COUNT(*) FROM config_items WHERE category = ? COLLATE NOCASE");
    $used->execute([$name]);
    $n = (int)$used->fetchColumn();
    if ($n > 0) {
        throw new InvalidArgumentException(
            $n . ($n === 1 ? ' item still uses ' : ' items still use ') . $name
            . '. Move ' . ($n === 1 ? 'it' : 'them') . ' to another category, or remove '
            . ($n === 1 ? 'it' : 'them') . ', and save before removing the category.'
        );
    }
    $del = $db->prepare("DELETE FROM menu_categories WHERE name = ?");
    $del->execute([$name]);
    if ($del->rowCount() === 0) {
        throw new InvalidArgumentException('There is no category named ' . $name . '.');
    }
}
