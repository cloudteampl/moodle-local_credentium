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
 * Storing of the settings forms.
 *
 * @package    local_credentium
 * @copyright  2026 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium\local;

/**
 * Stores what the global, category and course settings forms submit.
 *
 * Each form hides or disables its other fields while its "enabled" box is not ticked, and the
 * browser does not send those. Switching something off therefore stores the switch and nothing
 * else: taking the missing fields for empty ones would lose API keys, templates and the
 * retention period.
 */
class settings {
    /** @var string State of a category: whatever applies to its parent applies to it. */
    public const CATEGORY_INHERITS = 'inherit';
    /** @var string State of a category: on, with settings of its own. */
    public const CATEGORY_ON = 'on';
    /** @var string State of a category: off, whatever applies to its parent. */
    public const CATEGORY_OFF = 'off';

    /**
     * Store the global settings form.
     *
     * @param \stdClass $data Submitted data.
     * @return void
     */
    public static function save_global(\stdClass $data): void {
        global $DB;
        $enabled = !empty($data->enabled);
        self::set('enabled', (int) $enabled);
        if (!$enabled) {
            return;
        }
        $apiurl = trim((string) ($data->apiurl ?? ''));
        // Write-only field: an empty submission means "keep the saved key", but only for the
        // server it was saved for. The key goes first, so the old one never meets a new address.
        if (!empty($data->apikey)) {
            local_credentium_set_global_apikey($data->apikey);
        } else if (self::key_needed_again((string) get_config('local_credentium', 'apiurl'), $apiurl)) {
            local_credentium_set_global_apikey('');
        }
        self::set('apiurl', $apiurl);
        // Categories may use the global credentials too, and keep a list of their own.
        $DB->delete_records('local_credentium_templates_cache');
        self::set('categorymode', (int) !empty($data->categorymode));
        self::set('externalidfield', person_external_id::normalise_field((string) ($data->externalidfield ?? '')));
        self::set('debuglog', (int) !empty($data->debuglog));
        self::set('dataretention', (int) ($data->dataretention ?? 0) ?: YEARSECS);

        $claimenabled = !empty($data->claimenabled);
        self::set('claimenabled', (int) $claimenabled);
        if ($claimenabled) {
            self::set('showbanner', (int) !empty($data->showbanner));
            // An empty interval means "leave the hand-edited cron schedule alone".
            if (!empty($data->syncinterval)) {
                local_credentium_apply_claim_sync_interval((int) $data->syncinterval);
            }
        }
    }

    /**
     * Store the settings form of a category.
     *
     * @param int $categoryid Category whose permissions were checked, never one named by the form.
     * @param \stdClass $data Submitted data.
     * @return void
     */
    public static function save_category(int $categoryid, \stdClass $data): void {
        global $DB;
        $state = $data->state ?? self::CATEGORY_INHERITS;
        $config = (object) [
            'categoryid' => $categoryid,
            'enabled' => (int) ($state === self::CATEGORY_ON),
            'inheritparent' => (int) ($state === self::CATEGORY_INHERITS),
        ];
        if ($config->enabled) {
            $config->paused = (int) !empty($data->paused);
            $config->ratelimit = (int) ($data->ratelimit ?? 0) ?: null;
            $config->useglobal = (int) (($data->credentialsource ?? '') !== 'custom');
            if (!$config->useglobal) {
                $config->apiurl = trim((string) ($data->apiurl ?? ''));
                // Write-only field: an empty submission means "keep the saved key", but only for
                // the server it was saved for.
                $saved = local_credentium_get_category_config($categoryid);
                if (!empty($data->apikey)) {
                    $config->apikey = $data->apikey;
                } else if (!$saved || self::key_needed_again((string) $saved->apiurl, $config->apiurl)) {
                    $config->apikey = null;
                }
            }
        }
        local_credentium_save_category_config($config);
        self::forget_unused_key($categoryid);
        // They may be those of another organisation now.
        $DB->delete_records('local_credentium_templates_cache', ['categoryid' => $categoryid]);
    }

    /**
     * State of a category, for its settings form.
     *
     * @param \stdClass|bool $config Category configuration, false when it has none.
     * @return string One of the CATEGORY_* constants.
     */
    public static function category_state($config): string {
        if (!$config || !empty($config->inheritparent)) {
            return self::CATEGORY_INHERITS;
        }
        return empty($config->enabled) ? self::CATEGORY_OFF : self::CATEGORY_ON;
    }

    /**
     * Delete the configuration, and with it the API key, of a category that is gone.
     *
     * Kept, switched off, for as long as the key is needed.
     *
     * @param int $categoryid Deleted category.
     * @return void
     */
    public static function forget_category(int $categoryid): void {
        global $DB;
        if (self::is_key_needed($categoryid)) {
            $DB->set_field('local_credentium_category_config', 'enabled', 0, ['categoryid' => $categoryid]);
        } else {
            $DB->delete_records('local_credentium_category_config', ['categoryid' => $categoryid]);
        }
    }

    /**
     * Delete the own API key of a category that uses the global credentials by now.
     *
     * Kept for as long as it is needed.
     *
     * @param int $categoryid Category.
     * @return void
     */
    public static function forget_unused_key(int $categoryid): void {
        global $DB;
        if (!self::is_key_needed($categoryid)) {
            $former = ['categoryid' => $categoryid, 'useglobal' => 1];
            $DB->set_field('local_credentium_category_config', 'apikey', null, $former);
            $DB->set_field('local_credentium_category_config', 'apiurl', null, $former);
        }
    }

    /**
     * Whether learners have credentials that were requested with a category's own key.
     *
     * Those can be claimed, and opened in the wallet, only with the same key.
     *
     * @param int $categoryid Category.
     * @return bool
     */
    private static function is_key_needed(int $categoryid): bool {
        global $DB;
        return $DB->record_exists(claimable::TABLE, ['keycategoryid' => $categoryid])
            || $DB->record_exists(claimable::TABLE, ['keycategoryid' => -$categoryid])
            || $DB->record_exists('local_credentium_issuances', ['categoryid' => $categoryid, 'keycategoryid' => null])
            || $DB->record_exists('local_credentium_issuances', ['keycategoryid' => $categoryid]);
    }

    /**
     * Store the settings form of a course.
     *
     * @param int $courseid Course whose permissions were checked, never one named by the form.
     * @param \stdClass $data Submitted data.
     * @return void
     */
    public static function save_course(int $courseid, \stdClass $data): void {
        $config = (object) [
            'courseid' => $courseid,
            'enabled' => (int) !empty($data->enabled),
            'issuancetrigger' => 'completion',
        ];
        if ($config->enabled) {
            $config->templateid = $data->templateid;
            $config->sendgrade = (int) !empty($data->sendgrade);
        }
        local_credentium_save_course_config($config);
    }

    /**
     * Whether an API address can be used as it was typed.
     *
     * @param string $url Address.
     * @return bool
     */
    public static function is_valid_url(string $url): bool {
        return preg_match('~^https?://~i', $url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && clean_param($url, PARAM_URL) === $url;
    }

    /**
     * Whether a saved API key has to be entered again for a new address.
     *
     * Nobody can read a saved key back. Somebody who may change the address could otherwise
     * have it sent to a server of their own. The forms ask for the key then; the functions
     * above drop it if nobody did.
     *
     * @param string $saved Address the key was saved for.
     * @param string $new Address submitted now.
     * @return bool
     */
    public static function key_needed_again(string $saved, string $new): bool {
        $server = static function (string $url): string {
            $parts = parse_url(trim($url)) ?: [];
            return strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . ':' . ($parts['port'] ?? ''));
        };
        return $server($saved) !== $server($new);
    }

    /**
     * Store one global setting.
     *
     * @param string $name Setting name.
     * @param string|int $value New value.
     * @return void
     */
    private static function set(string $name, $value): void {
        set_config($name, $value, 'local_credentium');
    }
}
