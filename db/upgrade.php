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
 * Upgrade steps of local_mathgpt.
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Run the upgrade steps from the installed version.
 *
 * @param int $oldversion Installed version.
 * @return bool
 */
function xmldb_local_mathgpt_upgrade($oldversion) {
    global $CFG;

    // The plugin's short name from the component, so a renamed copy (local_mathgpt_dev) saves its own version.
    $plugin = substr('local_mathgpt', strlen('local_'));

    if ($oldversion < 2026121500) {
        // A lock activity now hides with its quiz: hide the ones that drafts made before (they were listed to
        // students by Moodle's activity index).
        require_once($CFG->dirroot . '/course/lib.php');
        \local_mathgpt\quiz_manager::hide_locks_of_hidden_quizzes();
        upgrade_plugin_savepoint(true, 2026121500, 'local', $plugin);
    }

    return true;
}
