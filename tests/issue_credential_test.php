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
 * Unit tests for the task that requests a credential.
 *
 * @package    local_credentium
 * @category   test
 * @copyright  2026 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium;

use local_credentium\event\credential_issued;
use local_credentium\local\approval;
use local_credentium\local\claimable;
use local_credentium\task\issue_credential;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/credentium/lib.php');
require_once($CFG->libdir . '/filelib.php');

/**
 * Tests for {@see \local_credentium\task\issue_credential}.
 *
 * @covers \local_credentium\task\issue_credential
 */
final class issue_credential_test extends \advanced_testcase {
    /** @var \stdClass Course with a template configured. */
    private \stdClass $course;
    /** @var \stdClass Learner who completed it. */
    private \stdClass $user;

    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->preventResetByRollback();
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        set_config('apiurl', 'https://api.example.invalid/api', 'local_credentium');
        set_config('apikey', 'pub.key', 'local_credentium');

        $this->course = $this->getDataGenerator()->create_course(['fullname' => 'Safety training']);
        $this->user = $this->getDataGenerator()->create_user();
        local_credentium_save_course_config((object) [
            'courseid' => $this->course->id,
            'enabled' => 1,
            'templateid' => 'tmpl-1',
            'sendgrade' => 0,
            'inherit_category' => 1,
        ]);
    }

    public function test_without_approval_the_credential_is_issued_at_once(): void {
        global $DB;
        $issuance = $this->issuance();
        \curl::mock_response(json_encode(['status' => 'processing', 'issueRequestId' => 'rq-1']));
        $messages = $this->redirectMessages();
        $events = $this->redirectEvents();

        $this->run_task($issuance);

        $stored = $this->reload($issuance);
        $this->assertSame('issued', $stored->status);
        $this->assertSame('rq-1', $stored->credentialid);
        $this->assertGreaterThan(0, $stored->timeissued);
        $this->assertGreaterThan(0, $stored->timesubmitted);
        $this->assertCount(1, $this->issued_events($events));
        $this->assertSame(
            [get_string('notification:credentialissued_subject', 'local_credentium')],
            array_map(fn($message) => $message->subject, $messages->get_messages())
        );
        $this->assertSame(0, $DB->count_records(claimable::TABLE), 'Tracking starts with the next status check.');
    }

    public function test_a_request_that_waits_for_approval_is_not_called_issued(): void {
        $issuance = $this->issuance();
        \curl::mock_response($this->waiting_answer('rq-1'));
        $messages = $this->redirectMessages();
        $events = $this->redirectEvents();

        $this->run_task($issuance);

        $stored = $this->reload($issuance);
        $this->assertSame(approval::ISSUANCE_AWAITING, $stored->status);
        $this->assertSame('rq-1', $stored->credentialid);
        $this->assertEmpty($stored->timeissued);
        $this->assertGreaterThan(0, $stored->timesubmitted);
        $this->assertCount(0, $this->issued_events($events));

        $sent = $messages->get_messages();
        $this->assertCount(1, $sent);
        $this->assertSame(get_string('notification:awaitingapproval_subject', 'local_credentium'), $sent[0]->subject);
        $this->assertStringContainsString('Safety training', $sent[0]->fullmessage);

        $rows = claimable::list_for_user((int) $this->user->id);
        $this->assertCount(1, $rows);
        $this->assertSame(approval::ISSUANCE_AWAITING, claimable::display_status(reset($rows)));
    }

    /**
     * A request that is with an approver, or was refused, is not submitted by the task.
     *
     * @param string $status Issuance status.
     * @dataProvider not_submitted_provider
     */
    public function test_it_is_not_submitted_again(string $status): void {
        $issuance = $this->issuance($status);

        // No canned answer: a call would fail and leave the issuance "retrying".
        $output = $this->run_task($issuance);

        $this->assertEquals($issuance, $this->reload($issuance));
        $this->assertStringContainsString('not submitting it again', $output);
    }

    /**
     * Issuance statuses the task must leave alone.
     *
     * @return array
     */
    public static function not_submitted_provider(): array {
        return [
            'waiting' => [approval::ISSUANCE_AWAITING],
            'rejected' => [approval::ISSUANCE_REJECTED],
            'expired' => [approval::ISSUANCE_EXPIRED],
        ];
    }

    public function test_a_failure_after_acceptance_does_not_request_a_second_credential(): void {
        global $DB;
        $issuance = $this->issuance();
        \curl::mock_response($this->waiting_answer('rq-1'));
        $task = new class extends issue_credential {
            /**
             * Stand in for a messaging failure.
             *
             * @param \stdClass $user The user object.
             * @param \stdClass $course The course object.
             * @param string $stringkey Language string of the body.
             */
            protected function send_notification($user, $course, string $stringkey) {
                throw new \moodle_exception('error');
            }
        };

        try {
            $this->run_task($issuance, $task);
            $this->fail('The follow-up was expected to fail.');
        } catch (\moodle_exception $e) {
            $this->assertSame(approval::ISSUANCE_AWAITING, $this->reload($issuance)->status);
        }

        // Moodle runs a failed adhoc task again; that must not reach Credentium.
        $this->run_task($issuance);
        $this->assertSame('rq-1', $this->reload($issuance)->credentialid);
        $this->assertSame(approval::ISSUANCE_AWAITING, $this->reload($issuance)->status);
        $this->assertSame(0, $DB->count_records('task_adhoc', ['component' => 'local_credentium']));
    }

    public function test_sending_again_replaces_the_refused_request(): void {
        $issuance = $this->issuance();
        \curl::mock_response($this->waiting_answer('rq-1'));
        $this->run_task($issuance);
        $rows = claimable::list_for_user((int) $this->user->id);
        claimable::apply_snapshot(reset($rows), (object) [
            'status' => 'failed',
            'approval' => (object) ['state' => approval::REJECTED, 'expires' => time() + DAYSECS],
        ]);
        $this->assertSame(approval::ISSUANCE_REJECTED, $this->reload($issuance)->status);

        $this->set_status($issuance, 'pending');
        \curl::mock_response($this->waiting_answer('rq-2'));
        $this->run_task($issuance);

        $rows = claimable::list_for_user((int) $this->user->id);
        $this->assertSame(['rq-2'], array_values(array_column($rows, 'credentialkey')));
    }

    public function test_a_new_request_replaces_the_settled_one_of_an_earlier_completion(): void {
        global $DB;
        $first = $this->issuance();
        \curl::mock_response($this->waiting_answer('rq-1'));
        $this->run_task($first);
        // Two months later.
        $deadline = time() - 40 * DAYSECS;
        $DB->set_field(claimable::TABLE, 'approvalexpires', $deadline, ['credentialkey' => 'rq-1']);
        $rows = claimable::list_for_user((int) $this->user->id);
        claimable::apply_snapshot(reset($rows), (object) [
            'status' => 'failed',
            'approval' => (object) ['state' => approval::EXPIRED, 'expires' => $deadline],
        ]);

        // The learner completes the course again: another issuance, another request.
        \curl::mock_response($this->waiting_answer('rq-2'));
        $this->run_task($this->issuance());

        $rows = claimable::list_for_user((int) $this->user->id);
        $this->assertSame(['rq-2'], array_values(array_column($rows, 'credentialkey')));
    }

    public function test_waiting_for_the_grade_survives_the_end_of_the_task(): void {
        global $DB;
        $DB->set_field('local_credentium_course_config', 'sendgrade', 1, ['courseid' => $this->course->id]);
        $issuance = $this->issuance();
        issue_credential::queue((int) $issuance->id);

        // No grade yet. Moodle deletes the row of a finished task, so the next attempt must
        // not be stored in it, however many times this repeats.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            ob_start();
            $this->runAdhocTasks(issue_credential::class);
            ob_end_clean();
            $this->assertSame('retrying', $this->reload($issuance)->status);
            $this->assertSame(1, $DB->count_records('task_adhoc', ['component' => 'local_credentium']), "After $attempt");
        }
    }

    public function test_an_issuance_never_has_two_tasks_waiting(): void {
        global $DB;
        $issuance = $this->issuance();
        issue_credential::queue((int) $issuance->id, HOURSECS);

        ob_start();
        (new \local_credentium\task\process_pending_credentials())->execute();
        (new \local_credentium\task\process_pending_credentials())->execute();
        ob_end_clean();
        $this->assertSame(1, $DB->count_records('task_adhoc', ['component' => 'local_credentium']));

        // Asking for it now brings the waiting task forward.
        issue_credential::queue((int) $issuance->id);
        $tasks = $DB->get_records('task_adhoc', ['component' => 'local_credentium']);
        $this->assertCount(1, $tasks);
        $this->assertLessThanOrEqual(time(), reset($tasks)->nextruntime);
    }

    public function test_a_lost_task_is_replaced(): void {
        global $DB;
        $recent = $this->issuance('retrying');
        $this->issuance('retrying', ['timemodified' => time() - 30 * DAYSECS]);
        $this->issuance('failed');

        ob_start();
        (new \local_credentium\task\process_pending_credentials())->execute();
        ob_end_clean();

        // One that nobody looked at for weeks is left to an administrator.
        $this->assertSame([(int) $recent->id], array_keys(issue_credential::queued()));
    }

    public function test_two_runners_do_not_work_on_the_same_issuance(): void {
        global $CFG;
        // PostgreSQL and MySQL hand the same lock to the same connection twice; this one is
        // refused within one process too, as it would be between two.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $issuance = $this->issuance();
        $factory = \core\lock\lock_config::get_lock_factory('local_credentium');
        $lock = $factory->get_lock('issuance_' . $issuance->id, 0);

        // No canned answer: reaching Credentium would change the issuance.
        $output = $this->run_task($issuance);
        $lock->release();

        $this->assertStringContainsString('already being processed', $output);
        $this->assertEquals($issuance, $this->reload($issuance));
    }

    public function test_the_rate_limit_counts_requests_not_approvals(): void {
        $this->limit_category(2);
        // Submitted yesterday, approved a moment ago: not a reason to hold anything back.
        for ($i = 0; $i < 5; $i++) {
            $this->issuance('issued', ['timesubmitted' => time() - DAYSECS, 'timeissued' => time()]);
        }
        $first = $this->issuance();
        \curl::mock_response($this->waiting_answer('rq-1'));
        $this->run_task($first);
        $this->assertSame(approval::ISSUANCE_AWAITING, $this->reload($first)->status);

        // Waiting requests do count: they were sent within the hour.
        $this->issuance(approval::ISSUANCE_AWAITING, ['timesubmitted' => time() - 60]);
        $next = $this->issuance();
        $output = $this->run_task($next);

        $this->assertSame('pending', $this->reload($next)->status);
        $this->assertStringContainsString('Rate limit exceeded', $output);
    }

    /**
     * Configure the course's category with its own credentials and an hourly limit.
     *
     * @param int $limit Requests per hour.
     * @return void
     */
    private function limit_category(int $limit): void {
        set_config('categorymode', 1, 'local_credentium');
        local_credentium_save_category_config((object) [
            'categoryid' => $this->course->category,
            'enabled' => 1,
            'apiurl' => 'https://api.example.invalid/api',
            'apikey' => 'pub.key',
            'paused' => 0,
            'ratelimit' => $limit,
        ]);
    }

    /**
     * Create an issuance for the learner.
     *
     * @param string $status Issuance status.
     * @param array $extra Further field values.
     * @return \stdClass
     */
    private function issuance(string $status = 'pending', array $extra = []): \stdClass {
        global $DB;
        $id = $DB->insert_record('local_credentium_issuances', (object) ($extra + [
            'userid' => $this->user->id,
            'courseid' => $this->course->id,
            'categoryid' => $this->course->category,
            'templateid' => 'tmpl-1',
            'status' => $status,
            'attempts' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]));
        return $DB->get_record('local_credentium_issuances', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Credentium's answer to a request that has to be approved first.
     *
     * @param string $key issueRequestId.
     * @return string
     */
    private function waiting_answer(string $key): string {
        return json_encode([
            'status' => 'processing',
            'issueRequestId' => $key,
            'approval' => [
                'state' => 'pending',
                'requestedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 14 * DAYSECS),
                'decidedAt' => null,
            ],
        ]);
    }

    /**
     * Run the task for one issuance and return what it printed.
     *
     * @param \stdClass $issuance Issuance to process.
     * @param issue_credential|null $task Task to run instead of the real one.
     * @return string
     */
    private function run_task(\stdClass $issuance, ?issue_credential $task = null): string {
        $task ??= new issue_credential();
        $task->set_custom_data(['issuanceid' => $issuance->id]);
        ob_start();
        try {
            $task->execute();
        } finally {
            $output = ob_get_clean();
        }
        return $output;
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
     * Set the status of an issuance, as the report's retry does.
     *
     * @param \stdClass $issuance Issuance record.
     * @param string $status New status.
     * @return void
     */
    private function set_status(\stdClass $issuance, string $status): void {
        global $DB;
        $DB->set_field('local_credentium_issuances', 'status', $status, ['id' => $issuance->id]);
    }

    /**
     * The credential_issued events captured so far.
     *
     * @param \phpunit_event_sink $sink Event sink.
     * @return \core\event\base[]
     */
    private function issued_events(\phpunit_event_sink $sink): array {
        return array_filter($sink->get_events(), fn($event) => $event instanceof credential_issued);
    }
}
