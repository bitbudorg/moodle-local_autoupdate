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

/**
 * Status of an update, rollback or backup job for the progress page.
 *
 * Access is granted to administrators (moodle/site:config) or with the job's view token. The
 * token is needed because a rollback restores the database and with it the session table: the
 * administrator who watches the progress page may be logged out in the middle of the job. The
 * function is therefore available without login (service-nologin.php) and checks the token.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_job_status extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'jobid' => new external_value(PARAM_ALPHANUMEXT, 'Job id'),
            'token' => new external_value(PARAM_ALPHANUM, 'View token of the job', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Return the job status and the end of its log.
     *
     * @param string $jobid
     * @param string $token
     * @return array
     */
    public static function execute(string $jobid, string $token = ''): array {
        ['jobid' => $jobid, 'token' => $token] = self::validate_parameters(
            self::execute_parameters(),
            ['jobid' => $jobid, 'token' => $token]
        );
        if ($token === '' || !hash_equals(updater::view_token($jobid), $token)) {
            $context = \context_system::instance();
            self::validate_context($context);
            require_capability('moodle/site:config', $context);
        }
        $status = updater::job($jobid) ?? ['id' => $jobid, 'state' => 'unknown'];
        unset($status['pid']);
        return [
            'status' => json_encode($status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'log' => updater::log_tail($jobid, 15),
            'loggedin' => isloggedin() && !isguestuser(),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_RAW, 'Job status as JSON object (state, step, steps, timestamps, message)'),
            'log' => new external_value(PARAM_RAW, 'Last lines of the job log'),
            'loggedin' => new external_value(PARAM_BOOL, 'Whether the request was made by a logged-in user'),
        ]);
    }
}
