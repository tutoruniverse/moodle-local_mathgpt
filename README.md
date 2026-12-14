# local_mathgpt — Moodle LTI API Plugin

A Moodle local plugin that exposes a REST API for programmatically managing Moodle course content: courses, sections, and LTI 1.3 activities. Designed to be service-agnostic — any backend can use it by passing arbitrary LTI custom parameters.

## Requirements

- Moodle 4.3 or later
- [`local_oauth2`](https://moodle.org/plugins/local_oauth2) plugin installed and configured
- A configured LTI 1.3 external tool in Moodle (the tool ID is entered in the plugin settings)

## Installation

1. Download the plugin ZIP from the Moodle Plugin Directory or from the [GitHub releases](https://github.com/tutoruniverse/moodle-local_mathgpt/releases) page.
2. In Moodle, go to **Site Administration → Plugins → Install plugins** and upload the ZIP.
3. Follow the on-screen upgrade steps.

Alternatively, extract the ZIP to `{moodle_root}/local/mathgpt/` and run:

```bash
php admin/cli/upgrade.php --non-interactive
```

## Configuration

After installation, go to **Site Administration → Plugins → Local plugins → MathGPT API** and enter the **LTI Tool ID** — the numeric ID of the LTI 1.3 external tool that MathGPT activities should use. You can find this ID in **Site Administration → Plugins → Activity modules → External tool → Manage tools**.

## Authentication

Tokens are issued by the `local_oauth2` plugin. The token owner becomes the active Moodle user for the request and must have the `local/mathgpt:useapi` capability (granted to the Manager and Editing Teacher roles by default).

The token is passed in the JSON request body (not an `Authorization` header) because Apache strips that header before PHP sees it in many default configurations.

## API Reference

Send a `POST` request to `/local/mathgpt/api.php` with a JSON body. Include `token` in every request:

```json
{ "token": "<access_token>", "function": "<function_name>", "params": { ... } }
```

Successful response:
```json
{ "success": true, "data": ... }
```

Error response:
```json
{ "success": false, "error": "description" }
```

### Functions

---

#### `get_courses`

Returns all courses except the site home.

_No params._

**Returns:** array of `{ id: int, fullname: string, shortname: string, visible: 0|1, startdate: int, enddate: int, timecreated: int, summary: string }`

---

#### `get_course`

Returns a single course by ID. Returns `null` if the course does not exist or the token owner is not enrolled in it.

| Param | Type | Required | Description |
|---|---|---|---|
| `courseid` | int | yes | Moodle course ID |

**Returns:** `{ id: int, fullname: string, shortname: string, visible: 0|1, startdate: int, enddate: int, timecreated: int, summary: string }` or `null`

---

#### `get_course_contents`

Returns all sections and their modules for a course.

| Param | Type | Required | Description |
|---|---|---|---|
| `courseid` | int | yes | Moodle course ID |

**Returns:** array of `{ id: int, name: string, component: string, modules: [{ id: int, modname: string, name: string, visible: 0|1, custom_params?: object }] }`

`custom_params` is only present on modules where `modname === "lti"` and custom parameters are set.

---

#### `create_lti_activity`

Creates an LTI 1.3 activity inside a course section.

| Param | Type | Required | Description |
|---|---|---|---|
| `courseid` | int | yes | Target course ID |
| `sectionnum` | int | yes | Section number within the course (0 = top/general section) |
| `name` | string | yes | Display name shown in the course |
| `custom_params` | object | no | Arbitrary key/value pairs forwarded to the LTI tool as custom parameters (e.g. `{"module_item_id": "abc", "educator_uid": "user@example.com"}`) |

**Returns:** `{ cmid: int, coursemodule_url: string }`

```json
{
  "function": "create_lti_activity",
  "params": {
    "courseid": 5,
    "sectionnum": 1,
    "name": "Week 1 Assignment",
    "custom_params": { "module_item_id": "abc123", "educator_uid": "teacher@example.com" }
  }
}
```

---

#### `update_lti_activity`

Updates an existing LTI activity. Only supplied fields are changed.

| Param | Type | Required | Description |
|---|---|---|---|
| `cmid` | int | yes | Course module ID of the activity |
| `name` | string | no | New display name |
| `visible` | 0\|1 | no | Show or hide the activity |
| `custom_params` | object | no | Fully replaces all existing LTI custom parameters. Omit to leave them unchanged. |

**Returns:** `{ cmid: int }`

---

#### `delete_lti_activity`

Permanently removes an LTI activity.

| Param | Type | Required | Description |
|---|---|---|---|
| `cmid` | int | yes | Course module ID of the activity |

**Returns:** `{ success: true }`

---

#### `create_section`

Adds a new section to a course.

| Param | Type | Required | Description |
|---|---|---|---|
| `courseid` | int | yes | Target course ID |
| `name` | string | no | Section name (if omitted Moodle uses its default naming, e.g. "Topic N") |
| `position` | int | no | Insert position (0 = after the last section, default) |

**Returns:** `{ id: int, section: int, name: string }`

---

#### `update_section`

Updates metadata on an existing section.

| Param | Type | Required | Description |
|---|---|---|---|
| `sectionid` | int | yes | Section record ID (not the section number) |
| `name` | string | no | New section name |
| `visible` | 0\|1 | no | Show or hide the section |
| `summary` | string | no | Section summary HTML |

At least one of `name`, `visible`, or `summary` must be provided.

**Returns:** `{ id: int, section: int, name: string, visible: 0|1 }`

---

#### `delete_section`

Removes a section. Fails if the section contains modules unless `force` is set.

| Param | Type | Required | Description |
|---|---|---|---|
| `sectionid` | int | yes | Section record ID |
| `force` | bool | no | Pass `true` to delete even if the section contains activities (default `false`) |

**Returns:** `{ success: true }`

---

### Locked quizzes (1.3.0; 1.3.1)

A **locked quiz** is a Moodle quiz that opens a MathGPT exam, for exams taken in LockDown Browser. It is a pair of
course modules that share a random 16-hex-char `key`: the quiz (idnumber `mathgpt_lockquiz_<key>`, worth 0, unlimited
attempts, review pages that never show the question, one True/False question "MathGPT exam" with mark 0) and a **stealth** LTI activity of the MathGPT tool
(idnumber `mathgpt_lock_<key>`, available but not shown on the course page). The lock activity is shown and hidden
with its quiz (`visible` on create and update): Moodle's External tools index lists every stealth activity to students,
so a hidden quiz's (a draft exam's) lock activity is hidden too. The question links to
`/local/mathgpt/lock.php?key=<key>`. Course Import copies both modules with their idnumbers, so a copied course keeps
working pairs.

**Site admin steps:** the plugin's LTI tool id setting, and **Allow stealth activities** (`allowstealth`) on.
Without them `create_locked_quiz` answers HTTP 409 with `code` `no_tool` or `stealth_off`.

| Function | Params | Returns |
|---|---|---|
| `get_plugin_info` | — | `{component, version, release, functions, allowstealth, ltitoolid}` |
| `create_locked_quiz` | `courseid`, `sectionnum`, `name`, `question_html` (holds `{lock_url}`; cleaned by Moodle's HTML cleaning once the link is in), `lock_params` (custom params of the lock activity), `visible`, `timeclose` (0 = none) | `{quiz_cmid, quizid, questionid, lock_cmid, key, quiz_url}`; on a failure it deletes what it made. A pair whose lock activity already holds the same `mathgpt_lock` is returned again (`adopted: true`), so a retried call makes no second quiz |
| `update_locked_quiz` | `cmid` (quiz), optional `name`, `visible`, `timeclose`, `question_html`, `lock_params` | `{quiz_cmid, lock_cmid, key}` |
| `delete_locked_quiz` | `cmid` (quiz), optional `lock_cmid` | `{success, deleted}` (quiz and lock activity; idnumbers cleared first, so a recycle-bin restore is no working pair). A quiz already gone: 404, after its left-over `lock_cmid` is removed |
| `get_locked_quizzes` | `courseid` | `[{quiz_cmid, quizid, name, visible, timeclose, key, lock_cmid, lock_params, question_html, quiz_url}]` |
| `check_lock_entry` | `lock_cmid`, `userid` | `{allowed, reason: ok\|no_pass\|no_attempt}`: the user passed `lock.php` in the last 60 seconds and has an attempt in progress on the quiz of that course; a yes uses the pass up |

Each needs `moodle/course:manageactivities` in the course. A gone quiz answers HTTP 404. `get_course_contents` leaves
out lock activities and marks a locked quiz module with `locked_quiz: true`. An unknown function answers HTTP 400 with
`code: unknown_function`.

**`lock.php?key=`** (student, signed in to Moodle): finds the pair with that key where the user has an attempt in
progress on the quiz, makes the lock activity follow the quiz's visibility (a teacher may have shown or hidden the
quiz in Moodle itself; shown only when the quiz is shown and the user can see it), records a pass (application cache,
no table) and opens `/mod/lti/launch.php` of the lock activity.
With no attempt in progress it shows "Start this quiz first, then use its link."

## Security notes

This plugin is a stateless REST API. Two Moodle security mechanisms that apply to HTML form submissions are intentionally absent:

**`require_login()`** — This function validates a session cookie. This endpoint has no session (`NO_MOODLE_COOKIES` is defined). The Bearer token in the request body serves the same purpose: it identifies and authenticates the caller. This is the same pattern used by Moodle's own web service layer (`webservice/lib.php`).

**`sesskey`** — This is a session-bound CSRF token. CSRF is not a threat for token-authenticated REST APIs: a cross-origin request cannot include the Bearer token because it is not stored in a cookie that the browser attaches automatically. Requiring sesskey would also break all legitimate API clients, since no session exists to generate one from.

## Running Tests

```bash
cd {moodle_root}
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --filter local_mathgpt
```

## Reporting Bugs

Use the [GitHub issue tracker](https://github.com/tutoruniverse/moodle-local_mathgpt/issues) to report bugs or request features.

## License

GNU General Public License v3 or later — see [LICENSE](LICENSE) or <https://www.gnu.org/licenses/gpl-3.0.html>.
