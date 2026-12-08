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
 * Progress of an update or rollback, updated live.
 *
 * The page keeps working while the site is in maintenance mode: it polls an external function,
 * and when Moodle answers with the maintenance page, it reads the progress data that the
 * runner embeds in that page.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_autoupdate\local\updater;
use local_autoupdate\output\ui;

admin_externalpage_setup('local_autoupdate');

$c = 'local_autoupdate';
$id = required_param('job', PARAM_ALPHANUMEXT);
$status = updater::job($id) ?? ['id' => $id, 'state' => 'unknown'];
$PAGE->set_url(new moodle_url('/local/autoupdate/progress.php', ['job' => $id]));

$strings = ['lang' => current_language()];
foreach (updater::STEPS as $step) {
    $strings['step_' . $step] = get_string('step_' . $step, $c);
}
foreach (
    [
    'state_queued', 'state_starting', 'state_running', 'state_rollingback', 'state_success', 'state_rolledback',
    'state_rollbackfailed', 'state_failed', 'state_aborted', 'state_noupdates', 'state_unknown', 'progress_queued',
    'progress_maintenance', 'progress_offline', 'progress_relogin', 'progress_elapsed', 'progress_finished',
    'jobtype_update', 'jobtype_rollback', 'jobtype_backup',
    ] as $key
) {
    $strings[$key] = get_string($key, $c);
}

$type = get_string('jobtype_' . ($status['type'] ?? 'update'), $c);
$config = [
    'jobid' => $id,
    'token' => updater::view_token($id),
    // In maintenance mode any request returns the maintenance page with the embedded progress data.
    'statusurl' => (new moodle_url('/local/autoupdate/progress.php', ['job' => $id]))->out(false),
    'status' => $status,
    'log' => updater::log_tail($id, 15),
    'strings' => $strings,
];
$PAGE->requires->js_call_amd('local_autoupdate/progress', 'init', ['local-autoupdate-progress-ui']);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', $c));
echo ui::navigation('status');
echo $OUTPUT->render_from_template('local_autoupdate/progress', [
    'heading' => get_string('progress_heading', $c, (object) ['type' => $type, 'id' => $id]),
    'config' => json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    'backurl' => (new moodle_url('/local/autoupdate/index.php'))->out(false),
]);
echo $OUTPUT->footer();
