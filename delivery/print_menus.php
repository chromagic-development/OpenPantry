<?php
// Printable per-client delivery menus for the pending clients in the selected
// group. Items always print at 12pt, so the type stays large enough for most
// readers: a menu that won't fit one page runs on over as many consecutive
// pages as it needs ("Page 1 of 3", "Page 2 of 3", …) rather than shrinking.
// When the administrator has set a split ("Add Split" on index.php), a new
// page also begins at that category. Every page carries the CLIENT #N barcode;
// process_upload.php combines a client's pages back into one order. Each available item appears with a hand-markable checkbox
// and a parenthesized Qty / Weight — the amount this client's household
// would receive, computed with the same rules the packing list uses;
// completed sheets are later scanned and read back by vision AI (the
// "CLIENT #N" badge in the top-right is the OCR-friendly identifier, and
// process_upload.php's prompts tell the model to ignore the qty suffix).
//
// Filter: ?pick=all | group:<group> | volunteer:<id> | volunteer:__none__
//         (client.php's Group/Volunteer picker; default all). The older
//         ?group=<group> still works.
// Scope:  enabled clients with delivered_at IS NULL — i.e. clients that
//         still need a delivery this week. Already-delivered ("would need a
//         reset") clients are skipped.
//
// NOTE: address / city are intentionally NOT pulled or rendered — these
// sheets travel with each delivery and we don't want unnecessary PII
// circulating on paper. Phone is included so the volunteer can call the
// client about the order; client id (CLIENT #N badge), first name, group,
// household size, alternate phone, notes and the volunteer's name also make it
// onto the page.
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/barcode.php'; // the client's address barcode
requireLogin();

$db  = getDB();
$pdb = picklistDB();

$validGroups = deliveryGroups();
$pick = (string)($_GET['pick'] ?? '');
if ($pick === '' && isset($_GET['group'])) $pick = 'group:' . (string)$_GET['group'];
$volunteers  = deliveryVolunteers($db); // id => name (decrypted)
$groupFilter = 'all';
$volunteer   = null; // a volunteer id, CALL_SHEET_UNASSIGNED, or null = any
if (strncmp($pick, 'group:', 6) === 0) {
    $g = substr($pick, 6);
    if (in_array($g, $validGroups, true)) $groupFilter = $g;
} elseif (strncmp($pick, 'volunteer:', 10) === 0) {
    $v = substr($pick, 10);
    if ($v === CALL_SHEET_UNASSIGNED) $volunteer = $v;
    elseif (ctype_digit($v)) $volunteer = (int)$v;
}
$filterLabel = $volunteer === null
    ? ($groupFilter === 'all' ? 'All groups' : 'Group ' . $groupFilter)
    : ($volunteer === CALL_SHEET_UNASSIGNED ? 'Unassigned volunteer'
       : 'Volunteer ' . ($volunteers[$volunteer] ?? '#' . $volunteer));

// Pending clients, optionally narrowed to one group.
// Address / city deliberately NOT selected — the printed form is meant to
// expose only the client identifier + household + group + phones + notes, so staff
// at the pantry can't accidentally circulate personal details on a
// worksheet that travels with each delivery.
$sql = "SELECT id, name, phone, alt_phone, notes, adults, children, grp, volunteer_id
          FROM delivery_clients
         WHERE enabled = 1 AND orderahead = 0 AND delivered_at IS NULL";
$params = [];
if ($groupFilter !== 'all') {
    $sql .= " AND grp = ?";
    $params[] = $groupFilter;
}
// A volunteer's clients, by id; Unassigned = clients with none yet.
if ($volunteer === CALL_SHEET_UNASSIGNED) {
    $sql .= " AND (volunteer_id IS NULL OR volunteer_id NOT IN (SELECT id FROM delivery_volunteers))";
} elseif ($volunteer !== null) {
    $sql .= " AND volunteer_id = ?";
    $params[] = $volunteer;
}
// Match the order of the Clients section on client.php (the drag-and-drop
// order), rather than clustering by group, so the printed menus come out in
// the same sequence staff see in the list.
$sql .= " ORDER BY sort_order, id";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$clients = deliveryAttachVolunteers(array_map('fsDecryptClientFields', $stmt->fetchAll()), $volunteers);

// Today's menu — same in-stock list the delivery kiosk uses, under the order
// form's own headings (deliveryFormMenu: one AT COUNTER for all the counter
// categories). An item with subtypes is one line with a checkbox per in-stock
// subtype: "Butter: [] Salted [] Unsalted (1 count)". process_upload.php tells
// the AI about this layout, so change the two together.
// Carry the kids-only flag through so per-client rendering can hide those
// rows when the client has 0 children (mirrors the index.php JS that hides
// data-kids-only items when the children selector is 0).
$menu     = buildDeliveryItems($db, $pdb);
$rows = [];
foreach (deliveryFormMenu($menu) as $cat => $items) {
    foreach ($items as $it) {
        $kidsOnly = !empty($it['has_factor'])
                 && !empty($it['use_children'])
                 && empty($it['use_adults']);
        $rows[$cat][] = [
            'name'      => $it['name'],
            'sizes'     => !empty($it['has_detail']) ? $it['sizes'] : [],
            'kids_only' => $kidsOnly,
            'item'      => $it,
        ];
    }
}

// The amount this client would receive for an item, printed in parentheses
// after the item name. Mirrors the household clamps + familySize formula in
// persistDeliveryOrder() and the Qty / Weight formatting in
// print_packing_lists.php (fmtAmount), so the order form and the packing
// list always show the same numbers — weights go through the same
// deliveryWeightLabel(), which adds the "or N count" for items with an Avg Wt.
function fmtPlannedAmount(array $item, int $adults, int $children): string {
    $adults   = max(1, $adults);
    $children = max(0, $children);
    $familySize = min($adults + ($children / 2), 5);
    if ($familySize < 1) $familySize = 1;
    $qd = deliveryItemQuantity($item, $adults, $children, $familySize);
    if (!empty($qd['by_weight'])) {
        return deliveryWeightLabel((float)$qd['weight_lbs'], (float)($item['lb_per_each'] ?? 0));
    }
    return (int)$qd['quantity'] . ' count';
}

$sheetDate = deliverySheetDate(); // the coming delivery day ("For" on client.php), not today

// Right/wrong sample boxes for the form's instructions. Drawn as SVG because
// browsers leave CSS backgrounds out of a printout by default, which would
// print the filled sample as an empty box.
$sampleBox = fn(string $mark): string =>
    '<svg class="sample" viewBox="0 0 14 14" aria-hidden="true">'
  . '<rect x="1" y="1" width="12" height="12" rx="1.5" fill="#fff" stroke="#000" stroke-width="1.5"/>'
  . $mark . '</svg>';
$fillExample = '<span class="samples">Right '
  . $sampleBox('<rect x="1" y="1" width="12" height="12" fill="#000"/>')
  . '</span> <span class="samples">Wrong '
  . $sampleBox('<path d="M3.5 7.5 L6 10 L10.5 4" fill="none" stroke="#000" stroke-width="1.5"/>')
  . $sampleBox('<path d="M4 4 L10 10 M10 4 L4 10" fill="none" stroke="#000" stroke-width="1.5"/>')
  . $sampleBox('<path d="M1 1 H13 L1 13 Z" fill="#000"/>')
  . '</span>';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<link rel="icon" type="image/x-icon" href="../menucounter/favicon.ico">
<link rel="apple-touch-icon" href="../apple-touch-icon.png">
<title>Delivery Menus — <?= htmlspecialchars($filterLabel) ?> — <?= htmlspecialchars($sheetDate) ?></title>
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
  /* Each sheet is Letter, portrait: a client's first page, then any
     continuation pages paginate() adds after it. A sheet is laid out at the
     printable width (8.5in less the margins) on screen as well, so the preview
     looks like the paper and paginate() measures exactly what will print. The
     white "margin" drawn around it on screen is the printed margin. Breaks go
     before each sheet after the first, so the script after the last one can't
     leave a trailing blank. */
  @page { size: letter portrait; margin: 0.5in; }
  .page {
    width: 7.5in; box-sizing: border-box;
    margin: 0.7in auto; background: #fff;
    box-shadow: 0 0 0 0.5in #fff, 0 0 0 calc(0.5in + 1px) #bbb;
  }
  .page + .page { break-before: page; page-break-before: always; }
  @media screen { body { background: #e6e6e6; } }
  /* Title and date, then the client's group (large, boxed) and address barcode at the
     top right. The barcode's CLIENT #N caption is how the AI upload
     (process_upload.php) tells whose form a page is; the barcode itself
     prints the client's address label at the label station (label/). */
  .list-head { display: flex; align-items: flex-start; gap: 0.25in; }
  .list-head .title { flex: 1 1 auto; min-width: 0; }
<?= DELIVERY_CLIENT_BARCODE_CSS ?>
  h1 { margin: 0 0 4px 0; font-size: 18pt; }
  /* "Page 1 of 3" … on a form of more than one page: the AI upload reads it
     to know how many pages a client's order runs over. */
  .page-of { white-space: nowrap; }
  .cat h2 .cont { font-weight: 400; }
  .page-cont .menu-body { margin-top: 6px; }
  /* A continuation page leads with the client's name in the same bordered
     box and "Name:" label as on page 1, so a loose sheet is easy to match to
     its order; on a page that begins at the administrator's split the
     subhead also says a second packer may start there. */
  .client-info.cont-info { grid-template-columns: 1fr; margin: 0 0 8px; }
  [hidden] { display: none !important; } /* .item's display: flex would beat it */
  .subhead { font-size: 10pt; color: #555; margin-bottom: 10px; }
  .subhead .for-date { color: #000; font-weight: 700; } /* the date stands out from the gray notes */
  .subhead .qty-note, .subhead .split-note { font-style: italic; }
  .subhead .qty-note strong, .subhead .samples { color: #000; }
  .subhead .samples { font-style: normal; font-weight: 700; white-space: nowrap; margin-right: 6px; }
  .subhead .sample { width: 13px; height: 13px; vertical-align: -2px; margin-left: 2px; }
  .client-info {
    border: 1px solid #444; border-radius: 6px; padding: 8px 12px;
    margin: 10px 0; font-size: 11pt;
    display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 4px 18px;
  }
  .client-info > div { overflow-wrap: anywhere; }
  .client-info .notes { white-space: pre-line; } /* keep the note's line breaks */
  /* No volunteer assigned: a line to write a name on. */
  .client-info .blank { display: inline-block; width: 1in; border-bottom: 1px solid #000; }
  .client-info .lbl {
    font-size: 9pt; color: #555; text-transform: uppercase;
    letter-spacing: .5px; margin-right: 4px;
  }
  .cat { margin-top: 12px; }
  .cat h2 {
    font-size: 12pt; border-bottom: 1px solid #000; padding-bottom: 2px;
    margin: 8px 0 6px;
  }
  /* Items at a fixed 12pt (never zoomed): a long menu takes more pages. */
  .items {
    display: grid; grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 4px 14px; font-size: 12pt;
  }
  .item { display: flex; align-items: center; gap: 8px; line-height: 1.5; }
  .item .qty { font-weight: 700; white-space: nowrap; }
  /* An item with subtypes: its own full-width line, the item's name and then a
     checkbox per subtype. The gap between choices is much wider than the one
     between a box and its label, and a choice never breaks across lines, so
     neither a person nor the AI upload can pair a box with the wrong label. */
  .item.multi { grid-column: 1 / -1; align-items: flex-start; gap: 14px; }
  .item.multi .item-name { flex: 0 1 auto; max-width: 40%; }
  .item.multi .opts { flex: 1 1 0; display: flex; flex-wrap: wrap; align-items: center; column-gap: 26px; }
  /* A list too long for one line lines up in even columns instead. */
  .item.multi .opts.cols { display: grid; grid-template-columns: repeat(auto-fill, minmax(142px, 1fr)); column-gap: 8px; }
  .item.multi .opt { display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
  .cb {
    display: inline-block; width: 14px; height: 14px; flex: 0 0 14px;
    border: 1.5px solid #000; border-radius: 2px; background: #fff;
  }
  .empty { padding: 30px; text-align: center; color: #555; font-style: italic; }
  @media print {
    .controls { display: none; }
    .page { margin: 0; box-shadow: none; }
  }
</style>
</head>
<body>

<div class="controls">
  <strong>Print Preview</strong>
  <span>&middot; <em><?= htmlspecialchars($filterLabel) ?></em></span>
  <span>&middot; <?= count($clients) ?> client(s)</span>
  <span style="margin-left:auto;"></span>
  <button type="button" onclick="window.print()">🖨 Print</button>
  <button type="button" onclick="window.close()">Close</button>
</div>

<?php if (!$clients): ?>
  <div class="empty" style="margin-top:40px;">
    No pending clients to print for <strong><?= htmlspecialchars($filterLabel) ?></strong>.
    (Clients already marked delivered this week are skipped.)
  </div>
<?php else: ?>
  <?php foreach ($clients as $c): ?>
    <div class="page">
      <div class="list-head">
        <div class="title">
          <?php $vol = trim((string)($c['volunteer'] ?? '')); ?>
          <h1>Delivery Order Form<span class="page-of" hidden> · Page <span class="pg-no">1</span> of <span class="pg-total">1</span></span></h1>
          <div class="subhead">
            <span class="for-date">For <?= htmlspecialchars($sheetDate) ?></span>
          </div>
        </div>
        <div class="group-box"><?= htmlspecialchars($c['grp']) ?></div>
        <?= deliveryClientBarcodeHtml((int)$c['id']) ?>
      </div>

      <div class="client-info">
        <div><span class="lbl">Name:</span><?= htmlspecialchars($c['name']) ?></div>
        <div><span class="lbl">Phone:</span><?= htmlspecialchars($c['phone']) ?></div>
        <div><span class="lbl">Household:</span><?= (int)$c['adults'] ?> adult<?= (int)$c['adults'] === 1 ? '' : 's' ?>,
          <?= (int)$c['children'] ?> child<?= (int)$c['children'] === 1 ? '' : 'ren' ?></div>
        <div><span class="lbl">Alt Phone:</span><?= htmlspecialchars($c['alt_phone']) ?></div>
        <div><span class="lbl">Volunteer:</span><?= $vol !== '' ? htmlspecialchars($vol) : '<span class="blank">&nbsp;</span>' ?></div>
        <div class="notes"><span class="lbl">Notes:</span><?= htmlspecialchars($c['notes']) ?></div>
      </div>
      <div class="subhead">
        <div class="qty-note"><strong>Use a black marker. Fill in the whole box for each item the client wants:</strong>
          <?= $fillExample ?>
          Leave all other boxes empty. Write any special Qty/Weight request next to the item.</div>
      </div>

      <?php
        // Per-client visibility pass: a client with no children doesn't see
        // kids-only items (e.g. kids snacks, diapers). Build a filtered view
        // here so empty categories disappear cleanly too.
        $hasKids  = (int)$c['children'] > 0;
        $adults   = (int)$c['adults'];
        $children = (int)$c['children'];
        $visibleRows = [];
        foreach ($rows as $cat => $items) {
            $kept = [];
            foreach ($items as $r) {
                if (!$hasKids && !empty($r['kids_only'])) continue;
                $kept[] = $r;
            }
            if ($kept) $visibleRows[$cat] = $kept;
        }
        // Where the administrator's split starts a new page on this form.
        $splitAt = deliveryFormSplitStart(array_keys($visibleRows), array_keys($menu));
      ?>
      <?php if (empty($visibleRows)): ?>
        <div class="empty"><?= deliveryIgnoresStock() ? 'No Deliverable items to offer.' : 'No items currently in stock to offer.' ?></div>
      <?php else: ?>
        <div class="menu-body">
        <?php foreach ($visibleRows as $cat => $items): ?>
          <div class="cat"<?= (string)$cat === $splitAt ? ' data-split="1"' : '' ?>>
            <h2><?= htmlspecialchars($cat) ?><span class="cont" hidden> (continued)</span></h2>
            <div class="items">
              <?php foreach ($items as $r): ?>
                <?php if ($r['sizes']):
                  $lens = array_map('mb_strlen', $r['sizes']);
                  $cols = array_sum($lens) > 60 && max($lens) <= 15; // 15: what fits a column
                ?>
                <div class="item multi">
                  <span class="item-name"><?= htmlspecialchars($r['name']) ?>:</span>
                  <span class="opts<?= $cols ? ' cols' : '' ?>">
                    <?php foreach ($r['sizes'] as $sz): ?>
                      <span class="opt"><span class="cb" aria-hidden="true"></span><?= htmlspecialchars($sz) ?></span>
                    <?php endforeach; ?>
                    <span class="qty">(<?= htmlspecialchars(fmtPlannedAmount($r['item'], $adults, $children)) ?>)</span>
                  </span>
                </div>
                <?php continue; endif; ?>
                <div class="item">
                  <span class="cb" aria-hidden="true"></span>
                  <span><?= htmlspecialchars($r['name']) ?>
                    <span class="qty">(<?= htmlspecialchars(fmtPlannedAmount($r['item'], $adults, $children)) ?>)</span></span>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
        </div>
        <!-- A continuation page, cloned by paginate() for each page the menu
             runs on to. Same group box and CLIENT #N barcode as page 1, so
             the AI upload knows whose it is and joins it to the others. -->
        <template class="page-cont-tpl">
          <div class="page page-cont">
            <div class="list-head">
              <div class="title">
                <div class="client-info cont-info">
                  <div><span class="lbl">Name:</span><?= htmlspecialchars($c['name']) ?></div>
                </div>
                <h1>Delivery Order Form<span class="page-of"> · Page <span class="pg-no">0</span> of <span class="pg-total">0</span></span></h1>
                <div class="subhead">
                  <span class="for-date">For <?= htmlspecialchars($sheetDate) ?></span> · Continued from page <span class="pg-prev">0</span>.
                  <div class="split-note" hidden>A second packer may begin with this page to split the labor of packing this order.</div>
                </div>
              </div>
              <div class="group-box"><?= htmlspecialchars($c['grp']) ?></div>
              <?= deliveryClientBarcodeHtml((int)$c['id']) ?>
            </div>
            <div class="menu-body"></div>
          </div>
        </template>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<script>
  // Lay each client's menu out over as many Letter pages as it needs, at full
  // size (items 12pt): a sheet is full when it would grow past 10in, the
  // height inside the 0.5in margins (less a little for rounding). Items fill
  // the three columns row by row as on screen; a category that runs on to the
  // next page repeats its heading there, marked "(continued)", and a heading
  // never stays behind at the foot of a page without one of its items. The
  // administrator's split (the category the server marked data-split) always
  // starts a new page. A form of more than one page numbers its pages
  // ("Page 2 of 3"), which the AI upload reads to know it has them all.
  var SHEET_H = 9.95 * 96;
  function fits(p) { return p.getBoundingClientRect().height <= SHEET_H; }

  function paginate(p1) {
    var body1 = p1.querySelector('.menu-body');
    var tpl   = p1.querySelector('template.page-cont-tpl');
    if (!body1 || !tpl || p1.getAttribute('data-paginated')) return;
    p1.setAttribute('data-paginated', '1');
    // Measure with the page numbers showing: "Page 1 of 3" can wrap the title
    // onto a second line. The digits are placeholders until the count is known.
    p1.querySelector('h1 .page-of').hidden = false;

    // Take every category and its items out of page 1, to deal back in.
    var cats = [];
    Array.prototype.forEach.call(body1.querySelectorAll('.cat'), function (c) {
      var items = Array.prototype.slice.call(c.querySelector('.items').children);
      items.forEach(function (it) { it.parentNode.removeChild(it); });
      c.parentNode.removeChild(c);
      cats.push({ shell: c, items: items, split: c.hasAttribute('data-split') });
    });

    var pages = [p1], page = p1, body = body1;
    var used = false; // the current page holds at least one item
    function newPage() {
      var np = tpl.content.firstElementChild.cloneNode(true);
      var last = pages[pages.length - 1];
      last.parentNode.insertBefore(np, last.nextSibling);
      pages.push(np);
      page = np; body = np.querySelector('.menu-body'); used = false;
    }

    cats.forEach(function (c) {
      if (c.split && used) {
        newPage();
        page.querySelector('.split-note').hidden = false;
      }
      var grid = null;
      // This category's block on the current page (the shell is empty now,
      // so a deep clone is just its heading and an empty grid).
      function openBlock(continued) {
        var block = c.shell.cloneNode(true);
        block.querySelector('.cont').hidden = !continued;
        body.appendChild(block);
        grid = block.querySelector('.items');
      }
      c.items.forEach(function (it, k) {
        if (!grid) openBlock(k > 0);
        grid.appendChild(it);
        if (fits(page) || !used) { used = true; return; } // a lone item stays
        grid.removeChild(it);
        if (!grid.children.length) body.removeChild(grid.parentNode);
        newPage();
        openBlock(k > 0);
        grid.appendChild(it);
        used = true;
      });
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
