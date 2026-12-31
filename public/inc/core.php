<?php
declare(strict_types=1);
// As bootstrap.php: api.php and calfeed.php load this file directly, and a PHP
// warning printed into their response would show server paths. Logged instead.
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/referral_request.php';
require_once __DIR__ . '/program_access.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/tasks.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/voice.php';
// Core app functions shared by web pages (via bootstrap.php) and CLI cron scripts.

$configPaths = [
    dirname(__DIR__, 3) . '/casemanagement_private/config.php', // the cPanel layout: a private directory beside public_html
    dirname(__DIR__, 2) . '/private/config.php',            // local dev
];
// inc/config_path.php (written by the installer, never shipped in a bundle) names the private directory that holds config.php; it wins over the built-in list.
if (is_file(__DIR__ . '/config_path.php')) array_unshift($configPaths, rtrim((string)(require __DIR__ . '/config_path.php'), '/\\') . '/config.php');
$CONFIG = null;
foreach ($configPaths as $p) {
    if (is_file($p)) { $CONFIG = require $p; $GLOBALS['CMS_PRIVATE_DIR'] = dirname($p); break; }
}
if (!$CONFIG) { http_response_code(500); exit('Configuration missing.'); }

const APP_VERSION = '4.49.0';

date_default_timezone_set(($CONFIG['app']['timezone'] ?? null) ?: 'America/Chicago'); // db() sets each SQL session to this offset

function db(): PDO {
    static $pdo = null;
    global $CONFIG;
    if ($pdo === null) {
        try {
            $pdo = new PDO($CONFIG['db']['dsn'], $CONFIG['db']['user'], $CONFIG['db']['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            // The PDOException's stack trace carries the constructor arguments
            // (DSN, user, password), and calfeed.php and the cron scripts have no
            // handler of their own: rethrow without it (no previous exception).
            throw new RuntimeException('Database connection failed (' . $e->getCode() . ')');
        }
        // SQL NOW()/CURDATE() must agree with PHP's date(). Prefer the named app
        // zone, which converts each TIMESTAMP value with its own DST offset; when
        // the server has no time-zone tables loaded, fall back to PHP's current offset.
        try {
            $pdo->exec('SET time_zone = ' . $pdo->quote(date_default_timezone_get()));
        } catch (PDOException $e) {
            $pdo->exec('SET time_zone = ' . $pdo->quote(date('P')));
        }
        // Pin strict mode for this session whatever the server default is: a value
        // too long or out of range for its column is then refused (and reported as
        // the caller's to fix) instead of being stored cut short with a warning.
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    }
    return $pdo;
}

function cfg(string $key) { global $CONFIG; return $CONFIG['app'][$key] ?? null; }

/** Branding: Settings (or config.php's brand block) over neutral defaults (4.3.0). */
function brand(string $key): string {
    static $defaults = [
        'name' => 'Case Management System',               // app name (titles, emails)
        'short' => 'Case Management',                      // header brand
        'org' => 'Assistive Technology Services',          // legal/report letterhead
        'tagline' => 'Assistive Technology Training & Consulting',
        'color' => '#1e40af',                              // --brand (8.7:1 on white)
        'color_dark' => '#1e3a8a',                         // --brand-dark (header, PDFs)
        'accent' => '#134e4a',                             // --accent / dark teal (9.5:1 on white)
    ];
    global $CONFIG;
    return (string)($CONFIG['brand'][$key] ?? $defaults[$key] ?? '');
}

/** HTML-escape (invalid UTF-8 shows as U+FFFD rather than blanking the whole value) */
function h(?string $s): string { return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/* ---------- Groups & permissions ---------- */

// Permission keys and what they gate.
const PERMISSION_KEYS = [
    'clients' => 'Clients & case records (notes, tracks, assessments, documents)',
    'reports' => 'Send progress & evaluation reports',
    'referrals' => 'Referral queue',
    'schedule' => 'Scheduling & capacity',
    'programs' => 'Pre-ETS & group programs',
    'equipment' => 'Equipment & loaners',
    'procurement' => 'Device funding & procurement',
    'billing' => 'Invoices, exports & agency reports',
    'analytics' => 'Analytics dashboards',
    'templates' => 'Goal/assessment templates & service bundles',
    'admin' => 'User management, audit log, counselor portal',
];

$GLOBALS['CURRENT_PERMS'] = null;   // set by resolve_perms() at sign-in check
$GLOBALS['CURRENT_SCOPED'] = false;
$GLOBALS['ACCESS_HOLD'] = [];      // what this person must finish before client records (4.16.0)

/**
 * Resolve a user's permission set. Group membership wins; users without a
 * group keep legacy behavior (admin role = everything; instructor role =
 * everything except admin, unscoped) so existing accounts are unaffected
 * until a group is assigned.
 */
function resolve_perms(array $userRow): array {
    if (!empty($userRow['group_id'])) {
        $g = db()->prepare('SELECT * FROM `groups` WHERE id = ?');
        $g->execute([(int)$userRow['group_id']]);
        if ($group = $g->fetch()) {
            return [
                'perms' => array_values(array_filter(array_map('trim', explode(';', $group['perms'])))),
                'scoped' => (bool)$group['own_caseload_only'],
                'group' => $group['name'],
            ];
        }
    }
    $all = array_keys(PERMISSION_KEYS);
    if (($userRow['role'] ?? '') === 'admin') {
        return ['perms' => $all, 'scoped' => false, 'group' => null];
    }
    return ['perms' => array_values(array_diff($all, ['admin'])), 'scoped' => false, 'group' => null];
}

function can(string $perm): bool {
    return is_array($GLOBALS['CURRENT_PERMS']) && in_array($perm, $GLOBALS['CURRENT_PERMS'], true);
}

/** Whether the current user is limited to their own assigned caseload. */
function caseload_scoped(): bool {
    return (bool)$GLOBALS['CURRENT_SCOPED'];
}

/* ---------- App settings stored in the database ---------- */

/** Read one setting; null when unset (or the settings table doesn't exist yet). */
function setting(string $name): ?string {
    try {
        $s = db()->prepare('SELECT value FROM settings WHERE name = ?');
        $s->execute([$name]);
        $v = $s->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Throwable $e) {
        return null;
    }
}

function set_setting(string $name, string $value): void {
    db()->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
        ->execute([$name, $value]);
}

/**
 * Entra ID (Azure AD) federation config, or null when SSO is not enabled.
 * Settings saved on the Federation admin page (database) take precedence;
 * an 'entra' block in config.php remains as a fallback for existing installs.
 */
function entra_cfg(): ?array {
    global $CONFIG;
    static $resolved = false, $cached = null;
    if ($resolved) return $cached;
    $resolved = true;

    $e = is_array($CONFIG['entra'] ?? null) ? $CONFIG['entra'] : [];
    try {
        $rows = db()->query("SELECT name, value FROM settings WHERE name LIKE 'entra\\_%'")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $x) {
        $rows = [];
    }
    foreach (['enabled', 'tenant_id', 'client_id', 'client_secret', 'auto_provision_group'] as $k) {
        if (isset($rows['entra_' . $k]) && ($k === 'auto_provision_group' || $rows['entra_' . $k] !== '')) {
            $e[$k] = $rows['entra_' . $k];
        }
    }
    if (isset($rows['entra_enabled'])) $e['enabled'] = $rows['entra_enabled'] === '1';

    if (empty($e['enabled']) || empty($e['tenant_id']) || empty($e['client_id']) || empty($e['client_secret'])) {
        return $cached = null;
    }
    return $cached = $e;
}

/** Effective Entra values for the admin form, ignoring the enabled flag. */
function entra_form_values(): array {
    global $CONFIG;
    $e = is_array($CONFIG['entra'] ?? null) ? $CONFIG['entra'] : [];
    try {
        $rows = db()->query("SELECT name, value FROM settings WHERE name LIKE 'entra\\_%'")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $x) {
        $rows = [];
    }
    $out = [
        'enabled' => !empty($e['enabled']),
        'tenant_id' => (string)($e['tenant_id'] ?? ''),
        'client_id' => (string)($e['client_id'] ?? ''),
        'client_secret' => (string)($e['client_secret'] ?? ''),
        'auto_provision_group' => (string)($e['auto_provision_group'] ?? ''),
    ];
    foreach (['tenant_id', 'client_id', 'client_secret'] as $k) {
        if (($rows['entra_' . $k] ?? '') !== '') $out[$k] = $rows['entra_' . $k];
    }
    if (isset($rows['entra_enabled'])) $out['enabled'] = $rows['entra_enabled'] === '1';
    if (isset($rows['entra_auto_provision_group'])) $out['auto_provision_group'] = $rows['entra_auto_provision_group'];
    return $out;
}

/* ---------- Tasks & compliance timers ---------- */

/** The date N business days (Mon–Fri) from today. */
function business_days_from(int $days): string {
    $ts = time();
    $added = 0;
    while ($added < $days) {
        $ts += 86400;
        if ((int)date('N', $ts) < 6) $added++;
    }
    return date('Y-m-d', $ts);
}

/** Mark a system task done by its auto key (e.g. when the event it tracked happens). */
function complete_task_by_key(string $autoKey, ?int $userId): void {
    try {
        db()->prepare("UPDATE tasks SET status = 'Done', done_at = NOW(), done_by = ? WHERE auto_key = ? AND status = 'Open'")
            ->execute([$userId, $autoKey]);
    } catch (Throwable $e) {
        error_log('complete_task failed: ' . get_class($e) . ' ' . $e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    }
}

/**
 * Store a client signature image (base64 PNG from the app) in the private
 * upload dir. Returns the stored filename, or null when absent/invalid.
 */
function save_signature_png(?string $b64): ?string {
    if ($b64 === null || $b64 === '') return null;
    if (strlen($b64) > 700000) return null;   // cap BEFORE decoding (≈500KB binary)
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) < 100 || strlen($bin) > 500 * 1024) return null;
    if (!str_starts_with($bin, "\x89PNG\r\n\x1a\n")) return null;
    $dir = cfg('upload_dir');
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $name = 'sig_' . bin2hex(random_bytes(16)) . '.png';
    return file_put_contents($dir . '/' . $name, $bin) !== false ? $name : null;
}

/* ---------- In-app notifications ---------- */

function notify_user(int $userId, string $message, ?string $link = null, bool $urgent = false): void {
    try {
        db()->prepare('INSERT INTO notifications (user_id, message, link) VALUES (?,?,?)')
            ->execute([$userId, mb_substr($message, 0, 255), $link]);
    } catch (Throwable $e) {
        error_log('notify_user failed: ' . get_class($e) . ' ' . $e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
        return;
    }
    // An urgent alert (a client's request, message or call for help) is also emailed to someone
    // who chose "at once" (4.0.0): never the alert's words, which can name a client, only a
    // sign-in link, and at most one such email every 15 minutes.
    if (!$urgent) return;
    // By text too, to a staff member who chose it (4.17.0): never the alert's words, at most every 15 minutes.
    try {
        $tkey = 'alert_texted_' . $userId;
        if (function_exists('sms_to_staff') && (($last = setting($tkey)) === null || strtotime($last) <= time() - 900)) {
            if (sms_to_staff($userId, 'New urgent alert in ' . (brand('short') ?: cfg('name')) . '. Sign in to read it: ' . cfg('base_url') . '/notifications.php', 'alert')) set_setting($tkey, date('c'));
        }
    } catch (Throwable $e) {
        error_log('notify_user alert text: ' . get_class($e));
    }
    try {
        $u = db()->prepare("SELECT email, alert_email FROM users WHERE id = ? AND is_active = 1");
        $u->execute([$userId]);
        $row = $u->fetch();
        if (!$row || $row['alert_email'] !== 'now') return;
        $key = 'alert_mailed_' . $userId;
        if (($last = setting($key)) !== null && strtotime($last) > time() - 900) return;
        set_setting($key, date('c'));
        send_app_mail((string)$row['email'], 'New alert in ' . cfg('name'), "You have a new alert in " . cfg('name') . ".\n\nSign in to read it: " . cfg('base_url') . "/notifications.php\n\n(To change how alerts reach you, open My Account.)\n");
    } catch (Throwable $e) {
        error_log('notify_user alert email: ' . get_class($e));
    }
}

/**
 * Ids of active users whose EFFECTIVE permissions include 'admin', by the same
 * rule as resolve_perms(): the permission group wins when the user has one
 * (exact 'admin' token in its perms), otherwise the legacy role decides. A
 * group limited to its own caseload never counts, even with 'admin' listed or
 * a leftover role of admin, so org-wide notices never reach scoped staff.
 */
function effective_admin_user_ids(): array {
    $ids = db()->query("SELECT u.id FROM users u LEFT JOIN `groups` g ON g.id = u.group_id
        WHERE u.is_active = 1 AND IF(g.id IS NULL, u.role = 'admin',
            g.own_caseload_only = 0 AND CONCAT(';', REPLACE(g.perms, ' ', ''), ';') LIKE '%;admin;%')
        ORDER BY u.id")->fetchAll(PDO::FETCH_COLUMN);
    return array_map('intval', $ids);
}

/** One in-app notification per active admin. */
function notify_admin_users(string $message, ?string $link = null, bool $urgent = false): void {
    foreach (effective_admin_user_ids() as $adminId) {
        notify_user($adminId, $message, $link, $urgent);
    }
}

/* ---------- Editable email templates ---------- */

// Default subject/body per template key; {placeholders} are swapped at send
// time. Admins can override any of these on the Email templates page.
const EMAIL_TEMPLATES = [
    'referral_closed' => ['Referral outcome to the referrer', 'Your referral {ref} to {org_short}',
        "Hello,\n\nThank you for your referral {ref}, received on {date}.\n\nWe were not able to accept it: {reason}.\n\nNo client details are included in this email. If you have questions, reply to this email or contact {org}.\n",
        '{ref} {date} {reason} {org_short} {org}'],
    // 4.30.0: a referral sent on the Spanish form is answered in Spanish (case_outcomes.php).
    'referral_closed_es' => ['Referral outcome to the referrer (Spanish)', 'Su referido {ref} a {org_short}',
        "Hola:\n\nGracias por su referido {ref}, recibido el {date}.\n\nNo pudimos aceptarlo: {reason}.\n\nEste correo no incluye datos del cliente. Si tiene preguntas, responda a este correo o comuníquese con {org}.\n",
        '{ref} {date} {reason} {org_short} {org}'],
    'otp' => ['Sign-in codes', 'Your sign-in code: {code}',
        "Hello {name},\n\nYour one-time sign-in code for {app} is:\n\n{code}\n\nThis code expires in {minutes} minutes. If you did not try to sign in, you can ignore this email.\n",
        '{name} {code} {app} {minutes}'],
    'portal_link' => ['Client portal invitation', 'Your {org_short} training portal',
        "Hello {name},\n\nHere is your personal link to view your upcoming training sessions, goals, and resources:\n\n{link}\n\nKeep this link private — anyone with it can view your training page. It keeps working as long as you open it at least once every six months. If you lose it, your instructor can send a new one (which replaces this link).\n",
        '{name} {link} {org_short} {org}'],
    'consent_request' => ['Guardian consent request', 'A consent form to sign — {org_short}',
        "Hello {name},\n\n{client} has been referred to {org} for services. Please review and sign the consent form at this private link:\n\n{link}\n\nThis link works through {expires}. Thank you!\n",
        '{name} {client} {link} {expires} {org_short} {org}'],
    'release_request' => ['Release of information request', 'A release form to sign — {org_short}',
        "Hello {name},\n\n{org} would like your permission to share some of your training information. Please read the release form at this private link. It names who receives the information, what is shared and why, and you can sign it there:\n\n{link}\n\nThis link works through {expires}. You do not have to sign it, and you can withdraw it later. If you have questions, reply to this email.\n",
        '{name} {link} {expires} {org_short} {org}'],
    'sign_request' => ['Document to sign (consent to services, loan agreement, other)', 'A document to sign — {org_short}',
        "Hello {name},\n\n{org} has sent you a document to read and sign: {document}.\n\nPlease read it at this private link. You sign it there by typing your name:\n\n{link}\n\nThis link works through {expires}. If you have questions, reply to this email.\n",
        '{name} {document} {link} {expires} {org_short} {org}'],
    'message_notice' => ['New message notice (client or counselor)', 'You have a new message from {org_short}',
        "Hello {name},\n\nYou have a new message from {org}. To read it, open your portal:\n\n{link}\n\nFor your privacy, the message itself is not in this email.\n",
        '{name} {link} {org_short} {org}'],
    'session_booked_client' => ['Session booked (client)', 'Your training session with {org_short}',
        "Hello {name},\n\nYour assistive technology training is booked:\n\n{sessions}\n\nA calendar invitation is attached, so you can add it to your calendar. If you need a different time, reply to this email or contact {contact}.\n",
        '{name} {sessions} {contact} {org_short} {org}'],
    'session_booked_client_es' => ['Session booked (client, Spanish)', 'Su sesión de capacitación con {org_short}',
        "Hola, {name}:\n\nSu capacitación en tecnología de asistencia está programada:\n\n{sessions}\n\nAdjuntamos una invitación de calendario para que la agregue a su calendario. Si necesita otra hora, responda a este correo o comuníquese con {contact}.\n",
        '{name} {sessions} {contact} {org_short} {org}'],
    'times_offered' => ['Times offered for a session (client)', 'Choose a time for your training session — {org_short}',
        "Hello {name},\n\nYour instructor has offered some times for your training session. Open your portal to choose the one that suits you:\n\n{link}\n\nIf none of them work, send a new request from the portal.\n",
        '{name} {link} {org_short} {org}'],
    'times_offered_es' => ['Times offered for a session (client, Spanish)', 'Elija una hora para su sesión de capacitación — {org_short}',
        "Hola, {name}:\n\nSu instructor le ofrece algunas horas para su sesión de capacitación. Abra su portal para elegir la que le convenga:\n\n{link}\n\nSi ninguna le sirve, envíe una nueva solicitud desde el portal.\n",
        '{name} {link} {org_short} {org}'],
    'session_moved_client' => ['Session moved (client)', 'Your training session with {org_short} has a new time',
        "Hello {name},\n\nYour training session was moved. The new time is:\n\n{sessions}\n\nThe attached calendar update replaces the old time in your calendar. If the new time does not work, reply to this email or contact {contact}.\n",
        '{name} {sessions} {contact} {org_short} {org}'],
    'session_moved_client_es' => ['Session moved (client, Spanish)', 'Su sesión de capacitación con {org_short} tiene una nueva hora',
        "Hola, {name}:\n\nSu sesión de capacitación cambió de hora. La nueva hora es:\n\n{sessions}\n\nLa actualización de calendario adjunta reemplaza la hora anterior en su calendario. Si la nueva hora no le sirve, responda a este correo o comuníquese con {contact}.\n",
        '{name} {sessions} {contact} {org_short} {org}'],
    'session_cancelled_client' => ['Session cancelled (client)', 'Your training session with {org_short} was cancelled',
        "Hello {name},\n\nThis training session was cancelled:\n\n{sessions}\n\nThe attachment removes it from your calendar. To book another time, reply to this email or contact {contact}.\n",
        '{name} {sessions} {contact} {org_short} {org}'],
    'session_cancelled_client_es' => ['Session cancelled (client, Spanish)', 'Se canceló su sesión de capacitación con {org_short}',
        "Hola, {name}:\n\nSe canceló esta sesión de capacitación:\n\n{sessions}\n\nEl archivo adjunto la quita de su calendario. Para programar otra hora, responda a este correo o comuníquese con {contact}.\n",
        '{name} {sessions} {contact} {org_short} {org}'],
    'loan_due_client' => ['Loaned item due soon (client)', 'Reminder: please return the {item} by {date}',
        "Hello {name},\n\nThe {item} we loaned you is due back on {date}. Please return it to your instructor, or contact us if you need it longer: {contact}\n\nYour loans are listed in your portal: {portal_link}\n",
        '{name} {item} {date} {portal_link} {contact} {org_short} {org}'],
    'loan_due_client_es' => ['Loaned item due soon (client, Spanish)', 'Recordatorio: devuelva el equipo prestado ({item}) antes del {date}',
        "Hola, {name}:\n\nEl equipo que le prestamos ({item}) se debe devolver el {date}. Devuélvalo a su instructor, o comuníquese con nosotros si lo necesita por más tiempo: {contact}\n\nSus préstamos aparecen en su portal: {portal_link}\n",
        '{name} {item} {date} {portal_link} {contact} {org_short} {org}'],
    'loan_overdue_client' => ['Loaned item overdue (client)', 'The {item} was due back on {date}',
        "Hello {name},\n\nThe {item} we loaned you was due back on {date}. Please return it to your instructor, or contact us to keep it longer: {contact}\n\nYour loans are listed in your portal: {portal_link}\n",
        '{name} {item} {date} {portal_link} {contact} {org_short} {org}'],
    'loan_overdue_client_es' => ['Loaned item overdue (client, Spanish)', 'El equipo prestado ({item}) se debía devolver el {date}',
        "Hola, {name}:\n\nEl equipo que le prestamos ({item}) se debía devolver el {date}. Devuélvalo a su instructor, o comuníquese con nosotros para quedárselo por más tiempo: {contact}\n\nSus préstamos aparecen en su portal: {portal_link}\n",
        '{name} {item} {date} {portal_link} {contact} {org_short} {org}'],
    'counselor_auth_low' => ['Authorization nearly used (counselor)', 'Authorization {auth} is nearly used — {org_short}',
        "Hello {name},\n\nAuthorization {auth} is nearly used: {used}. If more training is needed, please consider an amendment. To see the client and their progress, open your counselor portal:\n\n{link}\n\nFor privacy, the client is not named in this email.\n",
        '{name} {auth} {used} {link} {org_short} {org}'],
    'counselor_noshow' => ['Missed session notice (counselor)', 'A client missed a session — {org_short}',
        "Hello {name},\n\nOne of the clients you referred to {org} missed a scheduled training session on {date}. To see who, and their attendance, open your counselor portal:\n\n{link}\n\nFor privacy, the client is not named in this email.\n",
        '{name} {date} {link} {org_short} {org}'],
    'request_closed' => ['Portal request answered (client)', 'Your request to {org_short} was answered',
        "Hello {name},\n\nWe answered a request you sent from your portal. To see the answer, open your portal:\n\n{link}\n",
        '{name} {link} {org_short} {org}'],
    // 4.45.0: a practice quiz was assigned. The link only: the quiz stays in the portal.
    'quiz_assigned' => ['Practice quiz assigned (client)', 'You have a new practice quiz from {org_short}',
        "Hello {name},\n\nYour instructor at {org} gave you a practice quiz. To take it, open your portal:\n\n{link}\n\nYou can take it as many times as you like. For your privacy, the quiz itself is not in this email.\n",
        '{name} {link} {org_short} {org}'],
    'portal_expiring' => ['Portal link about to expire', 'Your {org_short} portal link expires on {date}',
        "Hello {name},\n\nYour portal link has not been used for a while and stops working on {date}. To keep it working, open it before then:\n\n{link}\n\nIf you no longer need it, you can ignore this email.\n",
        '{name} {link} {date} {org_short} {org}'],
    'survey_invite' => ['Outcome survey invitation', 'How was your training with {org_short}?',
        "Hello {name},\n\nCongratulations on completing your assistive technology training!\n\nWe'd love your feedback. There are three short questions:\n\n{link}\n\nThis link works through {expires}. Thank you for training with {org}.\n",
        '{name} {link} {expires} {org_short} {org}'],
    'vrc_code' => ['Counselor portal access code', 'Your portal access code: {code}',
        "Hello {name},\n\nYour access code for the {org_short} counselor portal is:\n\n{code}\n\nIt expires in 10 minutes.\n",
        '{name} {code} {org_short}'],
    'session_reminder_client' => ['Session reminder (client)', 'Reminder: your assistive technology training session {day}',
        "Hello {name},\n\nThis is a friendly reminder of your training session with {org}.\n\nWhen: {when}{where}\nInstructor: {instructor}\n\nIf you need to reschedule, please reply to this email or call your instructor.\n\nSee you {day}!\n",
        '{name} {when} {where} {instructor} {org} {day} {date} {time} {location} {join_link} {portal_link} {contact}'],
    'report_cover' => ['Report email closing note', '',
        "Please confirm you received this report. Choose this link (it works through {expires}):\n{ack}\n",
        '{ack} {expires}'],
    // Spanish versions of the emails a client or guardian receives, with the same
    // placeholders. email_template_for_client() sends one whenever the client's
    // preferred language is Spanish (4.30.0: also when the English wording was customised;
    // an administrator changes the Spanish wording on its own template).
    'portal_link_es' => ['Client portal invitation (Spanish)', 'Su portal de capacitación de {org_short}',
        "Hola, {name}:\n\nEste es su enlace personal para ver sus próximas sesiones de capacitación, sus metas y sus recursos:\n\n{link}\n\nMantenga este enlace en privado: cualquier persona que lo tenga puede ver su página de capacitación. Sigue funcionando mientras lo abra al menos una vez cada seis meses. Si lo pierde, su instructor puede enviarle uno nuevo (que reemplaza a este).\n",
        '{name} {link} {org_short} {org}'],
    'consent_request_es' => ['Guardian consent request (Spanish)', 'Un formulario de consentimiento para firmar — {org_short}',
        "Hola, {name}:\n\n{client} fue referido/a a {org} para recibir servicios. Revise y firme el formulario de consentimiento en este enlace privado:\n\n{link}\n\nEste enlace funciona hasta el {expires}. ¡Gracias!\n",
        '{name} {client} {link} {expires} {org_short} {org}'],
    'release_request_es' => ['Release of information request (Spanish)', 'Un formulario de autorización para firmar — {org_short}',
        "Hola, {name}:\n\n{org} quisiera su permiso para compartir parte de la información de su capacitación. Lea el formulario de autorización en este enlace privado. Dice quién recibe la información, qué se comparte y por qué, y puede firmarlo allí:\n\n{link}\n\nEste enlace funciona hasta el {expires}. No tiene que firmarlo, y puede retirarlo más adelante. Si tiene preguntas, responda a este correo.\n",
        '{name} {link} {expires} {org_short} {org}'],
    'sign_request_es' => ['Document to sign (Spanish)', 'Un documento para firmar — {org_short}',
        "Hola, {name}:\n\n{org} le envió un documento para leer y firmar: {document}.\n\nLéalo en este enlace privado. Lo firma allí escribiendo su nombre:\n\n{link}\n\nEste enlace funciona hasta el {expires}. Si tiene preguntas, responda a este correo.\n",
        '{name} {document} {link} {expires} {org_short} {org}'],
    'message_notice_es' => ['New message notice (client, Spanish)', 'Tiene un mensaje nuevo de {org_short}',
        "Hola, {name}:\n\nTiene un mensaje nuevo de {org}. Para leerlo, abra su portal:\n\n{link}\n\nPor su privacidad, el mensaje no viene en este correo.\n",
        '{name} {link} {org_short} {org}'],
    'request_closed_es' => ['Portal request answered (client, Spanish)', 'Respondimos su solicitud a {org_short}',
        "Hola, {name}:\n\nRespondimos una solicitud que envió desde su portal. Para ver la respuesta, abra su portal:\n\n{link}\n",
        '{name} {link} {org_short} {org}'],
    'quiz_assigned_es' => ['Practice quiz assigned (client, Spanish)', 'Tiene un cuestionario de práctica nuevo de {org_short}',
        "Hola, {name}:\n\nSu instructor de {org} le asignó un cuestionario de práctica. Para responderlo, abra su portal:\n\n{link}\n\nPuede responderlo las veces que quiera. Por su privacidad, el cuestionario no viene en este correo.\n",
        '{name} {link} {org_short} {org}'],
    'portal_expiring_es' => ['Portal link about to expire (Spanish)', 'Su enlace al portal de {org_short} vence el {date}',
        "Hola, {name}:\n\nHace tiempo que no usa su enlace al portal, y dejará de funcionar el {date}. Para que siga funcionando, ábralo antes de esa fecha:\n\n{link}\n\nSi ya no lo necesita, puede ignorar este correo.\n",
        '{name} {link} {date} {org_short} {org}'],
    'survey_invite_es' => ['Outcome survey invitation (Spanish)', '¿Cómo fue su capacitación con {org_short}?',
        "Hola, {name}:\n\n¡Felicidades por completar su capacitación en tecnología de asistencia!\n\nNos gustaría conocer su opinión. Son tres preguntas cortas:\n\n{link}\n\nEste enlace funciona hasta el {expires}. Gracias por capacitarse con {org}.\n",
        '{name} {link} {expires} {org_short} {org}'],
    'session_reminder_client_es' => ['Session reminder (client, Spanish)', 'Recordatorio: su sesión de capacitación en tecnología de asistencia {day}',
        "Hola, {name}:\n\nLe recordamos su sesión de capacitación con {org}.\n\nCuándo: {when}{where}\nInstructor: {instructor}\n\nSi necesita cambiar la fecha u hora, responda a este correo o llame a su instructor.\n\n¡Nos vemos {day}!\n",
        '{name} {when} {where} {instructor} {org} {day} {date} {time} {location} {join_link} {portal_link} {contact}'],
];

// The placeholder each body must keep to deliver what the email exists for
// (a sign-in code without {code} locks people out). The Email templates page
// refuses to save a body without it; a body stored before that check was added
// falls back to the built-in wording instead.
const EMAIL_TEMPLATE_REQUIRED = [
    'otp' => '{code}', 'vrc_code' => '{code}',
    'portal_link' => '{link}', 'consent_request' => '{link}', 'survey_invite' => '{link}',
    'portal_link_es' => '{link}', 'consent_request_es' => '{link}', 'survey_invite_es' => '{link}',
    'release_request' => '{link}', 'release_request_es' => '{link}', 'sign_request' => '{link}', 'sign_request_es' => '{link}',
    'message_notice' => '{link}', 'message_notice_es' => '{link}', 'request_closed' => '{link}', 'request_closed_es' => '{link}',
    'portal_expiring' => '{link}', 'portal_expiring_es' => '{link}', 'counselor_noshow' => '{link}', 'counselor_auth_low' => '{link}',
    'quiz_assigned' => '{link}', 'quiz_assigned_es' => '{link}',
    'loan_due_client' => '{item}', 'loan_due_client_es' => '{item}', 'loan_overdue_client' => '{item}', 'loan_overdue_client_es' => '{item}',
    'session_booked_client' => '{sessions}', 'session_booked_client_es' => '{sessions}', 'session_cancelled_client' => '{sessions}', 'session_moved_client' => '{sessions}', 'session_moved_client_es' => '{sessions}', 'session_cancelled_client_es' => '{sessions}',
    'report_cover' => '{ack}',
    'referral_closed' => '{ref}', 'referral_closed_es' => '{ref}',
    'times_offered' => '{link}', 'times_offered_es' => '{link}',
];

/** The site's own folder for PHP session files: $privateDir/sessions, made on first use and
 *  readable by the website's user only, with a file that tells the web server never to serve
 *  anything from it. Null when it cannot be made or written to, so the
 *  caller stays with the server's folder. It never throws and never warns: a host that
 *  forbids making the folder still gets its pages. (4.45.0; see inc/bootstrap.php for why.) */
function cms_session_dir(string $privateDir): ?string {
    try {
        if ($privateDir === '' || $privateDir === '.' || !@is_dir($privateDir)) return null;
        $dir = rtrim($privateDir, '/') . '/sessions';
        if (!@is_dir($dir)) {
            if (!@mkdir($dir, 0700) && !@is_dir($dir)) return null;
            // On a hand-made layout the private folder can sit inside the published one: the new
            // folder says for itself that nothing in it is served (as the installer's file says for
            // the private folder). PHP's clean-up only ever removes the session files.
            if (!@file_exists($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', "# Written by the CMS: nothing in this directory is ever served over HTTP.\n"
                    . "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
            }
        }
        return @is_writable($dir) ? $dir : null;
    } catch (Throwable $e) {
        return null;
    }
}
/** One line in the server's error log about where sessions are kept: what happened, never a
 *  session id, a path or anything a person typed. */
function cms_session_log(string $what): void {
    @error_log('Sessions: ' . $what);
}
/** How long after the site's own sessions folder is first used a session is still carried over
 *  from the server's folder: long enough for everyone signed in when the release was installed. */
const CMS_SESSION_ADOPT_DAYS = 3;
/** Carry one session file from the server's folder into the site's own, once: the browser's
 *  cookie names it, the site's folder does not have it yet and the old folder does. Moved,
 *  not copied, so no second copy stays behind. Only a plain folder path is read (not PHP's
 *  "depth;path" form), and only an id made of the characters PHP itself uses.
 *  The file must be, as far as can be told, a session PHP wrote for this site: a plain file
 *  (no link), owned by the website's own user, that no one else can write, of a session's size,
 *  holding this site's session values. It arrives whole or not at all: written beside its place,
 *  then linked into it, which never replaces a session already there (where the server has no
 *  hard links, or PHP's link() is switched off, it is renamed into place instead, only when no
 *  session is there). And it ends: nothing is carried over once the folder has been in use for
 *  CMS_SESSION_ADOPT_DAYS days.
 *  It waits its turn: PHP keeps a session file locked for as long as a request has the session
 *  open, and writes the session into it when that request ends. A request of the code before
 *  the update can still be running (the install itself, a long AI draft, an upload), so the
 *  file is read under that same lock, as session_start() would have waited for it: what that
 *  request writes at its end (the install's "Version ... was installed" message) is carried
 *  over with the rest, not left behind in a removed file.
 *  Carrying over is a convenience and must never cost a page: whatever goes wrong here (a
 *  function the host has switched off, a full disk, a file that cannot be read) the answer is
 *  false with one line in the error log, and the person signs in again. */
function cms_session_adopt(string $dir, string $oldPath, mixed $id): bool {
    $tmp = null;
    $held = null;
    try {
        if (!is_string($id) || preg_match('/^[A-Za-z0-9,-]{16,256}$/', $id) !== 1) return false;
        if ($oldPath === '') $oldPath = sys_get_temp_dir();
        if (str_contains($oldPath, ';') || rtrim($oldPath, '/') === rtrim($dir, '/')) return false;
        $dir = rtrim($dir, '/');
        // The folder's first use is written down once; after the days above nothing more is adopted.
        $since = $dir . '/.adopt-since';
        if (!@is_file($since)) @file_put_contents($since, (string)time(), LOCK_EX);
        $first = (int)@file_get_contents($since);
        if ($first <= 0 || $first > time() + 60 || time() - $first > CMS_SESSION_ADOPT_DAYS * 86400) return false;
        $from = rtrim($oldPath, '/') . '/sess_' . $id;
        $to = $dir . '/sess_' . $id;
        if (@file_exists($to) || @is_link($from) || !@is_file($from) || !@is_readable($from)) return false;
        $st = @lstat($from);
        if ($st === false || ($st['mode'] & 0170000) !== 0100000 || ($st['mode'] & 0022) !== 0 || $st['size'] > 1048576) return false;
        // The website's own user: asked of the system where PHP can, and otherwise read off a file
        // this request has just written (below). Without either, nothing is carried over.
        $me = function_exists('posix_geteuid') ? posix_geteuid() : null;
        if ($me !== null && $st['uid'] !== $me) return false;
        // The lock PHP's own session handler takes (flock, exclusive), waited for as it waits:
        // a request that still has this session open finishes and writes it first. Held until
        // the old file is removed below. Where the lock cannot be taken (a file system without
        // it), the session is carried over as it stands.
        $held = @fopen($from, 'r+') ?: @fopen($from, 'r');
        if ($held === false) { $held = null; return false; }
        @flock($held, LOCK_EX);
        // After the wait: another request may have carried the session over meanwhile, and the
        // file may have been written again. It must still be the same plain file, and pass as before.
        clearstatcache();
        $st = @fstat($held);
        $there = @lstat($from);
        if (@file_exists($to) || $st === false || $there === false || $there['ino'] !== $st['ino'] || $there['dev'] !== $st['dev']
            || ($st['mode'] & 0170000) !== 0100000 || ($st['mode'] & 0022) !== 0 || $st['size'] > 1048576 || ($me !== null && $st['uid'] !== $me)) return false;
        $data = @stream_get_contents($held, 1048577, 0);
        // This site's sessions always hold its form token or the signed-in person (PHP's own format: name|value).
        if ($data === false || preg_match('/(?:^|;|\})(?:csrf|user_id)\|[is]:/', $data) !== 1) return false;
        $tmp = $to . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) { @unlink($tmp); cms_session_log('a session could not be carried over (its copy could not be written); that person signs in again.'); return false; }
        @chmod($tmp, 0600);
        if ($me === null) {
            // No posix functions on this server: PHP's own session handler refuses a file another
            // account made, and so does this. The copy just written is the website user's.
            clearstatcache(true, $tmp);
            $mine = @fileowner($tmp);
            if ($mine === false || $st['uid'] !== $mine) { @unlink($tmp); return false; }
        }
        // link() fails when the session is already there (made a moment ago by another request).
        $placed = function_exists('link') && @link($tmp, $to);
        // No hard links here: rename, which is as whole. It would replace, so only when nothing is there.
        if (!$placed && !@file_exists($to)) { $placed = @rename($tmp, $to); if ($placed) $tmp = null; }
        if ($tmp !== null) @unlink($tmp);
        $tmp = null;
        if (!$placed) return false;
        @unlink($from);
        return true;
    } catch (Throwable $e) {
        if (is_string($tmp)) @unlink($tmp);
        cms_session_log('a session could not be carried over (' . get_class($e) . '); that person signs in again.');
        return false;
    } finally {
        // The old file's lock is given back only now, after the file is gone (or was left alone).
        if (is_resource($held)) { @flock($held, LOCK_UN); @fclose($held); }
    }
}

/** How many days the private link in an email works, by template (0: no such limit, or the
 *  email states its own). The pages apply the same numbers: consent.php, release.php and
 *  sign.php (sign_link_days), survey.php (SURVEY_LINK_DAYS) and ack.php (180). */
function email_link_days(string $key): int {
    $base = str_ends_with($key, '_es') ? substr($key, 0, -3) : $key;
    if (in_array($base, ['consent_request', 'release_request', 'sign_request'], true)) return function_exists('cms_number') ? cms_number('sign_link_days') : 60;
    if ($base === 'survey_invite') return defined('SURVEY_LINK_DAYS') ? (int)SURVEY_LINK_DAYS : 120;
    return $base === 'report_cover' ? 180 : 0;
}
/** The last whole day a link sent at $sentAt (now when null) works when it lasts $days days,
 *  as a date in words: "March 5, 2027", or "5 de marzo de 2027" in Spanish. The link stops
 *  at the same time of day on the day after, so the date named is never too late. */
function email_link_expires(int $days, ?int $sentAt = null, string $lang = 'en'): string {
    $ts = strtotime('+' . max(0, $days - 1) . ' days', $sentAt ?? time());
    if ($lang !== 'es') return date('F j, Y', $ts);
    $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return (int)date('j', $ts) . ' de ' . $months[(int)date('n', $ts) - 1] . ' de ' . date('Y', $ts);
}

/** Render a template: admin override from settings, else the built-in default. */
function email_template(string $key, array $vars): array {
    $def = EMAIL_TEMPLATES[$key] ?? null;
    if (!$def) return ['', ''];
    $subject = setting('tpl_' . $key . '_subject');
    $body = setting('tpl_' . $key . '_body');
    $subject = ($subject !== null && trim($subject) !== '') ? $subject : $def[1];
    $body = ($body !== null && trim($body) !== '') ? $body : $def[2];
    if (isset(EMAIL_TEMPLATE_REQUIRED[$key]) && !str_contains($body, EMAIL_TEMPLATE_REQUIRED[$key])) $body = $def[2];
    $vars += ['app' => (string)cfg('name'), 'org' => brand('org'), 'org_short' => brand('short')];
    // {expires} (4.45.0): the last whole day the email's private link works, counted from now.
    // A caller that sends a link made earlier (the survey reminder) passes its own.
    if (!isset($vars['expires']) && ($days = email_link_days($key)) > 0) $vars['expires'] = email_link_expires($days, null, str_ends_with($key, '_es') ? 'es' : 'en');
    foreach ($vars as $k => $v) {
        $subject = str_replace('{' . $k . '}', (string)$v, $subject);
        $body = str_replace('{' . $k . '}', (string)$v, $body);
    }
    return [$subject, $body];
}

/** The language a client prefers: 'es' (Spanish) or 'en'. $client is the client's
 *  row (with preferred_language) or id. 'en' for a database without the column
 *  (mig_3.0.27 not run yet) or an unknown client. */
function client_lang(array|int $client): string {
    try {
        if (is_int($client)) {
            $q = db()->prepare('SELECT preferred_language FROM clients WHERE id = ?');
            $q->execute([$client]);
            $lang = $q->fetchColumn();
        } else {
            $lang = $client['preferred_language'] ?? null;
            if ($lang === null && isset($client['id'])) return client_lang((int)$client['id']);
        }
        return $lang === 'es' ? 'es' : 'en';
    } catch (Throwable $e) {
        return 'en';
    }
}

/** Render the email a client (or their guardian) receives, in the client's language:
 *  the Spanish template ({key}_es) when the client prefers Spanish, otherwise the English
 *  one. Same placeholders either way. 4.30.0: an administrator's change to the English
 *  wording no longer silently sends English to Spanish-speaking clients; the Spanish
 *  template is used (the built-in Spanish, or the administrator's own Spanish wording). */
function email_template_for_client(string $key, array|int $client, array $vars): array {
    if (client_lang($client) === 'es' && isset(EMAIL_TEMPLATES[$key . '_es'])) return email_template($key . '_es', $vars);
    return email_template($key, $vars);
}

/** The language of a converted referral, carried to its client: a referral sent on
 *  the Spanish public form makes a Spanish-speaking client. For referrals.php to
 *  call right after the client row is inserted: apply_referral_language($clientId, $ref);
 *  Nothing happens for a database without the columns (mig_3.0.27 not run yet). */
function apply_referral_language(int $clientId, array $ref): void {
    if (($ref['preferred_language'] ?? 'en') !== 'es') return;
    try {
        db()->prepare("UPDATE clients SET preferred_language = 'es' WHERE id = ?")->execute([$clientId]);
    } catch (Throwable $e) {
        error_log('apply_referral_language: ' . get_class($e));
    }
}

/** A date and time in Spanish, for Spanish emails and dialogs (an English date read
 *  by a Spanish voice is mangled): "martes, 3 de marzo a las 2:00 p. m. CDT".
 *  $withTime false gives the date alone: "martes, 3 de marzo". */
function when_es(int $ts, bool $withTime = true): string {
    $days = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $date = $days[(int)date('w', $ts)] . ', ' . (int)date('j', $ts) . ' de ' . $months[(int)date('n', $ts) - 1];
    return $withTime ? $date . ' a las ' . time_es($ts) : $date;
}
/** A time of day in Spanish with its zone: "2:00 p. m. CDT". */
function time_es(int $ts): string {
    return date('g:i', $ts) . (date('A', $ts) === 'AM' ? ' a. m. ' : ' p. m. ') . date('T', $ts);
}

/** The support phone an administrator set (setting support_phone), or ''. */
function support_phone(): string {
    return trim((string)setting('support_phone'));
}
/** "Call {phone} or email {email}" (HTML, the words in the page language) once an
 *  administrator has set a support phone; '' while there is none, so each page
 *  keeps its email-only wording. $capital false gives "call …" mid-sentence. */
function support_contact_html(bool $capital = true): string {
    $phone = support_phone();
    if ($phone === '') return '';
    $email = trim((string)(cfg('support_email') ?: cfg('mail_from')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
    $word = fn(string $s): string => function_exists('__') ? h(__($s)) : h($s);
    $phoneHtml = '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $phone) ?: $phone) . '">' . h($phone) . '</a>';
    return $word($capital ? 'Call' : 'call') . ' ' . $phoneHtml
        . ($email !== '' ? ' ' . $word('or email') . ' <a href="mailto:' . h($email) . '">' . h($email) . '</a>' : '');
}

/* ---------- Trash (30-day undo for deletions) ---------- */

/**
 * Soft delete: snapshot the row into the trash, then delete it. Restorable
 * for 30 days from the Trash page; the nightly cron purges older entries.
 */
function trash_row(string $table, int $id, ?int $userId, string $label): bool {
    if (!in_array($table, ['work_logs', 'track_expenses', 'client_documents', 'client_notes'], true)) return false;
    $billable = in_array($table, ['work_logs', 'track_expenses'], true);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Match invoice generation's lock order before examining billable work.
        if ($billable) {
            $q = $pdo->prepare("SELECT track_id FROM {$table} WHERE id=?");
            $q->execute([$id]);
            $trackId = $q->fetchColumn();
            if ($trackId) {
                $q = $pdo->prepare('SELECT id FROM training_tracks WHERE id=? FOR UPDATE');
                $q->execute([$trackId]);
            }
        }
        $s = $pdo->prepare("SELECT * FROM {$table} WHERE id = ? FOR UPDATE");
        $s->execute([$id]);
        $row = $s->fetch();
        // Work or an expense on an invoice stays put: the invoice totals would no longer match.
        if (!$row || ($billable && $row['is_billed'])) {
            $pdo->rollBack();
            return false;
        }
        // A note drafted from a session recording (4.40.0) keeps its recording row with it, so a
        // restore brings the note's recording line back (the row itself goes with the note).
        if ($table === 'client_notes' && function_exists('recording_ready') && recording_ready()) {
            // 4.42.0: a call's mode and sound source go with it (once mig_4.42.0 has added them).
            $rq = $pdo->prepare('SELECT recorded_by, app, recorded_at, duration_seconds, consent_confirmed_at, spoken_notice, created_at'
                . (recording_mode_ready() ? ', mode, call_source' : '') . ' FROM note_recordings WHERE note_id = ?');
            $rq->execute([$id]);
            if ($rec = $rq->fetch(PDO::FETCH_ASSOC)) $row['__note_recording'] = $rec;
        }
        $pdo->prepare('INSERT INTO trash (entity, entity_id, label, payload, deleted_by) VALUES (?,?,?,?,?)')
            ->execute([$table, $id, mb_substr($label, 0, 190), json_encode($row, JSON_THROW_ON_ERROR), $userId]);
        $pdo->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Restore and cleanup share the trash-row lock; neither can consume it twice. */
function restore_trash(int $id): ?array {
    $pdo = db(); $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM trash WHERE id=? FOR UPDATE'); $q->execute([$id]);
        $row = $q->fetch();
        if (!$row) { $pdo->rollBack(); return null; }
        if (!in_array($row['entity'], ['work_logs','track_expenses','client_documents','client_notes'], true)) throw new DomainException('Unsupported trash record.');
        $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !$payload) throw new DomainException('Invalid trash record.');
        // An unbilled work log comes back at its track's CURRENT rates, as every
        // other unbilled log on the track was re-priced if the rate was corrected
        // while this one sat in the trash. The track is locked first, the order
        // generate_invoice() and track_edit.php use.
        $repriced = false;
        if ($row['entity'] === 'work_logs' && empty($payload['is_billed']) && isset($payload['track_id'])) {
            $tr = $pdo->prepare('SELECT hourly_rate, mileage_rate FROM training_tracks WHERE id = ? FOR UPDATE');
            $tr->execute([(int)$payload['track_id']]);
            if ($rates = $tr->fetch()) {
                foreach (['hourly_rate', 'mileage_rate'] as $rc) {
                    if (!array_key_exists($rc, $payload)) continue;
                    if ($payload[$rc] !== null && round((float)$payload[$rc], 3) !== round((float)$rates[$rc], 3)) $repriced = true;
                    $payload[$rc] = $rates[$rc];
                }
            }
        }
        // An unbilled log or expense comes back only inside its authorization (3.0.34):
        // restoring must not reach work the block refuses (hours or dollars used meanwhile,
        // an expired or closed track). The track is locked, as above.
        if (in_array($row['entity'], ['work_logs', 'track_expenses'], true) && empty($payload['is_billed']) && isset($payload['track_id'])) {
            $tl = $pdo->prepare('SELECT * FROM training_tracks WHERE id = ? FOR UPDATE');
            $tl->execute([(int)$payload['track_id']]);
            if ($trow = $tl->fetch()) {
                $isLog = $row['entity'] === 'work_logs';
                $h = $isLog ? (float)($payload['hours'] ?? 0) : 0.0;
                $amt = $isLog ? round($h * (float)$trow['hourly_rate'], 2) + round((float)($payload['mileage'] ?? 0) * (float)$trow['mileage_rate'], 2) : (float)($payload['amount'] ?? 0);
                $block = work_authorization_block($trow, (string)($isLog ? ($payload['work_date'] ?? '') : ($payload['expense_date'] ?? '')), $h, $amt);
                if ($block !== null) throw new DomainException('Not restored: ' . $block);
            }
        }
        $noteRecording = $row['entity'] === 'client_notes' && is_array($payload['__note_recording'] ?? null) ? $payload['__note_recording'] : null;   // 4.40.0
        unset($payload['__note_recording']);
        $cols = array_keys($payload);
        foreach ($cols as $col) if (!is_string($col) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $col)) throw new DomainException('Invalid trash column.');
        $sql = 'INSERT INTO '.$row['entity'].' ('.implode(',',array_map(fn($c)=>"`$c`",$cols)).') VALUES ('.implode(',',array_fill(0,count($cols),'?')).')';
        $pdo->prepare($sql)->execute(array_values($payload));
        if ($noteRecording !== null && isset($payload['id'])) {
            // The person who recorded it may have been removed meanwhile: the line then names no one.
            $by = $noteRecording['recorded_by'] ?? null;
            if ($by !== null) { $uq = $pdo->prepare('SELECT id FROM users WHERE id = ?'); $uq->execute([(int)$by]); if (!$uq->fetchColumn()) $by = null; }
            $recValues = [(int)$payload['id'], $by, (string)$noteRecording['app'], (string)$noteRecording['recorded_at'], (int)$noteRecording['duration_seconds'],
                (string)$noteRecording['consent_confirmed_at'], (int)$noteRecording['spoken_notice'], (string)($noteRecording['created_at'] ?? date('Y-m-d H:i:s'))];
            if (function_exists('recording_mode_ready') && recording_mode_ready()) {
                // 4.42.0: a call keeps its mode and sound source; a row trashed before the upgrade has none (the room).
                $recMode = ($noteRecording['mode'] ?? null) === 'call' ? 'call' : 'room';
                $pdo->prepare('INSERT INTO note_recordings (note_id, recorded_by, app, recorded_at, duration_seconds, consent_confirmed_at, spoken_notice, created_at, mode, call_source) VALUES (?,?,?,?,?,?,?,?,?,?)')
                    ->execute(array_merge($recValues, [$recMode, $recMode === 'call' && isset($noteRecording['call_source']) ? (string)$noteRecording['call_source'] : null]));
            } else {
                $pdo->prepare('INSERT INTO note_recordings (note_id, recorded_by, app, recorded_at, duration_seconds, consent_confirmed_at, spoken_notice, created_at) VALUES (?,?,?,?,?,?,?,?)')
                    ->execute($recValues);
            }
        }
        $pdo->prepare('DELETE FROM trash WHERE id=?')->execute([$id]);
        $pdo->commit(); return $row + ['repriced' => $repriced];
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Delete the file only after consuming the trash entry, never a restored file. */
function purge_trash(int $id, bool $expiredOnly=false): ?array {
    $pdo = db(); $pdo->beginTransaction(); $path = null;
    try {
        $q = $pdo->prepare('SELECT * FROM trash WHERE id=?'.($expiredOnly?' AND deleted_at < DATE_SUB(NOW(), INTERVAL 30 DAY)':'').' FOR UPDATE');
        $q->execute([$id]); $row = $q->fetch();
        if (!$row) { $pdo->rollBack(); return null; }
        // 4.27.0: nothing of a client on hold is deleted for good (by hand or by the nightly job).
        // The client row is locked so a hold placed meanwhile is seen; a held entry stays in the trash.
        $hp = json_decode((string)$row['payload'], true);
        $hp = is_array($hp) ? $hp : [];
        if ($row['entity'] === 'clients' && !empty($hp['hold_at'])) { $pdo->rollBack(); return null; }
        $holdClient = (int)($hp['client_id'] ?? 0);
        if ($holdClient === 0 && !empty($hp['track_id'])) {
            $t = $pdo->prepare('SELECT client_id FROM training_tracks WHERE id = ?');
            $t->execute([(int)$hp['track_id']]);
            $holdClient = (int)$t->fetchColumn();
        }
        if ($holdClient > 0) {
            $h = $pdo->prepare('SELECT hold_at FROM clients WHERE id = ? FOR UPDATE');
            $h->execute([$holdClient]);
            $held = $h->fetchColumn();
            if ($held !== false && $held !== null && $held !== '') { $pdo->rollBack(); return null; }
        }
        if ($row['entity']==='client_documents') {
            $payload = json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
            $candidate = basename((string)($payload['path']??''));
            if ($candidate!=='') {
                $q = $pdo->prepare('SELECT id FROM client_documents WHERE path=? LIMIT 1'); $q->execute([$candidate]);
                $live = $q->fetchColumn();
                // Older releases could create duplicate trash snapshots.
                $q = $pdo->prepare("SELECT id FROM trash WHERE id<>? AND entity='client_documents' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.path'))=? LIMIT 1");
                $q->execute([$id,$candidate]);
                if (!$live && !$q->fetchColumn()) $path = cfg('upload_dir').'/'.$candidate;
            }
        } elseif ($row['entity']==='work_logs') {
            // A purged log takes its client signature image with it, unless a live
            // log or another trash snapshot still points at the same file.
            $payload = json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
            $candidate = basename((string)($payload['signature_path']??''));
            if ($candidate!=='' && str_starts_with($candidate, 'sig_')) {
                $q = $pdo->prepare('SELECT id FROM work_logs WHERE signature_path=? LIMIT 1'); $q->execute([$candidate]);
                $live = $q->fetchColumn();
                $q = $pdo->prepare("SELECT id FROM trash WHERE id<>? AND entity='work_logs' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.signature_path'))=? LIMIT 1");
                $q->execute([$id,$candidate]);
                if (!$live && !$q->fetchColumn()) $path = cfg('upload_dir').'/'.$candidate;
            }
        }
        $pdo->prepare('DELETE FROM trash WHERE id=?')->execute([$id]);
        $pdo->commit();
        if ($path && is_file($path) && !unlink($path)) error_log('Could not remove a purged file.');
        return $row;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/* ---------- Mail ---------- */
require __DIR__ . '/graph_mail.php';

/**
 * One plain-text message through Microsoft Graph, sent as graph_send_mail() sends
 * it (no Sent Items copy), with what is known of the outcome: 'sent' (HTTP 202);
 * 'refused' when Graph cannot have accepted it (no token, a connection that never
 * carried the request, a 4xx answer), so another route may be tried; 'unknown'
 * when the request went out and no answer came back, or Graph answered 5xx: it
 * may already be queued, and sending it another way could deliver it twice.
 */
function graph_send_text(string $to, string $subject, string $body): string {
    $g = graph_cfg();
    $token = $g ? graph_token() : null;
    if (!$g || !$token) return 'refused';
    $payload = json_encode(['message' => [
        'subject' => $subject,
        'body' => ['contentType' => 'Text', 'content' => $body],
        'toRecipients' => [['emailAddress' => ['address' => $to]]],
    ], 'saveToSentItems' => false], JSON_INVALID_UTF8_SUBSTITUTE);
    for ($try = 0; ; $try++) {
        $ch = curl_init('https://graph.microsoft.com/v1.0/users/' . rawurlencode($g['sender']) . '/sendMail');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string)$payload,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            CURLOPT_TIMEOUT => 30,
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // Bytes of the request body that went out: none means the request never left.
        $uploaded = (float)curl_getinfo($ch, CURLINFO_SIZE_UPLOAD);
        // No curl_close(): the handle is freed with $ch (the call has done nothing
        // since PHP 8.0 and is deprecated from 8.5).
        // A refused token means the request was not carried out, so it is safe to resend.
        if ($try === 0 && ($fresh = graph_retry_token($code)) !== null) { $token = $fresh; continue; }
        break;
    }
    if ($code === 202) return 'sent';
    error_log("Graph sendMail failed with HTTP $code");
    return ($code >= 500 || ($code === 0 && $uploaded > 0)) ? 'unknown' : 'refused';
}

/** A cron job's heartbeat: the time of its last good run (heartbeat_<job>), read by
 *  health.php and System health. Never stops the job that records it. */
function record_heartbeat(string $job): void {
    try { set_setting('heartbeat_' . $job, date('c')); }
    catch (Throwable $e) { error_log($job . ': could not record the heartbeat (' . get_class($e) . ' ' . $e->getCode() . ')'); }
}

/** The last email sent and the last one that failed (System health), recorded once per
 *  request each, so a team notification to every user writes two settings at most.
 *  No address or subject is kept. */
function mail_outcome_note(bool $sent): void {
    static $noted = [];
    if (isset($noted[$sent])) return;
    $noted[$sent] = true;
    try { set_setting($sent ? 'mail_last_sent' : 'mail_last_failed', date('c')); } catch (Throwable $e) { /* never stops a send */ }
}

function send_app_mail(string $to, string $subject, string $body): bool {
    $GLOBALS['mail_last_via'] = 'graph';
    $GLOBALS['mail_last_outcome'] = 'refused';
    $sent = send_app_mail_now($to, $subject, $body);
    mail_outcome_note($sent);
    if (function_exists('mail_log_record')) mail_log_record($to, (string)$GLOBALS['mail_last_via'], $sent);
    return $sent;
}

/**
 * send_app_mail() with what is known of the outcome (4.27.0): 'sent'; 'refused' (it cannot
 * have gone: no valid address, Graph refused it and mail() did not take it); or 'unknown'
 * (Graph timed out or answered 5xx after the request went out: it may still arrive, so a
 * caller keeps whatever the email's link opens, and does not offer to send it again at once).
 */
function send_app_mail_outcome(string $to, string $subject, string $body): string {
    $sent = send_app_mail($to, $subject, $body);
    $o = (string)($GLOBALS['mail_last_outcome'] ?? '');
    return $sent ? 'sent' : ($o === 'unknown' ? 'unknown' : 'refused');
}

/** A staging copy (dist/make_staging.sh sets $CONFIG['mail_disabled']): nothing leaves the
 *  server. The message is kept as a file in $CONFIG['mail_sink'] (a private directory) so a
 *  tester can read it there; attachments are listed by name only. True when mail is disabled. */
function mail_disabled_keep(string $to, string $subject, string $body, array $attachments = []): bool {
    global $CONFIG;
    if (empty($CONFIG['mail_disabled'])) return false;
    $sink = (string)($CONFIG['mail_sink'] ?? '');
    if ($sink !== '' && is_dir($sink) && is_writable($sink)) {
        $names = array_map(fn($a) => (string)($a['name'] ?? 'attachment'), $attachments);
        @file_put_contents($sink . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.txt',
            "To: {$to}\nSubject: {$subject}\nDate: " . date('c') . "\n" . ($names ? 'Attachments: ' . implode(', ', $names) . "\n" : '') . "\n{$body}\n");
    } else {
        error_log('send_app_mail: mail is disabled on this copy (mail_disabled); message to a recipient not sent.');
    }
    $GLOBALS['mail_last_via'] = 'sink';
    return true;
}

/** send_app_mail() without the outcome note. */
function send_app_mail_now(string $to, string $subject, string $body): bool {
    // Subjects and addresses can carry record data (names); newlines in them
    // would become extra SMTP headers through the mail() fallback.
    $to = trim(preg_replace('/[\r\n]+/', '', $to));
    $subject = preg_replace('/[\r\n]+/', ' ', $subject);
    // Exactly one valid address: a stored comma list must never fan out to
    // several recipients through mail(). No address in the log (retention).
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        error_log('send_app_mail refused a recipient that is not one valid email address.');
        $GLOBALS['mail_last_outcome'] = 'refused';
        return false;
    }
    // A staging copy (dist/make_staging.sh) sets $CONFIG['mail_disabled']: nothing
    // leaves the server. Each message is kept as a file in $CONFIG['mail_sink'] (a
    // private directory) so a tester can read a sign-in code there, and the caller is
    // told it was sent so the page behaves as in production.
    if (mail_disabled_keep($to, $subject, $body)) { $GLOBALS['mail_last_outcome'] = 'sent'; return true; }
    // Tests only (never on a web server): CMS_TEST_MAIL_OUTCOME=unknown answers as a Graph timeout would.
    if (PHP_SAPI === 'cli' && getenv('CMS_TEST_MAIL_OUTCOME') === 'unknown') { $GLOBALS['mail_last_outcome'] = 'unknown'; return false; }
    // Preferred path: Microsoft Graph (cmswebnotifications mailbox)
    if (graph_cfg() !== null) {
        $outcome = graph_send_text($to, $subject, $body);
        if ($outcome === 'sent') { $GLOBALS['mail_last_outcome'] = 'sent'; return true; }
        // No recipient address: the server log is outside the app's retention controls.
        // A timeout or 5xx after the request went out may still be delivered by Graph,
        // so it is not sent a second time through mail(); the caller reports it unsent.
        if ($outcome === 'unknown') {
            error_log('Graph send outcome unknown (timeout or server error); not resent through PHP mail().');
            $GLOBALS['mail_last_outcome'] = 'unknown';
            return false;
        }
        error_log('Graph send failed; falling back to PHP mail().');
    }
    $from = cfg('mail_from');
    $fromName = preg_replace('/[\r\n]+/', ' ', (string)cfg('mail_from_name'));
    // mail() sends header text as given, so non-ASCII (an em dash, an accented
    // client name) must be RFC 2047-encoded or some mail apps show it garbled.
    $nonAscii = fn(string $s): bool => (bool)preg_match('/[^\x20-\x7E]/', $s);
    if ($nonAscii($subject)) $subject = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n");
    if ($nonAscii($fromName)) $fromName = mb_encode_mimeheader($fromName, 'UTF-8', 'B', "\r\n");
    // An ASCII name with RFC 5322 specials (a comma in "Acme, Inc.") must be a
    // quoted-string, or the From header becomes a broken mailbox list.
    elseif (preg_match('/[()<>\[\]:;@\\\\,."]/', $fromName)) $fromName = '"' . addcslashes($fromName, '"\\') . '"';
    $GLOBALS['mail_last_via'] = 'mail';
    $headers = "From: {$fromName} <{$from}>\r\n"
             . "Reply-To: {$from}\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: 8bit\r\n";
    $ok = mail($to, $subject, $body, $headers, '-f' . $from);
    $GLOBALS['mail_last_outcome'] = $ok ? 'sent' : 'refused';
    return $ok;
}

/** Email every active user (team notifications). */
function notify_team(string $subject, string $body): void {
    foreach (db()->query('SELECT email FROM users WHERE is_active = 1') as $u) {
        send_app_mail($u['email'], $subject, $body);
    }
}

/** Email active admins only (e.g., new unassigned referrals). True if any send succeeded. */
function notify_admins(string $subject, string $body): bool {
    $ok = false;
    $ids = effective_admin_user_ids();
    if (!$ids) return false;
    $q = db()->prepare('SELECT email FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $q->execute($ids);
    foreach ($q->fetchAll() as $u) {
        if (send_app_mail($u['email'], $subject, $body)) $ok = true;
    }
    return $ok;
}

/* ---------- Formatting ---------- */
/** The mark for a missing date. Plain text (CSV, PDF, email, audit) keeps the bare
 *  dash; $html = true gives markup that is seen as a dash and spoken as "not set"
 *  (screen readers skip or mispronounce a lone dash). */
function no_date_mark(bool $html = false): string {
    return $html ? '<span aria-hidden="true">—</span><span class="visually-hidden">not set</span>' : '—';
}
function fmt_date(?string $d, bool $html = false): string {
    if (!$d) return no_date_mark($html);
    $ts = strtotime($d);
    return $ts ? date('M j, Y', $ts) : no_date_mark($html);
}
function fmt_datetime(?string $d, bool $html = false): string {
    if (!$d) return no_date_mark($html);
    $ts = strtotime($d);
    return $ts ? date('M j, Y g:i A', $ts) : no_date_mark($html);
}
/* Dates in words for the apps (4.45.0, WCAG 3.1.4 Abbreviations). The website writes "Oct 3, 2026"
 * and "Fri, Nov 20"; the apps' API (public/api.php calls dates_in_full(true)) is sent the month and
 * the weekday in full, "October 3, 2026" and "Friday, November 20", because a screen reader on a
 * phone reads a short month as it is spelled. Only a sentence made when it is asked for, to be read
 * at once (a row's line, a refusal, a confirmation), goes through the three functions below.
 * Anything saved, emailed, texted or printed (a note's subject, an audit detail, a task, an alert,
 * a report, an invoice) keeps fmt_date() and date(), so a record reads the same wherever it was
 * written. English only: the Spanish sentences have their own dates (when_es()). */
function dates_in_full(?bool $on = null): bool {
    static $full = false;
    if ($on !== null) $full = $on;
    return $full;
}
/** date() for a sentence read at once. $format is written as the website shows it, with the short
 *  month (M) and weekday (D); the apps get the full words (F and l). An escaped letter (\M) is kept. */
function date_words(string $format, ?int $ts = null): string {
    if (dates_in_full()) $format = (string)preg_replace_callback('/\\\\.|[MD]/', fn($m) => ['M' => 'F', 'D' => 'l'][$m[0]] ?? $m[0], $format);
    return date($format, $ts ?? time());
}
/** fmt_date() for a sentence read at once: "Oct 3, 2026" on the website, "October 3, 2026" in the apps. */
function fmt_date_words(?string $d, bool $html = false): string {
    if (!$d) return no_date_mark($html);
    $ts = strtotime($d);
    return $ts ? date_words('M j, Y', $ts) : no_date_mark($html);
}
/** fmt_datetime() for a sentence read at once: "October 3, 2026 2:00 PM" in the apps. */
function fmt_datetime_words(?string $d, bool $html = false): string {
    if (!$d) return no_date_mark($html);
    $ts = strtotime($d);
    return $ts ? date_words('M j, Y g:i A', $ts) : no_date_mark($html);
}
function fmt_money(float $n): string { return '$' . number_format($n, 2); }
/** A per-mile rate, which carries three decimals (0.655): shown to the tenth of a
 *  cent so rate x miles matches the line amounts; a third decimal of 0 is dropped. */
function fmt_mileage_rate(float $n): string {
    $s = number_format($n, 3);
    return '$' . (str_ends_with($s, '0') ? substr($s, 0, -1) : $s);
}
/** Hours with the unit spelled out ("1 hour", "1.5 hours"): "hrs" is an
 *  unexpanded abbreviation that some speech synthesizers spell letter by letter. */
function fmt_hours(float $n): string {
    $v = rtrim(rtrim(number_format($n, 2), '0'), '.');
    return $v . (abs((float)str_replace(',', '', $v)) === 1.0 ? ' hour' : ' hours');
}
/** A typed name (a signature) compared the way a person reads it: Unicode-normalized
 *  when the intl extension is present, spaces collapsed, case-folded for every
 *  alphabet. Callers reject invalid UTF-8 (mb_check_encoding) before comparing. */
function name_key(string $s): string {
    if (class_exists('Normalizer')) $s = Normalizer::normalize($s, Normalizer::FORM_C) ?: $s;
    return mb_convert_case(preg_replace('/\s+/u', ' ', trim($s)) ?? trim($s), MB_CASE_FOLD, 'UTF-8');
}

/**
 * Assemble a case note from submitted fields. Structured formats (BIRP/PAIP/SOAP)
 * use four positional section slots, and text left in the narrative box follows
 * them as a final 'Narrative' part; 'free' is a plain narrative. Returns
 * ['type','format','body','cols'=>[4]]. Shared by the client and track note forms.
 */
function assemble_note(array $post): array {
    // A field posted as an array (name[]=) counts as blank, never a TypeError.
    $str = fn(string $k): string => is_string($post[$k] ?? null) ? trim($post[$k]) : '';
    $type = in_array($post['note_type'] ?? '', cms_list_items('note_types'), true) ? $post['note_type'] : 'Case Note';
    $fmt = isset(NOTE_FORMATS[$str('note_format')]) ? $str('note_format') : 'free';
    $sections = [$str('sec1'), $str('sec2'), $str('sec3'), $str('sec4')];
    $hasSections = $fmt !== 'free' && implode('', $sections) !== '';
    $body = $str('body');
    if ($hasSections) {
        $labels = NOTE_FORMATS[$fmt];
        $parts = [];
        foreach ($sections as $i => $v) if ($v !== '') $parts[] = $labels[$i] . ":\n" . $v;
        // Text still in the narrative box is kept after the sections, in the
        // format client.php's edit form reads back into the box.
        if ($body !== '') $parts[] = "Narrative:\n" . $body;
        $body = implode("\n\n", $parts);
    } else {
        $fmt = 'free';
    }
    // Compared with '' (not truthiness), so a section that is just "0" is kept.
    $cols = $hasSections ? array_map(fn($v) => $v !== '' ? $v : null, $sections) : [null, null, null, null];
    return ['type' => $type, 'format' => $fmt, 'body' => $body, 'cols' => $cols];
}

/**
 * The 'Narrative' part assemble_note() saved after a structured note's sections,
 * read back from a client_notes row ('' when there is none, or for a free-text
 * note). Same prefix rule as client.php's edit form. A save path that receives
 * only the sections (the app's update_note) passes this back as 'body' so the
 * narrative saved from the website is never dropped.
 */
function note_narrative(array $note): string {
    $labels = NOTE_FORMATS[$note['note_format'] ?? ''] ?? [];
    if (count($labels) !== 4) return '';
    $parts = [];
    foreach (['birp_behavior', 'birp_intervention', 'birp_response', 'birp_plan'] as $i => $k) {
        $v = (string)($note[$k] ?? '');
        if ($v !== '') $parts[] = $labels[$i] . ":\n" . $v;
    }
    if (!$parts) return '';
    $prefix = implode("\n\n", $parts) . "\n\nNarrative:\n";
    $body = (string)($note['body'] ?? '');
    return str_starts_with($body, $prefix) ? substr($body, strlen($prefix)) : '';
}

/* The note generator's homework rows as the form posts them back (title,
   instructions, due, and whether "Add this homework" is ticked), so they can be
   shown again after a failed save or regenerate. Non-text values are dropped.
   Shared by track.php and client.php. */
function posted_note_homework(array $post): array {
    if (!is_array($post['hw_title'] ?? null)) return [];
    $text = fn($a, $k) => (is_array($a) && is_string($a[$k] ?? null)) ? $a[$k] : '';
    $rows = [];
    foreach ($post['hw_title'] as $k => $title) {
        if (!is_string($title)) continue;
        $rows[] = ['title' => $title, 'instructions' => $text($post['hw_instructions'] ?? null, $k),
            'due' => $text($post['hw_due'] ?? null, $k), 'include' => is_array($post['hw_include'] ?? null) && !empty($post['hw_include'][$k])];
    }
    return array_slice($rows, 0, 10);
}

/** Create homework items captured by the note generator on a client's training
 * track, so they appear in the client's portal. Only items whose hw_include[k]
 * checkbox is set are created; the track must belong to the client. Returns the
 * number created. */
function save_note_homework(int $clientId, int $trackId, array $post, int $userId): int {
    if ($trackId <= 0 || empty($post['hw_title']) || !is_array($post['hw_title'])) return 0;
    $vt = db()->prepare('SELECT id FROM training_tracks WHERE id = ? AND client_id = ?');
    $vt->execute([$trackId, $clientId]);
    if (!$vt->fetchColumn()) return 0;
    $ins = db()->prepare('INSERT INTO homework (track_id, title, instructions, assigned_at, due_date, created_by) VALUES (?,?,?,CURDATE(),?,?)');
    $include = (array)($post['hw_include'] ?? []);
    $added = 0;
    // Runs after the note is written, so a malformed (non-text) field is skipped
    // rather than thrown: the user must never be told "nothing was saved" here.
    $instrs = is_array($post['hw_instructions'] ?? null) ? $post['hw_instructions'] : [];
    $dues = is_array($post['hw_due'] ?? null) ? $post['hw_due'] : [];
    foreach ($post['hw_title'] as $k => $t) {
        if (empty($include[$k]) || !is_string($t)) continue;
        $t = trim($t);
        if ($t === '') continue;
        $instr = is_string($instrs[$k] ?? null) ? trim($instrs[$k]) : '';
        // The years the standalone homework form allows; callers report a bad ticked
        // date before saving the note (so this only drops a value posted around them).
        $due = is_string($dues[$k] ?? null) ? valid_date($dues[$k], 2000, (int)date('Y') + 5) : null;
        $ins->execute([$trackId, mb_substr($t, 0, 190), $instr !== '' ? mb_substr($instr, 0, 1000) : null, $due, $userId]);
        $added++;
    }
    if ($added) audit($userId, 'homework.add', 'client', $clientId, $added . ' from case note');
    return $added;
}

/**
 * A one-time key for a web form that creates a record, so the same form sent
 * twice (Enter pressed again while the first POST is still loading) is saved
 * once. Each render gets a fresh key. A table with an idem_key column stores it,
 * as the app API does (a UNIQUE clash means "already saved"); for a table without
 * one the page remembers, in the session, the record a key created
 * (web_once_get() / web_once_set()).
 */
function web_idem_field(): string {
    $hex = strtoupper(bin2hex(random_bytes(16)));
    return '<input type="hidden" name="idem_key" value="' . substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-'
        . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20) . '">';
}
/** The key a web form posted, normalized as the app API stores it; null when it is
 *  missing (a page opened before this release) or malformed, which is simply saved. */
function web_idem_key(array $post): ?string {
    $k = $post['idem_key'] ?? null;
    return is_string($k) && preg_match('/^[0-9a-fA-F-]{36}$/D', $k) ? strtoupper($k) : null;
}
/** The record an earlier POST of the same form created in this browser session, else
 *  null. PHP's session file lock runs one browser's requests one at a time, so the
 *  check and the save cannot interleave. */
function web_once_get(?string $key): ?int {
    return $key !== null && isset($_SESSION['web_once'][$key]) ? (int)$_SESSION['web_once'][$key] : null;
}
function web_once_set(?string $key, int $id): void {
    if ($key === null) return;
    $_SESSION['web_once'][$key] = $id;
    // A double submit follows within seconds, so only the latest few are kept.
    $_SESSION['web_once'] = array_slice($_SESSION['web_once'], -20, null, true);
}

/** Validate a YYYY-MM-DD date from user input; null when blank or invalid.
 * $minYear/$maxYear refuse a typo'd year such as 0026 or 2062 on fields with a
 * known range (work and billing dates use 2000 to five years ahead, as the app's
 * api_date() does); leave them null for dates such as a date of birth.
 * Anything that is not a string (an array from ?from[]=x, say) is invalid. */
function valid_date(mixed $d, ?int $minYear = null, ?int $maxYear = null): ?string {
    // A query string such as ?from[]=x arrives as an array: invalid, not a TypeError.
    if (!is_string($d) && $d !== null) return null;
    $d = trim((string)$d);
    if ($d === '') return null;
    $x = DateTime::createFromFormat('Y-m-d', $d);
    if (!$x || $x->format('Y-m-d') !== $d) return null;
    $y = (int)$x->format('Y');
    if (($minYear !== null && $y < $minYear) || ($maxYear !== null && $y > $maxYear)) return null;
    return $d;
}

/**
 * One work log's billable amounts, each part rounded to the cent (half up)
 * exactly as track_rollup(), unbilled_totals() and generate_invoice() round
 * each line in SQL, so the lines printed on an invoice, statement or export
 * always add up to its totals. A log without a rate snapshot is priced at the
 * fallback rates given (an invoice's captured rates, else the track's current
 * ones). Returns ['hours' => float, 'mileage' => float, 'total' => float].
 */
function log_line_amounts(array $log, float $fallbackRate, float $fallbackMileageRate): array {
    $rate = $log['hourly_rate'] ?? null;
    $mileageRate = $log['mileage_rate'] ?? null;
    // Whole units of 1/10,000 dollar (hours and hourly rates have 2 decimals,
    // miles 1 and mileage rates 3), so no floating-point drift decides a cent.
    $h = (int)round((float)$log['hours'] * 100) * (int)round((float)($rate ?? $fallbackRate) * 100);
    $m = (int)round((float)($log['mileage'] ?? 0) * 10) * (int)round((float)($mileageRate ?? $fallbackMileageRate) * 1000);
    $hc = intdiv($h + 50, 100);
    $mc = intdiv($m + 50, 100);
    return ['hours' => $hc / 100.0, 'mileage' => $mc / 100.0, 'total' => ($hc + $mc) / 100.0];
}

/**
 * Billing rollups for one training track.
 * Each work log carries the rate in force when it was entered
 * (work_logs.hourly_rate/mileage_rate); older logs without a snapshot
 * fall back to the track's current rate. Every log line is rounded to the
 * cent before summing (see log_line_amounts()).
 * - total_billed / billed_amount / mileage_amount: the value of ALL logged
 *   work (hours, mileage), whether or not it is on an invoice yet;
 * - invoiced_amount: what invoices for this track total (work and expenses),
 *   Drafts included, since a Draft already takes its work off "not yet invoiced";
 * - submitted_amount: the part of that on invoices Submitted to the funder or
 *   Paid (what the AT funding record calls invoiced);
 * - unbilled_*: logged work and expenses not on any invoice yet;
 * - billable_*: the part of that dated today or earlier, which is exactly what
 *   generate_invoice() bills now (work dated ahead waits for its date);
 * - funds_remaining: authorized funds less all logged work AND expenses,
 *   since expenses are billed against the same authorization.
 */
function track_rollup(int $trackId): array {
    $t = db()->prepare('SELECT * FROM training_tracks WHERE id = ?');
    $t->execute([$trackId]);
    $track = $t->fetch() ?: [];
    $authHours = (float)($track['authorized_hours'] ?? 0);
    $rate = (float)($track['hourly_rate'] ?? 0);
    $mileageRate = (float)($track['mileage_rate'] ?? 0);
    $hAmt = 'ROUND(w.hours * COALESCE(w.hourly_rate, t.hourly_rate), 2)';
    $mAmt = 'ROUND(w.mileage * COALESCE(w.mileage_rate, t.mileage_rate), 2)';
    $today = date('Y-m-d');
    $w = db()->prepare("SELECT COALESCE(SUM(w.hours),0) AS worked,
        COALESCE(SUM(CASE WHEN w.is_billed=0 THEN w.hours ELSE 0 END),0) AS unbilled,
        COALESCE(SUM(w.mileage),0) AS mileage,
        COALESCE(SUM(CASE WHEN w.is_billed=0 THEN w.mileage ELSE 0 END),0) AS unbilled_mileage,
        COALESCE(SUM($hAmt),0) AS hours_amount,
        COALESCE(SUM($mAmt),0) AS mileage_amount,
        COALESCE(SUM(CASE WHEN w.is_billed=0 THEN $hAmt + $mAmt ELSE 0 END),0) AS unbilled_amount,
        COALESCE(SUM(CASE WHEN w.is_billed=0 AND w.work_date <= ? THEN w.hours ELSE 0 END),0) AS billable_hours,
        COALESCE(SUM(CASE WHEN w.is_billed=0 AND w.work_date <= ? THEN w.mileage ELSE 0 END),0) AS billable_mileage,
        COALESCE(SUM(CASE WHEN w.is_billed=0 AND w.work_date <= ? THEN $hAmt + $mAmt ELSE 0 END),0) AS billable_amount
        FROM work_logs w JOIN training_tracks t ON t.id = w.track_id WHERE w.track_id = ?");
    $w->execute([$today, $today, $today, $trackId]);
    $sums = $w->fetch();
    $e = db()->prepare('SELECT COALESCE(SUM(amount),0) AS total, COALESCE(SUM(CASE WHEN is_billed=0 THEN amount ELSE 0 END),0) AS unbilled,
        COALESCE(SUM(CASE WHEN is_billed=0 AND expense_date <= ? THEN amount ELSE 0 END),0) AS billable
        FROM track_expenses WHERE track_id = ?');
    $e->execute([$today, $trackId]);
    $exp = $e->fetch();
    // Denied and void invoices stay on record, but their work was released to be billed again.
    $inv = db()->prepare("SELECT COALESCE(SUM(CASE WHEN status NOT IN ('Denied','Void') THEN total_amount ELSE 0 END),0) AS total,
        COALESCE(SUM(CASE WHEN status IN ('Submitted','Paid') THEN total_amount ELSE 0 END),0) AS submitted
        FROM invoices WHERE track_id = ?");
    $inv->execute([$trackId]);
    $invoiced = $inv->fetch();
    $worked = (float)$sums['worked'];
    $mileage = (float)$sums['mileage'];
    $hoursAmount = (float)$sums['hours_amount'];
    $mileageAmount = (float)$sums['mileage_amount'];
    $expensesAmount = (float)$exp['total'];
    // The dollar limit: the authorization's own amount when one was entered (3.0.34),
    // else the authorized hours at the hourly rate. Overruns are reported, signed, by
    // hours_over and funds_over (positive only when over).
    $authFunds = $track && $track['authorized_amount'] !== null ? (float)$track['authorized_amount'] : $authHours * $rate;
    $used = round($hoursAmount + $mileageAmount + $expensesAmount, 2);
    return [
        'billing_mode' => (string)($track['billing_mode'] ?? 'vr'),
        'hours_over' => max(0.0, round($worked - $authHours, 2)),
        'funds_over' => max(0.0, round($used - $authFunds, 2)),
        'authorized_hours' => $authHours,
        'hourly_rate' => $rate,
        'mileage_rate' => $mileageRate,
        'hours_worked' => $worked,
        'hours_remaining' => max(0.0, $authHours - $worked),
        'billed_amount' => $hoursAmount,
        'mileage_amount' => $mileageAmount,
        'total_billed' => round($hoursAmount + $mileageAmount, 2),
        'expenses_amount' => $expensesAmount,
        'invoiced_amount' => (float)$invoiced['total'],
        'submitted_amount' => (float)$invoiced['submitted'],
        'authorized_funds' => $authFunds,
        'funds_remaining' => max(0.0, round($authFunds - $used, 2)),
        'unbilled_hours' => (float)$sums['unbilled'],
        'unbilled_mileage' => (float)$sums['unbilled_mileage'],
        'unbilled_amount' => (float)$sums['unbilled_amount'],
        'unbilled_expenses' => (float)$exp['unbilled'],
        'billable_hours' => (float)$sums['billable_hours'],
        'billable_mileage' => (float)$sums['billable_mileage'],
        'billable_amount' => (float)$sums['billable_amount'],
        'billable_expenses' => (float)$exp['billable'],
        'mileage' => $mileage,
        'pct_used' => $authHours > 0 ? min(100.0, round($worked / $authHours * 100, 1)) : 0.0,
    ];
}

/**
 * Logged work and expenses not yet on any invoice, across every track, or only
 * the caseload of $scopeUserId (clients assigned to that user) when given.
 * service_amount is hours plus mileage at each log's snapshot rate, rounded per
 * line exactly as generate_invoice() will bill it. Like generate_invoice(), only
 * entries dated today or earlier count (work dated ahead waits for its date).
 * Shared by the dashboard, the Invoices page and the app dashboard so all three agree.
 * Returns ['hours', 'service_amount', 'expense_amount', 'total'] as floats.
 */
function unbilled_totals(?int $scopeUserId): array {
    $scope = $scopeUserId !== null ? ' AND c.assigned_to = ?' : '';
    $args = array_merge([date('Y-m-d')], $scopeUserId !== null ? [$scopeUserId] : []);
    $w = db()->prepare('SELECT COALESCE(SUM(w.hours),0) AS h,
        COALESCE(SUM(ROUND(w.hours * COALESCE(w.hourly_rate, t.hourly_rate), 2)
            + ROUND(w.mileage * COALESCE(w.mileage_rate, t.mileage_rate), 2)),0) AS a
        FROM work_logs w JOIN training_tracks t ON t.id = w.track_id JOIN clients c ON c.id = t.client_id
        WHERE w.is_billed = 0 AND w.work_date <= ? AND t.billing_mode <> \'none\'' . $scope);
    $w->execute($args);
    $work = $w->fetch();
    $e = db()->prepare('SELECT COALESCE(SUM(e.amount),0) FROM track_expenses e
        JOIN training_tracks t ON t.id = e.track_id JOIN clients c ON c.id = t.client_id
        WHERE e.is_billed = 0 AND e.expense_date <= ? AND t.billing_mode <> \'none\'' . $scope);
    $e->execute($args);
    $service = (float)$work['a'];
    $expense = (float)$e->fetchColumn();
    return ['hours' => (float)$work['h'], 'service_amount' => $service, 'expense_amount' => $expense,
        'total' => round($service + $expense, 2)];
}

/**
 * The date a track's progress report is due, shared by the compliance page, the
 * app's compliance view and cron/monthly_reports.php so all three agree. $since
 * is the last report date or, before the first report, the later of the track's
 * start date and the day it was entered. Due one cadence period (weekly 7,
 * biweekly 14, monthly 28 days) after $since; a monthly report keeps the cron's
 * 1st-of-month rhythm: the first 1st of a month on or after that, or 45 days
 * after $since if that comes sooner. Returns YYYY-MM-DD.
 */
function report_due_date(string $cadence, string $since): string {
    $gap = report_cadence_days($cadence); // 4.11.0: an administrator can add others
    $since = substr($since, 0, 10);
    $due = date('Y-m-d', strtotime($since . ' +' . $gap . ' days'));
    if ($cadence === 'monthly' && substr($due, 8, 2) !== '01') {
        $due = min(date('Y-m-d', strtotime('first day of next month', strtotime($due))),
            date('Y-m-d', strtotime($since . ' +45 days')));
    }
    return $due;
}

function record_status_change(int $clientId, ?string $old, string $new, ?int $userId, ?string $note = null): void {
    if ($old === $new) return;
    // A leading '[merged]' marks history carried over from a merged duplicate,
    // which the reports leave out. The forms refuse such a note with a field
    // error; as a backstop the marker is never stored on a new row.
    if ($note !== null) {
        $note = preg_replace('/^(\s*\[merged\])+\s*/i', '', $note);
        if (trim($note) === '') $note = null;
    }
    $s = db()->prepare('INSERT INTO client_status_history (client_id, old_status, new_status, changed_by, note) VALUES (?,?,?,?,?)');
    $s->execute([$clientId, $old, $new, $userId, $note]);
    // A closed case needs no more assessment, homework-support or waitlist
    // follow-ups: its open system tasks are completed with the status change
    // (callers run this inside their transaction). Staff-made tasks stay open.
    if (str_starts_with($new, 'Closed')) {
        db()->prepare("UPDATE tasks SET status = 'Done', done_at = NOW(), done_by = ? WHERE client_id = ? AND status = 'Open'
            AND (auto_key LIKE 'assess-%' OR auto_key LIKE 'practice:%' OR auto_key LIKE 'wait-%')")
            ->execute([$userId, $clientId]);
    }
}

/** Email with attachments — Graph only (no fallback). */
function send_app_mail_attach(string $to, string $subject, string $body, array $attachments): bool {
    // 4.27.0: a staging copy's "mail off" holds for invitations and attachments too.
    if (mail_disabled_keep(trim(preg_replace('/[\r\n]+/', '', $to)), preg_replace('/[\r\n]+/', ' ', $subject), $body, $attachments)) return true;
    $sent = graph_cfg() !== null && graph_send_mail($to, $subject, $body, false, null, $attachments);
    mail_outcome_note($sent);
    if (function_exists('mail_log_record')) mail_log_record($to, 'graph', $sent, true);
    return $sent;
}

/** The address an audit row records (4.28.0): the person's, as client_ip() reads it behind a trusted
 *  proxy, so counts by client_ip() (sso.php's failure cap) match what was written; null in a job. */
function audit_ip(): ?string {
    if (!isset($_SERVER['REMOTE_ADDR'])) return null;
    $ip = function_exists('client_ip') ? client_ip() : (string)$_SERVER['REMOTE_ADDR'];
    return $ip !== '' ? mb_substr($ip, 0, 45) : null;
}

/** Record an action in the admin audit trail. */
function audit(?int $userId, string $action, string $entity = '', ?int $entityId = null, ?string $detail = null): void {
    // 4.41.0: the apps' own details carry api_via_suffix(); one a shared helper still ends with
    // " (mobile)" says " (Mac app)" from the Mac. Only a trailing one: text typed into the detail
    // (a title, a reason) is never changed.
    // 4.45.0: an administration page run for the apps (inc/headless.php) writes the website's own
    // entry, marked as coming from the app: " (mobile)" from a phone, " (Mac app)" from the Mac.
    if (!empty($GLOBALS['HEADLESS_OPEN']) && !str_ends_with((string)$detail, ' (mobile)') && !str_ends_with((string)$detail, '(Mac app)')) {
        $detail = ltrim(mb_substr((string)$detail, 0, 243) . (function_exists('api_via_suffix') ? api_via_suffix() : ' (mobile)'));
    }
    if ($detail !== null && str_ends_with($detail, ' (mobile)') && function_exists('app_request_is_mac') && app_request_is_mac()) {
        $detail = substr($detail, 0, -strlen(' (mobile)')) . ' (Mac app)';
    }
    try {
        db()->prepare('INSERT INTO audit_log (user_id, action, entity, entity_id, detail, ip) VALUES (?,?,?,?,?,?)')
            ->execute([$userId, $action, $entity ?: null, $entityId,
                $detail !== null ? mb_substr($detail, 0, 255) : null,
                audit_ip()]);
    } catch (Throwable $e) {
        error_log('audit failed: ' . get_class($e) . ' ' . $e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    }
}

/**
 * Build an iCalendar meeting request (renders as an invite in Outlook/Google).
 * $occurrences: list of [startTs, endTs] pairs for a weekly series — each is
 * emitted as its own VEVENT with the correct UTC time, which stays accurate
 * across daylight-saving changes (a UTC RRULE would drift an hour).
 */
/**
 * A calendar event's ID: <prefix>-<kind>-<id>@<this site's host>. The prefix is setting
 * ics_uid_prefix ("cms" when unset; a site whose invitations already went out with another prefix
 * keeps it there, so a later update or cancellation still finds the event).
 */
function ics_uid(string $kind, string|int $id): string {
    static $prefix = null;
    $prefix ??= (preg_replace('/[^a-z0-9]/', '', strtolower((string)(setting('ics_uid_prefix') ?? 'cms'))) ?: 'cms');
    return $prefix . '-' . $kind . '-' . $id . '@' . (parse_url((string)cfg('base_url'), PHP_URL_HOST) ?: 'localhost');
}

function build_ics(string $uid, string $title, string $description, string $location, int $startTs, int $endTs, string $organizerEmail, string $attendeeEmail, array $occurrences = [], string $url = ''): string {
    $fmt = fn(int $ts) => gmdate('Ymd\THis\Z', $ts);
    // Collapse any CR/LF before escaping so no value can inject an iCalendar
    // property line (defence-in-depth; inputs are already validated upstream).
    $esc = fn(string $s) => addcslashes(preg_replace('/[\r\n]+/', ' ', $s), ",;\\");
    // DESCRIPTION keeps its line breaks: escape the text FIRST, then turn each
    // real newline into the two-character \n escape (the other order would
    // double the backslash and calendar apps would show a literal "\n").
    $escMultiline = fn(string $s) => str_replace("\n", '\\n', addcslashes(preg_replace('/\r\n?/', "\n", $s), ",;\\"));
    // URL is a URI value, not TEXT: it must not be backslash-escaped (only line
    // breaks are removed; callers pass a validated http(s) link).
    $url = preg_replace('/[\r\n]+/', '', $url);
    // A property PARAMETER (the organizer's CN) takes no backslash escapes: it is
    // DQUOTE-quoted so , ; and : stay inside it, with any DQUOTE removed.
    $param = fn(string $s) => '"' . str_replace('"', '', preg_replace('/[\r\n]+/', ' ', $s)) . '"';
    if (!$occurrences) $occurrences = [[$startTs, $endTs]];
    // For a remote session, surface the join link as the LOCATION (what calendar
    // apps show and make clickable) and also as a URL property + in the body.
    if ($url !== '') {
        if ($location === '') $location = $url;
        $description = trim($description . "\nJoin online: " . $url);
    }
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//CaseManagementSystem//CMS//EN\r\nMETHOD:REQUEST\r\n";
    foreach ($occurrences as $i => [$s, $e]) {
        $ics .= "BEGIN:VEVENT\r\nUID:" . ($i === 0 ? $uid : preg_replace('/@/', "-{$i}@", $uid, 1)) . "\r\nDTSTAMP:" . $fmt(time()) . "\r\n"
            . "DTSTART:" . $fmt($s) . "\r\nDTEND:" . $fmt($e) . "\r\n"
            . "SUMMARY:" . $esc($title) . "\r\n"
            . "DESCRIPTION:" . $escMultiline($description) . "\r\n"
            . ($url !== '' ? "URL:" . $url . "\r\n" : '')
            . ($location !== '' ? "LOCATION:" . $esc($location) . "\r\n" : '')
            . "ORGANIZER;CN=" . $param(brand('short')) . ":mailto:" . $esc($organizerEmail) . "\r\n"
            . "ATTENDEE;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:" . $esc($attendeeEmail) . "\r\n"
            . "STATUS:CONFIRMED\r\nBEGIN:VALARM\r\nTRIGGER:-PT30M\r\nACTION:DISPLAY\r\nDESCRIPTION:Reminder\r\nEND:VALARM\r\n"
            . "END:VEVENT\r\n";
    }
    return $ics . "END:VCALENDAR\r\n";
}

/** Straight-line book value of an asset given its acquisition value, purchase
 * date and useful life (months). Returns null when value/date are unknown;
 * floors at 0 once fully depreciated. */
function equip_book_value(?float $value, ?string $purchaseDate, int $lifeMonths): ?float {
    if ($value === null || $value <= 0 || !$purchaseDate) return $value;
    if ($lifeMonths <= 0) return round($value, 2); // 0 = non-depreciating asset
    $start = strtotime($purchaseDate);
    if ($start === false) return $value;
    $months = (int)floor((time() - $start) / (30.4375 * 86400));
    if ($months <= 0) return round($value, 2);
    if ($months >= $lifeMonths) return 0.0;
    return round($value * (1 - $months / $lifeMonths), 2);
}

/** Post one secure message into a client's thread (channel 'client' or
 * 'counselor'; sender 'staff'|'client'|'counselor'). Returns the new id. */
function post_message(int $clientId, string $channel, string $sender, ?int $staffId, string $body): int {
    db()->prepare('INSERT INTO messages (client_id, channel, sender, staff_id, body) VALUES (?,?,?,?,?)')
        ->execute([$clientId, $channel, $sender, $staffId, mb_substr(trim($body), 0, 5000)]);
    return (int)db()->lastInsertId();
}

/** Parse the "remote session" checkbox + meeting URL from a submitted form.
 * Returns [isRemote(bool), meetingUrl(?string), error(?string)] — URL kept only
 * when it's a valid http(s) link under 500 chars and the session is marked
 * remote. When a remote session's link was typed but fails that check, the
 * third value is a message naming the field: callers must show it and keep the
 * input instead of saving the session without its link. */
function session_remote_input(array $post): array {
    $isRemote = !empty($post['is_remote']);
    $url = trim((string)($post['meeting_url'] ?? ''));
    $error = null;
    if ($url !== '' && (mb_strlen($url) > 500 || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url))) {
        if ($isRemote) {
            $error = mb_strlen($url) > 500
                ? 'Meeting link: use a link of 500 characters or fewer.'
                : 'Meeting link: enter the full web address, starting with https:// (for example https://zoom.us/j/123456789).';
        }
        $url = '';
    }
    if (!$isRemote) $url = '';
    return [$isRemote, $url !== '' ? $url : null, $error];
}

/** Send the post-closure outcome survey to a client (if they have an email).
 * An address not yet confirmed by staff (email_verified = 0: typed on the public
 * referral form) is skipped like a missing one, so nothing goes to a stranger.
 * When the email does not go out the survey row is removed again, so it is not
 * counted as sent and the 30-day resend guard does not block a retry; callers
 * tell the user on false. When the outcome is unknown (4.27.0: $GLOBALS['mail_last_outcome']
 * is 'unknown') the row stays, since the email may still arrive. */
function send_outcome_survey(int $clientId): bool {
    $c = db()->prepare('SELECT name, email, email_verified, a11y_contact FROM clients WHERE id = ?');
    $c->execute([$clientId]);
    $client = $c->fetch();
    if (!$client || !filter_var($client['email'] ?? '', FILTER_VALIDATE_EMAIL) || (int)$client['email_verified'] === 0) return false;
    // A client who prefers phone or post is asked by phone instead (3.0.47: client.php has the form).
    if (in_array($client['a11y_contact'] ?? '', ['Phone', 'Postal mail'], true)) return false;
    $token = bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO surveys (client_id, token) VALUES (?,?)')->execute([$clientId, $token]);
    $surveyId = (int)db()->lastInsertId();
    // In the client's language; the survey page itself opens in it too (lang=).
    $lang = client_lang($clientId);
    [$subj, $body] = email_template_for_client('survey_invite', $clientId, ['name' => $client['name'], 'link' => cfg('base_url') . '/survey.php?t=' . $token . ($lang === 'es' ? '&lang=es' : '')]);
    $outcome = send_app_mail_outcome($client['email'], $subj, $body);
    if ($outcome === 'sent') return true;
    // 4.27.0: an email that may still arrive keeps its survey, so its link works when it does.
    if ($outcome === 'refused') db()->prepare('DELETE FROM surveys WHERE id = ? AND completed_at IS NULL')->execute([$surveyId]);
    return false;
}

/** Create an acknowledgment token for an emailed report; returns the public confirm URL. */
function create_report_ack(int $clientId, int $trackId, string $sentTo, ?string $reportText = null): string {
    $token = bin2hex(random_bytes(24));
    // A copy of the report as sent (3.0.47), so it can be read back later as it was.
    try {
        db()->prepare('INSERT INTO report_acks (client_id, track_id, token, sent_to, report_text) VALUES (?,?,?,?,?)')
            ->execute([$clientId, $trackId, $token, $sentTo, $reportText]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() !== '42S22') throw $e; // mig_3.0.47 not run yet
        db()->prepare('INSERT INTO report_acks (client_id, track_id, token, sent_to) VALUES (?,?,?,?)')->execute([$clientId, $trackId, $token, $sentTo]);
    }
    return cfg('base_url') . '/ack.php?t=' . $token;
}

/**
 * Create an invoice from a track's unbilled work logs and expenses. Returns the
 * invoice id, or null if there is nothing to bill. The billing header (auth #,
 * agency, bill-to, rates, billing period) is captured on the invoice so a
 * reprint shows what was billed, not the track as later edited.
 */
/** $until (Y-m-d, never later than today) limits the batch to work and expenses dated
 *  on or before it; null = everything dated up to today, as before. */
function generate_invoice(int $trackId, ?int $userId, ?string $until = null): ?int {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $t = $pdo->prepare('SELECT client_id, hourly_rate, mileage_rate, auth_number, funding_agency, billing_mode FROM training_tracks WHERE id = ? FOR UPDATE');
        $t->execute([$trackId]);
        $track = $t->fetch();
        // A no-charge track (3.0.34) is never invoiced: its hours are logged at $0.
        if (!$track || track_mode($track) === 'none') { $pdo->rollBack(); return null; }
        $private = track_mode($track) === 'private';
        // Bill each log at the rate in force when it was entered (snapshot column),
        // falling back to the track's current rate for older logs; each line is
        // rounded to the cent first, as log_line_amounts() prints it. Locking reads,
        // so work added meanwhile can't be marked billed without being counted.
        // Work or an expense dated after today (a year slip, a session logged ahead)
        // is never billed: it stays unbilled until its date has come. The cutoff is
        // fixed once and bound to every statement, so the totals and the rows marked
        // billed agree even if the transaction runs across midnight.
        $today = $until !== null ? min($until, date('Y-m-d')) : date('Y-m-d');
        $s = $pdo->prepare('SELECT COALESCE(SUM(w.hours),0) h, COALESCE(SUM(w.mileage),0) m,
            COALESCE(SUM(ROUND(w.hours * COALESCE(w.hourly_rate, t.hourly_rate), 2)),0) ha,
            COALESCE(SUM(ROUND(w.mileage * COALESCE(w.mileage_rate, t.mileage_rate), 2)),0) ma,
            MIN(w.work_date) d1, MAX(w.work_date) d2
            FROM work_logs w JOIN training_tracks t ON t.id = w.track_id
            WHERE w.track_id = ? AND w.is_billed = 0 AND w.work_date <= ? FOR UPDATE');
        $s->execute([$trackId, $today]);
        $sums = $s->fetch();
        $ex = $pdo->prepare('SELECT COALESCE(SUM(amount),0) a, MIN(expense_date) d1, MAX(expense_date) d2
            FROM track_expenses WHERE track_id = ? AND is_billed = 0 AND expense_date <= ? FOR UPDATE');
        $ex->execute([$trackId, $today]);
        $exp = $ex->fetch();
        $expAmt = round((float)$exp['a'], 2);
        if ((float)$sums['h'] <= 0 && (float)$sums['m'] <= 0 && $expAmt <= 0) { $pdo->rollBack(); return null; }
        $hoursAmt = round((float)$sums['ha'], 2);
        $milesAmt = round((float)$sums['ma'], 2);
        $dates = array_filter([$sums['d1'], $sums['d2'], $exp['d1'], $exp['d2']]);
        // A counselor email not yet confirmed (counselor_verified = 0, e.g. typed on
        // the public referral form) is left off the bill-to, as client_edit.php does.
        // A private-pay invoice is billed to the client (name, address and a confirmed email).
        $c = $pdo->prepare('SELECT name, address, email, email_verified, counselor_name, counselor_agency, counselor_email, counselor_verified FROM clients WHERE id = ?');
        $c->execute([(int)$track['client_id']]);
        $counselor = $c->fetch() ?: [];
        $billTo = implode("\n", array_filter(array_map(fn($v) => trim((string)$v), $private
            ? [$counselor['name'] ?? null, $counselor['address'] ?? null, (int)($counselor['email_verified'] ?? 0) === 1 ? ($counselor['email'] ?? null) : null]
            // The agency's billing address (4.1.0) comes first, under its name; then the counselor.
            : array_merge(agency_bill_to_lines((string)$track['funding_agency']), [$counselor['counselor_name'] ?? null, $counselor['counselor_agency'] ?? null,
                (int)($counselor['counselor_verified'] ?? 0) === 1 ? ($counselor['counselor_email'] ?? null) : null])), fn($v) => $v !== ''));
        // Number the invoice from its own id after the insert — collision-free
        // even for two invoices created at the same instant.
        $pdo->prepare('INSERT INTO invoices (track_id, invoice_number, hours, hours_amount, mileage, mileage_amount, expenses_amount, total_amount, created_by,
                auth_number, funding_agency, bill_mode, bill_to, hourly_rate, mileage_rate, period_start, period_end, vendor_number) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$trackId, 'PENDING', $sums['h'], $hoursAmt, $sums['m'], $milesAmt, $expAmt, round($hoursAmt + $milesAmt + $expAmt, 2), $userId,
                $private ? '' : $track['auth_number'], $private ? 'Private pay' : $track['funding_agency'], $private ? 'private' : 'vr', $billTo, $track['hourly_rate'], $track['mileage_rate'],
                $dates ? min($dates) : null, $dates ? max($dates) : null,
                // The vendor number this agency knows you by (4.1.0), kept with the invoice.
                ($vn = $private ? billing_settings()['vendor_number'] : agency_vendor_number((string)$track['funding_agency'])) !== '' ? $vn : null]);
        $invId = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE invoices SET invoice_number = ? WHERE id = ?')
            ->execute(['INV-' . date('Ym') . '-' . str_pad((string)$invId, 4, '0', STR_PAD_LEFT), $invId]);
        $pdo->prepare('UPDATE work_logs SET is_billed = 1, invoice_id = ? WHERE track_id = ? AND is_billed = 0 AND work_date <= ?')
            ->execute([$invId, $trackId, $today]);
        $pdo->prepare('UPDATE track_expenses SET is_billed = 1, invoice_id = ? WHERE track_id = ? AND is_billed = 0 AND expense_date <= ?')
            ->execute([$invId, $trackId, $today]);
        $pdo->commit();
        return $invId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

const DOC_CATEGORIES = ['Authorization','IPE','Release','Report','Resource','Other'];
const SESSION_STATUSES = ['Scheduled','Completed','Cancelled','No Show'];
const CLIENT_STATUSES = ['Pending Assessment','Waitlist','Active Training','On Hold','Closed - Rehabilitated','Closed - Other'];
const NOTE_TYPES = ['Case Note','Phone Call','Progress Report','Monthly Summary','Intake','Addendum'];
// A client's accessible-format and contact preferences (client form and the app).
const A11Y_FORMATS = ['Standard print', 'Large print', 'Plain text', 'Braille-ready (BRF)', 'Audio', 'Accessible PDF'];
const A11Y_CONTACTS = ['No preference', 'Email', 'Phone', 'Client portal', 'Postal mail'];

/** Normalize a scored-assessment total to 0–100% across any scale (incl. negative
 * minimums like a -3..+3 impact scale), so trends compare fairly between
 * instruments. Returns 0 when the scale has no range. */
function scored_pct(int $total, int $itemCount, int $scaleMin, int $scaleMax): float {
    $lo = $itemCount * $scaleMin;
    $hi = $itemCount * $scaleMax;
    if ($hi <= $lo) return 0.0;
    return round(($total - $lo) / ($hi - $lo) * 100, 1);
}

/** The option map (value => label) for an instrument's rating scale. Falls back
 * to the legacy 0–4 labels when the instrument uses that scale with no custom
 * labels; otherwise builds numeric labels, overlaid with any scale_labels. */
function instrument_scale(array $inst): array {
    $min = (int)($inst['scale_min'] ?? 0);
    $max = (int)($inst['scale_max'] ?? 4);
    if ($max <= $min) { $min = 0; $max = 4; }
    $labels = [];
    if (!empty($inst['scale_labels'])) {
        foreach (explode(';', (string)$inst['scale_labels']) as $pair) {
            $p = explode('=', $pair, 2);
            if (count($p) === 2) $labels[(int)trim($p[0])] = trim($p[1]);
        }
    }
    if ($min === 0 && $max === 4 && !$labels && function_exists('cms_list')) return cms_list('score_labels');
    $opts = [];
    for ($v = $min; $v <= $max; $v++) $opts[$v] = $labels[$v] ?? (string)$v;
    // Gloss the endpoints when the instrument gave no labels, so screen-reader
    // users hear what the lowest/highest rating means, not just a bare number.
    if (!isset($labels[$min])) $opts[$min] .= ' (lowest)';
    if (!isset($labels[$max])) $opts[$max] .= ' (highest)';
    return $opts;
}

// Legacy default rating labels (0–4), used when an instrument carries no scale.
const SCORE_LABELS_DEFAULT = [0 => '0 — Unable', 1 => '1 — Maximal assistance', 2 => '2 — Moderate assistance', 3 => '3 — Minimal assistance / prompts', 4 => '4 — Independent'];

// Structured case-note formats. Each has exactly four sections, stored in the
// four note_section columns in order. 'free' = plain narrative (no sections).
const NOTE_FORMATS = [
    'free' => [],
    'BIRP' => ['Behavior', 'Intervention', 'Response', 'Plan'],
    'PAIP' => ['Purpose', 'Assessment', 'Intervention', 'Plan'],
    'SOAP' => ['Subjective', 'Objective', 'Assessment', 'Plan'],
];
const REFERRAL_NOTE_TYPES = ['Initial Intake','Tech Assessment Request','Rehab Technology','Rehab Teaching Request','Counseling Request','Pre-ETS Request','Assistive Technology Training Request','Low Vision Device Request','Screen Reader Training Request','Magnification Training Request','Braille Training Request','Independent Living Skills Request','Workplace Assessment Request','Device Trial / Loan Request','Device Setup Request','Device Repair / Support Request','Device Funding Assistance Request','Plan Amendment','Other'];
const TECH_TYPES = ['Screen Reader','Magnification','Braille Display','Speech-to-Text','Independent Living Skills','Braille Literacy','Low Vision Devices','Rehabilitation Technology','Other'];
const SERVICE_TYPES = ['Assistive Technology','Rehab Teaching','Counseling','Pre-ETS','Other'];
const CLIENT_TYPES = ['VR','Pre-ETS'];
// Full RSA-911 case service taxonomy (PD-19-03), grouped as RSA groups them,
// plus the five required pre-employment transition services under
// Section 113 of the Rehabilitation Act / 34 CFR 361.48(a).
const RSA_CATEGORY_GROUPS = [
    'Career Services' => [
        'Assessment',
        'Diagnosis and Treatment of Impairments',
        'VR Counseling and Guidance',
        'Job Search Assistance',
        'Job Placement Assistance',
        'Short-Term Job Supports',
        'Supported Employment Services',
        'Customized Employment Services',
        'Information and Referral Services',
        'Benefits Counseling',
        'Extended Services',
    ],
    'Training Services' => [
        'Disability-Related Skills Training',
        'Job Readiness Training',
        'Occupational or Vocational Training',
        'On-the-Job Training',
        'Registered Apprenticeship Training',
        'Basic Academic Remedial or Literacy Training',
        'Graduate College or University Training',
        'Four-Year College or University Training',
        'Junior or Community College Training',
        'Customized Training',
        'Miscellaneous Training',
    ],
    'Pre-Employment Transition Services (§113)' => [
        'Job Exploration Counseling (Pre-ETS)',
        'Work-Based Learning Experiences (Pre-ETS)',
        'Counseling on Postsecondary Opportunities (Pre-ETS)',
        'Workplace Readiness Training (Pre-ETS)',
        'Instruction in Self-Advocacy (Pre-ETS)',
    ],
    'Other Services' => [
        'Rehabilitation Technology',
        'Personal Assistance Services',
        'Transportation',
        'Maintenance',
        'Reader Services',
        'Interpreter Services',
        'Technical Assistance Services',
        'Other Services',
    ],
];

/** Flat list of every RSA category (validation). */
function rsa_all_categories(): array {
    static $all = null;
    if ($all === null) $all = array_merge(...array_values(RSA_CATEGORY_GROUPS));
    return $all;
}

/** Legacy flat constant kept for existing call sites. */
const RSA_CATEGORIES = [
    'Assessment',
    'VR Counseling and Guidance',
    'Rehabilitation Technology',
    'Disability-Related Skills Training',
    'Job Readiness Training',
    'Benefits Counseling',
    'Information and Referral Services',
    'Job Exploration Counseling (Pre-ETS)',
    'Work-Based Learning Experiences (Pre-ETS)',
    'Counseling on Postsecondary Opportunities (Pre-ETS)',
    'Workplace Readiness Training (Pre-ETS)',
    'Instruction in Self-Advocacy (Pre-ETS)',
    'Other Services',
];

/** Default RSA category for a service type. */
function rsa_default_for(string $serviceType): string {
    return match ($serviceType) {
        'Counseling' => 'VR Counseling and Guidance',
        'Rehab Teaching' => 'Disability-Related Skills Training',
        'Assistive Technology' => 'Rehabilitation Technology',
        'Pre-ETS' => 'Job Exploration Counseling (Pre-ETS)',
        default => 'Other Services',
    };
}

/** <optgroup>-structured options for the full RSA taxonomy. */
function rsa_grouped_options(?string $selected): string {
    $out = '';
    foreach (RSA_CATEGORY_GROUPS as $group => $cats) {
        $out .= '<optgroup label="' . h($group) . '">';
        foreach ($cats as $c) {
            $sel = $c === $selected ? ' selected' : '';
            $out .= '<option value="' . h($c) . '"' . $sel . '>' . h($c) . '</option>';
        }
        $out .= '</optgroup>';
    }
    return $out;
}

/* ---------- Service bundles (billing labels grouping RSA categories) ---------- */

/** Active bundles applicable to a client type ('VR' or 'Pre-ETS'). */
function bundles_for(string $clientType): array {
    $s = db()->prepare("SELECT * FROM service_bundles WHERE active = 1 AND (client_type = ? OR client_type = 'Any') ORDER BY name");
    $s->execute([$clientType]);
    return $s->fetchAll();
}

function bundle(?int $id): ?array {
    if (!$id) return null;
    $s = db()->prepare('SELECT * FROM service_bundles WHERE id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/** Categories a bundle covers, as a list. */
function bundle_categories(array $bundle): array {
    return array_values(array_filter(array_map('trim', explode(';', $bundle['categories']))));
}

/**
 * The billing/program label for a track: its bundle name when bundled,
 * else its single RSA category.
 */
function track_program_label(array $track): string {
    if (!empty($track['bundle_id']) && ($b = bundle((int)$track['bundle_id']))) return $b['name'];
    return $track['rsa_category'] ?? rsa_default_for($track['service_type'] ?? 'Assistive Technology');
}

/**
 * Why work dated $workDate (YYYY-MM-DD) should not be billed under this track's
 * authorization without a person confirming it, as one plain sentence; null when
 * nothing is wrong. $track is a training_tracks row (status, start_date,
 * expiration_date). It never refuses by itself: track.php asks for a "Log it
 * anyway" tick, the app API answers 422 until authorization_ack is sent, the
 * voice assistant reads it back before "Say yes to save", and session completion
 * (auto_log_session()) logs the hours and adds the sentence to its message.
 */
function work_authorization_issue(array $track, string $workDate): ?string {
    $exp = (string)($track['expiration_date'] ?? '');
    if ($exp !== '' && $workDate > substr($exp, 0, 10)) return 'This authorization expired on ' . fmt_date_words($exp) . '.';
    $start = (string)($track['start_date'] ?? '');
    if ($start !== '' && $workDate < substr($start, 0, 10)) return 'This authorization does not start until ' . fmt_date_words($start) . '.';
    $status = (string)($track['status'] ?? 'Active');
    if ($status !== 'Active') return 'This training track is ' . $status . '.';
    return null;
}

/**
 * Insert an auto-generated work log (session completion): stamps the track's
 * service type and its default RSA category. Returns the new log id.
 * A track with no hourly rate, or a session dated after today, is refused
 * (DomainException) rather than snapshotting a $0.00 rate onto billable work or
 * logging hours for a session that has not happened; callers run this inside
 * their claim transaction, so the refusal leaves the session open.
 * The rate is read under the track's row lock (track_edit.php re-prices unbilled
 * work under that lock), so a rate corrected at the same moment either applies
 * here or re-prices this log, never neither.
 * Since 3.0.34 a session outside the track's authorization (its dates, hours or
 * dollars: work_authorization_block()) is refused with that sentence, like a track
 * with no rate; $authIssue is always null (kept for the callers' signatures). A
 * no-charge track logs its hours at $0.
 */
function auto_log_session(int $trackId, string $date, float $hours, string $description, int $userId, ?string &$authIssue = null, float $mileage = 0.0): int {
    $authIssue = null;
    $year = (int)substr($date, 0, 4);
    if ($year < 2000 || $year > (int)date('Y') + 5) {
        throw new DomainException('The session date must have a year from 2000 to ' . ((int)date('Y') + 5) . '.');
    }
    if ($date > date('Y-m-d')) {
        throw new DomainException('This session is dated ' . fmt_date_words($date) . ', which is in the future. Hours are logged only once a session has taken place.');
    }
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $t = $pdo->prepare('SELECT * FROM training_tracks WHERE id = ? FOR UPDATE');
        $t->execute([$trackId]);
        $track = $t->fetch() ?: [];
        if ($track && track_needs_rate($track) && (float)$track['hourly_rate'] <= 0) {
            throw new DomainException('This track has no hourly rate. Ask an administrator to set the rate on the track before logging hours.');
        }
        // Outside the authorization's dates, hours or dollars: refused until an amendment
        // is recorded (owner decision, 3.0.34). The session stays Scheduled.
        if ($track && ($block = work_authorization_block($track, $date, $hours,
                round($hours * (float)$track['hourly_rate'], 2) + round(max(0.0, min(1000.0, $mileage)) * (float)$track['mileage_rate'], 2))) !== null) {
            throw new DomainException($block);
        }
        $cats = $track ? track_visit_categories($track) : [];
        $pdo->prepare('INSERT INTO work_logs (track_id, work_date, service_type, rsa_category, hours, mileage, description, created_by, hourly_rate, mileage_rate) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$trackId, $date, $track['service_type'] ?? null, $cats[0] ?? null, $hours, max(0.0, min(1000.0, $mileage)), $description, $userId,
                $track['hourly_rate'] ?? null, $track['mileage_rate'] ?? null]);
        $logId = (int)$pdo->lastInsertId();
        if ($own) $pdo->commit();
        $authIssue = null;
        return $logId;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * RSA categories offered when logging a visit on a track: the bundle's
 * categories when bundled, otherwise the track's single category.
 */
function track_visit_categories(array $track): array {
    if (!empty($track['bundle_id']) && ($b = bundle((int)$track['bundle_id']))) return bundle_categories($b);
    $single = $track['rsa_category'] ?? rsa_default_for($track['service_type'] ?? 'Assistive Technology');
    return [$single];
}
const GOAL_STATUSES = ['Not Started','In Progress','Achieved'];
const TRACK_STATUSES = ['Active','Completed','Cancelled'];

// Billing rules shared by every page, the API and voice (3.0.34).
require_once __DIR__ . '/billing.php';
// Referral outcomes and case closure (3.0.35).
require_once __DIR__ . '/case_outcomes.php';
// Note versions and the 30-day lock, adult releases of information, vendor agreements (3.0.36).
require_once __DIR__ . '/records_privacy.php';
// Portal links that renew, message and request notices (3.0.40).
require_once __DIR__ . '/client_notices.php';
// My devices in the client portal and loan reminders (3.0.42).
require_once __DIR__ . '/portal_devices.php';
// Moving sessions, cancelling a series or a group (3.0.43).
require_once __DIR__ . '/session_changes.php';
// Group sessions: booking and attendance, shared by the Schedule page and the apps (4.35.0).
require_once __DIR__ . '/session_group.php';
// Tech assessment checks shared by the client page, the intake and the apps (4.35.0).
require_once __DIR__ . '/tech_assessments.php';
// Client fields read alike by the client form and the apps (4.35.0).
require_once __DIR__ . '/client_fields.php';
// The client list's filters, shared by the Clients page and the apps (4.35.0).
require_once __DIR__ . '/client_list.php';
// Amendment requests followed to their reply (3.0.44).
require_once __DIR__ . '/amendments.php';
// Correcting logged work, and each person's week (3.0.46).
require_once __DIR__ . '/work_logs.php';
// AI drafting help for every report (3.0.47).
require_once __DIR__ . '/report_ai.php';
// After closure: follow-up checks, phone surveys, outcome measures (3.0.47).
require_once __DIR__ . '/outcome_followups.php';
// Authorization emails read into new tracks (3.0.48).
require_once __DIR__ . '/authorization_email.php';
// Management reports and data quality (3.0.49).
require_once __DIR__ . '/reports_extra.php';
// Spreadsheet downloads of the everyday lists (3.0.50).
require_once __DIR__ . '/list_exports.php';
// A client's timeline (3.0.50).
require_once __DIR__ . '/client_timeline.php';
// Portal history, report copies, practice feedback and letters (3.0.51).
require_once __DIR__ . '/portal_history.php';
// Times offered on a portal request (3.0.52).
require_once __DIR__ . '/request_offers.php';
// Running the system safely: mail log, backup check, Graph secret expiry (3.0.53).
require_once __DIR__ . '/ops.php';
// Settings changed on screen, and safe upgrades (3.0.54). Applied last, once everything is loaded.
require_once __DIR__ . '/settings_admin.php';
config_overrides_apply();
// Staff accounts: invitations, renewals, departures (3.0.55).
require_once __DIR__ . '/staff_accounts.php';
// Voice without the AI service, and more voice commands (4.0.0).
require_once __DIR__ . '/voice_more.php';
// The iPhone app's 4.0.0 actions (api.php only uses them).
require_once __DIR__ . '/api_more.php';
require_once __DIR__ . '/api_425.php';
require_once __DIR__ . '/api_435.php'; // the apps' 4.35.0 actions (field casework)
// The dashboard's Today and My tasks, alerts read and unread, the conversation list, device
// follow-ups and the Compliance page's data, each shared by its page and the apps (4.36.0).
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/alerts.php';
require_once __DIR__ . '/messages_list.php';
require_once __DIR__ . '/device_followups.php';
require_once __DIR__ . '/compliance_data.php';
require_once __DIR__ . '/api_436.php'; // the apps' 4.36.0 actions (daily workspace and safety)
// The page logic 4.37.0 shares with the apps: equipment status and new items, the AT recommendation
// engine, the formal evaluation report, the client page's AI drafts, the progress review's recording,
// the knowledge base's search, Pre-ETS cohorts and remediation. Then the apps' 4.37.0 actions.
require_once __DIR__ . '/equipment_status.php';
require_once __DIR__ . '/recommend.php';
require_once __DIR__ . '/eval_report.php';
require_once __DIR__ . '/client_ai.php';
require_once __DIR__ . '/progress_ai.php';
require_once __DIR__ . '/kb_search.php';
require_once __DIR__ . '/programs.php';
require_once __DIR__ . '/remediate.php';
require_once __DIR__ . '/api_437.php'; // the apps' 4.37.0 actions (services, equipment and reports)
// 4.38.0: helpers moved from their pages so the apps share them (the invoice document, the counselor
// portal link, contracts, accommodation bookings, utilization), then the apps' 4.38.0 actions.
require_once __DIR__ . '/invoice_document.php';
require_once __DIR__ . '/counselor_portal.php';
require_once __DIR__ . '/contracts.php';
require_once __DIR__ . '/bookings.php';
require_once __DIR__ . '/utilization.php';
require_once __DIR__ . '/api_438.php'; // the apps' 4.38.0 actions (billing and administration)
// Practice quizzes delivered in the client portal (4.45.0), and the apps' actions for them.
require_once __DIR__ . '/client_quizzes.php';
require_once __DIR__ . '/api_445.php';
// The apps' 4.49.0 actions (the audit of 2026-12-31: daily casework only the website could do).
require_once __DIR__ . '/api_449.php';
// Session recordings made in the iPhone app and turned into case notes (4.40.0).
require_once __DIR__ . '/recordings.php';
// What a session also changes, drafted with its note: goal progress, follow-up tasks, hours (4.46.0).
require_once __DIR__ . '/session_updates.php';
// Recording on the website (4.47.0): the speech files its browser recorder needs, and its server side.
require_once __DIR__ . '/speech_files.php';
require_once __DIR__ . '/recording_web.php';
// Funding agencies in other states, client time zones (4.1.0).
require_once __DIR__ . '/agencies.php';
// Pricing rules set on screen (4.2.0).
require_once __DIR__ . '/pricing.php';
// Public wording set on screen (4.3.0).
require_once __DIR__ . '/wording.php';
// Lists and time limits set on screen (4.4.0).
require_once __DIR__ . '/lists.php';
// The custom report builder (4.7.0).
require_once __DIR__ . '/custom_reports.php';
// Booking several sessions at once (4.9.0).
require_once __DIR__ . '/session_plan.php';
// Each staff member's Zoom and Microsoft (Teams) connection (4.10.0).
require_once __DIR__ . '/meetings.php';
// The three kinds of calendar a staff member's sessions can go to (4.33.0), and the sync that drives them (4.20.0).
require_once __DIR__ . '/calendar_kinds.php';
require_once __DIR__ . '/calendar_sync.php';
require_once __DIR__ . '/self_booking.php';
require_once __DIR__ . '/at_act.php';
require_once __DIR__ . '/qbo.php';
require_once __DIR__ . '/offices.php';
require_once __DIR__ . '/vr_portal.php';
require_once __DIR__ . '/signatures.php';
require_once __DIR__ . '/virus_scan.php';
require_once __DIR__ . '/file_exchange.php';
require_once __DIR__ . '/custom_fields.php';
require_once __DIR__ . '/referral_deadlines.php';
// Agreements staff read and sign themselves (4.15.0).
require_once __DIR__ . '/staff_agreements.php';
// Staff training with a quiz, and holding back client records until it is done (4.16.0).
require_once __DIR__ . '/staff_training.php';
// Staff credentials with expiry dates (4.16.0).
require_once __DIR__ . '/staff_credentials.php';
// Text messages: reminders, replies, two-way messages, staff alerts (4.17.0).
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/session_notes.php'; // Case notes for completed sessions (4.31.0).
