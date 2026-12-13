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
 * Scheduled task to process pending credentials.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium\task;

/**
 * Scheduled task that gives a new adhoc task to pending credentials that lost theirs.
 */
class process_pending_credentials extends \core\task\scheduled_task {
    /** @var int How many credentials to queue per run. */
    private const MAX_PER_RUN = 50;

    /** @var int How long an interrupted retry is picked up again by itself, in seconds. */
    private const RETRY_AGE = 7 * DAYSECS;

    /**
     * Get the name of the task.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task:processpending', 'local_credentium');
    }

    /**
     * Execute the task.
     */
    public function execute() {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/local/credentium/lib.php');
        local_credentium_reload_config();

        if (!get_config('local_credentium', 'enabled')) {
            mtrace('Credentium integration is disabled.');
            return;
        }

        // Every issuance gets its task when it is created, and each retry when it is due. This
        // is for those that lost it. A retry nobody has looked at for weeks is left to an
        // administrator, who may have issued the credential by hand since.
        $queued = issue_credential::queued();
        $issuances = $DB->get_recordset_select(
            'local_credentium_issuances',
            'status = :pending OR (status = :retrying AND timemodified > :since)',
            ['pending' => 'pending', 'retrying' => 'retrying', 'since' => time() - self::RETRY_AGE],
            'timecreated ASC',
            'id, userid, courseid'
        );
        $count = 0;
        foreach ($issuances as $issuance) {
            if (isset($queued[(int) $issuance->id])) {
                continue;
            }
            issue_credential::insert_task((int) $issuance->id, 0);
            mtrace("Queued credential issuance for user {$issuance->userid} in course {$issuance->courseid}");
            if (++$count >= self::MAX_PER_RUN) {
                break;
            }
        }
        $issuances->close();

        mtrace("Finished: {$count} credential(s) had no task waiting.");
    }
}
