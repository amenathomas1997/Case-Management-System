// Recording on the website (4.47.0): on every staff page, quietly.
//   - Recordings kept in this browser (recorder-store.js) are deleted once they are past their
//     days (30), whoever made them, so none outlives its time because nobody opened the recorder.
//   - When a note drafted from a recording was just saved, the recording is marked as written up.
// It never creates the store: a browser that has never recorded is left untouched.
(() => {
  'use strict';
  const script = document.currentScript;
  const days = Math.max(1, parseInt((script && script.dataset.days) || '30', 10) || 30);
  const saved = (script && script.dataset.saved) || '';
  const NAME = 'cms-recordings';
  if (typeof indexedDB === 'undefined') return;

  function openExisting() {
    return new Promise(resolve => {
      const go = () => {
        let created = false;
        const req = indexedDB.open(NAME);
        req.onupgradeneeded = () => { created = true; try { req.transaction.abort(); } catch (e) {} };
        req.onsuccess = () => { if (created) { try { req.result.close(); indexedDB.deleteDatabase(NAME); } catch (e) {} resolve(null); } else resolve(req.result); };
        req.onerror = () => resolve(null);
        req.onblocked = () => resolve(null);
      };
      if (!indexedDB.databases) return go();
      indexedDB.databases().then(list => { if (list.some(d => d.name === NAME)) go(); else resolve(null); }).catch(() => resolve(null));
    });
  }

  openExisting().then(db => {
    if (!db) return;
    try {
      if (!db.objectStoreNames.contains('meta') || !db.objectStoreNames.contains('chunks')) { db.close(); return; }
      const tx = db.transaction(['meta', 'chunks'], 'readwrite');
      const meta = tx.objectStore('meta'), chunks = tx.objectStore('chunks');
      const now = Date.now();
      meta.openCursor().onsuccess = (event) => {
        const cursor = event.target.result;
        if (!cursor) return;
        const row = cursor.value;
        if (now - row.recordedAt >= days * 86400000) {
          chunks.delete(IDBKeyRange.bound([row.id, '', 0, 0], [row.id, '￿', Number.MAX_SAFE_INTEGER, Number.MAX_SAFE_INTEGER]));
          cursor.delete();
        } else if (saved !== '' && row.id === saved && !row.noteSavedAt) {
          row.noteSavedAt = now;
          cursor.update(row);
        }
        cursor.continue();
      };
      tx.oncomplete = () => db.close();
      tx.onabort = () => db.close();
    } catch (e) { try { db.close(); } catch (x) {} }
  });
})();
