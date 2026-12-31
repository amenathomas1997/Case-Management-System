<?php
declare(strict_types=1);
require_once __DIR__ . '/lists.php';   // the lists and time limits set on screen (4.4.0)
// Record keeping and privacy (3.0.36). Owner decisions of 2026-10-16:
// - A case note locks 30 days after it was written. A later change is an Addendum, a new
//   note linked to the original, and every earlier version of an edited note is kept.
// - An adult client's release of information is valid for 1 year.
// The website, the app's API and voice all use these.

/** Days after which a note can no longer be edited (setting note_lock_days; 0 turns the lock off). */
function note_lock_days(): int {
    $v = setting('note_lock_days');
    return $v === null || $v === '' ? 30 : max(0, (int)$v);
}

/** True when the note is past the edit window. */
function note_locked(array $note): bool {
    $days = note_lock_days();
    if ($days === 0 || empty($note['created_at'])) return false;
    return strtotime((string)$note['created_at']) < strtotime('-' . $days . ' days');
}

/** The date a note locks (Y-m-d), or null when the lock is off. */
function note_locks_on(array $note): ?string {
    $days = note_lock_days();
    if ($days === 0 || empty($note['created_at'])) return null;
    return date('Y-m-d', strtotime((string)$note['created_at'] . ' +' . $days . ' days'));
}

/** Whether this user may change the note now: its author or an administrator, and not locked. */
function note_editable(array $note, int $userId): bool {
    return (can('admin') || (int)($note['author_id'] ?? 0) === $userId) && !note_locked($note);
}

/** The message given when an edit is refused because the note is locked. */
function note_locked_message(): string {
    return 'This note is more than ' . note_lock_days() . ' days old, so it is locked and cannot be changed. Add an addendum instead.';
}

/**
 * Inside the caller's transaction: lock the note row, refuse when it is past the edit
 * window, and save its current text as an earlier version. Returns the row as it was,
 * or a string error. The caller then updates the note.
 */
function note_keep_version(PDO $pdo, int $noteId, int $userId) {
    $s = $pdo->prepare('SELECT * FROM client_notes WHERE id = ? FOR UPDATE');
    $s->execute([$noteId]);
    $note = $s->fetch();
    if (!$note) return 'Note not found.';
    if (note_locked($note)) return note_locked_message();
    $pdo->prepare('INSERT INTO client_note_revisions (note_id, client_id, track_id, note_type, note_format, subject, body,
            birp_behavior, birp_intervention, birp_response, birp_plan, version_written_at, version_written_by, replaced_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([(int)$note['id'], (int)$note['client_id'], $note['track_id'], $note['note_type'], $note['note_format'],
            $note['subject'], $note['body'], $note['birp_behavior'], $note['birp_intervention'], $note['birp_response'],
            $note['birp_plan'], $note['updated_at'] ?? $note['created_at'],
            $note['updated_by'] ?? $note['author_id'], $userId]);
    return $note;
}

/**
 * The note an addendum is attached to: a note on the same client. Returns its id, or
 * null when none was asked for. A string is an error for the person.
 */
function note_addendum_parent($raw, int $clientId) {
    $pid = (int)(is_scalar($raw) ? $raw : 0);
    if ($pid <= 0) return null;
    $q = db()->prepare('SELECT id FROM client_notes WHERE id = ? AND client_id = ?');
    $q->execute([$pid, $clientId]);
    return $q->fetchColumn() ? $pid : 'The note this addendum belongs to is not on this client.';
}

/** Earlier versions per note id, newest first, for the given note ids. */
function note_versions(array $noteIds): array {
    $noteIds = array_values(array_unique(array_map('intval', $noteIds)));
    if (!$noteIds) return [];
    $q = db()->prepare('SELECT r.*, w.name AS written_by_name, b.name AS replaced_by_name FROM client_note_revisions r
        LEFT JOIN users w ON w.id = r.version_written_by LEFT JOIN users b ON b.id = r.replaced_by
        WHERE r.note_id IN (' . implode(',', array_fill(0, count($noteIds), '?')) . ') ORDER BY r.replaced_at DESC, r.id DESC');
    $q->execute($noteIds);
    $out = [];
    foreach ($q->fetchAll() as $r) $out[(int)$r['note_id']][] = $r;
    return $out;
}

/** Addenda per original note id, oldest first: [note_id => [[id, subject, created_at], ...]]. */
function note_addenda(int $clientId): array {
    $q = db()->prepare('SELECT id, addendum_to, subject, created_at FROM client_notes WHERE client_id = ? AND addendum_to IS NOT NULL ORDER BY created_at, id');
    $q->execute([$clientId]);
    $out = [];
    foreach ($q->fetchAll() as $r) $out[(int)$r['addendum_to']][] = $r;
    return $out;
}

/* ---------- Releases of information (adult clients) ---------- */

/** Who a release lets us share with. */
const RELEASE_RECIPIENT_TYPES = ['VR counselor and agency', 'Employer', 'Doctor or clinic', 'School', 'Family member', 'Other'];

/** What a release can cover (ticked on the request). */
const RELEASE_INFO_ITEMS = ['Progress reports and attendance', 'Assessments and recommendations',
    'Equipment and device information', 'Vision and health information', 'Employment information'];

/** Days a signed release stays valid (owner decision: 1 year). */
function release_validity_days(): int {
    $v = (int)(setting('release_validity_days') ?: 365);
    return $v > 0 ? $v : 365;
}

/** A typed name compared the way a person hears and types it: case, accents, spaces and
 *  punctuation are ignored, so only the letters must match (shared by consent.php and
 *  release.php). */
function typed_name_key(string $s): string {
    if (class_exists('Normalizer')) {
        $decomposed = Normalizer::normalize($s, Normalizer::FORM_D);
        if (is_string($decomposed)) $s = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $s;
    }
    return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_convert_case($s, MB_CASE_FOLD, 'UTF-8')) ?? '';
}

/** A release's state today: Current, Expired, Withdrawn, Awaiting signature or Link expired. */
function release_status(array $r): string {
    if (!empty($r['withdrawn_at'])) return 'Withdrawn';
    if (!empty($r['signed_at'])) return ($r['expires_on'] !== null && $r['expires_on'] < date('Y-m-d')) ? 'Expired' : 'Current';
    return strtotime((string)$r['sent_at']) < strtotime('-' . cms_number('sign_link_days') . ' days') ? 'Link expired' : 'Awaiting signature';
}

/** A client's releases, newest first. */
function client_releases(int $clientId): array {
    try {
        $q = db()->prepare('SELECT r.*, u.name AS created_by_name FROM client_releases r LEFT JOIN users u ON u.id = r.created_by
            WHERE r.client_id = ? ORDER BY COALESCE(r.signed_at, r.sent_at) DESC, r.id DESC');
        $q->execute([$clientId]);
        return $q->fetchAll();
    } catch (PDOException $e) {
        return []; // mig_3.0.36 not run yet
    }
}

/**
 * The current release that lets us send to this recipient, or null. A release covers a
 * recipient of its type, or one whose email it names. For a VR counselor or a school, a
 * guardian consent still in force counts too (its wording covers both).
 */
function release_covering(int $clientId, string $recipientType, ?string $recipientEmail = null): ?array {
    $email = mb_strtolower(trim((string)$recipientEmail));
    // A guardian signs for a minor (4.27.0): once the client turns 18 a guardian's
    // consent or release signed before then no longer speaks for them, and the client
    // signs their own. One a guardian signed after the 18th birthday (an adult under
    // guardianship) still counts.
    $dobQ = db()->prepare('SELECT dob FROM clients WHERE id = ?');
    $dobQ->execute([$clientId]);
    $dob = (string)($dobQ->fetchColumn() ?: '');
    $adultFrom = $dob !== '' && strtotime($dob) !== false ? date('Y-m-d', strtotime($dob . ' +18 years')) : null;
    $minorSigned = fn(?string $signedAt): bool => $adultFrom !== null && $adultFrom <= date('Y-m-d')
        && ($signedAt === null || $signedAt === '' || substr($signedAt, 0, 10) < $adultFrom);
    foreach (client_releases($clientId) as $r) {
        if (release_status($r) !== 'Current') continue;
        if (($r['signer_role'] ?? '') === 'Guardian' && $minorSigned($r['signed_at'] ?? null)) continue;
        if ($r['recipient_type'] === $recipientType || ($email !== '' && mb_strtolower(trim((string)$r['recipient_email'])) === $email)) return $r;
    }
    if (in_array($recipientType, ['VR counselor and agency', 'School'], true)) {
        $q = db()->prepare('SELECT * FROM consent_forms WHERE client_id = ? AND signed_at IS NOT NULL ORDER BY signed_at DESC, id DESC LIMIT 1');
        $q->execute([$clientId]);
        $c = $q->fetch();
        $days = (int)(setting('consent_validity_days') ?: 365);
        if ($c && empty($c['withdrawn_at']) && !$minorSigned((string)$c['signed_at']) && strtotime($c['signed_at'] . ' +' . $days . ' days') >= strtotime('today')) {
            return ['recipient_type' => $recipientType, 'recipient_name' => 'Guardian consent', 'signed_name' => $c['signed_name'],
                'expires_on' => date('Y-m-d', strtotime($c['signed_at'] . ' +' . $days . ' days'))];
        }
    }
    return null;
}

/** The warning shown before something is sent to a recipient no current release covers, or null. */
function release_warning(int $clientId, string $recipientType, ?string $recipientEmail = null): ?string {
    if (release_covering($clientId, $recipientType, $recipientEmail) !== null) return null;
    return 'No current release of information on file covers sending this to ' . ($recipientType === 'Other' ? 'this recipient' : 'the ' . mb_strtolower($recipientType)) . '. Check that the client has agreed, or request a release on the client page.';
}

/**
 * Validate a release request or a paper release from posted fields. Returns
 * [errors (field => message), clean values].
 */
function release_input(array $in, string $method): array {
    $str = fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $v = [
        'signer_role' => $str('signer_role') === 'Guardian' ? 'Guardian' : 'Client',
        'signer_name' => $str('signer_name'), 'signer_email' => $str('signer_email'),
        'recipient_type' => $str('recipient_type'), 'recipient_name' => $str('recipient_name'),
        'recipient_email' => $str('recipient_email'), 'purpose' => $str('purpose'),
        'signed_on' => $str('signed_on'),
    ];
    $items = is_array($in['info'] ?? null) ? array_values(array_intersect(cms_list_items('release_info_items'), array_filter($in['info'], 'is_string'))) : [];
    $other = $str('info_other');
    if ($other !== '') $items[] = $other;
    $v['info_scope'] = implode('; ', $items);
    $e = [];
    if ($v['signer_name'] === '') $e['signer_name'] = 'Enter the name of the person who signs.';
    elseif (mb_strlen($v['signer_name']) > 120) $e['signer_name'] = 'Keep the name to 120 characters or fewer.';
    if ($method === 'Email') {
        if (!filter_var($v['signer_email'], FILTER_VALIDATE_EMAIL) || mb_strlen($v['signer_email']) > 190) $e['signer_email'] = 'Enter a valid email address for the person who signs.';
    } elseif ($v['signer_email'] !== '' && !filter_var($v['signer_email'], FILTER_VALIDATE_EMAIL)) $e['signer_email'] = 'Enter a valid email address, or leave it blank.';
    if (!in_array($v['recipient_type'], cms_list_items('release_recipient_types'), true)) $e['recipient_type'] = 'Choose who the information goes to.';
    if ($v['recipient_name'] === '') $e['recipient_name'] = 'Name the person or organisation that receives the information.';
    elseif (mb_strlen($v['recipient_name']) > 190) $e['recipient_name'] = 'Keep the recipient to 190 characters or fewer.';
    if ($v['recipient_email'] !== '' && (!filter_var($v['recipient_email'], FILTER_VALIDATE_EMAIL) || mb_strlen($v['recipient_email']) > 190)) $e['recipient_email'] = 'Enter a valid email address for the recipient, or leave it blank.';
    if ($v['info_scope'] === '') $e['info'] = 'Tick at least one kind of information, or describe it under Other information.';
    elseif (mb_strlen($v['info_scope']) > 500) $e['info'] = 'The information list is too long (500 characters maximum). Shorten Other information.';
    if ($v['purpose'] === '') $e['purpose'] = 'Say why the information is shared.';
    elseif (mb_strlen($v['purpose']) > 255) $e['purpose'] = 'Keep the purpose to 255 characters or fewer.';
    if ($method === 'Paper') {
        $d = valid_date($v['signed_on']);
        if ($d === null || $d > date('Y-m-d')) $e['signed_on'] = 'Enter the date the paper release was signed (today or earlier).';
        elseif ($d < date('Y-m-d', strtotime('-' . release_validity_days() . ' days'))) $e['signed_on'] = 'A release signed on that date has already expired. Ask for a new one.';
        else $v['signed_on'] = $d;
    }
    return [$e, $v];
}

/**
 * Email a release to sign. Returns ['error' => ?string, 'id' => int]. Nothing is kept
 * when the email cannot be sent.
 */
function release_send(int $clientId, array $v, int $actor): array {
    $c = db()->prepare('SELECT * FROM clients WHERE id = ?');
    $c->execute([$clientId]);
    $client = $c->fetch();
    if (!$client) return ['error' => 'Client not found.', 'id' => 0];
    $token = bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO client_releases (client_id, signer_role, signer_name, signer_email, recipient_type, recipient_name,
            recipient_email, info_scope, purpose, method, token, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$clientId, $v['signer_role'], $v['signer_name'], $v['signer_email'], $v['recipient_type'], $v['recipient_name'],
            $v['recipient_email'] !== '' ? $v['recipient_email'] : null, $v['info_scope'], $v['purpose'], 'Email', $token, $actor]);
    $id = (int)db()->lastInsertId();
    [$subj, $body] = email_template_for_client('release_request', $client, ['name' => $v['signer_name'],
        'link' => cfg('base_url') . '/release.php?t=' . $token . (client_lang($client) === 'es' ? '&lang=es' : '')]);
    // 4.27.0: when the outcome is unknown (Graph timed out after the request went out) the
    // email may still arrive, so the release is kept and its link keeps working; staff are
    // told it may have been sent. Only a send that cannot have gone removes it.
    $outcome = function_exists('send_app_mail_outcome')
        ? send_app_mail_outcome($v['signer_email'], $subj, $body)
        : (send_app_mail($v['signer_email'], $subj, $body) ? 'sent' : 'refused');
    if ($outcome === 'refused') {
        db()->prepare('DELETE FROM client_releases WHERE id = ?')->execute([$id]);
        return ['error' => 'The release could not be emailed, so nothing was saved. Try again later.', 'id' => 0];
    }
    audit($actor, 'release.request', 'client', $clientId, 'to ' . $v['signer_email'] . ' for ' . $v['recipient_type'] . ': ' . $v['recipient_name']
        . ($outcome === 'unknown' ? ' (email outcome unknown)' : ''));
    if ($outcome === 'unknown') {
        return ['error' => null, 'id' => $id, 'unknown' => true,
            'notice' => 'The email service did not confirm the release email, so it may or may not have been sent. The request is kept on the client\'s Releases list. Check with ' . $v['signer_name'] . ' before sending it again, or withdraw it and send a new one.'];
    }
    return ['error' => null, 'id' => $id];
}

/** Record a release signed on paper. Returns the new id. */
function release_record_paper(int $clientId, array $v, int $actor): int {
    $expires = date('Y-m-d', strtotime($v['signed_on'] . ' +' . release_validity_days() . ' days'));
    db()->prepare('INSERT INTO client_releases (client_id, signer_role, signer_name, signer_email, recipient_type, recipient_name,
            recipient_email, info_scope, purpose, method, created_by, signed_at, signed_name, expires_on) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$clientId, $v['signer_role'], $v['signer_name'], $v['signer_email'] !== '' ? $v['signer_email'] : null,
            $v['recipient_type'], $v['recipient_name'], $v['recipient_email'] !== '' ? $v['recipient_email'] : null,
            $v['info_scope'], $v['purpose'], 'Paper', $actor, $v['signed_on'] . ' 12:00:00', $v['signer_name'], $expires]);
    $id = (int)db()->lastInsertId();
    db()->prepare('INSERT INTO client_notes (client_id, note_type, subject, body, author_id) VALUES (?,?,?,?,?)')
        ->execute([$clientId, 'Case Note', 'Release of information recorded',
            'Paper release signed by ' . $v['signer_name'] . ' on ' . fmt_date($v['signed_on']) . ' for ' . $v['recipient_name']
            . ' (' . $v['recipient_type'] . '): ' . $v['info_scope'] . '. Purpose: ' . $v['purpose'] . '. Valid until ' . fmt_date($expires) . '.', $actor]);
    audit($actor, 'release.paper', 'client', $clientId, $v['recipient_type'] . ': ' . $v['recipient_name']);
    return $id;
}

/** Sign an emailed release with the typed name. True when this call signed it. */
function release_sign(array $r, string $typed): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('UPDATE client_releases SET signed_at = NOW(), signed_name = ?, sign_ip = ?, expires_on = DATE_ADD(CURDATE(), INTERVAL ? DAY)
            WHERE id = ? AND signed_at IS NULL AND withdrawn_at IS NULL');
        $s->execute([$typed, client_ip(), release_validity_days(), (int)$r['id']]);
        $done = $s->rowCount() === 1;
        if ($done) {
            $pdo->prepare('INSERT INTO client_notes (client_id, note_type, subject, body, author_id) VALUES (?,?,?,?,NULL)')
                ->execute([(int)$r['client_id'], 'Case Note', 'Release of information signed',
                    'Release electronically signed by ' . $typed . ' (' . $r['signer_email'] . ') on ' . date('F j, Y g:i A') . ' for '
                    . $r['recipient_name'] . ' (' . $r['recipient_type'] . '): ' . $r['info_scope'] . '. Purpose: ' . $r['purpose'] . '.']);
        }
        $pdo->commit();
        return $done;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Record that a release was withdrawn (signed or not). False when there was nothing to withdraw. */
function release_withdraw(int $id, int $clientId, int $actor): bool {
    $w = db()->prepare('UPDATE client_releases SET withdrawn_at = NOW(), withdrawn_by = ? WHERE id = ? AND client_id = ? AND withdrawn_at IS NULL');
    $w->execute([$actor, $id, $clientId]);
    if ($w->rowCount() !== 1) return false;
    audit($actor, 'release.withdraw', 'client', $clientId, 'release #' . $id);
    return true;
}

/* ---------- Who opened a client's file ---------- */

/**
 * Record that a client's file was opened ('client.view' in the audit log), at most once per
 * person per client in 30 minutes so the log stays readable. $userId is null for the
 * client's own portal or a counselor's portal; $where says which (shown in the detail).
 */
function record_client_view(?int $userId, int $clientId, string $where): void {
    if ($clientId <= 0) return;
    try {
        $q = db()->prepare("SELECT 1 FROM audit_log WHERE action = 'client.view' AND entity = 'client' AND entity_id = ?
            AND user_id <=> ? AND detail = ? AND created_at > DATE_SUB(NOW(), INTERVAL 30 MINUTE) LIMIT 1");
        $q->execute([$clientId, $userId, $where]);
        if ($q->fetchColumn()) return;
    } catch (Throwable $e) {
        return; // never stops a page from opening
    }
    audit($userId, 'client.view', 'client', $clientId, $where);
}

/* ---------- Record holds and safer deletion (3.0.37) ---------- */

/** Document categories only an administrator may delete, and that the nightly job never purges from the trash. */
const KEY_DOCUMENT_CATEGORIES = ['Authorization', 'IPE', 'Release'];

/** The hold on a client record ([at, by_name, reason]), or null when there is none. */
function client_hold(int $clientId): ?array {
    try {
        $q = db()->prepare('SELECT c.hold_at, c.hold_reason, u.name AS hold_by_name FROM clients c LEFT JOIN users u ON u.id = c.hold_by WHERE c.id = ? AND c.hold_at IS NOT NULL');
        $q->execute([$clientId]);
        return $q->fetch() ?: null;
    } catch (PDOException $e) {
        return null; // mig_3.0.37 not run yet
    }
}

/** Place (reason given) or lift (reason null) a hold. Returns an error, or null. */
function client_set_hold(int $clientId, ?string $reason, int $actor): ?string {
    if ($reason !== null) {
        $reason = trim($reason);
        if ($reason === '') return 'Say why the record is on hold.';
        if (mb_strlen($reason) > 255) return 'Keep the reason to 255 characters or fewer.';
        $u = db()->prepare('UPDATE clients SET hold_at = NOW(), hold_by = ?, hold_reason = ? WHERE id = ? AND hold_at IS NULL');
        $u->execute([$actor, $reason, $clientId]);
        if ($u->rowCount() !== 1) return 'This record is already on hold.';
        audit($actor, 'client.hold', 'client', $clientId, 'placed: ' . $reason);
        return null;
    }
    $u = db()->prepare('UPDATE clients SET hold_at = NULL, hold_by = NULL, hold_reason = NULL WHERE id = ? AND hold_at IS NOT NULL');
    $u->execute([$clientId]);
    if ($u->rowCount() !== 1) return 'This record is not on hold.';
    audit($actor, 'client.hold', 'client', $clientId, 'lifted');
    return null;
}

/** Why a client record may not be purged now, or [] when it may. */
function client_purge_blockers(int $clientId): array {
    $out = [];
    if ($h = client_hold($clientId)) $out[] = 'it is on hold (' . $h['hold_reason'] . ')';
    $q = db()->prepare("SELECT COUNT(*) FROM incidents WHERE client_id = ? AND status <> 'Closed'");
    $q->execute([$clientId]);
    if ((int)$q->fetchColumn() > 0) $out[] = 'it has an open incident';
    $q = db()->prepare("SELECT COUNT(*) FROM invoices i JOIN training_tracks t ON t.id = i.track_id WHERE t.client_id = ? AND i.status = 'Submitted'");
    $q->execute([$clientId]);
    if ((int)$q->fetchColumn() > 0) $out[] = 'it has an unpaid invoice';
    return $out;
}

/**
 * Whether the nightly job may purge this trash entry: never a key document (an
 * administrator purges those by hand) and never anything of a client on hold.
 */
function trash_auto_purge_allowed(array $row): bool {
    $p = json_decode((string)$row['payload'], true);
    if (!is_array($p)) return true;
    if ($row['entity'] === 'client_documents' && in_array($p['category'] ?? '', KEY_DOCUMENT_CATEGORIES, true)) return false;
    $clientId = (int)($p['client_id'] ?? 0);
    if ($clientId === 0 && !empty($p['track_id'])) {
        $q = db()->prepare('SELECT client_id FROM training_tracks WHERE id = ?');
        $q->execute([(int)$p['track_id']]);
        $clientId = (int)$q->fetchColumn();
    }
    return $clientId === 0 || client_hold($clientId) === null;
}

/** How a client was given the privacy notice. */
const PRIVACY_NOTICE_METHODS = ['In person', 'By email', 'By mail', 'In the portal', 'Read aloud by phone'];

/* ---------- Privacy incidents (3.0.38) ---------- */

const PRIVACY_INCIDENT_KINDS = ['Misdirected email or report', 'Lost or stolen device', 'Unauthorized access', 'Wrong portal link',
    'Vendor incident', 'Paper records', 'Other'];
const PRIVACY_RISK_LEVELS = ['Under assessment', 'Low probability of compromise', 'Breach: notice required'];
const PRIVACY_NOTICE_RECIPIENTS = ['Affected person', 'Guardian', 'HHS (Office for Civil Rights)', 'Media', 'Funding agency', 'Other'];
const PRIVACY_INCIDENT_STATUSES = ['Open', 'Closed'];

/** Days from discovery to the notice deadline (HIPAA: without unreasonable delay, at most 60 days). */
const PRIVACY_NOTICE_DAYS = 60;

/** The clients a privacy incident can be tied to: any not archived, a caseload-scoped user only their own. */
function privacy_incident_client_choices(array $user): array {
    $cq = db()->prepare('SELECT id, name FROM clients WHERE archived_at IS NULL' . (caseload_scoped() ? ' AND assigned_to = ?' : '') . ' ORDER BY name');
    $cq->execute(caseload_scoped() ? [(int)$user['id']] : []);
    return $cq->fetchAll();
}

/** "Privacy incident reported. …" with the notice deadline (privacy_incidents.php and the apps). */
function privacy_incident_reported_message(string $deadline): string {
    return 'Privacy incident reported. An administrator has been told. The notice deadline is ' . fmt_date_words($deadline) . '.';
}

/**
 * Report a privacy incident (4.36.0: moved from privacy_incidents.php, shared with the apps).
 * $in holds the form's fields (kind, discovered_on, occurred_on, description, info_involved,
 * client_id). Checked, saved with the affected client in one transaction, audited
 * (privacy_incident.add, the kind, plus " (mobile)" from the apps) and every administrator told.
 * Returns ['errors' => [field => message]] or ['id', 'deadline' (Y-m-d), 'message'].
 */
function privacy_incident_report(array $in, array $user, string $channel): array {
    $str = fn(string $k): string => trim(is_string($in[$k] ?? null) ? $in[$k] : (is_int($in[$k] ?? null) ? (string)$in[$k] : ''));
    $errs = [];
    $kind = $str('kind');
    if (!in_array($kind, PRIVACY_INCIDENT_KINDS, true)) $errs['kind'] = 'Choose what kind of incident it is.';
    $disc = valid_date($str('discovered_on'), 2000, (int)date('Y'));
    if ($disc === null || $disc > date('Y-m-d')) $errs['discovered_on'] = 'Enter the date it was discovered (today or earlier).';
    $occ = $str('occurred_on') === '' ? null : valid_date($str('occurred_on'), 2000, (int)date('Y'));
    if ($str('occurred_on') !== '' && ($occ === null || $occ > date('Y-m-d'))) $errs['occurred_on'] = 'Enter the date it happened (today or earlier), or leave it blank.';
    $desc = $str('description');
    if ($desc === '') $errs['description'] = 'Describe what happened.';
    elseif (mb_strlen($desc) > 5000) $errs['description'] = 'What happened is too long (5,000 characters maximum).';
    $info = $str('info_involved');
    if (mb_strlen($info) > 500) $errs['info_involved'] = 'Keep the information involved to 500 characters or fewer.';
    $cid = (int)$str('client_id');
    $client = null;
    if ($cid) {
        $c = db()->prepare('SELECT id, name, assigned_to FROM clients WHERE id = ?');
        $c->execute([$cid]);
        $client = $c->fetch() ?: null;
        if (!$client || (caseload_scoped() && (int)$client['assigned_to'] !== (int)$user['id'])) $errs['client_id'] = 'Choose a client on your caseload, or None.';
    }
    if ($errs) return ['errors' => $errs];
    $deadline = date('Y-m-d', strtotime($disc . ' +' . PRIVACY_NOTICE_DAYS . ' days'));
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO privacy_incidents (kind, occurred_on, discovered_on, notice_deadline, description, info_involved, reported_by) VALUES (?,?,?,?,?,?,?)')
            ->execute([$kind, $occ, $disc, $deadline, $desc, $info !== '' ? $info : null, $user['id']]);
        $newId = (int)$pdo->lastInsertId();
        if ($client) $pdo->prepare('INSERT INTO privacy_incident_clients (incident_id, client_id, client_label) VALUES (?,?,?)')->execute([$newId, $client['id'], $client['name']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit((int)$user['id'], 'privacy_incident.add', 'privacy_incident', $newId, $kind . ($channel === 'mobile' ? api_via_suffix() : ''));
    notify_admin_users('Privacy incident reported: ' . $kind, 'privacy_incidents.php?id=' . $newId);
    return ['id' => $newId, 'deadline' => $deadline, 'message' => privacy_incident_reported_message($deadline)];
}

/** One privacy incident with its reporter, or null. */
function privacy_incident(int $id): ?array {
    $q = db()->prepare('SELECT p.*, u.name AS reporter FROM privacy_incidents p LEFT JOIN users u ON u.id = p.reported_by WHERE p.id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

/** The people affected: client id (null once purged), the name kept, and when they were notified. */
function privacy_incident_people(int $id): array {
    $q = db()->prepare('SELECT a.*, c.name AS current_name FROM privacy_incident_clients a LEFT JOIN clients c ON c.id = a.client_id WHERE a.incident_id = ? ORDER BY a.client_label');
    $q->execute([$id]);
    return $q->fetchAll();
}

/** The dated log: notices sent and follow-up entries, oldest first. */
function privacy_incident_events(int $id): array {
    $q = db()->prepare('SELECT e.*, u.name AS by_name FROM privacy_incident_events e LEFT JOIN users u ON u.id = e.created_by WHERE e.incident_id = ? ORDER BY e.happened_on, e.id');
    $q->execute([$id]);
    return $q->fetchAll();
}

/** Days left to the notice deadline (negative when past). */
function privacy_days_left(array $inc): int {
    return (int)floor((strtotime((string)$inc['notice_deadline']) - strtotime('today')) / 86400);
}

/* ---------- Requests for a copy of records, or a correction (3.0.38) ---------- */

/** Portal request types that are records requests, with their label. Each is due in 30 days. */
const RECORDS_REQUEST_TYPES = ['records' => 'Copy of records', 'correction' => 'Correction to records'];
const RECORDS_REQUEST_DAYS = 30;

/**
 * A client-safe copy of the record as one accessible HTML page: profile, training tracks
 * and goals, sessions, case notes, assessments, equipment loans, and consents and
 * releases. Internal review items, billing, rates and invoices are left out.
 */
function client_records_copy_html(int $clientId): string {
    $one = function (string $sql) use ($clientId) { $q = db()->prepare($sql); $q->execute([$clientId]); return $q->fetchAll(); };
    $c = $one('SELECT * FROM clients WHERE id = ?')[0] ?? null;
    if (!$c) return '';
    $e = fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $date = fn($v): string => $v ? $e(fmt_date((string)$v)) : '';
    $out = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Your records — ' . $e(brand('org')) . '</title><style>body{font-family:system-ui,sans-serif;max-width:48rem;margin:1rem auto;padding:0 1rem;line-height:1.5}p,li,dd{max-width:70ch}p{margin:0 0 2.25em}</style></head><body>'
        . '<h1>Your records from ' . $e(brand('org')) . '</h1><p>Prepared ' . $e(date('F j, Y')) . ' for ' . $e($c['name']) . '.</p>';
    $out .= '<h2>Your details</h2><ul>';
    foreach (['Name' => $c['name'], 'Date of birth' => $c['dob'] ? fmt_date($c['dob']) : '', 'Email' => $c['email'], 'Phone' => $c['phone'], 'Address' => $c['address'],
        'Status' => $c['status'], 'VR counselor' => trim(($c['counselor_name'] ?? '') . ' ' . ($c['counselor_agency'] ? '(' . $c['counselor_agency'] . ')' : '')),
        'Guardian' => $c['guardian_name'] ?? ''] as $k => $v) if ((string)$v !== '') $out .= '<li>' . $e($k) . ': ' . $e($v) . '</li>';
    $out .= '</ul>';
    $tracks = $one('SELECT id, title, status, start_date, expiration_date FROM training_tracks WHERE client_id = ? ORDER BY start_date, id');
    $out .= '<h2>Training</h2>' . ($tracks ? '' : '<p>None.</p>');
    foreach ($tracks as $t) {
        $out .= '<h3>' . $e($t['title']) . '</h3><p>' . $e($t['status']) . ($t['start_date'] ? ', from ' . $date($t['start_date']) : '') . ($t['expiration_date'] ? ' to ' . $date($t['expiration_date']) : '') . '.</p>';
        $g = db()->prepare('SELECT specific_goal, status, target_date FROM smart_goals WHERE track_id = ? ORDER BY id');
        $g->execute([(int)$t['id']]);
        if ($goals = $g->fetchAll()) {
            $out .= '<p>Goals:</p><ul>';
            foreach ($goals as $go) $out .= '<li>' . $e($go['specific_goal']) . ' (' . $e($go['status']) . ($go['target_date'] ? ', target ' . $date($go['target_date']) : '') . ')</li>';
            $out .= '</ul>';
        }
    }
    $sessions = $one("SELECT start_at, status, location, is_remote FROM scheduled_sessions WHERE client_id = ? ORDER BY start_at");
    $out .= '<h2>Sessions</h2>' . ($sessions ? '<ul>' : '<p>None.</p>');
    foreach ($sessions as $s) $out .= '<li>' . $e(fmt_datetime($s['start_at'])) . ': ' . $e($s['status']) . ($s['is_remote'] ? ', online' : ($s['location'] ? ', ' . $e($s['location']) : '')) . '</li>';
    $out .= $sessions ? '</ul>' : '';
    $notes = $one('SELECT id, created_at, note_type, subject, body FROM client_notes WHERE client_id = ? ORDER BY created_at, id');
    $out .= '<h2>Case notes</h2>' . ($notes ? '' : '<p>None.</p>');
    // A note drafted from a session recording made in the app says so under its heading (4.40.0).
    $noteRecs = recordings_for_notes(array_column($notes, 'id'));
    foreach ($notes as $n) $out .= '<h3>' . $e($n['subject']) . '</h3>' . (isset($noteRecs[(int)$n['id']]) ? '<p>' . $e(recording_summary($noteRecs[(int)$n['id']])) . '</p>' : '') . '<p>' . $e($n['note_type']) . ', ' . $e(fmt_datetime($n['created_at'])) . '</p><p style="white-space:pre-wrap">' . $e($n['body']) . '</p>';
    $ass = $one('SELECT assessment_date, primary_tech, summary FROM tech_assessments WHERE client_id = ? ORDER BY assessment_date');
    $out .= '<h2>Assessments</h2>' . ($ass ? '' : '<p>None.</p>');
    foreach ($ass as $a) $out .= '<h3>' . $date($a['assessment_date']) . ($a['primary_tech'] ? ': ' . $e($a['primary_tech']) : '') . '</h3><p style="white-space:pre-wrap">' . $e($a['summary']) . '</p>';
    $loans = $one('SELECT l.loaned_at, l.due_date, l.returned_at, q.name FROM equipment_loans l JOIN equipment q ON q.id = l.equipment_id WHERE l.client_id = ? ORDER BY l.loaned_at');
    $out .= '<h2>Equipment loans</h2>' . ($loans ? '<ul>' : '<p>None.</p>');
    foreach ($loans as $l) $out .= '<li>' . $e($l['name']) . ': loaned ' . $date($l['loaned_at']) . ($l['returned_at'] ? ', returned ' . $date($l['returned_at']) : ', not yet returned') . '</li>';
    $out .= $loans ? '</ul>' : '';
    $rels = client_releases($clientId);
    $cons = $one('SELECT guardian_name, signed_at, signed_name, withdrawn_at FROM consent_forms WHERE client_id = ? AND signed_at IS NOT NULL ORDER BY signed_at');
    $out .= '<h2>Consents and releases</h2>' . ($rels || $cons ? '<ul>' : '<p>None.</p>');
    foreach ($cons as $f) $out .= '<li>Guardian consent signed by ' . $e($f['signed_name']) . ' on ' . $date($f['signed_at']) . ($f['withdrawn_at'] ? ', withdrawn ' . $date($f['withdrawn_at']) : '') . '</li>';
    foreach ($rels as $r) $out .= '<li>Release for ' . $e($r['recipient_name']) . ' (' . $e($r['recipient_type']) . '): ' . $e(release_status($r)) . ($r['expires_on'] ? ', valid until ' . $date($r['expires_on']) : '') . '. Covers ' . $e($r['info_scope']) . '.</li>';
    $out .= ($rels || $cons) ? '</ul>' : '';
    $contact = (string)(cfg('support_email') ?: cfg('mail_from'));
    $out .= '<h2>Questions or corrections</h2><p>If anything here is wrong, ask for a correction from your portal' . ($contact !== '' ? ' or email ' . $e($contact) : '') . '.</p></body></html>';
    return $out;
}

/** Save the copy as a Resource document on the client's portal. Returns the document id, or 0.
 *  $via (4.49.0): what the apps add to the audit line (api_via_suffix()); '' from the website. */
function client_records_copy_publish(int $clientId, int $actor, string $via = ''): int {
    $html = client_records_copy_html($clientId);
    if ($html === '') return 0;
    $dir = cfg('upload_dir');
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $stored = bin2hex(random_bytes(16)) . '.html';
    if (file_put_contents($dir . '/' . $stored, $html) === false) return 0;
    try {
        db()->prepare('INSERT INTO client_documents (client_id, category, title, orig_name, path, uploaded_by) VALUES (?,?,?,?,?,?)')
            ->execute([$clientId, 'Resource', 'Copy of your records (' . date('F j, Y') . ')', 'your-records-' . date('Y-m-d') . '.html', $stored, $actor]);
        $docId = (int)db()->lastInsertId();
    } catch (Throwable $e) {
        @unlink($dir . '/' . $stored);
        throw $e;
    }
    audit($actor, 'client.export', 'client', $clientId, 'copy of records published to the portal (doc #' . $docId . ')' . $via);
    return $docId;
}

/* ---------- Phones signed in to the app (3.0.39); the Mac app too (4.41.0) ---------- */

/** Which app sent this request, from its X-App-Version (4.12.0; 4.41.0 the Mac app): "Android app"
 *  (the Android app's header ends "Android"), "Mac app" (the Mac app's starts "Mac", as in
 *  "Mac 4.41.0 (72)"), "iPhone app" for any other header, or $none when there is none. */
function app_client_name(string $none = 'iPhone app'): string {
    $h = (string)($_SERVER['HTTP_X_APP_VERSION'] ?? '');
    if (str_contains($h, 'Android')) return 'Android app';
    if (preg_match('/\bMac\b/', $h)) return 'Mac app';
    return $h !== '' ? 'iPhone app' : $none;
}

/** What the apps' actions add to the audit log and other stored lines (4.41.0): " (mobile)" from the
 *  phone apps (as before), " (Mac app)" from the Mac app. */
function api_via_suffix(): string {
    return app_request_is_mac() ? ' (Mac app)' : ' (mobile)';
}

/** The same without its leading space, for a detail that is only that: "(mobile)" or "(Mac app)". */
function api_via_tag(): string {
    return ltrim(api_via_suffix());
}

/** The word inside a longer bracket, as in "(to trash, mobile)": "mobile" or "Mac app". */
function api_via_word(): string {
    return app_request_is_mac() ? 'Mac app' : 'mobile';
}

/** A shared helper's channel as its audit line says it (4.41.0): "mobile" from the apps is
 *  api_via_word() ("Mac app" from the Mac); any other channel ("web", "voice") as it is. */
function app_channel_word(string $channel): string {
    return $channel === 'mobile' ? api_via_word() : $channel;
}

/** A client's status history line for a change made in the apps: "Updated from mobile" (the phone
 *  apps, as before) or "Updated from the Mac app". */
function api_via_updated(): string {
    return app_request_is_mac() ? 'Updated from the Mac app' : 'Updated from mobile';
}

/** Whether this request came from the Mac app (4.41.0). */
function app_request_is_mac(): bool {
    return app_client_name('') === 'Mac app';
}

/** The device a request came from, for sentences such as "Check the phone's clock" (4.41.0):
 *  "Mac" from the Mac app, "phone" otherwise (the phone apps' wording, unchanged). */
function app_device_word(): string {
    return app_request_is_mac() ? 'Mac' : 'phone';
}

/** What the Mac app's sessions carry after their name (4.41.0), so the list says which are Macs. */
const APP_MAC_DEVICE_SUFFIX = ' (Mac app)';

/** The device name kept with a new app session (verify and sso_exchange): the name the app gives,
 *  control characters made spaces, at most 120 characters, or null. From the Mac app it ends
 *  " (Mac app)" ("Mac app" alone when it gives none), so the list and its messages say "Mac". */
function app_device_name_to_store(mixed $given): ?string {
    $name = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_string($given) ? $given : '') ?? ''), 0, 120);
    if (!app_request_is_mac()) return $name !== '' ? $name : null;
    if ($name === '' || strcasecmp($name, 'Mac') === 0) return 'Mac app';
    return mb_substr($name, 0, 120 - mb_strlen(APP_MAC_DEVICE_SUFFIX)) . APP_MAC_DEVICE_SUFFIX;
}

/** The name as the app gave it, without the Mac app's " (Mac app)" ('' for the Mac app's "Mac app"): for the sign-in audit. */
function app_device_bare_name(string $stored): string {
    if ($stored === 'Mac app') return '';
    return str_ends_with($stored, APP_MAC_DEVICE_SUFFIX) ? substr($stored, 0, -strlen(APP_MAC_DEVICE_SUFFIX)) : $stored;
}

/** Whether an app session (an api_tokens row) is the Mac app's (4.41.0). */
function app_device_is_mac(array $d): bool {
    $n = (string)($d['device_name'] ?? '');
    return $n === 'Mac app' || str_ends_with($n, APP_MAC_DEVICE_SUFFIX);
}

/** "Mac" for the Mac app's session, "phone" for the phone apps' (4.41.0). */
function app_device_noun(array $d): string {
    return app_device_is_mac($d) ? 'Mac' : 'phone';
}

/** The noun for one of a person's app sessions by its id ("phone" when it is not found). */
function app_device_noun_for(int $tokenId, int $userId): string {
    $q = db()->prepare('SELECT device_name FROM api_tokens WHERE id = ? AND user_id = ?');
    $q->execute([$tokenId, $userId]);
    $row = $q->fetch();
    return $row ? app_device_noun($row) : 'phone';
}

/** One account's app sessions: in use, ended in the last 90 days (a phone switched off can
 *  still be reported lost, 4.27.0), waiting to be wiped, or sent the wipe in the last 30 days. */
function app_devices(int $userId): array {
    try {
        $q = db()->prepare('SELECT id, device_name, created_at, last_used_at, expires_at, wipe_requested_at, wiped_at, (expires_at > NOW()) AS live FROM api_tokens
            WHERE user_id = ? AND (expires_at > DATE_SUB(NOW(), INTERVAL 90 DAY)
                OR (wipe_requested_at IS NOT NULL AND (wiped_at IS NULL OR wiped_at > DATE_SUB(NOW(), INTERVAL 30 DAY)))) ORDER BY COALESCE(last_used_at, created_at) DESC');
        $q->execute([$userId]);
        return $q->fetchAll();
    } catch (PDOException $e) {
        return []; // mig_3.0.39 not run yet
    }
}

/** A device's state in words. */
function app_device_state(array $d): string {
    // The app removes the session when it confirms the wipe (4.27.0), so a row with
    // wiped_at was told to wipe but has not confirmed yet.
    if (!empty($d['wiped_at'])) return 'Told to wipe ' . fmt_datetime_words($d['wiped_at']) . ': told again each time it connects until the app confirms';
    if (!empty($d['wipe_requested_at'])) return 'Reported lost: wiped the next time it connects';
    if (isset($d['live']) && !(int)$d['live']) return 'Signed out ' . fmt_datetime_words($d['expires_at']) . ' when the session ended; it can still be reported lost';
    return 'Signed in' . ($d['last_used_at'] ? ', last used ' . fmt_datetime_words($d['last_used_at']) : '');
}

/** Sign one phone out ($lost false), or report it lost so it wipes itself ($lost true). */
function app_device_action(int $tokenId, int $userId, bool $lost, int $actor, string $via = ''): bool {
    if ($lost) {
        // An expired session can be flagged too (4.27.0): the row is kept, and the phone
        // gets the wipe whenever it next connects (api.php finds wipe-pending rows past expiry).
        $u = db()->prepare('UPDATE api_tokens SET wipe_requested_at = NOW() WHERE id = ? AND user_id = ? AND wipe_requested_at IS NULL');
        $u->execute([$tokenId, $userId]);
    } else {
        $u = db()->prepare('DELETE FROM api_tokens WHERE id = ? AND user_id = ? AND wipe_requested_at IS NULL');
        $u->execute([$tokenId, $userId]);
    }
    if ($u->rowCount() !== 1) return false;
    sso_codes_revoke($userId);   // 4.39.0: and the app's unredeemed Microsoft sign-in codes
    audit($actor, $lost ? 'user.device_lost' : 'user.device_signout', 'user', $userId, 'app session #' . $tokenId . $via);
    return true;
}

/** A device's name as the list shows it ("A phone" when the phone app gave none). */
function app_device_name(array $d): string {
    return (string)($d['device_name'] ?: 'A phone');
}

/** One phone in words, as the list reads it (4.36.0, shared with the apps): "<name>: signed in <date>. <state>." */
function app_device_line(array $d): string {
    return app_device_name($d) . ': signed in ' . fmt_date_words($d['created_at']) . '. ' . app_device_state($d) . '.';
}

/** Which buttons a phone has (4.36.0, shared with the apps): Sign out only while its session is
 *  live, Report lost and wipe until it is flagged; neither once reported lost or told to wipe. */
function app_device_buttons(array $d): array {
    $flagged = !empty($d['wipe_requested_at']) || !empty($d['wiped_at']);
    $live = !isset($d['live']) || (int)$d['live'] === 1;
    return ['sign_out' => !$flagged && $live, 'report_lost' => !$flagged];
}

/** What the person is told after Sign out or Report lost and wipe (account.php and the apps).
 *  $noun (4.41.0): "Mac" for the Mac app's session (app_device_noun), else "phone". */
function app_device_action_message(bool $ok, bool $lost, string $noun = 'phone'): string {
    if (!$ok) return 'That ' . $noun . ' was already signed out or reported lost.';
    return $lost ? 'Reported lost. The next time that ' . $noun . ' connects, the app removes everything it keeps and signs out. Change your password too if someone may know it.'
        : 'That ' . $noun . ' is signed out of the app.';
}

/** The devices list's heading and introduction (account.php, users.php; 4.41.0: Macs too). */
const APP_DEVICES_HEADING = 'Phones and Macs signed in to the app';
const APP_DEVICES_INTRO = 'If a phone or Mac is lost or stolen, choose Report lost and wipe: the next time it connects, the app removes its drafts, unsent offline entries and saved lists, and signs out.';

/** The devices list and its buttons, for users.php (an administrator) and account.php (oneself). */
function app_devices_html(array $devices, string $action, array $hidden): string {
    if (!$devices) return '<p class="muted">Not signed in to the app on any phone or Mac.</p>';
    $fields = '';
    foreach ($hidden as $k => $v) $fields .= '<input type="hidden" name="' . h($k) . '" value="' . h((string)$v) . '">';
    $out = '<ul>';
    foreach ($devices as $d) {
        $name = app_device_name($d);
        $out .= '<li><strong>' . h($name) . '</strong>' . h(substr(app_device_line($d), strlen($name)));
        $buttons = app_device_buttons($d);
        if ($buttons['report_lost']) {
            $out .= '<form method="post" action="' . h($action) . '" class="inline-form">' . csrf_field() . $fields
                . '<input type="hidden" name="device_id" value="' . (int)$d['id'] . '">'
                . ($buttons['sign_out'] ? '<button type="submit" name="device_signout" value="1" class="btn btn-secondary btn-sm">Sign out<span class="visually-hidden"> ' . h($name) . '</span></button> ' : '')
                . '<button type="submit" name="device_lost" value="1" class="btn btn-danger btn-sm" onclick="return confirm(' . h(json_encode('Report ' . $name . ' lost? The next time it connects, the app removes its drafts, its unsent offline entries and its saved lists, and signs out. Entries not yet sent are lost.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) . ');">Report lost and wipe<span class="visually-hidden"> ' . h($name) . '</span></button></form>';
        }
        $out .= '</li>';
    }
    return $out . '</ul>';
}

/** The confirmation once a paper release is recorded (4.37.0: shared by client.php and the apps'
 *  request_release with method Paper). $v is release_input()'s values. */
function release_paper_message(array $v): string {
    return 'Paper release recorded for ' . $v['recipient_name'] . '. It is valid until ' . fmt_date_words(date('Y-m-d', strtotime($v['signed_on'] . ' +' . release_validity_days() . ' days'))) . '.';
}

/** One release as client.php's Releases list says it (4.37.0: shared with the apps' client reply):
 *  the recipient and kind, the state, when it was signed, expired, withdrawn or emailed, and what it
 *  covers and why. */
function release_row_text(array $rel): string {
    $rs = release_status($rel);
    $state = match ($rs) {
        'Current' => 'signed by ' . $rel['signed_name'] . ' on ' . fmt_date($rel['signed_at']) . ($rel['method'] === 'Paper' ? ' (paper)' : '') . ', valid until ' . fmt_date($rel['expires_on']) . '.',
        'Expired' => 'expired on ' . fmt_date($rel['expires_on']) . '.',
        'Withdrawn' => 'on ' . fmt_date($rel['withdrawn_at']) . '.',
        default => 'emailed to ' . $rel['signer_name'] . ' on ' . fmt_date($rel['sent_at']) . '.',
    };
    return $rel['recipient_name'] . ' (' . $rel['recipient_type'] . '): ' . $rs . ' ' . $state . ' Covers: ' . $rel['info_scope'] . '. Purpose: ' . $rel['purpose'] . '.';
}

/** Whether a release can still be recorded as withdrawn (Current or Awaiting signature). */
function release_can_withdraw(array $rel): bool {
    return in_array(release_status($rel), ['Current', 'Awaiting signature'], true);
}

/** The client's latest signed guardian consent (id, withdrawn_at, signed_name, signed_at), or null. */
function consent_latest_signed(int $clientId): ?array {
    $ls = db()->prepare('SELECT id, withdrawn_at, signed_name, signed_at FROM consent_forms WHERE client_id = ? AND signed_at IS NOT NULL ORDER BY signed_at DESC, id DESC LIMIT 1');
    $ls->execute([$clientId]);
    return $ls->fetch() ?: null;
}

/**
 * Record that the guardian withdrew their signed consent (4.37.0: moved from client.php, shared with
 * the apps' withdraw_consent). Only the client's latest signed consent, and only the one shown when
 * the screen was loaded ($consentId): a stale screen never withdraws a consent signed since.
 * Returns ['ok' => true, 'message'] or ['ok' => false, 'error'].
 */
function consent_withdraw(int $clientId, int $consentId, int $actor): array {
    $latest = consent_latest_signed($clientId);
    if (!$latest || (int)$latest['id'] !== $consentId) {
        return ['ok' => false, 'error' => 'The guardian consent on this record has changed since the page was loaded, so nothing was withdrawn. Check the consent shown below and try again.'];
    }
    $wd = db()->prepare('UPDATE consent_forms SET withdrawn_at = NOW(), withdrawn_by = ? WHERE id = ? AND client_id = ? AND withdrawn_at IS NULL');
    $wd->execute([$actor, (int)$latest['id'], $clientId]);
    if ($wd->rowCount() === 0) return ['ok' => false, 'error' => 'That consent was already recorded as withdrawn.'];
    audit($actor, 'consent.withdraw', 'client', $clientId, 'consent #' . (int)$latest['id']);
    return ['ok' => true, 'message' => 'Guardian consent recorded as withdrawn. Request a new consent below when the guardian agrees again.'];
}

/** Record that the privacy notice was given, and how (4.37.0: moved from client.php, shared with the
 *  apps' record_privacy_notice). Returns ['ok' => true, 'message'] or ['ok' => false, 'error']. */
function privacy_notice_record(int $clientId, string $how, int $actor, string $channel = 'web'): array {
    if (!in_array($how, PRIVACY_NOTICE_METHODS, true)) return ['ok' => false, 'error' => 'Choose how the privacy notice was given.'];
    db()->prepare('UPDATE clients SET privacy_notice_at = NOW(), privacy_notice_by = ?, privacy_notice_how = ? WHERE id = ?')->execute([$actor, $how, $clientId]);
    audit($actor, 'client.privacy_notice', 'client', $clientId, $how . ($channel === 'mobile' ? api_via_suffix() : ''));
    return ['ok' => true, 'message' => 'Recorded: privacy notice given (' . mb_strtolower($how) . ').'];
}

/** The privacy notice line client.php shows, without its link. $client needs privacy_notice_at and _how. */
function privacy_notice_text(array $client): string {
    return !empty($client['privacy_notice_at'])
        ? 'Given ' . fmt_date_words($client['privacy_notice_at']) . ' (' . mb_strtolower((string)$client['privacy_notice_how']) . ').'
        : 'Not recorded. The notice is at the privacy notice page.';
}

/** A release as the apps' client reply sends it (4.37.0 adds text, can_withdraw, withdrawn_at, sent_at). */
function release_api_row(array $r): array {
    return ['id' => (int)$r['id'], 'recipient_type' => $r['recipient_type'], 'recipient_name' => $r['recipient_name'],
        'status' => release_status($r), 'signed_name' => $r['signed_name'], 'signed_at' => $r['signed_at'], 'expires_on' => $r['expires_on'],
        'info_scope' => $r['info_scope'], 'purpose' => $r['purpose'], 'method' => $r['method'],
        'text' => release_row_text($r), 'can_withdraw' => release_can_withdraw($r), 'withdrawn_at' => $r['withdrawn_at'] ?? null, 'sent_at' => $r['sent_at'] ?? null];
}
