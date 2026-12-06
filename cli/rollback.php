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
 * List, restore and delete backups from the command line.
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

use local_autoupdate\local\backup_manager;
use local_autoupdate\local\updater;

[$options, $unrecognized] = cli_get_params(
    ['list' => false, 'restore' => '', 'delete' => '', 'backups' => false, 'create' => false, 'background' => false,
        'yes' => false, 'verbose' => false, 'help' => false],
    ['l' => 'list', 'r' => 'restore', 'd' => 'delete', 'b' => 'background', 'y' => 'yes', 'v' => 'verbose', 'h' => 'help']
);
// Rollback points by default; --backups: the backups of the Pro edition.
$store = $options['backups'] ? backup_manager::BACKUP : backup_manager::ROLLBACK;

if ($options['help'] || (!$options['list'] && !$options['restore'] && !$options['delete'] && !$options['create'])) {
    echo "Rollback points and backups of local_autoupdate.

Options:
  -l, --list           List rollback points (with --backups: backups)
  -r, --restore=ID     Restore a rollback point or backup (code, database, moodledata if contained).
                       A rollback point of the current state is made first.
  -d, --delete=ID      Delete a rollback point or backup
      --backups        Work on the backups (Pro) instead of the rollback points
      --create         Create a backup now (Pro; e.g. from a system cron job)
  -b, --background     With --restore: start detached and return
  -y, --yes            Do not ask for confirmation
  -v, --verbose        Show the complete log instead of the progress bar
  -h, --help           This help
";
    exit(0);
}

\core\session\manager::set_user(get_admin());

if ($options['create']) {
    try {
        $id = updater::start_backup('cli', !$options['background'], fn($s) => cli_writeln($s), null, (bool) $options['verbose']);
    } catch (\Throwable $e) {
        cli_error($e->getMessage());
    }
    $status = updater::job($id);
    cli_writeln('Job ' . $id . ': ' . ($status['state'] ?? '?') . ' ' . ($status['message'] ?? ''));
    exit(in_array($status['state'] ?? '', ['success', 'starting', 'running'], true) ? 0 : 1);
}

if ($options['list']) {
    foreach (backup_manager::list($store) as $b) {
        cli_writeln(sprintf(
            '%-22s %-17s %-12s %-30s %8s %s%s',
            $b['id'],
            userdate($b['created'], '%Y-%m-%d %H:%M'),
            $b['origin'] ?? '',
            $b['release'] ?? '',
            display_size($b['size']),
            $b['status'] ?? '',
            !empty($b['failedrun']) ? ' (failed run)' : ''
        ));
    }
    exit(0);
}

if ($options['delete']) {
    if (!$options['yes'] && cli_input('Delete backup ' . $options['delete'] . '? (y/N)', 'n') !== 'y') {
        exit(1);
    }
    exit(backup_manager::delete($options['delete'], $store) ? 0 : 1);
}

$backup = backup_manager::get($options['restore'], $store);
if (!$backup) {
    cli_error(get_string('backupnotfound', 'local_autoupdate', $options['restore']));
}
cli_writeln(get_string('rollback_confirm', 'local_autoupdate', (object) [
    'id' => $backup['id'], 'release' => $backup['release'] ?? '?', 'date' => userdate($backup['created']),
]));
if (!$options['yes'] && cli_input('Continue? (y/N)', 'n') !== 'y') {
    exit(1);
}
try {
    $id = updater::start_rollback(
        $backup['id'],
        'cli',
        !$options['background'],
        fn($s) => cli_writeln($s),
        null,
        (bool) $options['verbose'],
        $store
    );
} catch (\Throwable $e) {
    cli_error($e->getMessage());
}
$status = updater::job($id);
cli_writeln('Job ' . $id . ': ' . ($status['state'] ?? '?') . ' ' . ($status['message'] ?? ''));
exit(in_array($status['state'] ?? '', ['success', 'starting', 'running'], true) ? 0 : 1);
