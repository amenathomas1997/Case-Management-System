<?php
/**
 * What a session also changes, drafted with its case note (4.46.0). The note generator already
 * returned the note's sections, check questions and the client's homework; asked for "updates" it
 * also drafts, from the same notes or recording transcript:
 *   - progress on the client's open goals that the session worked on,
 *   - follow-up tasks for the staff member (things they said they would do),
 *   - and, for a recording made in an app, the session's hours (its length, to the quarter hour).
 * Nothing is saved by the generator. Staff review every draft in the note form, change or untick
 * it, and it is saved with the note: goal progress and tasks in the note's own transaction, the
 * hours right after it (hours that cannot be logged never stop the note from being saved).
 * Shared by api.php (ai_generate_note, add_note) and the website's two note forms (client.php,
 * track.php). The website has no recording, so it drafts goals and tasks only; the track page's
 * own form already logs the hours.
 */

/** The most open goals the generator is shown, and the most goal entries one note may record. */
const SESSION_UPDATE_MAX_GOALS = 20;
/** The most follow-up tasks one note may add (as homework: 10). */
const SESSION_UPDATE_MAX_TASKS = 10;
/** A drafted progress note is cut to this length; staff may write a longer one (a TEXT column). */
const SESSION_UPDATE_NOTE_CHARS = 1000;

/**
 * The client's open goals (not Achieved) on their Active training tracks, the note's own track
 * first, then by target date: [id, goal, track_id, track, status, pct]. At most
 * SESSION_UPDATE_MAX_GOALS.
 */
function session_update_goals(int $clientId, ?int $firstTrackId = null): array {
    $q = db()->prepare("SELECT g.id, g.specific_goal, g.status, g.progress_pct, g.track_id, t.title AS track_title
        FROM smart_goals g JOIN training_tracks t ON t.id = g.track_id
        WHERE t.client_id = ? AND t.status = 'Active' AND g.status <> 'Achieved'
        ORDER BY (g.track_id = ?) DESC, g.target_date IS NULL, g.target_date, g.id LIMIT " . SESSION_UPDATE_MAX_GOALS);
    $q->execute([$clientId, (int)$firstTrackId]);
    $out = [];
    foreach ($q->fetchAll() as $g) {
        $out[] = ['id' => (int)$g['id'], 'goal' => trim((string)$g['specific_goal']), 'track_id' => (int)$g['track_id'],
            'track' => (string)$g['track_title'], 'status' => (string)$g['status'], 'pct' => (int)$g['progress_pct']];
    }
    return $out;
}

/**
 * What the note generator is told when updates are asked for: [the extra keys of the JSON shape,
 * the rules for them (added to the instructions), the numbered goals (added after the notes, so
 * the client's identifiers in them are redacted as the notes' are)].
 */
function session_update_prompt(array $goals, bool $withHours): array {
    $shape = ',"goals":[{"goal":1,"status":"In Progress","progress_pct":50,"note":"..."}],"tasks":[{"title":"...","due":"YYYY-MM-DD"}]'
        . ($withHours ? ',"hours_description":"..."' : '');
    $rules = ' "goals" lists only those of the client\'s numbered goals (given after the notes) that the notes show work on: "goal" is the goal\'s number, '
        . '"status" is Not Started, In Progress or Achieved and "progress_pct" is a whole number from 0 to 100, both as they stand after this session, '
        . 'and "note" is one or two sentences, drawn only from the notes, saying what was done toward the goal. '
        . 'Move the percent only as far as the notes support; when they show no change, keep the goal\'s current status and percent. '
        . 'Leave out every goal the notes do not mention (empty array if none). '
        . '"tasks" lists what the staff member, not the client, said they would do after the session (for example send a document, order equipment or call the counselor), '
        . 'taken only from the notes (empty array if none); "due" is a date written YYYY-MM-DD only when the notes give one, otherwise "".'
        . ($withHours ? ' "hours_description" is one plain sentence of at most 200 characters saying what the session covered, for the hours on the invoice.' : '');
    if (!$goals) return [$shape, $rules, "\n\nThe client has no open goals."];
    $list = "\n\nThe client's goals:";
    foreach ($goals as $i => $g) {
        $list .= "\n" . ($i + 1) . '. ' . preg_replace('/\s+/u', ' ', (string)$g['goal']) . ' (now ' . $g['status'] . ', ' . (int)$g['pct'] . '% complete)';
    }
    return [$shape, $rules, $list];
}

/**
 * The generator's reply read for updates: ['goal_updates' => [...], 'tasks' => [...],
 * 'hours_description' => string]. Anything that cannot be used is left out, never guessed: a goal
 * number that is not in the list, a status that is not one of the three (the goal's own is kept),
 * a percent that is not 0 to 100 (the goal's own is kept), a due date that is not a real day from
 * today on. A goal drafted with no change and no note says nothing, so it is left out.
 */
function session_update_parse(array $j, array $goals, bool $withHours): array {
    $raw = function ($v) use (&$raw): string {
        if (is_array($v)) return trim(implode(' ', array_filter(array_map($raw, array_values($v)), fn($s) => $s !== '')));
        return (is_string($v) || is_int($v) || is_float($v)) ? trim((string)$v) : '';
    };
    // The notes go to the provider with names replaced by tags ([CLIENT]); a tag the reply repeats
    // must not land in a task, a goal's history or an invoice line, so it is put into plain words.
    $str = fn($v): string => session_update_plain_names($raw($v));
    $goalOut = []; $seen = [];
    if (isset($j['goals']) && is_array($j['goals'])) {
        foreach ($j['goals'] as $row) {
            if (!is_array($row)) continue;
            $n = $row['goal'] ?? null;
            if (is_string($n) && preg_match('/^\d+$/', trim($n))) $n = (int)trim($n);
            if (!is_int($n) || !isset($goals[$n - 1]) || isset($seen[$n])) continue;
            $g = $goals[$n - 1];
            $status = in_array($row['status'] ?? null, GOAL_STATUSES, true) ? (string)$row['status'] : $g['status'];
            $pct = $row['progress_pct'] ?? null;
            if (is_float($pct) && floor($pct) === $pct) $pct = (int)$pct;
            if (is_string($pct) && preg_match('/^\d{1,3}$/', trim($pct))) $pct = (int)trim($pct);
            if (!is_int($pct) || $pct < 0 || $pct > 100) $pct = $g['pct'];
            if ($status === 'Achieved') $pct = 100;
            $note = mb_substr($str($row['note'] ?? ''), 0, SESSION_UPDATE_NOTE_CHARS);
            if ($status === $g['status'] && $pct === $g['pct'] && $note === '') continue;
            $seen[$n] = true;
            $goalOut[] = ['goal_id' => $g['id'], 'goal' => $g['goal'], 'track_id' => $g['track_id'], 'track' => $g['track'],
                'current_status' => $g['status'], 'current_pct' => $g['pct'], 'status' => $status, 'progress_pct' => $pct, 'note' => $note];
        }
    }
    $taskOut = [];
    if (isset($j['tasks']) && is_array($j['tasks'])) {
        foreach ($j['tasks'] as $row) {
            if (!is_array($row)) continue;
            $title = $str($row['title'] ?? ''); if ($title === '') continue;
            $due = valid_date($str($row['due'] ?? '')) ?? '';
            if ($due !== '' && $due < date('Y-m-d')) $due = '';
            $taskOut[] = ['title' => mb_substr($title, 0, 190), 'due' => $due];
            if (count($taskOut) >= SESSION_UPDATE_MAX_TASKS) break;
        }
    }
    return ['goal_updates' => $goalOut, 'tasks' => $taskOut,
        'hours_description' => $withHours ? mb_substr(preg_replace('/\s+/u', ' ', $str($j['hours_description'] ?? '')), 0, 200) : ''];
}

/** Name tags from the redacted prompt in plain words: "[CLIENT] read the page" becomes "The client read the page". */
function session_update_plain_names(string $text): string {
    if (!str_contains($text, '[')) return $text;
    $text = str_replace(['[CLIENT]', '[GUARDIAN]', '[COUNSELOR]', '[STAFF]'], ['the client', 'the guardian', 'the counselor', 'the instructor'], $text);
    // At the start of the text, and after a full stop, the word begins a sentence.
    return (string)preg_replace_callback('/(^|[.!?]\s+)the (client|guardian|counselor|instructor)\b/u', fn($m) => $m[1] . 'The ' . $m[2], $text);
}

/** The goals with these ids that belong to this client's training tracks, by id (with the goal's text and track). */
function session_update_client_goals(int $clientId, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!$ids) return [];
    $q = db()->prepare('SELECT g.id, g.specific_goal, g.status, g.progress_pct, g.track_id, t.title AS track_title
        FROM smart_goals g JOIN training_tracks t ON t.id = g.track_id
        WHERE t.client_id = ? AND g.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $q->execute(array_merge([$clientId], $ids));
    $out = [];
    foreach ($q->fetchAll() as $g) $out[(int)$g['id']] = $g;
    return $out;
}

/**
 * add_note's goal_updates and tasks from an app, checked before anything is saved:
 * [values, null, null] or [null, the field, the refusal]. The fields are numbered from 1 among
 * the rows sent (goal_1, goal_status_1, goal_pct_1, goal_note_1, task_title_1, task_due_1), as
 * homework's hw_due_1 is. values: ['goals' => [[goal_id, status, pct, note]], 'tasks' => [[title, due]]].
 */
function session_update_input(array $input, int $clientId): array {
    $goals = []; $tasks = []; $gone = 0;
    $rawGoals = $input['goal_updates'] ?? null;
    if ($rawGoals !== null) {
        if (!is_array($rawGoals) || !array_is_list($rawGoals)) return [null, 'goal_updates', 'Goal progress (goal_updates) must be a list.'];
        if (count($rawGoals) > SESSION_UPDATE_MAX_GOALS) return [null, 'goal_updates', 'Goal progress: a note can record progress on at most ' . SESSION_UPDATE_MAX_GOALS . ' goals. Turn some off and try again.'];
        $ids = [];
        foreach ($rawGoals as $row) if (is_array($row) && (is_int($row['goal_id'] ?? null) || (is_string($row['goal_id'] ?? null) && ctype_digit($row['goal_id'])))) $ids[] = (int)$row['goal_id'];
        $own = session_update_client_goals($clientId, $ids);
        // A goal deleted since the draft (a note kept offline for days) must not refuse the whole
        // note for good: it is left out and counted, and the saved message says so. A goal that
        // exists on someone else's record is still refused.
        $exists = [];
        $uniq = array_values(array_unique($ids));
        if ($uniq) {
            $eq = db()->prepare('SELECT id FROM smart_goals WHERE id IN (' . implode(',', array_fill(0, count($uniq), '?')) . ')');
            $eq->execute($uniq);
            $exists = array_flip(array_map('intval', $eq->fetchAll(PDO::FETCH_COLUMN)));
        }
        $n = 0; $seen = [];
        foreach ($rawGoals as $row) {
            $n++;
            $gid = is_array($row) && (is_int($row['goal_id'] ?? null) || (is_string($row['goal_id'] ?? null) && ctype_digit($row['goal_id']))) ? (int)$row['goal_id'] : 0;
            if ($gid > 0 && !isset($exists[$gid])) { $gone++; continue; }
            if ($gid <= 0 || !isset($own[$gid])) return [null, 'goal_' . $n, 'Goal ' . $n . ': that goal is not one of this client\'s goals. Turn it off, then record its progress on the track.'];
            if (isset($seen[$gid])) return [null, 'goal_' . $n, 'Goal ' . $n . ': the same goal is in the list twice. Turn one of them off.'];
            $seen[$gid] = true;
            $status = $row['status'] ?? null;
            if (!is_string($status) || !in_array($status, GOAL_STATUSES, true)) return [null, 'goal_status_' . $n, 'Goal ' . $n . ' status: choose Not Started, In Progress or Achieved.'];
            $pct = $row['progress_pct'] ?? null;
            if (is_float($pct) && floor($pct) === $pct) $pct = (int)$pct;
            if (is_string($pct) && preg_match('/^\d{1,3}$/', trim($pct))) $pct = (int)trim($pct);
            if (!is_int($pct) || $pct < 0 || $pct > 100) return [null, 'goal_pct_' . $n, 'Goal ' . $n . ' percent complete: enter a whole number from 0 to 100.'];
            $note = $row['note'] ?? '';
            if (!is_string($note)) return [null, 'goal_note_' . $n, 'Goal ' . $n . ' progress note: it must be written as text.'];
            $note = trim($note);
            if (strlen($note) > 65535) return [null, 'goal_note_' . $n, 'Goal ' . $n . ' progress note: it is too long to save. Shorten it.'];
            // expected_status and expected_pct: where the goal stood when the entry was drafted (the
            // apps send what the draft showed). When the goal has changed since, the entry goes into
            // its history and the newer progress is kept, as update_goal does for an offline entry.
            $exp = null;
            if (is_string($row['expected_status'] ?? null) && (is_int($row['expected_pct'] ?? null) || (is_string($row['expected_pct'] ?? null) && ctype_digit($row['expected_pct']))))
                $exp = [$row['expected_status'], (int)$row['expected_pct']];
            $goals[] = ['goal_id' => $gid, 'status' => $status, 'pct' => $pct, 'note' => $note, 'expected' => $exp];
        }
    }
    $rawTasks = $input['tasks'] ?? null;
    if ($rawTasks !== null) {
        if (!is_array($rawTasks) || !array_is_list($rawTasks)) return [null, 'tasks', 'Follow-up tasks (tasks) must be a list.'];
        if (count($rawTasks) > SESSION_UPDATE_MAX_TASKS) return [null, 'tasks', 'Follow-up tasks: a note can add at most ' . SESSION_UPDATE_MAX_TASKS . ' tasks. Turn some off and try again.'];
        $maxYear = (int)date('Y') + 5; $n = 0;
        foreach ($rawTasks as $row) {
            $n++;
            $title = is_array($row) && is_string($row['title'] ?? null) ? trim($row['title']) : null;
            if ($title === null || $title === '') return [null, 'task_title_' . $n, 'Task ' . $n . ' title: say what needs doing, or turn the task off.'];
            if (mb_strlen($title) > 190) return [null, 'task_title_' . $n, 'Task ' . $n . ' title: it is too long (190 characters maximum).'];
            $dueIn = $row['due'] ?? '';
            if (!is_string($dueIn)) return [null, 'task_due_' . $n, 'Task ' . $n . ' due date: it must be written as a date.'];
            $due = null;
            if (trim($dueIn) !== '') {
                $due = valid_date(trim($dueIn), 2000, $maxYear);
                if ($due === null) return [null, 'task_due_' . $n, 'Task ' . $n . ' due date: enter a valid date with a four-digit year from 2000 to ' . $maxYear . ', or clear it.'];
            }
            $tasks[] = ['title' => $title, 'due' => $due];
        }
    }
    return [['goals' => $goals, 'tasks' => $tasks, 'gone' => $gone], null, null];
}

/**
 * Save the reviewed goal progress and tasks, inside the note's transaction (the caller's), so the
 * note and these are saved together or not at all. Returns ['goals' => recorded, 'tasks' => added,
 * 'kept' => goals left as they were]. A goal that someone marked Achieved since the draft is left
 * as it is (counted in 'kept'): an entry drafted before that must not reopen it. The percent
 * follows the status at the extremes, as everywhere progress is recorded: Achieved is 100, and a
 * goal moved to Not Started with its percent untouched goes to 0. $via is the audit entries'
 * ending (the apps' api_via_suffix(); '' on the website). Tasks are the staff member's own, linked
 * to the client.
 */
function session_update_save(int $clientId, array $values, int $userId, string $via = ''): array {
    $done = ['goals' => 0, 'tasks' => 0, 'kept' => 0, 'newer' => 0, 'gone' => (int)($values['gone'] ?? 0)];
    $goalIds = array_values(array_unique(array_map(fn($u) => (int)$u['goal_id'], $values['goals'] ?? [])));
    if ($goalIds) {
        // The goals' tracks are locked first, lowest id first, as logging hours locks a track
        // before anything on it: two saves for one client wait for each other instead of deadlocking.
        $tq = db()->prepare('SELECT DISTINCT t.id FROM training_tracks t JOIN smart_goals g ON g.track_id = t.id WHERE t.client_id = ? AND g.id IN ('
            . implode(',', array_fill(0, count($goalIds), '?')) . ') ORDER BY t.id');
        $tq->execute(array_merge([$clientId], $goalIds));
        foreach ($tq->fetchAll(PDO::FETCH_COLUMN) as $tid) db()->prepare('SELECT id FROM training_tracks WHERE id = ? FOR UPDATE')->execute([(int)$tid]);
    }
    foreach ($values['goals'] ?? [] as $u) {
        $q = db()->prepare('SELECT g.status, g.progress_pct FROM smart_goals g JOIN training_tracks t ON t.id = g.track_id WHERE g.id = ? AND t.client_id = ? FOR UPDATE');
        $q->execute([(int)$u['goal_id'], $clientId]);
        $cur = $q->fetch();
        if (!$cur) { $done['gone']++; continue; }
        if ($cur['status'] === 'Achieved' && $u['status'] !== 'Achieved') { $done['kept']++; continue; }
        $pct = (int)$u['pct'];
        if ($u['status'] === 'Achieved') $pct = 100;
        $note = ($u['note'] ?? '') !== '' ? $u['note'] : null;
        $exp = $u['expected'] ?? null;
        if (is_array($exp) && ((string)$exp[0] !== (string)$cur['status'] || (int)$exp[1] !== (int)$cur['progress_pct'])) {
            // Someone recorded progress on this goal after the entry was drafted: the entry is
            // kept in the goal's history and the newer progress stands.
            db()->prepare('INSERT INTO goal_progress (goal_id, progress_pct, status, note, recorded_by) VALUES (?,?,?,?,?)')
                ->execute([(int)$u['goal_id'], $pct, $u['status'], $note, $userId]);
            audit($userId, 'goal.status', 'goal', (int)$u['goal_id'], $u['status'] . ' ' . $pct . '%, with a case note' . ($via !== '' ? substr($via, 0, -1) . '; history only, the goal had changed since)' : ' (history only, the goal had changed since)'));
            $done['newer']++;
            continue;
        }
        if ($u['status'] === 'Not Started' && $cur['status'] !== 'Not Started' && $pct === (int)$cur['progress_pct']) $pct = 0;
        db()->prepare('UPDATE smart_goals SET status = ?, progress_pct = ? WHERE id = ?')->execute([$u['status'], $pct, (int)$u['goal_id']]);
        db()->prepare('INSERT INTO goal_progress (goal_id, progress_pct, status, note, recorded_by) VALUES (?,?,?,?,?)')
            ->execute([(int)$u['goal_id'], $pct, $u['status'], $note, $userId]);
        audit($userId, 'goal.status', 'goal', (int)$u['goal_id'], $u['status'] . ' ' . $pct . '%, with a case note' . $via);
        $done['goals']++;
    }
    foreach ($values['tasks'] ?? [] as $t) {
        db()->prepare('INSERT INTO tasks (title, details, client_id, referral_id, due_date, assigned_to, created_by, auto_key) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([mb_substr((string)$t['title'], 0, 190), null, $clientId, null, $t['due'] ?? null, $userId, $userId, null]);
        $done['tasks']++;
    }
    if ($done['tasks']) audit($userId, 'task.add', 'client', $clientId, $done['tasks'] . ' from case note' . $via);
    return $done;
}

/** What saving them adds to "Note saved." (with its leading space; '' when nothing was saved or kept). $hours: the hours logged with the note, if any. */
function session_update_words(array $done, ?float $hours = null): string {
    $s = '';
    if (!empty($done['goals'])) $s .= ' Progress recorded on ' . $done['goals'] . ' goal' . ($done['goals'] === 1 ? '' : 's') . '.';
    if (!empty($done['kept'])) $s .= ' ' . $done['kept'] . ' goal' . ($done['kept'] === 1 ? ' was' : 's were') . ' marked Achieved since the draft and left as ' . ($done['kept'] === 1 ? 'it is' : 'they are') . '.';
    if (!empty($done['newer'])) $s .= ' ' . $done['newer'] . ' goal' . ($done['newer'] === 1 ? ' has' : 's have') . ' newer progress recorded since the draft, so your entry was added to ' . ($done['newer'] === 1 ? 'its' : 'their') . ' history and the newer progress was kept.';
    if (!empty($done['gone'])) $s .= ' ' . $done['gone'] . ' goal' . ($done['gone'] === 1 ? ' has' : 's have') . ' been removed since the draft, so no progress was recorded on ' . ($done['gone'] === 1 ? 'it' : 'them') . '.';
    if (!empty($done['tasks'])) $s .= ' ' . $done['tasks'] . ' task' . ($done['tasks'] === 1 ? '' : 's') . ' added to your tasks.';
    if ($hours !== null) $s .= ' ' . fmt_hours($hours) . ' logged.';
    return $s;
}

/* ---------- The session's hours, from a recording made in an app ---------- */

/** A recording's length as hours to the nearest quarter (as a completed session's), null when it rounds to none (under 8 minutes). */
function session_update_hours_for(int $seconds): ?float {
    $h = round($seconds / 3600 * 4) / 4;
    return $h > 0 ? min(24.0, $h) : null;
}

/**
 * 4.49.0: the note that goes with suggested hours when the track already has hours that day
 * ("1.5 hours are already logged on this track for that day. These hours would be added to
 * them."), or null. All of that day's hours on the track are counted, invoiced ones too.
 */
function session_update_added_note(int $trackId, string $date): ?string {
    $q = db()->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(hours), 0) AS total FROM work_logs WHERE track_id = ? AND work_date = ?');
    $q->execute([$trackId, $date]);
    $row = $q->fetch();
    if (!$row || (int)$row['n'] === 0) return null;
    $words = fmt_hours((float)$row['total']);
    return $words . (str_ends_with($words, ' hour') ? ' is' : ' are') . ' already logged on this track for that day. These hours would be added to them.';
}

/**
 * The hours the generator suggests for a recording: ['hours' => [hours, date, description] or
 * null, 'note' => a sentence, or null]. None for a note written for a session on the schedule
 * (its hours are logged when the session is completed), without a track, for a track that is not
 * active, or for a recording under 8 minutes (the last two say why in 'note', 4.48.3).
 * 4.49.0: hours already logged on the track that day no longer stop the suggestion (a session
 * split over two recordings got hours for the first only): the hours are suggested, and 'note'
 * says how many are already logged and that these would be added to them.
 */
function session_update_hours_suggest(int $clientId, int $trackId, bool $forSession, int $seconds, string $date, string $description): array {
    $none = ['hours' => null, 'note' => null];
    if ($forSession || $trackId <= 0 || $seconds < 1) return $none;
    $t = db()->prepare("SELECT id FROM training_tracks WHERE id = ? AND client_id = ? AND status = 'Active'");
    $t->execute([$trackId, $clientId]);
    // 4.48.3: these two say why, so the apps are never silent about a recording's hours.
    if (!$t->fetchColumn()) return ['hours' => null, 'note' => 'This track is not active, so no hours are suggested from the recording.'];
    $hours = session_update_hours_for($seconds);
    if ($hours === null) return ['hours' => null, 'note' => 'The recording is under 8 minutes, so no hours are suggested from it.'];
    return ['hours' => ['hours' => $hours, 'date' => $date, 'description' => $description], 'note' => session_update_added_note($trackId, $date)];
}

/**
 * add_note's hours object from an app, checked before the note is saved: [values, null, null] or
 * [null, the field, the refusal]. values: [hours, description].
 */
function session_update_hours_input(mixed $raw): array {
    if (!is_array($raw) || array_is_list($raw)) return [null, 'hours', 'The session\'s hours (session_hours) must be an object with hours and description.'];
    $h = $raw['hours'] ?? null;
    if (is_string($h) && is_numeric(trim($h))) $h = (float)trim($h);
    if (!is_int($h) && !is_float($h)) return [null, 'hours', 'Hours: enter the hours worked as a number, such as 1.5, or turn the hours off.'];
    $h = round((float)$h, 2);
    if ($h < 0.01 || $h > 24) return [null, 'hours', 'Hours: enter a number more than 0 and no more than 24, such as 1.5, or turn the hours off.'];
    $d = $raw['description'] ?? null;
    if (!is_string($d) || trim($d) === '') return [null, 'hours_description', 'Hours description: describe the activity, for the hours on the invoice.'];
    if (strlen(trim($d)) > 65535) return [null, 'hours_description', 'Hours description: it is too long to save. Shorten it.'];
    return [['hours' => $h, 'description' => trim($d)], null, null];
}

/**
 * Log a saved note's hours (after the note's transaction; also for a note sent again, whose first
 * send may have stopped before this). Returns [hours logged or null, the sentence saying why not,
 * or null]. Never throws for something staff can fix: the note is already saved, and the sentence
 * says where to log the hours instead. The work log carries the note's replay key ($idem), as a
 * session logged with its note does, so a second send logs nothing twice.
 */
function session_update_note_hours(int $noteId, array $hours, int $userId, ?string $idem, string $viaWord): array {
    [$logged, $why] = session_update_note_hours_try($noteId, $hours, $userId, $idem, $viaWord);
    if ($why === null) return [$logged, null];
    // Hours that were not logged must not be lost when nobody is looking (a note sent later from
    // the offline queue shows no reply): the staff member gets one task for the note, saying why.
    $nq = db()->prepare('SELECT n.client_id, n.subject FROM client_notes n WHERE n.id = ?');
    $nq->execute([$noteId]);
    if ($n = $nq->fetch()) {
        // 4.49.0: said only when a task was really added: a second send of the note finds the
        // task it made the first time (open, or already done), and says nothing about a task.
        $added = false;
        add_task(mb_substr('Log the hours for: ' . (string)$n['subject'], 0, 190), $why . ' The hours asked for: ' . fmt_hours((float)$hours['hours']) . '. Description: ' . (string)$hours['description'],
                (int)$n['client_id'], null, date('Y-m-d'), $userId, $userId, 'note-hours-' . $noteId, $added);
        if ($added) $why .= ' A task was added to your tasks so they are not forgotten.';
    }
    return [null, $why];
}

/** session_update_note_hours() without the reminder task. */
function session_update_note_hours_try(int $noteId, array $hours, int $userId, ?string $idem, string $viaWord): array {
    if ($idem !== null) {
        $seen = db()->prepare('SELECT hours FROM work_logs WHERE idem_key = ? AND created_by = ?');
        $seen->execute([$idem, $userId]);
        if (($h = $seen->fetchColumn()) !== false) return [(float)$h, null];
    }
    $nq = db()->prepare('SELECT n.client_id, n.track_id' . (sessnote_ready() ? ', n.session_id' : ', NULL AS session_id') . ', r.recorded_at
        FROM client_notes n LEFT JOIN note_recordings r ON r.note_id = n.id WHERE n.id = ? AND n.author_id = ?');
    $nq->execute([$noteId, $userId]);
    $note = $nq->fetch();
    $where = ' Log them on the track.';
    if (!$note || $note['recorded_at'] === null) return [null, 'The hours were not logged, because the note has no recording.' . $where];
    if ($note['session_id'] !== null) return [null, 'The hours were not logged with the note: this note is for a session on the schedule, and its hours are logged when the session is completed.'];
    $trackId = (int)($note['track_id'] ?? 0);
    if ($trackId <= 0) return [null, 'The hours were not logged, because the note is not attached to a training track.' . $where];
    $date = date('Y-m-d', strtotime((string)$note['recorded_at']));
    try {
        db()->beginTransaction();
        // The track's row is locked first, so two notes saved at once for the same day see each other.
        $lock = db()->prepare('SELECT status FROM training_tracks WHERE id = ? AND client_id = ? FOR UPDATE');
        $lock->execute([$trackId, (int)$note['client_id']]);
        if ($lock->fetchColumn() === false) { db()->rollBack(); return [null, 'The hours were not logged, because the note\'s training track was not found.' . $where]; }
        // Another send of this same note may have logged them while this one waited for the track
        // (a retry, or the offline queue, racing the first send): those are these hours, logged once.
        // Asked again under the lock, or this send would log the same hours a second time.
        if ($idem !== null) {
            $seen = db()->prepare('SELECT hours FROM work_logs WHERE idem_key = ? AND created_by = ? LOCK IN SHARE MODE');
            $seen->execute([$idem, $userId]);
            if (($h = $seen->fetchColumn()) !== false) { db()->rollBack(); return [(float)$h, null]; }
        }
        // 4.49.0: hours already on the track for that day no longer refuse these: staff were told
        // how many are there and that these are added to them (session_update_added_note()).
        $logId = auto_log_session($trackId, $date, (float)$hours['hours'], (string)$hours['description'], $userId);
        if ($idem !== null) db()->prepare('UPDATE work_logs SET idem_key = ? WHERE id = ?')->execute([$idem, $logId]);
        db()->commit();
    } catch (DomainException $e) {
        if (db()->inTransaction()) db()->rollBack();
        // The track's own sentence, without its ending for the hours form ("nothing was saved"):
        // here the note is saved, and only the hours are not.
        $reason = (string)preg_replace('/;? nothing was saved\.$/', '.', $e->getMessage());
        return [null, 'The note is saved, but its hours were not logged: ' . $reason];
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        // The same key saved by a send that finished first: those are these hours.
        if ($idem !== null && $e instanceof PDOException && (string)($e->errorInfo[0] ?? '') === '23000') {
            $seen = db()->prepare('SELECT hours FROM work_logs WHERE idem_key = ? AND created_by = ?');
            $seen->execute([$idem, $userId]);
            if (($h = $seen->fetchColumn()) !== false) return [(float)$h, null];
        }
        error_log('session_update_note_hours failed: ' . get_class($e) . ' code=' . (string)$e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
        return [null, 'The hours could not be logged.' . $where];
    }
    audit($userId, 'hours.log', 'track', $trackId, (float)$hours['hours'] . ' hrs (' . $viaWord . ', with a case note drafted from a recording)');
    return [(float)$hours['hours'], null];
}

/* ---------- The website's note forms (client.php, track.php) ---------- */

/**
 * The goal and task rows of a posted note form, as the form shows them again: ['goals' => rows,
 * 'tasks' => rows]. A goal row is looked up again by its id (its text is never taken from the
 * form), and one that is not this client's is dropped. Each row has 'include'.
 * 4.49.0: and 'hours', the session's hours suggested from a recording made on the website, when
 * the form has them (session_update_hours_row()).
 */
function session_update_posted(array $post, int $clientId): array {
    $hours = session_update_posted_hours($post);
    return session_update_posted_rows($post, $clientId) + ($hours !== null ? ['hours' => $hours] : []);
}

/**
 * 4.49.0: the suggested hours as the note form's row, ticked: ['include', 'hours' (as typed),
 * 'description', 'date' (the day of the recording), 'track_id' (the track the form showed them for)].
 */
function session_update_hours_row(array $suggested, int $trackId): array {
    return ['include' => true, 'hours' => rtrim(rtrim(number_format((float)$suggested['hours'], 2, '.', ''), '0'), '.'),
        'description' => (string)$suggested['description'], 'date' => (string)$suggested['date'], 'track_id' => $trackId];
}

/** 4.49.0: the hours row of a posted note form (sh_include, sh_hours, sh_description, sh_date, sh_track), or null when it has none. */
function session_update_posted_hours(array $post): ?array {
    if (!is_string($post['sh_hours'] ?? null) || !is_string($post['sh_description'] ?? null)) return null;
    $date = is_string($post['sh_date'] ?? null) ? valid_date($post['sh_date'], 2000, (int)date('Y')) : null;
    return ['include' => ($post['sh_include'] ?? '') === '1', 'hours' => trim($post['sh_hours']), 'description' => $post['sh_description'], 'date' => $date ?? '',
        'track_id' => is_string($post['sh_track'] ?? null) && ctype_digit($post['sh_track']) ? (int)$post['sh_track'] : 0];
}

/** The goal and task rows of session_update_posted(). */
function session_update_posted_rows(array $post, int $clientId): array {
    $text = fn($a, $k) => (is_array($a) && is_string($a[$k] ?? null)) ? $a[$k] : '';
    $goals = [];
    if (is_array($post['gu_goal'] ?? null)) {
        $own = session_update_client_goals($clientId, array_map(fn($v) => is_string($v) && ctype_digit($v) ? (int)$v : 0, $post['gu_goal']));
        foreach ($post['gu_goal'] as $k => $gid) {
            $gid = is_string($gid) && ctype_digit($gid) ? (int)$gid : 0;
            if (!isset($own[$gid])) continue;
            $g = $own[$gid];
            $goals[] = ['goal_id' => $gid, 'goal' => trim((string)$g['specific_goal']), 'track_id' => (int)$g['track_id'], 'track' => (string)$g['track_title'],
                'current_status' => (string)$g['status'], 'current_pct' => (int)$g['progress_pct'],
                'status' => $text($post['gu_status'] ?? null, $k), 'progress_pct' => trim($text($post['gu_pct'] ?? null, $k)), 'note' => $text($post['gu_note'] ?? null, $k),
                // Where the goal stood when the form was drawn ("status|percent"), to keep newer progress.
                'was' => preg_match('/^([A-Za-z ]{1,20})\|(\d{1,3})$/', $text($post['gu_was'] ?? null, $k), $wm) ? [$wm[1], (int)$wm[2]] : null,
                'include' => is_array($post['gu_include'] ?? null) && !empty($post['gu_include'][$k])];
            if (count($goals) >= SESSION_UPDATE_MAX_GOALS) break;
        }
    }
    $tasks = [];
    if (is_array($post['tk_title'] ?? null)) {
        foreach ($post['tk_title'] as $k => $title) {
            if (!is_string($title)) continue;
            $tasks[] = ['title' => $title, 'due' => $text($post['tk_due'] ?? null, $k), 'include' => is_array($post['tk_include'] ?? null) && !empty($post['tk_include'][$k])];
            if (count($tasks) >= SESSION_UPDATE_MAX_TASKS) break;
        }
    }
    return ['goals' => $goals, 'tasks' => $tasks];
}

/** Keep a posted form's goal and task rows for the next page (a refused save), under a session key, for one owner (the client or the track). */
function session_update_hold(string $key, int $ownerId, array $post, int $clientId): void {
    $rows = session_update_posted($post, $clientId);
    if ($rows['goals'] || $rows['tasks'] || isset($rows['hours'])) $_SESSION[$key] = ['owner' => $ownerId, 'rows' => $rows];
}

/** The rows session_update_hold() kept for this owner (once), or null. */
function session_update_held(string $key, int $ownerId): ?array {
    $held = ($_SESSION[$key]['owner'] ?? null) === $ownerId ? ($_SESSION[$key]['rows'] ?? null) : null;
    unset($_SESSION[$key]);
    return is_array($held) ? $held : null;
}

/** The rows a form posted with an AI button (it is shown again in the same request), or null when it had none. */
function session_update_reposted(array $post, int $clientId): ?array {
    $rows = session_update_posted($post, $clientId);
    return $rows['goals'] || $rows['tasks'] || isset($rows['hours']) ? $rows : null;
}

/** The generator's drafts as form rows, every one ticked; null when it drafted none. */
function session_update_rows(array $parsed): ?array {
    $rows = ['goals' => array_map(fn($g) => $g + ['include' => true], $parsed['goal_updates'] ?? []),
        'tasks' => array_map(fn($t) => $t + ['include' => true], $parsed['tasks'] ?? [])];
    return $rows['goals'] || $rows['tasks'] ? $rows : null;
}

/** What the generator's success message adds when it drafted goal progress or tasks (with its leading comma; '' when none). */
function session_update_review_words(?array $rows): string {
    if ($rows === null) return '';
    $what = array_filter([!empty($rows['goals']) ? 'goal progress' : '', !empty($rows['tasks']) ? 'follow-up tasks' : '']);
    return $what ? ', confirm the ' . implode(' and ', $what) : '';
}

/**
 * The ticked rows of a posted form, checked: [values for session_update_save(), the field errors].
 * The error keys are $prefix . 'gu_status_K', 'gu_pct_K', 'tk_due_K' (K is the row's place in the
 * form, from 0, as the homework rows' keys are). A blank percent keeps the goal's own. A ticked
 * task with no title is not added, as a ticked homework row with no title is not.
 */
function session_update_checked(array $rows, string $prefix = ''): array {
    $values = ['goals' => [], 'tasks' => []]; $errs = [];
    $seen = [];
    foreach ($rows['goals'] ?? [] as $k => $g) {
        if (empty($g['include']) || isset($seen[$g['goal_id']])) continue;
        $seen[$g['goal_id']] = true;
        $n = $k + 1;
        $status = in_array($g['status'], GOAL_STATUSES, true) ? $g['status'] : null;
        if ($status === null) $errs[$prefix . 'gu_status_' . $k] = 'Goal ' . $n . ': choose Not Started, In Progress or Achieved.';
        $raw = trim((string)$g['progress_pct']);
        $pct = $raw === '' ? (int)$g['current_pct'] : filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
        if ($pct === false) $errs[$prefix . 'gu_pct_' . $k] = 'Goal ' . $n . ': enter the percent complete as a whole number from 0 to 100, or clear it to keep ' . (int)$g['current_pct'] . '%.';
        $note = trim((string)$g['note']);
        if (strlen($note) > 65535) $errs[$prefix . 'gu_note_' . $k] = 'Goal ' . $n . ': the progress note is too long to save. Shorten it.';
        if ($status !== null && $pct !== false) $values['goals'][] = ['goal_id' => (int)$g['goal_id'], 'status' => $status, 'pct' => (int)$pct, 'note' => $note, 'expected' => $g['was'] ?? null];
    }
    $maxYear = (int)date('Y') + 5;
    foreach ($rows['tasks'] ?? [] as $k => $t) {
        if (empty($t['include']) || trim((string)$t['title']) === '') continue;
        $due = null;
        if (trim((string)$t['due']) !== '') {
            $due = valid_date(trim((string)$t['due']), 2000, $maxYear);
            if ($due === null) { $errs[$prefix . 'tk_due_' . $k] = 'Task ' . ($k + 1) . ': enter a valid due date with a four-digit year from 2000 to ' . $maxYear . ', or clear it.'; continue; }
        }
        $values['tasks'][] = ['title' => mb_substr(trim((string)$t['title']), 0, 190), 'due' => $due];
    }
    // 4.49.0: the session's hours, when their box is checked: the same limits as the apps' (session_update_hours_input()).
    $h = $rows['hours'] ?? null;
    if (is_array($h) && !empty($h['include'])) {
        $raw = trim((string)$h['hours']);
        $n = preg_match('/^(?:\d{1,2}(?:\.\d{0,4})?|\.\d{1,4})$/', $raw) ? round((float)$raw, 2) : null;
        if ($n === null || $n < 0.01 || $n > 24) $errs[$prefix . 'sh_hours'] = 'Hours worked: enter a number more than 0 and no more than 24, such as 1.5, or uncheck Log this session\'s hours.';
        $d = trim((string)$h['description']);
        if ($d === '') $errs[$prefix . 'sh_description'] = 'Hours description: describe the activity, for the hours on the invoice.';
        elseif (strlen($d) > 65535) $errs[$prefix . 'sh_description'] = 'Hours description: it is too long to save. Shorten it.';
        if (!isset($errs[$prefix . 'sh_hours']) && !isset($errs[$prefix . 'sh_description']))
            $values['hours'] = ['hours' => $n, 'description' => $d, 'date' => (string)($h['date'] ?? ''), 'track_id' => (int)($h['track_id'] ?? 0)];
    }
    return [$values, $errs];
}

/** The error summary's labels and anchors for the rows' fields: [labels, anchors], keyed as session_update_checked() keys its errors. */
function session_update_summary_keys(array $rows, string $prefix, string $idPrefix): array {
    $labels = []; $anchors = [];
    foreach (array_keys($rows['goals'] ?? []) as $k) {
        $labels[$prefix . 'gu_status_' . $k] = 'Goal status'; $anchors[$prefix . 'gu_status_' . $k] = $idPrefix . 'gus' . (int)$k;
        $labels[$prefix . 'gu_pct_' . $k] = 'Goal percent complete'; $anchors[$prefix . 'gu_pct_' . $k] = $idPrefix . 'gup' . (int)$k;
        $labels[$prefix . 'gu_note_' . $k] = 'Goal progress note'; $anchors[$prefix . 'gu_note_' . $k] = $idPrefix . 'gun' . (int)$k;
    }
    foreach (array_keys($rows['tasks'] ?? []) as $k) { $labels[$prefix . 'tk_due_' . $k] = 'Task due date'; $anchors[$prefix . 'tk_due_' . $k] = $idPrefix . 'tkd' . (int)$k; }
    if (isset($rows['hours'])) {
        $labels[$prefix . 'sh_include'] = 'Session hours'; $anchors[$prefix . 'sh_include'] = $idPrefix . 'shi';
        $labels[$prefix . 'sh_hours'] = 'Hours worked'; $anchors[$prefix . 'sh_hours'] = $idPrefix . 'shh';
        $labels[$prefix . 'sh_description'] = 'Hours description'; $anchors[$prefix . 'sh_description'] = $idPrefix . 'shd';
    }
    return [$labels, $anchors];
}

/**
 * The fieldsets of the note form: "Goal progress from this note", "Follow-up tasks from this
 * note" and, since 4.49.0, "Session hours" (each only when it has rows). Every control's label says which row it belongs to,
 * and the hint is in the legend, so nothing adds a stop. $idPrefix keeps the ids apart on a page
 * with more than one note form; $prefix is the error keys' (session_update_checked()).
 */
function session_update_fields_html(array $rows, string $idPrefix = '', string $prefix = ''): string {
    $html = '';
    $goals = array_values($rows['goals'] ?? []); $tasks = array_values($rows['tasks'] ?? []);
    if ($goals) {
        $total = count($goals);
        $html .= '<fieldset id="' . h($idPrefix) . 'gu-fields"><legend class="legend-h">Goal progress from this note <span class="hint">checked goals get this progress recorded when you save</span></legend>';
        foreach ($goals as $k => $g) {
            $ctx = '<span class="visually-hidden"> for goal ' . ($k + 1) . ' of ' . $total . '</span>';
            $html .= '<div class="field" style="border-top:1px solid var(--line);padding-top:.5rem;margin-top:.5rem">'
                . '<input type="hidden" name="gu_goal[' . $k . ']" value="' . (int)$g['goal_id'] . '">'
                . '<input type="hidden" name="gu_was[' . $k . ']" value="' . h($g['current_status'] . '|' . (int)$g['current_pct']) . '">'
                . '<label><input type="checkbox" name="gu_include[' . $k . ']" value="1"' . (!empty($g['include']) ? ' checked' : '') . '> Record progress<span class="visually-hidden"> (goal ' . ($k + 1) . ' of ' . $total . ')</span>: '
                . h($g['goal']) . ' <span class="muted">(' . h($g['track']) . '; now ' . h($g['current_status']) . ', ' . (int)$g['current_pct'] . '%)</span></label>'
                . '<label for="' . h($idPrefix) . 'gus' . $k . '">Status' . $ctx . '</label>'
                . '<select id="' . h($idPrefix) . 'gus' . $k . '" name="gu_status[' . $k . ']" ' . field_aria($prefix . 'gu_status_' . $k) . '>';
            foreach (GOAL_STATUSES as $s) $html .= '<option' . ($s === $g['status'] ? ' selected' : '') . '>' . h($s) . '</option>';
            $html .= '</select>' . field_error($prefix . 'gu_status_' . $k)
                . '<label for="' . h($idPrefix) . 'gup' . $k . '">Percent complete' . $ctx . '</label>'
                . '<input type="text" inputmode="numeric" maxlength="3" id="' . h($idPrefix) . 'gup' . $k . '" name="gu_pct[' . $k . ']" value="' . h((string)$g['progress_pct']) . '" ' . field_aria($prefix . 'gu_pct_' . $k) . '>' . field_error($prefix . 'gu_pct_' . $k)
                . '<label for="' . h($idPrefix) . 'gun' . $k . '">Progress note' . $ctx . '</label>'
                . '<textarea id="' . h($idPrefix) . 'gun' . $k . '" name="gu_note[' . $k . ']" rows="2" ' . field_aria($prefix . 'gu_note_' . $k) . '>' . h((string)$g['note']) . '</textarea>' . field_error($prefix . 'gu_note_' . $k)
                . '</div>';
        }
        $html .= '</fieldset>';
    }
    if ($tasks) {
        $total = count($tasks);
        $html .= '<fieldset id="' . h($idPrefix) . 'tk-fields"><legend class="legend-h">Follow-up tasks from this note <span class="hint">checked tasks are added to your own tasks when you save</span></legend>';
        foreach ($tasks as $k => $t) {
            $ctx = '<span class="visually-hidden"> for task ' . ($k + 1) . ' of ' . $total . '</span>';
            $html .= '<div class="field" style="border-top:1px solid var(--line);padding-top:.5rem;margin-top:.5rem">'
                . '<label><input type="checkbox" name="tk_include[' . $k . ']" value="1"' . (!empty($t['include']) ? ' checked' : '') . '> Add this task<span class="visually-hidden"> (' . ($k + 1) . ' of ' . $total . '): ' . h($t['title']) . '</span></label>'
                . '<label for="' . h($idPrefix) . 'tkt' . $k . '">Title' . $ctx . '</label>'
                . '<input type="text" id="' . h($idPrefix) . 'tkt' . $k . '" name="tk_title[' . $k . ']" maxlength="190" value="' . h((string)$t['title']) . '">'
                . '<label for="' . h($idPrefix) . 'tkd' . $k . '">Due date (optional)' . $ctx . '</label>'
                . '<input type="date" id="' . h($idPrefix) . 'tkd' . $k . '" name="tk_due[' . $k . ']" value="' . h((string)$t['due']) . '" ' . field_aria($prefix . 'tk_due_' . $k) . '>' . field_error($prefix . 'tk_due_' . $k)
                . '</div>';
        }
        $html .= '</fieldset>';
    }
    // 4.49.0: the session's hours suggested from a recording made on the website, as the apps
    // offer them: reviewed here, changed or unchecked, and logged when the note is saved. The
    // hints are in the labels; hours already on the track that day are said in the checkbox's.
    $h = $rows['hours'] ?? null;
    if (is_array($h)) {
        $day = ($h['date'] ?? '') !== '' ? fmt_date_words((string)$h['date']) : 'the day of the recording';
        $already = (int)($h['track_id'] ?? 0) > 0 && ($h['date'] ?? '') !== '' ? session_update_added_note((int)$h['track_id'], (string)$h['date']) : null;
        $html .= '<fieldset id="' . h($idPrefix) . 'sh-fields"><legend class="legend-h">Session hours</legend>'
            . '<div class="field">'
            . '<input type="hidden" name="sh_date" value="' . h((string)($h['date'] ?? '')) . '"><input type="hidden" name="sh_track" value="' . (int)($h['track_id'] ?? 0) . '">'
            . '<label><input type="checkbox" id="' . h($idPrefix) . 'shi" name="sh_include" value="1"' . (!empty($h['include']) ? ' checked' : '') . ' ' . field_aria($prefix . 'sh_include') . '> Log this session\'s hours '
            . '<span class="hint">Logged on the note\'s training track for ' . h($day) . ' when you save the note.' . ($already !== null ? ' ' . h($already) : '') . '</span></label>' . field_error($prefix . 'sh_include')
            . '<label for="' . h($idPrefix) . 'shh">Hours worked <span class="hint">From the recording\'s length, to the quarter hour.</span></label>'
            . '<input type="text" inputmode="decimal" maxlength="7" id="' . h($idPrefix) . 'shh" name="sh_hours" value="' . h((string)$h['hours']) . '" ' . field_aria($prefix . 'sh_hours') . '>' . field_error($prefix . 'sh_hours')
            . '<label for="' . h($idPrefix) . 'shd">Hours description <span class="hint">For the hours on the invoice.</span></label>'
            . '<textarea id="' . h($idPrefix) . 'shd" name="sh_description" rows="2" ' . field_aria($prefix . 'sh_description') . '>' . h((string)$h['description']) . '</textarea>' . field_error($prefix . 'sh_description')
            . '</div></fieldset>';
    }
    return $html;
}
