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
 * Unit tests for the status sync scheduled task.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium;

use local_credentium\api\claim_client as apiclient;
use local_credentium\local\approval;
use local_credentium\local\claimable;

/**
 * Tests for {@see \local_credentium\task\sync_claim_status}.
 *
 * @covers \local_credentium\task\sync_claim_status
 */
final class sync_claim_status_test extends \advanced_testcase {
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
    }

    public function test_execute_discovers_candidates_and_applies_remote_status(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $u1 = $this->getDataGenerator()->create_user();
        $u2 = $this->getDataGenerator()->create_user();

        $task = $this->make_task(
            [
                (object) ['id' => 1, 'userid' => $u1->id, 'courseid' => null, 'credentialid' => 'rq-1'],
                (object) ['id' => 2, 'userid' => $u2->id, 'courseid' => null, 'credentialid' => 'rq-2'],
            ],
            ['rq-1' => 'issued', 'rq-2' => 'claimed']
        );

        $this->run_task($task);

        // Credential rq-1 is issued => banner-worthy for u1.
        $this->assertSame(1, claimable::count_for_user($u1->id));
        // Credential rq-2 is claimed => nothing left for u2 to claim, though it stays
        // on their page with a "View in wallet" action.
        $this->assertSame(0, claimable::count_for_user($u2->id));
        $this->assertCount(1, claimable::list_for_user($u2->id));
    }

    public function test_the_sync_stores_the_credential_id_the_api_reports(): void {
        global $DB;
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();

        $this->run_task($this->make_task(
            [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']],
            ['rq-1' => 'claimed'],
            ['rq-1' => 'cred-1']
        ));

        // Stored for traceability: it names the credential itself, not the request we
        // poll with, so a support query can be tied to Credentium's own records.
        $row = $DB->get_record(claimable::TABLE, ['credentialkey' => 'rq-1'], '*', MUST_EXIST);
        $this->assertSame('cred-1', $row->credentialid);
    }

    public function test_execute_is_a_noop_when_disabled(): void {
        global $DB;
        set_config('claimenabled', 0, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();

        $task = $this->make_task(
            [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']],
            ['rq-1' => 'issued']
        );

        $this->run_task($task);

        $this->assertSame(0, $DB->count_records(claimable::TABLE), 'Nothing should be tracked while disabled.');
    }

    public function test_second_run_is_idempotent(): void {
        global $DB;
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();
        $source = [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']];

        $this->run_task($this->make_task($source, ['rq-1' => 'issued']));
        $this->run_task($this->make_task($source, ['rq-1' => 'issued']));

        $this->assertSame(1, $DB->count_records(claimable::TABLE), 'Re-running must not duplicate rows.');
        $this->assertSame(1, claimable::count_for_user($u->id));
    }

    public function test_unrecognised_identifiers_are_recorded_for_the_admin_report(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();

        // Credentium knows nothing about rq-1 — e.g. the key belongs to another org.
        $task = $this->make_task(
            [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']],
            []
        );

        $this->run_task($task);

        $this->assertSame('ok', get_config('local_credentium', 'claimlastrunresult'));
        $this->assertSame('1', get_config('local_credentium', 'claimlastrunpolled'));
        $this->assertSame('0', get_config('local_credentium', 'claimlastrunupdated'));
        $this->assertSame(
            '1',
            get_config('local_credentium', 'claimlastrununmatched'),
            'A credential the API does not recognise must be reported, not silently ignored.'
        );
    }

    public function test_failed_notification_is_counted_for_the_report(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        // A suspended learner cannot be messaged, so the notification "fails" — the
        // report must count it rather than let it vanish.
        $u = $this->getDataGenerator()->create_user(['suspended' => 1]);

        $this->run_task($this->make_task(
            [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']],
            ['rq-1' => 'issued']
        ));

        $this->assertSame('0', get_config('local_credentium', 'claimlastrunnotified'));
        $this->assertSame('1', get_config('local_credentium', 'claimlastrunnotifyfailed'));
    }

    public function test_disabled_run_is_recorded(): void {
        set_config('claimenabled', 0, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();

        $this->run_task($this->make_task(
            [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']],
            ['rq-1' => 'issued']
        ));

        $this->assertSame('disabled', get_config('local_credentium', 'claimlastrunresult'));
        $this->assertNotEmpty(get_config('local_credentium', 'claimlastrun'));
    }

    /**
     * A credential whose course/category resolves to no usable API credentials at all
     * (e.g. category mode with no global fallback) must still be stamped as checked.
     *
     * Without this, it would keep timechecked = 0 forever and, since polling is ordered
     * by timechecked ASC, permanently occupy the head of the queue on every run.
     */
    public function test_unresolvable_credentials_do_not_starve_the_poll_queue(): void {
        global $DB;
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        set_config('categorymode', 1, 'local_credentium');
        set_config('apiurl', '', 'local_credentium');
        set_config('apikey', '', 'local_credentium');

        $course = $this->getDataGenerator()->create_course();
        $u = $this->getDataGenerator()->create_user();

        // No client is injected: this exercises the real claim_config resolution,
        // which must fail to find any usable credentials for this course.
        $task = new class extends \local_credentium\task\sync_claim_status {
            /** @var \stdClass[] */
            public array $source = [];

            /**
             * Return the canned source issuances (bounded by the limit).
             *
             * @param int $limit Maximum rows.
             * @return \stdClass[]
             */
            protected function fetch_source_issuances(int $limit): array {
                return array_slice($this->source, 0, $limit);
            }
        };
        $task->source = [
            (object) ['id' => 1, 'userid' => $u->id, 'courseid' => (int) $course->id, 'credentialid' => 'rq-1'],
        ];

        $this->run_task($task);

        $row = $DB->get_record(claimable::TABLE, ['credentialkey' => 'rq-1'], '*', MUST_EXIST);
        $this->assertGreaterThan(
            0,
            $row->timechecked,
            'An unresolvable credential must still be stamped as checked, or it would starve the poll queue.'
        );
        $this->assertSame('1', get_config('local_credentium', 'claimlastrununresolved'));
    }

    public function test_an_api_outage_is_not_blamed_on_the_identifiers(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();

        $task = $this->make_failing_task(
            [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']],
            500
        );

        $this->run_task($task);

        // An unanswered call and an id Credentium does not recognise both leave the
        // status missing, but only the latter means "check your API key". Counting an
        // outage as unmatched sent admins looking in entirely the wrong place.
        $this->assertSame('error', get_config('local_credentium', 'claimlastrunresult'));
        $this->assertSame('0', get_config('local_credentium', 'claimlastrununmatched'));
        $this->assertSame('1', get_config('local_credentium', 'claimlastrununanswered'));
        $this->assertSame(
            \local_credentium\api\claim_client::FAIL_SERVER,
            get_config('local_credentium', 'claimlastrunerrorkind'),
            'The report can only advise on a failure it has classified.'
        );
    }

    public function test_an_unreachable_api_is_recorded_as_a_network_failure(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();

        $task = $this->make_failing_task(
            [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']],
            0
        );

        $this->run_task($task);

        $this->assertSame(
            \local_credentium\api\claim_client::FAIL_NETWORK,
            get_config('local_credentium', 'claimlastrunerrorkind'),
            'Advice to widen an API key must not be given when nothing was reachable.'
        );
    }

    public function test_a_failed_run_still_stamps_rows_so_the_queue_keeps_moving(): void {
        global $DB;
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();

        $this->run_task($this->make_failing_task(
            [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']],
            500
        ));

        $row = $DB->get_record(claimable::TABLE, ['credentialkey' => 'rq-1'], '*', MUST_EXIST);
        $this->assertGreaterThan(0, $row->timechecked);
        $this->assertSame(
            claimable::STATUS_PROCESSING,
            $row->remotestatus,
            'A failed poll must never invent a status.'
        );
    }

    public function test_a_dead_api_is_not_retried_once_per_category_key(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();

        // Three credentials that resolve to three different API keys, as a connector in
        // category mode produces. Without the degradation guard each one would pay a
        // full retry ladder against an API already known to be down.
        $courses = [
            $this->getDataGenerator()->create_course(),
            $this->getDataGenerator()->create_course(),
            $this->getDataGenerator()->create_course(),
        ];
        $source = [];
        foreach ($courses as $i => $course) {
            $source[] = (object) [
                'id' => $i + 1,
                'userid' => $u->id,
                'courseid' => (int) $course->id,
                'credentialid' => 'rq-' . ($i + 1),
            ];
        }

        $task = $this->make_failing_task($source, 500, true);

        $this->run_task($task);

        $this->assertSame(
            5,
            $task->countingclient->calls,
            'The first group may retry (3 calls); once the service has failed the rest get one attempt each.'
        );
        $this->assertSame('3', get_config('local_credentium', 'claimlastrununanswered'));
        $this->assertSame('0', get_config('local_credentium', 'claimlastrununmatched'));
    }

    public function test_a_rate_limit_is_not_mistaken_for_a_bad_request(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $u = $this->getDataGenerator()->create_user();

        $this->run_task($this->make_failing_task(
            [(object) ['id' => 1, 'userid' => $u->id, 'courseid' => null, 'credentialid' => 'rq-1']],
            429
        ));

        // Advice to "check for a plugin update" is useless for a rate limit; the admin
        // needs to hear that backing off is already happening.
        $this->assertSame(
            \local_credentium\api\claim_client::FAIL_BUSY,
            get_config('local_credentium', 'claimlastrunerrorkind')
        );
    }

    public function test_an_expired_request_is_followed_until_it_is_restored_and_issued(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $issuance = $this->waiting_issuance();
        $messages = $this->redirectMessages();

        $this->run_task($this->make_task([], ['rq-1' => 'failed'], [], ['rq-1' => ['expired', -1]]));
        $this->assertSame(approval::ISSUANCE_EXPIRED, $this->status_of($issuance));
        $this->assertSame(approval::ISSUANCE_EXPIRED, $this->shown_status($issuance));

        $this->run_task($this->make_task([], ['rq-1' => 'processing'], [], ['rq-1' => ['pending', 14]]));
        $this->assertSame(approval::ISSUANCE_AWAITING, $this->status_of($issuance));
        $this->assertSame(approval::ISSUANCE_AWAITING, $this->shown_status($issuance));
        $this->assertCount(0, $messages->get_messages(), 'Nothing so far is for the learner to act on.');

        $this->run_task($this->make_task([], ['rq-1' => 'issued'], [], ['rq-1' => ['approved', 14]]));
        $this->run_task($this->make_task([], ['rq-1' => 'issued'], [], ['rq-1' => ['approved', 14]]));
        $this->assertSame('issued', $this->status_of($issuance));
        $this->assertSame('issued', $this->shown_status($issuance));
        $this->assertCount(1, $messages->get_messages(), 'One "ready to claim" message.');
    }

    public function test_a_request_is_no_longer_polled_once_nothing_can_change(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $this->waiting_issuance();
        $this->run_task($this->make_task([], ['rq-1' => 'failed'], [], ['rq-1' => ['expired', -1]]));
        $this->assertCount(1, claimable::get_pollable());

        $this->run_task($this->make_task([], ['rq-1' => 'failed'], [], ['rq-1' => ['expired', -32]]));
        $this->assertCount(0, claimable::get_pollable(), 'It can no longer be restored.');

        $this->waiting_issuance('rq-2');
        $this->run_task($this->make_task([], ['rq-2' => 'failed'], [], ['rq-2' => ['rejected', 5]]));
        $this->assertCount(0, claimable::get_pollable(), 'A rejection is final.');
    }

    public function test_approvals_are_followed_with_the_claim_feature_off(): void {
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 0, 'local_credentium');
        $issuance = $this->waiting_issuance();
        $messages = $this->redirectMessages();

        $this->run_task($this->make_task([], ['rq-1' => 'issued'], [], ['rq-1' => ['approved', 14]]));

        $this->assertSame('issued', $this->status_of($issuance));
        $this->assertCount(0, $messages->get_messages(), 'Claim reminders are off.');

        // Nothing left to decide, so the next run goes back to doing nothing.
        $this->run_task($this->make_task([], []));
        $this->assertSame('disabled', get_config('local_credentium', 'claimlastrunresult'));
    }

    public function test_nothing_is_followed_while_the_plugin_is_off(): void {
        set_config('enabled', 0, 'local_credentium');
        set_config('claimenabled', 1, 'local_credentium');
        $issuance = $this->waiting_issuance();

        $this->run_task($this->make_task([], ['rq-1' => 'issued'], [], ['rq-1' => ['approved', 14]]));

        $this->assertSame(approval::ISSUANCE_AWAITING, $this->status_of($issuance));
    }

    public function test_a_waiting_request_that_is_not_tracked_yet_is_picked_up(): void {
        global $DB;
        set_config('enabled', 1, 'local_credentium');
        set_config('claimenabled', 0, 'local_credentium');
        $issuance = $this->waiting_issuance();
        $DB->delete_records(claimable::TABLE);
        $task = new \local_credentium\task\sync_claim_status();
        $template = $this->make_task([], ['rq-1' => 'failed'], [], ['rq-1' => ['rejected', 5]]);
        $client = (new \ReflectionProperty($template, 'client'))->getValue($template);
        $task->set_client($client);

        // The real discovery query, not the canned source.
        $this->run_task($task);

        $this->assertSame(1, $DB->count_records(claimable::TABLE));
        $this->assertSame(approval::ISSUANCE_REJECTED, $this->status_of($issuance));
    }

    /**
     * Create an issuance whose request waits for approval, its deadline just passed.
     *
     * @param string $key Credentium issueRequestId.
     * @return \stdClass
     */
    private function waiting_issuance(string $key = 'rq-1'): \stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $issuance = (object) [
            'userid' => $user->id,
            'courseid' => $course->id,
            'templateid' => 'tmpl-1',
            'credentialid' => $key,
            'status' => approval::ISSUANCE_AWAITING,
            'attempts' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ];
        $issuance->id = $DB->insert_record('local_credentium_issuances', $issuance);
        claimable::record_candidate(
            (int) $user->id,
            $key,
            $issuance->id,
            (int) $course->id,
            (object) ['state' => approval::PENDING, 'expires' => time() - 60]
        );
        return $issuance;
    }

    /**
     * The stored status of an issuance.
     *
     * @param \stdClass $issuance Issuance record.
     * @return string
     */
    private function status_of(\stdClass $issuance): string {
        global $DB;
        return $DB->get_field('local_credentium_issuances', 'status', ['id' => $issuance->id], MUST_EXIST);
    }

    /**
     * The status the learner's only credential is shown with.
     *
     * @param \stdClass $issuance Issuance record.
     * @return string
     */
    private function shown_status(\stdClass $issuance): string {
        $rows = claimable::list_for_user((int) $issuance->userid);
        $this->assertCount(1, $rows);
        return claimable::display_status(reset($rows));
    }

    /**
     * Build a sync task whose every API call fails with the given status.
     *
     * @param \stdClass[] $source Fake source issuances.
     * @param int $httpcode Status to answer with (0 means the call never completed).
     * @param bool $percourse Give each course its own credentials, as category mode does,
     *                        so the task polls one group per course instead of one overall.
     * @return \local_credentium\task\sync_claim_status
     */
    private function make_failing_task(array $source, int $httpcode, bool $percourse = false) {
        $client = new class ('https://api.example.com', 'pub.key', $httpcode) extends \local_credentium\api\claim_client {
            /** @var int Status every call answers with. */
            private int $httpcode;
            /** @var int How many HTTP calls were attempted. */
            public int $calls = 0;

            /**
             * Configure the client double with a canned failure.
             *
             * @param string $url Base URL.
             * @param string $key API key.
             * @param int $httpcode Status to answer with.
             */
            public function __construct($url, $key, int $httpcode) {
                parent::__construct($url, $key);
                $this->httpcode = $httpcode;
            }

            /**
             * Always fail, counting the attempts.
             *
             * @param string $method HTTP method.
             * @param string $url Request URL.
             * @param string[] $headers Request headers.
             * @param string|null $body Request body.
             * @return array [http_code, response_body, curl_info]
             */
            protected function raw_request(string $method, string $url, array $headers, ?string $body): array {
                $this->calls++;
                return [$this->httpcode, '', []];
            }

            /**
             * Do not really wait between the retries this test drives.
             *
             * @param int $seconds Seconds the client wanted to wait.
             * @return void
             */
            protected function backoff_sleep(int $seconds): void {
                return;
            }
        };

        $task = new class extends \local_credentium\task\sync_claim_status {
            /** @var \stdClass[] */
            public array $source = [];
            /** @var bool Whether each course resolves to its own credentials. */
            public bool $percourse = false;
            /** @var \local_credentium\api\claim_client|null The counting client double. */
            public $countingclient = null;

            /**
             * Return the canned source issuances (bounded by the limit).
             *
             * @param int $limit Maximum rows.
             * @return \stdClass[]
             */
            protected function fetch_source_issuances(int $limit): array {
                return array_slice($this->source, 0, $limit);
            }

            /**
             * Resolve credentials per course, so grouping can be exercised without the
             * connector plugin (whose category resolver a bare checkout may not have).
             *
             * @param \stdClass $row Tracking row.
             * @return \stdClass[]
             */
            protected function candidates(\stdClass $row): array {
                if (!$this->percourse) {
                    return parent::candidates($row);
                }
                $courseid = (int) ($row->courseid ?? 0);
                return [(object) ['apiurl' => 'https://api.example.com', 'apikey' => 'key-' . $courseid]];
            }
        };
        $task->source = $source;
        $task->percourse = $percourse;
        $task->countingclient = $client;
        $task->set_client($client);
        return $task;
    }

    /**
     * Which organisation issued a credential may not be known: the records of version 3.2 only
     * name the category that the course was in when it was completed.
     *
     * @param string $issuer Whose credential it is: a (by the record), b (course now) or global.
     * @param int $refused HTTP code for the keys that do not know it, 200 for an empty answer.
     * @param string[] $asked Keys that are asked about it, in this order.
     * @dataProvider unrecorded_issuer_provider
     */
    public function test_the_issuer_of_an_older_credential_is_found(string $issuer, int $refused, array $asked): void {
        global $DB;
        foreach (['enabled', 'claimenabled', 'categorymode'] as $name) {
            set_config($name, 1, 'local_credentium');
        }
        set_config('apiurl', 'https://api.example.com/api', 'local_credentium');
        local_credentium_set_global_apikey('global');
        $ids = ['global' => 0];
        foreach (['a', 'b'] as $name) {
            $ids[$name] = (int) $this->getDataGenerator()->create_category()->id;
            local_credentium_save_category_config((object) [
                'categoryid' => $ids[$name],
                'enabled' => 1,
                'apiurl' => 'https://api.example.com/api',
                'apikey' => $name,
            ]);
        }
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course(['category' => $ids['b']]);
        $DB->insert_record('local_credentium_issuances', (object) [
            'userid' => $user->id,
            'courseid' => $course->id,
            'categoryid' => $ids['a'],
            'templateid' => 'tmpl-1',
            'credentialid' => 'rq-1',
            'status' => 'issued',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $calls = new \ArrayObject();
        $this->run_task($this->make_task_for_issuer($issuer, $refused, $calls));

        $this->assertSame($asked, (array) $calls);
        $row = $DB->get_record(claimable::TABLE, ['credentialkey' => 'rq-1'], '*', MUST_EXIST);
        $this->assertSame('issued', $row->remotestatus);
        $this->assertEquals($ids[$issuer], $row->keycategoryid);
        $this->assertEquals(0, get_config('local_credentium', 'claimlastrununmatched'));
        // That another key was refused is of no concern once the right one was found.
        $this->assertSame('', get_config('local_credentium', 'claimlastrunerror'));

        // Only presumed: the others are still asked when it does not know the credential.
        $DB->set_field(claimable::TABLE, 'keycategoryid', -$ids['a'], ['id' => $row->id]);
        $DB->delete_records('local_credentium_issuances');
        $calls->exchangeArray([]);
        $this->run_task($this->make_task_for_issuer($issuer, $refused, $calls));
        $this->assertSame($asked, (array) $calls);
        $this->assertEquals($ids[$issuer], $DB->get_field(claimable::TABLE, 'keycategoryid', ['id' => $row->id]));

        // From then on only the right one is asked.
        $calls->exchangeArray([]);
        $this->run_task($this->make_task_for_issuer($issuer, $refused, $calls));
        $this->assertSame([$issuer], (array) $calls);
    }

    public function test_a_refused_key_is_reported_when_no_other_knows_the_credential(): void {
        global $DB;
        foreach (['enabled', 'claimenabled', 'categorymode'] as $name) {
            set_config($name, 1, 'local_credentium');
        }
        set_config('apiurl', 'https://api.example.com/api', 'local_credentium');
        local_credentium_set_global_apikey('global');
        $category = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        local_credentium_save_category_config((object) [
            'categoryid' => $category->id,
            'enabled' => 1,
            'apiurl' => 'https://api.example.com/api',
            'apikey' => 'refused',
        ]);
        claimable::record_candidate(2, 'rq-1', null, (int) $course->id);
        $task = $this->make_task_for_issuer('nobody', 200, new \ArrayObject());
        $build = $task->build;
        $refusing = $this->make_task_for_issuer('nobody', 401, new \ArrayObject())->build;
        $task->build = static fn($config) => $config->apikey === 'refused' ? $refusing($config) : $build($config);

        $this->run_task($task);

        $this->assertEquals(1, get_config('local_credentium', 'claimlastrununmatched'));
        $this->assertStringContainsString('401', get_config('local_credentium', 'claimlastrunerror'));
        $this->assertSame(apiclient::FAIL_AUTH, get_config('local_credentium', 'claimlastrunerrorkind'));
    }

    /**
     * Issuers, and the way to find them.
     *
     * @return array
     */
    public static function unrecorded_issuer_provider(): array {
        return [
            'the one on record' => ['a', 200, ['a']],
            'the category the course is in' => ['b', 200, ['a', 'b']],
            'the global credentials' => ['global', 200, ['a', 'b', 'global']],
            'other keys no longer valid' => ['global', 401, ['a', 'b', 'global']],
        ];
    }

    /**
     * Sync task for an API at which only one key knows any credential.
     *
     * @param string $issuer That key.
     * @param int $refused HTTP code for the others, 200 for an empty answer.
     * @param \ArrayObject $calls Receives the key of each call.
     * @return \local_credentium\task\sync_claim_status
     */
    private function make_task_for_issuer(string $issuer, int $refused, \ArrayObject $calls) {
        $task = new class extends \local_credentium\task\sync_claim_status {
            /** @var \Closure Builds the client for a key. */
            public \Closure $build;

            /**
             * Client for one set of credentials.
             *
             * @param \stdClass $config Credentials.
             * @return apiclient
             */
            protected function get_client(\stdClass $config): apiclient {
                return ($this->build)($config);
            }
        };
        $task->build = static function (\stdClass $config) use ($issuer, $refused, $calls): apiclient {
            $client = new class ($config->apiurl, $config->apikey) extends apiclient {
                /** @var \Closure Answers a request. */
                public \Closure $answer;

                /**
                 * Answer without reaching the network.
                 *
                 * @param string $method HTTP method.
                 * @param string $url Request URL.
                 * @param string[] $headers Request headers.
                 * @param string|null $body Request body.
                 * @return array [http_code, response_body, curl_info]
                 */
                protected function raw_request(string $method, string $url, array $headers, ?string $body): array {
                    return ($this->answer)(json_decode($body)->issueRequestIds);
                }
            };
            $client->answer = static function (array $ids) use ($config, $issuer, $refused, $calls): array {
                $calls[] = $config->apikey;
                if ($config->apikey !== $issuer) {
                    return [$refused, json_encode(['results' => []]), []];
                }
                $result = static fn($id) => ['issueRequestId' => $id, 'status' => 'issued'];
                return [200, json_encode(['results' => array_map($result, $ids)]), []];
            };
            return $client;
        };
        return $task;
    }

    /**
     * Build a sync task with canned source issuances and a canned status map.
     *
     * @param \stdClass[] $source Fake source issuances.
     * @param array $statusmap Map of issueRequestId to status string.
     * @param array $credentialids Optional map of issueRequestId to credentialId.
     * @param array $approvals Optional map of issueRequestId to [state, days until the deadline].
     * @return \local_credentium\task\sync_claim_status
     */
    private function make_task(array $source, array $statusmap, array $credentialids = [], array $approvals = []) {
        $client = new class ('https://api.example.com', 'pub.key', $statusmap, $credentialids) extends apiclient {
            /** @var array Map of issueRequestId to status string. */
            private array $statusmap;
            /** @var array Map of issueRequestId to credentialId. */
            private array $credentialids;
            /** @var array Map of issueRequestId to [state, days until the deadline]. */
            public array $approvals = [];

            /**
             * Configure the client double with a canned status map.
             *
             * @param string $url Base URL.
             * @param string $key API key.
             * @param array $statusmap Map of issueRequestId to status string.
             * @param array $credentialids Map of issueRequestId to credentialId.
             */
            public function __construct($url, $key, array $statusmap, array $credentialids = []) {
                parent::__construct($url, $key);
                $this->statusmap = $statusmap;
                $this->credentialids = $credentialids;
            }

            /**
             * Return a canned batch-status response built from the status map.
             *
             * @param string $method HTTP method.
             * @param string $url Request URL.
             * @param string[] $headers Request headers.
             * @param string|null $body Request body.
             * @return array [http_code, response_body, curl_info]
             */
            protected function raw_request(string $method, string $url, array $headers, ?string $body): array {
                $ids = json_decode($body)->issueRequestIds;
                $results = [];
                foreach ($ids as $id) {
                    if (isset($this->statusmap[$id])) {
                        $result = ['issueRequestId' => $id, 'status' => $this->statusmap[$id]];
                        if (isset($this->credentialids[$id])) {
                            $result['credentialId'] = $this->credentialids[$id];
                        }
                        if (isset($this->approvals[$id])) {
                            [$state, $days] = $this->approvals[$id];
                            $result['approval'] = [
                                'state' => $state,
                                'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + $days * DAYSECS),
                            ];
                        }
                        $results[] = $result;
                    }
                }
                return [200, json_encode(['results' => $results]), []];
            }
        };

        $task = new class extends \local_credentium\task\sync_claim_status {
            /** @var \stdClass[] */
            public array $source = [];

            /**
             * Return the canned source issuances (bounded by the limit).
             *
             * @param int $limit Maximum rows.
             * @return \stdClass[]
             */
            protected function fetch_source_issuances(int $limit): array {
                return array_slice($this->source, 0, $limit);
            }
        };
        $task->source = $source;
        $client->approvals = $approvals;
        $task->set_client($client);
        return $task;
    }

    /**
     * Execute a task while swallowing its mtrace output.
     *
     * @param \core\task\scheduled_task $task Task to run.
     * @return void
     */
    private function run_task(\core\task\scheduled_task $task): void {
        ob_start();
        $task->execute();
        ob_get_clean();
    }
}
