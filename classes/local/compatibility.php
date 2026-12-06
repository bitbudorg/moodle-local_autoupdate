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
 * Compatibility check of the additional plugins before a core update to another branch.
 *
 * For every installed additional plugin the declarations in its version.php
 * ($plugin->supported, $plugin->incompatible) and the Moodle Marketplace (plugin
 * versions released for the target branch) are evaluated:
 *
 * - ok: the plugin declares support for the target branch, or the Marketplace lists
 *   the installed version for it.
 * - update: a newer version for the target branch exists and is installed together
 *   with the core update.
 * - unknown: no information either way; the plugin may work.
 * - incompatible: the plugin declares itself incompatible or supports only older
 *   branches, and no suitable version is available.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class compatibility {
    /** @var string Plugin supports the target branch. */
    public const OK = 'ok';

    /** @var string A newer plugin version supports the target branch. */
    public const UPDATE = 'update';

    /** @var string Nothing is known about the target branch. */
    public const UNKNOWN = 'unknown';

    /** @var string Plugin does not support the target branch. */
    public const INCOMPATIBLE = 'incompatible';

    /** @var int Lifetime of cached results in seconds (12 hours). */
    public const CACHE_TTL = 43200;

    /** @var string Do not update to a branch with incompatible plugins (minor updates continue). */
    public const MODE_BLOCK = 'block';

    /** @var string Update and remove incompatible plugins from the code (default). */
    public const MODE_DISABLE = 'disable';

    /** @var string Update with all plugins; a failure is rolled back automatically. */
    public const MODE_TRY = 'try';

    /**
     * Configured handling of incompatible plugins.
     *
     * @return string block|disable|try
     */
    public static function mode(): string {
        $mode = (string) get_config('local_autoupdate', 'compatmode');
        // Older setting value "warn" behaved like "try".
        if ($mode === 'warn') {
            return self::MODE_TRY;
        }
        return in_array($mode, [self::MODE_BLOCK, self::MODE_DISABLE, self::MODE_TRY], true) ? $mode : self::MODE_DISABLE;
    }

    /**
     * Whether an update to another branch is postponed when plugins are incompatible.
     *
     * @return bool
     */
    public static function blocks(): bool {
        return self::mode() === self::MODE_BLOCK;
    }

    /**
     * "5.3" for 503.
     *
     * @param int $branch
     * @return string
     */
    public static function branch_label(int $branch): string {
        return sprintf('%d.%d', intdiv($branch, 100), $branch % 100);
    }

    /**
     * Check all additional plugins against a target branch.
     *
     * Results are cached for CACHE_TTL unless $refresh is set or the installed
     * plugins or the plugin update setting changed.
     *
     * @param int $target target branch, e.g. 503
     * @param bool $refresh ignore the cache and query the Moodle Marketplace again
     * @param bool $remote whether the Marketplace may be queried (false: cached result or null)
     * @return array|null ['target', 'time', 'items', 'counts', 'overall' => ok|warning|error]
     */
    public static function check(int $target, bool $refresh = false, bool $remote = true): ?array {
        $plugins = self::additional_plugins();
        $pluginsenabled = updater::plugins_enabled();
        $fingerprint = md5(json_encode([$target, $pluginsenabled, array_map(fn($p) => $p->versiondisk, $plugins)]));

        $cached = json_decode((string) get_config('local_autoupdate', 'compatcache'), true);
        if (
            !$refresh && is_array($cached) && ($cached['fingerprint'] ?? '') === $fingerprint
            && ($cached['time'] ?? 0) > time() - self::CACHE_TTL
        ) {
            return $cached;
        }
        if (!$remote) {
            return null;
        }

        $items = [];
        foreach ($plugins as $plugin) {
            $items[] = self::evaluate($plugin, $target, $pluginsenabled);
        }
        $counts = [self::OK => 0, self::UPDATE => 0, self::UNKNOWN => 0, self::INCOMPATIBLE => 0];
        foreach ($items as $item) {
            $counts[$item['status']]++;
        }
        if ($counts[self::INCOMPATIBLE]) {
            $overall = requirements::ERROR;
        } else if ($counts[self::UNKNOWN] || $counts[self::UPDATE]) {
            $overall = requirements::WARNING;
        } else {
            $overall = requirements::OK;
        }

        $result = [
            'target' => $target,
            'time' => time(),
            'fingerprint' => $fingerprint,
            'items' => $items,
            'counts' => $counts,
            'overall' => $overall,
        ];
        set_config('compatcache', json_encode($result), 'local_autoupdate');
        return $result;
    }

    /**
     * Short summary text of a check result.
     *
     * @param array $result result of check()
     * @return string
     */
    public static function summary(array $result): string {
        return get_string('compat_summary', 'local_autoupdate', (object) $result['counts']);
    }

    /**
     * Installed plugins that are not part of the Moodle core distribution.
     *
     * @return \core\plugininfo\base[]
     */
    protected static function additional_plugins(): array {
        $result = [];
        foreach (\core_plugin_manager::instance()->get_plugins() as $list) {
            foreach ($list as $plugin) {
                if ($plugin->versiondb !== null && $plugin->versiondisk !== null && !$plugin->is_standard()) {
                    $result[$plugin->component] = $plugin;
                }
            }
        }
        ksort($result);
        return $result;
    }

    /**
     * Evaluate one plugin.
     *
     * @param \core\plugininfo\base $plugin
     * @param int $target
     * @param bool $pluginsenabled whether plugin updates are installed during the update
     * @return array ['component', 'name', 'installed', 'status', 'reason', 'newrelease']
     */
    protected static function evaluate(\core\plugininfo\base $plugin, int $target, bool $pluginsenabled): array {
        $c = 'local_autoupdate';
        $label = self::branch_label($target);
        $item = [
            'component' => $plugin->component,
            'name' => (string) $plugin->displayname,
            'installed' => trim((string) ($plugin->release ?? '')) !== '' ? (string) $plugin->release
                : (string) $plugin->versiondisk,
            'status' => self::UNKNOWN,
            'reason' => '',
            'newrelease' => null,
        ];

        $incompatible = !$plugin->is_core_compatible_satisfied($target);
        $supported = is_array($plugin->pluginsupported) ? $plugin->pluginsupported : null;
        if (!$incompatible && $supported && $target >= $supported[0] && $target <= $supported[1]) {
            $item['status'] = self::OK;
            $item['reason'] = get_string('compat_reason_supported', $c, $label);
            return $item;
        }

        $remote = self::remote($plugin->component, $target);
        if ($remote['version'] !== null && $remote['version'] > (int) $plugin->versiondisk) {
            $item['newrelease'] = $remote['release'];
            if ($pluginsenabled) {
                $item['status'] = self::UPDATE;
                $item['reason'] = get_string('compat_reason_update', $c, $remote['release']);
            } else {
                $item['status'] = self::INCOMPATIBLE;
                $item['reason'] = get_string('compat_reason_update_noplugins', $c, $remote['release']);
            }
        } else if ($incompatible) {
            $item['status'] = self::INCOMPATIBLE;
            $since = self::branch_label((int) $plugin->pluginincompatible);
            $item['reason'] = get_string('compat_reason_incompatible', $c, $since);
        } else if ($supported && $target > $supported[1]) {
            $item['status'] = self::INCOMPATIBLE;
            $item['reason'] = get_string('compat_reason_notsupported', $c, self::branch_label((int) $supported[1]));
        } else if ($remote['version'] !== null) {
            $item['status'] = self::OK;
            $item['reason'] = get_string('compat_reason_marketplace', $c, $label);
        } else {
            $item['reason'] = get_string($remote['error'] ? 'compat_reason_lookupfailed' : 'compat_reason_undeclared', $c);
        }
        return $item;
    }

    /**
     * Newest Marketplace version of a plugin for a branch.
     *
     * @param string $component
     * @param int $branch
     * @return array ['version' => ?int, 'release' => ?string, 'error' => bool]
     */
    protected static function remote(string $component, int $branch): array {
        $result = ['version' => null, 'release' => null, 'error' => false];
        try {
            $info = \core\update\api::client()->find_plugin($component, ANY_VERSION, $branch);
            if ($info && !empty($info->version) && !empty($info->version->version)) {
                $result['version'] = (int) $info->version->version;
                $result['release'] = (string) ($info->version->release ?? $info->version->version);
            }
        } catch (\Throwable $e) {
            $result['error'] = true;
        }
        return $result;
    }

    /**
     * Plugins to take out of the code base before the core update, from a check result.
     *
     * - reinstall: a version for the target branch exists; it is installed after the core upgrade.
     * - disable: incompatible and mode "disable"; the code is moved out of the code base (data stays).
     * - restore: depends on a plugin that is taken out; put back after the plugin step.
     * Plugins that depend on a disabled plugin are disabled, too.
     *
     * @param array $compat result of check()
     * @param string $mode block|disable|try
     * @return array component => action
     */
    public static function setaside(array $compat, string $mode): array {
        $result = [];
        foreach ($compat['items'] as $item) {
            if ($item['component'] === 'local_autoupdate') {
                continue;
            }
            if ($item['status'] === self::UPDATE) {
                $result[$item['component']] = 'reinstall';
            } else if ($item['status'] === self::INCOMPATIBLE && $mode === self::MODE_DISABLE) {
                $result[$item['component']] = 'disable';
            }
        }
        // Dependants: a missing dependency would stop upgrade.php.
        $plugins = self::additional_plugins();
        do {
            $changed = false;
            foreach ($plugins as $component => $plugin) {
                if ($component === 'local_autoupdate') {
                    continue;
                }
                foreach (array_keys((array) $plugin->dependencies) as $dependency) {
                    if (!isset($result[$dependency])) {
                        continue;
                    }
                    $action = $result[$dependency] === 'disable' ? 'disable' : 'restore';
                    $current = $result[$component] ?? null;
                    if ($current === null || ($action === 'disable' && $current !== 'disable')) {
                        $result[$component] = $action;
                        $changed = true;
                    }
                }
            }
        } while ($changed);
        ksort($result);
        return $result;
    }
}
