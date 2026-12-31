<?php
declare(strict_types=1);
// Times offered on a portal request (3.0.52). For an appointment or reschedule request,
// staff offer two or three times; each is checked against the instructor's calendar and the
// authorization before it is offered. The client confirms one in the portal: a new session
// is booked (or the session to reschedule is moved), the client gets the calendar invite,
// the other times are withdrawn, and the request and its task close.

/** The types of request times can be offered for. */
const OFFER_REQUEST_TYPES = ['appointment', 'reschedule'];

/** Why a time cannot be offered, or null when it can. $moving is the session a reschedule moves. */
function offer_time_problem(int $start, int $end, int $userId, ?int $trackId, ?array $moving): ?string {
    if ($start < time() + 3600) return 'is less than an hour from now';
    $o = db()->prepare("SELECT COUNT(*) FROM scheduled_sessions WHERE user_id = ? AND status = 'Scheduled' AND start_at < ? AND end_at > ?" . ($moving ? ' AND id <> ' . (int)$moving['id'] : ''));
    $o->execute([$userId, date('Y-m-d H:i:s', $end), date('Y-m-d H:i:s', $start)]);
    if ((int)$o->fetchColumn() > 0) return 'clashes with another session for the instructor';
    if (function_exists('calendar_busy_overlaps') && calendar_busy_overlaps($userId, $start, $end)) return 'clashes with the instructor\'s Outlook calendar';
    if ($trackId) {
        if ($moving) {
            // A move uses the hours already reserved, so only the dates and the track are checked.
            // The session goes to the offer's instructor (4.28.0): their calendar is the one checked,
            // so the offer's user_id must win over the session's own ($a + $b keeps $a's keys).
            $w = session_move_warnings(['user_id' => $userId] + $moving, $start, $end);
            $w = array_values(array_filter($w, fn($x) => !str_contains($x, 'already has a session')));
        } else {
            require_once __DIR__ . '/workflows.php';
            $w = workflow_authorization($trackId, $start, $end);
        }
        if ($w) return 'is not within the authorization (' . rtrim(implode(' ', $w), '.') . ')';
    }
    return null;
}

/**
 * Offer times on a request: each start (a timestamp) for $minutes, with the instructor, the
 * track and the setting. Times that fail a check are refused with the reason. Earlier offers
 * still open are withdrawn. Returns ['error' => ?string, 'offered' => n, 'refused' => [text]].
 */
function offer_times_save(int $requestId, array $starts, int $minutes, int $userId, ?int $trackId, bool $remote, string $location, int $actor): array {
    $q = db()->prepare('SELECT pr.*, c.assigned_to FROM portal_requests pr JOIN clients c ON c.id = pr.client_id WHERE pr.id = ?');
    $q->execute([$requestId]);
    $req = $q->fetch();
    if (!$req || !in_array($req['type'], OFFER_REQUEST_TYPES, true) || in_array($req['status'], ['Done', 'Declined'], true)) return ['error' => 'Times can be offered only on an open appointment or reschedule request.', 'offered' => 0, 'refused' => []];
    if ($minutes < 15 || $minutes > 480) return ['error' => 'Choose a length from 15 minutes to 8 hours.', 'offered' => 0, 'refused' => []];
    if (($why = offer_staff_problem($userId, (int)$req['client_id'])) !== null) return ['error' => $why, 'field' => 'staff', 'offered' => 0, 'refused' => []];
    $moving = null;
    if ($req['type'] === 'reschedule' && $req['session_id']) {
        $m = db()->prepare("SELECT * FROM scheduled_sessions WHERE id = ? AND status = 'Scheduled'");
        $m->execute([(int)$req['session_id']]);
        $moving = $m->fetch() ?: null;
        if (!$moving) return ['error' => 'The session to reschedule is no longer booked. Offer new appointment times instead, or close the request.', 'offered' => 0, 'refused' => []];
        $trackId = $moving['track_id'] ? (int)$moving['track_id'] : $trackId;
        // A move keeps the session's length, so the hours already reserved still cover it.
        $minutes = (int)round((strtotime((string)$moving['end_at']) - strtotime((string)$moving['start_at'])) / 60);
    }
    $pt = db()->prepare('SELECT COUNT(*) FROM portal_tokens WHERE client_id = ? AND (expires_at IS NULL OR expires_at > NOW())');
    $pt->execute([(int)$req['client_id']]);
    if (!(int)$pt->fetchColumn()) return ['error' => 'The client has no working portal link, so they could not see the times. Send them a portal link from their page first, or book the session yourself.', 'offered' => 0, 'refused' => []];
    if ($trackId) {
        $t = db()->prepare('SELECT client_id FROM training_tracks WHERE id = ?');
        $t->execute([$trackId]);
        if ((int)$t->fetchColumn() !== (int)$req['client_id']) return ['error' => 'Choose one of this client\'s training tracks.', 'offered' => 0, 'refused' => []];
    }
    $starts = array_values(array_unique(array_filter($starts, fn($s) => $s > 0)));
    if (!$starts) return ['error' => 'Enter at least one date and time to offer.', 'offered' => 0, 'refused' => []];
    if (count($starts) > 3) return ['error' => 'Offer at most three times.', 'offered' => 0, 'refused' => []];
    $good = []; $refused = [];
    foreach ($starts as $s) {
        $e = $s + $minutes * 60;
        $why = offer_time_problem($s, $e, $userId, $trackId, $moving);
        if ($why !== null) $refused[] = date('l, F j \a\t g:i A', $s) . ' ' . $why . '.'; else $good[] = [$s, $e];
    }
    if (!$good) return ['error' => 'None of the times could be offered: ' . implode(' ', $refused), 'offered' => 0, 'refused' => $refused];
    $location = mb_substr(trim($location), 0, 190);
    db()->beginTransaction();
    try {
        db()->prepare("UPDATE portal_request_offers SET status = 'Withdrawn' WHERE request_id = ? AND status = 'Offered'")->execute([$requestId]);
        $ins = db()->prepare('INSERT INTO portal_request_offers (request_id, start_at, end_at, user_id, track_id, is_remote, location, created_by) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($good as [$s, $e]) $ins->execute([$requestId, date('Y-m-d H:i:s', $s), date('Y-m-d H:i:s', $e), $userId, $trackId, $remote ? 1 : 0, $location !== '' ? $location : null, $actor]);
        db()->prepare("UPDATE portal_requests SET status = 'In Progress', handled_by = ? WHERE id = ? AND status = 'New'")->execute([$actor, $requestId]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    audit($actor, 'portal_request.offer', 'client', (int)$req['client_id'], 'request #' . $requestId . ': ' . count($good) . ' time(s) offered');
    $emailed = offer_times_notice($requestId);
    return ['error' => null, 'offered' => count($good), 'refused' => $refused, 'emailed' => $emailed];
}

/** The times on a request; only those still open unless $all. */
function request_offers(int $requestId, bool $all = false): array {
    try {
        $q = db()->prepare('SELECT o.*, u.name AS staff_name FROM portal_request_offers o LEFT JOIN users u ON u.id = o.user_id WHERE o.request_id = ?'
            . ($all ? '' : " AND o.status = 'Offered' AND o.start_at > NOW()") . ' ORDER BY o.start_at');
        $q->execute([$requestId]);
        return $q->fetchAll();
    } catch (PDOException $e) {
        return []; // mig_3.0.52 not run yet
    }
}

/** Email the client that times are waiting in their portal (an email client with a working link only). */
function offer_times_notice(int $requestId): bool {
    try {
        $q = db()->prepare('SELECT c.*, p.token AS portal_token FROM portal_requests pr JOIN clients c ON c.id = pr.client_id
            LEFT JOIN portal_tokens p ON p.client_id = c.id AND (p.expires_at IS NULL OR p.expires_at > NOW()) WHERE pr.id = ?');
        $q->execute([$requestId]);
        $r = $q->fetch();
        if (!$r || !$r['portal_token'] || (int)$r['email_verified'] !== 1 || !filter_var($r['email'] ?? '', FILTER_VALIDATE_EMAIL)
            || in_array($r['a11y_contact'] ?? '', ['Phone', 'Postal mail'], true)) return false;
        [$subj, $body] = email_template_for_client('times_offered', $r, ['name' => $r['name'],
            'link' => cfg('base_url') . '/portal.php?t=' . $r['portal_token'] . (client_lang($r) === 'es' ? '&lang=es' : '') . '#req-h']);
        return send_app_mail((string)$r['email'], $subj, $body);
    } catch (Throwable $e) {
        error_log('offer_times_notice: ' . get_class($e) . ' ' . $e->getCode());
        return false;
    }
}

/**
 * The client confirms an offered time. In one transaction, with the request locked so two
 * tabs cannot both book: the time is checked again, then booked (or the session moved), the
 * other times are withdrawn and the request is done. The client's calendar invitation and the
 * instructor's notice go after it commits. Returns ['error' => ?string, 'session_id' => ?int].
 */
function offer_confirm(int $offerId, int $clientId): array {
    $pdo = db();
    $after = null; $sid = null; $gone = null;
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT pr.* FROM portal_request_offers o JOIN portal_requests pr ON pr.id = o.request_id WHERE o.id = ? AND pr.client_id = ? FOR UPDATE');
        $q->execute([$offerId, $clientId]);
        $req = $q->fetch();
        $o = null;
        if ($req) { $oq = $pdo->prepare('SELECT * FROM portal_request_offers WHERE id = ? FOR UPDATE'); $oq->execute([$offerId]); $o = $oq->fetch(); }
        if (!$req || !$o || $o['status'] !== 'Offered' || in_array($req['status'], ['Done', 'Declined'], true)) {
            $pdo->rollBack();
            return ['error' => 'That time is no longer offered.', 'session_id' => null];
        }
        $start = strtotime((string)$o['start_at']); $end = strtotime((string)$o['end_at']);
        $instructor = (int)$o['user_id'];
        // The instructor may have been switched off, or the client moved off a caseload-only
        // instructor's list, since the times were offered (4.29.0): such a time is never booked.
        // It expires, and the client's current instructor (or the administrators) offer new times.
        if (offer_staff_problem($instructor, $clientId) !== null) {
            $pdo->prepare("UPDATE portal_request_offers SET status = 'Expired' WHERE request_id = ? AND user_id = ? AND status = 'Offered'")->execute([(int)$req['id'], $instructor]);
            $pdo->commit();
            offer_tell_current_owner($clientId, 'A client chose ' . date('D, M j g:i A', $start) . ' with an instructor who can no longer take it, so it was not booked: offer new times');
            audit(null, 'portal_request.offer_expired', 'client', $clientId, 'request #' . (int)$req['id'] . ': offered instructor no longer available');
            return ['error' => 'That time is no longer available. Your instructor has been told and will offer new times.', 'session_id' => null];
        }
        session_lock_instructor($instructor); // one booking at a time for this instructor, whatever the path (4.20.0)
        $moving = null;
        if ($req['type'] === 'reschedule' && $req['session_id']) {
            $m = $pdo->prepare('SELECT * FROM scheduled_sessions WHERE id = ? FOR UPDATE');
            $m->execute([(int)$req['session_id']]);
            $moving = $m->fetch() ?: null;
            if (!$moving || $moving['status'] !== 'Scheduled') $gone = 'The session to move is no longer booked. Your instructor has been told.';
        }
        if ($gone === null) {
            $why = offer_time_problem($start, $end, $instructor, $o['track_id'] ? (int)$o['track_id'] : null, $moving);
            if ($why !== null) $gone = str_contains($why, 'less than an hour')
                ? 'That time is too soon to book now. Your instructor has been told and will offer new times.'
                : 'That time is no longer free. Your instructor has been told and will offer new times.';
        }
        if ($gone !== null) {
            $pdo->prepare("UPDATE portal_request_offers SET status = 'Expired' WHERE id = ?")->execute([$offerId]);
            $pdo->commit();
            notify_user($instructor, 'A client chose ' . date('D, M j g:i A', $start) . ', but it could not be booked: offer new times', 'portal_requests.php');
            return ['error' => $gone, 'session_id' => null];
        }
        $oldInstructor = null; $needLink = false;
        if ($moving) {
            // The client chose the time, the instructor and the place offered (4.28.0): all of them
            // move with the session, so the session, its emails and invites give what was chosen.
            $remote = (int)$o['is_remote'] === 1;
            $loc = trim((string)($o['location'] ?? ''));
            if ($loc === '' && !$remote && !(int)$moving['is_remote']) $loc = trim((string)($moving['location'] ?? ''));
            // An online meeting link belongs to the instructor who made it: kept only when the
            // session stays online with the same instructor.
            $keepUrl = $remote && (int)$moving['is_remote'] === 1 && (int)$moving['user_id'] === $instructor ? ($moving['meeting_url'] ?? null) : null;
            $needLink = $remote && ($keepUrl === null || $keepUrl === '');
            // It leaves any group it was booked with (as session_move does): a group shares one time.
            $pdo->prepare("UPDATE scheduled_sessions SET start_at = ?, end_at = ?, user_id = ?, is_remote = ?, location = ?, meeting_url = ?, group_uid = NULL, reminder_sent = 0, client_reminded_at = NULL, staff_reminded_at = NULL, sms_reminder_sent = 0, client_reply = NULL, client_reply_at = NULL, ics_sequence = ics_sequence + 1 WHERE id = ?")
                ->execute([$o['start_at'], $o['end_at'], $instructor, $remote ? 1 : 0, $loc !== '' ? mb_substr($loc, 0, 190) : null, $keepUrl, (int)$moving['id']]);
            $sid = (int)$moving['id'];
            $after = ['moved', (string)$moving['start_at']];
            if ((int)$moving['user_id'] !== $instructor) $oldInstructor = $moving;
        } else {
            $pdo->prepare("INSERT INTO scheduled_sessions (client_id, track_id, user_id, start_at, end_at, location, is_remote, status) VALUES (?,?,?,?,?,?,?, 'Scheduled')")
                ->execute([$clientId, $o['track_id'], $instructor, $o['start_at'], $o['end_at'], $o['location'], (int)$o['is_remote']]);
            $sid = (int)$pdo->lastInsertId();
            $after = ['booked', null];
            $needLink = (int)$o['is_remote'] === 1;
        }
        $pdo->prepare("UPDATE portal_request_offers SET status = 'Chosen', chosen_at = NOW(), session_id = ? WHERE id = ?")->execute([$sid, $offerId]);
        $pdo->prepare("UPDATE portal_request_offers SET status = 'Withdrawn' WHERE request_id = ? AND status = 'Offered'")->execute([(int)$req['id']]);
        // The client reads this on their portal: in their own time zone, named (4.1.0).
        $cq = $pdo->prepare('SELECT time_zone, state, office_id FROM clients WHERE id = ?');
        $cq->execute([$clientId]);
        $bookedTz = client_zone($cq->fetch() ?: []);
        $pdo->prepare("UPDATE portal_requests SET status = 'Done', outcome = ? WHERE id = ?")->execute([mb_substr('Booked for ' . zone_date($bookedTz, 'l, F j, Y \a\t g:i A T', $start) . '.', 0, 500), (int)$req['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    // After the commit: the task, the client's invitation, and the instructor (whose calendar
    // is updated for a move; the client, not the instructor, made the change).
    complete_task_by_key('preq-' . (int)$req['id'], null);
    // An online session gets its link from the instructor's own meeting account, when they
    // connected one (as self-booking does), before the client's email so it carries the link.
    // A session that lost its link here also loses the time the link was made for (4.32.0).
    if ($after[0] === 'moved' && ($keepUrl ?? null) === null) {
        try { db()->prepare('UPDATE scheduled_sessions SET meeting_made_for = NULL WHERE id = ? AND meeting_url IS NULL')->execute([$sid]); } catch (PDOException $e) {}
    }
    if ($needLink) offer_meeting_link($sid, $instructor, $start, $end);
    // A kept link made for a time far before the new one may expire (4.32.0): a new one first.
    elseif ($after[0] === 'moved' && function_exists('meeting_refresh_after_move')) meeting_refresh_after_move($sid, strtotime((string)$after[1]));
    client_session_notice([$sid], $after[0]);
    if ($after[0] === 'moved') session_tell_instructor($sid, 'moved', 0, $after[1]);
    if ($oldInstructor) offer_tell_previous_instructor($sid, $oldInstructor);
    notify_user($instructor, 'A client chose an offered time: ' . date('D, M j g:i A', $start), 'schedule.php#s-' . $sid);
    audit(null, 'portal_request.confirm', 'client', $clientId, 'request #' . (int)$req['id'] . ': ' . ($after[0] === 'moved' ? 'moved' : 'booked') . ' session #' . $sid . ' (client chose an offered time)');
    return ['error' => null, 'session_id' => $sid];
}

/** Make the online meeting link for a session from its instructor's own connected meeting account, if any. Never fails the booking. */
function offer_meeting_link(int $sid, int $instructor, int $start, int $end): void {
    try {
        if (!function_exists('meeting_app') || !function_exists('meeting_account') || !function_exists('meeting_create')) return;
        foreach (['microsoft', 'zoom'] as $prov) {
            if (meeting_app($prov) && meeting_connected($instructor, $prov)) {
                $why = null;
                $url = meeting_create($instructor, $prov, (brand('short') ?: cfg('name')) . ' session', $start, $end, false, $why);
                if ($url !== null) { db()->prepare('UPDATE scheduled_sessions SET meeting_url = ? WHERE id = ?')->execute([$url, $sid]); meeting_note_made_for([$sid], $start); }
                break;
            }
        }
    } catch (Throwable $e) {
        error_log('offer_meeting_link: ' . get_class($e));
    }
}

/**
 * Why a staff member cannot be offered as the instructor for a client, or null (4.28.0): someone
 * limited to their own caseload who is not assigned this client could not open the session's
 * client, so a time with them is never offered (a reschedule would hand them the session).
 */
function offer_staff_problem(int $userId, int $clientId): ?string {
    $u = db()->prepare('SELECT * FROM users WHERE id = ? AND is_active = 1');
    $u->execute([$userId]);
    $row = $u->fetch();
    if (!$row) return 'Choose who will run the session.';
    if (!resolve_perms($row)['scoped']) return null;
    $c = db()->prepare('SELECT assigned_to FROM clients WHERE id = ?');
    $c->execute([$clientId]);
    return (int)$c->fetchColumn() === $userId ? null
        : $row['name'] . ' works only with their own caseload and is not assigned this client. Choose someone who can open the client\'s record.';
}

/**
 * A reschedule handed the session to another instructor: the previous one gets a calendar
 * cancellation for it (same calendar ID, a higher sequence) and a notice. Never fails the booking.
 */
function offer_tell_previous_instructor(int $sid, array $old): void {
    try {
        $u = db()->prepare('SELECT email FROM users WHERE id = ? AND is_active = 1');
        $u->execute([(int)$old['user_id']]);
        $email = (string)$u->fetchColumn();
        $q = db()->prepare('SELECT s.ics_sequence, c.name AS client_name FROM scheduled_sessions s JOIN clients c ON c.id = s.client_id WHERE s.id = ?');
        $q->execute([$sid]);
        $s = $q->fetch();
        if (!$s) return;
        $first = preg_split('/\s+/u', trim((string)$s['client_name']))[0] ?? '';
        $st = strtotime((string)$old['start_at']); $en = strtotime((string)$old['end_at']);
        notify_user((int)$old['user_id'], 'Session moved to another instructor: ' . $first . ', ' . date('D, M j g:i A', $st), 'schedule.php');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return;
        $ics = build_ics(ics_uid('session', $sid), 'AT Training: ' . $first, 'Training session with ' . $first . '.',
            (string)($old['location'] ?? ''), $st, $en, (string)cfg('mail_from'), $email);
        $ics = str_replace(['METHOD:REQUEST', 'STATUS:CONFIRMED'], ['METHOD:CANCEL', 'STATUS:CANCELLED'], $ics);
        $ics = str_replace('DTSTAMP:', 'SEQUENCE:' . (int)$s['ics_sequence'] . "\r\nDTSTAMP:", $ics);
        send_app_mail_attach($email, 'Session moved to another instructor — ' . date('D, M j g:i A', $st),
            "Your training session with {$first} on " . date('l, F j \\a\\t g:i A', $st) . " now has another instructor: the client chose a new time offered with them.\n\nThe attachment removes it from your calendar.\n",
            [['name' => 'cancel.ics', 'mime' => 'text/calendar; method=CANCEL', 'bytes' => $ics]]);
    } catch (Throwable $e) {
        error_log('offer_tell_previous_instructor: ' . get_class($e) . ' ' . $e->getCode());
    }
}

/**
 * Tell whoever now looks after a client about one of their requests (4.29.0): the assigned
 * instructor while their account is active, else every administrator.
 */
function offer_tell_current_owner(int $clientId, string $message): void {
    try {
        $q = db()->prepare('SELECT au.id FROM clients c LEFT JOIN users au ON au.id = c.assigned_to AND au.is_active = 1 WHERE c.id = ?');
        $q->execute([$clientId]);
        $owner = (int)$q->fetchColumn();
        $link = 'portal_requests.php?client=' . $clientId;
        if ($owner) notify_user($owner, $message, $link, true);
        else notify_admin_users($message, $link, true);
    } catch (Throwable $e) {
        error_log('offer_tell_current_owner: ' . get_class($e) . ' ' . $e->getCode());
    }
}

/**
 * Withdraw every time still offered with an instructor (4.29.0): their caseload was transferred
 * or their account switched off, so a client could otherwise confirm a session nobody runs.
 * The client's current instructor (or the administrators) is told, once per request, to offer
 * new times. Returns how many times were withdrawn. Never fails the caller.
 */
function offer_withdraw_for_staff(int $userId, string $why): int {
    try {
        $q = db()->prepare("SELECT o.id, o.request_id, pr.client_id, c.name AS client_name FROM portal_request_offers o
            JOIN portal_requests pr ON pr.id = o.request_id JOIN clients c ON c.id = pr.client_id
            WHERE o.user_id = ? AND o.status = 'Offered'");
        $q->execute([$userId]);
        $rows = $q->fetchAll();
    } catch (PDOException $e) {
        return 0; // mig_3.0.52 not run yet
    }
    if (!$rows) return 0;
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    db()->prepare("UPDATE portal_request_offers SET status = 'Withdrawn' WHERE status = 'Offered' AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
    $told = [];
    foreach ($rows as $r) {
        if (isset($told[(int)$r['request_id']])) continue;
        $told[(int)$r['request_id']] = true;
        $first = preg_split('/\s+/u', trim((string)$r['client_name']))[0] ?? '';
        offer_tell_current_owner((int)$r['client_id'], 'Times offered to ' . $first . ' were withdrawn (' . $why . '): offer new times');
        audit(null, 'portal_request.offer_withdrawn', 'client', (int)$r['client_id'], 'request #' . (int)$r['request_id'] . ': ' . $why);
    }
    return count($ids);
}

/**
 * The offer form's field an offer_times_save() refusal is about (4.35.0: moved from
 * portal_requests.php, shared with the app's offer_times): staff (With), minutes (Length),
 * track_id (Training track), times (the first time), or null for one about the request itself
 * (closed, no portal link), which is said as a message.
 */
function offer_times_error_field(array $res): ?string {
    $err = (string)($res['error'] ?? '');
    return match (true) {
        ($res['field'] ?? '') === 'staff' => 'staff',
        str_starts_with($err, 'Choose a length') => 'minutes',
        str_starts_with($err, 'Choose one of this client') => 'track_id',
        str_starts_with($err, 'Enter at least one'), str_starts_with($err, 'Offer at most'), str_starts_with($err, 'None of the times') => 'times',
        default => null,
    };
}

/** What is said once times are offered (portal_requests.php's message, shared since 4.35.0). */
function offer_times_message(array $res, string $clientName): string {
    return $res['offered'] . ' time' . ($res['offered'] === 1 ? '' : 's') . ' offered to ' . $clientName . '. They choose one in their portal.'
        . (empty($res['emailed']) ? ' They were not emailed (they prefer phone or post, or have no confirmed email): tell them the times are waiting.' : '')
        . ($res['refused'] ? ' Not offered: ' . implode(' ', $res['refused']) : '');
}

/**
 * The offer form's starting values for a request (4.35.0, moved from portal_requests.php).
 * $request needs type, session_id and client_id. With: the client's instructor, else $userId;
 * a reschedule starts from the session's own instructor and place (what is offered is what the
 * session becomes when the client chooses a time) and keeps its length. tracks: the client's
 * active tracks, newest first.
 */
function offer_form_defaults(array $request, int $userId): array {
    $clientId = (int)($request['client_id'] ?? $request['cid'] ?? 0);
    $trq = db()->prepare("SELECT id, title FROM training_tracks WHERE client_id = ? AND status = 'Active' ORDER BY id DESC");
    $trq->execute([$clientId]);
    $tracks = $trq->fetchAll();
    $assignedQ = db()->prepare('SELECT assigned_to FROM clients WHERE id = ?');
    $assignedQ->execute([$clientId]);
    $defStaff = (int)$assignedQ->fetchColumn() ?: $userId;
    $defRemote = false; $defLoc = '';
    if (($request['type'] ?? '') === 'reschedule' && !empty($request['session_id'])) {
        $msq = db()->prepare("SELECT user_id, is_remote, location FROM scheduled_sessions WHERE id = ?");
        $msq->execute([(int)$request['session_id']]);
        if ($ms = $msq->fetch()) { $defStaff = (int)$ms['user_id'] ?: $defStaff; $defRemote = (int)$ms['is_remote'] === 1; $defLoc = (string)($ms['location'] ?? ''); }
    }
    return ['staff_id' => $defStaff, 'remote' => $defRemote, 'location' => $defLoc, 'minutes' => 60, 'tracks' => $tracks,
        'keeps_length' => ($request['type'] ?? '') === 'reschedule'];
}

/**
 * 4.49.0: several open requests closed at once (Done or Declined), moved from portal_requests.php
 * so the apps' portal_requests_close does the same. Never a records request (each needs its own
 * outcome), never one off the caller's caseload, never one already closed: those are skipped.
 * Each one closed completes its follow-up task, withdraws the times still offered on it, is
 * audited and emails the client that it was answered. At most 200 ids. $via: what the apps add
 * to the audit line. Returns how many were closed.
 */
function portal_requests_bulk_close(array $ids, string $to, int $userId, string $via = ''): int {
    $to = $to === 'Declined' ? 'Declined' : 'Done';
    $n = 0;
    foreach (portal_requests_bulk_ids($ids) as $bid) {
        $bq = db()->prepare("SELECT pr.id, pr.client_id, pr.type, pr.status, c.assigned_to FROM portal_requests pr JOIN clients c ON c.id = pr.client_id WHERE pr.id = ? AND pr.status IN ('New','In Progress')");
        $bq->execute([$bid]);
        $br = $bq->fetch();
        if (!$br || isset(RECORDS_REQUEST_TYPES[$br['type']]) || (caseload_scoped() && (int)$br['assigned_to'] !== $userId)) continue;
        $u = db()->prepare("UPDATE portal_requests SET status = ?, handled_by = ? WHERE id = ? AND status IN ('New','In Progress')");
        $u->execute([$to, $userId, $bid]);
        if ($u->rowCount() !== 1) continue;
        complete_task_by_key('preq-' . $bid, $userId);
        db()->prepare("UPDATE portal_request_offers SET status = 'Withdrawn' WHERE request_id = ? AND status = 'Offered'")->execute([$bid]);
        audit($userId, 'portal_request.status', 'client', (int)$br['client_id'], 'request #' . $bid . ': ' . $br['status'] . ' → ' . $to . ' (several at once)' . $via);
        request_closed_notice($bid);
        $n++;
    }
    return $n;
}
/** 4.49.0: whether a request can be closed with others at once (portal_requests.php's list and the
 *  apps' portal_requests): still open, and never a records request, which needs its outcome. */
function portal_request_can_bulk_close(array $r): bool {
    return in_array($r['status'], ['New', 'In Progress'], true) && !isset(RECORDS_REQUEST_TYPES[$r['type']]);
}
/** 4.49.0: whether "Publish a copy to the portal" is offered for a request (the page and the apps):
 *  a "Copy of records" request that is still open. */
function portal_request_can_publish(array $r): bool {
    return $r['type'] === 'records' && !in_array($r['status'], ['Done', 'Declined'], true);
}
/** The ids ticked, as whole numbers, each once, the first 200. */
function portal_requests_bulk_ids(array $ids): array {
    return array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 200);
}
/** What is said after several were closed at once (portal_requests.php and the apps). */
function portal_requests_bulk_message(int $n, string $to): string {
    $to = $to === 'Declined' ? 'Declined' : 'Done';
    return $n ? $n . ' request' . ($n === 1 ? '' : 's') . ' set to ' . $to . '.' : 'Nothing was changed: the chosen requests are no longer open.';
}

/**
 * 4.49.0: a copy of the client's record published to their portal for a records request, moved
 * from portal_requests.php so the apps' portal_request_publish does the same. The request must
 * be a "Copy of records" request on the caller's caseload. Returns ['ok', 'message', 'doc_id'];
 * 'found' false when there is no such request for this user.
 */
function portal_request_publish_copy(int $requestId, int $userId, string $via = ''): array {
    $r = db()->prepare("SELECT pr.client_id, c.name AS client_name, c.assigned_to FROM portal_requests pr JOIN clients c ON c.id = pr.client_id WHERE pr.id = ? AND pr.type = 'records'");
    $r->execute([$requestId]);
    $row = $r->fetch();
    if (!$row || (caseload_scoped() && (int)$row['assigned_to'] !== $userId)) return ['ok' => false, 'found' => false, 'message' => 'That records request was not found on your caseload.', 'doc_id' => 0];
    $docId = client_records_copy_publish((int)$row['client_id'], $userId, $via);
    return ['ok' => (bool)$docId, 'found' => true, 'doc_id' => (int)$docId, 'client_id' => (int)$row['client_id'],
        'message' => $docId ? 'A copy of ' . $row['client_name'] . '\'s records is now under Resources in their portal. Set the request to Done with how it was delivered.' : 'The copy could not be saved. Try again.'];
}
