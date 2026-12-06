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
 * Status of a job as JSON for the progress page.
 *
 * While the site is in maintenance mode Moodle answers this request with the maintenance
 * page instead; the progress page then reads the progress data embedded in that page.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

// phpcs:ignore moodle.Files.RequireLogin.Missing -- login is checked below unless the job token is valid.
require(__DIR__ . '/../../config.php');

use local_autoupdate\local\updater;

$id = required_param('job', PARAM_ALPHANUMEXT);
$token = required_param('token', PARAM_ALPHANUM);

// The token is bound to the job and was only shown to an administrator on progress.php. It replaces
// the session check because a database restore ends all sessions while the job is still running.
if (!hash_equals(updater::view_token($id), $token)) {
    require_login();
    require_capability('moodle/site:config', context_system::instance());
}
$status = updater::job($id) ?? ['id' => $id, 'state' => 'unknown'];

// Remove internal fields the page does not need.
unset($status['pid']);

echo json_encode([
    'status' => $status,
    'loggedin' => isloggedin() && !isguestuser(),
    'log' => updater::log_tail($id, 15),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
