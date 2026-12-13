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
 * Unit tests for storing the settings forms.
 *
 * @package    local_credentium
 * @category   test
 * @copyright  2026 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium;

use local_credentium\local\claim_config;
use local_credentium\local\claimable;
use local_credentium\local\settings;

/**
 * Tests for {@see \local_credentium\local\settings}.
 *
 * @covers \local_credentium\local\settings
 */
final class settings_test extends \advanced_testcase {
    public function setUp(): void {
        global $CFG;
        parent::setUp();
        claim_config::reset_cache();
        $this->resetAfterTest(true);
        require_once($CFG->dirroot . '/local/credentium/lib.php');
    }

    public function test_switching_a_category_off_keeps_the_rest_of_its_settings(): void {
        $category = $this->getDataGenerator()->create_category();
        settings::save_category($category->id, (object) [
            'state' => settings::CATEGORY_ON,
            'credentialsource' => 'custom',
            'apiurl' => ' https://tenant.example.com/api ',
            'apikey' => 'tenant.key',
            'paused' => 1,
            'ratelimit' => 10,
        ]);

        // The form does not send the fields that it hides.
        settings::save_category($category->id, (object) ['state' => settings::CATEGORY_OFF]);

        $config = local_credentium_get_category_config($category->id);
        $this->assertEquals(
            [0, 'https://tenant.example.com/api', 'tenant.key', 1, 10],
            [$config->enabled, $config->apiurl, $config->apikey, $config->paused, $config->ratelimit]
        );

        // On again without typing the key, then with the global credentials.
        settings::save_category($category->id, (object) [
            'state' => settings::CATEGORY_ON,
            'credentialsource' => 'custom',
            'apiurl' => 'https://tenant.example.com/v2/api',
            'apikey' => '',
        ]);
        $config = local_credentium_get_category_config($category->id);
        $this->assertSame('tenant.key', $config->apikey);
        $this->assertEquals([1, 0, null], [$config->enabled, $config->paused, $config->ratelimit]);

        settings::save_category($category->id, (object) ['state' => settings::CATEGORY_ON, 'credentialsource' => 'global']);
        $config = local_credentium_get_category_config($category->id);
        $this->assertNull($config->apiurl);
        $this->assertNull($config->apikey);
    }

    public function test_a_category_on_the_global_credentials_keeps_a_key_that_is_needed(): void {
        global $DB;
        set_config('enabled', 1, 'local_credentium');
        set_config('categorymode', 1, 'local_credentium');
        set_config('apiurl', 'https://global.example/api', 'local_credentium');
        local_credentium_set_global_apikey('G');
        $category = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $own = [
            'state' => settings::CATEGORY_ON,
            'credentialsource' => 'custom',
            'apiurl' => 'https://own.example/api',
            'apikey' => 'O',
        ];
        settings::save_category($category->id, (object) $own);
        claimable::record_candidate(2, 'rq-1', null, (int) $course->id);
        $row = $DB->get_record(claimable::TABLE, ['credentialkey' => 'rq-1'], '*', MUST_EXIST);
        claimable::remember_key($row, (int) $category->id);

        $DB->insert_record('local_credentium_templates_cache', (object) [
            'categoryid' => $category->id,
            'templateid' => 'tmpl-1',
            'name' => 'Template of the other organisation',
            'timecached' => time(),
        ]);

        settings::save_category($category->id, (object) ['state' => settings::CATEGORY_ON, 'credentialsource' => 'global']);

        $this->assertSame(0, $DB->count_records('local_credentium_templates_cache'));
        // New credentials are requested with the global key, the old one is claimed with its own.
        $resolved = local_credentium_resolve_category_config($course->id);
        $this->assertSame(['G', 0], [$resolved->apikey, $resolved->keycategoryid]);
        $this->assertSame('O', claim_config::for_row($row)->apikey);

        // Back to its own credentials, without typing the key.
        settings::save_category($category->id, (object) (['apikey' => ''] + $own));
        $this->assertSame('O', local_credentium_resolve_category_config($course->id)->apikey);

        // The cleanup forgets the key once nobody needs it, but not one that is in use.
        $cleanup = static function (): void {
            ob_start();
            (new \local_credentium\task\cleanup_old_issuances())->execute();
            ob_end_clean();
        };
        settings::save_category($category->id, (object) ['state' => settings::CATEGORY_ON, 'credentialsource' => 'global']);
        $cleanup();
        $this->assertSame('O', local_credentium_get_category_config($category->id)->apikey);
        $DB->delete_records(claimable::TABLE);
        $cleanup();
        $this->assertNull(local_credentium_get_category_config($category->id)->apikey);
        settings::save_category($category->id, (object) $own);
        $cleanup();
        $this->assertSame('O', local_credentium_get_category_config($category->id)->apikey);
    }

    public function test_a_subcategory_can_follow_its_parent_again(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('categorymode', 1, 'local_credentium');
        $parent = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $parent->id]);
        $course = $this->getDataGenerator()->create_course(['category' => $child->id]);
        $custom = ['state' => settings::CATEGORY_ON, 'credentialsource' => 'custom'];
        settings::save_category($parent->id, (object) ($custom + ['apiurl' => 'https://parent.example/api', 'apikey' => 'P']));
        settings::save_category($child->id, (object) ($custom + ['apiurl' => 'https://child.example/api', 'apikey' => 'C']));
        $key = static fn() => local_credentium_resolve_category_config($course->id)->apikey;
        $this->assertSame('C', $key());

        settings::save_category($child->id, (object) ['state' => settings::CATEGORY_INHERITS]);

        $this->assertSame('P', $key());
        $config = local_credentium_get_category_config($child->id);
        $this->assertSame(settings::CATEGORY_INHERITS, settings::category_state($config));
        // Credentials requested with its own key can still be claimed.
        $this->assertSame('C', $config->apikey);

        settings::save_category($child->id, (object) ['state' => settings::CATEGORY_OFF]);
        $this->assertEmpty(local_credentium_resolve_category_config($course->id)->enabled);
        $this->assertSame(settings::CATEGORY_OFF, settings::category_state(local_credentium_get_category_config($child->id)));
        $this->assertSame(settings::CATEGORY_INHERITS, settings::category_state(false));
    }

    /**
     * The global settings are for those with their capability, with or without moodle/site:config.
     *
     * Moodle 4.5 puts local plugins into the administration tree for site administrators only.
     *
     * @param bool $granted Whether the user has the capability.
     * @dataProvider manage_provider
     */
    public function test_the_global_settings_are_for_those_who_may_manage_them(bool $granted): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('moodle/site:configview', CAP_ALLOW, $roleid, \context_system::instance());
        if ($granted) {
            assign_capability('local/credentium:manage', CAP_ALLOW, $roleid, \context_system::instance());
        }
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);

        $page = admin_get_root(true, false)->locate('local_credentium');

        $this->assertDebuggingNotCalled();
        $this->assertNotNull($page);
        $this->assertSame($granted, $page->check_access());
    }

    /**
     * With and without the capability.
     *
     * @return array
     */
    public static function manage_provider(): array {
        return ['granted' => [true], 'not granted' => [false]];
    }

    /**
     * A mistyped address is an error. Moodle's own cleaning would make it an empty one.
     *
     * @param string $url Address.
     * @param bool $valid Whether it can be used.
     * @dataProvider address_provider
     */
    public function test_a_mistyped_address_is_noticed(string $url, bool $valid): void {
        $this->assertSame($valid, settings::is_valid_url($url));
    }

    /**
     * Addresses as somebody might type them.
     *
     * @return array
     */
    public static function address_provider(): array {
        return [
            'as documented' => ['https://api.example.com/api', true],
            'with a port' => ['http://localhost:8080/api', true],
            'space inside' => ['https://api.example .com/api', false],
            'no scheme' => ['api.example.com/api', false],
            'other scheme' => ['ftp://api.example.com/api', false],
            'nothing' => ['', false],
        ];
    }

    /**
     * A stored key only ever goes to the server it was entered for.
     *
     * @param string $url New address.
     * @param bool $needed Whether the key has to be typed again.
     * @dataProvider new_address_provider
     */
    public function test_a_new_address_needs_the_key_again(string $url, bool $needed): void {
        $this->assertSame($needed, settings::key_needed_again('https://tenant.example.com/api', $url));
    }

    /**
     * New addresses for a configuration that has a key.
     *
     * @return array
     */
    public static function new_address_provider(): array {
        return [
            'same' => ['https://tenant.example.com/api', false],
            'another path' => ['https://tenant.example.com/v2/api/', false],
            'another case' => ['https://Tenant.Example.com/api', false],
            'another server' => ['https://evil.example.com/api', true],
            'another port' => ['https://tenant.example.com:8443/api', true],
            'no longer encrypted' => ['http://tenant.example.com/api', true],
        ];
    }

    public function test_switching_a_course_off_keeps_the_rest_of_its_settings(): void {
        $course = $this->getDataGenerator()->create_course();
        settings::save_course($course->id, (object) ['enabled' => 1, 'templateid' => 'tmpl-1', 'sendgrade' => 1]);

        settings::save_course($course->id, (object) []);

        $config = local_credentium_get_course_config($course->id);
        $this->assertEquals([0, 'tmpl-1', 1], [$config->enabled, $config->templateid, $config->sendgrade]);
    }

    public function test_switching_the_plugin_off_keeps_the_rest_of_its_settings(): void {
        settings::save_global((object) [
            'enabled' => 1,
            'apiurl' => 'https://global.example.com/api',
            'apikey' => 'global.key',
            'categorymode' => 1,
            'externalidfield' => 'username',
            'claimenabled' => 1,
            'showbanner' => 0,
            'syncinterval' => 30,
            'debuglog' => 1,
            'dataretention' => 1825 * DAYSECS,
        ]);
        $before = (array) get_config('local_credentium');

        settings::save_global((object) []);

        $this->assertEquals(['enabled' => 0] + $before, (array) get_config('local_credentium'));
        $this->assertSame(30, local_credentium_get_claim_sync_interval());

        // Claim reminders off hide two fields of their own.
        settings::save_global((object) [
            'enabled' => 1,
            'apiurl' => 'https://global.example.com/api',
            'dataretention' => 30 * DAYSECS,
        ]);
        $this->assertEquals(0, get_config('local_credentium', 'showbanner'));
        $this->assertEquals(0, get_config('local_credentium', 'claimenabled'));
        $this->assertEquals(0, get_config('local_credentium', 'categorymode'));
        $this->assertEquals(30 * DAYSECS, get_config('local_credentium', 'dataretention'));
        $this->assertSame('global.key', local_credentium_get_global_apikey());
    }

    public function test_a_saved_key_never_follows_to_another_server(): void {
        settings::save_global((object) ['enabled' => 1, 'apiurl' => 'https://one.example/api', 'apikey' => 'GLOBAL']);
        settings::save_global((object) ['enabled' => 1, 'apiurl' => 'https://one.example/api/v2', 'apikey' => '']);
        $this->assertSame('GLOBAL', local_credentium_get_global_apikey());
        settings::save_global((object) ['enabled' => 1, 'apiurl' => 'https://two.example/api', 'apikey' => '']);
        $this->assertSame('', local_credentium_get_global_apikey());

        $custom = ['state' => settings::CATEGORY_ON, 'credentialsource' => 'custom'];
        settings::save_category(5, (object) ($custom + ['apiurl' => 'https://one.example/api', 'apikey' => 'CATEGORY']));
        settings::save_category(5, (object) ($custom + ['apiurl' => 'https://one.example/api/v2', 'apikey' => '']));
        $this->assertSame('CATEGORY', local_credentium_get_category_config(5)->apikey);
        settings::save_category(5, (object) ($custom + ['apiurl' => 'https://two.example/api', 'apikey' => '']));
        $this->assertEmpty(local_credentium_get_category_config(5)->apikey);
    }
}
