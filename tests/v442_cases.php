<?php
// Included by full_schema.php after v441_cases.php, against its synthetic database only:
// 4.42.0, the Mac app records calls (Zoom, FaceTime, Teams, Remote Incident Manager, any app's
// sound) together with the microphone, and sessions in the room (plan-4420 S1-S6, the server
// parts). A recording's mode is "room" or "call"; a call names its sound source (call_source).
// The iPhone app sends no mode, which must stay exactly as before (the room). Every request goes
// through api.php's own input parsing, with its HTTP status; the website's pages are rendered as
// the full_schema harness renders them. The AI provider is never called: its transport is
// substituted (as v440 does) by one that answers from a queue and keeps every request it was
// sent, so the instructions the AI is given can be compared. Synthetic people only; every
// setting, group and the temporary core this file changes are put back at its end.
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$settings442 = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin442 = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
$db->exec("DELETE FROM login_attempts");
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
$adminName442 = (string)$db->query('SELECT name FROM users WHERE id=1')->fetchColumn();
$auditFrom442 = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$audits442 = fn(string $action, string $like = '%'): int => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom442 . ' AND action=' . $db->quote($action) . ' AND detail LIKE ' . $db->quote($like))->fetchColumn();
$lastAudit442 = fn(string $action): string => (string)$db->query('SELECT detail FROM audit_log WHERE id > ' . $auditFrom442 . ' AND action=' . $db->quote($action) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
$one442 = fn(string $sql) => $db->query($sql)->fetchColumn();
$uuid442 = fn(): string => strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)));
$setting442 = function (string $name, ?string $value) use ($db): void {
    if ($value === null) { $db->prepare('DELETE FROM settings WHERE name = ?')->execute([$name]); return; }
    $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$name, $value]);
};
$mac442 = 'Mac 4.42.0 (73)'; $iphone442 = '4.40.0 (71)';

// The substituted AI transport (as v440): each request body is kept, each reply comes from a queue.
$originalCore442 = file_get_contents($tmp . '/core.php');
$aiSource442 = file_get_contents($root . '/public/inc/ai.php');
$aiStart442 = strpos($aiSource442, 'function ai_http('); $aiEnd442 = $aiStart442 === false ? false : strpos($aiSource442, "/**\n * Send a system", $aiStart442);
if ($aiStart442 === false || $aiEnd442 === false) throw new RuntimeException('Test harness: could not locate ai_http() in inc/ai.php. Refusing to continue: the real network transport would be used.');
$queueFile442 = $tmp . '/ai442_queue.json'; $logFile442 = $tmp . '/ai442_sent.jsonl';
$stub442 = 'function ai_http(string $url,array $headers,string $body): array { file_put_contents(' . var_export($logFile442, true) . ', $body . "\n", FILE_APPEND);'
    . ' $q = json_decode((string)@file_get_contents(' . var_export($queueFile442, true) . '), true) ?: []; $r = array_shift($q) ?? ["content" => "Synthetic reply", "finish" => "stop"];'
    . ' file_put_contents(' . var_export($queueFile442, true) . ', json_encode($q));'
    . ' return [200,["choices"=>[["message"=>["content"=>$r["content"]],"finish_reason"=>$r["finish"]]]],""]; }' . "\n\n";
file_put_contents($tmp . '/ai442.php', substr($aiSource442, 0, $aiStart442) . $stub442 . substr($aiSource442, $aiEnd442));
file_put_contents($tmp . '/core.php', swap_required(var_export($root . '/public/inc', true) . " . '/ai.php'", var_export($tmp . '/ai442.php', true), $originalCore442, 'the temporary core.php (AI transport stub)'));
$queue442 = function (array $replies) use ($queueFile442, $logFile442): void {
    file_put_contents($queueFile442, json_encode(array_map(fn($r) => is_array($r) ? $r : ['content' => $r, 'finish' => 'stop'], $replies)));
    @unlink($logFile442);
};
$sent442 = function () use ($logFile442): array {
    $out = [];
    foreach (array_filter(explode("\n", (string)@file_get_contents($logFile442))) as $line) {
        $b = json_decode($line, true);
        $out[] = [(string)($b['messages'][0]['content'] ?? ''), (string)($b['messages'][1]['content'] ?? '')];
    }
    return $out;
};
$noteJson442 = json_encode(['sections' => ['Synthetic behavior', 'Synthetic intervention', 'Synthetic response', 'Synthetic plan'], 'questions' => [], 'homework' => []]);

file_put_contents($tmp . '/v442_req.php', '<?php register_shutdown_function(function () { fwrite(STDERR, "\nV442STATUS:" . (int)http_response_code()); }); $_GET = json_decode($argv[1], true); $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . str_repeat("a", 64); $_SERVER["REQUEST_METHOD"] = $argv[2]; if ($argv[3] !== "") $_SERVER["HTTP_X_APP_VERSION"] = $argv[3]; require ' . var_export($tmp . '/api.php', true) . ';');
$req442 = function (string $method, string $action, array $body = [], array $query = [], string $app = 'Mac 4.42.0 (73)') use ($tmp, $noSecret): array {
    putenv('CMS_TEST_INPUT=' . json_encode($body === [] ? new stdClass() : $body));
    $p = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v442_req.php', json_encode(['action' => $action] + $query), $method, $app], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $noSecret("api.php $action", $out . $err);
    $status = preg_match('/V442STATUS:(\d+)/', $err, $m) ? (int)$m[1] : 0;
    $d = json_decode($out, true);
    if (!is_array($d)) throw new RuntimeException("$method $action: $err $out");
    if (($d['error'] ?? '') === 'Something went wrong on the server. Nothing was saved.') throw new RuntimeException("$method $action crashed: $err");
    return [$status, $d];
};
$page442 = function (string $name, array $query, ?array $post = null) use ($renderPage, $tmp): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $renderPage($name, $query, $post);
    if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
    return $res;
};

$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('Rosalind Thistlewood', 1, 'Active')"); $c442 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate) VALUES (?, 'V442 track', 'V442', 'State VR', 50)")->execute([$c442]); $t442 = (int)$db->lastInsertId();

try {
foreach (['ai_enabled' => '1', 'ai_api_key' => $secrets['ai'], 'ai_provider' => 'openai', 'ai_base_url' => '', 'ai_model' => '', 'ai_redact' => '1', 'ai_feat_draft' => '1', 'recording_enabled' => '1'] as $k => $v) $setting442($k, $v);

/* ---- S1: the migration, its columns and default, and an old row ---- */
$col442 = fn(string $c) => $db->query("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='note_recordings' AND COLUMN_NAME=" . $db->quote($c))->fetch(PDO::FETCH_NUM);
check($col442('mode') === ['varchar(10)', 'NO', "'room'"] && $col442('call_source') === ['varchar(60)', 'YES', 'NULL'],
    'S1: note_recordings has mode varchar(10) NOT NULL DEFAULT \'room\' and call_source varchar(60) NULL');
$mig442 = (string)file_get_contents($root . '/public/inc/migrations/mig_4.42.0.sql');
check($mig442 === file_get_contents($root . '/dist/migrations/mig_4.42.0.sql') && version_compare(DB_SCHEMA_VERSION, '4.42.0', '>=')
    && substr_count($mig442, 'ADD COLUMN IF NOT EXISTS') === 2 && str_contains($mig442, "('schema_version', '4.42.0') ON DUPLICATE KEY UPDATE `value` = '4.42.0'")
    && str_contains((string)file_get_contents($root . '/dist/schema_full.sql'), "  `mode` varchar(10) NOT NULL DEFAULT 'room',\n  `call_source` varchar(60) DEFAULT NULL,"),
    'S1: the migration ships in both places, can run again, sets schema_version 4.42.0, and the fresh-install schema has the same columns');
// A row saved before the upgrade: inserted without the new columns (as 4.40.0's recording_save does), it reads as a room recording.
$db->prepare("INSERT INTO client_notes (client_id, subject, body, author_id) VALUES (?, 'V442 old recorded note', 'Synthetic', 1)")->execute([$c442]); $oldNote442 = (int)$db->lastInsertId();
$db->prepare('INSERT INTO note_recordings (note_id, recorded_by, app, recorded_at, duration_seconds, consent_confirmed_at, spoken_notice) VALUES (?,1,?,?,?,?,1)')
    ->execute([$oldNote442, 'iPhone app', '2026-12-01 10:00:00', 2700, '2026-12-01 09:59:00']);
$oldRow442 = recordings_for_notes([$oldNote442])[$oldNote442];
$base442 = ['recorded_at' => '2026-12-01 10:00:00', 'duration_seconds' => 2700, 'consent_confirmed_at' => '2026-12-01 09:59:00', 'spoken_notice' => 1, 'app' => 'iPhone app', 'recorded_by_name' => 'V442 Synthetic Recorder'];
$roomLine442 = 'Drafted from a session recording made in the iPhone app on ' . fmt_date('2026-12-01 10:00:00') . ' (45 minutes). Everyone on the session agreed to be recorded (confirmed by V442 Synthetic Recorder at 9:59 AM). The recording stayed on that phone.';
check($oldRow442['mode'] === 'room' && $oldRow442['call_source'] === null && recording_api($oldRow442)['mode'] === 'room' && recording_api($oldRow442)['call_source'] === null
    && recording_summary($base442) === $roomLine442 && recording_summary($base442 + ['mode' => null, 'call_source' => null]) === $roomLine442
    && recording_summary($base442 + ['mode' => 'room']) === $roomLine442 && recording_api($base442 + ['spoken_notice' => 1])['mode'] === 'room',
    'S1/S3: a row inserted without the new columns gets mode "room" and no source; a row read with mode missing or NULL counts as room; the room line has the wording this test expects of 4.40.0');
$db->exec("DELETE FROM client_notes WHERE id = $oldNote442");

/* ---- S2: mode and call_source, checked ---- */
$modeCases442 = [
    'no mode' => [[], ['room', null, null]],
    'mode null' => [['mode' => null], ['room', null, null]],
    'room' => [['mode' => 'room'], ['room', null, null]],
    'room, call_source null' => [['mode' => 'room', 'call_source' => null], ['room', null, null]],
    'call, trimmed' => [['mode' => 'call', 'call_source' => '  zoom.us  '], ['call', 'zoom.us', null]],
    'call, Unicode spaces trimmed' => [['mode' => 'call', 'call_source' => "\u{00A0}zoom.us\u{3000}"], ['call', 'zoom.us', null]],
    'call, 60 characters' => [['mode' => 'call', 'call_source' => str_repeat('é', 60)], ['call', str_repeat('é', 60), null]],
];
$failed = [];
foreach ($modeCases442 as $what => [$in, $want]) if (recording_mode_input($in) !== $want) $failed[] = $what;
check($failed === [] && recording_mode_input(['mode' => 'call'], false) === ['call', null, null] && recording_mode_input(['mode' => 'room', 'call_source' => 'zoom.us'], false) === ['room', null, null],
    'S2: no mode is the room; a call\'s source is trimmed (Unicode spaces too) and may be 60 characters; the AI actions read the mode alone' . ($failed ? ': ' . implode(', ', $failed) : ''));
$modeBad442 = [
    'mode video' => [['mode' => 'video'], '(mode) must be "room"'],
    'mode Call' => [['mode' => 'Call', 'call_source' => 'zoom.us'], '(mode) must be "room"'],
    'mode number' => [['mode' => 1], '(mode) must be "room"'],
    'call without source' => [['mode' => 'call'], '(call_source) is needed for a call recording'],
    'call, empty source' => [['mode' => 'call', 'call_source' => ''], '(call_source) must be 1 to 60 characters'],
    'call, spaces only' => [['mode' => 'call', 'call_source' => '   '], '(call_source) must be 1 to 60 characters'],
    'call, Unicode spaces only' => [['mode' => 'call', 'call_source' => "\u{00A0}\u{3000}\u{2003}"], '(call_source) must be 1 to 60 characters'],
    'call, 61 characters' => [['mode' => 'call', 'call_source' => str_repeat('a', 61)], '(call_source) must be 1 to 60 characters'],
    'call, line break' => [['mode' => 'call', 'call_source' => "zoom\nus"], '(call_source) must be plain text, without line breaks or control characters'],
    'call, control character' => [['mode' => 'call', 'call_source' => "zoom\x07us"], '(call_source) must be plain text'],
    'call, invisible format character' => [['mode' => 'call', 'call_source' => "zoom\u{202E}su"], '(call_source) must be plain text'],
    'call, number' => [['mode' => 'call', 'call_source' => 42], '(call_source) must be text'],
    'room with source' => [['call_source' => 'zoom.us'], '(call_source) is sent only with a call recording'],
    'room with empty source' => [['mode' => 'room', 'call_source' => ''], '(call_source) is sent only with a call recording'],
];
$failed = [];
foreach ($modeBad442 as $what => [$in, $msg]) { [$m, $s, $e] = recording_mode_input($in); if ($m !== null || $s !== null || !str_contains((string)$e, $msg)) $failed[] = "$what: " . var_export($e, true); }
check($failed === [], 'S2: a wrong mode, a call without a source, an empty, over-long or control-character source, and a source on a room recording are each refused, naming the field (a source of Unicode spaces alone too)' . ($failed ? ': ' . implode('; ', $failed) : ''));

// recording_consent: the iPhone's request (no mode) is audited as before; a call names its source.
[$st, $d] = $req442('POST', 'recording_consent', ['client_id' => $c442, 'idem_key' => $uuid442()], [], $iphone442);
check($st === 200 && $lastAudit442('recording.consent') === 'Recording started in the iPhone app; the staff member confirmed everyone on the session agreed to be recorded.',
    'S2: recording_consent without a mode (the iPhone app) is audited exactly as in 4.40.0');
[$st, $d] = $req442('POST', 'recording_consent', ['client_id' => $c442, 'mode' => 'room', 'idem_key' => $uuid442()]);
check($st === 200 && $lastAudit442('recording.consent') === 'Recording started in the Mac app; the staff member confirmed everyone on the session agreed to be recorded.',
    'S2: a room recording in the Mac app is audited as a room recording');
[$st, $d] = $req442('POST', 'recording_consent', ['client_id' => $c442, 'track_id' => $t442, 'mode' => 'call', 'call_source' => ' zoom.us ', 'idem_key' => $uuid442()]);
check($st === 200 && $d['ok'] === true && $lastAudit442('recording.consent') === 'Recording started in the Mac app; the staff member confirmed everyone on the call agreed to be recorded (a call, sound from zoom.us).'
    && (int)$one442("SELECT entity_id FROM audit_log WHERE action='recording.consent' ORDER BY id DESC LIMIT 1") === $c442,
    'S2: a call\'s agreement is audited on the client: everyone on the call agreed, with the call\'s sound source');
$consents442 = $audits442('recording.consent');
$failed = [];
foreach ([['mode' => 'video'], ['mode' => 'call'], ['mode' => 'call', 'call_source' => str_repeat('a', 61)], ['mode' => 'call', 'call_source' => "Zo\r\nom"], ['mode' => 'room', 'call_source' => 'FaceTime'], ['call_source' => 'FaceTime']] as $bad) {
    [$st, $d] = $req442('POST', 'recording_consent', ['client_id' => $c442, 'idem_key' => $uuid442()] + $bad);
    if ($st !== 422 || !preg_match('/\((mode|call_source)\)/', (string)($d['error'] ?? ''))) $failed[] = json_encode($bad) . " $st " . ($d['error'] ?? '');
}
check($failed === [] && $audits442('recording.consent') === $consents442, 'S2: recording_consent refuses each wrong mode or source (422, naming the field) and audits nothing' . ($failed ? ': ' . implode('; ', $failed) : ''));
// A line break inside a source is refused (above); at its ends it is trimmed away.
check(recording_mode_input(['mode' => 'call', 'call_source' => "Zoom\r\n"]) === ['call', 'Zoom', null], 'S2: white space (line breaks too) around a source is trimmed away');

/* ---- S2/S3: add_note with a call recording, its row, its audit and its line ---- */
// Before the upgrade (files 4.42.0, database 4.40.0): a room recording is saved as in 4.40.0, a call is refused plainly.
$preConsents442 = $audits442('recording.consent');
$db->exec('ALTER TABLE note_recordings DROP COLUMN mode, DROP COLUMN call_source');
try {
[$stMe0, $dMe0] = $req442('GET', 'me');
[$stPreC1, $dPreC1] = $req442('POST', 'recording_consent', ['client_id' => $c442, 'mode' => 'call', 'call_source' => 'zoom.us', 'idem_key' => $uuid442()]);
[$stPreC2, $dPreC2] = $req442('POST', 'recording_consent', ['client_id' => $c442, 'idem_key' => $uuid442()], [], $iphone442);
$preBase442 = ['recorded_at' => date('Y-m-d H:i:s', time() - 3600), 'duration_seconds' => 600, 'consent_confirmed_at' => date('Y-m-d H:i:s', time() - 3610), 'spoken_notice' => true];
$preKey442 = $uuid442();
[$stPre1, $dPre1] = $req442('POST', 'add_note', ['client_id' => $c442, 'subject' => 'V442 before the upgrade', 'body' => 'Synthetic', 'recording' => $preBase442, 'idem_key' => $preKey442], [], $iphone442);
[$stPre2, $dPre2] = $req442('POST', 'add_note', ['client_id' => $c442, 'subject' => 'V442 call before the upgrade', 'body' => 'Synthetic', 'recording' => ['mode' => 'call', 'call_source' => 'zoom.us'] + $preBase442, 'idem_key' => $uuid442()]);
} finally {
    // The migration again, as full_schema runs one, whatever happened above.
    foreach (preg_split('/;\s*$/m', (string)preg_replace('/^\s*--.*$/m', '', $mig442)) as $stmt442) if (trim($stmt442) !== '') $db->exec($stmt442);
}
[$stMe1, $dMe1] = $req442('GET', 'me');
check($stMe0 === 200 && ($dMe0['recording']['calls'] ?? null) === false && $stMe1 === 200 && ($dMe1['recording'] ?? null) === ['enabled' => true, 'spoken_notice' => true, 'keep_days' => 30, 'calls' => true],
    'SM1: me.recording.calls is false before the upgrade and true after it, so the Mac offers a call only once the database can keep one');
check($stPreC1 === 422 && ($dPreC1['error'] ?? '') === 'This website needs its database upgrade (4.42.0) before a note from a call recording can be saved.' && $stPreC2 === 200
    && $audits442('recording.consent') === $preConsents442 + 1,
    'SM1: before the upgrade, recording_consent refuses a call with add_note\'s words and audits nothing for it; a room consent still works');
$preNote442 = (int)$one442('SELECT id FROM client_notes WHERE idem_key = ' . $db->quote($preKey442));
check($stPre1 === 200 && $preNote442 > 0 && $one442("SELECT mode FROM note_recordings WHERE note_id = $preNote442") === 'room'
    && $stPre2 === 422 && $dPre2['error'] === 'This website needs its database upgrade (4.42.0) before a note from a call recording can be saved.'
    && (int)$one442("SELECT COUNT(*) FROM client_notes WHERE subject = 'V442 call before the upgrade'") === 0 && $col442('mode') === ['varchar(10)', 'NO', "'room'"],
    'S1: before the upgrade, the iPhone\'s room recording is still saved (and reads as room after it); a call is refused until the database is upgraded' . ($stPre1 === 200 && $stPre2 === 422 ? '' : ": $stPre1 " . ($dPre1['error'] ?? '') . "; $stPre2 " . ($dPre2['error'] ?? '')));
$db->exec("DELETE FROM client_notes WHERE id = $preNote442");
$recAt442 = date('Y-m-d H:i:s', time() - 2 * 3600 - 125);
$consentAt442 = date('Y-m-d H:i:s', time() - 2 * 3600 - 130);
$recording442 = ['recorded_at' => $recAt442, 'duration_seconds' => 2700, 'consent_confirmed_at' => $consentAt442, 'spoken_notice' => false];
$noteBody442 = fn(array $extra = []) => array_replace(['client_id' => $c442, 'track_id' => $t442, 'subject' => 'V442 recorded call', 'note_format' => 'BIRP',
    'sec1' => 'Synthetic behavior', 'sec2' => 'Synthetic intervention', 'sec3' => 'Synthetic response', 'sec4' => 'Synthetic plan', 'idem_key' => $uuid442()], $extra);
$notes442 = fn(): int => (int)$one442("SELECT COUNT(*) FROM client_notes WHERE client_id = $c442");
$nBefore = $notes442();
$failed = [];
foreach ([['mode' => 'video'], ['mode' => 'call'], ['mode' => 'call', 'call_source' => ''], ['mode' => 'call', 'call_source' => str_repeat('b', 61)], ['mode' => 'call', 'call_source' => "Zo\x00om"], ['mode' => 'room', 'call_source' => 'zoom.us']] as $bad) {
    [$st, $d] = $req442('POST', 'add_note', $noteBody442(['recording' => $bad + $recording442]));
    if ($st !== 422 || !preg_match('/\((mode|call_source)\)/', (string)($d['error'] ?? ''))) $failed[] = json_encode($bad) . " $st " . ($d['error'] ?? '');
}
check($failed === [] && $notes442() === $nBefore, 'S2: add_note refuses a recording with a wrong mode or source (422, naming the field) and saves nothing' . ($failed ? ': ' . implode('; ', $failed) : ''));
$recAudits442 = $audits442('note.recording');
$callKey442 = $uuid442();
[$st, $d] = $req442('POST', 'add_note', $noteBody442(['recording' => ['mode' => 'call', 'call_source' => 'zoom.us '] + $recording442, 'idem_key' => $callKey442]));
$callNote442 = (int)$one442('SELECT id FROM client_notes WHERE idem_key = ' . $db->quote($callKey442));
$callRow442 = $db->query("SELECT * FROM note_recordings WHERE note_id = $callNote442")->fetch();
check($st === 200 && ($d['id'] ?? null) === $callNote442 && $callRow442 && $callRow442['mode'] === 'call' && $callRow442['call_source'] === 'zoom.us' && $callRow442['app'] === 'Mac app'
    && $audits442('note.recording') === $recAudits442 + 1
    && $lastAudit442('note.recording') === 'Case note drafted from a recording of a call made in the Mac app on ' . fmt_date($recAt442) . ' (0 h 45 min). Everyone on the call agreed to be recorded (confirmed ' . fmt_datetime($consentAt442) . '). Sound from zoom.us and the staff member\'s microphone.',
    'S2/S3: a note from a call recording saves mode "call" and the trimmed source, and the audit entry names the call, the time agreement was confirmed, and its source');
// SM2: a 60-character source still leaves the confirmed time in the audit entry, within the log's 255 characters.
$longSrc442 = str_repeat('Ŵ', 60);
[$st, $d] = $req442('POST', 'add_note', $noteBody442(['subject' => 'V442 long source', 'recording' => ['mode' => 'call', 'call_source' => $longSrc442] + $recording442]));
$longAudit442 = $lastAudit442('note.recording');
$longNote442 = (int)$one442("SELECT id FROM client_notes WHERE subject = 'V442 long source'");
check($st === 200 && mb_strlen($longAudit442) <= 255 && str_contains($longAudit442, '(confirmed ' . fmt_datetime($consentAt442) . ').') && str_ends_with($longAudit442, ' and the staff member\'s microphone.')
    && $one442("SELECT call_source FROM note_recordings WHERE note_id = $longNote442") === $longSrc442,
    'SM2: with a 60-character source the call\'s audit entry keeps the confirmed time and its ending within 255 characters; the row keeps the whole source');
$db->exec("DELETE FROM client_notes WHERE id = $longNote442");
$roomKey442 = $uuid442();
[$st, $d] = $req442('POST', 'add_note', $noteBody442(['subject' => 'V442 recorded room', 'recording' => $recording442, 'idem_key' => $roomKey442]), [], $iphone442);
$roomNote442 = (int)$one442('SELECT id FROM client_notes WHERE idem_key = ' . $db->quote($roomKey442));
$roomRow442 = $db->query("SELECT * FROM note_recordings WHERE note_id = $roomNote442")->fetch();
check($st === 200 && $roomRow442 && $roomRow442['mode'] === 'room' && $roomRow442['call_source'] === null
    && $lastAudit442('note.recording') === 'Case note drafted from a session recording made in the iPhone app on ' . fmt_date($recAt442) . ' (0 h 45 min). Everyone on the session agreed to be recorded (confirmed ' . fmt_datetime($consentAt442) . ').',
    'S2: the iPhone\'s note (no mode) is saved as a room recording and audited exactly as in 4.40.0');

$when442 = date('g:i A', strtotime($consentAt442));
$callLine442 = 'Drafted from a recording of a call made in the Mac app on ' . fmt_date($recAt442) . ' (45 minutes), with the sound from zoom.us and the staff member\'s microphone. Everyone on the call agreed to be recorded (confirmed by '
    . $adminName442 . ' at ' . $when442 . '). The recording stayed on that Mac.';
$roomLineNow442 = 'Drafted from a session recording made in the iPhone app on ' . fmt_date($recAt442) . ' (45 minutes). Everyone on the session agreed to be recorded (confirmed by '
    . $adminName442 . ' at ' . $when442 . '). The recording stayed on that phone.';
// 4.45.0 (WCAG 3.1.4): the apps are sent each line with the month in full; the website's pages keep the lines above.
$inApps442 = fn(string $line): string => str_replace(' on ' . fmt_date($recAt442) . ' (', ' on ' . date('F j, Y', strtotime($recAt442)) . ' (', $line);
[$st, $d] = $req442('GET', 'client', [], ['id' => $c442]);
$byId = array_column($d['notes'] ?? [], null, 'id');
$callApi442 = $byId[$callNote442]['recording'] ?? null; $roomApi442 = $byId[$roomNote442]['recording'] ?? null;
check($st === 200 && is_array($callApi442) && $callApi442['summary'] === $inApps442($callLine442) && str_contains($callApi442['summary'], ' on ' . date('F j, Y', strtotime($recAt442)) . ' (45 minutes)') && $callApi442['mode'] === 'call' && $callApi442['call_source'] === 'zoom.us' && $callApi442['app'] === 'Mac app'
    && is_array($roomApi442) && $roomApi442 === ['recorded_at' => $recAt442, 'duration_seconds' => 2700, 'consent_confirmed_at' => $consentAt442, 'spoken_notice' => false, 'app' => 'iPhone app',
        'recorded_by_name' => $adminName442, 'summary' => $inApps442($roomLineNow442), 'mode' => 'room', 'call_source' => null],
    'S3: the apps read the call\'s line, mode and source; a room recording\'s line is unchanged, with mode "room" and no source');
[$st, $d] = $req442('GET', 'track_notes', [], ['track_id' => $t442]);
check($st === 200 && (array_column($d['notes'] ?? [], null, 'id')[$callNote442]['recording']['summary'] ?? '') === $inApps442($callLine442), 'S3: track_notes sends the call\'s line too');
[$code, $out] = $page442('client', ['id' => $c442, 'tab' => 'notes']);
check(str_contains($out, '<p class="note-recording">' . h($callLine442) . '</p>') && str_contains($out, '<p class="note-recording">' . h($roomLineNow442) . '</p>'),
    'S3: the client page shows each note\'s line under its heading');
[$code, $out] = $page442('track', ['id' => $t442]);
check(str_contains($out, '<p class="note-recording">' . h($callLine442) . '</p>'), 'S3: the track page shows the call\'s line');
check(str_contains(client_records_copy_html($c442), '<h3>V442 recorded call</h3><p>' . h($callLine442) . '</p>'), 'S3: the client\'s copy of their records shows the call\'s line');
require_once $root . '/public/inc/client_export.php';
$export442 = client_export_records($db, $c442, ['id' => 1, 'role' => 'admin']);
$expRows442 = array_column($export442['note_recordings'] ?? [], null, 'note_id');
check(($expRows442[$callNote442]['mode'] ?? null) === 'call' && ($expRows442[$callNote442]['call_source'] ?? null) === 'zoom.us' && ($expRows442[$roomNote442]['mode'] ?? null) === 'room',
    'S3: the client\'s records export carries each recording\'s mode and source');
// SH1: a call note moved to the trash and restored keeps its mode, source and line.
check(trash_row('client_notes', $callNote442, 1, 'V442 recorded call') && !$one442("SELECT COUNT(*) FROM note_recordings WHERE note_id = $callNote442"), 'SH1: the call note goes to the trash with its recording row');
restore_trash((int)$one442("SELECT id FROM trash WHERE entity = 'client_notes' AND entity_id = $callNote442"));
$backCall442 = recordings_for_notes([$callNote442])[$callNote442] ?? null;
check($backCall442 && $backCall442['mode'] === 'call' && $backCall442['call_source'] === 'zoom.us' && recording_summary($backCall442) === $callLine442,
    'SH1: restored from the trash, the call note keeps mode "call", its source and the same summary line');
// SH1: on a database without the 4.42.0 columns (files upgraded first), a room note is trashed and restored with
// the 8-column row and comes back with its line. Run in its own process: recording_mode_ready() is kept per request.
file_put_contents($tmp . '/v442_trash.php', '<?php require ' . var_export($tmp . '/core.php', true) . '; $id = (int)$argv[1];'
    . ' $ready = recording_mode_ready(); $ok = trash_row("client_notes", $id, 1, "V442 recorded room");'
    . ' $q = db()->prepare("SELECT id FROM trash WHERE entity = \'client_notes\' AND entity_id = ?"); $q->execute([$id]);'
    . ' restore_trash((int)$q->fetchColumn()); $r = recordings_for_notes([$id])[$id] ?? null;'
    . ' echo json_encode(["ready" => $ready, "ok" => $ok, "summary" => $r ? recording_summary($r) : null]);');
$db->exec('ALTER TABLE note_recordings DROP COLUMN mode, DROP COLUMN call_source');
try {
    $p442 = proc_open([PHP_BINARY, $tmp . '/v442_trash.php', (string)$roomNote442], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes442);
    $trashOut442 = stream_get_contents($pipes442[1]); $trashErr442 = stream_get_contents($pipes442[2]); fclose($pipes442[1]); fclose($pipes442[2]); proc_close($p442);
    $oldShape442 = $db->query("SELECT COUNT(*) FROM note_recordings WHERE note_id = $roomNote442")->fetchColumn();
} finally {
    foreach (preg_split('/;\s*$/m', (string)preg_replace('/^\s*--.*$/m', '', $mig442)) as $stmt442) if (trim($stmt442) !== '') $db->exec($stmt442);
    @unlink($tmp . '/v442_trash.php');
}
$trash442 = json_decode((string)$trashOut442, true);
check(is_array($trash442) && $trash442['ready'] === false && $trash442['ok'] === true && $trash442['summary'] === $roomLineNow442 && (int)$oldShape442 === 1
    && $one442("SELECT mode FROM note_recordings WHERE note_id = $roomNote442") === 'room',
    'SH1: before the upgrade, a room note is trashed and restored with the 4.40.0 row (8 columns) and comes back with its line' . (is_array($trash442) ? '' : ': ' . $trashOut442 . $trashErr442));
// Someone else's call from a phone app (no such app today) still says "phone"; a call with a lost source says "the call".
check(str_ends_with(recording_summary(['mode' => 'call', 'call_source' => 'FaceTime'] + $base442), 'The recording stayed on that phone.')
    && str_contains(recording_summary(['mode' => 'call', 'call_source' => null, 'app' => 'Mac app'] + $base442), 'with the sound from the call and the staff member\'s microphone.')
    && str_contains(recording_summary(['mode' => 'call', 'call_source' => 'FaceTime', 'app' => 'Mac app', 'recorded_by_name' => null] + $base442), '(confirmed by a staff member who has since left at 9:59 AM)'),
    'S3: the call line names the device, falls back to "the call" without a source, and names no one when the recorder has left');

/* ---- S4: what the AI is told in call mode; the room is unchanged ---- */
$rule442 = 'The transcript is labelled: lines from the staff member\'s microphone start "Staff member:" and lines from the call\'s sound start "Others on the call:". '
    . '"Others on the call" may include a remote screen reader\'s speech (for example during Remote Incident Manager support): that speech describes the other computer\'s screen and is not something the client said, so use it only as context for what was being worked on.';
check(recording_call_prompt_rule() === $rule442, 'S4: the call sentences say how the transcript is labelled and that a remote screen reader\'s speech is context, not the client\'s words');
$condense442 = fn(array $extra = [], string $app = 'Mac 4.42.0 (73)') => $req442('POST', 'ai_condense_transcript', ['client_id' => $c442, 'text' => 'Staff member: we practised headings. Others on the call: heading level 2.', 'part' => 1, 'parts' => 2] + $extra, [], $app);
$queue442(['Condensed one.', 'Condensed two.', 'Condensed three.']);
[$st1, $d1] = $condense442([], $iphone442);
[$st2, $d2] = $condense442(['mode' => 'room']);
[$st3, $d3] = $condense442(['mode' => 'call']);
$s = $sent442();
$roomSys442 = $s[0][0] ?? '';
$v440Start442 = 'This is part 1 of 2 of a transcript of a session between a staff member and a client of an assistive technology and vocational rehabilitation service. Write down every fact, skill practised, problem, decision, plan and follow-up in plain sentences. Leave out small talk. Do not add anything that was not said. Use at most 9000 characters.';
check($st1 === 200 && $st2 === 200 && $st3 === 200 && count($s) === 3 && str_starts_with($roomSys442, $v440Start442) && !str_contains($roomSys442, 'Others on the call')
    && $s[1][0] === $roomSys442
    && $s[2][0] === str_replace('rehabilitation service. Write down', 'rehabilitation service. ' . $rule442 . ' Write down', $roomSys442),
    'S4: condensing a room recording (no mode, or "room") gives the AI 4.40.0\'s instructions; a call adds the call sentences and nothing else');
check($lastAudit442('ai.draft') === 'recording of a call condensed, part 1 of 2 (Mac app)'
    && $audits442('ai.draft', 'session recording condensed, part 1 of 2 (mobile)') >= 1 && $audits442('ai.draft', 'session recording condensed, part 1 of 2 (Mac app)') >= 1,
    'S4: condensing a call is audited as a call; a room part is audited word for word as 4.41.0 did (\'session recording condensed, part \' . $part . \' of \' . $parts . api_via_suffix())');
$queue442([]);
[$st, $d] = $condense442(['mode' => 'meeting']);
check($st === 422 && str_contains($d['error'], '(mode)') && $sent442() === [], 'S4: ai_condense_transcript refuses a wrong mode with nothing sent');
$gen442 = fn(array $extra = [], string $app = 'Mac 4.42.0 (73)') => $req442('POST', 'ai_generate_note', ['client_id' => $c442, 'text' => 'Staff member: we practised headings. Others on the call: heading level 2.', 'note_format' => 'BIRP'] + $extra, [], $app);
$queue442([$noteJson442, $noteJson442, $noteJson442, $noteJson442]);
[$st1, $d1] = $gen442(['source' => 'recording'], $iphone442);
[$st2, $d2] = $gen442(['source' => 'recording', 'mode' => 'room']);
$audit2 = $lastAudit442('ai.draft');
[$st3, $d3] = $gen442(['source' => 'recording', 'mode' => 'call']);
$audit3 = $lastAudit442('ai.draft');
[$st4, $d4] = $gen442([]);
$s = $sent442();
$genRoom442 = $s[0][0] ?? '';
check($st1 === 200 && $st2 === 200 && $st3 === 200 && $st4 === 200 && count($s) === 4 && str_ends_with($genRoom442, 'only when the notes give one, otherwise "".' . ai_neutral_rule()) && !str_contains($genRoom442, 'Others on the call')
    // Since 2026-12-29 the never-he-or-she rule (ai_neutral_rule) follows the instructions, the call sentences included.
    && $s[1][0] === $genRoom442 && $s[3][0] === $genRoom442 && $s[2][0] === substr($genRoom442, 0, -strlen(ai_neutral_rule())) . ' ' . $rule442 . ai_neutral_rule() && $d3['sections'][0] === 'Synthetic behavior',
    'S4: the note generator\'s instructions are unchanged for a room recording (no mode or "room") and without a recording; a call adds the call sentences at the end');
check($audit3 === 'case note generator from a recording of a call (Mac app), ' . number_format(mb_strlen('Staff member: we practised headings. Others on the call: heading level 2.')) . ' characters'
    && $audit2 === 'case note generator from a session recording (Mac app), ' . number_format(mb_strlen('Staff member: we practised headings. Others on the call: heading level 2.')) . ' characters'
    && $audits442('ai.draft', 'case note generator from a session recording (mobile), %') >= 1
    && $lastAudit442('ai.draft') === 'case note generator (Mac app)',
    'S4: generating from a call is audited as a call; from a room recording and without one, word for word as 4.41.0 did');
$queue442([]);
[$st, $d] = $gen442(['mode' => 'call']);
[$st2, $d2] = $gen442(['source' => 'recording', 'mode' => 'video']);
check($st === 422 && str_contains($d['error'], '(mode "call")') && $st2 === 422 && str_contains($d2['error'], '(mode)') && $sent442() === [],
    'S4: a call mode without a recording, and a wrong mode, are refused with nothing sent');

/* ---- S5: the wording ---- */
file_put_contents($tmp . '/core.php', $originalCore442);   // privacy.php loads inc/ai.php itself; no AI call is made from here on
[$code, $out] = $page442('ai', []);
check(str_contains($out, '> Let staff record sessions in the phone and Mac apps, and on the website in Chrome or Edge (in the room, or on a computer a call in Zoom, Teams, FaceTime, Remote Incident Manager or another program together with the staff member\'s microphone; speech is turned into text on the phone or computer, and the audio never leaves it)</label>')
    && !str_contains($out, 'record sessions in the iPhone app ('),
    'S5: AI assistant settings says the iPhone and Mac apps, and its hint (inside the label) covers calls on a Mac');
[$code, $out] = $page442('privacy', []);
putenv('CMS_TEST_ANON=1'); putenv('CMS_TEST_SESSION=' . json_encode(['lang' => 'es']));
[$code2, $out2] = $page442('privacy', ['lang' => 'es']);
putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
check($code === 0 && str_contains($out, 'On a Mac, staff can also record a call, for example in Zoom, FaceTime, Microsoft Teams or Remote Incident Manager. They first confirm that everyone on the call agreed to be recorded. The recording holds their microphone and the sound of the call app they choose. If they choose All sound on this Mac, it holds all sound on the Mac except the app itself, VoiceOver and the system\'s speech.')
    && str_contains($out, 'Choosing a web browser can also take sound from other apps that show web pages, such as Mail or Messages.')
    && str_contains($out, 'The audio stays on the Mac for 30 days; only the text goes to') && str_contains($out, 'only on the staff member\'s phone or Mac, for 30 days')
    && str_contains($out, 'On the Mac, the app asks to use the microphone, speech recognition and System Audio Recording. System Audio Recording takes only the sound of the call app the staff member chooses. If they choose All sound on this Mac, it takes all sound on the Mac except the app itself, VoiceOver and the system\'s speech. The app uses these only to record sessions.')
    && !str_contains($out, 'does not use the microphone') && !str_contains($out, 'does not record sessions'),
    'S5/SH2: the privacy notice says the Mac app uses the microphone, system audio of the chosen call app (or all sound but the app, VoiceOver and system speech) and speech recognition; the audio stays on the Mac for 30 days and only the text goes to the AI');
check($code2 === 0 && str_contains($out2, 'En una Mac, el personal también puede grabar una llamada') && str_contains($out2, 'Si elige Todo el sonido de esta Mac, contiene todo el sonido de la Mac excepto la propia aplicación, VoiceOver y la voz del sistema.')
    && str_contains($out2, 'Si elige Todo el sonido de esta Mac, toma todo el sonido de la Mac excepto la propia aplicación, VoiceOver y la voz del sistema.') && str_contains($out2, 'El audio se queda en la Mac durante 30 días; solo el texto va a')
    && str_contains($out2, 'En la Mac, la aplicación pide usar el micrófono, el reconocimiento de voz y la grabación de audio del sistema') && !str_contains($out2, 'no graba sesiones') && !str_contains($out2, 'no usa el micrófono'),
    'S5: the Spanish privacy notice says the same');
$setting442('recording_enabled', '0');
[$code, $out] = $page442('privacy', []);
$setting442('recording_enabled', '1');
check(!str_contains($out, 'On a Mac, staff can also record a call') && str_contains($out, 'The app uses these only to record sessions, which is turned off.'), 'S5: with recording off, the call is not described and the Mac\'s permissions say recording is off');
[$code, $out] = $page442('vendors', []);
check(str_contains($out, 'Session recordings in the iPhone and Mac apps, including calls recorded on a Mac, are made and kept only on the staff member\'s phone or Mac for 30 days'), 'S5: the vendor agreements page covers the Mac and calls');
[$code, $out] = $page442('help', []);
$guide442 = (string)strstr((string)strstr($out, 'id="guide-recording"'), '<h3', true);
check(str_contains($out, '<h4 id="guide-recording">How do I record a session or a call in the apps?</h4>') && str_contains($out, 'href="#guide-recording"')
    && str_contains($guide442, 'A call on this Mac and my microphone') && str_contains($guide442, 'Screen &amp; System Audio Recording') && str_contains($guide442, 'voice conversation setting')
    && str_contains($guide442, 'Wear headphones on a call') && str_contains($guide442, 'Staff member or Others on the call')
    && str_contains($out, 'id="admin-recording"') && str_contains($out, 'For Remote Incident Manager, turn on its voice conversation setting')
    && !str_contains($out, 'Session recording is not in the Mac app yet') && str_contains($out, 'To record a session in the room or a call on the Mac, see How do I record a session or a call in the apps?'),
    'S5: the staff guide and Help describe recording on the Mac, calls, Remote Incident Manager\'s voice conversation setting and headphones; "not in the Mac app yet" is gone');
/* ---- The app kit's Mac download page (so an organisation's own Mac app points at its own page) ---- */
$kitBase442 = ['app_id' => 'org.synthetic.kitcms', 'display_name' => 'Kit', 'spoken_name' => 'Kit', 'signin_title' => 'Kit', 'apple_team' => ''];
$kitOk442 = fn(string $u) => !isset(appkit_check($kitBase442 + ['mac_download_url' => $u])[1]['mac_download_url']);
check($kitOk442('') && $kitOk442('https://intranet.synthetic.example/apps/mac') && $kitOk442('https://x.example/a?b=1#c')
    && !$kitOk442('http://x.example/mac') && !$kitOk442('https://x.example/$(HOME)') && !$kitOk442('https://x.example/"a') && !$kitOk442('javascript:alert(1)')
    && !$kitOk442('https://x.example/a b') && !$kitOk442('https://x.example/' . str_repeat('a', 300)),
    'Kit: the Mac app download page is optional and must be a plain https address (no $, quotes or spaces), up to 300 characters');
check(str_contains((string)(appkit_check($kitBase442 + ['mac_download_url' => 'ftp://x'])[1]['mac_download_url'] ?? ''), 'The Mac app download page must be a web address starting with https://'),
    'Kit: a refused download page names the box');
[$code, $out] = $page442('phone_apps', []);
check($code === 0 && preg_match('/<label for="mac_download_url">Mac app download page <span class="hint">optional;[^<]*<\/span><\/label>\s*<input type="url" id="mac_download_url" name="mac_download_url" maxlength="300"/', $out) === 1,
    'Kit: the Phone apps page has an optional, labelled Mac app download page box');
$kitTmp442 = appkit_build(appkit_check($kitBase442 + ['mac_download_url' => 'https://intranet.synthetic.example/mac'])[0]);
$kitZip442 = new ZipArchive(); $kitZip442->open($kitTmp442);
$kitYml442 = (string)$kitZip442->getFromName('ios/project.yml'); $kitReadme442 = (string)$kitZip442->getFromName('BUILD-YOUR-APPS.md');
$kitHas442 = fn(string $n) => $kitZip442->locateName($n) !== false;
check(preg_match('/^\s*CMS_MAC_DOWNLOAD_URL: "https:\/\/intranet\.synthetic\.example\/mac"$/m', $kitYml442) === 1 && str_contains($kitReadme442, 'This kit sets it to `https://intranet.synthetic.example/mac`')
    && $kitHas442('ios/mac-release.sh') && $kitHas442('ios/mac-icon-sizes.sh') && $kitHas442('ios/MacExportOptions.plist') && $kitHas442('ios/Mac/MacApp.swift') && $kitHas442('ios/Mac/CaseManagementMac.entitlements'),
    'Kit: a kit made with a Mac download page sets CMS_MAC_DOWNLOAD_URL to it and says so, and carries everything the Mac app is built from');
$kitZip442->close(); @unlink($kitTmp442);
$kitTmp442 = appkit_build(appkit_check($kitBase442 + ['mac_download_url' => ''])[0]);
$kitZip442 = new ZipArchive(); $kitZip442->open($kitTmp442);
check(preg_match('/^\s*CMS_MAC_DOWNLOAD_URL: ""$/m', (string)$kitZip442->getFromName('ios/project.yml')) === 1 && str_contains((string)$kitZip442->getFromName('BUILD-YOUR-APPS.md'), 'This kit has none, so no Download button is shown'),
    'Kit: without a download page the kit leaves CMS_MAC_DOWNLOAD_URL empty and says how to add one');
$kitZip442->close(); @unlink($kitTmp442);
} finally {
    file_put_contents($tmp . '/core.php', $originalCore442);
    @unlink($queueFile442); @unlink($logFile442);
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin442['role'], $admin442['group_id']]);
    $db->exec('DELETE FROM settings');
    $restore442 = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings442 as $name => $value) $restore442->execute([$name, $value]);
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'idem:%' OR email LIKE 'ai-%'");
    putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_INPUT'); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings442 && file_get_contents($tmp . '/core.php') === $originalCore442,
    'v442: every setting and the temporary core are as they were before this file');
