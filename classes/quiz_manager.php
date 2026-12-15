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
 * Locked quizzes: a Moodle quiz that opens a MathGPT exam, for quizzes taken in LockDown Browser.
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mathgpt;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/lib/questionlib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * A locked quiz is a pair of course modules that share a random key:
 *
 * - the quiz (idnumber "mathgpt_lockquiz_<key>"), worth 0, unlimited attempts, holding one True/False question
 *   whose text links to this plugin's lock.php?key=<key>;
 * - a stealth LTI activity of the MathGPT tool (idnumber "mathgpt_lock_<key>"): available, but not on the course
 *   page, so a student reaches it only through lock.php, from inside the quiz. It is shown and hidden with its quiz:
 *   Moodle's activity index (mod/lti/index.php) lists every activity a student can open, stealth ones included, so
 *   a hidden quiz's lock activity is hidden too (a draft exam's title never reaches students).
 *
 * Moodle's course Import copies both modules with their idnumbers and the question text, so a copied course holds
 * the same pair under new cmids. Nothing here keys on a cmid that a copy changes.
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_manager {
    /** Idnumber prefix of the quiz of a pair. */
    const QUIZ_PREFIX = 'mathgpt_lockquiz_';
    /** Idnumber prefix of the lock LTI activity of a pair. */
    const LOCK_PREFIX = 'mathgpt_lock_';
    /** Placeholder the caller puts in question_html where the lock link goes. */
    const LINK_PLACEHOLDER = '{lock_url}';
    /** Name of the True/False question (AC-301). */
    const QUESTION_NAME = 'MathGPT exam';
    /** How long a pass through lock.php lets the LTI launch in, in seconds. The launch follows the click at once;
     * the pass is also used up by the launch it lets in. */
    const PASS_TTL = 60;
    /** The custom param that carries MathGPT's lock signature: one pair per signature (idempotent create). */
    const SIGNATURE_PARAM = 'mathgpt_lock';

    /**
     * Whether a key has the shape this plugin makes (16 lowercase hex characters).
     *
     * @param string $key Candidate key.
     * @return bool
     */
    public static function is_key(string $key): bool {
        return (bool) preg_match('/^[0-9a-f]{16}$/', $key);
    }

    /**
     * The URL of this plugin copy's lock page for a key. Built from the component name, so a renamed copy
     * (local_mathgpt_dev) links to its own page.
     *
     * @param string $key Pair key.
     * @return \moodle_url
     */
    public static function lock_url(string $key): \moodle_url {
        $dir = substr('local_mathgpt', strlen('local_'));
        return new \moodle_url('/local/' . $dir . '/lock.php', ['key' => $key]);
    }

    /**
     * Make the quiz, its lock activity and its question. On any failure, delete what was made and rethrow.
     *
     * @param int    $courseid     Course id.
     * @param int    $sectionnum   Section number.
     * @param string $name         Quiz name.
     * @param string $questionhtml Question text with the {lock_url} placeholder.
     * @param array  $lockparams   Custom params of the lock activity.
     * @param int    $visible      1 shows the quiz to students.
     * @param int    $timeclose    Quiz close time, 0 for none.
     * @return array {quiz_cmid, quizid, questionid, lock_cmid, key, quiz_url}
     */
    public function create(
        int $courseid,
        int $sectionnum,
        string $name,
        string $questionhtml,
        array $lockparams,
        int $visible,
        int $timeclose
    ): array {
        global $CFG, $DB;

        if (empty($CFG->allowstealth)) {
            throw new admin_step_exception('stealth_off');
        }
        $toolid = (int) get_config('local_mathgpt', 'ltitoolid');
        if (!$toolid || !$DB->record_exists('lti_types', ['id' => $toolid])) {
            throw new admin_step_exception('no_tool');
        }
        get_course($courseid); // Throws dml_missing_record_exception if not found.

        // A caller that timed out and tries again gets the pair the first try made (no second visible quiz).
        $signature = (string) ($lockparams[self::SIGNATURE_PARAM] ?? '');
        if ($signature !== '') {
            foreach ($this->list($courseid) as $pair) {
                if ($pair['lock_cmid'] && (string) ($pair['lock_params']->{self::SIGNATURE_PARAM} ?? '') === $signature) {
                    $this->update($pair['quiz_cmid'], ['name' => $name, 'visible' => $visible, 'timeclose' => $timeclose]);
                    $quizrow = $this->question_row((object) ['id' => $pair['quizid']]);
                    return [
                        'quiz_cmid'  => $pair['quiz_cmid'],
                        'quizid'     => $pair['quizid'],
                        'questionid' => $quizrow ? (int) $quizrow->id : 0,
                        'lock_cmid'  => $pair['lock_cmid'],
                        'key'        => $pair['key'],
                        'quiz_url'   => $pair['quiz_url'],
                        'adopted'    => true,
                    ];
                }
            }
        }

        $key = bin2hex(random_bytes(8));
        $made = [];
        try {
            $quiz = $this->create_quiz($courseid, $sectionnum, $name, $visible, $timeclose, $key);
            $made[] = (int) $quiz->cmid;

            $lock = (new lti_manager())->create(
                $courseid,
                $sectionnum,
                $this->lock_name($name),
                $lockparams,
                ['idnumber' => self::LOCK_PREFIX . $key, 'visible' => $visible ? 1 : 0, 'visibleoncoursepage' => 0]
            );
            $made[] = (int) $lock['cmid'];

            $questionid = $this->save_question($quiz, $this->question_text($questionhtml, $key), null);
            quiz_add_quiz_question($questionid, $quiz, 0, 0);
        } catch (\Throwable $e) {
            foreach ($made as $cmid) {
                try {
                    self::delete_cm($courseid, $cmid);
                } catch (\Throwable $ignored) {
                    debugging("local_mathgpt: could not delete half-made module {$cmid}", DEBUG_DEVELOPER);
                }
            }
            throw $e;
        }

        return [
            'quiz_cmid'  => (int) $quiz->cmid,
            'quizid'     => (int) $quiz->id,
            'questionid' => (int) $questionid,
            'lock_cmid'  => (int) $lock['cmid'],
            'key'        => $key,
            'quiz_url'   => (new \moodle_url('/mod/quiz/view.php', ['id' => $quiz->cmid]))->out(false),
        ];
    }

    /**
     * Change a locked quiz. Only keys present in $updates change.
     *
     * Name and close time are written to their own fields, not through update_module(): a full module update
     * rewrites every quiz setting from the given data and would undo settings other plugins keep on the quiz
     * (LockDown Browser's included).
     *
     * @param int   $quizcmid Quiz course module id.
     * @param array $updates  Keys: name, visible, timeclose, question_html, lock_params.
     * @return array {quiz_cmid, lock_cmid, key}
     */
    public function update(int $quizcmid, array $updates): array {
        global $DB;

        [$cm, $quiz, $key] = $this->load_quiz($quizcmid);
        $lockcm = $this->find_lock_cm((int) $cm->course, $key);
        $changed = false;

        if (isset($updates['name']) && $updates['name'] !== $quiz->name) {
            $DB->set_field('quiz', 'name', $updates['name'], ['id' => $quiz->id]);
            $quiz->name = $updates['name'];
            $changed = true;
        }
        if (isset($updates['timeclose']) && (int) $updates['timeclose'] !== (int) $quiz->timeclose) {
            $DB->set_field('quiz', 'timeclose', (int) $updates['timeclose'], ['id' => $quiz->id]);
            $quiz->timeclose = (int) $updates['timeclose'];
            $changed = true;
        }
        if ($changed) {
            $DB->set_field('quiz', 'timemodified', time(), ['id' => $quiz->id]);
            $quiz->cmid = $cm->id;
            $quiz->coursemodule = $cm->id;
            quiz_update_events($quiz);
            quiz_grade_item_update($quiz);
            quiz_update_open_attempts(['quizid' => $quiz->id]);
            rebuild_course_cache((int) $cm->course, true);
            \core\event\course_module_updated::create_from_cm($cm)->trigger();
        }
        if (isset($updates['visible']) && (int) $updates['visible'] !== (int) $cm->visible) {
            set_coursemodule_visible($cm->id, (int) $updates['visible']);
        }
        if (isset($updates['question_html'])) {
            $quiz->cmid = $cm->id;
            $current = $this->question_row($quiz);
            $text = $this->question_text($updates['question_html'], $key);
            if ($current === null) {
                $questionid = $this->save_question($quiz, $text, null);
                quiz_add_quiz_question($questionid, $quiz, 0, 0);
            } else if ($current->questiontext !== $text) {
                $this->save_question($quiz, $text, $current);
            }
        }
        if ($lockcm !== null && (isset($updates['lock_params']) || isset($updates['name']))) {
            $lockupdates = [];
            if (isset($updates['lock_params'])) {
                $lockupdates['custom_params'] = $updates['lock_params'];
            }
            if (isset($updates['name'])) {
                $lockupdates['name'] = $this->lock_name($updates['name']);
            }
            (new lti_manager())->update((int) $lockcm->id, $lockupdates);
        }
        if ($lockcm !== null && isset($updates['visible'])) {
            self::follow_quiz_visibility((int) $lockcm->id, (int) $updates['visible']);
        }

        return [
            'quiz_cmid' => (int) $cm->id,
            'lock_cmid' => $lockcm ? (int) $lockcm->id : null,
            'key'       => $key,
        ];
    }

    /**
     * Show or hide a lock activity with its quiz. Shown, it stays stealth (available, not on the course page).
     *
     * @param int $lockcmid Lock activity cmid.
     * @param int $visible  1 when the quiz is shown to students.
     */
    public static function follow_quiz_visibility(int $lockcmid, int $visible): void {
        $visible = $visible ? 1 : 0;
        $cm = get_coursemodule_from_id('lti', $lockcmid, 0, false, MUST_EXIST);
        if ((int) $cm->visible === $visible && (int) $cm->visibleoncoursepage === 0) {
            return;
        }
        set_coursemodule_visible($lockcmid, $visible, 0);
    }

    /**
     * Make an entry's lock activity follow its quiz before lock.php opens it. A teacher can show or hide the quiz in
     * Moodle itself, which MathGPT does not hear about, so the lock activity would stay as it was. It is shown only
     * when the quiz is shown and this user can see it, so a hidden quiz's (a draft exam's) lock activity stays hidden.
     *
     * @param \stdClass $entry  A find_entry result.
     * @param int       $userid The user who opens it.
     */
    public static function follow_quiz_of_entry(\stdClass $entry, int $userid): void {
        $quizcm = get_fast_modinfo($entry->courseid, $userid)->get_cm($entry->quizcmid);
        if (!$quizcm->visible) {
            self::follow_quiz_visibility($entry->lockcmid, 0);
        } else if ($quizcm->uservisible) {
            self::follow_quiz_visibility($entry->lockcmid, 1);
        }
    }

    /**
     * Hide the lock activity of every hidden locked quiz (pairs made before lock activities followed their quiz).
     *
     * @return int How many lock activities were hidden.
     */
    public static function hide_locks_of_hidden_quizzes(): int {
        global $DB;

        $quizlike = $DB->sql_like('qcm.idnumber', ':quizprefix');
        $rows = $DB->get_records_sql(
            "SELECT lcm.id
               FROM {course_modules} qcm
               JOIN {modules} qm ON qm.id = qcm.module AND qm.name = 'quiz'
               JOIN {course_modules} lcm ON lcm.course = qcm.course AND lcm.deletioninprogress = 0 AND lcm.visible = 1
                    AND lcm.idnumber = " . $DB->sql_concat(':lockprefix', $DB->sql_substr('qcm.idnumber', strlen(self::QUIZ_PREFIX) + 1)) . "
               JOIN {modules} lm ON lm.id = lcm.module AND lm.name = 'lti'
              WHERE qcm.visible = 0 AND qcm.deletioninprogress = 0 AND $quizlike",
            [
                'quizprefix' => $DB->sql_like_escape(self::QUIZ_PREFIX) . '%',
                'lockprefix' => self::LOCK_PREFIX,
            ]
        );
        foreach ($rows as $row) {
            self::follow_quiz_visibility((int) $row->id, 0);
        }
        return count($rows);
    }

    /**
     * Delete a locked quiz and its lock activity.
     *
     * @param int $quizcmid Quiz course module id.
     * @return array {success, deleted}
     */
    public function delete(int $quizcmid, ?int $lockcmid = null): array {
        global $DB;

        try {
            [$cm, , $key] = $this->load_quiz($quizcmid);
        } catch (\dml_missing_record_exception $e) {
            // The teacher deleted the quiz in Moodle: its lock activity may still be there. Remove it, then answer
            // "not found" for the quiz as before.
            if ($lockcmid) {
                $this->delete_orphan_lock($lockcmid);
            }
            throw $e;
        }
        $deleted = [];
        $lockcm = $this->find_lock_cm((int) $cm->course, $key);
        // Clear the idnumbers first: a copy restored from the recycle bin is then a plain quiz and activity, never a
        // working pair for an exam MathGPT has deleted.
        foreach (array_filter([$lockcm ? (int) $lockcm->id : null, (int) $cm->id]) as $id) {
            $DB->set_field('course_modules', 'idnumber', '', ['id' => $id]);
        }
        if ($lockcm !== null) {
            self::delete_cm((int) $cm->course, (int) $lockcm->id);
            $deleted[] = (int) $lockcm->id;
        }
        self::delete_cm((int) $cm->course, (int) $cm->id);
        $deleted[] = (int) $cm->id;
        return ['success' => true, 'deleted' => $deleted];
    }

    /**
     * Called before any course module is deleted: when it is a locked quiz, delete its lock activity too (cleared
     * idnumber first, so the lock's own delete does not come back here). Never stops the quiz's delete.
     *
     * @param \stdClass $cm The course_modules row being deleted.
     */
    public static function delete_lock_of(\stdClass $cm): void {
        global $DB;

        $idnumber = (string) ($cm->idnumber ?? '');
        if (strpos($idnumber, self::QUIZ_PREFIX) !== 0) {
            return;
        }
        $key = substr($idnumber, strlen(self::QUIZ_PREFIX));
        try {
            $lock = $DB->get_record_select(
                'course_modules',
                'course = ? AND idnumber = ? AND deletioninprogress = 0',
                [$cm->course, self::LOCK_PREFIX . $key],
                'id',
                IGNORE_MULTIPLE
            );
            if ($lock) {
                $DB->set_field('course_modules', 'idnumber', '', ['id' => $lock->id]);
                self::delete_cm((int) $cm->course, (int) $lock->id);
            }
        } catch (\Throwable $e) {
            debugging('local_mathgpt: could not delete the lock activity of quiz ' . $cm->id . ': ' . $e->getMessage(),
                DEBUG_DEVELOPER);
        }
    }

    /**
     * Delete a lock activity whose quiz is gone. Only a cm that is a lock activity (its idnumber) is touched.
     *
     * @param int $lockcmid Lock activity cmid.
     */
    private function delete_orphan_lock(int $lockcmid): void {
        global $DB;

        $cm = $DB->get_record('course_modules', ['id' => $lockcmid]);
        if (!$cm || strpos((string) $cm->idnumber, self::LOCK_PREFIX) !== 0 || !empty($cm->deletioninprogress)) {
            return;
        }
        require_capability('moodle/course:manageactivities', \context_module::instance($lockcmid));
        $key = substr($cm->idnumber, strlen(self::LOCK_PREFIX));
        if ($DB->record_exists_select(
            'course_modules',
            'course = ? AND idnumber = ? AND deletioninprogress = 0',
            [$cm->course, self::QUIZ_PREFIX . $key]
        )) {
            return; // Its quiz is still there: not an orphan.
        }
        $DB->set_field('course_modules', 'idnumber', '', ['id' => $lockcmid]);
        self::delete_cm((int) $cm->course, $lockcmid);
    }

    /**
     * Every locked quiz of a course.
     *
     * @param int $courseid Course id.
     * @return array List of {quiz_cmid, quizid, name, visible, timeclose, key, lock_cmid, lock_params, question_html,
     *               quiz_url}.
     */
    public function list(int $courseid): array {
        global $DB;

        $like = $DB->sql_like('cm.idnumber', ':prefix');
        $rows = $DB->get_records_sql(
            "SELECT cm.id AS cmid, cm.idnumber, cm.visible, q.id AS quizid, q.name, q.timeclose, q.course
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
               JOIN {quiz} q ON q.id = cm.instance
              WHERE cm.course = :courseid AND cm.deletioninprogress = 0 AND $like
           ORDER BY cm.id",
            ['courseid' => $courseid, 'prefix' => $DB->sql_like_escape(self::QUIZ_PREFIX) . '%']
        );
        $result = [];
        foreach ($rows as $row) {
            $key = substr($row->idnumber, strlen(self::QUIZ_PREFIX));
            $lockcm = $this->find_lock_cm($courseid, $key);
            $quiz = (object) ['id' => $row->quizid, 'cmid' => $row->cmid];
            $question = $this->question_row($quiz);
            $result[] = [
                'quiz_cmid'     => (int) $row->cmid,
                'quizid'        => (int) $row->quizid,
                'name'          => $row->name,
                'visible'       => (int) $row->visible,
                'timeclose'     => (int) $row->timeclose,
                'key'           => $key,
                'lock_cmid'     => $lockcm ? (int) $lockcm->id : null,
                'lock_params'   => $lockcm ? $this->lock_params($lockcm) : (object) [],
                'question_html' => $question ? $question->questiontext : '',
                'quiz_url'      => (new \moodle_url('/mod/quiz/view.php', ['id' => $row->cmid]))->out(false),
            ];
        }
        return $result;
    }

    /**
     * The pair the user may enter by lock.php: the lock activity with this key in a course where the user has an
     * attempt in progress on its quiz. The most recently touched attempt wins.
     *
     * @param string $key    Pair key.
     * @param int    $userid User id.
     * @return \stdClass|null {lockcmid, quizcmid, courseid} or null.
     */
    public function find_entry(string $key, int $userid, ?int $courseid = null): ?\stdClass {
        global $DB;

        if (!self::is_key($key)) {
            return null;
        }
        $incourse = $courseid ? 'AND lcm.course = :courseid' : '';
        $rows = $DB->get_records_sql(
            "SELECT lcm.id AS lockcmid, qcm.id AS quizcmid, lcm.course AS courseid, MAX(qa.timemodified) AS lasttouch
               FROM {course_modules} lcm
               JOIN {modules} lm ON lm.id = lcm.module AND lm.name = 'lti'
               JOIN {course_modules} qcm ON qcm.course = lcm.course AND qcm.idnumber = :quizidn
                                         AND qcm.deletioninprogress = 0
               JOIN {modules} qm ON qm.id = qcm.module AND qm.name = 'quiz'
               JOIN {quiz_attempts} qa ON qa.quiz = qcm.instance AND qa.userid = :userid
                                       AND qa.state IN ('inprogress', 'overdue')
              WHERE lcm.idnumber = :lockidn AND lcm.deletioninprogress = 0 $incourse
           GROUP BY lcm.id, qcm.id, lcm.course
           ORDER BY lasttouch DESC",
            [
                'quizidn' => self::QUIZ_PREFIX . $key,
                'lockidn' => self::LOCK_PREFIX . $key,
                'userid'  => $userid,
                'courseid' => (int) $courseid,
            ],
            0,
            1
        );
        $row = reset($rows);
        if (!$row) {
            return null;
        }
        return (object) [
            'lockcmid' => (int) $row->lockcmid,
            'quizcmid' => (int) $row->quizcmid,
            'courseid' => (int) $row->courseid,
        ];
    }

    /**
     * Remember that the user came through lock.php for this lock activity.
     *
     * @param int $lockcmid Lock activity cmid.
     * @param int $userid   User id.
     */
    public function record_pass(int $lockcmid, int $userid): void {
        $this->pass_cache()->set("{$userid}_{$lockcmid}", time());
    }

    /**
     * Whether an LTI launch of this lock activity by this user may open the exam: the user passed lock.php for it
     * within PASS_TTL and still has an attempt in progress on its quiz in this course. A pass lets in one launch: it
     * is used up when it answers yes, so the same pass cannot open the exam again in another browser.
     *
     * @param int $lockcmid Lock activity cmid.
     * @param int $userid   User id.
     * @return array {allowed: bool, reason: ok|no_pass|no_attempt}
     */
    public function check_entry(int $lockcmid, int $userid): array {
        $lockcm = get_coursemodule_from_id('lti', $lockcmid, 0, false, MUST_EXIST);
        $passed = $this->pass_cache()->get("{$userid}_{$lockcmid}");
        if (!$passed || $passed < time() - self::PASS_TTL) {
            return ['allowed' => false, 'reason' => 'no_pass'];
        }
        $key = substr((string) $lockcm->idnumber, strlen(self::LOCK_PREFIX));
        $entry = $this->find_entry($key, $userid, (int) $lockcm->course);
        if ($entry === null || $entry->lockcmid !== $lockcmid) {
            return ['allowed' => false, 'reason' => 'no_attempt'];
        }
        $this->pass_cache()->delete("{$userid}_{$lockcmid}");
        return ['allowed' => true, 'reason' => 'ok'];
    }

    /**
     * Delete a course module now (not in the background), on every supported Moodle version.
     *
     * @param int $courseid Course id.
     * @param int $cmid     Course module id.
     */
    private static function delete_cm(int $courseid, int $cmid): void {
        if (method_exists('\\core_courseformat\\local\\cmactions', 'delete')) {
            \core_courseformat\formatactions::cm($courseid)->delete($cmid); // Moodle 5.2+.
        } else {
            course_delete_module($cmid);
        }
    }

    /**
     * Load a locked quiz by cmid.
     *
     * @param int $quizcmid Quiz course module id.
     * @return array [cm, quiz row, key]
     * @throws \dml_missing_record_exception When the cm is gone or is not a locked quiz.
     */
    private function load_quiz(int $quizcmid): array {
        global $DB;

        $cm = get_coursemodule_from_id('quiz', $quizcmid, 0, false, MUST_EXIST);
        if (!empty($cm->deletioninprogress) || strpos((string) $cm->idnumber, self::QUIZ_PREFIX) !== 0) {
            throw new \dml_missing_record_exception('course_modules');
        }
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        return [$cm, $quiz, substr($cm->idnumber, strlen(self::QUIZ_PREFIX))];
    }

    /**
     * The lock activity of a pair in a course.
     *
     * @param int    $courseid Course id.
     * @param string $key      Pair key.
     * @return \stdClass|null The course_modules row.
     */
    private function find_lock_cm(int $courseid, string $key): ?\stdClass {
        global $DB;

        $row = $DB->get_record_sql(
            "SELECT cm.*
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'lti'
              WHERE cm.course = :courseid AND cm.idnumber = :idnumber AND cm.deletioninprogress = 0",
            ['courseid' => $courseid, 'idnumber' => self::LOCK_PREFIX . $key],
            IGNORE_MULTIPLE
        );
        return $row ?: null;
    }

    /**
     * Custom params of a lock activity.
     *
     * @param \stdClass $lockcm course_modules row.
     * @return object Key-value pairs (an object, so an empty set encodes as {}).
     */
    private function lock_params(\stdClass $lockcm): object {
        global $DB;
        $raw = (string) $DB->get_field('lti', 'instructorcustomparameters', ['id' => $lockcm->instance]);
        return (object) (new lti_manager())->decode_custom_params($raw);
    }

    /**
     * Name of the lock activity, as teachers see it in the course.
     *
     * @param string $quizname Quiz name.
     * @return string
     */
    private function lock_name(string $quizname): string {
        return shorten_text(get_string('lockactivityname', 'local_mathgpt', $quizname), 255);
    }

    /**
     * The question text with the lock link in place of the placeholder.
     *
     * @param string $html Question html with {lock_url}.
     * @param string $key  Pair key.
     * @return string
     */
    private function question_text(string $html, string $key): string {
        $url = s(self::lock_url($key)->out(false));
        $clean = clean_text(str_replace(self::LINK_PLACEHOLDER, $url, $html), FORMAT_HTML);
        if (strpos($clean, $url) === false) {
            throw new \invalid_parameter_exception('question_html: the lock link did not survive HTML cleaning');
        }
        return $clean;
    }

    /**
     * Make the quiz module.
     *
     * @param int    $courseid   Course id.
     * @param int    $sectionnum Section number.
     * @param string $name       Name.
     * @param int    $visible    Visible to students.
     * @param int    $timeclose  Close time or 0.
     * @param string $key        Pair key.
     * @return \stdClass The quiz row with cmid.
     */
    private function create_quiz(
        int $courseid,
        int $sectionnum,
        string $name,
        int $visible,
        int $timeclose,
        string $key
    ): \stdClass {
        global $DB;

        $info = (object) [
            'modulename'             => 'quiz',
            'course'                 => $courseid,
            'section'                => $sectionnum,
            'name'                   => $name,
            'visible'                => $visible,
            'cmidnumber'             => self::QUIZ_PREFIX . $key,
            'introeditor'            => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            'timeopen'               => 0,
            'timeclose'              => $timeclose,
            'timelimit'              => 0,
            'overduehandling'        => 'autosubmit',
            'graceperiod'            => 0,
            'preferredbehaviour'     => 'deferredfeedback',
            'attempts'               => 0,
            'attemptonlast'          => 0,
            'grademethod'            => QUIZ_GRADEHIGHEST,
            'decimalpoints'          => 2,
            'questiondecimalpoints'  => -1,
            'questionsperpage'       => 1,
            'navmethod'              => QUIZ_NAVMETHOD_FREE,
            'shuffleanswers'         => 0,
            'sumgrades'              => 0,
            'grade'                  => 0,
            'quizpassword'           => '',
            'subnet'                 => '',
            'browsersecurity'        => '-',
            'delay1'                 => 0,
            'delay2'                 => 0,
            'showuserpicture'        => 0,
            'showblocks'             => 0,
        ];
        // Review pages never show the question (its link holds the lock key): "The attempt" and everything under it
        // are off after the attempt; during the attempt the student needs the question.
        foreach (['attempt', 'correctness', 'maxmarks', 'marks', 'specificfeedback', 'generalfeedback',
                'rightanswer', 'overallfeedback'] as $field) {
            $info->{$field . 'during'} = 1;
            foreach (['immediately', 'open', 'closed'] as $when) {
                $info->{$field . $when} = 0;
            }
        }
        $info = create_module($info);
        $quiz = $DB->get_record('quiz', ['id' => $info->instance], '*', MUST_EXIST);
        $quiz->cmid = (int) $info->coursemodule;
        $quiz->coursemodule = $quiz->cmid;
        return $quiz;
    }

    /**
     * Save the True/False question in the quiz's own question category. With $current set, save a new version of
     * that question (the quiz slot follows the latest version).
     *
     * @param \stdClass      $quiz    Quiz row with cmid.
     * @param string         $text    Question text (HTML).
     * @param \stdClass|null $current The question row to version, or null for a new question.
     * @return int The new question id.
     */
    protected function save_question(\stdClass $quiz, string $text, ?\stdClass $current): int {
        $context = \context_module::instance($quiz->cmid);
        $category = $this->default_category($context);

        $question = new \stdClass();
        $question->qtype = 'truefalse';
        if ($current !== null) {
            $question->id = (int) $current->id;
        }
        $form = new \stdClass();
        $form->category = $category->id . ',' . $context->id;
        $form->name = self::QUESTION_NAME;
        $form->questiontext = ['text' => $text, 'format' => FORMAT_HTML];
        $form->generalfeedback = ['text' => '', 'format' => FORMAT_HTML];
        $form->defaultmark = 0;
        $form->penalty = 1;
        $form->correctanswer = '1';
        $form->feedbacktrue = ['text' => '', 'format' => FORMAT_HTML];
        $form->feedbackfalse = ['text' => '', 'format' => FORMAT_HTML];
        $form->showstandardinstruction = 0;
        $form->status = \core_question\local\bank\question_version_status::QUESTION_STATUS_READY;

        $saved = \question_bank::get_qtype('truefalse')->save_question($question, $form);
        return (int) $saved->id;
    }

    /**
     * The default question category of the quiz's own context, made when missing.
     *
     * @param \context_module $context Quiz context.
     * @return \stdClass Category row.
     */
    private function default_category(\context_module $context): \stdClass {
        $function = new \ReflectionFunction('question_get_default_category');
        if ($function->getNumberOfParameters() >= 2) {
            $category = question_get_default_category($context->id, true);
        } else {
            // Moodle 4.3/4.4: no create flag; make the context's default categories first.
            question_make_default_categories([$context]);
            $category = question_get_default_category($context->id);
        }
        if (!$category) {
            throw new \moodle_exception('nocategory', 'local_mathgpt');
        }
        return $category;
    }

    /**
     * The latest version of the question in the quiz's first slot.
     *
     * @param \stdClass $quiz Quiz with id and cmid.
     * @return \stdClass|null Question row (id, questiontext).
     */
    private function question_row(\stdClass $quiz): ?\stdClass {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT q.id, q.questiontext
               FROM {quiz_slots} qs
               JOIN {question_references} qr ON qr.itemid = qs.id AND qr.component = 'mod_quiz'
                                              AND qr.questionarea = 'slot'
               JOIN {question_versions} qv ON qv.questionbankentryid = qr.questionbankentryid
               JOIN {question} q ON q.id = qv.questionid
              WHERE qs.quizid = :quizid
           ORDER BY qs.slot ASC, qv.version DESC",
            ['quizid' => $quiz->id],
            0,
            1
        );
        $row = reset($rows);
        return $row ?: null;
    }

    /**
     * Application cache of lock.php passes (no table: the plugin adds no DB schema).
     *
     * @return \cache
     */
    private function pass_cache(): \cache {
        return \cache::make_from_params(\cache_store::MODE_APPLICATION, 'local_mathgpt', 'lockpass', [], [
            'simplekeys' => true,
            'simpledata' => true,
            'ttl'        => self::PASS_TTL,
        ]);
    }
}
