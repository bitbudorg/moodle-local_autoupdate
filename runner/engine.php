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
 * Engine of the standalone update/rollback runner of local_autoupdate (see run.php).
 *
 * This file deliberately does NOT use Moodle: it replaces Moodle's code and database.
 *
 * Flow of an update job:
 *   maintenance on -> wait for cron -> backup (DB + code [+ dataroot])
 *   -> [core code swap -> composer] -> upgrade.php -> plugin updates -> upgrade.php
 *   -> health check -> maintenance off -> HTTP check
 *   On any error after the backup: automatic restore of that backup.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

// The runner works without Moodle (see run.php): no MOODLE_INTERNAL check is possible here.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
require_once(__DIR__ . '/dbdump.php');
require_once(__DIR__ . '/archive.php');
require_once(__DIR__ . '/filesync.php');

/**
 * The runner engine.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_autoupdate_runner {
    /** @var int Exception code: the run was cancelled before anything was changed. */
    private const ABORT = 4242;

    /** @var int Attempts of an update when plugins that cause failures are left out. */
    private const MAX_ATTEMPTS = 3;

    /** @var string[] Dataroot entries never included in a moodledata backup (caches, sessions and the
     * plugin's own directory with jobs, rollback points and backups: a backup never contains other backups).
     * trashdir is included: Moodle recovers deleted files from it, which keeps live backups consistent. */
    private const DATAROOT_EXCLUDES = ['cache', 'localcache', 'temp', 'sessions', 'lock',
        'local_autoupdate', 'climaintenance.html'];

    /** @var array */
    private $job;
    /** @var string */
    private $jobfile;
    /** @var string */
    private $id;
    /** @var string */
    private $logfile;
    /** @var string */
    private $statusfile;
    /** @var array */
    private $status = [];
    /** @var bool */
    private $quiet;
    /** @var resource|null */
    private $lock = null;
    /** @var bool */
    private $maintenancewasset = false;
    /** @var string|null */
    private $mysqlcnf = null;
    /** @var string Last non-empty output line of the last command (explains failures). */
    private $lastoutput = '';
    /** @var string[] Recent output lines of the last command (to find the plugin that caused a failure). */
    private $recentoutput = [];
    /** @var string[] Plugins that the current attempt took out of the code base: component => directory. */
    private $setasidedone = [];
    /** @var string Console output: quiet, progress (steps and important lines) or verbose (everything). */
    private $output = 'progress';
    /** @var array|null Owner of the code base: ['uid' => int, 'gid' => int, 'name' => ?string]. */
    private $codeowner = null;
    /** @var array|null Owner of the data directory (normally the web server user). */
    private $dataowner = null;
    /** @var int Permissions for new code files (taken from the existing version.php). */
    private $filemode = 0644;
    /** @var int Permissions for new code directories. */
    private $dirmode = 0755;
    /** @var bool Whether the maintenance page was written by this run. */
    private $maintenanceours = false;
    /** @var bool Whether the owner of the log file has been set. */
    private $logowned = false;

    /**
     * Constructor.
     *
     * @param string $jobfile
     * @param string $output quiet|progress|verbose
     */
    public function __construct(string $jobfile, string $output = 'progress') {
        $this->jobfile = $jobfile;
        $this->output = in_array($output, ['quiet', 'progress', 'verbose'], true) ? $output : 'progress';
        $this->quiet = $this->output === 'quiet';
        $job = json_decode((string) file_get_contents($jobfile), true);
        if (!is_array($job) || empty($job['id']) || empty($job['installroot']) || empty($job['workdir'])) {
            throw new InvalidArgumentException('Invalid job file');
        }
        $this->job = $job;
        $this->id = $job['id'];
        $this->logfile = $job['workdir'] . '/logs/' . $this->id . '.log';
        $this->statusfile = $job['workdir'] . '/jobs/' . $this->id . '.status.json';
        $existing = is_file($this->statusfile) ? json_decode((string) file_get_contents($this->statusfile), true) : null;
        $this->status = is_array($existing) ? $existing : ['id' => $this->id, 'type' => $job['type']];
    }

    // Main flow.

    /**
     * Run the job.
     *
     * @return int exit code (0 success, 1 failed/rolled back, 2 rollback failed, 3 not started)
     */
    public function main(): int {
        @set_time_limit(0);
        ignore_user_abort(true);
        // New code must stay readable for the web server; secrets and backups get explicit modes.
        umask(0022);
        // The code directory is replaced while the runner works: never stay inside it.
        @chdir($this->job['workdir']);

        $lockfile = $this->job['workdir'] . '/runner.lock';
        $this->lock = fopen($lockfile, 'c');
        $wstat = @stat($this->job['workdir']);
        if ($wstat) {
            $this->own($lockfile, ['uid' => $wstat['uid'], 'gid' => $wstat['gid']]);
        }
        if (!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)) {
            $this->log('Another runner is active - giving up.');
            $this->set_state('failed', 'lock', 'Another update/rollback is running.');
            return 3;
        }
        $this->status['pid'] = getmypid();
        $this->status['started'] = time();
        $this->status['steps'] = $this->plan_steps();
        $this->status['stepsdone'] = [];
        $this->set_state('running', 'start');
        $this->detect_ownership();
        $this->log(sprintf(
            'local_autoupdate runner, job %s (%s, trigger %s), Moodle %s at %s',
            $this->id,
            $this->job['type'],
            $this->job['trigger'],
            $this->job['release'],
            $this->job['installroot']
        ));

        try {
            if ($this->job['type'] === 'backup') {
                $rc = $this->do_backup();
            } else {
                $rc = $this->job['type'] === 'rollback' ? $this->do_rollback() : $this->do_update();
            }
        } catch (Throwable $e) {
            $this->log('UNEXPECTED: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            $this->set_state('rollbackfailed', 'internal', $e->getMessage());
            $this->send_mail($this->label('mail_internal_subject'), $e->getMessage() . "\n\nLog: " . $this->logfile
                . "\n\n" . $this->log_tail(40));
            $rc = 2;
        }

        $this->status['finished'] = time();
        $this->step('done');
        $this->cleanup();
        $this->report();
        flock($this->lock, LOCK_UN);
        return $rc;
    }

    /**
     * Update job.
     *
     * @return int
     */
    private function do_update(): int {
        $core = $this->job['core'] ?? null;

        try {
            if ($this->presync()) {
                // Pro: copy moodledata while the site is still running, so that only the changes have to be
                // copied in maintenance mode (rsync or the built-in synchronisation).
                $this->step('presync');
                $this->sync_dataroot($this->mirror_dir(), null, 'Pre-sync of moodledata (site still running)');
            }
            $this->step('maintenance');
            $this->maintenance_on();
            $this->wait_for_cron();
            $this->step('backup');
            $backupid = $this->create_backup('pre-update');
        } catch (Throwable $e) {
            // Nothing was changed yet.
            $this->log('ERROR before any change: ' . $e->getMessage());
            $this->maintenance_off();
            $this->set_state($e->getCode() === self::ABORT ? 'aborted' : 'failed', 'backup', $e->getMessage());
            return 1;
        }
        $this->status['backupid'] = $backupid;

        // Plugins that make the upgrade fail are taken out and the update is tried again
        // (setting "disable"), at most MAX_ATTEMPTS times; each attempt starts from the backup.
        for ($attempt = 1;; $attempt++) {
            try {
                $this->run_update_steps($core);
                $this->status['newrelease'] = $this->read_release();
                $this->set_state('success', 'done', 'Update finished: ' . $this->status['newrelease']);
                $this->log('SUCCESS');
                return 0;
            } catch (Throwable $e) {
                $this->log('ERROR: ' . $e->getMessage());
                $this->status['error'] = $e->getMessage();
                $this->mark_backup($backupid, ['failedrun' => true, 'protected' => true]);
                $retry = $attempt < self::MAX_ATTEMPTS ? $this->retry_without_culprit() : null;
                if ($retry === null) {
                    return $this->rollback_after_failure($backupid, $e->getMessage());
                }
                // Back to the state of the backup, maintenance mode stays on, then the next attempt.
                if ($this->rollback_after_failure($backupid, $e->getMessage(), false) !== 0) {
                    return 2;
                }
                $this->log('Attempt ' . ($attempt + 1) . ': ' . $retry);
                $this->status['attempt'] = $attempt + 1;
                $this->status['steps'] = $this->plan_steps();
                $this->status['stepsdone'] = ['maintenance', 'backup'];
                $this->set_state('running', 'backup', $retry);
            }
        }
    }

    /**
     * The steps of an update after the backup.
     *
     * @param array|null $core
     * @return void
     */
    private function run_update_steps(?array $core): void {
        $this->setasidedone = [];
        if ($core) {
            $this->set_aside_plugins();
            $this->step('core');
            $this->log(sprintf('Updating core %s -> %s (%s)', $this->job['release'], $core['release'], $core['method']));
            if ($core['method'] === 'git') {
                $this->swap_core_git($core);
            } else {
                $this->swap_core_zip($core);
            }
            $this->step('upgrade');
            $this->upgrade();
        }
        if (!empty($this->job['plugins']) || $this->setasidedone) {
            $this->step('plugins');
            $this->update_plugins();
            $this->put_back_plugins();
            $this->step('upgradeplugins');
            $this->upgrade();
        }
        $this->step('healthcheck');
        $this->repair_code();
        $this->healthcheck(false);
        $this->purge_caches();
        $this->maintenance_off();
        if (!empty($this->job['httpcheck'])) {
            $this->step('httpcheck');
            try {
                $this->healthcheck(true);
            } catch (Throwable $e) {
                $this->maintenance_on();
                throw $e;
            }
        }
        $this->report_disabled_plugins();
    }

    // Incompatible plugins.

    /**
     * Move the plugins listed in the job out of the code base before the core update
     * (see compatibility::setaside()). Their data stays in the database.
     *
     * @return void
     */
    private function set_aside_plugins(): void {
        $root = $this->job['installroot'];
        $base = $this->job['workdir'] . '/setaside/' . $this->id;
        foreach ((array) ($this->job['setaside'] ?? []) as $component => $p) {
            $src = $root . '/' . $p['path'];
            if (!is_dir($src)) {
                continue;
            }
            @mkdir($base, 0750, true);
            $dst = $base . '/' . $component;
            $this->rrmdir($dst);
            if (!@rename($src, $dst)) {
                $this->copy_path($src, $dst);
                $this->rrmdir($src);
            }
            $this->setasidedone[$component] = $dst;
            $this->log(sprintf('Plugin %s taken out of the code base for the update (%s): %s', $component, $p['action'], $dst));
        }
        if ($this->setasidedone) {
            $this->own($base, $this->dataowner, true);
        }
    }

    /**
     * After the plugin step: put back plugins that were only taken out because a plugin they
     * depend on was reinstalled, provided that plugin is back. Report what stays out.
     *
     * @return void
     */
    private function put_back_plugins(): void {
        $root = $this->job['installroot'];
        $setaside = (array) ($this->job['setaside'] ?? []);
        $disabled = [];
        foreach ($this->setasidedone as $component => $dir) {
            $p = $setaside[$component];
            $target = $root . '/' . $p['path'];
            if (is_dir($target)) {
                // Reinstalled by the plugin step.
                $this->log('Plugin ' . $component . ' reinstalled in a version for the new Moodle version');
                continue;
            }
            if ($p['action'] === 'restore') {
                $this->copy_path($dir, $target);
                $this->own($target, $this->codeowner, true);
                $this->log('Plugin ' . $component . ' put back');
                continue;
            }
            $disabled[$component] = $dir;
            $this->log('Plugin ' . $component . ' stays out of the code base (incompatible). Its code is kept in ' . $dir);
        }
        $this->status['disabledplugins'] = $disabled;
    }

    /**
     * Log the plugins that the successful update left out.
     *
     * @return void
     */
    private function report_disabled_plugins(): void {
        if (!empty($this->status['disabledplugins'])) {
            $this->log('Disabled plugins (data kept, code moved): ' . implode(', ', array_keys($this->status['disabledplugins'])));
        }
    }

    /**
     * After a failed attempt: find the additional plugin that caused it (setting "disable"),
     * add it to the plugins to leave out (or to skip its update) and describe the next attempt.
     *
     * @return string|null description of the retry, null if no retry makes sense
     */
    private function retry_without_culprit(): ?string {
        if (($this->job['compatmode'] ?? 'disable') !== 'disable') {
            return null;
        }
        $additional = [];
        foreach ((array) $this->job['plugindirs'] as $p) {
            if (empty($p['standard']) && $p['component'] !== 'local_autoupdate') {
                $additional[$p['component']] = $p['path'];
            }
        }
        $culprits = $this->culprits(array_keys($additional));
        if (!$culprits) {
            return null;
        }
        $failedstep = (string) ($this->status['step'] ?? '');
        $updated = array_keys((array) json_decode((string) @file_get_contents(
            $this->job['workdir'] . '/jobs/' . $this->id . '.plugins.json'
        ), true));
        $texts = [];
        foreach ($culprits as $component) {
            if (
                $failedstep === 'upgradeplugins' && in_array($component, $updated, true)
                    && !in_array($component, (array) $this->job['skipupdates'], true)
            ) {
                // The new version of the plugin fails: keep the installed version (and remember it, so that
                // later runs do not try this version again).
                $this->job['skipupdates'][] = $component;
                $tried = (array) json_decode((string) @file_get_contents(
                    $this->job['workdir'] . '/jobs/' . $this->id . '.plugins.json'
                ), true);
                $this->status['skippedupdates'][$component] = $tried[$component]['to'] ?? null;
                $texts[] = 'without the update of ' . $component;
            } else if (!isset($this->job['setaside'][$component]) || $this->job['setaside'][$component]['action'] !== 'disable') {
                $this->job['setaside'][$component] = ['path' => $additional[$component], 'action' => 'disable'];
                $texts[] = 'without plugin ' . $component;
            }
        }
        return $texts ? 'retrying ' . implode(', ', $texts) : null;
    }

    /**
     * Additional plugins named in the output of the failed command: the plugin list of
     * "Dependencies check failed for ...", otherwise the plugin upgrade.php was working on.
     *
     * @param string[] $additional components of the additional plugins
     * @return string[]
     */
    private function culprits(array $additional): array {
        $lines = $this->recentoutput;
        foreach ($lines as $line) {
            if (preg_match('/(?:Dependencies check failed for|pluginscheckfailed)\s*:?\s*(.+)$/i', $line, $m)) {
                $found = array_values(array_intersect(array_map('trim', preg_split('/[,\s]+/', $m[1])), $additional));
                if ($found) {
                    return $found;
                }
            }
        }
        // E.g. 'Plugin "local_foo" 2025010100 does not support this version of Moodle 500'.
        $named = [];
        foreach ($lines as $line) {
            if (preg_match_all('/Plugin "([a-z][a-z0-9]*_[a-z0-9_]+)"/', $line, $all)) {
                $named = array_merge($named, $all[1]);
            }
        }
        $named = array_values(array_unique(array_intersect($named, $additional)));
        if ($named) {
            return $named;
        }
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if (preg_match('/^-->\s*([a-z][a-z0-9]*_[a-z0-9_]+)\s*$/', trim($lines[$i]), $m)) {
                return in_array($m[1], $additional, true) ? [$m[1]] : [];
            }
        }
        return [];
    }

    /**
     * Manual rollback job: secure the current state, then restore the chosen backup.
     *
     * @return int
     */
    private function do_rollback(): int {
        $target = (string) $this->job['rollbackto'];
        $store = (string) ($this->job['store'] ?? 'rollback');
        try {
            $this->step('maintenance');
            $this->maintenance_on();
            $this->wait_for_cron();
            $this->step('backup');
            $safety = $this->create_backup('pre-rollback');
        } catch (Throwable $e) {
            $this->log('ERROR before any change: ' . $e->getMessage());
            $this->maintenance_off();
            $this->set_state($e->getCode() === self::ABORT ? 'aborted' : 'failed', 'backup', $e->getMessage());
            return 1;
        }
        $this->status['backupid'] = $safety;

        try {
            $this->step('restore');
            $this->restore_backup($target, $store);
            $this->step('healthcheck');
            $this->purge_caches();
            $this->healthcheck(false);
            $this->maintenance_off();
            if (!empty($this->job['httpcheck'])) {
                $this->step('httpcheck');
                try {
                    $this->healthcheck(true);
                } catch (Throwable $e) {
                    $this->maintenance_on();
                    throw $e;
                }
            }
            $this->status['newrelease'] = $this->read_release();
            $this->set_state('success', 'done', 'Restored backup ' . $target);
            $this->log('SUCCESS');
            return 0;
        } catch (Throwable $e) {
            $this->log('ERROR: ' . $e->getMessage());
            $this->status['error'] = $e->getMessage();
            $this->mark_backup($safety, ['protected' => true]);
            return $this->rollback_after_failure($safety, $e->getMessage());
        }
    }

    /**
     * Backup job (Pro): a complete, consistent backup while the site keeps running.
     *
     * Order: moodledata (first pass), database (one consistent snapshot), code, moodledata again
     * (only the changes, including trashdir). Every file the database snapshot refers to is
     * therefore contained - either in filedir or in trashdir, from where Moodle recovers it.
     *
     * @return int
     */
    private function do_backup(): int {
        try {
            $this->step('backup');
            $id = $this->create_backup((string) ($this->job['origin'] ?? 'manual'), 'backup');
            $this->status['backupid'] = $id;
            $this->set_state('success', 'done', 'Backup ' . $id . ' created');
            $this->log('SUCCESS');
            return 0;
        } catch (Throwable $e) {
            $this->log('ERROR: ' . $e->getMessage());
            $this->set_state('failed', 'backup', $e->getMessage());
            return 1;
        }
    }

    /**
     * Restore $backupid after a failure. Leaves maintenance mode on if that fails too.
     *
     * @param string $backupid
     * @param string $reason
     * @param bool $final false: an attempt is followed by another one (maintenance mode stays on)
     * @return int 1 rolled back, 2 rollback failed, 0 restored for the next attempt
     */
    private function rollback_after_failure(string $backupid, string $reason, bool $final = true): int {
        // The remaining planned steps are replaced by the rollback.
        $done = $this->status['stepsdone'] ?? [];
        $current = (string) ($this->status['step'] ?? '');
        $this->status['failedstep'] = $current;
        $this->status['steps'] = array_values(array_unique(array_merge($done, [$current, 'rollback', 'done'])));
        $this->step('rollback');
        $this->set_state('rollingback', 'rollback', $reason);
        $this->log('Starting automatic rollback to backup ' . $backupid);
        try {
            $this->maintenance_on();
            $this->restore_backup($backupid);
            $this->purge_caches();
            $this->healthcheck(false);
            if (!$final) {
                $this->log('Restored backup ' . $backupid . ' for the next attempt');
                return 0;
            }
            $this->maintenance_off();
            if (!empty($this->job['httpcheck'])) {
                try {
                    $this->healthcheck(true);
                } catch (Throwable $e) {
                    $this->log('WARNING: HTTP check after rollback failed: ' . $e->getMessage());
                }
            }
            $this->status['newrelease'] = $this->read_release();
            $this->status['disabledplugins'] = [];
            // The restored code contains the plugins again: their set-aside copies are not needed.
            try {
                $this->rrmdir($this->job['workdir'] . '/setaside/' . $this->id);
            } catch (Throwable $ignored) {
                $this->log('WARNING: ' . $ignored->getMessage());
            }
            $this->set_state('rolledback', 'done', $reason);
            $this->log('ROLLBACK SUCCESSFUL - site restored to ' . $this->status['newrelease']);
            return 1;
        } catch (Throwable $e) {
            $this->log('ROLLBACK FAILED: ' . $e->getMessage());
            $this->log('The site stays in maintenance mode. Restore backup ' . $backupid . ' by hand, see '
                . $this->store_dir('rollback') . '/' . $backupid . '/RESTORE.txt');
            $this->set_state('rollbackfailed', 'rollback', $reason . ' / rollback: ' . $e->getMessage());
            $this->send_rollback_failed_mail($backupid, $reason, $e->getMessage());
            return 2;
        }
    }

    // Maintenance and cron.

    /**
     * Enable CLI maintenance mode (also blocks new cron runs).
     *
     * The maintenance page shows the progress to everybody and carries the progress
     * data as JSON for the admin's progress page, because Moodle answers every web
     * request with this page while the update runs.
     *
     * @return void
     */
    private function maintenance_on(): void {
        $file = $this->job['dataroot'] . '/climaintenance.html';
        if (is_file($file) && !$this->maintenanceours) {
            if (!isset($this->status['maintenancebefore'])) {
                $this->maintenancewasset = true;
                $this->status['maintenancebefore'] = true;
            }
            return;
        }
        $this->status['maintenancebefore'] = $this->status['maintenancebefore'] ?? false;
        $this->maintenanceours = true;
        $this->write_maintenance_page();
        $this->log('Maintenance mode enabled');
    }

    /**
     * Disable maintenance mode unless it was active before the run.
     *
     * @return void
     */
    private function maintenance_off(): void {
        if ($this->maintenancewasset) {
            $this->log('Maintenance mode was active before the run - leaving it on');
            return;
        }
        $file = $this->job['dataroot'] . '/climaintenance.html';
        if (is_file($file)) {
            @unlink($file);
            $this->log('Maintenance mode disabled');
        }
        $this->maintenanceours = false;
    }

    /**
     * Write the maintenance page with the current progress.
     *
     * @return void
     */
    private function write_maintenance_page(): void {
        $file = $this->job['dataroot'] . '/climaintenance.html';
        $percent = $this->percent();
        $step = $this->label('step_' . ($this->status['step'] ?? 'maintenance'));
        $data = [
            'job' => $this->id,
            'state' => $this->status['state'] ?? 'running',
            'step' => $this->status['step'] ?? '',
            'steps' => $this->status['steps'] ?? [],
            'stepsdone' => $this->status['stepsdone'] ?? [],
            'percent' => $percent,
            'started' => $this->status['started'] ?? time(),
            'updated' => time(),
        ];
        $e = fn($text) => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="' . $e($this->label('lang')) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta http-equiv="refresh" content="20"><title>' . $e($this->label('maintenance_title')) . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;background:#f5f6f8;color:#1d2125;margin:0}'
            . 'main{max-width:560px;margin:12vh auto;background:#fff;border-radius:8px;padding:32px;'
            . 'box-shadow:0 2px 12px rgba(0,0,0,.08)}h1{font-size:1.4rem;margin:0 0 12px}'
            . '.bar{height:12px;background:#e9ecef;border-radius:6px;overflow:hidden;margin:24px 0 8px}'
            . '.bar div{height:100%;background:#0f6cbf}.step{color:#6a737b;font-size:.9rem}</style></head><body><main>'
            . '<h1>' . $e($this->label('maintenance_title')) . '</h1><p>' . $e($this->label('maintenance_text')) . '</p>'
            . '<div class="bar"><div style="width:' . $percent . '%"></div></div>'
            . '<div class="step">' . $e($step) . ' &middot; ' . $percent . ' %</div></main>'
            . '<script type="application/json" id="local-autoupdate-progress">'
            . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . '</script></body></html>';
        $tmp = $file . '.tmp' . getmypid();
        if (file_put_contents($tmp, $html) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write the maintenance page ' . $file);
        }
        @chmod($file, 0644);
        $this->own($file, $this->dataowner);
    }

    /**
     * Wait until no Moodle cron process of this site is running.
     *
     * @return void
     */
    private function wait_for_cron(): void {
        $max = (int) ($this->job['maxwait'] ?? 600);
        $deadline = time() + $max;
        sleep(min(5, $max));
        $asked = false;
        while (true) {
            $procs = $this->cron_processes();
            if (!$procs) {
                return;
            }
            if (!$asked && function_exists('posix_kill')) {
                // A cron process with "keep alive" (Moodle default: 3 minutes) keeps running tasks although
                // maintenance mode is on. SIGTERM makes Moodle's cron finish the current task and exit.
                $this->log('Asking running cron processes to finish their current task and stop (SIGTERM): PID '
                    . implode(', ', $procs));
                foreach ($procs as $pid) {
                    @posix_kill($pid, 15);
                }
                $asked = true;
                sleep(2);
                continue;
            }
            if (time() >= $deadline) {
                throw new RuntimeException('Cron processes still running after ' . $max . 's: PID '
                    . implode(', ', $procs), self::ABORT);
            }
            $this->log('Waiting for running cron processes: PID ' . implode(', ', $procs));
            sleep(10);
        }
    }

    /**
     * PIDs of cron/task processes of this site (Linux /proc).
     *
     * @return int[]
     */
    private function cron_processes(): array {
        if (!is_dir('/proc')) {
            return [];
        }
        $root = $this->job['installroot'];
        $mine = [getmypid(), function_exists('posix_getppid') ? posix_getppid() : 0];
        $pids = [];
        foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
            $pid = (int) basename($dir);
            if (in_array($pid, $mine, true)) {
                continue;
            }
            $cmd = @file_get_contents($dir . '/cmdline');
            if (!$cmd || !preg_match('~admin/cli/(cron|adhoc_task|scheduled_task)\.php~', $cmd)) {
                continue;
            }
            // Only the PHP processes themselves (not wrappers such as runuser, sudo or sh -c).
            if (!preg_match('~(^|/)php[0-9.]*$~', explode("\0", $cmd)[0])) {
                continue;
            }
            $cwd = @readlink($dir . '/cwd') ?: '';
            if (strpos($cmd, $root) !== false || strpos($cwd . '/', $root . '/') === 0) {
                $pids[] = $pid;
            }
        }
        return $pids;
    }

    // Backup and restore.

    /**
     * Create a backup: a rollback point (database and code, moodledata if chosen) in maintenance
     * mode, or a complete backup of the running site (store "backup", Pro).
     *
     * @param string $origin pre-update|pre-rollback|scheduled|manual
     * @param string $store rollback|backup
     * @return string backup id
     */
    private function create_backup(string $origin, string $store = 'rollback'): string {
        $id = date('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $dir = $this->store_dir($store) . '/' . $id;
        if (!@mkdir($dir, 0750, true)) {
            throw new RuntimeException('Cannot create backup directory ' . $dir);
        }
        $manifest = [
            'id' => $id,
            'created' => time(),
            'origin' => $origin,
            'jobid' => $this->id,
            'status' => 'incomplete',
            'release' => $this->read_release() ?: $this->job['release'],
            'version' => $this->job['version'],
            'branch' => $this->job['branch'],
            'installroot' => $this->job['installroot'],
            'publicdir' => $this->job['publicdir'],
            'dbtype' => $this->job['db']['type'],
            'prefix' => $this->job['db']['prefix'],
            'dataroot' => false,
            'kind' => $store,
            'method' => $this->job['method'],
        ];
        $withdata = $store === 'backup' ? !empty($this->job['backupmoodledata']) : !empty($this->job['rbmoodledata']);
        $this->write_json($dir . '/manifest.json', $manifest);
        $this->log('Creating backup ' . $id . ' in ' . $dir);

        try {
            $this->check_db_privileges();
            if ($store === 'backup') {
                // Live backup: moodledata before and after the database snapshot (see do_backup()).
                if ($withdata) {
                    $manifest['dataroot'] = $this->backup_dataroot_live($dir, 1);
                }
                $manifest['dbmethod'] = $this->backup_db($dir);
                $this->backup_code($dir);
                if ($withdata) {
                    $this->backup_dataroot_live($dir, 2);
                }
            } else {
                $manifest['dbmethod'] = $this->backup_db($dir);
                $this->backup_code($dir);
                if ($withdata) {
                    $manifest['dataroot'] = $this->backup_dataroot_rollback($dir, $id);
                }
            }
        } catch (Throwable $e) {
            // An incomplete backup is useless - remove it to free the space.
            try {
                $this->rrmdir($dir);
            } catch (Throwable $ignored) {
                $manifest['status'] = 'failed';
                $manifest['error'] = $e->getMessage();
                $this->write_json($dir . '/manifest.json', $manifest);
            }
            throw $e;
        }
        $manifest['status'] = 'complete';
        $manifest['finished'] = time();
        $this->write_json($dir . '/manifest.json', $manifest);
        $this->write_restore_instructions($dir, $manifest);
        // Backups contain the whole database: readable only for the owner (web server user, for the plugin pages).
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                // Files only: the moodledata snapshot directory must stay traversable.
                @chmod($file, 0640);
            }
        }
        @chmod($dir, 0750);
        $this->own($dir, $this->dataowner, true);
        $this->log('Backup ' . $id . ' complete');
        return $id;
    }

    /**
     * Restore a backup (code, database and - if contained - dataroot).
     *
     * @param string $id
     * @param string $store rollback|backup
     * @return void
     */
    private function restore_backup(string $id, string $store = 'rollback'): void {
        if (!preg_match('/^[0-9A-Za-z_-]+$/', $id)) {
            throw new RuntimeException('Invalid backup id');
        }
        $dir = $this->store_dir($store) . '/' . $id;
        $manifest = json_decode((string) @file_get_contents($dir . '/manifest.json'), true);
        if (!is_array($manifest) || ($manifest['status'] ?? '') !== 'complete') {
            throw new RuntimeException('Backup ' . $id . ' is missing or incomplete');
        }
        if (
            $manifest['installroot'] !== $this->job['installroot'] || $manifest['dbtype'] !== $this->job['db']['type']
            || $manifest['prefix'] !== $this->job['db']['prefix']
        ) {
            throw new RuntimeException('Backup ' . $id . ' belongs to another installation');
        }
        $this->log('Restoring backup ' . $id . ' (' . ($manifest['release'] ?? '?') . ')');

        // Verify everything before deleting anything.
        $code = $this->archive_file($dir, 'code');
        $this->verify_archive($code);
        $data = $this->dataroot_source($dir, $manifest);
        if ($data && $data['type'] === 'archive') {
            $this->verify_archive($data['path']);
        }

        $this->restore_code($code);
        $this->repair_code();
        $this->restore_db($dir, $manifest);
        if ($data) {
            $this->restore_dataroot($data);
        } else if (!empty($manifest['dataroot'])) {
            $this->log('WARNING: the moodledata copy of this backup is no longer available - moodledata not restored');
        }
        $this->log('Backup ' . $id . ' restored');
    }

    // Archives: tar when available, otherwise the built-in ZIP archive.

    /**
     * Whether a configured external program can be used.
     *
     * @param string $name tar|mysqldump|mysql|pgdump|pgrestore|git|composer
     * @return bool
     */
    private function has_tool(string $name): bool {
        $path = (string) ($this->job['tools'][$name] ?? '');
        return $path !== '' && @is_file($path) && @is_executable($path);
    }

    /**
     * Archive file of a backup (code or dataroot), whichever format it was written in.
     *
     * @param string $dir backup directory
     * @param string $what code|dataroot
     * @return string
     */
    private function archive_file(string $dir, string $what): string {
        foreach (['.tar.gz', '.zip'] as $ext) {
            if (is_file($dir . '/' . $what . $ext)) {
                return $dir . '/' . $what . $ext;
            }
        }
        throw new RuntimeException('Backup has no ' . $what . ' archive');
    }

    /**
     * Archive a directory: tar.gz with tar, otherwise ZIP with the built-in archive class.
     *
     * @param string $src directory
     * @param string $dir backup directory
     * @param string $what code|dataroot (file name)
     * @param string[] $excludes paths relative to $src
     * @return string archive file
     */
    private function create_archive(string $src, string $dir, string $what, array $excludes): string {
        if ($this->has_tool('tar')) {
            $file = $dir . '/' . $what . '.tar.gz';
            $cmd = [$this->tool('tar'), '-czf', $file];
            foreach ($excludes as $rel) {
                $cmd[] = '--exclude=./' . $rel;
            }
            array_push($cmd, '-C', $src, '.');
            try {
                $this->must($cmd);
                $this->verify_archive($file);
                return $file;
            } catch (Throwable $e) {
                $this->log('WARNING: tar failed (' . $e->getMessage() . ') - using the built-in archive instead');
                @unlink($file);
            }
        }
        $file = $dir . '/' . $what . '.zip';
        $this->log('Built-in archive (PHP ZipArchive): ' . $src);
        $n = local_autoupdate_archive::create($src, $file, $excludes);
        $this->log('Archived ' . $n . ' entries');
        $this->verify_archive($file);
        return $file;
    }

    /**
     * Check that an archive is readable.
     *
     * @param string $file
     * @return void
     */
    private function verify_archive(string $file): void {
        if (substr($file, -4) === '.zip') {
            local_autoupdate_archive::verify($file);
        } else if ($this->has_tool('tar')) {
            $this->must([$this->tool('tar'), '-tzf', $file], ['stdout' => '/dev/null']);
        } else {
            $in = gzopen($file, 'rb');
            while ($in && !gzeof($in)) {
                if (gzread($in, 1048576) === false) {
                    break;
                }
            }
            $ok = $in && gzeof($in);
            if ($in) {
                gzclose($in);
            }
            if (!$ok) {
                throw new RuntimeException('Archive ' . $file . ' is damaged');
            }
        }
    }

    /**
     * Extract an archive into a directory.
     *
     * @param string $file
     * @param string $dest
     * @return void
     */
    private function extract_archive(string $file, string $dest): void {
        if (substr($file, -4) === '.zip') {
            local_autoupdate_archive::extract($file, $dest);
        } else if ($this->has_tool('tar')) {
            $this->must([$this->tool('tar'), '-xzpf', $file, '-C', $dest]);
        } else {
            // A tar archive from an earlier run, tar is gone now: PHP can read it, too (modes are repaired afterwards).
            $this->log('tar not available - extracting ' . basename($file) . ' with PharData');
            $phar = new PharData($file);
            $phar->extractTo($dest, null, true);
        }
    }

    /**
     * Archive the code base.
     *
     * @param string $dir
     * @return void
     */
    private function backup_code(string $dir): void {
        $this->log('Archiving code ' . $this->job['installroot']);
        $this->create_archive($this->job['installroot'], $dir, 'code', $this->protected_paths());
    }

    /**
     * Replace the code base with the archived one.
     *
     * @param string $file code archive
     * @return void
     */
    private function restore_code(string $file): void {
        $root = $this->job['installroot'];
        $this->log('Restoring code to ' . $root);
        // After a failed swap the root may be half empty - the manifest check
        // in restore_backup() already proved that this is the right directory.
        $this->clear_dir($root, true);
        $this->extract_archive($file, $root);
        if (!$this->find_version_php($root)) {
            throw new RuntimeException('Restored code has no version.php');
        }
    }

    // Moodledata.

    /**
     * Store directory of rollback points or backups.
     *
     * @param string $store rollback|backup
     * @return string
     */
    private function store_dir(string $store): string {
        return $store === 'backup' ? (string) $this->job['backupdir'] : (string) $this->job['rollbackdir'];
    }

    /**
     * Whether rsync is usable.
     *
     * @return bool
     */
    private function has_rsync(): bool {
        return $this->has_tool('rsync');
    }

    /**
     * Whether moodledata is pre-synchronised before maintenance mode (Pro; rsync or built-in).
     *
     * @return bool
     */
    private function presync(): bool {
        return $this->job['type'] === 'update' && !empty($this->job['rbmoodledata']) && !empty($this->job['presync']);
    }

    /**
     * Synchronise a directory like "rsync -a --delete": with rsync if available, otherwise with the
     * built-in synchronisation in PHP (same result, slower for very many files).
     *
     * @param string $src
     * @param string $dest
     * @param string[] $excludes paths relative to $src (neither copied nor deleted)
     * @param string|null $linkdest unchanged files become hard links to this earlier copy
     * @return void
     */
    private function sync_dir(string $src, string $dest, array $excludes, ?string $linkdest = null): void {
        if ($this->has_rsync()) {
            $cmd = [$this->tool('rsync'), '-a', '--delete', '--numeric-ids'];
            foreach ($excludes as $rel) {
                $cmd[] = '--exclude=/' . $rel;
            }
            if ($linkdest && is_dir($linkdest)) {
                $cmd[] = '--link-dest=' . $linkdest;
            }
            $cmd[] = rtrim($src, '/') . '/';
            $cmd[] = rtrim($dest, '/') . '/';
            try {
                $this->must($cmd);
                return;
            } catch (Throwable $e) {
                $this->log('WARNING: rsync failed (' . $e->getMessage() . ') - using the built-in synchronisation instead');
            }
        } else {
            $this->log('rsync not available - built-in synchronisation (PHP)');
        }
        $stats = local_autoupdate_filesync::sync($src, $dest, $excludes, $linkdest);
        $mb = number_format($stats['bytes'] / 1048576, 1);
        $this->log("{$stats['copied']} files copied ({$mb} MB), {$stats['linked']} hard-linked, "
            . "{$stats['unchanged']} unchanged, {$stats['deleted']} deleted");
    }

    /**
     * Directory with the moodledata copy of the latest rollback point (pre-sync).
     *
     * @return string
     */
    private function mirror_dir(): string {
        return $this->store_dir('rollback') . '/moodledata-mirror';
    }

    /**
     * Entries of moodledata that are never copied: caches, sessions, the plugin's own directory,
     * backup directories inside moodledata and the exclusions from the settings.
     *
     * @return string[] paths relative to moodledata
     */
    private function dataroot_excludes(): array {
        $excludes = self::DATAROOT_EXCLUDES;
        foreach (['rollbackdir', 'backupdir'] as $key) {
            if (!empty($this->job[$key])) {
                $rel = $this->relative_inside($this->job[$key], $this->job['dataroot']);
                if ($rel !== null && $rel !== '') {
                    $excludes[] = $rel;
                }
            }
        }
        foreach ((array) ($this->job['excludes'] ?? []) as $rel) {
            $rel = trim(str_replace('\\', '/', (string) $rel), '/');
            if ($rel !== '' && strpos($rel, '..') === false) {
                $excludes[] = $rel;
            }
        }
        return array_values(array_unique($excludes));
    }

    /**
     * Copy moodledata into a directory (only changes are transferred).
     *
     * @param string $dest target directory
     * @param string|null $linkdest unchanged files are hard links to this earlier copy (saves space)
     * @param string $what log text
     * @return void
     */
    private function sync_dataroot(string $dest, ?string $linkdest, string $what): void {
        $this->log($what . ': ' . $this->job['dataroot'] . ' -> ' . $dest);
        if (!is_dir($dest) && !@mkdir($dest, 0750, true)) {
            throw new RuntimeException('Cannot create ' . $dest);
        }
        $start = time();
        $this->sync_dir($this->job['dataroot'], $dest, $this->dataroot_excludes(), $linkdest);
        $this->log('moodledata copied in ' . (time() - $start) . ' s');
    }

    /**
     * Moodledata for a rollback point (in maintenance mode): with pre-sync only the changes are
     * copied into the mirror, otherwise moodledata is archived (slow for large sites).
     *
     * @param string $dir rollback point directory
     * @param string $id rollback point id
     * @return string how moodledata is kept: mirror|archive
     */
    private function backup_dataroot_rollback(string $dir, string $id): string {
        if ($this->presync()) {
            $mirror = $this->mirror_dir();
            $this->sync_dataroot($mirror, null, 'Copying the changes of moodledata (maintenance mode)');
            // The mirror belongs to the newest rollback point; older points lose their moodledata copy.
            file_put_contents($mirror . '/.local_autoupdate_point', $id);
            return 'mirror';
        }
        $this->log('Archiving moodledata ' . $this->job['dataroot'] . ' (this may take a while)');
        $this->create_archive($this->job['dataroot'], $dir, 'dataroot', $this->dataroot_excludes());
        return 'archive';
    }

    /**
     * Moodledata for a live backup (Pro): a snapshot directory whose unchanged files are hard links
     * to the previous backup (fast, little space, every snapshot complete). Pass 2 copies what
     * changed while the database was dumped. rsync is used if available, otherwise the built-in
     * synchronisation does the same.
     *
     * @param string $dir backup directory
     * @param int $pass 1|2
     * @return string snapshot
     */
    private function backup_dataroot_live(string $dir, int $pass): string {
        $previous = null;
        foreach (array_reverse(glob($this->store_dir('backup') . '/*/moodledata', GLOB_ONLYDIR) ?: []) as $candidate) {
            if (dirname($candidate) !== $dir) {
                $previous = $candidate;
                break;
            }
        }
        $this->sync_dataroot($dir . '/moodledata', $previous, $pass === 1
            ? 'moodledata snapshot' . ($previous ? ' (unchanged files linked to ' . basename(dirname($previous)) . ')' : '')
            : 'moodledata: changes since the first pass');
        return 'snapshot';
    }

    /**
     * Where the moodledata copy of a backup is, if it has one.
     *
     * @param string $dir
     * @param array $manifest
     * @return array|null ['type' => archive|rsync, 'path' => string]
     */
    private function dataroot_source(string $dir, array $manifest): ?array {
        switch ($manifest['dataroot'] ?? false) {
            case 'snapshot':
                return is_dir($dir . '/moodledata') ? ['type' => 'rsync', 'path' => $dir . '/moodledata'] : null;
            case 'mirror':
                $mirror = $this->mirror_dir();
                $point = trim((string) @file_get_contents($mirror . '/.local_autoupdate_point'));
                return $point === $manifest['id'] ? ['type' => 'rsync', 'path' => $mirror] : null;
            case false:
            case null:
                return null;
            default:
                // An archive, also from earlier versions (true).
                foreach (['.tar.gz', '.zip'] as $ext) {
                    if (is_file($dir . '/dataroot' . $ext)) {
                        return ['type' => 'archive', 'path' => $dir . '/dataroot' . $ext];
                    }
                }
                return null;
        }
    }

    /**
     * Restore moodledata. A synchronised copy (rsync or built-in) is restored exactly (files created
     * later are removed); an archive overwrites the contained files and leaves newer files in place.
     *
     * @param array $source result of dataroot_source()
     * @return void
     */
    private function restore_dataroot(array $source): void {
        if ($source['type'] === 'rsync') {
            $this->log('Restoring moodledata exactly from ' . $source['path']);
            $excludes = array_merge($this->dataroot_excludes(), ['.local_autoupdate_point']);
            $this->sync_dir($source['path'], $this->job['dataroot'], $excludes);
        } else {
            $this->log('Restoring moodledata from ' . basename($source['path']) . ' (contained files are overwritten)');
            $this->extract_archive($source['path'], $this->job['dataroot']);
        }
        $this->fix_runtime_dirs();
    }

    // Database dump: mysqldump / pg_dump when available and working, otherwise the built-in dump.

    /**
     * Dump all tables with the Moodle prefix.
     *
     * @param string $dir
     * @return string description of the method for the manifest
     */
    private function backup_db(string $dir): string {
        $db = $this->job['db'];
        $tables = $this->db_tables();
        if (!$tables) {
            throw new RuntimeException('No tables with prefix ' . $db['prefix'] . ' found');
        }
        $this->log(sprintf('Dumping %d tables of database %s (%s)', count($tables), $db['name'], $db['type']));

        if ($db['type'] === 'pgsql') {
            // The custom format needs pg_restore for the rollback, so both programs must be there.
            if ($this->has_tool('pgdump') && $this->has_tool('pgrestore')) {
                try {
                    $this->must([$this->tool('pgdump'), '-Fc', '--no-owner', '--no-privileges', '-f', $dir . '/db.dump',
                        '-t', $db['schema'] . '.' . $db['prefix'] . '*', $db['name']], ['env' => $this->pg_env()]);
                    if (!is_file($dir . '/db.dump') || filesize($dir . '/db.dump') === 0) {
                        throw new RuntimeException('pg_dump produced no output');
                    }
                    return 'pg_dump';
                } catch (Throwable $e) {
                    $this->log('WARNING: pg_dump failed (' . $e->getMessage() . ') - using the built-in dump instead');
                    @unlink($dir . '/db.dump');
                }
            }
            $conn = $this->pg_connect();
            try {
                (new local_autoupdate_dbdump(fn($m) => $this->log($m)))
                    ->dump_pgsql($conn, $db['schema'], $tables, $db['prefix'], $dir . '/db.sql.gz');
            } finally {
                pg_close($conn);
            }
            return 'php';
        }

        if ($this->has_tool('mysqldump')) {
            $sql = $dir . '/db.sql';
            // No LOCK TABLES in the dump: many Moodle database users lack that privilege and the restore would fail.
            $cmd = [
                $this->tool('mysqldump'),
                '--defaults-extra-file=' . $this->mysql_cnf(),
                '--single-transaction',
                '--quick',
                '--hex-blob',
                '--skip-lock-tables',
                '--skip-add-locks',
                '--no-tablespaces',
                '--default-character-set=utf8mb4',
                '--result-file=' . $sql,
                $db['name'],
            ];
            try {
                $this->must(array_merge($cmd, $tables));
                if (!is_file($sql) || filesize($sql) === 0 || strpos($this->tail($sql, 200), 'Dump completed') === false) {
                    throw new RuntimeException('mysqldump output is incomplete');
                }
                $this->gzip($sql, $dir . '/db.sql.gz');
                unlink($sql);
                return 'mysqldump';
            } catch (Throwable $e) {
                $this->log('WARNING: mysqldump failed (' . $e->getMessage() . ') - using the built-in dump instead');
                @unlink($sql);
                @unlink($dir . '/db.sql.gz');
            }
        }
        $conn = $this->mysqli_connect();
        try {
            (new local_autoupdate_dbdump(fn($m) => $this->log($m)))->dump_mysql($conn, $tables, $dir . '/db.sql.gz');
        } finally {
            $conn->close();
        }
        return 'php';
    }

    /**
     * Restore the database of a backup and verify the result.
     *
     * Order (as an experienced administrator would do it by hand):
     * 1. Check that the dump is complete and readable - before anything is removed.
     * 2. Remove the Moodle database completely: every table with the Moodle prefix (with all its
     *    indexes, keys and constraints) and, on PostgreSQL, every sequence and view with the
     *    prefix. Leftovers of the failed upgrade can therefore never cause duplicate errors.
     * 3. Check that no Moodle object is left, then load the whole dump.
     * 4. Verify the result: exactly the tables of the dump and the Moodle version of the backup.
     *
     * Tables of other applications in the same database (other prefixes) are not touched, so
     * DROP DATABASE is not used; for Moodle the result is the same as a newly created database.
     *
     * @param string $dir
     * @param array $manifest
     * @return void
     */
    private function restore_db(string $dir, array $manifest): void {
        $db = $this->job['db'];
        $dumper = new local_autoupdate_dbdump(fn($m) => $this->log($m));

        if ($db['type'] === 'pgsql' && is_file($dir . '/db.dump')) {
            // Custom format of pg_dump.
            $file = $dir . '/db.dump';
            if (!$this->has_tool('pgrestore')) {
                throw new RuntimeException('This backup was made with pg_dump; pg_restore is needed to restore it');
            }
            $tables = $this->pg_dump_tables($file);
            $this->log('Checking the dump (' . count($tables) . ' tables) before anything is removed');
            $this->must([$this->tool('pgrestore'), '-f', '/dev/null', $file]);
            $this->wipe_db();
            $this->log('Loading the complete dump (pg_restore, single transaction)');
            $this->must([$this->tool('pgrestore'), '--no-owner', '--no-privileges', '--exit-on-error',
                '--single-transaction', '-d', $db['name'], $file], ['env' => $this->pg_env()]);
            $this->verify_db($tables, $manifest);
            return;
        }

        // Plain SQL (mysqldump or built-in dump).
        $gz = $dir . '/db.sql.gz';
        if (!is_file($gz)) {
            throw new RuntimeException('Database dump missing');
        }
        $this->log('Checking the dump before anything is removed');
        local_autoupdate_dbdump::verify($gz);
        $tables = $this->sql_dump_tables($gz, $db['prefix']);

        $this->wipe_db();
        $this->log('Loading the complete dump (' . count($tables) . ' tables)');
        if ($db['type'] !== 'pgsql' && $this->has_tool('mysql')) {
            $tmp = $this->job['workdir'] . '/stage/restore-' . $this->id . '.sql';
            try {
                $this->prepare_sql_dump($gz, $tmp, $db['prefix']);
                $this->must([$this->tool('mysql'), '--defaults-extra-file=' . $this->mysql_cnf(),
                    '--default-character-set=utf8mb4', $db['name']], ['stdin' => $tmp]);
                $this->verify_db($tables, $manifest);
                return;
            } catch (Throwable $e) {
                $this->log('WARNING: mysql client failed (' . $e->getMessage() . ') - loading with the built-in loader');
                $this->wipe_db();
            } finally {
                @unlink($tmp);
            }
        }
        if ($db['type'] === 'pgsql') {
            $conn = $this->pg_connect();
            try {
                $dumper->load($gz, 'pgsql', $conn);
            } finally {
                pg_close($conn);
            }
        } else {
            $conn = $this->mysqli_connect();
            try {
                $dumper->load($gz, 'mysql', $conn);
            } finally {
                $conn->close();
            }
        }
        $this->verify_db($tables, $manifest);
    }

    /**
     * Tables created by a plain SQL dump (mysqldump or built-in dump).
     *
     * @param string $gz
     * @param string $prefix
     * @return string[]
     */
    private function sql_dump_tables(string $gz, string $prefix): array {
        $in = gzopen($gz, 'rb');
        $tables = [];
        // Backticks (MySQL, character 96) or double quotes / no quotes with schema (PostgreSQL).
        $quote = chr(96);
        $re = '/^CREATE TABLE (?:IF NOT EXISTS )?(?:[^ (]+\.)?[' . $quote . '"]?([^' . $quote . '" (]+)[' . $quote . '"]? ?\(/';
        while ($in && ($line = gzgets($in)) !== false) {
            if (strncmp($line, 'CREATE TABLE ', 13) === 0 && preg_match($re, $line, $m)) {
                $tables[] = $m[1];
            }
        }
        if ($in) {
            gzclose($in);
        }
        if (!$tables) {
            throw new RuntimeException('The database dump contains no tables');
        }
        foreach ($tables as $t) {
            if (strpos($t, $prefix) !== 0) {
                throw new RuntimeException('Unexpected table in the dump: ' . $t);
            }
        }
        sort($tables);
        return $tables;
    }

    /**
     * Remove every database object of this Moodle site (prefix): tables with their indexes,
     * keys and constraints, and views; on PostgreSQL also sequences. Fails if anything is left.
     *
     * @return void
     */
    private function wipe_db(): void {
        $db = $this->job['db'];
        $like = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $db['prefix']) . '%';
        $tables = $this->db_tables();
        $this->log('Dropping the Moodle database: ' . count($tables) . ' tables with all indexes'
            . ($db['type'] === 'pgsql' ? ', sequences and views' : ' and views'));
        if ($db['type'] === 'pgsql') {
            $conn = $this->pg_connect();
            $schema = pg_escape_identifier($conn, $db['schema']);
            $queries = [
                'VIEW' => 'SELECT table_name FROM information_schema.views WHERE table_schema = $1 AND table_name LIKE $2',
                'TABLE' => 'SELECT tablename FROM pg_tables WHERE schemaname = $1 AND tablename LIKE $2',
                'SEQUENCE' => 'SELECT sequence_name FROM information_schema.sequences WHERE sequence_schema = $1 '
                    . 'AND sequence_name LIKE $2',
            ];
            foreach ($queries as $kind => $sql) {
                $res = pg_query_params($conn, $sql, [$db['schema'], $like]);
                while ($res && ($row = pg_fetch_row($res))) {
                    $stmt = 'DROP ' . $kind . ' IF EXISTS ' . $schema . '.' . pg_escape_identifier($conn, $row[0]) . ' CASCADE';
                    if (!@pg_query($conn, $stmt)) {
                        throw new RuntimeException('Cannot drop ' . $row[0] . ': ' . pg_last_error($conn));
                    }
                }
            }
            $left = 0;
            foreach ($queries as $sql) {
                $res = pg_query_params($conn, $sql, [$db['schema'], $like]);
                $left += $res ? pg_num_rows($res) : 1;
            }
            pg_close($conn);
        } else {
            $conn = $this->mysqli_connect();
            $conn->query('SET FOREIGN_KEY_CHECKS = 0');
            // MySQL quotes identifiers with backticks (character 96); doubling escapes them inside a name.
            $quote = chr(96);
            $stmt = $conn->prepare('SELECT table_name, table_type FROM information_schema.tables '
                . 'WHERE table_schema = DATABASE() AND table_name LIKE ?');
            $stmt->bind_param('s', $like);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all() as [$name, $type]) {
                $kind = $type === 'VIEW' ? 'VIEW' : 'TABLE';
                $conn->query('DROP ' . $kind . ' IF EXISTS ' . $quote . str_replace($quote, $quote . $quote, $name) . $quote);
            }
            $stmt->execute();
            $left = $stmt->get_result()->num_rows;
            $conn->close();
        }
        if ($left) {
            throw new RuntimeException('The Moodle database could not be removed completely (' . $left . ' objects left)');
        }
        $this->log('Moodle database removed completely');
    }

    /**
     * Check the restored database: exactly the tables of the dump, and the Moodle version of the backup.
     *
     * @param string[] $tables
     * @param array $manifest
     * @return void
     */
    private function verify_db(array $tables, array $manifest): void {
        $current = $this->db_tables();
        $missing = array_diff($tables, $current);
        $extra = array_diff($current, $tables);
        if ($missing || $extra) {
            throw new RuntimeException('Restored database differs from the backup. Missing: ' . implode(', ', $missing)
                . ' Extra: ' . implode(', ', $extra));
        }
        $version = $this->db_config_version();
        if ($version !== null && !empty($manifest['version']) && abs((float) $version - (float) $manifest['version']) > 0.001) {
            throw new RuntimeException('Restored database has version ' . $version . ', the backup ' . $manifest['version']);
        }
        $this->log('Verified: ' . count($tables) . ' tables, Moodle version ' . $version);
    }

    /**
     * Moodle version stored in the config table.
     *
     * @return string|null
     */
    private function db_config_version(): ?string {
        $db = $this->job['db'];
        $table = $db['prefix'] . 'config';
        if ($db['type'] === 'pgsql') {
            $conn = $this->pg_connect();
            $name = pg_escape_identifier($conn, $db['schema']) . '.' . pg_escape_identifier($conn, $table);
            $res = @pg_query($conn, 'SELECT value FROM ' . $name . " WHERE name = 'version'");
            $value = $res ? pg_fetch_result($res, 0, 0) : false;
            pg_close($conn);
            return $value === false ? null : (string) $value;
        }
        $conn = $this->mysqli_connect();
        $res = $conn->query('SELECT value FROM ' . chr(96) . $table . chr(96) . " WHERE name = 'version'");
        $row = $res ? $res->fetch_row() : null;
        $conn->close();
        return $row ? (string) $row[0] : null;
    }

    /**
     * Decompress and check a MySQL dump before anything is removed: it must be complete
     * ("Dump completed"), and contain only tables with the Moodle prefix. LOCK/UNLOCK TABLES
     * statements (older dumps) are removed because many database users lack that privilege.
     *
     * @param string $src db.sql.gz
     * @param string $dst uncompressed SQL file to load
     * @param string $prefix Moodle table prefix
     * @return string[] names of the tables in the dump
     */
    private function prepare_sql_dump(string $src, string $dst, string $prefix): array {
        $in = gzopen($src, 'rb');
        $out = fopen($dst, 'wb');
        if (!$in || !$out) {
            throw new RuntimeException('Cannot decompress ' . $src);
        }
        // Identifiers are quoted with backticks (character 96); a doubled backtick is part of the name.
        $quote = chr(96);
        $create = '/^CREATE TABLE ' . $quote . '((?:[^' . $quote . ']|' . $quote . $quote . ')+)' . $quote . '/';
        $tables = [];
        $last = '';
        while (($line = gzgets($in)) !== false) {
            if (strncmp($line, 'LOCK TABLES ', 12) === 0 || strncmp($line, 'UNLOCK TABLES;', 14) === 0) {
                continue;
            }
            if (preg_match($create, $line, $m)) {
                $tables[] = str_replace($quote . $quote, $quote, $m[1]);
            }
            if (trim($line) !== '') {
                $last = $line;
            }
            if (fwrite($out, $line) === false) {
                throw new RuntimeException('Cannot write ' . $dst);
            }
        }
        $eof = gzeof($in);
        gzclose($in);
        fclose($out);
        if (!$eof || strpos($last, 'Dump completed') === false) {
            throw new RuntimeException('The database dump is damaged or incomplete');
        }
        if (!$tables) {
            throw new RuntimeException('The database dump contains no tables');
        }
        foreach ($tables as $t) {
            if (strpos($t, $prefix) !== 0) {
                throw new RuntimeException('Unexpected table in the dump: ' . $t);
            }
        }
        return $tables;
    }

    /**
     * Tables contained in a PostgreSQL custom-format dump.
     *
     * @param string $file
     * @return string[]
     */
    private function pg_dump_tables(string $file): array {
        $list = $this->job['workdir'] . '/stage/restore-' . $this->id . '.list';
        try {
            $this->must([$this->tool('pgrestore'), '-l', $file], ['stdout' => $list]);
            $tables = [];
            foreach (file($list, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                // Example: "215; 1259 16390 TABLE public mdl_config moodle".
                if (preg_match('/^\d+; \d+ \d+ TABLE (?!DATA )\S+ (\S+) /', $line, $m)) {
                    $tables[] = $m[1];
                }
            }
        } finally {
            @unlink($list);
        }
        if (!$tables) {
            throw new RuntimeException('The database dump contains no tables');
        }
        return $tables;
    }

    /**
     * Check before any change that the database user may create and drop tables,
     * which a restore needs.
     *
     * @return void
     */
    private function check_db_privileges(): void {
        $db = $this->job['db'];
        $table = $db['prefix'] . 'autoupdate_probe';
        try {
            if ($db['type'] === 'pgsql') {
                $conn = $this->pg_connect();
                $name = pg_escape_identifier($conn, $db['schema']) . '.' . pg_escape_identifier($conn, $table);
                if (!@pg_query($conn, 'CREATE TABLE ' . $name . ' (id INTEGER)') || !@pg_query($conn, 'DROP TABLE ' . $name)) {
                    throw new RuntimeException(pg_last_error($conn));
                }
                pg_close($conn);
            } else {
                $conn = $this->mysqli_connect();
                $name = chr(96) . $table . chr(96);
                $conn->query('DROP TABLE IF EXISTS ' . $name);
                $conn->query('CREATE TABLE ' . $name . ' (id INT)');
                $conn->query('DROP TABLE ' . $name);
                $conn->close();
            }
        } catch (Throwable $e) {
            throw new RuntimeException('The database user may not create/drop tables, a restore would fail: '
                . $e->getMessage());
        }
    }

    // Database helpers (mysqli / pgsql extensions are required by Moodle anyway).

    /**
     * Tables with the Moodle prefix (or another prefix).
     *
     * @param string|null $prefix
     * @return string[]
     */
    private function db_tables(?string $prefix = null): array {
        $db = $this->job['db'];
        $like = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix ?? $db['prefix']) . '%';
        $tables = [];
        if ($db['type'] === 'pgsql') {
            $conn = $this->pg_connect();
            $res = pg_query_params(
                $conn,
                'SELECT tablename FROM pg_tables WHERE schemaname = $1 AND tablename LIKE $2',
                [$db['schema'], $like]
            );
            while ($res && ($row = pg_fetch_row($res))) {
                $tables[] = $row[0];
            }
            pg_close($conn);
        } else {
            $conn = $this->mysqli_connect();
            $stmt = $conn->prepare('SELECT table_name FROM information_schema.tables '
                . 'WHERE table_schema = DATABASE() AND table_name LIKE ?');
            $stmt->bind_param('s', $like);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_row()) {
                $tables[] = $row[0];
            }
            $conn->close();
        }
        sort($tables);
        return $tables;
    }

    /**
     * MySQL connection.
     *
     * @return mysqli
     */
    private function mysqli_connect(): mysqli {
        if (!class_exists('mysqli')) {
            throw new RuntimeException('PHP extension mysqli missing in CLI');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = $this->job['db'];
        $socket = is_string($db['socket']) && $db['socket'] !== '' ? $db['socket'] : null;
        $port = $db['port'] !== '' ? (int) $db['port'] : null;
        return new mysqli($db['host'] ?: 'localhost', $db['user'], $db['pass'], $db['name'], $port, $socket);
    }

    /**
     * PostgreSQL connection.
     *
     * @return resource|\PgSql\Connection
     */
    private function pg_connect() {
        if (!function_exists('pg_connect')) {
            throw new RuntimeException('PHP extension pgsql missing in CLI');
        }
        $db = $this->job['db'];
        $q = fn($v) => "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $v) . "'";
        $parts = ['dbname=' . $q($db['name']), 'user=' . $q($db['user']), 'password=' . $q($db['pass'])];
        $host = $this->pg_host();
        if ($host !== '') {
            $parts[] = 'host=' . $q($host);
        }
        if ($db['port'] !== '') {
            $parts[] = 'port=' . $q($db['port']);
        }
        $conn = @pg_connect(implode(' ', $parts), PGSQL_CONNECT_FORCE_NEW);
        if (!$conn) {
            throw new RuntimeException('Cannot connect to PostgreSQL');
        }
        return $conn;
    }

    /**
     * PostgreSQL host or socket directory ('' = default socket).
     *
     * @return string
     */
    private function pg_host(): string {
        $db = $this->job['db'];
        if (!empty($db['socket'])) {
            return is_string($db['socket']) && $db['socket'] !== '1' ? $db['socket'] : '';
        }
        return (string) $db['host'];
    }

    /**
     * Environment for pg_dump/pg_restore (password never on the command line).
     *
     * @return array
     */
    private function pg_env(): array {
        $db = $this->job['db'];
        $env = ['PGUSER' => $db['user'], 'PGPASSWORD' => $db['pass'], 'PGDATABASE' => $db['name']];
        if (($host = $this->pg_host()) !== '') {
            $env['PGHOST'] = $host;
        }
        if ($db['port'] !== '') {
            $env['PGPORT'] = (string) $db['port'];
        }
        return $env;
    }

    /**
     * Temporary MySQL option file with the credentials (mode 0600).
     *
     * @return string
     */
    private function mysql_cnf(): string {
        if ($this->mysqlcnf) {
            return $this->mysqlcnf;
        }
        $db = $this->job['db'];
        $q = fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v) . '"';
        $lines = ['[client]', 'user=' . $q($db['user']), 'password=' . $q($db['pass'])];
        if (is_string($db['socket']) && $db['socket'] !== '' && $db['socket'] !== '1') {
            $lines[] = 'socket=' . $q($db['socket']);
        } else {
            $lines[] = 'host=' . $q($db['host'] ?: 'localhost');
        }
        if ($db['port'] !== '') {
            $lines[] = 'port=' . (int) $db['port'];
        }
        $file = $this->job['workdir'] . '/jobs/' . $this->id . '.my.cnf';
        $old = umask(0077);
        file_put_contents($file, implode("\n", $lines) . "\n");
        umask($old);
        chmod($file, 0600);
        return $this->mysqlcnf = $file;
    }

    // Code swap.

    /**
     * Replace the code base with a downloaded package.
     *
     * @param array $core
     * @return void
     */
    private function swap_core_zip(array $core): void {
        $root = $this->job['installroot'];
        $stage = $this->job['workdir'] . '/stage/' . $this->id;
        $this->rrmdir($stage);
        mkdir($stage, 0755, true);

        $this->log('Extracting ' . $core['package']);
        $zip = new ZipArchive();
        if ($zip->open($core['package']) !== true || !$zip->extractTo($stage)) {
            throw new RuntimeException('Cannot extract ' . $core['package']);
        }
        $zip->close();
        $new = $stage . '/moodle';
        $newversion = $this->find_version_php($new);
        if (!$newversion) {
            throw new RuntimeException('Package contains no Moodle code');
        }
        $newpublic = is_file($new . '/public/version.php') ? 'public' : '';
        if ($newpublic !== $this->job['publicdir']) {
            throw new RuntimeException('Directory layout changes (public/) - this upgrade must be done by hand');
        }
        // File list of the new release: lets the plugin recognise files that are not part of Moodle.
        $this->write_reference($new, $newversion, $core['package']);
        // The package files get owner and permissions of the existing code.
        $this->normalise_code($new);
        $this->own($stage, $this->codeowner);

        // Keep config.php and additional paths.
        $this->copy_path($root . '/config.php', $new . '/config.php');
        foreach ($this->job['preservepaths'] as $rel) {
            $rel = trim($rel, '/');
            if ($rel !== '' && file_exists($root . '/' . $rel)) {
                $this->log('Preserving ' . $rel);
                $this->rrmdir($new . '/' . $rel);
                $this->copy_path($root . '/' . $rel, $new . '/' . $rel);
            }
        }

        // Plugins that are not part of the new package.
        $copied = [];
        foreach ($this->job['plugindirs'] as $p) {
            $rel = $p['path'];
            foreach ($copied as $c) {
                if (strpos($rel . '/', $c . '/') === 0) {
                    continue 2;
                }
            }
            if (!is_dir($root . '/' . $rel)) {
                continue;
            }
            if (file_exists($new . '/' . $rel)) {
                if (!$p['standard']) {
                    $this->log('Note: ' . $p['component'] . ' is part of the new core package - using that code');
                }
                continue;
            }
            $this->log(($p['standard'] ? 'Keeping plugin removed from core: ' : 'Keeping additional plugin: ')
                . $p['component'] . ' (' . $rel . ')');
            $this->copy_path($root . '/' . $rel, $new . '/' . $rel);
            $copied[] = $rel;
        }

        // A git checkout updated without git: keep the repository (it shows the new files as changes).
        if (is_dir($root . '/.git') && !file_exists($new . '/.git') && !@rename($root . '/.git', $new . '/.git')) {
            $this->copy_path($root . '/.git', $new . '/.git');
        }

        $this->composer($new);

        $this->log_not_taken_over($root, $new);

        // Swap.
        $this->log('Replacing code in ' . $root);
        $this->clear_dir($root);
        foreach (scandir($new) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (file_exists($root . '/' . $entry)) {
                continue; // Protected path (e.g. dataroot inside the install root).
            }
            if (!@rename($new . '/' . $entry, $root . '/' . $entry)) {
                $this->copy_path($new . '/' . $entry, $root . '/' . $entry);
            }
        }
        $this->rrmdir($stage);
        // The package stays until the end of the job: a retry needs it again (cleanup() removes it).
        $this->log('Code replaced, now ' . $this->read_release());
    }

    /**
     * Store the file list of a freshly extracted release (same format as codecheck::write()).
     *
     * @param string $new extracted code
     * @param string $versionphp its version.php
     * @param string $source package file
     * @return void
     */
    private function write_reference(string $new, string $versionphp, string $source): void {
        try {
            $content = (string) file_get_contents($versionphp);
            if (!preg_match('/\$version\s*=\s*([0-9.]+)/', $content, $m)) {
                return;
            }
            $key = number_format((float) $m[1], 2, '.', '');
            $release = preg_match('/\$release\s*=\s*[\'"]([^\'"]+)/', $content, $r) ? $r[1] : '';
            $paths = [];
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($new, FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                if (!$item->isDir()) {
                    $paths[] = substr($item->getPathname(), strlen($new) + 1);
                }
            }
            sort($paths);
            $dir = $this->job['workdir'] . '/manifests';
            @mkdir($dir, 0770, true);
            file_put_contents($dir . '/' . $key . '.list.gz', gzencode(implode("\n", $paths) . "\n", 6));
            file_put_contents($dir . '/' . $key . '.json', json_encode([
                'version' => $key, 'created' => time(), 'release' => $release,
                'source' => basename($source), 'approximate' => false,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->own($dir, $this->dataowner, true);
        } catch (Throwable $e) {
            $this->log('WARNING: file list of the new release not stored: ' . $e->getMessage());
        }
    }

    /**
     * Log what the core update removes from the code directory: files that are neither in the new
     * release nor taken over (config.php, plugins, files to keep). Besides files removed by Moodle
     * itself, these are own files that were not on the list of files to keep. The old code stays
     * in the rollback point.
     *
     * @param string $root
     * @param string $new assembled new code
     * @return void
     */
    private function log_not_taken_over(string $root, string $new): void {
        $protected = $this->protected_paths();
        $removed = [];
        $count = 0;
        $filter = function (SplFileInfo $current) use ($root, $new, $protected, &$removed, &$count) {
            $rel = substr($current->getPathname(), strlen($root) + 1);
            foreach (array_merge($protected, ['.git']) as $p) {
                if ($rel === $p || strpos($rel, $p . '/') === 0) {
                    return false;
                }
            }
            if (file_exists($new . '/' . $rel) || is_link($new . '/' . $rel)) {
                return true;
            }
            $count++;
            if (count($removed) < 50) {
                $removed[] = $rel . ($current->isDir() && !$current->isLink() ? '/' : '');
            }
            return false;
        };
        try {
            $items = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), $filter),
                RecursiveIteratorIterator::SELF_FIRST,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($items as $unused) {
                // The filter collects.
                continue;
            }
        } catch (Throwable $e) {
            return;
        }
        if ($count) {
            $this->log("Not taken over into the new code ($count, kept in the rollback point): " . implode(', ', $removed)
                . ($count > count($removed) ? ' ...' : ''));
        }
    }

    /**
     * Check out the release tag in a git installation.
     *
     * @param array $core
     * @return void
     */
    private function swap_core_git(array $core): void {
        $root = $this->job['installroot'];
        $this->must(
            array_merge(
                $this->runas($this->codeowner),
                [$this->tool('git'), '-c', 'safe.directory=*', '-C', $root, 'checkout', '--quiet', $core['tag']]
            ),
            ['env' => $this->user_env($this->codeowner)]
        );
        $this->composer($root);
        $this->log('Checked out ' . $core['tag'] . ', now ' . $this->read_release());
    }

    /**
     * Run composer install when the code base needs it.
     *
     * @param string $dir
     * @return void
     */
    private function composer(string $dir): void {
        if (!is_file($dir . '/composer.json')) {
            return;
        }
        $json = json_decode((string) file_get_contents($dir . '/composer.json'), true) ?: [];
        $runtime = array_filter(
            array_keys($json['require'] ?? []),
            fn($p) => $p !== 'php' && strpos($p, 'ext-') !== 0 && strpos($p, 'lib-') !== 0
        );
        // Required by the plugin's pre-check (vendor/ exists, git checkout of 5.1+, Moodle 6+),
        // or the new code needs runtime dependencies that it does not ship.
        $needed = ($this->job['composer'] ?? '') === 'required'
            || ($runtime && !is_file($dir . '/vendor/autoload.php'));
        if (!$needed) {
            return;
        }
        $composer = $this->tool('composer');
        if ($composer === '') {
            throw new RuntimeException('Composer is required for this version but not configured');
        }
        $home = $this->job['workdir'] . '/composer';
        @mkdir($home, 0750, true);
        $env = $this->user_env($this->codeowner) ?: ['COMPOSER_HOME' => $home, 'HOME' => $home];
        $this->log('Running composer install');
        $this->must(array_merge($this->runas($this->codeowner), [$composer, 'install', '--no-dev', '--classmap-authoritative',
            '--no-interaction', '--no-progress', '-d', $dir]), ['env' => $env]);
    }

    // Moodle CLI steps.

    /**
     * Run admin/cli/upgrade.php.
     *
     * @return void
     */
    private function upgrade(): void {
        $this->log('Running Moodle upgrade');
        $this->must($this->moodle_cli('admin/cli/upgrade.php', ['--non-interactive']), $this->moodle_opts());
    }

    /**
     * Install available plugin updates via Moodle's plugin manager.
     *
     * @return void
     */
    private function update_plugins(): void {
        $script = 'local/autoupdate/cli/update_plugins.php';
        if (!is_file($this->dirroot() . '/' . $script)) {
            throw new RuntimeException('local_autoupdate missing in new code base');
        }
        $this->log('Updating plugins');
        $args = ['--job=' . $this->id];
        if (empty($this->job['plugins'])) {
            // Plugin updates are off: only reinstall the plugins taken out for the core update.
            $args[] = '--onlyreinstall';
        }
        $reinstall = array_keys(array_filter(
            (array) ($this->job['setaside'] ?? []),
            fn($p, $component) => $p['action'] === 'reinstall' && isset($this->setasidedone[$component]),
            ARRAY_FILTER_USE_BOTH
        ));
        if ($reinstall) {
            $args[] = '--reinstall=' . implode(',', $reinstall);
        }
        if (!empty($this->job['skipupdates'])) {
            $args[] = '--skip=' . implode(',', $this->job['skipupdates']);
        }
        // Plugin code is written into the code base, so this step runs as the code owner.
        try {
            $this->must($this->moodle_cli($script, $args, $this->codeowner), $this->moodle_opts($this->codeowner));
        } finally {
            $this->fix_runtime_dirs();
        }
    }

    /**
     * Health check (CLI bootstrap + DB + version; optionally HTTP).
     *
     * @param bool $http
     * @return void
     */
    private function healthcheck(bool $http): void {
        $script = 'local/autoupdate/cli/healthcheck.php';
        if (!is_file($this->dirroot() . '/' . $script)) {
            $this->log('WARNING: health check script not present in this code base - skipped');
            return;
        }
        $this->log($http ? 'HTTP check' : 'Health check');
        $this->must($this->moodle_cli($script, $http ? ['--http'] : []), $this->moodle_opts());
    }

    /**
     * Purge caches (failures are only logged).
     *
     * @return void
     */
    private function purge_caches(): void {
        try {
            $rc = $this->run($this->moodle_cli('admin/cli/purge_caches.php'), $this->moodle_opts());
        } catch (Throwable $e) {
            $this->log('WARNING: ' . $e->getMessage());
            return;
        }
        if ($rc !== 0) {
            $this->log('WARNING: purge_caches.php returned ' . $rc);
        }
    }

    /**
     * Let Moodle store the result, notify admins and apply backup retention.
     *
     * @return void
     */
    private function report(): void {
        $script = 'local/autoupdate/cli/report.php';
        $state = $this->status['state'] ?? '';
        $ok = false;
        if ($state !== 'rollbackfailed' && is_file($this->dirroot() . '/' . $script)) {
            $ok = $this->run($this->moodle_cli($script, ['--job=' . $this->id]), $this->moodle_opts()) === 0;
        }
        if (!$ok && $state !== 'rollbackfailed') {
            $this->send_mail('Result: ' . $state, ($this->status['message'] ?? '') . "\nLog: " . $this->logfile);
        }
    }

    /**
     * Command line for a Moodle CLI script.
     *
     * Moodle CLI scripts run as the owner of the data directory (the web server user), like
     * Moodle requires; otherwise caches and temporary files would belong to root.
     *
     * @param string $script relative to the code base
     * @param array $args
     * @param array|null $as user to run as (default: data owner)
     * @return array
     */
    private function moodle_cli(string $script, array $args = [], ?array $as = null): array {
        $php = [$this->job['php'], '-d', 'max_execution_time=0', '-d', 'memory_limit=' . ($this->job['memorylimit'] ?? '1024M')];
        return array_merge($this->runas($as ?? $this->dataowner), $php, [$this->script_path($script)], $args);
    }

    /**
     * Options for running a Moodle CLI script.
     *
     * @param array|null $as user the script runs as (default: data owner)
     * @return array
     */
    private function moodle_opts(?array $as = null): array {
        return ['cwd' => $this->dirroot(), 'env' => $this->user_env($as ?? $this->dataowner)];
    }

    /**
     * Absolute path of a Moodle CLI script.
     *
     * Since Moodle 5.1 the core CLI scripts (admin/cli/...) are in the install root,
     * while plugins (and thus local/autoupdate/cli/...) are below public/. Up to 5.0
     * both are the same directory.
     *
     * @param string $script path relative to the code base, e.g. admin/cli/upgrade.php
     * @return string
     */
    private function script_path(string $script): string {
        foreach ([$this->dirroot(), $this->job['installroot']] as $base) {
            if (is_file($base . '/' . $script)) {
                return $base . '/' . $script;
            }
        }
        throw new RuntimeException('Moodle script not found: ' . $script);
    }

    /**
     * Moodle dirroot (install root or its public/ subdirectory).
     *
     * @return string
     */
    private function dirroot(): string {
        $pub = $this->job['publicdir'];
        return $this->job['installroot'] . ($pub !== '' ? '/' . $pub : '');
    }

    // Users, owners and permissions.

    /**
     * Remember owner and permissions of the code and the owner of the data directory,
     * so that everything this run creates gets the same owner and modes.
     *
     * @return void
     */
    private function detect_ownership(): void {
        $root = $this->job['installroot'];
        $ref = $this->find_version_php($root) ?? $root;
        $file = @stat($ref);
        $data = @stat($this->job['dataroot']);
        if ($file) {
            $this->codeowner = ['uid' => $file['uid'], 'gid' => $file['gid'], 'name' => $this->user_name($file['uid'])];
        }
        if ($data) {
            $this->dataowner = ['uid' => $data['uid'], 'gid' => $data['gid'], 'name' => $this->user_name($data['uid'])];
        }
        // Standard permissions for Moodle code: readable for the web server whatever user or group it
        // runs as. Only config.php keeps its own (usually stricter) mode.
        $this->filemode = 0644;
        $this->dirmode = 0755;
        $this->log(sprintf(
            'Running as %s. Code owner %s (files %o, directories %o), data owner %s',
            $this->user_name($this->euid()) ?? $this->euid(),
            $this->codeowner ? ($this->codeowner['name'] ?? $this->codeowner['uid']) : '?',
            $this->filemode,
            $this->dirmode,
            $this->dataowner ? ($this->dataowner['name'] ?? $this->dataowner['uid']) : '?'
        ));
        if ($this->euid() === 0 && $this->dataowner && $this->dataowner['uid'] !== 0) {
            $this->log('Moodle steps run as ' . ($this->dataowner['name'] ?? $this->dataowner['uid'])
                . ', code steps as ' . ($this->codeowner['name'] ?? $this->codeowner['uid']));
        }
    }

    /**
     * Effective user id of this process.
     *
     * @return int
     */
    private function euid(): int {
        return function_exists('posix_geteuid') ? posix_geteuid() : -1;
    }

    /**
     * Group name of a gid.
     *
     * @param int $gid
     * @return string|null
     */
    private function group_name(int $gid): ?string {
        if ($gid < 0 || !function_exists('posix_getgrgid')) {
            return null;
        }
        $info = posix_getgrgid($gid);
        return $info ? $info['name'] : null;
    }

    /**
     * User name of a uid.
     *
     * @param int $uid
     * @return string|null
     */
    private function user_name(int $uid): ?string {
        if ($uid < 0 || !function_exists('posix_getpwuid')) {
            return null;
        }
        $info = posix_getpwuid($uid);
        return $info ? $info['name'] : null;
    }

    /**
     * Command prefix to run a program as another user (only when running as root).
     *
     * @param array|null $owner
     * @return string[]
     */
    private function runas(?array $owner): array {
        if ($this->euid() !== 0 || !$owner || $owner['uid'] === 0) {
            return [];
        }
        foreach (['/usr/sbin/runuser', '/sbin/runuser'] as $runuser) {
            if (!empty($owner['name']) && is_executable($runuser)) {
                return [$runuser, '-u', $owner['name'], '--'];
            }
        }
        if (is_executable('/usr/bin/setpriv')) {
            return ['/usr/bin/setpriv', '--reuid=' . $owner['uid'], '--regid=' . $owner['gid'], '--clear-groups'];
        }
        throw new RuntimeException('Running as root, but neither runuser nor setpriv is available to switch to '
            . ($owner['name'] ?? $owner['uid']));
    }

    /**
     * Environment for a program run as another user (own HOME instead of /root).
     *
     * @param array|null $owner
     * @return array
     */
    private function user_env(?array $owner): array {
        if (!$this->runas($owner)) {
            return [];
        }
        $home = $this->job['workdir'] . '/home-' . $owner['uid'];
        if (!is_dir($home)) {
            @mkdir($home, 0700, true);
        }
        $this->own($home, $owner);
        return ['HOME' => $home, 'COMPOSER_HOME' => $home . '/composer'];
    }

    /**
     * Change owner and group of a path (only possible as root; links are not followed).
     *
     * @param string $path
     * @param array|null $owner
     * @param bool $recursive
     * @return void
     */
    private function own(string $path, ?array $owner, bool $recursive = false): void {
        if ($this->euid() !== 0 || !$owner || (!file_exists($path) && !is_link($path))) {
            return;
        }
        @lchown($path, $owner['uid']);
        @lchgrp($path, $owner['gid']);
        if ($recursive && is_dir($path) && !is_link($path)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($items as $item) {
                @lchown($item->getPathname(), $owner['uid']);
                @lchgrp($item->getPathname(), $owner['gid']);
            }
        }
    }

    /**
     * Give new code (extracted package) the owner and permissions of the existing code.
     * Files keep their execute bit if they had one.
     *
     * @param string $dir
     * @return void
     */
    private function normalise_code(string $dir): void {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            if (!$item->isLink()) {
                if ($item->isDir()) {
                    @chmod($path, $this->dirmode);
                } else {
                    $exec = ($item->getPerms() & 0111) ? ($this->dirmode & 0111) : 0;
                    @chmod($path, $this->filemode | $exec);
                }
            }
        }
        @chmod($dir, $this->dirmode);
        $this->own($dir, $this->codeowner, true);
    }

    /**
     * Give the whole code directory one consistent owner (the owner of version.php) and the
     * standard permissions (directories 755, files 644, executables 755). Files the tar archive,
     * a package or an earlier manual intervention left with other owners or restrictive modes
     * (e.g. root:root 640 for dot files) are corrected. config.php keeps its mode, .git keeps
     * the modes git chose; both get the owner.
     *
     * @return void
     */
    private function repair_code(): void {
        $root = $this->job['installroot'];
        $isroot = $this->euid() === 0;
        $owner = $this->codeowner;
        $failed = 0;
        $changed = 0;
        $example = '';
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            $rel = substr($path, strlen($root) + 1);
            $stat = @lstat($path);
            if (!$stat) {
                continue;
            }
            if ($owner && ($stat['uid'] !== $owner['uid'] || $stat['gid'] !== $owner['gid'])) {
                if ($isroot && @lchown($path, $owner['uid']) && @lchgrp($path, $owner['gid'])) {
                    $changed++;
                } else {
                    $failed++;
                    $example = $example ?: $rel;
                    continue;
                }
            }
            $isgit = $rel === '.git' || strpos($rel, '.git/') === 0;
            if ($item->isLink() || $isgit || in_array($rel, ['config.php', 'public/config.php'], true)) {
                continue;
            }
            $mode = $stat['mode'] & 07777;
            $want = $item->isDir() ? $this->dirmode : ($this->filemode | (($mode & 0111) ? 0111 : 0));
            if ($mode !== $want) {
                if (@chmod($path, $want)) {
                    $changed++;
                } else {
                    $failed++;
                    $example = $example ?: $rel;
                }
            }
        }
        if ($owner) {
            if ($isroot) {
                @lchown($root, $owner['uid']);
                @lchgrp($root, $owner['gid']);
            }
            @chmod($root, $this->dirmode);
        }
        clearstatcache();
        $this->log(sprintf(
            'Code permissions checked: owner %s, directories %o, files %o (%d corrected)',
            $owner ? ($owner['name'] ?? $owner['uid']) : '?',
            $this->dirmode,
            $this->filemode,
            $changed
        ));
        if ($failed) {
            $this->log(sprintf(
                'WARNING: %d files could not be corrected (e.g. %s). Run the update as root or fix the owner: '
                    . 'chown -R %s %s',
                $failed,
                $example,
                $owner ? (($owner['name'] ?? $owner['uid']) . ':' . ($this->group_name($owner['gid']) ?? $owner['gid'])) : '?',
                $root
            ));
        }
    }

    /**
     * After plugin code was installed by another user than the web server user: give the
     * data directories Moodle writes during such steps back to the web server user.
     *
     * @return void
     */
    private function fix_runtime_dirs(): void {
        if ($this->euid() !== 0 || !$this->dataowner || !$this->codeowner || $this->dataowner['uid'] === $this->codeowner['uid']) {
            return;
        }
        foreach (['cache', 'localcache', 'temp', 'lock', 'archive', 'trashdir', 'muc', 'lang'] as $sub) {
            $this->own($this->job['dataroot'] . '/' . $sub, $this->dataowner, true);
        }
    }

    // Filesystem helpers.

    /**
     * Paths inside the install root that must never be deleted (dataroot, backups).
     *
     * @return string[] relative paths
     */
    private function protected_paths(): array {
        $result = [];
        foreach (
            array_filter([$this->job['dataroot'], $this->job['backupdir'] ?? '', $this->job['rollbackdir'] ?? '',
            $this->job['workdir']]) as $path
        ) {
            $rel = $this->relative_inside($path, $this->job['installroot']);
            if ($rel === '') {
                throw new RuntimeException('Install root equals dataroot/backup directory - refusing');
            }
            if ($rel !== null) {
                $result[] = $rel;
            }
        }
        return array_values(array_unique($result));
    }

    /**
     * Relative path of $path inside $parent, null if not inside.
     *
     * @param string $path
     * @param string $parent
     * @return string|null
     */
    private function relative_inside(string $path, string $parent): ?string {
        $p = rtrim(realpath($path) ?: $path, '/');
        $r = rtrim(realpath($parent) ?: $parent, '/');
        if ($p === $r) {
            return '';
        }
        if (strpos($p . '/', $r . '/') !== 0) {
            return null;
        }
        return substr($p, strlen($r) + 1);
    }

    /**
     * Delete everything in the install root except protected paths.
     *
     * @param string $root
     * @param bool $force skip the "looks like Moodle" check
     * @return void
     */
    private function clear_dir(string $root, bool $force = false): void {
        $root = rtrim($root, '/');
        if ($root === '' || $root === '/' || substr_count($root, '/') < 2 || !is_dir($root)) {
            throw new RuntimeException('Refusing to clear suspicious directory ' . $root);
        }
        if (!$force && !$this->find_version_php($root) && !is_file($root . '/config.php')) {
            throw new RuntimeException('Refusing to clear ' . $root . ' - does not look like Moodle');
        }
        $protected = $this->protected_paths();
        foreach (scandir($root) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            foreach ($protected as $rel) {
                if ($rel === $entry || strpos($rel, $entry . '/') === 0) {
                    $this->log('Keeping ' . $entry . ' (contains data/backups)');
                    continue 2;
                }
            }
            $this->rrmdir($root . '/' . $entry);
        }
    }

    /**
     * Remove a file, link or directory recursively (links are never followed).
     *
     * @param string $path
     * @return void
     */
    private function rrmdir(string $path): void {
        if (is_link($path) || is_file($path)) {
            if (!@unlink($path)) {
                throw new RuntimeException('Cannot delete ' . $path);
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->rrmdir($path . '/' . $entry);
            }
        }
        if (!@rmdir($path)) {
            throw new RuntimeException('Cannot delete ' . $path);
        }
    }

    /**
     * Copy a file or directory recursively, keeping permissions and symlinks.
     *
     * @param string $src
     * @param string $dst
     * @return void
     */
    private function copy_path(string $src, string $dst): void {
        if (!file_exists($src) && !is_link($src)) {
            return;
        }
        $this->make_parents(dirname($src), dirname($dst));
        $stat = @lstat($src);
        $owner = $stat ? ['uid' => $stat['uid'], 'gid' => $stat['gid']] : null;
        if (is_link($src)) {
            @unlink($dst);
            symlink(readlink($src), $dst);
            $this->own($dst, $owner);
            return;
        }
        if (is_file($src)) {
            if (!copy($src, $dst)) {
                throw new RuntimeException('Cannot copy ' . $src);
            }
            @chmod($dst, fileperms($src) & 07777);
            $this->own($dst, $owner);
            return;
        }
        if (!is_dir($dst)) {
            mkdir($dst, fileperms($src) & 07777);
            $this->own($dst, $owner);
        }
        foreach (scandir($src) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->copy_path($src . '/' . $entry, $dst . '/' . $entry);
            }
        }
    }

    /**
     * Create missing parent directories of a copy target with the mode and owner of the
     * matching source directory (or of the code owner), never as root.
     *
     * @param string $srcdir Source directory.
     * @param string $dstdir Target directory.
     * @return void
     */
    private function make_parents(string $srcdir, string $dstdir): void {
        if (is_dir($dstdir)) {
            return;
        }
        $this->make_parents(dirname($srcdir), dirname($dstdir));
        $stat = @stat($srcdir);
        mkdir($dstdir, $stat ? ($stat['mode'] & 07777) : $this->dirmode);
        $this->own($dstdir, $stat ? ['uid' => $stat['uid'], 'gid' => $stat['gid']] : $this->codeowner);
    }

    /**
     * version.php of a code base (root or public/).
     *
     * @param string $root
     * @return string|null
     */
    private function find_version_php(string $root): ?string {
        foreach ([$root . '/public/version.php', $root . '/version.php'] as $f) {
            if (is_file($f)) {
                return $f;
            }
        }
        return null;
    }

    /**
     * Release string of the current code.
     *
     * @return string
     */
    private function read_release(): string {
        $f = $this->find_version_php($this->job['installroot']);
        if ($f && preg_match('/\$release\s*=\s*[\'"]([^\'"]+)/', (string) file_get_contents($f), $m)) {
            return $m[1];
        }
        return '';
    }

    /**
     * Gzip a file with PHP's zlib stream.
     *
     * @param string $src
     * @param string $dst
     * @return void
     */
    private function gzip(string $src, string $dst): void {
        $in = fopen($src, 'rb');
        $out = gzopen($dst, 'wb6');
        if (!$in || !$out) {
            throw new RuntimeException('Cannot compress ' . $src);
        }
        while (!feof($in)) {
            gzwrite($out, (string) fread($in, 1048576));
        }
        fclose($in);
        gzclose($out);
    }

    /**
     * Gunzip a file.
     *
     * @param string $src
     * @param string $dst
     * @return void
     */
    private function gunzip(string $src, string $dst): void {
        $in = gzopen($src, 'rb');
        $out = fopen($dst, 'wb');
        if (!$in || !$out) {
            throw new RuntimeException('Cannot decompress ' . $src);
        }
        while (!gzeof($in)) {
            fwrite($out, (string) gzread($in, 1048576));
        }
        gzclose($in);
        fclose($out);
    }

    /**
     * Last bytes of a file.
     *
     * @param string $file
     * @param int $bytes
     * @return string
     */
    private function tail(string $file, int $bytes): string {
        $h = fopen($file, 'rb');
        fseek($h, -min($bytes, filesize($file)), SEEK_END);
        $data = (string) fread($h, $bytes);
        fclose($h);
        return $data;
    }

    // Process, logging and status helpers.

    /**
     * Configured tool path.
     *
     * @param string $name
     * @return string
     */
    private function tool(string $name): string {
        $path = (string) ($this->job['tools'][$name] ?? '');
        if ($path === '' && $name !== 'composer') {
            throw new RuntimeException('Path to ' . $name . ' is not configured');
        }
        return $path;
    }

    /**
     * Run a command; throw on non-zero exit code.
     *
     * @param array $cmd
     * @param array $opts
     * @return void
     */
    private function must(array $cmd, array $opts = []): void {
        $rc = $this->run($cmd, $opts);
        if ($rc !== 0) {
            // Name the PHP script for PHP commands, otherwise the program.
            $label = basename((string) $cmd[0]);
            foreach ($cmd as $arg) {
                if (substr((string) $arg, -4) === '.php') {
                    $label = basename(dirname((string) $arg)) . '/' . basename((string) $arg);
                    break;
                }
            }
            $reason = $this->lastoutput !== '' ? ': ' . $this->lastoutput : '';
            throw new RuntimeException($label . ' failed with exit code ' . $rc . $reason);
        }
    }

    /**
     * Run a command without a shell, streaming its output into the log.
     *
     * @param array $cmd
     * @param array $opts env, cwd, stdin (file), stdout (file)
     * @return int exit code
     */
    private function run(array $cmd, array $opts = []): int {
        $this->log('$ ' . implode(' ', array_map(fn($a) => preg_match('~^[\w./=:@%+-]+$~', (string) $a)
            ? $a : escapeshellarg((string) $a), $cmd)));
        $desc = [
            0 => ['file', $opts['stdin'] ?? '/dev/null', 'r'],
            1 => isset($opts['stdout']) ? ['file', $opts['stdout'], 'w'] : ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $env = isset($opts['env']) ? array_merge(getenv(), $opts['env']) : null;
        $this->lastoutput = '';
        $this->recentoutput = [];
        $proc = proc_open(array_map('strval', $cmd), $desc, $pipes, $opts['cwd'] ?? null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('Cannot start ' . $cmd[0]);
        }
        $streams = [];
        $buffers = [];
        foreach ([1, 2] as $i) {
            if (isset($pipes[$i])) {
                stream_set_blocking($pipes[$i], false);
                $streams[$i] = $pipes[$i];
                $buffers[$i] = '';
            }
        }
        while ($streams) {
            $read = array_values($streams);
            $w = $e = null;
            if (@stream_select($read, $w, $e, 5) === false) {
                break;
            }
            foreach ($read as $s) {
                $i = array_search($s, $streams, true);
                $chunk = fread($s, 65536);
                if ($chunk === false || $chunk === '') {
                    if (feof($s)) {
                        fclose($s);
                        unset($streams[$i]);
                    }
                    continue;
                }
                $buffers[$i] .= $chunk;
                while (($pos = strpos($buffers[$i], "\n")) !== false) {
                    $this->output_line(rtrim(substr($buffers[$i], 0, $pos)));
                    $buffers[$i] = substr($buffers[$i], $pos + 1);
                }
            }
        }
        foreach ($buffers as $b) {
            if (trim($b) !== '') {
                $this->output_line(rtrim($b));
            }
        }
        return proc_close($proc);
    }

    /**
     * Log a line of command output and remember the last meaningful one.
     *
     * @param string $line
     * @return void
     */
    private function output_line(string $line): void {
        $this->log('  | ' . $line);
        $this->recentoutput[] = $line;
        if (count($this->recentoutput) > 400) {
            $this->recentoutput = array_slice($this->recentoutput, -300);
        }
        $trim = trim($line);
        // Stack traces and debug details do not explain a failure: keep the message before them.
        if (preg_match('/^(\* line \d+ of |!! Stack trace|Error code:|Debug:|!!\s*$|-->|\+\+ )/', $trim)) {
            return;
        }
        $clean = trim(preg_replace('/^(!!!|\*\*\*|Error:|ERROR:|Exception:|Default exception handler:)\s*/', '', $trim));
        $clean = trim(preg_replace('/\s*(!!!|Debug:)\s*$/', '', $clean));
        if ($clean !== '' && strlen($clean) > 3) {
            $this->lastoutput = substr($clean, 0, 300);
        }
    }

    /**
     * Log a line.
     *
     * @param string $msg
     * @return void
     */
    private function log(string $msg): void {
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
        file_put_contents($this->logfile, $line, FILE_APPEND);
        if (!$this->logowned && $this->dataowner !== null) {
            $this->own($this->logfile, $this->dataowner);
            $this->logowned = true;
        }
        if ($this->output === 'verbose') {
            echo $line;
        } else if ($this->output === 'progress' && preg_match('/^(ERROR|WARNING|ROLLBACK|SUCCESS|UNEXPECTED)/', $msg)) {
            echo '      ' . $msg . "\n";
        }
    }

    /**
     * Last lines of the log of this run.
     *
     * @param int $lines
     * @return string
     */
    private function log_tail(int $lines): string {
        $content = @file($this->logfile, FILE_IGNORE_NEW_LINES) ?: [];
        return implode("\n", array_slice($content, -$lines));
    }

    /**
     * Planned steps of this job (shown as progress).
     *
     * @return string[]
     */
    private function plan_steps(): array {
        $http = !empty($this->job['httpcheck']) ? ['httpcheck'] : [];
        if ($this->job['type'] === 'backup') {
            return ['backup', 'done'];
        }
        if ($this->job['type'] === 'rollback') {
            return array_merge(['maintenance', 'backup', 'restore', 'healthcheck'], $http, ['done']);
        }
        $steps = $this->presync() ? ['presync', 'maintenance', 'backup'] : ['maintenance', 'backup'];
        if (!empty($this->job['core'])) {
            $steps[] = 'core';
            $steps[] = 'upgrade';
        }
        if (!empty($this->job['plugins']) || (!empty($this->job['core']) && !empty($this->job['setaside']))) {
            $steps[] = 'plugins';
            $steps[] = 'upgradeplugins';
        }
        return array_merge($steps, ['healthcheck'], $http, ['done']);
    }

    /**
     * Progress in percent from the position of the current step.
     *
     * @return int
     */
    private function percent(): int {
        $steps = $this->status['steps'] ?? [];
        $pos = array_search($this->status['step'] ?? '', $steps, true);
        if ($pos === false || count($steps) < 2) {
            return 0;
        }
        return (int) round(100 * $pos / (count($steps) - 1));
    }

    /**
     * Text in the site language prepared by the plugin (falls back to the identifier).
     *
     * @param string $key
     * @return string
     */
    private function label(string $key): string {
        return (string) ($this->job['labels'][$key] ?? $key);
    }

    /**
     * Set the current step: update the status, the maintenance page and the console.
     *
     * @param string $step
     * @return void
     */
    private function step(string $step): void {
        $previous = (string) ($this->status['step'] ?? '');
        if ($previous !== '' && $previous !== $step && in_array($previous, $this->status['steps'] ?? [], true)) {
            $this->status['stepsdone'] = array_values(array_unique(array_merge($this->status['stepsdone'] ?? [], [$previous])));
        }
        $this->status['stepstarted'] = time();
        $this->set_state($this->status['state'] ?? 'running', $step);
        if ($this->maintenanceours && $step !== 'done') {
            try {
                $this->write_maintenance_page();
            } catch (Throwable $e) {
                $this->log('WARNING: ' . $e->getMessage());
            }
        }
        $steps = $this->status['steps'] ?? [];
        $pos = array_search($step, $steps, true);
        if ($this->output === 'progress' && $pos !== false) {
            $percent = $this->percent();
            $filled = (int) round($percent / 5);
            printf(
                "[%d/%d] [%s%s] %3d %%  %s\n",
                $pos + 1,
                count($steps),
                str_repeat('#', $filled),
                str_repeat('.', 20 - $filled),
                $percent,
                $this->label('step_' . $step)
            );
        }
    }

    /**
     * Update the status file.
     *
     * @param string $state
     * @param string $step
     * @param string|null $message
     * @return void
     */
    private function set_state(string $state, string $step, ?string $message = null): void {
        $this->status['state'] = $state;
        $this->status['step'] = $step;
        if ($state === 'success') {
            // Every planned step has been passed.
            $this->status['stepsdone'] = $this->status['steps'] ?? [];
        } else if ($state === 'rolledback') {
            $this->status['stepsdone'] = array_values(array_unique(array_merge(
                $this->status['stepsdone'] ?? [],
                array_intersect(['rollback', 'done'], $this->status['steps'] ?? [])
            )));
        }
        if ($message !== null) {
            $this->status['message'] = $message;
        }
        $this->status['updated'] = time();
        $this->write_json($this->statusfile, $this->status);
    }

    /**
     * Update a backup manifest.
     *
     * @param string $id
     * @param array $data
     * @return void
     */
    private function mark_backup(string $id, array $data): void {
        $file = $this->store_dir('rollback') . '/' . $id . '/manifest.json';
        $m = json_decode((string) @file_get_contents($file), true);
        if (is_array($m)) {
            $this->write_json($file, array_merge($m, $data));
        }
    }

    /**
     * Write JSON atomically.
     *
     * @param string $file
     * @param array $data
     * @return void
     */
    private function write_json(string $file, array $data): void {
        $tmp = $file . '.tmp' . getmypid();
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($tmp, 0640);
        // The plugin pages (web server user) read status files and manifests.
        $this->own($tmp, $this->dataowner);
        rename($tmp, $file);
    }

    /**
     * Write RESTORE.txt with step-by-step instructions for a manual restore into a backup.
     *
     * @param string $dir backup directory
     * @param array $manifest
     * @return void
     */
    private function write_restore_instructions(string $dir, array $manifest): void {
        $file = $dir . '/RESTORE.txt';
        file_put_contents($file, $this->restore_instructions($dir, $manifest));
        @chmod($file, 0640);
    }

    /**
     * Step-by-step instructions for restoring a backup by hand, with the concrete paths,
     * database and users of this site.
     *
     * @param string $dir backup directory
     * @param array $manifest
     * @return string
     */
    private function restore_instructions(string $dir, array $manifest): string {
        $db = $this->job['db'];
        $root = $this->job['installroot'];
        $data = $this->job['dataroot'];
        $user = escapeshellarg((string) $db['user']);
        $name = escapeshellarg((string) $db['name']);
        $host = (string) ($db['host'] ?: 'localhost');
        $like = str_replace('_', '\\_', $db['prefix']) . '%';
        $webuser = $this->dataowner['name'] ?? 'www-data';
        $owner = fn(?array $o) => $o ? (($this->user_name($o['uid']) ?? $o['uid']) . ':' . (function_exists('posix_getgrgid')
            ? (posix_getgrgid($o['gid'])['name'] ?? $o['gid']) : $o['gid'])) : 'www-data:www-data';
        $keep = '';
        foreach ($this->protected_paths() as $rel) {
            $keep .= ' ! -name ' . escapeshellarg(explode('/', $rel)[0]);
        }
        $l = fn(string $key) => $this->label($key);

        $t = $l('restore_title') . ': ' . $manifest['id'] . ' (Moodle ' . ($manifest['release'] ?? '?') . ', '
            . date('Y-m-d H:i', (int) $manifest['created']) . ")\n" . str_repeat('=', 72) . "\n\n";
        $t .= $l('restore_intro') . "\n\n";
        $t .= "Backup:   $dir\nCode:     $root\nData:     $data\n";
        $t .= 'Database: ' . $db['type'] . ' ' . $db['name'] . ' (' . $db['user'] . '@' . $host . ')'
            . ', prefix ' . $db['prefix'] . "\n";
        $t .= 'Owner:    code ' . $owner($this->codeowner) . ', data ' . $owner($this->dataowner) . "\n\n";

        $n = 0;
        $t .= ++$n . '. ' . $l('restore_step_maintenance') . "\n   ls -l $data/climaintenance.html\n\n";
        $unpack = fn(string $what, string $dest) => is_file("$dir/$what.zip")
            ? "   unzip -q -o $dir/$what.zip -d $dest\n" : "   tar -xzpf $dir/$what.tar.gz -C $dest\n";
        $t .= ++$n . '. ' . $l('restore_step_code') . "\n"
            . "   find $root -mindepth 1 -maxdepth 1$keep -exec rm -rf {} +\n"
            . $unpack('code', $root) . "\n";
        $t .= ++$n . '. ' . $l('restore_step_db') . "\n";
        if ($db['type'] === 'pgsql') {
            $conn = '-h ' . escapeshellarg($host) . ($db['port'] !== '' ? ' -p ' . (int) $db['port'] : '') . " -U $user";
            $t .= "   psql $conn -d $name -At -c \"SELECT 'DROP TABLE IF EXISTS ' || quote_ident(tablename) || ' CASCADE;'"
                . " FROM pg_tables WHERE schemaname = '{$db['schema']}' AND tablename LIKE '$like'\" > /tmp/moodle-drop.sql\n"
                . "   psql $conn -d $name -f /tmp/moodle-drop.sql\n"
                . "   psql $conn -d $name -At -c \"SELECT 'DROP SEQUENCE IF EXISTS ' || quote_ident(sequence_name) || ';'"
                . " FROM information_schema.sequences WHERE sequence_schema = '{$db['schema']}'"
                . " AND sequence_name LIKE '$like'\" | psql $conn -d $name\n";
            if (is_file($dir . '/db.dump')) {
                $t .= "   pg_restore $conn --no-owner --no-privileges --single-transaction -d $name $dir/db.dump\n\n";
            } else {
                $t .= "   gunzip -c $dir/db.sql.gz | psql $conn -d $name -v ON_ERROR_STOP=1 --single-transaction\n\n";
            }
        } else {
            $conn = '-h ' . escapeshellarg($host) . ($db['port'] !== '' ? ' -P ' . (int) $db['port'] : '') . " -u $user -p";
            $t .= "   mysql $conn $name -N -e \"SELECT CONCAT('DROP TABLE ', CHAR(96), table_name, CHAR(96), ';')"
                . " FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE '$like'\""
                . " > /tmp/moodle-drop.sql\n"
                . "   mysql $conn $name < /tmp/moodle-drop.sql\n"
                . "   gunzip -c $dir/db.sql.gz | sed -e '/^LOCK TABLES /d' -e '/^UNLOCK TABLES;/d' | mysql $conn $name\n\n";
        }
        $source = !empty($manifest['dataroot']) ? $this->dataroot_source($dir, $manifest) : null;
        if ($source && $source['type'] === 'rsync') {
            $ex = '';
            foreach ($this->dataroot_excludes() as $rel) {
                $ex .= ' --exclude=/' . $rel;
            }
            $t .= ++$n . '. ' . $l('restore_step_dataroot') . "\n"
                . '   rsync -a --delete' . $ex . ' --exclude=/.local_autoupdate_point ' . $source['path'] . "/ $data/\n"
                . '   ' . $l('restore_step_norsync') . "\n"
                . '   cp -a ' . $source['path'] . "/. $data/ && rm -f $data/.local_autoupdate_point\n\n";
        } else if ($source) {
            $t .= ++$n . '. ' . $l('restore_step_dataroot') . "\n" . $unpack('dataroot', $data) . "\n";
        }
        $t .= ++$n . '. ' . $l('restore_step_owner') . "\n"
            . '   chown -R ' . $owner($this->codeowner) . " $root\n"
            . "   chmod -R u+rwX,go+rX,go-w $root\n"
            . "   chmod 640 $root/config.php\n"
            . '   chown -R ' . $owner($this->dataowner) . " $data\n\n";
        $t .= ++$n . '. ' . $l('restore_step_check') . "\n"
            . "   sudo -u $webuser php $root/admin/cli/purge_caches.php\n"
            . "   sudo -u $webuser php $root/admin/cli/upgrade.php --non-interactive\n\n";
        $t .= ++$n . '. ' . $l('restore_step_finish') . "\n   rm $data/climaintenance.html\n";
        return $t;
    }

    /**
     * E-mail after a failed rollback: errors, instructions for the manual restore and the log.
     *
     * @param string $backupid
     * @param string $reason error of the update
     * @param string $rollbackerror error of the rollback
     * @return void
     */
    private function send_rollback_failed_mail(string $backupid, string $reason, string $rollbackerror): void {
        $dir = $this->store_dir('rollback') . '/' . $backupid;
        $manifest = json_decode((string) @file_get_contents($dir . '/manifest.json'), true)
            ?: ['id' => $backupid, 'created' => time()];
        $body = $this->label('mail_rollbackfailed_intro') . "\n\n"
            . $this->label('mail_error') . ': ' . $reason . "\n"
            . $this->label('mail_rollback_error') . ': ' . $rollbackerror . "\n\n"
            . $this->restore_instructions($dir, $manifest) . "\n"
            . 'Log: ' . $this->logfile . "\n\n" . $this->log_tail(40) . "\n";
        $this->send_mail($this->label('mail_rollbackfailed_subject'), $body);
    }

    /**
     * Send a plain-text mail to the notification addresses without Moodle (used when Moodle
     * itself is broken). Uses Moodle's SMTP settings with the PHPMailer copy that the plugin
     * placed next to the runner, otherwise PHP's mail().
     *
     * @param string $subject
     * @param string $body
     * @return void
     */
    private function send_mail(string $subject, string $body): void {
        $to = array_values(array_filter((array) ($this->job['notifyemails'] ?? [])));
        if (!$to) {
            return;
        }
        $smtp = (array) ($this->job['smtp'] ?? []);
        $subject = '[' . ($smtp['sitename'] ?? 'Moodle') . '] ' . $subject;
        $lib = __DIR__ . '/phpmailer';
        $hosts = '';
        if (is_file($lib . '/PHPMailer.php')) {
            try {
                require_once($lib . '/Exception.php');
                require_once($lib . '/PHPMailer.php');
                require_once($lib . '/SMTP.php');
                $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                // Accept every address Moodle accepts (e.g. noreply@localhost on intranet sites).
                \PHPMailer\PHPMailer\PHPMailer::$validator = static fn($address)
                    => (bool) preg_match('/^[^@\s]+@[^@\s]+$/', $address);
                $mail->CharSet = 'UTF-8';
                $hosts = trim((string) ($smtp['hosts'] ?? ''));
                if ($hosts !== '' && $hosts !== 'qmail') {
                    $mail->isSMTP();
                    $mail->Host = $hosts;
                    if (!empty($smtp['user'])) {
                        $mail->SMTPAuth = true;
                        $mail->Username = (string) $smtp['user'];
                        $mail->Password = (string) ($smtp['pass'] ?? '');
                        $mail->AuthType = in_array($smtp['authtype'] ?? '', ['LOGIN', 'PLAIN'], true) ? $smtp['authtype'] : '';
                    }
                    if (!empty($smtp['secure'])) {
                        $mail->SMTPSecure = (string) $smtp['secure'];
                    }
                } else {
                    $mail->isMail();
                }
                $mail->setFrom((string) ($smtp['from'] ?? 'noreply@localhost'), (string) ($smtp['sitename'] ?? 'Moodle'));
                foreach ($to as $address) {
                    $mail->addAddress($address);
                }
                $mail->Subject = $subject;
                $mail->Body = $body;
                $mail->send();
                $this->log('Mail sent to ' . implode(', ', $to));
                return;
            } catch (Throwable $e) {
                $this->log('WARNING: mail via ' . ($hosts !== '' ? 'SMTP' : 'PHPMailer') . ' failed: ' . $e->getMessage());
            }
        }
        if (function_exists('mail') && @mail(implode(', ', $to), $subject, $body)) {
            $this->log('Mail sent with mail() to ' . implode(', ', $to));
        } else {
            $this->log('WARNING: no mail could be sent');
        }
    }

    /**
     * Remove secrets and temporary files.
     *
     * @return void
     */
    private function cleanup(): void {
        if ($this->mysqlcnf) {
            @unlink($this->mysqlcnf);
        }
        @unlink($this->jobfile);
        if (!empty($this->job['core']['package'])) {
            @unlink($this->job['core']['package']);
        }
        $stage = $this->job['workdir'] . '/stage/' . $this->id;
        if (is_dir($stage)) {
            try {
                $this->rrmdir($stage);
            } catch (Throwable $e) {
                $this->log('WARNING: ' . $e->getMessage());
            }
        }
    }
}
