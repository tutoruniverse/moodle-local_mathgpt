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
 * Raised when the site is not set up for a MathGPT feature yet (a site admin step is missing).
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mathgpt;

/**
 * A missing site admin step. api.php answers HTTP 409 with the step's code, so the caller can tell
 * "ask the Moodle admin" from a failure that a retry can fix.
 *
 * @package   local_mathgpt
 * @copyright 2026 MathGPT <backend@gotitapp.co>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_step_exception extends \moodle_exception {
    /** @var string Machine-readable code of the missing step, e.g. stealth_off, no_tool. */
    public string $stepcode;

    /**
     * Constructor.
     *
     * @param string $stepcode Machine-readable code; also the lang string key ("adminstep_{code}").
     */
    public function __construct(string $stepcode) {
        $this->stepcode = $stepcode;
        parent::__construct('adminstep_' . $stepcode, 'local_mathgpt');
    }
}
