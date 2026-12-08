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
 * External functions used by the plugin's pages (via core/ajax).
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_autoupdate_get_job_status' => [
        'classname' => \local_autoupdate\external\get_job_status::class,
        'description' => 'Status and log of an update, rollback or backup job (progress page).',
        'type' => 'read',
        'ajax' => true,
        // Also callable with the job's view token after the session was lost by a database restore.
        'loginrequired' => false,
        'capabilities' => 'moodle/site:config',
    ],
    'local_autoupdate_check_updates' => [
        'classname' => \local_autoupdate\external\check_updates::class,
        'description' => 'Check for Moodle and plugin updates and return the refreshed overview regions.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'moodle/site:config',
    ],
];
