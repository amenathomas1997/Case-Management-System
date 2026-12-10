// Recording on the website (4.47.0): where a recording is kept. Everything stays in this browser
// (IndexedDB), on this computer, and is deleted after the days the site sets (30).
//   - The audio is stored in small pieces as it is recorded, each encrypted (AES-GCM) with a key
//     that is made in this browser and cannot be taken out of it (a non-extractable CryptoKey).
//   - The client's name and the text of the recording are encrypted the same way.
//   - What is left readable is only what the list needs to find its rows: ids, times, lengths.
// Nothing here is sent anywhere. recorder.js uses it; recording-purge.js deletes what is past its days.
(function (root) {
  'use strict';
  const DB_NAME = 'cms-recordings', DB_VERSION = 1;
  let dbPromise = null;

  function supported() {
    return typeof indexedDB !== 'undefined' && typeof crypto !== 'undefined' && !!crypto.subtle && typeof crypto.getRandomValues === 'function';
  }

  function open() {
    if (dbPromise) return dbPromise;
    dbPromise = new Promise((resolve, reject) => {
      const req = indexedDB.open(DB_NAME, DB_VERSION);
      req.onupgradeneeded = () => {
        const db = req.result;
        if (!db.objectStoreNames.contains('meta')) db.createObjectStore('meta', { keyPath: 'id' });
        if (!db.objectStoreNames.contains('chunks')) db.createObjectStore('chunks', { keyPath: ['id', 'track', 'stretch', 'n'] });
        if (!db.objectStoreNames.contains('keys')) db.createObjectStore('keys', { keyPath: 'userId' });
      };
      req.onsuccess = () => resolve(req.result);
      req.onerror = () => { dbPromise = null; reject(req.error || new Error('The browser\'s storage could not be opened.')); };
      req.onblocked = () => { dbPromise = null; reject(new Error('The browser\'s storage is in use by another tab.')); };
    });
    return dbPromise;
  }

  function done(tx) {
    return new Promise((resolve, reject) => {
      tx.oncomplete = () => resolve();
      tx.onerror = () => reject(tx.error || new Error('The browser\'s storage refused the change.'));
      tx.onabort = () => reject(tx.error || new Error('The browser\'s storage refused the change. The disk may be full.'));
    });
  }
  function ask(req) {
    return new Promise((resolve, reject) => { req.onsuccess = () => resolve(req.result); req.onerror = () => reject(req.error); });
  }

  /** This person's key in this browser, made the first time it is needed. It cannot be exported. */
  const keyCache = new Map();
  async function key(userId) {
    if (keyCache.has(userId)) return keyCache.get(userId);
    const db = await open();
    let row = await ask(db.transaction('keys').objectStore('keys').get(userId));
    if (!row) {
      const made = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
      const tx = db.transaction('keys', 'readwrite');
      // Another tab may have made one in the meantime: the first one stored is the one used.
      const store = tx.objectStore('keys');
      const existing = await ask(store.get(userId));
      if (!existing) store.put({ userId: userId, key: made });
      await done(tx);
      row = existing || { userId: userId, key: made };
    }
    keyCache.set(userId, row.key);
    return row.key;
  }

  async function seal(userId, bytes) {
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const data = await crypto.subtle.encrypt({ name: 'AES-GCM', iv: iv }, await key(userId), bytes);
    return { iv: iv, data: data };
  }
  async function unseal(userId, sealed) {
    return crypto.subtle.decrypt({ name: 'AES-GCM', iv: sealed.iv }, await key(userId), sealed.data);
  }
  async function sealText(userId, value) { return seal(userId, new TextEncoder().encode(JSON.stringify(value))); }
  async function unsealText(userId, sealed) { return JSON.parse(new TextDecoder().decode(await unseal(userId, sealed))); }

  /**
   * A recording's row. Readable: id, userId, clientId, trackId, sessionId, recordedAt (ms),
   * consentAt and recordedAtServer (the website's own times, as text), seconds, mode, state,
   * stretches, noteSavedAt. Encrypted in `secret`: clientName, trackTitle, callSource, text, parts.
   */
  async function saveMeta(meta, secret) {
    const db = await open();
    const row = Object.assign({}, meta);
    if (secret !== undefined) row.secret = await sealText(meta.userId, secret);
    const tx = db.transaction('meta', 'readwrite');
    if (secret === undefined) {
      const old = await ask(tx.objectStore('meta').get(meta.id));
      if (old && old.secret) row.secret = old.secret;
    }
    tx.objectStore('meta').put(row);
    await done(tx);
  }

  async function loadMeta(id) {
    const db = await open();
    return (await ask(db.transaction('meta').objectStore('meta').get(id))) || null;
  }

  /** The encrypted part of a row, or {} when it cannot be read (the key is gone: another browser profile). */
  async function loadSecret(meta) {
    if (!meta || !meta.secret) return {};
    try { return await unsealText(meta.userId, meta.secret); } catch (e) { return {}; }
  }

  /** This person's recordings in this browser, newest first. */
  async function list(userId) {
    const db = await open();
    const all = await ask(db.transaction('meta').objectStore('meta').getAll());
    return all.filter(m => m.userId === userId).sort((a, b) => b.recordedAt - a.recordedAt);
  }

  /** One piece of audio as it was recorded: track "mic", "call" or "mix"; stretch and n count from 0. */
  async function putChunk(userId, id, track, stretch, n, blob) {
    const sealed = await seal(userId, await blob.arrayBuffer());
    const db = await open();
    const tx = db.transaction('chunks', 'readwrite');
    tx.objectStore('chunks').put({ id: id, track: track, stretch: stretch, n: n, type: blob.type || 'audio/webm', iv: sealed.iv, data: sealed.data });
    await done(tx);
  }

  /** One stretch of one track as a playable file, or null when nothing was stored for it. */
  async function stretchBlob(userId, id, track, stretch) {
    const db = await open();
    const range = IDBKeyRange.bound([id, track, stretch, 0], [id, track, stretch, Number.MAX_SAFE_INTEGER]);
    const rows = await ask(db.transaction('chunks').objectStore('chunks').getAll(range));
    if (!rows.length) return null;
    rows.sort((a, b) => a.n - b.n);
    const pieces = [];
    for (const r of rows) pieces.push(await unseal(userId, { iv: r.iv, data: r.data }));
    return new Blob(pieces, { type: rows[0].type });
  }

  /** Delete a recording: its row and every piece of its audio. */
  async function remove(id) {
    const db = await open();
    const tx = db.transaction(['meta', 'chunks'], 'readwrite');
    tx.objectStore('meta').delete(id);
    tx.objectStore('chunks').delete(IDBKeyRange.bound([id, '', 0, 0], [id, '￿', Number.MAX_SAFE_INTEGER, Number.MAX_SAFE_INTEGER]));
    await done(tx);
  }

  /** Delete every recording past its days, whoever made it. Returns how many were deleted. */
  async function purge(nowMs, keepDays) {
    const db = await open();
    const all = await ask(db.transaction('meta').objectStore('meta').getAll());
    let n = 0;
    for (const m of all) {
      if (nowMs - m.recordedAt >= keepDays * 86400000) { await remove(m.id); n++; }
    }
    return n;
  }

  /** Ask the browser not to clear this site's storage when the disk runs low. True when it agreed. */
  async function persist() {
    try { return !!(navigator.storage && navigator.storage.persist && await navigator.storage.persist()); } catch (e) { return false; }
  }

  /** Free space the browser will give this site, in bytes, or null when it does not say. */
  async function freeBytes() {
    try {
      if (!navigator.storage || !navigator.storage.estimate) return null;
      const e = await navigator.storage.estimate();
      return typeof e.quota === 'number' && typeof e.usage === 'number' ? Math.max(0, e.quota - e.usage) : null;
    } catch (e) { return null; }
  }

  root.CMSRecorderStore = { supported, open, saveMeta, loadMeta, loadSecret, list, putChunk, stretchBlob, remove, purge, persist, freeBytes, DB_NAME };
})(typeof self !== 'undefined' ? self : this);
