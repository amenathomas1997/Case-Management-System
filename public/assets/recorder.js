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
  const toSay = [];
  let saying = false;
  function say(text) {
    if (!statusBox) return;
    toSay.push(text);
    sayNext();
  }
  // One after another: each stays long enough for a screen reader to take it before the next
  // replaces it. Emptied first, then filled a moment later, so the same sentence is read when it is said twice.
  function sayNext() {
    if (saying || !toSay.length) return;
    saying = true;
    statusBox.textContent = '';
    setTimeout(() => {
      statusBox.textContent = toSay.shift();
      setTimeout(() => { saying = false; sayNext(); }, 1500);
    }, 60);
  }
  function show(el, on) { if (el) el.hidden = !on; }
  function focusOn(el) { if (el) { try { el.focus(); } catch (e) {} } }
  /** Text that stays on the page until it no longer holds; empty takes it away. */
  function line(id, text) { const el = $(id); if (el) { el.textContent = text || ''; el.hidden = !text; } }
  /** Whether the keyboard is in this part of the page. */
  function focusIn(el) { return !!(el && document.activeElement && el.contains(document.activeElement)); }
  // The page's title says when something happened by itself, for someone in another tab or program.
  const pageTitle = document.title;
  function titleSays(text) { document.title = text ? text + ' — ' + pageTitle : pageTitle; }
  /** A short sound, when this person has sound cues on (earcons.js keeps that choice). */
  function cue(name) { try { if (window.Earcon) window.Earcon.play(name); } catch (e) {} }

  /* ---------- errors: one summary that takes focus, each tied to its field ---------- */
  function clearErrors() {
    const sum = $('rec-errors');
    if (sum) { sum.hidden = true; sum.textContent = ''; }
    [[$('rec-source'), $('rec-source-err')], [$('rec-mic'), $('rec-mic-err')]].forEach(([field, err]) => {
      if (field) field.removeAttribute('aria-invalid');
      if (err) { err.hidden = true; err.textContent = ''; }
    });
  }
  function showErrors(problems, heading) {
    const sum = $('rec-errors');
    if (!sum) return;
    sum.textContent = '';
    const title = document.createElement('p');
    title.className = 'legend-h';
    title.textContent = heading || 'Please fix the following:';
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
    const about = navigator.userAgentData || {};
    if (!Core.browserAllowed({ brands: about.brands || null, mobile: about.mobile, platform: about.platform, ua: navigator.userAgent })) return false;
    return !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder && MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(MIME)
      && Store.supported() && window.Worker && (window.OfflineAudioContext || window.webkitOfflineAudioContext) && window.isSecureContext !== false);
  }
  function canRecordCalls() { return !!(navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia && (window.AudioContext || window.webkitAudioContext)); }

  /* ---------- the recording in hand ---------- */
  let live = null;      // while recording
  let starting = null;  // from the press of the button until recording begins: {cancelled, cancel}
  let leaving = false;  // signing out was chosen: the browser's "leave this page?" is not asked as well
  let lasting = null;   // whether the browser agreed to keep this site's storage when the disk gets full
  let freeRoom = null, roomTold = false;   // bytes the browser says are free, and whether too few has been said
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

  /** Gives true when the notice was said to its end. start.cancel ends it at once. */
  function speakNotice(start) {
    return new Promise(resolve => {
      try {
        if (!window.speechSynthesis || !window.SpeechSynthesisUtterance) return resolve(false);
        const u = new SpeechSynthesisUtterance(NOTICE);
        speakNotice.held = u;   // held here, or the browser may drop it before it has been said
        let settled = false;
        // Not said to its end: what is left of it is dropped, so it is not heard in the recording.
        const end = (ok) => { if (settled) return; settled = true; if (!ok) { try { window.speechSynthesis.cancel(); } catch (e) {} } resolve(ok); };
        u.onend = () => end(true); u.onerror = () => end(false);
        start.cancel = () => end(false);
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

  // The microphone as it is, in the room and on a call. Echo cancellation and automatic gain are off
  // because a computer may do them by changing the sound of every program, a call and a screen reader
  // included. Noise suppression is off in the room as well: it takes speech from across a room for
  // noise and weakens it, and the speech model copes with a steady hum.
  const MICROPHONE = { echoCancellation: false, noiseSuppression: false, autoGainControl: false };

  /** The microphones this browser names, in the list. The list is not touched while the keyboard is in it. */
  async function fillMicrophones() {
    const list = $('rec-mic');
    if (!list || document.activeElement === list) return;
    let found = [];
    try { found = Core.microphones(await navigator.mediaDevices.enumerateDevices()); } catch (e) { return; }
    if (document.activeElement === list) return;
    const chosen = list.value, chosenName = (Array.from(list.options).find(o => o.value === chosen) || {}).textContent || '';
    // One that was chosen and then unplugged stays chosen, marked, so that recording never begins with another unnoticed.
    if (chosen && !found.some(m => m.id === chosen)) found.push({ id: chosen, label: chosenName.replace(/ \(not connected\)$/, '') + ' (not connected)' });
    while (list.options.length > 1) list.remove(1);
    found.forEach(m => { const o = document.createElement('option'); o.value = m.id; o.textContent = m.label; list.appendChild(o); });
    list.value = chosen;
  }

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
    line('rec-outcome', ''); titleSays('');
    const m = mode();
    const source = m === 'call' ? String(($('rec-source') || {}).value || '').trim() : '';
    const problems = Core.setupProblems(m, source);
    if (problems.length) { showErrors(problems); return; }
    // Said once, before anything is asked or recorded; pressing again goes on.
    const room = freeRoom === null ? Infinity : Core.roomSeconds(freeRoom, m);
    if (room < Core.ROOM_WARN_SECONDS && !roomTold) {
      roomTold = true;
      checkRoom();
      showErrors([{ message: 'This browser has room for ' + (room < 60 ? 'less than a minute' : 'about ' + Core.durationWords(room)) + ' of recording. Free some space on the disk, or delete recordings you no longer need below. To record anyway, choose the button again.' }], 'Little room for a recording');
      return;
    }
    startPressed.busy = true;
    const start = starting = { cancelled: false, cancel: null, session: null };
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
      const wanted = String(($('rec-mic') || {}).value || '');
      try { mic = await navigator.mediaDevices.getUserMedia({ audio: Object.assign({}, MICROPHONE, wanted ? { deviceId: { exact: wanted } } : {}) }); }
      catch (e) {
        stopTracks(display);
        if (wanted && e && (e.name === 'NotFoundError' || e.name === 'OverconstrainedError')) showErrors([{ field: 'rec-mic', message: 'Microphone: the one you chose is not connected, so nothing was recorded. Connect it, or choose another.' }]);
        else showErrors([{ message: microphoneWords(e) }]);
        return;
      }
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
      assistantMicrophone(false);
      if (cfg.spokenNotice && m === 'room' && !start.cancelled) {
        // Until the notice has been said there is nothing to pause, and Stop means: do not record.
        show($('rec-pause'), false); show($('rec-call-retry'), false);
        $('rec-stop').textContent = 'Stop, do not record';
        $('rec-live-h').textContent = 'Starting to record ' + cfg.clientName;
        $('rec-state').textContent = 'Saying that the session is being recorded…';
        ['rec-mic-name', 'rec-mic-state', 'rec-call-state', 'rec-notice-missed'].forEach(id => line(id, ''));
        show($('rec-time'), false);
        show($('rec-live'), true); focusOn($('rec-live-h')); show($('rec-setup'), false);
        spoken = await speakNotice(start);
      }
      try {
        if (start.cancelled || !await begin(start, m, source, mic, display, consent.confirmed_at, spoken)) {
          stopTracks(display); stopTracks(mic);
          assistantMicrophone(true);
          button.setAttribute('aria-disabled', 'false');
          if (start.deleted) return;   // signing out has its own words
          const inIt = focusIn($('rec-live'));
          const nothing = 'Stopped before recording began. Nothing was recorded.';
          show($('rec-setup'), true); line('rec-outcome', nothing);
          if (inIt) focusOn(button);
          show($('rec-live'), false);
          say(nothing);
        }
      } catch (e) {
        // The browser would not keep the recording (its storage is full, or closed to this site).
        live = null;
        dropSession(start.session);
        stopTracks(display); stopTracks(mic);
        keepAlive(false); assistantMicrophone(true);
        show($('rec-live'), false); show($('rec-setup'), true);
        showErrors([{ message: 'The recording could not start, because this browser could not keep it. Check that the browser is not in a private (incognito) window and that the disk is not full, then choose the button again.' }]);
      }
    } finally {
      starting = null;
      startPressed.busy = false;
      button.setAttribute('aria-disabled', 'false');
      fillMicrophones();
    }
  }

  /** Stop during the notice: the start is called off, and startPressed says so. */
  function cancelStart() {
    if (!starting || starting.cancelled) return;
    starting.cancelled = true;
    if (starting.cancel) starting.cancel();
  }

  /** The voice assistant must not open the microphone on this page while it records (voice.js). */
  function assistantMicrophone(allowed) {
    window.cmsRecording = !allowed;
    try { document.dispatchEvent(new Event('cms:recording')); } catch (e) {}
  }

  /** End a recording's parts and forget what it stored: nothing of it is kept. */
  function dropSession(session) {
    if (!session) return;
    session.stopping = true;
    clearInterval(session.timer);
    Object.values(session.recorders).forEach(r => { try { r.ondataavailable = null; if (r.state !== 'inactive') r.stop(); } catch (e) {} });
    stopTracks(session.mic); stopTracks(session.display);
    closeSound(session);
    Store.remove(session.meta.id).catch(() => {}).then(() => { if (session.release) session.release(); });
  }
  function closeSound(session) {
    [session.ctx, session.watchCtx].forEach(c => { if (c && c.state !== 'closed') { try { c.close().catch(() => {}); } catch (e) {} } });
    if (session.wake) { try { session.wake.release().catch(() => {}); } catch (e) {} }
  }

  /** The sound engine that only measures the microphone's level. It plays to nothing, so it opens no speaker or headset. */
  function quietContext() {
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return null;
    try { return new Ctx({ sinkId: { type: 'none' } }); } catch (e) { try { return new Ctx(); } catch (x) { return null; } }
  }

  /** Gives false when it was called off before anything was recorded. */
  async function begin(start, m, source, mic, display, confirmedAt, spoken) {
    const id = uuid();
    const meta = { id: id, userId: cfg.userId, clientId: cfg.clientId, trackId: cfg.trackId, sessionId: cfg.sessionId, recordedAt: Date.now(),
      recordedAtServer: confirmedAt, consentAt: confirmedAt, seconds: 0, mode: m, spoken: spoken, state: 'recording', stretches: [], noteSavedAt: null, aliveAt: Date.now(), endedWhy: null };
    const secret = { clientName: cfg.clientName, trackTitle: cfg.trackTitle, callSource: source, text: '', parts: {} };
    const session = start.session = { meta: meta, secret: secret, mic: mic, display: display, recorders: {}, counters: {}, streams: {}, writes: Promise.resolve(), failed: null,
      recordedMs: 0, last: Date.now(), paused: false, pausedAt: 0, stretchStartedMs: 0, warned: false, callHeard: false, callWarned: false, callWatch: null, callTold: false, callSound: null, callTime: -1, ctx: null, mixDest: null, callNode: null, analyser: null, wake: null,
      release: null, writtenAt: Date.now(), watchCtx: null, micAnalyser: null, micSound: null, micWatch: null, micMuted: false, watchTime: -1 };
    // Other tabs leave this recording alone while this one holds its lock.
    session.release = await Store.hold(Core.recordLock(id));
    Store.forgetKeys();
    if (!lasting) lasting = await Store.persist();
    await Store.saveMeta(meta, secret, true);
    if (m === 'call') {
      const Ctx = window.AudioContext || window.webkitAudioContext;
      session.ctx = new Ctx();
      try { if (session.ctx.state === 'suspended') await session.ctx.resume(); } catch (e) {}
    }
    // Called off while the browser was getting ready: nothing has been recorded yet, and nothing is.
    if (start.cancelled) { dropSession(session); return false; }
    live = session;
    session.last = Date.now();
    live.streams.mic = mic;
    // A headset that is unplugged or switched off: the recording stops and is kept, and the page says so.
    mic.getAudioTracks().forEach(t => t.addEventListener('ended', () => {
      if (live && live.mic === mic) stopRecording(MIC_STOPPED);
    }));
    if (m === 'call') {
      live.mixDest = live.ctx.createMediaStreamDestination();
      live.ctx.createMediaStreamSource(mic).connect(live.mixDest);
      live.streams.mix = live.mixDest.stream;
      attachCall(display);
    }
    Object.keys(live.streams).forEach(startStretch);
    watchMicrophone(mic);
    live.timer = setInterval(tick, 1000);
    keepAlive(true);
    const missed = cfg.spokenNotice && m === 'room' && !spoken;
    $('rec-live-h').textContent = 'Recording ' + cfg.clientName;
    $('rec-state').textContent = recordingWords();
    line('rec-notice-missed', missed ? Core.NOTICE_MISSED_WORDS : '');
    const name = String((mic.getAudioTracks()[0] || {}).label || '').replace(/^Default - /, '');
    line('rec-mic-name', name ? 'Microphone in use: ' + name + '.' : '');
    line('rec-mic-state', '');
    if (m !== 'call') { line('rec-call-state', ''); show($('rec-call-retry'), false); }
    $('rec-pause').textContent = 'Pause'; show($('rec-pause'), true);
    $('rec-stop').textContent = 'Stop and keep the recording';
    updateTime(); show($('rec-time'), true);
    // After the spoken notice the keyboard is already in this part; it stays where it is.
    const already = focusIn($('rec-live'));
    show($('rec-live'), true);
    if (!already) focusOn($('rec-live-h'));
    show($('rec-setup'), false);
    say((m === 'call' ? 'Recording the call and your microphone.' : 'Recording.') + (missed ? ' ' + Core.NOTICE_MISSED_WORDS : ''));
    try {
      if (navigator.wakeLock && navigator.wakeLock.request) navigator.wakeLock.request('screen').then(w => { if (session.stopping) w.release().catch(() => {}); else session.wake = w; }, () => {});
    } catch (e) {}
    return true;
  }
  function recordingWords() { return live.meta.mode === 'call' ? 'Recording the call\'s sound and your microphone.' : 'Recording.'; }
  const MIC_STOPPED = 'The microphone stopped, so the recording was stopped. What was recorded is kept in this browser.';

  /* ---------- the microphone watch: one that is muted, or the wrong one, is said (Core.micWatch) ---------- */
  function watchMicrophone(mic) {
    const session = live;
    mic.getAudioTracks().forEach(t => {
      t.addEventListener('mute', () => { if (live === session) microphoneMuted(true); });
      t.addEventListener('unmute', () => { if (live === session) microphoneMuted(false); });
    });
    try {
      const ctx = session.watchCtx = session.ctx || quietContext();
      if (!ctx) return;
      session.micAnalyser = ctx.createAnalyser();
      session.micAnalyser.fftSize = 32768;   // the longest there is: most of each second is looked at
      session.micSound = new Float32Array(session.micAnalyser.fftSize);
      ctx.createMediaStreamSource(mic).connect(session.micAnalyser);
    } catch (e) { session.micAnalyser = null; }
  }
  function microphoneMuted(muted) {
    if (live.micMuted === muted) return;
    live.micMuted = muted;
    live.micWatch = null;
    line('rec-mic-state', muted ? Core.MIC_MUTED_WORDS : '');
    if (muted) say(Core.MIC_MUTED_WORDS);
  }
  function checkMicrophone(ms) {
    const track = live.mic.getAudioTracks()[0];
    if (track) microphoneMuted(!!track.muted);
    const ctx = live.watchCtx;
    if (live.micMuted || !live.micAnalyser) return;
    // An engine that stands still hears nothing, whatever the microphone does: that is not silence.
    if (ctx.state !== 'running' || ctx.currentTime === live.watchTime) { if (ctx.state === 'suspended') ctx.resume().catch(() => {}); return; }
    live.watchTime = ctx.currentTime;
    live.micAnalyser.getFloatTimeDomainData(live.micSound);
    const r = Core.micWatch(live.micWatch, Core.peak(live.micSound), ms);
    live.micWatch = r.watch;
    if (r.warn) { line('rec-mic-state', Core.MIC_SILENT_WORDS); say(Core.MIC_SILENT_WORDS); }
    else if (r.heard) line('rec-mic-state', '');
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
    // 4.49.0: the longest there is, so most of each second is looked at (it was 2048: a twentieth of it).
    live.analyser.fftSize = 32768;
    live.callSound = new Float32Array(live.analyser.fftSize);
    live.callNode.connect(live.analyser);
    live.callSince = live.recordedMs; live.callHeard = false; live.callWarned = false;
    live.callWatch = null; live.callTold = false; live.callTime = -1;
    display.getTracks().forEach(t => t.addEventListener('ended', () => callEnded(display)));
    callLine('');
  }

  /** What is wrong with the call's sound, on the page with the button that chooses it again; '' takes both away. */
  function callLine(text) {
    $('rec-call-state').textContent = text; show($('rec-call-state'), !!text);
    if (!text && document.activeElement === $('rec-call-retry')) focusOn($('rec-pause'));   // the button goes away
    show($('rec-call-retry'), !!text);
  }

  function callEnded(display) {
    if (!live || live.display !== display) return;
    callLost('The call\'s sound is no longer being recorded, because sharing was stopped. Your microphone is still being recorded. To record the call again, choose Choose the call\'s sound again.');
  }

  /** The call's side has gone (sharing was stopped, or its recorder ended by itself): said once; the microphone goes on. */
  function callLost(text) {
    const display = live.display;
    live.display = null;
    stopTracks(display);
    const rec = live.recorders.call;
    delete live.recorders.call; delete live.streams.call;
    if (rec && rec.state !== 'inactive') { try { rec.stop(); } catch (e) {} }
    live.callWatch = null; live.callTold = false;
    callLine(text);
    say(text);
  }

  /**
   * 4.49.0: the call's sound is watched for the whole recording, as the Mac app does. None in the
   * first minute is said once (as before); sound that was heard and then stops for a minute of
   * recording is said once (Core.callWatch); and when sound comes after either, that is said once.
   */
  function checkCall(ms) {
    const ctx = live.ctx;
    // As for the microphone: an engine that stands still hears nothing, and that is not silence.
    if (!ctx || ctx.state !== 'running' || ctx.currentTime === live.callTime) return;
    live.callTime = ctx.currentTime;
    live.analyser.getFloatTimeDomainData(live.callSound);
    const heard = Core.hasSound(live.callSound, 2048, 0.002);
    const r = Core.callWatch(live.callWatch, heard, ms);
    live.callWatch = r.watch;
    if (heard) {
      live.callHeard = true;
      if (live.callTold) { live.callTold = false; callLine(''); say(Core.CALL_BACK_WORDS); }
      return;
    }
    if (r.warn) { live.callTold = true; callLine(Core.CALL_STOPPED_WORDS); say(Core.CALL_STOPPED_WORDS); return; }
    if (!live.callHeard && !live.callWarned && live.recordedMs - live.callSince > 60000) {
      live.callWarned = live.callTold = true;
      const text = 'No sound has come from the call yet. If the call has started, its sound may not have been shared: choose Choose the call\'s sound again and turn on Also share system audio. Your microphone is being recorded.';
      callLine(text);
      say(text);
    }
  }

  async function retryCall() {
    if (!live || live.meta.mode !== 'call' || retryCall.busy) return;
    retryCall.busy = true;
    try {
      let display;
      try { display = await chooseCallSound(); } catch (e) { say('Nothing was chosen. The call\'s sound is still not being recorded.'); return; }
      if (!live || live.stopping) { stopTracks(display); return; }   // the recording stopped while the browser's dialog was open
      if (!display.getAudioTracks().length) { stopTracks(display); say('The call\'s sound was not shared. Turn on Also share system audio in the browser\'s dialog.'); return; }
      if (live.display) { const old = live.display; live.display = null; stopTracks(old); const r = live.recorders.call; delete live.recorders.call; if (r && r.state !== 'inactive') { try { r.stop(); } catch (e) {} } }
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
    const entry = { track: track, stretch: stretch, at: Math.round(live.recordedMs / 1000) };
    // A stretch that ended before there was any sound to store is marked, so that a stretch with
    // nothing stored and no mark is known to be missing.
    rec.addEventListener('stop', () => { if (n === 0) entry.empty = true; });
    // 4.49.0: a recorder that ends by itself is noticed at once, not when the next stretch would start.
    rec.addEventListener('stop', () => recorderEnded(session, track, rec));
    rec.addEventListener('error', () => recorderEnded(session, track, rec));
    rec.ondataavailable = (event) => {
      if (!event.data || !event.data.size) return;
      const piece = n++;
      session.writes = session.writes.then(() => Store.putChunk(meta.userId, meta.id, track, stretch, piece, event.data)).catch(e => { session.failed = session.failed || e; });
    };
    rec.start(15000);
    meta.stretches.push(entry);
    live.recorders[track] = rec;
    session.writes = session.writes.then(() => Store.saveMeta(meta)).catch(e => { session.failed = session.failed || e; });
  }

  /**
   * 4.49.0: a recorder ended and nobody asked it to (the browser stopped it, or it failed). One
   * that was asked to (Stop, a new stretch, the call's sound chosen again) is no longer its track's
   * recorder by then, or the recording is stopping. The microphone's: the recording stops, is kept,
   * and the reason is said at once. The call's: its sound is no longer recorded, and that is said.
   */
  function recorderEnded(session, track, rec) {
    if (live !== session || session.stopping || session.recorders[track] !== rec) return;
    if (track === 'call') {
      const display = session.display;
      // Sharing that was stopped has its own words, whichever of the two is noticed first.
      const shared = !!display && display.getAudioTracks().some(t => t.readyState === 'live');
      if (display && !shared) callEnded(display); else callLost(Core.CALL_STOPPED_ITSELF_WORDS);
      return;
    }
    // A microphone that was unplugged has its own words too.
    const micLive = session.mic.getAudioTracks().some(t => t.readyState === 'live');
    stopRecording(micLive ? Core.STOPPED_ITSELF_WORDS : MIC_STOPPED);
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

  /** Add the time since the last look to the time recorded. True when the computer was asleep: that time is not added. */
  function countTime() {
    const now = Date.now(), t = Core.tickTime(now - live.last);
    live.last = now;
    if (!live.paused) live.recordedMs += t.counted;
    live.counted = live.paused ? 0 : t.counted;
    return t.slept;
  }

  function tick() {
    if (!live || live.stopping) return;
    const slept = countTime();
    const seconds = Math.floor(live.recordedMs / 1000);
    updateTime();
    live.meta.seconds = seconds;
    // The length so far is written down every minute, so a recording cut short (the browser closed)
    // keeps it, and so other tabs can tell it is still running.
    if (Date.now() - live.writtenAt >= 60000) {
      live.writtenAt = live.meta.aliveAt = Date.now();
      const session = live;
      session.writes = session.writes.then(() => Store.saveMeta(session.meta)).catch(e => { session.failed = session.failed || e; });
    }
    if (live.failed) { stopRecording('The recording could not be saved in this browser; the disk may be full. It was stopped. What was saved before that is kept.'); return; }
    // 4.49.0: a recorder found ended when no event said so.
    for (const track of Object.keys(live.recorders)) {
      const rec = live.recorders[track];
      if (rec && rec.state === 'inactive') recorderEnded(live, track, rec);
      if (!live || live.stopping) return;
    }
    // Someone who did not agree may be in the room when the computer wakes: it does not go on by itself.
    if (slept && !live.paused) { pauseAsleep(); return; }
    if (live.paused) { if (Date.now() - live.pausedAt >= Core.PAUSE_LIMIT_MS) stopRecording(Core.PAUSED_TOO_LONG_WORDS); return; }
    checkMicrophone(live.counted);
    if (live.recordedMs - live.stretchStartedMs >= Core.STRETCH_SECONDS * 1000) rotate();
    const left = cfg.maxSeconds - seconds;
    if (left <= 300 && !live.warned) { live.warned = true; say('The recording stops by itself at 6 hours: 5 minutes left. It is kept.'); }
    if (left <= 0) { stopRecording('The recording reached 6 hours and stopped by itself. It is kept.'); return; }
    // The call's sound: none in the first minute, or none for a minute after some was heard, is said once.
    if (live.analyser && live.streams.call) checkCall(live.counted);
  }

  function setPaused(paused, words) {
    live.paused = paused;
    live.pausedAt = paused ? Date.now() : 0;
    Object.values(live.recorders).forEach(r => { try { if (paused && r.state === 'recording') r.pause(); else if (!paused && r.state === 'paused') r.resume(); } catch (e) {} });
    if (!paused) [live.ctx, live.watchCtx].forEach(c => { if (c && c.state === 'suspended') c.resume().catch(() => {}); });   // as after sleep
    $('rec-pause').textContent = paused ? 'Resume' : 'Pause';
    $('rec-state').textContent = words;
  }
  function pauseAsleep() {
    setPaused(true, Core.SLEPT_WORDS);
    titleSays('Recording paused');
    cue('notify');
    say(Core.SLEPT_WORDS);
  }
  function pausePressed() {
    if (!live || live.stopping) return;
    const slept = countTime();
    if (slept && !live.paused) { pauseAsleep(); return; }   // pressed just after waking, before the clock's next tick
    const pause = !live.paused;
    setPaused(pause, pause ? 'Recording paused.' : recordingWords());
    titleSays('');
    say(pause ? 'Recording paused. Choose Resume to go on.' : 'Recording again.');
  }

  function recorderStopped(rec) {
    return new Promise(resolve => {
      if (!rec || rec.state === 'inactive') return resolve();
      rec.addEventListener('stop', () => resolve(), { once: true });
      try { rec.stop(); } catch (e) { resolve(); }
    });
  }

  /** why: the reason, when the recording stopped by itself; it stays on the page and on the recording's row. */
  async function stopRecording(why) {
    if (!live || live.stopping) return;
    const session = live;
    countTime();
    session.stopping = true;
    clearInterval(session.timer);
    $('rec-state').textContent = 'Stopping and keeping the recording…';
    await Promise.all(Object.values(session.recorders).map(recorderStopped));
    // The last pieces arrive just after a recorder stops.
    await new Promise(r => setTimeout(r, 50));
    await session.writes;
    if (live !== session) return;   // everything was deleted meanwhile, by signing out
    stopTracks(session.mic); stopTracks(session.display);
    closeSound(session);
    if (session.failed && session.failed.name === 'RecordingDeleted') { recordingsDeleted(); return; }
    session.meta.seconds = Core.keptSeconds(session.recordedMs / 1000, cfg.maxSeconds);
    session.meta.state = 'recorded';
    session.meta.endedWhy = why || null;
    try { await Store.saveMeta(session.meta, session.secret); } catch (e) {}
    if (session.release) session.release();
    if (live !== session) return;
    live = null;
    assistantMicrophone(true);
    titleSays(why ? 'Recording stopped' : '');
    if (why) cue('error');
    const kept = 'Recording stopped. ' + Core.durationWords(session.meta.seconds) + ' kept in this browser for ' + cfg.keepDays + ' days.'
      + (lasting === false ? ' The browser may delete it sooner if the disk gets full.' : '');
    // Someone working elsewhere on the page when it stops by itself is not moved.
    const follow = !why || focusIn($('rec-live'));
    const opened = openText(session.meta, session.secret, why || kept, true, follow);
    show($('rec-live'), false);
    checkRoom();
    await opened;
    renderList();
  }

  /** Signing out, here or in another tab, deletes every recording in this browser: stop, keep nothing, say so. */
  function recordingsDeleted() {
    const was = live || starting || textRun || current;
    if (starting) { starting.deleted = true; cancelStart(); }
    if (live) { const session = live; live = null; dropSession(session); }
    if (textRun) { textRun.stop = true; textRun.gone = true; Speech.stop(); }
    closePlayer();
    current = null;
    Store.forgetKeys();
    keepAlive(false); assistantMicrophone(true);
    if (leaving) return;
    if (was) {
      const words = 'Someone signed out in this browser, so every recording in it was deleted. Nothing is being recorded.';
      const sections = ['rec-live', 'rec-text', 'rec-setup'];
      if (sections.some(id => focusIn($(id)))) focusOn($('rec-list-h'));
      sections.forEach(id => show($(id), false));
      line('rec-outcome', words);
      titleSays('Recordings deleted');
      say(words);
    }
    renderList();
  }

  /** Free space, asked for before it is needed: the share dialog must open straight after the press. */
  async function checkRoom() { freeRoom = await Store.freeBytes(); }

  /* ---------- turning the recording into text ---------- */
  async function openText(meta, secret, said, startNow, follow) {
    current = { meta: meta, secret: secret };
    show($('rec-text'), true);
    $('rec-text-h').textContent = 'Turn the recording of ' + (secret.clientName || 'the client') + ' into text';
    line('rec-ended-why', meta.endedWhy);
    showTextState(meta.state === 'text' ? 'ready' : 'waiting');
    if (follow !== false) focusOn($('rec-text-h'));
    show($('rec-setup'), false);
    if (said) say(said);
    if (startNow && meta.state !== 'text') await runText();
  }

  function showTextState(kind, detail) {
    const have = !!(current && current.secret.text);
    const state = $('rec-text-state');
    const buttons = { 'rec-text-start': kind === 'waiting' || kind === 'failed' || kind === 'stopped', 'rec-text-stop': kind === 'running',
      'rec-write': (kind === 'ready' || kind === 'stopped' || kind === 'failed') && have };
    const at = document.activeElement;
    $('rec-text-start').textContent = have ? 'Go on turning the recording into text' : 'Turn the recording into text';
    Object.keys(buttons).filter(id => buttons[id]).forEach(id => show($(id), true));
    // The keyboard goes from a control that goes away to the one that takes its place; otherwise it stays where it is.
    const goes = (at && Object.prototype.hasOwnProperty.call(buttons, at.id) && !buttons[at.id]) || (at === $('rec-transcript') && kind === 'running');
    if (goes) focusOn($(Object.keys(buttons).find(id => buttons[id]) || 'rec-text-h'));
    Object.keys(buttons).filter(id => !buttons[id]).forEach(id => show($(id), false));
    show($('rec-transcript-field'), have && kind !== 'running');
    if (have) $('rec-transcript').value = current.secret.text;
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
    run.id = meta.id;
    let release = null;
    keepAlive(true);
    try {
      showTextState('running', 'Getting the speech software ready…');
      release = await Store.hold(Core.textLock(meta.id));
      if (run.gone) return;
      if (!release) {
        const other = 'This recording is being turned into text in another tab. Go to that tab, or try again here when it has finished.';
        showTextState('failed', other); say(other);
        return;
      }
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
      if (result.gone) { recordingsDeleted(); return; }
      if (result.complete) {
        showTextState('ready');
        const missing = Core.unreadableWords(result.unreadable || 0);
        if (missing) $('rec-text-state').textContent += ' ' + missing;
        say((secret.text ? 'The recording is now text. Choose Write the note.' : 'No speech was found in the recording.') + (missing ? ' ' + missing : ''));
      } else {
        showTextState('stopped');
        say('Stopped. The text made so far is kept.');
      }
    } catch (e) {
      if (run.gone) return;
      if (e && e.name === 'RecordingDeleted') { recordingsDeleted(); return; }
      const stopped = run.stop || (e && e.message === 'stopped');
      const why = stopped ? '' : 'The recording could not be turned into text' + (e && e.message ? ' (' + e.message + ')' : '') + '. It is kept in this browser. Choose the button to try again.';
      showTextState(stopped ? 'stopped' : 'failed', why);
      say(stopped ? 'Stopped. The text made so far is kept.' : why);
    } finally {
      if (textRun === run) textRun = null;
      Speech.stop();
      if (release) release();
      if (!live) keepAlive(false);
      if (!run.gone) renderList();
      run.finish();
    }
  }

  /* ---------- writing the note ---------- */
  /** A short mark of a text, so condensed parts are used again only for the same text. */
  async function textMark(text) {
    const sum = new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text)));
    return Array.from(sum, x => x.toString(16).padStart(2, '0')).join('');
  }

  async function writeNote(event) {
    event.preventDefault();
    if (!current || writeNote.busy) return;
    const meta = current.meta, secret = current.secret;
    let text = String(secret.text || '').trim();
    if (text === '') { say('There is no text to write a note from.'); return; }
    writeNote.busy = true;
    const button = $('rec-write');
    button.setAttribute('aria-disabled', 'true');
    let sent = false, shortened = false;
    try {
      if (text.length > cfg.condenseOver) {
        const parts = Core.splitParts(text, cfg.partChars, cfg.maxParts);
        if (parts === null) { $('rec-text-state').textContent = cfg.tooLong; say(cfg.tooLong); return; }
        // Parts condensed before a failure are kept with the recording, each with whether it was
        // shortened, so trying again does not ask the AI for them again.
        const mark = await textMark(text);
        if (!secret.condensed || secret.condensed.of !== mark || secret.condensed.total !== parts.length) secret.condensed = { of: mark, total: parts.length, parts: [] };
        const condensed = secret.condensed.parts;
        for (let i = condensed.length; i < parts.length; i++) {
          const line = 'Condensing the recording, part ' + (i + 1) + ' of ' + parts.length + '…';
          $('rec-text-state').textContent = line;
          if (i === 0) say('The recording is long, so its text is being condensed first, in ' + parts.length + ' parts.');
          const reply = await post('condense', { client_id: meta.clientId, part: i + 1, parts: parts.length, text: parts[i], mode: meta.mode });
          condensed.push({ text: String(reply.text || '').trim(), shortened: reply.shortened === true });
          await Store.patchMeta(meta, {}, secret).catch(() => {});
        }
        shortened = condensed.some(c => c.shortened);
        text = condensed.map(c => c.text).filter(t => t !== '').join('\n\n');
        if (text.length > cfg.textLimit) { text = text.slice(0, cfg.textLimit); shortened = true; }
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
      set('rec_shortened', shortened ? '1' : '0');   // the note form says so, once, with the drafted note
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
    const held = await Store.heldLocks();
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
      const button = (label, fn, cls) => { const b = document.createElement('button'); b.type = 'button'; b.id = 'rec-' + label.toLowerCase() + '-' + meta.id; b.className = 'btn ' + (cls || 'btn-secondary'); b.textContent = label; b.setAttribute('aria-label', label + ', ' + name); b.addEventListener('click', fn); row.appendChild(b); row.appendChild(document.createTextNode(' ')); return b; };
      li.appendChild(h); li.appendChild(p);
      if (meta.endedWhy) { const why = document.createElement('p'); why.textContent = meta.endedWhy; li.appendChild(why); }
      // Another tab is working on this one: it is shown, and left alone.
      const elsewhere = otherTab(meta, held);
      if (elsewhere) { p.textContent = elsewhere + ' This list is up to date again when this page is loaded again.'; items.appendChild(li); continue; }
      button('Play', () => play(meta, name));
      if (cfg.offered !== false) {
        const open = document.createElement('a');
        open.className = 'btn btn-secondary'; open.id = 'rec-open-' + meta.id;
        open.href = 'record.php?client=' + meta.clientId + '&recording=' + encodeURIComponent(meta.id);
        open.textContent = meta.state === 'text' ? 'Write the note' : 'Turn into text';
        open.setAttribute('aria-label', open.textContent + ', ' + name);
        row.appendChild(open); row.appendChild(document.createTextNode(' '));
      }
      button('Delete', () => removeRecording(meta, name));
      li.appendChild(row);
      items.appendChild(li);
    }
    const at = focusIn(list) ? document.activeElement.id : '';
    if (mine !== listRun) return;
    list.textContent = '';
    list.appendChild(items);
    if (at) focusOn(document.getElementById(at) || $('rec-list-h'));   // the same button, in the list as it is now
    state.textContent = shown.length ? 'Each recording is deleted from this browser ' + cfg.keepDays + ' days after it was made.' : 'No recordings are kept in this browser.';
  }

  /** What another tab is doing with this recording now, in words, or '' when none is. */
  function otherTab(meta, held) {
    if (live && live.meta.id === meta.id) return '';
    if (Core.isRunning(meta, held, Date.now())) return 'Being recorded in another tab now.';
    if (held && held.includes(Core.textLock(meta.id)) && !(textRun && textRun.id === meta.id)) return 'Being turned into text in another tab now.';
    return '';
  }

  async function removeRecording(meta, name) {
    const busy = otherTab(meta, await Store.heldLocks());
    if (busy) { say(busy + ' It was not deleted.'); return; }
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
    checkRoom();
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

  /** A recording whose page was closed while it ran: what was stored is kept, as a recording cut short. Never one another tab is making. */
  async function closeCutShort() {
    const held = await Store.heldLocks();
    for (const m of await Store.list(cfg.userId)) {
      if (m.state !== 'recording' || Core.isRunning(m, held, Date.now())) continue;
      const release = await Store.hold(Core.recordLock(m.id));
      if (!release) continue;
      try {
        // As it is now: the other tab may have finished it in the meantime.
        const now = await Store.loadMeta(m.id);
        if (now && now.state === 'recording') await Store.patchMeta(now, { state: 'recorded', endedWhy: 'The page was closed, or the computer stopped, while this was being recorded. It may end early.',
          seconds: Core.keptSeconds(Math.max(now.seconds || 0, ...(now.stretches || []).map(s => s.at || 0)), cfg.maxSeconds) });
      } finally { release(); }
    }
  }

  /* ---------- start ---------- */
  async function init() {
    if (!canRecord()) {
      show($('rec-unsupported'), true); show($('rec-setup'), false);
      if (!Store.supported()) { $('rec-list-state').textContent = 'This browser cannot keep recordings.'; return; }
    }
    try {
      await Store.purge(Date.now(), cfg.keepDays);
      await closeCutShort();
    } catch (e) {}
    if ($('rec-setup') && !$('rec-setup').hidden) {
      checkRoom();
      fillMicrophones();
      if (navigator.mediaDevices.addEventListener) navigator.mediaDevices.addEventListener('devicechange', fillMicrophones);
      $('rec-mic').addEventListener('blur', fillMicrophones);
      Store.persist().then(yes => { lasting = yes; show($('rec-storage'), !yes); });
    }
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
      roomTold = false;
    }));
    const on = (id, fn) => { const el = $(id); if (el) el.addEventListener('click', fn); };
    // Return in "Program the call is in" presses the button; it must never send the form and leave the page.
    const setup = $('rec-form');
    if (setup) setup.addEventListener('submit', (event) => { event.preventDefault(); startPressed(); });
    on('rec-start', startPressed);
    on('rec-pause', pausePressed);
    on('rec-stop', () => { if (live) stopRecording(); else cancelStart(); });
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
    window.addEventListener('beforeunload', (event) => { if (!leaving && (live || starting || textRun)) { event.preventDefault(); event.returnValue = ''; } });
    // Come back to with the browser's Back button after the note form: Write the note works again.
    window.addEventListener('pageshow', (event) => { if (event.persisted) { writeNote.busy = false; const b = $('rec-write'); if (b) b.setAttribute('aria-disabled', 'false'); } });
    // Signing out deletes every recording in this browser (recording-signout.js): said to this page, and to other tabs.
    document.addEventListener('cms:signing-out', () => { leaving = true; recordingsDeleted(); });
    if (window.BroadcastChannel) new BroadcastChannel('cms-recordings').onmessage = (event) => { if (event.data === 'signing-out' && !leaving) recordingsDeleted(); };
    // Opened from the list for one kept recording: straight to its text.
    const wanted = new URLSearchParams(window.location.search).get('recording');
    if (wanted && $('rec-text')) {
      const meta = await Store.loadMeta(wanted).catch(() => null);
      const busy = meta ? otherTab(meta, await Store.heldLocks()) : '';
      if (busy) { line('rec-outcome', busy); say(busy); }
      else if (meta && meta.userId === cfg.userId && meta.clientId === cfg.clientId) await openText(meta, await Store.loadSecret(meta), null, false);
      else say('That recording is not kept in this browser.');
    }
    await renderList();
  }
  init();
  window.CMSRecorderPage = { say: say };
})();
