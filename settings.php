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
 * Settings for the local_credentium plugin.
 *
 * @package    local_credentium
 * @copyright  2025 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Not only for site administrators: each page checks its own capability.
// Moodle 4.5 has this category for site administrators only.
if (!$ADMIN->locate('localplugins')) {
    $ADMIN->add('modules', new admin_category('localplugins', new lang_string('localplugins')));
}
$ADMIN->add('localplugins', new admin_externalpage(
    'local_credentium',
    get_string('pluginname', 'local_credentium'),
    new moodle_url('/local/credentium/admin_settings.php'),
    'local/credentium:manage'
));
$ADMIN->add('reports', new admin_externalpage(
    'local_credentium_report',
    get_string('report', 'local_credentium'),
    new moodle_url('/local/credentium/index.php'),
    'local/credentium:viewreports'
));
$ADMIN->add('reports', new admin_externalpage(
    'local_credentium_claimreport',
    get_string('claimreport', 'local_credentium'),
    new moodle_url('/local/credentium/claimreport.php'),
    'local/credentium:viewreports'
));

// A page of its own instead of an admin_settingpage, so there is nothing for Moodle to add.
$settings = null;
