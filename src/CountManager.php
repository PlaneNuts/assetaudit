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
    /** Cart and cart item location 0: keep each item's current location (SPEC §16). */
    public const KEEP_LOCATION = 0;

    public const METHOD_SCAN   = 'scan';
    public const METHOD_MANUAL = 'manual';

    public const WARNING_IN_TRANSIT           = 'in_transit';
    public const WARNING_LOCATION_VETOED      = 'location_vetoed';
    public const WARNING_LOCATION_NOT_VISIBLE = 'location_not_visible';

    /** Restore warnings (SPEC §7.1): a value was left as is because it changed since the count. */
    public const RESTORE_SKIPPED_DATE     = 'restore_skipped_date';
    public const RESTORE_SKIPPED_LOCATION = 'restore_skipped_location';
    public const RESTORE_SKIPPED_ITEM     = 'restore_skipped_item';
    public const RESTORE_SKIPPED_SCOPE    = 'restore_skipped_scope';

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
        return array_map(static fn(array $location) => $location['name'], self::getLocationOptions($audit));
    }

    /**
     * The same locations with their Code (SPEC §16: a scanned shelf label filters the dropdown).
     *
     * @return array<int, array{name: string, code: string}> locations_id => complete name, code
     */
    public static function getLocationOptions(Audit $audit): array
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
                'SELECT' => ['id', 'completename', 'code'],
                'FROM'   => Location::getTable(),
                'WHERE'  => ['OR' => $or],
                'ORDER'  => 'completename',
            ]) as $row
        ) {
            $choices[(int) $row['id']] = [
                'name' => (string) $row['completename'],
                'code' => trim((string) ($row['code'] ?? '')),
            ];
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
     * Run a small write under the open-audit guard (row lock + status check), so it can't slip in
     * after a complete or cancel claimed the audit.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     * @throws AuditException
     */
    private static function whileOpen(Audit $audit, callable $write): mixed
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->beginTransaction();
        try {
            if (!AuditManager::guardOpen((int) $audit->getID())) {
                throw new AuditException(__('This audit is not open.', 'assetaudit'));
            }
            $result = $write();
            $DB->commit();
            return $result;
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
    }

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
     * Choose where the user is counting, for the items they scan next; 0 = keep each item's
     * current location (SPEC §16). Creates the cart on first use.
     *
     * @throws AuditException
     */
    public static function setLocation(Audit $audit, int $locations_id): void
    {
        self::checkCanCount($audit);
        if ($locations_id !== self::KEEP_LOCATION && !isset(self::getLocationChoices($audit)[$locations_id])) {
            throw new AuditException(__('Choose a location from the list.', 'assetaudit'));
        }

        self::whileOpen($audit, static fn() => self::writeLocation($audit, $locations_id));
    }

    private static function writeLocation(Audit $audit, int $locations_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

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
     * The user's cart, created (keeping locations) on the first scan when no location was chosen.
     *
     * @return array<string, mixed>
     * @throws AuditException
     */
    private static function requireCart(Audit $audit): array
    {
        $cart = self::getCart($audit);
        if ($cart === null) {
            self::whileOpen($audit, static function () use ($audit): void {
                if (self::getCart($audit) === null) {
                    self::writeLocation($audit, self::KEEP_LOCATION);
                }
            });
            $cart = self::getCart($audit);
        }
        if ($cart === null) {
            throw new AuditException(__('This item could not be added to the audit.', 'assetaudit'));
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
            self::whileOpen($audit, static fn() => $DB->insert(Install::TABLE_UNKNOWNCODES, [
                'plugin_assetaudit_audits_id' => (int) $audit->getID(),
                'code'                        => $code,
                'locations_id'                => (int) $cart['locations_id'],
                'users_id'                    => (int) Session::getLoginUserID(),
                'date_creation'               => $_SESSION['glpi_currenttime'],
            ]));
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
        $code   = mb_substr(trim($code), 0, ItemLookup::MAX_CODE_LENGTH);
        $method = $method === self::METHOD_MANUAL ? self::METHOD_MANUAL : self::METHOD_SCAN;
        // A pick after several matches is a scan only if the code really matches this item;
        // otherwise it is recorded as a manual add (the Manual mark must be reliable).
        if ($method === self::METHOD_SCAN) {
            $matched = false;
            foreach ($code === '' ? [] : ItemLookup::find($code) as $match) {
                if ($match::class === $item::class && (int) $match->getID() === (int) $item->getID()) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $method = self::METHOD_MANUAL;
            }
        }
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

        $carts_id     = (int) $cart['id'];
        $locations_id = (int) $cart['locations_id'];
        $name         = $item->getNameID(['forceid' => true]);
        $existing     = $DB->request([
            'SELECT' => ['id', 'locations_id'],
            'FROM'   => Install::TABLE_CARTITEMS,
            'WHERE'  => [
                'plugin_assetaudit_carts_id' => $carts_id,
                'itemtype'                   => $item::class,
                'items_id'                   => (int) $item->getID(),
            ],
            'LIMIT'  => 1,
        ])->current();
        if ($existing) {
            if ((int) $existing['locations_id'] === $locations_id) {
                return [
                    'status'  => 'notice',
                    'message' => sprintf(__('%s is already in your cart.', 'assetaudit'), $name),
                ];
            }
            // Scanned again at another shelf: the latest scan wins (SPEC §16).
            self::whileOpen($audit, static fn() => $DB->update(
                Install::TABLE_CARTITEMS,
                ['locations_id' => $locations_id, 'message' => null],
                ['id' => (int) $existing['id']]
            ));
            return [
                'status'  => 'added',
                'message' => $locations_id === self::KEEP_LOCATION
                    ? sprintf(__('%s will keep its current location.', 'assetaudit'), $name)
                    : sprintf(
                        __('%1$s moved to %2$s in your cart.', 'assetaudit'),
                        $name,
                        Dropdown::getDropdownName('glpi_locations', $locations_id)
                    ),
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
            self::whileOpen($audit, static fn() => $DB->insert(Install::TABLE_CARTITEMS, [
                'plugin_assetaudit_carts_id' => $carts_id,
                'itemtype'                   => $item::class,
                'items_id'                   => (int) $item->getID(),
                'code'                       => $code,
                'method'                     => $method,
                'locations_id'               => $locations_id,
                'date_creation'              => $_SESSION['glpi_currenttime'],
            ]));
        } catch (AuditException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Same item scanned twice at once (UNIQUE cart + item): one row is enough.
            return [
                'status'  => 'notice',
                'message' => sprintf(__('%s is already in your cart.', 'assetaudit'), $name),
            ];
        }

        return [
            'status'  => 'added',
            'message' => sprintf(__('%s added to your cart.', 'assetaudit'), $name),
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
     * The user's cart for display: location and rows with their flags. Every scan answer carries
     * it, so it is built with a few queries per item type, not per row.
     *
     * @return array{locations_id: int, rows: array<int, array<string, mixed>>, max: int}
     */
    public static function getCartState(Audit $audit): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $cart = self::getCart($audit);
        $rows = [];
        if ($cart !== null) {
            $cart_items = iterator_to_array($DB->request([
                'FROM'  => Install::TABLE_CARTITEMS,
                'WHERE' => ['plugin_assetaudit_carts_id' => (int) $cart['id']],
                'ORDER' => 'id DESC',
            ]), false);

            $by_type = [];
            foreach ($cart_items as $row) {
                $by_type[(string) $row['itemtype']][] = (int) $row['items_id'];
            }
            $items = [];
            $lines = [];
            $transit = [];
            $choices = self::getLocationChoices($audit);
            $visible = array_keys($choices);
            foreach ($by_type as $itemtype => $ids) {
                $items[$itemtype]   = ItemLookup::getRows($itemtype, $ids);
                $lines[$itemtype]   = self::getLines((int) $audit->getID(), $itemtype, array_keys($items[$itemtype]));
                $transit[$itemtype] = TransitInfo::getReferences($itemtype, array_keys($items[$itemtype]));
            }

            foreach ($cart_items as $row) {
                $itemtype = (string) $row['itemtype'];
                $items_id = (int) $row['items_id'];
                $fields   = $items[$itemtype][$items_id] ?? null;
                $target = (int) ($row['locations_id'] ?? 0);
                $rows[] = [
                    'cartitems_id' => (int) $row['id'],
                    'method'       => (string) $row['method'],
                    'message'      => (string) ($row['message'] ?? ''),
                    'target'       => $target === self::KEEP_LOCATION
                        ? __('Keep current location', 'assetaudit')
                        : ($choices[$target] ?? __('A location of another entity', 'assetaudit')),
                    'keep'         => $target === self::KEEP_LOCATION,
                ] + ($fields !== null
                    ? self::describeFields($itemtype, $fields, $lines[$itemtype][$items_id] ?? null, $transit[$itemtype][$items_id] ?? null, $visible)
                    // No longer in scope (moved, deleted…): shown without any of its data.
                    : ['type' => '', 'itemtype' => $itemtype, 'items_id' => $items_id,
                        'name' => __('Item not found.', 'assetaudit'), 'serial' => '', 'otherserial' => '',
                        'location' => '', 'entity' => '', 'flags' => [], 'missing' => true]);
            }
        }
        return [
            'locations_id' => $cart !== null ? (int) $cart['locations_id'] : 0,
            'rows'         => $rows,
            'max'          => Config::getInstance()->getMaxCartItems(),
        ];
    }

    /**
     * An item as the count screen shows it (scan choices, search results).
     *
     * @return array<string, mixed>
     */
    public static function describeItem(Audit $audit, CommonDBTM $item): array
    {
        $items_id = (int) $item->getID();
        $transit  = TransitInfo::getReferences($item::class, [$items_id]);
        return self::describeFields(
            $item::class,
            $item->fields,
            self::getLine((int) $audit->getID(), $item::class, $items_id),
            $transit[$items_id] ?? null,
            array_keys(self::getLocationChoices($audit))
        );
    }

    /**
     * Identity plus flags (already counted, unexpected, in transit).
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed>|null $line
     * @param int[] $visible_locations locations whose name the user may see
     * @return array<string, mixed>
     */
    private static function describeFields(string $itemtype, array $fields, ?array $line, ?string $transit_ref, array $visible_locations): array
    {
        $flags = [];
        if ($line !== null && (int) $line['is_counted'] === 1) {
            $counted_in = (int) $line['locations_id_counted'];
            $flags['counted'] = in_array($counted_in, $visible_locations, true)
                ? sprintf(__('Already counted in %s', 'assetaudit'), Dropdown::getDropdownName('glpi_locations', $counted_in))
                : __('Already counted in another entity', 'assetaudit');
        }
        if ($line === null || (int) $line['is_expected'] === 0) {
            $flags['unexpected'] = __('Not on the expected list', 'assetaudit');
        }
        if ($transit_ref !== null) {
            $flags['in_transit'] = sprintf(__('In transit (shipment %s)', 'assetaudit'), $transit_ref);
        }

        $items_id = (int) $fields['id'];
        return [
            'type'        => $itemtype::getTypeName(1),
            'itemtype'    => $itemtype,
            'items_id'    => $items_id,
            'name'        => trim((string) ($fields['name'] ?? '')) !== '' ? (string) $fields['name'] : '#' . $items_id,
            'serial'      => (string) ($fields['serial'] ?? ''),
            'otherserial' => (string) ($fields['otherserial'] ?? ''),
            'location'    => (int) ($fields['locations_id'] ?? 0) > 0
                ? Dropdown::getDropdownName('glpi_locations', (int) $fields['locations_id'])
                : '',
            'entity'      => Dropdown::getDropdownName('glpi_entities', (int) $fields['entities_id']),
            'flags'       => $flags,
            'missing'     => false,
        ];
    }

    /**
     * Lines of several items of one type, keyed by items_id.
     *
     * @param int[] $ids
     * @return array<int, array<string, mixed>>
     */
    private static function getLines(int $audits_id, string $itemtype, array $ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $lines = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (
                $DB->request([
                    'FROM'  => Install::TABLE_LINES,
                    'WHERE' => [
                        'plugin_assetaudit_audits_id' => $audits_id,
                        'itemtype'                    => $itemtype,
                        'items_id'                    => $chunk,
                    ],
                ]) as $row
            ) {
                $lines[(int) $row['items_id']] = $row;
            }
        }
        return $lines;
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
        $cart = self::getCart($audit);
        if ($cart === null) {
            throw new AuditException(__('Your cart is empty. Scan items to add them.', 'assetaudit'));
        }
        $choices = self::getLocationChoices($audit);

        $summary = ['counted' => 0, 'relocated' => 0, 'recounted' => 0, 'unchanged' => 0, 'warnings' => 0, 'failed' => 0];
        $items   = iterator_to_array($DB->request([
            'FROM'  => Install::TABLE_CARTITEMS,
            'WHERE' => ['plugin_assetaudit_carts_id' => (int) $cart['id']],
            'ORDER' => 'id',
        ]), false);

        foreach ($items as $cart_item) {
            $DB->beginTransaction();
            try {
                // Each item goes to the location active when it was scanned (SPEC §16).
                $locations_id = (int) ($cart_item['locations_id'] ?? 0);
                if ($locations_id !== self::KEEP_LOCATION && !isset($choices[$locations_id])) {
                    throw new AuditException(__('This location is no longer available. Choose a location and scan the item again.', 'assetaudit'));
                }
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

        // Duplicate at the same location, or without a location: nothing to do (SPEC §3
        // "Duplicate", §16: a recount that keeps the location never moves the item back).
        if ($was_counted && ($locations_id === self::KEEP_LOCATION || (int) $line['locations_id_counted'] === $locations_id)) {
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

        if ($locations_id === self::KEEP_LOCATION) {
            // Counted without a location (SPEC §16): the location is not touched.
        } elseif ($transit_ref !== null) {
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
            'locations_id_counted'   => $locations_id === self::KEEP_LOCATION ? $prev_location : $locations_id,
            'location_kept'          => (int) ($locations_id === self::KEEP_LOCATION),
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
            // Someone changed a value between the counts: undo must go back to THEIR value, not
            // to the one before the first count (the audit never wrote theirs).
            if ($prev_date !== $line['written_inventory_date']) {
                $update['prev_inventory_date'] = $prev_date;
                $update['had_infocom']         = (int) $had_infocom;
            }
            $ours = $line['written_locations_id'] !== null ? (int) $line['written_locations_id'] : (int) $line['prev_locations_id'];
            if ($relocated && $prev_location !== $ours) {
                $update['prev_locations_id'] = $prev_location;
                // Their edit owns the lock from now on.
                $update['lock_preexisted'] = (int) $lock_before;
                $update['lock_created']    = (int) (!$lock_before && self::hasLocationLock($itemtype, $items_id));
            }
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
            'location_kept'          => 0,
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
        // Every write re-validates scope: an item now in an entity the user does not cover (moved
        // since, or an unexpected find from someone else's entity) is left as it is.
        if (!AuditScope::covers((int) $item->fields['entities_id'])) {
            return [self::RESTORE_SKIPPED_SCOPE];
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
            self::RESTORE_SKIPPED_SCOPE        => __('Item is in an entity you do not work in: nothing restored', 'assetaudit'),
        ];
    }
}
