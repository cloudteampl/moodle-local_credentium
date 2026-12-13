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
 * Unit tests for the learner-facing notification surfaces.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium;

use local_credentium\local\claimable;
use local_credentium\local\hook_callbacks;
use local_credentium\local\notifier;

/**
 * Tests for the bell notification and the user-menu entry.
 *
 * @covers \local_credentium\local\notifier
 * @covers \local_credentium\local\hook_callbacks
 */
final class notify_test extends \advanced_testcase {
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
    }

    public function test_a_credential_becoming_ready_sends_one_notification(): void {
        $user = $this->getDataGenerator()->create_user();
        claimable::record_candidate($user->id, 'key-1', null, null);
        $row = $this->row($user->id, 'key-1');

        $sink = $this->redirectMessages();
        $becameready = claimable::apply_remote_status($row, 'issued');
        $this->assertTrue($becameready);
        $this->assertTrue(notifier::credential_ready($row));

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($user->id, $messages[0]->useridto);
        $this->assertSame('local_credentium', $messages[0]->component);
        $this->assertSame('credentialready', $messages[0]->eventtype);
        $this->assertEquals(1, $messages[0]->notification);
    }

    public function test_notification_names_the_course_when_known(): void {
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Astrophysics 101']);
        $user = $this->getDataGenerator()->create_user();
        claimable::record_candidate($user->id, 'key-1', null, (int) $course->id);
        $row = $this->row($user->id, 'key-1');

        $sink = $this->redirectMessages();
        $this->assertTrue(notifier::credential_ready($row));

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Astrophysics 101', $messages[0]->fullmessage);
    }

    public function test_the_notification_suits_its_reader(): void {
        $this->install_polish();
        $user = $this->getDataGenerator()->create_user(['lang' => 'pl']);
        $course = $this->getDataGenerator()->create_course(['fullname' => 'R&D training']);
        claimable::record_candidate($user->id, 'key-1', null, (int) $course->id);
        $language = current_language();
        $sink = $this->redirectMessages();

        $this->assertTrue(notifier::credential_ready($this->row($user->id, 'key-1')));

        $message = $sink->get_messages()[0];
        $polish = get_string_manager()->get_string('message_ready_subject', 'local_credentium', null, 'pl');
        $this->assertNotSame(get_string('message_ready_subject', 'local_credentium'), $polish);
        $this->assertSame($polish, $message->subject);
        $this->assertStringContainsString('R&D training', $message->fullmessage);
        $this->assertStringContainsString('R&amp;D training', $message->fullmessagehtml);
        $this->assertSame($language, current_language());
    }

    public function test_notification_body_links_to_my_credentials(): void {
        $user = $this->getDataGenerator()->create_user();
        claimable::record_candidate($user->id, 'key-1', null, null);
        $row = $this->row($user->id, 'key-1');

        $sink = $this->redirectMessages();
        $this->assertTrue(notifier::credential_ready($row));

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        // The learner must be able to act straight from the message: a real link in
        // the HTML body, and a spelled-out URL in the plain-text fallback.
        $this->assertStringContainsString('mycredentials.php', $messages[0]->fullmessagehtml);
        $this->assertStringContainsString('<a ', $messages[0]->fullmessagehtml);
        $this->assertStringContainsString('mycredentials.php', $messages[0]->fullmessage);
    }

    public function test_banner_shows_even_when_the_setting_was_never_saved(): void {
        // No set_config('showbanner', ...): the site enabled the plugin but never
        // (re)saved the settings form, which is exactly the state that used to
        // silently disable the banner.
        $this->assertStringContainsString(
            'local-credentium-banner',
            $this->render_banner_hook(),
            'An unset showbanner must count as enabled.'
        );
    }

    public function test_banner_respects_an_explicit_off_switch(): void {
        set_config('showbanner', 0, 'local_credentium');
        $this->assertSame('', $this->render_banner_hook());
    }

    /**
     * Run the top-of-body banner hook for a user holding one claimable credential.
     *
     * @return string The HTML the hook injected (empty when suppressed).
     */
    private function render_banner_hook(): string {
        global $OUTPUT, $PAGE;

        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        claimable::record_candidate($user->id, 'key-banner', null, null);
        claimable::apply_remote_status($this->row($user->id, 'key-banner'), 'issued');

        // The hook fires mid-header when $OUTPUT is a real renderer; mirror that
        // (the early-bootstrap $OUTPUT is not one). Restored by resetAfterTest().
        $PAGE->set_url('/');
        $OUTPUT = $PAGE->get_renderer('core');

        $hook = new \core\hook\output\before_standard_top_of_body_html_generation($OUTPUT);
        hook_callbacks::before_standard_top_of_body_html($hook);
        return $hook->get_output();
    }

    public function test_no_notification_for_a_suspended_user(): void {
        $user = $this->getDataGenerator()->create_user(['suspended' => 1]);
        claimable::record_candidate($user->id, 'key-1', null, null);
        $row = $this->row($user->id, 'key-1');

        $sink = $this->redirectMessages();
        $this->assertFalse(notifier::credential_ready($row), 'A suspended learner must not be messaged.');
        $this->assertCount(0, $sink->get_messages());
    }

    public function test_user_menu_entry_appears_only_with_a_claimable_credential(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        // Nothing to claim yet: no menu clutter.
        $empty = new \core_user\hook\extend_user_menu();
        hook_callbacks::extend_user_menu($empty);
        $this->assertCount(0, $this->menu_items($empty));

        claimable::record_candidate($user->id, 'key-1', null, null);
        claimable::apply_remote_status($this->row($user->id, 'key-1'), 'issued');

        $hook = new \core_user\hook\extend_user_menu();
        hook_callbacks::extend_user_menu($hook);
        $items = $this->menu_items($hook);
        $this->assertCount(1, $items);
        $this->assertSame('link', $items[0]->itemtype);
        $this->assertStringContainsString('(1)', $items[0]->title);
        $this->assertStringContainsString('/local/credentium/mycredentials.php', (string) $items[0]->url);
    }

    public function test_user_menu_entry_survives_a_dismissed_banner(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        claimable::record_candidate($user->id, 'key-1', null, null);
        claimable::apply_remote_status($this->row($user->id, 'key-1'), 'issued');

        // Dismissing the banner must not remove the standing menu pointer.
        claimable::dismiss($user->id, $this->row($user->id, 'key-1')->id);

        $hook = new \core_user\hook\extend_user_menu();
        hook_callbacks::extend_user_menu($hook);
        $this->assertCount(1, $this->menu_items($hook));
    }

    public function test_the_master_switch_alone_disables_the_claim_surfaces(): void {
        // The deliberate v3 behaviour change: the legacy Claim plugin ran on its own
        // switch, but a disabled integration must not keep nudging learners.
        set_config('enabled', 0, 'local_credentium');
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        claimable::record_candidate($user->id, 'key-1', null, null);
        claimable::apply_remote_status($this->row($user->id, 'key-1'), 'issued');

        $hook = new \core_user\hook\extend_user_menu();
        hook_callbacks::extend_user_menu($hook);
        $this->assertCount(0, $this->menu_items($hook));
    }

    public function test_no_menu_entry_when_claim_reminders_are_disabled(): void {
        set_config('claimenabled', 0, 'local_credentium');
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        claimable::record_candidate($user->id, 'key-1', null, null);
        claimable::apply_remote_status($this->row($user->id, 'key-1'), 'issued');

        $hook = new \core_user\hook\extend_user_menu();
        hook_callbacks::extend_user_menu($hook);
        $this->assertCount(0, $this->menu_items($hook));
    }

    /**
     * Read the items a hook collected, whatever Moodle version we run on.
     *
     * Moodle 5.3 replaced the stdClass items (add_navitem / get_navitems, now deprecated
     * and failing PHPUnit) with user_action_menu objects (add_menu_item / get_menu_items).
     * Both shapes are normalised to objects with itemtype, title and url.
     *
     * @param \core_user\hook\extend_user_menu $hook The hook after the callback ran.
     * @return \stdClass[]
     */
    private function menu_items(\core_user\hook\extend_user_menu $hook): array {
        global $PAGE;

        if (!method_exists($hook, 'get_menu_items')) {
            return array_values($hook->get_navitems());
        }

        $renderer = $PAGE->get_renderer('core');
        return array_map(static function ($item) use ($renderer): \stdClass {
            $exported = $item->export_for_template($renderer);
            return (object) [
                'itemtype' => $exported['itemtype'],
                'title' => $exported['title'] ?? '',
                'url' => $exported['url'] ?? '',
            ];
        }, $hook->get_menu_items());
    }

    /**
     * Fetch a tracking row by user and credential key.
     *
     * @param int $userid User id.
     * @param string $key Credential key.
     * @return \stdClass
     */
    private function row(int $userid, string $key): \stdClass {
        global $DB;
        return $DB->get_record(claimable::TABLE, ['userid' => $userid, 'credentialkey' => $key], '*', MUST_EXIST);
    }

    /**
     * Install Polish, for which the plugin has its own translation.
     *
     * @return void
     */
    private function install_polish(): void {
        global $CFG;
        $folder = make_writable_directory($CFG->langotherroot . '/pl');
        file_put_contents($folder . '/langconfig.php', '<?php $string["thislanguage"] = "Polski";');
        get_string_manager(true)->reset_caches();
    }
}
