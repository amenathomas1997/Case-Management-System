<?php
declare(strict_types=1);
// Moving a session, and cancelling the rest of a weekly series or a whole group (3.0.43).
// A move keeps the session (its notes, check-in and history) and changes its time; the
// client's and the instructor's calendar entries are updated in place (same calendar ID,
// a higher SEQUENCE). Used by schedule.php, the app's API and voice.

/**
 * What to warn about before moving a session to [$start, $end): the instructor already
 * booked then, and times outside the track's authorization. Empty when nothing.
 */
function session_move_warnings(array $sess, int $start, int $end): array {
    $out = [];
    $o = db()->prepare("SELECT COUNT(*) FROM scheduled_sessions WHERE user_id = ? AND status = 'Scheduled' AND id <> ?
        AND start_at < ? AND end_at > ? AND (group_uid IS NULL OR group_uid <> ?)");
    $o->execute([(int)$sess['user_id'], (int)$sess['id'], date('Y-m-d H:i:s', $end), date('Y-m-d H:i:s', $start), (string)($sess['group_uid'] ?? '')]);
    if ((int)$o->fetchColumn() > 0) $out[] = 'The instructor already has a session at that time.';
    elseif (function_exists('calendar_busy_overlaps') && calendar_busy_overlaps((int)$sess['user_id'], $start, $end)) $out[] = 'The instructor\'s Outlook calendar shows them busy then.';
    if (!empty($sess['track_id'])) {
        $t = db()->prepare('SELECT status, start_date, expiration_date FROM training_tracks WHERE id = ?');
        $t->execute([(int)$sess['track_id']]);
        if ($tr = $t->fetch()) {
            if ($tr['status'] !== 'Active') $out[] = 'The training track is not active.';
            if ($tr['start_date'] && date('Y-m-d', $start) < $tr['start_date']) $out[] = 'The new time is before the authorization starts.';
            if ($tr['expiration_date'] && date('Y-m-d', $end - 1) > $tr['expiration_date']) $out[] = 'The new time is after the authorization expires.';
        }
    }
    return $out;
}

/**
 * The instructor's own Scheduled sessions that overlap any of $occurrences ([[start, end], ...]),
 * as warning lines for a booking's approval box (4.29.0), worded as the API's: "<Instructor>
 * already has a session from 10:00 to 11:30 with another client." ("with this client." when it is
 * a session of the client being booked; for a series the day is named: "on Tue, Oct 20 from ...").
 * A session of a booked client at exactly the same start is left out (the repeated-submit check
 * handles it), and so is $excludeGroup. Call it under session_lock_instructor() so a booking made
 * at the same moment is seen. At most 5 lines, then a count.
 */
function session_instructor_overlaps(int $userId, string $userName, array $occurrences, array $bookedClients = [], ?string $excludeGroup = null): array {
    if ($userId <= 0 || !$occurrences) return [];
    $own = array_values(array_filter(array_map('intval', $bookedClients)));
    $q = db()->prepare("SELECT start_at, end_at, client_id FROM scheduled_sessions WHERE user_id = ? AND status = 'Scheduled'
        AND start_at < ? AND end_at > ? AND (group_uid IS NULL OR group_uid <> ?) ORDER BY start_at, id");
    $several = count($occurrences) > 1;
    $lines = []; $more = 0;
    foreach ($occurrences as $o) {
        [$s0, $e0] = [(int)$o[0], (int)$o[1]];
        $q->execute([$userId, date('Y-m-d H:i:s', $e0), date('Y-m-d H:i:s', $s0), (string)($excludeGroup ?? '')]);
        $hit = null;
        foreach ($q->fetchAll() as $r) {
            if (in_array((int)$r['client_id'], $own, true) && strtotime((string)$r['start_at']) === $s0) continue;
            $hit = $r; break;
        }
        if (!$hit) continue;
        if (count($lines) >= 5) { $more++; continue; }
        $hs = strtotime((string)$hit['start_at']); $he = strtotime((string)$hit['end_at']);
        $whose = in_array((int)$hit['client_id'], $own, true) ? (count($own) > 1 ? 'one of these clients' : 'this client') : 'another client';
        $lines[] = $userName . ' already has a session ' . ($several ? 'on ' . date_words('D, M j', $hs) . ' ' : '')
            . 'from ' . date('G:i', $hs) . ' to ' . date('G:i', $he) . ' with ' . $whose . '.';
    }
    if ($more) $lines[] = 'And ' . $more . ' more of these dates overlap ' . $userName . '\'s other sessions.';
    return $lines;
}

/** A fingerprint of the move warnings a form was shown, with the time they were about (4.28.0).
 *  The "Move anyway" box carries it, so it approves exactly those warnings for exactly that
 *  time: a box ticked and then sent with another time, or warnings that have changed since,
 *  approve nothing and the new warnings are shown. */
function session_move_hash(array $warnings, int $start, int $end): string {
    return hash('sha256', json_encode([array_values($warnings), $start, $end]));
}

/**
 * Move a Scheduled session. With warnings and no $confirmed, nothing changes and the
 * warnings come back. $confirmed is either true (the caller showed the warnings itself) or
 * the session_move_hash() the "Move anyway" box carried, which must match the warnings
 * found now for this time (4.28.0). Returns ['error' => ?string, 'warnings' => [],
 * 'moved' => bool, 'hash' => string]. A session moved on its own out of a group leaves
 * the group (it is now a make-up), and the move runs under the instructor's lock that
 * every booking path takes, so a booking at the same moment cannot double-book them.
 */
function session_move(int $sid, int $start, int $end, int $actor, bool|string $confirmed, string $via = ''): array {
    if ($end <= $start || $end - $start > 12 * 3600) return ['error' => 'Choose a length from 15 minutes to 12 hours.', 'warnings' => [], 'moved' => false, 'hash' => ''];
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $q = $pdo->prepare("SELECT * FROM scheduled_sessions WHERE id = ? AND status = 'Scheduled'");
        $q->execute([$sid]);
        $sess = $q->fetch();
        if ($sess) {
            if (function_exists('session_lock_instructor')) session_lock_instructor((int)$sess['user_id']);
            else $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([(int)$sess['user_id']]);
            // Read again under the lock: the session may have changed while waiting.
            $q = $pdo->prepare("SELECT * FROM scheduled_sessions WHERE id = ? AND status = 'Scheduled' FOR UPDATE");
            $q->execute([$sid]);
            $sess = $q->fetch();
        }
        if (!$sess) { if ($own) $pdo->rollBack(); return ['error' => 'That session is no longer scheduled, so it was not moved.', 'warnings' => [], 'moved' => false, 'hash' => '']; }
        if ($start === strtotime((string)$sess['start_at']) && $end === strtotime((string)$sess['end_at'])) {
            if ($own) $pdo->rollBack();
            return ['error' => 'That is the session\'s current time; nothing was changed.', 'warnings' => [], 'moved' => false, 'hash' => ''];
        }
        $warnings = session_move_warnings($sess, $start, $end);
        $hash = $warnings ? session_move_hash($warnings, $start, $end) : '';
        $approved = $confirmed === true || (is_string($confirmed) && $confirmed !== '' && $hash !== '' && hash_equals($hash, $confirmed));
        if ($warnings && !$approved) { if ($own) $pdo->rollBack(); return ['error' => null, 'warnings' => $warnings, 'moved' => false, 'hash' => $hash]; }
        $leftGroup = !empty($sess['group_uid']);
        $u = $pdo->prepare("UPDATE scheduled_sessions SET start_at = ?, end_at = ?, reminder_sent = 0, client_reminded_at = NULL, staff_reminded_at = NULL, sms_reminder_sent = 0, client_reply = NULL, client_reply_at = NULL, ics_sequence = ics_sequence + 1"
            . ($leftGroup ? ', group_uid = NULL' : '') . " WHERE id = ? AND status = 'Scheduled'");
        $u->execute([date('Y-m-d H:i:s', $start), date('Y-m-d H:i:s', $end), $sid]);
        if ($u->rowCount() !== 1) { if ($own) $pdo->rollBack(); return ['error' => 'That session changed meanwhile, so it was not moved.', 'warnings' => [], 'moved' => false, 'hash' => '']; }
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit($actor, 'session.move', 'session', $sid, 'client #' . (int)$sess['client_id'] . ': ' . date('Y-m-d H:i', strtotime((string)$sess['start_at']))
        . ' → ' . date('Y-m-d H:i', $start) . ($warnings ? ' (confirmed: ' . implode(' ', $warnings) . ')' : '')
        . ($leftGroup ? ' (left its group session)' : '') . ($via !== '' ? ' (' . app_channel_word($via) . ')' : ''));
    // Moved far ahead, a meeting made for the old time may expire (4.32.0): a new link first, so the emails carry it.
    if (function_exists('meeting_refresh_after_move')) meeting_refresh_after_move($sid, strtotime((string)$sess['start_at']));
    client_session_notice([$sid], 'moved');
    session_tell_instructor($sid, 'moved', $actor, (string)$sess['start_at']);
    return ['error' => null, 'warnings' => $warnings, 'moved' => true, 'hash' => '', 'left_group' => $leftGroup];
}

/** Cancel this session and every later Scheduled one in its weekly series. Returns how many. */
function session_cancel_series(int $sid, int $actor): int {
    $q = db()->prepare("SELECT client_id, series_uid, start_at FROM scheduled_sessions WHERE id = ? AND status = 'Scheduled'");
    $q->execute([$sid]);
    $s = $q->fetch();
    if (!$s || !$s['series_uid']) return 0;
    $ids = db()->prepare("SELECT id FROM scheduled_sessions WHERE series_uid = ? AND status = 'Scheduled' AND start_at >= ? ORDER BY start_at");
    $ids->execute([$s['series_uid'], $s['start_at']]);
    return session_cancel_many(array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN)), $actor, 'rest of a weekly series');
}

/**
 * Why a caseload-limited user may not cancel this session's whole group (4.27.0): every
 * Scheduled session of the group cancels together, and its clients and instructors are
 * emailed, so a member on another caseload refuses the whole cancellation. Null when the
 * user may cancel it (an unrestricted user, or every member is on their caseload).
 */
function session_group_scope_error(int $sid, int $actor): ?string {
    if (!caseload_scoped()) return null;
    $q = db()->prepare("SELECT COUNT(*) FROM scheduled_sessions g
        JOIN scheduled_sessions s ON s.id = ? AND s.group_uid IS NOT NULL AND g.group_uid = s.group_uid
        JOIN clients c ON c.id = g.client_id
        WHERE g.status = 'Scheduled' AND (c.assigned_to IS NULL OR c.assigned_to <> ?)");
    $q->execute([$sid, $actor]);
    $n = (int)$q->fetchColumn();
    if ($n === 0) return null;
    return 'Nothing was cancelled: ' . ($n === 1 ? 'one client' : $n . ' clients') . ' in this group ' . ($n === 1 ? 'is' : 'are')
        . ' not on your caseload. Cancel your own client\'s session on its own, or ask someone who can see the whole group to cancel it.';
}

/** Cancel every Scheduled session of this session's group. Returns how many. */
function session_cancel_group(int $sid, int $actor): int {
    // A caseload-limited user cannot cancel other caseloads' sessions (4.27.0); callers
    // show session_group_scope_error() first, this is the backstop.
    if (session_group_scope_error($sid, $actor) !== null) return 0;
    $q = db()->prepare("SELECT group_uid FROM scheduled_sessions WHERE id = ? AND status = 'Scheduled'");
    $q->execute([$sid]);
    $g = $q->fetchColumn();
    if (!$g) return 0;
    $ids = db()->prepare("SELECT id FROM scheduled_sessions WHERE group_uid = ? AND status = 'Scheduled'");
    $ids->execute([$g]);
    return session_cancel_many(array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN)), $actor, 'whole group');
}

/** Cancel the given sessions (each claimed once); clients and instructors are told. */
function session_cancel_many(array $ids, int $actor, string $what): int {
    $done = [];
    $claim = db()->prepare("UPDATE scheduled_sessions SET status = 'Cancelled' WHERE id = ? AND status = 'Scheduled'");
    foreach ($ids as $id) { $claim->execute([$id]); if ($claim->rowCount() === 1) $done[] = $id; }
    if (!$done) return 0;
    audit($actor, 'session.cancel', 'session', $done[0], $what . ': ' . count($done) . ' session(s) #' . implode(', #', $done));
    // One cancellation email per client (future sessions only), one notice per instructor.
    $q = db()->prepare('SELECT id, client_id, start_at FROM scheduled_sessions WHERE id IN (' . implode(',', array_fill(0, count($done), '?')) . ')');
    $q->execute($done);
    $byClient = [];
    foreach ($q->fetchAll() as $r) if (strtotime((string)$r['start_at']) > time()) $byClient[(int)$r['client_id']][] = (int)$r['id'];
    foreach ($byClient as $sids) client_session_notice($sids, 'cancelled');
    foreach ($done as $id) session_tell_instructor($id, 'cancelled', $actor, null);
    return count($done);
}

/**
 * Tell the session's instructor (when someone else made the change) with a calendar
 * update for their invite (ics_uid('session', id)). The first name only, as elsewhere.
 */
function session_tell_instructor(int $sid, string $what, int $actor, ?string $oldStart): void {
    try {
        $q = db()->prepare('SELECT s.*, c.name AS client_name, u.email, u.name AS staff_name FROM scheduled_sessions s JOIN clients c ON c.id = s.client_id
            JOIN users u ON u.id = s.user_id AND u.is_active = 1 WHERE s.id = ?');
        $q->execute([$sid]);
        $s = $q->fetch();
        if (!$s || (int)$s['user_id'] === $actor || !filter_var($s['email'], FILTER_VALIDATE_EMAIL)) return;
        $first = preg_split('/\s+/u', trim((string)$s['client_name']))[0] ?? '';
        $st = strtotime((string)$s['start_at']); $en = strtotime((string)$s['end_at']);
        $host = parse_url((string)cfg('base_url'), PHP_URL_HOST) ?: 'localhost';
        $ics = build_ics(ics_uid('session', $sid), 'AT Training: ' . $first, 'Training session with ' . $first . ".\nDetails: " . cfg('base_url') . '/schedule.php#s-' . $sid,
            (string)($s['location'] ?? ''), $st, $en, (string)cfg('mail_from'), (string)$s['email']);
        if ($what === 'cancelled') $ics = str_replace(["METHOD:REQUEST", "STATUS:CONFIRMED"], ["METHOD:CANCEL", "STATUS:CANCELLED"], $ics);
        $ics = str_replace("DTSTAMP:", 'SEQUENCE:' . ((int)$s['ics_sequence'] + ($what === 'cancelled' ? 1 : 0)) . "\r\nDTSTAMP:", $ics);
        $text = $what === 'moved'
            ? "Your training session with {$first} was moved" . ($oldStart ? ' from ' . date('l, F j \a\t g:i A', strtotime($oldStart)) : '') . ' to ' . date('l, F j \a\t g:i A', $st) . ".\n\nThe attached update moves it in your calendar. If your calendar still shows the old time, delete that entry.\n"
            : "Your training session with {$first} on " . date('l, F j \a\t g:i A', $st) . " was cancelled.\n\nThe attachment removes it from your calendar.\n";
        notify_user((int)$s['user_id'], 'Session ' . ($what === 'moved' ? 'moved' : 'cancelled') . ': ' . $first . ', ' . date('D, M j g:i A', $st), 'schedule.php#s-' . $sid);
        send_app_mail_attach((string)$s['email'], 'Session ' . ($what === 'moved' ? 'moved' : 'cancelled') . ' — ' . date('D, M j g:i A', $st), $text,
            [['name' => $what === 'moved' ? 'invite.ics' : 'cancel.ics', 'mime' => 'text/calendar; method=' . ($what === 'moved' ? 'REQUEST' : 'CANCEL'), 'bytes' => $ics]]);
    } catch (Throwable $e) {
        error_log('session_tell_instructor: ' . get_class($e) . ' ' . $e->getCode());
    }
}

/**
 * Mark a Scheduled session Cancelled or No Show (4.0.0: shared by the app and voice). The
 * counselor is told of a no-show, the client of a cancellation still ahead, and the
 * session's instructor when someone else closed it. Returns an error, or null.
 */
function session_set_outcome(int $sid, string $to, int $userId, string $via): ?string {
    if (!in_array($to, ['Cancelled', 'No Show'], true)) return 'Status is not a valid choice.';
    $st = db()->prepare("SELECT s.client_id, s.user_id, s.start_at, c.name AS client_name FROM scheduled_sessions s JOIN clients c ON c.id = s.client_id WHERE s.id = ? AND s.status = 'Scheduled'");
    $st->execute([$sid]);
    $sess = $st->fetch();
    if (!$sess) return 'Session not found or already closed.';
    // As on the website: a session that has not started yet can be cancelled, not marked a no-show.
    if ($to === 'No Show' && strtotime((string)$sess['start_at']) > time()) return 'A session can be marked No Show only once it has started.';
        $claim = db()->prepare("UPDATE scheduled_sessions SET status = ? WHERE id = ? AND status = 'Scheduled'");
        $claim->execute([$to, $sid]);
        if ($claim->rowCount() !== 1) return 'Session was already closed.';
        // The website's codes (schedule.php), so a search of the audit log finds both channels.
        audit($userId, $to === 'Cancelled' ? 'session.cancel' : 'session.no_show', 'session', $sid, $to . ' (' . app_channel_word($via) . ')');
        if ($to === 'No Show') counselor_noshow_notice($sid); // 3.0.41: the counselor is emailed
        if ($to === 'Cancelled' && strtotime((string)$sess['start_at']) > time()) client_session_notice([$sid], 'cancelled');
        // The session's instructor is told when someone else closed it. No calendar
        // cancellation can be sent (no invite UID is stored), so a plain notice says
        // which session it was: the date, the time and the client's first name only.
        $sessInstructor = (int)$sess['user_id'];
        if ($sessInstructor !== $userId) {
            $iu = db()->prepare('SELECT email FROM users WHERE id = ? AND is_active = 1');
            $iu->execute([$sessInstructor]);
            $instructorEmail = $iu->fetchColumn();
            if ($instructorEmail !== false) {
                $sessTs = strtotime((string)$sess['start_at']);
                $firstName = preg_split('/\s+/u', trim((string)$sess['client_name']))[0] ?? '';
                $outcome = $to === 'Cancelled' ? 'cancelled' : 'marked No Show';
                notify_user($sessInstructor, 'Session ' . $outcome . ': ' . $firstName . ', ' . date('D, M j g:i A', $sessTs), 'schedule.php');
                send_app_mail((string)$instructorEmail, 'Session ' . $outcome . ': ' . date('D, M j g:i A', $sessTs),
                    "Your training session with {$firstName} on " . date('l, F j, Y \a\t g:i A', $sessTs) . " was {$outcome}.\n"
                    . ($to === 'Cancelled' ? "\nIf it is in your calendar, remove it there: no calendar update was sent.\n" : ''));
            }
        }
    return null;
}

/** The work log text for a completed session (4.34.0: moved from schedule.php, unchanged, so the
 *  website, the app's API and voice describe a session the same way). A sitting of a group says
 *  so, however it is completed: the invoice line is the only place a group service shows. */
function schedule_log_description(array $sess): string {
    if (!empty($sess['group_uid'])) return 'Group session' . ($sess['notes'] ? ': ' . $sess['notes'] : '');
    return 'Training session' . ($sess['notes'] ? ': ' . $sess['notes'] : '') . ($sess['location'] ? ' (' . $sess['location'] . ')' : '');
}

/** The opening words of a booking review (4.30.0): an authorization review only when a track's
 *  authorization raised one; a double booking or a busy calendar alone is a plain check. */
function schedule_review_prefix(bool $authorization): string {
    return $authorization ? 'Authorization review: ' : 'Check before booking: ';
}

/** The approval message beside the booking warnings (4.30.0; in this file since 4.34.0). It names
 *  the box without saying where it is, because the same words are read in the error summary at
 *  the top and beside the box. */
function schedule_review_message(bool $authorization, array $lines, bool $group = false): string {
    return schedule_review_prefix($authorization) . implode(' ', $lines)
        . ' Review the ' . ($group ? 'tracks' : 'track') . ' and the calendar, then tick "I reviewed these warnings" if this booking is still appropriate.';
}

/** The statuses a session can be booked for (4.11.0; shared since 4.34.0): every open status but
 *  Waitlist, including added ones. The website's Schedule page, the app's client picker
 *  (client_choices' bookable) and the app's booking all use it. */
function schedule_bookable_statuses(): array {
    return array_values(array_diff(client_open_statuses(), ['Waitlist']));
}

/**
 * Read and check the fields the single and group booking forms share (4.35.0: schedule.php's
 * schedule_input(), moved unchanged, so the website and the app's group booking read them the
 * same way). $src is what was posted ($_POST, or the app's input); $p is the group form's "g_"
 * name prefix, so a refused group post never refills the single form ('' for the app). Returns
 * [field errors, values]: nothing is cut, coerced or dropped, and the rules match the app's
 * schedule_session.
 */
function session_booking_input(array $src, string $p, array $user): array {
    $in = fn(string $k): string => is_string($src[$p . $k] ?? null) ? trim($src[$p . $k]) : '';
    $e = [];
    // A year from 2000 to five years ahead, as the app's api_date() and track.php:
    // a year typed as 26 (0026) or 2062 would book, invite and later bill that date.
    $date = valid_date($in('date'), 2000, (int)date('Y') + 5);
    $time = $in('time');
    if ($date === null) $e[$p . 'date'] = 'Enter a valid date with a four-digit year from 2000 to ' . ((int)date('Y') + 5) . '.';
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $time)) $e[$p . 'time'] = 'Enter a valid start time.';
    $startTs = ($date !== null && !isset($e[$p . 'time'])) ? strtotime($date . ' ' . substr($time, 0, 5) . ':00') : false;
    if ($startTs === false && !isset($e[$p . 'date']) && !isset($e[$p . 'time'])) $e[$p . 'date'] = 'Enter a valid date.';
    $duration = $in('duration');
    if (!is_numeric($duration) || (float)$duration < 0.25 || (float)$duration > 12) {
        $e[$p . 'duration'] = 'Enter a duration between 0.25 and 12 hours.';
    }
    $location = $in('location');
    $notes = $in('notes');
    if (mb_strlen($location) > 190) $e[$p . 'location'] = 'Location is too long (190 characters maximum).';
    if (mb_strlen($notes) > 255) $e[$p . 'notes'] = 'Notes are too long (255 characters maximum).';
    $url = $in('meeting_url');
    [$isRemote, $meetingUrl] = session_remote_input(['is_remote' => $in('is_remote'), 'meeting_url' => $url]);
    // A typed link that would otherwise be dropped is refused, so it is never lost unseen.
    if ($url !== '' && $meetingUrl === null) {
        $e[$p . 'meeting_url'] = $isRemote
            ? 'Enter the meeting link as a full web address starting with https:// (500 characters maximum).'
            : 'A meeting link was entered but "Remote / telepractice session" is not ticked. Tick it, or clear the link.';
    }
    // The session must belong to a real, active staff member or nobody would see it.
    $s = db()->prepare('SELECT * FROM users WHERE id = ? AND is_active = 1');
    $s->execute([(int)$in('staff_id') ?: (int)$user['id']]);
    $staff = $s->fetch() ?: null;
    if (!$staff) $e[$p . 'staff_id'] = 'Choose an active instructor.';
    return [$e, [
        'start' => $startTs ?: 0,
        'end' => $startTs ? $startTs + (int)round((float)$duration * 3600) : 0,
        'location' => $location,
        'notes' => $notes,
        'is_remote' => $isRemote,
        'meeting_url' => $meetingUrl,
        'staff' => $staff,
        // An instructor limited to their own caseload never sees (or can complete)
        // a session for a client assigned to someone else.
        'staff_scoped' => $staff ? resolve_perms($staff)['scoped'] : false,
    ]];
}

/** Whether a Scheduled session not yet checked in can be checked in now (from 30 minutes before
 *  its start to 12 hours after), for schedule.php's Check in button. */
function session_check_in_open(array $s): bool {
    if (($s['status'] ?? '') !== 'Scheduled' || !empty($s['checked_in_at'])) return false;
    $start = strtotime((string)$s['start_at']);
    return $start !== false && $start <= time() + 30 * 60 && $start >= time() - 12 * 3600;
}

/**
 * Record when the client arrived (4.36.0: moved from the apps' check_in_session, shared with
 * schedule.php's Check in). The session must be Scheduled (and on $scopeUser's caseload when
 * given) and its start within the window: 30 minutes before to 12 hours after; an offline
 * check-in from the apps ($atTs, when it was tapped) must be believable (no earlier than 2 hours
 * before the start or later than 12 hours after it, not in the future, received within 7 days).
 * The first check-in is kept. Audited session.checkin with the channel ('mobile' or 'web').
 * Returns ['ok', 'error', 'status', 'checked_in_at', 'client_name', 'message'].
 */
function session_check_in(int $sid, int $actor, ?int $scopeUser, ?int $atTs, string $channel): array {
    $no = fn(string $e, int $st): array => ['ok' => false, 'error' => $e, 'status' => $st, 'checked_in_at' => null, 'client_name' => null, 'message' => null];
    $st = db()->prepare("SELECT s.id, s.start_at, s.checked_in_at, c.name AS client_name FROM scheduled_sessions s JOIN clients c ON c.id = s.client_id
        WHERE s.id = ? AND s.status = 'Scheduled'" . ($scopeUser !== null ? ' AND c.assigned_to = ?' : ''));
    $st->execute($scopeUser !== null ? [$sid, $scopeUser] : [$sid]);
    $sess = $st->fetch();
    if (!$sess) return $no('Session not found or already closed.', 404);
    if ($sess['checked_in_at'] !== null) return $no('Already checked in at ' . date('g:i A', strtotime((string)$sess['checked_in_at'])) . '.', 409);
    $start = strtotime((string)$sess['start_at']);
    if ($atTs !== null) {
        if ($atTs > time() + 5 * 60) return $no('The check-in time is in the future, so it was not recorded. Check the ' . app_device_word() . '\'s clock, then check the client in again.', 422);
        if ($atTs < time() - 7 * 86400) return $no('That check-in was made more than 7 days ago, so it can no longer be recorded. Record the session\'s outcome instead.', 422);
        if ($atTs < $start - 2 * 3600 || $atTs > $start + 12 * 3600) return $no('The check-in time is not within 2 hours before to 12 hours after the session start, so it was not recorded. Record the session\'s outcome instead.', 422);
    } else {
        if ($start > time() + 30 * 60) return $no('That session starts at ' . date('g:i A', $start) . ' on ' . date_words('M j', $start) . '; check-in opens 30 minutes before it.', 422);
        if ($start < time() - 12 * 3600) return $no('That session was scheduled more than 12 hours ago, so it can no longer be checked in. Record its outcome instead.', 422);
    }
    // Claim: two taps, or a colleague checking in meanwhile, record the first arrival only.
    $claim = db()->prepare('UPDATE scheduled_sessions SET checked_in_at = ' . ($atTs !== null ? '?' : 'NOW()') . ' WHERE id = ? AND checked_in_at IS NULL');
    $claim->execute($atTs !== null ? [date('Y-m-d H:i:s', $atTs), $sid] : [$sid]);
    $at = db()->prepare('SELECT checked_in_at FROM scheduled_sessions WHERE id = ?');
    $at->execute([$sid]);
    $checkedIn = (string)$at->fetchColumn();
    if ($claim->rowCount() !== 1) return $no('Already checked in at ' . date('g:i A', strtotime($checkedIn)) . '.', 409);
    audit($actor, 'session.checkin', 'session', $sid, app_channel_word($channel) . ($atTs !== null ? ', offline at ' . date('Y-m-d H:i', $atTs) : ''));
    return ['ok' => true, 'error' => null, 'status' => 200, 'checked_in_at' => $checkedIn, 'client_name' => (string)$sess['client_name'],
        'message' => $sess['client_name'] . ' checked in at ' . date('g:i A', strtotime($checkedIn)) . '.'];
}

/**
 * 4.49.0: the Schedule page's closed sessions (Completed, No Show or Cancelled), newest first,
 * moved here so the apps list the same rows (closed_sessions in inc/api_449.php). $scopeUser:
 * the user whose caseload limits the list, null for everyone's. $f: what the apps can narrow it
 * by: client (a client id), office (the client's office id), status (one closed status), from
 * and to (the days the sessions started on) and mine (the instructor's user id). The WHERE and
 * its values, for the rows and for their count.
 */
function schedule_closed_where(?int $scopeUser, array $f = []): array {
    $where = "s.status <> 'Scheduled'"; $args = [];
    if ($scopeUser !== null) { $where .= ' AND c.assigned_to = ?'; $args[] = $scopeUser; }
    if (!empty($f['client'])) { $where .= ' AND s.client_id = ?'; $args[] = (int)$f['client']; }
    if (!empty($f['office'])) { $where .= ' AND c.office_id = ?'; $args[] = (int)$f['office']; }
    if (!empty($f['status'])) { $where .= ' AND s.status = ?'; $args[] = (string)$f['status']; }
    if (!empty($f['from'])) { $where .= ' AND s.start_at >= ?'; $args[] = $f['from'] . ' 00:00:00'; }
    if (!empty($f['to'])) { $where .= ' AND s.start_at <= ?'; $args[] = $f['to'] . ' 23:59:59'; }
    if (!empty($f['mine'])) { $where .= ' AND s.user_id = ?'; $args[] = (int)$f['mine']; }
    return [$where, $args];
}
/** The rows, as schedule.php's session_row() reads them: the latest 30 unless told otherwise. */
function schedule_closed_sessions(?int $scopeUser, array $f = [], int $limit = 30, int $offset = 0): array {
    [$where, $args] = schedule_closed_where($scopeUser, $f);
    $q = db()->prepare("SELECT s.*, c.name AS client_name, c.time_zone AS client_time_zone, c.state AS client_state, c.office_id AS client_office_id, u.name AS staff_name, t.title AS track_title
        FROM scheduled_sessions s JOIN clients c ON c.id = s.client_id
        LEFT JOIN users u ON u.id = s.user_id LEFT JOIN training_tracks t ON t.id = s.track_id
        WHERE " . $where . " ORDER BY s.start_at DESC, s.id DESC LIMIT " . max(1, $limit) . ($offset > 0 ? ' OFFSET ' . $offset : ''));
    $q->execute($args);
    return $q->fetchAll();
}
/** How many closed sessions match in all. */
function schedule_closed_total(?int $scopeUser, array $f = []): int {
    [$where, $args] = schedule_closed_where($scopeUser, $f);
    $q = db()->prepare('SELECT COUNT(*) FROM scheduled_sessions s JOIN clients c ON c.id = s.client_id WHERE ' . $where);
    $q->execute($args);
    return (int)$q->fetchColumn();
}

/**
 * 4.49.0: several ended sessions recorded as No Show or Cancelled at once (4.0.0), moved from
 * schedule.php so the apps' close_sessions does the same. Only a one-to-one session that has
 * ended and is still Scheduled, on the caller's caseload when they are limited to it; each goes
 * through session_set_outcome(), so the notices and the audit row are those of a single one.
 * Completed sessions are recorded one by one, because each logs hours. At most 200 ids.
 * $via: the audit line's channel. Returns ['to', 'done' => [ids], 'skipped' => [id => why]]:
 * why is 'missing' (no ended one-to-one session with that id), 'scope' (not on the caller's
 * caseload) or session_set_outcome()'s own sentence.
 */
function sessions_bulk_outcome(array $ids, string $to, int $userId, string $via = 'website, several at once'): array {
    $to = $to === 'Cancelled' ? 'Cancelled' : 'No Show';
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $done = []; $skipped = [];
    foreach (array_slice($ids, 0, 200) as $sid) {
        $own = db()->prepare("SELECT c.assigned_to FROM scheduled_sessions s JOIN clients c ON c.id = s.client_id WHERE s.id = ? AND s.end_at < NOW() AND s.group_uid IS NULL");
        $own->execute([$sid]);
        $owner = $own->fetchColumn();
        if ($owner === false) { $skipped[$sid] = 'missing'; continue; }
        if (caseload_scoped() && (int)$owner !== $userId) { $skipped[$sid] = 'scope'; continue; }
        $why = session_set_outcome($sid, $to, $userId, $via);
        if ($why === null) $done[] = $sid; else $skipped[$sid] = $why;
    }
    return ['to' => $to, 'done' => $done, 'skipped' => $skipped];
}
/** What is said afterwards (schedule.php and the apps). */
function sessions_bulk_message(int $done, int $failed, string $to): string {
    return $done ? $done . ' session' . ($done === 1 ? '' : 's') . ' recorded as ' . $to . '.' . ($failed ? ' ' . $failed . ' could not be (already recorded, or not on your caseload).' : '') : 'Nothing was recorded: choose at least one session.';
}
/** The ended sessions that can be chosen for it: still Scheduled, ended, not a sitting of a group
 *  (schedule.php's $bulkable), oldest first. $scopeUser as schedule_closed_sessions(). */
function sessions_bulkable(?int $scopeUser): array {
    $q = db()->prepare("SELECT s.id, s.client_id, s.start_at, s.end_at, c.name AS client_name FROM scheduled_sessions s JOIN clients c ON c.id = s.client_id
        WHERE s.status = 'Scheduled' AND s.end_at < NOW() AND s.group_uid IS NULL" . ($scopeUser !== null ? ' AND c.assigned_to = ?' : '') . ' ORDER BY s.start_at');
    $q->execute($scopeUser !== null ? [$scopeUser] : []);
    return $q->fetchAll();
}
