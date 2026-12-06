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

namespace local_autoupdate\local;

/**
 * Finds files in the code directory that are neither part of Moodle nor of an installed plugin.
 *
 * A core update from the download package replaces the whole code directory; only config.php,
 * the installed plugins and the "files to keep" are taken over. Everything else (own scripts,
 * verification files, robots.txt ...) would be removed. To recognise such files, the plugin
 * compares the code directory with the file list ("reference") of the installed Moodle release:
 * it is written after every core update made by this plugin, or taken once from the official
 * download package of the installed release.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class codecheck {
    /** @var int most entries reported */
    public const MAXITEMS = 200;

    /** @var string[] never reported: generated or handled separately */
    private const SKIP = ['config.php', '.git', 'vendor', 'public/vendor', 'node_modules'];

    /**
     * Key of a Moodle version ("2024100716.00").
     *
     * @param string|float $version
     * @return string
     */
    public static function key($version): string {
        return number_format((float) $version, 2, '.', '');
    }

    /**
     * Directory of the reference lists.
     *
     * @return string
     */
    public static function dir(): string {
        return environment::workdir() . '/manifests';
    }

    /**
     * Metadata of the reference for the installed version, null if there is none.
     *
     * @return array|null ['version', 'release', 'source', 'approximate', 'created']
     */
    public static function reference_info(): ?array {
        global $CFG;
        $key = self::key($CFG->version);
        if (!is_file(self::dir() . '/' . $key . '.list.gz')) {
            return null;
        }
        $meta = json_decode((string) @file_get_contents(self::dir() . '/' . $key . '.json'), true);
        return is_array($meta) ? $meta : ['version' => $key, 'source' => '', 'approximate' => false, 'created' => 0];
    }

    /**
     * Load the reference list of the installed version.
     *
     * @return array|null [files => [rel => true], dirs => [rel => true]]
     */
    protected static function load_reference(): ?array {
        global $CFG;
        $file = self::dir() . '/' . self::key($CFG->version) . '.list.gz';
        $lines = @gzfile($file);
        if (!$lines) {
            return null;
        }
        $files = [];
        $dirs = [];
        foreach ($lines as $line) {
            $rel = rtrim($line, "\r\n");
            if ($rel === '') {
                continue;
            }
            $files[$rel] = true;
            for ($d = dirname($rel); $d !== '.' && $d !== '' && !isset($dirs[$d]); $d = dirname($d)) {
                $dirs[$d] = true;
            }
        }
        return ['files' => $files, 'dirs' => $dirs];
    }

    /**
     * Write a reference list from a Moodle download package.
     *
     * @param string $zipfile
     * @param bool $approximate the package is not exactly the installed build
     * @param string $source description (URL)
     * @return string|null version key of the package, null if it is no Moodle package
     */
    public static function store_from_package(string $zipfile, bool $approximate, string $source): ?string {
        $zip = new \ZipArchive();
        if ($zip->open($zipfile) !== true) {
            return null;
        }
        $version = null;
        $release = '';
        foreach (['moodle/version.php', 'moodle/public/version.php'] as $candidate) {
            $content = $zip->getFromName($candidate);
            if ($content !== false && preg_match('/\$version\s*=\s*([0-9.]+)/', $content, $m)) {
                $version = self::key($m[1]);
                if (preg_match('/\$release\s*=\s*[\'"]([^\'"]+)/', $content, $r)) {
                    $release = $r[1];
                }
                break;
            }
        }
        if ($version === null) {
            $zip->close();
            return null;
        }
        $paths = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (strpos($name, 'moodle/') !== 0 || substr($name, -1) === '/') {
                continue;
            }
            $paths[] = substr($name, 7);
        }
        $zip->close();
        self::write($version, $paths, ['release' => $release, 'source' => $source, 'approximate' => $approximate]);
        return $version;
    }

    /**
     * Store a reference list.
     *
     * @param string $key
     * @param string[] $paths file paths relative to the install root
     * @param array $meta
     * @return void
     */
    protected static function write(string $key, array $paths, array $meta): void {
        global $CFG;
        $dir = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, $CFG->directorypermissions ?? 02777, true);
        }
        sort($paths);
        file_put_contents($dir . '/' . $key . '.list.gz', gzencode(implode("\n", $paths) . "\n", 6));
        $meta = ['version' => $key, 'created' => time()] + $meta;
        file_put_contents($dir . '/' . $key . '.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        // Only the newest few lists are needed.
        $lists = glob($dir . '/*.list.gz') ?: [];
        usort($lists, fn($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($lists, 3) as $old) {
            @unlink($old);
            @unlink(substr($old, 0, -8) . '.json');
        }
        unset_config('codecheckcache', 'local_autoupdate');
    }

    /**
     * Download the official package of the installed release and keep its file list.
     *
     * For a weekly build ("+") the latest build of the branch is used if it is the installed
     * build, otherwise the release it is based on (then a few files added by weekly builds may
     * be reported, too).
     *
     * @return string|null error message, null on success
     */
    public static function build_reference(): ?string {
        global $CFG;
        set_config('codecheckattempt', time(), 'local_autoupdate');
        $parts = environment::parse_release((string) $CFG->release);
        if (!$parts) {
            return 'Unknown release ' . $CFG->release;
        }
        $branch = environment::current_branch();
        $semver = $parts[0] . '.' . $parts[1] . ($parts[2] ? '.' . $parts[2] : '');
        $base = 'https://download.moodle.org/download.php/direct/stable' . $branch . '/';
        $candidates = [];
        if (strpos((string) $CFG->release, '+') !== false) {
            $candidates[] = $base . 'moodle-latest-' . $branch . '.zip';
        }
        $candidates[] = $base . 'moodle-' . $semver . '.zip';
        $want = self::key($CFG->version);
        $error = null;
        foreach ($candidates as $i => $url) {
            $file = make_request_directory() . '/package.zip';
            $ok = download_file_content($url, null, null, false, 900, 30, false, $file);
            if (!$ok || !is_file($file) || filesize($file) < 1024 * 1024) {
                $error = get_string('downloadfailed', 'local_autoupdate', $url);
                continue;
            }
            $exact = self::peek_version($file) === $want;
            $last = $i === count($candidates) - 1;
            if (!$exact && !$last) {
                // The latest build is newer than the installed one: try the release instead.
                @unlink($file);
                continue;
            }
            $key = self::store_from_package($file, !$exact, $url);
            @unlink($file);
            if ($key === null) {
                $error = get_string('invalidpackage', 'local_autoupdate', $url);
                continue;
            }
            if ($key !== $want) {
                // Store it under the installed version: it is the closest list available.
                @rename(self::dir() . '/' . $key . '.list.gz', self::dir() . '/' . $want . '.list.gz');
                $meta = json_decode((string) file_get_contents(self::dir() . '/' . $key . '.json'), true) ?: [];
                @unlink(self::dir() . '/' . $key . '.json');
                $meta['version'] = $want;
                $meta['approximate'] = true;
                $json = json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                file_put_contents(self::dir() . '/' . $want . '.json', $json);
            }
            return null;
        }
        return $error;
    }

    /**
     * Version key in a package (without extracting it).
     *
     * @param string $zipfile
     * @return string|null
     */
    protected static function peek_version(string $zipfile): ?string {
        $zip = new \ZipArchive();
        if ($zip->open($zipfile) !== true) {
            return null;
        }
        $result = null;
        foreach (['moodle/version.php', 'moodle/public/version.php'] as $candidate) {
            $content = $zip->getFromName($candidate);
            if ($content !== false && preg_match('/\$version\s*=\s*([0-9.]+)/', $content, $m)) {
                $result = self::key($m[1]);
                break;
            }
        }
        $zip->close();
        return $result;
    }

    /**
     * Build the reference in the background (scheduled task) if it is missing: at most once a
     * day per version.
     *
     * @return void
     */
    public static function maybe_build(): void {
        if (environment::uses_git() || self::reference_info() !== null) {
            return;
        }
        $last = (int) get_config('local_autoupdate', 'codecheckattempt');
        if ($last > time() - DAYSECS) {
            return;
        }
        $error = self::build_reference();
        mtrace('local_autoupdate: reference list of the Moodle files ' . ($error === null ? 'created' : 'failed: ' . $error));
    }

    /**
     * Normalised "files to keep".
     *
     * @return string[]
     */
    public static function preserved(): array {
        $result = [];
        foreach (preg_split('/\R/', (string) get_config('local_autoupdate', 'preservepaths')) as $p) {
            $p = trim(str_replace('\\', '/', trim($p)), '/');
            if ($p !== '' && strpos($p, '..') === false) {
                $result[] = $p;
            }
        }
        return $result;
    }

    /**
     * Whether $rel is $path or inside it.
     *
     * @param string $rel
     * @param string[] $paths
     * @return bool
     */
    protected static function covered(string $rel, array $paths): bool {
        foreach ($paths as $p) {
            if ($rel === $p || strpos($rel, $p . '/') === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Files and directories that a core update would not take over (cached for six hours).
     *
     * @param bool $refresh scan again
     * @return array ['state' => git|noref|ok|found, 'items' => string[], 'more' => bool,
     *                'approximate' => bool, 'release' => string]
     */
    public static function scan(bool $refresh = false): array {
        global $CFG;
        if (environment::uses_git()) {
            return ['state' => 'git', 'items' => [], 'more' => false, 'approximate' => false, 'release' => ''];
        }
        $info = self::reference_info();
        if ($info === null) {
            return ['state' => 'noref', 'items' => [], 'more' => false, 'approximate' => false, 'release' => ''];
        }
        $key = self::key($CFG->version);
        $cached = json_decode((string) get_config('local_autoupdate', 'codecheckcache'), true);
        if (!$refresh && is_array($cached) && ($cached['key'] ?? '') === $key && ($cached['time'] ?? 0) > time() - 6 * HOURSECS) {
            $result = $cached['result'];
        } else {
            $result = self::walk();
            $cache = json_encode(['time' => time(), 'key' => $key, 'result' => $result]);
            set_config('codecheckcache', $cache, 'local_autoupdate');
        }
        // Entries added to the files to keep since the scan are no longer reported.
        $preserved = self::preserved();
        $result['items'] = array_values(array_filter($result['items'], fn($rel) => !self::covered(rtrim($rel, '/'), $preserved)));
        $result['state'] = $result['items'] ? 'found' : 'ok';
        $result['approximate'] = !empty($info['approximate']);
        $result['release'] = (string) ($info['release'] ?? '');
        return $result;
    }

    /**
     * Compare the code directory with the reference.
     *
     * @return array ['items' => string[], 'more' => bool]
     */
    protected static function walk(): array {
        global $CFG;
        $ref = self::load_reference();
        $root = environment::install_root();
        $realroot = realpath($root) ?: $root;
        $skip = array_merge(self::SKIP, self::preserved());
        foreach ([$CFG->dataroot, environment::workdir(), environment::backupdir(), environment::rollbackdir()] as $dir) {
            if (environment::is_inside($dir, $root)) {
                $skip[] = ltrim(substr(realpath($dir) ?: $dir, strlen($realroot)), '/');
            }
        }
        foreach (updater::plugin_dirs($root) as $plugin) {
            $skip[] = $plugin['path'];
        }
        $items = [];
        $more = false;
        $deadline = microtime(true) + 20;
        $filter = function (\SplFileInfo $current) use ($realroot, $ref, $skip, &$items, &$more, $deadline) {
            $rel = substr($current->getPathname(), strlen($realroot) + 1);
            if (self::covered($rel, $skip)) {
                return false;
            }
            $isdir = $current->isDir() && !$current->isLink();
            if ($isdir ? isset($ref['dirs'][$rel]) : isset($ref['files'][$rel])) {
                return true;
            }
            if (count($items) < self::MAXITEMS && microtime(true) < $deadline) {
                $items[] = $rel . ($isdir ? '/' : '');
            } else {
                $more = true;
            }
            // Unknown directories are reported as a whole.
            return false;
        };
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($realroot, \FilesystemIterator::SKIP_DOTS),
                    $filter
                ),
                \RecursiveIteratorIterator::SELF_FIRST,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iterator as $unused) {
                if (microtime(true) > $deadline) {
                    $more = true;
                    break;
                }
            }
        } catch (\Throwable $e) {
            $more = true;
        }
        sort($items);
        return ['items' => $items, 'more' => $more];
    }

    /**
     * Add paths to the files to keep.
     *
     * @param string[] $paths
     * @return void
     */
    public static function keep(array $paths): void {
        $current = self::preserved();
        foreach ($paths as $p) {
            $p = trim(str_replace('\\', '/', (string) $p), '/');
            if ($p !== '' && strpos($p, '..') === false && !in_array($p, $current, true)) {
                $current[] = $p;
            }
        }
        set_config('preservepaths', implode("\n", $current), 'local_autoupdate');
    }
}
