<?php
// Entra ID (Microsoft) federation — OpenID Connect authorization-code flow.
// Existing users sign in through a previously linked immutable Microsoft ID.
// New users may be provisioned into the configured group when enabled.
require __DIR__ . '/inc/bootstrap.php';

$entra = entra_cfg();
if (!$entra) {
    flash('Microsoft sign-in is not enabled on this system.', 'error');
    redirect('login.php');
}

$tenant = $entra['tenant_id'];
$redirectUri = cfg('base_url') . '/sso.php';

/* ---- 4.39.0: the person confirms (or cancels) handing a Microsoft sign-in to the phone app (4.41.0: or the Mac app) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['app_confirm'])) {
    csrf_check();
    $pend = $_SESSION['sso_app_confirm'] ?? null;
    // The page's own nonce: a form from an earlier confirmation page in this browser is refused
    // (and the newer page keeps working).
    $postedNonce = is_string($_POST['app_nonce'] ?? null) ? $_POST['app_nonce'] : '';
    if (!is_array($pend) || !is_string($pend['nonce'] ?? null) || $postedNonce === '' || !hash_equals($pend['nonce'], $postedNonce)) {
        flash(SSO_APP_LINK_BAD_MSG, 'error');
        redirect('login.php');
    }
    sso_app_clear();
    $pendApp = sso_app_params($pend['scheme'] ?? null, $pend['challenge'] ?? null, $pend['state'] ?? null);
    if ($pendApp === null || (int)($pend['user_id'] ?? 0) < 1 || !is_string($pend['oid'] ?? null)) {
        flash(SSO_APP_LINK_BAD_MSG, 'error');
        redirect('login.php');
    }
    if ((int)($pend['at'] ?? 0) < time() - SSO_APP_CONFIRM_MAX_AGE) {
        flash(SSO_APP_TOO_LONG_MSG, 'error');
        redirect('login.php');
    }
    // A POST the person tapped: browsers hand a 303 to an app's own address.
    if ($_POST['app_confirm'] === 'continue') {
        // Still the same access as when the page was shown: active, the same Microsoft identity,
        // and phone sessions not ended since (sso_codes_revoke() records when).
        $cu = db()->prepare('SELECT * FROM users WHERE id = ?');
        $cu->execute([(int)$pend['user_id']]);
        $cur = $cu->fetch();
        $revokedAt = $cur && !empty($cur['api_revoked_at']) ? strtotime((string)$cur['api_revoked_at']) : null;
        if (!$cur || (int)$cur['is_active'] !== 1 || strtolower((string)($cur['entra_oid'] ?? '')) !== strtolower((string)$pend['oid'])
            || ($revokedAt !== null && $revokedAt >= (int)$pend['at'])) {
            audit(null, 'login.sso_fail', 'user', (int)$pend['user_id'], sso_app_label($pendApp) . ' sign-in: access changed before Continue');
            flash(SSO_APP_ACCESS_CHANGED_MSG, 'error');
            redirect('login.php');
        }
        $pendApp['fresh'] = !empty($pend['fresh']);   // 4.45.0: Microsoft said the password was just entered
        sso_finish_app($pendApp, ['id' => (int)$pend['user_id']], null, $pend['oid'], 303);
    }
    sso_finish_app($pendApp, null, SSO_APP_CANCELLED_MSG, null, 303);
}

/* ---- Step 1: send the user to Microsoft ---- */
if (isset($_GET['start'])) {
    unset($_SESSION['sso_link_user'], $_SESSION['sso_app'], $_SESSION['sso_app_confirm']);
    // 4.39.0: a sign-in started by the phone app (app, app_challenge, app_state) ends in the app,
    // never in a website session, and never links an account.
    if (isset($_GET['app'])) {
        $ssoAppStart = sso_app_params($_GET['app'], $_GET['app_challenge'] ?? null, $_GET['app_state'] ?? null);
        if ($ssoAppStart === null) {
            flash(SSO_APP_LINK_BAD_MSG, 'error');
            redirect('login.php');
        }
        $_SESSION['sso_app'] = $ssoAppStart + ['at' => time()];
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['link_account'])) {
        csrf_check();
        $linkUser = require_login();
        $_SESSION['sso_link_user'] = (int)$linkUser['id'];
    }
    $_SESSION['sso_state'] = bin2hex(random_bytes(16));
    $_SESSION['sso_nonce'] = bin2hex(random_bytes(16));
    // 4.29.0 (P2): a browser handed over for signing in person may still hold the staff member's
    // Microsoft session. Microsoft is then told to ask for the password again (prompt=login,
    // max_age=0), and the reply must show it did (auth_time, checked below).
    $fresh = handover_marked();
    if ($fresh) $_SESSION['sso_fresh'] = time(); else unset($_SESSION['sso_fresh']);
    // 4.39.0: an app sign-in always makes Microsoft ask for the password (prompt=login, max_age=0),
    // so a link someone else made cannot sign the app in silently; checked by auth_time in step 2.
    $url = "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/authorize?"
        . http_build_query(sso_authorize_params((string)$entra['client_id'], $redirectUri, $_SESSION['sso_state'], $_SESSION['sso_nonce'], $fresh || isset($_SESSION['sso_app'])));
    // Tests (command line only) read where the browser is sent; a web request never writes it.
    if (PHP_SAPI === 'cli' && ($locLog = getenv('CMS_TEST_SSO_LOCATION')) !== false && $locLog !== '') file_put_contents($locLog, $url);
    header('Location: ' . $url);
    exit;
}

/* ---- Step 2: Microsoft sends the user back ---- */
// 4.39.0: with an app sign-in pending, every outcome below goes back to the app (sso_fail(),
// sso_finish_app() in inc/security.php); otherwise each is the website's flash and redirect.
$hadSsoApp = isset($_SESSION['sso_app']);
$ssoApp = sso_app_pending();
// An app sign-in left longer than 15 minutes is refused: it never becomes a website sign-in.
if ($hadSsoApp && $ssoApp === null) {
    sso_app_clear();
    flash(SSO_APP_TOO_LONG_MSG, 'error');
    redirect('login.php');
}
if (isset($_GET['error'])) {
    // Anyone can request this URL, so only a reply to a sign-in this browser
    // started is recorded, only as Microsoft's short error code (never its
    // free text), and at most 10 times per address in 15 minutes.
    $state = $_GET['state'] ?? '';
    $genuineReply = is_string($state) && $state !== '' && hash_equals((string)($_SESSION['sso_state'] ?? ''), $state);
    if ($genuineReply) {
        unset($_SESSION['sso_state']);
        $recent = db()->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'login.sso_fail' AND ip = ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        $recent->execute([client_ip()]);
        if ((int)$recent->fetchColumn() < 10) {
            $err = substr((string)preg_replace('/[^a-z_]/', '', strtolower(is_string($_GET['error']) ? $_GET['error'] : '')), 0, 60);
            $desc = is_string($_GET['error_description'] ?? null) && preg_match('/AADSTS\d{1,9}/', $_GET['error_description'], $m) ? ' ' . $m[0] : '';
            audit(null, 'login.sso_fail', 'user', null, 'Microsoft returned ' . ($err !== '' ? $err : 'an error') . $desc);
        }
    }
    // A cancelled link from My Account goes back there (the user is still signed in).
    $wasLink = !empty($_SESSION['sso_link_user']);
    unset($_SESSION['sso_link_user']);
    if ($wasLink) {
        flash('Microsoft sign-in was cancelled or failed, so your Microsoft account was not linked.', 'error');
        redirect('account.php');
    }
    sso_fail('Microsoft sign-in was cancelled or failed. You can sign in with your password instead.', 'login.php', $genuineReply);
}

// Text only: anything else (code[]=…) is treated as missing, as the error branch above does.
$code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
$state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
if ($code === '' || $state === '' || !hash_equals((string)($_SESSION['sso_state'] ?? ''), $state)) {
    // Not a reply to this browser's sign-in: the website's answer, and an app sign-in is left as it is.
    flash('Sign-in session did not match — please try again.', 'error');
    redirect('login.php');
}
unset($_SESSION['sso_state']);

/* Exchange the code for tokens (confidential client, direct TLS to Microsoft) */
$ch = curl_init("https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'client_id' => $entra['client_id'],
        'client_secret' => $entra['client_secret'],
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $redirectUri,
        'scope' => 'openid profile email',
    ]),
    CURLOPT_TIMEOUT => 20,
]);
// Tests (command line only) give Microsoft's token reply in CMS_TEST_SSO_TOKENS, as
// meeting_http() does for meetings; a web request never reads it.
if (PHP_SAPI === 'cli' && ($fakeTokens = getenv('CMS_TEST_SSO_TOKENS')) !== false && $fakeTokens !== '') {
    $resp = $fakeTokens;
} else {
    $resp = curl_exec($ch);
}
$tokens = is_string($resp) ? json_decode($resp, true) : null;
if (empty($tokens['id_token'])) {
    error_log('SSO token exchange failed: ' . substr((string)$resp, 0, 300));
    sso_fail('Microsoft sign-in could not be completed. Try again, or sign in with your password.');
}

/* Validate the ID token claims. The token came directly from Microsoft's token
   endpoint over TLS using our client secret, so source authenticity is
   established; we still verify issuer, audience, tenant, expiry, and nonce.
   GUIDs are compared without regard to letter case: Microsoft issues them in
   lower case, and a tenant or client ID saved in capitals (before 3.0.21
   federation.php kept it as typed) would otherwise fail every sign-in. */
$parts = explode('.', $tokens['id_token']);
$claims = count($parts) === 3 ? json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
$nonce = $_SESSION['sso_nonce'] ?? '';
unset($_SESSION['sso_nonce']);
if (!$claims
    || strtolower((string)($claims['iss'] ?? '')) !== strtolower("https://login.microsoftonline.com/{$tenant}/v2.0")
    || strtolower((string)($claims['aud'] ?? '')) !== strtolower((string)$entra['client_id'])
    || strtolower((string)($claims['tid'] ?? '')) !== strtolower((string)$tenant)
    || (int)($claims['exp'] ?? 0) < time()
    || $nonce === '' || !hash_equals($nonce, (string)($claims['nonce'] ?? ''))) {
    audit(null, 'login.sso_fail', 'user', null, 'ID token validation failed');
    sso_fail('Microsoft sign-in could not be verified. Please try again.');
}

$email = strtolower(trim($claims['email'] ?? $claims['preferred_username'] ?? ''));
$name = trim($claims['name'] ?? $email);
$oid = (string)($claims['oid'] ?? '');
if ($oid === '') {
    sso_fail('Your Microsoft account could not be verified. Please try again.');
}

/* An existing account is matched by email on the first Microsoft sign-in only when
   the ID token proves the person is a member of the configured tenant (owner
   decisions 2026-10-15 and, for 4.27.0, the `acct` claim present and 0 with this
   tenant's tid: see sso_email_match_allowed()). Anyone else, and anyone whose
   email differs, links from My Account while signed in. */
$linkId = (int)($_SESSION['sso_link_user'] ?? 0);
unset($_SESSION['sso_link_user']);
$linkUser = $linkId ? require_login() : null;
// Where a failure is reported: My Account for a link request (still signed in).
$failTo = $linkId ? 'account.php' : 'login.php';

/* 4.29.0 (P2): on a browser handed over for signing, a sign-in counts only when Microsoft
   asked for the password after this sign-in started (auth_time). Microsoft includes auth_time
   when the app registration has it as an optional ID token claim (Federation explains). */
$freshAt = (int)($_SESSION['sso_fresh'] ?? 0);
unset($_SESSION['sso_fresh']);
$freshNeeded = !$linkId && ($freshAt > 0 || handover_marked());
if ($freshNeeded) {
    // Whether the app registration sends auth_time is shown on Federation and System health:
    // without it Microsoft sign-in can never pass this check.
    if (!isset($claims['auth_time'])) set_setting('sso_auth_time_missing', date('Y-m-d'));
    elseif ((string)(setting('sso_auth_time_missing') ?? '') !== '') set_setting('sso_auth_time_missing', '');
}
if ($freshNeeded && ($freshAt === 0 || !sso_fresh_auth_ok($claims, $freshAt))) {
    audit(null, 'login.sso_fail', 'user', null, 'browser handed over for signing: Microsoft did not confirm a new password entry' . (isset($claims['auth_time']) ? '' : ' (no auth_time claim)'));
    sso_fail(HANDOVER_SSO_MSG);
}

/* 4.39.0: an app sign-in counts only when Microsoft asked for the password after it started
   (auth_time). Without the auth_time claim it is allowed (Microsoft was still told prompt=login),
   and Federation and System health say the claim is missing, as for a hand-over. */
// 4.45.0: whether Microsoft said so is kept with the app's code, because a proof of identity
// for administration in the apps needs it said (the sign-in itself is still allowed without).
$ssoAppFresh = $ssoApp !== null && isset($claims['auth_time']) && sso_fresh_auth_ok($claims, (int)$ssoApp['at']);
if ($ssoApp !== null) {
    if (!isset($claims['auth_time'])) {
        set_setting('sso_auth_time_missing', date('Y-m-d'));
    } elseif (!sso_fresh_auth_ok($claims, (int)$ssoApp['at'])) {
        audit(null, 'login.sso_fail', 'user', null, sso_app_label($ssoApp) . ' sign-in: Microsoft did not confirm a new password entry');
        sso_fail(SSO_APP_NO_PASSWORD_MSG);
    } elseif ((string)(setting('sso_auth_time_missing') ?? '') !== '') {
        set_setting('sso_auth_time_missing', '');
    }
}

/* 4.29.0 (P1): the Microsoft identity is looked up on every account, deactivated ones
   included. An identity that belongs to a deactivated account never signs in, links or
   gets a new account, whatever its email is now (a changed name or email would otherwise
   pass the email checks below and provision a fresh, active account). */
$u = db()->prepare('SELECT * FROM users WHERE entra_oid = ? ORDER BY is_active DESC, id');
$u->execute([$oid]);
$oidRows = $u->fetchAll();
$user = null;
foreach ($oidRows as $r) if ((int)$r['is_active'] === 1) { $user = $r; break; }
if (!$user && $oidRows) {
    $gone = $oidRows[0];
    audit(null, 'login.sso_fail', 'user', (int)$gone['id'], 'Microsoft identity belongs to a deactivated account; refused' . ($linkId ? ' (link)' : '') . ($email !== '' ? ': ' . $email : ''));
    sso_fail($linkId ? 'That Microsoft account belongs to a deactivated account here, so it cannot be linked. Ask an administrator.'
        : 'The account here for this Microsoft account has been deactivated. Ask an administrator if you need access.', $failTo);
}
if ($user && $linkId && (int)$user['id'] !== $linkId) {
    sso_fail('That Microsoft identity is already linked to another account.', 'account.php');
}

if (!$user && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $u = db()->prepare('SELECT * FROM users WHERE email = ? AND is_active = 1 AND entra_oid IS NULL');
    $u->execute([$email]);
    if ($user = $u->fetch()) {
        if ($linkId ? !sso_link_authorized($linkId, $linkUser, (int)$user['id'])
                    : !sso_email_match_allowed($claims, "https://login.microsoftonline.com/{$tenant}/v2.0")) {
            audit(null, 'login.sso_fail', 'user', (int)$user['id'], ($linkId ? 'link refused: ' : 'not shown to be a member of this tenant (acct claim), so not matched by email: ') . $email);
            sso_fail($linkId ? 'That Microsoft account could not be linked to this account. Please try again.'
                : SSO_EMAIL_MATCH_REFUSED_MSG, $failTo);
        }
        $bind = db()->prepare('UPDATE users SET entra_oid = ? WHERE id = ? AND entra_oid IS NULL AND is_active = 1');
        $bind->execute([$oid, (int)$user['id']]);
        if ($bind->rowCount() !== 1) {
            sso_fail('Account linking changed during this request. Please try again.', 'account.php');
        }
        audit((int)$user['id'], 'user.sso_bind', 'user', (int)$user['id'], 'linked to Microsoft account ' . $email);
    }
}

/* An account here already has this email but cannot be used: deactivated, or
   linked to a different Microsoft identity (e.g. a recreated Microsoft account).
   Say which, rather than failing on the duplicate email when provisioning. */
if (!$user && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $ex = db()->prepare('SELECT id, is_active, entra_oid FROM users WHERE email = ?');
    $ex->execute([$email]);
    if ($existing = $ex->fetch()) {
        $deactivated = !(int)$existing['is_active'];
        audit(null, 'login.sso_fail', 'user', (int)$existing['id'], $deactivated
            ? 'account is deactivated: ' . $email : 'email already linked to a different Microsoft identity: ' . $email);
        sso_fail($deactivated
            ? 'The account here for ' . $email . ' has been deactivated. Ask an administrator if you need access.'
            : 'The account here for ' . $email . ' is linked to a different Microsoft identity, so this one cannot sign in to it. Ask an administrator for help.', $failTo);
    }
}

if (!$user && !$linkId && !empty($entra['auto_provision_group']) && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
    /* 4.28.0 (N1): an account is created only for a member of the organisation's own
       tenant, by the same rule as matching by email (acct claim 0, no other
       organisation's idp). A guest (B2B) invited into the tenant passes every
       ID-token check above but is not staff, so no account is made for them. */
    if (!sso_email_match_allowed($claims, "https://login.microsoftonline.com/{$tenant}/v2.0")) {
        audit(null, 'login.sso_fail', 'user', null, 'not shown to be a member of this tenant (acct claim), so no account was created: ' . $email);
        sso_fail('Your Microsoft account (' . $email . ') is not a member of this organisation, so no account was created for it. Ask an administrator to add you.');
    }
    $g = db()->prepare('SELECT id FROM `groups` WHERE name = ?');
    $g->execute([$entra['auto_provision_group']]);
    if ($gid = $g->fetchColumn()) {
        try {
            db()->prepare('INSERT INTO users (name, email, password_hash, role, group_id, entra_oid) VALUES (?,?,?,?,?,?)')
                ->execute([mb_substr($name, 0, 120), $email, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), 'instructor', (int)$gid, $oid]);
        } catch (PDOException $e) {
            // Another request created the same email a moment ago.
            if ((string)$e->getCode() !== '23000') throw $e;
            audit(null, 'login.sso_fail', 'user', null, 'provisioning clashed with an existing account: ' . $email);
            sso_fail('An account for ' . $email . ' was created at the same moment. Try signing in with Microsoft again.');
        }
        $newId = (int)db()->lastInsertId();
        $u = db()->prepare('SELECT * FROM users WHERE id = ?');
        $u->execute([$newId]);
        $user = $u->fetch();
        audit($newId, 'user.provision', 'user', $newId, 'Entra SSO auto-provision into ' . $entra['auto_provision_group']);
    }
}

if (!$user) {
    audit(null, 'login.sso_fail', 'user', null, 'no matching user: ' . ($email ?: $oid));
    sso_fail($linkId
        ? "Your Microsoft account ({$email}) does not use this account's email address, so it was not linked."
        : "Your Microsoft account ({$email}) is verified, but no user with that email exists here. Ask an administrator to add you.", $failTo);
}

/* Linking from My Account: the user is already signed in, so this is not a new
   sign-in. Confirm the link and return them to My Account. */
if ($linkId) {
    flash('Your Microsoft account is linked. Next time you can use "Sign in with Microsoft".');
    redirect('account.php');
}

/* Establish the session — Microsoft enforced the tenant's own MFA policy */
// After a hand-over, Microsoft has just asked for the password (checked above): that ends the
// marker as the password and code do. Otherwise a Microsoft sign-in leaves any marker as it is.
// 4.39.0: a sign-in the app started is handed to the app only after the person confirms it here
// (no website session). What Continue needs is kept for 5 minutes.
if ($ssoApp !== null) {
    sso_app_clear();
    $confirmNonce = bin2hex(random_bytes(16));
    $_SESSION['sso_app_confirm'] = ['user_id' => (int)$user['id'], 'oid' => $oid, 'scheme' => $ssoApp['scheme'], 'challenge' => $ssoApp['challenge'],
        'state' => $ssoApp['state'], 'at' => time(), 'nonce' => $confirmNonce, 'fresh' => $ssoAppFresh];
    // The form's redirect goes to the app, so this page alone lets form-action reach its own scheme.
    header('Content-Security-Policy: ' . csp_policy($ssoApp['scheme'] . ':'));
    require_once __DIR__ . '/inc/layout.php';
    page_header('Finish signing in to the app');
    ?>
<div class="card auth-card">
  <h1>Finish signing in to the app</h1>
  <p>Signed in as <?= h((string)$user['name']) ?> (<?= h((string)$user['email']) ?>) for the app <?= h($ssoApp['scheme']) ?>. Only continue if you just chose Sign in with Microsoft in the app on this <?= h(sso_app_device($ssoApp)) ?>.</p>
  <form method="post" action="sso.php">
    <?= csrf_field() ?><input type="hidden" name="app_nonce" value="<?= h($confirmNonce) ?>">
    <button type="submit" name="app_confirm" value="continue" class="btn btn-primary">Continue to the app</button>
    <button type="submit" name="app_confirm" value="cancel" class="btn btn-secondary">Cancel</button>
  </form>
</div>
<?php
    page_footer();
    exit;
}
establish_user_session($user, $freshNeeded);
audit((int)$user['id'], 'login', 'user', (int)$user['id'], 'Entra ID SSO');
flash('Welcome back, ' . $user['name'] . '.');
redirect(resume_url_after_sign_in());
