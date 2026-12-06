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

namespace local_autoupdate\output;

use html_table;
use html_writer;
use local_autoupdate\local\backup_manager;
use local_autoupdate\local\environment;
use local_autoupdate\local\license;
use local_autoupdate\local\updater;
use moodle_url;
use single_button;

/**
 * List and actions of rollback points (rollback.php) and backups (backups.php).
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class store_page {
    /** @var string */
    private const C = 'local_autoupdate';

    /**
     * Handle restore, delete, protect and unprotect (with confirmation pages). Does not return
     * when an action was handled.
     *
     * @param string $store
     * @param moodle_url $pageurl
     * @return void
     */
    public static function handle_actions(string $store, moodle_url $pageurl): void {
        global $OUTPUT;
        $c = self::C;
        $action = optional_param('action', '', PARAM_ALPHA);
        $id = optional_param('id', '', PARAM_ALPHANUMEXT);
        $confirm = optional_param('confirm', 0, PARAM_BOOL);
        if (!in_array($action, ['restore', 'delete', 'protect', 'unprotect'], true) || $id === '') {
            return;
        }
        require_sesskey();
        $backup = backup_manager::get($id, $store);
        if (!$backup) {
            redirect($pageurl, get_string('backupnotfound', $c, $id), null, \core\output\notification::NOTIFY_ERROR);
        }
        $a = (object) ['id' => $id, 'release' => $backup['release'] ?? '?', 'date' => userdate($backup['created'])];

        if (in_array($action, ['restore', 'delete'], true) && !$confirm) {
            echo $OUTPUT->header();
            echo $OUTPUT->heading(get_string($action === 'restore' ? 'restore' : 'delete', $c));
            $msg = get_string($action === 'restore' ? 'rollback_confirm' : 'delete_confirm', $c, $a);
            if ($action === 'restore') {
                $msg .= html_writer::tag('p', get_string('rollback_warning', $c), ['class' => 'alert alert-danger mt-3']);
                if (empty($backup['dataroot'])) {
                    $msg .= html_writer::tag('p', get_string('rollback_nodataroot', $c), ['class' => 'alert alert-warning']);
                }
            }
            echo $OUTPUT->confirm(
                $msg,
                new moodle_url($pageurl, ['action' => $action, 'id' => $id, 'confirm' => 1, 'sesskey' => sesskey()]),
                $pageurl
            );
            echo $OUTPUT->footer();
            exit;
        }

        switch ($action) {
            case 'restore':
                if ($active = updater::active_job()) {
                    redirect(
                        $pageurl,
                        get_string('alreadyrunning', $c, $active['id']),
                        null,
                        \core\output\notification::NOTIFY_ERROR
                    );
                }
                $jobid = updater::queue('rollback', $id, $store);
                redirect(
                    new moodle_url('/local/autoupdate/progress.php', ['job' => $jobid]),
                    get_string('restore_queued', $c, $a),
                    null,
                    \core\output\notification::NOTIFY_SUCCESS
                );
                break;
            case 'delete':
                $ok = backup_manager::delete($id, $store);
                redirect(
                    $pageurl,
                    get_string($ok ? 'deleted' : 'deletefailed', $c, $a),
                    null,
                    $ok ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_ERROR
                );
                break;
            default:
                backup_manager::update_manifest($id, ['protected' => $action === 'protect'], $store);
                redirect($pageurl);
        }
    }

    /**
     * Notice about a running job.
     *
     * @return string HTML
     */
    public static function active_notice(): string {
        global $OUTPUT;
        $active = updater::active_job();
        if (!$active) {
            return '';
        }
        return $OUTPUT->notification(
            get_string('activejob', self::C, (object) [
                'id' => $active['id'], 'step' => get_string('step_' . ($active['step'] ?: 'start'), self::C),
            ]) . ' ' . html_writer::link(
                new moodle_url('/local/autoupdate/progress.php', ['job' => $active['id']]),
                get_string('progress_show', self::C),
                ['class' => 'btn btn-primary btn-sm ms-2']
            ),
            \core\output\notification::NOTIFY_WARNING,
            false
        );
    }

    /**
     * Card with the list of a store.
     *
     * @param string $store
     * @param moodle_url $pageurl
     * @param string $title
     * @param string $empty text when the list is empty
     * @return string HTML
     */
    public static function table(string $store, moodle_url $pageurl, string $title, string $empty): string {
        global $OUTPUT;
        $c = self::C;
        $active = updater::active_job();
        $entries = backup_manager::list($store);
        $html = html_writer::tag('h3', $title, ['class' => 'la-section-title']);
        if (!$entries) {
            $html .= html_writer::tag('p', $empty, ['class' => 'la-muted mb-0']);
            return html_writer::div(html_writer::div($html, 'card-body'), 'card la-section');
        }

        $t = new html_table();
        $t->attributes['class'] = 'table la-table';
        $t->head = [get_string('created', $c), get_string('release', $c), get_string('origin', $c), get_string('contents', $c),
            get_string('size'), get_string('state', $c), html_writer::span(get_string('actions'), 'sr-only visually-hidden')];
        $root = environment::install_root();
        foreach ($entries as $b) {
            $status = $b['status'] ?? 'incomplete';
            $contents = [get_string('content_db', $c), get_string('content_code', $c)];
            if (!empty($b['dataroot'])) {
                $contents[] = get_string('content_dataroot', $c);
            }
            $flags = [];
            if (!empty($b['failedrun'])) {
                $flags[] = html_writer::span(get_string('failedrun', $c), 'la-badge la-badge-warning');
            }
            if (!empty($b['protected'])) {
                $flags[] = html_writer::span(get_string('protected', $c), 'la-badge la-badge-info');
            }
            $buttons = [];
            if ($status === 'complete' && ($b['installroot'] ?? '') === $root && !$active) {
                $buttons[] = $OUTPUT->single_button(new moodle_url($pageurl, ['action' => 'restore', 'id' => $b['id'],
                    'sesskey' => sesskey()]), get_string('restore', $c), 'post', ['type' => single_button::BUTTON_PRIMARY]);
            }
            if ($store === backup_manager::BACKUP || !empty($b['protected']) || license::is_pro()) {
                $toggle = empty($b['protected']) ? 'protect' : 'unprotect';
                $buttons[] = $OUTPUT->single_button(new moodle_url($pageurl, ['action' => $toggle, 'id' => $b['id'],
                    'sesskey' => sesskey()]), get_string($toggle, $c), 'post');
            }
            $buttons[] = $OUTPUT->single_button(new moodle_url($pageurl, ['action' => 'delete', 'id' => $b['id'],
                'sesskey' => sesskey()]), get_string('delete', $c), 'post');

            $origin = str_replace('-', '', $b['origin'] ?? 'preupdate');
            $t->data[] = [
                userdate($b['created'], get_string('strftimedatetimeshort', 'langconfig'))
                    . html_writer::div(s($b['id']), 'small la-muted'),
                s($b['release'] ?? '?'),
                get_string_manager()->string_exists('origin_' . $origin, $c) ? get_string('origin_' . $origin, $c) : s($origin),
                implode(', ', $contents),
                $b['size'] ? display_size($b['size']) : '–',
                html_writer::span(
                    get_string('bstatus_' . $status, $c),
                    'la-badge la-badge-' . ($status === 'complete' ? 'ok' : 'error')
                )
                    . ' ' . implode(' ', $flags) . (!empty($b['dbmethod']) ? html_writer::div(get_string(
                        'dbmethod_' . ($b['dbmethod'] === 'php' ? 'php' : 'tool'),
                        $c,
                        $b['dbmethod']
                    ), 'la-muted small') : ''),
                html_writer::div(implode('', $buttons), 'la-hero-actions'),
            ];
        }
        $html .= html_writer::div(html_writer::table($t), 'table-responsive');
        return html_writer::div(html_writer::div($html, 'card-body'), 'card la-section');
    }
}
