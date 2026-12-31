// The recorder page and signing out, run in Node with the real scripts and the real markup against
// a stand-in browser (tests/fake_browser.cjs): the defects the 2026-12-15 audit found, each held
// fixed. No browser, microphone or sound. What only a real browser shows is in recorder_browser.cjs.
// Synthetic names and text only.
const assert = require('node:assert/strict');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { makeBrowser } = require('./fake_browser.cjs');
const Core = require('../public/assets/recorder-core.js');
const built = JSON.parse(execFileSync('php', [path.join(__dirname, 'recorder_browser', 'page.php')], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 }));
const config = (markup, patch) => markup.replace(/data-config="([^"]*)"/, (_, raw) => 'data-config="' + JSON.stringify(Object.assign(JSON.parse(raw.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&amp;/g, '&')), patch)).replace(/&/g, '&amp;').replace(/"/g, '&quot;') + '"');
const FILES = ['recorder-core.js', 'recorder-store.js', 'recorder-speech.js', 'recorder.js'];
const SIGNOUT = '<form id="out" action="logout.php"><button id="out-button" type="submit">Sign out</button></form><div id="session-check-live"></div><div id="timeout-warn" hidden></div>';
const page = (patch) => SIGNOUT + config(built.client, patch || {});
const minute = 60000;
let passed = 0;
const pass = (label) => { passed++; console.log('PASS: ' + label); };

async function open(b, patch, more) { const t = b.tab(page(patch), (more && more.files) || FILES, more); await b.settle(); return t; }
async function record(b, t) { t.$('rec-start').click(); await b.settle(); }
const said = (t, text) => t.doc.said.filter(s => s.includes(text)).length;

(async () => {
  /* ---- 1: which browsers ---- */
  const brands = (...names) => ({ brands: names.map(brand => ({ brand })), mobile: false, platform: 'Windows' });
  assert.equal(Core.browserAllowed(brands('Not/A)Brand', 'Chromium', 'Google Chrome')), true);
  assert.equal(Core.browserAllowed(brands('Microsoft Edge', 'Chromium', ' Not A;Brand')), true);
  assert.equal(Core.browserAllowed(brands('HeadlessChrome', 'Chromium', 'Not=A?Brand')), true);
  assert.equal(Core.browserAllowed(brands('Chromium', 'Not=A?Brand')), true);
  for (const other of ['Opera', 'Brave', 'Vivaldi', 'YaBrowser', 'Samsung Internet']) assert.equal(Core.browserAllowed(brands('Chromium', 'Not.A/Brand', other)), false, other);
  assert.equal(Core.browserAllowed({ ...brands('Chromium', 'Google Chrome'), mobile: true }), false);
  assert.equal(Core.browserAllowed({ ...brands('Chromium', 'Google Chrome'), platform: 'Android' }), false);
  const ua = (s) => Core.browserAllowed({ brands: null, ua: s });
  assert.equal(ua('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Safari/605.1.15'), false);
  assert.equal(ua('Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0'), false);
  assert.equal(ua('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/140.0 Mobile/15E148 Safari/604.1'), false);
  assert.equal(ua('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36'), true);
  let b = makeBrowser();
  let t = await open(b, {}, { navigator: { userAgentData: undefined, userAgent: 'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Safari/605.1.15' } });
  assert.equal(t.text('rec-setup'), null);
  assert.match(t.text('rec-unsupported'), /^Recording needs a current version of Chrome or Microsoft Edge on a computer\./);
  pass('1: recording is offered in Chrome and Edge on a computer only; Safari, with every part the recorder uses, gets the Chrome or Edge message');

  /* ---- 2, 12: the microphone ---- */
  b = makeBrowser(); t = await open(b);
  assert.deepEqual(t.$('rec-mic').options.map(o => o.textContent), ['The computer\'s default microphone', 'Synthetic microphone', 'Synthetic USB headset']);
  t.$('rec-mic').value = 'mic-2';
  await record(b, t);
  assert.deepEqual(t.micAsked[0].audio, { echoCancellation: false, noiseSuppression: false, autoGainControl: false, deviceId: { exact: 'mic-2' } });
  assert.equal(t.text('rec-mic-name'), 'Microphone in use: Synthetic microphone.');
  assert.deepEqual(t.contexts.map(c => c.options), [{ sinkId: { type: 'none' } }]);
  assert.equal(t.window.cmsRecording, true);
  const quiet = t.doc.said.length;
  assert.ok(quiet <= 1, 'the list of microphones says nothing by itself');
  b = makeBrowser(); t = await open(b); t.$('rec-mic').value = 'mic-1'; t.micError = 'OverconstrainedError';
  await record(b, t);
  assert.equal(t.doc.activeElement.id, 'rec-errors');
  assert.equal(t.$('rec-mic').getAttribute('aria-invalid'), 'true');
  assert.match(t.text('rec-mic-err'), /^Microphone: the one you chose is not connected/);
  t.devices = t.devices.filter(d => d.deviceId !== 'mic-1'); t.$('rec-mic').dispatchEvent({ type: 'blur' }); await b.settle();
  assert.deepEqual([t.$('rec-mic').value, t.$('rec-mic').options.map(o => o.textContent)], ['mic-1', ['The computer\'s default microphone', 'Synthetic USB headset', 'Synthetic microphone (not connected)']]);
  pass('2, 12: the microphone is asked for with no processing; the chosen one is used and named in text; one that is gone is an error on its own field; the level is watched without opening a speaker');

  /* ---- 4, 13: the notice ---- */
  b = makeBrowser(); t = await open(b, { spokenNotice: true });
  await record(b, t);
  assert.equal(t.doc.activeElement.id, 'rec-live-h');
  assert.equal(t.text('rec-pause'), null);
  assert.equal(t.text('rec-stop'), 'Stop, do not record');
  t.$('rec-stop').click(); await b.settle(); await b.pass(10000);
  assert.equal(t.recorders.length, 0);
  assert.equal(b.rows('meta').length + b.rows('chunks').length, 0);
  assert.equal(t.track.readyState, 'ended');
  assert.equal(t.text('rec-outcome'), 'Stopped before recording began. Nothing was recorded.');
  assert.equal(said(t, 'Nothing was recorded.'), 1);
  assert.equal(t.doc.activeElement.id, 'rec-start');
  assert.equal(t.$('rec-start').getAttribute('aria-disabled'), 'false');
  assert.equal(t.window.cmsRecording, false);
  pass('4: Stop during the spoken notice calls the start off: nothing is recorded, that is shown and said once, and the keyboard is on the start button again; Pause is not there yet');
  await record(b, t); t.spoken[t.spoken.length - 1].onend(); await b.settle();
  assert.equal(t.text('rec-notice-missed'), null); assert.equal(t.text('rec-stop'), 'Stop and keep the recording'); assert.equal(t.text('rec-pause'), 'Pause');
  assert.equal(t.text('rec-outcome'), null);
  assert.equal(b.rows('meta')[0].spoken, true);
  b = makeBrowser(); t = await open(b, { spokenNotice: true });
  await record(b, t); await b.pass(8100); await b.pass(100);
  assert.equal(t.text('rec-notice-missed'), 'The notice was not spoken. Say it yourself.');
  assert.deepEqual(t.doc.said, ['Recording. The notice was not spoken. Say it yourself.']);
  assert.equal(b.rows('meta')[0].spoken, false);
  assert.ok(t.hushed >= 1, 'what is left of the notice is dropped');
  pass('13: a notice that was not spoken is shown and said; one that was is not mentioned');

  /* ---- 6: sleep ---- */
  assert.deepEqual(Core.tickTime(1000), { counted: 1000, slept: false });
  assert.deepEqual(Core.tickTime(61000), { counted: 61000, slept: false });   // a slowed-down background tab
  assert.deepEqual(Core.tickTime(Core.SLEEP_GAP_MS), { counted: 0, slept: true });
  assert.deepEqual(Core.tickTime(-5000), { counted: 0, slept: false });
  b = makeBrowser(); t = await open(b); await record(b, t);
  await b.pass(2 * minute);
  b.sleep(3 * 60 * minute); await b.pass(1000);
  const slept = 'Recording paused because the computer was asleep. Choose Resume to go on.';
  assert.equal(t.text('rec-state'), slept);
  assert.equal(t.text('rec-time'), 'Time recorded: 2 minutes.');
  assert.equal(t.recorders[0].state, 'paused');
  assert.match(t.doc.title, /^Recording paused — /);
  assert.deepEqual(t.cues, ['notify']);
  await b.pass(3000); assert.equal(said(t, slept), 1);
  t.$('rec-pause').click(); await b.pass(minute);
  assert.equal(t.recorders[0].state, 'recording');
  assert.equal(t.text('rec-time'), 'Time recorded: 3 minutes.');
  assert.equal(t.doc.title, 'Record a session');
  // Pressing Pause in the second after waking, before the clock has looked, must not resume or count the sleep either.
  b.sleep(60 * minute); t.$('rec-pause').click();
  assert.equal(t.text('rec-state'), slept); assert.equal(t.recorders[0].state, 'paused');
  pass('6: time asleep is not counted and the recording waits, paused, saying why once; a tab slowed to one tick a minute keeps counting');

  /* ---- 11, 5: a pause that is forgotten; the reason stays ---- */
  await b.pass(29 * minute); assert.notEqual(t.text('rec-live'), null);
  await b.pass(2 * minute); await b.pass(8000);
  const tooLong = 'The recording was paused for 30 minutes, so it was stopped. What was recorded is kept in this browser.';
  assert.equal(t.text('rec-live'), null);
  assert.equal(t.text('rec-ended-why'), tooLong);
  assert.equal(said(t, tooLong), 1);
  assert.match(t.doc.title, /^Recording stopped — /);
  assert.equal(t.cues[t.cues.length - 1], 'error');
  assert.equal(t.track.readyState, 'ended');
  assert.equal(t.window.cmsRecording, false);
  assert.equal(b.held.size, 0, 'nothing is held once it has stopped');
  assert.equal(b.rows('meta')[0].seconds, 180);
  assert.ok(t.$('rec-items').all().some(e => e.tag === 'p' && e.textContent === tooLong), 'the reason is on the list row');
  // The announcement is still there when the next one would have replaced it.
  const at = t.doc.said.indexOf(tooLong); assert.ok(at >= 0 && t.doc.said.length > at + 1, 'the messages after it wait their turn');
  const alive = t.posts.filter(p => p.action === 'alive').length; await b.pass(10 * minute);
  assert.equal(t.posts.filter(p => p.action === 'alive').length, alive, 'the sign-in is no longer kept alive');
  const again = await open(b, {}, { search: '?recording=' + b.rows('meta')[0].id });
  assert.equal(again.text('rec-ended-why'), tooLong);
  pass('5, 11: a recording paused for 30 minutes stops and is kept; the reason is said, stays on the page and its row, changes the title, plays a cue, and the microphone and the sign-in are let go');
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(5000);
  t.$('rec-list-h').focus(); t.track.dispatchEvent({ type: 'ended' }); await b.pass(1000);
  assert.match(t.text('rec-ended-why'), /^The microphone stopped, so the recording was stopped\./);
  assert.equal(t.doc.activeElement.id, 'rec-list-h');
  pass('5, 14: when it stops by itself, someone reading elsewhere on the page keeps their place');

  /* ---- 7: the microphone watch ---- */
  let w = null, warnings = 0;
  for (let s = 1; s <= 200; s++) { const r = Core.micWatch(w, 0.00049, 1000); w = r.watch; if (r.warn) { warnings++; assert.equal(s, 60); } }
  assert.equal(warnings, 1);
  let r = Core.micWatch(w, 0.0005, 1000); assert.deepEqual(r, { watch: { quietMs: 0, warned: false }, warn: false, heard: true });
  assert.equal(Core.micWatch(null, 0, 60000).warn, false);   // one look after a minute is not a minute of silence
  assert.equal(Core.peak(Float32Array.from([0.1, -0.4, 0.2])).toFixed(3), '0.400');
  b = makeBrowser(); t = await open(b); t.level = 0; await record(b, t);
  await b.pass(58000); assert.equal(t.text('rec-mic-state'), null);
  await b.pass(5 * minute);
  assert.equal(t.text('rec-mic-state'), Core.MIC_SILENT_WORDS); assert.equal(said(t, Core.MIC_SILENT_WORDS), 1);
  t.level = 0.2; await b.pass(2000); assert.equal(t.text('rec-mic-state'), null);
  t.level = 0.0001; await b.pass(62000); assert.equal(said(t, Core.MIC_SILENT_WORDS), 2);
  t.$('rec-pause').click(); await b.pass(5 * minute); t.$('rec-pause').click(); assert.equal(said(t, Core.MIC_SILENT_WORDS), 2);
  t.level = 0.2; await b.pass(2000);
  t.track.muted = true; t.track.dispatchEvent({ type: 'mute' }); await b.pass(3 * minute);
  assert.equal(t.text('rec-mic-state'), Core.MIC_MUTED_WORDS); assert.equal(said(t, Core.MIC_MUTED_WORDS), 1);
  t.track.muted = false; t.track.dispatchEvent({ type: 'unmute' }); assert.equal(t.text('rec-mic-state'), null);
  t.level = 0; t.stuck = true; await b.pass(3 * minute); assert.equal(t.text('rec-mic-state'), null);
  pass('7: a silent microphone is said once after a minute of recording, cleared by sound and said again after that; muting is said at once; pauses and a stalled sound engine are not taken for silence');

  /* ---- 14: the keyboard's place ---- */
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(5000);
  t.heldSpeech = true;
  t.$('rec-stop').click(); await b.pass(500);
  assert.equal(t.doc.activeElement.id, 'rec-text-h');
  t.$('rec-text-stop').click(); await b.pass(500);
  assert.equal(t.doc.activeElement.id, 'rec-text-start');
  t.$('rec-text-start').click(); await b.settle();
  assert.equal(t.doc.activeElement.id, 'rec-text-stop');
  t.$('rec-text-stop').click(); await b.pass(500);
  t.heldSpeech = false; t.$('rec-text-start').click(); await b.pass(3000);
  assert.equal(t.text('rec-text-state'), 'The recording is now text. Check it if you wish, then choose Write the note.');
  assert.equal(t.doc.activeElement.id, 'rec-write');
  assert.ok(!t.doc.focuses.slice(-1).includes('rec-text-h'));
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(5000); t.heldSpeech = true;
  t.$('rec-stop').click(); await b.pass(500); t.$('rec-text-stop').click(); await b.pass(500);
  t.heldSpeech = false; t.$('rec-text-start').click(); t.$('rec-list-h').focus(); await b.pass(3000);
  assert.equal(t.doc.activeElement.id, 'rec-list-h');
  pass('14: the keyboard moves from a button that goes away to the one that takes its place, and at the end only from that part of the page');
  b = makeBrowser(); t = await open(b);
  t.doc.querySelector('input[name="rec_mode"][value="room"]').checked = false; t.doc.querySelector('input[name="rec_mode"][value="call"]').checked = true;
  t.$('rec-source').value = 'Zoom'; await record(b, t); await b.pass(2000);
  assert.equal(t.contexts.length, 1, 'on a call the same sound engine measures the microphone');
  t.shared.tracks[0].dispatchEvent({ type: 'ended' }); await b.settle();
  // On the page the call fields are shown by the radio's change; here only the retry matters.
  t.$('rec-call-retry').click(); await b.pass(500);
  assert.equal(t.doc.activeElement.id, 'rec-pause');
  pass('14: after the call\'s sound is chosen again its button goes away and the keyboard is on Pause');

  /* ---- 10: two tabs ---- */
  for (const noLocks of [false, true]) {
    b = makeBrowser({ noLocks }); t = await open(b); await record(b, t); await b.pass(6 * minute);
    const id = b.rows('meta')[0].id;
    const second = await open(b);
    assert.equal(b.rows('meta')[0].state, 'recording');
    assert.match(second.$('rec-items').textContent, /Being recorded in another tab now\./);
    assert.equal(second.$('rec-items').all().filter(e => e.tag === 'button' || e.tag === 'a').length, 0, 'no Delete, Play or Turn into text');
    const direct = await open(b, {}, { search: '?recording=' + id });
    assert.equal(direct.text('rec-text'), null); assert.equal(direct.text('rec-outcome'), 'Being recorded in another tab now.');
    await b.pass(5 * minute);
    t.$('rec-stop').click(); await b.pass(4000);
    assert.equal(b.rows('meta')[0].stretches.length, 3); assert.equal(b.rows('meta')[0].seconds, 660);
  }
  // The tab that recorded it is gone: now it is a recording cut short.
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(3 * minute); b.held.clear();
  b.timers = []; const after = await open(b);
  assert.equal(b.rows('meta')[0].state, 'recorded'); assert.match(after.$('rec-items').textContent, /The page was closed, or the computer stopped/);
  pass('10: a second tab shows a running recording and leaves it alone, with locks and without; one whose tab has gone is closed as cut short');
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(11 * minute);
  b.idb.dbs.get('cms-recordings').chunks.rows = b.idb.dbs.get('cms-recordings').chunks.rows.filter(x => x.value.stretch !== 1);
  // The recorder stores the last pieces as it stops; stretch 1 has gone by then.
  t.$('rec-stop').click(); await b.pass(5000);
  assert.match(t.text('rec-text-state'), /1 part of the recording could not be read and is missing from the text\.$/);
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(5000); t.noData = true; t.$('rec-stop').click(); await b.pass(5000);
  assert.equal(t.text('rec-text-state'), 'No speech was found in the recording, so there is no text to write a note from.');
  pass('10: a stretch that is missing is said to be missing; one its recorder ended with no sound is not');
  // A note saved in another tab while this one works on the text keeps its mark.
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(5000); t.heldSpeech = true; t.$('rec-stop').click(); await b.pass(500);
  b.idb.dbs.get('cms-recordings').meta.rows[0].value.noteSavedAt = 5;
  t.$('rec-text-stop').click(); await b.pass(500); t.heldSpeech = false; t.$('rec-text-start').click(); await b.pass(3000);
  assert.deepEqual([b.rows('meta')[0].noteSavedAt, b.rows('meta')[0].state], [5, 'text']);
  pass('10: turning into text changes only its own part of the row');

  /* ---- 9: condensed parts ---- */
  b = makeBrowser(); t = await open(b, { condenseOver: 40, partChars: 100 }); await record(b, t); await b.pass(5000);
  t.pieces = () => Array.from({ length: 12 }, (_, i) => ({ t0: i, t1: i + 1, text: 'Synthetic sentence number ' + i + '.' }));
  t.$('rec-stop').click(); await b.pass(5000);
  let failAt = 3;
  t.condense = (sent) => sent.part === failAt ? null : { text: 'Condensed ' + sent.part + '.', shortened: sent.part === 2 };
  t.submit('rec-note-form'); await b.pass(3000);
  assert.equal(t.forms.length, 0); assert.match(t.text('rec-text-state'), /^The note was not started: The AI did not answer\./);
  failAt = 0; const before = t.posts.filter(p => p.action === 'condense').length;
  t.submit('rec-note-form'); await b.pass(3000);
  const asked = t.posts.filter(p => p.action === 'condense').slice(before).map(p => p.part);
  assert.equal(asked[0], 3, 'parts 1 and 2 are not asked for again');
  assert.equal(t.forms.length, 1);
  assert.equal(t.forms[0].fields.rec_shortened, '1');
  assert.ok(t.forms[0].fields.body.startsWith('Condensed 1.\n\nCondensed 2.\n\nCondensed 3.'));
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(5000); t.$('rec-stop').click(); await b.pass(5000); t.submit('rec-note-form'); await b.pass(3000);
  assert.equal(t.forms[0].fields.rec_shortened, '0');
  pass('9: condensed parts are kept through a failure with whether each was shortened, and the note form is told');

  /* ---- 15: storage ---- */
  assert.equal(Core.roomSeconds(4000 * 3600 / 0.75, 'room'), 3600);
  assert.equal(Core.roomSeconds(4000 * 3600 / 0.75, 'call'), 1200);
  b = makeBrowser(); t = b.tab(page(), FILES); t.lasting = false; t.free = 4000 * 1200 / 0.75; await b.settle();
  assert.match(t.text('rec-storage'), /^This browser has not agreed to keep recordings if the computer's disk gets full/);
  await record(b, t);
  assert.equal(t.doc.activeElement.id, 'rec-errors');
  assert.match(t.text('rec-errors'), /This browser has room for about 20 minutes of recording\./);
  assert.equal(t.micAsked.length, 0);
  await record(b, t); assert.equal(t.text('rec-state'), 'Recording.');
  await b.pass(5000); t.$('rec-stop').click(); await b.pass(3000);
  assert.equal(said(t, 'The browser may delete it sooner if the disk gets full.'), 1);
  b = makeBrowser(); t = await open(b); assert.equal(t.text('rec-storage'), null);
  pass('15: a browser that refuses lasting storage, and too little room, are said before recording; pressing again records anyway');

  /* ---- 3: signing out ---- */
  const STAFF = ['recording-purge.js', 'recording-signout.js'];
  const ALL = [...FILES, ...STAFF];
  const kept = () => b.rows('meta').length + b.rows('chunks').length + b.rows('keys').length;
  const out = async (tab) => { tab.$('out-button').focus(); tab.submit('out'); await b.settle(); };
  b = makeBrowser(); t = await open(b, {}, { files: STAFF }); await out(t);
  assert.deepEqual(t.forms, [{ action: 'logout.php', fields: { recordings: 'delete' } }]); assert.equal(b.idb.dbs.size, 0);
  pass('3: in a browser that has never recorded, Sign out signs out at once and creates nothing');
  const make = async (notes) => { b = makeBrowser(); const rec = await open(b); for (const note of notes) { const one = await open(b); await record(b, one); await b.pass(5000); one.$('rec-stop').click(); await b.pass(5000); }
    b.idb.dbs.get('cms-recordings').meta.rows.forEach((x, i) => { if (notes[i]) x.value.noteSavedAt = 1; }); return rec; };
  await make([true, true]); t = await open(b, {}, { files: STAFF }); await out(t);
  assert.equal(t.$('signout-ask'), null); assert.equal(kept(), 0); assert.equal(t.forms[0].fields.recordings, 'delete');
  pass('3: when every recording has a saved note, all are deleted with their sound and keys, and nothing is asked');
  await make([true, false, false]); b.idb.dbs.get('cms-recordings').meta.rows[1].value.userId = 99;
  t = await open(b, {}, { files: STAFF }); await out(t);
  const box = t.$('signout-ask');
  assert.equal(box.getAttribute('role'), 'alertdialog'); assert.equal(box.getAttribute('aria-modal'), 'true');
  assert.equal(t.$(box.getAttribute('aria-labelledby')).textContent, 'Sign out and delete the recordings?');
  assert.equal(t.$(box.getAttribute('aria-describedby')).textContent, '2 recordings in this browser have no saved note. Signing out deletes every recording in this browser, whoever made it. They cannot be recovered.');
  assert.equal(t.doc.activeElement.id, 'signout-stay'); assert.equal(t.text('signout-stay'), 'Stay signed in');
  t.key('Tab'); assert.equal(t.doc.activeElement.id, 'signout-go'); t.key('Tab'); assert.equal(t.doc.activeElement.id, 'signout-stay');
  t.submit('out'); await b.settle(); assert.equal(t.doc.body.all().filter(e => e.id === 'signout-ask').length, 1);
  t.key('Escape'); await b.settle();
  assert.equal(t.$('signout-ask'), null); assert.equal(t.doc.activeElement.id, 'out-button'); assert.equal(t.forms.length, 0); assert.equal(b.rows('meta').length, 3);
  await out(t); t.$('signout-stay').click(); await b.settle(); assert.equal(t.forms.length, 0);
  await out(t); t.$('signout-go').click(); await b.settle(); assert.equal(kept(), 0); assert.equal(t.forms.length, 1);
  pass('3: with recordings that have no saved note, the person is told how many, starts on Stay signed in, can leave with Escape, and only their yes deletes everyone\'s and signs out');

  b = makeBrowser(); const recording = await open(b, {}, { files: ALL }); await record(b, recording); await b.pass(minute); recording.$('rec-pause').focus();
  t = await open(b, {}, { files: STAFF }); await out(t);
  assert.match(t.text('signout-ask-p'), /^A recording is running now, on this page or in another tab\. Signing out stops it and deletes it\. Signing out deletes/);
  t.$('signout-stay').click(); await b.pass(minute); assert.equal(recording.recorders[0].state, 'recording');
  await out(t); t.$('signout-go').click(); await b.settle(); await b.pass(30000);
  assert.equal(recording.recorders[0].state, 'inactive'); assert.equal(recording.track.readyState, 'ended'); assert.equal(kept(), 0);
  assert.equal(recording.text('rec-live'), null); assert.equal(recording.doc.activeElement.id, 'rec-list-h');
  assert.match(recording.text('rec-outcome'), /^Someone signed out in this browser, so every recording in it was deleted\./); assert.equal(said(recording, 'Someone signed out'), 1);
  recording.recorders[0].piece(); await b.settle(); assert.equal(kept(), 0, 'a late piece of sound is not kept without its recording');
  b = makeBrowser(); t = await open(b, {}, { files: ALL }); await record(b, t); await b.pass(5000); t.heldSpeech = true; t.$('rec-stop').click(); await b.pass(500);
  const other = await open(b, {}, { files: STAFF }); await out(other); assert.match(other.text('signout-ask-p'), /^A recording is being turned into text now/);
  other.$('signout-go').click(); await b.pass(3000); t.heldSpeech = false; assert.equal(kept(), 0); assert.equal(t.text('rec-text'), null);
  pass('3: a recording or its text being made in another tab is named in the question; staying leaves it running, signing out stops it there, says so, and nothing is written back');
  b = makeBrowser(); t = await open(b, {}, { files: ALL }); await record(b, t); await b.pass(5000); await out(t); t.$('signout-go').click(); await b.settle();
  assert.equal(t.forms.length, 1); assert.equal(kept(), 0); assert.equal(t.track.readyState, 'ended');
  const leave = { type: 'beforeunload', preventDefault() { this.asked = true; } }; t.window.dispatchEvent(leave); assert.equal(leave.asked, undefined, 'the browser does not ask a second time');
  pass('3: on the recorder page itself one question is asked, not two');

  await make([false]); b.idb.hang = true; t = await open(b, {}, { files: STAFF }); await out(t); assert.equal(t.forms.length, 0);
  await b.pass(9000); assert.deepEqual(t.forms.map(f => f.fields.recordings), ['unknown']);
  b.idb.hang = false; assert.equal(b.rows('meta').length, 1);
  b = makeBrowser({ noStore: true }); t = await open(b, {}, { files: STAFF }); await out(t); assert.equal(t.forms.length, 1);
  b = makeBrowser(); t = await open(b, {}, { files: ['recording-signout.js'] }); await out(t); assert.equal(t.forms.length, 1);
  pass('3: signing out works when the browser\'s store is slow, missing, or its script did not load, and deletes nothing it could not ask about');
  await make([false]); t = await open(b, {}, { files: STAFF }); await out(t); t.$('timeout-warn').hidden = false; t.$('signout-stay').click(); await b.settle();
  assert.notEqual(t.doc.activeElement.id, 'out-button');
  pass('3: the question gives way to the inactivity warning and does not take the keyboard back from it');

  // The sign-in page.
  const LOGIN = '<p id="signout-recordings" role="status"></p>';
  const login = async (script) => { const l = b.tab(LOGIN, ['recording-purge.js'], { script }); await b.settle(); return l; };
  await make([true, false]); await login({ days: '30' }); assert.equal(b.rows('meta').length, 2);
  let l = await login({ days: '30', signout: 'unknown' }); assert.equal(b.rows('meta').length, 1);
  assert.equal(l.text('signout-recordings'), 'A recording with no saved note is still kept in this browser, because signing out could not check them. To delete it, sign in and sign out again.');
  b.now += 31 * 24 * 60 * minute; l = await login({ days: '30' }); assert.equal(b.rows('meta').length + b.rows('chunks').length, 0);
  await make([false]); l = await login({ days: '30', signout: 'delete' }); assert.equal(kept(), 0); assert.equal(l.text('signout-recordings'), '');
  pass('3: the sign-in page deletes what is past 30 days; after a session that ended by itself nothing else goes; after Sign out it finishes the deletion, or says what is left');

  /* ---- 4.49.0, the audit of 2026-12-31 ---- */
  const callMode = async (bb) => { const tab = await open(bb);
    tab.doc.querySelector('input[name="rec_mode"][value="room"]').checked = false; tab.doc.querySelector('input[name="rec_mode"][value="call"]').checked = true;
    tab.$('rec-source').value = 'Zoom'; await record(bb, tab); return tab; };
  // 13: sound came from the call, then none.
  b = makeBrowser(); t = await callMode(b); await b.pass(30000);
  assert.equal(t.text('rec-call-state'), null);
  t.level = 0; await b.pass(58000);
  assert.equal(t.text('rec-call-state'), null); assert.equal(said(t, 'Call sound stopped'), 0);
  await b.pass(4000); await b.pass(4000);
  assert.equal(t.text('rec-call-state'), Core.CALL_STOPPED_WORDS); assert.equal(said(t, Core.CALL_STOPPED_WORDS), 1);
  assert.equal(t.text('rec-call-retry'), 'Choose the call\'s sound again');
  await b.pass(5 * minute); assert.equal(said(t, Core.CALL_STOPPED_WORDS), 1, 'said once, however long the silence');
  t.$('rec-call-retry').focus();
  t.level = 0.1; await b.pass(2000); await b.pass(4000);
  assert.equal(t.text('rec-call-state'), null); assert.equal(t.text('rec-call-retry'), null); assert.equal(said(t, Core.CALL_BACK_WORDS), 1);
  assert.equal(t.doc.activeElement.id, 'rec-pause', 'the keyboard goes from the button that went away to Pause');
  assert.equal(t.recorders.filter(r => r.state === 'recording').length, 3, 'nothing stops: the microphone, the call and the mix are still recorded');
  // A pause is not silence; after it, a full minute of recording with no call sound is said again.
  t.level = 0; await b.pass(30000); t.$('rec-pause').click(); await b.pass(5 * minute); t.$('rec-pause').click(); await b.pass(28000);
  assert.equal(said(t, Core.CALL_STOPPED_WORDS), 1);
  await b.pass(4000); await b.pass(4000); assert.equal(said(t, Core.CALL_STOPPED_WORDS), 2);
  // A sound engine that stands still is not silence either.
  t.level = 0.1; await b.pass(3000); t.level = 0; t.stuck = true; await b.pass(3 * minute); assert.equal(said(t, Core.CALL_STOPPED_WORDS), 2);
  pass('4.49.0 (13): call sound that stops after it was heard is shown and said once after a minute of recording, with the button to choose it again; when it is back that is said once and the message goes; pauses and a stalled sound engine are not silence');
  // None from the start (the message there was before), then sound: the message goes, and that is said.
  b = makeBrowser(); t = b.tab(page(), FILES); t.level = 0; await b.settle();
  t.doc.querySelector('input[name="rec_mode"][value="room"]').checked = false; t.doc.querySelector('input[name="rec_mode"][value="call"]').checked = true;
  t.$('rec-source').value = 'Zoom'; await record(b, t); await b.pass(59000);
  assert.equal(t.text('rec-call-state'), null);
  await b.pass(4000); await b.pass(4000);
  assert.match(t.text('rec-call-state'), /^No sound has come from the call yet\./); assert.equal(said(t, 'No sound has come from the call yet.'), 1);
  await b.pass(3 * minute); assert.equal(said(t, 'No sound has come from the call yet.'), 1); assert.equal(said(t, 'Call sound stopped'), 0);
  t.level = 0.1; await b.pass(2000); await b.pass(4000);
  assert.equal(t.text('rec-call-state'), null); assert.equal(t.text('rec-call-retry'), null); assert.equal(said(t, Core.CALL_BACK_WORDS), 1);
  pass('4.49.0 (13): the first-minute message, which stayed on the page for the rest of the recording, goes when sound comes, and that is said once');

  // 14: a recorder that ends by itself.
  const ends = [
    ['its stop event', (rec) => { rec.state = 'inactive'; rec.dispatchEvent({ type: 'stop' }); }],
    ['its error event', (rec) => { rec.dispatchEvent({ type: 'error' }); }],
    ['the clock, with no event', (rec) => { rec.state = 'inactive'; }],
  ];
  for (const [how, end] of ends) {
    // Six minutes in: the first five-minute stretch is stored, and the second one's recorder is running.
    b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(6 * minute);
    t.$('rec-list-h').focus();
    assert.equal(t.recorders.length, 2);
    end(t.recorders[1]); await b.pass(1500); await b.pass(4000);
    assert.equal(t.text('rec-live'), null, how);
    assert.equal(t.text('rec-ended-why'), Core.STOPPED_ITSELF_WORDS, how); assert.equal(said(t, Core.STOPPED_ITSELF_WORDS), 1, how);
    assert.match(t.doc.title, /^Recording stopped — /); assert.equal(t.cues[t.cues.length - 1], 'error');
    assert.equal(t.doc.activeElement.id, 'rec-list-h', 'someone reading elsewhere keeps their place');
    assert.equal(t.track.readyState, 'ended'); assert.equal(t.window.cmsRecording, false); assert.equal(b.held.size, 0);
    assert.deepEqual([b.rows('meta')[0].state === 'recording', b.rows('meta')[0].seconds >= 360, b.rows('meta')[0].endedWhy], [false, true, Core.STOPPED_ITSELF_WORDS], how);
    assert.ok(b.rows('chunks').length >= 1, 'what was recorded is kept');
    assert.ok(t.$('rec-items').all().some(e => e.tag === 'p' && e.textContent === Core.STOPPED_ITSELF_WORDS), 'the reason is on the list row');
  }
  pass('4.49.0 (14): a recorder that stops by itself is noticed within a second from its stop event, its error event or the clock; the recording is stopped and kept, and the reason is said once, stays on the page and its row, changes the title and plays a cue');
  // Stopped on purpose, a new five-minute stretch and a pause are not "by itself".
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(11 * minute); t.$('rec-pause').click(); await b.pass(minute); t.$('rec-pause').click(); await b.pass(minute);
  assert.equal(said(t, Core.STOPPED_ITSELF_WORDS), 0); assert.notEqual(t.text('rec-live'), null);
  t.$('rec-stop').click(); await b.pass(5000);
  assert.equal(said(t, Core.STOPPED_ITSELF_WORDS), 0); assert.equal(t.text('rec-ended-why'), null); assert.equal(b.rows('meta')[0].endedWhy, null);
  pass('4.49.0 (14): Stop, Pause and the start of each new stretch are never taken for a recorder that stopped by itself');
  // On a call: the call's recorder ends by itself; the microphone goes on, and the call can be chosen again.
  b = makeBrowser(); t = await callMode(b); await b.pass(minute);
  const callRec = t.recorders.find(r => r.stream.getAudioTracks()[0].label === 'call');
  const firstShare = t.shared;
  callRec.state = 'inactive'; callRec.dispatchEvent({ type: 'stop' }); await b.pass(1500); await b.pass(4000);
  assert.equal(t.text('rec-call-state'), Core.CALL_STOPPED_ITSELF_WORDS); assert.equal(said(t, Core.CALL_STOPPED_ITSELF_WORDS), 1);
  assert.notEqual(t.text('rec-live'), null); assert.equal(t.recorders[0].state, 'recording'); assert.equal(firstShare.tracks[0].readyState, 'ended');
  await b.pass(3 * minute); assert.equal(said(t, Core.CALL_STOPPED_ITSELF_WORDS), 1); assert.equal(said(t, 'Call sound stopped'), 0);
  t.$('rec-call-retry').click(); await b.pass(500); await b.pass(4000);
  assert.equal(t.text('rec-call-state'), null); assert.equal(said(t, 'The call\'s sound is being recorded again.'), 1);
  assert.equal(t.recorders.filter(r => r.state === 'recording').length, 3);
  // Sharing stopped by the person keeps its own words, also when the recorder's stop is noticed first.
  const secondCall = t.recorders.filter(r => r.stream.getAudioTracks()[0].label === 'call').pop();
  t.shared.tracks[0].readyState = 'ended'; secondCall.state = 'inactive'; secondCall.dispatchEvent({ type: 'stop' }); await b.pass(1500);
  assert.match(t.text('rec-call-state'), /^The call's sound is no longer being recorded, because sharing was stopped\./);
  t.$('rec-stop').click(); await b.pass(5000);
  assert.equal(b.rows('meta')[0].endedWhy, null); assert.equal(b.rows('meta')[0].state !== 'recording', true);
  pass('4.49.0 (14): on a call, the call\'s recorder ending by itself is said once and the call can be chosen again; the microphone keeps recording; sharing that was stopped keeps its own words');

  // 16: the note form is sent with the track, the recording's length and its time, which the website's hours suggestion uses.
  b = makeBrowser(); t = await open(b); await record(b, t); await b.pass(20 * minute); t.$('rec-stop').click(); await b.pass(5000); t.submit('rec-note-form'); await b.pass(3000);
  assert.deepEqual([t.forms[0].fields.track_id, t.forms[0].fields.rec_seconds, t.forms[0].fields.rec_at, t.forms[0].fields.from_recording, t.forms[0].fields.ai_do],
    ['3', '1200', '2026-12-15 09:00:00', '1', 'generate']);
  assert.equal(t.forms[0].fields.session_id, undefined, 'a recording that is not for a scheduled session names none');
  pass('4.49.0 (16): Write the note sends the track, the recording\'s length and the time it was made, so the note form can suggest the session\'s hours');

  console.log('recorder_page.test.cjs: ' + passed + ' groups passed');
})().catch(e => { console.error(e); process.exitCode = 1; });
