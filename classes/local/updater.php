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

use moodle_exception;

/**
 * Prepares update and rollback jobs inside Moodle and hands them over to the
 * standalone runner (runner/run.php), which works outside of Moodle because
 * it replaces Moodle's own code and database.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class updater {
    /** @var string Update Moodle and plugins. */
    public const SCOPE_ALL = 'all';

    /** @var string Update only the plugins (own plugin schedule, Pro). */
    public const SCOPE_PLUGINS = 'plugins';

    /** @var string[] States in which a job counts as active. */
    public const ACTIVE_STATES = ['queued', 'starting', 'running', 'rollingback'];

    /** @var string[] All steps a job can show in its progress. */
    public const STEPS = [
        'start', 'presync', 'maintenance', 'backup', 'core', 'upgrade', 'plugins', 'upgradeplugins', 'restore',
        'healthcheck', 'httpcheck', 'rollback', 'done',
    ];

    // Jobs and status.

    /**
     * Status of all jobs, newest first.
     *
     * @param int $limit
     * @return array[]
     */
    public static function jobs(int $limit = 20): array {
        $files = glob(environment::workdir() . '/jobs/*.status.json') ?: [];
        rsort($files);
        $result = [];
        foreach (array_slice($files, 0, $limit) as $file) {
            $s = json_decode((string) file_get_contents($file), true);
            if (is_array($s)) {
                $result[] = $s;
            }
        }
        return $result;
    }

    /**
     * Secret that lets the progress page of a job read its status without a login session.
     * A database restore ends all sessions, but the page must still show how the job ends.
     * The key comes from config.php when possible, so it survives the restore.
     *
     * @param string $id Job id.
     * @return string
     */
    public static function view_token(string $id): string {
        global $CFG;
        $key = !empty($CFG->passwordsaltmain) ? $CFG->passwordsaltmain : get_site_identifier();
        return hash_hmac('sha256', 'local_autoupdate/progress/' . $id, $key . '|' . $CFG->dataroot);
    }

    /**
     * Non-empty lines of a text setting (no ".." for paths).
     *
     * @param string $text
     * @return string[]
     */
    public static function lines(string $text): array {
        return array_values(array_filter(
            array_map('trim', preg_split('/\R/', $text)),
            fn($l) => $l !== '' && strpos($l, '..') === false
        ));
    }

    /**
     * Status of one job.
     *
     * @param string $id
     * @return array|null
     */
    public static function job(string $id): ?array {
        if (!preg_match('/^[0-9A-Za-z_-]+$/', $id)) {
            return null;
        }
        $file = environment::workdir() . '/jobs/' . $id . '.status.json';
        if (!is_file($file)) {
            return null;
        }
        return json_decode((string) file_get_contents($file), true) ?: null;
    }

    /**
     * Currently active job (if any). Stale jobs whose process died are ignored.
     *
     * @param string|null $except job id to ignore (the job that is about to start)
     * @return array|null
     */
    public static function active_job(?string $except = null): ?array {
        foreach (self::jobs(5) as $s) {
            $own = $except !== null && ($s['id'] ?? '') === $except;
            if ($own || !in_array($s['state'] ?? '', self::ACTIVE_STATES, true)) {
                continue;
            }
            $pid = (int) ($s['pid'] ?? 0);
            if ($pid > 0 && !self::pid_alive($pid)) {
                continue;
            }
            if ($pid === 0 && ($s['updated'] ?? 0) < time() - HOURSECS) {
                continue;
            }
            return $s;
        }
        return null;
    }

    /**
     * Last lines of a job log.
     *
     * @param string $id
     * @param int $lines
     * @return string
     */
    public static function log_tail(string $id, int $lines = 200): string {
        if (!preg_match('/^[0-9A-Za-z_-]+$/', $id)) {
            return '';
        }
        $file = environment::workdir() . '/logs/' . $id . '.log';
        if (!is_readable($file)) {
            return '';
        }
        $content = file($file, FILE_IGNORE_NEW_LINES) ?: [];
        return implode("\n", array_slice($content, -$lines));
    }

    /**
     * Whether a process is alive.
     *
     * @param int $pid
     * @return bool
     */
    protected static function pid_alive(int $pid): bool {
        if (is_dir('/proc')) {
            return is_dir('/proc/' . $pid);
        }
        if (function_exists('posix_kill')) {
            return posix_kill($pid, 0);
        }
        return true;
    }

    /**
     * Record a job that could not even be started (shown on the status page).
     *
     * @param string $type update|rollback
     * @param string $trigger
     * @param string $message
     * @param string $state failed|noupdates
     * @param string|null $id job id reserved by queue() (its status is replaced)
     * @return void
     */
    public static function record_failure(
        string $type,
        string $trigger,
        string $message,
        string $state = 'failed',
        ?string $id = null
    ): void {
        $id = $id ?? self::new_id();
        $status = [
            'id' => $id, 'type' => $type, 'trigger' => $trigger, 'state' => $state, 'step' => 'prepare',
            'message' => $message, 'created' => time(), 'updated' => time(), 'finished' => time(), 'pid' => 0,
        ];
        file_put_contents(environment::workdir() . '/jobs/' . $id . '.status.json', json_encode($status, JSON_PRETTY_PRINT));
    }

    // Planning.

    /**
     * Work out what an update run would do now.
     *
     * @param bool $fetch fetch fresh data from download.moodle.org first
     * @param string $scope SCOPE_ALL or SCOPE_PLUGINS
     * @param bool $auto planning for an automatic run (waiting time after a release applies)
     * @return array ['core' => ?array, 'coreblocked' => ?string, 'plugins' => array, 'type' => string,
     *               'compat' => ?array result of compatibility::check() for an update to another branch
     *               (['pending' => true] while it has not been fetched), 'compatmode' => string,
     *               'setaside' => array component => reinstall|disable|restore]
     */
    public static function plan(bool $fetch = false, string $scope = self::SCOPE_ALL, bool $auto = false): array {
        global $CFG;
        $checker = \core\update\checker::instance();
        if ($fetch) {
            try {
                $checker->fetch();
            } catch (\Throwable $e) {
                debugging('local_autoupdate: update check failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        $type = (string) get_config('local_autoupdate', 'upgradetype');
        if (!in_array($type, ['plugins', 'minor', 'minorplus', 'major'], true)) {
            $type = 'minor';
        }
        $coretype = $scope === self::SCOPE_PLUGINS ? 'plugins' : $type;
        $maxbranch = (int) get_config('local_autoupdate', 'maxbranch');
        $minage = $auto ? (int) get_config('local_autoupdate', 'minage') : 0;
        $perbranch = [];
        $waiting = null;
        if ($type === 'major' && !license::is_pro()) {
            // Basic edition: major updates are a Pro feature, minor updates continue.
            $type = 'minor';
        }
        $current = environment::current_branch();
        $best = null;
        $bestminor = null;
        $blocked = null;

        // Plus versions (weekly builds such as 5.3.2+) carry decimal version numbers
        // (e.g. 2025100602.03), so versions are compared as floats.
        $builds = $type === 'minorplus';
        $infos = $coretype === 'plugins' ? [] :
            ($checker->get_update_info('core', ['minmaturity' => MATURITY_STABLE, 'notifybuilds' => $builds]) ?: []);
        foreach ($infos as $info) {
            if (
                (isset($info->maturity) && (int) $info->maturity !== MATURITY_STABLE)
                || (float) $info->version <= (float) $CFG->version
            ) {
                continue;
            }
            if (!$builds && strpos((string) $info->release, '+') !== false) {
                // Only full releases unless "Minor with plus versions" is selected.
                continue;
            }
            $branch = environment::release_branch((string) $info->release);
            if ($branch === null || $branch < $current) {
                continue;
            }
            if ($type !== 'major' && $branch !== $current) {
                continue;
            }
            if ($maxbranch && $branch > $maxbranch) {
                // Highest Moodle version chosen on the planning page.
                continue;
            }
            if ($minage && ($built = environment::release_date((string) $info->release)) && $built > time() - $minage * DAYSECS) {
                // Too new for the automatic update (waiting time after the release).
                $waiting = $waiting ?? get_string('waiting_minage', 'local_autoupdate', (object) [
                    'release' => $info->release, 'date' => userdate(
                        $built + $minage * DAYSECS,
                        get_string('strftimedatefullshort', 'langconfig')
                    ),
                ]);
                continue;
            }
            if ($branch > environment::MAX_BRANCH) {
                $blocked = get_string('blocked_maxbranch', 'local_autoupdate', $info->release);
                continue;
            }
            if ($current < environment::PUBLIC_LAYOUT_BRANCH && $branch >= environment::PUBLIC_LAYOUT_BRANCH) {
                // 5.0 -> 5.1+: the web server document root must be moved to /public by hand.
                $blocked = get_string('blocked_publicdir', 'local_autoupdate', $info->release);
                continue;
            }
            if (!$best || (float) $info->version > (float) $best->version) {
                $best = $info;
            }
            if (!isset($perbranch[$branch]) || (float) $info->version > (float) $perbranch[$branch]->version) {
                $perbranch[$branch] = $info;
            }
            if ($branch === $current && (!$bestminor || (float) $info->version > (float) $bestminor->version)) {
                $bestminor = $info;
            }
        }

        // Several possible updates: "stepwise" (default) first brings the installed version to its newest
        // release, then goes to the next Moodle version - one step per run. "direct" goes to the newest one.
        if ($best && get_config('local_autoupdate', 'corestrategy') !== 'direct') {
            ksort($perbranch);
            $best = $bestminor ?? reset($perbranch);
        }

        // Before an update to another branch, check the additional plugins against the target branch.
        // Without $fetch only a cached result is used, so that pages never wait for the Marketplace.
        $compat = null;
        $setaside = [];
        $mode = compatibility::mode();
        if ($best && environment::release_branch((string) $best->release) !== $current) {
            $compat = compatibility::check(environment::release_branch((string) $best->release), $fetch, $fetch);
            if ($compat === null && !$fetch) {
                $compat = ['pending' => true];
            } else if ($compat !== null) {
                $p = environment::parse_release((string) $best->release);
                $compat['release'] = sprintf('%d.%d.%d', $p[0], $p[1], $p[2]);
                if ($compat['overall'] === requirements::ERROR && $mode === compatibility::MODE_BLOCK) {
                    $blocked = get_string('compat_blocked', 'local_autoupdate', (object) [
                        'release' => $compat['release'],
                        'count' => $compat['counts'][compatibility::INCOMPATIBLE],
                    ]);
                    $compat['blocked'] = true;
                    // Minor updates of the installed branch continue.
                    $best = $bestminor;
                } else {
                    $setaside = compatibility::setaside($compat, $mode);
                }
            }
        }

        $core = null;
        if ($best) {
            $p = environment::parse_release((string) $best->release);
            $build = strpos((string) $best->release, '+') !== false;
            $core = [
                'version' => (float) $best->version,
                'release' => (string) $best->release,
                'semver'  => sprintf('%d.%d.%d', $p[0], $p[1], $p[2]) . ($build ? '+' : ''),
                'build'   => $build,
                'branch'  => environment::release_branch((string) $best->release),
                'url'     => (string) ($best->url ?? ''),
                'download' => (string) ($best->download ?? ''),
                'downloadmd5' => (string) ($best->downloadmd5 ?? ''),
                'major'   => environment::release_branch((string) $best->release) !== $current,
            ];
        }

        $plugins = [];
        $failedplugins = [];
        $failedupdates = (array) json_decode((string) get_config('local_autoupdate', 'failedupdates'), true);
        if (self::plugins_enabled()) {
            foreach (\core_plugin_manager::instance()->get_plugins() as $list) {
                foreach ($list as $plugin) {
                    $updates = $plugin->available_updates();
                    if (empty($updates)) {
                        continue;
                    }
                    $newest = null;
                    foreach ($updates as $u) {
                        if (!$newest || $u->version > $newest->version) {
                            $newest = $u;
                        }
                    }
                    $entry = [
                        'current' => $plugin->versiondisk,
                        'new'     => $newest->version,
                        'release' => $newest->release ?? '',
                    ];
                    $failed = (int) ($failedupdates[$plugin->component] ?? 0);
                    if ($failed && $failed >= (int) $newest->version) {
                        // This version made an earlier update fail: skipped until a newer one is released.
                        $failedplugins[$plugin->component] = $entry;
                    } else {
                        $plugins[$plugin->component] = $entry;
                    }
                }
            }
        }

        return [
            'core' => $core, 'coreblocked' => $blocked, 'plugins' => $plugins, 'type' => $type, 'compat' => $compat,
            'compatmode' => $mode, 'setaside' => $core ? $setaside : [], 'failedplugins' => $failedplugins,
            'waiting' => $core ? null : $waiting, 'scope' => $scope,
            'autopaused' => self::auto_paused($core),
        ];
    }

    /**
     * An automatic update to the same release failed before: automatic runs do not try it every
     * night again (each try means downtime and a rollback). A manual start is still possible.
     *
     * @param array|null $core planned core update
     * @return array|null the failed job, if the automatic update is paused
     */
    public static function auto_paused(?array $core): ?array {
        if (!$core) {
            return null;
        }
        foreach (self::jobs(30) as $job) {
            if (($job['type'] ?? '') !== 'update' || in_array($job['state'] ?? '', ['noupdates', 'aborted'], true)) {
                continue;
            }
            if (($job['to'] ?? null) !== $core['release']) {
                // The newest relevant run concerned another release.
                return null;
            }
            return in_array($job['state'] ?? '', ['rolledback', 'rollbackfailed'], true) ? $job : null;
        }
        return null;
    }

    /**
     * Whether plugins are updated ("plugins only" mode or "with plugins").
     *
     * @return bool
     */
    public static function plugins_enabled(): bool {
        return get_config('local_autoupdate', 'upgradetype') === 'plugins'
            || (bool) get_config('local_autoupdate', 'updateplugins');
    }

    // Starting jobs.

    /**
     * Queue a job for the next cron run (used by the web UI).
     *
     * @param string $action update|rollback|backup
     * @param string|null $backupid
     * @param string $store rollback|backup (for a rollback)
     * @return string job id
     */
    public static function queue(string $action, ?string $backupid = null, string $store = backup_manager::ROLLBACK): string {
        global $USER, $CFG;
        // The job id is fixed now, so that the progress page can follow the job from the start.
        $id = self::new_id();
        $status = [
            'id' => $id, 'type' => $action, 'trigger' => 'manual', 'state' => 'queued', 'step' => '',
            'message' => '', 'created' => time(), 'updated' => time(), 'pid' => 0, 'from' => $CFG->release,
            'rollbackto' => $backupid, 'store' => $store,
        ];
        file_put_contents(environment::workdir() . '/jobs/' . $id . '.status.json', json_encode($status, JSON_PRETTY_PRINT));
        $task = new \local_autoupdate\task\run_job();
        $task->set_custom_data([
            'action' => $action, 'backupid' => $backupid, 'store' => $store, 'userid' => $USER->id ?? 0, 'jobid' => $id,
        ]);
        \core\task\manager::queue_adhoc_task($task, true);
        return $id;
    }

    /**
     * Start an update run if anything is to be done.
     *
     * @param string $trigger auto|manual|cli
     * @param bool $foreground run the runner synchronously (CLI)
     * @param callable|null $out progress output callback
     * @param string|null $id job id reserved by queue()
     * @param bool $verbose show the full log on the console instead of the progress bar
     * @param string $scope SCOPE_ALL (Moodle and plugins) or SCOPE_PLUGINS
     * @return string|null job id, null if there was nothing to update
     */
    public static function start_update(
        string $trigger,
        bool $foreground = false,
        ?callable $out = null,
        ?string $id = null,
        bool $verbose = false,
        string $scope = self::SCOPE_ALL
    ): ?string {
        $out = $out ?? fn(string $s) => mtrace($s);
        self::assert_can_start($id);

        $plan = self::plan(true, $scope, $trigger === 'auto');
        if ($trigger === 'auto' && $plan['autopaused']) {
            $out(get_string('autopaused', 'local_autoupdate', (object) [
                'release' => $plan['core']['release'],
                'date' => userdate($plan['autopaused']['created'] ?? 0),
            ]));
            // Plugin updates continue without the core update.
            $plan['core'] = null;
            $plan['setaside'] = [];
        }
        if ($plan['coreblocked']) {
            $out($plan['coreblocked']);
        }
        if (!empty($plan['compat']['blocked'])) {
            notifier::send_compat_blocked($plan['compat']);
        } else {
            unset_config('compatnotified', 'local_autoupdate');
        }
        $doplugins = self::plugins_enabled();
        if (!$plan['core'] && (!$doplugins || !$plan['plugins'])) {
            $out(get_string('nothingtodo', 'local_autoupdate'));
            return null;
        }

        $id = $id ?? self::new_id();
        $job = self::base_job($id, 'update', $trigger);
        $job['plugins'] = $doplugins;
        $job['core'] = null;
        if ($plan['core']) {
            $out(get_string('preparingcore', 'local_autoupdate', $plan['core']['release']));
            $job['core'] = self::prepare_core($plan['core'], $id, $out);
        }
        $job['plan'] = $plan;
        $job['composer'] = environment::composer_need($plan['core']['branch'] ?? null);
        $job['compatmode'] = $plan['compatmode'];
        // Plugins taken out of the code base for the core upgrade (see compatibility::setaside()).
        $job['setaside'] = [];
        foreach ($job['plugindirs'] as $dir) {
            if (isset($plan['setaside'][$dir['component']])) {
                $job['setaside'][$dir['component']] = [
                    'path' => $dir['path'], 'action' => $plan['setaside'][$dir['component']],
                ];
            }
        }
        $job['skipupdates'] = [];
        return self::launch($job, $foreground, $out, $verbose);
    }

    /**
     * Start a rollback to a backup.
     *
     * @param string $backupid
     * @param string $trigger
     * @param bool $foreground
     * @param callable|null $out
     * @param string|null $id job id reserved by queue()
     * @param bool $verbose show the full log on the console instead of the progress bar
     * @param string $store rollback (rollback point) or backup (Pro)
     * @return string job id
     */
    public static function start_rollback(
        string $backupid,
        string $trigger,
        bool $foreground = false,
        ?callable $out = null,
        ?string $id = null,
        bool $verbose = false,
        string $store = backup_manager::ROLLBACK
    ): string {
        $out = $out ?? fn(string $s) => mtrace($s);
        self::assert_can_start($id);
        if ($store === backup_manager::BACKUP && !license::is_pro()) {
            throw new moodle_exception('pro_required', 'local_autoupdate');
        }
        $backup = backup_manager::get($backupid, $store);
        if (!$backup || ($backup['status'] ?? '') !== 'complete') {
            throw new moodle_exception('backupnotfound', 'local_autoupdate', '', $backupid);
        }
        if (($backup['installroot'] ?? '') !== environment::install_root()) {
            throw new moodle_exception('backupotherroot', 'local_autoupdate', '', $backup['installroot'] ?? '?');
        }
        $id = $id ?? self::new_id();
        $job = self::base_job($id, 'rollback', $trigger);
        $job['rollbackto'] = $backupid;
        $job['store'] = $store;
        $job['composer'] = 'none';
        return self::launch($job, $foreground, $out, $verbose);
    }

    /**
     * Start a backup of the running site (Pro): database, code and moodledata, consistent although
     * the site stays online (see the runner's do_backup()).
     *
     * @param string $trigger auto|manual|cli
     * @param bool $foreground
     * @param callable|null $out
     * @param string|null $id
     * @param bool $verbose
     * @return string job id
     */
    public static function start_backup(
        string $trigger,
        bool $foreground = false,
        ?callable $out = null,
        ?string $id = null,
        bool $verbose = false
    ): string {
        $out = $out ?? fn(string $s) => mtrace($s);
        if (!license::is_pro()) {
            throw new moodle_exception('pro_required', 'local_autoupdate');
        }
        // A backup does not change the site: only another running job stops it.
        if ($active = self::active_job($id)) {
            throw new moodle_exception('alreadyrunning', 'local_autoupdate', '', $active['id']);
        }
        $id = $id ?? self::new_id();
        $job = self::base_job($id, 'backup', $trigger);
        $job['origin'] = $trigger === 'auto' ? 'scheduled' : 'manual';
        $job['composer'] = 'none';
        return self::launch($job, $foreground, $out, $verbose);
    }

    /**
     * Throw if another job runs or requirements are missing.
     *
     * @param string|null $id id of the job about to start: its own "queued" entry does not count
     * @return void
     */
    protected static function assert_can_start(?string $id = null): void {
        if ($active = self::active_job($id)) {
            throw new moodle_exception('alreadyrunning', 'local_autoupdate', '', $active['id']);
        }
        if ($problems = requirements::blocking()) {
            throw new moodle_exception('requirementsfailed', 'local_autoupdate', '', implode('; ', $problems));
        }
    }

    /**
     * Texts for the runner in the site language (it cannot use Moodle's string API).
     *
     * @return array
     */
    public static function labels(): array {
        global $CFG;
        $c = 'local_autoupdate';
        $previous = force_current_language($CFG->lang);
        $labels = ['lang' => current_language()];
        foreach (self::STEPS as $step) {
            $labels['step_' . $step] = get_string('step_' . $step, $c);
        }
        foreach (
            [
            'maintenance_title', 'maintenance_text', 'restore_title', 'restore_intro', 'restore_step_maintenance',
            'restore_step_code', 'restore_step_db', 'restore_step_dataroot', 'restore_step_norsync', 'restore_step_owner',
            'restore_step_check',
            'restore_step_finish', 'mail_rollbackfailed_subject', 'mail_rollbackfailed_intro', 'mail_internal_subject',
            'mail_error', 'mail_rollback_error',
            ] as $key
        ) {
            $labels[$key] = get_string($key, $c);
        }
        force_current_language($previous);
        return $labels;
    }

    /**
     * Memory limit for the PHP processes of a run.
     *
     * @return string
     */
    protected static function memory_limit(): string {
        $limit = trim((string) get_config('local_autoupdate', 'memorylimit'));
        return preg_match('/^(-1|\d+[KMG]?)$/i', $limit) ? $limit : '1024M';
    }

    /**
     * New job/backup id.
     *
     * @return string
     */
    protected static function new_id(): string {
        return date('Ymd-His') . '-' . strtolower(random_string(4));
    }

    /**
     * Data every job needs.
     *
     * @param string $id
     * @param string $type
     * @param string $trigger
     * @return array
     */
    protected static function base_job(string $id, string $type, string $trigger): array {
        global $CFG;
        $c = 'local_autoupdate';
        $root = environment::install_root();
        $tools = [];
        foreach (
            ['pathtotar', 'pathtomysqldump', 'pathtomysql', 'pathtopgdump', 'pathtopgrestore',
            'pathtogit', 'pathtocomposer', 'pathtorsync'] as $t
        ) {
            $tools[substr($t, 6)] = environment::tool($t);
        }
        $preserve = array_values(array_filter(array_map(
            'trim',
            preg_split('/\R/', (string) get_config($c, 'preservepaths'))
        )));
        $preserve = array_values(array_filter($preserve, fn($p) => strpos($p, '..') === false));

        return [
            'id'          => $id,
            'type'        => $type,
            'trigger'     => $trigger,
            'created'     => time(),
            'installroot' => $root,
            'publicdir'   => environment::public_subdir(),
            'dataroot'    => rtrim($CFG->dataroot, '/'),
            'workdir'     => environment::workdir(),
            'backupdir'   => environment::backupdir(),
            'rollbackdir' => environment::rollbackdir(),
            'php'         => environment::php(),
            'tools'       => $tools,
            'db'          => [
                'type'   => $CFG->dbtype,
                'host'   => $CFG->dbhost,
                'name'   => $CFG->dbname,
                'user'   => $CFG->dbuser,
                'pass'   => $CFG->dbpass,
                'prefix' => $CFG->prefix,
                'port'   => $CFG->dboptions['dbport'] ?? '',
                'socket' => $CFG->dboptions['dbsocket'] ?? '',
                'schema' => $CFG->dboptions['dbschema'] ?? 'public',
            ],
            'release'     => $CFG->release,
            'version'     => $CFG->version,
            'branch'      => $CFG->branch,
            // Rollback points: moodledata only if chosen; pre-sync with rsync is a Pro feature.
            'rbmoodledata' => (bool) get_config($c, 'rollbackmoodledata'),
            'presync'     => license::is_pro() && (bool) get_config($c, 'presync'),
            'backupmoodledata' => get_config($c, 'backupmoodledata') !== '0',
            'excludes'    => self::lines((string) get_config($c, 'excludes')),
            'maxwait'     => max(0, (int) get_config($c, 'maxwait')),
            'httpcheck'   => (bool) get_config($c, 'httpcheck'),
            'notifyemails' => notifier::recipients(),
            'smtp' => notifier::smtp_settings(),
            'labels' => self::labels(),
            'memorylimit' => self::memory_limit(),
            'maxbackups' => license::max_backups(),
            'preservepaths' => $preserve,
            'plugindirs'  => self::plugin_dirs($root),
            'method'      => environment::uses_git() ? 'git' : 'zip',
        ];
    }

    /**
     * Directories of all installed plugins relative to the install root.
     * The runner copies those that are missing in a new core package
     * (additional plugins and plugins that were removed from core).
     *
     * @param string $root
     * @return array[] each ['path' => string, 'component' => string, 'standard' => bool]
     */
    public static function plugin_dirs(string $root): array {
        $realroot = realpath($root);
        $dirs = [];
        foreach (\core_plugin_manager::instance()->get_plugins() as $list) {
            foreach ($list as $plugin) {
                if (empty($plugin->rootdir) || $plugin->versiondb === null) {
                    continue;
                }
                $real = realpath($plugin->rootdir);
                if (!$real || strpos($real, $realroot . '/') !== 0) {
                    continue;
                }
                $dirs[] = [
                    'path' => substr($real, strlen($realroot) + 1),
                    'component' => $plugin->component,
                    'standard' => (bool) $plugin->is_standard(),
                ];
            }
        }
        // Parents before children (subplugins live inside their parent plugin).
        usort($dirs, fn($a, $b) => strlen($a['path']) <=> strlen($b['path']));
        return $dirs;
    }

    /**
     * Download (zip) or fetch (git) the new core code.
     *
     * @param array $core entry from plan()
     * @param string $id
     * @param callable $out
     * @return array
     */
    protected static function prepare_core(array $core, string $id, callable $out): array {
        global $CFG;
        $core['tag'] = 'v' . $core['semver'];

        if (environment::uses_git()) {
            try {
                if (!empty($core['build'])) {
                    return self::prepare_core_git_build($core);
                }
                $git = environment::git_command();
                $cmd = $git . ' fetch --tags --quiet origin 2>&1';
                exec($cmd, $output, $rc);
                if ($rc !== 0) {
                    throw new moodle_exception('gitfetchfailed', 'local_autoupdate', '', implode("\n", $output));
                }
                $cmd = $git . ' rev-parse -q --verify '
                    . escapeshellarg('refs/tags/' . $core['tag']);
                exec($cmd, $output, $rc);
                if ($rc !== 0) {
                    throw new moodle_exception('gittagmissing', 'local_autoupdate', '', $core['tag']);
                }
                $core['method'] = 'git';
                return $core;
            } catch (\Throwable $e) {
                // E.g. no access to the git server: the download package works for git checkouts, too.
                $out(get_string('gitfallback', 'local_autoupdate', $e->getMessage()));
            }
        }

        $url = $core['download'];
        if ($url === '' && !empty($core['build'])) {
            // Plus versions are published as the latest weekly build of the branch.
            $url = sprintf(
                'https://download.moodle.org/download.php/direct/stable%d/moodle-latest-%d.zip',
                $core['branch'],
                $core['branch']
            );
        } else if ($url === '') {
            $url = sprintf(
                'https://download.moodle.org/download.php/direct/stable%d/moodle-%s.zip',
                $core['branch'],
                $core['semver']
            );
        }
        $file = environment::workdir() . '/stage/' . $id . '.zip';
        $out(get_string('downloading', 'local_autoupdate', $url));
        $ok = download_file_content($url, null, null, false, 900, 30, false, $file);
        if (!$ok || !is_file($file) || filesize($file) < 1024 * 1024) {
            @unlink($file);
            throw new moodle_exception('downloadfailed', 'local_autoupdate', '', $url);
        }
        if ($core['downloadmd5'] !== '' && md5_file($file) !== $core['downloadmd5']) {
            @unlink($file);
            throw new moodle_exception('checksumfailed', 'local_autoupdate', '', $url);
        }

        // Verify the package really contains the announced version.
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            @unlink($file);
            throw new moodle_exception('invalidpackage', 'local_autoupdate', '', 'zip');
        }
        $versionphp = null;
        foreach (['moodle/version.php', 'moodle/public/version.php'] as $candidate) {
            if (($content = $zip->getFromName($candidate)) !== false) {
                $versionphp = $content;
                break;
            }
        }
        $zip->close();
        if ($versionphp === null || !self::package_matches($versionphp, $core)) {
            @unlink($file);
            throw new moodle_exception('invalidpackage', 'local_autoupdate', '', $core['release']);
        }
        $core['method'] = 'zip';
        $core['package'] = $file;
        return $core;
    }

    /**
     * Whether a version.php matches the announced core update.
     *
     * A full release must match exactly. A plus version (weekly build) may be newer,
     * because a new weekly build can be published between the update check and the
     * download, but it must belong to the same branch.
     *
     * @param string $versionphp content of version.php
     * @param array $core entry from plan()
     * @return bool
     */
    protected static function package_matches(string $versionphp, array $core): bool {
        if (!preg_match('/\$version\s*=\s*([0-9.]+)/', $versionphp, $v)) {
            return false;
        }
        if (empty($core['build'])) {
            return abs((float) $v[1] - (float) $core['version']) < 0.001;
        }
        return preg_match('/\$branch\s*=\s*[\'"](\d+)/', $versionphp, $b) && (int) $b[1] === (int) $core['branch']
            && (float) $v[1] >= (float) $core['version'] - 0.001;
    }

    /**
     * Git installations: plus versions have no tag, so the head of the stable branch
     * (MOODLE_xxx_STABLE, updated with every weekly build) is checked out.
     *
     * @param array $core entry from plan()
     * @return array $core with 'tag' = commit to check out and 'method' = git
     */
    protected static function prepare_core_git_build(array $core): array {
        $git = environment::git_command();
        $branch = sprintf('MOODLE_%d_STABLE', $core['branch']);
        $output = [];
        exec($git . ' fetch --quiet origin ' . escapeshellarg($branch) . ' 2>&1', $output, $rc);
        if ($rc !== 0) {
            throw new moodle_exception('gitfetchfailed', 'local_autoupdate', '', implode("\n", $output));
        }
        $output = [];
        exec($git . ' rev-parse FETCH_HEAD 2>&1', $output, $rc);
        $commit = trim($output[0] ?? '');
        if ($rc !== 0 || !preg_match('/^[0-9a-f]{40}$/', $commit)) {
            throw new moodle_exception('gittagmissing', 'local_autoupdate', '', $branch);
        }
        $versionphp = '';
        foreach (['public/version.php', 'version.php'] as $file) {
            $output = [];
            exec($git . ' show ' . escapeshellarg($commit . ':' . $file) . ' 2>/dev/null', $output, $rc);
            if ($rc === 0) {
                $versionphp = implode("\n", $output);
                break;
            }
        }
        if (!self::package_matches($versionphp, $core)) {
            throw new moodle_exception('invalidpackage', 'local_autoupdate', '', $branch);
        }
        $core['tag'] = $commit;
        $core['method'] = 'git';
        return $core;
    }

    /**
     * Write the job file, install a fresh copy of the runner and start it.
     *
     * @param array $job
     * @param bool $foreground
     * @param callable $out
     * @param bool $verbose
     * @return string job id
     */
    protected static function launch(array $job, bool $foreground, callable $out, bool $verbose = false): string {
        global $CFG;
        $workdir = $job['workdir'];
        $id = $job['id'];

        // The runner must live outside the code base, because it replaces it.
        foreach (['run.php', 'engine.php', 'dbdump.php', 'archive.php', 'filesync.php'] as $file) {
            if (!copy($CFG->dirroot . '/local/autoupdate/runner/' . $file, $workdir . '/runner/' . $file)) {
                throw new moodle_exception('runnercopyfailed', 'local_autoupdate');
            }
        }
        $runner = $workdir . '/runner/run.php';
        // PHPMailer copy for e-mails when Moodle itself is broken after a failed rollback.
        @mkdir($workdir . '/runner/phpmailer', $CFG->directorypermissions ?? 02777, true);
        foreach (['Exception.php', 'PHPMailer.php', 'SMTP.php'] as $file) {
            @copy($CFG->libdir . '/phpmailer/src/' . $file, $workdir . '/runner/phpmailer/' . $file);
        }

        $jobfile = $workdir . '/jobs/' . $id . '.job.json';
        $old = umask(0077);
        file_put_contents($jobfile, json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        umask($old);
        @chmod($jobfile, 0600);

        $status = [
            'id' => $id, 'type' => $job['type'], 'trigger' => $job['trigger'], 'state' => 'starting',
            'step' => '', 'message' => '', 'created' => time(), 'updated' => time(), 'pid' => 0,
            'from' => $job['release'], 'to' => $job['core']['release'] ?? null,
            'rollbackto' => $job['rollbackto'] ?? null, 'store' => $job['store'] ?? null,
            'note' => $job['plan']['coreblocked'] ?? null,
        ];
        file_put_contents($workdir . '/jobs/' . $id . '.status.json', json_encode($status, JSON_PRETTY_PRINT));

        // The runner writes its own log (logs/<id>.log); stdout/stderr of a detached
        // runner only catch crashes and go to logs/<id>.out.
        // No time limit; the memory limit is passed on to all PHP processes of the run.
        $php = escapeshellarg($job['php']) . ' -d max_execution_time=0 -d memory_limit=' . escapeshellarg($job['memorylimit']);
        $cmd = $php . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($jobfile);

        if ($foreground) {
            $out(get_string('runnerstarted', 'local_autoupdate', $id));
            passthru($cmd . ($verbose ? ' --verbose' : '') . ' 2>&1');
            return $id;
        }

        $crashlog = $workdir . '/logs/' . $id . '.out';
        $setsid = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid ' : '';
        exec('nohup ' . $setsid . $cmd . ' --quiet > ' . escapeshellarg($crashlog) . ' 2>&1 < /dev/null &');
        $out(get_string('runnerstarted', 'local_autoupdate', $id));
        return $id;
    }
}
