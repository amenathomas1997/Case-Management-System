// Recording on the website (4.47.0): the recorder page (record.php).
// Chrome or Edge on a computer. It records this computer's microphone, or a call's sound
// (shared through the browser's own "share" dialog, sound only) together with the microphone.
// The audio is kept in this browser, encrypted, for the days the site sets, and is turned into
// text here (recorder-speech.js). The website is sent only: that everyone agreed, the text when
// it must be condensed, and the text and the recording's details when the note is written.
// Rules with no browser parts are in recorder-core.js; storage is recorder-store.js.
(() => {
  'use strict';
  const box = document.getElementById('recorder');
  if (!box) return;
  const Core = window.CMSRecorderCore, Store = window.CMSRecorderStore, Speech = window.CMSRecorderSpeech;
  const cfg = JSON.parse(box.dataset.config || '{}');
  const $ = (id) => document.getElementById(id);
  const MIME = 'audio/webm;codecs=opus';
  const NOTICE = 'This session is being recorded for case notes.';

  /* ---------- saying things once ---------- */
  const statusBox = $('rec-status');
  let sayTimer = null;
  function say(text) {
    if (!statusBox) return;
    // Emptied first, then filled a moment later, so the same sentence is read when it is said twice.
    statusBox.textContent = '';
    clearTimeout(sayTimer);
    sayTimer = setTimeout(() => { statusBox.textContent = text; }, 60);
  }
  function show(el, on) { if (el) el.hidden = !on; }
  function focusOn(el) { if (el) { try { el.focus(); } catch (e) {} } }

  /* ---------- errors: one summary that takes focus, each tied to its field ---------- */
  function clearErrors() {
    const sum = $('rec-errors');
    if (sum) { sum.hidden = true; sum.textContent = ''; }
    const src = $('rec-source'), srcErr = $('rec-source-err');
    if (src) src.removeAttribute('aria-invalid');
    if (srcErr) { srcErr.hidden = true; srcErr.textContent = ''; }
  }
  function showErrors(problems) {
    const sum = $('rec-errors');
    if (!sum) return;
    sum.textContent = '';
    const title = document.createElement('p');
    title.className = 'legend-h';
    title.textContent = 'Please fix the following:';
    const list = document.createElement('ul');
    problems.forEach(p => {
      const li = document.createElement('li');
      if (p.field && $(p.field)) {
        const a = document.createElement('a');
        a.href = '#' + p.field; a.textContent = p.message;
        a.style.cssText = 'display:inline-flex; align-items:center; min-height:2.75rem;';
        li.appendChild(a);
        $(p.field).setAttribute('aria-invalid', 'true');
        const err = $(p.field + '-err');
        if (err) { err.textContent = p.message; err.hidden = false; }
      } else li.textContent = p.message;
      list.appendChild(li);
    });
    sum.appendChild(title); sum.appendChild(list);
    sum.hidden = false;
    focusOn(sum);
  }

  /* ---------- talking to the website ---------- */
  const SESSION_ENDED = 'Your session on the website has ended. Sign in again in another tab, then come back to this page. The recording is still in this browser.';
  const NO_CONNECTION = 'The website could not be reached. Check the connection and try again. The recording is still in this browser.';
  const SERVER_TROUBLE = 'The website had a problem. Try again in a moment. The recording is still in this browser.';
  /**
   * Whether this staff member is signed in now: true, false, or null when the website cannot be reached.
   * Every sign-in gives a new token, so after signing in again in another tab this page's token is
   * stale; ping.php gives the current one, for the same account only.
   */
  async function signedIn() {
    let p;
    try { p = await fetch('ping.php', { credentials: 'same-origin', cache: 'no-store' }); } catch (e) { return null; }
    if (p.status >= 500) return null;
    const token = p.headers.get('X-CSRF-Token');
    if (!p.ok || !token || p.headers.get('X-User-Id') !== String(cfg.userId)) return false;
    window.__csrf = token;
    return true;
  }
  async function post(action, body, again) {
    let response;
    try {
      response = await fetch('recording_web.php', { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.__csrf || '' }, body: JSON.stringify(Object.assign({ action: action }, body)) });
    } catch (e) { throw new Error(NO_CONNECTION); }
    // A refused token: nothing was done. Take the current one and send once more.
    if (response.status === 403 && !again) {
      const before = window.__csrf;
      if ((await signedIn()) === true && window.__csrf !== before) return post(action, body, true);
    }
    const toLogin = !!response.redirected && /\/login\.php(?:[?#]|$)/.test(String(response.url || ''));
    if (response.status === 401 || response.status === 403 || toLogin) throw new Error(SESSION_ENDED);
    let result = null;
    try { result = await response.json(); } catch (e) { throw new Error(SERVER_TROUBLE); }
    if (!result || typeof result !== 'object') throw new Error(SERVER_TROUBLE);
    if (response.ok) { try { document.dispatchEvent(new Event('cms:activity')); } catch (e) {} }
    if (!response.ok || !result.ok) { const err = new Error(result.error || SERVER_TROUBLE); err.field = result.field || null; throw err; }
    return result;
  }
  /** While a recording runs or is being turned into text the person is working: keep the session. */
  let aliveTimer = null;
  function keepAlive(on) {
    clearInterval(aliveTimer); aliveTimer = null;
    if (on) aliveTimer = setInterval(() => { post('alive', {}).catch(() => {}); }, 60000);
  }

  /* ---------- what this browser can do ---------- */
  function canRecord() {
    return !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder && MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(MIME)
      && Store.supported() && window.Worker && (window.OfflineAudioContext || window.webkitOfflineAudioContext) && window.isSecureContext !== false);
  }
  function canRecordCalls() { return !!(navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia && (window.AudioContext || window.webkitAudioContext)); }

  /* ---------- the recording in hand ---------- */
  let live = null;      // while recording
  let current = null;   // {meta, secret}: the recording shown in "Turn the recording into text"
  let textRun = null;   // while turning into text: {stop: bool}

  function uuid() {
    if (crypto.randomUUID) return crypto.randomUUID();
    const b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 0x0f) | 0x40; b[8] = (b[8] & 0x3f) | 0x80;
    const hex = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
    return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
  }
  function stopTracks(stream) { if (stream) stream.getTracks().forEach(t => { try { t.stop(); } catch (e) {} }); }
  function mode() {
    const picked = document.querySelector('input[name="rec_mode"]:checked');
    return picked && picked.value === 'call' ? 'call' : 'room';
  }

  function speakNotice() {
    return new Promise(resolve => {
      try {
        if (!window.speechSynthesis || !window.SpeechSynthesisUtterance) return resolve(false);
        const u = new SpeechSynthesisUtterance(NOTICE);
        speakNotice.held = u;   // held here, or the browser may drop it before it has been said
        let settled = false;
        const end = (ok) => { if (!settled) { settled = true; resolve(ok); } };
        u.onend = () => end(true); u.onerror = () => end(false);
        setTimeout(() => end(false), 8000);
        window.speechSynthesis.speak(u);
      } catch (e) { resolve(false); }
    });
  }

  function microphoneWords(e) {
    const n = e && e.name;
    if (n === 'NotAllowedError' || n === 'SecurityError') return 'The browser was not allowed to use the microphone, so nothing was recorded. Allow the microphone for this website in the browser\'s site settings, then choose the button again.';
    if (n === 'NotFoundError' || n === 'OverconstrainedError') return 'No microphone was found, so nothing was recorded. Connect one, then choose the button again.';
    if (n === 'NotReadableError') return 'The microphone could not be used, so nothing was recorded. Check that no other program is using it, then choose the button again.';
    return 'The recording could not start, so nothing was recorded. Check the microphone, then choose the button again.';
  }
  const CALL_NOT_SHARED = 'The call\'s sound was not shared, so nothing was recorded. Choose the button again; in the browser\'s dialog choose Entire Screen or the call\'s window, turn on Also share system audio (or Also share app audio, or Also share tab audio), then choose Share.';
  const CALL_NOT_CHOSEN = 'Nothing was chosen to share, so nothing was recorded. Choose the button again when you are ready.';

  async function chooseCallSound() {
    const audio = { echoCancellation: false, noiseSuppression: false, autoGainControl: false, suppressLocalAudioPlayback: false };
    const video = { frameRate: { ideal: 1, max: 5 } };
    try {
      return await navigator.mediaDevices.getDisplayMedia({ video: video, audio: audio, systemAudio: 'include', windowAudio: 'window', selfBrowserSurface: 'exclude', surfaceSwitching: 'exclude' });
    } catch (e) {
      // A browser that does not know one of the newer choices: ask again with the two every browser knows.
      if (e && e.name === 'TypeError') return navigator.mediaDevices.getDisplayMedia({ video: true, audio: true });
      throw e;
    }
  }

  async function startPressed() {
    if (live || startPressed.busy) return;
    clearErrors();
    const m = mode();
    const source = m === 'call' ? String(($('rec-source') || {}).value || '').trim() : '';
    const problems = Core.setupProblems(m, source);
    if (problems.length) { showErrors(problems); return; }
    startPressed.busy = true;
    const button = $('rec-start');
    button.setAttribute('aria-disabled', 'true');
    let display = null, mic = null;
    try {
      // The call's sound first: the browser only opens its share dialog straight after a press.
      if (m === 'call') {
        try { display = await chooseCallSound(); }
        catch (e) { showErrors([{ message: e && e.name === 'NotAllowedError' ? CALL_NOT_CHOSEN : CALL_NOT_SHARED }]); return; }
        if (!display.getAudioTracks().length) { stopTracks(display); display = null; showErrors([{ message: CALL_NOT_SHARED }]); return; }
      }
      try { mic = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } }); }
      catch (e) { stopTracks(display); showErrors([{ message: microphoneWords(e) }]); return; }
      // Everyone's agreement is recorded by the website when the recording starts.
      let consent;
      try {
        consent = await post('consent', Object.assign({ client_id: cfg.clientId, track_id: cfg.trackId, session_id: cfg.sessionId, mode: m }, m === 'call' ? { call_source: source } : {}));
      } catch (e) {
        stopTracks(display); stopTracks(mic);
        showErrors([{ field: e.field === 'call_source' ? 'rec-source' : null, message: String(e.message).replace(' The recording is still in this browser.', '') + ' Nothing was recorded.' }]);
        return;
      }
      let spoken = false;
      if (cfg.spokenNotice && m === 'room') {
        $('rec-setup').hidden = true; show($('rec-live'), true);
        $('rec-state').textContent = 'Saying that the session is being recorded…';
        spoken = await speakNotice();
      }
      try { await begin(m, source, mic, display, consent.confirmed_at, spoken); }
      catch (e) {
        // The browser would not keep the recording (its storage is full, or closed to this site).
        const broken = live;
        live = null;
        if (broken) { clearInterval(broken.timer); Object.values(broken.recorders).forEach(r => { try { if (r.state !== 'inactive') r.stop(); } catch (x) {} }); if (broken.ctx) { try { broken.ctx.close(); } catch (x) {} } }
        stopTracks(display); stopTracks(mic);
        keepAlive(false);
        show($('rec-live'), false); show($('rec-setup'), true);
        showErrors([{ message: 'The recording could not start, because this browser could not keep it. Check that the browser is not in a private (incognito) window and that the disk is not full, then choose the button again.' }]);
      }
    } finally {
      startPressed.busy = false;
      button.setAttribute('aria-disabled', 'false');
    }
  }

  async function begin(m, source, mic, display, confirmedAt, spoken) {
    const id = uuid();
    const meta = { id: id, userId: cfg.userId, clientId: cfg.clientId, trackId: cfg.trackId, sessionId: cfg.sessionId, recordedAt: Date.now(),
      recordedAtServer: confirmedAt, consentAt: confirmedAt, seconds: 0, mode: m, spoken: spoken, state: 'recording', stretches: [], noteSavedAt: null };
    const secret = { clientName: cfg.clientName, trackTitle: cfg.trackTitle, callSource: source, text: '', parts: {} };
    live = { meta: meta, secret: secret, mic: mic, display: display, recorders: {}, counters: {}, streams: {}, writes: Promise.resolve(), failed: null,
      recordedMs: 0, last: Date.now(), paused: false, stretchStartedMs: 0, warned: false, callHeard: false, callWarned: false, ctx: null, mixDest: null, callNode: null, analyser: null, wake: null };
    await Store.persist();
    await Store.saveMeta(meta, secret);
    live.streams.mic = mic;
    // A headset that is unplugged or switched off: the recording stops and is kept, and the page says so.
    mic.getAudioTracks().forEach(t => t.addEventListener('ended', () => {
      if (live && live.mic === mic) stopRecording('The microphone stopped, so the recording was stopped. What was recorded is kept in this browser.');
    }));
    if (m === 'call') {
      const Ctx = window.AudioContext || window.webkitAudioContext;
      live.ctx = new Ctx();
      try { if (live.ctx.state === 'suspended') await live.ctx.resume(); } catch (e) {}
      live.mixDest = live.ctx.createMediaStreamDestination();
      live.ctx.createMediaStreamSource(mic).connect(live.mixDest);
      live.streams.mix = live.mixDest.stream;
      attachCall(display);
    }
    Object.keys(live.streams).forEach(startStretch);
    try { if (navigator.wakeLock && navigator.wakeLock.request) live.wake = await navigator.wakeLock.request('screen'); } catch (e) {}
    live.timer = setInterval(tick, 1000);
    keepAlive(true);
    $('rec-setup').hidden = true;
    show($('rec-live'), true);
    $('rec-state').textContent = m === 'call' ? 'Recording the call\'s sound and your microphone.' : 'Recording.';
    $('rec-pause').textContent = 'Pause';
    updateTime();
    focusOn($('rec-live-h'));
    say(m === 'call' ? 'Recording the call and your microphone.' : 'Recording.');
  }

  /** The call's sound, when first shared or shared again: its own track, and into the mix kept for playing back. */
  function attachCall(display) {
    live.display = display;
    const sound = new MediaStream(display.getAudioTracks());
    live.streams.call = sound;
    if (live.callNode) { try { live.callNode.disconnect(); } catch (e) {} }
    live.callNode = live.ctx.createMediaStreamSource(sound);
    live.callNode.connect(live.mixDest);
    live.analyser = live.ctx.createAnalyser();
    live.analyser.fftSize = 2048;
    live.callNode.connect(live.analyser);
    live.callSince = live.recordedMs; live.callHeard = false; live.callWarned = false;
    display.getTracks().forEach(t => t.addEventListener('ended', () => callEnded(display)));
    show($('rec-call-state'), false);
    show($('rec-call-retry'), false);
  }

  function callEnded(display) {
    if (!live || live.display !== display) return;
    stopTracks(display);
    live.display = null;
    const rec = live.recorders.call;
    if (rec && rec.state !== 'inactive') { try { rec.stop(); } catch (e) {} }
    delete live.recorders.call; delete live.streams.call;
    const text = 'The call\'s sound is no longer being recorded, because sharing was stopped. Your microphone is still being recorded. To record the call again, choose Choose the call\'s sound again.';
    $('rec-call-state').textContent = text; show($('rec-call-state'), true); show($('rec-call-retry'), true);
    say(text);
  }

  async function retryCall() {
    if (!live || live.meta.mode !== 'call' || retryCall.busy) return;
    retryCall.busy = true;
    try {
      let display;
      try { display = await chooseCallSound(); } catch (e) { say('Nothing was chosen. The call\'s sound is still not being recorded.'); return; }
      if (!live || live.stopping) { stopTracks(display); return; }   // the recording stopped while the browser's dialog was open
      if (!display.getAudioTracks().length) { stopTracks(display); say('The call\'s sound was not shared. Turn on Also share system audio in the browser\'s dialog.'); return; }
      if (live.display) { const old = live.display; live.display = null; stopTracks(old); const r = live.recorders.call; if (r && r.state !== 'inactive') { try { r.stop(); } catch (e) {} } }
      attachCall(display);
      startStretch('call');
      if (live.paused) { try { live.recorders.call.pause(); } catch (e) {} }
      say('The call\'s sound is being recorded again.');
    } finally { retryCall.busy = false; }
  }

  /** Start a new stretch of one track: its own complete file, stored in pieces as it is recorded. */
  function startStretch(track) {
    const stream = live.streams[track];
    if (!stream) return;
    const stretch = live.counters[track] = (live.counters[track] === undefined ? 0 : live.counters[track] + 1);
    const rec = new MediaRecorder(stream, { mimeType: MIME, audioBitsPerSecond: 32000 });
    let n = 0;
    const meta = live.meta, session = live;
    rec.ondataavailable = (event) => {
      if (!event.data || !event.data.size) return;
      const piece = n++;
      session.writes = session.writes.then(() => Store.putChunk(meta.userId, meta.id, track, stretch, piece, event.data)).catch(e => { session.failed = session.failed || e; });
    };
    rec.start(15000);
    meta.stretches.push({ track: track, stretch: stretch, at: Math.round(live.recordedMs / 1000) });
    live.recorders[track] = rec;
    session.writes = session.writes.then(() => Store.saveMeta(meta)).catch(e => { session.failed = session.failed || e; });
  }

  function rotate() {
    live.stretchStartedMs = live.recordedMs;
    Object.keys(live.streams).forEach(track => {
      const old = live.recorders[track];
      // A track whose new stretch cannot start (its sound has gone) keeps the stretch it has.
      try { startStretch(track); } catch (e) { return; }
      if (live.paused) { try { live.recorders[track].pause(); } catch (e) {} }
      if (old && old.state !== 'inactive') { try { old.stop(); } catch (e) {} }
    });
  }

  function updateTime() {
    const seconds = Math.floor((live ? live.recordedMs : 0) / 1000);
    // Written only when the words change (once a minute), so a screen reader's view of the page is not rebuilt every second.
    const words = 'Time recorded: ' + Core.durationWords(seconds) + '.';
    if ($('rec-time').textContent !== words) $('rec-time').textContent = words;
  }

  function tick() {
    if (!live) return;
    const now = Date.now();
    if (!live.paused) live.recordedMs += now - live.last;
    live.last = now;
    const seconds = Math.floor(live.recordedMs / 1000);
    updateTime();
    live.meta.seconds = seconds;
    // The length so far is written down every minute, so a recording cut short (the browser closed) keeps it.
    if (seconds - (live.savedAt || 0) >= 60) {
      live.savedAt = seconds;
      const session = live;
      session.writes = session.writes.then(() => Store.saveMeta(session.meta)).catch(e => { session.failed = session.failed || e; });
    }
    if (live.failed) { stopRecording('The recording could not be saved in this browser; the disk may be full. It was stopped. What was saved before that is kept.'); return; }
    if (live.paused) return;
    if (live.recordedMs - live.stretchStartedMs >= Core.STRETCH_SECONDS * 1000) rotate();
    const left = cfg.maxSeconds - seconds;
    if (left <= 300 && !live.warned) { live.warned = true; say('The recording stops by itself at 6 hours: 5 minutes left. It is kept.'); }
    if (left <= 0) { stopRecording('The recording reached 6 hours and stopped by itself. It is kept.'); return; }
    // The call's sound: said once if nothing has come from it in the first minute.
    if (live.analyser && live.streams.call && !live.callHeard) {
      const data = new Float32Array(live.analyser.fftSize);
      live.analyser.getFloatTimeDomainData(data);
      if (Core.hasSound(data, data.length, 0.002)) live.callHeard = true;
      else if (!live.callWarned && live.recordedMs - live.callSince > 60000) {
        live.callWarned = true;
        const text = 'No sound has come from the call yet. If the call has started, its sound may not have been shared: choose Choose the call\'s sound again and turn on Also share system audio. Your microphone is being recorded.';
        $('rec-call-state').textContent = text; show($('rec-call-state'), true); show($('rec-call-retry'), true);
        say(text);
      }
    }
  }

  function pausePressed() {
    if (!live) return;
    live.paused = !live.paused;
    Object.values(live.recorders).forEach(r => { try { if (live.paused && r.state === 'recording') r.pause(); else if (!live.paused && r.state === 'paused') r.resume(); } catch (e) {} });
    live.last = Date.now();
    $('rec-pause').textContent = live.paused ? 'Resume' : 'Pause';
    $('rec-state').textContent = live.paused ? 'Recording paused.' : (live.meta.mode === 'call' ? 'Recording the call\'s sound and your microphone.' : 'Recording.');
    say(live.paused ? 'Recording paused. Choose Resume to go on.' : 'Recording again.');
  }

  function recorderStopped(rec) {
    return new Promise(resolve => {
      if (!rec || rec.state === 'inactive') return resolve();
      rec.addEventListener('stop', () => resolve(), { once: true });
      try { rec.stop(); } catch (e) { resolve(); }
    });
  }

  async function stopRecording(saidInstead) {
    if (!live || live.stopping) return;
    const session = live;
    session.stopping = true;
    clearInterval(session.timer);
    $('rec-state').textContent = 'Stopping and keeping the recording…';
    await Promise.all(Object.values(session.recorders).map(recorderStopped));
    // The last pieces arrive just after a recorder stops.
    await new Promise(r => setTimeout(r, 50));
    await session.writes;
    stopTracks(session.mic); stopTracks(session.display);
    if (session.ctx) { try { await session.ctx.close(); } catch (e) {} }
    if (session.wake) { try { await session.wake.release(); } catch (e) {} }
    session.meta.seconds = Core.keptSeconds(session.recordedMs / 1000, cfg.maxSeconds);
    session.meta.state = 'recorded';
    try { await Store.saveMeta(session.meta, session.secret); } catch (e) {}
    live = null;
    show($('rec-live'), false);
    const kept = 'Recording stopped. ' + Core.durationWords(session.meta.seconds) + ' kept in this browser for ' + cfg.keepDays + ' days.';
    await openText(session.meta, session.secret, saidInstead || kept, true);
    renderList();
  }

  /* ---------- turning the recording into text ---------- */
  async function openText(meta, secret, said, startNow) {
    current = { meta: meta, secret: secret };
    show($('rec-setup'), false);
    show($('rec-text'), true);
    $('rec-text-h').textContent = 'Turn the recording of ' + (secret.clientName || 'the client') + ' into text';
    showTextState(meta.state === 'text' ? 'ready' : 'waiting');
    focusOn($('rec-text-h'));
    if (said) say(said);
    if (startNow && meta.state !== 'text') await runText();
  }

  function showTextState(kind, detail) {
    const have = !!(current && current.secret.text);
    const state = $('rec-text-state');
    show($('rec-text-start'), kind === 'waiting' || kind === 'failed' || kind === 'stopped');
    show($('rec-text-stop'), kind === 'running');
    show($('rec-write'), (kind === 'ready' || kind === 'stopped' || kind === 'failed') && have);
    show($('rec-transcript-field'), have && kind !== 'running');
    if (have) $('rec-transcript').value = current.secret.text;
    $('rec-text-start').textContent = have ? 'Go on turning the recording into text' : 'Turn the recording into text';
    if (kind === 'waiting') state.textContent = 'The recording is kept in this browser. It has not been turned into text yet.';
    else if (kind === 'running') state.textContent = detail || 'Turning the recording into text on this computer…';
    else if (kind === 'ready') state.textContent = have ? 'The recording is now text. Check it if you wish, then choose Write the note.' : 'No speech was found in the recording, so there is no text to write a note from.';
    else if (kind === 'stopped') state.textContent = 'Stopped. The text made so far is kept' + (have ? '; you can write the note from it, or go on.' : '.');
    else if (kind === 'failed') state.textContent = detail || '';
  }

  async function runText() {
    if (!current || textRun) return;
    const run = textRun = { stop: false };
    run.done = new Promise(resolve => { run.finish = resolve; });
    const meta = current.meta, secret = current.secret;
    keepAlive(true);
    try {
      showTextState('running', 'Getting the speech software ready…');
      let saidFetching = false;
      await Speech.load((p) => {
        if (!saidFetching) { saidFetching = true; say('Getting the speech files for this browser. This happens once and is about 105 megabytes.'); }
        $('rec-text-state').textContent = 'Getting the speech files for this browser (once, about 105 MB): ' + Math.round(100 * p.loaded / p.total) + '% of ' + (p.file.split('/').pop() || 'a file') + '.';
      });
      say('Turning the recording into text on this computer. Keep this page open; you can use other tabs and programs meanwhile.');
      const result = await Speech.transcribe(meta, secret, (done, total) => {
        $('rec-text-state').textContent = Core.textProgress(done, total) + ' Keep this page open; you can use other tabs and programs meanwhile.';
      }, () => run.stop, () => !!run.gone);
      if (run.gone) return;   // the recording was deleted meanwhile, and that has been said
      if (result.complete) {
        showTextState('ready');
        const missing = Core.unreadableWords(result.unreadable || 0);
        if (missing) $('rec-text-state').textContent += ' ' + missing;
        say((secret.text ? 'The recording is now text. Choose Write the note.' : 'No speech was found in the recording.') + (missing ? ' ' + missing : ''));
      } else {
        showTextState('stopped');
        say('Stopped. The text made so far is kept.');
      }
      focusOn($('rec-text-h'));
    } catch (e) {
      if (run.gone) return;
      const stopped = run.stop || (e && e.message === 'stopped');
      const why = stopped ? '' : 'The recording could not be turned into text' + (e && e.message ? ' (' + e.message + ')' : '') + '. It is kept in this browser. Choose the button to try again.';
      showTextState(stopped ? 'stopped' : 'failed', why);
      say(stopped ? 'Stopped. The text made so far is kept.' : why);
    } finally {
      if (textRun === run) textRun = null;
      Speech.stop();
      if (!live) keepAlive(false);
      if (!run.gone) renderList();
      run.finish();
    }
  }

  /* ---------- writing the note ---------- */
  async function writeNote(event) {
    event.preventDefault();
    if (!current || writeNote.busy) return;
    const meta = current.meta, secret = current.secret;
    let text = String(secret.text || '').trim();
    if (text === '') { say('There is no text to write a note from.'); return; }
    writeNote.busy = true;
    const button = $('rec-write');
    button.setAttribute('aria-disabled', 'true');
    let sent = false;
    try {
      if (text.length > cfg.condenseOver) {
        const parts = Core.splitParts(text, cfg.partChars, cfg.maxParts);
        if (parts === null) { $('rec-text-state').textContent = cfg.tooLong; say(cfg.tooLong); return; }
        const condensed = [];
        for (let i = 0; i < parts.length; i++) {
          const line = 'Condensing the recording, part ' + (i + 1) + ' of ' + parts.length + '…';
          $('rec-text-state').textContent = line;
          if (i === 0) say('The recording is long, so its text is being condensed first, in ' + parts.length + ' parts.');
          const reply = await post('condense', { client_id: meta.clientId, part: i + 1, parts: parts.length, text: parts[i], mode: meta.mode });
          condensed.push(String(reply.text || '').trim());
        }
        text = condensed.filter(t => t !== '').join('\n\n');
        if (text.length > cfg.textLimit) text = text.slice(0, cfg.textLimit);
      }
      // The form is sent only while signed in, with the token of the sign-in there is now.
      const signed = await signedIn();
      if (signed !== true) throw new Error(signed === false ? SESSION_ENDED : NO_CONNECTION);
      const form = $('rec-note-form');
      const set = (name, value) => { const el = form.elements.namedItem(name); if (el) el.value = value; };
      form.action = 'client.php?id=' + meta.clientId + '&tab=notes#addnote-h';
      set('csrf', window.__csrf || (form.elements.namedItem('csrf') || {}).value || '');
      set('body', text);
      set('track_id', String(meta.trackId || 0));
      if (meta.sessionId > 0 && !form.elements.namedItem('session_id')) {
        const s = document.createElement('input'); s.type = 'hidden'; s.name = 'session_id'; form.appendChild(s);
      }
      set('session_id', String(meta.sessionId || 0));
      set('rec_at', meta.recordedAtServer); set('rec_seconds', String(meta.seconds)); set('rec_consent', meta.consentAt);
      set('rec_spoken', meta.spoken ? '1' : '0'); set('rec_mode', meta.mode); set('rec_source', secret.callSource || ''); set('rec_id', meta.id);
      $('rec-text-state').textContent = 'Drafting the note from the text. This can take up to a minute…';
      say('Drafting the note from the text. The note form opens when it is ready.');
      HTMLFormElement.prototype.submit.call(form);
      sent = true;   // the note form is on its way: a second press must not draft it twice
    } catch (e) {
      const why = 'The note was not started: ' + (e && e.message ? e.message : SERVER_TROUBLE);
      $('rec-text-state').textContent = why; say(why);
    } finally {
      if (!sent) { writeNote.busy = false; button.setAttribute('aria-disabled', 'false'); }
    }
  }

  /* ---------- the list of recordings kept in this browser ---------- */
  let player = null, listRun = 0;
  async function renderList() {
    const list = $('rec-items'), state = $('rec-list-state');
    if (!list) return;
    // Asked for again while it is being read: only the newest reading is put on the page, all at once.
    const mine = ++listRun;
    let rows = [];
    try { rows = await Store.list(cfg.userId); } catch (e) { if (mine === listRun) state.textContent = 'The recordings kept in this browser could not be read.'; return; }
    const shown = rows.filter(m => !(live && live.meta.id === m.id));
    const items = document.createDocumentFragment();
    for (const meta of shown) {
      let secret;
      try { secret = await Store.loadSecret(meta); } catch (e) { secret = {}; }
      if (mine !== listRun) return;
      const name = Core.itemName(secret.clientName, meta.recordedAt, meta.seconds || 0);
      const li = document.createElement('li');
      const h = document.createElement('h3');
      h.textContent = name + (meta.mode === 'call' ? ', a call' : '');
      const p = document.createElement('p');
      const goes = new Date(Core.expiresAtMs(meta.recordedAt, cfg.keepDays)).toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });
      p.textContent = (meta.noteSavedAt ? 'A note from this recording was saved. ' : meta.state === 'text' ? 'Turned into text; no note saved from it yet. ' : 'Not turned into text yet. ')
        + 'Deleted from this browser on ' + goes + '.';
      const row = document.createElement('p');
      row.className = 'btn-row';
      const button = (label, fn, cls) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn ' + (cls || 'btn-secondary'); b.textContent = label; b.setAttribute('aria-label', label + ', ' + name); b.addEventListener('click', fn); row.appendChild(b); row.appendChild(document.createTextNode(' ')); return b; };
      button('Play', () => play(meta, name));
      if (cfg.offered !== false) {
        const open = document.createElement('a');
        open.className = 'btn btn-secondary';
        open.href = 'record.php?client=' + meta.clientId + '&recording=' + encodeURIComponent(meta.id);
        open.textContent = meta.state === 'text' ? 'Write the note' : 'Turn into text';
        open.setAttribute('aria-label', open.textContent + ', ' + name);
        row.appendChild(open); row.appendChild(document.createTextNode(' '));
      }
      button('Delete', () => removeRecording(meta, name));
      li.appendChild(h); li.appendChild(p); li.appendChild(row);
      items.appendChild(li);
    }
    if (mine !== listRun) return;
    list.textContent = '';
    list.appendChild(items);
    state.textContent = shown.length ? 'Each recording is deleted from this browser ' + cfg.keepDays + ' days after it was made.' : 'No recordings are kept in this browser.';
  }

  async function removeRecording(meta, name) {
    if (!window.confirm('Delete the recording of ' + name + '? It is removed from this browser and cannot be recovered. A note already saved from it is not changed.')) return;
    if (player && player.meta.id === meta.id) closePlayer();
    if (current && current.meta.id === meta.id) {
      // Being turned into text: that stops now, and nothing more of it is written to the browser.
      // It is deleted only once that has ended, so a save already on its way cannot put it back.
      const running = textRun;
      if (running) { running.stop = true; running.gone = true; Speech.stop(); }
      current = null; show($('rec-text'), false);
      if (running) await running.done;
    }
    await Store.remove(meta.id);
    await renderList();
    focusOn($('rec-list-h'));
    say('The recording of ' + name + ' was deleted.');
  }

  async function play(meta, name) {
    closePlayer();
    const track = meta.mode === 'call' && (meta.stretches || []).some(s => s.track === 'mix') ? 'mix' : 'mic';
    const parts = (meta.stretches || []).filter(s => s.track === track).sort((a, b) => a.stretch - b.stretch);
    if (!parts.length) { say('There is no sound kept for this recording.'); return; }
    player = { meta: meta, name: name, track: track, parts: parts, i: 0, url: null };
    // The player opens named and with focus on its name at once; the sound follows when it has been read.
    show($('rec-player'), true);
    const loading = loadPart(0, false);
    focusOn($('rec-player-h'));
    await loading;
  }
  async function loadPart(i, autoplay) {
    if (!player || i < 0 || i >= player.parts.length) return;
    player.i = i;
    const audio = $('rec-audio');
    if (player.url) { URL.revokeObjectURL(player.url); player.url = null; }
    const mine = player;
    $('rec-player-h').textContent = 'Playing ' + player.name + (player.parts.length > 1 ? ', part ' + (i + 1) + ' of ' + player.parts.length : '');
    // Not the disabled attribute: the button in use would lose the keyboard's place at either end.
    $('rec-prev-part').setAttribute('aria-disabled', i === 0 ? 'true' : 'false'); $('rec-next-part').setAttribute('aria-disabled', i >= player.parts.length - 1 ? 'true' : 'false');
    show($('rec-prev-part'), player.parts.length > 1); show($('rec-next-part'), player.parts.length > 1);
    const blob = await Store.stretchBlob(mine.meta.userId, mine.meta.id, mine.track, mine.parts[i].stretch);
    if (player !== mine || mine.i !== i) return;   // closed, or moved to another part, while this one was being read
    if (!blob) { say('That part could not be read.'); return; }
    player.url = URL.createObjectURL(blob);
    audio.src = player.url;
    if (autoplay) { try { await audio.play(); } catch (e) {} }
  }
  function closePlayer() {
    if (!player) return;
    const audio = $('rec-audio');
    try { audio.pause(); } catch (e) {}
    audio.removeAttribute('src');
    if (player.url) URL.revokeObjectURL(player.url);
    player = null;
    show($('rec-player'), false);
  }

  /* ---------- start ---------- */
  async function init() {
    if (!canRecord()) {
      show($('rec-unsupported'), true); show($('rec-setup'), false);
      if (!Store.supported()) { $('rec-list-state').textContent = 'This browser cannot keep recordings.'; return; }
    }
    try {
      await Store.purge(Date.now(), cfg.keepDays);
      // A recording whose page was closed while it ran: what was stored is kept, as a recording cut short.
      for (const m of await Store.list(cfg.userId)) if (m.state === 'recording') {
        m.state = 'recorded';
        m.seconds = Core.keptSeconds(Math.max(m.seconds || 0, ...(m.stretches || []).map(s => s.at || 0)), cfg.maxSeconds);
        await Store.saveMeta(m);
      }
    } catch (e) {}
    const callRadio = document.querySelector('input[name="rec_mode"][value="call"]');
    if (callRadio && !canRecordCalls()) {
      callRadio.disabled = true;
      callRadio.parentElement.appendChild(document.createTextNode(' (this browser cannot record a call\'s sound)'));
    }
    document.querySelectorAll('input[name="rec_mode"]').forEach(r => r.addEventListener('change', () => {
      const m = mode();
      show($('rec-call-fields'), m === 'call');
      $('rec-start').textContent = Core.startLabel(m);
      $('rec-notice').textContent = m === 'call' || !cfg.spokenNotice
        ? 'Before you choose the button, say' + (m === 'call' ? ' to everyone on the call' : '') + ': “' + NOTICE + '”'
        : 'When you choose the button, this computer says: “' + NOTICE + '” Then the recording starts.';
      clearErrors();
    }));
    const on = (id, fn) => { const el = $(id); if (el) el.addEventListener('click', fn); };
    // Return in "Program the call is in" presses the button; it must never send the form and leave the page.
    const setup = $('rec-form');
    if (setup) setup.addEventListener('submit', (event) => { event.preventDefault(); startPressed(); });
    on('rec-start', startPressed);
    on('rec-pause', pausePressed);
    on('rec-stop', () => stopRecording());
    on('rec-call-retry', retryCall);
    on('rec-text-start', runText);
    // Stops at once, also while the speech software is still loading; the part in hand is done again next time.
    on('rec-text-stop', () => { if (textRun) { textRun.stop = true; $('rec-text-state').textContent = 'Stopping…'; Speech.stop(); } });
    on('rec-prev-part', () => player && loadPart(player.i - 1, true));
    on('rec-next-part', () => player && loadPart(player.i + 1, true));
    on('rec-close-player', () => { closePlayer(); focusOn($('rec-list-h')); });
    const audio = $('rec-audio');
    if (audio) audio.addEventListener('ended', () => { if (player && player.i < player.parts.length - 1) loadPart(player.i + 1, true); });
    const form = $('rec-note-form');
    if (form) form.addEventListener('submit', writeNote);
    window.addEventListener('beforeunload', (event) => { if (live || textRun) { event.preventDefault(); event.returnValue = ''; } });
    // Come back to with the browser's Back button after the note form: Write the note works again.
    window.addEventListener('pageshow', (event) => { if (event.persisted) { writeNote.busy = false; const b = $('rec-write'); if (b) b.setAttribute('aria-disabled', 'false'); } });
    // Opened from the list for one kept recording: straight to its text.
    const wanted = new URLSearchParams(window.location.search).get('recording');
    if (wanted && $('rec-text')) {
      const meta = await Store.loadMeta(wanted).catch(() => null);
      if (meta && meta.userId === cfg.userId && meta.clientId === cfg.clientId) await openText(meta, await Store.loadSecret(meta), null, false);
      else say('That recording is not kept in this browser.');
    }
    await renderList();
  }
  init();
  window.CMSRecorderPage = { say: say };
})();
