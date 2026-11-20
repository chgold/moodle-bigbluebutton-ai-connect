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
 * Strings for local_aiconnectbbb.
 *
 * @package    local_aiconnectbbb
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname']       = 'AI Connect BigBlueButton (Pro)';
$string['privacy:metadata'] = 'The AI Connect BigBlueButton plugin does not store any personal data; it exposes tool-calls that operate on existing Moodle BigBlueButton activities.';
$string['license_key']      = 'License key';
$string['license_key_desc'] = 'Your Goldnat AI Connect license key. Purchase or manage at https://goldnat.ai/. Leave empty to disable Pro tools on this site.';

// User confirmation flow (user-confirm-v1).
$string['confirm_deletemeeting'] = 'Delete the BigBlueButton room "{$a->name}"';
$string['confirm_deletemeeting_detail'] = 'The room is removed from the course with its {$a->logs} log entries. Its {$a->recordings} recordings are no longer listed in it.';
$string['confirm_deleterecording'] = 'Delete the recording "{$a->name}" of "{$a->room}"';
$string['confirm_deleterecording_detail'] = 'The recording is deleted on the BigBlueButton server and cannot be restored.';
$string['confirm_endmeeting'] = 'End the live meeting in "{$a}" for everyone';
$string['confirm_endmeeting_detail'] = 'Everyone in the meeting is disconnected right away.';
$string['confirm_removeparticipant'] = 'Remove "{$a->who}" from the participants of "{$a->room}"';
$string['confirm_removeparticipant_detail'] = '{$a->who} no longer gets a role in "{$a->room}".';
