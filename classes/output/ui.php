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

use html_writer;
use local_autoupdate\local\compatibility;
use local_autoupdate\local\requirements;
use moodle_url;

/**
 * Small output helpers shared by the plugin pages.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ui {
    /**
     * Tab navigation between the plugin pages.
     *
     * @param string $current settings|status|requirements|rollback
     * @return string HTML
     */
    public static function navigation(string $current): string {
        global $OUTPUT;
        $c = 'local_autoupdate';
        $pro = \local_autoupdate\local\license::is_pro();
        $tabs = [
            new \tabobject('status', new moodle_url('/local/autoupdate/index.php'), get_string('statuspage', $c)),
            new \tabobject('plan', new moodle_url('/local/autoupdate/plan.php'), get_string('planpage', $c)),
            new \tabobject('rollback', new moodle_url('/local/autoupdate/rollback.php'), get_string('rollbackpage', $c)),
            new \tabobject(
                'backups',
                new moodle_url('/local/autoupdate/backups.php'),
                get_string('backupspage', $c) . ($pro ? '' : ' (' . get_string('edition_pro', $c) . ')')
            ),
            new \tabobject(
                'requirements',
                new moodle_url('/local/autoupdate/requirements.php'),
                get_string('requirementspage', $c)
            ),
            new \tabobject(
                'settings',
                new moodle_url('/admin/settings.php', ['section' => $c . '_settings']),
                get_string('settings', $c)
            ),
        ];
        return $OUTPUT->render(new \tabtree($tabs, $current));
    }

    /**
     * Green/red box with the overall result of the requirement checks.
     *
     * @param array[]|null $items results of requirements::check()
     * @return string HTML
     */
    public static function requirements_badge(?array $items = null): string {
        $c = 'local_autoupdate';
        try {
            $items = $items ?? requirements::check();
        } catch (\Throwable $e) {
            return '';
        }
        $ok = requirements::overall($items) === requirements::OK;
        $warnings = count(array_filter($items, fn($i) => $i['status'] === requirements::WARNING));
        $errors = count(array_filter($items, fn($i) => $i['status'] === requirements::ERROR));
        $text = get_string($ok ? 'req_overall_ok' : 'req_overall_error', $c, (object) [
            'errors' => $errors, 'warnings' => $warnings,
        ]);
        $link = html_writer::link(new moodle_url('/local/autoupdate/requirements.php'), get_string('req_details', $c));
        return html_writer::div(
            self::icon($ok ? requirements::OK : requirements::ERROR) . ' ' . $text . ' ' . $link,
            'alert ' . ($ok ? 'alert-success' : 'alert-danger') . ' local-autoupdate'
        );
    }

    /**
     * Notices about configured Pro features that the active edition does not provide.
     *
     * @return string HTML
     */
    public static function edition_notices(): string {
        $html = '';
        foreach (\local_autoupdate\local\license::restricted_settings() as $string) {
            $html .= html_writer::div(get_string($string, 'local_autoupdate'), 'alert alert-info');
        }
        return $html;
    }

    /**
     * Result of the compatibility check of the additional plugins.
     *
     * @param array $compat result of compatibility::check() with 'release'
     * @return string HTML
     */
    public static function compatibility(array $compat): string {
        global $OUTPUT;
        $c = 'local_autoupdate';
        $html = $OUTPUT->heading(get_string('compat_heading', $c, $compat['release']), 4);
        $html .= html_writer::div(
            self::icon($compat['overall']) . ' ' . s(compatibility::summary($compat)) . ' · '
                . get_string('compat_checked', $c, userdate($compat['time'])),
            'mb-2'
        );
        if (!$compat['items']) {
            return $html . html_writer::div(get_string('compat_none', $c), 'mb-3');
        }
        $map = [
            compatibility::OK => requirements::OK,
            compatibility::UPDATE => requirements::WARNING,
            compatibility::UNKNOWN => requirements::WARNING,
            compatibility::INCOMPATIBLE => requirements::ERROR,
        ];
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable';
        $table->head = [
            get_string('component', $c),
            get_string('installedversion', $c),
            get_string('state', $c),
            get_string('message', $c),
        ];
        foreach ($compat['items'] as $item) {
            $badge = self::icon($map[$item['status']], get_string('compat_status_' . $item['status'], $c));
            $table->data[] = [
                s($item['name']) . html_writer::div(s($item['component']), 'small text-muted'),
                s($item['installed']),
                $badge,
                s($item['reason']),
            ];
        }
        return $html . html_writer::table($table);
    }

    /**
     * Coloured status badge.
     *
     * @param string $status ok|warning|error|info
     * @param string|null $label text of the badge (default: name of the status)
     * @return string HTML
     */
    public static function icon(string $status, ?string $label = null): string {
        $c = 'local_autoupdate';
        $map = [
            requirements::OK => ['ok', 'status_ok'],
            requirements::WARNING => ['warning', 'status_warning'],
            requirements::ERROR => ['error', 'status_error'],
            requirements::INFO => ['info', 'status_info'],
        ];
        [$class, $string] = $map[$status] ?? $map[requirements::ERROR];
        return html_writer::span($label ?? get_string($string, $c), 'la-badge la-badge-' . $class);
    }

    /**
     * Show and hide form parts: data-show-if="name=value" / data-hide-if="name=value" on an
     * element follows the current value of the radio buttons or select with that name.
     *
     * @param string $formid
     * @return void
     */
    public static function form_toggles(string $formid): void {
        global $PAGE;
        $PAGE->requires->js_amd_inline('
(function() {
    var form = document.getElementById(' . json_encode($formid) . ');
    if (!form) {
        return;
    }
    var value = function(name) {
        var checked = form.querySelector("input[name=\'" + name + "\']:checked");
        if (checked) {
            return checked.value;
        }
        var select = form.querySelector("select[name=\'" + name + "\']");
        return select ? select.value : "";
    };
    var update = function() {
        form.querySelectorAll("[data-show-if], [data-hide-if]").forEach(function(el) {
            var rule = el.getAttribute("data-show-if") || el.getAttribute("data-hide-if");
            var parts = rule.split("=");
            var match = value(parts[0]) === parts[1];
            el.hidden = el.hasAttribute("data-show-if") ? !match : match;
        });
    };
    form.addEventListener("change", update);
    update();
})();
');
    }

    /**
     * Context for the template local_autoupdate/schedule_fields.
     *
     * @param string $prefix "", "p" or "b"
     * @param array $cfg result of schedule::config()
     * @return array
     */
    public static function schedule_context(string $prefix, array $cfg): array {
        $c = 'local_autoupdate';
        $freqs = [];
        foreach (\local_autoupdate\local\schedule::FREQS as $f) {
            $freqs[] = ['value' => $f, 'label' => get_string('freq_' . $f, $c), 'checked' => $cfg['freq'] === $f];
        }
        $days = [];
        $monthday = [];
        foreach ([1, 2, 3, 4, 5, 6, 0] as $d) {
            $name = \local_autoupdate\local\schedule::weekday_name($d);
            $days[] = ['value' => $d, 'label' => \core_text::substr($name, 0, 2), 'title' => $name,
                'checked' => in_array($d, $cfg['days'], true)];
            $monthday[] = ['value' => $d, 'label' => $name, 'selected' => $cfg['days'][0] === $d];
        }
        $weeks = [];
        foreach ([1, 2, 3, 4, 5] as $w) {
            $weeks[] = ['value' => $w, 'label' => get_string('week_' . $w, $c), 'selected' => $cfg['week'] === $w];
        }
        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[] = ['value' => $h, 'label' => sprintf('%02d', $h), 'selected' => $cfg['hour'] === $h];
        }
        $minutes = [];
        for ($m = 0; $m < 60; $m += 5) {
            $minutes[] = ['value' => $m, 'label' => sprintf('%02d', $m), 'selected' => $cfg['minute'] === $m];
        }
        if ($cfg['minute'] % 5) {
            $minutes[] = ['value' => $cfg['minute'], 'label' => sprintf('%02d', $cfg['minute']), 'selected' => true];
        }
        return [
            'prefix' => $prefix, 'freqs' => $freqs, 'days' => $days, 'weeks' => $weeks, 'monthday' => $monthday,
            'hours' => $hours, 'minutes' => $minutes, 'timezone' => \core_date::get_server_timezone(),
        ];
    }

    /**
     * Read the fields of a schedule from the request and store them.
     *
     * @param string $prefix
     * @return void
     */
    public static function save_schedule(string $prefix): void {
        $c = 'local_autoupdate';
        $freq = optional_param($prefix . 'schedfreq', 'daily', PARAM_ALPHA);
        if (!in_array($freq, \local_autoupdate\local\schedule::FREQS, true)) {
            $freq = 'daily';
        }
        if ($freq === 'monthly') {
            $days = [optional_param($prefix . 'schedmonthday', 0, PARAM_INT)];
        } else {
            $days = optional_param_array($prefix . 'scheddays', [], PARAM_INT);
        }
        $days = array_values(array_unique(array_filter(array_map('intval', $days), fn($d) => $d >= 0 && $d <= 6)));
        if ($freq === 'weekly' && !$days) {
            $days = [0];
        }
        set_config($prefix . 'schedfreq', $freq, $c);
        set_config($prefix . 'scheddays', implode(',', $days), $c);
        set_config($prefix . 'schedweek', max(1, min(5, optional_param($prefix . 'schedweek', 1, PARAM_INT))), $c);
        set_config($prefix . 'schedhour', max(0, min(23, optional_param($prefix . 'schedhour', 3, PARAM_INT))), $c);
        set_config($prefix . 'schedminute', max(0, min(59, optional_param($prefix . 'schedminute', 0, PARAM_INT))), $c);
    }

    /**
     * Cron state for the planning pages.
     *
     * @return array ['text' => string, 'warning' => bool]
     */
    public static function cron_state(): array {
        $c = 'local_autoupdate';
        $last = \local_autoupdate\local\schedule::last_cron();
        if (!$last) {
            return ['text' => get_string('cron_never', $c), 'warning' => true];
        }
        $ago = time() - $last;
        return [
            'text' => get_string('cron_last', $c, format_time(max(1, $ago))),
            'warning' => $ago > 10 * MINSECS,
        ];
    }
}
