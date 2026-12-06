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

use local_autoupdate\local\updater;

/**
 * Ad-hoc task for updates/rollbacks started from the web UI. It runs with the
 * cron user, which normally owns the code base, and starts the detached runner.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_job extends \core\task\adhoc_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_runjob', 'local_autoupdate');
    }

    /**
     * Execute. Errors are recorded but never re-thrown: a failed ad-hoc task
     * would be retried by Moodle, and an update must not start unasked later on.
     *
     * @return void
     */
    public function execute(): void {
        $data = (array) $this->get_custom_data();
        $action = $data['action'] ?? 'update';
        $id = isset($data['jobid']) && preg_match('/^[0-9A-Za-z_-]+$/', $data['jobid']) ? $data['jobid'] : null;
        try {
            if ($action === 'rollback') {
                updater::start_rollback(
                    (string) $data['backupid'],
                    'manual',
                    false,
                    null,
                    $id,
                    false,
                    ($data['store'] ?? '') === 'backup' ? 'backup' : 'rollback'
                );
            } else if ($action === 'backup') {
                updater::start_backup('manual', false, null, $id);
            } else if (!updater::start_update('manual', false, null, $id)) {
                updater::record_failure('update', 'manual', get_string('nothingtodo', 'local_autoupdate'), 'noupdates', $id);
            }
        } catch (\Throwable $e) {
            mtrace('local_autoupdate: ' . $e->getMessage());
            updater::record_failure($action, 'manual', $e->getMessage(), 'failed', $id);
        }
    }
}
