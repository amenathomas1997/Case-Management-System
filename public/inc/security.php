<?php
declare(strict_types=1);

/** Only local PHP routes are eligible as a post-authentication destination. */
function safe_resume_url($value): string {
    if (!is_string($value) || preg_match('/[\\x00-\\x20\\x7f\\\\]/', $value)) return '/index.php';
    $path = explode('?', $value, 2)[0];
    return preg_match('~^/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\\.php$~D', $path) ? $value : '/index.php';
}

/** Whether a form field may be kept in a draft: never one that looks like a credential. */
function form_draft_key_ok($key): bool {
    return !preg_match('/password|secret|token|csrf|signature|(?:^|_)(?:pw|key|code|confirm)(?:_|$)/i', (string)$key);
}

/** Never retain credentials in error/re-authentication drafts. */
function safe_form_draft(array $input): array {
    return array_filter($input, static function ($value, $key): bool {
        return is_string($value) && form_draft_key_ok($key);
    }, ARRAY_FILTER_USE_BOTH);
}

/**
 * The multi-value fields of a draft (ticked checkboxes, multi-selects:
 * name="x[]"), which safe_form_draft() leaves out. Only flat lists of up to
 * 500 strings are kept, under the same credential filter; pages re-tick them
 * with old_in_list().
 */
function safe_form_lists(array $input): array {
    return array_map('array_values', array_filter($input, static function ($value, $key): bool {
        return is_array($value) && count($value) <= 500 && form_draft_key_ok($key)
            && count(array_filter($value, 'is_string')) === count($value);
    }, ARRAY_FILTER_USE_BOTH));
}

/**
 * A bcrypt hash at the running PHP's default cost, to verify against when no
 * account has the email, so that answer takes as long as a wrong password for
 * a real account (PHP 8.1 hashes at cost 10, PHP 8.4 at 12). Fixed strings:
 * hashing one per request would itself double the time.
 */
function dummy_password_hash(): string {
    $cost = defined('PASSWORD_BCRYPT_DEFAULT_COST') ? (int)PASSWORD_BCRYPT_DEFAULT_COST : 10;
    return $cost >= 12
        ? '$2y$12$mZ4rocAYAch6VBKB9XumuutsDwirmbxoBUbUIgqKMG9tMfhZBUuyO'
        : '$2y$10$9l7NYsHXEIrnStehE7nZH.5koc.rXILRTilnjVag5fjzD/Jk91qBi';
}

/**
 * Atomic consumption prevents a previously read OTP from being reused.
 * $tryTaken: the caller already counted this guess as one of the code's 5
 * tries (verify.php takes the try before checking), so the 5th try may claim.
 */
function claim_login_otp(int $id, bool $tryTaken = false): bool {
    $claim = db()->prepare('UPDATE login_otps SET consumed = 1 WHERE id = ? AND consumed = 0 AND expires_at >= NOW() AND attempts < ?');
    $claim->execute([$id, $tryTaken ? 6 : 5]);
    return $claim->rowCount() === 1;
}

/**
 * Re-check the signed-in user's password before a sensitive account change
 * (adding or removing a sign-in method, changing the password). Failures are
 * counted per account in login_attempts under 'reauth:<email>' (shown with the
 * sign-in attempts and cleared with them on users.php). After 5 failures in 15
 * minutes the password is no longer tested at all, so a hijacked session cannot
 * keep guessing. Returns 'ok', 'wrong', 'lockout' (this failure reached the
 * limit: the caller ends the session) or 'locked' (refused, not tested).
 * 4.45.0: the try is written down before the password is tested, and counted
 * again with itself in, so wrong passwords sent at the same moment cannot each
 * see room under the limit (they used to be counted, tested, then recorded, and
 * a burst could test more than five). A right password takes its own row away
 * again, as does a try that found the limit already reached.
 */
function reauth_password(int $userId, string $password): string {
    $s = db()->prepare('SELECT email, password_hash FROM users WHERE id = ?');
    $s->execute([$userId]);
    $row = $s->fetch();
    if (!$row) return 'wrong';
    $key = mb_substr('reauth:' . strtolower((string)$row['email']), 0, 190);
    $rl = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND success = 0 AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $rl->execute([$key]);
    if ((int)$rl->fetchColumn() >= 5) return 'locked';
    if ($password === '') return 'wrong';   // nothing typed is not a guess, so it is not counted
    db()->prepare('INSERT INTO login_attempts (ip, email, success) VALUES (?,?,0)')
        ->execute([client_ip(), $key]);
    $try = (int)db()->lastInsertId();
    $forget = fn() => db()->prepare('DELETE FROM login_attempts WHERE id = ?')->execute([$try]);
    $rl->execute([$key]);
    $failures = (int)$rl->fetchColumn();   // this try included
    if ($failures > 5) { $forget(); return 'locked'; }
    if (password_verify($password, (string)$row['password_hash'])) { $forget(); return 'ok'; }
    return $failures >= 5 ? 'lockout' : 'wrong';
}

/** Account linking needs the same authenticated local identity that initiated it. */
function sso_link_authorized(int $intentId, ?array $actor, int $targetId): bool {
    return $intentId > 0 && $actor !== null && $intentId === $targetId && (int)$actor['id'] === $targetId;
}

/** Whether a first Microsoft sign-in may be matched to an existing account by its
    email (owner decision, 2026-10-15; tightened in 4.27.0). Only for a member of the
    configured tenant, whose email and user name that organisation's administrators
    control. The ID token must carry the optional `acct` claim with the value 0
    (member; 1 is a guest) and a `tid` naming this tenant (taken from the issuer
    https://login.microsoftonline.com/<tenant>/v2.0). Without the claim nothing
    proves membership, so the email is not matched: the person signs in with their
    password once and connects Microsoft from My Account. A guest (B2B) account's idp
    claim naming another organisation is refused as before. */
function sso_email_match_allowed(array $claims, string $issuer): bool {
    if (!preg_match('~^https://login\.microsoftonline\.com/([^/]+)/v2\.0$~i', $issuer, $m)) return false;
    $tenant = strtolower($m[1]);
    if (strtolower((string)($claims['tid'] ?? '')) !== $tenant) return false;
    // Present and exactly 0: Microsoft sends it as a number; "0" as text is accepted too.
    if (!array_key_exists('acct', $claims) || !in_array($claims['acct'], [0, '0'], true)) return false;
    $idp = strtolower(trim((string)($claims['idp'] ?? '')));
    return $idp === '' || $idp === strtolower($issuer);
}

/** The message for a first Microsoft sign-in that cannot be matched by email (4.27.0). */
const SSO_EMAIL_MATCH_REFUSED_MSG = 'Sign in with your password once, then connect Microsoft from My Account.';

/* ---------- A browser handed over for signing in person (4.29.0, P2) ----------
   kiosk_end() signs the staff member out, but the browser may still hold their
   Microsoft session or an unlocked passkey. A short-lived marker cookie outlives
   the ended session: while it is set, "Sign in with Microsoft" makes Microsoft ask
   for the password again (prompt=login, checked through auth_time) and a passkey
   cannot sign in. A full sign-in with password and code (verify.php) clears it. */
const HANDOVER_COOKIE = 'cms_handover';
const HANDOVER_SECONDS = 2 * 3600;
const HANDOVER_PASSKEY_MSG = 'This browser was handed over for signing, so a passkey cannot be used here until someone signs in with their email, password and code.';
const HANDOVER_SSO_MSG = 'This browser was handed over for signing, and Microsoft did not confirm that it asked for your password just now. Sign in with your email, password and code instead. If you have never had a password here, choose "Forgot your password?" to set one.';

/** True while this browser carries the hand-over marker, or its session is still handed over. */
function handover_marked(): bool {
    if (is_array($_SESSION['kiosk_sign'] ?? null)) return true;
    // Tests (command line only) set the marker without a cookie, as CMS_TEST_SSO_TOKENS does for sso.php.
    if (PHP_SAPI === 'cli' && getenv('CMS_TEST_HANDOVER') === '1') return true;
    foreach (array_merge([HANDOVER_COOKIE], handover_legacy_cookies()) as $name) {
        $v = $_COOKIE[$name] ?? null;
        if (is_string($v) && ctype_digit($v) && (int)$v > time()) return true;
    }
    return false;
}

/** Marker cookies set under the name used before 4.31.1, still honoured until they expire (2 hours). */
function handover_legacy_cookies(): array {
    return array_values(array_filter(array_keys($_COOKIE), fn($k) => is_string($k) && $k !== HANDOVER_COOKIE && str_ends_with($k, '_handover')));
}

/** True when the marker cookie is set with more than half its time left (no need to renew it). */
function handover_cookie_fresh(): bool {
    $v = $_COOKIE[HANDOVER_COOKIE] ?? null;
    return is_string($v) && ctype_digit($v) && (int)$v > time() + intdiv(HANDOVER_SECONDS, 2);
}

/** Set (or renew) the marker. The value is its own expiry time, so an old copy is ignored. */
function handover_mark(): void {
    $until = time() + HANDOVER_SECONDS;
    $_COOKIE[HANDOVER_COOKIE] = (string)$until;
    if (headers_sent()) return;
    setcookie(HANDOVER_COOKIE, (string)$until, ['expires' => $until, 'path' => '/', 'secure' => (bool)($GLOBALS['isHttps'] ?? true),
        'httponly' => true, 'samesite' => 'Lax']);
}

/** Remove the marker (after a full sign-in with password and code). */
function handover_clear(): void {
    foreach (array_merge([HANDOVER_COOKIE], handover_legacy_cookies()) as $name) {
        if (!isset($_COOKIE[$name])) continue;
        unset($_COOKIE[$name]);
        if (headers_sent()) continue;
        setcookie($name, '', ['expires' => time() - 3600, 'path' => '/', 'secure' => (bool)($GLOBALS['isHttps'] ?? true),
            'httponly' => true, 'samesite' => 'Lax']);
    }
}

/** The query for Microsoft's authorize endpoint. $fresh (a handed-over browser) makes Microsoft
 *  ask for the password again, whatever session it holds, and report when (auth_time). */
function sso_authorize_params(string $clientId, string $redirectUri, string $state, string $nonce, bool $fresh): array {
    $q = ['client_id' => $clientId, 'response_type' => 'code', 'redirect_uri' => $redirectUri, 'response_mode' => 'query',
        'scope' => 'openid profile email', 'state' => $state, 'nonce' => $nonce];
    if ($fresh) $q += ['prompt' => 'login', 'max_age' => '0'];
    return $q;
}

/** For a sign-in started with $fresh: the ID token must say the password was asked after
 *  $startedAt (auth_time; 5 minutes allowed for clock difference). No auth_time: refused. */
function sso_fresh_auth_ok(array $claims, int $startedAt): bool {
    if (!isset($claims['auth_time']) || !is_numeric($claims['auth_time'])) return false;
    $at = (int)$claims['auth_time'];
    return $at >= $startedAt - 300 && $at <= time() + 300;
}

/** The site's Content-Security-Policy (inc/bootstrap.php sends it on every page). Inline styles and
 *  handlers are part of the templates, hence 'unsafe-inline'; everything else is locked to this
 *  origin. $formAction (4.39.0) adds one source to form-action: only the phone app's confirmation
 *  page in sso.php passes its own validated app scheme ("org.example.cms:"), because a form's
 *  redirect to the app is checked against form-action. */
function csp_policy(string $formAction = ''): string {
    return "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; media-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'"
        . ($formAction !== '' ? ' ' . $formAction : '') . "; frame-ancestors 'none'";
}

/** The policy for the website's recorder (4.47.0: record.php, and every file speech_file.php
 *  serves, since a worker takes its policy from its own script's reply). As csp_policy(), plus
 *  'wasm-unsafe-eval' so the speech model's WebAssembly may be compiled, and the workers and
 *  requests it needs, all from this origin only. */
function csp_policy_recorder(): string {
    return "default-src 'self'; script-src 'self' 'unsafe-inline' 'wasm-unsafe-eval'; worker-src 'self'; connect-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; media-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
}

/* ---- 4.39.0: Microsoft sign-in for the phone apps (RFC 8252: system browser, PKCE, one-time code) ----
   Microsoft still returns to sso.php. A sign-in the app started ends in the app: a refusal at once
   with a one-time code carrying the website's message, a success only after the person confirms on
   a page in the browser (so a link someone else made cannot hand their sign-in to another app).
   The code is redeemed once, by the holder of the PKCE verifier (api.php action=sso_exchange).
   No website session is started. The website path is unchanged when no app sign-in is pending. */
const SSO_APP_MAX_AGE = 900;          // from the app's start to Microsoft's reply
const SSO_APP_CONFIRM_MAX_AGE = 300;  // from Microsoft's reply to Continue on the confirmation page
const SSO_APP_CODE_MINUTES = 2;
/** On an app sign-in code whose Microsoft sign-in carried a recent auth_time (4.45.0): only such a
 *  code confirms identity for administration in the apps (api.php admin_proof). Kept in the
 *  code's message column, which a code for a person does not otherwise use. */
const SSO_APP_FRESH_MARK = 'auth_time_ok';
const SSO_APP_ISSUE_LIMIT = 30;       // codes made per address in 15 minutes
const SSO_APP_LINK_BAD_MSG = 'This sign-in link from the app is not valid. Close this page and try again from the app.';
const SSO_APP_TOO_LONG_MSG = 'That sign-in took too long. Close this page and try again from the app.';
const SSO_APP_NO_PASSWORD_MSG = 'Microsoft did not ask for your password, so the app was not signed in. Try again.';
const SSO_APP_CANCELLED_MSG = 'You chose not to sign in to the app.';
const SSO_APP_CODE_REFUSED_MSG = 'That Microsoft sign-in has expired or was already used. Sign in with Microsoft again.';
const SSO_APP_TOO_MANY_MSG = 'Too many tries. Wait 15 minutes and try again.';
const SSO_APP_ACCESS_CHANGED_MSG = 'Your access to the app changed while you were signing in. Close this page and try again from the app.';

/** Which device an app sign-in is on, as the confirmation page and the audit log say it (4.41.0):
 *  "Mac" when the app id ends ".mac" (the Mac app's, CMS_MAC_BUNDLE_ID, such as org.example.cms.mac);
 *  "device" when the id does not say but the browser is a Mac's (its user agent says Macintosh, as an
 *  iPad's can too); otherwise "phone", the phone apps' wording, unchanged. */
function sso_app_device(array $app): string {
    if (str_ends_with((string)($app['scheme'] ?? ''), '.mac')) return 'Mac';
    return str_contains((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'Macintosh') ? 'device' : 'phone';
}

/** The app an app sign-in is for, in the audit log: "Mac app", "phone app", or "app" (4.41.0). */
function sso_app_label(array $app): string {
    return ['Mac' => 'Mac app', 'phone' => 'phone app'][sso_app_device($app)] ?? 'app';
}

/** The app's start parameters, checked: [scheme, challenge, state], or null when any is not valid.
 *  The scheme is the app id and goes into a Location header, so it is held to a strict shape: two
 *  or more dot-joined parts of lower-case letters, digits and hyphens (no underscore, which a URL
 *  scheme cannot hold), so it can never be http, https, javascript, data, file or web+. */
function sso_app_params($app, $challenge, $state): ?array {
    if (!is_string($app) || !is_string($challenge) || !is_string($state)) return null;
    if (strlen($app) > 100 || !preg_match('/^[a-z][a-z0-9-]*(\.[a-z0-9-]+)+$/D', $app)) return null;
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) || !preg_match('/^[a-f0-9]{32}$/D', $state)) return null;
    return ['scheme' => $app, 'challenge' => $challenge, 'state' => $state];
}

/** The app sign-in this browser started, if it is still fresh. A stale one is dropped (sso.php
 *  then refuses the reply: it never becomes a website sign-in). */
function sso_app_pending(): ?array {
    $a = $_SESSION['sso_app'] ?? null;
    if (!is_array($a)) return null;
    if ((int)($a['at'] ?? 0) < time() - SSO_APP_MAX_AGE || sso_app_params($a['scheme'] ?? null, $a['challenge'] ?? null, $a['state'] ?? null) === null) {
        unset($_SESSION['sso_app']);
        return null;
    }
    return $a;
}

/** Ends this browser's Microsoft sign-in state, after any app-mode outcome. */
function sso_app_clear(): void {
    unset($_SESSION['sso_app'], $_SESSION['sso_app_confirm'], $_SESSION['sso_state'], $_SESSION['sso_nonce'], $_SESSION['sso_fresh']);
}

/** base64url(SHA-256(verifier)) without padding: the PKCE S256 challenge. */
function sso_pkce_challenge(string $verifier): string {
    return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
}

/** Codes not yet redeemed for a user end whenever their phone sessions are ended, and the time is
 *  kept (users.api_revoked_at), so a confirmation page already open cannot hand out a new one. */
function sso_codes_revoke(int $userId): void {
    try {
        db()->prepare('DELETE FROM api_sso_codes WHERE user_id = ? AND used_at IS NULL')->execute([$userId]);
        db()->prepare('UPDATE users SET api_revoked_at = NOW() WHERE id = ?')->execute([$userId]);
    } catch (PDOException $e) {
        // mig_4.39.0 not run yet (no table: 42S02, no column: 42S22): there are no codes to end.
        if (!in_array((string)$e->getCode(), ['42S02', '42S22'], true)) throw $e;
    }
}

/** Ends an app sign-in: a one-time code for $user (with the Microsoft $oid it signed in with), or
 *  carrying the website's own $message, then back to the app. Only the code's SHA-256 is stored.
 *  At most SSO_APP_ISSUE_LIMIT codes per address in 15 minutes. */
function sso_finish_app(array $app, ?array $user, ?string $message, ?string $oid = null, int $status = 302): never {
    sso_app_clear();
    $ip = client_ip();
    db()->prepare('INSERT INTO login_attempts (ip, email, success) VALUES (?,?,1)')->execute([$ip, 'sso-issue:' . $ip]);
    $issueRow = (int)db()->lastInsertId();
    $n = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $n->execute(['sso-issue:' . $ip]);
    if ((int)$n->fetchColumn() > SSO_APP_ISSUE_LIMIT) {
        db()->prepare('DELETE FROM login_attempts WHERE id = ?')->execute([$issueRow]);
        flash(SSO_APP_TOO_MANY_MSG, 'error');
        redirect('login.php');
    }
    $code = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO api_sso_codes (code_hash, challenge, user_id, entra_oid, message, expires_at) VALUES (?,?,?,?,?, DATE_ADD(NOW(), INTERVAL ' . SSO_APP_CODE_MINUTES . ' MINUTE))')
        ->execute([hash('sha256', $code), $app['challenge'], $user ? (int)$user['id'] : null, $user ? $oid : null, $user ? (!empty($app['fresh']) ? SSO_APP_FRESH_MARK : null) : mb_substr((string)$message, 0, 500)]);
    if ($user) audit((int)$user['id'], 'login.sso_app_code', 'user', (int)$user['id'], sso_app_label($app) . ' sign-in with Microsoft confirmed; code issued');
    $to = $app['scheme'] . '://sso?' . http_build_query(['code' => $code, 'state' => $app['state']]);
    header('Location: ' . $to, true, $status);
    header('Content-Type: text/html; charset=utf-8');
    // For a browser that does not follow a redirect to an app.
    $href = htmlspecialchars($to, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Return to the app</title><style>body{font:1rem/1.6 system-ui,sans-serif;color:#1a1a2e;background:#fff;padding:1rem}a{display:inline-block;min-height:44px;line-height:44px}</style></head>'
        . '<body><main><p><a href="' . $href . '">Return to the app</a></p></main></body></html>';
    exit;
}

/** A failed Microsoft sign-in. $genuine: the reply carried this browser's own state (a real
 *  reply to its sign-in); only then does an app sign-in get a code with the message. Otherwise
 *  the website's flash and redirect, as before 4.39.0. */
function sso_fail(string $message, string $to = 'login.php', bool $genuine = true): never {
    $app = $genuine ? sso_app_pending() : null;
    if ($app !== null) sso_finish_app($app, null, $message);
    flash($message, 'error');
    redirect($to);
}

/**
 * The address a request came from, for per-address limits (4.27.0). The
 * X-Forwarded-For header is used only when config 'trust_proxy' is on AND the
 * request really arrived from a trusted proxy: REMOTE_ADDR is listed in config
 * 'trusted_proxies' (an array of addresses), or, when that list is not set, is a
 * private or loopback address. The header is then read from the right, skipping
 * hops listed in 'trusted_proxies' (with no list, the right-most entry is taken),
 * and the first other hop is the client, even a private
 * address (an office computer behind the proxy). Entries further left are
 * written by the client and never trusted. Otherwise REMOTE_ADDR.
 */
function client_ip(): string {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (!cfg('trust_proxy')) return $remote;
    $list = cfg('trusted_proxies');
    $list = is_array($list) && $list ? array_map('strval', $list) : null;
    $isTrusted = static function (string $ip) use ($list): bool {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) return false;
        if ($list !== null) return in_array($ip, $list, true);
        // No list: the proxy is on this machine or the private network.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    };
    if (!$isTrusted($remote)) return $remote;
    $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($xff === '') return $remote;
    $last = $remote;
    foreach (array_reverse(array_map('trim', explode(',', $xff))) as $hop) {
        if (filter_var($hop, FILTER_VALIDATE_IP) === false) return $last; // malformed: stop at the last good hop
        // Without a list only REMOTE_ADDR is known to be ours: its right-most entry is the client.
        if ($list === null || !in_array($hop, $list, true)) return $hop;
        $last = $hop;
    }
    return $last; // every hop is a proxy of ours: the left-most one
}

/**
 * Escape text cells that spreadsheets could interpret as formulas. Applying it
 * twice changes nothing (an escaped cell starts with an apostrophe). A plain
 * number, also written with thousands commas, a currency sign or a percent
 * (number_format(), fmt_money(): "-1,250.00", "-$40.00", "-5%"), is left as it
 * is: a spreadsheet reads it as a number and it can never run as a formula.
 */
function csv_cell($v): string {
    $v = (string)$v;
    if (is_numeric($v)) return $v;
    if (preg_match('/^[-+]?\$?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?%?$/', $v)) return $v;
    return preg_match('/^(?:[\x00-\x20]*[=+\-@]|[\t\r\n])/', $v) ? "'" . $v : $v;
}

/**
 * One CSV row, with RFC-style escaping (which also avoids PHP 8.4 CSV
 * deprecation output). Every text cell goes through csv_cell() here (4.28.0,
 * N8), so no download can forget the formula guard; numbers and empty cells
 * (null) pass unchanged, and a cell the caller already escaped is not changed again.
 */
function write_csv_row($stream, array $fields): int|false {
    foreach ($fields as $k => $v) if (is_string($v)) $fields[$k] = csv_cell($v);
    return fputcsv($stream, $fields, ',', '"', '');
}

/* ---------- Authenticator (TOTP) seeds, encrypted at rest (4.28.0) ----------
   users.totp_secret holds "v1:" + base64(iv 12 bytes, GCM tag 12 bytes, the
   20-byte seed encrypted with AES-256-GCM) under the private key file that
   meeting and QuickBooks tokens use (meeting_key(), private/meeting_tokens.key).
   That is 63 characters, so it fits the existing varchar(64) column: no
   database change is needed. A backup of the database alone no longer holds
   anyone's second factor. A seed stored before 4.28.0 (plain base32) is still
   read, and is stored again encrypted the next time it signs someone in. */
const TOTP_SEAL_PREFIX = 'v1:';

/** Base32 (RFC 4648, no padding) for the seed, kept here so security.php does not
 *  depend on inc/totp.php, which some pages load with a plain require. */
function totp_seed_b32(string $bytes, bool $decode = false): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    if ($decode) {
        foreach (str_split(strtoupper($bytes)) as $c) { $v = strpos($alphabet, $c); if ($v !== false) $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT); }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) if (strlen($chunk) === 8) $out .= chr(bindec($chunk));
        return $out;
    }
    foreach (str_split($bytes) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

/** The base32 seed to check codes with, or null (none stored, or it cannot be read with this server's key). */
function totp_secret_plain(?string $stored): ?string {
    $stored = trim((string)$stored);
    if ($stored === '') return null;
    if (!str_starts_with($stored, TOTP_SEAL_PREFIX)) return $stored; // stored before 4.28.0
    $raw = base64_decode(substr($stored, strlen(TOTP_SEAL_PREFIX)), true);
    if ($raw === false || strlen($raw) <= 24) return null;
    try { $key = meeting_key(); } catch (Throwable $e) { error_log('totp_secret_plain: ' . $e->getMessage()); return null; }
    $seed = openssl_decrypt(substr($raw, 24), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 12), 'totp');
    return ($seed === false || $seed === '') ? null : totp_seed_b32($seed);
}

/** Refused storing of an authenticator seed (4.29.0): its message is worded for the person. */
final class TotpStoreRefused extends RuntimeException {}
const TOTP_STORE_REFUSED_MSG = "The authenticator app can't be turned on right now, because the server's key file (meeting_tokens.key) is missing or damaged. Nothing was changed. Ask an administrator: System health says how to fix it.";

/** What to store in users.totp_secret for a base32 seed: always the encrypted form.
 *  4.29.0 (P14): never the plain seed. When the key file cannot be used, or the seed is
 *  not a standard 20-byte one, it throws TotpStoreRefused (TOTP_STORE_REFUSED_MSG)
 *  and the caller stores nothing. */
function totp_secret_store(string $plain): string {
    if (str_starts_with(trim($plain), TOTP_SEAL_PREFIX)) return trim($plain); // already stored form
    $plain = strtoupper(trim($plain));
    $seed = ($plain !== '' && preg_match('/^[A-Z2-7]+$/', $plain)) ? totp_seed_b32($plain, true) : '';
    if (strlen($seed) !== 20 || totp_seed_b32($seed) !== $plain) {
        throw new TotpStoreRefused('The authenticator setup key was not recognised, so nothing was changed. Start the setup again.');
    }
    try {
        $iv = random_bytes(12);
        $ct = openssl_encrypt($seed, 'aes-256-gcm', meeting_key(), OPENSSL_RAW_DATA, $iv, $tag, 'totp', 12);
        if ($ct === false || strlen((string)$tag) !== 12) throw new RuntimeException('Encryption failed.');
    } catch (Throwable $e) {
        error_log('totp_secret_store: refused, the seed was not stored: ' . $e->getMessage());
        throw new TotpStoreRefused(TOTP_STORE_REFUSED_MSG, 0, $e);
    }
    return TOTP_SEAL_PREFIX . base64_encode($iv . $tag . $ct);
}

/** Null when a new authenticator seed can be stored encrypted now, else the message to show
 *  (checked before the setup starts, so nobody scans a code that cannot be kept). */
function totp_store_problem(): ?string {
    try { meeting_key(); return null; } catch (Throwable $e) { return TOTP_STORE_REFUSED_MSG; }
}

/** The message for an account whose authenticator seed is stored but cannot be read here. */
const TOTP_UNREADABLE_MSG = "Your authenticator app can't be checked on this server. Ask an administrator to reset two-step verification (System health, or Users, or reset_2fa.php in the cron folder).";

/** True when the account has the authenticator app turned on with a stored seed. This alone
 *  decides that it signs in with the app only, never whether the seed can be read: a lost
 *  key file must never turn an account back to emailed codes. */
function totp_seed_present(array $user): bool {
    return !empty($user['totp_enabled']) && trim((string)($user['totp_secret'] ?? '')) !== '';
}

/** 'none' (no authenticator app), 'ok' (its seed reads), or 'unreadable' (a seed is stored
 *  but this server cannot read it: the key file is missing, replaced or damaged). */
function totp_seed_state(array $user): string {
    if (!totp_seed_present($user)) return 'none';
    return totp_secret_plain((string)$user['totp_secret']) !== null ? 'ok' : 'unreadable';
}

/** True when a stored seed is still in the pre-4.28.0 plain form. */
function totp_secret_is_legacy(?string $stored): bool {
    $stored = trim((string)$stored);
    return $stored !== '' && !str_starts_with($stored, TOTP_SEAL_PREFIX);
}

/** After a code from $plain signed someone in: store a plain (legacy) seed encrypted.
 *  Only when the row still holds the same value, so a reset at the same moment is never undone. */
function totp_secret_upgrade(int $userId, ?string $stored, string $plain): void {
    if (!totp_secret_is_legacy($stored)) return;
    // Kept as it was when it cannot be encrypted now (no usable key file, or a non-standard seed).
    try { $new = totp_secret_store($plain); } catch (TotpStoreRefused $e) { return; }
    if (!str_starts_with($new, TOTP_SEAL_PREFIX)) return;
    try {
        db()->prepare('UPDATE users SET totp_secret = ? WHERE id = ? AND totp_secret = ?')->execute([$new, $userId, $stored]);
    } catch (Throwable $e) { error_log('totp_secret_upgrade: ' . $e->getMessage()); }
}
