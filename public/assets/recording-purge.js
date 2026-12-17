// Recording on the website (4.47.0): on every staff page and the sign-in page, quietly.
//   - Recordings kept in this browser (recorder-store.js) are deleted once they are past their
//     days (30), whoever made them, so none outlives its time because nobody opened the recorder.
//   - When a note drafted from a recording was just saved, the recording is marked as written up.
//   - On the sign-in page straight after someone chose Sign out (data-signout): what signing out
//     had not finished deleting is deleted here. See recording-signout.js, which asks first.
//     A session that ended by itself never sets data-signout: nobody chose that.
// It never creates the store: a browser that has never recorded is left untouched.
(() => {
  'use strict';
  const script = document.currentScript;
  const days = Math.max(1, parseInt((script && script.dataset.days) || '30', 10) || 30);
  const saved = (script && script.dataset.saved) || '';
  const signout = (script && script.dataset.signout) || '';
  const NAME = 'cms-recordings';

  /** The store, or null when this browser has none. Fails when the browser will not say. */
  function openExisting() {
    return new Promise((resolve, reject) => {
      if (typeof indexedDB === 'undefined' || !indexedDB) { resolve(null); return; }
      const go = () => {
        let created = false;
        const req = indexedDB.open(NAME);
        req.onupgradeneeded = () => { created = true; try { req.transaction.abort(); } catch (e) {} };
        req.onsuccess = () => {
          const db = req.result;
          if (created) { try { db.close(); indexedDB.deleteDatabase(NAME); } catch (e) {} resolve(null); return; }
          if (!db.objectStoreNames.contains('meta') || !db.objectStoreNames.contains('chunks')) { db.close(); resolve(null); return; }
          resolve(db);
        };
        req.onerror = () => { if (created) resolve(null); else reject(req.error || new Error('not opened')); };
        req.onblocked = () => reject(new Error('blocked'));
      };
      if (!indexedDB.databases) return go();
      indexedDB.databases().then(list => { if (list.some(d => d.name === NAME)) go(); else resolve(null); }).catch(reject);
    });
  }
  const audioOf = (id) => IDBKeyRange.bound([id, '', 0, 0], [id, '￿', Number.MAX_SAFE_INTEGER, Number.MAX_SAFE_INTEGER]);

  /** Go through every row once. decide(row) gives 'delete', 'keep', or a changed row to write back. */
  async function eachRow(decide) {
    const db = await openExisting();
    if (!db) return;
    try {
      await new Promise((resolve, reject) => {
        const tx = db.transaction(['meta', 'chunks'], 'readwrite');
        const meta = tx.objectStore('meta'), chunks = tx.objectStore('chunks');
        meta.openCursor().onsuccess = (event) => {
          const cursor = event.target.result;
          if (!cursor) return;
          const what = decide(cursor.value);
          if (what === 'delete') { chunks.delete(audioOf(cursor.value.id)); cursor.delete(); }
          else if (what !== 'keep') cursor.update(what);
          cursor.continue();
        };
        tx.oncomplete = () => resolve();
        tx.onabort = () => reject(tx.error || new Error('refused'));
      });
    } finally { db.close(); }
  }

  /** What is kept, without reading any of it: the rows' ids, states and whether a note was saved. Null when there is no store. */
  async function look() {
    const db = await openExisting();
    if (!db) return null;
    try {
      return await new Promise((resolve, reject) => {
        const req = db.transaction('meta').objectStore('meta').getAll();
        req.onsuccess = () => resolve(req.result.map(r => ({ id: r.id, state: r.state, aliveAt: r.aliveAt || 0, noted: !!r.noteSavedAt })));
        req.onerror = () => reject(req.error);
      });
    } finally { db.close(); }
  }

  /** Delete every recording in this browser, whoever made it, and the keys that could read one. */
  async function clear() {
    const db = await openExisting();
    if (!db) return;
    try {
      await new Promise((resolve, reject) => {
        const names = ['meta', 'chunks', 'keys'].filter(n => db.objectStoreNames.contains(n));
        const tx = db.transaction(names, 'readwrite');
        names.forEach(n => tx.objectStore(n).clear());
        tx.oncomplete = () => resolve();
        tx.onabort = () => reject(tx.error || new Error('refused'));
      });
    } finally { db.close(); }
  }

  const now = Date.now();
  let left = 0;
  const work = signout === 'delete' ? clear() : eachRow(row => {
    if (now - row.recordedAt >= days * 86400000) return 'delete';
    // Signed out without being asked about the recordings (they could not be read in time): only
    // the ones already written up go, and the page says how many are left.
    if (signout !== '') { if (row.noteSavedAt) return 'delete'; left++; return 'keep'; }
    if (saved !== '' && row.id === saved && !row.noteSavedAt) { row.noteSavedAt = now; return row; }
    return 'keep';
  });
  work.then(() => {
    const line = left ? document.getElementById('signout-recordings') : null;
    if (line) line.textContent = (left === 1 ? 'A recording with no saved note is' : left + ' recordings with no saved note are') + ' still kept in this browser, because signing out could not check them. To delete '
      + (left === 1 ? 'it' : 'them') + ', sign in and sign out again.';
  }).catch(() => {});
  window.CMSRecordingsKept = { look: look, clear: clear };
})();
