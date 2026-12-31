<?php
// Deliveryprep helpers. The delivery menu lives inside FoodScan but needs
// read-only access to PantryPrep's picklist.db (for config_items metadata —
// category, family_factor, use_adults / use_children). We can't include
// menucounter/db.php because its getDB() collides with FoodScan's, so this
// file opens picklist.db with its own PDO handle.

require_once __DIR__ . '/../paths.php'; // database locations (OPENPANTRY_DB_DIR)

// Default cities, used until an admin customizes the list.
function deliveryCitiesDefault(): array {
    return ['Eliot, ME', 'Kittery, ME'];
}

// Admin-editable list of City options. Stored as a JSON array in the
// `delivery_cities` setting; falls back to the defaults when unset/empty.
// Single source of truth so the delivery kiosk (index.php) and the client
// manager (client/client.php) always offer the same City options.
function deliveryCities(): array {
    $raw = setting('delivery_cities', '');
    $arr = json_decode((string)$raw, true);
    if (!is_array($arr)) return deliveryCitiesDefault();
    $out = [];
    foreach ($arr as $c) {
        $c = trim((string)$c);
        if ($c !== '' && !in_array($c, $out, true)) $out[] = $c;
    }
    return $out !== [] ? $out : deliveryCitiesDefault();
}

function setDeliveryCities(array $cities): void {
    $clean = [];
    foreach ($cities as $c) {
        $c = trim((string)$c);
        if ($c !== '' && !in_array($c, $clean, true)) $clean[] = $c;
    }
    if ($clean === []) return;
    setSetting('delivery_cities', json_encode(array_values($clean)));
}

// ── Volunteers ──────────────────────────────────────────────────────────────
// Kept in the delivery_volunteers table (names encrypted at rest), managed on
// client.php's Volunteers card: added, renamed and deleted (deleting clears
// it from its clients). A client points at one by
// delivery_clients.volunteer_id. deliveryVolunteerClean()
// and deliveryVolunteerKey() live in the root db.php (its migration uses them).

// Every volunteer as id => name, A-Z.
function deliveryVolunteers(PDO $db): array {
    $out = [];
    foreach ($db->query("SELECT id, name FROM delivery_volunteers")->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $out[(int)$v['id']] = fsDecrypt((string)$v['name']);
    }
    uasort($out, fn($x, $y) => strcasecmp($x, $y) ?: strcmp($x, $y));
    return $out;
}

// The id of the volunteer whose name matches $name (capitals and spacing
// ignored), or null. $exceptId leaves one volunteer out (a rename's own row).
function deliveryVolunteerFind(array $volunteers, string $name, int $exceptId = 0): ?int {
    $key = deliveryVolunteerKey($name);
    if ($key === '') return null;
    foreach ($volunteers as $id => $v) {
        if ($id !== $exceptId && deliveryVolunteerKey($v) === $key) return $id;
    }
    return null;
}

// Fill each client row's 'volunteer' with its volunteer's name ('' for none)
// from 'volunteer_id'.
function deliveryAttachVolunteers(array $rows, array $volunteers): array {
    foreach ($rows as &$r) {
        $vid = (int)($r['volunteer_id'] ?? 0);
        $r['volunteer'] = $volunteers[$vid] ?? '';
    }
    unset($r);
    return $rows;
}

// Default delivery groups, used until an admin customizes the list on the
// client manager (client/client.php → Manage Groups).
// Volunteer-filter markers: all volunteers, and clients with none assigned.
// Print Delivery Menus' picker (client.php) sends the second as
// "volunteer:__none__"; print_menus.php and print_call_sheet.php read them.
// Any other value is a volunteer's id.
const CALL_SHEET_ALL        = '__all__';
const CALL_SHEET_UNASSIGNED = '__none__';

// ── Delivery round ──────────────────────────────────────────────────────────
// Deliveries go out once a week on the delivery day, picked on the client
// manager ("For", client/client.php; Wednesday until changed)
// and kept in the `delivery_day` setting. A round runs up to 11:00 PM
// (Eastern, common.php) on that day, after the day's deliveries, and then
// rolls over: deliveryRoundRollover clears every client's delivered status.
// The printed sheets are dated with the delivery day the round ends on.
const DELIVERY_ROUND_CUTOFF = '23:00';
const DELIVERY_DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
const DELIVERY_DAY_DEFAULT = 'Wednesday';

// The chosen delivery day of the week, e.g. "Wednesday".
function deliveryDay(): string {
    $day = (string)(setting('delivery_day', DELIVERY_DAY_DEFAULT) ?? '');
    return in_array($day, DELIVERY_DAYS, true) ? $day : DELIVERY_DAY_DEFAULT;
}

// When the current round ends: the next $day 11:00 PM after $now. On the
// delivery day itself that is tonight until 11:00 PM, then a week later.
function deliveryRoundEnd(?int $now = null, ?string $day = null): int {
    $now = $now ?? time();
    $day = $day ?? deliveryDay();
    $t = strtotime($day . ' ' . DELIVERY_ROUND_CUTOFF, $now); // today if $day, else the next one
    if ($t <= $now) $t = strtotime('+1 week', $t);           // wall clock kept across DST
    return $t;
}

// The date printed on the Delivery Call Sheet, Delivery Order Form and
// Packing & Delivery List, and shown beside the day picker: this round's
// delivery day, rather than the day the sheet is printed. On the delivery day
// before 11:00 PM it is that same day, so sheets printed on delivery morning
// carry the right date; from 11:00 PM on it is the next week's.
function deliverySheetDate(?int $now = null, ?string $day = null): string {
    return date('D, M j, Y', deliveryRoundEnd($now, $day));
}

// The weekly reset. Once the stored round end (`delivery_clients_reset_at`, a
// Unix time) has passed, every client's delivered_at is cleared so the whole
// roster is pending again, and the next round end is stored. Run on each load
// of the client manager and the Client Delivery Menu, so it fires on the
// first of those after 11:00 PM, once however many loads.
//
// The key starts out unset (it replaced `delivery_clients_reset_round`, a
// Wednesday 5:00 PM round start), and that first time it is only recorded,
// not acted on, so the upgrade itself never wipes a week in progress.
function deliveryRoundRollover(PDO $db, ?int $now = null): void {
    $now = $now ?? time();
    $due = (int)(setting('delivery_clients_reset_at', '0') ?? '0');
    if ($due > 0 && $now < $due) return;
    if ($due > 0) {
        $db->exec("UPDATE delivery_clients SET delivered_at = NULL");
    }
    setSetting('delivery_clients_reset_at', (string)deliveryRoundEnd($now));
}

// Picking a new delivery day moves the coming reset to that day's 11:00 PM
// without clearing anything: deliveries already made this week stay
// delivered.
function deliverySetDay(string $day): void {
    if (!in_array($day, DELIVERY_DAYS, true)) return;
    setSetting('delivery_day', $day);
    setSetting('delivery_clients_reset_at', (string)deliveryRoundEnd(null, $day));
}

function deliveryGroupsDefault(): array {
    return ['K-1', 'K-2', 'E-1', 'E-2'];
}

// The admin-editable list of selectable delivery groups. Stored as a JSON
// array in the `delivery_groups` setting; falls back to the defaults when
// unset/empty. Sanitized to non-empty, trimmed, unique strings.
//
// Removing a group from this list only removes it from the pickers — it does
// NOT touch existing delivery_clients rows, so clients keep whatever group
// they were saved with. The forms that need it surface a removed-but-in-use
// group as an extra option so it isn't silently changed.
function deliveryGroups(): array {
    $raw = setting('delivery_groups', '');
    $arr = json_decode((string)$raw, true);
    if (!is_array($arr)) return deliveryGroupsDefault();
    $out = [];
    foreach ($arr as $g) {
        $g = trim((string)$g);
        if ($g !== '' && !in_array($g, $out, true)) $out[] = $g;
    }
    return $out !== [] ? $out : deliveryGroupsDefault();
}

// Persist a new group list (sanitized). Empty input is ignored so the picker
// can never end up with zero groups.
function setDeliveryGroups(array $groups): void {
    $clean = [];
    foreach ($groups as $g) {
        $g = trim((string)$g);
        if ($g !== '' && !in_array($g, $clean, true)) $clean[] = $g;
    }
    if ($clean === []) return;
    setSetting('delivery_groups', json_encode(array_values($clean)));
}

// Default group → cities mapping (mirrors the original auto-fill: K-* serve
// Kittery, E-* serve Eliot).
function deliveryGroupCitiesDefault(): array {
    return [
        'K-1' => ['Kittery, ME'], 'K-2' => ['Kittery, ME'],
        'E-1' => ['Eliot, ME'],   'E-2' => ['Eliot, ME'],
    ];
}

// Map of group name => array of cities it serves. Stored as a JSON object in
// the `delivery_group_cities` setting. Drives the City dropdown filtering on
// the Add Client form: picking a group narrows the City choices to its
// mapped cities. A group with no mapping (or an empty list) is treated as
// "no constraint" — all cities are offered.
function deliveryGroupCities(): array {
    $raw  = setting('delivery_group_cities', '');
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) return deliveryGroupCitiesDefault();
    $out = [];
    foreach ($data as $g => $cs) {
        $g = trim((string)$g);
        if ($g === '' || !is_array($cs)) continue;
        $list = [];
        foreach ($cs as $c) {
            $c = trim((string)$c);
            if ($c !== '' && !in_array($c, $list, true)) $list[] = $c;
        }
        $out[$g] = $list;
    }
    return $out;
}

function setDeliveryGroupCities(array $map): void {
    $clean = [];
    foreach ($map as $g => $cs) {
        $g = trim((string)$g);
        if ($g === '') continue;
        $list = [];
        if (is_array($cs)) {
            foreach ($cs as $c) {
                $c = trim((string)$c);
                if ($c !== '' && !in_array($c, $list, true)) $list[] = $c;
            }
        }
        $clean[$g] = array_values($list);
    }
    setSetting('delivery_group_cities', json_encode($clean));
}

function picklistDB(): ?PDO {
    static $db = null;
    if ($db !== null) return $db;
    $path = fsDbPath('picklist.db');
    if (!file_exists($path)) return null;
    try {
        $db = new PDO('sqlite:' . $path);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $db;
    } catch (\PDOException $e) {
        return null;
    }
}

// Add inventory names that were just ticked Deliverable to PantryPrep's
// order-form item list (picklist.db config_items, Admin -> Manage Items), so a
// category can be chosen for each there. They go in with On unticked (active =
// 0, so the in-pantry form doesn't show them) and no category (so the delivery
// menu doesn't offer them yet: buildDeliveryItems() skips a blank category),
// with the same defaults as a row added by + Add Item.
//
// Never adds a duplicate. A name is skipped, compared case-insensitively and
// ignoring outer spaces, when the list already has
//   * an item of that name (On or not, any category), or
//   * a sized item whose "<name> <size>" variant it is ("Butter Salted" is
//     already offered as Butter, size Salted),
// or when it came up earlier in the same call. The check and the inserts run
// under one write lock (BEGIN IMMEDIATE), so two saves at once can't both add
// the same name. Returns the names added, in the order given.
function addDeliverableItemsToOrderForm(PDO $pdb, array $names): array {
    try { $pdb->exec('PRAGMA busy_timeout = 5000'); } catch (\PDOException $e) {}
    $norm = function (string $n): string {
        $n = trim(preg_replace('/\s+/u', ' ', $n) ?? $n);
        return function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
    };
    $pdb->exec('BEGIN IMMEDIATE');
    try {
        $taken = [];
        foreach ($pdb->query("SELECT item_name, COALESCE(has_detail, 0) AS has_detail,
                                     COALESCE(size_options, '') AS size_options
                                FROM config_items")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $taken[$norm((string)$c['item_name'])] = true;
            if ((int)$c['has_detail'] === 1) {
                foreach (array_filter(array_map('trim', explode(',', (string)$c['size_options']))) as $sz) {
                    $taken[$norm($c['item_name'] . ' ' . $sz)] = true;
                }
            }
        }
        $next = (int)$pdb->query("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM config_items")->fetchColumn();
        $ins = $pdb->prepare(
            "INSERT INTO config_items (category, item_name, has_detail, detail_label, active, sort_order,
                                       unavailable, size_options, family_factor, use_adults, use_children)
             VALUES ('', ?, 0, '', 0, ?, 0, '', 0.10, 0, 0)"
        );
        $added = [];
        foreach ($names as $name) {
            $name = trim(preg_replace('/\s+/u', ' ', (string)$name) ?? (string)$name);
            $key  = $norm($name);
            if ($name === '' || isset($taken[$key])) continue;
            $ins->execute([$name, $next++]);
            $taken[$key] = true;
            $added[] = $name;
        }
        $pdb->exec('COMMIT');
        return $added;
    } catch (\Throwable $e) {
        try { $pdb->exec('ROLLBACK'); } catch (\PDOException $e2) {}
        throw $e;
    }
}

// Keep PantryPrep's item list (picklist.db config_items, Admin -> Add/Remove
// Delivery Items) in step with an inventory Generic Name that was renamed,
// merged into another name, or deleted (Lookup Tables, Deduplicate). The list
// matches inventory by name alone, so without this a renamed item's row keeps
// the old name, no inventory row carries it any more, and the delivery menus
// silently stop offering it. Item names can't be edited on the admin page, so
// this is the only way such a row follows its item.
//
// $new === null means $old was deleted. Names compare case-insensitively with
// outer and repeated spaces ignored, the same way the rest of the list does.
//
//   Delete  * a row named $old is removed (like the admin page's Remove);
//           * a sized row offering $old as "<name> <size>" loses that size.
//   Rename  * a row named $old takes the name $new, keeping its category, On,
//             sizes and factors, and its past order rows follow it;
//           * when the list already has a row named $new too, the two become
//             one: the row with a category is kept (then the one that is On,
//             then the row already named $new), it is On if either was, and
//             the other row's past orders are moved onto it;
//           * when $new is a size of a sized row ("Butter Salted" and Butter,
//             size Salted), a row named $old is folded into that sized row;
//           * a size offered as $old is renamed when $new keeps the item's
//             name in front ("Diapers Small" -> "Diapers Size 1" renames the
//             size to "Size 1"); otherwise the size is dropped from the row.
//
// Runs under one write lock (BEGIN IMMEDIATE). Returns one plain sentence per
// change made, for the caller's result banner; an empty array when the list
// had nothing under that name. Throws on a database error, after rolling back.
function orderFormFollowName(PDO $pdb, string $old, ?string $new): array {
    $clean = fn(string $n): string => trim(preg_replace('/\s+/u', ' ', $n) ?? $n);
    $norm  = fn(string $n): string => function_exists('mb_strtolower')
        ? mb_strtolower($clean($n), 'UTF-8') : strtolower($clean($n));
    $len   = fn(string $s): int => function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    $sub   = fn(string $s, int $from): string => function_exists('mb_substr')
        ? mb_substr($s, $from, null, 'UTF-8') : substr($s, $from);
    $sizesOf = fn(array $r): array => array_values(array_filter(
        array_map('trim', explode(',', (string)$r['size_options'])), fn($s) => $s !== ''));

    $kOld = $norm($old);
    if ($kOld === '') return [];
    $newClean = $new === null ? null : $clean($new);
    if ($newClean === '') return [];
    $kNew = $newClean === null ? null : $norm($newClean);

    try { $pdb->exec('PRAGMA busy_timeout = 5000'); } catch (\PDOException $e) {}
    $pdb->exec('BEGIN IMMEDIATE');
    try {
        $rows = [];
        foreach ($pdb->query("SELECT id, category, item_name, COALESCE(active, 0) AS active,
                                     COALESCE(has_detail, 0) AS has_detail,
                                     COALESCE(size_options, '') AS size_options
                                FROM config_items ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(int)$r['id']] = $r;
        }

        $setSizes  = $pdb->prepare("UPDATE config_items SET size_options = ? WHERE id = ?");
        $delRow    = $pdb->prepare("DELETE FROM config_items WHERE id = ?");
        $moveOrder = $pdb->prepare("UPDATE order_items SET config_item_id = ?, item_name = ?, category = ?
                                     WHERE config_item_id = ?");
        $changes = [];

        // Rows named $old, and sized rows offering $old as one of their sizes.
        $plain = [];
        $sized = [];   // id => the size spelled as stored
        foreach ($rows as $id => $r) {
            if ($norm($r['item_name']) === $kOld) { $plain[] = $id; continue; }
            if ((int)$r['has_detail'] === 1) {
                foreach ($sizesOf($r) as $sz) {
                    if ($norm($r['item_name'] . ' ' . $sz) === $kOld) { $sized[$id] = $sz; break; }
                }
            }
        }

        if ($kNew === null) {
            // ── Delete ──
            foreach ($plain as $id) {
                $delRow->execute([$id]);
                $changes[] = 'removed "' . $rows[$id]['item_name'] . '"';
            }
        } elseif ($plain) {
            // ── Rename a row named $old ──
            $targets = [];
            foreach ($rows as $id => $r) {
                if (!in_array($id, $plain, true) && $norm($r['item_name']) === $kNew) $targets[] = $id;
            }
            // $new offered as a size of a sized row?
            $sizedTarget = null;
            if (!$targets) {
                foreach ($rows as $id => $r) {
                    if (in_array($id, $plain, true) || (int)$r['has_detail'] !== 1) continue;
                    foreach ($sizesOf($r) as $sz) {
                        if ($norm($r['item_name'] . ' ' . $sz) === $kNew) { $sizedTarget = [$id, $sz]; break 2; }
                    }
                }
            }

            if ($sizedTarget) {
                [$tid, $tsz] = $sizedTarget;
                $t = $rows[$tid];
                $fold = $pdb->prepare("UPDATE order_items SET config_item_id = ?, item_name = ?, category = ?,
                                              item_detail = CASE WHEN COALESCE(item_detail, '') = '' THEN ? ELSE item_detail END
                                        WHERE config_item_id = ?");
                foreach ($plain as $id) {
                    $fold->execute([$tid, $t['item_name'], $t['category'], $tsz, $id]);
                    $delRow->execute([$id]);
                }
                $changes[] = '"' . $rows[$plain[0]]['item_name'] . '" folded into "' . $t['item_name']
                           . '" (' . $tsz . ')';
            } else {
                $group = array_merge($targets, $plain);
                usort($group, function ($a, $b) use ($rows, $targets) {
                    $score = fn($id) => [
                        trim((string)$rows[$id]['category']) !== '' ? 1 : 0,
                        (int)$rows[$id]['active'] === 1 ? 1 : 0,
                        in_array($id, $targets, true) ? 1 : 0,
                        -$id,
                    ];
                    return $score($b) <=> $score($a);
                });
                $keep = $group[0];
                $k    = $rows[$keep];
                $anyOn = false;
                foreach ($group as $id) $anyOn = $anyOn || (int)$rows[$id]['active'] === 1;
                $on = ($anyOn && trim((string)$k['category']) !== '') ? 1 : (int)$k['active'];

                $pdb->prepare("UPDATE config_items SET item_name = ?, active = ? WHERE id = ?")
                    ->execute([$newClean, $on, $keep]);
                $pdb->prepare("UPDATE order_items SET item_name = ?, category = ? WHERE config_item_id = ?")
                    ->execute([$newClean, $k['category'], $keep]);
                foreach ($group as $id) {
                    if ($id === $keep) continue;
                    $moveOrder->execute([$keep, $newClean, $k['category'], $id]);
                    $delRow->execute([$id]);
                }
                $oldShown = $rows[$plain[0]]['item_name'];
                if (count($group) > 1) {
                    $changes[] = '"' . $clean($old) . '" merged into "' . $newClean . '"';
                } elseif ($oldShown !== $newClean) {
                    $changes[] = '"' . $oldShown . '" renamed to "' . $newClean . '"';
                }
            }
        }

        // ── A size offered as $old ──
        foreach ($sized as $id => $sz) {
            $r     = $rows[$id];
            $sizes = $sizesOf($r);
            $base  = $clean($r['item_name']);
            $newSz = null;
            $prefix = $norm($base) . ' ';
            if ($kNew !== null && strncmp($kNew, $prefix, strlen($prefix)) === 0) {
                $newSz = trim($sub($newClean, $len($base) + 1));
                if ($newSz === '') $newSz = null;
            }
            $dupe = null;   // the row's other size $new already names, as stored
            if ($newSz !== null) {
                foreach ($sizes as $s) {
                    if ($s !== $sz && $norm($s) === $norm($newSz)) { $dupe = $s; break; }
                }
            }
            if ($newSz !== null && $dupe === null) {
                $sizes = array_map(fn($s) => $s === $sz ? $newSz : $s, $sizes);
                if ($newSz !== $sz) {
                    $pdb->prepare("UPDATE order_items SET item_detail = ?
                                    WHERE config_item_id = ? AND item_detail = ? COLLATE NOCASE")
                        ->execute([$newSz, $id, $sz]);
                    $changes[] = '"' . $r['item_name'] . '" size "' . $sz . '" renamed to "' . $newSz . '"';
                }
            } else {
                $sizes = array_values(array_filter($sizes, fn($s) => $s !== $sz));
                if ($dupe !== null) {
                    $pdb->prepare("UPDATE order_items SET item_detail = ?
                                    WHERE config_item_id = ? AND item_detail = ? COLLATE NOCASE")
                        ->execute([$dupe, $id, $sz]);
                    $changes[] = '"' . $r['item_name'] . '" size "' . $sz . '" merged into "' . $dupe . '"';
                } else {
                    $changes[] = 'size "' . $sz . '" removed from "' . $r['item_name'] . '"';
                }
            }
            $setSizes->execute([implode(',', $sizes), $id]);
        }

        $pdb->exec('COMMIT');
        return $changes;
    } catch (\Throwable $e) {
        try { $pdb->exec('ROLLBACK'); } catch (\PDOException $e2) {}
        throw $e;
    }
}

// Run orderFormFollowName() for a page outside the delivery screens, and say
// what it did in one sentence for that page's result banner ('' when the item
// list had nothing under the name). A failure never undoes the inventory
// change that prompted it: it is logged, and the sentence says to fix the
// list by hand.
function orderFormFollowNameNote(string $old, ?string $new): string {
    $pdb = picklistDB();
    if (!$pdb) return '';
    try {
        $changes = orderFormFollowName($pdb, $old, $new);
    } catch (\Throwable $e) {
        error_log('OpenPantry: updating the delivery item list for "' . $old . '" failed — ' . $e->getMessage());
        return ' The delivery item list could not be updated; check "' . $old
             . '" under Add/Remove Delivery Items.';
    }
    return $changes ? ' Delivery item list: ' . implode('; ', $changes) . '.' : '';
}

// Settings -> Delivery Menu Stock. Off (the default): an item reaches the
// delivery menus only while its inventory count is above zero. On: every
// Deliverable inventory item does, whatever its count. Delivering one with no
// stock still records it; the count bottoms out at 0 (persistDeliveryOrder).
function deliveryIgnoresStock(): bool {
    return (setting('delivery_ignore_stock', '0') ?? '0') === '1';
}

// The stock test for an inventory WHERE clause, ready to be followed by the
// rest of it: "count > 0 AND ", or nothing when stock is not required.
function deliveryStockCondition(): string {
    return deliveryIgnoresStock() ? '' : 'count > 0 AND ';
}

// Build the picklist shown on the delivery menu. ONLY items on PantryPrep's
// order-form item list (picklist.db config_items, Admin -> Manage Items) with
// a category are offered, and each only while a Deliverable inventory row of
// the same name is in stock (or at any count, with Settings -> Delivery Menu
// Stock on). Inventory with no order-form item is never offered: it used to
// be listed under PRODUCE or DRY GOODS, which put items on the menu the admin
// never chose, under a category nobody picked for them.
// Returns: [category => [item, ...], ...] with each list pre-sorted by name.
//
// Matching, by inventory generic_name (case-insensitive):
//   * A config_item with has_detail=1 and size_options "A,B,C" lists as ONE
//     item (its item_name) with a size dropdown, offering only the sizes whose
//     "<item_name> <size>" inventory row is in stock (e.g. "Butter Salted").
//   * A config_item without sizes matches its exact item_name.
//   * Every item lists under the category set for it in Admin -> Manage Items,
//     even when the name is in produce_lookup.
//   * A config_item with unavailable=1 is NOT offered.
function buildDeliveryItems(PDO $foodscanDb, ?PDO $picklistDb): array {
    $configItems = [];
    if ($picklistDb) {
        try {
            // NOTE: we deliberately do NOT filter by `active = 1` here. The
            // PantryPrep counter form already filters by active itself, so
            // admins can use it to hide items from the in-pantry order page
            // (`active` governs ONLY that form, just as inventory.deliverable
            // governs only this delivery menu), but the
            // delivery side still needs the config row's `has_factor` /
            // family_factor metadata so persistDeliveryOrder() can compute
            // the correct each/lb quantities for packing lists — even when
            // an item is currently flagged active = 0 in menucounter admin.
            // `unavailable = 1` still hides items from delivery menus (see
            // the `if ($unavailable) continue` branches below).
            $configItems = $picklistDb->query(
                "SELECT id, category, item_name,
                        COALESCE(family_factor, 1.0) AS family_factor,
                        COALESCE(use_adults, 0)      AS use_adults,
                        COALESCE(use_children, 0)    AS use_children,
                        COALESCE(has_detail, 0)      AS has_detail,
                        COALESCE(detail_label, '')   AS detail_label,
                        COALESCE(size_options, '')   AS size_options,
                        COALESCE(unavailable, 0)     AS unavailable
                 FROM config_items"
            )->fetchAll();
        } catch (\PDOException $e) { $configItems = []; }
    }

    // In-stock inventory, indexed by lowercased name. Items marked
    // `deliverable = 0` on the Inventory page are suppressed everywhere
    // that goes through this builder: the delivery kiosk, the printed
    // worksheets, and the AI upload processor. Because each config_item
    // only joins the menu when an inventory row carries its name, the
    // filter also cascades to the matching config row. With Settings ->
    // Delivery Menu Stock on, the count is not checked: every Deliverable
    // row is "in stock" here (deliveryIgnoresStock).
    $inventory = $foodscanDb->query(
        "SELECT generic_name, count, unit, lb_per_each FROM inventory
          WHERE " . deliveryStockCondition() . "deliverable = 1"
    )->fetchAll();
    $invByLc = [];
    foreach ($inventory as $inv) $invByLc[strtolower($inv['generic_name'])] = $inv;

    $items = [];

    foreach ($configItems as $cfg) {
        // No category, no menu slot: the item can't be placed, so it isn't offered.
        if (trim((string)$cfg['category']) === '') continue;
        if ((int)$cfg['unavailable'] === 1) continue;
        $sizes = array_values(array_filter(array_map('trim',
                    explode(',', (string)$cfg['size_options']))));
        $hasDetail = ((int)$cfg['has_detail'] === 1 && !empty($sizes));
        $nameLc = strtolower($cfg['item_name']);

        if ($hasDetail) {
            // Offer only sizes whose "<name> <size>" inventory row is in stock.
            $inStock = [];
            foreach ($sizes as $sz) {
                if (isset($invByLc[strtolower($cfg['item_name'] . ' ' . $sz)])) $inStock[] = $sz;
            }
            if (empty($inStock)) continue; // no variants in stock
            $category = $cfg['category'];
            $items[$category][] = [
                'key'           => 'c:' . (int)$cfg['id'],
                'name'          => $cfg['item_name'],
                'category'      => $category,
                'has_factor'    => true,
                'use_adults'    => (int)$cfg['use_adults'],
                'use_children'  => (int)$cfg['use_children'],
                'family_factor' => (float)$cfg['family_factor'],
                'unit'          => 'each',
                'has_detail'    => true,
                'detail_label'  => $cfg['detail_label'] !== '' ? $cfg['detail_label'] : 'Size',
                'sizes'         => $inStock,
            ];
        } else {
            if (isset($invByLc[$nameLc])) {
                $inv = $invByLc[$nameLc];
                $category = $cfg['category'];
                $items[$category][] = [
                    'key'           => 'c:' . (int)$cfg['id'],
                    'name'          => $cfg['item_name'],
                    'category'      => $category,
                    'has_factor'    => true,
                    'use_adults'    => (int)$cfg['use_adults'],
                    'use_children'  => (int)$cfg['use_children'],
                    'family_factor' => (float)$cfg['family_factor'],
                    'unit'          => $inv['unit'],
                    'lb_per_each'   => (float)$inv['lb_per_each'],
                    'has_detail'    => false,
                    'detail_label'  => 'Size',
                    'sizes'         => [],
                ];
            }
        }
    }


    foreach ($items as &$rows) {
        usort($rows, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
    }
    unset($rows);
    return $items;
}

// The delivery category order: every name in picklist.db's menu_categories
// (PantryPrep Admin -> Categories), ordered by the delivery menu's own
// drag-and-drop order (delivery_sort_order, set on index.php by the
// administrator). A category never placed there — all of them, until the
// first reorder, or one added since — follows the order form's sort_order,
// after the placed ones. Null when picklist.db or the table is missing.
function deliveryCategoryTableOrder(?PDO $pdb): ?array {
    if (!$pdb) return null;
    try {
        return $pdb->query(
            "SELECT name FROM menu_categories
              ORDER BY delivery_sort_order IS NULL, delivery_sort_order, sort_order, id"
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (\PDOException $e) {
        // delivery_sort_order not added yet (no PantryPrep page has opened
        // picklist.db since the upgrade): the order form's order.
        try {
            return $pdb->query("SELECT name FROM menu_categories ORDER BY sort_order, id")
                       ->fetchAll(PDO::FETCH_COLUMN);
        } catch (\PDOException $e2) {
            return null; // no categories table yet either
        }
    }
}

// Category ordering for the delivery menu, the printed Delivery Order Form and
// the Packing & Delivery List: deliveryCategoryTableOrder(), falling back to
// the original six when picklist.db or its categories table is missing. Any
// categories present in the data but not in this list get appended in
// encounter order.
function deliveryCategoryOrder(array $items): array {
    $canonical = deliveryCategoryTableOrder(picklistDB())
              ?? ['DAIRY', 'DRY GOODS', 'FROZEN ITEMS', 'SPECIALS', 'PRODUCE', 'OTHER ITEMS'];
    $out = [];
    foreach ($canonical as $c) {
        if (isset($items[$c])) $out[] = $c;
    }
    foreach (array_keys($items) as $c) {
        $c = (string)$c; // PHP turns a numeric-string key into an int
        if (!in_array($c, $out, true)) $out[] = $c;
    }
    return $out;
}

// The category that starts a new page on the printed Delivery Order Form and
// Packing & Delivery List, set by the administrator with "Add Split" on
// index.php; '' = no split (a client's sheet then takes another page only when
// the last one is full). See deliverySplitStart() for a client whose sheet
// lacks that category.
function deliveryFormSplitCategory(): string {
    return (string)(setting('delivery_form_split', '') ?? '');
}

// Where the administrator's split starts a new page on one client's printed
// sheet, given that sheet's categories in delivery order: the split category,
// or the first of $cats after it in the full category order when this sheet
// lacks it (a kids-only category for a client without children, a category
// out of stock today, or one with nothing on this client's order). Null when
// no split is set, when that would be the sheet's first category (the page
// before the break would have no items), or when nothing on it comes after.
function deliverySplitStart(array $cats): ?string {
    $split = deliveryFormSplitCategory();
    if ($split === '' || !$cats) return null;
    $cats  = array_map('strval', $cats);
    $order = deliveryCategoryOrder(array_fill_keys(array_merge($cats, [$split]), true));
    $pos   = array_flip(array_map('strval', $order));
    foreach ($cats as $i => $cat) {
        if ($pos[$cat] >= $pos[$split]) return $i > 0 ? $cat : null;
    }
    return null;
}

// ── Delivery Order Form layout ──────────────────────────────────────────────
// Used by print_menus.php (what is printed) and deliveryMenuFlat() (what the
// AI upload is told to look for), so the two can't drift apart.

// The heading a category prints under on the order form: every category whose
// name contains "AT COUNTER" ("DAIRY AT COUNTER", "FROZEN ITEMS AT COUNTER")
// shares one. The on-screen menu and the packing list keep them separate.
const DELIVERY_COUNTER_HEADING = 'AT COUNTER';
function deliveryFormCategory(string $cat): string {
    return stripos($cat, DELIVERY_COUNTER_HEADING) !== false ? DELIVERY_COUNTER_HEADING : $cat;
}

// buildDeliveryItems()'s menu regrouped by order-form heading, in the delivery
// category order. AT COUNTER prints where the first of its categories would,
// with its items A-Z.
function deliveryFormMenu(array $menu): array {
    $out = [];
    foreach (deliveryCategoryOrder($menu) as $cat) {
        foreach ($menu[$cat] ?? [] as $it) $out[deliveryFormCategory($cat)][] = $it;
    }
    if (isset($out[DELIVERY_COUNTER_HEADING])) {
        usort($out[DELIVERY_COUNTER_HEADING], function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
    }
    return $out;
}

// deliverySplitStart() for the order form, whose headings ($cats) may include
// the shared AT COUNTER. A split set on any AT COUNTER category starts the new
// page at that heading. $menuCats is every category on today's menu, to place
// a split category this client's form lacks.
function deliveryFormSplitStart(array $cats, array $menuCats): ?string {
    $split = deliveryFormSplitCategory();
    if ($split === '' || !$cats) return null;
    $cats   = array_map('strval', $cats);
    $target = deliveryFormCategory($split);
    $at     = array_search($target, $cats, true);
    if ($at !== false) return $at > 0 ? $target : null;

    $order = deliveryCategoryOrder(array_fill_keys(array_merge($menuCats, [$split]), true));
    $pos   = [];
    foreach ($order as $i => $cat) $pos[deliveryFormCategory((string)$cat)] ??= $i;
    foreach ($cats as $i => $cat) {
        if (($pos[$cat] ?? PHP_INT_MAX) >= $pos[$target]) return $i > 0 ? $cat : null;
    }
    return null;
}

// Save a new delivery category order from the drag-and-drop on index.php.
// $shown is the categories the page showed, in their new order — only the ones
// with something in stock, so the rest keep their places: the shown names
// are dealt back into the positions shown names held before, and every
// category's delivery_sort_order is then rewritten to its index. Names not in
// menu_categories can't be stored and are ignored (they always list last).
// This is the one write the delivery side makes to picklist.db.
function saveDeliveryCategoryOrder(PDO $pdb, array $shown): void {
    $pdb->exec("PRAGMA busy_timeout = 5000"); // the counter kiosks poll this file
    // A PantryPrep page normally adds the column; cover the gap if none has
    // opened picklist.db since the upgrade.
    try { $pdb->exec("ALTER TABLE menu_categories ADD COLUMN delivery_sort_order INTEGER DEFAULT NULL"); } catch (\PDOException $e) {}

    $all = deliveryCategoryTableOrder($pdb);
    if (!$all) {
        throw new InvalidArgumentException('There are no categories to reorder yet.');
    }
    $known = array_flip($all);
    $moved = [];
    foreach ($shown as $name) {
        $name = (string)$name;
        if (isset($known[$name]) && !in_array($name, $moved, true)) $moved[] = $name;
    }
    $movedSet = array_flip($moved);
    $k = 0;
    foreach ($all as $i => $name) {
        if (isset($movedSet[$name])) $all[$i] = $moved[$k++];
    }

    $pdb->beginTransaction();
    try {
        $upd = $pdb->prepare("UPDATE menu_categories SET delivery_sort_order = ? WHERE name = ?");
        foreach ($all as $i => $name) $upd->execute([$i, $name]);
        $pdb->commit();
    } catch (\Throwable $e) {
        $pdb->rollBack();
        throw $e;
    }
}

// The delivery-menu category of every item name a delivery order's scan rows
// can carry, keyed by lowercased name, for grouping the Packing & Delivery
// List. Mirrors buildDeliveryItems() — every config item files under its
// admin category (a sized one as each "<name> <size>") — but ignores stock and
// the unavailable flag, since an order can hold an item that has since run
// out. Names with no config item (only on orders placed before the menu was
// limited to order-form items) fall back to PRODUCE or DRY GOODS.
function deliveryCategoryByName(PDO $foodscanDb, ?PDO $picklistDb): array {
    $produceNames = [];
    try {
        foreach ($foodscanDb->query("SELECT generic_name FROM produce_lookup")->fetchAll() as $r) {
            $produceNames[strtolower($r['generic_name'])] = true;
        }
    } catch (\PDOException $e) { /* ignore */ }

    $out = [];
    if ($picklistDb) {
        try {
            $rows = $picklistDb->query(
                "SELECT category, item_name, COALESCE(has_detail, 0) AS has_detail,
                        COALESCE(size_options, '') AS size_options
                   FROM config_items"
            )->fetchAll();
        } catch (\PDOException $e) { $rows = []; }
        foreach ($rows as $cfg) {
            $nameLc = strtolower($cfg['item_name']);
            $sizes  = array_values(array_filter(array_map('trim',
                        explode(',', (string)$cfg['size_options']))));
            if ((int)$cfg['has_detail'] === 1 && $sizes) {
                foreach ($sizes as $sz) {
                    $out[strtolower($cfg['item_name'] . ' ' . $sz)] = $cfg['category'];
                }
            } else {
                $out[$nameLc] = $cfg['category'];
            }
        }
    }
    foreach (array_keys($produceNames) as $lc) {
        if (!isset($out[$lc])) $out[$lc] = 'PRODUCE';
    }
    return $out; // anything missing here is DRY GOODS, as on the menu
}

// Decide how to translate a selected item into a scan row + inventory delta.
// Mirrors the family_factor calculation in menucounter/submit_order.php for
// config-backed items; falls back to "1 per each-unit inventory item, no
// decrement for lb-unit inventory" for inventory-only selections.
function deliveryItemQuantity(array $item, int $adults, int $children, float $familySize): array {
    // lb-unit config items are delivered BY WEIGHT, not by count. The weight in
    // pounds = family_factor × (adults + children ÷ 2): a child counts as half a
    // person, as in $familySize, but without its cap of 5. Inventory (also kept in lb)
    // is drawn down by that same weight, and the packing list shows it as lbs.
    if (!empty($item['has_factor']) && ($item['unit'] ?? 'each') === 'lb') {
        $factor = (float)($item['family_factor'] ?? 1.0);
        if ($factor <= 0) $factor = 1.0;
        $people = max(1, $adults + $children / 2);
        $weight = round($factor * $people * 100) / 100; // same rounding as calcAmount() in index.php
        if ($weight <= 0) $weight = $factor;
        return ['by_weight' => true, 'weight_lbs' => $weight, 'decrement' => true];
    }
    if (!empty($item['has_factor'])) {
        $useAdults   = (int)($item['use_adults']   ?? 0);
        $useChildren = (int)($item['use_children'] ?? 0);
        if ($useChildren && !$useAdults)      $count = $children;
        elseif ($useAdults && !$useChildren)  $count = $adults;
        else                                  $count = $familySize;
        if ($count < 1) $count = 1;
        $factor = (float)($item['family_factor'] ?? 1.0);
        if ($factor <= 0) $factor = 1.0;
        $qty = (int)ceil($count * $factor);
        if ($qty < 1) $qty = 1;
        return ['by_weight' => false, 'quantity' => $qty, 'decrement' => true];
    }
    // Inventory-only: 1 unit if 'each'; for 'lb' we have no weight, so we
    // still log the line but don't touch inventory.
    if (($item['unit'] ?? 'each') === 'lb') {
        return ['by_weight' => false, 'quantity' => 1, 'decrement' => false];
    }
    return ['by_weight' => false, 'quantity' => 1, 'decrement' => true];
}

// The Weight both printed sheets show for a by-weight line — the Delivery
// Order Form (print_menus.php) and the Packing & Delivery List
// (print_packing_lists.php) — so the two always agree. When the lb item has an
// Avg Wt (lb ea) on the Inventory page, the piece count that weight works out
// to follows it, "3 lb or 9 count", so the packer can fill the line either way.
// $eachFirst swaps the two, "9 count or 3 lb"; the packing list leads with the
// count.
// The count is rounded to the nearest whole piece and never drops below one.
// With no Avg Wt there is nothing to convert by, and the weight stands alone.
function deliveryWeightLabel(float $lbs, float $lbPerEach = 0.0, bool $eachFirst = false): string {
    $weight = rtrim(rtrim(number_format($lbs, 2, '.', ''), '0'), '.') . ' lb';
    if ($lbPerEach <= 0) return $weight;
    $each = max(1, (int)round($lbs / $lbPerEach)) . ' count';
    return $eachFirst ? $each . ' or ' . $weight : $weight . ' or ' . $each;
}

// Shared writer for delivery orders. Used by the kiosk (submit_delivery.php)
// AND by the AI upload processor (process_upload.php) so both paths produce
// identical rows in orders/scans/inventory.
//
// Inputs:
//   $clientId      saved-client id (0 = ad-hoc; no delivered_at stamp)
//   $group         'K-1'|'K-2'|'E-1'|'E-2'
//   $adults/$children  household size
//   $itemKeys      array of menu keys (e.g. 'c:7', 'i:Apples') to deliver
//   $sizesByKey    optional map of key -> chosen size for has_detail items, or a
//                  list of sizes: each one becomes its own line (the printed
//                  form has a checkbox per size, so several can be ticked)
//   $amountsByKey  optional map of key -> hand-adjusted amount (the kiosk's
//                  amount panel): pounds for a by-weight item, a whole count
//                  otherwise. Used in place of the calculated amount when it
//                  is a usable number (above 0, at most 500 lb / 999 each);
//                  anything else falls back to the calculation.
//
// Returns: ['ok'=>true, 'order_id'=>N, 'lines'=>[...]]  or
//          ['ok'=>false, 'error'=>'...']
//
// The order's note encodes the client id when present:
//   "DELIVERY · Client #5 · Group K-1 · 2A/1C"
// which still matches the existing `note LIKE 'DELIVERY %'` detector in the
// reports, and gives print_packing_lists.php a way to look up each pending
// client's most recent delivery order.
function persistDeliveryOrder(
    PDO $db, ?PDO $pdb,
    int $clientId, string $group,
    int $adults, int $children,
    array $itemKeys, array $sizesByKey = [], array $amountsByKey = []
): array {
    // Groups are now admin-editable (and a client may carry a group that was
    // later removed from the picker), so we only require a non-empty label
    // rather than matching a fixed list. The group is just a tag in the order
    // note; nothing downstream keys off specific values.
    $group = trim($group);
    if ($group === '' || mb_strlen($group) > 20) {
        return ['ok' => false, 'error' => 'A delivery group is required.'];
    }
    // An OrderAhead client is outside the delivery rotation: no delivery
    // order is ever recorded for one (the kiosk never offers them, and the
    // AI upload skips them; this catches a stale or hand-made request).
    if ($clientId > 0) {
        $oa = $db->prepare("SELECT orderahead FROM delivery_clients WHERE id = ?");
        $oa->execute([$clientId]);
        if ((int)$oa->fetchColumn() === 1) {
            return ['ok' => false, 'error' => "Client #{$clientId} is an OrderAhead client, outside the delivery rotation."];
        }
    }
    $adults   = max(1, $adults);
    $children = max(0, $children);
    $familySize = min($adults + ($children / 2), 5);
    if ($familySize < 1) $familySize = 1;

    // Re-derive the menu so only currently in-stock keys are honored — this
    // blocks stale/tampered keys and naturally drops items that sold out
    // between print and processing.
    $menu  = buildDeliveryItems($db, $pdb);
    $byKey = [];
    foreach ($menu as $rows) {
        foreach ($rows as $r) $byKey[$r['key']] = $r;
    }

    // The menu matches inventory without regard to case, but the count is
    // stored under one exact spelling. Scans and the decrement below both use
    // the inventory row's own spelling, or the UPDATE would match nothing.
    $invRow = $invRowLc = [];
    foreach ($db->query("SELECT generic_name, unit FROM inventory WHERE " . deliveryStockCondition() . "1")->fetchAll() as $r) {
        $invRow[$r['generic_name']] = $r;
        $invRowLc[strtolower($r['generic_name'])] = $r;
    }

    $lines = [];
    foreach ($itemKeys as $key) {
        if (!is_string($key) || !isset($byKey[$key])) continue;
        $item = $byKey[$key];
        $qd   = deliveryItemQuantity($item, $adults, $children, $familySize);
        $manual = $amountsByKey[$key] ?? null;
        if (is_string($manual) && is_numeric(trim($manual))) {
            $v = (float)trim($manual);
            if (!empty($qd['by_weight'])) {
                if ($v > 0 && $v <= 500) $qd['weight_lbs'] = round($v, 2);
            } elseif ($v >= 1 && $v <= 999 && floor($v) == $v) {
                $qd['quantity'] = (int)$v;
            }
        }

        if (!empty($item['has_detail'])) {
            $sizes = [];
            foreach ((array)($sizesByKey[$key] ?? []) as $size) {
                $size = is_string($size) ? trim($size) : '';
                if (in_array($size, $item['sizes'], true)) $sizes[$size] = true;
            }
            $sizes = $sizes ? array_map('strval', array_keys($sizes))
                            : array_slice($item['sizes'], 0, 1);
            $wanted = [];
            foreach ($sizes as $size) $wanted[] = $item['name'] . ' ' . $size;
        } else {
            $wanted = [$item['name']];
        }

        foreach ($wanted as $menuName) {
            $inv = $invRow[$menuName] ?? $invRowLc[strtolower($menuName)] ?? null;
            if ($inv === null) continue;

            if (!empty($qd['by_weight'])) {
                $lines[] = [
                    'generic_name' => $inv['generic_name'],
                    'unit'         => $inv['unit'],
                    'by_weight'    => true,
                    'weight_lbs'   => (float)$qd['weight_lbs'],
                    'quantity'     => 1,
                    'decrement'    => $qd['decrement'],
                ];
            } else {
                $lines[] = [
                    'generic_name' => $inv['generic_name'],
                    'unit'         => $inv['unit'],
                    'by_weight'    => false,
                    'weight_lbs'   => null,
                    'quantity'     => $qd['quantity'],
                    'decrement'    => $qd['decrement'],
                ];
            }
        }
    }

    if (empty($lines)) {
        return ['ok' => false, 'error' => 'No valid (in-stock) items selected.'];
    }

    $db->beginTransaction();
    try {
        $ts         = now();
        // Claim the client first, and only while still pending: two kiosks can
        // have the same client on screen, and the second must not record and
        // deduct the delivery again.
        if ($clientId > 0) {
            $claim = $db->prepare("UPDATE delivery_clients SET delivered_at = ? WHERE id = ? AND delivered_at IS NULL");
            $claim->execute([$ts, $clientId]);
            if ($claim->rowCount() === 0) {
                $db->rollBack();
                return ['ok' => false, 'error' => "Client #{$clientId} already has a delivery this round, "
                    . 'or is no longer on the client list. Nothing was saved. Reload the page to continue.'];
            }
        }
        $clientFrag = $clientId > 0 ? " · Client #{$clientId}" : '';
        $note       = "DELIVERY{$clientFrag} · Group {$group} · {$adults}A/{$children}C";

        $db->prepare(
            "INSERT INTO orders (started_at, ended_at, status, note) VALUES (?, ?, 'closed', ?)"
        )->execute([$ts, $ts, $note]);
        $orderId = (int)$db->lastInsertId();

        $insScan = $db->prepare(
            "INSERT INTO scans (order_id, barcode, generic_name, kind, quantity, weight_lbs, scanned_at)
             VALUES (?, '', ?, ?, ?, ?, ?)"
        );
        $decStmt = $db->prepare(
            "UPDATE inventory SET count = MAX(0, count - ?), updated_at = ? WHERE generic_name = ?"
        );
        foreach ($lines as $ln) {
            $kind = ($ln['unit'] === 'lb') ? 'produce' : 'packaged';
            if (!empty($ln['by_weight'])) {
                $insScan->execute([$orderId, $ln['generic_name'], $kind, 1, $ln['weight_lbs'], $ts]);
                if ($ln['decrement']) {
                    $decStmt->execute([$ln['weight_lbs'], $ts, $ln['generic_name']]);
                }
            } else {
                $insScan->execute([$orderId, $ln['generic_name'], $kind, $ln['quantity'], null, $ts]);
                if ($ln['decrement']) {
                    $decStmt->execute([$ln['quantity'], $ts, $ln['generic_name']]);
                }
            }
        }
        $db->commit();
        return ['ok' => true, 'order_id' => $orderId, 'note' => $note, 'lines' => $lines];
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'error' => 'Save failed: ' . $e->getMessage()];
    }
}

// Flatten the order form's menu into one entry per printed checkbox, in printed
// order. Returns [['form_name' => 'Butter Salted', 'key' => 'c:7', 'item' =>
// 'Butter', 'size' => 'Salted', 'category' => 'DAIRY'], ...]; an item with
// subtypes prints as one line, "Butter: [] Salted [] Unsalted". Used by process_upload.php
// to (a) hand the model the exact menu strings to match against, and (b)
// reverse the model's selections back into the menu keys persistDeliveryOrder
// expects.
function deliveryMenuFlat(PDO $db, ?PDO $pdb): array {
    $out = [];
    foreach (deliveryFormMenu(buildDeliveryItems($db, $pdb)) as $cat => $items) {
        $cat = (string)$cat;
        foreach ($items as $it) {
            if (!empty($it['has_detail'])) {
                foreach ($it['sizes'] as $sz) {
                    $out[] = [
                        'form_name' => $it['name'] . ' ' . $sz,
                        'key'       => $it['key'],
                        'item'      => $it['name'],
                        'size'      => $sz,
                        'category'  => $cat,
                    ];
                }
            } else {
                $out[] = [
                    'form_name' => $it['name'],
                    'key'       => $it['key'],
                    'item'      => $it['name'],
                    'size'      => null,
                    'category'  => $cat,
                ];
            }
        }
    }
    return $out;
}
