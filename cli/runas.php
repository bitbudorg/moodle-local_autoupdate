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
 * Protection against CLI scripts started as root.
 *
 * Moodle writes caches, sessions and temporary files into moodledata while it boots. When a
 * CLI script is started as root, these files belong to root and the web server answers with
 * errors (403/500) afterwards. Included before config.php, this file restarts the script as
 * the owner of the Moodle code (normally the web server user).
 *
 * update.php and rollback.php define LOCAL_AUTOUPDATE_KEEP_ROOT: they stay root, because only
 * root can correct owners and permissions in the code directory during the update. As for
 * scripts that cannot be restarted, the files that Moodle writes into moodledata while the
 * script runs are handed back to the owner of moodledata when it ends.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
// Justification: this file must run before config.php, so MOODLE_INTERNAL cannot be checked.

if (
    PHP_SAPI === 'cli' && function_exists('posix_geteuid') && posix_geteuid() === 0
        && !getenv('LOCAL_AUTOUPDATE_NO_RUNAS')
) {
    (static function (): void {
        // The directory that contains the plugin types: dirroot (public/ from Moodle 5.1 on).
        $stat = @stat(dirname(__DIR__, 3) . '/version.php');
        $pw = ($stat && $stat['uid'] !== 0 && function_exists('posix_getpwuid')) ? posix_getpwuid($stat['uid']) : false;
        $runuser = '';
        foreach (['/usr/sbin/runuser', '/sbin/runuser', '/usr/bin/runuser'] as $candidate) {
            if (is_executable($candidate)) {
                $runuser = $candidate;
                break;
            }
        }
        if (defined('LOCAL_AUTOUPDATE_KEEP_ROOT')) {
            $pw = false;
        }
        if ($pw && $runuser !== '' && function_exists('pcntl_exec')) {
            fwrite(STDERR, "Running as root: restarting as user '{$pw['name']}', the owner of the Moodle code.\n");
            putenv('LOCAL_AUTOUPDATE_NO_RUNAS=1');
            $args = array_merge(['-u', $pw['name'], '--', PHP_BINARY], $_SERVER['argv']);
            pcntl_exec($runuser, $args);
            fwrite(STDERR, "Restart failed, continuing as root.\n");
        }
        if ($pw && $runuser !== '' && !function_exists('pcntl_exec')) {
            putenv('LOCAL_AUTOUPDATE_NO_RUNAS=1');
            $cmd = escapeshellarg($runuser) . ' -u ' . escapeshellarg($pw['name']) . ' -- ' . escapeshellarg(PHP_BINARY);
            foreach ($_SERVER['argv'] as $arg) {
                $cmd .= ' ' . escapeshellarg($arg);
            }
            fwrite(STDERR, "Running as root: restarting as user '{$pw['name']}', the owner of the Moodle code.\n");
            passthru($cmd, $rc);
            exit($rc);
        }
        // Still root: give the files Moodle wrote into moodledata back to the owner of moodledata.
        register_shutdown_function(static function (): void {
            global $CFG;
            if (empty($CFG->dataroot) || !is_dir($CFG->dataroot)) {
                return;
            }
            $owner = @stat($CFG->dataroot);
            if (!$owner || $owner['uid'] === 0) {
                return;
            }
            $fix = static function (string $path) use ($owner): void {
                if (!is_link($path) && @fileowner($path) === 0) {
                    @chown($path, $owner['uid']);
                    @chgrp($path, $owner['gid']);
                }
            };
            // Only the directories Moodle writes while it runs - never the file pool (filedir).
            $dirs = ['cache', 'localcache', 'temp', 'sessions', 'lock', 'muc', 'lang', 'trashdir', 'local_autoupdate'];
            foreach (scandir($CFG->dataroot) ?: [] as $entry) {
                $path = $CFG->dataroot . '/' . $entry;
                if ($entry === '.' || $entry === '..' || (is_dir($path) && !in_array($entry, $dirs, true))) {
                    continue;
                }
                $fix($path);
                if (is_dir($path) && !is_link($path)) {
                    $items = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::SELF_FIRST,
                        RecursiveIteratorIterator::CATCH_GET_CHILD
                    );
                    foreach ($items as $item) {
                        $fix($item->getPathname());
                    }
                }
            }
        });
    })();
}
