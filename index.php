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
 * Overview page: state of the site, available updates, manual update, history.
 *
 * The page never waits for download.moodle.org: if the update information is old, it is
 * fetched in the background (check_ajax.php) and the page updates itself.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_autoupdate\local\updater;
use local_autoupdate\output\overview;
use local_autoupdate\output\ui;

admin_externalpage_setup('local_autoupdate');

$c = 'local_autoupdate';
$action = optional_param('action', '', PARAM_ALPHA);
$pageurl = new moodle_url('/local/autoupdate/index.php');

if ($action === 'check') {
    require_sesskey();
    // Fetching update information and querying the Marketplace for every additional plugin can take a while.
    core_php_time_limit::raise(300);
    updater::plan(true);
    redirect($pageurl, get_string('checkdone', $c), null, \core\output\notification::NOTIFY_SUCCESS);
}

if ($action === 'update') {
    require_sesskey();
    if (!optional_param('confirm', 0, PARAM_BOOL)) {
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(
            get_string('update_confirm', $c),
            new moodle_url($pageurl, ['action' => 'update', 'confirm' => 1, 'sesskey' => sesskey()]),
            $pageurl
        );
        echo $OUTPUT->footer();
        exit;
    }
    if ($active = updater::active_job()) {
        redirect($pageurl, get_string('alreadyrunning', $c, $active['id']), null, \core\output\notification::NOTIFY_ERROR);
    }
    $jobid = updater::queue('update');
    redirect(
        new moodle_url('/local/autoupdate/progress.php', ['job' => $jobid]),
        get_string('queued', $c),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$plan = updater::plan(false);
$checking = overview::needs_check($plan);

$PAGE->requires->js_amd_inline('
(function() {
    var root = document.getElementById("local-autoupdate-overview");
    if (!root) {
        return;
    }
    var running = false;
    var check = function() {
        if (running) {
            return;
        }
        running = true;
        var state = root.querySelector("[data-region=\'checkstate\']");
        var updates = root.querySelector("[data-region=\'updates\']");
        if (state) {
            state.innerHTML = ' . json_encode($OUTPUT->pix_icon('i/loading', '') . ' ' . get_string('checking', $c)) . ';
        }
        var body = new URLSearchParams();
        body.append("sesskey", root.dataset.sesskey);
        fetch(root.dataset.checkurl, {method: "POST", body: body, credentials: "same-origin"})
            .then(function(response) {
                if (!response.ok) {
                    throw new Error(response.status);
                }
                return response.json();
            })
            .then(function(data) {
                if (!data || !data.hero) {
                    throw new Error("invalid");
                }
                root.querySelector("[data-region=\'hero\']").innerHTML = data.hero;
                updates.innerHTML = data.updates;
            })
            .catch(function() {
                if (state) {
                    state.textContent = ' . json_encode(get_string('checkfailed', $c)) . ';
                }
            })
            .finally(function() {
                running = false;
            });
    };
    root.addEventListener("click", function(e) {
        var button = e.target.closest("[data-action=\'local-autoupdate-check\']");
        if (button) {
            e.preventDefault();
            check();
        }
    });
    if (root.dataset.checking === "1") {
        check();
    }
})();
');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', $c));
echo ui::navigation('status');
echo ui::edition_notices();
echo overview::render($plan, $checking, optional_param('history', '', PARAM_ALPHA) === 'all');
echo $OUTPUT->footer();
