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
 * BigBlueButton Pro tool-set. Extends the core module_base contract and is
 * registered into the core registry by local_aiconnect\module\pro_loader only
 * when the site edition grants Pro. Capability-gated on mod_bigbluebuttonbn.
 *
 * @package    local_aiconnectbbb
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnectbbb\module;

use local_aiconnect\module\module_base;

defined('MOODLE_INTERNAL') || die();

class pro_module extends module_base {

    /** @var string Tool namespace prefix. */
    protected string $module_name = 'bigbluebutton_pro';

    protected function register_tools(): void {
        $cap = 'mod_bigbluebuttonbn';

        $this->register_tool('createMeeting', [
            'description'         => 'Create a new BigBlueButton meeting activity in a course',
            'input_schema'        => ['type' => 'object', 'required' => ['courseid', 'name'],
                'properties' => [
                    'courseid' => ['type' => 'integer', 'description' => 'Course ID'],
                    'name'     => ['type' => 'string', 'description' => 'Meeting activity name'],
                    'welcome'  => ['type' => 'string', 'description' => 'Welcome message'],
                    'record'   => ['type' => 'boolean', 'description' => 'Enable recording'],
                    'section'  => ['type' => 'integer', 'description' => 'Course section (default 0)'],
                ]],
            'required_scope'      => 'write',
            'requires_capability' => $cap,
        ]);

        $this->register_tool('updateMeeting', [
            'description'         => 'Update a BigBlueButton meeting activity configuration',
            'input_schema'        => ['type' => 'object', 'required' => ['bigbluebuttonbnid'],
                'properties' => [
                    'bigbluebuttonbnid' => ['type' => 'integer'],
                    'name'              => ['type' => 'string'],
                    'welcome'           => ['type' => 'string'],
                    'record'            => ['type' => 'boolean'],
                    'openingtime'       => ['type' => 'integer'],
                    'closingtime'       => ['type' => 'integer'],
                ]],
            'required_scope'      => 'write',
            'requires_capability' => $cap,
        ]);

        $this->register_tool('startMeeting', [
            'description'         => 'Create/start the live meeting on the BigBlueButton server (requires a configured server)',
            'input_schema'        => ['type' => 'object', 'required' => ['bigbluebuttonbnid'],
                'properties' => ['bigbluebuttonbnid' => ['type' => 'integer'], 'groupid' => ['type' => 'integer']]],
            'required_scope'      => 'write',
            'requires_capability' => $cap,
        ]);

        $this->register_tool('endMeeting', [
            'description'         => 'End the live BigBlueButton meeting (requires a configured server)',
            'input_schema'        => ['type' => 'object', 'required' => ['bigbluebuttonbnid'],
                'properties' => ['bigbluebuttonbnid' => ['type' => 'integer'], 'groupid' => ['type' => 'integer']]],
            'required_scope'      => 'write',
            'requires_capability' => $cap,
        ]);

        $this->register_tool('addParticipant', [
            'description'         => 'Add a participant rule (user/role/all) to a BigBlueButton meeting',
            'input_schema'        => ['type' => 'object', 'required' => ['bigbluebuttonbnid', 'selectiontype', 'role'],
                'properties' => [
                    'bigbluebuttonbnid' => ['type' => 'integer'],
                    'selectiontype'     => ['type' => 'string', 'description' => 'all | role | user'],
                    'selectionid'       => ['type' => 'string', 'description' => 'role shortname or user id (empty for all)'],
                    'role'              => ['type' => 'string', 'description' => 'moderator | viewer'],
                ]],
            'required_scope'      => 'write',
            'requires_capability' => $cap,
        ]);

        $this->register_tool('removeParticipant', [
            'description'         => 'Remove a participant rule from a BigBlueButton meeting',
            'input_schema'        => ['type' => 'object', 'required' => ['bigbluebuttonbnid', 'selectiontype', 'selectionid'],
                'properties' => [
                    'bigbluebuttonbnid' => ['type' => 'integer'],
                    'selectiontype'     => ['type' => 'string'],
                    'selectionid'       => ['type' => 'string'],
                ]],
            'required_scope'      => 'write',
            'requires_capability' => $cap,
        ]);
    }

    /**
     * Load a BBB instance + verify write access to its course.
     *
     * @param int $bbbid bigbluebuttonbn instance id.
     * @param int $userid Acting user.
     * @return \mod_bigbluebuttonbn\instance
     */
    private function writable_instance(int $bbbid, int $userid): \mod_bigbluebuttonbn\instance {
        $instance = \mod_bigbluebuttonbn\instance::get_from_instanceid($bbbid);
        if (!$instance) {
            throw new \moodle_exception('invalidinstance', 'mod_bigbluebuttonbn');
        }
        $ctx = \context_module::instance($instance->get_cm_id());
        require_capability('mod/bigbluebuttonbn:addinstance', \context_course::instance($instance->get_course_id()), $userid);
        return $instance;
    }

    protected function execute_createMeeting(array $params, array $context = []): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $courseid = $this->clean_required($params, 'courseid', PARAM_INT);
        $name = $this->clean_required($params, 'name', PARAM_TEXT);
        $welcome = (string) $this->clean_optional($params, 'welcome', PARAM_TEXT, '');
        $record = (int) (bool) $this->clean_optional($params, 'record', PARAM_BOOL, false);
        $section = (int) $this->clean_optional($params, 'section', PARAM_INT, 0);
        $userid = (int) ($context['userid'] ?? 0);

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        require_capability('mod/bigbluebuttonbn:addinstance', \context_course::instance($courseid), $userid);
        $module = $DB->get_record('modules', ['name' => 'bigbluebuttonbn'], '*', MUST_EXIST);

        $transaction = $DB->start_delegated_transaction();
        try {
            $now = time();
            $bbbrow = (object) [
                'course'              => $courseid,
                'name'                => $name,
                'intro'               => '',
                'introformat'         => FORMAT_HTML,
                'type'                => 0,
                'meetingid'           => \substr(\sha1(\uniqid('', true)), 0, 24),
                'moderatorpass'       => \substr(\sha1(\uniqid('mod', true)), 0, 12),
                'viewerpass'          => \substr(\sha1(\uniqid('view', true)), 0, 12),
                'wait'                => 0,
                'record'              => $record,
                'recordallfromstart'  => 0,
                'recordhidebutton'    => 0,
                'welcome'             => $welcome,
                'voicebridge'         => 0,
                'openingtime'         => 0,
                'closingtime'         => 0,
                'timecreated'         => $now,
                'timemodified'        => $now,
                'presentation'        => '',
                'participants'        => \json_encode([['selectiontype' => 'all', 'selectionid' => 'all', 'role' => 'viewer']]),
                'userlimit'           => 0,
                'recordings_html'     => 0,
                'recordings_deleted'  => 1,
                'recordings_imported' => 0,
                'recordings_preview'  => 1,
                'guestallowed'        => 0,
                'mustapproveuser'     => 1,
            ];
            $bbbid = $DB->insert_record('bigbluebuttonbn', $bbbrow);

            $cm = (object) [
                'course'              => $courseid,
                'module'              => $module->id,
                'instance'            => $bbbid,
                'section'             => $section,
                'idnumber'            => '',
                'added'               => $now,
                'score'               => 0,
                'indent'              => 0,
                'visible'             => 1,
                'visibleoncoursepage' => 1,
                'visibleold'          => 1,
                'groupmode'           => 0,
                'groupingid'          => 0,
                'completion'          => 0,
                'completionview'      => 0,
                'completionexpected'  => 0,
                'showdescription'     => 0,
                'availability'        => null,
                'deletioninprogress'  => 0,
            ];
            $cmid = $DB->insert_record('course_modules', $cm);
            course_add_cm_to_section($course, $cmid, $section);
            \context_module::instance($cmid);
            rebuild_course_cache($courseid, true);

            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
            throw $e;
        }

        return ['bigbluebuttonbnid' => (int) $bbbid, 'cmid' => (int) $cmid, 'name' => $name, 'courseid' => $courseid];
    }

    protected function execute_updateMeeting(array $params, array $context = []): array {
        global $DB;
        $bbbid = $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $this->writable_instance($bbbid, (int) ($context['userid'] ?? 0));
        $upd = (object) ['id' => $bbbid, 'timemodified' => time()];
        if (array_key_exists('name', $params)) {
            $upd->name = $this->clean_optional($params, 'name', PARAM_TEXT, '');
        }
        if (array_key_exists('welcome', $params)) {
            $upd->welcome = $this->clean_optional($params, 'welcome', PARAM_TEXT, '');
        }
        if (array_key_exists('record', $params)) {
            $upd->record = (int) (bool) $this->clean_optional($params, 'record', PARAM_BOOL, false);
        }
        if (array_key_exists('openingtime', $params)) {
            $upd->openingtime = (int) $this->clean_optional($params, 'openingtime', PARAM_INT, 0);
        }
        if (array_key_exists('closingtime', $params)) {
            $upd->closingtime = (int) $this->clean_optional($params, 'closingtime', PARAM_INT, 0);
        }
        $DB->update_record('bigbluebuttonbn', $upd);
        return ['bigbluebuttonbnid' => $bbbid, 'updated' => true];
    }

    protected function execute_startMeeting(array $params, array $context = []): array {
        $bbbid = $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $groupid = (int) $this->clean_optional($params, 'groupid', PARAM_INT, 0);
        $instance = $this->writable_instance($bbbid, (int) ($context['userid'] ?? 0));
        $instance->set_group_id($groupid);
        try {
            \mod_bigbluebuttonbn\local\proxy\bigbluebutton_proxy::create_meeting($instance);
            return ['bigbluebuttonbnid' => $bbbid, 'started' => true, 'server_available' => true];
        } catch (\Throwable $e) {
            return ['bigbluebuttonbnid' => $bbbid, 'started' => false, 'server_available' => false,
                'note' => 'Starting a meeting needs a configured BigBlueButton server: ' . $e->getMessage()];
        }
    }

    protected function execute_endMeeting(array $params, array $context = []): array {
        $bbbid = $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $groupid = (int) $this->clean_optional($params, 'groupid', PARAM_INT, 0);
        $instance = $this->writable_instance($bbbid, (int) ($context['userid'] ?? 0));
        $instance->set_group_id($groupid);
        try {
            $meeting = new \mod_bigbluebuttonbn\meeting($instance);
            $meeting->end_meeting();
            return ['bigbluebuttonbnid' => $bbbid, 'ended' => true, 'server_available' => true];
        } catch (\Throwable $e) {
            return ['bigbluebuttonbnid' => $bbbid, 'ended' => false, 'server_available' => false,
                'note' => 'Ending a meeting needs a configured BigBlueButton server'];
        }
    }

    protected function execute_addParticipant(array $params, array $context = []): array {
        global $DB;
        $bbbid = $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $selectiontype = $this->clean_required($params, 'selectiontype', PARAM_ALPHA);
        $selectionid = (string) $this->clean_optional($params, 'selectionid', PARAM_TEXT, 'all');
        $role = $this->clean_required($params, 'role', PARAM_ALPHA);
        $this->writable_instance($bbbid, (int) ($context['userid'] ?? 0));
        if (!in_array($role, ['moderator', 'viewer'], true)) {
            throw new \invalid_parameter_exception('role must be moderator or viewer');
        }
        $record = $DB->get_record('bigbluebuttonbn', ['id' => $bbbid], '*', MUST_EXIST);
        $list = \json_decode((string) $record->participants, true);
        if (!is_array($list)) {
            $list = [];
        }
        $list[] = ['selectiontype' => $selectiontype, 'selectionid' => $selectionid, 'role' => $role];
        $DB->set_field('bigbluebuttonbn', 'participants', \json_encode(array_values($list)), ['id' => $bbbid]);
        return ['bigbluebuttonbnid' => $bbbid, 'participants' => $list];
    }

    protected function execute_removeParticipant(array $params, array $context = []): array {
        global $DB;
        $bbbid = $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $selectiontype = $this->clean_required($params, 'selectiontype', PARAM_ALPHA);
        $selectionid = (string) $this->clean_required($params, 'selectionid', PARAM_TEXT);
        $this->writable_instance($bbbid, (int) ($context['userid'] ?? 0));
        $record = $DB->get_record('bigbluebuttonbn', ['id' => $bbbid], '*', MUST_EXIST);
        $list = \json_decode((string) $record->participants, true);
        if (!is_array($list)) {
            $list = [];
        }
        $before = count($list);
        $list = array_values(array_filter($list, static fn($p) =>
            !(($p['selectiontype'] ?? '') === $selectiontype && (string) ($p['selectionid'] ?? '') === $selectionid)));
        $DB->set_field('bigbluebuttonbn', 'participants', \json_encode($list), ['id' => $bbbid]);
        return ['bigbluebuttonbnid' => $bbbid, 'removed' => $before - count($list), 'participants' => $list];
    }
}
