# Release 4.46.0 — December 10, 2026

Web 4.46.0, iPhone app 4.46.0 (build 78), Mac app 4.46.0 (build 78), Android app 4.46.0 (version code 31). No database change: the database stays at 4.45.0.

**Not deployed with deploy.sh.** It is the GitHub release v4.46.0, and an administrator installs it with Administration, Software update. The phone apps and the Mac app are built from that tag. See "Published" at the end for what has and has not been done.

**Why.** On 2026-12-10 the owner turned session recording on for the live site, recorded a real session and saved its case note ("it worked fantasticly"). Asked what to build next, they chose "Recording updates all": the same transcript should draft the rest of the after-session work, for one review before saving.

**What it does**

1. **Generate structured note also drafts what the session changes.** When an app or the website asks for a note with `updates`, the one AI request that drafts the four sections, the questions and the homework also drafts:
   - progress on the client's open goals (not Achieved, on Active tracks; the note's track first): a status, a percent and a short progress note for each goal the notes show work on;
   - follow-up tasks for the staff member (not the client's homework), each with a due date only when the notes give one.
   Without `updates` the request to the AI and the reply are the same as in 4.45.0, so 4.45.0 apps are unaffected.
2. **A recording also suggests the session's hours** (apps only). The server works them out, not the AI: the recording's length to the nearest quarter hour, on the day it was recorded, with a one-line description the AI drafts for the invoice. None are suggested for a recording under seven and a half minutes, for a scheduled session's note (completing the session logs those), for a note with no track, for typed notes, or when the track already has hours for that day; in that last case the reply says why and the form shows it.
3. **One review, saved with the note.** Under the note the form lists Goal progress, Follow-up tasks and Session hours. Each row has a tick box or switch that says what it does; its fields can be changed; a row turned off is left out. Nothing is recorded until the note is saved.
   - Goal progress and tasks are saved in the note's own transaction: the note and these are saved together or not at all.
   - A draft never overwrites what happened since it was written. A goal someone marked Achieved since is left as it is. A goal with newer progress keeps it, and the drafted entry goes into the goal's history (the apps and the website form send where the goal stood when the draft was shown). A goal removed since is left out. The saved message says each of these.
   - Hours are logged right after the note is saved, under the note's retry key, so a retry or an offline entry sent twice logs them once. If they cannot be logged (no rate on the track, the authorization blocks it, hours already logged that day), the note is still saved, the reason is said ("The note is saved, but its hours were not logged: …"), and a task "Log the hours for: …" is added to the staff member's tasks so the hours are not forgotten.
   - The reply's `updates_summary` is one sentence all three apps say after "Note saved." ("Progress recorded on 2 goals. 1 task added to your tasks. 1.25 hours logged.").
4. **Offline.** An app note saved with no signal keeps its goal progress, tasks and hours in the offline entry; Offline entries lists them in words.

5. **Long notes.** The goals and tasks share the reply's room with the note. If a reply is cut off with them asked for, the note is drafted again on its own, exactly as in 4.45.0, and the form says "These notes are long, so only the note was drafted". Asking for updates never loses a note that used to fit. This costs a second AI request for those notes.

**What goes to the AI.** As before: the text of the rough notes or the transcript, with the client's identifiers redacted. New in the same request: the wording of the client's open goals with their status and percent, placed after the notes so the same redaction applies. No audio, no hours, no rates. Recording rules are unchanged: transcription on the device, audio kept on the device for 30 days, consent confirmed every time.

**API**
- `ai_generate_note` request: `updates` (true), `track_id`, `session_id`, and for a recording `duration_seconds` and `recorded_at`. Reply adds `goal_updates` (goal_id, goal, track_id, track, current_status, current_pct, status, progress_pct, note), `tasks` (title, due), `hours` (null, or hours, date, description), `hours_note` and `updates_note`.
- `add_note` request: `goal_updates` (goal_id, status, progress_pct, note, and optionally expected_status and expected_pct; at most 20), `tasks` (title, due; at most 10), `session_hours` (hours, description; only with `recording`; named apart from the plain number `hours` other actions take). Refusals are by field, numbered among the rows sent: `goal_N`, `goal_status_N`, `goal_pct_N`, `goal_note_N`, `task_title_N`, `task_due_N`, `hours`, `hours_description`. Reply adds `goals_recorded`, `goals_kept`, `goals_newer`, `goals_gone`, `tasks_added`, `hours_logged`, `hours_error`, `updates_summary`.
- Audit: `goal.status` ("…, with a case note"), `task.add` ("N from case note"), `hours.log` ("… with a case note drafted from a recording").

**Accessibility, as built**
- Website: two fieldsets with their help in the legend; every field's label carries its row ("Status for goal 2 of 3"); errors are in the form's one summary and tied to their fields; rows are kept when a save is refused.
- iPhone and Mac: each group has a heading; each row is one switch whose name says what it does and where the goal stands (no hint, no extra stop); the status picker has plain options; errors are tied to the row's own field ("Goal 2 percent complete"); the due date is the typed date box.
- Android: the same rows with tick boxes whose spoken name carries the help; errors are on the row's field and in the one summary that takes focus.

**Independent review.** A second reviewer read the whole change (read only; nothing was run). It found no way for hours to be logged twice by the server, on another client's track, for someone else's note or for a scheduled session's note, and no way for goal progress or tasks to be saved without their note. It found these, all fixed before this note was written, each with a test:
- A second send of the same note that arrived while the first was still logging its hours could be told the hours were "already logged" and be given a reminder task to log them, which invites billing twice by hand. The hours step now looks for the note's own hours again once it holds the track.
- Android: deleting the recording after Generate left the suggested hours ticked; they were then dropped without a word, or sent with a later recording. The suggested hours now go when their recording goes.
- Hours refused by the authorization said "nothing was saved" inside "Note saved." The reason now starts "The note is saved, but its hours were not logged".
- A drafted goal entry could overwrite newer progress (a note kept offline for days). See 3 above.
- Android: the retry key was tied to the goal, task and hours rows, which are not kept with the draft on the phone, so a note restored after the app closed mid-save could be saved twice. The key is now tied to the note itself.
- Long notes could lose the whole draft to the new parts. See 5 above.
- The track page dropped ticked rows when hours were saved with no note. It now refuses and says why.
- Smaller: a goal removed since the draft no longer refuses a queued note for good; goals' tracks are locked in one order; a server error while logging hours no longer answers "nothing was saved" for a note that is saved; a name tag such as [CLIENT] that the AI repeats is put into plain words in a task, a progress note or the invoice line; the iPhone and Mac say so when a retry of a saved note changed only its rows.

Known and left: two website saves for one client that each touch two tracks in opposite order could still deadlock (the database stops one and that person saves again). Homework rows on Android still share the older retry-key weakness described above.

**Checked**
- Server and website: `tests/v446_cases.php` (new) inside `tests/full_schema.php`; the fixture in `tests/workflow_cases.php` is decoded by the app's own models (`tests/ios_models.py`).
- iPhone and Mac: both schemes compile; `tests/ios_api_regression.py` runs the drafts' rules and checks the form's wiring.
- Android: unit tests (`V446Test`) and lint.
- Counts are in the release's commit message and under "Published" below.

**Not checked**
- Nothing was tried with VoiceOver, JAWS or TalkBack, and no app was run: on the owner's Mac no simulator, emulator or app test runs while VoiceOver is on. The form rows follow the patterns the homework rows already use, which were checked in 4.45.0.
- No real AI provider was called: the tests answer with made-up replies. How well a real model matches notes to goals is not measured; that is why every draft is reviewed before it is saved.
- Two sends of one note arriving at the same moment were not raced for real: the test checks the order of the steps in the code (the track is held, then the note's own hours are looked for, then the day), not two live requests.
- The published apps are still 4.45.0. The live site was updated afterwards (see "Deployed to the live site").

**Files.** New: `public/inc/session_updates.php`, `ios/Sources/SessionUpdates.swift`, `android/app/src/main/java/org/casemanagement/app/SessionUpdates.kt`, `android/app/src/main/java/org/casemanagement/app/ui/SessionUpdatesUi.kt`, `tests/v446_cases.php`, `android/app/src/test/java/org/casemanagement/app/V446Test.kt`. Changed: `public/api.php`, `public/client.php`, `public/track.php`, `public/help.php`, `public/inc/ai.php`, `public/inc/core.php`, `public/inc/release_notes.php`, `ios/Sources/API.swift`, `ios/Sources/ClientsView.swift`, `ios/project.yml`, the Xcode project, `android/…/ClientsScreen.kt`, `Parsing.kt`, `OfflineEntries.kt`, `android/gradle.properties`, `MAC-APP.md`, the app kit, and the tests named above.

**Published (2026-12-10).** The owner asked for the release to be published. Tag `v4.46.0` is commit `becccb9`.
- Local checks on that commit: `tests/full_schema.php` 4,282 checks, `run_all`, `audit_regression`, `security` and `staging_scrub` all pass; Android 489 unit tests, lint 0 errors; `tests/ios_api_regression.py` 1,073 checks; the iPhone and Mac schemes compile with no warnings.
- CI passed on that commit in all three jobs (PHP 8.1 with MariaDB; the iPhone and Mac builds with the Mac row-keys test; Android build, unit tests and lint). The Android job's first attempt stopped before it reached the code: GitHub's machine was refused the Java download ("API rate limit exceeded" for the runner's address), which also cancelled the iPhone and Mac job. Both were run again and passed.
- GitHub release v4.46.0 is published as the latest, with `cms-update-4.46.0.zip` (379 files, SHA-256 `81008e3e…c3b706`), its signature (verified with the built-in public key) and `cms_dist-4.46.0.tar.gz`. The files on GitHub equal the files built, by SHA-256. The file lists of both packages were checked for private files: none.
- **Not done:** no rehearsal install of this package was run (the updater's own code is unchanged since 4.45.0, which was rehearsed), and the iPhone, Mac and Android apps have not been built or given out from this tag.

**Deployed to the live site (2026-12-10, 14:09 Central).** The owner asked for the install to be done for them.
- **Before:** the live site's website files were compared with tag v4.45.0 by SHA-256. All equal, except the files a site owns and an update keeps (`.htaccess`, three icons, `updates.json`). Database schema 4.45.0, 108 tables.
- **Backup first, verified:** a fresh database dump (108 tables, ended "Dump completed", gzip test passed, nothing on the error stream) and archives of the website and scheduled-job folders, in a `deploy-4.46.0-<date>` folder in the private folder.
- **How:** the site's own updater, run from the server's command line instead of the Install button (the assistant cannot sign in to the website), with the same script as 4.45.0: `updater_latest()`, `updater_download()` with the signature check against the built-in public key, `updater_inspect()`, `updater_apply()`. No test hook was set. The downloaded package's SHA-256 equals the package built for the release.
- **The updater's report:** the 4.45.0 files were copied to `backup-4.45.0-to-4.46.0-20261210-140906.zip` in the private `updates` folder; 9 files replaced; no file removed; no scheduled job changed; the site's own `.htaccess` kept.
- **After, checked:** every website file on the server equals tag v4.46.0 by SHA-256 (the same site-owned files apart); no temporary file and no in-progress marker; schema still 4.45.0, 108 tables, as this release needs; the changed PHP files pass `php -l` on the server's PHP 8.1.35; `login.php`, `community_referral.php`, `privacy.php`, `portal.php` and `updates.json` answer 200; `health.php` says version 4.46.0 with every check passing; the app API answers "Sign in required." without a token; no new line in the PHP error logs.
- **The audit log** has the updater's own two rows (`update.download`, `update.apply`) under the owner's account, and a third (`update.cli`) saying the install was run from the command line by the assistant at the owner's request.
- **Not checked on live:** any page behind sign-in (the assistant does not sign in), so the new goal, task and hours drafts have not been used on live by anyone yet. No real AI reply has been seen for them.
- **To go back:** unpack that backup zip over the website folder. The 4.45.0 files work with this database (it did not change).
