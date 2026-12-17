<?php
// Recording on the website (4.47.0). The recorder is record.php with assets/recorder*.js: it
// records in Chrome or Edge (the room's microphone, or a call's sound together with the
// microphone), keeps the audio encrypted in that browser for RECORDING_KEEP_DAYS days, and turns
// it into text in the browser with the speech files this site serves (inc/speech_files.php).
// As in the apps, the audio never reaches this server: it gets the staff member's confirmation
// that everyone agreed (recording_web.php), the text to condense and draft from, and the
// recording's details with the note (client.php).

/** The name kept with a note's recording made on the website (note_recordings.app). */
const RECORDING_WEB_APP = 'website';
/** Text longer than this is condensed part by part before the note is drafted, as the apps do. */
const RECORDING_WEB_CONDENSE_OVER = 20000;

/** Whether the website's recorder is offered: recording is on, the database is ready, the speech files
 *  are installed, and the AI that drafts the note from the text is on (without it a recording leads nowhere). */
function recording_web_offered(): bool {
    return recording_enabled() && recording_ready() && speech_ready() && ai_enabled();
}

/** Why the recorder is not offered, in words for the page, or null when it is. */
function recording_web_blocked_words(bool $admin): ?string {
    if (!recording_ready()) return 'This website needs its database upgrade (4.40.0) before sessions can be recorded.';
    if (!recording_enabled()) return RECORDING_OFF_MSG;
    if (!speech_ready()) return 'Recording on the website needs the speech files, which are not installed yet. '
        . ($admin ? 'Install them in Administration, AI assistant, Speech files for recording on the website.' : 'An administrator can install them in AI assistant settings.');
    if (!ai_enabled()) return 'Recording on the website needs the AI assistant, which drafts the note from the recording\'s text and is turned off. '
        . ($admin ? 'Turn it on in Administration, AI assistant.' : 'An administrator can turn it on in AI assistant settings.');
    return null;
}

/** The client with this id if this staff member may open it (the caseload rule of client.php), else null. */
function recording_web_client(int $clientId, array $user): ?array {
    if ($clientId <= 0) return null;
    $q = db()->prepare('SELECT * FROM clients WHERE id = ?');
    $q->execute([$clientId]);
    $client = $q->fetch() ?: null;
    if ($client === null) return null;
    if (caseload_scoped() && (int)($client['assigned_to'] ?? 0) !== (int)$user['id']) return null;
    return $client;
}

/** A track or scheduled session id that belongs to this client, or the refusal: [id or 0, error or null]. */
function recording_web_owned(string $table, mixed $raw, int $clientId, string $what): array {
    $id = is_int($raw) ? $raw : (is_string($raw) && ctype_digit($raw) ? (int)$raw : 0);
    if ($id <= 0) return [0, null];
    $q = db()->prepare('SELECT client_id FROM ' . ($table === 'scheduled_sessions' ? 'scheduled_sessions' : 'training_tracks') . ' WHERE id = ?');
    $q->execute([$id]);
    $owner = $q->fetchColumn();
    if ($owner === false) return [0, 'That ' . $what . ' was not found.'];
    if ((int)$owner !== $clientId) return [0, 'That ' . $what . ' belongs to a different client.'];
    return [$id, null];
}

/**
 * recording_web.php, action "consent": sent when a recording starts on the website. The staff
 * member confirmed that everyone agreed to be recorded; one audit row. Returns [status, reply].
 * confirmed_at is this server's time, which the recorder also uses as the recording's start.
 */
function recording_web_consent(array $in, array $user): array {
    if (($why = recording_web_blocked_words(false)) !== null) return [422, ['ok' => false, 'error' => $why]];
    $client = recording_web_client((int)($in['client_id'] ?? 0), $user);
    if ($client === null) return [404, ['ok' => false, 'error' => 'That client was not found, or is not on your caseload.']];
    $cid = (int)$client['id'];
    [, $tErr] = recording_web_owned('training_tracks', $in['track_id'] ?? 0, $cid, 'training track');
    if ($tErr !== null) return [422, ['ok' => false, 'error' => $tErr]];
    [, $sErr] = recording_web_owned('scheduled_sessions', $in['session_id'] ?? 0, $cid, 'session');
    if ($sErr !== null) return [422, ['ok' => false, 'error' => $sErr]];
    [$mode, $source, $modeErr] = recording_mode_input($in);
    if ($modeErr !== null) return [422, ['ok' => false, 'error' => $modeErr, 'field' => 'call_source']];
    if ($mode === 'call' && !recording_mode_ready()) return [422, ['ok' => false, 'error' => RECORDING_CALL_UPGRADE_MSG]];
    audit((int)$user['id'], 'recording.consent', 'client', $cid, 'Recording started on the website; the staff member confirmed ' . recording_consent_who($mode)
        . ' agreed to be recorded' . recording_call_words($mode, $source) . '.');
    return [200, ['ok' => true, 'confirmed_at' => date('Y-m-d H:i:s')]];
}

/**
 * recording_web.php, action "condense": one part of a long transcript, condensed by the AI as the
 * apps' ai_condense_transcript does (the client's identifiers redacted). Returns [status, reply];
 * the reply's shortened says whether the part had to be cut to fit (recording_condense_part).
 */
function recording_web_condense(array $in, array $user): array {
    if (!ai_feature_enabled('draft')) return [422, ['ok' => false, 'error' => 'That AI feature is turned off.']];
    $client = recording_web_client((int)($in['client_id'] ?? 0), $user);
    if ($client === null) return [404, ['ok' => false, 'error' => 'That client was not found, or is not on your caseload.']];
    $parts = $in['parts'] ?? null; $part = $in['part'] ?? null;
    if (!is_int($parts) || $parts < 1) return [422, ['ok' => false, 'error' => 'The number of parts must be a whole number from 1 to ' . RECORDING_MAX_PARTS . '.']];
    if ($parts > RECORDING_MAX_PARTS) return [422, ['ok' => false, 'error' => RECORDING_TOO_LONG_MSG]];
    if (!is_int($part) || $part < 1 || $part > $parts) return [422, ['ok' => false, 'error' => 'The part number must be a whole number from 1 to ' . $parts . '.']];
    $text = is_string($in['text'] ?? null) ? trim($in['text']) : '';
    if ($text === '') return [422, ['ok' => false, 'error' => 'That part of the recording has no text.']];
    if (mb_strlen($text) > RECORDING_PART_CHARS) return [422, ['ok' => false, 'error' => 'That part of the recording is too long (maximum ' . number_format(RECORDING_PART_CHARS) . ' characters).']];
    [$mode, , $modeErr] = recording_mode_input($in, false);
    if ($modeErr !== null) return [422, ['ok' => false, 'error' => $modeErr]];
    $res = recording_condense_part($text, $part, $parts, $client, (int)$user['id'], $mode);
    audit((int)$user['id'], 'ai.draft', 'client', (int)$client['id'], ($mode === 'call' ? 'recording of a call' : 'session recording') . ' condensed, part ' . $part . ' of ' . $parts . ' (website)');
    if (!$res['ok']) return [502, ['ok' => false, 'error' => $res['error'] !== '' ? $res['error'] : 'That part of the recording could not be condensed.']];
    return [200, ['ok' => true, 'text' => $res['text'], 'shortened' => $res['shortened']]];
}

/**
 * The recording's details as the note form carries them (hidden fields rec_at, rec_seconds,
 * rec_consent, rec_spoken, rec_mode, rec_source, rec_id), in the shape recording_input() checks;
 * null when the form carries none. rec_id is the recording's id in the browser's own store (a
 * UUID): it is only handed back to that browser so it can mark the recording as written up.
 */
function recording_web_posted(array $post): ?array {
    $s = fn(string $k): string => is_string($post[$k] ?? null) ? trim($post[$k]) : '';
    if ($s('rec_at') === '' && $s('rec_seconds') === '' && $s('rec_consent') === '') return null;
    $raw = ['recorded_at' => $s('rec_at'), 'duration_seconds' => ctype_digit($s('rec_seconds')) ? (int)$s('rec_seconds') : null,
        'consent_confirmed_at' => $s('rec_consent'), 'spoken_notice' => $s('rec_spoken') === '1', 'mode' => $s('rec_mode') === 'call' ? 'call' : 'room'];
    if ($raw['mode'] === 'call') $raw['call_source'] = $s('rec_source');
    $raw['local_id'] = preg_match('/^[0-9a-fA-F-]{36}$/D', $s('rec_id')) ? strtolower($s('rec_id')) : '';
    return $raw;
}

/** The hidden fields that carry those details through the note form (from what was posted or kept). */
function recording_web_fields_html(?array $raw): string {
    if ($raw === null) return '';
    $f = ['rec_at' => (string)$raw['recorded_at'], 'rec_seconds' => (string)(int)$raw['duration_seconds'], 'rec_consent' => (string)$raw['consent_confirmed_at'],
        'rec_spoken' => !empty($raw['spoken_notice']) ? '1' : '0', 'rec_mode' => (string)$raw['mode'], 'rec_source' => (string)($raw['call_source'] ?? ''), 'rec_id' => (string)($raw['local_id'] ?? '')];
    $out = '';
    foreach ($f as $k => $v) $out .= '<input type="hidden" name="' . $k . '" value="' . h($v) . '">';
    return $out;
}

/** "Recorded on the website on December 10, 2026 (45 minutes)": the line the note form shows above the drafted note. */
function recording_web_form_words(array $raw): string {
    $ts = strtotime((string)$raw['recorded_at']);
    return 'This note is being drafted from a ' . (($raw['mode'] ?? 'room') === 'call' ? 'recording of a call' : 'session recording') . ' made on the website'
        . ($ts !== false ? ' on ' . fmt_date_words(date('Y-m-d H:i:s', $ts)) : '') . ' (' . recording_duration_words((int)$raw['duration_seconds']) . '). '
        . 'The text of the recording is not saved in the note; it stays with the recording in the browser it was made in.';
}

/** Said once with a note drafted from a recording some condensed part of which had to be cut to fit. */
const RECORDING_SHORTENED_MSG = 'Part of this long recording was shortened to fit. Check the note against the recording\'s text.';

/** Where the recorder page is for this client (and track or session), for links on the note forms. */
function recording_web_url(int $clientId, int $trackId = 0, int $sessionId = 0): string {
    return 'record.php?client=' . $clientId . ($trackId > 0 ? '&track=' . $trackId : '') . ($sessionId > 0 ? '&session=' . $sessionId : '');
}

/**
 * The recorder's markup (record.php prints it; the browser test builds its page from it, so the
 * script is tested against the real elements). $ctx: client_id, client_name, track_id,
 * track_title, session_id, calls (whether a call may be recorded), spoken_notice, note_action
 * (where Write the note posts), csrf_html. With client_id 0 only the list of recordings is shown.
 */
function recorder_markup(array $ctx): string {
    $cid = (int)($ctx['client_id'] ?? 0);
    $name = (string)($ctx['client_name'] ?? '');
    $calls = !empty($ctx['calls']);
    $notice = !empty($ctx['spoken_notice']);
    $days = RECORDING_KEEP_DAYS;
    $cfg = ['clientId' => $cid, 'clientName' => $name, 'trackId' => (int)($ctx['track_id'] ?? 0), 'trackTitle' => (string)($ctx['track_title'] ?? ''),
        'sessionId' => (int)($ctx['session_id'] ?? 0), 'userId' => (int)($ctx['user_id'] ?? 0), 'calls' => $calls, 'spokenNotice' => $notice,
        'keepDays' => $days, 'maxSeconds' => RECORDING_MAX_SECONDS, 'condenseOver' => RECORDING_WEB_CONDENSE_OVER, 'partChars' => RECORDING_PART_CHARS,
        'maxParts' => RECORDING_MAX_PARTS, 'textLimit' => RECORDING_TEXT_LIMIT, 'model' => SPEECH_MODEL_ID, 'version' => APP_VERSION,
        'tooLong' => RECORDING_TOO_LONG_MSG, 'offered' => !array_key_exists('offered', $ctx) || !empty($ctx['offered'])];
    $h = '<div id="recorder" data-config="' . h((string)json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '">';
    $h .= '<p id="rec-outcome" class="alert alert-info" hidden></p>';
    $h .= '<p id="rec-unsupported" class="alert alert-error" hidden>Recording needs a current version of Chrome or Microsoft Edge on a computer. This browser cannot record, or cannot keep a recording safely.</p>';
    if ($cid > 0) {
        $h .= '<section class="card" id="rec-setup" aria-labelledby="rec-setup-h">'
            . '<h2 id="rec-setup-h" tabindex="-1">Before you record</h2>'
            . '<div id="rec-errors" class="alert alert-error" tabindex="-1" hidden></div>'
            . '<p>Speech is turned into text on this computer, in this browser. The audio is never sent to the website or to the AI: it is kept in this browser, encrypted, for ' . $days . ' days and then deleted. Choosing Sign out deletes it sooner. One recording can be up to 6 hours long; it stops by itself then and is kept. If you use a screen reader, wear headphones so its speech is not recorded by the microphone. A wired or USB headset is best: using a Bluetooth headset\'s own microphone lowers the quality of everything you hear in it.</p>'
            . '<p id="rec-storage" hidden>This browser has not agreed to keep recordings if the computer\'s disk gets full, so it may delete them before the ' . $days . ' days are up. Write each note soon after the session.</p>'
            . '<form id="rec-form" class="stacked" novalidate>';
        if ($calls) {
            $h .= '<fieldset><legend>What to record</legend>'
                . '<div class="field"><label><input type="radio" name="rec_mode" value="room" checked> This room, with this computer\'s microphone</label></div>'
                . '<div class="field"><label><input type="radio" name="rec_mode" value="call"> A call on this computer, together with my microphone (Zoom, Teams, FaceTime, Remote Incident Manager or another program)</label></div>'
                . '</fieldset>'
                . '<div id="rec-call-fields" hidden>'
                . '<div class="field"><label for="rec-source">Program the call is in <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span><span class="hint"> For example Zoom. It is written on the note.</span></label>'
                . '<input type="text" id="rec-source" name="rec_source" maxlength="' . RECORDING_CALL_SOURCE_CHARS . '" autocomplete="off" aria-describedby="rec-source-err"><p class="field-error" id="rec-source-err" hidden></p></div>'
                . '<p id="rec-call-how">When you choose the button, the browser asks what to share. Choose Entire Screen, or the window the call is in; turn on the choice named Also share system audio (it may be named Also share app audio or Also share tab audio); then choose Share. Only the sound is recorded, never the picture. You keep hearing the call. Your own screen reader\'s speech may be recorded with the call\'s sound unless you share only the call\'s window.</p>'
                . '</div>';
        } else {
            $h .= '<input type="hidden" name="rec_mode" value="room">';
        }
        // Plain names, and nothing is said as the choice changes. The browser names the microphones once it has been allowed to use one.
        $h .= '<div class="field"><label for="rec-mic">Microphone <span class="hint">More are listed once this browser has been allowed to use a microphone.</span></label>'
            . '<select id="rec-mic" autocomplete="off" aria-describedby="rec-mic-err"><option value="">The computer\'s default microphone</option></select><p class="field-error" id="rec-mic-err" hidden></p></div>';
        $h .= '<p id="rec-notice">' . ($notice
                ? 'When you choose the button, this computer says: “This session is being recorded for case notes.” Then the recording starts.'
                : 'Before you choose the button, say: “This session is being recorded for case notes.”') . '</p>'
            . '<button type="button" id="rec-start" class="btn btn-primary">Everyone agreed, record</button>'
            . '</form></section>';
        $h .= '<section class="card" id="rec-live" aria-labelledby="rec-live-h" hidden>'
            . '<h2 id="rec-live-h" tabindex="-1">Recording ' . h($name) . '</h2>'
            . '<p id="rec-state">Starting…</p>'
            . '<p id="rec-time">Time recorded: under a minute.</p>'
            . '<p id="rec-notice-missed" class="alert alert-info" hidden></p>'
            . '<p id="rec-mic-name" hidden></p>'
            . '<p id="rec-mic-state" class="alert alert-info" hidden></p>'
            . '<p id="rec-call-state" hidden></p>'
            . '<p class="btn-row"><button type="button" id="rec-pause" class="btn btn-secondary">Pause</button> '
            . '<button type="button" id="rec-stop" class="btn btn-primary">Stop and keep the recording</button> '
            . '<button type="button" id="rec-call-retry" class="btn btn-secondary" hidden>Choose the call\'s sound again</button></p>'
            . '</section>';
        $h .= '<section class="card" id="rec-text" aria-labelledby="rec-text-h" hidden>'
            . '<h2 id="rec-text-h" tabindex="-1">Turn the recording into text</h2>'
            . '<p id="rec-ended-why" class="alert alert-info" hidden></p>'
            . '<p id="rec-text-state"></p>'
            . '<p class="btn-row"><button type="button" id="rec-text-start" class="btn btn-primary" hidden>Turn the recording into text</button> '
            . '<button type="button" id="rec-text-stop" class="btn btn-secondary" hidden>Stop turning it into text</button></p>'
            . '<div class="field" id="rec-transcript-field" hidden><label for="rec-transcript">Text of the recording <span class="hint">Made on this computer; it may contain mistakes. It is not saved in the note.</span></label>'
            . '<textarea id="rec-transcript" rows="10" readonly autocomplete="off"></textarea></div>'
            . '<form method="post" action="' . h((string)($ctx['note_action'] ?? '')) . '" id="rec-note-form" autocomplete="off">' . (string)($ctx['csrf_html'] ?? '')
            . '<input type="hidden" name="ai_do" value="generate"><input type="hidden" name="from_recording" value="1"><input type="hidden" name="body" value="">'
            . '<input type="hidden" name="track_id" value="' . (int)($ctx['track_id'] ?? 0) . '">'
            . ((int)($ctx['session_id'] ?? 0) > 0 ? '<input type="hidden" name="session_id" value="' . (int)$ctx['session_id'] . '">' : '')
            . recording_web_fields_html(['recorded_at' => '', 'duration_seconds' => 0, 'consent_confirmed_at' => '', 'spoken_notice' => false, 'mode' => 'room', 'call_source' => '', 'local_id' => ''])
            . '<input type="hidden" name="rec_shortened" value="0">'
            . '<button type="submit" id="rec-write" class="btn btn-primary" hidden>Write the note</button></form>'
            . '</section>';
    }
    $h .= '<section class="card" id="rec-list" aria-labelledby="rec-list-h">'
        . '<h2 id="rec-list-h" tabindex="-1">Recordings in this browser</h2>'
        . '<p id="rec-list-state">Looking for recordings…</p>'
        . '<ul id="rec-items" class="plain-list"></ul>'
        . '<div id="rec-player" hidden><h3 id="rec-player-h" tabindex="-1"></h3><audio id="rec-audio" controls aria-labelledby="rec-player-h"></audio>'
        . '<p class="btn-row"><button type="button" id="rec-prev-part" class="btn btn-secondary">Previous part</button> <button type="button" id="rec-next-part" class="btn btn-secondary">Next part</button> <button type="button" id="rec-close-player" class="btn btn-secondary">Close the player</button></p></div>'
        . '</section>'
        . '<div id="rec-status" class="visually-hidden" role="status" aria-live="polite"></div>'
        . '</div>';
    return $h;
}
