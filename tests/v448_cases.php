<?php
// Included by full_schema.php after v447_cases.php, against its synthetic database only: the
// server's part of the 2026-12-15 session recording audit. Generate pressed again on a note drafted
// from a recording, condensed parts that had to be shortened, signing out and the sign-in page, and
// the recorder page's new lines. The browser's part is tests/recorder_page.test.cjs,
// tests/recorder.test.cjs and, in a real browser, tests/recorder_browser.cjs. The AI provider is
// never called: its transport is substituted as v447 does. Synthetic people only; every setting
// and the temporary core are put back at the end.
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$settings448 = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin448 = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
$uuid448 = fn(): string => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
$lastAudit448 = fn(string $action): string => (string)$db->query('SELECT detail FROM audit_log WHERE action=' . $db->quote($action) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();

$originalCore448 = file_get_contents($tmp . '/core.php');
$aiSource448 = file_get_contents($root . '/public/inc/ai.php');
$aiStart448 = strpos($aiSource448, 'function ai_http('); $aiEnd448 = $aiStart448 === false ? false : strpos($aiSource448, "/**\n * Send a system", $aiStart448);
if ($aiStart448 === false || $aiEnd448 === false) throw new RuntimeException('Test harness: could not locate ai_http() in inc/ai.php. Refusing to continue: the real network transport would be used.');
$queueFile448 = $tmp . '/ai448_queue.json'; $logFile448 = $tmp . '/ai448_sent.jsonl';
$stub448 = 'function ai_http(string $url,array $headers,string $body): array { file_put_contents(' . var_export($logFile448, true) . ', $body . "\n", FILE_APPEND);'
    . ' $q = json_decode((string)@file_get_contents(' . var_export($queueFile448, true) . '), true) ?: []; $r = array_shift($q) ?? ["content" => "Synthetic reply", "finish" => "stop"];'
    . ' file_put_contents(' . var_export($queueFile448, true) . ', json_encode($q));'
    . ' return [200,["choices"=>[["message"=>["content"=>$r["content"]],"finish_reason"=>$r["finish"]]]],""]; }' . "\n\n";
file_put_contents($tmp . '/ai448.php', substr($aiSource448, 0, $aiStart448) . $stub448 . substr($aiSource448, $aiEnd448));
file_put_contents($tmp . '/core.php', swap_required(var_export($root . '/public/inc', true) . " . '/ai.php'", var_export($tmp . '/ai448.php', true), $originalCore448, 'the temporary core.php (AI transport stub)'));
$queue448 = function (array $replies) use ($queueFile448, $logFile448): void {
    file_put_contents($queueFile448, json_encode(array_map(fn($r) => is_array($r) ? $r : ['content' => $r, 'finish' => 'stop'], $replies)));
    @unlink($logFile448);
};
$sent448 = function () use ($logFile448): array {
    $out = [];
    foreach (array_filter(explode("\n", (string)@file_get_contents($logFile448))) as $line) { $b = json_decode($line, true); $out[] = [(string)($b['messages'][0]['content'] ?? ''), (string)($b['messages'][1]['content'] ?? '')]; }
    return $out;
};
$page448 = function (string $name, array $query, ?array $post = null) use ($renderPage, $tmp): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $renderPage($name, $query, $post);
    if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
    $sess = '';
    foreach (glob($tmp . '/sess_*') ?: [] as $f) $sess .= (string)file_get_contents($f);
    return [$res[0], $res[1], $sess];
};
// One part condensed, in a process of its own (where the AI's transport is the stand-in).
file_put_contents($tmp . '/v448_condense.php', '<?php require ' . var_export($tmp . '/bootstrap.php', true) . '; echo json_encode(recording_condense_part("Synthetic part.", (int)$_GET["n"], (int)$_GET["of"], null, 1));');
$condense448 = function (int $n, int $of) use ($tmp): array {
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/full_schema.php', 'page', $tmp . '/v448_condense.php', json_encode(['n' => $n, 'of' => $of])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $d = json_decode($out, true);
    if ($err !== '' || !is_array($d)) throw new RuntimeException('recording_condense_part: ' . $err . $out);
    return $d;
};
$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('Ottoline Marshgrove', 1, 'Active')"); $c448 = (int)$db->lastInsertId();

try {
foreach (['ai_enabled' => '1', 'ai_api_key' => $secrets['ai'], 'ai_provider' => 'openai', 'ai_base_url' => '', 'ai_model' => '', 'ai_redact' => '1', 'ai_feat_draft' => '1', 'recording_enabled' => '1', 'recording_spoken_notice' => '1'] as $k => $v)
    $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$k, $v]);
$db->exec("DELETE FROM login_attempts WHERE email LIKE 'ai-%'");

/* ---- 8: Generate pressed again on a note drafted from a recording ---- */
$at448 = date('Y-m-d H:i:s', time() - 3600);
$rec448 = ['rec_at' => $at448, 'rec_seconds' => '2700', 'rec_consent' => $at448, 'rec_spoken' => '1', 'rec_mode' => 'call', 'rec_source' => 'Zoom', 'rec_id' => $uuid448()];
$hidden448 = '<input type="hidden" name="rec_at" value="' . $at448 . '"><input type="hidden" name="rec_seconds" value="2700">';
$form448 = ['ai_do' => 'generate', 'note_format' => 'BIRP', 'subject' => 'V448 note', 'note_type' => 'Case Note', 'sec1' => 'Synthetic behavior typed over'] + $rec448;
$good448 = json_encode(['sections' => ['Second behavior', 'Second intervention', 'Second response', 'Second plan'], 'questions' => [], 'homework' => []]);
$queue448([$good448]);
[$code, $html] = $page448('client', ['id' => (string)$c448, 'tab' => 'notes'], $form448 + ['body' => 'Synthetic narrative typed by hand']);
$s = $sent448();
check($code === 0 && count($s) === 1 && str_contains($html, 'Synthetic narrative typed by hand</textarea>') && str_contains($html, 'Second behavior') && str_contains($html, $hidden448) && str_contains($html, 'value="' . $rec448['rec_id'] . '"')
    && str_contains($html, 'Your pasted notes are still in the narrative box') && !str_contains($html, 'No note was drafted from the recording.'),
    '8: Generate pressed again on a note drafted from a recording keeps the narrative that was typed and the link to the recording');
check(str_contains($s[0][1], 'Synthetic narrative typed by hand') && !str_contains($s[0][0] . $s[0][1], recording_call_prompt_rule()) && $lastAudit448('ai.draft') === 'case-note generate (BIRP)',
    '8: what was typed is sent as typed notes, not as a call\'s transcript, and is audited so');
$queue448([$good448]);
[$code, $html] = $page448('client', ['id' => (string)$c448, 'tab' => 'notes'], $form448 + ['body' => '']);
check($code === 0 && str_contains($html, $hidden448) && !str_contains($html, 'Your pasted notes are still in the narrative box'), '8: with nothing typed in the narrative box, nothing is said about pasted notes');
$queue448(['not the json that was asked for', 'not the json that was asked for']);
[$code, $html] = $page448('client', ['id' => (string)$c448, 'tab' => 'notes'], $form448 + ['body' => 'Synthetic narrative typed by hand']);
check($code === 0 && str_contains($html, 'Synthetic narrative typed by hand</textarea>') && str_contains($html, 'Synthetic behavior typed over') && str_contains($html, $hidden448) && str_contains($html, 'value="' . $rec448['rec_id'] . '"')
    && !str_contains($html, 'No note was drafted from the recording.') && !str_contains($html, 'The recording and its text are still in this browser'),
    '8: when the AI\'s answer cannot be used, what was typed and the link to the recording are kept too');

/* ---- 9: condensed parts ---- */
$long448 = trim(str_repeat('Synthetic fact about the heading keys was noted. ', 40));   // 1,959 characters; a part of 20 may use 900
$short448 = trim(str_repeat('Synthetic fact, shorter. ', 20));
$queue448(['Within its share.']);
check($condense448(1, 20) === ['ok' => true, 'text' => 'Within its share.', 'error' => '', 'shortened' => false] && count($sent448()) === 1, '9: a condensed part within its share takes one AI call and is not marked shortened');
$queue448([$long448, $short448]);
$d = $condense448(3, 20); $s = $sent448();
check($d['ok'] === true && $d['text'] === $short448 && $d['shortened'] === false && count($s) === 2 && str_contains($s[1][0], 'Write it again in at most 900 characters.') && str_contains($s[1][1], 'Synthetic fact about the heading keys'),
    '9: a part over its share is sent back once, with the length it must fit, and used whole when it then fits');
$queue448([$long448, $long448]);
$d = $condense448(3, 20);
check($d['ok'] === true && $d['shortened'] === true && mb_strlen($d['text']) <= 900 && str_ends_with($d['text'], 'noted.') && count($sent448()) === 2, '9: still over, it is cut as before and marked shortened; the AI is not asked a third time');
$queue448([$long448, ['content' => 'Cut', 'finish' => 'length']]);
$d = $condense448(3, 20);
check($d['ok'] === true && $d['shortened'] === true && str_starts_with($long448, $d['text']), '9: a second reply that was cut off is not used: the first one, whole, is cut and marked');
$queue448([['content' => $long448, 'finish' => 'length']]);
$d = $condense448(2, 20);
check($d['ok'] === false && $d['error'] === 'Part 2 of the recording could not be condensed in full. Try again.' && $d['shortened'] === false && count($sent448()) === 1, '9: a first reply cut off at the AI\'s own limit is refused after one call, as before');
// 60 calls in 10 minutes, 40 of them used: the parts still to come and the note keep theirs.
$db->exec("DELETE FROM login_attempts WHERE email LIKE 'ai-%'");
$use448 = $db->prepare("INSERT INTO login_attempts (ip, email, success) VALUES ('127.0.0.1', 'ai-1', 1)");
for ($i = 0; $i < 40; $i++) $use448->execute();
$queue448([$long448, $short448]);
$d = $condense448(1, 20);
check($d['ok'] === true && $d['shortened'] === true && count($sent448()) === 1, '9: when the AI calls left are needed for the parts still to come and the note, the part is cut without asking again, and marked');
$queue448([$long448, $short448]);
$d = $condense448(20, 20);
check($d['shortened'] === false && count($sent448()) === 2, '9: the last part, with calls to spare, is asked for again');
$db->exec("DELETE FROM login_attempts WHERE email LIKE 'ai-%'");
$own448 = ['from_recording' => '1', 'body' => 'Staff member: Synthetic transcript sentence.'] + array_diff_key($form448, ['sec1' => 1, 'subject' => 1]);
$queue448([$good448]);
[$code, $html] = $page448('client', ['id' => (string)$c448, 'tab' => 'notes'], $own448 + ['rec_shortened' => '1']);
check($code === 0 && substr_count($html, h(RECORDING_SHORTENED_MSG)) === 1 && str_contains($html, $hidden448) && !str_contains($html, 'Synthetic transcript sentence'), '9: the note drafted from a shortened recording says so, once, with the result of drafting');
$queue448([$good448]);
[$code, $html] = $page448('client', ['id' => (string)$c448, 'tab' => 'notes'], $own448 + ['rec_shortened' => '0']);
check($code === 0 && !str_contains($html, h(RECORDING_SHORTENED_MSG)) && str_contains($html, 'Second behavior'), '9: one that was not shortened says nothing about it');
$apiSource448 = (string)file_get_contents($root . '/public/api.php');
check(str_contains($apiSource448, "out(['ok' => true, 'text' => \$res['text'], 'shortened' => \$res['shortened']]);"), '9: the apps\' reply always has shortened (its values are checked in v440)');

/* ---- 3: signing out, and the sign-in page ---- */
$purge448 = fn(string $html): ?string => preg_match('~<script src="assets/recording-purge\.js\?v=[^"]+" defer data-days="30"([^>]*)></script>~', $html, $m) ? $m[1] : null;
[$code, $html] = $page448('client', ['id' => (string)$c448, 'tab' => 'notes']);
check($code === 0 && preg_match('~assets/recording-purge\.js[^>]+></script>\s*<script src="assets/recording-signout\.js\?v=[^"]+" defer></script>~', $html) === 1 && str_contains($html, '<form method="post" action="logout.php" class="inline-form">'),
    '3: staff pages load the script that asks before signing out deletes recordings; the Sign out form itself is unchanged, so it works without JavaScript');
foreach ([['recordings' => 'delete'], 'delete', [], 'unknown', ['recordings' => 'everything'], 'unknown'] as $v) {
    if (is_array($v)) { $post448 = $v; continue; }
    [$code, , $sess] = $page448('logout', [], $post448 + ['sent' => '1']);
    check($code === 0 && str_contains($sess, 'recording_signout|s:' . strlen($v) . ':"' . $v . '"') && !str_contains($sess, 'user_id'), '3: signing out with ' . json_encode($post448) . ' ends the session and leaves the sign-in page: ' . $v);
}
[$code, $html] = $page448('logout', [], ['csrf' => 'stale-token', 'recordings' => 'delete']);
check($code === 0 && str_contains($html, '<h1>Confirm sign out</h1>') && str_contains($html, '<input type="hidden" name="recordings" value="delete">'), '3: confirming a sign-out from an old tab carries the answer along');
$add448 = getenv('CMS_TEST_SESSION_ADD');
putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_ANON=1');
putenv('CMS_TEST_SESSION=' . json_encode(['recording_signout' => 'delete']));
[$code, $html, $sess] = $page448('login', []);
check($code === 0 && $purge448($html) === ' data-signout="delete"' && str_contains($html, '<p id="signout-recordings" role="status"></p>') && !str_contains($sess, 'recording_signout'), '3: after Sign out the sign-in page finishes the deletion, once');
putenv('CMS_TEST_SESSION');
[$code, $html] = $page448('login', []);
check($code === 0 && $purge448($html) === '' && !str_contains($html, 'signout-recordings'), '3: a sign-in page reached any other way, as when a session ended by itself, only deletes what is past 30 days');
putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION_ADD=' . $add448);
check(preg_match('/recording_signout/', (string)file_get_contents($root . '/public/inc/bootstrap.php') . (string)file_get_contents($root . '/public/ping.php')) === 0, '3: ending a session for inactivity never asks for recordings to be deleted');
check(str_contains(csp_policy(), "script-src 'self'") && str_contains(csp_policy_recorder(), "script-src 'self'"), '3: the content policy of these pages allows the site\'s own script files');

/* ---- the recorder page, the guide and the privacy page ---- */
$make448 = fn(array $more = []): string => recorder_markup($more + ['client_id' => $c448, 'client_name' => 'Ottoline Marshgrove', 'track_id' => 0, 'track_title' => '', 'session_id' => 0, 'user_id' => 1, 'calls' => true, 'spoken_notice' => true, 'note_action' => 'client.php', 'csrf_html' => '']);
$m448 = $make448();
check(str_contains($m448, '<label for="rec-mic">Microphone <span class="hint">') && str_contains($m448, '<select id="rec-mic" autocomplete="off" aria-describedby="rec-mic-err"><option value="">The computer\'s default microphone</option></select><p class="field-error" id="rec-mic-err" hidden></p>')
    && substr_count($m448, 'aria-live') === 1 && substr_count($m448, 'role="status"') === 1 && !str_contains($m448, 'role="alert"') && !str_contains($m448, 'tabindex="0"')
    && str_contains($m448, 'A wired or USB headset is best: using a Bluetooth headset\'s own microphone lowers the quality of everything you hear in it.'),
    '12: the microphone is a plain, labelled select with its error tied to it, the headset advice is text, and the page still has one status region and no extra stops');
foreach (['rec-outcome', 'rec-storage', 'rec-notice-missed', 'rec-mic-name', 'rec-mic-state', 'rec-ended-why'] as $id) if (preg_match('~<p id="' . $id . '"[^>]* hidden>~', $m448) !== 1) throw new RuntimeException("The recorder page's $id is missing or not hidden at first.");
$g448 = (string)file_get_contents($root . '/public/inc/staff_guide.php'); $p448 = (string)file_get_contents($root . '/public/privacy.php');
check(str_contains($g448, 'Signing out deletes the recordings in that browser') && str_contains($g448, 'Being signed out for inactivity does not delete them.') && str_contains($g448, 'The computer was asleep. The recording is paused') && str_contains($g448, 'A wired or USB headset is best')
    && str_contains($p448, 'It is deleted sooner when a staff member chooses to sign out'),
    'The staff guide and the privacy page say what signing out does to recordings, and the guide what the recorder now tells you');
} finally {
    file_put_contents($tmp . '/core.php', $originalCore448);
    @unlink($queueFile448); @unlink($logFile448); @unlink($tmp . '/v448_condense.php');
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin448['role'], $admin448['group_id']]);
    $db->exec('DELETE FROM settings');
    $restore448 = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings448 as $name => $value) $restore448->execute([$name, $value]);
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'idem:%' OR email LIKE 'ai-%'");
    putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_INPUT'); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings448 && file_get_contents($tmp . '/core.php') === $originalCore448, 'v448: every setting and the temporary core are as they were before this file');
