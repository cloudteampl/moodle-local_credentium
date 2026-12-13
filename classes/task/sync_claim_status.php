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
 * Scheduled task that syncs Credentium credential claim statuses.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium\task;

use local_credentium\api\claim_client;
use local_credentium\local\approval;
use local_credentium\local\claimable;
use local_credentium\local\claim_config;
use local_credentium\local\notifier;

/**
 * Discovers issued credentials from the issuance records and polls Credentium for
 * their claim status.
 *
 * Every run leaves a machine-readable trace in the plugin configuration
 * (see {@see self::record_run()}) so the admin report can explain *why* a sync
 * produced no changes instead of leaving credentials apparently stuck.
 */
class sync_claim_status extends \core\task\scheduled_task {
    /** @var int Max rows discovered/polled per run (bounds cron time and third-party API load). */
    protected const MAX_PER_RUN = 1000;

    /**
     * @var int Wall-clock budget for the polling phase, in seconds.
     *
     * Row and batch limits bound how much work a run takes on, but not how long an
     * unresponsive API can make that work last: in category mode the run costs one
     * batch call per distinct key, each of those splits into chunks, and each chunk
     * brings its own retry ladder. claimsyncnow.php raises the PHP time limit to
     * 300s for a manual run, so without a budget a wide-enough site could hit it
     * mid-poll and die instead of redirecting with a diagnosis.
     *
     * The deadline is handed to the client, which refuses to start an attempt the
     * remaining time cannot finish, so the overshoot is one rounding second rather
     * than a figure that has to be re-derived whenever a retry constant changes.
     * Whatever is left unpolled keeps its older timechecked and is therefore first
     * in the queue on the next run.
     */
    protected const POLL_BUDGET = 150;

    /** @var string Run outcome: the sync completed (possibly with nothing to do). */
    public const RESULT_OK = 'ok';
    /** @var string Run outcome: the claim feature is switched off. */
    public const RESULT_DISABLED = 'disabled';
    /** @var string Run outcome: no API credentials are configured. */
    public const RESULT_NOTCONFIGURED = 'notconfigured';
    /** @var string Run outcome: at least one API call failed. */
    public const RESULT_ERROR = 'error';

    /** @var claim_client|null Injected client (for tests). */
    protected $client = null;

    /**
     * @var bool Whether this run only follows approvals.
     *
     * With the claim feature off nobody is reminded to claim anything, but the issuance
     * report still has to learn what the approvers decided.
     */
    protected $approvalsonly = false;

    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_syncclaimstatus', 'local_credentium');
    }

    /**
     * Inject an API client (used by unit tests).
     *
     * @param claim_client $client The client to use.
     * @return void
     */
    public function set_client(claim_client $client): void {
        $this->client = $client;
    }

    /**
     * Resolve the API client for one set of credentials, honouring test injection.
     *
     * @param \stdClass $config Credentials {apiurl, apikey}.
     * @return claim_client
     */
    protected function get_client(\stdClass $config): claim_client {
        return $this->client ?? new claim_client($config->apiurl, $config->apikey);
    }

    /**
     * Run the sync: discover new candidates, then poll their remote status.
     *
     * @return void
     */
    public function execute() {
        require_once(__DIR__ . '/../../lib.php');

        local_credentium_reload_config();
        claim_config::reset_cache();

        $this->approvalsonly = !local_credentium_claim_enabled();
        if ($this->approvalsonly && !(local_credentium_is_enabled() && approval::has_open())) {
            mtrace('Credentium claim status checks are disabled; nothing to do.');
            $this->record_run(self::RESULT_DISABLED);
            return;
        }

        if ($this->client === null && !claim_config::is_usable()) {
            mtrace('No Credentium API credentials are configured; skipping.');
            $this->record_run(self::RESULT_NOTCONFIGURED);
            return;
        }

        try {
            $this->discover();
            $this->poll();
        } catch (\Throwable $e) {
            // Polling records its own outcome, but a hard failure anywhere would leave
            // the report showing the previous run's result as if it were current.
            $this->record_run(self::RESULT_ERROR, ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Import newly issued credentials from the issuance records into the tracking table.
     *
     * @return void
     */
    protected function discover(): void {
        $new = 0;
        foreach ($this->fetch_source_issuances(self::MAX_PER_RUN) as $issuance) {
            $courseid = isset($issuance->courseid) && $issuance->courseid !== null ? (int) $issuance->courseid : null;
            $issuanceid = isset($issuance->id) ? (int) $issuance->id : null;
            // The deadline is not known here; the poll that follows fills it in.
            $waits = ($issuance->status ?? '') === approval::ISSUANCE_AWAITING;
            $tracked = claimable::record_candidate(
                (int) $issuance->userid,
                (string) $issuance->credentialid,
                $issuanceid,
                $courseid,
                $waits ? (object) ['state' => approval::PENDING, 'expires' => null] : null
            );
            if ($tracked) {
                $new++;
            }
        }
        mtrace("Discovered {$new} new credential(s) to track.");
    }

    /**
     * Read accepted requests from the issuances table.
     *
     * Isolated as its own method so tests can supply source data directly.
     *
     * @param int $limit Maximum rows to return this run.
     * @return \stdClass[] Rows with id, userid, courseid, credentialid, status.
     */
    protected function fetch_source_issuances(int $limit): array {
        global $DB;
        // Only fetch accepted requests we are not already tracking, bounded per run. Those
        // waiting for approval are normally tracked from the moment they were accepted.
        // A single indexed anti-join replaces one record_exists() round-trip per source row.
        $statuses = $this->approvalsonly ? [approval::ISSUANCE_AWAITING] : ['issued', approval::ISSUANCE_AWAITING];
        [$insql, $params] = $DB->get_in_or_equal($statuses, SQL_PARAMS_NAMED, 'status');
        $sql = "SELECT i.id, i.userid, i.courseid, i.credentialid, i.status
                  FROM {local_credentium_issuances} i
                 WHERE i.status $insql
                   AND i.credentialid IS NOT NULL
                   AND i.credentialid <> :empty
                   AND NOT EXISTS (
                       SELECT 1
                         FROM {local_credentium_claims} s
                        WHERE s.userid = i.userid
                          AND s.credentialkey = i.credentialid)
              ORDER BY i.id ASC";
        return $DB->get_records_sql($sql, $params + ['empty' => ''], 0, $limit);
    }

    /**
     * Poll Credentium for the status of all non-terminal tracked credentials.
     *
     * Rows are grouped by the credentials that apply to them, so a site running in
     * category mode (one API key per category) is polled with one batch call per
     * distinct key rather than one wrong call for everything.
     *
     * @return void
     */
    protected function poll(): void {
        $rows = claimable::get_pollable(self::MAX_PER_RUN, $this->approvalsonly);
        if (empty($rows)) {
            mtrace('No credentials pending a claim status check.');
            $this->record_run(self::RESULT_OK);
            return;
        }

        $groups = [];
        // Credentials not tried yet, and those tried last, by row id.
        $candidates = [];
        $asked = [];
        $ask = static function (\stdClass $row) use (&$groups, &$candidates, &$asked): void {
            $asked[$row->id] = array_key_first($candidates[$row->id]);
            $config = $candidates[$row->id][$asked[$row->id]];
            unset($candidates[$row->id][$asked[$row->id]]);
            $groupkey = sha1($config->apiurl . "\0" . $config->apikey);
            $groups[$groupkey] ??= ['config' => $config, 'rows' => []];
            $groups[$groupkey]['rows'][] = $row;
        };
        $unresolved = 0;
        $unresolvedids = [];
        foreach ($rows as $row) {
            $candidates[$row->id] = $this->candidates($row);
            if (empty($candidates[$row->id])) {
                $unresolved++;
                // Stamp these too: without it, a credential that can never resolve
                // credentials (deleted course, unconfigured category, no global
                // fallback) would keep timechecked = 0 and, being polled in
                // timechecked ASC order, permanently occupy the head of the queue.
                $unresolvedids[] = (int) $row->id;
                continue;
            }
            $ask($row);
        }
        claimable::mark_checked($unresolvedids);

        $polled = 0;
        $updated = 0;
        $unmatched = 0;
        $unanswered = 0;
        $notifiedtotal = 0;
        $notifyfailedtotal = 0;
        $error = null;
        $errorkind = null;
        $refusal = null;

        // Once the service, the rate limit, or the route to it has demonstrably failed,
        // retrying each remaining group repeats a wait we already know the outcome of.
        // In category mode that is one full retry ladder per distinct API key. Auth and
        // request failures are per-key, so they say nothing about the next key and do
        // not degrade. This bounds the retrying; POLL_BUDGET bounds the run itself.
        $degraded = false;
        $deadline = microtime(true) + self::POLL_BUDGET;

        // Not a foreach: a row that one organisation does not know joins the group of the next.
        while ($group = array_shift($groups)) {
            if (microtime(true) >= $deadline) {
                // Out of budget. These rows are deliberately left unstamped: their older
                // timechecked puts them at the head of the next run's queue.
                $unanswered += count($group['rows']);
                continue;
            }

            $client = $this->get_client($group['config']);
            if ($degraded) {
                $client->set_max_attempts(1);
            }
            // The client enforces the deadline per attempt and per batch chunk, so the
            // bound holds however many chunks and retries a group turns out to need.
            $client->set_deadline($deadline);

            $keys = [];
            foreach ($group['rows'] as $row) {
                $keys[$row->credentialkey] = true;
            }
            $statuses = $client->get_status_batch(array_keys($keys));
            $degraded = $degraded || in_array(
                $client->get_last_failure_kind(),
                [claim_client::FAIL_SERVER, claim_client::FAIL_NETWORK, claim_client::FAIL_BUSY],
                true
            );
            // Ids whose batch call failed outright. Without this split every row of a
            // failed run was counted as "Credentium did not recognise this identifier",
            // which sent admins to check their API key during a Credentium outage.
            $noanswer = array_fill_keys($client->get_last_unanswered_ids(), true);

            $settledbefore = $polled;
            $unreported = [];
            $notified = 0;
            $notifyfailed = 0;
            $refused = $client->last_error_was_auth();
            foreach ($group['rows'] as $row) {
                $known = isset($statuses[$row->credentialkey]);
                $unknown = !$known && ($refused || !isset($noanswer[$row->credentialkey]));
                if ($unknown && !empty($candidates[$row->id])) {
                    // Then it was requested with other credentials.
                    $ask($row);
                    continue;
                }
                $polled++;
                if ($known) {
                    claimable::remember_key($row, $asked[$row->id]);
                    $becameready = claimable::apply_snapshot($row, $statuses[$row->credentialkey]);
                    if ($becameready && !$this->approvalsonly) {
                        // Best-effort push; a failure is counted so the report can flag it.
                        if (notifier::credential_ready($row)) {
                            $notified++;
                        } else {
                            $notifyfailed++;
                        }
                    }
                    $updated++;
                } else if (isset($noanswer[$row->credentialkey])) {
                    $unanswered++;
                    $unreported[] = (int) $row->id;
                } else {
                    $unmatched++;
                    $unreported[] = (int) $row->id;
                }
            }
            if ($notified > 0) {
                mtrace('Notified ' . $notified . ' learner(s) of a newly claimable credential.');
            }
            if ($notifyfailed > 0) {
                mtrace('Failed to notify ' . $notifyfailed . ' learner(s) of a claimable credential.');
            }
            $notifiedtotal += $notified;
            $notifyfailedtotal += $notifyfailed;
            // Stamp the ones the API stayed silent about so the poll queue keeps moving.
            claimable::mark_checked($unreported);

            if ($polled === $settledbefore) {
                // Each of these credentials is yet to be asked about with another key. That this
                // one was refused matters only if none of those knows them either.
                $refusal ??= $client->get_last_error();
            } else if ($error === null) {
                // The kind must travel with the message it describes, or a later group's
                // success would leave the report advising on the wrong kind of failure.
                $error = $client->get_last_error();
                $errorkind = $client->get_last_failure_kind();
            }
        }

        if ($error === null && $refusal !== null && $unmatched > 0) {
            $error = $refusal;
            $errorkind = claim_client::FAIL_AUTH;
        }

        mtrace('Polled ' . $polled . ' credential(s); updated ' . $updated . '.');
        if ($unmatched > 0) {
            mtrace('Credentium did not recognise ' . $unmatched . ' identifier(s).');
        }
        if ($unanswered > 0) {
            // Covers both "the call failed" and "the run ran out of budget before
            // reaching this group": from the credential's point of view, the same thing.
            mtrace('Could not check ' . $unanswered . ' credential(s) this run; they stay pending.');
        }
        if ($unresolved > 0) {
            mtrace('Skipped ' . $unresolved . ' credential(s) with no usable API credentials.');
        }
        if ($error !== null) {
            mtrace('Last API error: ' . $error);
        }

        $this->record_run($error === null ? self::RESULT_OK : self::RESULT_ERROR, [
            'polled' => $polled,
            'updated' => $updated,
            'unmatched' => $unmatched,
            'unanswered' => $unanswered,
            'unresolved' => $unresolved,
            'notified' => $notifiedtotal,
            'notifyfailed' => $notifyfailedtotal,
            'error' => $error,
            'errorkind' => $errorkind,
        ]);
    }

    /**
     * Credentials that one tracked credential may have been requested with.
     *
     * @param \stdClass $row Tracking row.
     * @return \stdClass[] {apiurl, apikey}, see {@see claim_config::candidates()}.
     */
    protected function candidates(\stdClass $row): array {
        if ($this->client !== null) {
            // A client was injected (tests): the credentials are irrelevant but a group
            // key is still needed, so return a stable placeholder.
            return [(object) ['apiurl' => 'injected', 'apikey' => 'injected']];
        }
        return claim_config::candidates($row);
    }

    /**
     * Persist a machine-readable summary of this run for the admin report.
     *
     * @param string $result One of the RESULT_* constants.
     * @param array $counters Optional counters: polled, updated, unmatched, unanswered,
     *                        unresolved, notified, notifyfailed, error, errorkind.
     * @return void
     */
    protected function record_run(string $result, array $counters = []): void {
        set_config('claimlastrun', time(), 'local_credentium');
        set_config('claimlastrunresult', $result, 'local_credentium');
        set_config('claimlastrunpolled', (int) ($counters['polled'] ?? 0), 'local_credentium');
        set_config('claimlastrunupdated', (int) ($counters['updated'] ?? 0), 'local_credentium');
        set_config('claimlastrununmatched', (int) ($counters['unmatched'] ?? 0), 'local_credentium');
        set_config('claimlastrununanswered', (int) ($counters['unanswered'] ?? 0), 'local_credentium');
        set_config('claimlastrununresolved', (int) ($counters['unresolved'] ?? 0), 'local_credentium');
        set_config('claimlastrunnotified', (int) ($counters['notified'] ?? 0), 'local_credentium');
        set_config('claimlastrunnotifyfailed', (int) ($counters['notifyfailed'] ?? 0), 'local_credentium');
        set_config('claimlastrunerror', (string) ($counters['error'] ?? ''), 'local_credentium');
        set_config('claimlastrunerrorkind', (string) ($counters['errorkind'] ?? ''), 'local_credentium');
    }
}
