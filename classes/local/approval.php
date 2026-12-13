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
 * Second-person approval of credential requests.
 *
 * @package    local_credentium
 * @copyright  2026 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium\local;

/**
 * What Credentium's second-person approval means for this site.
 *
 * An organisation can require that another person approves every credential requested
 * through the API. Such a request is accepted, then waits in the Credentium issuer
 * panel until it is approved, rejected, or expires. Nothing is decided in Moodle: this
 * class reads the decision and keeps the tracking row and its issuance in step with it.
 *
 * It also owns the one rule that protects learners from a second credential: an expired
 * request can be restored in Credentium for 30 days under the same id, so until Credentium
 * has confirmed that it was not, it must be followed, and must not be sent again.
 */
class approval {
    /** @var string Approval state: nobody has decided yet. */
    public const PENDING = 'pending';
    /** @var string Approval state: approved; the request goes on as if none was needed. */
    public const APPROVED = 'approved';
    /** @var string Approval state: refused by an approver. Final. */
    public const REJECTED = 'rejected';
    /** @var string Approval state: nobody decided before the deadline. Can be restored. */
    public const EXPIRED = 'expired';
    /**
     * @var string Approval state, ours only: Credentium still called it expired after the last
     *             day on which it could be restored. Final.
     */
    public const CLOSED = 'closed';

    /** @var string Issuance status: the request waits for an approver. */
    public const ISSUANCE_AWAITING = 'awaitingapproval';
    /** @var string Issuance status: an approver refused the request. */
    public const ISSUANCE_REJECTED = 'approvalrejected';
    /** @var string Issuance status: nobody decided in time. */
    public const ISSUANCE_EXPIRED = 'approvalexpired';

    /** @var string Error code of an issuance that was sent, but whose answer is not known. */
    public const ERROR_UNANSWERED = 'NO_ANSWER';

    /**
     * @var int How long after its deadline an expired request can be restored, in seconds.
     *
     * Credentium allows 30 days; the extra day keeps clear of the last hours of that period.
     */
    private const RESTORE_WINDOW = 31 * DAYSECS;

    /** @var string[] Issuance status that each approval state leads to. */
    private const ISSUANCE_STATUS = [
        self::PENDING => self::ISSUANCE_AWAITING,
        self::APPROVED => 'issued',
        self::REJECTED => self::ISSUANCE_REJECTED,
        self::EXPIRED => self::ISSUANCE_EXPIRED,
        self::CLOSED => self::ISSUANCE_EXPIRED,
    ];

    /**
     * Read the `approval` object of an API response.
     *
     * @param mixed $raw Decoded value of the property, or null when it is absent.
     * @return \stdClass|null {state, expires}, or null when the request needed no approval.
     */
    public static function from_api($raw): ?\stdClass {
        if (!is_object($raw)) {
            return null;
        }
        $state = $raw->state ?? null;
        $known = [self::PENDING, self::APPROVED, self::REJECTED, self::EXPIRED];
        $expires = is_string($raw->expiresAt ?? null) ? strtotime($raw->expiresAt) : false;
        if (!in_array($state, $known, true) || $expires === false) {
            return null;
        }
        return (object) ['state' => $state, 'expires' => $expires];
    }

    /**
     * Condition for tracking rows whose approval can still change.
     *
     * The clock alone never ends that: while cron was down or the plugin switched off, an
     * expired request may have been restored and issued.
     *
     * @return array [string $sql, array $params]
     */
    public static function open_sql(): array {
        return [
            '(approvalstate = :approvalpending OR approvalstate = :approvalexpired)',
            ['approvalpending' => self::PENDING, 'approvalexpired' => self::EXPIRED],
        ];
    }

    /**
     * Whether any request on this site still depends on a decision in Credentium.
     *
     * @return bool
     */
    public static function has_open(): bool {
        global $DB;
        [$sql, $params] = self::open_sql();
        return $DB->record_exists_select(claimable::TABLE, $sql, $params)
            || $DB->record_exists('local_credentium_issuances', ['status' => self::ISSUANCE_AWAITING]);
    }

    /**
     * When at the latest a request under approval should have come to an end.
     *
     * That is the last day on which it could be restored after it expired. A time in the
     * past means that Credentium has not confirmed the end yet. The next status check
     * normally does; it cannot once the API key belongs to another organisation.
     *
     * @param \stdClass $issuance Issuance record.
     * @return int|null Timestamp, or null when the issuance does not depend on an approval (any more).
     */
    public static function open_until(\stdClass $issuance): ?int {
        global $DB;
        if (!in_array($issuance->status, [self::ISSUANCE_AWAITING, self::ISSUANCE_EXPIRED], true)) {
            return null;
        }
        $row = $DB->get_record(
            claimable::TABLE,
            ['userid' => $issuance->userid, 'credentialkey' => $issuance->credentialid],
            'id, approvalstate, approvalexpires, timecreated'
        );
        // The row disappears only once it was settled, see claimable::forget_refused(). Any
        // state but "closed" counts as open: apply() may have been stopped half-way.
        if (!$row || $row->approvalstate === self::CLOSED) {
            return $issuance->status === self::ISSUANCE_AWAITING ? (int) $issuance->timemodified + self::RESTORE_WINDOW : null;
        }
        return (int) ($row->approvalexpires ?: $row->timecreated) + self::RESTORE_WINDOW;
    }

    /**
     * Whether an administrator may send this issuance to Credentium (again).
     *
     * Not while the learner has another request for the same course that is under way, led to
     * a credential, or was rejected: that one is the one to act on.
     *
     * @param \stdClass $issuance Issuance record.
     * @return bool
     */
    public static function may_resend(\stdClass $issuance): bool {
        global $DB;
        if ($issuance->status === 'issued' || self::open_until($issuance) > time()) {
            return false;
        }
        $others = $DB->get_records_select(
            'local_credentium_issuances',
            'userid = :userid AND courseid = :courseid AND id <> :id',
            ['userid' => $issuance->userid, 'courseid' => $issuance->courseid, 'id' => $issuance->id]
        );
        foreach ($others as $other) {
            if (self::blocks_new_request($other)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether sending this issuance again could give the learner a second credential.
     *
     * True when nobody knows what became of the last request. Only a person who has looked
     * in Credentium can decide then.
     *
     * @param \stdClass $issuance Issuance record.
     * @return bool
     */
    public static function resend_is_risky(\stdClass $issuance): bool {
        return self::is_unanswered($issuance) || self::open_until($issuance) !== null;
    }

    /**
     * Give up on a request that Credentium no longer reports on.
     *
     * @param \stdClass $issuance Issuance record.
     * @return void
     */
    public static function close(\stdClass $issuance): void {
        global $DB;
        if (self::open_until($issuance) === null) {
            return;
        }
        $DB->set_field(
            claimable::TABLE,
            'approvalstate',
            self::CLOSED,
            ['userid' => $issuance->userid, 'credentialkey' => $issuance->credentialid]
        );
        claimable::purge_cache((int) $issuance->userid);
    }

    /**
     * Whether this issuance rules out a new one when the learner completes the course again.
     *
     * A rejection does: an approver said no, so only a person may ask again.
     *
     * @param \stdClass $issuance Existing issuance record.
     * @return bool
     */
    public static function blocks_new_request(\stdClass $issuance): bool {
        if ($issuance->status === self::ISSUANCE_EXPIRED) {
            return self::open_until($issuance) !== null;
        }
        return $issuance->status !== 'failed' || self::is_unanswered($issuance);
    }

    /**
     * Whether the issue task may submit this issuance as it stands.
     *
     * Not a failed one: a task left over from before must not retry it by itself.
     *
     * @param \stdClass $issuance Issuance record.
     * @return bool
     */
    public static function may_submit(\stdClass $issuance): bool {
        return in_array($issuance->status, ['pending', 'retrying'], true);
    }

    /**
     * Whether the last request was sent without learning if Credentium accepted it.
     *
     * That includes one that is being sent at this moment.
     *
     * @param \stdClass $issuance Issuance record.
     * @return bool
     */
    public static function is_unanswered(\stdClass $issuance): bool {
        return ($issuance->status === 'failed' || self::may_submit($issuance))
            && $issuance->errorcode === self::ERROR_UNANSWERED;
    }

    /**
     * Store what Credentium reports about the approval of a request.
     *
     * Cron and a learner's page view can both bring the same answer, and an answer can
     * arrive late. A change is therefore decided under a lock against a fresh read, so
     * the issuance moves, and its event fires, once. An unchanged approval, which is
     * nearly every check, costs no query at all.
     *
     * Short of an approval, this also settles the status of the credential itself, in the
     * same write: "processing" while a decision is open, "failed" when there will be none.
     *
     * @param \stdClass $row Tracking row; brought up to date for the caller.
     * @param \stdClass|null $approval Value of {@see self::from_api()}.
     * @return bool False when the answer is out of date or another process is storing
     *              one right now: the caller must then not use the rest of it either.
     */
    public static function apply(\stdClass $row, ?\stdClass $approval): bool {
        global $DB;
        if ($approval === null) {
            return true;
        }
        if ($approval->state === self::EXPIRED && $approval->expires + self::RESTORE_WINDOW <= time()) {
            $approval = (object) ['state' => self::CLOSED, 'expires' => $approval->expires];
        }
        if (self::is_stored($row, $approval)) {
            return true;
        }

        $factory = \core\lock\lock_config::get_lock_factory('local_credentium_claims');
        $lock = $factory->get_lock('approval_' . (int) $row->id, 3, 60);
        if (!$lock) {
            return false;
        }
        try {
            $current = $DB->get_record(claimable::TABLE, ['id' => $row->id]);
            if (!$current || self::is_outdated($current, $approval)) {
                return false;
            }

            if (self::is_stored($current, $approval)) {
                // Another process stored the same answer first. Writing it again could put
                // back a status that the credential has left by now.
                self::copy_state($current, $row);
                return true;
            }

            // The issuance first: if this stops half-way, the next check sees the
            // tracking row unchanged and does the rest.
            self::update_issuance($current, $approval->state);

            if ($approval->state === self::PENDING) {
                $current->remotestatus = claimable::STATUS_PROCESSING;
            } else if ($approval->state !== self::APPROVED) {
                $current->remotestatus = claimable::STATUS_FAILED;
            } else if ($current->approvalstate !== self::APPROVED && $current->remotestatus === claimable::STATUS_FAILED) {
                // Restored and approved since the last check. "Failed" outranks every other
                // status, so it has to be lifted before the credential can progress.
                $current->remotestatus = claimable::STATUS_PROCESSING;
            }
            $current->approvalstate = $approval->state;
            $current->approvalexpires = $approval->expires;
            $DB->update_record(claimable::TABLE, (object) [
                'id' => $current->id,
                'remotestatus' => $current->remotestatus,
                'approvalstate' => $current->approvalstate,
                'approvalexpires' => $current->approvalexpires,
                'timemodified' => time(),
            ]);
        } finally {
            $lock->release();
        }

        claimable::purge_cache((int) $current->userid);
        self::copy_state($current, $row);
        return true;
    }

    /**
     * Bring the caller's tracking row up to date.
     *
     * @param \stdClass $current Tracking row as stored.
     * @param \stdClass $row The caller's copy.
     * @return void
     */
    private static function copy_state(\stdClass $current, \stdClass $row): void {
        foreach (['remotestatus', 'approvalstate', 'approvalexpires'] as $field) {
            $row->$field = $current->$field;
        }
    }

    /**
     * Whether a tracking row already holds this approval.
     *
     * @param \stdClass $row Tracking row.
     * @param \stdClass $approval Value of {@see self::from_api()}.
     * @return bool
     */
    private static function is_stored(\stdClass $row, \stdClass $approval): bool {
        return ($row->approvalstate ?? null) === $approval->state
            && (int) ($row->approvalexpires ?? 0) === $approval->expires;
    }

    /**
     * Whether an answer is older than what a tracking row already holds.
     *
     * @param \stdClass $current Tracking row, freshly read.
     * @param \stdClass $approval The approval to store.
     * @return bool
     */
    private static function is_outdated(\stdClass $current, \stdClass $approval): bool {
        $decisions = [self::APPROVED, self::REJECTED];
        if (in_array($current->approvalstate, $decisions, true)) {
            return !in_array($approval->state, $decisions, true);
        }
        // Restoring a request moves its deadline into the future. Once that has passed too,
        // the answer is taken at its word, so a row can never get stuck here.
        return in_array($approval->state, [self::EXPIRED, self::CLOSED], true)
            && (int) $current->approvalexpires > max($approval->expires, time());
    }

    /**
     * Move the issuance behind a tracking row to the status its approval leads to.
     *
     * @param \stdClass $row Tracking row.
     * @param string $state Approval state.
     * @return void
     */
    private static function update_issuance(\stdClass $row, string $state): void {
        global $DB;
        // Matched on the request id as well: after an administrator sent it again, the
        // issuance belongs to the new request and the old one has no say in it.
        $issuance = empty($row->issuanceid) ? false : $DB->get_record(
            'local_credentium_issuances',
            ['id' => $row->issuanceid, 'credentialid' => $row->credentialkey]
        );
        $status = self::ISSUANCE_STATUS[$state];
        if (!$issuance || $issuance->status === $status) {
            return;
        }

        $errorcodes = [
            self::ISSUANCE_REJECTED => 'approval-rejected',
            self::ISSUANCE_EXPIRED => 'approval-expired',
        ];
        $issuance->status = $status;
        $issuance->timeissued = $state === self::APPROVED ? time() : null;
        $issuance->errorcode = $errorcodes[$status] ?? null;
        $issuance->errormessage = null;
        $issuance->timemodified = time();
        $DB->update_record('local_credentium_issuances', $issuance);

        $context = \context_course::instance($issuance->courseid, IGNORE_MISSING);
        if (!$context) {
            return;
        }
        if ($state === self::APPROVED) {
            \local_credentium\event\credential_issued::create_from_issuance($issuance, $context)->trigger();
        } else if ($issuance->errorcode !== null) {
            \local_credentium\event\credential_failed::create_from_issuance(
                $issuance,
                $context,
                $state === self::REJECTED
                    ? 'Rejected by an approver in Credentium'
                    : 'Not approved in Credentium before the deadline'
            )->trigger();
        }
    }
}
