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

namespace local_autoupdate\task;

use local_autoupdate\local\schedule;
use local_autoupdate\local\updater;

/**
 * Daily automatic update (time of day configured in the plugin settings).
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduled_update extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_scheduled', 'local_autoupdate');
    }

    /**
     * Execute.
     *
     * @return void
     */
    public function execute(): void {
        $now = time();
        // Scheduled backups (Pro) are independent of the update mode. While another job runs, the
        // slot stays open and is taken by a later run (within schedule::GRACE).
        $backup = schedule::backups_enabled() ? schedule::due('backup', $now) : null;
        if ($backup !== null && !updater::active_job()) {
            schedule::mark('backup', $backup);
            mtrace('local_autoupdate: scheduled backup due (' . userdate($backup) . ').');
            try {
                updater::start_backup('auto');
                return;
            } catch (\Throwable $e) {
                mtrace('local_autoupdate: ' . $e->getMessage());
                updater::record_failure('backup', 'auto', $e->getMessage());
            }
        }

        if (!schedule::uses_task()) {
            $this->idle();
            return;
        }
        // The task runs every minute; the plugin's own schedule decides whether a run is due.
        $core = schedule::due('core', $now);
        $plugins = schedule::separate_plugins() ? schedule::due('plugins', $now) : null;
        if ($core === null && $plugins === null) {
            $this->idle();
            return;
        }
        if (updater::active_job()) {
            // E.g. a backup is still running: the slot stays open for the next minutes.
            return;
        }
        // Mark first: a failing run must not be repeated every minute.
        if ($core !== null) {
            schedule::mark('core', $core);
        }
        if ($plugins !== null) {
            schedule::mark('plugins', $plugins);
        }
        $scope = $core !== null ? updater::SCOPE_ALL : updater::SCOPE_PLUGINS;
        mtrace('local_autoupdate: scheduled run due (' . userdate($core ?? $plugins) . ', ' . $scope . ').');
        try {
            $id = updater::start_update('auto', false, null, null, false, $scope);
            if ($id) {
                mtrace('local_autoupdate: runner started for job ' . $id . '. The site goes into maintenance mode now.');
            }
        } catch (\Throwable $e) {
            mtrace('local_autoupdate: ' . $e->getMessage());
            updater::record_failure('update', 'auto', $e->getMessage());
        }
    }

    /**
     * Housekeeping when nothing is due: once per Moodle version, fetch the file list of the
     * installed release (for the check of own files in the code directory).
     *
     * @return void
     */
    protected function idle(): void {
        if (updater::active_job()) {
            return;
        }
        try {
            \local_autoupdate\local\codecheck::maybe_build();
        } catch (\Throwable $e) {
            mtrace('local_autoupdate: ' . $e->getMessage());
        }
    }
}
