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
 * API dispatcher for local_mathgpt.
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
require_once(__DIR__ . '/lti_manager.php');
require_once(__DIR__ . '/quiz_manager.php');
require_once(__DIR__ . '/admin_step_exception.php');

/**
 * Dispatches API requests for the local_mathgpt plugin.
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api_handler {
    /**
     * Route an API function call to its handler.
     *
     * @param string $function Name of the API function to call.
     * @param array  $params   Request parameters.
     * @return array Handler result.
     * @throws \invalid_parameter_exception For unknown function names.
     */
    public function dispatch(string $function, array $params): ?array {
        switch ($function) {
            case 'get_courses':
                return $this->get_courses();
            case 'get_course':
                return $this->get_course($params);
            case 'get_course_contents':
                return $this->get_course_contents($params);
            case 'create_lti_activity':
                return $this->create_lti_activity($params);
            case 'update_lti_activity':
                return $this->update_lti_activity($params);
            case 'delete_lti_activity':
                return $this->delete_lti_activity($params);
            case 'create_section':
                return $this->create_section($params);
            case 'update_section':
                return $this->update_section($params);
            case 'delete_section':
                return $this->delete_section($params);
            case 'get_plugin_info':
                return $this->get_plugin_info();
            case 'create_locked_quiz':
                return $this->create_locked_quiz($params);
            case 'update_locked_quiz':
                return $this->update_locked_quiz($params);
            case 'delete_locked_quiz':
                return $this->delete_locked_quiz($params);
            case 'get_locked_quizzes':
                return $this->get_locked_quizzes($params);
            case 'check_lock_entry':
                return $this->check_lock_entry($params);
            default:
                throw new \invalid_parameter_exception("Unknown function: {$function}");
        }
    }

    /**
     * List all courses the current user is enrolled in.
     *
     * @return array Course records with id, fullname, shortname, visible, startdate, enddate, timecreated, summary.
     */
    private function get_courses(): array {
        global $USER;
        $courses = enrol_get_users_courses(
            $USER->id,
            false,
            'id,fullname,shortname,visible,startdate,enddate,timecreated,summary',
            'fullname ASC'
        );
        $result = [];
        foreach ($courses as $course) {
            $result[] = [
                'id'          => (int)$course->id,
                'fullname'    => $course->fullname,
                'shortname'   => $course->shortname,
                'visible'     => (int)$course->visible,
                'startdate'   => (int)$course->startdate,
                'enddate'     => (int)$course->enddate,
                'timecreated' => (int)$course->timecreated,
                'summary'     => $course->summary ?? '',
            ];
        }
        return $result;
    }

    /**
     * Return details for a single course by ID.
     *
     * @param array $params Must contain 'courseid'.
     * @return array Course record with id, fullname, shortname, visible, startdate, enddate, timecreated, summary.
     * @throws \invalid_parameter_exception If courseid is missing.
     */
    private function get_course(array $params): ?array {
        global $USER;
        if (empty($params['courseid'])) {
            throw new \invalid_parameter_exception('Missing required param: courseid');
        }
        $courseid = validate_param($params['courseid'], PARAM_INT);
        if ($courseid <= 0) {
            throw new \invalid_parameter_exception('courseid must be a positive integer');
        }
        try {
            $course = get_course($courseid);
        } catch (\dml_missing_record_exception $e) {
            return null;
        }
        $context = \context_course::instance($course->id);
        if (!is_enrolled($context, $USER->id)) {
            return null;
        }
        return [
            'id'          => (int) $course->id,
            'fullname'    => $course->fullname,
            'shortname'   => $course->shortname,
            'visible'     => (int) $course->visible,
            'startdate'   => (int) $course->startdate,
            'enddate'     => (int) $course->enddate,
            'timecreated' => (int) $course->timecreated,
            'summary'     => $course->summary ?? '',
        ];
    }

    /**
     * Return sections and modules for a course.
     *
     * @param array $params Must contain 'courseid'.
     * @return array Sections, each with a nested modules array.
     * @throws \invalid_parameter_exception If courseid is missing.
     */
    private function get_course_contents(array $params): array {
        global $DB, $USER;

        if (empty($params['courseid'])) {
            throw new \invalid_parameter_exception('Missing required param: courseid');
        }
        $courseid = validate_param($params['courseid'], PARAM_INT);
        if ($courseid <= 0) {
            throw new \invalid_parameter_exception('courseid must be a positive integer');
        }
        $course  = get_course($courseid); // Throws dml_missing_record_exception if absent.
        if (!is_enrolled(\context_course::instance($courseid), $USER->id)) {
            throw new \required_capability_exception(\context_course::instance($courseid), 'moodle/course:view', 'nopermissions', '');
        }
        $modinfo = get_fast_modinfo($course);

        // Batch-load custom params for all LTI activities in this course.
        $ltiparams = [];
        $rows = $DB->get_records_sql(
            'SELECT cm.id AS cmid, l.instructorcustomparameters
               FROM {course_modules} cm
               JOIN {lti} l ON l.id = cm.instance
              WHERE cm.course = :courseid',
            ['courseid' => $courseid]
        );
        foreach ($rows as $row) {
            $decoded = [];
            foreach (explode("\n", $row->instructorcustomparameters ?? '') as $line) {
                [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
                if (trim($k) !== '') {
                    $decoded[trim($k)] = trim($v);
                }
            }
            $ltiparams[(int)$row->cmid] = $decoded;
        }

        $result = [];
        foreach ($modinfo->get_section_info_all() as $sectioninfo) {
            $modules = [];
            foreach ($modinfo->sections[$sectioninfo->section] ?? [] as $cmid) {
                $cm = $modinfo->cms[$cmid];
                // 1. Check if the module is marked for deletion (The "Ghost" fix)
                if ($cm->deletioninprogress) {
                    continue;
                }
                // 2. Check if the current user (token holder) can actually see it.
                if (!$cm->uservisible) {
                    continue;
                }
                // 3. A locked quiz's lock activity is not course content: it opens only from inside its quiz.
                $idnumber = (string) $cm->idnumber;
                if ($cm->modname === 'lti' && strpos($idnumber, quiz_manager::LOCK_PREFIX) === 0) {
                    continue;
                }
                $module = [
                    'id'      => (int)$cm->id,
                    'modname' => $cm->modname,
                    'name'    => $cm->name,
                    'visible' => (int)$cm->visible,
                ];
                if ($cm->modname === 'quiz' && strpos($idnumber, quiz_manager::QUIZ_PREFIX) === 0) {
                    $module['locked_quiz'] = true;
                }
                if ($cm->modname === 'lti' && !empty($ltiparams[(int)$cm->id])) {
                    $module['custom_params'] = $ltiparams[(int)$cm->id];
                }
                $modules[] = $module;
            }
            $result[] = [
                'id'        => (int)$sectioninfo->id,
                'name'      => get_section_name($course, $sectioninfo),
                'modules'   => $modules,
                'component' => isset($sectioninfo->component) ? (string)$sectioninfo->component : '',
            ];
        }
        return $result;
    }

    /**
     * Create an LTI 1.3 activity in a course section.
     *
     * @param array $params Must contain 'courseid', 'sectionnum', 'name'. Optional: 'custom_params'.
     * @return array Created activity data.
     * @throws \invalid_parameter_exception If a required param is missing.
     */
    private function create_lti_activity(array $params): array {
        foreach (['courseid', 'sectionnum', 'name'] as $field) {
            if (!isset($params[$field]) || $params[$field] === '') {
                throw new \invalid_parameter_exception("Missing required param: {$field}");
            }
        }
        $courseid   = validate_param($params['courseid'],   PARAM_INT);
        $sectionnum = validate_param($params['sectionnum'], PARAM_INT);
        $name       = clean_param(   $params['name'],       PARAM_TEXT);
        if ($courseid <= 0) {
            throw new \invalid_parameter_exception('courseid must be a positive integer');
        }
        if ($sectionnum < 0) {
            throw new \invalid_parameter_exception('sectionnum must be a non-negative integer');
        }
        if ($name === '') {
            throw new \invalid_parameter_exception('name cannot be empty');
        }
        require_capability('moodle/course:manageactivities', \context_course::instance($courseid));
        $customparams = [];
        if (isset($params['custom_params']) && is_array($params['custom_params'])) {
            foreach ($params['custom_params'] as $k => $v) {
                $cleankey = validate_param((string) $k, PARAM_ALPHANUMEXT);
                $customparams[$cleankey] = clean_param((string) $v, PARAM_TEXT);
            }
        }
        return (new lti_manager())->create($courseid, $sectionnum, $name, $customparams);
    }

    /**
     * Update an existing LTI activity.
     *
     * @param array $params Must contain 'cmid'. Optional: 'name', 'visible', 'custom_params'.
     * @return array Updated activity data.
     * @throws \invalid_parameter_exception If cmid is missing.
     */
    private function update_lti_activity(array $params): array {
        if (empty($params['cmid'])) {
            throw new \invalid_parameter_exception('Missing required param: cmid');
        }
        $cmid = validate_param($params['cmid'], PARAM_INT);
        if ($cmid <= 0) {
            throw new \invalid_parameter_exception('cmid must be a positive integer');
        }
        require_capability('moodle/course:manageactivities', \context_module::instance($cmid));
        $updates = [];
        if (isset($params['name'])) {
            $updates['name'] = clean_param($params['name'], PARAM_TEXT);
            if ($updates['name'] === '') {
                throw new \invalid_parameter_exception('name cannot be empty');
            }
        }
        if (isset($params['visible'])) {
            $visible = validate_param($params['visible'], PARAM_INT);
            if ($visible !== 0 && $visible !== 1) {
                throw new \invalid_parameter_exception('visible must be 0 or 1');
            }
            $updates['visible'] = $visible;
        }
        if (isset($params['custom_params']) && is_array($params['custom_params'])) {
            $updates['custom_params'] = [];
            foreach ($params['custom_params'] as $k => $v) {
                $cleankey = validate_param((string) $k, PARAM_ALPHANUMEXT);
                $updates['custom_params'][$cleankey] = clean_param((string) $v, PARAM_TEXT);
            }
        }
        return (new lti_manager())->update($cmid, $updates);
    }

    /**
     * Delete an LTI activity by course module ID.
     *
     * @param array $params Must contain 'cmid'.
     * @return array Success indicator.
     * @throws \invalid_parameter_exception If cmid is missing.
     */
    private function delete_lti_activity(array $params): array {
        if (empty($params['cmid'])) {
            throw new \invalid_parameter_exception('Missing required param: cmid');
        }
        $cmid = validate_param($params['cmid'], PARAM_INT);
        if ($cmid <= 0) {
            throw new \invalid_parameter_exception('cmid must be a positive integer');
        }
        require_capability('moodle/course:manageactivities', \context_module::instance($cmid));
        return (new lti_manager())->delete($cmid);
    }

    /**
     * Update a course section's name, visibility, or summary.
     *
     * @param array $params Must contain 'sectionid'. Optional: 'name', 'visible', 'summary'.
     * @return array Updated section data.
     * @throws \invalid_parameter_exception If sectionid is missing or no updatable fields provided.
     */
    private function update_section(array $params): array {
        global $DB;
        if (empty($params['sectionid'])) {
            throw new \invalid_parameter_exception('Missing required param: sectionid');
        }
        $sectionid = validate_param($params['sectionid'], PARAM_INT);
        if ($sectionid <= 0) {
            throw new \invalid_parameter_exception('sectionid must be a positive integer');
        }
        $updates = [];
        if (isset($params['name'])) {
            $updates['name'] = clean_param($params['name'], PARAM_TEXT);
        }
        if (isset($params['visible'])) {
            $visible = validate_param($params['visible'], PARAM_INT);
            if ($visible !== 0 && $visible !== 1) {
                throw new \invalid_parameter_exception('visible must be 0 or 1');
            }
            $updates['visible'] = $visible;
        }
        if (isset($params['summary'])) {
            $updates['summary'] = clean_param($params['summary'], PARAM_CLEANHTML);
        }
        if (empty($updates)) {
            throw new \invalid_parameter_exception('No updatable fields provided (name, visible, summary)');
        }
        $record  = $DB->get_record('course_sections', ['id' => $sectionid], '*', MUST_EXIST);
        require_capability('moodle/course:update', \context_course::instance($record->course));
        $course  = get_course($record->course);
        course_update_section($course, $record, $updates);

        // Re-fetch to return current state.
        $record = $DB->get_record('course_sections', ['id' => $sectionid], '*', MUST_EXIST);
        return [
            'id'      => (int) $record->id,
            'section' => (int) $record->section,
            'name'    => get_section_name($course, $record),
            'visible' => (int) $record->visible,
        ];
    }

    /**
     * Delete a course section.
     *
     * @param array $params Must contain 'sectionid'. Optional: 'force' to delete non-empty sections.
     * @return array Success indicator.
     * @throws \invalid_parameter_exception If sectionid is missing.
     * @throws \moodle_exception If the section cannot be deleted.
     */
    private function delete_section(array $params): array {
        global $DB;
        if (empty($params['sectionid'])) {
            throw new \invalid_parameter_exception('Missing required param: sectionid');
        }
        $sectionid = validate_param($params['sectionid'], PARAM_INT);
        if ($sectionid <= 0) {
            throw new \invalid_parameter_exception('sectionid must be a positive integer');
        }
        $record      = $DB->get_record('course_sections', ['id' => $sectionid], '*', MUST_EXIST);
        require_capability('moodle/course:update', \context_course::instance($record->course));
        $course      = get_course($record->course);
        $modinfo     = get_fast_modinfo($course);
        $sectioninfo = $modinfo->get_section_info_by_id($sectionid, MUST_EXIST);
        $force       = !empty($params['force']);

        if (!course_delete_section($course, $sectioninfo, $force)) {
            throw new \moodle_exception('cannotdeletesection', 'local_mathgpt');
        }
        return ['success' => true];
    }

    /**
     * Create a new section in a course.
     *
     * @param array $params Must contain 'courseid'. Optional: 'position', 'name'.
     * @return array Created section data.
     * @throws \invalid_parameter_exception If courseid is missing.
     */
    private function create_section(array $params): array {
        if (empty($params['courseid'])) {
            throw new \invalid_parameter_exception('Missing required param: courseid');
        }
        $courseid = validate_param($params['courseid'], PARAM_INT);
        if ($courseid <= 0) {
            throw new \invalid_parameter_exception('courseid must be a positive integer');
        }
        $course   = get_course($courseid);
        require_capability('moodle/course:update', \context_course::instance($courseid));
        $position = 0;
        if (isset($params['position'])) {
            $position = validate_param($params['position'], PARAM_INT);
            if ($position < 0) {
                throw new \invalid_parameter_exception('position must be a non-negative integer');
            }
        }
        $section  = course_create_section($course, $position);

        if (!empty($params['name'])) {
            $name = clean_param($params['name'], PARAM_TEXT);
            if ($name !== '') {
                course_update_section($course, $section, ['name' => $name]);
                $section->name = $name;
            }
        }

        return [
            'id'      => (int) $section->id,
            'section' => (int) $section->section,
            'name'    => get_section_name($course, $section),
        ];
    }

    /** Functions this plugin version answers (get_plugin_info lists them). */
    const FUNCTIONS = [
        'get_courses', 'get_course', 'get_course_contents',
        'create_lti_activity', 'update_lti_activity', 'delete_lti_activity',
        'create_section', 'update_section', 'delete_section',
        'get_plugin_info', 'create_locked_quiz', 'update_locked_quiz', 'delete_locked_quiz',
        'get_locked_quizzes', 'check_lock_entry',
    ];

    /**
     * This plugin copy's version and the site settings its functions need.
     *
     * @return array {component, version, release, functions, allowstealth, ltitoolid}
     */
    private function get_plugin_info(): array {
        global $CFG;
        $plugin = \core_plugin_manager::instance()->get_plugin_info('local_mathgpt');
        return [
            'component'    => 'local_mathgpt',
            'version'      => (int) ($plugin->versiondisk ?? 0),
            'release'      => (string) ($plugin->release ?? ''),
            'functions'    => self::FUNCTIONS,
            'allowstealth' => !empty($CFG->allowstealth),
            'ltitoolid'    => (int) get_config('local_mathgpt', 'ltitoolid'),
        ];
    }

    /**
     * A positive int param.
     *
     * @param array  $params Request params.
     * @param string $field  Name.
     * @return int
     * @throws \invalid_parameter_exception When missing or not positive.
     */
    private function positive_int(array $params, string $field): int {
        if (!isset($params[$field]) || $params[$field] === '') {
            throw new \invalid_parameter_exception("Missing required param: {$field}");
        }
        $value = validate_param($params[$field], PARAM_INT);
        if ($value <= 0) {
            throw new \invalid_parameter_exception("{$field} must be a positive integer");
        }
        return $value;
    }

    /**
     * Optional 0/1 param.
     *
     * @param array  $params Request params.
     * @param string $field  Name.
     * @return int|null
     */
    private function optional_flag(array $params, string $field): ?int {
        if (!isset($params[$field])) {
            return null;
        }
        $value = validate_param($params[$field], PARAM_INT);
        if ($value !== 0 && $value !== 1) {
            throw new \invalid_parameter_exception("{$field} must be 0 or 1");
        }
        return $value;
    }

    /**
     * Optional Unix time param (0 = none).
     *
     * @param array  $params Request params.
     * @param string $field  Name.
     * @return int|null
     */
    private function optional_time(array $params, string $field): ?int {
        if (!isset($params[$field])) {
            return null;
        }
        $value = validate_param($params[$field], PARAM_INT);
        if ($value < 0) {
            throw new \invalid_parameter_exception("{$field} must be 0 or a Unix time");
        }
        return $value;
    }

    /**
     * Question html param. It must hold the {lock_url} placeholder; the quiz manager runs it through Moodle's HTML
     * cleaning once the link is in, and refuses it when the link does not survive.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private function question_html($value): string {
        $html = trim((string) $value);
        if (strlen($html) > 10000) {
            throw new \invalid_parameter_exception('question_html is too long');
        }
        if (strpos($html, quiz_manager::LINK_PLACEHOLDER) === false) {
            throw new \invalid_parameter_exception('question_html must hold the {lock_url} placeholder');
        }
        return $html;
    }

    /**
     * Custom params of the lock activity.
     *
     * @param mixed $value Raw value (an object/array of key => value).
     * @return array
     */
    private function lock_params($value): array {
        if (!is_array($value)) {
            throw new \invalid_parameter_exception('lock_params must be an object');
        }
        $result = [];
        foreach ($value as $k => $v) {
            $cleankey = validate_param((string) $k, PARAM_ALPHANUMEXT);
            $result[$cleankey] = clean_param((string) $v, PARAM_TEXT);
        }
        return $result;
    }

    /**
     * The quiz cm of a locked quiz, with the caller's right to change it checked.
     *
     * @param array $params Request params with cmid.
     * @return int
     */
    private function locked_quiz_cmid(array $params): int {
        $cmid = $this->positive_int($params, 'cmid');
        // Throws dml_missing_record_exception (HTTP 404) when the module is gone.
        get_coursemodule_from_id('quiz', $cmid, 0, false, MUST_EXIST);
        require_capability('moodle/course:manageactivities', \context_module::instance($cmid));
        return $cmid;
    }

    /**
     * Make a locked quiz (quiz + stealth lock activity + True/False question).
     *
     * @param array $params courseid, sectionnum, name, question_html, lock_params, visible, timeclose.
     * @return array {quiz_cmid, quizid, questionid, lock_cmid, key, quiz_url}
     */
    private function create_locked_quiz(array $params): array {
        $courseid = $this->positive_int($params, 'courseid');
        if (!isset($params['sectionnum']) || $params['sectionnum'] === '') {
            throw new \invalid_parameter_exception('Missing required param: sectionnum');
        }
        $sectionnum = validate_param($params['sectionnum'], PARAM_INT);
        if ($sectionnum < 0) {
            throw new \invalid_parameter_exception('sectionnum must be a non-negative integer');
        }
        $name = clean_param((string) ($params['name'] ?? ''), PARAM_TEXT);
        if ($name === '') {
            throw new \invalid_parameter_exception('name cannot be empty');
        }
        $html = $this->question_html($params['question_html'] ?? '');
        $lockparams = $this->lock_params($params['lock_params'] ?? []);
        $visible = $this->optional_flag($params, 'visible') ?? 1;
        $timeclose = $this->optional_time($params, 'timeclose') ?? 0;

        $context = \context_course::instance($courseid);
        require_capability('moodle/course:manageactivities', $context);
        require_capability('mod/quiz:addinstance', $context);
        require_capability('moodle/question:add', $context);
        return (new quiz_manager())->create($courseid, $sectionnum, $name, $html, $lockparams, $visible, $timeclose);
    }

    /**
     * Change a locked quiz: name, visibility, close time, question text, lock activity params (copy relink).
     *
     * @param array $params cmid + optional name, visible, timeclose, question_html, lock_params.
     * @return array {quiz_cmid, lock_cmid, key}
     */
    private function update_locked_quiz(array $params): array {
        $cmid = $this->locked_quiz_cmid($params);
        $updates = [];
        if (isset($params['name'])) {
            $updates['name'] = clean_param((string) $params['name'], PARAM_TEXT);
            if ($updates['name'] === '') {
                throw new \invalid_parameter_exception('name cannot be empty');
            }
        }
        if (($visible = $this->optional_flag($params, 'visible')) !== null) {
            $updates['visible'] = $visible;
        }
        if (($timeclose = $this->optional_time($params, 'timeclose')) !== null) {
            $updates['timeclose'] = $timeclose;
        }
        if (isset($params['question_html'])) {
            $updates['question_html'] = $this->question_html($params['question_html']);
        }
        if (isset($params['lock_params'])) {
            $updates['lock_params'] = $this->lock_params($params['lock_params']);
        }
        return (new quiz_manager())->update($cmid, $updates);
    }

    /**
     * Delete a locked quiz and its lock activity.
     *
     * @param array $params cmid, optional lock_cmid (removed even when the quiz is gone).
     * @return array {success, deleted}
     */
    private function delete_locked_quiz(array $params): array {
        $cmid = $this->positive_int($params, 'cmid');
        $lockcmid = isset($params['lock_cmid']) ? validate_param($params['lock_cmid'], PARAM_INT) : 0;
        if (get_coursemodule_from_id('quiz', $cmid)) {
            require_capability('moodle/course:manageactivities', \context_module::instance($cmid));
        }
        // A quiz already gone answers "not found" (HTTP 404), after its left-over lock activity is removed.
        return (new quiz_manager())->delete($cmid, $lockcmid > 0 ? $lockcmid : null);
    }

    /**
     * Every locked quiz of a course.
     *
     * @param array $params courseid.
     * @return array List of locked quizzes.
     */
    private function get_locked_quizzes(array $params): array {
        $courseid = $this->positive_int($params, 'courseid');
        get_course($courseid); // Throws dml_missing_record_exception if absent.
        require_capability('moodle/course:manageactivities', \context_course::instance($courseid));
        return (new quiz_manager())->list($courseid);
    }

    /**
     * Whether a user's LTI launch of a lock activity came through lock.php with a quiz attempt in progress.
     *
     * @param array $params lock_cmid, userid.
     * @return array {allowed, reason}
     */
    private function check_lock_entry(array $params): array {
        $lockcmid = $this->positive_int($params, 'lock_cmid');
        $userid = $this->positive_int($params, 'userid');
        get_coursemodule_from_id('lti', $lockcmid, 0, false, MUST_EXIST);
        require_capability('moodle/course:manageactivities', \context_module::instance($lockcmid));
        return (new quiz_manager())->check_entry($lockcmid, $userid);
    }
}
