# Release 4.45.0 — December 9, 2026

Web 4.45.0, iPhone app 4.45.0 (build 77), Mac app 4.45.0 (build 77), Android app 4.45.0 (version code 30). Database change: migration mig_4.45.0.sql takes the schema from 4.42.0 to 4.45.0. It adds three practice-quiz tables (`client_quizzes`, `client_quiz_questions`, `client_quiz_attempts`) and changes nothing that exists.

**Not deployed with deploy.sh.** It is published as the GitHub release v4.45.0, and an administrator installs it with Administration, Software update. The phone apps and the Mac app are built from this tag.

**Why.** On 2026-12-08 and 2026-12-09 the owner asked for:
- a deep WCAG 2.2 AAA audit of every platform, and every finding fixed (the audit is `WCAG-AAA-AUDIT-2026-12-08.md`, 90 findings);
- session recording, reminders and launcher shortcuts in the Android app;
- the same features on the iPhone, the Mac, Android and the website;
- one offline rule for all phones, and every setting, updating included, adjustable in the apps;
- a text size setting in the Mac app;
- AI practice quizzes that the client takes in the client portal;
- then two more rounds of code audit and WCAG audit, with fixes.

**What is new**
1. **Practice quizzes** (website, client portal, iPhone, Mac, Android).
   - A quiz belongs to a training track. Staff write it, or the AI drafts it from a topic, a curriculum skill or the track's last three session notes (notes only when redaction is on). At most 10 questions, two to four answers each.
   - It stays a draft that no client sees until a staff member has ticked "I reviewed this question" on every question and assigned it. The apps never tick a question, and a question the AI drafts again is saved unticked.
   - The client takes it in the portal (`public/portal_quiz.php`) as often as they like until staff close it. There is no time limit, "Save and finish later" keeps the answers, and every attempt is kept. Results give the score, the right answers and the explanations, in words.
   - On assigning, a client with a working portal link and a confirmed address gets an email with the link, and a text with the next round of text reminders if they agreed to texts (the homework rule).
   - Staff read every attempt, can close, reopen, copy a quiz to another track as a draft, and record a competency level from it by hand. A score never sets a level by itself.
   - Questions can be moved up and down on every platform. A quiz in Spanish is marked as Spanish so a screen reader changes voice.
   - Server: `public/inc/client_quizzes.php`, `public/quiz_edit.php`, `public/inc/api_445.php`; the AI feature is `quiz`. `me.quizzes_enabled` tells the apps the database upgrade is in place.
2. **Administration and Software update in the apps.**
   - The server runs the website's own 19 administration pages for the app, one page per request (`public/inc/headless.php`), and describes each form to the app (`public/inc/api_admin.php`, seven `admin_*` actions, administrators only).
   - **The proof rule:** every save needs a fresh proof of identity, unless it is on the short list below (`public/inc/api_admin_policy.php`). Proof is the account password and then a code (authenticator, or an emailed code for an account without one), or a fresh Microsoft sign-in. It lasts 10 minutes, belongs to that one app sign-in, is kept in memory only and is dropped when the app locks.
   - **Single-use steps** use the proof up: installing or restoring an update, the database upgrade, adding or changing team members and their sign-in, Microsoft sign-in, the AI key, and the sign-in, mail, security, updates and addresses settings.
   - **Eight steps need no proof:** check for updates, a team member's weekly hours, the fiscal year's first month, the test email (Settings and System health), the backup check, downloading and checking an update package, and closing or reopening an office. A page that gains a new step is proof-gated until someone lists it; a test reads every step name from the pages.
   - **Write-only secrets:** a stored key or password is never sent to an app. The app is told only whether one is stored, and an empty box keeps it.
   - **Software update:** install and restore go only through `admin_update`, which needs a plain yes and the version the person was shown, refuses while another install runs, and keeps the result for the app to read afterwards (`admin_update_status`).
   - **Limits:** 300 administration requests in ten minutes for each app sign-in; five wrong passwords sign every app out; codes and test emails as in "before installing" below. Steps that make a file to download stay on the website.
3. **Accessibility** (the 90-finding audit: 74 found fixed by a review, 4 more reported fixed by the last fix round, 12 left; all listed by id at the top of `WCAG-AAA-AUDIT-2026-12-08.md`).
   - On every platform: help is part of the control's name, one error summary takes focus and each error is tied to its field, confirmations name the item, a result is said once, and every action has a visible button.
   - Website: titles, menus and headings agree; record pages name the client; 14 confirmations name their item; targets are 44 px; the sign-in pages and emails state their time limits; scrolling counts as activity for the session timer; a print style; every radio group carries its error on the group, not on each button.
   - iPhone: row buttons are their own VoiceOver stops (nothing rotor-only), destructive buttons reach 7:1 and bordered buttons are drawn by the app at 7:1 or more by calculation, a Refresh item replaces pull-only refresh, forms ask before discarding, a cover for screen recording and mirroring (off until turned on).
   - Android: a focus ring for keyboards, confirmations before discarding, a status line that replaces the deprecated announcement call (visible, at the foot of the window), typed text marked with its language, 1.5 line height.
4. **Mac app.**
   - Forms scroll. The lock keeps open sheets and typed text. Go › Back, the sidebar and Search ask before unsaved work is lost.
   - New `ios/Mac/MacRowKeys.swift`: for people who use the keyboard without VoiceOver, Tab in a list is built to reach the buttons inside the selected row (arrows move, Space or Return presses, Escape returns to the rows). This is checked by an automated test on GitHub's Mac, not yet by a person. With VoiceOver on it does nothing; VoiceOver reaches those buttons with its own keys, as before.
   - Every "discard what you typed?" question uses one alert with the same keys: Return or Escape keeps editing, Command-D discards, Command-S saves where the question offers it. Section titles are headings for VoiceOver.
   - An Actions menu, File › New items named after their buttons, a Text size setting (five steps to 175 percent, applied the next time the app opens), a selected row drawn in navy (its second line measured 9.8:1, where the system's was 1.73:1), website pages inside the app, the voice assistant, a "Today's sessions" widget and Siri and Shortcuts actions. `MAC-APP.md` lists every shortcut.
5. **Android: recording, reminders, shortcuts, widget.**
   - Session recording under the iPhone's rules: everyone's agreement confirmed each time, speech turned into text on the phone only, audio encrypted and kept on the phone for 30 days, never uploaded. It needs Android 13 with an on-device recogniser. One recording can be up to 6 hours; the app warns for the last ten minutes.
   - Reminders, launcher shortcuts, a Today widget (times and counts, no client names) and a hands-free voice screen. With a screen reader on, the microphone never opens by itself.
6. **Parity and the one offline rule.**
   - The iPhone and Mac gained what Android had on the client and track screens (the AI case briefing from a client's record among them). Android was brought level on the client record, the daily workspace, AT services, equipment and procurement. The website gained the quiz move buttons.
   - All apps keep the 30 most recently opened client records, and nothing older than 14 days. An offline entry still unsent after 30 days is removed.
7. **Sessions folder and time limits.**
   - The website keeps its sign-in sessions in its own folder (below). Before, some servers' own cleaners deleted session files after about 24 idle minutes, whatever "sign out after" said.
   - Sign-in code pages, emailed links and the administration code say how long they last. The website's code step lasts at most 15 minutes.
8. **Dates in full words in the apps.** The app API writes month and weekday names in full (`dates_in_full()` in `public/inc/core.php`, switched on only by `public/api.php`); the apps do the same for dates they build. Saved or sent text that is quoted keeps short words: Alerts rows, note subjects, emails, texts and documents.

**What an administrator must know before installing**
- **A new `sessions/` folder.** `cms_session_dir()` (`public/inc/core.php`) makes it inside the private folder, beside `uploads/`, readable by the web server's user only, with its own deny file. The web server must be able to create and write it.
  - To keep the server's own session storage, set `'session_files' => 'system'` in config.php (read in `public/inc/bootstrap.php`).
  - If the folder cannot be made or used, for any reason, the site falls back to the server's storage and writes one "Sessions:" line to the error log for each browser session. It never shows an error page.
  - It is used only where PHP keeps sessions in files. People signed in during the update are carried over once (for three days). Backups leave the folder out.
- **PHP's `dom` extension.** Administration from the apps needs it. Without it the website works as before, the apps get a clear refusal (501, "Administration in the app needs PHP's DOM extension…", `public/inc/api_admin.php`), and System health reports it. The installer (`dist/install.php`) refuses a new install without it; an existing site updates normally. `README.md` lists it.
- **The database migration.** Software update runs `mig_4.45.0.sql` (in `public/inc/migrations/` and `dist/migrations/`). It adds the three tables, sets the schema to 4.45.0 and is safe to run again. Until it has run, quiz pages say the upgrade is needed and the apps hide quizzes.
- **Customised email templates.** The five default templates with a private link (consent, release, document to sign, survey, report cover; English and Spanish, `public/inc/core.php`) now say "This link works through {expires}". A template customised before 4.45.0 has no such sentence until an administrator adds `{expires}` in Email templates.
- **Emailed administration codes** (`public/inc/api_admin.php`).
  - A code works for the "sign-in codes last" setting, and never longer than 10 minutes (`api_admin_code_minutes()`). The proof it gives lasts 10 minutes.
  - A code is emailed only after the right password. At most 12 an hour for one account; at the limit, a code that has not expired can still be used.
  - Five wrong codes in 15 minutes lock the step for 15 minutes. Test emails from the apps: 5 an hour.

**The audit rounds.** Each round had code reviews and accessibility reviews, then fixers, each writing a report (`.audit_work/release-4.45.0/r1` and `r2`, not in the repository). "Fixed" is what the fix summaries say; where the next round's review disagrees, it is said under the table.

Round 1 (nine reviews, 95 findings):

| Area (report) | High | Medium | Low | Fixed | Left |
|---|---|---|---|---|---|
| Server: administration from the apps (SA) | 0 | 4 | 7 | 11 | 0 |
| Server and website (SW) | 0 | 0 | 4 | 3 | 1: SW-4, owner decision |
| iPhone and Mac code (IC) | 0 | 3 | 6 | 9 | 0 |
| Android code (AC) | 1 | 1 | 14 | 16 | 0 |
| Website accessibility (WW) | 0 | 2 | 8 | 9 | 1: WW-8 was not a defect |
| iPhone accessibility (WI) | 0 | 3 | 8 | 10 | 1: WI8 judged not real |
| Mac accessibility (W) | 1 | 3 | 9 | 13 | 0 |
| Mac app read through its accessibility tree (MR) | 0 | 5 | 3 | 8 | 0 |
| Android accessibility (WA) | 0 | 3 | 10 | 13 | 0 |

- **The two high findings.** W1: on the Mac, Command-[ pressed twice went back under the "not saved yet" question and discarded what was typed; Back now belongs to the window in front. AC-1: on Android a form left while its save was running kept its draft, and saving the restored draft logged the hours or the note twice; the save and the draft now finish together.
- **Administration.** SA-1: the session carry-over showed an error page to everyone signed in where a host had switched `link()` off. SA-3: a save the page did not act on was answered "Done." SA-4: the no-proof list let a signed-in app alone change wording and terms that reach clients; it went from thirteen steps to eight.
- **The Mac's row buttons** (W2, MR5, the audit's MC5) got `MacRowKeys.swift`. Some findings overlap between the two Mac reports (MR4 and W5, MR5 and W2).
- **Where reports disagree.** The round 2 brief says round 1 found "3 high, 24 medium and about 66 low"; the nine reports add up to 2 high, 24 medium and 69 low. Round 2 found these "fixed" items not finished: AC-8 (partly, AR2-7), AC-1 (fixed, with new gaps AR2-2 to AR2-6), IC-2 (restore, IOS2-10), W2 (not proven with VoiceOver off, IOS2-1), W7 (partly), WI5 (partly, WI2-5), WI6 (new problem WI2-1), WA7 (partly). The Mac fixer called the widget version warning older than this work; round 2 showed it came from 4.45.0 (IOS2-2).

Round 2 (seven reviews, 64 findings). The website and Android accessibility reports both number their findings W2-1 onward; they are written "web W2-n" and "Android W2-n" here.

| Area (report) | High | Medium | Low | Fixed | Left |
|---|---|---|---|---|---|
| Server and website code (S2) | 0 | 0 | 8 | 8, and 2 older | 0 |
| iPhone and Mac code (IOS2) | 1 | 4 | 12 | 17, and 1 older | 0; IOS2-1 not proven |
| Android code (AR2) | 0 | 1 | 9 | 9 | 1: AR2-10 done in part |
| Website accessibility (web W2) | 0 | 2 | 3 | 5 | 0 |
| Android accessibility (Android W2) | 0 | 3 | 5 | 8 | 0 |
| iPhone accessibility (WI2) | 0 | 1 | 9 | 10, and 1 older | 0; the rest of WI2-4 is an owner decision |
| Mac accessibility (WM2) | 1 | 1 | 4 | 5, and 2 older | 1: WM2-4, a known limit |

- **IOS2-1 (high, not settled).** The Mac's Tab-into-a-row keys had never run with VoiceOver off, the one case they are for, and their "ask again" retry could not run. The retry now runs and the window makes rows publish their controls. The proof is an automated test on GitHub's Mac (see "Not checked").
- **AR2-1.** On Android 11 and later the recording's spoken notice probably never played, and staff were not told. The app now can find the phone's voice, records the notice as given only when it finished, and otherwise tells staff once to say it themselves.
- **Server.** S2-1: an emailed administration code was promised for up to 30 minutes and worked for 10. S2-3: "Put the previous files back" was not refused while an install was running; it now takes the updater's lock, on the website too.
- **Accessibility.** Web W2-1 and W2-2: quiz results ran the answer and the verdict together, and a refused "Save and assign" was one message tied to nothing. Android W2-1 to W2-3: the new status line was a silent stop on every screen, moved the screen under the finger, and could show another client's name on the signing screen handed to a client. Android W2-4: a message now stays until the next one, not for a fixed 12 seconds.
- **Website follow-up.** The two radio groups reported (web W2-3) left the same fault elsewhere: an error mark on every radio button, read again at each arrow press. Nine more groups in five files (`portal.php`, `survey.php`, `templates.php`, `followups.php`, `community_referral.php`) now use the one group pattern: the group carries the error, the message follows the legend, the buttons carry nothing. A check in `tests/accessibility.php` refuses an error mark on any radio button in `public/` (15 new checks there, 150 PASS).
- **iPhone (WI2-1 to WI2-10), all fixed in code.**
  - WI2-1: the "Quiz closed." notice takes VoiceOver once, not each time its row is drawn again.
  - WI2-2 and WI2-9: the app draws its bordered buttons itself, words on an opaque fill. Over twelve brand colours, light and dark, with and without Increase Contrast, the lowest ratio is 7.008:1 (calculated; the shape and padding need a sighted look).
  - WI2-10: every help sentence is in its control's name on every iOS and macOS the app runs on. This also ends round 1's W7 and the audit's IP19 and MC10; a test fails if a call is added without the control's name.
  - Also: Voice Control can say a control's short name (WI2-3); server-written help is drawn as well as said (WI2-4); Software update and the Administration list keep their place across the lock (WI2-5); a filter says its new count (WI2-6); VoiceOver lands on a neighbour after a draft quiz is deleted (WI2-7); a Spanish quiz title inside a button name carries its language (WI2-8).
- **Mac (WM2-0 to WM2-5).**
  - WM2-0 (high) is about this audit's own test programs, not the app: see "What happened on the owner's Mac". In the app, rows are made to publish their controls only while VoiceOver is off, so with VoiceOver on the app is what 4.44.1 was on this point.
  - The lock with a sheet open was hardened, by reading only: a hidden sheet is no longer an accessibility element, it gives up the keyboard, and the lock window takes the keyboard back at most three times in two seconds.
  - WM2-2: the "Leave without saving" question had different keys in the window and in a sheet. Now every such question on the Mac is one alert (41 sheet forms and ten other questions): Return or Escape keeps editing, Command-D discards, Command-S saves where offered. The alert's own sentence says so and adds no VoiceOver stop.
  - WM2-1, WM2-3, WM2-5: the guide no longer claims a test that had not run; Tab scrolls the row into view before the ring is drawn; three rows of the guide's table match the code.
  - Older, fixed: plain section titles ("Main", "More tools", "You" and the others) are now headings for VoiceOver, and two messages no longer say "tap" on the Mac.
  - Left: WM2-4 (macOS Zoom does not follow the ring), the owner decision on spoken-only help, and five confirmations without an app-given key (all under "Known limits" and "Owner decisions").

**Tests**
- **Website:** lint, the grouped suites, the main database suite (4,231 PASS), security, audit regression and staging scrub all passed locally on PHP 8.5. PHP 8.1 is checked by CI.
- **Android:** assembleDebug, 482 unit tests with 0 failures, lint with 0 errors, and bundleRelease built.
- **iPhone and Mac:** both targets compile with 0 warnings. `tests/ios_api_regression.py`: 1,061 PASS, with one check skipped locally (it runs only on GitHub's Mac, where it passed).

**Not checked**
- **Nothing was heard with real VoiceOver, TalkBack or JAWS.** Every accessibility result above comes from reading code, rendered HTML, a browser pane (website only, before 16:13), a test copy of the Mac app read through its accessibility tree (round 1 only) or unit tests.
- **No app was run on a device.** No iPhone, no Android phone or emulator. Nobody used the real Mac app by hand or pressed a key in it.
- **The Mac's Tab-into-row keys with VoiceOver off, by a person.** The automated test `tests/mac_rowkeys_probe` passed on GitHub's Mac (macOS 26, Xcode 26.6, VoiceOver off): 36 checks with the app launched and 36 with it not launched, in each of four runs on 2026-12-09. Nobody has pressed the keys in the real app.
- **Notarization** of the Mac app with the widget inside it.
- **A real software-update install or restore through the admin API**, with a signed package.
- **Session storage on the real server**: the new folder, the carry-over, a host that is not file-based.
- **The Microsoft proof path** (it needs a real tenant).
- **PHP 8.1 on this Mac.** Every local run was on PHP 8.5. PHP 8.1 is covered by CI (GitHub's Linux, PHP 8.1.34), which passed on the release commit. Getting there found three things:
  - Two faults in the tests themselves (a kept file-status answer that was stale on Linux; a local name Xcode 26 refuses). Both fixed.
  - One real difference. When a page runs out of memory, PHP 8.1 on Linux ends the whole process and runs nothing after it. The live server's PHP 8.1.35 does the same (asked on its command line; the web server's PHP was not asked). So in that one case the site cannot send its own "stopped part way, it may be half done" answer to an app, and the web server's error page goes out instead. A page stopped by the time limit or by any other fatal error is still answered properly on PHP 8.1 (tested).
  - The apps' answer to that: the iPhone and Mac apps already said the result is not known and did not send again. The Android app said "Nothing was saved", which could be untrue; it now says the same as the others (`AdminRules.outcome`, with a unit test).
- **Android:** whether the on-device recogniser accepts audio from a file, the spoken notice on Android 11 and later, and the short-service start on Android 14 and later.
- **The Mac lock with a sheet open, with VoiceOver.** It is the one place the app keeps an unseen window while VoiceOver runs. The owner should try it first: type in a note's sheet, let the app lock, unlock.
- **The new Mac alert for unsaved changes** was compiled, not tried in the running app.
- **The iPhone capture cover**, and the look of the iPhone's bordered buttons, which the app now draws itself.
- **Website zoom at 200% and 400% in round 2.** No browser was used after 16:13 on 2026-12-09.

**What happened on the owner's Mac during this work**
- The owner lost VoiceOver three times on 2026-12-09, at about 11:34, 13:35 and 16:13, and had to shut the Mac down each time. The owner's own view: VoiceOver and the whole audio system crashed.
- **The system log supports that for the 13:35 and 16:13 losses.**
  - VoiceOver kept running but lost its connection to the audio server: "there is no proxy object" at 13:33:35 and 16:11:34; at 16:12:02 "Failed to start audio queue … invalidating", with the audio server's "StartIOThread: no master engine info".
  - Before both, the audio server logged bursts of Bluetooth-audio errors ("RemoveDeviceClient: bad device ID": 212 from 13:31:39, 68 at 16:09:52) and audio overload messages (13:13 to 13:27, and 16:08:24). Heavy processor load can cause overloads like these.
  - The 11:34 loss could not be read from the log.
- **What this work contributed is not proven.** Two things it did are candidates:
  - Heavy builds and test runs in parallel: load that can starve the audio threads.
  - Helper test programs that made app objects and unseen windows while VoiceOver was running: a test copy of the Mac app driven through the accessibility API, small experiment programs, `tests/mac_rowkeys_probe`, and an AppKit program inside `tests/ios_api_regression.py`. No log evidence ties these to the audio failure. They should never have run there.
  - Other software was also running on the Mac at those times, outside this work.
- **What was changed.**
  - The two tests that create AppKit objects run only on GitHub's Mac (`GITHUB_ACTIONS` is "true" and VoiceOver is not running). Anywhere else they are skipped. The first guard, added at 16:17, could be passed (finding WM2-0); this one cannot be opened by another variable, and a test pins it.
  - The compiled experiment programs were deleted.
  - No program that creates windows or touches accessibility is run on the owner's Mac.
  - No simulator, emulator or browser automation is run there.

**Owner decisions in force** (defaults chosen during this work; the owner can change any of them)
- **Website and server**
  - SW-4: a progress report prints the latest and best quiz score, not the first.
  - The same answers checked again within one minute are not a new attempt.
  - WV-3: the password reset link stays at 30 minutes.
  - WS-12: no emailed code for accounts that use an authenticator; the page suggests a passkey.
  - WV-14: a voice reply shown as text still moves on with the timer; no Continue control.
  - WW-9: the website's code step stays at 15 minutes at most, though the setting allows 30.
  - Saving an office's details needs proof in the apps; emailed administration codes are 12 an hour.
  - Alerts rows and other saved text keep short month names, on the website and in the apps.
  - The AI business-associate confirmation (`ai_baa_confirmed`) is still enforced nowhere.
  - A brand colour under 7:1 is not refused at save (the site falls back to navy); no setting for the lock time; no undo for sent messages.
  - A copied quiz keeps its review ticks; the `quiz` AI feature is on by default.
  - The website keeps three plain "Save" buttons in Administration; the apps say "Save:" and the heading.
  - The referral form's check-box groups still mark each box, not the group.
- **iPhone and Mac**
  - IP10: the 2-minute lock, 14-day drafts and 30-day offline limit are stated, not adjustable.
  - IP21: "Snooze 2 weeks" has no undo, and a message sends on one tap.
  - IP17: bar titles of list screens do not grow with text size.
  - The recording consent text states the 6-hour limit.
  - About 90 switches and buttons, and three pickers, have help written by the app that is spoken in the control's name and not drawn (the design since 4.44.0). Drawing it adds a line under each.
  - The iPhone's bordered buttons are drawn by the app, in a shape of its own, so that their contrast does not depend on the system.
- **Mac**
  - The keys inside lists: Tab, arrows, Space or Return, Escape (first back to the rows, then cancel).
  - A text box in a list row is a Tab stop; Shift-Tab from a list is the system's own.
  - The row keys are off while VoiceOver runs.
  - The selected row is navy with white text; the sidebar keeps the Mac's highlight.
  - File › New items carry their buttons' words; section titles are plain words that scale.
  - MC15: no Find inside a text box, because Command-F is the app's Search.
  - The keys of the unsaved-changes alert: Return or Escape keeps editing, Command-D discards, Command-S saves.
- **Android**
  - Announcements are also visible, on a status line at the foot of the window, until the next message.
  - Hands-free with replies read by the screen reader waits for the microphone button.
  - "Check in now" and "Send by email" ask first. Dates show the full month, so some rows are longer.
  - After an ended session no new draft is kept until the same account signs in again.
  - Offline entries are still kept for an account that signed out (the 4.29.0 rule).
  - When the phone could not say the recording notice, the note records that it was not given.
  - Cancel and Discard leave a retry key, with no text, for up to 14 days after a send with an unknown result.
  - Four forms keep their retry key in memory only (goal progress, expense, complete session, AI summary note).
  - The recording service also declares the `shortService` type, used only to stop a start that cannot record.

**Known limits left for later**
- **Recording past 6 hours on one note** needs a server change; the apps say to save the note and record again in a new one.
- **Short month names** stay in saved and sent text (above), and in Administration's Text messages list and cron log lines.
- **WM2-4: the Mac's ring is not the keyboard focus,** so macOS Zoom set to follow the focus does not follow it. The fix is an accessibility notification that could not be tried with Zoom, so it was not added. `MAC-APP.md` says what to do instead.
- **Five Mac confirmations of an action** keep the system's dialog, and their destructive button has no key given by the app: "Discard this offline entry?", "Stop recording?", "Read the section again?", replacing typed text with a template, and opening another letter over the one typed. ("Survey answers by phone", the one form whose Cancel closed with what was typed, now asks "Discard these survey answers?" through the shared question, on the iPhone and the Mac.)
- **Under the Mac lock a hidden sheet is still a window on screen,** fully transparent. Taking it off screen was not done without being able to try it.
- **Server:** a request of the old code that was already waiting for its session file at the update can lose its last write (S2-4); two quizzes recording the same client's skill at the same instant are not put in order (S2-6); six or more passwords sent at the same instant are all refused untested.
- **Android:** some privacy promises are still tested by searching the source text, and there are no screen tests (AR2-10); a failed spoken notice is known up to 6 seconds after the recording starts; the status line can sit behind the keyboard.
- **Website:** JAWS may not speak a radio group's message when the summary link lands on its first button (it has been heard in the summary); the staff training questions give one message not tied to a question; pressing "Save and assign" twice shows a wrong second message.
- **Administration on the iPhone and Mac** does not carry a field's language, disabled options or input patterns from the website's pages.
- **Housekeeping:** scratch databases left by builders and reviewers (`cms_secrev`, `cms_iq445`, `cms_android_test`, the `cms_rh*` copies).

**Files.** 333 files besides this note: 258 changed and 75 new (`git status --short`; `git diff --stat HEAD` counts 323, with 39,390 lines added and 2,668 removed, and leaves out the 10 files git does not track yet).
- **Website, 125 under `public/`.** New: `quiz_edit.php`, `portal_quiz.php`, `inc/client_quizzes.php`, `inc/api_445.php`, `inc/api_admin.php`, `inc/api_admin_policy.php`, `inc/headless.php`, `inc/migrations/mig_4.45.0.sql`.
- **iPhone and Mac, 74 under `ios/`.** New: `Sources/AdminAPI.swift`, `AdminModel.swift`, `AdminViews.swift`, `AdminUpdateView.swift`, `ClientQuizzes.swift`, `ScreenSheets.swift`, `CaptureCover.swift`, `Parity445Clients.swift`, `Parity445I2.swift`; `Mac/MacRowKeys.swift`, `MacAlertKeys.swift`, `MacTextSize.swift`, `MacWebView.swift`, `MacCaptureProtection.swift`; `MacWidget/Info.plist` and its entitlements.
- **Android, 102 under `android/`.** New: `Recording.kt`, `RecordingService.kt`, `OnDeviceTranscriber.kt`, `Reminders.kt`, `TodayWidget.kt`, `OfflineEntries.kt`, `AdminModel.kt`; in `ui/`: `Aaa.kt`, `AdminScreens.kt`, `AdminUpdateScreen.kt`, `ClientQuizzes.kt`, `Drafts.kt`, `PhotoPick.kt`, `RecordingScreens.kt`, `RemindersUi.kt`, `VoiceRules.kt`, `Parity445.kt`, `Parity445A1.kt` to `A3.kt`; 11 resource files (shortcut and notification icons, the two widget layouts, `strings.xml`); 12 test files `V445*Test.kt`.
- **Tests, 21 under `tests/`.** New: `v445_cases.php`, `v445_admin_cases.php`, `v445_quiz_cases.php`, `v445_quiz_portal_cases.php`, `mac_rowkeys_probe/Probe.swift` and `run.sh`.
- **Other:** `dist/` (4, with the new `migrations/mig_4.45.0.sql`), `cron/` (2), `.github/workflows/ci.yml`, `README.md`, `MAC-APP.md`, `ACCESSIBILITY-CONFORMANCE-REPORT.md`, and `WCAG-AAA-AUDIT-2026-12-08.md` (new).
- The update and install packages take their files from git at the tag, so the files git does not track yet (eight under `public/`, the `dist` migration, the audit and this note) must be committed first.

**Rollback.** Reinstall the 4.44.1 apps from the v4.44.1 tag. On the website, the install keeps the 4.44.1 files it replaced in `backup-4.44.1-to-4.45.0-<date>.zip` in the private `updates` folder. "Put the previous files back" in Administration, Software update is offered only while an install was cut off part way; after an install that finished there is no button, and going back means unpacking that backup over the site by hand (and deleting the files the update added, listed in the backup's `added.json`). The updater backs up files only, so keep a database backup from the same day. The migration only adds three tables and is safe to leave; 4.44.1 does not read them. The `sessions/` folder can stay; the older code does not use it, so people sign in again.

**Published (2026-12-09).** Tag `v4.45.0` is commit `a6754a1`. CI passed on that commit in all three jobs (PHP 8.1 with MariaDB; the iPhone and Mac builds on Xcode 26 with the Mac row-keys test; Android build, unit tests and lint). GitHub release v4.45.0 is published as the latest, with `cms-update-4.45.0.zip` (378 files, SHA-256 `bf5f76de…3d6217`), its signature and `cms_dist-4.45.0.tar.gz`.
- Both packages were unpacked and scanned, inner archives included: no private file and no organisation's name in 1,427 files.
- Rehearsal on a copy made like the live site (files 4.44.1, database schema 4.42.0, made-up data): download, install over HTTP as an administrator, every packaged file on disk as packaged, sign-in, the pages, the app API with a token issued before the update, sessions carried over, a restore after a cut-off install and a second install. 115 of 115 checks passed (PHP 8.5 locally).

**Deployed to the live site (2026-12-09, 19:52 Central).** The owner asked for the install to be done for them.
- **Before:** the live site's 363 website files and 9 scheduled-job files were compared with tag v4.44.1 by SHA-256. All equal, except the files a site owns and an update keeps (`.htaccess`, three icons, `updates.json`, the host's `php.ini`). Database schema 4.42.0, 105 tables.
- **Backup first, verified:** a fresh database dump (105 tables, ended "Dump completed", gzip test passed) and archives of the website and scheduled-job folders, in a `deploy-4.45.0-<date>` folder in the private folder.
- **How:** the site's own updater, run from the server's command line instead of the Install button (the assistant cannot sign in to the website). The same functions in the same order as `update.php`: `updater_latest()`, `updater_download()` with the signature check against the built-in public key, `updater_inspect()`, `updater_apply()`. No test hook was set. The same script was first run on the rehearsal copy with the real download from GitHub (8 of 8 checks afterwards).
- **The updater's report:** the 4.44.1 files were copied to `backup-4.44.1-to-4.45.0-20261209-195224.zip` in the private `updates` folder; database changes for 4.45.0 applied; 127 files replaced, including the scheduled jobs; the site's own `.htaccess` kept.
- **After, checked:** every packaged file on the server equals the package by SHA-256 (the three site icons are kept as the site's own); no temporary file and no in-progress marker; schema 4.45.0, 108 tables, the three quiz tables there; the 120 changed PHP files pass `php -l` on the server's PHP 8.1.35; `login.php`, `community_referral.php`, `privacy.php`, `portal.php` and `updates.json` answer 200 with no PHP error text, and `api.php?action=me` answers JSON 401 without a token; the new `sessions/` folder exists (0700, with its deny file) and is in use; the PHP error log has no new line.
- **The audit log** has the updater's own two rows (`update.download`, `update.apply`) under the owner's account, and a third (`update.cli`) saying the install was run from the command line by the assistant at the owner's request.
- **Not checked on live:** any page behind sign-in (the assistant does not sign in). The rehearsal covered those pages on the copy.
- **To go back:** unpack that backup zip over the website and scheduled-job folders and delete the files listed in its `added.json`. The 4.44.1 files work with the 4.45.0 database (rehearsed).
