# Asset audit (GLPI plugin)

Physical inventory audits for GLPI. Start an audit for an entity (optionally with its
sub-entities) and some device types; the plugin freezes the list of expected items. Counters
choose a location, scan items into a cart and submit it. Each counted item gets its **Date of last
physical inventory** set to today and its **location** corrected. While counting you see what
remains (downloadable); on completion, the variances.

- GLPI 11.0.x (tested target: 11.0.14), PHP 8.2+
- Status: **0.2.0, in development**. Audits can be started and their remaining items listed;
  counting, undo, completion, results and downloads follow in the next versions.

## Install

Copy the folder to `glpi/plugins/assetaudit`, then:

```sh
sudo -u www-data php bin/console plugin:install assetaudit --username=<admin login>
sudo -u www-data php bin/console plugin:activate assetaudit
```

or use Setup > Plugins. Users must log out and back in to see the menu entry.

On first install, profiles that can update GLPI's general setup (Super-Admin by default) get
every plugin right. Grant the others under Administration > Profiles > *Asset audit*.
Reinstalling or upgrading **keeps** existing rights and configuration. Uninstalling removes the
plugin's tables, rights and history rows.

## Rights

| Right | Meaning |
|---|---|
| Asset audits: Read | See audits of my entities, their progress and results; download lists |
| Asset audits: Count | Scan and submit items in open audits; un-count my own lines |
| Asset audits: Start | Start audits and refresh their expected list; complete or cancel my own audits |
| Asset audits: Manage | Complete, cancel and reopen any audit of my entities; un-count any line |
| Configuration: Read / Update | Plugin configuration page |

Every action also needs Read. "My entities" means the active entity and its sub-entities that
the active profile covers, whatever the "+" (sub-entities) setting of the entity selector.

**Count, Start and Manage do not require the Update right on assets**: a counter can set the
inventory date and location of assets in their entities without being able to edit those assets
otherwise. They must still be able to see the item type.

## Starting an audit

*Tools > Asset audits > Start an audit* (Start right). Choose the entity (and whether to include
its sub-entities) and the item types; the form shows how many items will be expected. Starting
freezes that list. It can't overlap an open audit on the same entity and item type.
*Refresh expected list* adds items that match later (for example, new purchases).

If the **transitmanager** plugin is active, items in transit are listed separately and don't count
as remaining.

## Configuration (Setup > Plugins > Asset audit, or the button on the audit list)

- **Item types that can be audited**: core hardware and active custom asset definitions that
  have financial information (which holds the inventory date) and a location.
- **Statuses left out of the expected list**, for example disposed or stolen.
- **Maximum items in one cart**.
- **Scanning**: which identifiers a scanned code matches (serial, inventory number,
  immobilization number), and optionally a Fields plugin field.

## License

GPLv3 or later. See `LICENSE`.
