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
 * Unit tests for the second-person approval rules.
 *
 * @package    local_credentium
 * @category   test
 * @copyright  2026 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium;

use local_credentium\event\credential_failed;
use local_credentium\event\credential_issued;
use local_credentium\local\approval;
use local_credentium\local\claimable;

/**
 * Tests for {@see \local_credentium\local\approval}.
 *
 * @covers \local_credentium\local\approval
 */
final class approval_test extends \advanced_testcase {
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
    }

    public function test_the_api_object_is_read_with_its_deadline(): void {
        // The service writes up to seven fractional digits.
        $approval = approval::from_api((object) [
            'state' => 'pending',
            'requestedAt' => '2026-12-04T10:00:00.1234567+00:00',
            'expiresAt' => '2026-12-18T09:00:00.1234567+00:00',
            'decidedAt' => null,
        ]);

        $this->assertSame(approval::PENDING, $approval->state);
        $this->assertSame(gmmktime(9, 0, 0, 12, 18, 2026), $approval->expires);
    }

    /**
     * Anything but a well-formed approval counts as "no approval", as in 3.2.1.
     *
     * @param mixed $raw Value of the approval property.
     * @dataProvider unusable_provider
     */
    public function test_an_unusable_object_is_no_approval($raw): void {
        $this->assertNull(approval::from_api($raw));
    }

    /**
     * Values of the approval property that carry no usable approval.
     *
     * @return array
     */
    public static function unusable_provider(): array {
        return [
            'absent' => [null],
            'not an object' => ['pending'],
            'unknown state' => [(object) ['state' => 'paused', 'expiresAt' => '2026-12-18T09:00:00Z']],
            'no deadline' => [(object) ['state' => 'pending']],
            'unreadable deadline' => [(object) ['state' => 'pending', 'expiresAt' => 'soon']],
        ];
    }

    /**
     * Who may send a request again, by issuance status and age of the deadline.
     *
     * @param string $status Issuance status.
     * @param int $daysago Days since the deadline (negative: still ahead).
     * @param bool $resend Whether an administrator may send it again.
     * @param bool $blocks Whether a new course completion is refused.
     * @param bool $submit Whether the task may submit it as it stands.
     * @dataProvider rules_provider
     */
    public function test_sending_again(string $status, int $daysago, bool $resend, bool $blocks, bool $submit): void {
        $issuance = $this->issuance($status, 'rq-1', time() - $daysago * DAYSECS);

        $this->assertSame($resend, approval::may_resend($issuance), 'may_resend');
        $this->assertSame($blocks, approval::blocks_new_request($issuance), 'blocks_new_request');
        $this->assertSame($submit, approval::may_submit($issuance), 'may_submit');
    }

    /**
     * Issuance status, days since the deadline, and the three answers.
     *
     * @return array
     */
    public static function rules_provider(): array {
        return [
            'pending' => ['pending', 0, true, true, true],
            'retrying' => ['retrying', 0, true, true, true],
            'failed' => ['failed', 0, true, false, false],
            'issued' => ['issued', 0, false, true, false],
            'waiting' => [approval::ISSUANCE_AWAITING, -5, false, true, false],
            'waiting past its deadline' => [approval::ISSUANCE_AWAITING, 1, false, true, false],
            'waiting, no answer for long' => [approval::ISSUANCE_AWAITING, 60, true, true, false],
            'rejected' => [approval::ISSUANCE_REJECTED, 60, true, true, false],
            'expired, restorable' => [approval::ISSUANCE_EXPIRED, 29, false, true, false],
            'expired, no answer for long' => [approval::ISSUANCE_EXPIRED, 60, true, true, false],
        ];
    }

    public function test_an_expired_request_is_settled_by_credentium_not_by_the_clock(): void {
        // Nobody could ask Credentium for 40 days (cron down, plugin off). It may have been
        // restored and issued meanwhile, so it must still be asked about before anything else.
        $issuance = $this->issuance(approval::ISSUANCE_EXPIRED, 'rq-1', time() - 40 * DAYSECS);

        $this->assertCount(1, claimable::get_pollable());
        $this->assertTrue(approval::resend_is_risky($issuance), 'Only with a warning.');
        $this->assertTrue(approval::blocks_new_request($issuance));

        $this->poll('rq-1', 'failed', approval::EXPIRED, -40);

        $this->assertCount(0, claimable::get_pollable(), 'It can no longer be restored.');
        $this->assertTrue(approval::may_resend($issuance));
        $this->assertFalse(approval::resend_is_risky($issuance));
        $this->assertFalse(approval::blocks_new_request($issuance));
        $rows = claimable::list_for_user((int) $issuance->userid);
        $this->assertSame(approval::ISSUANCE_EXPIRED, claimable::display_status(reset($rows)));
    }

    public function test_a_half_stored_expiry_does_not_look_settled(): void {
        global $DB;
        // The process stopped after it had updated the issuance, before the tracking row.
        $issuance = $this->issuance(approval::ISSUANCE_EXPIRED, 'rq-1', time() - 60);
        $DB->set_field(claimable::TABLE, 'approvalstate', approval::PENDING, ['credentialkey' => 'rq-1']);

        $this->assertFalse(approval::may_resend($issuance));
        $this->assertTrue(approval::blocks_new_request($issuance));
    }

    public function test_a_credential_issued_while_nobody_asked_is_found(): void {
        $issuance = $this->issuance(approval::ISSUANCE_EXPIRED, 'rq-1', time() - 40 * DAYSECS);

        $this->assertTrue($this->poll('rq-1', 'issued', approval::APPROVED, -20), 'The learner can claim it now.');

        $this->assertSame('issued', $this->reload($issuance)->status);
    }

    public function test_it_is_not_sent_again_next_to_a_newer_request(): void {
        global $DB;
        $old = $this->issuance(approval::ISSUANCE_EXPIRED, 'rq-1', time() - 40 * DAYSECS);
        $this->poll('rq-1', 'failed', approval::EXPIRED, -40);
        $this->assertTrue(approval::may_resend($old));

        // The learner completed the course again, and that request is under way.
        $new = $this->issuance(approval::ISSUANCE_AWAITING, 'rq-2', time() + DAYSECS);
        $owner = ['userid' => $old->userid, 'courseid' => $old->courseid];
        $DB->update_record('local_credentium_issuances', (object) (['id' => $new->id] + $owner));

        $this->assertFalse(approval::may_resend($old));
    }

    public function test_a_late_expired_answer_does_not_hide_a_restored_credential(): void {
        $issuance = $this->issuance(approval::ISSUANCE_EXPIRED, 'rq-1', time() - DAYSECS);
        $this->poll('rq-1', 'failed', approval::EXPIRED, -1);
        // Cron has read the row and received "expired". Before it stores that, the request
        // is restored and the learner's page view learns about it.
        $cronrow = $this->row('rq-1');
        $this->poll('rq-1', 'processing', approval::PENDING, 14);

        claimable::apply_snapshot($cronrow, $this->snapshot('failed', approval::EXPIRED, -1));
        $this->assertSame(claimable::STATUS_PROCESSING, $this->row('rq-1')->remotestatus);

        // The same with a row read before it had expired.
        $cronrow->approvalstate = approval::PENDING;
        claimable::apply_snapshot($cronrow, $this->snapshot('failed', approval::EXPIRED, -1));
        $this->assertSame(approval::PENDING, $this->row('rq-1')->approvalstate);
        $this->assertSame(approval::ISSUANCE_AWAITING, $this->reload($issuance)->status);

        $this->assertTrue($this->poll('rq-1', 'issued', approval::APPROVED, 14));
        $this->assertSame(claimable::STATUS_ISSUED, $this->row('rq-1')->remotestatus);
    }

    public function test_approval_marks_the_credential_issued_once(): void {
        $issuance = $this->issuance(approval::ISSUANCE_AWAITING, 'rq-1', time() + DAYSECS);
        $late = $this->row('rq-1');
        $sink = $this->redirectEvents();

        $this->assertTrue(approval::apply($this->row('rq-1'), $this->approval(approval::APPROVED)));

        $stored = $this->reload($issuance);
        $this->assertSame('issued', $stored->status);
        $this->assertGreaterThan(0, $stored->timeissued);
        $this->assertSame(approval::APPROVED, $this->row('rq-1')->approvalstate);

        // An older answer that was on its way when the decision came must not undo it,
        // and the next poll must not announce the credential a second time.
        $this->assertFalse(approval::apply($late, $this->approval(approval::PENDING, 5)));
        approval::apply($this->row('rq-1'), $this->approval(approval::APPROVED));

        $this->assertSame('issued', $this->reload($issuance)->status);
        $this->assertCount(1, $this->of_type($sink, credential_issued::class));
    }

    /**
     * A refusal is visible on the issuance and in the log.
     *
     * @param string $state Approval state.
     * @param string $status Expected issuance status.
     * @dataProvider refusals_provider
     */
    public function test_a_refusal_is_recorded(string $state, string $status): void {
        $issuance = $this->issuance(approval::ISSUANCE_AWAITING, 'rq-1', time() + DAYSECS);
        $sink = $this->redirectEvents();

        approval::apply($this->row('rq-1'), $this->approval($state));

        $stored = $this->reload($issuance);
        $this->assertSame($status, $stored->status);
        $this->assertEmpty($stored->timeissued);
        $this->assertCount(1, $this->of_type($sink, credential_failed::class));
        $this->assertCount(0, $this->of_type($sink, credential_issued::class));
    }

    /**
     * Approval states that refuse a request.
     *
     * @return array
     */
    public static function refusals_provider(): array {
        return [
            'rejected' => [approval::REJECTED, approval::ISSUANCE_REJECTED],
            'expired' => [approval::EXPIRED, approval::ISSUANCE_EXPIRED],
        ];
    }

    public function test_a_restored_request_waits_again_with_the_new_deadline(): void {
        $issuance = $this->issuance(approval::ISSUANCE_AWAITING, 'rq-1', time() - DAYSECS);
        $this->poll('rq-1', 'failed', approval::EXPIRED, -1);
        $this->assertSame(claimable::STATUS_FAILED, $this->row('rq-1')->remotestatus);

        $row = $this->row('rq-1');
        approval::apply($row, $this->approval(approval::PENDING, 14));

        $stored = $this->row('rq-1');
        $this->assertSame(claimable::STATUS_PROCESSING, $stored->remotestatus);
        $this->assertSame(claimable::STATUS_PROCESSING, $row->remotestatus, 'The caller goes on with this object.');
        $this->assertGreaterThan(time() + 13 * DAYSECS, $stored->approvalexpires);
        $this->assertSame(approval::ISSUANCE_AWAITING, $this->reload($issuance)->status);
    }

    public function test_a_rejection_is_final(): void {
        $issuance = $this->issuance(approval::ISSUANCE_AWAITING, 'rq-1', time() + DAYSECS);
        approval::apply($this->row('rq-1'), $this->approval(approval::REJECTED));

        approval::apply($this->row('rq-1'), $this->approval(approval::PENDING, 14));

        $this->assertSame(approval::ISSUANCE_REJECTED, $this->reload($issuance)->status);
    }

    public function test_an_answer_about_an_old_request_leaves_the_new_one_alone(): void {
        global $DB;
        $issuance = $this->issuance(approval::ISSUANCE_AWAITING, 'rq-1', time() + DAYSECS);
        $old = $this->row('rq-1');
        // An administrator sent it again: the issuance now belongs to another request.
        $DB->set_field('local_credentium_issuances', 'credentialid', 'rq-2', ['id' => $issuance->id]);

        approval::apply($old, $this->approval(approval::REJECTED));

        $this->assertSame(approval::ISSUANCE_AWAITING, $this->reload($issuance)->status);
    }

    public function test_a_request_that_needed_no_approval_is_left_alone(): void {
        $issuance = $this->issuance('issued', 'rq-1', time());
        $row = $this->row('rq-1');

        $this->assertTrue(approval::apply($row, null));

        $this->assertEquals($row, $this->row('rq-1'));
        $this->assertSame('issued', $this->reload($issuance)->status);
    }

    public function test_the_yearly_cleanup_keeps_a_request_that_is_not_settled(): void {
        global $DB;
        $waiting = $this->issuance(approval::ISSUANCE_AWAITING, 'rq-1', time() + DAYSECS);
        $restorable = $this->issuance(approval::ISSUANCE_EXPIRED, 'rq-2', time() - DAYSECS);
        $this->issuance(approval::ISSUANCE_REJECTED, 'rq-3', time() + DAYSECS);
        $this->issuance('issued', 'rq-4', time());
        $DB->set_field('local_credentium_issuances', 'timecreated', time() - 400 * DAYSECS);

        ob_start();
        (new \local_credentium\task\cleanup_old_issuances())->execute();
        ob_end_clean();

        $this->assertEqualsCanonicalizing(
            [$waiting->id, $restorable->id],
            $DB->get_fieldset_select('local_credentium_issuances', 'id', '')
        );
    }

    public function test_the_cleanup_keeps_what_tells_whose_key_is_needed(): void {
        global $DB;
        // Claimed before version 3.3: only the issuance says where it was requested.
        $old = $this->issuance('issued', 'rq-1', 0);
        $global = $this->issuance('issued', 'rq-2', 0);
        $recorded = $this->issuance('issued', 'rq-3', 0);
        $DB->set_field('local_credentium_issuances', 'categoryid', 7, ['id' => $old->id]);
        $DB->set_field('local_credentium_issuances', 'categoryid', 7, ['id' => $recorded->id]);
        $DB->set_field('local_credentium_issuances', 'keycategoryid', 0, ['id' => $recorded->id]);
        $DB->set_field('local_credentium_issuances', 'timecreated', time() - 400 * DAYSECS);
        $DB->set_field(claimable::TABLE, 'approvalstate', null);

        ob_start();
        (new \local_credentium\task\cleanup_old_issuances())->execute();
        ob_end_clean();

        $this->assertSame(0, $DB->count_records('local_credentium_issuances'));
        // Negative: not certain, the category may have used the global credentials then.
        $this->assertEquals(-7, $this->row('rq-1')->keycategoryid);
        $this->assertNull($this->row('rq-2')->keycategoryid);
        $this->assertSame('0', (string) $this->row('rq-3')->keycategoryid);
    }

    public function test_a_deleted_course_does_not_stop_the_decision(): void {
        global $DB;
        $issuance = $this->issuance(approval::ISSUANCE_AWAITING, 'rq-1', time() + DAYSECS);
        $DB->set_field('local_credentium_issuances', 'courseid', 999999, ['id' => $issuance->id]);

        approval::apply($this->row('rq-1'), $this->approval(approval::APPROVED));

        $this->assertSame('issued', $this->reload($issuance)->status);
    }

    /**
     * Create an issuance and the tracking row of its request.
     *
     * @param string $status Issuance status.
     * @param string $key Credentium issueRequestId.
     * @param int $deadline Approval deadline stored on the tracking row.
     * @return \stdClass The issuance.
     */
    private function issuance(string $status, string $key, int $deadline): \stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $states = [
            approval::ISSUANCE_AWAITING => approval::PENDING,
            approval::ISSUANCE_REJECTED => approval::REJECTED,
            approval::ISSUANCE_EXPIRED => approval::EXPIRED,
        ];
        $id = $DB->insert_record('local_credentium_issuances', (object) [
            'userid' => $user->id,
            'courseid' => $course->id,
            'templateid' => 'tmpl-1',
            'credentialid' => $key,
            'status' => $status,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        claimable::record_candidate((int) $user->id, $key, $id, (int) $course->id);
        if (isset($states[$status])) {
            $DB->set_field(claimable::TABLE, 'approvalstate', $states[$status], ['credentialkey' => $key]);
            $DB->set_field(claimable::TABLE, 'approvalexpires', $deadline, ['credentialkey' => $key]);
            if ($states[$status] !== approval::PENDING) {
                $DB->set_field(claimable::TABLE, 'remotestatus', claimable::STATUS_FAILED, ['credentialkey' => $key]);
            }
        }
        return $DB->get_record('local_credentium_issuances', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * An approval as the API clients hand it over.
     *
     * @param string $state Approval state.
     * @param int $days Days until the deadline.
     * @return \stdClass
     */
    private function approval(string $state, int $days = 1): \stdClass {
        return (object) ['state' => $state, 'expires' => time() + $days * DAYSECS];
    }

    /**
     * A status result as the API client hands it over.
     *
     * @param string $status Status of the request.
     * @param string $state Approval state.
     * @param int $days Days until the deadline.
     * @return \stdClass
     */
    private function snapshot(string $status, string $state, int $days): \stdClass {
        return (object) ['status' => $status, 'approval' => $this->approval($state, $days)];
    }

    /**
     * Store a status result the way a status check does.
     *
     * @param string $key Credentium issueRequestId.
     * @param string $status Status of the request.
     * @param string $state Approval state.
     * @param int $days Days until the deadline.
     * @return bool Whether the credential has just become claimable.
     */
    private function poll(string $key, string $status, string $state, int $days): bool {
        return claimable::apply_snapshot($this->row($key), $this->snapshot($status, $state, $days));
    }

    /**
     * The stored tracking row of a request.
     *
     * @param string $key Credentium issueRequestId.
     * @return \stdClass
     */
    private function row(string $key): \stdClass {
        global $DB;
        return $DB->get_record(claimable::TABLE, ['credentialkey' => $key], '*', MUST_EXIST);
    }

    /**
     * The stored state of an issuance.
     *
     * @param \stdClass $issuance Issuance record.
     * @return \stdClass
     */
    private function reload(\stdClass $issuance): \stdClass {
        global $DB;
        return $DB->get_record('local_credentium_issuances', ['id' => $issuance->id], '*', MUST_EXIST);
    }

    /**
     * Captured events of one class.
     *
     * @param \phpunit_event_sink $sink Event sink.
     * @param string $class Event class.
     * @return \core\event\base[]
     */
    private function of_type(\phpunit_event_sink $sink, string $class): array {
        return array_filter($sink->get_events(), fn($event) => $event instanceof $class);
    }
}
