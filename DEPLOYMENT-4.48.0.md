# Release 4.48.0 — December 17, 2026

Web 4.48.0. iPhone and Mac app 4.48.0 (build 83), Android app 4.48.0 (version code 35). No database change: the database stays at 4.45.0.

**Why.** On 2026-12-15 the owner asked for a code audit of session recording, after a real call on the Mac turned down the computer's sound. The audit found 25 problems (12 main, 13 smaller) on the Mac, iPhone, Android and the website. The owner answered "fix it all". On 2026-12-17 the owner reported that call recording with Mac build 81 (the sound fix) worked well on a real 74-minute call, and chose to release these fixes.

**What changed**
- **Starting.** iPhone and Mac: Cancel, or the form closing, while the server confirms consent stops the start. Website: Stop or Pause while the notice is spoken stops the start, and nothing is recorded. If the notice was not spoken, the note does not say it was, and staff are told to say it themselves.
- **Microphone.** All platforms: no sound from the microphone for 60 seconds of recording is said once. Mac: the microphone is named in the consent question, a Bluetooth microphone is warned of with Open Sound Settings, and after a device change the microphone is retried for 10 seconds. Website: a Microphone choice, no echo cancellation, noise suppression or automatic gain, and the microphone in use named on the page.
- **Sleep and pauses.** Mac and website: after sleep the recording is paused and stays paused until Resume; sleep is not counted. Website: a pause longer than 30 minutes stops the recording and keeps it. iPhone: a Resume that fails is said.
- **Stopping.** Website: the reason a recording stopped by itself stays on the page and in the list, the title changes and a sound plays if sound cues are on. iPhone and Mac: a recording cut short is told once when the app opens again.
- **Long recordings.** The server asks the AI once more for a shorter condensed part before cutting it, and says when it was shortened; every client tells staff once.
- **Website note form.** Generate pressed again on a note drafted from a recording keeps the typed narrative and the link to the recording.
- **Website browsers and tabs.** Recording is offered only in desktop Chrome and Edge. A second tab shows a running recording and leaves it alone.
- **Signing out (owner decision, 12-15).** Choosing Sign out on the website deletes every recording kept in that browser (audio, text and key), after a question when one has no saved note or is still running. Being signed out for inactivity does not delete them. If sign-out could not check the browser's storage, recordings without a saved note stay and the sign-in page says so. Staff guide and privacy page updated.
- **Android.** Finished text reaches the rough notes box; partial text is offered as partial; a second interruption is announced; making the text again replaces it; 0 free bytes is no longer "unknown"; failed saves are said; a kept draft belongs to its own recording; turning the phone during consent no longer cancels silently; playback failures are said.
- **Voice assistant.** On the iPhone, Mac and website it does not open the microphone or change the sound session while a session is recorded.

**Tests.** `tests/v448_cases.php`, `tests/recorder_page.test.cjs` and new checks in `tests/recorder.test.cjs`, `tests/accessibility.test.cjs`, `tests/ios_api_regression.py` and `RecordingAuditTest.kt`. `tests/recorder_browser.cjs` gained real-browser checks (no microphone processing, a second tab, signing out) that run only on GitHub.

**Known limits**
- None of the 25 fixes has been tried on a real recording, phone, browser or screen reader.
- A Bluetooth headset's microphone still lowers that headset's sound quality, whichever app opens it. The Mac now warns; the website advises.
- Website: sleep shorter than 90 seconds is still counted.
- The microphone warning may come on a headset that goes fully silent while the staff member only listens for a minute.
- A start cancelled on the form leaves its consent entry in the server's log.
- Android: turning a long recording into text may pause while another app is in front and goes on when it returns (no background service, which would need a Play Console declaration). Recordings past 30 days are deleted when the app is opened or running.
