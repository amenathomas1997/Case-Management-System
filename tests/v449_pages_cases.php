<?php
// Included by full_schema.php after v448_cases.php, against its synthetic database only: 4.49.0,
// website pages in the phone and Mac apps (inc/api_pages.php). A page here is the website's own
// page run without a browser (inc/headless.php, checked by v445_admin_cases.php), so these cases
// check what this file adds: which pages a person is offered and may open, that every listed
// page can be read and described, that an administrator's powers on a page need a fresh proof
// of identity (and that without it the page is run without them, never half with them), the
// marks for the apps on links and forms, one part of a long page, and a file a page sends.
// Uses v445_admin_cases.php's request helper and proof helper. Synthetic people only; the
// administrator's account, the settings and the rows made here are put back at the end.
$settings449p = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin449p = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
$db->exec("DELETE FROM login_attempts");
$tokS449p = bin2hex(random_bytes(32));
$db->prepare("INSERT INTO users (name, email, password_hash, role) VALUES ('V449P Staff Synthetic', 'v449p-staff@example.invalid', ?, 'instructor')")->execute([password_hash('V449p-synthetic-pass-1', PASSWORD_DEFAULT)]);
$staff449p = (int)$db->lastInsertId();
$db->prepare("INSERT INTO api_tokens (user_id, token_hash, expires_at, device_name) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY), 'V449P staff phone')")->execute([$staff449p, hash('sha256', $tokS449p)]);
$auditFrom449p = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$app449p = '4.49.0 (87)';
$read449p = fn(string $page, array $q = [], ?string $token = null, string $part = '') => $req445a('GET', 'page_read', [], ['page' => $page] + ($part !== '' ? ['part' => $part] : []) + array_combine(array_map(fn($k) => 'q_' . $k, array_keys($q)), array_values($q)), $token, $app449p);
$save449p = fn(string $page, array $post, array $q = [], ?string $token = null, array $more = []) => $req445a('POST', 'page_save', ['page' => $page, 'post' => $post] + ($q ? ['query' => $q] : []) + $more, [], $token, $app449p);
// Every node of a described page of one type, wherever it sits.
$nodes449p = function (mixed $node, string $type) use (&$nodes449p): array {
    $out = [];
    if (!is_array($node)) return $out;
    if (($node['type'] ?? '') === $type) $out[] = $node;
    foreach ($node as $child) if (is_array($child)) $out = array_merge($out, $nodes449p($child, $type));
    return $out;
};
// With CMS_TEST_PAGES_FIXTURES=<folder>, real answers are written there: tests/fixtures/pages449
// holds a set, which the iPhone/Mac and Android parsers are run on (one contract, three readers).
$fix449p = function (string $name, int $status, array $answer): void {
    $dir = (string)getenv('CMS_TEST_PAGES_FIXTURES');
    // (The answers were decoded to arrays: an empty object the server sent is made an object again.)
    $objects = function (array &$node) use (&$objects): void {
        foreach ($node as $k => &$v) { if (!is_array($v)) continue; if ($v === [] && in_array($k, ['query', 'errors'], true)) $v = new stdClass(); else $objects($v); }
    };
    $objects($answer);
    // (A proof just given has its full ten minutes in the files, whichever second the answer was made in.)
    if (($answer['proof']['proved'] ?? false) === true && (int)$answer['proof']['seconds_left'] >= 590) $answer['proof']['seconds_left'] = 600;
    if ($dir !== '' && is_dir($dir)) file_put_contents($dir . '/' . $name . '.json', json_encode(['status' => $status, 'answer' => $answer], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
};
try {
    require_once $root . '/public/inc/api_admin_policy.php';
    // The lists of pages, read from the file (it is a part of api.php and does not load on its own).
    $src449p = (string)file_get_contents($root . '/public/inc/api_pages.php');
    preg_match_all("/^    '([a-z_]+)' => \\['[^\\n]*?, (?:'([a-z]+)'|null), (true|false)\\],\$/m", $src449p, $m449p, PREG_SET_ORDER);
    $pages449p = [];
    foreach ($m449p as $row449p) $pages449p[$row449p[1]] = ['perm' => $row449p[2] !== '' ? $row449p[2] : null, 'listed' => $row449p[3] === 'true'];
    check(count($pages449p) >= 40 && isset($pages449p['invoices'], $pages449p['audit'], $pages449p['client']) && $pages449p['audit']['perm'] === 'admin' && !$pages449p['client']['listed'],
        'v449 pages: the list of pages is read from inc/api_pages.php (' . count($pages449p) . ' pages)');
    foreach (array_keys($pages449p) as $id449p) check(is_file($root . '/public/' . $id449p . '.php'), "v449 pages: $id449p is a page of the website");

    // Who is offered what.
    $prove445a($tokA445a, false);
    [$st449p, $list449p] = $req445a('GET', 'pages', [], [], null, $app449p);
    $fix449p('pages', $st449p, $list449p);
    $ids449p = array_column($list449p['pages'], 'id');
    $listed449p = array_keys(array_filter($pages449p, fn($p) => $p['listed']));
    sort($ids449p); sort($listed449p);
    check($st449p === 200 && $ids449p === $listed449p && ($list449p['proof']['proved'] ?? null) === false
        && array_column($list449p['pages'], 'admin', 'id')['audit'] === true && array_column($list449p['pages'], 'admin', 'id')['invoices'] === false,
        'v449 pages: an administrator is offered every listed page, and no page that needs a record chosen first');
    [$st449p, $listS449p] = $req445a('GET', 'pages', [], [], $tokS449p, $app449p);
    $idsS449p = array_column($listS449p['pages'], 'id');
    check($st449p === 200 && !in_array('audit', $idsS449p, true) && !in_array('trash', $idsS449p, true) && in_array('exports', $idsS449p, true) && in_array('credentials', $idsS449p, true)
        && !array_key_exists('proof', $listS449p) && !array_filter($listS449p['pages'], fn($p) => $p['admin']),
        'v449 pages: a member of staff is offered only the pages their permissions open, never an administrator page, and is never asked for a proof of identity');
    [$st449p, $d449p] = $read449p('audit', [], $tokS449p);
    check($st449p === 403 && $d449p['ok'] === false && str_contains($d449p['error'], 'does not have access'), 'v449 pages: a page that needs a permission the person lacks is refused before it is run');
    [$st449p, $d449p] = $read449p('no_such_page');
    check($st449p === 404 && str_contains($d449p['error'], 'not in this version'), 'v449 pages: a page the apps do not have is refused');
    [$st449p, $d449p] = $read449p('settings');
    check($st449p === 404, 'v449 pages: an administration section is not opened as a page (it has its own actions and proof rules)');

    // Every listed page can be read by an administrator and is described.
    $thin449p = [];
    foreach ($listed449p as $id449p) {
        [$st449p, $d449p] = $read449p($id449p);
        // (A page that draws one thing and ends the request itself is answered as PHP ends: the command line has no status then, 0. Over HTTP it is 200, checked below.)
        if (!in_array($st449p, [200, 0], true) || empty($d449p['ok']) || trim((string)$d449p['title']) === '' || !is_array($d449p['blocks']) || !$d449p['blocks']) $thin449p[] = "$id449p ($st449p " . substr((string)($d449p['error'] ?? ''), 0, 80) . ')';
        if (getenv('CMS_TEST_PAGES_INFO')) fwrite(STDERR, sprintf("INFO449 %-24s %d title=%s blocks=%d forms=%d tables=%d links=%d as_admin=%s parts=%s\n", $id449p, $st449p, $d449p['title'] ?? '', count($d449p['blocks'] ?? []),
            count($nodes449p($d449p['blocks'] ?? [], 'form')), count($nodes449p($d449p['blocks'] ?? [], 'table')), count($nodes449p($d449p['blocks'] ?? [], 'link')), json_encode($d449p['as_admin'] ?? null), json_encode($d449p['admin_parts'] ?? null)));
    }
    check($thin449p === [], 'v449 pages: every listed page is read and described for the apps' . ($thin449p ? ': ' . implode('; ', $thin449p) : ''));

    // An administrator page: read without proof, saved only with it.
    [$st449p, $d449p] = $read449p('vendors');
    $fix449p('read_admin_page', $st449p, $d449p);
    $forms449p = $nodes449p($d449p['blocks'], 'form');
    $postForms449p = array_values(array_filter($forms449p, fn($f) => $f['method'] === 'post'));
    $marked449p = $postForms449p && !array_filter($postForms449p, fn($f) => array_filter($f['actions'], fn($a) => empty($a['proof'])));
    check($st449p === 200 && $d449p['as_admin'] === true && $d449p['admin_parts'] === false && $marked449p,
        'v449 pages: an administrator page is read without a proof of identity, and every button that saves is marked as needing one');
    $vendorsBefore449p = (int)$db->query('SELECT COUNT(*) FROM vendor_agreements')->fetchColumn();
    [$st449p, $d449p] = $save449p('vendors', ['add_vendor' => '1', 'name' => 'V449P Vendor Synthetic']);
    $fix449p('save_proof_required', $st449p, $d449p);
    check($st449p === 403 && ($d449p['proof_required'] ?? false) === true && (int)$db->query('SELECT COUNT(*) FROM vendor_agreements')->fetchColumn() === $vendorsBefore449p,
        'v449 pages: a save on an administrator page without a fresh proof of identity is refused before the page is run');
    [$st449p, $d449p] = $save449p('vendors', ['add_vendor' => '1', 'name' => 'V449P Vendor Synthetic'], [], $tokS449p);
    check($st449p === 403 && (int)$db->query('SELECT COUNT(*) FROM vendor_agreements')->fetchColumn() === $vendorsBefore449p, 'v449 pages: a member of staff cannot save on an administrator page');

    // With a fresh proof the same save is run, and the page's own message comes back.
    $prove445a($tokA445a);
    [$st449p, $d449p] = $save449p('vendors', ['add_vendor' => '1', 'vendor' => 'V449P Vendor Synthetic', 'service' => 'Synthetic braille embossing', 'agreement_status' => 'Signed']);
    check($st449p === 200 && $d449p['ok'] === true && str_contains((string)$d449p['message'], 'V449P Vendor Synthetic') && (int)$db->query("SELECT COUNT(*) FROM vendor_agreements WHERE vendor = 'V449P Vendor Synthetic'")->fetchColumn() === 1,
        'v449 pages: with a fresh proof of identity the save on an administrator page is run and answers with the page\'s own message' . ($st449p === 200 ? '' : ': ' . json_encode([$st449p, $d449p['error'] ?? null, $d449p['errors'] ?? null])));
    $db->exec("DELETE FROM vendor_agreements WHERE vendor = 'V449P Vendor Synthetic'");
    $prove445a($tokA445a, false);

    // A page any member of staff has, with more for an administrator (My credentials: anyone's).
    $credOf449p = fn(int $u): int => (int)$db->query('SELECT COUNT(*) FROM staff_credentials WHERE user_id = ' . $u)->fetchColumn();
    [$st449p, $d449p] = $read449p('credentials', ['user' => (string)$staff449p]);
    $fix449p('read_staff_page_admin_parts', $st449p, $d449p);
    check($st449p === 200 && $d449p['as_admin'] === false && $d449p['admin_parts'] === true && !str_contains(json_encode($d449p), 'V449P Staff Synthetic'),
        'v449 pages: without a fresh proof an administrator sees a staff page as any member of staff does (their own credentials, not the person asked for), and is told the page has administrator parts');
    $cred449p = ['save_credential' => '1', 'credential_id' => '0', 'user_id' => (string)$staff449p, 'type' => 'Other', 'other_name' => 'V449P Synthetic Certificate', 'number' => '', 'issuer' => '', 'issued_on' => '', 'expires_on' => '', 'notes' => ''];
    $mine449p = $credOf449p(1); $theirs449p = $credOf449p($staff449p);
    [$st449p, $d449p] = $save449p('credentials', $cred449p, ['user' => (string)$staff449p], null, ['as_admin' => true]);
    check($st449p === 403 && ($d449p['proof_required'] ?? false) === true && $credOf449p(1) === $mine449p && $credOf449p($staff449p) === $theirs449p,
        'v449 pages: a form that was drawn with an administrator\'s powers is refused once the proof has run out; it is never run without them (which would save it on the administrator\'s own record)');
    $prove445a($tokA445a);
    [$st449p, $d449p] = $read449p('credentials', ['user' => (string)$staff449p]);
    $fix449p('read_staff_page_as_admin', $st449p, $d449p);
    $credForms449p = $nodes449p($d449p['blocks'] ?? [], 'form');
    check($st449p === 200 && $d449p['as_admin'] === true && $d449p['admin_parts'] === false && str_contains((string)$d449p['title'], 'V449P Staff Synthetic')
        && $credForms449p && !array_filter($credForms449p, fn($f) => $f['method'] === 'post' && array_filter($f['actions'], fn($a) => empty($a['proof']))),
        'v449 pages: with a fresh proof the page is drawn with the administrator\'s powers (the person asked for), and its saving buttons are marked as needing the proof');
    [$st449p, $d449p] = $save449p('credentials', $cred449p, ['user' => (string)$staff449p], null, ['as_admin' => true]);
    $fix449p('save_done', $st449p, $d449p);
    [$stE449p, $dE449p] = $save449p('credentials', ['other_name' => ''] + $cred449p, ['user' => (string)$staff449p], null, ['as_admin' => true]);
    $fix449p('save_field_errors', $stE449p, $dE449p);
    check($stE449p === 422 && $dE449p['ok'] === false && (array)$dE449p['errors'], 'v449 pages: a save the page refuses comes back with the page\'s own errors, by field' . ': ' . json_encode([$stE449p, $dE449p['error'] ?? null]));
    check($st449p === 200 && $d449p['ok'] === true && $credOf449p($staff449p) === $theirs449p + 1 && $credOf449p(1) === $mine449p,
        'v449 pages: with a fresh proof that form is saved for the person it was drawn for' . ($st449p === 200 ? '' : ': ' . json_encode([$st449p, $d449p['error'] ?? null, $d449p['errors'] ?? null])));
    // The same form sent as drawn without the powers, while a proof happens to be fresh: run without them.
    [$st449p, $d449p] = $save449p('credentials', ['other_name' => 'V449P Synthetic Second Certificate'] + $cred449p, ['user' => (string)$staff449p]);
    check($credOf449p($staff449p) === $theirs449p + 1 && $credOf449p(1) === $mine449p + ($st449p === 200 ? 1 : 0),
        'v449 pages: a form sent as drawn without the administrator\'s powers is run without them even while a proof is fresh: it can only reach the sender\'s own record');
    $db->exec("DELETE FROM staff_credentials WHERE name LIKE 'V449P Synthetic%'");
    $prove445a($tokA445a, false);

    // A step the page does and then leaves by a redirect inside its own try/catch (Throwable):
    // what it did is what is answered, not the catch's "failed" (a browser leaves at the first redirect).
    $db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('V449P Keep Synthetic', 1, 'Active')"); $keep449p = (int)$db->lastInsertId();
    $db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('V449P Duplicate Synthetic', 1, 'Active')"); $dupe449p = (int)$db->lastInsertId();
    $prove445a($tokA445a);
    [$st449p, $d449p] = $save449p('client_merge', ['do_merge' => '1', 'keep' => (string)$keep449p, 'merge' => (string)$dupe449p]);
    check($st449p === 200 && $d449p['ok'] === true && str_contains((string)$d449p['message'], 'Records merged') && !str_contains(json_encode($d449p), 'Merge failed')
        && (int)$db->query('SELECT COUNT(*) FROM clients WHERE id = ' . $dupe449p)->fetchColumn() === 0,
        'v449 pages: a merge that was done is answered as done, with the page\'s own sentence' . ': ' . json_encode([$st449p, $d449p['error'] ?? $d449p['message'] ?? null]));
    [$st449p, $d449p] = $save449p('vendors', ['add_vendor' => '1', 'vendor' => 'V449P Vendor Synthetic', 'service' => 'Synthetic braille embossing', 'agreement_status' => 'Signed']);
    check($st449p === 403 && ($d449p['proof_required'] ?? false) === true, 'v449 pages: a merge uses its proof of identity up: the next administrator step asks again');

    // What a page keeps in the browser's session between requests is kept for the app session:
    // the same Add vendor form sent twice (a retry after a lost answer) adds one vendor.
    $prove445a($tokA445a);
    $twice449p = ['add_vendor' => '1', 'vendor' => 'V449P Vendor Synthetic', 'service' => 'Synthetic braille embossing', 'agreement_status' => 'Signed', 'idem_key' => '4490A1B2-0000-4000-8000-00000000449A'];
    [$st449p, $d449p] = $save449p('vendors', $twice449p);
    [$st2449p, $d2449p] = $save449p('vendors', $twice449p);
    check($st449p === 200 && $st2449p === 200 && str_contains((string)$d2449p['message'], 'sent twice') && (int)$db->query("SELECT COUNT(*) FROM vendor_agreements WHERE vendor = 'V449P Vendor Synthetic'")->fetchColumn() === 1,
        'v449 pages: a form sent twice from an app is saved once, as from a browser (the page\'s own guard, kept for the app session)' . ': ' . json_encode([$st449p, $st2449p, $d2449p['message'] ?? $d2449p['error'] ?? null]));
    $db->exec("DELETE FROM vendor_agreements WHERE vendor = 'V449P Vendor Synthetic'");
    $prove445a($tokA445a, false);

    // A form's group of ticked boxes in a page's query (a custom report's columns) travels as one text.
    [$st449p, $d449p] = $read449p('custom_reports');
    $colsField449p = null;
    foreach ($nodes449p($d449p['blocks'] ?? [], 'form') as $f449p) foreach ($f449p['fields'] ?? [] as $fld449p) if (($fld449p['name'] ?? '') === 'cols') $colsField449p = $fld449p;
    $colOpts449p = array_slice(array_column($colsField449p['options'] ?? [], 'value'), 1, 2);
    if (count($colOpts449p) === 2) {
        [$st449p, $d449p] = $req445a('POST', 'page_read', ['page' => 'custom_reports', 'query' => ['cols' => implode("\x1f", $colOpts449p) . "\x1f"]], [], null, $app449p);
        $colsBack449p = null;
        foreach ($nodes449p($d449p['blocks'] ?? [], 'form') as $f449p) foreach ($f449p['fields'] ?? [] as $fld449p) if (($fld449p['name'] ?? '') === 'cols') $colsBack449p = $fld449p['value'];
        // One item alone is still a list: each item is followed by the separator.
        [$st1449p, $d1449p] = $req445a('POST', 'page_read', ['page' => 'custom_reports', 'query' => ['cols' => $colOpts449p[1] . "\x1f"]], [], null, $app449p);
        $oneBack449p = null;
        foreach ($nodes449p($d1449p['blocks'] ?? [], 'form') as $f449p) foreach ($f449p['fields'] ?? [] as $fld449p) if (($fld449p['name'] ?? '') === 'cols') $oneBack449p = $fld449p['value'];
        check($st1449p === 200 && ((array)$d1449p['query'])['cols'] === $colOpts449p[1] . "\x1f" && $oneBack449p === [$colOpts449p[1]],
            'v449 pages: a list of one item in a page\'s query is still a list' . ': ' . json_encode([$st1449p, $d1449p['query'] ?? null, $oneBack449p]));
        check($st449p === 200 && ((array)$d449p['query'])['cols'] === implode("\x1f", $colOpts449p) . "\x1f" && $colsBack449p === $colOpts449p,
            'v449 pages: a list in a page\'s query reaches the page as a list and comes back as it was sent' . ': ' . json_encode([$st449p, $d449p['query'] ?? null, $colsBack449p]));
    } else check(false, 'v449 pages: the custom report form has a group of columns to choose: ' . json_encode($colsField449p));

    // One part of a long page, by its heading's anchor.
    [$st449p, $d449p] = $read449p('credentials');
    $heads449p = array_values(array_filter($nodes449p($d449p['blocks'], 'heading'), fn($h) => ($h['anchor'] ?? '') !== ''));
    $whole449p = count($d449p['blocks']);
    if ($heads449p) {
        [$st449p, $d449p] = $read449p('credentials', [], null, (string)end($heads449p)['anchor']);
        check($st449p === 200 && ($d449p['blocks'][0]['anchor'] ?? '') === end($heads449p)['anchor'] && count($d449p['blocks']) < $whole449p, 'v449 pages: a page asked for by one of its headings is given from that heading to the next of its level');
    } else check(false, 'v449 pages: My credentials has a heading with an anchor to ask for one part by');
    [$st449p, $d449p] = $read449p('credentials', [], null, 'no-such-part');
    check($st449p === 200 && count($d449p['blocks']) === $whole449p, 'v449 pages: a part the page does not have gives the whole page');

    // Links: to another page of the family, to an administration section (marked), to the app's own client screen (marked with the id).
    $track449p = $db->query('SELECT t.id, t.client_id FROM training_tracks t JOIN clients c ON c.id = t.client_id ORDER BY t.id LIMIT 1')->fetch();
    [$st449p, $d449p] = $read449p('client', ['id' => (string)$track449p['client_id']]);
    check($st449p === 200 && $d449p['ok'] === true && count($d449p['blocks']) > 3, 'v449 pages: a client\'s record page (not listed; opened from the app\'s client screen) is read with its id' . ($st449p === 200 ? '' : ': ' . ($d449p['error'] ?? '')));
    [$st449p, $d449p] = $read449p('report', ['track' => (string)$track449p['id']]);
    check($st449p === 200 && $d449p['ok'] === true && $d449p['blocks'], 'v449 pages: a track\'s progress report page is read with the track' . ($st449p === 200 ? '' : ': ' . ($d449p['error'] ?? '')));
    $links449p = [];
    foreach (['exports', 'audit', 'counselors', 'invoices', 'unused_authorizations', 'attendance'] as $id449p) { [, $d449p] = $read449p($id449p); $links449p = array_merge($links449p, $nodes449p($d449p['blocks'] ?? [], 'link')); }
    $badLinks449p = array_filter($links449p, fn($l) => isset($l['section'])
        ? (!isset($pages449p[$l['section']]) && ($l['family'] ?? '') !== 'admin' && !isset($l['native'])) || ($l['section'] === 'track' && !isset($l['native'])) || (isset($l['native']) && ((int)($l['id'] ?? 0) <= 0 || $l['native'] !== $l['section']))
        : !isset($l['url']));
    check((bool)array_filter($links449p, fn($l) => ($l['native'] ?? '') === 'client') && (bool)array_filter($links449p, fn($l) => ($l['family'] ?? '') === 'admin' || isset($pages449p[$l['section'] ?? ''])),
        'v449 pages: the pages read have a link to a client (marked for the app\'s own client screen) and a link to another page');
    check($links449p && !$badLinks449p, 'v449 pages: every link is to a page of this family, to an administration section (marked), to the app\'s own client or track screen (with its id), or to the website by its address'
        . ($badLinks449p ? ': ' . json_encode(array_slice(array_values($badLinks449p), 0, 3)) : ''));

    // A file a page sends leaves as the page sends it. PHP's command line keeps no headers, so
    // these are asked for over HTTP from PHP's own web server, on this machine only.
    $sock449p = stream_socket_server('tcp://127.0.0.1:0'); $port449p = (int)substr(strrchr(stream_socket_get_name($sock449p, false), ':'), 1); fclose($sock449p);
    putenv('CMS_TEST_INPUT={}');
    $srv449p = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-S', '127.0.0.1:' . $port449p, '-t', $tmp], [1 => ['file', '/dev/null', 'w'], 2 => ['file', $tmp . '/v449p_server.log', 'w']], $srvPipes449p);
    try {
        for ($i449p = 0; $i449p < 50; $i449p++) { $c449p = @fsockopen('127.0.0.1', $port449p, $en449p, $es449p, 0.2); if ($c449p) { fclose($c449p); break; } usleep(100000); }
        $http449p = function (string $query, string $proofId = '') use ($port449p, $tokA445a, $app449p): array {
            $ctx = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 60, 'header' => "Authorization: Bearer $tokA445a\r\nX-App-Version: $app449p\r\n" . ($proofId !== '' ? "X-Admin-Proof: $proofId\r\n" : '')]]);
            $body = @file_get_contents('http://127.0.0.1:' . $port449p . '/api.php?' . $query, false, $ctx);
            $heads = [];
            foreach ($http_response_header ?? [] as $h) { if (str_contains($h, ':')) { [$k, $v] = explode(':', $h, 2); $heads[strtolower(trim($k))] = trim($v); } else $heads['status'] = $h; }
            return [$heads, (string)$body];
        };
        [$h449p, $b449p] = $http449p('action=page_read&page=credentials');
        $j449p = json_decode($b449p, true);
        check(str_contains($h449p['status'] ?? '', '200') && str_starts_with($h449p['content-type'] ?? '', 'application/json') && !isset($h449p['content-disposition']) && is_array($j449p) && $j449p['ok'] === true && $j449p['blocks'],
            'v449 pages: over HTTP a page is answered as JSON, with nothing of a browser page\'s headers' . (is_array($j449p) ? '' : ': ' . substr($b449p, 0, 200) . ' ' . json_encode($h449p)));
        [$h449p, $b449p] = $http449p('action=page_read&page=risk');
        $j449p = json_decode($b449p, true);
        if (is_array($j449p)) $fix449p('read_page_that_ended', 200, $j449p);
        check(str_contains($h449p['status'] ?? '', '200') && str_starts_with($h449p['content-type'] ?? '', 'application/json') && is_array($j449p) && $j449p['ok'] === true && str_contains(json_encode($j449p['blocks']), 'turned off'),
            'v449 pages: a page that says one thing and ends the request itself (an AI tool that is turned off) is answered with what it said' . ': ' . json_encode([$h449p['status'] ?? null, substr($b449p, 0, 160)]));
        $auditsExport449p = fn(): int => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom449p . " AND action LIKE '%export%'")->fetchColumn();
        $before449p = $auditsExport449p();
        [$h449p, $b449p] = $http449p('action=page_read&page=export&q_track=' . (int)$track449p['id']);
        check(str_contains($h449p['status'] ?? '', '200') && str_contains($h449p['content-disposition'] ?? '', 'attachment') && str_contains($h449p['content-disposition'] ?? '', '.csv') && str_contains($h449p['content-type'] ?? '', 'csv')
            && $b449p !== '' && json_decode($b449p, true) === null && !str_contains($b449p, '<html') && $auditsExport449p() === $before449p + 1,
            'v449 pages: a page that sends a file (a track\'s billing CSV) is answered with the file itself, its name and type as the page gave them, and the page\'s own audit entry' . ': ' . json_encode([$h449p['status'] ?? null, $h449p['content-type'] ?? null, $h449p['content-disposition'] ?? null, strlen($b449p), substr($b449p, 0, 60)]));
        [$h449p, $b449p] = $http449p('action=page_read&page=client_export&q_id=' . (int)$track449p['client_id']);
        $j449p = json_decode($b449p, true);
        check(!isset($h449p['content-disposition']) && is_array($j449p) && $j449p['ok'] === true && $j449p['admin_parts'] === true && $j449p['as_admin'] === false && str_contains(json_encode($j449p['blocks']), 'Confirm it is you'),
            'v449 pages: an administrator without a fresh proof is not sent a client\'s file (theirs holds more than other staff\'s, and a file cannot say it is the shorter one): they are asked to confirm first');
        $prove445a($tokA445a);
        [$h449p, $b449p] = $http449p('action=page_read&page=client_export&q_id=' . (int)$track449p['client_id'], $pid445a);
        $prove445a($tokA445a, false);
        check(str_contains($h449p['status'] ?? '', '200') && str_contains($h449p['content-disposition'] ?? '', '.zip') && str_starts_with($b449p, 'PK') && (!isset($h449p['content-length']) || (int)$h449p['content-length'] === strlen($b449p)),
            'v449 pages: a client\'s file (a ZIP) arrives whole and unchanged' . ': ' . json_encode([$h449p['status'] ?? null, $h449p['content-type'] ?? null, $h449p['content-disposition'] ?? null, $h449p['content-length'] ?? null, strlen($b449p)]));
        [$h449p, $b449p] = $http449p('action=page_read&page=export&q_track=999999999');
        $j449p = json_decode($b449p, true);
        check(!isset($h449p['content-disposition']) && is_array($j449p) && $j449p['ok'] === false && str_contains((string)$j449p['error'], 'no longer exists'), 'v449 pages: a file asked for something that is gone is answered in words, as JSON');
    } finally {
        proc_terminate($srv449p); proc_close($srv449p);
    }
    $srvLog449p = (string)@file_get_contents($tmp . '/v449p_server.log');
    check(!preg_match('/(Warning|Notice|Deprecated|Fatal error):/', $srvLog449p), 'v449 pages: PHP wrote no message while pages and files were served over HTTP' . (preg_match('/^.*(Warning|Notice|Deprecated|Fatal error):.*$/m', $srvLog449p, $mm449p) ? ': ' . substr($mm449p[0], 0, 300) : ''));
} finally {
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin449p['role'], $admin449p['group_id']]);
    $db->prepare('DELETE FROM api_tokens WHERE token_hash = ?')->execute([hash('sha256', $tokS449p)]);
    $db->exec('DELETE FROM settings');
    $restore449p = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings449p as $name => $value) $restore449p->execute([$name, $value]);
    $db->exec("DELETE FROM login_attempts");
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings449p, 'v449 pages: every setting is as it was before this file');
