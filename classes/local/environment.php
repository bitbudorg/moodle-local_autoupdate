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
 * Paths, tools and runtime information about this Moodle installation.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class environment {
    /** @var string[] Database drivers supported for backup/restore. */
    public const SUPPORTED_DBTYPES = ['mysqli', 'mariadb', 'auroramysql', 'pgsql'];

    /** @var int Highest Moodle branch this plugin knows how to install. */
    public const MAX_BRANCH = 503;

    /** @var int First branch with the /public directory layout. */
    public const PUBLIC_LAYOUT_BRANCH = 501;

    /** @var int First branch that requires Composer for every installation. */
    public const COMPOSER_REQUIRED_BRANCH = 600;

    /** @var int First branch with optional features that need Composer (e.g. OAuth 2 server). */
    public const COMPOSER_RECOMMENDED_BRANCH = 503;

    /** @var array Minimum PHP version per Moodle branch (from the release notes). */
    public const PHP_MINIMUM = [405 => '8.1.0', 500 => '8.2.0', 501 => '8.2.0', 502 => '8.2.0', 503 => '8.3.0'];

    /** @var string[] Dataroot directories that are never backed up. */
    public const DATAROOT_EXCLUDES = ['cache', 'localcache', 'temp', 'sessions', 'lock', 'local_autoupdate', 'climaintenance.html'];

    /**
     * Root of the code base (the directory that contains config.php).
     * From Moodle 5.1 on this is the parent of $CFG->dirroot (= .../public).
     *
     * @return string
     */
    public static function install_root(): string {
        global $CFG;
        if (!empty($CFG->root) && is_dir($CFG->root)) {
            return rtrim($CFG->root, '/');
        }
        $dirroot = rtrim($CFG->dirroot, '/');
        if (basename($dirroot) === 'public' && is_file(dirname($dirroot) . '/config.php')) {
            return dirname($dirroot);
        }
        return $dirroot;
    }

    /**
     * Web root (dirroot) relative to the install root: '' or 'public'.
     *
     * @return string
     */
    public static function public_subdir(): string {
        global $CFG;
        $root = self::install_root();
        $dirroot = rtrim($CFG->dirroot, '/');
        return $dirroot === $root ? '' : ltrim(substr($dirroot, strlen($root)), '/');
    }

    /**
     * Working directory inside dataroot (jobs, logs, staging, runner copy).
     *
     * @return string
     */
    public static function workdir(): string {
        global $CFG;
        $dir = $CFG->dataroot . '/local_autoupdate';
        foreach (['', '/jobs', '/logs', '/stage', '/runner'] as $sub) {
            if (!is_dir($dir . $sub)) {
                @mkdir($dir . $sub, $CFG->directorypermissions ?? 02777, true);
            }
        }
        return $dir;
    }

    /**
     * Backup directory (configured or default inside dataroot).
     *
     * @return string
     */
    /**
     * Directory of the rollback points: moodledata/local_autoupdate/rollback.
     *
     * @return string
     */
    public static function rollbackdir(): string {
        global $CFG;
        $dir = self::workdir() . '/rollback';
        if (!is_dir($dir)) {
            @mkdir($dir, $CFG->directorypermissions ?? 02777, true);
        }
        return $dir;
    }

    /**
     * Directory of the backups (Pro); default moodledata/local_autoupdate/backups.
     *
     * @return string
     */
    public static function backupdir(): string {
        global $CFG;
        $dir = trim((string) get_config('local_autoupdate', 'backupdir'));
        if ($dir === '') {
            $dir = self::workdir() . '/backups';
        }
        $dir = rtrim($dir, '/');
        if (!is_dir($dir)) {
            @mkdir($dir, $CFG->directorypermissions ?? 02777, true);
        }
        return $dir;
    }

    /**
     * PHP CLI binary.
     *
     * @return string
     */
    public static function php(): string {
        global $CFG;
        if (!empty($CFG->pathtophp) && is_executable($CFG->pathtophp)) {
            return $CFG->pathtophp;
        }
        if (PHP_SAPI === 'cli' && PHP_BINARY) {
            return PHP_BINARY;
        }
        foreach (['/usr/bin/php', '/usr/local/bin/php'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        return 'php';
    }

    /**
     * Version of the PHP CLI binary (may differ from the web server's PHP).
     *
     * @return string|null
     */
    public static function php_cli_version(): ?string {
        if (PHP_SAPI === 'cli') {
            return PHP_VERSION;
        }
        if (!self::can_exec()) {
            return null;
        }
        $out = [];
        @exec(escapeshellarg(self::php()) . ' -r ' . escapeshellarg('echo PHP_VERSION;') . ' 2>/dev/null', $out, $rc);
        return $rc === 0 && !empty($out[0]) ? trim($out[0]) : null;
    }

    /**
     * Configured path of an external tool.
     *
     * @param string $name setting name, e.g. 'pathtotar'
     * @return string
     */
    public static function tool(string $name): string {
        return trim((string) get_config('local_autoupdate', $name));
    }

    /**
     * Shell prefix for git commands on the code base. When the process runs as root, git runs
     * as the owner of the checkout so that fetched objects keep that owner, and the
     * safe.directory check of git is satisfied in every case.
     *
     * @return string e.g. "'/usr/bin/git' -c safe.directory='*' -C '/var/www/moodle'"
     */
    public static function git_command(): string {
        $root = self::install_root();
        $prefix = '';
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $stat = @stat($root);
            $runuser = '';
            foreach (['/usr/sbin/runuser', '/sbin/runuser', '/usr/bin/runuser'] as $candidate) {
                if ($runuser === '' && is_executable($candidate)) {
                    $runuser = $candidate;
                }
            }
            if ($stat && $stat['uid'] !== 0 && $runuser !== '' && function_exists('posix_getpwuid')) {
                $pw = posix_getpwuid($stat['uid']);
                if ($pw) {
                    $home = self::workdir() . '/home-' . $stat['uid'];
                    if (!is_dir($home)) {
                        @mkdir($home, 0700, true);
                        @chown($home, $stat['uid']);
                    }
                    $prefix = escapeshellarg($runuser) . ' -u ' . escapeshellarg($pw['name']) . ' -- env HOME='
                        . escapeshellarg($home) . ' ';
                }
            }
        }
        return $prefix . escapeshellarg(self::tool('pathtogit')) . ' -c ' . escapeshellarg('safe.directory=*')
            . ' -C ' . escapeshellarg($root);
    }

    /**
     * Build date of a release string such as "5.3.2+ (Build: 20261124)".
     *
     * @param string $release
     * @return int|null timestamp (midnight UTC)
     */
    public static function release_date(string $release): ?int {
        if (!preg_match('/Build:\s*(\d{4})(\d{2})(\d{2})/', $release, $m)) {
            return null;
        }
        return gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Whether the code base is a git checkout.
     *
     * @return bool
     */
    public static function is_git(): bool {
        return is_dir(self::install_root() . '/.git');
    }

    /**
     * Whether updates use git: a git checkout and a usable git program. Without git, a git
     * checkout is updated with the download package like any other installation.
     *
     * @return bool
     */
    public static function uses_git(): bool {
        $git = self::tool('pathtogit');
        if (!self::is_git() || $git === '' || !@is_executable($git) || !self::can_exec()) {
            return false;
        }
        // A checkout with libraries from composer (vendor/) needs composer after every checkout;
        // without composer the download package (which contains vendor/) is used instead.
        $composer = self::tool('pathtocomposer');
        return !is_dir(self::install_root() . '/vendor') || ($composer !== '' && @is_executable($composer));
    }

    /**
     * Current branch number, e.g. 405, 502.
     *
     * @return int
     */
    public static function current_branch(): int {
        global $CFG;
        return (int) $CFG->branch;
    }

    /**
     * Parse "5.2.1 (Build: 20260615)" / "5.2.1+" into [5, 2, 1].
     *
     * @param string $release
     * @return int[]|null
     */
    public static function parse_release(string $release): ?array {
        if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?/', trim($release), $m)) {
            return null;
        }
        return [(int) $m[1], (int) $m[2], (int) ($m[3] ?? 0)];
    }

    /**
     * Branch number of a release string ("5.2.1" => 502).
     *
     * @param string $release
     * @return int|null
     */
    public static function release_branch(string $release): ?int {
        $p = self::parse_release($release);
        return $p ? $p[0] * 100 + $p[1] : null;
    }

    /**
     * Whether Composer is needed for an update to $targetbranch.
     *
     * - required: a vendor/ directory exists (it must be updated with every upgrade),
     *   the target is Moodle 6.0 or newer, or a git checkout of 5.1+ (no bundled vendor/).
     * - recommended: Moodle 5.3+ (optional features such as the OAuth 2 server need it).
     * - optional / none otherwise.
     *
     * @param int|null $targetbranch branch after the update (null = current branch)
     * @return string required|recommended|optional|none
     */
    public static function composer_need(?int $targetbranch): string {
        $root = self::install_root();
        $target = $targetbranch ?? self::current_branch();
        if (!self::uses_git()) {
            // The download packages contain all libraries (vendor/); composer only runs if one is missing.
            return is_file($root . '/composer.json') ? 'optional' : 'none';
        }
        if (is_dir($root . '/vendor') && is_file($root . '/composer.json')) {
            // Moodle docs: an existing vendor/ directory must be refreshed with every upgrade.
            return 'required';
        }
        if ($target >= self::COMPOSER_REQUIRED_BRANCH) {
            return 'required';
        }
        if (self::is_git() && $target >= self::PUBLIC_LAYOUT_BRANCH && is_file($root . '/composer.json')) {
            return 'required';
        }
        if ($target >= self::COMPOSER_RECOMMENDED_BRANCH) {
            return 'recommended';
        }
        return is_file($root . '/composer.json') ? 'optional' : 'none';
    }

    /**
     * Whether shell execution functions are usable.
     *
     * @return bool
     */
    public static function can_exec(): bool {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        foreach (['proc_open', 'exec'] as $f) {
            if (!function_exists($f) || in_array($f, $disabled, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether $path is inside $parent (after resolving).
     *
     * @param string $path
     * @param string $parent
     * @return bool
     */
    public static function is_inside(string $path, string $parent): bool {
        $p = rtrim(realpath($path) ?: $path, '/');
        $r = rtrim(realpath($parent) ?: $parent, '/');
        return $p === $r || strpos($p . '/', $r . '/') === 0;
    }

    /**
     * Whether two paths are on the same file system.
     *
     * @param string $a
     * @param string $b
     * @return bool
     */
    public static function same_device(string $a, string $b): bool {
        $sa = @stat($a);
        $sb = @stat($b);
        return $sa && $sb && $sa['dev'] === $sb['dev'];
    }

    /**
     * Disk usage of a directory in bytes, using "du" with a time limit.
     *
     * @param string $dir
     * @param string[] $excludes names relative to $dir
     * @param int $timeout seconds
     * @return int|null null if unknown
     */
    public static function dir_size(string $dir, array $excludes = [], int $timeout = 60): ?int {
        if (!is_dir($dir) || !self::can_exec()) {
            return null;
        }
        $cmd = 'du -sk';
        foreach ($excludes as $ex) {
            $cmd .= ' --exclude=' . escapeshellarg(rtrim($dir, '/') . '/' . $ex);
        }
        $cmd .= ' ' . escapeshellarg($dir) . ' 2>/dev/null';
        if (is_executable('/usr/bin/timeout')) {
            $cmd = '/usr/bin/timeout ' . (int) $timeout . ' ' . $cmd;
        }
        $out = [];
        @exec($cmd, $out, $rc);
        if ($rc !== 0 || empty($out[0]) || !preg_match('/^(\d+)/', $out[0], $m)) {
            return null;
        }
        return (int) $m[1] * 1024;
    }

    /**
     * Size of all Moodle tables in bytes.
     *
     * @return int|null
     */
    public static function db_size(): ?int {
        global $DB, $CFG;
        $like = $DB->sql_like_escape($DB->get_prefix()) . '%';
        try {
            if ($CFG->dbtype === 'pgsql') {
                $sql = "SELECT SUM(pg_total_relation_size(quote_ident(schemaname) || '.' || quote_ident(tablename)))
                          FROM pg_tables
                         WHERE schemaname = current_schema() AND tablename LIKE ?";
            } else {
                $sql = "SELECT SUM(data_length + index_length)
                          FROM information_schema.tables
                         WHERE table_schema = DATABASE() AND table_name LIKE ?";
            }
            $size = $DB->get_field_sql($sql, [$like]);
            return $size === false ? null : (int) $size;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Sizes of code, database and dataroot, cached for six hours.
     *
     * @param bool $refresh
     * @return array ['code' => ?int, 'db' => ?int, 'dataroot' => ?int, 'time' => int]
     */
    public static function sizes(bool $refresh = false): array {
        global $CFG;
        $cached = json_decode((string) get_config('local_autoupdate', 'sizecache'), true);
        if (!$refresh && is_array($cached) && ($cached['time'] ?? 0) > time() - 6 * HOURSECS) {
            return $cached;
        }
        $root = self::install_root();
        $codeexcludes = [];
        foreach ([$CFG->dataroot, self::backupdir()] as $path) {
            if (self::is_inside($path, $root) && !self::is_inside($root, $path)) {
                $codeexcludes[] = ltrim(substr(realpath($path) ?: $path, strlen(realpath($root) ?: $root)), '/');
            }
        }
        $sizes = [
            'code' => self::dir_size($root, $codeexcludes),
            'db' => self::db_size(),
            'dataroot' => get_config('local_autoupdate', 'rollbackmoodledata') || schedule::backups_enabled()
                ? self::dir_size($CFG->dataroot, self::DATAROOT_EXCLUDES, 120) : 0,
            'time' => time(),
        ];
        set_config('sizecache', json_encode($sizes), 'local_autoupdate');
        return $sizes;
    }
}
