<?php
// Saved OrderAhead name mappings (orderahead_map) for the OrderAhead page.
//   GET                          → { ok, mappings: [{csv_name, csv_name_lc,
//                                     generic_name|null, unit, stale, updated_at}, ...] }
//   POST action=delete csv_name_lc=… → { ok, deleted }
// Mappings are created by submit_orderahead.php when staff map unmatched
// items. Deleting one only means that ItemName is asked about again on the
// next upload — it changes no inventory counts.
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
requireLoginAPI();

header('Content-Type: application/json');

$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action !== 'delete') {
        echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
        exit;
    }
    $lc = strtolower(trim((string)($_POST['csv_name_lc'] ?? '')));
    if ($lc === '') {
        echo json_encode(['ok' => false, 'error' => 'No mapping given.']);
        exit;
    }
    $st = $db->prepare("DELETE FROM orderahead_map WHERE csv_name_lc = ?");
    $st->execute([$lc]);
    echo json_encode(['ok' => true, 'deleted' => $st->rowCount()]);
    exit;
}

// A mapping is "stale" when its target no longer has an inventory row; the
// importer then treats it as unmapped and asks again.
$rows = $db->query(
    "SELECT m.csv_name, m.csv_name_lc, m.generic_name, m.updated_at,
            i.unit, (m.generic_name IS NOT NULL AND i.generic_name IS NULL) AS stale
       FROM orderahead_map m
       LEFT JOIN inventory i ON i.generic_name = m.generic_name
      ORDER BY m.csv_name COLLATE NOCASE"
)->fetchAll();
foreach ($rows as &$r) {
    $r['stale'] = (bool)$r['stale'];
}
unset($r);

echo json_encode(['ok' => true, 'mappings' => $rows]);
