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

namespace local_autoupdate\local;

/**
 * Defaults of the settings on the plugin's own pages (planning, rollback, backups), which are
 * not admin settings and therefore not written by Moodle's installer.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class defaults {
    /** @var array name => default */
    public const VALUES = [
        // Update planning.
        'updatemode' => 'manual', 'trigger' => 'task', 'upgradetype' => 'minor', 'updateplugins' => 1,
        'compatmode' => 'disable', 'corestrategy' => 'stepwise', 'maxbranch' => 0, 'minage' => 0,
        'schedfreq' => 'daily', 'scheddays' => '0', 'schedweek' => 1, 'schedhour' => 3, 'schedminute' => 0,
        'pluginschedule' => 'with',
        'pschedfreq' => 'daily', 'pscheddays' => '0', 'pschedweek' => 1, 'pschedhour' => 3, 'pschedminute' => 0,
        // Rollback points.
        'rollbackmoodledata' => 0, 'presync' => 1, 'rollbackkeepdays' => 7, 'excludes' => '',
        // Backups (Pro).
        'backupauto' => 0, 'backupmoodledata' => 1, 'backupdir' => '',
        'bschedfreq' => 'daily', 'bscheddays' => '0', 'bschedweek' => 1, 'bschedhour' => 1, 'bschedminute' => 0,
        'backupscheme' => 'gfs', 'backupcount' => 3, 'backupmaxage' => 30, 'gfsdaily' => 7, 'gfsweekly' => 4,
        'gfsmonthly' => 6,
    ];

    /**
     * Write the defaults of all settings that have no value yet.
     *
     * @return void
     */
    public static function apply(): void {
        foreach (self::VALUES as $name => $value) {
            if (get_config('local_autoupdate', $name) === false) {
                set_config($name, $value, 'local_autoupdate');
            }
        }
    }
}
