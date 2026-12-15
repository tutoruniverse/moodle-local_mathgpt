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
 * local_mathgpt REST entry point.
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define('NO_MOODLE_COOKIES', true);

require_once(__DIR__ . '/../../config.php');
// Load this copy's own classes (a renamed copy such as local_mathgpt_dev lives in its own folder).
require_once(__DIR__ . '/classes/auth.php');
require_once(__DIR__ . '/classes/api_handler.php');

use local_mathgpt\auth;
use local_mathgpt\api_handler;

header('Content-Type: application/json');

// 1. Parse request body (token lives in the body for portability across server configs)
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body) || !isset($body['function']) || empty($body['token'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => get_string('invalidrequestbody', 'local_mathgpt')]);
    exit;
}

$token    = (string) $body['token'];
$function = (string) $body['function'];
$params   = is_array($body['params'] ?? null) ? $body['params'] : [];

// 2. Validate token and bootstrap Moodle session as service account user
try {
    $userid = auth::validate_bearer_token($token);
} catch (\moodle_exception $e) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => get_string('invalidapitoken', 'local_mathgpt')]);
    exit;
}

$PAGE->set_context(\context_system::instance());
// require_login() and sesskey are intentionally omitted.
// This is a stateless Bearer-token REST endpoint (same pattern as Moodle's own webservice layer):
// - require_login() relies on a session cookie; none exists for token-based requests.
// - sesskey is a session-bound CSRF token; it cannot exist without a session and is unnecessary
//   here because the Bearer token already proves request authenticity.
// set_user() establishes the Moodle user context directly, matching how webservice/lib.php
// authenticates token-based requests.
\core\session\manager::set_user(core_user::get_user($userid, '*', MUST_EXIST));

// 3. Dispatch
try {
    $data = (new api_handler())->dispatch($function, $params);
    echo json_encode(['success' => true, 'data' => $data]);
} catch (\local_mathgpt\admin_step_exception $e) {
    // The site lacks an admin step (e.g. allowstealth off): the caller shows "ask your Moodle admin".
    http_response_code(409);
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->stepcode]);
} catch (\invalid_parameter_exception $e) {
    http_response_code(400);
    $response = ['success' => false, 'error' => $e->getMessage()];
    if (strpos($e->getMessage(), 'Unknown function') !== false) {
        $response['code'] = 'unknown_function';
    }
    echo json_encode($response);
} catch (\dml_missing_record_exception $e) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => get_string('resourcenotfound', 'local_mathgpt')]);
} catch (\required_capability_exception $e) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => get_string('insufficientcapabilities', 'local_mathgpt')]);
} catch (\moodle_exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => get_string('unexpectederror', 'local_mathgpt')]);
}
