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

    public function test_a_retry_joins_a_task_that_is_already_waiting(): void {
        global $DB;
        $issuance = $this->issuance();
        $other = $this->issuance();
        // Queued twice by an earlier version.
        issue_credential::insert_task((int) $issuance->id, 0);
        issue_credential::insert_task((int) $other->id, 0);

        // An administrator runs it by hand, and Credentium cannot be reached.
        $this->run_task($issuance, $this->answering(0, ''));

        $tasks = $DB->get_records('task_adhoc', ['component' => 'local_credentium']);
        $this->assertCount(2, $tasks);
        $this->assertGreaterThan(time(), $tasks[issue_credential::queued()[$issuance->id]]->nextruntime);
        $this->assertLessThanOrEqual(time(), $tasks[issue_credential::queued()[$other->id]]->nextruntime);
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

    public function test_sending_again_is_not_left_to_a_task_that_gave_up(): void {
        global $DB;
        $issuance = $this->issuance('failed');
        issue_credential::insert_task((int) $issuance->id, 0);
        // Moodle keeps such a record for weeks, but does not run it any more.
        $DB->set_field('task_adhoc', 'attemptsavailable', 0, ['component' => 'local_credentium']);

        $this->assertTrue(issue_credential::resend((int) $issuance->id));

        $this->assertTrue($DB->record_exists_select(
            'task_adhoc',
            'component = :component AND attemptsavailable > 0',
            ['component' => 'local_credentium']
        ));
    }

    public function test_sending_again_does_not_wait_for_the_task_of_a_dead_process(): void {
        global $DB;
        $issuance = $this->issuance('failed');
        issue_credential::insert_task((int) $issuance->id, 0);
        // Moodle releases it only after an hour; one that is alive deletes it when it ends.
        $DB->set_field('task_adhoc', 'timestarted', time(), ['component' => 'local_credentium']);

        issue_credential::resend((int) $issuance->id);

        $this->assertTrue($DB->record_exists_select(
            'task_adhoc',
            'component = :component AND timestarted IS NULL',
            ['component' => 'local_credentium']
        ));
    }

    public function test_a_process_that_died_while_sending_does_not_lead_to_a_second_request(): void {
        global $DB;
        $issuance = $this->issuance();
        $task = $this->answering(202, json_encode([
            'status' => 'processing',
            // Longer than the column: the answer arrives, but storing it fails.
            'issueRequestId' => str_repeat('x', 300),
        ]));
        try {
            $this->run_task($issuance, $task);
            $this->fail('Storing the answer was expected to fail.');
        } catch (\dml_exception $e) {
            $this->assertSame('pending', $this->reload($issuance)->status);
        }

        $again = $this->answering(202, json_encode(['status' => 'processing', 'issueRequestId' => 'rq-2']));
        $this->run_task($issuance, $again);

        $this->assertCount(0, $again->calls);
        $failed = $this->reload($issuance);
        $this->assertSame(['failed', approval::ERROR_UNANSWERED], [$failed->status, $failed->errorcode]);
        $this->assertTrue(approval::resend_is_risky($failed));

        // An administrator who has looked in Credentium may still send it.
        issue_credential::resend((int) $issuance->id, false);
        $this->run_task($issuance, $again);
        $this->assertSame('rq-2', $this->reload($issuance)->credentialid);
        $this->assertNull($this->reload($issuance)->errorcode);
    }

    public function test_a_refused_request_is_not_taken_for_an_unanswered_one(): void {
        $issuance = $this->issuance();
        $this->run_task($issuance, $this->answering(500, 'Internal error'));

        $this->assertSame('API_ERROR', $this->reload($issuance)->errorcode);
        $this->assertFalse(approval::is_unanswered($this->reload($issuance)));
    }

    public function test_a_retry_survives_a_long_time_with_the_plugin_off(): void {
        $issuance = $this->issuance('retrying', ['timemodified' => time() - 30 * DAYSECS]);
        set_config('enabled', 0, 'local_credentium');
        $this->run_task($issuance);
        set_config('enabled', 1, 'local_credentium');

        ob_start();
        (new \local_credentium\task\process_pending_credentials())->execute();
        ob_end_clean();

        $this->assertArrayHasKey($issuance->id, issue_credential::queued());
    }

    public function test_a_running_task_runner_notices_changed_settings(): void {
        global $DB;
        $issuance = $this->issuance();
        $this->assertNotEmpty(get_config('local_credentium', 'enabled'));
        // Another process switches the plugin off: this one only has the database to learn from.
        $DB->set_field('config_plugins', 'value', '0', ['plugin' => 'local_credentium', 'name' => 'enabled']);

        $task = $this->answering(202, json_encode(['status' => 'processing', 'issueRequestId' => 'rq-1']));
        $this->run_task($issuance, $task);

        $this->assertCount(0, $task->calls);
    }

    public function test_tasks_piled_up_for_a_paused_category_become_one(): void {
        global $DB;
        $this->limit_category(0, 1);
        $issuance = $this->issuance();
        for ($i = 0; $i < 5; $i++) {
            issue_credential::insert_task((int) $issuance->id, 0);
        }

        ob_start();
        $this->runAdhocTasks(issue_credential::class);
        ob_end_clean();

        $this->assertSame(1, $DB->count_records('task_adhoc', ['component' => 'local_credentium']));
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

    public function test_a_paused_category_holds_its_credentials(): void {
        global $DB;
        $this->limit_category(0, 1);
        \core\event\course_completed::create([
            'objectid' => $this->course->id,
            'relateduserid' => $this->user->id,
            'context' => \context_course::instance($this->course->id),
            'courseid' => $this->course->id,
            'other' => ['relateduserid' => $this->user->id],
        ])->trigger();
        $issuance = $DB->get_record('local_credentium_issuances', ['userid' => $this->user->id], '*', MUST_EXIST);

        $this->run_task($issuance);
        $this->assertSame('pending', $this->reload($issuance)->status);
        $this->assertArrayHasKey($issuance->id, issue_credential::queued());
    }

    public function test_waiting_for_the_grade_does_not_use_up_the_attempts_at_credentium(): void {
        // The grade took five attempts. One network error later it must still be tried again.
        $issuance = $this->issuance('retrying', ['attempts' => 5]);
        $failing = $this->answering(0, '');

        $this->run_task($issuance, $failing);
        $this->assertSame('retrying', $this->reload($issuance)->status);

        $this->assertSame('failed', $this->run_queued_until_settled($issuance, $failing));
        $this->assertCount(3, $failing->calls);
    }

    /**
     * When it is not known whether Credentium has the request, a person has to look.
     *
     * @param int $httpcode HTTP code, 0 for none.
     * @param int $sent Bytes of the request that were sent.
     * @param bool $unknown Whether Credentium may have accepted it.
     * @dataProvider unanswered_provider
     */
    public function test_a_request_without_an_answer_is_not_repeated(int $httpcode, int $sent, bool $unknown): void {
        $issuance = $this->issuance();

        $this->run_task($issuance, $this->answering($httpcode, '', $sent));

        $stored = $this->reload($issuance);
        $this->assertSame($unknown ? 'failed' : 'retrying', $stored->status);
        $this->assertSame($unknown, approval::resend_is_risky($stored));
        $this->assertTrue(approval::blocks_new_request($stored));
        $this->assertSame($unknown, issue_credential::queued() === []);
    }

    /**
     * How a request can end without a usable answer.
     *
     * @return array
     */
    public static function unanswered_provider(): array {
        return [
            'no connection' => [0, 0, false],
            'timed out after it was sent' => [0, 180, true],
            'the gateway timed out' => [504, 180, true],
            'refused by a busy server' => [503, 180, false],
        ];
    }

    public function test_sending_again_starts_over_with_the_present_template(): void {
        global $DB;
        $issuance = $this->issuance('failed', ['attempts' => 3, 'errorcode' => 'API_ERROR', 'errormessage' => 'No such template']);
        $DB->set_field('local_credentium_course_config', 'templateid', 'tmpl-2', ['courseid' => $this->course->id]);

        $this->assertTrue(issue_credential::resend((int) $issuance->id));
        $this->assertTrue(issue_credential::resend((int) $issuance->id), 'Asking twice is harmless.');

        $stored = $this->reload($issuance);
        $this->assertSame(['pending', '0', 'tmpl-2'], [$stored->status, (string) $stored->attempts, $stored->templateid]);
        $this->assertNull($stored->errorcode);
        $this->assertSame(1, $DB->count_records('task_adhoc', ['component' => 'local_credentium']));
    }

    public function test_a_request_nobody_can_ask_about_can_be_replaced(): void {
        global $DB;
        $issuance = $this->issuance();
        \curl::mock_response($this->waiting_answer('rq-1'));
        $this->run_task($issuance);
        $this->assertFalse(issue_credential::resend((int) $issuance->id), 'It is with an approver.');

        // The API key was replaced by one of another organisation; no answer since.
        $DB->set_field(claimable::TABLE, 'approvalexpires', time() - 40 * DAYSECS, ['credentialkey' => 'rq-1']);
        $this->assertTrue(issue_credential::resend((int) $issuance->id));
        \curl::mock_response($this->waiting_answer('rq-2'));
        $this->run_task($issuance);

        $rows = claimable::list_for_user((int) $this->user->id);
        $this->assertSame(['rq-2'], array_values(array_column($rows, 'credentialkey')));
    }

    public function test_a_credential_issued_in_the_meantime_is_not_sent_again(): void {
        $issuance = $this->issuance('issued', ['credentialid' => 'rq-1']);

        $this->assertFalse(issue_credential::resend((int) $issuance->id));
        $this->assertEquals($issuance, $this->reload($issuance));
    }

    public function test_the_grade_sent_is_the_recalculated_one(): void {
        global $DB, $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $DB->set_field('local_credentium_course_config', 'sendgrade', 1, ['courseid' => $this->course->id]);
        $item = new \grade_item($this->getDataGenerator()->create_grade_item(['courseid' => $this->course->id]), false);
        $item->update_final_grade($this->user->id, 40, 'test');
        grade_regrade_final_grades($this->course->id);

        // Something else in the course changed, so the totals are due for all. Then the last
        // grade came in: Moodle stores it, but leaves the total at 40 until then.
        \grade_item::fetch_course_item($this->course->id)->force_regrading();
        $DB->set_field('grade_grades', 'finalgrade', 95, ['itemid' => $item->id, 'userid' => $this->user->id]);
        $DB->set_field('grade_grades', 'rawgrade', 95, ['itemid' => $item->id, 'userid' => $this->user->id]);

        $task = $this->answering(202, json_encode(['status' => 'processing', 'issueRequestId' => 'rq-1']));
        $this->run_task($this->issuance('pending', ['timecompleted' => time()]), $task);

        $this->assertSame('95', json_decode($task->calls[0])->grade);
    }

    public function test_an_unreadable_acceptance_is_not_repeated(): void {
        foreach (['', '{"status":"processing"}', '<html>'] as $body) {
            $issuance = $this->issuance();
            $this->run_task($issuance, $this->answering(202, $body));
            $this->assertSame('failed', $this->reload($issuance)->status, $body);
            $this->assertTrue(approval::resend_is_risky($this->reload($issuance)), $body);
        }
    }

    public function test_the_learner_is_written_to_in_their_language(): void {
        global $DB;
        $this->install_polish();
        $DB->set_field('user', 'lang', 'pl', ['id' => $this->user->id]);
        $messages = $this->redirectMessages();
        \curl::mock_response(json_encode(['status' => 'processing', 'issueRequestId' => 'rq-1']));

        $this->run_task($this->issuance());

        $expected = get_string_manager()->get_string('notification:credentialissued_subject', 'local_credentium', null, 'pl');
        $this->assertNotSame(get_string('notification:credentialissued_subject', 'local_credentium'), $expected);
        $this->assertSame($expected, $messages->get_messages()[0]->subject);
    }

    public function test_nothing_is_sent_while_the_plugin_is_off(): void {
        $issuance = $this->issuance();
        set_config('enabled', 0, 'local_credentium');
        $task = $this->answering(0, '');

        $this->run_task($issuance, $task);

        $this->assertCount(0, $task->calls);
        $this->assertEquals($issuance, $this->reload($issuance));
    }

    public function test_the_credentials_in_use_are_recorded(): void {
        global $DB;
        // The course moved to another category between the completion and the request.
        $issuance = $this->issuance('pending', ['categoryid' => null]);
        $this->limit_category(0);
        \curl::mock_response(json_encode(['status' => 'processing', 'issueRequestId' => 'rq-1']));

        $this->run_task($issuance);

        $issued = $this->reload($issuance);
        $this->assertEquals($this->course->category, $issued->categoryid);
        $this->assertEquals($this->course->category, $issued->keycategoryid);
        claimable::record_candidate((int) $issued->userid, 'rq-1', (int) $issued->id, (int) $issued->courseid);
        $this->assertEquals(
            $this->course->category,
            $DB->get_field(claimable::TABLE, 'keycategoryid', ['credentialkey' => 'rq-1'])
        );

        // A category on the global credentials: its own ones may come later, and belong to
        // another organisation.
        \local_credentium\local\settings::save_category(
            (int) $this->course->category,
            (object) ['state' => 'on', 'credentialsource' => 'global']
        );
        $issuance = $this->issuance();
        \curl::mock_response(json_encode(['status' => 'processing', 'issueRequestId' => 'rq-2']));
        $this->run_task($issuance);
        $this->assertEquals($this->course->category, $this->reload($issuance)->categoryid);
        $this->assertEquals(0, $this->reload($issuance)->keycategoryid);
        $this->assertNotNull($this->reload($issuance)->keycategoryid);
    }

    public function test_a_deleted_course_ends_the_issuance(): void {
        $issuance = $this->issuance();
        delete_course($this->course, false);
        \context_helper::reset_caches();

        $this->run_task($issuance);

        $this->assertSame('failed', $this->reload($issuance)->status);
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
     * @param int $limit Requests per hour, 0 for no limit.
     * @param int $paused Whether issuing is paused.
     * @return void
     */
    private function limit_category(int $limit, int $paused = 0): void {
        set_config('categorymode', 1, 'local_credentium');
        local_credentium_save_category_config((object) [
            'categoryid' => $this->course->category,
            'enabled' => 1,
            'apiurl' => 'https://api.example.invalid/api',
            'apikey' => 'pub.key',
            'paused' => $paused,
            'ratelimit' => $limit ?: null,
        ]);
    }

    /**
     * A task for which Credentium always answers the same.
     *
     * @param int $httpcode HTTP code, 0 for none.
     * @param string $body Response body.
     * @param int $sent Bytes of the request that were sent.
     * @return issue_credential
     */
    private function answering(int $httpcode, string $body, int $sent = 0): issue_credential {
        $task = new class extends issue_credential {
            /** @var array The answer. */
            public array $answer = [];
            /** @var \ArrayObject Bodies of the requests made. */
            public \ArrayObject $calls;

            /**
             * Client that does not reach the network.
             *
             * @param \stdClass $courseconfig Resolved course configuration.
             * @return \local_credentium\api\client
             */
            protected function create_client(\stdClass $courseconfig): \local_credentium\api\client {
                $client = new class ($courseconfig->apiurl, $courseconfig->apikey) extends \local_credentium\api\client {
                    /** @var array The answer. */
                    public array $answer = [];
                    /** @var \ArrayObject Bodies of the requests made. */
                    public \ArrayObject $calls;

                    /**
                     * Record the request and return the canned answer.
                     *
                     * @param string $method HTTP method.
                     * @param string $url Request URL.
                     * @param string[] $headers Request headers.
                     * @param string|null $body Request body.
                     * @return array [http_code, response_body, curl_info]
                     */
                    protected function raw_request(string $method, string $url, array $headers, ?string $body): array {
                        $this->calls[] = $body;
                        return $this->answer;
                    }
                };
                $client->answer = $this->answer;
                $client->calls = $this->calls;
                return $client;
            }
        };
        $task->answer = [$httpcode, $body, ['size_upload' => $sent]];
        $task->calls = new \ArrayObject();
        return $task;
    }

    /**
     * Run the task again for as long as it schedules another attempt.
     *
     * @param \stdClass $issuance Issuance to process.
     * @param issue_credential $task Task to run.
     * @return string The final status.
     */
    private function run_queued_until_settled(\stdClass $issuance, issue_credential $task): string {
        global $DB;
        for ($i = 0; $i < 10 && $queued = issue_credential::queued(); $i++) {
            $data = json_decode($DB->get_field('task_adhoc', 'customdata', ['id' => $queued[$issuance->id]]));
            $DB->delete_records('task_adhoc', ['id' => $queued[$issuance->id]]);
            $this->run_task($issuance, $task, (array) $data);
        }
        return $this->reload($issuance)->status;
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
     * @param array $data Further custom data.
     * @return string
     */
    private function run_task(\stdClass $issuance, ?issue_credential $task = null, array $data = []): string {
        $task ??= new issue_credential();
        $task->set_custom_data($data + ['issuanceid' => $issuance->id]);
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
