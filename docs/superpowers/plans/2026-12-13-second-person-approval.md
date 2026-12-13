# Second-person approval Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Moodle shows truthfully that a credential waits for, passed, or was refused by a second person's approval in Credentium, and never causes a second credential.

**Architecture:** One new class, `\local_credentium\local\approval`, owns the vocabulary, the rules (what may be sent again, what is still worth polling) and the single write path that moves a tracking row and its issuance together. The issue task, the sync task, the page refresher and the admin pages ask it.

**Tech Stack:** PHP 8.2+, Moodle 4.5 and 5.1–5.3, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-13-second-person-approval-design.md`

## Global Constraints

- Issuance statuses: `awaitingapproval`, `approvalrejected`, `approvalexpired` (letters only: the report filter is `PARAM_ALPHA`; column width 20).
- Restore window: 30 days after the deadline, plus 1 day of margin.
- Every string exists in EN and PL (`lang_test`); phpcs and phpdoc are blocking in CI.
- Version `2026121300`, release `3.3.0`.
- A request without `approval` behaves exactly as in 3.2.1.

## Review Focus

1. A poll answer that arrives late (`pending` after `approved`) must not undo the decision or fire `credential_issued` twice.
2. An error after Credentium accepted the request must not submit it again.
3. Approving 200 waiting requests at once must not exhaust the hourly rate limit.
4. After an administrator sends a rejected request again, an answer about the old request must not change the new one, and the learner must not see both.
5. The claim feature is switched off: the report must still learn of the decision, and the learner must get no reminder.

---

### Task 1: Schema and the approval rules

**Files:** `db/install.xml`, `db/upgrade.php`, `version.php`, create `classes/local/approval.php`, test `tests/approval_test.php`

**Interfaces — produces:**
- `local_credentium_claims.approvalstate` char(20) null, `.approvalexpires` int(10) null; `local_credentium_issuances.timesubmitted` int(10) null (upgrade copies `timeissued`).
- `approval::PENDING|APPROVED|REJECTED|EXPIRED`; `approval::ISSUANCE_AWAITING|ISSUANCE_REJECTED|ISSUANCE_EXPIRED`
- `approval::from_api(mixed $raw): ?\stdClass` `{state: string, expires: int}`; null when absent, unknown or malformed
- `approval::open_sql(): array [string $sql, array $params]` rows waiting, or expired and restorable
- `approval::has_open(): bool`
- `approval::restorable_until(\stdClass $issuance): ?int` null when it cannot be restored (any more)
- `approval::may_resend(\stdClass $issuance): bool` administrator; `approval::blocks_new_request(\stdClass $issuance): bool` course completion; `approval::may_submit(\stdClass $issuance): bool` the task
- `approval::apply(\stdClass $row, ?\stdClass $approval): bool` false when another process holds the row

- [ ] Tests first: parsing (fractional seconds, unknown state, missing deadline); the rules for each status, with a deadline 29 and 32 days ago; `apply` for pending→approved, →rejected, →expired, expired→pending (remote status back to `processing`), late `pending` after `approved` ignored and one `credential_issued` event in total, a superseded request leaves the issuance alone
- [ ] Implement; run `approval_test`; commit

### Task 2: API clients

**Files:** `classes/api/client.php`, `classes/api/claim_client.php`, tests `tests/client_test.php` (new), `tests/claim_client_test.php`

**Interfaces — produces:** `client::issue_credential()` returns `{credential_id, approval}`; `get_status_batch()` snapshots gain `approval` (both from `approval::from_api`).

- [ ] Tests first: URL ends `/credential-issue-requests`; id and approval are read; a 2xx without `issueRequestId` throws; the API's `error` text reaches the exception; a batch result with and without `approval`
- [ ] Implement; run; commit

### Task 3: Issue task, observer, rate limit

**Files:** `classes/task/issue_credential.php`, `classes/observer.php`, `classes/local/claimable.php`, tests `tests/issue_credential_test.php` (new), `tests/observer_test.php`

**Interfaces — produces:** `claimable::record_candidate(..., ?\stdClass $approval = null)`, `claimable::forget_refused(int $issuanceid, string $currentkey): void`

- [ ] Tests first: accepted without approval is unchanged; accepted with approval gives `awaitingapproval`, a tracking row, no `credential_issued`, and the awaiting message; a waiting or refused issuance is not submitted; a failure after acceptance does not submit again; the rate limit counts waiting requests and not freshly approved ones; completion does not re-submit waiting/rejected/restorable, and does after the window
- [ ] Implement: only the API call stays inside `try`; run; commit

### Task 4: Status sync and learner page

**Files:** `classes/local/claimable.php`, `classes/task/sync_claim_status.php`, `classes/local/status_refresher.php`, `claim.php`, `mycredentials.php`, tests `tests/claimable_test.php`, `tests/sync_claim_status_test.php`, `tests/status_refresher_test.php`

**Interfaces — produces:** `claimable::apply_snapshot(\stdClass $row, \stdClass $snapshot): bool` (approval first, then `apply_remote_status`), `claimable::get_pollable(int $limit = 0, bool $approvalsonly = false)`, `claimable::display_status(\stdClass $row): string`

- [ ] Tests first: expired stays pollable inside the window and not after; restore, approve, issue notifies once; refused rows are listed last, technical failures stay hidden; with the claim feature off only approvals are followed and nobody is notified
- [ ] Implement; run; commit

### Task 5: Admin pages, strings, privacy, docs, version

**Files:** `index.php`, `debug.php`, `claimreport.php`, `lang/*/local_credentium.php`, `classes/privacy/provider.php`, `README.md`, `CHANGELOG.md`, `CLAUDE.md`, `version.php`

- [ ] Report: filter, badge, deadline, summary, notice where to approve; Send again per `may_resend`, with a confirmation for rejected
- [ ] Privacy metadata and export carry the approval state
- [ ] Full PHPUnit run, phpcs, phpdoc; upgrade from 3.2.1 on a real database; pages rendered in a browser; commit; PR
