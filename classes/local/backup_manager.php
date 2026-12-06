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
 * Lists, deletes and prunes rollback points and backups.
 *
 * Two stores:
 * - "rollback": rollback points, made in maintenance mode before every update (database and
 *   code, moodledata if chosen) in moodledata/local_autoupdate/rollback.
 * - "backup": complete backups of the running site (Pro), scheduled or manual, in the backup
 *   directory (default moodledata/local_autoupdate/backups).
 *
 * Both are kept on disk only (manifest.json per directory) and deliberately NOT in the database:
 * a database restore would otherwise wipe the registry itself.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_manager {
    /** @var string Rollback points. */
    public const ROLLBACK = 'rollback';

    /** @var string Backups (Pro). */
    public const BACKUP = 'backup';

    /**
     * Directory of a store.
     *
     * @param string $store
     * @return string
     */
    public static function dir(string $store): string {
        return $store === self::BACKUP ? environment::backupdir() : environment::rollbackdir();
    }

    /**
     * All entries of a store, newest first.
     *
     * @param string $store rollback|backup
     * @param bool $sizes measure the sizes (walks the directories)
     * @return array[] manifest arrays (with 'id', 'path', 'size')
     */
    public static function list(string $store = self::ROLLBACK, bool $sizes = true): array {
        $result = [];
        foreach (glob(self::dir($store) . '/*/manifest.json') ?: [] as $file) {
            $m = json_decode((string) file_get_contents($file), true);
            if (!is_array($m) || empty($m['id'])) {
                continue;
            }
            $m['path'] = dirname($file);
            $m['size'] = 0;
            if ($sizes) {
                foreach (glob($m['path'] . '/*') ?: [] as $f) {
                    $m['size'] += is_file($f) ? filesize($f) : 0;
                }
            }
            $result[] = $m;
        }
        usort($result, fn($a, $b) => ($b['created'] ?? 0) <=> ($a['created'] ?? 0));
        return $result;
    }

    /**
     * One entry.
     *
     * @param string $id
     * @param string $store
     * @return array|null
     */
    public static function get(string $id, string $store = self::ROLLBACK): ?array {
        foreach (self::list($store, false) as $m) {
            if ($m['id'] === $id) {
                return $m;
            }
        }
        return null;
    }

    /**
     * Delete an entry.
     *
     * @param string $id
     * @param string $store
     * @return bool
     */
    public static function delete(string $id, string $store = self::ROLLBACK): bool {
        if (!preg_match('/^[0-9A-Za-z_-]+$/', $id)) {
            return false;
        }
        $path = self::dir($store) . '/' . $id;
        if (!is_dir($path) || !is_file($path . '/manifest.json')) {
            return false;
        }
        return remove_dir($path);
    }

    /**
     * Merge values into a manifest.
     *
     * @param string $id
     * @param array $data
     * @param string $store
     * @return void
     */
    public static function update_manifest(string $id, array $data, string $store = self::ROLLBACK): void {
        $file = self::dir($store) . '/' . $id . '/manifest.json';
        if (!is_file($file)) {
            return;
        }
        $m = json_decode((string) file_get_contents($file), true) ?: [];
        $m = array_merge($m, $data);
        file_put_contents($file, json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Rollback points after a run.
     *
     * Points of failed runs and protected points stay until they are deleted by hand: they may be
     * needed for a manual restore. The point of the latest successful update is kept for the
     * configured number of days (default 7) - problems often show up only after an update - and
     * replaced by the next one; 0 days deletes it right away.
     *
     * @param string[] $exclude ids to keep in any case (e.g. the point that was just restored)
     * @return string[] deleted ids
     */
    public static function apply_rollback_retention(array $exclude = []): array {
        $days = get_config('local_autoupdate', 'rollbackkeepdays');
        $days = $days === false ? 7 : max(0, (int) $days);
        $deleted = [];
        $newest = true;
        foreach (self::list(self::ROLLBACK, false) as $m) {
            if (
                !empty($m['protected']) || !empty($m['failedrun']) || in_array($m['id'], $exclude, true)
                    || (($m['status'] ?? '') === 'incomplete' && ($m['created'] ?? 0) > time() - DAYSECS)
            ) {
                continue;
            }
            $keep = $newest && $days > 0 && ($m['created'] ?? 0) > time() - $days * DAYSECS;
            $newest = false;
            if (!$keep && self::delete($m['id'], self::ROLLBACK)) {
                $deleted[] = $m['id'];
            }
        }
        return $deleted;
    }

    /**
     * Backups (Pro) after a backup run: the configured scheme; protected backups stay.
     *
     * @param string[] $exclude
     * @return string[] deleted ids
     */
    public static function apply_backup_retention(array $exclude = []): array {
        $candidates = array_values(array_filter(
            self::list(self::BACKUP, false),
            fn($m) => ($m['status'] ?? '') === 'complete' && empty($m['protected']) && !in_array($m['id'], $exclude, true)
        ));
        $keepids = self::select_keep($candidates, (string) get_config('local_autoupdate', 'backupscheme'), time());
        $deleted = [];
        foreach ($candidates as $m) {
            if (!in_array($m['id'], $keepids, true) && self::delete($m['id'], self::BACKUP)) {
                $deleted[] = $m['id'];
            }
        }
        return $deleted;
    }

    /**
     * Decide which backups to keep according to a scheme.
     *
     * @param array[] $backups newest first, each with 'id' and 'created'
     * @param string $scheme count|age|gfs
     * @param int $now
     * @return string[] ids to keep
     */
    public static function select_keep(array $backups, string $scheme, int $now): array {
        if (!$backups) {
            return [];
        }
        $keep = [$backups[0]['id']]; // The newest backup is always kept.

        switch ($scheme) {
            case 'age':
                $days = max(1, (int) get_config('local_autoupdate', 'backupmaxage'));
                foreach ($backups as $m) {
                    if ($m['created'] >= $now - $days * DAYSECS) {
                        $keep[] = $m['id'];
                    }
                }
                break;

            case 'gfs':
                // Grandfather-father-son: newest backup per day, ISO week and month.
                $buckets = [
                    'Y-m-d' => max(0, (int) get_config('local_autoupdate', 'gfsdaily')),
                    'o-\WW' => max(0, (int) get_config('local_autoupdate', 'gfsweekly')),
                    'Y-m'   => max(0, (int) get_config('local_autoupdate', 'gfsmonthly')),
                ];
                foreach ($buckets as $format => $limit) {
                    $seen = [];
                    foreach ($backups as $m) {
                        $key = date($format, (int) $m['created']);
                        if (isset($seen[$key])) {
                            continue;
                        }
                        if (count($seen) >= $limit) {
                            break;
                        }
                        $seen[$key] = true;
                        $keep[] = $m['id'];
                    }
                }
                break;

            case 'count':
            default:
                $n = max(1, (int) get_config('local_autoupdate', 'backupcount'));
                foreach (array_slice($backups, 0, $n) as $m) {
                    $keep[] = $m['id'];
                }
        }
        return array_values(array_unique($keep));
    }
}
