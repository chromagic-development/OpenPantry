# Plan: merge picklist.db into openpantry.db

Status: **proposal, not started.** Written 2026-12-13.

## Why

OpenPantry keeps two SQLite files:

| File | Tables |
|---|---|
| `openpantry.db` | inventory, scans, orders (scan-station orders), upc_lookup, produce_lookup, settings, delivery_clients, delivery_volunteers, orderahead_map, and the rest |
| `picklist.db` | config_items (order-form items), menu_categories, menu_settings, orders (menu-counter orders), order_items |

The menu counter started out as a separate app (PantryPrep), but delivery,
reports, Inventory, Lookup Tables and Deduplicate now read or write both files.
That causes three problems:

1. **No all-or-nothing save across the two files.** A Generic Name rename saves
   to openpantry.db, and the follow-up change to the Active Items list
   (`orderFormFollowName`) is a second, separate save to picklist.db. If the
   second save fails, the files disagree. ATTACH doesn't fix this: in WAL mode,
   SQLite only guarantees an atomic commit within a single file.
2. **No enforced link between an order-form item and its inventory row.**
   `config_items.item_name` is matched to `inventory.generic_name` by text in
   PHP. That's why renames used to orphan Active Items, and why admin.php needs
   its "Not in inventory" flag. A foreign key can only enforce the link when
   both tables are in the same file.
3. **Two backups and two connections.** Delivery pages and reports open both
   files on every request. Backups copy two files that can be a few seconds
   apart in time.

The work splits into two phases. **Phase 1** is a mechanical merge with no
change in behavior. **Phase 2** adds the enforced link, which is where most of
the benefit comes from. Phase 1 is worth doing only if Phase 2 follows.

---

## Phase 1: one database file

### 1.1 Table names in the merged file

Both files have a table named `orders`, so the menu-counter tables get a
`counter_` prefix. Every other table keeps its name.

| picklist.db | openpantry.db after the merge |
|---|---|
| orders | **counter_orders** |
| order_items | **counter_order_items** (FK to counter_orders, ON DELETE CASCADE) |
| config_items | config_items |
| menu_categories | menu_categories |
| menu_settings | menu_settings |

Ids are copied as they are, so `counter_order_items.order_id`,
`counter_order_items.config_item_id` and the AUTOINCREMENT counters stay valid.
The index `idx_order_items_order` comes along, renamed to
`idx_counter_order_items_order`.

### 1.2 Schema

- Move the CREATE TABLE and ALTER blocks out of `menucounter/db.php`
  (`openPicklistDb()`) into `schema.sql` under the new names. Fold every column
  that is currently added by ALTER into the CREATE (unavailable, size_options,
  family_factor, config_item_id, use_adults, use_children,
  delivery_sort_order).
- Keep the default config_items seed (the 14 starter items) and the
  menu_categories seed for fresh installs. They run only when the table is
  empty.

### 1.3 One-time data migration

Add `migrateMergePicklist(PDO $db)` to `db.php` and call it from `getDB()`,
alongside the other `migrate*` calls. `migrateAdminAccessSettings()` already
copies data out of picklist.db once, so this follows the same pattern.

1. Return at once if `settings.picklist_merged_at` is set, or if picklist.db
   doesn't exist (a fresh install).
2. Checkpoint picklist.db's WAL into the main file, the same way
   `fsRelocateDb()` does. If a connection blocks the checkpoint, give up and
   retry on the next request.
3. `ATTACH` picklist.db as `old`. Use a read-only `file:...?mode=ro` URI if
   the host's SQLite accepts URI filenames in ATTACH (check on the server);
   otherwise use a plain ATTACH, since the migration only reads from it.
4. `BEGIN IMMEDIATE` on the main file, then for each table:
   `INSERT INTO counter_orders SELECT ... FROM old.orders` (and the same for
   the others), with explicit column lists rather than `SELECT *`.
5. Check that the row counts match for every table. If any differ,
   `ROLLBACK`, log the counts and leave the flag unset.
6. Set `settings.picklist_merged_at` to the current time, `COMMIT`, then
   `DETACH`.

**picklist.db is not changed or deleted.** It stays on the server as the
rollback copy (see 1.6).

### 1.4 Code changes

The work is mostly search and replace. Each file below needs its picklist
queries pointed at the merged tables. In files that also query openpantry's
own `orders` table, check each query by hand to see which table it means.

**Connections**
- `menucounter/db.php`: delete its `getDB()` and `openPicklistDb()`, and
  `require_once '../db.php'` so menucounter pages use the main `getDB()`.
  `foodscanSetting()` and `foodscanInventoryGenericNames()` then become plain
  queries on `getDB()`, without opening a second connection.
  - Check: the main `getDB()` sets `FETCH_ASSOC` as the default fetch mode,
    while menucounter's doesn't. I found no menucounter code that reads rows
    by number, but test every menucounter page.
  - Cost: each kiosk poll to api.php will run the main schema pass. Measured
    earlier at about 0.4 ms, which is acceptable, but re-measure.
- `delivery/db.php`: `picklistDB()` returns `getDB()` during the switch. Once
  every caller passes `$db`, remove it.
- `monitor.php`: `monitorMenuOrders()` reads `counter_orders` from the main
  file. The separate "Menu-counter database (picklist.db)" health check is no
  longer needed.

**Queries that rename `orders` / `order_items` to `counter_orders` /
`counter_order_items`** (counts are SQL lines naming those tables today):
- `menucounter/api.php` (18), `menucounter/db.php` (5),
  `menucounter/reports/orders_listing.php` (5),
  `menucounter/deduplicate/deduplicate.php` (3),
  `menucounter/reports/volume/volume_report.php` (2),
  `menucounter/submit_order.php` (2). `orders.php`, `index.php` and
  `admin.php` there only call `getDB()`, so they need no query changes.
- `delivery/db.php`: the 5 `order_items` updates in `orderFormFollowName()`.
  Its `INSERT INTO orders` (persisting a delivery) is openpantry's own table
  and stays as it is.
- `reports/impact_report/impact_report.php` (8),
  `reports/traffic_report/traffic_report.php`
- `monitor.php`: the `FROM orders` in `monitorMenuOrders()` only. The one
  above it reads scan-station orders.

**Code that opens picklist.db through `picklistDB()` / `$pdb`**: change it to
use `$db`.
- `delivery/index.php`, `print_menus.php`, `print_packing_lists.php`,
  `process_upload.php`, `submit_delivery.php`, `debug_menu.php`
- `inventory/inventory.php` (auto-add on Deliverable)
- `deduplicate/deduplicate.php`, `lookup_admin/lookup_admin.php`
  (`orderFormFollowNameNote`)
- The two reports above. They can now join counter orders to inventory in SQL
  instead of combining the results in PHP. Doing that is optional.

**Single transactions, the main reason for the merge.**
`orderFormFollowName()`, `addDeliverableItemsToOrderForm()` and
`saveDeliveryCategoryOrder()` each start their own `BEGIN IMMEDIATE`. Change
them to start a transaction only when `!$db->inTransaction()`. Then wrap each
caller's inventory change and its order-form follow-up in one transaction:
- the UPC rename in lookup_admin
- the merge and delete in Deduplicate
- the Deliverable save in inventory.php

With that in place, a failure rolls back both changes.

**Paths, docs, and the dev setup**
- `paths.php`: keep the `picklist.db` legacy path only so the migration can
  find its source. Update the header comment.
- `README.md`: the file layout section, "Files for scheduled backups" (one
  file now), and the SQLite tuning note.
- `menucounter/README.txt`
- `docs/make_admin_handbook.py`: 4 mentions of picklist.db. Rebuild the PDF.
- `.htaccess` needs no change.

### 1.5 Testing before deploy (local harness)

1. In FileZilla, **download** fresh copies of both live databases. Don't upload
   anything. The snapshots in Desktop/Footprints are from August and are too
   old for this test.
2. Run the local `php -S` harness with `OPENPANTRY_DB_DIR` pointed at a scratch
   copy of them.
3. Before switching to the new code, record these numbers from the old code:
   - rows per picklist table
   - Impact report totals for a fixed date range
   - Traffic report figures for the same range
   - today's monitor counts
   - the delivery menu for one client
4. Switch to the new code and load any page, which runs the migration. Check:
   - row counts match, and `PRAGMA foreign_key_check` and
     `PRAGMA integrity_check` are clean
   - every number from step 3 is identical
5. Run through the main flows:
   - a kiosk order, start to finish
   - kitchen dashboard: complete an order
   - Admin: add, toggle and reorder items and categories
   - delivery: submit, upload, print menus and packing lists, label station
   - Lookup Tables: rename, with the Active Items follow-up
   - Deduplicate: merge
   - Inventory: tick Deliverable
6. Make one save fail partway (for example, a forced exception after the
   inventory write). Confirm neither database table changed.
7. Run the migration a second time and confirm it does nothing.

### 1.6 Deploy

1. **Do this while the pantry is closed.** FileZilla uploads one file at a
   time, so for a minute or two some pages run new code while others run old.
   If a kiosk saves an order in that window, it goes to the old file.
2. Download fresh backups of both databases.
3. Upload every changed file in one batch. As always, never upload a `.db`
   file. (The one exception is the fallback in 1.7.)
4. Load the admin page. That runs the migration. Then check:
   - the migration ran. Add a line to the Monitor page as part of Phase 1
     that shows `picklist_merged_at` or the migration's logged error, so this
     can be checked without a shell on the server.
   - Monitor is green
   - a test kiosk order appears in the kitchen dashboard
   - the Impact report matches the numbers taken before the deploy
5. Repoint the scheduled backup to back up only openpantry.db, while keeping
   the old picklist.db backup for now.

**Rollback:** re-upload the previous versions of the changed files. The old
code reads picklist.db, which has everything up to the switch. Any menu-counter
orders taken after the switch exist only in `counter_orders`, so copy those
back to picklist.db with a small script before rolling back. This is easy as
long as it happens before the next service day.

**Retire picklist.db:** after a few weeks with no problems, rename it on the
server to `picklist.db.retired` and drop it from backups. Keep the migration
function. It does nothing on a fresh install, and it still works on an old one.

### 1.7 Fallback: merge on this computer, then upload the merged file

Use this instead of 1.6 if the merge on the server fails or can't run there
(for example, if the host's SQLite refuses the ATTACH). It runs the same
`migrateMergePicklist()` code, just here instead of on the server.

**Only while the pantry is closed and nobody is using the web forms.** Anything
saved on the server between the download (step 2) and the swap (step 6) is
lost when the merged file replaces the live one. Also avoid the reorder-alert
cron's run time, since the cron opens openpantry.db too.

This is the one time a `.db` file is uploaded on purpose. Upload only the
merged `openpantry.db`, under a temporary name, and nothing else.

1. **Find the database folder.** If `openpantry/.htaccess` sets
   `OPENPANTRY_DB_DIR`, both databases are in that folder, outside
   `public_html`. Otherwise `openpantry.db` is in `public_html/openpantry/` and
   `picklist.db` is in `public_html/openpantry/menucounter/`. Every server
   step below happens in those folders.
2. **Download all the database files** in FileZilla into a new, empty folder
   on this computer, in one go:
   - `openpantry.db`, plus `openpantry.db-wal` and `openpantry.db-shm` if they
     exist
   - `picklist.db`, plus its `-wal` and `-shm` if they exist

   Recent saves can sit in a `-wal` file rather than the `.db`, so a `-wal`
   must travel with its `.db`. With nobody using the site there's usually no
   `-wal` at all, since SQLite folds it in and deletes it when the last
   connection closes. Note each file's size and modified time as FileZilla
   shows them.
3. **Merge here (Claude).** Copy the downloaded files into a scratch folder for
   the local harness, keeping each `-wal` next to its `.db`. Then do 1.5 steps
   3 and 4: record the numbers with the old code, switch to the new code and
   load a page, which runs the migration and sets `picklist_merged_at`. Check
   the row counts, `PRAGMA integrity_check`, `PRAGMA foreign_key_check` and
   that every number is unchanged.
4. **Make the merged file self-contained (Claude).** Stop the harness, run
   `PRAGMA wal_checkpoint(TRUNCATE)` on the merged `openpantry.db` and confirm
   no `openpantry.db-wal` is left next to it. The single `.db` file must hold
   everything, because only that file is uploaded.
5. **Check that nothing changed on the server.** In FileZilla, compare the
   server's `openpantry.db` and `picklist.db` (and any `-wal`) with the sizes
   and times noted in step 2. If anything changed, something was saved after
   the download: start again from step 2.
6. **Upload and swap**, in the database folder from step 1:
   1. Upload the merged file as `openpantry.db.merged`, not over the live
      file. The app ignores that name. Check its size on the server matches
      the local file.
   2. Rename the live `openpantry.db` to `openpantry.db.premerge`. If an
      `openpantry.db-wal` or `-shm` is there, rename it to
      `openpantry.db.premerge-wal` / `-shm` so it stays with its backup and
      can't be applied to the new file.
   3. Rename `openpantry.db.merged` to `openpantry.db`.

   Do these three steps back to back without loading any page in between. If
   a request comes in while no `openpantry.db` exists, the app creates a new
   empty one.
7. **Upload the new code**, every changed file in one batch, as in 1.6
   step 3. Upload the database before the code. The old code runs fine on the
   merged file, since it ignores the new tables. The new code on the old file
   would run the merge on the server instead.
8. **Check**, as in 1.6 step 4. The Monitor line shows `picklist_merged_at`
   with the time of the merge on this computer. The server-side migration sees
   the flag and does nothing.
9. Leave `picklist.db` on the server untouched. As in 1.6, it's the rollback
   copy until it's retired.

**Rollback:** rename `openpantry.db` to `openpantry.db.failed`, rename
`openpantry.db.premerge` back to `openpantry.db` (and any
`openpantry.db.premerge-wal` / `-shm` back to `openpantry.db-wal` / `-shm`),
then re-upload the previous code. Any menu-counter orders
taken after the switch need copying back to picklist.db, as in 1.6. Keep the
step 2 download on this computer as a second backup.

---

## Phase 2: enforce the link to inventory

### What's actually possible

openpantry.db is keyed by name throughout. `inventory`'s primary key is
`generic_name`, and scans, upc_lookup, produce_lookup and orderahead_map all
store the name as text. There's no numeric item id to link to. Adding one would
be a much larger change than this plan covers.

Because `generic_name` is the primary key, a foreign key can point at it, and
SQLite can carry renames along automatically. Both connections already run
`PRAGMA foreign_keys = ON`.

### Design

- **Plain items:** add
  `config_items.generic_name TEXT REFERENCES inventory(generic_name) ON UPDATE CASCADE ON DELETE SET NULL`.
  SQLite allows this with ADD COLUMN because the default is NULL.
- **Sized items** (Diapers, with sizes "Small" and "Large", match inventory rows
  named "Diapers Small" and "Diapers Large"): one config row covers several
  inventory rows, so one column can't hold the link. Add a child table:
  `config_item_sizes(id, config_item_id → config_items ON DELETE CASCADE, size, sort_order, generic_name → inventory ON UPDATE CASCADE ON DELETE CASCADE)`.
  It replaces the comma-separated `size_options` text. The Admin size editor
  has to change for this, so it could be a later step.
- **Backfill:** fill the new columns by matching the names without regard to
  capitals or spacing, the way the code matches them now. Rows that don't match
  (the ones flagged "Not in inventory" today) stay NULL and are listed for an
  admin to fix.

### What it replaces

| Today | After Phase 2 |
|---|---|
| The rename branch of `orderFormFollowName()` | `ON UPDATE CASCADE`: the lookup_admin `UPDATE inventory SET generic_name` carries the change to the order form by itself |
| Name matching in `buildDeliveryItems()`, `deliveryCategoryByName()`, `deliveryMenuFlat()` | A JOIN on `generic_name` |
| The "Not in inventory" flag (`inInventory()` in admin.php plus the `INVENTORY_NAMES` list) | `generic_name IS NULL` |
| Size renames and merges by string prefix | Rows in `config_item_sizes`, carried by the cascade |

### What stays

- **Merges.** When one name is merged into another that already exists
  (Deduplicate, or a UPC rename onto an existing name), the order-form rows
  still have to be combined in code. `orderFormFollowName()` keeps that part,
  which is much smaller. Run it **before** the source inventory row is
  deleted, or the ON DELETE action fires first.
- **Order history.** `counter_order_items.item_name` stays as a text snapshot,
  so past orders keep their name.
- **Case-only duplicates.** The inventory primary key compares capitals
  exactly, but the app ignores them. Two inventory rows that differ only in
  capitals stay possible. Deduplicate already handles that.

---

## Size and order of work

- Phase 1 touches about 20 files plus the docs and handbook. It's one focused
  piece of work, then the local test (1.5), then a deploy while the pantry is
  closed.
- Phase 2a (plain items: column, backfill, JOINs, smaller follow-name code)
  comes after Phase 1 has run cleanly for a few weeks.
- Phase 2b (`config_item_sizes` and the Admin size editor) is optional and can
  come later.

## Decisions to make before starting

1. Table names: are `counter_orders` / `counter_order_items` fine?
2. Rollback window: how long does picklist.db stay on the server before it's
   retired?
3. Phase 2b: worth doing, or keep the comma-separated sizes list?
