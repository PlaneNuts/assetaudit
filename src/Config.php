<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonDBTM;
use Computer;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Asset\AssetDefinitionManager;
use Monitor;
use NetworkEquipment;
use Peripheral;
use Phone;
use Printer;
use Session;
use State;

/**
 * Plugin-wide configuration, stored as a single row (id = 1) in glpi_plugin_assetaudit_configs.
 * See SPEC.md §4 (item types), §5 (configs), §8 (scan matching).
 */
class Config extends CommonDBTM
{
    public static $rightname = 'plugin_assetaudit_config';

    public $dohistory = true;

    public const CONFIG_ID = 1;

    /** Core hardware item types offered by default. */
    public const CORE_ITEMTYPES = [
        Computer::class,
        Monitor::class,
        NetworkEquipment::class,
        Peripheral::class,
        Phone::class,
        Printer::class,
    ];

    /** Scan lookup: built-in identifiers a scanned code is compared with (exact match). */
    public const LOOKUP_SERIAL      = 'serial';
    public const LOOKUP_OTHERSERIAL = 'otherserial';
    public const LOOKUP_IMMO_NUMBER = 'immo_number';
    public const LOOKUP_FIELDS      = [self::LOOKUP_SERIAL, self::LOOKUP_OTHERSERIAL, self::LOOKUP_IMMO_NUMBER];

    /** Fields plugin container and field names: plain identifiers only (used to build a table name). */
    public const IDENTIFIER_PATTERN = '/^[a-z0-9_]{1,64}$/';

    public const MAX_CART_ITEMS_MIN = 10;
    public const MAX_CART_ITEMS_MAX = 5000;

    /** Default values, also used by the installer to create the row. */
    public static function getDefaults(): array
    {
        return [
            'id'                => self::CONFIG_ID,
            'itemtypes'         => json_encode(self::CORE_ITEMTYPES),
            'lookup_fields'     => json_encode(self::LOOKUP_FIELDS),
            'use_fields_lookup' => 1,
            'fields_container'  => 'legacyinventoryids',
            'fields_field'      => 'legacyidfield',
            'excluded_states'   => json_encode([]),
            'max_cart_items'    => 500,
        ];
    }

    public static function getTypeName($nb = 0)
    {
        return __('Asset audit configuration', 'assetaudit');
    }

    public static function getIcon()
    {
        return 'ti ti-settings';
    }

    /**
     * Only READ and UPDATE make sense for a single-row configuration.
     */
    public function getRights($interface = 'central')
    {
        return [
            READ   => __('Read'),
            UPDATE => __('Update'),
        ];
    }

    /**
     * Load the configuration row. Returns defaults (not persisted) if the row is missing,
     * which only happens if the installer did not run.
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            $config = new self();
            if (!$config->getFromDB(self::CONFIG_ID)) {
                $config->fields = self::getDefaults();
            }
            self::$instance = $config;
        }
        return self::$instance;
    }

    /** Per-request cache. */
    private static ?self $instance = null;

    public function post_updateItem($history = true)
    {
        self::$instance = null;
        parent::post_updateItem($history);
    }

    /* ------------------------------------------------------------------ */
    /* Item types                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Item types an admin may enable: core hardware plus active custom asset definitions, each
     * able to hold financial information (it carries the inventory date, SPEC F6) and having a
     * location column.
     *
     * @return array<class-string<CommonDBTM>, string> class => label
     */
    public static function getAllowedItemtypes(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;
        /** @var \DBmysql $DB */
        global $DB;

        $candidates = self::CORE_ITEMTYPES;
        foreach (AssetDefinitionManager::getInstance()->getDefinitions(true) as $definition) {
            $candidates[] = $definition->getAssetClassName();
        }

        $allowed = [];
        foreach ($candidates as $itemtype) {
            if (
                is_a($itemtype, CommonDBTM::class, true)
                && in_array($itemtype, $CFG_GLPI['infocom_types'] ?? [], true)
                && $DB->fieldExists($itemtype::getTable(), 'locations_id')
            ) {
                $allowed[$itemtype] = $itemtype::getTypeName(1);
            }
        }
        return $allowed;
    }

    /**
     * Configured item types that are still allowed (a custom asset definition may have been
     * deactivated, or lost its financial information capacity, since the configuration was saved).
     *
     * @return class-string<CommonDBTM>[]
     */
    public function getItemtypes(): array
    {
        $configured = json_decode((string) ($this->fields['itemtypes'] ?? '[]'), true);
        if (!is_array($configured)) {
            return [];
        }
        return array_values(array_intersect($configured, array_keys(self::getAllowedItemtypes())));
    }

    /* ------------------------------------------------------------------ */
    /* Scan lookup                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string, string> built-in lookup field => label
     */
    public static function getLookupFieldChoices(): array
    {
        return [
            self::LOOKUP_SERIAL      => __('Serial number'),
            self::LOOKUP_OTHERSERIAL => __('Inventory number'),
            self::LOOKUP_IMMO_NUMBER => __('Immobilization number'),
        ];
    }

    /**
     * @return string[] enabled built-in lookup fields
     */
    public function getLookupFields(): array
    {
        $fields = json_decode((string) ($this->fields['lookup_fields'] ?? ''), true);
        return is_array($fields) ? array_values(array_intersect($fields, self::LOOKUP_FIELDS)) : self::LOOKUP_FIELDS;
    }

    /**
     * Fields plugin identifier used by the scan lookup, or null when off.
     *
     * @return array{container: string, field: string}|null
     */
    public function getFieldsLookup(): ?array
    {
        $container = (string) ($this->fields['fields_container'] ?? '');
        $field     = (string) ($this->fields['fields_field'] ?? '');
        if (
            (int) ($this->fields['use_fields_lookup'] ?? 0) !== 1
            || !preg_match(self::IDENTIFIER_PATTERN, $container)
            || !preg_match(self::IDENTIFIER_PATTERN, $field)
        ) {
            return null;
        }
        return ['container' => $container, 'field' => $field];
    }

    /* ------------------------------------------------------------------ */
    /* Expected list and carts                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Every status, for the "excluded statuses" choice. Statuses belong to entities, but the
     * configuration is global, so all of them are listed with their full name.
     *
     * @return array<int, string> states_id => complete name
     */
    public static function getStateChoices(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $choices = [];
        foreach (
            $DB->request([
                'SELECT' => ['id', 'completename'],
                'FROM'   => State::getTable(),
                'ORDER'  => 'completename',
            ]) as $row
        ) {
            $choices[(int) $row['id']] = (string) $row['completename'];
        }
        return $choices;
    }

    /**
     * Statuses whose items are left out of the expected list (SPEC §3 Filters).
     *
     * @return int[]
     */
    public function getExcludedStates(): array
    {
        $states = json_decode((string) ($this->fields['excluded_states'] ?? '[]'), true);
        return is_array($states) ? array_values(array_map('intval', $states)) : [];
    }

    public function getMaxCartItems(): int
    {
        $max = (int) ($this->fields['max_cart_items'] ?? 500);
        return max(self::MAX_CART_ITEMS_MIN, min(self::MAX_CART_ITEMS_MAX, $max));
    }

    /* ------------------------------------------------------------------ */
    /* Validation                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Set when the last add/update input was rejected. Needed because CommonDBTM::update()
     * still returns true when prepareInputForUpdate() returns false (SPEC F11).
     */
    private bool $validation_failed = false;

    public function prepareInputForAdd($input)
    {
        return $this->validateInput($input);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validateInput($input);
    }

    public function hasValidationFailed(): bool
    {
        return $this->validation_failed;
    }

    /**
     * Server-side validation of every configurable field. Only known keys are kept.
     *
     * @return array|false
     */
    private function validateInput(array $input): array|false
    {
        $clean = [];
        $valid = true;

        if (isset($input['id'])) {
            $clean['id'] = (int) $input['id'];
        }

        if (array_key_exists('itemtypes', $input)) {
            $requested = self::readList($input['itemtypes']);
            $allowed   = array_keys(self::getAllowedItemtypes());
            $rejected  = array_diff($requested, $allowed);
            if ($rejected !== []) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('These item types cannot be audited: %s', 'assetaudit'),
                        implode(', ', $rejected)
                    )),
                    false,
                    ERROR
                );
                $valid = false;
            }
            $clean['itemtypes'] = json_encode(array_values(array_intersect($requested, $allowed)));
        }

        if (array_key_exists('lookup_fields', $input)) {
            $requested = is_array($input['lookup_fields']) ? $input['lookup_fields'] : [];
            $clean['lookup_fields'] = json_encode(array_values(array_intersect(self::LOOKUP_FIELDS, $requested)));
        }

        foreach (['fields_container', 'fields_field'] as $name) {
            if (!array_key_exists($name, $input)) {
                continue;
            }
            $value = strtolower(trim((string) $input[$name]));
            if ($value !== '' && !preg_match(self::IDENTIFIER_PATTERN, $value)) {
                Session::addMessageAfterRedirect(
                    __s('Fields plugin container and field names may only contain lowercase letters, digits and underscores.', 'assetaudit'),
                    false,
                    ERROR
                );
                $valid = false;
            }
            $clean[$name] = $value;
        }

        if (array_key_exists('use_fields_lookup', $input)) {
            $clean['use_fields_lookup'] = (int) (bool) $input['use_fields_lookup'];
        }

        if (array_key_exists('excluded_states', $input)) {
            $requested = array_map('intval', self::readList($input['excluded_states']));
            $existing  = array_keys(self::getStateChoices());
            if (array_diff($requested, $existing) !== []) {
                Session::addMessageAfterRedirect(
                    __s('One of the selected statuses does not exist.', 'assetaudit'),
                    false,
                    ERROR
                );
                $valid = false;
            }
            $clean['excluded_states'] = json_encode(array_values(array_intersect($requested, $existing)));
        }

        if (array_key_exists('max_cart_items', $input)) {
            $max = (int) $input['max_cart_items'];
            if ($max < self::MAX_CART_ITEMS_MIN || $max > self::MAX_CART_ITEMS_MAX) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('The cart size must be between %1$d and %2$d items.', 'assetaudit'),
                        self::MAX_CART_ITEMS_MIN,
                        self::MAX_CART_ITEMS_MAX
                    )),
                    false,
                    ERROR
                );
                $valid = false;
            }
            $clean['max_cart_items'] = $max;
        }

        $this->validation_failed = !$valid;
        return $valid ? $clean : false;
    }

    /**
     * A posted multiple-choice value: an array, a JSON array, or an empty string when
     * Dropdown::showFromArray(multiple) has nothing selected.
     *
     * @return string[]
     */
    private static function readList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value   = is_array($decoded) ? $decoded : [];
        }
        return array_values(array_filter(
            is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : [],
            static fn(string $item) => $item !== ''
        ));
    }

    /* ------------------------------------------------------------------ */
    /* Page                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Render the configuration form (front/config.form.php).
     */
    public function showConfigForm(): void
    {
        TemplateRenderer::getInstance()->display('@assetaudit/config.html.twig', [
            'item'              => $this,
            'can_edit'          => Session::haveRight(self::$rightname, UPDATE),
            'allowed_itemtypes' => self::getAllowedItemtypes(),
            'itemtypes'         => $this->getItemtypes(),
            'lookup_choices'    => self::getLookupFieldChoices(),
            'lookup_fields'     => $this->getLookupFields(),
            'state_choices'     => self::getStateChoices(),
            'excluded_states'   => $this->getExcludedStates(),
            'max_cart_min'      => self::MAX_CART_ITEMS_MIN,
            'max_cart_max'      => self::MAX_CART_ITEMS_MAX,
            'form_url'          => self::getConfigFormUrl(),
        ]);
    }

    public static function getConfigFormUrl(bool $full = true): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $path = '/plugins/assetaudit/front/config.form.php';
        return $full ? $CFG_GLPI['root_doc'] . $path : $path;
    }
}
