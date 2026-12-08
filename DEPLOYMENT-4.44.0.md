# Release 4.44.0 — December 8, 2026

Web 4.44.0 (version number and release notes only), iPhone app 4.44.0 (build 75), Mac app 4.44.0 (build 75), Android app 4.44.0 (version code 28, version number only). No database change: the database stays at 4.42.0.

**Not deployed with deploy.sh.** It is published as the GitHub release v4.44.0, and an administrator installs it with Administration, Software update. The phone apps and the Mac app are built from this tag.

**Why.** The owner uses VoiceOver. On 2026-12-08 they wrote: "the clients screen sucks with voice over. do a full once over of the mac app and insure it complys with wcag guidelines". They added: "I can't get to the clients list. I always get [the first client] and her information not a list of clients."

**Cause of the Clients problem.**
- On the Mac a SwiftUI List is a table, and a NavigationLink row in it opens as soon as it is selected.
- Arrow keys and the VoiceOver cursor both select rows, because keyboard focus follows VoiceOver. So arrowing into Clients opened the first client at once (WCAG 3.2.1 On Focus, 2.1.1 Keyboard).
- About 60 lists across the app behaved the same way. These included the client record itself: reading down it opened Documents to sign.
- Search results for clients opened nothing on the Mac.

**What changed (Mac app)**
- **Lists:** `ios/Sources/MacNavigation.swift` is new.
  - Arrowing and VoiceOver select a row. Return, double-click or VO-Space opens it.
  - Go › Back (Command-[) returns to the same row.
  - Choosing the section already shown returns to its first screen.
  - The pieces are `RoutedStack`/`StackRouter` (a NavigationPath per stack), `OpeningList`, `OpenRow`, `OpenButton`, `routeDestination(for:)`, `HeadedSection`, `MacSheetTitle` and `MacBack`.
  - On the iPhone `OpenRow` and `OpenButton` stay closure NavigationLinks, exactly as before, through `routeDestination`.
  - Every plain NavigationStack is now a `RoutedStack`. A sheet therefore has its own stack, and a screen opened in a sheet opens in that sheet.
- **Clients:**
  - Each row reads "Name, Status" as one item.
  - Filters is in the toolbar.
  - The record's links are `ClientRoute` values, and its section titles are headings.
  - Command-F on Clients puts focus in the Clients search field. Elsewhere it opens Search, and the menu item is now "Search".
- **Search:** results open, including clients and notes, and focus goes to the search field.
- **Headings:** list section titles are headings everywhere.
- **Sheet names:** every sheet shows its name as a heading, because Mac sheets have no title bar.
- **Rows with buttons:** the row's text is one item, and its buttons are separate items beside it, not inside a labelled group.
- **Keyboard**
  - Return signs in and verifies the code, and Continue and Verify are the default buttons.
  - Command-Return sends a message.
  - Command-N adds the front screen's item: New Client, New Session, New Booking and so on.
  - A Recording menu has Pause/Resume (Command-Shift-P) and Stop.
  - Space plays or pauses the recording player.
  - The voice assistant's microphone is Command-Shift-M.
- **Alerts:** each alert is a button, unread ones have a visible Mark as read, and website links say they open in your browser.
- **The lock**
  - The signed-in window now stays built under the lock screen. It is invisible, hidden from VoiceOver, disabled and out of reach of the pointer and keyboard, so the open screen and typed text survive a lock.
  - While locked, the title is held at the app's name and the toolbar is hidden.
  - Sheets, alerts and panels are still put away, including any that a screen opens while locked. When one was put away, the window is rebuilt as in 4.41.0.
- **Voice assistant on the Mac**
  - Sound cues for listening and for a waiting confirmation.
  - A short wait, based on the reply's length, while VoiceOver reads a reply. Before, it waited up to 180 seconds.
  - "Click" wording.
- **Wording:** the Mac says "click" and "choose" where the iPhone says "tap" (`Platform.pointerWords`). Help that lived only in VoiceOver hints, which the Mac may never read, is now in the labels or shown.

**Not changed.** The iPhone keeps its screens and links as they were. Some iPhone-only rows still group their parts, as before. Android, the website and the database are unchanged.

**Review.**
- Three reviews (Clients, the window and main sections, the tool screens), then three builders.
- A final review of the whole change found the following, all fixed:
  - **The new value links would have changed how the iPhone navigates.** A value pushed from inside a screen opened by a closure link pops that screen. Fixed with `routeDestination`, so the iPhone keeps its closure links.
  - **On the Mac, three screens opened by a closure link from a routed screen made Back close two screens:** an agreement's signed copy, the worksite recommendation report, and the voice assistant's search. Each is a route now.
  - **A sheet a screen opened while the Mac was locked could show over the lock screen.** Any sheet that begins while locked is now put away.
  - **The lock hid the toolbar only from the lock view.** The window now hides it whenever it is locked.
  - **The window's own title was lost at the unlock.**
  - **A new delayed error announcement read errors twice.** It was removed, so an error is read once.
- A small harness using the real MacNavigation.swift (scratchpad navtest) showed:
  - three Down arrows moved the selection and opened nothing;
  - Return opened the row;
  - Back returned to the same row;
  - AXPress (VO-Space) opened it.
  - The old design reproduced the bug.

**Tests.** Full run (scratchpad fullrun.sh):
- the PHP suites;
- `tests/ios_api_regression.py`, with a new "4.44.0 Mac accessibility" block and checks updated where the code changed on purpose;
- the iPhone and Mac builds;
- Android;
- the app kit;
- brand_guard.

**Not tested on devices.** Not yet tried with VoiceOver in the real signed-in Mac app, or on an iPhone. The owner should:
1. Choose Clients (Command-2), VO-Shift-Down into the list and VO-Down through it. Nothing should open.
2. VO-Space or Return on a client to open the record. Read down the record, which should stay in it.
3. Command-[ to go back, which should land on the same client.
4. Search for a client and open the result.
5. On the iPhone, open a few More tools items and a client's Documents to sign, and go back.

**Known gaps.**
- On the Mac, "Tasks overdue" and "Tasks today" on the Dashboard open Tasks without that filter.
- Clicking the sidebar row of the section already shown does not return to its first screen; the Go menu shortcut does.
- Account's and Authorizations' screens opened from their forms are not on Command-[, but their toolbar Back works.

**Rollback.** Reinstall the 4.43.0 apps from the v4.43.0 tag. The website change is only the version number and release notes.

**Published (not deployed), 2026-12-08:** GitHub release v4.44.0 (https://github.com/amenathomas1997/Case-Management-System/releases/tag/v4.44.0) with cms-update-4.44.0.zip, its signature (verified) and cms_dist-4.44.0.tar.gz. CI passed after one rerun: a PDF letterhead layout test failed once on the PHP job, though this release has no website change. The packages hold no private files and no brand text. Rehearsed over 4.43.0: 3 files replaced, the database stays at 4.42.0, and the sign-in page loads. The Mac app was built and signed from the tag; notarization waits on the owner (the keychain profile was not reachable from the build shell).
