// Recording on the website (4.47.0): turning a kept recording into text on this computer.
// Each stretch of each track (five minutes of the microphone, or of the call's sound) is read
// from the browser's store, decoded to 16 kHz mono, and given to the speech worker
// (speech-worker.js). The text of each stretch is kept as it is made, so stopping, closing the
// page or a failure loses at most the stretch in hand, and the next try goes on from there.
(function (root) {
  'use strict';
  const Core = root.CMSRecorderCore, Store = root.CMSRecorderStore;
  let worker = null, jobSeq = 0;
  const waiting = new Map();
  let onFetching = null;

  function config() {
    const s = root.__recSpeech || {};
    const abs = (u) => new URL(u, root.location.href).href;
    return { lib: abs(s.lib), mjs: abs(s.mjs), wasm: abs(s.wasm), models: abs(s.models), model: s.modelId || 'onnx-community/whisper-base.en' };
  }

  function start() {
    if (worker) return worker;
    worker = new Worker((root.__recSpeech || {}).worker, { type: 'module' });
    worker.onmessage = (event) => {
      const m = event.data || {};
      if (m.type === 'fetching') { if (onFetching) onFetching(m); return; }
      // "ready", and an error that names no stretch, answer the load.
      const key = (m.type === 'ready' || m.job === null || m.job === undefined) ? 'load' : m.job;
      const w = waiting.get(key);
      if (!w) return;
      waiting.delete(key);
      if (m.type === 'error') w.reject(new Error(m.message || 'The speech software stopped.'));
      else w.resolve(m);
    };
    worker.onerror = (event) => {
      const err = new Error((event && event.message) || 'The speech software could not be started.');
      waiting.forEach(w => w.reject(err));
      waiting.clear();
      stop();
    };
    return worker;
  }

  /** Stop the worker and give its memory back. A stretch in hand is abandoned. */
  function stop() {
    if (worker) { try { worker.terminate(); } catch (e) {} }
    worker = null;
    waiting.forEach(w => w.reject(new Error('stopped')));
    waiting.clear();
  }

  function send(key, message, transfer) {
    return new Promise((resolve, reject) => {
      waiting.set(key, { key: key, resolve: resolve, reject: reject });
      start().postMessage(message, transfer || []);
    });
  }

  /** Load the speech software and model (from this website; about 105 MB the first time in a browser). */
  function load(fetching) {
    onFetching = fetching || null;
    return send('load', { type: 'load', cfg: config() });
  }

  /** A stored stretch as 16 kHz mono numbers. */
  async function decode(blob) {
    const Offline = root.OfflineAudioContext || root.webkitOfflineAudioContext;
    const ctx = new Offline(1, 1, 16000);
    const audio = await ctx.decodeAudioData(await blob.arrayBuffer());
    const channels = [];
    for (let c = 0; c < audio.numberOfChannels; c++) channels.push(audio.getChannelData(c));
    return Core.mixDown(channels);
  }

  async function recogniseStretch(pcm) {
    const job = ++jobSeq;
    // A copy is sent and handed over, so the page keeps nothing of it.
    const copy = new Float32Array(pcm);
    const reply = await send(job, { type: 'run', job: job, cfg: config(), pcm: copy }, [copy.buffer]);
    return reply.pieces || [];
  }

  /**
   * Turn one recording into text. meta: its row; secret: its encrypted part, already read.
   * progress(done, total) is called before each stretch; shouldStop() is asked between the steps
   * of a stretch; isGone() says the recording was deleted meanwhile, and then nothing more is saved.
   * Returns {text, complete, unreadable}. The stretches' text is saved in the row as it goes.
   * A stretch whose sound is missing or cannot be read is marked so and left out; the count comes
   * back, to be said. Missing is not silence: only a stretch its recorder marked empty has no sound.
   */
  async function transcribe(meta, secret, progress, shouldStop, isGone) {
    const halted = () => !!(shouldStop && shouldStop());
    const gone = () => !!(isGone && isGone());
    const GONE = { text: '', complete: false, unreadable: 0, gone: true };
    const tracks = meta.mode === 'call' ? ['mic', 'call'] : ['mic'];
    const jobs = [];
    // The list of stretches as it is kept now, not as this page read it when it opened.
    const kept = await Store.loadMeta(meta.id);
    if (!kept || gone()) return GONE;
    meta.stretches = kept.stretches || [];
    for (const track of tracks) for (const s of (meta.stretches || []).filter(x => x.track === track)) jobs.push(s);
    jobs.sort((a, b) => a.at - b.at || (a.track === b.track ? 0 : a.track === 'mic' ? -1 : 1));
    secret.parts = secret.parts || {};
    let done = 0;
    for (const s of jobs) {
      const partKey = s.track + ':' + s.stretch;
      if (!secret.parts[partKey]) {
        if (halted()) break;
        if (progress) progress(done, jobs.length);
        const blob = await Store.stretchBlob(meta.userId, meta.id, s.track, s.stretch);
        if (halted()) break;
        let pieces = [], unreadable = false;
        if (!blob || !blob.size) unreadable = !s.empty;
        else {
          let pcm = null;
          try { pcm = await decode(blob); } catch (e) { unreadable = true; }
          if (halted()) break;
          if (pcm && Core.hasSound(pcm, 16000)) pieces = Core.cleanPieces(await recogniseStretch(pcm));
        }
        if (gone()) return GONE;
        secret.parts[partKey] = { who: s.track, at: s.at, pieces: pieces };
        if (unreadable) secret.parts[partKey].unreadable = true;
        secret.text = Core.transcript(Object.values(secret.parts), meta.mode);
        await Store.patchMeta(meta, {}, secret);
      }
      done++;
    }
    if (gone()) return GONE;
    const complete = done === jobs.length;
    secret.text = Core.transcript(Object.values(secret.parts), meta.mode);
    meta.state = complete ? 'text' : meta.state;
    await Store.patchMeta(meta, { state: meta.state }, secret);
    return { text: secret.text, complete: complete, unreadable: Object.values(secret.parts).filter(p => p && p.unreadable).length };
  }

  root.CMSRecorderSpeech = { load, transcribe, stop, decode };
})(typeof self !== 'undefined' ? self : this);
