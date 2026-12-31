<?php
declare(strict_types=1);
// The apps' 4.49.0 actions (the audit of 2026-12-31, section 3.1): daily casework that only the
// website could do. Called from api.php for an action it does not handle; null means "not mine".
// Each action follows its website page and calls the function the page calls, so the permission,
// the caseload scope, the validation, the sentences and the audit entry are the website's:
//   closed_sessions, close_sessions_choices, close_sessions   schedule.php (inc/session_changes.php)
//   homework_practice, homework_feedback                      workflows.php?view=homework (inc/portal_history.php)
//   ai_homework_draft                                         track.php's "Draft homework from this note" (inc/ai.php)
//   doc_review_ack                                            workflows.php?view=review (inc/workflows.php)
//   add_referral                                              the staff referral of the voice command (inc/referral_request.php)
//   invoice_preview, generate_invoice                         track.php's Generate invoice (inc/billing.php)
//   portal_request_publish, portal_requests_close             portal_requests.php (inc/request_offers.php)
//   note_versions                                             client.php's "Earlier versions" (inc/records_privacy.php)
//   ai_quality, ai_quality_rate                               workflows.php?view=quality (inc/workflows.php)
//   work_log_signature                                        download.php?sig= (the track page's "Signed" link)
// add_referral and generate_invoice are in API_IDEM_ACTIONS. The paging helpers at the top are
// also used by api.php's own lists (work_logs, goal_progress, equipment_detail, cohort, referrals,
// incidents, device_requests), which take offset and limit since 4.49.0.

/** Each action's permission (merged into api.php's map). generate_invoice also needs client access, as track.php. */
const API_449_PERMS = [
    'closed_sessions' => 'schedule', 'close_sessions_choices' => 'schedule', 'close_sessions' => 'schedule',
    'homework_practice' => 'clients', 'homework_feedback' => 'clients', 'ai_homework_draft' => 'clients',
    'doc_review_ack' => 'clients', 'add_referral' => 'referrals',
    'invoice_preview' => 'clients', 'generate_invoice' => 'billing',
    'portal_request_publish' => 'clients', 'portal_requests_close' => 'clients',
    'note_versions' => 'clients', 'work_log_signature' => 'clients',
];

/** The actions that need only a sign-in, as the website's AI quality view. */
const API_449_OPEN = ['ai_quality', 'ai_quality_rate'];

/** The actions that only read (GET). */
const API_449_READS = ['closed_sessions', 'close_sessions_choices', 'homework_practice', 'invoice_preview', 'note_versions', 'ai_quality', 'work_log_signature'];

/** What a list that matches nothing says: the website's words with no filter, these with one. */
const API_449_NO_CLOSED = 'No closed sessions yet.';
const API_449_NO_CLOSED_MATCH = 'No closed sessions match.';

/**
 * offset and limit of a paged list (4.49.0), from the query string: offset is 0 or more (0 when
 * absent), limit is 1 to $max ($default when absent). [limit, offset], or the sentence that
 * refuses a value that is not such a number (never coerced to another one).
 */
function api_449_page_read(int $default, int $max): array|string {
    // -1: absent; null: not a whole number.
    $read = function (string $key): ?int {
        $v = $_GET[$key] ?? '';
        if ($v === '' || $v === null) return -1;
        return is_string($v) && preg_match('/^\d{1,9}$/D', trim($v)) ? (int)trim($v) : null;
    };
    $offset = $read('offset'); $limit = $read('limit');
    if ($offset === null) return 'Offset must be a whole number, 0 or more.';
    if ($limit === null || $limit === 0 || $limit > $max) return 'Limit must be a whole number from 1 to ' . $max . '.';
    return [$limit === -1 ? $default : $limit, max(0, $offset)];
}
/** The same for api.php's own lists: a bad value is refused there (422). */
function api_449_page(int $default, int $max = 200): array {
    $p = api_449_page_read($default, $max);
    if (is_string($p)) fail($p, 422);
    return $p;
}
/** What every paged list adds to its reply: its total, the page's size, where it starts, and whether rows remain after it. */
function api_449_paged(int $total, int $limit, int $offset, int $count): array {
    return ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'more' => $offset + $count < $total];
}

/** The time zones client_edit.php offers for a client (inc/agencies.php); '' is none picked. */
function api_449_time_zones(): array {
    $out = [['value' => '', 'label' => 'The state\'s usual zone, or the office\'s']];
    foreach (US_TIME_ZONES as $value => $label) $out[] = ['value' => (string)$value, 'label' => (string)$label];
    return $out;
}

/** One closed session, as schedule.php's row shows it. */
function api_449_session_row(array $s): array {
    $cz = client_zone($s);
    $pending = $s['status'] === 'Completed' && !empty($s['note_pending']);
    return ['id' => (int)$s['id'], 'start_at' => (string)$s['start_at'], 'end_at' => (string)$s['end_at'], 'status' => (string)$s['status'],
        'client_id' => (int)$s['client_id'], 'client' => (string)$s['client_name'],
        'user_id' => (int)$s['user_id'], 'instructor' => $s['staff_name'] !== null ? (string)$s['staff_name'] : null,
        'track_id' => $s['track_id'] !== null ? (int)$s['track_id'] : null, 'track_title' => $s['track_title'] !== null ? (string)$s['track_title'] : null,
        'location' => $s['location'] !== null && trim((string)$s['location']) !== '' ? (string)$s['location'] : null,
        'is_remote' => !empty($s['is_remote']), 'notes' => $s['notes'] !== null && $s['notes'] !== '' ? (string)$s['notes'] : null,
        'group_uid' => $s['group_uid'] !== null ? (string)$s['group_uid'] : null,
        'checked_in_at' => $s['checked_in_at'] ?? null,
        // The client's own clock when they live in another time zone, as the page's "Client's time".
        'client_time' => $cz !== null ? zone_date($cz, 'g:i A T', (int)strtotime((string)$s['start_at'])) : null,
        // Completed without its case note: the page's "Note not written yet", and "Write it now" with client access.
        'note_pending' => $pending, 'can_write_note' => $pending && can('clients'),
        'work_log_id' => $s['work_log_id'] !== null ? (int)$s['work_log_id'] : null];
}

/** One practice update, as workflows.php's Homework support card shows it. */
function api_449_practice_row(array $p): array {
    $fb = $p['staff_feedback'] !== null && $p['staff_feedback'] !== '' ? (string)$p['staff_feedback'] : null;
    return ['id' => (int)$p['id'], 'homework_id' => (int)$p['homework_id'], 'homework_title' => (string)$p['title'],
        'minutes' => (int)$p['minutes'], 'difficulty' => (string)$p['difficulty'], 'notes' => (string)$p['notes'], 'created_at' => (string)$p['created_at'],
        'line' => $p['minutes'] . ' minutes — ' . $p['difficulty'],
        'staff_feedback' => $fb, 'feedback_at' => $p['feedback_at'], 'feedback_by' => $fb !== null ? ($p['feedback_by_name'] ?? null) : null];
}

/** One AI request, as the AI quality view shows it. */
function api_449_usage_row(array $u): array {
    $outcome = $u['succeeded'] === null ? 'Unknown' : ((int)$u['succeeded'] ? 'Succeeded' : 'Failed');
    return ['id' => (int)$u['id'], 'feature' => (string)$u['feature'], 'created_at' => (string)$u['created_at'], 'outcome' => $outcome, 'cut_off' => !empty($u['truncated']),
        'title' => '#' . (int)$u['id'] . ' ' . $u['feature'] . ' — ' . $u['created_at'] . ' — ' . $outcome . (!empty($u['truncated']) ? ' (cut off)' : ''),
        'provider' => (string)($u['provider'] ?? ''), 'model' => (string)($u['model'] ?? ''), 'chars_in' => (int)$u['chars_in'], 'chars_out' => (int)$u['chars_out'],
        'detail' => ($u['provider'] ?? '') . ' / ' . ($u['model'] ?? '') . '; ' . (int)$u['chars_in'] . ' input characters, ' . (int)$u['chars_out'] . ' output characters.',
        'rating' => $u['rating'] ?? null, 'comment' => (string)($u['comment'] ?? '')];
}

/** Ids sent as a list or as "3,5,8": whole numbers, each once. */
function api_449_ids(mixed $v): array {
    if (is_string($v)) $v = explode(',', $v);
    if (!is_array($v)) return [];
    return array_values(array_unique(array_filter(array_map(fn($x) => api_437_id($x), $v))));
}

/** workflows_ready() with its file loaded (inc/workflows.php is loaded only where it is used). */
function api_449_workflows_ready(): bool {
    require_once __DIR__ . '/workflows.php';
    return workflows_ready();
}

function api_449(string $action, array $input, int $userId): ?array {
    $open = in_array($action, API_449_OPEN, true);
    if (!$open && !array_key_exists($action, API_449_PERMS)) return null;
    $denied = ['ok' => false, 'error' => 'Your account does not have access to that area. Ask an administrator if you need it.', 'status' => 403];
    if (!$open) {
        $perm = API_449_PERMS[$action];
        if (!can($perm)) {
            // Held back only until required agreements or training are done (4.16.0), as api.php says it.
            if (!empty($GLOBALS['ACCESS_HOLD']) && in_array($perm, (array)($GLOBALS['PERMS_BEFORE_HOLD'] ?? []), true)) {
                return ['ok' => false, 'error' => 'Client records open once you finish: ' . implode(', ', $GLOBALS['ACCESS_HOLD']) . '. Open My agreements and My training.', 'status' => 403];
            }
            return $denied;
        }
    }
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    if (!in_array($action, API_449_READS, true) && !$post) return ['ok' => false, 'error' => 'Use POST for changes.', 'status' => 405];
    $q = fn(string $k) => $input[$k] ?? $_GET[$k] ?? null;
    $id = fn(string $k): int => api_437_id($q($k));
    $text = fn(string $k): string => is_string($input[$k] ?? null) ? $input[$k] : '';
    $scopeUser = caseload_scoped() ? $userId : null;
    $workflowsOff = ['ok' => false, 'error' => 'Apply migration 3.0.16 to enable workflows.', 'status' => 503];

    switch ($action) {
        /* ---- Closed sessions: Completed, No Show or Cancelled, newest first (schedule.php) ---- */
        case 'closed_sessions': {
            $f = [];
            // A client: one the caller can open (their caseload when limited to it).
            if (($cid = $id('client_id')) > 0) { api_require_client($cid, $userId); $f['client'] = $cid; }
            // An office (the client's), only while the organisation uses offices, as the page's filter.
            $officeIn = $q('office_id');
            if ($officeIn !== null && $officeIn !== '' && $officeIn !== 0 && $officeIn !== '0') {
                if (!offices_on() || !office_get(api_437_id($officeIn))) return api_435_fields(['office_id' => 'Office: choose one from the list.']);
                $f['office'] = api_437_id($officeIn);
            }
            $status = $q('status');
            if ($status !== null && $status !== '') {
                if (!is_string($status) || !in_array($status, ['Completed', 'No Show', 'Cancelled'], true)) return api_435_fields(['status' => 'Status: choose Completed, No Show or Cancelled.']);
                $f['status'] = $status;
            }
            foreach (['from' => 'From', 'to' => 'To'] as $k => $label) {
                $raw = $q($k);
                if ($raw === null || $raw === '') continue;
                $d = valid_date($raw, 2000, (int)date('Y') + 5);
                if ($d === null) return api_435_fields([$k => $label . ' must be a valid date (YYYY-MM-DD).']);
                $f[$k] = $d;
            }
            if (isset($f['from'], $f['to']) && $f['from'] > $f['to']) return api_435_fields(['to' => 'To: choose a day on or after the From day.']);
            if (in_array($q('mine'), [true, 1, '1', 'true'], true)) $f['mine'] = $userId;
            $page = api_449_page_read(30, 100);
            if (is_string($page)) return ['ok' => false, 'error' => $page, 'status' => 422];
            [$limit, $offset] = $page;
            $rows = array_map('api_449_session_row', schedule_closed_sessions($scopeUser, $f, $limit, $offset));
            $total = schedule_closed_total($scopeUser, $f);
            return ['ok' => true, 'sessions' => $rows] + api_449_paged($total, $limit, $offset, count($rows)) + [
                'statuses' => ['Completed', 'No Show', 'Cancelled'],
                'offices' => offices_on() ? array_map(fn($o) => ['id' => (int)$o['id'], 'name' => (string)$o['name']], offices_all(true)) : [],
                'filtered' => $f !== [], 'empty_text' => $f !== [] ? API_449_NO_CLOSED_MATCH : API_449_NO_CLOSED];
        }

        /* ---- The ended sessions that can be recorded several at once (schedule.php's $bulkable) ---- */
        case 'close_sessions_choices': {
            $rows = array_map(fn($s) => ['id' => (int)$s['id'], 'client_id' => (int)$s['client_id'], 'client' => (string)$s['client_name'],
                'start_at' => (string)$s['start_at'], 'end_at' => (string)$s['end_at'],
                'label' => $s['client_name'] . ', ' . date('D M j, g:i A', (int)strtotime((string)$s['start_at']))], sessions_bulkable($scopeUser));
            // The page offers the form only when more than one session can be chosen.
            return ['ok' => true, 'sessions' => $rows, 'offered' => count($rows) > 1,
                'title' => 'Record several as no-show or cancelled', 'sessions_label' => 'Sessions', 'to_label' => 'Record them as',
                'to_choices' => [['value' => 'No Show', 'label' => 'No show'], ['value' => 'Cancelled', 'label' => 'Cancelled']], 'to_default' => 'No Show',
                'button' => 'Record the chosen sessions', 'confirm' => 'Record the chosen sessions? Each client\'s counselor is emailed about a no-show.'];
        }

        /* ---- Several ended sessions recorded as No Show or Cancelled at once (schedule.php's bulk_outcome) ---- */
        case 'close_sessions': {
            $to = $input['to'] ?? '';
            if (!is_string($to) || !in_array($to, ['No Show', 'Cancelled'], true)) return api_435_fields(['to' => 'Record them as: choose No show or Cancelled.']);
            $ids = api_449_ids($input['session_ids'] ?? null);
            if (!$ids) return api_435_fields(['session_ids' => 'Nothing was recorded: choose at least one session.']);
            // The page records the first 200 ticked and drops the rest unsaid; here more than 200 is refused, so none is lost unsaid.
            if (count($ids) > 200) return api_435_fields(['session_ids' => 'Choose 200 sessions or fewer at a time.']);
            $res = sessions_bulk_outcome($ids, $to, $userId, api_via_word() . ', several at once');
            // Each one skipped, with why. Its client and time are named only when the caller may see them.
            $skipped = [];
            foreach ($res['skipped'] as $sid => $why) {
                $name = 'Session #' . $sid;
                if ($why !== 'scope' && $why !== 'missing') {
                    $n = db()->prepare('SELECT c.name, s.start_at FROM scheduled_sessions s JOIN clients c ON c.id = s.client_id WHERE s.id = ?');
                    $n->execute([$sid]);
                    if ($row = $n->fetch()) $name = $row['name'] . ', ' . date('D M j, g:i A', (int)strtotime((string)$row['start_at']));
                }
                $skipped[] = ['id' => (int)$sid, 'name' => $name, 'why' => match ($why) {
                    'scope' => 'It is not on your caseload.',
                    'missing' => 'It is not an ended one-to-one session: it has not ended yet, it is a sitting of a group, or it no longer exists.',
                    'Session not found or already closed.', 'Session was already closed.' => 'Its outcome was already recorded.',
                    default => (string)$why,
                }];
            }
            $done = count($res['done']);
            $reply = ['recorded' => $done, 'recorded_ids' => $res['done'], 'to' => $res['to'], 'skipped' => $skipped,
                'message' => $done ? sessions_bulk_message($done, count($skipped), $res['to']) : 'Nothing was recorded: ' . count($skipped) . ' could not be (already recorded, or not on your caseload).'];
            if (!$done) return ['ok' => false, 'error' => $reply['message'], 'status' => 409] + $reply;
            return ['ok' => true] + $reply;
        }

        /* ---- A client's practice updates from the portal, with staff feedback (workflows.php?view=homework) ---- */
        case 'homework_practice': {
            if (!api_449_workflows_ready()) return $workflowsOff;
            $homeworkId = $id('homework_id'); $clientId = $id('client_id');
            $homeworkTitle = null;
            if ($homeworkId > 0) {
                $h = db()->prepare('SELECT h.title, t.client_id FROM homework h JOIN training_tracks t ON t.id = h.track_id WHERE h.id = ?');
                $h->execute([$homeworkId]);
                $hw = $h->fetch();
                if (!$hw) return ['ok' => false, 'error' => 'Homework not found.', 'status' => 404];
                $clientId = (int)$hw['client_id']; $homeworkTitle = (string)$hw['title'];
            } elseif ($clientId <= 0) {
                return ['ok' => false, 'error' => 'Give a client or a homework assignment.', 'status' => 422];
            }
            api_require_client($clientId, $userId);
            $page = api_449_page_read(100, 100);
            if (is_string($page)) return ['ok' => false, 'error' => $page, 'status' => 422];
            [$limit, $offset] = $page;
            $rows = array_map('api_449_practice_row', homework_practice_updates($clientId, $limit, $offset, $homeworkId));
            $cn = db()->prepare('SELECT name FROM clients WHERE id = ?');
            $cn->execute([$clientId]);
            return ['ok' => true, 'client_id' => $clientId, 'client_name' => (string)$cn->fetchColumn(), 'homework_id' => $homeworkId > 0 ? $homeworkId : null, 'homework_title' => $homeworkTitle,
                'updates' => $rows] + api_449_paged(homework_practice_total($clientId, $homeworkId), $limit, $offset, count($rows)) + [
                'note' => 'Client reports do not mark homework complete.', 'empty_text' => 'No practice updates for this client yet.',
                'feedback_label' => 'Feedback for the client', 'feedback_max' => 2000];
        }

        /* ---- Feedback on one practice update, shown to the client in their portal ---- */
        case 'homework_feedback': {
            if (!api_449_workflows_ready()) return $workflowsOff;
            $pid = api_437_id($input['practice_id'] ?? null);
            $why = practice_feedback_save($pid, $text('feedback'), $userId, api_via_suffix());
            if ($why !== null) {
                return match ($why) {
                    'That practice update no longer exists.' => ['ok' => false, 'error' => $why, 'status' => 404],
                    'That client is not on your caseload.' => ['ok' => false, 'error' => $why, 'status' => 403],
                    default => api_435_fields(['feedback' => $why]),
                };
            }
            $r = db()->prepare('SELECT p.*,h.title,h.id AS homework_id,fu.name AS feedback_by_name FROM homework_practice p JOIN homework h ON h.id=p.homework_id LEFT JOIN users fu ON fu.id=p.feedback_by WHERE p.id=?');
            $r->execute([$pid]);
            return ['ok' => true, 'id' => $pid, 'message' => 'Feedback saved. The client sees it in their portal.', 'update' => api_449_practice_row($r->fetch())];
        }

        /* ---- AI: homework drafted from one of a track's notes; nothing is saved (track.php) ---- */
        case 'ai_homework_draft': {
            $trackId = api_437_id($input['track_id'] ?? null);
            api_require_track($trackId, $userId);
            $t = db()->prepare('SELECT t.*, c.name AS client_name FROM training_tracks t JOIN clients c ON c.id = t.client_id WHERE t.id = ?');
            $t->execute([$trackId]);
            $track = $t->fetch();
            // The note must be on this track.
            $dn = db()->prepare('SELECT * FROM client_notes WHERE id = ? AND track_id = ?');
            $dn->execute([api_437_id($input['note_id'] ?? null), $trackId]);
            $note = $dn->fetch();
            if (!$note) return ['ok' => false, 'error' => 'That note is not on this track or no longer exists, so no homework was drafted.', 'status' => 404];
            if (!function_exists('homework_draft_from_note') || !ai_feature_enabled('homework_draft')) {
                return ['ok' => false, 'error' => 'Drafting homework from a note is turned off. An administrator can enable it under AI assistant settings.', 'status' => 400];
            }
            $d = homework_draft_from_note($note, $track, $userId, api_via_suffix());
            if (!$d['ok']) return ['ok' => false, 'error' => api_ai_error((string)$d['error']), 'status' => 400];
            // As the page fills its Assign homework form: the practice time goes under the steps, and the due date is counted from today.
            $instr = api_ai_plain((string)$d['instructions']);
            if ($d['minutes'] > 0) $instr .= ($instr !== '' ? "\n\n" : '') . 'Practice time: about ' . $d['minutes'] . ' minutes a day.';
            return ['ok' => true, 'track_id' => $trackId, 'note_id' => (int)$note['id'], 'title' => (string)$d['title'], 'instructions' => $instr,
                'minutes' => (int)$d['minutes'], 'due_days' => (int)$d['due_days'], 'due_date' => $d['due_days'] > 0 ? date('Y-m-d', (int)strtotime('+' . (int)$d['due_days'] . ' days')) : null,
                'usage_id' => (int)$d['usage_id'],
                // He or she left in the draft after one more try (inc/ai.php): said to staff, as the track page says it.
                'warning' => ($d['gender_warning'] ?? null) ?: null,
                'message' => 'Draft from the note "' . $note['subject'] . '": review and change it before assigning.'
                    . ($d['due_days'] > 0 ? ' The AI suggests it is due in ' . (int)$d['due_days'] . ' day' . ($d['due_days'] === 1 ? '' : 's') . '.' : '') . ' Nothing is saved until you choose Assign.'];
        }

        /* ---- Documentation review: why a flagged note is acceptable (workflows.php?view=review) ---- */
        case 'doc_review_ack': {
            if (!api_449_workflows_ready()) return $workflowsOff;
            $noteId = api_437_id($input['note_id'] ?? null);
            try {
                $name = workflow_acknowledge_note($noteId, $userId, $text('fingerprint'), $text('rationale'), api_via_suffix());
            } catch (DomainException $e) {
                $m = $e->getMessage();
                if (str_starts_with($m, 'Explain why')) return api_435_fields(['rationale' => $m]);
                if (str_starts_with($m, 'This note was edited')) return ['ok' => false, 'error' => $m, 'stale' => true, 'status' => 409];
                return ['ok' => false, 'error' => $m, 'status' => $m === 'Client access is required.' ? 403 : 404];
            }
            return ['ok' => true, 'note_id' => $noteId, 'message' => 'Review recorded for ' . $name . '. Editing the note will reopen any remaining flags.'];
        }

        /* ---- A referral entered by a staff member: a name and a reason, as the voice command's ---- */
        case 'add_referral': {
            $name = trim($text('name')); $reason = trim($text('reason'));
            $errs = [];
            if ($name === '') $errs['name'] = 'Who is the referral for?';
            elseif (mb_strlen($name) > 120) $errs['name'] = 'Name is too long (maximum 120 characters).';
            if (mb_strlen($reason) > 255) $errs['reason'] = 'Reason is too long (maximum 255 characters).';
            if ($errs) return api_435_fields($errs);
            [$rid, $tasked] = referral_staff_add($name, $reason, $userId, 'app', api_via_tag());
            // The referral is saved either way; a contact task that did not save is said, so the follow-up is not lost.
            return ['ok' => true, 'id' => $rid, 'task_created' => $tasked,
                'message' => 'Referral created for ' . $name . '.' . ($tasked ? '' : ' Its task to contact them within 3 business days could not be created, so add that task yourself.')];
        }

        /* ---- What Generate invoice would bill on a track, and whether it is offered (track.php) ---- */
        case 'invoice_preview': {
            $trackId = $id('track_id');
            api_require_track($trackId, $userId);
            $t = db()->prepare('SELECT t.*, c.name AS client_name FROM training_tracks t JOIN clients c ON c.id = t.client_id WHERE t.id = ?');
            $t->execute([$trackId]);
            $track = $t->fetch();
            $r = track_rollup($trackId);
            $o = track_invoice_offer($track, $r);
            return ['ok' => true, 'track_id' => $trackId, 'track_title' => (string)$track['title'], 'client_id' => (int)$track['client_id'], 'client_name' => (string)$track['client_name'],
                'summary' => $o['summary'], 'billable' => $o['billable'], 'can_generate' => $o['billable'] && can('billing'),
                'button' => $o['button'], 'confirm' => $o['confirm'],
                'billable_total' => $o['billable_total'], 'unbilled_total' => $o['unbilled_total'],
                'billable_hours' => (float)$r['billable_hours'], 'billable_mileage' => (float)$r['billable_mileage'], 'billable_expenses' => (float)$r['billable_expenses'],
                'invoiced_amount' => (float)$r['invoiced_amount'], 'submitted_amount' => (float)$r['submitted_amount'], 'no_charge' => track_mode($track) === 'none'];
        }

        /* ---- A Draft invoice from a track's unbilled work (track.php's Generate invoice) ---- */
        case 'generate_invoice': {
            // The button is on the track page, which needs client access too.
            if (!can('clients')) return $denied;
            $trackId = api_437_id($input['track_id'] ?? null);
            api_require_track($trackId, $userId);
            $t = db()->prepare('SELECT t.*, c.name AS client_name FROM training_tracks t JOIN clients c ON c.id = t.client_id WHERE t.id = ?');
            $t->execute([$trackId]);
            $made = track_invoice_generate($t->fetch(), $userId, api_via_suffix());
            if (!$made) return ['ok' => false, 'error' => TRACK_INVOICE_NOTHING, 'status' => 422];
            // The page lands on the new draft ("Review it below"); an app opens it from its invoice list.
            return ['ok' => true, 'id' => $made['id'], 'invoice_number' => $made['invoice_number'], 'total_amount' => $made['total_amount'],
                'message' => str_replace('Review it below, then', 'Review it, then', $made['message'])];
        }

        /* ---- A copy of the record published to the client's portal for a records request (portal_requests.php) ---- */
        case 'portal_request_publish': {
            $reqId = api_437_id($input['id'] ?? null);
            $pub = portal_request_publish_copy($reqId, $userId, api_via_suffix());
            if (!$pub['ok']) return ['ok' => false, 'error' => $pub['message'], 'status' => $pub['found'] ? 500 : 404];
            return ['ok' => true, 'id' => $reqId, 'document_id' => $pub['doc_id'], 'message' => $pub['message']];
        }

        /* ---- Several open requests closed at once, never a records request (portal_requests.php) ---- */
        case 'portal_requests_close': {
            $to = $input['to'] ?? '';
            if (!is_string($to) || !in_array($to, ['Done', 'Declined'], true)) return api_435_fields(['to' => 'Set them to: choose Done or Declined.']);
            $sent = api_449_ids($input['request_ids'] ?? null);
            // As close_sessions: more than the 200 the page takes at once is refused, not dropped unsaid.
            if (count($sent) > 200) return api_435_fields(['request_ids' => 'Tick 200 requests or fewer at a time.']);
            $ids = portal_requests_bulk_ids($sent);
            if (!$ids) return api_435_fields(['request_ids' => 'Tick at least one open request.']);
            $n = portal_requests_bulk_close($ids, $to, $userId, api_via_suffix());
            $message = portal_requests_bulk_message($n, $to);
            if (!$n) return ['ok' => false, 'error' => $message, 'closed' => 0, 'status' => 409];
            return ['ok' => true, 'closed' => $n, 'skipped' => count($ids) - $n, 'to' => $to, 'message' => $message];
        }

        /* ---- Earlier versions of an edited note, newest first (client.php) ---- */
        case 'note_versions': {
            $noteId = $id('note_id');
            $n = db()->prepare('SELECT id, client_id, subject, created_at FROM client_notes WHERE id = ?');
            $n->execute([$noteId]);
            $note = $n->fetch();
            if (!$note) return ['ok' => false, 'error' => 'Note not found.', 'status' => 404];
            api_require_client((int)$note['client_id'], $userId);
            $versions = array_map(fn($v) => ['id' => (int)$v['id'], 'subject' => (string)$v['subject'], 'note_type' => (string)$v['note_type'], 'note_format' => (string)$v['note_format'],
                'body' => (string)$v['body'],
                'written_at' => $v['version_written_at'], 'written_by' => $v['written_by_name'], 'replaced_at' => (string)$v['replaced_at'], 'replaced_by' => $v['replaced_by_name'],
                // The page's line under each version's subject.
                'line' => 'Written ' . fmt_datetime($v['version_written_at']) . ($v['written_by_name'] ? ' by ' . $v['written_by_name'] : '')
                    . ' · replaced ' . fmt_datetime($v['replaced_at']) . ($v['replaced_by_name'] ? ' by ' . $v['replaced_by_name'] : '') . ' · ' . $v['note_type']],
                note_versions([$noteId])[$noteId] ?? []);
            return ['ok' => true, 'note_id' => $noteId, 'client_id' => (int)$note['client_id'], 'subject' => (string)$note['subject'], 'created_at' => (string)$note['created_at'],
                'versions' => $versions, 'total' => count($versions), 'heading' => 'Earlier versions (' . count($versions) . ')'];
        }

        /* ---- AI quality: the newest 100 AI requests and this user's rating of each (workflows.php?view=quality) ---- */
        case 'ai_quality': {
            if (!api_449_workflows_ready()) return $workflowsOff;
            $admin = can('admin');
            $out = ['ok' => true, 'requests' => array_map('api_449_usage_row', workflow_ai_usage($userId)),
                'intro' => 'Newest 100 AI requests' . ($admin ? ' across the organization' : ' made by you') . '. Historical outcomes may be unknown. Character counts are usage estimates, not token counts or billing costs. Do not include client details in feedback.',
                'ratings' => ['Helpful', 'Incorrect', 'Missing information', 'Accessibility issue'],
                'rating_label' => 'Rating', 'comment_label' => 'Feedback (no client information)', 'comment_max' => 1000, 'button' => 'Save feedback', 'is_admin' => $admin];
            // What an administrator also sees: each feature's last 30 days, and the newest 100 ratings by staff.
            if ($admin) {
                $out['summary'] = array_map(fn($s) => $s['feature'] . ': ' . (int)$s['total'] . ' calls, ' . (int)$s['failures'] . ' failures, ' . (int)$s['cut_off'] . ' cut off, ' . (int)$s['unknown']
                    . ' with no recorded outcome; mean provider time: ' . ($s['latency'] === null ? 'not recorded' : (int)$s['latency'] . ' ms'), workflow_ai_summary());
                $out['staff_feedback'] = array_map(fn($f) => $f['feature'] . ' #' . $f['usage_id'] . ' — ' . $f['rating'] . ': ' . $f['comment'], workflow_ai_staff_feedback());
            }
            return $out;
        }

        /* ---- AI quality: this user's rating of one AI request ---- */
        case 'ai_quality_rate': {
            if (!api_449_workflows_ready()) return $workflowsOff;
            $usageId = api_437_id($input['usage_id'] ?? null);
            try {
                workflow_feedback($usageId, $userId, $text('rating'), $text('comment'));
            } catch (DomainException $e) {
                $m = $e->getMessage();
                if (str_starts_with($m, 'Rating: ')) return api_435_fields(['rating' => $m]);
                if (str_starts_with($m, 'Feedback: ')) return api_435_fields(['comment' => $m]);
                return ['ok' => false, 'error' => $m, 'status' => 404];
            }
            return ['ok' => true, 'usage_id' => $usageId, 'rating' => $text('rating'), 'message' => 'Feedback saved for AI request #' . $usageId . '.'];
        }

        /* ---- The client's drawn signature on a work entry (download.php?sig=, the track page's "Signed") ---- */
        case 'work_log_signature': {
            $logId = $id('id');
            $s = db()->prepare('SELECT w.signature_path, w.signed_name, w.track_id, t.client_id FROM work_logs w JOIN training_tracks t ON t.id = w.track_id WHERE w.id = ?');
            $s->execute([$logId]);
            $row = $s->fetch();
            if (!$row || !$row['signature_path']) return ['ok' => false, 'error' => 'Signature not found. The work log may have been deleted or never signed.', 'status' => 404];
            api_require_client((int)$row['client_id'], $userId);
            $path = cfg('upload_dir') . '/' . basename((string)$row['signature_path']);
            if (!is_file($path)) return ['ok' => false, 'error' => 'The signature file is missing on the server. Ask an administrator to check the uploads folder.', 'status' => 404];
            audit($userId, 'signature.view', 'client', (int)$row['client_id'], 'work log #' . $logId . api_via_suffix());
            $who = trim((string)($row['signed_name'] ?? ''));
            // name, mime and data: as download_assessment_attachment sends a file (inc/api_437.php).
            return ['ok' => true, 'id' => $logId, 'track_id' => (int)$row['track_id'], 'signed_name' => $who !== '' ? $who : null,
                'text' => ($who !== '' ? 'Signed by ' . $who : 'Signed on the work log') . ' (work log #' . $logId . ').',
                'alt' => 'Handwritten signature' . ($who !== '' ? ' of ' . $who : '') . ', as drawn on the work log',
                'name' => 'signature-' . $logId . '.png', 'mime' => 'image/png', 'data' => base64_encode((string)file_get_contents($path))];
        }
    }
    return null;
}
