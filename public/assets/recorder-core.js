// Recording on the website (4.47.0): the rules the recorder follows, with no browser parts in
// them, so they are tested on their own (tests/recorder.test.cjs). recorder.js is the page.
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory();
  else root.CMSRecorderCore = factory();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  /** "1 hour 5 minutes", "45 minutes", "under a minute", as the website writes a recording's length. */
  function durationWords(seconds) {
    const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60);
    if (h === 0 && m === 0) return 'under a minute';
    const parts = [];
    if (h > 0) parts.push(h + (h === 1 ? ' hour' : ' hours'));
    if (m > 0) parts.push(m + (m === 1 ? ' minute' : ' minutes'));
    return parts.join(' ');
  }

  /** Whether a recording made at recordedAtMs is past its days on this computer. */
  function expired(recordedAtMs, nowMs, keepDays) {
    return nowMs - recordedAtMs >= keepDays * 86400000;
  }

  /** "Deleted from this browser on December 10" needs the day it goes: the recording time plus keepDays. */
  function expiresAtMs(recordedAtMs, keepDays) { return recordedAtMs + keepDays * 86400000; }

  /**
   * Whether a stretch of sound has anything in it worth turning into text: some second of it is
   * louder than a quiet room's hiss. A silent stretch is skipped, which is faster and keeps the
   * speech model from inventing words for silence. pcm: Float32Array, mono. The limit is 0.002,
   * not 0.004, since the browser no longer turns a quiet microphone up (recorder.js, MICROPHONE).
   */
  function hasSound(pcm, sampleRate, threshold) {
    const limit = threshold === undefined ? 0.002 : threshold;
    const frame = Math.max(1, Math.floor(sampleRate));
    for (let start = 0; start < pcm.length; start += frame) {
      const end = Math.min(pcm.length, start + frame);
      let sum = 0;
      for (let i = start; i < end; i++) sum += pcm[i] * pcm[i];
      if (Math.sqrt(sum / Math.max(1, end - start)) > limit) return true;
    }
    return false;
  }

  /** Several channels as one (their average), for the speech model. channels: array of Float32Array. */
  function mixDown(channels) {
    if (channels.length === 1) return channels[0];
    const n = channels[0].length, out = new Float32Array(n);
    for (let c = 0; c < channels.length; c++) { const ch = channels[c]; for (let i = 0; i < n; i++) out[i] += ch[i]; }
    for (let i = 0; i < n; i++) out[i] /= channels.length;
    return out;
  }

  /**
   * The pieces of text the speech model returned for one stretch, cleaned: its notes about sound
   * that is not speech ("[BLANK_AUDIO]", "(music)") are dropped, and a sentence it repeats three
   * or more times in a row (what it does over silence or noise) is kept once.
   * pieces: [{t0, t1, text}] in seconds from the stretch's start.
   */
  function cleanPieces(pieces) {
    const out = [];
    let last = '', run = 0;
    for (const p of pieces || []) {
      const text = String(p.text || '').replace(/\s+/g, ' ').trim();
      if (text === '' || /^[\[(][^\])]*[\])]$/.test(text) || /^[.…\s]+$/.test(text)) continue;
      const key = text.toLowerCase();
      if (key === last) { run++; if (run >= 2) { if (run === 2) out.pop(); continue; } }
      else { last = key; run = 0; }
      out.push({ t0: Number(p.t0) || 0, t1: p.t1 === null || p.t1 === undefined ? (Number(p.t0) || 0) : Number(p.t1), text: text });
    }
    return out;
  }

  /**
   * The whole transcript from every stretch. parts: [{who: 'mic'|'call', at: seconds from the
   * recording's start, pieces: [{t0, t1, text}]}]. A room recording is plain text, a paragraph for
   * each stretch. A call is labelled line by line in the order things were said, as the apps label
   * it: "Staff member:" for the microphone, "Others on the call:" for the call's sound.
   */
  function transcript(parts, mode) {
    if (mode !== 'call') {
      return parts.slice().sort((a, b) => a.at - b.at)
        .map(p => p.pieces.map(x => x.text).join(' ').trim()).filter(t => t !== '').join('\n\n');
    }
    const said = [];
    for (const p of parts) for (const x of p.pieces) said.push({ at: p.at + x.t0, who: p.who, text: x.text });
    said.sort((a, b) => a.at - b.at || (a.who === b.who ? 0 : a.who === 'mic' ? -1 : 1));
    const lines = [];
    for (const s of said) {
      const lastLine = lines[lines.length - 1];
      if (lastLine && lastLine.who === s.who) lastLine.text += ' ' + s.text;
      else lines.push({ who: s.who, text: s.text });
    }
    return lines.map(l => (l.who === 'mic' ? 'Staff member: ' : 'Others on the call: ') + l.text).join('\n');
  }

  /**
   * A long transcript cut into parts of at most partChars characters for condensing, at line
   * breaks where it can, else at a space. Null when it would take more than maxParts parts.
   */
  function splitParts(text, partChars, maxParts) {
    const parts = [];
    let rest = String(text).trim();
    while (rest.length > partChars) {
      let cut = rest.lastIndexOf('\n', partChars);
      if (cut < partChars * 0.5) cut = rest.lastIndexOf(' ', partChars);
      if (cut < partChars * 0.5) cut = partChars;
      parts.push(rest.slice(0, cut).trim());
      rest = rest.slice(cut).trim();
    }
    if (rest !== '') parts.push(rest);
    return parts.length > maxParts ? null : parts;
  }

  /** What is wrong with the choices before recording: [{field, message}] (empty when nothing is). */
  function setupProblems(mode, source) {
    const out = [];
    const s = String(source || '').trim();
    if (mode === 'call') {
      if (s === '') out.push({ field: 'rec-source', message: 'Program the call is in: enter the program\'s name, for example Zoom.' });
      else if (s.length > 60) out.push({ field: 'rec-source', message: 'Program the call is in: use 60 characters or fewer.' });
      else if (new RegExp('[' + String.fromCharCode(0) + '-' + String.fromCharCode(31) + String.fromCharCode(127, 0x2028, 0x2029) + ']').test(s)) out.push({ field: 'rec-source', message: 'Program the call is in: use plain text, on one line.' });
    }
    return out;
  }

  /** The button that starts a recording, for the mode chosen. */
  function startLabel(mode) {
    return mode === 'call' ? 'Everyone on the call agreed, choose the call\'s sound and record' : 'Everyone agreed, record';
  }

  /** "Turning the recording into text on this computer: part 3 of 12." */
  function textProgress(done, total) {
    return 'Turning the recording into text on this computer: part ' + Math.min(total, done + 1) + ' of ' + total + '.';
  }

  /** A row of the list of recordings: "Pat Lee, December 10, 2026 at 2:05 PM, 45 minutes". */
  function itemName(clientName, recordedAtMs, seconds, locale) {
    const when = new Date(recordedAtMs).toLocaleString(locale || 'en-US', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    return (clientName || 'A client') + ', ' + when + ', ' + durationWords(seconds);
  }

  /** The length kept for a recording, in whole seconds: at least 1, never over the longest the website takes. */
  function keptSeconds(seconds, maxSeconds) {
    const n = Math.round(Number(seconds) || 0);
    return Math.max(1, Math.min(maxSeconds > 0 ? maxSeconds : n, n));
  }

  /** What is said when parts of a recording could not be read, or '' when all were. */
  function unreadableWords(count) {
    if (!(count > 0)) return '';
    return count === 1 ? '1 part of the recording could not be read and is missing from the text.' : count + ' parts of the recording could not be read and are missing from the text.';
  }

  /** The stretches a recording is stored in: one every stretchSeconds of recorded time. */
  const STRETCH_SECONDS = 300;

  /**
   * Whether this is Chrome or Edge on a computer, the only browsers the recorder is offered in.
   * Others can have every part the recorder uses and still treat the microphone in ways that change
   * other programs' sound. about: {brands: navigator.userAgentData.brands (or null when the browser
   * has none), mobile, platform, ua}. Plain Chromium, which has no brand of its own, is accepted:
   * it is Chrome's own engine (and what the browser test may run).
   */
  function browserAllowed(about) {
    const a = about || {};
    if (a.mobile || /^(Android|iOS)$/i.test(a.platform || '')) return false;
    if (Array.isArray(a.brands) && a.brands.length) {
      const names = a.brands.map(b => String((b && b.brand) || ''));
      if (names.some(n => /^(Google Chrome|Microsoft Edge|HeadlessChrome)$/.test(n))) return true;
      // The made-up brand every Chromium browser adds ("Not/A)Brand") names nobody.
      return names.includes('Chromium') && names.every(n => n === 'Chromium' || /^\W*not.{0,3}a.{0,3}brand$/i.test(n));
    }
    const ua = String(a.ua || '');
    return /\b(Headless)?Chrome\/\d/.test(ua) && !/Android|Mobile|iPhone|iPad|OPR\/|Opera|Vivaldi|YaBrowser|SamsungBrowser|Brave|DuckDuckGo|Electron/i.test(ua);
  }

  /**
   * The time between two ticks of the recorder's clock. The clock ticks every second, or once a
   * minute in a tab the browser has slowed down; a gap of 90 seconds or more means the computer was
   * asleep. That time is not recorded time. Returns {counted: milliseconds to add, slept}.
   */
  const SLEEP_GAP_MS = 90000;
  function tickTime(gapMs) {
    if (!(gapMs > 0)) return { counted: 0, slept: false };   // the computer's clock was set back
    return gapMs >= SLEEP_GAP_MS ? { counted: 0, slept: true } : { counted: gapMs, slept: false };
  }

  /** A recording paused this long is stopped and kept, so the microphone is not held for ever. */
  const PAUSE_LIMIT_MS = 30 * 60000;

  /** The loudest point of some sound, from 0 to 1 (full scale). */
  function peak(pcm) {
    let top = 0;
    for (let i = 0; i < pcm.length; i++) { const v = pcm[i] < 0 ? -pcm[i] : pcm[i]; if (v > top) top = v; }
    return top;
  }

  /**
   * The microphone watch, the same rule on every platform: a peak below 0.0005 of full scale for
   * 60 seconds of recording time is said once. Sound clears it, and after that it can be said again.
   * watch: {quietMs, warned} from the last check; ms: the recording time this check stands for
   * (5 seconds at most, so a slowed-down tab that looks once a minute does not warn on one look).
   * Returns {watch, warn: say it now, heard: take the message away}.
   */
  const MIC_SILENT_PEAK = 0.0005, MIC_SILENT_MS = 60000;
  function micWatch(watch, peakNow, ms) {
    const was = watch || { quietMs: 0, warned: false };
    if (peakNow >= MIC_SILENT_PEAK) return { watch: { quietMs: 0, warned: false }, warn: false, heard: was.warned };
    const quietMs = was.quietMs + Math.max(0, Math.min(5000, ms));
    const warn = !was.warned && quietMs >= MIC_SILENT_MS;
    return { watch: { quietMs: quietMs, warned: was.warned || warn }, warn: warn, heard: false };
  }
  const MIC_SILENT_WORDS = 'No sound has come from the microphone for a minute. Check that it is not muted and that it is the right one.';
  const MIC_MUTED_WORDS = 'The microphone is muted, so nothing is being heard from it. Unmute it on the computer or the headset.';
  const SLEPT_WORDS = 'Recording paused because the computer was asleep. Choose Resume to go on.';
  const PAUSED_TOO_LONG_WORDS = 'The recording was paused for 30 minutes, so it was stopped. What was recorded is kept in this browser.';
  const NOTICE_MISSED_WORDS = 'The notice was not spoken. Say it yourself.';

  /**
   * 4.49.0: the call's sound watch, the Mac app's rule: once sound has come from the call, none for
   * 60 seconds of recording time is said once. Sound clears it, and after that it can be said again.
   * watch: {heard, quietMs, warned} from the last check; heardNow: sound in this look; ms: the
   * recording time this check stands for (5 seconds at most, as the microphone watch).
   * Returns {watch, warn: say it now, back: it was said and sound has come again}. Before any sound
   * has come the page's own first-minute message applies, and this says nothing.
   */
  const CALL_SILENT_MS = 60000;
  function callWatch(watch, heardNow, ms) {
    const was = watch || { heard: false, quietMs: 0, warned: false };
    if (heardNow) return { watch: { heard: true, quietMs: 0, warned: false }, warn: false, back: was.warned };
    if (!was.heard) return { watch: was, warn: false, back: false };
    const quietMs = was.quietMs + Math.max(0, Math.min(5000, ms));
    const warn = !was.warned && quietMs >= CALL_SILENT_MS;
    return { watch: { heard: true, quietMs: quietMs, warned: was.warned || warn }, warn: warn, back: false };
  }
  // The Mac app's sentences; its button is Try again, this page's is Choose the call's sound again.
  const CALL_STOPPED_WORDS = 'Call sound stopped being recorded: nothing has come from the call for a minute. If the call is still going, choose Choose the call\'s sound again.';
  const CALL_BACK_WORDS = 'Call sound is being recorded again.';
  // 4.49.0: a recorder that ended by itself (the apps' sentence for a recording that stopped by itself).
  const STOPPED_ITSELF_WORDS = 'The recording stopped because of a problem with the microphone. What was recorded is kept.';
  const CALL_STOPPED_ITSELF_WORDS = 'The call\'s sound is no longer being recorded, because its recording stopped by itself. Your microphone is still being recorded. To record the call again, choose Choose the call\'s sound again.';

  /** The names of the locks a tab holds while it records, or turns into text, one recording. */
  function recordLock(id) { return 'cms-recording:' + id; }
  function textLock(id) { return 'cms-recording-text:' + id; }
  /**
   * Whether a tab is recording this row now. held: the names of the locks held in this browser, or
   * null when it has no locks: then a row marked as recording counts as running for 3 minutes after
   * the recording tab last wrote it (it writes every minute).
   */
  const ALIVE_MS = 180000;
  function isRunning(meta, held, nowMs) {
    if (held) return held.includes(recordLock(meta.id));
    return meta.state === 'recording' && nowMs - (meta.aliveAt || 0) < ALIVE_MS;
  }

  /** Seconds of recording that fit in freeBytes: 32 kbit/s a track; a call keeps three tracks. A quarter is left over. */
  function roomSeconds(freeBytes, mode) { return Math.floor(freeBytes * 0.75 / (4000 * (mode === 'call' ? 3 : 1))); }
  /** With room for less than this (2 hours) the person is told before recording. */
  const ROOM_WARN_SECONDS = 7200;

  /**
   * The microphones to choose from, as {id, label}. The browser's own "default" and
   * "communications" entries repeat real ones, and a microphone with no name cannot be chosen
   * (the browser gives names only once it has been allowed to use one).
   */
  function microphones(devices) {
    return (devices || []).filter(d => d.kind === 'audioinput' && d.label && d.deviceId && d.deviceId !== 'default' && d.deviceId !== 'communications')
      .map(d => ({ id: d.deviceId, label: String(d.label) }));
  }

  return { browserAllowed, tickTime, SLEEP_GAP_MS, PAUSE_LIMIT_MS, peak, micWatch, MIC_SILENT_PEAK, MIC_SILENT_MS, MIC_SILENT_WORDS, MIC_MUTED_WORDS, SLEPT_WORDS,
    PAUSED_TOO_LONG_WORDS, NOTICE_MISSED_WORDS, callWatch, CALL_SILENT_MS, CALL_STOPPED_WORDS, CALL_BACK_WORDS, STOPPED_ITSELF_WORDS, CALL_STOPPED_ITSELF_WORDS, recordLock, textLock, isRunning, ALIVE_MS, roomSeconds, ROOM_WARN_SECONDS, microphones,
     durationWords, expired, expiresAtMs, hasSound, mixDown, cleanPieces, transcript, splitParts, setupProblems, startLabel, textProgress, itemName, keptSeconds, unreadableWords, STRETCH_SECONDS };
});
