<?php
/**
 * Session recordings made in the iPhone app and turned into case notes (4.40.0). The Mac app
 * (4.41.0) does not record yet; its wording is here for when it does (4.42.0).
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

/** Whether the note_recordings table exists (mig_4.40.0): before the upgrade, notes show as before. */
function recording_ready(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try { db()->query('SELECT id FROM note_recordings LIMIT 0'); $ready = true; }
    catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; $ready = false; }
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

/** The settings the apps read (the me action's "recording"). */
function recording_app_settings(): array {
    return ['enabled' => recording_enabled(), 'spoken_notice' => recording_spoken_notice(), 'keep_days' => RECORDING_KEEP_DAYS];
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
    $recTs = strtotime((string)$r['recorded_at']);
    $conTs = strtotime((string)$r['consent_confirmed_at']);
    // The time alone when the agreement was confirmed on the day of the recording, else the date too.
    $when = $conTs !== false && $recTs !== false && date('Y-m-d', $conTs) === date('Y-m-d', $recTs) ? date('g:i A', $conTs) : fmt_datetime((string)$r['consent_confirmed_at']);
    $name = trim((string)($r['recorded_by_name'] ?? ''));
    return 'Drafted from a session recording made in the ' . (string)$r['app'] . ' on ' . fmt_date((string)$r['recorded_at'])
        . ' (' . recording_duration_words((int)$r['duration_seconds']) . '). Everyone on the session agreed to be recorded (confirmed by '
        . ($name !== '' ? $name : 'a staff member who has since left') . ' at ' . $when . '). The recording stayed on that ' . ((string)$r['app'] === 'Mac app' ? 'Mac' : 'phone') . '.';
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
        'summary' => recording_summary($r)];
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
    return [['recorded_at' => date('Y-m-d H:i:s', $rec), 'duration_seconds' => $dur, 'consent_confirmed_at' => date('Y-m-d H:i:s', $con), 'spoken_notice' => $spoken], null];
}

/** Save a note's recording row (inside the note's transaction) and audit it on the client. */
function recording_save(int $noteId, int $clientId, array $v, int $userId, string $app): void {
    db()->prepare('INSERT INTO note_recordings (note_id, recorded_by, app, recorded_at, duration_seconds, consent_confirmed_at, spoken_notice) VALUES (?,?,?,?,?,?,?)')
        ->execute([$noteId, $userId, mb_substr($app, 0, 60), $v['recorded_at'], $v['duration_seconds'], $v['consent_confirmed_at'], $v['spoken_notice'] ? 1 : 0]);
    audit($userId, 'note.recording', 'client', $clientId, 'Case note drafted from a session recording made in the ' . $app . ' on ' . fmt_date($v['recorded_at'])
        . ' (' . recording_duration_short((int)$v['duration_seconds']) . '). Everyone on the session agreed to be recorded (confirmed ' . fmt_datetime($v['consent_confirmed_at']) . ').');
}

/**
 * One part of a long transcript condensed (ai_condense_transcript; the app cuts the transcript and
 * sends the parts one after another): one AI call through ai_run, so the client's identifiers are
 * redacted as the note generator redacts them, asked to stay within its share of the 18,000
 * characters the joined parts may take. Returns ['ok', 'text', 'error'].
 */
function recording_condense_part(string $part, int $n, int $of, ?array $client, int $userId): array {
    $budget = intdiv(RECORDING_PART_CHARS, max(1, $of));
    $sys = 'This is part ' . $n . ' of ' . $of . ' of a transcript of a session between a staff member and a client of an assistive technology and vocational rehabilitation service. '
        . 'Write down every fact, skill practised, problem, decision, plan and follow-up in plain sentences. Leave out small talk. Do not add anything that was not said. '
        . 'Use at most ' . $budget . ' characters.' . ai_plain_text_rule();
    // About 4 characters a token, with room to finish the last sentence.
    $res = ai_run('draft', $sys, $part, (int)max(400, min(4096, ceil($budget / 4 * 1.25) + 200)), $client, $userId);
    if (!$res['ok']) return ['ok' => false, 'text' => '', 'error' => (string)$res['error']];
    if (!empty($res['truncated'])) return ['ok' => false, 'text' => '', 'error' => 'Part ' . $n . ' of the recording could not be condensed in full. Try again.'];
    return ['ok' => true, 'text' => recording_fit_budget(trim((string)$res['text']), $budget), 'error' => ''];
}

/**
 * The AI does not always keep to the length it is asked for, so a condensed part is cut to its
 * budget: at the last sentence end inside the budget, else at the last space, else at the budget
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
