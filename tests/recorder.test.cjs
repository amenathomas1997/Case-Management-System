// Recording on the website (4.47.0): the recorder's rules (public/assets/recorder-core.js), and
// what its scripts may and may not do, read from their source. The scripts themselves run in a
// real browser in tests/recorder_browser.cjs. Synthetic text only.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const assets = path.join(__dirname, '..', 'public', 'assets');
const Core = require(path.join(assets, 'recorder-core.js'));
const read = (name) => fs.readFileSync(path.join(assets, name), 'utf8');
let passed = 0;
const pass = (label) => { passed++; console.log('PASS: ' + label); };

/* ---- lengths and days ---- */
assert.equal(Core.durationWords(0), 'under a minute');
assert.equal(Core.durationWords(59), 'under a minute');
assert.equal(Core.durationWords(60), '1 minute');
assert.equal(Core.durationWords(2700), '45 minutes');
assert.equal(Core.durationWords(3600), '1 hour');
assert.equal(Core.durationWords(3900), '1 hour 5 minutes');
assert.equal(Core.durationWords(21600), '6 hours');
pass('A recording\'s length is written as the website writes it');
const day = 86400000, made = Date.UTC(2026, 11, 10, 20, 0, 0);
assert.equal(Core.expired(made, made + 30 * day - 1, 30), false);
assert.equal(Core.expired(made, made + 30 * day, 30), true);
assert.equal(Core.expiresAtMs(made, 30), made + 30 * day);
pass('A recording is past its days exactly 30 days after it was made');

/* ---- sound ---- */
const silent = new Float32Array(16000 * 3);
const hiss = Float32Array.from({ length: 16000 * 3 }, (_, i) => (i % 2 ? 0.001 : -0.001));
const speech = new Float32Array(16000 * 3); for (let i = 32000; i < 48000; i++) speech[i] = 0.05 * Math.sin(i / 10);
assert.equal(Core.hasSound(silent, 16000), false);
assert.equal(Core.hasSound(hiss, 16000), false);
assert.equal(Core.hasSound(speech, 16000), true);
assert.equal(Core.hasSound(hiss, 16000, 0.0005), true);
assert.equal(Core.hasSound(new Float32Array(0), 16000), false);
pass('A silent or hissing stretch is not sent to the speech model; one second of speech anywhere in it is enough');
const left = Float32Array.from([1, 0, -1, 0.5]), right = Float32Array.from([0, 0, 1, 0.5]);
assert.deepEqual(Array.from(Core.mixDown([left, right])), [0.5, 0, 0, 0.5]);
assert.equal(Core.mixDown([left]), left);
pass('Two channels are averaged into one for the speech model');

/* ---- the model's text ---- */
assert.deepEqual(Core.cleanPieces([
  { t0: 0, t1: 2, text: '  We opened   the mail app. ' }, { t0: 2, t1: 4, text: '[BLANK_AUDIO]' }, { t0: 4, t1: 5, text: '(music)' }, { t0: 5, t1: 6, text: '...' },
  { t0: 6, t1: 8, text: 'Thank you.' }, { t0: 8, t1: 10, text: 'Thank you.' }, { t0: 10, t1: 12, text: 'thank you.' }, { t0: 12, t1: 14, text: 'Thank you.' },
  { t0: 14, t1: null, text: 'Then the client sent an email.' }, { t0: 16, t1: 18, text: '' },
]), [{ t0: 0, t1: 2, text: 'We opened the mail app.' }, { t0: 6, t1: 8, text: 'Thank you.' }, { t0: 14, t1: 14, text: 'Then the client sent an email.' }]);
assert.deepEqual(Core.cleanPieces([{ t0: 0, t1: 1, text: 'Yes.' }, { t0: 1, t1: 2, text: 'Yes.' }, { t0: 2, t1: 3, text: 'No.' }]).map(p => p.text), ['Yes.', 'Yes.', 'No.']);
assert.deepEqual(Core.cleanPieces(null), []);
pass('The model\'s notes about silence are dropped, a sentence it repeats three or more times is kept once, and something said twice is kept twice');
const room = [{ who: 'mic', at: 300, pieces: [{ t0: 0, t1: 2, text: 'Second stretch.' }] }, { who: 'mic', at: 0, pieces: [{ t0: 0, t1: 2, text: 'First stretch.' }, { t0: 2, t1: 4, text: 'More.' }] }, { who: 'mic', at: 600, pieces: [] }];
assert.equal(Core.transcript(room, 'room'), 'First stretch. More.\n\nSecond stretch.');
const call = [
  { who: 'mic', at: 0, pieces: [{ t0: 0, t1: 3, text: 'Hello, can you hear me?' }, { t0: 10, t1: 12, text: 'Good.' }, { t0: 12, t1: 14, text: 'Open the mail app.' }] },
  { who: 'call', at: 0, pieces: [{ t0: 4, t1: 6, text: 'Yes, I can.' }, { t0: 20, t1: 22, text: 'It is open.' }] },
  { who: 'call', at: 300, pieces: [{ t0: 0, t1: 2, text: 'I sent it.' }] },
];
assert.equal(Core.transcript(call, 'call'),
  'Staff member: Hello, can you hear me?\nOthers on the call: Yes, I can.\nStaff member: Good. Open the mail app.\nOthers on the call: It is open. I sent it.');
assert.equal(Core.transcript([], 'call'), '');
pass('A room recording is plain text in the order it was recorded; a call is labelled Staff member and Others on the call, line by line in the order things were said');

/* ---- long text ---- */
const long = Array.from({ length: 400 }, (_, i) => 'Line ' + i + ' of the synthetic recording, with enough words to be a sentence.').join('\n');
const parts = Core.splitParts(long, 5000, 20);
assert.ok(parts.length >= 5 && parts.every(p => p.length <= 5000 && p.startsWith('Line ') && p.endsWith('sentence.')));
assert.equal(parts.join('\n'), long);
assert.deepEqual(Core.splitParts('short text', 5000, 20), ['short text']);
assert.deepEqual(Core.splitParts('   ', 5000, 20), []);
assert.equal(Core.splitParts(long, 1000, 20), null);
const unbroken = Core.splitParts('x'.repeat(12000), 5000, 20);
assert.deepEqual(unbroken.map(p => p.length), [5000, 5000, 2000]);
pass('Long text is cut at line breaks into parts within the limit, losing nothing, and text needing more than 20 parts is refused');

/* ---- before recording ---- */
assert.deepEqual(Core.setupProblems('room', ''), []);
assert.deepEqual(Core.setupProblems('call', ' Zoom '), []);
assert.deepEqual(Core.setupProblems('call', '  '), [{ field: 'rec-source', message: 'Program the call is in: enter the program\'s name, for example Zoom.' }]);
assert.deepEqual(Core.setupProblems('call', 'x'.repeat(61)), [{ field: 'rec-source', message: 'Program the call is in: use 60 characters or fewer.' }]);
assert.deepEqual(Core.setupProblems('call', 'Zoom\nTeams'), [{ field: 'rec-source', message: 'Program the call is in: use plain text, on one line.' }]);
assert.equal(Core.startLabel('room'), 'Everyone agreed, record');
assert.equal(Core.startLabel('call'), 'Everyone on the call agreed, choose the call\'s sound and record');
assert.equal(Core.textProgress(0, 12), 'Turning the recording into text on this computer: part 1 of 12.');
assert.equal(Core.textProgress(12, 12), 'Turning the recording into text on this computer: part 12 of 12.');
assert.match(Core.itemName('Synthetic Client', made, 2700, 'en-US'), /^Synthetic Client, December 1[01], 2026 at \d{1,2}:\d{2}\s?[AP]M, 45 minutes$/);
assert.match(Core.itemName('', made, 30, 'en-US'), /^A client, .*, under a minute$/);
assert.equal(Core.STRETCH_SECONDS, 300);
pass('A call needs the program\'s name (one line, 60 characters at most), and the buttons, progress and list rows are worded for a screen reader');

/* ---- what the scripts may do (read from their source) ---- */
const recorder = read('recorder.js'), store = read('recorder-store.js'), speechJs = read('recorder-speech.js'), worker = read('speech-worker.js'), purge = read('recording-purge.js'), signout = read('recording-signout.js');
const all = { 'recorder.js': recorder, 'recorder-store.js': store, 'recorder-speech.js': speechJs, 'speech-worker.js': worker, 'recording-purge.js': purge, 'recording-signout.js': signout, 'recorder-core.js': read('recorder-core.js') };
for (const [name, source] of Object.entries(all)) {
  assert.ok(!/https?:\/\//.test(source), name + ' names no web address: everything it loads is this website\'s own');
  assert.ok(!/SpeechRecognition|webkitSpeechRecognition/.test(source), name + ' never uses the browser\'s own speech recognition, which can send audio to the browser\'s maker');
  assert.ok(!/XMLHttpRequest|sendBeacon|WebSocket|RTCPeerConnection|EventSource/.test(source), name + ' has no other way to send anything');
}
pass('No recorder script names an outside address, uses the browser\'s cloud speech recognition, or has another way to send data');
// The only requests the recorder makes are JSON to recording_web.php and a GET of ping.php with no body
// (is this person still signed in, and with which token); the only form it sends is the note form, with text.
const fetches = recorder.match(/fetch\(([^,)]*)/g) || [];
assert.deepEqual(fetches, ["fetch('ping.php'", "fetch('recording_web.php'"]);
assert.match(recorder, /fetch\('ping\.php', \{ credentials: 'same-origin', cache: 'no-store' \}\)/);
for (const other of [store, speechJs, purge]) assert.ok(!/\bfetch\(|\.submit\b|FormData/.test(other));
assert.ok(!/\bfetch\(|FormData/.test(signout) && (signout.match(/\.submit\b/g) || []).length === 1, 'signing out sends its own form and nothing else');
assert.ok(!/FormData|arrayBuffer\(\)|new Blob\(/.test(recorder), 'the page script never reads the audio into something it could send');
assert.deepEqual((recorder.match(/post\('([a-z]+)'/g) || []).sort(), ["post('alive'", "post('condense'", "post('consent'"]);
assert.match(recorder, /post\('condense', \{ client_id: meta\.clientId, part: i \+ 1, parts: parts\.length, text: parts\[i\], mode: meta\.mode \}\)/);
assert.match(recorder, /post\('consent', Object\.assign\(\{ client_id: cfg\.clientId, track_id: cfg\.trackId, session_id: cfg\.sessionId, mode: m \}, m === 'call' \? \{ call_source: source \} : \{\}\)\)/);
pass('The recorder sends the website only: that everyone agreed, text to condense, a keep-alive, and the note form; never audio');
// The speech worker loads the model from this website only.
assert.match(worker, /env\.allowRemoteModels = false;/);
assert.match(worker, /env\.allowLocalModels = true;/);
assert.match(worker, /env\.useWasmCache = false;/);
// The model folder is a path on this site (a full address makes the software skip its "is the file there" check, and it then loads no sound processor).
assert.match(worker, /env\.localModelPath = models\.pathname \+ models\.search;/);
assert.match(worker, /if \(models\.origin !== self\.location\.origin\) throw/);
assert.ok(!/env\.localModelPath = cfg\.models/.test(worker));
assert.match(worker, /wasmPaths = \{ mjs: cfg\.mjs, wasm: cfg\.wasm \}/);
assert.ok(!/fetch\(|importScripts/.test(worker));
assert.match(speechJs, /new Worker\(\(root\.__recSpeech \|\| \{\}\)\.worker, \{ type: 'module' \}\)/);
pass('The speech worker is told never to fetch a model from the public model host: only this website\'s copies');
// A call's sound is asked for without muting it for the person, and the picture is never recorded.
assert.match(recorder, /suppressLocalAudioPlayback: false/);
assert.ok(!/suppressLocalAudioPlayback: true/.test(recorder));
assert.match(recorder, /new MediaStream\(display\.getAudioTracks\(\)\)/);
assert.ok(!/getVideoTracks|new MediaRecorder\((display|live\.display)/.test(recorder), 'only the shared sound is recorded, never the picture');
assert.match(recorder, /audioBitsPerSecond: 32000/);
pass('Sharing a call never mutes it for the staff member, and only its sound reaches the recorder');
// Storage: a key that cannot be exported, a fresh random IV for every piece.
assert.match(store, /generateKey\(\{ name: 'AES-GCM', length: 256 \}, false, \['encrypt', 'decrypt'\]\)/);
assert.match(store, /const iv = crypto\.getRandomValues\(new Uint8Array\(12\)\);/);
assert.ok(!/exportKey|localStorage|sessionStorage|document\.cookie/.test(store + recorder + speechJs + purge + signout));
assert.match(purge, /indexedDB\.databases\(\)/);
assert.match(purge, /now - row\.recordedAt >= days \* 86400000/);
pass('The audio and text are encrypted with a key that cannot leave the browser, nothing is put in other storage, and every staff page deletes recordings past their days');
// Every element the page script reaches for is in the page the website builds.
const markup = fs.readFileSync(path.join(__dirname, '..', 'public', 'inc', 'recording_web.php'), 'utf8');
const ids = new Set([...recorder.matchAll(/\$\('([a-z-]+)'\)/g)].map(m => m[1]).concat([...recorder.matchAll(/\bon\('([a-z-]+)'/g)].map(m => m[1])));
const missing = [...ids].filter(id => !markup.includes('id="' + id + '"'));
assert.deepEqual(missing, []);
assert.ok(ids.size >= 25);
for (const name of ['csrf', 'body', 'track_id', 'session_id', 'rec_at', 'rec_seconds', 'rec_consent', 'rec_spoken', 'rec_mode', 'rec_source', 'rec_id', 'rec_shortened']) {
  assert.ok(recorder.includes("set('" + name + "'"), 'the note form\'s ' + name + ' is filled in');
}
pass('Every element the recorder uses (' + ids.size + ') is in the page, and every field of the note form is filled in');
// 4.47.0 review: what an independent reading of the code found, kept fixed.
assert.equal(Core.keptSeconds(21600.6, 21600), 21600);   // the 6-hour stop lands a moment late; the website refuses anything over
assert.equal(Core.keptSeconds(0.2, 21600), 1);
assert.equal(Core.keptSeconds(754.4, 21600), 754);
assert.equal(Core.keptSeconds(NaN, 21600), 1);
assert.equal(Core.unreadableWords(0), '');
assert.equal(Core.unreadableWords(1), '1 part of the recording could not be read and is missing from the text.');
assert.equal(Core.unreadableWords(3), '3 parts of the recording could not be read and are missing from the text.');
assert.ok(!/Math\.round\((session\.)?recordedMs \/ 1000\)\)/.test(recorder.replace(/at: Math\.round\(live\.recordedMs \/ 1000\)/g, '')), 'a recording\'s kept length always goes through keptSeconds');
assert.match(recorder, /setup\.addEventListener\('submit', \(event\) => \{ event\.preventDefault\(\); startPressed\(\); \}\)/);
assert.match(recorder, /const mine = \+\+listRun;/);
assert.match(recorder, /if \(mine !== listRun\) return;\n    list\.textContent = '';\n    list\.appendChild\(items\);/);
assert.match(recorder, /running\.gone = true; Speech\.stop\(\); \}\n      current = null; show\(\$\('rec-text'\), false\);\n      if \(running\) await running\.done;\n    \}\n    await Store\.remove\(meta\.id\);/);
assert.match(speechJs, /if \(gone\(\)\) return GONE;\n        secret\.parts\[partKey\]/);
assert.match(speechJs, /if \(gone\(\)\) return GONE;\n    const complete/);
assert.match(recorder, /mic\.getAudioTracks\(\)\.forEach\(t => t\.addEventListener\('ended'/);
assert.ok(recorder.indexOf('rec.start(15000);') < recorder.indexOf('meta.stretches.push('), 'a stretch is listed only after its recorder started');
assert.match(recorder, /if \(response\.status === 403 && !again\)/);
assert.match(recorder, /p\.headers\.get\('X-User-Id'\) !== String\(cfg\.userId\)/);
assert.match(recorder, /const signed = await signedIn\(\);\n      if \(signed !== true\) throw/);
assert.match(recorder, /if \(!sent\) \{ writeNote\.busy = false;/);
assert.ok(!/\.disabled = i/.test(recorder), 'the player\'s buttons keep the keyboard\'s place at either end');
assert.match(markup, /id="rec-note-form" autocomplete="off"/);
assert.match(markup, /readonly autocomplete="off"/);
pass('The review\'s findings stay fixed: the 6-hour length, Return in the form, the list drawn once, delete during text, a lost microphone, a refreshed token, one note per press');
// 4.48.0: the audit of 2026-12-15 (how the page behaves is in recorder_page.test.cjs).
assert.match(recorder, /const MICROPHONE = \{ echoCancellation: false, noiseSuppression: false, autoGainControl: false \};/);
assert.equal((recorder.match(/mediaDevices\.getUserMedia\(/g) || []).length, 1, 'the microphone is asked for in one place');
assert.ok(!/(echoCancellation|noiseSuppression|autoGainControl): true/.test(recorder), 'nothing asks the computer to process the microphone, which can change every program\'s sound');
assert.match(read('voice.js'), /if \(recordingNow\(\)\) \{/);
assert.equal(Core.isRunning({ id: 'a', state: 'recording', aliveAt: 1000 }, ['cms-recording:a'], 1e12), true);
assert.equal(Core.isRunning({ id: 'a', state: 'recording', aliveAt: 1e12 }, [], 1e12), false);
assert.equal(Core.isRunning({ id: 'a', state: 'recording', aliveAt: 1e12 - 60000 }, null, 1e12), true);
assert.equal(Core.isRunning({ id: 'a', state: 'recording', aliveAt: 1e12 - Core.ALIVE_MS }, null, 1e12), false);
assert.ok(signout.includes('ALIVE = ' + Core.ALIVE_MS + ';') && signout.includes("'" + Core.recordLock('') + "'") && signout.includes("'" + Core.textLock('') + "'"), 'the sign-out script looks for the locks the recorder holds');
assert.deepEqual(Core.microphones([{ kind: 'audioinput', deviceId: 'default', label: 'Default - One' }, { kind: 'audioinput', deviceId: 'communications', label: 'Communications - One' }, { kind: 'audioinput', deviceId: 'x', label: 'One' }, { kind: 'audioinput', deviceId: '', label: '' }, { kind: 'audiooutput', deviceId: 'y', label: 'Speakers' }]), [{ id: 'x', label: 'One' }]);
pass('4.48.0: the microphone is never processed, the assistant\'s microphone stays off while recording, and which tab is recording is known with locks and without');
// 4.49.0: the audit of 2026-12-31 (how the page behaves is in recorder_page.test.cjs).
{
  // 13: the call's sound, once heard, then none for a minute of recording: said once; sound clears it.
  let w = null, warned = 0, r;
  for (let s = 1; s <= 120; s++) { r = Core.callWatch(w, false, 1000); w = r.watch; assert.equal(r.warn, false); }   // nothing heard yet: the first-minute message is the page's
  r = Core.callWatch(w, true, 1000); w = r.watch; assert.deepEqual(r, { watch: { heard: true, quietMs: 0, warned: false }, warn: false, back: false });
  for (let s = 1; s <= 200; s++) { r = Core.callWatch(w, false, 1000); w = r.watch; if (r.warn) { warned++; assert.equal(s, 60); } }
  assert.equal(warned, 1);
  r = Core.callWatch(w, true, 1000); assert.deepEqual(r, { watch: { heard: true, quietMs: 0, warned: false }, warn: false, back: true });
  assert.equal(Core.callWatch({ heard: true, quietMs: 0, warned: false }, false, 60000).warn, false);   // one look after a minute is not a minute of silence
  assert.equal(Core.callWatch({ heard: true, quietMs: 0, warned: false }, false, -5).watch.quietMs, 0);
  assert.equal(Core.CALL_SILENT_MS, 60000);
  assert.equal(Core.CALL_STOPPED_WORDS, 'Call sound stopped being recorded: nothing has come from the call for a minute. If the call is still going, choose Choose the call\'s sound again.');
  assert.equal(Core.CALL_BACK_WORDS, 'Call sound is being recorded again.');
  // The Mac app's own sentences (its button is Try again), so the two cannot drift apart unnoticed.
  const swift = fs.readFileSync(path.join(__dirname, '..', 'ios', 'Sources', 'SessionRecording.swift'), 'utf8');
  assert.ok(swift.includes('static let callSoundStoppedMessage = "' + Core.CALL_STOPPED_WORDS.replace('choose Choose the call\'s sound again.', 'choose Try again.') + '"'));
  assert.ok(swift.includes('static let callSoundBackMessage = "' + Core.CALL_BACK_WORDS + '"'));
  assert.match(recorder, /if \(live\.analyser && live\.streams\.call\) checkCall\(live\.counted\);/);
  assert.ok(!/&& !live\.callHeard\) \{\n\s+const data = new Float32Array/.test(recorder), 'the call\'s sound is still looked at after it was first heard');
  assert.match(recorder, /if \(!ctx \|\| ctx\.state !== 'running' \|\| ctx\.currentTime === live\.callTime\) return;/);
  // 14: a recorder that ends by itself is noticed from its own events and by the clock, and what was asked for is told apart.
  assert.match(recorder, /rec\.addEventListener\('stop', \(\) => recorderEnded\(session, track, rec\)\);\n\s+rec\.addEventListener\('error', \(\) => recorderEnded\(session, track, rec\)\);/);
  assert.match(recorder, /if \(live !== session \|\| session\.stopping \|\| session\.recorders\[track\] !== rec\) return;/);
  assert.match(recorder, /if \(rec && rec\.state === 'inactive'\) recorderEnded\(live, track, rec\);/);
  assert.equal(Core.STOPPED_ITSELF_WORDS, 'The recording stopped because of a problem with the microphone. What was recorded is kept.');
  assert.ok(fs.readFileSync(path.join(__dirname, '..', 'ios', 'Sources', 'ClientsView.swift'), 'utf8').includes('"' + Core.STOPPED_ITSELF_WORDS + '"'), 'the iPhone and Mac apps\' sentence for a recording that stopped by itself');
  assert.equal(Core.CALL_STOPPED_ITSELF_WORDS, 'The call\'s sound is no longer being recorded, because its recording stopped by itself. Your microphone is still being recorded. To record the call again, choose Choose the call\'s sound again.');
  // 16: the note form the recorder sends carries what the hours suggestion is worked out from, and nothing new is asked of the website.
  for (const name of ['track_id', 'session_id', 'rec_at', 'rec_seconds']) assert.ok(recorder.includes("set('" + name + "'"));
  assert.deepEqual((recorder.match(/post\('([a-z]+)'/g) || []).sort(), ["post('alive'", "post('condense'", "post('consent'"]);
}
pass('4.49.0: call sound that stops after it was heard is said after a minute and said again when it is back, in the Mac app\'s words; a recorder that ends by itself is noticed at once; the note form carries the recording\'s length, time and track for the hours suggestion');
console.log('recorder.test.cjs: ' + passed + ' groups passed');
