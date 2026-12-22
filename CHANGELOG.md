# Changelog

## 1.2.0 (2026-12-22): optional location and shelf labels

- **The location is optional.** The count screen starts on *Keep each item's current location*:
  counting then sets the date of last physical inventory only, and leaves the location alone (no
  lock, nothing to restore on undo). These lines get a *Location kept* badge.
- **Searchable location list.** Type part of a location's name, or click the list and scan a shelf
  label: options show the location's code in brackets, and an exact code match comes first, so
  the scanner's Enter picks it. Then the cursor goes back to the item scan field. The item scan
  field never matches locations.
- **One cart, several shelves.** Each item in the cart keeps the location chosen when it was
  scanned, shown in a new *Counted in* column. Scanning an item again at another shelf moves it
  there in the cart. Changing the location only applies to the next scans.
- Counting no longer needs a location first. A recount with *Keep* never moves an item back.
- Unknown codes scanned without a location are shown to whoever scanned them and to users who
  cover all the audit's entities.
- Upgrade: items already in a cart keep the location of their cart.

## 1.1.0 (2026-12-22): type filter

- **Audit only some types of an item type**, e.g. Peripherals of type "VR Headsets". The start
  form lists the types of each ticked item type, with "(no type)" for items whose type is empty;
  leaving them all unticked audits every type, as before. Works for custom assets too (each
  definition's own types). The preview, the snapshot and *Refresh expected list* follow the
  filter; the audit page and the audit list show it ("Peripherals: VR Headsets").
- Items of another type that are scanned are counted as unexpected (unchanged rule).
- Two open audits on the same entity and item type are now allowed when their types don't
  overlap. An audit on all types still blocks any other audit on that item type. Starting and
  reopening audits now take turns on a lock, so two audits started at the same moment can't
  overlap.
- Upgrade: existing audits keep auditing all types.
- The local test checklist is no longer offered for the repository (kept out by `.gitignore`).

## 1.0.0 (2026-12-22): P5 hardening

First release: physical inventory audits with scanning, inventory date and location updates,
undo, variances and downloads (see 0.1.0–0.5.0 below). Changes since 0.5.0, from a security
review against the specification and large-audit checks:

**Security**
- Undo (un-count and cancel) no longer writes to an item that is now in an entity you don't work
  in (moved since the count, or an unexpected find from someone else's entity): it is left as it
  is, with a warning.
- A cancel or completion that takes longer than an hour is no longer released halfway by the
  `AuditClaimRelease` automatic action: the running request keeps its claim fresh, and checks
  that it still holds it before committing.
- Scans, unknown codes and location changes are written under the open-audit guard, so nothing
  slips into a cart once an audit is being completed or cancelled. Completing also removes any
  leftover cart rows.
- Unknown codes, and the location an item was counted in, are only shown for locations of the
  entities you work in. The audit list's counted / expected totals only count your part.
- A choice between several matches is recorded as a scan only when the code really matches the
  item; otherwise it is marked *Manual*.
- Refresh is refused on the server (not only hidden) while an interrupted cancel is pending.

**Undo**
- When someone changed an item's date or location between two counts, undo now goes back to
  their value instead of the one from before the first count.

**Performance**
- The cart is built with a few queries per item type instead of several per row (every scan
  returns it).
- Completing writes the results with one update per group of lines; the results page classifies
  the lines once per request.

## 0.5.0 (unreleased): P4 completion, results and downloads (tested)

- **Complete audit** (the starter with Start, or Manage, covering all the audit's entities). Refused
  while carts are not submitted: the page lists whose carts are pending, and Manage can **discard
  carts**. Completing freezes each line's result, so the results never change afterwards.
- **Results** tab: summary and variance groups (missing; missing and no longer in the audit, with
  the reason; in transit; unexpected; relocated; counted as expected). Shown for completed and
  cancelled audits, and as a live preview for Manage while an audit is open.
- **Reopen audit** (Manage): a completed audit becomes open again (for example to count a missed
  room), unless another open audit now covers the same entities and item types.
- **Downloads**, CSV (comma-separated, UTF-8) and XLSX: the remaining list (open audits) and the
  full results with the unknown codes. Only the lines you can see; protected against spreadsheet
  formula injection.

## 0.4.0 (unreleased): P3 undo (tested)

- **Un-count** a line from the *Counted* tab: your own lines with Count, any line with Manage.
  The item's date of last physical inventory and location are put back as they were before the
  count, and the location lock is removed if the audit created it. A value that changed since
  the count is left as is, with a warning. Unexpected lines disappear; expected ones return to
  *Remaining*.
- **Cancel audit** (the starter with Start, or Manage, covering all the audit's entities): every
  counted item is restored the same way, carts are emptied, and the audit is marked cancelled.
  Its lines stay as the record of what was counted (*Restored* badge, warnings for what could not
  be put back). One line that fails never blocks the cancel.
- A cancel interrupted by a server error is detected: counting is blocked and the page asks to
  cancel again, which resumes where it stopped.
- **Automatic action `AuditClaimRelease`** (hourly): an audit stuck in *Processing* for more than
  an hour goes back to its previous status.

## 0.3.0 (unreleased): P2 counting (tested)

- **Count screen** on open audits (Count right): choose where you are counting, then scan
  (serial, inventory number, immobilization number, Fields plugin field) or find items by name or
  GLPI ID for damaged labels (marked *Manual*). When a code matches several items you choose one.
- **Server-side cart** per user and audit: closing the browser, logging out or using another
  device loses nothing. Rows show already counted, unexpected and in-transit items; a row can be
  removed. Cart size limited by the configuration.
- **Submit cart**: each item is written in its own transaction. The *Date of last physical
  inventory* is set to today (the financial information record is created when missing), and the
  location is set to the cart's location when it differs (on inventory-managed items GLPI then
  locks the location field, like a manual edit). What was there before is kept for undo (0.4.0).
  Items that fail stay in the cart with the reason; the others go through.
- **Unexpected items** (other item type, other entity of yours, or created after the snapshot)
  are counted and listed with an *Unexpected* badge. **Unknown codes** are recorded with
  location, user and date. **Duplicates** are counted once: at another location the newest
  location wins and the move is noted; at the same location nothing changes.
- **Items in transit** get their date but keep their location (receive them in transitmanager).
  A location GLPI would not offer in the item's entity is not applied either; both are shown as
  warnings.
- Audit page: *Counted* and *Unknown codes* tabs.
- Fix: *Refresh expected list* twice within the same second said "This audit is not open". The
  open-audit guard now uses a counter column (`revision`) that always changes.

## 0.2.0 (unreleased): P1 start and expected list (tested)

- **Start an audit** (Start right): name (optional, generated from the entity and date),
  entity from the ones you work in, *include sub-entities* (ticked by default; only those your
  profile covers), item types, comment. A live preview shows how many items will be expected.
- **Snapshot**: starting freezes the expected items (not deleted, not templates, status not
  excluded in the configuration) with their name, serial and inventory numbers, user, location,
  entity and status at that moment. Everything is created in one transaction.
- **No overlapping audits**: an audit can't start while another open audit covers one of the
  same entities for one of the same item types (guarded by a unique key, also under concurrency).
- **Audit page**: details, counters (expected, counted, remaining, in transit, unexpected, unknown
  codes), and the paged *Remaining* list with type, name, ID, serial and inventory numbers, user,
  expected and current location, entity. Items deleted, purged or moved out of the audited
  entities are flagged. Users who cover only some of the audit's entities see their part, marked
  *Partial view*.
- **Refresh expected list** (Start or Manage, open audits): adds items that match since the last
  snapshot, never removes any.
- **Items in transit** (when transitmanager is active): shown in their own *In transit* tab with the
  shipment reference and left out of *Remaining*. transitmanager's tables are only read.
- Audits that are not visible answer "not found"; every action re-checks rights and scope on the
  server. Audit trail of start and refresh in the events table.
- `public/js/assetaudit.js`: confirmation dialogs and the start preview (no inline JS).

## 0.1.0 (unreleased): P0 skeleton (tested)

- Plugin skeleton for GLPI 11.0.x: `setup.php`, `hook.php`, PSR-4 classes under
  `GlpiPlugin\Assetaudit`.
- Install creates every table of the data model (audits, audit entities and item types, active
  scopes, lines, carts, cart items, unknown codes, events, configuration). Install is idempotent;
  uninstall removes the tables, rights and the plugin's history rows.
- Rights: *Asset audits* (Read, Count, Start, Manage) and *Configuration* (Read, Update) on a
  profile tab. Added only where missing, so grants survive reinstalls. On first install, profiles
  that can update GLPI's general setup (Super-Admin) get all of them.
- *Tools > Asset audits*: the audit list (visible audits only, status filter, paging).
- Configuration page: item types (only those with financial information and a location),
  excluded statuses, cart size, scan lookup fields, Fields plugin field.
- Core search on audits is restricted to visible audits (`plugin_assetaudit_addDefaultWhere`).
- `tools/extract_pot.php` and `locales/assetaudit.pot`.
