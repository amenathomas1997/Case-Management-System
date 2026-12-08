# The Mac app

The Mac app (from 4.41.0) is the whole case management app on a Mac: the iPhone app's screens in a Mac window, with a sidebar and menus. It is built from the same code as the iPhone app (`ios/`, target `CaseManagementMac`) and given out as a direct download: signed with your organisation's Developer ID and notarized by Apple, so it opens without warnings. It is not in the Mac App Store.

It needs macOS 14.2 or later. From 4.42.0 it records sessions, in the room or on a call (below); the voice assistant, widgets and Siri shortcuts are iPhone only.

## Once: what you need

Any organisation can build it: you need a Mac with Xcode (from the Mac App Store, opened once), xcodegen (`brew install xcodegen`; the script offers to install it), and an Apple Developer Program membership (US$99 a year) whose Account Holder can make a Developer ID certificate. In Xcode, open Settings, Accounts, and sign in with an Apple ID on that team.

1. **Your app's identity.** In `ios/Private.xcconfig` (git-ignored, see "Building your own apps" in README.md), set `CMS_TEAM` to your team ID and, for your own app ID, `CMS_MAC_BUNDLE_ID = org.yourorg.cms.mac`: your iPhone app's ID with `.mac` added, in lower case only (Sign in with Microsoft returns to the app through a link named after it, and the website knows the Mac app by the `.mac` ending). The display name, spoken name, sign-in line and default server are the iPhone app's (`CMS_DISPLAY_NAME`, `CMS_SPOKEN_NAME`, `CMS_SIGNIN_TITLE`, `CMS_DEFAULT_SERVER`). `CMS_MAC_DOWNLOAD_URL` is where the app's "Download" button sends staff when the website is newer than their Mac app (default: this project's GitHub releases page; set it to your own releases page, or leave it empty to hide the button).
2. **The icon at Mac sizes.** The Mac app uses the icon set named by `CMS_APP_ICON`. The built-in `AppIcon` has the Mac sizes. If you use your own icon set, run `ios/mac-icon-sizes.sh` on it once; it makes the Mac sizes from the set's 1024-pixel image (put your set's name in place of YourAppIcon):

   ```bash
   ios/mac-icon-sizes.sh ios/Sources/Assets.xcassets/YourAppIcon.appiconset
   ```

   If you skip this, `ios/mac-release.sh` makes the Mac sizes itself the first time it runs.

3. **A Developer ID Application certificate.** In Xcode, open Settings, Accounts, choose your team, then Manage Certificates. Choose the add button, then Developer ID Application. Only the team's Account Holder can create one. It stays in your keychain.
4. **A notarization profile.** At account.apple.com, under Sign-In and Security, App-Specific Passwords, make a password named, for example, "Mac app notarization". Then save it in your keychain once:

   ```bash
   xcrun notarytool store-credentials cms-notary --apple-id you@yourorg.org --team-id ABCDE12345
   ```

   It asks for the app-specific password and keeps it in your keychain. If no profile is saved yet, `ios/mac-release.sh` offers to save it for you: it asks for your Apple developer email, then Apple's own tool asks for the password. Nothing else ever sees it: the release script uses the profile by name and never reads or prints the password. To use another profile name, set `CMS_NOTARY_PROFILE` when you run the script.

## Each release

From the release's tag:

```bash
ios/mac-release.sh
```

It checks Xcode, xcodegen, your team, the notarization profile, the icon's Mac sizes and the certificate first. It offers to install xcodegen and to save the profile, makes the icon sizes itself, and otherwise stops with a sentence saying what is missing. Then it archives the app, signs it with your Developer ID, sends it to Apple to be notarized (usually a few minutes), staples the ticket and zips it as `<display name>-Mac-<version>.zip` in `ios/build/mac` (or the folder you name: `ios/mac-release.sh ~/Desktop/mac`).

Put the zip where your staff download it: the page `CMS_MAC_DOWNLOAD_URL` points to, your intranet or a shared drive. A build with your organisation's name and team belongs on your own page, not this project's public releases. The Mac app's version and build are the iPhone app's (`MARKETING_VERSION` and `CURRENT_PROJECT_VERSION` in `ios/project.yml`).

## What staff do

1. Download the zip from the release page and open it. It unzips to the app.
2. Drag the app to Applications, then open it there.
3. Sign in as on the iPhone: the server address if asked, email and password, then the two-step code; or Sign in with Microsoft where the organisation uses it.

The app locks when it opens, after 2 minutes away from it and when the Mac is handed to a client to sign; Touch ID or the Mac's login password unlocks it. The app keeps client information on the Mac only when the Mac has a login password; that information is encrypted on the disk only when FileVault is on (System Settings, Privacy & Security, FileVault), so turn FileVault on for every Mac that staff use for client work. When the website is updated to a newer release, the sidebar says "A newer Mac app, <version>, is available." with a Download button; download it and replace the app in Applications.

Recording a session (from 4.42.0). An administrator turns recording on in AI assistant settings, and the Drafting assistant must be on there too (the note is drafted with Generate structured note); calls also need the website on 4.42.0 with its database upgraded, otherwise only the room is offered. In a new case note (not an edit or an addendum), under Session recording, choose What to record: "This room (microphone)" or "A call on this Mac and my microphone". For a call, choose Call sound from: one of the apps running (Zoom, Microsoft Teams, FaceTime, a browser, Remote Incident Manager) or "All sound on this Mac", which leaves out this app, VoiceOver and the Mac's speech. Choose Record session and confirm that everyone agreed; this is asked every time. For a call the app does not speak the notice into the call: say it yourself, then check the box that reads "Say: “This session is being recorded for case notes.” I said it". It starts unchecked every time, and the note says a notice was given only if it is checked.

The first call makes macOS ask whether the app may record the computer's audio; allow it. It is listed in System Settings, Privacy & Security, Screen & System Audio Recording, under System Audio Recording Only (the app's Open System Settings button goes there). macOS gives an app it has not allowed only silence, so after 20 seconds with no call sound the app says "No call sound yet", with Try again and Open System Settings; after 60 seconds it also offers "Carry on with the microphone only". If macOS asks to quit and reopen the app after you allow it, reopening ends the recording; what was recorded so far is kept. If the sound output changes (headphones plugged in), the app picks the call up again by itself and says so if it cannot. Choosing Safari or an app that shows the call in a web page can also record sounds from other web pages on the Mac (Mail, Messages), because macOS plays them all through the same WebKit process; choose the call's own app when there is one. Chrome, Edge and Brave web apps and Firefox are recorded through their browsers' helper processes.

Recording carries on when the app locks or the note is closed. Stop is on the lock screen, in the menu bar item (which also has Pause or Resume while the app is unlocked, and "Call sound isn't being recorded" when that happens) and in the Dock menu. Quitting asks first and names the recording's length; logging out or shutting down stops it without asking. A recording stopped with its note closed is said as "Recording stopped, … Open the note to write it.": open the same client's case note (the same session's, if it was a session) and the recording is attached and turned into text there; it is also listed in Account, Recordings on this Mac. Time the Mac is asleep is not counted. The words are turned into text on the Mac only, with "Staff member:" and "Others on the call:" lines. The audio stays on the Mac for 30 days and is deleted at sign-out, at a lost-device wipe and when the app is switched to another server. The app does not check FileVault: turn it on (above) so the audio is encrypted on the disk. Use headphones on a call, especially with VoiceOver, so the call's sound and the screen reader are not picked up by the microphone; if echo cancellation is not available the app says so. With remote support such as RIM, turn on its voice conversation to hear the other person; the other computer's screen reader may be heard in the recording.

Keyboard: every control is reachable with Tab (turn on Keyboard navigation in System Settings, Keyboard, to reach buttons too) and with Full Keyboard Access. Command-F searches clients, Command-R refreshes the screen, Command-1 to Command-5 open Dashboard, Clients, Referrals, Schedule and Equipment, and Sign Out is in the app menu. In sheets, Return chooses the default button and Escape cancels.

## Another organisation

Set your own `CMS_*` values and icon as above, create your own Developer ID certificate and notarization profile with your own Apple account, and run `ios/mac-release.sh`. Apple requires each organisation to sign and notarize under its own developer account. Sign in with Microsoft needs nothing more on the website or in Microsoft Entra: it works for any app ID of the right shape.
