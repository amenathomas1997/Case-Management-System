// Recording on the website (4.47.0): the worker that turns sound into text, inside the browser.
// It loads the speech software and model from this website only (speech_file.php) and is given
// sound as numbers (16 kHz mono) by recorder-speech.js. Nothing it is given leaves this computer.
// A module worker, served by speech_file.php?f=worker so it carries the recorder's headers.
let recognise = null;
let loading = null;
let threads = 1;

async function load(cfg) {
  if (recognise) return;
  loading = loading || (async () => {
    const lib = await import(cfg.lib);
    const env = lib.env;
    // Only this website's own copies: never the public model host or a CDN.
    env.allowRemoteModels = false;
    env.allowLocalModels = true;
    // Given as a path on this site, not a full address: the software asks whether a model file is
    // there (the sound processor's settings among them) only when this does not start with http,
    // and without that answer it loads no sound processor and cannot hear anything.
    const models = new URL(cfg.models, self.location.href);
    if (models.origin !== self.location.origin) throw new Error('The speech files must come from this website.');
    env.localModelPath = models.pathname + models.search;
    // The runtime's loader is imported from its own address, not from a blob: address
    // (which this page's content policy does not allow).
    env.useWasmCache = false;
    env.backends.onnx.wasm.wasmPaths = { mjs: cfg.mjs, wasm: cfg.wasm };
    // Several processor cores only when the page is isolated (record.php asks for it); else one.
    threads = self.crossOriginIsolated ? Math.max(1, Math.min(4, (self.navigator && self.navigator.hardwareConcurrency || 2) - 1)) : 1;
    env.backends.onnx.wasm.numThreads = threads;
    let lastSaid = 0;
    const make = () => lib.pipeline('automatic-speech-recognition', cfg.model, {
      dtype: 'q8', device: 'wasm',
      progress_callback: (p) => {
        if (!p || p.status !== 'progress' || !p.total) return;
        const now = Date.now();
        if (now - lastSaid < 1000) return;
        lastSaid = now;
        self.postMessage({ type: 'fetching', file: String(p.file || ''), loaded: p.loaded || 0, total: p.total });
      },
    });
    try { recognise = await make(); }
    catch (e) {
      // If several cores could not be used on this computer, one still can.
      if (threads === 1) throw e;
      threads = 1;
      env.backends.onnx.wasm.numThreads = 1;
      recognise = await make();
    }
  })();
  try { await loading; } catch (e) { loading = null; throw e; }
}

self.onmessage = async (event) => {
  const m = event.data || {};
  try {
    if (m.type === 'load') {
      await load(m.cfg);
      self.postMessage({ type: 'ready', threads: threads, isolated: !!self.crossOriginIsolated });
    } else if (m.type === 'run') {
      await load(m.cfg);
      const out = await recognise(m.pcm, { chunk_length_s: 30, stride_length_s: 5, return_timestamps: true });
      const pieces = (out && out.chunks ? out.chunks : [{ timestamp: [0, null], text: out && out.text || '' }])
        .map(c => ({ t0: c.timestamp && c.timestamp[0] !== null ? c.timestamp[0] : 0, t1: c.timestamp ? c.timestamp[1] : null, text: String(c.text || '') }));
      self.postMessage({ type: 'done', job: m.job, pieces: pieces });
    }
  } catch (e) {
    self.postMessage({ type: 'error', job: m.job === undefined ? null : m.job, message: String(e && e.message ? e.message : e) });
  }
};
