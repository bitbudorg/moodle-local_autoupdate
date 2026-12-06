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
 * Internal step of the runner: apply backup retention and send the e-mail report.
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

use local_autoupdate\local\backup_manager;
use local_autoupdate\local\notifier;
use local_autoupdate\local\updater;

[$options] = cli_get_params(['job' => '']);

$status = updater::job((string) $options['job']);
if (!$status) {
    cli_error('Unknown job');
}

// Plugin versions that made an update fail are not offered again (until a newer version appears).
if (!empty($status['skippedupdates'])) {
    $failed = (array) json_decode((string) get_config('local_autoupdate', 'failedupdates'), true);
    set_config('failedupdates', json_encode(array_merge($failed, $status['skippedupdates'])), 'local_autoupdate');
}

// Rollback points: points of failed runs stay (protected); the point of a successful run is kept
// for the configured days. Backups (Pro): the retention scheme after every backup run.
$type = $status['type'] ?? 'update';
if ($type === 'backup') {
    $deleted = ($status['state'] ?? '') === 'success' ? backup_manager::apply_backup_retention() : [];
} else {
    $deleted = backup_manager::apply_rollback_retention(array_values(array_filter([
        ($status['store'] ?? 'rollback') === 'rollback' ? ($status['rollbackto'] ?? null) : null,
    ])));
}
foreach ($deleted as $id) {
    cli_writeln('Backup deleted by retention: ' . $id);
}

// A successful scheduled backup sends no e-mail; failed backups and every update/restore do.
if ($type === 'backup' && ($status['state'] ?? '') === 'success' && ($status['trigger'] ?? '') === 'auto') {
    exit(0);
}
$sent = notifier::send($status, $deleted);
cli_writeln('E-mail reports sent: ' . $sent);
exit(0);
