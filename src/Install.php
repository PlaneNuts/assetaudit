<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use DBConnection;
use Migration;
use Profile as GlpiProfile;
use ProfileRight;

/**
 * Install / upgrade / uninstall logic (SPEC.md §5, §6).
 *
 * - Tables are created when missing; every later schema change goes through
 *   Migration::addField()/addKey() in upgradeTables(), never raw ALTER, and is also put in the
 *   CREATE so fresh installs and upgrades match.
 * - Rights are added only where missing: existing grants survive a reinstall or upgrade.
 * - Install is idempotent: running it twice changes nothing.
 */
final class Install
{
    public const TABLE_AUDITS        = 'glpi_plugin_assetaudit_audits';
    public const TABLE_ENTITIES      = 'glpi_plugin_assetaudit_audits_entities';
    public const TABLE_ITEMTYPES     = 'glpi_plugin_assetaudit_audits_itemtypes';
    public const TABLE_TYPES         = 'glpi_plugin_assetaudit_audits_types';
    public const TABLE_ACTIVESCOPES  = 'glpi_plugin_assetaudit_activescopes';
    public const TABLE_LINES         = 'glpi_plugin_assetaudit_lines';
    public const TABLE_CARTS         = 'glpi_plugin_assetaudit_carts';
    public const TABLE_CARTITEMS     = 'glpi_plugin_assetaudit_cartitems';
    public const TABLE_UNKNOWNCODES  = 'glpi_plugin_assetaudit_unknowncodes';
    public const TABLE_EVENTS        = 'glpi_plugin_assetaudit_events';
    public const TABLE_CONFIGS       = 'glpi_plugin_assetaudit_configs';

    /** @return string[] */
    public static function getTables(): array
    {
        return [
            self::TABLE_AUDITS,
            self::TABLE_ENTITIES,
            self::TABLE_ITEMTYPES,
            self::TABLE_TYPES,
            self::TABLE_ACTIVESCOPES,
            self::TABLE_LINES,
            self::TABLE_CARTS,
            self::TABLE_CARTITEMS,
            self::TABLE_UNKNOWNCODES,
            self::TABLE_EVENTS,
            self::TABLE_CONFIGS,
        ];
    }

    public static function install(Migration $migration): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        // 1.2.0: cart items get their own location; fill it once, from their cart.
        $fill_cart_locations = $DB->tableExists(self::TABLE_CARTITEMS)
            && !$DB->fieldExists(self::TABLE_CARTITEMS, 'locations_id');

        self::createTables($migration);
        self::upgradeTables($migration);
        $migration->executeMigration();

        if ($fill_cart_locations) {
            foreach ($DB->request(['SELECT' => ['id', 'locations_id'], 'FROM' => self::TABLE_CARTS]) as $cart) {
                $DB->update(
                    self::TABLE_CARTITEMS,
                    ['locations_id' => (int) $cart['locations_id']],
                    ['plugin_assetaudit_carts_id' => (int) $cart['id']]
                );
            }
        }

        self::createDefaultConfig();
        if (self::installRights()) {
            self::grantAllToAdministrators();
        }

        // 0.4.0: automatic action releasing stuck status changes (idempotent).
        ClaimTask::register();

        return true;
    }

    public static function uninstall(Migration $migration): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach (self::getTables() as $table) {
            $migration->dropTable($table);
        }

        foreach (Profile::getAllRights() as $right) {
            ProfileRight::deleteProfileRights([$right['field']]);
        }

        // History rows of the plugin's own itemtypes would otherwise be orphaned.
        $DB->delete('glpi_logs', ['itemtype' => [Audit::class, Config::class]]);

        // GLPI also does this after uninstall; explicit so nothing is left if it changes.
        \CronTask::unregister('assetaudit');

        $migration->executeMigration();
        return true;
    }

    private static function createTables(Migration $migration): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign      = DBConnection::getDefaultPrimaryKeySignOption();
        $options   = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";

        $tables = [];

        // One audit. status: open | busy (atomic claim, previous status in claim_status) |
        // completed | cancelled (SPEC §7).
        $tables[self::TABLE_AUDITS] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `entities_id` int unsigned NOT NULL DEFAULT '0',
            `include_subentities` tinyint NOT NULL DEFAULT '1',
            `status` varchar(32) NOT NULL DEFAULT 'open',
            `revision` int unsigned NOT NULL DEFAULT '0',
            `claim_status` varchar(32) DEFAULT NULL,
            `date_claim` timestamp NULL DEFAULT NULL,
            `users_id` int unsigned NOT NULL DEFAULT '0',
            `date_snapshot` timestamp NULL DEFAULT NULL,
            `date_completed` timestamp NULL DEFAULT NULL,
            `users_id_completed` int unsigned NOT NULL DEFAULT '0',
            `date_cancelled` timestamp NULL DEFAULT NULL,
            `users_id_cancelled` int unsigned NOT NULL DEFAULT '0',
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `name` (`name`),
            KEY `entities_id` (`entities_id`),
            KEY `status` (`status`),
            KEY `users_id` (`users_id`),
            KEY `users_id_completed` (`users_id_completed`),
            KEY `users_id_cancelled` (`users_id_cancelled`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`)";

        // Entities covered by an audit, frozen at start (SPEC §4).
        $tables[self::TABLE_ENTITIES] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_assetaudit_audits_id` int unsigned NOT NULL DEFAULT '0',
            `entities_id` int unsigned NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_assetaudit_audits_id`, `entities_id`),
            KEY `entities_id` (`entities_id`)";

        $tables[self::TABLE_ITEMTYPES] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_assetaudit_audits_id` int unsigned NOT NULL DEFAULT '0',
            `itemtype` varchar(255) NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_assetaudit_audits_id`, `itemtype`),
            KEY `itemtype` (`itemtype`)";

        // 1.1.0: types picked per item type (SPEC §15). No row for an item type = all its types;
        // types_id 0 = items with no type.
        $tables[self::TABLE_TYPES] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_assetaudit_audits_id` int unsigned NOT NULL DEFAULT '0',
            `itemtype` varchar(255) NOT NULL,
            `types_id` int unsigned NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_assetaudit_audits_id`, `itemtype`, `types_id`)";

        // Open audits' (entity, itemtype, type) rows; types_id -1 = all types. Overlap is checked
        // under the configs.scope_revision row lock (SPEC §15); the UNIQUE key is a backstop.
        $tables[self::TABLE_ACTIVESCOPES] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `entities_id` int unsigned NOT NULL DEFAULT '0',
            `itemtype` varchar(255) NOT NULL,
            `types_id` int NOT NULL DEFAULT '-1',
            `plugin_assetaudit_audits_id` int unsigned NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity_types` (`entities_id`, `itemtype`, `types_id`),
            KEY `plugin_assetaudit_audits_id` (`plugin_assetaudit_audits_id`)";

        // One row per item of an audit, expected or counted. UNIQUE(audit, item) = counted once.
        $tables[self::TABLE_LINES] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_assetaudit_audits_id` int unsigned NOT NULL DEFAULT '0',
            `itemtype` varchar(255) NOT NULL,
            `items_id` int unsigned NOT NULL DEFAULT '0',
            `is_expected` tinyint NOT NULL DEFAULT '1',
            `source` varchar(32) NOT NULL DEFAULT 'snapshot',
            `snap_name` varchar(255) DEFAULT NULL,
            `snap_serial` varchar(255) DEFAULT NULL,
            `snap_otherserial` varchar(255) DEFAULT NULL,
            `snap_users_id` int unsigned NOT NULL DEFAULT '0',
            `snap_contact` varchar(255) DEFAULT NULL,
            `snap_locations_id` int unsigned NOT NULL DEFAULT '0',
            `snap_entities_id` int unsigned NOT NULL DEFAULT '0',
            `snap_states_id` int unsigned NOT NULL DEFAULT '0',
            `is_counted` tinyint NOT NULL DEFAULT '0',
            `date_counted` timestamp NULL DEFAULT NULL,
            `users_id_counter` int unsigned NOT NULL DEFAULT '0',
            `locations_id_counted` int unsigned NOT NULL DEFAULT '0',
            `location_kept` tinyint NOT NULL DEFAULT '0',
            `method` varchar(32) DEFAULT NULL,
            `code` varchar(255) DEFAULT NULL,
            `in_transit` varchar(255) DEFAULT NULL,
            `moved_count` int NOT NULL DEFAULT '0',
            `prev_inventory_date` date DEFAULT NULL,
            `had_infocom` tinyint NOT NULL DEFAULT '0',
            `prev_locations_id` int unsigned NOT NULL DEFAULT '0',
            `lock_preexisted` tinyint NOT NULL DEFAULT '0',
            `written_inventory_date` date DEFAULT NULL,
            `written_locations_id` int unsigned DEFAULT NULL,
            `lock_created` tinyint NOT NULL DEFAULT '0',
            `warnings` text,
            `date_restored` timestamp NULL DEFAULT NULL,
            `result` varchar(32) DEFAULT NULL,
            `result_detail` varchar(255) DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_assetaudit_audits_id`, `itemtype`, `items_id`),
            KEY `progress` (`plugin_assetaudit_audits_id`, `is_expected`, `is_counted`),
            KEY `result` (`plugin_assetaudit_audits_id`, `result`),
            KEY `item` (`itemtype`, `items_id`),
            KEY `snap_users_id` (`snap_users_id`),
            KEY `snap_locations_id` (`snap_locations_id`),
            KEY `snap_entities_id` (`snap_entities_id`),
            KEY `snap_states_id` (`snap_states_id`),
            KEY `users_id_counter` (`users_id_counter`),
            KEY `locations_id_counted` (`locations_id_counted`),
            KEY `prev_locations_id` (`prev_locations_id`),
            KEY `written_locations_id` (`written_locations_id`),
            KEY `date_mod` (`date_mod`)";

        // Server-side carts: one per user and audit (SPEC §3 Counters).
        $tables[self::TABLE_CARTS] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_assetaudit_audits_id` int unsigned NOT NULL DEFAULT '0',
            `users_id` int unsigned NOT NULL DEFAULT '0',
            `locations_id` int unsigned NOT NULL DEFAULT '0',
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_assetaudit_audits_id`, `users_id`),
            KEY `users_id` (`users_id`),
            KEY `locations_id` (`locations_id`)";

        // UNIQUE(cart, item) collapses a double scan inside one cart.
        $tables[self::TABLE_CARTITEMS] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_assetaudit_carts_id` int unsigned NOT NULL DEFAULT '0',
            `itemtype` varchar(255) NOT NULL,
            `items_id` int unsigned NOT NULL DEFAULT '0',
            `code` varchar(255) DEFAULT NULL,
            `method` varchar(32) NOT NULL DEFAULT 'scan',
            `locations_id` int unsigned NOT NULL DEFAULT '0',
            `message` text,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_assetaudit_carts_id`, `itemtype`, `items_id`),
            KEY `item` (`itemtype`, `items_id`),
            KEY `locations_id` (`locations_id`)";

        $tables[self::TABLE_UNKNOWNCODES] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_assetaudit_audits_id` int unsigned NOT NULL DEFAULT '0',
            `code` varchar(255) NOT NULL DEFAULT '',
            `locations_id` int unsigned NOT NULL DEFAULT '0',
            `users_id` int unsigned NOT NULL DEFAULT '0',
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `plugin_assetaudit_audits_id` (`plugin_assetaudit_audits_id`),
            KEY `locations_id` (`locations_id`),
            KEY `users_id` (`users_id`)";

        // Audit trail of line-level actions (SPEC §5).
        $tables[self::TABLE_EVENTS] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_assetaudit_audits_id` int unsigned NOT NULL DEFAULT '0',
            `users_id` int unsigned NOT NULL DEFAULT '0',
            `date` timestamp NULL DEFAULT NULL,
            `action` varchar(32) NOT NULL DEFAULT '',
            `itemtype` varchar(255) DEFAULT NULL,
            `items_id` int unsigned NOT NULL DEFAULT '0',
            `details` text,
            PRIMARY KEY (`id`),
            KEY `plugin_assetaudit_audits_id` (`plugin_assetaudit_audits_id`),
            KEY `users_id` (`users_id`),
            KEY `item` (`itemtype`, `items_id`),
            KEY `date` (`date`)";

        $tables[self::TABLE_CONFIGS] = "
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `itemtypes` text,
            `lookup_fields` text,
            `use_fields_lookup` tinyint NOT NULL DEFAULT '1',
            `fields_container` varchar(64) NOT NULL DEFAULT 'legacyinventoryids',
            `fields_field` varchar(64) NOT NULL DEFAULT 'legacyidfield',
            `excluded_states` text,
            `max_cart_items` int NOT NULL DEFAULT '500',
            `scope_revision` int unsigned NOT NULL DEFAULT '0',
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`)";

        foreach ($tables as $table => $columns) {
            if (!$DB->tableExists($table)) {
                $migration->displayMessage(sprintf('Creating table %s', $table));
                $DB->doQuery("CREATE TABLE `{$table}` ({$columns}\n) {$options}");
            }
        }
    }

    /**
     * Schema changes between plugin versions, as idempotent Migration calls
     * (Migration::addField/addKey skip existing fields and keys).
     */
    private static function upgradeTables(Migration $migration): void
    {
        // 0.3.0: audit row guard that always changes (an UPDATE to an unchanged value reports
        // 0 affected rows), and the last submit error of a cart item.
        $migration->addField(self::TABLE_AUDITS, 'revision', 'int unsigned NOT NULL DEFAULT 0', ['after' => 'status']);
        $migration->addField(self::TABLE_CARTITEMS, 'message', 'text', ['after' => 'method']);

        // 0.4.0: when a cancel restored a counted line's values (lines are kept as the record).
        $migration->addField(self::TABLE_LINES, 'date_restored', 'timestamp', ['after' => 'warnings']);

        // 0.5.0: result of each line, frozen when the audit is completed or cancelled.
        $migration->addField(self::TABLE_LINES, 'result', 'varchar(32) DEFAULT NULL', ['after' => 'date_restored']);
        $migration->addField(self::TABLE_LINES, 'result_detail', 'varchar(255) DEFAULT NULL', ['after' => 'result']);
        $migration->addKey(self::TABLE_LINES, ['plugin_assetaudit_audits_id', 'result'], 'result');

        // 1.1.0: type filter (SPEC §15). Existing scopes become "all types" (-1). The UNIQUE key
        // gets a new name so that a rerun neither drops it again nor skips re-adding it.
        $migration->addField(self::TABLE_ACTIVESCOPES, 'types_id', "int NOT NULL DEFAULT '-1'", ['after' => 'itemtype']);
        $migration->addKey(self::TABLE_ACTIVESCOPES, ['entities_id', 'itemtype', 'types_id'], 'unicity_types', 'UNIQUE');
        $migration->dropKey(self::TABLE_ACTIVESCOPES, 'unicity');
        $migration->addField(self::TABLE_CONFIGS, 'scope_revision', 'int unsigned NOT NULL DEFAULT 0', ['after' => 'max_cart_items']);

        // 1.2.0: optional location; each cart item keeps its own (SPEC §16). Existing cart items
        // are given their cart's location in install(), after the migration ran.
        $migration->addField(self::TABLE_CARTITEMS, 'locations_id', 'int unsigned NOT NULL DEFAULT 0', ['after' => 'method']);
        $migration->addKey(self::TABLE_CARTITEMS, 'locations_id');
        $migration->addField(self::TABLE_LINES, 'location_kept', 'tinyint NOT NULL DEFAULT 0', ['after' => 'locations_id_counted']);
    }

    private static function createDefaultConfig(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (countElementsInTable(self::TABLE_CONFIGS, ['id' => Config::CONFIG_ID]) === 0) {
            $DB->insert(self::TABLE_CONFIGS, Config::getDefaults());
        }
    }

    /**
     * Add each plugin right, set to 0, on every profile that lacks it. Never touches existing rows.
     *
     * @return bool true if the rights did not exist at all before (first install)
     */
    private static function installRights(): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $first_install = false;

        foreach (Profile::getAllRights() as $right) {
            $name = $right['field'];

            if (countElementsInTable(ProfileRight::getTable(), ['name' => $name]) === 0) {
                $first_install = true;
            }

            $missing = $DB->request([
                'SELECT'    => ['glpi_profiles.id'],
                'FROM'      => GlpiProfile::getTable(),
                'LEFT JOIN' => [
                    ProfileRight::getTable() => [
                        'ON' => [
                            ProfileRight::getTable() => 'profiles_id',
                            GlpiProfile::getTable()  => 'id',
                            [
                                'AND' => [ProfileRight::getTable() . '.name' => $name],
                            ],
                        ],
                    ],
                ],
                'WHERE'     => [ProfileRight::getTable() . '.id' => null],
            ]);

            foreach ($missing as $row) {
                $DB->insert(ProfileRight::getTable(), [
                    'profiles_id' => $row['id'],
                    'name'        => $name,
                    'rights'      => 0,
                ]);
            }
        }

        // ProfileRight caches the list of possible rights.
        ProfileRight::cleanAllPossibleRights();

        return $first_install;
    }

    /**
     * On first install only: profiles that can update GLPI's general setup (Super-Admin by
     * default) get every plugin right (SPEC §6). Works from the CLI too (no session needed).
     * Other profiles get nothing; grant them on Administration > Profiles.
     */
    private static function grantAllToAdministrators(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $admins = $DB->request([
            'SELECT' => ['profiles_id'],
            'FROM'   => ProfileRight::getTable(),
            'WHERE'  => [
                'name'   => 'config',
                'rights' => ['&', UPDATE],
            ],
        ]);

        $grants = [
            Audit::$rightname  => READ | Audit::COUNT | Audit::START | Audit::MANAGE,
            Config::$rightname => READ | UPDATE,
        ];

        // The session is not touched (CLAUDE.md): users log in again after an install anyway.
        foreach ($admins as $row) {
            ProfileRight::updateProfileRights((int) $row['profiles_id'], $grants);
        }
    }
}
