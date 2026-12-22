<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

/**
 * The current user's audit scope (SPEC.md §4): the active entity and all its sub-entities,
 * limited to what the active profile covers. Unlike GLPI's own active entities, this does not
 * depend on the "+" (sub-entities) toggle of the entity selector. Same rule as transitmanager's
 * ShipScope: offices have department sub-entities at the same physical place.
 *
 * Computed from the entity tree (getSonsOf), never from entity names: a name prefix such as
 * "Root > Europe" would also match the sibling "Root > Europe East".
 */
final class AuditScope
{
    /** @var array<int, true>|null */
    private static ?array $entities = null;

    /**
     * @return int[]
     */
    public static function getEntities(): array
    {
        return array_keys(self::load());
    }

    public static function covers(int $entities_id): bool
    {
        return $entities_id >= 0 && isset(self::load()[$entities_id]);
    }

    public static function clearCache(): void
    {
        self::$entities = null;
    }

    /**
     * @return array<int, true>
     */
    private static function load(): array
    {
        if (self::$entities !== null) {
            return self::$entities;
        }

        // Entities the active profile grants: each assignment, plus its subtree when recursive.
        $covered = [];
        foreach ($_SESSION['glpiactiveprofile']['entities'] ?? [] as $assignment) {
            $id = (int) ($assignment['id'] ?? -1);
            if ($id < 0) {
                continue;
            }
            $covered[$id] = true;
            if (!empty($assignment['is_recursive'])) {
                foreach (getSonsOf('glpi_entities', $id) as $son) {
                    $covered[(int) $son] = true;
                }
            }
        }

        // Where the user is working: the active entity and its whole subtree. In "full
        // structure" mode (all entities selected) that is every active entity.
        $working = [];
        $active  = $_SESSION['glpiactive_entity'] ?? null;
        if ($active !== null && !($_SESSION['glpientity_fullstructure'] ?? false)) {
            foreach (getSonsOf('glpi_entities', (int) $active) as $son) {
                $working[(int) $son] = true;
            }
            $working[(int) $active] = true;
        } else {
            foreach ($_SESSION['glpiactiveentities'] ?? [] as $id) {
                $working[(int) $id] = true;
            }
        }

        return self::$entities = array_intersect_key($working, $covered);
    }
}
