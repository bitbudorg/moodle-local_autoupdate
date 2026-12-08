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
 * Upgrade steps of local_autoupdate.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_autoupdate_upgrade($oldversion) {
    if ($oldversion < 2026120411) {
        // Earlier versions installed the scheduled task disabled, although automatic updates
        // are the default: bring the task in line with the saved settings.
        \local_autoupdate\local\schedule::sync();
        upgrade_plugin_savepoint(true, 2026120411, 'local', 'autoupdate');
    }

    if ($oldversion < 2026120500) {
        // Settings moved to the plugin's own pages (planning, rollback, backups).
        $c = 'local_autoupdate';
        foreach (['updatehour' => 'schedhour', 'updateminute' => 'schedminute'] as $old => $new) {
            $value = get_config($c, $old);
            if ($value !== false && get_config($c, $new) === false) {
                set_config($new, (int) $value, $c);
            }
            unset_config($old, $c);
        }
        if (get_config($c, 'backupdataroot') !== false) {
            set_config('rollbackmoodledata', (int) get_config($c, 'backupdataroot'), $c);
            unset_config('backupdataroot', $c);
        }
        unset_config('keepbackups', $c);
        \local_autoupdate\local\defaults::apply();

        // Backups of earlier versions were rollback points: move them to the rollback directory.
        $from = \local_autoupdate\local\environment::backupdir();
        $to = \local_autoupdate\local\environment::rollbackdir();
        foreach (glob($from . '/*/manifest.json') ?: [] as $file) {
            $manifest = json_decode((string) file_get_contents($file), true);
            if (is_array($manifest) && empty($manifest['kind'])) {
                @rename(dirname($file), $to . '/' . basename(dirname($file)));
            }
        }

        // The scheduled task now runs every minute and follows the plugin's own schedule.
        \core\task\manager::reset_scheduled_tasks_for_component('local_autoupdate');
        \local_autoupdate\local\schedule::changed();
        upgrade_plugin_savepoint(true, 2026120500, 'local', 'autoupdate');
    }
    if ($oldversion < 2026120700) {
        // The task is disabled by default now; keep it enabled where automatic updates or backups are on.
        \local_autoupdate\local\schedule::sync();
        upgrade_plugin_savepoint(true, 2026120700, 'local', 'autoupdate');
    }
    return true;
}
