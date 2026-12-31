<?php
// Included by full_schema.php after neutral_pronoun_cases.php, against its synthetic database only:
// the website's part of the 2026-12-31 audit (4.49.0). 15: a recording on a day that already has
// hours on the track is still offered its own, with a note that they would be added. 16: the
// website's own recorder is offered the session's hours in the note form, reviewed and logged with
// the note. 20: "A task was added" is said only when one was. 21: completing a session counts
// hours that are already on an invoice. 23a: a date after today gets the "in the future" message,
// also on December 31. (24, the wording of AI drafts, is in neutral_pronoun_cases.php; the
// recorder's own behaviour for 13 and 14 is in recorder.test.cjs and recorder_page.test.cjs.)
// Every app request goes through api.php's own input parsing; the website's pages are rendered as
// the full_schema harness renders them. The AI provider is never called: its transport is
// substituted as v448 does. Synthetic people only; every setting and the temporary core are put back.
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$settings449f = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin449f = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
$db->exec("DELETE FROM login_attempts");
$sessionAdd449f = ['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())];
putenv('CMS_TEST_SESSION_ADD=' . json_encode($sessionAdd449f));
$auditFrom449f = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$audits449f = fn(string $action, string $like = '%'): int => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom449f . ' AND action=' . $db->quote($action) . ' AND detail LIKE ' . $db->quote($like))->fetchColumn();
$one449f = fn(string $sql) => $db->query($sql)->fetchColumn();
$uuid449f = fn(): string => strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)));

$originalCore449f = file_get_contents($tmp . '/core.php');
$aiSource449f = file_get_contents($root . '/public/inc/ai.php');
$aiStart449f = strpos($aiSource449f, 'function ai_http('); $aiEnd449f = $aiStart449f === false ? false : strpos($aiSource449f, "/**\n * Send a system", $aiStart449f);
if ($aiStart449f === false || $aiEnd449f === false) throw new RuntimeException('Test harness: could not locate ai_http() in inc/ai.php. Refusing to continue: the real network transport would be used.');
$queueFile449f = $tmp . '/ai449f_queue.json'; $logFile449f = $tmp . '/ai449f_sent.jsonl';
$stub449f = 'function ai_http(string $url,array $headers,string $body): array { file_put_contents(' . var_export($logFile449f, true) . ', $body . "\n", FILE_APPEND);'
    . ' $q = json_decode((string)@file_get_contents(' . var_export($queueFile449f, true) . '), true) ?: []; $r = array_shift($q) ?? ["content" => "Synthetic reply", "finish" => "stop"];'
    . ' file_put_contents(' . var_export($queueFile449f, true) . ', json_encode($q));'
    . ' return [200,["choices"=>[["message"=>["content"=>$r["content"]],"finish_reason"=>$r["finish"]]]],""]; }' . "\n\n";
file_put_contents($tmp . '/ai449f.php', substr($aiSource449f, 0, $aiStart449f) . $stub449f . substr($aiSource449f, $aiEnd449f));
file_put_contents($tmp . '/core.php', swap_required(var_export($root . '/public/inc', true) . " . '/ai.php'", var_export($tmp . '/ai449f.php', true), $originalCore449f, 'the temporary core.php (AI transport stub)'));
$queue449f = function (array $replies) use ($queueFile449f, $logFile449f): void {
    file_put_contents($queueFile449f, json_encode(array_map(fn($r) => is_array($r) ? $r : ['content' => $r, 'finish' => 'stop'], $replies)));
    @unlink($logFile449f);
};
$sent449f = function () use ($logFile449f): array {
    $out = [];
    foreach (array_filter(explode("\n", (string)@file_get_contents($logFile449f))) as $line) { $b = json_decode($line, true); $out[] = [(string)($b['messages'][0]['content'] ?? ''), (string)($b['messages'][1]['content'] ?? '')]; }
    return $out;
};
$page449f = function (string $name, array $query, ?array $post = null) use ($renderPage, $tmp): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $renderPage($name, $query, $post);
    if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
    $sess = '';
    foreach (glob($tmp . '/sess_*') ?: [] as $f) $sess .= (string)file_get_contents($f);
    return [$res[0], $res[1], $sess];
};
file_put_contents($tmp . '/v449f_req.php', '<?php register_shutdown_function(function () { fwrite(STDERR, "\nV449FSTATUS:" . (int)http_response_code()); }); $_GET = json_decode($argv[1], true); $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . str_repeat("a", 64); $_SERVER["REQUEST_METHOD"] = $argv[2]; $_SERVER["HTTP_X_APP_VERSION"] = "Mac 4.49.0 (87)"; require ' . var_export($tmp . '/api.php', true) . ';');
$req449f = function (string $method, string $action, array $body = [], array $query = []) use ($tmp, $noSecret): array {
    putenv('CMS_TEST_INPUT=' . json_encode($body === [] ? new stdClass() : $body));
    $p = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v449f_req.php', json_encode(['action' => $action] + $query), $method], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $noSecret("api.php $action", $out . $err);
    $status = preg_match('/V449FSTATUS:(\d+)/', $err, $m) ? (int)$m[1] : 0;
    $d = json_decode($out, true);
    if (!is_array($d)) throw new RuntimeException("$method $action: $err $out");
    if (($d['error'] ?? '') === 'Something went wrong on the server. Nothing was saved.') throw new RuntimeException("$method $action crashed: $err");
    return [$status, $d];
};

$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('Perpetua Marlowick', 1, 'Active')"); $c449f = (int)$db->lastInsertId();
$track449f = function (string $title, string $status = 'Active', float $rate = 50) use ($db, $c449f): int {
    $db->prepare("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate, status) VALUES (?, ?, 'V449F', 'State VR', ?, ?)")->execute([$c449f, $title, $rate, $status]);
    return (int)$db->lastInsertId();
};
$tA449f = $track449f('V449F screen reader track'); $tB449f = $track449f('V449F braille track'); $tDone449f = $track449f('V449F finished track', 'Completed'); $tNoRate449f = $track449f('V449F track without a rate', 'Active', 0);
$log449f = function (int $track, string $day, float $hours, int $billed = 0) use ($db): int {
    $db->prepare("INSERT INTO work_logs (track_id, work_date, hours, description, created_by, hourly_rate, is_billed) VALUES (?, ?, ?, 'V449F logged before', 1, 50, ?)")->execute([$track, $day, $hours, $billed]);
    return (int)$db->lastInsertId();
};
$logs449f = fn(int $track): array => array_map('floatval', $db->query("SELECT hours FROM work_logs WHERE track_id = $track ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
$notes449f = fn(): int => (int)$db->query("SELECT COUNT(*) FROM client_notes WHERE client_id = $c449f")->fetchColumn();
$tasks449f = fn(): int => (int)$db->query("SELECT COUNT(*) FROM tasks WHERE client_id = $c449f")->fetchColumn();

try {
foreach (['ai_enabled' => '1', 'ai_api_key' => $secrets['ai'], 'ai_provider' => 'openai', 'ai_base_url' => '', 'ai_model' => '', 'ai_redact' => '1', 'ai_feat_draft' => '1', 'recording_enabled' => '1', 'recording_spoken_notice' => '1'] as $k => $v)
    $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$k, $v]);

/* ---- 15: hours already logged that day no longer stop a recording's own hours ---- */
$at449f = date('Y-m-d H:i:s', time() - 7200); $day449f = date('Y-m-d', time() - 7200); $dayWords449f = fmt_date_words($day449f);
$sug449f = fn(int $track, int $seconds = 4400, bool $forSession = false) => session_update_hours_suggest($c449f, $track, $forSession, $seconds, $day449f, 'Training session');
$want449f = ['hours' => 1.25, 'date' => $day449f, 'description' => 'Training session'];
check($sug449f($tA449f) === ['hours' => $want449f, 'note' => null], '15: a recording on a day with no hours on the track is offered its hours, with no note');
$l1 = $log449f($tA449f, $day449f, 1, 1);
check($sug449f($tA449f) === ['hours' => $want449f, 'note' => '1 hour is already logged on this track for that day. These hours would be added to them.'],
    '15: with one hour already logged that day (here already invoiced) the recording is still offered its own hours, and the note says 1 hour is logged and these would be added');
$l2 = $log449f($tA449f, $day449f, 0.75);
$log449f($tA449f, date('Y-m-d', time() - 7200 - 5 * 86400), 3); $log449f($tB449f, $day449f, 2);
check($sug449f($tA449f) === ['hours' => $want449f, 'note' => '1.75 hours are already logged on this track for that day. These hours would be added to them.'],
    '15: the note adds up that day\'s hours on that track only (1 and 0.75 are 1.75 hours), not another day\'s or another track\'s');
check($sug449f($tDone449f) === ['hours' => null, 'note' => 'This track is not active, so no hours are suggested from the recording.']
    && $sug449f($tA449f, 300) === ['hours' => null, 'note' => 'The recording is under 8 minutes, so no hours are suggested from it.']
    && $sug449f($tA449f, 4400, true) === ['hours' => null, 'note' => null] && $sug449f(0) === ['hours' => null, 'note' => null],
    '15: every other reason for no hours is as before: a track that is not active and a recording under 8 minutes say why; a scheduled session\'s note and a note without a track are offered none');
[$st, $d] = $req449f('GET', 'session_hours_suggest', [], ['track_id' => (string)$tA449f, 'duration_seconds' => '4400', 'recorded_at' => $at449f]);
check($st === 200 && $d['hours'] === $want449f && $d['hours_note'] === '1.75 hours are already logged on this track for that day. These hours would be added to them.',
    '15: the apps\' session_hours_suggest reply carries both the hours and the note');
$recording449f = ['recorded_at' => $at449f, 'duration_seconds' => 4400, 'consent_confirmed_at' => date('Y-m-d H:i:s', time() - 7260), 'spoken_notice' => true];
[$st, $d] = $req449f('POST', 'add_note', ['client_id' => $c449f, 'subject' => 'V449F second recording that day', 'body' => 'Synthetic note', 'track_id' => $tA449f, 'idem_key' => $uuid449f(), 'recording' => $recording449f,
    'session_hours' => ['hours' => 1.25, 'description' => 'Second half of the session']]);
check($st === 200 && $d['hours_logged'] === 1.25 && $d['hours_error'] === null && $d['warning'] === null
    && array_slice($logs449f($tA449f), -1) === [1.25] && (int)$one449f("SELECT COUNT(*) FROM work_logs WHERE track_id = $tA449f AND work_date = " . $db->quote($day449f)) === 3
    && (int)$one449f("SELECT COUNT(*) FROM tasks WHERE auto_key = 'note-hours-" . (int)$d['id'] . "'") === 0,
    '15: an app\'s note for the second recording that day has its hours logged beside the ones already there, and no reminder task is made');
$db->exec("DELETE FROM work_logs WHERE track_id IN ($tA449f, $tB449f)");

/* ---- 16: the website's own recorder is offered the session's hours ---- */
$rec449f = ['rec_at' => $at449f, 'rec_seconds' => '4400', 'rec_consent' => $at449f, 'rec_spoken' => '1', 'rec_mode' => 'room', 'rec_source' => '', 'rec_id' => strtolower($uuid449f())];
$reply449f = fn(array $more = []): string => json_encode(['sections' => ['Synthetic behavior', 'Synthetic intervention', 'Synthetic response', 'Synthetic plan'], 'questions' => [], 'homework' => []] + $more);
$recorder449f = ['ai_do' => 'generate', 'from_recording' => '1', 'note_format' => 'BIRP', 'note_type' => 'Case Note', 'body' => 'Staff member: Synthetic transcript sentence.', 'track_id' => (string)$tA449f, 'idem_key' => $uuid449f()] + $rec449f;
$client449f = ['id' => (string)$c449f, 'tab' => 'notes'];
$queue449f([$reply449f(['hours_description' => 'Practised reading a news page by headings.'])]);
[$code, $html] = $page449f('client', $client449f, $recorder449f);
$s = $sent449f();
$hint449f = 'Logged on the note\'s training track for ' . h($dayWords449f) . ' when you save the note.';
check($code === 0 && count($s) === 1 && str_contains($s[0][0], '"hours_description":"..."')
    && substr_count($html, '1.25 hours suggested for this track, under the note. Review before saving.') === 1 && !str_contains($html, 'already logged on this track'),
    '16: Write the note from the website\'s recorder asks the AI for the hours description too, and the result says, once, "1.25 hours suggested for this track, under the note. Review before saving."');
check(str_contains($html, '<fieldset id="sh-fields"><legend class="legend-h">Session hours</legend>')
    && str_contains($html, '<input type="hidden" name="sh_date" value="' . $day449f . '"><input type="hidden" name="sh_track" value="' . $tA449f . '">')
    && str_contains($html, '<label><input type="checkbox" id="shi" name="sh_include" value="1" checked > Log this session\'s hours <span class="hint">' . $hint449f . '</span></label>')
    && str_contains($html, '<label for="shh">Hours worked <span class="hint">From the recording\'s length, to the quarter hour.</span></label><input type="text" inputmode="decimal" maxlength="7" id="shh" name="sh_hours" value="1.25" >')
    && str_contains($html, '<label for="shd">Hours description <span class="hint">For the hours on the invoice.</span></label><textarea id="shd" name="sh_description" rows="2" >Practised reading a news page by headings.</textarea>')
    && strpos($html, 'id="sh-fields"') < strpos($html, 'name="add_note" value="1"') && str_contains($html, 'name="rec_seconds" value="4400"'),
    '16: the note form shows the suggested hours before Save note as a checked box, the hours and the description, each hint inside its label, with the recording\'s details still in the form');
$log449f($tA449f, $day449f, 1.5);
$queue449f([$reply449f()]);
[$code, $html] = $page449f('client', $client449f, $recorder449f);
$added449f = '1.5 hours are already logged on this track for that day. These hours would be added to them.';
check($code === 0 && str_contains($html, '1.25 hours suggested for this track, under the note. Review before saving. ' . $added449f)
    && str_contains($html, '<span class="hint">' . $hint449f . ' ' . $added449f . '</span></label>') && substr_count($html, $added449f) === 2
    && str_contains($html, '>Training session</textarea>'),
    '16: hours already on the track that day do not stop the suggestion: the result and the checkbox\'s own label say how many are logged and that these would be added; without a drafted description it is "Training session"');
$db->exec("DELETE FROM work_logs WHERE track_id = $tA449f");
$none449f = [];
foreach ([['rec_seconds' => '300'], ['track_id' => (string)$tDone449f], ['track_id' => ''], ['from_recording' => '0', 'rec_at' => '', 'rec_seconds' => '', 'rec_consent' => '']] as $i => $change) {
    $queue449f([$reply449f(['hours_description' => 'Not used'])]);
    [$code, $html] = $page449f('client', $client449f, $change + $recorder449f);
    $none449f[$i] = [$code, str_contains($html, 'id="sh-fields"'), str_contains($html, 'suggested for this track'), str_contains($html, 'The recording is under 8 minutes, so no hours are suggested from it.'),
        str_contains($html, 'This track is not active, so no hours are suggested from the recording.'), str_contains($sent449f()[0][0] ?? '', 'hours_description')];
}
check($none449f === [[0, false, false, true, false, true], [0, false, false, false, true, true], [0, false, false, false, false, false], [0, false, false, false, false, false]],
    '16: a recording under 8 minutes and a track that is not active are offered no hours and the result says why; a note without a track, and notes typed by hand, are offered none and nothing is said: ' . json_encode($none449f));
// Saving: the reviewed hours are logged with the note, once, on the day of the recording.
$save449f = fn(array $extra = []) => $extra + ['add_note' => '1', 'subject' => 'V449F web recording note', 'note_type' => 'Case Note', 'note_format' => 'free', 'body' => 'Synthetic web note', 'track_id' => (string)$tA449f,
    'idem_key' => $uuid449f(), 'sh_include' => '1', 'sh_hours' => '1.5', 'sh_description' => 'Practised reading a news page by headings.', 'sh_date' => $day449f, 'sh_track' => (string)$tA449f] + $rec449f;
$nb = $notes449f(); $key449f = $uuid449f();
[$code, , $sess] = $page449f('client', $client449f, $save449f(['idem_key' => $key449f]));
$wl = $db->query("SELECT track_id, work_date, hours, description, created_by, hourly_rate, idem_key, is_billed FROM work_logs WHERE idem_key = " . $db->quote($key449f))->fetch(PDO::FETCH_NUM);
check($code === 0 && $notes449f() === $nb + 1 && $wl == [$tA449f, $day449f, 1.5, 'Practised reading a news page by headings.', 1, 50, $key449f, 0]
    && str_contains($sess, 'Note added. 1.5 hours logged.') && $audits449f('hours.log', '1.5 hrs (website, with a case note drafted from a recording)') === 1
    && (int)$one449f("SELECT COUNT(*) FROM note_recordings r JOIN client_notes n ON n.id = r.note_id WHERE n.idem_key = " . $db->quote($key449f)) === 1,
    '16: Save note logs the hours as staff left them (changed here to 1.5) on the note\'s track for the day of the recording, at the track\'s rate, under the note\'s key; the message says "1.5 hours logged." and the audit says it was the website');
[$code, , $sess] = $page449f('client', $client449f, $save449f(['idem_key' => $key449f]));
check($code === 0 && $notes449f() === $nb + 1 && $logs449f($tA449f) === [1.5] && str_contains($sess, 'This note was already saved, so it was not added a second time.'), '16: the same form sent twice saves one note and logs its hours once');
$nb = $notes449f();
[$code, , $sess] = $page449f('client', $client449f, array_diff_key($save449f(), ['sh_include' => 1]));
check($code === 0 && $notes449f() === $nb + 1 && $logs449f($tA449f) === [1.5] && str_contains($sess, 'Note added.') && !str_contains($sess, 'hours logged') && !str_contains($sess, 'were not logged'),
    '16: with Log this session\'s hours unchecked the note is saved and no hours are logged');
$db->exec("DELETE FROM work_logs WHERE track_id = $tA449f");
$nb = $notes449f();
$bad449f = [];
foreach ([['sh_hours' => 'two', 'sh_description' => ''], ['sh_hours' => '0'], ['sh_hours' => '24.5'], ['sh_hours' => '-1']] as $change) {
    [$code, , $sess] = $page449f('client', $client449f, $save449f($change));
    $bad449f[] = [$code, str_contains($sess, 'Hours worked: enter a number more than 0 and no more than 24, such as 1.5, or uncheck Log this session\'s hours.'),
        str_contains($sess, 'Hours description: describe the activity, for the hours on the invoice.'), str_contains($sess, 'client_note_updates')];
}
check($bad449f === [[0, true, true, true], [0, true, false, true], [0, true, false, true], [0, true, false, true]] && $notes449f() === $nb && $logs449f($tA449f) === [],
    '16: hours that are not a number from more than 0 to 24, or a blank description, refuse the save on their own fields, nothing is saved, and the row is kept for the form: ' . json_encode($bad449f));
// The form after a refused save: the hours as typed, the error on its field and in the summary.
$held449f = $save449f(['sh_hours' => 'two']);
putenv('CMS_TEST_SESSION_ADD=' . json_encode($sessionAdd449f + ['old_input' => array_filter($held449f, 'is_string'),
    'field_errors' => ['sh_hours' => 'Hours worked: enter a number more than 0 and no more than 24, such as 1.5, or uncheck Log this session\'s hours.'],
    'client_note_updates' => ['owner' => $c449f, 'rows' => session_update_posted($held449f, $c449f)]]));
[$code, $html] = $page449f('client', $client449f);
putenv('CMS_TEST_SESSION_ADD=' . json_encode($sessionAdd449f));
check($code === 0 && str_contains($html, '<details id="addnote" open>') && str_contains($html, 'name="sh_hours" value="two" aria-invalid="true" aria-describedby="err-sh_hours"')
    && str_contains($html, '<p class="field-error" id="err-sh_hours">Hours worked: enter a number more than 0') && str_contains($html, 'href="#shh"')
    && str_contains($html, 'name="sh_include" value="1" checked') && str_contains($html, 'name="rec_seconds" value="4400"'),
    '16: after a refused save the form is open with the hours as they were typed, the error under Hours worked and linked from the summary, and the recording still attached');
// Generate pressed again on the drafted note keeps the hours as staff changed them.
$queue449f([$reply449f()]);
[$code, $html] = $page449f('client', $client449f, ['ai_do' => 'generate', 'sh_hours' => '2', 'sh_description' => 'Changed by staff'] + array_diff_key($save449f(), ['add_note' => 1]));
check($code === 0 && str_contains($html, 'name="sh_hours" value="2" >') && str_contains($html, '>Changed by staff</textarea>') && !str_contains($html, 'suggested for this track'),
    '16: Generate pressed again on a note already drafted from a recording keeps the hours as staff changed them and suggests nothing new');
// The track changed after the hours were suggested, to one that already has hours that day: said before they are added.
$log449f($tB449f, $day449f, 1);
$nb = $notes449f();
[$code, , $sess] = $page449f('client', $client449f, $save449f(['track_id' => (string)$tB449f]));
check($code === 0 && $notes449f() === $nb && $logs449f($tB449f) === [1.0] && str_contains($sess, 'sh_include')
    && str_contains($sess, 'Session hours: the training track was changed after these hours were suggested. 1 hour is already logged on this track for that day. These hours would be added to them. Check the hours, then save again.'),
    '16: when the track was changed after the suggestion to one that already has hours that day, the save is refused once and says how many are there');
[$code, , $sess] = $page449f('client', $client449f, $save449f(['track_id' => (string)$tB449f, 'sh_track' => (string)$tB449f]));
check($code === 0 && $notes449f() === $nb + 1 && $logs449f($tB449f) === [1.0, 1.5] && str_contains($sess, 'Note added. 1.5 hours logged.'), '16: saved again from the form that showed it, the hours are added on that track');
// Hours the track cannot take never undo the note; the message says why, and a task is added (20: once).
$nb = $notes449f(); $tb = $tasks449f(); $key449f = $uuid449f();
[$code, , $sess] = $page449f('client', $client449f, $save449f(['track_id' => (string)$tNoRate449f, 'sh_track' => (string)$tNoRate449f, 'idem_key' => $key449f]));
check($code === 0 && $notes449f() === $nb + 1 && $logs449f($tNoRate449f) === [] && $tasks449f() === $tb + 1
    && str_contains($sess, 'Note added. The note is saved, but its hours were not logged: This track has no hourly rate.') && substr_count($sess, 'A task was added to your tasks so they are not forgotten.') === 1,
    '16: hours a track cannot take (no hourly rate) leave the note saved; the message says why and that a task was added');

/* ---- 20: "A task was added" only when one was ---- */
$body449f = ['client_id' => $c449f, 'subject' => 'V449F no rate from the app', 'body' => 'Synthetic note', 'track_id' => $tNoRate449f, 'idem_key' => $uuid449f(), 'recording' => $recording449f,
    'session_hours' => ['hours' => 1, 'description' => 'Training session']];
$tb = $tasks449f();
[$st, $d] = $req449f('POST', 'add_note', $body449f);
$noteId449f = (int)($d['id'] ?? 0);
$why449f = 'The note is saved, but its hours were not logged: This track has no hourly rate. Ask an administrator to set the rate on the track before logging hours.';
check($st === 200 && $d['hours_logged'] === null && $d['hours_error'] === $why449f . ' A task was added to your tasks so they are not forgotten.' && $tasks449f() === $tb + 1
    && $one449f("SELECT status FROM tasks WHERE auto_key = 'note-hours-$noteId449f'") === 'Open',
    '20: the first time hours cannot be logged, one task is added and the reply says so: ' . json_encode($d['hours_error'] ?? null));
[$st, $d] = $req449f('POST', 'add_note', $body449f);
check($st === 200 && ($d['deduplicated'] ?? false) === true && $d['id'] === $noteId449f && $d['hours_error'] === $why449f && $tasks449f() === $tb + 1,
    '20: the same note sent again says why the hours were not logged and nothing about a task, because none was added: ' . json_encode($d['hours_error'] ?? null));
$db->exec("UPDATE tasks SET status = 'Done' WHERE auto_key = 'note-hours-$noteId449f'");
[$st, $d] = $req449f('POST', 'add_note', $body449f);
check($st === 200 && $d['hours_error'] === $why449f && $tasks449f() === $tb + 1 && $one449f("SELECT status FROM tasks WHERE auto_key = 'note-hours-$noteId449f'") === 'Done',
    '20: sent again after the task was done, it still says nothing about a task, and the finished task is left as it is');
$addedOut = null; $addedTwice = null;
$okA = add_task('V449F keyed task', null, $c449f, null, null, 1, 1, 'v449f-key', $addedOut); $okB = add_task('V449F keyed task', null, $c449f, null, null, 1, 1, 'v449f-key', $addedTwice);
$okC = add_task('V449F plain task', null, $c449f, null, null, 1, 1);
check($okA === true && $okB === true && $okC === true && $addedOut === true && $addedTwice === false && (int)$one449f("SELECT COUNT(*) FROM tasks WHERE auto_key = 'v449f-key'") === 1,
    '20: add_task() reports whether a task was really added; a second one with the same key is not, and callers that do not ask are unchanged');

/* ---- 21: completing a session counts hours already on an invoice ---- */
$sess449f = function (int $hoursAgo) use ($db, $c449f, $tA449f): int {
    $db->prepare("INSERT INTO scheduled_sessions (client_id, track_id, user_id, start_at, end_at, status) VALUES (?, ?, 1, ?, ?, 'Scheduled')")
        ->execute([$c449f, $tA449f, date('Y-m-d H:i:s', time() - $hoursAgo * 3600), date('Y-m-d H:i:s', time() - ($hoursAgo - 1) * 3600)]);
    return (int)$db->lastInsertId();
};
$db->exec("DELETE FROM work_logs WHERE track_id = $tA449f");
$s1 = $sess449f(50); $sDay449f = date('Y-m-d', time() - 50 * 3600);
$billed449f = $log449f($tA449f, $sDay449f, 1, 1);
$row449f = $db->query("SELECT * FROM scheduled_sessions WHERE id = $s1")->fetch();
check(array_map('intval', array_column(schedule_logged_candidates($row449f), 'id')) === [$billed449f] && voice_hours_logged_that_day($row449f) === true,
    '21: the website\'s Schedule page and the voice assistant count hours that are already on an invoice as hours already logged that day');
[$st, $d] = $req449f('POST', 'complete_session', ['session_id' => $s1, 'outcome' => 'completed']);
check($st === 422 && str_starts_with((string)$d['error'], 'Hours are already logged on this track for ' . date('F j, Y', strtotime($sDay449f)) . ' (1 hour). If those are this session\'s hours, choose Completed, hours already logged;')
    && ($d['logged_hours'] ?? null) == [['id' => $billed449f, 'hours' => 1.0, 'description' => 'V449F logged before']]
    && $one449f("SELECT status FROM scheduled_sessions WHERE id = $s1") === 'Scheduled' && $logs449f($tA449f) === [1.0],
    '21: an app completing a session on a day whose hours are already invoiced is asked whether those are its hours, and nothing is logged a second time: ' . json_encode([$st, $d, $billed449f, $logs449f($tA449f)]));
[$st, $d] = $req449f('POST', 'complete_session', ['session_id' => $s1, 'outcome' => 'completed_logged', 'work_log_id' => $billed449f]);
check($st === 200 && $one449f("SELECT status FROM scheduled_sessions WHERE id = $s1") === 'Completed' && (int)$one449f("SELECT work_log_id FROM scheduled_sessions WHERE id = $s1") === $billed449f && $logs449f($tA449f) === [1.0],
    '21: "Completed, hours already logged" links the session to the invoiced hours and logs no more: ' . json_encode([$st, $d]));
$s2 = $sess449f(50);
[$st, $d] = $req449f('POST', 'complete_session', ['session_id' => $s2, 'outcome' => 'completed']);
check($st === 200 && $one449f("SELECT status FROM scheduled_sessions WHERE id = $s2") === 'Completed' && $logs449f($tA449f) === [1.0, 1.0],
    '21: once those hours belong to a session, another session that day is completed and logs its own, as before: ' . json_encode([$st, $d, $logs449f($tA449f)]));
$s3 = $sess449f(50);
[$st, $d] = $req449f('POST', 'complete_session', ['session_id' => $s3, 'outcome' => 'completed_logged', 'work_log_id' => $billed449f]);
check($st === 409 && $d['error'] === 'Not completed: the hours chosen for this session can no longer be linked (they were removed, or linked to another session). Nothing was changed. Choose the outcome again.'
    && str_contains((string)file_get_contents($root . '/public/schedule.php'), "can no longer be linked (they were removed, or linked to another session). Choose the outcome again.'")
    && !str_contains((string)file_get_contents($root . '/public/schedule.php'), 'AND is_billed = 0 FOR UPDATE'),
    '21: hours that another session already has cannot be linked again, and the refusal no longer says "billed" (invoiced hours can be linked now), in the apps and on the Schedule page');

/* ---- 23a: a date after today gets the "in the future" message, on any day of the year ---- */
$next449f = ((int)date('Y') + 1) . '-01-05'; $later449f = ((int)date('Y') + 2) . '-01-05';
[$code, , $sess] = $page449f('incidents', [], ['add_incident' => '1', 'incident_date' => $next449f, 'incident_type' => 'Other', 'severity' => 'Low', 'description' => 'Synthetic']);
[$code2, , $sess2] = $page449f('incidents', [], ['add_incident' => '1', 'incident_date' => $later449f, 'incident_type' => 'Other', 'severity' => 'Low', 'description' => 'Synthetic']);
check($code === 0 && str_contains($sess, 'The incident date cannot be in the future. Check the year.') && !str_contains($sess, 'Enter the incident date as a valid date')
    && $code2 === 0 && str_contains($sess2, 'Enter the incident date as a valid date (YYYY-MM-DD) from the year 2000 onwards.'),
    '23a: an incident dated next January is told it cannot be in the future (on December 31 it was told to enter a valid date); a year further on is still not a valid date: ' . json_encode([$code, $code2, strlen($sess), strlen($sess2)]));
$eq449f = (int)$db->query('SELECT COALESCE(MIN(id), 0) FROM equipment')->fetchColumn();
if ($eq449f > 0) {
    [$code, , $sess] = $page449f('equipment', [], ['log_service' => '1', 'equipment_id' => (string)$eq449f, 'service_date' => $next449f, 'service_type' => 'Maintenance']);
    [$code2, , $sess2] = $page449f('equipment', [], ['correct_service' => '1', 'equipment_id' => (string)$eq449f, 'corrected_date' => $next449f, 'correction_reason' => 'Synthetic']);
    check($code === 0 && str_contains($sess, 'Service date cannot be in the future.') && !str_contains($sess, 'enter the full date')
        && $code2 === 0 && str_contains($sess2, 'Corrected last service date cannot be in the future.') && !str_contains($sess2, 'enter the full date'),
        '23a: a service date and a corrected last service date next January are told they cannot be in the future');
}
$src449f = fn(string $f): string => (string)file_get_contents($root . '/public/' . $f);
check(str_contains($src449f('incidents.php'), "valid_date(\$in('incident_date'), 2000, (int)date('Y') + 1)")
    && substr_count($src449f('equipment.php'), "valid_date(\$dateRaw, 2000, (int)date('Y') + 1)") === 2
    && str_contains($src449f('score_assessment.php'), "valid_date(\$onRaw, 2000, (int)date('Y') + 1)")
    && str_contains($src449f('community_referral.php'), "valid_date(\$dobIn, 1900, (int)date('Y') + 1)")
    && str_contains($src449f('procurement.php'), "valid_date(\$raw, 2000, \$max + (\$ahead ? 0 : 1))")
    && str_contains($src449f('api.php'), "api_date(\$input, \$key, \$label, 2000, (int)date('Y') + 1)")
    && str_contains($src449f('api.php'), "api_date(\$input, 'assessed_on', 'Assessment date', 2000, (int)date('Y') + 1)"),
    '23a: the eight date boxes with an "in the future" message of their own let next year through to it: the incident date, the service date and its correction, the scored assessment\'s date (website and apps), the referral form\'s date of birth, and a device request\'s step dates (website and apps)');
} finally {
    file_put_contents($tmp . '/core.php', $originalCore449f);
    @unlink($queueFile449f); @unlink($logFile449f); @unlink($tmp . '/ai449f.php'); @unlink($tmp . '/v449f_req.php');
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin449f['role'], $admin449f['group_id']]);
    $db->exec('DELETE FROM settings');
    $restore449f = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings449f as $name => $value) $restore449f->execute([$name, $value]);
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'idem:%' OR email LIKE 'ai-%'");
    putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_INPUT'); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings449f && file_get_contents($tmp . '/core.php') === $originalCore449f,
    'v449 fixes: every setting and the temporary core are as they were before this file');
