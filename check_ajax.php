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
 * Background update check for the overview page: fetches the update information from
 * download.moodle.org, checks the additional plugins and returns the refreshed page regions.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require(__DIR__ . '/../../config.php');

use local_autoupdate\local\updater;
use local_autoupdate\output\overview;

require_login();
require_capability('moodle/site:config', context_system::instance());
require_sesskey();

// The session is not needed any more: release it, so that the admin can keep using the site meanwhile.
\core\session\manager::write_close();
// Querying the Marketplace for every additional plugin can take a while.
core_php_time_limit::raise(300);

$PAGE->set_context(context_system::instance());
$plan = updater::plan(true);
echo json_encode(overview::regions($plan));
