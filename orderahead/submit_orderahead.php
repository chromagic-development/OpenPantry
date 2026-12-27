<?php
// AJAX endpoint for the OrderAhead Distribution Report upload. Parses
// the uploaded CSV, finds the ItemName / Quantity / TotalPounds columns
// by header name (case-insensitive), aggregates per-item totals so
// duplicate rows for the same item sum, then resolves every ItemName to an
// inventory item:
//   1. an exact (case-insensitive) match on inventory.generic_name, else
//   2. a mapping sent with this request (the page's "Try Again"), else
//   3. a mapping saved in orderahead_map by an earlier upload.
// A mapping may also say "ignore" (generic_name NULL): nothing is deducted.
//
// All or nothing: if any row with a non-zero Quantity or TotalPounds can't
// be resolved, NOTHING is deducted and the response lists those rows under
// `unmapped` (with the inventory list to choose from) so staff can map them
// and resubmit the same file. Otherwise, in a single transaction:
//   1. Saves the mappings sent with this request.
//   2. Decrements inventory per resolved item, summing every CSV name that
//      resolves to the same item:
//        unit == 'each' → subtract aggregated Quantity
//        unit == 'lb'   → subtract aggregated TotalPounds
//   3. Records the import as a closed `orders` row tagged
//        "ORDER AHEAD · <filename>"
//      with one `scans` row per deduction. orders_listing.php detects the
//      ORDER AHEAD prefix and renders an "OrderAhead delivery" pill;
//      volume_report.php picks the scans up automatically because it
//      aggregates the scans table by day.
//
// A report that was already deducted is not deducted again unless the request
// says `again=1`: orderahead_imports remembers each import by its contents, and
// the page asks staff before resending.
//
// Request: multipart POST with `csv` (the file), optional `again`, and optional
// `mappings`, a JSON object
//   { "<ItemName from CSV>": "<inventory generic_name>" | "" }
// where "" means ignore.
//
// Returns JSON, one of
//   { ok: true, already_imported: true, filename, imported_at, order_id }
// or
//   { ok: true, needs_mapping: true, rows,
//     unmapped: [{name, qty, lbs}, ...], inventory: [{name, unit}, ...] }
// or
//   { ok: true, rows, order_id, mapped_saved,
//     applied: [{name, unit, deducted, new_count, from: [csvName, ...]}, ...],
//     ignored: [{name, qty, lbs}, ...],
//     skipped: [{name, qty, lbs}, ...] }        // zero quantity
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
requireLoginAPI();

header('Content-Type: application/json');

if (empty($_FILES['csv']) || !is_array($_FILES['csv'])) {
    echo json_encode(['ok' => false, 'error' => 'No file was uploaded.']);
    exit;
}
$f = $_FILES['csv'];
if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    // Map the common PHP upload errors to something staff-readable.
    $errs = [
        UPLOAD_ERR_INI_SIZE   => 'The file is larger than the server upload limit.',
        UPLOAD_ERR_FORM_SIZE  => 'The file is larger than the form upload limit.',
        UPLOAD_ERR_PARTIAL    => 'The upload was interrupted — try again.',
        UPLOAD_ERR_NO_FILE    => 'No file was uploaded.',
        UPLOAD_ERR_NO_TMP_DIR => 'Server is missing a temp directory.',
        UPLOAD_ERR_CANT_WRITE => 'Server could not save the upload.',
        UPLOAD_ERR_EXTENSION  => 'A PHP extension blocked the upload.',
    ];
    $msg = $errs[$f['error']] ?? 'Upload failed.';
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}
if (!is_uploaded_file($f['tmp_name'])) {
    echo json_encode(['ok' => false, 'error' => 'Upload rejected.']);
    exit;
}

$fh = @fopen($f['tmp_name'], 'r');
if (!$fh) {
    echo json_encode(['ok' => false, 'error' => 'Could not read the uploaded file.']);
    exit;
}

// First record is the header row. Locate the three columns we care about
// by name (case-insensitive, whitespace-trimmed) so the importer keeps
// working if the export adds or reorders other columns.
$header = fgetcsv($fh, 0, ",", "\"", "\\");
if (!$header || !is_array($header)) {
    fclose($fh);
    echo json_encode(['ok' => false, 'error' => 'CSV is empty or unreadable.']);
    exit;
}
// Strip a UTF-8 byte-order mark from the first header cell, so a file saved
// by Excel still finds its first column.
if (isset($header[0])) $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
$norm = array_map(function ($h) { return strtolower(trim((string)$h)); }, $header);
$idxName = array_search('itemname',    $norm, true);
$idxQty  = array_search('quantity',    $norm, true);
$idxLbs  = array_search('totalpounds', $norm, true);
if ($idxName === false || $idxQty === false || $idxLbs === false) {
    fclose($fh);
    echo json_encode(['ok' => false,
        'error' => 'CSV must include ItemName, Quantity, and TotalPounds columns.']);
    exit;
}

// Aggregate per-item totals. Duplicate rows for the same ItemName (case
// differences, multiple shipments in one report) collapse to one entry.
$totals = []; // lcName => ['name' => display, 'qty' => float, 'lbs' => float]
$rowCount = 0;
while (($row = fgetcsv($fh, 0, ",", "\"", "\\")) !== false) {
    if ($row === [null] || $row === false) continue; // blank line
    // Skip rows that are short — the CSV might have trailing blank lines.
    if (count($row) <= max($idxName, $idxQty, $idxLbs)) continue;
    $name = trim((string)($row[$idxName] ?? ''));
    if ($name === '') continue;
    $rowCount++;
    $qty = (float)str_replace(',', '', (string)$row[$idxQty]);
    $lbs = (float)str_replace(',', '', (string)$row[$idxLbs]);
    $lc  = strtolower($name);
    if (!isset($totals[$lc])) {
        $totals[$lc] = ['name' => $name, 'qty' => 0.0, 'lbs' => 0.0];
    }
    $totals[$lc]['qty'] += $qty;
    $totals[$lc]['lbs'] += $lbs;
}
fclose($fh);

if (!$totals) {
    echo json_encode([
        'ok'      => true,
        'rows'    => 0,
        'applied' => [],
        'ignored' => [],
        'skipped' => [],
    ]);
    exit;
}

$db = getDB();

// Has this report been deducted before? Hashed from the totals, sorted by name,
// so the filename, row order and a re-save in Excel make no difference. Checked
// here so staff hear it before mapping anything, and claimed again inside the
// transaction below in case two uploads of it arrive together.
$hashRows = [];
foreach ($totals as $lc => $t) {
    $hashRows[] = $lc . "\t" . sprintf('%.4f', $t['qty']) . "\t" . sprintf('%.4f', $t['lbs']);
}
sort($hashRows, SORT_STRING);
$contentHash = hash('sha256', implode("\n", $hashRows));
$again = ($_POST['again'] ?? '') === '1';

function alreadyImportedReply(PDO $db, string $hash): ?array {
    $st = $db->prepare("SELECT order_id, filename, imported_at FROM orderahead_imports WHERE content_hash = ?");
    $st->execute([$hash]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) return null;
    return [
        'ok'               => true,
        'already_imported' => true,
        'filename'         => $r['filename'],
        'imported_at'      => date('M j, Y g:i A', strtotime($r['imported_at'])),
        'order_id'         => (int)$r['order_id'],
    ];
}
if (!$again && ($prior = alreadyImportedReply($db, $contentHash))) {
    echo json_encode($prior);
    exit;
}

// Pull inventory keyed by lowercased name (for exact matching) and by its
// stored spelling (for validating mapping targets). Inventory is the
// authoritative spelling/unit; the CSV name is only used as a key.
$invByLc   = [];
$invByName = [];
foreach ($db->query("SELECT generic_name, count, unit FROM inventory") as $r) {
    $invByLc[strtolower($r['generic_name'])] = $r;
    $invByName[$r['generic_name']] = $r;
}

// Mappings sent with this request (the page's "Try Again"). Keyed by the
// lowercased CSV name; value is a generic_name, or null for "ignore".
$submitted = [];
$rawMap = $_POST['mappings'] ?? '';
if ($rawMap !== '') {
    $decoded = json_decode((string)$rawMap, true);
    if (!is_array($decoded)) {
        echo json_encode(['ok' => false, 'error' => 'The item mappings could not be read — try again.']);
        exit;
    }
    foreach ($decoded as $csvName => $target) {
        $lc = strtolower(trim((string)$csvName));
        if ($lc === '') continue;
        $target = trim((string)$target);
        if ($target === '') {
            $submitted[$lc] = null;
        } elseif (isset($invByName[$target])) {
            $submitted[$lc] = $target;
        } else {
            // Picked from the page's list, but gone since (merged or deleted
            // on another screen). Refuse rather than guess.
            echo json_encode(['ok' => false, 'error' =>
                '"' . $target . '" is no longer in inventory. Upload the file again to refresh the list.']);
            exit;
        }
    }
}

// Mappings saved by earlier uploads.
$stored = [];
foreach ($db->query("SELECT csv_name_lc, generic_name FROM orderahead_map") as $r) {
    $stored[$r['csv_name_lc']] = $r['generic_name'];
}

// Resolve every CSV item. $byTarget collects what each inventory item will
// be charged, summed across every CSV name that resolves to it.
$byTarget = [];   // generic_name => ['qty', 'lbs', 'from' => [mapped csv names]]
$unmapped = [];
$ignored  = [];
$skipped  = [];
$toSave   = [];   // lc => ['name' => csv display name, 'target' => generic_name|null]
foreach ($totals as $lc => $t) {
    $isZero = $t['qty'] <= 0 && $t['lbs'] <= 0;
    $via    = 'exact';
    if (isset($invByLc[$lc])) {
        $target = $invByLc[$lc]['generic_name'];
    } elseif (array_key_exists($lc, $submitted)) {
        $target = $submitted[$lc];
        $via    = 'new';
        $toSave[$lc] = ['name' => $t['name'], 'target' => $target];
    } elseif (array_key_exists($lc, $stored)
              && ($stored[$lc] === null || isset($invByName[$stored[$lc]]))) {
        $target = $stored[$lc];
        $via    = 'saved';
    } else {
        // No match and no usable mapping. A zero-quantity row would deduct
        // nothing anyway, so it doesn't hold up the import.
        if ($isZero) {
            $skipped[] = ['name' => $t['name'], 'qty' => $t['qty'], 'lbs' => $t['lbs']];
        } else {
            $unmapped[] = ['name' => $t['name'], 'qty' => $t['qty'], 'lbs' => $t['lbs']];
        }
        continue;
    }
    if ($target === null) {
        $ignored[] = ['name' => $t['name'], 'qty' => $t['qty'], 'lbs' => $t['lbs']];
        continue;
    }
    if (!isset($byTarget[$target])) {
        $byTarget[$target] = ['qty' => 0.0, 'lbs' => 0.0, 'from' => [], 'names' => []];
    }
    $byTarget[$target]['qty'] += $t['qty'];
    $byTarget[$target]['lbs'] += $t['lbs'];
    $byTarget[$target]['names'][] = $t['name'];
    if ($via !== 'exact') $byTarget[$target]['from'][] = $t['name'];
}

if ($unmapped) {
    // Stop before touching anything: staff map these rows and resend.
    $inventory = [];
    foreach ($invByName as $name => $r) {
        $inventory[] = ['name' => $name, 'unit' => (string)$r['unit']];
    }
    usort($inventory, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
    echo json_encode([
        'ok'            => true,
        'needs_mapping' => true,
        'rows'          => $rowCount,
        'unmapped'      => $unmapped,
        'inventory'     => $inventory,
    ]);
    exit;
}

$applied = [];
$orderId = null;

// Filename of the upload — used as the second segment of the orders.note
// so multiple imports per day stay distinguishable. Strip anything that
// could break the "PREFIX · …" parsing convention.
$origName = isset($f['name']) ? basename((string)$f['name']) : 'upload.csv';
$origName = str_replace(['·', "\r", "\n"], ['-', '', ''], $origName);
if (strlen($origName) > 80) $origName = substr($origName, 0, 80);

$db->beginTransaction();
try {
    $ts = now();

    // Save the new mappings first — they're kept even if every item they
    // point at turns out to be zero quantity in this particular report.
    if ($toSave) {
        $save = $db->prepare(
            "INSERT INTO orderahead_map (csv_name_lc, csv_name, generic_name, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(csv_name_lc) DO UPDATE SET
               csv_name     = excluded.csv_name,
               generic_name = excluded.generic_name,
               updated_at   = excluded.updated_at"
        );
        foreach ($toSave as $lc => $m) {
            $save->execute([$lc, $m['name'], $m['target'], $ts, $ts]);
        }
    }

    $upd = $db->prepare(
        "UPDATE inventory SET count = MAX(0, count - ?), updated_at = ? WHERE generic_name = ?"
    );
    // Collect per-line metadata we'll need for the scans rows below — we
    // can't insert scans yet because we don't have the order_id until we
    // know there's at least one applied line worth saving.
    $scanLines = [];
    foreach ($byTarget as $target => $agg) {
        $inv  = $invByName[$target];
        $unit = $inv['unit'];
        // Pick which CSV column to apply, per the spec.
        $deduct = ($unit === 'lb')
            ? round((float)$agg['lbs'], 2)
            : (int)round((float)$agg['qty']);
        if ($deduct <= 0) {
            // Nothing to do (zero in the column this unit reads) — list the
            // CSV rows as skipped so staff see why the item didn't change.
            foreach ($agg['names'] as $n) {
                $t = $totals[strtolower($n)];
                $skipped[] = ['name' => $t['name'], 'qty' => $t['qty'], 'lbs' => $t['lbs']];
            }
            continue;
        }
        $upd->execute([$deduct, $ts, $target]);
        // New on-hand: SQLite's MAX(0, …) clamps to 0, so mirror that here
        // for the response rather than reading the row back.
        $newCount = max(0.0, (float)$inv['count'] - (float)$deduct);
        $applied[] = [
            'name'      => $target,
            'unit'      => $unit,
            'deducted'  => $deduct,
            'new_count' => $newCount,
            'from'      => $agg['from'],
        ];
        // Stage the matching scans row data. lb items go in as
        // kind=produce with weight_lbs set; each items as kind=packaged
        // with quantity set — mirrors persistDeliveryOrder().
        $scanLines[] = [
            'name'    => $target,
            'unit'    => $unit,
            'deduct'  => $deduct,
        ];
    }

    // Persist the import as a closed order + per-item scans, but only if
    // at least one deduction actually applied. An all-skipped import is
    // a no-op and doesn't deserve an orders row.
    if (!empty($scanLines)) {
        $note = "ORDER AHEAD · {$origName}";
        $db->prepare(
            "INSERT INTO orders (started_at, ended_at, status, note) VALUES (?, ?, 'closed', ?)"
        )->execute([$ts, $ts, $note]);
        $orderId = (int)$db->lastInsertId();

        // Record the import. When another upload of the same report got here
        // first, undo everything and answer as if it had been seen above.
        $claim = $db->prepare(
            "INSERT INTO orderahead_imports (content_hash, order_id, filename, imported_at)
             VALUES (?, ?, ?, ?)
             ON CONFLICT(content_hash) DO " . ($again
                ? "UPDATE SET order_id = excluded.order_id, filename = excluded.filename,
                              imported_at = excluded.imported_at"
                : "NOTHING")
        );
        $claim->execute([$contentHash, $orderId, $origName, $ts]);
        if ($claim->rowCount() === 0) {
            $db->rollBack();
            echo json_encode(alreadyImportedReply($db, $contentHash));
            exit;
        }

        $insScan = $db->prepare(
            "INSERT INTO scans (order_id, barcode, generic_name, kind, quantity, weight_lbs, scanned_at)
             VALUES (?, '', ?, ?, ?, ?, ?)"
        );
        foreach ($scanLines as $ln) {
            $kind = ($ln['unit'] === 'lb') ? 'produce' : 'packaged';
            if ($ln['unit'] === 'lb') {
                $insScan->execute([$orderId, $ln['name'], $kind, 1, (float)$ln['deduct'], $ts]);
            } else {
                $insScan->execute([$orderId, $ln['name'], $kind, (int)$ln['deduct'], null, $ts]);
            }
        }
    }

    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo json_encode(['ok' => false, 'error' => 'Import failed: ' . $e->getMessage()]);
    exit;
}

echo json_encode([
    'ok'           => true,
    'rows'         => $rowCount,
    'order_id'     => $orderId,
    'mapped_saved' => count($toSave),
    'applied'      => $applied,
    'ignored'      => $ignored,
    'skipped'      => $skipped,
]);
