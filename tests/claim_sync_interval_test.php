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
 * Unit tests for the configurable status-check interval.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium;

/**
 * Tests for the sync interval helpers in lib.php.
 *
 * @covers ::local_credentium_apply_claim_sync_interval
 * @covers ::local_credentium_get_claim_sync_interval
 * @covers ::local_credentium_claim_sync_lock_resource
 */
final class claim_sync_interval_test extends \advanced_testcase {
    public function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest(true);
        require_once($CFG->dirroot . '/local/credentium/lib.php');
    }

    public function test_default_schedule_is_every_fifteen_minutes(): void {
        $this->assertSame(15, local_credentium_get_claim_sync_interval());
    }

    /**
     * Every offered interval must survive a write/read round trip.
     *
     * @param int $minutes Interval to apply.
     * @dataProvider interval_provider
     */
    public function test_interval_round_trip(int $minutes): void {
        $this->assertTrue(local_credentium_apply_claim_sync_interval($minutes));
        $this->assertSame($minutes, local_credentium_get_claim_sync_interval());
    }

    /**
     * Each selectable interval.
     *
     * @return array[] Rows of [minutes].
     */
    public static function interval_provider(): array {
        $rows = [];
        foreach ([5, 10, 15, 30, 60, 120, 240] as $minutes) {
            $rows['every ' . $minutes . ' minutes'] = [$minutes];
        }
        return $rows;
    }

    public function test_unknown_interval_is_rejected(): void {
        $this->assertFalse(local_credentium_apply_claim_sync_interval(7));
        // The schedule must be left exactly as it was.
        $this->assertSame(15, local_credentium_get_claim_sync_interval());
    }

    /**
     * A schedule that the settings page does not offer is reported as custom, not rounded.
     *
     * @param string $minute Minute field.
     * @param string $hour Hour field.
     * @param string $dayofweek Day of week field.
     * @dataProvider custom_schedule_provider
     */
    public function test_hand_edited_schedule_reads_back_as_custom(string $minute, string $hour, string $dayofweek): void {
        $task = local_credentium_get_claim_sync_task();
        $task->set_minute($minute);
        $task->set_hour($hour);
        $task->set_day_of_week($dayofweek);
        $task->set_customised(true);
        \core\task\manager::configure_scheduled_task($task);

        $this->assertNull(
            local_credentium_get_claim_sync_interval(),
            'A schedule that is not a simple interval must not be misreported as one.'
        );
    }

    /**
     * Schedules that only Scheduled tasks can set.
     *
     * @return array
     */
    public static function custom_schedule_provider(): array {
        return [
            'once a day' => ['7', '3', '*'],
            'every 20 minutes' => ['*/20', '*', '*'],
            'every 3 hours' => ['0', '*/3', '*'],
            'on weekdays' => ['*/15', '*', '1-5'],
        ];
    }

    public function test_manual_run_locks_the_same_resource_as_cron(): void {
        global $DB;

        // Cron locks on the classname exactly as stored in task_scheduled. Look it up
        // from the component's registered tasks so the assertion cannot pass by simply
        // restating the derivation it is meant to check. The plugin registers several
        // tasks, so pick the claim sync among them by its distinctive name.
        $classnames = $DB->get_fieldset_select(
            'task_scheduled',
            'classname',
            'component = :component',
            ['component' => 'local_credentium']
        );
        $stored = null;
        foreach ($classnames as $classname) {
            if (strpos($classname, 'sync_claim_status') !== false) {
                $stored = $classname;
            }
        }

        $this->assertNotNull($stored, 'The claim sync task must be registered.');
        $this->assertSame($stored, local_credentium_claim_sync_lock_resource());
    }

    public function test_applying_an_interval_marks_the_task_customised(): void {
        local_credentium_apply_claim_sync_interval(5);

        // The customised flag comes back as the raw stored value ('1'), not a boolean.
        $task = local_credentium_get_claim_sync_task();
        $this->assertTrue(
            (bool) $task->is_customised(),
            'A plugin upgrade must not silently reset an admin-chosen interval.'
        );
    }
}
