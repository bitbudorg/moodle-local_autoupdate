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
 * Installation of local_autoupdate.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Install in manual mode (scheduled task disabled) and preset the notification address with the
 * e-mail address of the primary administrator.
 *
 * @return bool
 */
function xmldb_local_autoupdate_install() {
    // Defaults of the settings on the plugin's own pages. The plugin starts in manual mode with its
    // scheduled task disabled: nothing changes the site until an administrator has reviewed the
    // requirements and switched automatic updates on under "Update planning".
    \local_autoupdate\local\defaults::apply();
    \local_autoupdate\local\schedule::changed();

    if (trim((string) get_config('local_autoupdate', 'notifyemails')) === '') {
        $admin = get_admin();
        if ($admin && !empty($admin->email)) {
            set_config('notifyemails', $admin->email, 'local_autoupdate');
        }
    }
    return true;
}
