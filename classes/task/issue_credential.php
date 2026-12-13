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
 * Adhoc task to issue a credential.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium\task;

use local_credentium\local\approval;
use local_credentium\local\claimable;

/**
 * Adhoc task to issue a credential.
 */
class issue_credential extends \core\task\adhoc_task {
    /** @var array Backoff delays for grade retry: 15s → 60s → 180s → 600s → 1800s (cap at 30min). */
    private const GRADE_RETRY_DELAYS = [15, 60, 180, 600, 1800];

    /** @var int Max retry attempts. Total max wait: ~44 minutes (15 + 60 + 180 + 600 + 1800 = 2655s). */
    private const MAX_GRADE_ATTEMPTS = 5;

    /** @var int Seconds tolerance for freshness check. */
    private const FRESHNESS_TOLERANCE = 60;

    /** @var int Requests that may fail before the issuance does. */
    private const MAX_API_FAILURES = 3;

    /** @var int Seconds after which a lock left behind by a killed process expires. */
    private const LOCK_LIFETIME = 900;

    /**
     * Issuances that have a task waiting (or running).
     *
     * @return int[] Issuance id => id of its oldest task record.
     */
    public static function queued(): array {
        return self::find_tasks('1 = 1', []);
    }

    /**
     * Have an issuance processed, by a task that already waits for it or by a new one.
     *
     * @param int $issuanceid Issuance to process.
     * @param int $delay Seconds to wait before that.
     * @param int $failures Requests that have failed so far.
     * @param int $running Id of the task that calls this, 0 for none. Moodle deletes its record
     *                     when it ends, so nothing may be rescheduled into that one.
     * @return void
     */
    public static function queue(int $issuanceid, int $delay = 0, int $failures = 0, int $running = 0): void {
        global $DB;
        $existing = self::find_tasks(
            // One that has started is deleted when it ends, or belongs to a process that died.
            'id <> :running AND timestarted IS NULL AND ' . $DB->sql_like('customdata', ':data'),
            ['running' => $running, 'data' => '%"issuanceid":%' . $issuanceid . '%']
        );
        if (isset($existing[$issuanceid])) {
            $DB->update_record('task_adhoc', (object) [
                'id' => $existing[$issuanceid],
                'nextruntime' => time() + $delay,
                'customdata' => json_encode(self::task_data($issuanceid, $failures)),
            ]);
            return;
        }
        self::insert_task($issuanceid, $delay, $failures);
    }

    /**
     * Put a new task for an issuance into the queue.
     *
     * @param int $issuanceid Issuance to process.
     * @param int $delay Seconds to wait before that.
     * @param int $failures Requests that have failed so far.
     * @return void
     */
    public static function insert_task(int $issuanceid, int $delay, int $failures = 0): void {
        $task = new self();
        $task->set_component('local_credentium');
        $task->set_custom_data(self::task_data($issuanceid, $failures));
        $task->set_next_run_time(time() + $delay);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Custom data of a task.
     *
     * @param int $issuanceid Issuance to process.
     * @param int $failures Requests that have failed so far.
     * @return array
     */
    private static function task_data(int $issuanceid, int $failures): array {
        return ['issuanceid' => $issuanceid, 'failures' => $failures];
    }

    /**
     * Task records of this class, by issuance.
     *
     * @param string $select Further condition.
     * @param array $params Its parameters.
     * @return int[] Issuance id => id of its oldest task record.
     */
    private static function find_tasks(string $select, array $params): array {
        global $DB;
        $found = [];
        $tasks = $DB->get_recordset_select(
            'task_adhoc',
            // One without attempts left stays in the table for weeks, but never runs again.
            "classname = :classname AND (attemptsavailable IS NULL OR attemptsavailable > 0) AND $select",
            $params + ['classname' => '\\' . self::class],
            'id DESC',
            'id, customdata'
        );
        foreach ($tasks as $task) {
            $data = json_decode((string) $task->customdata);
            if (!empty($data->issuanceid)) {
                $found[(int) $data->issuanceid] = (int) $task->id;
            }
        }
        $tasks->close();
        return $found;
    }

    /**
     * Send an issuance to Credentium again, as an administrator asked.
     *
     * It starts over with the template that the course uses now: the old one may be the
     * reason why it failed.
     *
     * @param int $issuanceid Issuance to send.
     * @param bool $queue Whether to queue its task; not when the caller runs it at once.
     * @return bool False when that is not possible (any more).
     */
    public static function resend(int $issuanceid, bool $queue = true): bool {
        global $DB;
        $issuance = $DB->get_record('local_credentium_issuances', ['id' => $issuanceid]);
        $learnerlock = $issuance ? self::lock_learner((int) $issuance->courseid, (int) $issuance->userid, 5) : false;
        if (!$learnerlock) {
            return false;
        }
        $lock = self::lock($issuanceid, 5);
        if (!$lock) {
            $learnerlock->release();
            return false;
        }
        try {
            $issuance = $DB->get_record('local_credentium_issuances', ['id' => $issuanceid]);
            if (!$issuance || !approval::may_resend($issuance)) {
                return false;
            }
            approval::close($issuance);
            $template = $DB->get_field('local_credentium_course_config', 'templateid', ['courseid' => $issuance->courseid]);
            $DB->update_record('local_credentium_issuances', (object) [
                'id' => $issuance->id,
                'status' => 'pending',
                'templateid' => $template ?: $issuance->templateid,
                'credentialid' => null,
                'attempts' => 0,
                'errorcode' => null,
                'errormessage' => null,
                'timemodified' => time(),
            ]);
        } finally {
            $lock->release();
            $learnerlock->release();
        }
        if ($queue) {
            self::queue($issuanceid);
        }
        return true;
    }

    /**
     * Lock an issuance against other processes.
     *
     * @param int $issuanceid Issuance to lock.
     * @param int $timeout Seconds to wait for it.
     * @return \core\lock\lock|bool The lock, or false.
     */
    private static function lock(int $issuanceid, int $timeout) {
        $factory = \core\lock\lock_config::get_lock_factory('local_credentium');
        return $factory->get_lock('issuance_' . $issuanceid, $timeout, self::LOCK_LIFETIME);
    }

    /**
     * Lock the decision whether a learner gets a (new) request for a course.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int $timeout Seconds to wait for it.
     * @return \core\lock\lock|bool The lock, or false.
     */
    public static function lock_learner(int $courseid, int $userid, int $timeout) {
        return \core\lock\lock_config::get_lock_factory('local_credentium')->get_lock("issue_{$courseid}_{$userid}", $timeout);
    }

    /**
     * API client for the credentials that the course uses.
     *
     * @param \stdClass $courseconfig Resolved course configuration.
     * @return \local_credentium\api\client
     */
    protected function create_client(\stdClass $courseconfig): \local_credentium\api\client {
        return new \local_credentium\api\client($courseconfig->apiurl, $courseconfig->apikey, $courseconfig->categoryid);
    }

    /**
     * Execute the task.
     *
     * Two cron runners may hold a task for the same issuance. Credentium does not recognise
     * a repeated request, so only one of them may work on it.
     */
    public function execute() {
        $issuanceid = (int) ($this->get_custom_data()->issuanceid ?? 0);
        $lock = self::lock($issuanceid, 0);
        if (!$lock) {
            mtrace("Issuance {$issuanceid} is already being processed.");
            return;
        }
        try {
            $this->process();
        } finally {
            $lock->release();
        }
    }

    /**
     * Process the issuance named in the task's custom data.
     *
     * @return void
     */
    private function process(): void {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/local/credentium/lib.php');
        // The completion date lookup below needs completion_info; a dedicated adhoc task runner
        // does not load it on its own.
        require_once($CFG->libdir . '/completionlib.php');

        local_credentium_reload_config();

        mtrace('Credentium: Starting issue_credential task execution');

        $data = $this->get_custom_data();
        if (empty($data->issuanceid)) {
            mtrace('Error: No issuance ID provided.');
            return;
        }

        mtrace('Credentium: Processing issuance ID: ' . $data->issuanceid);

        // Get issuance record.
        $issuance = $DB->get_record('local_credentium_issuances', ['id' => $data->issuanceid]);
        if (!$issuance) {
            mtrace("Error: Issuance record {$data->issuanceid} not found.");
            return;
        }

        // Check if already issued.
        if ($issuance->status === 'issued') {
            mtrace("Credential already issued for issuance {$issuance->id}.");
            return;
        }

        // Its request is with an approver in Credentium, or was refused by one: submitting
        // it again could give the learner a second credential.
        if (!approval::may_submit($issuance)) {
            mtrace("Issuance {$issuance->id} is '{$issuance->status}'; not submitting it again.");
            return;
        }

        if (!local_credentium_is_enabled()) {
            // As "pending" it gets a new task once the plugin is on again, however long that
            // takes. A retry is given up after a while.
            $DB->set_field('local_credentium_issuances', 'status', 'pending', ['id' => $issuance->id]);
            mtrace('Credentium is switched off; nothing is sent.');
            return;
        }

        // Get user and course.
        $user = $DB->get_record('user', ['id' => $issuance->userid]);
        $course = $DB->get_record('course', ['id' => $issuance->courseid]);

        if (!$user || !$course) {
            mtrace("Error: User or course not found for issuance {$issuance->id}.");
            $this->mark_failed($issuance, 'USER_OR_COURSE_NOT_FOUND', 'User or course not found');
            return;
        }

        if (approval::is_unanswered($issuance)) {
            mtrace("ERROR: The process that sent issuance {$issuance->id} ended before the answer was stored.");
            $this->mark_failed(
                $issuance,
                approval::ERROR_UNANSWERED,
                get_string('error:noanswer', 'local_credentium'),
                $user,
                $course
            );
            return;
        }

        // Get resolved course config with category inheritance.
        mtrace("Resolving course configuration for course {$course->id}...");
        $courseconfig = local_credentium_resolve_course_config($course->id);
        if (!$courseconfig) {
            mtrace("ERROR: Course config not found for course {$course->id}.");
            $this->mark_failed(
                $issuance,
                'COURSE_CONFIG_NOT_FOUND',
                'Credentium is not set up, or is switched off, for this course or its category'
            );
            return;
        }

        mtrace("Course config resolved:");
        mtrace("  - Template ID: " . ($courseconfig->templateid ?? 'NULL'));
        mtrace("  - Send Grade: " . ($courseconfig->sendgrade ?? 0));
        mtrace("  - Has API URL: " . (!empty($courseconfig->apiurl) ? 'YES' : 'NO'));
        mtrace("  - Has API Key: " . (!empty($courseconfig->apikey) ? 'YES' : 'NO'));
        mtrace("  - Category ID: " . ($courseconfig->categoryid ?? 'global'));
        mtrace("  - Paused: " . ($courseconfig->paused ?? 0));

        // Requests that have failed so far.
        $failed = (int) ($data->failures ?? 0);

        // Check if category is paused.
        if (!empty($courseconfig->paused)) {
            mtrace("Issuance paused for category {$courseconfig->categoryid}. Rescheduling in 1 hour.");
            self::queue((int) $issuance->id, HOURSECS, $failed, (int) $this->get_id());
            return;
        }

        // Check rate limit.
        if (!empty($courseconfig->ratelimit)) {
            if (!$this->check_rate_limit($courseconfig->categoryid, $courseconfig->ratelimit)) {
                mtrace("Rate limit exceeded for category {$courseconfig->categoryid}. Rescheduling in 10 minutes.");
                self::queue((int) $issuance->id, 10 * MINSECS, $failed, (int) $this->get_id());
                return;
            }
        }

        // Check if we need to wait for grade.
        $sendgrade = $courseconfig && !empty($courseconfig->sendgrade);

        // Grade freshness logic: never trust grade at event time, always verify freshness.
        if ($sendgrade) {
            require_once($CFG->libdir . '/gradelib.php');

            // Execution number is attempts + 1 (attempts = previous executions).
            $executionnum = $issuance->attempts + 1;

            // 1. Maybe regrade (conditional - only on first execution or when course needs it).
            $this->maybe_regrade_course($course->id, $user->id, $executionnum);

            // 2. Check freshness with tolerance AND needsupdate signal.
            $timecompleted = $issuance->timecompleted ?? $issuance->timecreated;
            $gradecheck = $this->check_grade_freshness($user->id, $course->id, $timecompleted, $executionnum);

            mtrace("Grade check: fresh=" . ($gradecheck['fresh'] ? 'true' : 'false') .
                   ", reason={$gradecheck['reason']}" .
                   ", grade={$gradecheck['grade']}" .
                   ", grademax={$gradecheck['grademax']}" .
                   ", gradepass={$gradecheck['gradepass']}" .
                   ", timemodified={$gradecheck['timemodified']}" .
                   ", completion={$timecompleted}" .
                   ", needsupdate=" . ($gradecheck['needsupdate'] ? 'true' : 'false') .
                   ", execution={$executionnum}" .
                   ", tolerance=" . self::FRESHNESS_TOLERANCE . "s");

            // Handle NO_GRADE_ITEM case - fail immediately with clear message.
            if ($gradecheck['reason'] === 'NO_GRADE_ITEM') {
                mtrace("ERROR: No course grade item found - cannot fetch grade");
                $this->mark_failed(
                    $issuance,
                    'NO_GRADE_ITEM',
                    "No course grade item exists for this course. Cannot send grade with credential.",
                    $user,
                    $course
                );
                return;
            }

            if (!$gradecheck['fresh']) {
                // Grade not fresh - retry with backoff.
                if ($issuance->attempts < self::MAX_GRADE_ATTEMPTS) {
                    $delayindex = min($issuance->attempts, count(self::GRADE_RETRY_DELAYS) - 1);
                    $delay = self::GRADE_RETRY_DELAYS[$delayindex];
                    $this->schedule_retry($issuance, $gradecheck['reason'], $delay);
                    return;
                } else {
                    // Max attempts exceeded.
                    $totalwait = $this->calculate_total_wait($issuance->attempts);
                    $this->mark_failed(
                        $issuance,
                        'GRADE_TIMEOUT',
                        "Grade not ready after {$issuance->attempts} attempts (~{$totalwait}s / " .
                        round($totalwait / 60) . " min wait). " .
                        "Reason: {$gradecheck['reason']}, " .
                        "Grade timemodified: {$gradecheck['timemodified']}, completion: {$timecompleted}, " .
                        "needsupdate: " . ($gradecheck['needsupdate'] ? 'true' : 'false'),
                        $user,
                        $course
                    );
                    return;
                }
            }

            // 3. Grade is fresh - store raw points value.
            // NOTE: finalgrade is in POINTS, not percentage.
            // Conversion to percentage happens later when sending to API.
            $issuance->grade = $gradecheck['grade'];
            $issuance->timemodified = time();
            $DB->update_record('local_credentium_issuances', $issuance);

            // Log percentage for clarity.
            $percentage = ($gradecheck['grademax'] > 0)
                ? round(($gradecheck['grade'] / $gradecheck['grademax']) * 100, 2)
                : $gradecheck['grade'];
            mtrace("Grade is fresh ({$gradecheck['reason']}): {$gradecheck['grade']} points = {$percentage}%");

            // 4. Log warning if grade is below passing threshold.
            // NOTE: We do NOT fail here because:
            // - course_completed can fire for non-grade completion configs (activity completion only)
            // - gradepass may not be set on the course
            // - The completion criteria already determined the user "passed" the course
            // This is informational only; the credential will still be issued.
            if (
                $gradecheck['gradepass'] !== null && $gradecheck['gradepass'] > 0 &&
                $gradecheck['grade'] < $gradecheck['gradepass']
            ) {
                mtrace("WARNING: Grade {$gradecheck['grade']} is below gradepass {$gradecheck['gradepass']}. " .
                       "Issuing credential anyway (course completion criteria may not require grade threshold).");
            }
        }

        // The course may have moved since it was completed. Recorded, because the rate limit
        // counts by the category, and only the same credentials can ask about the request later.
        $issuance->categoryid = $courseconfig->categoryid;
        $issuance->keycategoryid = $courseconfig->keycategoryid;

        // Increment attempt counter.
        $issuance->attempts++;
        $issuance->timemodified = time();
        $DB->update_record('local_credentium_issuances', $issuance);

        try {
            // Initialize API client with category-specific credentials.
            mtrace("Initializing API client...");
            $client = $this->create_client($courseconfig);
            mtrace("API client initialized successfully.");

            // Prepare additional data.
            $additionaldata = [];

            // Check if we should send grade.
            if ($courseconfig && !empty($courseconfig->sendgrade)) {
                // Send raw grade score to Credentium API (not percentage).
                if (!is_null($issuance->grade)) {
                    $additionaldata['grade'] = (string)round($issuance->grade, 2);
                    mtrace("Sending raw grade to API: {$additionaldata['grade']}");
                }
                // If grade is null and sendgrade is enabled, we already handled retry above.
            }

            // Add completion date.
            $completion = new \completion_info($course);
            if ($completion->is_enabled() && $completion->is_course_complete($user->id)) {
                $ccompletion = new \completion_completion(['userid' => $user->id, 'course' => $course->id]);
                if ($ccompletion->timecompleted) {
                    $additionaldata['completion_date'] = $ccompletion->timecompleted;
                }
            }

            // From here on Credentium may have the request. Should this process be killed before
            // the answer is stored, the next one has to know that.
            $DB->set_field(
                'local_credentium_issuances',
                'errorcode',
                approval::ERROR_UNANSWERED,
                ['id' => $issuance->id]
            );

            // Issue credential.
            mtrace("Calling API to issue credential with template ID: {$issuance->templateid}");
            $response = $client->issue_credential($issuance->templateid, $user, $course, $additionaldata);
        } catch (\Exception $e) {
            $unanswered = ($e->errorcode ?? '') === 'error:noanswer';
            $errorcode = 'API_ERROR';
            $errormessage = $e->getMessage();

            mtrace("==================================================");
            mtrace("ERROR: Failed to issue credential for issuance {$issuance->id}");
            mtrace("Error Type: " . get_class($e));
            mtrace("Error Message: {$errormessage}");
            mtrace("Error Code: {$errorcode}");

            // What was called and what it answered.
            if (!empty($e->debuginfo)) {
                mtrace($e->debuginfo);
            }

            mtrace("==================================================");

            if ($unanswered) {
                $this->mark_failed($issuance, approval::ERROR_UNANSWERED, $errormessage, $user, $course);
                return;
            }

            // Check if we should retry. Counted apart from $issuance->attempts, which waiting
            // for the grade uses up as well.
            $failures = $failed + 1;
            if ($failures < self::MAX_API_FAILURES) {
                // Update status to retrying.
                $issuance->status = 'retrying';
                $issuance->errorcode = $errorcode;
                $issuance->errormessage = $errormessage;
                $DB->update_record('local_credentium_issuances', $issuance);

                // Schedule retry with exponential backoff.
                $delay = 5 * MINSECS * pow(2, $failures - 1);
                self::queue((int) $issuance->id, $delay, $failures, (int) $this->get_id());

                mtrace("Scheduled retry for issuance {$issuance->id} in {$delay} seconds.");
            } else {
                // Mark as failed after max attempts and send notification.
                $this->mark_failed($issuance, $errorcode, $errormessage, $user, $course);
            }
            return;
        }

        // Outside the try block on purpose: Credentium has the request now, so nothing that
        // goes wrong from here on may lead to the retry above and a second credential.
        $this->mark_accepted($issuance, $response, $user, $course);
    }

    /**
     * Record that Credentium accepted the request, and tell the learner.
     *
     * @param \stdClass $issuance The issuance record
     * @param \stdClass $response Answer of {@see \local_credentium\api\client::issue_credential()}
     * @param \stdClass $user The user object
     * @param \stdClass $course The course object
     */
    private function mark_accepted(\stdClass $issuance, \stdClass $response, \stdClass $user, \stdClass $course): void {
        global $DB;

        $waits = $response->approval !== null && $response->approval->state === approval::PENDING;

        $issuance->credentialid = $response->credential_id;
        $issuance->status = $waits ? approval::ISSUANCE_AWAITING : 'issued';
        $issuance->timesubmitted = time();
        $issuance->timeissued = $waits ? null : time();
        $issuance->timemodified = time();
        $issuance->errorcode = null;
        $issuance->errormessage = null;
        $DB->update_record('local_credentium_issuances', $issuance);

        claimable::forget_refused((int) $user->id, (int) $course->id, $issuance->credentialid);

        if ($waits) {
            // Tracked from this moment, so the learner and the report see the deadline
            // without waiting for the next status check.
            claimable::record_candidate(
                (int) $user->id,
                $issuance->credentialid,
                (int) $issuance->id,
                (int) $course->id,
                $response->approval
            );
            $this->send_notification($user, $course, 'notification:awaitingapproval');
            mtrace("Request {$issuance->credentialid} for user {$user->id} in course {$course->id} "
                . "waits for approval in Credentium.");
            return;
        }

        // Trigger event.
        $context = \context_course::instance($course->id);
        \local_credentium\event\credential_issued::create_from_issuance($issuance, $context)->trigger();

        // Send notification to user.
        $this->send_notification($user, $course, 'notification:credentialissued');

        mtrace("Successfully issued credential {$issuance->credentialid} for user {$user->id} in course {$course->id}.");
    }

    /**
     * Mark issuance as failed and send notification.
     *
     * @param \stdClass $issuance The issuance record
     * @param string $errorcode Error code
     * @param string $errormessage Error message
     * @param \stdClass $user The user object
     * @param \stdClass $course The course object
     */
    private function mark_failed($issuance, $errorcode, $errormessage, $user = null, $course = null) {
        global $DB;

        $issuance->status = 'failed';
        $issuance->errorcode = $errorcode;
        $issuance->errormessage = $errormessage;
        $issuance->timemodified = time();
        $DB->update_record('local_credentium_issuances', $issuance);

        // Trigger event.
        $context = \context_course::instance($issuance->courseid, IGNORE_MISSING);
        if ($context) {
            $event = \local_credentium\event\credential_failed::create_from_issuance($issuance, $context, $errormessage);
            $event->trigger();
        }

        // Send notification after the event is triggered and state is persisted.
        if ($user && $course) {
            $this->send_notification($user, $course, 'notification:credentialfailed');
        }
    }

    /**
     * Send notification to user about credential issuance.
     *
     * @param \stdClass $user The user
     * @param \stdClass $course The course
     * @param string $stringkey Language string of the body; the subject is its _subject sibling
     */
    protected function send_notification($user, $course, string $stringkey) {
        $context = \context_course::instance($course->id);
        $language = force_current_language($user->lang);
        try {
            // The course name goes into both a plain-text and an HTML rendering of the same string,
            // so it has to be formatted twice: unescaped for the plain part, escaped for the HTML part.
            $coursenameplain = format_string($course->fullname, true, ['context' => $context, 'escape' => false]);
            $coursenamehtml = format_string($course->fullname, true, ['context' => $context]);

            $subject = get_string($stringkey . '_subject', 'local_credentium');
            $body = get_string($stringkey, 'local_credentium', $coursenameplain);

            $message = new \core\message\message();
            $message->component = 'local_credentium';
            $message->name = 'credentialissuance';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            // The subject is what Moodle shows as the headline in the notification list,
            // so it must describe the event, not the plugin.
            $message->subject = $subject;
            $message->fullmessage = $body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = nl2br(get_string($stringkey, 'local_credentium', $coursenamehtml));
            $message->smallmessage = $subject;
            $message->notification = 1;

            message_send($message);
        } finally {
            force_current_language($language);
        }
    }

    /**
     * Check if rate limit is exceeded for a category.
     *
     * @param int|null $categoryid The category ID (null for global)
     * @param int $limit The rate limit (credentials per hour)
     * @return bool True if within limit, false if exceeded
     */
    private function check_rate_limit($categoryid, $limit) {
        global $DB;

        // Count requests Credentium accepted in the last hour for this category. Not credentials
        // issued: a request can wait days for approval, and a whole batch is approved at once.
        $onehourago = time() - 3600;

        // Handle NULL categoryid comparison for cross-database compatibility.
        if ($categoryid === null) {
            $sql = "SELECT COUNT(*)
                    FROM {local_credentium_issuances}
                    WHERE categoryid IS NULL
                      AND timesubmitted >= :onehourago";
            $count = $DB->count_records_sql($sql, ['onehourago' => $onehourago]);
        } else {
            $sql = "SELECT COUNT(*)
                    FROM {local_credentium_issuances}
                    WHERE categoryid = :categoryid
                      AND timesubmitted >= :onehourago";
            $count = $DB->count_records_sql($sql, [
                'categoryid' => $categoryid,
                'onehourago' => $onehourago,
            ]);
        }

        mtrace("Rate limit check: {$count}/{$limit} credentials requested in last hour for category " .
               ($categoryid ?? 'global'));

        return $count < $limit;
    }

    /**
     * Force grade recalculation - only on first execution or when the course needs it.
     *
     * Moodle refuses to recalculate one learner while the whole course is due, so in that
     * case everybody's grades are recalculated.
     *
     * @param int $courseid Course ID
     * @param int $userid User ID
     * @param int $executionnum Current execution number (1-based)
     * @return bool True if regrade was performed
     */
    private function maybe_regrade_course(int $courseid, int $userid, int $executionnum): bool {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        if (grade_needs_regrade_final_grades($courseid)) {
            grade_regrade_final_grades($courseid);
            mtrace("Recalculated the grades of the course (execution {$executionnum})");
            return true;
        }

        if ($executionnum > 1) {
            mtrace("Skipping regrade - not needed (execution {$executionnum})");
            return false;
        }

        $gradeitem = \grade_item::fetch_course_item($courseid);
        if ($gradeitem) {
            grade_regrade_final_grades($courseid, $userid, $gradeitem);
            mtrace("Forced grade recalculation (execution {$executionnum})");
            return true;
        }
        return false;
    }

    /**
     * Check if grade is ready for credential issuance.
     *
     * Freshness is determined by:
     * 1. If no grade item exists → fail immediately (NO_GRADE_ITEM)
     * 2. If no grade exists → not fresh (NO_GRADE)
     * 3. If the gradebook is due for recalculation → not fresh, whatever the timestamps say
     * 4. If timemodified >= (timecompleted - tolerance) → fresh (grade updated around completion)
     * 5. If we've retried at least once → fresh
     *    (handles cron-delayed completion where grade was finalized before completion event)
     * 6. Otherwise → not fresh, needs retry
     *
     * The "at least one retry" requirement for case 5 prevents accepting stale grades
     * on the very first execution, giving aggregation a chance to run.
     *
     * @param int $userid User ID
     * @param int $courseid Course ID
     * @param int $timecompleted Completion-event timestamp from issuance record
     * @param int $executionnum Current execution number (1-based)
     * @return array ['fresh' => bool, 'grade' => float|null, 'grademax' => float|null,
     *                'timemodified' => int|null, 'gradepass' => float|null, 'needsupdate' => bool,
     *                'reason' => string]
     */
    private function check_grade_freshness(int $userid, int $courseid, int $timecompleted, int $executionnum): array {
        global $DB, $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        $gradeitem = \grade_item::fetch_course_item($courseid);
        if (!$gradeitem) {
            return [
                'fresh' => false,
                'grade' => null,
                'grademax' => null,
                'timemodified' => null,
                'gradepass' => null,
                'needsupdate' => false,
                'reason' => 'NO_GRADE_ITEM',
            ];
        }

        $graderecord = $DB->get_record('grade_grades', [
            'userid' => $userid,
            'itemid' => $gradeitem->id,
        ]);

        // Case 1: No grade record or null finalgrade.
        if (!$graderecord || $graderecord->finalgrade === null) {
            return [
                'fresh' => false,
                'grade' => null,
                'grademax' => $gradeitem->grademax,
                'timemodified' => null,
                'gradepass' => $gradeitem->gradepass,
                'needsupdate' => (bool)$gradeitem->needsupdate,
                'reason' => 'NO_GRADE',
            ];
        }

        // Check if gradebook needs regrade (needsupdate flag).
        // Use grade_needs_regrade_final_grades for consistency with regrade logic.
        $needsupdate = grade_needs_regrade_final_grades($courseid);

        // Apply tolerance: grade is fresh if modified within FRESHNESS_TOLERANCE seconds before completion.
        $thresholdtime = $timecompleted - self::FRESHNESS_TOLERANCE;
        $timemodifiedfresh = ($graderecord->timemodified >= $thresholdtime);

        // Case 2: timemodified is within tolerance of completion.
        if ($timemodifiedfresh && !$needsupdate) {
            return [
                'fresh' => true,
                'grade' => $graderecord->finalgrade,
                'grademax' => $gradeitem->grademax,
                'timemodified' => $graderecord->timemodified,
                'gradepass' => $gradeitem->gradepass,
                'needsupdate' => $needsupdate,
                'reason' => 'TIMEMODIFIED_FRESH',
            ];
        }

        // Case 3: Gradebook is settled (no needsupdate) AND we've retried at least once.
        // This handles cron-delayed completion: grade was finalized at T0, completion fires at T1 >> T0.
        // Requiring executionnum > 1 prevents accepting stale grades on first run.
        if (!$needsupdate && $executionnum > 1) {
            return [
                'fresh' => true,
                'grade' => $graderecord->finalgrade,
                'grademax' => $gradeitem->grademax,
                'timemodified' => $graderecord->timemodified,
                'gradepass' => $gradeitem->gradepass,
                'needsupdate' => $needsupdate,
                'reason' => 'GRADEBOOK_SETTLED',
            ];
        }

        // Case 4: Not fresh - needs retry.
        $reason = $needsupdate ? 'GRADEBOOK_NEEDS_UPDATE' : 'TIMEMODIFIED_STALE_FIRST_RUN';
        return [
            'fresh' => false,
            'grade' => $graderecord->finalgrade,
            'grademax' => $gradeitem->grademax,
            'timemodified' => $graderecord->timemodified,
            'gradepass' => $gradeitem->gradepass,
            'needsupdate' => $needsupdate,
            'reason' => $reason,
        ];
    }

    /**
     * Calculate total wait time for given number of attempts.
     *
     * @param int $attempts Number of attempts completed
     * @return int Total seconds waited
     */
    private function calculate_total_wait(int $attempts): int {
        $total = 0;
        $lastindex = count(self::GRADE_RETRY_DELAYS) - 1;
        for ($i = 0; $i < $attempts; $i++) {
            $delayindex = min($i, $lastindex);
            $total += self::GRADE_RETRY_DELAYS[$delayindex];
        }
        return $total;
    }

    /**
     * Schedule another attempt while the grade is not ready.
     *
     * @param \stdClass $issuance The issuance record
     * @param string $reason The reason for retry
     * @param int $delay Delay in seconds
     */
    private function schedule_retry(\stdClass $issuance, string $reason, int $delay): void {
        global $DB;

        // Update attempts counter (attempts = number of executions so far).
        $issuance->attempts++;
        $issuance->status = 'retrying';
        $issuance->timemodified = time();
        $DB->update_record('local_credentium_issuances', $issuance);

        $failures = (int) ($this->get_custom_data()->failures ?? 0);
        self::queue((int) $issuance->id, $delay, $failures, (int) $this->get_id());

        mtrace("Scheduled retry for issuance {$issuance->id} in {$delay}s (reason: {$reason}, attempts: {$issuance->attempts})");
    }
}
