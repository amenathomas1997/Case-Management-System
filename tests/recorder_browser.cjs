// Recording on the website (4.47.0) in a real browser: Chrome, driven by Playwright, on the CI
// machine only. The page is the recorder's real markup (recorder_markup() of
// inc/recording_web.php, printed by tests/recorder_browser/page.php) with the real scripts, the
// real speech software and model (downloaded and checksummed by the website's own installer,
// tests/recorder_browser/fetch.php), and the headers record.php and speech_file.php send. The
// website's answers (recording_web.php, client.php) are this test's own, and it keeps everything
// the browser sends, to show that no audio ever leaves the browser.
//
// What is real: the microphone path (Chrome's built-in fake microphone plays a spoken WAV file),
// MediaRecorder, the encrypted store, playing back, the speech model turning that speech into
// text on several processor cores, the note form's fields, deleting, and the 30-day clean-up.
// What is not: the browser's "share" dialog. A call's sound is supplied by a stand-in for
// getDisplayMedia (the same spoken file), because a CI machine has no screen or system sound.
//
// Never run on a person's own computer: it runs only when GITHUB_ACTIONS is "true".
//   CMS_SPEECH_DIR       the folder fetch.php filled
//   CMS_FAKE_SPEECH_WAV  a WAV file of someone speaking English
const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

if (process.env.GITHUB_ACTIONS !== 'true') {
  console.log('SKIP: tests/recorder_browser.cjs drives a real browser and runs only on the CI machine (GITHUB_ACTIONS=true).');
  process.exit(0);
}
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '..');
const speechDir = path.join(process.env.CMS_SPEECH_DIR || '', 'speech');
const wav = process.env.CMS_FAKE_SPEECH_WAV || '';
if (!fs.existsSync(speechDir) || !fs.existsSync(wav)) throw new Error('Set CMS_SPEECH_DIR (filled by tests/recorder_browser/fetch.php) and CMS_FAKE_SPEECH_WAV.');
const built = JSON.parse(execFileSync('php', [path.join(__dirname, 'recorder_browser', 'page.php')], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 }));
let passed = 0;
const pass = (label) => { passed++; console.log('PASS: ' + label); };
const sleep = (ms) => new Promise(r => setTimeout(r, ms));

/* ---------- the stand-in website ---------- */
const unescape = (s) => s.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
const escape = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
function withConfig(markup, patch) {
  return markup.replace(/data-config="([^"]*)"/, (_, raw) => 'data-config="' + escape(JSON.stringify(Object.assign(JSON.parse(unescape(raw)), patch))) + '"');
}
const speechUrls = { worker: 'speech_file.php?f=worker&v=1', lib: 'speech_file.php?f=transformers.min.js', mjs: 'speech_file.php?f=ort-wasm-simd-threaded.asyncify.mjs',
  wasm: 'speech_file.php?f=ort-wasm-simd-threaded.asyncify.wasm', models: 'speech_file.php?f=' };
function recorderPage(markup) {
  return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Record a session</title></head><body><main id="main"><h1>Record a session</h1>' + markup
    + '<script>window.__recSpeech=' + JSON.stringify(speechUrls) + ';window.__csrf="synthetic-csrf";</script>'
    + ['recorder-core', 'recorder-store', 'recorder-speech', 'recorder'].map(n => '<script src="assets/' + n + '.js"></script>').join('') + '</main></body></html>';
}
const seen = { consent: [], condense: [], alive: 0, notes: [], signouts: [], uploads: [], served: [] };
const isolation = { 'Cross-Origin-Embedder-Policy': 'require-corp', 'Cross-Origin-Resource-Policy': 'same-origin', 'Content-Security-Policy': built.csp };
const stamp = () => { const d = new Date(), p = (n) => String(n).padStart(2, '0'); return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds()); };
// The token the stand-in website accepts now. It changes once, as after signing in again in another tab.
let tokenNow = 'synthetic-csrf';
const server = http.createServer((req, res) => {
  const url = new URL(req.url, 'http://127.0.0.1');
  const body = [];
  req.on('data', c => body.push(c));
  req.on('end', () => {
    const sent = Buffer.concat(body);
    const send = (status, type, content, headers) => { res.writeHead(status, Object.assign({ 'Content-Type': type, 'Cache-Control': 'no-store' }, isolation, headers || {})); res.end(content); };
    if (req.method !== 'GET') seen.uploads.push({ path: url.pathname, type: String(req.headers['content-type'] || ''), bytes: sent.length });
    if (url.pathname === '/record.php' && req.method === 'GET') {
      const markup = url.searchParams.get('client') ? (url.searchParams.get('small') ? withConfig(built.client, { condenseOver: 40, partChars: 200 }) : built.client) : built.list;
      return send(200, 'text/html; charset=UTF-8', recorderPage(markup), { 'Cross-Origin-Opener-Policy': 'same-origin', 'Permissions-Policy': 'microphone=(self), display-capture=(self)' });
    }
    if (url.pathname === '/ping.php' && req.method === 'GET') return send(200, 'text/plain; charset=UTF-8', 'ok', { 'X-CSRF-Token': tokenNow, 'X-User-Id': '1' });
    if (url.pathname === '/plain.php' && req.method === 'GET') {
      // Any other staff page: it loads only the clean-up script, as the site's layout does.
      const saved = url.searchParams.get('saved');
      return send(200, 'text/html; charset=UTF-8', '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Another page</title></head><body><h1>Another page</h1>'
        + '<form method="post" action="logout.php"><input type="hidden" name="csrf" value="synthetic-csrf"><button type="submit" id="out">Sign out</button></form><div id="session-check-live" aria-live="polite"></div>'
        + '<script src="assets/recording-purge.js" defer data-days="30"' + (saved ? ' data-saved="' + escape(saved) + '"' : '') + '></script><script src="assets/recording-signout.js" defer></script></body></html>');
    }
    if (url.pathname === '/logout.php' && req.method === 'POST') {
      seen.signouts.push(Object.fromEntries(new URLSearchParams(sent.toString('utf8'))));
      return send(200, 'text/html; charset=UTF-8', '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Sign in</title></head><body><h1>Sign in</h1><p id="signout-recordings" role="status"></p>'
        + '<script src="assets/recording-purge.js" defer data-days="30" data-signout="' + escape(seen.signouts[seen.signouts.length - 1].recordings || 'unknown') + '"></script></body></html>');
    }
    if (url.pathname.startsWith('/assets/') && req.method === 'GET' && /^\/assets\/[a-z-]+\.js$/.test(url.pathname)) {
      return send(200, 'text/javascript; charset=UTF-8', fs.readFileSync(path.join(root, 'public', url.pathname)));
    }
    if (url.pathname === '/speech_file.php' && req.method === 'GET') {
      const asked = String(url.searchParams.get('f') || '');
      if (asked === 'worker') { seen.served.push('worker'); return send(200, 'text/javascript; charset=UTF-8', fs.readFileSync(path.join(root, 'public', 'assets', 'speech-worker.js'))); }
      let name = asked.replace(/^\/+/, '');
      if (name.startsWith(built.model + '/')) name = 'model/' + name.slice(built.model.length + 1);
      const entry = Object.prototype.hasOwnProperty.call(built.manifest, name) ? built.manifest[name] : null;
      if (!entry) return send(404, 'text/plain; charset=UTF-8', 'Not found.');
      seen.served.push(name);
      return send(200, entry[3], fs.readFileSync(path.join(speechDir, name.replace(/\//g, '__'))));
    }
    if (url.pathname === '/recording_web.php' && req.method === 'POST') {
      let input = null;
      try { input = JSON.parse(sent.toString('utf8')); } catch (e) {}
      if (!input || req.headers['x-csrf-token'] !== tokenNow) { seen.refused = (seen.refused || 0) + 1; return send(403, 'text/plain; charset=UTF-8', 'Invalid request token.'); }
      if (input.action === 'consent') { const at = stamp(); seen.consent.push(Object.assign({ confirmed_at: at }, input)); return send(200, 'application/json', JSON.stringify({ ok: true, confirmed_at: at })); }
      if (input.action === 'condense') { seen.condense.push(input); return send(200, 'application/json', JSON.stringify({ ok: true, text: 'Condensed part ' + input.part + ' of ' + input.parts + '.' })); }
      if (input.action === 'alive') { seen.alive++; return send(200, 'application/json', JSON.stringify({ ok: true })); }
      return send(400, 'application/json', JSON.stringify({ ok: false, error: 'Unknown action.' }));
    }
    if (url.pathname === '/client.php' && req.method === 'POST') {
      seen.notes.push({ query: url.search, fields: Object.fromEntries(new URLSearchParams(sent.toString('utf8'))) });
      return send(200, 'text/html; charset=UTF-8', '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Note form</title></head><body><h1 id="note-form">Note form</h1></body></html>');
    }
    return send(404, 'text/plain; charset=UTF-8', 'Not found.');
  });
});

/* ---------- helpers that run in the page ---------- */
const dump = (page) => page.evaluate(async () => {
  const dbs = await indexedDB.databases();
  if (!dbs.some(d => d.name === 'cms-recordings')) return { exists: false, meta: [], chunks: [], keys: [] };
  const db = await new Promise((res, rej) => { const r = indexedDB.open('cms-recordings'); r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });
  const all = (s) => new Promise((res, rej) => { const r = db.transaction(s).objectStore(s).getAll(); r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });
  const meta = await all('meta'), chunks = await all('chunks'), keys = await all('keys');
  db.close();
  return { exists: true,
    meta: meta.map(m => Object.assign({}, m, { secret: m.secret ? { iv: m.secret.iv.byteLength, bytes: m.secret.data.byteLength } : null })),
    chunks: chunks.map(c => ({ id: c.id, track: c.track, stretch: c.stretch, n: c.n, type: c.type, iv: c.iv.byteLength, bytes: c.data.byteLength, head: Array.from(new Uint8Array(c.data.slice(0, 4))) })),
    keys: keys.map(k => ({ userId: k.userId, type: k.key.type, extractable: k.key.extractable, algorithm: k.key.algorithm.name, usages: Array.from(k.key.usages).sort() })) };
});
const age = (page, days) => page.evaluate(async (ms) => {
  const db = await new Promise((res, rej) => { const r = indexedDB.open('cms-recordings'); r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });
  await new Promise((res, rej) => {
    const tx = db.transaction('meta', 'readwrite'), store = tx.objectStore('meta');
    store.getAll().onsuccess = (e) => { for (const m of e.target.result) { m.recordedAt -= ms; store.put(m); } };
    tx.oncomplete = res; tx.onerror = () => rej(tx.error);
  });
  db.close();
}, days * 86400000);
const text = (page, id) => page.evaluate((i) => (document.getElementById(i) || {}).textContent || '', id);
const hidden = (page, id) => page.evaluate((i) => { const e = document.getElementById(i); return !e || e.hidden; }, id);
const focused = (page) => page.evaluate(() => document.activeElement ? document.activeElement.id : '');
async function until(what, fn, ms) {
  const end = Date.now() + (ms || 15000);
  for (;;) {
    const v = await fn();
    if (v) return v;
    if (Date.now() > end) throw new Error('Timed out waiting for: ' + what);
    await sleep(200);
  }
}
/** Wait until the recording has become text (or the page says why not), and give the state line. */
async function textReady(page) {
  return until('the recording to become text', async () => {
    const s = await text(page, 'rec-text-state');
    if (/could not be turned into text|Stopped\./.test(s)) throw new Error('Turning into text failed: ' + s);
    return /The recording is now text\.|No speech was found/.test(s) ? s : null;
  }, 8 * 60000);
}

(async () => {
  await new Promise(r => server.listen(0, '127.0.0.1', r));
  const base = 'http://127.0.0.1:' + server.address().port;
  const browser = await chromium.launch({ channel: 'chrome', headless: true, args: [
    '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--use-file-for-fake-audio-capture=' + wav,
    '--autoplay-policy=no-user-gesture-required',
    // Nothing but this test's own server can even be found.
    '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1' ] });
  const outside = [];
  const problems = [], notes = [];
  async function newContext() {
    const context = await browser.newContext({ permissions: ['microphone'] });
    context.on('request', (r) => { const u = r.url(); if (!u.startsWith(base + '/') && !u.startsWith('blob:') && !u.startsWith('data:')) outside.push(u); });
    // The stand-in for the browser's share dialog: the picture is a blank square, the sound the spoken file.
    await context.addInitScript(() => {
      // What the browser really gave for each microphone the page asked for (the first recording's is checked).
      window.__micSettings = [];
      const ask = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
      navigator.mediaDevices.getUserMedia = async (options) => {
        const stream = await ask(options), s = stream.getAudioTracks()[0].getSettings();
        window.__micSettings.push({ echoCancellation: s.echoCancellation, noiseSuppression: s.noiseSuppression, autoGainControl: s.autoGainControl });
        return stream;
      };
      window.__displayMode = 'speech'; window.__displayCalls = []; window.__fakeDisplay = null;
      navigator.mediaDevices.getDisplayMedia = async (options) => {
        window.__displayCalls.push(JSON.parse(JSON.stringify(options || {})));
        if (window.__displayMode === 'refuse') { const e = new Error('Permission denied'); e.name = 'NotAllowedError'; throw e; }
        const canvas = document.createElement('canvas'); canvas.width = 16; canvas.height = 16; canvas.getContext('2d').fillRect(0, 0, 16, 16);
        const picture = canvas.captureStream(1).getVideoTracks();
        if (window.__displayMode === 'noaudio') return (window.__fakeDisplay = new MediaStream(picture));
        const sound = await navigator.mediaDevices.getUserMedia({ audio: true });
        return (window.__fakeDisplay = new MediaStream(picture.concat(sound.getAudioTracks())));
      };
    });
    const page = await context.newPage();
    page.on('pageerror', (e) => problems.push('page error: ' + e.message));
    // The speech software asks for optional model files this model does not have; the 404 it gets is its answer, not a fault.
    page.on('console', (m) => { if (m.type() !== 'error') return; if (/Failed to load resource/.test(m.text())) notes.push(m.text() + ' ' + (m.location().url || '')); else problems.push('console error: ' + m.text()); });
    return { context, page };
  }
  try {
    const { context, page } = await newContext();

    /* ---- a page that has never recorded is left alone ---- */
    await page.goto(base + '/plain.php');
    await sleep(800);
    assert.equal((await dump(page)).exists, false);
    pass('A staff page in a browser that has never recorded creates no store');

    /* ---- record the room ---- */
    await page.goto(base + '/record.php?client=7');
    assert.equal(await page.evaluate(() => window.crossOriginIsolated), true);
    assert.equal(await hidden(page, 'rec-unsupported'), true);
    assert.equal(await hidden(page, 'rec-setup'), false);
    await until('the list to be read', async () => (await text(page, 'rec-list-state')) === 'No recordings are kept in this browser.');
    await page.evaluate(() => { window.CMSRecorderCore.STRETCH_SECONDS = 5; });   // stretches of 5 seconds instead of 5 minutes
    await page.getByRole('button', { name: 'Everyone agreed, record', exact: true }).click();
    await until('recording to start', async () => !(await hidden(page, 'rec-live')));
    assert.equal(await focused(page), 'rec-live-h');
    assert.equal(await text(page, 'rec-live-h'), 'Recording Synthetic Client');
    assert.equal(await text(page, 'rec-state'), 'Recording.');
    assert.equal(await hidden(page, 'rec-setup'), true);
    await until('the announcement', async () => (await text(page, 'rec-status')) === 'Recording.');
    assert.equal(seen.consent.length, 1);
    assert.deepEqual({ ...seen.consent[0], confirmed_at: undefined }, { confirmed_at: undefined, action: 'consent', client_id: 7, track_id: 3, session_id: 0, mode: 'room' });
    pass('Choosing the button asks the website to record that everyone agreed, then records, with focus on the Recording heading and one announcement');
    // The microphone as it is: the browser was asked for no processing, and did none.
    assert.match(await text(page, 'rec-mic-name'), /^Microphone in use: .+\.$/);
    assert.equal(await page.evaluate(() => window.cmsRecording), true);
    const settings = await page.evaluate(() => window.__micSettings);
    assert.deepEqual(settings, [{ echoCancellation: false, noiseSuppression: false, autoGainControl: false }]);
    await sleep(3000);
    assert.equal(await hidden(page, 'rec-mic-state'), true, 'a microphone that gives sound is not said to be silent');
    pass('The microphone is opened with echo cancellation, noise suppression and automatic gain off, is named on the page, and its sound is seen');
    await page.getByRole('button', { name: 'Pause', exact: true }).click();
    assert.equal(await text(page, 'rec-state'), 'Recording paused.');
    assert.equal(await text(page, 'rec-pause'), 'Resume');
    await sleep(1500);
    await page.getByRole('button', { name: 'Resume', exact: true }).click();
    assert.equal(await text(page, 'rec-state'), 'Recording.');
    await sleep(10000);
    const during = await dump(page);
    assert.equal(during.meta.length, 1);
    assert.equal(during.meta[0].state, 'recording');
    assert.ok(during.chunks.length >= 1, 'audio is stored while recording, not only at the end');
    pass('Pause and Resume work, and the audio is being stored while the recording runs');
    /* ---- another tab, while it records ---- */
    const second = await context.newPage();
    await second.goto(base + '/record.php');
    await until('the list in the second tab', async () => (await second.locator('#rec-items li').count()) === 1);
    assert.match(await second.locator('#rec-items li').innerText(), /Being recorded in another tab now\./);
    assert.equal(await second.locator('#rec-items button, #rec-items a').count(), 0);
    assert.equal((await dump(second)).meta[0].state, 'recording');
    await second.goto(base + '/plain.php');
    await second.getByRole('button', { name: 'Sign out', exact: true }).click();
    const question = second.getByRole('alertdialog', { name: 'Sign out and delete the recordings?', exact: true });
    await question.waitFor();
    assert.match(await text(second, 'signout-ask-p'), /^A recording is running now, on this page or in another tab\./);
    assert.equal(await focused(second), 'signout-stay');
    await second.keyboard.press('Tab'); assert.equal(await focused(second), 'signout-go');
    await second.keyboard.press('Tab'); assert.equal(await focused(second), 'signout-stay');
    await second.keyboard.press('Escape');
    assert.equal(await question.count(), 0);
    assert.equal(await focused(second), 'out');
    assert.equal(seen.signouts.length, 0);
    await second.close();
    assert.equal(await text(page, 'rec-state'), 'Recording.');
    pass('Another tab shows the running recording, offers nothing to do with it, and asks before signing out would end it; Escape stays signed in');
    await page.getByRole('button', { name: 'Stop and keep the recording', exact: true }).click();
    await until('the text section', async () => !(await hidden(page, 'rec-text')));
    assert.equal(await hidden(page, 'rec-live'), true);
    assert.equal(await text(page, 'rec-text-h'), 'Turn the recording of Synthetic Client into text');
    const roomState = await textReady(page);
    const roomText = await page.locator('#rec-transcript').inputValue();
    console.log('  The speech model heard: ' + JSON.stringify(roomText));
    assert.equal(roomState, 'The recording is now text. Check it if you wish, then choose Write the note.');
    assert.match(roomText.toLowerCase(), /mail|message|client|program|opened|counselor/);
    assert.equal(await hidden(page, 'rec-write'), false);
    assert.equal(await focused(page), 'rec-text-h');
    pass('Stopping keeps the recording and turns it into text in the browser with the real speech model');
    assert.ok(seen.served.includes('worker') && seen.served.includes('transformers.min.js') && seen.served.includes('ort-wasm-simd-threaded.asyncify.wasm')
      && seen.served.includes('model/onnx/encoder_model_quantized.onnx') && seen.served.includes('model/onnx/decoder_model_merged_quantized.onnx') && seen.served.includes('model/tokenizer.json'));
    pass('The speech software and model came from this website\'s own addresses: ' + [...new Set(seen.served)].join(', '));

    /* ---- what is in the browser's store ---- */
    const kept = await dump(page);
    const rec = kept.meta[0];
    assert.equal(rec.state, 'text');
    assert.equal(rec.mode, 'room');
    assert.equal(rec.clientId, 7);
    assert.ok(rec.seconds >= 9 && rec.seconds <= 40, 'the time recorded leaves out the pause: ' + rec.seconds);
    assert.ok(rec.stretches.filter(s => s.track === 'mic').length >= 2, 'the recording is kept in stretches: ' + JSON.stringify(rec.stretches));
    assert.ok(rec.stretches.every(s => s.track === 'mic'));
    assert.ok(rec.secret && rec.secret.iv === 12 && rec.secret.bytes > 40);
    const clear = JSON.stringify(Object.assign({}, rec, { secret: null }));
    assert.ok(!clear.includes('Synthetic') && !/mail|message/i.test(clear), 'the client\'s name and the text are not readable in the store: ' + clear);
    assert.ok(kept.chunks.length >= 2 && kept.chunks.every(c => c.iv === 12 && c.bytes > 16 && c.type.startsWith('audio/webm')));
    // An unencrypted WebM file starts with these four bytes; no stored piece does.
    assert.ok(kept.chunks.filter(c => c.n === 0).every(c => c.head.join(',') !== '26,69,223,163'));
    assert.deepEqual(kept.keys, [{ userId: 1, type: 'secret', extractable: false, algorithm: 'AES-GCM', usages: ['decrypt', 'encrypt'] }]);
    pass('In the browser\'s store the audio, the client\'s name and the text are encrypted, with a key that cannot be exported');

    /* ---- write the note ---- */
    await Promise.all([page.waitForURL('**/client.php**'), page.getByRole('button', { name: 'Write the note', exact: true }).click()]);
    assert.equal(seen.notes.length, 1);
    const note = seen.notes[0].fields;
    assert.equal(seen.notes[0].query, '?id=7&tab=notes');
    assert.deepEqual({ ai_do: note.ai_do, from_recording: note.from_recording, csrf: note.csrf, track_id: note.track_id, rec_mode: note.rec_mode, rec_spoken: note.rec_spoken, rec_source: note.rec_source, rec_id: note.rec_id },
      { ai_do: 'generate', from_recording: '1', csrf: 'synthetic-csrf', track_id: '3', rec_mode: 'room', rec_spoken: '0', rec_source: '', rec_id: rec.id });
    assert.equal(note.body.replace(/\r\n/g, '\n'), roomText.trim());
    assert.equal(note.rec_at, seen.consent[0].confirmed_at);
    assert.equal(note.rec_consent, seen.consent[0].confirmed_at);
    assert.equal(note.rec_seconds, String(rec.seconds));
    assert.equal(seen.condense.length, 0);
    pass('Write the note sends the note form the text and the recording\'s details (the website\'s own time for when everyone agreed), and nothing else');

    /* ---- the list, playing back, the saved mark, deleting ---- */
    await page.goto(base + '/record.php');
    await until('the list', async () => (await page.locator('#rec-items li').count()) === 1);
    assert.match(await page.locator('#rec-items li h3').innerText(), /^Synthetic Client, [A-Z][a-z]+ \d{1,2}, \d{4} at \d{1,2}:\d{2}\s?[AP]M, under a minute$/);
    assert.match(await page.locator('#rec-items li p').first().innerText(), /^Turned into text; no note saved from it yet\. Deleted from this browser on [A-Z][a-z]+ \d{1,2}, \d{4}\.$/);
    const rowName = await page.locator('#rec-items li h3').innerText();
    assert.equal(await page.locator('#rec-items button').first().getAttribute('aria-label'), 'Play, ' + rowName);
    await page.locator('#rec-items button', { hasText: 'Play' }).click();
    await until('the player', async () => !(await hidden(page, 'rec-player')));
    const parts = rec.stretches.filter(s => s.track === 'mic').length;
    assert.equal(await text(page, 'rec-player-h'), 'Playing ' + rowName + ', part 1 of ' + parts);
    assert.equal(await focused(page), 'rec-player-h');
    await until('the audio to load', () => page.evaluate(() => { const a = document.getElementById('rec-audio'); return a.src.startsWith('blob:') && a.readyState >= 1 && !a.error; }));
    await page.getByRole('button', { name: 'Next part', exact: true }).click();
    await until('the second part', async () => (await text(page, 'rec-player-h')) === 'Playing ' + rowName + ', part 2 of ' + parts);
    await until('the second part to load', () => page.evaluate(() => { const a = document.getElementById('rec-audio'); return a.readyState >= 1 && !a.error; }));
    await page.getByRole('button', { name: 'Close the player', exact: true }).click();
    assert.equal(await hidden(page, 'rec-player'), true);
    assert.equal(await focused(page), 'rec-list-h');
    pass('The list names the recording and when it will be deleted, and it plays back part by part from the encrypted store');
    await page.locator('#rec-items a', { hasText: 'Write the note' }).click();
    await page.waitForURL('**/record.php?client=7&recording=' + rec.id);
    await until('the kept recording to open', async () => !(await hidden(page, 'rec-text')));
    assert.equal(await hidden(page, 'rec-setup'), true);
    assert.equal(await page.locator('#rec-transcript').inputValue(), roomText);
    assert.equal(await hidden(page, 'rec-write'), false);
    assert.equal(await hidden(page, 'rec-text-start'), true);
    pass('A kept recording opens again from the list with its text, ready to write the note, without being turned into text twice');
    await page.goto(base + '/plain.php?saved=' + rec.id);
    await until('the saved mark', async () => { const d = await dump(page); return d.meta.length === 1 && d.meta[0].noteSavedAt > 0; });
    await page.goto(base + '/record.php');
    await until('the list', async () => (await page.locator('#rec-items li').count()) === 1);
    assert.match(await page.locator('#rec-items li p').first().innerText(), /^A note from this recording was saved\. Deleted from this browser on /);
    pass('After its note is saved, the next page marks the recording, and the list says a note was saved from it');
    const asked = [];
    page.on('dialog', (d) => { asked.push(d.message()); d.accept(); });
    await page.locator('#rec-items button', { hasText: 'Delete' }).click();
    await until('the recording to be deleted', async () => (await text(page, 'rec-list-state')) === 'No recordings are kept in this browser.');
    assert.deepEqual(asked, ['Delete the recording of ' + rowName + '? It is removed from this browser and cannot be recovered. A note already saved from it is not changed.']);
    assert.equal(await focused(page), 'rec-list-h');
    await until('the announcement', async () => (await text(page, 'rec-status')) === 'The recording of ' + rowName + ' was deleted.');
    const afterDelete = await dump(page);
    assert.equal(afterDelete.meta.length, 0);
    assert.equal(afterDelete.chunks.length, 0);
    pass('Delete asks first, naming the recording, then removes it and every piece of its audio, and says so once');

    /* ---- record a call ---- */
    await page.goto(base + '/record.php?client=7&small=1');
    await until('the page', async () => (await text(page, 'rec-list-state')) !== 'Looking for recordings…');
    await page.getByLabel('A call on this computer, together with my microphone', { exact: false }).check();
    assert.equal(await hidden(page, 'rec-call-fields'), false);
    assert.equal(await text(page, 'rec-start'), 'Everyone on the call agreed, choose the call\'s sound and record');
    assert.equal(await text(page, 'rec-notice'), 'Before you choose the button, say to everyone on the call: “This session is being recorded for case notes.”');
    const consentBefore = seen.consent.length;
    await page.locator('#rec-start').click();
    await until('the error summary', async () => !(await hidden(page, 'rec-errors')));
    assert.equal(await focused(page), 'rec-errors');
    assert.equal(await page.locator('#rec-errors a').getAttribute('href'), '#rec-source');
    assert.equal(await page.locator('#rec-errors a').innerText(), 'Program the call is in: enter the program\'s name, for example Zoom.');
    assert.equal(await page.locator('#rec-source').getAttribute('aria-invalid'), 'true');
    assert.equal(await text(page, 'rec-source-err'), 'Program the call is in: enter the program\'s name, for example Zoom.');
    assert.equal(await page.evaluate(() => window.__displayCalls.length), 0);
    pass('A call with no program named is refused before anything is shared: one summary takes focus, linked to the field, which is marked and described');
    await page.locator('#rec-source').fill('Zoom');
    await page.evaluate(() => { window.__displayMode = 'noaudio'; });
    // Return in the field presses the button; it never sends the form and leaves the page.
    const addressBefore = page.url();
    await page.locator('#rec-source').press('Enter');
    await until('the not-shared message', async () => /The call's sound was not shared, so nothing was recorded\./.test(await text(page, 'rec-errors')));
    assert.equal(page.url(), addressBefore);
    assert.equal(await page.locator('#rec-source').getAttribute('aria-invalid'), null);
    assert.equal(await page.evaluate(() => window.__fakeDisplay.getTracks().every(t => t.readyState === 'ended')), true);
    await page.evaluate(() => { window.__displayMode = 'refuse'; });
    await page.locator('#rec-start').click();
    await until('the nothing-chosen message', async () => /Nothing was chosen to share, so nothing was recorded\./.test(await text(page, 'rec-errors')));
    assert.equal(seen.consent.length, consentBefore);
    assert.equal((await dump(page)).meta.length, 0);
    assert.equal(await hidden(page, 'rec-live'), true);
    pass('When the call\'s sound is not shared, or nothing is chosen, nothing is recorded, no agreement is written down, and the page says what to do');
    await page.evaluate(() => { window.__displayMode = 'speech'; });
    // The staff member signed in again in another tab meanwhile: this page's token is refused once,
    // the current one is taken from ping.php, and the agreement is sent again without a word.
    tokenNow = 'second-token';
    const refusedBefore = seen.refused || 0;
    await page.locator('#rec-start').click();
    await until('recording to start', async () => !(await hidden(page, 'rec-live')));
    assert.equal(await text(page, 'rec-state'), 'Recording the call\'s sound and your microphone.');
    assert.equal(seen.consent.length, consentBefore + 1);
    assert.equal((seen.refused || 0) - refusedBefore, 1);
    assert.equal(await page.evaluate(() => window.__csrf), 'second-token');
    assert.deepEqual({ ...seen.consent[consentBefore], confirmed_at: undefined }, { confirmed_at: undefined, action: 'consent', client_id: 7, track_id: 3, session_id: 0, mode: 'call', call_source: 'Zoom' });
    const askedFor = await page.evaluate(() => window.__displayCalls[window.__displayCalls.length - 1]);
    assert.equal(askedFor.audio.suppressLocalAudioPlayback, false);
    assert.ok(askedFor.video);
    assert.equal(await hidden(page, 'rec-call-retry'), true);
    await sleep(8000);
    // Sharing is stopped (as from the browser's own "Stop sharing" bar).
    await page.evaluate(() => window.__fakeDisplay.getTracks().forEach(t => { t.stop(); t.dispatchEvent(new Event('ended')); }));
    await until('the call-ended message', async () => !(await hidden(page, 'rec-call-state')));
    assert.match(await text(page, 'rec-call-state'), /^The call's sound is no longer being recorded, because sharing was stopped\. Your microphone is still being recorded\./);
    assert.equal(await hidden(page, 'rec-call-retry'), false);
    assert.equal(await text(page, 'rec-state'), 'Recording the call\'s sound and your microphone.');
    await sleep(2000);
    await page.getByRole('button', { name: 'Choose the call\'s sound again', exact: true }).click();
    await until('the call to be recorded again', async () => await hidden(page, 'rec-call-retry'));
    await until('the announcement', async () => (await text(page, 'rec-status')) === 'The call\'s sound is being recorded again.');
    await sleep(8000);
    await page.getByRole('button', { name: 'Stop and keep the recording', exact: true }).click();
    await textReady(page);
    const callText = await page.locator('#rec-transcript').inputValue();
    console.log('  The speech model heard, on the call: ' + JSON.stringify(callText));
    const lines = callText.split('\n');
    assert.ok(lines.length >= 2 && lines.every(l => /^(Staff member|Others on the call): \S/.test(l)), 'every line names who spoke');
    assert.ok(lines.some(l => l.startsWith('Staff member: ')) && lines.some(l => l.startsWith('Others on the call: ')));
    const callRec = (await dump(page)).meta[0];
    assert.equal(callRec.mode, 'call');
    assert.deepEqual(callRec.stretches.map(s => s.track + s.stretch).sort(), ['call0', 'call1', 'mic0', 'mix0']);
    assert.ok(!JSON.stringify(Object.assign({}, callRec, { secret: null })).includes('Zoom'));
    pass('A call is recorded as the microphone and the call\'s sound; when sharing stops the microphone goes on and the call can be chosen again; the text says who spoke');
    assert.ok(callText.length > 40, 'long enough to be condensed in this test');
    await Promise.all([page.waitForURL('**/client.php**'), page.getByRole('button', { name: 'Write the note', exact: true }).click()]);
    const callNote = seen.notes[1].fields;
    assert.ok(seen.condense.length >= 1 && seen.condense.every((c, i) => c.client_id === 7 && c.mode === 'call' && c.part === i + 1 && c.parts === seen.condense.length && c.text.length <= 200));
    const squash = (t) => t.replace(/\s+/g, ' ').trim();
    assert.equal(squash(seen.condense.map(c => c.text).join(' ')), squash(callText));
    assert.equal(callNote.body.replace(/\r\n/g, '\n'), seen.condense.map((c, i) => 'Condensed part ' + (i + 1) + ' of ' + seen.condense.length + '.').join('\n\n'));
    assert.deepEqual({ rec_mode: callNote.rec_mode, rec_source: callNote.rec_source, rec_id: callNote.rec_id, rec_at: callNote.rec_at }, { rec_mode: 'call', rec_source: 'Zoom', rec_id: callRec.id, rec_at: seen.consent[consentBefore].confirmed_at });
    pass('Text over the limit is condensed part by part (' + seen.condense.length + ' parts, nothing lost between them) before the note form gets it, with the call\'s program');

    /* ---- thirty days ---- */
    await page.goto(base + '/plain.php');
    await sleep(800);
    assert.equal((await dump(page)).meta.length, 1);
    await age(page, 29);
    await page.goto(base + '/plain.php');
    await sleep(800);
    assert.equal((await dump(page)).meta.length, 1);
    await age(page, 2);
    await page.goto(base + '/plain.php');
    await until('the old recording to be deleted', async () => { const d = await dump(page); return d.meta.length === 0 && d.chunks.length === 0; });
    pass('A recording is kept at 29 days and deleted, with all its audio, once it is past 30, by any staff page');

    /* ---- signing out ---- */
    await page.goto(base + '/record.php?client=7');
    await until('the list to be read', async () => (await text(page, 'rec-list-state')) === 'No recordings are kept in this browser.');
    await page.locator('#rec-start').click();
    await until('recording to start', async () => !(await hidden(page, 'rec-live')));
    await sleep(4000);
    const leaving = await context.newPage();
    leaving.on('pageerror', (e) => problems.push('page error: ' + e.message));
    await leaving.goto(base + '/plain.php');
    await leaving.getByRole('button', { name: 'Sign out', exact: true }).click();
    await Promise.all([leaving.waitForURL('**/logout.php'), leaving.getByRole('button', { name: 'Sign out and delete the recordings', exact: true }).click()]);
    assert.equal(seen.signouts.length, 1);
    assert.equal(seen.signouts[0].recordings, 'delete');
    await until('the recording tab to stop', async () => (await hidden(page, 'rec-live')) && !(await hidden(page, 'rec-outcome')));
    assert.match(await text(page, 'rec-outcome'), /^Someone signed out in this browser, so every recording in it was deleted\./);
    await sleep(1000);
    const gone = await dump(leaving);
    assert.deepEqual([gone.meta.length, gone.chunks.length, gone.keys.length], [0, 0, 0]);
    await leaving.close();
    pass('Choosing to sign out stops the recording in the other tab, which says so, and leaves no recording, sound or key in the browser');

    /* ---- nothing left the browser ---- */
    assert.deepEqual(outside, []);
    assert.ok(seen.uploads.every(u => (u.path === '/recording_web.php' && u.type.startsWith('application/json')) || (['/client.php', '/logout.php'].includes(u.path) && u.type.startsWith('application/x-www-form-urlencoded'))), JSON.stringify(seen.uploads));
    const biggest = Math.max(...seen.uploads.map(u => u.bytes));
    assert.ok(biggest < 20000, 'the largest thing sent to the website was ' + biggest + ' bytes');
    pass('Everything the browser sent was JSON to recording_web.php, the note form or the sign-out form (largest: ' + biggest + ' bytes), nothing went to any other address, and no audio was sent');
    assert.deepEqual(problems, []);
    // The browser also notes the requests this test had refused on purpose (the stale token, answered 403 and sent again).
    const refusedNotes = notes.filter(n => /status of 403 \(Forbidden\).*\/recording_web\.php$/.test(n));
    assert.ok(refusedNotes.length <= (seen.refused || 0), JSON.stringify(notes));
    assert.ok(notes.every(n => /speech_file\.php|favicon/.test(n) || refusedNotes.includes(n)), JSON.stringify(notes));
    pass('No script error was reported by the browser' + (notes.length ? ' (' + notes.length + ' optional speech files answered "not found", as expected)' : ''));
    await context.close();
  } finally {
    await browser.close();
    server.close();
  }
  console.log('recorder_browser.cjs: ' + passed + ' groups passed');
})().catch((e) => { console.error(e); process.exitCode = 1; });
