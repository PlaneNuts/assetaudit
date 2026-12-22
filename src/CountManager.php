<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonDBTM;
use Dropdown;
use Infocom;
use Lockedfield;
use Location;
use Session;
use Throwable;
use Toolbox;

/**
 * Counting (SPEC.md §7 "Scan" and "Submit"): the user's server-side cart and its submission.
 *
 * Submitting writes, per item and in its own transaction, the "Date of last physical inventory"
 * (glpi_infocoms.inventory_date, creating the Infocom when missing) and the location, then marks
 * the audit line counted. What was there before is kept on the line so P3 can restore it.
 *
 * Every public method re-checks rights, scope and audit status itself.
 */
final class CountManager
{
    public const METHOD_SCAN   = 'scan';
    public const METHOD_MANUAL = 'manual';

    public const WARNING_IN_TRANSIT           = 'in_transit';
    public const WARNING_LOCATION_VETOED      = 'location_vetoed';
    public const WARNING_LOCATION_NOT_VISIBLE = 'location_not_visible';

    /** Restore warnings (SPEC §7.1): a value was left as is because it changed since the count. */
    public const RESTORE_SKIPPED_DATE     = 'restore_skipped_date';
    public const RESTORE_SKIPPED_LOCATION = 'restore_skipped_location';
    public const RESTORE_SKIPPED_ITEM     = 'restore_skipped_item';

    /* ------------------------------------------------------------------ */
    /* Access                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * @throws AuditException when the user may not count in this audit right now
     */
    public static function checkCanCount(Audit $audit): void
    {
        if (!Audit::canCount() || !$audit->canViewItem()) {
            throw new AuditException(__('You are not allowed to count in this audit.', 'assetaudit'));
        }
        if ($audit->fields['status'] !== Audit::STATUS_OPEN) {
            throw new AuditException(__('This audit is not open.', 'assetaudit'));
        }
        if (AuditManager::hasInterruptedCancel((int) $audit->getID())) {
            throw new AuditException(__('A cancellation of this audit was interrupted. Cancel it again to finish.', 'assetaudit'));
        }
    }

    /* ------------------------------------------------------------------ */
    /* Locations                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Locations a counter may choose (SPEC §4): those of the audit entities the user covers, and
     * recursive ones of their ancestors. Built on the server; posted values are checked against it.
     *
     * @return array<int, string> locations_id => complete name
     */
    public static function getLocationChoices(Audit $audit): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $entities = array_values(array_intersect(
            AuditManager::getAuditEntities((int) $audit->getID()),
            AuditScope::getEntities()
        ));
        if ($entities === []) {
            return [];
        }
        $ancestors = [];
        foreach ($entities as $id) {
            foreach (getAncestorsOf('glpi_entities', $id) as $ancestor) {
                $ancestors[(int) $ancestor] = (int) $ancestor;
            }
        }

        $or = [['entities_id' => $entities]];
        if ($ancestors !== []) {
            $or[] = ['entities_id' => array_values($ancestors), 'is_recursive' => 1];
        }

        $choices = [];
        foreach (
            $DB->request([
                'SELECT' => ['id', 'completename'],
                'FROM'   => Location::getTable(),
                'WHERE'  => ['OR' => $or],
                'ORDER'  => 'completename',
            ]) as $row
        ) {
            $choices[(int) $row['id']] = (string) $row['completename'];
        }
        return $choices;
    }

    /**
     * A location may be set on an item when GLPI would offer it for the item's entity: the same
     * entity, or a recursive location of an ancestor.
     */
    private static function isLocationVisibleFrom(int $locations_id, int $entities_id): bool
    {
        $location = new Location();
        if (!$location->getFromDB($locations_id)) {
            return false;
        }
        $location_entity = (int) $location->fields['entities_id'];
        if ($location_entity === $entities_id) {
            return true;
        }
        return (int) $location->fields['is_recursive'] === 1
            && in_array($location_entity, array_map('intval', getAncestorsOf('glpi_entities', $entities_id)), true);
    }

    /* ------------------------------------------------------------------ */
    /* Cart                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * The user's cart in this audit, or null if they have none yet.
     *
     * @return array<string, mixed>|null
     */
    public static function getCart(Audit $audit): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'FROM'  => Install::TABLE_CARTS,
            'WHERE' => [
                'plugin_assetaudit_audits_id' => (int) $audit->getID(),
                'users_id'                    => (int) Session::getLoginUserID(),
            ],
            'LIMIT' => 1,
        ])->current();
        return $row ?: null;
    }

    /**
     * Choose where the user is counting. Creates the cart on first use.
     *
     * @throws AuditException
     */
    public static function setLocation(Audit $audit, int $locations_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        self::checkCanCount($audit);
        if (!isset(self::getLocationChoices($audit)[$locations_id])) {
            throw new AuditException(__('Choose a location from the list.', 'assetaudit'));
        }

        $cart = self::getCart($audit);
        if ($cart === null) {
            try {
                $DB->insert(Install::TABLE_CARTS, [
                    'plugin_assetaudit_audits_id' => (int) $audit->getID(),
                    'users_id'                    => (int) Session::getLoginUserID(),
                    'locations_id'                => $locations_id,
                    'date_mod'                    => $_SESSION['glpi_currenttime'],
                ]);
                return;
            } catch (Throwable $e) {
                // Created meanwhile from another tab (UNIQUE audit + user): update it instead.
                $cart = self::getCart($audit);
                if ($cart === null) {
                    throw $e;
                }
            }
        }
        $DB->update(
            Install::TABLE_CARTS,
            ['locations_id' => $locations_id, 'date_mod' => $_SESSION['glpi_currenttime']],
            ['id' => (int) $cart['id']]
        );
    }

    /**
     * The cart, or an error when no location was chosen yet.
     *
     * @return array<string, mixed>
     * @throws AuditException
     */
    private static function requireCart(Audit $audit): array
    {
        $cart = self::getCart($audit);
        if ($cart === null || (int) $cart['locations_id'] <= 0) {
            throw new AuditException(__('Choose the location you are counting in first.', 'assetaudit'));
        }
        return $cart;
    }

    /**
     * A scanned code (SPEC §7 "Scan"): 0 matches = unknown code (recorded), 1 = added to the
     * cart, several = the user chooses.
     *
     * @return array<string, mixed> JSON answer for the page
     * @throws AuditException
     */
    public static function scan(Audit $audit, string $code): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        self::checkCanCount($audit);
        $cart = self::requireCart($audit);

        $code = trim($code);
        if ($code === '') {
            throw new AuditException(__('Scan or type an identifier.', 'assetaudit'));
        }
        if (mb_strlen($code) > ItemLookup::MAX_CODE_LENGTH) {
            throw new AuditException(__('This code is too long.', 'assetaudit'));
        }

        $matches = ItemLookup::find($code);
        if ($matches === []) {
            $DB->insert(Install::TABLE_UNKNOWNCODES, [
                'plugin_assetaudit_audits_id' => (int) $audit->getID(),
                'code'                        => $code,
                'locations_id'                => (int) $cart['locations_id'],
                'users_id'                    => (int) Session::getLoginUserID(),
                'date_creation'               => $_SESSION['glpi_currenttime'],
            ]);
            return [
                'status'  => 'unknown',
                'message' => sprintf(__('No item found for "%s". The code was recorded as unknown.', 'assetaudit'), $code),
            ];
        }
        if (count($matches) === 1) {
            return self::addToCart($audit, $cart, $matches[0], self::METHOD_SCAN, $code);
        }
        return [
            'status'  => 'choose',
            'code'    => $code,
            'matches' => array_map(static fn(CommonDBTM $item) => self::describeItem($audit, $item), $matches),
        ];
    }

    /**
     * Add one item the user chose (after several matches, or from a manual search).
     *
     * @return array<string, mixed>
     * @throws AuditException
     */
    public static function pick(Audit $audit, string $itemtype, int $items_id, string $method, string $code): array
    {
        self::checkCanCount($audit);
        $cart = self::requireCart($audit);

        // Outside the user's scope looks exactly like "not found": no name is disclosed.
        $item = ItemLookup::get($itemtype, $items_id);
        if ($item === null) {
            throw new AuditException(__('Item not found.', 'assetaudit'));
        }
        $method = $method === self::METHOD_MANUAL ? self::METHOD_MANUAL : self::METHOD_SCAN;
        $code   = mb_substr(trim($code), 0, ItemLookup::MAX_CODE_LENGTH);
        return self::addToCart($audit, $cart, $item, $method, $code === '' ? null : $code);
    }

    /**
     * Manual search (SPEC §3 "Manual add").
     *
     * @return array<string, mixed>
     * @throws AuditException
     */
    public static function search(Audit $audit, string $term): array
    {
        self::checkCanCount($audit);
        $items = ItemLookup::search($term);
        return [
            'status'  => 'results',
            'matches' => array_map(static fn(CommonDBTM $item) => self::describeItem($audit, $item), $items),
        ];
    }

    /**
     * @param array<string, mixed> $cart
     * @return array<string, mixed>
     * @throws AuditException
     */
    private static function addToCart(Audit $audit, array $cart, CommonDBTM $item, string $method, ?string $code): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $carts_id = (int) $cart['id'];
        $exists   = countElementsInTable(Install::TABLE_CARTITEMS, [
            'plugin_assetaudit_carts_id' => $carts_id,
            'itemtype'                   => $item::class,
            'items_id'                   => (int) $item->getID(),
        ]) > 0;
        if ($exists) {
            return [
                'status'  => 'notice',
                'message' => sprintf(__('%s is already in your cart.', 'assetaudit'), $item->getNameID(['forceid' => true])),
            ];
        }

        $max = Config::getInstance()->getMaxCartItems();
        if (countElementsInTable(Install::TABLE_CARTITEMS, ['plugin_assetaudit_carts_id' => $carts_id]) >= $max) {
            throw new AuditException(sprintf(
                __('Your cart is full (%d items). Submit it before scanning more.', 'assetaudit'),
                $max
            ));
        }

        try {
            $DB->insert(Install::TABLE_CARTITEMS, [
                'plugin_assetaudit_carts_id' => $carts_id,
                'itemtype'                   => $item::class,
                'items_id'                   => (int) $item->getID(),
                'code'                       => $code,
                'method'                     => $method,
                'date_creation'              => $_SESSION['glpi_currenttime'],
            ]);
        } catch (Throwable $e) {
            // Same item scanned twice at once (UNIQUE cart + item): one row is enough.
            return [
                'status'  => 'notice',
                'message' => sprintf(__('%s is already in your cart.', 'assetaudit'), $item->getNameID(['forceid' => true])),
            ];
        }

        return [
            'status'  => 'added',
            'message' => sprintf(__('%s added to your cart.', 'assetaudit'), $item->getNameID(['forceid' => true])),
        ];
    }

    /**
     * Remove one row of the user's own cart.
     *
     * @throws AuditException
     */
    public static function remove(Audit $audit, int $cartitems_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        self::checkCanCount($audit);
        $cart = self::getCart($audit);
        if ($cart === null) {
            return;
        }
        // Scoped to the user's cart: another user's row id simply matches nothing.
        $DB->delete(Install::TABLE_CARTITEMS, [
            'id'                         => $cartitems_id,
            'plugin_assetaudit_carts_id' => (int) $cart['id'],
        ]);
    }

    /**
     * The user's cart for display: location and rows with their flags.
     *
     * @return array{locations_id: int, rows: array<int, array<string, mixed>>, max: int}
     */
    public static function getCartState(Audit $audit): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $cart  = self::getCart($audit);
        $rows  = [];
        if ($cart !== null) {
            foreach (
                $DB->request([
                    'FROM'  => Install::TABLE_CARTITEMS,
                    'WHERE' => ['plugin_assetaudit_carts_id' => (int) $cart['id']],
                    'ORDER' => 'id DESC',
                ]) as $row
            ) {
                $item = ItemLookup::get((string) $row['itemtype'], (int) $row['items_id']);
                $rows[] = [
                    'cartitems_id' => (int) $row['id'],
                    'method'       => (string) $row['method'],
                    'message'      => (string) ($row['message'] ?? ''),
                ] + ($item !== null
                    ? self::describeItem($audit, $item)
                    // No longer in scope (moved, deleted…): shown without any of its data.
                    : ['type' => '', 'itemtype' => (string) $row['itemtype'], 'items_id' => (int) $row['items_id'],
                        'name' => __('Item not found.', 'assetaudit'), 'serial' => '', 'otherserial' => '',
                        'flags' => [], 'missing' => true]);
            }
        }
        return [
            'locations_id' => $cart !== null ? (int) $cart['locations_id'] : 0,
            'rows'         => $rows,
            'max'          => Config::getInstance()->getMaxCartItems(),
        ];
    }

    /**
     * An item as the count screen shows it: identity plus flags (already counted, unexpected,
     * in transit).
     *
     * @return array<string, mixed>
     */
    public static function describeItem(Audit $audit, CommonDBTM $item): array
    {
        $line  = self::getLine((int) $audit->getID(), $item::class, (int) $item->getID());
        $flags = [];
        if ($line !== null && (int) $line['is_counted'] === 1) {
            $flags['counted'] = sprintf(
                __('Already counted in %s', 'assetaudit'),
                Dropdown::getDropdownName('glpi_locations', (int) $line['locations_id_counted'])
            );
        }
        if ($line === null || (int) $line['is_expected'] === 0) {
            $flags['unexpected'] = __('Not on the expected list', 'assetaudit');
        }
        $transit = TransitInfo::getReferences($item::class, [(int) $item->getID()]);
        if ($transit !== []) {
            $flags['in_transit'] = sprintf(__('In transit (shipment %s)', 'assetaudit'), reset($transit));
        }

        return [
            'type'        => $item::getTypeName(1),
            'itemtype'    => $item::class,
            'items_id'    => (int) $item->getID(),
            'name'        => trim((string) ($item->fields['name'] ?? '')) !== '' ? (string) $item->fields['name'] : '#' . $item->getID(),
            'serial'      => (string) ($item->fields['serial'] ?? ''),
            'otherserial' => (string) ($item->fields['otherserial'] ?? ''),
            'location'    => Dropdown::getDropdownName('glpi_locations', (int) ($item->fields['locations_id'] ?? 0)),
            'entity'      => Dropdown::getDropdownName('glpi_entities', (int) $item->fields['entities_id']),
            'flags'       => $flags,
            'missing'     => false,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function getLine(int $audits_id, string $itemtype, int $items_id): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'FROM'  => Install::TABLE_LINES,
            'WHERE' => [
                'plugin_assetaudit_audits_id' => $audits_id,
                'itemtype'                    => $itemtype,
                'items_id'                    => $items_id,
            ],
            'LIMIT' => 1,
        ])->current();
        return $row ?: null;
    }

    /* ------------------------------------------------------------------ */
    /* Submit                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Submit the user's cart (SPEC §7 "Submit"). Each item is written in its own transaction;
     * a failed item stays in the cart with its message, the others go through.
     *
     * @return array{counted: int, relocated: int, recounted: int, unchanged: int, warnings: int, failed: int}
     * @throws AuditException when nothing can be submitted at all
     */
    public static function submit(Audit $audit): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        self::checkCanCount($audit);
        $cart = self::requireCart($audit);
        $locations_id = (int) $cart['locations_id'];
        if (!isset(self::getLocationChoices($audit)[$locations_id])) {
            throw new AuditException(__('Choose a location from the list.', 'assetaudit'));
        }

        $summary = ['counted' => 0, 'relocated' => 0, 'recounted' => 0, 'unchanged' => 0, 'warnings' => 0, 'failed' => 0];
        $items   = iterator_to_array($DB->request([
            'FROM'  => Install::TABLE_CARTITEMS,
            'WHERE' => ['plugin_assetaudit_carts_id' => (int) $cart['id']],
            'ORDER' => 'id',
        ]), false);

        foreach ($items as $cart_item) {
            $DB->beginTransaction();
            try {
                $result = self::submitItem($audit, $cart_item, $locations_id);
                $DB->commit();
                $summary[$result['outcome']]++;
                if ($result['relocated']) {
                    $summary['relocated']++;
                }
                if ($result['warnings'] !== []) {
                    $summary['warnings']++;
                }
            } catch (AuditException $e) {
                $DB->rollBack();
                $summary['failed']++;
                self::setCartItemMessage((int) $cart_item['id'], $e->getMessage());
                if ($e->getCode() === self::STOP) {
                    break;
                }
            } catch (Throwable $e) {
                $DB->rollBack();
                $summary['failed']++;
                Toolbox::logInFile('assetaudit', sprintf(
                    "[submit audit %d] %s %d: %s\n",
                    (int) $audit->getID(),
                    $cart_item['itemtype'],
                    (int) $cart_item['items_id'],
                    $e->getMessage()
                ));
                self::setCartItemMessage((int) $cart_item['id'], __('This item could not be counted. The error was logged.', 'assetaudit'));
            }
        }

        return $summary;
    }

    /** AuditException code: stop the whole submit (the audit is no longer open). */
    private const STOP = 2;

    private static function setCartItemMessage(int $cartitems_id, string $message): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(Install::TABLE_CARTITEMS, ['message' => $message], ['id' => $cartitems_id]);
    }

    /**
     * One cart item, inside its transaction (SPEC §7 "Submit" steps 1–6).
     *
     * @param array<string, mixed> $cart_item
     * @return array{outcome: string, relocated: bool, warnings: string[]}
     * @throws AuditException
     */
    private static function submitItem(Audit $audit, array $cart_item, int $locations_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $audits_id = (int) $audit->getID();
        $now       = $_SESSION['glpi_currenttime'];
        $today     = date('Y-m-d', strtotime($now));

        // 1. Audit still open; holds the row lock until commit.
        if (!AuditManager::guardOpen($audits_id)) {
            throw new AuditException(__('This audit is not open.', 'assetaudit'), self::STOP);
        }

        // 2. Re-check the item: searchable type, in scope, not deleted, not a template.
        $item = ItemLookup::get((string) $cart_item['itemtype'], (int) $cart_item['items_id']);
        if ($item === null) {
            throw new AuditException(__('Item not found.', 'assetaudit'));
        }
        $itemtype = $item::class;
        $items_id = (int) $item->getID();

        $line = self::getLine($audits_id, $itemtype, $items_id);
        if ($line === null) {
            // An unexpected find (other type, other entity, or created after the snapshot).
            try {
                $DB->insert(Install::TABLE_LINES, [
                    'plugin_assetaudit_audits_id' => $audits_id,
                    'itemtype'                    => $itemtype,
                    'items_id'                    => $items_id,
                    'is_expected'                 => 0,
                    'source'                      => 'unexpected',
                    'snap_name'                   => $item->fields['name'] ?? null,
                    'snap_serial'                 => $item->fields['serial'] ?? null,
                    'snap_otherserial'            => $item->fields['otherserial'] ?? null,
                    'snap_users_id'               => (int) ($item->fields['users_id'] ?? 0),
                    'snap_contact'                => $item->fields['contact'] ?? null,
                    'snap_locations_id'           => (int) ($item->fields['locations_id'] ?? 0),
                    'snap_entities_id'            => (int) $item->fields['entities_id'],
                    'snap_states_id'              => (int) ($item->fields['states_id'] ?? 0),
                    'date_mod'                    => $now,
                ]);
            } catch (Throwable $e) {
                // Inserted meanwhile by another counter (UNIQUE audit + item): use theirs.
            }
            $line = self::getLine($audits_id, $itemtype, $items_id);
            if ($line === null) {
                throw new AuditException(__('This item could not be added to the audit.', 'assetaudit'));
            }
        }

        $was_counted = (int) $line['is_counted'] === 1;

        // Duplicate at the same location: nothing to do (SPEC §3 "Duplicate").
        if ($was_counted && (int) $line['locations_id_counted'] === $locations_id) {
            $DB->delete(Install::TABLE_CARTITEMS, ['id' => (int) $cart_item['id']]);
            return ['outcome' => 'unchanged', 'relocated' => false, 'warnings' => []];
        }

        $warnings = json_decode((string) ($line['warnings'] ?? '[]'), true);
        $warnings = is_array($warnings) ? $warnings : [];
        $new_warnings = [];

        // 3 + 4. Date of last physical inventory, on the Infocom (created when missing).
        $infocom     = new Infocom();
        $had_infocom = $infocom->getFromDBforDevice($itemtype, $items_id);
        $prev_date   = $had_infocom ? ($infocom->fields['inventory_date'] ?? null) : null;
        if ($had_infocom) {
            if ($prev_date !== $today) {
                $infocom->update([
                    'id'             => (int) $infocom->getID(),
                    'inventory_date' => $today,
                    '_no_message'    => true,
                ]);
            }
        } else {
            // A fresh object: getFromDBforDevice() left the other one filled with empty defaults.
            (new Infocom())->add([
                'itemtype'       => $itemtype,
                'items_id'       => $items_id,
                'inventory_date' => $today,
            ]);
        }
        $check = new Infocom();
        if (!$check->getFromDBforDevice($itemtype, $items_id) || ($check->fields['inventory_date'] ?? null) !== $today) {
            throw new AuditException(__('The date of last physical inventory could not be saved.', 'assetaudit'));
        }

        // 5. Location (SPEC §3: latest location wins; not for items in transit).
        $prev_location  = (int) ($item->fields['locations_id'] ?? 0);
        $lock_before    = self::hasLocationLock($itemtype, $items_id);
        $written_loc    = $line['written_locations_id'] !== null ? (int) $line['written_locations_id'] : null;
        $lock_created   = (int) $line['lock_created'] === 1;
        $relocated      = false;
        $transit        = TransitInfo::getReferences($itemtype, [$items_id]);
        $transit_ref    = $transit[$items_id] ?? null;

        if ($transit_ref !== null) {
            $new_warnings[] = self::WARNING_IN_TRANSIT;
        } elseif ($prev_location !== $locations_id) {
            if (!self::isLocationVisibleFrom($locations_id, (int) $item->fields['entities_id'])) {
                $new_warnings[] = self::WARNING_LOCATION_NOT_VISIBLE;
            } else {
                $item->update([
                    'id'           => $items_id,
                    'locations_id' => $locations_id,
                    '_no_message'  => true,
                ]);
                // update() returns true even when a hook vetoed it: re-read (SPEC F11).
                $reread = getItemForItemtype($itemtype);
                if (!$reread || !$reread->getFromDB($items_id) || (int) $reread->fields['locations_id'] !== $locations_id) {
                    $new_warnings[] = self::WARNING_LOCATION_VETOED;
                } else {
                    $written_loc = $locations_id;
                    $relocated   = true;
                    if (!$lock_before && self::hasLocationLock($itemtype, $items_id)) {
                        $lock_created = true;
                    }
                }
            }
        }

        // 6. The line: restore data on the first count only, then the count itself.
        $update = [
            'is_counted'             => 1,
            'date_counted'           => $now,
            'users_id_counter'       => (int) Session::getLoginUserID(),
            'locations_id_counted'   => $locations_id,
            'method'                 => (string) $cart_item['method'],
            'code'                   => $cart_item['code'],
            'in_transit'             => $transit_ref,
            'written_inventory_date' => $today,
            'written_locations_id'   => $written_loc,
            'lock_created'           => (int) $lock_created,
            'warnings'               => json_encode(array_values(array_unique(array_merge($warnings, $new_warnings)))),
            'date_mod'               => $now,
        ];
        if (!$was_counted) {
            $update += [
                'prev_inventory_date' => $prev_date,
                'had_infocom'         => (int) $had_infocom,
                'prev_locations_id'   => $prev_location,
                'lock_preexisted'     => (int) $lock_before,
            ];
        } else {
            $update['moved_count'] = (int) $line['moved_count'] + 1;
        }
        $DB->update(Install::TABLE_LINES, $update, ['id' => (int) $line['id']]);
        $DB->delete(Install::TABLE_CARTITEMS, ['id' => (int) $cart_item['id']]);

        EventLog::add($audits_id, EventLog::SUBMIT, [
            'location'  => $locations_id,
            'recount'   => $was_counted,
            'relocated' => $relocated,
            'warnings'  => $new_warnings,
            'method'    => (string) $cart_item['method'],
        ], $itemtype, $items_id);

        return [
            'outcome'   => $was_counted ? 'recounted' : 'counted',
            'relocated' => $relocated,
            'warnings'  => $new_warnings,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Undo                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * May the current user un-count this line? Own lines with Count, any line with Manage; the
     * line must be visible to them (SPEC §6, §3 Partial access).
     *
     * @param array<string, mixed> $line
     */
    public static function canUncountLine(array $line): bool
    {
        if ((int) $line['is_counted'] !== 1 || $line['date_restored'] !== null) {
            return false;
        }
        if (!AuditScope::covers((int) $line['snap_entities_id'])) {
            return false;
        }
        return Audit::canManage()
            || (Audit::canCount() && (int) $line['users_id_counter'] === (int) Session::getLoginUserID());
    }

    /**
     * Un-count one line (SPEC §7 "Un-count"): restore what the count wrote (§7.1), then reset
     * the line; an unexpected line is removed.
     *
     * @return string[] restore warnings
     * @throws AuditException
     */
    public static function uncount(Audit $audit, int $lines_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!$audit->canViewItem() || !(Audit::canCount() || Audit::canManage())) {
            throw new AuditException(__('You are not allowed to un-count lines of this audit.', 'assetaudit'));
        }
        if ($audit->fields['status'] !== Audit::STATUS_OPEN) {
            throw new AuditException(__('This audit is not open.', 'assetaudit'));
        }
        $audits_id = (int) $audit->getID();

        $DB->beginTransaction();
        try {
            if (!AuditManager::guardOpen($audits_id)) {
                throw new AuditException(__('This audit is not open.', 'assetaudit'));
            }
            // Read under the audit row lock: another counter can't change it meanwhile.
            $line = $DB->request([
                'FROM'  => Install::TABLE_LINES,
                'WHERE' => ['id' => $lines_id, 'plugin_assetaudit_audits_id' => $audits_id],
                'LIMIT' => 1,
            ])->current();
            // Not found, not visible or not allowed all look the same.
            if (!$line || !self::canUncountLine($line)) {
                throw new AuditException(__('This line can not be un-counted.', 'assetaudit'));
            }

            $warnings = self::restoreLine($line);

            if ((int) $line['is_expected'] === 0) {
                $DB->delete(Install::TABLE_LINES, ['id' => $lines_id]);
            } else {
                $DB->update(Install::TABLE_LINES, self::getResetFields(), ['id' => $lines_id]);
            }

            EventLog::add($audits_id, EventLog::UNCOUNT, [
                'counter'  => (int) $line['users_id_counter'],
                'warnings' => $warnings,
            ], (string) $line['itemtype'], (int) $line['items_id']);
            if ($warnings !== []) {
                EventLog::add($audits_id, EventLog::RESTORE_SKIPPED, ['warnings' => $warnings], (string) $line['itemtype'], (int) $line['items_id']);
            }

            $DB->commit();
        } catch (AuditException $e) {
            $DB->rollBack();
            throw $e;
        } catch (Throwable $e) {
            $DB->rollBack();
            Toolbox::logInFile('assetaudit', sprintf("[uncount audit %d line %d] %s\n", $audits_id, $lines_id, $e->getMessage()));
            throw new AuditException(__('The line could not be un-counted. The error was logged.', 'assetaudit'));
        }

        return $warnings;
    }

    /**
     * Line columns of a counted line set back to "not counted".
     *
     * @return array<string, mixed>
     */
    private static function getResetFields(): array
    {
        return [
            'is_counted'             => 0,
            'date_counted'           => null,
            'users_id_counter'       => 0,
            'locations_id_counted'   => 0,
            'method'                 => null,
            'code'                   => null,
            'in_transit'             => null,
            'moved_count'            => 0,
            'prev_inventory_date'    => null,
            'had_infocom'            => 0,
            'prev_locations_id'      => 0,
            'lock_preexisted'        => 0,
            'written_inventory_date' => null,
            'written_locations_id'   => null,
            'lock_created'           => 0,
            'warnings'               => null,
            'date_mod'               => $_SESSION['glpi_currenttime'],
        ];
    }

    /**
     * Put back what the count wrote on the item (SPEC §7.1), only where the value is still the
     * one the audit wrote; anything changed since is left as is and reported.
     *
     * - Date: back to the previous inventory date (empty if there was none); the Infocom record
     *   itself is kept, even when the audit created it.
     * - Location: back to the previous location, then the location lock is removed if the audit
     *   created it.
     *
     * @param array<string, mixed> $line
     * @return string[] warnings
     */
    public static function restoreLine(array $line): array
    {
        $itemtype = (string) $line['itemtype'];
        $items_id = (int) $line['items_id'];
        $warnings = [];

        $item = is_a($itemtype, CommonDBTM::class, true) ? getItemForItemtype($itemtype) : null;
        if (!$item || !$item->getFromDB($items_id)) {
            return [self::RESTORE_SKIPPED_ITEM];
        }

        // Date of last physical inventory.
        $written_date = $line['written_inventory_date'];
        if ($written_date !== null) {
            $prev_date = $line['prev_inventory_date'];
            $infocom   = new Infocom();
            if (!$infocom->getFromDBforDevice($itemtype, $items_id) || ($infocom->fields['inventory_date'] ?? null) !== $written_date) {
                $warnings[] = self::RESTORE_SKIPPED_DATE;
            } elseif ($prev_date !== $written_date) {
                $infocom->update([
                    'id'             => (int) $infocom->getID(),
                    'inventory_date' => $prev_date,
                    '_no_message'    => true,
                ]);
                $check = new Infocom();
                if (!$check->getFromDBforDevice($itemtype, $items_id) || ($check->fields['inventory_date'] ?? null) !== $prev_date) {
                    $warnings[] = self::RESTORE_SKIPPED_DATE;
                }
            }
        }

        // Location, then the lock the audit created.
        if ($line['written_locations_id'] !== null) {
            $written_loc = (int) $line['written_locations_id'];
            $prev_loc    = (int) $line['prev_locations_id'];
            if ((int) ($item->fields['locations_id'] ?? 0) !== $written_loc) {
                $warnings[] = self::RESTORE_SKIPPED_LOCATION;
            } else {
                if ($prev_loc !== $written_loc) {
                    $item->update([
                        'id'           => $items_id,
                        'locations_id' => $prev_loc,
                        '_no_message'  => true,
                    ]);
                }
                // update() returns true even when a hook vetoed it: re-read (SPEC F11).
                $reread = getItemForItemtype($itemtype);
                if (!$reread || !$reread->getFromDB($items_id) || (int) ($reread->fields['locations_id'] ?? 0) !== $prev_loc) {
                    $warnings[] = self::RESTORE_SKIPPED_LOCATION;
                } elseif ((int) $line['lock_created'] === 1 && (int) $line['lock_preexisted'] === 0) {
                    // The restore itself is a manual edit and re-locks the field: remove our lock.
                    (new Lockedfield())->deleteByCriteria([
                        'itemtype'  => $itemtype,
                        'items_id'  => $items_id,
                        'field'     => 'locations_id',
                        'is_global' => 0,
                    ], true);
                }
            }
        }

        return $warnings;
    }

    private static function hasLocationLock(string $itemtype, int $items_id): bool
    {
        return countElementsInTable(Lockedfield::getTable(), [
            'itemtype'  => $itemtype,
            'items_id'  => $items_id,
            'field'     => 'locations_id',
            'is_global' => 0,
        ]) > 0;
    }

    /**
     * @return array<string, string>
     */
    public static function getWarningLabels(): array
    {
        return [
            self::WARNING_IN_TRANSIT           => __('In transit: location not changed, receive it in transitmanager', 'assetaudit'),
            self::WARNING_LOCATION_VETOED      => __('Location change refused by GLPI', 'assetaudit'),
            self::WARNING_LOCATION_NOT_VISIBLE => __("Location not available in the item's entity: not changed", 'assetaudit'),
            self::RESTORE_SKIPPED_DATE         => __('Inventory date changed since the count: not restored', 'assetaudit'),
            self::RESTORE_SKIPPED_LOCATION     => __('Location changed since the count (or change refused): not restored', 'assetaudit'),
            self::RESTORE_SKIPPED_ITEM         => __('Item no longer exists: nothing restored', 'assetaudit'),
        ];
    }
}
