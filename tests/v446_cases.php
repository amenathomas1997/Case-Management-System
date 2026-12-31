<?php
// Included by full_schema.php after v445_quiz_portal_cases.php, against its synthetic database
// only: 4.46.0, one recording (or one set of pasted notes) also drafts what the session changes
// (inc/session_updates.php): progress on the client's open goals, follow-up tasks for the staff
// member and, for a recording made in an app, the session's hours. Staff review the drafts in the
// note form and they are saved with the note. Every app request goes through api.php's own input
// parsing, with its HTTP status; the website's pages are rendered as the full_schema harness
// renders them. The AI provider is never called: its transport is substituted (as v440 and v442
// do) by one that answers from a queue and keeps every request it was sent. Synthetic people
// only; every setting and the temporary core this file changes are put back at its end.
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$settings446 = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin446 = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
$db->exec("DELETE FROM login_attempts");
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
$auditFrom446 = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$audits446 = fn(string $action, string $like = '%'): int => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom446 . ' AND action=' . $db->quote($action) . ' AND detail LIKE ' . $db->quote($like))->fetchColumn();
$one446 = fn(string $sql) => $db->query($sql)->fetchColumn();
$uuid446 = fn(): string => strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)));
$setting446 = function (string $name, ?string $value) use ($db): void {
    if ($value === null) { $db->prepare('DELETE FROM settings WHERE name = ?')->execute([$name]); return; }
    $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$name, $value]);
};
$mac446 = 'Mac 4.46.0 (78)'; $iphone446 = '4.46.0 (78)';

// The substituted AI transport (as v442): each request body is kept, each reply comes from a queue.
$originalCore446 = file_get_contents($tmp . '/core.php');
$aiSource446 = file_get_contents($root . '/public/inc/ai.php');
$aiStart446 = strpos($aiSource446, 'function ai_http('); $aiEnd446 = $aiStart446 === false ? false : strpos($aiSource446, "/**\n * Send a system", $aiStart446);
if ($aiStart446 === false || $aiEnd446 === false) throw new RuntimeException('Test harness: could not locate ai_http() in inc/ai.php. Refusing to continue: the real network transport would be used.');
$queueFile446 = $tmp . '/ai446_queue.json'; $logFile446 = $tmp . '/ai446_sent.jsonl';
$stub446 = 'function ai_http(string $url,array $headers,string $body): array { file_put_contents(' . var_export($logFile446, true) . ', $body . "\n", FILE_APPEND);'
    . ' $q = json_decode((string)@file_get_contents(' . var_export($queueFile446, true) . '), true) ?: []; $r = array_shift($q) ?? ["content" => "Synthetic reply", "finish" => "stop"];'
    . ' file_put_contents(' . var_export($queueFile446, true) . ', json_encode($q));'
    . ' return [200,["choices"=>[["message"=>["content"=>$r["content"]],"finish_reason"=>$r["finish"]]]],""]; }' . "\n\n";
file_put_contents($tmp . '/ai446.php', substr($aiSource446, 0, $aiStart446) . $stub446 . substr($aiSource446, $aiEnd446));
file_put_contents($tmp . '/core.php', swap_required(var_export($root . '/public/inc', true) . " . '/ai.php'", var_export($tmp . '/ai446.php', true), $originalCore446, 'the temporary core.php (AI transport stub)'));
$queue446 = function (array $replies) use ($queueFile446, $logFile446): void {
    file_put_contents($queueFile446, json_encode(array_map(fn($r) => is_array($r) ? $r : ['content' => $r, 'finish' => 'stop'], $replies)));
    @unlink($logFile446);
};
$sent446 = function () use ($logFile446): array {
    $out = [];
    foreach (array_filter(explode("\n", (string)@file_get_contents($logFile446))) as $line) {
        $b = json_decode($line, true);
        $out[] = [(string)($b['messages'][0]['content'] ?? ''), (string)($b['messages'][1]['content'] ?? '')];
    }
    return $out;
};
$sections446 = ['Synthetic behavior', 'Synthetic intervention', 'Synthetic response', 'Synthetic plan'];
$reply446 = fn(array $more = []): string => json_encode(['sections' => $sections446, 'questions' => [], 'homework' => []] + $more);

file_put_contents($tmp . '/v446_req.php', '<?php register_shutdown_function(function () { fwrite(STDERR, "\nV446STATUS:" . (int)http_response_code()); }); $_GET = json_decode($argv[1], true); $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . str_repeat("a", 64); $_SERVER["REQUEST_METHOD"] = $argv[2]; if ($argv[3] !== "") $_SERVER["HTTP_X_APP_VERSION"] = $argv[3]; require ' . var_export($tmp . '/api.php', true) . ';');
$req446 = function (string $method, string $action, array $body = [], array $query = [], string $app = 'Mac 4.46.0 (78)') use ($tmp, $noSecret): array {
    putenv('CMS_TEST_INPUT=' . json_encode($body === [] ? new stdClass() : $body));
    $p = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v446_req.php', json_encode(['action' => $action] + $query), $method, $app], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $noSecret("api.php $action", $out . $err);
    $status = preg_match('/V446STATUS:(\d+)/', $err, $m) ? (int)$m[1] : 0;
    $d = json_decode($out, true);
    if (!is_array($d)) throw new RuntimeException("$method $action: $err $out");
    if (($d['error'] ?? '') === 'Something went wrong on the server. Nothing was saved.') throw new RuntimeException("$method $action crashed: $err");
    return [$status, $d];
};
$page446 = function (string $name, array $query, ?array $post = null) use ($renderPage, $tmp): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $renderPage($name, $query, $post);
    if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
    $sess = '';
    foreach (glob($tmp . '/sess_*') ?: [] as $f) $sess .= (string)file_get_contents($f);
    return [$res[0], $res[1], $sess];
};

$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('Ottoline Marchbanks', 1, 'Active')"); $c446 = (int)$db->lastInsertId();
$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('Barnaby Quillfeather', 1, 'Active')"); $other446 = (int)$db->lastInsertId();
$track446 = function (int $client, string $title, string $status = 'Active', float $rate = 50) use ($db): int {
    $db->prepare("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate, status) VALUES (?, ?, 'V446', 'State VR', ?, ?)")->execute([$client, $title, $rate, $status]);
    return (int)$db->lastInsertId();
};
$goal446 = function (int $track, string $text, string $status = 'In Progress', int $pct = 40, ?string $target = null) use ($db): int {
    $db->prepare('INSERT INTO smart_goals (track_id, specific_goal, measurable_metric, status, progress_pct, target_date) VALUES (?,?,?,?,?,?)')->execute([$track, $text, 'Synthetic measure', $status, $pct, $target]);
    return (int)$db->lastInsertId();
};
$tA446 = $track446($c446, 'V446 screen reader track'); $tB446 = $track446($c446, 'V446 braille track'); $tDone446 = $track446($c446, 'V446 finished track', 'Completed');
$tOther446 = $track446($other446, 'V446 other client track');
$gA1 = $goal446($tA446, "Read a web page\nby headings", 'In Progress', 40, '2027-03-01');
$gA2 = $goal446($tA446, 'Send an email with an attachment', 'Not Started', 0, '2027-01-15');
$gA3 = $goal446($tA446, 'Already achieved goal', 'Achieved', 100);
$gB1 = $goal446($tB446, 'Read contracted braille labels', 'In Progress', 10);
$gDone = $goal446($tDone446, 'Goal on a finished track', 'In Progress', 50);
$gOther = $goal446($tOther446, 'Another client goal', 'In Progress', 20);
$goalRow446 = fn(int $g) => $db->query("SELECT status, progress_pct FROM smart_goals WHERE id = $g")->fetch(PDO::FETCH_NUM);
$progress446 = fn(int $g): int => (int)$db->query("SELECT COUNT(*) FROM goal_progress WHERE goal_id = $g")->fetchColumn();
$notes446 = fn(int $client): int => (int)$db->query("SELECT COUNT(*) FROM client_notes WHERE client_id = $client")->fetchColumn();
$tasks446 = fn(int $client): int => (int)$db->query("SELECT COUNT(*) FROM tasks WHERE client_id = $client")->fetchColumn();

try {
foreach (['ai_enabled' => '1', 'ai_api_key' => $secrets['ai'], 'ai_provider' => 'openai', 'ai_base_url' => '', 'ai_model' => '', 'ai_redact' => '1', 'ai_feat_draft' => '1', 'recording_enabled' => '1'] as $k => $v) $setting446($k, $v);

/* ---- S1: the goals the generator is shown, and what it is told ---- */
$open446 = session_update_goals($c446, $tB446);
check(array_column($open446, 'id') === [$gB1, $gA2, $gA1] && $open446[0]['track'] === 'V446 braille track' && $open446[2]['goal'] === "Read a web page\nby headings" && $open446[2]['pct'] === 40
    && array_column(session_update_goals($c446), 'id') === [$gA2, $gA1, $gB1] && session_update_goals($other446) !== [] && array_column(session_update_goals($other446), 'id') === [$gOther],
    'S1: the open goals are the client\'s own, on Active tracks, not Achieved; the note\'s track comes first, then the earliest target date');
[$shape446, $rules446, $list446] = session_update_prompt($open446, true);
check($list446 === "\n\nThe client's goals:\n1. Read contracted braille labels (now In Progress, 10% complete)\n2. Send an email with an attachment (now Not Started, 0% complete)\n3. Read a web page by headings (now In Progress, 40% complete)"
    && str_contains($shape446, '"goals":[{"goal":1,') && str_contains($shape446, '"tasks":[{"title"') && str_contains($shape446, '"hours_description"')
    && !str_contains(session_update_prompt($open446, false)[0], 'hours_description') && !str_contains(session_update_prompt($open446, false)[1], 'hours_description')
    && session_update_prompt([], false)[2] === "\n\nThe client has no open goals."
    && str_contains($rules446, 'the staff member, not the client') && str_contains($rules446, 'Leave out every goal the notes do not mention'),
    'S1: the goals are numbered after the notes, each on one line with where it stands; the hours sentence is asked for only with hours; a client without open goals is said so');

$gen446 = fn(array $extra = [], string $app = 'Mac 4.46.0 (78)') => $req446('POST', 'ai_generate_note', array_merge(['client_id' => $c446, 'text' => 'We practised headings on the news site. I will send the keystroke sheet.', 'note_format' => 'BIRP'], $extra), [], $app);
$queue446([$reply446(), $reply446(['goals' => [['goal' => 1, 'status' => 'In Progress', 'progress_pct' => 60, 'note' => 'Found every heading on the news site.']], 'tasks' => [['title' => 'Send the keystroke sheet', 'due' => '']]])]);
[$st1, $d1] = $gen446();
[$st2, $d2] = $gen446(['updates' => true, 'track_id' => $tA446]);
$s = $sent446();
check($st1 === 200 && str_ends_with($s[0][0], 'only when the notes give one, otherwise "".' . ai_neutral_rule()) && !str_contains($s[0][0], '"goals"') && !str_contains($s[0][1], 'goals')
    && !array_key_exists('goal_updates', $d1) && !array_key_exists('tasks', $d1) && !array_key_exists('hours', $d1),
    'S1: without "updates" the note generator is told exactly what it was told before, and its reply has no new keys');
check($st2 === 200 && str_contains($s[1][0], '"homework":[{"title":"...","instructions":"...","due":"YYYY-MM-DD"}],"goals":[{"goal":1,"status":"In Progress","progress_pct":50,"note":"..."}],"tasks":[{"title":"...","due":"YYYY-MM-DD"}]}. ')
    && str_contains($s[1][0], $rules446 === session_update_prompt($open446, false)[1] ? $rules446 : session_update_prompt($open446, false)[1])
    && str_ends_with($s[1][1], "\n\nThe client's goals:\n1. Send an email with an attachment (now Not Started, 0% complete)\n2. Read a web page by headings (now In Progress, 40% complete)\n3. Read contracted braille labels (now In Progress, 10% complete)")
    && !str_contains($s[1][1], 'Already achieved') && !str_contains($s[1][1], 'finished track') && !str_contains($s[1][1], 'Another client'),
    'S1: with "updates" the shape and rules gain goals and tasks, and the notes are followed by the client\'s open goals, the note\'s track first');
check($d2['goal_updates'] === [['goal_id' => $gA2, 'goal' => 'Send an email with an attachment', 'track_id' => $tA446, 'track' => 'V446 screen reader track', 'current_status' => 'Not Started', 'current_pct' => 0,
        'status' => 'In Progress', 'progress_pct' => 60, 'note' => 'Found every heading on the news site.']]
    && $d2['tasks'] === [['title' => 'Send the keystroke sheet', 'due' => '']] && $d2['hours'] === null && $d2['hours_note'] === null && $d2['sections'] === $sections446
    && $progress446($gA2) === 0 && $tasks446($c446) === 0,
    'S1: the reply carries the drafted goal progress (with the goal\'s text, track and where it stands now) and tasks; nothing is saved by the generator');
$queue446([]);
[$st, $d] = $gen446(['updates' => true, 'track_id' => $tOther446]);
[$stb, $db2] = $gen446(['updates' => true, 'track_id' => 99999999]);
check($st === 422 && $d['error'] === 'That training track belongs to a different client.' && $stb === 422 && $db2['error'] === 'That training track was not found.' && $sent446() === [],
    'S1: a track of another client, or one that does not exist, is refused with nothing sent');

/* ---- S2: the reply is read leniently, and nothing is guessed ---- */
$g446 = session_update_goals($c446, $tA446);
$tomorrow446 = date('Y-m-d', strtotime('+1 day'));
$p = session_update_parse(['goals' => [
        ['goal' => 2, 'status' => 'Achieved', 'progress_pct' => 70, 'note' => ['Read the page', 'by headings.']],   // Achieved is 100; a list note is joined
        ['goal' => '1', 'status' => 'Finished', 'progress_pct' => 150, 'note' => 'Started the email.'],              // a wrong status and percent keep the goal's own
        ['goal' => 3, 'status' => 'In Progress', 'progress_pct' => 10, 'note' => ''],                                 // no change and no note: left out
        ['goal' => 2, 'status' => 'In Progress', 'progress_pct' => 50, 'note' => 'A second entry for the same goal'],
        ['goal' => 9, 'status' => 'In Progress', 'progress_pct' => 50, 'note' => 'No such goal'],
        ['goal' => 0, 'note' => 'Zero'], 'not a row', ['status' => 'In Progress'],
    ], 'tasks' => array_merge([
        ['title' => '  Order the braille display  ', 'due' => $tomorrow446], ['title' => 'Call the counselor', 'due' => 'next week'], ['title' => 'Old date', 'due' => '2020-01-01'],
        ['title' => '', 'due' => $tomorrow446], 'not a row', ['title' => str_repeat('t', 250)],
    ], array_fill(0, 12, ['title' => 'Extra task'])), 'hours_description' => "Practised   headings\nand links. " . str_repeat('x', 300)], $g446, true);
check(count($p['goal_updates']) === 2
    && [$p['goal_updates'][0]['goal_id'], $p['goal_updates'][0]['status'], $p['goal_updates'][0]['progress_pct'], $p['goal_updates'][0]['note']] === [$gA1, 'Achieved', 100, 'Read the page by headings.']
    && [$p['goal_updates'][1]['goal_id'], $p['goal_updates'][1]['status'], $p['goal_updates'][1]['progress_pct'], $p['goal_updates'][1]['note']] === [$gA2, 'Not Started', 0, 'Started the email.'],
    'S2: Achieved is 100%; a status or percent that cannot be used keeps the goal\'s own; an unknown goal number, a second entry for a goal, and a goal with no change and no note are left out');
check(count($p['tasks']) === SESSION_UPDATE_MAX_TASKS && $p['tasks'][0] === ['title' => 'Order the braille display', 'due' => $tomorrow446] && $p['tasks'][1] === ['title' => 'Call the counselor', 'due' => '']
    && $p['tasks'][2] === ['title' => 'Old date', 'due' => ''] && mb_strlen($p['tasks'][3]['title']) === 190
    && mb_strlen($p['hours_description']) === 200 && str_starts_with($p['hours_description'], 'Practised headings and links. x')
    && session_update_parse(['goals' => 'none', 'tasks' => 7], $g446, false) === ['goal_updates' => [], 'tasks' => [], 'hours_description' => ''],
    'S2: a task keeps only a real due date from today on, a title is cut to 190 characters, at most 10 tasks are kept; the hours sentence is one line of at most 200 characters; a reply without the keys gives none');
$queue446(['{"sections":["B","I","R","P"],"questions":[],"homework":[]}']);
[$st, $d] = $gen446(['updates' => true]);
check($st === 200 && $d['goal_updates'] === [] && $d['tasks'] === [] && $d['hours'] === null && $d['sections'] === ['B', 'I', 'R', 'P'],
    'S2: a reply that has the note but no goals or tasks still gives the note, with empty lists');

/* ---- S3: the hours a recording suggests ---- */
$recAt446 = date('Y-m-d H:i:s', time() - 7200); $recDay446 = date('Y-m-d', time() - 7200);
$recording446 = ['recorded_at' => $recAt446, 'duration_seconds' => 4400, 'consent_confirmed_at' => date('Y-m-d H:i:s', time() - 7260), 'spoken_notice' => true];
check(session_update_hours_for(4400) === 1.25 && session_update_hours_for(3600) === 1.0 && session_update_hours_for(450) === 0.25 && session_update_hours_for(449) === null && session_update_hours_for(21600) === 6.0,
    'S3: a recording\'s hours are its length to the nearest quarter hour; under seven and a half minutes is none');
$hoursGen446 = fn(array $extra) => $gen446(array_merge(['updates' => true, 'source' => 'recording', 'track_id' => $tA446, 'duration_seconds' => 4400, 'recorded_at' => $recAt446], $extra));
$queue446(array_fill(0, 8, $reply446(['hours_description' => 'Practised reading a news page by headings.'])));
[$st, $d] = $hoursGen446([]);
$sHours = $sent446();
[, $dShort] = $hoursGen446(['duration_seconds' => 300]);
[, $dSession] = $hoursGen446(['session_id' => 5]);
[, $dNoTrack] = $hoursGen446(['track_id' => 0]);
[, $dNoDate] = $hoursGen446(['recorded_at' => 'yesterday']);
[, $dTyped] = $gen446(['updates' => true, 'track_id' => $tA446, 'duration_seconds' => 4400, 'recorded_at' => $recAt446]);
$db->prepare("INSERT INTO work_logs (track_id, work_date, hours, description, created_by) VALUES (?, ?, 1.5, 'V446 already logged', 1)")->execute([$tA446, $recDay446]); $wlOld446 = (int)$db->lastInsertId();
[, $dLogged] = $hoursGen446([]);
check($st === 200 && $d['hours'] === ['hours' => 1.25, 'date' => $recDay446, 'description' => 'Practised reading a news page by headings.'] && $d['hours_note'] === null
    && str_contains($sHours[0][0], '"hours_description":"..."') && str_contains($sHours[0][0], 'for the hours on the invoice'),
    'S3: a recording with a track is given hours (1.25 for 73 minutes), the day it was recorded and the drafted description');
check($dShort['hours'] === null && $dSession['hours'] === null && $dNoTrack['hours'] === null && $dNoDate['hours'] === null && $dTyped['hours'] === null && $dShort['hours_note'] === 'The recording is under 8 minutes, so no hours are suggested from it.' && $dSession['hours_note'] === null && $dNoTrack['hours_note'] === null,
    'S3: no hours for a recording too short to round to any, a scheduled session\'s note, a note without a track, a time that cannot be read, or typed notes');
// 4.49.0: hours already on the track that day no longer stop the suggestion; the reply says they would be added.
check($dLogged['hours'] === ['hours' => 1.25, 'date' => $recDay446, 'description' => 'Practised reading a news page by headings.'] && $dLogged['hours_note'] === '1.5 hours are already logged on this track for that day. These hours would be added to them.',
    'S3 (4.49.0): when the track already has hours for that day the recording\'s hours are still suggested, and the reply says how many are logged and that these would be added');
$queue446([$reply446()]);
[, $dPlain] = $hoursGen446(['track_id' => $tB446]);
check($dPlain['hours'] === ['hours' => 1.25, 'date' => $recDay446, 'description' => 'Training session'], 'S3: without a drafted description the hours say "Training session"');

// 4.48.3: the same hours for a track chosen after the note was drafted (session_hours_suggest): no AI is asked.
$sug446 = fn(array $q) => $req446('GET', 'session_hours_suggest', [], array_merge(['track_id' => $tB446, 'duration_seconds' => '4400', 'recorded_at' => $recAt446], $q));
$queue446([]);
[$stS, $dS] = $sug446([]);
[, $dSLogged] = $sug446(['track_id' => $tA446]);
[, $dSDone] = $sug446(['track_id' => $tDone446]);
[, $dSSession] = $sug446(['session_id' => '5']);
[, $dSShort] = $sug446(['duration_seconds' => '300']);
[$stSBad, $dSBad] = $sug446(['duration_seconds' => 'long']);
[$stSWhen] = $sug446(['recorded_at' => 'yesterday']);
[$stSNone] = $sug446(['track_id' => '99999999']);
check($stS === 200 && $dS['hours'] === ['hours' => 1.25, 'date' => $recDay446, 'description' => 'Training session'] && $dS['hours_note'] === null && $sent446() === [],
    '4.48.3: a track chosen after the draft is given the recording\'s hours (1.25 for 73 minutes, the day it was recorded, "Training session"), and no AI is asked');
check($dSLogged['hours'] === ['hours' => 1.25, 'date' => $recDay446, 'description' => 'Training session'] && $dSLogged['hours_note'] === '1.5 hours are already logged on this track for that day. These hours would be added to them.'
    && $dSDone['hours'] === null && $dSDone['hours_note'] === 'This track is not active, so no hours are suggested from the recording.' && $dSSession['hours'] === null && $dSSession['hours_note'] === null
    && $dSShort['hours'] === null && $dSShort['hours_note'] === 'The recording is under 8 minutes, so no hours are suggested from it.',
    '4.48.3: none for a finished track or a recording too short, and each reply says why; none, and nothing said, for a scheduled session\'s note; 4.49.0: a track that already has hours that day is given hours, with a note that they would be added');
check($stSBad === 422 && str_contains((string)($dSBad['error'] ?? ''), 'duration_seconds') && $stSWhen === 422 && $stSNone === 404,
    '4.48.3: a length or time that cannot be read is refused, and a track that does not exist is not found');

/* ---- S4: the reviewed goal progress and tasks are saved with the note ---- */
$noteBody446 = fn(array $extra = []) => array_merge(['client_id' => $c446, 'subject' => 'V446 session note', 'body' => 'Synthetic note', 'track_id' => $tA446, 'idem_key' => $uuid446()], $extra);
$key446 = $uuid446();
$body446 = $noteBody446(['idem_key' => $key446, 'goal_updates' => [
        ['goal_id' => $gA1, 'status' => 'In Progress', 'progress_pct' => 60, 'note' => 'Found every heading.'],
        ['goal_id' => $gA2, 'status' => 'Achieved', 'progress_pct' => 30, 'note' => ''],
        ['goal_id' => $gB1, 'status' => 'Not Started', 'progress_pct' => 10, 'note' => 'Paused for now.'],
    ], 'tasks' => [['title' => 'Send the keystroke sheet', 'due' => $tomorrow446], ['title' => 'Call the counselor', 'due' => '']]]);
$notesBefore = $notes446($c446);
[$st, $d] = $req446('POST', 'add_note', $body446);
$noteId446 = (int)($d['id'] ?? 0);
check($st === 200 && $d['ok'] === true && $d['goals_recorded'] === 3 && $d['goals_kept'] === 0 && $d['tasks_added'] === 2 && $d['hours_logged'] === null && $d['hours_error'] === null && $d['warning'] === null
    && $d['updates_summary'] === 'Progress recorded on 3 goals. 2 tasks added to your tasks.' && $notes446($c446) === $notesBefore + 1,
    'S4: a note with reviewed goal progress and tasks is saved, and the reply counts them and says so in one sentence for the apps');
$gp446 = fn(int $g) => $db->query("SELECT progress_pct, status, note, recorded_by, idem_key FROM goal_progress WHERE goal_id = $g ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_NUM);
check($goalRow446($gA1) == ['In Progress', 60] && $gp446($gA1) == [60, 'In Progress', 'Found every heading.', 1, null]
    && $goalRow446($gA2) == ['Achieved', 100] && $gp446($gA2) == [100, 'Achieved', null, 1, null]
    && $goalRow446($gB1) == ['Not Started', 0] && $gp446($gB1)[0] == 0,
    'S4: each goal has its new status and percent and a history entry by the staff member; Achieved is 100, and a goal moved to Not Started with its percent untouched goes to 0');
$taskRows446 = $db->query("SELECT title, due_date, assigned_to, created_by, status, auto_key, details FROM tasks WHERE client_id = $c446 ORDER BY id")->fetchAll(PDO::FETCH_NUM);
check($taskRows446 == [['Send the keystroke sheet', $tomorrow446, 1, 1, 'Open', null, null], ['Call the counselor', null, 1, 1, 'Open', null, null]]
    && $audits446('goal.status', 'In Progress 60%, with a case note (Mac app)') === 1 && $audits446('goal.status', 'Achieved 100%, with a case note (Mac app)') === 1
    && $audits446('task.add', '2 from case note (Mac app)') === 1,
    'S4: the tasks are the staff member\'s own, open, linked to the client; the goals and tasks are in the audit log, marked as coming with a case note from the Mac app');
[$st, $d] = $req446('POST', 'add_note', $body446);
check($st === 200 && ($d['deduplicated'] ?? false) === true && $d['id'] === $noteId446 && $notes446($c446) === $notesBefore + 1 && $progress446($gA1) === 1 && $tasks446($c446) === 2,
    'S4: the same note sent again is acknowledged once: no second note, progress entry or task');
// The two smaller extremes.
$db->exec("UPDATE smart_goals SET status = 'In Progress', progress_pct = 40 WHERE id = $gA1");
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['goal_updates' => [['goal_id' => $gA1, 'status' => 'Not Started', 'progress_pct' => '25', 'note' => 'Set back.']]]), [], $iphone446);
check($st === 200 && $d['goals_recorded'] === 1 && $d['updates_summary'] === 'Progress recorded on 1 goal.' && $goalRow446($gA1) == ['Not Started', 25]
    && $audits446('goal.status', 'Not Started 25%, with a case note (mobile)') === 1,
    'S4: Not Started with a percent the staff member changed keeps that percent; a percent sent as text is read; from the phone the audit says mobile');
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['goal_updates' => [], 'tasks' => []]));
check($st === 200 && $d['goals_recorded'] === 0 && $d['tasks_added'] === 0 && $d['updates_summary'] === '', 'S4: empty lists save the note alone, with nothing added to its message');

/* ---- S5: what is refused, with its field, and nothing saved ---- */
$bad446 = [
    'another client\'s goal' => [['goal_updates' => [['goal_id' => $gOther, 'status' => 'In Progress', 'progress_pct' => 50, 'note' => '']]], 'goal_1', 'not one of this client\'s goals'],
    'no goal id' => [['goal_updates' => [['status' => 'In Progress', 'progress_pct' => 50]]], 'goal_1', 'not one of this client\'s goals'],
    'the same goal twice' => [['goal_updates' => [['goal_id' => $gA1, 'status' => 'In Progress', 'progress_pct' => 50, 'note' => ''], ['goal_id' => $gA1, 'status' => 'In Progress', 'progress_pct' => 60, 'note' => '']]], 'goal_2', 'in the list twice'],
    'a wrong status' => [['goal_updates' => [['goal_id' => $gA1, 'status' => 'Done', 'progress_pct' => 50, 'note' => '']]], 'goal_status_1', 'choose Not Started, In Progress or Achieved'],
    'percent over 100' => [['goal_updates' => [['goal_id' => $gB1, 'status' => 'In Progress', 'progress_pct' => 20, 'note' => ''], ['goal_id' => $gA1, 'status' => 'In Progress', 'progress_pct' => 101, 'note' => '']]], 'goal_pct_2', 'whole number from 0 to 100'],
    'percent not whole' => [['goal_updates' => [['goal_id' => $gA1, 'status' => 'In Progress', 'progress_pct' => 50.5, 'note' => '']]], 'goal_pct_1', 'whole number from 0 to 100'],
    'no percent' => [['goal_updates' => [['goal_id' => $gA1, 'status' => 'In Progress', 'note' => '']]], 'goal_pct_1', 'whole number from 0 to 100'],
    'note not text' => [['goal_updates' => [['goal_id' => $gA1, 'status' => 'In Progress', 'progress_pct' => 50, 'note' => ['a']]]], 'goal_note_1', 'written as text'],
    'goals not a list' => [['goal_updates' => ['goal_id' => $gA1]], 'goal_updates', 'must be a list'],
    'too many goals' => [['goal_updates' => array_fill(0, SESSION_UPDATE_MAX_GOALS + 1, ['goal_id' => $gA1, 'status' => 'In Progress', 'progress_pct' => 50, 'note' => ''])], 'goal_updates', 'at most ' . SESSION_UPDATE_MAX_GOALS . ' goals'],
    'task without a title' => [['tasks' => [['title' => 'Kept', 'due' => ''], ['title' => '   ', 'due' => '']]], 'task_title_2', 'say what needs doing'],
    'task title too long' => [['tasks' => [['title' => str_repeat('t', 191), 'due' => '']]], 'task_title_1', '190 characters maximum'],
    'task due not a date' => [['tasks' => [['title' => 'Call', 'due' => '2026-02-30']]], 'task_due_1', 'enter a valid date'],
    'task due a number' => [['tasks' => [['title' => 'Call', 'due' => 20261210]]], 'task_due_1', 'written as a date'],
    'tasks not a list' => [['tasks' => 'Call the counselor'], 'tasks', 'must be a list'],
    'too many tasks' => [['tasks' => array_fill(0, SESSION_UPDATE_MAX_TASKS + 1, ['title' => 'Call', 'due' => ''])], 'tasks', 'at most ' . SESSION_UPDATE_MAX_TASKS . ' tasks'],
    'hours without a recording' => [['session_hours' => ['hours' => 1.25, 'description' => 'Training session']], 'hours', 'only when it was drafted from a session recording'],
    'hours of zero' => [['recording' => $recording446, 'session_hours' => ['hours' => 0, 'description' => 'Training session']], 'hours', 'more than 0 and no more than 24'],
    'hours over 24' => [['recording' => $recording446, 'session_hours' => ['hours' => '24.5', 'description' => 'Training session']], 'hours', 'more than 0 and no more than 24'],
    'hours not a number' => [['recording' => $recording446, 'session_hours' => ['hours' => 'an hour', 'description' => 'Training session']], 'hours', 'as a number, such as 1.5'],
    'hours without a description' => [['recording' => $recording446, 'session_hours' => ['hours' => 1.25, 'description' => '  ']], 'hours_description', 'describe the activity'],
    'hours not an object' => [['recording' => $recording446, 'session_hours' => 1.25], 'hours', 'must be an object'],
];
$before446 = [$notes446($c446), $tasks446($c446), $progress446($gA1), $progress446($gB1), (int)$one446('SELECT COUNT(*) FROM work_logs'), (int)$one446('SELECT COUNT(*) FROM note_recordings')];
$failed = [];
foreach ($bad446 as $what => [$extra, $field, $msg]) {
    [$st, $d] = $req446('POST', 'add_note', $noteBody446($extra));
    if ($st !== 422 || ($d['ok'] ?? null) !== false || !isset($d['errors'][$field]) || !str_contains($d['errors'][$field], $msg) || $d['error'] !== $d['errors'][$field]) $failed[] = "$what: $st " . json_encode($d);
}
check($failed === [] && $before446 === [$notes446($c446), $tasks446($c446), $progress446($gA1), $progress446($gB1), (int)$one446('SELECT COUNT(*) FROM work_logs'), (int)$one446('SELECT COUNT(*) FROM note_recordings')],
    'S5: a goal that is not the client\'s, a goal twice, a wrong status, percent, note, task title or due date, too many rows, and wrong hours are each refused (422) on their own numbered field, with nothing saved' . ($failed ? ': ' . implode(' | ', $failed) : ''));

/* ---- S6: a goal marked Achieved since the draft is left as it is ---- */
$db->exec("UPDATE smart_goals SET status = 'Achieved', progress_pct = 100 WHERE id = $gB1");
$pB = $progress446($gB1);
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['goal_updates' => [['goal_id' => $gB1, 'status' => 'In Progress', 'progress_pct' => 30, 'note' => 'Drafted earlier.'], ['goal_id' => $gA1, 'status' => 'In Progress', 'progress_pct' => 45, 'note' => '']],
    'tasks' => [['title' => 'One more task', 'due' => '']]]));
check($st === 200 && $d['goals_recorded'] === 1 && $d['goals_kept'] === 1 && $goalRow446($gB1) == ['Achieved', 100] && $progress446($gB1) === $pB && $goalRow446($gA1) == ['In Progress', 45]
    && $d['updates_summary'] === 'Progress recorded on 1 goal. 1 goal was marked Achieved since the draft and left as it is. 1 task added to your tasks.',
    'S6: an entry drafted before someone marked the goal Achieved does not reopen it; the note, the other goal and the task are saved, and the message says the goal was left');
check(session_update_words(['goals' => 0, 'tasks' => 0, 'kept' => 2]) === ' 2 goals were marked Achieved since the draft and left as they are.' && session_update_words(['goals' => 2, 'tasks' => 1, 'kept' => 0], 1.0) === ' Progress recorded on 2 goals. 1 task added to your tasks. 1 hour logged.'
    && session_update_words([]) === '' && session_update_words([], 0.25) === ' 0.25 hours logged.',
    'S6: the sentence added to "Note saved." counts goals, goals left, tasks and hours, and is empty when there is nothing to say');
$db->exec("UPDATE smart_goals SET status = 'In Progress', progress_pct = 10 WHERE id = $gB1");

/* ---- S7: the hours are logged after the note, once, and never stop it ---- */
$db->exec("DELETE FROM work_logs WHERE id = $wlOld446");
$hoursKey446 = $uuid446();
$hoursBody446 = $noteBody446(['idem_key' => $hoursKey446, 'subject' => 'V446 recorded session', 'recording' => $recording446, 'session_hours' => ['hours' => '1.25', 'description' => 'Practised reading a news page by headings.'],
    'tasks' => [['title' => 'Email the summary', 'due' => '']]]);
[$st, $d] = $req446('POST', 'add_note', $hoursBody446);
$hoursNote446 = (int)($d['id'] ?? 0);
$wl446 = $db->query("SELECT track_id, work_date, hours, description, created_by, hourly_rate, idem_key, is_billed FROM work_logs WHERE idem_key = " . $db->quote($hoursKey446))->fetch(PDO::FETCH_NUM);
check($st === 200 && $d['hours_logged'] === 1.25 && $d['hours_error'] === null && $d['warning'] === null && $d['updates_summary'] === '1 task added to your tasks. 1.25 hours logged.'
    && $wl446 == [$tA446, $recDay446, 1.25, 'Practised reading a news page by headings.', 1, 50, $hoursKey446, 0]
    && $audits446('hours.log', '1.25 hrs (Mac app, with a case note drafted from a recording)') === 1 && $audits446('note.recording') >= 1,
    'S7: a note from a recording logs its reviewed hours on its track for the day of the recording, at the track\'s rate, under the note\'s key, and the reply and audit say so');
[$st, $d] = $req446('POST', 'add_note', $hoursBody446);
check($st === 200 && ($d['deduplicated'] ?? false) === true && $d['id'] === $hoursNote446 && $d['hours_logged'] === 1.25 && $d['hours_error'] === null && !array_key_exists('warning', $d)
    && (int)$one446("SELECT COUNT(*) FROM work_logs WHERE track_id = $tA446 AND work_date = " . $db->quote($recDay446)) === 1,
    'S7: the same note sent again logs nothing twice and still says how many hours were logged');
// The first send saved the note but stopped before the hours: the second send logs them.
$db->exec("DELETE FROM work_logs WHERE idem_key = " . $db->quote($hoursKey446));
[$st, $d] = $req446('POST', 'add_note', $hoursBody446);
check($st === 200 && ($d['deduplicated'] ?? false) === true && $d['hours_logged'] === 1.25 && (int)$one446("SELECT COUNT(*) FROM work_logs WHERE idem_key = " . $db->quote($hoursKey446)) === 1 && $notes446($c446) === $before446[0] + 2,
    'S7: a note sent again whose first send stopped before the hours has them logged then, with no second note');
// 4.49.0: hours already on the track for that day (a session split over two recordings): this note's hours are logged too, and no task is needed.
$tasksBefore = $tasks446($c446);
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['subject' => 'V446 second recording that day', 'recording' => $recording446, 'session_hours' => ['hours' => 0.5, 'description' => 'Second visit']]));
$twiceNote446 = (int)($d['id'] ?? 0);
check($st === 200 && $d['ok'] === true && $twiceNote446 > 0 && $d['hours_logged'] === 0.5 && $d['hours_error'] === null && $d['warning'] === null && $d['updates_summary'] === '0.5 hours logged.'
    && $db->query("SELECT hours FROM work_logs WHERE track_id = $tA446 AND work_date = " . $db->quote($recDay446) . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) == [1.25, 0.5]
    && (int)$one446("SELECT COUNT(*) FROM tasks WHERE auto_key = 'note-hours-$twiceNote446'") === 0
    && $tasks446($c446) === $tasksBefore,
    'S7 (4.49.0): a second recording on a day that already has hours on the track has its own hours logged as well, and no reminder task is made');
// No track, a scheduled session's note, and a track with no rate.
[$st, $d] = $req446('POST', 'add_note', ['client_id' => $c446, 'subject' => 'V446 no track', 'body' => 'Synthetic', 'idem_key' => $uuid446(), 'recording' => $recording446, 'session_hours' => ['hours' => 1, 'description' => 'Training session']]);
check($st === 200 && $d['hours_logged'] === null && str_starts_with((string)$d['hours_error'], 'The hours were not logged, because the note is not attached to a training track. Log them on the track.') && $d['id'] > 0,
    'S7: a note without a track is saved and says the hours were not logged');
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['subject' => 'V446 for a session', 'session_id' => 99999999, 'recording' => $recording446, 'session_hours' => ['hours' => 1, 'description' => 'Training session']]));
check($st === 200 && $d['id'] > 0 && $d['hours_logged'] === null && str_contains((string)$d['hours_error'], 'this note is for a session on the schedule') && str_contains((string)$d['warning'], 'this note is for a session on the schedule'),
    'S7: a note sent for a scheduled session never logs hours of its own');
$tNoRate446 = $track446($c446, 'V446 track without a rate', 'Active', 0);
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['subject' => 'V446 no rate', 'track_id' => $tNoRate446, 'recording' => $recording446, 'session_hours' => ['hours' => 1, 'description' => 'Training session']]));
check($st === 200 && $d['id'] > 0 && $d['hours_logged'] === null && str_starts_with((string)$d['hours_error'], 'The note is saved, but its hours were not logged: This track has no hourly rate.')
    && (int)$one446("SELECT COUNT(*) FROM work_logs WHERE track_id = $tNoRate446") === 0,
    'S7: hours a track cannot take (no hourly rate) are not logged, the note is saved, and the reason is the track\'s own sentence');

/* ---- S8: the website's note forms ---- */
$queue446([$reply446(['goals' => [['goal' => 1, 'status' => 'In Progress', 'progress_pct' => 55, 'note' => 'Sent a test email.'], ['goal' => 2, 'status' => 'In Progress', 'progress_pct' => 70, 'note' => 'Read by headings.']],
    'tasks' => [['title' => 'Send the <keystroke> sheet', 'due' => $tomorrow446]]])]);
$db->exec("UPDATE smart_goals SET status = 'In Progress', progress_pct = 20 WHERE id = $gA2");
[$code, $html] = $page446('client', ['id' => (string)$c446, 'tab' => 'notes'], ['ai_do' => 'generate', 'note_format' => 'BIRP', 'body' => 'Rough synthetic notes', 'subject' => 'V446 web note', 'track_id' => (string)$tA446]);
$sWeb = $sent446();
check($code === 0 && str_contains($sWeb[0][0], '"goals":[{"goal":1,') && str_contains($sWeb[0][1], "The client's goals:\n1. Send an email with an attachment (now In Progress, 20% complete)") && !str_contains($sWeb[0][0], 'hours_description'),
    'S8: the client page\'s Generate asks for goals and tasks (never hours), with the note\'s track first');
check(str_contains($html, '<fieldset id="gu-fields"><legend class="legend-h">Goal progress from this note <span class="hint">checked goals get this progress recorded when you save</span></legend>')
    && str_contains($html, '<input type="hidden" name="gu_goal[0]" value="' . $gA2 . '">')
    && str_contains($html, '<label><input type="checkbox" name="gu_include[0]" value="1" checked> Record progress<span class="visually-hidden"> (goal 1 of 2)</span>: Send an email with an attachment <span class="muted">(V446 screen reader track; now In Progress, 20%)</span></label>')
    && str_contains($html, '<label for="gus1">Status<span class="visually-hidden"> for goal 2 of 2</span></label><select id="gus1" name="gu_status[1]"')
    && str_contains($html, '<option selected>In Progress</option>') && str_contains($html, 'name="gu_pct[1]" value="70"') && str_contains($html, '>Read by headings.</textarea>')
    && str_contains($html, '<fieldset id="tk-fields"><legend class="legend-h">Follow-up tasks from this note <span class="hint">checked tasks are added to your own tasks when you save</span></legend>')
    && str_contains($html, 'Add this task<span class="visually-hidden"> (1 of 1): Send the &lt;keystroke&gt; sheet</span></label>')
    && str_contains($html, 'name="tk_title[0]" maxlength="190" value="Send the &lt;keystroke&gt; sheet"') && str_contains($html, 'name="tk_due[0]" value="' . $tomorrow446 . '"')
    && str_contains($html, 'confirm the goal progress and follow-up tasks, then Save note.'),
    'S8: the note form shows each drafted goal and task ticked, every control labelled with its row, the hints in the legends, and the message says to confirm them');
$webPost446 = fn(array $extra) => array_merge(['add_note' => '1', 'subject' => 'V446 web note', 'note_type' => 'Case Note', 'note_format' => 'free', 'body' => 'Synthetic web note', 'track_id' => (string)$tA446,
    'gu_goal' => [(string)$gA2, (string)$gA1, (string)$gOther], 'gu_include' => [0 => '1', 2 => '1'], 'gu_status' => ['In Progress', 'Achieved', 'Achieved'], 'gu_pct' => ['55', '100', '100'], 'gu_note' => ['Sent a test email.', 'Not ticked', 'Not this client'],
    'tk_title' => ['Send the sheet', 'Not ticked task', '   '], 'tk_include' => [0 => '1', 2 => '1'], 'tk_due' => [$tomorrow446, '', '']], $extra);
$nb = $notes446($c446); $tb = $tasks446($c446); $pOther = $progress446($gOther); $pA1 = $progress446($gA1);
[$code, , $sess] = $page446('client', ['id' => (string)$c446, 'tab' => 'notes'], $webPost446(['idem_key' => $uuid446()]));
check($code === 0 && $notes446($c446) === $nb + 1 && $goalRow446($gA2) == ['In Progress', 55] && $gp446($gA2)[2] === 'Sent a test email.' && $progress446($gA1) === $pA1 && $progress446($gOther) === $pOther
    && $goalRow446($gOther) == ['In Progress', 20] && $tasks446($c446) === $tb + 1 && $one446("SELECT title FROM tasks WHERE client_id = $c446 ORDER BY id DESC LIMIT 1") === 'Send the sheet'
    && str_contains($sess, 'Note added. Progress recorded on 1 goal. 1 task added to your tasks.') && $audits446('goal.status', 'In Progress 55%, with a case note') === 1,
    'S8: saving the client page\'s note records only the ticked goal and adds only the ticked, titled task; another client\'s goal posted into the form is ignored; the message says what was saved');
$nb = $notes446($c446); $tb = $tasks446($c446); $pA2 = $progress446($gA2);
[$code, , $sess] = $page446('client', ['id' => (string)$c446, 'tab' => 'notes'], $webPost446(['idem_key' => $uuid446(), 'gu_pct' => ['150', '100', '100'], 'tk_due' => ['2026-02-30', '', '']]));
check($code === 0 && $notes446($c446) === $nb && $tasks446($c446) === $tb && $progress446($gA2) === $pA2
    && str_contains($sess, 'gu_pct_0') && str_contains($sess, 'Goal 1: enter the percent complete as a whole number from 0 to 100, or clear it to keep 55%.') && str_contains($sess, 'tk_due_0')
    && str_contains($sess, 'client_note_updates') && str_contains($sess, 'Sent a test email.') && str_contains($sess, 'Send the sheet'),
    'S8: a ticked goal\'s wrong percent and a ticked task\'s wrong due date refuse the save on their own fields, nothing is saved, and the rows are kept for the form');
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch()),
    'field_errors' => ['gu_pct_0' => 'Goal 1: enter the percent complete as a whole number from 0 to 100, or clear it to keep 55%.'],
    'client_note_updates' => ['owner' => $c446, 'rows' => session_update_posted($webPost446(['gu_pct' => ['150', '100', '100']]), $c446)]]));
[$code, $html] = $page446('client', ['id' => (string)$c446, 'tab' => 'notes']);
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
check($code === 0 && str_contains($html, '<details id="addnote" open>') && str_contains($html, 'name="gu_pct[0]" value="150" aria-invalid="true" aria-describedby="err-gu_pct_0"')
    && str_contains($html, '<p class="field-error" id="err-gu_pct_0">Goal 1: enter the percent complete') && str_contains($html, 'href="#gup0"')
    && str_contains($html, 'name="gu_include[1]" value="1"> Record progress') && !str_contains($html, 'Another client goal') && str_contains($html, 'name="tk_title[1]" maxlength="190" value="Not ticked task"'),
    'S8: after a refused save the note form is open with the rows as they were typed, ticked or not, the error under its field and linked from the summary; a goal that is not the client\'s is gone');
// The track page: Generate, then Save session with the note.
$queue446([$reply446(['goals' => [['goal' => 2, 'status' => 'Achieved', 'progress_pct' => 100, 'note' => 'Read a full page.']], 'tasks' => [['title' => 'Book the next visit', 'due' => '']]])]);
[$code, $html] = $page446('track', ['id' => (string)$tA446], ['gen_track_note' => '1', 'note_format' => 'BIRP', 'body' => 'Rough synthetic track notes']);
$sTrack = $sent446();
check($code === 0 && str_contains($sTrack[0][1], "The client's goals:\n1. Send an email with an attachment") && str_contains($html, '<fieldset id="tgu-fields">') && str_contains($html, '<select id="tgus0" name="gu_status[0]"')
    && str_contains($html, '<option selected>Achieved</option>') && str_contains($html, '<fieldset id="ttk-fields">') && str_contains($html, 'id="ttkd0" name="tk_due[0]"')
    && str_contains($html, 'review the sections, confirm the goal progress and follow-up tasks, then Save session.'),
    'S8: the track page\'s Generate drafts the same rows, with ids of their own on that page');
$db->exec("DELETE FROM work_logs WHERE track_id = $tA446");
$nb = $notes446($c446); $tb = $tasks446($c446);
[$code, , $sess] = $page446('track', ['id' => (string)$tA446], ['add_log' => '1', 'work_date' => date('Y-m-d'), 'hours' => '1', 'description' => 'V446 web session', 'subject' => 'V446 track note', 'note_format' => 'free', 'body' => 'Synthetic track note',
    'gu_goal' => [(string)$gA1], 'gu_include' => ['1'], 'gu_status' => ['Achieved'], 'gu_pct' => [''], 'gu_note' => ['Read a full page.'], 'tk_title' => ['Book the next visit'], 'tk_include' => ['1'], 'tk_due' => ['']]);
check($code === 0 && $notes446($c446) === $nb + 1 && $goalRow446($gA1) == ['Achieved', 100] && $tasks446($c446) === $tb + 1 && (int)$one446("SELECT COUNT(*) FROM work_logs WHERE track_id = $tA446") === 1
    && str_contains($sess, '1 hour logged and the session note saved. Progress recorded on 1 goal. 1 task added to your tasks.'),
    'S8: Save session on the track page logs the hours, saves the note, records the ticked goal (a blank percent follows Achieved to 100) and adds the task, in one message');
$nb = $notes446($c446); $wb = (int)$one446("SELECT COUNT(*) FROM work_logs WHERE track_id = $tA446");
[$code, , $sess] = $page446('track', ['id' => (string)$tA446], ['add_log' => '1', 'work_date' => date('Y-m-d'), 'hours' => '1', 'description' => 'V446 web session two', 'subject' => 'V446 track note two', 'note_format' => 'free', 'body' => 'Synthetic',
    'gu_goal' => [(string)$gA2], 'gu_include' => ['1'], 'gu_status' => ['In Progress'], 'gu_pct' => ['half'], 'gu_note' => ['']]);
check($code === 0 && $notes446($c446) === $nb && (int)$one446("SELECT COUNT(*) FROM work_logs WHERE track_id = $tA446") === $wb && str_contains($sess, 'tn_gu_pct_0') && str_contains($sess, 'tn_updates'),
    'S8: on the track page a wrong percent refuses the whole session (no hours, no note) on the goal\'s own field, and the rows are kept');
/* ---- S9: "hours" stays a number for every action ---- */
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['hours' => ['hours' => 1, 'description' => 'Training session']]));
[$st2, $d2] = $req446('POST', 'log_hours', ['track_id' => $tA446, 'date' => date('Y-m-d'), 'hours' => ['hours' => 1], 'description' => 'Synthetic', 'idem_key' => $uuid446()]);
check($st === 400 && $d['error'] === 'Invalid input.' && $st2 === 400 && $d2['error'] === 'Invalid input.',
    'S9: the note\'s hours are named session_hours; "hours" sent as an object is still refused up front, for a note and for Log hours');

/* ---- S10: what an independent review of 4.46.0 found, fixed ---- */
// Newer progress recorded since the draft is kept; the drafted entry goes into the goal's history.
$db->exec("UPDATE smart_goals SET status = 'In Progress', progress_pct = 90 WHERE id = $gB1");
$pB = $progress446($gB1); $nb = $notes446($c446);
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['goal_updates' => [
    ['goal_id' => $gB1, 'status' => 'In Progress', 'progress_pct' => 60, 'note' => 'Drafted two days ago.', 'expected_status' => 'In Progress', 'expected_pct' => 10],
    ['goal_id' => 99999999, 'status' => 'In Progress', 'progress_pct' => 5, 'note' => 'Goal removed since.']]]));
$lastB = $db->query("SELECT progress_pct, status, note FROM goal_progress WHERE goal_id = $gB1 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_NUM);
check($st === 200 && $d['goals_recorded'] === 0 && $d['goals_newer'] === 1 && $d['goals_gone'] === 1 && $notes446($c446) === $nb + 1 && $goalRow446($gB1) == ['In Progress', 90]
    && $progress446($gB1) === $pB + 1 && $lastB == [60, 'In Progress', 'Drafted two days ago.']
    && $d['updates_summary'] === '1 goal has newer progress recorded since the draft, so your entry was added to its history and the newer progress was kept. 1 goal has been removed since the draft, so no progress was recorded on it.'
    && $audits446('goal.status', 'In Progress 60%, with a case note (Mac app; history only, the goal had changed since)') === 1,
    'S10: a drafted entry does not overwrite progress recorded since (it goes into the goal\'s history), and a goal removed since is left out without refusing the note; the message says both');
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['goal_updates' => [['goal_id' => $gB1, 'status' => 'In Progress', 'progress_pct' => 95, 'note' => '', 'expected_status' => 'In Progress', 'expected_pct' => 90]]]));
[$st2, $d2] = $req446('POST', 'add_note', $noteBody446(['goal_updates' => [['goal_id' => $gOther, 'status' => 'In Progress', 'progress_pct' => 95, 'note' => '']]]));
check($st === 200 && $d['goals_recorded'] === 1 && $d['goals_newer'] === 0 && $goalRow446($gB1) == ['In Progress', 95] && $st2 === 422 && isset($d2['errors']['goal_1']) && $goalRow446($gOther) == ['In Progress', 20],
    'S10: an entry whose goal stands where the draft showed is recorded; another client\'s goal is still refused');
// The website form carries where the goal stood when it was drawn.
[$code, , $sess] = $page446('client', ['id' => (string)$c446, 'tab' => 'notes'], ['add_note' => '1', 'subject' => 'V446 web newer', 'note_type' => 'Case Note', 'note_format' => 'free', 'body' => 'Synthetic web note', 'idem_key' => $uuid446(),
    'gu_goal' => [(string)$gB1], 'gu_was' => ['In Progress|10'], 'gu_include' => ['1'], 'gu_status' => ['In Progress'], 'gu_pct' => ['50'], 'gu_note' => ['Old web draft.']]);
check($code === 0 && $goalRow446($gB1) == ['In Progress', 95] && str_contains($sess, '1 goal has newer progress recorded since the draft'),
    'S10: on the website a form drawn before newer progress was recorded keeps the newer progress too');
// Name tags from the redacted prompt never reach a task, a goal's history or an invoice line.
$pTags = session_update_parse(['goals' => [['goal' => 1, 'status' => 'In Progress', 'progress_pct' => 50, 'note' => '[CLIENT] read the page. [COUNSELOR] agreed with [CLIENT].']],
    'tasks' => [['title' => 'Call [GUARDIAN] about the display', 'due' => '']], 'hours_description' => '[CLIENT] practised headings with [STAFF].'], session_update_goals($c446, $tA446), true);
check(($pTags['goal_updates'][0]['note'] ?? '') === 'The client read the page. The counselor agreed with the client.' && $pTags['tasks'][0]['title'] === 'Call the guardian about the display'
    && $pTags['hours_description'] === 'The client practised headings with the instructor.' && session_update_plain_names('No tags [bracketed] here') === 'No tags [bracketed] here',
    'S10: a name tag the AI repeats is put into plain words in the drafts (the hours line goes on an invoice); other brackets are left');
// A reply cut off with the drafts asked for: the note is drafted again on its own, and the reply says why it has no drafts.
$queue446([['content' => substr($reply446(), 0, 40), 'finish' => 'length'], $reply446(['goals' => [['goal' => 1, 'status' => 'Achieved', 'progress_pct' => 100, 'note' => 'ignored']]])]);
[$st, $d] = $gen446(['updates' => true, 'track_id' => $tA446]);
$sCut = $sent446();
$queue446([['content' => substr($reply446(), 0, 40), 'finish' => 'length']]);
[$st2, $d2] = $gen446();
check($st === 200 && $d['sections'] === $sections446 && $d['goal_updates'] === [] && $d['tasks'] === [] && str_starts_with((string)$d['updates_note'], 'These notes are long, so only the note was drafted')
    && count($sCut) === 2 && str_contains($sCut[0][0], '"goals":[') && !str_contains($sCut[1][0], '"goals":[') && !str_contains($sCut[1][1], "The client's goals")
    && $st2 !== 200 && str_contains((string)$d2['error'], 'too long to convert in one go'),
    'S10: when the goals and tasks do not fit in the reply, the note is drafted again without them (as before 4.46.0) and the reply says so; without updates a cut-off reply is refused as before');
$queue446([$reply446()]);
[, $d] = $gen446(['updates' => true]);
check(array_key_exists('updates_note', $d) && $d['updates_note'] === null, 'S10: a reply that fits has no such note');
// The hours step looks for this note's own hours again once it holds the track, before it logs any.
$try446 = (string)file_get_contents($root . '/public/inc/session_updates.php');
$try446 = substr($try446, (int)strpos($try446, 'function session_update_note_hours_try('));
check(strpos($try446, 'FOR UPDATE') !== false && strpos($try446, 'FOR UPDATE') < strpos($try446, 'WHERE idem_key = ? AND created_by = ? LOCK IN SHARE MODE')
    && strpos($try446, 'WHERE idem_key = ? AND created_by = ? LOCK IN SHARE MODE') < strpos($try446, '$logId = auto_log_session($trackId, $date,')
    && !str_contains($try446, 'were not logged a second time'),
    'S10: a second send of the same note that waited for the track finds the first send\'s hours as its own, and is not told to log them again');
// A refusal by the authorization is worded for a note that is saved.
$tExpired446 = $track446($c446, 'V446 expired authorization');
$db->prepare('UPDATE training_tracks SET start_date = ?, expiration_date = ?, authorized_hours = 10 WHERE id = ?')->execute([date('Y-m-d', time() - 90 * 86400), date('Y-m-d', time() - 30 * 86400), $tExpired446]);
$nb = $notes446($c446);
[$st, $d] = $req446('POST', 'add_note', $noteBody446(['subject' => 'V446 expired', 'track_id' => $tExpired446, 'recording' => $recording446, 'session_hours' => ['hours' => 1, 'description' => 'Training session']]));
check($st === 200 && $notes446($c446) === $nb + 1 && $d['hours_logged'] === null && str_starts_with((string)$d['hours_error'], 'The note is saved, but its hours were not logged: ')
    && !str_contains((string)$d['hours_error'], 'nothing was saved') && !str_contains((string)$d['warning'], 'nothing was saved')
    && !str_contains((string)$one446("SELECT details FROM tasks WHERE auto_key = 'note-hours-" . (int)$d['id'] . "'"), 'nothing was saved'),
    'S10: hours the authorization refuses leave the note saved, and neither the message nor the reminder task says "nothing was saved": ' . json_encode($d['hours_error']));
// The track page: hours with no note cannot carry ticked rows, and says so.
$wb = (int)$one446("SELECT COUNT(*) FROM work_logs WHERE track_id = $tB446"); $tb = $tasks446($c446);
[$code, , $sess] = $page446('track', ['id' => (string)$tB446], ['add_log' => '1', 'work_date' => date('Y-m-d'), 'hours' => '1', 'description' => 'V446 hours only', 'note_format' => 'free', 'body' => '',
    'gu_goal' => [(string)$gB1], 'gu_was' => ['In Progress|95'], 'gu_include' => ['1'], 'gu_status' => ['Achieved'], 'gu_pct' => ['100'], 'gu_note' => [''], 'tk_title' => ['Lone task'], 'tk_include' => ['1'], 'tk_due' => ['']]);
check($code === 0 && (int)$one446("SELECT COUNT(*) FROM work_logs WHERE track_id = $tB446") === $wb && $tasks446($c446) === $tb && $goalRow446($gB1) == ['In Progress', 95]
    && str_contains($sess, 'The ticked goal progress and follow-up tasks are saved with a session note.') && str_contains($sess, 'tn_updates'),
    'S10: on the track page, hours saved without a note are refused while goal or task rows are ticked, and the rows are kept');
} finally {
    file_put_contents($tmp . '/core.php', $originalCore446);
    @unlink($queueFile446); @unlink($logFile446);
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin446['role'], $admin446['group_id']]);
    $db->exec('DELETE FROM settings');
    $restore446 = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings446 as $name => $value) $restore446->execute([$name, $value]);
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'idem:%' OR email LIKE 'ai-%'");
    putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_INPUT'); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings446 && file_get_contents($tmp . '/core.php') === $originalCore446,
    'v446: every setting and the temporary core are as they were before this file');
