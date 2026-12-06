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
 * Requirements page: overall state (green/red) and all single checks.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_autoupdate\local\codecheck;
use local_autoupdate\local\requirements;
use local_autoupdate\output\ui;

admin_externalpage_setup('local_autoupdate_requirements');

$c = 'local_autoupdate';
$pageurl = new moodle_url('/local/autoupdate/requirements.php');
$refresh = optional_param('refresh', 0, PARAM_BOOL);
if ($refresh) {
    require_sesskey();
    // Recalculating the sizes runs "du" over the code and data directories.
    core_php_time_limit::raise(300);
}

$keep = optional_param_array('keep', [], PARAM_PATH);
if ($keep && confirm_sesskey()) {
    codecheck::keep($keep);
    redirect($pageurl, get_string('codeextra_kept', $c, count($keep)), null, \core\output\notification::NOTIFY_SUCCESS);
}
if (optional_param('buildref', 0, PARAM_BOOL) && confirm_sesskey()) {
    core_php_time_limit::raise(900);
    $error = codecheck::build_reference();
    redirect(
        $pageurl,
        $error ?? get_string('codeextra_refbuilt', $c),
        null,
        $error ? \core\output\notification::NOTIFY_ERROR : \core\output\notification::NOTIFY_SUCCESS
    );
}

$items = requirements::check($refresh);
$extra = codecheck::scan();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', $c));
echo ui::navigation('requirements');
echo ui::requirements_badge($items);

$groups = [];
foreach ($items as $item) {
    $groups[$item['group']][] = $item;
}
echo html_writer::start_div('local-autoupdate');
foreach ($groups as $group => $list) {
    echo html_writer::start_div('card la-section la-req-group');
    echo html_writer::start_div('card-body');
    echo html_writer::tag('h3', get_string('reqgroup_' . $group, $c), ['class' => 'la-section-title']);
    echo html_writer::start_tag('ul', ['class' => 'la-list']);
    foreach ($list as $item) {
        echo html_writer::tag(
            'li',
            html_writer::div(ui::icon($item['status']), 'la-req-status')
                . html_writer::div(s($item['name']), 'la-req-name')
                . html_writer::div(s($item['info']), 'la-req-info'),
            ['class' => 'la-list-item']
        );
    }
    echo html_writer::end_tag('ul');
    echo html_writer::end_div();
    echo html_writer::end_div();
}
echo $OUTPUT->render_from_template('local_autoupdate/codeextra', [
    'found' => $extra['state'] === 'found',
    'noref' => $extra['state'] === 'noref',
    'action' => $pageurl->out(false),
    'sesskey' => sesskey(),
    'items' => array_map(fn($rel) => ['path' => $rel, 'value' => rtrim($rel, '/')], $extra['items']),
    'more' => !empty($extra['more']),
    'approximate' => !empty($extra['approximate']),
    'release' => $extra['release'],
]);
echo html_writer::end_div();

echo $OUTPUT->single_button(
    new moodle_url($pageurl, ['refresh' => 1, 'sesskey' => sesskey()]),
    get_string('req_refresh', $c),
    'post'
);
echo html_writer::div(get_string('requirements_note', $c), 'text-muted small mt-3');
echo $OUTPUT->footer();
