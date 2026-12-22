# Asset audit (GLPI plugin)

Physical inventory audits for GLPI. Start an audit for an entity (optionally with its
sub-entities) and some device types; the plugin freezes the list of expected items. Counters
choose a location, scan items into a cart and submit it. Each counted item gets its **Date of last
physical inventory** set to today and its **location** corrected. While counting you see what
remains (downloadable); on completion, the variances.

- GLPI 11.0.x (tested target: 11.0.14), PHP 8.2+
- Status: **1.2.0**: start (optionally limited to some types), count (optionally recording shelves), undo, complete, reopen, results and downloads.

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
its sub-entities) and the item types; the form shows how many items will be expected. To audit only
some types of an item type (for example Peripherals of type *VR Headsets*), tick those types
under the item type; *(no type)* selects items whose type is empty, and leaving every type
unticked audits them all. Starting freezes that list. It can't overlap an open audit on the same
entity, item type and type: an audit on all types of an item type blocks any other audit on it.
Scanned items of a type that wasn't picked are counted as unexpected.
*Refresh expected list* adds items that match later (for example, new purchases).

If the **transitmanager** plugin is active, items in transit are listed separately and don't count
as remaining.

## Counting

On an open audit (Count right), scan items (or find them by name or ID) into your cart and
**Submit cart**. Your cart is kept on the server until you submit it.

*Where are you counting?* is optional. Left on **Keep each item's current location**, counting
only sets the inventory date. To record where items are stored, choose a location first: the list
is searchable, and shows each location's **Code** in brackets, so you can click it and scan a
shelf label (an exact code match is selected by the scanner's Enter). Each item in the cart keeps
the location chosen when it was scanned (see the *Counted in* column), so you can scan shelf A
and its items, then shelf B and its items, and submit once. Give your shelves and racks a
**Code** under *Setup > Dropdowns > Locations* to use this.

For each counted item:

- its *Date of last physical inventory* (financial information) is set to today; the financial
  information record is created if the item has none;
- if a location was chosen and differs, the item's location is set to it. On items managed by
  automatic inventory, GLPI then **locks the location field** (as for any manual edit), so the
  agent and location rules no longer change it. Asset business rules run as on a manual edit.

Items not on the expected list are counted as *unexpected*; codes that match nothing are kept as
*unknown codes*. An item counted twice keeps the newest location. Items in transit keep their
location.

## Undo

- **Un-count** (Counted tab): your own lines with Count, any line with Manage.
- **Cancel audit**: the starter (with Start) or Manage, if they cover all the audit's entities.

Both put back the inventory date and location the count replaced, and remove the location lock
if the audit created it, but **only where the value is still the one the audit wrote**: anything
changed since is left alone and reported. Financial information records created by the audit are
kept (with an empty date). Effects of asset business rules that ran on the location change are not
undone. Items now in an entity you don't work in are never touched by undo. If someone changed
an item between two counts, undo goes back to their value.

## Known side effects and caveats

- Setting the inventory date may **autofill other empty dates** of the financial information,
  if the entity is configured to do so (Administration > Entities > Assets).
- A location change **locks the location** on inventory-managed items and runs asset business
  rules, exactly like a manual edit.
- Items managed globally (one record for several units) count as one item.
- The plugin's rights let counters update the inventory date and location of assets in their
  entities **without the Update right on those assets**. Grant Count accordingly.

## Completing and results

**Complete audit** (the starter with Start, or Manage, if they cover all the audit's entities)
makes the results final. It is refused while someone's cart is not submitted; Manage can discard
pending carts. Manage can **reopen** a completed audit.

The **Results** tab groups the lines: missing, missing and no longer in the audit (deleted,
purged or moved out), in transit, unexpected, relocated, counted as expected. While an audit is
open, Manage sees a preview.

Downloads (CSV, comma-separated, or XLSX): the remaining list while counting, and the full
results with the unknown codes. Everyone with Read can download what they can see.

The automatic action **AuditClaimRelease** (hourly, Setup > Automatic actions) releases audits
left in *Processing* by a server error.

## Configuration (Setup > Plugins > Asset audit, or the button on the audit list)

- **Item types that can be audited**: core hardware and active custom asset definitions that
  have financial information (which holds the inventory date) and a location.
- **Statuses left out of the expected list**, for example disposed or stolen.
- **Maximum items in one cart**.
- **Scanning**: which identifiers a scanned code matches (serial, inventory number,
  immobilization number), and optionally a Fields plugin field.

## License

GPLv3 or later. See `LICENSE`.
