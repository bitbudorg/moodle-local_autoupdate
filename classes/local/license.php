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
 * Edition handling (Basic / Pro).
 *
 * Without a valid licence key the plugin runs as Basic edition: manual minor and
 * plugin updates with automatic rollback, one backup and one notification address.
 * The Pro edition adds automatic updates, major updates, several backups and
 * notification addresses and the compatibility check before major updates.
 *
 * A Pro licence key is an Ed25519 signed token that lists the Moodle sites (wwwroot
 * without scheme, wildcards allowed) it is valid for, so the price can depend on the
 * number of instances. Keys are created, reissued and revoked with
 * vendor-tools/license_tool.php, which is not part of the plugin package. Revoked
 * licences are listed in REVOKED and take effect with the next plugin release.
 *
 * Key format: base64url(json payload) . '.' . base64url(signature)
 * Payload: {"product":"local_autoupdate","edition":"pro","licence":"...","customer":"...",
 *           "sites":["moodle.example.org"],"issued":1796000000,"expires":0}
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class license {
    /** @var string Base64 encoded Ed25519 public key of the vendor (set by license_tool.php init). */
    public const PUBLIC_KEY = '7is+T2GCYtEUPsQgiOgFDWGcdO5dZRe0Tx5mKWImeAc=';

    /** @var string Basic edition. */
    public const BASIC = 'basic';

    /** @var string Pro edition. */
    public const PRO = 'pro';

    /**
     * @var array Revoked licences: licence id => 0 (all keys of the licence) or a Unix time
     *            (keys issued before that time). Maintained with license_tool.php revoke.
     */
    public const REVOKED = [];

    /** @var array|null Cached result of info(). */
    protected static $info = null;

    /**
     * Identifier of this Moodle instance as used in licence keys: host and path of wwwroot.
     *
     * @return string e.g. "moodle.example.org" or "example.org/moodle"
     */
    public static function site(): string {
        global $CFG;
        $url = preg_replace('~^[a-z]+://~i', '', (string) $CFG->wwwroot);
        return strtolower(rtrim($url, '/'));
    }

    /**
     * Licence state.
     *
     * @param string|null $key key to check instead of the configured one
     * @return array ['edition' => basic|pro, 'reason' => string, 'payload' => array|null]
     */
    public static function info(?string $key = null): array {
        if ($key === null && self::$info !== null) {
            return self::$info;
        }
        $configured = $key === null;
        $key = trim($key ?? (string) get_config('local_autoupdate', 'licensekey'));
        $result = self::verify($key);
        if ($configured) {
            self::$info = $result;
        }
        return $result;
    }

    /**
     * Whether the Pro edition is active.
     *
     * @return bool
     */
    public static function is_pro(): bool {
        return self::info()['edition'] === self::PRO;
    }

    /**
     * Pro features that are configured but not available in the active edition.
     *
     * @return string[] string identifiers of the explanations (pro_major, pro_recipients)
     */
    public static function restricted_settings(): array {
        if (self::is_pro()) {
            return [];
        }
        $result = [];
        if (get_config('local_autoupdate', 'upgradetype') === 'major') {
            $result[] = 'pro_major';
        }
        if (
            get_config('local_autoupdate', 'notifyenabled')
                && count(notifier::parse_addresses((string) get_config('local_autoupdate', 'notifyemails'))) > 1
        ) {
            $result[] = 'pro_recipients';
        }
        return $result;
    }

    /**
     * Maximum number of backups that may be kept (0 = unlimited).
     *
     * @return int
     */
    public static function max_backups(): int {
        return self::is_pro() ? 0 : 1;
    }

    /**
     * Forget the cached licence state (after the key was changed).
     *
     * @return void
     */
    public static function reset(): void {
        self::$info = null;
    }

    /**
     * Verify a key.
     *
     * @param string $key
     * @return array
     */
    protected static function verify(string $key): array {
        $basic = fn(string $reason, ?array $payload = null) =>
            ['edition' => self::BASIC, 'reason' => $reason, 'payload' => $payload];

        if ($key === '') {
            return $basic('nokey');
        }
        if (self::PUBLIC_KEY === '' || !function_exists('sodium_crypto_sign_verify_detached')) {
            return $basic('unverifiable');
        }
        $parts = explode('.', $key);
        if (count($parts) !== 2) {
            return $basic('invalid');
        }
        $payloadraw = self::b64decode($parts[0]);
        $signature = self::b64decode($parts[1]);
        $publickey = base64_decode(self::PUBLIC_KEY, true);
        if (
            $payloadraw === null || $signature === null || $publickey === false
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen($publickey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
        ) {
            return $basic('invalid');
        }
        if (!sodium_crypto_sign_verify_detached($signature, $parts[0], $publickey)) {
            return $basic('invalid');
        }
        $payload = json_decode($payloadraw, true);
        if (
            !is_array($payload) || ($payload['product'] ?? '') !== 'local_autoupdate'
            || ($payload['edition'] ?? '') !== self::PRO
        ) {
            return $basic('invalid');
        }
        $licence = (string) ($payload['licence'] ?? '');
        if (array_key_exists($licence, self::REVOKED)) {
            $before = (int) self::REVOKED[$licence];
            if ($before === 0 || (int) ($payload['issued'] ?? 0) < $before) {
                return $basic('revoked', $payload);
            }
        }
        if (!empty($payload['expires']) && (int) $payload['expires'] < time()) {
            return $basic('expired', $payload);
        }
        if (!self::site_matches(self::site(), (array) ($payload['sites'] ?? []))) {
            return $basic('wrongsite', $payload);
        }
        return ['edition' => self::PRO, 'reason' => 'valid', 'payload' => $payload];
    }

    /**
     * Whether a site matches one of the site patterns of a key.
     *
     * Patterns are compared case-insensitively and may contain the wildcards * and ?
     * (e.g. "*.example.org" or "*" for a time-limited review key).
     *
     * @param string $site
     * @param string[] $patterns
     * @return bool
     */
    public static function site_matches(string $site, array $patterns): bool {
        foreach ($patterns as $pattern) {
            $pattern = strtolower(rtrim((string) $pattern, '/'));
            if ($pattern === $site || (strpbrk($pattern, '*?') !== false && fnmatch($pattern, $site, FNM_CASEFOLD))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Called when the licence key setting changes: forget the cached state and
     * enable or disable the scheduled task accordingly.
     *
     * @return void
     */
    public static function changed(): void {
        self::reset();
        schedule::sync();
    }

    /**
     * Base64url decoding.
     *
     * @param string $data
     * @return string|null
     */
    protected static function b64decode(string $data): ?string {
        $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
        return $decoded === false ? null : $decoded;
    }
}
