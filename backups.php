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
 * Backups (Pro): complete backups of the running site (database, code, moodledata), scheduled or
 * manual, that can restore the site to any of these states.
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
use local_autoupdate\local\schedule;
use local_autoupdate\local\updater;
use local_autoupdate\output\store_page;
use local_autoupdate\output\ui;

admin_externalpage_setup('local_autoupdate_backups');

$c = 'local_autoupdate';
$pageurl = new moodle_url('/local/autoupdate/backups.php');
$PAGE->set_url($pageurl);
$pro = license::is_pro();

if ($pro && optional_param('save', 0, PARAM_BOOL) && confirm_sesskey()) {
    $dir = rtrim(trim(optional_param('backupdir', '', PARAM_RAW)), '/');
    if ($dir !== '') {
        $dir = clean_param($dir, PARAM_PATH);
        // Backups must never end up inside the code (they would be published by the web server or
        // archived with the code) and must be an absolute path.
        $root = environment::install_root();
        if ($dir === '' || $dir[0] !== '/' || strpos($dir . '/', $root . '/') === 0 || strpos($root . '/', $dir . '/') === 0) {
            redirect($pageurl, get_string('bk_dir_invalid', $c), null, \core\output\notification::NOTIFY_ERROR);
        }
    }
    set_config('backupdir', $dir, $c);
    set_config('backupauto', optional_param('backupauto', 0, PARAM_BOOL) ? 1 : 0, $c);
    set_config('backupmoodledata', optional_param('backupmoodledata', 0, PARAM_BOOL) ? 1 : 0, $c);
    $scheme = optional_param('backupscheme', 'gfs', PARAM_ALPHA);
    set_config('backupscheme', in_array($scheme, ['count', 'age', 'gfs'], true) ? $scheme : 'gfs', $c);
    set_config('backupcount', max(1, optional_param('backupcount', 3, PARAM_INT)), $c);
    set_config('backupmaxage', max(1, optional_param('backupmaxage', 30, PARAM_INT)), $c);
    foreach (['gfsdaily' => 7, 'gfsweekly' => 4, 'gfsmonthly' => 6] as $name => $default) {
        set_config($name, max(0, optional_param($name, $default, PARAM_INT)), $c);
    }
    ui::save_schedule('b');
    schedule::changed();
    redirect($pageurl, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

if ($pro && optional_param('action', '', PARAM_ALPHA) === 'backupnow' && confirm_sesskey()) {
    if ($active = updater::active_job()) {
        redirect($pageurl, get_string('alreadyrunning', $c, $active['id']), null, \core\output\notification::NOTIFY_ERROR);
    }
    $jobid = updater::queue('backup');
    redirect(
        new moodle_url('/local/autoupdate/progress.php', ['job' => $jobid]),
        get_string('bk_queued', $c),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}
if ($pro) {
    store_page::handle_actions(backup_manager::BACKUP, $pageurl);
}

$context = ['pro' => $pro, 'action' => $pageurl->out(false), 'sesskey' => sesskey()];
if ($pro) {
    $schemes = [];
    $current = (string) get_config($c, 'backupscheme') ?: 'gfs';
    foreach (['count', 'age', 'gfs'] as $s) {
        $schemes[] = ['value' => $s, 'label' => get_string('backupscheme_' . $s, $c), 'selected' => $current === $s];
    }
    $next = schedule::backups_enabled() ? schedule::next_slot(schedule::config('backup'), time()) : null;
    $rsync = environment::tool('pathtorsync');
    $context += [
        'backupauto' => (bool) get_config($c, 'backupauto'),
        'schedule' => ui::schedule_context('b', schedule::config('backup')),
        'next' => $next ? get_string('bk_next', $c, schedule::due('backup') ? get_string('nextcron', $c)
            : userdate($next, get_string('strftimedaydatetime', 'langconfig')))
            : get_string('bk_noschedule', $c),
        'moodledata' => get_config($c, 'backupmoodledata') !== '0',
        'rsync' => $rsync !== '' && @is_executable($rsync),
        'rsyncpath' => $rsync,
        'dir' => (string) get_config($c, 'backupdir'),
        'defaultdir' => environment::workdir() . '/backups',
        'schemes' => $schemes,
        'backupcount' => (int) (get_config($c, 'backupcount') ?: 3),
        'backupmaxage' => (int) (get_config($c, 'backupmaxage') ?: 30),
        'gfsdaily' => (int) get_config($c, 'gfsdaily'),
        'gfsweekly' => (int) get_config($c, 'gfsweekly'),
        'gfsmonthly' => (int) get_config($c, 'gfsmonthly'),
        'canbackup' => !updater::active_job(),
    ];
}

ui::form_toggles('local-autoupdate-backups');
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', $c));
echo ui::navigation('backups');
echo store_page::active_notice();
echo $OUTPUT->render_from_template('local_autoupdate/backups', $context);
if ($pro) {
    echo html_writer::div(
        store_page::table(backup_manager::BACKUP, $pageurl, get_string('bk_list', $c), get_string('bk_none', $c)),
        'local-autoupdate'
    );
}
echo $OUTPUT->footer();
