# WCAG 2.2 AAA audit — website, iPhone, Mac and Android apps

December 8, 2026. Audited at version 4.44.1.

## Status after release 4.45.0 (December 9, 2026)

Release 4.45.0 answers this audit. Of the 90 findings, 74 were found fixed by a review, 4 more are reported fixed by the last fix round, which no review has read, and 12 are left. The lists below come from that release's fix summaries and from its two review rounds. "Fixed" means a reviewer read the code that does it. `DEPLOYMENT-4.45.0.md` has the detail.

**Website (32 findings, WV-1 to WV-16 and WS-1 to WS-16): 27 fixed.** Remaining:
- WV-3, partly: the password reset link is still fixed at 30 minutes (owner decision). The conformance report now states 2.2.3 as partially supported.
- WV-14, partly: a voice reply shown as text still moves on with the timer (owner decision).
- WS-12, partly: the page suggests a passkey; there is still no emailed code for accounts that use an authenticator (owner decision).
- WV-15, no change: a browser limit.
- WS-16, no change needed.
- Not re-verified in round 2: the 26 findings round 1 verified as fixed were not each read again (WS-11 was, and is now fixed).

**iPhone app (22 findings, IP1 to IP22): 17 fixed** (IP1 to IP7, IP9, IP11 to IP16, IP18, IP20, IP22). Remaining:
- IP8, reported fixed, not reviewed: the app now draws its bordered buttons itself, and the lowest calculated ratio is 7.008:1 in light and dark, with and without Increase Contrast. Nothing was seen on a screen.
- IP10, partly: the 2-minute lock, 14-day drafts and 30-day offline limit are now stated, not adjustable (owner decision).
- IP17, partly: the title grows in form sheets only; bar titles of list screens do not (owner decision).
- IP19, reported fixed, not reviewed: the round 2 review found 13 controls whose help was still a VoiceOver hint on iOS 16 and 17. The last fix round put every help sentence in its control's name, and a test fails if one is added without it.
- IP21, not fixed: an undo for "Snooze 2 weeks" needs a server operation that does not exist, and a message still sends on one tap (owner decision).
- Not re-verified in round 2 (round 1 found them fixed): IP4, IP6, IP13, IP14, IP15, IP18, IP20, IP22.

**Mac app (16 findings, MC1 to MC16): 12 fixed** (MC1 to MC4, MC7 to MC9, MC11 to MC14, MC16; MC13 at the larger Text size steps; MC14 not heard). The last fix round added to three of them, unreviewed: one alert with the same keys for every unsaved-changes question (MC4), every plain section title a heading (MC11), and two iPhone words left on the Mac corrected (MC16). Remaining:
- MC5, code complete, not proven: Tab into a row's buttons has never run with VoiceOver off, the one case it is for. An automated test on GitHub's Mac is the only check, and it has not run yet. With VoiceOver on, VoiceOver's own keys reach the buttons.
- MC6, fixed in code except the Area pop-up, which is a row control and rests on MC5.
- MC10, reported fixed, not reviewed: the round 2 review found 17 call sites whose help was still a hint on macOS 14. Fixed with IP19.
- MC15, partly: Speech and Transformations are back in the Edit menu; Find inside a text box is not, because Command-F is the app's Search (owner decision).
- Not re-verified by the round 2 reviewer (round 1 found them fixed; the round 2 fixer re-read them): MC8, MC14, MC16.

**Android app (20 findings, AN1 to AN20): 18 fixed.** Remaining:
- AN11, reported fixed, not reviewed: at the round 2 review the warning before the 6-hour recording limit was on screen for 12 seconds only. It now stays on the recording panel for the last ten minutes.
- AN14, partly: the saved note subject ("Session on Oct 20") and saved or sent text the app quotes keep short month names, on purpose.
- AN20 is fixed, but the status line that replaced the old announcement call brought five new problems. The round 2 fix summary reports them fixed; no review has read those fixes.
- Not re-verified by the round 2 reviewer (round 1 found them fixed; the round 2 fixer re-read them): AN1, AN12, AN18.

**Two further rounds of review followed, each with its own findings.**
- Round 1 accessibility reviews: 55 findings (1 high, 16 medium, 38 low). Website 10, iPhone 11, Mac 13 and 8 more from reading a running test copy's accessibility tree, Android 13.
- Round 2 accessibility reviews: 29 findings (1 high, 7 medium, 21 low). Website 5, iPhone 10, Mac 6, Android 8. The high one is about the audit's own test programs on the owner's Mac, not the app. The fix summaries report 28 fixed; one is left as a known limit (on the Mac, macOS Zoom does not follow the ring round a row's buttons). No review has read the round 2 fixes.
- A website follow-up moved nine more radio groups to the pattern where the group, not each button, carries the error.
- The code reviews of the same rounds found 40 and 35 more (1 high each).

Nothing in 4.45.0 was heard with a real screen reader (VoiceOver, TalkBack or JAWS), and no app was run on a device. The verdict below describes 4.44.1, not 4.45.0.

## Verdict

**No part of the system meets WCAG 2.2 AAA today, and the Mac app does not yet meet AA.** The website, iPhone app and Android app are close to AA with a small number of AA failures each. Most AAA criteria already pass on the website and the phone apps. The Mac app has the most serious problems, and they affect everyone, not only screen reader users.

90 findings in all: 7 high, 23 medium, 60 low.

| Part | Findings | High | Medium | Where it stands |
|---|---|---|---|---|
| Mac app | 16 | 6 | 4 | Below AA. Fix first. |
| Android app | 20 | 1 | 5 | Near AA; contrast and target sizes already at AAA. |
| iPhone app | 22 | 0 | 4 | Near AA; breaks the "nothing rotor-only" rule. |
| Website: look and timing | 16 | 0 | 5 | AA with 2 failures; contrast at AAA (110 colour pairs, lowest 7.07:1). |
| Website: structure and language | 16 | 0 | 5 | AA base strong; naming and confirmation gaps. |


## How this was done, and its limits

- Five auditors each read the code for one part against every AAA criterion, and reported any A or AA failure they met.
- Colour contrast was computed from the real colour values. Target sizes, timeouts and confirmation prompts were traced to file and line.
- **This was a code audit.** Nothing was tested with a person using VoiceOver, JAWS, NVDA or TalkBack. Findings marked "likely" or "unverified" rest on reading the code.
- One Mac finding was then checked in the running Mac app and confirmed (MC3, below). One was not reproduced (MC11: "Documents" does read as a heading once the section has loaded).
- Not covered: the Spanish pages, real-device checks at the largest text sizes, and the inside of the Mac call-capture code. Each section lists what it did not cover.

## What to fix first

### 1. Mac app: work is lost and forms are cut off (high)
- **MC1. The 2-minute lock throws away what you typed.** Locking closes any open sheet. About 90 forms lose their text with no warning; six keep a draft. Verified in code.
- **MC3. Long forms are cut off.** Mac forms do not scroll. Confirmed in the running app: New Client is 949 points tall on a 982-point screen and starts 85 points down, so the bottom of the form is off the screen. VoiceOver can still reach those fields; a sighted or low-vision user cannot see them.
- **MC2. Return saves the form from inside a multi-line box**, including the case note body. Likely; needs a keyboard check.
- **MC4. Go › Back, Command-1 to 5 and the sidebar discard unsaved work without asking**, and the sidebar changes section on every arrow or VoiceOver move.
- **MC5. Buttons inside list rows may not be reachable with Tab**, and have no menu or shortcut. Unverified; needs a keyboard check.
- **MC6. Pickers inside sheets probably have no search field**, and one pushed picker has no way back.

### 2. Unsaved work and unconfirmed actions, on every platform
- Android: AN1 (high) Discard deletes an unsent offline note, and a kept signature, with no confirmation. AN3: a tap outside any of 28 form dialogs, or Back, discards typed text.
- iPhone: IP15 six forms discard without asking. IP21 messages send and alerts snooze with no undo.
- Website: WS-7 one-press actions with no confirmation, including the portal's "Confirm this time" with the first time already chosen. WS-6: 14 confirmations say "this student" or "this skill" and do not name the item.

### 3. Things only a screen reader gesture can reach
- iPhone IP1: with VoiceOver on, about 20 kinds of row hide Edit, Delete, Cancel and Snooze in the Actions rotor. The Mac was fixed in 4.44.0; the iPhone was not.
- iPhone IP5: 48 lists refresh only by pulling down. IP6: "Open client record" on Portal requests has no visible control.
- Help text is still in hints: about 50 on the Mac (MC10) and 71 on the iPhone (IP19).

### 4. Contrast and focus (AA failures)
- iPhone IP2: about 28 red destructive buttons are 3.55:1 on white. IP3: "Mark submitted" in dark mode is 1.48:1. IP4: five fields have only a placeholder for a label, at 1.73:1.
- Android AN2: keyboard focus is a 10% tint, 1.23:1, and invisible on titles and the error summary. AN5: error text in light dialogs is 5.83 to 6.65:1.
- Website WV-1: a hovered link on an equipment label in dark theme is 1.38:1; a hovered skip link is navy on navy.
- Mac MC12: small red text is 6.3 to 6.9:1.

### 5. Time limits that are not stated
- Website WV-2 (AA): the verification step has a fixed 15-minute limit the page never states, and the hint can promise 30.
- WV-6: consent, release, signing and survey emails never say when the link expires.
- iPhone IP10 and IP11, Android AN11: the fixed 2-minute lock, the 6-hour recording limit and session length are not stated or adjustable.
- A server check is needed: on Debian or Ubuntu the system may end idle sessions after about 24 minutes whatever the site's setting says.

### 6. Names and words
- Website WS-1: one page has two or three names ("Notifications" opens "Alerts"; "Intake progress" is also "Pipeline").
- WS-2: about 12 record pages leave the client out of the page title.
- WS-3: "AT" is read as the word "at" in about 150 places. WS-4: HIPAA, 2FA and others are missing from the glossary.
- Mac MC7: there is no way to make text larger.

## AAA criteria that cannot be fully met

- **2.2.3 No timing.** The security time limits (idle sign-out, code and link expiry, lockouts, the app lock) are deliberate. The aim should be 2.2.6: say each limit up front and keep the data.
- **1.4.8 Visual presentation** on native apps depends on the system; the Mac app has no text-size control at all.
- **2.5.5 Target size 44** fails by design on the Mac, where standard controls are 22 to 28 points.
- **1.2.6 to 1.2.9** do not apply: there is no prerecorded video or published audio. Session recordings are staff working files with a transcript.

## What already passes

- Website: contrast at 7:1 across light, dark and four palettes; no select that submits or navigates; no new tab without a warning; no unnamed input; every table has a caption and scope; client-facing text reads at grade 2 to 6; animations respect reduced motion; focus is never hidden.
- iPhone: custom colours at 7:1 almost everywhere; typed data survives the lock and session expiry; deletes are confirmed; signing has a typed alternative.
- Android: every target is 48dp or more; all computed colour pairs but one are 7:1; errors are tied to fields; every dialog with client data goes through the lock-aware helper.
- Mac: the 4.44.1 fixes hold in code. No list opens on selection, pushed screens get their router, and no action is in the actions menu only.

## Suggested order of work

1. **Mac, release 4.45.0:** MC1, MC3, MC4, MC2, then keyboard checks for MC5 and MC6. Add a text size setting (MC7).
2. **All platforms:** ask before discarding typed work; confirm or offer undo on every delete and send; name the item in every confirmation.
3. **iPhone:** show row buttons with VoiceOver on (IP1), add a Refresh button (IP5), fix the red buttons and placeholders (IP2, IP3, IP4).
4. **Android:** a visible focus ring (AN2), confirm Discard (AN1), keep dialog text (AN3).
5. **Website:** state every time limit and link expiry (WV-2, WV-6), one name per page (WS-1), client name in titles (WS-2), fix the hover colours (WV-1), installer errors (WS-8).
6. **Then test with people:** VoiceOver on Mac and iPhone, TalkBack, JAWS and NVDA, on real devices.

The full findings follow, one section per part, with file and line, evidence and the smallest fix for each.

---

## Mac app — WCAG 2.2 AAA audit

Auditor MAC. Version 4.44.1 (build 76). Code read only: nothing was built, run or changed. Paths are under `ios/`.

"Verified" means traced to the code and certain from the code alone. "Likely" means the code is traced, but the outcome depends on how SwiftUI/AppKit behaves on macOS 14 and was not run. "Unverified" means a risk seen in code that needs a device to confirm.

### Coverage

Read in full: `Mac/MacApp.swift`, `Mac/MacAppLock.swift`, `Mac/MacRecording.swift`, `Sources/MacNavigation.swift`, `Sources/PlatformCompat.swift`, `Sources/AccessibilityHelpers.swift`, `Sources/SignatureView.swift` (pad and sheet), `Mac/Info.plist`, the Mac target in `project.yml`, `DEPLOYMENT-4.44.1.md`.

Read in part: `Sources/CaseManagementApp.swift` (RootView, lock screen, SignedInBehaviour, ErrorBanner, announce helpers), `Sources/ClientsView.swift` (client list, client record lines 536-935, note editor fields and toolbar), `Sources/ClientEditSheet.swift` (ErrorFocusForm, ErrorFocusing, CaptionedField, CustomFieldEditor), `Sources/DocumentsToSign.swift` (list rows), `Sources/DocumentsAndHomework.swift` (Documents section), `Sources/BookingsView.swift` (client chooser), `Sources/TrackDetailView.swift` (Add goal, goal templates), `Sources/SessionRecording.swift` (player, limits), `Sources/AccountView.swift`, `Sources/WaitlistView.swift`, `Sources/EquipmentView.swift`, `Sources/TrainingView.swift` (row patterns), the colour assets (`Sources/Assets.xcassets/*.colorset`) and `Color` definitions in `Sources/API.swift:2735-2766`.

Swept by search across all of `Sources/*.swift` and `Mac/*.swift`: every `NavigationLink`, `navigationDestination(`, `List(selection:`, `OpeningList`, `OpenRow`, `contextMenu`, `swipeActions`, `accessibilityAction(s)`, `accessibilityHint`, `keyboardShortcut`, toolbar placement, `.searchable`, `.help(`, `formStyle`, `focusable`, `onKeyPress`/`onDeleteCommand`/`onExitCommand`, timers, animations, `onValueChange` handlers that load or navigate, section headers, file/share/Quick Look APIs.

Not covered: `Mac/MacCallCapture.swift` (audio capture internals), `Sources/VoiceAssistant.swift` beyond its Mac branches, `ScheduleView`, `ReferralsView`, `InvoicesView`, `MessagesView`, `AIToolsView`, `ATServicesView`, `ProcurementView`, `ProgramsView`, `ContractsView`, `IncidentsView`, `TasksView`, `NotificationsView`, `LoginView` beyond its Mac branches (pattern-searched only, not read line by line). What is said when a recording hits its 6-hour limit was not traced. No real VoiceOver, keyboard, Voice Control, Switch Control or Zoom session was run.

Checks of the 4.44.1 claims, by reading the code:
- No `.navigationDestination(` outside `MacNavigation.swift`: confirmed.
- `List(selection:)` exists only in `OpeningList` (MacNavigation.swift:154) and the sidebar (MacApp.swift:560). `OpeningList` opens only through `primaryAction` (Return, double-click) and the row's press action; nothing acts on selection change. Confirmed.
- No `onChange(of: selection)` that navigates inside a list: confirmed. The sidebar is the exception (MC4).
- `NavigationLink` left on the Mac: AccountView.swift:417, 759, 764; AuthorizationsView.swift:153; TrackDetailView.swift:1421; DashboardView.swift:133, 180; VoiceAssistant.swift:1051. None is a row of a `List` on the Mac (they sit in a `Form`, a `LazyVStack` or a `ScrollView`), so none should open on selection. They do cause MC8.
- 54 `OpenRow` uses checked for controls nested inside the combined row: none found. No information or control is lost by the combine. The track row's progress bar has its own label and value (CaseManagementApp.swift:1228-1230), which `.combine` keeps.
- `OpenRow` is `.combine` plus `.isButton` plus a default action, so it should be an AXButton with AXPress, not AXUnknown. Rows built with `macRowSummary` are static text with their buttons beside them; where they also carry `accessibilityActions`, each action has a visible button too (DocumentsToSign.swift:147-175, WaitlistView.swift:104-112, ClientsView.swift:806-834). No Mac action was found that exists only in the actions menu.

### Findings

#### MC1. The 2-minute lock closes any open sheet and throws away what was typed in it   [SC 2.2.5 AAA, 2.2.6 AAA, 3.3.6 AAA; also 2.2.1 A] [Severity: high] [Confidence: verified]
- Where: `Mac/MacAppLock.swift:388-399` (`putAwayOtherWindows` ends every sheet and adds to `closedWindows`), `Sources/CaseManagementApp.swift:147` (`MacMainView().id(api.userId).id(lock.closedWindows)` rebuilds the whole window), `Mac/MacAppLock.swift:61` (`graceSeconds = 120`, fixed).
- What a user meets: nearly all data entry is in sheets (New client, Edit client, New session, Report incident, Upload document, about 90 forms). If the person spends 2 minutes in another app (Zoom, Mail, a browser, a PDF they are copying from) with a sheet open, the app locks, the sheet is closed, and after unlocking the form and everything typed are gone, along with every pushed screen. Nothing says so. A blind user working between two apps hits this constantly.
- Evidence: the file's own header says "a lock that closes one also builds the window afresh (closedWindows), which loses the open screens as before 4.44.0". Only six forms keep a draft (`saveDraft()` in the note editor, consent request, Log hours, follow-up, task, waitlist: ClientsView.swift:1905-1914, 2988; LogHoursView.swift:179-190; FollowupsView.swift:365-368; TasksView.swift:607-609; WaitlistView.swift:252-254). Even those are closed silently and must be found and reopened. The 2 minutes cannot be changed or extended, and no warning comes before the lock. Account settings only says the app "locks … after 2 minutes away" (AccountView.swift:741), not that sheets are lost.
- Fix: keep sheets alive under the lock instead of ending them. Either show the lock in its own window above everything (as the iPhone does), or hide the sheet windows (`alphaValue = 0`, `ignoresMouseEvents`, content disabled and hidden from accessibility) and restore them on unlock, so `closedWindows` is never needed. Until then: do not lock while a sheet has unsaved changes without first saying so; announce after unlock "The form you had open was closed. What you typed was not saved." Offer a lock time setting (2, 5, 15 minutes). Effort M to L.

#### MC2. Return in a multi-line text field saves the form   [SC 3.2.2 A, 3.3.4 AA, 3.3.6 AAA] [Severity: high] [Confidence: likely]
- Where: the case note body `ClientsView.swift:1746` (Narrative) and `ClientsView.swift:1763` (Note), with Save as the default button at `ClientsView.swift:1894-1897`. Also `ClientsView.swift:1734, 1800, 2735`; `ClientEditSheet.swift:1353` (`CaptionedField` with `lines:`, used 26 times); `ClientEditSheet.swift:1623`; `IncidentsView.swift:306`; `ATServicesView.swift:972`; `AIToolsView.swift:260, 578, 615`. In all, 20 `TextField(… axis: .vertical)` and 26 multi-line `CaptionedField` uses, most in sheets whose Save/Add/Log is `.confirmationAction` (47 of those).
- What a user meets: writing a case note, the person presses Return to start a new paragraph and the note is saved (or the form answers with an error for a field not yet filled). A VoiceOver user gets no warning that Return means Save here.
- Evidence: the app's own comment at `AIToolsView.swift:1024-1026`: "A multi-line text field there lets Return press the sheet's default button, so starting a new paragraph would save the form". 4.44.0 moved only `LongTextBox` (10 uses) to `TextEditor`; the fields above were left.
- Fix: use `LongTextBox` (a `TextEditor`) for every multi-line field on the Mac, the case note first. Effort S to M. Keep the label on the editor (`LongTextBox` callers add `.accessibilityLabel`). Note for the owner: in a `TextEditor`, Tab types a tab and Control-Tab leaves the box; say so in the label once ("Note, required. Control-Tab leaves the box") or make Tab move on.

#### MC3. Forms on the Mac do not scroll, so long forms are cut off   [SC 1.4.10 AA, 2.4.11 AA, 2.4.12 AAA, 1.4.4 AA] [Severity: high] [Confidence: likely]
- Where: `Sources/ClientEditSheet.swift:1522-1536` (`ErrorFocusForm`, the base of about 90 forms) and the 7 other `Form {` uses (AIToolsView.swift:530, 574, 679, 730, 814; DashboardView.swift:930; FollowupsView.swift:299). No `formStyle` is set anywhere in `Sources` or `Mac`, and the form is wrapped in a `ScrollViewReader` but no `ScrollView`.
- What a user meets: on macOS a `Form` with no style is the "columns" style, which Apple documents as non-scrolling. A form taller than its sheet or window (New client, Edit client, Edit track, the note editor, Account settings, which is a root screen) cannot be scrolled: lower fields and messages are off the edge. A sighted, low-vision or Zoom user cannot see or click them. VoiceOver can still walk to them because they are in the accessibility tree, which is why the 4.44.1 check of the tree did not show it.
- Evidence: `Form { … }` at ClientEditSheet.swift:1523 with only `ReadablePickers` and `ErrorFocusing` applied. `proxy.scrollTo(…)` (ClientEditSheet.swift:1568-1569, 1581) needs a scroll view, so "scroll the error into view" does nothing on the Mac either. Sheets set no size (only three `.frame(minWidth:` calls exist in the shared code).
- Fix: in `ErrorFocusForm` add `.formStyle(.grouped)` on the Mac (it scrolls, and `ScrollViewReader` then works), and give sheets a sensible size (`.frame(minWidth: 520, idealHeight: 640)`). Do the same for the 7 plain `Form`s. Effort S, then check every form by eye. Related: `CaptionedField` draws its own caption above the field, and a columns form also draws the field's title beside it, so labels may show twice; the grouped style needs the same look.

#### MC4. Go › Back, the Go menu and the sidebar discard unsaved work on a pushed screen without asking; the sidebar changes section on every arrow   [SC 3.3.4 AA, 3.3.6 AAA, 3.2.5 AAA] [Severity: high] [Confidence: verified]
- Where: `Mac/MacApp.swift:115-117` (Back runs `MacBack.shared.back()`, disabled only when locked or the path is empty), `Mac/MacApp.swift:53` and `:446-448` (section commands wait only for `sheetOpen`), `Mac/MacApp.swift:370-372` (`.id(selection ?? .dashboard)` rebuilds the detail on every selection change), `Mac/MacApp.swift:560` (`List(selection: $selection)`).
- What a user meets: (a) Two pushed screens hide the Back button and ask "your changes are not saved" when there are unsaved edits (`AccommodationsView.swift:221-237`, `CompetencyView.swift:104-118`). Command-[ , Command-1 to 5, the Go menu and the sidebar all skip that question and drop the edits. Any other pushed screen with typed text is dropped the same way. (b) In the sidebar, each arrow key (and each VoiceOver move, since table selection follows the VoiceOver cursor) switches section: the screen on the right is destroyed and rebuilt, its loads run, the window title changes, and an open client record three levels deep is gone. Moving from Clients down to Tasks passes through and loads every section in between.
- Evidence: `MacBack.back()` is `routers.last?.router.back()` (MacNavigation.swift:256) with no check. `canSwitch` is `ready && !window.sheetOpen` (MacApp.swift:53).
- Fix: (a) let a screen register "has unsaved changes" with `MacBack` (as `macNewCommand` registers New); Back, section commands and sidebar changes then ask first, through the screen's own dialog. Effort M. (b) Make the sidebar select on arrow and open on Return/VO-Space/click, as `OpeningList` does for rows (keep a separate "shown" section from the "selected" row), or at least keep each section's stack alive instead of `.id(selection)`. Effort M. This matches the owner's rule that nothing changes on focus.

#### MC5. Buttons inside list rows may not be reachable from the keyboard, and have no other keyboard route   [SC 2.1.1 A, 2.1.3 AAA] [Severity: high] [Confidence: unverified]
- Where: every Mac list whose rows hold buttons or menus. Examples: the client record (`ClientsView.swift:541`, one table holding Email a new portal link :644, Record withdrawn :680, Request a release :688, the privacy picker :698, Edit note :815, Add addendum :825, Load older notes :854); documents (`DocumentsAndHomework.swift:182-220`: open, Sharing menu, Move to the trash); documents to sign (`DocumentsToSign.swift:84-175`); the client chooser used by New session, New booking, Loan out, New task and others (`BookingsView.swift:550-581`, rows are plain Buttons in a `List`). 34 plain `List`s and 27 `OpeningList`s in all.
- What a user meets: on the Mac a List is a table. Tab normally skips controls inside table rows, also with System Settings › Keyboard › Keyboard navigation on. In an `OpeningList` the arrow keys stop only on `OpenRow` rows; in a plain `List` they stop on nothing. So a keyboard-only user who does not run VoiceOver or the Accessibility Full Keyboard Access feature may be unable to edit a note, trash a document, withdraw a release, or choose a client for a new session. VoiceOver and Full Keyboard Access (which walk the accessibility tree) do reach them.
- Evidence: there is no other route in the code. No `onDeleteCommand`, `onKeyPress`, `onMoveCommand` or `focusable` anywhere in `Sources` (the only `focusable()` is the Unlock button, MacAppLock.swift:508). Row context menus exist in 4 places only (DocumentsAndHomework.swift:201, DocumentsToSign.swift:102, 147, TrackDetailView.swift:727, 781). The menu bar has no item for any row action.
- Fix: test first with Tab, Keyboard navigation on and off. If rows' buttons are skipped: (1) make the client chooser an `OpeningList` (arrow to a client, Return chooses); (2) give every row with actions a context menu with the same actions, and a menu-bar "Row" or "Actions" menu that mirrors the selected row's actions, so each has a named command and can have a shortcut; (3) make action rows selectable so arrows stop on them. Effort M to L. This fits the owner's rule "on the Mac everything reachable from the keyboard".

#### MC6. Pickers shown in a sheet: the search field is probably missing, and a pushed picker has no way back   [SC 2.1.2 A, 2.4.5 AA, 3.2.3 AA] [Severity: high] [Confidence: likely]
- Where: `BookingsView.swift:455-470` with `.searchable` at `:558` (client chooser in a Mac sheet); `TrackDetailView.swift:1421-1431` (closure `NavigationLink` to `GoalTemplatePicker` inside the Add goal sheet) with `.searchable` at `:1549`.
- What a user meets: on macOS `.searchable` puts its field in the window toolbar, and a sheet has none, so the field is likely not shown. The client chooser then lists every client with no search; the goal templates ("thousands", 50 shown) cannot be searched at all. The goal template picker is pushed inside a sheet, where there is no Back button; Go › Back is off because the push is not on the router's path (see MC8); the pushed screen has no Cancel. The only way out is to pick a template.
- Evidence: `placement: .navigationBarDrawer` maps to `.automatic` on the Mac (PlatformCompat.swift:275-277). `GoalTemplatePicker` has no toolbar (TrackDetailView.swift:1513-1563). `MacBack.canGoBack` is `router.canGoBack`, which is `!path.isEmpty` (MacNavigation.swift:124, 252).
- Fix: on the Mac put a plain `TextField("Search …")` at the top of both pickers instead of `.searchable`; open goal templates with `OpenButton`/a route (or as its own sheet with Cancel). Effort S.

#### MC7. No way to make the text larger   [SC 1.4.4 AA, 1.4.8 AAA] [Severity: medium] [Confidence: verified]
- Where: whole Mac app. `Mac/MacApp.swift:17-29` sets no text size; no View › Bigger/Smaller command in `MacCommands` (MacApp.swift:55-144); no setting in `AccountView`.
- What a user meets: macOS has no Dynamic Type and the app offers nothing of its own, so body text stays at 13 points and captions at about 10. A low-vision user can only use system Zoom, which means panning. Width, line spacing and colours cannot be set either (1.4.8).
- Evidence: every `typeSize.isAccessibilitySize` branch (for example `AccessibilityHelpers.swift:108-153`) is never taken on the Mac. No `dynamicTypeSize(`, `scaleEffect` for text or font-size setting exists in the code.
- Fix: add View › Make Text Bigger / Smaller / Actual Size (Command-plus, Command-minus, Command-0), stored in `@AppStorage`, applied at `RootView` as `.environment(\.dynamicTypeSize, …)` if the Mac honours it for text styles, otherwise through a font scale. Sheets need it too (they have their own hosting windows: ReauthPresenter at MacAppLock.swift:539). Needs MC3 first so larger forms can scroll. Effort M.

#### MC8. Screens opened by a plain link cannot be left with Go › Back   [SC 2.1.1 A, 3.2.3 AA, 3.2.4 AA] [Severity: medium] [Confidence: verified]
- Where: `AccountView.swift:417` (My availability), `:759` (Offline entries), `:764` (Recordings on this Mac); `AuthorizationsView.swift:153` (an authorization email); `TrackDetailView.swift:1421` (goal templates, see MC6); `DashboardView.swift:501-503` (fallback).
- What a user meets: on these screens Go › Back is greyed out and Command-[ does nothing, though it works everywhere else. Only the toolbar's Back button works, which the keyboard does not reach with Tab.
- Evidence: these are `NavigationLink { destination }` links, which do not add to `router.path`; `canGoBack` is `!path.isEmpty` (MacNavigation.swift:124).
- Fix: turn each into a route with `OpenButton(value:)` and `routeDestination`, as was done for Agreements and Worksite (AgreementsView.swift:83-87). Effort S.

#### MC9. Main actions live only in the toolbar; three have a menu command; icon buttons have no tooltip   [SC 2.1.1 A (borderline), 2.1.3 AAA, 3.3.5 AAA, 2.4.6 AA] [Severity: medium] [Confidence: verified]
- Where: toolbar-only actions, for example the client record's Actions menu (Add note, Edit client / status, Upload document, Log hours, AI case summary, Add training track, Send consent request: `ClientsView.swift:878-917`), Filters (`ClientsView.swift:147-153`), Add equipment (`EquipmentView.swift:153`), Add reservation (`:1021`), Add contract (`ContractsView.swift:160`), Add task and its two secondary actions (`TasksView.swift:205-218`), Report incident and Show closed (`IncidentsView.swift:166-174`), Schedule a group session and Log hours (`ScheduleView.swift:230-243`), Edit track (`TrackDetailView.swift:359`), Add article, Add cohort, Add device request, Add worksite assessment. Menu commands exist only for New Client, New Session and New Booking (`macNewCommand`: ClientsView.swift:162, ScheduleView.swift:249, BookingsView.swift:139).
- What a user meets: without VoiceOver, the toolbar is reached only with the system shortcut Control-F5, which few people know. Add note, the most used action in the app, has no menu item and no shortcut. Only one `.help(` exists in the whole app (ClientsView.swift:151), so the plus, ellipsis, microphone and other icon-only toolbar buttons show no name on hover.
- Fix: extend `macNewCommand` into a small registry of the front screen's commands and show them in a menu named for the screen (Client: Add Note Command-Shift-N, Edit Client Command-E, Upload Document, Log Hours…; Tasks: Complete Several…). Add `.help(label)` to every toolbar button. Effort M.

#### MC10. Help text still sits in VoiceOver hints on the Mac   [Owner's rule; SC 3.3.2 A, 3.3.5 AAA] [Severity: medium] [Confidence: verified]
- Where: 71 `accessibilityHint` uses; about 50 apply on the Mac. The shared ones matter most: `ClientEditSheet.swift:1356, 1364` (`CaptionedField`: the visible help under the field is hidden from VoiceOver at about `:1368` and spoken only as the hint), `ClientEditSheet.swift:1637, 1650` (custom fields), `TypedDates.swift:476` (date boxes), `CaseManagementApp.swift:911, 926` (offline notice buttons). Others carry the only explanation of a disabled or destructive control: `AccountView.swift:535, 551, 713, 815, 824` ("Asks first."), `ATServicesView.swift:519, 656`, `AccommodationsView.swift:341`, `EquipmentView.swift:543, 711, 1117, 1233`, `FollowupsView.swift:353`, `LogHoursView.swift:153`, `ProgramsView.swift:251`, `ScoredAssessmentsView.swift:248`, `TrackDetailView.swift:208, 606, 1539`, `ClientsView.swift:1684, 1815, 1855`, `IncidentsView.swift:116`, `NotificationsView.swift:282`, `DocReviewView.swift:121`, `TrainingView.swift:159`, `LoginView.swift:225, 239, 279, 308`.
- What a user meets: the owner's rule is "hints go inside labels". 4.44.0's notes say "Help that lived only in VoiceOver hints, which the Mac may never read, is now in the labels or shown", but that was done for a handful (those with `Platform.isMac ? "" :`). On the Mac a hint is read only after a pause, and not at all if the person has turned hints off. So field help ("Whole days from 0 to 3650…") and "why is this dimmed" ("Choose a client first.") can be missed.
- Fix: one helper, for example `.help(inLabel:)`, that on the Mac appends the text to the label and sets no hint, used by `CaptionedField`, `CustomFieldEditor`, `TypedDateField` and the single uses. Effort S to M. No extra stops are added, which respects the owner's rules.

#### MC11. "Documents" in the client record is not a heading; nor is "Matching templates"   [SC 1.3.1 A, 2.4.10 AAA] [Severity: low] [Confidence: verified]
- Where: `DocumentsAndHomework.swift:172` (`Section(loaded ? "Documents (n)" : "Documents")`), `TrackDetailView.swift:1539-1541` (`header: { Text(…) }`). 133 other sections use `HeadedSection`.
- What a user meets: VO-Command-H in a client record jumps Contact … Homework, skips Documents, and lands on Notes. This is the section the owner reported trouble in.
- Evidence: `HeadedSection`'s own comment (MacNavigation.swift:216-217): "on the Mac a List's section titles are not headings".
- Fix: use `HeadedSection` in both places. Effort S. Add a test that no `Section("` with a plain title is left.

#### MC12. Small red text is under 7:1 on the Mac's window background; signature pad edge under 3:1   [SC 1.4.6 AAA, 1.4.11 AA] [Severity: low] [Confidence: likely]
- Where: `Sources/API.swift:2761-2765` (`alertRed`), used for field errors in forms (`ClientEditSheet.swift:1459-1461`, caption size) and warnings; `Sources/ComplianceView.swift:107-110`; `Sources/SignatureView.swift:30-32` (white pad, 1-point `Color.gray` border).
- Evidence (computed): the colours were tuned for iPhone backgrounds (white, #F2F2F7, #1C1C1E). A Mac sheet or form sits on the window background, about #ECECEC light and #323232 dark. `alertRed` #9B1C1C on #ECECEC is 6.90:1; #FF9A92 on #323232 is 6.28:1; compliance red #FF9A90 on #323232 is 6.27:1. All pass on list backgrounds (white 8.15:1, #1E1E1E 8.17:1). `alertRed` has no Increase Contrast variant, unlike the asset colours. Pad border: system gray #8E8E93 on #ECECEC is 2.76:1, and the white pad on #ECECEC is 1.18:1, so in light mode the pad's edge is faint. Secondary text, brand and teal pass 7:1 on every Mac background in all four appearances (8.0 to 13.9:1). ErrorBanner white on #9B1C1C is 8.15:1. Offline bar black on orange is 9.6:1.
- Fix: darken light `alertRed` to about #8C1818 and lighten the dark one to about #FFB0A9, or move it to an asset with high-contrast variants; draw the pad border with `Color.fieldBorder` at 2 points. Effort S.

#### MC13. Buttons are 22 to 28 points tall on the Mac, not 44   [SC 2.5.5 AAA; 2.5.8 AA met by default-control exception] [Severity: low] [Confidence: likely]
- Where: every `.controlSize(.large)` bordered button (about 60, for example `DocumentsAndHomework.swift:210, 220`, `FollowupsView.swift:158-166`, `ScheduleView.swift:757-856`) and every default-size button; toolbar icon buttons.
- What a user meets: code comments say "at least 44 points tall" (`DocumentsAndHomework.swift:423`, `ScheduleView.swift:771`). That holds on the iPhone. On the Mac a large bordered button is about 28 points high and a regular one about 22; toolbar buttons are about 28. Custom targets that set `minWidth/minHeight: 44` (112 places, for example the note's pencil at ClientsView.swift:819) are fine.
- Fix: these are unmodified system controls, so AA is met and AAA's "user agent control" exception arguably applies. For people with tremor, offer a "Larger buttons" setting (or tie it to MC7's text size) that applies `.controlSize(.extraLarge)` and row `minHeight: 44` on the Mac. Effort S to M.

#### MC14. Announcements cut each other off; result of a sheet may hide where focus went   [SC 4.1.3 AA; owner's rule "results announced once"] [Severity: low] [Confidence: unverified]
- Where: `Sources/PlatformCompat.swift:169-198` (every non-queued `announce`, `screenChanged` and attributed announce is posted at `.high` priority); `Sources/CaseManagementApp.swift:1069-1074` (`announceAfterDismiss` waits a fixed 0.5 s).
- What a user meets: on the Mac a high-priority announcement interrupts speech. Half a second after a sheet closes, "Note saved" can cut off VoiceOver naming the item focus returned to, or be cut off by it. Screens that both move VoiceOver to an error and announce it rely on a 2-second duplicate guard (`CaseManagementApp.swift:1184`).
- Fix: on the Mac use `.medium` for results that follow a focus move (`announceAfterDismiss`, load counts), keep `.high` for errors. Effort S. Needs a listen with VoiceOver.

#### MC15. Replacing the Edit menu's text group removes Speech and Find   [SC 2.1.1 A (borderline), 3.2.4 AA] [Severity: low] [Confidence: likely]
- Where: `Mac/MacApp.swift:69-98` (`CommandGroup(replacing: .textEditing)`).
- What a user meets: the standard group holds Find, Spelling and Grammar, Substitutions, Transformations and Speech. The app puts back Spelling and Substitutions only. Edit › Speech › Start Speaking (used by low-vision and dyslexic users) and Transformations are gone, and Command-F never finds text inside a long note being edited.
- Fix: add a Speech submenu (`startSpeaking:`, `stopSpeaking:` through `MacTextCommand.send`) and Transformations (`uppercaseWord:`, `lowercaseWord:`, `capitalizeWord:`). Effort S.

#### MC16. iPhone wording left on the Mac   [SC 3.1.5 AAA, 3.3.2 A] [Severity: low] [Confidence: verified]
- Where: `AccountView.swift:662` ("Sign in with Face ID, Touch ID or your password manager": a Mac has no Face ID); `VoiceAssistant.swift:1207, 1213, 1085` hints unchanged; `AccountView.swift:757` is inside an iOS block and is fine.
- Fix: pass these through `Platform.onDevice` with a Face ID rule, or branch on `Platform.isMac`. Effort S.

### Criteria that pass

- 3.2.1 / 3.2.5 for list rows: `OpeningList` opens only on Return, double-click or press (MacNavigation.swift:153-156, 181-189); routers are handed to pushed screens (`RoutedDestination`, `RoutedPush`, MacNavigation.swift:55-62, 322-331); no `navigationDestination(` elsewhere. The sidebar is the exception (MC4).
- 1.3.1 row identity: `ScopedForEach` gives each kind of row its own id space (MacNavigation.swift:339 onward).
- 2.2.5 for server sessions: an expired session shows sign-in as a sheet above the open screens and keeps them (`API.swift:2578-2586`, `MacAppLock.swift:528-566`). The app lock is the failure (MC1).
- 2.2.2, 2.3.1, 2.3.2, 2.3.3: no flashing or auto-moving content; scroll animations and the microphone pulse are off under Reduce Motion (`ClientEditSheet.swift:1563`, `VoiceAssistant.swift:1248`).
- 2.4.2 / 2.4.8 (partly): each screen sets `navigationTitle`, which is the window title; the sidebar row shows the section; while locked the title is only the app's name (MacAppLock.swift:345-359). No breadcrumb for depth inside a section.
- 2.4.6 / 2.4.10: 133 `HeadedSection`s, sheet titles as headings (`MacSheetTitle`), except MC11.
- 2.4.3 on unlock: the control that had keyboard focus gets it back (MacAppLock.swift:372-382); Unlock is the default button and takes VoiceOver focus (MacAppLock.swift:501-526).
- 2.5.1, 2.5.2, 2.5.4, 2.5.7: no multi-point or motion gestures; no drag and drop anywhere; the signature can be replaced by a typed name (SignatureView.swift:159-207).
- 2.1.4: single-key shortcut only for Space in the recording player (SessionRecording.swift:2377), active only on that sheet. No clash found with VoiceOver (Control-Option) or system shortcuts: Command-N, F, R, [, 1 to 5, Command-Shift-P, Command-Shift-M, Command-Return.
- 1.4.6 for brand, teal, secondary text, error banner and offline bar in light, dark and Increase Contrast: 8.0:1 or better (computed, see MC12).
- 1.4.1: status is said in words, not colour alone (for example DashboardView.swift:136).
- 1.2.1 / 1.2.8 for recordings: each recording is turned into text on the Mac and the player has Play, skip and a labelled slider (SessionRecording.swift:2364-2395). 1.2.2 to 1.2.7, 1.2.9: no video, no live broadcast by the app.
- 3.3.1 / 3.3.3: one error banner that takes VoiceOver focus, or the field named in the error (ClientEditSheet.swift:1544-1587); required fields say "(required)" in their labels.
- 3.3.4 for sheets: Cancel and Escape ask before discarding (`discardChangesGuard`, ClientEditSheet.swift:1594-1607); destructive actions confirm and name the item (for example DocumentsAndHomework.swift:225-236).
- 3.3.8 / 3.3.9: unlock is Touch ID or the Mac password through the system; sign-in fields are standard and take paste and password managers; Microsoft sign-in and passkeys exist.
- 4.1.2 for the status item, Dock menu and Recording menu: named, with state ("Recording, 12 minutes", MacRecording.swift:186-208).
- 1.3.4, 1.3.5: resizable window; standard fields.

### Not applicable

- 1.2.2 to 1.2.7, 1.2.9: the app has no video and no live audio of its own.
- 1.4.2, 1.4.7: the app plays only the person's own recordings on request, with Pause; it adds no background sound.
- 1.4.9: no images of text found.
- 2.4.1, 2.4.5 as written for web pages: the sidebar, Go menu and Search stand in.
- 2.5.1 path gestures, drag and drop: none on the Mac.
- 3.1.2 to 3.1.6 beyond the Spanish signing text (which is language-marked, SignatureView.swift:79-84): judged with the shared screens by the iPhone auditor.

### Needs a human or a device

- MC2, MC3, MC5, MC6: run the Mac app. Press Return in the note body. Open New client and Account settings in a 900 by 600 window and try to reach the last field with the mouse. Tab through a client record with Keyboard navigation on and off. Open New session › Client and look for a search field.
- Where VoiceOver and keyboard focus land when a screen is pushed, when Back is used, when a sheet closes, and when a row is deleted (a trashed document, a withdrawn release). The code sets focus for errors and a few rows only (`focusedNote`, Waitlist `$focused`); pushes have no focus handling on the Mac.
- Focus rings on `.buttonStyle(.plain)` and `.borderless` buttons (45 uses, for example the Mac client chooser button at BookingsView.swift:455-459 and document rows) for 2.4.7, 2.4.13.
- Whether the Unlock button answers Space: it is a Button wrapped in `.focusable()` (MacAppLock.swift:508), which can take the key focus away from the button itself. Return works (`.defaultAction`).
- Default buttons and selected rows in dark mode: `.tint(.brand)` is light blue #C2D0FB there; if the system draws white text on it, that is 1.53:1. The app's own prominent buttons use `onBrandLabel` and are fine.
- Whether segmented filter pickers (Bookings, Contracts, Programs) reload and announce on each arrow key, against the "quiet combo boxes" rule.
- Voice Control ("Click <row name>", "Show numbers") and Switch Control on `OpenRow` rows.
- Zoom follow-focus, Hover Text, and the 900-point minimum window width (`MacApp.swift:25`) on small or scaled displays.
- What is said and shown when a recording reaches 6 hours (`SessionRecording.swift:1454`) and whether a warning comes first (2.2.1, 2.2.6).
- The system Touch ID / password prompt taking focus from VoiceOver, and the 0.3 s and 0.6 s fixed waits before focus moves and announcements (MacAppLock.swift:253, 276, 376, 514).

---

## iPhone app — WCAG 2.2 AAA audit

Version read: 4.44.1 (commit 321d42f). Code only; nothing was built or run.

### Coverage

Read in full or nearly so:
- Shared: `CaseManagementApp.swift` (root, AppLock, LockScreen, MainTabs, SignedInBehaviour, sync banner, ErrorBanner, showFormError, OnBrandLabel), `AccessibilityHelpers.swift`, the colour extension in `API.swift:2734-2766`, all six colour sets in `Assets.xcassets` (not the app icon), `CaptionedField`, `ErrorFocusForm`, `ErrorFocusing`, `discardChangesGuard` in `ClientEditSheet.swift`, `DraftStore` and `expireSession` in `API.swift`, `Info.plist`, `project.yml` (iPhone only, iOS 16+, portrait and landscape).
- Screens read closely: Sign in and code entry (`LoginView`), lock screen, Voice assistant (view and timing), session recording (panel, Recordings list, player, the note sheet's recording section), client signature (`SignatureView`), in-person document signing (`DocumentsToSign` signing view), Account (two-step sign-in, passkeys, sign out, notifications), Alerts, Portal requests, Invoices list, Help and glossary, the widget (`Widget/CaseManagementWidget.swift`).
- Every file was swept by pattern for: custom and system colours, opacity, fixed font sizes, `lineLimit`, `minimumScaleFactor`, fixed frames, button styles without a 44-point minimum, steppers, links, icon-only buttons, images without labels, swipe actions, context menus, gestures, `accessibilityActions`, one-stop rows (`VoiceOverRows.children`), timers and sleeps, animations, `interactiveDismissDisabled`, destructive roles, text fields and their captions, `textContentType`, abbreviations, pull to refresh.
- Contrast was computed (WCAG formula) for every custom colour in light and dark, on white, #F2F2F7, #000000, #1C1C1E, #2C2C2E (dark sheet rows), #3A3A3C, on the system quaternary fill and on each colour's own 15% and 20% tint.

Not read line by line (pattern sweeps only): `ClientsView`, `TrackDetailView`, `ScheduleView`, `ClientEditSheet`, `EquipmentView`, `ATServicesView`, `AIToolsView`, `TypedDates`, and the smaller list screens. `ios/Mac/*` and `#if os(macOS)` branches were skipped (another auditor). `UITests/AccessibilityAuditTests.swift` was read only for its exemptions. No extensions other than the widget exist.

Overall: the app is already in very good shape. Brand, secondary and warning colours meet 7:1 almost everywhere, errors are tied to fields and said once, targets are padded to 44 points nearly everywhere, typed data survives the lock and a session expiry. The findings below are what is left.

### Findings

#### IP1. With VoiceOver on, most row buttons exist only on the Actions rotor   [Owner's rule: nothing reachable only through the rotor; SC 4.1.2 A passes] [Severity: medium] [Confidence: verified]
- Where: `AccessibilityHelpers.swift:36-44` (`VoiceOverRows.children` returns `.ignore` while VoiceOver runs, which hides the row's own buttons). Used by: `AccountView.swift:618` (Copy setup key), `:652` (Remove passkey), `:687` (Copy calendar address); `ClientsView.swift:846` and `TrackDetailView.swift:281` (Edit note, Add addendum, Show full note); `TrackDetailView.swift:629` (goal: Record progress, Mark status, History), `:684` (Delete expense), `:773` (Correct hours or miles, Delete entry); `EquipmentView.swift:294` (Mark returned, Loan out, Service and details), `:977` (Cancel reservation); `ProgramsView.swift:224` (Remove from cohort); `FollowupsView.swift:133` (Snooze 2 weeks, Skip); `IncidentsView.swift:124` and `PortalRequestsView.swift:208` (each status); `ProcurementView.swift:184` (Pick quote); `DocumentsToSign.swift:182` (Resume, Withdraw); `DocumentsAndHomework.swift:441` (Mark completed, Edit); `NotificationsView.swift:280` (Mark as read); `WaitlistView.swift:123`; `DocReviewView.swift:119`.
- What a user meets: A VoiceOver user on the iPhone hears one stop per row and must know to swipe up or down to find Edit, Delete, Cancel reservation and so on. Double-tap on many rows only says "Swipe up or down to choose an action." Nothing is found by flicking right. The Mac was changed in 4.44.0 to put the buttons beside the row; the iPhone was not.
- Evidence: `UIAccessibility.isVoiceOverRunning ? .ignore : .contain`; each row then adds `.accessibilityActions { … }`. Three places already add a visible button after the row's stop (Invoices `InvoicesView.swift:457-466`, Programs sessions `ProgramsView.swift:268-272`, Documents `DocumentsAndHomework.swift:215-221`), so the pattern for the fix exists.
- Fix: On the iPhone do what the Mac does: keep the row's text as one stop (`macRowSummary` on both platforms) and leave the buttons as their own stops after it, each named with the item. Keep the rotor actions as a shortcut. Effort M (about 20 rows, one shared helper). No conflict with the owner's rules; it adds stops only for real buttons.

#### IP2. Red "destructive" buttons use the system red: 3.5:1 on white   [SC 1.4.3 AA, 1.4.6 AAA] [Severity: medium] [Confidence: likely]
- Where: every `Button(role: .destructive)` drawn in a list or form (not in a system dialog) without a tint: `AccountView.swift:506, 547, 644, 709, 810, 820, 1257, 1399`; `AuthorizationsView.swift:289`; `ContractsView.swift:239, 338`; `ClientsView.swift:627, 656, 680`; `DashboardView.swift:630`; `DocumentsAndHomework.swift:217`; `KnowledgeView.swift:255`; `ProcurementView.swift:213, 214, 666`; `LoginView.swift:311`; `SessionRecording.swift:2256`; `ProgramsView.swift:270`; `TrackDetailView.swift:670, 756`; `DocumentsToSign.swift:760` (shown to the signer).
- What a user meets: "Sign out", "Delete", "Remove", "Report lost and wipe", "Stop without signing" are in thin red text that low-vision users may not be able to read in light mode.
- Evidence: system red #FF3B30 on white = 3.55:1, on #F2F2F7 = 3.18:1; as a `.bordered` button on its own tint about 2.9:1. Dark: #FF453A on #1C1C1E = 4.99:1, on #2C2C2E (sheet rows) = 4.09:1. With Increase Contrast (#D70015) 5.4:1, still under 7. The code already knows this: `API.swift:2758-2760` and `ProgramsView.swift:234` ("system red was 3.55:1").
- Fix: One style for destructive buttons that sets `.foregroundStyle(Color.alertRed)` (8.2:1 light, 8.3:1 dark) and, for `.bordered`, `.tint(Color.alertRed)`; apply it at these sites. Effort S. Check on a device that the role does not override the colour; if it does, drop the role and keep the colour.

#### IP3. "Mark submitted" swipe button is white on light teal in dark mode   [SC 1.4.3 AA] [Severity: low] [Confidence: likely]
- Where: `InvoicesView.swift:606` (`.swipeActions { Button("Mark submitted") … .tint(.brandTeal) }`).
- What a user meets: In dark mode the swipe button's white words sit on a pale teal and cannot be read. A visible "Mark submitted" button also exists in the row, so the task is not blocked.
- Evidence: CMSTeal dark = #5EEAD4; white on it = 1.48:1. Light mode is fine (white on #074A44 = 10.1:1).
- Fix: `.tint(Color(red: 7/255, green: 74/255, blue: 68/255))` (a fixed dark teal, as `brandFill` is for navy). Effort S.

#### IP4. Some fields have only a placeholder for a label   [SC 3.3.2 A, 1.4.3 AA, 1.4.6 AAA] [Severity: medium] [Confidence: verified]
- Where: `FollowupsView.swift:331-332` ("Barriers (if any)", "Notes"); `InvoicesView.swift:372` ("Invoice month (year and month it was created, as YYYY-MM)") and `:375` ("Invoice number or client"); `AIToolsView.swift:578, 615` ("Your question"); `ScoredAssessmentsView.swift:238` ("Notes"); `ClientsView.swift:2735` ("Case summary"); `PortalRequestsView.swift:143` (the outcome field inside an alert).
- What a user meets: The only visible name is grey placeholder text, which is very faint and disappears once anything is typed. The long invoice-month placeholder (which carries the format) is cut off on one line. VoiceOver still gets the name.
- Evidence: iOS placeholder colour over white = 1.73:1; over a dark row = 2.48:1. Everywhere else the app uses `CaptionedField` (`ClientEditSheet.swift:1331`) with a caption at 9.5:1.
- Fix: Use `CaptionedField` (hint for the YYYY-MM format) at these sites; for the alert, a small sheet with a captioned field. Effort S. The caption is hidden from VoiceOver, so no extra stop.

#### IP5. Lists can be refreshed only by pulling down   [SC 2.5.7 AA, 2.1.1 A, 2.1.3 AAA] [Severity: medium] [Confidence: likely]
- Where: `PlatformCompat.swift:95-101` (`screenRefreshable` is the system `refreshable` on the iPhone), used on 48 lists. A "Try loading … again" button appears only after a failed load (for example `EquipmentView.swift:92`).
- What a user meets: With a hardware keyboard, Switch Control or Voice Control, or anyone who cannot drag, there is no way to refresh a list that loaded. The workaround is to leave the screen and come back. (VoiceOver has the three-finger swipe.)
- Evidence: no `Refresh` button or `keyboardShortcut` exists outside `#if os(macOS)`.
- Fix: A "Refresh" toolbar button (or an entry in an existing toolbar menu) wired to the same `load()`, added inside `screenRefreshable` so all 48 screens get it. Effort S–M.

#### IP6. Portal requests: "Open client record" has no visible control on the iPhone   [SC 2.1.1 A in spirit; owner's rule] [Severity: low] [Confidence: verified]
- Where: `PortalRequestsView.swift:212-217` (only inside `.accessibilityActions`), `:219-226` (the visible button is Mac only).
- What a user meets: A sighted iPhone user, or a Voice Control user, cannot go from a portal request to its client; a VoiceOver user finds it only on the Actions rotor.
- Fix: Show the same button on the iPhone under the Status menu, named "Open the client record for <name>". Effort S.

#### IP7. A few targets are under 44 by 44 points   [SC 2.5.5 AAA] [Severity: low] [Confidence: verified for the app's own; likely for system controls]
- Where (app's own, default control size, about 34 points high): `SignatureView.swift:177-187` ("Clear", "Save signature"), `:198-204` ("Complete without signature"); `DocumentsToSign.swift:710-716` ("Clear drawing"). Voice assistant options, laid out in a plain `VStack` rather than a form (`VoiceAssistant.swift:1295-1326`): the "Listening options" disclosure header is one line of text (about 22 points high), and the three switches are 31 points high.
- System controls used as they come: steppers (two halves of about 47 by 32: `BookingsView.swift:339`, `ScheduleView.swift:1280, 1285, 1978`, `TrackDetailView.swift:1289`), segmented pickers (32 high: `FollowupsView`, `MessagesView`, `TrackDetailView` via `SegmentedUnlessLargeText`), switches in forms (51 by 31; the row is not the target).
- What a user meets: Clients signing on the phone, and people with a tremor, meet small buttons on exactly the screens handed to a client.
- Fix: `.controlSize(.large)` on the four buttons; `.frame(minHeight: 44)` and `.contentShape(Rectangle())` on the disclosure label and the three toggles. For steppers, segmented pickers and form switches either accept the platform exception or give each a 44-point row that toggles on tap. Effort S.

#### IP8. Dark mode: warning red and tinted buttons fall under 7:1 on sheet rows   [SC 1.4.6 AAA] [Severity: low] [Confidence: likely]
- Where: `Color.alertRed` (`API.swift:2761`) and `complianceAlertRed` (`ComplianceView.swift:107`) wherever they are text on a row inside a sheet in dark mode (rows there are #2C2C2E); `.bordered` buttons, whose label is the tint on a tint-coloured fill (`.tint(.brand)` at `CaseManagementApp.swift:45`; `.tint(Color.alertRed)` at `DocumentsToSign.swift:112, 166`, `TrackDetailView.swift:759`).
- Evidence: #FF9A92 on #2C2C2E = 6.83:1 (8.34:1 on #1C1C1E, so pushed screens pass). Bordered label on its own fill over a dark row: brand #C2D0FB 7.75:1 at a 15% fill and 6.75:1 at 20% on #1C1C1E; 6.28–5.52:1 on #2C2C2E. Light mode: brand 7.2–8.0:1 (passes); alertRed bordered 5.6–6.2:1. Field border and all brand text pass.
- What a user meets: Slightly weaker text than the rest of the app in dark sheets; all still pass AA.
- Fix: lighten dark alertRed to about #FFB0A8 (7.7:1 on #2C2C2E); for bordered buttons in dark mode use `.foregroundStyle(.primary)` on the label or a custom bordered style with a fixed fill. Effort S. The exact system fill opacity needs a device reading.

#### IP9. Switches in dark mode: white knob on a light-blue track   [SC 1.4.11 AA] [Severity: low] [Confidence: unverified]
- Where: the app-wide `.tint(.brand)` (`CaseManagementApp.swift:45`); every `Toggle` (about 45).
- Evidence: an "on" switch takes the tint; in dark mode that is #C2D0FB, and the white knob on it is 1.55:1. The state is still shown by the knob's position and is spoken.
- Fix: `.tint(Color.brandFill)` on toggles (navy in both appearances), set once in a shared toggle style. Effort S. Check on a device first.

#### IP10. Fixed time limits that the person cannot change   [SC 2.2.3 AAA; 2.2.6 AAA for the last two] [Severity: low] [Confidence: verified]
- Where and what:
  - App lock after 120 seconds in the background, fixed, no setting, not explained anywhere: `CaseManagementApp.swift:273, 390-394`. Nothing typed is lost (the screens stay built under the lock), so 2.2.5 passes.
  - Voice assistant: 7 seconds (or 3 times the chosen pause) to start speaking; `VoiceAssistant.swift:386-403`. Adjustable: "Until I tap the microphone" removes it. It also stops after 180 seconds without a touch (`:122`).
  - Alerts: Undo "mark as read" disappears after 15 minutes: `NotificationsView.swift:212-222` (server rule).
  - Copied client text leaves the clipboard after 10 minutes: `PlatformCompat.swift:82-86`.
  - Emailed sign-in code works for N minutes (stated on screen, "Send a new code" renews): `LoginView.swift:104-109`. Authenticator setup key works for N minutes (stated): `AccountView.swift:570`.
  - A document prepared for signing must be signed within 2 days (stated in the row): `OfflineSigning.swift:76-88`.
  - Unsent drafts are removed after 14 days and offline entries after 30 days: `API.swift:1535, 2212`. The 30-day removal is announced after it happens; neither limit is stated beforehand.
- What a user meets: Someone who works slowly meets limits they cannot lengthen. Most are security rules and none loses typed work on screen.
- Fix: Add a "Lock after" choice in Account (2, 5, 15 minutes) or at least say "The app locks after 2 minutes away" there; say "kept for 14 days" beside restored drafts and "kept for 30 days" on the Offline entries screen. Effort S–M.

#### IP11. Recording stops at 6 hours without notice beforehand   [SC 2.2.3 AAA; 2.2.1 A is arguable] [Severity: low] [Confidence: verified]
- Where: `SessionRecording.swift:77, 1454`; the only words about it come after the stop, `ClientsView.swift:2340-2342`.
- What a user meets: The limit is not mentioned in the consent question or the panel, and there is no warning as it approaches. The recording is kept.
- Fix: Add "up to 6 hours" to the consent message (`ClientsView.swift:2228`) and one queued announcement plus a visible line at 5 hours 50 minutes. Effort S.

#### IP12. "Copied" results are spoken only   [nearest SC 2.2.6 AAA; advisory] [Severity: low] [Confidence: verified]
- Where: `AIToolsView.swift:136-139`, `AccountView.swift:989-997`, `DashboardView.swift:709, 982`.
- What a user meets: Without VoiceOver nothing on screen says the copy happened or that it is cleared in 10 minutes (`announce` does nothing when VoiceOver is off).
- Fix: Also set the screen's existing visible notice line to the same sentence. Effort S. One message, so "said once" still holds.

#### IP13. The microphone opening is signalled by a haptic only   [SC 4.1.3 AA in spirit; 1.3.3 A] [Severity: low] [Confidence: likely]
- Where: `VoiceAssistant.swift:326-338` (haptic on the iPhone; the Mac got a sound in 4.44.0), status line `:1166-1186` (visible, not announced).
- What a user meets: Hands-free with the phone on a desk, a blind user cannot feel the tap and has no cue for when to speak, and a braille user gets nothing. Sighted users have "Listening…".
- Fix: An optional short tone before the engine starts (so it is not recorded), as a fourth Listening option, off by default; no speech, so the recogniser is not fooled. Effort S. Respects the "quiet" rules because it is opt-in.

#### IP14. Recording player: no visible position, and no text beside the audio   [SC 1.2.1 A (arguable: staff's own recording), 2.5.3 A] [Severity: low] [Confidence: verified]
- Where: `SessionRecording.swift:2355-2400`.
- What a user meets: The slider has no visible name or time (only a spoken value), and the transcript the app already holds is not shown while playing; it is reachable only through "Write the note".
- Fix: A text line "1 minute 20 seconds of 42 minutes" above the slider (hidden from VoiceOver, since the slider says it), and a "Show the text" row when `meta.transcript` exists. Effort S.

#### IP15. Some forms close and discard typed text without asking   [SC 3.3.6 AAA in spirit; consistency 3.2.4 AA] [Severity: low] [Confidence: verified]
- Where: `ATServicesView.swift:552-555` (add or edit an AT record), `ProgramsView.swift:426-428` (Log session), `TrainingView.swift:223` (credential), `ScheduleView.swift:1896-1899` (Complete session: Cancel is not guarded), `ContractsView.swift:519`, `TrackDetailView.swift:2686`. Each has `interactiveDismissDisabled(busy)` only and `Button("Cancel") { dismiss() }`.
- What a user meets: A stray swipe down or Cancel loses the form; most other forms ask "Discard…?" (`discardChangesGuard`).
- Fix: Apply `discardChangesGuard` to these. Effort S.

#### IP16. Long text: line spacing and line length   [SC 1.4.8 AAA] [Severity: low] [Confidence: verified]
- Where: no `lineSpacing` anywhere in `ios/Sources`; long reading text in `DocumentsToSign.swift:661-679` (the document a client signs), Agreements, Training, Knowledge articles, notes, Help and glossary. Landscape is allowed (`Info.plist`).
- What a user meets: Paragraphs use the system's default leading (about 1.2), not 1.5, and in landscape at standard text size a line runs to well over 80 characters. Colours and text size are covered by the system settings; text is never justified.
- Fix: A shared `readingText()` modifier for these bodies: `.lineSpacing(…)` scaled to the font (about 0.3 em), paragraph spacing 1.5 times that, and `.frame(maxWidth: 640)`. Effort S–M.

#### IP17. Navigation bar titles do not grow and can be cut off   [SC 1.4.4 AA (platform behaviour), 2.4.8 AAA] [Severity: low] [Confidence: unverified]
- Where: every `.navigationBarTitleDisplayMode(.inline)` sheet; `ErrorFocusForm`'s `title` is drawn in the content on the Mac only (`ClientEditSheet.swift:1515-1526`).
- What a user meets: At the accessibility text sizes the bar title stays small, and long titles ("Offer times to <name>", an assessment's name) may end in "…". VoiceOver reads the full title.
- Fix: At accessibility sizes also draw the title as the form's first heading on the iPhone (the Mac's `MacSheetTitle`). It is a heading, not help text, but it is one more stop: ask the owner. Effort S.

#### IP18. Abbreviations and symbols not explained   [SC 3.1.4 AAA, 1.3.1 A for the dash] [Severity: low] [Confidence: verified]
- Where: "DOB" `ReferralsView.swift:462`; "PO #" `ProcurementView.swift:125, 372`; "AAC Device", "Magnifier / CCTV" `ProcurementView.swift:38`; "Repeats weekly ×3" `ScheduleView.swift:1287`. Empty values shown as "—" (`CaseManagementApp.swift:996`, `ReferralsView.swift:425, 443-452`, `CounselorsView.swift:113`), which VoiceOver skips or reads as "em dash"; `FollowupsView.swift:186` already says "no data yet".
- Fix: "Date of birth", "Purchase order number"; add AAC, CCTV and AI to the glossary (`DashboardView.swift:728`); replace "—" with "Not given" (or give it that spoken label). Effort S.

#### IP19. Help that is only a VoiceOver hint   [Owner's rule: hints go inside labels] [Severity: low] [Confidence: verified]
- Where: 71 `.accessibilityHint(` calls, for example `AccountView.swift:551, 713, 815, 824` ("Asks first."), `SignatureView.swift:205-207`, `CaseManagementApp.swift:910, 926`.
- What a user meets: With VoiceOver hints turned off, "Asks first", "Opens the website in Safari" and what "Complete without signature" does are never said. The Mac moved these into the labels in 4.44.0.
- Fix: Move the ones that change what a button does into the label on the iPhone too; drop the rest. Effort M. Adds no stops.

#### IP20. Goals cut to two lines in pickers; previews cut without a full view on the row   [SC 1.4.4 AA, 1.4.8 AAA] [Severity: low] [Confidence: likely]
- Where: `LogHoursView.swift:121`, `ScheduleView.swift:1869` (`Text(g.specificGoal).lineLimit(2)` as picker choices).
- What a user meets: Two goals that start alike look the same in the picker at large text sizes.
- Fix: Remove the limit (the pickers already open on their own screen at accessibility sizes). Effort S.

#### IP21. Sends with no confirm and no undo   [SC 3.3.6 AAA] [Severity: low] [Confidence: likely]
- Where: message to a client or counselor `MessagesView.swift:397` (sent on one tap; no recall); "Snooze 2 weeks" `FollowupsView.swift:162` (immediate; Skip is confirmed). Status menus (`IncidentsView.swift:97`, `PortalRequestsView.swift:192`) act at once but can be set back, so they pass.
- Fix: For messages, either a short "Undo" window before sending or accept as checked input; for Snooze, a visible "Undo" in the result line. Effort S–M. Ask the owner: a confirm on every message adds a step.

#### IP22. Toolbar buttons named only "Add", "Edit", "Send"   [SC 2.4.9 AAA] [Severity: low] [Confidence: verified]
- Where: `ContractsView.swift:409`, `EquipmentView.swift:1244`, `ProcurementView.swift:493`, `TrackDetailView.swift:1449, 1833`, `ATServicesView.swift:344`, `KnowledgeView.swift:189`.
- What a user meets: In the Buttons rotor or Voice Control's name list the purpose depends on the screen title. Row buttons are already named with their item.
- Fix: `.accessibilityLabel("Add quote")` etc., keeping the short word as an input label. Effort S.

### Criteria that pass

- 1.3.5 / 1.3.6: sign-in fields carry `.username`, `.password`, `.oneTimeCode`, `.URL` (`LoginView.swift:172-250`); own phone `.telephoneNumber`; client fields are about other people.
- 1.4.1: every red or tinted status also says it in words ("overdue", "Expired", status capsules use primary text) — `ContractsView.swift:317`, `ComplianceView.swift:311-324`, `ReferralsView.swift:256-263`.
- 1.4.6 (custom colours): brand #1E3A8A 10.4:1 on white, 9.3:1 on #F2F2F7; #C2D0FB 11.1:1 on #1C1C1E. Teal 10.1 / 11.5. Secondary text #45454F 9.5 / #D1D1D6 11.2. alertRed 8.2 light, 8.3 on #1C1C1E. White on alertFill 8.2, on brandFill 10.4, on amber #7A4100 8.1, on grey #555 7.5. onBrand on #C2D0FB 11.8. Offline banner black on orange 10.3 / 8.3. Widget colours 7.4 and above. Increase Contrast variants are stronger still. (Exceptions: IP2, IP3, IP4, IP8.)
- 1.4.9: no images of text; the logo mark is drawn shapes and hidden.
- 1.4.11: field border #6E6E7A 5.0:1 on white, 4.5 on #F2F2F7; signature pad border grey 3.26:1 on white.
- 1.4.4 / text scaling: no fixed text sizes (only two decorative 56-point lock glyphs); no `minimumScaleFactor` in the app; pickers and segmented controls switch style at accessibility sizes (`AccessibilityHelpers.swift:119-154`); lock screen and assistant controls scroll when cramped.
- 2.1.3 (signature): a typed name is accepted instead of drawing (`SignatureView.swift:152-166`, `DocumentsToSign.swift:683-700`); swipe actions each have a visible button; context menus repeat visible buttons; steppers keep + and − when VoiceOver is off.
- 2.2.4: sync notices are held while locked or handed over and can be dismissed (`CaseManagementApp.swift:885-929`); reminders are opt-in.
- 2.2.5: session expiry asks for sign-in above the open screens and resends the refused write (`API.swift:2574-2581`); the lock keeps every screen and sheet (`CaseManagementApp.swift:139-147`).
- 2.3.2 / 2.3.3: one pulsing animation (microphone, 0.7 s, scale 1.08), off with Reduce Motion (`VoiceAssistant.swift:1248-1266`); every programmatic scroll checks Reduce Motion.
- 2.4.8 / 2.4.10: tab bar plus a navigation title on every screen; sections use headings (`headerProminence(.increased)`, `HeadedSection`, `.isHeader` 73 times).
- 2.5.6: touch, keyboard, voice and switch are all accepted; nothing disables one.
- 3.1.3 / 3.1.5: in-app "Help and glossary" with 20 terms (`DashboardView.swift:727-775`); wording is plain and short throughout.
- 3.2.5: nothing navigates by itself; a voice "open …" and a tapped reminder are the person's own requests and wait for the unlock.
- 3.3.5: help text sits with fields (`CaptionedField.hint`), plus the glossary and user guide links.
- 3.3.6 (most): deletes, withdrawals, sign-out, wipe, cancel booking, skip follow-up and discard are all confirmed with the item named; voice writes need Accept; signing needs the typed name.
- 3.3.9: password fields allow paste and AutoFill; the code field is `.oneTimeCode` and accepts paste; unlock is Face ID / Touch ID with passcode; Microsoft sign-in is offered; no puzzle or recall test.
- 4.1.3: errors go through `showFormError` / `ErrorBanner`, said once, focus moved to the field or banner.
- Widget: one labelled element, text 7.4:1 or better, never a client's name.

### Not applicable

- 1.2.6, 1.2.7, 1.2.8, 1.2.9: the app publishes no video and no live audio; recordings are the staff member's own working material (see IP14).
- 1.4.7: no app-authored speech over background sound; recordings are user content.
- 2.4.12, 2.4.13: focus indicators are the system's (VoiceOver cursor, Full Keyboard Access ring); the app draws none and covers none with sticky content other than the system bars.
- 3.1.6: no words whose meaning depends on pronunciation.
- 2.2.6 (strict): no inactivity timeout discards data; see IP10 for the related limits.

### Needs a human or a device

- IP2, IP8, IP9: read the real pixel colours of a destructive button, a `.bordered` button's fill and an "on" switch in light, dark and Increase Contrast, on a list row and on a sheet row.
- Unselected tab bar labels and the bar buttons: system grey on the bar (the UI test exempts them, `AccessibilityAuditTests.swift:316-323`); measure on iOS 18 and iOS 26.
- Largest text size (AX5) in portrait and landscape on a small iPhone: the client record, schedule rows with Check in / Mark completed, dashboard tiles, the Follow-ups stat pills (`FollowupsView.swift:183`, centred caption2), the voice assistant with the keyboard up.
- Full Keyboard Access and Switch Control: that every sheet's Cancel answers Escape, that swipe and context-menu actions appear under Tab-Z, and that focus returns to the opening row when a sheet closes (the code moves VoiceOver focus; keyboard focus was not traceable).
- Smart Invert: the white signature pad and document previews.
- Voice Control: that "Tap Remove" / "Tap Edit" offer numbers on rows with repeated names.
- Whether iOS ending the app in the background loses forms that have no `DraftStore` draft (most forms other than notes, hours, tasks and follow-ups).

---

## Android app — WCAG 2.2 AAA audit

Scope: `android/app/src/main` (Kotlin, Jetpack Compose, Material 3; compose-bom 2024.06.00). Version 4.44.1. Audit only; nothing was built or run. Paths below are relative to `android/app/src/main/java/org/casemanagement/app/`.

### Coverage

Read in full:
- Shared pieces: `ui/Theme.kt`, `ui/Common.kt` (Heading, ErrorText, NoticeText, Announce, Loading, Page, ListRow, Field, Choice, PrimaryButton, SecondaryButton, Confirm), `ui/A11y.kt`, `ui/LockAware.kt`, `ui/Loader.kt`, `ui/Saving.kt`, `ui/TypedFields.kt`, `AppLock.kt`, `MainActivity.kt`, `AndroidManifest.xml`, `res/values*/colors.xml`, `res/values*/themes.xml`, `app/build.gradle.kts` (not the private files).
- Screens: `RootScreen.kt` (lock screen, title bar, tab bar, navigation graph, titles), `LoginScreen.kt`, `DashboardScreen.kt`, `ClientsScreen.kt` (list, filters, client record, note row, case note form to line 560), `TasksScreen.kt` (tasks, task actions, alerts, messages, conversation), `ScheduleScreen.kt` (list, session actions, complete dialog), `SignaturesScreen.kt` (lines 150 to 505: documents to sign, in-person signing), `SignatureAndUpload.kt`, `VoiceScreen.kt`, `MoreScreen.kt` (More, My account, security, offline entries), `DocumentsScreen.kt` (to line 182), `ReferralScreen.kt`, `ProgramsScreens.kt` (FormDialog), `ClientEditScreen.kt` (Tick, custom fields), `ActionCenter.kt` (glossary, help).
- Read in part (the code around every destructive or sending call, every dialog, every semantics call): `EquipmentScreen.kt`, `TrainingScreens.kt`, `V436Screens.kt`, `V437Screens.kt`, `V438Screens.kt`, `MoreTools.kt`, `AtServicesScreen.kt`, `NewSessionScreen.kt`, `GroupSessions.kt`, `TrackScreen.kt`, `ProcurementScreens.kt`, `ReportsScreens.kt`, `AfterClosure.kt`, `Api.kt` (session expiry, timeouts, notices).
- Whole-app searches (every hit looked at): hard-coded colours and alpha, text sizes, `maxLines`/ellipsis, fixed heights and sizes, every dialog/popup/sheet, toasts and snackbars, gestures (`pointerInput`, drag, long press, swipe, pull to refresh), animations, `delay`, `BackHandler`, `liveRegion`, `announceForAccessibility`, `clearAndSetSemantics`, `mergeDescendants`, custom actions, `stateDescription`, `selectable`/`toggleable`, `enabled =`, icon and image use, every button label, every API action whose name is a delete, remove, cancel, withdraw, revoke, send, submit or complete.

Not read line by line: `AiScreens.kt`, `AssessmentScreens.kt`, `TechAssessments.kt`, `OfferTimes.kt`, `AgreementsScreen.kt`, `TypedDates.kt` (parsing rules), `V435Helpers.kt` to `V438Helpers.kt`, `Parsing.kt`, `ClientExtras.kt`, `SecureStore.kt`, `MicrosoftSignIn.kt`, the unit tests. They use only the shared pieces above (the searches found no private control, colour, dialog or gesture in them).

Not opened: `android/private.properties`, `android/private-res/`.

Nothing was tested on a device. Findings marked "likely" rest on Compose/Material 3 behaviour read from code, not on a phone.

### Findings

#### AN1. Discarding an offline entry or a kept signature is not confirmed   [SC 3.3.4 AA, 3.3.6 AAA] [Severity: high] [Confidence: verified]
- Where: `ui/MoreScreen.kt:187-206` (Offline entries dialog: buttons are only "Copy" and "Discard"); `ui/SignaturesScreen.kt:306-312` ("Remove it from this phone" for a signature the server refused); `ui/SignaturesScreen.kt:285-291` ("Remove from this phone" for a prepared document).
- What a user meets: one press of Discard deletes a case note or hours entry that exists only on this phone. There is no "are you sure", no undo, and Discard sits beside Copy. The dialog also has no Close or Cancel button; the only way out without acting is Back or a tap outside.
- Evidence: `dismissButton = { TextButton(onClick = { scope.launch { api.discardQueued(item.optString("id")) ... notice = "Entry discarded." }; discard = null }) { Text("Discard") } }`. The iPhone app asks first (`ios/Sources/DashboardView.swift:650` "Discard this offline entry?").
- Fix: route Discard and both Remove buttons through `Confirm("Discard “<label>”?", "It was never sent and cannot be brought back.", "Discard", …, no = "Keep it")`; add a "Close" button to the entry dialog. Effort S. No conflict with the owner's rules (the confirmation names the item).

#### AN2. Keyboard focus is nearly invisible on buttons and rows, and invisible on the title and error summary   [SC 2.4.7 AA, 1.4.11 AA, 2.4.13 AAA] [Severity: medium] [Confidence: likely]
- Where: every screen. `ui/Common.kt:163` (ListRow `clickable`), `ui/Common.kt:244, 303, 312` (buttons), `ui/RootScreen.kt:265` (tabs), `ui/RootScreen.kt:244` and `:117`, `:217` (title, lock heading, confirmation: `.focusable()` with no indication), `ui/Common.kt:106` (ErrorText `.focusable()`).
- What a user meets: with a hardware keyboard, the focused button, row or tab is shown only by Material's 10% tint. The title and the error summary take focus on every screen and show nothing at all, so a sighted keyboard user cannot see where focus is after a screen opens or a save is refused.
- Evidence: Material 3 focus state layer is 10% of the content colour. Computed change: row or outlined button on white 1.23:1; filled button 1.32:1; dark theme 1.26:1. AAA needs 3:1 change and a 2dp perimeter. `.focusable()` draws no indicator. Text fields pass (2dp primary border, 10.4:1 light, 12.1:1 dark).
- Fix: one shared modifier, for example `Modifier.focusRing()` that draws a 3dp `primary` border (10.4:1 on white, 12.1:1 on dark) when `onFocusChanged` says focused and the input mode is keyboard; apply it in ListRow, the three buttons, Tick, the Choice rows, tabs, the title, ErrorText and the focused confirmation. Effort M. No conflict.

#### AN3. A stray tap outside a form dialog, or Back on a form screen, throws away what was typed   [SC 3.3.6 AAA; also 2.5.2 A in spirit] [Severity: medium] [Confidence: verified]
- Where: `ui/ProgramsScreens.kt:82` (`FormDialog`: `onDismissRequest = { if (!busy) onCancel() }`, used by 28 forms); the hand-built form dialogs (for example `ui/EquipmentScreen.kt:112`, `ui/TasksScreen.kt` task form via `V436Screens.kt:392`). Screens with no discard question on Back: case note (`ui/ClientsScreen.kt:417`, only `HoldBackWhileSaving`), client details, schedule a session, track details, log hours, AT service edit, article edit, evaluation report. Only three screens ask: `ui/GroupSessions.kt:85`, `ui/V436Screens.kt:312`, `ui/V437Screens.kt:511`.
- What a user meets: a hand tremor, a switch mis-scan or the Back gesture closes the form and a long note is gone with no question. The Complete-session dialog already guards against this (`ui/ScheduleScreen.kt:343`), and the iPhone's sheets cannot be swiped away (`interactiveDismissDisabled`, 25 places).
- Evidence: `AlertDialog(onDismissRequest = { if (!busy) onCancel() }, …)`; no `BackHandler` in `AddNoteScreen` apart from the saving one.
- Fix: in `FormDialog`, pass `properties = DialogProperties(dismissOnClickOutside = false)` (LockAware's wrapper needs the parameter added) and keep Back as Cancel only when nothing was typed, or ask "Discard what you typed?". Add one shared `DiscardOnBack(dirty)` helper (the GroupSessions pattern) to the form screens. Effort M. No conflict.

#### AN4. Confirmations and errors can be off screen for people who see the screen   [SC 4.1.3 AA met; 3.3.1 A, 1.4.8 AAA at risk] [Severity: medium] [Confidence: verified]
- Where: `NoticeText(notice)` placed at the top or middle of long pages while the action is far below: `ui/TasksScreen.kt:68`, `ui/DocumentsScreen.kt:76`, `ui/ClientsScreen.kt:181` (client record; the buttons that set it are up to several screens lower: releases, privacy notice, portal link, after closure), `ui/ScheduleScreen.kt:122`, `ui/MoreTools.kt:153`, `ui/MoreScreen.kt:272`.
- What a user meets: TalkBack hears "Task completed." once (good). A low-vision, Switch Access or Voice Access user who is scrolled down sees nothing change, because the message is drawn above the visible area and the page does not scroll to it. Errors do scroll into view (they take focus); notices do not.
- Evidence: `NoticeText` is a polite live region with no `bringIntoView`; `Page` is one `verticalScroll` column.
- Fix: give `NoticeText` a `BringIntoViewRequester` and call it when the message changes (no focus move, so TalkBack still hears it once). Effort S. No conflict.

#### AN5. Error text in dialogs is under 7:1 in the light theme   [SC 1.4.6 AAA] [Severity: low] [Confidence: verified]
- Where: `ui/Theme.kt:16` (`error = 0xFF9B1C1C`) on the Material 3 default dialog colour (the theme sets no `surfaceContainerHigh`, so dialogs are `#ECE6F0`); `ui/Common.kt:107` (8% error tint behind ErrorText).
- What a user meets: red error words in any form dialog are a little fainter than the rest.
- Evidence (computed): error on dialog 6.65:1; ErrorText in a dialog (error on error at 8% over `#ECE6F0`) 5.83:1. Everything else passes 7:1: page ErrorText 7.09, error on white 8.15, onSurface 17.7 / 14.5 (dialog), onSurfaceVariant 10.3 / 8.4 (dialog) / 9.0 (tab bar), primary 10.4 / 8.5 (dialog), button 10.4, notice 12.5. Dark theme: lowest is ErrorText in a dialog 7.08; primary 12.1 / 9.4, onSurfaceVariant 12.6 / 9.7, notice 8.9, error 10.9 / 8.5.
- Fix: `error = Color(0xFF7F1D1D)` (10.0 on white, 8.68 page ErrorText, 8.18 on dialog, 7.13 ErrorText in dialog). Also set `surfaceContainerHigh`, `surfaceContainer` and the other container roles in `Theme.kt` so dialogs and the tab bar stop using Material's purple-grey defaults. Effort S.

#### AN6. Voice assistant speaks replies aloud with no way to stop or turn it off   [SC 1.4.2 A] [Severity: medium] [Confidence: verified]
- Where: `ui/VoiceScreen.kt:99-108`.
- What a user meets: with TalkBack off, every reply is spoken by the phone's text-to-speech. A long reply cannot be stopped except by leaving the screen or sending another request. A Switch Access or magnifier user in a shared room has no control. TalkBack is checked once when the screen opens, so turning TalkBack on later gives double speech.
- Evidence: `if (!talkBack) tts.value?.speak(text, TextToSpeech.QUEUE_FLUSH, null, "reply")`; no stop control; `talkBack` is inside `remember { … }`.
- Fix: a "Stop speaking" button shown while speaking, and a Tick "Speak replies aloud" (kept in the store); read `isTouchExplorationEnabled` at each reply. Effort S.

#### AN7. "Working…" and "Loading…" are not announced   [SC 4.1.3 AA] [Severity: low] [Confidence: likely]
- Where: `ui/VoiceScreen.kt:204` (`if (busy) Text("Working…")`, no announcement; the wait can be up to 100 seconds, `Api.kt:464`); `ui/Common.kt:138-143` (`Loading`: no live region); `ui/Common.kt:296-308` (`PrimaryButton`: `announceBusy` defaults to false, so "Please wait…" is silent on most forms); `ui/Loader.kt:44-58` (nothing is said when loading ends).
- What a user meets: a TalkBack user presses Send and hears nothing until the reply. On a slow connection a screen says its title, then nothing, and the user must explore to learn that the list arrived.
- Evidence: as quoted. Other AI screens do announce ("Drafting…", "Working… This can take up to a minute.").
- Fix: `Announce(if (busy) "Working…" else null, key = busy)` in VoiceScreen; make `announceBusy` true by default; in `Show`, announce "<what> loaded" only when loading took more than about 2 seconds, so quick loads stay quiet. Effort S. Respects "results announced once".

#### AN8. Long field labels are cut off with "…" until the field is touched   [SC 1.4.4 AA, 1.4.8 AAA, 3.3.2 A] [Severity: low] [Confidence: likely]
- Where: `ui/Common.kt:201-210` (`maxLines = 1, overflow = TextOverflow.Ellipsis`; the full label is shown above the field only when font scale is 1.3 or more and the label is over 20 characters).
- What a user meets: at the default font size, an empty field such as "Your organisation's web address (required)" (42 characters, about 336dp at 16sp against about 296dp of room on a 360dp phone) shows "Your organisation's web address (requ…": the required marker is cut. Between font scale 1.0 and 1.29 labels of about 28 characters or more are cut. At 200% with display size largest, labels of 16 to 20 characters ("Password (required)") are cut too. TalkBack is not affected.
- Evidence: the code above; long labels at `ui/LoginScreen.kt:198`, "The authorization email, including the line Authorization Number" (`V438Screens.kt:238`), "Hours for each client who attended", "Repeat weekly for this many weeks", server-made custom-field and AT-service labels.
- Fix: decide by measuring, not by a threshold: show the full label above the field whenever it does not fit on one line (`onTextLayout { hasVisualOverflow }`), or always show the label above and drop the floating label. Effort S to M. Respects the hint rule (the text above is already hidden from TalkBack).

#### AN9. Tab labels break in the middle of a word at large text   [SC 1.4.4 AA, 1.4.8 AAA] [Severity: low] [Confidence: likely]
- Where: `ui/RootScreen.kt:255-287` (five equal tabs, 12sp label).
- What a user meets: at 200% font (24sp) "Schedule" needs about 104dp and "Clients" about 84dp, but a tab is 64 to 72dp wide, so the words wrap as "Schedul / e". Nothing is lost, but it is hard to read.
- Evidence: `Modifier.weight(1f)`, `labelMedium`, no hyphenation or scaling.
- Fix: at font scale 1.5 or more, show the tab bar as icon over label with `Hyphens.Auto` and `LineBreak.Heading`, or cap only the tab labels at 1.5 times (large-text exception does not apply, so prefer a scrolling tab row). Effort S to M.

#### AN10. Screen titles and a few buttons do not say which item they are about   [SC 2.4.8 AAA, 2.4.9 AAA, 2.4.2 A] [Severity: low] [Confidence: verified]
- Where: `ui/RootScreen.kt:289-310` (titles: "Client", "Conversation", "Training track", "Contract", "Cohort", "Referral", "Equipment item", "Device request", "AT services" for every list kind, "AT service" for every record and edit form). Buttons: `ui/AtServicesScreen.kt:48` and `:104` "Add one", `:84` "Edit"; `ui/V438Screens.kt:329` "Dismiss"; `ui/TasksScreen.kt:149` "Delete" (inside a dialog titled with the task, so mild); "Refresh" and "Search" (clear from the screen).
- What a user meets: on each new screen TalkBack focus lands on the title, so the first thing heard is "Client", not the client's name; the name is a second heading below. In the recents list and for Voice Access, "Add one" and "Edit" make sense only with the screen around them.
- Evidence: `titles[route.substringBefore('/')]`; the session note title already shows the better pattern (`sessionNoteTitle`, "Case note for Jane Doe, session on Oct 20").
- Fix: let a screen set its title once loaded (a small `ScreenTitle` holder read by `MainScreen`): "Jane Doe", "Conversation with Jane Doe", "Add a repair", "Edit repair: <title>". Rename "Add one" to "Add a <kind>", "Edit" to "Edit this <kind>", "Dismiss" to "Dismiss this authorization". Effort M.

#### AN11. Timing that cannot be turned off or extended, and a session length that is never stated   [SC 2.2.3 AAA, 2.2.6 AAA] [Severity: low] [Confidence: verified]
- Where: app lock after 2 minutes away (`AppLock.kt:14`; stated in My account, `ui/MoreScreen.kt:226`; typed text is kept, so 2.2.5 passes); server session expiry (`Api.kt:758-767`: screens are kept and the user signs in again, but nothing in the app says how long a session lasts); sign-in code 10 minutes (stated, `ui/LoginScreen.kt:253`); authenticator setup key (stated, `ui/MoreScreen.kt:324`); in-person signing two days (`ui/SignaturesScreen.kt:488`, stated only when preparing); undo of "mark as read" 15 minutes (`ui/TasksScreen.kt:169-175`, the button disappears silently and its label gives no time); toast "Still saving… Press Back again to leave." about 3.5 seconds (`ui/Saving.kt:129`).
- What a user meets: someone slow to type the code or to return to the app is timed out; most limits are for security and all but the toast keep the data. The session limit is the one a user cannot learn in the app.
- Evidence: the constants above.
- Fix: say the session length on the sign-in screen and in My account (the server already knows it; send it in `me`); put the limit in the undo button's label ("Undo, for 15 minutes"); replace the toast with an `AlertDialog` ("Still saving. Leave anyway? / Stay") so it stays until answered. The security limits themselves are a documented AAA exception to accept. Effort S.

#### AN12. Choosing a client in "Start a conversation with" opens a new screen at once   [SC 3.2.5 AAA; 3.2.2 A borderline] [Severity: low] [Confidence: verified]
- Where: `ui/TasksScreen.kt:273-275`.
- What a user meets: everywhere else a Choice only sets a value. Here picking a name navigates to the conversation with no button press. The label hints at it but does not say so.
- Evidence: `Choice("Start a conversation with", "", …) { id -> if (id.isNotEmpty()) nav.navigate("thread/$id") }`.
- Fix: keep the Choice as a value and add a button "Open the conversation", or rename the control so the action is in its label ("Open a conversation with: choose a client"). Effort S.

#### AN13. Some sends and security changes act on one press with no review or undo   [SC 3.3.6 AAA] [Severity: low] [Confidence: verified]
- Where: `ui/TasksScreen.kt:361` (Send a portal message, optionally also as a text message to the client); `ui/ReferralScreen.kt:95-101` (Close the referral: can email the referrer; Reopen exists but the email cannot be unsent); `ui/MoreScreen.kt:311` (Turn off the authenticator app: password asked, no confirmation); `ui/ScheduleScreen.kt:167-175` (Check in now); `ui/SignaturesScreen.kt:216` (Send by email: can be withdrawn).
- What a user meets: a mis-press with Switch Access or a slip of the finger sends a message or text to a client, or an email to a referrer, that cannot be taken back.
- Evidence: each calls the API directly from the button; the rest of the app uses `Confirm` (62 places) or `FormDialog`.
- Fix: `Confirm` for the text-message case ("Send this as a text message to <name> too?"), for Close the referral when the referrer will be emailed, and for turning off the authenticator app. Leave plain portal messages as they are if the owner prefers fewer steps. Effort S.

#### AN14. Dates in list rows use "Mon, Oct 20" short forms   [SC 3.1.4 AAA] [Severity: low] [Confidence: likely]
- Where: `ui/Common.kt:333` (`whenText`: "EEE, MMM d, h:mm a"), used in most list rows and confirmations.
- What a user meets: text-to-speech may read "Sat" and "Mar" as words, and a reader with a cognitive disability gets abbreviations with no expansion. `dayText` already uses full names.
- Evidence: the format string.
- Fix: keep the short form on screen if wanted, and give ListRow's spoken text the long form ("Monday, October 20, 2:30 PM"), or use the long form everywhere. Effort S.

#### AN15. Body text line spacing is under 1.5, and lines run the full width on tablets   [SC 1.4.8 AAA] [Severity: low] [Confidence: verified]
- Where: `ui/Theme.kt:35` (default Material typography: bodyMedium 14/20 = 1.43, bodySmall and labelMedium 12/16 = 1.33; bodyLarge 16/24 = 1.5 passes); `ui/Common.kt:148` (`Page` is `fillMaxWidth` with no maximum).
- What a user meets: second and third lines of every list row and the small error text are tighter than AAA asks; on a tablet or unfolded phone a paragraph can pass 80 characters a line. No text is justified (pass). Colours follow the system theme only.
- Fix: pass a `Typography` with `lineHeight = 1.5em` for bodyMedium, bodySmall, labelMedium; add `widthIn(max = 640.dp)` to `Page`. Effort S.

#### AN16. The selected tab is shown mainly by colour   [SC 1.4.1 A, 1.4.11 AA] [Severity: low] [Confidence: verified]
- Where: `ui/RootScreen.kt:270-281`.
- What a user meets: the selected tab's pill is 1.10:1 against the bar (light) and 1.51:1 (dark); the only other cue is semibold text. TalkBack is told "selected" correctly.
- Fix: add a 3dp `primary` bar above the selected tab, or use a filled icon for the selected tab. Effort S.

#### AN17. The screen title and error summary are extra stops for keyboard and Switch Access   [SC 2.4.3 A met; owner rule on extra stops] [Severity: low] [Confidence: likely]
- Where: `ui/RootScreen.kt:244`, `ui/Common.kt:106`.
- What a user meets: `.focusable()` makes the title a Tab stop and a Switch Access scan item on every screen, with nothing to do there.
- Fix: keep the focus target for TalkBack but take it out of keyboard order: `Modifier.focusProperties { canFocus = <touch exploration on or a focus request is pending> }`, or move accessibility focus with a semantics `requestFocus` action instead of input focus. Effort M. Needs a device check so TalkBack still lands on the title.

#### AN18. Fields are disabled while the AI drafts, so typed text turns faint and focus is lost   [SC 1.4.3 exempt; 2.4.3 A risk] [Severity: low] [Confidence: likely]
- Where: `ui/ProcurementScreens.kt:90`, `:386`; `ui/V437Screens.kt:184`, `:333`, `:542`, `:544`; `ui/V438Screens.kt:238`.
- What a user meets: for up to a minute the letter or narrative the user wrote is shown at 38% (2.4:1 light, 3.1:1 dark) and cannot be read by a low-vision user; keyboard focus inside the field is dropped.
- Fix: use `readOnly = true` instead of `enabled = false` (add a `readOnly` parameter to `Field`); the text keeps full contrast and focus. Effort S.

#### AN19. Features the iPhone has that Android lacks   [parity] [Severity: medium for recording, low for the rest] [Confidence: verified]
- Session recording to a case note (`ios/Sources/SessionRecording.swift`, 4.40.0) has no Android counterpart (no recording code under `android/`). For staff who cannot type a long note easily, dictating into the keyboard is the only route left on Android.
- Local reminders 30 minutes before a session and the morning follow-up count (`ios/Sources/LocalNotifications.swift`): Android has no notification code or permission, so nothing reaches a user outside the app.
- Siri/Shortcuts actions (`ios/Sources/AppIntents.swift`: "Log hours" and others): Android has no app shortcuts, so there is no voice or launcher route straight to a form.
- Confirm before discarding an offline entry (see AN1) and sheets that cannot be dismissed by accident (see AN3).
- Fix: static `shortcuts.xml` for Log hours, Add a case note, Schedule (S); notifications with `POST_NOTIFICATIONS` (M); recording (L, the owner's 12-08 decisions apply).

#### AN20. `announceForAccessibility` is used for 33 announcements   [SC 4.1.3 AA, future risk] [Severity: low] [Confidence: likely]
- Where: `ui/Common.kt:134` (`Announce`), `ui/TypedFields.kt:124`, `ui/TasksScreen.kt:82`, `ui/LoginScreen.kt:117`.
- What a user meets: nothing wrong today. The call is deprecated from Android 16 (the app targets SDK 36); announcements can be dropped when TalkBack is speaking, and they leave nothing on a braille display to re-read.
- Fix: back `Announce` with one hidden polite live-region node whose text changes, so there is a single place to change. Effort S.

### Criteria that pass

- 1.2.6 to 1.2.9, 1.4.7: no audio or video content in the app.
- 1.3.4: no orientation lock in the manifest.
- 1.3.5: email, password, new password and code fields have autofill types (`ui/A11y.kt:121-147`).
- 1.4.6 (apart from AN5): every theme pair computed, light and dark, is 7:1 or more (lowest 7.08). Signature ink is black on white.
- 1.4.4 / scaling: all text uses Material type styles (sp); no `fontSize` in dp; the only fixed height is the signature pad (180dp); the only `maxLines` is the field label (AN8); title bar and tab bar grow (`heightIn(min = …)`).
- 1.4.9: no images of text; icons are vector, the tab icons are decorative with text labels.
- 2.1.1 / 2.1.3: no long press, swipe to dismiss, pull to refresh, drag or custom action anywhere. The only path gesture is the signature pad, and a typed name is accepted instead (`ui/SignaturesScreen.kt:479-484`, `ui/ScheduleScreen.kt:354`). Nothing is reachable only through TalkBack actions.
- 2.1.2: the lock screen, the sign-in-again dialog and the in-person signing screen block Back but each has a button out (Unlock / Sign out, sign in, Hand back).
- 2.2.4: nothing interrupts except errors the user caused; sync notices are polite and do not move focus (`ui/RootScreen.kt:206-211`).
- 2.2.5: after the app lock, a session expiry or a rotation, the open screens, dialogs and typed text are kept (`ui/RootScreen.kt:74-90`, `ui/LockAware.kt`, `rememberSaveable` in forms, the signature pad's saver).
- 2.3.1 / 2.3.2: nothing flashes.
- 2.3.3: no custom animation; Material and navigation fades follow the system animation scale (Remove animations turns them off).
- 2.4.6 / 2.4.10: 188 `Heading` uses; every screen title, dialog title (except AN10's note on `Confirm`, `ui/Common.kt:320`, which has no heading mark) and section is a heading.
- 2.4.12: no sticky overlay covers focus; the title bar and tab bar are outside the scrolling area.
- 2.5.1, 2.5.4, 2.5.6, 2.5.7: no multi-point or motion input; touch, keyboard, switch and voice are all accepted.
- 2.5.5 / 2.5.8: rows, ticks, radio rows and buttons are `heightIn(min = 48.dp)`; TextButton and the Back IconButton keep Material's 48dp minimum target; tabs are 80dp; no reduced-size IconButton, no clickable Text, no chips, no bare Checkbox (`Checkbox(onCheckedChange = null)` inside a 48dp toggleable row).
- 3.1.2: Spanish text is marked with its language (`inLanguage`, `ui/Common.kt:84`).
- 3.1.3 / 3.1.4 (apart from AN14): Help and glossary explains BIRP, PAIP, SOAP, IPE, ROI, RSA, VR, VRC, Pre-ETS, OTP, SMART (`ui/ActionCenter.kt:140-156`).
- 3.2.1: focus never triggers an action; date boxes only tidy their own text on leaving.
- 3.2.3 / 3.2.4: one tab bar, one title bar, the same shared pieces everywhere.
- 3.3.1 / 3.3.3: one summary that takes focus; each error tied to its field with `error()`; required said in the label; Save stays enabled and says what is missing (`ui/A11y.kt`, `ui/Common.kt:184-308`). Matches the owner's rule 3.
- 3.3.2 / 3.3.5: hints are inside labels (rule 1) and also shown under the field; date and time formats are in the label.
- 3.3.7: nothing asks for the same information twice in one flow except the new password (allowed).
- 3.3.8 / 3.3.9: sign-in is password (paste and password managers work) plus a 6-digit code (paste and SMS/OTP autofill), or Sign in with Microsoft in the browser; no puzzle, no image test. The app lock uses the phone's own biometrics or screen lock.
- 4.1.2: tabs `selectable` with `Role.Tab`; choices `selectable` with `Role.RadioButton`; ticks `toggleable` with `Role.Checkbox`; expandable note rows say expanded/collapsed (`ui/ClientsScreen.kt:376`); the two `mergeDescendants` uses hide no control.
- Dialogs behind the lock: every `AlertDialog(` in `ui/` resolves to `ui/LockAware.kt` (no file imports Material's). The three direct ones are deliberate and show no client record: sign in again (`ui/RootScreen.kt:87`), "No screen lock" (`ui/RootScreen.kt:95`), the lock screen (`ui/RootScreen.kt:111`). In-person signing uses `hiddenWhileLocked` (`ui/SignaturesScreen.kt:439`).
- Colour-only meaning: none found in lists; "Unread:", "Not accepted:", status words are text.

### Not applicable

- 1.2.x, 1.4.7: no media.
- 2.1.4: no single-key shortcuts.
- 2.4.1, 2.4.5: single-app navigation; tabs, More and Search give several routes.
- 3.1.6: no words whose meaning depends on pronunciation.
- 1.3.6: Compose has no purpose metadata beyond roles and autofill types, which are set.

### Needs a human or a device

- TalkBack: that a `NoticeText` that appears (new node, polite live region) is spoken once, and is not spoken over the title when a screen opens with a notice already on it (Dashboard update notice, offline copy notice).
- TalkBack: that the field label set through `clearAndSetSemantics { text = … }` is read once with its hint, and the error once.
- Hardware keyboard: AN2 as described; whether long read-only text (an agreement, a signed copy, a knowledge-base article, an AI result) can be scrolled with the keyboard when there is no focusable item inside it (Compose 1.6 `verticalScroll` may not take Page Down).
- Switch Access: scan order with the title stop (AN17); the signature pad as a scan item.
- Font scale 200% with display size largest: AN8 and AN9; the three-button dialogs (Complete session); the Choice button with a long current value.
- High-contrast text and colour correction: Compose text does not get the system's high-contrast outline on older Android versions; check on Android 14 to 16.
- Reading level (3.1.5): wording is plain and short throughout; server-sent text (agreements, AI output) was not judged.
- Dark theme: computed only; the signature pad stays white by design.

---

## Website (visual and time-based side) — WCAG 2.2 AAA audit

Auditor WEB-V. Version 4.44.1. Code reading only; nothing was run in a browser.

### Coverage

Read in full:
- `public/assets/styles.css` (all 503 lines), `low-vision.js`, `session-timeout.js`, `session-forms.js`, `earcons.js` (head), the timing parts of `voice.js`.
- `public/inc/layout.php` (header, low-vision bar, flash messages, timeout dialog, voice assistant styles, footer, badges), `inc/accessibility.php` (brand colour check), the session and CSRF parts of `inc/bootstrap.php`, `ping.php`.
- Every `<style>` block and every inline `style=` in `public/` (16 files with a style block): `messages.php`, `vrc.php`, `portal.php`, `followups.php`, `analytics.php`, `equipment_labels.php`, `survey.php`, `programs.php`, `pipeline.php`, `funder_report.php`, `report.php`, `accessible_copy.php`, `inc/document.php`, `inc/portal_history.php`, `inc/records_privacy.php`, `inc/report_builder.php`.
- Timing: `login.php`, `verify.php`, `passkey.php`, `forgot.php`, `reset.php`, `sso.php`, `vrc.php`, `portal.php`, `consent.php`, `release.php`, `sign.php`, `survey.php`, `ack.php`, `inc/staff_accounts.php`, `inc/client_notices.php`, `inc/counselor_portal.php`, `inc/settings_admin.php`, `inc/lists.php`; every `setTimeout`, `setInterval`, meta refresh and `location.reload` in `public/`.
- Email wording: all built-in templates in `inc/core.php` (lines 320 to 436), the reset and invitation emails.
- Installer: the style block and form controls of `dist/install.php`.
- Stand-alone pages that do not use the shared layout: `inc/document.php`, `calfeed.php`, `inc/security.php` (Return to the app), the two error pages in `inc/bootstrap.php`.

Contrast: 110 text/background and focus-ring pairs were computed from the real values (light, dark, the four low-vision palettes, badges, alerts, buttons and their hover states, links on every surface, placeholders, message bubbles, hints, installer). The script and its output are in `a temporary file (wv/c.py`.)

Target size: measured from the CSS rules, then pattern searches across all 150 pages for links and controls that the rules miss (links inside `div`, `span`, `strong`, headings, table cells, list items; checkboxes and radios outside a label; pagination; `.btn-link`).

Not covered:
- Nothing was rendered. Reflow at 200%, real pixel sizes, and what printers do with dark themes need a browser.
- Pages were sampled by pattern, not read top to bottom, apart from the files listed above.
- PDFs were checked for colour only, not layout.
- `private/` and the other closed paths were not opened.

### Findings

#### WV-1. In the dark theme, a link on an equipment label goes pale blue on white when the pointer is over it   [SC 1.4.3 AA, 1.4.6 AAA] [Severity: medium] [Confidence: verified]
- Where: `public/assets/styles.css:37` (`:root[data-theme="dark"] a:hover { color: #c9dcff }`, specificity 0,3,1) beats `public/equipment_labels.php:49` (`:root .label a { color: #1e3a8a }`, specificity 0,2,1). The label keeps a white background in the dark theme (`equipment_labels.php:42`).
- What a user meets: a low-vision mouse user in the dark theme points at an item name on the QR labels page and the name almost disappears.
- Evidence: `#c9dcff` on `#ffffff` = 1.38:1. Not hovered it is `#1e3a8a` on white, 10.4:1. The existing browser test (`tests/accessibility_browser.js:138-150`) checks the link at rest only.
- Same cause, light theme: `styles.css:162` (`a:hover { color: var(--brand-dark) }`, 0,1,1) beats `.skip-link { color: #fff }` (0,1,0, `styles.css:88-91`), so a focused skip link under the pointer is navy on navy, 1.0:1.
- Fix: add `:root .label a:hover { color: #1e3a8a; }` to the label styles and `.skip-link:hover { color: #fff; }` to `styles.css`. Effort S. No conflict with the owner's rules.

#### WV-2. The verification step stops after 15 minutes, which the page does not say, and it can contradict the time the page does give   [SC 2.2.1 A, 2.2.3 AAA] [Severity: medium] [Confidence: verified]
- Where: `public/verify.php:8-13` (fixed 900 seconds), `verify.php:224-227` (the hint), `public/inc/settings_admin.php:20` (code lifetime can be set from 3 to 30 minutes).
- What a user meets: the hint says "The code expires N minutes after it was sent" (or, for an authenticator app, "This sign-in expires N minutes after you entered your password"). With N set above 15, the sign-in is stopped at 15 minutes while the page promised up to 30. The user is sent back to the password step with no warning first.
- Evidence: `if (!$pendingId || (time() - (int)($_SESSION['pending_at'] ?? 0)) > 900)`; the hint uses `otp_expiry_minutes` only. "Send a new code" resets the 15 minutes (`verify.php:74`), but an authenticator-only account has no such control.
- Fix: make the limit `max(15, otp_expiry_minutes)` minutes, and say the real limit inside the existing label hint (no new line or stop, so it respects the hints-in-labels rule). Effort S.

#### WV-3. Time limits remain throughout, so 2.2.3 No Timing cannot be claimed   [SC 2.2.3 AAA] [Severity: medium] [Confidence: verified]
- Where, with the limit each one sets:
  - Staff idle sign-out, 5 to 480 minutes, installer default 30: `inc/settings_admin.php:19`, `inc/bootstrap.php:699-713`, `dist/install.php:482`. Warned 2 minutes ahead and extendable (`inc/layout.php:243-267`).
  - Emailed sign-in code, 3 to 30 minutes: `login.php:116-117`, `verify.php:68-69`.
  - Verification step, 15 minutes: `verify.php:9` (see WV-2).
  - Passkey sign-in, 10 minutes: `passkey.php:195`.
  - Password reset link, 30 minutes, fixed: `forgot.php:32`, `users.php:191`. Invitation link, 7 days: `inc/staff_accounts.php:20`.
  - Lockouts of 15 minutes after wrong or repeated codes: `login.php:67-70`, `verify.php:92-120`, `vrc.php:113-123`.
  - Counselor portal: code 10 minutes and 5 tries (`vrc.php:145`), session 60 minutes idle with a 5-minute warning (`vrc.php:564-575`).
  - Microsoft sign-in from the apps, 15 minutes and 5 minutes: `sso.php:95`, `sso.php:335`.
- What a user meets: someone who reads slowly, uses braille, or must switch between the mail program and the browser with a screen reader can run out of time. The 30-minute reset link is the tightest one for a person who needs help to read their email.
- Evidence: as listed. All of these are security limits and all are stated to the user, except the 15-minute step.
- Fix: AAA allows no exception for security limits, so state this as a known partial conformance in the conformance report. Smallest real gains: make the reset link lifetime a setting (for example 30 minutes to 24 hours), and fix WV-2. Effort S. No conflict with the owner's rules.

#### WV-4. The client portal's "Add to calendar" link is about 25 pixels high   [SC 2.5.5 AAA] [Severity: medium] [Confidence: verified]
- Where: `public/portal.php:967` (`<div style="margin-top:.3rem"><a href="portal.php?…ics=…">`), one per upcoming session.
- What a user meets: a client with a tremor or low vision has a thin strip to hit, directly above the "Request a new time" and "Ask to cancel" buttons.
- Evidence: the 44-pixel rules need the link to be a direct child of `li`, `p`, `td`, `dd` or a heading (`styles.css:352-365`, `458-462`). This link is `li > div > a`, so it gets none. Its height is one line: 16px × 1.55 = 24.8px.
- Fix: add `class="tap"` to the link (`.tap` already gives `min-height: 2.75rem`, `styles.css:462`). Effort S.

#### WV-5. Other targets under 44 by 44 pixels   [SC 2.5.5 AAA] [Severity: low] [Confidence: verified]
- Where:
  - `public/invoices.php:421`: `<input type="month">`. No rule in `styles.css:214-216` or `232-234` names this type, so it has the browser's small box (about 21px high), no full width, no 2px border and no dark-theme style.
  - `public/assets/voice.js:195-205`: the link added after a voice assistant reply sits in a `span` inside `.vmsg` at `.85rem`, about 21px high.
  - `dist/install.php:701`: the `<select id="hipaa">`. The installer rule is `input:not([type=checkbox]),button{min-height:44px}` (`install.php:596`), which leaves selects out; it also keeps the browser's small font.
  - `dist/install.php:656`: links in the installer's error summary, one line high (24px).
  - Stand-alone pages with bare links: `public/inc/document.php:44` (Dashboard / Go to main menu), `public/calfeed.php:30`, `public/inc/security.php:296` (Return to the app).
- What a user meets: small targets in a few less-used places.
- Evidence: as above. For comparison, every checkbox and radio in `public/` (141) is inside its label, which has a 44px minimum (`styles.css:366-368`); `.btn-link` controls are real buttons and get 44px (`styles.css:343`); table, list, heading, breadcrumb, footer and pagination links are covered.
- Fix: add `input[type="month"]` to the two input rules and to the dark-theme rule (`styles.css:373`); give `.vfab-log a` `display:inline-flex; min-height:2.75rem; align-items:center`; add `select` to the installer rules and give its `.err a` a 44px minimum; give the three stand-alone pages `a{display:inline-block;min-height:44px;line-height:44px}`. Effort S.

#### WV-6. Emails with signing, survey and receipt links do not say when the link stops working   [SC 2.2.3 AAA; also good practice for 2.2.6] [Severity: medium] [Confidence: verified]
- Where: templates `consent_request`, `release_request`, `sign_request`, `survey_invite`, `report_cover` and their Spanish versions in `public/inc/core.php:332-340`, `392-394`, `402-404`, `411-419`, `429-431`. Limits: `sign_link_days` 60 by default and as low as 1 (`inc/lists.php:70`, applied at `consent.php:49`, `release.php:62`, `sign.php:48`); `SURVEY_LINK_DAYS` (`survey.php:39`); 180 days for the report receipt (`ack.php:23`).
- What a user meets: a guardian or client who puts the email aside finds "Link not recognized" later, with no warning. An administrator can set signing links to one day.
- Evidence: the portal, sign-in code, reset and counselor code emails do state their limits (`core.php:327`, `330`, `399`; `forgot.php:37`). These five do not.
- Fix: add a `{days}` or `{date}` placeholder and one sentence ("This link works until {date}.") to each template. Effort S to M (templates, Spanish, the template editor's placeholder list).

#### WV-7. Reading without pressing keys counts as being idle   [SC 2.2.3 AAA, supports 2.2.1 A] [Severity: low] [Confidence: verified]
- Where: `public/assets/session-timeout.js:169-174`. Only `input`, `keydown`, `pointerdown` and `focusin` keep the session alive.
- What a user meets: a person reading a long record with the mouse wheel, a touch scroll, a switch, or a screen reader's browse mode (which often passes no key events to the page) is treated as away. The "Are you still there?" dialog then takes focus from their reading place.
- Evidence: no `scroll`, `wheel` or `touchmove` listener. The dialog does return focus to where it was (`session-timeout.js:70-78`).
- Fix: add `scroll` and `wheel` (passive, capture) to the list; the existing throttle already limits pings. Effort S.

#### WV-8. Stand-alone documents do not meet the paragraph spacing and line length of 1.4.8   [SC 1.4.8 AAA] [Severity: low] [Confidence: verified]
- Where: `public/inc/document.php:46` (line-height 1.6, paragraphs keep the browser's 1em gap; needs 2.4em), `public/accessible_copy.php:33` (same), `public/inc/portal_history.php:27` (line-height 1.6, 44rem, default paragraph gap), `public/inc/records_privacy.php:509` (line-height 1.5, 48rem wide with no cap on paragraph width, so about 95 characters a line), `dist/install.php:597` (44rem, about 88 characters).
- What a user meets: the reading copies made for clients ("Your records", portal history, accessible copies) have tighter paragraph gaps and longer lines than the main site, and no low-vision bar to change them.
- Evidence: the main site sets `main p { margin-block: 0 2.325em }` and `max-width: 70ch` (`styles.css:156-157`); these pages do not.
- Fix: add `p{max-width:70ch;margin:0 0 2.4em}` (and `li,dd{max-width:70ch}`) to each of these style strings. Effort S.

#### WV-9. Blocks that are not paragraphs can run past 80 characters, even with "Narrow reading width" on   [SC 1.4.8 AAA] [Severity: low] [Confidence: likely]
- Where: `public/assets/styles.css:156` (the 70ch cap covers `main p`, `.hint`, `dd` only), `styles.css:433` (`main.wrap { max-width: 48rem }`, about 96 characters at the default font).
- What a user meets: long list items, alert messages, table cells and labels can span the full 68rem page, or 48rem with the narrow setting.
- Evidence: `.alert` is a `div`; `li` and `label` have no cap. A user can still narrow the window, which WCAG accepts, so this is a weak failure.
- Fix: extend the cap to `main li, .alert, label, caption`, or change the narrow setting to `max-width: 40rem`. Effort S. Check that buttons in list rows still sit where expected.

#### WV-10. Menu hints keep a line height under 1.5 and ignore "More text spacing"   [SC 1.4.8 AAA] [Severity: low] [Confidence: verified]
- Where: `public/assets/styles.css:488` (`.nav-hint { line-height: 1.45 }`), `styles.css:478` (`.nav-group-title { line-height: 1.3 }`).
- What a user meets: the pop-up sentence under each menu link is set tighter than the rest of the site, and stays that way when the user turns on More text spacing (`styles.css:431` sets it on `body`, the hint overrides it).
- Fix: use `line-height: 1.5` on `.nav-hint`, and add `:root[data-vision-spacing="true"] .nav-hint { line-height: 1.8 }`. Effort S.

#### WV-11. The Menu button's three bars vanish in the low-vision palettes   [SC 1.4.11 AA (weak: the word "Menu" stays)] [Severity: low] [Confidence: verified]
- Where: `public/assets/styles.css:128-137` (bars are `background: #fff`, or `var(--brand-dark)` when open) and `styles.css:443` (`--brand-dark: var(--vision-bg)`).
- What a user meets: in "Black on white" and "Dark on cream" the closed icon is white on white or cream; when the menu is open it is the background colour in all four palettes. The button's text label remains.
- Fix: `:root:is([data-vision-palette=…]) .nav-toggle-bars, …::before, …::after { background: var(--vision-ink) !important; }`. Effort S.

#### WV-12. No print styles for ordinary pages; the label sheet prints the page buttons   [Print; SC 1.4.8 spirit] [Severity: low] [Confidence: likely]
- Where: `public/assets/styles.css:452` is the only print rule in the shared sheet (it hides the low-vision bar). `public/equipment_labels.php:50` hides `.site-header`, `.site-footer` and `.no-print` only.
- What a user meets: printing any staff page puts the header, whole menu, Go back / Dashboard / Go to main menu buttons, breadcrumbs and the voice assistant button on paper. Wide tables are cut off at the page edge, because `.table-scroll { overflow-x: auto }` (`styles.css:265`) stays on in print. The QR label sheet prints the three page buttons (`nav.cms-page-navigation`, `layout.php:90`), the breadcrumbs and the microphone button above the labels. In the dark, black and yellow palettes the light text colours stay, so the result depends on the browser's ink-saving behaviour.
- Evidence: `inc/document.php:46` already does this correctly for its own tables (`@media print{.scroll{overflow:visible}}`).
- Fix: one block in `styles.css`: `@media print { .site-header, .cms-page-navigation, .breadcrumbs, #voice-fab, .site-footer nav, .timeout-dialog { display:none !important } .table-scroll { overflow: visible } :root { --ink:#000; --ink-soft:#000; --bg:#fff; --card:#fff; --brand:#000 } body, main, .card, table, th, td { background:#fff !important; color:#000 !important } }`. Effort S to M (check a few printed pages).

#### WV-13. PDFs use the brand colour as text without the 7:1 check the website applies   [SC 1.4.6 AAA] [Severity: low] [Confidence: verified]
- Where: `public/inc/settings_admin.php:143-147` (`brand_rgb()` reads `color_dark` raw), used for headings in `invoice_pdf.php:109`, `funder_report.php:90,108`, `outcomes.php:149-217`, `client_export.php:44,66`, `inc/eval_report.php:108,139`. Saving a colour is accepted at 4.5:1 (`settings_admin.php:114`).
- What a user meets: with the default navy nothing is wrong (10.4:1). If an administrator picks a colour between 4.5:1 and 7:1, the website quietly falls back to navy (`inc/accessibility.php:50-52`), but 12pt headings in PDFs print in the weaker colour.
- Fix: have `brand_rgb()` pass the value through `accessible_brand_color()`, or raise the save check to 7:1 so the site and PDFs agree. Effort S.

#### WV-14. A voice assistant reply shown as text stays at most 8 seconds before the page changes   [SC 2.2.3 AAA] [Severity: low] [Confidence: verified]
- Where: `public/assets/voice.js:261` (`readTime`: 0.8s + 60ms a character, capped at 8s), used at `voice.js:282-284` and `394`.
- What a user meets: with spoken replies off, or in the "Max" loudness mode meant for deaf-blind users, a reply such as "Opening …" is on screen briefly and then the page moves. A braille reader may not finish it. Outside conversation mode the reply is not shown again on the next page (`voice.js:662-669`).
- Fix: when replies are shown as text, do not move on a timer; put a "Continue" button after the reply, or show the last reply again on the new page. Effort M. The button must be a real control in the tab order, not an extra help line.

#### WV-15. After a server-side sign-out, chosen files are lost when the user signs in again   [SC 2.2.5 AAA] [Severity: low] [Confidence: verified]
- Where: `public/inc/bootstrap.php:252-262` (`stash_resume` keeps typed text and lists, not uploads), message at `bootstrap.php:712`.
- What a user meets: text comes back after signing in again; a chosen file has to be picked again. The site says so in advance (`login.php:152`, `layout.php:255`). The usual path avoids it: `session-forms.js` checks the session before sending and keeps the live form, files included.
- Fix: none needed beyond the current wording, unless uploads are to be parked server-side. Report as a known limit. Effort L if changed.

#### WV-16. Wording in emails assumes speed or a mouse   [SC 2.2.3 spirit, 3.1.5] [Severity: low] [Confidence: verified]
- Where: `public/inc/core.php:333` ("It takes about a minute"), `core.php:393` ("three quick questions, under a minute"), `core.php:403` ("one click"), and the Spanish versions at `412` and `430`.
- What a user meets: a time promise that does not hold for many assistive technology users, and "click" for people who do not click.
- Fix: drop the time claims; say "choose this link". Effort S.

### Criteria that pass

- 1.4.6 Contrast (enhanced), website: every default text pair is 7:1 or better. Lowest values: installer hint 7.3; dark danger button `#ff9d9d` on `#2a2a3c` 7.07; success text `#065f46` on `#ecfdf5` 7.29; placeholder `#555` on white 7.46; menu button text on the 12% white overlay 7.41; dark hint text on `#262636` 7.62. Palettes: cream 14.4, yellow 17.2, black and white 21. Exceptions: WV-1, WV-13.
- 1.4.6, custom brand colours: `accessible_brand_color()` (`inc/accessibility.php:38-62`) rejects anything under 7:1 on the five light surfaces and the header overlay; the darkest surface checked (`#eef1f6`) is darker than the page background, row hover and info alert, so those pass too.
- 1.4.8 Visual presentation, main site: line height 1.55, paragraph gap 2.325em (1.5 times), 70ch paragraphs, no justified text anywhere, seven colour palettes, text size to 200% with the layout switching to one column (`styles.css:410-430`, `low-vision.js:41-45`), browser test for no sideways scroll at 200% (`tests/accessibility_browser.js:103`). Exceptions: WV-8 to WV-10.
- 1.4.9 Images of text: none. Images are app icons, QR codes (SVG) and handwritten signatures.
- 2.2.4 Interruptions: no polling, no auto-refresh, no `setInterval`, no meta refresh, no toast that disappears. Flash messages stay. The only unrequested dialog is the sign-out warning, which protects data.
- 2.2.5 Re-authenticating: typed input is kept and refilled for the same account for a day (`bootstrap.php:252-282`); the live form is kept in the page (`session-forms.js`); the counselor portal keeps a typed message (`vrc.php:573`). Limit: WV-15.
- 2.2.6 Timeouts: the sign-in page states the idle limit and what happens (`login.php:152`); the counselor portal states its 60 minutes (`vrc.php:214`); the client portal has no idle limit; public forms keep typed input when a page was open too long (`bootstrap.php:491-496`).
- 2.3.2 Three flashes: the only repeating animation is the microphone pulse at 0.9 times a second (`layout.php:311-312`).
- 2.3.3 Animation from interactions: `prefers-reduced-motion` removes all animation and transitions (`styles.css:335-337`), and the Reduce motion setting does the same (`styles.css:436`). No smooth scrolling.
- 2.4.12 Focus not obscured (enhanced): no sticky or fixed header, footer or banner. The only fixed element is the modal sign-out dialog, which holds focus. The voice assistant is in the page flow (`layout.php:309`). `scroll-margin-block: 1rem` on focus (`styles.css:378`).
- 2.4.13 Focus appearance: 3px solid ring, 2px offset, on every element (`styles.css:166-170`). Ring against its surface: 15.9:1 light, 10.1 to 11.1 dark, 6.2 amber on the header, 14 to 21 in the palettes, Highlight in forced colours. On navy message bubbles the dark ring is weak (1.65:1) but the 2px white band inside it is 10.4:1.
- 2.5.5 Target size, shared rules: buttons, `.btn`, `summary`, inputs, selects, file pickers, menu links, tabs, breadcrumbs, footer links, table and list links, heading links, checkbox and radio labels all have a 44px minimum (`styles.css:228-257`, `343-368`, `458-470`). Exceptions: WV-4, WV-5.
- 2.5.6 Concurrent input mechanisms: no touch, pointer-type or hover media detection; no zoom lock in any viewport tag.

### Not applicable

- 1.2.6, 1.2.7, 1.2.8 (sign language, extended audio description, media alternative): the website has no video or recorded audio. Session recordings stay on the staff device; the site stores neither audio nor transcript (`inc/recordings.php:9-15`).
- 1.2.9 Audio-only (live): none on the website. Online sessions run in Zoom or Teams, outside the site.
- 1.4.7 Low or no background audio: the only audio is short cue tones and spoken replies of text that is also on screen; both can be turned off.

### Needs a human or a device

- Session files on the server. The site sets `session.gc_maxlifetime` to 48 hours at run time (`inc/bootstrap.php:114`) and uses the default save path. On Debian and Ubuntu the system's own cleaner reads `php.ini` (24 minutes by default) and ignores the run-time value. If the live server works that way, staff sessions end after about 24 minutes idle whatever the setting says, and public forms left open longer return "This page had been open too long". Check `session.gc_maxlifetime` in the server's `php.ini`, or give the site its own `session.save_path`.
- Print a staff page, a report and the label sheet from Safari and Chrome in the dark theme and the yellow palette (WV-12).
- At 200% text size and at 320px width, check the client record, schedule, invoices and the client portal for sideways scrolling and clipped focus rings inside `.table-scroll` and the message thread (`messages.php:182`).
- Hover the pointer over a label link in the dark theme to confirm WV-1 on screen.
- The focus ring on a file link inside a navy message bubble (`messages.php:146`, `vrc.php:525`, `portal.php:1281`): confirm the white inner band is visible in Safari.
- Whether a menu hint opened by a resting pointer can cover the keyboard-focused link in the row below it (`styles.css:485-490`).

---

## Website structure, semantics, forms and language — WCAG 2.2 AAA audit

Auditor WEB-S. Version 4.44.1. Read-only: nothing was edited, built or run. Paths are under ``.

### Coverage

Read in full or nearly so:
- Shared parts: `public/inc/layout.php`, `inc/navigation.php` (menu, access keys, breadcrumbs), `inc/accessibility.php`, `inc/bootstrap.php` (language switch, required mark, error summary, field errors), `inc/core.php` email templates (lines 318-456), `inc/wording.php`, `assets/navigation.js`, `assets/select-display.js`, `assets/date-entry.js` (first half), `assets/low-vision.js` (size control).
- Sign-in: `login.php`, `verify.php`, `forgot.php`, `reset.php`, the counselor code page in `vrc.php`, passkey parts of `account.php`.
- Client and public pages: `portal.php` (page body 800-1419), `community_referral.php` (form 440-760), `consent.php`, `release.php`, `sign.php`, `survey.php` (strings), `privacy.php`, `help.php` (all, with the glossary), `accessibility.php`.
- Installer and admin: `dist/install.php` (page markup 590-733), `public/update.php`, `public/upgrade.php`, parts of `users.php`, `admin.php`, `settings.php`, `system_health.php`, `trash.php`.
- Staff pages, by pattern search across all 274 PHP files, then read in context where a search hit: every `onchange`/`change` listener, every `target="_blank"`, every `autofocus`, every redirect or reload in script, every `confirm(`, every destructive or sending submit button, every link with generic text, every `<table>`, `<th>`, `<progress>`, `<abbr>`, every unlabelled input candidate, every `page_header()` call (title, menu key, breadcrumb parents), heading counts per page, autocomplete tokens on personal-data fields, required marking on every required field.
- Reading level: Flesch-Kincaid grade computed by script on the real English text of the portal, referral form, consent, release, sign, survey, privacy notice, help, staff guide, sign-in and counselor code pages, and read by eye for the email templates.

Not covered: `public/api.php` and `inc/api_*.php` (app API, no pages); PDF output (`inc/fpdf`, `invoice_pdf.php`); the body of most report pages beyond the pattern searches; Spanish text quality and Spanish reading level; contrast, target size, focus appearance, timing and motion (other auditors); anything in `private/`. Nothing was run in a browser or with a screen reader.

The A/AA base is strong. Searches found no table without a caption or label, no `<th>` without scope, no unnamed input, no link with generic text and no hidden context, no select that submits or navigates, no new tab without a warning, no canvas, drag and drop or custom ARIA widget on the website. Most findings below are AAA polish or consistency.

### Findings

#### WS-1. The same page has two or three different names (menu, title and breadcrumb, heading)   [SC 3.2.4 AA, 2.4.8 AAA, 2.4.2 A] [Severity: medium] [Confidence: verified]
- Where: menu labels in `public/inc/navigation.php:12-41`; titles and h1 in each page:
  - "Notifications" (menu, `inc/layout.php:168`) → title, breadcrumb and h1 "Alerts" (`notifications.php`, h1 line 46)
  - "Intake progress" → title and breadcrumb "Pipeline" → h1 "Intake pipeline" (`pipeline.php`)
  - "Client portal requests" → title "Client requests" → h1 "Client self-service requests" (`portal_requests.php:174`)
  - "Authorizations & compliance" → title "Compliance" → h1 "Authorization & compliance" (`compliance.php`)
  - "Session schedule" → title "Schedule"; "Task list" → "Tasks"; "Client records" → "Clients"; "Staff knowledge base" → "Knowledge base"; "Group programs" → "Programs"; "Dashboard" → h1 "Caseload Dashboard" (`index.php`); "Accommodation assessments" → title "Accommodations" → h1 "Job accommodation & worksite assessments" (`accommodations.php:310-312`); "Users" title → h1 "User management" (`users.php:489-491`)
  - title "Training report" → h1 "Training progress report" (`report.php:220`); title "Amendment request" → h1 "Authorization amendment request" (`amendment_request.php:208`); title "Guided intake" → h1 "AI-guided assessment intake" (`intake.php:173`); title "AT recommendations" → h1 "AI assistive-technology recommendations" (`recommend.php:44-47`)
- What a user meets: A screen reader user chooses "Notifications" and lands on a page announced as "Alerts". The breadcrumb can read "Dashboard / Intake progress / Pipeline" for one place. It is hard to be sure the right page opened.
- Evidence: `cms_breadcrumb_html()` prints the menu label as the parent and the page title as the current item (`inc/navigation.php:63-81`), so both names show in one trail when a page has `id`, `view`, `kind` or `tab` in its address.
- Fix: pick one name per page and use it for the menu label, `page_header()` title and h1. Effort S (wording only; update the tests that assert headings). No conflict with the owner's rules.

#### WS-2. Record sub-pages do not name the client in the title, and the breadcrumb skips the client and track   [SC 2.4.8 AAA, 2.4.2 A] [Severity: medium] [Confidence: verified]
- Where: `report.php` (`page_header('Training report', $user, 'clients')`, h1 line 220), `amendment_request.php` (h1 208), `eval_report.php` (title "Evaluation report"; h1 line 72 does name the client), `recommend.php:44`, `intake.php` (h1 173), `progress_review.php`, `score_assessment.php`, `homework_edit.php`, `curriculum.php` ("Competency: name"), `accommodations.php:224` ("Worksite assessment"), `client_merge.php`, `client_export.php`. None passes `$parents` to `page_header()`.
- What a user meets: Two browser tabs for two clients both read "Training report". The breadcrumb says "Dashboard / Client records / Training report", so it does not say whose report this is or offer the way back to the client or the track. A separate hand-made "← Back to …" link is the only route.
- Evidence: compare `track.php:681` and `client_edit.php:476`, which pass `[['client.php?id=…', name], …]` and name the record in the title.
- Fix: add the client (and track) to the title and pass them as `$parents`, as `track.php` does. Then the hand-made back links can go, which removes a tab stop. Effort S.

#### WS-3. "AT" is read as the word "at" in headings, titles, links and buttons   [SC 3.1.6 AAA, 3.1.4 AAA] [Severity: low] [Confidence: likely]
- Where: h1 and title "AT services" (`at_services.php:13-14, 74-78`), "AT recommendations" (`recommend.php:20-21, 44`), "AT evaluation report" (`eval_report.php:72`), "AT Act report" (`at_act_report.php:60, 70`, `help.php:125`), "AT services and learning" (`client.php:1269`), "AI AT recommendations" (`client.php:1920`), label "AT Act type" (`equipment.php:686`). About 150 uses of "AT" in page text.
- What a user meets: VoiceOver and JAWS say "at services", "A I at recommendations". The brand name already gets a fix for this (`brand_short_html()`, `inc/layout.php:5-9`), but headings do not.
- Evidence: plain text "AT" with no `<abbr>` and no spelled-out form; the menu itself says "Assistive technology services" in full.
- Fix: write "Assistive technology" in headings, titles and buttons (matches the menu), or give "AT" the same hidden "A T" treatment as the brand. Effort S-M. Keeps the owner's rules: no extra stops.

#### WS-4. Abbreviations with no expansion and no glossary entry   [SC 3.1.4 AAA] [Severity: low] [Confidence: verified]
- Where: the glossary is `help.php:253-350` (32 terms: AAC, AI, AT, BIRP, CART, CCTV, CSV, EFT, IPE, KB, MB, NPS, OTP, PAIP, PDF, PO, Pre-ETS, ROI, RSA, SMART, SOAP, VR, VRC, WPM and others). Not in it and not expanded where used:
  - HIPAA: client-facing, `privacy.php:60, 162-163` ("Your rights under HIPAA")
  - 2FA: `admin.php:313` (expanded there), `dist/install.php` finish steps (not expanded)
  - QR (`equipment.php:612`), CalDAV (`account.php:501, 535, 562`), JSON (`account.php:566, 573`), IP address (`audit.php:316-347`), HTML ("Download accessible HTML", `eval_report.php:106`, `invoices.php:498`), WCAG and VPAT (`accessibility.php`, WCAG is expanded in the body text), RSA-911 (menu hint in `inc/navigation.php:35`; explained only on `rsa_report.php:152`), A2P 10DLC, SID (`help.php` admin guide)
- What a user meets: A client reading the privacy notice meets "HIPAA" with no meaning given and no entry under Common terms.
- Evidence: `grep '<abbr'` finds only 12 uses in 6 files; everything else relies on the glossary linked in the footer (`inc/layout.php:341`), which is a valid technique only for terms that are in it.
- Fix: add HIPAA, 2FA, QR, HTML, IP, CalDAV, JSON, WCAG and RSA-911 to `$glossary`; write "the federal health privacy law (HIPAA)" once in the privacy notice. Effort S.

#### WS-5. The footer help link is the same on almost every page; only four public pages get their own section   [SC 3.3.5 AAA] [Severity: low] [Confidence: verified]
- Where: `inc/layout.php:340-342` maps only `portal.php`, `consent.php`, `community_referral.php` and `survey.php` to a section of `help.php`. `release.php`, `sign.php`, `vrc.php`, `access_bookings.php` and every staff page get plain `help.php`. The staff menu has one "User guide" link (`inc/navigation.php:38`). Only `index.php` and `system_health.php` link to a guide section.
- What a user meets: On a staff form, "Help" opens the top of a very long guide (about 11,000 words), not the part about this form. The release and document-signing pages have no help section at all (`help.php:69-86` lists the topics).
- Evidence: field hints inside labels are widespread and good, so this passes 3.3.5 through instructions on most fields; the gap is page-level help.
- Fix: extend the map so each page's help link lands on its guide section (the ids already exist in `staff_guide_topics()`), and add short "Signing a release" and "Signing a document" sections. It changes the target of an existing link, so it adds no line or stop. Effort S-M.

#### WS-6. Confirmations that do not name the item   [SC 3.3.6 AAA; owner rule "confirmations name the item"] [Severity: medium] [Confidence: verified]
- Where (the text of each `confirm()`):
  - `templates.php:518` "Delete this instrument and its items?"
  - `programs.php:269` "Remove this student from the cohort?"; `programs.php:360` "Delete this session and its attendance? …"
  - `curriculum.php:301` "Remove this skill?"
  - `contracts.php:243` "Remove this deliverable?"; `contracts.php:275` "Remove this spend entry?"
  - `kb.php:97` "Delete this article permanently? …"
  - `account.php:599` "Remove this passkey? …"
  - `users.php:566` "Sign this user out of the app on every phone and Mac?"
  - `schedule.php:732-733` "Cancel this session and every later session in its weekly series? …", "Cancel this group session for every client in it? …"
  - `access_bookings.php:219` "Set this booking to Cancelled? …"
  - `track.php:1274` "Mark this homework completed? …"; `track.php:938` "Create an invoice from all unbilled entries … on this track …"
- What a user meets: The button says "remove Maria Lopez" (hidden text), but the dialog that follows says only "Remove this student from the cohort?". In a native dialog the page is gone from the screen reader's view, so a blind user cannot check which row they are about to delete.
- Evidence: other pages do it properly, for example `trash.php:125` ("Permanently delete {name}? This cannot be undone."), `credentials.php:86`, `custom_reports.php:83`, `portal.php:965-966`.
- Fix: build each message with `json_encode()` and the item's name, as `trash.php:125` does. Effort S.

#### WS-7. One-press actions with no check, no confirmation and no undo   [SC 3.3.6 AAA] [Severity: medium] [Confidence: verified for the markup; likely for "no undo"]
- Where:
  - `portal.php:1221-1228` (client portal) "Confirm this time": the first offered time is pre-selected (`$i === 0 ? ' checked'`) and the button books it with no question. Every other portal action asks first (`portal.php:936, 970, 975, 1062`).
  - `client.php:1589-1591` "Email the survey": one press emails the client.
  - `users.php:560` "Send invitation again": one press emails (the buttons beside it do confirm).
  - `signatures.php:142` "Withdraw {title}": withdraws a document sent for signature.
  - `availability.php:65` "Remove {hours}".
  - `account.php:514` "Turn off and remove the session events": removes events from the person's own calendar.
- What a user meets: A slip of Enter or a mis-heard button sends an email or books a session, and nothing offers to take it back.
- Evidence: forms with typed input pass 3.3.6 because the server checks them and refills them; these have no input to check.
- Fix: add a naming `confirm()` to each, as the neighbouring buttons have; on the portal, leave no time pre-selected (the form is then refused on the field, as "Book a session" does at `portal.php:936`). Effort S.

#### WS-8. Installer: errors are not focused, required fields are not marked, no landmarks, title never changes   [SC 3.3.2 A, 3.3.1 A, 4.1.3 AA, 2.4.2 A, 1.3.6 AAA; owner rule "one error summary that takes focus; required fields marked"] [Severity: medium] [Confidence: verified]
- Where: `dist/install.php:593-733`.
  - Error box `:655` is `<div class="err" role="alert">` present at page load, with no `tabindex` and no focus move. A live region already in the page at load is often not announced (the main site says so itself, `inc/layout.php:211-213`).
  - `<title>CMS Installer</title>` (`:594`) is the same on the form, on an error and on success; the rest of the site puts "Error — " first.
  - Required inputs (`:662, 664, 666, 675, 683, 705, 706, 710-712`) have the `required` attribute but the labels show no asterisk and no "(required)"; optional fields are marked "(optional)" only in some groups.
  - No `<main>`, no header or footer landmark; the success page shows the one-time backup password and the finish steps with nothing moved into focus and no "Installed" in the title.
- What a user meets: A blind administrator presses Install, the page reloads, and nothing says it failed; focus is at the top of a long form. Sighted users cannot tell which fields must be filled.
- Evidence: the fields do get `aria-invalid` and an inline message (`field_err_attr`, `field_err_msg`), and the summary links to fields, so only the announcement, marking and landmarks are missing.
- Fix: give the error box `tabindex="-1"`, drop `role="alert"`, focus it on load; do the same for the "Installed successfully" box; prefix the title with "Error — " or "Installed — "; add "(required)" to the labels; wrap the page in `<main>`. Effort S.

#### WS-9. Long staff forms are split by fieldset legends only, with no headings to jump between   [SC 2.4.10 AAA] [Severity: low] [Confidence: verified]
- Where: `client_edit.php:478-745` (57 controls, 11 fieldsets, one h1, no h2); `track_edit.php:359-526` (19 controls, 2 fieldsets, no h2); `portal_requests.php:174-281` (one h1; the bulk-close part is a `<summary>` only).
- What a user meets: Pressing H or using the headings list on "Edit client" finds only the page title. Getting to "Vocational rehabilitation (VR) counselor" means tabbing through about 30 fields.
- Evidence: the public referral form already solves this with `<legend><h2 class="legend-h">…</h2></legend>` (`community_referral.php:502, 519, 547`).
- Fix: use the same `legend-h` pattern in `client_edit.php` and `track_edit.php`. Effort S. No extra stops: the heading is the legend.

#### WS-10. The client portal is one long page of up to 16 sections with no contents list   [SC 2.4.8 AAA, 2.4.5 AA advisory] [Severity: low] [Confidence: verified]
- Where: `portal.php:865-1419` (sections "Your progress" to "Resources from your instructor"). No `<nav>` or "On this page" list; `privacy.php:50-65` and `help.php:69-86` both have one.
- What a user meets: A magnifier or keyboard-only client has to scroll or tab through everything to reach "Message your instructor". Screen reader users are fine: every section has an h2.
- Fix: a short "On this page" list of links under the h1, like the privacy notice. It adds links, so check it against the owner's "no extra stops" rule; one collapsed `<details>` would keep it to a single stop. Effort S.

#### WS-11. Some sentences in help and the privacy notice are far above lower-secondary level   [SC 3.1.5 AAA] [Severity: low] [Confidence: verified]
- Where and evidence (Flesch-Kincaid grade, whole text; then the hardest sentences):
  - Client-facing text passes overall: portal 2.8, consent 1.8, release 2.5, sign 2.4, survey 3.4, referral form 4.5, help (public sections) 5.2, privacy notice 6.2, sign-in 3.9, counselor code page 4.8. Emails (`inc/core.php:318-433`) are short and plain.
  - `help.php` "Your client portal" section: one 54-word sentence, "On the portal you can see your upcoming sessions and your progress, mark practice and homework as done with the button…" (9 clauses).
  - `privacy.php:185` (49 words): "…the sound of the call app they choose, or, if they choose All sound on this Mac, all sound on the Mac except the app itself, VoiceOver and the system's speech, is recorded together with their microphone, after they confirm that everyone on the call agreed to be recorded."
  - `privacy.php:187` (51 words): "On the Mac, the app asks to use the microphone, speech recognition and System Audio Recording (only the sound of the call app the staff member chooses, or all sound on the Mac except…"
  - Administrator guide (`help.php:86-140`) is grade 8.0 with many 40-50 word sentences; the staff guide is 5.5 overall with a 66-word sentence about "Authorized hours versus hours left".
  - `accessibility.php` is about grade 9.
- What a user meets: A client reading the privacy notice hits two sentences that need several readings.
- Fix: split the long sentences into lists (the portal sentence is already a list of things you can do). Effort S.

#### WS-12. Sign-in with an authenticator app on another device means copying six digits by eye or ear   [SC 3.3.9 AAA, 3.3.8 AA] [Severity: low] [Confidence: likely]
- Where: `verify.php:30` (`$totpOnly = totp_seed_present(…)`), `verify.php:216` "No code is emailed to an account with an authenticator app."
- What a user meets: Once a staff member sets up an authenticator app, the emailed code (which can be pasted) is no longer offered. If the app is on their phone and they sign in on a computer, they must transcribe the code. Passkeys and Microsoft sign-in avoid this, but only if they were set up (`login.php:176-188`; the Microsoft button shows only when `entra_cfg()` is set).
- Evidence: the code field itself is right: `autocomplete="one-time-code"`, paste allowed, `maxlength="20"` so spaces are accepted (`verify.php:229-230`). Passwords use `current-password`/`new-password` and are never blocked from paste. No CAPTCHA anywhere; the referral form uses a hidden honeypot (`community_referral.php:497-500`).
- Fix: on the code page, keep a "Email me a code instead" button for accounts with an authenticator app (if the security policy allows), or say on the page that a passkey avoids typing codes. Effort S-M. A security decision for the owner.

#### WS-13. Required fields on sign-in pages are not marked in the label   [SC 3.3.2 A (minor); owner rule "required fields marked"] [Severity: low] [Confidence: verified]
- Where: `login.php:163-170` (Email address, Password), `forgot.php:67-68`, `reset.php:107-113`, `verify.php:225-230`, `vrc.php:221-222`, `workflows.php:102` (Client). They have `required` but no `required_mark()`; every other required field on the site has it (a script check of all labels found only these 8).
- What a user meets: Nothing serious, since every field on these pages is needed and screen readers still say "required". It is only inconsistent.
- Fix: add `required_mark()` to the labels. Effort S.

#### WS-14. Public referral form: some required marks depend on JavaScript   [SC 3.3.2 A] [Severity: low] [Confidence: verified]
- Where: `community_referral.php:626-628, 650-658, 705-706` ("Their full name", guardian name and phone, the consent box, "Who should we contact first?"). The asterisk is `aria-hidden`, there is no hidden "(required)" text, and the `required` attribute is set only by the page script (`:754-758`, `data-req-roles`). "Your name" (`:523`) and the state list (`:618`) have the attribute in the HTML.
- What a user meets: With scripting off or failed, a screen reader user hears no "required" on these fields and learns it only from the error after sending.
- Fix: add the hidden "(required)" text beside each asterisk, as the legends at `:532` and `:552` already do. Effort S.

#### WS-15. The voice assistant button and breadcrumb sit inside "Main content", before the page heading   [SC 1.3.6 AAA, 2.4.1 A advisory] [Severity: low] [Confidence: verified]
- Where: `inc/layout.php:207-208` (breadcrumb `<nav>` inside `<main>`), `:277-307` (`#voice-fab` printed inside `<main>`, before the page's h1).
- What a user meets: "Skip to main content" lands on `<main>`, and the next stops are the breadcrumb links and the Voice assistant button, not the page. The assistant is also not in any landmark of its own, so it cannot be found by landmark.
- Fix: print the breadcrumb and `#voice-fab` before `<main>` (the assistant in an `<aside aria-label="Voice assistant">`), or move the skip target to the h1. Effort S; check the tests for the skip link.

#### WS-16. The timeout dialog takes focus without a request (note for the timing auditor)   [SC 3.2.5 AAA, 2.2.4 AAA] [Severity: low] [Confidence: verified]
- Where: `inc/layout.php:253-267`, `assets/session-timeout.js:46, 68`; the counselor portal's own copy at `vrc.php:586-587`.
- What a user meets: The "Are you still there?" dialog opens and moves focus while the person is reading or typing. It is needed for security and it keeps typed work, but under 3.2.5 it is a change of context the user did not ask for, with no way to turn it off.
- Fix: none needed for AA. For AAA, the only route is a setting for a much longer or no warning-free timeout, which is a security decision. Left to the timing auditor to rate.

### Criteria that pass

- 1.3.6 Identify purpose: banner, two navs, main, footer, search and named regions in `inc/layout.php:90-207, 373`; every section card is `aria-labelledby` its heading; the user's own data fields carry tokens (`login.php:164-170`, `community_referral.php:523-542`, `portal.php:1335-1341`, `account.php:389, 407`, `sign.php:144`); icon-only controls are named (`inc/layout.php:281, 306`). See WS-8 and WS-15 for the gaps.
- 2.1.3 Keyboard, no exception: the website has no canvas, drag and drop, custom listbox, slider, map, chart or rich-text widget (searched for `<canvas`, `draggable`, `contenteditable`, ARIA widget roles: none). Signing is a typed name (`sign.php:144`). Dates are native inputs with a "Type date instead" button (`assets/date-entry.js`). Uploads are native file inputs. Dialogs close on Escape and trap Tab (`assets/session-timeout.js:151-167`, native `<dialog>` in `assets/navigation.js:107-128`, `assets/voice.js:609-611`). Wide tables are focusable scroll regions (`inc/layout.php:356-371`).
- 2.4.8 Location (staff): breadcrumb on every signed-in page but the Dashboard (`inc/navigation.php:60-82`), `aria-current` on the menu (`inc/layout.php:155`), on client tabs (`client.php:1298`) and on filter links; site search and a full menu on every page. See WS-1, WS-2, WS-10.
- 2.4.9 Link purpose (link only): no link has generic text without hidden text that names its target (for example `referrals.php:513`, `invoices.php:457-458, 498-499`, `trash.php:95-96`, `schedule.php:638-642`); back links read "Back to {name}" (`inc/layout.php:407-409`). Emails are plain text with the address after a sentence that says what it opens (`inc/core.php:318-433`).
- 2.4.10 Section headings: every page has one h1; no page uses h3 without h2 or h4 without h3 (script check of all pages); long pages (`client.php`, `track.php`, `portal.php`, `privacy.php`, `help.php`) are in headed sections. See WS-9.
- 3.1.3 Unusual words: glossary of 32 terms in English and Spanish (`help.php:253-358`), linked from every page footer as "Help and glossary" (`inc/layout.php:341`). See WS-4.
- 3.1.4 Abbreviations: VR, AT, IPE, RSA, Pre-ETS, PDF, CSV, OTP, VRC, ROI are in the glossary; public pages expand on first use ("vocational rehabilitation (VR)", `privacy.php:72`, `community_referral.php:596`; "megabytes (MB)", `portal.php:1241`; "Braille-ready (BRF)", `portal.php:1347`). See WS-3, WS-4.
- 3.1.5 Reading level: client-facing text measures grade 1.8 to 6.2 (see WS-11 for the figures and the few hard sentences).
- 3.1.6 Pronunciation: the brand's "AT" is spoken as letters (`inc/layout.php:5-9`). See WS-3.
- 3.2.5 Change on request: no select submits or navigates; the three that update other fields wait 700 ms or for blur and announce nothing (`schedule.php:795-796`, `track.php:1219-1221`, `assets/low-vision.js:82-87`); all 6 `target="_blank"` links say "(opens in a new tab)"; no meta refresh, no `Refresh` header, no timed redirect; `autofocus` only on a page the user asked for or on its error (`search.php:79`, `verify.php:230`, `track.php:1149, 1231`). See WS-16.
- 3.3.5 Help: hints inside labels on fields that need a format or have a limit (for example `verify.php:225`, `reset.php:107`, `portal.php:1248, 1296`); help link in every footer; contact line beside the referral form (`community_referral.php:461`). See WS-5.
- 3.3.6 Error prevention (all): forms are checked on the server and refilled; deleted records go to a trash with Restore (`trash.php:124`); permanent deletes ask and name the item (`trash.php:125`); portal booking, requests and "I've done this" ask first and name the item (`portal.php:936, 965-975, 1062`); typing FORGET guards the key reset (`system_health.php:308-311`); marking alerts read has an Undo (`notifications.php:49-52`). See WS-6, WS-7.
- 3.3.9 Accessible authentication (enhanced): password fields allow paste and password managers (`login.php:164-170`, `reset.php:104-113`); codes use `one-time-code` (`verify.php:229`, `vrc.php:222`); passkey and Microsoft sign-in offered (`login.php:180-187`); clients, guardians and survey takers use a private link with no password; a lost portal link is re-sent by email (`portal.php:817-825`); no CAPTCHA or puzzle. See WS-12.
- Owner's rules on forms: one focused error summary with a link per field (`inc/bootstrap.php:397-424`), errors tied by `aria-invalid` and `aria-describedby` (`:381-394`), "Error — " first in the title (`inc/layout.php:32-33`), results announced once by focus with no live role (`inc/layout.php:210-241`), hints inside labels, quiet selects (see 3.2.5), confirmations mostly name the item (see WS-6).
- A/AA spot checks that pass: `lang` on `<html>`, on the language switch link and on untranslated parts (`inc/layout.php:35`, `inc/bootstrap.php:211`); all 89 tables have a caption or label and every `<th>` has scope; every `<progress>` has a label; every input has a label; skip link present.

### Not applicable

- 2.4.9 for HTML email: all mail is plain text by design, so there is no link text to judge.
- 2.1.3 for signature pads, maps, charts, rich text, drag and drop: the website has none.
- 3.3.9 object-recognition and personal-content exceptions: neither is used.

### Needs a human or a device

- Access keys on a Mac: Safari uses Control+Option+key, which are also the VoiceOver keys (`inc/navigation.php:5-8`; `assets/navigation.js` tells the user to press Control+Option+Tab first). Whether the menu shortcuts are usable with VoiceOver on needs the owner's own test.
- Whether `aria-keyshortcuts` on every menu link makes the menu too wordy in VoiceOver and JAWS.
- Whether "AT" is in fact read as "at" by the owner's voices in each heading (WS-3).
- Whether the installer's `role="alert"` error box is announced on reload in Safari with VoiceOver (WS-8).
- Spanish pages: reading level, glossary wording and whether every confirmation is translated.
- The reading-level figures are a formula on extracted English strings; a plain-language reader should confirm the privacy notice and the consent wording an organisation writes itself (`wording.php`).
- Text that staff write for clients (homework, messages, guides, letters) is outside what code can judge.

---

