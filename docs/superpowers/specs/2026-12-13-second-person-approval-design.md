# Second-person approval (plugin 3.3.0)

- **Status:** approved by the owner on 2026-12-13 (variant A for what learners see)
- **Credentium side:** issuer 1.21.0, on PROD since 2026-12-07. Contract:
  `Docs/api/public-api.md`, "Approval by a second person"; rule that gates the add-on
  for Moodle customers: `Docs/compliance/akceptacja-druga-osoba.md`, point 2.

## Intent

An organisation with the "Second-person approval" add-on makes every issuance that
comes through the API wait until another person approves it in the Credentium issuer
panel. CloudTeam does not grant the add-on to organisations that issue through Moodle
until this plugin handles it. 3.3.0 removes that obstacle: Moodle must say truthfully
where each credential stands, and must never cause a second one.

## What is wrong in 3.2.1

1. The moment a request is accepted the plugin records it as `issued`, fires
   `credential_issued` and tells the learner "You've earned a digital credential,
   normally ready within 15 minutes". The request may wait up to 60 days and be refused.
2. `failed` is final. A batch that expired can be restored in Credentium for 30 days
   under the same request id; the plugin never notices.
3. Sending an expired request again within those 30 days can produce a second credential.

## Contract used

`approval` object on the 202 of `POST /api/credential-issue-requests` and on each result
of `POST /api/credential-issue-requests/statuses`; absent when no approval was needed.

| `approval.state` | `status` | Final? |
|---|---|---|
| `pending` | `processing` | no |
| `approved` | as without approval | the decision is |
| `rejected` | `failed` | yes |
| `expired` | `failed` | no: restorable until 30 days after `expiresAt` |

The API has no operation to approve or reject, and never exposes the approver's comment.

## Design

**Submitting.** The issue task calls `POST /api/credential-issue-requests` instead of the
legacy `/credential/issue` (same scope, same payload, same server-side effect).

**Issuance statuses** (admin report) gain three values:

| Value | Meaning | Send again? |
|---|---|---|
| `awaitingapproval` | filed, nobody decided yet | never |
| `approvalrejected` | an approver refused it | by an administrator, after a warning |
| `approvalexpired` | nobody decided in time | only once it can no longer be restored |

`issued` and the `credential_issued` event come only after approval. A course completion
never re-submits a request that is waiting, was rejected, or can still be restored.

**Tracking.** `local_credentium_claims` stores the approval state and deadline. The status
sync keeps polling an expired request and follows it back to waiting when it is restored.
It stops only when Credentium still answers "expired" 30 days after the deadline plus one
day of margin; the row is then `closed`. The clock alone does not close it: while cron was
down the request may have been restored and issued. Sending again and cleaning up old
records wait for the same confirmation. An "expired" answer older than a restore is
recognised by its earlier deadline and ignored. This also runs when the claim
feature is switched off (without learner reminders), because the admin report depends on it.

**Rate limit.** Counted from the time a request was submitted, not issued: otherwise
waiting requests would not count, and approving a batch would block the next hour.

**Learners** (variant A). "Awaiting approval" on My credentials and one message saying so
instead of "You've earned…". After a refusal or an expiry: "Not issued. Contact your
teacher", with no message. Once approved and issued: the usual "ready to claim" message.

**Without the add-on** nothing changes for anyone.

## Non-goals

- Approving or rejecting from Moodle.
- Showing the approver's comment.
- Approval of revocations (the plugin does not revoke).
- Organisational units (`unitId`).

## Approaches considered

1. **New submit endpoint and the existing batch poll (chosen).** Knows immediately that a
   request waits, so nothing false is ever shown or sent.
2. Keep the legacy endpoint, learn about approval from the poll. Smaller change, but the
   learner would still get the wrong message up to 15 minutes before the first poll.
3. Derive it from `failureCode` of the single-status endpoint. One call per credential, and
   the batch endpoint already carries the state.
