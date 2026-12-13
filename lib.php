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
 * Moodle callbacks of local_mathgpt.
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * A locked quiz that is being deleted (by a teacher in Moodle, or by MathGPT) takes its stealth lock activity with
 * it: a lock activity whose quiz is gone could still be opened by its URL.
 *
 * @param stdClass $cm The course_modules row being deleted.
 */
function local_mathgpt_pre_course_module_delete($cm): void {
    require_once(__DIR__ . '/classes/quiz_manager.php');
    \local_mathgpt\quiz_manager::delete_lock_of($cm);
}
