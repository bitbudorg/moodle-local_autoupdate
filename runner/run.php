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
 * Entry point of the standalone update/rollback runner.
 *
 * The plugin copies run.php and engine.php to <dataroot>/local_autoupdate/runner/
 * and starts them with a job file, because the run replaces Moodle's own code:
 *
 *     php run.php <dataroot>/local_autoupdate/jobs/<id>.job.json [--quiet|--verbose]
 *
 * Without option the console shows a progress bar per step and important messages.
 *
 * Exit codes: 0 success, 1 failed (nothing changed or rolled back), 2 rollback failed, 3 not started.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This entry point intentionally neither includes config.php nor checks MOODLE_INTERNAL: it is copied
// out of the code base and replaces Moodle's code and database, so it must run without Moodle.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require(__DIR__ . '/engine.php');

$args = array_slice($argv, 1);
$output = 'progress';
if (in_array('--quiet', $args, true)) {
    $output = 'quiet';
} else if (in_array('--verbose', $args, true)) {
    $output = 'verbose';
}
$args = array_values(array_diff($args, ['--quiet', '--verbose']));
if (empty($args[0]) || !is_readable($args[0])) {
    fwrite(STDERR, "Usage: php run.php <jobfile> [--quiet|--verbose]\n");
    exit(3);
}
try {
    $runner = new local_autoupdate_runner($args[0], $output);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(3);
}
exit($runner->main());
