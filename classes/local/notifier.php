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
 * E-mail notification about the result of an update or rollback.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notifier {
    /** @var int Number of log lines included in the e-mail. */
    public const LOG_LINES = 40;

    /**
     * Configured recipients (empty if notifications are disabled).
     *
     * @return string[]
     */
    public static function recipients(): array {
        if (!get_config('local_autoupdate', 'notifyenabled')) {
            return [];
        }
        $addresses = self::parse_addresses((string) get_config('local_autoupdate', 'notifyemails'));
        if (!$addresses) {
            // No address configured (e.g. the plugin was installed together with Moodle, before the
            // admin account existed): notify the primary administrator.
            $admin = get_admin();
            if ($admin && validate_email($admin->email)) {
                $addresses = [$admin->email];
            }
        }
        // Basic edition: only the first address is notified.
        return license::is_pro() ? $addresses : array_slice($addresses, 0, 1);
    }

    /**
     * Moodle's outgoing mail settings for the runner, which has to send mail without Moodle
     * when a rollback failed.
     *
     * @return array
     */
    public static function smtp_settings(): array {
        global $CFG, $SITE;
        return [
            'hosts' => (string) ($CFG->smtphosts ?? ''),
            'secure' => (string) ($CFG->smtpsecure ?? ''),
            'authtype' => (string) ($CFG->smtpauthtype ?? 'LOGIN'),
            'user' => (string) ($CFG->smtpuser ?? ''),
            'pass' => (string) ($CFG->smtppass ?? ''),
            'from' => \core_user::get_noreply_user()->email,
            'sitename' => format_string($SITE->fullname),
        ];
    }

    /**
     * Split a list of e-mail addresses (comma, semicolon, space or newline separated).
     *
     * @param string $list
     * @return string[] valid addresses
     */
    public static function parse_addresses(string $list): array {
        $result = [];
        foreach (preg_split('/[\s,;]+/', $list) as $address) {
            $address = trim($address);
            if ($address !== '' && validate_email($address)) {
                $result[strtolower($address)] = $address;
            }
        }
        return array_values($result);
    }

    /**
     * Send the report of a finished job.
     *
     * @param array $status job status
     * @param string[] $deletedbackups backups removed by the retention rules
     * @return int number of e-mails sent
     */
    public static function send(array $status, array $deletedbackups = []): int {
        global $CFG;
        $recipients = self::recipients();
        if (!$recipients) {
            return 0;
        }

        // Use the site language, not the language of whoever triggered the run.
        $previous = force_current_language($CFG->lang);
        [$subject, $text, $html] = self::compose($status, $deletedbackups);
        force_current_language($previous);

        $from = \core_user::get_noreply_user();
        $sent = 0;
        foreach ($recipients as $address) {
            if (email_to_user(self::dummy_user($address), $from, $subject, $text, $html)) {
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * Inform once per target release that a major update was postponed by the compatibility check.
     *
     * @param array $compat result of compatibility::check() with 'release'
     * @return int number of e-mails sent
     */
    public static function send_compat_blocked(array $compat): int {
        global $CFG, $SITE;
        $c = 'local_autoupdate';
        $recipients = self::recipients();
        if (!$recipients || get_config($c, 'compatnotified') === $compat['release']) {
            return 0;
        }

        $previous = force_current_language($CFG->lang);
        $a = (object) ['site' => format_string($SITE->fullname), 'release' => $compat['release']];
        $subject = get_string('compat_mail_subject', $c, $a);
        $intro = get_string('compat_mail_intro', $c, $a);
        $text = $intro . "\n\n";
        $html = '<p>' . s($intro) . '</p><table cellpadding="4" style="border-collapse:collapse">';
        foreach ($compat['items'] as $item) {
            if ($item['status'] === compatibility::OK) {
                continue;
            }
            $state = get_string('compat_status_' . $item['status'], $c);
            $text .= sprintf("%s (%s): %s - %s\n", $item['name'], $item['component'], $state, $item['reason']);
            $html .= '<tr><td>' . s($item['name']) . ' <small>(' . s($item['component']) . ')</small></td><td><strong>'
                . s($state) . '</strong></td><td>' . s($item['reason']) . '</td></tr>';
        }
        $url = (new \moodle_url('/local/autoupdate/index.php'))->out(false);
        $text .= "\n" . get_string('mail_details', $c) . ': ' . $url . "\n";
        $html .= '</table><p>' . s(get_string('mail_details', $c)) . ': <a href="' . s($url) . '">' . s($url) . '</a></p>';
        force_current_language($previous);

        $from = \core_user::get_noreply_user();
        $sent = 0;
        foreach ($recipients as $address) {
            if (email_to_user(self::dummy_user($address), $from, $subject, $text, $html)) {
                $sent++;
            }
        }
        set_config('compatnotified', $compat['release'], $c);
        return $sent;
    }

    /**
     * Subject, plain text and HTML body.
     *
     * @param array $status
     * @param string[] $deletedbackups
     * @return string[]
     */
    public static function compose(array $status, array $deletedbackups = []): array {
        global $CFG, $SITE;
        $c = 'local_autoupdate';
        $state = $status['state'] ?? 'failed';
        $success = $state === 'success';
        $started = (int) ($status['started'] ?? $status['created'] ?? time());
        $finished = (int) ($status['finished'] ?? time());

        $a = (object) [
            'site' => format_string($SITE->fullname),
            'type' => get_string('jobtype_' . ($status['type'] ?? 'update'), $c),
            'result' => get_string($success ? 'result_success' : 'result_failed', $c),
        ];
        $subject = get_string('mail_subject', $c, $a);

        $rows = [
            get_string('mail_site', $c) => format_string($SITE->fullname) . ' (' . $CFG->wwwroot . ')',
            get_string('mail_result', $c) => get_string('state_' . $state, $c),
            get_string('jobtype', $c) => $a->type,
            get_string('trigger', $c) => get_string('trigger_' . ($status['trigger'] ?? 'manual'), $c),
            get_string('mail_job', $c) => $status['id'] ?? '',
            get_string('mail_time', $c) => userdate($started) . ' – ' . userdate($finished)
                . ' (' . format_time(max(0, $finished - $started)) . ')',
            get_string('mail_before', $c) => $status['from'] ?? '',
            get_string('mail_after', $c) => $status['newrelease'] ?? $CFG->release,
        ];
        if (!empty($status['to'])) {
            $rows[get_string('mail_target', $c)] = $status['to'];
        }
        $plugins = self::plugin_updates($status['id'] ?? '');
        if ($plugins) {
            $rows[get_string('mail_plugins', $c)] = implode("\n", $plugins);
        }
        if (!empty($status['disabledplugins'])) {
            $lines = [];
            foreach ($status['disabledplugins'] as $component => $dir) {
                $lines[] = $component . ' (' . $dir . ')';
            }
            $rows[get_string('mail_disabledplugins', $c)] = implode("\n", $lines);
        }
        if (!empty($status['attempt'])) {
            $rows[get_string('mail_attempts', $c)] = (string) $status['attempt'];
        }
        if (!empty($status['backupid'])) {
            $rows[get_string('mail_backup', $c)] = $status['backupid'] . ' (' . environment::backupdir() . ')';
        }
        if ($deletedbackups) {
            $rows[get_string('mail_deleted', $c)] = implode(', ', $deletedbackups);
        }
        if (!empty($status['note'])) {
            $rows[get_string('mail_note', $c)] = $status['note'];
        }
        if (!empty($status['message']) && !$success) {
            $rows[get_string('mail_error', $c)] = $status['message'];
        }
        $url = (new \moodle_url('/local/autoupdate/progress.php', ['job' => $status['id'] ?? '']))->out(false);
        $rows[get_string('mail_details', $c)] = $url;

        $text = '';
        $html = '<table cellpadding="4" style="border-collapse:collapse">';
        foreach ($rows as $label => $value) {
            $text .= $label . ': ' . str_replace("\n", "\n    ", $value) . "\n";
            $html .= '<tr><th align="left" valign="top">' . s($label) . '</th><td>' . nl2br(s($value)) . '</td></tr>';
        }
        $html .= '</table>';

        if (!$success) {
            $log = updater::log_tail($status['id'] ?? '', self::LOG_LINES);
            if ($log !== '') {
                $text .= "\n" . get_string('mail_log', $c) . ":\n" . $log . "\n";
                $html .= '<h4>' . s(get_string('mail_log', $c)) . '</h4><pre style="font-size:11px">' . s($log) . '</pre>';
            }
            if ($state === 'rollbackfailed') {
                $text = get_string('mail_rollbackfailed', $c) . "\n\n" . $text;
                $html = '<p><strong>' . s(get_string('mail_rollbackfailed', $c)) . '</strong></p>' . $html;
            }
        }
        return [$subject, $text, $html];
    }

    /**
     * Plugin updates recorded by cli/update_plugins.php for a job.
     *
     * @param string $jobid
     * @return string[]
     */
    protected static function plugin_updates(string $jobid): array {
        if (!preg_match('/^[0-9A-Za-z_-]+$/', $jobid)) {
            return [];
        }
        $file = environment::workdir() . '/jobs/' . $jobid . '.plugins.json';
        $list = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        $result = [];
        foreach ((array) $list as $component => $p) {
            $result[] = $component . ': ' . ($p['from'] ?? '?') . ' → ' . ($p['release'] ?? '') . ' (' . ($p['to'] ?? '') . ')'
                . (!empty($p['reinstalled']) ? ' – ' . get_string('mail_reinstalled', 'local_autoupdate') : '');
        }
        return $result;
    }

    /**
     * Recipient object for email_to_user().
     *
     * @param string $address
     * @return \stdClass
     */
    protected static function dummy_user(string $address): \stdClass {
        $user = clone(\core_user::get_noreply_user());
        $user->email = $address;
        $user->firstname = '';
        $user->lastname = '';
        $user->mailformat = 1; // HTML e-mail.
        $user->emailstop = 0;
        $user->deleted = 0;
        $user->suspended = 0;
        $user->auth = 'manual';
        return $user;
    }
}
