# Release 4.49.0 — December 31, 2026

Web 4.49.0. iPhone and Mac 4.49.0 (build 86), Android 4.49.0 (version code 38). No database change: the database stays at 4.45.0.

**Why.** On 2026-12-31 the owner reported that a call recording on the Mac had died and that logged hours could not be seen, asked for a cross-platform audit (`AUDIT-2026-12-31.md`), and then asked for every finding to be fixed and released together, and for the ten areas left on the website in November to be built into the apps too.

## What changed

**1. Website pages in the apps** (audit features 15 and 17 to 24)
- New app API actions `pages`, `page_read` and `page_save` in `public/inc/api_pages.php`. They run the website's own page without a browser (`public/inc/headless.php`, as Administration in the apps has done since 4.45.0) and describe it for the app's one page renderer. 43 pages are open this way; 37 are listed under the new entry "Reports, billing and more", and six are opened from the app's own screens (a client's file ZIP, the invoice download, the progress and evaluation reports, a client's record page for the administrator steps, the billing CSV).
- A page that sends a file sends it on to the app unchanged, in pieces.
- A page that says one thing and ends (an AI tool that is turned off) is answered with what it said.
- Administrator powers: a page that needs the Administration permission can be read without a fresh proof of identity, and every save on it needs one. On any other page an administrator without a fresh proof is a member of staff like any other: the page is run without the Administration permission, for reads and saves. The apps offer "Confirm it is you to see the administrator parts of this page". A form drawn with the powers is refused if the proof has run out; it is never run without them.
- A client's file (ZIP) holds more for an administrator, and a file cannot say it is the shorter one: an administrator is asked to confirm first, then the file is downloaded.
- What a page keeps in a browser session between drawing a form and taking it back (the one-use token of Send report and of the imports, the double-send guard, a warning to confirm) is kept for the app session for two hours, in a `page_session_N` settings row.
- A list in a page's query (a custom report's columns) travels to and from the apps as one text, each item followed by U+001F (so one item alone is still a list).
- The 19 administration sections keep their own actions and rules. `tests/v445_admin_cases.php` is unchanged in what it asserts.
- iPhone only: "Scan an equipment label" reads a label's QR code and opens the item. Android has no scanner (it would need a new library); the Equipment page is the route.

**2. New app API actions for daily casework** (audit features 1 to 14 and 16), in `public/inc/api_449.php`
- `closed_sessions`, `close_sessions_choices`, `close_sessions`, `homework_practice`, `homework_feedback`, `ai_homework_draft`, `doc_review_ack`, `add_referral`, `invoice_preview`, `generate_invoice`, `portal_request_publish`, `portal_requests_close`, `note_versions`, `ai_quality`, `ai_quality_rate`, `work_log_signature`.
- Paging (`offset`, `limit`, `more`, `total`) on `work_logs`, `goal_progress`, `equipment_detail`, `cohort`, `referrals`, `incidents` and `device_requests`.
- Each is the website's own step moved into a shared function that the page and the action both call (`inc/session_changes.php`, `inc/portal_history.php`, `inc/workflows.php`, `inc/billing.php`, `inc/request_offers.php`, `inc/referral_request.php`).
- The apps have a screen for each.

**3. Recording**
- Mac: a call is recorded from the Mac's own microphone when the default one is a Bluetooth headset's; the call's sound device takes its clock from the built-in output; Stop and Try again are not held behind a slow sound service (`ios/Mac/MacCallCapture.swift`, `ios/Mac/MacRecording.swift`).
- iPhone and Android: the device's own microphone is used when a Bluetooth headset is the output, the consent question names the microphone, and a change is said once.
- Website: silence on the call's side after sound was heard is said after a minute; a recorder that stops by itself is noticed within a second and said.
- Android: a recording cut short is announced at the next launch; "Write the note" stays after a note is saved.

**4. Hours from a recording**
- A recording's note takes the client's only active track; choosing a track later asks for the hours (`session_hours_suggest`).
- A second recording on the same day is offered its own hours, with what is already logged that day named. The website's recorder suggests hours too.
- Each track on a client's page says its hours logged, authorized and remaining, in every app.

**5. App fixes from the audit** (bugs 1 to 12, 17 to 19, 25 to 29)
- Android: an unreadable reply is never taken as saved; sign-out names the recordings it deletes; a session completed offline is marked; session times follow the phone's time zone.
- All apps: goal progress, tasks and suggested hours are kept with a note draft; warnings survive an offline sync; a changed phone number's text-message notice is shown; one rule for typed numbers ("Use a period for decimals, for example 12.50."); a client's time zone can be set.
- iPhone and Mac: Log hours starts blank; moving a session and Log hours' "today" use the site's time zone; "Staying signed in" says how long a sign-in lasts.

**6. Website fixes** (bugs 13 to 16, 20, 21, 23, 23a, 24)
- The neutral rule ("the client", "the clinician") is on the progress review, intake, suggested goals, device recommendations, case briefing, AT field drafts, homework drafts, risk flags and caseload answers.
- Hours already invoiced count when a session is completed. "A task was added" is said only when one was. Eight more date boxes say "cannot be in the future" for next year's dates.

**7. Found by an independent review of the page family before release, and fixed**
- A step done and then left by a redirect inside the page's own `catch (Throwable)` was answered as failed (a client merge, a purge, a note edit, a consent request). `redirect()` now keeps the first place a page went and what it had said by then, `headless_run` answers with that, and the four catches pass the signal on. This also corrects the same answers in the administration sections' mechanism.
- A page that threw while sending a file could get JSON added to the file. Nothing is added now; a file none of which has left is thrown away and the answer is the error in words.
- Send report and both imports could never complete from an app, and a form sent twice was saved twice (see the session row above).
- A client's file is sent in pieces (`client_export.php` no longer uses `readfile`), so a large ZIP does not need three times its size in memory.
- A document uploaded from a page in an app is moved into place (`client.php`).
- Purging a client record uses the proof up. Curricula open for staff with the templates permission too.
- The review found no way to an administrator's powers without the proof. Reading an administrator page needs no proof, as the administration sections have worked since 4.45.0; that includes the audit log and the staff compliance report.

## Tests
- `tests/v449_pages_cases.php`: the page family (who is offered what, refusals, every listed page read, proof rules, parts, link marks, files over HTTP from PHP's own web server).
- `tests/v449_api_cases.php` (88 checks) and `tests/v449_fix_cases.php` (32 checks).
- `tests/fixtures/pages449/`: eight real answers of the page family, which the iPhone/Mac and Android parsers are both run on.
- `tests/ios_api_regression.py`, the Android unit tests (`V449Test`, `V449PagesTest`, `V449CaseworkTest`, `V449PageFixturesTest`), and the recorder tests gain checks for the above.

## Known limits
- Nothing was run on a device, with a screen reader, or with real audio. The microphone changes need one real call with a Bluetooth headset on each platform.
- No equipment label scanner on Android.
- A website page in an app is the website's page: its words are the website's, and a very long page (the VR portal tracker) is long in the app too.
- The page family in the apps has only met the server through the saved answers in `tests/fixtures/pages449/` and static checks, not a live sign-in.
- The apps show the "these words need changing" warning on the AI drafts added or changed in 4.49.0. On the drafts that carried it since 4.48.1 and 4.48.2 (note format, case summary, report cover note, barriers and recommendations, device justification) the apps still do not show it; the website does.
- Two people using one single-use proof at the same instant are not told apart. Large exports count against the same limit as page reads (600 in ten minutes per app session).
- See `AUDIT-2026-12-31.md` section 6 for what is still open.

**Release record (2026-12-31)**
- Commit 4556dd8, tag v4.49.0. GitHub checks: the website (PHP 8.1 + MariaDB), Android and, this time, the iPhone and Mac job all passed, the last including both app builds, the compiled app checks and the Mac keyboard probe.
- Local runs before the commit: `tests/full_schema.php` 4,597 checks, the audit regression, security and staging suites, `tests/ios_api_regression.py` 1,201 checks, 563 Android unit tests with lint at 0 errors, and unsigned Mac, iPhone and Android release builds.
- Published as the latest GitHub release. Installed on the live site at 15:30 Central with the site's own updater over SSH, after a verified backup (database dump of 108 tables, docroot and cron) in the private folder's deploy-4.49.0 folder of that minute. The updater replaced 53 files and removed none; its own backup is backup-4.48.2-to-4.49.0-20261231-153041.zip. Afterwards every file equals the tag except the five the site owns, every PHP file passes a syntax check, health.php reports 4.49.0 with the database and every scheduled job ok, and neither error log has a new line.
- Not tried on the live site: the page family and the new app actions were not called with a signed-in app there (an unsigned request is answered "Sign in required." as before). The first real use will be from the 4.49.0 apps.
- Apps, built from the tag's sources the same afternoon: the Mac app and the iPhone app, 4.49.0 build 86, were uploaded to TestFlight (15:38 and 15:39 Central). The Android bundle, 4.49.0 code 38, signed with the upload key, was published to the internal testing track in the Play Console at 15:42; it was not sent to Google for review. None of the three was run on a device before it was uploaded.
