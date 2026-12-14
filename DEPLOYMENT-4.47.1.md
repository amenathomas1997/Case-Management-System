# Release 4.47.1 — December 13, 2026

Web 4.47.1. iPhone app 4.47.1 (build 80), Mac app 4.47.1 (build 80), Android app 4.47.1 (version code 33): version number only. No database change: the database stays at 4.45.0.

**Not deployed with deploy.sh.** It is published as the GitHub release v4.47.1 and installed with the site's own updater. See "State" at the end for what has and has not been done.

**Why.** On 2026-12-13 the owner asked how to record a lesson for record keeping, was told the recorder opens from a client's Add a note form, and answered: "make sure the recording can be started in case notes section 2 as well as client notes", then "in fact all the session recordings will be in tracks". The recorder already took a track (`record.php?client=ID&track=ID`, used by a scheduled session's note); the track page had no link to it.

**What changed**
- **Track page (`public/track.php`).** Under the heading "Case notes for this track", a button **Record this session**, shown when `recording_web_offered()` is true (the same rule as the note form). It opens `record.php` for the track's client and this track. Its hidden text for screen readers: "opens the recorder for this track, in Chrome or Edge. Speech is turned into text on this computer and comes back as a drafted note for this track."
- Nothing else in the recorder changed. A recording started there carries the track through consent, the kept recording and Write the note, so the client's note form opens with Training track already set to this track, and the saved note is listed under the track's case notes with its "Drafted from a session recording" line.
- **Staff guide (`public/inc/staff_guide.php`).** Step 1 of "How do I record a session or a call on the website?" now starts from the training track, with the Client Notes tab for a general note. The last step says the track is already chosen when the recording started from a track, and that the recording does not log hours.
- **What's new (`public/inc/release_notes.php`).** Two bullets for 4.47.1.
- The button on a client's Add a note form is unchanged.

**Known limits (unchanged from 4.47.0, see `DEPLOYMENT-4.47.0.md`)**
- The website's recorder does not log hours. They are logged on the track under Record a session, or by completing the session on the Schedule.
- After Save note the page is the client's Client Notes tab, not the track.
- Nobody has yet used the web recorder with JAWS, NVDA or VoiceOver, and no real call has been recorded with it.
- The track page now has a jump link "Record a session" (the hours form) and a button "Record this session" (the recorder). The button's hidden text says it opens the recorder; the two names are close and were left as they are so the button has one name on every page.

**Tests**
- `tests/v447_cases.php`, new check W4: the track page has the button inside the Case notes section, with this client and this track in its address, exactly once; with the AI assistant off the page has no link to the recorder.
- Local, on the change before the version number was raised: `tests/full_schema.php` 4,347 checks, all pass. After the version number was raised: `tests/ios_api_regression.py` 1,073 checks pass (the AppKit key test is skipped off GitHub, as designed); `hygiene_static`, `brand_guard`, `health_checks`, `accessibility` pass. `full_schema.php` was not run again locally at 4.47.1; GitHub's CI runs it on the release commit.
- Not run: the page was not opened in a browser, and the button was not followed to a real recording.

**Files.** `public/track.php`, `public/inc/staff_guide.php`, `public/inc/release_notes.php`, `public/inc/core.php`, `public/inc/appkit/app-source.zip`, `android/gradle.properties`, `ios/project.yml`, `ios/CaseManagement.xcodeproj/project.pbxproj`, `tests/v447_cases.php`, `tests/ios_api_regression.py`.

**Rollback.** Install nothing: the 4.47.0 files work with this database. On a site that has 4.47.1, unpack the updater's backup zip (private `updates` folder) over the website folder.

## State

Committed and pushed. Not yet published or installed when this file was first written; what follows is added as each step is done.
