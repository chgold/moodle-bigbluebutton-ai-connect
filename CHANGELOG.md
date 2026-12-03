# Changelog — local_aiconnectbbb

## [1.1.2] — 2026-12-03

- Security: requires the AI Connect core 2.2.15 — during a licence-server outage the Pro tools stay on only for a key validated for this add-on in the last 72 hours; AICONNECT_EDITION=pro works only together with AICONNECT_TEST_SERVER=1 on test servers.

### Security
- **Room tools now run Moodle's own course-entry check first (SEC-25).** Every tool that takes a
  `bigbluebuttonbnid` checks, like the room page (`require_login($course, false, $cm)`), that the
  acting user can enter the course (active enrolment or `moodle/course:view`; hidden course) and
  see the activity; a room the user cannot see answers "not found", like a missing one.
  `createMeeting` checks course entry before the add-activity capability, as `course/modedit.php`.
  Before, a teacher whose enrolment was suspended kept his role and could still manage rooms.

## [1.1.1] — 2026-11-20

### Security
- **The agent can no longer approve its own deletion.** `deleteMeeting` and
  `deleteRecording` used an agent-side `confirm=true` flag; together with
  `endMeeting` and `removeParticipant` (which had no check) they now go through
  the core user confirmation flow (core 2.2.7, `user-confirm-v1`): HTTP 202 and
  a sentence with the room / recording name, run only after the user confirms
  on the AI actions page. The `confirm` argument is gone from the schema.
  Requires AI Connect for Moodle 2.2.7; on an older core these tools refuse
  (`core_update_required`).

## [1.1.0] — 2026-11-19

### Added (Deep Research round 2026-11-19)
- 20 new tools (26 in total): createMeetingCopy (duplicate a room), deleteMeeting, setMeetingVisibility, setMeetingLockSettings,
  setMeetingCompletionRules, setGuestAccess, getGuestAccessLink, listParticipantRules, recordings
  (publish/unpublish/protect/unprotect/delete/updateRecordingMetadata/listImportableRecordings/importRecording),
  getEngagementReport, getCompletionStatusByUser, getServerStatus, syncPendingRecordings.
- Destructive tools return a preview and run only with confirm=true.
- Tools that need a BigBlueButton server return a clear server_not_configured error when none is set.

### Changed
- createMeeting / updateMeeting go through Moodle's create_module / update_moduleinfo (events, calendar,
  completion). A new room gets Moodle's default participant list, so its creator is a moderator
  (1.0.0 created rooms with viewers only).
- Edit tools require moodle/course:manageactivities (the edit-form capability) instead of addinstance.
- addParticipant validates the selection (role must exist, user must be enrolled); removeParticipant
  refuses to remove the last moderator.

## [1.0.0] — 2026-09-03
- First release: createMeeting, updateMeeting, startMeeting, endMeeting, addParticipant, removeParticipant.
