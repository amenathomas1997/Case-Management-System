# The Mac app

The Mac app (from 4.41.0) is the whole case management app on a Mac: the iPhone app's screens in a Mac window, with a sidebar and menus. It is built from the same code as the iPhone app (`ios/`, target `CaseManagementMac`) and given out as a direct download: signed with your organisation's Developer ID and notarized by Apple, so it opens without warnings. It is not in the Mac App Store.

It needs macOS 14.2 or later. From 4.42.0 it records sessions, in the room or on a call (below). From 4.45.0 it also has the voice assistant, the "Today's sessions" widget and the Siri and Shortcuts actions, as the iPhone app does (below).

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

From 4.45.0 the app carries its widget inside it (`Contents/PlugIns`); Xcode signs the widget with the app, the script checks that it is signed with your Developer ID, the hardened runtime and the sandbox before anything is sent to Apple, and Apple notarizes the two together. There is nothing more to set up for it: the container the app and the widget share is named after your team (its ID, a dot, then the Mac app's ID), which on a Mac needs no provisioning profile and no entry in your developer account.

It checks Xcode, xcodegen, your team, the notarization profile, the icon's Mac sizes and the certificate first. It offers to install xcodegen and to save the profile, makes the icon sizes itself, and otherwise stops with a sentence saying what is missing. Then it archives the app, signs it with your Developer ID, sends it to Apple to be notarized (usually a few minutes), staples the ticket and zips it as `<display name>-Mac-<version>.zip` in `ios/build/mac` (or the folder you name: `ios/mac-release.sh ~/Desktop/mac`).

Put the zip where your staff download it: the page `CMS_MAC_DOWNLOAD_URL` points to, your intranet or a shared drive. A build with your organisation's name and team belongs on your own page, not this project's public releases. The Mac app's version and build are the iPhone app's (`MARKETING_VERSION` and `CURRENT_PROJECT_VERSION` in `ios/project.yml`).

## What staff do

1. Download the zip from the release page and open it. It unzips to the app.
2. Drag the app to Applications, then open it there.
3. Sign in as on the iPhone: the server address if asked, email and password, then the two-step code; or Sign in with Microsoft where the organisation uses it.

The app locks when it opens, after 2 minutes away from it and when the Mac is handed to a client to sign; Touch ID or the Mac's login password unlocks it. The app keeps client information on the Mac only when the Mac has a login password; that information is encrypted on the disk only when FileVault is on (System Settings, Privacy & Security, FileVault), so turn FileVault on for every Mac that staff use for client work. When the website is updated to a newer release, the sidebar says "A newer Mac app, <version>, is available." with a Download button; download it and replace the app in Applications.

What a note also updates (from 4.46.0). In a new case note, Generate structured note also drafts progress on the client's open goals, follow-up tasks for you and, for a note drafted from a recording with a training track chosen, the session's hours (the recording's length to the nearest quarter hour). They are listed under the note as Goal progress from this session, Follow-up tasks for you and Session hours. Each row is a switch that says what it does; while it is on, its fields are under it (Goal 2 status, Goal 2 percent complete, Goal 2 progress note; Task 1 title, Task 1 due date; Hours worked, Hours description). Turn a row off to leave it out. Nothing is recorded until you save the note. If the hours cannot be logged the note is still saved, the reason is said, and a task is added to your tasks.

Recording a session (from 4.42.0). An administrator turns recording on in AI assistant settings, and the Drafting assistant must be on there too (the note is drafted with Generate structured note); calls also need the website on 4.42.0 with its database upgraded, otherwise only the room is offered. In a new case note (not an edit or an addendum), under Session recording, choose What to record: "This room (microphone)" or "A call on this Mac and my microphone". For a call, choose Call sound from: one of the apps running (Zoom, Microsoft Teams, FaceTime, a browser, Remote Incident Manager) or "All sound on this Mac", which leaves out this app, VoiceOver and the Mac's speech. Choose Record session and confirm that everyone agreed; this is asked every time. For a call the app does not speak the notice into the call: say it yourself, then check the box that reads "Say: “This session is being recorded for case notes.” I said it". It starts unchecked every time, and the note says a notice was given only if it is checked.

The first call makes macOS ask whether the app may record the computer's audio; allow it. It is listed in System Settings, Privacy & Security, Screen & System Audio Recording, under System Audio Recording Only (the app's Open System Settings button goes there). macOS gives an app it has not allowed only silence, so after 20 seconds with no call sound the app says "No call sound yet", with Try again and Open System Settings; after 60 seconds it also offers "Carry on with the microphone only". If macOS asks to quit and reopen the app after you allow it, reopening ends the recording; what was recorded so far is kept. If the sound output changes (headphones plugged in), the app picks the call up again by itself and says so if it cannot. Choosing Safari or an app that shows the call in a web page can also record sounds from other web pages on the Mac (Mail, Messages), because macOS plays them all through the same WebKit process; choose the call's own app when there is one. Chrome, Edge and Brave web apps and Firefox are recorded through their browsers' helper processes.

Recording carries on when the app locks or the note is closed. Stop is on the lock screen, in the menu bar item (which also has Pause or Resume while the app is unlocked, and "Call sound isn't being recorded" when that happens) and in the Dock menu. Quitting asks first and names the recording's length; logging out or shutting down stops it without asking. A recording stopped with its note closed is said as "Recording stopped, … Open the note to write it.": open the same client's case note (the same session's, if it was a session) and the recording is attached and turned into text there; it is also listed in Account, Recordings on this Mac. If the Mac sleeps (a closed lid), the recording pauses and stays paused until Resume is chosen. If the app is closed while recording, it says so once when it is next opened; what was recorded is kept. The words are turned into text on the Mac only, with "Staff member:" and "Others on the call:" lines. The audio stays on the Mac for 30 days and is deleted at sign-out, at a lost-device wipe and when the app is switched to another server. The app does not check FileVault: turn it on (above) so the audio is encrypted on the disk. Use headphones on a call, especially with VoiceOver, so the call's sound and the screen reader are not picked up by the microphone; when a call plays from the Mac's speakers, a display or AirPlay, the app says so. The microphone is recorded without echo cancellation, because macOS's echo cancellation turns down the call and VoiceOver and interrupts them when it starts. The microphone used is the Mac's own choice in System Settings, Sound, Input; the question before recording names it. Use a wired or USB headset, or the Mac's own microphone: when any app uses a Bluetooth headset's microphone, macOS drops everything heard in that headset, the call and VoiceOver too, to phone-call quality. The app warns when the microphone is a Bluetooth one, and has a button to Sound Settings. If the sound device changes while recording, the app tries the microphone again for 10 seconds, and says when it changed to another microphone; only then does it stop, keeping what was recorded. If nothing comes from the microphone for a minute, it says so once. With remote support such as RIM, turn on its voice conversation to hear the other person; the other computer's screen reader may be heard in the recording.

Keyboard (rewritten for 4.45.0). Everything in the app can be done from the keyboard, and every action has a button or a menu command you can see.

What Tab reaches:

- Tab and Shift-Tab move between text boxes and lists. To make Tab stop on buttons, pop-up menus and switches outside lists too, turn on Keyboard navigation in System Settings, Keyboard. This is the same in every Mac app.
- A list is one stop. In a list, Up and Down move through the rows. Return opens the row (or chooses it, in a list you choose from). Arrowing never opens anything.
- The sidebar is a list too. Up and Down only move the highlight. Return shows the section. The section shown is in bold and VoiceOver says "showing". When you leave the sidebar, the highlight goes back to the section shown.
- Buttons, switches, pop-up menus and links inside a list row (Edit note, Delete, Move up, a row's menu). With VoiceOver, VoiceOver's own keys reach them (the last line of this list). Without VoiceOver, press Tab while the list has the keyboard: a ring appears round the first control of the selected row. This does not depend on the Keyboard navigation setting. It is checked by an automated test on GitHub's Mac with VoiceOver off (`tests/mac_rowkeys_probe`, part of every build there), not by a person, and that test is never run on a person's own Mac. If Tab does not reach a row's controls on your Mac, use the pointer, VoiceOver, or Full Keyboard Access, and tell us. Then:
  - Tab and Shift-Tab, or Right and Left, move along the controls of that row.
  - Down and Up go to the next row below or above that has controls.
  - Space or Return presses the control. On a pop-up menu it opens the menu.
  - Escape, or Shift-Tab on the first control, goes back to the rows. Tab on the last control leaves the list.
  - If the selected row has no controls, Tab starts at the nearest row on screen that has some. If no row on screen has any, or the app cannot find them, Tab does what Tab does in any Mac list: the key press is passed on to macOS, never lost.
  - A text box inside a list row (the From and To dates of the Utilization report, the invoice filters, a referral's note) is a stop too: Tab puts the cursor in it, with the box's own outline instead of the ring. In the box every key types as usual, except Tab and Shift-Tab: they go to the row's next or previous control, then to the first control of the row below (or the last of the row above) when that row has one, and otherwise Tab leaves the list and Shift-Tab goes back to the rows. This is checked by the same automated test on GitHub's Mac, not by a person.
  - Holding Space or Return down presses the control once.
  - Tab scrolls the row into view first, so the ring is never drawn where it cannot be seen.
  - A known limit: the ring is drawn by the app and is not the Mac's own keyboard focus (that stays on the list). macOS Zoom set to follow the keyboard focus therefore follows the list, not the ring, and at high magnification a control at the far end of a wide row can be outside the zoomed view. Set Zoom to follow the pointer and move the pointer to the row, or use VoiceOver or Full Keyboard Access for a row's controls. We have not changed this without being able to try it with Zoom.
  - While VoiceOver is on, this is off. VoiceOver reaches a row's controls itself (VO-Right into the row) and presses them with VO-Space.
- Toolbar buttons are also menu commands: File, New for a screen's add button, and the Actions menu for the rest (the table below).

Return, Escape and Tab in forms:

- On Sign in, the two-step code and Unlock, Return presses the main button.
- In a sheet, Return presses the main button (Save, Add) when the keyboard is in a one-line box. Escape presses Cancel, Done or Back to the goal.
- In a box with several lines (a note's body, a letter, a message), Return starts a new line. It never saves. Tab leaves the box, Shift-Tab goes back, and Option-Tab types a tab. In Messages, Command-Return sends.
- Escape in a row's controls first goes back to the rows. Press it again to cancel the sheet.

Leaving a screen with unsaved changes: Back (Command-[, or the toolbar's Back), another section, Search and the sidebar ask first, "Leave without saving …?", with Keep editing and Discard changes (some screens offer Save as well, in their own question). The keys are the same wherever the question is asked, in the window or in a sheet, and in Administration's "What you typed in … is not saved yet.": Return or Escape keeps editing, Command-D discards. The question says so in its own words. The same holds for every form's own question when you cancel it with something typed ("Discard this letter?", "Discard this incident report? …" and the others), and where a question also offers to save, Command-S saves. While that question, an alert or any other sheet is open, Back does nothing, so pressing Command-[ twice cannot discard your work. In a sheet that has its own screens, Back goes back inside the sheet. In a website page it goes back in the page.

Every shortcut and menu command:

| Menu | Command | Shortcut | When |
| --- | --- | --- | --- |
| App menu | Sign Out… | | Signed in and unlocked |
| File | The add button of the screen in front, under the button's name: Add Client, New Session, Add Equipment, Add Reservation, Add Task, Add Booking, Add Contract, Add Device Request, Add Cohort, Add Article, Add Worksite Assessment, Report an Incident, New Message, Write a Practice Quiz (on a training track) | Command-N | On that screen, with no sheet open. On other screens the item reads New and is dimmed |
| Edit | Search | Command-F | No sheet open; staff who may open Clients. On Clients it goes to the Clients search box; anywhere else it opens Search |
| Edit, Spelling and Grammar | Show Spelling and Grammar | Command-Colon | In a text box |
| Edit, Spelling and Grammar | Check Document Now | Command-Semicolon | In a text box |
| Edit, Spelling and Grammar | Check Spelling While Typing, Check Grammar With Spelling, Correct Spelling Automatically | | In a text box |
| Edit, Substitutions | Show Substitutions, Smart Quotes, Smart Dashes, Text Replacement | | In a text box |
| Edit, Transformations | Make Upper Case, Make Lower Case, Capitalize | | In a text box |
| Edit, Speech | Start Speaking, Stop Speaking | | In a text box |
| Go | Back | Command-[ | The window or sheet in front has a screen (or a website page) to go back to |
| Go | Refresh | Command-R | Signed in and unlocked |
| Go | Dashboard, Clients, Referrals, Schedule, Equipment | Command-1 to Command-5 | No sheet open; the section is one you may open |
| Go | Alerts, Account settings, Administration | | No sheet open (Administration only for administrators) |
| Actions | Filters | | Clients |
| Actions | Add Note | Shift-Command-N | A client's record |
| Actions | Edit Client / Status | Command-E | A client's record |
| Actions | Upload Document | Command-U | A client's record |
| Actions | Log Hours | Command-L | A client's record, and Schedule |
| Actions | AI Case Summary, Add Training Track, Send Consent Request | | A client's record |
| Actions | Edit Track | Command-E | A training track |
| Actions | Schedule a Group Session | | Schedule |
| Actions | Show All Tasks, Including Done (or Show Open Tasks Only), Complete Several Tasks at Once | | Tasks |
| Actions | Show Closed (or Hide Closed) | | Incidents & safety |
| Actions | Generate Briefing | | The AI case briefing |
| Actions | The main button of the form being filled in, under its own name (Save …) | Command-S | Administration |
| Actions | Back in the Page, Reload the Page, Open the Page in Your Browser | | User guide and Privacy policy |
| Actions | Voice Assistant | Shift-Command-M | Where the assistant is turned on, with no sheet open |
| Actions | The assistant's microphone button, named "Voice Assistant: " and then the button's name at that moment (Voice Assistant: Start listening, …) | Shift-Command-M | In the assistant, unless another sheet is in front of it |
| Actions | Stop the Voice Assistant | Shift-Command-S | The assistant is listening, working or speaking |
| Recording | Pause Recording (or Resume Recording) | Shift-Command-P | A session is being recorded and the app is unlocked |
| Recording | Stop Recording | | A session is being recorded |
| Help | User Guide, Privacy Policy | | Not locked |
| (no menu) | Send the message | Command-Return | Messages, in the message box |
| (no menu) | Keep editing; Discard; Save (where the question offers it) | Return or Escape; Command-D; Command-S | A question about unsaved changes is open |
| (no menu) | Play or Pause | Space | The recording player |
| (no menu) | Close the assistant | Escape or Command-Period | The voice assistant |

The standard items of the app, Edit and Window menus (Undo, Redo, Cut, Copy, Paste, Select All, Minimize, Hide, Quit) work as in every Mac app. The Actions menu lists the commands of the screen in front; on a screen with none it says "No Actions for This Screen". Command-F is the app's Search, so there is no Find inside a text box.

The selected row (from 4.45.0). In lists you open or choose from, the selected row is dark navy with white text while the list has the keyboard, in the light and the dark appearance, so every line of it stays easy to read (7 to 1 or more). When the list does not have the keyboard, the selected row has an outline in the text colour instead. The sidebar keeps the Mac's own highlight.

Text size (from 4.45.0). Account settings, This Mac, Text size has five steps: Standard, Large (115 percent), Larger (130 percent), Very large (150 percent) and Largest (175 percent). A step makes the app's text, fields, buttons and list rows larger together, and from 4.45.0 the sidebar's rows and the section headings of lists too (a long sidebar name wraps onto more lines and the sidebar can be made wider); at Very large and Largest, buttons are at least 44 points tall (from 4.45.0 also the ones a screen sizes itself, such as the sign-in, signature and schedule buttons, which used to stay at 36 to 39). A new size takes effect when the app next opens, never while you work, so nothing typed is lost; "Quit and reopen now" is offered under the setting only while no form with unsaved changes is open and nothing is being recorded. The window's title bar, toolbar, menus and alerts stay at the Mac's own size (System Settings, Accessibility, Display, Text size, changes those), and pop-up menus and date fields grow to 36 points at most. Website pages shown in the app are zoomed by the same step.

Website pages (from 4.45.0). User guide and Privacy policy, in the sidebar, the Help menu and Account settings, open inside the app's window, under the app lock, with Back in the page, Reload and Open in your browser as buttons and in the Actions menu. Only the website's own pages are shown there; a link to anywhere else opens in your browser. The website sign-in used there is kept in memory only and goes when the app quits or the account changes. Record links in the Dashboard, the Action center, the AI case briefing and Alerts open the same way, in a sheet of the app's window with Back in the page, Reload, Open in your browser and Done (Escape closes it); until 4.45.0 they opened your browser. When a page asks a question ("Delete this?"), shows a message or asks for text, the app shows it as a dialog with the page's own words and OK and Cancel; a page's "Choose file" opens the Mac's Open panel. While a page is in front, Back (Command-[) goes back in the page and never leaves the screen under it. Under the app lock the page is hidden from VoiceOver with everything else. Account settings' links to the website (passkeys, calendar settings) still open in your browser, because a passkey can only be added there.

Screenshots and screen sharing (from 4.45.0). With "Keep this app out of screenshots and screen sharing" turned on in Account settings, This Mac (it is off to start with), the app asks macOS to leave its windows out of screenshots, screen recordings and a call's screen sharing, as the Android app does. This is a request to macOS, not a guarantee: some capture tools on recent macOS still show the windows, and nothing stops a photo of the screen. VoiceOver and the app's own session recording (sound only) are not affected. Tools that read the picture of a window (a remote helper who watches your screen, a screen recognition or OCR tool) cannot see the app while this is on, which is why it starts off; turn it off again for as long as you need them. On the iPhone, iOS lets no app block a screenshot; the app covers its screens in the app switcher. From 4.45.0 the iPhone app can also cover its screens while the screen is being recorded or mirrored (a screen recording, AirPlay, iPhone Mirroring, a call's screen sharing): turn on "Cover the app while the screen is recorded or mirrored" in Account settings. It is off to start with, because a person helping by watching the mirrored or shared screen could not see the app while it is on. With VoiceOver on, the cover is only a picture: VoiceOver still reads and works the app underneath. A screenshot still shows the screen, and nothing stops a photo of it.

Voice assistant (from 4.45.0). Where an administrator has turned the voice assistant on, it is on the Mac as on the iPhone: on the Dashboard, on a client's record and on a training track (where it knows which client and track are on screen), each with a Voice assistant button in the toolbar and Voice Assistant in the Actions menu, Command-Shift-M; from any other screen the same command opens it over that screen, which stays as it was. It listens with the Mac's microphone; macOS asks once for the microphone and for speech recognition, and if either was refused the assistant says where to turn it on (System Settings, Privacy & Security) and its Open System Settings button goes to that list; typing a request needs neither. When the app locks, the microphone and the voice stop; a question that was waiting for your answer still waits after the unlock. What you say is turned into text on the Mac when the Mac can do that, otherwise by Apple, exactly as on the iPhone (session recordings are different: they are always turned into text on the Mac only). In the assistant, Command-Shift-M is the microphone button (it starts listening, sends what was heard, or stops a reply and listens), and Stop (Command-Shift-S) is there whenever it is listening, working or speaking: it stops without sending and leaves the assistant open. Both are also in the Actions menu, under the names the buttons have at that moment, and work wherever the keyboard focus is. Done, Escape or Command-Period stops everything and closes it. A short sound says when the microphone opens (the Mac has no vibration). Nothing is saved until you answer the assistant's question with Accept and save or Decline, or by voice. Replies are spoken in the assistant's own voice, or read by VoiceOver when it is on (so they reach a braille display too). macOS VoiceOver does not tell an app when it has finished reading, so the app waits an estimated time before it listens again in hands-free (about 12 characters a second, at most a minute, as the Android app does with TalkBack); after a reply longer than that, and after any question read by VoiceOver, the microphone stays closed until you press Command-Shift-M or answer with the buttons, so it never hears VoiceOver as your answer. The listening options (pause before sending, read replies with VoiceOver, start listening when opened) are in Account settings and under Listening options in the assistant.

Widget and Shortcuts (from 4.45.0). The "Today's sessions" widget can be added to the desktop or Notification Centre (Control-click the desktop, Edit Widgets, then the app's name): how many sessions are scheduled today, when the next one starts and whether it is checked in, and never a client's name. It shows what the app saved when Schedule last loaded, and is cleared at sign-out and when the account changes. The same four actions as on the iPhone are in the Shortcuts app, Spotlight and Siri: Log hours, Add a note, Open voice assistant, and Today's sessions (which is answered without bringing the app forward and never names a client). macOS lists the widget and the actions once the app has been opened from Applications.

What the app keeps for reading with no signal (from 4.45.0, the same on every device): the last copy of your lists and of the 30 client records you opened most recently, for 14 days. A copy more than 14 days old is removed when the app opens and is not shown.

## Another organisation

Set your own `CMS_*` values and icon as above, create your own Developer ID certificate and notarization profile with your own Apple account, and run `ios/mac-release.sh`. Apple requires each organisation to sign and notarize under its own developer account. Sign in with Microsoft needs nothing more on the website or in Microsoft Entra: it works for any app ID of the right shape.
