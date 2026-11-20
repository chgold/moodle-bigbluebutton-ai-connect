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
 * Language strings for local_aiconnectbbb (Hebrew). Missing strings fall back to English.
 *
 * @package    local_aiconnectbbb
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['confirm_deletemeeting'] = 'למחוק את חדר ה-BigBlueButton "{$a->name}"';
$string['confirm_deletemeeting_detail'] = 'החדר יוסר מהקורס עם {$a->logs} רשומות היומן שלו. {$a->recordings} ההקלטות שלו לא יופיעו בו יותר.';
$string['confirm_deleterecording'] = 'למחוק את ההקלטה "{$a->name}" של "{$a->room}"';
$string['confirm_deleterecording_detail'] = 'ההקלטה תימחק בשרת ה-BigBlueButton ואי אפשר יהיה לשחזר אותה.';
$string['confirm_endmeeting'] = 'לסיים לכולם את המפגש החי ב-"{$a}"';
$string['confirm_endmeeting_detail'] = 'כל מי שנמצא במפגש ינותק מיד.';
$string['confirm_removeparticipant'] = 'להסיר את "{$a->who}" מהמשתתפים של "{$a->room}"';
$string['confirm_removeparticipant_detail'] = '{$a->who} לא יקבל יותר תפקיד ב-"{$a->room}".';
$string['pluginname'] = 'AI Connect BigBlueButton (Pro)';
