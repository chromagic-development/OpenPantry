<?php
// OrderAhead import. Staff upload a Distribution Report CSV exported from
// the OrderAhead system. The server matches each row's ItemName against
// the inventory list (case-insensitive on generic_name, then the saved
// orderahead_map mappings) and decrements the matching inventory row:
//   * unit == 'each' → subtract the row's Quantity
//   * unit == 'lb'   → subtract the row's TotalPounds
// If any ItemName can't be matched, nothing is deducted: the page lists
// those names, each with a dropdown of inventory items (or "Ignore"), and
// "Try Again" resends the same file with the choices. The server saves the
// choices so later uploads resolve those names on their own; the "Saved
// mappings" card lists them and lets staff remove a wrong one.
//
// Each successful import is recorded as a closed `orders` row plus `scans`
// rows — see submit_orderahead.php.
$GLOBALS['FS_PREFIX'] = '../';
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../auth.php';
requireLogin();

renderHead('OrderAhead');
renderNav('order_ahead');
?>
<style>
  .oa-h3 { font-size:.85rem; font-weight:800; text-transform:uppercase;
           color: var(--brown); border-bottom: 2px solid var(--cat-bg);
           padding-bottom: 4px; margin: 14px 0 8px; }
  .oa-map-cell { min-width: 260px; }
  .oa-map-cell input  { margin-bottom: 4px; }
  .oa-map-cell select { width: 100%; }
  .oa-map-row.done td:first-child { color: #276437; }
  .oa-from { display:block; color:#777; font-size:.8rem; }
  .oa-muted { color:#777; font-size:.9rem; }
  .oa-stale { color:#8B1A1A; font-size:.8rem; display:block; }
</style>
<div class="container">

<div id="formError" class="banner error" style="display:none;"></div>

<div class="card">
  <h2>Upload OrderAhead Distribution Report</h2>
  <p style="color:#555; font-size:.9rem; margin-bottom:14px;">
    Pick a Distribution Report CSV exported from OrderAhead. The importer
    reads three columns from the file — <strong>ItemName</strong>,
    <strong>Quantity</strong>, and <strong>TotalPounds</strong> — and
    deducts from inventory as follows:
  </p>
  <ul style="color:#555; font-size:.9rem; margin: 0 0 14px 20px; line-height: 1.6;">
    <li>If the matching inventory item's unit is <strong>each</strong>,
        the row's <strong>Quantity</strong> is subtracted.</li>
    <li>If the matching inventory item's unit is <strong>lb</strong>,
        the row's <strong>TotalPounds</strong> is subtracted.</li>
    <li>If any ItemName isn't in inventory and hasn't been mapped before,
        <strong>nothing is deducted</strong>. You'll be asked to pick the
        inventory item for each one (or choose to ignore it), then click
        <strong>Try Again</strong>. Your choices are saved for future uploads.</li>
  </ul>

  <form id="oaForm" enctype="multipart/form-data">
    <div class="row" style="align-items:end;">
      <div style="flex:3 1 320px;">
        <label for="csv">Distribution Report (CSV)</label>
        <input type="file" id="csv" name="csv" accept=".csv,text/csv" required>
      </div>
      <div style="flex:0 0 200px;">
        <button type="submit" id="uploadBtn" class="btn btn-primary"
                style="width:100%;">📤 Remove from Inventory</button>
      </div>
    </div>
  </form>
</div>

<!-- Mapping card. Shown when the upload has items that match nothing. -->
<div id="mapCard" class="card" style="display:none;">
  <h2>Map Skipped Items</h2>
  <p class="oa-muted" style="margin-bottom:10px;">
    These items from <strong id="mapFileName"></strong> aren't in inventory.
    Nothing has been deducted yet. For each one, pick the inventory item it
    should be taken from, or <em>Ignore</em> if inventory doesn't track it.
    Type in the box to narrow the list.
  </p>
  <table class="data">
    <thead>
      <tr>
        <th>Item Name (from CSV)</th>
        <th class="num">Quantity</th>
        <th class="num">TotalPounds</th>
        <th>Inventory item</th>
      </tr>
    </thead>
    <tbody id="mapRows"></tbody>
  </table>
  <div class="row" style="align-items:center; margin-top:14px;">
    <div style="flex:1 1 auto;" class="oa-muted" id="mapProgress"></div>
    <div style="flex:0 0 200px;">
      <button type="button" id="tryAgainBtn" class="btn btn-primary"
              style="width:100%;" disabled>🔁 Try Again</button>
    </div>
  </div>
</div>

<!-- Results card. Hidden until an upload finishes. -->
<div id="resultsCard" class="card" style="display:none;">
  <h2>Import Result</h2>

  <div class="stat-grid" style="margin-bottom:14px;">
    <div class="stat"><div class="v" id="statRows">0</div><div class="k">Rows in CSV</div></div>
    <div class="stat"><div class="v" id="statApplied">0</div><div class="k">Items Deducted</div></div>
    <div class="stat"><div class="v" id="statIgnored">0</div><div class="k">Items Ignored</div></div>
    <div class="stat"><div class="v" id="statSkipped">0</div><div class="k">Zero Quantity</div></div>
  </div>

  <div id="appliedBox" style="display:none;">
    <h3 class="oa-h3">Deductions applied</h3>
    <table class="data">
      <thead>
        <tr>
          <th>Item</th>
          <th class="num">Deducted</th>
          <th>Unit</th>
          <th class="num">New on-hand</th>
        </tr>
      </thead>
      <tbody id="appliedRows"></tbody>
    </table>
  </div>

  <div id="ignoredBox" style="display:none;">
    <h3 class="oa-h3" style="margin-top:18px;">Ignored (mapped to "don't deduct")</h3>
    <table class="data">
      <thead>
        <tr>
          <th>Item Name (from CSV)</th>
          <th class="num">Quantity</th>
          <th class="num">TotalPounds</th>
        </tr>
      </thead>
      <tbody id="ignoredRows"></tbody>
    </table>
  </div>

  <div id="skippedBox" style="display:none;">
    <h3 class="oa-h3" style="margin-top:18px;">Skipped (zero quantity)</h3>
    <table class="data">
      <thead>
        <tr>
          <th>Item Name (from CSV)</th>
          <th class="num">Quantity</th>
          <th class="num">TotalPounds</th>
        </tr>
      </thead>
      <tbody id="skippedRows"></tbody>
    </table>
  </div>
</div>

<!-- Saved mappings. Loaded from orderahead_map.php. -->
<div class="card">
  <h2>Saved Mappings</h2>
  <p class="oa-muted" style="margin-bottom:10px;">
    OrderAhead item names you've matched to inventory. Remove a mapping if
    it's wrong; that item will be asked about again on the next upload.
    Removing a mapping doesn't change any inventory counts.
  </p>
  <div id="mapListEmpty" class="oa-muted" style="display:none;">No saved mappings yet.</div>
  <table class="data" id="mapListTable" style="display:none;">
    <thead>
      <tr>
        <th>Item Name (from CSV)</th>
        <th>Deducts from</th>
        <th></th>
      </tr>
    </thead>
    <tbody id="mapListRows"></tbody>
  </table>
</div>

</div>

<script>
var UPLOAD_LABEL = '📤 Remove from Inventory';
var RETRY_LABEL  = '🔁 Try Again';
var IGNORE_VALUE = '__ignore__';

// The file being imported. Kept after the first attempt so "Try Again"
// resends the same report without the user picking it a second time.
var pendingFile = null;
// Inventory list from the server's needs_mapping reply: [{name, unit}, ...].
var invList = [];

function esc(s) {
  return String(s == null ? '' : s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}
function fmtCount(n) {
  return parseFloat(Number(n).toFixed(2)).toString();
}
function showBanner(kind, msg) {
  var b = document.getElementById('formError');
  b.className = 'banner ' + kind;
  b.textContent = msg;
  b.style.display = 'flex';
  window.scrollTo({ top: 0, behavior: 'smooth' });
}
function showFormError(msg)   { showBanner('error',   '⚠ ' + msg); }
function showFormWarn(msg)    { showBanner('warn',    '⚠ ' + msg); }
function showFormSuccess(msg) { showBanner('success', '✅ ' + msg); }
function clearFormError() {
  var b = document.getElementById('formError');
  b.style.display = 'none';
  b.textContent = '';
}

function fillTable(boxId, bodyId, rows, rowHtml) {
  var box  = document.getElementById(boxId);
  var body = document.getElementById(bodyId);
  body.innerHTML = '';
  if (!rows.length) { box.style.display = 'none'; return; }
  box.style.display = '';
  rows.forEach(function (r) {
    var tr = document.createElement('tr');
    tr.innerHTML = rowHtml(r);
    body.appendChild(tr);
  });
}
function csvRowHtml(r) {
  return '<td>' + esc(r.name) + '</td>' +
         '<td class="num">' + fmtCount(r.qty) + '</td>' +
         '<td class="num">' + fmtCount(r.lbs) + '</td>';
}

function renderResults(data) {
  document.getElementById('statRows').textContent    = data.rows;
  document.getElementById('statApplied').textContent = data.applied.length;
  document.getElementById('statIgnored').textContent = data.ignored.length;
  document.getElementById('statSkipped').textContent = data.skipped.length;

  fillTable('appliedBox', 'appliedRows', data.applied, function (r) {
    var from = (r.from && r.from.length)
      ? '<span class="oa-from">from ' + esc(r.from.join(', ')) + '</span>' : '';
    return '<td>' + esc(r.name) + from + '</td>' +
           '<td class="num">−' + fmtCount(r.deducted) + '</td>' +
           '<td>' + esc(r.unit) + '</td>' +
           '<td class="num">' + fmtCount(r.new_count) + '</td>';
  });
  fillTable('ignoredBox', 'ignoredRows', data.ignored, csvRowHtml);
  fillTable('skippedBox', 'skippedRows', data.skipped, csvRowHtml);

  document.getElementById('resultsCard').style.display = '';
}

// ── Mapping card ─────────────────────────────────────────────────────────

// Rebuild one row's <select> to the inventory items whose name contains the
// filter text. Options are rebuilt rather than hidden because older iOS
// Safari ignores display:none on <option>. The current choice is kept when
// it still matches.
function fillSelect(sel, filter) {
  var keep = sel.value;
  var f = filter.trim().toLowerCase();
  var html = '<option value="">— Choose an item —</option>' +
             '<option value="' + IGNORE_VALUE + '">Ignore (don\'t deduct)</option>';
  var shown = 0;
  invList.forEach(function (it) {
    if (f && it.name.toLowerCase().indexOf(f) === -1) return;
    shown++;
    html += '<option value="' + esc(it.name) + '">' +
            esc(it.name) + ' (' + esc(it.unit) + ')</option>';
  });
  if (f && !shown) html += '<option value="" disabled>No items match "' + esc(filter) + '"</option>';
  sel.innerHTML = html;
  // Restore the previous choice if it's still in the list.
  for (var i = 0; i < sel.options.length; i++) {
    if (sel.options[i].value === keep) { sel.value = keep; break; }
  }
}

function updateMapProgress() {
  var sels = document.querySelectorAll('#mapRows select');
  var done = 0;
  for (var i = 0; i < sels.length; i++) {
    var ok = sels[i].value !== '';
    if (ok) done++;
    var tr = sels[i].closest ? sels[i].closest('tr') : sels[i].parentNode.parentNode;
    if (tr) tr.className = 'oa-map-row' + (ok ? ' done' : '');
  }
  document.getElementById('mapProgress').textContent =
    done + ' of ' + sels.length + ' item' + (sels.length === 1 ? '' : 's') + ' mapped.';
  document.getElementById('tryAgainBtn').disabled = (done !== sels.length || !sels.length);
}

// Current choices: { csvName: inventoryName | "" (ignore) } for every row
// with a selection. Used to rebuild the card after a second needs_mapping.
function currentChoices() {
  var out = {};
  var sels = document.querySelectorAll('#mapRows select');
  for (var i = 0; i < sels.length; i++) {
    if (sels[i].value === '') continue;
    out[sels[i].getAttribute('data-csv')] =
      sels[i].value === IGNORE_VALUE ? '' : sels[i].value;
  }
  return out;
}

function renderMapping(data) {
  var keep = currentChoices();
  invList = data.inventory || [];
  document.getElementById('mapFileName').textContent = pendingFile ? pendingFile.name : 'the report';
  var body = document.getElementById('mapRows');
  body.innerHTML = '';
  data.unmapped.forEach(function (r) {
    var tr = document.createElement('tr');
    tr.className = 'oa-map-row';
    tr.innerHTML = csvRowHtml(r) +
      '<td class="oa-map-cell">' +
        '<input type="search" placeholder="Type to filter…" autocomplete="off">' +
        '<select data-csv="' + esc(r.name) + '"></select>' +
      '</td>';
    body.appendChild(tr);
    var input = tr.querySelector('input');
    var sel   = tr.querySelector('select');
    fillSelect(sel, '');
    if (Object.prototype.hasOwnProperty.call(keep, r.name)) {
      sel.value = keep[r.name] === '' ? IGNORE_VALUE : keep[r.name];
      if (sel.value === '') sel.value = '';   // choice no longer offered
    }
    input.addEventListener('input', function () {
      fillSelect(sel, input.value);
      updateMapProgress();
    });
    sel.addEventListener('change', updateMapProgress);
  });
  document.getElementById('resultsCard').style.display = 'none';
  document.getElementById('mapCard').style.display = '';
  updateMapProgress();
}

function hideMapping() {
  document.getElementById('mapCard').style.display = 'none';
  document.getElementById('mapRows').innerHTML = '';
}

// ── Upload ───────────────────────────────────────────────────────────────

function setBusy(busy) {
  var up = document.getElementById('uploadBtn');
  var ta = document.getElementById('tryAgainBtn');
  up.disabled = busy;
  up.textContent = busy ? 'Uploading…' : UPLOAD_LABEL;
  if (busy) {
    ta.disabled = true;
    ta.textContent = 'Uploading…';
  } else {
    ta.textContent = RETRY_LABEL;
    if (document.getElementById('mapCard').style.display !== 'none') updateMapProgress();
  }
}

// Set once staff confirm deducting a report that was already imported. Kept
// with pendingFile, so "Try Again" after mapping doesn't ask a second time.
var importAgain = false;

// Send pendingFile, plus the mapping choices when retrying.
function sendImport(mappings) {
  var fd = new FormData();
  fd.append('csv', pendingFile);
  if (importAgain) fd.append('again', '1');
  if (mappings) fd.append('mappings', JSON.stringify(mappings));

  setBusy(true);
  fetch('submit_orderahead.php', { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (data) {
      setBusy(false);
      if (!data.ok) {
        showFormError(data.error || 'Could not import the CSV.');
        return;
      }
      if (data.already_imported) {
        if (confirm('This report was already imported on ' + data.imported_at +
                    ' (' + data.filename + ', order #' + data.order_id + ').\n\n' +
                    'Deduct it from inventory a second time?')) {
          importAgain = true;
          sendImport(mappings);
        } else {
          showFormWarn('Nothing was deducted. This report was already imported on ' + data.imported_at + '.');
        }
        return;
      }
      if (data.needs_mapping) {
        renderMapping(data);
        showFormWarn("Nothing was deducted. Please map below skipped items and click 'Try Again'.");
        return;
      }
      hideMapping();
      var msg = 'Imported ' + data.rows + ' row(s): ' +
                data.applied.length + ' deduction(s) applied';
      if (data.ignored.length) msg += ', ' + data.ignored.length + ' ignored';
      if (data.skipped.length) msg += ', ' + data.skipped.length + ' with zero quantity';
      msg += '.';
      if (data.mapped_saved) {
        msg += ' ' + data.mapped_saved + ' new mapping' +
               (data.mapped_saved === 1 ? '' : 's') + ' saved for future uploads.';
      }
      showFormSuccess(msg);
      renderResults(data);
      if (data.mapped_saved) loadMappings();
      // Done with this file: the next upload starts fresh.
      pendingFile = null;
      document.getElementById('csv').value = '';
    })
    .catch(function (err) {
      setBusy(false);
      showFormError('Network error: ' + err.message);
    });
}

document.getElementById('oaForm').addEventListener('submit', function (e) {
  e.preventDefault();
  clearFormError();
  var fileEl = document.getElementById('csv');
  if (!fileEl.files || !fileEl.files[0]) {
    showFormError('Choose a Distribution Report CSV to upload.');
    return;
  }
  // A fresh upload starts over, even mid-mapping.
  hideMapping();
  pendingFile = fileEl.files[0];
  importAgain = false;
  sendImport(null);
});

document.getElementById('tryAgainBtn').addEventListener('click', function () {
  if (!pendingFile) {
    showFormError('Choose the Distribution Report CSV again and click Remove from Inventory.');
    return;
  }
  clearFormError();
  sendImport(currentChoices());
});

// ── Saved mappings ───────────────────────────────────────────────────────

function loadMappings() {
  fetch('orderahead_map.php', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (data) {
      if (!data.ok) return;
      var rows  = data.mappings || [];
      var table = document.getElementById('mapListTable');
      var empty = document.getElementById('mapListEmpty');
      var body  = document.getElementById('mapListRows');
      body.innerHTML = '';
      table.style.display = rows.length ? '' : 'none';
      empty.style.display = rows.length ? 'none' : '';
      rows.forEach(function (m) {
        var target;
        if (m.generic_name === null) {
          target = '<em>Ignore (don\'t deduct)</em>';
        } else {
          target = esc(m.generic_name) + (m.unit ? ' (' + esc(m.unit) + ')' : '');
          if (m.stale) target += '<span class="oa-stale">No longer in inventory: will be asked again</span>';
        }
        var tr = document.createElement('tr');
        tr.innerHTML = '<td>' + esc(m.csv_name) + '</td><td>' + target + '</td>' +
          '<td style="text-align:right;"><button type="button" class="btn btn-secondary">Remove</button></td>';
        tr.querySelector('button').addEventListener('click', function () {
          removeMapping(m, this);
        });
        body.appendChild(tr);
      });
    })
    .catch(function () { /* the list is a convenience; the importer works without it */ });
}

function removeMapping(m, btn) {
  btn.disabled = true;
  var fd = new FormData();
  fd.append('action', 'delete');
  fd.append('csv_name_lc', m.csv_name_lc);
  fetch('orderahead_map.php', { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (data) {
      if (!data.ok) {
        btn.disabled = false;
        showFormError(data.error || 'Could not remove the mapping.');
        return;
      }
      showFormSuccess('Removed the mapping for "' + m.csv_name +
                      '". It will be asked about on the next upload.');
      loadMappings();
    })
    .catch(function (err) {
      btn.disabled = false;
      showFormError('Network error: ' + err.message);
    });
}

loadMappings();
</script>
<?php renderFoot(); ?>
