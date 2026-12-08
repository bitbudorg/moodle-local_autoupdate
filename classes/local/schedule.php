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
 * Update schedule.
 *
 * Moodle's scheduled task of the plugin runs every minute and asks this class whether a slot
 * is due. The plugin therefore never changes the timing of Moodle's task, a slot that cron
 * missed (server down, cron stopped) is caught up within GRACE seconds, and the times always
 * refer to the time zone of the site (Site administration > General > Location > Time zone).
 *
 * Basic edition: Moodle and plugin updates once a day at 03:00. Pro edition: free time and a
 * pattern (daily, on working days, on chosen weekdays, monthly on the n-th weekday), and an
 * own schedule for plugin updates.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class schedule {
    /** @var int A slot is caught up if cron reaches it within this time. */
    public const GRACE = 6 * HOURSECS;

    /** @var string[] Allowed patterns. */
    public const FREQS = ['daily', 'weekdays', 'weekly', 'monthly'];

    /** @var string */
    private const C = 'local_autoupdate';

    /**
     * Whether updates are automatic. Not yet saved settings count as their defaults
     * (automatic), e.g. right after the installation.
     *
     * @return bool
     */
    public static function is_auto(): bool {
        $mode = get_config(self::C, 'updatemode');
        return $mode === false || $mode === '' || $mode === 'auto';
    }

    /**
     * Whether automatic updates are started by Moodle's scheduled task (default) rather than
     * by a system cron job.
     *
     * @return bool
     */
    public static function uses_task(): bool {
        return self::is_auto() && get_config(self::C, 'trigger') !== 'cli';
    }

    /**
     * Whether scheduled backups are on (Pro).
     *
     * @return bool
     */
    public static function backups_enabled(): bool {
        return license::is_pro() && (bool) get_config(self::C, 'backupauto');
    }

    /**
     * Whether plugin updates have their own schedule (Pro).
     *
     * @return bool
     */
    public static function separate_plugins(): bool {
        return license::is_pro() && get_config(self::C, 'pluginschedule') === 'own';
    }

    /**
     * Effective schedule (the Basic edition always uses daily at 03:00).
     *
     * @param string $which core|plugins|backup
     * @return array ['freq' => string, 'days' => int[] (0 = Sunday), 'week' => int (1-4, 5 = last), 'hour' => int, 'minute' => int]
     */
    public static function config(string $which = 'core'): array {
        if (!license::is_pro()) {
            return ['freq' => 'daily', 'days' => [0], 'week' => 1, 'hour' => 3, 'minute' => 0];
        }
        $p = ['plugins' => 'p', 'backup' => 'b'][$which] ?? '';
        $freq = (string) get_config(self::C, $p . 'schedfreq');
        $days = array_values(array_unique(array_filter(
            array_map('intval', explode(',', (string) get_config(self::C, $p . 'scheddays'))),
            fn($d) => $d >= 0 && $d <= 6
        )));
        $hour = get_config(self::C, $p . 'schedhour');
        if ($hour === false && $which === 'backup') {
            // Backups: by default at 01:00, before the update window.
            $hour = 1;
        }
        $minute = get_config(self::C, $p . 'schedminute');
        $week = (int) get_config(self::C, $p . 'schedweek');
        return [
            'freq' => in_array($freq, self::FREQS, true) ? $freq : 'daily',
            'days' => $days ?: [0],
            'week' => $week >= 1 && $week <= 5 ? $week : 1,
            'hour' => $hour === false ? 3 : max(0, min(23, (int) $hour)),
            'minute' => max(0, min(59, (int) $minute)),
        ];
    }

    /**
     * Whether a day matches a schedule.
     *
     * @param array $cfg
     * @param \DateTimeImmutable $day
     * @return bool
     */
    protected static function matches(array $cfg, \DateTimeImmutable $day): bool {
        $dow = (int) $day->format('w');
        switch ($cfg['freq']) {
            case 'weekdays':
                return $dow >= 1 && $dow <= 5;
            case 'weekly':
                return in_array($dow, $cfg['days'], true);
            case 'monthly':
                if ($dow !== $cfg['days'][0]) {
                    return false;
                }
                $dom = (int) $day->format('j');
                if ($cfg['week'] === 5) {
                    // Last such weekday: the same weekday a week later is in the next month.
                    return (int) $day->modify('+7 days')->format('n') !== (int) $day->format('n');
                }
                return (int) ceil($dom / 7) === $cfg['week'];
            default:
                return true;
        }
    }

    /**
     * Slot of a day (in the site time zone).
     *
     * @param array $cfg
     * @param \DateTimeImmutable $day
     * @return int timestamp
     */
    protected static function slot_of(array $cfg, \DateTimeImmutable $day): int {
        return $day->setTime($cfg['hour'], $cfg['minute'])->getTimestamp();
    }

    /**
     * Latest slot at or before a time.
     *
     * @param array $cfg
     * @param int $now
     * @return int|null
     */
    public static function last_slot(array $cfg, int $now): ?int {
        $day = (new \DateTimeImmutable('@' . $now))->setTimezone(\core_date::get_server_timezone_object())->setTime(0, 0);
        for ($i = 0; $i < 40; $i++) {
            if (self::matches($cfg, $day)) {
                $slot = self::slot_of($cfg, $day);
                if ($slot <= $now) {
                    return $slot;
                }
            }
            $day = $day->modify('-1 day');
        }
        return null;
    }

    /**
     * Next slot after a time.
     *
     * @param array $cfg
     * @param int $now
     * @return int|null
     */
    public static function next_slot(array $cfg, int $now): ?int {
        $day = (new \DateTimeImmutable('@' . $now))->setTimezone(\core_date::get_server_timezone_object())->setTime(0, 0);
        for ($i = 0; $i < 40; $i++) {
            if (self::matches($cfg, $day)) {
                $slot = self::slot_of($cfg, $day);
                if ($slot > $now) {
                    return $slot;
                }
            }
            $day = $day->modify('+1 day');
        }
        return null;
    }

    /**
     * The slot that is due now and has not been handled yet.
     *
     * @param string $which core|plugins
     * @param int|null $now
     * @return int|null
     */
    public static function due(string $which, ?int $now = null): ?int {
        $now = $now ?? time();
        $slot = self::last_slot(self::config($which), $now);
        if ($slot === null || $now - $slot > self::GRACE) {
            return null;
        }
        $handled = (int) get_config(self::C, 'lastslot_' . $which);
        return $slot > $handled ? $slot : null;
    }

    /**
     * Remember a slot as handled.
     *
     * @param string $which
     * @param int $slot
     * @return void
     */
    public static function mark(string $which, int $slot): void {
        set_config('lastslot_' . $which, $slot, self::C);
    }

    /**
     * Next automatic run.
     *
     * @param string $which core|plugins
     * @return int|null timestamp, null if updates are not automatic
     */
    public static function next_run(string $which = 'core'): ?int {
        if (!self::uses_task()) {
            return null;
        }
        $now = time();
        // A slot that is due but not handled yet runs with the next cron run.
        return self::due($which, $now) ? $now : self::next_slot(self::config($which), $now);
    }

    /**
     * Human-readable description of a schedule, e.g. "Every Sunday at 01:00 (Europe/Berlin)".
     *
     * @param string $which
     * @return string
     */
    public static function describe(string $which = 'core'): string {
        $cfg = self::config($which);
        $time = sprintf('%02d:%02d', $cfg['hour'], $cfg['minute']);
        $names = [];
        foreach ($cfg['days'] as $d) {
            $names[] = self::weekday_name($d);
        }
        $a = (object) ['time' => $time, 'days' => implode(', ', $names), 'week' => get_string('week_' . $cfg['week'], self::C),
            'tz' => \core_date::get_server_timezone()];
        return get_string('sched_desc_' . $cfg['freq'], self::C, $a);
    }

    /**
     * Localised weekday name.
     *
     * @param int $day 0 = Sunday
     * @return string
     */
    public static function weekday_name(int $day): string {
        $keys = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        return get_string($keys[$day], 'calendar');
    }

    /**
     * After the schedule was changed: slots in the past are not caught up (otherwise an update
     * would start right after saving a time that has just passed).
     *
     * @return void
     */
    public static function changed(): void {
        $now = time();
        foreach (['core', 'plugins', 'backup'] as $which) {
            $slot = self::last_slot(self::config($which), $now);
            if ($slot !== null) {
                self::mark($which, max($slot, (int) get_config(self::C, 'lastslot_' . $which)));
            }
        }
        self::sync();
    }

    /**
     * Moodle's scheduled task runs every minute and is only switched off when automatic
     * updates are off or started by a system cron job.
     *
     * @return void
     */
    public static function sync(): void {
        $task = \core\task\manager::get_scheduled_task('\\local_autoupdate\\task\\scheduled_update');
        if (!$task) {
            return;
        }
        $task->set_minute('*');
        $task->set_hour('*');
        $task->set_day('*');
        $task->set_month('*');
        $task->set_day_of_week('*');
        $enabled = self::uses_task() || self::backups_enabled();
        $task->set_disabled(!$enabled);
        // The default (db/tasks.php) is "disabled"; an enabled task is marked as customised so that
        // Moodle keeps it enabled when it resets the plugin's tasks during an upgrade.
        $task->set_customised($enabled);
        \core\task\manager::configure_scheduled_task($task);
    }

    /**
     * Last start of Moodle's cron, or 0.
     *
     * @return int
     */
    public static function last_cron(): int {
        return (int) get_config('tool_task', 'lastcronstart');
    }
}
