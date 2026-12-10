# Release 4.47.0 — December 10, 2026

Web 4.47.0. No database change: the database stays at 4.45.0. The iPhone app, Mac app and Android app carry the new version number (4.47.0, builds 79 and version code 32) and are otherwise unchanged; nothing in this release needs a new app.

**Not deployed with deploy.sh.** It is installed with Administration, Software update, from a GitHub release. See "State" at the end for what has and has not been done.

**Why.** On 2026-12-10 the owner asked for recording in the web app, able to record Zoom calls, Remote Incident Manager and other services like them, on Windows and on a Mac. The apps already record (iPhone 4.40.0, Mac calls 4.42.0, Android 4.45.0). This release brings the same thing to the website, under the same rules the owner set for the apps on 2026-12-08: speech is turned into text on the device, the audio never leaves it and is kept 30 days, and everyone's agreement is confirmed every time.

**What it does**

1. **Record this session** on a client's Add a note form opens the recorder (`record.php`). Chrome or Edge, on Windows or a Mac. Firefox and Safari cannot capture a call's sound and are told the page needs Chrome or Edge.
2. **What to record.** The room, with the computer's microphone; or a call on the computer together with the microphone. A call's sound is taken with the browser's own share dialog (`getDisplayMedia`): the staff member chooses Entire Screen or the call's window and turns on "Also share system audio" (or "app audio", or "tab audio"). Only the sound is recorded; the picture is never read or stored. The call is not muted for the staff member. The program the call is in (for example Zoom) is typed and written on the note, as the Mac app names the call's app.
3. **Agreement, every time.** The start button is "Everyone agreed, record". Pressing it writes one audit row through `recording_web.php` ("Recording started on the website; the staff member confirmed everyone on the session agreed to be recorded.") before anything is recorded. The time the website gives back is the recording's time and the time agreement was confirmed. For the room the computer can say the notice (the existing setting); on a call the staff member says it.
4. **Kept in the browser, encrypted, 30 days.** The audio is stored in pieces as it is recorded (IndexedDB), each encrypted with AES-GCM under a key made in that browser that cannot be exported. The client's name, the call's program and the text are encrypted the same way. Every staff page runs a small script that deletes recordings older than 30 days, so one is not kept because nobody opened the recorder again. One recording can be 6 hours; it stops by itself then and is kept. Pause, Resume and "Choose the call's sound again" (if sharing stops, the microphone goes on) are on the page.
5. **Speech to text in the browser.** The Whisper base English model runs in the browser (transformers.js and ONNX Runtime, WebAssembly, several processor cores). The audio is never sent anywhere. The recording is stored in five-minute stretches; each stretch's text is saved as it is made, so closing the page or a failure loses at most the stretch in hand, and "Go on turning the recording into text" continues. A call's text is labelled line by line, "Staff member:" for the microphone and "Others on the call:" for the call's sound, as the Mac app labels it.
6. **Write the note.** The text goes to the client's note form as a Generate structured note request (so the AI also drafts goal progress and follow-up tasks, 4.46.0). Text over 20,000 characters is condensed part by part first, as the apps do. The recording's text is not put in the note. Saving the note stores a `note_recordings` row with app `website`; the note reads "Drafted from a session recording made on the website on … The recording stayed in the browser on that computer." and the audit log has the same.
7. **Recordings in this browser** (`record.php` with no client) lists what is kept: play (part by part), turn into text, write the note, delete.

**Speech files.** The speech software and model are open source (transformers.js 4.3.2, Apache-2.0; ONNX Runtime Web, MIT; Whisper base.en from onnx-community, MIT): 10 files, about 102 MB. They are not in the repository or the update package. An administrator presses "Install the speech files" on the AI assistant page; the website downloads them from cdn.jsdelivr.net and huggingface.co (HTTPS, fixed versions), checks each file's size and SHA-256 against `public/inc/speech_manifest.php`, and keeps them in the private folder (`speech/`). One press downloads for about 25 seconds and says how far it got; pressing again goes on. `speech_file.php` then serves them to signed-in staff only. Each staff browser loads them once (about 105 MB) and keeps them in its cache. Until they are installed the note form has no Record link and the recorder page says why. The same holds while the AI assistant is off (it drafts the note from the text), or session recording is off. In each case the recorder page still lists what that browser already keeps, to play or delete, and every staff page still deletes recordings past their 30 days.

**What reaches the website.** A check that the staff member is still signed in (`ping.php`, no content); that everyone agreed (client, track, session, room or call, the call's program); the text of a long recording, part by part, to condense; a keep-alive every minute while recording or turning into text, so the session is not ended for inactivity; and the note form with the text and the recording's details (time, length, whether the notice was spoken, room or call, program, and the recording's id in the browser, which is only handed back so that browser can mark the recording as written up). Never audio.

**Headers.** `record.php` is sent with `Cross-Origin-Opener-Policy: same-origin` and `Cross-Origin-Embedder-Policy: require-corp` (the model may then use several cores), `Permissions-Policy: microphone=(self), display-capture=(self)`, and its own content policy (`csp_policy_recorder()`): this site only, plus WebAssembly compilation and `blob:` audio for playback. Other pages are unchanged.

**Changed wording.** The setting is now "Let staff record sessions in the phone and Mac apps, and on the website in Chrome or Edge (…)"; its audit line is "Session recording in the apps and on the website on/off". One setting governs all of them.

**Not included**
- Suggested session hours from a recording (4.46.0, apps only) are not drafted on the website's client note form. Hours are logged on the track page as before.
- Languages other than English (the model is English only), and the larger, more accurate Whisper models.
- Using the graphics processor (WebGPU). The model runs on the processor.
- Recording in Firefox, Safari, or on a phone's browser. The phone apps record.

**Accessibility, as built**
- One page, in order: Before you record; Recording; Turn the recording into text; Recordings in this browser. Focus moves to each section's heading when it opens.
- Errors are one summary that takes focus, with a link to the field; the field is marked and described. No alert roles.
- Results are said once, in one polite status region. The time recorded is on the page but is not announced as it changes.
- Hints are inside labels. Every list button's name carries the recording it acts on. Delete asks first and names the recording.
- The page advises headphones whenever a screen reader is on, and says that sharing the entire screen records the screen reader too.

**Independent review.** A second reviewer read the recorder's scripts and the server code (read only; no browser was run). It found no way for audio to leave the browser, and nothing wrong in the storage, the capture choices, the headers, the installer or the checks on who may record for which client. It found these, all fixed before release, each with a test:
- Return in "Program the call is in" sent the form and left the page. It now presses the button.
- A recording that reached 6 hours was usually kept as a second or two over, which the website then refused for good. The kept length is now capped.
- The list could show a recording twice after stopping. It is now drawn once.
- Deleting a recording while it was being turned into text brought it back. Turning into text now stops at once and writes nothing more.
- A headset unplugged in mid-recording went unnoticed. The recording now stops, is kept, and the page says why.
- After signing in again in another tab, every request from the recorder page was refused until it was reloaded. The page now takes the current token and sends once more.
- The recording's text could land in the note form's narrative box (and be saved in the note) when the AI was off, or when the form arrived by way of a new sign-in. The recorder's own post now never leaves its text or the recording's details in the form unless a note was drafted from it, and the form says where the recording is.
- Turning session recording off left kept recordings in browsers past 30 days with no way to delete them. The clean-up and the list no longer depend on the setting.
- Smaller: Stop while turning into text now stops at once, also while the speech software is loading; a part whose sound cannot be read is said to be missing from the text instead of passing as silence; Write the note cannot be pressed twice; Previous and Next part keep the keyboard's place; the text is kept out of the browser's form restore; a scheduled session's note keeps its default subject.

Left as it is: the recorder page opened in a second tab while the first is recording lists that recording as stopped until the first tab's next save a minute later.

**Tests**
- `tests/v447_cases.php` (in `full_schema.php`): the speech list; the installer with its test hooks (missing file, wrong checksum, lock, success, audit); the recorder page's states and markup; real web requests through PHP's own server for the headers, the worker and model files, sign-in and token refusals and the JSON endpoint; the note form drafting from a recording and saving it, with every refusal.
- `tests/recorder.test.cjs`: the recorder's rules, source checks that no script names an outside address, uses the browser's cloud speech recognition, or can send audio, and checks that hold the review's fixes in place.
- `tests/recorder_browser.cjs` (CI only, never on a person's computer): real Chrome with Playwright. Chrome's fake microphone plays a sentence spoken by espeak-ng; the page records it, stores it encrypted, plays it back, turns it into text with the real model downloaded by the website's own installer, and fills the note form; then the list, the saved mark, delete, and the 30-day clean-up. Every request is kept, to show that only JSON and the note form were sent and nothing went to another address.

**Not checked by a person, and known limits**
- Nobody has used the recorder with JAWS, NVDA or VoiceOver. The browser's share dialog is the browser's own; how well each screen reader reads it, and how easy "Also share system audio" is to find, is not confirmed.
- No real call has been recorded with it. The browser test stands in for the share dialog, because a CI machine has no screen or system sound. Zoom, Teams, FaceTime and Remote Incident Manager are expected to work because the browser records what the computer plays, but each is unconfirmed, as is Edge on a Mac.
- On a Mac, a call's sound needs macOS 14.2 or later and Chrome 141 or later. Sharing one window's sound only is new in browsers and may not be offered; Entire Screen records every sound the computer plays, the staff member's screen reader included.
- Without headphones, the microphone also records the call from the speakers, and the text may repeat what others said under "Staff member".
- How long turning speech into text takes on an older laptop is not measured. Whisper base is less accurate than the phone and Mac apps' recognition for some voices and for synthetic speech; every draft is read before it is saved.
- The key protects the audio from someone reading the browser's files; it does not protect it from someone who can use that browser profile signed in as the staff member's computer account.
- Clearing the browser's site data deletes the recordings. A private (incognito) window keeps them only until it is closed.
- The install button is on the website's AI assistant page. In the apps' administration screens it has not been tried; it asks for proof of identity there like every other change.
- The live site has no speech files yet. The website's server must be able to reach cdn.jsdelivr.net and huggingface.co once; this is tried from GitHub's CI machine with the same code, not yet from the live server.

**State**
- Built and tested locally on 2026-12-10. Not committed, not published and not installed when this note was written; this section is updated when that changes.
