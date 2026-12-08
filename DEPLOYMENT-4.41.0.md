# Release 4.41.0 — December 8, 2026

Web 4.41.0, iPhone app 4.41.0 (build 72), Mac app 4.41.0 (build 72, new), Android app 4.41.0 (version code 25; one heading changed). No database change: the database stays at 4.40.0.

**Not deployed with deploy.sh.** It is published as the GitHub release v4.41.0, and an administrator installs it with Administration, Software update. The phone apps and the Mac app are built from this tag.

**Why.** The owner asked on 2026-12-08 for a Mac app for the whole system, delivered as a direct download that is signed and notarized. This is the second of three releases (4.40.0 recording on the iPhone, 4.41.0 the Mac app, 4.42.0 recording any app's audio on the Mac: Zoom, FaceTime, Teams, Remote Incident Manager with voice conversation on, browsers and others).

**What the Mac app is**
- A native macOS app (macOS 14.2 or later, not Catalyst), target `CaseManagementMac`, built from the same `ios/Sources` as the iPhone app plus `ios/Mac/` (MacApp.swift, MacAppLock.swift).
- One window with a sidebar of every section. Menus and keyboard shortcuts: Command-F to search clients, Command-R to refresh, and the Go menu. Everything can be reached from the keyboard and with VoiceOver; nothing is hidden from VoiceOver on the Mac.
- Signing with the trackpad or mouse, Choose a file for photos and documents, and sign-in exactly as on the iPhone (password and two-step code, or Sign in with Microsoft).
- **The lock**
  - When it locks: when the app opens, after 2 minutes away (the app in the background, the display asleep or the screen locked), and when a staff member hands the Mac to a client to sign.
  - What is shown: while locked, the window shows the lock screen only. Records are not drawn, so the Window menu, the Dock, Command-M and reopening cannot bring them back. Touch ID or the Mac's password unlocks it.
  - During a hand-over: the window under the signing sheet is covered and hidden from VoiceOver. Menus, Help links and notification taps are disabled.
- A Mac without a login password keeps no client information (the iPhone rule since 3.0.39). MAC-APP.md asks for FileVault on every Mac used for client work.
- The sidebar says when the website is on a newer major or minor version, with a Download button.
- **The download, for the owner**
  - The app is a direct download, Developer ID signed and notarized; it is not in the App Store.
  - `ios/mac-release.sh` builds it with the owner's own Apple account and notarization profile.
  - MAC-APP.md has the steps. With your own icon set, run `ios/mac-icon-sizes.sh` first.
  - Administrators put the download link in the app kit (`CMS_MAC_DOWNLOAD_URL`).

**What changed on the website**
- **Wording that named only phones**
  - My Account, phone access and audit wording now say "phone or Mac" where a Mac can be meant: devices, signing in with Microsoft, revoking and wiping, and lost devices.
  - Actions from the Mac are recorded as "(Mac app)" instead of "(mobile)" (`api_via_suffix` and related helpers in records_privacy.php). Phone wording is unchanged.
  - `audit()` rewrites only a trailing " (mobile)", never one inside a title someone typed.
- **Privacy notice (English and Spanish):** the Mac app's storage and the lock. It says the Mac app does not use the microphone or speech recognition in this version.
- **Staff guide and help:** a passkey is no longer listed as an app sign-in method.
- **App kit**
  - The kit takes the Mac bundle ID (at most 96 characters).
  - It empties the Mac download link in the copy it builds.
  - It never replaces a private icon set.

**Review.** Three reviews (Mac app, website, and the lock and hand-over), then two more rounds on the lock. What they caught and what was done:
- **The lock first hid windows, so the Window menu or the Dock could bring the records back.** The whole window's content is now replaced by the lock screen.
- **While a client signed, the menus could switch sections, and the window behind the signing sheet stayed readable** (other clients' names, alerts, staff notes). Now:
  - the menus are disabled;
  - the window is covered while the client signs;
  - the app locks if the hand-over ends any way other than the staff member closing it.
- **The lock screen**
  - The sign-in-again sheet could appear over the lock screen; it now waits for the unlock.
  - Cancelling Touch ID could bring the prompt straight back; it now waits for the Unlock button.
  - The last record could flash for a moment before the lock; the 2-minute check now runs before the window is shown again, and the timer keeps running while a menu is open.
- **Section switches could throw away an open sheet;** switching waits until the sheet closes.
- **Wording:** privacy and help wording that claimed too much was corrected, and so was "(mobile)" on Mac actions.
- **Command-F:** the new Command-F had removed the Spelling menu; Spelling is back, with checkmarks for its on/off items.

**Tests**
- tests/v441_cases.php covers:
  - the wording helpers, including a request from the Mac and a typed " (mobile)" kept in an audit title;
  - the privacy and help pages;
  - the app kit: the ID limit, private icons and a real kit with the Mac link emptied.
- tests/ios_api_regression.py: 451 checks, including the lock, hand-over, prompt and menu rules above.
- The full run now builds the Mac app (0 warnings), and CI builds it too ("iOS simulator and Mac builds (optional)").

**Not tested:**
- A signed, notarized Mac build: it needs the owner's Developer ID.
- The lock and hand-over in the running app with a signed-in account, and Touch ID.
- A real Mac or iPhone against the live site.

Before giving the Mac app to staff, sign in on one Mac and check:
1. Lock it, then try the Window menu, the Dock and Command-M.
2. Hand it over for a signature and look behind the signing sheet.
3. Cancel Touch ID once.

## Published (not deployed)

2026-12-08, from tag v4.41.0 (ff3b989), after CI passed all three jobs. As with 4.40.0, the first attempt of the iOS and Mac job was cancelled because GitHub had no Mac build machine free; the rerun passed. That job now also builds the Mac app.

**Before publishing**
- The full suite passed on the final code:
  - 3,700 checks;
  - the browser check on 410 pages;
  - the iPhone and Mac builds with 0 warnings each, and 451 app checks;
  - the Android build, tests and lint;
  - the brand check.

**The GitHub release v4.41.0 (latest, not a pre-release) carries:**
- the install bundle, built from a clean checkout of the tag;
- the signed update package: 369 files, signature verified.
- Neither package has private files or former brand text, including the archives inside them.

**Rehearsed:** installed with the 4.40.0 updater onto a copy of a 4.40.0 site.
- The signature verified, the plan showed no problems, and the backup was made first.
- 38 files were replaced, and the database stayed at 4.40.0 as expected.
- The sign-in page then served 4.41.0 with no errors.
- On that test layout the updater asked for the cron files to be copied by hand; no cron file changed in this release.

**Still to do, for the owner:**
- Build, sign and notarize the Mac app with `ios/mac-release.sh` and your Developer ID (MAC-APP.md).
- Put the download link in the app kit.
- Try the lock checks above on one Mac.

The live site stays as it is until an administrator installs it with Software update.
