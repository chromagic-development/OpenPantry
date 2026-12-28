<?php
header('Content-Type: application/json');
require_once 'db.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── Access control ───────────────────────────────────────────────────────────
// Each action gets the gate of the page that calls it, so this endpoint is
// never easier to reach than the UI in front of it:
//   * Item admin (admin/admin.php): the fp_admin_auth cookie, administrator or
//     supervisor. No network wall, because admin.php has none (it is used
//     off-site). save_config also limits what a supervisor may change, below.
//   * Everything else is the pick queue (orders/orders.php): no login, since
//     volunteers never sign in, but the same network + allowed-hours wall as
//     that page. `access_denied` makes it show its "server refused this
//     computer" window.
// Writes must be POST: the cookie is SameSite=Lax, which a cross-site link (a
// top-level GET) still carries, and a bodiless save_notes would blank the
// banner. The order form (index.php -> submit_order.php) never calls this file.
function mcRefuse(int $status, array $reply): void {
    http_response_code($status);
    echo json_encode(['success' => false] + $reply);
    exit;
}

if (in_array($action, ['get_config', 'save_notes', 'save_config'], true)) {
    if (foodscanAuthRole() === '') {
        mcRefuse(403, ['error' => 'You are not signed in. Reload the admin page and sign in again.']);
    }
} else {
    $denied = foodscanAccessDenial();
    if ($denied !== '') {
        mcRefuse(403, [
            'access_denied' => $denied,
            'error'         => $denied === 'network' ? 'Network not allowed' : 'Outside permitted access hours',
        ]);
    }
}
if (!in_array($action, ['get_config', 'get_orders'], true)
    && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    mcRefuse(405, ['error' => 'This action must be sent as a POST.']);
}

try {
    $db = getDB();

    switch ($action) {

        // ── Toggle a single item completed ──────────────────────────────
        case 'toggle_item':
            $itemId = (int)($_POST['item_id'] ?? 0);
            $completed = (int)($_POST['completed'] ?? 0);
            $stmt = $db->prepare("UPDATE order_items SET completed = ? WHERE id = ?");
            $stmt->execute([$completed, $itemId]);

            // Check if ALL items for this order are now complete
            $stmt2 = $db->prepare(
                "SELECT order_id FROM order_items WHERE id = ?"
            );
            $stmt2->execute([$itemId]);
            $row = $stmt2->fetch(PDO::FETCH_ASSOC);
            $orderId = $row['order_id'];

            $total     = $db->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ?");
            $total->execute([$orderId]);
            $done      = $db->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ? AND completed = 1");
            $done->execute([$orderId]);

            echo json_encode([
                'success'    => true,
                'total'      => (int)$total->fetchColumn(),
                'completed'  => (int)$done->fetchColumn(),
                'order_id'   => $orderId,
            ]);
            break;

        // ── Complete an entire order ─────────────────────────────────────
        // The client's name is only needed while the order is being picked, so
        // it is blanked in the same statement that completes the order (notes
        // too, in case they ever hold anything personal). Household size, date
        // and items stay for the reports. '' rather than NULL: the column is
        // NOT NULL.
        case 'complete_order':
            $orderId = (int)($_POST['order_id'] ?? 0);
            $db->prepare("UPDATE orders SET status = 'complete', name = '', notes = '' WHERE id = ?")->execute([$orderId]);
            echo json_encode(['success' => true]);
            break;

        // ── Delete / cancel an order ─────────────────────────────────────
        case 'delete_order':
            $orderId = (int)($_POST['order_id'] ?? 0);
            $db->prepare("DELETE FROM order_items WHERE order_id = ?")->execute([$orderId]);
            $db->prepare("DELETE FROM orders WHERE id = ?")->execute([$orderId]);
            echo json_encode(['success' => true]);
            break;

        // ── Duplicate a single item in an order ─────────────────────────
        case 'duplicate_order_item':
            $itemId  = (int)($_POST['item_id']  ?? 0);
            $orderId = (int)($_POST['order_id'] ?? 0);
            $src = $db->prepare("SELECT category, item_name, item_detail, config_item_id FROM order_items WHERE id = ? AND order_id = ?");
            $src->execute([$itemId, $orderId]);
            $srcRow = $src->fetch(PDO::FETCH_ASSOC);
            if (!$srcRow) { echo json_encode(['success'=>false,'error'=>'Item not found']); break; }
            $ins = $db->prepare("INSERT INTO order_items (order_id, category, item_name, item_detail, completed, config_item_id) VALUES (?,?,?,?,0,?)");
            $ins->execute([$orderId, $srcRow['category'], $srcRow['item_name'], $srcRow['item_detail'], $srcRow['config_item_id']]);
            $newId = (int)$db->lastInsertId();
            $total = $db->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ?");
            $total->execute([$orderId]);
            $done  = $db->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ? AND completed = 1");
            $done->execute([$orderId]);
            echo json_encode(['success'=>true,'new_id'=>$newId,'total'=>(int)$total->fetchColumn(),'completed'=>(int)$done->fetchColumn()]);
            break;

        // ── Remove a single item from an order ───────────────────────────
        case 'remove_order_item':
            $itemId  = (int)($_POST['item_id']  ?? 0);
            $orderId = (int)($_POST['order_id'] ?? 0);
            $db->prepare("DELETE FROM order_items WHERE id = ? AND order_id = ?")->execute([$itemId, $orderId]);
            $total = $db->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ?");
            $total->execute([$orderId]);
            $done  = $db->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ? AND completed = 1");
            $done->execute([$orderId]);
            echo json_encode([
                'success'   => true,
                'total'     => (int)$total->fetchColumn(),
                'completed' => (int)$done->fetchColumn(),
            ]);
            break;

        // ── Fetch live order queue for employee dashboard ────────────────
        case 'get_orders':
            $stmt = $db->query(
                "SELECT o.id, o.name, o.adults, o.children, o.week_date, o.notes,
                        o.created_at, o.status,
                        COUNT(oi.id) as total_items,
                        SUM(oi.completed) as completed_items
                 FROM orders o
                 LEFT JOIN order_items oi ON oi.order_id = o.id
                 WHERE o.status = 'pending'
                 GROUP BY o.id
                 ORDER BY o.created_at ASC"
            );
            $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($orders as &$order) {
                $istmt = $db->prepare(
                    "SELECT id, category, item_name, item_detail, completed
                     FROM order_items WHERE order_id = ?
                     ORDER BY category, id"
                );
                $istmt->execute([$order['id']]);
                $order['items'] = $istmt->fetchAll(PDO::FETCH_ASSOC);
            }

            echo json_encode(['success' => true, 'orders' => $orders]);
            break;

        // ── Admin: get config items ──────────────────────────────────────
        case 'get_config':
            $stmt = $db->query(
                "SELECT * FROM config_items ORDER BY category, sort_order, id"
            );
            echo json_encode([
                'success'      => true,
                'items'        => $stmt->fetchAll(PDO::FETCH_ASSOC),
                'client_notes' => menuSetting($db, 'client_notes'),
            ]);
            break;

        // ── Admin: save "Special Notes to Clients" (order-form banner) ───
        case 'save_notes':
            setMenuSetting($db, 'client_notes', trim($_POST['notes'] ?? ''));
            echo json_encode(['success' => true]);
            break;

        // ── Admin: save config items ─────────────────────────────────────
        case 'save_config':
            $body  = json_decode(file_get_contents('php://input'), true) ?: [];
            $items = $body['items'] ?? [];
            // The ids the admin page loaded. Only those may be deleted for being
            // left out of the save: an item added since the page loaded (the
            // Inventory page adds one when Deliverable is ticked) is kept. A page
            // that doesn't send known_ids (one cached from before) gets the old
            // rule: anything not sent is deleted.
            $knownIds = isset($body['known_ids']) && is_array($body['known_ids'])
                ? array_map('intval', $body['known_ids']) : null;

            // Only a signed-in admin page may save (the fp_admin_auth cookie
            // the admin login sets). The administrator may change anything; a
            // supervisor may only turn items On or Off and mark them
            // Unavailable -- enforced here, since the page itself no longer
            // asks for a password.
            $role = foodscanAuthRole();
            if ($role === '') {
                http_response_code(403);
                echo json_encode(['success' => false,
                    'error' => 'You are not signed in. Reload the admin page and sign in again.']);
                break;
            }

            // Hold the write lock from the duplicate check through the last
            // write, so nothing can slip a same-named item in between.
            $db->exec('BEGIN IMMEDIATE');
            try {

            if ($role === 'supervisor') {
                $stored = [];
                foreach ($db->query("SELECT * FROM config_items")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $stored[(int)$r['id']] = $r;
                }
                $str  = fn($v): string => trim((string)($v ?? ''));
                $deny = fn(string $what) => new InvalidArgumentException(
                    'A supervisor can only turn items On or Off and mark them Unavailable. '
                    . 'Sign in with the administrator password to ' . $what . '.');
                $sent = [];
                foreach ($items as $item) {
                    $id = isset($item['id']) ? (int)$item['id'] : 0;
                    if (!$id || !isset($stored[$id])) throw $deny('add items');
                    $old = $stored[$id];
                    if ($str($item['category'] ?? '') !== $str($old['category'])
                        || (int)($item['has_detail'] ?? 0) !== (int)($old['has_detail'] ?? 0)
                        || $str($item['detail_label'] ?? '') !== $str($old['detail_label'])
                        || $str($item['size_options'] ?? '') !== $str($old['size_options'])
                        || abs((float)($item['family_factor'] ?? 1) - (float)($old['family_factor'] ?? 1)) > 1e-9
                        || (int)($item['use_adults'] ?? 0) !== (int)($old['use_adults'] ?? 0)
                        || (int)($item['use_children'] ?? 0) !== (int)($old['use_children'] ?? 0)) {
                        throw $deny('change ' . $old['item_name']);
                    }
                    $sent[$id] = $item;
                }
                foreach ($knownIds ?? array_keys($stored) as $id) {
                    if (isset($stored[$id]) && !isset($sent[$id])) throw $deny('remove items');
                }
                // Only the two columns a supervisor may change; the order of
                // the list is left as stored.
                $upd = $db->prepare("UPDATE config_items SET active = ?, unavailable = ? WHERE id = ?");
                foreach ($sent as $id => $item) {
                    $upd->execute([(int)($item['active'] ?? 1), (int)($item['unavailable'] ?? 0), $id]);
                }
                $db->exec('COMMIT');
                echo json_encode(['success' => true]);
                break;
            }

            // Fetch current names for existing items before any changes
            $oldNames = [];
            $existing = $db->query("SELECT id, item_name FROM config_items")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($existing as $row) {
                $oldNames[(int)$row['id']] = $row['item_name'];
            }

            // No duplicate names. Every item this save adds, or renames, must
            // not share its name (case-insensitively, outer spaces ignored)
            // with any other item left on the list: the others sent, plus the
            // stored items this save keeps without sending (added since the
            // page loaded). Duplicates already stored and left alone by this
            // save don't block it.
            $normName = function ($n) {
                $n = trim(preg_replace('/\s+/u', ' ', (string)$n) ?? (string)$n);
                return function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
            };
            // Item names are view-only on the admin page: an existing item
            // keeps its stored name whatever is posted, and a new one must be a
            // Generic Name from inventory (saved in inventory's spelling).
            $inventoryNames = [];
            foreach (foodscanInventoryGenericNames() as $gn) $inventoryNames[$normName($gn)] = $gn;
            foreach ($items as $k => $item) {
                $id = isset($item['id']) ? (int)$item['id'] : 0;
                if ($id && isset($oldNames[$id])) {
                    $items[$k]['item_name'] = $oldNames[$id];
                    continue;
                }
                $gn = $inventoryNames[$normName($item['item_name'] ?? '')] ?? null;
                if ($gn === null) {
                    throw new InvalidArgumentException(
                        '"' . trim((string)($item['item_name'] ?? '')) . '" is not a Generic Name in inventory. '
                        . 'New items can only be chosen from inventory with + Add Item.'
                    );
                }
                $items[$k]['item_name'] = $gn;
            }

            $sentIds = [];
            foreach ($items as $item) {
                $id = isset($item['id']) ? (int)$item['id'] : 0;
                if ($id && isset($oldNames[$id])) $sentIds[$id] = true;
            }
            $nameCount = [];
            foreach ($items as $item) $nameCount[$normName($item['item_name'] ?? '')][] = $item['item_name'] ?? '';
            if ($knownIds !== null) {
                foreach ($oldNames as $id => $n) {
                    if (!isset($sentIds[$id]) && !in_array($id, $knownIds, true)) {
                        $nameCount[$normName($n)][] = $n;
                    }
                }
            }
            foreach ($items as $item) {
                $id = isset($item['id']) ? (int)$item['id'] : 0;
                $isNewOrRenamed = !($id && isset($oldNames[$id]))
                    || $normName($oldNames[$id]) !== $normName($item['item_name'] ?? '');
                if ($isNewOrRenamed && count($nameCount[$normName($item['item_name'] ?? '')]) > 1) {
                    throw new InvalidArgumentException(
                        trim(preg_replace('/\s+/u', ' ', (string)$item['item_name']) ?? '') . ' is already on the item list. '
                        . 'Rename or remove one of them, then save. (Reload the page if you '
                        . "don't see the other one: it may have been added from the Inventory page.)"
                    );
                }
            }

            // Track which IDs are in the new set (to delete removed items)
            $keptIds = [];

            $updateStmt = $db->prepare(
                "UPDATE config_items SET
                    category=:category, item_name=:item_name, has_detail=:has_detail,
                    detail_label=:detail_label, active=:active, sort_order=:sort_order,
                    unavailable=:unavailable, size_options=:size_options,
                    family_factor=:family_factor, use_adults=:use_adults, use_children=:use_children
                 WHERE id=:id"
            );
            $insertStmt = $db->prepare(
                "INSERT INTO config_items (category, item_name, has_detail, detail_label, active, sort_order, unavailable, size_options, family_factor, use_adults, use_children)
                 VALUES (:category, :item_name, :has_detail, :detail_label, :active, :sort_order, :unavailable, :size_options, :family_factor, :use_adults, :use_children)"
            );
            $updateOrderItems = $db->prepare(
                "UPDATE order_items SET item_name=:new_name, category=:new_cat WHERE config_item_id=:cid"
            );

            foreach ($items as $i => $item) {
                $params = [
                    ':category'      => $item['category'],
                    ':item_name'     => $item['item_name'],
                    ':has_detail'    => (int)($item['has_detail'] ?? 0),
                    ':detail_label'  => $item['detail_label'] ?? '',
                    ':active'        => (int)($item['active'] ?? 1),
                    ':sort_order'    => $i,
                    ':unavailable'   => (int)($item['unavailable'] ?? 0),
                    ':size_options'  => $item['size_options'] ?? '',
                    ':family_factor' => (float)($item['family_factor'] ?? 1.0),
                    ':use_adults'    => (int)($item['use_adults'] ?? 0),
                    ':use_children'  => (int)($item['use_children'] ?? 0),
                ];

                $existingId = isset($item['id']) ? (int)$item['id'] : 0;

                if ($existingId && isset($oldNames[$existingId])) {
                    // Existing item — UPDATE in place
                    $updateStmt->execute(array_merge($params, [':id' => $existingId]));
                    $keptIds[] = $existingId;

                    // Propagate item_name and category changes to order_items
                    if ($oldNames[$existingId] !== $item['item_name'] || true) {
                        $updateOrderItems->execute([
                            ':new_name' => $item['item_name'],
                            ':new_cat'  => $item['category'],
                            ':cid'      => $existingId,
                        ]);
                    }
                } else {
                    // New item — INSERT
                    $insertStmt->execute($params);
                    $keptIds[] = (int)$db->lastInsertId();
                }
            }

            // Delete config_items that were removed
            if ($knownIds !== null) {
                $del = $db->prepare("DELETE FROM config_items WHERE id = ?");
                foreach (array_diff($knownIds, $keptIds) as $goneId) $del->execute([$goneId]);
            } elseif (!empty($keptIds)) {
                $placeholders = implode(',', array_fill(0, count($keptIds), '?'));
                $db->prepare("DELETE FROM config_items WHERE id NOT IN ($placeholders)")->execute($keptIds);
            } else {
                $db->exec("DELETE FROM config_items");
            }

                $db->exec('COMMIT');
            } catch (\Throwable $e) {
                try { $db->exec('ROLLBACK'); } catch (\Throwable $e2) {}
                if ($e instanceof InvalidArgumentException) {
                    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
                    break;
                }
                throw $e;
            }

            echo json_encode(['success' => true]);
            break;

        default:
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
