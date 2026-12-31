<?php
// Included by full_schema.php after v448_cases.php, against its synthetic database only: 4.49.0,
// the apps' casework actions (inc/api_449.php) and the paging added to api.php's own lists. Every
// request goes through api.php's own input parsing, with its HTTP status; the AI provider is never
// called (its transport is replaced by one that answers from a queue). For each action: what it
// answers, each refusal (permission, caseload, bad input) and its audit row; and the website step
// each one shares its function with still does what it did. Made-up people only; every setting,
// the administrator's account and the temporary core this file changes are put back at its end.
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$settings449a = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin449a = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
$db->exec('DELETE FROM login_attempts');
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
$one449a = fn(string $sql) => $db->query($sql)->fetchColumn();
$auditFrom449a = (int)$one449a('SELECT COALESCE(MAX(id), 0) FROM audit_log');
$audits449a = fn(string $action, string $like = '%'): int => (int)$one449a('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom449a . ' AND action=' . $db->quote($action) . ' AND detail LIKE ' . $db->quote($like));
$uuid449a = fn(): string => strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)));
$setting449a = function (string $name, ?string $value) use ($db): void {
    if ($value === null) { $db->prepare('DELETE FROM settings WHERE name = ?')->execute([$name]); return; }
    $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$name, $value]);
};
$mac449a = 'Mac 4.49.0 (87)';

// The substituted AI transport (as v446): each reply comes from a queue.
$originalCore449a = file_get_contents($tmp . '/core.php');
$aiSource449a = file_get_contents($root . '/public/inc/ai.php');
$aiStart449a = strpos($aiSource449a, 'function ai_http('); $aiEnd449a = $aiStart449a === false ? false : strpos($aiSource449a, "/**\n * Send a system", $aiStart449a);
if ($aiStart449a === false || $aiEnd449a === false) throw new RuntimeException('Test harness: could not locate ai_http() in inc/ai.php. Refusing to continue: the real network transport would be used.');
$queueFile449a = $tmp . '/ai449a_queue.json'; $logFile449a = $tmp . '/ai449a_sent.jsonl';
$stub449a = 'function ai_http(string $url,array $headers,string $body): array { file_put_contents(' . var_export($logFile449a, true) . ', $body . "\n", FILE_APPEND);'
    . ' $q = json_decode((string)@file_get_contents(' . var_export($queueFile449a, true) . '), true) ?: []; $r = array_shift($q) ?? ["content" => "Synthetic reply", "finish" => "stop"];'
    . ' file_put_contents(' . var_export($queueFile449a, true) . ', json_encode($q));'
    . ' return [200,["choices"=>[["message"=>["content"=>$r["content"]],"finish_reason"=>$r["finish"]]]],""]; }' . "\n\n";
file_put_contents($tmp . '/ai449a.php', substr($aiSource449a, 0, $aiStart449a) . $stub449a . substr($aiSource449a, $aiEnd449a));
file_put_contents($tmp . '/core.php', swap_required(var_export($root . '/public/inc', true) . " . '/ai.php'", var_export($tmp . '/ai449a.php', true), $originalCore449a, 'the temporary core.php (AI transport stub)'));
$queue449a = function (array $replies) use ($queueFile449a, $logFile449a): void {
    file_put_contents($queueFile449a, json_encode(array_map(fn($r) => ['content' => $r, 'finish' => 'stop'], $replies)));
    @unlink($logFile449a);
};
$sentCount449a = fn(): int => count(array_filter(explode("\n", (string)@file_get_contents($logFile449a))));

// Any API request with its HTTP status. $app: the X-App-Version header ('' is a phone app with none).
file_put_contents($tmp . '/v449a_req.php', '<?php register_shutdown_function(function () { fwrite(STDERR, "\nV449ASTATUS:" . (int)http_response_code()); }); $_GET = json_decode($argv[1], true); $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . str_repeat("a", 64); $_SERVER["REQUEST_METHOD"] = $argv[2]; if ($argv[3] !== "") $_SERVER["HTTP_X_APP_VERSION"] = $argv[3]; require ' . var_export($tmp . '/api.php', true) . ';');
$req449a = function (string $method, string $action, array $body = [], array $query = [], string $app = '') use ($tmp, $noSecret): array {
    putenv('CMS_TEST_INPUT=' . json_encode($body === [] ? new stdClass() : $body));
    $p = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v449a_req.php', json_encode(['action' => $action] + $query), $method, $app], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $noSecret("api.php $action", $out . $err);
    $status = preg_match('/V449ASTATUS:(\d+)/', $err, $m) ? (int)$m[1] : 0;
    $d = json_decode($out, true);
    if (!is_array($d)) throw new RuntimeException("$method $action: $err $out");
    if (($d['error'] ?? '') === 'Something went wrong on the server. Nothing was saved.') throw new RuntimeException("$method $action crashed: $err");
    return [$status, $d];
};
$get449a = fn(string $action, array $query = [], string $app = '') => $req449a('GET', $action, [], $query, $app);
$post449a = fn(string $action, array $body = [], string $app = '') => $req449a('POST', $action, $body, [], $app);
// A staff page as the administrator; stderr must be empty. The session a POST leaves (its flash) is third.
$page449a = function (string $name, array $query, ?array $post = null) use ($renderPage, $tmp): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $renderPage($name, $query, $post);
    if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
    $sess = '';
    foreach (glob($tmp . '/sess_*') ?: [] as $f) $sess .= (string)file_get_contents($f);
    return [$res[0], $res[1], $sess];
};
// Who user 1 is: the administrator (null), or an instructor in a group.
$group449a = function (string $name, string $perms, int $scoped = 0) use ($db): int { $db->prepare('INSERT INTO `groups` (name, perms, own_caseload_only) VALUES (?,?,?)')->execute([$name, $perms, $scoped]); return (int)$db->lastInsertId(); };
$as449a = fn(?int $group) => $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$group === null ? 'admin' : 'instructor', $group]);
$gScoped449a = $group449a('V449A own caseload', 'clients;schedule;referrals;billing', 1);
$gNone449a = $group449a('V449A equipment only', 'equipment');
$gClients449a = $group449a('V449A clients only', 'clients');
$gBilling449a = $group449a('V449A billing only', 'billing');
$noAccess449a = 'Your account does not have access to that area. Ask an administrator if you need it.';
$notMine449a = 'That client is not on your caseload.';
$refused449a = fn(array $r, int $status, string $error): bool => $r[0] === $status && ($r[1]['ok'] ?? null) === false && ($r[1]['error'] ?? '') === $error;
$ids449a = fn(array $rows): array => array_map(fn($r) => (int)$r['id'], $rows);

// Made-up people: one client on user 1's caseload, one on nobody's, and another staff member.
$db->prepare("INSERT INTO users (name, email, password_hash, role) VALUES ('V449A Other Staff', 'v449a-other@example.invalid', ?, 'instructor')")->execute([password_hash('V449a-synthetic-pass-1', PASSWORD_DEFAULT)]);
$other449a = (int)$db->lastInsertId();
$nameA449a = 'Philippa Thistlewaite'; $nameB449a = 'Leopold Ravensworth';
$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('$nameA449a', 1, 'Active Training')"); $cA449a = (int)$db->lastInsertId();
$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('$nameB449a', NULL, 'Active Training')"); $cB449a = (int)$db->lastInsertId();
$track449a = function (int $client, string $title) use ($db): int {
    $db->prepare("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate) VALUES (?, ?, 'V449A', 'State VR', 50)")->execute([$client, $title]);
    return (int)$db->lastInsertId();
};
$tA449a = $track449a($cA449a, 'V449A screen reader track'); $tA2449a = $track449a($cA449a, 'V449A braille track'); $tB449a = $track449a($cB449a, 'V449A other client track');
$day449a = fn(int $days, string $time = '10:00:00'): string => date('Y-m-d', strtotime(($days >= 0 ? '+' : '') . $days . ' days')) . ' ' . $time;
$session449a = function (int $client, int $track, int $staff, int $days, string $status, array $more = []) use ($db, $day449a): int {
    $db->prepare('INSERT INTO scheduled_sessions (client_id, track_id, user_id, start_at, end_at, status, note_pending, group_uid) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$client, $track, $staff, $day449a($days), $day449a($days, '11:00:00'), $status, $more['note_pending'] ?? 0, $more['group_uid'] ?? null]);
    return (int)$db->lastInsertId();
};

try {
foreach (['ai_enabled' => '1', 'ai_api_key' => $secrets['ai'], 'ai_provider' => 'openai', 'ai_base_url' => '', 'ai_model' => '', 'ai_redact' => '1'] as $k => $v) $setting449a($k, $v);
$setting449a('ai_feat_homework_draft', null);

/* ---------- closed_sessions ---------- */
$sDone449a = $session449a($cA449a, $tA449a, 1, -1, 'Completed', ['note_pending' => 1]);
$sNoShow449a = $session449a($cA449a, $tA449a, 1, -2, 'No Show');
$sCancel449a = $session449a($cA449a, $tA449a, $other449a, -3, 'Cancelled');
$sOtherDone449a = $session449a($cB449a, $tB449a, $other449a, -4, 'Completed');
[$st, $d] = $get449a('closed_sessions', ['client_id' => $cA449a]);
$row = $d['sessions'][0] ?? [];
check($st === 200 && $ids449a($d['sessions']) === [$sDone449a, $sNoShow449a, $sCancel449a] && $d['total'] === 3 && $d['limit'] === 30 && $d['offset'] === 0 && $d['more'] === false
    && $d['filtered'] === true && $d['statuses'] === ['Completed', 'No Show', 'Cancelled'] && is_array($d['offices']),
    'closed_sessions: a client\'s closed sessions, newest first, with the total: ' . json_encode([$st, $d['total'] ?? null]));
check($row['status'] === 'Completed' && $row['client'] === $nameA449a && $row['client_id'] === $cA449a && $row['instructor'] === 'Test Admin' && $row['track_id'] === $tA449a
    && $row['track_title'] === 'V449A screen reader track' && $row['note_pending'] === true && $row['can_write_note'] === true && $row['is_remote'] === false && $row['group_uid'] === null
    && $d['sessions'][1]['note_pending'] === false,
    'closed_sessions: a row says the client, the instructor, the track and that its note is not written yet: ' . json_encode($row));
[$st, $d] = $get449a('closed_sessions');
[$st2, $d2] = $get449a('closed_sessions', ['client_id' => $cB449a]);
check($st === 200 && $d['filtered'] === false && $d['total'] === (int)$one449a("SELECT COUNT(*) FROM scheduled_sessions WHERE status <> 'Scheduled'") && count($d['sessions']) === min(30, $d['total'])
    && $d['empty_text'] === 'No closed sessions yet.' && $st2 === 200 && $ids449a($d2['sessions']) === [$sOtherDone449a] && $d2['sessions'][0]['instructor'] === 'V449A Other Staff',
    'closed_sessions: with no filter an unrestricted user gets everyone\'s latest 30, as the page');
[$st, $d] = $get449a('closed_sessions', ['client_id' => $cA449a, 'limit' => '2']);
[$st2, $d2] = $get449a('closed_sessions', ['client_id' => $cA449a, 'limit' => '2', 'offset' => '2']);
check($st === 200 && $ids449a($d['sessions']) === [$sDone449a, $sNoShow449a] && $d['more'] === true && $d['total'] === 3 && $d['limit'] === 2
    && $st2 === 200 && $ids449a($d2['sessions']) === [$sCancel449a] && $d2['more'] === false && $d2['offset'] === 2,
    'closed_sessions: offset and limit page through the list, and more says whether rows remain');
[$st, $d] = $get449a('closed_sessions', ['client_id' => $cA449a, 'status' => 'No Show']);
[$st2, $d2] = $get449a('closed_sessions', ['client_id' => $cA449a, 'from' => substr($day449a(-2), 0, 10), 'to' => substr($day449a(-2), 0, 10)]);
[$st3, $d3] = $get449a('closed_sessions', ['client_id' => $cA449a, 'mine' => '1']);
[$st4, $d4] = $get449a('closed_sessions', ['client_id' => $cA449a, 'from' => '2001-01-01', 'to' => '2001-01-02']);
check($ids449a($d['sessions']) === [$sNoShow449a] && $ids449a($d2['sessions']) === [$sNoShow449a] && $ids449a($d3['sessions']) === [$sDone449a, $sNoShow449a]
    && $st4 === 200 && $d4['sessions'] === [] && $d4['total'] === 0 && $d4['empty_text'] === 'No closed sessions match.',
    'closed_sessions: the status, the date range and "mine" each narrow the list, and nothing matching says so');
check($refused449a($get449a('closed_sessions', ['status' => 'Scheduled']), 422, 'Status: choose Completed, No Show or Cancelled.')
    && $refused449a($get449a('closed_sessions', ['from' => 'last week']), 422, 'From must be a valid date (YYYY-MM-DD).')
    && $refused449a($get449a('closed_sessions', ['to' => '2026-02-31']), 422, 'To must be a valid date (YYYY-MM-DD).')
    && $refused449a($get449a('closed_sessions', ['from' => '2026-03-02', 'to' => '2026-03-01']), 422, 'To: choose a day on or after the From day.')
    && $refused449a($get449a('closed_sessions', ['office_id' => '99999999']), 422, 'Office: choose one from the list.')
    && $refused449a($get449a('closed_sessions', ['limit' => '0']), 422, 'Limit must be a whole number from 1 to 100.')
    && $refused449a($get449a('closed_sessions', ['limit' => '101']), 422, 'Limit must be a whole number from 1 to 100.')
    && $refused449a($get449a('closed_sessions', ['offset' => '-1']), 422, 'Offset must be a whole number, 0 or more.')
    && $refused449a($get449a('closed_sessions', ['client_id' => '99999999']), 404, 'Client not found.'),
    'closed_sessions: a status, date, office, limit, offset or client that is not valid is refused with its sentence');
[$st, $d] = $get449a('closed_sessions', ['status' => 'Scheduled']);
check(($d['errors']['status'] ?? '') === 'Status: choose Completed, No Show or Cancelled.', 'closed_sessions: a refused filter names its field');
$as449a($gScoped449a);
[$st, $d] = $get449a('closed_sessions', ['limit' => '100']);
check($st === 200 && in_array($sDone449a, $ids449a($d['sessions']), true) && !in_array($sOtherDone449a, $ids449a($d['sessions']), true)
    && !array_filter($d['sessions'], fn($s) => $s['client_id'] === $cB449a)
    && $refused449a($get449a('closed_sessions', ['client_id' => $cB449a]), 403, $notMine449a),
    'closed_sessions: staff limited to their caseload get only its sessions, and another caseload\'s client is refused');
$as449a($gNone449a);
check($refused449a($get449a('closed_sessions'), 403, $noAccess449a) && $refused449a($get449a('close_sessions_choices'), 403, $noAccess449a)
    && $refused449a($post449a('close_sessions', ['session_ids' => [$sDone449a], 'to' => 'No Show']), 403, $noAccess449a),
    'closed_sessions, close_sessions_choices and close_sessions need the scheduling permission');
$as449a(null);
[$code, $html] = $page449a('schedule', []);
// The page's latest 30: the other client's session is on the page exactly when it is among them.
$latest449a = $db->query("SELECT id FROM scheduled_sessions WHERE status <> 'Scheduled' ORDER BY start_at DESC, id DESC LIMIT 30")->fetchAll(PDO::FETCH_COLUMN);
$past449a = (string)substr($html, (int)strpos($html, 'id="past-h"'));
check($code === 0 && str_contains($html, 'Closed sessions (latest 30') && str_contains($past449a, 'id="s-' . $sDone449a . '"') && str_contains($past449a, $nameA449a)
    && str_contains($past449a, 'id="s-' . $sOtherDone449a . '"') === in_array($sOtherDone449a, array_map('intval', $latest449a), true)
    && !array_filter(array_map('intval', $latest449a), fn($sid) => !str_contains($past449a, 'id="s-' . $sid . '"')),
    'schedule.php still lists the latest 30 closed sessions, from the shared function');

/* ---------- close_sessions_choices and close_sessions ---------- */
$e1449a = $session449a($cA449a, $tA449a, 1, -5, 'Scheduled'); $e2449a = $session449a($cA449a, $tA449a, 1, -6, 'Scheduled'); $e3449a = $session449a($cA449a, $tA449a, 1, -7, 'Scheduled');
$eGroup449a = $session449a($cA449a, $tA449a, 1, -5, 'Scheduled', ['group_uid' => 'v449agroup01']);
$eFuture449a = $session449a($cA449a, $tA449a, 1, 3, 'Scheduled');
$eOther449a = $session449a($cB449a, $tB449a, $other449a, -5, 'Scheduled');
[$st, $d] = $get449a('close_sessions_choices');
$choice = array_values(array_filter($d['sessions'], fn($s) => $s['id'] === $e1449a))[0] ?? [];
check($st === 200 && !array_diff([$e1449a, $e2449a, $e3449a, $eOther449a], $ids449a($d['sessions'])) && !array_intersect([$eGroup449a, $eFuture449a, $sDone449a], $ids449a($d['sessions']))
    && $d['offered'] === true && $choice['client'] === $nameA449a && $choice['label'] === $nameA449a . ', ' . date('D M j, g:i A', strtotime($day449a(-5)))
    && $d['title'] === 'Record several as no-show or cancelled' && $d['to_choices'] === [['value' => 'No Show', 'label' => 'No show'], ['value' => 'Cancelled', 'label' => 'Cancelled']]
    && $d['to_default'] === 'No Show' && $d['button'] === 'Record the chosen sessions' && $d['confirm'] === 'Record the chosen sessions? Each client\'s counselor is emailed about a no-show.',
    'close_sessions_choices: the ended one-to-one sessions still Scheduled, never a group\'s sitting or a session to come, with the page\'s words');
// The same list in order: the oldest first, as the page.
check(array_search($e3449a, $ids449a($d['sessions']), true) < array_search($e1449a, $ids449a($d['sessions']), true), 'close_sessions_choices: oldest first');
$as449a($gScoped449a);
[$st, $d] = $get449a('close_sessions_choices');
check($st === 200 && !array_diff([$e1449a, $e2449a, $e3449a], $ids449a($d['sessions'])) && !in_array($eOther449a, $ids449a($d['sessions']), true),
    'close_sessions_choices: staff limited to their caseload are offered only its sessions');
[$st, $d] = $post449a('close_sessions', ['session_ids' => [$e1449a, $eOther449a, $eGroup449a, $eFuture449a, 99999999], 'to' => 'No Show']);
$why = array_column($d['skipped'] ?? [], 'why', 'id'); $names = array_column($d['skipped'] ?? [], 'name', 'id');
$notEnded449a = 'It is not an ended one-to-one session: it has not ended yet, it is a sitting of a group, or it no longer exists.';
check($st === 200 && $d['ok'] === true && $d['recorded'] === 1 && $d['recorded_ids'] === [$e1449a] && $d['to'] === 'No Show'
    && $d['message'] === '1 session recorded as No Show. 4 could not be (already recorded, or not on your caseload).'
    && $why === [$eOther449a => 'It is not on your caseload.', $eGroup449a => $notEnded449a, $eFuture449a => $notEnded449a, 99999999 => $notEnded449a]
    && $names[$eOther449a] === 'Session #' . $eOther449a && !str_contains(json_encode($d), $nameB449a),
    'close_sessions: one recorded, and each one skipped is named with why, without another caseload\'s client: ' . json_encode($d));
check($one449a("SELECT status FROM scheduled_sessions WHERE id = $e1449a") === 'No Show' && $one449a("SELECT status FROM scheduled_sessions WHERE id = $eOther449a") === 'Scheduled'
    && $one449a("SELECT status FROM scheduled_sessions WHERE id = $eGroup449a") === 'Scheduled' && $one449a("SELECT status FROM scheduled_sessions WHERE id = $eFuture449a") === 'Scheduled'
    && $audits449a('session.no_show', 'No Show (mobile, several at once)') === 1
    && (int)$one449a("SELECT COUNT(*) FROM audit_log WHERE id > $auditFrom449a AND action = 'session.no_show' AND entity_id = $e1449a") === 1,
    'close_sessions: only the caller\'s ended one-to-one session changed, with the single outcome\'s audit row and the channel');
[$st, $d] = $post449a('close_sessions', ['session_ids' => [$e1449a], 'to' => 'Cancelled']);
check($st === 409 && $d['ok'] === false && $d['error'] === 'Nothing was recorded: 1 could not be (already recorded, or not on your caseload).' && $d['recorded'] === 0
    && $d['skipped'] === [['id' => $e1449a, 'name' => $nameA449a . ', ' . date('D M j, g:i A', strtotime($day449a(-5))), 'why' => 'Its outcome was already recorded.']]
    && $one449a("SELECT status FROM scheduled_sessions WHERE id = $e1449a") === 'No Show',
    'close_sessions: a session whose outcome is already recorded is skipped by name, and nothing recorded is a refusal: ' . json_encode($d));
[$st, $d] = $post449a('close_sessions', ['session_ids' => $e2449a . ',' . $e2449a, 'to' => 'Cancelled'], $mac449a);
check($st === 200 && $d['recorded'] === 1 && $d['skipped'] === [] && $d['message'] === '1 session recorded as Cancelled.' && $one449a("SELECT status FROM scheduled_sessions WHERE id = $e2449a") === 'Cancelled'
    && $audits449a('session.cancel', 'Cancelled (Mac app, several at once)') === 1,
    'close_sessions: ids may be sent as "3,5", an id sent twice counts once, and the Mac app is named in the audit row');
check($refused449a($post449a('close_sessions', ['session_ids' => [$e3449a], 'to' => 'Completed']), 422, 'Record them as: choose No show or Cancelled.')
    && $refused449a($post449a('close_sessions', ['session_ids' => [$e3449a]]), 422, 'Record them as: choose No show or Cancelled.')
    && $refused449a($post449a('close_sessions', ['session_ids' => [], 'to' => 'No Show']), 422, 'Nothing was recorded: choose at least one session.')
    && $refused449a($post449a('close_sessions', ['to' => 'No Show']), 422, 'Nothing was recorded: choose at least one session.')
    && $refused449a($post449a('close_sessions', ['session_ids' => array_merge([$e3449a], range(90000001, 90000200)), 'to' => 'No Show']), 422, 'Choose 200 sessions or fewer at a time.')
    && $refused449a($get449a('close_sessions', ['to' => 'No Show']), 405, 'Use POST for changes.')
    && $one449a("SELECT status FROM scheduled_sessions WHERE id = $e3449a") === 'Scheduled',
    'close_sessions: an outcome other than No Show or Cancelled, no sessions, more than 200 sessions, and GET are refused, and nothing changes');
$as449a(null);
[$code, $html] = $page449a('schedule', []);
$box449a = fn(int $sid): bool => str_contains($html, 'name="bulk_ids[]" value="' . $sid . '"');
check($code === 0 && $box449a($e3449a) && $box449a($eOther449a) && !$box449a($eGroup449a) && !$box449a($e1449a) && !$box449a($eFuture449a),
    'schedule.php offers the same sessions to record several at once, from the shared function');
[$code, , $sess] = $page449a('schedule', [], ['bulk_outcome' => '1', 'bulk_ids' => [(string)$e3449a, (string)$eGroup449a], 'bulk_to' => 'No Show']);
check($code === 0 && $one449a("SELECT status FROM scheduled_sessions WHERE id = $e3449a") === 'No Show' && $one449a("SELECT status FROM scheduled_sessions WHERE id = $eGroup449a") === 'Scheduled'
    && str_contains($sess, '1 session recorded as No Show. 1 could not be (already recorded, or not on your caseload).') && $audits449a('session.no_show', 'No Show (website, several at once)') === 1,
    'schedule.php: recording several at once still does what it did, through the shared function');

/* ---------- homework_practice and homework_feedback ---------- */
$db->prepare("INSERT INTO homework (track_id, title, instructions, assigned_at, created_by) VALUES (?, 'V449A heading practice', 'Press H to move by heading.', CURDATE(), 1)")->execute([$tA449a]); $h1449a = (int)$db->lastInsertId();
$db->prepare("INSERT INTO homework (track_id, title, instructions, assigned_at, created_by) VALUES (?, 'V449A table practice', 'Press T to move by table.', CURDATE(), 1)")->execute([$tA449a]); $h2449a = (int)$db->lastInsertId();
$db->prepare("INSERT INTO homework (track_id, title, instructions, assigned_at, created_by) VALUES (?, 'V449A other homework', 'Synthetic steps.', CURDATE(), 1)")->execute([$tB449a]); $hB449a = (int)$db->lastInsertId();
$practice449a = function (int $homework, int $minutes, string $difficulty, string $notes, int $daysAgo) use ($db, $day449a): int {
    $db->prepare('INSERT INTO homework_practice (homework_id, minutes, difficulty, notes, request_key, created_at) VALUES (?,?,?,?,?,?)')->execute([$homework, $minutes, $difficulty, $notes, bin2hex(random_bytes(16)), $day449a(-$daysAgo)]);
    return (int)$db->lastInsertId();
};
$p1449a = $practice449a($h1449a, 20, 'Just right', 'Headings went well', 3); $p2449a = $practice449a($h2449a, 15, 'Hard', 'Tables confused me', 2); $p3449a = $practice449a($h1449a, 30, 'Easy', '', 1);
$pB449a = $practice449a($hB449a, 10, 'Hard', 'Other caseload practice', 1);
[$st, $d] = $get449a('homework_practice', ['client_id' => $cA449a]);
$u = $d['updates'][1] ?? [];
check($st === 200 && $ids449a($d['updates']) === [$p3449a, $p2449a, $p1449a] && $d['total'] === 3 && $d['limit'] === 100 && $d['more'] === false && $d['client_id'] === $cA449a && $d['client_name'] === $nameA449a
    && $d['homework_id'] === null && $u['homework_id'] === $h2449a && $u['homework_title'] === 'V449A table practice' && $u['minutes'] === 15 && $u['difficulty'] === 'Hard' && $u['notes'] === 'Tables confused me'
    && $u['line'] === '15 minutes — Hard' && $u['staff_feedback'] === null && $u['feedback_by'] === null
    && $d['note'] === 'Client reports do not mark homework complete.' && $d['empty_text'] === 'No practice updates for this client yet.' && $d['feedback_label'] === 'Feedback for the client' && $d['feedback_max'] === 2000,
    'homework_practice: a client\'s practice updates, newest first, each with its homework: ' . json_encode([$st, $u]));
[$st, $d] = $get449a('homework_practice', ['homework_id' => $h1449a, 'limit' => '1']);
[$st2, $d2] = $get449a('homework_practice', ['homework_id' => $h1449a, 'limit' => '1', 'offset' => '1']);
check($st === 200 && $ids449a($d['updates']) === [$p3449a] && $d['total'] === 2 && $d['more'] === true && $d['homework_id'] === $h1449a && $d['homework_title'] === 'V449A heading practice' && $d['client_id'] === $cA449a
    && $ids449a($d2['updates']) === [$p1449a] && $d2['more'] === false,
    'homework_practice: one assignment\'s updates, paged');
check($refused449a($get449a('homework_practice'), 422, 'Give a client or a homework assignment.')
    && $refused449a($get449a('homework_practice', ['homework_id' => '99999999']), 404, 'Homework not found.')
    && $refused449a($get449a('homework_practice', ['client_id' => '99999999']), 404, 'Client not found.')
    && $refused449a($get449a('homework_practice', ['client_id' => $cA449a, 'limit' => '101']), 422, 'Limit must be a whole number from 1 to 100.'),
    'homework_practice: no client or assignment, an unknown one, and a limit over 100 are refused');
[$st, $d] = $post449a('homework_feedback', ['practice_id' => $p2449a, 'feedback' => "  Tables take time.\nTry Control+Alt+arrows next.  "]);
check($st === 200 && $d['ok'] === true && $d['id'] === $p2449a && $d['message'] === 'Feedback saved. The client sees it in their portal.'
    && $d['update']['staff_feedback'] === "Tables take time.\nTry Control+Alt+arrows next." && $d['update']['feedback_by'] === 'Test Admin' && $d['update']['feedback_at'] !== null
    && $one449a("SELECT staff_feedback FROM homework_practice WHERE id = $p2449a") === "Tables take time.\nTry Control+Alt+arrows next." && (int)$one449a("SELECT feedback_by FROM homework_practice WHERE id = $p2449a") === 1
    && $audits449a('homework.feedback', 'practice update #' . $p2449a . ' (mobile)') === 1,
    'homework_feedback: the feedback is saved for the client, with its audit row: ' . json_encode($d));
[$st, $d] = $post449a('homework_feedback', ['practice_id' => $p1449a, 'feedback' => '   ']);
[$st2, $d2] = $post449a('homework_feedback', ['practice_id' => $p1449a, 'feedback' => str_repeat('a', 2001)]);
check($st === 422 && $d['error'] === 'Write the feedback first.' && ($d['errors']['feedback'] ?? '') === 'Write the feedback first.'
    && $st2 === 422 && $d2['error'] === 'Keep the feedback to 2,000 characters or fewer.' && isset($d2['errors']['feedback'])
    && $refused449a($post449a('homework_feedback', ['practice_id' => 99999999, 'feedback' => 'Synthetic']), 404, 'That practice update no longer exists.')
    && $refused449a($get449a('homework_feedback', ['practice_id' => $p1449a]), 405, 'Use POST for changes.')
    && $one449a("SELECT staff_feedback FROM homework_practice WHERE id = $p1449a") === null,
    'homework_feedback: empty or over-long feedback, an unknown update, and GET are refused, and nothing is saved');
$as449a($gScoped449a);
check($refused449a($get449a('homework_practice', ['client_id' => $cB449a]), 403, $notMine449a) && $refused449a($get449a('homework_practice', ['homework_id' => $hB449a]), 403, $notMine449a)
    && $refused449a($post449a('homework_feedback', ['practice_id' => $pB449a, 'feedback' => 'Synthetic']), 403, $notMine449a)
    && $one449a("SELECT staff_feedback FROM homework_practice WHERE id = $pB449a") === null,
    'homework_practice and homework_feedback: another caseload\'s client is refused');
$as449a($gNone449a);
check($refused449a($get449a('homework_practice', ['client_id' => $cA449a]), 403, $noAccess449a) && $refused449a($post449a('homework_feedback', ['practice_id' => $p1449a, 'feedback' => 'Synthetic']), 403, $noAccess449a),
    'homework_practice and homework_feedback need client access');
$as449a(null);
[$code, $html] = $page449a('workflows', ['view' => 'homework', 'client_id' => (string)$cA449a]);
check($code === 0 && str_contains($html, 'Tables confused me') && str_contains($html, 'Try Control+Alt+arrows next.'),
    'workflows.php still lists the practice updates and the feedback, from the shared function');

/* ---------- ai_homework_draft ---------- */
$db->prepare("INSERT INTO client_notes (client_id, track_id, note_type, subject, body, author_id) VALUES (?, ?, 'Case Note', 'V449A headings session', 'Practised moving by heading with H and Shift+H. Found tables hard.', 1)")->execute([$cA449a, $tA449a]); $nA449a = (int)$db->lastInsertId();
$db->prepare("INSERT INTO client_notes (client_id, track_id, note_type, subject, body, author_id) VALUES (?, ?, 'Case Note', 'V449A braille session', 'Read contracted braille labels.', 1)")->execute([$cA449a, $tA2449a]); $nA2449a = (int)$db->lastInsertId();
$db->prepare("INSERT INTO client_notes (client_id, track_id, note_type, subject, body, author_id) VALUES (?, ?, 'Case Note', 'V449A other caseload note', 'Synthetic narrative.', ?)")->execute([$cB449a, $tB449a, $other449a]); $nB449a = (int)$db->lastInsertId();
$homework449a = fn(): int => (int)$one449a('SELECT COUNT(*) FROM homework');
$hwBefore = $homework449a();
$queue449a(["Title: Practise moving by heading\nInstructions:\n1. Press H to go to the next heading.\n2. Press Shift+H to go back.\nMinutes: 15\nDue in days: 7"]);
[$st, $d] = $post449a('ai_homework_draft', ['track_id' => $tA449a, 'note_id' => $nA449a]);
check($st === 200 && $d['ok'] === true && $d['title'] === 'Practise moving by heading'
    && $d['instructions'] === "1. Press H to go to the next heading.\n2. Press Shift+H to go back.\n\nPractice time: about 15 minutes a day."
    && $d['minutes'] === 15 && $d['due_days'] === 7 && $d['due_date'] === date('Y-m-d', strtotime('+7 days')) && $d['usage_id'] > 0 && $d['track_id'] === $tA449a && $d['note_id'] === $nA449a
    && $d['message'] === 'Draft from the note "V449A headings session": review and change it before assigning. The AI suggests it is due in 7 days. Nothing is saved until you choose Assign.'
    && $homework449a() === $hwBefore && $sentCount449a() === 1
    && $audits449a('ai.homework_draft', 'track #' . $tA449a . ': homework draft from note #' . $nA449a . ' (mobile)') === 1,
    'ai_homework_draft: a draft from the note comes back for review, nothing is saved, and it is audited: ' . json_encode($d));
$queue449a([]);
$r1 = $post449a('ai_homework_draft', ['track_id' => $tA449a, 'note_id' => $nA2449a]);
$r2 = $post449a('ai_homework_draft', ['track_id' => $tA449a, 'note_id' => 99999999]);
check($refused449a($r1, 404, 'That note is not on this track or no longer exists, so no homework was drafted.') && $refused449a($r2, 404, 'That note is not on this track or no longer exists, so no homework was drafted.')
    && $refused449a($post449a('ai_homework_draft', ['track_id' => 99999999, 'note_id' => $nA449a]), 404, 'Track not found.')
    && $refused449a($get449a('ai_homework_draft', ['track_id' => $tA449a, 'note_id' => $nA449a]), 405, 'Use POST for changes.') && $sentCount449a() === 0,
    'ai_homework_draft: a note of another track, an unknown note or track, and GET are refused before the AI is asked');
$setting449a('ai_feat_homework_draft', '0');
check($refused449a($post449a('ai_homework_draft', ['track_id' => $tA449a, 'note_id' => $nA449a]), 400, 'Drafting homework from a note is turned off. An administrator can enable it under AI assistant settings.') && $sentCount449a() === 0,
    'ai_homework_draft: turned off under AI assistant settings is said');
$setting449a('ai_feat_homework_draft', null);
$as449a($gScoped449a);
check($refused449a($post449a('ai_homework_draft', ['track_id' => $tB449a, 'note_id' => $nB449a]), 403, $notMine449a), 'ai_homework_draft: another caseload\'s track is refused');
$as449a($gNone449a);
check($refused449a($post449a('ai_homework_draft', ['track_id' => $tA449a, 'note_id' => $nA449a]), 403, $noAccess449a) && $sentCount449a() === 0 && $homework449a() === $hwBefore, 'ai_homework_draft needs client access');
$as449a(null);

/* ---------- doc_review_ack ---------- */
$db->prepare("INSERT INTO client_notes (client_id, track_id, note_type, subject, body, author_id) VALUES (?, ?, 'Case Note', 'V449A flagged note', 'Met with [insert name] about the keyboard.', 1)")->execute([$cA449a, $tA449a]); $nFlag449a = (int)$db->lastInsertId();
$db->prepare("INSERT INTO client_notes (client_id, track_id, note_type, subject, body, author_id) VALUES (?, ?, 'Case Note', 'V449A other flagged note', 'TODO finish this.', ?)")->execute([$cB449a, $tB449a, $other449a]); $nFlagB449a = (int)$db->lastInsertId();
$flagged449a = function (int $noteId) use ($get449a): ?array {
    [, $d] = $get449a('doc_review');
    return array_values(array_filter($d['items'], fn($i) => $i['note_id'] === $noteId))[0] ?? null;
};
$item = $flagged449a($nFlag449a); $itemB = $flagged449a($nFlagB449a);
check($item !== null && $itemB !== null && strlen((string)$item['fingerprint']) === 64 && in_array('Unresolved placeholder', $item['flags'], true), 'doc_review lists the flagged notes with the fingerprint a review must quote');
[$st, $d] = $post449a('doc_review_ack', ['note_id' => $nFlag449a, 'fingerprint' => $item['fingerprint'], 'rationale' => '  ']);
[$st2, $d2] = $post449a('doc_review_ack', ['note_id' => $nFlag449a, 'fingerprint' => $item['fingerprint'], 'rationale' => str_repeat('a', 1001)]);
[$st3, $d3] = $post449a('doc_review_ack', ['note_id' => $nFlag449a, 'fingerprint' => str_repeat('0', 64), 'rationale' => 'The name is in the referral.']);
check($st === 422 && $d['error'] === 'Explain why the note is acceptable (up to 1000 characters).' && isset($d['errors']['rationale']) && $st2 === 422 && isset($d2['errors']['rationale'])
    && $st3 === 409 && ($d3['stale'] ?? null) === true && $d3['error'] === 'This note was edited after the page was opened, so the review was not recorded. Read the note text again, then record the review.'
    && $refused449a($post449a('doc_review_ack', ['note_id' => 99999999, 'fingerprint' => $item['fingerprint'], 'rationale' => 'Synthetic reason']), 404, 'Note not found.')
    && $refused449a($get449a('doc_review_ack', ['note_id' => $nFlag449a]), 405, 'Use POST for changes.')
    && (int)$one449a("SELECT COUNT(*) FROM documentation_reviews WHERE note_id = $nFlag449a") === 0,
    'doc_review_ack: no reason, a reason over 1000 characters, a note edited since (stale), an unknown note and GET are refused, and no review is recorded');
[$st, $d] = $post449a('doc_review_ack', ['note_id' => $nFlag449a, 'fingerprint' => $item['fingerprint'], 'rationale' => 'The name is in the referral, so the placeholder is harmless.'], $mac449a);
check($st === 200 && $d['ok'] === true && $d['note_id'] === $nFlag449a && $d['message'] === 'Review recorded for ' . $nameA449a . ' — V449A flagged note. Editing the note will reopen any remaining flags.'
    && $one449a("SELECT rationale FROM documentation_reviews WHERE note_id = $nFlag449a") === 'The name is in the referral, so the placeholder is harmless.'
    && (int)$one449a("SELECT reviewer_id FROM documentation_reviews WHERE note_id = $nFlag449a") === 1
    && $audits449a('documentation.review', 'note #' . $nFlag449a . ' (Mac app)') === 1 && $flagged449a($nFlag449a) === null,
    'doc_review_ack: the review is recorded with its reason and audit row, and the note leaves the list: ' . json_encode($d));
$as449a($gScoped449a);
check($refused449a($post449a('doc_review_ack', ['note_id' => $nFlagB449a, 'fingerprint' => $itemB['fingerprint'], 'rationale' => 'Synthetic reason']), 404, 'Client not found on your caseload.')
    && (int)$one449a("SELECT COUNT(*) FROM documentation_reviews WHERE note_id = $nFlagB449a") === 0, 'doc_review_ack: another caseload\'s note is refused as the page refuses it');
$as449a($gNone449a);
check($refused449a($post449a('doc_review_ack', ['note_id' => $nFlagB449a, 'fingerprint' => $itemB['fingerprint'], 'rationale' => 'Synthetic reason']), 403, $noAccess449a), 'doc_review_ack needs client access');
$as449a(null);

/* ---------- add_referral ---------- */
$refs449a = fn(): int => (int)$one449a('SELECT COUNT(*) FROM referrals');
$refBefore = $refs449a(); $refKey = $uuid449a();
[$st, $d] = $post449a('add_referral', ['name' => '  Ignatius Thorncastle ', 'reason' => 'Needs screen reader training', 'idem_key' => $refKey]);
$refId = (int)($d['id'] ?? 0);
$ref = $db->query('SELECT * FROM referrals WHERE id = ' . $refId)->fetch() ?: [];
check($st === 200 && $d['ok'] === true && $refId > 0 && $d['task_created'] === true && $d['message'] === 'Referral created for Ignatius Thorncastle.' && $refs449a() === $refBefore + 1
    && ($ref['client_name'] ?? '') === 'Ignatius Thorncastle' && $ref['reason'] === 'Needs screen reader training' && $ref['status'] === 'New' && $ref['subject'] === 'Staff referral: Ignatius Thorncastle'
    && $ref['counselor_agency'] === 'Staff (app)' && $ref['counselor_name'] === 'Test Admin' && $ref['referral_source'] === 'other'
    && (int)$one449a("SELECT COUNT(*) FROM tasks WHERE auto_key = 'ref-contact-$refId'") === 1
    && (int)$one449a("SELECT COUNT(*) FROM audit_log WHERE id > $auditFrom449a AND action = 'referral.add' AND entity_id = $refId AND detail = '(mobile)'") === 1,
    'add_referral: a staff referral with a name and a reason, its contact task and its audit row: ' . json_encode($d));
[$st, $d] = $post449a('add_referral', ['name' => '  Ignatius Thorncastle ', 'reason' => 'Needs screen reader training', 'idem_key' => $refKey]);
check($st === 200 && $d['ok'] === true && ($d['repeat'] ?? null) === true && (int)$d['id'] === $refId && $refs449a() === $refBefore + 1, 'add_referral: sent twice with one key, it is saved once and the first reply comes back');
[$st, $d] = $post449a('add_referral', ['name' => 'Wilhelmina Oakenshaw'], $mac449a);
$ref2 = (int)($d['id'] ?? 0);
check($st === 200 && $one449a("SELECT reason FROM referrals WHERE id = $ref2") === 'Staff referral' && $audits449a('referral.add', '(Mac app)') === 1, 'add_referral: the reason may be left out, and the Mac app is named in the audit row');
[$st, $d] = $post449a('add_referral', ['name' => '   ', 'reason' => 'Synthetic']);
[$st2, $d2] = $post449a('add_referral', ['name' => str_repeat('n', 121)]);
[$st3, $d3] = $post449a('add_referral', ['name' => 'Synthetic Person', 'reason' => str_repeat('r', 256)]);
check($st === 422 && $d['error'] === 'Who is the referral for?' && isset($d['errors']['name']) && $st2 === 422 && $d2['error'] === 'Name is too long (maximum 120 characters).' && isset($d2['errors']['name'])
    && $st3 === 422 && $d3['error'] === 'Reason is too long (maximum 255 characters).' && isset($d3['errors']['reason'])
    && $refused449a($get449a('add_referral', ['name' => 'Synthetic Person']), 405, 'Use POST for changes.') && $refs449a() === $refBefore + 2,
    'add_referral: no name, a name or reason that is too long, and GET are refused, and nothing is saved');
$as449a($gNone449a);
check($refused449a($post449a('add_referral', ['name' => 'Synthetic Person']), 403, $noAccess449a) && $refs449a() === $refBefore + 2, 'add_referral needs the referral permission');
$as449a(null);

/* ---------- invoice_preview and generate_invoice ---------- */
$log449a = function (int $track, int $days, float $hours, array $more = []) use ($db, $day449a): int {
    $db->prepare('INSERT INTO work_logs (track_id, work_date, hours, description, created_by, signature_path, signed_name) VALUES (?,?,?,?,1,?,?)')
        ->execute([$track, substr($day449a($days), 0, 10), $hours, $more['description'] ?? 'V449A training session', $more['signature_path'] ?? null, $more['signed_name'] ?? null]);
    return (int)$db->lastInsertId();
};
$log449a($tA449a, 0, 2.0); $log449a($tA449a, 1, 1.0);
$log449a($tB449a, 0, 1.0);
$invoices449a = fn(int $track): int => (int)$one449a("SELECT COUNT(*) FROM invoices WHERE track_id = $track");
[$st, $d] = $get449a('invoice_preview', ['track_id' => $tA449a]);
check($st === 200 && $d['ok'] === true && $d['billable'] === true && $d['can_generate'] === true && $d['no_charge'] === false && (float)$d['billable_total'] === 100.0 && (float)$d['unbilled_total'] === 150.0
    && (float)$d['billable_hours'] === 2.0 && $d['track_title'] === 'V449A screen reader track' && $d['client_name'] === $nameA449a && $d['client_id'] === $cA449a
    && str_starts_with($d['button'], 'Generate invoice for $100.00 unbilled (') && str_contains($d['summary'], 'Not yet on an invoice: $150.00.') && str_contains($d['summary'], '$50.00 of that is dated after today and is invoiced once its date has come.')
    && $d['confirm'] === 'Create an invoice from all unbilled entries and expenses dated today or earlier on the track V449A screen reader track for ' . $nameA449a . '?',
    'invoice_preview: what Generate invoice would bill, with the page\'s sentence, button and question: ' . json_encode($d));
check($refused449a($get449a('invoice_preview', ['track_id' => '99999999']), 404, 'Track not found.') && $refused449a($get449a('invoice_preview'), 404, 'Track not found.'), 'invoice_preview: an unknown track is refused');
$as449a($gClients449a);
[$st, $d] = $get449a('invoice_preview', ['track_id' => $tA449a]);
check($st === 200 && $d['billable'] === true && $d['can_generate'] === false
    && $refused449a($post449a('generate_invoice', ['track_id' => $tA449a]), 403, $noAccess449a) && $invoices449a($tA449a) === 0,
    'invoice_preview: without the billing permission the invoice is not offered, and generate_invoice is refused');
$as449a($gBilling449a);
check($refused449a($post449a('generate_invoice', ['track_id' => $tA449a]), 403, $noAccess449a) && $refused449a($get449a('invoice_preview', ['track_id' => $tA449a]), 403, $noAccess449a) && $invoices449a($tA449a) === 0,
    'generate_invoice needs client access too, as the track page it is on');
$as449a($gScoped449a);
check($refused449a($post449a('generate_invoice', ['track_id' => $tB449a]), 403, $notMine449a) && $refused449a($get449a('invoice_preview', ['track_id' => $tB449a]), 403, $notMine449a) && $invoices449a($tB449a) === 0,
    'invoice_preview and generate_invoice: another caseload\'s track is refused');
$invKey = $uuid449a();
[$st, $d] = $post449a('generate_invoice', ['track_id' => $tA449a, 'idem_key' => $invKey]);
$invId = (int)($d['id'] ?? 0);
$inv = $db->query('SELECT * FROM invoices WHERE id = ' . $invId)->fetch() ?: [];
check($st === 200 && $d['ok'] === true && $invId > 0 && ($inv['status'] ?? '') === 'Draft' && (int)$inv['track_id'] === $tA449a && (float)$inv['total_amount'] === 100.0 && (float)$d['total_amount'] === 100.0
    && $d['invoice_number'] === $inv['invoice_number'] && $d['invoice_number'] !== ''
    && $d['message'] === 'Draft invoice ' . $inv['invoice_number'] . ' for ' . $nameA449a . ', $100.00, created. Review it, then mark it submitted when it goes to the funder.'
    && (int)$one449a("SELECT COUNT(*) FROM work_logs WHERE track_id = $tA449a AND is_billed = 1") === 1 && (int)$one449a("SELECT COUNT(*) FROM work_logs WHERE track_id = $tA449a AND is_billed = 0") === 1
    && (int)$one449a("SELECT COUNT(*) FROM audit_log WHERE id > $auditFrom449a AND action = 'invoice.create' AND entity_id = $invId AND detail = 'from track #$tA449a (mobile)'") === 1,
    'generate_invoice: a Draft invoice from the work dated today or earlier, named in the reply, with its audit row: ' . json_encode($d));
[$st, $d] = $post449a('generate_invoice', ['track_id' => $tA449a, 'idem_key' => $invKey]);
check($st === 200 && ($d['repeat'] ?? null) === true && (int)$d['id'] === $invId && ($d['invoice_number'] ?? '') === $inv['invoice_number'] && $invoices449a($tA449a) === 1, 'generate_invoice: sent twice with one key, one invoice is made');
check($refused449a($post449a('generate_invoice', ['track_id' => $tA449a, 'idem_key' => $uuid449a()]), 422, 'No unbilled entries dated today or earlier to invoice.')
    && $refused449a($post449a('generate_invoice', ['track_id' => 99999999]), 404, 'Track not found.')
    && $refused449a($get449a('generate_invoice', ['track_id' => $tA449a]), 405, 'Use POST for changes.') && $invoices449a($tA449a) === 1,
    'generate_invoice: nothing left to bill, an unknown track and GET are refused');
[$st, $d] = $get449a('invoice_preview', ['track_id' => $tA449a]);
check($st === 200 && $d['billable'] === false && $d['can_generate'] === false && (float)$d['billable_total'] === 0.0 && (float)$d['unbilled_total'] === 50.0 && (float)$d['invoiced_amount'] === 100.0,
    'invoice_preview: after the invoice, only the work dated after today is left and nothing is offered');
$as449a(null);
$log449a($tA2449a, 0, 1.5);
[$code, , $sess] = $page449a('track', ['id' => (string)$tA2449a], ['mark_billed' => '1']);
check($code === 0 && $invoices449a($tA2449a) === 1 && str_contains($sess, 'created. Review it below, then mark it submitted when it goes to the funder.')
    && $audits449a('invoice.create', 'from track #' . $tA2449a) === 1,
    'track.php: Generate invoice still makes the draft and says so, through the shared function');

/* ---------- portal_requests rows, portal_request_publish and portal_requests_close ---------- */
$preq449a = function (int $client, string $type, string $status = 'New') use ($db): int {
    $db->prepare('INSERT INTO portal_requests (client_id, type, details, status) VALUES (?,?,?,?)')->execute([$client, $type, 'V449A synthetic request', $status]);
    return (int)$db->lastInsertId();
};
$rRec449a = $preq449a($cA449a, 'records'); $rAppt449a = $preq449a($cA449a, 'appointment'); $rOther449a = $preq449a($cA449a, 'other', 'In Progress'); $rDone449a = $preq449a($cA449a, 'device', 'Done');
$rB449a = $preq449a($cB449a, 'other'); $rBRec449a = $preq449a($cB449a, 'records'); $rRecDone449a = $preq449a($cA449a, 'records', 'Done');
$preqStatus449a = fn(int $id): string => (string)$one449a("SELECT status FROM portal_requests WHERE id = $id");
[$st, $d] = $get449a('portal_requests', ['all' => '1']);
$byId = array_column($d['requests'], null, 'id');
check($st === 200 && $byId[$rRec449a]['can_publish'] === true && $byId[$rRec449a]['can_bulk_close'] === false && $byId[$rAppt449a]['can_publish'] === false && $byId[$rAppt449a]['can_bulk_close'] === true
    && $byId[$rOther449a]['can_bulk_close'] === true && $byId[$rDone449a]['can_bulk_close'] === false && $byId[$rRecDone449a]['can_publish'] === false,
    'portal_requests: each request says whether a copy of the record can be published for it and whether it can be closed with others');
$docs449a = fn(int $client): int => (int)$one449a("SELECT COUNT(*) FROM client_documents WHERE client_id = $client AND category = 'Resource'");
$docsBefore = $docs449a($cA449a);
[$st, $d] = $post449a('portal_request_publish', ['id' => $rRec449a]);
$docId = (int)($d['document_id'] ?? 0);
check($st === 200 && $d['ok'] === true && $d['id'] === $rRec449a && $docId > 0 && $docs449a($cA449a) === $docsBefore + 1
    && $d['message'] === 'A copy of ' . $nameA449a . '\'s records is now under Resources in their portal. Set the request to Done with how it was delivered.'
    && str_starts_with((string)$one449a("SELECT title FROM client_documents WHERE id = $docId"), 'Copy of your records (') && $preqStatus449a($rRec449a) === 'New'
    && $audits449a('client.export', 'copy of records published to the portal (doc #' . $docId . ') (mobile)') === 1,
    'portal_request_publish: a copy of the record is put in the client\'s portal, the request stays open, and it is audited: ' . json_encode($d));
check($refused449a($post449a('portal_request_publish', ['id' => $rAppt449a]), 404, 'That records request was not found on your caseload.')
    && $refused449a($post449a('portal_request_publish', ['id' => 99999999]), 404, 'That records request was not found on your caseload.')
    && $refused449a($get449a('portal_request_publish', ['id' => $rRec449a]), 405, 'Use POST for changes.') && $docs449a($cA449a) === $docsBefore + 1,
    'portal_request_publish: a request that is not for a copy of records, an unknown one and GET are refused');
$as449a($gScoped449a);
check($refused449a($post449a('portal_request_publish', ['id' => $rBRec449a]), 404, 'That records request was not found on your caseload.') && $docs449a($cB449a) === 0, 'portal_request_publish: another caseload\'s request is refused');
[$st, $d] = $post449a('portal_requests_close', ['request_ids' => [$rAppt449a, $rOther449a, $rRec449a, $rDone449a, $rB449a], 'to' => 'Done']);
check($st === 200 && $d['ok'] === true && $d['closed'] === 2 && $d['skipped'] === 3 && $d['to'] === 'Done' && $d['message'] === '2 requests set to Done.'
    && $preqStatus449a($rAppt449a) === 'Done' && $preqStatus449a($rOther449a) === 'Done' && $preqStatus449a($rRec449a) === 'New' && $preqStatus449a($rB449a) === 'New'
    && (int)$one449a("SELECT handled_by FROM portal_requests WHERE id = $rAppt449a") === 1
    && $audits449a('portal_request.status', 'request #' . $rAppt449a . ': New → Done (several at once) (mobile)') === 1
    && $audits449a('portal_request.status', 'request #' . $rOther449a . ': In Progress → Done (several at once) (mobile)') === 1,
    'portal_requests_close: the open requests on the caseload are closed, never a records request or another caseload\'s, each with its audit row: ' . json_encode($d));
[$st, $d] = $post449a('portal_requests_close', ['request_ids' => [$rAppt449a, $rRec449a], 'to' => 'Declined']);
[$st2, $d2] = $post449a('portal_requests_close', ['request_ids' => [$rB449a], 'to' => 'Sometime']);
[$st3, $d3] = $post449a('portal_requests_close', ['request_ids' => [], 'to' => 'Done']);
check($st === 409 && $d['error'] === 'Nothing was changed: the chosen requests are no longer open.' && $d['closed'] === 0 && $preqStatus449a($rAppt449a) === 'Done'
    && $st2 === 422 && $d2['error'] === 'Set them to: choose Done or Declined.' && isset($d2['errors']['to'])
    && $st3 === 422 && $d3['error'] === 'Tick at least one open request.' && isset($d3['errors']['request_ids'])
    && $refused449a($get449a('portal_requests_close', ['to' => 'Done']), 405, 'Use POST for changes.')
    && $refused449a($post449a('portal_requests_close', ['request_ids' => array_merge([$rB449a], range(90000001, 90000200)), 'to' => 'Done']), 422, 'Tick 200 requests or fewer at a time.')
    && $preqStatus449a($rB449a) === 'New',
    'portal_requests_close: nothing still open, an outcome other than Done or Declined, no requests, more than 200 requests, and GET are refused');
$as449a($gNone449a);
check($refused449a($post449a('portal_request_publish', ['id' => $rRec449a]), 403, $noAccess449a) && $refused449a($post449a('portal_requests_close', ['request_ids' => [$rB449a], 'to' => 'Done']), 403, $noAccess449a)
    && $preqStatus449a($rB449a) === 'New', 'portal_request_publish and portal_requests_close need client access');
$as449a(null);
$rPage1449a = $preq449a($cA449a, 'other'); $rPage2449a = $preq449a($cB449a, 'cancel');
[$code, , $sess] = $page449a('portal_requests', [], ['bulk_close' => '1', 'bulk_ids' => [(string)$rPage1449a, (string)$rPage2449a, (string)$rBRec449a], 'bulk_to' => 'Declined']);
check($code === 0 && $preqStatus449a($rPage1449a) === 'Declined' && $preqStatus449a($rPage2449a) === 'Declined' && $preqStatus449a($rBRec449a) === 'New' && str_contains($sess, '2 requests set to Declined.')
    && $audits449a('portal_request.status', 'request #' . $rPage1449a . ': New → Declined (several at once)') === 1,
    'portal_requests.php: closing several at once still does what it did, through the shared function');
[$code, , $sess] = $page449a('portal_requests', [], ['publish_copy' => '1', 'id' => (string)$rBRec449a]);
check($code === 0 && $docs449a($cB449a) === 1 && str_contains($sess, 'records is now under Resources in their portal.'), 'portal_requests.php: publishing a copy still does what it did, through the shared function');

/* ---------- note_versions ---------- */
$db->prepare("INSERT INTO client_notes (client_id, track_id, note_type, subject, body, author_id, created_at) VALUES (?, ?, 'Case Note', 'V449A edited note', 'Third wording.', 1, ?)")->execute([$cA449a, $tA2449a, $day449a(-9)]); $nV449a = (int)$db->lastInsertId();
$rev449a = $db->prepare("INSERT INTO client_note_revisions (note_id, client_id, track_id, note_type, note_format, subject, body, version_written_at, version_written_by, replaced_at, replaced_by) VALUES (?,?,?, 'Case Note', 'free', ?, ?, ?, 1, ?, ?)");
$rev449a->execute([$nV449a, $cA449a, $tA2449a, 'V449A first subject', 'First wording.', $day449a(-9), $day449a(-8), $other449a]);
$rev449a->execute([$nV449a, $cA449a, $tA2449a, 'V449A edited note', 'Second wording.', $day449a(-8), $day449a(-7), 1]);
[$st, $d] = $get449a('note_versions', ['note_id' => $nV449a]);
$v = $d['versions'] ?? [];
check($st === 200 && $d['ok'] === true && $d['note_id'] === $nV449a && $d['client_id'] === $cA449a && $d['subject'] === 'V449A edited note' && $d['total'] === 2 && $d['heading'] === 'Earlier versions (2)'
    && count($v) === 2 && $v[0]['body'] === 'Second wording.' && $v[1]['body'] === 'First wording.' && $v[1]['subject'] === 'V449A first subject' && $v[1]['note_type'] === 'Case Note' && $v[1]['note_format'] === 'free'
    && $v[1]['written_by'] === 'Test Admin' && $v[1]['replaced_by'] === 'V449A Other Staff' && $v[1]['written_at'] === $day449a(-9) && $v[1]['replaced_at'] === $day449a(-8)
    && str_starts_with($v[1]['line'], 'Written ') && str_contains($v[1]['line'], ' by Test Admin · replaced ') && str_ends_with($v[1]['line'], ' by V449A Other Staff · Case Note'),
    'note_versions: an edited note\'s earlier versions, newest first, each with who wrote and replaced it: ' . json_encode($v[1] ?? null));
[$st, $d] = $get449a('note_versions', ['note_id' => $nA449a]);
[$st2, $d2] = $get449a('track_notes', ['track_id' => $tA2449a]);
$counted = array_column($d2['notes'] ?? [], 'versions', 'id');
check($st === 200 && $d['versions'] === [] && $d['total'] === 0 && $st2 === 200 && ($counted[$nV449a] ?? null) === 2 && ($counted[$nA2449a] ?? null) === 0,
    'note_versions: a note never edited has none, and the notes list of a track carries each note\'s count');
check($refused449a($get449a('note_versions', ['note_id' => '99999999']), 404, 'Note not found.') && $refused449a($get449a('note_versions'), 404, 'Note not found.'), 'note_versions: an unknown note is refused');
$as449a($gScoped449a);
check($refused449a($get449a('note_versions', ['note_id' => $nB449a]), 403, $notMine449a) && $get449a('note_versions', ['note_id' => $nV449a])[0] === 200, 'note_versions: another caseload\'s note is refused');
$as449a($gNone449a);
check($refused449a($get449a('note_versions', ['note_id' => $nV449a]), 403, $noAccess449a), 'note_versions needs client access');

/* ---------- ai_quality and ai_quality_rate (a sign-in is enough, as the page) ---------- */
$usage449a = function (int $user, string $feature, ?int $succeeded) use ($db): int {
    $db->prepare("INSERT INTO ai_usage (user_id, feature, provider, model, chars_in, chars_out, succeeded, truncated) VALUES (?, ?, 'openai', 'synthetic-model', 1200, 340, ?, 0)")->execute([$user, $feature, $succeeded]);
    return (int)$db->lastInsertId();
};
$uMine449a = $usage449a(1, 'v449a_mine', 1); $uTheirs449a = $usage449a($other449a, 'v449a_theirs', 0);
[$st, $d] = $get449a('ai_quality');
$mine = array_values(array_filter($d['requests'] ?? [], fn($u) => $u['id'] === $uMine449a))[0] ?? [];
check($st === 200 && $d['ok'] === true && $d['is_admin'] === false && !array_key_exists('summary', $d) && !array_key_exists('staff_feedback', $d)
    && !array_filter($d['requests'], fn($u) => $u['id'] === $uTheirs449a) && $mine !== [] && $mine['feature'] === 'v449a_mine' && $mine['outcome'] === 'Succeeded' && $mine['cut_off'] === false
    && $mine['detail'] === 'openai / synthetic-model; 1200 input characters, 340 output characters.' && str_starts_with($mine['title'], '#' . $uMine449a . ' v449a_mine — ') && str_ends_with($mine['title'], ' — Succeeded')
    && $mine['rating'] === null && $mine['comment'] === '' && $d['ratings'] === ['Helpful', 'Incorrect', 'Missing information', 'Accessibility issue']
    && str_starts_with($d['intro'], 'Newest 100 AI requests made by you.') && $d['comment_label'] === 'Feedback (no client information)' && $d['comment_max'] === 1000 && $d['button'] === 'Save feedback',
    'ai_quality: staff with no other permission get their own AI requests, never a colleague\'s: ' . json_encode($mine));
$auditsBefore = (int)$one449a('SELECT COUNT(*) FROM audit_log');
[$st, $d] = $post449a('ai_quality_rate', ['usage_id' => $uMine449a, 'rating' => 'Missing information', 'comment' => "  It left out the practice time.  "]);
[, $d2] = $get449a('ai_quality');
$mine = array_values(array_filter($d2['requests'], fn($u) => $u['id'] === $uMine449a))[0] ?? [];
check($st === 200 && $d['ok'] === true && $d['usage_id'] === $uMine449a && $d['rating'] === 'Missing information' && $d['message'] === 'Feedback saved for AI request #' . $uMine449a . '.'
    && $mine['rating'] === 'Missing information' && $mine['comment'] === 'It left out the practice time.'
    && (int)$one449a("SELECT COUNT(*) FROM ai_feedback WHERE usage_id = $uMine449a AND user_id = 1") === 1 && (int)$one449a('SELECT COUNT(*) FROM audit_log') === $auditsBefore,
    'ai_quality_rate: the rating and the comment are saved and shown again (no audit row, as the page): ' . json_encode($d));
[$st, $d] = $post449a('ai_quality_rate', ['usage_id' => $uMine449a, 'rating' => 'Helpful']);
check($st === 200 && (int)$one449a("SELECT COUNT(*) FROM ai_feedback WHERE usage_id = $uMine449a AND user_id = 1") === 1 && $one449a("SELECT rating FROM ai_feedback WHERE usage_id = $uMine449a AND user_id = 1") === 'Helpful',
    'ai_quality_rate: rating the same request again replaces the earlier rating');
[$st, $d] = $post449a('ai_quality_rate', ['usage_id' => $uMine449a, 'rating' => 'Great']);
[$st2, $d2] = $post449a('ai_quality_rate', ['usage_id' => $uMine449a, 'rating' => 'Helpful', 'comment' => str_repeat('c', 1001)]);
check($st === 422 && $d['error'] === 'Rating: choose Helpful, Incorrect, Missing information or Accessibility issue.' && isset($d['errors']['rating'])
    && $st2 === 422 && $d2['error'] === 'Feedback: use up to 1,000 characters (this has 1,001).' && isset($d2['errors']['comment'])
    && $refused449a($post449a('ai_quality_rate', ['usage_id' => $uTheirs449a, 'rating' => 'Helpful']), 404, 'AI request not found.')
    && $refused449a($post449a('ai_quality_rate', ['usage_id' => 99999999, 'rating' => 'Helpful']), 404, 'AI request not found.')
    && $refused449a($get449a('ai_quality_rate', ['usage_id' => $uMine449a, 'rating' => 'Helpful']), 405, 'Use POST for changes.')
    && (int)$one449a("SELECT COUNT(*) FROM ai_feedback WHERE usage_id = $uTheirs449a") === 0,
    'ai_quality_rate: a rating not on the list, a comment over 1,000 characters, a colleague\'s or unknown request, and GET are refused');
$as449a(null);
[$st, $d] = $get449a('ai_quality');
check($st === 200 && $d['is_admin'] === true && count(array_filter($d['requests'], fn($u) => in_array($u['id'], [$uMine449a, $uTheirs449a], true))) === 2
    && str_starts_with($d['intro'], 'Newest 100 AI requests across the organization.')
    && count(array_filter($d['summary'], fn($s) => str_starts_with($s, 'v449a_theirs: 1 calls, 1 failures, 0 cut off, 0 with no recorded outcome; mean provider time: not recorded'))) === 1
    && count(array_filter($d['staff_feedback'], fn($s) => $s === 'v449a_mine #' . $uMine449a . ' — Helpful: ')) === 1,
    'ai_quality: an administrator gets everyone\'s requests, each feature\'s last 30 days and the staff ratings: ' . json_encode([$d['summary'] ?? null, $d['staff_feedback'] ?? null]));
[$code, $html] = $page449a('workflows', ['view' => 'quality']);
check($code === 0 && str_contains($html, '#' . $uMine449a . ' v449a_mine') && str_contains($html, '#' . $uTheirs449a . ' v449a_theirs'), 'workflows.php still lists the AI requests, from the shared function');

/* ---------- work_log_signature, and work_logs' paging and signature fields ---------- */
file_put_contents($tmp . '/sig449a.png', 'V449A-SIGNATURE-BYTES');
$wSigned449a = $log449a($tA2449a, -3, 1.0, ['signature_path' => 'sig449a.png', 'signed_name' => 'Philippa T.']);
$wTyped449a = $log449a($tA2449a, -4, 1.0, ['signed_name' => 'Philippa Typed']);
$wLost449a = $log449a($tA2449a, -5, 1.0, ['signature_path' => 'sig449a-missing.png']);
$wOther449a = $log449a($tB449a, -3, 1.0, ['signature_path' => 'sig449a.png']);
[$st, $d] = $get449a('work_log_signature', ['id' => $wSigned449a]);
check($st === 200 && $d['ok'] === true && $d['id'] === $wSigned449a && $d['track_id'] === $tA2449a && $d['signed_name'] === 'Philippa T.' && base64_decode($d['data']) === 'V449A-SIGNATURE-BYTES'
    && $d['mime'] === 'image/png' && $d['name'] === 'signature-' . $wSigned449a . '.png' && $d['text'] === 'Signed by Philippa T. (work log #' . $wSigned449a . ').'
    && $d['alt'] === 'Handwritten signature of Philippa T., as drawn on the work log'
    && $audits449a('signature.view', 'work log #' . $wSigned449a . ' (mobile)') === 1,
    'work_log_signature: the drawn signature of a work entry, with who signed, and its audit row');
check($refused449a($get449a('work_log_signature', ['id' => $wTyped449a]), 404, 'Signature not found. The work log may have been deleted or never signed.')
    && $refused449a($get449a('work_log_signature', ['id' => '99999999']), 404, 'Signature not found. The work log may have been deleted or never signed.')
    && $refused449a($get449a('work_log_signature', ['id' => $wLost449a]), 404, 'The signature file is missing on the server. Ask an administrator to check the uploads folder.'),
    'work_log_signature: an entry with no drawn signature, an unknown entry and a missing file are refused');
[$st, $d] = $get449a('work_logs', ['track_id' => $tA2449a]);
$logs = array_column($d['logs'] ?? [], null, 'id');
check($st === 200 && $d['total'] === 4 && $d['limit'] === 200 && $d['offset'] === 0 && $d['more'] === false && count($d['logs']) === 4
    && $logs[$wSigned449a]['has_signature'] === true && $logs[$wSigned449a]['signed_name'] === 'Philippa T.' && $logs[$wTyped449a]['has_signature'] === false && $logs[$wTyped449a]['signed_name'] === 'Philippa Typed'
    && array_key_exists('signed_name', $d['logs'][0]) && $d['logs'][0]['has_signature'] === false && $d['logs'][0]['signed_name'] === null,
    'work_logs: each entry says whether a signature was drawn and the name signed, and the reply says total, limit, offset and more');
[$st, $d] = $get449a('work_logs', ['track_id' => $tA2449a, 'limit' => '2', 'offset' => '1']);
[$st2, $d2] = $get449a('work_logs', ['track_id' => $tA2449a, 'limit' => '2', 'offset' => '3']);
check($st === 200 && $ids449a($d['logs']) === [$wSigned449a, $wTyped449a] && $d['total'] === 4 && $d['limit'] === 2 && $d['offset'] === 1 && $d['more'] === true
    && $ids449a($d2['logs']) === [$wLost449a] && $d2['more'] === false
    && $refused449a($get449a('work_logs', ['track_id' => $tA2449a, 'limit' => '0']), 422, 'Limit must be a whole number from 1 to 200.')
    && $refused449a($get449a('work_logs', ['track_id' => $tA2449a, 'limit' => 'ten']), 422, 'Limit must be a whole number from 1 to 200.')
    && $refused449a($get449a('work_logs', ['track_id' => $tA2449a, 'limit' => '201']), 422, 'Limit must be a whole number from 1 to 200.')
    && $refused449a($get449a('work_logs', ['track_id' => $tA2449a, 'offset' => 'two']), 422, 'Offset must be a whole number, 0 or more.'),
    'work_logs: offset and limit reach the older entries, and a value that is not such a number is refused');
$as449a($gScoped449a);
check($refused449a($get449a('work_log_signature', ['id' => $wOther449a]), 403, $notMine449a) && $audits449a('signature.view', 'work log #' . $wOther449a . '%') === 0, 'work_log_signature: another caseload\'s entry is refused and not audited as viewed');
$as449a($gNone449a);
check($refused449a($get449a('work_log_signature', ['id' => $wSigned449a]), 403, $noAccess449a), 'work_log_signature needs client access');
$as449a(null);

/* ---------- paging on the other lists that were cut ---------- */
$db->prepare("INSERT INTO smart_goals (track_id, specific_goal, measurable_metric, status, progress_pct) VALUES (?, 'V449A read by headings', 'Synthetic measure', 'In Progress', 30)")->execute([$tA2449a]); $goal449a = (int)$db->lastInsertId();
foreach ([10, 20, 30] as $i => $pct) $db->prepare("INSERT INTO goal_progress (goal_id, progress_pct, status, note, recorded_by, created_at) VALUES (?, ?, 'In Progress', ?, 1, ?)")->execute([$goal449a, $pct, 'V449A progress ' . $pct, $day449a(-10 + $i)]);
[$st, $d] = $get449a('goal_progress', ['goal' => $goal449a, 'limit' => '1', 'offset' => '1']);
[$st2, $d2] = $get449a('goal_progress', ['goal' => $goal449a]);
check($st === 200 && count($d['history']) === 1 && (int)$d['history'][0]['progress_pct'] === 20 && $d['total'] === 3 && $d['limit'] === 1 && $d['offset'] === 1 && $d['more'] === true
    && $st2 === 200 && count($d2['history']) === 3 && $d2['limit'] === 100 && $d2['more'] === false
    && $refused449a($get449a('goal_progress', ['goal' => $goal449a, 'limit' => '201']), 422, 'Limit must be a whole number from 1 to 200.'),
    'goal_progress: offset and limit reach a goal\'s older entries');
$db->exec("INSERT INTO equipment (name, category) VALUES ('V449A synthetic display', 'Other')"); $equip449a = (int)$db->lastInsertId();
foreach ([1, 2, 3] as $i) $db->prepare("INSERT INTO equipment_maintenance (equipment_id, service_date, service_type, notes, performed_by) VALUES (?, ?, 'Maintenance', ?, 1)")->execute([$equip449a, substr($day449a(-$i), 0, 10), 'V449A service ' . $i]);
[$st, $d] = $get449a('equipment_detail', ['id' => $equip449a, 'limit' => '2']);
[$st2, $d2] = $get449a('equipment_detail', ['id' => $equip449a, 'limit' => '2', 'offset' => '2']);
check($st === 200 && count($d['maintenance']) === 2 && $d['maintenance'][0]['notes'] === 'V449A service 1' && $d['maintenance_total'] === 3 && $d['total'] === 3 && $d['limit'] === 2 && $d['more'] === true
    && $st2 === 200 && count($d2['maintenance']) === 1 && $d2['maintenance'][0]['notes'] === 'V449A service 3' && $d2['more'] === false,
    'equipment_detail: offset and limit reach the older service entries');
$db->exec("INSERT INTO cohorts (name, active) VALUES ('V449A synthetic group', 1)"); $cohort449a = (int)$db->lastInsertId();
foreach ([1, 2, 3] as $i) $db->prepare("INSERT INTO cohort_sessions (cohort_id, session_date, activity, topic, duration_min, staff_id) VALUES (?, ?, 'Workshop', ?, 60, 1)")->execute([$cohort449a, substr($day449a(-$i), 0, 10), 'V449A topic ' . $i]);
[$st, $d] = $get449a('cohort', ['id' => $cohort449a, 'limit' => '2']);
[$st2, $d2] = $get449a('cohort', ['id' => $cohort449a, 'limit' => '2', 'offset' => '2']);
check($st === 200 && count($d['sessions']) === 2 && $d['sessions'][0]['topic'] === 'V449A topic 1' && $d['sessions_total'] === 3 && $d['total'] === 3 && $d['more'] === true
    && array_key_exists('present_names', $d['sessions'][0]) && array_key_exists('absent_names', $d['sessions'][0])
    && $st2 === 200 && count($d2['sessions']) === 1 && $d2['sessions'][0]['topic'] === 'V449A topic 3' && $d2['more'] === false,
    'cohort: offset and limit reach a group\'s older sessions, each with who was present and absent');
[$st, $d] = $get449a('referrals', ['limit' => '1']);
$refTotal = (int)($d['total'] ?? 0);
[$st2, $d2] = $get449a('referrals', ['limit' => '1', 'offset' => (string)($refTotal - 1)]);
[$st3, $d3] = $get449a('referrals');
check($st === 200 && count($d['referrals']) === 1 && $refTotal >= 2 && $d['limit'] === 1 && $d['offset'] === 0 && $d['more'] === true
    && $st2 === 200 && count($d2['referrals']) === 1 && $d2['more'] === false && $d2['referrals'][0]['id'] !== $d['referrals'][0]['id']
    && $st3 === 200 && $d3['limit'] === 100 && count($d3['referrals']) === min(100, $refTotal),
    'referrals: offset and limit reach the rest of the queue');
foreach (['V449A first incident', 'V449A second incident'] as $text) $db->prepare("INSERT INTO incidents (client_id, reported_by, incident_date, description) VALUES (?, 1, CURDATE(), ?)")->execute([$cA449a, $text]);
[$st, $d] = $get449a('incidents', ['limit' => '1']);
[$st2, $d2] = $get449a('incidents');
check($st === 200 && count($d['incidents']) === 1 && $d['total'] >= 2 && $d['limit'] === 1 && $d['more'] === true
    && $st2 === 200 && $d2['limit'] === 300 && $d2['total'] === $d['total'] && count($d2['incidents']) === min(300, $d['total'])
    && $refused449a($get449a('incidents', ['limit' => '301']), 422, 'Limit must be a whole number from 1 to 300.'),
    'incidents: the reply says the total, and offset and limit reach the rest');
foreach (['V449A braille display', 'V449A video magnifier'] as $device) $db->prepare("INSERT INTO device_requests (client_id, requested_by, device_name) VALUES (?, 1, ?)")->execute([$cA449a, $device]);
[$st, $d] = $get449a('device_requests', ['limit' => '1']);
[$st2, $d2] = $get449a('device_requests', ['limit' => '1', 'offset' => (string)max(0, (int)($d['total'] ?? 0) - 1)]);
check($st === 200 && count($d['requests']) === 1 && $d['total'] >= 2 && $d['limit'] === 1 && $d['more'] === true && $st2 === 200 && count($d2['requests']) === 1 && $d2['more'] === false,
    'device_requests: the reply says the total, and offset and limit reach the rest');

/* ---------- a client's time zone: the choices, and saving one ---------- */
[$st, $d] = $get449a('form_options');
[$st2, $d2] = $get449a('client', ['id' => $cA449a]);
$zones = $d['time_zones'] ?? [];
check($st === 200 && $zones[0] === ['value' => '', 'label' => 'The state\'s usual zone, or the office\'s'] && in_array(['value' => 'America/Phoenix', 'label' => 'Arizona (Mountain, no daylight saving)'], $zones, true)
    && count($zones) === count(US_TIME_ZONES) + 1 && $st2 === 200 && ($d2['client']['time_zones'] ?? null) === $zones,
    'form_options and client: the time zones the client form offers, with "none picked" first');
[$st, $d] = $post449a('save_client', ['id' => $cA449a, 'name' => $nameA449a, 'state' => 'CO', 'time_zone' => 'America/Phoenix']);
check($st === 200 && $one449a("SELECT time_zone FROM clients WHERE id = $cA449a") === 'America/Phoenix' && $one449a("SELECT state FROM clients WHERE id = $cA449a") === 'CO',
    'save_client: a time zone sent with the state is saved: ' . json_encode($d));
} finally {
    file_put_contents($tmp . '/core.php', $originalCore449a);
    @unlink($queueFile449a); @unlink($logFile449a); @unlink($tmp . '/sig449a.png');
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin449a['role'], $admin449a['group_id']]);
    $db->exec('DELETE FROM settings');
    $restore449a = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings449a as $name => $value) $restore449a->execute([$name, $value]);
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'idem:%' OR email LIKE 'ai-%'");
    // The sessions and requests left open here would show on later files' lists: close what this file made.
    $db->exec("DELETE FROM scheduled_sessions WHERE client_id IN ($cA449a, $cB449a)");
    $db->exec("DELETE FROM portal_requests WHERE client_id IN ($cA449a, $cB449a)");
    putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_INPUT');
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings449a && file_get_contents($tmp . '/core.php') === $originalCore449a
    && $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch() == $admin449a,
    'v449 API: every setting, the administrator\'s account and the temporary core are as they were before this file');
