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
 * Debug view for credential issuance.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/lib.php');

use local_credentium\local\approval;
use local_credentium\task\issue_credential;

$id = required_param('id', PARAM_INT);

require_login();
require_capability('local/credentium:viewreports', context_system::instance());

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/local/credentium/debug.php', ['id' => $id]);
$PAGE->set_title('Debug Credential Issuance');
$PAGE->set_heading('Debug Credential Issuance');

echo $OUTPUT->header();

// Get the issuance record.
$issuance = $DB->get_record('local_credentium_issuances', ['id' => $id]);
if (!$issuance) {
    echo $OUTPUT->notification('Issuance record not found for ID: ' . (int)$id, 'error');
    echo $OUTPUT->footer();
    die();
}

// Get related records.
$user = $DB->get_record('user', ['id' => $issuance->userid]);
$course = $DB->get_record('course', ['id' => $issuance->courseid]);
$courseconfig = $DB->get_record('local_credentium_course_config', ['courseid' => $issuance->courseid]);

$tracking = $DB->get_record(
    'local_credentium_claims',
    ['userid' => $issuance->userid, 'credentialkey' => (string) $issuance->credentialid]
);
$approvaltext = empty($tracking->approvalstate)
    ? 'None'
    : $tracking->approvalstate . ($tracking->approvalexpires ? ', deadline ' . userdate($tracking->approvalexpires) : '');

echo html_writer::tag('h3', 'Issuance Details');
$table = new html_table();
$table->data = [
    ['ID', $issuance->id],
    ['User', ($user ? s(fullname($user)) : 'Deleted') . ' (ID: ' . $issuance->userid . ')'],
    ['Course', ($course ? format_string($course->fullname) : 'Deleted') . ' (ID: ' . $issuance->courseid . ')'],
    ['Template ID', s($issuance->templateid)],
    ['Status', get_string('status_' . $issuance->status, 'local_credentium')],
    ['Attempts', $issuance->attempts],
    ['Grade', $issuance->grade ?? 'N/A'],
    ['Time Created', userdate($issuance->timecreated)],
    ['Time Modified', userdate($issuance->timemodified)],
    ['Time Submitted', $issuance->timesubmitted ? userdate($issuance->timesubmitted) : 'Not submitted'],
    ['Time Issued', $issuance->timeissued ? userdate($issuance->timeissued) : 'Not issued'],
    ['Approval', $approvaltext],
    ['Credential ID', s($issuance->credentialid ?? 'None')],
    ['Error Code', s($issuance->errorcode ?? 'None')],
    ['Error Message', s($issuance->errormessage ?? 'None')],
];
echo html_writer::table($table);

// Course configuration.
echo html_writer::tag('h3', 'Course Configuration', ['class' => 'mt-4']);
if ($courseconfig) {
    $table = new html_table();
    $table->data = [
        ['Enabled', $courseconfig->enabled ? 'Yes' : 'No'],
        ['Template ID', s($courseconfig->templateid ?? 'None')],
        ['Min Grade', $courseconfig->mingrade ?? 'None'],
        ['Issuance Trigger', $courseconfig->issuancetrigger],
    ];
    echo html_writer::table($table);
} else {
    echo $OUTPUT->notification('No course configuration found', 'warning');
}

// Run the task at once and show what it does. Not for a request that needs a second thought
// first: the report's Retry asks for one.
$mayexecute = static fn(\stdClass $issuance): bool => local_credentium_is_enabled()
    && approval::may_resend($issuance)
    && $issuance->status !== approval::ISSUANCE_REJECTED
    && !approval::resend_is_risky($issuance);

if (optional_param('action', '', PARAM_ALPHA) === 'execute' && data_submitted() && confirm_sesskey()) {
    echo html_writer::tag('h3', 'Task Execution', ['class' => 'mt-4']);

    if (!$mayexecute($issuance) || !issue_credential::resend((int) $issuance->id, false)) {
        echo $OUTPUT->notification(get_string('retrynotallowed', 'local_credentium'), 'error');
    } else {
        $task = new issue_credential();
        $task->set_custom_data(['issuanceid' => $issuance->id]);

        $exception = null;
        ob_start();
        try {
            $task->execute();
        } catch (Throwable $e) {
            $exception = $e;
        }
        $output = ob_get_clean();

        $preformatted = ['class' => 'border p-3 bg-light', 'style' => 'max-height: 400px; overflow-y: auto;'];
        echo html_writer::tag('h4', 'Task Output', ['class' => 'mt-3']);
        echo html_writer::tag('pre', s($output), $preformatted);
        if ($exception) {
            echo $OUTPUT->notification('Task execution failed with exception: ' . s($exception->getMessage()), 'error');
            echo html_writer::tag('pre', s($exception->getTraceAsString()), $preformatted);
        }
    }

    $issuance = $DB->get_record('local_credentium_issuances', ['id' => $id], '*', MUST_EXIST);
    echo html_writer::tag('h4', 'Updated Status', ['class' => 'mt-4']);
    $statustable = new html_table();
    $statustable->data = [
        ['Status', get_string('status_' . $issuance->status, 'local_credentium')],
        ['Attempts', $issuance->attempts],
        ['Error Code', s($issuance->errorcode ?? 'None')],
        ['Error Message', s($issuance->errormessage ?? 'None')],
        ['Credential ID', s($issuance->credentialid ?? 'None')],
    ];
    echo html_writer::table($statustable);

    echo html_writer::tag('hr', '', ['class' => 'my-4']);
}

echo html_writer::tag('h3', 'API Connection Test', ['class' => 'mt-4']);
try {
    $resolvedconfig = local_credentium_resolve_category_config($issuance->courseid);

    $client = new \local_credentium\api\client(
        $resolvedconfig->apiurl ?? null,
        $resolvedconfig->apikey ?? null,
        $resolvedconfig->categoryid ?? null
    );
    echo $OUTPUT->notification('API client initialized successfully', 'success');

    // Try to get templates.
    echo html_writer::tag('p', 'Testing template fetch...');
    $templates = $client->get_templates(true);
    echo $OUTPUT->notification('Found ' . count($templates) . ' templates', 'success');

    // Check if template exists.
    $templatefound = false;
    foreach ($templates as $template) {
        if ($template->id == $issuance->templateid) {
            $templatefound = true;
            echo $OUTPUT->notification('Template ' . s($issuance->templateid) . ' found: ' . s($template->title), 'success');
            break;
        }
    }
    if (!$templatefound) {
        echo $OUTPUT->notification('Template ' . s($issuance->templateid) . ' NOT found in available templates!', 'error');
    }
} catch (Exception $e) {
    echo $OUTPUT->notification('API Error: ' . s($e->getMessage()), 'error');
    if (isset($e->debuginfo) && !empty($e->debuginfo)) {
        echo html_writer::tag('pre', s($e->debuginfo), ['class' => 'alert alert-warning']);
    }
}

// Actions.
echo html_writer::tag('h3', 'Actions', ['class' => 'mt-4']);

// Execute Task Now button (shows detailed output on same page).
if ($mayexecute($issuance)) {
    echo $OUTPUT->single_button(
        new moodle_url('/local/credentium/debug.php', ['id' => $issuance->id, 'action' => 'execute']),
        'Execute Task Now (Show Details)',
        'post'
    );
}

echo html_writer::link(
    new moodle_url('/local/credentium/index.php'),
    'Back to Report',
    ['class' => 'btn btn-secondary']
);

echo $OUTPUT->footer();
