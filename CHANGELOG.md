# Changelog

## 0.2.0 (unreleased): P1 start and expected list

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
