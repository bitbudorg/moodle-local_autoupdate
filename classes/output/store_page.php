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

use local_autoupdate\local\backup_manager;
use local_autoupdate\local\environment;
use local_autoupdate\local\license;
use local_autoupdate\local\updater;
use moodle_url;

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
            $msg = $OUTPUT->render_from_template('local_autoupdate/store_confirm', [
                'message' => get_string($action === 'restore' ? 'rollback_confirm' : 'delete_confirm', $c, $a),
                'restore' => $action === 'restore',
                'nodataroot' => $action === 'restore' && empty($backup['dataroot']),
            ]);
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
        return $OUTPUT->render_from_template('local_autoupdate/active_notice', [
            'text' => get_string('activejob', self::C, (object) [
                'id' => $active['id'], 'step' => get_string('step_' . ($active['step'] ?: 'start'), self::C),
            ]),
            'url' => (new moodle_url('/local/autoupdate/progress.php', ['job' => $active['id']]))->out(false),
        ]);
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
        $root = environment::install_root();
        $rows = [];
        foreach (backup_manager::list($store) as $b) {
            $status = $b['status'] ?? 'incomplete';
            $contents = [get_string('content_db', $c), get_string('content_code', $c)];
            if (!empty($b['dataroot'])) {
                $contents[] = get_string('content_dataroot', $c);
            }
            $actions = [];
            if ($status === 'complete' && ($b['installroot'] ?? '') === $root && !$active) {
                $actions[] = ['action' => 'restore', 'label' => get_string('restore', $c), 'primary' => true];
            }
            if ($store === backup_manager::BACKUP || !empty($b['protected']) || license::is_pro()) {
                $toggle = empty($b['protected']) ? 'protect' : 'unprotect';
                $actions[] = ['action' => $toggle, 'label' => get_string($toggle, $c), 'primary' => false];
            }
            $actions[] = ['action' => 'delete', 'label' => get_string('delete', $c), 'primary' => false];
            $origin = str_replace('-', '', $b['origin'] ?? 'preupdate');
            $rows[] = [
                'id' => $b['id'],
                'created' => userdate($b['created'], get_string('strftimedatetimeshort', 'langconfig')),
                'release' => $b['release'] ?? '?',
                'origin' => get_string_manager()->string_exists('origin_' . $origin, $c) ? get_string('origin_' . $origin, $c)
                    : $origin,
                'contents' => implode(', ', $contents),
                'size' => $b['size'] ? display_size($b['size']) : '–',
                'complete' => $status === 'complete',
                'status' => get_string('bstatus_' . $status, $c),
                'failedrun' => !empty($b['failedrun']),
                'protected' => !empty($b['protected']),
                'dbmethod' => !empty($b['dbmethod'])
                    ? get_string('dbmethod_' . ($b['dbmethod'] === 'php' ? 'php' : 'tool'), $c, $b['dbmethod']) : '',
                'actions' => $actions,
            ];
        }
        return $OUTPUT->render_from_template('local_autoupdate/store_table', [
            'title' => $title,
            'empty' => $empty,
            'hasrows' => (bool) $rows,
            'rows' => $rows,
            'actionurl' => $pageurl->out_omit_querystring(),
            'sesskey' => sesskey(),
        ]);
    }
}
