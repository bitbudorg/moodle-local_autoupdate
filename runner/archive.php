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
 * Built-in directory archive in pure PHP (ZipArchive), used when tar is not available.
 *
 * File modes and symbolic links are stored in the Unix attributes of the ZIP entries and
 * restored on extraction. The archive can also be unpacked by hand with "unzip".
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This file is part of the standalone runner, which runs without Moodle.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

/**
 * Built-in directory archive.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_autoupdate_archive {
    /** @var int Files added before the archive is written and reopened (limits open file handles). */
    private const FLUSH_EVERY = 2000;

    /** @var int Unix file type bits of a symbolic link. */
    private const S_IFLNK = 0120000;

    /** @var int Unix file type bits of a directory. */
    private const S_IFDIR = 0040000;

    /** @var int Unix file type bits of a regular file. */
    private const S_IFREG = 0100000;

    /**
     * Archive the contents of a directory.
     *
     * @param string $dir directory to archive
     * @param string $file target .zip
     * @param string[] $excludes paths relative to $dir that are skipped (with their contents)
     * @return int number of entries
     */
    public static function create(string $dir, string $file, array $excludes = []): int {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('PHP extension zip is missing');
        }
        $part = $file . '.part';
        @unlink($part);
        $zip = new ZipArchive();
        if ($zip->open($part, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot create ' . $part);
        }
        $excludes = array_map(fn($e) => trim($e, '/'), $excludes);
        $items = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                function (SplFileInfo $item) use ($dir, $excludes) {
                    return !in_array(substr($item->getPathname(), strlen($dir) + 1), $excludes, true);
                }
            ),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $count = 0;
        $pending = 0;
        foreach ($items as $item) {
            $path = $item->getPathname();
            $name = substr($path, strlen($dir) + 1);
            $stat = lstat($path);
            $mode = $stat['mode'] & 07777;
            if ($item->isLink()) {
                $zip->addFromString($name, (string) readlink($path));
                $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (self::S_IFLNK | 0777) << 16);
            } else if ($item->isDir()) {
                $zip->addEmptyDir($name);
                $zip->setExternalAttributesName($name . '/', ZipArchive::OPSYS_UNIX, (self::S_IFDIR | $mode) << 16);
            } else {
                if (!$zip->addFile($path, $name)) {
                    throw new RuntimeException('Cannot add ' . $path);
                }
                $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (self::S_IFREG | $mode) << 16);
                $pending++;
            }
            $count++;
            if ($pending >= self::FLUSH_EVERY) {
                // ZipArchive opens the added files only when the archive is written.
                if (!$zip->close() || $zip->open($part) !== true) {
                    throw new RuntimeException('Writing ' . $part . ' failed (disk full?)');
                }
                $pending = 0;
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException('Writing ' . $part . ' failed (disk full?)');
        }
        if (!rename($part, $file)) {
            throw new RuntimeException('Cannot finish ' . $file);
        }
        return $count;
    }

    /**
     * Check that an archive can be read completely.
     *
     * @param string $file
     * @return void
     */
    public static function verify(string $file): void {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Archive ' . $file . ' is damaged');
        }
        $zip->close();
    }

    /**
     * Extract an archive created by create() into a directory, with modes and symbolic links.
     *
     * @param string $file
     * @param string $dir
     * @return void
     */
    public static function extract(string $file, string $dir): void {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Cannot open ' . $file);
        }
        $links = [];
        $modes = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (strpos($name, '..') !== false || $name[0] === '/') {
                throw new RuntimeException('Unsafe path in archive: ' . $name);
            }
            $opsys = 0;
            $attr = 0;
            $zip->getExternalAttributesIndex($i, $opsys, $attr);
            $unix = $opsys === ZipArchive::OPSYS_UNIX ? ($attr >> 16) & 0177777 : 0;
            if (($unix & 0170000) === self::S_IFLNK) {
                $links[rtrim($name, '/')] = (string) $zip->getFromIndex($i);
            } else if ($unix) {
                $modes[rtrim($name, '/')] = $unix & 07777;
            }
        }
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!isset($links[rtrim($name, '/')])) {
                $files[] = $name;
            }
        }
        if ($files && !$zip->extractTo($dir, $files)) {
            throw new RuntimeException('Cannot extract ' . $file);
        }
        $zip->close();
        foreach ($links as $name => $target) {
            @unlink($dir . '/' . $name);
            if (!@symlink($target, $dir . '/' . $name)) {
                throw new RuntimeException('Cannot create link ' . $name);
            }
        }
        // Directories last-to-first, so that a read-only directory does not block its contents.
        krsort($modes);
        foreach ($modes as $name => $mode) {
            @chmod($dir . '/' . $name, $mode);
        }
    }
}
