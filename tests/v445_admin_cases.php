<?php
// Included by full_schema.php after v445_cases.php, against its synthetic database only:
// 4.45.0, administration in the phone and Mac apps (inc/api_admin.php, inc/headless.php).
// Every request goes through api.php's own input parsing, with its HTTP status. A section is
// the website's own page run without a browser, so these cases check what the API adds: who
// may use it, the fresh proof of identity, that a stored secret is never in an answer, errors
// by field, the audit entries and their app mark, and Software update from start to finish
// against a synthetic signed package in a temporary folder. Synthetic people only; every
// setting and the administrator's own account are put back at the end.
$settings445a = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin445a = $db->query('SELECT role, group_id, password_hash, totp_enabled, totp_secret FROM users WHERE id = 1')->fetch();
if (!function_exists('totp_code')) require_once $root . '/public/inc/totp.php';
$pw445a = 'V445a-synthetic-pass-1';
$seed445a = totp_generate_secret();
$db->prepare("UPDATE users SET role = 'admin', group_id = NULL, password_hash = ?, totp_enabled = 1, totp_secret = ? WHERE id = 1")->execute([password_hash($pw445a, PASSWORD_DEFAULT), $seed445a]);
$db->exec("DELETE FROM login_attempts");
// A known start, whatever the cases before this file left (all of it is put back at the end).
$db->exec("DELETE FROM settings WHERE name LIKE 'admin\\_proof\\_%' OR name IN ('app_update_job', 'update_downloaded', 'update_latest', 'update_notes', 'cfg.brand.name', 'cfg.brand.tagline', 'cfg.app.session_timeout_minutes', 'cfg.app.support_email', 'cfg.meet.zoom_client_secret')");
$db->exec("INSERT INTO settings (name, value) VALUES ('cfg.app.update_url', 'off') ON DUPLICATE KEY UPDATE value = 'off'");
// A second app session of the administrator, and a member of staff who is not an administrator.
$tokA445a = str_repeat('a', 64);
$tokA2445a = bin2hex(random_bytes(32));
$tokS445a = bin2hex(random_bytes(32));
$db->prepare("INSERT INTO users (name, email, password_hash, role) VALUES ('V445A Staff Synthetic', 'v445a-staff@example.invalid', ?, 'instructor')")->execute([password_hash($pw445a, PASSWORD_DEFAULT)]);
$staff445a = (int)$db->lastInsertId();
$db->prepare("INSERT INTO api_tokens (user_id, token_hash, expires_at, device_name) VALUES (1, ?, DATE_ADD(NOW(), INTERVAL 1 DAY), 'V445A second phone'), (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY), 'V445A staff phone')")
    ->execute([hash('sha256', $tokA2445a), $staff445a, hash('sha256', $tokS445a)]);
$tokId445a = fn(string $t): int => (int)$db->query('SELECT id FROM api_tokens WHERE token_hash = ' . $db->quote(hash('sha256', $t)))->fetchColumn();
$auditFrom445a = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$audits445a = fn(string $action, string $like = '%'): int => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom445a . ' AND action=' . $db->quote($action) . ' AND detail LIKE ' . $db->quote($like))->fetchColumn();
$set445a = fn(string $name): ?string => (($v = $db->query('SELECT value FROM settings WHERE name = ' . $db->quote($name))->fetchColumn()) === false ? null : (string)$v);
// Identity proved (or not) for an app session, as admin_proof leaves it: the state row holds the
// hash of the proof id, and the id itself is what the app (here $pid445a) sends with each request.
$pid445a = '';
$prove445a = function (string $token, bool $on = true) use ($db, $tokId445a, &$pid445a): void {
    $name = 'admin_proof_' . $tokId445a($token);
    $db->prepare('DELETE FROM settings WHERE name = ?')->execute([$name]);
    $pid445a = $on ? bin2hex(random_bytes(32)) : '';
    if ($on) $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute([$name, json_encode(['until' => time() + 600, 'method' => 'test', 'id_hash' => hash('sha256', $pid445a)])]);
};
file_put_contents($tmp . '/v445a_req.php', '<?php register_shutdown_function(function () { fwrite(STDERR, "\nV445ASTATUS:" . (int)http_response_code()); }); $_GET = json_decode($argv[1], true); $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . $argv[4]; $_SERVER["REQUEST_METHOD"] = $argv[2]; if ($argv[3] !== "") $_SERVER["HTTP_X_APP_VERSION"] = $argv[3]; if (($argv[5] ?? "") !== "") $_SERVER["HTTP_X_ADMIN_PROOF"] = $argv[5]; require ' . var_export($tmp . '/api.php', true) . ';');
$allOut445a = '';
$req445a = function (string $method, string $action, array $body = [], array $query = [], ?string $token = null, string $app = '4.45.0 (80)') use ($tmp, $noSecret, $tokA445a, &$allOut445a, &$pid445a): array {
    putenv('CMS_TEST_INPUT=' . json_encode($body === [] ? new stdClass() : $body));
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v445a_req.php', json_encode(['action' => $action] + $query), $method, $app, $token ?? $tokA445a, $pid445a], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $noSecret("api.php $action", $out . $err);
    $allOut445a .= $out . $err;
    $status = preg_match('/V445ASTATUS:(\d+)/', $err, $m) ? (int)$m[1] : 0;
    $d = json_decode($out, true);
    if (!is_array($d)) throw new RuntimeException("$method $action: $err $out");
    if (($d['error'] ?? '') === 'Something went wrong on the server. Nothing was saved.') throw new RuntimeException("$method $action crashed: $err");
    if (preg_match('/(Warning|Notice|Deprecated|Fatal error):/', $err)) throw new RuntimeException("$method $action wrote a PHP message: $err");
    return [$status, $d];
};
$save445a = fn(string $section, array $post, array $query = [], ?string $token = null, array $more = [], string $app = '4.45.0 (80)') => $req445a('POST', 'admin_save', ['section' => $section, 'post' => $post] + ($query ? ['query' => $query] : []) + $more, [], $token, $app);
// Every form of a described page, wherever it sits (a block, a table row, a field).
$forms445a = function (array $node) use (&$forms445a): array {
    $out = [];
    if (($node['type'] ?? '') === 'form') $out[] = $node;
    foreach ($node as $child) if (is_array($child)) $out = array_merge($out, $forms445a($child));
    return $out;
};
$field445a = function (array $view, string $id) use ($forms445a): ?array {
    foreach ($forms445a($view) as $f) foreach ($f['fields'] as $x) if (($x['id'] ?? null) === $id) return $x;
    return null;
};
$action445a = function (array $view, string $name, ?string $value = null) use ($forms445a): ?array {
    foreach ($forms445a($view) as $f) foreach ($f['actions'] as $a) if (($a['name'] ?? null) === $name && ($value === null || $a['value'] === $value)) return $a;
    return null;
};
$apiSrc445a = (string)file_get_contents($root . '/public/inc/api_admin.php');
// The source of one function of a file (by tokens, so a brace inside a string does not end it):
// for the few functions these cases run on their own, in a child PHP or here.
$fn445a = function (string $file, string $name) use ($root): string {
    $tk = token_get_all((string)file_get_contents($root . '/' . $file));
    $n = count($tk);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tk[$i]) || $tk[$i][0] !== T_FUNCTION) continue;
        for ($j = $i + 1; $j < $n && is_array($tk[$j]) && $tk[$j][0] === T_WHITESPACE; $j++);
        if (!is_array($tk[$j] ?? null) || $tk[$j][1] !== $name) continue;
        $src = ''; $depth = 0;
        for ($k = $i; $k < $n; $k++) {
            $t = $tk[$k];
            $src .= is_array($t) ? $t[1] : $t;
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $depth++;
            elseif ($t === '}' && --$depth === 0) return $src . "\n";
        }
    }
    throw new RuntimeException("Test harness: could not find $name() in $file.");
};
// One child PHP: [exit code, what it printed, what it wrote to stderr].
$child445a = function (array $phpArgs, string $script, array $args = []): array {
    $p = proc_open(array_merge([PHP_BINARY], $phpArgs, [$script], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), (string)$out, (string)$err];
};
$adminActions445a = ['admin_sections' => 'GET', 'admin_section' => 'GET', 'admin_save' => 'POST', 'admin_proof' => 'POST', 'admin_proof_status' => 'GET', 'admin_update_status' => 'GET', 'admin_update' => 'POST'];
try {
/* ---- Only an administrator, checked on every request ---- */
$refused445a = 0;
foreach ($adminActions445a as $a445 => $m445) {
    [$st, $d] = $req445a($m445, $a445, $m445 === 'POST' ? ['section' => 'settings', 'post' => ['save_group' => 'brand', 'brand_name' => 'V445A refused'], 'step' => 'check', 'password' => $pw445a] : [], $m445 === 'GET' ? ['section' => 'settings'] : [], $tokS445a);
    if ($st === 403 && $d['ok'] === false && str_contains($d['error'], 'does not have access') && array_keys($d) === ['ok', 'error']) $refused445a++;
}
[$st, $d] = $req445a('POST', 'admin_no_such_action', ['section' => 'settings'], [], $tokS445a);
check($refused445a === 7 && $set445a('cfg.brand.name') === null && $audits445a('settings.config') === 0 && $audits445a('admin.proof') === 0
    && $st === 403 && str_contains($d['error'], 'does not have access') && (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE email LIKE 'admin-%'")->fetchColumn() === 0,
    'Administration in the apps: someone without the Administration permission is refused by all seven actions and by any other admin_ name, before any of the administration code runs: nothing read, saved, counted or logged');
[$st, $d] = $req445a('POST', 'admin_no_such_action');
check($st === 404, 'Administration in the apps: an administrator is told an unknown admin_ action does not exist');
// The parts of the API are not pages: fetched by their own address they answer nothing.
$direct445 = '';
foreach (['api_admin.php', 'api_admin_policy.php', 'headless.php'] as $f445) {
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=1', $root . '/public/inc/' . $f445], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $direct445 .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); $direct445 .= proc_close($p) === 0 ? '' : 'exit';
}
check($direct445 === '', 'Administration in the apps: its files, opened on their own, end at once with nothing shown (no error, no path)');
$db->prepare("UPDATE users SET role = 'instructor' WHERE id = 1")->execute();
[$st, $d] = $req445a('GET', 'admin_sections');
$db->prepare("UPDATE users SET role = 'admin' WHERE id = 1")->execute();
check($st === 403 && $d['ok'] === false, 'Administration in the apps: an administrator whose permission was taken away is refused on the next request');
[$st, $d] = $req445a('GET', 'admin_save', [], ['section' => 'settings']);
check($st === 405, 'Administration in the apps: a change must be a POST');

/* ---- The sections, and each one read as its website page ---- */
[$st, $d] = $req445a('GET', 'admin_sections');
$ids445a = array_column($d['sections'], 'id');
sort($ids445a);
check($st === 200 && $ids445a === ['admin', 'ai', 'custom_fields', 'email_templates', 'federation', 'funding_agencies', 'lists', 'offices', 'phone_apps', 'pricing', 'qbo', 'referral_settings', 'settings', 'sms', 'system_health', 'update', 'upgrade', 'users', 'wording']
    && count($d['website_only']) === 3 && $d['proof']['proved'] === false && $d['proof']['code_kind'] === 'authenticator' && $d['proof']['lasts_minutes'] === 10,
    'Sections: the nineteen administration pages are listed with a title, a summary and a group, the three browser-only steps are named, and the proof of identity is described');
$views445a = [];
foreach ($ids445a as $s445) {
    [$st, $d] = $req445a('GET', 'admin_section', [], ['section' => $s445]);
    if ($st !== 200 || $d['ok'] !== true || $d['title'] === '' || !$d['blocks']) throw new RuntimeException("admin_section $s445 did not describe its page: " . json_encode($d));
    $views445a[$s445] = $d;
}
check(count($views445a) === 19 && $views445a['settings']['title'] === 'Settings' && $views445a['update']['title'] === 'Software update',
    'Sections: every one of the nineteen pages is described, with its own title');
[$st, $d] = $req445a('GET', 'admin_section', [], ['section' => 'install']);
[$st2, $d2] = $req445a('GET', 'admin_section', [], ['section' => '../private/config']);
check($st === 404 && $st2 === 404, 'Sections: a page that is not an administration section (the installer, a path) is not run');

/* ---- The form description: each kind of field ---- */
$v445 = $views445a['settings'];
$sec445 = $field445a($v445, 'graph_client_secret');
$col445 = $field445a($v445, 'brand_color');
$cho445 = $field445a($v445, 'app_timezone');
$num445 = $field445a($views445a['lists'], 'auth_warn_pct');
$tog445 = $field445a($views445a['ai'], 'recording_enabled');
$fil445 = $field445a($v445, 'icon');
$mul445 = $field445a($views445a['lists'], 'closure_reasons');
check($sec445['type'] === 'secret' && $sec445['stored'] === false && !array_key_exists('value', $sec445)
    && $col445['type'] === 'colour' && $cho445['type'] === 'choice' && $cho445['multiple'] === false && isset($cho445['options'][1]['value'], $cho445['options'][1]['label']) && !str_contains($cho445['options'][1]['label'], '<')
    && $num445['type'] === 'number' && $num445['limits'] === ['min' => '1', 'max' => '100', 'step' => '1'] && $num445['placeholder'] === '80'
    && $tog445['type'] === 'toggle' && $tog445['value'] === false && $tog445['on_value'] === '1' && str_starts_with($tog445['label'], 'Let staff record sessions in the phone and Mac apps')
    && $fil445['type'] === 'file' && $fil445['accept'] === ['image/png', 'image/jpeg'] && $mul445['type'] === 'multiline' && str_contains($mul445['value'], "\n"),
    'Form description: secret (set or not set, never a value), colour, choice with plain option labels, number with its limits, toggle, file and multiline fields each carry their label, help and current value');
$fed445 = $field445a($views445a['federation'], 'client_secret');
check($fed445['type'] === 'secret' && $fed445['stored'] === true && !array_key_exists('value', $fed445),
    'Form description: the Microsoft sign-in secret in the configuration is reported as set, and is nowhere in the answer');
$wordForm445 = $forms445a($views445a['wording'])[0]; $priceForm445 = $forms445a($views445a['pricing'])[0];
check(($action445a($v445, 'save_group', 'signin')['proof'] ?? false) === true && ($action445a($v445, 'save_group', 'graph')['proof'] ?? false) === true && ($action445a($v445, 'save_group', 'brand')['proof'] ?? false) === true
    && $action445a($v445, 'save_group', 'brand')['label'] === 'Save branding' && !isset($action445a($v445, 'test_email')['proof'])
    && ($action445a($views445a['admin'], 'add_user')['proof'] ?? false) === true && ($action445a($views445a['admin'], 'save_billing')['proof'] ?? false) === true
    && !isset($action445a($views445a['admin'], 'set_hours')['proof']) && !isset($action445a($views445a['admin'], 'check_updates')['proof'])
    // A form whose step is a hidden name: the mark comes from that name.
    && isset($wordForm445['hidden']['save_wording']) && ($wordForm445['actions'][0]['proof'] ?? false) === true && isset($priceForm445['hidden']['save_pricing']) && ($priceForm445['actions'][0]['proof'] ?? false) === true
    && ($action445a($views445a['lists'], 'save_lists')['proof'] ?? false) === true && isset($forms445a($views445a['custom_fields'])[0]['hidden']['save_field']) && ($forms445a($views445a['custom_fields'])[0]['actions'][0]['proof'] ?? false) === true
    && ($action445a($views445a['funding_agencies'], 'save_agency')['proof'] ?? false) === true && ($action445a($views445a['offices'], 'save_office')['proof'] ?? false) === true,
    'Form description: each button has its words, and every one that needs a fresh proof of identity is marked (all but the short list): pricing, lists, custom fields, funding agencies and an office\'s details are marked too');
$kit445 = $action445a($views445a['phone_apps'], 'download_kit');
check(($kit445['website_only'] ?? false) === true && str_ends_with($kit445['url'], '/phone_apps.php') && $action445a($views445a['phone_apps'], 'save_details')['label'] === 'Save phone app details',
    'Form description: the app kit download is marked as a website step with its link, and the details can be saved from the app');

/* ---- The website's pages are drawn as before ---- */
putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$web445a = '';
foreach (['settings', 'phone_apps', 'ai', 'federation'] as $p445) {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    [$code, $out, $err] = $renderPage($p445, []);
    if ($code !== 0 || $err !== '' || !str_contains($out, '<main')) throw new RuntimeException("$p445.php did not render: $err");
    $web445a .= $out;
}
check(!str_contains($web445a, 'data-stored') && !str_contains($web445a, 'data-field') && !str_contains($web445a, 'save_details') && str_contains($web445a, 'name="csrf"')
    && str_contains($web445a, 'Let staff record sessions in the phone and Mac apps, and on the website in Chrome or Edge (') && !str_contains($web445a, 'record sessions in the iPhone app'),
    'Website: its pages carry none of the marks made for the apps, keep their form token, and the recording setting names the phone and Mac apps');
putenv('CMS_TEST_SESSION_ADD');

/* ---- Saving: the page's own validation, by field; its own message; its audit entry, marked ---- */
$prove445a($tokA445a);
$support445 = $set445a('cfg.app.support_email');
[$st, $d] = $save445a('settings', ['save_group' => 'addresses', 'app_mail_from' => 'not-an-email', 'app_support_email' => 'v445a-help@example.invalid']);
check($st === 422 && $d['ok'] === false && array_keys($d['errors']) === ['app_mail_from'] && str_contains($d['errors']['app_mail_from'], 'From address') && $d['error'] === $d['errors']['app_mail_from']
    && $d['next']['section'] === 'settings' && $set445a('cfg.app.support_email') === $support445 && $d['proof']['proved'] === true,
    'Saving: a wrong value is refused with the website\'s message under the field\'s id and as the summary line, nothing of that form is saved, and a refused save uses no proof');
[$st, $d] = $save445a('admin', ['save_billing' => '1', 'billing_email' => 'nope', 'billing_terms_days' => 'x', 'billing_tax_id' => '1']);
check($st === 422 && count($d['errors']) >= 2 && str_starts_with($d['error'], 'Nothing was saved. ') && isset($d['errors']['billing_email']),
    'Saving: several wrong values come back each under its own field, with one summary line that counts them');
[$st, $d] = $save445a('settings', ['save_group' => 'brand', 'brand_name' => 'V445A Synthetic Services', 'brand_color' => '#123456']);
check($st === 200 && $d['ok'] === true && $d['message'] === 'Branding saved.' && $d['messages'] === [['text' => 'Branding saved.', 'type' => 'success']] && $d['next']['section'] === 'settings' && $d['next']['anchor'] === 'brand-h'
    && $set445a('cfg.brand.name') === 'V445A Synthetic Services' && $audits445a('settings.config', 'brand.name = V445A Synthetic Services (mobile)') === 1 && $d['proof']['proved'] === true,
    'Saving: a good form is saved by the page, the answer names what was saved, and the audit entry is the website\'s with "(mobile)" after it');
[$st, $d] = $save445a('settings', ['save_group' => 'brand', 'brand_name' => 'V445A Synthetic Services', 'brand_tagline' => 'V445A tagline'], [], null, [], 'Mac 4.45.0 (80)');
check($st === 200 && $audits445a('settings.config', 'brand.tagline = V445A tagline (Mac app)') === 1, 'Saving: from the Mac app the audit entry says "(Mac app)"');
[$st, $d] = $save445a('settings', []);
check($st === 422 && $d['ok'] === false, 'Saving: an empty form is refused');
// A picture, sent as base64 and checked by the page as an upload.
[$st, $d] = $save445a('settings', ['save_icon' => '1'], [], null, ['files' => ['icon' => ['name' => 'v445a.png', 'data' => base64_encode('not a picture')]]]);
check($st === 422 && isset($d['errors']['icon']), 'Saving: an uploaded file reaches the page\'s own check, and a file that is not a picture is refused under the file field');

/* ---- Saves that reach clients, referrers or the public: with proof (the security review, SA-4) ---- */
$prove445a($tokA445a);
[$st, $d] = $save445a('pricing', ['save_pricing' => '1', 'personal_rate' => '17.50', 'sliding_on' => true, 'free_below' => '2000', 'youth_age' => 18, 'vr_first' => false, 'vr_conflict' => 'warn', 'ask' => 'self']);
check($st === 200 && $d['ok'] === true && $d['message'] !== '' && !str_starts_with($d['message'], 'Done') && $d['proof']['proved'] === true,
    'Pricing: with proof the rules are saved (true is a ticked box, false one left unticked, a number is read as the text a browser sends), the page\'s own message comes back, and the ten minutes go on');
// A row: add an office, then change it by its row form.
[$st, $d] = $save445a('offices', ['save_office' => '1', 'office_id' => '0', 'name' => 'V445A North Synthetic Office']);
$office445a = (int)$db->query("SELECT id FROM offices WHERE name = 'V445A North Synthetic Office'")->fetchColumn();
[$st2, $d2] = $req445a('GET', 'admin_section', [], ['section' => 'offices']);
$rowForm445 = null;
foreach ($forms445a($d2) as $f) if (($f['hidden']['office_id'] ?? '') === (string)$office445a) $rowForm445 = $f;
check($st === 200 && str_contains($d['message'], 'V445A North Synthetic Office') && $office445a > 0 && $rowForm445 !== null && $rowForm445['fields'][0]['value'] === 'V445A North Synthetic Office'
    && str_contains($rowForm445['actions'][0]['label'], 'V445A North Synthetic Office') && ($rowForm445['actions'][0]['proof'] ?? false) === true
    && !isset($action445a($d2, 'set_active', (string)$office445a)['proof']),
    'Rows: a new office is saved with a message that names it, and comes back as its own form whose button names it and asks for proof; closing it does not');
[$st, $d] = $save445a('offices', ['save_office' => '1', 'name' => ''] + $rowForm445['hidden']);
check($st === 422 && count($d['errors']) === 1, 'Rows: a row saved without its required name is refused under that field');

/* ---- The short list of steps that need no proof ---- */
$prove445a($tokA445a, false);
$okNoProof445 = 0; $saidNoProof445 = [];
foreach ([
    ['admin', ['check_updates' => '1']], ['admin', ['set_hours' => '1', 'uid' => (string)$staff445a, 'weekly_hours' => '20']], ['admin', ['save_fiscal_year' => '1', 'fiscal_year_start' => '7']],
    ['settings', ['test_email' => '1']], ['system_health', ['check_backup' => '1']], ['system_health', ['test_email' => '1']],
    ['offices', ['set_active' => (string)$office445a, 'active' => '0']],
] as [$s445, $p445]) {
    [$st, $d] = $save445a($s445, $p445);
    // Each one ran: the page's own words came back (a message or its own refusal), never "proof needed" and never "nothing was done".
    if ($st !== 403 && !isset($d['proof_required']) && !str_starts_with((string)($d['error'] ?? ''), 'Nothing was changed: the page did not act') && ($d['messages'] ?? []) !== []) $okNoProof445++;
    else $saidNoProof445[] = "$s445:" . implode(',', array_keys($p445)) . " $st";
}
check($okNoProof445 === 7 && (float)$db->query('SELECT weekly_hours FROM users WHERE id = ' . $staff445a)->fetchColumn() === 20.0 && $set445a('fiscal_year_start') === '7'
    && (int)$db->query('SELECT is_active FROM offices WHERE id = ' . $office445a)->fetchColumn() === 0 && $audits445a('office.close', '#' . $office445a . ' (mobile)') === 1,
    'No proof needed: checking for updates, weekly hours, the fiscal year, a test email to yourself, the backup check and closing an office are not asked for one, and each answers in the page\'s own words' . ($saidNoProof445 ? ': ' . implode(' ', $saidNoProof445) : ''));
// (Older finding.) An office that is not there is said as that, not as "closed".
[$st, $d] = $save445a('offices', ['set_active' => '99999445', 'active' => '0']);
check($st === 422 && $d['ok'] === false && str_contains($d['error'], 'was not found') && $audits445a('office.close') === 1,
    'Offices: closing an office that does not exist is refused in words ("not found"), and nothing is logged as closed');
// A test email needs no proof, so the apps may send only a few an hour (it goes to the administrator's own address).
$db->exec("DELETE FROM login_attempts WHERE email = 'admin-test-mail-1'");
$ins445t = $db->prepare("INSERT INTO login_attempts (ip, email, success, attempted_at) VALUES ('', 'admin-test-mail-1', 1, DATE_SUB(NOW(), INTERVAL ? MINUTE))");
foreach ([50, 40, 30, 20, 10] as $ago445) $ins445t->execute([$ago445]);
[$st, $d] = $save445a('settings', ['test_email' => '1']);
[$st2, $d2] = $save445a('system_health', ['test_email' => '1']);
[$st3, $d3] = $save445a('system_health', ['check_backup' => '1']);
$testMails445 = (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE email = 'admin-test-mail-1'")->fetchColumn();
$db->exec("DELETE FROM login_attempts WHERE email = 'admin-test-mail-1' AND attempted_at < DATE_SUB(NOW(), INTERVAL 45 MINUTE)");
[$st4, $d4] = $save445a('settings', ['test_email' => '1']);
check($st === 429 && $d['ok'] === false && $d['retry_after_seconds'] > 500 && $d['retry_after_seconds'] <= 600 && preg_match('/The next one can be sent in about (9|10) minutes, at \d{1,2}:\d\d [ap]m\. Nothing was sent\.$/', $d['error']) === 1
    && $st2 === 429 && $st3 !== 429 && $testMails445 === 5 && $st4 !== 429 && (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE email = 'admin-test-mail-1'")->fetchColumn() === 5,
    'Test email: the apps may send five an hour for one administrator (both pages together); the sixth is refused with when the next can be sent, is not counted, and nothing else is held back');
$db->exec("DELETE FROM login_attempts WHERE email = 'admin-test-mail-1'");

/* ---- Every other save needs a fresh proof of identity ---- */
$timeout445 = $set445a('cfg.app.session_timeout_minutes');
[$st, $d] = $save445a('settings', ['save_group' => 'signin', 'app_session_timeout_minutes' => '20']);
check($st === 403 && $d['ok'] === false && $d['proof_required'] === true && $d['proof']['proved'] === false && $set445a('cfg.app.session_timeout_minutes') === $timeout445,
    'Proof of identity: a sign-in setting is refused with proof_required (403, not 401) until identity is proved, and nothing is saved');
$usersBefore445 = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
$snap445 = fn(): array => [$db->query("SELECT name, value FROM settings WHERE name NOT LIKE 'admin\\_proof\\_%' AND name NOT LIKE 'heartbeat%' ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR),
    (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action <> 'admin.proof_required'")->fetchColumn(), (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    $db->query('SELECT name, role, group_id, email, is_active, weekly_hours FROM users WHERE id = ' . $staff445a)->fetch()];
$before445 = $snap445();
$needProof445 = [
    // The steps an unproved session could run before the allowlist (the security review's list):
    ['ai', ['save_ai' => '1', 'ai_enabled' => '1', 'ai_provider' => 'custom', 'ai_base_url' => 'https://v445a-elsewhere.example.invalid/v1', 'ai_api_key' => 'v445a-key']],
    ['settings', ['save_group' => 'addresses', 'app_backup_email' => 'v445a-elsewhere@example.invalid', 'app_support_email' => 'v445a-elsewhere@example.invalid']],
    ['settings', ['save_group' => 'texting', 'sms_account_sid' => 'ACv445a', 'sms_auth_token' => 'v445a-token', 'sms_from' => '+15155550100']],
    ['settings', ['save_group' => 'meetings', 'meet_zoom_client_id' => 'v445a']],
    ['settings', ['save_group' => 'quickbooks', 'qbo_client_id' => 'v445a']],
    ['settings', ['save_group' => 'brand', 'brand_name' => 'V445A Unproved']],
    ['settings', ['save_group' => 'time', 'app_timezone' => 'America/New_York']],
    ['settings', ['save_group' => 'legal', 'brand_privacy_operator' => 'V445A Unproved']],
    ['settings', ['remove_icon' => '1']],
    ['admin', ['save_scheduled_reports' => '1', 'sr_outcomes' => '1', 'sr_recipients' => 'v445a-elsewhere@example.invalid', 'sr_day' => '1', 'sr_period' => 'last_month']],
    ['admin', ['save_retention' => '1', 'retention_years' => '5']],
    ['admin', ['save_note_lock' => '1', 'note_lock_days' => '0']],
    ['admin', ['save_billing' => '1', 'billing_email' => 'v445a-elsewhere@example.invalid']],
    ['admin', ['save_support_phone' => '1', 'support_phone' => '555-0199']],
    ['admin', ['save_report_sending' => '1', 'reports_auto_send' => '1']],
    ['phone_apps', ['save_details' => '1', 'display_name' => 'V445A', 'spoken_name' => 'V445A', 'signin_title' => 'V445A', 'app_id' => 'invalid.example.unproved']],
    ['email_templates', ['save_tpl' => '1', 'subject' => 'V445A unproved', 'body' => 'V445A {code}'], ['key' => 'otp']],
    ['wording', ['save_wording' => '1', 'consent_about' => 'V445A unproved']],
    ['referral_settings', ['reset_form' => '1']],
    ['referral_settings', ['save_form' => '1', 'roles' => ['self'], 'list_purposes' => 'V445A', 'list_services' => 'V445A', 'min_services' => '0']],
    ['users', ['transfer_caseload' => '1', 'uid' => (string)$staff445a, 'to_user' => '1']],
    ['users', ['request_exit' => '1', 'uid' => (string)$staff445a]],
    ['qbo', ['qbo_disconnect' => '1']], ['qbo', ['qbo_sync' => '1']], ['qbo', ['qbo_since' => '1', 'since' => '2026-01-01']],
    ['sms', ['send_test' => '1']], ['sms', ['save_sms_options' => '1', 'include_location' => '1']],
    ['federation', ['test' => '1']],
    ['system_health', ['save_graph_expiry' => '1', 'graph_expires' => '2027-01-01']],
    // The steps that were on the short list until the review (SA-4): they change what clients, referrers or the public are shown, asked or charged.
    ['lists', ['save_lists' => 'privacy', 'roi_scopes' => 'V445A Unproved scope']],
    ['lists', ['save_lists' => 'times', 'auth_warn_pct' => '75']],
    ['custom_fields', ['save_field' => '1', 'field_id' => '0', 'label' => 'V445A synthetic field', 'type' => 'text', 'required' => '1', 'on_referral' => '1']],
    ['funding_agencies', ['save_agency' => '1', 'agency_id' => '0', 'name' => 'V445A Synthetic Agency', 'is_active' => '1']],
    ['pricing', ['save_pricing' => '1', 'personal_rate' => '1.00', 'free_below' => '0', 'youth_age' => '18', 'vr_conflict' => 'warn', 'ask' => 'self']],
    ['offices', ['save_office' => '1', 'office_id' => '0', 'name' => 'V445A Unproved Synthetic Office']],
    ['offices', ['save_office' => '1', 'office_id' => (string)$office445a, 'name' => 'V445A North Synthetic Office', 'time_zone' => 'America/New_York']],
    // And the ones that always were:
    ['admin', ['add_user' => '1', 'name' => 'V445A Refused Synthetic', 'email' => 'v445a-refused@example.invalid', 'group_id' => '1']],
    ['admin', ['set_group' => '1', 'uid' => (string)$staff445a, 'group_id' => '1']],
    ['admin', ['add_group' => '1', 'group_name' => 'V445A Refused', 'group_perms' => ['admin']]],
    ['admin', ['save_m365' => '1', 'm365_offboard' => '1']],
    ['users', ['reset_2fa' => '1', 'uid' => (string)$staff445a]],
    ['users', ['send_reset' => '1', 'uid' => (string)$staff445a]],
    ['users', ['send_invite' => '1', 'uid' => (string)$staff445a]],
    ['users', ['revoke_app' => '1', 'uid' => (string)$staff445a]],
    ['users', ['clear_lockout' => '1', 'uid' => (string)$staff445a]],
    ['users', ['clear_calfeed' => '1', 'uid' => (string)$staff445a]],
    ['users', ['device_signout' => '1', 'uid' => (string)$staff445a, 'device_id' => (string)$tokId445a($tokS445a)]],
    ['users', ['device_lost' => '1', 'uid' => (string)$staff445a, 'device_id' => (string)$tokId445a($tokS445a)]],
    ['users', ['delete_user' => '1', 'uid' => (string)$staff445a]],
    ['users', ['save_user' => '1', 'uid' => (string)$staff445a, 'name' => 'V445A Changed', 'email' => 'v445a-staff@example.invalid', 'role' => 'admin', 'weekly_hours' => '25', 'is_active' => '1']],
    ['federation', ['save' => '1', 'enabled' => '1']],
    ['federation', ['use_graph' => '1']],
    ['settings', ['save_group' => 'graph', 'graph_sender' => 'v445a@example.invalid']],
    ['settings', ['save_group' => 'updates', 'app_update_url' => 'github']],
    ['settings', ['save_group' => 'security', 'app_virus_scan' => 'off']],
    ['upgrade', ['run_upgrade' => '1', 'have_backup' => '1']],
    ['system_health', ['forget_keys' => '1', 'forget_confirm' => 'FORGET']],
    // A harmless step cannot carry a gated one in with it, and a step no page knows is gated too.
    ['admin', ['check_updates' => '1', 'add_user' => '1', 'name' => 'V445A Smuggled Synthetic', 'email' => 'v445a-smuggled@example.invalid', 'group_id' => '1']],
    ['settings', ['test_email' => '1', 'save_group' => 'signin', 'app_session_timeout_minutes' => '480']],
    ['system_health', ['check_backup' => '1', 'forget_keys' => '1', 'forget_confirm' => 'FORGET']],
    ['update', ['download' => '1', 'have_backup' => '1']],
    ['offices', ['v445a_step_nobody_wrote' => '1']],
];
$refusedProof445 = 0; $notRefused445 = [];
foreach ($needProof445 as $row445) {
    [$st, $d] = $save445a($row445[0], $row445[1], $row445[2] ?? []);
    if ($st === 403 && ($d['proof_required'] ?? false) === true) $refusedProof445++; else $notRefused445[] = $row445[0] . ':' . implode(',', array_keys($row445[1]));
}
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'install', 'confirm' => true, 'have_backup' => true, 'version' => '99.0.0']);
[$st2, $d2] = $req445a('POST', 'admin_update', ['step' => 'restore', 'confirm' => true]);
check($refusedProof445 === count($needProof445) && $st === 403 && $d['proof_required'] === true && $st2 === 403 && $d2['proof_required'] === true && $snap445() == $before445 && $tokId445a($tokS445a) > 0
    && (int)$db->query("SELECT (SELECT COUNT(*) FROM custom_fields WHERE label = 'V445A synthetic field') + (SELECT COUNT(*) FROM offices WHERE name = 'V445A Unproved Synthetic Office' OR time_zone = 'America/New_York')")->fetchColumn() === 0,
    'Proof of identity: every save outside the short list is refused without it (the AI endpoint, backup and mail addresses, text and QuickBooks details, report recipients, retention, templates, wording, lists and time limits, custom fields, funding agencies, pricing, an office\'s details, transfers, accounts, sign-in, upgrade, update), a harmless step cannot carry another in with it, and not one setting, account, template or audit entry changed' . ($notRefused445 ? ': ' . implode(' ', $notRefused445) : ''));
$refAudits445 = $audits445a('admin.proof_required');
check($refAudits445 >= 1 && $refAudits445 <= 10 && $audits445a('admin.proof_required', 'refused without a fresh proof of identity: ai: save_ai%(mobile)') === 1,
    'Proof of identity: a refusal is written to the audit log with the step refused, at most ten in ten minutes however many are tried');
$db->exec("DELETE FROM login_attempts");

/* ---- Installing an update is admin_update's alone (SA-5) ---- */
[$st5, $d5] = $save445a('update', ['install' => '1', 'have_backup' => '1']);
$prove445a($tokA445a);
[$st, $d] = $save445a('update', ['install' => '1', 'have_backup' => '1']);
[$st2, $d2] = $save445a('update', ['restore_previous' => '1']);
[$st3, $d3] = $save445a('update', ['download' => '1', 'install' => '1', 'have_backup' => '1']);
[$st4, $d4] = $req445a('GET', 'admin_proof_status');
$prove445a($tokA445a, false);
check($st === 409 && $d['ok'] === false && str_contains($d['error'], 'Software update') && str_contains($d['error'], 'Nothing was changed') && $st2 === 409 && str_contains($d2['error'], 'Software update') && $st3 === 409
    && $d4['proof']['proved'] === true && $st5 === 409 && !isset($d5['proof_required']) && $set445a('app_update_job') === null && $audits445a('update.apply') === 0 && $audits445a('update.restore') === 0 && $audits445a('update.download') === 0,
    'Software update: installing, or putting the previous files back, cannot be run as a plain save of the page (with or without proof): the answer points to Software update, nothing runs and no proof is used');

/* ---- Every step name in the 19 pages has been decided ---- */
require_once $root . '/public/inc/api_admin_policy.php';
// The names each page tests for with isset() or empty(), as reviewed for 4.45.0. A page that
// gains one fails here until it is added to this list AND either left proof-gated (the default)
// or put on the allowlist in inc/api_admin_policy.php on purpose.
$reviewed445 = [
    'settings' => ['remove_icon', 'save_group', 'save_icon', 'test_email'],
    'admin' => ['add_group', 'add_user', 'billing_private_rate', 'billing_private_threshold', 'check_updates', 'group_scoped', 'm365_offboard', 'save_billing', 'save_fiscal_year', 'save_m365', 'save_note_lock',
        'save_report_sending', 'save_retention', 'save_scheduled_reports', 'save_support_phone', 'set_group', 'set_hours', 'sr_business', 'sr_funder', 'sr_outcomes'],
    'users' => ['cancel_exit', 'clear_calfeed', 'clear_lockout', 'delete_user', 'device_lost', 'device_signout', 'is_active', 'office_id', 'request_exit', 'reset_2fa', 'revoke_app', 'save_user', 'send_invite', 'send_reset', 'transfer_caseload'],
    'offices' => ['save_office', 'set_active'], 'lists' => ['save_lists'], 'wording' => ['save_wording'], 'email_templates' => ['save_tpl'], 'referral_settings' => ['reset_form', 'save_form'],
    'custom_fields' => ['is_active', 'on_referral', 'required', 'save_field'], 'funding_agencies' => ['is_active', 'save_agency'], 'pricing' => ['save_pricing', 'sliding_on', 'vr_first'],
    'sms' => ['include_location', 'save_sms_options', 'send_test'],
    'ai' => ['ai_baa_confirmed', 'ai_enabled', 'ai_redact', 'clear_key', 'feat', 'recording_enabled', 'recording_spoken_notice', 'save_ai', 'speech_install'],
    'federation' => ['enabled', 'save', 'test', 'use_graph'], 'phone_apps' => ['download_kit', 'save_details'], 'qbo' => ['qbo_disconnect', 'qbo_since', 'qbo_sync'],
    'update' => ['download', 'have_backup', 'install', 'restore_previous'], 'upgrade' => ['have_backup', 'run_upgrade'], 'system_health' => ['check_backup', 'forget_keys', 'save_graph_expiry', 'test_email'],
];
$undecided445 = []; $open445 = [];
foreach ($ids445a as $s445) {
    $found445 = api_admin_page_tests($s445); sort($found445);
    // Any $_POST['name'] the page reads at all must be reachable only through a tested step.
    foreach (array_diff($found445, $reviewed445[$s445] ?? []) as $n445) $undecided445[] = "$s445:$n445";
    foreach (array_diff($reviewed445[$s445] ?? [], $found445) as $n445) $undecided445[] = "$s445:$n445 (gone)";
    $allow445 = API_ADMIN_NO_PROOF[$s445] ?? ['steps' => [], 'fields' => []];
    foreach ($found445 as $n445) {
        $free445 = !api_admin_post_needs_proof($s445, [$n445 => '1']);
        if ($free445 !== in_array($n445, $allow445['steps'], true)) $open445[] = "$s445:$n445";
        // With an allowed step, any name that is not on the page's list still asks for proof.
        foreach ($allow445['steps'] as $ok445) if (!in_array($n445, array_merge($allow445['steps'], $allow445['fields']), true) && !api_admin_post_needs_proof($s445, [$ok445 => '1', $n445 => '1'])) $open445[] = "$s445:$ok445+$n445";
    }
}
// Every name the policy lists is a name its page really tests for (a renamed step cannot leave a stale entry behind).
$policyNames445 = [];
foreach ([API_ADMIN_NO_PROOF, API_ADMIN_SINGLE_USE, API_ADMIN_DRAWS_RESULT] as $list445) foreach ($list445 as $s445 => $a445) {
    foreach (array_merge($a445['steps'] ?? $a445, $a445['fields'] ?? []) as $n445) if (!in_array($n445, $reviewed445[$s445] ?? [], true)) $policyNames445[] = "$s445:$n445";
}
$allowed445 = [];
foreach (API_ADMIN_NO_PROOF as $s445 => $a445) foreach ($a445['steps'] as $n445) $allowed445[] = "$s445:$n445";
sort($allowed445);
check($undecided445 === [] && $open445 === [] && count($reviewed445) === 19
    && $allowed445 === ['admin:check_updates', 'admin:save_fiscal_year', 'admin:set_hours', 'offices:set_active', 'settings:test_email', 'system_health:check_backup', 'system_health:test_email', 'update:download']
    && $policyNames445 === []
    && api_admin_post_needs_proof('users', ['anything' => '1']) && api_admin_post_needs_proof('no_such_page', ['save' => '1']) && api_admin_post_needs_proof('offices', ['name' => 'no step']),
    'Proof of identity: every posted name the nineteen pages test for is on the reviewed list, eight steps and no others are free of proof (none of them changes what a client, a referrer or the public is shown, asked or charged), and a name nobody decided is gated' . ($undecided445 || $open445 || $policyNames445 ? ': ' . implode(' ', array_merge($undecided445, $open445, $policyNames445)) : ''));

/* ---- The proof itself: password, then code, for the app that holds the proof id ---- */
[$st, $d] = $req445a('POST', 'admin_proof');
check($st === 422 && isset($d['errors']['password']), 'Proof of identity: with nothing sent, the password is asked for');
[$st, $d] = $req445a('POST', 'admin_proof', ['code' => totp_code($seed445a)]);
check($st === 422 && isset($d['errors']['password']), 'Proof of identity: a code alone, without the password first, proves nothing');
[$st, $d] = $req445a('POST', 'admin_proof', ['password' => 'V445a-wrong-pass']);
check($st === 422 && isset($d['errors']['password']) && !str_contains($allOut445a, $pw445a) && $audits445a('admin.proof_fail', 'wrong password (mobile)') === 1, 'Proof of identity: a wrong password is refused under the password field, and logged');
[$st, $d] = $req445a('POST', 'admin_proof', ['password' => $pw445a]);
check($st === 200 && $d['ok'] === true && $d['proved'] === false && $d['step'] === 'code_required' && $d['code_kind'] === 'authenticator' && !isset($d['proof_id']),
    'Proof of identity: the right password alone is not enough; the authenticator code is asked for next, and no proof id is given yet');
// The app may be locked for the trip to the authenticator or mail app and hold nothing: the
// status says the code is awaited (no secret, nothing unlocked), and the code step needs no id.
[$st, $d] = $req445a('GET', 'admin_proof_status');
[$st2, $d2] = $save445a('settings', ['save_group' => 'signin', 'app_session_timeout_minutes' => '20']);
[$st3, $d3] = $req445a('GET', 'admin_proof_status', [], [], $tokA2445a);
check($d['proof']['proved'] === false && $d['proof']['code_waiting'] === true && $d['proof']['code_seconds_left'] > 590 && $d['proof']['code_seconds_left'] <= 600 && $st2 === 403
    && $d3['proof']['code_waiting'] === false && $d3['proof']['code_seconds_left'] === 0 && !str_contains(json_encode($d), 'hash'),
    'Proof of identity: between the password and the code nothing is unlocked; the status says a code is awaited, and for how long, to this app session only');
$wrong445 = totp_code($seed445a) === '000000' ? '111111' : '000000';
[$st, $d] = $req445a('POST', 'admin_proof', ['code' => $wrong445]);
check($st === 422 && isset($d['errors']['code']) && $d['tries_left'] === 4 && $audits445a('admin.proof_fail', 'wrong confirmation code (1 of 5 in 15 minutes) (mobile)') === 1,
    'Proof of identity: a wrong code is refused under the code field, uses one of five tries, and is logged');
[$st0, $d0] = $req445a('POST', 'admin_proof', ['code' => totp_code($seed445a)], [], $tokA2445a);
[$st, $d] = $req445a('POST', 'admin_proof', ['code' => totp_code($seed445a)]);
$step445 = (string)($d['proof_id'] ?? '');
check($st0 === 422 && isset($d0['errors']['password']) && $st === 200 && $d['proved'] === true && preg_match('/^[a-f0-9]{64}$/', $step445) === 1 && $d['proof']['proved'] === true && $d['proof']['seconds_left'] > 590
    && $d['proof']['code_waiting'] === false && $audits445a('admin.proof', '%password and authenticator code) (mobile)') === 1,
    'Proof of identity: the password and then the code prove it for ten minutes on the phone that gave the password (not another), the proof id is given now, and that is logged');
[$st, $d] = $req445a('POST', 'admin_proof', ['code' => totp_code($seed445a)]);
check($st === 422 && isset($d['errors']['password']), 'Proof of identity: once proved, a code alone gives no second proof id: the password is asked for again');
$state445 = (string)$set445a('admin_proof_' . $tokId445a($tokA445a));
check(!str_contains($state445, $pw445a) && !str_contains($state445, $seed445a) && !str_contains($state445, 'code_hash') && !str_contains($state445, $step445) && str_contains($state445, hash('sha256', $step445)),
    'Proof of identity: what the server keeps is a time, a method and the hash of the proof id: no password, no code, no proof id');
$pid445a = '';
[$st, $d] = $save445a('settings', ['save_group' => 'meetings', 'meet_zoom_client_id' => 'v445a-rider']);
[$st2, $d2] = $req445a('GET', 'admin_proof_status');
[$st3, $d3] = $save445a('settings', ['save_group' => 'meetings', 'meet_zoom_client_id' => 'v445a-rider'], [], null, ['proof_id' => str_repeat('0', 64)]);
check($st === 403 && $d['proof_required'] === true && $d2['proof']['proved'] === false && $d2['proof']['seconds_left'] === 0 && $st3 === 403 && $set445a('cfg.meet.zoom_client_id') !== 'v445a-rider',
    'Proof of identity: a proved session cannot be used by someone holding only its token: without the proof id (or with a wrong one) a save is refused and the status says not proved');
[$st, $d] = $save445a('settings', ['save_group' => 'meetings', 'meet_zoom_client_id' => 'v445a-body'], [], null, ['proof_id' => $step445]);
$pid445a = $step445;
[$st2, $d2] = $save445a('settings', ['save_group' => 'meetings', 'meet_zoom_client_id' => 'v445a-header']);
[$st3, $d3] = $save445a('settings', ['save_group' => 'meetings', 'meet_zoom_client_id' => 'v445a-other-phone'], [], $tokA2445a);
check($st === 200 && $st2 === 200 && $set445a('cfg.meet.zoom_client_id') === 'v445a-header' && $d2['proof']['proved'] === true && $st3 === 403 && $d3['proof_required'] === true,
    'Proof of identity: the proof id is accepted in the body or the X-Admin-Proof header, a save that is not single-use leaves the ten minutes running, and another phone on the same account (even with the id) is not unlocked');
[$st, $d] = $save445a('settings', ['save_group' => 'signin', 'app_session_timeout_minutes' => '2']);
[$st2, $d2] = $save445a('settings', ['save_group' => 'signin', 'app_session_timeout_minutes' => '20']);
[$st3, $d3] = $save445a('settings', ['save_group' => 'signin', 'app_session_timeout_minutes' => '25']);
check($st === 422 && isset($d['errors']['app_session_timeout_minutes']) && $d['proof']['proved'] === true && $st2 === 200 && $d2['ok'] === true && $d2['proof']['proved'] === false
    && $set445a('cfg.app.session_timeout_minutes') === '20' && $st3 === 403 && $d3['proof_required'] === true,
    'Proof of identity: with it the page\'s own limits still apply (2 idle minutes is refused, and uses nothing); a sign-in setting that is saved uses the proof up, so the next one asks again');
$prove445a($tokA445a);
$exp445 = json_decode((string)$set445a('admin_proof_' . $tokId445a($tokA445a)), true);
$db->prepare('UPDATE settings SET value = ? WHERE name = ?')->execute([json_encode(['until' => time() - 1] + $exp445), 'admin_proof_' . $tokId445a($tokA445a)]);
[$st, $d] = $save445a('settings', ['save_group' => 'signin', 'app_session_timeout_minutes' => '30']);
check($st === 403 && $d['proof_required'] === true, 'Proof of identity: after ten minutes it has to be given again');
$db->exec("DELETE FROM login_attempts");

/* ---- Guessing the code ---- */
$prove445a($tokA445a, false);
$failsBefore445 = $audits445a('admin.proof_fail', 'wrong confirmation code%');
$guesses445 = [];
// The reviewed attack: the right password sent again with each guess, to start the count afresh.
for ($i = 0; $i < 7; $i++) { [$st, $d] = $req445a('POST', 'admin_proof', ['password' => $pw445a, 'code' => $wrong445]); $guesses445[] = $st . ':' . ($d['tries_left'] ?? '-'); }
[$st, $d] = $req445a('POST', 'admin_proof', ['password' => $pw445a, 'code' => totp_code($seed445a)]);
[$st2, $d2] = $req445a('POST', 'admin_proof', ['password' => $pw445a], [], $tokA2445a);
check($guesses445 === ['422:4', '422:3', '422:2', '422:1', '422:0', '429:-', '429:-'] && $st === 429 && !isset($d['proof_id']) && str_contains($d['error'], 'Too many incorrect codes') && $st2 === 429
    && $audits445a('admin.proof_fail', 'wrong confirmation code%') - $failsBefore445 === 5 && $audits445a('admin.proof_locked') === 1 && $audits445a('admin.proof') === 1,
    'Guessing the code: sending the password again with each guess does not start the count afresh; after five wrong codes in 15 minutes the account\'s proof is locked on every phone, even for the right code, and each wrong code and the lock are logged');
$db->exec("DELETE FROM login_attempts");
// Thirty at once get five looks at the code between them, not more.
$par445 = [];
putenv('CMS_TEST_INPUT=' . json_encode(['password' => $pw445a, 'code' => $wrong445]));
for ($i = 0; $i < 12; $i++) $par445[] = proc_open([PHP_BINARY, '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v445a_req.php', json_encode(['action' => 'admin_proof']), 'POST', '4.45.0 (80)', $tokA445a, ''], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp445[$i]);
$looked445 = 0;
foreach ($par445 as $i => $pr445) { $o445 = stream_get_contents($pp445[$i][1]); fclose($pp445[$i][1]); fclose($pp445[$i][2]); proc_close($pr445); if (str_contains($o445, 'tries_left')) $looked445++; }
check($looked445 >= 1 && $looked445 <= 5 && (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE email = 'admin-proof-code:1' AND success = 0")->fetchColumn() <= 5,
    'Guessing the code: of twelve guesses sent at the same moment at most five are looked at');
$db->exec("DELETE FROM login_attempts");
// admin_proof has its own limit, and counts toward the general one. Both are counted for the app
// session (this phone), so a copied token that floods them does not shut the administrator's
// other devices out (SA-9); a request that sends nothing to check uses none of the thirty tries.
$ins445 = $db->prepare("INSERT INTO login_attempts (ip, email, success) VALUES ('127.0.0.1', ?, 1)");
$proofKey445 = 'admin-proof:1:' . $tokId445a($tokA445a); $apiKey445 = 'admin-api-1-' . $tokId445a($tokA445a);
$prove445a($tokA445a, false);   // (no code is awaited: the guesses above may have left one)
for ($i = 0; $i < 3; $i++) [$st0, $d0] = $req445a('POST', 'admin_proof');
$emptyTries445 = (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE email LIKE 'admin-proof:%'")->fetchColumn();
[$st0, $d0] = $req445a('POST', 'admin_proof', ['password' => 'V445a-not-the-password']);
$oneTry445 = (int)$db->query('SELECT COUNT(*) FROM login_attempts WHERE email = ' . $db->quote($proofKey445))->fetchColumn();
$db->exec("DELETE FROM login_attempts");
for ($i = 0; $i < 30; $i++) $ins445->execute([$proofKey445]);
[$st, $d] = $req445a('POST', 'admin_proof', ['password' => $pw445a]);
[$st4, $d4] = $req445a('POST', 'admin_proof', ['password' => $pw445a], [], $tokA2445a);
[$st5, $d5] = $req445a('POST', 'admin_proof');
$db->exec("DELETE FROM login_attempts");
for ($i = 0; $i < 300; $i++) $ins445->execute([$apiKey445]);
[$st2, $d2] = $req445a('GET', 'admin_proof_status');
[$st3, $d3] = $req445a('POST', 'admin_proof', ['password' => $pw445a]);
[$st6, $d6] = $req445a('GET', 'admin_proof_status', [], [], $tokA2445a);
$db->exec("DELETE FROM login_attempts");
$prove445a($tokA2445a, false);
check($st === 429 && str_contains($d['error'], 'from this device') && $st2 === 429 && $st3 === 429, 'Guessing the code: admin_proof is limited to thirty tries in ten minutes, and it and admin_proof_status count toward the general limit like every other administration request');
check($emptyTries445 === 0 && $oneTry445 === 1 && $st5 === 422 && isset($d5['errors']['password']) && $st4 === 200 && $d4['step'] === 'code_required' && $st6 === 200,
    'Limits: the thirty tries and the general limit are counted for one app session, so using them up on one phone leaves the administrator\'s other phone working; a request with nothing to check is asked for the password and uses no try');

/* ---- An account without an authenticator app gets its code by email ---- */
$db->exec('UPDATE users SET totp_enabled = 0, totp_secret = NULL WHERE id = 1');
[$st, $d] = $req445a('POST', 'admin_proof', ['password' => $pw445a]);
$mailKey445 = 'admin_proof_' . $tokId445a($tokA445a);
$mail445 = json_decode((string)$set445a($mailKey445), true);
check($st === 200 && $d['step'] === 'code_required' && $d['code_kind'] === 'email' && $d['email_sent'] === true && is_string($mail445['code_hash'] ?? null) && !preg_match('/"\d{6}"/', json_encode($d)) && !isset($d['proof_id']),
    'Proof of identity: without an authenticator app a code is emailed, kept only as a hash, and never in the answer');
// The password and the emailed code in one request: the code already sent still stands.
[$st, $d] = $req445a('POST', 'admin_proof', ['password' => $pw445a, 'code' => '000001']);
$mail445b = json_decode((string)$set445a($mailKey445), true);
check($st === 422 && isset($d['errors']['code']) && $d['tries_left'] === 4 && ($mail445b['code_hash'] ?? '') === $mail445['code_hash'],
    'Proof of identity: the password and a wrong emailed code together are a wrong code; the code that was sent is kept, not thrown away');
$db->prepare('UPDATE settings SET value = ? WHERE name = ?')->execute([json_encode(['code_hash' => password_hash('246813', PASSWORD_DEFAULT)] + $mail445b), $mailKey445]);
[$st, $d] = $req445a('POST', 'admin_proof', ['password' => $pw445a, 'code' => '246813']);
check($st === 200 && $d['proved'] === true && isset($d['proof_id']) && $audits445a('admin.proof', '%password and emailed code) (mobile)') === 1,
    'Proof of identity: the password and the right emailed code together prove it');
// Emailed codes: twelve an hour (each proves one thing once, so five stopped real work), sent only
// after the right password; the refusal says when the next can be sent; wrong codes keep their own limit.
$db->exec("DELETE FROM login_attempts");
$prove445a($tokA445a, false);
$insMail445 = $db->prepare("INSERT INTO login_attempts (ip, email, success, attempted_at) VALUES ('', 'admin-proof-mail-1', 1, DATE_SUB(NOW(), INTERVAL ? MINUTE))");
for ($i = 0; $i < 11; $i++) $insMail445->execute([55 - $i * 5]);
[$st0, $d0] = $req445a('POST', 'admin_proof', ['password' => 'V445a-not-the-password']);
$afterWrong445 = (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE email = 'admin-proof-mail-1'")->fetchColumn();
[$st, $d] = $req445a('POST', 'admin_proof', ['password' => $pw445a]);                      // the twelfth of the hour is sent
$twelfth445 = json_decode((string)$set445a($mailKey445), true);
[$st2, $d2] = $req445a('POST', 'admin_proof', ['password' => $pw445a, 'resend' => true]);   // the thirteenth is not: the twelfth still stands
$kept445 = json_decode((string)$set445a($mailKey445), true);
$db->prepare('UPDATE settings SET value = ? WHERE name = ?')->execute([json_encode(['code_until' => time() - 5] + $kept445), $mailKey445]);
[$st4, $d4] = $req445a('POST', 'admin_proof', ['password' => $pw445a]);                     // and once that code has run out there is nothing to enter: refused, with when
$db->prepare('UPDATE settings SET value = ? WHERE name = ?')->execute([json_encode(['code_hash' => password_hash('135790', PASSWORD_DEFAULT), 'code_until' => time() + 300] + $kept445), $mailKey445]);
[$st3, $d3] = $req445a('POST', 'admin_proof', ['password' => $pw445a, 'code' => '135790']); // the code already sent proves it
$most445 = '12 confirmation codes were emailed to you in the last hour, which is the most allowed\. ';
$next445 = 'The next one can be sent in about [45] minutes, at \d{1,2}:\d\d [ap]m\.';
check($st0 === 422 && $afterWrong445 === 11 && $st === 200 && $d['email_sent'] === true && is_string($twelfth445['code_hash'] ?? null)
    && $st2 === 200 && $d2['ok'] === true && $d2['proved'] === false && $d2['step'] === 'code_required' && $d2['code_kind'] === 'email' && $d2['email_sent'] === false && !isset($d2['proof_id'])
    && $d2['code_expires_minutes'] >= 1 && $d2['code_expires_minutes'] <= 30 && $d2['retry_after_seconds'] > 200 && $d2['retry_after_seconds'] <= 300
    && preg_match('/^' . $most445 . 'No new code was sent: enter the 6-digit code from the last email, which still works\. ' . $next445 . '$/', $d2['message']) === 1
    && ($kept445['code_hash'] ?? '') === $twelfth445['code_hash'] && ($kept445['code_until'] ?? 0) === $twelfth445['code_until']
    && $st4 === 429 && $d4['ok'] === false && !isset($d4['proof_id']) && $d4['retry_after_seconds'] > 200 && preg_match('/^' . $most445 . $next445 . ' Nothing was changed\.$/', $d4['error']) === 1
    && (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE email = 'admin-proof-mail-1'")->fetchColumn() === 12
    && $st3 === 200 && $d3['proved'] === true && str_contains($apiSrc445a, 'const API_ADMIN_MAIL_CODES_PER_HOUR = 12;') && str_contains($apiSrc445a, 'const API_ADMIN_CODE_TRIES = 5;'),
    'Emailed codes: twelve can be sent in an hour and never before the right password; after that no new one is sent, the answer says when the next can be, the code already emailed is kept and still proves it (and when it has run out the request is refused with the same time), and wrong codes keep their own limit of five');
// The website's own page, for the administrator as signed in now (this file changed the password).
$webPage445 = function (string $name, array $query = [], ?array $post = null) use ($db, $renderPage, $tmp): array {
    putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    try { [$code, $out, $err] = $renderPage($name, $query, $post); } finally { putenv('CMS_TEST_SESSION_ADD'); }
    return [$code, $out, $err, implode('', array_map(fn($f) => (string)file_get_contents($f), glob($tmp . '/sess_*') ?: []))];
};
/* ---- (round 2, S2-1) An emailed code works for exactly as long as its email and the reply say ---- */
$db->exec("DELETE FROM login_attempts");
$prove445a($tokA445a, false);
$mailFile445 = $tmp . '/v445a_mail.txt';
file_put_contents($tmp . '/v445a_sendmail.sh', "#!/bin/sh\ncat > " . escapeshellarg($mailFile445) . "\n");
chmod($tmp . '/v445a_sendmail.sh', 0700);
// admin_proof with the email it sends kept to read: [status, answer, the email as it was handed to the mailer].
$proofMail445 = function (array $body, string $sendmail = '') use ($tmp, $noSecret, $tokA445a, $mailFile445): array {
    @unlink($mailFile445);
    putenv('CMS_TEST_INPUT=' . json_encode($body === [] ? new stdClass() : $body));
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'sendmail_path=' . ($sendmail !== '' ? $sendmail : $tmp . '/v445a_sendmail.sh'), $tmp . '/v445a_req.php', json_encode(['action' => 'admin_proof']), 'POST', '4.45.0 (80)', $tokA445a, ''], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]); $err = (string)stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    $noSecret('api.php admin_proof', $out . $err);
    // (PHP's own warning that the mailer failed is expected when the test makes it fail.)
    if (preg_match('/(Warning|Notice|Deprecated|Fatal error):/', $sendmail !== '' ? (string)preg_replace('/^.*Warning:\s+mail\(\): Sendmail exited with non-zero exit code.*$/m', '', $err) : $err)) throw new RuntimeException("POST admin_proof wrote a PHP message: $err");
    $d = json_decode($out, true);
    if (!is_array($d)) throw new RuntimeException("POST admin_proof: $err $out");
    return [preg_match('/V445ASTATUS:(\d+)/', $err, $m) ? (int)$m[1] : 0, $d, is_file($mailFile445) ? (string)file_get_contents($mailFile445) : ''];
};
$mailedCode445 = fn(string $mail): string => preg_match('/^\s{4}(\d{6})\s*$/m', $mail, $m) ? $m[1] : '';
$codeTries445 = fn(): int => (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE email = 'admin-proof-code:1'")->fetchColumn();
$otp445 = $db->prepare("INSERT INTO settings (name, value) VALUES ('cfg.app.otp_expiry_minutes', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
// "Sign-in codes last 30 minutes" on this site; the password step waits ten minutes for its code.
$otp445->execute(['30']);
$t445 = time();
[$st, $d, $mail1445] = $proofMail445(['password' => $pw445a]);
$first445 = json_decode((string)$set445a($mailKey445), true);
$code1445 = $mailedCode445($mail1445);
check($st === 200 && $d['email_sent'] === true && $d['code_expires_minutes'] === 10 && str_contains($mail1445, "It expires in 10 minutes.") && !str_contains($mail1445, '30 minutes') && strlen($code1445) === 6
    && $first445['code_until'] >= $t445 + 600 && $first445['code_until'] <= time() + 600 && $first445['pw_until'] === $first445['code_until'] && !str_contains(json_encode($d), $code1445),
    'Emailed code: with sign-in codes set to 30 minutes, the email and the answer both say 10 minutes, which is how long the code step takes it (one lifetime; it used to be promised for 30 and refused after 10)');
// The password step again (the person asks for another code): a second code is emailed, and the
// first one, still inside the ten minutes its email gave, is accepted and is not a wrong try.
[$st, $d, $mail2445] = $proofMail445(['password' => $pw445a]);
$second445 = json_decode((string)$set445a($mailKey445), true);
$code2445 = $mailedCode445($mail2445);
[$st2, $d2] = $proofMail445(['code' => $code1445]);
check($st === 200 && $d['email_sent'] === true && strlen($code2445) === 6 && count($second445['code_earlier'] ?? []) === 1 && $second445['code_earlier'][0][0] === $first445['code_hash'] && $second445['code_earlier'][0][1] === $first445['code_until']
    && $st2 === 200 && $d2['proved'] === true && isset($d2['proof_id']) && $codeTries445() === 0 && !isset(json_decode((string)$set445a($mailKey445), true)['code_hash']),
    'Emailed code: asking for another code does not turn the first one into a wrong try; it is accepted until the time its own email gave, counts no wrong code, and once a code has proved it no emailed code is left to use');
// And no longer than that: a code whose time has passed is a wrong code, whatever the setting says.
$prove445a($tokA445a, false);
[$st, $d, $mail3445] = $proofMail445(['password' => $pw445a, 'resend' => true]);
$third445 = json_decode((string)$set445a($mailKey445), true);
$db->prepare('UPDATE settings SET value = ? WHERE name = ?')->execute([json_encode(['code_until' => time() - 1] + $third445), $mailKey445]);
[$st2, $d2] = $proofMail445(['code' => $mailedCode445($mail3445)]);
check($st === 200 && $st2 === 422 && isset($d2['errors']['code']) && $d2['tries_left'] === 4 && $codeTries445() === 1, 'Emailed code: after the time its email gave, the code is refused as a wrong code');
// A shorter setting is kept as it is; and when the email cannot be sent, an earlier code still
// stands for the time its own email gave (with the password again).
$db->exec("DELETE FROM login_attempts");
$prove445a($tokA445a, false);
$otp445->execute(['3']);
$t445 = time();
[$st, $d, $mail4445] = $proofMail445(['password' => $pw445a]);
$fourth445 = json_decode((string)$set445a($mailKey445), true);
[$st2, $d2, $mail5445] = $proofMail445(['password' => $pw445a], '/usr/bin/false');
$afterFail445 = json_decode((string)$set445a($mailKey445), true);
[$st3, $d3] = $proofMail445(['code' => $mailedCode445($mail4445)]);
[$st4, $d4] = $proofMail445(['password' => $pw445a, 'code' => $mailedCode445($mail4445)]);
$db->exec("DELETE FROM settings WHERE name = 'cfg.app.otp_expiry_minutes'");
check($st === 200 && $d['code_expires_minutes'] === 3 && str_contains($mail4445, 'It expires in 3 minutes.') && $fourth445['code_until'] >= $t445 + 180 && $fourth445['code_until'] <= time() + 180
    && $st2 === 502 && $d2['ok'] === false && !isset($afterFail445['pw_until']) && ($afterFail445['code_hash'] ?? '') === $fourth445['code_hash'] && !isset($afterFail445['code_earlier'])
    && $st3 === 422 && isset($d3['errors']['password']) && $codeTries445() === 0 && $st4 === 200 && $d4['proved'] === true
    && substr_count($apiSrc445a, "cfg('otp_expiry_minutes')") === 1 && str_contains($apiSrc445a, '$minutes = api_admin_code_minutes();'),
    'Emailed code: a setting under ten minutes is the lifetime as it is (3 minutes said, 3 enforced); a code that could not be emailed is forgotten and undoes the password step, while the code from the earlier email still proves it with the password; the lifetime is decided in one place');
$db->exec("DELETE FROM login_attempts");
$prove445a($tokA445a, false);

/* ---- (round 2, older) The password re-check counts a try before it tests it ---- */
// Eight wrong passwords sent at the same moment: at most five are tested. (They used to be counted,
// tested and only then recorded, so all eight could be tested.)
file_put_contents($tmp . '/v445a_reauth.php', '<?php require ' . var_export($tmp . '/core.php', true) . '; while (microtime(true) < (float)$argv[3]) usleep(500); echo reauth_password((int)$argv[1], $argv[2]);');
$reKey445 = 'reauth:v445a-staff@example.invalid';
$burst445 = function (int $n, string $password) use ($tmp, $staff445a): array {
    $at = sprintf('%.4F', microtime(true) + 1.5);
    $procs = []; $pipes = []; $out = [];
    for ($i = 0; $i < $n; $i++) $procs[] = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $tmp . '/v445a_reauth.php', (string)$staff445a, $password, $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    foreach ($procs as $i => $pr) {
        $o = trim((string)stream_get_contents($pipes[$i][1])); $e = (string)stream_get_contents($pipes[$i][2]); fclose($pipes[$i][1]); fclose($pipes[$i][2]); proc_close($pr);
        if ($e !== '') throw new RuntimeException('reauth_password wrote: ' . $e);
        $out[] = $o;
    }
    sort($out);
    return array_count_values($out);
};
$reRows445 = fn(): int => (int)$db->query('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND email = ' . $db->quote($reKey445))->fetchColumn();
$wrongBurst445 = $burst445(8, 'V445a-not-the-password');
$tested445 = ($wrongBurst445['wrong'] ?? 0) + ($wrongBurst445['lockout'] ?? 0);
$rowsBurst445 = $reRows445();
$db->exec("DELETE FROM login_attempts");
$rightBurst445 = $burst445(4, $pw445a);
$rowsRight445 = $reRows445();
$db->exec("DELETE FROM login_attempts");
check(array_sum($wrongBurst445) === 8 && array_diff(array_keys($wrongBurst445), ['wrong', 'lockout', 'locked']) === [] && $tested445 <= 5 && $rowsBurst445 === $tested445
    && $rowsRight445 === 0 && $rightBurst445 === ['ok' => 4],
    'Password re-check: of eight wrong passwords sent at the same moment at most five are tested, and only those are kept as failures; four right passwords sent together all pass and leave no failure behind: ' . json_encode($wrongBurst445) . ' ' . json_encode($rightBurst445));

$db->prepare('UPDATE users SET totp_enabled = 1, totp_secret = ? WHERE id = 1')->execute([$seed445a]);
$db->exec("DELETE FROM login_attempts");
// Wrong codes here are not sign-in failures of everyone at the same address (SA-8): they have their
// own limit, and thirty-one of them leave the address able to sign in; thirty-one wrong passwords do not.
$insFail445 = $db->prepare("INSERT INTO login_attempts (ip, email, success) VALUES ('', ?, 0)");
for ($i = 0; $i < 31; $i++) $insFail445->execute(['admin-proof-code:' . (900 + $i)]);
[$st, $d] = $req445a('POST', 'login', ['email' => 'v445a-nobody@example.invalid', 'password' => 'V445a-not-a-password']);
$db->exec("DELETE FROM login_attempts");
for ($i = 0; $i < 31; $i++) $insFail445->execute(['login:v445a-other-' . $i . '@example.invalid']);
[$st2, $d2] = $req445a('POST', 'login', ['email' => 'v445a-nobody@example.invalid', 'password' => 'V445a-not-a-password']);
$db->exec("DELETE FROM login_attempts");
$byIp445 = "AND email NOT LIKE 'verify:%' AND email NOT LIKE 'admin-proof-code:%' AND";
check($st !== 429 && !str_contains((string)($d['error'] ?? ''), 'Too many') && $st2 === 429
    && str_contains((string)file_get_contents($root . '/public/api.php'), $byIp445) && str_contains((string)file_get_contents($root . '/public/login.php'), $byIp445),
    'Sign-in: wrong confirmation codes in the apps\' administration do not use up the sign-in attempts of everyone at the same address (in the app and on the website), which wrong passwords still do');

/* ---- A Microsoft sign-in as proof: this account's, unused, and with a recent auth_time ---- */
[$st, $d] = $req445a('POST', 'admin_proof', ['microsoft_code' => str_repeat('c', 64), 'code_verifier' => str_repeat('v', 43)]);
check($st === 403 && $d['ok'] === false && !isset($d['proved']), 'Proof of identity: a Microsoft sign-in code this server did not make proves nothing');
$db->exec("INSERT INTO settings (name, value) VALUES ('entra_enabled', '1'), ('entra_tenant_id', '11111111-2222-3333-4444-555555555555'), ('entra_client_id', '66666666-7777-8888-9999-000000000000') ON DUPLICATE KEY UPDATE value = VALUES(value)");
$oid445 = (string)$db->query('SELECT entra_oid FROM users WHERE id = 1')->fetchColumn();
$db->exec("UPDATE users SET entra_oid = 'v445a-synthetic-oid' WHERE id = 1");
$ver445 = str_repeat('v', 43);
$ms445 = function (?string $mark, int $uid = 1, string $oid = 'v445a-synthetic-oid') use ($db, $ver445): string {
    $c = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO api_sso_codes (code_hash, challenge, user_id, entra_oid, message, expires_at) VALUES (?,?,?,?,?, DATE_ADD(NOW(), INTERVAL 2 MINUTE))')->execute([hash('sha256', $c), sso_pkce_challenge($ver445), $uid, $oid, $mark]);
    return $c;
};
[$st, $d] = $req445a('POST', 'admin_proof', ['microsoft_code' => $ms445(null), 'code_verifier' => $ver445]);
[$st2, $d2] = $req445a('POST', 'admin_proof', ['microsoft_code' => $ms445('auth_time_ok', $staff445a, 'v445a-other-oid'), 'code_verifier' => $ver445]);
$good445 = $ms445('auth_time_ok');
[$st3, $d3] = $req445a('POST', 'admin_proof', ['microsoft_code' => $good445, 'code_verifier' => $ver445]);
[$st4, $d4] = $req445a('POST', 'admin_proof', ['microsoft_code' => $good445, 'code_verifier' => $ver445]);
$sec445src = (string)file_get_contents($root . '/public/inc/security.php'); $sso445src = (string)file_get_contents($root . '/public/sso.php');
check($st === 403 && str_contains($d['error'], 'did not confirm that you just entered your password') && !isset($d['proof_id']) && $audits445a('admin.proof_fail', 'Microsoft did not confirm a new password entry%') === 1
    && $st2 === 403 && str_contains($d2['error'], 'not for the account') && $st3 === 200 && $d3['proved'] === true && isset($d3['proof_id']) && $audits445a('admin.proof', '%(Microsoft sign-in) (mobile)') === 1 && $st4 === 403
    && SSO_APP_FRESH_MARK === 'auth_time_ok' && str_contains($sec445src, "(!empty(\$app['fresh']) ? SSO_APP_FRESH_MARK : null)")
    && str_contains($sso445src, "\$ssoAppFresh = \$ssoApp !== null && isset(\$claims['auth_time']) && sso_fresh_auth_ok(\$claims, (int)\$ssoApp['at']);") && str_contains($sso445src, "'fresh' => \$ssoAppFresh]") && str_contains($sso445src, "\$pendApp['fresh'] = !empty(\$pend['fresh']);"),
    'Proof of identity: a Microsoft sign-in proves it only when Microsoft said the password was just entered (auth_time; a code from a sign-in without the claim is refused and logged), only for this account, and once');
$db->prepare('UPDATE users SET entra_oid = ? WHERE id = 1')->execute([$oid445 !== '' ? $oid445 : null]);
$db->exec("DELETE FROM settings WHERE name IN ('entra_enabled', 'entra_tenant_id', 'entra_client_id')");
$db->exec("DELETE FROM login_attempts");

/* ---- With proof: the page's own rules, the guards against locking everyone out, the audit ---- */
$prove445a($tokA445a);
[$st, $d] = $save445a('admin', ['add_user' => '1', 'name' => '', 'email' => 'nope', 'group_id' => '1']);
check($st === 422 && isset($d['errors']['nu_name'], $d['errors']['nu_email']) && (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === $usersBefore445 && $d['proof']['proved'] === true,
    'Team: adding someone with no name and a bad email is refused under the form\'s own field ids');
[$st, $d] = $save445a('admin', ['add_user' => '1', 'name' => 'V445A Added Synthetic', 'email' => 'v445a-added@example.invalid', 'group_id' => '1', 'role' => 'instructor']);
[$st2, $d2] = $save445a('admin', ['add_user' => '1', 'name' => 'V445A Second Synthetic', 'email' => 'v445a-second@example.invalid', 'group_id' => '1', 'role' => 'instructor']);
check($st === 200 && str_contains($d['message'], 'V445A Added Synthetic') && $audits445a('user.create', 'V445A Added Synthetic%(mobile)') === 1 && $d['proof']['proved'] === false
    && $st2 === 403 && $d2['proof_required'] === true && $audits445a('user.create') === 1,
    'Team: with proof, a new account is made by the website\'s own code, the message names the person and the audit entry is marked; that one account used the proof up, so a second needs a new one');
$prove445a($tokA445a);
$self445 = ['save_user' => '1', 'uid' => '1', 'name' => (string)$db->query('SELECT name FROM users WHERE id=1')->fetchColumn(), 'email' => (string)$db->query('SELECT email FROM users WHERE id=1')->fetchColumn(), 'role' => 'instructor', 'group_id' => '', 'weekly_hours' => '25', 'is_active' => '1'];
[$st, $d] = $save445a('users', $self445, ['id' => '1']);
[$st2, $d2] = $save445a('users', ['is_active' => null] + $self445 + ['role' => 'admin'], ['id' => '1']);
check($st === 422 && str_contains($d['error'], 'cannot deactivate or demote your own account') && $st2 === 422 && $db->query('SELECT CONCAT(role, is_active) FROM users WHERE id = 1')->fetchColumn() === 'admin1',
    'Lock-out guard: an administrator cannot demote or switch off their own account from the app, exactly as on the website');
[$st, $d] = $save445a('users', ['reset_2fa' => '1', 'uid' => (string)$staff445a]);
check($st === 200 && str_contains($d['message'], 'V445A Staff Synthetic') && $audits445a('user.reset_2fa', '%(mobile)') === 1 && $tokId445a($tokS445a) === 0 && $d['proof']['proved'] === false,
    'Team: resetting someone\'s sign-in methods names them, is logged, signs their phones out, and uses the proof up');
[$st, $d] = $req445a('GET', 'admin_sections', [], [], $tokS445a);
check($st === 401, 'Team: the phone that was signed out is no longer accepted');

/* ---- A save the page did not act on is never "Done" (SA-3) ---- */
$prove445a($tokA445a);
$tpl445 = $db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
$nothing445 = [];
foreach ([
    ['email_templates', ['save_tpl' => '1', 'subject' => 'V445A not saved', 'body' => 'V445A {code}']],          // without the key in the form's address
    ['settings', ['save_group' => 'v445a-no-such-group', 'brand_name' => 'V445A Not Saved']],
    ['lists', ['save_lists' => 'v445a-no-such-list']],
    ['users', ['v445a_step_nobody_wrote' => '1', 'uid' => (string)$staff445a, 'name' => 'V445A Not Saved']],
    ['offices', ['v445a_step_nobody_wrote' => '1']],
] as [$s445, $p445]) {
    [$st, $d] = $save445a($s445, $p445);
    $nothing445[] = $st === 422 && $d['ok'] === false && $d['error'] === 'Nothing was changed: the page did not act on what was sent. Open the section again and try once more, or use the website.'
        && !isset($d['message']) && $d['proof']['proved'] === true && array_key_exists('next', $d) && (array)$d['errors'] === [] ? 'refused' : "$s445 $st " . json_encode($d['message'] ?? $d['error'] ?? null);
}
check(array_unique($nothing445) === ['refused'] && (int)$db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn() === (int)$tpl445 && $set445a('cfg.brand.name') !== 'V445A Not Saved'
    && !str_contains($apiSrc445a, "'Done.'") && (int)$db->query("SELECT COUNT(*) FROM users WHERE name = 'V445A Not Saved'")->fetchColumn() === 0,
    'Saving: a form the page did not act on (a step or group it does not have, a form sent without the part of its address that names what to change) is refused in plain words, never answered "Done", and a single-use proof is not spent on it: ' . implode('; ', array_unique($nothing445)));
[$st, $d] = $save445a('users', ['save_user' => '1', 'uid' => (string)$staff445a, 'name' => 'V445A Staff Synthetic', 'email' => 'v445a-staff@example.invalid', 'role' => 'instructor', 'weekly_hours' => '20', 'is_active' => '1']);
check($st === 200 && $d['ok'] === true && $d['message'] !== '' && $d['proof']['proved'] === false, 'Saving: the same proof is then used up by the step that did run (a person\'s account saved, with the page\'s own message)');

/* ---- Secrets go in and never come out ---- */
$prove445a($tokA445a);
[$st, $d] = $save445a('ai', ['save_ai' => '1', 'ai_provider' => 'anthropic', 'ai_api_key' => $secrets['ai'], 'ai_redact' => '1', 'feat' => ['draft' => '1']]);
[$st2, $d2] = $req445a('GET', 'admin_section', [], ['section' => 'ai']);
$key445 = $field445a($d2, 'ai_api_key');
check($st === 200 && $d['ok'] === true && $key445['type'] === 'secret' && $key445['stored'] === true && !array_key_exists('value', $key445) && $set445a('ai_api_key') === $secrets['ai'] && $d['proof']['proved'] === false,
    'Secrets: an AI key sent from the app is stored, reading the section back says only that one is set, and a saved change to the AI settings uses the proof up');
$prove445a($tokA445a);
[$st, $d] = $save445a('ai', ['save_ai' => '1', 'ai_provider' => 'anthropic', 'ai_redact' => '1', 'recording_enabled' => '1', 'feat[kb]' => '1']);
check($st === 200 && $set445a('ai_api_key') === $secrets['ai'] && $set445a('recording_enabled') === '1' && $set445a('ai_feat_kb') === '1' && $set445a('ai_feat_draft') === '0',
    'Secrets: saving the form with the key left untouched keeps the stored key (and a field sent under its own bracketed name is read as a browser sends it)');
$prove445a($tokA445a);
[$st, $d] = $save445a('ai', ['save_ai' => '1', 'ai_provider' => 'custom', 'ai_base_url' => 'ftp://v445a.example.invalid', 'ai_redact' => '1']);
check($st === 422 && isset($d['errors']['ai_base_url'], $d['errors']['ai_api_key']) && isset($d['blocks']) && $field445a($d, 'ai_base_url')['error'] === $d['errors']['ai_base_url'],
    'Secrets: a provider change without the key again is refused by field, and the page drawn in answer carries the same error on the field');
// (The mail secret is not used here: saving it asks Microsoft whether it works, and tests make no network call.)
$graph445 = 'v445a-synthetic-zoom-secret-3e7f';
[$st, $d] = $save445a('settings', ['save_group' => 'meetings', 'meet_zoom_client_id' => 'v445a-zoom-client', 'meet_zoom_client_secret' => $graph445]);
[$st2, $d2] = $req445a('GET', 'admin_section', [], ['section' => 'settings']);
[$st3, $d3] = $save445a('settings', ['save_group' => 'meetings', 'meet_zoom_client_id' => 'v445a-zoom-client-2']);
[$st4, $d4] = $req445a('GET', 'admin_section', [], ['section' => 'settings']);
check($st === 200 && $field445a($d2, 'meet_zoom_client_secret')['stored'] === true && $st3 === 200 && $field445a($d4, 'meet_zoom_client_secret')['stored'] === true && $field445a($d4, 'meet_zoom_client_id')['value'] === 'v445a-zoom-client-2'
    && $set445a('cfg.meet.zoom_client_secret') === $graph445 && $audits445a('settings.config', '%secret changed (mobile)') === 1,
    'Secrets: a settings secret is saved, reported only as set, kept when the form is saved again without it, and logged as "changed" without its value');
foreach (['system_health', 'admin', 'federation', 'qbo', 'sms', 'update'] as $s445) $req445a('GET', 'admin_section', [], ['section' => $s445]);
$req445a('GET', 'admin_update_status');
$audit445 = implode("\n", $db->query('SELECT COALESCE(detail, \'\') FROM audit_log WHERE id > ' . $auditFrom445a)->fetchAll(PDO::FETCH_COLUMN));
check(!str_contains($allOut445a, $graph445) && !str_contains($allOut445a, $secrets['ai']) && !str_contains($allOut445a, $secrets['entra']) && !str_contains($allOut445a, $seed445a) && !str_contains($allOut445a, '$2y$')
    && !str_contains($audit445, $graph445) && !str_contains($audit445, $secrets['ai']),
    'Secrets: no answer from any administration action in this file, and no audit entry, contains a stored secret, an authenticator seed or a password hash');

/* ---- Steps that stay on the website ---- */
$prove445a($tokA445a);
[$st, $d] = $save445a('phone_apps', ['download_kit' => '1', 'display_name' => 'V445A', 'app_id' => 'invalid.example.v445a']);
check($st === 409 && $d['website_only'] === true && str_ends_with($d['url'], '/phone_apps.php') && $audits445a('appkit.download') === 0, 'Phone apps: the kit download is refused with the website\'s link, and no kit is made');
[$st, $d] = $save445a('phone_apps', ['save_details' => '1', 'display_name' => 'V445A App', 'spoken_name' => 'V445A Synthetic App', 'signin_title' => 'V445A Synthetic App', 'app_id' => 'bad id']);
[$st2, $d2] = $save445a('phone_apps', ['save_details' => '1', 'display_name' => 'V445A App', 'spoken_name' => 'V445A Synthetic App', 'signin_title' => 'V445A Synthetic App', 'app_id' => 'invalid.example.v445a']);
check($st === 422 && isset($d['errors']['app_id']) && $st2 === 200 && str_contains($d2['message'], 'V445A App') && $set445a('appkit_app_id') === 'invalid.example.v445a' && $audits445a('appkit.save', '%(mobile)') === 1,
    'Phone apps: the names and app ID are checked and saved by the kit\'s own code, without making the zip');

/* ---- Database upgrade ---- */
$prove445a($tokA445a);
[$st, $d] = $save445a('upgrade', ['run_upgrade' => '1']);
[$st2, $d2] = $req445a('GET', 'admin_proof_status');
check($st === 422 && str_contains($d['error'], 'backup from today') && $d2['proof']['proved'] === true && $audits445a('database.upgrade') === 0, 'Database upgrade: without the backup tick it does not run, and the proof is not used up');
[$st, $d] = $save445a('upgrade', ['run_upgrade' => '1', 'have_backup' => '1']);
[$st2, $d2] = $req445a('GET', 'admin_proof_status');
check($st === 200 && $d['ok'] === true && str_contains(json_encode($d['blocks']), 'What happened') && $audits445a('database.upgrade', '%(mobile)') === 1 && $d2['proof']['proved'] === false,
    'Database upgrade: with proof and the tick it runs, its report comes back to read, it is logged, and the proof is used up by that one step');

/* ---- Software update: check, download, install, against a synthetic signed package ---- */
require_once $root . '/public/inc/updater.php';
$site445 = $tmp . '/site445a';
mkdir($site445 . '/docroot/inc', 0700, true); mkdir($site445 . '/cron', 0700, true);
file_put_contents($site445 . '/docroot/index.php', 'old index');
$k445 = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$pack445 = function (string $name, string $ver, $key) use ($tmp): string {
    $p = "$tmp/$name.zip"; @unlink($p);
    $z = new ZipArchive(); $z->open($p, ZipArchive::CREATE);
    // (The padding makes the package larger than the 1000 bytes below which a download is not believed.)
    $files = ['docroot/index.php' => 'new index ' . $ver, 'docroot/v445a_added.php' => 'added', 'docroot/v445a_pad.txt' => bin2hex(random_bytes(1500))];
    $m = ['version' => $ver, 'notes' => '- V445A synthetic notes', 'files' => []];
    foreach ($files as $f => $body) { $z->addFromString($f, $body); $m['files'][$f] = hash('sha256', $body); }
    $z->addFromString('manifest.json', json_encode($m)); $z->close();
    openssl_sign((string)file_get_contents($p), $sig, $key, OPENSSL_ALGO_SHA256);
    file_put_contents("$p.sig", base64_encode($sig));
    return $p;
};
$p445 = $pack445('v445a-upd', '99.0.0', $k445);
file_put_contents("$tmp/v445a-release.json", json_encode(['tag_name' => 'v99.0.0', 'body' => 'V445A synthetic release notes', 'assets' => [
    ['name' => 'cms-update-99.0.0.zip', 'browser_download_url' => 'https://github.com/x/r/cms-update-99.0.0.zip'], ['name' => 'cms-update-99.0.0.zip.sig', 'browser_download_url' => 'https://github.com/x/r/cms-update-99.0.0.zip.sig']]]));
$fake445 = fn(string $zip): string => json_encode(['https://api.github.com/repos/' . UPDATE_REPO . '/releases/latest' => "$tmp/v445a-release.json", 'https://github.com/x/r/cms-update-99.0.0.zip' => $zip, 'https://github.com/x/r/cms-update-99.0.0.zip.sig' => "$zip.sig"]);
putenv("CMS_TEST_UPDATE_ROOT=$site445/docroot");
putenv('CMS_TEST_UPDATE_KEY=' . openssl_pkey_get_details($k445)['key']);
putenv('CMS_TEST_UPDATES=' . $fake445($p445));
$schema445 = $set445a('schema_version');
// Off: nothing to install, said plainly.
[$st, $d] = $req445a('GET', 'admin_update_status');
[$st2, $d2] = $req445a('POST', 'admin_update', ['step' => 'download']);
check($st === 200 && $d['update']['installed_version'] === APP_VERSION && $d['update']['one_button'] === false && $d['update']['package'] === null && array_key_exists('minimum_app_build', $d['update']) && $st2 === 409,
    'Software update: with one-button updates off the status says so and a download is refused');
$db->exec("INSERT INTO settings (name, value) VALUES ('cfg.app.update_url', 'github') ON DUPLICATE KEY UPDATE value = 'github'");
// The site already runs the newest version: the page says so and goes back to itself. (SA-2: its
// redirect was caught by the page's own catch block, and came back as the error "redirect".)
file_put_contents("$tmp/v445a-release-old.json", json_encode(['tag_name' => 'v0.0.1', 'body' => 'V445A synthetic old notes', 'assets' => [
    ['name' => 'cms-update-0.0.1.zip', 'browser_download_url' => 'https://github.com/x/r/cms-update-0.0.1.zip'], ['name' => 'cms-update-0.0.1.zip.sig', 'browser_download_url' => 'https://github.com/x/r/cms-update-0.0.1.zip.sig']]]));
putenv('CMS_TEST_UPDATES=' . json_encode(['https://api.github.com/repos/' . UPDATE_REPO . '/releases/latest' => "$tmp/v445a-release-old.json"]));
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'download']);
[$st2, $d2] = $save445a('update', ['download' => '1']);
putenv('CMS_TEST_UPDATES=' . $fake445($p445));
require_once $root . '/public/inc/headless.php';
$said445 = [['text' => 'This site already runs the newest version (' . APP_VERSION . ').', 'type' => 'success']];
check($st === 200 && $d['ok'] === true && $d['message'] === $said445[0]['text'] && $d['messages'] === $said445 && $st2 === 200 && $d2['ok'] === true && $d2['messages'] === $said445 && (string)$set445a('update_downloaded') === ''
    && is_subclass_of('HeadlessRedirect', 'Error') && !is_subclass_of('HeadlessRedirect', 'Exception') && (new ReflectionClass('HeadlessRedirect'))->isFinal(),
    'Software update: Download when the site is already current answers with the page\'s own words as a success (not the error "redirect"), and a page going to another page is not something a page\'s own catch (Exception) can catch');
// No try block in the nineteen pages that can reach a redirect catches everything without throwing it on.
$swallow445 = [];
foreach ($ids445a as $s445) {
    $tk445 = token_get_all((string)file_get_contents($root . '/public/' . $s445 . '.php'));
    $n445 = count($tk445);
    for ($i = 0; $i < $n445; $i++) {
        if (!is_array($tk445[$i]) || $tk445[$i][0] !== T_TRY) continue;
        // The try block, then each catch block: [what it catches, its body].
        $blk445 = function (int $from) use ($tk445, $n445): array {
            for ($j = $from; $j < $n445 && $tk445[$j] !== '{'; $j++);
            $body = ''; $depth = 0;
            for (; $j < $n445; $j++) {
                $t = $tk445[$j];
                if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $depth++;
                elseif ($t === '}' && --$depth === 0) return [$body, $j + 1];
                $body .= is_array($t) ? $t[1] : $t;
            }
            return [$body, $n445];
        };
        [$tryBody445, $at445] = $blk445($i);
        if (!preg_match('/\b(redirect|require_login|require_perm|csrf_check|form_fail)\s*\(/', $tryBody445)) continue;
        while (true) {
            while ($at445 < $n445 && is_array($tk445[$at445]) && in_array($tk445[$at445][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) $at445++;
            if ($at445 >= $n445 || !is_array($tk445[$at445]) || $tk445[$at445][0] !== T_CATCH) break;
            $types445 = '';
            for ($j = $at445 + 1; $j < $n445 && $tk445[$j] !== ')'; $j++) $types445 .= is_array($tk445[$j]) ? $tk445[$j][1] : $tk445[$j];
            [$catchBody445, $at445] = $blk445($j);
            if (preg_match('/\b(Throwable|Error|HeadlessRedirect)\b/', $types445) && !preg_match('/\bthrow\b/', $catchBody445)) $swallow445[] = "$s445.php line " . $tk445[$i][2];
        }
    }
}
check($swallow445 === [], 'Pages: no try block that can end in a redirect has a catch that would take the redirect and not throw it on' . ($swallow445 ? ': ' . implode(', ', $swallow445) : ''));
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'check']);
check($st === 200 && $d['ok'] === true && str_contains($d['message'], '99.0.0') && $d['update']['available_version'] === '99.0.0' && $d['update']['one_button'] === true && $d['update']['available_notes'] === 'V445A synthetic release notes',
    'Software update: a check finds the newer version, by Administration\'s own "Check for updates", with what the announcement says it changes');
// A package signed by anyone else is refused at download: the signature check is the website's.
$other445 = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$bad445 = $pack445('v445a-bad', '99.0.0', $other445);
putenv('CMS_TEST_UPDATES=' . $fake445($bad445));
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'download']);
check($st === 422 && $d['ok'] === false && str_contains($d['error'], 'not signed by the publisher') && $d['update']['package'] === null && (string)$set445a('update_downloaded') === '' && !is_file($tmp . '/updates/cms-update-99.0.0.zip'), 'Software update: a package that is not signed by the publisher is refused at download and nothing waits to be installed');
putenv('CMS_TEST_UPDATES=' . $fake445($p445));
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'download']);
check($st === 200 && $d['ok'] === true && $d['update']['package']['version'] === '99.0.0' && $d['update']['package']['notes'] === '- V445A synthetic notes' && $d['update']['package']['can_install'] === true
    && $d['update']['package']['website_files'] === 3 && $d['update']['available_version'] === '99.0.0' && $d['update']['available_notes'] === '',
    'Software update: the signed package is downloaded and described: its version, its notes and what it replaces; what the version changes is then given once, from the signed package, not also from the announcement');
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'install', 'confirm' => true, 'have_backup' => true, 'version' => '99.0.0']);
check($st === 403 && $d['proof_required'] === true && file_get_contents($site445 . '/docroot/index.php') === 'old index', 'Software update: an install without a fresh proof of identity is refused and no file changes');
$prove445a($tokA445a);
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'install', 'have_backup' => true, 'version' => '99.0.0']);
[$st2, $d2] = $req445a('POST', 'admin_update', ['step' => 'install', 'confirm' => true, 'version' => '99.0.0']);
[$st3, $d3] = $req445a('POST', 'admin_update', ['step' => 'install', 'confirm' => true, 'have_backup' => true, 'version' => '98.0.0']);
[$st4, $d4] = $req445a('GET', 'admin_update', [], ['step' => 'install', 'confirm' => '1', 'have_backup' => '1']);
[$st5, $d5] = $req445a('POST', 'admin_update', ['step' => 'install', 'confirm' => true, 'have_backup' => true]);
[$st6, $d6] = $req445a('GET', 'admin_proof_status');
check($st === 422 && isset($d['errors']['confirm']) && $st2 === 422 && isset($d2['errors']['have_backup']) && $st3 === 409 && $st4 === 405 && $st5 === 422 && isset($d5['errors']['version']) && $d6['proof']['proved'] === true
    && file_get_contents($site445 . '/docroot/index.php') === 'old index' && $audits445a('update.apply') === 0,
    'Software update: with proof, an install still needs the plain yes, the backup tick and the version the person was shown (it must be named, and must be the one waiting), in a POST; otherwise no file changes and the proof is kept');
// Another install holds the updater's lock: asking for the status does not touch it, this
// install is refused by the installer itself, and the refusal uses nothing.
$lock445 = fopen($tmp . '/updates/lock', 'c'); flock($lock445, LOCK_EX);
[$st, $d] = $req445a('GET', 'admin_update_status');
[$st2, $d2] = $req445a('POST', 'admin_update', ['step' => 'install', 'confirm' => true, 'have_backup' => true, 'version' => '99.0.0']);
[$st3, $d3] = $req445a('GET', 'admin_proof_status');
$held445 = !flock(fopen($tmp . '/updates/lock', 'c'), LOCK_EX | LOCK_NB);
flock($lock445, LOCK_UN); fclose($lock445);
check($st === 200 && $st2 === 422 && str_contains($d2['error'], 'Another update is being installed') && $d2['update']['job'] === null && $d3['proof']['proved'] === true && $held445
    && file_get_contents($site445 . '/docroot/index.php') === 'old index' && !str_contains((string)file_get_contents($root . '/public/inc/api_admin.php'), 'flock('),
    'Software update: the status never takes the installer\'s lock, and an install refused because another is running leaves no failed job and keeps the proof');
// The package changed on disk after its check: refused at install, as on the website.
$zip445 = $tmp . '/updates/cms-update-99.0.0.zip';
$keep445 = (string)file_get_contents($zip445);
file_put_contents($zip445, 'x', FILE_APPEND);
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'install', 'confirm' => true, 'have_backup' => true, 'version' => '99.0.0']);
check($st === 422 && str_contains($d['error'], 'signature') && file_get_contents($site445 . '/docroot/index.php') === 'old index' && $d['update']['job']['state'] === 'failed',
    'Software update: a package changed after it was downloaded is refused at install, and the failure is kept for the status');
file_put_contents($zip445, $keep445);
$prove445a($tokA445a);
$db->exec("INSERT INTO settings (name, value) VALUES ('update_downloaded', '99.0.0') ON DUPLICATE KEY UPDATE value = '99.0.0'");
// Four requests to install at the same moment (SA-10): one installs. The others are answered
// "wait" or "nothing to install" before the page is run, so none of them can be refused by the
// installer's lock and then put the job record back over the one that is running.
putenv('CMS_TEST_INPUT=' . json_encode(['step' => 'install', 'confirm' => true, 'have_backup' => true, 'version' => '99.0.0']));
$inst445 = []; $instPipes445 = []; $won445 = []; $lostInst445 = [];
for ($i = 0; $i < 4; $i++) $inst445[] = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'sendmail_path=/usr/bin/true', $tmp . '/v445a_req.php', json_encode(['action' => 'admin_update']), 'POST', '4.45.0 (80)', $tokA445a, $pid445a], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $instPipes445[$i]);
foreach ($inst445 as $i => $pr445) {
    $o445 = (string)stream_get_contents($instPipes445[$i][1]); $e445 = (string)stream_get_contents($instPipes445[$i][2]); fclose($instPipes445[$i][1]); fclose($instPipes445[$i][2]); proc_close($pr445);
    $noSecret('api.php admin_update', $o445 . $e445);
    $allOut445a .= $o445 . $e445;
    if (preg_match('/(Warning|Notice|Deprecated|Fatal error):/', $e445)) throw new RuntimeException("POST admin_update wrote a PHP message: $e445");
    $j445 = json_decode($o445, true);
    $c445 = preg_match('/V445ASTATUS:(\d+)/', $e445, $m445) ? (int)$m445[1] : 0;
    if ($c445 === 200 && ($j445['ok'] ?? false) === true) $won445[] = $j445; else $lostInst445[] = $c445 . ' ' . (string)($j445['error'] ?? '?');
}
$st = $won445 ? 200 : 0; $d = $won445[0] ?? ['ok' => false, 'message' => '', 'update' => ['installed_version' => '', 'job' => ['state' => '']]];
$lostOk445 = array_filter($lostInst445, fn(string $l): bool => preg_match('/^(409 (An update is being installed right now|Download and check the newest version first)|403 )/', $l) === 1);
check(count($won445) === 1 && count($lostInst445) === 3 && count($lostOk445) === 3 && $audits445a('update.apply') === 1 && (json_decode((string)$set445a('app_update_job'), true)['state'] ?? '') === 'done',
    'Software update: of four installs started at the same moment one runs; the others are told to wait (or that nothing is waiting) without the page being run, and the record of the install that ran is the one kept: ' . implode(' | ', $lostInst445));
check($st === 200 && $d['ok'] === true && str_contains($d['message'], 'Updated to version 99.0.0') && $d['update']['installed_version'] === '99.0.0' && $d['update']['job']['state'] === 'done'
    && file_get_contents($site445 . '/docroot/index.php') === 'new index 99.0.0' && is_file($site445 . '/docroot/v445a_added.php')
    && $audits445a('update.apply', '%(mobile)') === 1 && count(glob($tmp . '/updates/backup-*.zip') ?: []) >= 1 && !is_file($tmp . '/updates/in-progress.json'),
    'Software update: with proof, the yes and the tick, the website\'s own installer replaces the files, keeps a copy of the old ones, logs it with the app mark, and the answer says what happened');
[$st, $d] = $req445a('GET', 'admin_update_status');
[$st2, $d2] = $req445a('POST', 'admin_update', ['step' => 'install', 'confirm' => true, 'have_backup' => true]);
check($st === 200 && $d['update']['job']['state'] === 'done' && str_contains($d['update']['job']['message'], '99.0.0') && !isset($d['update']['job']['by']) && $d['update']['installing'] === false && $d['update']['interrupted'] === null
    && $d['proof']['proved'] === false && $st2 === 403,
    'Software update: the result can be read again afterwards (a phone that lost its connection asks the status), and the proof was used up by the install');
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'restore', 'confirm' => true]);
$prove445a($tokA445a);
[$st2, $d2] = $req445a('POST', 'admin_update', ['step' => 'restore', 'confirm' => true]);
check($st === 403 && $st2 === 409 && str_contains($d2['error'], 'nothing to put back'), 'Software update: putting the previous files back needs proof, and is refused when no update was cut off');
// A started install that never recorded its end is reported as interrupted, not as running for ever.
$job445 = $db->prepare("INSERT INTO settings (name, value) VALUES ('app_update_job', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
$job445->execute([json_encode(['state' => 'running', 'step' => 'install', 'from' => APP_VERSION, 'to' => '999.0.0', 'started_at' => date('c'), 'by' => 1])]);
[$st, $d] = $req445a('GET', 'admin_update_status');
$prove445a($tokA445a);
[$st2, $d2] = $req445a('POST', 'admin_update', ['step' => 'install', 'confirm' => true, 'have_backup' => true, 'version' => '99.0.0']);
$job445->execute([json_encode(['state' => 'running', 'step' => 'install', 'from' => APP_VERSION, 'to' => '999.0.0', 'started_at' => date('c', time() - 1200), 'by' => 1])]);
[$st3, $d3] = $req445a('GET', 'admin_update_status');
check($d['update']['installing'] === true && $d['update']['job']['state'] === 'running' && $st2 === 409
    && $d3['update']['installing'] === false && $d3['update']['job']['state'] === 'interrupted' && str_contains($d3['update']['job']['message'], 'Nothing on the site was changed'),
    'Software update: a started install is reported as running (and a second is refused) for fifteen minutes; one that never recorded its end is then reported as stopped, with what to do');
/* ---- (round 2, S2-3) "Put the previous files back" is refused while an install is running ---- */
// An install's marker and its copy of the old files, as they are while its files are swapped in
// (and as a cut-off install leaves them). The updater's lock tells the two apart.
$bk445 = $tmp . '/updates/backup-' . APP_VERSION . '-to-99.0.1-' . date('Ymd-His') . '.zip';
$zb445 = new ZipArchive(); $zb445->open($bk445, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zb445->addFromString('docroot/index.php', 'index before the 99.0.1 install'); $zb445->addFromString('added.json', json_encode([])); $zb445->addFromString('modes.json', json_encode(['docroot/index.php' => 0644])); $zb445->close();
file_put_contents($tmp . '/updates/in-progress.json', json_encode(['backup' => $bk445, 'from' => APP_VERSION, 'to' => '99.0.1', 'at' => date('c')]));
$indexNow445 = (string)file_get_contents($site445 . '/docroot/index.php');
$running445 = (string)json_encode(['state' => 'running', 'step' => 'install', 'from' => APP_VERSION, 'to' => '99.0.1', 'started_at' => date('c'), 'by' => 1, 'run' => 'v445a-other-admin']);
$job445->execute([$running445]);
$restoreAudits445 = $audits445a('update.restore');
$prove445a($tokA445a);
// The install is running: it holds the updater's lock.
$lock445 = fopen($tmp . '/updates/lock', 'c'); flock($lock445, LOCK_EX);
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'restore', 'confirm' => true]);
[$st2, $d2] = $req445a('GET', 'admin_proof_status');
[$wcode445, $wout445, $werr445, $wsess445] = $webPage445('update', [], ['restore_previous' => '1']);
$duringInstall445 = [file_get_contents($site445 . '/docroot/index.php'), is_file($tmp . '/updates/in-progress.json'), $set445a('app_update_job'), $audits445a('update.restore') - $restoreAudits445];
flock($lock445, LOCK_UN); fclose($lock445);
check($st === 409 && $d['ok'] === false && $d['error'] === UPDATER_RESTORE_BUSY_MSG && $d['error'] === 'An update is being installed right now. Wait for it to finish; nothing was put back.'
    && $d['update']['installing'] === true && $d['update']['job']['state'] === 'running' && $d['proof']['proved'] === true && $d2['proof']['proved'] === true
    && $duringInstall445 === [$indexNow445, true, $running445, 0],
    'Software update: putting the previous files back through the app while an install is running is refused with 409: no file is put back, the running install\'s record is not written over, and the proof is kept');
check($werr445 === '' && str_contains($wsess445, 'An update is being installed right now. Wait for it to finish; nothing was put back.') && !str_contains($wsess445, 'were put back.'),
    'Software update: the website\'s own "Put the previous files back" is refused the same way while an install is running' . ($werr445 !== '' ? ': ' . substr($werr445, 0, 300) : ''));
// The install was cut off (nothing holds the lock): the files go back, and the result is written
// over exactly the record this request read, the dead install's "running".
[$st, $d] = $req445a('POST', 'admin_update', ['step' => 'restore', 'confirm' => true]);
$restored445 = json_decode((string)$set445a('app_update_job'), true);
[$st2, $d2] = $req445a('POST', 'admin_update', ['step' => 'restore', 'confirm' => true]);
[$st3, $d3] = $req445a('GET', 'admin_update_status');
// This process asked is_file() about the marker above, and PHP keeps the last answer: the server
// process has deleted the file since, so the answer is asked again (on GitHub's Linux the kept
// "yes" failed this check; on macOS another file had been asked about in between).
clearstatcache();
// What each part was, in the label, so a failure says which part.
$restoreParts445 = ['status' => $st, 'ok' => $d['ok'] ?? null, 'message' => substr((string)($d['message'] ?? ($d['error'] ?? '')), 0, 300),
    'index' => substr((string)file_get_contents($site445 . '/docroot/index.php'), 0, 60), 'marker_left' => is_file($tmp . '/updates/in-progress.json'),
    'job' => $restored445, 'answer_job_state' => $d['update']['job']['state'] ?? null, 'restore_audits_mobile' => $audits445a('update.restore', '%(mobile)') - $restoreAudits445,
    'restore_audits_all' => $audits445a('update.restore') - $restoreAudits445, 'proved_after' => $d3['proof']['proved'] ?? null, 'interrupted_after' => $d3['update']['interrupted'] ?? null,
    'second_status' => $st2, 'second_error' => substr((string)($d2['error'] ?? ''), 0, 200), 'backup_is_file' => is_file($bk445), 'backup_dir' => dirname($bk445), 'updater_dir' => $tmp . '/updates'];
check($st === 200 && $d['ok'] === true && str_contains($d['message'], 'The previous files were put back.') && file_get_contents($site445 . '/docroot/index.php') === 'index before the 99.0.1 install'
    && !is_file($tmp . '/updates/in-progress.json') && ($restored445['state'] ?? '') === 'restored' && ($restored445['step'] ?? '') === 'restore' && $d['update']['job']['state'] === 'restored'
    && $audits445a('update.restore', '%(mobile)') - $restoreAudits445 === 1 && $d3['proof']['proved'] === false && $d3['update']['interrupted'] === null && $st2 === 403
    && flock(fopen($tmp . '/updates/lock', 'c'), LOCK_EX | LOCK_NB)
    && str_contains($apiSrc445a, 'api_admin_update_job_swap($restoreJobBefore, ') && substr_count($apiSrc445a, "set_setting('app_update_job'") === 2,
    'Software update: once the install is no longer running, the previous files are put back, logged with the app mark, the proof is used up, the lock is free again, and the result replaces only the record the request read: ' . json_encode($restoreParts445));
file_put_contents($site445 . '/docroot/index.php', $indexNow445);
$db->exec("DELETE FROM settings WHERE name = 'app_update_job'");

// The job record is only ever replaced by the request that read it (SA-10): written over exactly
// the value that was read, never over one another request has put there since.
if (!function_exists('api_admin_update_job_swap')) eval($fn445a('public/inc/api_admin.php', 'api_admin_update_job_swap'));
$db->exec("DELETE FROM settings WHERE name = 'app_update_job'");
$swap445 = [api_admin_update_job_swap(null, '{"run":"A"}'), api_admin_update_job_swap(null, '{"run":"B"}'), $set445a('app_update_job'),
    api_admin_update_job_swap('{"run":"X"}', '{"run":"C"}'), api_admin_update_job_swap('{"run":"a"}', '{"run":"C"}'), api_admin_update_job_swap('{"run":"A"}', '{"run":"C"}'), $set445a('app_update_job'),
    api_admin_update_job_swap('{"run":"A"}', null), $set445a('app_update_job'), api_admin_update_job_swap('{"run":"C"}', null), $set445a('app_update_job'), api_admin_update_job_swap(null, null)];
check($swap445 === [true, false, '{"run":"A"}', false, false, true, '{"run":"C"}', false, '{"run":"C"}', true, null, true]
    && str_contains($apiSrc445a, 'if (!api_admin_update_job_swap($jobBefore, $jobMine)) out(') && str_contains($apiSrc445a, 'api_admin_update_job_swap($jobMine, $jobBefore);'),
    'Software update: the job record is written only over the value the request itself read (or wrote): a second writer is refused, and putting the old record back never removes another install\'s');

/* ---- The description, for pages to come: boxes laid out in a table, read-only and disabled boxes, secrets ---- */
require_once $root . '/public/inc/headless.php';
$synth445 = headless_describe('<html><head><title>V445A</title></head><body><main><form method="post"><input type="hidden" name="csrf" value="x"><input type="hidden" name="ids[]" value="3"><input type="hidden" name="ids[]" value="4">'
    . '<table><tr><th>Name</th><th>Rate</th></tr><tr><td>Synthetic row</td><td><label for="r1">Rate for Synthetic row</label><input id="r1" name="rate[3]" type="number" value="5"></td>'
    . '<td><button name="save_row" value="3">Save Synthetic row</button></td></tr></table>'
    . '<label for="ro">Kept</label><input id="ro" name="kept" value="k" readonly><label for="di">Shown</label><input id="di" name="shown" value="s" disabled>'
    . '<label for="pw1">Key</label><input id="pw1" name="key1" type="password"><label for="pw2">Other key</label><input id="pw2" name="key2" type="password" data-stored="1">'
    . '<fieldset><legend>Pick one</legend><label><input type="radio" name="pick" value="a" checked> A</label><label><input type="radio" name="pick" value="b"> B</label></fieldset>'
    . '</form><form method="post"><table><tr><td>Only facts</td></tr></table><button name="go" value="1">Go</button></form></main></body></html>', 'offices', $ids445a, 'https://example.invalid', fn(string $p, array $post): bool => true);
$sf445 = null; $sf445b = null;
foreach ($forms445a(['blocks' => $synth445['blocks']]) as $f) { if ($sf445 === null) $sf445 = $f; else $sf445b = $f; }
$byName445 = []; foreach ($sf445['fields'] as $f) if (isset($f['name'])) $byName445[$f['name']] = $f;
check($sf445 !== null && ((array)$sf445['hidden'])['ids'] === ['3', '4'] && !isset(((array)$sf445['hidden'])['csrf'])
    && ($byName445['rate[3]']['type'] ?? '') === 'number' && $byName445['rate[3]']['label'] === 'Rate for Synthetic row' && $sf445['actions'][0]['label'] === 'Save Synthetic row' && $sf445['actions'][0]['name'] === 'save_row'
    && !in_array('table', array_column($sf445['fields'], 'type'), true) && in_array('table', array_column($sf445b['fields'], 'type'), true),
    'Form description: boxes and buttons laid out in a table inside a form are described like any others, a table of facts stays a table, and a hidden name[] comes as a list');
check($byName445['kept']['read_only'] === true && $byName445['kept']['send'] === true && $byName445['shown']['read_only'] === true && $byName445['shown']['send'] === false && !array_key_exists('send', $byName445['rate[3]'])
    && $byName445['key1']['stored'] === false && $byName445['key2']['stored'] === true && !array_key_exists('value', $byName445['key2'])
    && $byName445['pick']['type'] === 'choice' && $byName445['pick']['id'] === 'pick' && $byName445['pick']['multiple'] === false && count($byName445['pick']['options']) === 2,
    'Form description: a read-only box is marked to be sent back as it is and a disabled one to be left out; a secret always says whether one is stored; a radio group is one choice whose id is its name');
// Words a page adds only for a browser are not handed to the apps (they say these things themselves):
// "(opens in a new tab)", whether a secret is stored, how required boxes are marked, a caption or a
// legend that only repeats the heading or label beside it. The website's own pages keep them.
$plain445 = headless_describe('<html><head><title>V445A</title></head><body><main><h1>V445A page</h1>'
    . '<h2>Synthetic people</h2><table><caption class="visually-hidden">Synthetic people</caption><tr><th>Name</th></tr><tr><td>Synthetic person</td></tr></table>'
    . '<h2>Other people</h2><table><caption>Everyone else</caption><tr><th>Name</th></tr><tr><td>Synthetic other</td></tr></table>'
    . '<p>Read the <a href="https://example.invalid/help" target="_blank" rel="noopener">help page (opens in a new tab)</a> first. Rates are per hour (before tax).</p>'
    . '<p>Fields marked with an asterisk (<span aria-hidden="true">*</span><span class="visually-hidden">asterisk</span>) are required.</p>'
    . '<form method="post"><p class="hint">Fields marked * are required.</p>'
    . '<label for="s1">Client secret (none set)</label><input id="s1" name="s1" type="password">'
    . '<label for="s2">Token (one is stored here; leave empty to keep it)</label><input id="s2" name="s2" type="password" data-stored="1" placeholder="saved, leave blank to keep">'
    . '<label for="s3">Key (config.php has one; leave empty to keep using it)</label><input id="s3" name="s3" type="password" data-stored="1">'
    . '<label for="t1">Rate (per hour)</label><input id="t1" name="t1" type="text" placeholder="45.00">'
    . '<fieldset><legend>Permissions</legend><label><input type="checkbox" name="perms[]" value="a"> A</label><label><input type="checkbox" name="perms[]" value="b"> B</label></fieldset>'
    . '<button name="go" value="1">Save</button></form></main></body></html>', 'offices', $ids445a, 'https://example.invalid', fn(string $p, array $post): bool => true);
$plainJson445 = (string)json_encode($plain445['blocks']);
$plainForm445 = $forms445a(['blocks' => $plain445['blocks']])[0];
$plainBy445 = []; foreach ($plainForm445['fields'] as $f) if (isset($f['name'])) $plainBy445[$f['name']] = $f;
$captions445 = []; $links445 = [];
array_walk_recursive($plain445['blocks'], function ($v, $k) use (&$captions445): void { if ($k === 'caption') $captions445[] = $v; });
foreach ($plain445['blocks'] as $b445) if (($b445['type'] ?? '') === 'link') $links445[] = $b445;
$realJson445 = (string)json_encode($views445a);
check(!preg_match('/new tab|none set|is stored here|config\.php has one|leave blank|are required/i', $plainJson445) && str_contains($plainJson445, 'Rates are per hour (before tax).') && $captions445 === ['', 'Everyone else']
    && $plainBy445['s1']['label'] === 'Client secret' && $plainBy445['s1']['stored'] === false && $plainBy445['s2']['label'] === 'Token' && $plainBy445['s2']['stored'] === true && !isset($plainBy445['s2']['placeholder'])
    && $plainBy445['s3']['label'] === 'Key' && $plainBy445['s3']['stored'] === true && $plainBy445['t1']['label'] === 'Rate (per hour)' && $plainBy445['t1']['placeholder'] === '45.00'
    && count(array_filter($plainForm445['fields'], fn(array $f): bool => ($f['type'] ?? '') === 'heading' && ($f['text'] ?? '') === 'Permissions')) === 0
    && count(array_filter($plainForm445['fields'], fn(array $f): bool => ($f['label'] ?? '') === 'Permissions' && ($f['type'] ?? '') === 'choice')) === 1
    && in_array('help page', [$links445[0]['label'] ?? null, $links445[0]['text'] ?? null], true),
    'Form description: words meant for a browser are left out for the apps (opens in a new tab, whether a secret is stored and its example text, how required boxes are marked, a caption or legend that repeats its heading), and everything else is kept as written');
check(!preg_match('/\(opens[^)]*new (tab|window)\)|\(none set\)|\(one is stored here|\(config\.php has one|Fields marked/i', $realJson445) && $field445a($views445a['settings'], 'graph_client_secret')['label'] === 'Client secret'
    && str_contains($web445a, '(none set)') && str_contains($web445a, '(opens in a new tab)') && str_contains((string)file_get_contents($root . '/public/admin.php'), 'Fields marked with an asterisk ('),
    'Form description: none of the nineteen pages hands the apps those browser-only words, and the website still shows them');
// A page that PHP stops part way (its memory or time limit) is reported as that; only a page that ends itself is a download (SA-11).
$halfDone445 = preg_match("/^const API_ADMIN_HALF_DONE_MSG = '([^']+)';$/m", $apiSrc445a, $m445) ? $m445[1] : '';
$readFailed445 = preg_match("/^const API_ADMIN_READ_FAILED_MSG = '([^']+)';$/m", $apiSrc445a, $m445) ? $m445[1] : '';
if ($halfDone445 === '' || $readFailed445 === '') throw new RuntimeException('Test harness: could not read the two "stopped part way" sentences from inc/api_admin.php.');
file_put_contents($tmp . '/v445a_headless.php', '<?php function db() {} require ' . var_export($root . '/public/inc/headless.php', true) . ';'
    . ' $r = headless_run($argv[1], "v445a", [], ["go" => "1"], [], ["id" => 1], function (bool $fatal = false): never { echo json_encode(["ended" => $fatal ? "stopped by PHP" : "ended itself"]); exit; });'
    . ' echo json_encode(["ended" => "returned", "redirect" => $r["redirect"], "html" => $r["html"]]);');
// Three ways PHP stops a page. 'fatal': an error PHP cannot go on after (a file that declares a
// function twice). 'timed': the time limit. 'memory': the memory limit, where PHP builds differ:
// PHP 8.5 on macOS stops the page like the other two, and PHP 8.1 on Linux (GitHub's and the
// live server's) ends the whole process at once and runs nothing after it, so nothing is printed
// and it is the web server that answers (the apps then say the result is not known).
file_put_contents($tmp . '/v445a_twice.php', '<?php function v445a_twice() {} function v445a_twice() {}');
$ends445 = []; $exits445 = [];
foreach (['fatal' => '<?php echo "partial page"; require __DIR__ . "/v445a_twice.php";', 'timed' => '<?php echo "partial page"; set_time_limit(1); while (true) { $v445a = sqrt(2); }',
    'memory' => '<?php echo "partial page"; $v445a = str_repeat("x", 512 * 1024 * 1024);', 'download' => '<?php header("Content-Type: text/csv"); echo "a,b\n"; exit;',
    'warned' => '<?php @file_get_contents("/no/such/v445a/file"); echo "a,b\n"; exit;', 'redirect' => '<?php try { throw new HeadlessRedirect("v445a.php"); } catch (Exception $e) { echo "caught"; }', 'drawn' => '<?php echo "<p>drawn</p>";'] as $k445 => $page445) {
    file_put_contents($tmp . '/v445a_page_' . $k445 . '.php', $page445);
    [$c445, $o445, $e445] = $child445a(['-d', 'memory_limit=64M', '-d', 'display_errors=0', '-d', 'log_errors=0'], $tmp . '/v445a_headless.php', [$tmp . '/v445a_page_' . $k445 . '.php']);
    $ends445[$k445] = $o445; $exits445[$k445] = $c445;
}
$memoryEnd445 = [$ends445['memory'], $exits445['memory']]; unset($ends445['memory']);
check($ends445 === ['fatal' => '{"ended":"stopped by PHP"}', 'timed' => '{"ended":"stopped by PHP"}', 'download' => '{"ended":"ended itself"}', 'warned' => '{"ended":"ended itself"}', 'redirect' => '{"ended":"returned","redirect":"v445a.php","html":""}', 'drawn' => '{"ended":"returned","redirect":null,"html":"<p>drawn<\/p>"}']
    && ($memoryEnd445[0] === '{"ended":"stopped by PHP"}' || ($memoryEnd445[0] === '' && $memoryEnd445[1] !== 0))
    && str_contains($apiSrc445a, 'api_admin_page_ended($section, $saving, $fatal);') && str_contains($apiSrc445a, "echo json_encode(['ok' => false, 'error' => \$saving ? API_ADMIN_HALF_DONE_MSG : API_ADMIN_READ_FAILED_MSG]);")
    && str_starts_with($halfDone445, 'That step stopped part way with a server error, so it may be half done.'),
    'Pages run for the apps: one that PHP stops part way (an error it cannot go on after, its time limit) is answered as a server error that may have left the step half done (500), never as "makes a file to download"; one that ends itself is the download; a warning along the way changes neither; out of memory is the same answer or, where PHP ends the whole process, no answer at all: ' . json_encode([$ends445, 'memory' => $memoryEnd445, 'php' => PHP_VERSION . ' ' . PHP_OS_FAMILY]));
/* ---- (round 2, S2-5) A page that throws, or that PHP stops, is answered as "stopped part way", and logged with its page and step ---- */
// A step whose page throws part way: here the database refuses the new office with the kind of
// error (23000) that was answered "That record changed or no longer exists" (409).
$prove445a($tokA445a);
@unlink($tmp . '/app_errors.log'); @unlink($tmp . '/app_errors.log.lock');
$db->exec("CREATE TRIGGER v445a_office_fails BEFORE INSERT ON offices FOR EACH ROW SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'V445A synthetic failure'");
try {
    $from445 = strlen($allOut445a);
    [$st, $d] = $save445a('offices', ['save_office' => '1', 'office_id' => '0', 'name' => 'V445A Thrown Synthetic Office', 'phone' => '515-555-0177']);
    $thrown445 = substr($allOut445a, $from445);
} finally {
    $db->exec('DROP TRIGGER IF EXISTS v445a_office_fails');
}
// A page that throws while it is only read: its list cannot be made (a table it reads is away).
$db->exec('RENAME TABLE passkeys TO passkeys_v445a_away');
try {
    $from445 = strlen($allOut445a);
    [$st2, $d2] = $req445a('GET', 'admin_section', [], ['section' => 'users']);
    $thrownRead445 = substr($allOut445a, $from445);
} finally {
    $db->exec('RENAME TABLE passkeys_v445a_away TO passkeys');
}
$recorded445 = (string)@file_get_contents($tmp . '/app_errors.log');
check($st === 500 && $d['ok'] === false && $d['error'] === $halfDone445 && !str_contains($d['error'], 'Nothing was saved') && !isset($d['errors'])
    && preg_match('/api\.php: action=admin_save page=offices step=save_office PDOException code=23000 at offices\.php:\d+/', $thrown445) === 1
    && $st2 === 500 && $d2['error'] === $readFailed445 && $d2['error'] === 'That section could not be opened because of a server error. Nothing was changed. Try again, or use the website.'
    && preg_match('/api\.php: action=admin_section page=users PDOException code=42S02 at users\.php:\d+/', $thrownRead445) === 1 && !str_contains($thrownRead445, ' step=')
    && str_contains($recorded445, 'PDOException (admin_save offices)') && str_contains($recorded445, 'PDOException (admin_section users)'),
    'Pages run for the apps: a step whose page throws is answered 500 "stopped part way, it may be half done" (never "Nothing was saved", and not as a record that changed), a read that throws as "could not be opened"; the error log and System health get the action, the page and the step\'s name');
check(!str_contains($thrown445 . $thrownRead445 . $recorded445, $pid445a) && !str_contains($thrown445 . $recorded445, 'V445A Thrown Synthetic Office') && !str_contains($thrown445 . $recorded445, '515-555-0177') && !str_contains($thrown445 . $recorded445, 'V445A synthetic failure')
    && (int)$db->query("SELECT COUNT(*) FROM offices WHERE name = 'V445A Thrown Synthetic Office'")->fetchColumn() === 0
    && str_contains((string)file_get_contents($root . '/public/api.php'), "if (\$page !== null && is_string(\$page['answer'] ?? null)) fail(\$page['answer'], 500);"),
    'Pages run for the apps: what is logged for a page that threw has no proof id, no value that was typed and not the error\'s own words');
// A page that PHP itself stops, on a web server (errors not shown, the status 200 until then): the
// answer is written without a PHP warning, and its status is 500.
file_put_contents($tmp . '/v445a_stopped.php', "<?php\n" . 'function db() {} function cfg(string $k) { return "https://example.invalid"; }' . "\n" . 'require ' . var_export($root . '/public/inc/headless.php', true) . ";\n"
    . 'const API_ADMIN_HALF_DONE_MSG = ' . var_export($halfDone445, true) . '; const API_ADMIN_READ_FAILED_MSG = ' . var_export($readFailed445, true) . ";\n"
    . $fn445a('public/inc/api_admin.php', 'api_admin_page_ended') . "\n"
    . '$web = PHP_SAPI !== "cli"; $pageFile = ' . var_export($tmp, true) . ' . "/v445a_page_" . preg_replace("/[^a-z]/", "", (string)($web ? ($_GET["p"] ?? "") : $argv[1])) . ".php"; $saving = ($web ? ($_GET["how"] ?? "") : $argv[2]) === "save";' . "\n"
    . 'if (!$web) http_response_code(200);' . "\n"
    . 'headless_run($pageFile, "offices", [], $saving ? ["go" => "1"] : null, [], ["id" => 1], function (bool $fatal = false) use ($saving): never { api_admin_page_ended("offices", $saving, $fatal); });' . "\n" . 'echo "returned";');
$stopLog445 = $tmp . '/v445a-stopped.log';
$stopIni445 = ['-d', 'memory_limit=64M', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $stopLog445];
$stopLines445 = fn(): array => array_values(array_filter(explode("\n", (string)@file_get_contents($stopLog445)), fn(string $l): bool => str_contains($l, 'PHP ')));
@unlink($stopLog445);
[$c1, $o1] = $child445a($stopIni445, $tmp . '/v445a_stopped.php', ['fatal', 'save']);
[$c2, $o2] = $child445a($stopIni445, $tmp . '/v445a_stopped.php', ['fatal', 'read']);
[$c3, $o3] = $child445a($stopIni445, $tmp . '/v445a_stopped.php', ['download', 'save']);
$stopCli445 = $stopLines445();
check(json_decode($o1, true) === ['ok' => false, 'error' => $halfDone445] && json_decode($o2, true) === ['ok' => false, 'error' => $readFailed445]
    && (json_decode($o3, true)['website_only'] ?? null) === true && count($stopCli445) === 2 && count(array_filter($stopCli445, fn(string $l): bool => str_contains($l, 'PHP Fatal error'))) === 2
    && str_contains((string)file_get_contents($root . '/public/inc/headless.php'), 'if (!$fatal) http_response_code(200);'),
    'Pages run for the apps: the answer to a page PHP stopped is written without a PHP warning of its own (the log has the page\'s fatal error and nothing else), for a step and for a read: ' . json_encode($stopCli445));
// The same through a real web request (PHP's own web server on 127.0.0.1): the status line.
$stopWeb445 = null;
for ($try445 = 0; $try445 < 3 && $stopWeb445 === null; $try445++) {
    $probe445 = stream_socket_server('tcp://127.0.0.1:0');
    $port445 = (int)substr(strrchr((string)stream_socket_get_name($probe445, false), ':'), 1);
    fclose($probe445);
    @unlink($stopLog445);
    $srv445 = proc_open(array_merge([PHP_BINARY], $stopIni445, ['-S', '127.0.0.1:' . $port445, $tmp . '/v445a_stopped.php']), [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $srvPipes445);
    try {
        $until445 = microtime(true) + 15; $up445 = false;
        while (!$up445 && microtime(true) < $until445) { $c445 = @fsockopen('127.0.0.1', $port445, $en445, $es445, 0.5); if ($c445) { fclose($c445); $up445 = true; } else usleep(100000); }
        if (!$up445) continue;
        $got445 = [];
        foreach (['p=fatal&how=save', 'p=fatal&how=read', 'p=download&how=save'] as $q445) {
            $sock445 = fsockopen('127.0.0.1', $port445, $en445, $es445, 5);
            stream_set_timeout($sock445, 30);
            fwrite($sock445, "GET /?$q445 HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
            [$head445, $body445] = array_pad(explode("\r\n\r\n", (string)stream_get_contents($sock445), 2), 2, '');
            fclose($sock445);
            $got445[] = [(int)(preg_match('~^HTTP/\S+ (\d{3})~', $head445, $m445) ? $m445[1] : 0), json_decode($body445, true)['error'] ?? null, stripos($head445, "\nContent-Type: application/json") !== false];
        }
        $stopWeb445 = [$got445, $stopLines445()];
    } finally {
        proc_terminate($srv445); proc_close($srv445);
    }
}
check($stopWeb445 !== null && $stopWeb445[0][0] === [500, $halfDone445, true] && $stopWeb445[0][1] === [500, $readFailed445, true]
    && $stopWeb445[0][2] === [409, 'That step makes a file to download, which is done on the website.', true]
    && count($stopWeb445[1]) === 2 && !array_filter($stopWeb445[1], fn(string $l): bool => !str_contains($l, 'PHP Fatal error')),
    'Pages run for the apps: over a real web request a page PHP stopped is answered 500 as JSON with no warning in the log (it used to write two), and a download is still 409: ' . json_encode($stopWeb445));

/* ---- (round 2, S2-7) Dates on the administration screens: in full for the apps, as before on the website ---- */
$db->prepare("INSERT INTO audit_log (user_id, action, created_at) VALUES (?, 'login', '2026-03-04 15:07:00')")->execute([$staff445a]);
$loginRow445 = (int)$db->lastInsertId();
$db->exec("INSERT INTO sms_log (direction, phone, body, purpose, status, created_at, updated_at) VALUES ('out', '515-555-0142', 'V445A synthetic text', 'reminder', 'sent', '2026-03-05 16:45:00', '2026-03-05 16:45:00')");
$smsRow445 = (int)$db->lastInsertId();
$db->exec("INSERT INTO settings (name, value) VALUES ('graph_credential_expires', '2027-02-03') ON DUPLICATE KEY UPDATE value = '2027-02-03'");
$prove445a($tokA445a);
$appDates445 = []; $webDates445 = [];
foreach (['users', 'sms', 'system_health'] as $s445) {
    [$st, $d] = $req445a('GET', 'admin_section', [], ['section' => $s445]);
    $appDates445[$s445] = $st === 200 ? (string)json_encode($d) : 'status ' . $st;
    [$code, $out, $err] = $webPage445($s445);
    $webDates445[$s445] = $code === 0 && $err === '' ? $out : 'failed ' . $err;
}
$db->exec("DELETE FROM audit_log WHERE id = $loginRow445"); $db->exec("DELETE FROM sms_log WHERE id = $smsRow445"); $db->exec("DELETE FROM settings WHERE name = 'graph_credential_expires'");
$dateParts445 = ['users in the app' => str_contains($appDates445['users'], 'March 4, 2026 3:07 PM'), 'users on the website' => str_contains($webDates445['users'], 'Mar 4, 2026 3:07 PM') && !str_contains($webDates445['users'], 'March 4, 2026'),
    'texts in the app' => str_contains($appDates445['sms'], 'March 5, 2026 4:45 PM'), 'texts on the website' => str_contains($webDates445['sms'], 'Mar 5, 2026 4:45 PM') && !str_contains($webDates445['sms'], 'March 5, 2026'),
    'health in the app' => str_contains($appDates445['system_health'], 'February 3, 2027'), 'health on the website' => str_contains($webDates445['system_health'], 'Feb 3, 2027') && !str_contains($webDates445['system_health'], 'February 3, 2027'),
    'no short month in the app' => !preg_match('/\b(Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec) \d{1,2}, \d{4}/', implode(' ', $appDates445), $short445)];
check(!in_array(false, $dateParts445, true),
    'Dates on administration screens: a last sign-in, a text\'s time and the date a secret expires are sent to the apps with the month in full, and the website shows them as it did' . (in_array(false, $dateParts445, true) ? ': ' . json_encode([$dateParts445, $short445 ?? null]) : ''));
// No administration page prints a date the short way any more, except in text that is emailed.
$shortDates445 = [];
foreach ($ids445a as $s445) {
    foreach (explode("\n", (string)file_get_contents($root . '/public/' . $s445 . '.php')) as $n445 => $line445) {
        if (preg_match('/\bfmt_date(time)?\(|\bdate\(\s*[\'"][^\'"]*[MD][^\'"]*[\'"]/', $line445)) $shortDates445[] = $s445 . '.php:' . ($n445 + 1);
    }
}
$mailedLine445 = (int)array_search(true, array_map(fn(string $l): bool => str_contains($l, "date('D, M j, Y g:i A'"), explode("\n", (string)file_get_contents($root . '/public/users.php'))), true) + 1;
check($shortDates445 === ['users.php:' . $mailedLine445] && $mailedLine445 > 1, 'Dates on administration screens: the nineteen pages write their dates with the helpers that give the apps full words; the one short date left is in the email about moved sessions: ' . json_encode($shortDates445));

/* ---- (round 2, S2-8) The DOM extension: listed as needed, and a server without it loses only administration in the apps ---- */
$noDomAdmin445 = (string)file_get_contents($root . '/public/inc/api_admin.php');
if (substr_count($noDomAdmin445, "class_exists('DOMDocument')") !== 2) throw new RuntimeException('Test harness: inc/api_admin.php no longer asks for DOMDocument in two places.');
file_put_contents($tmp . '/v445a_nodom_admin.php', str_replace('__DIR__', var_export($root . '/public/inc', true), str_replace("class_exists('DOMDocument')", "class_exists('V445aNoDomHere')", $noDomAdmin445)));
$noDomApi445 = (string)file_get_contents($tmp . '/api.php');
$noDomReq445 = 'require ' . var_export($root . '/public', true) . " . '/inc/api_admin.php';";
if (substr_count($noDomApi445, $noDomReq445) !== 1) throw new RuntimeException('Test harness: could not find where api.php loads inc/api_admin.php.');
file_put_contents($tmp . '/v445a_nodom_api.php', str_replace($noDomReq445, 'require ' . var_export($tmp . '/v445a_nodom_admin.php', true) . ';', $noDomApi445));
$reqSrc445 = (string)file_get_contents($tmp . '/v445a_req.php');
file_put_contents($tmp . '/v445a_req.php', str_replace(var_export($tmp . '/api.php', true), var_export($tmp . '/v445a_nodom_api.php', true), $reqSrc445));
try {
    $prove445a($tokA445a);
    [$st, $d] = $req445a('GET', 'admin_section', [], ['section' => 'offices']);
    [$st2, $d2] = $save445a('offices', ['save_office' => '1', 'office_id' => '0', 'name' => 'V445A No Dom Synthetic Office']);
    [$st3, $d3] = $req445a('GET', 'admin_sections');
    [$st4, $d4] = $req445a('GET', 'admin_update_status');
    [$st5, $d5] = $req445a('GET', 'admin_proof_status');
    [$st6, $d6] = $req445a('GET', 'me');
} finally {
    file_put_contents($tmp . '/v445a_req.php', $reqSrc445);
}
[$code, $out, $err] = $webPage445('offices');
$domUsers445 = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS)) as $f445) {
    if ($f445->getExtension() === 'php' && preg_match('/\b(DOM(Document|XPath|Element|Node|Text|NodeList|Attr)|dom_import_simplexml|simplexml_)\b/', (string)file_get_contents($f445->getPathname()))) $domUsers445[] = substr($f445->getPathname(), strlen($root) + 1);
}
sort($domUsers445);
$domParts445 = ['read refused' => $st === 501 && $d['ok'] === false && str_contains($d['error'], 'DOM extension') && str_contains($d['error'], 'use the website'), 'save refused' => $st2 === 501 && $d2['error'] === $d['error'],
    'nothing saved' => (int)$db->query("SELECT COUNT(*) FROM offices WHERE name = 'V445A No Dom Synthetic Office'")->fetchColumn() === 0,
    'the rest of the API' => [$st3, count($d3['sections'] ?? []), $st4, $st5, $st6] === [200, 19, 200, 200, 200],
    'the website page' => $code === 0 && $err === '' && stripos($out, '<h1') !== false, 'only two files use DOM' => $domUsers445 === ['public/inc/api_admin.php', 'public/inc/headless.php']];
check(!in_array(false, $domParts445, true),
    'DOM extension: on a server without it (simulated: the two places that ask for it are told it is not there) reading or saving an administration section in the apps is refused with one clear sentence and nothing is saved, the rest of the API and the website page still work, and no other file of the site uses DOM'
    . (in_array(false, $domParts445, true) ? ': ' . json_encode([$domParts445, $domUsers445, [$st, $st2, $st3, $st4, $st5, $st6], substr($err, 0, 200)]) : ''));
check(preg_match('/extensions?[^\n]*\bdom\b/i', (string)file_get_contents($root . '/README.md')) === 1 && preg_match('/\bdom\b/', (string)file_get_contents($root . '/dist/make_dist.sh')) === 1,
    'DOM extension: the README and the install package\'s notes list dom among the PHP extensions the site needs');

// No form of the nineteen pages is left with a box the description lost.
$lost445 = [];
foreach ($ids445a as $s445) {
    $src445 = (string)file_get_contents($root . '/public/' . $s445 . '.php');
    if (preg_match_all('/<form\b.*?<\/form>/is', $src445, $fm445)) foreach ($fm445[0] as $form445) if (preg_match('/<table\b.*?<(input|select|textarea)\b(?![^>]*type="hidden")/is', $form445)) $lost445[] = $s445;
}
$apiSrc445 = (string)file_get_contents($root . '/public/inc/api_admin.php');
check(str_contains((string)file_get_contents($root . '/public/inc/headless.php'), "if (\$tag === 'table' && \$this->xp->query('.//input | .//select | .//textarea | .//button', \$c)->length === 0)")
    && str_contains($apiSrc445, "http_response_code(409);\n    header('Content-Type: application/json; charset=utf-8');\n    echo json_encode(['ok' => false, 'error' => 'That step makes a file to download, which is done on the website.', 'website_only' => true,\n        'url' =>")
    && str_contains($apiSrc445, "The confirmation code email could not be sent, so it cannot be confirmed that it is you right now. Nothing was changed. Try again in a few minutes"),
    'Form description: a table that holds boxes is walked (pages with one today: ' . (implode(', ', array_unique($lost445)) ?: 'none') . '); a step that turns out to make a download answers 409 with the website address; an email that cannot be sent is said plainly');
// Microsoft is offered as proof only while its sign-ins carry auth_time.
$db->exec("INSERT INTO settings (name, value) VALUES ('entra_enabled', '1'), ('entra_tenant_id', '11111111-2222-3333-4444-555555555555'), ('entra_client_id', '66666666-7777-8888-9999-000000000000') ON DUPLICATE KEY UPDATE value = VALUES(value)");
$oidB445 = $db->query('SELECT entra_oid FROM users WHERE id = 1')->fetchColumn();
$db->exec("UPDATE users SET entra_oid = 'v445a-synthetic-oid' WHERE id = 1");
$missB445 = $set445a('sso_auth_time_missing');
$db->exec("DELETE FROM settings WHERE name = 'sso_auth_time_missing'");
[$st, $d] = $req445a('GET', 'admin_proof_status');
$db->exec("INSERT INTO settings (name, value) VALUES ('sso_auth_time_missing', '2026-12-08') ON DUPLICATE KEY UPDATE value = VALUES(value)");
[$st2, $d2] = $req445a('GET', 'admin_proof_status');
$db->exec("DELETE FROM settings WHERE name IN ('entra_enabled', 'entra_tenant_id', 'entra_client_id', 'sso_auth_time_missing')");
if ($missB445 !== null) $db->prepare("INSERT INTO settings (name, value) VALUES ('sso_auth_time_missing', ?)")->execute([$missB445]);
$db->prepare('UPDATE users SET entra_oid = ? WHERE id = 1')->execute([$oidB445 ?: null]);
$authz445 = sso_authorize_params('c', 'https://example.invalid/sso.php', 's', 'n', true);
check($d['proof']['microsoft'] === true && $d2['proof']['microsoft'] === false && $authz445['prompt'] === 'login' && $authz445['max_age'] === '0',
    'Proof of identity: Microsoft is offered only while its sign-ins carry auth_time, and the server itself tells Microsoft to ask for the password again (prompt=login, max_age=0)');

/* ---- Carrying a session over from the server's folder: whole, this site's own, and not for ever ---- */
$adDir445 = $tmp . '/v445a-sessions'; $adOld445 = $tmp . '/v445a-oldsessions';
mkdir($adDir445, 0700); mkdir($adOld445, 0700);
$adId445 = fn(string $c): string => str_repeat($c, 26);
$adPut445 = function (string $id, string $body, int $mode = 0600) use ($adOld445): string { $f = $adOld445 . '/sess_' . $id; file_put_contents($f, $body); chmod($f, $mode); return $f; };
$adPut445($adId445('a'), 'csrf|s:4:"abcd";user_id|i:1;');
$adPut445($adId445('b'), 'cart|a:0:{}');                                   // another site's session on the same server
$adPut445($adId445('c'), 'user_id|i:1;', 0666);                            // anyone could have written it
symlink($adPut445($adId445('d'), 'user_id|i:1;'), $adOld445 . '/sess_' . $adId445('e'));   // a link, not a file
$adPut445($adId445('f'), 'user_id|i:1;' . str_repeat('x', 1048577));       // far larger than a session
mkdir($adOld445 . '/sess_' . $adId445('g'));
$adOk445 = cms_session_adopt($adDir445, $adOld445, $adId445('a'));
check($adOk445 && file_get_contents($adDir445 . '/sess_' . $adId445('a')) === 'csrf|s:4:"abcd";user_id|i:1;' && (fileperms($adDir445 . '/sess_' . $adId445('a')) & 0777) === 0600 && !file_exists($adOld445 . '/sess_' . $adId445('a'))
    && glob($adDir445 . '/*.tmp') === [] && (int)file_get_contents($adDir445 . '/.adopt-since') >= time() - 5
    && !cms_session_adopt($adDir445, $adOld445, $adId445('b')) && !cms_session_adopt($adDir445, $adOld445, $adId445('c')) && !cms_session_adopt($adDir445, $adOld445, $adId445('e'))
    && !cms_session_adopt($adDir445, $adOld445, $adId445('f')) && !cms_session_adopt($adDir445, $adOld445, $adId445('g'))
    && file_exists($adOld445 . '/sess_' . $adId445('b')) && file_exists($adOld445 . '/sess_' . $adId445('c')) && is_link($adOld445 . '/sess_' . $adId445('e')) && count(glob($adDir445 . '/sess_*')) === 1,
    'Sessions: a session is carried over whole and private, leaving no half-written file; a file that is not this site\'s session, that others could write, that is a link, a folder or far too large is left where it is');
// A session already in the site's folder is never replaced (link() does not overwrite).
file_put_contents($adDir445 . '/sess_' . $adId445('d'), 'user_id|i:7;');
check(!cms_session_adopt($adDir445, $adOld445, $adId445('d')) && file_get_contents($adDir445 . '/sess_' . $adId445('d')) === 'user_id|i:7;' && str_contains((string)file_get_contents($root . '/public/inc/core.php'), "\$placed = function_exists('link') && @link(\$tmp, \$to);")
    && str_contains((string)file_get_contents($root . '/public/inc/core.php'), 'if (!$placed && !@file_exists($to)) {'),
    'Sessions: a session already in the site\'s folder is never replaced by one carried over (with link(), which does not overwrite, or without it)');
unlink($adDir445 . '/sess_' . $adId445('d'));
// Three days after the folder was first used, nothing more is carried over.
file_put_contents($adDir445 . '/.adopt-since', (string)(time() - 3 * 86400 - 60));
$late445 = cms_session_adopt($adDir445, $adOld445, $adId445('d'));
file_put_contents($adDir445 . '/.adopt-since', (string)(time() - 3 * 86400 + 600));
check(!$late445 && cms_session_adopt($adDir445, $adOld445, $adId445('d')) && CMS_SESSION_ADOPT_DAYS === 3,
    'Sessions: carrying over ends three days after the site\'s own folder was first used');
// (round 2, S2-4) A request of the old code still has the session open: PHP keeps its file locked
// and writes the session into it when that request ends. Carrying over waits for it (the same
// lock), so what it writes last is carried too, not left in a removed file.
file_put_contents($tmp . '/v445a_oldreq.php', '<?php $h = fopen($argv[1], "c+"); flock($h, LOCK_EX); echo "held\n"; usleep(900000);'
    . ' ftruncate($h, 0); rewind($h); fwrite($h, "user_id|i:1;flash|s:22:\"written by the old one\";"); fflush($h); flock($h, LOCK_UN); fclose($h);');
$adPut445($adId445('k'), 'user_id|i:1;');
$oldReq445 = proc_open([PHP_BINARY, $tmp . '/v445a_oldreq.php', $adOld445 . '/sess_' . $adId445('k')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $oldPipes445);
$oldHeld445 = trim((string)fgets($oldPipes445[1]));
$t445 = microtime(true);
$adWait445 = cms_session_adopt($adDir445, $adOld445, $adId445('k'));
$waited445 = microtime(true) - $t445;
$oldErr445 = (string)stream_get_contents($oldPipes445[2]); fclose($oldPipes445[1]); fclose($oldPipes445[2]); proc_close($oldReq445);
// Two new requests for a session that is still open: the first to get the lock carries it over, the other leaves it alone.
$adPut445($adId445('l'), 'user_id|i:1;');
$oldReq445 = proc_open([PHP_BINARY, $tmp . '/v445a_oldreq.php', $adOld445 . '/sess_' . $adId445('l')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $oldPipes445);
fgets($oldPipes445[1]);
file_put_contents($tmp . '/v445a_adopt_now.php', "<?php\nconst CMS_SESSION_ADOPT_DAYS = 3;\n" . $fn445a('public/inc/core.php', 'cms_session_log') . $fn445a('public/inc/core.php', 'cms_session_adopt') . 'echo cms_session_adopt($argv[1], $argv[2], $argv[3]) ? "carried" : "left";');
$two445 = []; $twoPipes445 = [];
for ($i = 0; $i < 2; $i++) $two445[] = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $tmp . '/v445a_adopt_now.php', $adDir445, $adOld445, $adId445('l')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $twoPipes445[$i]);
$twoOut445 = [];
foreach ($two445 as $i => $pr445) { $twoOut445[] = (string)stream_get_contents($twoPipes445[$i][1]) . (string)stream_get_contents($twoPipes445[$i][2]); fclose($twoPipes445[$i][1]); fclose($twoPipes445[$i][2]); proc_close($pr445); }
fclose($oldPipes445[1]); fclose($oldPipes445[2]); proc_close($oldReq445);
sort($twoOut445);
check($oldHeld445 === 'held' && $oldErr445 === '' && $adWait445 && $waited445 > 0.5 && file_get_contents($adDir445 . '/sess_' . $adId445('k')) === 'user_id|i:1;flash|s:22:"written by the old one";'
    && !file_exists($adOld445 . '/sess_' . $adId445('k')) && (fileperms($adDir445 . '/sess_' . $adId445('k')) & 0777) === 0600
    && $twoOut445 === ['carried', 'left'] && file_get_contents($adDir445 . '/sess_' . $adId445('l')) === 'user_id|i:1;flash|s:22:"written by the old one";' && !file_exists($adOld445 . '/sess_' . $adId445('l')) && glob($adDir445 . '/*.tmp') === [],
    'Sessions: a session that a still-running request has open is carried over only after that request has written it (its last write comes too, ' . number_format($waited445, 2) . ' s waited); of two requests waiting for it, one carries it over and the other leaves it alone');

/* ---- Sessions can never cost a page (SA-1, SA-6, SA-7): a host without link(), without posix, with another session store, or where the folder cannot be used ---- */
$sessFns445 = "const CMS_SESSION_ADOPT_DAYS = 3;\n" . $fn445a('public/inc/core.php', 'cms_session_dir') . $fn445a('public/inc/core.php', 'cms_session_log') . $fn445a('public/inc/core.php', 'cms_session_adopt');
file_put_contents($tmp . '/v445a_adopt.php', "<?php\n" . $sessFns445 . 'echo json_encode(["adopted" => cms_session_adopt($argv[1], $argv[2], $argv[3]), "link" => function_exists("link"), "rename" => function_exists("rename"), "posix" => function_exists("posix_geteuid")]);');
$sessLog445 = $tmp . '/v445a-sessions.log';
$adRun445 = function (string $off, string $letter) use ($tmp, $child445a, $adDir445, $adOld445, $adId445, $adPut445, $sessLog445): array {
    @unlink($sessLog445);
    $adPut445($adId445($letter), 'csrf|s:4:"abcd";user_id|i:1;');
    [$code, $out, $err] = $child445a(['-d', 'disable_functions=' . $off, '-d', 'log_errors=1', '-d', 'error_log=' . $sessLog445, '-d', 'display_errors=stderr'], $tmp . '/v445a_adopt.php', [$adDir445, $adOld445, $adId445($letter)]);
    return [$code, json_decode($out, true), $err, is_file($sessLog445) ? array_values(array_filter(explode("\n", (string)file_get_contents($sessLog445)))) : []];
};
[$c1, $o1, $e1, $l1] = $adRun445('link', 'h');
[$c2, $o2, $e2, $l2] = $adRun445('link,rename', 'i');
[$c3, $o3, $e3, $l3] = $adRun445('posix_geteuid', 'j');
check($c1 === 0 && $o1 === ['adopted' => true, 'link' => false, 'rename' => true, 'posix' => function_exists('posix_geteuid')] && $e1 === '' && $l1 === []
    && file_get_contents($adDir445 . '/sess_' . $adId445('h')) === 'csrf|s:4:"abcd";user_id|i:1;' && (fileperms($adDir445 . '/sess_' . $adId445('h')) & 0777) === 0600 && !file_exists($adOld445 . '/sess_' . $adId445('h')),
    'Sessions: on a host that has switched link() off, a session is still carried over (copied, then moved into place), with no error and nothing logged');
check($c2 === 0 && ($o2['adopted'] ?? null) === false && $e2 === '' && count($l2) === 1 && str_contains($l2[0], 'Sessions: a session could not be carried over') && str_contains($l2[0], 'signs in again') && !str_contains($l2[0], $adId445('i')) && !str_contains($l2[0], $adDir445)
    && !file_exists($adDir445 . '/sess_' . $adId445('i')) && file_exists($adOld445 . '/sess_' . $adId445('i')) && glob($adDir445 . '/*.tmp') === [],
    'Sessions: where a session cannot be carried over at all, nothing is thrown: that person signs in again, no half-made file is left, and the error log gets one line without the session\'s id or a path');
check($c3 === 0 && ($o3['adopted'] ?? null) === true && ($o3['posix'] ?? null) === false && $e3 === '' && file_get_contents($adDir445 . '/sess_' . $adId445('j')) === 'csrf|s:4:"abcd";user_id|i:1;'
    && str_contains((string)file_get_contents($root . '/public/inc/core.php'), 'if ($mine === false || $st[\'uid\'] !== $mine) {'),
    'Sessions: without PHP\'s posix functions the owner of the old file is still checked (against a file this site has just written), and the site\'s own session is carried over');
// The lines of inc/bootstrap.php that choose where sessions are kept, run on their own with each kind of failure.
$boot445a = (string)file_get_contents($root . '/public/inc/bootstrap.php');
$bFrom445 = strpos($boot445a, '/* session storage: begin */'); $bTo445 = strpos($boot445a, '/* session storage: end */');
if ($bFrom445 === false || $bTo445 === false || substr_count($boot445a, "PHP_SAPI !== 'cli' && cfg('session_files')") !== 1) throw new RuntimeException('Test harness: could not find the session storage lines in inc/bootstrap.php.');
$bBlock445 = str_replace("PHP_SAPI !== 'cli' && cfg('session_files')", "cfg('session_files')", substr($boot445a, $bFrom445, $bTo445 - $bFrom445));
file_put_contents($tmp . '/v445a_boot.php', "<?php\n" . $sessFns445 . '$T = json_decode($argv[1], true); function cfg(string $k) { return $GLOBALS["T"]["cfg"][$k] ?? null; }' . "\n"
    . '$opened = null; if (!empty($T["handler"])) session_set_save_handler(new class implements SessionHandlerInterface { public function open(string $path, string $name): bool { $GLOBALS["opened"] = $path; return true; }'
    . ' public function close(): bool { return true; } public function read(string $id): string|false { return ""; } public function write(string $id, string $data): bool { return true; }'
    . ' public function destroy(string $id): bool { return true; } public function gc(int $max): int|false { return 0; } }, true);' . "\n"
    . 'session_name("cmssession"); if (!empty($T["id"])) { $_COOKIE["cmssession"] = $T["id"]; session_id($T["id"]); }' . "\n" . $bBlock445 . "\n"
    . 'echo json_encode(["active" => session_status() === PHP_SESSION_ACTIVE, "path" => ini_get("session.save_path"), "user" => $_SESSION["user_id"] ?? null, "gc" => ini_get("session.gc_probability") . "/" . ini_get("session.gc_divisor"), "opened" => $opened]);');
$sysSess445 = $tmp . '/v445a-system-sessions'; mkdir($sysSess445, 0700);
$bootRun445 = function (array $t, string $off = '') use ($tmp, $child445a, $sysSess445, $sessLog445): array {
    [$code, $out, $err] = $child445a(array_merge($off !== '' ? ['-d', 'disable_functions=' . $off] : [], ['-d', 'session.save_path=' . $sysSess445, '-d', 'session.save_handler=files', '-d', 'session.gc_probability=0', '-d', 'session.gc_divisor=777',
        '-d', 'session.use_strict_mode=0', '-d', 'session.use_cookies=1', '-d', 'log_errors=1', '-d', 'error_log=' . $sessLog445, '-d', 'display_errors=stderr']), $tmp . '/v445a_boot.php', [json_encode($t)]);
    return [$code, json_decode($out, true), $err];
};
$bootLog445 = fn(): array => is_file($sessLog445) ? array_values(array_filter(explode("\n", (string)file_get_contents($sessLog445)))) : [];
$bId445 = fn(string $c): string => str_repeat($c, 26);
// 1. As it should be, and the same with link() switched off: the site's folder, its own clean-up, the old session carried over.
$bGood445 = [];
foreach (['' => 'k', 'link' => 'l'] as $off445 => $c445) {
    $priv445a = $tmp . '/v445a-priv-' . $c445; mkdir($priv445a . '/uploads', 0700, true);
    file_put_contents($sysSess445 . '/sess_' . $bId445($c445), 'csrf|s:4:"abcd";user_id|i:1;'); chmod($sysSess445 . '/sess_' . $bId445($c445), 0600);
    @unlink($sessLog445);
    [$code, $o, $err] = $bootRun445(['cfg' => ['upload_dir' => $priv445a . '/uploads'], 'id' => $bId445($c445)], $off445);
    $bGood445[] = $code === 0 && $err === '' && $o === ['active' => true, 'path' => $priv445a . '/sessions', 'user' => 1, 'gc' => '1/100', 'opened' => null] && $bootLog445() === []
        && is_file($priv445a . '/sessions/sess_' . $bId445($c445)) && !file_exists($sysSess445 . '/sess_' . $bId445($c445)) && (fileperms($priv445a . '/sessions') & 0777) === 0700
        && str_contains((string)file_get_contents($priv445a . '/sessions/.htaccess'), 'Require all denied') ? 'ok' : json_encode([$code, $o, $err, $bootLog445()]);
}
check($bGood445 === ['ok', 'ok'], 'Sessions: the website keeps them in its own folder (closed to the web server\'s visitors by its own file), with its own clean-up, and a signed-in person stays signed in across the update, also where link() is switched off: ' . implode(' ', $bGood445));
// 2. The folder cannot be made (here the "private folder" is a file): the server's storage, one line in the log for that browser session, never an error.
file_put_contents($tmp . '/v445a-not-a-folder', 'x');
@unlink($sessLog445);
[$c1, $o1, $e1] = $bootRun445(['cfg' => ['upload_dir' => $tmp . '/v445a-not-a-folder/uploads'], 'id' => $bId445('m')]);
[$c2, $o2, $e2] = $bootRun445(['cfg' => ['upload_dir' => $tmp . '/v445a-not-a-folder/uploads'], 'id' => $bId445('m')]);
$l445 = $bootLog445();
check($c1 === 0 && $c2 === 0 && $e1 === '' && $e2 === '' && $o1 === ['active' => true, 'path' => $sysSess445, 'user' => null, 'gc' => '0/777', 'opened' => null] && $o2 === $o1
    && count($l445) === 1 && str_contains($l445[0], 'Sessions: the site\'s own sessions folder could not be made or written; the server\'s session storage is used instead.') && str_contains($l445[0], "'session_files' => 'system'"),
    'Sessions: where the site\'s folder cannot be made, pages are served from the server\'s own session storage with its own clean-up settings, and the error log gets one line for that browser session, not one a page');
// 3. The folder is there but a session cannot be started in it: the same.
$priv445a = $tmp . '/v445a-priv-n'; mkdir($priv445a . '/sessions/sess_' . $bId445('n'), 0700, true);
@unlink($sessLog445);
[$c1, $o1, $e1] = $bootRun445(['cfg' => ['upload_dir' => $priv445a . '/uploads'], 'id' => $bId445('n')]);
$l445 = $bootLog445();
check($c1 === 0 && $e1 === '' && $o1 === ['active' => true, 'path' => $sysSess445, 'user' => null, 'gc' => '0/777', 'opened' => null] && count($l445) === 1 && str_contains($l445[0], 'a session could not be started in the site\'s own sessions folder'),
    'Sessions: where a session cannot be started in the site\'s folder, the page is still served, from the server\'s storage, and that is logged once');
// 4. Another session store (Redis, memcached: here a stand-in handler), and the choice in config.php: left exactly as the server has them.
$priv445a = $tmp . '/v445a-priv-o'; mkdir($priv445a . '/uploads', 0700, true);
@unlink($sessLog445);
[$c1, $o1, $e1] = $bootRun445(['cfg' => ['upload_dir' => $priv445a . '/uploads'], 'id' => $bId445('o'), 'handler' => true]);
[$c2, $o2, $e2] = $bootRun445(['cfg' => ['upload_dir' => $priv445a . '/uploads', 'session_files' => 'system'], 'id' => $bId445('o')]);
check($c1 === 0 && $e1 === '' && $o1 === ['active' => true, 'path' => $sysSess445, 'user' => null, 'gc' => '0/777', 'opened' => $sysSess445] && $c2 === 0 && $e2 === '' && $o2 === ['active' => true, 'path' => $sysSess445, 'user' => null, 'gc' => '0/777', 'opened' => null]
    && !is_dir($priv445a . '/sessions') && $bootLog445() === [],
    'Sessions: a server that keeps sessions somewhere other than files is left as it is (its store is never handed a folder path), as is one whose config.php says session_files = system; neither makes the folder or logs anything');

/* ---- The DOM extension the apps' administration needs, and the guide ---- */
$inst445 = (string)file_get_contents($root . '/dist/install.php'); $health445 = (string)file_get_contents($root . '/public/system_health.php'); $guide445 = (string)file_get_contents($root . '/public/inc/staff_guide.php');
check(str_contains($inst445, "['pdo_mysql', 'mbstring', 'iconv', 'curl', 'zip', 'openssl', 'dom']") && str_contains($health445, "if (!extension_loaded('dom')) \$problems[] = ")
    && str_contains($health445, 'administration in the phone and Mac apps does not work') && extension_loaded('dom'),
    'DOM: the installer refuses a server without PHP\'s DOM extension, and System health names it as a problem when it is missing');
check(!str_contains($guide445, '<li>User administration.</li>') && str_contains($guide445, 'Administrators can do their work in the app too') && str_contains($guide445, 'the app asks for your password and a code again'),
    'Guide: the staff guide no longer says user administration is only on the website, and says the app asks for the password and a code again');

/* ---- The smaller additions of 4.45.0 ---- */
[$st, $d] = $req445a('GET', 'me');
check($st === 200 && $d['session_limits'] === ['app_idle_minutes' => 43200, 'app_max_minutes' => 129600, 'website_idle_minutes' => (int)$d['session_limits']['website_idle_minutes'], 'sign_in_code_minutes' => (int)$d['session_limits']['sign_in_code_minutes'], 'admin_proof_minutes' => 10]
    && $d['session_limits']['website_idle_minutes'] >= 5 && isset($d['perms'], $d['server_version']),
    'me: the session limits are given in minutes, beside everything it gave before');
$db->exec("INSERT INTO kb_articles (title, category, body, created_by) VALUES ('V445A Synthetic article', 'Guides', 'Synthetic body', 1), ('V445A Unsigned article', 'Guides', 'Synthetic body', NULL)");
[$st, $d] = $req445a('GET', 'kb_articles');
$kb445 = array_column($d['articles'] ?? [], null, 'title');
check($st === 200 && ($kb445['V445A Synthetic article']['author'] ?? null) === (string)$db->query('SELECT name FROM users WHERE id=1')->fetchColumn() && array_key_exists('author', $kb445['V445A Unsigned article']) && $kb445['V445A Unsigned article']['author'] === null
    && isset($kb445['V445A Synthetic article']['id'], $kb445['V445A Synthetic article']['updated_at']),
    'kb_articles: each article names its author (none for one without), beside what the list gave before');
[$st, $d] = $req445a('POST', 'voice_command', ['text' => 'V445A', 'context' => ['client_id' => 1]]);
[$st2, $d2] = $req445a('POST', 'add_note', ['client_id' => 1, 'subject' => 'V445A', 'body' => 'Synthetic', 'context' => ['client_id' => 1]]);
[$st3, $d3] = $req445a('POST', 'add_note', ['client_id' => 1, 'subject' => 'V445A', 'body' => 'Synthetic', 'post' => ['a' => 'b']]);
[$st4, $d4] = $req445a('POST', 'search', ['query' => ['a' => 'b']]);
check(($d['error'] ?? '') !== 'Invalid input.' && $st2 === 400 && $d2['error'] === 'Invalid input.' && $st3 === 400 && $st4 === 400,
    'voice_command: the record it was opened from may be sent as context; no other action takes a nested context, and only administration takes a nested form or query');
} finally {
    putenv('CMS_TEST_UPDATE_ROOT'); putenv('CMS_TEST_UPDATE_KEY'); putenv('CMS_TEST_UPDATES'); putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
    $db->prepare('UPDATE users SET role = ?, group_id = ?, password_hash = ?, totp_enabled = ?, totp_secret = ? WHERE id = 1')
        ->execute([$admin445a['role'], $admin445a['group_id'], $admin445a['password_hash'], $admin445a['totp_enabled'], $admin445a['totp_secret']]);
    $db->prepare('DELETE FROM api_tokens WHERE token_hash IN (?, ?)')->execute([hash('sha256', $tokA2445a), hash('sha256', $tokS445a)]);
    $db->exec('DELETE FROM settings');
    $restore445a = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings445a as $name => $value) $restore445a->execute([$name, $value]);
    $db->exec("DELETE FROM login_attempts");
    foreach (glob($tmp . '/updates/*') ?: [] as $f445) if (is_file($f445)) @unlink($f445);
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings445a, 'v445 administration: every setting is as it was before this file');
