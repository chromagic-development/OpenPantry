<?php
// Print OrderAhead Delivery Barcodes (client/client.php). A sheet with one row
// per OrderAhead client: the name, then the client's address barcode (C12,
// captioned CLIENT #12). Scanning a barcode at the label station
// (label/index.php) prints that client's address label. OrderAhead clients are
// never in the delivery rotation, so this sheet is where their barcodes live.
//
// ?client=all (default) lists every OrderAhead client A-Z; ?client=N just that
// one. Behind the admin login, like the other delivery printouts.
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/barcode.php';
requireLogin();

$db = getDB();

$want = (string)($_GET['client'] ?? 'all');
$sql  = "SELECT id, name, grp FROM delivery_clients WHERE orderahead = 1";
$params = [];
if ($want !== 'all') {
    $sql .= " AND id = ?";
    $params[] = (int)$want;
}
$sql .= " ORDER BY name COLLATE NOCASE, id";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$clients = $stmt->fetchAll();

$title = $want === 'all' ? 'All clients' : ($clients[0]['name'] ?? 'Client');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<link rel="icon" type="image/x-icon" href="../menucounter/favicon.ico">
<link rel="apple-touch-icon" href="../apple-touch-icon.png">
<title>OrderAhead Delivery Barcodes — <?= htmlspecialchars($title) ?></title>
<style>
  body { font-family: Arial, Helvetica, sans-serif; margin: 0; color: #000; background: #fff; }
  .controls {
    padding: 10px 14px; background: #f4f1e6; border-bottom: 1px solid #ccc;
    display: flex; align-items: center; gap: 10px; font-size: .9rem;
  }
  .controls button {
    font: inherit; padding: 6px 12px; cursor: pointer;
    border: 1px solid #888; background: #fff; border-radius: 4px;
  }
  @page { size: letter portrait; margin: 0.5in; }
  .sheet { width: 7.5in; margin: 0.5in auto; }
  @media screen { body { background: #e6e6e6; } .sheet { background: #fff; padding: 0.3in; } }
  h1 { margin: 0 0 4px 0; font-size: 18pt; }
  .subhead { font-size: 10pt; color: #555; margin-bottom: 14px; }
  table.bc { width: 100%; border-collapse: collapse; }
  table.bc th {
    text-align: left; font-size: 9pt; text-transform: uppercase; color: #555;
    border-bottom: 1.5px solid #000; padding: 4px 8px;
  }
  table.bc td { padding: 12px 8px; border-bottom: 1px solid #bbb; vertical-align: middle; }
  table.bc tr { break-inside: avoid; page-break-inside: avoid; }
  table.bc td.name { font-size: 14pt; font-weight: 700; }
  table.bc td.name .grp { display: block; font-size: 10pt; font-weight: 400; color: #555; margin-top: 2px; }
  table.bc td.code { width: 2.4in; }
<?= DELIVERY_CLIENT_BARCODE_CSS ?>
  .empty { padding: 30px; text-align: center; color: #555; font-style: italic; }
  @media print {
    .controls { display: none; }
    .sheet { margin: 0; padding: 0; }
  }
</style>
</head>
<body>

<div class="controls">
  <strong>Print Preview</strong>
  <span>&middot; <?= htmlspecialchars($title) ?></span>
  <span>&middot; <?= count($clients) ?> client(s)</span>
  <span style="margin-left:auto;"></span>
  <button type="button" onclick="window.print()">🖨 Print</button>
  <button type="button" onclick="window.close()">Close</button>
</div>

<div class="sheet">
  <h1>OrderAhead Delivery Barcodes</h1>
  <div class="subhead">Scan a barcode at the label station to print that client's address label.</div>

  <?php if (!$clients): ?>
    <div class="empty">No OrderAhead clients to print. Tick OrderAhead on a client in the client list first.</div>
  <?php else: ?>
    <table class="bc">
      <thead><tr><th>Client</th><th>Address Barcode</th></tr></thead>
      <tbody>
        <?php foreach ($clients as $c): ?>
          <tr>
            <td class="name"><?= htmlspecialchars($c['name']) ?>
              <span class="grp">Group <?= htmlspecialchars($c['grp']) ?></span></td>
            <td class="code"><?= deliveryClientBarcodeHtml((int)$c['id'], 2.0, 0.5) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

</body>
</html>
