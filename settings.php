<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Admin settings and pages of local_autoupdate.
 *
 * Site administration > Plugins > Local plugins > Auto update
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $c = 'local_autoupdate';

    // One entry in the admin tree, leading to the overview; the other pages are reached through
    // the tabs of the plugin (they are hidden in the tree, but still found by the admin search).
    $ADMIN->add('localplugins', new admin_externalpage(
        $c,
        get_string('pluginname', $c),
        new moodle_url('/local/autoupdate/index.php')
    ));
    $settings = new admin_settingpage($c . '_settings', get_string('pluginname', $c), 'moodle/site:config', true);

    if ($ADMIN->fulltree) {
        // Navigation and overall requirements state (only computed when this page is shown).
        $summary = \local_autoupdate\output\ui::navigation('settings');
        if (optional_param('section', '', PARAM_SAFEDIR) === $c . '_settings') {
            $summary .= \local_autoupdate\output\ui::requirements_badge();
            $summary .= \local_autoupdate\output\ui::edition_notices();
        }
        $settings->add(new admin_setting_heading($c . '/nav', '', $summary));

        // What, when and how is updated: tab "Update planning" (plan.php); rollback points: tab
        // "Rollback"; backups: tab "Backups" (Pro). This page keeps notifications, licence and advanced settings.

        // 5. E-mail notification.
        $settings->add(new admin_setting_heading(
            $c . '/h_notify',
            get_string('heading_notify', $c),
            get_string('heading_notify_desc', $c)
        ));
        $settings->add(new admin_setting_configselect(
            $c . '/notifyenabled',
            get_string('notifyenabled', $c),
            '',
            1,
            [
                1 => get_string('enabled', $c),
                0 => get_string('disabled', $c),
            ]
        ));
        $admin = get_admin();
        $settings->add(new admin_setting_configtextarea(
            $c . '/notifyemails',
            get_string('notifyemails', $c),
            get_string('notifyemails_desc', $c) . ' ' . get_string('notifyemails_pro', $c),
            $admin ? $admin->email : '',
            PARAM_RAW_TRIMMED,
            60,
            3
        ));
        $settings->hide_if($c . '/notifyemails', $c . '/notifyenabled', 'eq', 0);

        // Licence.
        $info = \local_autoupdate\local\license::info();
        $settings->add(new admin_setting_heading(
            $c . '/h_license',
            get_string('heading_license', $c),
            get_string('license_state', $c, (object) [
                'edition' => get_string('edition_' . $info['edition'], $c),
                'reason' => get_string('licensereason_' . $info['reason'], $c),
                'site' => s(\local_autoupdate\local\license::site()),
            ])
        ));
        $s = new admin_setting_configtext(
            $c . '/licensekey',
            get_string('licensekey', $c),
            get_string('licensekey_desc', $c),
            '',
            PARAM_RAW_TRIMMED,
            60
        );
        $s->set_updatedcallback('\local_autoupdate\local\license::changed');
        $settings->add($s);

        // Advanced settings.
        $settings->add(new admin_setting_heading(
            $c . '/h_advanced',
            get_string('heading_advanced', $c),
            get_string('heading_advanced_desc', $c)
        ));
        $settings->add(new admin_setting_configtextarea(
            $c . '/preservepaths',
            get_string('preservepaths', $c),
            get_string('preservepaths_desc', $c),
            ".htaccess\npublic/.htaccess",
            PARAM_RAW
        ));
        $settings->add(new admin_setting_configtext(
            $c . '/maxwait',
            get_string('maxwait', $c),
            get_string('maxwait_desc', $c),
            600,
            PARAM_INT,
            5
        ));
        $settings->add(new admin_setting_configtext(
            $c . '/memorylimit',
            get_string('memorylimit', $c),
            get_string('memorylimit_desc', $c),
            '1024M',
            PARAM_ALPHANUMEXT,
            6
        ));
        $settings->add(new admin_setting_configcheckbox(
            $c . '/httpcheck',
            get_string('httpcheck', $c),
            get_string('httpcheck_desc', $c),
            1
        ));

        $tools = [
            'pathtotar' => '/usr/bin/tar',
            'pathtomysqldump' => '/usr/bin/mysqldump',
            'pathtomysql' => '/usr/bin/mysql',
            'pathtopgdump' => '/usr/bin/pg_dump',
            'pathtopgrestore' => '/usr/bin/pg_restore',
            'pathtogit' => '/usr/bin/git',
            'pathtocomposer' => '/usr/local/bin/composer',
            'pathtorsync' => '/usr/bin/rsync',
        ];
        foreach ($tools as $name => $default) {
            $settings->add(new admin_setting_configexecutable(
                $c . '/' . $name,
                get_string($name, $c),
                get_string('pathto_desc', $c),
                $default
            ));
        }
    }

    $ADMIN->add('localplugins', $settings);
    $pages = ['plan' => 'plan.php', 'rollback' => 'rollback.php', 'backups' => 'backups.php',
        'requirements' => 'requirements.php'];
    foreach ($pages as $page => $file) {
        $ADMIN->add('localplugins', new admin_externalpage(
            $c . '_' . $page,
            get_string($page . 'page', $c),
            new moodle_url('/local/autoupdate/' . $file),
            'moodle/site:config',
            true
        ));
    }
}
