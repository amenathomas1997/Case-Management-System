// Recording on the website: choosing Sign out deletes the recordings kept in this browser,
// everyone's, as signing out of the apps does (owner's decision, 2026-12-15). On every staff page.
//   - Every recording has a saved note, or there is none: they are deleted and the person is signed out.
//   - Any has no saved note, or one is being made or turned into text in any tab: the person is
//     told first, and can stay signed in.
// Signing out always works: when the browser's storage is missing, closed or slow the form is sent
// without it (and the sign-in page, recording-purge.js, finishes what it can); without JavaScript
// this file does nothing. A session that ends by itself does not come through here.
(function () {
  'use strict';
  var WAIT = 4000;         // the longest signing out waits for the browser's storage, twice
  var ALIVE = 180000;      // recorder-core.js, ALIVE_MS
  var busy = false, going = false;

  function within(promise) {
    return Promise.race([promise, new Promise(function (resolve, reject) { setTimeout(function () { reject(new Error('slow')); }, WAIT); })]);
  }
  /** The names of the locks the recorder holds in any tab, or null when the browser cannot say. */
  function locks() {
    if (typeof navigator === 'undefined' || !navigator.locks || !navigator.locks.query) return Promise.resolve(null);
    return within(navigator.locks.query()).then(function (q) { return (q.held || []).map(function (l) { return String(l.name); }); }).catch(function () { return null; });
  }
  /** rows: null when they could not be read. Gives {unsaved, recording, text}. */
  function count(rows, held, now) {
    var recording = function (r) { return held ? held.indexOf('cms-recording:' + r.id) >= 0 : r.state === 'recording' && now - r.aliveAt < ALIVE; };
    var list = rows || [];
    return {
      unsaved: list.filter(function (r) { return !r.noted && !recording(r); }).length,
      recording: held ? held.some(function (n) { return n.indexOf('cms-recording:') === 0; }) : list.some(recording),
      text: !!held && held.some(function (n) { return n.indexOf('cms-recording-text:') === 0; })
    };
  }
  /** What the question says, or '' when there is nothing to ask. */
  function words(c) {
    if (!c.unsaved && !c.recording && !c.text) return '';
    var out = [];
    if (c.recording) out.push('A recording is running now, on this page or in another tab. Signing out stops it and deletes it.');
    if (c.text) out.push('A recording is being turned into text now, on this page or in another tab. Signing out stops that.');
    if (c.unsaved) out.push(c.unsaved === 1 ? '1 recording in this browser has no saved note.' : c.unsaved + ' recordings in this browser have no saved note.');
    out.push('Signing out deletes every recording in this browser, whoever made it. They cannot be recovered.');
    return out.join(' ');
  }

  // The same kind of dialog as the inactivity warning: its title and text are read as the keyboard
  // moves in, to the choice that loses nothing. Tab stays inside; Escape means stay signed in.
  function ask(text) {
    return new Promise(function (resolve) {
      var back = document.activeElement;
      var box = document.createElement('div');
      box.className = 'timeout-dialog'; box.id = 'signout-ask'; box.lang = 'en';
      box.setAttribute('role', 'alertdialog'); box.setAttribute('aria-modal', 'true');
      box.setAttribute('aria-labelledby', 'signout-ask-h'); box.setAttribute('aria-describedby', 'signout-ask-p');
      var h = document.createElement('h2'); h.id = 'signout-ask-h'; h.textContent = 'Sign out and delete the recordings?';
      var p = document.createElement('p'); p.id = 'signout-ask-p'; p.textContent = text;
      var stay = document.createElement('button'); stay.type = 'button'; stay.className = 'btn btn-primary'; stay.id = 'signout-stay'; stay.textContent = 'Stay signed in';
      var go = document.createElement('button'); go.type = 'button'; go.className = 'btn btn-secondary'; go.id = 'signout-go'; go.textContent = 'Sign out and delete the recordings';
      [h, p, stay, go].forEach(function (el) { box.appendChild(el); });
      var warning = document.getElementById('timeout-warn'), watch = null;
      function end(yes) {
        document.removeEventListener('keydown', keys, true);
        document.removeEventListener('focusin', keep);
        if (watch) watch.disconnect();
        if (box.parentNode) box.parentNode.removeChild(box);
        // Not over the inactivity warning, which has just taken the keyboard itself.
        if (!yes && back && back.focus && !(warning && !warning.hidden)) back.focus();
        resolve(yes);
      }
      function keys(event) {
        if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); end(false); return; }
        if (event.key !== 'Tab') return;
        event.preventDefault();
        (document.activeElement === stay ? go : stay).focus();
      }
      function keep(event) { if (!box.contains(event.target)) stay.focus(); }
      stay.addEventListener('click', function () { end(false); });
      go.addEventListener('click', function () { end(true); });
      document.body.appendChild(box);
      stay.focus();
      document.addEventListener('keydown', keys, true);
      document.addEventListener('focusin', keep);
      // The inactivity warning must be reachable: it takes the place of this question.
      if (warning && window.MutationObserver) {
        watch = new window.MutationObserver(function () { if (!warning.hidden) end(false); });
        watch.observe(warning, { attributes: true, attributeFilter: ['hidden'] });
      }
    });
  }

  /** Every recorder page stops at once and keeps nothing: this page, and the other tabs. */
  function tellRecorders() {
    try { document.dispatchEvent(new Event('cms:signing-out')); } catch (e) {}
    try { var c = new BroadcastChannel('cms-recordings'); c.postMessage('signing-out'); } catch (e) {}
  }
  function send(form, how) {
    going = true;
    var field = form.querySelector('input[name="recordings"]');
    if (!field) { field = document.createElement('input'); field.type = 'hidden'; field.name = 'recordings'; form.appendChild(field); }
    field.value = how;
    HTMLFormElement.prototype.submit.call(form);
  }

  async function signOut(form, kept) {
    var live = document.getElementById('session-check-live');
    var slow = setTimeout(function () { if (live) live.textContent = 'Checking the recordings in this browser…'; }, 1000);
    var rows = null, known = true;
    try { rows = await within(kept.look()); } catch (e) { known = false; }
    var c = count(rows, await locks(), Date.now());
    clearTimeout(slow);
    if (live) live.textContent = '';
    var text = words(c);
    if (text !== '' && !await ask(text)) return;
    // Not known what is kept, and nothing was asked: nothing without a note is deleted unasked.
    if (!known && text === '') { send(form, 'unknown'); return; }
    if (rows !== null || text !== '') {
      tellRecorders();
      try { await within(kept.clear()); } catch (e) {}   // the sign-in page finishes it
    }
    send(form, 'delete');
  }

  document.addEventListener('submit', function (event) {
    var form = event.target, kept = window.CMSRecordingsKept;
    if (!form || !/(?:^|\/)logout\.php(?:[?#]|$)/.test(String(form.action || ''))) return;
    if (going || !kept || event.defaultPrevented) return;
    event.preventDefault();
    if (busy) return;
    busy = true;
    signOut(form, kept).catch(function () { send(form, 'unknown'); }).then(function () { busy = false; });
  });
  // Typed work elsewhere on the page was asked about before this (navigation.js); once the recordings
  // have gone, the browser does not ask again whether to leave.
  window.addEventListener('beforeunload', function (event) { if (going && event.stopImmediatePropagation) event.stopImmediatePropagation(); }, true);
  // Come back to with the Back button.
  window.addEventListener('pageshow', function () { going = false; });
})();
