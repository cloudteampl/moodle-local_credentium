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
 * Category settings page for Credentium integration.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/formslib.php');
require_once(__DIR__ . '/lib.php');

use local_credentium\local\settings;

$categoryid = required_param('id', PARAM_INT);

$category = $DB->get_record('course_categories', ['id' => $categoryid], '*', MUST_EXIST);
$context = context_coursecat::instance($category->id);

require_login();
require_capability('local/credentium:managecategory', $context);

$PAGE->set_url('/local/credentium/category_settings.php', ['id' => $categoryid]);
$PAGE->set_context($context);
$PAGE->set_title(get_string('categorysettings', 'local_credentium'));
$PAGE->set_heading(format_string($category->name, true, ['context' => $context]));
$PAGE->set_pagelayout('admin');
$PAGE->navbar->add(get_string('categorysettings', 'local_credentium'));

// Check if plugin is enabled globally.
if (!get_config('local_credentium', 'enabled')) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('error:notenabled', 'local_credentium'), 'notifyproblem');
    echo $OUTPUT->footer();
    die();
}

// Check if category mode is enabled.
if (!get_config('local_credentium', 'categorymode')) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('error:categorymodedisabled', 'local_credentium'), 'notifyproblem');
    echo $OUTPUT->footer();
    die();
}

/**
 * Category settings form.
 */
class local_credentium_category_settings_form extends moodleform {
    /**
     * Form definition.
     *
     * @return void
     */
    public function definition() {
        global $DB;

        $mform = $this->_form;
        $categoryid = $this->_customdata['categoryid'];

        // Introduction text.
        $mform->addElement(
            'static',
            'intro',
            '',
            '<div class="alert alert-info">' .
            get_string('categorysettings_desc', 'local_credentium') .
            '</div>'
        );

        // Step 1: whether the category has settings of its own.
        $mform->addElement('select', 'state', get_string('categorystate', 'local_credentium'), [
            settings::CATEGORY_INHERITS => get_string('categorystate_inherit', 'local_credentium'),
            settings::CATEGORY_ON => get_string('categorystate_on', 'local_credentium'),
            settings::CATEGORY_OFF => get_string('categorystate_off', 'local_credentium'),
        ]);
        $mform->setDefault('state', settings::CATEGORY_INHERITS);
        $mform->addHelpButton('state', 'categorystate', 'local_credentium');

        // Step 2: Choose credential source (only visible when it has).
        $globalapiurl = get_config('local_credentium', 'apiurl');
        $globalapikey = get_config('local_credentium', 'apikey');
        $globalconfigured = !empty($globalapiurl) && !empty($globalapikey);

        $credentialoptions = [];
        $credentialoptions[] = $mform->createElement(
            'radio',
            'credentialsource',
            '',
            get_string('credentialsource_global', 'local_credentium'),
            'global'
        );
        $credentialoptions[] = $mform->createElement(
            'radio',
            'credentialsource',
            '',
            get_string('credentialsource_custom', 'local_credentium'),
            'custom'
        );

        $mform->addGroup(
            $credentialoptions,
            'credentialsource_group',
            get_string('credentialsource', 'local_credentium'),
            '<br>',
            false
        );
        $mform->addHelpButton('credentialsource_group', 'credentialsource', 'local_credentium');
        $mform->setDefault('credentialsource', 'global');
        $mform->hideIf('credentialsource_group', 'state', 'neq', settings::CATEGORY_ON);

        // Show global credentials status (when global is selected).
        if ($globalconfigured) {
            $mform->addElement(
                'static',
                'globalcredentials_info',
                '',
                '<div class="alert alert-success">' .
                '<strong>' . get_string('globalcredentials_available', 'local_credentium') . '</strong><br>' .
                get_string('globalcredentials_available_desc', 'local_credentium') .
                '</div>'
            );
        } else {
            $mform->addElement(
                'static',
                'globalcredentials_info',
                '',
                '<div class="alert alert-warning">' .
                '<strong>' . get_string('globalcredentials_notavailable', 'local_credentium') . '</strong><br>' .
                get_string('globalcredentials_notavailable_desc', 'local_credentium') .
                '</div>'
            );
        }
        $mform->hideIf('globalcredentials_info', 'state', 'neq', settings::CATEGORY_ON);
        $mform->hideIf('globalcredentials_info', 'credentialsource', 'eq', 'custom');

        // Custom API credentials (when custom is selected).
        $mform->addElement('text', 'apiurl', get_string('apiurl', 'local_credentium'), ['size' => 60]);
        // Raw, so that a mistyped address is an error and not taken for an empty one.
        $mform->setType('apiurl', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('apiurl', 'apiurl', 'local_credentium');
        $mform->hideIf('apiurl', 'state', 'neq', settings::CATEGORY_ON);
        $mform->hideIf('apiurl', 'credentialsource', 'eq', 'global');

        // Write-only: the stored key is never sent back into the form HTML —
        // an empty submission keeps it, a value replaces it.
        $mform->addElement('passwordunmask', 'apikey', get_string('apikey', 'local_credentium'), ['size' => 60]);
        $mform->setType('apikey', PARAM_TEXT);
        $mform->addHelpButton('apikey', 'apikey', 'local_credentium');
        $mform->hideIf('apikey', 'state', 'neq', settings::CATEGORY_ON);
        $mform->hideIf('apikey', 'credentialsource', 'eq', 'global');
        $existingconfig = local_credentium_get_category_config($categoryid);
        if (!empty($existingconfig->apikey)) {
            $mform->addElement(
                'static',
                'apikeykeep',
                '',
                html_writer::div(get_string('apikey_keep', 'local_credentium'), 'form-text text-muted')
            );
            $mform->hideIf('apikeykeep', 'state', 'neq', settings::CATEGORY_ON);
            $mform->hideIf('apikeykeep', 'credentialsource', 'eq', 'global');
        }

        // Operational controls.
        $mform->addElement('checkbox', 'paused', get_string('paused', 'local_credentium'));
        $mform->addHelpButton('paused', 'paused', 'local_credentium');
        $mform->hideIf('paused', 'state', 'neq', settings::CATEGORY_ON);

        $mform->addElement('text', 'ratelimit', get_string('ratelimit', 'local_credentium'), ['size' => 10]);
        $mform->setType('ratelimit', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('ratelimit', 'ratelimit', 'local_credentium');
        $mform->hideIf('ratelimit', 'state', 'neq', settings::CATEGORY_ON);

        // Test connection button (only for custom credentials that are saved).
        $savedconfig = local_credentium_get_category_config($categoryid);
        $credentialssaved = !empty($savedconfig) && empty($savedconfig->useglobal)
            && !empty($savedconfig->apiurl) && !empty($savedconfig->apikey);

        if ($credentialssaved) {
            $testurl = new moodle_url(
                '/local/credentium/testconnection.php',
                ['categoryid' => $categoryid, 'sesskey' => sesskey()]
            );
            $onclick = "window.open('{$testurl->out(false)}', '_blank'); return false;";
            $mform->addElement(
                'button',
                'testconnection',
                get_string('testconnection', 'local_credentium'),
                ['onclick' => $onclick]
            );
        } else {
            $alertmessage = get_string('testconnection_disabled', 'local_credentium');
            $onclick = "alert(" . json_encode($alertmessage) . "); return false;";
            $mform->addElement(
                'button',
                'testconnection',
                get_string('testconnection', 'local_credentium'),
                ['onclick' => $onclick]
            );
        }
        $mform->hideIf('testconnection', 'state', 'neq', settings::CATEGORY_ON);
        $mform->hideIf('testconnection', 'credentialsource', 'eq', 'global');

        // Action buttons.
        $this->add_action_buttons();
    }

    /**
     * Server-side validation.
     *
     * @param array $data Submitted data.
     * @param array $files Submitted files.
     * @return array Field name => error message map.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        if (($data['state'] ?? '') === settings::CATEGORY_ON) {
            // Only validate custom credentials if custom source is selected.
            if (!empty($data['credentialsource']) && $data['credentialsource'] === 'custom') {
                // Validate API URL.
                if (empty($data['apiurl'])) {
                    $errors['apiurl'] = get_string('required');
                } else if (!settings::is_valid_url($data['apiurl'])) {
                    $errors['apiurl'] = get_string('error:invalidapiurl', 'local_credentium');
                }

                // Validate API Key: required only while no key is stored for
                // this category and server yet — the field is write-only and an
                // empty submission keeps the saved key.
                if (empty($data['apikey'])) {
                    $saved = local_credentium_get_category_config($this->_customdata['categoryid']);
                    if (empty($saved->apikey)) {
                        $errors['apikey'] = get_string('required');
                    } else if (
                        empty($errors['apiurl'])
                            && settings::key_needed_again((string) $saved->apiurl, (string) $data['apiurl'])
                    ) {
                        $errors['apikey'] = get_string('error:keyneededagain', 'local_credentium');
                    }
                }
            }

            // Validate rate limit if provided.
            $ratelimit = $data['ratelimit'] ?? '';
            if ($ratelimit !== '' && (!ctype_digit($ratelimit) || (int) $ratelimit < 1)) {
                $errors['ratelimit'] = get_string('error:invalidratelimit', 'local_credentium');
            }
        }

        if (!empty($errors)) {
            local_credentium_log('Category form validation errors', ['errors' => array_keys($errors)]);
        }

        return $errors;
    }
}

// Create form instance.
$formurl = new moodle_url('/local/credentium/category_settings.php', ['id' => $categoryid]);
$mform = new local_credentium_category_settings_form($formurl, ['categoryid' => $categoryid]);

// Load existing config.
$config = local_credentium_get_category_config($categoryid);
if ($config) {
    local_credentium_log('Loading existing category config', ['categoryid' => $categoryid]);

    // Determine credentialsource based on whether custom credentials are configured.
    if (empty($config->useglobal) && !empty($config->apiurl) && !empty($config->apikey)) {
        $config->credentialsource = 'custom';
    } else {
        $config->credentialsource = 'global';
    }

    $config->state = settings::category_state($config);

    // The API key is deliberately NOT loaded into the form: the field is
    // write-only, so the decrypted secret never round-trips through page HTML.
    unset($config->apikey);

    $mform->set_data($config);
}

// Handle form submission.
if ($mform->is_cancelled()) {
    redirect(new moodle_url('/course/index.php', ['categoryid' => $categoryid]));
} else if ($data = $mform->get_data()) {
    local_credentium_log('Form data received for category', ['categoryid' => $categoryid]);

    settings::save_category($categoryid, $data);

    // Redirect back to the same settings page with success message.
    redirect(
        new moodle_url('/local/credentium/category_settings.php', ['id' => $categoryid]),
        get_string('changessaved'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Output page.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('categorysettings', 'local_credentium'));
echo $mform->render();
echo $OUTPUT->footer();
