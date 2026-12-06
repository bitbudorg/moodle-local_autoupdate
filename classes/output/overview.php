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
use local_autoupdate\local\compatibility;
use local_autoupdate\local\environment;
use local_autoupdate\local\requirements;
use local_autoupdate\local\updater;
use moodle_url;

/**
 * Data for the overview page (templates local_autoupdate/overview, hero, updates, history).
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overview {
    /** @var int Update information older than this is fetched again in the background when the page is opened. */
    public const CHECK_MAXAGE = 6 * HOURSECS;

    /** @var string */
    private const C = 'local_autoupdate';

    /**
     * Whether the page should look for updates in the background now.
     *
     * @param array $plan
     * @return bool
     */
    public static function needs_check(array $plan): bool {
        $last = (int) \core\update\checker::instance()->get_last_timefetched();
        return $last < time() - self::CHECK_MAXAGE || !empty($plan['compat']['pending']);
    }

    /**
     * Complete page body.
     *
     * @param array $plan result of updater::plan()
     * @param bool $checking an update check runs in the background
     * @param bool $allhistory show all jobs instead of the latest ones
     * @return string HTML
     */
    public static function render(array $plan, bool $checking, bool $allhistory = false): string {
        global $OUTPUT;
        $summary = requirements::summary();
        $context = [
            'checkurl' => (new moodle_url('/local/autoupdate/check_ajax.php'))->out(false),
            'sesskey' => sesskey(),
            'checking' => $checking,
            'hero' => self::hero($plan, $summary, $checking),
            'cards' => self::cards($plan, $summary),
            'updates' => self::updates($plan, $checking),
            'disabled' => self::disabled_plugins(),
            'history' => self::history($allhistory),
        ];
        $context['hasdisabled'] = !empty($context['disabled']);
        return $OUTPUT->render_from_template('local_autoupdate/overview', $context);
    }

    /**
     * Rendered regions after a background check (for check_ajax.php).
     *
     * @param array $plan
     * @return array ['hero' => HTML, 'updates' => HTML]
     */
    public static function regions(array $plan): array {
        global $OUTPUT;
        $summary = requirements::summary(true);
        return [
            'hero' => $OUTPUT->render_from_template('local_autoupdate/hero', ['hero' => self::hero($plan, $summary, false)]),
            'updates' => $OUTPUT->render_from_template('local_autoupdate/updates', ['updates' => self::updates($plan, false)]),
        ];
    }

    /**
     * The big status box at the top.
     *
     * @param array $plan
     * @param array $summary result of requirements::summary()
     * @param bool $checking
     * @return array
     */
    public static function hero(array $plan, array $summary, bool $checking): array {
        global $CFG, $OUTPUT;
        $c = self::C;
        $active = updater::active_job();
        $count = ($plan['core'] ? 1 : 0) + count($plan['plugins']);
        $installed = get_string('hero_installed', $c, $CFG->release);
        $checker = \core\update\checker::instance();
        $last = $checker->get_last_timefetched();
        $hero = [
            'checking' => $checking,
            'checkingtext' => get_string('checking', $c),
            'spinner' => $OUTPUT->pix_icon('i/loading', ''),
            'lastcheck' => $last ? get_string('lastcheck', $c, userdate($last, get_string('strftimedatetimeshort', 'langconfig')))
                : get_string('lastcheck_never', $c),
            'checknowurl' => (new moodle_url('/local/autoupdate/index.php', ['action' => 'check', 'sesskey' => sesskey()]))
                ->out(false),
            'checknow' => get_string('checknow', $c),
            'subtitle' => $installed,
        ];

        if ($active) {
            $hero += [
                'state' => 'running',
                'icon' => $OUTPUT->pix_icon('i/loading', ''),
                'title' => get_string('hero_running', $c),
                'subtitle' => get_string('step_' . ($active['step'] ?: 'start'), $c),
                'primary' => [
                    'url' => (new moodle_url('/local/autoupdate/progress.php', ['job' => $active['id']]))->out(false),
                    'text' => get_string('progress_show', $c),
                ],
            ];
        } else if ($summary['status'] === requirements::ERROR) {
            $hero += [
                'state' => 'blocked',
                'icon' => $OUTPUT->pix_icon('i/invalid', ''),
                'title' => get_string('hero_blocked', $c),
                'text' => get_string('hero_blocked_text', $c, $summary['errors']),
                'primary' => [
                    'url' => (new moodle_url('/local/autoupdate/requirements.php'))->out(false),
                    'text' => get_string('hero_showproblems', $c),
                ],
            ];
        } else if ($count) {
            if ($plan['core']) {
                $title = get_string('hero_core', $c, $plan['core']['release']);
                $text = count($plan['plugins']) ? get_string('hero_andplugins', $c, count($plan['plugins'])) : '';
            } else {
                $title = get_string('hero_plugins', $c, count($plan['plugins']));
                $text = '';
            }
            $auto = \local_autoupdate\local\schedule::is_auto();
            $hero += [
                'state' => 'update',
                'icon' => $OUTPUT->pix_icon('t/up', ''),
                'title' => $title,
                'text' => trim($text . ' ' . ($auto ? get_string('hero_autonext', $c, self::next_run()) : '')),
                'primary' => [
                    'url' => (new moodle_url('/local/autoupdate/index.php', ['action' => 'update', 'sesskey' => sesskey()]))
                        ->out(false),
                    'text' => get_string('updatenow', $c),
                ],
            ];
        } else {
            $hero += [
                'state' => 'uptodate',
                'icon' => $OUTPUT->pix_icon('i/checkedcircle', ''),
                'title' => get_string($checking ? 'hero_checking' : 'hero_uptodate', $c),
                'text' => $plan['coreblocked'] ? '' : get_string('hero_uptodate_text', $c),
            ];
        }
        if (!empty($plan['coreblocked']) && !$active) {
            $hero['notice'] = $plan['coreblocked'];
        }
        if (!empty($plan['autopaused']) && !$active && \local_autoupdate\local\schedule::is_auto()) {
            $hero['notice'] = get_string('autopaused', $c, (object) [
                'release' => $plan['core']['release'],
                'date' => userdate($plan['autopaused']['created'] ?? 0, get_string('strftimedatetimeshort', 'langconfig')),
            ]);
            $hero['text'] = '';
        }
        return $hero;
    }

    /**
     * Next automatic run as text ('' when updates are manual).
     *
     * @return string
     */
    public static function next_run(): string {
        $c = self::C;
        if (!\local_autoupdate\local\schedule::is_auto()) {
            return '';
        }
        if (get_config($c, 'trigger') === 'cli') {
            return get_string('trigger_cron', $c);
        }
        if (\local_autoupdate\local\schedule::due('core')) {
            return get_string('nextcron', $c);
        }
        $next = \local_autoupdate\local\schedule::next_run('core');
        return $next ? userdate($next, get_string('strftimedatetimeshort', 'langconfig')) : '';
    }

    /**
     * The four summary cards (automatic updates, update mode, backups, requirements).
     *
     * @param array $plan
     * @param array $summary
     * @return array[]
     */
    public static function cards(array $plan, array $summary): array {
        global $OUTPUT;
        $c = self::C;
        $settings = (new moodle_url('/local/autoupdate/plan.php'))->out(false);

        if (\local_autoupdate\local\schedule::is_auto()) {
            $auto = get_config($c, 'trigger') === 'cli'
                ? get_string('card_auto_cli', $c)
                : \local_autoupdate\local\schedule::describe('core');
            $autometa = get_string('card_auto_next', $c, self::next_run());
            $autostate = 'ok';
        } else {
            $auto = get_string('card_auto_off', $c);
            $autometa = get_string('card_auto_offmeta', $c);
            $autostate = 'neutral';
        }

        $type = $plan['type'];
        $modemeta = $type === 'plugins' ? '' : get_string(updater::plugins_enabled() ? 'card_mode_withplugins'
            : 'card_mode_withoutplugins', $c);
        $modemeta .= ($modemeta !== '' ? ' · ' : '') . get_string('card_mode_compat_' . compatibility::mode(), $c);

        // Pro with scheduled backups: the backups; otherwise the rollback points.
        $usebackups = \local_autoupdate\local\schedule::backups_enabled();
        $store = $usebackups ? backup_manager::BACKUP : backup_manager::ROLLBACK;
        $backups = array_filter(backup_manager::list($store, false), fn($b) => ($b['status'] ?? '') === 'complete');
        $newest = reset($backups);
        $backupvalue = $backups ? get_string('card_backups_count', $c, count($backups)) : get_string('card_backups_none', $c);
        $backupmeta = $newest ? get_string('card_backups_newest', $c, userdate(
            $newest['created'],
            get_string('strftimedatetimeshort', 'langconfig')
        )) : get_string('card_backups_notkept', $c);
        $backuptitle = get_string($usebackups ? 'backupspage' : 'rb_points', $c);
        $backupurl = (new moodle_url($usebackups ? '/local/autoupdate/backups.php' : '/local/autoupdate/rollback.php'))->out(false);

        if ($summary['status'] === requirements::ERROR) {
            $reqvalue = get_string('card_req_errors', $c, $summary['errors']);
            $reqstate = 'error';
        } else if ($summary['warnings']) {
            $reqvalue = get_string('card_req_warnings', $c, $summary['warnings']);
            $reqstate = 'warning';
        } else {
            $reqvalue = get_string('card_req_ok', $c);
            $reqstate = 'ok';
        }
        $reqmeta = $summary['infos'] ? get_string('card_req_infos', $c, $summary['infos']) : get_string('card_req_details', $c);

        return [
            ['title' => get_string('card_auto', $c), 'value' => $auto, 'meta' => $autometa, 'state' => $autostate,
                'icon' => $OUTPUT->pix_icon('i/scheduled', ''), 'url' => $settings],
            ['title' => get_string('upgradetype', $c), 'value' => get_string('upgradetype_' . $type, $c), 'meta' => $modemeta,
                'state' => 'neutral', 'icon' => $OUTPUT->pix_icon('i/settings', ''), 'url' => $settings],
            ['title' => $backuptitle, 'value' => $backupvalue, 'meta' => $backupmeta, 'state' => 'neutral',
                'icon' => $OUTPUT->pix_icon('i/db', ''), 'url' => $backupurl],
            ['title' => get_string('requirementspage', $c), 'value' => $reqvalue, 'meta' => $reqmeta, 'state' => $reqstate,
                'icon' => $OUTPUT->pix_icon($reqstate === 'ok' ? 'i/checkedcircle' : 'i/warning', ''),
                'url' => (new moodle_url('/local/autoupdate/requirements.php'))->out(false)],
        ];
    }

    /**
     * List of available updates and the plugin compatibility.
     *
     * @param array $plan
     * @param bool $checking
     * @return array
     */
    public static function updates(array $plan, bool $checking): array {
        global $CFG, $OUTPUT;
        $c = self::C;
        $arrow = $OUTPUT->pix_icon('t/right', '');
        $items = [];
        if ($plan['core']) {
            $badges = [];
            if ($plan['core']['major']) {
                $badges[] = ['text' => get_string('badge_major', $c), 'class' => 'warning'];
            }
            if (!empty($plan['core']['build'])) {
                $badges[] = ['text' => get_string('badge_plus', $c), 'class' => 'info'];
            }
            $items[] = ['name' => 'Moodle', 'component' => 'core', 'from' => $CFG->release, 'to' => $plan['core']['release'],
                'badges' => $badges, 'arrow' => $arrow, 'core' => true];
        }
        $pluginman = \core_plugin_manager::instance();
        foreach ($plan['plugins'] as $component => $p) {
            $info = $pluginman->get_plugin_info($component);
            $items[] = [
                'name' => $info ? (string) $info->displayname : $component,
                'component' => $component,
                'from' => $info && !empty($info->release) ? $info->release : $p['current'],
                'to' => $p['release'] !== '' ? $p['release'] : $p['new'],
                'badges' => [['text' => get_string('badge_plugin', $c), 'class' => 'neutral']],
                'arrow' => $arrow,
            ];
        }

        foreach ($plan['failedplugins'] ?? [] as $component => $p) {
            $info = $pluginman->get_plugin_info($component);
            $items[] = [
                'name' => $info ? (string) $info->displayname : $component,
                'component' => $component,
                'from' => $info && !empty($info->release) ? $info->release : $p['current'],
                'to' => $p['release'] !== '' ? $p['release'] : $p['new'],
                'badges' => [['text' => get_string('badge_failedbefore', $c), 'class' => 'warning']],
                'arrow' => $arrow,
                'skipped' => true,
            ];
        }

        $compat = null;
        if (!empty($plan['compat']) && empty($plan['compat']['pending'])) {
            $labels = [
                compatibility::OK => 'ok', compatibility::UPDATE => 'info',
                compatibility::UNKNOWN => 'warning', compatibility::INCOMPATIBLE => 'error',
            ];
            $rows = [];
            foreach ($plan['compat']['items'] as $item) {
                $action = $plan['setaside'][$item['component']] ?? null;
                $rows[] = [
                    'name' => $item['name'],
                    'component' => $item['component'],
                    'installed' => $item['installed'],
                    'status' => get_string('compat_status_' . $item['status'], $c),
                    'class' => $labels[$item['status']],
                    'reason' => $item['reason'],
                    'action' => $action ? get_string('compataction_' . $action, $c) : '',
                ];
            }
            $compat = [
                'title' => get_string('compat_heading', $c, $plan['compat']['release']),
                'summary' => compatibility::summary($plan['compat']),
                'mode' => get_string('compatmode_' . $plan['compatmode'], $c),
                'rows' => $rows,
                'hasrows' => !empty($rows),
                'none' => get_string('compat_none', $c),
            ];
        }

        return [
            'title' => get_string('availableupdates', $c),
            'checking' => $checking,
            'checkingtext' => get_string('checking', $c),
            'spinner' => $OUTPUT->pix_icon('i/loading', ''),
            'items' => $items,
            'hasitems' => !empty($items),
            'none' => get_string('nothingtodo', $c),
            'compat' => $compat,
            'compatpending' => !empty($plan['compat']['pending']),
            'compatpendingtext' => get_string('compat_pending', $c),
            'maintenancehint' => $items ? get_string('maintenancehint', $c) : '',
        ];
    }

    /**
     * Plugins that an earlier update took out of the code base because they were incompatible.
     * Their code stays in moodledata/local_autoupdate/setaside/<job>/<component> and can be
     * downloaded as a ZIP file for a manual installation attempt (also for plugins that are not
     * in the Moodle plugins directory).
     *
     * @return array[]
     */
    public static function disabled_plugins(): array {
        global $CFG;
        $c = self::C;
        $result = [];
        $pluginman = \core_plugin_manager::instance();
        foreach (self::setaside_dirs() as $component => $dir) {
            $info = $pluginman->get_plugin_info($component);
            if ($info && $info->get_status() !== \core_plugin_manager::PLUGIN_STATUS_MISSING) {
                // Back in the code base (reinstalled or put back by hand).
                continue;
            }
            $meta = self::version_info($dir . '/version.php');
            $reasons = [];
            if ($meta['incompatible'] && $meta['incompatible'] <= (int) $CFG->branch) {
                $reasons[] = get_string('disabled_reason_incompatible', $c, compatibility::branch_label($meta['incompatible']));
            }
            if ($meta['requires'] && $meta['requires'] > (float) $CFG->version) {
                $reasons[] = get_string('disabled_reason_requires', $c, $meta['requires']);
            }
            if ($meta['supported'] && $meta['supported'][1] < (int) $CFG->branch) {
                $upto = compatibility::branch_label($meta['supported'][1]);
                $reasons[] = get_string('disabled_reason_supported', $c, $upto);
            }
            if (!$reasons) {
                $reasons[] = get_string('disabled_reason_failed', $c);
            }
            $params = ['component' => $component, 'sesskey' => sesskey()];
            $name = $info ? (string) $info->displayname : $component;
            $langfile = (string) @file_get_contents($dir . '/lang/en/' . $component . '.php');
            if (!$info && preg_match('/\$string\[\'pluginname\'\]\s*=\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $langfile, $m)) {
                // Uninstalled: the name from the kept language file.
                $name = stripslashes($m[1]);
            }
            $result[] = [
                'name' => $name,
                'component' => $component,
                'release' => $meta['release'],
                'path' => $dir,
                'time' => userdate(filemtime($dir), get_string('strftimedatetimeshort', 'langconfig')),
                'uninstalled' => $info === null,
                'reasons' => implode(' ', $reasons),
                'download' => (new moodle_url('/local/autoupdate/plugincode.php', $params + ['action' => 'download']))->out(false),
                'delete' => (new moodle_url('/local/autoupdate/plugincode.php', $params + ['action' => 'delete']))->out(false),
            ];
        }
        return $result;
    }

    /**
     * Newest kept code of every set-aside plugin.
     *
     * @return string[] component => directory
     */
    public static function setaside_dirs(): array {
        $dirs = [];
        foreach (glob(environment::workdir() . '/setaside/*/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $component = basename($dir);
            if (!isset($dirs[$component]) || filemtime($dir) > filemtime($dirs[$component])) {
                $dirs[$component] = $dir;
            }
        }
        ksort($dirs);
        return $dirs;
    }

    /**
     * Values from a plugin's version.php, read as text (the file is not executed).
     *
     * @param string $file
     * @return array ['release', 'requires' (float|null), 'incompatible' (int|null), 'supported' (int[]|null)]
     */
    public static function version_info(string $file): array {
        $text = (string) @file_get_contents($file);
        $result = ['release' => '', 'requires' => null, 'incompatible' => null, 'supported' => null];
        if (preg_match('/\$plugin->release\s*=\s*[\'"]([^\'"]*)/', $text, $m)) {
            $result['release'] = $m[1];
        }
        if (preg_match('/\$plugin->requires\s*=\s*([0-9.]+)/', $text, $m)) {
            $result['requires'] = (float) $m[1];
        }
        if (preg_match('/\$plugin->incompatible\s*=\s*\[?\s*(\d+)/', $text, $m)) {
            $result['incompatible'] = (int) $m[1];
        }
        if (preg_match('/\$plugin->supported\s*=\s*\[\s*(\d+)\s*,\s*(\d+)\s*\]/', $text, $m)) {
            $result['supported'] = [(int) $m[1], (int) $m[2]];
        }
        return $result;
    }

    /**
     * Job history.
     *
     * @param bool $all
     * @return array
     */
    public static function history(bool $all): array {
        $c = self::C;
        $limit = $all ? 200 : 8;
        $jobs = updater::jobs($limit + 1);
        $more = !$all && count($jobs) > $limit;
        $rows = [];
        $classes = [
            'success' => 'ok', 'rolledback' => 'warning', 'rollbackfailed' => 'error', 'failed' => 'error',
            'aborted' => 'neutral', 'noupdates' => 'neutral', 'queued' => 'info', 'starting' => 'info',
            'running' => 'info', 'rollingback' => 'warning',
        ];
        foreach (array_slice($jobs, 0, $limit) as $j) {
            $state = $j['state'] ?? 'failed';
            $to = $j['newrelease'] ?? $j['to'] ?? '';
            $rows[] = [
                'date' => userdate($j['created'] ?? 0, get_string('strftimedatetimeshort', 'langconfig')),
                'type' => get_string('jobtype_' . ($j['type'] ?? 'update'), $c),
                'trigger' => get_string('trigger_' . ($j['trigger'] ?? 'manual'), $c),
                'state' => get_string('state_' . $state, $c),
                'class' => $classes[$state] ?? 'neutral',
                'versions' => trim(($j['from'] ?? '') . ($to !== '' && $to !== ($j['from'] ?? '') ? ' → ' . $to : '')),
                'message' => shorten_text((string) ($j['message'] ?? ''), 140),
                'url' => (new moodle_url('/local/autoupdate/progress.php', ['job' => $j['id']]))->out(false),
            ];
        }
        return [
            'title' => get_string('jobs', $c),
            'rows' => $rows,
            'hasrows' => !empty($rows),
            'none' => get_string('nojobs', $c),
            'more' => $more,
            'moreurl' => (new moodle_url('/local/autoupdate/index.php', ['history' => 'all']))->out(false),
            'moretext' => get_string('history_all', $c),
        ];
    }
}
