<?php
declare(strict_types=1);

/**
 * Create a follow-up task. $autoKey makes system-generated tasks idempotent
 * (the same event never creates the task twice).
 * 4.49.0: $added says whether a task was really added: false when one with the same key was
 * already there (open or done), so a caller can say only what is true.
 */
function add_task(string $title, ?string $details, ?int $clientId, ?int $referralId,
                  ?string $due, ?int $assignedTo, ?int $createdBy, ?string $autoKey = null, ?bool &$added = null): bool {
    $added = false;
    try {
        $q = db()->prepare('INSERT ' . ($autoKey ? 'IGNORE ' : '') . 'INTO tasks
            (title, details, client_id, referral_id, due_date, assigned_to, created_by, auto_key)
            VALUES (?,?,?,?,?,?,?,?)');
        $q->execute([mb_substr($title, 0, 190), $details, $clientId, $referralId, $due, $assignedTo, $createdBy, $autoKey]);
        $added = $q->rowCount() > 0;
        return true;
    } catch (Throwable $e) {
        error_log('add_task failed: ' . get_class($e) . ' code=' . (string)$e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
        return false;
    }
}

/**
 * WHERE fragment (alias `t`) for which tasks a user may see. Admins see all;
 * everyone else sees tasks assigned to them (explicit delegation: an assignee
 * always sees, and can complete, a task given to them, even about a client
 * not on their caseload), plus unassigned tasks only when their permissions
 * cover what the task is about: referral tasks need the referrals permission
 * (and, when scoped, the referral in their scope: assigned to them,
 * unassigned and not yet converted, or converted into a client on their
 * caseload, as referral_in_scope()), client tasks need
 * the clients permission (and the client on their caseload when scoped).
 * Delegation covers the work, not the record: once a caseload-scoped user's
 * task about a client is done, it shows to them only while that client is on
 * their caseload (a reassigned client's done history goes with the client).
 */
function task_visibility_sql(array $user, array &$params): string {
    if (can('admin')) return '1=1';
    $params[] = (int)$user['id'];
    $mine = 't.assigned_to = ?';
    if (caseload_scoped()) {
        $mine = "(t.assigned_to = ? AND (t.status = 'Open' OR t.client_id IS NULL"
            . " OR EXISTS (SELECT 1 FROM clients tm WHERE tm.id = t.client_id AND tm.assigned_to = ?)))";
        $params[] = (int)$user['id'];
    }
    $or = ['(t.client_id IS NULL AND t.referral_id IS NULL)'];
    if (can('referrals')) {
        if (caseload_scoped()) {
            $or[] = "(t.referral_id IS NOT NULL AND EXISTS (SELECT 1 FROM referrals tr WHERE tr.id = t.referral_id AND ((tr.status <> 'Converted' AND (tr.assigned_to = ? OR tr.assigned_to IS NULL)) OR (tr.status = 'Converted' AND EXISTS (SELECT 1 FROM clients trc WHERE trc.id = tr.client_id AND trc.assigned_to = ?)))))";
            $params[] = (int)$user['id'];
            $params[] = (int)$user['id'];
        } else {
            $or[] = 't.referral_id IS NOT NULL';
        }
    }
    if (can('clients')) {
        if (caseload_scoped()) {
            $or[] = '(t.client_id IS NOT NULL AND EXISTS (SELECT 1 FROM clients tc WHERE tc.id = t.client_id AND tc.assigned_to = ?))';
            $params[] = (int)$user['id'];
        } else {
            $or[] = 't.client_id IS NOT NULL';
        }
    }
    return '(' . $mine . ' OR (t.assigned_to IS NULL AND (' . implode(' OR ', $or) . ')))';
}

/** Enforce task visibility on the write, including unassigned-task scope. Only
 *  an Open task can be completed and only a Done one reopened, so a stale
 *  second click never rewrites who completed it, or when. */
/** Whether a task this person can see is already Done (or, with $done false, already Open). */
function task_already(int $id, array $user, bool $done): bool {
    $params = [];
    $visibility = task_visibility_sql($user, $params);
    $q = db()->prepare('SELECT 1 FROM tasks t WHERE t.id = ? AND t.status = ' . ($done ? "'Done'" : "'Open'") . ' AND ' . $visibility);
    $q->execute(array_merge([$id], $params));
    return (bool)$q->fetchColumn();
}

function set_task_done(int $id, array $user, bool $done): bool {
    $params = [];
    $visibility = task_visibility_sql($user, $params);
    $where = ' WHERE t.id = ? AND t.status = ' . ($done ? "'Open'" : "'Done'") . ' AND ' . $visibility;
    if ($done) {
        $stmt = db()->prepare("UPDATE tasks t SET status = 'Done', done_at = NOW(), done_by = ?" . $where);
        $stmt->execute(array_merge([(int)$user['id'], $id], $params));
    } else {
        $stmt = db()->prepare("UPDATE tasks t SET status = 'Open', done_at = NULL, done_by = NULL" . $where);
        $stmt->execute(array_merge([$id], $params));
    }
    $changed = $stmt->rowCount() > 0;
    // Completing or reopening is audited like adding and deleting (website and app alike).
    if ($changed && function_exists('audit')) audit((int)$user['id'], $done ? 'task.done' : 'task.reopen', 'task', $id, $done ? 'completed' : 'reopened');
    return $changed;
}

/** Delete a task for good (administrators; the caller checks), audited task.delete with its title.
 *  False when it no longer exists (4.36.0: tasks.php and the apps). */
function task_delete(int $id, int $actor): bool {
    $tq = db()->prepare('SELECT title FROM tasks WHERE id = ?');
    $tq->execute([$id]);
    $title = $tq->fetchColumn();
    $del = db()->prepare('DELETE FROM tasks WHERE id = ?');
    $del->execute([$id]);
    if ($title === false || $del->rowCount() !== 1) return false;
    audit($actor, 'task.delete', 'task', $id, (string)$title);
    return true;
}

/** Complete several tasks at once (at most 200, each once, each through set_task_done and its
 *  visibility check). Returns how many were completed (4.36.0: tasks.php and the apps). */
function tasks_bulk_done(array $ids, array $user): int {
    $n = 0;
    foreach (array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 200) as $tid) if (set_task_done($tid, $user, true)) $n++;
    return $n;
}

/** "N tasks completed." or the nothing-completed refusal. */
function tasks_done_message(int $n): string {
    return $n ? $n . ' task' . ($n === 1 ? '' : 's') . ' completed.' : 'Nothing was completed: choose at least one open task.';
}
