<?php
declare(strict_types=1);
require_once __DIR__ . '/at_services.php';
require_once __DIR__ . '/workflows.php'; // workflows_ready()
require_once __DIR__ . '/tasks.php'; // task_visibility_sql()

/** Complete structured case data. Caller must authorize access to this client first.
 *  $user is the person exporting (the signed-in user when null): incidents, tasks and
 *  the texting log go only as far as they could see them in the app (4.27.0). */
function client_export_records(PDO $pdo, int $clientId, ?array $user = null): array {
    $user ??= (function_exists('current_user') ? current_user() : null) ?? [];
    $uid = (int)($user['id'] ?? 0);
    $client = $pdo->prepare('SELECT * FROM clients WHERE id = ?');
    $client->execute([$clientId]);
    $row = $client->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new DomainException('Client not found.');
    $result = ['client' => $row];
    // Procurement records (device requests and their vendor quotes) and the
    // referral queue's rows go only to staff who could open them in the app,
    // as invoices and AT records do below.
    $tables = CLIENT_EXPORT_TABLES;
    if (can('procurement')) $tables[] = 'device_requests';
    else $result['device_requests_not_included'] = 'Device requests and their vendor quotes are not in this export: they need procurement access, which this account does not have.';
    if (can('referrals')) $tables[] = 'referrals';
    else $result['referrals_not_included'] = 'Referral records are not in this export: they need referral access, which this account does not have. The intake note made from each referral is included with the client notes.';
    // Incident reports as the Incidents page shows them: an administrator sees all; others
    // those they reported, or all of a client on their own caseload (4.27.0).
    $limits = [];
    if (!can('admin')) {
        $limits['incidents'] = $row['assigned_to'] !== null && (int)$row['assigned_to'] === $uid ? ['', []] : [' AND reported_by = ?', [$uid]];
    }
    // Tasks as the Tasks page shows them (task_visibility_sql()); the texting log is for administrators only.
    $taskParams = [];
    $taskWhere = task_visibility_sql(['id' => $uid] + $user, $taskParams);
    if ($taskWhere !== '1=1') $limits['tasks'] = [' AND EXISTS (SELECT 1 FROM tasks t WHERE t.id = tasks.id AND ' . $taskWhere . ')', $taskParams];
    if (!can('admin')) {
        $tables = array_values(array_diff($tables, ['sms_log']));
        $result['sms_log_not_included'] = 'The texting log is not in this export: it is for administrators only.';
    }
    foreach ($tables as $table) {
        [$extraWhere, $extraParams] = $limits[$table] ?? ['', []];
        $query = $pdo->prepare("SELECT * FROM `$table` WHERE client_id = ?$extraWhere ORDER BY id");
        $query->execute([$clientId, ...$extraParams]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        // Export records, never reusable access links or replay keys.
        foreach ($rows as &$record) unset($record['token'], $record['token_hash'], $record['idem_key']);
        unset($record);
        $result[$table] = $rows;
        if (isset($limits[$table])) {
            $all = $pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE client_id = ?");
            $all->execute([$clientId]);
            if (($left = (int)$all->fetchColumn() - count($rows)) > 0) {
                $result[$table . '_not_included'] = $table === 'incidents'
                    ? $left . ' incident report(s) about this client are not in this export: they were reported by someone else, and the client is not on your caseload. An administrator can export them.'
                    : $left . ' task(s) for this client are not in this export: they are assigned to other staff. An administrator can export them.';
            }
        }
    }
    // Invoices are billing records, shown in the app only with billing access.
    $trackTables = ['smart_goals', 'work_logs', 'track_expenses', 'homework', 'auth_amendments'];
    if (can('billing')) $trackTables[] = 'invoices';
    else $result['invoices_not_included'] = 'Invoices are not in this export: they need billing access, which this account does not have.';
    foreach ($trackTables as $table) {
        $query = $pdo->prepare("SELECT r.* FROM `$table` r JOIN training_tracks t ON t.id = r.track_id WHERE t.client_id = ? ORDER BY r.id");
        $query->execute([$clientId]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$record) unset($record['idem_key']);
        unset($record);
        $result[$table] = $rows;
    }
    $extra = [
        'goal_progress' => 'SELECT r.* FROM goal_progress r JOIN smart_goals g ON g.id=r.goal_id JOIN training_tracks t ON t.id=g.track_id WHERE t.client_id=? ORDER BY r.id',
        'client_scored_assessment_items' => 'SELECT r.*, i.label FROM client_scored_assessment_items r JOIN client_scored_assessments a ON a.id=r.scored_id JOIN assessment_instrument_items i ON i.id=r.item_id WHERE a.client_id=? ORDER BY r.id',
        'cohort_sessions' => 'SELECT DISTINCT s.id, s.cohort_id, s.session_date, s.activity, s.topic, s.duration_min FROM cohort_sessions s JOIN cohort_attendance a ON a.session_id=s.id WHERE a.client_id=? ORDER BY s.id',
    ];
    if (can('procurement')) $extra['device_request_quotes'] = 'SELECT r.* FROM device_request_quotes r JOIN device_requests d ON d.id=r.request_id WHERE d.client_id=? ORDER BY r.id';
    // Practice quizzes (4.45.0, mig_4.45.0): each quiz, its questions and the client's attempts.
    if (function_exists('quiz_ready') && quiz_ready()) {
        $extra['client_quizzes'] = 'SELECT r.* FROM client_quizzes r JOIN training_tracks t ON t.id=r.track_id WHERE t.client_id=? ORDER BY r.id';
        $extra['client_quiz_questions'] = 'SELECT r.* FROM client_quiz_questions r JOIN client_quizzes q ON q.id=r.quiz_id JOIN training_tracks t ON t.id=q.track_id WHERE t.client_id=? ORDER BY r.quiz_id, r.sort, r.id';
        $extra['client_quiz_attempts'] = 'SELECT r.* FROM client_quiz_attempts r JOIN client_quizzes q ON q.id=r.quiz_id JOIN training_tracks t ON t.id=q.track_id WHERE t.client_id=? ORDER BY r.id';
    }
    // Tables from migration 3.0.16, checked first as the other workflow pages do.
    if (workflows_ready()) {
        $extra['homework_practice'] = 'SELECT r.id,r.homework_id,r.minutes,r.difficulty,r.notes,r.created_at FROM homework_practice r JOIN homework h ON h.id=r.homework_id JOIN training_tracks t ON t.id=h.track_id WHERE t.client_id=? ORDER BY r.id';
        $extra['documentation_reviews'] = 'SELECT r.* FROM documentation_reviews r JOIN client_notes n ON n.id=r.note_id WHERE n.client_id=? ORDER BY r.note_id';
        // The waitlist entry staff kept for a referral (availability, languages,
        // areas) stays with the converted referral: it is part of the record.
        if (can('referrals')) $extra['referral_waitlist'] = 'SELECT w.* FROM referral_waitlist w JOIN referrals r ON r.id=w.referral_id WHERE r.client_id=? ORDER BY w.referral_id';
    } else {
        $result['workflow_records_not_included'] = 'Homework practice reports, documentation reviews and referral waitlist entries are not in this export: this site has not applied migration 3.0.16 yet.';
    }
    // Session recordings the notes were drafted from (4.40.0): when, how long, in which app, by whom
    // and when everyone's agreement was confirmed. The audio and transcript were never on the server.
    if (recording_ready()) $extra['note_recordings'] = 'SELECT r.* FROM note_recordings r JOIN client_notes n ON n.id=r.note_id WHERE n.client_id=? ORDER BY r.note_id';
    foreach ($extra as $key => $sql) {
        $query = $pdo->prepare($sql); $query->execute([$clientId]);
        $result[$key] = $query->fetchAll(PDO::FETCH_ASSOC);
    }
    // Internal labor costs are administrative data, not part of a client case export.
    $q = $pdo->prepare("SELECT * FROM at_records WHERE client_id=? AND kind NOT IN ('cost','rate') ORDER BY id");
    $q->execute([$clientId]);
    // Each kind goes only to staff who could open it in the app (as at_services
    // does): authorization-to-payment ('funding') records need billing access.
    $catalog = at_catalog();
    $atRows = $q->fetchAll(PDO::FETCH_ASSOC);
    $result['at_services'] = array_values(array_filter($atRows,
        fn($r) => isset($catalog[$r['kind']]) && at_can((string)$catalog[$r['kind']]['perm'])));
    if (($omitted = count($atRows) - count($result['at_services'])) > 0) {
        $result['at_services_not_included'] = $omitted . ' assistive-technology service record(s) of a kind your account cannot open (for example authorization-to-payment records, which need billing access) are not in this export.';
    }
    foreach ($result['at_services'] as &$service) {
        unset($service['source_key']);
        $service['details'] = json_decode($service['details'], true);
    }
    unset($service);
    return $result;
}

// Exported for every account that can open the client. 'device_requests' and
// 'referrals' are added only with the procurement / referrals permission.
const CLIENT_EXPORT_TABLES = [
    'client_notes', 'training_tracks', 'tech_assessments', 'client_documents',
    'scheduled_sessions', 'equipment_loans', 'equipment_followups', 'messages',
    'incidents', 'consent_forms', 'surveys', 'report_acks', 'client_status_history',
    'tasks', 'client_scored_assessments', 'access_bookings',
    'client_competency', 'equipment_reservations',
    'portal_requests', 'worksite_assessments', 'cohort_members', 'cohort_attendance',
    'client_closures', 'client_note_revisions', 'client_releases', 'client_signatures', 'custom_values', 'amendment_requests', 'closure_followups', 'incoming_authorizations', 'sms_log',
];
