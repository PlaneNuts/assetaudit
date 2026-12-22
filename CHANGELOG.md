# Changelog

## 0.1.0 (unreleased): P0 skeleton

- Plugin skeleton for GLPI 11.0.x: `setup.php`, `hook.php`, PSR-4 classes under
  `GlpiPlugin\Assetaudit`.
- Install creates every table of the data model (audits, audit entities and item types, active
  scopes, lines, carts, cart items, unknown codes, events, configuration). Install is idempotent;
  uninstall removes the tables, rights and the plugin's history rows.
- Rights: *Asset audits* (Read, Count, Start, Manage) and *Configuration* (Read, Update) on a
  profile tab. Added only where missing, so grants survive reinstalls. On first install, profiles
  that can update GLPI's general setup (Super-Admin) get all of them.
- *Tools > Asset audits*: the audit list (visible audits only, status filter, paging). Starting an
  audit comes in 0.2.0.
- Configuration page: item types (only those with financial information and a location),
  excluded statuses, cart size, scan lookup fields, Fields plugin field.
- Core search on audits is restricted to visible audits (`plugin_assetaudit_addDefaultWhere`).
- `tools/extract_pot.php` and `locales/assetaudit.pot`.
