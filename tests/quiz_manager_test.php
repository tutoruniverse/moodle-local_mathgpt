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
 * Tests for local_mathgpt locked quizzes.
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mathgpt;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/lti/locallib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * Locked quiz create, update, delete, list, the course contents filter and the lock entry checks.
 *
 * @package   local_mathgpt
 * @covers    \local_mathgpt\quiz_manager
 * @covers    \local_mathgpt\api_handler
 */
final class quiz_manager_test extends \advanced_testcase {
    /** @var string Question html as the MathGPT api sends it. */
    const HTML = '<p><a href="{lock_url}#mathgpt-lock=SIG1" target="_blank">Click here</a> to start, resume, '
        . 'or review your progress.<br>When you have submitted your MathGPT exam, choose True and submit this quiz.</p>';

    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Teacher. */
    private \stdClass $teacher;

    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $CFG->allowstealth = 1;

        $toolid = lti_add_type(
            (object) ['state' => LTI_TOOL_STATE_CONFIGURED, 'baseurl' => 'https://app.example.test/lti',
                'name' => 'MathGPT test tool', 'coursevisible' => LTI_COURSEVISIBLE_ACTIVITYCHOOSER],
            (object) [
                'lti_ltiversion'      => LTI_VERSION_1P3,
                'lti_toolurl'         => 'https://app.example.test/lti',
                'lti_initiatelogin'   => 'https://app.example.test/lti/login',
                'lti_redirectionuris' => "https://app.example.test/lti/launch",
                'lti_keytype'         => LTI_JWK_KEYSET,
                'lti_publickeyset'    => 'https://app.example.test/jwks',
                'lti_launchcontainer' => LTI_LAUNCH_CONTAINER_WINDOW,
                'lti_coursevisible'   => LTI_COURSEVISIBLE_ACTIVITYCHOOSER,
            ]
        );
        set_config('ltitoolid', $toolid, 'local_mathgpt');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['numsections' => 2]);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($this->teacher);
    }

    /**
     * Make one locked quiz through the dispatcher.
     *
     * @param array $overrides Param overrides.
     * @return array The create result.
     */
    private function make(array $overrides = []): array {
        return (new api_handler())->dispatch('create_locked_quiz', $overrides + [
            'courseid'      => $this->course->id,
            'sectionnum'    => 1,
            'name'          => 'Midterm',
            'question_html' => self::HTML,
            'lock_params'   => ['assignment_id' => '42', 'educator_uid' => '7', 'mathgpt_lock' => 'SIG1'],
            'visible'       => 1,
            'timeclose'     => 0,
        ]);
    }

    public function test_create_makes_quiz_stealth_lock_and_zero_mark_question(): void {
        global $DB;

        $made = $this->make();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $made['key']);
        $quiz = $DB->get_record('quiz', ['id' => $made['quizid']], '*', MUST_EXIST);
        $this->assertEquals(0, (float) $quiz->grade);
        $this->assertEquals(0, (int) $quiz->attempts);
        $this->assertEquals(0, (int) $quiz->timelimit);
        $this->assertSame('Midterm', $quiz->name);

        $modinfo = get_fast_modinfo($this->course->id);
        $quizcm = $modinfo->get_cm($made['quiz_cmid']);
        $this->assertSame(quiz_manager::QUIZ_PREFIX . $made['key'], $quizcm->idnumber);
        $this->assertEquals(1, $quizcm->visible);
        $lockcm = $modinfo->get_cm($made['lock_cmid']);
        $this->assertSame('lti', $lockcm->modname);
        $this->assertSame(quiz_manager::LOCK_PREFIX . $made['key'], $lockcm->idnumber);
        $this->assertEquals(1, $lockcm->visible);
        $this->assertEquals(0, $lockcm->visibleoncoursepage, 'the lock activity is stealth');
        $this->assertEquals(1, $lockcm->sectionnum);

        $slots = $DB->get_records('quiz_slots', ['quizid' => $made['quizid']]);
        $this->assertCount(1, $slots);
        $this->assertEquals(0, (float) reset($slots)->maxmark);
        $question = $DB->get_record('question', ['id' => $made['questionid']], '*', MUST_EXIST);
        $this->assertSame('truefalse', $question->qtype);
        $this->assertSame('MathGPT exam', $question->name);
        $this->assertEquals(0, (float) $question->defaultmark);
        $this->assertStringContainsString(s(quiz_manager::lock_url($made['key'])->out(false)), $question->questiontext);
        $this->assertStringContainsString('/local/' . substr('local_mathgpt', 6) . '/lock.php?key=', $question->questiontext);
        $this->assertStringContainsString('#mathgpt-lock=SIG1', $question->questiontext);
        $this->assertStringNotContainsString('{lock_url}', $question->questiontext);
        $answers = $DB->get_records('question_answers', ['question' => $made['questionid']]);
        $right = array_filter($answers, fn($a) => (float) $a->fraction === 1.0);
        $this->assertSame('True', get_string(strtolower(reset($right)->answer), 'qtype_truefalse'));

        $lti = $DB->get_record('lti', ['id' => $lockcm->instance], '*', MUST_EXIST);
        $this->assertStringContainsString('mathgpt_lock=SIG1', $lti->instructorcustomparameters);
    }

    public function test_create_refuses_without_allowstealth_and_makes_nothing(): void {
        global $CFG, $DB;
        $CFG->allowstealth = 0;
        $before = $DB->count_records('course_modules', ['course' => $this->course->id]);
        try {
            $this->make();
            $this->fail('expected admin_step_exception');
        } catch (admin_step_exception $e) {
            $this->assertSame('stealth_off', $e->stepcode);
        }
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $this->course->id]));
    }

    public function test_create_refuses_without_tool(): void {
        unset_config('ltitoolid', 'local_mathgpt');
        $this->expectException(admin_step_exception::class);
        $this->make();
    }

    public function test_create_needs_the_placeholder(): void {
        $this->expectException(\invalid_parameter_exception::class);
        $this->make(['question_html' => '<p>no link</p>']);
    }

    public function test_create_refuses_a_tool_that_does_not_exist(): void {
        set_config('ltitoolid', 999999, 'local_mathgpt');
        $this->expectException(admin_step_exception::class);
        $this->make();
    }

    public function test_create_failure_deletes_what_it_made(): void {
        global $DB;
        // The question step fails after the quiz and the lock activity exist.
        $manager = new class extends quiz_manager {
            protected function save_question(\stdClass $quiz, string $text, ?\stdClass $current): int {
                throw new \moodle_exception('nocategory', 'local_mathgpt');
            }
        };
        $live = fn() => $DB->count_records_select('course_modules', 'course = ? AND deletioninprogress = 0',
            [$this->course->id]);
        $before = $live();
        try {
            $manager->create((int) $this->course->id, 1, 'Midterm', self::HTML, [], 1, 0);
            $this->fail('expected a failure');
        } catch (\moodle_exception $e) {
            $this->assertSame('nocategory', $e->errorcode);
        }
        $this->assertSame($before, $live());
    }

    public function test_list_returns_the_pair(): void {
        $made = $this->make(['timeclose' => 2000000000]);
        $list = (new api_handler())->dispatch('get_locked_quizzes', ['courseid' => $this->course->id]);
        $this->assertCount(1, $list);
        $row = $list[0];
        $this->assertSame($made['quiz_cmid'], $row['quiz_cmid']);
        $this->assertSame($made['lock_cmid'], $row['lock_cmid']);
        $this->assertSame('Midterm', $row['name']);
        $this->assertSame(2000000000, $row['timeclose']);
        $this->assertSame('SIG1', $row['lock_params']->mathgpt_lock);
        $this->assertSame('42', $row['lock_params']->assignment_id);
        $this->assertStringContainsString('#mathgpt-lock=SIG1', $row['question_html']);
        $this->assertStringContainsString('/mod/quiz/view.php?id=' . $made['quiz_cmid'], $row['quiz_url']);
    }

    public function test_update_renames_dates_relinks_and_keeps_stealth(): void {
        global $DB;
        $made = $this->make();
        $html2 = str_replace('SIG1', 'SIG2', self::HTML);

        $result = (new api_handler())->dispatch('update_locked_quiz', [
            'cmid'          => $made['quiz_cmid'],
            'name'          => 'Final',
            'timeclose'     => 2100000000,
            'visible'       => 0,
            'question_html' => $html2,
            'lock_params'   => ['assignment_id' => '43', 'educator_uid' => '7', 'mathgpt_lock' => 'SIG2'],
        ]);
        $this->assertSame($made['lock_cmid'], $result['lock_cmid']);

        $quiz = $DB->get_record('quiz', ['id' => $made['quizid']]);
        $this->assertSame('Final', $quiz->name);
        $this->assertEquals(2100000000, $quiz->timeclose);
        $modinfo = get_fast_modinfo($this->course->id);
        $this->assertEquals(0, $modinfo->get_cm($made['quiz_cmid'])->visible);
        $lockcm = $modinfo->get_cm($made['lock_cmid']);
        $this->assertEquals(0, $lockcm->visible, 'the lock activity hides with its quiz');
        $this->assertEquals(0, $DB->get_field('course_modules', 'visibleoncoursepage', ['id' => $made['lock_cmid']]));

        $row = (new api_handler())->dispatch('get_locked_quizzes', ['courseid' => $this->course->id])[0];
        $this->assertSame('SIG2', $row['lock_params']->mathgpt_lock);
        $this->assertStringContainsString('#mathgpt-lock=SIG2', $row['question_html']);
        $this->assertCount(1, $DB->get_records('quiz_slots', ['quizid' => $made['quizid']]));
    }

    /**
     * The lock activities a student of the course finds in Moodle's activity index (mod/lti/index.php).
     *
     * @return string[] Their names.
     */
    private function lti_index_names_for_a_student(): array {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $names = array_values(array_map(fn($lti) => $lti->name, get_all_instances_in_course('lti', $this->course)));
        $this->setUser($this->teacher);
        return $names;
    }

    public function test_a_hidden_quiz_keeps_its_lock_activity_out_of_the_students_activity_index(): void {
        global $DB;
        $made = $this->make(['visible' => 0]);

        $this->assertEquals(0, get_fast_modinfo($this->course->id)->get_cm($made['lock_cmid'])->visible);
        // Moodle reads a hidden activity as on the course page; the stored 0 keeps it stealth once shown.
        $this->assertEquals(0, $DB->get_field('course_modules', 'visibleoncoursepage', ['id' => $made['lock_cmid']]));
        $this->assertSame([], $this->lti_index_names_for_a_student());
    }

    public function test_showing_the_quiz_shows_its_lock_activity_stealth(): void {
        $made = $this->make(['visible' => 0]);

        (new api_handler())->dispatch('update_locked_quiz', ['cmid' => $made['quiz_cmid'], 'visible' => 1]);

        $modinfo = get_fast_modinfo($this->course->id);
        $this->assertEquals(1, $modinfo->get_cm($made['quiz_cmid'])->visible);
        $lockcm = $modinfo->get_cm($made['lock_cmid']);
        $this->assertEquals(1, $lockcm->visible, 'a student can launch it from lock.php');
        $this->assertEquals(0, $lockcm->visibleoncoursepage, 'still not on the course page');
    }

    public function test_a_rename_of_a_hidden_quiz_keeps_its_lock_activity_hidden(): void {
        $made = $this->make(['visible' => 0]);

        (new api_handler())->dispatch('update_locked_quiz', ['cmid' => $made['quiz_cmid'], 'name' => 'Final']);

        $lockcm = get_fast_modinfo($this->course->id)->get_cm($made['lock_cmid']);
        $this->assertEquals(0, $lockcm->visible);
        $this->assertSame('Final (MathGPT lock, do not delete)', $lockcm->name);
    }

    public function test_the_upgrade_hides_the_lock_activities_of_hidden_quizzes_made_before(): void {
        $draft = $this->make(['visible' => 0]);
        $published = $this->make([
            'name' => 'Published',
            'lock_params' => ['assignment_id' => '43', 'educator_uid' => '7', 'mathgpt_lock' => 'SIG2'],
        ]);
        // As an older version made it: the draft's lock activity visible (stealth).
        set_coursemodule_visible($draft['lock_cmid'], 1, 0);

        $this->assertSame(1, quiz_manager::hide_locks_of_hidden_quizzes());

        $modinfo = get_fast_modinfo($this->course->id);
        $this->assertEquals(0, $modinfo->get_cm($draft['lock_cmid'])->visible);
        $this->assertEquals(1, $modinfo->get_cm($published['lock_cmid'])->visible);
        $this->assertEquals(0, $modinfo->get_cm($published['lock_cmid'])->visibleoncoursepage);
        $this->assertSame(0, quiz_manager::hide_locks_of_hidden_quizzes());
    }

    public function test_a_quiz_shown_in_moodle_shows_its_lock_activity_when_a_student_opens_lock_php(): void {
        $made = $this->make(['visible' => 0]);
        // The teacher shows the quiz from Moodle's course page: MathGPT sends no update.
        set_coursemodule_visible($made['quiz_cmid'], 1);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->attempt($made, (int) $student->id);
        $entry = (new quiz_manager())->find_entry($made['key'], (int) $student->id);

        quiz_manager::follow_quiz_of_entry($entry, (int) $student->id);

        $lockcm = get_fast_modinfo($this->course->id, (int) $student->id)->get_cm($made['lock_cmid']);
        $this->assertEquals(1, $lockcm->visible);
        $this->assertTrue($lockcm->uservisible, 'the LTI launch does not stop at "activity hidden"');
        $this->assertEquals(0, $lockcm->visibleoncoursepage, 'still not on the course page');
    }

    public function test_a_quiz_hidden_in_moodle_hides_its_lock_activity_when_a_student_opens_lock_php(): void {
        $made = $this->make();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->attempt($made, (int) $student->id);
        set_coursemodule_visible($made['quiz_cmid'], 0);
        $entry = (new quiz_manager())->find_entry($made['key'], (int) $student->id);

        quiz_manager::follow_quiz_of_entry($entry, (int) $student->id);

        $this->assertEquals(0, get_fast_modinfo($this->course->id)->get_cm($made['lock_cmid'])->visible);
    }

    public function test_a_quiz_the_student_cannot_see_never_shows_its_lock_activity(): void {
        global $DB;
        $made = $this->make(['visible' => 0]);
        set_coursemodule_visible($made['quiz_cmid'], 1);
        // Shown, but restricted from this student (here: available only from a date far ahead).
        $restriction = json_encode(\core_availability\tree::get_root_json(
            [\availability_date\condition::get_json('>=', time() + YEARSECS)]
        ));
        $DB->set_field('course_modules', 'availability', $restriction, ['id' => $made['quiz_cmid']]);
        rebuild_course_cache($this->course->id, true);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->attempt($made, (int) $student->id);
        $entry = (new quiz_manager())->find_entry($made['key'], (int) $student->id);

        quiz_manager::follow_quiz_of_entry($entry, (int) $student->id);

        $this->assertEquals(0, get_fast_modinfo($this->course->id)->get_cm($made['lock_cmid'])->visible);
    }

    public function test_delete_removes_quiz_and_lock(): void {
        global $DB;
        $made = $this->make();
        $result = (new api_handler())->dispatch('delete_locked_quiz', ['cmid' => $made['quiz_cmid']]);
        $this->assertTrue($result['success']);
        $this->assertEqualsCanonicalizing([$made['quiz_cmid'], $made['lock_cmid']], $result['deleted']);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $made['quiz_cmid']]));
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $made['lock_cmid']]));
        $this->assertSame([], (new api_handler())->dispatch('get_locked_quizzes', ['courseid' => $this->course->id]));
    }

    public function test_update_and_delete_of_a_gone_quiz_are_not_found(): void {
        $made = $this->make();
        (new api_handler())->dispatch('delete_locked_quiz', ['cmid' => $made['quiz_cmid']]);
        $this->expectException(\dml_missing_record_exception::class);
        (new api_handler())->dispatch('update_locked_quiz', ['cmid' => $made['quiz_cmid'], 'name' => 'X']);
    }

    public function test_plain_quiz_is_not_a_locked_quiz(): void {
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id]);
        $this->expectException(\dml_missing_record_exception::class);
        (new api_handler())->dispatch('delete_locked_quiz', ['cmid' => $quiz->cmid]);
    }

    public function test_course_contents_hide_the_lock_and_tag_the_quiz(): void {
        $made = $this->make();
        $sections = (new api_handler())->dispatch('get_course_contents', ['courseid' => $this->course->id]);
        $modules = array_merge(...array_map(fn($s) => $s['modules'], $sections));
        $ids = array_column($modules, 'id');
        $this->assertContains($made['quiz_cmid'], $ids);
        $this->assertNotContains($made['lock_cmid'], $ids);
        $quiz = array_values(array_filter($modules, fn($m) => $m['id'] === $made['quiz_cmid']))[0];
        $this->assertTrue($quiz['locked_quiz']);
    }

    public function test_entry_needs_an_attempt_in_progress_and_a_pass(): void {
        global $DB;
        $made = $this->make();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $manager = new quiz_manager();

        $this->assertNull($manager->find_entry($made['key'], (int) $student->id));
        $this->assertSame('no_pass', $manager->check_entry($made['lock_cmid'], (int) $student->id)['reason']);

        $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $made['quizid'], 'userid' => $student->id, 'attempt' => 1, 'uniqueid' => 987654,
            'layout' => '1,0', 'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress',
            'timestart' => time(), 'timefinish' => 0, 'timemodified' => time(), 'timemodifiedoffline' => 0,
            'timecheckstate' => null, 'sumgrades' => null,
        ]);
        $entry = $manager->find_entry($made['key'], (int) $student->id);
        $this->assertSame($made['lock_cmid'], $entry->lockcmid);
        $this->assertSame($made['quiz_cmid'], $entry->quizcmid);

        $this->assertSame('no_pass', $manager->check_entry($made['lock_cmid'], (int) $student->id)['reason']);
        $manager->record_pass($made['lock_cmid'], (int) $student->id);
        $this->assertSame(
            ['allowed' => true, 'reason' => 'ok'],
            (new api_handler())->dispatch('check_lock_entry', ['lock_cmid' => $made['lock_cmid'], 'userid' => $student->id])
        );

        $DB->set_field('quiz_attempts', 'state', 'finished', ['quiz' => $made['quizid']]);
        $manager->record_pass($made['lock_cmid'], (int) $student->id); // The allowed launch used up the first pass.
        $this->assertSame('no_attempt', $manager->check_entry($made['lock_cmid'], (int) $student->id)['reason']);
        $this->assertNull($manager->find_entry('not-a-key', (int) $student->id));
    }

    public function test_plugin_info_lists_the_functions(): void {
        $info = (new api_handler())->dispatch('get_plugin_info', []);
        $this->assertSame('local_mathgpt', $info['component']);
        $this->assertContains('create_locked_quiz', $info['functions']);
        $this->assertTrue($info['allowstealth']);
    }

    public function test_student_cannot_make_a_locked_quiz(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        $this->make();
    }

    public function test_student_takes_the_zero_mark_quiz_and_submits_true(): void {
        $made = $this->make();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');

        $quizobj = \mod_quiz\quiz_settings::create($made['quizid'], (int) $student->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
        $timenow = time();
        $attempt = quiz_create_attempt($quizobj, 1, false, $timenow, false, (int) $student->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, $timenow);
        quiz_attempt_save_started($quizobj, $quba, $attempt);

        // The link works while the attempt is in progress.
        $this->assertNotNull((new quiz_manager())->find_entry($made['key'], (int) $student->id));

        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $attemptobj->process_submitted_actions($timenow, false, [1 => ['answer' => 1]]);
        $attemptobj->process_submit($timenow, false);
        $attemptobj->process_grade_submission($timenow);

        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $this->assertTrue($attemptobj->is_finished());
        $this->assertNull((new quiz_manager())->find_entry($made['key'], (int) $student->id));
        // Unlimited attempts: the student can start again (crash and reopen).
        $this->assertFalse($quizobj->create_attempt_object($attempt)->get_access_manager($timenow)
            ->is_finished(1, $attempt));
    }

    public function test_course_import_copies_the_pair_with_its_key(): void {
        global $CFG, $USER;
        $made = $this->make();
        $this->setAdminUser();
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $bc = new \backup_controller(\backup::TYPE_1COURSE, $this->course->id, \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO, \backup::MODE_IMPORT, $USER->id);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $target = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $rc = new \restore_controller($backupid, $target->id, \backup::INTERACTIVE_NO, \backup::MODE_IMPORT,
            $USER->id, \backup::TARGET_EXISTING_ADDING);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        $copied = (new quiz_manager())->list((int) $target->id);
        $this->assertCount(1, $copied);
        $copy = $copied[0];
        $this->assertSame($made['key'], $copy['key']);
        $this->assertNotSame($made['quiz_cmid'], $copy['quiz_cmid']);
        $this->assertNotNull($copy['lock_cmid']);
        $this->assertNotSame($made['lock_cmid'], $copy['lock_cmid']);
        $this->assertSame('SIG1', $copy['lock_params']->mathgpt_lock);
        $this->assertStringContainsString('#mathgpt-lock=SIG1', $copy['question_html']);
        $this->assertStringContainsString('lock.php?key=' . $made['key'], $copy['question_html']);
        $lockcm = get_fast_modinfo($target->id)->get_cm($copy['lock_cmid']);
        $this->assertEquals(0, $lockcm->visibleoncoursepage, 'the copied lock activity stays stealth');

        // Relink the copy to its new exam.
        $this->setUser($this->teacher);
        $this->getDataGenerator()->enrol_user($this->teacher->id, $target->id, 'editingteacher');
        (new api_handler())->dispatch('update_locked_quiz', [
            'cmid'          => $copy['quiz_cmid'],
            'question_html' => str_replace('SIG1', 'SIG9', self::HTML),
            'lock_params'   => ['assignment_id' => '99', 'educator_uid' => '7', 'mathgpt_lock' => 'SIG9'],
        ]);
        $copy = (new quiz_manager())->list((int) $target->id)[0];
        $this->assertSame('SIG9', $copy['lock_params']->mathgpt_lock);
        $this->assertStringContainsString('#mathgpt-lock=SIG9', $copy['question_html']);
        // The original is untouched.
        $original = (new quiz_manager())->list((int) $this->course->id)[0];
        $this->assertSame('SIG1', $original['lock_params']->mathgpt_lock);
        $this->assertStringContainsString('#mathgpt-lock=SIG1', $original['question_html']);
    }

    /**
     * Start an attempt row for a student (find_entry reads only the table).
     *
     * @param array $made Create result.
     * @param int $userid Student.
     */
    private function attempt(array $made, int $userid): void {
        global $DB;
        $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $made['quizid'], 'userid' => $userid, 'attempt' => 1, 'uniqueid' => random_int(100000, 999999),
            'layout' => '1,0', 'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress',
            'timestart' => time(), 'timefinish' => 0, 'timemodified' => time(), 'timemodifiedoffline' => 0,
            'timecheckstate' => null, 'sumgrades' => null,
        ]);
    }

    public function test_a_pass_lets_in_one_launch_only(): void {
        $made = $this->make();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->attempt($made, (int) $student->id);
        $manager = new quiz_manager();
        $manager->record_pass($made['lock_cmid'], (int) $student->id);

        $this->assertTrue($manager->check_entry($made['lock_cmid'], (int) $student->id)['allowed']);
        $this->assertSame('no_pass', $manager->check_entry($made['lock_cmid'], (int) $student->id)['reason']);
        $this->assertSame(60, quiz_manager::PASS_TTL);
    }

    public function test_an_attempt_in_another_course_with_the_same_key_does_not_count(): void {
        global $DB;
        $made = $this->make();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        // A copy: another course holding the same pair key, where the student has an attempt in progress.
        $other = $this->getDataGenerator()->create_course();
        $quiz2 = $this->getDataGenerator()->create_module('quiz', ['course' => $other->id,
            'idnumber' => quiz_manager::QUIZ_PREFIX . $made['key']]);
        $this->attempt(['quizid' => $quiz2->id], (int) $student->id);
        $manager = new quiz_manager();
        $manager->record_pass($made['lock_cmid'], (int) $student->id);

        $this->assertSame('no_attempt', $manager->check_entry($made['lock_cmid'], (int) $student->id)['reason']);
        $this->assertTrue($DB->record_exists('quiz', ['id' => $quiz2->id]));
    }

    public function test_a_retry_with_the_same_signature_gets_the_first_pair(): void {
        global $DB;
        $first = $this->make();
        $again = $this->make(['name' => 'Midterm (renamed)']);

        $this->assertSame($first['quiz_cmid'], $again['quiz_cmid']);
        $this->assertSame($first['lock_cmid'], $again['lock_cmid']);
        $this->assertTrue($again['adopted']);
        $this->assertCount(1, (new quiz_manager())->list((int) $this->course->id));
        $this->assertSame('Midterm (renamed)', $DB->get_field('quiz', 'name', ['id' => $first['quizid']]));
        $other = $this->make(['lock_params' => ['assignment_id' => '43', 'mathgpt_lock' => 'SIG2']]);
        $this->assertNotSame($first['quiz_cmid'], $other['quiz_cmid']);
    }

    public function test_review_pages_never_show_the_question(): void {
        global $DB;
        $made = $this->make();
        $quiz = $DB->get_record('quiz', ['id' => $made['quizid']]);
        $during = \mod_quiz\question\display_options::DURING;
        $this->assertSame($during, (int) $quiz->reviewattempt, 'the question shows only during the attempt');
    }

    public function test_the_question_html_is_cleaned_and_the_link_kept(): void {
        global $DB;
        $made = $this->make(['question_html' => '<p><a href="{lock_url}#mathgpt-lock=SIG1" target="_blank">Click here</a>'
            . '<img src="x" onerror="alert(1)"><script>alert(2)</script></p>']);
        $text = $DB->get_field('question', 'questiontext', ['id' => $made['questionid']]);
        $this->assertStringNotContainsString('onerror', $text);
        $this->assertStringNotContainsString('<script', $text);
        $this->assertStringContainsString('lock.php?key=' . $made['key'] . '#mathgpt-lock=SIG1', $text);
    }

    public function test_a_teacher_deleted_quiz_leaves_no_lock_activity_behind(): void {
        global $DB;
        $made = $this->make();
        \core_courseformat\formatactions::cm($this->course->id)->delete($made['quiz_cmid']);

        try {
            (new api_handler())->dispatch('delete_locked_quiz', ['cmid' => $made['quiz_cmid'], 'lock_cmid' => $made['lock_cmid']]);
            $this->fail('expected not found');
        } catch (\dml_missing_record_exception $e) {
            $this->assertFalse($DB->record_exists('course_modules', ['id' => $made['lock_cmid']]));
        }
    }

    public function test_a_plain_lti_activity_is_never_taken_for_an_orphan_lock(): void {
        global $DB;
        $made = $this->make();
        $plain = (new lti_manager())->create((int) $this->course->id, 1, 'Homework', []);
        \core_courseformat\formatactions::cm($this->course->id)->delete($made['quiz_cmid']);
        try {
            (new api_handler())->dispatch('delete_locked_quiz', ['cmid' => $made['quiz_cmid'], 'lock_cmid' => $plain['cmid']]);
        } catch (\dml_missing_record_exception $e) {
            unset($e);
        }
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $plain['cmid']]));
    }

    public function test_a_quiz_deleted_in_moodle_takes_its_lock_activity(): void {
        global $DB;
        $made = $this->make();

        \core_courseformat\formatactions::cm($this->course->id)->delete($made['quiz_cmid']);

        $this->assertFalse($DB->record_exists('course_modules', ['id' => $made['quiz_cmid']]));
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $made['lock_cmid']]));
    }

    public function test_deleting_a_plain_quiz_touches_nothing_else(): void {
        global $DB;
        $made = $this->make();
        $plain = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id]);

        \core_courseformat\formatactions::cm($this->course->id)->delete($plain->cmid);

        $this->assertTrue($DB->record_exists('course_modules', ['id' => $made['lock_cmid']]));
    }
}
