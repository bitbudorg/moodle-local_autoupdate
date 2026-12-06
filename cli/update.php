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
 * Update from the command line: manual update, check, or automatic update
 * triggered by an operating system cron job.
 *
 * Run it as the owner of the Moodle code (normally the cron user).
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// Started as root, this script stays root so that the update can correct owners and permissions
// of the code; files Moodle writes into moodledata meanwhile are handed back to their owner.
define('LOCAL_AUTOUPDATE_KEEP_ROOT', true);
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- must run before config.php.
require(__DIR__ . '/runas.php');

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_autoupdate\local\requirements;
use local_autoupdate\local\updater;

[$options, $unrecognized] = cli_get_params(
    [
        'check' => false, 'run' => false, 'auto' => false, 'background' => false, 'refresh' => false,
        'verbose' => false, 'help' => false,
    ],
    ['c' => 'check', 'r' => 'run', 'a' => 'auto', 'b' => 'background', 'v' => 'verbose', 'h' => 'help']
);

if ($unrecognized) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognized)));
}

if ($options['help'] || (!$options['check'] && !$options['run'] && !$options['auto'])) {
    echo "Moodle core and plugin update with automatic rollback (local_autoupdate).

Options:
  -c, --check        Check the requirements and show what would be updated
      --refresh      With --check: recalculate directory and database sizes
  -r, --run          Manual update: back up and update now (output on the console)
  -a, --auto         Automatic update for an operating system cron job. Only does
                     something if 'Update' is 'Automatic' and the trigger is
                     'System cron job (CLI)' in the plugin settings.
  -b, --background   With --run/--auto: start the runner detached and return
                     (follow it with: php local/autoupdate/cli/progress.php)
  -v, --verbose      Show the complete log instead of the progress bar
  -h, --help         This help

Examples:
  sudo -u www-data php local/autoupdate/cli/update.php --check
  sudo -u www-data php local/autoupdate/cli/update.php --run
  # crontab of the web server user, daily at 03:30:
  30 3 * * * php /var/www/moodle/local/autoupdate/cli/update.php --auto --background
";
    exit(0);
}

\core\session\manager::set_user(get_admin());

if ($options['check']) {
    // Fresh update information first, so that the requirements see it.
    $plan = updater::plan(true);
    $items = requirements::check((bool) $options['refresh']);
    cli_heading(get_string('requirements', 'local_autoupdate'));
    foreach ($items as $item) {
        $label = ['ok' => ' OK ', 'warning' => 'WARN', 'error' => 'FAIL', 'info' => 'NOTE'][$item['status']];
        cli_writeln(sprintf('[%s] %s%s', $label, $item['name'], $item['info'] !== '' ? ' (' . $item['info'] . ')' : ''));
    }
    $overall = requirements::overall($items) === requirements::OK;
    cli_writeln('');
    cli_writeln(get_string($overall ? 'req_overall_ok' : 'req_overall_error', 'local_autoupdate', (object) [
        'errors' => count(array_filter($items, fn($i) => $i['status'] === 'error')),
        'warnings' => count(array_filter($items, fn($i) => $i['status'] === 'warning')),
    ]));

    cli_heading(get_string('plan', 'local_autoupdate'));
    cli_writeln(get_string('currentversion', 'local_autoupdate') . ': ' . $CFG->release);
    cli_writeln(get_string('upgradetype', 'local_autoupdate') . ': '
        . get_string('upgradetype_' . $plan['type'], 'local_autoupdate'));
    if ($plan['core']) {
        cli_writeln('core -> ' . $plan['core']['release'] . ($plan['core']['major'] ? ' (major)' : ''));
    } else if ($plan['type'] !== 'plugins') {
        cli_writeln(get_string('nocoreupdate', 'local_autoupdate'));
    }
    if ($plan['coreblocked']) {
        cli_writeln('! ' . $plan['coreblocked']);
    }
    foreach ($plan['plugins'] as $component => $p) {
        cli_writeln(sprintf('%s %s -> %s %s', $component, $p['current'], $p['new'], $p['release']));
    }
    foreach ($plan['failedplugins'] as $component => $p) {
        cli_writeln(sprintf(
            '%s %s -> %s %s (%s)',
            $component,
            $p['current'],
            $p['new'],
            $p['release'],
            get_string('badge_failedbefore', 'local_autoupdate')
        ));
    }
    if ($plan['autopaused'] && \local_autoupdate\local\schedule::is_auto()) {
        cli_writeln('! ' . get_string('autopaused', 'local_autoupdate', (object) [
            'release' => $plan['core']['release'], 'date' => userdate($plan['autopaused']['created'] ?? 0),
        ]));
    }
    if ($plan['compat'] && empty($plan['compat']['pending'])) {
        cli_heading(get_string('compat_heading', 'local_autoupdate', $plan['compat']['release']));
        cli_writeln(\local_autoupdate\local\compatibility::summary($plan['compat']));
        foreach ($plan['compat']['items'] as $item) {
            cli_writeln(sprintf(
                '[%s] %s (%s): %s',
                get_string('compat_status_' . $item['status'], 'local_autoupdate'),
                $item['component'],
                $item['installed'],
                $item['reason']
            ));
        }
    }
    foreach ($plan['setaside'] as $component => $action) {
        cli_writeln(get_string('setaside_' . $action, 'local_autoupdate', $component));
    }
    exit($overall ? 0 : 2);
}

$trigger = 'cli';
if ($options['auto']) {
    if (!\local_autoupdate\local\schedule::is_auto()) {
        cli_writeln(get_string('cli_autodisabled', 'local_autoupdate'));
        exit(0);
    }
    if (get_config('local_autoupdate', 'trigger') !== 'cli') {
        cli_writeln(get_string('cli_autotask', 'local_autoupdate'));
        exit(0);
    }
    $trigger = 'auto';
}

try {
    $id = updater::start_update($trigger, !$options['background'], fn($s) => cli_writeln($s), null, (bool) $options['verbose']);
} catch (\Throwable $e) {
    updater::record_failure('update', $trigger, $e->getMessage());
    cli_error($e->getMessage());
}
if (!$id) {
    exit(0);
}
$status = updater::job($id);
cli_writeln('');
cli_writeln('Job ' . $id . ': ' . ($status['state'] ?? '?') . ' ' . ($status['message'] ?? ''));
exit(in_array($status['state'] ?? '', ['success', 'starting', 'running'], true) ? 0 : 1);
