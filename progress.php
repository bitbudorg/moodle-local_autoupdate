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
 * The page keeps working while the site is in maintenance mode: it polls progress_ajax.php,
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
    'jobtype_update', 'jobtype_rollback',
    ] as $key
) {
    $strings[$key] = get_string($key, $c);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', $c));
echo ui::navigation('status');

$type = get_string('jobtype_' . ($status['type'] ?? 'update'), $c);
echo $OUTPUT->heading(get_string('progress_heading', $c, (object) ['type' => $type, 'id' => s($id)]), 3);
echo html_writer::div(get_string('progress_intro', $c), 'text-muted mb-3');

echo html_writer::start_div('', ['id' => 'local-autoupdate-progress-ui']);
echo html_writer::div('', 'alert alert-info', ['data-region' => 'state', 'role' => 'status', 'aria-live' => 'polite']);
echo html_writer::div(
    html_writer::div('', 'progress-bar', [
        'data-region' => 'bar', 'role' => 'progressbar', 'style' => 'width: 0%',
        'aria-valuemin' => 0, 'aria-valuemax' => 100, 'aria-valuenow' => 0,
    ]),
    'progress mb-2',
    ['style' => 'height: 1.5rem;']
);
echo html_writer::div('', 'small text-muted mb-3', ['data-region' => 'elapsed']);
echo html_writer::tag('ol', '', ['class' => 'list-group list-group-numbered mb-3', 'data-region' => 'steps']);
echo html_writer::tag('h4', get_string('log', $c));
echo html_writer::tag('pre', '', [
    'data-region' => 'log', 'class' => 'border p-2 bg-light',
    'style' => 'max-height: 24em; overflow: auto; font-size: 0.8em; white-space: pre-wrap;',
]);
echo html_writer::end_div();
echo html_writer::div(html_writer::link(new moodle_url('/local/autoupdate/index.php'), get_string('backtooverview', $c)), 'mt-3');

$config = [
    'url' => (new moodle_url(
        '/local/autoupdate/progress_ajax.php',
        ['job' => $id, 'token' => updater::view_token($id)]
    ))->out(false),
    'status' => $status,
    'log' => updater::log_tail($id, 15),
    'strings' => $strings,
];
$PAGE->requires->js_amd_inline('
(function(config) {
    var root = document.getElementById("local-autoupdate-progress-ui");
    var region = function(name) {
        return root.querySelector("[data-region=\'" + name + "\']");
    };
    var str = config.strings;
    var finalstates = ["success", "rolledback", "rollbackfailed", "failed", "aborted", "noupdates"];
    var classes = {success: "alert-success", rolledback: "alert-warning", rollbackfailed: "alert-danger",
        failed: "alert-danger", aborted: "alert-secondary", noupdates: "alert-secondary"};
    var last = config.status;

    var render = function(status, log, note) {
        last = status;
        var steps = status.steps || [];
        var done = status.stepsdone || [];
        var pos = steps.indexOf(status.step);
        var percent = (pos >= 0 && steps.length > 1) ? Math.round(100 * pos / (steps.length - 1)) : 0;
        var final = finalstates.indexOf(status.state) >= 0;
        if (final) {
            percent = 100;
        }
        var bar = region("bar");
        bar.style.width = percent + "%";
        bar.setAttribute("aria-valuenow", percent);
        bar.textContent = percent + " %";
        bar.className = "progress-bar" + (final ? "" : " progress-bar-striped progress-bar-animated")
            + (status.state === "success" ? " bg-success" : "")
            + (["rolledback"].indexOf(status.state) >= 0 ? " bg-warning" : "")
            + (["rollbackfailed", "failed"].indexOf(status.state) >= 0 ? " bg-danger" : "");

        var state = region("state");
        var text = str["state_" + status.state] || status.state;
        if (status.state === "queued") {
            text = str.progress_queued;
        } else if (!final && status.step) {
            text = (str["step_" + status.step] || status.step) + " …";
        }
        if (final && status.message) {
            text += " – " + status.message;
        }
        if (note) {
            text += " " + note;
        }
        state.textContent = text;
        state.className = "alert " + (classes[status.state] || "alert-info");

        var list = region("steps");
        list.innerHTML = "";
        steps.forEach(function(step) {
            var li = document.createElement("li");
            var isdone = done.indexOf(step) >= 0 || (final && step === "done");
            var current = step === status.step && !final;
            li.className = "list-group-item" + (current ? " active" : "") + (isdone ? " text-success" : "")
                + (!isdone && !current ? " text-muted" : "");
            li.textContent = (isdone ? "✓ " : (current ? "▶ " : "")) + (str["step_" + step] || step);
            list.appendChild(li);
        });

        if (status.started) {
            var end = status.finished || Math.floor(Date.now() / 1000);
            var secs = Math.max(0, end - status.started);
            region("elapsed").textContent = (final ? str.progress_finished : str.progress_elapsed) + " "
                + Math.floor(secs / 60) + ":" + ("0" + (secs % 60)).slice(-2) + " min";
        }
        if (typeof log === "string") {
            var pre = region("log");
            pre.textContent = log || "-";
            pre.scrollTop = pre.scrollHeight;
        }
        return final;
    };

    var schedule = function() {
        window.setTimeout(poll, 3000);
    };
    var poll = function() {
        fetch(config.url, {credentials: "same-origin", cache: "no-store"}).then(function(response) {
            if (response.status === 503) {
                // Maintenance mode: Moodle returns the maintenance page with the embedded progress data.
                return response.text().then(function(html) {
                    var doc = new DOMParser().parseFromString(html, "text/html");
                    var data = doc.getElementById("local-autoupdate-progress");
                    if (!data) {
                        render(last, null, str.progress_maintenance);
                        return false;
                    }
                    var p = JSON.parse(data.textContent);
                    var status = Object.assign({}, last, p);
                    return render(status, null, str.progress_maintenance);
                });
            }
            if (!response.ok) {
                throw new Error(response.status);
            }
            return response.json().then(function(json) {
                if (!json || !json.status) {
                    throw new Error("invalid");
                }
                var final = render(json.status, json.log, "");
                if (final && !json.loggedin) {
                    var note = document.createElement("div");
                    note.className = "alert alert-info mt-2";
                    note.textContent = str.progress_relogin;
                    if (!root.querySelector(".local-autoupdate-relogin")) {
                        note.classList.add("local-autoupdate-relogin");
                        region("state").after(note);
                    }
                }
                return final;
            });
        }).then(function(final) {
            if (!final) {
                schedule();
            }
        }).catch(function() {
            // While the code is being replaced the server cannot answer for a moment.
            render(last, null, str.progress_offline);
            schedule();
        });
    };

    if (!render(config.status, config.log, "")) {
        schedule();
    }
})(' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');
');

echo $OUTPUT->footer();
