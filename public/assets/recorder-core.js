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
   * speech model from inventing words for silence. pcm: Float32Array, mono.
   */
  function hasSound(pcm, sampleRate, threshold) {
    const limit = threshold === undefined ? 0.004 : threshold;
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

  return { durationWords, expired, expiresAtMs, hasSound, mixDown, cleanPieces, transcript, splitParts, setupProblems, startLabel, textProgress, itemName, keptSeconds, unreadableWords, STRETCH_SECONDS };
});
