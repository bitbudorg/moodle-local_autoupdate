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
 * Internal step of the runner: is the site usable after an update/rollback?
 *
 * Without --http: bootstrap, DB access, no pending upgrade.
 * With --http: additionally request the login page over HTTP (after maintenance mode is off).
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// Never leave root-owned files in moodledata: restart as the owner of the Moodle code.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- must run before config.php.
require(__DIR__ . '/runas.php');

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/filelib.php');

[$options] = cli_get_params(['http' => false]);

$version = $DB->get_field('config', 'value', ['name' => 'version']);
if (!$version) {
    cli_error('Database not readable', 2);
}
if (moodle_needs_upgrading()) {
    cli_error('Upgrade still pending - code and database do not match', 2);
}
$admin = get_admin();
if (!$admin) {
    cli_error('No admin user found', 2);
}
cli_writeln('OK: Moodle ' . $CFG->release . ', DB version ' . $version);

if ($options['http']) {
    $url = $CFG->wwwroot . '/login/index.php';
    $curl = new curl(['ignoresecurity' => true]);
    $curl->setopt(['CURLOPT_TIMEOUT' => 60, 'CURLOPT_CONNECTTIMEOUT' => 20]);
    $curl->get($url);
    $info = $curl->get_info();
    $code = (int) ($info['http_code'] ?? 0);
    // Only 2xx and 3xx count as a working site (403, 404 and 5xx mean the site is not usable).
    if ($curl->get_errno() || $code < 200 || $code >= 400) {
        cli_error('HTTP check failed: ' . $url . ' -> ' . ($curl->error ?: $code), 3);
    }
    cli_writeln('OK: HTTP ' . $code . ' from ' . $url);
}
exit(0);
