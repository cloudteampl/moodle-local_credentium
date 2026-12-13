<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Resolves the Credentium API credentials the claim feature should use.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium\local;

/**
 * Single source of truth for the API endpoint and key used by the claim feature.
 *
 * The claim feature never stores separate credentials: it reuses the ones this
 * plugin already holds for issuing. Duplicating them would mean two places to
 * rotate a secret and two ways to get it wrong.
 *
 * Two shapes of configuration are supported:
 *  - global credentials in the plugin config;
 *  - per-category credentials (category mode), resolved from the issuance the
 *    credential came from and decrypted by the category resolver.
 *
 * The stored URL targets the legacy issue surface (`{apiurl}/credential/issue`),
 * so it usually ends in `/api`; the claim feature calls the v2 surface
 * (`{base}/api/credential-issue-requests/...`), so the URL is normalised here.
 */
class claim_config {
    /** @var array Per-request cache of resolved credentials, keyed by course id. */
    protected static $coursecache = [];

    /** @var array Per-request cache of resolved credentials, keyed by category id. */
    private static $categorycache = [];

    /** @var bool|null Whether any category has a configuration, null when not looked up yet. */
    private static $hascategories = null;

    /**
     * Whether usable credentials (endpoint and key) can be resolved globally.
     *
     * @return bool
     */
    public static function is_configured(): bool {
        return self::global_credentials() !== null;
    }

    /**
     * Whether it is worth attempting API calls at all.
     *
     * True when global credentials exist, or when category mode is on and the
     * plugin may therefore hold per-category credentials we can only resolve
     * per course.
     *
     * @return bool
     */
    public static function is_usable(): bool {
        if (self::is_configured()) {
            return true;
        }
        return !empty(get_config('local_credentium', 'categorymode'));
    }

    /**
     * Site-wide credentials taken from the plugin's global settings.
     *
     * @return \stdClass|null {apiurl, apikey}, or null when either is missing.
     */
    public static function global_credentials(): ?\stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/local/credentium/lib.php');
        return self::build(
            (string) get_config('local_credentium', 'apiurl'),
            // The stored global key is encrypted at rest; the accessor decrypts it.
            local_credentium_get_global_apikey()
        );
    }

    /**
     * Credentials with which a tracked credential was requested.
     *
     * Only the organisation that issued a credential can answer for it, so these stay the
     * same when the course moves to another category, is deleted, or gets a category with
     * credentials of its own later on.
     *
     * @param \stdClass $row Tracking row (issuanceid, courseid).
     * @return \stdClass|null {apiurl, apikey}, or null when nothing is configured.
     */
    public static function for_row(\stdClass $row): ?\stdClass {
        global $DB;
        $courseid = empty($row->courseid) ? null : (int) $row->courseid;
        self::$hascategories ??= $DB->record_exists('local_credentium_category_config', []);
        if (!self::$hascategories || empty($row->issuanceid)) {
            return self::for_course($courseid);
        }

        $categoryid = $DB->get_field('local_credentium_issuances', 'categoryid', ['id' => $row->issuanceid]);
        if ($categoryid === false) {
            return self::for_course($courseid);
        }
        return self::for_category((int) $categoryid) ?? self::for_course($courseid);
    }

    /**
     * Credentials of one category, whether or not it is switched on.
     *
     * @param int $categoryid Category id, 0 for the global credentials.
     * @return \stdClass|null {apiurl, apikey}, or null when they are gone.
     */
    private static function for_category(int $categoryid): ?\stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/local/credentium/lib.php');
        if (!array_key_exists($categoryid, self::$categorycache)) {
            $config = $categoryid ? local_credentium_get_category_config($categoryid) : null;
            $own = $config ? self::build((string) $config->apiurl, (string) $config->apikey) : null;
            // A category without its own uses the global ones; a deleted one leaves no trace.
            self::$categorycache[$categoryid] = $own ?? ($config === false ? null : self::global_credentials());
        }
        return self::$categorycache[$categoryid];
    }

    /**
     * Credentials that apply to credentials issued for a given course.
     *
     * Falls back to the global credentials whenever the course is unknown or no
     * category-specific configuration can be resolved.
     *
     * @param int|null $courseid Course the credential was issued for.
     * @return \stdClass|null {apiurl, apikey}, or null when nothing is configured.
     */
    public static function for_course(?int $courseid): ?\stdClass {
        global $CFG;
        if (empty($courseid)) {
            return self::global_credentials();
        }
        if (array_key_exists($courseid, self::$coursecache)) {
            return self::$coursecache[$courseid];
        }

        require_once($CFG->dirroot . '/local/credentium/lib.php');
        $resolved = null;
        try {
            $config = local_credentium_resolve_category_config($courseid);
            if (is_object($config)) {
                $resolved = self::build((string) ($config->apiurl ?? ''), (string) ($config->apikey ?? ''));
            }
        } catch (\Throwable $e) {
            // A deleted course (or any resolver failure) must not stop the sync:
            // fall through to the global credentials below.
            $resolved = null;
        }

        self::$coursecache[$courseid] = $resolved ?? self::global_credentials();
        return self::$coursecache[$courseid];
    }

    /**
     * Forget cached per-course resolutions (used by tests and long-running tasks).
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::$coursecache = [];
        self::$categorycache = [];
        self::$hascategories = null;
    }

    /**
     * Admin page where the shared credentials are actually edited.
     *
     * @return \moodle_url
     */
    public static function settings_url(): \moodle_url {
        return new \moodle_url('/local/credentium/admin_settings.php');
    }

    /**
     * Strip the stored URL's `/api` suffix so the claim feature's `/api/...` paths resolve.
     *
     * The issue endpoint is called as `{apiurl}/credential/issue`, so the configured
     * URL ends in `/api`. The claim feature calls
     * `{apiurl}/api/credential-issue-requests/...`. Without this normalisation the
     * shared URL would produce `/api/api/...` and every status poll would 404 —
     * silently, leaving credentials stuck in "processing".
     *
     * @param string $url Raw URL as configured.
     * @return string Base URL with no trailing slash and no trailing `/api` segment.
     */
    public static function normalize_base_url(string $url): string {
        $url = rtrim(trim($url), '/');
        if ($url === '') {
            return '';
        }
        if (preg_match('~^(.*?)/api$~i', $url, $matches)) {
            $stripped = rtrim($matches[1], '/');
            // Only accept the shorter URL if it is still a URL (guards against "https:/").
            if (filter_var($stripped, FILTER_VALIDATE_URL)) {
                return $stripped;
            }
        }
        return $url;
    }

    /**
     * Build a credentials object, or null when it would be unusable.
     *
     * @param string $apiurl Raw API URL.
     * @param string $apikey Raw API key.
     * @return \stdClass|null
     */
    protected static function build(string $apiurl, string $apikey): ?\stdClass {
        $apiurl = self::normalize_base_url($apiurl);
        $apikey = trim($apikey);
        if ($apiurl === '' || $apikey === '') {
            return null;
        }
        return (object) ['apiurl' => $apiurl, 'apikey' => $apikey];
    }
}
