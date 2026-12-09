# Release 4.44.1 — December 8, 2026

Web 4.44.1 (version number and release notes only), iPhone app 4.44.1 (build 76), Mac app 4.44.1 (build 76), Android app 4.44.1 (version code 29, version number only). No database change: the database stays at 4.42.0.

**Not deployed with deploy.sh.** It is published as the GitHub release v4.44.1, and an administrator installs it with Administration, Software update. The phone apps and the Mac app are built from this tag.

**Why.** After installing the 4.44.0 Mac app, the owner (a VoiceOver user) wrote on 2026-12-08: "still hitting on things like documents when in the client view. You need to really go over this with a fine tooth comb and fix the accessibility." They confirmed that Documents to sign, or a document, opened by itself when VoiceOver moved onto it with the VO-arrow keys.

**4.44.0 did not fix the client record.** It fixed the Clients list, and it was checked against a test copy of the record, not the real app. This time the real Mac app was run against a local test site with made-up clients, and its accessibility tree was read and driven the way VoiceOver drives it (select each row, focus each element in it, watch for anything opening).

**Three causes, all found in the running app**

1. **A pushed screen had no router, so its rows were still links that open on selection.**
   - The Mac app's main window is a NavigationSplitView. Inside it, `.environment(\.stackRouter, …)` set on a NavigationStack does not reach the screens that stack pushes.
   - The client record is a pushed screen. Its `OpenRow` rows found no router and fell back to `NavigationLink(value:)`, which opens as soon as the table selects it. Selecting "Documents to sign" through the accessibility API opened it.
   - The same was true of every screen opened from a list: a track, a referral, an equipment item, and so on.
   - Fix, in `ios/Sources/MacNavigation.swift`:
     - `routeDestination(for:)`, the new `valueDestination(for:)` (the four `Int` client-id destinations) and the new `pushedDestination(isPresented:)` (ten screens) hand the stack's router to the screen they build.
     - `\.stackRouter` falls back to the front stack's router (`FrontRouter`) for anything pushed another way.
     - No `.navigationDestination(` call is left outside MacNavigation.swift.
   - The iPhone is unchanged: `valueDestination` and `pushedDestination` are the plain modifiers there.

2. **Documents and Homework sat at "Loading…".**
   - Each section loaded with `.task(id:)` on a list row. On the Mac a List shows a row below the window only for a moment while it measures it, which cancelled the load. The section stayed at "Loading…" until someone scrolled to it, and the rows then changed under the VoiceOver cursor.
   - Fix: `sectionLoad(id:)` runs the load in a task that a row leaving the screen does not cancel. A newer load still cancels the one before it. Used by the record's Documents, Homework and Assessments sections.

3. **A row was read as a different record with the same number.**
   - On the Mac a List is one table and tells rows apart by id across the whole table. In the client record, document 1 and note 1 were taken for the same row: under the "Documents" heading VoiceOver read the two notes, with their "Edit note" buttons, and the documents could not be reached.
   - Any list with two kinds of record could do this (a track's goals, notes, hours and expenses; Search; Compliance; Documents to sign; and others).
   - Fix: `ScopedForEach("document", documents) { … }` (MacNavigation.swift) gives each kind of row its own id space; `ScopedIndexedForEach` (KnowledgeView.swift) does the same for loops by position. Applied to every record loop in a List or Form, about 110 loops in 40 files. Row order and content are the same on both platforms.

**Checked in the running Mac app (local test site, made-up data)**
- Clients list, Search results, and the client record reached from Clients, from Search and from a task: every row selected and every element focused; nothing opened.
- The record reads in order: Contact, Guardian consent, Client portal, Releases, Privacy notice, Documents to sign, Progress tools, Training tracks, Tech assessments, Homework, Documents (2, each with its Sharing menu and trash button), Notes (2, each with Edit).
- Documents to sign, Scored assessments, Curriculum & competency, Status history, Timeline and a track open when pressed, and Go › Back returns one screen at a time.
- A track with one hours entry and one expense that share id 1 reads both, each with its own buttons.
- All 33 sidebar sections swept the same way: nothing opened by itself.
- Write a letter, Request a release, Assign homework and Record a tech assessment sheets open and have no unnamed buttons or fields.
- The lock keeps the open record through an unlock.

**Not checked**
- Real VoiceOver speech on the fixed build. The owner's VoiceOver was not taken over again; the checks above used the same accessibility calls VoiceOver makes.
- Screens that need data the test site does not have (invoices, equipment loans, bookings, programs) were swept empty.
- The iPhone and Android apps were built and their checks run; they were not walked by hand.

**Review.** An independent review of the diff found no wrong behaviour. Two gaps it raised were closed before release: the ten `isPresented` pushes now get the router explicitly, and a superseded section load is cancelled. Left as they are: a section load that fails after its screen closes can still be announced once; five position-based loops that share a table with no other unscoped loop.

**Tests.** `tests/ios_api_regression.py`: 727 passes (three new 4.44.1 checks: router handed to pushed screens, section loads, scoped rows). Older checks that named the replaced code were updated.

**Files.** `ios/Sources/MacNavigation.swift` and about 45 screen files under `ios/Sources`; `ios/project.yml`; `android/gradle.properties`; `public/inc/core.php`; `public/inc/release_notes.php`; `tests/ios_api_regression.py`.

**Rollback.** Reinstall the 4.44.0 apps from the v4.44.0 tag. The website change is only the version number and release notes.

**Published (not deployed), 2026-12-08:** GitHub release v4.44.1 (https://github.com/amenathomas1997/Case-Management-System/releases/tag/v4.44.1) with cms-update-4.44.1.zip, its signature (verified) and cms_dist-4.44.1.tar.gz. CI passed on the first run. Both packages were scanned: no private files, no brand text. The update was rehearsed on a 4.44.0 copy: 3 files replaced, site at 4.44.1, database unchanged at 4.42.0. The owner installs it with Administration, Software update.
