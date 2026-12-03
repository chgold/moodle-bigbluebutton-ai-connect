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
 * BigBlueButton Pro tool-set (mod_bigbluebuttonbn).
 *
 * Registered into the core registry by local_aiconnect\module\pro_loader only
 * when its own licence key is valid for this product
 * (test servers: AICONNECT_EDITION=pro + AICONNECT_TEST_SERVER=1). Every tool is capability-gated on
 * mod_bigbluebuttonbn (Capability-Aware Manifest, #803): absent from the
 * manifest and 424 on a direct call when the module is missing or disabled.
 *
 * API layer: rooms go through create_module / update_moduleinfo /
 * duplicate_module / course_delete_module / set_coursemodule_visible, live
 * meetings through mod_bigbluebuttonbn\meeting and the end_meeting external,
 * recordings through the update_recording / get_recordings_to_import
 * externals and mod_bigbluebuttonbn\recording, reports through the module's
 * own logs and custom completion. Permission checks are Moodle's own
 * capabilities for the acting user (the session user is the token's user).
 * Tools that need a BigBlueButton server say so clearly when none is set.
 *
 * @package    local_aiconnectbbb
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnectbbb\module;

use local_aiconnect\local\activity_access;
use local_aiconnect\module\module_base;
use local_aiconnectbbb\local\confirm_text as ConfirmText;
use mod_bigbluebuttonbn\instance;
use mod_bigbluebuttonbn\local\config;
use mod_bigbluebuttonbn\recording;

defined('MOODLE_INTERNAL') || die();

/**
 * BigBlueButton Pro tools.
 */
class pro_module extends module_base {
    /** @var string Tool namespace prefix. */
    protected string $module_name = 'bigbluebutton_pro';

    /** Capability key (Capability-Aware Manifest #803). */
    private const CAP = 'mod_bigbluebuttonbn';

    /** Lock settings (each has a site "{name}_editable" setting). */
    private const LOCKS = ['muteonstart', 'disablecam', 'disablemic', 'disableprivatechat', 'disablepublicchat',
        'disablenote', 'hideuserlist'];

    /** @var array<int,string> Tools that need the user's confirmation (user-confirm-v1). */
    public const GATED_TOOLS = ['deleteMeeting', 'deleteRecording', 'endMeeting', 'removeParticipant'];

    /** Engagement completion rules. */
    private const ENGAGEMENT = ['chats', 'talks', 'raisehand', 'pollvotes', 'emojis'];

    /** Instance types. */
    private const TYPES = ['all' => instance::TYPE_ALL, 'room' => instance::TYPE_ROOM_ONLY, 'recordings' => instance::TYPE_RECORDING_ONLY];

    /**
     * Register one tool with the common capability key.
     *
     * @param string $name Short name.
     * @param string $description Description for the agent.
     * @param array $required Required parameter names.
     * @param array $props JSON-schema properties.
     * @param string $scope read | write | admin.
     */
    private function tool(string $name, string $description, array $required, array $props, string $scope): void {
        $schema = ['type' => 'object', 'properties' => $props ?: new \stdClass()];
        if ($required) {
            $schema['required'] = $required;
        }
        $config = [
            'description'         => $description,
            'input_schema'        => $schema,
            'required_scope'      => $scope,
            'requires_capability' => self::CAP,
        ];
        if (in_array($name, self::GATED_TOOLS, true)) {
            // User confirmation (user-confirm-v1, core 2.2.7): the core gate asks the
            // token's owner on the AI actions page; preview_{tool} builds their sentence.
            $config['confirmation'] = ['required' => true, 'risk' => 'destructive', 'preview' => 'preview_' . $name];
        }
        $this->register_tool($name, $config);
    }

    /**
     * Fail closed on a core without the user confirmation flow (< 2.2.7): a gated tool
     * never runs there, and the agent's own confirm flag is never trusted.
     *
     * @param string $toolname Short name.
     * @param array  $params   Arguments.
     * @param array  $context  Context.
     * @return array
     */
    public function execute_tool(string $toolname, array $params, array $context = []): array {
        if (in_array($toolname, self::GATED_TOOLS, true) && !defined(module_base::class . '::CONFIRMATION_FLOW')) {
            return ['error' => 'core_update_required', 'statusCode' => 501,
                'message' => 'This action needs AI Connect for Moodle 2.2.7 or later (user confirmation). Nothing was done.'];
        }
        return parent::execute_tool($toolname, $params, $context);
    }

    protected function register_tools(): void {
        $id = ['type' => 'integer', 'description' => 'BigBlueButton activity id (bigbluebuttonbn.id)'];
        $rec = ['type' => 'integer', 'description' => 'Moodle recording id (bigbluebuttonbn_recordings.id)'];
        $needsserver = ' Needs a configured BigBlueButton server.';

        // Rooms.
        $this->tool(
            'createMeeting',
            'Create a BigBlueButton room in a course through Moodle\'s create_module (events, calendar, '
            . 'completion). Default participants follow the site setting: the creator is moderator, everyone else viewer.',
            ['courseid', 'name'],
            [
            'courseid' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'intro' => ['type' => 'string'],
            'welcome' => ['type' => 'string'], 'section' => ['type' => 'integer'],
            'type' => ['type' => 'string', 'description' => 'all (room + recordings, default) | room | recordings'],
            'record' => ['type' => 'boolean'], 'wait' => ['type' => 'boolean', 'description' => 'Wait for a moderator before joining'],
            'openingtime' => ['type' => 'integer', 'description' => 'Unix time (0 = none)'],
            'closingtime' => ['type' => 'integer', 'description' => 'Unix time (0 = none)'],
            'userlimit' => ['type' => 'integer'], 'visible' => ['type' => 'boolean'],
            ],
            'write'
        );
        $this->tool('updateMeeting', 'Update a BigBlueButton room: name, description, welcome message, recording, wait for moderator, '
            . 'opening / closing time, user limit (update_moduleinfo).', ['bigbluebuttonbnid'], [
            'bigbluebuttonbnid' => $id, 'name' => ['type' => 'string'], 'intro' => ['type' => 'string'],
            'welcome' => ['type' => 'string'], 'record' => ['type' => 'boolean'], 'wait' => ['type' => 'boolean'],
            'openingtime' => ['type' => 'integer'], 'closingtime' => ['type' => 'integer'], 'userlimit' => ['type' => 'integer'],
        ], 'write');
        $this->tool('createMeetingCopy', 'Duplicate a BigBlueButton room (e.g. for a weekly session), optionally into another section '
            . 'and with a new name / opening / closing time.', ['bigbluebuttonbnid'], [
            'bigbluebuttonbnid' => $id, 'section' => ['type' => 'integer'], 'name' => ['type' => 'string'],
            'openingtime' => ['type' => 'integer'], 'closingtime' => ['type' => 'integer'],
        ], 'write');
        $this->tool(
            'deleteMeeting',
            'Delete a BigBlueButton room with its logs. The signed-in user must confirm it on the site first.',
            ['bigbluebuttonbnid'],
            ['bigbluebuttonbnid' => $id],
            'write'
        );
        $this->tool('setMeetingVisibility', 'Show or hide a BigBlueButton room for students.', ['bigbluebuttonbnid', 'visible'], [
            'bigbluebuttonbnid' => $id, 'visible' => ['type' => 'boolean'],
        ], 'write');
        $this->tool(
            'setMeetingLockSettings',
            'Lock settings applied when the meeting starts: mute on start, disable webcams / microphones / '
            . 'private chat / public chat / shared notes, hide the user list. Only settings the site allows teachers to edit.',
            ['bigbluebuttonbnid'],
            ['bigbluebuttonbnid' => $id] + array_fill_keys(self::LOCKS, ['type' => 'boolean']),
            'write'
        );
        $this->tool('setMeetingCompletionRules', 'Activity completion by attendance (minutes) and engagement (chats, talks, raise hand, '
            . 'poll votes, emojis). 0 removes a rule.', ['bigbluebuttonbnid'], ['bigbluebuttonbnid' => $id,
            'attendance' => ['type' => 'integer', 'description' => 'Minutes in the meeting']]
            + array_fill_keys(self::ENGAGEMENT, ['type' => 'integer']), 'write');
        $this->tool('setGuestAccess', 'Allow or refuse external guests (link + password) and whether a moderator must approve them. '
            . 'Only when guest access is enabled on the site.', ['bigbluebuttonbnid', 'guestallowed'], [
            'bigbluebuttonbnid' => $id, 'guestallowed' => ['type' => 'boolean'], 'mustapproveuser' => ['type' => 'boolean'],
        ], 'write');
        $this->tool(
            'getGuestAccessLink',
            'Return the guest link and password of a room that allows guests (for its managers only).',
            ['bigbluebuttonbnid'],
            ['bigbluebuttonbnid' => $id],
            'read'
        );
        $this->tool(
            'listParticipantRules',
            'List the participant rules of a room (who is moderator / viewer) with readable names.',
            ['bigbluebuttonbnid'],
            ['bigbluebuttonbnid' => $id],
            'read'
        );
        $this->tool('addParticipant', 'Add a participant rule: everyone (all), a course role (role shortname or id) or a user (id), '
            . 'as moderator or viewer.', ['bigbluebuttonbnid', 'selectiontype', 'role'], [
            'bigbluebuttonbnid' => $id, 'selectiontype' => ['type' => 'string', 'description' => 'all | role | user'],
            'selectionid' => ['type' => 'string', 'description' => 'role shortname / role id / user id (empty for all)'],
            'role' => ['type' => 'string', 'description' => 'moderator | viewer'],
        ], 'write');
        $this->tool(
            'removeParticipant',
            'Remove a participant rule from a room. The last moderator rule cannot be removed.',
            ['bigbluebuttonbnid', 'selectiontype', 'selectionid'],
            [
            'bigbluebuttonbnid' => $id, 'selectiontype' => ['type' => 'string'], 'selectionid' => ['type' => 'string'],
            ],
            'write'
        );

        // Live meeting.
        $this->tool(
            'startMeeting',
            'Create the live meeting on the BigBlueButton server so participants can join.' . $needsserver,
            ['bigbluebuttonbnid'],
            ['bigbluebuttonbnid' => $id, 'groupid' => ['type' => 'integer']],
            'write'
        );
        $this->tool('endMeeting', 'End the live meeting for everyone.' . $needsserver, ['bigbluebuttonbnid'], [
            'bigbluebuttonbnid' => $id, 'groupid' => ['type' => 'integer'],
        ], 'write');

        // Recordings.
        $actions = [
            'publish' => 'Publish a recording (students can watch it).',
            'unpublish' => 'Unpublish a recording (hide it from students).',
            'protect' => 'Protect a recording (only users of this Moodle can watch it).',
            'unprotect' => 'Remove the protection of a recording.',
        ];
        foreach ($actions as $action => $desc) {
            $this->tool(
                $action . 'Recording',
                $desc . $needsserver,
                ['bigbluebuttonbnid', 'recordingid'],
                ['bigbluebuttonbnid' => $id, 'recordingid' => $rec],
                'write'
            );
        }
        $this->tool(
            'deleteRecording',
            'Delete a recording on the server. The signed-in user must confirm it on the site first.' . $needsserver,
            ['bigbluebuttonbnid', 'recordingid'],
            ['bigbluebuttonbnid' => $id, 'recordingid' => $rec],
            'write'
        );
        $this->tool(
            'updateRecordingMetadata',
            'Rename a recording or change its description.' . $needsserver,
            ['bigbluebuttonbnid', 'recordingid'],
            ['bigbluebuttonbnid' => $id, 'recordingid' => $rec,
            'name' => ['type' => 'string'],
            'description' => ['type' => 'string']],
            'write'
        );
        $this->tool('listImportableRecordings', 'List recordings of other rooms (optionally of one course or room) that can be imported '
            . 'into this room.' . $needsserver, ['bigbluebuttonbnid'], ['bigbluebuttonbnid' => $id,
            'sourcecourseid' => ['type' => 'integer'], 'sourcebigbluebuttonbnid' => ['type' => 'integer']], 'read');
        $this->tool(
            'importRecording',
            'Import a recording of another room into this room.' . $needsserver,
            ['bigbluebuttonbnid', 'recordingid'],
            ['bigbluebuttonbnid' => $id, 'recordingid' => $rec],
            'write'
        );

        // Reports.
        $this->tool('getEngagementReport', 'Attendance and engagement per participant from the room logs: joins, minutes, chats, talks, '
            . 'raise hand, poll votes, emojis — plus enrolled users who never joined.', ['bigbluebuttonbnid'], [
            'bigbluebuttonbnid' => $id, 'groupid' => ['type' => 'integer'],
        ], 'read');
        $this->tool('getCompletionStatusByUser', 'Completion state of a room for one user (own state, or anyone with report/progress:view), '
            . 'rule by rule.', ['bigbluebuttonbnid'], ['bigbluebuttonbnid' => $id, 'userid' => ['type' => 'integer']], 'read');

        // Admin.
        $this->tool('getServerStatus', 'Site admin: is a BigBlueButton server configured and reachable, which features are on '
            . '(recordings, guest access, lock-setting editing), how many rooms exist. Never returns the shared secret.', [], [], 'read');
        $this->tool(
            'syncPendingRecordings',
            'Site admin: fetch the status of recordings still processing on the server.' . $needsserver,
            [],
            [],
            'admin'
        );
    }

    // ------------------------------------------------------------------
    // Helpers.
    // ------------------------------------------------------------------

    /**
     * Load a BBB instance.
     *
     * @param int $bbbid bigbluebuttonbn id.
     * @return instance
     */
    private static function load_instance(int $bbbid): instance {
        global $USER;
        // SEC-25: the room page runs require_login($course, false, $cm) first — the acting user must be
        // able to enter the course (active enrolment / course:view, hidden course) and see the activity.
        // Same "not found" answer for a room the user cannot see as for a missing one.
        activity_access::require_instance('bigbluebuttonbn', $bbbid, (int) $USER->id, 'BigBlueButton activity');
        $instance = instance::get_from_instanceid($bbbid);
        if (!$instance) {
            throw new \moodle_exception('invalidinstance', 'mod_bigbluebuttonbn');
        }
        return $instance;
    }

    /**
     * Load an instance the acting user may manage (moodle/course:manageactivities, as the edit form).
     *
     * @param int $bbbid bigbluebuttonbn id.
     * @return instance
     */
    private static function managed_instance(int $bbbid): instance {
        $instance = self::load_instance($bbbid);
        require_capability('moodle/course:manageactivities', $instance->get_context());
        return $instance;
    }

    /**
     * Update a room through update_moduleinfo with the full current form data.
     *
     * @param instance $instance Room.
     * @param callable $apply function(\stdClass $data): void.
     */
    private static function update_room(instance $instance, callable $apply): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/modlib.php');
        $course = get_course($instance->get_course_id());
        $cmrecord = get_coursemodule_from_id('bigbluebuttonbn', $instance->get_cm_id(), 0, false, MUST_EXIST);
        [$cmrecord, $context, , $data] = get_moduleinfo_data($cmrecord, $course);
        // The form sends the presentation as a draft area; keep an existing file.
        if (!empty($data->presentation)) {
            $draftid = 0;
            file_prepare_draft_area($draftid, $context->id, 'mod_bigbluebuttonbn', 'presentation', 0);
            $data->presentation = $draftid;
        }
        $apply($data);
        update_moduleinfo($cmrecord, $data, $course, null);
    }

    /**
     * Is a BBB server configured on this site?
     *
     * @return bool
     */
    private static function server_configured(): bool {
        return trim(config::get('server_url')) !== '';
    }

    /**
     * Error for a tool that needs a server when none is configured.
     *
     * @return array
     */
    private function no_server(): array {
        return $this->error(
            'server_not_configured',
            'No BigBlueButton server is configured on this site (Site administration > Plugins > BigBlueButton > Server).'
        );
    }

    /**
     * Fresh room summary.
     *
     * @param int $bbbid bigbluebuttonbn id.
     * @return array
     */
    private static function room_export(int $bbbid): array {
        global $DB;
        $r = $DB->get_record('bigbluebuttonbn', ['id' => $bbbid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('bigbluebuttonbn', $bbbid, 0, false, MUST_EXIST);
        $section = (int) $DB->get_field('course_sections', 'section', ['id' => $cm->section]);
        return ['bigbluebuttonbnid' => (int) $r->id, 'cmid' => (int) $cm->id, 'courseid' => (int) $r->course, 'name' => $r->name,
            'section' => $section, 'type' => array_search((int) $r->type, self::TYPES, true) ?: (int) $r->type,
            'visible' => (bool) $cm->visible, 'record' => (bool) $r->record, 'wait' => (bool) $r->wait,
            'openingtime' => (int) $r->openingtime, 'closingtime' => (int) $r->closingtime, 'userlimit' => (int) $r->userlimit,
            'guestallowed' => (bool) $r->guestallowed, 'mustapproveuser' => (bool) $r->mustapproveuser];
    }

    /**
     * Readable participant rules.
     *
     * @param array $list Rules.
     * @param \context $ctx Context for role names.
     * @return array
     */
    private static function rules_export(array $list, \context $ctx): array {
        $all = get_all_roles($ctx);
        $names = role_fix_names($all, $ctx, ROLENAME_ALIAS, true);
        $out = [];
        foreach ($list as $p) {
            $type = (string) ($p['selectiontype'] ?? '');
            $sel = (string) ($p['selectionid'] ?? '');
            $label = 'everyone';
            if ($type === 'role') {
                $label = $sel;
                foreach ($all as $r) {
                    if ((string) $r->id === $sel || $r->shortname === $sel) {
                        $label = $names[$r->id] ?? $r->shortname;
                    }
                }
            } else if ($type === 'user') {
                $u = \core_user::get_user((int) $sel);
                $label = $u ? fullname($u) : "user {$sel}";
            } else if ($type === 'owner') {
                $label = 'activity owner';
            }
            $out[] = ['selectiontype' => $type, 'selectionid' => $sel, 'role' => $p['role'] ?? 'viewer', 'label' => $label];
        }
        return $out;
    }

    /**
     * Current participant rules as stored.
     *
     * @param int $bbbid bigbluebuttonbn id.
     * @return array
     */
    private static function stored_rules(int $bbbid): array {
        global $DB;
        $list = json_decode((string) $DB->get_field('bigbluebuttonbn', 'participants', ['id' => $bbbid]), true);
        return is_array($list) ? $list : [];
    }

    /**
     * Store a participant list through update_moduleinfo.
     *
     * @param instance $instance Room.
     * @param array $list Rules.
     */
    private static function save_rules(instance $instance, array $list): void {
        self::update_room($instance, function (\stdClass $data) use ($list) {
            $data->participants = json_encode(array_values($list));
        });
    }

    /**
     * Preview response for a destructive tool called without confirm=true.
     *
     * @param string $action What would happen.
     * @param array $details Facts about the target.
     * @return array
     */
    private static function preview(string $action, array $details): array {
        return ['executed' => false, 'confirmation_required' => true,
            'preview' => $action, 'details' => $details,
            'message' => 'Nothing was changed.'];
    }

    /**
     * Run a recording action through the update_recording external (its own capability checks).
     *
     * @param array $params Tool params.
     * @param string $action delete|protect|unprotect|publish|unpublish|import.
     * @return array
     */
    private function recording_action(array $params, string $action): array {
        if (!self::server_configured()) {
            return $this->no_server();
        }
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $recid = (int) $this->clean_required($params, 'recordingid', PARAM_INT);
        self::load_instance($bbbid);
        \mod_bigbluebuttonbn\external\update_recording::execute($bbbid, $recid, $action, null);
        $out = ['bigbluebuttonbnid' => $bbbid, 'recordingid' => $recid, 'action' => $action, 'done' => true];
        if ($action !== 'delete') {
            $r = new recording($recid);
            $out += ['published' => (bool) $r->get('published'), 'protected' => (bool) $r->get('protected')];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Rooms.
    // ------------------------------------------------------------------

    protected function execute_createMeeting(array $params, array $context = []): array {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        $courseid = (int) $this->clean_required($params, 'courseid', PARAM_INT);
        $name = trim((string) $this->clean_required($params, 'name', PARAM_TEXT));
        if ($name === '') {
            return $this->error('invalid_name', 'name must not be empty');
        }
        $typename = strtolower((string) $this->clean_optional($params, 'type', PARAM_ALPHA, 'all'));
        if (!isset(self::TYPES[$typename])) {
            return $this->error('invalid_type', 'type must be all, room or recordings');
        }
        // SEC-25: course/modedit.php runs require_login($course) before the add-activity capability.
        activity_access::require_course($courseid, (int) $USER->id);
        $coursectx = \context_course::instance($courseid);
        require_capability('mod/bigbluebuttonbn:addinstance', $coursectx);
        $type = self::TYPES[$typename];
        if ($type !== instance::TYPE_RECORDING_ONLY) {
            require_capability('mod/bigbluebuttonbn:addinstancewithmeeting', $coursectx);
        }
        if ($type !== instance::TYPE_ROOM_ONLY) {
            require_capability('mod/bigbluebuttonbn:addinstancewithrecording', $coursectx);
        }
        $mi = (object) [
            'modulename' => 'bigbluebuttonbn', 'course' => $courseid, 'instance' => 0, 'coursemodule' => 0,
            'section' => (int) $this->clean_optional($params, 'section', PARAM_INT, 0),
            'visible' => (int) (bool) $this->clean_optional($params, 'visible', PARAM_BOOL, true),
            'name' => $name, 'type' => $type,
            'introeditor' => ['text' => (string) $this->clean_optional($params, 'intro', PARAM_CLEANHTML, ''),
                'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()],
            'welcome' => (string) $this->clean_optional($params, 'welcome', PARAM_TEXT, ''),
            'record' => (int) (bool) $this->clean_optional($params, 'record', PARAM_BOOL, (bool) config::get('recording_default')),
            'wait' => (int) (bool) $this->clean_optional($params, 'wait', PARAM_BOOL, (bool) config::get('waitformoderator_default')),
            'openingtime' => (int) $this->clean_optional($params, 'openingtime', PARAM_INT, 0),
            'closingtime' => (int) $this->clean_optional($params, 'closingtime', PARAM_INT, 0),
            'userlimit' => (int) $this->clean_optional($params, 'userlimit', PARAM_INT, 0),
            'voicebridge' => 0, 'presentation' => '', 'guestallowed' => 0, 'mustapproveuser' => 1,
            // Moodle's default participant list for a new room (creator = moderator per site setting).
            'participants' => json_encode(\mod_bigbluebuttonbn\local\helpers\roles::get_participant_list(null, $coursectx)),
            'cmidnumber' => '',
        ];
        if ($mi->closingtime && $mi->openingtime && $mi->closingtime < $mi->openingtime) {
            return $this->error('invalid_times', 'closingtime is before openingtime');
        }
        $created = create_module($mi);
        $out = self::room_export((int) $created->instance);
        $out['participants'] = self::rules_export(self::stored_rules((int) $created->instance), $coursectx);
        $out['server_configured'] = self::server_configured();
        return $out;
    }

    protected function execute_updateMeeting(array $params, array $context = []): array {
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::managed_instance($bbbid);
        $changed = [];
        self::update_room($instance, function (\stdClass $data) use ($params, &$changed) {
            if (array_key_exists('name', $params)) {
                $name = trim((string) clean_param($params['name'], PARAM_TEXT));
                if ($name === '') {
                    throw new \invalid_parameter_exception('name must not be empty');
                }
                $data->name = $name;
                $changed[] = 'name';
            }
            if (array_key_exists('intro', $params)) {
                $data->introeditor['text'] = (string) clean_param($params['intro'], PARAM_CLEANHTML);
                $changed[] = 'intro';
            }
            foreach (
                ['welcome' => PARAM_TEXT, 'record' => PARAM_BOOL, 'wait' => PARAM_BOOL, 'openingtime' => PARAM_INT,
                    'closingtime' => PARAM_INT, 'userlimit' => PARAM_INT] as $k => $type
            ) {
                if (array_key_exists($k, $params)) {
                    $v = clean_param($params[$k], $type);
                    $data->{$k} = ($type === PARAM_BOOL) ? (int) (bool) $v : $v;
                    $changed[] = $k;
                }
            }
            if (!empty($data->closingtime) && !empty($data->openingtime) && $data->closingtime < $data->openingtime) {
                throw new \invalid_parameter_exception('closingtime is before openingtime');
            }
        });
        return ['updated' => $changed] + self::room_export($bbbid);
    }

    protected function execute_createMeetingCopy(array $params, array $context = []): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::managed_instance($bbbid);
        $course = get_course($instance->get_course_id());
        $coursectx = \context_course::instance($course->id);
        require_capability('mod/bigbluebuttonbn:addinstance', $coursectx);
        require_capability('moodle/backup:backuptargetimport', $coursectx);
        require_capability('moodle/restore:restoretargetimport', $coursectx);
        $sectionid = null;
        if (array_key_exists('section', $params)) {
            $num = max(0, (int) clean_param($params['section'], PARAM_INT));
            course_create_sections_if_missing($course, $num);
            $sectionid = (int) $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => $num], MUST_EXIST);
        }
        $cmrecord = get_coursemodule_from_id('bigbluebuttonbn', $instance->get_cm_id(), 0, false, MUST_EXIST);
        $newcm = duplicate_module($course, $cmrecord, $sectionid);
        if (!$newcm) {
            return $this->error('duplicate_failed', 'Moodle could not duplicate this room');
        }
        $changes = array_intersect_key($params, array_flip(['name', 'openingtime', 'closingtime']));
        if ($changes) {
            self::update_room(self::load_instance((int) $newcm->instance), function (\stdClass $data) use ($changes) {
                foreach ($changes as $k => $v) {
                    $data->{$k} = ($k === 'name') ? trim((string) clean_param($v, PARAM_TEXT)) : (int) clean_param($v, PARAM_INT);
                }
            });
        }
        return ['source' => $bbbid] + self::room_export((int) $newcm->instance);
    }

    protected function execute_deleteMeeting(array $params, array $context = []): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::managed_instance($bbbid);
        if (!$this->clean_optional($params, 'confirm', PARAM_BOOL, false)) {
            return self::preview('Delete the BigBlueButton room "' . $instance->get_meeting_name() . '"', self::room_export($bbbid) + [
                'recordings' => (int) $DB->count_records('bigbluebuttonbn_recordings', ['bigbluebuttonbnid' => $bbbid]),
                'logs' => (int) $DB->count_records('bigbluebuttonbn_logs', ['bigbluebuttonbnid' => $bbbid])]);
        }
        $cmid = $instance->get_cm_id();
        course_delete_module($cmid);
        return ['executed' => true, 'deleted' => true, 'bigbluebuttonbnid' => $bbbid, 'cmid' => $cmid];
    }

    protected function execute_setMeetingVisibility(array $params, array $context = []): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $visible = (int) (bool) $this->clean_required($params, 'visible', PARAM_BOOL);
        $instance = self::managed_instance($bbbid);
        require_capability('moodle/course:activityvisibility', $instance->get_context());
        set_coursemodule_visible($instance->get_cm_id(), $visible);
        \core\event\course_module_updated::create_from_cm(
            get_coursemodule_from_id('bigbluebuttonbn', $instance->get_cm_id(), 0, false, MUST_EXIST)
        )->trigger();
        return self::room_export($bbbid);
    }

    protected function execute_setMeetingLockSettings(array $params, array $context = []): array {
        global $DB;
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::managed_instance($bbbid);
        $applied = [];
        $skipped = [];
        foreach (self::LOCKS as $k) {
            if (!array_key_exists($k, $params)) {
                continue;
            }
            if (!(bool) config::get($k . '_editable')) {
                $skipped[] = $k;
                continue;
            }
            $applied[$k] = (int) (bool) clean_param($params[$k], PARAM_BOOL);
        }
        if ($applied) {
            self::update_room($instance, function (\stdClass $data) use ($applied) {
                foreach ($applied as $k => $v) {
                    $data->{$k} = $v;
                }
            });
        }
        $r = $DB->get_record('bigbluebuttonbn', ['id' => $bbbid], implode(',', self::LOCKS), MUST_EXIST);
        return ['bigbluebuttonbnid' => $bbbid, 'applied' => array_keys($applied),
            'not_editable_on_site' => $skipped, 'current' => array_map('boolval', (array) $r),
            'note' => 'Lock settings are sent to the server when the meeting starts.'];
    }

    protected function execute_setMeetingCompletionRules(array $params, array $context = []): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::managed_instance($bbbid);
        $course = get_course($instance->get_course_id());
        $completion = new \completion_info($course);
        if (!$completion->is_enabled()) {
            return $this->error('completion_disabled', 'Completion tracking is not enabled in this course');
        }
        $rules = [];
        if (array_key_exists('attendance', $params)) {
            $rules['completionattendance'] = max(0, (int) clean_param($params['attendance'], PARAM_INT));
        }
        foreach (self::ENGAGEMENT as $k) {
            if (array_key_exists($k, $params)) {
                $rules['completionengagement' . $k] = max(0, (int) clean_param($params[$k], PARAM_INT));
            }
        }
        if (!$rules) {
            return $this->error('nothing_to_change', 'Give attendance and/or an engagement rule');
        }
        self::update_room($instance, function (\stdClass $data) use ($rules) {
            foreach ($rules as $k => $v) {
                $data->{$k} = $v;
            }
            $data->completion = COMPLETION_TRACKING_AUTOMATIC;
            $data->completionunlocked = 1;
        });
        $fields = 'completionattendance,' . implode(',', array_map(static fn($k) => 'completionengagement' . $k, self::ENGAGEMENT));
        $r = $DB->get_record('bigbluebuttonbn', ['id' => $bbbid], $fields, MUST_EXIST);
        $cm = get_coursemodule_from_id('bigbluebuttonbn', $instance->get_cm_id(), 0, false, MUST_EXIST);
        return ['bigbluebuttonbnid' => $bbbid, 'completion' => (int) $cm->completion, 'rules' => array_map('intval', (array) $r)];
    }

    protected function execute_setGuestAccess(array $params, array $context = []): array {
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $allowed = (int) (bool) $this->clean_required($params, 'guestallowed', PARAM_BOOL);
        $instance = self::managed_instance($bbbid);
        if (!(bool) config::get('guestaccess_enabled')) {
            return $this->error('guest_access_disabled_on_site', 'Guest access is turned off for this site (BigBlueButton experimental settings).');
        }
        self::update_room($instance, function (\stdClass $data) use ($params, $allowed) {
            $data->guestallowed = $allowed;
            if (array_key_exists('mustapproveuser', $params)) {
                $data->mustapproveuser = (int) (bool) clean_param($params['mustapproveuser'], PARAM_BOOL);
            }
        });
        return self::room_export($bbbid);
    }

    protected function execute_getGuestAccessLink(array $params, array $context = []): array {
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::managed_instance($bbbid);
        if (!(bool) config::get('guestaccess_enabled')) {
            return $this->error('guest_access_disabled_on_site', 'Guest access is turned off for this site.');
        }
        if (!$instance->is_guest_allowed()) {
            return $this->error('guests_not_allowed', 'This room does not allow guests (use setGuestAccess).');
        }
        return ['bigbluebuttonbnid' => $bbbid, 'guest_url' => $instance->get_guest_access_url()->out(false),
            'password' => $instance->get_guest_access_password(),
            'moderator_approval' => $instance->is_moderator_approval_required()];
    }

    protected function execute_listParticipantRules(array $params, array $context = []): array {
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::managed_instance($bbbid);
        return ['bigbluebuttonbnid' => $bbbid, 'rules' => self::rules_export(self::stored_rules($bbbid), $instance->get_context())];
    }

    protected function execute_addParticipant(array $params, array $context = []): array {
        global $DB;
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $type = strtolower((string) $this->clean_required($params, 'selectiontype', PARAM_ALPHA));
        $role = strtolower((string) $this->clean_required($params, 'role', PARAM_ALPHA));
        $sel = trim((string) $this->clean_optional($params, 'selectionid', PARAM_TEXT, ''));
        $instance = self::managed_instance($bbbid);
        if (!in_array($role, ['moderator', 'viewer'], true)) {
            return $this->error('invalid_role', 'role must be moderator or viewer');
        }
        $coursectx = \context_course::instance($instance->get_course_id());
        if ($type === 'all') {
            $sel = 'all';
        } else if ($type === 'role') {
            $r = ctype_digit($sel) ? $DB->get_record('role', ['id' => (int) $sel]) : $DB->get_record('role', ['shortname' => $sel]);
            if (!$r) {
                return $this->error('invalid_role_selection', "No role \"{$sel}\"");
            }
            $sel = (string) $r->id;
        } else if ($type === 'user') {
            if (!ctype_digit($sel) || !is_enrolled($coursectx, (int) $sel, '', true)) {
                return $this->error('invalid_user', 'selectionid must be the id of a user actively enrolled in this course');
            }
        } else {
            return $this->error('invalid_selectiontype', 'selectiontype must be all, role or user');
        }
        $list = array_values(array_filter(self::stored_rules($bbbid), static fn($p) =>
            !(($p['selectiontype'] ?? '') === $type && (string) ($p['selectionid'] ?? '') === $sel)));
        $list[] = ['selectiontype' => $type, 'selectionid' => $sel, 'role' => $role];
        self::save_rules($instance, $list);
        return ['bigbluebuttonbnid' => $bbbid, 'added' => ['selectiontype' => $type, 'selectionid' => $sel, 'role' => $role],
            'rules' => self::rules_export(self::stored_rules($bbbid), $instance->get_context())];
    }

    protected function execute_removeParticipant(array $params, array $context = []): array {
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $type = strtolower((string) $this->clean_required($params, 'selectiontype', PARAM_ALPHA));
        $sel = trim((string) $this->clean_required($params, 'selectionid', PARAM_TEXT));
        $instance = self::managed_instance($bbbid);
        $before = self::stored_rules($bbbid);
        $after = array_values(array_filter($before, static fn($p) =>
            !(($p['selectiontype'] ?? '') === $type && (string) ($p['selectionid'] ?? '') === $sel)));
        if (count($after) === count($before)) {
            return $this->error('rule_not_found', 'No such participant rule in this room');
        }
        if (!array_filter($after, static fn($p) => ($p['role'] ?? '') === 'moderator')) {
            return $this->error('last_moderator', 'This is the last moderator rule; add another moderator first');
        }
        self::save_rules($instance, $after);
        return ['bigbluebuttonbnid' => $bbbid, 'removed' => count($before) - count($after),
            'rules' => self::rules_export(self::stored_rules($bbbid), $instance->get_context())];
    }

    // ------------------------------------------------------------------
    // Live meeting.
    // ------------------------------------------------------------------

    protected function execute_startMeeting(array $params, array $context = []): array {
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $groupid = (int) $this->clean_optional($params, 'groupid', PARAM_INT, 0);
        $instance = self::managed_instance($bbbid);
        require_capability('mod/bigbluebuttonbn:join', $instance->get_context());
        if (!self::server_configured()) {
            return $this->no_server();
        }
        if ($groupid) {
            $instance = instance::get_group_instance_from_instance($instance, $groupid) ?? $instance;
        }
        $meeting = new \mod_bigbluebuttonbn\meeting($instance);
        $meeting->create_meeting();
        return ['bigbluebuttonbnid' => $bbbid, 'groupid' => $groupid, 'started' => true, 'running' => (bool) $meeting->is_running()];
    }

    protected function execute_endMeeting(array $params, array $context = []): array {
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $groupid = (int) $this->clean_optional($params, 'groupid', PARAM_INT, 0);
        self::managed_instance($bbbid);
        if (!self::server_configured()) {
            return $this->no_server();
        }
        $res = \mod_bigbluebuttonbn\external\end_meeting::execute($bbbid, $groupid);
        return ['bigbluebuttonbnid' => $bbbid, 'groupid' => $groupid, 'ended' => true, 'warnings' => $res['warnings'] ?? []];
    }

    // ------------------------------------------------------------------
    // Recordings.
    // ------------------------------------------------------------------

    protected function execute_publishRecording(array $params, array $context = []): array {
        return $this->recording_action($params, 'publish');
    }

    protected function execute_unpublishRecording(array $params, array $context = []): array {
        return $this->recording_action($params, 'unpublish');
    }

    protected function execute_protectRecording(array $params, array $context = []): array {
        return $this->recording_action($params, 'protect');
    }

    protected function execute_unprotectRecording(array $params, array $context = []): array {
        return $this->recording_action($params, 'unprotect');
    }

    protected function execute_deleteRecording(array $params, array $context = []): array {
        if (!self::server_configured()) {
            return $this->no_server();
        }
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $recid = (int) $this->clean_required($params, 'recordingid', PARAM_INT);
        $instance = self::load_instance($bbbid);
        require_capability('mod/bigbluebuttonbn:deleterecordings', $instance->get_context());
        if (!$this->clean_optional($params, 'confirm', PARAM_BOOL, false)) {
            $r = new recording($recid);
            return self::preview(
                'Delete the recording "' . $r->get('name') . '" on the BigBlueButton server',
                ['recordingid' => $recid, 'bigbluebuttonbnid' => (int) $r->get('bigbluebuttonbnid'),
                'starttime' => (int) $r->get('starttime'),
                'imported' => (bool) $r->get('imported')]
            );
        }
        return ['executed' => true] + $this->recording_action($params, 'delete');
    }

    protected function execute_updateRecordingMetadata(array $params, array $context = []): array {
        if (!self::server_configured()) {
            return $this->no_server();
        }
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $recid = (int) $this->clean_required($params, 'recordingid', PARAM_INT);
        $instance = self::load_instance($bbbid);
        require_capability('mod/bigbluebuttonbn:managerecordings', $instance->get_context());
        $r = new recording($recid);
        if ((int) $r->get('bigbluebuttonbnid') !== $bbbid) {
            return $this->error('recording_not_in_room', 'This recording does not belong to that room');
        }
        if (array_key_exists('name', $params)) {
            $r->set('name', (string) clean_param($params['name'], PARAM_TEXT));
        }
        if (array_key_exists('description', $params)) {
            $r->set('description', (string) clean_param($params['description'], PARAM_TEXT));
        }
        $r->update();
        return ['bigbluebuttonbnid' => $bbbid, 'recordingid' => $recid, 'name' => $r->get('name'), 'description' => $r->get('description')];
    }

    protected function execute_listImportableRecordings(array $params, array $context = []): array {
        if (!self::server_configured()) {
            return $this->no_server();
        }
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::managed_instance($bbbid);
        require_capability('mod/bigbluebuttonbn:importrecordings', $instance->get_context());
        $res = \mod_bigbluebuttonbn\external\get_recordings_to_import::execute(
            $bbbid,
            (int) $this->clean_optional($params, 'sourcebigbluebuttonbnid', PARAM_INT, 0),
            (int) $this->clean_optional($params, 'sourcecourseid', PARAM_INT, 0),
            'import'
        );
        $rows = json_decode((string) ($res['tabledata']['data'] ?? '[]'), true) ?: [];
        return ['bigbluebuttonbnid' => $bbbid, 'status' => (bool) ($res['status'] ?? false), 'count' => count($rows),
            'recordings' => array_map(static fn($row) => array_intersect_key(
                (array) $row,
                array_flip(['id', 'recordingid', 'name', 'description', 'date', 'duration', 'playback'])
            ), $rows)];
    }

    protected function execute_importRecording(array $params, array $context = []): array {
        return $this->recording_action($params, 'import');
    }

    // ------------------------------------------------------------------
    // Reports.
    // ------------------------------------------------------------------

    protected function execute_getEngagementReport(array $params, array $context = []): array {
        global $DB;
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::load_instance($bbbid);
        $ctx = $instance->get_context();
        // Room logs are Moodle logs: same gate as the course logs report.
        require_capability('report/log:view', \context_course::instance($instance->get_course_id()));
        $cm = $instance->get_cm();
        $groupid = (int) $this->clean_optional($params, 'groupid', PARAM_INT, 0);
        $groupmode = groups_get_activity_groupmode($cm);
        $allgroups = has_capability('moodle/site:accessallgroups', $ctx);
        if ($groupid && $groupmode == SEPARATEGROUPS && !$allgroups && !groups_is_member($groupid)) {
            return $this->error('group_denied', 'You are not a member of that group');
        }
        if (!$groupid && $groupmode == SEPARATEGROUPS && !$allgroups) {
            $groupid = (int) groups_get_activity_group($cm, false) ?: -1;
        }
        $fields = 'u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename';
        $enrolled = ($groupid === -1) ? [] : get_enrolled_users(
            $ctx,
            'mod/bigbluebuttonbn:join',
            max(0, $groupid),
            $fields,
            'u.lastname, u.firstname',
            0,
            0,
            true
        );
        $logs = $DB->get_records_select(
            'bigbluebuttonbn_logs',
            'bigbluebuttonbnid = ? AND log IN (?, ?)',
            [$bbbid, \mod_bigbluebuttonbn\logger::EVENT_JOIN, \mod_bigbluebuttonbn\logger::EVENT_SUMMARY],
            'timecreated ASC'
        );
        $rows = [];
        foreach ($enrolled as $u) {
            $rows[$u->id] = ['userid' => (int) $u->id, 'fullname' => fullname($u), 'joins' => 0, 'last_join' => null, 'minutes' => 0]
                + array_fill_keys(self::ENGAGEMENT, 0);
        }
        foreach ($logs as $log) {
            if (!isset($rows[$log->userid])) {
                continue;
            }
            if ($log->log === \mod_bigbluebuttonbn\logger::EVENT_JOIN) {
                $rows[$log->userid]['joins']++;
                $rows[$log->userid]['last_join'] = (int) $log->timecreated;
            } else {
                $summary = json_decode((string) $log->meta);
                $rows[$log->userid]['minutes'] += empty($summary->data->duration) ? 0 : (int) ($summary->data->duration / 60);
                foreach (self::ENGAGEMENT as $k) {
                    $rows[$log->userid][$k] += (int) ($summary->data->engagement->$k ?? 0);
                }
            }
        }
        $never = count(array_filter($rows, static fn($r) => $r['joins'] === 0));
        return ['bigbluebuttonbnid' => $bbbid, 'name' => $instance->get_meeting_name(), 'participants' => count($rows),
            'never_joined' => $never, 'users' => array_values($rows),
            'note' => 'Minutes and engagement come from the server summary callback; they stay 0 until a meeting has ended.'];
    }

    protected function execute_getCompletionStatusByUser(array $params, array $context = []): array {
        global $CFG, $USER;
        require_once($CFG->libdir . '/completionlib.php');
        $bbbid = (int) $this->clean_required($params, 'bigbluebuttonbnid', PARAM_INT);
        $userid = (int) $this->clean_optional($params, 'userid', PARAM_INT, $USER->id);
        $instance = self::load_instance($bbbid);
        $ctx = $instance->get_context();
        require_capability('mod/bigbluebuttonbn:view', $ctx);
        if ($userid !== (int) $USER->id) {
            require_capability('report/progress:view', \context_course::instance($instance->get_course_id()));
        }
        $course = get_course($instance->get_course_id());
        $cm = $instance->get_cm();
        $completion = new \completion_info($course);
        if (!$completion->is_enabled($cm)) {
            return ['bigbluebuttonbnid' => $bbbid, 'userid' => $userid, 'tracking' => false];
        }
        $data = $completion->get_data($cm, false, $userid);
        $custom = new \mod_bigbluebuttonbn\completion\custom_completion($cm, $userid);
        $rules = [];
        foreach ($custom->get_available_custom_rules() as $rule) {
            $rules[$rule] = ($custom->get_state($rule) == COMPLETION_COMPLETE) ? 'complete' : 'incomplete';
        }
        $states = [COMPLETION_INCOMPLETE => 'incomplete', COMPLETION_COMPLETE => 'complete',
            COMPLETION_COMPLETE_PASS => 'complete_pass', COMPLETION_COMPLETE_FAIL => 'complete_fail'];
        return ['bigbluebuttonbnid' => $bbbid, 'userid' => $userid, 'tracking' => true,
            'state' => $states[(int) $data->completionstate] ?? 'unknown', 'rules' => $rules];
    }

    // ------------------------------------------------------------------
    // Admin.
    // ------------------------------------------------------------------

    protected function execute_getServerStatus(array $params, array $context = []): array {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        $configured = self::server_configured();
        $version = null;
        if ($configured) {
            try {
                $version = \mod_bigbluebuttonbn\local\proxy\bigbluebutton_proxy::get_server_version();
            } catch (\Throwable $e) {
                $version = null;
            }
        }
        $editable = [];
        foreach (self::LOCKS as $k) {
            $editable[$k] = (bool) config::get($k . '_editable');
        }
        return [
            'module_enabled' => (bool) $DB->get_field('modules', 'visible', ['name' => 'bigbluebuttonbn']),
            'server_configured' => $configured,
            'server_reachable' => $version !== null,
            'server_version' => $version,
            'recordings_enabled' => config::recordings_enabled(),
            'guest_access_enabled' => (bool) config::get('guestaccess_enabled'),
            'lock_settings_editable' => $editable,
            'rooms' => (int) $DB->count_records('bigbluebuttonbn'),
            'recordings' => (int) $DB->count_records('bigbluebuttonbn_recordings'),
        ];
    }

    protected function execute_syncPendingRecordings(array $params, array $context = []): array {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        if (!self::server_configured()) {
            return $this->no_server();
        }
        $before = (int) $DB->count_records('bigbluebuttonbn_recordings', ['status' => recording::RECORDING_STATUS_AWAITING]);
        recording::sync_pending_recordings_from_server();
        $after = (int) $DB->count_records('bigbluebuttonbn_recordings', ['status' => recording::RECORDING_STATUS_AWAITING]);
        return ['pending_before' => $before, 'pending_after' => $after];
    }

    // ------------------------------------------------------------------
    // Confirmation previews (user-confirm-v1): validate + permission checks,
    // no side effect; the sentence is in the user's language.
    // ------------------------------------------------------------------

    /**
     * Preview: deleteMeeting.
     *
     * @param array $args Arguments.
     * @param array $context Context.
     * @return array
     */
    public function preview_deleteMeeting(array $args, array $context): array {
        $p = $this->execute_deleteMeeting(['confirm' => false] + $args, $context);
        if (isset($p['error'])) {
            return $p;
        }
        $d = $p['details'];
        $a = (object) ['name' => format_string($d['name']), 'recordings' => (int) $d['recordings'], 'logs' => (int) $d['logs']];
        return ['summary' => ConfirmText::summary('deleteMeeting', 'confirm_deletemeeting', $a),
            'details' => [ConfirmText::line('confirm_deletemeeting_detail', $a)], 'room' => $d];
    }

    /**
     * Preview: deleteRecording.
     *
     * @param array $args Arguments.
     * @param array $context Context.
     * @return array
     */
    public function preview_deleteRecording(array $args, array $context): array {
        $p = $this->execute_deleteRecording(['confirm' => false] + $args, $context);
        if (isset($p['error'])) {
            return $p;
        }
        $r = new recording((int) $p['details']['recordingid']);
        $room = self::load_instance((int) $p['details']['bigbluebuttonbnid']);
        $a = (object) ['name' => format_string((string) $r->get('name')), 'room' => format_string($room->get_meeting_name())];
        return ['summary' => ConfirmText::summary('deleteRecording', 'confirm_deleterecording', $a),
            'details' => [ConfirmText::line('confirm_deleterecording_detail')], 'recording' => $p['details']];
    }

    /**
     * Preview: endMeeting.
     *
     * @param array $args Arguments.
     * @param array $context Context.
     * @return array
     */
    public function preview_endMeeting(array $args, array $context): array {
        $bbbid = (int) $this->clean_required($args, 'bigbluebuttonbnid', PARAM_INT);
        $instance = self::managed_instance($bbbid);
        if (!self::server_configured()) {
            return $this->no_server();
        }
        $name = format_string($instance->get_meeting_name());
        return ['summary' => ConfirmText::summary('endMeeting', 'confirm_endmeeting', $name),
            'details' => [ConfirmText::line('confirm_endmeeting_detail')], 'bigbluebuttonbnid' => $bbbid];
    }

    /**
     * Preview: removeParticipant.
     *
     * @param array $args Arguments.
     * @param array $context Context.
     * @return array
     */
    public function preview_removeParticipant(array $args, array $context): array {
        $bbbid = (int) $this->clean_required($args, 'bigbluebuttonbnid', PARAM_INT);
        $type = strtolower((string) $this->clean_required($args, 'selectiontype', PARAM_ALPHA));
        $sel = trim((string) $this->clean_required($args, 'selectionid', PARAM_TEXT));
        $instance = self::managed_instance($bbbid);
        $before = self::stored_rules($bbbid);
        $after = array_values(array_filter($before, static fn($p) =>
            !(($p['selectiontype'] ?? '') === $type && (string) ($p['selectionid'] ?? '') === $sel)));
        if (count($after) === count($before)) {
            return $this->error('rule_not_found', 'No such participant rule in this room');
        }
        if (!array_filter($after, static fn($p) => ($p['role'] ?? '') === 'moderator')) {
            return $this->error('last_moderator', 'This is the last moderator rule; add another moderator first');
        }
        $removed = array_values(array_filter($before, static fn($p) =>
            (($p['selectiontype'] ?? '') === $type && (string) ($p['selectionid'] ?? '') === $sel)));
        $rules = self::rules_export($removed, $instance->get_context());
        $who = $rules ? (string) ($rules[0]['label'] ?? ($type . ' ' . $sel)) : ($type . ' ' . $sel);
        $a = (object) ['who' => $who, 'room' => format_string($instance->get_meeting_name())];
        return ['summary' => ConfirmText::summary('removeParticipant', 'confirm_removeparticipant', $a),
            'details' => [ConfirmText::line('confirm_removeparticipant_detail', $a)], 'rule' => $rules];
    }
}
