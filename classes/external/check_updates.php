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

namespace local_autoupdate\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_autoupdate\local\updater;
use local_autoupdate\output\overview;

/**
 * Background update check for the overview page: fetches the update information from
 * download.moodle.org, checks the additional plugins and returns the refreshed page regions.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_updates extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    /**
     * Check for updates and render the status box and the list of updates.
     *
     * @return array
     */
    public static function execute(): array {
        global $PAGE;
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('moodle/site:config', $context);
        \core\session\manager::write_close();
        \core_php_time_limit::raise(300);
        $PAGE->set_url(new \moodle_url('/local/autoupdate/index.php'));
        return overview::regions(updater::plan(true));
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'hero' => new external_value(PARAM_RAW, 'HTML of the status box'),
            'updates' => new external_value(PARAM_RAW, 'HTML of the list of available updates'),
        ]);
    }
}
