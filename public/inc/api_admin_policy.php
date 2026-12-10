<?php
declare(strict_types=1);
/*
 * Administration in the apps (4.45.0): which steps need a fresh proof of identity.
 *
 * The rule is "every save needs proof", with a short list of exceptions below. A page that gains
 * a new POST step is therefore proof-gated until someone adds it here on purpose
 * (tests/v445_admin_cases.php reads every step name out of the pages and fails on one that was
 * never decided).
 */
if (!function_exists('db')) { http_response_code(404); exit; }

/**
 * The steps that need no proof beyond the Administration permission, by page:
 * 'steps' are the posted names that start the step; 'fields' are the other names of that form
 * the page tests with isset() or empty() (tick boxes). Nothing else the page tests may be sent
 * with them. A step is here only if ALL of this is true of it: it grants no access; it sends
 * nothing to an address the sender chose; it changes no secret, endpoint or recipient; and it
 * changes nothing that reaches clients, referrers or the public: no wording, no terms or
 * prices, no field a form asks for or requires, no consent or release choice, and no length of
 * time a link, a consent or a time shown to a client depends on.
 *   admin: check for updates; someone's weekly hours (capacity planning, staff only); the
 *     fiscal year's first month (reports).
 *   settings, system_health: a test email, which goes only to the administrator's own address
 *     (and is limited in number, inc/api_admin.php); system_health also the backup check (it reads).
 *   update: download and check the newest signed package (nothing is installed).
 *   offices: closing or reopening an office (its staff and clients keep it on their records).
 * Deliberately NOT here, though they were when 4.45.0 was first written (the security review,
 * SA-4): Lists and time limits (the choices on the release a client signs, the reasons emailed
 * to a referrer, how long signing links and consents last), Custom fields (a field the public
 * referral form then asks for, or requires), Pricing rules (what a client is charged), Funding
 * agencies (rates, bill-to details, and the email domains incoming authorizations are matched
 * by) and saving an office (its time zone is the one the times told to its clients are worked
 * out in). They need proof like every other save; one proof covers ten minutes of them (they
 * are not single-use, below).
 */
const API_ADMIN_NO_PROOF = [
    'admin' => ['steps' => ['check_updates', 'set_hours', 'save_fiscal_year'], 'fields' => []],
    'settings' => ['steps' => ['test_email'], 'fields' => []],
    'system_health' => ['steps' => ['check_backup', 'test_email'], 'fields' => []],
    'update' => ['steps' => ['download'], 'fields' => []],
    'offices' => ['steps' => ['set_active'], 'fields' => []],
];

/**
 * The steps that answer in the page they draw, not with a message: Database upgrade lists what
 * it did, and Microsoft sign-in's test lists what it found. Every other step ends with a
 * message of the page's own (and a save that ends with none did nothing: inc/api_admin.php
 * answers that as a refusal, never as done).
 */
const API_ADMIN_DRAWS_RESULT = [
    'upgrade' => ['run_upgrade'],
    'federation' => ['test'],
];

/**
 * The steps whose proof is used up by one successful use (the next sensitive step asks again):
 * what the system runs, who can sign in and with what, where mail and backups go, and where
 * client text is sent. The other proof-gated steps (wording, templates, sign-outs, billing
 * details and so on) may share one ten-minute proof: it can only be used by the app that holds
 * the proof id, which is never stored.
 */
const API_ADMIN_SINGLE_USE = [
    'update' => ['install', 'restore_previous'],
    'upgrade' => ['run_upgrade'],
    'system_health' => ['forget_keys'],
    'admin' => ['add_user', 'set_group', 'add_group', 'save_m365'],
    'users' => ['save_user', 'send_invite', 'send_reset', 'reset_2fa', 'delete_user'],
    'federation' => ['save', 'use_graph'],
    'ai' => ['save_ai'],
];
/** The Settings groups that are single-use: sign-in, mail, security, updates, and the addresses (backups go to one). */
const API_ADMIN_SINGLE_USE_SETTINGS = ['signin', 'graph', 'security', 'updates', 'addresses'];

/** The posted names a page tests for (isset, empty, array_key_exists): its steps and its tick boxes. */
function api_admin_page_tests(string $page): array {
    static $seen = [];
    if (isset($seen[$page])) return $seen[$page];
    $src = preg_match('/^[a-z_]+$/', $page) ? (string)@file_get_contents(dirname(__DIR__) . '/' . $page . '.php') : '';
    preg_match_all('/\b(?:isset|empty)\s*\(\s*\$_POST\s*\[\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\]/', $src, $m1);
    preg_match_all('/array_key_exists\s*\(\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*,\s*\$_POST\b/', $src, $m2);
    return $seen[$page] = array_values(array_unique(array_merge($m1[1], $m2[1])));
}

/**
 * Whether a posted form needs a fresh proof of identity: always, unless it carries one of the
 * page's listed harmless steps and no other name the page tests for.
 */
function api_admin_post_needs_proof(string $page, array $post): bool {
    $allow = API_ADMIN_NO_PROOF[$page] ?? null;
    if ($allow === null) return true;
    $names = array_map('strval', array_keys($post));
    if (!array_intersect($names, $allow['steps'])) return true;
    $allowed = array_merge($allow['steps'], $allow['fields']);
    foreach (array_intersect($names, api_admin_page_tests($page)) as $tested) {
        if (!in_array($tested, $allowed, true)) return true;
    }
    return false;
}

/** Whether a posted form's proof is used up by its success. */
function api_admin_post_single_use(string $page, array $post): bool {
    if ($page === 'settings') return isset($post['save_group']) && in_array((string)(is_scalar($post['save_group']) ? $post['save_group'] : ''), API_ADMIN_SINGLE_USE_SETTINGS, true);
    foreach (API_ADMIN_SINGLE_USE[$page] ?? [] as $step) if (isset($post[$step])) return true;
    return false;
}

/** Whether a posted form's step answers in the page it draws (see API_ADMIN_DRAWS_RESULT). */
function api_admin_post_draws_result(string $page, array $post): bool {
    foreach (API_ADMIN_DRAWS_RESULT[$page] ?? [] as $step) if (isset($post[$step])) return true;
    return false;
}
