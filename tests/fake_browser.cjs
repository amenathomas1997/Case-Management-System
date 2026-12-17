// For the Node tests of the recorder's scripts (recorder_page.test.cjs): a small stand-in for a
// browser, so the real scripts run with no browser, no microphone and no sound. It has the page's
// elements (built from the real markup), the keyboard's place (an element that is hidden loses it,
// as in a browser), a clock the test moves, and IndexedDB, locks and tab-to-tab messages that
// several "tabs" share. It is no browser: how a screen reader reads the page, and what a real
// microphone does, are not shown by it.
const { webcrypto } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const assets = path.join(__dirname, '..', 'public', 'assets');
const realTimeout = setTimeout;
const breath = () => new Promise(r => setImmediate(r));

/* ---------- the page ---------- */
const VOID = new Set(['input', 'br', 'img', 'meta', 'link', 'hr']);
const decode = (s) => s.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
class Target {
  constructor() { this.handlers = {}; }
  addEventListener(n, f, o) { (this.handlers[n] ??= []).push({ f, once: !!(o && o.once) }); }
  removeEventListener(n, f) { this.handlers[n] = (this.handlers[n] || []).filter(h => h.f !== f); }
  dispatchEvent(e) {
    if (!e.target) { try { e.target = this; } catch (x) {} }
    for (const h of [...(this.handlers[e.type] || [])]) { if (h.once) this.removeEventListener(e.type, h.f); h.f(e); }
    if (typeof this['on' + e.type] === 'function') this['on' + e.type](e);
    return !e.defaultPrevented;
  }
}
class Event_ { constructor(type, more) { this.type = type; this.defaultPrevented = false; Object.assign(this, more || {}); } preventDefault() { this.defaultPrevented = true; } stopPropagation() {} }
class El extends Target {
  constructor(doc, tag) { super(); this.doc = doc; this.tag = tag; this.attrs = {}; this.kids = []; this.parentNode = null; this.style = {}; this.own = ''; this._value = undefined; this.checked = false; }
  get id() { return this.attrs.id || ''; } set id(v) { this.attrs.id = v; }
  get name() { return this.attrs.name || ''; } set name(v) { this.attrs.name = v; }
  get type() { return this.attrs.type || ''; } set type(v) { this.attrs.type = v; }
  get className() { return this.attrs.class || ''; } set className(v) { this.attrs.class = v; }
  get href() { return this.attrs.href || ''; } set href(v) { this.attrs.href = v; }
  get action() { return this.attrs.action || ''; } set action(v) { this.attrs.action = v; }
  get hidden() { return 'hidden' in this.attrs; }
  set hidden(v) { if (v) { this.attrs.hidden = ''; this.doc.fix(); } else delete this.attrs.hidden; }
  get parentElement() { return this.parentNode; }
  get dataset() { const d = {}; for (const k in this.attrs) if (k.startsWith('data-')) d[k.slice(5).replace(/-(.)/g, (_, c) => c.toUpperCase())] = this.attrs[k]; return d; }
  setAttribute(k, v) { this.attrs[k] = String(v); } getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; } removeAttribute(k) { delete this.attrs[k]; }
  get options() { return this.all().filter(e => e.tag === 'option'); }
  remove(i) { if (typeof i === 'number') { const o = this.options[i]; this.kids.splice(this.kids.indexOf(o), 1); } }
  get value() {
    if (this.tag === 'select') return this.options.some(o => o.value === (this._value || '')) ? (this._value || '') : '';
    if (this._value !== undefined) return this._value;
    return this.attrs.value || '';
  }
  set value(v) { this._value = String(v); }
  get textContent() { return this.tag === '#text' ? this.own : this.kids.map(k => k.textContent).join(''); }
  set textContent(v) {
    if (this.tag === '#text') { this.own = String(v); return; }
    this.kids.forEach(k => { k.parentNode = null; }); this.kids = [];
    if (String(v) !== '') this.appendChild(this.doc.createTextNode(v));
    this.doc.fix();
    if (this.id === 'rec-status' && String(v) !== '') this.doc.said.push(String(v));
  }
  appendChild(k) {
    if (k.tag === '#fragment') { [...k.kids].forEach(x => this.appendChild(x)); k.kids = []; return k; }
    if (k.parentNode) k.parentNode.kids.splice(k.parentNode.kids.indexOf(k), 1);
    this.kids.push(k); k.parentNode = this; return k;
  }
  removeChild(k) { this.kids.splice(this.kids.indexOf(k), 1); k.parentNode = null; this.doc.fix(); return k; }
  all() { return this.kids.flatMap(k => [k, ...k.all()]); }
  contains(e) { for (let x = e; x; x = x.parentNode) if (x === this) return true; return false; }
  get seen() { let x = this; for (; x; x = x.parentNode) { if (x.hidden) return false; if (x === this.doc.body) return true; } return false; }
  focus() { if (this.seen && this.doc.activeElement !== this) { this.doc.activeElement = this; this.doc.focuses.push(this.id); this.doc.dispatchEvent(new Event_('focusin', { target: this })); } }
  click() { if (!this.seen) throw new Error('#' + this.id + ' is not on the page, so nobody can press it'); this.focus(); this.dispatchEvent(new Event_('click')); }
  matches(sel) {
    const m = /^([a-z]*)((?:\[[^\]]+\])*)(:checked)?$/.exec(sel);
    if (!m) throw new Error('selector ' + sel);
    if (m[1] && m[1] !== this.tag) return false;
    for (const a of m[2].matchAll(/\[([a-z_-]+)="([^"]*)"\]/g)) if (this.attrs[a[1]] !== a[2]) return false;
    return !m[3] || this.checked;
  }
  querySelector(s) { return this.all().find(e => e.tag !== '#text' && e.matches(s)) || null; }
  querySelectorAll(s) { return this.all().filter(e => e.tag !== '#text' && e.matches(s)); }
  get elements() { return { namedItem: (n) => this.all().find(e => e.attrs && e.attrs.name === n) || null }; }
  pause() {} play() { return Promise.resolve(); }
}
class Doc extends Target {
  constructor() { super(); this.title = 'Record a session'; this.body = new El(this, 'body'); this.activeElement = this.body; this.focuses = []; this.said = []; }
  createElement(t) { return new El(this, t); }
  createTextNode(t) { const n = new El(this, '#text'); n.own = String(t); return n; }
  createDocumentFragment() { return new El(this, '#fragment'); }
  getElementById(id) { return this.body.all().find(e => e.id === id) || null; }
  querySelector(s) { return this.body.querySelector(s); } querySelectorAll(s) { return this.body.querySelectorAll(s); }
  /** A browser takes the keyboard's place away from an element that is hidden or gone. */
  fix() { if (this.activeElement !== this.body && !this.activeElement.seen) this.activeElement = this.body; }
  build(html) {
    let at = this.body;
    for (const m of html.matchAll(/<(\/?)([a-z0-9]+)((?:\s+[a-z_-]+(?:="[^"]*")?)*)\s*>|([^<]+)/g)) {
      if (m[4] !== undefined) { at.appendChild(this.createTextNode(decode(m[4]))); continue; }
      if (m[1]) { at = at.parentNode; continue; }
      const e = this.createElement(m[2]);
      for (const a of (m[3] || '').matchAll(/([a-z_-]+)(?:="([^"]*)")?/g)) e.attrs[a[1]] = decode(a[2] || '');
      if ('checked' in e.attrs) e.checked = true;
      at.appendChild(e);
      if (!VOID.has(m[2])) at = e;
    }
  }
}

/* ---------- IndexedDB, as much of it as the scripts use ---------- */
const copy = (v) => Array.isArray(v) ? v.map(copy) : v && Object.getPrototypeOf(v) === Object.prototype ? Object.fromEntries(Object.entries(v).map(([k, x]) => [k, copy(x)])) : v;
function compare(a, b) {
  if (Array.isArray(a)) { for (let i = 0; i < Math.min(a.length, b.length); i++) { const c = compare(a[i], b[i]); if (c) return c; } return a.length - b.length; }
  return a < b ? -1 : a > b ? 1 : 0;
}
const IDBKeyRange = { bound: (lo, hi) => ({ has: (k) => compare(k, lo) >= 0 && compare(k, hi) <= 0 }) };
function makeIndexedDB() {
  const dbs = new Map();
  let chain = Promise.resolve();   // one transaction at a time, in order
  const fdb = { hang: false, dbs, databases: () => fdb.hang ? new Promise(() => {}) : Promise.resolve([...dbs.keys()].map(name => ({ name }))) };
  function transaction(data, names) {
    const list = Array.isArray(names) ? names : [names];
    const queue = [], tx = { abort() { tx.aborted = true; } };
    const ask = (work, req = {}) => { queue.push({ req, work }); return req; };
    tx.objectStore = (name) => {
      if (!list.includes(name)) throw new Error('NotFoundError: ' + name);
      const rows = data[name].rows, keyOf = (v) => [].concat(data[name].keyPath).map(k => v[k]);
      const want = (k) => k && k.has ? (x) => k.has(x) : (x) => compare(x, [].concat(k)) === 0;
      return { get: (k) => ask(() => { const r = rows.find(r => want(k)(r.key)); return r ? copy(r.value) : undefined; }),
        getAll: (k) => ask(() => rows.filter(r => !k || want(k)(r.key)).map(r => copy(r.value))),
        put: (v) => ask(() => { if (fdb.full) throw new Error('QuotaExceededError'); const key = keyOf(v), i = rows.findIndex(r => compare(r.key, key) === 0), row = { key, value: copy(v) }; if (i >= 0) rows[i] = row; else rows.push(row); rows.sort((a, b) => compare(a.key, b.key)); }),
        delete: (k) => ask(() => { for (let i = rows.length - 1; i >= 0; i--) if (want(k)(rows[i].key)) rows.splice(i, 1); }),
        clear: () => ask(() => { rows.length = 0; }),
        openCursor: () => { const req = {}; let after = null;
          const step = () => ask(() => { const r = rows.find(r => after === null || compare(r.key, after) > 0); if (!r) return null; after = r.key;
            return { value: copy(r.value), continue: step, delete: () => ask(() => { rows.splice(rows.findIndex(x => compare(x.key, r.key) === 0), 1); }), update: (v) => ask(() => { rows.find(x => compare(x.key, r.key) === 0).value = copy(v); }) }; }, req);
          return step(); } };
    };
    chain = chain.then(async () => {
      await breath();
      while (queue.length && !tx.aborted) {
        const { req, work } = queue.shift();
        try { req.result = work(); } catch (e) { tx.error = e; req.error = e; if (req.onerror) req.onerror(); if (tx.onabort) tx.onabort(); return; }
        if (req.onsuccess) req.onsuccess({ target: req });
        await breath();
      }
      if (tx.oncomplete) tx.oncomplete();
    });
    return tx;
  }
  fdb.open = (name) => {
    const req = {};
    if (fdb.hang) return req;
    setImmediate(async () => {
      const fresh = !dbs.has(name);
      const data = dbs.get(name) || {};
      const db = { close() {}, objectStoreNames: { contains: (n) => n in data }, createObjectStore: (n, o) => { data[n] = { keyPath: o.keyPath, rows: [] }; }, transaction: (n) => transaction(data, n) };
      req.result = db;
      if (fresh) {
        let aborted = false;
        req.transaction = { abort() { aborted = true; } };
        if (req.onupgradeneeded) req.onupgradeneeded();
        if (aborted) { req.error = new Error('AbortError'); if (req.onerror) req.onerror(); return; }
        dbs.set(name, data);
      }
      if (req.onsuccess) req.onsuccess();
    });
    return req;
  };
  fdb.deleteDatabase = (name) => { dbs.delete(name); };
  return fdb;
}

/* ---------- a browser with tabs ---------- */
function makeBrowser(options = {}) {
  const b = { now: Date.UTC(2026, 11, 15, 15, 0, 0), timers: [], seq: 0, idb: options.noStore ? undefined : makeIndexedDB(), held: new Map(), channels: [], tabs: [] };
  b.rows = (store) => (b.idb && b.idb.dbs.get('cms-recordings') ? b.idb.dbs.get('cms-recordings')[store].rows.map(r => r.value) : []);
  /** Let everything that is ready happen, the encrypting in other threads too. */
  b.settle = async () => { for (let i = 0; i < 12; i++) { await breath(); await new Promise(r => realTimeout(r, 1)); await breath(); } };
  /** Move the clock on, ringing each timer at its time. */
  b.pass = async (ms) => {
    await b.settle();   // what was just done arms its timers before the clock moves
    const end = b.now + ms;
    for (;;) {
      const next = b.timers.filter(t => t.at <= end).sort((x, y) => x.at - y.at || x.id - y.id)[0];
      if (!next) break;
      b.now = Math.max(b.now, next.at);
      if (next.every) next.at = b.now + next.every; else b.timers.splice(b.timers.indexOf(next), 1);
      next.f();
      // Encrypting takes real time, which the test's clock does not see: over a short time it is waited for.
      if (ms <= 10000) await b.settle(); else { await breath(); await breath(); }
    }
    b.now = end;
    await b.settle();
  };
  /** The computer sleeps: the time passes and no timer rings until it wakes. */
  b.sleep = (ms) => { b.now += ms; };
  b.tab = (html, files, more = {}) => {
    const t = { level: 0.1, forms: [], posts: [], cues: [], spoken: [], recorders: [], micAsked: [], devices: [{ kind: 'audioinput', deviceId: 'default', label: 'Default - Synthetic microphone' }, { kind: 'audioinput', deviceId: 'mic-1', label: 'Synthetic microphone' }, { kind: 'audioinput', deviceId: 'mic-2', label: 'Synthetic USB headset' }], pieces: () => [{ t0: 0, t1: 2, text: 'Synthetic words.' }] };
    b.tabs.push(t);
    const doc = t.doc = new Doc();
    doc.build(html);
    const win = new Target();
    t.$ = (id) => doc.getElementById(id);
    t.text = (id) => { const e = t.$(id); return e && e.seen ? e.textContent : null; };
    const arm = (f, ms, every) => { const id = ++b.seq; b.timers.push({ id, f, at: b.now + (ms || 0), every: every ? Math.max(1, ms) : 0 }); return id; };
    const stop = (id) => { b.timers = b.timers.filter(x => x.id !== id); };
    class Date_ extends Date { constructor(...a) { if (a.length) super(...a); else super(b.now); } static now() { return b.now; } }
    class Track extends Target { constructor(label) { super(); this.label = label; this.muted = false; this.readyState = 'live'; } stop() { this.readyState = 'ended'; } }
    class MediaStream { constructor(tracks) { this.tracks = tracks; } getTracks() { return this.tracks; } getAudioTracks() { return this.tracks; } }
    class MediaRecorder extends Target {
      constructor(stream) { super(); this.stream = stream; this.state = 'inactive'; t.recorders.push(this); }
      static isTypeSupported() { return true; }
      start() { this.state = 'recording'; } pause() { this.state = 'paused'; } resume() { this.state = 'recording'; }
      piece(size = 40) { this.dispatchEvent(new Event_('dataavailable', { data: new Blob([new Uint8Array(size)], { type: 'audio/webm' }) })); }
      stop() { if (this.state === 'inactive') return; this.state = 'inactive'; setImmediate(() => { this.piece(t.noData ? 0 : 40); this.dispatchEvent(new Event_('stop')); }); }
    }
    const node = () => ({ connect() {}, disconnect() {} });
    class AudioContext {
      constructor(o) { this.options = o; this.state = 'running'; t.contexts = (t.contexts || []).concat(this); } get currentTime() { return t.stuck ? 1 : b.now / 1000; }
      resume() { return Promise.resolve(); } close() { this.state = 'closed'; return Promise.resolve(); }
      createAnalyser() { return Object.assign(node(), { fftSize: 2048, getFloatTimeDomainData: (a) => a.fill(t.level) }); }
      createMediaStreamSource() { return node(); } createMediaStreamDestination() { return Object.assign(node(), { stream: new MediaStream([new Track('mix')]) }); }
    }
    class OfflineAudioContext { decodeAudioData() { return Promise.resolve({ numberOfChannels: 1, getChannelData: () => new Float32Array(16000).fill(0.1) }); } }
    class Worker { postMessage(m) { if (t.heldSpeech) return; setImmediate(() => this.onmessage && this.onmessage({ data: m.type === 'load' ? { type: 'ready' } : { type: 'result', job: m.job, pieces: t.pieces() } })); } terminate() { this.onmessage = null; } }
    class BroadcastChannel { constructor(n) { this.n = n; b.channels.push(this); } postMessage(d) { b.channels.filter(c => c !== this && c.n === this.n).forEach(c => setImmediate(() => c.onmessage && c.onmessage({ data: d }))); } }
    const locks = { query: () => Promise.resolve({ held: [...b.held.keys()].map(name => ({ name })) }),
      request: async (name, o, f) => { if (b.held.has(name)) return f(null); b.held.set(name, t); try { return await f({ name }); } finally { b.held.delete(name); } } };
    const navigator = { userAgentData: { brands: [{ brand: 'Chromium' }, { brand: 'Google Chrome' }], mobile: false, platform: 'Windows' }, userAgent: 'Chrome/150', locks: options.noLocks ? undefined : locks,
      storage: { persist: () => Promise.resolve(t.lasting !== false), estimate: () => Promise.resolve({ quota: t.free === undefined ? 1e11 : t.free, usage: 0 }) },
      mediaDevices: { getUserMedia: (o) => { t.micAsked.push(o); if (t.micError) { const e = new Error('no'); e.name = t.micError; return Promise.reject(e); } t.track = new Track('Default - Synthetic microphone'); return Promise.resolve(new MediaStream([t.track])); },
        getDisplayMedia: () => Promise.resolve(t.shared = new MediaStream([new Track('call')])), enumerateDevices: () => Promise.resolve(t.devices), addEventListener() {} } };
    Object.assign(navigator, more.navigator || {});
    const synth = { speak: (u) => t.spoken.push(u), cancel: () => { t.hushed = (t.hushed || 0) + 1; } };
    const reply = (status, body, headers) => Promise.resolve({ ok: status < 400, status, redirected: false, url: '', headers: { get: (n) => (headers || {})[n] || null }, json: () => Promise.resolve(body) });
    const fetch = (url, o) => {
      if (url === 'ping.php') return reply(200, null, { 'X-CSRF-Token': 'synthetic-csrf', 'X-User-Id': '1' });
      const sent = JSON.parse(o.body); t.posts.push(sent);
      if (sent.action === 'consent') return reply(200, { ok: true, confirmed_at: '2026-12-15 09:00:00' });
      if (sent.action === 'condense') { const r = t.condense ? t.condense(sent) : { text: 'Condensed ' + sent.part + '.', shortened: false }; return r ? reply(200, { ok: true, ...r }) : reply(502, { ok: false, error: 'The AI did not answer.' }); }
      return reply(200, { ok: true });
    };
    function HTMLFormElement() {}
    HTMLFormElement.prototype.submit = function () { t.forms.push({ action: this.action, fields: Object.fromEntries(this.all().filter(e => e.attrs && e.attrs.name).map(e => [e.attrs.name, e.value])) }); };
    Object.assign(win, { navigator, MediaRecorder, AudioContext, OfflineAudioContext, Worker, BroadcastChannel, speechSynthesis: synth, SpeechSynthesisUtterance: function (text) { this.text = text; }, __csrf: 'synthetic-csrf', __recSpeech: { worker: 'w', lib: 'l', mjs: 'm', wasm: 'x', models: 'f' },
      location: { href: 'https://example.invalid/record.php', search: more.search || '' }, Earcon: { play: (n) => t.cues.push(n) }, confirm: () => true, isSecureContext: true }, more.window || {});
    doc.currentScript = { dataset: more.script || {} };
    const scope = { window: win, self: win, module: undefined, document: doc, navigator, indexedDB: b.idb, IDBKeyRange, crypto: webcrypto, Date: Date_, setTimeout: (f, ms) => arm(f, ms), clearTimeout: stop, setInterval: (f, ms) => arm(f, ms, true), clearInterval: stop,
      MediaRecorder, MediaStream, SpeechSynthesisUtterance: win.SpeechSynthesisUtterance, fetch, Event: Event_, HTMLFormElement, Worker, BroadcastChannel, AudioContext };
    for (const f of files) new Function(...Object.keys(scope), fs.readFileSync(path.join(assets, f), 'utf8'))(...Object.values(scope));
    t.window = win;
    t.submit = (id) => { const form = t.$(id), e = new Event_('submit', { target: form }); form.dispatchEvent(e); doc.dispatchEvent(e); if (!e.defaultPrevented) HTMLFormElement.prototype.submit.call(form); return e; };
    t.key = (key) => doc.dispatchEvent(new Event_('keydown', { key, target: doc.activeElement }));
    return t;
  };
  return b;
}
module.exports = { makeBrowser };
