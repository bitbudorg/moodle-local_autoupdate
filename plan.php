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
 * Update planning: what is updated, how several possible Moodle updates are handled, and when.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_autoupdate\local\compatibility;
use local_autoupdate\local\environment;
use local_autoupdate\local\license;
use local_autoupdate\local\schedule;
use local_autoupdate\output\ui;

admin_externalpage_setup('local_autoupdate_plan');
$c = 'local_autoupdate';
$pro = license::is_pro();
$PAGE->set_url(new moodle_url('/local/autoupdate/plan.php'));

if (data_submitted() && confirm_sesskey()) {
    $type = optional_param('upgradetype', 'minor', PARAM_ALPHA);
    if (!in_array($type, ['plugins', 'minor', 'minorplus', 'major'], true) || ($type === 'major' && !$pro)) {
        $type = 'minor';
    }
    set_config('upgradetype', $type, $c);
    set_config('updateplugins', optional_param('updateplugins', 0, PARAM_BOOL) ? 1 : 0, $c);
    $mode = optional_param('compatmode', 'disable', PARAM_ALPHA);
    set_config('compatmode', in_array($mode, ['disable', 'block', 'try'], true) ? $mode : 'disable', $c);
    set_config('minage', max(0, min(60, optional_param('minage', 0, PARAM_INT))), $c);
    if ($pro) {
        $strategy = optional_param('corestrategy', 'stepwise', PARAM_ALPHA);
        set_config('corestrategy', $strategy === 'direct' ? 'direct' : 'stepwise', $c);
        set_config('maxbranch', max(0, optional_param('maxbranch', 0, PARAM_INT)), $c);
        ui::save_schedule('');
        set_config('pluginschedule', optional_param('pluginschedule', 'with', PARAM_ALPHA) === 'own' ? 'own' : 'with', $c);
        ui::save_schedule('p');
    }
    set_config('updatemode', optional_param('updatemode', 'manual', PARAM_ALPHA) === 'auto' ? 'auto' : 'manual', $c);
    set_config('setupdone', 1, $c);
    set_config('trigger', optional_param('trigger', 'task', PARAM_ALPHA) === 'cli' ? 'cli' : 'task', $c);
    schedule::changed();
    redirect($PAGE->url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

// Choices.
$type = (string) get_config($c, 'upgradetype') ?: 'minor';
$coretypes = [];
foreach (['minor', 'minorplus', 'major', 'plugins'] as $t) {
    $coretypes[] = [
        'value' => $t,
        'title' => get_string('plan_type_' . $t, $c),
        'desc' => get_string('plan_type_' . $t . '_desc', $c),
        'checked' => $type === $t,
        'pro' => $t === 'major',
        'disabled' => $t === 'major' && !$pro,
    ];
}
$compatmodes = [];
foreach (['disable', 'block', 'try'] as $m) {
    $compatmodes[] = ['value' => $m, 'label' => get_string('compatmode_' . $m, $c), 'selected' => compatibility::mode() === $m];
}
$strategy = get_config($c, 'corestrategy') === 'direct' ? 'direct' : 'stepwise';
$strategies = [];
foreach (['stepwise', 'direct'] as $s) {
    $strategies[] = [
        'value' => $s, 'title' => get_string('strategy_' . $s, $c), 'desc' => get_string('strategy_' . $s . '_desc', $c),
        'checked' => $strategy === $s, 'pro' => $pro,
    ];
}
$maxbranch = (int) get_config($c, 'maxbranch');
$maxbranches = [['value' => 0, 'label' => get_string('maxbranch_none', $c), 'selected' => !$maxbranch]];
foreach ([405, 500, 501, 502, 503] as $b) {
    if ($b >= environment::current_branch() && $b <= environment::MAX_BRANCH) {
        $maxbranches[] = [
            'value' => $b, 'label' => sprintf('Moodle %d.%d', intdiv($b, 100), $b % 100), 'selected' => $maxbranch === $b,
        ];
    }
}
$minage = (int) get_config($c, 'minage');
$minages = [];
foreach ([0, 1, 3, 7, 14, 30] as $d) {
    $minages[] = ['value' => $d, 'label' => $d ? get_string('numdays', 'moodle', $d) : get_string('minage_none', $c),
        'selected' => $minage === $d];
}

// Next runs.
$preview = [];
$format = get_string('strftimedaydatetime', 'langconfig');
if (schedule::is_auto()) {
    $slot = time();
    if (schedule::due('core', $slot)) {
        // A slot was missed (e.g. cron did not run): it is caught up with the next cron run.
        $what = get_string(schedule::separate_plugins() ? 'preview_core' : 'preview_all', $c);
        $preview[] = get_string('nextcron', $c) . ' – ' . $what;
    }
    for ($i = 0; $i < 3; $i++) {
        $slot = schedule::next_slot(schedule::config('core'), $slot);
        if ($slot === null) {
            break;
        }
        $what = get_string(schedule::separate_plugins() ? 'preview_core' : 'preview_all', $c);
        $preview[] = userdate($slot, $format) . ' – ' . $what;
    }
    if (schedule::separate_plugins()) {
        $slot = schedule::due('plugins') ? time() : schedule::next_slot(schedule::config('plugins'), time());
        if ($slot) {
            $when = schedule::due('plugins') ? get_string('nextcron', $c) : userdate($slot, $format);
            $preview[] = $when . ' – ' . get_string('preview_plugins', $c);
        }
    }
}

$context = [
    'action' => $PAGE->url->out(false),
    'sesskey' => sesskey(),
    'pro' => $pro,
    'protext' => get_string('plan_basic_fixed', $c),
    'fixedtime' => get_string('plan_fixedtime', $c, \core_date::get_server_timezone()),
    'coretypes' => $coretypes,
    'updateplugins' => (bool) get_config($c, 'updateplugins'),
    'compatmodes' => $compatmodes,
    'strategies' => $strategies,
    'maxbranches' => $maxbranches,
    'minages' => $minages,
    'auto' => schedule::is_auto(),
    'manual' => !schedule::is_auto(),
    'triggercli' => get_config($c, 'trigger') === 'cli',
    'clihelp' => get_string('trigger_cli_help', $c, environment::public_subdir() ? 'public/' : ''),
    'core' => ui::schedule_context('', schedule::config('core')),
    'pluginsown' => get_config($c, 'pluginschedule') === 'own',
    'plugins' => ui::schedule_context('p', schedule::config('plugins')),
    'preview' => $preview,
    'cron' => ui::cron_state(),
];

ui::form_toggles('local-autoupdate-plan');
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', $c));
echo ui::navigation('plan');
echo $OUTPUT->render_from_template('local_autoupdate/plan', $context);
echo $OUTPUT->footer();
