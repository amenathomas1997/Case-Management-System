<?php
// Included by full_schema.php after v440_cases.php, against its synthetic database only:
// 4.41.0, the Mac app (plan-4410 M5, the server part). The Mac app sends X-App-Version
// "Mac 4.41.0 (72)"; the website and the API name it "Mac app", say "Mac" where they said
// "phone" about it, and keep the iPhone and Android wording as it was. Every request goes
// through api.php's own input parsing, with its HTTP status; the website's pages are rendered as
// the full_schema harness renders them. Synthetic people only; every setting, account change and
// session this file makes is put back or removed at its end.
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$settings441 = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin441 = $db->query('SELECT role, group_id, password_hash FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
$db->exec("DELETE FROM login_attempts");
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
$auditFrom441 = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$audits441 = fn(string $action, string $like = '%'): int => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom441 . ' AND action=' . $db->quote($action) . ' AND detail LIKE ' . $db->quote($like))->fetchColumn();
$one441 = fn(string $sql) => $db->query($sql)->fetchColumn();
$key441 = fn(): string => 'v441-' . bin2hex(random_bytes(8));
$mac441 = 'Mac 4.41.0 (72)'; $iphone441 = '4.41.0 (72)'; $android441 = '4.41.0 (70) Android';

// Any request with its HTTP status: $app is the X-App-Version sent ('' for none), $token the
// caller's 64 hex characters (user 1's test token unless another is given).
file_put_contents($tmp . '/v441_req.php', '<?php register_shutdown_function(function () { fwrite(STDERR, "\nV441STATUS:" . (int)http_response_code()); }); $_GET = json_decode($argv[1], true); $_SERVER["REQUEST_METHOD"] = $argv[2]; if ($argv[3] !== "") $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . $argv[3]; if ($argv[4] !== "") $_SERVER["HTTP_X_APP_VERSION"] = $argv[4]; $_SERVER["REMOTE_ADDR"] = "198.51.100.41"; require ' . var_export($tmp . '/api.php', true) . ';');
$req441 = function (string $method, string $action, array $body = [], array $query = [], string $app = 'Mac 4.41.0 (72)', ?string $token = null) use ($tmp, $noSecret): array {
    putenv('CMS_TEST_INPUT=' . json_encode($body === [] ? new stdClass() : $body));
    $p = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v441_req.php', json_encode(['action' => $action] + $query), $method, $token ?? str_repeat('a', 64), $app], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $noSecret("api.php $action", $out . $err);
    $status = preg_match('/V441STATUS:(\d+)/', $err, $m) ? (int)$m[1] : 0;
    $d = json_decode($out, true);
    if (!is_array($d)) throw new RuntimeException("$method $action: $err $out");
    if (($d['error'] ?? '') === 'Something went wrong on the server. Nothing was saved.') throw new RuntimeException("$method $action crashed: $err");
    return [$status, $d];
};
// A website page, and the flash it left in its session.
$page441 = function (string $name, array $query, ?array $post = null) use ($renderPage, $tmp): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $renderPage($name, $query, $post);
    if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
    return $res;
};
$pageSession441 = function () use ($tmp): string {
    $files = glob($tmp . '/sess_*') ?: [];
    usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a) ?: strcmp($b, $a));
    return $files ? (string)file_get_contents($files[0]) : '';
};
// A helper run in this process as if the request carried X-App-Version $h (null: none, as the website).
$as441 = function (?string $h, callable $f) {
    $saved = $_SERVER['HTTP_X_APP_VERSION'] ?? null;
    if ($h === null) unset($_SERVER['HTTP_X_APP_VERSION']); else $_SERVER['HTTP_X_APP_VERSION'] = $h;
    try { return $f(); }
    finally { if ($saved === null) unset($_SERVER['HTTP_X_APP_VERSION']); else $_SERVER['HTTP_X_APP_VERSION'] = $saved; }
};
// App sessions for a user, by name; the raw token of each is kept.
$raw441 = [];
$tok441 = function (string $name, int $userId = 1) use ($db, &$raw441): int {
    $raw = bin2hex(random_bytes(32));
    $db->prepare("INSERT INTO api_tokens (user_id,token_hash,expires_at,device_name) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 1 DAY),?)")->execute([$userId, hash('sha256', $raw), $name]);
    $id = (int)$db->lastInsertId();
    $raw441[$id] = $raw;
    return $id;
};
$db->exec("INSERT INTO users (name,email,password_hash,role,entra_oid) VALUES ('V441 Synthetic Colleague','v441-colleague@example.test','x','instructor','v441-oid-colleague')");
$u441 = (int)$db->lastInsertId();
$db->exec("INSERT INTO clients (name, assigned_to, status, state) VALUES ('Quentin Larkspur', 1, 'Active Training', 'IA')"); $c441 = (int)$db->lastInsertId();
$entraNames441 = "'entra_enabled','entra_tenant_id','entra_client_id','entra_auto_provision_group'";
$setting441 = $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)');

try {

/* ---- Which app sent a request ---- */
check($as441($mac441, fn() => app_client_name()) === 'Mac app' && $as441($mac441, fn() => app_request_is_mac()) === true
    && $as441($iphone441, fn() => app_client_name()) === 'iPhone app' && $as441($android441, fn() => app_client_name()) === 'Android app'
    && $as441(null, fn() => app_client_name()) === 'iPhone app' && $as441(null, fn() => app_client_name('app')) === 'app' && $as441($iphone441, fn() => app_client_name('app')) === 'iPhone app'
    && $as441('4.41.0 (72) Macintosh', fn() => app_client_name()) === 'iPhone app' && $as441(null, fn() => app_request_is_mac()) === false,
    'M5: X-App-Version "Mac 4.41.0 (72)" is the Mac app; the iPhone, Android and no-header answers are unchanged; "Mac" must be a word of its own');
check($as441($mac441, fn() => app_device_word()) === 'Mac' && $as441($iphone441, fn() => app_device_word()) === 'phone' && $as441($android441, fn() => app_device_word()) === 'phone'
    && $as441(null, fn() => app_device_word()) === 'phone',
    'M5: sentences about the device say "Mac" for the Mac app and "phone" otherwise, as before');
[$st, $d] = $req441('GET', 'client', [], ['id' => $c441]);
check($st === 200 && !empty($d['ok']) && $audits441('client.view', 'Mac app') === 1, 'M5: opening a client in the Mac app is recorded as a view in the "Mac app" (api_app_name)');
[$st, $d] = $req441('GET', 'client', [], ['id' => $c441], $iphone441);
[$st2, $d2] = $req441('GET', 'client', [], ['id' => $c441], $android441);
check($st === 200 && $st2 === 200 && $audits441('client.view', 'iPhone app') === 1 && $audits441('client.view', 'Android app') === 1,
    'M5: the iPhone and Android apps are still named as before');

/* ---- The audit log: the apps' " (mobile)" says " (Mac app)" from the Mac ---- */
$as441($mac441, fn() => audit(1, 'v441.check', 'client', $c441, 'Synthetic change (mobile)'));
$as441($iphone441, fn() => audit(1, 'v441.check', 'client', $c441, 'Synthetic phone change (mobile)'));
$as441(null, fn() => audit(1, 'v441.check', 'client', $c441, 'Synthetic web change (mobile)'));
check($audits441('v441.check', 'Synthetic change (Mac app)') === 1 && $audits441('v441.check', 'Synthetic phone change (mobile)') === 1 && $audits441('v441.check', 'Synthetic web change (mobile)') === 1,
    'M5: an app action audited "(mobile)" says "(Mac app)" when the Mac app made it; the phone apps\' entries are unchanged');
$db->exec("DELETE FROM audit_log WHERE action = 'v441.check'");

/* ---- The name an app session is kept under ---- */
check($as441($mac441, fn() => app_device_name_to_store('V441 Front Desk iMac')) === 'V441 Front Desk iMac (Mac app)'
    && $as441($mac441, fn() => app_device_name_to_store('')) === 'Mac app' && $as441($mac441, fn() => app_device_name_to_store('mac')) === 'Mac app'
    && $as441($mac441, fn() => app_device_name_to_store(null)) === 'Mac app'
    && $as441($mac441, fn() => app_device_name_to_store("V441\tTabbed Mac")) === 'V441 Tabbed Mac (Mac app)'
    && mb_strlen((string)$as441($mac441, fn() => app_device_name_to_store(str_repeat('M', 200)))) === 120 && str_ends_with((string)$as441($mac441, fn() => app_device_name_to_store(str_repeat('M', 200))), ' (Mac app)')
    && $as441($iphone441, fn() => app_device_name_to_store('V441 phone')) === 'V441 phone' && $as441($iphone441, fn() => app_device_name_to_store('')) === null
    && $as441($android441, fn() => app_device_name_to_store(str_repeat('P', 200))) === str_repeat('P', 120),
    'M5: the Mac app\'s session is kept as "<name> (Mac app)" ("Mac app" with no name), within 120 characters; the phone apps\' names are kept as before');
check(app_device_is_mac(['device_name' => 'V441 Desk (Mac app)']) && app_device_is_mac(['device_name' => 'Mac app']) && !app_device_is_mac(['device_name' => 'V441 phone'])
    && !app_device_is_mac(['device_name' => null]) && app_device_noun(['device_name' => 'Mac app']) === 'Mac' && app_device_noun(['device_name' => 'V441 Mac mini']) === 'phone'
    && app_device_bare_name('V441 Desk (Mac app)') === 'V441 Desk' && app_device_bare_name('Mac app') === '' && app_device_bare_name('V441 phone') === 'V441 phone',
    'M5: a session is the Mac app\'s by that ending only (a phone named "Mac mini" is still a phone)');

/* ---- Phones and Macs in the apps' device list (app_devices, device_action) ---- */
$hash441 = (string)$admin441['password_hash'];
$pw441 = 'V441-synthetic-' . bin2hex(random_bytes(6));
$db->prepare('UPDATE users SET password_hash=? WHERE id=1')->execute([password_hash($pw441, PASSWORD_DEFAULT)]);
$tMine = $tok441('V441 Desk Mac (Mac app)');
$tMac = $tok441('V441 Spare Mac (Mac app)');
$tPhone = $tok441('V441 Synthetic phone');
[$st, $d] = $req441('GET', 'app_devices', [], [], $mac441, $raw441[$tMine]);
$byId441 = fn(array $list): array => array_column($list, null, 'id');
$list = $st === 200 ? $byId441($d['devices']) : [];
check($st === 200 && $d['intro'] === APP_DEVICES_INTRO && str_starts_with($d['intro'], 'If a phone or Mac is lost or stolen, choose Report lost and wipe')
    && ($list[$tMine]['this_phone'] ?? null) === true && ($list[$tMine]['is_mac'] ?? null) === true && ($list[$tMine]['can_sign_out'] ?? null) === false
    && ($list[$tMac]['is_mac'] ?? null) === true && ($list[$tMac]['can_report_lost'] ?? null) === true && str_starts_with((string)($list[$tMac]['text'] ?? ''), 'V441 Spare Mac (Mac app): signed in ')
    && ($list[$tPhone]['is_mac'] ?? null) === false && ($list[$tPhone]['this_phone'] ?? null) === false,
    'M5: the Mac app\'s list says "phone or Mac", marks its own session (this_phone) and says which sessions are Macs (is_mac)');
[$st, $d] = $req441('GET', 'app_devices', [], [], $iphone441);
check($st === 200 && $d['intro'] === 'If a phone is lost or stolen, choose Report lost and wipe: the next time it connects, the app removes its drafts, unsent offline entries and saved lists, and signs out.' && str_starts_with($d['intro'], 'If a phone is lost or stolen,') && isset($byId441($d['devices'])[$tMac]['is_mac']),
    'M5: the iPhone app\'s introduction is unchanged (the Macs are listed by their names)');
[$st, $d] = $req441('POST', 'device_action', ['device_id' => 'x'], [], $mac441, $raw441[$tMine]);
[$st2, $d2] = $req441('POST', 'device_action', ['device_id' => 'x'], [], $iphone441);
check($st === 422 && ($d['errors']['device_id'] ?? '') === 'Choose a phone or Mac.' && $st2 === 422 && ($d2['errors']['device_id'] ?? '') === 'Choose a phone.',
    'M5: no device chosen says "Choose a phone or Mac." in the Mac app, "Choose a phone." in the phone apps');
[$st, $d] = $req441('POST', 'device_action', ['device_id' => $tMine, 'lost' => true], [], $mac441, $raw441[$tMine]);
check($st === 409 && ($d['error'] ?? '') === 'This is the Mac you are using. Use Sign out to sign out of it.' && (int)$one441("SELECT COUNT(*) FROM api_tokens WHERE id=$tMine AND wipe_requested_at IS NULL") === 1,
    'M5: the Mac in use is refused in its own words (409) and untouched');
$k441 = $key441();
$r = $req441('POST', 'device_action', ['device_id' => $tMac, 'lost' => false, 'idem_key' => $k441], [], $iphone441)[1];
check(($r['ok'] ?? false) === true && $r['message'] === 'That Mac is signed out of the app.' && $r['device'] === 'Mac' && !$one441("SELECT COUNT(*) FROM api_tokens WHERE id=$tMac")
    && $audits441('user.device_signout', "app session #$tMac (mobile)") === 1,
    'M5: signing a Mac out from the iPhone says "That Mac is signed out of the app." (device: Mac), audited "(mobile)" as before');
$again = $req441('POST', 'device_action', ['device_id' => $tMac, 'lost' => false, 'idem_key' => $k441], [], $iphone441)[1];
check(!empty($again['repeat']) && $again['message'] === $r['message'] && $audits441('user.device_signout', "app session #$tMac%") === 1,
    'M5: the same idem_key again answers the same sentence about the Mac (kept with the reply, the session being gone)');
$r = $req441('POST', 'device_action', ['device_id' => $tPhone, 'lost' => false, 'idem_key' => $key441()], [], $mac441, $raw441[$tMine])[1];
check(($r['ok'] ?? false) === true && $r['message'] === 'That phone is signed out of the app.' && $r['device'] === 'phone' && $audits441('user.device_signout', "app session #$tPhone (Mac app)") === 1,
    'M5: a phone signed out from the Mac app is still "That phone", audited "(Mac app)"');
$tLost = $tok441('V441 Lost Mac (Mac app)');
[$st, $d] = $req441('POST', 'device_action', ['device_id' => $tLost, 'lost' => true, 'password' => 'not-it'], [], $mac441, $raw441[$tMine]);
check($st === 422 && ($d['errors']['password'] ?? '') === 'Password incorrect — the Mac was not reported lost.' && $one441("SELECT wipe_requested_at FROM api_tokens WHERE id=$tLost") === null,
    'M5: a wrong password when reporting a Mac lost says "the Mac was not reported lost", and nothing is flagged');
$db->exec("DELETE FROM login_attempts");
$r = $req441('POST', 'device_action', ['device_id' => $tLost, 'lost' => true, 'password' => $pw441, 'idem_key' => $key441()], [], $mac441, $raw441[$tMine])[1];
check(($r['ok'] ?? false) === true && str_starts_with((string)$r['message'], 'Reported lost. The next time that Mac connects, the app removes everything it keeps and signs out.')
    && $one441("SELECT wipe_requested_at FROM api_tokens WHERE id=$tLost") !== null && $audits441('user.device_lost', "app session #$tLost (Mac app)") === 1,
    'M5: with the password the Mac is reported lost, said about "that Mac", audited "(Mac app)"');
[$st, $d] = $req441('GET', 'me', [], [], $mac441, $raw441[$tLost]);
check($st === 401 && !empty($d['wipe']) && ($d['error'] ?? '') === 'This Mac was reported lost, so everything the app kept on it was removed and it was signed out.'
    && $audits441('user.device_wiped', 'V441 Lost Mac (Mac app)') === 1,
    'M5: the lost Mac is told to wipe in its own words: "This Mac was reported lost, …"');
$tLostPhone = $tok441('V441 Lost phone');
$db->exec("UPDATE api_tokens SET wipe_requested_at = NOW() WHERE id = $tLostPhone");
[$st, $d] = $req441('GET', 'me', [], [], $iphone441, $raw441[$tLostPhone]);
check($st === 401 && !empty($d['wipe']) && ($d['error'] ?? '') === 'This phone was reported lost, so everything the app kept on it was removed and it was signed out.',
    'M5: a lost phone is told as before');
$db->prepare('UPDATE users SET password_hash=? WHERE id=1')->execute([$hash441]);
$db->exec("DELETE FROM login_attempts");

/* ---- The same list on the website (My Account, Users) ---- */
$tWebMac = $tok441('V441 Web Mac (Mac app)');
[$code, $out] = $page441('account', []);
check($code === 0 && str_contains($out, '<h2 id="phones-h">Phones and Macs signed in to the app</h2>') && str_contains($out, '<p>' . h(APP_DEVICES_INTRO) . '</p>')
    && str_contains($out, '<strong>V441 Web Mac (Mac app)</strong>: signed in ') && str_contains($out, 'Sign out<span class="visually-hidden"> V441 Web Mac (Mac app)</span>'),
    'M5: My Account lists "Phones and Macs signed in to the app", each Mac named with "(Mac app)" and its buttons');
[$code, $out] = $page441('account', [], ['device_signout' => '1', 'device_id' => (string)$tWebMac]);
check($code === 0 && !$one441("SELECT COUNT(*) FROM api_tokens WHERE id=$tWebMac") && str_contains($pageSession441(), 'That Mac is signed out of the app.')
    && $audits441('user.device_signout', "app session #$tWebMac") === 1,
    'M5: My Account\'s Sign out on a Mac says "That Mac is signed out of the app."');
$tColMac = $tok441('V441 Colleague Mac (Mac app)', $u441);
[$code, $out] = $page441('users', ['id' => $u441]);
check($code === 0 && str_contains($out, '<h3 id="phones-h">Phones and Macs signed in to the app</h3>') && str_contains($out, '<strong>V441 Colleague Mac (Mac app)</strong>')
    && str_contains($out, '>Sign out of the phone and Mac apps</button>'),
    'M5: a user\'s page lists phones and Macs, and Sign out of the phone and Mac apps');
[$code, $out] = $page441('users', ['id' => $u441], ['uid' => (string)$u441, 'device_lost' => '1', 'device_id' => (string)$tColMac]);
check($code === 0 && $one441("SELECT wipe_requested_at FROM api_tokens WHERE id=$tColMac") !== null
    && str_contains($pageSession441(), 'Reported lost. The next time that Mac connects, the app removes everything it keeps and signs out.'),
    'M5: an administrator reporting a colleague\'s Mac lost is told about "that Mac"');
$db->exec("DELETE FROM api_tokens WHERE id = $tColMac");

/* ---- Notes, signatures and check-ins written on the Mac with no connection ---- */
$written441 = time() - 3600;
[$st, $d] = $req441('POST', 'add_note', ['client_id' => $c441, 'subject' => 'V441 Offline Mac Note', 'body' => 'Synthetic offline text', 'recorded_at' => date('c', $written441)]);
$noteBody441 = (string)$one441("SELECT body FROM client_notes WHERE subject='V441 Offline Mac Note'");
check($st === 200 && !empty($d['ok']) && str_contains($noteBody441, 'Written on the Mac at ' . date('M j, Y g:i A', $written441) . ', received '),
    'M5: a note written on the Mac with no connection says "Written on the Mac at …"');
[$st, $d] = $req441('POST', 'add_note', ['client_id' => $c441, 'subject' => 'V441 Offline Phone Note', 'body' => 'Synthetic offline text', 'recorded_at' => date('c', $written441)], [], $iphone441);
check($st === 200 && str_contains((string)$one441("SELECT body FROM client_notes WHERE subject='V441 Offline Phone Note'"), 'Written on the phone at '),
    'M5: from the iPhone it still says "Written on the phone at …"');
$sigSrc441 = (string)file_get_contents($root . '/public/inc/signatures.php') . (string)file_get_contents($root . '/public/inc/session_changes.php') . (string)file_get_contents($root . '/public/inc/recordings.php');
check(!str_contains($sigSrc441, "on the phone with no connection") && !str_contains($sigSrc441, "signed on the phone is not") && !str_contains($sigSrc441, "Check the phone\\'s")
    && substr_count($sigSrc441, 'app_device_word()') >= 5,
    'M5: signatures, check-ins and recording times name the device the request came from (app_device_word)');

/* ---- The recording line (the Mac records from 4.42.0) ---- */
$rec441 = ['recorded_at' => '2026-12-01 10:00:00', 'duration_seconds' => 3900, 'consent_confirmed_at' => '2026-12-01 09:59:00', 'recorded_by_name' => 'V441 Synthetic Recorder'];
check(str_ends_with(recording_summary($rec441 + ['app' => 'Mac app']), 'The recording stayed on that Mac.') && str_contains(recording_summary($rec441 + ['app' => 'Mac app']), 'made in the Mac app on ')
    && str_ends_with(recording_summary($rec441 + ['app' => 'iPhone app']), 'The recording stayed on that phone.') && str_ends_with(recording_summary($rec441 + ['app' => 'Android app']), 'The recording stayed on that phone.'),
    'M5: a note recorded in the Mac app will say "The recording stayed on that Mac."; the phone apps\' line is unchanged');

/* ---- Microsoft sign-in: the confirmation page and the audit ---- */
$saveUa441 = $_SERVER['HTTP_USER_AGENT'] ?? null;
unset($_SERVER['HTTP_USER_AGENT']);
$macApp441 = ['scheme' => 'org.example.v441app.mac']; $phoneApp441 = ['scheme' => 'org.example.v441app'];
check(sso_app_device($macApp441) === 'Mac' && sso_app_label($macApp441) === 'Mac app' && sso_app_device($phoneApp441) === 'phone' && sso_app_label($phoneApp441) === 'phone app',
    'M5: an app id ending ".mac" (CMS_MAC_BUNDLE_ID) is the Mac app; any other is a phone app, as before');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Safari/605.1.15';
$uaMac441 = [sso_app_device($phoneApp441), sso_app_label($phoneApp441), sso_app_device($macApp441)];
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1';
$uaPhone441 = sso_app_device($phoneApp441);
if ($saveUa441 === null) unset($_SERVER['HTTP_USER_AGENT']); else $_SERVER['HTTP_USER_AGENT'] = $saveUa441;
check($uaMac441 === ['device', 'app', 'Mac'] && $uaPhone441 === 'phone',
    'M5: an other id in a Mac\'s browser (a Mac, or an iPad asking for the desktop site) says "this device"; an iPhone\'s browser still says phone');
$tid441 = '11111111-2222-3333-4444-555555555441'; $cid441 = '99999999-8888-7777-6666-555555555441';
foreach (['entra_enabled' => '1', 'entra_tenant_id' => $tid441, 'entra_client_id' => $cid441, 'entra_auto_provision_group' => ''] as $k => $v) $setting441->execute([$k, $v]);
$b64u441 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$verifier441 = substr($b64u441(random_bytes(48)), 0, 64);
$ssoApp441 = ['scheme' => 'org.example.v441app.mac', 'challenge' => sso_pkce_challenge($verifier441), 'state' => bin2hex(random_bytes(16)), 'at' => time()];
$ssoPage441 = function (array $query, array $session, ?string $tokens = null, ?array $post = null) use ($renderPage, $tmp, $db): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'sso-issue:%'");
    putenv('CMS_TEST_ANON=1'); putenv('CMS_TEST_SESSION=' . json_encode($session));
    if ($tokens !== null) putenv('CMS_TEST_SSO_TOKENS=' . $tokens);
    [$code, $out, $err] = $renderPage('sso', $query, $post);
    putenv('CMS_TEST_SSO_TOKENS'); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
    if (trim($err) !== '') throw new RuntimeException('sso.php wrote to stderr: ' . $err);
    $files = glob($tmp . '/sess_*') ?: [];
    return [$out, $files ? (string)file_get_contents($files[0]) : ''];
};
$nonce441 = bin2hex(random_bytes(8)); $state441 = bin2hex(random_bytes(8));
$claims441 = ['oid' => 'v441-oid-colleague', 'email' => 'v441-colleague@example.test', 'name' => 'V441 Synthetic Colleague', 'auth_time' => time(),
    'iss' => "https://login.microsoftonline.com/$tid441/v2.0", 'aud' => $cid441, 'tid' => $tid441, 'exp' => time() + 600, 'nonce' => $nonce441, 'acct' => 0];
[$out, $sess] = $ssoPage441(['code' => 'synthetic-code', 'state' => $state441], ['sso_state' => $state441, 'sso_nonce' => $nonce441, 'sso_app' => $ssoApp441],
    json_encode(['id_token' => $b64u441('{"alg":"none"}') . '.' . $b64u441(json_encode($claims441)) . '.' . $b64u441('sig')]));
check(str_contains($out, '<h1>Finish signing in to the app</h1>')
    && str_contains($out, '<p>Signed in as V441 Synthetic Colleague (v441-colleague@example.test) for the app org.example.v441app.mac. Only continue if you just chose Sign in with Microsoft in the app on this Mac.</p>'),
    'M5: the Microsoft confirmation page for the Mac app says "in the app on this Mac"');
check(str_contains($sess, 'sso_app_confirm|') && str_contains($sess, '"org.example.v441app.mac"'), 'M5: the page keeps what Continue needs, with the Mac app\'s id');
// Continue, with what the page keeps given directly (as v439 does).
// The colleague's phone and Mac sessions were ended above (users.php), which blocks a confirmation
// page opened before then: this one is opened after.
$db->exec("UPDATE users SET api_revoked_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = $u441");
$confirm441 = ['user_id' => $u441, 'oid' => 'v441-oid-colleague', 'scheme' => $ssoApp441['scheme'], 'challenge' => $ssoApp441['challenge'], 'state' => $ssoApp441['state'],
    'at' => time(), 'nonce' => 'aaaabbbbccccddddeeeeffff00004441'];
[$out] = $ssoPage441([], ['sso_app_confirm' => $confirm441], null, ['app_confirm' => 'continue', 'app_nonce' => (string)($confirm441['nonce'] ?? '')]);
$code441 = preg_match('#<a href="org\.example\.v441app\.mac://sso\?code=([a-f0-9]{64})&amp;state=' . $ssoApp441['state'] . '">Return to the app</a>#', $out, $m441) ? $m441[1] : '';
check($code441 !== '' && $audits441('login.sso_app_code', 'Mac app sign-in with Microsoft confirmed; code issued') === 1,
    'M5: Continue sends the Mac app its code, audited "Mac app sign-in with Microsoft confirmed"');
[$st, $d] = $req441('POST', 'sso_exchange', ['code' => $code441, 'code_verifier' => $verifier441, 'device_name' => 'V441 Office Mac'], [], $mac441, '');
check($st === 200 && is_string($d['token'] ?? null) && $one441('SELECT device_name FROM api_tokens WHERE token_hash=' . $db->quote(hash('sha256', (string)$d['token']))) === 'V441 Office Mac (Mac app)'
    && $audits441('login', 'Mac app sign-in with Microsoft (V441 Office Mac)') === 1,
    'M5: the Mac app\'s Microsoft sign-in makes a session kept as "V441 Office Mac (Mac app)", audited "Mac app sign-in with Microsoft (V441 Office Mac)"');
$db->exec("DELETE FROM api_tokens WHERE user_id = $u441");

/* ---- The audit log's wording ---- */
if (!function_exists('audit_action_label')) {
    $auditSrc441 = (string)file_get_contents($root . '/public/audit.php');
    $fs = strpos($auditSrc441, 'function audit_action_subjects('); $fe = strpos($auditSrc441, 'function audit_login_label(');
    if ($fs === false || $fe === false) throw new RuntimeException('Test harness: could not find the audit wording functions in audit.php.');
    eval(substr($auditSrc441, $fs, $fe - $fs));
}
if (!function_exists('audit_login_label')) {
    $auditSrc441 = (string)file_get_contents($root . '/public/audit.php');
    $fs = strpos($auditSrc441, 'function audit_login_label(');
    $fe = $fs === false ? false : strpos($auditSrc441, "\n}\n", $fs);
    if ($fs === false || $fe === false) throw new RuntimeException('Test harness: could not find audit_login_label in audit.php.');
    eval(substr($auditSrc441, $fs, $fe - $fs + 3));
}
check(str_ends_with(audit_action_label('user.device_lost'), 'phone or Mac reported lost') && str_ends_with(audit_action_label('user.device_wiped'), 'lost phone or Mac wiped')
    && str_ends_with(audit_action_label('user.device_signout'), 'phone or Mac signed out') && str_ends_with(audit_action_label('user.revoke_app'), 'signed out of the phone and Mac apps')
    && str_ends_with(audit_action_label('login.sso_app_code'), 'app sign-in with Microsoft confirmed (phone or Mac app)')
    && audit_login_label('sso-code:198.51.100.41') === 'App Microsoft sign-in (phone or Mac): code refused' && audit_login_label('sso-issue:198.51.100.41') === 'App Microsoft sign-in (phone or Mac): code made',
    'M5: the audit log\'s labels for app sessions and app sign-ins cover the Mac');

/* ---- The app kit: the Mac app ---- */
check(appkit_mac_id('org.synthetic.cms') === 'org.synthetic.cms.mac' && sso_app_params(appkit_mac_id('org.synthetic.cms'), str_repeat('a', 43), str_repeat('b', 32)) !== null
    && appkit_check(['app_id' => 'org.' . str_repeat('a', 92), 'display_name' => 'Kit', 'spoken_name' => 'Kit', 'signin_title' => 'Kit', 'apple_team' => ''])[1] === []
    && isset(appkit_check(['app_id' => 'org.' . str_repeat('a', 93), 'display_name' => 'Kit', 'spoken_name' => 'Kit', 'signin_title' => 'Kit', 'apple_team' => ''])[1]['app_id'])
    && sso_app_params(appkit_mac_id('org.' . str_repeat('a', 92)), str_repeat('a', 43), str_repeat('b', 32)) !== null,
    'M5: the Mac app\'s id is the app id plus ".mac", and app ids stop at 96 characters so it is one Microsoft sign-in accepts');
$yml441 = "settings:\n  base:\n    CMS_BUNDLE_ID: org.example.cms\n    CMS_MAC_BUNDLE_ID: org.example.cms.mac\n    CMS_MAC_DOWNLOAD_URL: \"https://github.com/example/releases\"\n";
$set441 = appkit_set_lines_if_present($yml441, ['CMS_MAC_BUNDLE_ID' => 'org.synthetic.cms.mac', 'CMS_MAC_DOWNLOAD_URL' => appkit_yaml('')]);
check(str_contains($set441, "    CMS_MAC_BUNDLE_ID: org.synthetic.cms.mac\n") && str_contains($set441, "    CMS_MAC_DOWNLOAD_URL: \"\"\n") && str_contains($set441, "    CMS_BUNDLE_ID: org.example.cms\n")
    && appkit_set_lines_if_present("CMS_BUNDLE_ID: org.example.cms\n", ['CMS_MAC_BUNDLE_ID' => 'x']) === "CMS_BUNDLE_ID: org.example.cms\n",
    'M5: the kit sets the Mac app\'s id and empties its download address when the source has them, and leaves an older source as it is');
$threw441 = false;
try { appkit_set_lines_if_present("CMS_MAC_BUNDLE_ID: a.b\nCMS_MAC_BUNDLE_ID: c.d\n", ['CMS_MAC_BUNDLE_ID' => 'x.y']); } catch (RuntimeException $e) { $threw441 = true; }
check($threw441, 'M5: a source with the Mac app\'s id twice is refused, not half set');
$liveYml441 = (string)@file_get_contents($root . '/ios/project.yml');
if (preg_match('/^\s*CMS_MAC_BUNDLE_ID:\s/m', $liveYml441)) {
    $kitYml441 = appkit_set_lines_if_present(appkit_set_lines($liveYml441, ['CMS_BUNDLE_ID' => 'org.synthetic.cms'], ':'), ['CMS_MAC_BUNDLE_ID' => appkit_mac_id('org.synthetic.cms'), 'CMS_MAC_DOWNLOAD_URL' => appkit_yaml('')]);
    check(str_contains($kitYml441, 'CMS_MAC_BUNDLE_ID: org.synthetic.cms.mac') && !str_contains($kitYml441, 'org.example.cms'),
        'M5: in this checkout\'s ios/project.yml the kit replaces the Mac app\'s id too, leaving none of the built-in example ids');
} else {
    check(false, 'M5: this checkout\'s ios/project.yml has a CMS_MAC_BUNDLE_ID line for the kit to set (plan M1)');
}
$readme441 = appkit_readme(['app_id' => 'org.synthetic.cms', 'display_name' => 'Synthetic AT', 'spoken_name' => 'Synthetic A T', 'signin_title' => 'Synthetic AT', 'apple_team' => 'ABCDE12345']);
check(str_contains($readme441, "\n## Mac\n") && str_contains($readme441, 'org.synthetic.cms.mac') && str_contains($readme441, 'Developer ID Application')
    && str_contains($readme441, 'xcrun notarytool store-credentials cms-notary') && str_contains($readme441, '--team-id ABCDE12345') && str_contains($readme441, './mac-release.sh')
    && str_contains($readme441, 'CMS_MAC_DOWNLOAD_URL') && str_contains($readme441, '## iPhone') && str_contains($readme441, 'TestFlight') && !preg_match('/notarytool[^\n]*--password/', $readme441),
    'M5: the kit\'s steps add the Mac app: Developer ID, notarizing with a stored keychain profile (no password in the source), mac-release.sh and the download address');
[$code, $out] = $page441('phone_apps', []);
check($code === 0 && str_contains($out, 'Your own Android, iPhone and Mac apps') && str_contains($out, 'the Mac app\'s adds .mac</span></label>'),
    'M5: the Phone apps page names the Mac app, its id hint inside the label');

/* ---- Help, the staff guide and the privacy notice ---- */
[$code, $out] = $page441('help', []);
check($code === 0 && str_contains($out, 'id="guide-mac"') && str_contains($out, 'How do I use the Mac app?') && str_contains($out, 'What if my phone or Mac is lost or stolen?')
    && str_contains($out, 'Your own phone and Mac apps') && str_contains($out, 'CMS_MAC_BUNDLE_ID') && str_contains($out, 'Phones and Macs signed in to the app'),
    'M5: Help and the staff guide cover the Mac app, its id, and a lost Mac');
check(str_contains($out, 'Add photos with Choose from photo library, and other files with Choose a file.') && str_contains($out, 'in a sheet, Escape cancels it and Return chooses its main button')
    && !str_contains((string)strstr((string)strstr($out, 'id="guide-mac"'), '</p>', true), 'Escape closes'),
    'M5: the Mac app section names "Choose from photo library" and "Choose a file", and says Escape cancels a sheet and Return chooses its main button');
check(str_contains($out, 'sign in as on the iPhone (your password and code, or Sign in with Microsoft)') && !str_contains($out, 'a passkey, or Sign in with Microsoft')
    && str_contains($out, 'In the apps it is under More, My agreements, on a phone and in the sidebar on a Mac.') && str_contains($out, 'In the apps these are under More on a phone and in the sidebar on a Mac.')
    && !str_contains($out, 'In the phone apps it is under More') && str_contains($out, 'signs by typing their name, on the website, the phone apps or the Mac app.'),
    'S-1: the apps\' sign-in methods leave out passkeys, "under More" also fits the Mac\'s sidebar, and Help names the Mac app for staff agreements');
[$code, $out] = $page441('privacy', []);
putenv('CMS_TEST_ANON=1'); putenv('CMS_TEST_SESSION=' . json_encode(['lang' => 'es']));   // the Spanish notice, as a visitor sees it
[$code2, $out2] = $page441('privacy', ['lang' => 'es']);
putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
check($code === 0 && str_contains($out, 'The staff iPhone, Mac and Android apps</h2>') && str_contains($out, 'a lost Mac can be reported lost') && str_contains($out, 'On the Mac, the app asks to use the microphone, speech recognition and System Audio Recording. System Audio Recording takes only the sound of the call app the staff member chooses. If they choose All sound on this Mac, it takes all sound on the Mac except the app itself, VoiceOver and the system\'s speech. The app uses these only to record sessions') && !str_contains($out, 'does not use the microphone')
    && $code2 === 0 && str_contains($out2, 'Las aplicaciones de iPhone, Mac y Android del personal</h2>') && str_contains($out2, 'En la Mac, la aplicación pide usar el micrófono, el reconocimiento de voz y la grabación de audio del sistema. La grabación de audio del sistema toma solo el sonido de la aplicación de llamada que elija el miembro del personal. Si elige Todo el sonido de esta Mac, toma todo el sonido de la Mac excepto la propia aplicación, VoiceOver y la voz del sistema. La aplicación usa estos permisos solo para grabar sesiones') && !str_contains($out2, 'no usa el micrófono'),
    'M5: the privacy notice, in English and Spanish, covers the Mac app (4.42.0: and what it asks to use for recording)');
check(!str_contains($out, 'and are removed after 14 days or when you sign out') && !str_contains($out, 'storage, removed after 14 days') && substr_count($out, 'Drafts are removed after 14 days or when you sign out. Unsent entries are kept until they are sent, for up to 30 days, and are removed when the') === 2
    && str_contains($out, 'removed when the phone is wiped or the server is changed') && str_contains($out, 'removed when the Mac is wiped or the server is changed')
    && str_contains($out, 'the app\'s own sandboxed storage, which is left out of backups and protected by FileVault when it is on') && str_contains($out, 'Unsent notes, hours and drafts are kept in protected app storage and are not included in iPhone backups.')
    && substr_count($out2, 'Los borradores se borran después de 14 días o al cerrar la sesión. Las entradas sin enviar se guardan hasta que se envían, durante un máximo de 30 días') === 2
    && str_contains($out2, 'FileVault') && !str_contains($out2, 'y se borran después de 14 días o al cerrar la sesión') && !str_contains($out2, 'que se borran después de 14 días'),
    'M5: the privacy notice says drafts go after 14 days or at sign-out, while unsent entries wait to be sent (up to 30 days) and go when the device is wiped or the server changed; the Mac\'s storage is sandboxed and FileVault-protected (English and Spanish)');
check(str_contains($out, '<li>On the iPhone, the app asks to use Face ID (to lock the app),') && str_contains($out2, '<li>En el iPhone, la aplicación pide usar Face ID (para bloquear la aplicación),'),
    'S-2: the Face ID, camera and Photos permissions are said to be the iPhone\'s (English and Spanish)');

/* ---- S-3: what the apps' actions say about the Mac ---- */
check($as441($mac441, fn() => [api_via_suffix(), api_via_tag(), api_via_word(), api_via_updated(), app_channel_word('mobile'), app_channel_word('web')])
        === [' (Mac app)', '(Mac app)', 'Mac app', 'Updated from the Mac app', 'Mac app', 'web']
    && $as441($iphone441, fn() => [api_via_suffix(), api_via_tag(), api_via_word(), api_via_updated(), app_channel_word('mobile')]) === [' (mobile)', '(mobile)', 'mobile', 'Updated from mobile', 'mobile']
    && $as441($android441, fn() => api_via_suffix()) === ' (mobile)',
    'S-3: the apps\' stored lines say "(Mac app)", "Mac app" and "Updated from the Mac app" from the Mac, and exactly as before from the phones');
$as441($mac441, fn() => audit(1, 'v441.check', 'client', $c441, 'V441 Title (mobile) typed by staff'));
$as441($mac441, fn() => audit(1, 'v441.check', 'client', $c441, 'V441 shared helper (mobile)'));
check($audits441('v441.check', 'V441 Title (mobile) typed by staff') === 1 && $audits441('v441.check', 'V441 shared helper (Mac app)') === 1,
    'S-3: the audit log turns only a trailing " (mobile)" into " (Mac app)" from the Mac, never one typed inside the text');
$db->exec("DELETE FROM audit_log WHERE action = 'v441.check'");
[$st, $d] = $req441('POST', 'add_note', ['client_id' => $c441, 'subject' => 'V441 Visit (mobile) Notes', 'body' => 'Synthetic text']);
[$st2, $d2] = $req441('POST', 'add_note', ['client_id' => $c441, 'subject' => 'V441 Phone Visit Notes', 'body' => 'Synthetic text'], [], $iphone441);
check($st === 200 && $st2 === 200 && $audits441('note.add', 'V441 Visit (mobile) Notes (Mac app)') === 1 && $audits441('note.add', 'V441 Phone Visit Notes (mobile)') === 1,
    'S-3: a note from the Mac whose subject contains " (mobile)" is audited with the subject as typed and "(Mac app)"; from the iPhone "(mobile)" as before');

/* ---- Check-in from the Mac (app_device_word through a real request) ---- */
$db->prepare("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate) VALUES (?, 'V441 track', 'V441', 'State VR', 50)")->execute([$c441]); $tr441 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO scheduled_sessions (client_id, track_id, user_id, start_at, end_at, status) VALUES (?,?,1,NOW(),DATE_ADD(NOW(), INTERVAL 1 HOUR),'Scheduled')")->execute([$c441, $tr441]); $ss441 = (int)$db->lastInsertId();
[$st, $d] = $req441('POST', 'check_in_session', ['session_id' => $ss441, 'checked_in_at' => date('c', time() + 3600)]);
[$st2, $d2] = $req441('POST', 'check_in_session', ['session_id' => $ss441, 'checked_in_at' => date('c', time() + 3600)], [], $iphone441);
check($st === 422 && str_contains((string)($d['error'] ?? ''), "Check the Mac's clock, then check the client in again.") && $st2 === 422 && str_contains((string)($d2['error'] ?? ''), "Check the phone's clock, then check the client in again."),
    'S-5: a check-in time in the future says "Check the Mac\'s clock" from the Mac and "Check the phone\'s clock" from the iPhone');
[$st, $d] = $req441('POST', 'check_in_session', ['session_id' => $ss441]);
check($st === 200 && !empty($d['ok']) && $audits441('session.checkin', 'Mac app') === 1, 'S-3: a check-in from the Mac is audited "Mac app"');

/* ---- S-4: the app kit ---- */
check(str_contains((string)(appkit_check(['app_id' => 'org.' . str_repeat('a', 93), 'display_name' => 'Kit', 'spoken_name' => 'Kit', 'signin_title' => 'Kit', 'apple_team' => ''])[1]['app_id'] ?? ''), 'up to 96 characters'),
    'S-4: a too-long app ID is refused saying the limit is 96 characters');
[$code, $out] = $page441('phone_apps', []);
check($code === 0 && preg_match('/<input type="text" id="app_id" name="app_id" maxlength="96"/', $out) === 1, 'S-4: the App ID box takes at most 96 characters');
$im441 = imagecreatetruecolor(600, 600); imagefill($im441, 0, 0, imagecolorallocate($im441, 200, 30, 30)); imagepng($im441, $tmp . '/v441_icon.png');
check(brand_icon_save($tmp . '/v441_icon.png') === null, 'S-5: a synthetic brand icon is saved for the kit');
[$code, $out] = $page441('phone_apps', [], ['download_kit' => '1', 'app_id' => 'org.synthetic.vfouronefour', 'display_name' => 'Synthetic Kit', 'spoken_name' => 'Synthetic Kit', 'signin_title' => 'Synthetic Kit', 'apple_team' => '']);
file_put_contents($tmp . '/v441_kit.zip', $out);
$kit441 = new ZipArchive();
check($kit441->open($tmp . '/v441_kit.zip') === true, 'S-5: a real kit downloads as a zip');
$kitYml441 = (string)$kit441->getFromName('ios/project.yml');
$kitNames441 = []; for ($i = 0; $i < $kit441->numFiles; $i++) $kitNames441[] = (string)$kit441->getNameIndex($i);
$mac16 = $kit441->getFromName('ios/Sources/Assets.xcassets/AppIcon.appiconset/mac-16.png');
$mac16im = $mac16 !== false ? imagecreatefromstring($mac16) : false;
$ios1024 = imagecreatefromstring((string)$kit441->getFromName('ios/Sources/Assets.xcassets/AppIcon.appiconset/icon-1024.png'));
check(str_contains($kitYml441, 'CMS_MAC_BUNDLE_ID: org.synthetic.vfouronefour.mac') && preg_match('/^\s*CMS_MAC_DOWNLOAD_URL: ""$/m', $kitYml441) === 1
    && !str_contains($kitYml441, 'github.com') && !str_contains($kitYml441, 'org.example.cms') && !array_filter($kitNames441, fn($n) => str_contains($n, 'Private')),
    'S-5: in a real kit the Mac app\'s id is the app id plus ".mac", its download address is emptied, and nothing private is included');
check($mac16im && imagesx($mac16im) === 16 && (imagecolorat($mac16im, 8, 8) >> 16 & 0xFF) > 150 && $ios1024 && imagesx($ios1024) === 1024,
    'S-5: the kit\'s Mac icons carry the organisation\'s icon at their own sizes (mac-16.png is 16 pixels), the iPhone\'s at 1024');
$kit441->close();
brand_icon_remove();

} finally {
    $db->prepare('UPDATE users SET role = ?, group_id = ?, password_hash = ? WHERE id = 1')->execute([$admin441['role'], $admin441['group_id'], $admin441['password_hash']]);
    $db->exec("DELETE FROM settings WHERE name IN ($entraNames441) OR name = 'sso_auth_time_missing'");
    foreach (array_diff(array_keys($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR)), array_keys($settings441)) as $k) $db->prepare('DELETE FROM settings WHERE name = ?')->execute([$k]);
    foreach ($settings441 as $k => $v) $setting441->execute([$k, $v]);
    $db->exec("DELETE FROM scheduled_sessions WHERE track_id IN (SELECT id FROM training_tracks WHERE title = 'V441 track')");
    putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION'); putenv('CMS_TEST_SSO_TOKENS');
    $db->exec("DELETE FROM api_tokens WHERE device_name LIKE 'V441 %' OR user_id = $u441");
    $db->exec('DELETE FROM api_sso_codes');
    $db->exec("DELETE FROM login_attempts");
    // The synthetic colleague stays (the audit log names them), signed out and deactivated.
    $db->exec("UPDATE users SET is_active = 0 WHERE id = $u441");
}
