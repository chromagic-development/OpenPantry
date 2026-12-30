<?php
// Printable per-client Packing & Delivery Lists for the current rotation.
// One list per delivered client in the selected group, showing the client's
// contact info, group, household, and the items + quantities recorded against
// their most recent delivery order. Items always print at 12pt, so the type
// stays large enough for most readers: a list that won't fit one page runs on
// over as many pages as it needs ("Page 2 of 3") rather than shrinking. The
// administrator's split ("Add Split" on index.php) starts a new page at its
// category here too, as on the Delivery Order Form.
//
// Filter: ?group=K-1|K-2|E-1|E-2|all (default: all)
// Scope:  enabled clients with delivered_at IS NOT NULL (i.e. processed
//         this round — either through the kiosk or via process_upload.php).
//
// Per-client order lookup keys off the encoded note format set by
// persistDeliveryOrder(): "DELIVERY · Client #N · …". The newest matching
// order wins, so re-processing a client (after a reset + new upload)
// naturally reprints with the latest items.
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/barcode.php';
requireLogin();

$db = getDB();

$validGroups = deliveryGroups();
$group       = (string)($_GET['group'] ?? 'all');
$groupFilter = in_array($group, $validGroups, true) ? $group : 'all';

$sql = "SELECT id, name, adults, children, grp, address, city, phone, alt_phone, notes
          FROM delivery_clients
         WHERE enabled = 1 AND orderahead = 0 AND delivered_at IS NOT NULL";
$params = [];
if ($groupFilter !== 'all') { $sql .= " AND grp = ?"; $params[] = $groupFilter; }
$sql .= " ORDER BY grp, sort_order, id";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$clients = array_map('fsDecryptClientFields', $stmt->fetchAll());

// For each client, find their most recent delivery order (note encodes the
// client id) and pull its scans. Skip clients with no detectable order.
$orderStmt = $db->prepare(
    "SELECT id, started_at FROM orders WHERE note LIKE ? ORDER BY id DESC LIMIT 1"
);
$scanStmt = $db->prepare(
    "SELECT generic_name, kind, quantity, weight_lbs FROM scans
      WHERE order_id = ? ORDER BY kind DESC, generic_name"
);

// Each line is filed under its delivery-menu category, and the categories are
// listed in the delivery category order (the administrator's drag-and-drop
// order on the delivery menu) — the same order as the printed Delivery Order
// Form. A name with no known category files under DRY GOODS, as on the menu.
$categoryOf = deliveryCategoryByName($db, picklistDB());

// Scan rows regrouped: categories in delivery order, names A-Z within each,
// every row tagged with its category for the headings.
function packingRowsByCategory(array $scans, array $categoryOf): array {
    $byCat = [];
    foreach ($scans as $s) {
        $cat = $categoryOf[strtolower($s['generic_name'])] ?? 'DRY GOODS';
        $s['category'] = $cat;
        $byCat[$cat][] = $s;
    }
    $out = [];
    foreach (deliveryCategoryOrder($byCat) as $cat) {
        $rows = $byCat[$cat];
        usort($rows, function ($a, $b) { return strcasecmp($a['generic_name'], $b['generic_name']); });
        foreach ($rows as $r) $out[] = $r;
    }
    return $out;
}

$bundles = []; // each: ['client'=>..., 'order'=>..., 'scans'=>[...]]
foreach ($clients as $c) {
    $orderStmt->execute(['DELIVERY · Client #' . (int)$c['id'] . ' · %']);
    $order = $orderStmt->fetch();
    if (!$order) continue;
    $scanStmt->execute([$order['id']]);
    $bundles[] = [
        'client' => $c,
        'order'  => $order,
        'scans'  => packingRowsByCategory($scanStmt->fetchAll(), $categoryOf),
    ];
}

// Avg Wt (lb ea) of every lb-unit item that has one, by lowercased name: the
// scan rows carry the menu's spelling of the name, which only matches the
// inventory row case-insensitively. Items missing from this map print their
// weight alone.
$lbPerEach = [];
foreach ($db->query("SELECT generic_name, lb_per_each FROM inventory
                      WHERE unit = 'lb' AND lb_per_each > 0") as $r) {
    $lbPerEach[strtolower($r['generic_name'])] = (float)$r['lb_per_each'];
}

function fmtAmount(array $s, array $lbPerEach): string {
    if (($s['kind'] ?? '') === 'produce' && $s['weight_lbs'] !== null) {
        return deliveryWeightLabel((float)$s['weight_lbs'],
                                   $lbPerEach[strtolower($s['generic_name'])] ?? 0.0,
                                   true); // "9 count or 3 lb"
    }
    return (int)$s['quantity'] . ' count';
}

$sheetDate = deliverySheetDate(); // the coming delivery day ("For" on client.php), not today
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<link rel="icon" type="image/x-icon" href="../menucounter/favicon.ico">
<link rel="apple-touch-icon" href="../apple-touch-icon.png">
<title>Packing &amp; Delivery Lists — <?= htmlspecialchars($groupFilter) ?> — <?= htmlspecialchars($sheetDate) ?></title>
<style>
  body { font-family: Arial, Helvetica, sans-serif; margin: 0; color: #000; background:#fff; }
  .controls {
    padding: 10px 14px; background: #f4f1e6; border-bottom: 1px solid #ccc;
    display: flex; align-items: center; gap: 10px; font-size: .9rem;
  }
  .controls button {
    font: inherit; padding: 6px 12px; cursor: pointer;
    border: 1px solid #888; background: #fff; border-radius: 4px;
  }
  /* Breaks go before each sheet rather than after, so a hidden label sheet
     following the last list can't leave a trailing blank page. */
  .page, .label-page { break-before: page; page-break-before: always; }
  .controls + .page { break-before: auto; page-break-before: auto; }
  /* Each sheet is Letter, portrait: a client's first page, then any
     continuation pages paginate() adds after it. A sheet is laid out at the
     printable width (8.5in less the margins) on screen as well, so the preview
     looks like the paper and paginate() measures exactly what will print. The
     white "margin" drawn around it on screen is the printed margin. */
  @page { size: letter portrait; margin: 0.5in; }
  .page {
    width: 7.5in; box-sizing: border-box;
    margin: 0.7in auto; background: #fff;
    box-shadow: 0 0 0 0.5in #fff, 0 0 0 calc(0.5in + 1px) #bbb;
  }
  @media screen { body { background: #e6e6e6; } }
  /* Title, then the client's group (large, boxed) and address barcode at the
     top right — the same head as the Delivery Order Form. The barcode is the
     client's own (C12), which the label station (label/) scans to print this
     client's address label. */
  .list-head { display: flex; align-items: flex-start; gap: 0.25in; }
  .list-head .title { flex: 1 1 auto; min-width: 0; }
<?= DELIVERY_CLIENT_BARCODE_CSS ?>
  h1 { margin: 0 0 4px 0; font-size: 18pt; }
  /* "Page 1 of 3" … on a list of more than one page, on its own line under
     the title (beside it, the title would break mid-name). */
  .page-of { display: block; font-size: 13pt; white-space: nowrap; }
  [hidden] { display: none !important; }
  .page-cont .items-cols { margin-top: 6px; }
  /* A continuation page leads with the client's name in the same bordered
     box and "Name:" label as on page 1, so a loose sheet is easy to match to
     its order; on a page that begins at the administrator's split the
     subhead also says a second packer may start there. */
  .client-info.cont-info { grid-template-columns: 1fr; margin: 0 0 8px; }
  .subhead { font-size: 10pt; color: #555; margin-bottom: 10px; }
  .subhead .for-date { color: #000; font-weight: 700; } /* the date stands out from the gray notes */
  .subhead .qty-note, .subhead .split-note { font-style: italic; }
  .client-info {
    border: 1px solid #444; border-radius: 6px; padding: 8px 12px;
    margin: 10px 0 14px; font-size: 11pt;
    display: grid; grid-template-columns: repeat(2, 1fr); gap: 4px 18px;
  }
  .client-info > div { overflow-wrap: anywhere; }
  /* The note takes the full width of the card and keeps its line breaks. */
  .client-info .notes { grid-column: 1 / -1; white-space: pre-line; }
  .client-info .lbl {
    font-size: 9pt; color: #555; text-transform: uppercase;
    letter-spacing: .5px; margin-right: 4px;
  }
  table.items { width: 100%; border-collapse: collapse; margin-top: 8px; }
  /* A list that won't fit one page in one column runs in two side-by-side
     columns (down the left, then the right, then on to the next page). */
  .items-cols { display: flex; align-items: flex-start; gap: 0.3in; }
  .items-cols table.items { flex: 1 1 0; min-width: 0; }
  .items-cols.two table.items { flex: 0 0 calc(50% - 0.15in); }
  table.items th {
    text-align: left; font-size: 9pt; text-transform: uppercase; white-space: nowrap;
    color: #555; border-bottom: 1px solid #000; padding: 4px 6px;
  }
  table.items td {
    padding: 6px; border-bottom: 1px solid #ddd; font-size: 12pt; vertical-align: top;
  }
  table.items td.cb { width: 22px; }
  /* Category heading inside the items table; a column or page that continues
     a category repeats its heading, marked "(continued)". */
  table.items tr.cat-row td {
    padding: 8px 6px 3px; border-bottom: 1.5px solid #000;
    font-size: 11pt; font-weight: 800; text-transform: uppercase; letter-spacing: .5px;
  }
  table.items tr.cat-row .cont { font-weight: 400; text-transform: none; letter-spacing: 0; }
  /* As wide as its widest amount ("38 count or 12.5 lb"), on one line; the
     item name takes the rest and wraps. */
  table.items td.amt { width: 1%; font-weight: 700; white-space: nowrap; }
  .cb-box {
    display:inline-block; width:14px; height:14px;
    border:1.5px solid #000; border-radius:2px; background:#fff;
  }
  .empty { padding: 30px; text-align: center; color: #555; font-style: italic; }
  /* Address label sheet: four identical labels in a 2x2 grid, cut apart after
     printing. Each label is the group, very large in a rectangle, over the
     client's name and address. Printed only by "Print with address labels" (body.with-labels).
     Its own page margins plus a fixed size in inches (fits Letter and A4) keep
     it on one sheet, and make the on-screen layout that fitLabels() measures
     the same as the printed one. */
  @page labels { margin: 0.4in; }
  .label-page {
    display: none; page: labels;
    width: 7.4in; height: 10in; margin: 0 auto; background: #fff;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    grid-template-rows: repeat(2, minmax(0, 1fr));
    gap: 0.4in;
  }
  body.with-labels .label-page { display: grid; }
  .label {
    display: flex; flex-direction: column; justify-content: center;
    gap: 0.15in; overflow: hidden;
    text-align: center; line-height: 1.2; overflow-wrap: break-word;
  }
  /* The rectangle hugs the group, about one font size tall. */
  .label .lbl-grp {
    align-self: center; max-width: 100%; box-sizing: border-box;
    overflow: hidden; padding: 0.1em 0.3em; line-height: 1;
    border: 3px solid #000; border-radius: 8px;
    font-size: 48pt; font-weight: 800; white-space: nowrap;
    /* fitLabels() shrinks the font for a group name too wide to fit */
  }
  .label .lbl-name { font-size: 16pt; font-weight: 700; }
  .label .lbl-addr { font-size: 16pt; }
  @media print {
    .controls { display: none; }
    .page { margin: 0; box-shadow: none; }
  }
</style>
</head>
<body>

<div class="controls">
  <strong>Print Preview</strong>
  <span>&middot; Group: <em><?= htmlspecialchars($groupFilter) ?></em></span>
  <span>&middot; <?= count($bundles) ?> list(s)</span>
  <span style="margin-left:auto;"></span>
  <button type="button" onclick="printWithLabels()">🏷 Print with address labels</button>
  <button type="button" onclick="window.print()">🖨 Print</button>
  <button type="button" onclick="window.close()">Close</button>
</div>
<script>
  // Each list is followed by a label sheet that only prints in this mode;
  // afterprint (fired on cancel too) puts the plain Print button back to
  // lists only.
  function printWithLabels() {
    document.body.classList.add('with-labels');
    fitLabels();
    window.print();
  }
  // Step each group's font down from its 48pt start (3x the name) until a
  // long group name fits the label width (16pt floor, the name size).
  function fitLabels() {
    document.querySelectorAll('.lbl-grp').forEach(function (box) {
      for (var pt = 48; pt > 16 && box.scrollWidth > box.clientWidth; pt -= 2) {
        box.style.fontSize = (pt - 2) + 'pt';
      }
    });
  }
  window.addEventListener('afterprint', function () {
    document.body.classList.remove('with-labels');
  });
</script>

<?php if (!$bundles): ?>
  <div class="empty" style="margin-top:40px;">
    No packing lists to print. A delivery order must be recorded for each
    client first (via the kiosk or the AI upload) — clients that haven't yet
    been processed this round are skipped.
  </div>
<?php else: ?>
  <?php foreach ($bundles as $b):
    $c     = $b['client'];
    $order = $b['order'];
    $scans = $b['scans'];
  ?>
    <div class="page">
      <div class="list-head">
        <div class="title">
          <h1>Packing &amp; Delivery List<span class="page-of" hidden>Page <span class="pg-no">1</span> of <span class="pg-total">1</span></span></h1>
          <div class="subhead">
            <span class="for-date">For <?= htmlspecialchars($sheetDate) ?></span> · Pack the items below for this client.
          </div>
        </div>
        <div class="group-box"><?= htmlspecialchars($c['grp']) ?></div>
        <?= deliveryClientBarcodeHtml((int)$c['id']) ?>
      </div>

      <div class="client-info">
        <div><span class="lbl">Name:</span><?= htmlspecialchars($c['name']) ?></div>
        <div><span class="lbl">Phone:</span><?= htmlspecialchars($c['phone']) ?></div>
        <div><span class="lbl">Address:</span><?= htmlspecialchars($c['address']) ?></div>
        <div><span class="lbl">Alt Phone:</span><?= htmlspecialchars($c['alt_phone']) ?></div>
        <div><span class="lbl">City:</span><?= htmlspecialchars($c['city']) ?></div>
        <div><span class="lbl">Household:</span>
          <?= (int)$c['adults'] ?> adult<?= (int)$c['adults'] === 1 ? '' : 's' ?>,
          <?= (int)$c['children'] ?> child<?= (int)$c['children'] === 1 ? '' : 'ren' ?>
        </div>
        <div class="notes"><span class="lbl">Notes:</span><?= htmlspecialchars($c['notes']) ?></div>
      </div>

      <?php if (empty($scans)): ?>
        <div class="empty">This order has no items recorded.</div>
      <?php else:
        // Where the administrator's split starts a new page on this list.
        $splitAt = deliverySplitStart(array_values(array_unique(array_column($scans, 'category'))));
      ?>
        <!-- The whole list in one table; paginate() deals its rows out over
             the columns and pages they need. -->
        <div class="items-cols">
          <table class="items">
            <thead>
              <tr><th></th><th>Item</th><th>Qty / Weight</th></tr>
            </thead>
            <tbody>
              <?php $prevCat = null; ?>
              <?php foreach ($scans as $s): ?>
                <?php if ($s['category'] !== $prevCat): $prevCat = $s['category']; ?>
                  <tr class="cat-row"<?= (string)$s['category'] === $splitAt ? ' data-split="1"' : '' ?>><td colspan="3"><?= htmlspecialchars($s['category']) ?><span class="cont" hidden> (continued)</span></td></tr>
                <?php endif; ?>
                <tr>
                  <td class="cb"><span class="cb-box" aria-hidden="true"></span></td>
                  <td><?= htmlspecialchars($s['generic_name']) ?></td>
                  <td class="amt"><?= htmlspecialchars(fmtAmount($s, $lbPerEach)) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <!-- A continuation page, cloned by paginate() for each page the list
             runs on to, with the client's group and barcode as on page 1. -->
        <template class="page-cont-tpl">
          <div class="page page-cont">
            <div class="list-head">
              <div class="title">
                <div class="client-info cont-info">
                  <div><span class="lbl">Name:</span><?= htmlspecialchars($c['name']) ?></div>
                </div>
                <h1>Packing &amp; Delivery List<span class="page-of">Page <span class="pg-no">0</span> of <span class="pg-total">0</span></span></h1>
                <div class="subhead">
                  <span class="for-date">For <?= htmlspecialchars($sheetDate) ?></span> · Continued from page <span class="pg-prev">0</span>.
                  <div class="split-note" hidden>A second packer may begin with this page to split the labor of packing this order.</div>
                </div>
              </div>
              <div class="group-box"><?= htmlspecialchars($c['grp']) ?></div>
              <?= deliveryClientBarcodeHtml((int)$c['id']) ?>
            </div>
            <div class="items-cols"></div>
          </div>
        </template>
      <?php endif; ?>
    </div>

    <div class="label-page">
      <?php for ($i = 0; $i < 4; $i++): ?>
        <div class="label">
          <div class="lbl-grp"><?= htmlspecialchars($c['grp']) ?></div>
          <div class="lbl-name"><?= htmlspecialchars($c['name']) ?></div>
          <div class="lbl-addr">
            <?= htmlspecialchars($c['address']) ?>
            <?php if ((string)$c['city'] !== ''): ?><br><?= htmlspecialchars($c['city']) ?><?php endif; ?>
          </div>
        </div>
      <?php endfor; ?>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<script>
  // Lay each client's list out over as many Letter pages as it needs, at full
  // size (items 12pt): a sheet is full when it would grow past 10in, the
  // height inside the 0.5in margins (less a little for rounding). A run of
  // categories that fits its page in one column prints that way, full width;
  // a longer one runs in two columns, down the left, then the right, then on
  // to the next page. A category carried into a new column or page repeats
  // its heading, marked "(continued)", and a heading never stays behind at the
  // foot of a column without one of its items. The administrator's split (the
  // category the server marked data-split) always starts a new page.
  var SHEET_H = 9.95 * 96;
  function fits(p) { return p.getBoundingClientRect().height <= SHEET_H; }

  function paginate(p1) {
    var cols1 = p1.querySelector('.items-cols');
    var tpl   = p1.querySelector('template.page-cont-tpl');
    if (!cols1 || !tpl || p1.getAttribute('data-paginated')) return;
    p1.setAttribute('data-paginated', '1');
    // Measure with the page numbers showing: "Page 1 of 3" can wrap the title
    // onto a second line. The digits are placeholders until the count is known.
    p1.querySelector('h1 .page-of').hidden = false;

    // Take the rows out of the one table, grouped by category, and keep the
    // emptied table (its header) to clone for each column.
    var table0 = cols1.querySelector('table.items');
    var tbody0 = table0.tBodies[0];
    var segments = [[]], grp = null;
    Array.prototype.slice.call(tbody0.rows).forEach(function (tr) {
      tbody0.removeChild(tr);
      if (tr.classList.contains('cat-row')) {
        if (tr.hasAttribute('data-split') && segments[0].length) segments.push([]);
        grp = { head: tr, rows: [] };
        segments[segments.length - 1].push(grp);
      } else {
        grp.rows.push(tr);
      }
    });
    cols1.removeChild(table0);

    var pages = [p1], page = p1, cols = cols1;
    var perPage = 1, colN = 0, tbody = null;
    var colUsed = false; // the current column holds at least one item
    function newPage() {
      var np = tpl.content.firstElementChild.cloneNode(true);
      var last = pages[pages.length - 1];
      last.parentNode.insertBefore(np, last.nextSibling);
      pages.push(np);
      page = np; cols = np.querySelector('.items-cols'); colN = 0;
    }
    function newColumn() {
      if (colN === perPage) newPage();
      cols.classList.toggle('two', perPage === 2);
      var t = table0.cloneNode(true);
      cols.appendChild(t);
      tbody = t.tBodies[0];
      colN++;
      colUsed = false;
    }
    function heading(g, continued) {
      var h = g.head.cloneNode(true);
      h.removeAttribute('data-split');
      h.querySelector('.cont').hidden = !continued;
      tbody.appendChild(h);
      return h;
    }
    // Deal a segment's rows out, perPage columns to a page.
    function flow(seg) {
      seg.forEach(function (g) {
        var head = null;
        g.rows.forEach(function (tr, k) {
          if (!head) head = heading(g, k > 0);
          tbody.appendChild(tr);
          if (fits(page) || !colUsed) { colUsed = true; return; } // a lone item stays
          tbody.removeChild(tr);
          if (tbody.rows[tbody.rows.length - 1] === head) tbody.removeChild(head);
          newColumn();
          head = heading(g, k > 0);
          tbody.appendChild(tr);
          colUsed = true;
        });
      });
    }

    segments.forEach(function (seg, i) {
      if (i > 0) {
        newPage();
        page.querySelector('.split-note').hidden = false;
      }
      // One full-width column when the whole segment fits this page that way.
      var startCols = cols;
      perPage = 1; colN = 0; newColumn();
      seg.forEach(function (g) {
        heading(g, false);
        g.rows.forEach(function (tr) { tbody.appendChild(tr); });
      });
      if (fits(page)) return;
      startCols.removeChild(startCols.lastChild);
      perPage = 2; colN = 0; newColumn();
      flow(seg);
    });

    var total = pages.length;
    pages.forEach(function (p, i) {
      p.querySelector('h1 .page-of').hidden = total === 1;
      p.querySelector('.pg-no').textContent = i + 1;
      p.querySelector('.pg-total').textContent = total;
      var prev = p.querySelector('.pg-prev');
      if (prev) prev.textContent = i;
    });
  }
  document.querySelectorAll('.page:not(.page-cont)').forEach(paginate);
</script>

</body>
</html>
