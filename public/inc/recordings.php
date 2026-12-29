<?php
/**
 * Session recordings made in the iPhone app and turned into case notes (4.40.0). From 4.42.0 the
 * Mac app records too: a session in the room (the microphone, as on the iPhone), or a call
 * (Zoom, FaceTime, Teams, Remote Incident Manager or any app's sound) together with the staff
 * member's microphone. A recording's mode is "room" or "call"; a call names the app its sound came
 * from (call_source). An app that sends no mode (the iPhone app, 4.40.0 on) means "room".
 *
 * The phone records the session, turns the speech into text on the phone itself and keeps the
 * audio for RECORDING_KEEP_DAYS days. Neither the audio nor the transcript is ever stored here:
 * the transcript is sent only when staff choose Generate (ai_generate_note with source
 * "recording"), and the saved note carries a note_recordings row saying when it was recorded,
 * for how long, in which app, by whom, and when everyone's agreement was confirmed.
 * Shared by api.php (recording_consent, ai_generate_note, add_note, client, track_notes) and the
 * website's note views (client.php, track.php, the records copy and the client export).
 */

/** How long the phone keeps a recording, in days: sent to the apps so the number is in one place. */
const RECORDING_KEEP_DAYS = 30;
/** The longest recording the apps make, in seconds (6 hours). */
const RECORDING_MAX_SECONDS = 21600;
/** The refusal when an administrator has not turned recording on. */
const RECORDING_OFF_MSG = 'Session recording is turned off. An administrator can turn it on in AI assistant settings.';
/** The longest text ai_generate_note takes with source "recording": a transcript, or the app's
 *  joined condensed parts (the app condenses a transcript over 20,000 characters part by part
 *  with ai_condense_transcript first, so no single request runs long). */
const RECORDING_TEXT_LIMIT = 24000;
/** Each part the app sends to ai_condense_transcript is at most this long, and there are at most RECORDING_MAX_PARTS. */
const RECORDING_PART_CHARS = 18000;
/** 20 parts of 18,000 characters cover a 6-hour recording (about 150 words a minute). */
const RECORDING_MAX_PARTS = 20;
const RECORDING_TOO_LONG_MSG = 'That recording is too long to turn into one note. Split the session into shorter recordings.';

/** The refusal of a call recording (consent or note) before mig_4.42.0 has run. */
const RECORDING_CALL_UPGRADE_MSG = 'This website needs its database upgrade (4.42.0) before a note from a call recording can be saved.';
/** The longest name of a call's sound source (call_source), as note_recordings keeps it. */
const RECORDING_CALL_SOURCE_CHARS = 60;

/** Whether the note_recordings table exists (mig_4.40.0): before the upgrade, notes show as before. */
function recording_ready(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try { db()->query('SELECT id FROM note_recordings LIMIT 0'); $ready = true; }
    catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; $ready = false; }
    return $ready;
}

/** Whether note_recordings has mode and call_source (mig_4.42.0): before the upgrade, a room recording is saved as in 4.40.0. */
function recording_mode_ready(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    if (!recording_ready()) return $ready = false;
    try { db()->query('SELECT mode, call_source FROM note_recordings LIMIT 0'); $ready = true; }
    catch (PDOException $e) { if ($e->getCode() !== '42S22') throw $e; $ready = false; }
    return $ready;
}

/** Whether staff may record sessions in the apps (AI assistant settings; off unless turned on). */
function recording_enabled(): bool {
    return (setting('recording_enabled') ?? '0') === '1' && recording_ready();
}

/** Whether the app says "This session is being recorded for case notes." when a recording starts (on by default). */
function recording_spoken_notice(): bool {
    return (setting('recording_spoken_notice') ?? '1') !== '0';
}

/** The settings the apps read (the me action's "recording"). calls (4.42.0): whether a call may be
 *  recorded (the database has mig_4.42.0); the Mac app offers only the room without it. */
function recording_app_settings(): array {
    return ['enabled' => recording_enabled(), 'spoken_notice' => recording_spoken_notice(), 'keep_days' => RECORDING_KEEP_DAYS, 'calls' => recording_mode_ready()];
}

/** A length in words: "1 hour 5 minutes", "45 minutes", "under a minute". */
function recording_duration_words(int $seconds): string {
    $h = intdiv($seconds, 3600); $m = intdiv($seconds % 3600, 60);
    if ($h === 0 && $m === 0) return 'under a minute';
    $parts = [];
    if ($h > 0) $parts[] = $h . ' hour' . ($h === 1 ? '' : 's');
    if ($m > 0) $parts[] = $m . ' minute' . ($m === 1 ? '' : 's');
    return implode(' ', $parts);
}

/** A length as the audit log writes it: "1 h 5 min". */
function recording_duration_short(int $seconds): string {
    return intdiv($seconds, 3600) . ' h ' . intdiv($seconds % 3600, 60) . ' min';
}

/**
 * The one line shown under a note drafted from a recording, on the website and (as
 * recording.summary) in the apps: "Drafted from a session recording made in the iPhone app on
 * Dec 8, 2026 (1 hour 5 minutes). Everyone on the session agreed to be recorded (confirmed by
 * Pat Lee at 2:05 PM). The recording stayed on that phone."
 */
function recording_summary(array $r): string {
    if (recording_row_mode($r) === 'call') return recording_call_summary($r);
    $recTs = strtotime((string)$r['recorded_at']);
    $conTs = strtotime((string)$r['consent_confirmed_at']);
    // The time alone when the agreement was confirmed on the day of the recording, else the date too.
    $when = $conTs !== false && $recTs !== false && date('Y-m-d', $conTs) === date('Y-m-d', $recTs) ? date('g:i A', $conTs) : fmt_datetime_words((string)$r['consent_confirmed_at']);
    $name = trim((string)($r['recorded_by_name'] ?? ''));
    return 'Drafted from a session recording made ' . recording_made_where((string)$r['app']) . ' on ' . fmt_date_words((string)$r['recorded_at'])
        . ' (' . recording_duration_words((int)$r['duration_seconds']) . '). Everyone on the session agreed to be recorded (confirmed by '
        . ($name !== '' ? $name : 'a staff member who has since left') . ' at ' . $when . '). ' . recording_stayed_words((string)$r['app']);
}

/** "in the Mac app", or "on the website" for a recording made in the website's recorder (4.47.0). */
function recording_made_where(string $app): string {
    return $app === 'website' ? 'on the website' : 'in the ' . $app;
}

/** Where the audio stayed: that phone, that Mac, or (4.47.0) the browser on that computer. */
function recording_stayed_words(string $app): string {
    if ($app === 'website') return 'The recording stayed in the browser on that computer.';
    return 'The recording stayed on that ' . ($app === 'Mac app' ? 'Mac' : 'phone') . '.';
}

/** A recording row's mode: "call", or "room" for every other value (a row from before mig_4.42.0 has none). */
function recording_row_mode(array $r): string {
    return ($r['mode'] ?? null) === 'call' ? 'call' : 'room';
}

/**
 * The line for a call (4.42.0): "Drafted from a recording of a call made in the Mac app on Dec 8,
 * 2026 (45 minutes), with the sound from zoom.us and the staff member's microphone. Everyone on
 * the call agreed to be recorded (confirmed by Pat Lee at 2:05 PM). The recording stayed on that Mac."
 */
function recording_call_summary(array $r): string {
    $recTs = strtotime((string)$r['recorded_at']);
    $conTs = strtotime((string)$r['consent_confirmed_at']);
    $when = $conTs !== false && $recTs !== false && date('Y-m-d', $conTs) === date('Y-m-d', $recTs) ? date('g:i A', $conTs) : fmt_datetime_words((string)$r['consent_confirmed_at']);
    $name = trim((string)($r['recorded_by_name'] ?? ''));
    $source = trim((string)($r['call_source'] ?? ''));
    return 'Drafted from a recording of a call made ' . recording_made_where((string)$r['app']) . ' on ' . fmt_date_words((string)$r['recorded_at'])
        . ' (' . recording_duration_words((int)$r['duration_seconds']) . '), with the sound from ' . ($source !== '' ? $source : 'the call') . ' and the staff member\'s microphone.'
        . ' Everyone on the call agreed to be recorded (confirmed by ' . ($name !== '' ? $name : 'a staff member who has since left') . ' at ' . $when . ').'
        . ' ' . recording_stayed_words((string)$r['app']);
}

/**
 * A recording's mode and call source as an app sent them (recording_consent's and ai_*'s top-level
 * values, or add_note's recording object): [mode, call_source, null] or [null, null, the refusal
 * naming the field]. A missing (or null) mode is "room", as every app before 4.42.0 records.
 * call_source is needed for a call and refused for a room recording; it is the plain name of the
 * app the call's sound came from: trimmed, 1 to 60 characters, with no line breaks or control characters.
 * $withSource false (ai_condense_transcript, ai_generate_note) reads the mode alone.
 */
function recording_mode_input(array $in, bool $withSource = true): array {
    $mode = $in['mode'] ?? null;
    if ($mode === null) $mode = 'room';
    if ($mode !== 'room' && $mode !== 'call') return [null, null, 'The recording mode (mode) must be "room" (the microphone in the room) or "call" (a call\'s sound with the microphone).'];
    if (!$withSource) return [$mode, null, null];
    $has = array_key_exists('call_source', $in) && $in['call_source'] !== null;
    if ($mode === 'room') {
        if ($has) return [null, null, 'The call\'s sound source (call_source) is sent only with a call recording (mode "call"). Leave it out for a recording in the room.'];
        return ['room', null, null];
    }
    if (!$has) return [null, null, 'The call\'s sound source (call_source) is needed for a call recording: the name of the app the call\'s sound came from, for example zoom.us.'];
    $src = $in['call_source'];
    if (!is_string($src) || !mb_check_encoding($src, 'UTF-8')) return [null, null, 'The call\'s sound source (call_source) must be text: the name of the app the call\'s sound came from.'];
    // Unicode white space too (a no-break or ideographic space), so a source of spaces alone is refused.
    $src = (string)preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $src);
    if (preg_match('/[\p{Cc}\p{Cf}\p{Co}\p{Cs}\p{Zl}\p{Zp}]/u', $src)) return [null, null, 'The call\'s sound source (call_source) must be plain text, without line breaks or control characters.'];
    $len = mb_strlen($src);
    if ($len < 1 || $len > RECORDING_CALL_SOURCE_CHARS) return [null, null, 'The call\'s sound source (call_source) must be 1 to ' . RECORDING_CALL_SOURCE_CHARS . ' characters.'];
    return ['call', $src, null];
}

/** What recording_consent's audit entry adds for a call (4.42.0): " (a call, sound from zoom.us)"; nothing for the room. */
function recording_call_words(string $mode, ?string $source): string {
    return $mode === 'call' ? ' (a call, sound from ' . (string)$source . ')' : '';
}

/** Who agreed, in recording_consent's audit entry: "everyone on the call" for a call (4.42.0), as before for the room. */
function recording_consent_who(string $mode): string {
    return $mode === 'call' ? 'everyone on the call' : 'everyone on the session';
}

/**
 * What the AI is told about a call's transcript (4.42.0; added to the condensing and the note
 * generator's instructions in call mode only, so a room recording's are as before).
 */
function recording_call_prompt_rule(): string {
    return 'The transcript is labelled: lines from the staff member\'s microphone start "Staff member:" and lines from the call\'s sound start "Others on the call:". '
        . '"Others on the call" may include a remote screen reader\'s speech (for example during Remote Incident Manager support): that speech describes the other computer\'s screen and is not something the client said, so use it only as context for what was being worked on.';
}

/** The recording rows of these notes, by note id, each with recorded_by_name. Empty before the upgrade. */
function recordings_for_notes(array $noteIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $noteIds))));
    if (!$ids || !recording_ready()) return [];
    $q = db()->prepare('SELECT r.*, u.name AS recorded_by_name FROM note_recordings r LEFT JOIN users u ON u.id = r.recorded_by
        WHERE r.note_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $q->execute($ids);
    $out = [];
    foreach ($q->fetchAll() as $r) $out[(int)$r['note_id']] = $r;
    return $out;
}

/** A note's recording as the apps read it (null when the note was not drafted from one). */
function recording_api(?array $r): ?array {
    if ($r === null) return null;
    return ['recorded_at' => (string)$r['recorded_at'], 'duration_seconds' => (int)$r['duration_seconds'],
        'consent_confirmed_at' => (string)$r['consent_confirmed_at'], 'spoken_notice' => (int)$r['spoken_notice'] === 1,
        'app' => (string)$r['app'], 'recorded_by_name' => $r['recorded_by_name'] !== null ? (string)$r['recorded_by_name'] : null,
        'summary' => recording_summary($r),
        // 4.42.0: "room" (also for a row from before the upgrade) or "call", and the call's sound source (null for the room).
        'mode' => recording_row_mode($r), 'call_source' => recording_row_mode($r) === 'call' && ($r['call_source'] ?? null) !== null ? (string)$r['call_source'] : null];
}

/** The summary line as the website shows it under a note's heading ('' for a note without a recording). */
function recording_line_html(?array $r): string {
    return $r === null ? '' : '<p class="note-recording">' . h(recording_summary($r)) . '</p>';
}

/** A "YYYY-MM-DD HH:MM:SS" time in the site's time zone, or null when it is not one. */
function recording_time(mixed $v): ?int {
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) return null;
    $d = DateTime::createFromFormat('!Y-m-d H:i:s', $v);
    if ($d === false || $d->format('Y-m-d H:i:s') !== $v) return null;
    return $d->getTimestamp();
}

/**
 * add_note's recording object, checked: [values, null] or [null, the refusal naming the field].
 * recorded_at and consent_confirmed_at are local times in the site's time zone.
 */
function recording_input(mixed $raw): array {
    if (!is_array($raw) || array_is_list($raw)) return [null, 'The recording details (recording) must be an object with recorded_at, duration_seconds, consent_confirmed_at and spoken_notice.'];
    $fmt = ' written YYYY-MM-DD HH:MM:SS in the website\'s time zone';
    $rec = recording_time($raw['recorded_at'] ?? null);
    if ($rec === null) return [null, 'The recording time (recorded_at) must be a date and time' . $fmt . '.'];
    if ($rec > time() + 300) return [null, 'The recording time (recorded_at) is in the future. Check the ' . app_device_word() . '\'s date and time.'];
    // Kept on the phone for RECORDING_KEEP_DAYS days, and a note may then wait in the offline queue for up to 30 more.
    if ($rec < time() - (RECORDING_KEEP_DAYS + 31) * 86400) return [null, 'The recording time (recorded_at) is more than ' . (RECORDING_KEEP_DAYS + 31) . ' days ago: recordings are kept on the ' . app_device_word() . ' for ' . RECORDING_KEEP_DAYS . ' days.'];
    $dur = $raw['duration_seconds'] ?? null;
    if (is_float($dur) && floor($dur) === $dur) $dur = (int)$dur;
    if (!is_int($dur) || $dur < 1 || $dur > RECORDING_MAX_SECONDS) return [null, 'The recording length (duration_seconds) must be a whole number of seconds from 1 to ' . RECORDING_MAX_SECONDS . ' (6 hours).'];
    $con = recording_time($raw['consent_confirmed_at'] ?? null);
    if ($con === null) return [null, 'The time everyone\'s agreement was confirmed (consent_confirmed_at) must be a date and time' . $fmt . '.'];
    if ($con > $rec + 60) return [null, 'The time everyone\'s agreement was confirmed (consent_confirmed_at) must be before the recording started (recorded_at), or within a minute of it.'];
    if ($con < $rec - 12 * 3600) return [null, 'The time everyone\'s agreement was confirmed (consent_confirmed_at) is more than 12 hours before the recording started (recorded_at). Confirm again when you start recording.'];
    $spoken = $raw['spoken_notice'] ?? null;
    if (!is_bool($spoken)) return [null, 'Whether the recording notice was spoken (spoken_notice) must be true or false.'];
    // 4.42.0: a call recorded in the Mac app; no mode (the iPhone app) is the room.
    [$mode, $source, $modeErr] = recording_mode_input($raw);
    if ($modeErr !== null) return [null, $modeErr];
    return [['recorded_at' => date('Y-m-d H:i:s', $rec), 'duration_seconds' => $dur, 'consent_confirmed_at' => date('Y-m-d H:i:s', $con), 'spoken_notice' => $spoken,
        'mode' => $mode, 'call_source' => $source], null];
}

/** Save a note's recording row (inside the note's transaction) and audit it on the client. */
function recording_save(int $noteId, int $clientId, array $v, int $userId, string $app): void {
    $mode = ($v['mode'] ?? 'room') === 'call' ? 'call' : 'room';
    if (!recording_mode_ready()) {
        // Before mig_4.42.0 (add_note refuses a call until then): the row as 4.40.0 saved it.
        db()->prepare('INSERT INTO note_recordings (note_id, recorded_by, app, recorded_at, duration_seconds, consent_confirmed_at, spoken_notice) VALUES (?,?,?,?,?,?,?)')
            ->execute([$noteId, $userId, mb_substr($app, 0, 60), $v['recorded_at'], $v['duration_seconds'], $v['consent_confirmed_at'], $v['spoken_notice'] ? 1 : 0]);
        $mode = 'room';
    } else db()->prepare('INSERT INTO note_recordings (note_id, recorded_by, app, recorded_at, duration_seconds, consent_confirmed_at, spoken_notice, mode, call_source) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$noteId, $userId, mb_substr($app, 0, 60), $v['recorded_at'], $v['duration_seconds'], $v['consent_confirmed_at'], $v['spoken_notice'] ? 1 : 0,
            $mode, $mode === 'call' ? (string)$v['call_source'] : null]);
    if ($mode === 'call') {
        // The consent time comes before the source, and the source is cut if need be, so the whole
        // line fits the audit log's 255 characters and the confirmed time is never lost.
        $head = 'Case note drafted from a recording of a call made ' . recording_made_where($app) . ' on ' . fmt_date($v['recorded_at'])
            . ' (' . recording_duration_short((int)$v['duration_seconds']) . '). Everyone on the call agreed to be recorded (confirmed ' . fmt_datetime($v['consent_confirmed_at']) . '). Sound from ';
        $tail = ' and the staff member\'s microphone.';
        $source = (string)$v['call_source'];
        $room = 255 - mb_strlen($head) - mb_strlen($tail);
        if (mb_strlen($source) > $room) $source = rtrim(mb_substr($source, 0, max(1, $room - 1))) . "\u{2026}";
        audit($userId, 'note.recording', 'client', $clientId, $head . $source . $tail);
        return;
    }
    audit($userId, 'note.recording', 'client', $clientId, 'Case note drafted from a session recording made ' . recording_made_where($app) . ' on ' . fmt_date($v['recorded_at'])
        . ' (' . recording_duration_short((int)$v['duration_seconds']) . '). Everyone on the session agreed to be recorded (confirmed ' . fmt_datetime($v['consent_confirmed_at']) . ').');
}

/**
 * One part of a long transcript condensed (ai_condense_transcript; the app cuts the transcript and
 * sends the parts one after another): one AI call through ai_run, so the client's identifiers are
 * redacted as the note generator redacts them, asked to stay within its share of the 18,000
 * characters the joined parts may take. A reply over its share is sent back once to be made
 * shorter; if it is still too long it is cut (recording_fit_budget) and 'shortened' is true, so the
 * person is told. The second call is left out, and the part cut, when it could cost the rest of the
 * recording: too few AI calls left for the parts still to come and the note, or a first call so slow
 * that the app would stop waiting. Returns ['ok', 'text', 'error', 'shortened'].
 */
function recording_condense_part(string $part, int $n, int $of, ?array $client, int $userId, string $mode = 'room'): array {
    $budget = intdiv(RECORDING_PART_CHARS, max(1, $of));
    $sys = 'This is part ' . $n . ' of ' . $of . ' of a transcript of a session between a staff member and a client of an assistive technology and vocational rehabilitation service. '
        . ($mode === 'call' ? recording_call_prompt_rule() . ' ' : '')
        . 'Write down every fact, skill practised, problem, decision, plan and follow-up in plain sentences. Leave out small talk. Do not add anything that was not said. '
        . 'Use at most ' . $budget . ' characters.' . ai_neutral_rule() . ai_plain_text_rule();
    // About 4 characters a token, with room to finish the last sentence.
    $tokens = (int)max(400, min(4096, ceil($budget / 4 * 1.25) + 200));
    $started = microtime(true);
    $res = ai_run('draft', $sys, $part, $tokens, $client, $userId);
    if (!$res['ok']) return ['ok' => false, 'text' => '', 'error' => (string)$res['error'], 'shortened' => false];
    if (!empty($res['truncated'])) return ['ok' => false, 'text' => '', 'error' => 'Part ' . $n . ' of the recording could not be condensed in full. Try again.', 'shortened' => false];
    $text = trim((string)$res['text']);
    // Still to come: this second call, the other parts, and the note (which may take two).
    if (mb_strlen($text) > $budget && microtime(true) - $started < RECORDING_SHORTEN_WITHIN && ai_calls_left($userId) >= 1 + ($of - $n) + 2) {
        $again = ai_run('draft', 'The text is part ' . $n . ' of ' . $of . ' of the notes of a session between a staff member and a client. It has ' . mb_strlen($text) . ' characters and is too long. '
            . 'Write it again in at most ' . $budget . ' characters. Keep every fact, problem, decision, plan and follow-up: use shorter sentences, and leave out repetition and wording. Do not add anything.' . ai_neutral_rule() . ai_plain_text_rule(),
            $text, $tokens, $client, $userId);
        $shorter = trim((string)($again['text'] ?? ''));
        // A failed or cut-off second reply is not used: the first one is whole.
        if (!empty($again['ok']) && empty($again['truncated']) && $shorter !== '' && mb_strlen($shorter) < mb_strlen($text)) $text = $shorter;
    }
    return ['ok' => true, 'text' => recording_fit_budget($text, $budget), 'error' => '', 'shortened' => mb_strlen($text) > $budget];
}
/** A first reply slower than this, in seconds, is not sent back to be shortened: the apps wait 100 seconds for both, and the second has less to read. */
const RECORDING_SHORTEN_WITHIN = 25;

/**
 * The AI does not always keep to the length it is asked for, also when asked again, so a condensed
 * part is then cut to its budget: at the last sentence end inside the budget, else at the last space, else at the budget
 * itself. So the joined parts never pass 18,000 characters (plus the app's separators).
 */
function recording_fit_budget(string $text, int $budget): string {
    if ($budget < 1) return '';
    if (mb_strlen($text) <= $budget) return $text;
    $cut = mb_substr($text, 0, $budget);
    $end = -1;
    if (preg_match_all('/[.!?]["\')\x{201D}\x{2019}]?(?=\s|$)/u', $cut, $m, PREG_OFFSET_CAPTURE)) {
        $last = end($m[0]);
        $end = mb_strlen(substr($cut, 0, $last[1] + strlen($last[0])));
    }
    if ($end > 0) return rtrim(mb_substr($cut, 0, $end));
    $sp = mb_strrpos($cut, ' ');
    if ($sp !== false && $sp > 0) return rtrim(mb_substr($cut, 0, $sp));
    return $cut;
}
