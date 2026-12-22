<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonGLPI;
use Session;

/**
 * One sidebar entry, "Asset audits", under Tools (SPEC.md §9). The configuration page is
 * reached from Setup > Plugins and from a button on the audit list.
 *
 * GLPI keys a single-entry menu by the lowercased class name; pages pass Menu::class to
 * Html::header() as their `$item`, which drives the active state and the breadcrumb.
 */
class Menu extends CommonGLPI
{
    public static function getMenuName()
    {
        return Audit::getTypeName(Session::getPluralNumber());
    }

    public static function getIcon()
    {
        return Audit::getIcon();
    }

    public static function canView(): bool
    {
        return Audit::canView();
    }

    public static function getMenuContent()
    {
        if (!self::canView()) {
            return false;
        }

        $links = ['search' => Audit::getSearchURL(false)];
        if (Audit::canStart()) {
            $links['add'] = Audit::getFormURL(false);
        }

        return [
            'title' => self::getMenuName(),
            'page'  => Audit::getSearchURL(false),
            'icon'  => self::getIcon(),
            'links' => $links,
        ];
    }
}
