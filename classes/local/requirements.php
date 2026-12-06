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
 * Checks everything an update needs before it is started.
 *
 * Note: called from the web this checks with the web server user; the runner
 * runs with the cron user. The CLI command "cli/update.php --check" checks with
 * the user that runs it.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class requirements {
    /** @var string Check passed. */
    public const OK = 'ok';

    /** @var string Check failed, but an update is possible. */
    public const WARNING = 'warning';

    /** @var string Check failed, no update possible. */
    public const ERROR = 'error';

    /** @var string Information only (e.g. a built-in replacement for a missing program is used). */
    public const INFO = 'info';

    /** @var array[] Collected results. */
    protected $items = [];

    /**
     * Run all checks.
     *
     * @param bool $refreshsizes recalculate the cached directory and database sizes
     * @return array[] each ['group', 'id', 'name', 'status', 'info']
     */
    public static function check(bool $refreshsizes = false): array {
        $r = new self();
        $r->run($refreshsizes);
        self::store_summary($r->items);
        return $r->items;
    }

    /**
     * Counts of the last check, recalculated when older than 15 minutes (for the overview page,
     * which must not run every check on each visit).
     *
     * @param bool $refresh run the checks now
     * @return array ['status' => ok|error, 'errors' => int, 'warnings' => int, 'infos' => int, 'time' => int]
     */
    public static function summary(bool $refresh = false): array {
        $cached = json_decode((string) get_config('local_autoupdate', 'reqsummary'), true);
        if (!$refresh && is_array($cached) && ($cached['time'] ?? 0) > time() - 15 * MINSECS) {
            return $cached;
        }
        self::check();
        return json_decode((string) get_config('local_autoupdate', 'reqsummary'), true);
    }

    /**
     * Remember the counts of a check.
     *
     * @param array[] $items
     * @return void
     */
    protected static function store_summary(array $items): void {
        $count = fn(string $status) => count(array_filter($items, fn($i) => $i['status'] === $status));
        set_config('reqsummary', json_encode([
            'status' => self::overall($items),
            'errors' => $count(self::ERROR),
            'warnings' => $count(self::WARNING),
            'infos' => $count(self::INFO),
            'time' => time(),
        ]), 'local_autoupdate');
    }

    /**
     * Overall result: error if any check is an error.
     *
     * @param array[] $items
     * @return string ok|error
     */
    public static function overall(array $items): string {
        foreach ($items as $item) {
            if ($item['status'] === self::ERROR) {
                return self::ERROR;
            }
        }
        return self::OK;
    }

    /**
     * Names of failed fatal checks.
     *
     * @return string[]
     */
    public static function blocking(): array {
        $result = [];
        foreach (self::check() as $item) {
            if ($item['status'] === self::ERROR) {
                $result[] = $item['name'] . ($item['info'] !== '' ? ' (' . $item['info'] . ')' : '');
            }
        }
        return $result;
    }

    /**
     * Add a result.
     *
     * @param string $group
     * @param string $id string identifier req_<id>
     * @param string $status
     * @param string $info
     * @param mixed $a parameter of the name string
     * @return void
     */
    protected function add(string $group, string $id, string $status, string $info = '', $a = null): void {
        $this->items[] = [
            'group' => $group,
            'id' => $id,
            'name' => get_string('req_' . $id, 'local_autoupdate', $a),
            'status' => $status,
            'info' => $info,
        ];
    }

    /**
     * Map a boolean to a status.
     *
     * @param bool $ok
     * @param bool $fatal
     * @return string
     */
    protected static function st(bool $ok, bool $fatal = true): string {
        return $ok ? self::OK : ($fatal ? self::ERROR : self::WARNING);
    }

    /**
     * All checks.
     *
     * @param bool $refreshsizes
     * @return void
     */
    protected function run(bool $refreshsizes): void {
        global $CFG;
        $c = 'local_autoupdate';
        $root = environment::install_root();
        $plan = null;
        try {
            $plan = updater::plan(false);
        } catch (\Throwable $e) {
            $plan = ['core' => null, 'type' => get_config($c, 'upgradetype')];
        }
        $target = $plan['core']['branch'] ?? environment::current_branch();

        // System.
        $this->add('system', 'os', self::st(DIRECTORY_SEPARATOR === '/'), PHP_OS_FAMILY);
        $this->add('system', 'exec', self::st(environment::can_exec()));
        $phpversion = environment::php_cli_version();
        $this->add('system', 'php', self::st($phpversion !== null), environment::php() . ' ' . ($phpversion ?? ''));
        $minphp = environment::PHP_MINIMUM[$target] ?? null;
        if ($minphp && $phpversion) {
            $this->add(
                'system',
                'phpversion',
                self::st(version_compare($phpversion, $minphp, '>='), false),
                $phpversion,
                (object) ['min' => $minphp, 'branch' => sprintf('%d.%d', intdiv($target, 100), $target % 100)]
            );
        }
        $this->add('system', 'zip', self::st(class_exists('ZipArchive')));
        $lastcron = max((int) get_config('tool_task', 'lastcronstart'), (int) get_config('core', 'lastcronstart'));
        $this->add('system', 'cron', self::st($lastcron > time() - DAYSECS, false), $lastcron ? userdate($lastcron) : '-');
        if (\local_autoupdate\local\schedule::uses_task()) {
            $task = \core\task\manager::get_scheduled_task('\\local_autoupdate\\task\\scheduled_update');
            $this->add('system', 'task', self::st($task && !$task->get_disabled(), false));
        }

        // Update times refer to the time zone of the site: warn if it differs from the server's.
        $sitetz = \core_date::get_server_timezone();
        $systz = '';
        if (is_link('/etc/localtime')) {
            $systz = preg_replace('~^.*/zoneinfo/~', '', (string) @readlink('/etc/localtime'));
        } else if (is_readable('/etc/timezone')) {
            $systz = trim((string) @file_get_contents('/etc/timezone'));
        }
        if ($systz !== '' && $systz !== $sitetz && !in_array($systz, ['UTC', 'Etc/UTC'], true)) {
            $this->add('system', 'timezone', self::WARNING, get_string('req_timezone_info', $c, (object) [
                'site' => $sitetz, 'server' => $systz,
            ]));
        } else {
            $this->add('system', 'timezone', self::OK, $sitetz);
        }

        // A Moodle upgrade that is already pending must be finished first: the backup would contain
        // a half-installed state that cannot be verified after a rollback.
        if (moodle_needs_upgrading()) {
            $this->add('system', 'noupgradepending', self::ERROR, get_string('req_noupgradepending_info', $c));
        }

        // Database.
        $this->add(
            'database',
            'dbtype',
            self::st(in_array($CFG->dbtype, environment::SUPPORTED_DBTYPES, true)),
            $CFG->dbtype
        );
        // Programs: each one is optional - without it a built-in PHP replacement is used.
        $mysql = in_array($CFG->dbtype, ['mysqli', 'mariadb', 'auroramysql'], true);
        $tools = ['pathtotar' => 'archive'];
        if ($mysql) {
            $tools += ['pathtomysqldump' => 'dump', 'pathtomysql' => 'load'];
        } else if ($CFG->dbtype === 'pgsql') {
            $tools += ['pathtopgdump' => 'dump', 'pathtopgrestore' => 'dump'];
        }
        if (environment::is_git()) {
            $tools['pathtogit'] = 'git';
        }
        $tools['pathtorsync'] = 'rsync';
        foreach ($tools as $tool => $fallback) {
            $path = environment::tool($tool);
            $name = get_string($tool, $c);
            if ($path !== '' && @is_file($path) && @is_executable($path) && environment::can_exec()) {
                $this->add('tools', 'tool', self::OK, $path, $name);
            } else {
                $names = ['pathtotar' => 'tar', 'pathtomysqldump' => 'mysqldump', 'pathtomysql' => 'mysql',
                    'pathtopgdump' => 'pg_dump', 'pathtopgrestore' => 'pg_restore', 'pathtogit' => 'git',
                    'pathtorsync' => 'rsync'];
                $this->add('tools', 'tool', self::INFO, get_string('req_fallback_' . $fallback, $c, (object) [
                    'tool' => $path !== '' ? basename($path) : $names[$tool],
                ]), $name);
            }
        }

        // Composer.
        $need = environment::composer_need($target);
        $composer = environment::tool('pathtocomposer');
        $hascomposer = $composer !== '' && is_executable($composer);
        $status = self::OK;
        if (!$hascomposer && $need === 'required') {
            $status = self::ERROR;
        } else if (!$hascomposer && $need === 'recommended') {
            $status = self::WARNING;
        }
        $this->add('tools', 'composer', $status, get_string('composer_' . $need, $c)
            . ' – ' . ($hascomposer ? $composer : get_string('notfound', $c)));

        // Files and permissions.
        $writable = is_writable($root) && is_writable($CFG->dirroot) && is_writable($CFG->dirroot . '/lib')
            && is_writable($CFG->dirroot . '/admin');
        $this->add('files', 'writable', self::st($writable), $root);
        $foreign = self::foreign_files($root);
        if ($foreign) {
            // Started as root on the command line, the runner corrects owners and permissions itself.
            $asroot = CLI_SCRIPT && function_exists('posix_geteuid') && posix_geteuid() === 0;
            $this->add('files', 'codeowner', $asroot ? self::WARNING : self::ERROR, get_string('req_codeowner_bad', $c, $foreign));
        } else {
            $this->add('files', 'codeowner', self::OK);
        }
        if (get_config($c, 'rollbackmoodledata') || (schedule::backups_enabled() && get_config($c, 'backupmoodledata'))) {
            $foreigndata = self::foreign_datafiles($refreshsizes);
            if ($foreigndata) {
                $this->add('files', 'dataowner', self::WARNING, get_string('req_dataowner_bad', $c, $foreigndata));
            } else {
                $this->add('files', 'dataowner', self::OK, $CFG->dataroot);
            }
        }
        $extra = codecheck::scan($refreshsizes);
        if ($extra['state'] === 'found') {
            $this->add('files', 'codeextra', self::WARNING, get_string('req_codeextra_found', $c, count($extra['items'])
                . ($extra['more'] ? '+' : '')));
        } else if ($extra['state'] === 'ok') {
            $this->add('files', 'codeextra', self::OK, get_string('req_codeextra_ok', $c));
        } else if ($extra['state'] === 'noref') {
            $this->add('files', 'codeextra', self::INFO, get_string('req_codeextra_noref', $c));
        }
        if (environment::uses_git()) {
            $this->add('files', 'gitclean', self::st(self::git_clean($root), false));
        }
        $workdir = environment::workdir();
        $this->add('files', 'workdir', self::st(is_writable($workdir)), $workdir);
        $backupdir = environment::backupdir();
        $okdir = is_dir($backupdir) && is_writable($backupdir)
            && (!environment::is_inside($backupdir, $root) || environment::is_inside($backupdir, $CFG->dataroot));
        $this->add('files', 'backupdir', self::st($okdir), $backupdir);
        $preserve = array_filter(array_map('trim', preg_split('/\R/', (string) get_config($c, 'preservepaths'))));
        foreach ($preserve as $p) {
            if (strpos($p, '..') !== false || $p[0] === '/') {
                $this->add('files', 'preservepath', self::ERROR, $p);
            }
        }

        // Disk space.
        $this->check_space($refreshsizes, $backupdir, $workdir, $root);

        // Updates and plugins.
        $checker = \core\update\checker::instance();
        $last = $checker->get_last_timefetched();
        $this->add('updates', 'updatecheck', self::st($last > time() - 2 * DAYSECS, false), $last ? userdate($last) : '-');
        if ($plan['type'] === 'plugins' || get_config($c, 'updateplugins')) {
            $this->add('updates', 'autodeploy', self::st(empty($CFG->disableupdateautodeploy), false));
        }
        if (!empty($plan['coreblocked'])) {
            $this->add('updates', 'coreblocked', self::WARNING, $plan['coreblocked']);
        }
        $restricted = license::restricted_settings();
        if ($restricted) {
            $texts = array_map(fn($s) => get_string($s, 'local_autoupdate'), $restricted);
            $this->add('updates', 'edition', self::WARNING, implode(' ', $texts));
        }
        if (!empty($plan['compat']['pending'])) {
            $this->add('updates', 'compat', self::INFO, get_string('compat_pending', $c), $plan['core']['release'] ?? '');
        } else if (!empty($plan['compat'])) {
            // Incompatible plugins postpone only the major update, so this is never fatal.
            $status = $plan['compat']['overall'] === self::OK ? self::OK : self::WARNING;
            $this->add('updates', 'compat', $status, compatibility::summary($plan['compat']), $plan['compat']['release']);
        }
    }

    /**
     * Disk space for backups, staging and rollback.
     *
     * @param bool $refresh
     * @param string $backupdir
     * @param string $workdir
     * @param string $root
     * @return void
     */
    protected function check_space(bool $refresh, string $backupdir, string $workdir, string $root): void {
        $sizes = environment::sizes($refresh);
        if ($sizes['code'] === null || $sizes['db'] === null) {
            $this->add('space', 'spaceunknown', self::WARNING);
            return;
        }
        // Compressed backup (code compresses to ~40 %, SQL dumps to ~20-30 %; dataroot hardly) plus 20 % margin.
        $backup = (int) (1.2 * (0.5 * $sizes['code'] + 0.5 * $sizes['db'] + (int) $sizes['dataroot']));
        // Staging: downloaded package + extracted code; restore: uncompressed SQL file.
        $stage = (int) (1.2 * (1.5 * $sizes['code'] + $sizes['db']));
        // The old backup is kept while a new one is made (and the rollback makes a safety backup).
        $needbackup = 2 * $backup;

        $freebackup = @disk_free_space($backupdir);
        $freework = @disk_free_space($workdir);
        if (environment::same_device($backupdir, $workdir)) {
            $need = $needbackup + $stage;
            $this->add(
                'space',
                'space',
                self::st($freebackup === false || $freebackup >= $need),
                self::space_info($freebackup, $need),
                $backupdir
            );
        } else {
            $this->add(
                'space',
                'space',
                self::st($freebackup === false || $freebackup >= $needbackup),
                self::space_info($freebackup, $needbackup),
                $backupdir
            );
            $this->add(
                'space',
                'space',
                self::st($freework === false || $freework >= $stage),
                self::space_info($freework, $stage),
                $workdir
            );
        }
        if (!environment::same_device($workdir, $root)) {
            // The new code cannot be moved into place, it is copied.
            $freeroot = @disk_free_space($root);
            $needroot = (int) (1.2 * $sizes['code']);
            $this->add(
                'space',
                'space',
                self::st($freeroot === false || $freeroot >= $needroot),
                self::space_info($freeroot, $needroot),
                $root
            );
        }
        $this->add('space', 'sizes', self::OK, get_string('sizes_info', 'local_autoupdate', (object) [
            'code' => display_size($sizes['code']),
            'db' => display_size($sizes['db']),
            'dataroot' => $sizes['dataroot'] === null ? '?' : display_size((int) $sizes['dataroot']),
            'time' => userdate($sizes['time']),
        ]));
    }

    /**
     * "free / needed" text.
     *
     * @param int|float|false $free
     * @param int $need
     * @return string
     */
    protected static function space_info($free, int $need): string {
        return get_string('space_info', 'local_autoupdate', (object) [
            'free' => $free === false ? '?' : display_size((int) $free),
            'need' => display_size($need),
        ]);
    }

    /**
     * Files and directories of the code base that do not belong to the owner of version.php
     * (e.g. dot files left as root:root by a manual intervention). Stops after 20 seconds.
     *
     * @param string $root
     * @return array|null null if all belong to the owner, else count/example/command for the message
     */
    protected static function foreign_files(string $root): ?array {
        global $CFG;
        $ref = @stat($CFG->dirroot . '/version.php');
        if (!$ref) {
            return null;
        }
        return self::scan_owners($root, $ref, [], 20);
    }

    /**
     * Files and directories in moodledata (without caches, the plugin's directory and the
     * exclusions) that do not belong to the owner of moodledata/filedir - e.g. created by a CLI
     * script started as root. The web server user may not be able to back them up or to restore
     * them. The result is cached for six hours like the sizes.
     *
     * @param bool $refresh scan again
     * @return array|null null if all belong to the owner, else count/example/command for the message
     */
    protected static function foreign_datafiles(bool $refresh): ?array {
        global $CFG;
        $cached = json_decode((string) get_config('local_autoupdate', 'dataownercache'), true);
        if (!$refresh && is_array($cached) && ($cached['time'] ?? 0) > time() - 6 * HOURSECS) {
            return $cached['result'];
        }
        $ref = @stat(is_dir($CFG->dataroot . '/filedir') ? $CFG->dataroot . '/filedir' : $CFG->dataroot);
        $result = null;
        if ($ref) {
            $excludes = environment::DATAROOT_EXCLUDES;
            foreach ([environment::backupdir(), environment::rollbackdir()] as $dir) {
                if (environment::is_inside($dir, $CFG->dataroot)) {
                    $excludes[] = ltrim(substr(realpath($dir) ?: $dir, strlen(realpath($CFG->dataroot) ?: $CFG->dataroot)), '/');
                }
            }
            foreach (preg_split('/\R/', (string) get_config('local_autoupdate', 'excludes')) as $rel) {
                $rel = trim(str_replace('\\', '/', $rel), '/');
                if ($rel !== '') {
                    $excludes[] = $rel;
                }
            }
            $result = self::scan_owners($CFG->dataroot, $ref, $excludes, 15);
        }
        set_config('dataownercache', json_encode(['time' => time(), 'result' => $result]), 'local_autoupdate');
        return $result;
    }

    /**
     * Count entries below a directory whose owner differs from a reference.
     *
     * @param string $root
     * @param array $ref stat() of the reference
     * @param string[] $excludes paths relative to $root that are skipped
     * @param int $seconds time limit
     * @return array|null null if all belong to the owner, else count/example/command
     */
    protected static function scan_owners(string $root, array $ref, array $excludes, int $seconds): ?array {
        $root = rtrim($root, '/');
        $count = 0;
        $example = '';
        $deadline = microtime(true) + $seconds;
        $skip = function ($current) use ($root, $excludes) {
            $rel = substr($current->getPathname(), strlen($root) + 1);
            foreach ($excludes as $ex) {
                if ($ex !== '' && ($rel === $ex || strpos($rel, $ex . '/') === 0)) {
                    return false;
                }
            }
            return true;
        };
        try {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                    $skip
                ),
                \RecursiveIteratorIterator::SELF_FIRST,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($items as $item) {
                $stat = @lstat($item->getPathname());
                if ($stat && $stat['uid'] !== $ref['uid']) {
                    $count++;
                    $example = $example ?: substr($item->getPathname(), strlen($root) + 1);
                }
                if (microtime(true) > $deadline) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        if (!$count) {
            return null;
        }
        $user = function_exists('posix_getpwuid') ? (posix_getpwuid($ref['uid'])['name'] ?? $ref['uid']) : $ref['uid'];
        $group = function_exists('posix_getgrgid') ? (posix_getgrgid($ref['gid'])['name'] ?? $ref['gid']) : $ref['gid'];
        return [
            'count' => $count,
            'example' => $example,
            'command' => 'chown -R ' . $user . ':' . $group . ' ' . $root,
            'user' => $user,
        ];
    }

    /**
     * Whether a git checkout has no local modifications of tracked files.
     *
     * @param string $root
     * @return bool
     */
    protected static function git_clean(string $root): bool {
        $git = environment::tool('pathtogit');
        if ($git === '' || !environment::can_exec()) {
            return false;
        }
        $out = [];
        @exec(
            environment::git_command() . ' status --porcelain --untracked-files=no 2>&1',
            $out,
            $rc
        );
        return $rc === 0 && empty($out);
    }
}
