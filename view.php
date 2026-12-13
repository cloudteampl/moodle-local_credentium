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
 * View credential details.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/gradelib.php');
require_once(__DIR__ . '/lib.php');

use local_credentium\local\approval;

$id = required_param('id', PARAM_INT);

require_login();

$issuance = $DB->get_record('local_credentium_issuances', ['id' => $id], '*', MUST_EXIST);

// Learners see their own; everybody else needs access to the reports.
$mayreport = has_capability('local/credentium:viewreports', context_system::instance());
if ($issuance->userid != $USER->id) {
    require_capability('local/credentium:viewreports', context_system::instance());
} else if (!$mayreport) {
    require_capability('local/credentium:viewowncredentials', context_user::instance($USER->id));
}

// The course may be gone; its credentials are not.
$context = context_course::instance($issuance->courseid, IGNORE_MISSING) ?: context_system::instance();
$PAGE->set_context($context);
$PAGE->set_url('/local/credentium/view.php', ['id' => $id]);
$PAGE->set_title(get_string('viewcredential', 'local_credentium'));
$PAGE->set_heading(get_string('viewcredential', 'local_credentium'));

$user = $DB->get_record('user', ['id' => $issuance->userid], '*', MUST_EXIST);
$coursename = $DB->get_field('course', 'fullname', ['id' => $issuance->courseid]);
$template = $DB->get_field_select(
    'local_credentium_templates_cache',
    'MAX(name)',
    'templateid = :templateid AND COALESCE(categoryid, 0) = :categoryid',
    ['templateid' => $issuance->templateid, 'categoryid' => (int) $issuance->categoryid]
);

// Why it was not approved is between the organisation and its approvers.
$refused = in_array($issuance->status, [approval::ISSUANCE_REJECTED, approval::ISSUANCE_EXPIRED], true);
$status = $refused && !$mayreport
    ? get_string('mycredentials_notissued', 'local_credentium')
    : get_string('status_' . $issuance->status, 'local_credentium');

$details = [
    get_string('user') => s(fullname($user)),
    get_string('course') => $coursename === false
        ? get_string('coursedeleted', '', $issuance->courseid)
        : format_string($coursename, true, ['context' => $context]),
    get_string('credentialtemplate', 'local_credentium') => s($template ?: $issuance->templateid),
    get_string('credentialid', 'local_credentium') => s($issuance->credentialid ?? '-'),
    get_string('status', 'local_credentium') => $status,
];
if (!is_null($issuance->grade)) {
    $gradeitem = $coursename === false ? false : grade_item::fetch_course_item($issuance->courseid);
    $details[get_string('grade', 'local_credentium')] = $gradeitem && $gradeitem->grademax > 0
        ? format_float($issuance->grade / $gradeitem->grademax * 100, 2) . '%'
        : format_float($issuance->grade, 2);
}
if ($issuance->timeissued) {
    $details[get_string('issuedate', 'local_credentium')] = userdate($issuance->timeissued);
}

echo $OUTPUT->header();

echo html_writer::start_div('card');
echo html_writer::tag('h5', get_string('credentialdetails', 'local_credentium'), ['class' => 'card-header']);
echo html_writer::start_div('card-body');
foreach ($details as $label => $value) {
    echo html_writer::tag('p', html_writer::tag('strong', $label . ':') . ' ' . $value);
}
echo html_writer::end_div();
echo html_writer::end_div();

if ($issuance->userid == $USER->id && local_credentium_claim_enabled()) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/local/credentium/mycredentials.php'),
        get_string('mycredentials', 'local_credentium'),
        ['class' => 'btn btn-primary mt-3']
    ));
}
$backurl = new moodle_url($mayreport ? '/local/credentium/index.php' : '/my/');
echo html_writer::tag('p', html_writer::link($backurl, get_string('back'), ['class' => 'btn btn-secondary mt-3']));

echo $OUTPUT->footer();
