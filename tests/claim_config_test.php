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
 * Unit tests for credentials inherited from the connector plugin.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium;

use local_credentium\api\claim_client;
use local_credentium\local\claim_config;
use local_credentium\local\claimable;

/**
 * Tests for {@see \local_credentium\local\claim_config}.
 *
 * @covers \local_credentium\local\claim_config
 */
final class claim_config_test extends \advanced_testcase {
    public function setUp(): void {
        parent::setUp();
        global $CFG;
        require_once($CFG->dirroot . '/local/credentium/lib.php');
        $this->resetAfterTest(true);
        claim_config::reset_cache();
    }

    /**
     * The connector's URL ends in /api; this plugin adds its own /api prefix.
     *
     * @param string $input Raw URL as stored by the connector.
     * @param string $expected Expected normalised base URL.
     * @dataProvider base_url_provider
     */
    public function test_normalize_base_url(string $input, string $expected): void {
        $this->assertSame($expected, claim_config::normalize_base_url($input));
    }

    /**
     * URLs and their expected normalised form.
     *
     * @return array[] Rows of [input, expected].
     */
    public static function base_url_provider(): array {
        return [
            'trailing /api is stripped' => ['https://issuer.example.com/api', 'https://issuer.example.com'],
            'trailing slash and /api' => ['https://issuer.example.com/api/', 'https://issuer.example.com'],
            'uppercase /API' => ['https://issuer.example.com/API', 'https://issuer.example.com'],
            'already normalised' => ['https://issuer.example.com', 'https://issuer.example.com'],
            'api in the host is kept' => ['https://api.example.com', 'https://api.example.com'],
            'deeper path keeps its prefix' => ['https://example.com/moodle/api', 'https://example.com/moodle'],
            'empty stays empty' => ['', ''],
        ];
    }

    public function test_global_credentials_are_inherited_and_normalised(): void {
        set_config('apiurl', 'https://issuer.example.com/api', 'local_credentium');
        set_config('apikey', ' pub.secret ', 'local_credentium');

        $credentials = claim_config::global_credentials();

        $this->assertNotNull($credentials);
        $this->assertSame('https://issuer.example.com', $credentials->apiurl);
        $this->assertSame('pub.secret', $credentials->apikey);
        $this->assertTrue(claim_config::is_configured());
    }

    public function test_global_credentials_decrypt_an_encrypted_stored_key(): void {
        global $CFG;
        require_once($CFG->dirroot . '/local/credentium/lib.php');

        set_config('apiurl', 'https://issuer.example.com/api', 'local_credentium');
        // Stored encrypted at rest since v3.0.1; consumers must see the plain key.
        local_credentium_set_global_apikey('pub.secret');

        $credentials = claim_config::global_credentials();

        $this->assertNotNull($credentials);
        $this->assertSame('pub.secret', $credentials->apikey);
    }

    public function test_incomplete_credentials_resolve_to_null(): void {
        set_config('apiurl', 'https://issuer.example.com/api', 'local_credentium');
        set_config('apikey', '', 'local_credentium');

        $this->assertNull(claim_config::global_credentials());
        $this->assertFalse(claim_config::is_configured());
    }

    public function test_course_without_category_config_falls_back_to_global(): void {
        set_config('apiurl', 'https://issuer.example.com/api', 'local_credentium');
        set_config('apikey', 'pub.secret', 'local_credentium');
        set_config('categorymode', 0, 'local_credentium');

        $course = $this->getDataGenerator()->create_course();

        $credentials = claim_config::for_row((object) ['courseid' => $course->id]);

        $this->assertNotNull($credentials);
        $this->assertSame('https://issuer.example.com', $credentials->apiurl);
    }

    public function test_unknown_course_does_not_break_resolution(): void {
        set_config('apiurl', 'https://issuer.example.com/api', 'local_credentium');
        set_config('apikey', 'pub.secret', 'local_credentium');

        // A deleted course must not stop the sync: fall back to the global credentials.
        $credentials = claim_config::for_row((object) ['courseid' => -1]);

        $this->assertNotNull($credentials);
        $this->assertSame('https://issuer.example.com', $credentials->apiurl);
    }

    /**
     * A credential is asked about with the credentials it was requested with.
     *
     * @param string|null $issuedin Category whose credentials were used, null for the global ones.
     * @param string $expected Host that has to be asked.
     * @dataProvider moved_course_provider
     */
    public function test_a_moved_course_keeps_its_credentials_claimable(?string $issuedin, string $expected): void {
        global $DB;
        set_config('categorymode', 1, 'local_credentium');
        set_config('apiurl', 'https://global.example.com/api', 'local_credentium');
        local_credentium_set_global_apikey('global.key');
        $ids = [];
        foreach (['a', 'b', 'c'] as $name) {
            $ids[$name] = $this->getDataGenerator()->create_category()->id;
            $own = ['apiurl' => "https://$name.example.com/api", 'apikey' => "$name.key"];
            local_credentium_save_category_config(
                (object) (['categoryid' => $ids[$name], 'enabled' => 1] + ($name === 'c' ? [] : $own))
            );
        }
        $course = $this->getDataGenerator()->create_course(['category' => $ids['b']]);
        $issuanceid = $DB->insert_record('local_credentium_issuances', (object) [
            'userid' => 2,
            'courseid' => $course->id,
            'categoryid' => $issuedin === null ? null : $ids[$issuedin],
            'templateid' => 'tmpl-1',
            'status' => 'issued',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $row = (object) ['issuanceid' => $issuanceid, 'courseid' => $course->id];

        $this->assertSame("https://$expected.example.com", claim_config::for_row($row)->apiurl);

        // Without the issuance (cleaned up since) only the course is left to go by.
        $DB->delete_records('local_credentium_issuances');
        claim_config::reset_cache();
        $this->assertSame('https://b.example.com', claim_config::for_row($row)->apiurl);
    }

    public function test_recorded_credentials_are_the_only_ones_asked(): void {
        set_config('categorymode', 1, 'local_credentium');
        set_config('apiurl', 'https://global.example.com/api', 'local_credentium');
        local_credentium_set_global_apikey('global.key');
        $category = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $own = [
            'categoryid' => $category->id,
            'enabled' => 1,
            'apiurl' => 'https://own.example.com/api',
            'apikey' => 'own.key',
        ];
        local_credentium_save_category_config((object) $own);
        $asked = static fn(?int $recorded) => array_keys(claim_config::candidates(
            (object) ['keycategoryid' => $recorded, 'issuanceid' => null, 'courseid' => $course->id]
        ));

        // Requested before the category got credentials of its own.
        $this->assertSame([0], $asked(0));
        $this->assertSame([(int) $category->id], $asked((int) $category->id));
        $this->assertSame([(int) $category->id, 0], $asked(null));

        // Presumed by the cleanup: the first to ask, but not the only one.
        $other = $this->getDataGenerator()->create_category();
        local_credentium_save_category_config((object) (['categoryid' => $other->id, 'apikey' => 'other.key'] + $own));
        $this->assertSame([(int) $other->id, (int) $category->id, 0], $asked(-$other->id));

        // Gone since: then the others are all there is left to try.
        local_credentium_save_category_config((object) (['apiurl' => null, 'apikey' => null] + $own));
        claim_config::reset_cache();
        $this->assertSame([0], $asked((int) $category->id));
    }

    public function test_the_claim_page_finds_the_issuer_of_an_older_credential(): void {
        global $DB;
        set_config('categorymode', 1, 'local_credentium');
        set_config('apiurl', 'https://global.example.com/api', 'local_credentium');
        local_credentium_set_global_apikey('global.key');
        $category = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        local_credentium_save_category_config((object) [
            'categoryid' => $category->id,
            'enabled' => 1,
            'apiurl' => 'https://own.example.com/api',
            'apikey' => 'own.key',
        ]);
        claimable::record_candidate(2, 'rq-1', null, (int) $course->id);
        $row = $DB->get_record(claimable::TABLE, ['credentialkey' => 'rq-1'], '*', MUST_EXIST);

        // No answer from the likeliest: it stays the one to use, and nothing is recorded.
        \curl::mock_response(json_encode('nothing useful'));
        claim_client::for_row($row);
        $this->assertNull($DB->get_field(claimable::TABLE, 'keycategoryid', ['id' => $row->id]));

        \curl::mock_response(json_encode(['results' => [['issueRequestId' => 'rq-1', 'status' => 'issued']]]));
        claim_client::for_row($row);
        $this->assertEquals($category->id, $DB->get_field(claimable::TABLE, 'keycategoryid', ['id' => $row->id]));
    }

    /**
     * Where a credential was requested, and who has to be asked about it.
     *
     * @return array
     */
    public static function moved_course_provider(): array {
        return [
            'the course moved to another category' => ['a', 'a'],
            'the course stayed' => ['b', 'b'],
            'the category used the global credentials' => ['c', 'global'],
            'before the category had credentials' => [null, 'global'],
        ];
    }
}
