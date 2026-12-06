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
 * Code of plugins that an update disabled: download as ZIP (manual installation attempt) or delete.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/filelib.php');

use local_autoupdate\output\overview;

admin_externalpage_setup('local_autoupdate');
require_sesskey();

$c = 'local_autoupdate';
$component = required_param('component', PARAM_COMPONENT);
$action = required_param('action', PARAM_ALPHA);
$confirm = optional_param('confirm', 0, PARAM_BOOL);
$back = new moodle_url('/local/autoupdate/index.php');

$dirs = overview::setaside_dirs();
if (!isset($dirs[$component])) {
    redirect($back, get_string('disabledplugins_notfound', $c), null, \core\output\notification::NOTIFY_ERROR);
}
$dir = $dirs[$component];

if ($action === 'download') {
    // The ZIP has the layout Moodle's plugin installer expects: one folder named like the plugin.
    [, $name] = core_component::normalize_component($component);
    $zipfile = make_request_directory() . '/' . $component . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipfile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new moodle_exception('zipcreatefailed', $c);
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    $zip->addEmptyDir($name);
    foreach ($items as $item) {
        $rel = $name . '/' . substr($item->getPathname(), strlen($dir) + 1);
        if ($item->isLink()) {
            continue;
        }
        if ($item->isDir()) {
            $zip->addEmptyDir($rel);
        } else {
            $zip->addFile($item->getPathname(), $rel);
        }
    }
    $zip->close();
    send_temp_file($zipfile, $component . '.zip');
}

if ($action === 'delete') {
    if (!$confirm) {
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(
            get_string('disabledplugins_deleteconfirm', $c, $component),
            new moodle_url('/local/autoupdate/plugincode.php', [
                'component' => $component, 'action' => 'delete', 'confirm' => 1, 'sesskey' => sesskey(),
            ]),
            $back
        );
        echo $OUTPUT->footer();
        exit;
    }
    // All kept copies of this plugin (from several updates).
    foreach (glob(\local_autoupdate\local\environment::workdir() . '/setaside/*/' . $component, GLOB_ONLYDIR) ?: [] as $copy) {
        remove_dir($copy);
        @rmdir(dirname($copy));
    }
    redirect($back, get_string('disabledplugins_deleted', $c, $component), null, \core\output\notification::NOTIFY_SUCCESS);
}

throw new moodle_exception('invalidparameter', 'debug');
