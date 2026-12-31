<?php
declare(strict_types=1);
/*
 * Website pages in the phone and Mac apps (4.49.0; the owner's decision of 2026-12-31: what
 * was left on the website in November is in the apps too). It is 4.45.0's "administration in
 * the apps" (inc/api_admin.php, inc/headless.php) for the rest of the website: invoice
 * bookkeeping, the libraries and curricula, the period reports, downloads and exports, the VR
 * portal tracker, equipment import and labels, and the administrator pages outside the 19
 * administration sections.
 *
 * A page here IS the website's page, run without a browser. Reading one renders it and
 * describes its headings, text, forms, tables and links, which the apps draw; saving one runs
 * the page's own POST handler. So the permission check, the caseload scoping, the validation,
 * the audit entries (marked as from the app), the emails and every message are the website's,
 * and a page shows the apps only what it shows that person in a browser.
 *
 * What this file adds:
 *  - which pages the apps may open (API_PAGES), each with the permission its page asks for, so
 *    the list an app shows is the list that person can open;
 *  - a file: a page that answers with a download (a CSV, a ZIP, a PDF) is sent on as that
 *    file, in the same request (page_read and page_save answer with JSON or with the file);
 *  - an administrator's powers need a fresh proof of identity (password and a code, as for
 *    the administration sections: a phone stays signed in for weeks). A page that needs the
 *    Administration permission asks for it before every save. Any other page is shown to an
 *    administrator who has not just proved who they are as it is shown to a member of staff
 *    who is not one, and their saves run the same way: WITHOUT the Administration permission.
 *    So what only an administrator sees or may do on such a page (a legal hold, letter
 *    wording, another person's credentials) is simply not there until the proof is fresh; the
 *    answer says when a page has such parts (admin_parts), and the apps offer "Confirm it is
 *    you" to show them. A form that was drawn with those powers says so when it is sent back
 *    (as_admin), and is refused, not run without them, if the proof has run out since: a form
 *    filled in for someone else is never saved on the administrator's own record instead.
 *
 * Runs in api.php's scope once the caller's token is checked ($action, $input, $userId, $tok,
 * $resolved). Each action ends with out() or fail().
 */
// Never run on its own (fetched by address): it is a part of api.php.
if (!function_exists('db') || !isset($action, $userId, $tok, $resolved) || !is_array($tok)) { http_response_code(404); exit; }
// The functions that run and describe a page (its action switch is not run for a page_ action).
require_once __DIR__ . '/api_admin.php';

/**
 * The pages: page => [title, what it is for, group in the apps' list, the permission its page
 * asks for (null: any signed-in member of staff), whether the apps list it (false: opened
 * only from a link or from a record, because it needs to be told which record)].
 */
const API_PAGES = [
    // Billing
    'invoices' => ['Invoices', 'Create invoices from unbilled work, record payments, write off, void, add a memo, submit', 'Billing', 'billing', true],
    'vr_portal' => ['VR portal tracker', 'What has been entered in the funder\'s own portal for each track and invoice', 'Billing', 'billing', true],
    'invoice_pdf' => ['Invoice to print or save', 'An invoice as a file', 'Billing', 'billing', false],
    'export' => ['Billing spreadsheet', 'Billable work as a spreadsheet file', 'Billing', 'billing', false],
    // Reports
    'exports' => ['Spreadsheet downloads', 'Every list that can be downloaded as a spreadsheet', 'Reports', null, true],
    'analytics' => ['Business analytics', 'Referrals, clients, hours and revenue over a period', 'Reports', 'analytics', true],
    'business_summary' => ['Business summary', 'The period\'s figures, with an AI narrative to edit', 'Reports', 'analytics', true],
    'funder_report' => ['Funder report', 'Services and outcomes for one funder over a period', 'Reports', 'analytics', true],
    'outcomes' => ['Outcome report', 'Goals, competencies and case outcomes over a period', 'Reports', 'analytics', true],
    'agency_report' => ['Agency summary', 'Hours and billing by referring agency', 'Reports', 'billing', true],
    'agency_scorecard' => ['Agency scorecard', 'How each agency\'s referrals turned out', 'Reports', 'analytics', true],
    'rsa_report' => ['RSA-911 export', 'The quarter\'s cases in the RSA-911 layout', 'Reports', 'billing', true],
    'at_act_report' => ['Assistive Technology Act report', 'Device loans and demonstrations for the AT Act, and each loan\'s details', 'Reports', 'analytics', true],
    'attendance' => ['Attendance and no-shows', 'Kept, missed and cancelled sessions over a period', 'Reports', 'analytics', true],
    'capacity' => ['Capacity', 'Booked and free hours by member of staff', 'Reports', 'schedule', true],
    'custom_reports' => ['Custom reports', 'Build, save and download your own reports', 'Reports', 'analytics', true],
    'risk' => ['Risk flags', 'Cases that may need attention', 'Reports', 'analytics', true],
    'unused_authorizations' => ['Unused authorizations', 'Authorized hours that are not being used', 'Reports', 'analytics', true],
    'survey_responses' => ['Survey responses', 'What clients answered in outcome surveys', 'Reports', 'analytics', true],
    'referral_deadlines' => ['Referral deadlines', 'Referrals by the date they must be answered', 'Reports', 'referrals', true],
    'report' => ['Training progress report', 'A track\'s progress report', 'Reports', 'reports', false],
    'eval_report' => ['Assistive technology evaluation report', 'An evaluation report, to download or email', 'Reports', 'reports', false],
    'client_export' => ['Client file download', 'A client\'s whole file as a ZIP', 'Reports', 'clients', false],
    // Libraries
    'templates' => ['Goal, assessment and instrument libraries', 'The goal and assessment templates, bundles and instruments staff choose from', 'Libraries', 'templates', true],
    'curriculum' => ['Curricula and competencies', 'Create and edit curricula and their skills', 'Libraries', 'clients', true],
    'curriculum_ai' => ['Curriculum generator', 'Draft a curriculum with AI, edit it, then save or download it', 'Libraries', 'templates', true],
    'letters' => ['Letters', 'Write a letter from a template; administrators change the wording here', 'Libraries', 'clients', true],
    // Equipment
    'equipment' => ['Equipment (website page)', 'Everything on the website\'s equipment page, including a loan from a scanned label and correcting a last service date', 'Equipment', 'equipment', true],
    'equipment_import' => ['Import equipment', 'Add equipment from a spreadsheet file', 'Equipment', 'equipment', true],
    'equipment_labels' => ['Equipment QR labels', 'Labels to print for the equipment', 'Equipment', 'equipment', true],
    // People and scheduling
    'availability' => ['Availability and self-booking', 'Working hours; administrators set the rules for clients booking their own sessions', 'Scheduling', null, true],
    'credentials' => ['Credentials', 'Licences and certificates; administrators see and edit everyone\'s', 'People', null, true],
    'privacy_incidents' => ['Privacy incidents', 'Report, assess and close a privacy incident', 'People', 'clients', true],
    // A client's own page, for the administrator steps on it (a legal hold, purging an archived record).
    'client' => ['Client record (website page)', 'A client\'s page as the website shows it', 'People', 'clients', false],
    // Administrator pages outside the administration sections
    'audit' => ['Audit log', 'Who did what, and when', 'Administration', 'admin', true],
    'trash' => ['Trash', 'Restore what was deleted, or remove it for good', 'Administration', 'admin', true],
    'client_merge' => ['Merge duplicate client records', 'Join two records of the same person', 'Administration', 'admin', true],
    'client_import' => ['Import clients and authorizations', 'Add clients from a spreadsheet file', 'Administration', 'admin', true],
    'vendors' => ['Vendor agreements', 'Vendors that handle client information, and their agreements', 'Administration', 'admin', true],
    'staff_agreements' => ['Staff agreements', 'The agreements staff sign', 'Administration', 'admin', true],
    'staff_training' => ['Staff training', 'Training modules, and who is held until they finish', 'Administration', 'admin', true],
    'staff_report' => ['Staff compliance report', 'Training, agreements and credentials by member of staff', 'Administration', 'admin', true],
    'counselors' => ['Counselor portal', 'Portal access for referring counselors', 'Administration', 'admin', true],
];

/**
 * The steps whose proof is used up by one successful use (the next one asks again), as
 * API_ADMIN_SINGLE_USE for the administration sections: what cannot be undone, who is let in,
 * and who is held out.
 */
const API_PAGE_SINGLE_USE = [
    'trash' => ['purge'],
    'client' => ['purge_client'],
    'client_merge' => ['do_merge'],
    'client_import' => ['do_import'],
    'counselors' => ['send_portal', 'replace_counselor'],
    'staff_training' => ['save_hold'],
];

/**
 * What a page cannot do in an app, said at its top with a link to the website's page:
 * page => [what to say, the link's words].
 */
const API_PAGE_WEBSITE_PART = [
    'equipment_labels' => ['The QR pictures themselves are printed from the website. Here, each item opens its quick loan, return and service view.', 'Open Equipment QR labels on the website to print'],
];

/** How a list in a page's query (a form's group of ticked boxes) travels to and from the apps,
 *  whose queries are text by name: each item followed by this character (the ASCII unit
 *  separator), so a list of one item is still a list: "city\x1f", "name\x1fstatus\x1f". */
const API_PAGE_LIST_JOIN = "\x1f";

/** Page reads and saves per app session in ten minutes. */
const API_PAGES_RATE = 600;

const API_PAGE_NOT_HERE_MSG = 'That page is not in this version of the app. Update the app, or use the website.';

/** Whether a page needs the Administration permission (then every save asks for the proof). */
function api_page_is_admin(string $page): bool { return (API_PAGES[$page][3] ?? null) === 'admin'; }

/** Pages that take a second permission in place of the one listed, as the page itself does. */
const API_PAGE_ALSO_PERM = ['curriculum' => 'templates'];

/** Whether the caller may open a page: the permission its own page asks for. */
function api_page_allowed(string $page): bool {
    if (!isset(API_PAGES[$page])) return false;
    $perm = API_PAGES[$page][3];
    return $perm === null || can($perm) || (isset(API_PAGE_ALSO_PERM[$page]) && can(API_PAGE_ALSO_PERM[$page]));
}

/** Pages whose difference for an administrator is decided in a helper, not in the page's own
 *  file (inc/client_export.php, inc/list_exports.php): they have administrator parts too. */
const API_PAGE_ADMIN_PARTS_TOO = ['client_export', 'exports'];

/** Pages that answer with a file, where an administrator's file holds more than other staff's
 *  (a client's file: the texting log, other people's incident reports). A file cannot say that
 *  it is the shorter one, so an administrator is asked for the proof first. */
const API_PAGE_ADMIN_FILE = ['client_export'];

/** What a page keeps in the browser's session between drawing a form and taking it back (a
 *  one-use token, a double-send guard, a warning to confirm): kept for the app session instead. */
const API_PAGE_SESSION_KEYS = ['report_send_tokens', 'client_import_tokens', 'equipment_import_tokens', 'hold_preview', 'web_once'];
/** How long that is kept, in seconds. */
const API_PAGE_SESSION_SECONDS = 7200;

/** Whether a page that does not need the Administration permission shows or allows an
 *  administrator more than it does other staff (its source asks whether the person is one). */
function api_page_has_admin_parts(string $page): bool {
    static $seen = [];
    if (isset($seen[$page])) return $seen[$page];
    $src = isset(API_PAGES[$page]) ? (string)@file_get_contents(dirname(__DIR__) . '/' . $page . '.php') : '';
    return $seen[$page] = !api_page_is_admin($page) && (in_array($page, API_PAGE_ADMIN_PARTS_TOO, true) || preg_match('/\bcan\(\s*[\'"]admin[\'"]\s*\)/', $src) === 1);
}

/** Whether a button's step needs a fresh proof of identity when it is sent (the apps ask for it
 *  first): a form of a page that needs the Administration permission, a form drawn with an
 *  administrator's powers (it is sent back as_admin), or a step of an administration section. */
function api_page_button_needs_proof(string $page, array $post): bool {
    if (!isset(API_PAGES[$page]) && isset(API_ADMIN_SECTIONS[$page])) return api_admin_post_needs_proof($page, $post);
    return api_page_is_admin($page) || !empty($GLOBALS['API_PAGE_AS_ADMIN']);
}

/** Whether a posted form's proof is used up by its success. */
function api_page_post_single_use(string $page, array $post): bool {
    foreach (API_PAGE_SINGLE_USE[$page] ?? [] as $step) if (isset($post[$step])) return true;
    return false;
}

/** The pages and administration sections the caller's app can open from a link. */
function api_page_link_targets(): array {
    $out = [];
    foreach (API_PAGES as $id => $_) if (api_page_allowed($id)) $out[] = $id;
    // A link to an administration section opens that section (the apps use admin_section for it).
    if (can('admin')) foreach (array_keys(API_ADMIN_SECTIONS) as $id) if (!in_array($id, $out, true)) $out[] = $id;
    // A client's and a track's own screens are the apps' own (marked "native" below).
    foreach (['client', 'track'] as $id) if (can('clients') && !in_array($id, $out, true)) $out[] = $id;
    return $out;
}

/**
 * Marks, in a described page, where each link and form leads for the apps:
 *  family "admin": an administration section (admin_section / admin_save);
 *  native "client" or "track" with its id: the app's own screen for that record (a link only,
 *  and only the plain link to the record: one with other parameters stays a page).
 */
function api_page_mark(array &$node): void {
    $section = is_string($node['section'] ?? null) ? $node['section'] : null;
    if ($section !== null) {
        if (!isset(API_PAGES[$section]) && isset(API_ADMIN_SECTIONS[$section])) $node['family'] = 'admin';
        if (($node['type'] ?? '') === 'link' && in_array($section, ['client', 'track'], true)) {
            $q = (array)($node['query'] ?? []);
            $id = isset($q['id']) && ctype_digit((string)$q['id']) ? (int)$q['id'] : 0;
            if ($id > 0 && count($q) === 1) { $node['native'] = $section; $node['id'] = $id; }
            // A track's page is not one the apps open as a page: without its id it is the website's.
            if ($section === 'track' && !isset($node['native'])) {
                $node['url'] = rtrim((string)cfg('base_url'), '/') . '/track.php' . ($q ? '?' . http_build_query($q) : '');
                $node['external'] = true;
                unset($node['section'], $node['query'], $node['anchor']);
            }
        }
    }
    foreach ($node as &$child) if (is_array($child)) api_page_mark($child);
}

/** Only the part of a described page under the heading with this anchor (to the next heading
 *  of the same or a higher level): a record's long page opened for one of its parts. */
function api_page_part(array $blocks, string $anchor): array {
    $out = []; $level = null;
    foreach ($blocks as $b) {
        $isHeading = ($b['type'] ?? '') === 'heading';
        if ($level === null) {
            if ($isHeading && ($b['anchor'] ?? '') === $anchor) { $level = (int)($b['level'] ?? 2); $out[] = $b; }
            continue;
        }
        if ($isHeading && (int)($b['level'] ?? 2) <= $level) break;
        $out[] = $b;
    }
    return $out;
}

/** A page's query as a browser sends it: text, or (for a form's group of ticked boxes, such as a
 *  custom report's columns) a list of text. Keys and text as api_admin_query takes them. */
function api_page_query(mixed $raw): array {
    if (!is_array($raw)) return [];
    // A list comes from the apps as text, each item followed by API_PAGE_LIST_JOIN (their queries are text by name).
    foreach ($raw as $k => $v) if (is_string($v) && str_contains($v, API_PAGE_LIST_JOIN)) $raw[$k] = array_values(array_filter(explode(API_PAGE_LIST_JOIN, $v), fn($i) => $i !== ''));
    $out = api_admin_query($raw);
    foreach ($raw as $k => $v) {
        if (!is_string($k) || !preg_match('/^[A-Za-z0-9_]{1,40}$/', $k) || $k === 'lang' || !is_array($v) || !array_is_list($v) || count($v) > 200) continue;
        $list = [];
        foreach ($v as $item) {
            if (is_int($item) || is_float($item)) $item = (string)$item;
            if (is_string($item) && strlen($item) <= 500) $list[] = $item;
        }
        if ($list) $out[$k] = $list;
    }
    return $out;
}

/** A query as the apps keep it: text by name, a list as its items joined by API_PAGE_LIST_JOIN. */
function api_page_query_out(array $query): object {
    return (object)array_map(fn($v) => is_array($v) ? implode(API_PAGE_LIST_JOIN, $v) . API_PAGE_LIST_JOIN : (string)$v, $query);
}

/** What the pages keep between requests for this app session (API_PAGE_SESSION_KEYS). */
function api_page_session_load(int $tokenId): array {
    $kept = json_decode((string)setting('page_session_' . $tokenId), true);
    if (!is_array($kept) || (int)($kept['at'] ?? 0) < time() - API_PAGE_SESSION_SECONDS || !is_array($kept['keys'] ?? null)) return [];
    return array_intersect_key($kept['keys'], array_flip(API_PAGE_SESSION_KEYS));
}

/** Keep them, as the request ends (whichever way the page ended it). */
function api_page_session_save(int $tokenId, array $before): void {
    $now = array_intersect_key(is_array($_SESSION ?? null) ? $_SESSION : [], array_flip(API_PAGE_SESSION_KEYS));
    $now = array_filter($now, fn($v) => $v !== null && $v !== [] && $v !== '');
    if ($now == $before) return;
    try {
        if (!$now) { db()->prepare('DELETE FROM settings WHERE name = ?')->execute(['page_session_' . $tokenId]); return; }
        $json = json_encode(['at' => time(), 'keys' => $now]);
        if ($json === false || strlen($json) > 60000) return;
        set_setting('page_session_' . $tokenId, $json);
        // What app sessions that have since ended left behind.
        db()->exec("DELETE FROM settings WHERE name LIKE 'page\\_session\\_%' AND updated_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
    } catch (Throwable $e) {
        error_log('api_page_session_save: ' . get_class($e));
    }
}

/** What a page that was run printed and said, made ready for the apps (messages, and the page described). */
function api_page_view(string $page, array $r): array {
    $r['messages'] = array_map(fn($f) => ['text' => (string)($f['msg'] ?? ''), 'type' => in_array($f['type'] ?? '', ['error', 'info'], true) ? (string)$f['type'] : 'success'], $r['flashes']);
    $r['view'] = null;
    if ($r['redirect'] === null) {
        $r['view'] = headless_describe($r['html'], $page, api_page_link_targets(), (string)cfg('base_url'), 'api_page_button_needs_proof');
        api_page_mark($r['view']['blocks']);
    }
    unset($r['html']);
    return $r;
}

/**
 * Run a page for the apps. Answers with the page's file itself when the page sends one.
 * $onEnded: given what the page drew when it ended the request itself after drawing something
 * (it said one thing and stopped: "This AI tool is turned off", "Client not found"); it answers
 * the app and does not return.
 */
function api_page_run(string $page, array $query, ?array $post, array $files, array $pageUser, ?callable $onEnded = null): array {
    $saving = $post !== null;
    // A file the page sends (a CSV, a ZIP, a PDF) leaves as the page sends it (inc/headless.php).
    $GLOBALS['HEADLESS_FILE'] = true;
    try {
        $r = headless_run(dirname(__DIR__) . '/' . $page . '.php', $page, $query, $post, $files, $pageUser, static function (bool $fatal = false) use ($page, $saving, $onEnded): never {
            headless_reset_headers($fatal);
            header('Content-Type: application/json; charset=utf-8');
            if ($fatal) {
                headless_fatal_status();
                echo json_encode(['ok' => false, 'error' => $saving ? API_ADMIN_HALF_DONE_MSG : str_replace('section', 'page', API_ADMIN_READ_FAILED_MSG)]);
                exit;
            }
            // The page drew something and ended the request itself: what it drew is the answer.
            $ended = (string)($GLOBALS['HEADLESS_ENDED_HTML'] ?? '');
            if ($onEnded !== null && $ended !== '') {
                $drawn = api_page_view($page, ['redirect' => null, 'html' => $ended,
                    'flashes' => array_values(array_merge($GLOBALS['HEADLESS_FLASHES'] ?? [], (array)($_SESSION['flash'] ?? []))),
                    'errors' => array_map('strval', (array)($_SESSION['field_errors'] ?? []))]);
                if ($drawn['view']['blocks']) { $onEnded($drawn); exit; }
                header('Content-Type: application/json; charset=utf-8');
            }
            // The page ended the request itself without drawing or sending a file: a step the apps cannot show.
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => 'That step is done on the website.', 'website_only' => true,
                'url' => rtrim((string)cfg('base_url'), '/') . '/' . $page . '.php']);
            exit;
        });
    } catch (Throwable $e) {
        // The page threw while a file was leaving: nothing is added to what has left.
        if (!empty($GLOBALS['HEADLESS_FILE_STARTED']) && headers_sent()) {
            error_log('page_' . ($saving ? 'save' : 'read') . ' ' . $page . ': the page threw ' . get_class($e) . ' while sending a file');
            exit;
        }
        $GLOBALS['API_PAGE_THREW'] = ['page' => $page, 'step' => str_replace(', ', ',', api_admin_step_names($page, $post)),
            'answer' => $saving ? API_ADMIN_HALF_DONE_MSG : str_replace('section', 'page', API_ADMIN_READ_FAILED_MSG)];
        throw $e;
    }
    // The page sent a file and it has left: nothing is added to it.
    if (!empty($GLOBALS['HEADLESS_FILE_STARTED'])) exit;
    return api_page_view($page, $r);
}

/** Where a page was going, for the apps (as api_admin_target, for pages and sections both). */
function api_page_target(?string $to): ?array {
    $t = api_admin_target($to);
    if ($t === null) return null;
    $known = in_array($t['page'], api_page_link_targets(), true) && !in_array($t['page'], ['track'], true);
    $t['section'] = $known ? $t['page'] : null;
    if ($known) api_page_mark($t);
    return $t;
}

/* ====================================================================================
   The actions
   ==================================================================================== */

$pageTokenId = (int)$tok['id'];
$GLOBALS['HEADLESS_LIST_JOIN'] = API_PAGE_LIST_JOIN;
$pageRateKey = 'page-api-' . $userId . '-' . $pageTokenId;
if (api_throttle_count($pageRateKey, 600) >= API_PAGES_RATE) fail('Too many page requests from this device in the last ten minutes. Wait a few minutes, then try again.', 429);
api_throttle_record($pageRateKey);
if ($action === 'page_save' && $_SERVER['REQUEST_METHOD'] !== 'POST') fail('Use POST for changes.', 405);
if (in_array($action, ['page_read', 'page_save'], true) && !api_admin_has_dom()) {
    fail('Website pages in the app need PHP\'s DOM extension, which this server does not have. Ask your host to turn it on, or use the website. Nothing was changed.', 501);
}
// The proof of identity is an administrator's: nobody else is ever asked for one.
$pageIsAdmin = can('admin');
$pageProofUser = $pageIsAdmin ? api_admin_proof_user($userId) : null;
$pageProofId = $pageIsAdmin ? api_admin_sent_proof_id($input) : '';
$pageProof = fn(): ?array => $pageIsAdmin ? api_admin_proof_status($pageTokenId, $pageProofUser, $pageProofId) : null;
// Without a fresh proof an administrator is, on a page that does not need the Administration
// permission, a member of staff like any other: the page is run without that permission.
$pageStrip = static function (array &$pageUser): void {
    $pageUser['perms'] = array_values(array_diff($pageUser['perms'], ['admin']));
    $GLOBALS['CURRENT_PERMS'] = array_values(array_diff((array)$GLOBALS['CURRENT_PERMS'], ['admin']));
};

// What a page keeps in the browser's session between requests is kept for this app session, and
// saved as the request ends, whichever way the page ends it (this is registered before the
// page's own ending is, so it runs first).
$pageKeeps = static function () use ($pageTokenId): void {
    $kept = api_page_session_load($pageTokenId);
    $GLOBALS['HEADLESS_SESSION'] = $kept;
    register_shutdown_function(static function () use ($pageTokenId, $kept): void { api_page_session_save($pageTokenId, $kept); });
};

switch ($action) {
    case 'pages': {
        $pages = [];
        foreach (API_PAGES as $id => [$title, $summary, $group, $perm, $listed]) {
            if ($listed && api_page_allowed($id)) $pages[] = ['id' => $id, 'title' => $title, 'summary' => $summary, 'group' => $group, 'admin' => $perm === 'admin'];
        }
        out(['ok' => true, 'pages' => $pages] + ($pageIsAdmin ? ['proof' => $pageProof()] : []));
    }

    case 'page_read': {
        $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : (is_string($input['page'] ?? null) ? $input['page'] : '');
        if (!isset(API_PAGES[$page])) fail(API_PAGE_NOT_HERE_MSG, 404);
        if (!api_page_allowed($page)) fail('Your account does not have access to that area (' . (PERMISSION_KEYS[API_PAGES[$page][3]] ?? API_PAGES[$page][3]) . '). Ask an administrator if you need it.', 403);
        $query = api_page_query($input['query'] ?? null);
        // A plain GET carries the page's query as q_<name>=value.
        foreach ($_GET as $gk => $gv) if (is_string($gk) && str_starts_with($gk, 'q_') && is_string($gv)) $query += api_admin_query([substr($gk, 2) => $gv]);
        $part = is_string($_GET['part'] ?? null) ? $_GET['part'] : (is_string($input['part'] ?? null) ? $input['part'] : '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,60}$/', $part)) $part = '';
        $pageUser = api_admin_page_user($userId, $resolved);
        // With an administrator's powers: on a page that needs the Administration permission
        // (reading it needs no proof, as the administration sections), or with a fresh proof.
        $asAdmin = $pageIsAdmin && (api_page_is_admin($page) || $pageProof()['proved']);
        if ($pageIsAdmin && !$asAdmin) $pageStrip($pageUser);
        $GLOBALS['API_PAGE_AS_ADMIN'] = $asAdmin && !api_page_is_admin($page);
        // A file that holds more for an administrator: the proof first, so it is never the shorter one unsaid.
        if ($pageIsAdmin && !$asAdmin && in_array($page, API_PAGE_ADMIN_FILE, true)) {
            out(['ok' => true, 'section' => $page, 'query' => api_page_query_out($query), 'title' => API_PAGES[$page][0], 'messages' => [],
                'blocks' => [['type' => 'text', 'text' => 'As an administrator, your copy of a client\'s file also holds the texting log and incident reports written by other people. Confirm it is you, and the file is downloaded.']],
                'as_admin' => false, 'admin_parts' => true, 'proof' => $pageProof()]);
        }
        $pageKeeps();
        $answer = static function (array $r) use ($page, $query, $part, $pageIsAdmin, $asAdmin, $pageProof): never {
        if ($r['redirect'] !== null) {
            // The page sent the person elsewhere instead of drawing itself: say why, as it does.
            $why = api_admin_join($r['messages'], ['error', 'info', 'success']) ?: 'That page is not available.';
            $to = api_page_target($r['redirect']);
            out(['ok' => false, 'error' => $why, 'next' => $to !== null && $to['section'] !== null ? $to : null], ($to['page'] ?? '') === 'index' ? 403 : 404);
        }
        $blocks = $r['view']['blocks'];
        if ($part !== '') {
            $only = api_page_part($blocks, $part);
            // A part the page does not have (not shown to this person): the whole page is given.
            if ($only) $blocks = $only;
        }
        if (isset(API_PAGE_WEBSITE_PART[$page])) {
            array_unshift($blocks, ['type' => 'text', 'text' => API_PAGE_WEBSITE_PART[$page][0]],
                ['type' => 'link', 'label' => API_PAGE_WEBSITE_PART[$page][1], 'url' => rtrim((string)cfg('base_url'), '/') . '/' . $page . '.php', 'external' => true]);
        }
        out(['ok' => true, 'section' => $page, 'query' => api_page_query_out($query), 'title' => $r['view']['title'] !== '' ? $r['view']['title'] : API_PAGES[$page][0],
            'messages' => $r['messages'], 'blocks' => $blocks]
            // For an administrator: whether the page was drawn with their powers (its forms are
            // then sent back with as_admin), and whether it has more to show once they prove who they are.
            + ($pageIsAdmin ? ['as_admin' => $asAdmin, 'admin_parts' => !$asAdmin && api_page_has_admin_parts($page), 'proof' => $pageProof()] : []));
        };
        $answer(api_page_run($page, $query, null, [], $pageUser, $answer));
    }

    case 'page_save': {
        $page = is_string($input['page'] ?? null) ? $input['page'] : '';
        if (!isset(API_PAGES[$page])) fail(API_PAGE_NOT_HERE_MSG, 404);
        if (!api_page_allowed($page)) fail('Your account does not have access to that area (' . (PERMISSION_KEYS[API_PAGES[$page][3]] ?? API_PAGES[$page][3]) . '). Ask an administrator if you need it.', 403);
        $query = api_page_query($input['query'] ?? null);
        $post = api_admin_post($input['post'] ?? null);
        if (!$post) fail('Nothing was sent to save.', 422);
        // The form was drawn with an administrator's powers (the app says so), or its page needs
        // the Administration permission: the proof must still be fresh, or nothing is run.
        $wantsAdmin = $pageIsAdmin && (api_page_is_admin($page) || api_bool($input['as_admin'] ?? false));
        if ($wantsAdmin) api_admin_require_proof($pageTokenId, $pageProofUser, $pageProofId, $page . ': ' . api_admin_step_names($page, $post));
        $pageUser = api_admin_page_user($userId, $resolved);
        // With an administrator's powers only when the form was drawn with them (and the proof was
        // just checked): a form drawn without them is run without them, proof or no proof.
        $asAdmin = $wantsAdmin;
        if ($pageIsAdmin && !$asAdmin) $pageStrip($pageUser);
        $GLOBALS['API_PAGE_AS_ADMIN'] = $asAdmin && !api_page_is_admin($page);
        $files = api_admin_files($input['files'] ?? null);
        // A file this code received and wrote itself: a page moves it into place as it is (client.php).
        foreach ($files as &$pageFile) $pageFile['own_temp'] = true;
        unset($pageFile);
        if ($wantsAdmin) ignore_user_abort(true);
        $pageKeeps();
        $answer = static function (array $r) use ($page, $query, $post, $pageIsAdmin, $asAdmin, $wantsAdmin, $pageProof, $pageTokenId): never {
        // Answered as a save of an administration section is, with the page family's own targets.
        $errors = $r['errors'];
        $errorText = api_admin_join($r['messages'], ['error']);
        $message = api_admin_join($r['messages'], ['success', 'info']);
        // One proof, one step, for the steps that cannot be undone or that let someone in
        // (API_PAGE_SINGLE_USE), used up only by a step the page says it did.
        if ($wantsAdmin && api_page_post_single_use($page, $post) && !$errors && $errorText === '' && $message !== '') api_admin_proof_save($pageTokenId, []);
        $to = api_page_target($r['redirect']);
        $refusedAccess = $to !== null && in_array($to['page'], ['index', 'login'], true) && $errorText !== '';
        $next = $to !== null && $to['section'] !== null ? $to : ($r['redirect'] === null ? null : ['section' => $page, 'page' => $page, 'query' => api_page_query_out($query), 'anchor' => null]);
        $body = ['messages' => $r['messages'], 'next' => $next] + ($r['view'] !== null ? ['title' => $r['view']['title'], 'blocks' => $r['view']['blocks']] : [])
            + ($pageIsAdmin ? ['as_admin' => $asAdmin, 'admin_parts' => !$asAdmin && api_page_has_admin_parts($page), 'proof' => $pageProof()] : []);
        if ($errors || $errorText !== '') {
            $summary = $errorText !== '' ? $errorText : (count($errors) === 1 ? (string)reset($errors) : 'Nothing was saved. ' . count($errors) . ' things need fixing: ' . implode(' ', $errors));
            out(['ok' => false, 'error' => $summary, 'errors' => (object)$errors] + $body, $refusedAccess ? 403 : 422);
        }
        // What the page did is what a browser would show: its own message, or the page it drew
        // (a report's figures, an AI draft to edit), or the page it went to. Nothing is claimed
        // beyond that: a step that ended without a message is never called saved.
        $shown = 'The page is shown again.'
            // (An administrator's step sent without their powers is one the page passes over without a word.)
            . ($pageIsAdmin && !$asAdmin && api_page_has_admin_parts($page) ? ' If that was an administrator step, nothing was changed: confirm it is you first.' : '');
        out(['ok' => true, 'message' => $message !== '' ? $message : ($r['redirect'] === null ? $shown : '')] + $body);
        };
        $answer(api_page_run($page, $query, $post, $files, $pageUser, $answer));
    }
}
fail('Unknown action.', 404);
