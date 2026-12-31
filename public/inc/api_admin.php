<?php
declare(strict_types=1);
/*
 * Administration in the phone and Mac apps (4.45.0; the owner's decision, which reverses
 * 4.38.0's "administrator pages are on the website only"): everything an administrator does
 * on the website's administration pages, Software update, Database upgrade and System health
 * included. The installer stays on the website.
 *
 * Runs in api.php's scope once the caller's token is checked ($action, $input, $userId, $tok),
 * and after api.php has refused anyone without the Administration permission. Each action
 * ends with out() or fail().
 *
 * How it stays the website's: a section IS the website's page, run without a browser
 * (inc/headless.php). Reading one renders the page and describes its forms; saving one runs
 * the page's own POST handler. So the permission check, the validation, the guards against
 * locking everyone out, the audit entries (marked as from the app), the emails and every
 * message are the website's, and a page shows the apps only what it shows an administrator
 * in a browser: a stored secret is never printed by a page, so it is never in an answer.
 *
 * What the API adds on top, because a phone stays signed in for weeks where a browser is
 * signed out after minutes: a fresh proof of identity (admin_proof) before the steps listed in
 * inc/api_admin_policy.php (every save but a short list), by the same two factors as a
 * sign-in, or a new Microsoft sign-in.
 */
// Never run on its own (fetched by address): it is a part of api.php.
if (!function_exists('db') || !isset($action, $userId, $tok, $resolved) || !is_array($tok)) { http_response_code(404); exit; }
require_once __DIR__ . '/headless.php';
require_once __DIR__ . '/api_admin_policy.php';

/** The sections: page => [title, what it is for, group in the apps' list]. Each is the website
 *  page of the same name; every one needs the Administration permission there, as here. */
const API_ADMIN_SECTIONS = [
    'admin' => ['Administration', 'Add a team member, permission groups, weekly hours, billing details, note lock, record retention, scheduled reports', 'People and organisation'],
    'users' => ['User management', 'Edit an account, reset sign-in methods, sign phones out, transfer a caseload, deactivate or delete', 'People and organisation'],
    'offices' => ['Offices', 'Your locations, each with its address, phone and time zone', 'People and organisation'],
    'settings' => ['Settings', 'Time zone, email, addresses, sign-in limits, branding, privacy notice, updates, meetings, text messages, QuickBooks, security', 'System'],
    'lists' => ['Lists and time limits', 'The choices offered in forms, and the time limits', 'Forms and wording'],
    'wording' => ['Public wording', 'The words clients and referrers read on the public pages', 'Forms and wording'],
    'email_templates' => ['Email templates', 'The emails the system sends', 'Forms and wording'],
    'referral_settings' => ['Referral form settings', 'What the public referral form asks', 'Forms and wording'],
    'custom_fields' => ['Custom fields', 'Your own fields on client records', 'Forms and wording'],
    'funding_agencies' => ['Funding agencies', 'The agencies that pay for services, and their billing details', 'Billing'],
    'pricing' => ['Pricing rules', 'Rates, the sliding fee and the other pricing rules', 'Billing'],
    'qbo' => ['QuickBooks Online', 'The connection to QuickBooks, and sending invoices to it', 'Billing'],
    'sms' => ['Text messages', 'Text message options, and a test message', 'Connections'],
    'ai' => ['AI assistant', 'Turn the AI assistant on or off, choose its provider, and session recording in the apps', 'Connections'],
    'federation' => ['Microsoft sign-in', 'Sign in with Microsoft work accounts (Microsoft Entra ID federation)', 'Connections'],
    'phone_apps' => ['Phone apps', 'The names and app ID of your own phone and Mac apps', 'Connections'],
    'system_health' => ['System health', 'Scheduled jobs, backups, email, security checks', 'System'],
    'update' => ['Software update', 'Check for a new version, read what it changes, and install it', 'System'],
    'upgrade' => ['Database upgrade', 'Apply the database changes a new version needs', 'System'],
];

/** Steps the apps hand to the website, in the browser: [page, posted name] => why. */
const API_ADMIN_WEBSITE_ONLY = [
    'phone_apps' => ['download_kit' => 'The app kit is a zip file for a computer. Open Phone apps on the website to save these details and download it.'],
];

/** Steps that admin_save does not run because another action does them with more care:
 *  [page, posted name] => what to say. Installing an update and putting the previous files
 *  back go through admin_update, which needs the plain yes and the version the person was
 *  shown, refuses while another install runs, and keeps the result for admin_update_status. */
const API_ADMIN_OTHER_ACTION = [
    'update' => [
        'install' => 'Install an update from Software update in the app: it names the version you were shown and asks you to confirm. Nothing was changed.',
        'restore_previous' => 'Put the previous files back from Software update in the app, which asks you to confirm. Nothing was changed.',
    ],
];

/** How long a proof of identity lasts, and how long the password step waits for its code. */
const API_ADMIN_PROOF_SECONDS = 600;
/** Saves and page reads per administrator in ten minutes. */
const API_ADMIN_RATE = 300;

const API_ADMIN_PROOF_NEEDED_MSG = 'Confirm it is you first: this change needs your password and a code again. Nothing was changed.';
const API_ADMIN_LOCKED_MSG = 'Too many incorrect passwords. Wait 15 minutes, then try again.';
const API_ADMIN_SIGNED_OUT_MSG = 'Too many incorrect passwords, so you were signed out to protect your account. Sign in again; you can retry this change after 15 minutes.';

const API_ADMIN_CODE_LOCKED_MSG = 'Too many incorrect codes. Wait 15 minutes, then start again with your password. Nothing was changed.';
/** Wrong codes an account may send in 15 minutes (as wrong passwords: reauth_password()). */
const API_ADMIN_CODE_TRIES = 5;
/** Confirmation codes emailed to one account in an hour (an account without an authenticator
 *  app). A code is emailed only after the right password, and each proves one thing once, so
 *  this is how many proofs such an administrator can give in an hour: several steps use a proof
 *  up, and five an hour stopped real work (adding six team members). What stops guessing is not
 *  this number but API_ADMIN_CODE_TRIES, which no number of emailed codes raises. Twelve is
 *  still fewer than the sign-in page sends the same mailbox (5 in 15 minutes). */
const API_ADMIN_MAIL_CODES_PER_HOUR = 12;
/** Test emails one administrator may send from the apps in an hour (they go to their own address). */
const API_ADMIN_TEST_MAILS_PER_HOUR = 5;
/** How many minutes an emailed confirmation code works. The one place this is decided: the
 *  email's words, the reply's code_expires_minutes and the check itself all come from here. It
 *  is the site's "sign-in codes last this many minutes", and never longer than the password
 *  step waits for its code (API_ADMIN_PROOF_SECONDS): a code promised for 30 minutes used to
 *  stop working after 10. */
function api_admin_code_minutes(): int {
    $set = (int)cfg('otp_expiry_minutes');
    return max(1, min(intdiv(API_ADMIN_PROOF_SECONDS, 60), $set > 0 ? $set : 10));
}

/** The emailed codes of a proof state that still stand, newest first: [[hash, until], ...].
 *  Every code works until the time its own email gave, so asking for another one (a second
 *  password step, "send it again") never turns the code already in the mailbox into a wrong
 *  try. There are never more of them than API_ADMIN_MAIL_CODES_PER_HOUR, a code is only ever
 *  emailed after the right password, and wrong tries keep their own limit whatever is sent. */
function api_admin_codes_pending(array $state, int $now): array {
    $all = [];
    if (is_string($state['code_hash'] ?? null)) $all[] = [$state['code_hash'], (int)($state['code_until'] ?? 0)];
    foreach ((array)($state['code_earlier'] ?? []) as $c) if (is_array($c) && is_string($c[0] ?? null)) $all[] = [$c[0], (int)($c[1] ?? 0)];
    return array_slice(array_values(array_filter($all, fn(array $c): bool => $c[1] > $now)), 0, API_ADMIN_MAIL_CODES_PER_HOUR);
}

/** Those codes as they are kept in the state: the newest as code_hash and code_until, the others as code_earlier. */
function api_admin_codes_state(array $codes): array {
    if (!$codes) return [];
    $newest = array_shift($codes);
    return ['code_hash' => $newest[0], 'code_until' => $newest[1]] + ($codes ? ['code_earlier' => array_values($codes)] : []);
}

/** A page that stopped part way through a posted step: with PHP's own fatal error (its time or
 *  memory limit) or with an error it threw. Never "Nothing was saved": what the page had done
 *  before it stopped stays done. */
const API_ADMIN_HALF_DONE_MSG = 'That step stopped part way with a server error, so it may be half done. Open the section again, or the website, and check what was saved before you try again.';
/** A page that stopped while it was only being read. */
const API_ADMIN_READ_FAILED_MSG = 'That section could not be opened because of a server error. Nothing was changed. Try again, or use the website.';
/** A save the page did not act on: it ran none of its steps (a step name it does not have, or a
 *  form sent without the part of its address that says what to change). */
const API_ADMIN_NOTHING_DONE_MSG = 'Nothing was changed: the page did not act on what was sent. Open the section again and try once more, or use the website.';

/** A button's "needs proof" mark: its form's hidden names and its own. */
function api_admin_button_needs_proof(string $page, array $post): bool { return api_admin_post_needs_proof($page, $post); }

/* ---------- Proof of identity: for this app session, and only for the holder of its proof id ---------- */

function api_admin_proof_key(int $tokenId): string { return 'admin_proof_' . $tokenId; }

function api_admin_proof_state(int $tokenId): array {
    $q = db()->prepare('SELECT value FROM settings WHERE name = ?');
    $q->execute([api_admin_proof_key($tokenId)]);
    $s = json_decode((string)$q->fetchColumn(), true);
    return is_array($s) ? $s : [];
}

function api_admin_proof_save(int $tokenId, array $state): void {
    if (!$state) { db()->prepare('DELETE FROM settings WHERE name = ?')->execute([api_admin_proof_key($tokenId)]); return; }
    set_setting(api_admin_proof_key($tokenId), (string)json_encode($state));
}

/** The proof id the app sent: in the X-Admin-Proof header, or as proof_id in the body. Never in the address. */
function api_admin_sent_proof_id(array $input): string {
    $v = $_SERVER['HTTP_X_ADMIN_PROOF'] ?? ($input['proof_id'] ?? '');
    return is_string($v) && preg_match('/^[a-f0-9]{64}$/D', $v) ? $v : '';
}

/** Whether the app holds the id this state was made with (only its hash is kept). */
function api_admin_proof_id_ok(array $state, string $sent): bool {
    return $sent !== '' && is_string($state['id_hash'] ?? null) && hash_equals($state['id_hash'], hash('sha256', $sent));
}

/** An audit entry that cannot be used to flood the log: at most 10 of a kind per account in ten minutes. */
function api_admin_audit_limited(int $userId, string $action, string $detail): void {
    $key = 'admin-audit:' . $action . ':' . $userId;
    if (api_throttle_count($key, 600) >= 10) return;
    api_throttle_record($key);
    audit($userId, $action, 'user', $userId, mb_substr($detail, 0, 200) . api_via_suffix());
}

/** Seconds until one more event may be recorded under $key when at most $limit are allowed in
 *  $window seconds: 0 when there is room now. */
function api_admin_wait_seconds(string $key, int $window, int $limit): int {
    // The $limit-th newest event in the window: there is room again once it is older than the window.
    $q = db()->prepare('SELECT TIMESTAMPDIFF(SECOND, attempted_at, NOW()) FROM login_attempts WHERE email = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL ? SECOND)
        ORDER BY attempted_at DESC, id DESC LIMIT 1 OFFSET ' . max(0, $limit - 1));
    $q->execute([$key, $window]);
    $age = $q->fetchColumn();
    return $age === false ? 0 : max(1, $window - (int)$age);
}

/** A wait as a person says it: "in about 14 minutes, at 3:42 pm" (the site's time zone). */
function api_admin_wait_words(int $seconds): string {
    $minutes = (int)ceil($seconds / 60);
    return ($minutes <= 1 ? 'in about a minute' : 'in about ' . $minutes . ' minutes') . ', at ' . date('g:i a', time() + $seconds);
}

/** The account's facts the proof depends on. */
function api_admin_proof_user(int $userId): array {
    $q = db()->prepare('SELECT * FROM users WHERE id = ? AND is_active = 1');
    $q->execute([$userId]);
    $u = $q->fetch();
    if (!$u) fail('Session expired — sign in again.', 401);
    return $u;
}

/** What the apps show before asking: whether identity is proved now, and how this account proves it.
 *  Without the proof id the session is never said to be proved. */
function api_admin_proof_status(int $tokenId, array $u, string $sentId = ''): array {
    $s = api_admin_proof_state($tokenId);
    $mine = api_admin_proof_id_ok($s, $sentId);
    $left = $mine ? max(0, (int)($s['until'] ?? 0) - time()) : 0;
    $seed = api_seed_state($u);
    // Microsoft is offered only while its sign-ins carry auth_time (sso.php notes when one did
    // not): without the claim the proof would be refused every time.
    $ms = entra_cfg() !== null && trim((string)($u['entra_oid'] ?? '')) !== '' && (string)(setting('sso_auth_time_missing') ?? '') === '';
    // The code is awaited: said to this app session without the id (it is no secret and unlocks
    // nothing), so the app can come back from the mail or authenticator app to the code box.
    $waiting = (int)($s['pw_until'] ?? 0) > time() && (int)($s['until'] ?? 0) <= time() && (!isset($s['code_until']) || (int)$s['code_until'] > time());
    return ['proved' => $left > 0, 'seconds_left' => $left, 'lasts_minutes' => intdiv(API_ADMIN_PROOF_SECONDS, 60),
        // password, then a code: from the authenticator app when the account has one, else emailed.
        'code_kind' => $seed === 'none' ? 'email' : 'authenticator',
        'code_waiting' => $waiting, 'code_seconds_left' => $waiting ? max(0, min((int)$s['pw_until'], (int)($s['code_until'] ?? PHP_INT_MAX)) - time()) : 0,
        'microsoft' => $ms];
}

/** Stop here unless identity was proved in the last ten minutes on this app session, by the app
 *  that holds the proof id. $what names the step for the audit log. */
function api_admin_require_proof(int $tokenId, array $u, string $sentId, string $what): void {
    $st = api_admin_proof_status($tokenId, $u, $sentId);
    if ($st['proved']) return;
    api_admin_audit_limited((int)$u['id'], 'admin.proof_required', 'refused without a fresh proof of identity: ' . $what);
    // 403, not 401: the apps sign in again after a 401, and this is not a sign-in.
    out(['ok' => false, 'error' => API_ADMIN_PROOF_NEEDED_MSG, 'proof_required' => true, 'proof' => $st], 403);
}

/* ---------- The request's section ---------- */

/** A page's query as the page reads it: plain text values only. */
function api_admin_query(mixed $raw): array {
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $k => $v) {
        if (!is_string($k) || !preg_match('/^[A-Za-z0-9_]{1,40}$/', $k) || $k === 'lang') continue;
        if (is_int($v) || is_float($v)) $v = (string)$v;
        if (is_string($v) && strlen($v) <= 500) $out[$k] = $v;
    }
    return $out;
}

/** A posted form as a browser sends it: text, or lists of text. true is "1" (a ticked box whose
 *  value the app did not send), false and null are a box left unticked (not sent at all). */
function api_admin_post(mixed $raw, int $depth = 0): array {
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $k => $v) {
        if ($v === null || $v === false) continue;
        if ($v === true) $v = '1';
        if (is_int($v) || is_float($v)) $v = (string)$v;
        if (is_array($v)) { if ($depth < 2) $out[$k] = api_admin_post($v, $depth + 1); continue; }
        if (is_string($v)) $out[$k] = $v;
    }
    if ($depth > 0) return $out;
    unset($out['csrf'], $out['csrf_uid']);
    // Read as PHP reads a browser's form, so a field sent under its own name ("feat[draft]",
    // "roles[]") lands where the page looks for it, as does the same thing sent nested.
    parse_str(http_build_query($out), $parsed);
    return $parsed;
}

/** Uploaded pictures ({field: {name, data (base64)}}) as PHP's $_FILES, in temporary files removed at the end. */
function api_admin_files(mixed $raw): array {
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $field => $f) {
        if (!is_string($field) || !preg_match('/^[A-Za-z0-9_]{1,40}$/', $field) || !is_array($f) || !is_string($f['data'] ?? null)) continue;
        $bytes = base64_decode($f['data'], true);
        if ($bytes === false || $bytes === '') fail_field($field, 'That file could not be read. Choose it again.');
        $tmp = tempnam(sys_get_temp_dir(), 'cmsadm');
        if ($tmp === false || file_put_contents($tmp, $bytes) !== strlen($bytes)) fail('The file could not be received. Nothing was saved.', 500);
        register_shutdown_function(static function () use ($tmp): void { @unlink($tmp); });
        $out[$field] = ['name' => basename(is_string($f['name'] ?? null) ? $f['name'] : 'upload'), 'type' => '', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
    }
    return $out;
}

/** Where a page was going, for the apps: [section or null, query, anchor]. */
function api_admin_target(?string $to): ?array {
    if ($to === null || $to === '') return null;
    $p = parse_url($to);
    $page = is_array($p) && !empty($p['path']) ? basename((string)$p['path'], '.php') : '';
    $q = [];
    if (is_array($p) && isset($p['query'])) parse_str((string)$p['query'], $q);
    return ['section' => isset(API_ADMIN_SECTIONS[$page]) ? $page : null, 'page' => $page,
        'query' => (object)headless_query_text($q), 'anchor' => is_array($p) && isset($p['fragment']) ? (string)$p['fragment'] : null];
}

/** The user as require_login() gives a page. */
function api_admin_page_user(int $userId, array $resolved): array {
    $u = api_admin_proof_user($userId);
    return ['id' => (int)$u['id'], 'name' => (string)$u['name'], 'email' => (string)$u['email'], 'role' => (string)$u['role'],
        'perms' => $resolved['perms'], 'scoped' => $resolved['scoped'], 'group' => $resolved['group'] ?? null];
}

/** Mark the buttons whose step is done on the website (a download), wherever a form sits. */
function api_admin_mark_website_only(array &$node): void {
    if (isset($node['actions'], $node['section']) && is_array($node['actions'])) {
        foreach ($node['actions'] as &$a) {
            $why = API_ADMIN_WEBSITE_ONLY[(string)$node['section']][(string)($a['name'] ?? '')] ?? null;
            if ($why !== null) $a += ['website_only' => true, 'reason' => $why, 'url' => rtrim((string)cfg('base_url'), '/') . '/' . $node['section'] . '.php'];
        }
        unset($a);
    }
    foreach ($node as &$child) if (is_array($child)) api_admin_mark_website_only($child);
}

/** The answer when a page ended the request itself (headless_run()'s $onExit). $saving: a form
 *  was posted to it. $fatal: PHP stopped it. */
function api_admin_page_ended(string $section, bool $saving, bool $fatal): never {
    headless_reset_headers($fatal);
    if ($fatal) {
        // The page died part way (PHP's time or memory limit, a fatal error): said as that,
        // never as a download. What it had done before it died stays done.
        headless_fatal_status();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $saving ? API_ADMIN_HALF_DONE_MSG : API_ADMIN_READ_FAILED_MSG]);
        exit;
    }
    // The page ended the request itself (a file download): that step is the website's.
    // (409 with website_only and url, as for the steps known beforehand to be the website's.)
    http_response_code(409);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'That step makes a file to download, which is done on the website.', 'website_only' => true,
        'url' => rtrim((string)cfg('base_url'), '/') . '/' . $section . '.php']);
    exit;
}

/** The names of the page's own steps among what was posted (names the page tests for, never a
 *  value and never a name the page does not know): for the audit and error logs. */
function api_admin_step_names(string $section, ?array $post): string {
    return implode(', ', array_slice(array_values(array_intersect(array_map('strval', array_keys($post ?? [])), api_admin_page_tests($section))), 0, 6));
}

/** Run a section's page and give its outcome, with its drawn form when it drew one. */
function api_admin_run(string $section, array $query, ?array $post, array $files, array $pageUser): array {
    $file = dirname(__DIR__) . '/' . $section . '.php';
    $saving = $post !== null;
    try {
        $r = headless_run($file, $section, $query, $post, $files, $pageUser, static function (bool $fatal = false) use ($section, $saving): never {
            api_admin_page_ended($section, $saving, $fatal);
        });
    } catch (Throwable $e) {
        // The page threw. api.php's last-resort answer (api_exception_out) takes it from here,
        // told which page and which of its steps it was (for the error log and System health)
        // and what to say: a posted step may be half done, whatever kind of error ended it.
        $GLOBALS['API_PAGE_THREW'] = ['page' => $section, 'step' => str_replace(', ', ',', api_admin_step_names($section, $post)),
            'answer' => $saving ? API_ADMIN_HALF_DONE_MSG : API_ADMIN_READ_FAILED_MSG];
        throw $e;
    }
    $messages = array_map(fn($f) => ['text' => (string)($f['msg'] ?? ''), 'type' => in_array($f['type'] ?? '', ['error', 'info'], true) ? (string)$f['type'] : 'success'], $r['flashes']);
    $r['messages'] = $messages;
    $r['view'] = null;
    if ($r['redirect'] === null && class_exists('DOMDocument')) {
        $r['view'] = headless_describe($r['html'], $section, array_keys(API_ADMIN_SECTIONS), (string)cfg('base_url'), 'api_admin_button_needs_proof');
        api_admin_mark_website_only($r['view']['blocks']);
    }
    unset($r['html']);
    return $r;
}

/** One sentence from several messages of a kind. */
function api_admin_join(array $messages, array $types): string {
    return implode(' ', array_column(array_filter($messages, fn($m) => in_array($m['type'], $types, true)), 'text'));
}

/** The answer to a read. */
function api_admin_read_out(string $section, array $query, array $r, array $proof): never {
    if ($r['redirect'] !== null) {
        // The page sent the person elsewhere instead of drawing itself: say why, as it does.
        $why = api_admin_join($r['messages'], ['error', 'info', 'success']) ?: 'That page is not available.';
        $to = api_admin_target($r['redirect']);
        out(['ok' => false, 'error' => $why, 'next' => $to !== null && $to['section'] !== null ? $to : null], ($to['page'] ?? '') === 'index' ? 403 : 404);
    }
    out(['ok' => true, 'section' => $section, 'query' => (object)$query, 'title' => $r['view']['title'] !== '' ? $r['view']['title'] : API_ADMIN_SECTIONS[$section][0],
        'messages' => $r['messages'], 'blocks' => $r['view']['blocks'], 'proof' => $proof]);
}

/**
 * What a page's run of a posted form came to: 'refused' (its own error message or field
 * errors), 'done' (it said so in a message, or it is a step that answers in the page it draws:
 * $drawsResult), or 'nothing' (no message, no error: it ran none of its steps, whether it then
 * drew itself or went to another page without a word). Only 'done' is answered ok.
 */
function api_admin_outcome(array $r, bool $drawsResult = false): string {
    if ($r['errors'] || api_admin_join($r['messages'], ['error']) !== '') return 'refused';
    if (api_admin_join($r['messages'], ['success', 'info']) !== '') return 'done';
    return $drawsResult && $r['redirect'] === null && $r['view'] !== null ? 'done' : 'nothing';
}

/** The answer to a save: the page's own messages, its field errors by field id, and where it went.
 *  $drawsResult: the step answers in the page it draws (inc/api_admin_policy.php). */
function api_admin_save_out(string $section, array $query, array $r, array $extra = [], bool $drawsResult = false): never {
    $errors = $r['errors'];
    $errorText = api_admin_join($r['messages'], ['error']);
    $to = api_admin_target($r['redirect']);
    $refusedAccess = $to !== null && in_array($to['page'], ['index', 'login'], true) && $errorText !== '';
    $next = $to !== null && $to['section'] !== null ? $to : ($r['redirect'] === null ? null : ['section' => $section, 'page' => $section, 'query' => (object)$query, 'anchor' => null]);
    $body = ['messages' => $r['messages'], 'next' => $next] + ($r['view'] !== null ? ['title' => $r['view']['title'], 'blocks' => $r['view']['blocks']] : []) + $extra;
    if ($errors || $errorText !== '') {
        // The summary line, then each field's own message (the website's error summary and inline errors).
        $summary = $errorText !== '' ? $errorText : (count($errors) === 1 ? (string)reset($errors) : 'Nothing was saved. ' . count($errors) . ' things need fixing: ' . implode(' ', $errors));
        out(['ok' => false, 'error' => $summary, 'errors' => (object)$errors] + $body, $refusedAccess ? 403 : 422);
    }
    // The page ran none of its steps and saved nothing: said plainly, never as "Done".
    if (api_admin_outcome($r, $drawsResult) === 'nothing') out(['ok' => false, 'error' => API_ADMIN_NOTHING_DONE_MSG, 'errors' => (object)[]] + $body, 422);
    $message = api_admin_join($r['messages'], ['success', 'info']);
    out(['ok' => true, 'message' => $message !== '' ? $message : 'Done. The result is on the page.'] + $body);
}

/* ---------- Software update: what the apps read without running a page ---------- */

function api_admin_update_job(): ?array {
    $j = json_decode((string)(setting('app_update_job') ?? ''), true);
    return is_array($j) ? $j : null;
}

/** Replace the update job record only if it still holds exactly $expect (null: no record; a
 *  null $new removes it). False when another request has written it since, and then nothing
 *  is changed: two installs started at the same moment cannot write over each other's record. */
function api_admin_update_job_swap(?string $expect, ?string $new): bool {
    if ($expect === $new) return true;
    if ($expect === null) {
        try { db()->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute(['app_update_job', (string)$new]); return true; }
        catch (PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) === 1062) return false; throw $e; }
    }
    $q = $new === null ? db()->prepare('DELETE FROM settings WHERE name = ? AND BINARY value = ?') : db()->prepare('UPDATE settings SET value = ? WHERE name = ? AND BINARY value = ?');
    $q->execute($new === null ? ['app_update_job', $expect] : [$new, 'app_update_job', $expect]);
    return $q->rowCount() === 1;
}

/** How long an install may take before a job still marked "running" is taken as cut off. */
const API_ADMIN_INSTALL_SECONDS = 900;

/** Whether an install seems to be running in another request right now. It only reads: the
 *  updater's own lock is never touched here, so asking cannot make an install fail. */
function api_admin_update_running(?array $job = null): bool {
    $job ??= api_admin_update_job();
    $started = $job !== null && ($job['state'] ?? '') === 'running' ? (int)strtotime((string)($job['started_at'] ?? '')) : 0;
    if ($started > time() - API_ADMIN_INSTALL_SECONDS) return true;
    // An install started on the website: its marker is there while files are being replaced.
    $marker = updater_marker();
    return is_file($marker) && (int)@filemtime($marker) > time() - 120;
}

/** Software update as update.php and Administration show it, as facts. Nothing is changed. */
function api_admin_update_status(): array {
    require_once __DIR__ . '/updater.php';
    $latest = setting('update_latest');
    $newer = $latest !== null && version_compare($latest, APP_VERSION, '>');
    $pending = (string)(setting('update_downloaded') ?? '');
    $zip = $pending !== '' ? updater_dir() . '/cms-update-' . $pending . '.zip' : '';
    $package = null;
    if ($zip !== '' && is_file($zip) && version_compare($pending, APP_VERSION, '>')) {
        try {
            $plan = updater_inspect($zip);
            $package = ['version' => (string)$plan['version'], 'notes' => (string)$plan['notes'], 'website_files' => count($plan['docroot']), 'job_files' => count($plan['cron']),
                'files_removed' => count($plan['remove']), 'kept' => array_values($plan['kept']), 'problems' => array_values($plan['problems']), 'can_install' => !$plan['problems'],
                'summary' => 'It replaces ' . count($plan['docroot']) . ' website files' . ($plan['cron'] ? ' and ' . count($plan['cron']) . ' scheduled-job files' : '')
                    . ($plan['remove'] ? ', removes ' . count($plan['remove']) . ' old ones' : '') . ', and applies any database changes the new version needs. The current files are copied first, and put back if anything fails. Your settings, uploads, icons and configuration are not touched.'];
        } catch (RuntimeException $e) {
            $package = ['version' => $pending, 'notes' => '', 'problems' => [$e->getMessage()], 'can_install' => false];
        }
    }
    $dumps = glob(dirname((string)cfg('upload_dir')) . '/backups/cms_*.sql.gz') ?: [];
    rsort($dumps);
    $newest = $dumps ? (int)filemtime($dumps[0]) : null;
    $marker = is_file(updater_marker()) ? (array)json_decode((string)file_get_contents(updater_marker()), true) : null;
    $job = api_admin_update_job();
    // The job says it finished (its request records the end, even when it dies: see admin_update).
    if ($job !== null && ($job['state'] ?? '') === 'running' && (string)($job['to'] ?? '') !== '' && version_compare(APP_VERSION, (string)$job['to'], '>=')) {
        $job['state'] = 'done'; $job['message'] = 'Updated to version ' . APP_VERSION . '.';
    }
    $running = api_admin_update_running($job);
    if ($job !== null && ($job['state'] ?? '') === 'running' && !$running) {
        // It was started and is no longer running, and never recorded how it ended.
        $job['state'] = (string)($job['to'] ?? '') !== '' && version_compare(APP_VERSION, (string)$job['to'], '>=') ? 'done' : 'interrupted';
        $job['message'] = $job['state'] === 'done' ? 'Updated to version ' . APP_VERSION . '.'
            : ($marker !== null ? 'The install was cut off part way. Put the previous files back, then try again.' : 'The install stopped before any file was replaced. Nothing on the site was changed. Try again.');
    }
    if ($job !== null) unset($job['by'], $job['run']);
    $behind = updater_db_behind();
    // What the new version changes is said once: when its signed package is here and carries its
    // own notes, those are the ones (as on the website), not also the notes of the announcement.
    $sameAsPackage = $newer && $package !== null && (string)$package['version'] === (string)$latest && trim((string)$package['notes']) !== '';
    return [
        'installed_version' => APP_VERSION,
        'source' => update_source() === 'github' ? 'github' : (update_source() === 'off' ? 'off' : 'list'),
        // One-button installs need the publisher's signed GitHub releases (Settings, Updates: github).
        'one_button' => updater_enabled(),
        'available_version' => $newer ? $latest : null,
        'available_notes' => $newer && !$sameAsPackage ? (string)(setting('update_notes') ?? '') : '',
        'last_checked' => update_checked_words() !== '' ? update_checked_words() : null,
        'package' => $package,
        'database' => ['version' => db_schema_version(), 'needed' => DB_SCHEMA_VERSION, 'upgrade_needed' => $behind !== null, 'message' => $behind],
        'backup' => ['newest' => $newest ? date('F j, Y \a\t g:i a', $newest) : null, 'fresh' => $newest !== null && $newest >= time() - 86400,
            'message' => ($newest ? 'The newest database backup on the server was made ' . date('F j, Y \a\t g:i a', $newest) . '.' : 'No database backup was found on the server.')
                . (!$newest || $newest < time() - 86400 ? ' Make a fresh copy first (download the database from your hosting control panel).' : '')],
        'interrupted' => $marker !== null ? ['from' => (string)($marker['from'] ?? ''), 'to' => (string)($marker['to'] ?? ''), 'at' => (string)($marker['at'] ?? '')] : null,
        'installing' => $running,
        'job' => $job,
        // The site does not record which app build a release needs: the apps compare
        // me.server_version with their own version. Null until a release says.
        'minimum_app_build' => null,
    ];
}

/* ====================================================================================
   The actions
   ==================================================================================== */

// 4.49.0: inc/api_pages.php (website pages in the apps) uses the functions above and runs none of these actions.
/** Whether this PHP can describe a page from its HTML (the DOM extension; inc/api_pages.php asks too). */
function api_admin_has_dom(): bool { return class_exists('DOMDocument'); }

if (!str_starts_with($action, 'admin_')) return;

$adminUser = api_admin_proof_user($userId);
$adminTokenId = (int)$tok['id'];
// The limits here are counted for this app session (this phone or Mac), not for the account:
// a copied token that floods them cannot shut the administrator's own devices out. (What stops
// guessing is counted for the account, whichever device asks: wrong passwords and wrong codes.)
$adminRateKey = 'admin-api-' . $userId . '-' . $adminTokenId;
$adminProofId = api_admin_sent_proof_id($input);
if (api_throttle_count($adminRateKey, 600) >= API_ADMIN_RATE) fail('Too many administration requests from this device in the last ten minutes. Wait a few minutes, then try again.', 429);
api_throttle_record($adminRateKey);
$adminWrites = ['admin_save', 'admin_proof', 'admin_update'];
if (in_array($action, $adminWrites, true) && $_SERVER['REQUEST_METHOD'] !== 'POST') fail('Use POST for changes.', 405);

// A page is described from its HTML, which needs PHP's DOM extension (part of nearly every PHP).
if (in_array($action, ['admin_section', 'admin_save'], true) && !api_admin_has_dom()) {
    fail('Administration in the app needs PHP\'s DOM extension, which this server does not have. Ask your host to turn it on, or use the website. Nothing was changed.', 501);
}

switch ($action) {
    case 'admin_sections': {
        $sections = [];
        foreach (API_ADMIN_SECTIONS as $id => [$title, $summary, $group]) $sections[] = ['id' => $id, 'title' => $title, 'summary' => $summary, 'group' => $group];
        out(['ok' => true, 'sections' => $sections,
            'website_only' => [
                ['title' => 'Installer', 'reason' => 'A new installation is set up on the website.'],
                ['title' => 'Connect QuickBooks', 'reason' => 'QuickBooks asks you to sign in to Intuit in a browser: open QuickBooks Online on the website and connect there. The app shows whether it is connected, sends invoices and disconnects.', 'url' => rtrim((string)cfg('base_url'), '/') . '/qbo.php'],
                ['title' => 'Download the app kit', 'reason' => API_ADMIN_WEBSITE_ONLY['phone_apps']['download_kit'], 'url' => rtrim((string)cfg('base_url'), '/') . '/phone_apps.php'],
            ],
            'proof' => api_admin_proof_status($adminTokenId, $adminUser, $adminProofId)]);
    }

    case 'admin_proof_status':
        out(['ok' => true, 'proof' => api_admin_proof_status($adminTokenId, $adminUser, $adminProofId)]);

    case 'admin_proof': {
        // Its own, smaller limit on top of the general one: 30 tries in ten minutes from this app
        // session. A try is a request that sends a password, a code or a Microsoft sign-in; one
        // that sends nothing is only asked for the password, and uses none.
        $proofTry = isset($input['microsoft_code']) || (is_string($input['password'] ?? null) && $input['password'] !== '')
            || (is_scalar($input['code'] ?? null) && trim((string)$input['code']) !== '');
        $proofRateKey = 'admin-proof:' . $userId . ':' . $adminTokenId;
        if ($proofTry) {
            if (api_throttle_count($proofRateKey, 600) >= 30) fail('Too many tries to confirm it is you from this device. Wait ten minutes, then try again.', 429);
            api_throttle_record($proofRateKey);
        }
        $state = api_admin_proof_state($adminTokenId);
        $now = time();
        $proved = function (string $method) use ($adminTokenId, $adminUser, $userId): never {
            // The proof id is made only now, when both factors are in: nothing before this unlocks anything.
            $id = bin2hex(random_bytes(32));
            api_admin_proof_save($adminTokenId, ['until' => time() + API_ADMIN_PROOF_SECONDS, 'method' => $method, 'id_hash' => hash('sha256', $id)]);
            // Proofs left by app sessions that have since ended.
            db()->exec("DELETE FROM settings WHERE name LIKE 'admin\\_proof\\_%' AND updated_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
            audit($userId, 'admin.proof', 'user', $userId, 'identity confirmed for administration (' . $method . ')' . api_via_suffix());
            // proof_id is told once, here. The app keeps it in memory and sends it with each step that needs proof.
            out(['ok' => true, 'proved' => true, 'proof_id' => $id, 'message' => 'Thank you. You can make administration changes for the next ' . intdiv(API_ADMIN_PROOF_SECONDS, 60) . ' minutes.',
                'proof' => api_admin_proof_status($adminTokenId, $adminUser, $id)]);
        };

        // ---- A new Microsoft sign-in, made for this by the app (the same flow as signing in) ----
        if (isset($input['microsoft_code'])) {
            $msCode = is_string($input['microsoft_code']) ? $input['microsoft_code'] : '';
            $msVerifier = is_string($input['code_verifier'] ?? null) ? $input['code_verifier'] : '';
            if (!preg_match('/^[a-f0-9]{64}$/D', $msCode) || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $msVerifier)) fail(SSO_APP_CODE_REFUSED_MSG, 403);
            // The limits and the one try per code of action=sso_exchange.
            $skey = 'sso-code:' . $ip;
            db()->prepare('INSERT INTO login_attempts (ip, email, success) VALUES (?,?,0)')->execute([$ip, $skey]);
            $msTry = (int)db()->lastInsertId();
            $rl = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND success = 0 AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
            $rl->execute([$skey]);
            if ((int)$rl->fetchColumn() > 20) {
                db()->prepare('DELETE FROM login_attempts WHERE id = ?')->execute([$msTry]);
                fail('Too many tries. Wait 15 minutes and try again.', 429);
            }
            $msHash = hash('sha256', $msCode);
            $claim = db()->prepare('UPDATE api_sso_codes SET used_at = NOW() WHERE code_hash = ? AND used_at IS NULL AND expires_at > NOW()');
            $claim->execute([$msHash]);
            if ($claim->rowCount() !== 1) { api_admin_audit_limited($userId, 'admin.proof_fail', 'a Microsoft sign-in code that was expired, used or not this server\'s'); fail(SSO_APP_CODE_REFUSED_MSG, 403); }
            $sq = db()->prepare('SELECT challenge, user_id, entra_oid, message FROM api_sso_codes WHERE code_hash = ?');
            $sq->execute([$msHash]);
            $msRow = $sq->fetch();
            if (!$msRow || !hash_equals((string)$msRow['challenge'], sso_pkce_challenge($msVerifier))) { api_admin_audit_limited($userId, 'admin.proof_fail', 'a Microsoft sign-in code with the wrong verifier'); fail(SSO_APP_CODE_REFUSED_MSG, 403); }
            db()->prepare('DELETE FROM login_attempts WHERE id = ?')->execute([$msTry]);
            if ($msRow['user_id'] === null) fail((string)($msRow['message'] ?? SSO_APP_CODE_REFUSED_MSG), 403);
            // It must be this person, by the Microsoft identity their account holds now.
            if (entra_cfg() === null || (int)$msRow['user_id'] !== $userId || !is_string($msRow['entra_oid']) || $msRow['entra_oid'] === ''
                || !hash_equals(strtolower($msRow['entra_oid']), strtolower((string)($adminUser['entra_oid'] ?? '')))) {
                audit($userId, 'admin.proof_refused', 'user', $userId, 'a Microsoft sign-in for another account was offered as proof' . api_via_suffix());
                fail('That Microsoft sign-in is not for the account signed in to this app. Nothing was changed.', 403);
            }
            // And Microsoft must have said when the password was entered, and that it was just now
            // (auth_time; sso.php marks the code). A sign-in to the app is allowed without the
            // claim; a proof of identity is not.
            if ((string)($msRow['message'] ?? '') !== SSO_APP_FRESH_MARK) {
                api_admin_audit_limited($userId, 'admin.proof_fail', 'Microsoft did not confirm a new password entry (no recent auth_time)');
                fail('Microsoft did not confirm that you just entered your password, so this cannot confirm it is you. Use your password and code instead. (Microsoft sign-in, in Administration, explains the auth_time claim.)', 403);
            }
            $proved('Microsoft sign-in');
        }

        // ---- The password, then a code: the two factors of a sign-in ----
        $seed = api_seed_state($adminUser);
        if ($seed === 'unreadable') fail(API_SEED_UNREADABLE, 403);
        // Wrong codes are counted for the account, whichever phone or step sent them.
        $codeKey = 'admin-proof-code:' . $userId;
        $wrongCodes = function () use ($codeKey): int {
            $q = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND success = 0 AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
            $q->execute([$codeKey]);
            return (int)$q->fetchColumn();
        };
        if ($wrongCodes() >= API_ADMIN_CODE_TRIES) fail(API_ADMIN_CODE_LOCKED_MSG, 429);
        $password = $input['password'] ?? null;
        $code = preg_replace('/\D/', '', is_scalar($input['code'] ?? null) ? (string)$input['code'] : '');
        if (is_string($password) && $password !== '') {
            $r = reauth_password($userId, $password);
            if ($r === 'locked') fail(API_ADMIN_LOCKED_MSG, 429);
            if ($r === 'lockout') {
                // As the account screen: the wrong password that reaches the limit signs the app out everywhere.
                audit($userId, 'reauth.lockout', 'user', $userId, 'signed out after 5 wrong passwords in 15 minutes ' . (app_request_is_mac() ? '(Mac app)' : '(mobile app)'));
                db()->prepare('DELETE FROM api_tokens WHERE user_id = ? AND wipe_requested_at IS NULL')->execute([$userId]);
                sso_codes_revoke($userId);
                api_admin_proof_save($adminTokenId, []);
                fail(API_ADMIN_SIGNED_OUT_MSG, 403);
            }
            if ($r !== 'ok') {
                api_admin_audit_limited($userId, 'admin.proof_fail', 'wrong password');
                fail_field('password', 'Password incorrect. Enter your account password. Nothing was changed.');
            }
            // The emailed codes that have not run out: each stands until the time its email gave.
            $codesPending = $seed === 'none' ? api_admin_codes_pending($state, $now) : [];
            $pending = (bool)$codesPending;
            // (A proof this session held is over: the password step starts a new one.)
            $new = ['pw_until' => $now + API_ADMIN_PROOF_SECONDS];
            if ($seed === 'none' && $code !== '' && $pending && empty($input['resend'])) {
                // The password and the emailed code together: the codes already sent still stand.
                $state = $new + api_admin_codes_state($codesPending);
                api_admin_proof_save($adminTokenId, $state);
            } elseif ($seed === 'none') {
                // No authenticator app: a code by email, as at sign-in, and only now that the password
                // was right. At most API_ADMIN_MAIL_CODES_PER_HOUR an hour for the account, on all its
                // devices together; the refusal says when the next one can be sent.
                $mailKey = 'admin-proof-mail-' . $userId;
                $mailWait = api_admin_wait_seconds($mailKey, 3600, API_ADMIN_MAIL_CODES_PER_HOUR);
                if ($mailWait > 0) {
                    $most = API_ADMIN_MAIL_CODES_PER_HOUR . ' confirmation codes were emailed to you in the last hour, which is the most allowed. ';
                    $next = 'The next one can be sent ' . api_admin_wait_words($mailWait) . '.';
                    if ($pending) {
                        // The code already emailed has not run out: it still stands (as it would have had this
                        // request not been made), the password step is done for it, and no new code is sent.
                        api_admin_proof_save($adminTokenId, $new + api_admin_codes_state($codesPending));
                        // (Whole minutes left of the newest code, rounded down: never more than it has.)
                        out(['ok' => true, 'proved' => false, 'step' => 'code_required', 'code_kind' => 'email', 'email_sent' => false,
                            'code_expires_minutes' => max(1, intdiv($codesPending[0][1] - $now, 60)), 'retry_after_seconds' => $mailWait,
                            'message' => $most . 'No new code was sent: enter the 6-digit code from the last email, which still works. ' . $next]);
                    }
                    out(['ok' => false, 'retry_after_seconds' => $mailWait, 'error' => $most . $next . ' Nothing was changed.'], 429);
                }
                api_throttle_record($mailKey);
                $mailCode = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                // One lifetime (api_admin_code_minutes): what the email says, what the reply says and
                // what the code step checks. A code emailed earlier keeps the time its own email gave.
                $minutes = api_admin_code_minutes();
                $state = $new + api_admin_codes_state(array_merge([[password_hash($mailCode, PASSWORD_DEFAULT), $now + $minutes * 60]], $codesPending));
                api_admin_proof_save($adminTokenId, $state);
                $sent = send_app_mail((string)$adminUser['email'], 'Your confirmation code: ' . $mailCode,
                    "Your one-time code to confirm an administration change in the " . (app_request_is_mac() ? 'Mac app' : 'mobile app') . " is:\n\n    {$mailCode}\n\nIt expires in {$minutes} minutes.\nIf you did not ask for this, change your password: someone is using your account in the app.\n");
                // Not sent: the new code is forgotten and the password step is not kept; a code from an
                // earlier email still stands (with the password again), as that email said.
                if (!$sent) { api_admin_proof_save($adminTokenId, api_admin_codes_state($codesPending)); fail('The confirmation code email could not be sent, so it cannot be confirmed that it is you right now. Nothing was changed. Try again in a few minutes; if it keeps happening, check Email on the System health page of the website.', 502); }
                out(['ok' => true, 'proved' => false, 'step' => 'code_required', 'code_kind' => 'email', 'email_sent' => true, 'code_expires_minutes' => $minutes,
                    'message' => 'A 6-digit code was emailed to you. Enter it to finish.']);
            } else {
                $state = $new;
                api_admin_proof_save($adminTokenId, $state);
                if ($code === '') out(['ok' => true, 'proved' => false, 'step' => 'code_required', 'code_kind' => 'authenticator',
                    'message' => 'Enter the 6-digit code from your authenticator app to finish.']);
            }
        } else {
            // The code step: after the password step on this app session, within its ten minutes.
            // (The app may have been locked in between, for the trip to the mail or authenticator
            // app: it holds nothing from the password step, and needs nothing.)
            if ((int)($state['pw_until'] ?? 0) <= $now || (int)($state['until'] ?? 0) > $now) fail_field('password', 'Enter your account password to confirm it is you.');
        }
        if (strlen($code) !== 6) fail_field('code', $seed === 'none' ? 'Enter the 6-digit code from the email.' : 'Enter the 6-digit code from your authenticator app.');
        // The try is written down before the code is looked at, so tries sent at the same moment
        // cannot each see room under the limit; a right code takes its own row away again.
        db()->prepare('INSERT INTO login_attempts (ip, email, success) VALUES (?,?,0)')->execute([$ip, $codeKey]);
        $tryRow = (int)db()->lastInsertId();
        $tries = $wrongCodes();
        if ($tries > API_ADMIN_CODE_TRIES) {
            db()->prepare('DELETE FROM login_attempts WHERE id = ?')->execute([$tryRow]);
            fail(API_ADMIN_CODE_LOCKED_MSG, 429);
        }
        if ($seed === 'none') {
            // Any emailed code still inside the time its email gave (the newest first).
            $codeOk = false;
            foreach (api_admin_codes_pending($state, $now) as [$codeHash]) if (password_verify($code, $codeHash)) { $codeOk = true; break; }
        } else {
            $plainSeed = api_totp_secret($adminUser['totp_secret'] ?? null);
            $codeOk = $plainSeed !== null && totp_verify_once($plainSeed, $code, $userId);
        }
        if (!$codeOk) {
            $left = API_ADMIN_CODE_TRIES - $tries;
            audit($userId, 'admin.proof_fail', 'user', $userId, 'wrong confirmation code (' . $tries . ' of ' . API_ADMIN_CODE_TRIES . ' in 15 minutes)' . api_via_suffix());
            if ($left <= 0) {
                // The limit: the password step is undone too, and nothing more is tried for 15 minutes.
                api_admin_proof_save($adminTokenId, []);
                audit($userId, 'admin.proof_locked', 'user', $userId, 'confirming identity for administration is locked for 15 minutes after ' . API_ADMIN_CODE_TRIES . ' wrong codes' . api_via_suffix());
            }
            $msg = 'That code is not correct. ' . ($seed === 'none' ? 'Check the newest email. ' : 'Enter the code your authenticator app shows right now. ')
                . ($left > 0 ? $left . ($left === 1 ? ' try' : ' tries') . ' left.' : 'No tries are left: wait 15 minutes, then start again with your password.');
            out(['ok' => false, 'tries_left' => max(0, $left), 'error' => $msg, 'errors' => ['code' => $msg]], 422);
        }
        db()->prepare('DELETE FROM login_attempts WHERE id = ?')->execute([$tryRow]);
        $proved($seed === 'none' ? 'password and emailed code' : 'password and authenticator code');
    }

    case 'admin_section': {
        $section = is_string($_GET['section'] ?? null) ? $_GET['section'] : (is_string($input['section'] ?? null) ? $input['section'] : '');
        if (!isset(API_ADMIN_SECTIONS[$section])) fail('That administration section is not in this version. Update the app, or use the website.', 404);
        $query = api_admin_query($input['query'] ?? null);
        // A plain GET carries the page's query as q_<name>=value.
        foreach ($_GET as $gk => $gv) if (is_string($gk) && str_starts_with($gk, 'q_') && is_string($gv)) $query += api_admin_query([substr($gk, 2) => $gv]);
        $r = api_admin_run($section, $query, null, [], api_admin_page_user($userId, $resolved));
        api_admin_read_out($section, $query, $r, api_admin_proof_status($adminTokenId, $adminUser, $adminProofId));
    }

    case 'admin_save': {
        $section = is_string($input['section'] ?? null) ? $input['section'] : '';
        if (!isset(API_ADMIN_SECTIONS[$section])) fail('That administration section is not in this version. Update the app, or use the website.', 404);
        $query = api_admin_query($input['query'] ?? null);
        $post = api_admin_post($input['post'] ?? null);
        if (!$post) fail('Nothing was sent to save.', 422);
        foreach (API_ADMIN_WEBSITE_ONLY[$section] ?? [] as $name => $why) {
            if (isset($post[$name])) out(['ok' => false, 'error' => $why, 'website_only' => true, 'url' => rtrim((string)cfg('base_url'), '/') . '/' . $section . '.php'], 409);
        }
        // Installing an update and putting the previous files back are admin_update's, which asks
        // for the yes and the version shown, and keeps the job record: never run from here.
        foreach (API_ADMIN_OTHER_ACTION[$section] ?? [] as $name => $why) {
            if (isset($post[$name])) out(['ok' => false, 'error' => $why], 409);
        }
        // Every save needs a fresh proof of identity, but for the short list in inc/api_admin_policy.php.
        $needsProof = api_admin_post_needs_proof($section, $post);
        if ($needsProof) api_admin_require_proof($adminTokenId, $adminUser, $adminProofId, $section . ': ' . api_admin_step_names($section, $post));
        // A test email needs no proof (it goes to the administrator's own address), so it has a
        // small limit of its own: a copied token cannot fill that mailbox.
        if (isset($post['test_email']) && in_array($section, ['settings', 'system_health'], true)) {
            $testKey = 'admin-test-mail-' . $userId;
            $testWait = api_admin_wait_seconds($testKey, 3600, API_ADMIN_TEST_MAILS_PER_HOUR);
            if ($testWait > 0) out(['ok' => false, 'retry_after_seconds' => $testWait, 'error' => API_ADMIN_TEST_MAILS_PER_HOUR . ' test emails were sent from the apps in the last hour, which is the most allowed. The next one can be sent ' . api_admin_wait_words($testWait) . '. Nothing was sent.'], 429);
            api_throttle_record($testKey);
        }
        $files = api_admin_files($input['files'] ?? null);
        // A long step (a database upgrade) runs to its end even if the phone goes away.
        if ($needsProof) ignore_user_abort(true);
        $r = api_admin_run($section, $query, $post, $files, api_admin_page_user($userId, $resolved));
        $drawsResult = api_admin_post_draws_result($section, $post);
        // One proof, one step, for the most dangerous steps (inc/api_admin_policy.php), used up
        // only by a step the page says it did. A step the page refused (a missing tick, a wrong
        // value) used nothing, and neither did one the page did not act on at all.
        if ($needsProof && api_admin_post_single_use($section, $post) && api_admin_outcome($r, $drawsResult) === 'done') api_admin_proof_save($adminTokenId, []);
        api_admin_save_out($section, $query, $r, ['proof' => api_admin_proof_status($adminTokenId, $adminUser, $adminProofId)], $drawsResult);
    }

    case 'admin_update_status':
        out(['ok' => true, 'update' => api_admin_update_status(), 'proof' => api_admin_proof_status($adminTokenId, $adminUser, $adminProofId)]);

    case 'admin_update': {
        require_once __DIR__ . '/updater.php';
        $step = is_string($input['step'] ?? null) ? $input['step'] : '';
        if (!in_array($step, ['check', 'download', 'install', 'restore'], true)) fail_field('step', 'Choose check, download, install or restore.');
        $pageUser = api_admin_page_user($userId, $resolved);
        if ($step === 'check') {
            // Administration's "Check for updates".
            $r = api_admin_run('admin', [], ['check_updates' => '1'], [], $pageUser);
            $r['view'] = null;
            api_admin_save_out('update', [], $r, ['update' => api_admin_update_status()]);
        }
        if ($step === 'download') {
            if (!updater_enabled()) fail('One-button updates are off. To get them from the publisher\'s GitHub releases, set "Where to check for new versions" to github in Settings, Updates.', 409);
            // update.php's "Download and check the newest version": the signature is checked there.
            $r = api_admin_run('update', [], ['download' => '1'], [], $pageUser);
            $r['view'] = null;
            api_admin_save_out('update', [], $r, ['update' => api_admin_update_status()]);
        }
        // Install, or put the previous files back: fresh proof of identity and a plain yes.
        api_admin_require_proof($adminTokenId, $adminUser, $adminProofId, 'update: ' . $step);
        if (!api_bool($input['confirm'] ?? false)) fail_field('confirm', $step === 'install' ? 'Confirm that you want to install this version. Nothing was changed.' : 'Confirm that you want to put the previous files back. Nothing was changed.');
        if ($step === 'restore') {
            if (!is_file(updater_marker())) fail('No update was cut off part way, so there is nothing to put back.', 409);
            // The job record is read once, before the page is run, and the result is written only
            // over exactly this value (as an install writes its own): a record that an install
            // has written since is never replaced by "restored".
            $restoreJobBefore = setting('app_update_job');
            ignore_user_abort(true);
            $r = api_admin_run('update', [], ['restore_previous' => '1'], [], $pageUser);
            $r['view'] = null;
            $restoreFailed = api_admin_join($r['messages'], ['error']);
            // An install is running right now (the marker is there while its files are swapped in):
            // the page found the updater's lock held and put nothing back. Answered like a second
            // install: 409, with the proof and the running install's record left as they are.
            if (str_contains($restoreFailed, UPDATER_RESTORE_BUSY_MSG)) {
                out(['ok' => false, 'error' => UPDATER_RESTORE_BUSY_MSG, 'update' => api_admin_update_status(), 'proof' => api_admin_proof_status($adminTokenId, $adminUser, $adminProofId)], 409);
            }
            api_admin_proof_save($adminTokenId, []);
            api_admin_update_job_swap($restoreJobBefore, (string)json_encode(['state' => $restoreFailed === '' ? 'restored' : 'failed', 'step' => 'restore',
                'finished_at' => date('c'), 'message' => api_admin_join($r['messages'], ['error', 'success', 'info'])]));
            api_admin_save_out('update', [], $r, ['update' => api_admin_update_status()]);
        }
        if (!updater_enabled()) fail('One-button updates are off. To get them from the publisher\'s GitHub releases, set "Where to check for new versions" to github in Settings, Updates.', 409);
        // The job record is read once, here, before anything is decided from it: this request
        // writes its own "running" record only over exactly this value (see below).
        $jobBefore = setting('app_update_job');
        $jobWas = json_decode((string)($jobBefore ?? ''), true);
        if (api_admin_update_running(is_array($jobWas) ? $jobWas : [])) out(['ok' => false, 'error' => 'An update is being installed right now. Wait for it to finish.', 'update' => api_admin_update_status()], 409);
        $target = (string)(setting('update_downloaded') ?? '');
        if ($target === '' || !version_compare($target, APP_VERSION, '>')) fail('Download and check the newest version first. Nothing was changed.', 409);
        // The app names the version it showed the person: it must, and a different package waiting is refused.
        $shown = is_string($input['version'] ?? null) ? trim($input['version']) : '';
        if ($shown === '') fail_field('version', 'Say which version to install: the one whose notes were shown. Nothing was changed.');
        if ($shown !== $target) fail('Version ' . $target . ' is the one downloaded, not the one you were shown. Read what it changes, then install it.', 409);
        // update.php's own tick box ("There is a backup of the database from today") is sent as the app's.
        $post = ['install' => '1'] + (api_bool($input['have_backup'] ?? false) ? ['have_backup' => '1'] : []);
        // From here the install runs to its end whatever happens to the phone's connection
        // (updater_apply sets the same): its result is kept for admin_update_status.
        ignore_user_abort(true);
        @set_time_limit(900);
        $jobBase = ['step' => 'install', 'from' => APP_VERSION, 'to' => $target];
        $installing = isset($post['have_backup']);
        $jobSettled = false;
        $jobMine = null;
        if ($installing) {
            // This request's own record ("run" tells it from any other). It is written only if no
            // other request has written the record since it was read above: of two installs started
            // at the same moment one goes on, and the other is told to wait and touches nothing.
            $jobMine = (string)json_encode(['state' => 'running', 'started_at' => date('c'), 'by' => $userId, 'run' => bin2hex(random_bytes(8))] + $jobBase);
            if (!api_admin_update_job_swap($jobBefore, $jobMine)) out(['ok' => false, 'error' => 'An update is being installed right now. Wait for it to finish.', 'update' => api_admin_update_status()], 409);
            // If this request dies (a fatal error, the time limit), its job does not stay "running".
            register_shutdown_function(static function () use ($jobBase, $jobMine, &$jobSettled): void {
                try {
                    if (!$jobSettled) api_admin_update_job_swap($jobMine, (string)json_encode(['state' => 'interrupted', 'finished_at' => date('c'),
                        'message' => 'The install stopped before it finished. Check Software update before trying again.'] + $jobBase));
                } catch (Throwable $e) { /* the status takes a stale "running" as cut off after 15 minutes */ }
            });
        }
        try {
            $r = api_admin_run('update', [], $post, [], $pageUser);
        } catch (Throwable $e) {
            $jobSettled = true;
            set_setting('app_update_job', (string)json_encode(['state' => 'failed', 'finished_at' => date('c'),
                'message' => 'The install stopped with a server error. Check Software update before trying again.'] + $jobBase));
            throw $e;
        }
        $r['view'] = null;
        $failedText = api_admin_join($r['messages'], ['error']);
        // Another install held the updater's lock: this one did nothing, so it used nothing.
        $otherRunning = str_contains($failedText, 'Another update is being installed');
        if ($installing) $jobSettled = true;
        if ($installing && $otherRunning) {
            // The record is put back as it was before this request, and only if it is still this
            // request's own: a record another install has written since is left alone.
            api_admin_update_job_swap($jobMine, $jobBefore);
        } elseif ($installing) {
            api_admin_proof_save($adminTokenId, []);
            set_setting('app_update_job', (string)json_encode(['state' => $failedText === '' && !$r['errors'] ? 'done' : 'failed',
                'finished_at' => date('c'), 'message' => $failedText !== '' ? $failedText : api_admin_join($r['messages'], ['success', 'info'])] + $jobBase));
        }
        // The status is read by the code that started this request: the new files answer the next one.
        $status = api_admin_update_status();
        if ($failedText === '' && !$r['errors']) { $status['installed_version'] = $target; $status['package'] = null; $status['available_version'] = null; }
        api_admin_save_out('update', [], $r, ['update' => $status, 'app_update' => 'After a server update the app may need its own update: compare the server version with the app\'s.']);
    }
}
fail('Unknown action.', 404);
