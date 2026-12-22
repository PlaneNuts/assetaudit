<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use CommonGLPI;
use Html;
use Profile as GlpiProfile;
use Session;

/**
 * "Asset audit" tab on GLPI profiles (SPEC.md §6).
 *
 * The rights matrix is rendered by core Profile::displayRightsChoiceMatrix() and posted to
 * core front/profile.form.php, so saving goes through core Profile::prepareInputForUpdate()
 * and its own `profile` UPDATE check: the plugin has no save endpoint of its own.
 */
class Profile extends CommonGLPI
{
    public static $rightname = 'profile';

    public static function getTypeName($nb = 0)
    {
        return __('Asset audit', 'assetaudit');
    }

    public static function getIcon()
    {
        return Audit::getIcon();
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (
            $item instanceof GlpiProfile
            && $item->getID() > 0
            && Session::haveRight('profile', READ)
        ) {
            return self::createTabEntry(self::getTypeName(), 0, $item::class, self::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof GlpiProfile && $item->getID() > 0) {
            self::showForProfile($item);
        }
        return true;
    }

    /**
     * Rights managed by the plugin, in the format expected by
     * Profile::displayRightsChoiceMatrix() and used by the installer.
     *
     * @return array<int, array{itemtype: class-string, label: string, field: string, rights: array}>
     */
    public static function getAllRights(): array
    {
        return [
            [
                'itemtype' => Audit::class,
                'label'    => Audit::getTypeName(Session::getPluralNumber()),
                'field'    => Audit::$rightname,
                'rights'   => Audit::getRightsList(),
            ],
            [
                'itemtype' => Config::class,
                'label'    => __('Configuration'),
                'field'    => Config::$rightname,
                'rights'   => (new Config())->getRights(),
            ],
        ];
    }

    private static function showForProfile(GlpiProfile $profile): void
    {
        $can_edit = Session::haveRight('profile', UPDATE)
            && $profile->canUpdateItem();

        echo "<div class='firstbloc'>";
        if ($can_edit) {
            echo "<form method='post' action='" . htmlescape(GlpiProfile::getFormURL()) . "'>";
        }

        $profile->displayRightsChoiceMatrix(self::getAllRights(), [
            'canedit'       => $can_edit,
            'default_class' => 'tab_bg_2',
            'title'         => self::getTypeName(),
        ]);

        echo "<div class='alert alert-info mt-3'>";
        echo __s(
            'Every action also needs Read. Count, Start and Manage let users update the inventory date and location of assets in their entities without the Update right on those assets.',
            'assetaudit'
        );
        echo '</div>';

        if ($can_edit) {
            echo "<div class='text-center mt-2'>";
            echo Html::hidden('id', ['value' => $profile->getID()]);
            echo Html::submit(_x('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary', 'icon' => 'ti ti-device-floppy']);
            echo '</div>';
            Html::closeForm();
        }
        echo '</div>';
    }
}
