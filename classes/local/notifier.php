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
 * Sends the "credential ready to claim" learner notification.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium\local;

/**
 * Wraps Moodle's Message API so the sync task can nudge a learner exactly once,
 * the moment one of their credentials becomes ready to claim.
 */
class notifier {
    /** @var string Message provider name (matches db/messages.php). */
    public const PROVIDER = 'credentialready';

    /**
     * Notify the owner of a tracking row that their credential is ready to claim.
     *
     * Delivered through the bell (popup) and email, per the learner's messaging
     * preferences. Failure is swallowed and logged: a notification hiccup must never
     * abort a cron sync mid-run.
     *
     * @param \stdClass $row Tracking row (must include userid; courseid optional).
     * @return bool True when a message was handed to the Message API.
     */
    public static function credential_ready(\stdClass $row): bool {
        global $DB, $SESSION;

        $language = $SESSION->forcelang ?? '';
        // The whole body is guarded: a notification is best-effort (the banner and the
        // user-menu entry surface the credential regardless), and must never abort a
        // cron sync mid-batch. Any failure is logged so it leaves a trail.
        try {
            $user = \core_user::get_user((int) $row->userid);
            if (!$user || $user->deleted || !empty($user->suspended)) {
                return false;
            }

            force_current_language($user->lang);
            $coursename = '';
            $coursenamehtml = '';
            if (!empty($row->courseid)) {
                $fetched = $DB->get_field('course', 'fullname', ['id' => $row->courseid]);
                if ($fetched !== false) {
                    // Explicit system context so formatting never depends on $PAGE state.
                    $context = \context_system::instance();
                    // Twice: the plain-text body must not carry HTML entities.
                    $coursename = format_string($fetched, true, ['context' => $context, 'escape' => false]);
                    $coursenamehtml = format_string($fetched, true, ['context' => $context]);
                }
            }

            $url = new \moodle_url('/local/credentium/mycredentials.php');
            $body = static fn(string $course): string => ($course !== '')
                ? get_string('message_ready_body_course', 'local_credentium', (object) ['course' => $course])
                : get_string('message_ready_body', 'local_credentium');
            $linktext = get_string('message_ready_linktext', 'local_credentium');

            $message = new \core\message\message();
            $message->component = 'local_credentium';
            $message->name = self::PROVIDER;
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->notification = 1;
            $message->courseid = !empty($row->courseid) ? (int) $row->courseid : SITEID;
            $message->subject = get_string('message_ready_subject', 'local_credentium');
            // A learner should be able to act straight from the message: the HTML body
            // carries a real link (the popup renders HTML), and the plain-text body
            // spells the URL out for text-only email clients.
            $message->fullmessage = $body($coursename) . "\n\n" . $linktext . ': ' . $url->out(false);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = \html_writer::tag('p', $body($coursenamehtml))
                . \html_writer::tag('p', \html_writer::link($url, $linktext));
            $message->smallmessage = get_string('message_ready_small', 'local_credentium');
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('nav_mycredentials', 'local_credentium');

            return message_send($message) !== false;
        } catch (\Throwable $e) {
            require_once(__DIR__ . '/../../lib.php');
            local_credentium_log('Credential-ready notification failed', [
                'userid' => (int) $row->userid,
                'error' => $e->getMessage(),
            ]);
            return false;
        } finally {
            force_current_language($language);
        }
    }
}
