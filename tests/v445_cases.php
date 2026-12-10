<?php
// Included by full_schema.php after v442_cases.php, against its synthetic database only:
// 4.45.0, the website's WCAG 2.2 AAA pass. Pages are rendered as the full_schema harness
// renders them; helpers that need no page are called directly. Synthetic people only; every
// row this file adds stays in the synthetic database, and every setting it changes is put back.
$settings445 = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$db->exec("DELETE FROM login_attempts");
putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
$admin445 = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$page445 = function (string $name, array $query, ?array $post = null) use ($renderPage, $tmp): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $renderPage($name, $query, $post);
    if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
    return $res;
};
$src445 = fn(string $file): string => (string)file_get_contents($root . '/' . $file);
try {
/* ---- Sessions kept in the site's own folder (the server's cleaner ended them early) ---- */
$priv445 = $tmp . '/priv445'; $old445 = $tmp . '/oldsess445';
@mkdir($priv445); @mkdir($old445);
$dir445 = cms_session_dir($priv445);
check($dir445 === $priv445 . '/sessions' && is_dir($dir445) && (fileperms($dir445) & 0777) === 0700 && cms_session_dir($priv445) === $dir445
    && cms_session_dir('') === null && cms_session_dir('.') === null && cms_session_dir($tmp . '/no-such-445') === null,
    'Sessions: the site makes its own sessions folder in the private folder, readable by the web server alone, and reports none when there is no private folder');
$sid445 = 'abcdefghij0123456789ABCDEF';
file_put_contents($old445 . '/sess_' . $sid445, 'user_id|i:1;');
check(cms_session_adopt($dir445, $old445, $sid445) && file_get_contents($dir445 . '/sess_' . $sid445) === 'user_id|i:1;' && !file_exists($old445 . '/sess_' . $sid445)
    && (fileperms($dir445 . '/sess_' . $sid445) & 0777) === 0600 && !cms_session_adopt($dir445, $old445, $sid445),
    'Sessions: a signed-in browser\'s session is moved into the new folder once, so the update signs nobody out, and no copy stays behind');
file_put_contents($old445 . '/sess_' . $sid445, 'user_id|i:2;');
file_put_contents($old445 . '/secret', 'x');
check(!cms_session_adopt($dir445, $old445, $sid445) && file_get_contents($dir445 . '/sess_' . $sid445) === 'user_id|i:1;'
    && !cms_session_adopt($dir445, $old445, '../secret') && !cms_session_adopt($dir445, $old445, ['a']) && !cms_session_adopt($dir445, $old445, null)
    && !cms_session_adopt($dir445, '2;' . $old445, 'abcdefghij0123456789ABCDEG') && !cms_session_adopt($dir445, $dir445, $sid445) && file_exists($old445 . '/secret'),
    'Sessions: a session already in the folder is never replaced, and an id that is not a session id, or a path in another form, moves nothing');
$boot445 = $src445('public/inc/bootstrap.php');
check(preg_match("~cfg\\('session_files'\\) !== 'system'~", $boot445) === 1 && str_contains($boot445, "ini_set('session.gc_probability', '1')") && str_contains($boot445, "ini_set('session.gc_divisor', '100')")
    && strpos($boot445, 'cms_session_adopt(') < strpos($boot445, 'session_start()') && str_contains($boot445, "ini_set('session.gc_maxlifetime', (string)(48 * 3600));") && str_contains($boot445, "PHP_SAPI !== 'cli'"),
    'Sessions: the website sets its own folder and clean-up before the session starts, and session_files = system in config.php keeps the server\'s');

/* ---- Emails with a link say how long it works ---- */
$sent445 = mktime(15, 30, 0, 12, 8, 2026);
check(email_link_expires(60, $sent445) === 'February 5, 2027' && email_link_expires(60, $sent445, 'es') === '5 de febrero de 2027' && email_link_expires(1, $sent445) === 'December 8, 2026'
    && email_link_days('consent_request') === cms_number('sign_link_days') && email_link_days('sign_request_es') === cms_number('sign_link_days') && email_link_days('survey_invite') === (defined('SURVEY_LINK_DAYS') ? SURVEY_LINK_DAYS : 120) && str_contains((string)file_get_contents($root . '/public/survey.php'), "define('SURVEY_LINK_DAYS', 120)") && email_link_days('portal_link') === 0,
    'Link emails: the last whole day a link works is named in words, in English and Spanish, from the same settings the links use');
foreach (['consent_request', 'release_request', 'sign_request', 'survey_invite', 'report_cover'] as $key445) {
    foreach (['', '_es'] as $suffix445) {
        [, $body445] = email_template($key445 . $suffix445, ['name' => 'Ottoline Fenwick', 'client' => 'Rosalind Thistlewood', 'link' => 'https://example.invalid/x', 'title' => 'Synthetic form']);
        $want445 = email_link_expires(email_link_days($key445), null, $suffix445 === '' ? 'en' : 'es');
        if (!isset(EMAIL_TEMPLATES[$key445 . $suffix445])) { check($key445 === 'report_cover' && $suffix445 === '_es', "Link emails: $key445$suffix445 is the only one with no template of its own"); continue; }
        $phrase445 = $key445 === 'report_cover' ? '(it works through ' . $want445 . ')' : ($suffix445 === '' ? 'This link works through ' . $want445 . '.' : 'Este enlace funciona hasta el ' . $want445 . '.');
        check(str_contains($body445, $phrase445) && !str_contains($body445, '{expires}')
            && !preg_match('~about a minute|under a minute|quick questions|one click|menos de un minuto|un solo clic~i', $body445) && $body445 === strip_tags($body445),
            "Link emails: $key445$suffix445 names the day its link stops working, promises no reading time, and stays plain text");
    }
}

/* ---- PDF headings: a brand colour under 7 to 1 on white gives way to the default ---- */
check(brand_contrast_ratio('#2563eb') > 4.5 && brand_contrast_ratio('#2563eb') < 7 && brand_contrast_ratio('#14532d') >= 7 && brand_contrast_ratio('#1e3a8a') > 10.3,
    'PDF colours: the measure puts a mid blue between 4.5 and 7 to 1 on white, and the default navy above 10 to 1');
check(str_contains($src445('public/inc/settings_admin.php'), "brand_contrast_ratio(\$hex) < 7.0) return [30, 58, 138];"),
    'PDF colours: brand_rgb() prints headings in the default navy when the saved colour is under 7 to 1 on white');

/* ---- One name for a page: its title, its heading and its menu link ---- */
$menu445 = ['index' => 'Dashboard', 'tasks' => 'Task list', 'clients' => 'Client records', 'referrals' => 'Incoming referrals', 'pipeline' => 'Intake progress',
    'portal_requests' => 'Client portal requests', 'messages' => 'Client &amp; counselor messages', 'accommodations' => 'Accommodation assessments', 'schedule' => 'Session schedule',
    'programs' => 'Group programs', 'contracts' => 'Grants &amp; contracts', 'compliance' => 'Authorizations &amp; compliance', 'kb' => 'Staff knowledge base', 'notifications' => 'Alerts'];
foreach ($menu445 as $p445 => $name445) {
    [$code, $out] = $page445($p445, []);
    $titleOk = preg_match('~<title[^>]*>(.*?)</title>~s', $out, $t445) === 1 && str_starts_with(trim($t445[1]), $name445);
    $h1Ok = preg_match('~<h1[^>]*>(.*?)</h1>~s', $out, $h445) === 1 && str_starts_with(trim(strip_tags($h445[1])), $name445);
    $linkOk = preg_match('~<a [^>]*href="' . preg_quote($p445, '~') . '\.php"[^>]*>(?:<[^>]+>)*' . preg_quote($name445, '~') . '~', $out) === 1;
    check($code === 0 && $titleOk && $h1Ok && $linkOk, "Names: $p445.php has one name, $name445, in its title, its heading and the menu");
}
$db->exec("INSERT INTO settings(name,value) VALUES('ai_feat_voice','1') ON DUPLICATE KEY UPDATE value='1'");
[$code, $out] = $page445('index', []);
check(!str_contains($out, '>Notifications<') && !str_contains($out, '>Client requests<') && !str_contains($out, '>Pipeline<'), 'Names: the menu no longer uses a second name for Alerts, Client portal requests or Intake progress');

/* ---- The page shell: the assistant and the breadcrumb are outside the main region ---- */
$mainAt445 = strpos($out, '<main id="main"');
check($mainAt445 !== false && ($v445 = strpos($out, '<aside class="wrap voice-assistant" aria-label="Voice assistant"')) !== false && $v445 < $mainAt445
    && strpos($out, 'id="voice-fab"') > $v445 && strpos($out, 'id="voice-fab"') < $mainAt445 && substr_count($out, 'id="voice-fab"') === 1,
    'Shell: the voice assistant is a named complementary region before the main content, not inside it');
[$code, $out] = $page445('client_edit', ['id' => 1]);
$mainAt445 = strpos($out, '<main id="main"');
check(($c445 = strpos($out, '<div class="wrap crumb-wrap">')) !== false && $c445 < $mainAt445 && strpos($out, 'class="breadcrumbs"', $mainAt445) === false,
    'Shell: the breadcrumb comes before the main content, so the skip link lands on the page\'s own heading');

/* ---- Long forms: each group of fields is also a heading ---- */
check(substr_count($out, '<legend><h2 class="legend-h">') >= 7 && str_contains($out, '<legend><h2 class="legend-h">Demographics</h2></legend>') && str_contains($out, '<legend><h3 class="legend-h">Closing the case</h3></legend>')
    && str_contains($out, '<legend><h2 class="legend-h">Accessibility &amp; access needs</h2> <span class="hint">') && !preg_match('~<legend>(Demographics|Case type|Case status|More details)</legend>~', $out),
    'Headings: the groups of the client form are headings inside their legends (no extra line or stop)');
[$code, $out] = $page445('track_edit', ['id' => 1]);
check(str_contains($out, '<legend><h2 class="legend-h">Track</h2></legend>') && str_contains($out, '<legend><h2 class="legend-h">Service authorization</h2></legend>'),
    'Headings: the groups of the track form are headings inside their legends');

/* ---- Pages about one client name the client and sit under the record ---- */
$client445 = (string)$db->query('SELECT name FROM clients WHERE id = 1')->fetchColumn();
foreach (['intake' => ['client' => 1], 'recommend' => ['client' => 1], 'progress_review' => ['client' => 1]] as $p445 => $q445) {
    [$code, $out] = $page445($p445, $q445);
    check($code === 0 && preg_match('~<title[^>]*>[^<]*' . preg_quote(h($client445), '~') . '~', $out) === 1 && preg_match('~class="breadcrumbs".*?href="client\.php\?id=1"~s', $out) === 1,
        "Location: $p445.php names the client in its title and has the client's record in its breadcrumb");
}

/* ---- Confirmations name the item ---- */
$db->prepare("INSERT INTO users (name,email,password_hash,role,is_active) VALUES ('Peregrine O\\'Malley \"Q\" <b>','peregrine445@example.invalid',?,'instructor',1)")->execute([password_hash('Synthetic445 password', PASSWORD_DEFAULT)]);
$u445 = (int)$db->lastInsertId();
[$code, $out] = $page445('users', ['id' => $u445]);
check($code === 0 && str_contains($out, 'onclick="return confirm(&quot;Sign Peregrine O\u0027Malley \u0022Q\u0022 \u003Cb\u003E out of the app on every phone and Mac?&quot;);"')
    && str_contains($out, 'return confirm(&quot;Email peregrine445@example.invalid a new invitation? The link in the earlier invitation stops working.&quot;);')
    && str_contains($out, 'return confirm(&quot;Reset the authenticator app of Peregrine O\u0027Malley') && !preg_match('~confirm\(\'[^\']*(this user|their authenticator)~', $out),
    'Confirmations: the user page\'s questions name the person, with the name escaped for the script and the page');
$named445 = ['public/templates.php' => "js_confirm('Delete the instrument ' . \$ins['name']", 'public/programs.php' => "js_confirm('Remove ' . \$m['name'] . ' from the cohort '",
    'public/curriculum.php' => "js_confirm('Remove the skill ' . \$s['skill']", 'public/contracts.php' => "js_confirm('Remove the deliverable ' . \$d['title']", 'public/kb.php' => "js_confirm('Delete the article ' . \$a['title']",
    'public/account.php' => "js_confirm('Remove the passkey ' . \$pk['name']", 'public/schedule.php' => "js_confirm('Cancel the ' . plain_from_html(\$which)", 'public/access_bookings.php' => "'Set the booking for ' . plain_from_html(\$which)",
    'public/track.php' => "js_confirm('Mark the homework ' . \$h_['title']", 'public/client.php' => "js_confirm('Email the outcome survey to ' . \$client['name']", 'public/signatures.php' => "js_confirm('Withdraw ' . \$s['title']",
    'public/availability.php' => "js_confirm('Remove the hours ' . availability_words(\$a)"];
foreach ($named445 as $file445 => $needle445) check(str_contains($src445($file445), $needle445), "Confirmations: $file445 asks with the item's name");
$vague445 = [];
foreach (glob($root . '/public/*.php') as $f445) {
    if (preg_match_all('~confirm\(\'(?:Remove|Delete|Cancel|Sign|Reset|Mark|Set|Turn off) (?:this|their|these) [^\']*\'~', (string)file_get_contents($f445), $m445)) $vague445[] = basename($f445) . ': ' . implode(' | ', $m445[0]);
}
check($vague445 === [], 'Confirmations: no page asks about "this" item without naming it' . ($vague445 ? ': ' . implode('; ', $vague445) : ''));

/* ---- Help: a section for each task the pages link to, and the abbreviations explained ---- */
[$code, $out] = $page445('help', []);
check($code === 0 && str_contains($out, '<h2 id="release">Signing a release form</h2>') && str_contains($out, '<h2 id="sign">Signing a document</h2>')
    && !array_filter(['2FA', 'A2P 10DLC', 'CalDAV', 'HIPAA', 'HTML', 'IP address', 'JSON', 'QR code', 'RSA-911', 'SID', 'VPAT', 'WCAG'], fn($term) => !str_contains($out, '<dt>' . $term . ' — ')),
    'Help: signing a release and signing a document have their own sections, and twelve more abbreviations are in the glossary');
$guide445 = $out; $missing445 = [];   // the help page as a signed-in administrator sees it, staff guide included
if (!function_exists('cms_help_sections')) require_once $root . '/public/inc/navigation.php';
foreach (cms_help_sections() as $script445 => $id445) {
    if (!is_file($root . '/public/' . $script445)) $missing445[] = "$script445 (no such page)";
    elseif (!preg_match('~id="' . preg_quote($id445, '~') . '"~', $guide445)) $missing445[] = "$script445 -> #$id445";
}
check(count(cms_help_sections()) >= 20 && $missing445 === [], 'Help: every page\'s Help link for staff goes to a section that exists in the staff guide' . ($missing445 ? ': ' . implode(', ', $missing445) : ''));
$layout445 = $src445('public/inc/layout.php');
check(str_contains($layout445, "if (!empty(\$GLOBALS['CMS_PAGE_SIGNED_IN']) && isset(cms_help_sections()[\$helpPage])) \$helpSection = cms_help_sections()[\$helpPage];")
    && str_contains($layout445, "'release.php' => 'release', 'sign.php' => 'sign'") && str_contains($layout445, "'<a href=\"help.php' . (\$helpSection !== '' ? '#' . \$helpSection : '')"),
    'Help: the one footer Help link opens the section for the page it is on (the staff guide for signed-in staff; release and signing for the public)');

/* ---- Sign-in: the limits are stated up front, and required fields are marked ---- */
$login445 = $src445('public/login.php'); $verify445 = $src445('public/verify.php');
check(str_contains($verify445, "\$codeExpiry = min(15, (int)cfg('otp_expiry_minutes') ?: 10)") && str_contains($verify445, 'This sign-in expires ') && str_contains($verify445, 'Send a new code gives you a new code and a new time limit.')
    && str_contains($verify445, 'After 15 minutes with no new code, you start again with your password.') && str_contains($verify445, '6-digit code <?= required_mark() ?>')
    && substr_count($login445, 'required_mark()') >= 2 && str_contains($login445, 'A code works for '),
    'Sign-in: the code page and the sign-in page say how long a code and the sign-in step last, without lengthening either, and mark their required fields');

/* ---- The client portal: offered times are chosen, named and confirmed; a list of the page's parts ---- */
$db->exec("INSERT INTO clients (name, status, email, email_verified, assigned_to) VALUES ('Ottoline Fenwick', 'Active Training', 'ottoline445@example.invalid', 1, 1)"); $c445id = (int)$db->lastInsertId();
$tok445 = bin2hex(random_bytes(24));
$db->prepare("INSERT INTO portal_tokens (client_id, token, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))")->execute([$c445id, $tok445]);
$db->prepare("INSERT INTO training_tracks (client_id,title,status,auth_number,funding_agency,authorized_hours,hourly_rate,start_date,expiration_date) VALUES (?,'V445 track','Active','V445','Synthetic VR',20,50,DATE_SUB(CURDATE(),INTERVAL 10 DAY),DATE_ADD(CURDATE(),INTERVAL 90 DAY))")->execute([$c445id]);
$db->prepare("INSERT INTO portal_requests (client_id,type,details) VALUES (?,'appointment','V445 request')")->execute([$c445id]); $pr445 = (int)$db->lastInsertId();
$offer445 = $db->prepare("INSERT INTO portal_request_offers (request_id,start_at,end_at,user_id) VALUES (?,?,?,1)");
foreach ([5, 6] as $d445) $offer445->execute([$pr445, date('Y-m-d 10:00:00', strtotime("+$d445 days")), date('Y-m-d 11:00:00', strtotime("+$d445 days"))]);
[$code, $out] = $page445('portal', ['t' => $tok445]);
check($code === 0 && substr_count($out, 'name="offer_id"') === 2 && !preg_match('~name="offer_id"[^>]*\schecked~', $out)
    && preg_match('~name="confirm_offer"[^>]*onclick="[^"]*input\[name=offer_id\]:checked[^"]*confirm\(&quot;Book this time\?&quot;\+~', $out) === 1,
    'Portal: with two offered times none is chosen in advance, and Confirm asks with the chosen time before it books');
// Confirm pressed with no time chosen: the problem is tied to that request's group of times, not a message at the top of the page.
$sess445 = fn(): string => implode('', array_map(fn($f) => (string)file_get_contents($f), glob($tmp . '/sess_*') ?: []));
$fld445 = 'offer-' . $pr445;
[$code, $out] = $page445('portal', ['t' => $tok445], ['confirm_offer' => '1', 'request_id' => (string)$pr445]);
check(str_contains($sess445(), 's:' . strlen($fld445) . ':"' . $fld445 . '";s:30:"Choose one of the times first."') && !str_contains($sess445(), '"flash"')
    && (int)$db->query("SELECT COUNT(*) FROM portal_request_offers WHERE request_id = $pr445 AND status = 'Offered'")->fetchColumn() === 2,
    'Portal: Confirm with no time chosen books nothing and keeps the problem for that request\'s own group of times (no page-level message)');
$other445 = (int)$db->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM portal_requests")->fetchColumn();
[$code, $out] = $page445('portal', ['t' => $tok445], ['confirm_offer' => '1', 'request_id' => (string)$other445]);
$s445 = $sess445();
[$code, $out] = $page445('portal', ['t' => $tok445], ['confirm_offer' => '1', 'request_id' => ['x']]);
check(!str_contains($s445, 'offer-') && str_contains($s445, 'Choose one of the times first.') && !str_contains($sess445(), 'offer-') && str_contains($sess445(), 'Choose one of the times first.'),
    'Portal: for a request that is not this client\'s, or none, the plain message is given and no request is named');
$add445 = (string)getenv('CMS_TEST_SESSION_ADD');
putenv('CMS_TEST_SESSION_ADD=' . json_encode((array)json_decode($add445, true) + ['field_errors' => [$fld445 => 'Choose one of the times first.']]));
[$code, $out] = $page445('portal', ['t' => $tok445]);
[$code, $outEs] = $page445('portal', ['t' => $tok445, 'lang' => 'es']);
putenv('CMS_TEST_SESSION_ADD=' . $add445);
$day445 = date('M j, Y', strtotime((string)$db->query("SELECT created_at FROM portal_requests WHERE id = $pr445")->fetchColumn()));
check(str_contains($out, '<title lang="en">Error — ') && substr_count($out, 'id="form-error-summary"') === 1 && !str_contains($out, 'id="form-error-summary-2"')
    && (bool)preg_match('~<form method="post" id="' . $fld445 . '"[^>]*>.*?<div class="alert alert-error" tabindex="-1" id="form-error-summary">.*?<a href="#' . $fld445 . '-1"[^>]*>Appointment, ' . preg_quote($day445, '~') . ': Choose one of the times first\.</a>~s', $out)
    && str_contains($out, 'document.getElementById("form-error-summary")'),
    'Portal: the refused Confirm has one error summary, inside that request\'s form, that takes focus, names the request and links to its first time; the title says Error');
$form445 = preg_match('~<form method="post" id="' . $fld445 . '".*?</form>~s', $out, $fm445) === 1 ? $fm445[0] : '';
check((bool)preg_match('~<fieldset role="radiogroup" aria-required="true" aria-invalid="true" aria-describedby="err-' . $fld445 . '"><legend>Choose a time <span aria-hidden="true">\*</span><span class="visually-hidden">\(required\)</span></legend>\s*<p class="field-error" id="err-' . $fld445 . '">Choose one of the times first\.</p>~', $form445)
    && substr_count($out, 'Choose one of the times first.') === 2 && !preg_match('~role="alert"|aria-live~', $form445),
    'Portal: the message is inside the group, after its legend; it is said in the summary and at the group only, and nothing in the form is a live alert');
// Round 2 (W2-3): the message is tied to the group, once, as the portal\'s "Are you still using it?" group is. On each
// radio button it was read again at every arrow press, and still after a time was chosen.
check(substr_count($form445, 'name="offer_id"') === 2 && substr_count($form445, 'aria-invalid="true"') === 1 && substr_count($form445, 'aria-describedby="err-' . $fld445 . '"') === 1
    && !preg_match('~<input type="radio"[^>]*aria-(invalid|describedby)~', $form445)
    && (bool)preg_match('~<input type="radio" id="' . $fld445 . '-1" name="offer_id" value="\d+">~', $form445)
    && !preg_match('~name="offer_id"[^>]*\schecked~', $form445),
    'Portal: the group of times is marked invalid and described by the message; no radio button carries it (nothing is said again at each arrow press), the summary\'s link still lands on the first time, and no time is chosen in advance');
check(str_contains($form445, '<span class="visually-hidden"> — Appointment, ' . $day445 . '</span></button>'),
    'Portal: the Confirm button names the request in the same words as the error summary');
check(str_contains($outEs, '<html lang="es"') && (bool)preg_match('~<a href="#' . $fld445 . '-1"[^>]*><span lang="es">(Cita, [a-záé]+, \d+ de [a-z]+)</span>: (<span lang="es">)?Primero elija una de las horas\.(</span>)?</a>~u', $outEs, $nameEs445)
    && (bool)preg_match('~<p class="field-error" id="err-' . $fld445 . '">(<span lang="es">)?Primero elija una de las horas\.(</span>)?</p>~', $outEs) && !str_contains($outEs, 'Appointment, ') && !str_contains($outEs, 'Choose one of the times first.'),
    'Portal: in Spanish the summary names the request and its day in Spanish, and the message is Spanish');
// Round 2 (W2-5): the request\'s own button names it in the same words, with the day in Spanish in full, not an English date.
$formEs445 = preg_match('~<form method="post" id="' . $fld445 . '".*?</form>~s', $outEs, $fmEs445) === 1 ? $fmEs445[0] : '';
check(isset($nameEs445[1]) && str_contains($formEs445, '<span class="visually-hidden"> — <span lang="es">' . $nameEs445[1] . '</span></span></button>')
    && !preg_match('~<button type="submit" name="confirm_offer".*?lang="en".*?</button>~s', $formEs445) && !str_contains($formEs445, $day445),
    'Portal: in Spanish the Confirm button and the error summary name the request the same way, with the day in Spanish words in both (no English date in the button)');
[$code, $out] = $page445('portal', ['t' => $tok445]);
[$code, $outEs] = $page445('portal', ['t' => $tok445, 'lang' => 'es']);
check(!str_contains($out, 'form-error-summary') && !str_contains($out, 'aria-describedby="err-' . $fld445 . '"') && str_contains($out, '<input type="radio" id="' . $fld445 . '-2" name="offer_id"') && str_contains($out, '<input type="hidden" name="request_id" value="' . $pr445 . '">'),
    'Portal: without the problem the form has no summary and no error attributes, and each time has its own id');
check((bool)preg_match('~<form method="post" id="' . $fld445 . '"[^>]*>.*?<fieldset role="radiogroup" aria-required="true"\s*><legend>Choose a time ~s', $out)
    && isset($nameEs445[1]) && str_contains($outEs, '<span class="visually-hidden"> — <span lang="es">' . $nameEs445[1] . '</span></span></button>'),
    'Portal: without the problem the times are still a radio group marked required, not invalid, and the Spanish button names the request the same way');
$db->exec("DELETE FROM portal_request_offers WHERE request_id = $pr445 ORDER BY id DESC LIMIT 1");
[$code, $out] = $page445('portal', ['t' => $tok445]);
check(substr_count($out, 'name="offer_id"') === 1 && preg_match('~name="offer_id"[^>]*\schecked~', $out) === 1, 'Portal: a single offered time is chosen already');
$tocOk445 = preg_match('~<details class="card"><summary>On this page</summary><nav aria-label="On this page"><ul>(.*?)</ul></nav></details>~s', $out, $toc445) === 1;
$tocIds445 = []; if ($tocOk445) { preg_match_all('~<a href="#([\w-]+)">~', $toc445[1], $ti445); $tocIds445 = $ti445[1]; }
check($tocOk445 && count($tocIds445) >= 4 && !array_filter($tocIds445, fn($id) => substr_count($out, 'id="' . $id . '"') !== 1) && strpos($out, '<summary>On this page') < strpos($out, '<h2 id="' . $tocIds445[0] . '"'),
    'Portal: one closed "On this page" list before the sections links to each of them (a second way to find a part of the page)');
check(str_contains($src445('public/survey.php'), "t('. There are three short questions.')") && !str_contains($src445('public/survey.php'), 'under a minute'), 'Survey: the page promises no time to finish');

/* ---- The referral form says "required" beside every asterisk ---- */
putenv('CMS_TEST_ANON=1');
[$code, $out] = $page445('community_referral', []);
putenv('CMS_TEST_ANON');
$bare445 = preg_match_all('~<span aria-hidden="true">\*</span>(?!<span class="visually-hidden">)~', $out);
check($code === 0 && $bare445 === 0 && substr_count($out, '<span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span>') >= 11,
    'Referral form: every asterisk is followed by hidden text, "(required)" on each field and group');

/* ---- Styles: hover colours, month fields, reading width, print ---- */
$css445 = $src445('public/assets/styles.css');
check(str_contains($css445, '.skip-link:hover, :root[data-theme="dark"] .skip-link:hover') && str_contains($src445('public/equipment_labels.php'), ':root .label-sheet .label a:hover { color: #1e3a8a; }')
    && brand_contrast_ratio('#1e3a8a') >= 10.3,
    'Styles: the skip link and the label links keep a 10.4 to 1 colour under the pointer in every theme');
check(substr_count($css445, 'input[type="month"]') >= 3 && str_contains($css445, ':root[data-vision-width="true"] :is(main.wrap, .crumb-wrap, .voice-assistant) { max-width: 40rem; }')
    && preg_match('~@media print\s*\{[^@]*\.site-header[^@]*display:\s*none~s', $css445) === 1 && str_contains($css445, '.nav-toggle-bars'),
    'Styles: month fields are styled as the other date fields, narrow reading width is 40rem, and print hides the menu and assistant');

/* ---- The installer: one result that takes focus, named in the title ---- */
$inst445 = $src445('dist/install.php');
check(substr_count($inst445, 'id="install-result" tabindex="-1"') === 2 && str_contains($inst445, "document.getElementById('install-result'); if (r) r.focus();") && str_contains($inst445, "\$done ? 'Installed — ' : (\$errors ? 'Error — ' : '')")
    && str_contains($inst445, '<h2>Error: the installation could not continue</h2>') && !preg_match('~class="err"[^>]*role="alert"~', $inst445) && str_contains($inst445, '<main') && str_contains($inst445, ':focus-visible{outline:3px solid #1a1a2e'),
    'Installer: the result (installed, or the errors) is in the title and takes focus once, inside a main region, with a visible focus ring');
/* ---- Round 1 of the release audit: the smaller website findings ---- */
check(str_contains($src445('public/inc/privacy_es.php'), '(<span lang="en">Health Insurance Portability and Accountability Act</span>)'),
    'Privacy (Spanish): the English name of the law is marked lang="en"');
check(str_contains(CONFIG_OVERRIDES['app.otp_expiry_minutes'][0], '3 to 30') && str_contains(CONFIG_OVERRIDES['app.otp_expiry_minutes'][0], 'at most 15 on the website') && str_contains($src445('public/verify.php'), "min(15, (int)cfg('otp_expiry_minutes') ?: 10)"),
    'Settings: the sign-in code minutes label says the website uses at most 15, as verify.php does');
[$code, $out] = $page445('portal_requests', []);
check($code === 0 && !preg_match('~<summary[^>]*>\s*<h[1-6]~', $out) && (!str_contains($out, 'Close several requests at once') || (bool)preg_match('~<h2 class="legend-h">Close several requests at once</h2>\s*<details[^>]*><summary id="bulk-h">Choose the requests to close</summary>~', $out)),
    'Portal requests: no heading sits inside a disclosure\'s summary; "Close several requests at once" is a heading before it');
check(!preg_match('~<summary[^>]*>\s*<h[1-6]~', $src445('public/portal_requests.php')), 'Portal requests: the page\'s source has no heading inside a summary');
$guide445 = $src445('public/inc/staff_guide.php');
check(str_contains($guide445, 'If they agreed to texts, they also get a text. It goes out with the next round of text reminders') && str_contains($src445('cron/session_reminders.php'), 'sms_notified')
    && str_contains($guide445, 'use Move question up or Move question down'),
    'Staff guide: the quiz steps say the text goes with the next round of reminders (cron/session_reminders.php sends it) and how to change the order of questions');
/* ---- Dates in words for the apps (3.1.4 Abbreviations): the month and the weekday in full in the app API; the website and saved text as they were ---- */
foreach (['bookings', 'session_notes', 'records_privacy', 'billing', 'counselor_portal'] as $inc445) require_once $root . '/public/inc/' . $inc445 . '.php';
$when445 = strtotime('2026-11-20 14:00:00');
$device445 = ['device_name' => 'V445 Test phone', 'created_at' => '2026-10-03 09:00:00', 'last_used_at' => '2026-10-09 16:30:00', 'live' => 1, 'wipe_requested_at' => null, 'wiped_at' => null, 'expires_at' => '2026-11-02 09:00:00'];
$invoice445 = ['created_at' => '2026-10-01 08:00:00', 'submitted_at' => '2026-10-17', 'due_date' => '2026-11-16', 'paid_at' => null, 'status' => 'Submitted'];
$link445 = ['live' => 1, 'expires_at' => '2027-01-01 00:00:00', 'last_used_at' => null];
$words445 = fn(): array => [fmt_date_words('2026-10-03'), fmt_datetime_words('2026-10-03 09:05:00'), date_words('D, M j g:i A', $when445), date_words('D, M j, Y \M\D', $when445), booking_when('2026-11-20 14:00:00'),
    app_device_line($device445), invoice_date_lines($invoice445), vrc_portal_status_lines($link445), fmt_date_words(null), fmt_date_words('', true)];
check(dates_in_full() === false && $words445() === [fmt_date('2026-10-03'), fmt_datetime('2026-10-03 09:05:00'), 'Fri, Nov 20 2:00 PM', 'Fri, Nov 20, 2026 MD', 'Fri Nov 20, 2026 2:00 PM',
        'V445 Test phone: signed in Oct 3, 2026. Signed in, last used Oct 9, 2026 4:30 PM.', ['Created Oct 1, 2026', 'Submitted Oct 17, 2026', 'Due Nov 16, 2026'], ['Expires Jan 1, 2027', 'Never opened'], fmt_date(null), fmt_date('', true)]
    && fmt_date('2026-10-03') === 'Oct 3, 2026' && fmt_datetime('2026-10-03 09:05:00') === 'Oct 3, 2026 9:05 AM',
    'Dates: on the website a sentence keeps the short month and weekday, as fmt_date() and fmt_datetime() write them');
dates_in_full(true);
try {
    $app445 = $words445();
    $saved445 = [fmt_date('2026-10-03'), fmt_datetime('2026-10-03 09:05:00'), sessnote_subject('2026-10-20 09:00:00')];
} finally {
    dates_in_full(false);
}
check($app445 === ['October 3, 2026', 'October 3, 2026 9:05 AM', 'Friday, November 20 2:00 PM', 'Friday, November 20, 2026 MD', 'Friday, November 20, 2026, 2:00 PM',
        'V445 Test phone: signed in October 3, 2026. Signed in, last used October 9, 2026 4:30 PM.', ['Created October 1, 2026', 'Submitted October 17, 2026', 'Due November 16, 2026'], ['Expires January 1, 2027', 'Never opened'], fmt_date(null), fmt_date('', true)]
    && dates_in_full() === false,
    'Dates: for the apps the same sentences spell the month and the weekday in full, an escaped letter is kept, and a missing date is said the same way');
check($saved445 === ['Oct 3, 2026', 'Oct 3, 2026 9:05 AM', 'Session on Oct 20, 2026'],
    'Dates: what is saved or printed is unchanged in the apps: fmt_date(), fmt_datetime() and the session note\'s subject keep the short month');
$api445 = $src445('public/api.php');
check(preg_match('~^require __DIR__ \. \'/inc/core\.php\';\nrequire __DIR__ \. \'/inc/totp\.php\';\n(//[^\n]*\n)*dates_in_full\(true\);$~m', $api445) === 1
    && substr_count($api445, 'dates_in_full(') === 1 && !str_contains($src445('public/inc/bootstrap.php'), 'dates_in_full(')
    && str_contains($src445('public/inc/session_notes.php'), "return 'Session on ' . fmt_date(\$startAt);")
    && str_contains($api445, "\$sSubject = 'Session on ' . fmt_date(\$date);") && str_contains($api445, "'Written on the ' . app_device_word() . ' at ' . date('M j, Y g:i A', \$writtenTs)"),
    'Dates: only the app API turns the full words on (once, before any action; no website page does), and the text it saves (a session note\'s subject, the line under a note sent late) is written as before');
$db->exec("INSERT INTO api_tokens (user_id, token_hash, expires_at, device_name, created_at) VALUES (1, " . $db->quote(hash('sha256', 'v445-dates-device')) . ", DATE_ADD(NOW(), INTERVAL 1 DAY), 'V445 Dates phone', '2026-10-03 09:00:00')");
$dev445 = (int)$db->lastInsertId();
$devices445 = array_column($call('app_devices')['devices'] ?? [], 'text', 'id');
[$code, $out] = $page445('account', []);
$db->exec("DELETE FROM api_tokens WHERE id = $dev445");
$short445 = '~\b(Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec|Mon|Tue|Wed|Thu|Fri|Sat|Sun)\b\.?,? \d~';
check(str_starts_with((string)($devices445[$dev445] ?? ''), 'V445 Dates phone: signed in October 3, 2026. ') && !array_filter($devices445, fn($t) => preg_match($short445, (string)$t) === 1)
    && str_contains($out, '<strong>V445 Dates phone</strong>: signed in Oct 3, 2026. '),
    'Dates: the apps\' list of phones says "signed in October 3, 2026" with no short month or weekday in any line; My Account on the website still says "signed in Oct 3, 2026"');
/* ---- The audit log names a wrong Administration code in the apps (login_attempts key admin-proof-code:<id>) ---- */
$db->exec("DELETE FROM login_attempts WHERE email LIKE 'admin-proof-code:%'");
$db->exec("INSERT INTO login_attempts (ip, email, success) VALUES ('198.51.100.45', 'admin-proof-code:1', 0), ('198.51.100.45', 'admin-proof-code:987654', 0)");
[$code, $out] = $page445('audit', []);
$db->exec("DELETE FROM login_attempts WHERE email LIKE 'admin-proof-code:%'");
$name445 = (string)$db->query('SELECT name FROM users WHERE id = 1')->fetchColumn();
check($code === 0 && str_contains($out, '<td>' . h('Administration code in the app: ' . $name445) . '</td>') && str_contains($out, '<td>Administration code in the app: team member #987654</td>')
    && !str_contains($out, 'admin-proof-code:') && preg_match('~<td>Administration code in the app: [^<]+</td>\s*<td><span class="badge badge-hold">Failed</span></td>\s*<td class="muted">198\.51\.100\.45</td>~', $out) === 1,
    'Audit log: a wrong Administration code in the apps is listed as "Administration code in the app: <name>" (or the account\'s number when it is gone), Failed, with its address, never under the raw key');
} finally {
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin445['role'], $admin445['group_id']]);
    $db->exec('DELETE FROM settings');
    $restore445 = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings445 as $name => $value) $restore445->execute([$name, $value]);
    putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings445, 'v445: every setting is as it was before this file');
