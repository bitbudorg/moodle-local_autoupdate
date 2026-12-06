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
 * Follow the progress of an update or rollback on the command line, e.g. one started
 * in the background, by the schedule or from the web interface.
 *
 * Works during maintenance mode (CLI scripts are allowed then).
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// Never leave root-owned files in moodledata: restart as the owner of the Moodle code.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- must run before config.php.
require(__DIR__ . '/runas.php');

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_autoupdate\local\updater;

[$options, $unrecognized] = cli_get_params(
    ['job' => '', 'once' => false, 'help' => false],
    ['j' => 'job', 'o' => 'once', 'h' => 'help']
);

if ($options['help']) {
    echo "Show the progress of an update or rollback of local_autoupdate.

Options:
  -j, --job=ID   Job to show (default: the running job, otherwise the last one)
  -o, --once     Show the state once instead of following it until the end
  -h, --help     This help
";
    exit(0);
}

$c = 'local_autoupdate';
$finalstates = ['success', 'rolledback', 'rollbackfailed', 'failed', 'aborted', 'noupdates'];
$id = (string) $options['job'];
if ($id === '') {
    $active = updater::active_job();
    $jobs = updater::jobs(1);
    $id = $active['id'] ?? ($jobs[0]['id'] ?? '');
}
if ($id === '' || !updater::job($id)) {
    cli_error(get_string('nojobs', $c));
}

$interactive = function_exists('posix_isatty') && posix_isatty(STDOUT);
$lastline = '';
while (true) {
    $status = updater::job($id) ?? ['state' => 'unknown'];
    $steps = $status['steps'] ?? [];
    $pos = array_search($status['step'] ?? '', $steps, true);
    $final = in_array($status['state'], $finalstates, true);
    $percent = $final ? 100 : (($pos !== false && count($steps) > 1) ? (int) round(100 * $pos / (count($steps) - 1)) : 0);
    $filled = (int) round($percent / 5);
    if ($final || ($status['step'] ?? '') === '') {
        $label = get_string('state_' . $status['state'], $c);
    } else {
        $label = get_string('step_' . $status['step'], $c);
    }
    $elapsed = !empty($status['started']) ? format_time(($status['finished'] ?? time()) - $status['started']) : '';
    $line = sprintf(
        '%s [%s%s] %3d %%  %s %s',
        $id,
        str_repeat('#', $filled),
        str_repeat('.', 20 - $filled),
        $percent,
        $label,
        $elapsed !== '' ? '(' . $elapsed . ')' : ''
    );
    if ($line !== $lastline) {
        // In a terminal the line is updated in place, otherwise every change is a new line.
        echo $interactive ? "\r\033[K" . $line : $line . "\n";
        $lastline = $line;
    }
    if ($final || $options['once']) {
        echo $interactive ? "\n" : '';
        if ($final && !empty($status['message'])) {
            cli_writeln($status['message']);
        }
        exit($final && $status['state'] !== 'success' && $status['state'] !== 'noupdates' ? 1 : 0);
    }
    sleep(2);
}
