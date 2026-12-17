<?php
// Included by full_schema.php after v439_cases.php, against its synthetic database only:
// 4.40.0, a session recorded in the iPhone app and turned into a case note (plan-4400 S1-S9, the
// server parts). Every request goes through api.php's own input parsing, with its HTTP status; the
// website's pages are rendered as the full_schema harness renders them. The AI provider is never
// called: its transport is substituted (as v434 and v437 do) by one that answers from a queue and
// keeps every request it was sent, so the condensing of a long transcript can be checked part by
// part. Synthetic people only; every setting, group, account change and the temporary core this
// file changes are put back at its end.
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$settings440 = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin440 = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
$db->exec("DELETE FROM login_attempts");
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
$adminName440 = (string)$db->query('SELECT name FROM users WHERE id=1')->fetchColumn();
$auditFrom440 = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$audits440 = fn(string $action, string $like = '%'): int => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom440 . ' AND action=' . $db->quote($action) . ' AND detail LIKE ' . $db->quote($like))->fetchColumn();
$lastAudit440 = fn(string $action): string => (string)$db->query('SELECT detail FROM audit_log WHERE id > ' . $auditFrom440 . ' AND action=' . $db->quote($action) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
$one440 = fn(string $sql) => $db->query($sql)->fetchColumn();
$uuid440 = fn(): string => strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)));
$setting440 = function (string $name, ?string $value) use ($db): void {
    if ($value === null) { $db->prepare('DELETE FROM settings WHERE name = ?')->execute([$name]); return; }
    $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$name, $value]);
};

// The substituted AI transport: each request body is kept (one JSON line each) and each reply is
// taken from a queue ({content, finish}); an empty queue answers "Synthetic reply".
$originalCore440 = file_get_contents($tmp . '/core.php');
$aiSource440 = file_get_contents($root . '/public/inc/ai.php');
$aiStart440 = strpos($aiSource440, 'function ai_http('); $aiEnd440 = $aiStart440 === false ? false : strpos($aiSource440, "/**\n * Send a system", $aiStart440);
if ($aiStart440 === false || $aiEnd440 === false) throw new RuntimeException('Test harness: could not locate ai_http() in inc/ai.php. Refusing to continue: the real network transport would be used.');
$queueFile440 = $tmp . '/ai440_queue.json'; $logFile440 = $tmp . '/ai440_sent.jsonl';
$stub440 = 'function ai_http(string $url,array $headers,string $body): array { file_put_contents(' . var_export($logFile440, true) . ', $body . "\n", FILE_APPEND);'
    . ' $q = json_decode((string)@file_get_contents(' . var_export($queueFile440, true) . '), true) ?: []; $r = array_shift($q) ?? ["content" => "Synthetic reply", "finish" => "stop"];'
    . ' file_put_contents(' . var_export($queueFile440, true) . ', json_encode($q));'
    . ' return [200,["choices"=>[["message"=>["content"=>$r["content"]],"finish_reason"=>$r["finish"]]]],""]; }' . "\n\n";
file_put_contents($tmp . '/ai440.php', substr($aiSource440, 0, $aiStart440) . $stub440 . substr($aiSource440, $aiEnd440));
file_put_contents($tmp . '/core.php', swap_required(var_export($root . '/public/inc', true) . " . '/ai.php'", var_export($tmp . '/ai440.php', true), $originalCore440, 'the temporary core.php (AI transport stub)'));
$queue440 = function (array $replies) use ($queueFile440, $logFile440): void {
    file_put_contents($queueFile440, json_encode(array_map(fn($r) => is_array($r) ? $r : ['content' => $r, 'finish' => 'stop'], $replies)));
    @unlink($logFile440);
};
// What was sent: one entry per AI call, [system, user content].
$sent440 = function () use ($logFile440): array {
    $out = [];
    foreach (array_filter(explode("\n", (string)@file_get_contents($logFile440))) as $line) {
        $b = json_decode($line, true);
        $out[] = [(string)($b['messages'][0]['content'] ?? ''), (string)($b['messages'][1]['content'] ?? '')];
    }
    return $out;
};
$noteJson440 = json_encode(['sections' => ['Synthetic behavior', 'Synthetic intervention', 'Synthetic response', 'Synthetic plan'], 'questions' => [], 'homework' => []]);

// Any request with its HTTP status; $app is the X-App-Version an app sends.
file_put_contents($tmp . '/v440_req.php', '<?php register_shutdown_function(function () { fwrite(STDERR, "\nV440STATUS:" . (int)http_response_code()); }); $_GET = json_decode($argv[1], true); $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . str_repeat("a", 64); $_SERVER["REQUEST_METHOD"] = $argv[2]; if ($argv[3] !== "") $_SERVER["HTTP_X_APP_VERSION"] = $argv[3]; require ' . var_export($tmp . '/api.php', true) . ';');
$req440 = function (string $method, string $action, array $body = [], array $query = [], string $app = '4.40.0 (iOS)') use ($tmp, $noSecret): array {
    putenv('CMS_TEST_INPUT=' . json_encode($body === [] ? new stdClass() : $body));
    $p = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v440_req.php', json_encode(['action' => $action] + $query), $method, $app], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $noSecret("api.php $action", $out . $err);
    $status = preg_match('/V440STATUS:(\d+)/', $err, $m) ? (int)$m[1] : 0;
    $d = json_decode($out, true);
    if (!is_array($d)) throw new RuntimeException("$method $action: $err $out");
    if (($d['error'] ?? '') === 'Something went wrong on the server. Nothing was saved.') throw new RuntimeException("$method $action crashed: $err");
    return [$status, $d];
};
$page440 = function (string $name, array $query, ?array $post = null) use ($renderPage, $tmp): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $renderPage($name, $query, $post);
    if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
    return $res;
};
$group440 = function (string $name, string $perms, int $scoped = 0) use ($db): int { $db->prepare('INSERT INTO `groups` (name, perms, own_caseload_only) VALUES (?,?,?)')->execute([$name, $perms, $scoped]); return (int)$db->lastInsertId(); };
$as440 = fn(?int $group) => $db->prepare('UPDATE users SET group_id = ? WHERE id = 1')->execute([$group]);
// The audit log's wording (audit.php's own functions, loaded on their own: the page itself needs a request).
if (!function_exists('audit_action_label')) {
    $auditSrc440 = (string)file_get_contents($root . '/public/audit.php');
    $fs = strpos($auditSrc440, 'function audit_action_subjects('); $fe = strpos($auditSrc440, 'function audit_login_label(');
    if ($fs === false || $fe === false) throw new RuntimeException('Test harness: could not find the audit wording functions in audit.php.');
    eval(substr($auditSrc440, $fs, $fe - $fs));
}
function audit_label440(string $code): string { return audit_action_label($code); }

// Two clients: one on user 1's caseload, one on nobody's; a track and a session each.
$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('Vanessa Quillfeather', 1, 'Active')"); $cA440 = (int)$db->lastInsertId();
$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('V440 Other Synthetic Client', NULL, 'Active')"); $cB440 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate) VALUES (?, 'V440 track', 'V440', 'State VR', 50)")->execute([$cA440]); $tA440 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate) VALUES (?, 'V440 other track', 'V440B', 'State VR', 50)")->execute([$cB440]); $tB440 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO scheduled_sessions (client_id, track_id, user_id, start_at, end_at, status) VALUES (?,?,1,DATE_SUB(NOW(), INTERVAL 2 HOUR),DATE_SUB(NOW(), INTERVAL 1 HOUR),'Scheduled')")->execute([$cA440, $tA440]); $sA440 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO scheduled_sessions (client_id, user_id, start_at, end_at, status) VALUES (?,1,DATE_SUB(NOW(), INTERVAL 2 HOUR),DATE_SUB(NOW(), INTERVAL 1 HOUR),'Scheduled')")->execute([$cB440]); $sB440 = (int)$db->lastInsertId();
$gScoped440 = $group440('V440 scoped', 'clients', 1);
$gNoClients440 = $group440('V440 no clients', 'schedule');
$offMsg440 = 'Session recording is turned off. An administrator can turn it on in AI assistant settings.';

try {
foreach (['ai_enabled' => '1', 'ai_api_key' => $secrets['ai'], 'ai_provider' => 'openai', 'ai_base_url' => '', 'ai_model' => '', 'ai_redact' => '1', 'ai_feat_draft' => '1'] as $k => $v) $setting440($k, $v);
$setting440('recording_enabled', null); $setting440('recording_spoken_notice', null);

/* ---- S1/S2: the settings, off by default, and the app's settings reply ---- */
[$st, $d] = $req440('GET', 'me');
check($st === 200 && ($d['recording'] ?? null) === ['enabled' => false, 'spoken_notice' => true, 'keep_days' => 30, 'calls' => true] && RECORDING_KEEP_DAYS === 30,
    'S1/S2: recording is off by default; me sends recording {enabled false, spoken_notice true, keep_days 30; 4.42.0: calls true once the database can keep a call}');
[$code, $out] = $page440('ai', []);
$recLabel440 = 'Let staff record sessions in the phone and Mac apps, and on the website in Chrome or Edge (in the room, or on a computer a call in Zoom, Teams, FaceTime, Remote Incident Manager or another program together with the staff member\'s microphone; speech is turned into text on the phone or computer, and the audio never leaves it)';   // 4.42.0: the Mac too
$noticeLabel440 = 'Say \'This session is being recorded for case notes.\' when a recording starts';
check(str_contains($out, '<legend>Session recording</legend>')
    && str_contains($out, '<label><input type="checkbox" name="recording_enabled" value="1" > ' . $recLabel440 . '</label>')
    && str_contains($out, '<label><input type="checkbox" name="recording_spoken_notice" value="1" checked> ' . $noticeLabel440 . '</label>'),
    'S1: AI assistant settings has its own fieldset, the hint inside each label, recording unchecked and the spoken notice checked by default');
// Saved with the rest of the form, as an administrator saves it.
$aiForm440 = ['save_ai' => '1', 'ai_enabled' => '1', 'ai_provider' => 'openai', 'ai_model' => '', 'ai_base_url' => '', 'ai_api_key' => '', 'ai_redact' => '1', 'feat' => ['draft' => '1']];
[$code, $out] = $page440('ai', [], $aiForm440 + ['recording_enabled' => '1', 'recording_spoken_notice' => '1']);
[$st, $d] = $req440('GET', 'me');
check(setting('recording_enabled') === '1' && $d['recording'] === ['enabled' => true, 'spoken_notice' => true, 'keep_days' => 30, 'calls' => true]
    && $audits440('recording.config') === 1 && $lastAudit440('recording.config') === 'Session recording in the apps and on the website on (changed); spoken notice on',
    'S1/S2: turning recording on is saved, audited on its own, and the apps read enabled true');
[$code, $out] = $page440('ai', [], $aiForm440 + ['recording_enabled' => '1']);
[$st, $d] = $req440('GET', 'me');
check($d['recording']['spoken_notice'] === false && $audits440('recording.config') === 2 && $lastAudit440('recording.config') === 'Session recording in the apps and on the website on; spoken notice off (changed)',
    'S1: turning the spoken notice off is saved and audited; the apps read spoken_notice false');
[$code, $out] = $page440('ai', [], $aiForm440 + ['recording_enabled' => '1', 'recording_spoken_notice' => '1']);
[$code, $out] = $page440('ai', [], $aiForm440 + ['recording_enabled' => '1', 'recording_spoken_notice' => '1']);
check($audits440('recording.config') === 3,
    'S1: saving without changing either recording setting adds no recording entry');
[$code, $out] = $page440('ai', []);
check(str_contains($out, 'name="recording_enabled" value="1" checked>'), 'S1: the page shows recording as on once saved');

/* ---- S3: recording_consent ---- */
$setting440('recording_enabled', '0');
[$st, $d] = $req440('POST', 'recording_consent', ['client_id' => $cA440, 'idem_key' => $uuid440()]);
check($st === 422 && $d['error'] === $offMsg440 && $audits440('recording.consent') === 0, 'S3: with recording off, recording_consent is refused (422) in the plan\'s words and nothing is audited');
$setting440('recording_enabled', '1');
$consentKey440 = $uuid440();
$before = time();
[$st, $d] = $req440('POST', 'recording_consent', ['client_id' => $cA440, 'track_id' => $tA440, 'session_id' => $sA440, 'idem_key' => $consentKey440]);
$confirmed440 = (string)($d['confirmed_at'] ?? '');
check($st === 200 && $d['ok'] === true && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $confirmed440) === 1 && abs(strtotime($confirmed440) - $before) <= 5
    && $audits440('recording.consent') === 1
    && $lastAudit440('recording.consent') === 'Recording started in the iPhone app; the staff member confirmed everyone on the session agreed to be recorded.'
    && (int)$one440("SELECT entity_id FROM audit_log WHERE action='recording.consent' ORDER BY id DESC LIMIT 1") === $cA440,
    'S3: recording_consent answers confirmed_at (server time, YYYY-MM-DD HH:MM:SS) and audits the client in the plan\'s words');
[$st, $d] = $req440('POST', 'recording_consent', ['client_id' => $cA440, 'track_id' => $tA440, 'session_id' => $sA440, 'idem_key' => $consentKey440]);
check($st === 200 && $d['ok'] === true && $d['confirmed_at'] === $confirmed440 && $audits440('recording.consent') === 1,
    'S3: sent again with the same idem_key, the same confirmed_at comes back and there is still one audit row');
[$st, $d] = $req440('POST', 'recording_consent', ['client_id' => $cA440], [], '4.40.0 (Android)');
check($st === 200 && $audits440('recording.consent') === 2 && str_starts_with($lastAudit440('recording.consent'), 'Recording started in the Android app;'), 'S3: without an idem_key it is recorded; the audit names the app that sent it');
$refusals = [
    [['client_id' => $cA440, 'track_id' => $tB440], 422, 'That training track belongs to a different client.'],
    [['client_id' => $cA440, 'track_id' => 999999], 422, 'That training track was not found.'],
    [['client_id' => $cA440, 'session_id' => $sB440], 422, 'That session belongs to a different client.'],
    [['client_id' => $cA440, 'session_id' => 999999], 422, 'That session was not found.'],
    [[], 422, 'Choose the client this session is with.'],
    [['client_id' => 999999], 404, 'Client not found.'],
];
$allOk = true;
foreach ($refusals as [$body, $want, $msg]) { [$st, $d] = $req440('POST', 'recording_consent', $body + ['idem_key' => $uuid440()]); $allOk = $allOk && $st === $want && ($d['error'] ?? '') === $msg; }
[$st, $d] = $req440('GET', 'recording_consent', [], ['client_id' => $cA440]);
check($allOk && $st === 405 && $audits440('recording.consent') === 2, 'S3: another client\'s (or no) track or session, no client or an unknown one, and GET are refused, with nothing audited');
$as440($gScoped440);
[$st, $d] = $req440('POST', 'recording_consent', ['client_id' => $cB440, 'idem_key' => $uuid440()]);
[$st2, $d2] = $req440('POST', 'recording_consent', ['client_id' => $cA440, 'idem_key' => $uuid440()]);
$as440($gNoClients440);
[$st3, $d3] = $req440('POST', 'recording_consent', ['client_id' => $cA440, 'idem_key' => $uuid440()]);
$as440(null);
check($st === 403 && $d['error'] === 'That client is not on your caseload.' && $st2 === 200 && $st3 === 403 && $audits440('recording.consent') === 3,
    'S3: caseload-scoped staff confirm only for their own clients; staff without client access are refused');

/* ---- S4 and C1: ai_condense_transcript part by part from the app, then ai_generate_note ---- */
$gen440 = fn(string $text, array $extra = []) => $req440('POST', 'ai_generate_note', ['client_id' => $cA440, 'text' => $text, 'note_format' => 'BIRP'] + $extra);
$condense440 = fn(string $text, $part, $parts, array $extra = []) => $req440('POST', 'ai_condense_transcript', ['client_id' => $cA440, 'text' => $text, 'part' => $part, 'parts' => $parts] + $extra);
$tooLong440 = 'That recording is too long to turn into one note. Split the session into shorter recordings.';
// Without source, the 20,000-character limit and its message are unchanged.
[$st, $d] = $gen440(str_repeat('a', 20001));
check($st === 422 && $d['error'] === 'The session notes is too long (maximum 20000 characters).', 'S4: without source the limit stays 20,000 characters, with its message');
$queue440([$noteJson440]);
[$st, $d] = $gen440('Plain synthetic notes.');
check($st === 200 && $d['sections'][0] === 'Synthetic behavior' && count($sent440()) === 1 && $lastAudit440('ai.draft') === 'case note generator (mobile)', 'S4: a 4.39.0-style request (no source) works and is audited as before');
// A transcript (or the joined condensed parts) up to 24,000 characters: one AI call, redacted.
$sentence440 = 'Vanessa Quillfeather practised moving by heading with the H key and found the landmarks list hard. ';
$at24k440 = mb_substr(str_repeat($sentence440, 300), 0, 23999) . '.';
$queue440([$noteJson440]);
[$st, $d] = $gen440($at24k440, ['source' => 'recording']);
$s = $sent440();
check(mb_strlen($at24k440) === 24000 && $st === 200 && $d['format'] === 'BIRP' && $d['sections'][3] === 'Synthetic plan' && count($s) === 1
    && str_contains($s[0][1], 'practised moving by heading') && !str_contains($s[0][1], 'Quillfeather') && str_contains($s[0][0], 'case note')
    && $lastAudit440('ai.draft') === 'case note generator from a session recording (mobile), 24,000 characters',
    'C1: source "recording" takes 24,000 characters in exactly one AI call, redacted, audited as from a session recording');
$queue440([]);
[$st, $d] = $gen440($at24k440 . 'x', ['source' => 'recording']);
check($st === 422 && $d['error'] === $tooLong440 && $sent440() === [], 'C1: 24,001 characters with source "recording" is refused in the plan\'s words, with nothing sent');
// The app's parts: 1 to 18,000 characters each, part 1..parts, at most 20 parts (F1: a 6-hour recording).
$part440 = mb_substr(str_repeat($sentence440, 200), 0, 18000);
$queue440(['Condensed part 20 of the session.']);
[$st, $d] = $condense440($part440, 20, 20);
$s = $sent440();
check($st === 200 && $d === ['ok' => true, 'text' => 'Condensed part 20 of the session.', 'shortened' => false] && count($s) === 1
    && str_starts_with($s[0][0], 'This is part 20 of 20 of a transcript of a session between a staff member and a client of an assistive technology and vocational rehabilitation service. Write down every fact, skill practised, problem, decision, plan and follow-up in plain sentences. Leave out small talk. Do not add anything that was not said. Use at most 900 characters.')
    && str_contains($s[0][1], '[CLIENT]') && !str_contains($s[0][1], 'Quillfeather') && !str_contains($s[0][1], 'Vanessa')
    && $lastAudit440('ai.draft') === 'session recording condensed, part 20 of 20 (mobile)',
    'C1/F1: ai_condense_transcript takes part 20 of 20 (18,000 characters): one redacted call with the condense prompt and its share of 18,000 characters, audited');
$queue440(['Condensed.']);
[$st, $d] = $condense440('Short part.', 1, 1);
check($st === 200 && str_contains($sent440()[0][0], 'Use at most 18000 characters.'), 'C1: a single part may use all 18,000 characters');
$queue440([]);
$bad = [
    [[$part440, 1, 21], $tooLong440],
    [[$part440 . 'x', 1, 2], 'The part of the transcript (text) is too long (maximum 18,000 characters).'],
    [['', 1, 2], 'Send the part of the transcript to condense (text).'],
    [['Part.', 3, 2], 'The part number (part) must be a whole number from 1 to 2.'],
    [['Part.', 0, 2], 'The part number (part) must be a whole number from 1 to 2.'],
    [['Part.', '1', 2], 'The part number (part) must be a whole number from 1 to 2.'],
    [['Part.', 1, 0], 'The number of parts (parts) must be a whole number from 1 to 20.'],
];
$failed = [];
foreach ($bad as [[$t, $pn, $pp], $msg]) { [$st, $d] = $condense440($t, $pn, $pp); if ($st !== 422 || ($d['error'] ?? '') !== $msg) $failed[] = "$pn/$pp: $st " . ($d['error'] ?? ''); }
check($failed === [] && $sent440() === [], 'C1/F1: 21 parts, a part over 18,000 characters, an empty part and a wrong part number are refused (422) with nothing sent' . ($failed ? ': ' . implode('; ', $failed) : ''));
// F2: a reply longer than its share is sent back once to be shortened (4.48.0) and, if it is still too
// long, cut at the last sentence end (else the last space), so 20 joined parts never pass 18,000 characters.
$long440 = str_repeat('Synthetic fact about the heading keys was noted. ', 40);
$noStop440 = str_repeat('synthetic words without any stop ', 60);
$queue440([$long440, $long440, $noStop440, $noStop440]);
[$st, $d] = $condense440('A part.', 1, 20);
[$st2, $d2] = $condense440('A part.', 2, 20);
$t1 = $d['text'] ?? ''; $t2 = $d2['text'] ?? '';
check($st === 200 && $st2 === 200 && $d['shortened'] === true && $d2['shortened'] === true && count($sent440()) === 4 && mb_strlen($long440) > 900 && mb_strlen($t1) <= 900 && mb_strlen($t1) > 850 && str_ends_with($t1, 'noted.') && str_starts_with(trim($long440), $t1)
    && mb_strlen($t2) <= 900 && mb_strlen($t2) > 850 && str_ends_with($t2, 'stop') && str_starts_with($noStop440, $t2)
    && mb_strlen(str_repeat($t1 . "\n\n", 20)) <= 18000 + 40,
    'F2: a condensed part still over-long when asked again is cut to its 900-character share at the last sentence end, or the last space when there is none, and the reply says it was shortened');
$queue440([['content' => 'Cut off', 'finish' => 'length']]);
[$st, $d] = $condense440('A part.', 2, 3);
check($st >= 400 && $d['error'] === 'Part 2 of the recording could not be condensed in full. Try again.', 'C1: a part cut off at the token limit is refused, so the app tries it again');
[$st, $d] = $req440('GET', 'ai_condense_transcript', [], ['client_id' => $cA440]);
$as440($gScoped440);
[$st2, $d2] = $req440('POST', 'ai_condense_transcript', ['client_id' => $cB440, 'text' => 'A part.', 'part' => 1, 'parts' => 2]);
$as440(null);
$setting440('ai_feat_draft', '0');
[$st3, $d3] = $condense440('A part.', 1, 2);
$setting440('ai_feat_draft', '1');
check($st === 405 && $st2 === 403 && $d2['error'] === 'That client is not on your caseload.' && $st3 >= 400 && $d3['error'] === 'That AI feature is turned off.',
    'C1: GET is refused; caseload-scoped staff condense only their own clients\' recordings; the AI draft feature is needed');
// With redaction off, the part is sent as it is (the setting the website describes).
$setting440('ai_redact', '0');
$queue440(['Condensed.']);
[$st, $d] = $condense440($part440, 1, 2);
$setting440('ai_redact', '1');
check($st === 200 && str_contains($sent440()[0][1], 'Quillfeather'), 'C1: redaction is the generator\'s own: with it turned off, the part is sent as it is');
// C2: turning recording off stops only new recordings.
$setting440('recording_enabled', '0');
$queue440(['Condensed.', $noteJson440]);
[$st, $d] = $condense440('A part.', 1, 2);
[$st2, $d2] = $gen440('A short synthetic transcript.', ['source' => 'recording']);
$setting440('recording_enabled', '1');
check($st === 200 && $st2 === 200 && $d2['sections'][0] === 'Synthetic behavior', 'C2: with recording off, condensing and generating a note from a recording made earlier still work');

/* ---- S5/S6: add_note with a recording ---- */
$notes440 = fn(): int => (int)$one440("SELECT COUNT(*) FROM client_notes WHERE client_id = $cA440");
$recs440 = fn(): int => (int)$one440('SELECT COUNT(*) FROM note_recordings');
$recAt440 = date('Y-m-d H:i:s', time() - 3 * 3600 - 125);
$consentAt440 = date('Y-m-d H:i:s', time() - 3 * 3600 - 130);
$recording440 = ['recorded_at' => $recAt440, 'duration_seconds' => 3900, 'consent_confirmed_at' => $consentAt440, 'spoken_notice' => true];
$noteBody440 = fn(array $extra = []) => array_replace(['client_id' => $cA440, 'track_id' => $tA440, 'subject' => 'V440 recorded session', 'note_format' => 'BIRP',
    'sec1' => 'Synthetic behavior', 'sec2' => 'Synthetic intervention', 'sec3' => 'Synthetic response', 'sec4' => 'Synthetic plan', 'idem_key' => $uuid440()], $extra);
$setting440('recording_enabled', '0');
$offKey440 = $uuid440();
[$st, $d] = $req440('POST', 'add_note', $noteBody440(['recording' => $recording440, 'idem_key' => $offKey440, 'subject' => 'V440 note while off']));
$setting440('recording_enabled', '1');
$offNote440 = (int)$one440('SELECT id FROM client_notes WHERE idem_key = ' . $db->quote($offKey440));
check($st === 200 && $offNote440 > 0 && ($d['id'] ?? null) === $offNote440 && (int)$one440("SELECT COUNT(*) FROM note_recordings WHERE note_id = $offNote440") === 1,
    'C2/C4: with recording off, a note from a recording made earlier is still saved with its row; the reply gives the note id');
$db->exec("DELETE FROM client_notes WHERE id = $offNote440");
$nBefore = $notes440();
$bad440 = [
    'recording' => [['recording' => ['not', 'an', 'object']], '(recording)'],
    'recorded_at format' => [['recording' => ['recorded_at' => str_replace(' ', 'T', $recAt440)] + $recording440], '(recorded_at)'],
    'recorded_at impossible' => [['recording' => ['recorded_at' => '2026-02-30 10:00:00'] + $recording440], '(recorded_at)'],
    'recorded_at future' => [['recording' => ['recorded_at' => date('Y-m-d H:i:s', time() + 600), 'consent_confirmed_at' => date('Y-m-d H:i:s', time() + 600)] + $recording440], 'The recording time (recorded_at) is in the future.'],
    'recorded_at old' => [['recording' => ['recorded_at' => date('Y-m-d H:i:s', time() - 62 * 86400), 'consent_confirmed_at' => date('Y-m-d H:i:s', time() - 62 * 86400)] + $recording440], 'The recording time (recorded_at) is more than 61 days ago'],
    'consent 12 hours before' => [['recording' => ['consent_confirmed_at' => date('Y-m-d H:i:s', strtotime($recAt440) - 12 * 3600 - 1)] + $recording440], '(consent_confirmed_at) is more than 12 hours before the recording started'],
    'duration zero' => [['recording' => ['duration_seconds' => 0] + $recording440], '(duration_seconds)'],
    'duration over 6 hours' => [['recording' => ['duration_seconds' => 21601] + $recording440], '(duration_seconds)'],
    'duration as text' => [['recording' => ['duration_seconds' => '3900'] + $recording440], '(duration_seconds)'],
    'consent format' => [['recording' => ['consent_confirmed_at' => 'yesterday'] + $recording440], '(consent_confirmed_at)'],
    'consent after the start' => [['recording' => ['consent_confirmed_at' => date('Y-m-d H:i:s', strtotime($recAt440) + 61)] + $recording440], '(consent_confirmed_at) must be before the recording started'],
    'spoken_notice' => [['recording' => ['spoken_notice' => 'yes'] + $recording440], '(spoken_notice)'],
];
$failed = [];
foreach ($bad440 as $what => [$extra, $msg]) {
    [$st, $d] = $req440('POST', 'add_note', $noteBody440($extra));
    if ($st !== 422 || !str_contains((string)($d['error'] ?? ''), $msg)) $failed[] = "$what: $st " . ($d['error'] ?? '');
}
check($failed === [] && $notes440() === $nBefore && $recs440() === 0, 'S6: each invalid recording value is refused (422) with a sentence naming its field, and nothing is saved' . ($failed ? ': ' . implode('; ', $failed) : ''));
// At the edges: consent a minute after or 12 hours before the start, 1 second and the full 6 hours, a recording from 61 days ago (30 on the phone, 31 in the queue).
$edgeOk = true;
foreach ([['consent_confirmed_at' => date('Y-m-d H:i:s', strtotime($recAt440) + 60)], ['consent_confirmed_at' => date('Y-m-d H:i:s', strtotime($recAt440) - 12 * 3600)],
          ['duration_seconds' => 21600], ['duration_seconds' => 1],
          ['recorded_at' => date('Y-m-d H:i:s', time() - 61 * 86400 + 120), 'consent_confirmed_at' => date('Y-m-d H:i:s', time() - 61 * 86400 + 100)]] as $edge) {
    [$st, $d] = $req440('POST', 'add_note', $noteBody440(['recording' => $edge + $recording440]));
    $edgeOk = $edgeOk && $st === 200;
}
check($edgeOk && $recs440() === 5, 'C3/S6: consent from 12 hours before to a minute after the start, 1 second to 6 hours, and a recording up to 61 days old are accepted');
$db->exec('DELETE FROM client_notes WHERE id IN (SELECT note_id FROM note_recordings)');
check($recs440() === 0, 'S5: deleting a note deletes its recording row with it');
// The addendum refusal.
$db->prepare("INSERT INTO client_notes (client_id, subject, body, author_id) VALUES (?, 'V440 parent note', 'Synthetic', 1)")->execute([$cA440]); $parent440 = (int)$db->lastInsertId();
$nBefore = $notes440();
[$st, $d] = $req440('POST', 'add_note', $noteBody440(['addendum_to' => $parent440, 'recording' => $recording440]));
check($st === 422 && $d['error'] === 'A session recording cannot be attached to an addendum. Save it as a new note instead.' && $notes440() === $nBefore, 'S6: a recording on an addendum is refused');
// The note and its row are saved together: a failure saving the row saves no note.
$recAudits440 = $audits440('note.recording');   // those accepted above
$db->exec("CREATE TRIGGER test_recording_failure BEFORE INSERT ON note_recordings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic recording failure'");
[$st, $d] = $req440('POST', 'add_note', $noteBody440(['recording' => $recording440]));
$db->exec('DROP TRIGGER test_recording_failure');
check($st >= 400 && $notes440() === $nBefore && $recs440() === 0 && $audits440('note.recording') === $recAudits440, 'S6: when the recording row cannot be saved, the note is not saved either');
// Saved: one note, one row, one audit entry; a retry with the same idem_key adds nothing.
$noteKey440 = $uuid440();
$good440 = $noteBody440(['recording' => $recording440, 'idem_key' => $noteKey440]);
[$st, $d] = $req440('POST', 'add_note', $good440);
[$st2, $d2] = $req440('POST', 'add_note', $good440);
$recNote440 = (int)$one440('SELECT id FROM client_notes WHERE idem_key = ' . $db->quote($noteKey440));
$row440 = $db->query("SELECT * FROM note_recordings WHERE note_id = $recNote440")->fetch();
check($st === 200 && $d['ok'] === true && $d['id'] === $recNote440 && $st2 === 200 && !empty($d2['deduplicated']) && $d2['id'] === $recNote440 && $notes440() === $nBefore + 1 && $recs440() === 1 && $row440
    && $row440['recorded_at'] === $recAt440 && (int)$row440['duration_seconds'] === 3900 && $row440['consent_confirmed_at'] === $consentAt440 && (int)$row440['spoken_notice'] === 1
    && $row440['app'] === 'iPhone app' && (int)$row440['recorded_by'] === 1 && $audits440('note.recording') === $recAudits440 + 1,
    'S6/C4: a note with a recording saves one note and one recording row and replies its id; sent again with its idem_key it adds neither and replies the same id');
check($lastAudit440('note.recording') === 'Case note drafted from a session recording made in the iPhone app on ' . fmt_date($recAt440) . ' (1 h 5 min). Everyone on the session agreed to be recorded (confirmed ' . fmt_datetime($consentAt440) . ').'
    && (int)$one440("SELECT entity_id FROM audit_log WHERE action='note.recording' ORDER BY id DESC LIMIT 1") === $cA440
    && audit_label440('note.recording') === 'Case note: drafted from a session recording' && audit_label440('recording.consent') === 'Session recording: everyone agreed to be recorded'
    && audit_label440('sms.consent') === 'sms.consent' && audit_label440('recording.config') === 'Session recording: settings changed',
    'S6: the audit entry on the client is in the plan\'s words, and the audit log labels the new entries (another subject\'s "consent" keeps its wording)');
// A 4.39.0-style note (no recording, or recording null) is saved as before.
[$st, $d] = $req440('POST', 'add_note', $noteBody440(['subject' => 'V440 plain note']));
[$st2, $d2] = $req440('POST', 'add_note', $noteBody440(['subject' => 'V440 null recording', 'recording' => null]));
check($st === 200 && $st2 === 200 && $recs440() === 1, 'S6: a note without a recording (or with recording null) is saved as before');
// Caseload scoping still applies first.
$as440($gScoped440);
[$st, $d] = $req440('POST', 'add_note', $noteBody440(['client_id' => $cB440, 'track_id' => null, 'recording' => $recording440]));
$as440(null);
check($st === 403 && $recs440() === 1, 'S6: caseload-scoped staff cannot add a recorded note for another caseload\'s client');

/* ---- S7: the summary line, in the apps and on the website ---- */
$summary440 = 'Drafted from a session recording made in the iPhone app on ' . fmt_date($recAt440) . ' (1 hour 5 minutes). Everyone on the session agreed to be recorded (confirmed by '
    . $adminName440 . ' at ' . date('g:i A', strtotime($consentAt440)) . '). The recording stayed on that phone.';
[$st, $d] = $req440('GET', 'client', [], ['id' => $cA440]);
$byId = array_column($d['notes'], null, 'id');
// 4.45.0 (WCAG 3.1.4): the apps are sent the line with the month in full; the website's pages keep $summary440.
$summaryApp440 = str_replace(' on ' . fmt_date($recAt440) . ' (', ' on ' . date('F j, Y', strtotime($recAt440)) . ' (', $summary440);
$expect440 = ['recorded_at' => $recAt440, 'duration_seconds' => 3900, 'consent_confirmed_at' => $consentAt440, 'spoken_notice' => true, 'app' => 'iPhone app', 'recorded_by_name' => $adminName440, 'summary' => $summaryApp440,
    'mode' => 'room', 'call_source' => null];   // 4.42.0: an iPhone recording (no mode sent) is the room
check($st === 200 && ($byId[$recNote440]['recording'] ?? null) === $expect440 && str_contains($summaryApp440, ' on ' . date('F j, Y', strtotime($recAt440)) . ' (1 hour 5 minutes)') && array_key_exists('recording', $byId[$parent440]) && $byId[$parent440]['recording'] === null,
    'S7: the client action sends each note\'s recording (with its summary line), null for a note without one');
[$st, $d] = $req440('GET', 'track_notes', [], ['track_id' => $tA440]);
$byId = array_column($d['notes'], null, 'id');
check($st === 200 && ($byId[$recNote440]['recording'] ?? null) === $expect440, 'S7: track_notes sends it too');
check(recording_duration_words(59) === 'under a minute' && recording_duration_words(60) === '1 minute' && recording_duration_words(3600) === '1 hour' && recording_duration_words(7322) === '2 hours 2 minutes'
    && recording_duration_short(3900) === '1 h 5 min', 'S7: lengths are written in words in the line and short in the audit log');
[$code, $out] = $page440('client', ['id' => $cA440, 'tab' => 'notes']);
check(preg_match('~<h3>V440 recorded session<span class="muted">, [^<]+</span></h3>\s*<p class="note-recording">' . preg_quote(h($summary440), '~') . '</p>~', $out) === 1
    && substr_count($out, 'class="note-recording"') === 1, 'S7: the client page shows the line under the note\'s heading, once, and only for that note');
[$code, $out] = $page440('track', ['id' => $tA440]);
check(preg_match('~<h3>V440 recorded session<span class="muted">, [^<]+</span></h3>\s*<p class="note-recording">' . preg_quote(h($summary440), '~') . '</p>~', $out) === 1,
    'S7: the track page shows it under the note\'s heading');
check(str_contains(client_records_copy_html($cA440), '<h3>V440 recorded session</h3><p>' . h($summary440) . '</p>'), 'S7/S8: the client\'s copy of their records says so under the note');
require_once $root . '/public/inc/client_export.php';
$export440 = client_export_records($db, $cA440, ['id' => 1, 'role' => 'admin']);
check(count($export440['note_recordings'] ?? []) === 1 && (int)$export440['note_recordings'][0]['note_id'] === $recNote440 && (int)$export440['note_recordings'][0]['duration_seconds'] === 3900,
    'S8: the client\'s records export includes the recording rows');
[$code, $out, $err] = $renderPage('client_export', ['id' => $cA440]);
file_put_contents($tmp . '/v440_export.zip', $out);
$zip440 = new ZipArchive(); $exportHtml440 = '';
if ($zip440->open($tmp . '/v440_export.zip') === true) {
    for ($i = 0; $i < $zip440->numFiles; $i++) { $nm = (string)$zip440->getNameIndex($i); if (preg_match('~^client_file_.*\.html$~', $nm)) $exportHtml440 = (string)$zip440->getFromIndex($i); }
    $zip440->close();
}
@unlink($tmp . '/v440_export.zip');
check($code === 0 && $err === '' && str_starts_with($out, 'PK') && str_contains($exportHtml440, h($summary440)),
    'S7: the client export\'s notes (the document its PDF is made from) carry the summary line' . ($err ? ": $err" : ''));
// The person who recorded it has left: the line says so instead of a name.
$db->exec("INSERT INTO users (name, email, password_hash, role) VALUES ('V440 Leaver', 'v440-leaver@example.test', 'x', 'instructor')"); $leaver440 = (int)$db->lastInsertId();
$db->exec("UPDATE note_recordings SET recorded_by = $leaver440 WHERE note_id = $recNote440");
$db->exec("DELETE FROM users WHERE id = $leaver440");
[$st, $d] = $req440('GET', 'client', [], ['id' => $cA440]);
$r = array_column($d['notes'], null, 'id')[$recNote440]['recording'];
check($r['recorded_by_name'] === null && str_contains($r['summary'], '(confirmed by a staff member who has since left at '), 'S7: when the person who recorded it is removed, the row stays and the line names no one');
$db->exec("UPDATE note_recordings SET recorded_by = 1 WHERE note_id = $recNote440");

/* ---- S8: the trash, the merge, the privacy notice and vendor agreements ---- */
check(trash_row('client_notes', $recNote440, 1, 'V440 recorded session') && $recs440() === 0, 'S5: a note moved to the trash takes its recording row with it');
$trashId440 = (int)$one440("SELECT id FROM trash WHERE entity = 'client_notes' AND entity_id = $recNote440");
restore_trash($trashId440);
$back440 = $db->query("SELECT * FROM note_recordings WHERE note_id = $recNote440")->fetch();
check($back440 && $back440['recorded_at'] === $recAt440 && (int)$back440['recorded_by'] === 1 && (int)$back440['duration_seconds'] === 3900, 'S5: restoring the note from the trash brings its recording back');
require_once $root . '/public/inc/client_merge.php';
check(!in_array('note_recordings', CLIENT_MERGE_TABLES, true) && (int)$one440("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='note_recordings' AND REFERENCED_TABLE_NAME='clients'") === 0,
    'S8: a recording row has no client of its own: it follows its note through a client merge');
// privacy.php loads inc/ai.php itself, so it is rendered with the real core (no AI call is made from here on).
file_put_contents($tmp . '/core.php', $originalCore440);
[$code, $out] = $page440('privacy', []);
check(str_contains($out, 'The recording is made and kept only on the staff member\'s phone or Mac, for 30 days') && str_contains($out, 'The phone or Mac turns the speech into text itself. Only that text goes to')   // 4.42.0: or Mac
    && str_contains($out, 'only when the staff member chooses Generate'), 'S8: with recording on, the privacy notice says where recordings are kept, for how long, and what goes to the AI provider');
[$code, $out] = $page440('vendors', []);
check(str_contains($out, 'Session recordings in the iPhone and Mac apps, including calls recorded on a Mac, are made and kept only on the staff member\'s phone or Mac for 30 days and turned into text there'), 'S8: the vendor agreements page says the same (4.42.0: the Mac too)');
putenv('CMS_TEST_ANON=1'); putenv('CMS_TEST_SESSION=' . json_encode(['lang' => 'es']));
[$code, $out] = $page440('privacy', ['lang' => 'es']);
putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
check(str_contains($out, 'La grabación se hace y se guarda solo en el teléfono o la Mac del miembro del personal, durante 30 días') && str_contains($out, 'El teléfono o la Mac misma convierte la voz en texto. Solo ese texto va a'),   // 4.42.0: or Mac
    'S8: the Spanish privacy notice says the same with recording on');
$setting440('recording_enabled', '0');
[$code, $out] = $page440('privacy', []);
check(!str_contains($out, 'only on the staff member\'s phone'), 'S8: with recording off, the privacy notice does not describe it');
$setting440('recording_enabled', '1');

/* ---- S5: the table, its migration and the schema version ---- */
check(file_get_contents($root . '/dist/migrations/mig_4.40.0.sql') === file_get_contents($root . '/public/inc/migrations/mig_4.40.0.sql') && version_compare(DB_SCHEMA_VERSION, '4.40.0', '>='),
    'S5: the migration ships in both places and the files need database 4.40.0 or later');
$fks440 = $db->query("SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='note_recordings' ORDER BY CONSTRAINT_NAME")->fetchAll(PDO::FETCH_NUM);
check($fks440 === [['fk_noterec_note', 'client_notes', 'CASCADE'], ['fk_noterec_user', 'users', 'SET NULL']]
    && (int)$one440("SELECT NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='note_recordings' AND INDEX_NAME='note_id'") === 0
    && !$one440("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='note_recordings' AND COLUMN_NAME IN ('audio','transcript','path','text')"),
    'S5: one row per note, deleted with its note, kept (naming no one) when its recorder is removed; no audio or transcript column');
} finally {
    file_put_contents($tmp . '/core.php', $originalCore440);
    @unlink($queueFile440); @unlink($logFile440);
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin440['role'], $admin440['group_id']]);
    $db->exec('DELETE FROM settings');
    $restore440 = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings440 as $name => $value) $restore440->execute([$name, $value]);
    $db->exec('DELETE FROM `groups` WHERE name LIKE ' . $db->quote('V440 %'));
    $db->exec("DELETE FROM trash WHERE entity = 'client_notes' AND label LIKE 'V440 %'");
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'idem:%' OR email LIKE 'ai-%'");
    putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_INPUT');
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings440 && file_get_contents($tmp . '/core.php') === $originalCore440,
    'v440: every setting and the temporary core are as they were before this file');
