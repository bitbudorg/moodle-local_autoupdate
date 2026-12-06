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
 * Built-in directory synchronisation in pure PHP, used when rsync is not available.
 *
 * Behaves like "rsync -a --delete [--link-dest=DIR]" for local directories: only files whose size
 * or modification time differ are copied, files missing in the source are deleted, and with a
 * link directory unchanged files become hard links to an earlier copy. Excluded paths are neither
 * copied nor deleted.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This file is part of the standalone runner, which runs without Moodle.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

/**
 * Built-in directory synchronisation.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_autoupdate_filesync {
    /** @var string[] excluded paths relative to the source root */
    private $excludes = [];

    /** @var string|null earlier copy for hard links */
    private $linkdest = null;

    /** @var bool whether owners can be set (running as root) */
    private $asroot = false;

    /** @var array statistics */
    private $stats = ['copied' => 0, 'linked' => 0, 'unchanged' => 0, 'deleted' => 0, 'bytes' => 0];

    /**
     * Synchronise $src into $dest.
     *
     * @param string $src source directory
     * @param string $dest target directory (created if missing)
     * @param string[] $excludes paths relative to $src that are skipped (with their contents)
     * @param string|null $linkdest unchanged files are hard links to this earlier copy
     * @return array statistics: copied, linked, unchanged, deleted, bytes
     */
    public static function sync(string $src, string $dest, array $excludes = [], ?string $linkdest = null): array {
        $sync = new self();
        $sync->excludes = array_values(array_filter(array_map(function ($rel) {
            return trim(str_replace('\\', '/', (string) $rel), '/');
        }, $excludes), 'strlen'));
        $sync->linkdest = ($linkdest !== null && is_dir($linkdest)) ? rtrim($linkdest, '/') : null;
        $sync->asroot = function_exists('posix_geteuid') && posix_geteuid() === 0;
        $src = rtrim($src, '/');
        $dest = rtrim($dest, '/');
        if (!is_dir($src)) {
            throw new RuntimeException('Not a directory: ' . $src);
        }
        if (!is_dir($dest) && !@mkdir($dest, 0750, true)) {
            throw new RuntimeException('Cannot create ' . $dest);
        }
        $sync->directory($src, $dest, '');
        return $sync->stats;
    }

    /**
     * Whether a relative path is excluded.
     *
     * @param string $rel
     * @return bool
     */
    private function excluded(string $rel): bool {
        foreach ($this->excludes as $ex) {
            if ($rel === $ex || strpos($rel, $ex . '/') === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Synchronise one directory level and descend. Directories are processed with an explicit
     * stack, so deep trees do not exhaust the PHP call stack.
     *
     * @param string $srcroot
     * @param string $destroot
     * @param string $start relative path to start with ('' = root)
     * @return void
     */
    private function directory(string $srcroot, string $destroot, string $start): void {
        $stack = [$start];
        $finish = [];
        while ($stack) {
            $rel = array_pop($stack);
            $srcdir = $srcroot . ($rel === '' ? '' : '/' . $rel);
            $destdir = $destroot . ($rel === '' ? '' : '/' . $rel);
            $names = @scandir($srcdir);
            if ($names === false) {
                throw new RuntimeException('Cannot read directory ' . $srcdir);
            }
            $present = [];
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $childrel = $rel === '' ? $name : $rel . '/' . $name;
                if ($this->excluded($childrel)) {
                    continue;
                }
                $present[$name] = true;
                $s = $srcdir . '/' . $name;
                $d = $destdir . '/' . $name;
                $st = @lstat($s);
                if ($st === false) {
                    // Vanished in the meantime (live site): treat as deleted.
                    unset($present[$name]);
                    continue;
                }
                $type = $st['mode'] & 0170000;
                if ($type === 0040000) {
                    $this->make_dir($d, $st);
                    $stack[] = $childrel;
                    $finish[] = [$d, $st];
                } else if ($type === 0120000) {
                    $this->symlink($s, $d, $st);
                } else if ($type === 0100000) {
                    $this->file($s, $d, $st, $childrel);
                }
                // Sockets, FIFOs and devices are skipped, as tar and Moodle do not need them.
            }
            $this->delete_extra($destdir, $rel, $present);
        }
        // Directory modes and times last, after their contents were written (newest first).
        foreach (array_reverse($finish) as [$d, $st]) {
            @chmod($d, $st['mode'] & 07777);
            @touch($d, $st['mtime']);
            $this->owner($d, $st, false);
        }
    }

    /**
     * Make sure a directory exists at $d (replacing a file or link of the same name).
     *
     * @param string $d
     * @param array $st lstat of the source
     * @return void
     */
    private function make_dir(string $d, array $st): void {
        if (is_link($d) || (file_exists($d) && !is_dir($d))) {
            $this->remove($d);
        }
        if (!is_dir($d) && !@mkdir($d, 0700)) {
            throw new RuntimeException('Cannot create directory ' . $d);
        }
        // Writable for us while the contents are copied; the real mode is set at the end.
        @chmod($d, ($st['mode'] & 07777) | 0700);
    }

    /**
     * Copy a symbolic link.
     *
     * @param string $s
     * @param string $d
     * @param array $st
     * @return void
     */
    private function symlink(string $s, string $d, array $st): void {
        $target = @readlink($s);
        if ($target === false) {
            return;
        }
        if (is_link($d) && @readlink($d) === $target) {
            $this->stats['unchanged']++;
            return;
        }
        if (is_link($d) || file_exists($d)) {
            $this->remove($d);
        }
        if (!@symlink($target, $d)) {
            throw new RuntimeException('Cannot create symbolic link ' . $d);
        }
        $this->owner($d, $st, true);
        $this->stats['copied']++;
    }

    /**
     * Copy a regular file if it differs (size or modification time), or hard link it to the
     * earlier copy.
     *
     * @param string $s
     * @param string $d
     * @param array $st lstat of the source
     * @param string $rel
     * @return void
     */
    private function file(string $s, string $d, array $st, string $rel): void {
        $dst = @lstat($d);
        $samefile = $dst !== false && ($dst['mode'] & 0170000) === 0100000
            && $dst['size'] === $st['size'] && $dst['mtime'] === $st['mtime'];
        if ($samefile) {
            if ($this->same_attributes($dst, $st)) {
                $this->stats['unchanged']++;
                return;
            }
            if ($dst['nlink'] < 2) {
                // Same content, only mode or owner changed: fix in place.
                @chmod($d, $st['mode'] & 07777);
                $this->owner($d, $st, false);
                $this->stats['unchanged']++;
                return;
            }
            // A hard link shared with another copy must not be changed: write a new file below.
        }
        if ($this->linkdest !== null) {
            $l = $this->linkdest . '/' . $rel;
            $lst = @lstat($l);
            $linkable = $lst !== false && ($lst['mode'] & 0170000) === 0100000 && $lst['size'] === $st['size']
                && $lst['mtime'] === $st['mtime'] && $this->same_attributes($lst, $st);
            if ($linkable) {
                if ($dst !== false) {
                    $this->remove($d);
                }
                if (@link($l, $d)) {
                    $this->stats['linked']++;
                    return;
                }
                // Hard links not possible (other file system, protected_hardlinks): copy instead.
                $dst = false;
            }
        }
        $tmp = dirname($d) . '/.~la_sync.' . getmypid() . '.' . basename($d);
        $in = @fopen($s, 'rb');
        if ($in === false) {
            if (!file_exists($s)) {
                // Deleted on the live site while copying.
                return;
            }
            throw new RuntimeException('Cannot read ' . $s);
        }
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException('Cannot write ' . $tmp);
        }
        $bytes = stream_copy_to_stream($in, $out);
        fclose($in);
        if ($bytes === false || !fclose($out)) {
            @unlink($tmp);
            throw new RuntimeException('Copying failed: ' . $s);
        }
        @chmod($tmp, $st['mode'] & 07777);
        @touch($tmp, $st['mtime']);
        $this->owner($tmp, $st, false);
        if ($dst !== false && is_dir($d) && !is_link($d)) {
            $this->remove($d);
        }
        // Rename replaces the directory entry: other hard links to the old file keep their content.
        if (!@rename($tmp, $d)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot replace ' . $d);
        }
        $this->stats['copied']++;
        $this->stats['bytes'] += (int) $bytes;
    }

    /**
     * Whether mode (and, as root, owner and group) are the same.
     *
     * @param array $a
     * @param array $b
     * @return bool
     */
    private function same_attributes(array $a, array $b): bool {
        if (($a['mode'] & 07777) !== ($b['mode'] & 07777)) {
            return false;
        }
        return !$this->asroot || ($a['uid'] === $b['uid'] && $a['gid'] === $b['gid']);
    }

    /**
     * Set owner and group like the source (only possible as root; numeric ids).
     *
     * @param string $path
     * @param array $st
     * @param bool $islink
     * @return void
     */
    private function owner(string $path, array $st, bool $islink): void {
        if (!$this->asroot) {
            return;
        }
        if ($islink) {
            @lchown($path, $st['uid']);
            @lchgrp($path, $st['gid']);
        } else {
            @chown($path, $st['uid']);
            @chgrp($path, $st['gid']);
        }
    }

    /**
     * Delete entries of a target directory that are not in the source (excluded ones stay).
     *
     * @param string $destdir
     * @param string $rel
     * @param array $present names present in the source
     * @return void
     */
    private function delete_extra(string $destdir, string $rel, array $present): void {
        $names = @scandir($destdir);
        if ($names === false) {
            return;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || isset($present[$name])) {
                continue;
            }
            $childrel = $rel === '' ? $name : $rel . '/' . $name;
            if ($this->excluded($childrel)) {
                continue;
            }
            $this->remove($destdir . '/' . $name);
            $this->stats['deleted']++;
        }
    }

    /**
     * Remove a file, link or directory tree (links are never followed).
     *
     * @param string $path
     * @return void
     */
    private function remove(string $path): void {
        if (is_link($path) || !is_dir($path)) {
            if (!@unlink($path) && (is_link($path) || file_exists($path))) {
                throw new RuntimeException('Cannot delete ' . $path);
            }
            return;
        }
        @chmod($path, 0700);
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $this->remove($path . '/' . $name);
            }
        }
        if (!@rmdir($path)) {
            throw new RuntimeException('Cannot delete ' . $path);
        }
    }
}
