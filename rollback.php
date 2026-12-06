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
 * Rollback page: settings of the rollback points made before every update, and their list
 * (restore, protect, delete).
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_autoupdate\local\backup_manager;
use local_autoupdate\local\environment;
use local_autoupdate\local\license;
use local_autoupdate\output\store_page;
use local_autoupdate\output\ui;

admin_externalpage_setup('local_autoupdate_rollback');

$c = 'local_autoupdate';
$pageurl = new moodle_url('/local/autoupdate/rollback.php');
$PAGE->set_url($pageurl);
$pro = license::is_pro();

if (optional_param('save', 0, PARAM_BOOL) && confirm_sesskey()) {
    set_config('rollbackmoodledata', optional_param('rollbackmoodledata', 0, PARAM_BOOL) ? 1 : 0, $c);
    if ($pro) {
        set_config('presync', optional_param('presync', 0, PARAM_BOOL) ? 1 : 0, $c);
    }
    set_config('rollbackkeepdays', max(0, min(30, optional_param('rollbackkeepdays', 7, PARAM_INT))), $c);
    $excludes = local_autoupdate\local\updater::lines(optional_param('excludes', '', PARAM_RAW));
    set_config('excludes', implode("\n", array_map(fn($l) => trim(clean_param($l, PARAM_PATH), '/'), $excludes)), $c);
    redirect($pageurl, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}
store_page::handle_actions(backup_manager::ROLLBACK, $pageurl);

$keep = get_config($c, 'rollbackkeepdays');
$keep = $keep === false ? 7 : (int) $keep;
$keepdays = [];
foreach ([0, 1, 3, 7, 14, 30] as $d) {
    $keepdays[] = ['value' => $d, 'label' => $d ? get_string('rb_keep_days', $c, $d) : get_string('rb_keep_none', $c),
        'selected' => $keep === $d];
}
$rsync = environment::tool('pathtorsync');
$context = [
    'action' => $pageurl->out(false),
    'sesskey' => sesskey(),
    'pro' => $pro,
    'dir' => environment::rollbackdir(),
    'moodledata' => (bool) get_config($c, 'rollbackmoodledata'),
    'presync' => $pro && (bool) get_config($c, 'presync'),
    'rsync' => $rsync !== '' && @is_executable($rsync),
    'rsyncpath' => $rsync,
    'presyncok' => $pro,
    'keepdays' => $keepdays,
    'excludes' => (string) get_config($c, 'excludes'),
];

ui::form_toggles('local-autoupdate-rollback');
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', $c));
echo ui::navigation('rollback');
echo store_page::active_notice();
echo $OUTPUT->render_from_template('local_autoupdate/rollback', $context);
echo html_writer::div(
    store_page::table(backup_manager::ROLLBACK, $pageurl, get_string('rb_points', $c), get_string('nobackups', $c)),
    'local-autoupdate'
);
echo $OUTPUT->footer();
