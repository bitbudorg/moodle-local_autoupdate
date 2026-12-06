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
 * Internal step of the runner: install the available plugin updates from the Moodle
 * plugins directory, one plugin at a time (same mechanism as "Install all available updates"
 * in Site administration > Plugins > Plugins overview).
 *
 * Options: --job=<id> (record for the report), --reinstall=a,b (plugins taken out of the code
 * base for a core update: install the version for the new Moodle version), --skip=a,b (do not
 * update these), --onlyreinstall (plugin updates are off).
 *
 * A plugin that cannot be downloaded or validated is skipped; exit code 0 unless Moodle fails.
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

[$options] = cli_get_params(['job' => '', 'reinstall' => '', 'skip' => '', 'onlyreinstall' => false]);

\core\session\manager::set_user(get_admin());

if (!empty($CFG->disableupdateautodeploy)) {
    cli_writeln('Plugin installation is disabled ($CFG->disableupdateautodeploy) - plugin updates skipped.');
    exit(0);
}

$list = fn(string $value) => array_values(array_filter(array_map('trim', explode(',', $value))));
$reinstall = $list((string) $options['reinstall']);
$skip = $list((string) $options['skip']);

$pluginman = core_plugin_manager::instance();
$installs = [];

// Plugins that were taken out of the code base for the core update: install the version for the new branch.
foreach ($reinstall as $component) {
    try {
        $info = \core\update\api::client()->find_plugin($component, ANY_VERSION, $CFG->branch);
    } catch (\Throwable $e) {
        $info = null;
    }
    if ($info && !empty($info->version->downloadurl)) {
        $installs[$component] = $info;
        cli_writeln(sprintf('  %s: reinstall %s (%s)', $component, $info->version->release ?? '', $info->version->version ?? ''));
    } else {
        cli_writeln('  ' . $component . ': no version for this Moodle version found - the plugin stays disabled');
    }
}

if (!$options['onlyreinstall']) {
    $checker = \core\update\checker::instance();
    try {
        $checker->fetch();
    } catch (\Throwable $e) {
        // Without update information the core update still counts; plugin updates are skipped.
        cli_writeln('Update check failed, plugin updates skipped: ' . $e->getMessage());
    }
    $failedupdates = (array) json_decode((string) get_config('local_autoupdate', 'failedupdates'), true);
    foreach ($pluginman->available_updates() as $component => $info) {
        if (isset($failedupdates[$component]) && (int) $failedupdates[$component] >= (int) ($info->version->version ?? 0)) {
            cli_writeln('  ' . $component . ': version ' . ($info->version->release ?? '') . ' skipped (it failed before)');
            continue;
        }
        if (in_array($component, $skip, true)) {
            cli_writeln('  ' . $component . ': update skipped (it failed in an earlier attempt)');
            continue;
        }
        $installs[$component] = $info;
    }
}

if (!$installs) {
    cli_writeln('No plugin updates available.');
    exit(0);
}

// One plugin at a time: a package that cannot be downloaded or validated is skipped,
// the other plugins are updated nevertheless.
$record = [];
$failed = [];
foreach ($installs as $component => $info) {
    $current = $pluginman->get_plugin_info($component);
    $from = $current ? $current->versiondisk : null;
    $to = $info->version ?? null;
    cli_writeln(sprintf('  %s %s -> %s (%s)', $component, $from ?? '-', $to->release ?? '', $to->version ?? ''));
    try {
        $ok = $pluginman->install_plugins([$info], true, true);
    } catch (\Throwable $e) {
        cli_writeln('    ' . $e->getMessage());
        $ok = false;
    }
    core_plugin_manager::reset_caches();
    $pluginman = core_plugin_manager::instance();
    if ($ok) {
        $record[$component] = [
            'from' => $from,
            'to' => $info->version->version ?? null,
            'release' => $info->version->release ?? '',
            'reinstalled' => in_array($component, $reinstall, true),
        ];
    } else {
        $failed[] = $component;
        cli_writeln('    installation failed - skipped');
    }
}

// Remember what was updated for the e-mail report.
if (preg_match('/^[0-9A-Za-z_-]+$/', (string) $options['job'])) {
    $file = \local_autoupdate\local\environment::workdir() . '/jobs/' . $options['job'] . '.plugins.json';
    file_put_contents($file, json_encode($record, JSON_PRETTY_PRINT));
}
cli_writeln('Plugin code updated: ' . count($record) . ($failed ? ', skipped: ' . implode(', ', $failed) : ''));
exit(0);
