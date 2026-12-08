# Release 4.42.0 — December 8, 2026

Web 4.42.0, iPhone app 4.42.0 (build 73), Mac app 4.42.0 (build 73), Android app 4.42.0 (version code 26; no changes besides the version). Database change: migration mig_4.42.0.sql adds two columns to note_recordings (`mode`, `call_source`); the database goes to 4.42.0.

**Not deployed with deploy.sh.** It is published as the GitHub release v4.42.0, and an administrator installs it with Administration, Software update. The apps are built from this tag.

**Why.** On 2026-12-08 the owner asked for the Mac app to record any app's audio with the microphone: Zoom, FaceTime, Teams, Remote Incident Manager when its voice conversation setting is on, browsers and others ("then do rim and zoom and stuff as well"). The owner also asked that any organisation running its own copy can build the Mac app, as it can the iPhone app. This is the last of the three recording releases.

**Owner decisions (2026-12-08, unchanged from 4.40.0)**
- Speech is turned into text on the device only. Client audio never leaves the Mac; only the transcript text goes to the AI, when staff choose to make the note.
- Audio stays on the Mac for 30 days. It is deleted on sign-out, on a lost-device wipe and when the server is switched.
- Consent is confirmed every time, and is recorded in the audit log and on the note.

**How it works on the Mac**
1. **Choosing what to record.** In a new case note, "What to record" offers In the room (the microphone) or A call on this Mac.
   - For a call, "Call sound from" offers All sound on this Mac, or one running app.
   - All sound leaves out the app itself, VoiceOver and the system's speech.
   - Choosing an app also takes its helper processes: avconferenced for FaceTime, the Teams and RIM helpers, and browser audio processes.
   - Calls are offered only when the website reports `me.recording.calls`, which it does once its database is upgraded.
2. **Consent and the notice.**
   - Consent is confirmed every time ("Everyone on the call agreed, record").
   - For a call, the app shows the notice for staff to say aloud, and "I said it" starts unticked. Only a tick makes the note say the notice was given.
3. **Capture.**
   - Call sound comes from a Core Audio process tap. The microphone uses echo cancellation, and headphones are advised.
   - Each goes to its own crash-safe file, kept on one shared timeline.
   - On stop they become one two-channel AAC file: channel 1 is the staff member, channel 2 the call.
4. **Recording carries on while the app is locked or the staff member is in Zoom.**
   - A menu bar item (VoiceOver reads "Recording, 12 minutes"), the Dock menu and the lock screen offer Stop, and Pause/Resume when not locked.
   - "Call sound isn't being recorded" shows there and is announced once if the call's sound stops or never starts.
   - A recording stopped while its note is closed attaches itself the next time that note is opened, including after quitting.
5. **Transcription and the note.**
   - Each channel is transcribed on the Mac and merged into "Staff member:" and "Others on the call:" lines.
   - The AI is told that a remote screen reader's speech (for example over Remote Incident Manager) describes the other computer's screen and is not the client's words.
   - The note line reads: "Drafted from a recording of a call made in the Mac app on … with the sound from zoom.us and the staff member's microphone. Everyone on the call agreed to be recorded …".
6. **Permission.**
   - The first call recording asks for macOS's System Audio Recording permission.
   - macOS gives an app without that permission only silence, so after 20 seconds of silence the app says "No call sound yet", with Try again and Open System Settings. "Microphone only" is offered after 60 seconds.

**What changed**
- **Website**
  - The migration adds `mode` and `call_source`, and the recording rules accept them.
  - The call wording appears on notes, exports, the records copy and audit lines; room wording is unchanged, word for word.
  - The AI instructions for calls are added.
  - Call consent is refused until the database is upgraded.
  - Trash and restore keep a call's details.
  - The privacy notice (English and Spanish) covers calls and All sound on this Mac. The vendors page, staff guide and help are updated too.
  - The app kit has an optional Mac app download page (Administration, Phone apps).
- **Mac app**
  - New files: ios/Mac/MacCallCapture.swift, MacRecording.swift and MacAudioAtomics.h.
  - The recording, transcript and note editor changes are in shared files, behind macOS checks; the iPhone's behaviour and requests are unchanged.
- **Building the Mac app** (anyone with a Mac and an Apple developer account)
  - ios/mac-release.sh checks for Xcode first. It offers to install xcodegen and to save the notarization profile, and it makes the icon's Mac sizes itself. Each missing piece gets one plain sentence.
  - Two bugs that made it reject a correctly signed app are fixed.
  - A kit made on Phone apps with test values was built into a working Mac app, Apple silicon and Intel, with that organisation's ID, name, icon and download page.

**Review.** Three reviews (audio capture, recording screens and privacy, and the website), two rounds of fixes, and a re-review. The main problems found and fixed:
- **The recording notice:** a note could claim it was given when it wasn't.
- **The link to the note:** a call stopped from the menu bar or lock screen lost it.
- **Lost or misplaced call sound:**
  - an AirPods sample-rate switch went unnoticed;
  - unplugging a headset was reported as a permission refusal and then deleted the call sound;
  - the call could keep recording while the app showed Paused if the microphone failed to restart.
- **Restoring a deleted call note** from the Trash turned it into a room recording.
- **The privacy notice** did not mention All sound on this Mac.

**Tests**
- tests/v442_cases.php covers:
  - mode and source validation, the consent and note audit lines (including a 60-character source), the note line, and room output word for word;
  - the AI instructions;
  - refusals before the upgrade;
  - trash and restore, on databases with and without the migration;
  - privacy, help and the kit download page.
- tests/ios_api_regression.py: 523 checks, including compiled checks of the transcript merge, the call and room rule, the notice, the draft link and the messages.

**Not tested:** none of this has been tried on a real Mac with permission granted.
- **The permission:** the System Audio Recording prompt, and capture once it is allowed.
- **Real calls:** Zoom, Teams, FaceTime and Remote Incident Manager; a Bluetooth headset; a two-sided transcript.
- **System events:** sleep, logout and shutdown while recording.
- **VoiceOver:** announcements while another app is in front.

Before giving the Mac app to staff, record one short call with headphones and VoiceOver on.

## Published (not deployed)

2026-12-08, from tag v4.42.0 (fc46519), after CI passed all three jobs on the first attempt, including the iPhone and Mac builds.

**Before publishing**
- The full suite passed on the final code:
  - 3,747 checks;
  - the browser check on 410 pages;
  - the iPhone and Mac builds with 0 warnings each, and 523 app checks;
  - the Android build, tests and lint;
  - the brand check.

**The GitHub release v4.42.0 (latest, not a pre-release) carries:**
- the install bundle, built from a clean checkout of the tag;
- the signed update package: 370 files, including the migration, signature verified.
- Neither package has private files or former brand text, including the archives inside them.

**Rehearsed:** installed with the 4.41.0 updater onto a copy of a 4.41.0 site (database at 4.40.0).
- The signature verified, the plan showed no problems, and the backup was made first.
- The database change applied: note_recordings gained mode (default 'room') and call_source, and the schema is now 4.42.0.
- 16 files were replaced, and the sign-in page then served 4.42.0 with no errors.
- On that test layout the updater asked for the cron files to be copied by hand; no cron file changed in this release.

**Still to do, for the owner:**
- Build the 4.42.0 Mac app with `ios/mac-release.sh` and the 4.42.0 iPhone app with `ios/testflight.sh`, both from this tag.
- Record one short call with headphones and VoiceOver on, after allowing System Audio Recording.

The live site stays as it is until an administrator installs it with Software update.
