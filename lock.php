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
 * The link inside a locked quiz's question: opens the MathGPT exam for a student who is taking that quiz.
 *
 * It finds the quiz's lock activity, checks that the user has an attempt in progress on the quiz, makes the lock
 * activity follow the quiz's visibility (a teacher may have shown the quiz in Moodle itself), records a pass (MathGPT
 * asks for it when the LTI launch arrives) and starts the LTI launch of the lock activity at top level.
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/classes/quiz_manager.php');

use local_mathgpt\quiz_manager;

$key = optional_param('key', '', PARAM_ALPHANUM);

require_login(null, false);

$PAGE->set_context(\context_system::instance());
$PAGE->set_url(quiz_manager::lock_url($key));
$PAGE->set_pagelayout('popup');
$PAGE->set_title(get_string('lockpagetitle', 'local_mathgpt'));

$manager = new quiz_manager();
$entry = $manager->find_entry($key, (int) $USER->id);
if ($entry !== null) {
    quiz_manager::follow_quiz_of_entry($entry, (int) $USER->id);
    $manager->record_pass($entry->lockcmid, (int) $USER->id);
    redirect(new moodle_url('/mod/lti/launch.php', ['id' => $entry->lockcmid, 'triggerview' => 0]));
}

echo $OUTPUT->header();
echo $OUTPUT->notification(get_string('locknoattempt', 'local_mathgpt'), \core\output\notification::NOTIFY_INFO);
echo $OUTPUT->footer();
