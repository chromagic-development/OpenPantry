<?php
// Item Average Report: the average Qty / Weight of each scanned item per cart,
// and a way to set the order form's Family Factors from it.
//
//   openpantry.db  what left in the carts (orders, scans).
//   picklist.db    counter requests: how many adults and children a household
//                  has, and the order-form items (config_items) whose
//                  family_factor is set here.
//
// Carts are closed in-pantry orders only. Delivery amounts are worked out FROM
// the Family Factor, so counting them would feed the factor back into itself,
// and events / OrderAhead aren't one household's own cart.
//
// An item's average is over the carts that had it, not every cart: the Family
// Factor decides how much a household gets once it has asked for the item.
//
// By weight:  Family Factor = average lb ÷ (average adults + average children ÷ 2)
//
// which undoes deliveryItemQuantity(). A child counts as half an adult there,
// so it does here.
//
// By count, orders round each household's amount UP to a whole item (never
// below one), so that division would give out more than the average. Instead
// the factor is the one whose rounded amounts, over the households in the date
// range, average closest to what the carts held (iaCountFactor). Items ticked
// Adults or Children only on Configure Order Form Items use that count alone.
$GLOBALS['FS_PREFIX'] = '../../';
require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../../delivery/db.php'; // picklistDB(): the shared picklist.db handle
requireLogin();
$db = getDB();

date_default_timezone_set('America/New_York');

function iaDate($v, string $default): string {
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $default;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return $d !== false && $d->format('Y-m-d') === $v ? $v : $default;
}

// Names compare as everywhere else on the order-form list: case-insensitively,
// with outer and repeated spaces ignored.
function iaNorm(string $n): string {
    $n = trim(preg_replace('/\s+/u', ' ', $n) ?? $n);
    return function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
}

function iaNum(float $v): string {
    return rtrim(rtrim(number_format($v, 2, '.', ','), '0'), '.');
}

// The Family Factor (to 0.01) that makes by-count orders average nearest to
// $avg, and that average. $sizes is [count the factor multiplies, households]
// pairs. The amount per household is submit_order.php's own expression. The
// average only rises with the factor; of factors that do equally well, the
// largest is used (0.20 rather than 0.01 for an item always taken singly).
function iaCountFactor(float $avg, array $sizes): array {
    $n = array_sum(array_column($sizes, 1));
    $best = [0.01, INF, 0.0];
    for ($i = 1; $i <= 100000; $i++) {
        $f = $i / 100;
        $sum = 0;
        foreach ($sizes as [$count, $households]) $sum += max(1, (int)ceil($count * $f)) * $households;
        $gives = $sum / $n;
        $off   = abs($gives - $avg);
        if ($off <= $best[1] + 1e-9) $best = [$f, $off, $gives];
        if ($gives > $avg && $off > $best[1] + 1e-9) break;
    }
    return [$best[0], $best[2]];
}

$isPost    = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$src       = $isPost ? $_POST : $_GET;
$dateStart = iaDate($src['date_start'] ?? null, date('Y-m-d', strtotime('-1 month')));
$dateEnd   = iaDate($src['date_end']   ?? null, date('Y-m-d'));
$canSet    = !fpIsSupervisor(); // same rule as api.php save_config

// ── Household composition and order-form items (picklist.db) ──────────────
$house   = ['n' => 0, 'adults' => 0.0, 'children' => 0.0];
$cfgRows = [];
// Households by the count a by-count factor multiplies, for iaCountFactor().
$sizesBy = ['family' => [], 'adults' => [], 'children' => []];
$dbError = '';
$pdb = picklistDB();
if (!$pdb) {
    $dbError = 'No menu counter database (picklist.db) was found, so there is no household size to work from.';
} else {
    try {
        $pdb->exec('PRAGMA busy_timeout = 5000');
        // created_at is UTC; the dates picked are Eastern days.
        $st = $pdb->prepare(
            "SELECT COUNT(*) AS n, AVG(a) AS adults, AVG(c) AS children
               FROM (SELECT COALESCE(adults, 0) AS a, COALESCE(children, 0) AS c
                       FROM orders WHERE created_at >= ? AND created_at < ?)
              WHERE a + c > 0"
        );
        $st->execute(fsEasternDaysUtc($dateStart, $dateEnd));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $house = ['n' => (int)$r['n'], 'adults' => (float)$r['adults'], 'children' => (float)$r['children']];
        $st = $pdb->prepare(
            "SELECT COALESCE(adults, 0) AS a, COALESCE(children, 0) AS c, COUNT(*) AS n
               FROM orders WHERE created_at >= ? AND created_at < ?
                AND COALESCE(adults, 0) + COALESCE(children, 0) > 0
              GROUP BY 1, 2"
        );
        $st->execute(fsEasternDaysUtc($dateStart, $dateEnd));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            [$a, $c, $n] = [(int)$r['a'], (int)$r['c'], (int)$r['n']];
            // The same limits as submit_order.php: at least 1, family size at most 5.
            $sizesBy['family'][] = [max(1, min($a + $c / 2, 5)), $n];
            $sizesBy['adults'][] = [max(1, $a), $n];
            if ($c > 0) $sizesBy['children'][] = [$c, $n];
        }
        $cfgRows = $pdb->query(
            "SELECT id, item_name, COALESCE(has_detail, 0) AS has_detail,
                    COALESCE(size_options, '') AS size_options,
                    COALESCE(family_factor, 1.0) AS family_factor,
                    COALESCE(use_adults, 0) AS use_adults,
                    COALESCE(use_children, 0) AS use_children
               FROM config_items ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (\PDOException $e) {
        error_log('OpenPantry item average: ' . $e->getMessage());
        $dbError = 'The menu counter database could not be read. Please try again in a moment.';
    }
}
$familySize = $house['adults'] + $house['children'] / 2;

// Order-form item by name, and "<name> <size>" to the item offering that size:
// Butter is scanned as "Butter Salted", but has one factor for all its sizes.
$cfg = $sizeOf = $sizeName = [];
foreach ($cfgRows as $c) {
    $k = iaNorm((string)$c['item_name']);
    $cfg[$k] ??= $c + ['ids' => []];
    $cfg[$k]['ids'][] = (int)$c['id'];
    if ((int)$c['has_detail'] === 1) {
        foreach (array_filter(array_map('trim', explode(',', (string)$c['size_options'])), 'strlen') as $sz) {
            $sizeOf[iaNorm($c['item_name'] . ' ' . $sz)]   = $k;
            $sizeName[iaNorm($c['item_name'] . ' ' . $sz)] = $sz;
        }
    }
}

$unitOf = [];
foreach ($db->query("SELECT generic_name, unit FROM inventory")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $unitOf[iaNorm((string)$r['generic_name'])] = $r['unit'];
}

// ── What each cart held (openpantry.db) ───────────────────────────────────
$cartWhere = "o.started_at >= :rs AND o.started_at <= :re AND o.status = 'closed'
          AND (o.note IS NULL OR (o.note NOT LIKE 'DELIVERY %' AND o.note NOT LIKE 'EVENT %'
                                  AND o.note NOT LIKE 'ORDER AHEAD %'))";
$range = [':rs' => $dateStart . ' 00:00:00', ':re' => $dateEnd . ' 23:59:59'];

$st = $db->prepare("SELECT COUNT(DISTINCT o.id) FROM orders o JOIN scans s ON s.order_id = o.id WHERE $cartWhere");
$st->execute($range);
$cartCount = (int)$st->fetchColumn();

// A weighed scan counts by its weight; its quantity is always 1 and means nothing.
$st = $db->prepare(
    "SELECT s.order_id, s.generic_name,
            SUM(CASE WHEN COALESCE(s.weight_lbs, 0) > 0 THEN 0 ELSE s.quantity END) AS qty,
            SUM(COALESCE(s.weight_lbs, 0)) AS lbs
       FROM scans s JOIN orders o ON o.id = s.order_id
      WHERE $cartWhere
      GROUP BY s.order_id, s.generic_name"
);
$st->execute($range);
$agg = [];
while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
    $own = iaNorm((string)$r['generic_name']);
    $key = isset($cfg[$own]) ? $own : ($sizeOf[$own] ?? $own);
    $oid = (int)$r['order_id'];
    $agg[$key] ??= ['name' => trim((string)($cfg[$key]['item_name'] ?? $r['generic_name'])),
                    'carts' => [], 'qty' => [], 'lbs' => [], 'sizes' => []];
    $agg[$key]['carts'][$oid] = true;
    if ((float)$r['qty'] > 0) {
        $agg[$key]['qty'][$oid] = ($agg[$key]['qty'][$oid] ?? 0) + (float)$r['qty'];
        if ($key !== $own) {
            $agg[$key]['sizes'][$r['generic_name']][$oid] =
                ($agg[$key]['sizes'][$r['generic_name']][$oid] ?? 0) + (float)$r['qty'];
        }
    }
    if ((float)$r['lbs'] > 0) $agg[$key]['lbs'][$oid] = ($agg[$key]['lbs'][$oid] ?? 0) + (float)$r['lbs'];
}

// ── One row per item, with the factor its average works out to ────────────
$rows = [];
foreach ($agg as $key => $a) {
    $key = (string)$key;
    $nq = count($a['qty']);
    $nl = count($a['lbs']);
    $row = ['key' => $key, 'name' => $a['name'], 'carts' => count($a['carts']),
            'avg_qty' => $nq ? array_sum($a['qty']) / $nq : null, 'qty_carts' => $nq,
            'avg_lbs' => $nl ? array_sum($a['lbs']) / $nl : null, 'lbs_carts' => $nl,
            'sizes' => [], 'now' => null, 'calc' => null, 'how' => '', 'why' => ''];
    foreach ($a['sizes'] as $n => $per) { // "Butter Salted" lists under Butter as "Salted"
        $row['sizes'][] = $sizeName[iaNorm((string)$n)] . ': ' . iaNum(array_sum($per) / count($per));
    }
    sort($row['sizes']);

    $c = $cfg[$key] ?? null;
    if ($c === null) {
        $row['why'] = 'Not on the order form';
    } else {
        $row['now'] = (float)$c['family_factor'];
        // The factor is pounds per person for an item inventory keeps in lb and
        // pieces per person otherwise, so only the matching average will do.
        $byLb = isset($unitOf[$key]) ? $unitOf[$key] === 'lb' : $nl > $nq;
        if ((int)$c['has_detail'] === 1) $byLb = false; // sizes always go out by count
        $avg  = $byLb ? $row['avg_lbs'] : $row['avg_qty'];
        // By-weight deliveries ignore the Adults / Children ticks. An item for
        // children only counts households that have any: they are who took it.
        if ($c['use_children'] && !$c['use_adults'])     $sizes = $sizesBy['children'];
        elseif ($c['use_adults'] && !$c['use_children']) $sizes = $sizesBy['adults'];
        else                                             $sizes = $sizesBy['family'];
        if ($byLb ? $familySize <= 0 : !$sizes) {
            $row['why'] = 'No household sizes in this date range';
        } elseif ($byLb ? $nl < $nq || !$nl : $nq < $nl || !$nq) {
            $row['why'] = $byLb ? 'Inventory unit is lb, but mostly scanned by count'
                                : 'Inventory unit is each, but mostly scanned by weight';
        } elseif ($byLb) {
            $row['calc'] = max(0.01, round($avg / $familySize, 2));
            $row['how']  = iaNum($avg) . ' lb ÷ ' . iaNum($familySize) . ' family size';
        } else {
            [$row['calc'], $gives] = iaCountFactor($avg, $sizes);
            $row['how'] = 'orders average ' . iaNum($gives);
        }
    }
    $rows[$key] = $row;
}
uasort($rows, fn($x, $y) => strcasecmp($x['name'], $y['name']));

// ── Set Family Factors ────────────────────────────────────────────────────
// Only the ticked names are posted. The factor is the one worked out above for
// the posted dates, never a number sent by the page.
$saved = null;
$error = '';
if ($isPost && isset($_POST['set_factors'])) {
    $picked = array_filter(is_array($_POST['items'] ?? null) ? $_POST['items'] : [], 'is_string');
    $picked = array_values(array_filter(array_unique($picked), fn($k) => isset($rows[$k]) && $rows[$k]['calc'] !== null));
    if (!$canSet) {
        $error = 'Only the administrator can change Family Factors. Sign in with the administrator password.';
    } elseif ($dbError !== '') {
        $error = $dbError;
    } elseif (!$picked) {
        $error = 'Tick “Add Family Factor?” for at least one item first.';
    } else {
        try {
            $pdb->exec('BEGIN IMMEDIATE');
            $upd  = $pdb->prepare('UPDATE config_items SET family_factor = ? WHERE id = ?');
            $done = [];
            foreach ($picked as $k) {
                foreach ($cfg[$k]['ids'] as $id) $upd->execute([$rows[$k]['calc'], $id]);
                $done[] = [$rows[$k]['name'], $rows[$k]['now'], $rows[$k]['calc']];
            }
            $pdb->exec('COMMIT');
            foreach ($picked as $k) $rows[$k]['now'] = $rows[$k]['calc'];
            $saved = $done;
        } catch (\PDOException $e) {
            try { $pdb->exec('ROLLBACK'); } catch (\PDOException $e2) {}
            error_log('OpenPantry item average: ' . $e->getMessage());
            $error = 'The Family Factors could not be saved, and none were changed. Please try again in a moment.';
        }
    }
}

$settable = count(array_filter($rows, fn($r) => $r['calc'] !== null));
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$setBtn = '<button type="submit" name="set_factors" value="1" class="btn btn-primary ia-set"'
        . ($canSet && $settable ? '' : ' disabled')
        . ($canSet ? '' : ' title="Only the administrator can change Family Factors"')
        . '>Set Family Factors</button>';

renderHead('Item Average Report');
renderNav('item_average');
?>
<style>
  .no-data { padding:40px; text-align:center; color:#999; font-size:.9rem; }
  .lede { font-size:.88rem; color:#555; line-height:1.5; margin-bottom:12px; }
  .ia-top { display:flex; justify-content:space-between; align-items:center; gap:14px; margin-bottom:12px; flex-wrap:wrap; }
  .ia-top label { font-size:.9rem; color:#555; cursor:pointer; }
  .ia-sub { font-size:.76rem; color:#888; }
  .ia-msg { padding:12px 16px; border-radius:8px; margin-bottom:20px; font-size:.92rem; line-height:1.5; }
  .ia-ok  { background:#EFF6E0; border:1px solid var(--green); }
  .ia-bad { background:#FDECEA; border:1px solid var(--red); }
  .ia-msg ul { margin:6px 0 6px 20px; }
  table.data td.pick, table.data th.pick { text-align:center; }
  td.pick input, th.pick input { width:18px; height:18px; }
  @media print {
    .site-header, nav.subnav, .filter-card, .btn, .ia-top, .pick { display:none !important; }
  }
</style>

<div class="container">
  <?php if ($error !== ''): ?>
    <div class="ia-msg ia-bad" role="alert"><?= $h($error) ?></div>
  <?php elseif ($saved !== null): ?>
    <div class="ia-msg ia-ok" role="status">
      <strong>Family Factor saved for <?= count($saved) ?> item<?= count($saved) === 1 ? '' : 's' ?>.</strong>
      <ul>
        <?php foreach ($saved as [$n, $old, $new]): ?>
          <li><?= $h($n) ?>: <?= number_format($old, 2) ?> → <strong><?= number_format($new, 2) ?></strong></li>
        <?php endforeach; ?>
      </ul>
      If Configure Order Form Items is open in another tab, reload it before saving there, or it will put the old factors back.
    </div>
  <?php endif; ?>

  <form method="GET">
    <div class="card filter-card">
      <h2>🔍 Date Range</h2>
      <div class="row">
        <div>
          <label for="date_start">Start Date</label>
          <input type="date" id="date_start" name="date_start" value="<?= $h($dateStart) ?>">
        </div>
        <div>
          <label for="date_end">End Date</label>
          <input type="date" id="date_end" name="date_end" value="<?= $h($dateEnd) ?>">
        </div>
      </div>
      <div class="row" style="margin-top:14px;">
        <button type="submit" class="btn btn-primary" style="flex:0 0 160px;">📅 Run Report</button>
        <a href="<?= $h(strtok($_SERVER['REQUEST_URI'], '?')) ?>" class="btn btn-secondary" style="flex:0 0 100px; text-align:center; text-decoration:none;">↺ Reset</a>
        <?php if ($rows): ?>
          <button type="button" class="btn btn-secondary" style="flex:0 0 100px;" onclick="window.print()">🖨 Print</button>
        <?php endif; ?>
      </div>
    </div>
  </form>

  <div class="card">
    <h2>Average Household per Cart</h2>
    <?php if ($dbError !== ''): ?>
      <div class="no-data"><?= $h($dbError) ?></div>
    <?php elseif (!$house['n']): ?>
      <div class="no-data">No counter requests in the selected date range, so Family Factors can't be calculated.</div>
    <?php else: ?>
      <div class="stat-grid">
        <div class="stat"><div class="v"><?= number_format($house['adults'], 2) ?></div><div class="k">Adults</div></div>
        <div class="stat"><div class="v"><?= number_format($house['children'], 2) ?></div><div class="k">Children</div></div>
        <div class="stat"><div class="v"><?= number_format($familySize, 2) ?></div><div class="k">Family Size (child = ½)</div></div>
        <div class="stat"><div class="v"><?= number_format($house['n']) ?></div><div class="k">Counter Requests</div></div>
        <div class="stat"><div class="v"><?= number_format($cartCount) ?></div><div class="k">Carts Scanned</div></div>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($rows): ?>
  <form method="POST" action="<?= $h(strtok($_SERVER['REQUEST_URI'], '?')) ?>" id="iaForm">
    <input type="hidden" name="date_start" value="<?= $h($dateStart) ?>">
    <input type="hidden" name="date_end" value="<?= $h($dateEnd) ?>">
    <div class="card">
      <h2>Item Average</h2>
      <p class="lede">
        In-pantry carts only (no deliveries, events or OrderAhead). Each average is over the carts
        that had the item. By weight, Calculated Factor = average per cart ÷ family size. By count, orders
        round up to a whole item, so it is the factor whose rounded amounts come closest to the average for
        these households; the small print shows what orders would average with it.
      </p>
      <div class="ia-top">
        <label><input type="checkbox" id="iaOnly"> Show only items on the order form</label>
        <?= $setBtn ?>
      </div>
      <div style="overflow-x:auto;">
      <table class="data">
        <thead>
          <tr>
            <th>Item</th>
            <th class="num">Carts with Item</th>
            <th class="num">Avg Qty per Cart</th>
            <th class="num">Avg Weight per Cart</th>
            <th class="num">Family Factor Now</th>
            <th class="num">Calculated Factor</th>
            <th class="pick">Add Family Factor?<br>
              <input type="checkbox" id="iaAll" aria-label="Tick every item that can be set" title="Tick every item that can be set"<?= $canSet && $settable ? '' : ' disabled' ?>></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $r):
            $both = $r['avg_qty'] !== null && $r['avg_lbs'] !== null; ?>
          <tr<?= $r['now'] === null ? ' class="ia-off"' : '' ?>>
            <td><?= $h($r['name']) ?>
              <?php if ($r['sizes']): ?><div class="ia-sub"><?= $h(implode(' · ', $r['sizes'])) ?></div><?php endif; ?></td>
            <td class="num"><?= $r['carts'] ?></td>
            <td class="num"><?= $r['avg_qty'] === null ? '—' : iaNum($r['avg_qty']) ?>
              <?php if ($both): ?><div class="ia-sub"><?= $r['qty_carts'] ?> cart<?= $r['qty_carts'] === 1 ? '' : 's' ?></div><?php endif; ?></td>
            <td class="num"><?= $r['avg_lbs'] === null ? '—' : iaNum($r['avg_lbs']) . ' lb' ?>
              <?php if ($both): ?><div class="ia-sub"><?= $r['lbs_carts'] ?> cart<?= $r['lbs_carts'] === 1 ? '' : 's' ?></div><?php endif; ?></td>
            <td class="num"><?= $r['now'] === null ? '—' : number_format($r['now'], 2) ?></td>
            <td class="num"><?php if ($r['calc'] !== null): ?><strong><?= number_format($r['calc'], 2) ?></strong><div class="ia-sub"><?= $h($r['how']) ?></div>
              <?php else: ?><span class="ia-sub"><?= $h($r['why']) ?></span><?php endif; ?></td>
            <td class="pick"><input type="checkbox" name="items[]" value="<?= $h($r['key']) ?>"
                aria-label="Add Family Factor for <?= $h($r['name']) ?>"<?= $canSet && $r['calc'] !== null ? '' : ' disabled title="' . $h($canSet ? $r['why'] : 'Only the administrator can change Family Factors') . '"' ?>></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <div style="margin-top:14px;"><?= $setBtn ?></div>
    </div>
  </form>
  <script>
  (function () {
    var form = document.getElementById('iaForm');
    var all  = document.getElementById('iaAll');
    var boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="items[]"]:not(:disabled)'));
    function ticked() { return boxes.filter(function (b) { return b.checked; }).length; }
    function sync() {
      var n = ticked();
      all.checked = n > 0 && n === boxes.length;
      all.indeterminate = n > 0 && n < boxes.length;
    }
    all.addEventListener('change', function () {
      boxes.forEach(function (b) { b.checked = all.checked; });
      sync();
    });
    boxes.forEach(function (b) { b.addEventListener('change', sync); });
    document.getElementById('iaOnly').addEventListener('change', function () {
      var hide = this.checked;
      form.querySelectorAll('tr.ia-off').forEach(function (tr) { tr.style.display = hide ? 'none' : ''; });
    });
    form.addEventListener('submit', function (e) {
      var n = ticked();
      if (!n) {
        e.preventDefault();
        alert('Tick "Add Family Factor?" for at least one item first.');
      } else if (!confirm('Replace the Family Factor of ' + n + ' item' + (n === 1 ? '' : 's')
          + ' with the calculated one? This changes the amounts on new orders right away.')) {
        e.preventDefault();
      }
    });
    sync();
  })();
  </script>
  <?php else: ?>
    <div class="card"><div class="no-data">No in-pantry carts found in the selected date range.</div></div>
  <?php endif; ?>
</div>
<?php renderFoot(); ?>
