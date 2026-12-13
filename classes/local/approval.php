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
 * request can be restored in Credentium for 30 days under the same id, so until then it
 * must be followed, and must not be sent again.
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

    /** @var string Issuance status: the request waits for an approver. */
    public const ISSUANCE_AWAITING = 'awaitingapproval';
    /** @var string Issuance status: an approver refused the request. */
    public const ISSUANCE_REJECTED = 'approvalrejected';
    /** @var string Issuance status: nobody decided in time. */
    public const ISSUANCE_EXPIRED = 'approvalexpired';

    /**
     * @var int How long after its deadline an expired request is still followed, in seconds.
     *
     * Credentium restores one for 30 days. The extra day covers a restore in the last
     * hours of that period, which the next status checks would otherwise miss.
     */
    private const RESTORE_WINDOW = 31 * DAYSECS;

    /** @var string[] Issuance status that each approval state leads to. */
    private const ISSUANCE_STATUS = [
        self::PENDING => self::ISSUANCE_AWAITING,
        self::APPROVED => 'issued',
        self::REJECTED => self::ISSUANCE_REJECTED,
        self::EXPIRED => self::ISSUANCE_EXPIRED,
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
        $expires = is_string($raw->expiresAt ?? null) ? strtotime($raw->expiresAt) : false;
        if (!is_string($state) || !isset(self::ISSUANCE_STATUS[$state]) || $expires === false) {
            return null;
        }
        return (object) ['state' => $state, 'expires' => $expires];
    }

    /**
     * Condition for tracking rows whose approval can still change.
     *
     * @return array [string $sql, array $params]
     */
    public static function open_sql(): array {
        return [
            '(approvalstate = :approvalpending OR (approvalstate = :approvalexpired AND approvalexpires > :approvallimit))',
            [
                'approvalpending' => self::PENDING,
                'approvalexpired' => self::EXPIRED,
                'approvallimit' => time() - self::RESTORE_WINDOW,
            ],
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
     * Until when an expired request can be restored in Credentium.
     *
     * @param \stdClass $issuance Issuance record.
     * @return int|null Timestamp, or null when it cannot be restored (any more).
     */
    public static function restorable_until(\stdClass $issuance): ?int {
        $deadline = self::expired_deadline($issuance);
        if ($deadline === null || $deadline + self::RESTORE_WINDOW <= time()) {
            return null;
        }
        return $deadline + self::RESTORE_WINDOW;
    }

    /**
     * Whether an administrator may send this issuance to Credentium (again).
     *
     * @param \stdClass $issuance Issuance record.
     * @return bool
     */
    public static function may_resend(\stdClass $issuance): bool {
        if ($issuance->status === self::ISSUANCE_EXPIRED) {
            return self::restorable_until($issuance) === null;
        }
        return in_array($issuance->status, ['pending', 'retrying', 'failed', self::ISSUANCE_REJECTED], true);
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
            return self::expired_deadline($issuance) === null || self::restorable_until($issuance) !== null;
        }
        return $issuance->status !== 'failed';
    }

    /**
     * Whether the issue task may submit this issuance as it stands.
     *
     * @param \stdClass $issuance Issuance record.
     * @return bool
     */
    public static function may_submit(\stdClass $issuance): bool {
        return in_array($issuance->status, ['pending', 'retrying', 'failed'], true);
    }

    /**
     * Store what Credentium reports about the approval of a request.
     *
     * Cron and a learner's page view can both bring the same answer, and an answer can
     * arrive late. A change is therefore decided under a lock against a fresh read, so
     * the issuance moves, and its event fires, once. An unchanged approval, which is
     * nearly every check, costs no query at all.
     *
     * @param \stdClass $row Tracking row; brought up to date for the caller.
     * @param \stdClass|null $approval Value of {@see self::from_api()}.
     * @return bool False when the answer is out of date or another process is storing
     *              one right now: the caller must then not use the rest of it either.
     */
    public static function apply(\stdClass $row, ?\stdClass $approval): bool {
        global $DB;
        if ($approval === null || self::is_stored($row, $approval)) {
            return true;
        }

        $factory = \core\lock\lock_config::get_lock_factory('local_credentium_claims');
        $lock = $factory->get_lock('approval_' . (int) $row->id, 3, 60);
        if (!$lock) {
            return false;
        }
        try {
            $current = $DB->get_record(claimable::TABLE, ['id' => $row->id]);
            if (!$current) {
                return false;
            }
            $decided = in_array($current->approvalstate, [self::APPROVED, self::REJECTED], true);
            if ($decided && $current->approvalstate !== $approval->state) {
                return false;
            }

            // The issuance first: if this stops half-way, the next check sees the
            // tracking row unchanged and does the rest.
            self::update_issuance($current, $approval->state);

            if ($current->approvalstate === self::EXPIRED && $approval->state !== self::EXPIRED) {
                // Restored. "Failed" outranks every other status, so it has to be lifted
                // explicitly before the request can progress again.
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
        foreach (['remotestatus', 'approvalstate', 'approvalexpires'] as $field) {
            $row->$field = $current->$field;
        }
        return true;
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

        $refused = in_array($state, [self::REJECTED, self::EXPIRED], true);
        $issuance->status = $status;
        $issuance->timeissued = $state === self::APPROVED ? time() : null;
        $issuance->errorcode = $refused ? 'approval-' . $state : null;
        $issuance->errormessage = null;
        $issuance->timemodified = time();
        $DB->update_record('local_credentium_issuances', $issuance);

        $context = \context_course::instance($issuance->courseid, IGNORE_MISSING);
        if (!$context) {
            return;
        }
        if ($state === self::APPROVED) {
            \local_credentium\event\credential_issued::create_from_issuance($issuance, $context)->trigger();
        } else if ($refused) {
            \local_credentium\event\credential_failed::create_from_issuance(
                $issuance,
                $context,
                $state === self::REJECTED
                    ? 'Rejected by an approver in Credentium'
                    : 'Not approved in Credentium before the deadline'
            )->trigger();
        }
    }

    /**
     * The approval deadline of an expired issuance.
     *
     * @param \stdClass $issuance Issuance record.
     * @return int|null Null when it did not expire, or its tracking row is gone.
     */
    private static function expired_deadline(\stdClass $issuance): ?int {
        global $DB;
        if ($issuance->status !== self::ISSUANCE_EXPIRED) {
            return null;
        }
        $deadline = $DB->get_field(claimable::TABLE, 'approvalexpires', [
            'userid' => $issuance->userid,
            'credentialkey' => $issuance->credentialid,
        ]);
        return $deadline ? (int) $deadline : null;
    }
}
