<?php
// Included by full_schema.php after v438_cases.php, against its synthetic database only:
// 4.39.0, Microsoft sign-in in the phone apps (plan-4390 items 3-7 and the review fixes S1-S6, the
// server parts). sso.php runs as a page with Microsoft's token reply given in CMS_TEST_SSO_TOKENS
// (as v429_auth_cases.php does); sso_exchange and sign_in_options go through api.php's own input
// parsing, with their HTTP status. Synthetic people only; the settings and accounts this file
// changes are put back at its end.
$db->exec("DELETE FROM login_attempts");
$auditFrom439 = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$audits439 = fn(string $action, string $like = '%'): int => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom439 . ' AND action=' . $db->quote($action) . ' AND detail LIKE ' . $db->quote($like))->fetchColumn();
$one439 = fn(string $sql) => $db->query($sql)->fetchColumn();
$codes439 = fn(): int => (int)$db->query('SELECT COUNT(*) FROM api_sso_codes')->fetchColumn();

$tid439 = '11111111-2222-3333-4444-555555555439';
$cid439 = '99999999-8888-7777-6666-555555555439';
$entraNames439 = "'entra_enabled','entra_tenant_id','entra_client_id','entra_auto_provision_group'";
$entraKeep439 = $db->query("SELECT name, value FROM settings WHERE name IN ($entraNames439)")->fetchAll(PDO::FETCH_KEY_PAIR);
$setEntra439 = $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
$entraOn439 = function (string $group = '') use ($setEntra439, $tid439, $cid439): void {
    foreach (['entra_enabled' => '1', 'entra_tenant_id' => $tid439, 'entra_client_id' => $cid439, 'entra_auto_provision_group' => $group] as $k => $v) $setEntra439->execute([$k, $v]);
};
$entraOff439 = fn() => $db->exec("DELETE FROM settings WHERE name IN ($entraNames439)");
$db->exec("INSERT INTO `groups` (name, perms) VALUES ('V439 SSO group', 'clients')");

// The app's side of a sign-in: its id, a PKCE pair and a state.
$appId439 = 'org.example.v439app';
$b64u439 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$verifier439 = fn(): string => substr($b64u439(random_bytes(48)), 0, 64);
$pending439 = function (?string $verifier = null) use ($appId439, $verifier439): array {
    $v = $verifier ?? $verifier439();
    return ['verifier' => $v, 'app' => ['scheme' => $appId439, 'challenge' => sso_pkce_challenge($v), 'state' => bin2hex(random_bytes(16)), 'at' => time()]];
};
// What the confirmation page keeps for Continue (S1), for a session given directly.
$confirmSession439 = fn(array $p, int $userId, string $oid = 'v439-oid-person', int $at = 0, string $nonce = 'aaaabbbbccccddddeeeeffff00001111'): array => ['sso_app_confirm' => ['user_id' => $userId, 'oid' => $oid,
    'scheme' => $p['app']['scheme'], 'challenge' => $p['app']['challenge'], 'state' => $p['app']['state'], 'at' => $at ?: time(), 'nonce' => $nonce]];

// sso.php as a page (a form post with $post); the session it leaves behind, read from its file.
// The per-address cap on codes made (S2) is reset first unless $keepIssued, so the many sign-ins
// below never reach it by accident.
$ssoPage439 = function (array $query, array $session = [], ?string $tokens = null, ?array $post = null, bool $keepIssued = false) use ($renderPage, $tmp, $db): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    if (!$keepIssued) $db->exec("DELETE FROM login_attempts WHERE email LIKE 'sso-issue:%'");
    putenv('CMS_TEST_ANON=1');
    putenv('CMS_TEST_SESSION=' . json_encode($session === [] ? new stdClass() : $session));
    if ($tokens !== null) putenv('CMS_TEST_SSO_TOKENS=' . $tokens);
    [$code, $out, $err] = $renderPage('sso', $query, $post);
    putenv('CMS_TEST_SSO_TOKENS'); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
    // The only line sso.php may log is its own note of a failed token exchange (checked below).
    if (trim((string)preg_replace('/^(PHP )?SSO token exchange failed: .*$/m', '', $err)) !== '') throw new RuntimeException('sso.php wrote to stderr: ' . $err);
    $files = glob($tmp . '/sess_*') ?: [];
    return [$out, $files ? (string)file_get_contents($files[0]) : ''];
};
// Microsoft's reply to a sign-in this browser started; $app makes it one the app started.
$ssoReturn439 = function (array $claims, ?array $app = null, array $session = []) use ($ssoPage439, $tid439, $cid439, $b64u439): array {
    $nonce = bin2hex(random_bytes(8)); $state = bin2hex(random_bytes(8));
    $claims += ['iss' => "https://login.microsoftonline.com/$tid439/v2.0", 'aud' => $cid439, 'tid' => $tid439, 'exp' => time() + 600, 'nonce' => $nonce, 'acct' => 0];
    $tokens = json_encode(['id_token' => $b64u439('{"alg":"none"}') . '.' . $b64u439(json_encode($claims)) . '.' . $b64u439('sig')]);
    return $ssoPage439(['code' => 'synthetic-code', 'state' => $state], $session + ['sso_state' => $state, 'sso_nonce' => $nonce] + ($app ? ['sso_app' => $app] : []), $tokens);
};
// The address sso.php sends the app to, from its "Return to the app" link: [scheme, code, state] or null.
$appLink439 = function (string $out): ?array {
    return preg_match('#<a href="([a-z0-9.-]+)://sso\?code=([a-f0-9]{64})&amp;state=([a-f0-9]{32})">Return to the app</a>#', $out, $m) ? [$m[1], $m[2], $m[3]] : null;
};
$row439 = function (string $code) use ($db): ?array {
    $q = $db->prepare('SELECT * FROM api_sso_codes WHERE code_hash = ?'); $q->execute([hash('sha256', $code)]);
    return $q->fetch() ?: null;
};
// The confirmation page (S1), and whether the session holds what Continue needs for $userId.
$isConfirm439 = fn(string $out, string $sess, int $userId): bool => str_contains($out, '<h1>Finish signing in to the app</h1>')
    && str_contains($sess, 'sso_app_confirm|') && str_contains($sess, 's:7:"user_id";i:' . $userId . ';') && !str_contains($sess, 'user_id|');
// The app's state survives only until an outcome: none of these may be left after one (S4).
$cleared439 = fn(string $sess): bool => !str_contains($sess, 'sso_app|') && !str_contains($sess, 'sso_state|') && !str_contains($sess, 'sso_nonce|') && !str_contains($sess, 'sso_fresh|');
// Continue (or Cancel) on the confirmation page.
// The page's nonce (R3) is the one in the session unless another is given.
$confirm439 = fn(array $session, string $choice = 'continue', ?string $nonce = null) => $ssoPage439([], $session, null,
    ['app_confirm' => $choice, 'app_nonce' => $nonce ?? (string)($session['sso_app_confirm']['nonce'] ?? '')]);

// Any API request with its HTTP status, from a given address, with or without a token.
file_put_contents($tmp . '/v439_req.php', '<?php register_shutdown_function(function () { fwrite(STDERR, "\nV439STATUS:" . (int)http_response_code()); }); $_GET = json_decode($argv[1], true); $_SERVER["REQUEST_METHOD"] = $argv[2]; $_SERVER["REMOTE_ADDR"] = $argv[3]; if ($argv[4] !== "") $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . $argv[4]; require ' . var_export($tmp . '/api.php', true) . ';');
$req439 = function (string $method, string $action, array $body = [], string $ip = '198.51.100.39', string $token = '') use ($tmp, $noSecret): array {
    putenv('CMS_TEST_INPUT=' . json_encode($body === [] ? new stdClass() : $body));
    $p = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v439_req.php', json_encode(['action' => $action]), $method, $ip, $token], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $noSecret("api.php $action", $out . $err);
    $status = preg_match('/V439STATUS:(\d+)/', $err, $m) ? (int)$m[1] : 0;
    $d = json_decode($out, true);
    if (!is_array($d)) throw new RuntimeException("$method $action: $err $out");
    if (($d['error'] ?? '') === 'Something went wrong on the server. Nothing was saved.') throw new RuntimeException("$method $action crashed: $err");
    return [$status, $d];
};
$exchange439 = fn(string $code, string $verifier, string $ip = '198.51.100.39', array $extra = []) => $req439('POST', 'sso_exchange', ['code' => $code, 'code_verifier' => $verifier, 'device_name' => 'V439 phone'] + $extra, $ip);
// A code made directly (for the exchange's own checks), as sso_finish_app stores it.
$issue439 = function (?int $userId, ?string $message, string $verifier, string $expires = 'DATE_ADD(NOW(), INTERVAL 2 MINUTE)', ?string $oid = 'v439-oid-person') use ($db): string {
    $code = bin2hex(random_bytes(32));
    $db->prepare("INSERT INTO api_sso_codes (code_hash, challenge, user_id, entra_oid, message, expires_at) VALUES (?,?,?,?,?,$expires)")
        ->execute([hash('sha256', $code), sso_pkce_challenge($verifier), $userId, $userId === null ? null : $oid, $message]);
    return $code;
};

$db->exec("INSERT INTO users (name,email,password_hash,role,entra_oid) VALUES ('V439 Test Person','v439-person@example.test','x','instructor','v439-oid-person')");
$u439 = (int)$db->lastInsertId();
$db->exec("INSERT INTO users (name,email,password_hash,role,is_active,entra_oid) VALUES ('V439 Left Person','v439-left@example.test','x','instructor',0,'v439-oid-left')");
$db->exec("INSERT INTO users (name,email,password_hash,role) VALUES ('V439 Unlinked Person','v439-unlinked@example.test','x','instructor')");
$db->exec("INSERT INTO users (name,email,password_hash,role,entra_oid) VALUES ('V439 Other Identity','v439-other@example.test','x','instructor','v439-oid-someone-else')");
$db->exec("INSERT INTO users (name,email,password_hash,role,is_active) VALUES ('V439 Gone By Email','v439-gone@example.test','x','instructor',0)");

try {
$entraOn439();

/* ---- Item 3: the start ---- */
// Where step 1 sends the browser (sso.php writes it here on the command line only).
$locLog439 = $tmp . '/v439_location.txt';
$authorize439 = function () use ($locLog439): array {
    $url = (string)@file_get_contents($locLog439); @unlink($locLog439);
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    return [$url, $q];
};
putenv('CMS_TEST_SSO_LOCATION=' . $locLog439);
$p = $pending439();
[$out, $sess] = $ssoPage439(['start' => '1', 'app' => $appId439, 'app_challenge' => $p['app']['challenge'], 'app_state' => $p['app']['state']], ['sso_link_user' => 1]);
check(str_contains($sess, 'sso_app|') && str_contains($sess, $p['app']['challenge']) && str_contains($sess, $p['app']['state']) && str_contains($sess, '"' . $appId439 . '"')
    && str_contains($sess, 'sso_state|') && str_contains($sess, 'sso_nonce|') && !str_contains($sess, 'sso_link_user|') && !str_contains($sess, 'flash|'),
    '4.39.0: a start from the app keeps its id, challenge and state, never links, and goes on to Microsoft (state and nonce made)');
[$appUrl439, $appQ439] = $authorize439();
check(str_starts_with($appUrl439, "https://login.microsoftonline.com/$tid439/oauth2/v2.0/authorize?") && ($appQ439['redirect_uri'] ?? '') === 'https://example.invalid/sso.php'
    && ($appQ439['client_id'] ?? '') === $cid439 && ($appQ439['prompt'] ?? '') === 'login' && ($appQ439['max_age'] ?? '') === '0' && !str_contains($sess, 'sso_fresh|'),
    '4.39.0: an app start goes to Microsoft with the website\'s own sso.php as the return address, always asking for the password (prompt=login, max_age=0)');
[, $sess] = $ssoPage439(['start' => '1']);
[$webUrl439, $webQ439] = $authorize439();
check(($webQ439['redirect_uri'] ?? '') === 'https://example.invalid/sso.php' && !isset($webQ439['prompt']) && !isset($webQ439['max_age'])
    && array_keys($webQ439) === ['client_id', 'response_type', 'redirect_uri', 'response_mode', 'scope', 'state', 'nonce'],
    '4.39.0: a website start is unchanged (no prompt or max_age without a hand-over)');
// S6: the app id is two or more dot-joined parts of lower-case letters, digits and hyphens.
$bad439 = [
    'an app id with capitals' => ['app' => 'Org.Example.App'], 'an app id of one part' => ['app' => 'orgexampleapp'], 'an app id with a scheme' => ['app' => 'org.example.app://x'],
    'an app id with an underscore' => ['app' => 'org.example_app'], 'the id https' => ['app' => 'https'], 'the id javascript' => ['app' => 'javascript'],
    'a web+ id' => ['app' => 'web+app.example'], 'an id starting with a digit' => ['app' => '9org.example'], 'an id ending in a dot' => ['app' => 'org.example.'],
    'an app id over 100 characters' => ['app' => 'org.example.' . str_repeat('a', 90)], 'an app id with a new line' => ['app' => "org.example.app\nx"],
    'a short challenge' => ['app_challenge' => substr($p['app']['challenge'], 0, 42)], 'a challenge with padding' => ['app_challenge' => substr($p['app']['challenge'], 0, 42) . '='],
    'a state in capitals' => ['app_state' => strtoupper($p['app']['state'])], 'a short state' => ['app_state' => substr($p['app']['state'], 0, 31)], 'no state' => ['app_state' => null],
];
foreach ($bad439 as $what => $change) {
    $q = array_filter($change + ['start' => '1', 'app' => $appId439, 'app_challenge' => $p['app']['challenge'], 'app_state' => $p['app']['state']], fn($v) => $v !== null);
    [, $sess] = $ssoPage439($q);
    check(str_contains($sess, SSO_APP_LINK_BAD_MSG) && !str_contains($sess, 'sso_app|') && !str_contains($sess, 'sso_state|'),
        "4.39.0: a start from the app with $what is refused on the website's sign-in page and never reaches Microsoft");
}
foreach (['org.example', 'my-app.example', 'org.example-2.cms-app'] as $okId) {
    [, $sess] = $ssoPage439(['start' => '1', 'app' => $okId, 'app_challenge' => $p['app']['challenge'], 'app_state' => $p['app']['state']]);
    check(str_contains($sess, '"' . $okId . '"') && str_contains($sess, 'sso_state|') && !str_contains($sess, 'flash|'), "4.39.0: the app id $okId is accepted");
}
@unlink($locLog439);
[, $sess] = $ssoPage439(['start' => '1'], ['sso_app' => $p['app']]);
check(!str_contains($sess, 'sso_app|') && str_contains($sess, 'sso_state|'), '4.39.0: a plain start from the website clears an app sign-in left in the browser');

/* ---- S1: an app sign-in that succeeds is confirmed on a page first ---- */
$p = $pending439();
$before = $codes439();
[$out, $sess] = $ssoReturn439(['oid' => 'v439-oid-person', 'email' => 'v439-person@example.test', 'name' => 'V439 Test Person'], $p['app']);
check($isConfirm439($out, $sess, $u439) && $appLink439($out) === null && $codes439() === $before && $cleared439($sess)
    && str_contains($sess, '"v439-oid-person"') && str_contains($sess, $p['app']['state']) && str_contains($sess, $p['app']['challenge']) && !str_contains($sess, 'flash|')
    && str_contains($out, '<p>Signed in as V439 Test Person (v439-person@example.test) for the app org.example.v439app. Only continue if you just chose Sign in with Microsoft in the app on this phone.</p>')
    && preg_match('#<form method="post" action="sso.php">\s*<input type="hidden" name="csrf" value="[a-f0-9]{64}"><input type="hidden" name="csrf_uid" value="0"><input type="hidden" name="app_nonce" value="[a-f0-9]{32}">\s*'
        . '<button type="submit" name="app_confirm" value="continue" class="btn btn-primary">Continue to the app</button>\s*'
        . '<button type="submit" name="app_confirm" value="cancel" class="btn btn-secondary">Cancel</button>\s*</form>#', $out)
    && str_contains($out, '<title lang="en">Finish signing in to the app'),
    'S1: a successful app sign-in shows "Finish signing in to the app" with the account named, Continue and Cancel in one form with its token, no code yet and no website session');
[$out, $sess] = $confirm439($confirmSession439($p, $u439));
$link = $appLink439($out);
$row = $link ? $row439($link[1]) : null;
check($link !== null && $link[0] === $appId439 && $link[2] === $p['app']['state'] && $codes439() === $before + 1
    && $row && (int)$row['user_id'] === $u439 && $row['entra_oid'] === 'v439-oid-person' && $row['message'] === null && $row['challenge'] === $p['app']['challenge'] && $row['used_at'] === null
    && (int)$one439('SELECT COUNT(*) FROM api_sso_codes WHERE code_hash = ' . $db->quote($link[1])) === 0
    && (int)$one439("SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM api_sso_codes WHERE id = " . (int)$row['id']) <= 120,
    'S1: Continue makes the code then (2 minutes, only its SHA-256 kept, with the Microsoft identity) and sends the app to <app>://sso?code=...&state=<its state>');
check(!str_contains($sess, 'user_id|') && !str_contains($sess, 'sso_app_confirm|') && $cleared439($sess)
    && $audits439('login.sso_app_code', 'phone app sign-in with Microsoft confirmed; code issued') === 1 && $audits439('login', 'Entra ID SSO') === 0,
    'S1: after Continue no website session exists, the pending sign-in is gone, and the code is audited');
$successCode439 = $link[1]; $successVerifier439 = $p['verifier'];
$ssoSrc439 = (string)file_get_contents($root . '/public/sso.php');
check(str_contains($ssoSrc439, "sso_finish_app(\$pendApp, ['id' => (int)\$pend['user_id']], null, \$pend['oid'], 303);")
    && str_contains($ssoSrc439, "sso_finish_app(\$pendApp, null, SSO_APP_CANCELLED_MSG, null, 303);") && str_contains($ssoSrc439, "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && isset(\$_POST['app_confirm'])) {\n    csrf_check();"),
    'S1: Continue and Cancel answer with 303 (a tapped form post browsers hand to the app), after the form token is checked');
$p = $pending439();
$before = $codes439();
[$out, $sess] = $confirm439($confirmSession439($p, $u439), 'cancel');
$link = $appLink439($out);
check($link && $link[2] === $p['app']['state'] && ($r = $row439($link[1])) && $r['user_id'] === null && $r['entra_oid'] === null && $r['message'] === 'You chose not to sign in to the app.'
    && $codes439() === $before + 1 && !str_contains($sess, 'sso_app_confirm|') && !str_contains($sess, 'user_id|'),
    'S1: Cancel sends the app a code that says "You chose not to sign in to the app." and nothing else');
[$out, $sess] = $confirm439([]);
check($appLink439($out) === null && $codes439() === $before + 1 && str_contains($sess, SSO_APP_LINK_BAD_MSG) && !str_contains($sess, 'user_id|'),
    'S1: Continue sent again (or without a pending sign-in) goes to the sign-in page as a link that is not valid, and makes no code');
[$out, $sess] = $confirm439($confirmSession439($p, $u439, 'v439-oid-person', time() - SSO_APP_CONFIRM_MAX_AGE - 5));
check($appLink439($out) === null && $codes439() === $before + 1 && str_contains($sess, 'That sign-in took too long. Close this page and try again from the app.') && !str_contains($sess, 'sso_app_confirm|'),
    'S1: Continue more than 5 minutes after Microsoft answered is refused as too long');

/* ---- R1: the confirmation page alone lets its form go on to the app's own scheme ---- */
$csp439 = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; media-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
check(csp_policy() === $csp439 && csp_policy('org.example.v439app:') === str_replace("form-action 'self';", "form-action 'self' org.example.v439app:;", $csp439),
    'R1: the site policy is unchanged, and the app\'s version differs only by form-action \'self\' <scheme>:');
$cspLines439 = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php') continue;
    foreach (preg_split('/\R/', (string)file_get_contents($f->getPathname())) as $line) {
        if (str_contains($line, "header('Content-Security-Policy") || str_contains($line, 'header("Content-Security-Policy')) $cspLines439[] = substr($f->getPathname(), strlen($root) + 1) . ': ' . trim($line);
    }
}
sort($cspLines439);
$confirmBranch439 = substr($ssoSrc439, (int)strpos($ssoSrc439, '$confirmNonce = bin2hex(random_bytes(16));'), 1200);
// 4.47.0: the website's recorder page and the speech files it loads send the recorder's own policy
// (csp_policy_recorder(): the site policy plus WebAssembly compilation and this site's own workers).
check($cspLines439 === ["public/inc/bootstrap.php: header('Content-Security-Policy: ' . csp_policy());", "public/record.php: header('Content-Security-Policy: ' . csp_policy_recorder());",
        "public/speech_file.php: header('Content-Security-Policy: ' . csp_policy_recorder());", "public/sso.php: header('Content-Security-Policy: ' . csp_policy(\$ssoApp['scheme'] . ':'));"]
    && csp_policy_recorder() === str_replace(["script-src 'self' 'unsafe-inline';", "style-src"], ["script-src 'self' 'unsafe-inline' 'wasm-unsafe-eval'; worker-src 'self'; connect-src 'self';", "style-src"], $csp439)
    && strpos($confirmBranch439, "header('Content-Security-Policy: ' . csp_policy(\$ssoApp['scheme'] . ':'));") !== false
    && strpos($confirmBranch439, 'csp_policy(') < strpos($confirmBranch439, "page_header('Finish signing in to the app')"),
    'R1: every page sends the site policy; only the confirmation page replaces it, with its own validated app scheme: ' . implode(' | ', $cspLines439));

/* ---- R3: a confirmation form from an earlier page in the same browser is refused ---- */
$p = $pending439();
$before = $codes439();
$second = $confirmSession439($p, $u439, 'v439-oid-person', 0, '22223333444455556666777788889999');
[$out, $sess] = $confirm439($second, 'continue', '11112222333344445555666677778888');
check($appLink439($out) === null && $codes439() === $before && str_contains($sess, SSO_APP_LINK_BAD_MSG) && str_contains($sess, 'sso_app_confirm|') && str_contains($sess, '22223333444455556666777788889999'),
    'R3: Continue from the first of two confirmation pages is refused, and the newer page is kept');
[$out] = $confirm439($second, 'continue', '');
check($appLink439($out) === null && $codes439() === $before, 'R3: a form with no nonce is refused too');
[$out] = $confirm439($second);
check($appLink439($out) !== null && $codes439() === $before + 1, 'R3: Continue from the newer page works');
[, $sess] = $ssoPage439(['start' => '1'], $second);
check(!str_contains($sess, 'sso_app_confirm|'), 'R3: any new start drops a confirmation page left open');
[, $sess] = $ssoPage439(['start' => '1', 'app' => $appId439, 'app_challenge' => $p['app']['challenge'], 'app_state' => $p['app']['state']], $second);
check(!str_contains($sess, 'sso_app_confirm|') && str_contains($sess, 'sso_app|'), 'R3: so does a new start from the app');

/* ---- R2: phone access ended between the page and Continue ---- */
$changedN439 = 0;
$changed439 = function (array $session, string $what) use ($confirm439, $appLink439, $codes439, $audits439, &$changedN439): void {
    $before = $codes439();
    [$out, $sess] = $confirm439($session);
    $changedN439++;
    check($appLink439($out) === null && $codes439() === $before && str_contains($sess, 'Your access to the app changed while you were signing in. Close this page and try again from the app.')
        && !str_contains($sess, 'sso_app_confirm|') && !str_contains($sess, 'user_id|') && $audits439('login.sso_fail', 'phone app sign-in: access changed before Continue') === $changedN439,
        "R2: when $what after the page was shown, Continue is refused with its own message and audited");
};
$db->exec("UPDATE users SET api_revoked_at = NULL WHERE id = $u439");
$p = $pending439();
$s439 = $confirmSession439($p, $u439, 'v439-oid-person', time() - 10);
sso_codes_revoke($u439);
check((int)$one439("SELECT api_revoked_at IS NOT NULL FROM users WHERE id = $u439") === 1, 'R2: ending a person\'s phone sessions records when (users.api_revoked_at)');
$changed439($s439, 'their phone sessions were ended');
$db->exec("UPDATE users SET api_revoked_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = $u439");
[$out] = $confirm439($s439);
check($appLink439($out) !== null, 'R2: phone sessions ended before the page was shown do not stop Continue');
$db->exec("UPDATE users SET is_active = 0 WHERE id = $u439");
$changed439($confirmSession439($p, $u439), 'the account was deactivated');
$db->exec("UPDATE users SET is_active = 1, entra_oid = 'v439-oid-relinked' WHERE id = $u439");
$changed439($confirmSession439($p, $u439), 'the account was linked to another Microsoft identity');
$db->exec("UPDATE users SET entra_oid = 'V439-OID-PERSON' WHERE id = $u439");
[$out] = $confirm439($confirmSession439($p, $u439));
check($appLink439($out) !== null, 'R2: the Microsoft identity is compared without regard to letter case at Continue');
$db->exec("UPDATE users SET entra_oid = 'v439-oid-person', api_revoked_at = NULL WHERE id = $u439");
$csrfSrc439 = (string)file_get_contents($root . '/public/inc/bootstrap.php');
check(str_contains($csrfSrc439, 'function csrf_check(): void {'), 'S1: the confirmation form is checked by the website\'s own csrf_check()');

/* ---- S4: a stale app sign-in is refused, never a website sign-in ---- */
$p = $pending439(); $p['app']['at'] = time() - SSO_APP_MAX_AGE - 5;
$before = $codes439();
[$out, $sess] = $ssoReturn439(['oid' => 'v439-oid-person', 'email' => 'v439-person@example.test', 'name' => 'V439 Test Person'], $p['app']);
check($appLink439($out) === null && $codes439() === $before && !str_contains($sess, 'user_id|') && !str_contains($sess, 'sso_app_confirm|') && $cleared439($sess)
    && str_contains($sess, SSO_APP_TOO_LONG_MSG) && $audits439('login', 'Entra ID SSO') === 0,
    'S4: an app sign-in older than 15 minutes is refused as too long, with no website session and no code');
// A website start, then an app start in the same browser: the website's reply no longer matches,
// and the app's reply is the app's. Neither ends in a website session.
$p = $pending439();
$appState = bin2hex(random_bytes(8)); $nonce = bin2hex(random_bytes(8));
[$out, $sess] = $ssoPage439(['code' => 'synthetic-code', 'state' => 'the-website-start-state'], ['sso_app' => $p['app'], 'sso_state' => $appState, 'sso_nonce' => $nonce]);
check(!str_contains($sess, 'user_id|') && str_contains($sess, 'Sign-in session did not match') && str_contains($sess, 'sso_app|') && $appLink439($out) === null,
    'S4: after a website start and then an app start, the website start\'s reply signs nobody in and leaves the app sign-in waiting');
[$out, $sess] = $ssoReturn439(['oid' => 'v439-oid-person', 'email' => 'v439-person@example.test', 'name' => 'V439 Test Person'], $p['app']);
check($isConfirm439($out, $sess, $u439), 'S4: the app start\'s own reply still goes to the confirmation page, not a website session');

/* ---- S2: only a genuine reply to this browser's sign-in makes a code with a message ---- */
$failures439 = [
    'Microsoft refused or was cancelled' => [fn(?array $app) => (function () use ($ssoPage439, $app) { $s = bin2hex(random_bytes(8)); return $ssoPage439(['error' => 'access_denied', 'state' => $s], ['sso_state' => $s] + ($app ? ['sso_app' => $app] : [])); })(),
        'Microsoft sign-in was cancelled or failed. You can sign in with your password instead.'],
    'the token exchange failed' => [fn(?array $app) => $ssoPage439(['code' => 'synthetic-code', 'state' => 'st439'], ['sso_state' => 'st439', 'sso_nonce' => 'n439'] + ($app ? ['sso_app' => $app] : []), '{"error":"invalid_grant"}'),
        'Microsoft sign-in could not be completed. Try again, or sign in with your password.'],
    'the ID token was not verified' => [fn(?array $app) => $ssoReturn439(['aud' => 'someone-else', 'oid' => 'v439-oid-person', 'email' => 'v439-person@example.test'], $app),
        'Microsoft sign-in could not be verified. Please try again.'],
    'there was no oid' => [fn(?array $app) => $ssoReturn439(['email' => 'v439-person@example.test'], $app),
        'Your Microsoft account could not be verified. Please try again.'],
    'the identity belongs to a deactivated account' => [fn(?array $app) => $ssoReturn439(['oid' => 'v439-oid-left', 'email' => 'v439-left@example.test'], $app),
        'The account here for this Microsoft account has been deactivated. Ask an administrator if you need access.'],
    'the email match was not shown to be a member' => [fn(?array $app) => $ssoReturn439(['oid' => 'v439-oid-new1', 'email' => 'v439-unlinked@example.test', 'acct' => 1], $app),
        SSO_EMAIL_MATCH_REFUSED_MSG],
    'the email is linked to another identity' => [fn(?array $app) => $ssoReturn439(['oid' => 'v439-oid-new2', 'email' => 'v439-other@example.test'], $app),
        'The account here for v439-other@example.test is linked to a different Microsoft identity, so this one cannot sign in to it. Ask an administrator for help.'],
    'the email belongs to a deactivated account' => [fn(?array $app) => $ssoReturn439(['oid' => 'v439-oid-new3', 'email' => 'v439-gone@example.test'], $app),
        'The account here for v439-gone@example.test has been deactivated. Ask an administrator if you need access.'],
    'there is no account here' => [fn(?array $app) => $ssoReturn439(['oid' => 'v439-oid-new4', 'email' => 'v439-nobody@example.test'], $app),
        'Your Microsoft account (v439-nobody@example.test) is verified, but no user with that email exists here. Ask an administrator to add you.'],
];
foreach ($failures439 as $what => [$run, $message]) {
    $p = $pending439();
    $before = $codes439();
    [$out, $sess] = $run($p['app']);
    $link = $appLink439($out);
    $row = $link ? $row439($link[1]) : null;
    check($link !== null && $link[2] === $p['app']['state'] && $codes439() === $before + 1 && $row && $row['user_id'] === null && $row['entra_oid'] === null && $row['message'] === $message
        && !str_contains($sess, 'user_id|') && !str_contains($sess, 'flash|') && $cleared439($sess),
        "4.39.0: in app mode, when $what, the app gets a code carrying the website's exact message and no user, and the sign-in state is cleared");
    [$out, $sess] = $run(null);
    check($appLink439($out) === null && $codes439() === $before + 1 && str_contains($sess, 'flash|') && str_contains($sess, $message) && !str_contains($sess, 'user_id|'),
        "4.39.0: on the website, when $what, the same message is flashed as before and no code is made");
}
// Replies that are not this browser's: a wrong or missing state stays on the website, and the app sign-in waits.
$p = $pending439();
$before = $codes439();
foreach ([
    'a code with another state' => [['code' => 'synthetic-code', 'state' => 'not-the-state'], 'Sign-in session did not match — please try again.'],
    'a code with no state' => [['code' => 'synthetic-code'], 'Sign-in session did not match — please try again.'],
    'an error with another state' => [['error' => 'access_denied', 'state' => 'not-the-state'], 'Microsoft sign-in was cancelled or failed. You can sign in with your password instead.'],
    'an error with no state' => [['error' => 'access_denied'], 'Microsoft sign-in was cancelled or failed. You can sign in with your password instead.'],
] as $what => [$query, $message]) {
    [$out, $sess] = $ssoPage439($query, ['sso_state' => 'the-state', 'sso_app' => $p['app']]);
    check($appLink439($out) === null && $codes439() === $before && str_contains($sess, $message) && str_contains($sess, 'sso_app|') && str_contains($sess, '"the-state"') && !str_contains($sess, 'user_id|'),
        "S2: in app mode, $what is not a reply to this browser's sign-in: the website's message, no code, and the app sign-in is left waiting");
}
// At most 30 codes made per address in 15 minutes.
$db->exec("DELETE FROM login_attempts WHERE email LIKE 'sso-issue:%'");
$ipHere439 = '127.0.0.1';
for ($i = 0; $i < SSO_APP_ISSUE_LIMIT; $i++) $db->prepare('INSERT INTO login_attempts (ip, email, success) VALUES (?,?,1)')->execute([$ipHere439, 'sso-issue:' . $ipHere439]);
$p = $pending439();
$before = $codes439();
[$out, $sess] = $ssoPage439(['error' => 'access_denied', 'state' => 'st-cap'], ['sso_state' => 'st-cap', 'sso_app' => $p['app']], null, null, true);
$capped = $appLink439($out) === null && $codes439() === $before && str_contains($sess, 'Too many tries. Wait 15 minutes and try again.') && !str_contains($sess, 'user_id|');
[$out, $sess] = $confirm439($confirmSession439($p, $u439));   // (the helper resets the count first)
check(SSO_APP_ISSUE_LIMIT === 30 && $capped && (int)$one439("SELECT COUNT(*) FROM login_attempts WHERE email = 'sso-issue:$ipHere439'") === 1 && $appLink439($out) !== null,
    'S2: after 30 codes from one address in 15 minutes the next goes to the sign-in page with "Too many tries", and the count is kept per address');
$loginSrc439 = (string)file_get_contents($root . '/public/login.php'); $apiSrc439 = (string)file_get_contents($root . '/public/api.php'); $auditSrc439 = (string)file_get_contents($root . '/public/audit.php');
$byIp439 = "AND email NOT LIKE 'vrc-fail-%' AND email NOT LIKE 'sso-code:%' AND email NOT LIKE 'sso-issue:%'), 0) AS by_ip";
check(str_contains($loginSrc439, $byIp439) && str_contains($apiSrc439, $byIp439) && str_contains($auditSrc439, "str_starts_with(\$key, 'sso-issue:')") && str_contains($auditSrc439, "str_starts_with(\$key, 'sso-code:')"),
    'S2: neither code bucket counts toward an address\'s password sign-in budget, on the website or in the app, and both are named in the Audit log');
$db->exec("DELETE FROM login_attempts WHERE email LIKE 'sso-issue:%'");

// Provisioning refused for a guest, with automatic accounts on.
$entraOn439('V439 SSO group');
$p = $pending439();
[$out] = $ssoReturn439(['oid' => 'v439-oid-guest', 'email' => 'v439-guest@example.test', 'acct' => 1], $p['app']);
$link = $appLink439($out);
check($link && ($r = $row439($link[1])) && $r['user_id'] === null
    && $r['message'] === 'Your Microsoft account (v439-guest@example.test) is not a member of this organisation, so no account was created for it. Ask an administrator to add you.'
    && !(int)$one439("SELECT COUNT(*) FROM users WHERE email='v439-guest@example.test'"),
    '4.39.0: in app mode a guest gets the website\'s "not a member" message and no account');
// A member is provisioned and confirms on the page for the new account.
$p = $pending439();
[$out, $sess] = $ssoReturn439(['oid' => 'v439-oid-newstaff', 'email' => 'v439-newstaff@example.test', 'name' => 'V439 New Staff'], $p['app']);
$newStaff439 = (int)$one439("SELECT id FROM users WHERE email='v439-newstaff@example.test'");
check($newStaff439 > 0 && $isConfirm439($out, $sess, $newStaff439) && str_contains($out, 'Signed in as V439 New Staff (v439-newstaff@example.test) for the app org.example.v439app.'),
    '4.39.0: in app mode a new member is provisioned as on the website, and the confirmation is for that account');
$entraOn439();

/* ---- 4.39.0: the hand-over freshness rule still applies in app mode ---- */
putenv('CMS_TEST_HANDOVER=1');
$p = $pending439();
[$out, $sess] = $ssoReturn439(['oid' => 'v439-oid-person', 'email' => 'v439-person@example.test', 'auth_time' => time() - 7200], $p['app'], ['sso_fresh' => time() - 20]);
$link = $appLink439($out);
$stale439 = $link ? $row439($link[1]) : null;
$staleCleared = $cleared439($sess);
$p = $pending439();
[$out, $sess] = $ssoReturn439(['oid' => 'v439-oid-person', 'email' => 'v439-person@example.test', 'auth_time' => time()], $p['app'], ['sso_fresh' => time() - 20]);
putenv('CMS_TEST_HANDOVER');
check($stale439 && $stale439['user_id'] === null && $stale439['message'] === HANDOVER_SSO_MSG && $staleCleared && $isConfirm439($out, $sess, $u439) && $cleared439($sess),
    '4.39.0: on a browser handed over for signing, an app sign-in without a new password at Microsoft is refused with the website\'s message; with one, it is confirmed on the page');

/* ---- 4.39.0: an app sign-in needs the password asked at Microsoft after it started ---- */
$appAuth439 = function (array $extraClaims, int $startedAgo = 20) use ($pending439, $ssoReturn439): array {
    $p = $pending439(); $p['app']['at'] = time() - $startedAgo;
    return $ssoReturn439(['oid' => 'v439-oid-person', 'email' => 'v439-person@example.test', 'name' => 'V439 Test Person'] + $extraClaims, $p['app']);
};
$db->exec("DELETE FROM settings WHERE name='sso_auth_time_missing'");
[$out, $sess] = $appAuth439(['auth_time' => time() - 3600]);
$link = $appLink439($out);
$r = $link ? $row439($link[1]) : null;
check($r && $r['user_id'] === null && $r['message'] === SSO_APP_NO_PASSWORD_MSG && SSO_APP_NO_PASSWORD_MSG === 'Microsoft did not ask for your password, so the app was not signed in. Try again.'
    && $audits439('login.sso_fail', 'phone app sign-in: Microsoft did not confirm a new password entry') === 1,
    '4.39.0: in app mode an auth_time from before the sign-in started is refused with its own message, and audited');
[$out, $sess] = $appAuth439(['auth_time' => time() - 5]);
check($isConfirm439($out, $sess, $u439) && (string)$one439("SELECT COALESCE(MAX(value),'') FROM settings WHERE name='sso_auth_time_missing'") === '',
    '4.39.0: in app mode a fresh auth_time goes on to the confirmation');
[$out, $sess] = $appAuth439([]);
check($isConfirm439($out, $sess, $u439) && (string)$one439("SELECT value FROM settings WHERE name='sso_auth_time_missing'") === date('Y-m-d'),
    '4.39.0: in app mode a token without auth_time is allowed (Microsoft was told prompt=login), and the missing claim is recorded for Federation and System health');
[$out, $sess] = $appAuth439(['auth_time' => time()]);
check($isConfirm439($out, $sess, $u439) && (string)$one439("SELECT value FROM settings WHERE name='sso_auth_time_missing'") === '', '4.39.0: once auth_time arrives, that warning is cleared');
// The website path does not look at auth_time (outside a hand-over), as before.
$before = $codes439();
[$out, $sess] = $ssoReturn439(['oid' => 'v439-oid-person', 'email' => 'v439-person@example.test', 'auth_time' => time() - 3600]);
check($appLink439($out) === null && $codes439() === $before && str_contains($sess, 'user_id|') && $audits439('login', 'Entra ID SSO') === 1,
    '4.39.0: a website sign-in with an old auth_time still signs in, as before');

/* ---- Item 6: sso_exchange ---- */
// A fresh code through Continue (a code lasts only 2 minutes).
$p = $pending439();
[$out] = $confirm439($confirmSession439($p, $u439));
$successCode439 = (string)($appLink439($out)[1] ?? ''); $successVerifier439 = $p['verifier'];
$tokensBefore = (int)$one439("SELECT COUNT(*) FROM api_tokens WHERE user_id=$u439");
[$st, $d] = $exchange439($successCode439, $successVerifier439);
$newTok = is_string($d['token'] ?? null) ? $d['token'] : '';
check($st === 200 && array_keys($d) === ['ok', 'token', 'name', 'role', 'user_id', 'email'] && $d['ok'] === true && preg_match('/^[a-f0-9]{64}$/', $newTok)
    && $d['name'] === 'V439 Test Person' && $d['role'] === 'instructor' && $d['user_id'] === $u439 && $d['email'] === 'v439-person@example.test'
    && (int)$one439("SELECT COUNT(*) FROM api_tokens WHERE user_id=$u439") === $tokensBefore + 1
    && $one439('SELECT device_name FROM api_tokens WHERE token_hash=' . $db->quote(hash('sha256', $newTok))) === 'V439 phone'
    && (int)$one439('SELECT DATEDIFF(expires_at, NOW()) FROM api_tokens WHERE token_hash=' . $db->quote(hash('sha256', $newTok))) === 30
    && $audits439('login', 'mobile app sign-in with Microsoft (V439 phone)') === 1,
    '4.39.0: sso_exchange with the right verifier issues a 30-day token named for the phone, answers as verify does with the email, and audits the sign-in');
[$st, $d] = $req439('GET', 'me', [], '198.51.100.39', $newTok);
check($st === 200 && (int)($d['id'] ?? 0) === $u439, '4.39.0: the token works for an authenticated action');
check((int)$one439("SELECT COUNT(*) FROM login_attempts WHERE email LIKE 'sso-code:%'") === 0, '4.39.0: a code redeemed leaves no failure behind');
[$st, $d] = $exchange439($successCode439, $successVerifier439);
check($st === 401 && $d === ['ok' => false, 'error' => SSO_APP_CODE_REFUSED_MSG], '4.39.0: a code works once');

$v = $verifier439();
$c = $issue439($u439, null, $v);
[$st, $d] = $exchange439($c, $verifier439());
[$st2, $d2] = $exchange439($c, $v);
check($st === 401 && $d['error'] === SSO_APP_CODE_REFUSED_MSG && $st2 === 401 && $d2['error'] === SSO_APP_CODE_REFUSED_MSG && $row439($c)['used_at'] !== null,
    '4.39.0: a wrong verifier is refused with the same words and uses the code up (one try per code)');
$c = $issue439($u439, null, $v, 'DATE_SUB(NOW(), INTERVAL 1 SECOND)');
[$st, $d] = $exchange439($c, $v);
check($st === 401 && $d['error'] === SSO_APP_CODE_REFUSED_MSG && $row439($c)['used_at'] === null, '4.39.0: an expired code is refused (and not claimed)');
[$st, $d] = $exchange439(bin2hex(random_bytes(32)), $v);
check($st === 401 && $d['error'] === SSO_APP_CODE_REFUSED_MSG, '4.39.0: an unknown code gets the same words');
$c = $issue439(null, 'Your Microsoft account (v439-nobody@example.test) is verified, but no user with that email exists here. Ask an administrator to add you.', $v);
[$st, $d] = $exchange439($c, $v);
check($st === 401 && $d === ['ok' => false, 'error' => 'Your Microsoft account (v439-nobody@example.test) is verified, but no user with that email exists here. Ask an administrator to add you.'],
    '4.39.0: a code carrying the website\'s message answers with that message');
$c = $issue439($u439, null, $v);
$db->exec("UPDATE users SET is_active=0 WHERE id=$u439");
[$st, $d] = $exchange439($c, $v);
$db->exec("UPDATE users SET is_active=1 WHERE id=$u439");
check($st === 401 && $d['error'] === 'The account here for this Microsoft account has been deactivated. Ask an administrator if you need access.' && !isset($d['token']),
    '4.39.0: an account deactivated after its code was made gets no token');
$c = $issue439($u439, null, $v);
$entraOff439();
[$st, $d] = $exchange439($c, $v);
$entraOn439();
check($st === 401 && $d['error'] === 'Microsoft sign-in is not enabled on this system.' && !isset($d['token']), '4.39.0: with Microsoft sign-in turned off after the code was made, no token');

/* ---- S3: the code is for the Microsoft identity that signed in; ending phone sessions ends codes ---- */
$c = $issue439($u439, null, $v);
$db->exec("UPDATE users SET entra_oid='v439-oid-replaced' WHERE id=$u439");
[$st, $d] = $exchange439($c, $v);
$db->exec("UPDATE users SET entra_oid='v439-oid-person' WHERE id=$u439");
$c2 = $issue439($u439, null, $v, 'DATE_ADD(NOW(), INTERVAL 2 MINUTE)', null);
[$st2, $d2] = $exchange439($c2, $v);
check($st === 401 && $d['error'] === SSO_APP_CODE_REFUSED_MSG && $st2 === 401 && !isset($d['token']) && !isset($d2['token']),
    'S3: a code is refused once the account no longer holds the Microsoft identity it signed in with (or holds none)');
// R4: the identity is compared without regard to letter case (Microsoft issues GUIDs in lower case).
$c = $issue439($u439, null, $v);
$db->exec("UPDATE users SET entra_oid = 'V439-OID-PERSON' WHERE id = $u439");
[$st, $d] = $exchange439($c, $v);
$db->exec("UPDATE users SET entra_oid = 'v439-oid-person' WHERE id = $u439");
check($st === 200 && !empty($d['token']), 'R4: an account whose stored Microsoft identity differs only in letter case still redeems its code');
$cUsed = $issue439($u439, null, $v); [$st] = $exchange439($cUsed, $v);
$cOpen = $issue439($u439, null, $v);
// As an administrator, with the session's credential version matching (as v435-v438 set it).
$admin439 = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
[$code, $out, $err] = $renderPage('users', [], ['uid' => (string)$u439, 'revoke_app' => '1']);
putenv('CMS_TEST_SESSION_ADD');
$db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin439['role'], $admin439['group_id']]);
check($err === '' && $st === 200 && $row439($cOpen) === null && $row439($cUsed) !== null, 'S3: Sign out of mobile app (Users) also removes the person\'s unredeemed sign-in codes' . ($err ? ": $err" : ''));
$revokers439 = ['public/reset.php' => 1, 'public/users.php' => 4, 'public/inc/staff_accounts.php' => 1, 'public/inc/api_account.php' => 2, 'public/inc/account_actions.php' => 1, 'public/inc/records_privacy.php' => 1, 'cron/reset_2fa.php' => 1];
$revokeOk = true;
foreach ($revokers439 as $f => $n) $revokeOk = $revokeOk && substr_count((string)file_get_contents($root . '/' . $f), 'sso_codes_revoke(') === $n;
$tokenDeletes = 0;
foreach (array_keys($revokers439) as $f) $tokenDeletes += preg_match_all("/DELETE FROM api_tokens WHERE (user_id|id) = \\? (AND user_id = \\? )?AND wipe_requested_at IS NULL/", (string)file_get_contents($root . '/' . $f));
check($revokeOk && $tokenDeletes === 10 && str_contains((string)file_get_contents($root . '/public/users.php'), 'if ($clearOid) sso_codes_revoke($uid);'),
    'S3: every place that ends a person\'s phone sessions (password reset or change, deactivation, 2FA reset, lockout, sign out everywhere, one phone, a Microsoft link removed with an email change) removes their unredeemed codes too');

// Malformed values: refused before anything is recorded or claimed.
$c = $issue439($u439, null, $v);
$attempts = (int)$one439('SELECT COUNT(*) FROM login_attempts');
$malformed = [['code' => strtoupper($c), 'code_verifier' => $v], ['code' => substr($c, 0, 63), 'code_verifier' => $v], ['code' => $c, 'code_verifier' => substr($v, 0, 42)],
    ['code' => $c, 'code_verifier' => str_repeat('a', 129)], ['code' => $c, 'code_verifier' => $v . ' '], ['code' => $c], ['code_verifier' => $v], ['code' => 12345, 'code_verifier' => $v]];
$allRefused = true;
foreach ($malformed as $body) { [$st, $d] = $req439('POST', 'sso_exchange', $body); $allRefused = $allRefused && in_array($st, [401, 422], true) && !isset($d['token']); }
check($allRefused && (int)$one439('SELECT COUNT(*) FROM login_attempts') === $attempts && $row439($c)['used_at'] === null,
    '4.39.0: malformed codes and verifiers are refused without a recorded try or a claim');
[$st, $d] = $exchange439($c, $v);
check($st === 200 && !empty($d['token']), '4.39.0: the code those malformed requests named still works');

// Rate limit: 20 tries per address in 15 minutes, apart from the password sign-in budget.
$ip439 = '203.0.113.39';
$codesOk = true;
for ($i = 0; $i < 20; $i++) { [$st] = $exchange439(bin2hex(random_bytes(32)), $v, $ip439); $codesOk = $codesOk && $st === 401; }
$c = $issue439($u439, null, $v);
[$st, $d] = $exchange439($c, $v, $ip439);
check($codesOk && $st === 429 && $d['error'] === 'Too many tries. Wait 15 minutes and try again.' && $row439($c)['used_at'] === null
    && (int)$one439("SELECT COUNT(*) FROM login_attempts WHERE email = " . $db->quote('sso-code:' . $ip439) . " AND ip = " . $db->quote($ip439)) === 20,
    '4.39.0: after 20 failed tries from one address the next is refused (429) without claiming the code');
[$st, $d] = $exchange439($c, $v, '203.0.113.40');
check($st === 200 && !empty($d['token']), '4.39.0: another address is not held back');
$db->prepare("INSERT INTO login_attempts (ip, email, success) VALUES (?,?,0)")->execute([$ip439, 'sso-code:' . $ip439]);
for ($i = 0; $i < 14; $i++) $db->prepare("INSERT INTO login_attempts (ip, email, success) VALUES (?,?,0)")->execute([$ip439, 'sso-code:' . $ip439]);
[$st, $d] = $req439('POST', 'login', ['email' => 'v439-nobody@example.test', 'password' => 'wrong'], $ip439);
check($st === 401 && $d['error'] === 'Incorrect email or password.', '4.39.0: 35 refused app codes from an address do not use up its password sign-in budget (30)');
$db->exec("DELETE FROM login_attempts WHERE email LIKE 'sso-code:%' OR email LIKE 'login:v439-%'");

/* ---- Item 7: sign_in_options ---- */
[$st, $d] = $req439('GET', 'sign_in_options');
check($st === 200 && $d === ['ok' => true, 'microsoft' => true, 'microsoft_app' => true], '4.39.0: with Microsoft sign-in set up, sign_in_options says microsoft_app');
$entraOff439();
[$st, $d] = $req439('GET', 'sign_in_options');
check($st === 200 && $d === ['ok' => true, 'microsoft' => false], '4.39.0: without it, sign_in_options says neither');

/* ---- Item 5: the table, its migration and its daily clean-up ---- */
// 4.40.0 raised DB_SCHEMA_VERSION (tests/v440_cases.php): the files need 4.39.0's changes or later.
check(file_get_contents($root . '/dist/migrations/mig_4.39.0.sql') === file_get_contents($root . '/public/inc/migrations/mig_4.39.0.sql') && version_compare(DB_SCHEMA_VERSION, '4.39.0', '>='),
    '4.39.0: the migration ships in both places and the files need database 4.39.0');
$cronSrc439 = (string)file_get_contents($root . '/cron/daily_alerts.php');
check(str_contains($cronSrc439, "db()->exec('DELETE FROM api_sso_codes WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');"), '4.39.0: the daily job removes codes older than a day');
$db->exec("UPDATE api_sso_codes SET created_at = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE id = (SELECT id FROM (SELECT MIN(id) AS id FROM api_sso_codes) x)");
$all = $codes439();
$db->exec('DELETE FROM api_sso_codes WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
check($codes439() === $all - 1, '4.39.0: that clean-up removes only the old rows');
check(str_contains((string)file_get_contents($root . '/dist/staging_scrub.php'), "'api_sso_codes'];"),
    'S5: a staging copy empties the sign-in codes');
check((bool)$one439("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='api_sso_codes' AND INDEX_NAME='created_at'"), 'S2: the daily clean-up uses an index on created_at');
} finally {
    putenv('CMS_TEST_HANDOVER'); putenv('CMS_TEST_SSO_TOKENS'); putenv('CMS_TEST_SSO_LOCATION');
    $db->exec("DELETE FROM settings WHERE name='sso_auth_time_missing'"); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
    $entraOff439();
    foreach ($entraKeep439 as $k => $v) $setEntra439->execute([$k, $v]);
    $db->exec('DELETE FROM api_sso_codes');
    $db->exec("DELETE FROM api_tokens WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'v439-%@example.test')");
    // The synthetic accounts stay (as v429's do: the audit log names them), signed out and deactivated.
    $db->exec("UPDATE users SET is_active = 0, group_id = NULL WHERE email LIKE 'v439-%@example.test'");
    $db->exec("DELETE FROM `groups` WHERE name = 'V439 SSO group'");
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'sso-code:%' OR email LIKE 'login:v439-%'");
}
