# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is `local_mathgpt`, a Moodle local plugin that exposes a REST API for the MathGPT application to programmatically manage Moodle course content (courses, sections, LTI activities).

- **Component name**: `local_mathgpt`
- **Requires**: Moodle 4.3+ (2023100900)
- **Moodle installation**: `{moodle_root}` (read-only reference — do not modify)
- **Plugin lives at**: `{moodle_root}/local/mathgpt/` (symlinked or copied)

## Development Setup

To test changes, the plugin directory must be present at `{moodle_root}/local/mathgpt/`. After adding/changing files, trigger Moodle's upgrade process:

```bash
php {moodle_root}/admin/cli/upgrade.php --non-interactive
```

Run PHPUnit tests (once a `tests/` directory exists):
```bash
cd {moodle_root}
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --filter local_mathgpt
```

## Architecture

### Request Flow

```
POST /local/mathgpt/api.php
  └── auth.php: extract + validate Bearer token (local_oauth2_access_token table)
  └── api_handler.php: dispatch($function, $params) → handler method
  └── lti_manager.php: LTI 1.3 CRUD helpers (used by api_handler)
```

### Authentication

- Token passed as `token` field in the JSON request body (not `Authorization` header — Apache strips that in many default configs)
- Validated against `local_oauth2_access_token` table (Moodle's OAuth2 plugin)
- Token owner becomes the active Moodle session user via `\core\session\manager::set_user()`
- Capability `local/mathgpt:useapi` is enforced at system context — missing capability returns HTTP 403; granted by default to `user`, `manager`, and `editingteacher` archetypes (see `db/access.php`)
- Expired tokens return HTTP 401; missing/malformed body returns HTTP 400

### API Dispatcher (`classes/api_handler.php`)

`dispatch($function, $params)` routes to private methods. Supported functions:

| Function | Description |
|---|---|
| `get_courses` | Lists courses the token owner is enrolled in |
| `get_course` | Returns a single course by ID; returns `null` if not found or not enrolled |
| `get_course_contents` | Returns sections + modules for a course; filters invisible and deletion-in-progress modules; includes `custom_params` for LTI activities |
| `create_lti_activity` | Creates an LTI 1.3 activity in a section |
| `update_lti_activity` | Updates name, visibility, custom params |
| `delete_lti_activity` | Removes an LTI activity |
| `create_section` | Adds a section to a course |
| `update_section` | Updates section name, visibility, or summary |
| `delete_section` | Removes a section |
| `get_plugin_info` | Version, function list, `allowstealth`, `ltitoolid` |
| `create_locked_quiz` / `update_locked_quiz` / `delete_locked_quiz` / `get_locked_quizzes` | Locked quizzes (`classes/quiz_manager.php`; README "Locked quizzes") |
| `check_lock_entry` | Whether a lock LTI launch came through `lock.php` with a quiz attempt in progress |

### Locked quizzes (`classes/quiz_manager.php`, `lock.php`)

A quiz + stealth LTI activity pair keyed by a random key in their cm idnumbers (`mathgpt_lockquiz_<key>`,
`mathgpt_lock_<key>`); see README. A renamed copy (`local_mathgpt_dev`) must build its own paths from the component
name or `__DIR__`, never from a literal `/local/mathgpt/` (the bundle rewrites only `local_mathgpt`).

### LTI Manager (`classes/lti_manager.php`)

Wraps Moodle's `mod_lti` internals. The `ltitoolid` setting (configured in plugin admin) must point to a valid LTI 1.3 external tool. Arbitrary custom parameters can be passed via `custom_params` at create/update time.

### Key Moodle APIs Used

- `course_modinfo` / `get_fast_modinfo()` — course structure traversal
- `create_module()` / `update_module()` / `course_delete_modules()` — module CRUD
- `course_create_section()` / `course_update_section()` / `course_delete_section()` — section management
- `$DB->get_record()` / `$DB->update_record()` — direct DB access for LTI table

## Plugin Configuration

One admin setting: **Site Admin → Plugins → Local Plugins → MathGPT API → LTI Tool ID** (`$CFG->local_mathgpt_ltitoolid`). This must be set before `create_lti_activity` will work.

## No External Dependencies

No `composer.json`, no `package.json`, no build step. All dependencies come from Moodle core.
