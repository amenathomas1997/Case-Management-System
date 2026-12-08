# Release 4.40.0 — December 8, 2026

Web 4.40.0, iPhone app 4.40.0 (build 71), Android app 4.40.0 (version code 24, no changes besides the version). Database change: migration mig_4.40.0.sql (one new table, note_recordings); the database goes to 4.40.0.

**Not deployed with deploy.sh.** It is published as the GitHub release v4.40.0, and an administrator installs it with Administration, Software update. The phone apps are built from this tag.

**Why.** The owner asked on 2026-12-08 for session recording: record on the iPhone first, then a Mac app for the whole system that records Zoom, FaceTime, Teams, Remote Incident Manager (with its voice conversation setting on) and other apps. This is the first of those three releases (4.41.0 the Mac app, 4.42.0 recording on the Mac).

**Owner decisions (2026-12-08)**
- Speech is turned into text on the device only. Client audio never goes to the AI provider, to Apple's servers or to the website. Only the transcript text goes to the AI, when staff choose to make the note.
- The audio stays on the iPhone for 30 days, then it is deleted.
- Consent is confirmed every time before recording, and the confirmation is kept in the audit log and on the note.
- The Mac app (4.41.0) will be a direct download, signed and notarized.

**How it works**
1. An administrator turns on "Let staff record sessions in the iPhone app" in AI assistant settings (it starts off). "Say 'This session is being recorded for case notes.'" is on by default.
2. In a new case note, staff choose Record session and confirm "Everyone agreed, record". The website records the confirmation (recording_consent); the app speaks the notice and starts recording. With VoiceOver on, the button suggests headphones so VoiceOver's speech isn't recorded.
3. Recording carries on with the phone locked. A phone call pauses it. The audio is written as plain PCM so it survives the app being closed, then converted to AAC when it stops.
4. The iPhone turns it into text on the phone (SpeechAnalyzer on iOS 26, on-device SFSpeechRecognizer before that). The text goes into the session notes box. A long transcript is condensed part by part (ai_condense_transcript, up to 20 parts), then Generate structured note drafts the note, which staff edit and save.
5. The saved note carries one line: "Drafted from a session recording made in the iPhone app on … Everyone on the session agreed to be recorded (confirmed by … at …). The recording stayed on that phone." The website shows it on the client and track pages, the records copy and the export PDF.
6. "Recordings on this iPhone" (Account) lets staff play a recording, write its note or delete it. Signing out, a lost-phone wipe and switching servers delete them all.

**What changed**
- **Website:** settings on ai.php; recording_consent, ai_condense_transcript, the recording object on add_note (and add_note now returns the note's id), the recording on notes in the client and track_notes replies; the note_recordings table (no audio, no transcript); the summary line; records export, trash and restore; privacy page (English and Spanish) and the vendors page; audit labels.
- **iPhone:** SessionRecording.swift (recording, on-device transcription, the Recordings list and player) and the note editor; microphone and speech descriptions; background audio.

**Review.** Three reviews (website, iPhone, and app-to-server), then two more rounds on the fixes. What they caught and what was done:
- A long recording would have taken longer to condense than the app waits: condensing now happens one part per request from the app, finished parts are kept for Try again, and each part is cut to its share so the joined text always fits.
- A recording could be lost if the app was killed: recording is now PCM in CAF, checked on this Mac by killing a writer mid-recording (PCM read back 4.2 s; AAC in CAF read back nothing), and leftover recordings are recovered at launch.
- iOS could close the app while transcribing with the phone locked: every background task now has an expiry handler, and nothing is held while waiting for the unlock.
- Echo cancellation was dropped: it can quiet the client's voice. VoiceOver users are told to wear headphones.
- Also fixed: free-space checks, a stop while the phone is locked, cancelling and redoing transcription, VoiceOver focus after Record, Stop and transcription, offline use (settings kept per server and account), a note waiting offline never stuck by the setting or its age, drafts that keep no transcript text, and recording offered only with the AI note generator so a raw transcript is not saved as the note by default.

**Tests**
- tests/v440_cases.php: settings, consent (caseload, tracks and sessions, retries), condensing (limits, budget cut, redaction on every part, one AI call to generate), add_note validation and the transaction, the summary line on every page and in the export, trash, cascade, privacy pages, upgrade schema.
- tests/ios_api_regression.py: 407 checks, including compiled checks of the split rule, part caching, crash recovery, refusal handling and the settings cache.

**Not tested:** recording, the spoken notice and on-device transcription on a real iPhone, and a real AI provider's condensing. Try one short recording after installing, with and without headphones.

## Published (not deployed)

2026-12-08, from tag v4.40.0 (ddcf63f), after CI passed all three jobs. The iPhone job's first attempt was cancelled because GitHub had no Mac build machine free for 15 minutes; the rerun passed.

**Before publishing**
- The full suite passed on the final code: 3,644 checks, the browser check on 410 pages, the iPhone build with 0 warnings and 407 iPhone checks, the Android build, tests and lint, and the brand check.

**The GitHub release v4.40.0 (latest, not a pre-release) carries:**
- the install bundle, built from a clean checkout of the tag
- the signed update package: 369 files, including the migration, signature verified
- Neither package has private files or former brand text.

**Rehearsed:** installed with the 4.39.0 updater onto a copy of a 4.39.0 site.
- The signature verified, the plan showed no problems, and the backup was made first.
- The database change applied (note_recordings; schema 4.40.0), and 17 files were replaced.
- The sign-in page then served 4.40.0.
- On that test layout the updater asked for the cron files to be copied by hand; no cron file changed in this release.

**Still to try:** one short recording on a real iPhone, with and without headphones, after an administrator turns recording on in AI assistant settings.

The live site stays as it is until an administrator installs it with Software update. The 4.40.0 iPhone app is built from this tag.
