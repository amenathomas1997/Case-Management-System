<?php
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
csrf_check();
$user = require_login();
require_perm('clients');

$id = (int)($_GET['id'] ?? 0);
$stmt = db()->prepare('SELECT * FROM clients WHERE id = ?');
$stmt->execute([$id]);
$client = $stmt->fetch();
if (!$client) { flash('Client not found.', 'error'); redirect('clients.php'); }
scope_check_client($client, $user);
// Who opened the file is recorded (once per person per client in 30 minutes).
if ($_SERVER['REQUEST_METHOD'] === 'GET') record_client_view((int)$user['id'], $id, 'client page');

$tab = $_GET['tab'] ?? 'overview';
if (!in_array($tab, ['overview','notes','assessments','tracks','documents','history'], true)) $tab = 'overview';

/* ---- POST: purge an ARCHIVED record permanently (admin; export first) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['purge_client'])) {
    if (!can('admin') || $client['archived_at'] === null) {
        flash('Only archived records can be purged, and only by an administrator.', 'error');
        redirect("client.php?id=$id");
    }
    // A hold, an open incident or an unpaid invoice keeps the record (3.0.37).
    if ($blockers = client_purge_blockers($id)) {
        flash('This record was not purged: ' . implode(', ', $blockers) . '.', 'error');
        redirect("client.php?id=$id");
    }
    $pdo = db();
    $purgeFiles = [];
    $returnedEquipment = [];
    $freedEquipment = []; // equipment id => true for each item this purge puts back to Available
    $purgeCounts = ['referrals' => 0, 'incidents' => 0, 'trash' => 0, 'notifications' => 0, 'audit' => 0];
    $redactedIncidents = [];
    $closedRepairs = [];
    $openInvoices = [];
    $pdo->beginTransaction();
    try {
        // The client row is locked and checked again first: a restore (or anything
        // that adds to the record) waits for the purge, and a record restored
        // while this page was open is never purged.
        $lockClient = $pdo->prepare('SELECT * FROM clients WHERE id = ? FOR UPDATE');
        $lockClient->execute([$id]);
        $locked = $lockClient->fetch();
        if (!$locked || $locked['archived_at'] === null) {
            $pdo->rollBack();
            flash('This record is no longer archived (it was restored or changed while the page was open), so nothing was purged.', 'error');
            redirect("client.php?id=$id");
        }
        // A hold placed while this page was open (or in the same moment) is seen on
        // the locked row, so the record is kept (4.27.0).
        if (!empty($locked['hold_at'])) {
            $pdo->rollBack();
            flash('This record was not purged: it was placed on hold (' . (string)$locked['hold_reason'] . ').', 'error');
            redirect("client.php?id=$id");
        }
        // List the stored files (documents, assessment attachments, signatures)
        // now, but remove them only after the commit below: a purge that fails
        // and rolls back must not leave rows pointing at files already deleted.
        // Locking reads, so a document or log trashed meanwhile is seen as it is now.
        $fq = $pdo->prepare('SELECT path FROM client_documents WHERE client_id = ? FOR UPDATE');
        $fq->execute([$id]);
        $purgeFiles = $fq->fetchAll(PDO::FETCH_COLUMN);
        $fq = $pdo->prepare('SELECT attachment_path FROM tech_assessments WHERE client_id = ? AND attachment_path IS NOT NULL FOR UPDATE');
        $fq->execute([$id]);
        $purgeFiles = array_merge($purgeFiles, $fq->fetchAll(PDO::FETCH_COLUMN));
        // Trashed documents, notes, work logs and expenses of this client are part
        // of the record too: their trash entries (and stored files) go with it.
        // Tracks are locked before their work logs, the order invoicing uses.
        $tq = $pdo->prepare('SELECT id FROM training_tracks WHERE client_id = ? FOR UPDATE');
        $tq->execute([$id]);
        $purgeTrackIds = array_map('intval', $tq->fetchAll(PDO::FETCH_COLUMN));
        $fq = $pdo->prepare('SELECT w.signature_path FROM work_logs w JOIN training_tracks t ON t.id = w.track_id WHERE t.client_id = ? AND w.signature_path IS NOT NULL FOR UPDATE');
        $fq->execute([$id]);
        $purgeFiles = array_merge($purgeFiles, $fq->fetchAll(PDO::FETCH_COLUMN));
        // Signatures drawn when signing in person (4.25.0).
        $fq = $pdo->prepare('SELECT signature_path FROM client_signatures WHERE client_id = ? AND signature_path IS NOT NULL FOR UPDATE');
        $fq->execute([$id]);
        $purgeFiles = array_merge($purgeFiles, $fq->fetchAll(PDO::FETCH_COLUMN));
        // Invoices still awaiting payment, or paid short, are open receivables:
        // they go with the record (the confirmation said so), and the audit entry
        // below keeps their numbers and the amount outstanding.
        $iq = $pdo->prepare("SELECT i.invoice_number, i.status, i.total_amount - COALESCE(i.paid_amount, 0) - i.written_off AS owed
            FROM invoices i JOIN training_tracks t ON t.id = i.track_id
            WHERE t.client_id = ? AND " . INVOICE_OPEN_SQL);
        $iq->execute([$id]);
        $openInvoices = $iq->fetchAll();
        $purgeTrashIds = [];
        $trashedRefs = [];
        foreach ($pdo->query("SELECT id, entity, entity_id, payload FROM trash WHERE entity IN ('client_documents','client_notes','work_logs','track_expenses') FOR UPDATE") as $tr) {
            $pl = json_decode((string)$tr['payload'], true);
            if (!is_array($pl)) continue;
            $mine = in_array($tr['entity'], ['work_logs', 'track_expenses'], true)
                ? in_array((int)($pl['track_id'] ?? 0), $purgeTrackIds, true)
                : (int)($pl['client_id'] ?? 0) === $id;
            if (!$mine) continue;
            $purgeTrashIds[] = (int)$tr['id'];
            $trashedRefs[(string)$tr['entity']][] = (int)$tr['entity_id'];
            if ($tr['entity'] === 'client_documents' && !empty($pl['path'])) $purgeFiles[] = (string)$pl['path'];
            if ($tr['entity'] === 'work_logs' && !empty($pl['signature_path'])) $purgeFiles[] = (string)$pl['signature_path'];
        }
        // Loaned equipment comes back first: deleting an open loan would leave
        // the item stuck 'On Loan' with no loan left to return. Same lock order
        // and status rules as return_equipment() (which runs its own transaction).
        $ol = $pdo->prepare('SELECT id, equipment_id FROM equipment_loans WHERE client_id = ? AND returned_at IS NULL ORDER BY equipment_id, id');
        $ol->execute([$id]);
        foreach ($ol->fetchAll() as $loan) {
            $eqId = (int)$loan['equipment_id'];
            $lock = $pdo->prepare('SELECT status FROM equipment WHERE id = ? FOR UPDATE');
            $lock->execute([$eqId]);
            $eqStatus = $lock->fetchColumn();
            $pdo->prepare("UPDATE equipment_loans SET returned_at = CURDATE(), notes = 'Returned on client purge' WHERE id = ? AND returned_at IS NULL")
                ->execute([(int)$loan['id']]);
            $pdo->prepare("UPDATE equipment_followups SET status = 'Skipped' WHERE loan_id = ? AND status = 'Pending'")
                ->execute([(int)$loan['id']]);
            $stillOut = $pdo->prepare('SELECT id FROM equipment_loans WHERE equipment_id = ? AND returned_at IS NULL LIMIT 1 FOR UPDATE');
            $stillOut->execute([$eqId]);
            if ($eqStatus === false || $stillOut->fetchColumn()) continue;
            $newStatus = in_array($eqStatus, ['Repair', 'Retired'], true) ? $eqStatus : 'Available';
            try {
                $pending = $pdo->prepare("SELECT id FROM at_records WHERE equipment_id=? AND ((kind='repair' AND status NOT IN ('Resolved','Cancelled')) OR (kind='reuse' AND status IN ('Intake','Refurbishing'))) LIMIT 1 FOR UPDATE");
                $pending->execute([$eqId]);
                if ($pending->fetchColumn()) $newStatus = 'Repair';
            } catch (PDOException $e) {
                if ((string)$e->getCode() !== '42S02') throw $e; // Older schema before the AT migration.
            }
            $pdo->prepare('UPDATE equipment SET status = ? WHERE id = ?')->execute([$newStatus, $eqId]);
            $returnedEquipment[$eqId] = $newStatus;
            if ($newStatus === 'Available') $freedEquipment[$eqId] = true;
        }
        // Organisation equipment workflows outlive the client. A redeployed device's
        // reuse intake (donor, inspection, sanitisation and data-wipe evidence) is
        // kept, detached from the client, instead of cascading away with it. An open
        // repair goes with the record, so the device is put back as cancelling the
        // repair would (its status from before the repair, when that is known) rather
        // than left in Repair with no workflow to explain it; each one is audited.
        try {
            $pdo->prepare("UPDATE at_records SET client_id = NULL, version = version + 1 WHERE client_id = ? AND kind = 'reuse'")->execute([$id]);
            $or = $pdo->prepare("SELECT id, equipment_id, details FROM at_records WHERE client_id = ? AND kind = 'repair'
                AND status NOT IN ('Resolved','Cancelled') AND equipment_id IS NOT NULL ORDER BY equipment_id, id");
            $or->execute([$id]);
            foreach ($or->fetchAll() as $rep) {
                $eqId = (int)$rep['equipment_id'];
                $lock = $pdo->prepare('SELECT status FROM equipment WHERE id = ? FOR UPDATE');
                $lock->execute([$eqId]);
                $eqStatus = $lock->fetchColumn();
                $newStatus = $eqStatus;
                // Only a device the repair holds in Repair is changed; one on loan
                // elsewhere, retired or set by hand since is left as it is.
                if ($eqStatus === 'Repair') {
                    $out = $pdo->prepare('SELECT id FROM equipment_loans WHERE equipment_id = ? AND returned_at IS NULL LIMIT 1 FOR UPDATE');
                    $out->execute([$eqId]);
                    $other = $pdo->prepare("SELECT id FROM at_records WHERE equipment_id = ? AND NOT (kind = 'repair' AND client_id = ?)
                        AND ((kind='repair' AND status NOT IN ('Resolved','Cancelled')) OR (kind='reuse' AND status IN ('Intake','Refurbishing'))) LIMIT 1 FOR UPDATE");
                    $other->execute([$eqId, $id]);
                    $prior = (json_decode((string)$rep['details'], true) ?: [])['prior_status'] ?? null;
                    if ($out->fetchColumn()) $newStatus = 'On Loan';
                    elseif (!$other->fetchColumn() && in_array($prior, ['Available', 'Repair'], true)) $newStatus = $prior;
                    if ($newStatus !== $eqStatus) {
                        $pdo->prepare('UPDATE equipment SET status = ? WHERE id = ?')->execute([$newStatus, $eqId]);
                        if ($newStatus === 'Available') $freedEquipment[$eqId] = true;
                    }
                }
                $closedRepairs[(int)$rep['id']] = [$eqId, $eqStatus === false ? null : (string)$newStatus];
            }
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '42S02') throw $e; // Older schema before the AT migration.
        }
        // The audit trail keeps who did what and when, but the free text earlier
        // entries copied from this record (the name, note subjects, document
        // titles, scores) is removed with it. Entries are found by the record they
        // were written against: the client and each record removed below (the
        // incidents kept above, and reuse intakes kept for the device, keep theirs).
        // Records merged into this one before 4.29.0 kept their audit entries under their own
        // (removed) id: those ids are read from this record's merge entries, a merge of a merge
        // included, so their details are cleared too. Ids still on file are never taken.
        $mergedIds = [];
        $mergeQ = $pdo->prepare("SELECT detail FROM audit_log WHERE action = 'client.merge' AND entity = 'client' AND entity_id = ?");
        $onFile = $pdo->prepare('SELECT 1 FROM clients WHERE id = ?');
        for ($todo = [$id]; $todo && count($mergedIds) < 500;) {
            $mergeQ->execute([array_shift($todo)]);
            foreach ($mergeQ->fetchAll(PDO::FETCH_COLUMN) as $md) {
                if (!preg_match('/^merged #(\d+) /', (string)$md, $mm)) continue;
                $mid = (int)$mm[1];
                if ($mid === $id || isset($mergedIds[$mid])) continue;
                $onFile->execute([$mid]);
                if ($onFile->fetchColumn()) continue;
                $mergedIds[$mid] = true;
                $todo[] = $mid;
            }
        }
        $mergedIds = array_keys($mergedIds);
        $auditRefs = ['client' => [$id, ...$mergedIds], 'track' => $purgeTrackIds];
        foreach ([
            'goal' => 'SELECT x.id FROM smart_goals x JOIN training_tracks t ON t.id = x.track_id WHERE t.client_id = ?',
            'homework' => 'SELECT x.id FROM homework x JOIN training_tracks t ON t.id = x.track_id WHERE t.client_id = ?',
            'invoice' => 'SELECT x.id FROM invoices x JOIN training_tracks t ON t.id = x.track_id WHERE t.client_id = ?',
            'work_logs' => 'SELECT x.id FROM work_logs x JOIN training_tracks t ON t.id = x.track_id WHERE t.client_id = ?',
            'track_expenses' => 'SELECT x.id FROM track_expenses x JOIN training_tracks t ON t.id = x.track_id WHERE t.client_id = ?',
            'session' => 'SELECT id FROM scheduled_sessions WHERE client_id = ?',
            'referral' => 'SELECT id FROM referrals WHERE client_id = ?',
            'task' => 'SELECT id FROM tasks WHERE client_id = ? OR referral_id IN (SELECT id FROM referrals WHERE client_id = ?)',
            'client_documents' => 'SELECT id FROM client_documents WHERE client_id = ?',
            'client_notes' => 'SELECT id FROM client_notes WHERE client_id = ?',
            'at_record' => 'SELECT id FROM at_records WHERE client_id = ?',
            'device_request' => 'SELECT id FROM device_requests WHERE client_id = ?',
            'worksite_assessment' => 'SELECT id FROM worksite_assessments WHERE client_id = ?',
            'access_booking' => 'SELECT id FROM access_bookings WHERE client_id = ?',
            'incoming_authorization' => 'SELECT id FROM incoming_authorizations WHERE client_id = ? OR track_id IN (SELECT id FROM training_tracks WHERE client_id = ?)',
        ] as $entity => $sql) {
            try {
                $cq = $pdo->prepare($sql);
                $cq->execute(array_fill(0, substr_count($sql, '?'), $id));
                $auditRefs[$entity] = array_map('intval', $cq->fetchAll(PDO::FETCH_COLUMN));
            } catch (PDOException $e) {
                if ((string)$e->getCode() !== '42S02') throw $e; // A table from a later migration.
            }
        }
        foreach ($trashedRefs as $entity => $refIds) $auditRefs[$entity] = array_merge($auditRefs[$entity] ?? [], $refIds);
        $auditWhere = [];
        $auditParams = ['[Removed on retention purge]'];
        foreach ($auditRefs as $entity => $refIds) {
            $refIds = array_values(array_unique(array_filter($refIds)));
            if (!$refIds) continue;
            $auditWhere[] = '(entity = ? AND entity_id IN (' . implode(',', array_fill(0, count($refIds), '?')) . '))';
            array_push($auditParams, $entity, ...$refIds);
        }
        // Found with a plain read and changed by id, so other staff's audit entries
        // are never held up while the purge runs.
        $aq = $pdo->prepare('SELECT id FROM audit_log WHERE detail IS NOT NULL AND detail <> ? AND (' . implode(' OR ', $auditWhere) . ')');
        $aq->execute($auditParams);
        $auditIds = array_map('intval', $aq->fetchAll(PDO::FETCH_COLUMN));
        foreach (array_chunk($auditIds, 500) as $chunk) {
            $pdo->prepare('UPDATE audit_log SET detail = ? WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')')
                ->execute(array_merge(['[Removed on retention purge]'], $chunk));
        }
        $purgeCounts['audit'] = count($auditIds);
        // Authorization emails matched to this client (or to its tracks) keep the
        // authorization number and dates for the agency's books, but the client's
        // name, the counselor and the full email text go with the record (4.27.0).
        // The row itself stays, so its message key still stops the same email
        // from being imported again; a waiting one is dismissed.
        try {
            $iaWhere = 'client_id = ?' . ($purgeTrackIds ? ' OR track_id IN (' . implode(',', array_fill(0, count($purgeTrackIds), '?')) . ')' : '');
            $pdo->prepare("UPDATE incoming_authorizations SET client_name = NULL, counselor_name = NULL, counselor_email = NULL, email_text = NULL,
                client_id = NULL, status = IF(status = 'New', 'Dismissed', status) WHERE $iaWhere")
                ->execute([$id, ...$purgeTrackIds]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '42S02') throw $e; // mig_3.0.48 not run yet
        }
        // Track children first, then client children, then the client.
        $pdo->prepare('DELETE w FROM work_logs w JOIN training_tracks t ON t.id = w.track_id WHERE t.client_id = ?')->execute([$id]);
        $pdo->prepare('DELETE g FROM smart_goals g JOIN training_tracks t ON t.id = g.track_id WHERE t.client_id = ?')->execute([$id]);
        $pdo->prepare('DELETE hw FROM homework hw JOIN training_tracks t ON t.id = hw.track_id WHERE t.client_id = ?')->execute([$id]);
        $pdo->prepare('DELETE e FROM track_expenses e JOIN training_tracks t ON t.id = e.track_id WHERE t.client_id = ?')->execute([$id]);
        $pdo->prepare('DELETE i FROM invoices i JOIN training_tracks t ON t.id = i.track_id WHERE t.client_id = ?')->execute([$id]);
        $pdo->prepare('DELETE a FROM auth_amendments a JOIN training_tracks t ON t.id = a.track_id WHERE t.client_id = ?')->execute([$id]);
        $pdo->prepare('DELETE ra FROM report_acks ra WHERE ra.client_id = ?')->execute([$id]);
        foreach (['scheduled_sessions','training_tracks','client_notes','tech_assessments','client_documents',
                  'consent_forms','surveys','equipment_loans','client_status_history','portal_tokens','tasks'] as $tbl) {
            $pdo->prepare("DELETE FROM {$tbl} WHERE client_id = ?")->execute([$id]);
        }
        // The referral rows carry their own copy of the client's details (name,
        // date of birth, contact, free-text narrative), so they are removed with
        // the record rather than detached from it.
        $pdo->prepare('DELETE FROM tasks WHERE referral_id IN (SELECT id FROM referrals WHERE client_id = ?)')->execute([$id]);
        // Staff notifications quote the client's name (survey scores, consent,
        // referral assignment, portal requests, AT due dates) and link to the
        // record, its referrals, its portal requests or its AT records: they go
        // too. Links are matched whole, so client 12 never removes client 120's.
        $rq = $pdo->prepare('SELECT id FROM referrals WHERE client_id = ?');
        $rq->execute([$id]);
        $noteLinks = [];
        // Signed-document and homework-help alerts name the client too (4.29.0), and so may
        // alerts still linked to a record merged into this one before merges re-linked them.
        foreach ([$id, ...$mergedIds] as $nid) array_push($noteLinks, 'client.php?id=' . $nid, 'messages.php?client=' . $nid, 'portal_requests.php?client=' . $nid,
            'signatures.php?client=' . $nid, 'workflows.php?view=homework&client_id=' . $nid);
        // Session alerts quote the client's first name and link to the session.
        foreach ($auditRefs['session'] ?? [] as $sid) $noteLinks[] = 'schedule.php#s-' . (int)$sid;
        foreach ($rq->fetchAll(PDO::FETCH_COLUMN) as $rid) $noteLinks[] = 'referrals.php?view=' . (int)$rid;
        // AT records still tied to the client cascade away with it (reuse intakes
        // were detached above and keep their reminders).
        try {
            $aq = $pdo->prepare('SELECT id FROM at_records WHERE client_id = ?');
            $aq->execute([$id]);
            foreach ($aq->fetchAll(PDO::FETCH_COLUMN) as $aid) $noteLinks[] = 'at_services.php?id=' . (int)$aid;
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '42S02') throw $e; // Older schema before the AT migration.
        }
        $nParams = [];
        foreach ($noteLinks as $nl) array_push($nParams, $nl, $nl . '&%', $nl . '#%');
        $nWhere = implode(' OR ', array_fill(0, count($noteLinks), '(link = ? OR link LIKE ? OR link LIKE ?)'));
        // Portal-request alerts written before the link named the client read
        // '<name> sent a ...' under the bare queue link: matched by the exact name,
        // and only when no other client shares it (that client's alerts stay).
        $sameName = $pdo->prepare('SELECT 1 FROM clients WHERE name = ? AND id <> ? LIMIT 1');
        $sameName->execute([(string)$client['name'], $id]);
        if (trim((string)$client['name']) !== '' && !$sameName->fetchColumn()) {
            $nWhere .= " OR (link = 'portal_requests.php' AND message LIKE ?)";
            $nParams[] = addcslashes((string)$client['name'], '\\%_') . ' sent a %';
        }
        $nd = $pdo->prepare('DELETE FROM notifications WHERE ' . $nWhere);
        $nd->execute($nParams);
        $purgeCounts['notifications'] = $nd->rowCount();
        $del = $pdo->prepare('DELETE FROM referrals WHERE client_id = ?');
        $del->execute([$id]);
        $purgeCounts['referrals'] = $del->rowCount();
        // Incident reports are the organisation's own safety record, so they are
        // kept: detached from the client, with the free text that can name or
        // describe the client (narrative, action taken, location) replaced.
        $iq = $pdo->prepare('SELECT id FROM incidents WHERE client_id = ? FOR UPDATE');
        $iq->execute([$id]);
        $redactedIncidents = array_map('intval', $iq->fetchAll(PDO::FETCH_COLUMN));
        if ($redactedIncidents) {
            $removed = '[Removed when the client record was purged]';
            $pdo->prepare("UPDATE incidents SET client_id = NULL, description = ?,
                action_taken = CASE WHEN action_taken IS NULL OR action_taken = '' THEN action_taken ELSE ? END,
                location = CASE WHEN location IS NULL OR location = '' THEN location ELSE ? END
                WHERE id IN (" . implode(',', array_fill(0, count($redactedIncidents), '?')) . ')')
                ->execute(array_merge([$removed, $removed, $removed], $redactedIncidents));
        }
        $purgeCounts['incidents'] = count($redactedIncidents);
        if ($purgeTrashIds) {
            $pdo->prepare('DELETE FROM trash WHERE id IN (' . implode(',', array_fill(0, count($purgeTrashIds), '?')) . ')')->execute($purgeTrashIds);
            $purgeCounts['trash'] = count($purgeTrashIds);
        }
        $pdo->prepare('DELETE FROM clients WHERE id = ? AND archived_at IS NOT NULL')->execute([$id]);
        // An item back in stock goes to the client who has waited longest for it, as
        // after a return (this client's own holds went with the record just above).
        // The helper checks the item is still Available, audits the promotion and
        // tells that client's instructor.
        foreach (array_keys($freedEquipment) as $eqId) promote_equipment_waitlist((int)$eqId, (int)$user['id']);
        $pdo->commit();
    } catch (HeadlessRedirect $went) {
        throw $went;   // the app API's signal that the page went to another page (inc/headless.php): not a failure
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Client purge failed: ' . get_class($e) . ' (code ' . $e->getCode() . ')');
        flash('Purge failed and nothing was removed. Please try again; if it keeps failing, contact support.', 'error');
        redirect("client.php?id=$id");
    }
    // The rows are gone for good now, so the stored files can follow.
    foreach ($purgeFiles as $purgePath) {
        if (!empty($purgePath)) @unlink(cfg('upload_dir') . '/' . basename((string)$purgePath));
    }
    // 4.30.0: accessible copies of the client's invoices and statements, and so their links, go too.
    require_once __DIR__ . '/inc/app_pdf.php';
    doc_link_forget_client($id);
    foreach ($returnedEquipment as $eqId => $eqStatus) {
        audit($user['id'], 'equipment.return', 'equipment', (int)$eqId, 'returned on client purge (now ' . $eqStatus . ')');
    }
    foreach ($closedRepairs as $repId => [$eqId, $eqStatus]) {
        audit($user['id'], 'equipment.repair_removed', 'equipment', $eqId, 'open repair #' . $repId . ' removed with the purged client record'
            . ($eqStatus !== null ? ' (device now ' . $eqStatus . ')' : ''));
    }
    foreach ($redactedIncidents as $incId) {
        audit($user['id'], 'incident.redact', 'incident', $incId, 'detached from client #' . $id . ' and its details removed on retention purge');
    }
    if ($openInvoices) {
        // Invoice numbers and amounts only (no client details), so the receivables
        // that went with the record can still be reconciled.
        audit($user['id'], 'invoice.purged', 'client', $id, count($openInvoices) . ' unpaid or short-paid invoice(s) removed with the record, '
            . fmt_money((float)array_sum(array_column($openInvoices, 'owed'))) . ' outstanding: '
            . implode(', ', array_map(fn($iv) => $iv['invoice_number'] . ' (' . $iv['status'] . ', ' . fmt_money((float)$iv['owed']) . ')', $openInvoices)));
    }
    // The name is not written here: the trail keeps only the record number.
    audit($user['id'], 'client.purge', 'client', $id, 'Retention purge (' . $purgeCounts['referrals'] . ' referral(s), '
        . $purgeCounts['trash'] . ' trashed item(s) removed; ' . $purgeCounts['incidents'] . ' incident(s) kept but detached and redacted; '
        . count($returnedEquipment) . ' loaned item(s) returned; ' . count($closedRepairs) . ' open repair(s) removed; '
        . $purgeCounts['notifications'] . ' staff notification(s) removed; details cleared from ' . $purgeCounts['audit'] . ' earlier audit entries)');
    flash('The record for ' . $client['name'] . ' was permanently purged, including '
        . $purgeCounts['referrals'] . ' referral(s) and ' . $purgeCounts['trash'] . ' item(s) in the trash.'
        . ' The audit trail keeps who did what and when for this record, with the details removed.'
        . ($openInvoices ? ' ' . count($openInvoices) . ' invoice(s) still awaiting payment or paid short (' . fmt_money((float)array_sum(array_column($openInvoices, 'owed'))) . ' outstanding) were removed with it; their numbers and amounts are kept in the audit trail.' : '')
        . ($purgeCounts['incidents'] ? ' ' . $purgeCounts['incidents'] . ' incident report(s) were kept, unlinked from the client, with their description, action taken and location removed.' : '')
        . ($returnedEquipment ? ' ' . count($returnedEquipment) . ' loaned equipment item(s) still out with this client were marked returned — check them on the Equipment page.' : '')
        . ($closedRepairs ? ' ' . count($closedRepairs) . ' open repair(s) for this client were removed — check the device(s) on the Equipment page.' : ''));
    redirect('clients.php?archived=1');
}

/* ---- Note edit permission: author or admin ---- */
function can_edit_note(array $note, array $user): bool {
    // A note past the edit window (30 days, inc/records_privacy.php) is locked: a later
    // change is an addendum.
    return note_editable($note, (int)$user['id']);
}

/** The version of a note an edit form was opened on (4.29.0): its text and when it was last
 *  saved. An edit sent from an older form is refused instead of silently undoing a newer edit. */
function client_note_version(array $n): string {
    return hash('sha256', json_encode([(string)($n['updated_at'] ?? ''), (string)$n['note_type'], (string)($n['note_format'] ?? ''), (string)$n['subject'], (string)$n['body'],
        (string)($n['birp_behavior'] ?? ''), (string)($n['birp_intervention'] ?? ''), (string)($n['birp_response'] ?? ''), (string)($n['birp_plan'] ?? '')]));
}

/* A collapsed <details> opens when the URL's #fragment points inside it, so links
   and redirects to a heading or field in a closed "Add" form still land there. */
if (!function_exists('details_open_on_hash')) {
    function details_open_on_hash(string $id): string {
        return '<script>(function(){var d=document.getElementById(' . json_encode($id) . ');if(!d)return;'
            . 'function o(j){var t=null;try{t=location.hash.length>1?document.getElementById(decodeURIComponent(location.hash.slice(1))):null;}catch(e){}'
            . 'if(t&&d.contains(t)&&!d.open){d.open=true;if(j)t.scrollIntoView();}}o(false);window.addEventListener("hashchange",function(){o(true);});})();</script>';
    }
}

/* A fresh key for one new-note form (client_notes.idem_key, a UUID as the app sends). */
function new_note_key(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)));
}

/* The note generator's homework rows as the form posts them back (same as
   track.php's), so they stay in the form after a failed save or an AI button. */
if (!function_exists('posted_note_homework')) {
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
}

/* ---- POST: add or update note ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_note'])) {
    $subject = is_string($_POST['subject'] ?? null) ? trim($_POST['subject']) : '';
    $noteId = (int)($_POST['note_id'] ?? 0);
    // A save that fails after the checks: nothing was stored (one transaction),
    // and what was typed goes back into the form with a message that says so.
    $noteSaveFailed = function (Throwable $e, int $editId) use ($id): never {
        error_log('Client note save failed: ' . get_class($e) . ' (code ' . $e->getCode() . ')');
        keep_input();
        if ($hwRows = posted_note_homework($_POST)) $_SESSION['client_note_homework'] = ['client' => $id, 'rows' => $hwRows]; session_update_hold('client_note_updates', $id, $_POST, $id);
        flash('The note could not be saved, and nothing was stored. What you typed is still in the form; please try again.', 'error');
        redirect("client.php?id=$id&tab=notes" . ($editId > 0 ? '&edit_note=' . $editId : '') . '#addnote-h');
    };
    // Structured formats (BIRP / PAIP / SOAP): four positional section slots,
    // labelled by the chosen format. When sections are filled the body is
    // assembled from them, and any text still in the narrative box is kept as a
    // final 'Narrative' section rather than dropped. 'free' = plain narrative.
    // The same assembly as track notes and the app (a field posted as an array
    // counts as blank; a section that is just "0" is kept).
    $na = assemble_note($_POST);
    $type = $na['type'];
    $noteFormat = $na['format'];
    $body = $na['body'];
    $birpCols = $na['cols'];
    $hasSections = $noteFormat !== 'free';
    // Free text only hides the sections in the browser: text still in them would
    // not be saved, so the note is refused instead of quietly losing it.
    $sectionText = implode('', array_map(fn($k) => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '', ['sec1', 'sec2', 'sec3', 'sec4']));
    $noteErrs = [];
    if ($subject === '') $noteErrs['subject'] = 'A subject is required.';
    elseif (mb_strlen($subject) > 255) $noteErrs['subject'] = 'Keep the subject to 255 characters or fewer.';
    if (!$hasSections && $sectionText !== '') {
        $noteErrs['note_content'] = 'Free text is chosen as the note format, but the structured sections still hold text that a free-text note does not keep. Move anything you need from the sections into the narrative box and clear them, or choose a structured format again.';
    } elseif ($body === '') $noteErrs['note_content'] = 'Add a note, or fill in the structured sections.';
    else {
        // Each section and the assembled note are TEXT columns (65,535 bytes).
        $tooLong = [];
        if ($hasSections) foreach ($birpCols as $i => $v) if ($v !== null && strlen($v) > 65535) $tooLong[] = NOTE_FORMATS[$noteFormat][$i];
        if ($tooLong || strlen($body) > 65535) {
            $noteErrs['note_content'] = 'The note is too long to save'
                . ($tooLong ? ' (the ' . implode(', ', $tooLong) . ' section' . (count($tooLong) === 1 ? ' is' : 's are') . ' over the limit)' : '')
                . '. A note can hold 65,535 bytes, and accented letters and symbols count as 2 to 4 bytes each. Shorten it, or split it into two notes.';
        }
    }
    // A ticked homework row's due date is checked as the Assign homework form checks
    // it (track.php does the same), and reported on that row, never dropped (the
    // portal would show none).
    $hwMaxYear = (int)date('Y') + 5;
    foreach (posted_note_homework($_POST) as $k => $hwRow) {
        if (!$hwRow['include'] || trim($hwRow['title']) === '' || trim($hwRow['due']) === '') continue;
        if (!valid_date($hwRow['due'], 2000, $hwMaxYear)) {
            $noteErrs['hw_due_' . $k] = 'Homework item ' . ($k + 1) . ': enter a valid due date with a four-digit year from 2000 to ' . $hwMaxYear . ', or clear it.';
        }
    }
    // 4.46.0 (inc/session_updates.php): the goal progress and follow-up tasks the generator
    // drafted with the note. Ticked rows are checked here, reported on their own fields, and
    // saved with the note below.
    [$upValues, $upErrs] = session_update_checked(session_update_posted($_POST, $id));
    $noteErrs += $upErrs;
    // 4.47.0: a new note drafted from a recording made on the website carries the recording's
    // details (inc/recording_web.php); they are checked as the apps' are and saved with the note.
    $recRaw = $noteId > 0 ? null : recording_web_posted($_POST);
    $recVal = null;
    if ($recRaw !== null) {
        if (!recording_ready()) $noteErrs['note_content'] = 'This website needs its database upgrade (4.40.0) before a note from a session recording can be saved.';
        elseif (is_string($_POST['addendum_to'] ?? null) && $_POST['addendum_to'] !== '') $noteErrs['note_content'] = 'A session recording cannot be attached to an addendum. Save it as a new note instead.';
        else {
            [$recVal, $recErr] = recording_input($recRaw);
            if ($recErr !== null) $noteErrs['note_content'] = 'The recording\'s details did not arrive as they should, so the note was not saved. Open the recording again from Recordings in this browser and choose Write the note. (' . $recErr . ')';
            elseif ($recVal['mode'] === 'call' && !recording_mode_ready()) { $recVal = null; $noteErrs['note_content'] = RECORDING_CALL_UPGRADE_MSG; }
        }
    }
    // The training track the note is about (4.31.0: the editor has a track picker, preselected
    // to the session's track in session mode). Only this client's own tracks; none is a
    // general note. An edit that sends no track keeps the one it has.
    $noteTrackSent = array_key_exists('track_id', $_POST);
    $noteTrack = $noteTrackSent && is_string($_POST['track_id']) && ctype_digit($_POST['track_id']) ? (int)$_POST['track_id'] : 0;
    if ($noteTrack > 0) {
        $ntq = db()->prepare('SELECT id FROM training_tracks WHERE id = ? AND client_id = ?');
        $ntq->execute([$noteTrack, $id]);
        if (!$ntq->fetchColumn()) $noteErrs['track_id'] = 'Choose one of this client\'s training tracks, or none for a general note.';
    } elseif ($noteTrackSent && $_POST['track_id'] !== '' && $_POST['track_id'] !== '0') {
        $noteErrs['track_id'] = 'Choose one of this client\'s training tracks, or none for a general note.';
    }
    $noteTrack = $noteTrack > 0 ? $noteTrack : null;
    // 4.49.0: the session's hours suggested from the recording (inc/session_updates.php), logged
    // after the note is saved: only with a new note that carries its recording. When the track was
    // changed after they were suggested and that track already has hours that day, the save is
    // refused once, so staff are told before the hours are added (the form then shows it too).
    $hoursVal = ($noteId > 0 || $recVal === null) ? null : ($upValues['hours'] ?? null);
    if ($hoursVal !== null && $noteTrack !== null && $noteTrack !== (int)$hoursVal['track_id'] && !isset($noteErrs['track_id'])
        && ($hoursThere = session_update_added_note($noteTrack, date('Y-m-d', min((int)strtotime($recVal['recorded_at']), time())))) !== null) {
        $noteErrs['sh_include'] = 'Session hours: the training track was changed after these hours were suggested. ' . $hoursThere . ' Check the hours, then save again.';
    }
    if ($noteErrs) {
        keep_input();
        // Generated homework rows are arrays, which keep_input() leaves out: hold
        // them for the next page so they stay in the form until the note is saved.
        if ($hwRows = posted_note_homework($_POST)) $_SESSION['client_note_homework'] = ['client' => $id, 'rows' => $hwRows]; session_update_hold('client_note_updates', $id, $_POST, $id);
        keep_field_errors($noteErrs);
        redirect("client.php?id=$id&tab=notes" . ($noteId > 0 ? '&edit_note=' . $noteId : '') . '#addnote-h');
    } elseif ($noteId > 0) {
        $n = db()->prepare('SELECT * FROM client_notes WHERE id = ? AND client_id = ?');
        $n->execute([$noteId, $id]);
        $note = $n->fetch();
        $editKey = web_idem_key($_POST);
        if ($note && web_once_get($editKey) === $noteId) {
            // The same edit sent twice (4.28.0): saved once, its homework added once.
            flash('This change was already saved (the form was sent twice), so it was saved once.', 'info');
            redirect("client.php?id=$id&tab=notes#note-$noteId");
        }
        if ($note && note_locked($note)) {
            // What was typed comes back in the addendum form, never thrown away (4.28.0).
            keep_input();
            unset($_SESSION['old_input']['note_id']);
            if ($hwRows = posted_note_homework($_POST)) $_SESSION['client_note_homework'] = ['client' => $id, 'rows' => $hwRows]; session_update_hold('client_note_updates', $id, $_POST, $id);
            flash(note_locked_message() . ' Your changes are in the addendum form below.', 'error');
            redirect("client.php?id=$id&tab=notes&addendum_to=$noteId#addnote-h");
        } elseif (!$note) {
            // Moved to the trash while it was being edited (4.28.0): the text is kept as a new note.
            keep_input();
            unset($_SESSION['old_input']['note_id'], $_SESSION['old_input']['idem_key']);
            if ($hwRows = posted_note_homework($_POST)) $_SESSION['client_note_homework'] = ['client' => $id, 'rows' => $hwRows]; session_update_hold('client_note_updates', $id, $_POST, $id);
            flash('That note was deleted while you were editing it, so your changes were not saved. Your text is in the new-note form below; save it as a new note if it is still needed.', 'error');
            redirect("client.php?id=$id&tab=notes#addnote-h");
        } elseif (!can_edit_note($note, $user)) {
            flash('Only the note author or an admin can edit a note.', 'error');
        } else {
            // The note and the homework it creates are saved together, or not at all.
            // The text it replaces is kept as an earlier version.
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $kept = note_keep_version($pdo, $noteId, (int)$user['id']);
                if (is_string($kept)) {
                    $pdo->rollBack();
                    keep_input();
                    unset($_SESSION['old_input']['note_id']);
                    if ($hwRows = posted_note_homework($_POST)) $_SESSION['client_note_homework'] = ['client' => $id, 'rows' => $hwRows]; session_update_hold('client_note_updates', $id, $_POST, $id);
                    flash($kept, 'error');
                    redirect("client.php?id=$id&tab=notes&addendum_to=$noteId#addnote-h");
                }
                // Opened on an older version (4.29.0): someone saved the note since. Nothing is
                // replaced; the typed text comes back in the form, which now carries the current
                // version, so saving again is a choice made knowing the note changed.
                $openedOn = is_string($_POST['note_version'] ?? null) ? $_POST['note_version'] : '';
                if ($openedOn !== '' && !hash_equals(client_note_version($kept), $openedOn)) {
                    $pdo->rollBack();
                    $by = db()->prepare('SELECT name FROM users WHERE id = ?');
                    $by->execute([(int)($kept['updated_by'] ?? $kept['author_id'] ?? 0)]);
                    $byName = (string)($by->fetchColumn() ?: 'Someone else');
                    keep_input();
                    unset($_SESSION['old_input']['note_version']);
                    if ($hwRows = posted_note_homework($_POST)) $_SESSION['client_note_homework'] = ['client' => $id, 'rows' => $hwRows]; session_update_hold('client_note_updates', $id, $_POST, $id);
                    flash($byName . ' changed this note' . (!empty($kept['updated_at']) ? ' at ' . date('g:i A', strtotime((string)$kept['updated_at'])) : '')
                        . ' after you opened it, so your changes were not saved. Your text is in the form below; the note as it is now is in the list of notes. Save again to replace their version with yours.', 'error');
                    redirect("client.php?id=$id&tab=notes&edit_note=$noteId#addnote-h");
                }
                // A note type since removed from the list is kept when it is sent back unchanged (4.5.0).
                if (($_POST['note_type'] ?? '') === (string)$note['note_type']) $type = (string)$note['note_type'];
                $pdo->prepare('UPDATE client_notes SET note_type = ?, note_format = ?, subject = ?, body = ?, birp_behavior = ?, birp_intervention = ?, birp_response = ?, birp_plan = ?, updated_at = NOW(), updated_by = ?' . ($noteTrackSent ? ', track_id = ?' : '') . ' WHERE id = ?')
                    ->execute(array_merge([$type, $noteFormat, $subject, $body, $birpCols[0], $birpCols[1], $birpCols[2], $birpCols[3], $user['id']], $noteTrackSent ? [$noteTrack] : [], [$noteId]));
                // The generator can run on a note being edited too: its checked
                // homework is created the same way as for a new note.
                $added = save_note_homework($id, (int)($_POST['hw_track'] ?? 0), $_POST, (int)$user['id']);
                $upDone = session_update_save($id, $upValues, (int)$user['id']);
                $pdo->commit();
            } catch (HeadlessRedirect $went) {
                throw $went;   // the app API's signal that the page went to another page (inc/headless.php): not a failure
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $noteSaveFailed($e, $noteId);
            }
            web_once_set($editKey, $noteId);
            audit($user['id'], 'note.edit', 'client', $id, $subject);
            flash('Note updated.' . ($added ? ' ' . $added . ' homework item' . ($added === 1 ? '' : 's') . ' added to the client portal.' : '') . session_update_words($upDone));
        }
    } else {
        // One form, one note: the form carries a key (client_notes.idem_key), so a
        // second click, or Enter pressed again while the first save is still
        // running, finds the note already saved instead of adding it twice.
        $idem = is_string($_POST['idem_key'] ?? null) && preg_match('/^[0-9a-fA-F-]{36}$/D', $_POST['idem_key']) ? strtoupper($_POST['idem_key']) : null;
        if ($idem !== null) {
            $seen = db()->prepare('SELECT id FROM client_notes WHERE idem_key = ?');
            $seen->execute([$idem]);
            if ($seen->fetchColumn()) {
                flash('This note was already saved, so it was not added a second time.');
                redirect("client.php?id=$id&tab=notes");
            }
        }
        // An addendum is a new note attached to an earlier one (the way a locked note is corrected).
        $addendumTo = note_addendum_parent($_POST['addendum_to'] ?? null, $id);
        if (is_string($addendumTo)) {
            flash($addendumTo, 'error');
            redirect("client.php?id=$id&tab=notes");
        }
        if ($addendumTo !== null) $type = 'Addendum';
        // The completed session this note was opened for (4.31.0, session mode): the note is
        // linked to it, and the session no longer waits for its note. One that is not this
        // client's completed session (changed meanwhile) is not linked; the note still saves.
        $noteSess = $addendumTo === null ? sessnote_session((int)(is_string($_POST['session_id'] ?? null) ? $_POST['session_id'] : 0), $id) : null;
        $linkSess = $noteSess !== null && sessnote_ready();
        // Homework captured by the note generator: create each checked item on the
        // chosen training track so it appears in the client's portal automatically.
        // The note and its homework are saved together, or not at all.
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO client_notes (client_id, track_id, note_type, note_format, subject, body, birp_behavior, birp_intervention, birp_response, birp_plan, author_id, idem_key, addendum_to' . ($linkSess ? ', session_id' : '') . ') VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?' . ($linkSess ? ',?' : '') . ')')
                ->execute(array_merge([$id, $noteTrack, $type, $noteFormat, $subject, $body, $birpCols[0], $birpCols[1], $birpCols[2], $birpCols[3], $user['id'], $idem, $addendumTo], $linkSess ? [(int)$noteSess['id']] : []));
            $newNoteId = (int)$pdo->lastInsertId();
            $added = save_note_homework($id, (int)($_POST['hw_track'] ?? 0), $_POST, (int)$user['id']);
            $upDone = session_update_save($id, $upValues, (int)$user['id']);
            if ($recVal !== null && $addendumTo === null) recording_save($newNoteId, $id, $recVal, (int)$user['id'], RECORDING_WEB_APP);
            if ($linkSess) sessnote_written((int)$noteSess['id'], (int)$user['id']);
            $pdo->commit();
            // The browser that holds the recording is told, on the next page, that its note is saved.
            if ($recVal !== null && $addendumTo === null && $recRaw['local_id'] !== '') $_SESSION['recording_saved'] = $recRaw['local_id'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // The same key saved by a request that finished first: already done.
            if ($idem !== null && $e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                flash('This note was already saved, so it was not added a second time.');
                redirect("client.php?id=$id&tab=notes");
            }
            $noteSaveFailed($e, 0);
        }
        // 4.49.0: the reviewed hours are logged now that the note and its recording are saved; hours
        // that cannot be logged never undo the note, and the message says why (as in the apps).
        $hoursLogged = null; $hoursWhy = null;
        if ($hoursVal !== null && $addendumTo === null) {
            try { [$hoursLogged, $hoursWhy] = session_update_note_hours($newNoteId, $hoursVal, (int)$user['id'], $idem, 'website'); }
            catch (Throwable $e) {
                error_log('note hours failed: ' . get_class($e) . ' code=' . (string)$e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
                $hoursWhy = 'The hours could not be logged. Log them on the track.';
            }
        }
        audit($user['id'], $addendumTo !== null ? 'note.addendum' : 'note.add', 'client', $id, $subject . ($addendumTo !== null ? ' (addendum to note #' . $addendumTo . ')' : '')
            . ($noteSess !== null ? ' (session #' . (int)$noteSess['id'] . ')' : ''));
        $hwMsg = ($added ? ' ' . $added . ' homework item' . ($added === 1 ? '' : 's') . ' added to the client portal.' : '') . session_update_words($upDone, $hoursLogged)
            . ($hoursWhy !== null ? ' ' . $hoursWhy : '');
        if ($noteSess !== null) {
            // Session mode: a group goes on to the next client who attended still without a
            // note; otherwise back to where the note was opened from (the Schedule or the dashboard).
            $sessBack = ($_POST['session_back'] ?? '') === 'dashboard' ? 'dashboard' : 'schedule';
            $savedMsg = 'Case note saved for ' . $client['name'] . "'s session on " . fmt_date((string)$noteSess['start_at']) . '.' . $hwMsg;
            $members = !empty($noteSess['group_uid']) ? sessnote_group_members((string)$noteSess['group_uid'], (int)$user['id'], caseload_scoped()) : [];
            if ($next = sessnote_group_next($members, (int)$noteSess['id'])) {
                [$nm, $npos, $ntotal] = $next;
                $_SESSION['sessnote_msg'] = ['sid' => (int)$nm['id'], 'msg' => $savedMsg . ' Next: ' . $nm['client_name'] . ', ' . $npos . ' of ' . $ntotal . '.'];
                redirect(sessnote_editor_url((int)$nm['client_id'], (int)$nm['id'], $sessBack));
            }
            $left = array_values(array_filter($members, fn($m) => (int)$m['note_pending'] === 1 && (int)$m['id'] !== (int)$noteSess['id']));
            flash($savedMsg . ($members ? ($left ? ' Still to write for this group: ' . implode(', ', array_column($left, 'client_name')) . '.' : ' Every case note for this group session is written.') : ''));
            redirect($sessBack === 'dashboard' ? 'index.php#notes-to-write-h' : 'schedule.php#s-' . (int)$noteSess['id']);
        }
        flash(($addendumTo !== null ? 'Addendum added.' : 'Note added.') . $hwMsg);
    }
    redirect("client.php?id=$id&tab=notes");
}

/* ---- Uploads: shared checks for the assessment attachment and documents ---- */
// Display copy of an uploaded file's name: anything outside a plain set becomes
// one underscore per character (/u keeps a multibyte letter to one).
$safeFileName = fn(string $n): string => preg_replace('/[^A-Za-z0-9._ -]/u', '_', $n) ?? preg_replace('/[^A-Za-z0-9._ -]/', '_', $n);
// Why a chosen file did not arrive, in words the person can act on.
$uploadProblem = fn(int $err): string => in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
    ? 'The file is too large for this server to accept. Choose a smaller file, or ask an administrator to raise the upload limit.'
    : 'The file did not arrive completely. Choose it again and resend the form.';

/* ---- POST: add tech assessment (optional attachment) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_assessment'])) {
    $date = trim((string)($_POST['assessment_date'] ?? ''));
    $tech = in_array($_POST['primary_tech'] ?? '', cms_list_items('tech_types'), true) ? $_POST['primary_tech'] : 'Screen Reader';
    // Everything is checked before the attachment is stored, so a refused form
    // never leaves a client file on disk (limits are the tech_assessments columns).
    // The date (no future dates) and the column limits, shared with the intake and the app (inc/tech_assessments.php, 4.35.0).
    $aErrs = tech_assessment_errors($_POST);
    $att = is_array($_FILES['attachment'] ?? null) ? $_FILES['attachment'] : [];
    $attErr = (int)($att['error'] ?? UPLOAD_ERR_NO_FILE);
    $attOrig = is_string($att['name'] ?? null) ? $att['name'] : '';
    $attPath = null; $attName = null; $attExt = '';
    if ($attErr !== UPLOAD_ERR_NO_FILE) {
        // A file was chosen: a failed upload is reported, never saved as "no attachment".
        if ($attErr !== UPLOAD_ERR_OK) {
            $aErrs['attachment'] = $uploadProblem($attErr);
        } else {
            // The type, size and name checks the app's add_assessment shares (inc/tech_assessments.php, 4.37.0).
            [$attCheck, $attExt, $attName] = tech_assessment_attachment_check($attOrig, (int)($att['size'] ?? 0));
            if ($attCheck !== null) {
                $aErrs['attachment'] = $attCheck;
            } elseif ($aErrs) {
                $aErrs['attachment'] = 'Choose the attachment again — a browser cannot keep a chosen file when the form is sent back.';
            }
        }
    }
    if ($aErrs) {
        keep_input();
        keep_field_errors($aErrs);
        redirect("client.php?id=$id&tab=assessments");
    }
    // The same form sent twice (Enter pressed again while it loads) saves the
    // assessment once; checked before the attachment is stored, so a repeat
    // never leaves a second copy of the file on disk.
    $assessKey = web_idem_key($_POST);
    if (web_once_get($assessKey) !== null) {
        flash('This assessment was already saved (the form was sent twice), so it was saved once.', 'info');
        redirect("client.php?id=$id&tab=assessments");
    }
    if ($attName !== null) {
        // Scanned, checked to be what its name says, and stored, as the app's attachment is
        // (inc/tech_assessments.php, 4.37.0): the uploaded file's bytes are passed.
        $attBytes = is_file((string)$att['tmp_name']) ? (string)file_get_contents((string)$att['tmp_name']) : '';
        [$attStoreErr, $attStored] = $attBytes !== '' ? tech_assessment_attachment_store($attOrig, $attBytes) : ['The attachment could not be saved. Choose it again and resend the form.', null];
        unset($attBytes);
        $attPath = $attStored['path'] ?? null;
        if ($attStoreErr !== null) {
            keep_input();
            keep_field_errors(['attachment' => $attStoreErr]);
            redirect("client.php?id=$id&tab=assessments");
        }
    }
    try {
        db()->prepare('INSERT INTO tech_assessments (client_id, assessment_date, primary_disability, primary_tech, hardware_details, software_version, summary, attachment_path, attachment_name, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([
            $id, $date,
            trim((string)($_POST['primary_disability'] ?? '')) ?: null, $tech,
            trim((string)($_POST['hardware_details'] ?? '')) ?: null,
            trim((string)($_POST['software_version'] ?? '')) ?: null,
            trim((string)($_POST['summary'] ?? '')) ?: null,
            $attPath, $attName, $user['id'],
        ]);
        // Capture the id before audit() inserts its own row and replaces it.
        web_once_set($assessKey, (int)db()->lastInsertId());
    } catch (Throwable $e) {
        // Never leave a client file on disk with no record pointing at it.
        if ($attPath !== null) @unlink(cfg('upload_dir') . '/' . $attPath);
        error_log('Assessment save failed: ' . get_class($e) . ' (code ' . $e->getCode() . ')');
        keep_input();
        flash('The assessment could not be saved, and nothing was stored. What you typed is still in the form; please try again.', 'error');
        redirect("client.php?id=$id&tab=assessments");
    }
    complete_task_by_key('assess-' . $id, (int)$user['id']);
    audit($user['id'], 'assessment.add', 'client', $id);
    flash('Tech assessment saved.');
    redirect("client.php?id=$id&tab=assessments");
}

/* ---- POST: upload client document ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_document'])) {
    $title = trim((string)($_POST['title'] ?? ''));
    $category = in_array($_POST['category'] ?? '', cms_list_items('doc_categories'), true) ? $_POST['category'] : 'Other';
    // Checked before the file is stored (title and orig_name are 190 characters).
    $docFile = is_array($_FILES['document'] ?? null) ? $_FILES['document'] : [];
    $docErr = (int)($docFile['error'] ?? UPLOAD_ERR_NO_FILE);
    $orig = is_string($docFile['name'] ?? null) ? $docFile['name'] : '';
    $origName = $safeFileName($orig);
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $dErrs = [];
    if (mb_strlen($title) > 190) $dErrs['title'] = 'Title is too long (190 characters maximum).';
    if ($docErr === UPLOAD_ERR_NO_FILE || $orig === '') {
        $dErrs['document'] = 'Choose a file to upload.';
    } elseif ($docErr !== UPLOAD_ERR_OK) {
        $dErrs['document'] = $uploadProblem($docErr);
    } elseif (($typeErr = document_type_error($ext)) !== null) {   // shared with the apps' upload_document (4.37.0)
        $dErrs['document'] = $typeErr;
    } elseif ((int)($docFile['size'] ?? 0) > 25 * 1024 * 1024) {
        $dErrs['document'] = 'File is too large (25 MB maximum).';
    } elseif (!upload_content_ok((string)($docFile['tmp_name'] ?? ''), $ext, true)) {
        // The content must be what the name says (4.24.0).
        $dErrs['document'] = 'That file is not really a .' . $ext . ' file, so it was not stored. Save it again in that format and choose it again.';
    } elseif (($virus = upload_virus_check((string)($docFile['tmp_name'] ?? ''))) !== null) {
        $dErrs['document'] = $virus;
    } elseif (mb_strlen($origName) > 190) {
        $dErrs['document'] = 'The file name is too long (190 characters maximum). Rename the file and choose it again.';
    } elseif ($dErrs) {
        $dErrs['document'] = 'Choose the file again — a browser cannot keep a chosen file when the form is sent back.';
    }
    if ($dErrs) {
        keep_input();
        keep_field_errors($dErrs);
        redirect("client.php?id=$id&tab=documents");
    }
    // The same form sent twice stores the document once; checked before the
    // file is moved, so a repeat never leaves a second copy on disk.
    $docKey = web_idem_key($_POST);
    if (web_once_get($docKey) !== null) {
        flash('This document was already uploaded (the form was sent twice), so it was stored once.', 'info');
        redirect("client.php?id=$id&tab=documents");
    }
    // The title defaults to the file name as typed (invalid byte sequences replaced).
    $docTitle = $title !== '' ? $title : mb_scrub($orig, 'UTF-8');
    $dir = cfg('upload_dir');
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    // 4.49.0: a file the app API received and wrote itself (inc/api_pages.php) is moved as it is.
    $movedDoc = !empty($docFile['own_temp']) && defined('CMS_HEADLESS') ? rename((string)$docFile['tmp_name'], $dir . '/' . $stored)
        : (is_uploaded_file((string)$docFile['tmp_name']) ? move_uploaded_file($docFile['tmp_name'], $dir . '/' . $stored)
        : (PHP_SAPI === 'cli' && getenv('CMS_TEST_FILES') !== false && copy((string)$docFile['tmp_name'], $dir . '/' . $stored))); // the test harness's files
    if (!$movedDoc) {
        keep_input();
        keep_field_errors(['document' => 'The file could not be saved. Choose it again and resend the form.']);
        redirect("client.php?id=$id&tab=documents");
    }
    try {
        // Shared with the client's portal or their VR counselor when ticked (4.24.0).
        db()->prepare('INSERT INTO client_documents (client_id, category, title, orig_name, path, uploaded_by, portal_shared, counselor_shared, uploaded_via) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $category, $docTitle, $origName, $stored, $user['id'], !empty($_POST['share_portal']) ? 1 : 0, !empty($_POST['share_counselor']) ? 1 : 0, 'staff']);
        // Capture the id before audit() inserts its own row and replaces it.
        web_once_set($docKey, (int)db()->lastInsertId());
    } catch (Throwable $e) {
        // Never leave a client file on disk with no record pointing at it.
        @unlink($dir . '/' . $stored);
        error_log('Document upload failed: ' . get_class($e) . ' (code ' . $e->getCode() . ')');
        keep_input();
        flash('The document could not be saved, and nothing was stored. Choose the file again and resend the form.', 'error');
        redirect("client.php?id=$id&tab=documents");
    }
    audit($user['id'], 'document.upload', 'client', $id, $docTitle);
    flash('Document uploaded.');
    redirect("client.php?id=$id&tab=documents");
}

/* ---- POST: share a document with the client's portal or their counselor, or stop (4.24.0) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['share_doc'])) {
    [$with, $on] = array_pad(explode(':', (string)$_POST['share_doc'], 2), 2, '');
    $ok = document_set_shared((int)($_POST['doc_id'] ?? 0), $id, $with, $on === '1', (int)$user['id']);
    flash($ok ? ($on === '1' ? 'Shared with the ' . ($with === 'portal' ? 'client on their portal.' : 'VR counselor on their portal.') : 'No longer shared with the ' . ($with === 'portal' ? 'client.' : 'VR counselor.')) : 'That document could not be changed.', $ok ? 'success' : 'error');
    redirect("client.php?id=$id&tab=documents#docs-h");
}

/* ---- POST: delete client document (goes to the 30-day trash; the stored
        file stays on disk until the trash entry is restored or purged) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['del_document'])) {
    // Shared with the apps' delete_document (inc/file_exchange.php, 4.37.0). A document already gone
    // says nothing, as before.
    $dd = document_delete((int)($_POST['doc_id'] ?? 0), $id, $user);
    if ($dd['ok']) flash($dd['message']);
    elseif ($dd['code'] === 403) flash($dd['error'], 'error');
    redirect("client.php?id=$id&tab=documents#docs-h");
}

/* ---- POST: send (or resend) client portal link (inc/client_notices.php portal_link_send) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_portal'])) {
    $sent = portal_link_send($id, (int)$user['id']);
    if ($sent['error'] !== null) {
        if (str_starts_with($sent['error'], 'The portal link was not sent:')) keep_field_errors(['send_portal' => $sent['error']]);
        else flash($sent['error'], 'error');
        redirect("client.php?id=$id");
    }
    flash(portal_link_sent_message($client, (string)$sent['sent_to']));   // shared with the apps (4.37.0)
    redirect("client.php?id=$id");
}

/* ---- POST: turn off the client's portal link (e.g. someone else has it) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['revoke_portal'])) {
    // Shared with the apps' revoke_portal_link (inc/client_notices.php, 4.37.0).
    $pr = portal_link_revoke($id, (int)$user['id']);
    flash($pr['ok'] ? $pr['message'] : $pr['error'], $pr['ok'] ? 'success' : 'error');
    redirect("client.php?id=$id");
}

/* ---- POST: request guardian consent ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_consent'])) {
    $gName = is_string($_POST['guardian_name'] ?? null) ? trim($_POST['guardian_name']) : '';
    $gEmail = strtolower(is_string($_POST['guardian_email'] ?? null) ? trim($_POST['guardian_email']) : '');
    // Each problem is tied to its own field (aria-invalid + inline text) and
    // listed in the form's error summary; what was typed stays in the form.
    $cErrs = [];
    if ($gName === '') $cErrs['guardian_name'] = 'Enter the guardian\'s name.';
    elseif (mb_strlen($gName) > 120) $cErrs['guardian_name'] = 'Keep the guardian name to 120 characters or fewer.';
    if ($gEmail === '') $cErrs['guardian_email'] = 'Enter the guardian\'s email address.';
    elseif (!filter_var($gEmail, FILTER_VALIDATE_EMAIL)) $cErrs['guardian_email'] = 'Enter the guardian\'s email address in the form name@example.com.';
    elseif (strlen($gEmail) > 190) $cErrs['guardian_email'] = 'Keep the guardian email to 190 characters or fewer.';
    if ($cErrs) {
        keep_input();
        keep_field_errors($cErrs);
        redirect("client.php?id=$id#consent-form");
    }
    // The same form sent twice (Enter pressed again while it loads) emails the
    // guardian once; the second answer is the confirmation of the first.
    $consentKey = web_idem_key($_POST);
    if (web_once_get($consentKey) !== null) {
        flash("The consent form was already emailed to {$gName} (the form was sent twice), so it was sent once.", 'info');
        redirect("client.php?id=$id");
    }
    $token = bin2hex(random_bytes(24));
    [$subj, $body] = email_template_for_client('consent_request', $client, ['name' => $gName, 'client' => $client['name'], 'link' => cfg('base_url') . '/consent.php?t=' . $token]);
    // The client row is locked from the insert to the clean-up, so two requests
    // sent at once run one after the other: each would otherwise email a link
    // and then delete the other's as "an earlier unsigned one", leaving the
    // guardian with two emails and no working link. The lock is held while the
    // email is sent, so the second request waits for the first.
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lockClient = $pdo->prepare('SELECT id FROM clients WHERE id = ? FOR UPDATE');
        $lockClient->execute([$id]);
        // A request sent since this page was drawn (from another tab, or by a colleague)
        // is not replaced unseen: its link would stop working and the guardian would get
        // a second email. consent_seen is the newest unsigned request the page showed
        // (0 for none); a page opened before 3.0.32 does not send it and is not checked.
        $seen = $_POST['consent_seen'] ?? null;
        if (is_string($seen) && ctype_digit($seen)) {
            $nq = $pdo->prepare('SELECT id, guardian_name, sent_at FROM consent_forms WHERE client_id = ? AND signed_at IS NULL ORDER BY sent_at DESC, id DESC LIMIT 1');
            $nq->execute([$id]);
            $newest = $nq->fetch();
            if ($newest && (int)$newest['id'] !== (int)$seen) {
                $pdo->rollBack();
                flash('A consent form was already emailed to ' . $newest['guardian_name'] . ' at ' . fmt_datetime($newest['sent_at'])
                    . ' (from another tab, or by a colleague), so this one was not sent, and that link still works. To send a new one anyway, use the form again on this page.', 'info');
                redirect("client.php?id=$id");
            }
        }
        $pdo->prepare('INSERT INTO consent_forms (client_id, guardian_name, guardian_email, token) VALUES (?,?,?,?)')
            ->execute([$id, $gName, $gEmail, $token]);
        $newFormId = (int)$pdo->lastInsertId();
    } catch (HeadlessRedirect $went) {
        throw $went;   // the app API's signal that the page went to another page (inc/headless.php): not a failure
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Consent request failed: ' . get_class($e) . ' (code ' . $e->getCode() . ')');
        keep_input();
        flash('The consent request could not be saved, so nothing was sent — any consent link sent earlier still works. What you typed is still in the form; please try again.', 'error');
        redirect("client.php?id=$id");
    }
    if (!send_app_mail($gEmail, $subj, $body)) {
        // Nothing was delivered: drop the new link and leave any earlier one working.
        $pdo->rollBack();
        keep_input();
        flash('The consent email could not be sent, so nothing was changed — any consent link sent earlier still works. What you typed is still in the form; please try again later.', 'error');
        redirect("client.php?id=$id");
    }
    // Sent: this request replaces earlier unsigned ones, so a link sent to a
    // mistyped address can no longer be signed, and the guardian is recorded.
    // The savepoint keeps the sent link's row if that follow-up fails.
    try {
        $pdo->exec('SAVEPOINT consent_sent');
        $pdo->prepare('DELETE FROM consent_forms WHERE client_id = ? AND signed_at IS NULL AND id <> ?')->execute([$id, $newFormId]);
        $pdo->prepare('UPDATE clients SET guardian_name = ?, guardian_email = ? WHERE id = ?')->execute([$gName, $gEmail, $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        // The email has gone and its link works: never "nothing was saved", which
        // would invite a second request that turns this link off.
        error_log('Consent follow-up failed: ' . get_class($e) . ' (code ' . $e->getCode() . ')');
        try {
            $pdo->exec('ROLLBACK TO SAVEPOINT consent_sent');
            $pdo->commit();
        } catch (Throwable $e2) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Consent link store failed: ' . get_class($e2) . ' (code ' . $e2->getCode() . ')');
            audit($user['id'], 'consent.request_failed', 'client', $id, 'to ' . $gEmail . '; emailed, but the link could not be activated');
            flash("The consent form was emailed to {$gName}, but its link could not be activated, so it will not open. Send it again; any consent link sent earlier still works.", 'error');
            redirect("client.php?id=$id");
        }
        web_once_set($consentKey, $newFormId);
        audit($user['id'], 'consent.request', 'client', $id, 'to ' . $gEmail . '; guardian details not saved to the record');
        flash("The consent form was emailed to {$gName}, and its link works. Do not send it again. Saving the guardian's details to the client record did not finish, so an earlier unsigned consent link may also still work.", 'error');
        redirect("client.php?id=$id");
    }
    web_once_set($consentKey, $newFormId);
    audit($user['id'], 'consent.request', 'client', $id, 'to ' . $gEmail);
    flash("Consent form emailed to {$gName}.");
    redirect("client.php?id=$id");
}

/* ---- POST: record that the guardian withdrew their signed consent ----
   Only the client's latest signed consent, and only the one shown when the
   page was loaded: a stale page never withdraws a consent signed since. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['withdraw_consent'])) {
    // Shared with the apps' withdraw_consent (inc/records_privacy.php, 4.37.0).
    $cw = consent_withdraw($id, (int)($_POST['consent_id'] ?? 0), (int)$user['id']);
    flash($cw['ok'] ? $cw['message'] : $cw['error'], $cw['ok'] ? 'success' : 'error');
    redirect("client.php?id=$id#demo-h");
}

/* ---- POST: releases of information (3.0.36): email one to sign, record a paper one,
   or record that one was withdrawn. Valid for 1 year from signing. ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['send_release']) || isset($_POST['record_release']))) {
    $relMethod = isset($_POST['record_release']) ? 'Paper' : 'Email';
    [$relErrs, $relIn] = release_input($_POST, $relMethod);
    if ($relErrs) {
        keep_input();
        keep_field_errors($relErrs);
        redirect("client.php?id=$id&release_method=" . strtolower($relMethod) . '#release-form');
    }
    $relKey = web_idem_key($_POST);
    if (web_once_get($relKey) !== null) {
        flash('This release was already ' . ($relMethod === 'Paper' ? 'recorded' : 'emailed') . ' (the form was sent twice), so it was saved once.', 'info');
        redirect("client.php?id=$id#releases-h");
    }
    if ($relMethod === 'Paper') {
        $relId = release_record_paper($id, $relIn, (int)$user['id']);
        web_once_set($relKey, $relId);
        flash(release_paper_message($relIn));   // shared with the apps' paper release (4.37.0)
    } else {
        $sent = release_send($id, $relIn, (int)$user['id']);
        if ($sent['error'] !== null) {
            keep_input();
            flash($sent['error'], 'error');
            redirect("client.php?id=$id&release_method=email#release-form");
        }
        web_once_set($relKey, $sent['id']);
        if (!empty($sent['unknown'])) flash($sent['notice'], 'info');
        else flash('The release form was emailed to ' . $relIn['signer_name'] . ' to sign.');
    }
    redirect("client.php?id=$id#releases-h");
}
/* ---- POST: privacy notice given, and record holds (3.0.37) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_notice'])) {
    // Shared with the apps' record_privacy_notice (inc/records_privacy.php, 4.37.0).
    $pn = privacy_notice_record($id, is_string($_POST['notice_how'] ?? null) ? $_POST['notice_how'] : '', (int)$user['id']);
    flash($pn['ok'] ? $pn['message'] : $pn['error'], $pn['ok'] ? 'success' : 'error');
    redirect("client.php?id=$id#records-h");
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['place_hold']) || isset($_POST['lift_hold']))) {
    if (!can('admin')) { flash('Only an administrator can place or lift a hold.', 'error'); redirect("client.php?id=$id#records-h"); }
    $holdErr = client_set_hold($id, isset($_POST['place_hold']) ? (is_string($_POST['hold_reason'] ?? null) ? $_POST['hold_reason'] : '') : null, (int)$user['id']);
    if ($holdErr !== null) {
        if (isset($_POST['place_hold'])) { keep_input(); keep_field_errors(['hold_reason' => $holdErr]); }
        else flash($holdErr, 'error');
    } else {
        flash(isset($_POST['place_hold']) ? 'Hold placed. The record will not be archived, purged or emptied from the trash until the hold is lifted.' : 'Hold lifted.');
    }
    redirect("client.php?id=$id#records-h");
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['withdraw_release'])) {
    if (release_withdraw((int)($_POST['release_id'] ?? 0), $id, (int)$user['id'])) {
        flash('Release recorded as withdrawn. Nothing more is shared under it.');
    } else {
        flash('That release was already withdrawn, or is not on this client.', 'error');
    }
    redirect("client.php?id=$id#releases-h");
}
/* ---- POST: after closure (3.0.47): send the outcome survey, enter phone answers, record a follow-up check ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_survey'])) {
    // Shared with the app's send_survey (inc/outcome_followups.php, 4.35.0).
    $sent = outcome_survey_send_now($id, (int)$user['id']);
    flash($sent['message'], match ($sent['status']) { 'sent' => 'success', 'unknown' => 'info', default => 'error' });
    redirect("client.php?id=$id#after-h");
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['phone_survey'])) {
    // The same answers sent twice (Enter pressed again while it loads) are saved once (4.27.0).
    $surveyKey = web_idem_key($_POST);
    if (web_once_get($surveyKey) !== null) {
        flash('These survey answers were already saved (the form was sent twice), so they were saved once.', 'info');
        redirect("client.php?id=$id#after-h");
    }
    $err = survey_record_phone($id, (int)($_POST['satisfaction'] ?? 0), (int)($_POST['goals_met'] ?? 0), is_string($_POST['comments'] ?? null) ? $_POST['comments'] : '', (int)$user['id']);
    if ($err !== null) {
        keep_input();
        keep_field_errors([$err => ($err === 'satisfaction' ? 'Satisfaction' : 'Goals met') . ': enter a rating from 1 to 10.']);
        redirect("client.php?id=$id&phone_survey=1#phone-survey");
    }
    web_once_set($surveyKey, 1);
    flash('Survey answers recorded.');
    redirect("client.php?id=$id#after-h");
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['closure_followup'])) {
    $yn = fn(string $k) => closure_followup_yes_no($_POST[$k] ?? '');
    $err = closure_followup_record((int)($_POST['followup_id'] ?? 0), $id, $yn('still_employed'), $yn('still_using_tech'), $yn('independent'), $yn('needs_service'),
        is_string($_POST['fu_notes'] ?? null) ? $_POST['fu_notes'] : '', (int)$user['id']);
    if ($err !== null) flash($err, 'error');
    else flash(closure_followup_message($yn('needs_service')));
    redirect("client.php?id=$id#after-h");
}

/* ---- Data for tabs ---- */
// Notes filter: 'all' (default) or 'general' (hide notes tied to a track).
$noteFilter = ($_GET['nf'] ?? '') === 'general' ? 'general' : 'all';
$notes = db()->prepare('SELECT n.*, u.name AS author, e.name AS editor, tt.title AS track_title FROM client_notes n
    LEFT JOIN users u ON u.id = n.author_id LEFT JOIN users e ON e.id = n.updated_by
    LEFT JOIN training_tracks tt ON tt.id = n.track_id
    WHERE n.client_id = ?' . ($noteFilter === 'general' ? ' AND n.track_id IS NULL' : '') . ' ORDER BY n.created_at DESC');
$notes->execute([$id]); $notes = $notes->fetchAll();
// Count of track-attached notes, so the toggle can show how many are hidden.
$tnc = db()->prepare('SELECT COUNT(*) FROM client_notes WHERE client_id = ? AND track_id IS NOT NULL');
$tnc->execute([$id]); $trackNoteCount = (int)$tnc->fetchColumn();

$editNote = null;
if (!empty($_GET['edit_note'])) {
    foreach ($notes as $n) {
        if ((int)$n['id'] === (int)$_GET['edit_note'] && can_edit_note($n, $user)) { $editNote = $n; break; }
    }
}
// The note form refills from what was just typed: from this POST when an AI
// button re-renders the page (no redirect, so old_in() is empty), or from the
// kept input after a save error. A note being edited stays in edit mode, so an
// AI failure loses nothing and Save never turns an edit into a second note.
$noteSrc = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['ai_do'] ?? '', ['generate', 'format', 'note'], true)) {
    $noteSrc = $_POST;
    $postedNoteId = (int)($_POST['note_id'] ?? 0);
    if ($postedNoteId > 0) {
        foreach ($notes as $n) {
            if ((int)$n['id'] === $postedNoteId && can_edit_note($n, $user)) { $editNote = $n; break; }
        }
    }
} elseif (isset($GLOBALS['OLD_INPUT']['subject']) || isset($GLOBALS['OLD_INPUT']['body'])) {
    $noteSrc = $GLOBALS['OLD_INPUT'];
    // Kept input (an error redirect, or a save resumed after signing in again)
    // can carry the id of the note being edited: stay in edit mode for it.
    $keptNoteId = (int)(is_string($noteSrc['note_id'] ?? null) ? $noteSrc['note_id'] : 0);
    if ($editNote === null && $keptNoteId > 0) {
        foreach ($notes as $n) {
            if ((int)$n['id'] === $keptNoteId && can_edit_note($n, $user)) { $editNote = $n; break; }
        }
    }
}
$noteIn = fn(string $k): string => is_string($noteSrc[$k] ?? null) ? $noteSrc[$k] : '';
// Earlier versions of edited notes, and the addenda attached to each note (3.0.36).
$noteVersions = note_versions(array_column($notes, 'id'));
// Notes drafted from a session recording made in the app (4.40.0): one line under the heading.
$noteRecordings = recordings_for_notes(array_column($notes, 'id'));
$noteAddenda = note_addenda($id);
$noteSubjects = [];
foreach ($notes as $n) $noteSubjects[(int)$n['id']] = (string)$n['subject'];
// An addendum being written: ?addendum_to=N, or the kept form after an error.
$addendumParent = null;
if ($editNote === null) {
    $apId = (int)(is_string($_GET['addendum_to'] ?? null) ? $_GET['addendum_to'] : $noteIn('addendum_to'));
    if ($apId > 0) {
        $ap = db()->prepare('SELECT id, subject, created_at FROM client_notes WHERE id = ? AND client_id = ?');
        $ap->execute([$apId, $id]);
        $addendumParent = $ap->fetch() ?: null;
    }
}

// Session mode (4.31.0): the note for a completed session, opened right after confirming it
// (schedule.php), from "Write it now" on the Schedule, or from Notes to write on the
// dashboard: ?session=N, or the form's own session_id after a refused save or an AI button.
$sessNote = null; $sessBack = 'schedule'; $sessMsg = null; $sessPos = null; $sessNext = null; $sessBody = null;
if ($editNote === null && $addendumParent === null) {
    $sessIn = is_scalar($_GET['session'] ?? null) && ctype_digit((string)$_GET['session']) ? (int)$_GET['session'] : (int)$noteIn('session_id');
    $sessNote = sessnote_session($sessIn, $id);
    if ($sessNote !== null) {
        $sessBack = (($_GET['back'] ?? '') === 'dashboard' || $noteIn('session_back') === 'dashboard') ? 'dashboard' : 'schedule';
        // What was just completed or saved, said once, on the note it led to.
        if (is_array($_SESSION['sessnote_msg'] ?? null) && (int)($_SESSION['sessnote_msg']['sid'] ?? 0) === (int)$sessNote['id']) $sessMsg = (string)$_SESSION['sessnote_msg']['msg'];
        // A note typed in a Schedule page loaded before 4.31.0, carried here so it is not lost.
        if (is_array($_SESSION['sessnote_body'] ?? null) && (int)($_SESSION['sessnote_body']['sid'] ?? 0) === (int)$sessNote['id']) $sessBody = (string)$_SESSION['sessnote_body']['body'];
        if (!empty($sessNote['group_uid'])) {
            $sessMembers = sessnote_group_members((string)$sessNote['group_uid'], (int)$user['id'], caseload_scoped());
            $sessPos = sessnote_group_position($sessMembers, (int)$sessNote['id']);
            $sessNext = sessnote_group_next($sessMembers, (int)$sessNote['id']);
        }
    }
}
unset($_SESSION['sessnote_msg'], $_SESSION['sessnote_body']);

$assessments = db()->prepare('SELECT a.*, u.name AS author FROM tech_assessments a LEFT JOIN users u ON u.id = a.created_by WHERE a.client_id = ? ORDER BY a.assessment_date DESC');
$assessments->execute([$id]); $assessments = $assessments->fetchAll();

// Structured scored assessments (repeatable instruments) + available instruments.
$scored = db()->prepare('SELECT sa.*, i.name AS instrument, i.scale_min, i.scale_max, i.higher_is_better, u.name AS assessor,
        (SELECT COUNT(*) FROM client_scored_assessment_items si WHERE si.scored_id = sa.id) AS item_count
    FROM client_scored_assessments sa
    JOIN assessment_instruments i ON i.id = sa.instrument_id LEFT JOIN users u ON u.id = sa.assessor_id
    WHERE sa.client_id = ? ORDER BY sa.assessed_on DESC, sa.id DESC');
$scored->execute([$id]); $scored = $scored->fetchAll();
// The lowest total an assessment could score (items x the scale's lowest rating;
// the 0-4 fallback score_assessment.php uses). The percentage runs from it, so a
// 1-5 or -3..+3 scale shows its range instead of a misleading "X of Y".
$scoreLow = function (array $sc): int {
    $min = (int)$sc['scale_min'];
    if ((int)$sc['scale_max'] <= $min) $min = 0;
    return (int)$sc['item_count'] * $min;
};
$instruments = db()->query('SELECT id, name FROM assessment_instruments WHERE active = 1 ORDER BY name')->fetchAll();

$tracks = db()->prepare('SELECT * FROM training_tracks WHERE client_id = ? ORDER BY status = "Active" DESC, created_at DESC');
$tracks->execute([$id]); $tracks = $tracks->fetchAll();

$history = db()->prepare('SELECT h.*, u.name AS changed_by_name FROM client_status_history h LEFT JOIN users u ON u.id = h.changed_by WHERE h.client_id = ? ORDER BY h.changed_at DESC');
$history->execute([$id]); $history = $history->fetchAll();

$tabUrl = fn(string $t) => 'client.php?id=' . $id . '&tab=' . $t;

/* ---- AI drafts (shown for review, never auto-saved; each use is audited) ---- */
$aiNoteDraft = $aiCaseDraft = $aiGoalsDraft = null; $aiGoalsFor = 0;
$aiSections = null; $aiSectionFormat = 'BIRP'; // 4 section strings when AI formats a note
$aiQuestions = null; $aiHomework = null; // generator: clarifying questions + extracted homework
// Homework rows held over from a note save that failed validation (see add_note),
// or already in the form when an AI button re-renders it: they stay until saved.
if (($_SESSION['client_note_homework']['client'] ?? null) === $id) $aiHomework = $_SESSION['client_note_homework']['rows'];
unset($_SESSION['client_note_homework']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ai_do'])) $aiHomework = posted_note_homework($_POST) ?: $aiHomework;
// 4.46.0: the goal progress and follow-up task rows, kept the same way (inc/session_updates.php).
$aiUpdates = session_update_held('client_note_updates', $id);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ai_do'])) $aiUpdates = session_update_reposted($_POST, $id) ?? $aiUpdates;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ai_do']) && !ai_enabled()) {
    flash('The AI assistant is turned off, so nothing was drafted.' . ($noteIn('from_recording') === '1' ? ' The recording and its text are still in this browser.' : ($noteSrc !== null ? ' What you typed is still in the form.' : '')), 'error');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ai_enabled() && isset($_POST['ai_do'])) {
    $what = (string)$_POST['ai_do'];
    if ($what === 'generate') {
        // Paste messy session notes -> clean structured note + questions + homework.
        $fmt = (isset(NOTE_FORMATS[$_POST['note_format'] ?? '']) && $_POST['note_format'] !== 'free') ? $_POST['note_format'] : 'BIRP';
        $raw = trim((string)($_POST['body'] ?? ''));
        foreach (['sec1', 'sec2', 'sec3', 'sec4'] as $sf) { $v = trim((string)($_POST[$sf] ?? '')); if ($v !== '') $raw .= "\n" . $v; }
        // 4.47.0: the text is a recording's, made on the website (the recorder posts here). Its details
        // are checked first; a call's text is labelled by speaker and the AI is told so, as in the apps.
        // Only the recorder's own post (from_recording) is a recording's text. A note already drafted from a
        // recording carries its details too, but what is in its form was typed here: Generate pressed again
        // works as on any note, and the form keeps what was typed and the link to the recording.
        $genRec = $noteIn('from_recording') === '1' ? recording_web_posted($_POST) : null;
        $genRecErr = null;
        if ($genRec !== null) {
            [$genRecVal, $genRecErr] = recording_input($genRec);
            if ($genRecErr !== null) $genRecErr = 'The recording\'s details did not arrive as they should, so no note was drafted. Open the recording again from Recordings in this browser and choose Write the note.';
            elseif (mb_strlen($raw) > RECORDING_TEXT_LIMIT) $genRecErr = RECORDING_TOO_LONG_MSG;
        }
        if ($raw === '') { flash($genRec !== null ? 'The recording has no text, so no note was drafted.' : 'Paste your messy session notes in the box first, then Generate.', 'error'); }
        elseif ($genRecErr !== null) { flash($genRecErr, 'error'); }
        else {
            // 4.46.0: the same reply drafts progress on the client's open goals (the note's track first) and follow-up tasks.
            $genTrack = is_string($_POST['track_id'] ?? null) && ctype_digit($_POST['track_id']) ? (int)$_POST['track_id'] : 0;
            // 4.49.0: a recording made on the website is offered the session's hours, as one made in an
            // app is (bug 16 of the 2026-12-31 audit): with a track, for a new note that is not for a
            // session on the schedule. The same reply drafts the description for the invoice.
            $genHours = $genRec !== null && $genTrack > 0 && !(is_string($_POST['session_id'] ?? null) && (int)$_POST['session_id'] > 0)
                && !isset($_POST['note_id']) && !(is_string($_POST['addendum_to'] ?? null) && $_POST['addendum_to'] !== '');
            $g = ai_generate_case_note($raw, $fmt, $client, (int)$user['id'], $genRec !== null && $genRec['mode'] === 'call' ? recording_call_prompt_rule() : '',
                ['goals' => session_update_goals($id, $genTrack ?: null), 'hours' => $genHours]);
            if ($g['ok']) {
                $aiSectionFormat = $fmt; $aiSections = $g['sections']; $aiQuestions = $g['questions'];
                $aiHomework = array_map(fn($hw) => $hw + ['include' => true], $g['homework']);
                // Hours already in the form (Generate pressed again on a note drafted from a recording) stay as they were typed.
                $genHoursRow = $aiUpdates['hours'] ?? null; $genHoursWords = '';
                $aiUpdates = session_update_rows($g);
                if ($genHours) {
                    $genSug = session_update_hours_suggest($id, $genTrack, false, (int)$genRecVal['duration_seconds'], date('Y-m-d', min((int)strtotime($genRecVal['recorded_at']), time())),
                        ($g['hours_description'] ?? '') !== '' ? $g['hours_description'] : 'Training session');
                    if ($genSug['hours'] !== null) {
                        $genHoursRow = session_update_hours_row($genSug['hours'], $genTrack);
                        // The apps' words, and what is already logged that day, said once here.
                        $genHoursWords = ' ' . fmt_hours((float)$genSug['hours']['hours']) . ' suggested for this track, under the note. Review before saving.' . ($genSug['note'] !== null ? ' ' . $genSug['note'] : '');
                    } elseif ($genSug['note'] !== null) $genHoursWords = ' ' . $genSug['note'];
                }
                if ($genHoursRow !== null) $aiUpdates = ($aiUpdates ?? ['goals' => [], 'tasks' => []]) + ['hours' => $genHoursRow];
                // A section the AI left empty keeps whatever was typed in it.
                for ($i = 0; $i < 4; $i++) if (($aiSections[$i] ?? '') === '') $aiSections[$i] = trim($noteIn('sec' . ($i + 1)));
                flash('Generated a ' . $fmt . ' note from your notes — review the sections'
                    . ($aiQuestions ? ', answer the check questions' : '')
                    . ($aiHomework ? ', confirm the homework' : '') . session_update_review_words($aiUpdates) . ', then Save note.'
                    . ($genRec !== null
                        // The recording's text is not a narrative for the note: it leaves the form and stays with the recording.
                        ? ' The text of the recording is not saved in the note; it stays with the recording in this browser.'
                          . (($_POST['rec_shortened'] ?? '') === '1' ? ' ' . RECORDING_SHORTENED_MSG : '')
                        : (recording_web_posted($_POST) !== null && trim($noteIn('body')) === '' ? '' : ' Your pasted notes are still in the narrative box and are saved after the sections under "Narrative" — clear that box if the sections already cover them.'))
                    . (!empty($g['updates_note']) ? ' ' . $g['updates_note'] : '') . $genHoursWords);
                $genRecDrafted = $genRec !== null;
            } else flash($g['error'] . ($genRec !== null ? ' The recording and its text are still in this browser: open Recordings in this browser to try again.' : ''), 'error');
            audit($user['id'], 'ai.draft', 'client', $id, 'case-note generate (' . $fmt . ')' . ($genRec !== null ? ' from a ' . ($genRec['mode'] === 'call' ? 'recording of a call' : 'session recording') . ' made on the website, ' . number_format(mb_strlen($raw)) . ' characters' : ''));
        }
        // A recording's text never stays in the form; when no note was drafted from it, its details leave too,
        // so a note typed by hand afterwards is not saved as one drafted from a recording.
        $genRecPosted = $genRec !== null;
        $tab = 'notes';
    } elseif ($what === 'note') {
        $raw = trim((string)($_POST['body'] ?? ''));
        if ($raw === '') { flash('Type the raw note first, then Draft with AI.', 'error'); }
        else {
            // The output budget follows the note's length (as the app's clean-up does),
            // and a draft cut off at the limit never replaces what was typed.
            $res = ai_run_neutral('draft', ai_system_base() . ' Rewrite the following raw session note into a clear, professional client-note entry. Keep every fact; fix grammar and structure; do not add facts or opinions.',
                "Raw note:\n\n" . $raw, ai_output_tokens($raw, 1.3), $client, (int)$user['id']);
            if ($res['ok'] && !empty($res['truncated'])) {
                flash('The AI clean-up stopped before the end of your note, so nothing was changed: your text is still in the box. Shorten the note or split it into parts, then try again.', 'error');
            } elseif ($res['ok']) { $aiNoteDraft = $res['text']; flash('Draft note created — review and edit it below, then save.' . (!empty($res['gender_warning']) ? ' ' . $res['gender_warning'] : '')); }
            else flash($res['error'], 'error');
            audit($user['id'], 'ai.draft', 'client', $id, 'session note cleanup');
        }
        $tab = 'notes';
    } elseif ($what === 'format') {
        // Format rough notes into the chosen structured format (BIRP/PAIP/SOAP), as the apps' ai_draft
        // format does (inc/client_ai.php, 4.37.0).
        $fmtRes = note_format_ai(is_string($_POST['note_format'] ?? null) ? $_POST['note_format'] : '', (string)($_POST['body'] ?? ''),
            [$noteIn('sec1'), $noteIn('sec2'), $noteIn('sec3'), $noteIn('sec4')], $client, (int)$user['id']);
        $aiSectionFormat = $fmtRes['format'];
        if ($fmtRes['ok']) { $aiSections = $fmtRes['sections']; flash($fmtRes['message']); }
        else flash($fmtRes['error'], 'error');
        if ($fmtRes['ok'] || $fmtRes['asked']) audit($user['id'], 'ai.draft', 'client', $id, $fmtRes['format'] . ' formatting');
        $tab = 'notes';
    } elseif ($what === 'case') {
        // The context and prompt the apps' case summary shares (inc/client_ai.php, 4.37.0): tracks with
        // their goals, 5 assessments and the 10 newest notes that may go to the AI.
        $res = case_summary_ai($client, case_summary_context($id, $user), (int)$user['id']);
        if ($res['ok']) { $aiCaseDraft = $res['text']; flash('Case summary drafted — review it, then save it as a note if useful.' . (!empty($res['gender_warning']) ? ' ' . $res['gender_warning'] : '')); }
        else flash($res['error'], 'error');
        audit($user['id'], 'ai.draft', 'client', $id, 'case summary');
        $tab = 'overview';
    } elseif ($what === 'goals') {
        $aid = (int)($_POST['assessment_id'] ?? 0);
        $as = null; foreach ($assessments as $row) if ((int)$row['id'] === $aid) { $as = $row; break; }
        if (!$as) { flash('Assessment not found.', 'error'); }
        else {
            // The prompt the apps' goal suggestions share (inc/client_ai.php, 4.37.0).
            $res = assessment_goals_ai($as, $client, (int)$user['id']);
            if ($res['ok']) { $aiGoalsDraft = $res['text']; $aiGoalsFor = $aid; flash('Goal suggestions drafted — copy any you want into a training track.' . (!empty($res['gender_warning']) ? ' ' . $res['gender_warning'] : '')); }
            else flash($res['error'], 'error');
            audit($user['id'], 'ai.draft', 'client', $id, 'goal suggestions');
        }
        $tab = 'assessments';
    }
}

// The title names the open tab as well as the client, so each view is distinct.
$tabLabels = ['overview' => 'Overview', 'notes' => 'Client Notes', 'assessments' => 'Tech Assessments', 'tracks' => 'Training Tracks', 'documents' => 'Documents', 'history' => 'Status History'];
page_header($tabLabels[$tab] . ' — ' . $client['name'], $user, 'clients', $tab === 'overview' ? [] : [['client.php?id=' . (int)$client['id'], $client['name']]]);
?>
<h1><?= h($client['name']) ?> <?= status_badge($client['status']) ?></h1>
<?php if ($client['status'] === 'On Hold' && (!empty($client['on_hold_reason']) || !empty($client['on_hold_until']))): // 3.0.44 ?>
<p>On Hold<?= !empty($client['on_hold_reason']) ? ': ' . h($client['on_hold_reason']) : '' ?><?= !empty($client['on_hold_until']) ? '. Expected back ' . fmt_date($client['on_hold_until']) : '' ?>.</p>
<?php endif; ?>
<p class="page-actions"><a href="workflows.php?view=briefing&amp;client_id=<?= (int)$client['id'] ?>">AI case briefing</a><a href="workflows.php?view=homework&amp;client_id=<?= (int)$client['id'] ?>">Homework support</a></p>
<?php if ($client['archived_at'] !== null): ?>
<div class="alert alert-error" role="status">
  <p><strong>Archived record</strong> — closed past the retention period (archived <?= fmt_date($client['archived_at']) ?>). It is hidden from day-to-day lists.</p>
  <?php if (can('admin')): ?>
  <p>To dispose of it: <a href="client_export.php?id=<?= $id ?>">export the full file (ZIP)</a> for off-system storage, then purge.</p>
  <?php // Open receivables go with the record: said here and in the confirmation, never silently.
  $oiq = db()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(i.total_amount - COALESCE(i.paid_amount, 0) - i.written_off), 0) AS owed FROM invoices i JOIN training_tracks t ON t.id = i.track_id
      WHERE t.client_id = ? AND " . INVOICE_OPEN_SQL);
  $oiq->execute([$id]);
  $openInv = $oiq->fetch();
  $openInvText = (int)$openInv['n'] > 0 ? (int)$openInv['n'] . ' invoice(s) on this record are still awaiting payment or were paid short (' . fmt_money((float)$openInv['owed']) . ' outstanding). Purging removes them; record any payment on the Invoices page first.' : ''; ?>
  <?php if ($openInvText !== ''): ?><p><strong>Unpaid invoices:</strong> <?= h($openInvText) ?></p><?php endif; ?>
  <form method="post" action="client.php?id=<?= $id ?>" class="inline-form"><?= csrf_field() ?>
    <button type="submit" name="purge_client" value="1" class="btn btn-danger"
      onclick="return confirm(<?= h(json_encode('Permanently purge every record and file for ' . $client['name'] . ', including its referrals and items in the trash? Incident reports are kept, but unlinked from the client and with their description, action taken and location removed. Any loaned equipment still out is marked returned. The audit trail keeps who did what and when, with the details removed.' . ($openInvText !== '' ? ' ' . $openInvText : '') . ' Export the ZIP first. This cannot be undone.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>) && confirm('Really purge? This is the final confirmation.');">Purge this record permanently</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>
<div class="page-actions">
  <a class="btn btn-secondary" href="at_services.php?client_id=<?= $id ?>">Assistive technology services and learning</a>
  <a class="btn btn-secondary" href="client_edit.php?id=<?= $id ?>">Edit profile / status</a>
  <a class="btn btn-secondary" href="track_edit.php?client_id=<?= $id ?>">Add training track</a>
  <form method="post" action="client.php?id=<?= $id ?>" class="inline-form"><?= csrf_field() ?>
    <?= form_error_summary(['send_portal' => ''], ['send_portal' => 'send-portal-btn']) ?>
    <button type="submit" name="send_portal" value="1" class="btn btn-secondary" id="send-portal-btn"<?= has_field_error('send_portal') ? ' aria-describedby="err-send_portal"' : '' ?>
      onclick="return confirm(<?= h(json_encode(portal_link_confirm_text($client), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>);">
      Send portal link</button>
    <?= field_error('send_portal') ?>
  </form>
  <?php $portalState = portal_link_state($id);   // shared with the apps' client reply (4.37.0)
  if ($portalState['state'] !== 'none'): ?>
  <form method="post" action="client.php?id=<?= $id ?>" class="inline-form"><?= csrf_field() ?>
    <span class="hint"><?= h($portalState['text']) ?></span>
    <button type="submit" name="revoke_portal" value="1" class="btn btn-secondary"
      onclick="return confirm(<?= h(json_encode('Turn off ' . $client['name'] . "'s portal link? Every link already sent stops working.", JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>);">
      Turn off portal link</button>
  </form>
  <?php endif; ?>
  <a class="btn btn-secondary" href="messages.php?client=<?= $id ?>&amp;channel=client">Messages with client</a>
  <a class="btn btn-secondary" href="messages.php?client=<?= $id ?>&amp;channel=counselor">Messages with counselor</a>
  <a class="btn btn-secondary" href="client_timeline.php?id=<?= $id ?>">Timeline</a>
  <a class="btn btn-secondary" href="letters.php?client=<?= $id ?>">Write a letter</a>
  <a class="btn btn-secondary" href="client_export.php?id=<?= $id ?>">Export full file (ZIP)</a>
</div>

<nav aria-label="Client record sections">
  <ul class="tab-nav">
    <?php foreach ($tabLabels as $key => $label): ?>
    <li><a href="<?= $tabUrl($key) ?>#tab-panel" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= $label ?></a></li>
    <?php endforeach; ?>
  </ul>
</nav>
<?php // The open section's heading (4.30.0): a tab link opens the page here, focused on it,
// instead of at the top of the page behind the menu and the record's actions. ?>
<h2 id="tab-panel" tabindex="-1" class="visually-hidden"><?= h($tabLabels[$tab]) ?></h2>

<?php if ($tab === 'overview'): ?>
<?php
$hasA11y = !empty($client['a11y_screen_reader']) || !empty($client['a11y_format']) || !empty($client['a11y_primary_tech']) || !empty($client['a11y_contact']) || !empty($client['a11y_notes']);
if ($hasA11y): ?>
<section class="card" aria-labelledby="a11y-h" style="border-left:5px solid var(--brand)">
  <h2 id="a11y-h">Access needs</h2>
  <dl class="props">
    <?php if (!empty($client['a11y_screen_reader'])): ?><dt>Screen reader</dt><dd>Uses a screen reader</dd><?php endif; ?>
    <?php if (!empty($client['a11y_format'])): ?><dt>Preferred format</dt><dd><?= h($client['a11y_format']) ?></dd><?php endif; ?>
    <?php if (!empty($client['a11y_primary_tech'])): ?><dt>Primary assistive technology</dt><dd><?= h($client['a11y_primary_tech']) ?></dd><?php endif; ?>
    <?php if (!empty($client['a11y_contact'])): ?><dt>Preferred contact</dt><dd><?= h($client['a11y_contact']) ?></dd><?php endif; ?>
    <?php if (!empty($client['a11y_notes'])): ?><dt>Access notes</dt><dd style="white-space:pre-wrap"><?= h($client['a11y_notes']) ?></dd><?php endif; ?>
  </dl>
  <?php if (!empty($client['a11y_notes'])): ?>
  <p class="hint">The access notes are shown to the client on their portal, where they can also change them. Keep internal remarks in case notes.</p>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if (ai_enabled()): ?>
<div class="page-actions">
  <?php if (ai_feature_enabled('draft')): ?>
  <form method="post" action="<?= $tabUrl('overview') ?>" class="inline-form">
    <?= csrf_field() ?>
    <button type="submit" name="ai_do" value="case" class="btn btn-secondary btn-sm">Draft case summary with AI<span class="visually-hidden">: summarizes tracks, goals, progress, assessments, and recent notes</span></button>
  </form>
  <?php endif; ?>
  <?php if (ai_feature_enabled('progress')): ?><a class="btn btn-secondary btn-sm" href="progress_review.php?client=<?= $id ?>">AI progress review</a><?php endif; ?>
  <?php // The remediation tool aimed at this client's preferred format (4.37.0; the apps offer it too). ?>
  <?php if (ai_feature_enabled('remediate')): ?><a class="btn btn-secondary btn-sm" href="remediate.php?client=<?= $id ?>">Make a document accessible for this client</a><?php endif; ?>
</div>
<?php endif; ?>
<?php if ($aiCaseDraft !== null): ?>
<section class="card" aria-labelledby="aicase-h">
  <h2 id="aicase-h">AI case summary (draft)</h2>
  <p class="muted">Review and edit before saving. This was generated by AI from the client's record.</p>
  <form method="post" action="<?= $tabUrl('notes') ?>" class="stacked">
    <?= csrf_field() ?>
    <input type="hidden" name="note_type" value="Case Note">
    <input type="hidden" name="idem_key" value="<?= h(new_note_key()) ?>">
    <input type="hidden" name="subject" value="Case summary (<?= h(date('M j, Y')) ?>)">
    <label for="aicase-body" class="visually-hidden">Case summary draft</label>
    <textarea id="aicase-body" name="body" rows="12"><?= h($aiCaseDraft) ?></textarea>
    <button type="submit" name="add_note" value="1" class="btn btn-primary">Save as client note</button>
  </form>
</section>
<?php endif; ?>
<div class="grid grid-2">
  <section class="card" aria-labelledby="demo-h">
    <h2 id="demo-h">Demographics</h2>
    <dl class="props">
      <dt>Client type</dt><dd><?= h($client['client_type'] ?? 'VR') ?><?= ($client['client_type'] ?? '') === 'Pre-ETS' && !empty($client['school']) ? ' · ' . h($client['school']) : '' ?></dd>
      <dt>Date of birth</dt><dd><?= fmt_date($client['dob']) ?></dd>
      <?php $att = client_attendance($id); if ($att['done'] + $att['noshow'] + $att['cancelled'] > 0): ?><dt>Attendance</dt><dd><?= $att['done'] ?> completed, <?= $att['noshow'] ?> no-show<?= $att['noshow'] === 1 ? '' : 's' ?>, <?= $att['cancelled'] ?> cancelled</dd><?php endif; ?>
      <?php if (!empty($client['vision_status']) || isset($client['vision_onset_age'])): ?><dt>Vision</dt><dd><?= h((string)($client['vision_status'] ?? 'Not recorded')) ?><?= isset($client['vision_onset_age']) ? ', since age ' . (int)$client['vision_onset_age'] : '' ?></dd><?php endif; ?>
      <?php // Only one valid address becomes a link: a stored list or '?bcc=' text must not add recipients. ?>
      <dt>Email</dt><dd><?= $client['email'] ? (filter_var($client['email'], FILTER_VALIDATE_EMAIL) ? '<a href="mailto:' . h($client['email']) . '">' . h($client['email']) . '</a>' : h($client['email']) . ' (not a valid address)') : '—' ?>
        <?php if (trim((string)($client['email'] ?? '')) !== '' && (int)$client['email_verified'] !== 1): ?>
        <?php // An address from the public referral form: nothing is sent to it until staff confirm it. ?>
        <p class="hint"><strong>Unverified — confirm before anything is sent.</strong> This address came from the public referral form and has not been confirmed with the client, so no session reminder, outcome survey or portal link goes to it yet. <a href="client_edit.php?id=<?= $id ?>">Confirm it on the edit page</a>.</p>
        <?php endif; ?></dd>
      <dt>Phone</dt><dd><?= tel_link($client['phone'] ?? null) ?></dd>
      <?php if (sms_enabled()): ?><dt>Text messages</dt><dd><?= h(sms_client_words($client)) ?></dd><?php endif; ?>
      <dt>Address</dt><dd><?= directions_link($client['address'] ?? null) ?></dd>
      <?php if ($clientOffice = office_get((int)($client['office_id'] ?? 0))): // 4.22.0 ?>
      <dt>Office</dt><dd><?= h((string)$clientOffice['name']) ?><?= $clientOffice['phone'] ? ', ' . tel_link((string)$clientOffice['phone']) : '' ?></dd>
      <?php endif; ?>
      <?php foreach (custom_fields_display((int)$client['id']) as [$cfLabel, $cfVal]): // 4.24.0 ?>
      <dt><?= h($cfLabel) ?></dt><dd><?= nl2br(h($cfVal)) ?></dd>
      <?php endforeach; ?>
      <?php if (!empty($client['state']) || client_zone($client)): // 4.1.0 ?>
      <dt>State and time zone</dt><dd><?= h(implode('; ', array_filter([US_STATES[$client['state'] ?? ''] ?? '', ($cz = client_zone($client)) ? zone_difference_text($cz) : '']))) ?></dd>
      <?php endif; ?>
      <?php if (!empty($client['guardian_name']) || !empty($client['guardian_phone']) || !empty($client['guardian_email'])): // 3.0.37 ?>
      <dt>Guardian</dt><dd><?= h($client['guardian_name'] ?: '—') ?>
        <?php $gTel = preg_replace('/[^0-9+]/', '', (string)($client['guardian_phone'] ?? '')); ?>
        <?php if (!empty($client['guardian_phone'])): ?><br><?= $gTel !== '' ? '<a href="tel:' . h($gTel) . '">' . h($client['guardian_phone']) . '</a>' : h($client['guardian_phone']) ?><?php endif; ?>
        <?php if (!empty($client['guardian_email']) && filter_var($client['guardian_email'], FILTER_VALIDATE_EMAIL)): ?><br><a href="mailto:<?= h($client['guardian_email']) ?>"><?= h($client['guardian_email']) ?></a><?php endif; ?></dd>
      <?php endif; ?>
      <dt>Client since</dt><dd><?= fmt_date($client['created_at']) ?></dd>
      <?php
      $consents = db()->prepare('SELECT * FROM consent_forms WHERE client_id = ? ORDER BY sent_at DESC, id DESC');
      $consents->execute([$id]);
      $consents = $consents->fetchAll();
      // A signed consent is current for consent_validity_days (the setting the
      // Compliance page uses). A new request can be sent when none is current,
      // or from 30 days before it expires (when Compliance lists it to renew).
      $consentDays = (int)(setting('consent_validity_days') ?: 365);
      $latestSigned = null; $pendingConsent = null;
      foreach ($consents as $f) {
          if ($f['signed_at'] && ($latestSigned === null || $f['signed_at'] > $latestSigned['signed_at'])) $latestSigned = $f;
          if (!$f['signed_at'] && $pendingConsent === null) $pendingConsent = $f; // newest unsigned request
      }
      $consentExpires = $latestSigned ? date('Y-m-d', strtotime($latestSigned['signed_at'] . ' +' . $consentDays . ' days')) : null;
      $consentExpired = $consentExpires !== null && $consentExpires < date('Y-m-d');
      // A consent the guardian has withdrawn is not current, however recently it was signed.
      $consentWithdrawn = $latestSigned !== null && !empty($latestSigned['withdrawn_at']);
      // A pending request can always be sent again (Compliance links here to resend one).
      $canRequestConsent = $consentWithdrawn || $consentExpires === null || $consentExpires <= date('Y-m-d', strtotime('+30 days')) || $pendingConsent !== null;
      ?>
      <dt>Guardian consent</dt>
      <dd><?php if ($latestSigned): ?>
            <?php if ($consentWithdrawn): ?>
            <span class="badge badge-hold">Withdrawn</span> <?= fmt_date($latestSigned['withdrawn_at']) ?> (signed by <?= h($latestSigned['signed_name']) ?> on <?= fmt_datetime($latestSigned['signed_at']) ?>)
            <?php elseif ($consentExpired): ?>
            <span class="badge badge-hold">Expired</span> on <?= fmt_date($consentExpires) ?> (signed by <?= h($latestSigned['signed_name']) ?> on <?= fmt_datetime($latestSigned['signed_at']) ?>)
            <?php else: ?>
            <span class="badge badge-closed">Signed</span> by <?= h($latestSigned['signed_name']) ?> on <?= fmt_datetime($latestSigned['signed_at']) ?> — valid until <?= fmt_date($consentExpires) ?>
            <?php endif; ?>
          <?php endif; ?>
          <?php if ($pendingConsent): ?>
            <?= $latestSigned ? '<br>' : '' ?><span class="badge badge-pending">Requested</span> <?= fmt_datetime($pendingConsent['sent_at']) ?> — awaiting signature
          <?php endif; ?>
          <?php if (!$latestSigned && !$pendingConsent): ?>—<?php endif; ?></dd>
    </dl>
    <?php if ($latestSigned && !$consentWithdrawn): ?>
    <form method="post" action="client.php?id=<?= $id ?>" class="inline-form"><?= csrf_field() ?>
      <input type="hidden" name="consent_id" value="<?= (int)$latestSigned['id'] ?>">
      <button type="submit" name="withdraw_consent" value="1" class="btn btn-secondary btn-sm"
        onclick="return confirm(<?= h(json_encode('Record that ' . $latestSigned['signed_name'] . ' has withdrawn the guardian consent signed on ' . fmt_date($latestSigned['signed_at']) . '? The consent stops counting as current, and a new one can then be requested.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>);">Record consent withdrawn</button>
    </form>
    <?php endif; ?>
    <?php if ($canRequestConsent): ?>
    <?php // Compliance links to client.php?id=N#consent-request (or ?consent=1): the request opens ready to fill in. ?>
    <details class="mt-1" id="consent-request"<?= isset($GLOBALS['OLD_INPUT']['guardian_email']) || ($_GET['consent'] ?? '') === '1' ? ' open' : '' ?>>
      <summary><?= $pendingConsent ? 'Resend the guardian consent request by email' : ($latestSigned ? 'Request a new guardian consent by email' : 'Request guardian consent by email') ?></summary>
      <form method="post" action="client.php?id=<?= $id ?>" class="stacked" id="consent-form" novalidate>
        <?= csrf_field() ?><?= web_idem_field() ?>
        <input type="hidden" name="consent_seen" value="<?= (int)($pendingConsent['id'] ?? 0) ?>">
        <?= form_error_summary(['guardian_name' => 'Guardian name', 'guardian_email' => 'Guardian email'], ['guardian_name' => 'g_name', 'guardian_email' => 'g_email']) ?>
        <p class="hint">Fields marked * are required.</p>
        <div class="field"><label for="g_name">Guardian name <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></label>
          <input type="text" id="g_name" name="guardian_name" required maxlength="120" value="<?= h(old_in('guardian_name', $client['guardian_name'] ?? '')) ?>" <?= field_aria('guardian_name') ?>>
          <?= field_error('guardian_name') ?></div>
        <div class="field"><label for="g_email">Guardian email <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></label>
          <input type="email" id="g_email" name="guardian_email" required maxlength="190" value="<?= h(old_in('guardian_email', $client['guardian_email'] ?? '')) ?>" <?= field_aria('guardian_email') ?>>
          <?= field_error('guardian_email') ?></div>
        <button type="submit" name="request_consent" value="1" class="btn btn-secondary"
          onclick="var e=this.form.elements.guardian_email.value.trim();return confirm('Email the consent form to '+(e||'this guardian')+'? Any earlier unsigned consent link stops working.');">Email consent form</button>
      </form>
    </details>
    <script>
    (function(){
      var d = document.getElementById('consent-request');
      function sync(){ if (location.hash === '#consent-request' || location.hash === '#consent-form' || location.hash === '#demo-h') d.open = true; }
      window.addEventListener('hashchange', sync); sync();
    })();
    </script>
    <?php endif; ?>
  </section>
  <section class="card" aria-labelledby="vr-h">
    <h2 id="vr-h">VR counselor</h2>
    <dl class="props">
      <dt>Name</dt><dd><?= h($client['counselor_name'] ?? '—') ?></dd>
      <dt>Agency</dt><dd><?= h($client['counselor_agency'] ?? '—') ?></dd>
      <?php // As for the client's email: only one valid address becomes a link. ?>
      <dt>Email</dt><dd><?= $client['counselor_email'] ? (filter_var($client['counselor_email'], FILTER_VALIDATE_EMAIL) ? '<a href="mailto:' . h($client['counselor_email']) . '">' . h($client['counselor_email']) . '</a>' : h($client['counselor_email']) . ' (not a valid address)') : '—' ?>
        <?php if (trim((string)($client['counselor_email'] ?? '')) !== '' && (int)($client['counselor_verified'] ?? 0) !== 1): ?>
        <p class="hint"><strong>Unverified — confirm before reports are sent.</strong> This address has not been confirmed (one from the public referral form is not checked), so no monthly progress report, counselor portal link or email filing uses it yet. <a href="client_edit.php?id=<?= $id ?>">Confirm the counselor email on the edit page</a>.</p>
        <?php endif; ?></dd>
      <dt>Phone</dt><dd><?= tel_link($client['counselor_phone'] ?? null) ?></dd>
      <?php // The plan (3.0.45). ?>
      <dt>VR case number</dt><dd><?= h($client['vr_case_number'] ?? '') ?: '—' ?></dd>
      <dt>IPE employment goal</dt><dd><?= h($client['ipe_goal'] ?? '') ?: '—' ?><?= !empty($client['ipe_date']) ? ' (IPE ' . fmt_date($client['ipe_date']) . (!empty($client['ipe_amended_on']) ? ', amended ' . fmt_date($client['ipe_amended_on']) : '') . ')' : '' ?></dd>
    </dl>
  </section>
</div>
<?php
$releases = client_releases($id);
// Ticked boxes come back after a refused save (keep_input() keeps lists).
$relInfoKept = isset($GLOBALS['OLD_INPUT']['signer_name']) ? old_in_list('info') : null;
$relMethodOpen = in_array($_GET['release_method'] ?? '', ['email', 'paper'], true) ? $_GET['release_method'] : '';
$relDefaultSigner = !empty($client['guardian_name']) && !empty($client['dob']) && $client['dob'] > date('Y-m-d', strtotime('-18 years'));
?>
<section class="card" aria-labelledby="releases-h">
  <h2 id="releases-h">Releases of information</h2>
  <p><a href="signatures.php?client=<?= (int)$client['id'] ?>">Documents to sign: consent to services, equipment loan agreements and others (<?= count(client_signatures((int)$client['id'])) ?>)</a></p>
  <?php if (!$releases): ?><p class="muted">No release of information on file. A release lets you share this client's information with one named recipient for 1 year.</p>
  <?php else: ?>
  <ul>
  <?php foreach ($releases as $rel): $rs = release_status($rel); ?>
    <li><strong><?= h($rel['recipient_name']) ?></strong> (<?= h($rel['recipient_type']) ?>):
      <span class="badge <?= $rs === 'Current' ? 'badge-closed' : ($rs === 'Awaiting signature' ? 'badge-pending' : 'badge-hold') ?>"><?= h($rs) ?></span>
      <?php if ($rs === 'Current'): ?>signed by <?= h($rel['signed_name']) ?> on <?= fmt_date($rel['signed_at']) ?><?= $rel['method'] === 'Paper' ? ' (paper)' : '' ?>, valid until <?= fmt_date($rel['expires_on']) ?>.
      <?php elseif ($rs === 'Expired'): ?>expired on <?= fmt_date($rel['expires_on']) ?>.
      <?php elseif ($rs === 'Withdrawn'): ?>on <?= fmt_date($rel['withdrawn_at']) ?>.
      <?php else: ?>emailed to <?= h($rel['signer_name']) ?> on <?= fmt_date($rel['sent_at']) ?>.<?php endif; ?>
      Covers: <?= h($rel['info_scope']) ?>. Purpose: <?= h($rel['purpose']) ?>.
      <?php if (in_array($rs, ['Current', 'Awaiting signature'], true)): ?>
      <form method="post" action="client.php?id=<?= $id ?>" class="inline-form"><?= csrf_field() ?>
        <input type="hidden" name="release_id" value="<?= (int)$rel['id'] ?>">
        <button type="submit" name="withdraw_release" value="1" class="btn btn-secondary btn-sm"
          onclick="return confirm(<?= h(json_encode('Record that the release for ' . $rel['recipient_name'] . ' is withdrawn? Nothing more is shared under it.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>);">Record withdrawn<span class="visually-hidden">: release for <?= h($rel['recipient_name']) ?></span></button>
      </form>
      <?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <details id="release-form"<?= $relMethodOpen !== '' ? ' open' : '' ?>>
    <summary>Request or record a release</summary>
    <form method="post" action="client.php?id=<?= $id ?>" class="stacked" novalidate>
      <?= csrf_field() ?><?= web_idem_field() ?>
      <?= form_error_summary(['signer_name' => 'Signer name', 'signer_email' => 'Signer email', 'recipient_type' => 'Recipient type',
          'recipient_name' => 'Recipient', 'recipient_email' => 'Recipient email', 'info' => 'Information covered', 'purpose' => 'Purpose', 'signed_on' => 'Date signed'],
          ['signer_name' => 'rel_signer', 'signer_email' => 'rel_semail', 'recipient_type' => 'rel_rtype', 'recipient_name' => 'rel_rname',
          'recipient_email' => 'rel_remail', 'info' => 'rel_info0', 'purpose' => 'rel_purpose', 'signed_on' => 'rel_signed']) ?>
      <p class="hint">Fields marked * are required. Email it to sign, or record one signed on paper.</p>
      <?php $relRole = old_in('signer_role', $relDefaultSigner ? 'Guardian' : 'Client'); ?>
      <div class="field"><label for="rel_role">Who signs</label>
        <select id="rel_role" name="signer_role"><?= select_options(['Client', 'Guardian'], $relRole) ?></select></div>
      <div class="field"><label for="rel_signer">Signer name <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></label>
        <input type="text" id="rel_signer" name="signer_name" maxlength="120" required value="<?= h(old_in('signer_name', $relRole === 'Guardian' ? (string)($client['guardian_name'] ?? '') : (string)$client['name'])) ?>" <?= field_aria('signer_name') ?>><?= field_error('signer_name') ?></div>
      <div class="field"><label for="rel_semail">Signer email (required to email it)</label>
        <input type="email" id="rel_semail" name="signer_email" maxlength="190" value="<?= h(old_in('signer_email', $relRole === 'Guardian' ? (string)($client['guardian_email'] ?? '') : (string)($client['email'] ?? ''))) ?>" <?= field_aria('signer_email') ?>><?= field_error('signer_email') ?></div>
      <div class="field"><label for="rel_rtype">Recipient type <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></label>
        <select id="rel_rtype" name="recipient_type" aria-required="true" <?= field_aria('recipient_type') ?>><?= select_options(cms_list_items('release_recipient_types'), old_in('recipient_type', 'VR counselor and agency')) ?></select><?= field_error('recipient_type') ?></div>
      <div class="field"><label for="rel_rname">Recipient name and organisation <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></label>
        <input type="text" id="rel_rname" name="recipient_name" maxlength="190" required value="<?= h(old_in('recipient_name', trim(($client['counselor_name'] ?? '') . (!empty($client['counselor_agency']) ? ', ' . $client['counselor_agency'] : ''), ', '))) ?>" <?= field_aria('recipient_name') ?>><?= field_error('recipient_name') ?></div>
      <div class="field"><label for="rel_remail">Recipient email</label>
        <input type="email" id="rel_remail" name="recipient_email" maxlength="190" value="<?= h(old_in('recipient_email', (string)($client['counselor_email'] ?? ''))) ?>" <?= field_aria('recipient_email') ?>><?= field_error('recipient_email') ?></div>
      <fieldset <?= has_field_error('info') ? 'aria-describedby="err-info"' : '' ?>><legend>Information covered <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></legend>
        <?php foreach (cms_list_items('release_info_items') as $ii => $item): $checked = $relInfoKept !== null ? in_array($item, $relInfoKept, true) : $ii < 2; ?>
        <label><input type="checkbox" id="rel_info<?= $ii ?>" name="info[]" value="<?= h($item) ?>"<?= $checked ? ' checked' : '' ?><?= has_field_error('info') ? ' aria-invalid="true"' : '' ?>> <?= h($item) ?></label>
        <?php endforeach; ?>
        <?= field_error('info') ?>
      </fieldset>
      <div class="field"><label for="rel_other">Other information</label>
        <input type="text" id="rel_other" name="info_other" maxlength="200" value="<?= h(old_in('info_other')) ?>"></div>
      <div class="field"><label for="rel_purpose">Purpose <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></label>
        <input type="text" id="rel_purpose" name="purpose" maxlength="255" required value="<?= h(old_in('purpose', 'To plan and report on assistive technology services')) ?>" <?= field_aria('purpose') ?>><?= field_error('purpose') ?></div>
      <div class="field"><label for="rel_signed">Date signed (paper releases only)</label>
        <input type="date" id="rel_signed" name="signed_on" value="<?= h(old_in('signed_on')) ?>" <?= field_aria('signed_on') ?>><?= field_error('signed_on') ?></div>
      <button type="submit" name="send_release" value="1" class="btn btn-primary">Email release to sign</button>
      <button type="submit" name="record_release" value="1" class="btn btn-secondary">Record paper release</button>
    </form>
  </details>
  <?= details_open_on_hash('release-form') ?>
</section>
<?php $hold = client_hold($id); ?>
<section class="card" aria-labelledby="records-h">
  <h2 id="records-h">Record keeping</h2>
  <dl class="props">
    <dt>Privacy notice</dt>
    <dd><?php if (!empty($client['privacy_notice_at'])): ?>Given <?= fmt_date($client['privacy_notice_at']) ?> (<?= h(mb_strtolower((string)$client['privacy_notice_how'])) ?>).<?php else: ?>Not recorded. The notice is at <a href="privacy.php">the privacy notice page</a>.<?php endif; ?></dd>
    <dt>Hold</dt>
    <dd><?= $hold ? '<strong>On hold</strong> since ' . fmt_date($hold['hold_at']) . ($hold['hold_by_name'] ? ', placed by ' . h($hold['hold_by_name']) : '') . ': ' . h($hold['hold_reason']) . '. It will not be archived, purged or emptied from the trash.' : 'None.' ?></dd>
  </dl>
  <form method="post" action="client.php?id=<?= $id ?>" class="inline-form"><?= csrf_field() ?>
    <label for="notice_how">Privacy notice given</label>
    <select id="notice_how" name="notice_how"><?= select_options(PRIVACY_NOTICE_METHODS, null) ?></select>
    <button type="submit" name="record_notice" value="1" class="btn btn-secondary btn-sm">Record notice given</button>
  </form>
  <?php if (can('admin')): ?>
  <?php if ($hold): ?>
  <form method="post" action="client.php?id=<?= $id ?>" class="inline-form"><?= csrf_field() ?>
    <button type="submit" name="lift_hold" value="1" class="btn btn-secondary btn-sm">Lift hold</button>
  </form>
  <?php else: ?>
  <form method="post" action="client.php?id=<?= $id ?>" class="inline-form" novalidate><?= csrf_field() ?>
    <?= form_error_summary(['hold_reason' => 'Hold reason']) ?>
    <label for="hold_reason">Hold reason <?= required_mark() ?></label>
    <input type="text" id="hold_reason" name="hold_reason" maxlength="255" required value="<?= h(old_in('hold_reason')) ?>" <?= field_aria('hold_reason') ?>><?= field_error('hold_reason') ?>
    <button type="submit" name="place_hold" value="1" class="btn btn-secondary btn-sm">Place hold</button>
  </form>
  <?php endif; ?>
  <?php endif; ?>
</section>
<?php
// After closure (3.0.47): the outcome survey and the 30, 60 and 90-day follow-up checks.
// The lines are drawn from the state the app's client reply carries too (4.35.0).
$afterClosure = after_closure_state($id, (string)$client['status']);
if ($afterClosure !== null):
    $surveysHere = $afterClosure['surveys']; $closeFus = $afterClosure['followups']; ?>
<section class="card" aria-labelledby="after-h">
  <h2 id="after-h">After closure</h2>
  <h3>Outcome survey</h3>
  <?php if (!$surveysHere): ?><p>No survey sent yet.</p><?php else: ?>
  <ul>
    <?php foreach ($surveysHere as $sv): ?>
    <li><?= h($sv['text']) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <form method="post" action="client.php?id=<?= $id ?>" class="inline-form"><?= csrf_field() ?>
    <button type="submit" name="send_survey" value="1" class="btn btn-secondary btn-sm" onclick="<?= js_confirm('Email the outcome survey to ' . $client['name'] . '?') ?>">Email the survey</button>
  </form>
  <details id="phone-survey"<?= isset($_GET['phone_survey']) || has_field_error('satisfaction') || has_field_error('goals_met') ? ' open' : '' ?>><summary>Enter survey answers taken by phone</summary>
    <form method="post" action="client.php?id=<?= $id ?>"><?= csrf_field() ?><?= web_idem_field() ?>
      <?= form_error_summary(['satisfaction' => 'Satisfaction', 'goals_met' => 'Goals met'], ['satisfaction' => 'ps_sat', 'goals_met' => 'ps_goals']) ?>
      <div class="field"><label for="ps_sat">Satisfaction, 1 to 10 <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></label>
        <input type="number" id="ps_sat" name="satisfaction" min="1" max="10" required value="<?= h(old_in('satisfaction')) ?>" <?= field_aria('satisfaction') ?>><?= field_error('satisfaction') ?></div>
      <div class="field"><label for="ps_goals">Goals met, 1 to 10 <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></label>
        <input type="number" id="ps_goals" name="goals_met" min="1" max="10" required value="<?= h(old_in('goals_met')) ?>" <?= field_aria('goals_met') ?>><?= field_error('goals_met') ?></div>
      <div class="field"><label for="ps_com">Comments</label>
        <textarea id="ps_com" name="comments" rows="3" maxlength="2000"><?= h(old_in('comments')) ?></textarea></div>
      <button type="submit" name="phone_survey" value="1" class="btn btn-primary btn-sm">Save survey answers</button>
    </form>
  </details>
  <h3>Follow-up checks</h3>
  <?php if (!$closeFus): ?><p>None scheduled. Checks are scheduled at 30, 60 and 90 days when the closure is recorded.</p><?php endif; ?>
  <?php foreach ($closeFus as $fu): $fuLabel = $fu['label']; ?>
    <?php if ($fu['status'] !== 'Pending' || !$fu['due_now']): ?>
    <p><strong><?= h($fuLabel) ?></strong><?= h(substr($fu['text'], strlen($fuLabel))) ?></p>
    <?php else: ?>
    <form method="post" action="client.php?id=<?= $id ?>" class="fu-item"><?= csrf_field() ?>
      <input type="hidden" name="followup_id" value="<?= (int)$fu['id'] ?>">
      <fieldset><legend><?= $fuLabel ?>, due <?= fmt_date($fu['due_on']) ?></legend>
      <?php foreach (['still_employed' => 'Still employed?', 'still_using_tech' => 'Still using the technology?', 'independent' => 'Living or working independently?', 'needs_service' => 'Needs more service?'] as $k => $q): ?>
        <fieldset class="fu-use"><legend><?= $q ?><span class="visually-hidden"> (<?= $fuLabel ?>)</span></legend>
          <label><input type="radio" name="<?= $k ?>" value="yes"> Yes</label>
          <label><input type="radio" name="<?= $k ?>" value="no"> No</label>
          <label><input type="radio" name="<?= $k ?>" value="" checked> Not asked</label>
        </fieldset>
      <?php endforeach; ?>
      <div class="field"><label for="fu_notes_<?= (int)$fu['id'] ?>">Notes</label>
        <input type="text" id="fu_notes_<?= (int)$fu['id'] ?>" name="fu_notes" maxlength="1000"></div>
      </fieldset>
      <button type="submit" name="closure_followup" value="1" class="btn btn-primary btn-sm">Save the <?= $fuLabel ?></button>
    </form>
    <?php endif; ?>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<section class="card" aria-labelledby="tr-sum-h">
  <h2 id="tr-sum-h">Training tracks summary</h2>
  <?php if (!$tracks): ?><p class="muted">No training tracks yet. <a href="track_edit.php?client_id=<?= $id ?>">Add a training track</a>.</p>
  <?php else: foreach ($tracks as $t): $r = track_rollup((int)$t['id']); ?>
    <h3><a href="track.php?id=<?= (int)$t['id'] ?>"><?= h($t['title']) ?></a> <?= status_badge($t['status']) ?></h3>
    <?php if ($r['authorized_hours'] <= 0): // nothing authorized: said in words, no 0% bar ?>
    <p><?= fmt_hours($r['hours_worked']) ?> used. No authorization entered. <a href="track_edit.php?id=<?= (int)$t['id'] ?>">Edit track<span class="visually-hidden">: <?= h($t['title']) ?></span></a></p>
    <?php else: ?>
    <div class="progress-wrap">
      <?php // Read once (4.30.0): the figures are the text; the bar has a short name of its own. ?>
      <p class="progress-caption">
        <?= fmt_hours($r['hours_worked']) ?> of <?= fmt_hours($r['authorized_hours']) ?> authorized used
        (<?= fmt_money($r['total_billed']) ?> logged work value<?= $r['mileage_amount'] > 0 ? ' incl. ' . fmt_money($r['mileage_amount']) . ' mileage' : '' ?>, <?= fmt_money($r['invoiced_amount']) ?> on invoices (incl. drafts), <?= fmt_money($r['submitted_amount'] ?? 0) ?> submitted to funder, <?= $r['authorized_funds'] > 0 ? fmt_money($r['funds_remaining']) . ' of authorized funds remaining' . ($r['expenses_amount'] > 0 ? ' after ' . fmt_money($r['expenses_amount']) . ' expenses' : '') : 'no authorized funds entered' ?>)
      </p>
      <progress id="prog-<?= (int)$t['id'] ?>" class="hours" max="100" aria-label="Hours used<?= h(', ' . $t['title']) ?>" value="<?= $r['pct_used'] ?>"><?= $r['pct_used'] ?>%</progress>
    </div>
    <?php endif; ?>
  <?php endforeach; endif; ?>
</section>

<?php elseif ($tab === 'notes'):
// The notes are what people read first; the note form stays collapsed unless a
// note is being edited, was refused or restored, or an AI button just filled it.
$noteFormOpen = $editNote || $addendumParent || $noteSrc !== null || $aiSections !== null || $aiNoteDraft !== null || $aiHomework !== null || $aiUpdates !== null
    || isset($_GET['new_note']) || $sessNote !== null
    || array_filter(array_keys(form_errors()), fn($k) => in_array($k, ['subject', 'note_content'], true) || str_starts_with((string)$k, 'hw_due_') || str_starts_with((string)$k, 'gu_') || str_starts_with((string)$k, 'tk_'));
// The newest 20 notes, unless all were asked for or one is being edited.
$notesTotal = count($notes);
$showAllNotes = isset($_GET['all_notes']) || $editNote !== null || $notesTotal <= 20;
$notesShown = $showAllNotes ? $notes : array_slice($notes, 0, 20);
?>
<h2 id="notes-h">Notes (<?= $notesTotal ?>)</h2>
<section class="card" aria-labelledby="addnote-h">
  <?php // Session mode names the client and the session (4.31.0), and a group says which client of how many.
  $sessWhen = $sessNote !== null ? fmt_date((string)$sessNote['start_at']) : '';
  $noteFormTitle = $editNote ? 'Edit note' : ($addendumParent ? 'Add an addendum'
      : ($sessNote !== null ? h('Case note for ' . $client['name'] . ', session on ' . $sessWhen . ($sessPos ? ' (' . $sessPos[0] . ' of ' . $sessPos[1] . ' in the group)' : '')) : 'Add a note')); ?>
  <h3 class="visually-hidden"><?= $noteFormTitle ?></h3>
  <details id="addnote"<?= $noteFormOpen ? ' open' : '' ?>>
  <summary accesskey="n" id="addnote-h"><?= $noteFormTitle ?></summary>
  <?php if ($editNote): ?>
    <p class="muted">Editing “<?= h($editNote['subject']) ?>” — the note will be marked as edited, and the current text is kept as an earlier version. <a href="<?= $tabUrl('notes') ?>">Cancel and write a new note instead</a>.</p>
  <?php elseif ($addendumParent): ?>
    <p class="muted">An addendum to “<?= h($addendumParent['subject']) ?>” (<?= fmt_date($addendumParent['created_at']) ?>). The original note stays as it is. <a href="<?= $tabUrl('notes') ?>">Cancel and write a new note instead</a>.</p>
  <?php elseif ($sessNote !== null): ?>
    <?php if ($sessMsg !== null): ?><p class="alert alert-success" id="sessnote-result"><?= h($sessMsg) ?></p><?php endif; ?>
    <p class="muted">The note is linked to the session <?= h(date('g:i A', strtotime((string)$sessNote['start_at']))) ?> on <?= h($sessWhen) ?><?= $sessNote['track_title'] ? ' on the training track "' . h($sessNote['track_title']) . '"' : '' ?>. Its hours are already recorded.</p>
  <?php else: ?>
    <p class="muted">General progress notes live here at the client level — training-session logs belong on the specific training track.</p>
  <?php endif; ?>
  <form method="post" action="<?= $tabUrl('notes') ?>" class="stacked" novalidate>
    <?= csrf_field() ?>
    <?php // A refused homework due date links to that row's date field.
    $noteSumLabels = ['subject' => 'Subject', 'track_id' => 'Training track', 'note_content' => 'Note'];
    $noteSumAnchors = ['note_content' => 'body'];
    foreach (array_keys($aiHomework ?? []) as $k) { $noteSumLabels['hw_due_' . $k] = 'Homework due date'; $noteSumAnchors['hw_due_' . $k] = 'hwd' . (int)$k; }
    // 4.46.0: and a refused goal or task row to its own field.
    [$upSumLabels, $upSumAnchors] = session_update_summary_keys($aiUpdates ?? [], '', '');
    $noteSumLabels += $upSumLabels; $noteSumAnchors += $upSumAnchors;
    echo form_error_summary($noteSumLabels, $noteSumAnchors); ?>
    <p class="hint">Fields marked * are required.</p>
    <?php if ($editNote): ?><input type="hidden" name="note_id" value="<?= (int)$editNote['id'] ?>">
    <input type="hidden" name="note_version" value="<?= h(preg_match('/^[0-9a-f]{64}$/D', $noteIn('note_version')) ? $noteIn('note_version') : client_note_version($editNote)) ?>">
    <?php elseif ($addendumParent): ?><input type="hidden" name="addendum_to" value="<?= (int)$addendumParent['id'] ?>">
    <?php elseif ($sessNote !== null): ?><input type="hidden" name="session_id" value="<?= (int)$sessNote['id'] ?>"><input type="hidden" name="session_back" value="<?= h($sessBack) ?>"><?php endif; // The same key while this note is being written (a refused save, an AI button), a new one after it is saved; an edit carries one too (4.28.0), so sending it twice adds its homework once. ?>
    <input type="hidden" name="idem_key" value="<?= h(preg_match('/^[0-9a-fA-F-]{36}$/D', $noteIn('idem_key')) ? $noteIn('idem_key') : new_note_key()) ?>">
    <?php // 4.47.0: a note being drafted from a recording made on the website carries the recording's details.
    // What the recorder itself sent (from_recording) is a recording's text, however it reached this form:
    // posted now, or kept across a sign-in or a refused token. Unless a note was drafted from it just now,
    // the text and the recording's details leave the form, so the text is never saved as a narrative and a
    // note typed by hand is never saved as one drafted from a recording.
    $noteFromRecorder = $noteSrc !== null && $noteIn('from_recording') === '1';
    $noteRecLost = $noteFromRecorder && empty($genRecDrafted);
    $noteRec = (!$editNote && !$addendumParent && $noteSrc !== null && !$noteRecLost && (empty($genRecPosted) || !empty($genRecDrafted))) ? recording_web_posted($noteSrc) : null;
    if ($noteRecLost): ?>
    <p id="note-rec-line">No note was drafted from the recording. The recording and its text are still in that browser: open <a href="record.php">Recordings in this browser</a> and choose Write the note.</p>
    <?php elseif ($noteRec !== null): ?><?= recording_web_fields_html($noteRec) ?>
    <p class="muted" id="note-rec-line"><?= h(recording_web_form_words($noteRec)) ?></p>
    <?php elseif (!$editNote && !$addendumParent && recording_web_offered()): ?>
    <p><a class="btn btn-secondary" href="<?= h(recording_web_url($id, (int)($sessNote['track_id'] ?? 0), (int)($sessNote['id'] ?? 0))) ?>">Record this session<span class="visually-hidden">: opens the recorder, in Chrome or Edge. Speech is turned into text on this computer and comes back here as a drafted note.</span></a></p>
    <?php endif; ?>
    <div class="field">
      <label for="note_type">Note type</label>
      <select id="note_type" name="note_type"><?= select_options(cms_choices('note_types', $editNote['note_type'] ?? null), $noteSrc !== null ? ($noteIn('note_type') ?: null) : ($editNote['note_type'] ?? ($addendumParent ? 'Addendum' : null))) ?></select>
    </div>
    <div class="field">
      <label for="subject">Subject <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span></label>
      <input type="text" id="subject" name="subject" required maxlength="255" value="<?= h($noteSrc !== null && !($noteFromRecorder && $noteIn('subject') === '') ? $noteIn('subject') : ($editNote['subject'] ?? ($addendumParent ? mb_substr('Addendum: ' . $addendumParent['subject'], 0, 255) : ($sessNote !== null ? sessnote_subject((string)$sessNote['start_at']) : '')))) ?>" <?= field_aria('subject') ?>>
      <?= field_error('subject') ?>
    </div>
    <?php // The training track the note is about (4.31.0); in session mode, the session's track.
    $noteTrackSel = $noteSrc !== null ? (int)$noteIn('track_id') : (int)($editNote['track_id'] ?? ($sessNote['track_id'] ?? 0)); ?>
    <div class="field">
      <label for="note_track">Training track</label>
      <select id="note_track" name="track_id" <?= field_aria('track_id') ?>>
        <option value="0">None, a general note</option>
        <?php foreach ($tracks as $t): ?><option value="<?= (int)$t['id'] ?>"<?= (int)$t['id'] === $noteTrackSel ? ' selected' : '' ?>><?= h($t['title']) ?><?= $t['status'] !== 'Active' ? ' (' . h($t['status']) . ')' : '' ?></option><?php endforeach; ?>
      </select>
      <?= field_error('track_id') ?>
    </div>
    <?php
    // Precedence: what the AI drafted, then what was just typed, then the saved note.
    $curFormat = $aiSections !== null ? $aiSectionFormat : ($noteSrc !== null ? $noteIn('note_format') : ($editNote['note_format'] ?? 'free'));
    if (!isset(NOTE_FORMATS[$curFormat])) $curFormat = 'free';
    $editCols = [$editNote['birp_behavior'] ?? '', $editNote['birp_intervention'] ?? '', $editNote['birp_response'] ?? '', $editNote['birp_plan'] ?? ''];
    $secVals = [];
    for ($i = 0; $i < 4; $i++) $secVals[$i] = $aiSections[$i] ?? ($noteSrc !== null ? $noteIn('sec' . ($i + 1)) : ($editNote ? (string)$editCols[$i] : ''));
    if ($aiNoteDraft !== null) $bodyVal = $aiNoteDraft;
    // 4.47.0: after a note was drafted from a recording, its text leaves the form (it stays with the recording).
    elseif ($noteSrc !== null) $bodyVal = (!empty($genRecPosted) || $noteFromRecorder) ? '' : $noteIn('body');
    elseif ($editNote && implode('', $editCols) !== '') {
        // Structured: the sections hold the note. Only a 'Narrative' part saved
        // after them comes back into the narrative box, so saving never drops it.
        $bodyVal = '';
        $editLabels = NOTE_FORMATS[$editNote['note_format'] ?? ''] ?? [];
        if (count($editLabels) === 4) {
            $editParts = [];
            foreach ($editCols as $i => $v) if ((string)$v !== '') $editParts[] = $editLabels[$i] . ":\n" . $v;
            $editPrefix = implode("\n\n", $editParts) . "\n\nNarrative:\n";
            if (str_starts_with((string)$editNote['body'], $editPrefix)) $bodyVal = substr((string)$editNote['body'], strlen($editPrefix));
        }
    }
    elseif ($editNote) $bodyVal = (string)$editNote['body'];
    else $bodyVal = $sessBody ?? '';
    $initLabels = NOTE_FORMATS[$curFormat === 'free' ? 'BIRP' : $curFormat];
    // Session mode, on arrival (4.31.0): focus goes to the first thing to write (the note,
    // or the first section of a structured format). What was just done and where the user is
    // are read once with it: added to that field's label for the arrival only and taken out
    // when focus first leaves, so the label is its own short name every time after.
    $sessFocus = ($sessNote !== null && $noteSrc === null && !form_errors()) ? ($curFormat === 'free' ? 'body' : 'sec1') : null;
    $sessSay = $sessFocus === null ? '' : ($sessMsg !== null ? $sessMsg . ' ' : '') . 'Case note for ' . $client['name'] . ', session on ' . $sessWhen
        . ($sessPos ? ', ' . $sessPos[0] . ' of ' . $sessPos[1] . ' in the group' : '') . '. ';
    ?>
    <div class="field">
      <label for="note_format">Note format</label>
      <select id="note_format" name="note_format">
        <?php foreach (NOTE_FORMATS as $fk => $labs): ?>
        <option value="<?= h($fk) ?>" <?= $curFormat === $fk ? 'selected' : '' ?>><?= $fk === 'free' ? 'Free text' : $fk . ' (' . implode(', ', $labs) . ')' ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php // Hidden for free text only while the sections are empty: text in them stays in view. ?>
    <fieldset id="struct-fields" <?= $curFormat === 'free' && trim(implode('', $secVals)) === '' ? 'hidden' : '' ?>>
      <legend class="legend-h"><span id="fmt-name"><?= h($curFormat === 'free' ? 'BIRP' : $curFormat) ?></span> <span class="hint">structured case-note sections</span></legend>
      <?php for ($i = 0; $i < 4; $i++): $n = $i + 1; ?>
      <div class="field"><label for="sec<?= $n ?>"><span id="lbl-sec<?= $n ?>"><?= h($initLabels[$i]) ?></span></label>
        <textarea id="sec<?= $n ?>" name="sec<?= $n ?>" rows="2"><?= h($secVals[$i]) ?></textarea></div>
      <?php endfor; ?>
      <?php
      // Format with AI / Generate replace the sections: what was typed in them
      // stays here for reference (no name, so it is never submitted or saved).
      $preAiSecs = [];
      if ($aiSections !== null && $noteSrc !== null) {
          for ($i = 0; $i < 4; $i++) { $pv = trim($noteIn('sec' . ($i + 1))); if ($pv !== '' && $pv !== trim((string)($aiSections[$i] ?? ''))) $preAiSecs[$i] = $pv; }
      }
      if ($preAiSecs): $preLabels = NOTE_FORMATS[$noteIn('note_format')] ?? []; if (count($preLabels) !== 4) $preLabels = $initLabels; ?>
      <details class="mt-1">
        <summary>Your sections before the AI changed them</summary>
        <p class="hint">Kept for reference only — they are not saved. Copy anything the new sections left out.</p>
        <?php foreach ($preAiSecs as $i => $pv): ?>
        <label for="sec-orig<?= $i + 1 ?>"><?= h($preLabels[$i]) ?> (before AI)</label>
        <textarea id="sec-orig<?= $i + 1 ?>" rows="3" readonly><?= h($pv) ?></textarea>
        <?php endforeach; ?>
      </details>
      <?php endif; ?>
    </fieldset>
    <div class="field">
      <label for="body">Narrative note / paste messy session notes here <span class="hint">Type a free-text note, or paste your rough session notes and use "Generate structured note". When the structured sections are filled in, text left in this box is saved too, after them under "Narrative" — clear it if the sections already cover it.</span></label>
      <textarea id="body" name="body" rows="<?= $aiNoteDraft ? 8 : 4 ?>" <?= field_aria('note_content') ?>><?= h($bodyVal) ?></textarea>
      <?= field_error('note_content') ?>
    </div>
    <?php if ($aiNoteDraft !== null && trim($noteIn('body')) !== ''): ?>
    <details class="mt-1">
      <summary>Your text before the AI clean-up</summary>
      <label for="body-orig" class="hint">Kept for reference only — it is not saved. Copy anything the draft above left out.</label>
      <textarea id="body-orig" rows="4" readonly><?= h($noteIn('body')) ?></textarea>
    </details>
    <?php endif; ?>
    <?php if ($aiQuestions): ?>
    <div class="alert alert-success" role="note">
      <strong>Before you save — the generator suggests double-checking:</strong>
      <ul style="margin:.3rem 0 0"><?php foreach ($aiQuestions as $q): ?><li><?= h($q) ?></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>
    <?php if ($aiHomework !== null): $activeTracks = array_values(array_filter($tracks, fn($t) => $t['status'] === 'Active')); ?>
    <fieldset id="hw-fields">
      <legend class="legend-h">Homework from this note <span class="hint">checked items are added to the client's portal when you save</span></legend>
      <?php if (!$activeTracks): ?>
        <p class="field-error">This client has no active training track, so homework can't be added here. Create or activate a track first (or add it from the track page).</p>
      <?php elseif (!$aiHomework): ?>
        <p class="muted">No homework was detected in the notes.</p>
      <?php else: ?>
        <div class="field"><label for="hw_track">Add homework to track</label>
          <select id="hw_track" name="hw_track"><?php $hwTrackSel = (int)$noteIn('hw_track'); foreach ($activeTracks as $t): ?><option value="<?= (int)$t['id'] ?>"<?= (int)$t['id'] === $hwTrackSel ? ' selected' : '' ?>><?= h($t['title']) ?></option><?php endforeach; ?></select></div>
        <?php $hwTotal = count($aiHomework); $hwNum = 0;
        foreach ($aiHomework as $k => $hw): $hwNum++; $hwCtx = ' for homework ' . $hwNum . ' of ' . $hwTotal; ?>
        <div class="field" style="border-top:1px solid var(--line);padding-top:.5rem;margin-top:.5rem">
          <label><input type="checkbox" name="hw_include[<?= (int)$k ?>]" value="1"<?= !empty($hw['include']) ? ' checked' : '' ?>> Add this homework<span class="visually-hidden"> (<?= $hwNum ?> of <?= $hwTotal ?>): <?= h($hw['title']) ?></span></label>
          <label for="hwt<?= (int)$k ?>">Title<span class="visually-hidden"><?= h($hwCtx) ?></span></label>
          <input type="text" id="hwt<?= (int)$k ?>" name="hw_title[<?= (int)$k ?>]" maxlength="190" value="<?= h($hw['title']) ?>">
          <label for="hwi<?= (int)$k ?>">Instructions<span class="visually-hidden"><?= h($hwCtx) ?></span></label>
          <input type="text" id="hwi<?= (int)$k ?>" name="hw_instructions[<?= (int)$k ?>]" maxlength="1000" value="<?= h($hw['instructions']) ?>">
          <label for="hwd<?= (int)$k ?>">Due date (optional)<span class="visually-hidden"><?= h($hwCtx) ?></span></label>
          <input type="date" id="hwd<?= (int)$k ?>" name="hw_due[<?= (int)$k ?>]" value="<?= h($hw['due']) ?>" <?= field_aria('hw_due_' . (int)$k) ?>><?= field_error('hw_due_' . (int)$k) ?>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </fieldset>
    <?php endif; ?>
    <?php // 4.46.0: goal progress and follow-up tasks drafted with the note, reviewed here and saved with it.
    // 4.49.0: the session's hours are shown only while the form carries the recording they are for,
    // for the track the form now shows (what is already logged that day is looked up for it).
    if (isset($aiUpdates['hours'])) {
        if ($noteRec === null) unset($aiUpdates['hours']); else $aiUpdates['hours']['track_id'] = $noteTrackSel;
    }
    if ($aiUpdates !== null) echo session_update_fields_html($aiUpdates); ?>
    <button type="submit" name="add_note" value="1" class="btn btn-primary"><?= $editNote ? 'Save changes' : ($addendumParent ? 'Save addendum' : 'Save note') ?></button>
    <?php if ($sessNote !== null && $sessPos !== null): // A group: move on without writing this one (it stays on Notes to write). ?>
    <a class="btn btn-secondary" href="<?= h($sessNext ? sessnote_editor_url((int)$sessNext[0]['client_id'], (int)$sessNext[0]['id'], $sessBack) : ($sessBack === 'dashboard' ? 'index.php#notes-to-write-h' : 'schedule.php#s-' . (int)$sessNote['id'])) ?>">Skip for now<span class="visually-hidden">: <?= h($sessNext ? 'go to ' . $sessNext[0]['client_name'] . ', ' . $sessNext[1] . ' of ' . $sessNext[2] : 'back to the ' . ($sessBack === 'dashboard' ? 'dashboard' : 'Schedule')) ?>; this note stays on Notes to write</span></a>
    <?php endif; ?>
    <?php if (ai_feature_enabled('draft')): ?>
    <button type="submit" name="ai_do" value="generate" class="btn btn-secondary" formnovalidate>Generate structured note<span class="visually-hidden">: from the session notes pasted in the box, in the chosen format. It drafts the sections, flags anything missing, and pulls out homework, progress on the client's goals and your follow-up tasks for you to review before saving</span></button>
    <button type="submit" name="ai_do" value="format" class="btn btn-secondary" formnovalidate>Format with AI</button>
    <button type="submit" name="ai_do" value="note" class="btn btn-secondary" formnovalidate>Clean up with AI</button>
    <?php endif; ?>
  </form>
  <script>
  (function(){
    var FMT = <?= json_encode(NOTE_FORMATS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var sel = document.getElementById('note_format'), fs = document.getElementById('struct-fields'), nm = document.getElementById('fmt-name');
    // Free text hides the sections only while they are empty: a free-text note
    // does not keep them, so text typed there stays in view (saving refuses it).
    function sectionText(){
      for (var i = 1; i <= 4; i++){ var t = document.getElementById('sec' + i); if (t && t.value.trim() !== '') return true; }
      return false;
    }
    function sync(){
      var f = sel.value, labels = FMT[f] && FMT[f].length ? FMT[f] : FMT.BIRP;
      fs.hidden = (f === 'free') && !sectionText();
      if (f === 'free') return; // the sections keep the labels they were written under
      if (nm) nm.textContent = f;
      for (var i = 0; i < 4; i++){ var l = document.getElementById('lbl-sec' + (i+1)); if (l) l.textContent = labels[i]; }
    }
    sel.addEventListener('change', sync); sync();
  })();
  </script>
  </details>
  <?= details_open_on_hash('addnote') ?>
  <?= $sessFocus !== null ? focus_after_load_script('(function(){var f=document.getElementById(' . json_encode($sessFocus) . '),l=f&&document.querySelector(\'label[for="\'+f.id+\'"]\');'
      . 'if(f&&l){var s=document.createElement("span");s.className="visually-hidden";s.id="sessnote-say";s.textContent=' . json_encode($sessSay, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';'
      . 'l.insertBefore(s,l.firstChild);f.addEventListener("blur",function(){s.remove();},{once:true});}return f;})()') : '' ?>
</section>
<?php if ($trackNoteCount > 0): ?>
<div class="page-actions" role="group" aria-label="Filter notes">
  <a class="btn btn-sm <?= $noteFilter !== 'general' ? 'btn-primary' : 'btn-secondary' ?>" href="<?= $tabUrl('notes') ?>" <?= $noteFilter !== 'general' ? 'aria-current="true"' : '' ?>>All notes</a>
  <a class="btn btn-sm <?= $noteFilter === 'general' ? 'btn-primary' : 'btn-secondary' ?>" href="<?= $tabUrl('notes') ?>&amp;nf=general" <?= $noteFilter === 'general' ? 'aria-current="true"' : '' ?>>General only <span>(hides <?= $trackNoteCount ?> track note<?= $trackNoteCount === 1 ? '' : 's' ?>)</span></a>
</div>
<?php endif; ?>
<?php if (!$notes): ?><p class="muted"><?= $noteFilter === 'general' ? 'No general (non-track) notes — all notes here belong to a training track.' : 'No notes recorded yet.' ?></p><?php endif; ?>
<?php if (!$showAllNotes): ?>
<p>Showing the newest 20 of <?= $notesTotal ?> notes. <a href="<?= $tabUrl('notes') ?><?= $noteFilter === 'general' ? '&amp;nf=general' : '' ?>&amp;all_notes=1#notes-h">Show all <?= $notesTotal ?> notes</a></p>
<?php endif; ?>
<?php foreach ($notesShown as $n): // id: links (such as documentation review) can land on one note ?>
  <article class="card" id="note-<?= (int)$n['id'] ?>" tabindex="-1">
    <?php // The date is in the heading and in each link's name (4.30.0): notes often share a subject. ?>
    <?php $nWhen = fmt_date($n['created_at']); ?>
    <h3><?= h($n['subject']) ?><span class="muted">, <?= $nWhen ?></span></h3>
    <?= recording_line_html($noteRecordings[(int)$n['id']] ?? null) ?>
    <?php
    $nfmt = $n['note_format'] ?? 'free'; if (!isset(NOTE_FORMATS[$nfmt])) $nfmt = 'free';
    $nCols = [$n['birp_behavior'] ?? '', $n['birp_intervention'] ?? '', $n['birp_response'] ?? '', $n['birp_plan'] ?? ''];
    $isStruct = $nfmt !== 'free' && implode('', $nCols) !== '';
    ?>
    <p class="muted"><?= h($n['note_type']) ?> <span aria-hidden="true">·</span> <?= fmt_datetime($n['created_at']) ?> <span aria-hidden="true">·</span> by <?= h($n['author'] ?? 'System') ?>
      <?= $isStruct ? ' <span aria-hidden="true">·</span> <span class="badge badge-active">' . h($nfmt) . '</span>' : '' ?>
      <?= !empty($n['track_id']) ? ' <span aria-hidden="true">·</span> <a class="badge badge-pending" href="track.php?id=' . (int)$n['track_id'] . '#notes">Track: ' . h($n['track_title'] ?? 'training track') . '</a>' : '' ?>
      <?= $n['updated_at'] ? ' <span aria-hidden="true">·</span> edited ' . fmt_datetime($n['updated_at']) . ' by ' . h($n['editor'] ?? '') : '' ?></p>
    <?php if ($isStruct): $labels = NOTE_FORMATS[$nfmt]; $narr = note_narrative($n); ?>
      <dl class="props">
        <?php foreach ($nCols as $i => $v): if ($v === '') continue; ?>
          <dt><?= h($labels[$i]) ?></dt><dd style="white-space:pre-wrap"><?= h($v) ?></dd>
        <?php endforeach; ?>
        <?php // Text left in the narrative box is saved after the sections, so it is shown too. ?>
        <?php if ($narr !== ''): ?><dt>Narrative</dt><dd style="white-space:pre-wrap"><?= h($narr) ?></dd><?php endif; ?>
      </dl>
    <?php else: ?>
    <p style="white-space: pre-wrap;"><?= h($n['body']) ?></p>
    <?php endif; ?>
    <?php $nid = (int)$n['id']; ?>
    <?php if (!empty($n['addendum_to'])): ?>
      <p>Addendum to <a href="#note-<?= (int)$n['addendum_to'] ?>"><?= h($noteSubjects[(int)$n['addendum_to']] ?? 'an earlier note') ?></a>.</p>
    <?php endif; ?>
    <?php if (!empty($noteAddenda[$nid])): ?>
      <p>Addenda: <?php foreach ($noteAddenda[$nid] as $ai => $ad): ?><?= $ai ? ', ' : '' ?><a href="#note-<?= (int)$ad['id'] ?>"><?= h($ad['subject']) ?></a> (<?= fmt_date($ad['created_at']) ?>)<?php endforeach; ?>.</p>
    <?php endif; ?>
    <?php if (!empty($noteVersions[$nid])): $nv = $noteVersions[$nid]; ?>
      <details><summary>Earlier versions (<?= count($nv) ?>)<span class="visually-hidden"> of the note from <?= $nWhen ?>: <?= h($n['subject']) ?></span></summary>
      <?php foreach ($nv as $v): ?>
        <h4><?= h($v['subject']) ?></h4>
        <p class="muted">Written <?= fmt_datetime($v['version_written_at']) ?><?= $v['written_by_name'] ? ' by ' . h($v['written_by_name']) : '' ?> <span aria-hidden="true">·</span> replaced <?= fmt_datetime($v['replaced_at']) ?><?= $v['replaced_by_name'] ? ' by ' . h($v['replaced_by_name']) : '' ?> <span aria-hidden="true">·</span> <?= h($v['note_type']) ?></p>
        <p style="white-space: pre-wrap;"><?= h($v['body']) ?></p>
      <?php endforeach; ?>
      </details>
    <?php endif; ?>
    <?php if (can_edit_note($n, $user)): ?>
      <p><a class="btn btn-secondary btn-sm" href="<?= $tabUrl('notes') ?>&amp;edit_note=<?= $nid ?>#addnote-h">Edit<span class="visually-hidden"> note from <?= $nWhen ?>: <?= h($n['subject']) ?></span></a></p>
    <?php elseif (note_locked($n)): // past the edit window: corrections go in an addendum ?>
      <p><a class="btn btn-secondary btn-sm" href="<?= $tabUrl('notes') ?>&amp;addendum_to=<?= $nid ?>#addnote-h">Add addendum<span class="visually-hidden"> to the note from <?= $nWhen ?>: <?= h($n['subject']) ?></span></a></p>
    <?php endif; ?>
  </article>
<?php endforeach; ?>
<?php if (!$showAllNotes): ?>
<p><a href="<?= $tabUrl('notes') ?><?= $noteFilter === 'general' ? '&amp;nf=general' : '' ?>&amp;all_notes=1#notes-h">Show all <?= $notesTotal ?> notes</a></p>
<?php endif; ?>

<?php elseif ($tab === 'assessments'): ?>
<div class="page-actions"><a class="btn btn-secondary btn-sm" href="curriculum.php?client=<?= $id ?>">Curriculum &amp; competency tracking</a>
<?php if (ai_feature_enabled('recommend')): ?><a class="btn btn-secondary btn-sm" href="recommend.php?client=<?= $id ?>">AI assistive technology recommendations</a><?php endif; ?>
<?php if (ai_feature_enabled('intake')): ?><a class="btn btn-secondary btn-sm" href="intake.php?client=<?= $id ?>">AI guided intake</a><?php endif; ?></div>
<section class="card" aria-labelledby="scored-h">
  <h2 id="scored-h">Scored assessments</h2>
  <p class="muted">Structured, repeatable instruments. Re-administer over time to show measurable progress (baseline vs. outcome).</p>
  <?php if ($instruments): ?>
  <form method="get" action="score_assessment.php" class="inline-form">
    <input type="hidden" name="client" value="<?= $id ?>">
    <label for="new-instrument">Record a new one</label>
    <select id="new-instrument" name="instrument">
      <?php foreach ($instruments as $ins): ?><option value="<?= (int)$ins['id'] ?>"><?= h($ins['name']) ?></option><?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-primary btn-sm">Start assessment</button>
  </form>
  <?php else: ?><p class="muted">No instruments defined yet — an administrator can add them on the Templates page.</p><?php endif; ?>
  <?php if ($scored): ?>
  <?php // group by instrument to show a simple trend (oldest -> newest)
        $byInstr = []; foreach ($scored as $sc) $byInstr[$sc['instrument']][] = $sc; ?>
  <div class="table-scroll" tabindex="0" role="region" aria-label="Scored assessments table">
  <table>
    <caption class="visually-hidden">Scored assessments, newest first</caption>
    <thead><tr><th scope="col">Instrument</th><th scope="col">Date</th><th scope="col">Score</th><th scope="col">Trend</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($scored as $sc): $pct = round((float)$sc['pct']);
        $series = array_reverse($byInstr[$sc['instrument']]); // oldest first
        $first = $series[0]; $firstPct = round((float)$first['pct']);
        $delta = $pct - $firstPct; ?>
      <tr>
        <th scope="row"><?= h($sc['instrument']) ?><span class="visually-hidden">, <?= fmt_date($sc['assessed_on']) ?></span></th>
        <td><?= fmt_date($sc['assessed_on']) ?><br><span class="muted"><?= h($sc['assessor'] ?? '') ?></span></td>
        <td><?php $lo = $scoreLow($sc); ?><?= (int)$sc['total_score'] ?> <?= $lo === 0 ? 'of ' . (int)$sc['max_score'] : 'on a range of ' . $lo . ' to ' . (int)$sc['max_score'] ?> (<?= $pct ?>%)
          <div class="progress-wrap"><progress class="hours" max="100" value="<?= $pct ?>" aria-label="Score percentage"><?= $pct ?>%</progress></div></td>
        <?php // "Lower is better" instruments (3.0.50): a falling score is the improvement.
              $better = (int)($sc['higher_is_better'] ?? 1) === 0 ? $delta < 0 : $delta > 0; ?>
        <td><?= (int)$sc['id'] === (int)$first['id'] ? '<span class="muted">Baseline</span>' : ($delta === 0.0 || $delta == 0 ? 'No change since baseline' : '<span class="badge ' . ($better ? 'badge-active' : 'badge-hold') . '">' . ($delta > 0 ? '+' : '') . $delta . '% since baseline, ' . ($better ? 'better' : 'worse') . '</span>') ?></td>
        <td><a class="btn btn-secondary btn-sm" href="score_assessment.php?client=<?= $id ?>&amp;scored=<?= (int)$sc['id'] ?>">View<span class="visually-hidden"> assessment <?= h($sc['instrument']) ?> on <?= h(fmt_date($sc['assessed_on'])) ?></span></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</section>

<section class="card" aria-labelledby="addassess-h">
  <h2 id="addassess-h">Record a tech assessment</h2>
  <?php
  $assessTpl = null;
  if (!empty($_GET['assess_tpl'])) {
      $at = db()->prepare('SELECT * FROM assessment_templates WHERE id = ?');
      $at->execute([(int)$_GET['assess_tpl']]);
      $assessTpl = $at->fetch();
  }
  $assessTpls = assessment_templates_list();   // shared with the apps' assessment_templates (4.37.0)
  ?>
  <?php if ($assessTpls): ?>
  <form method="get" action="client.php" class="page-actions" aria-label="Start from an assessment template">
    <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="assessments">
    <label for="assess_tpl">Start from a template</label>
    <select id="assess_tpl" name="assess_tpl">
      <?php foreach ($assessTpls as $a): ?>
      <option value="<?= (int)$a['id'] ?>" <?= $assessTpl && (int)$assessTpl['id'] === (int)$a['id'] ? 'selected' : '' ?>><?= h($a['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-secondary btn-sm">Prefill form</button>
    <?php if (can('templates')): ?><a class="muted" href="templates.php">Manage templates</a><?php endif; ?>
  </form>
  <?php endif; ?>
  <form method="post" action="<?= $tabUrl('assessments') ?>" enctype="multipart/form-data" class="stacked" novalidate>
    <?= csrf_field() ?><?= web_idem_field() ?>
    <?= form_error_summary(['assessment_date' => 'Assessment date', 'primary_disability' => 'Primary disability / needs', 'hardware_details' => 'Hardware details',
        'software_version' => 'Software & version', 'summary' => 'Assessment summary', 'attachment' => 'Report attachment']) ?>
    <p class="hint">Fields marked * are required.</p>
    <div class="field"><label for="assessment_date">Assessment date <?= required_mark() ?></label>
      <input type="date" id="assessment_date" name="assessment_date" required max="<?= date('Y-m-d') ?>" value="<?= h(old_in('assessment_date', date('Y-m-d'))) ?>" <?= field_aria('assessment_date') ?>><?= field_error('assessment_date') ?></div>
    <div class="field"><label for="primary_disability">Primary disability / needs</label>
      <input type="text" id="primary_disability" name="primary_disability" maxlength="190" value="<?= h(old_in('primary_disability')) ?>" <?= field_aria('primary_disability') ?>><?= field_error('primary_disability') ?></div>
    <div class="field"><label for="primary_tech">Primary focus / tech recommended</label>
      <select id="primary_tech" name="primary_tech"><?= select_options(cms_list_items('tech_types'), old_in('primary_tech') ?: ($assessTpl['primary_tech'] ?? null)) ?></select></div>
    <div class="field"><label for="hardware_details">Hardware details</label>
      <input type="text" id="hardware_details" name="hardware_details" maxlength="255" value="<?= h(old_in('hardware_details', $assessTpl['hardware_details'] ?? '')) ?>" <?= field_aria('hardware_details') ?>><?= field_error('hardware_details') ?></div>
    <div class="field"><label for="software_version">Software &amp; version</label>
      <input type="text" id="software_version" name="software_version" maxlength="190" value="<?= h(old_in('software_version', $assessTpl['software_version'] ?? '')) ?>" <?= field_aria('software_version') ?>><?= field_error('software_version') ?></div>
    <div class="field"><label for="summary">Assessment summary</label>
      <textarea id="summary" name="summary" <?= field_aria('summary') ?>><?= h(old_in('summary', $assessTpl['summary'] ?? '')) ?></textarea><?= field_error('summary') ?></div>
    <div class="field"><label for="attachment">Report attachment <span class="hint">PDF, Word, text, or image · 15 MB max</span></label>
      <input type="file" id="attachment" name="attachment" accept=".pdf,.doc,.docx,.txt,.rtf,.png,.jpg,.jpeg" <?= field_aria('attachment') ?>><?= field_error('attachment') ?></div>
    <button type="submit" name="add_assessment" value="1" class="btn btn-primary">Save assessment</button>
  </form>
</section>
<h2>Assessments (<?= count($assessments) ?>)</h2>
<?php if (!$assessments): ?><p class="muted">No assessments recorded yet.</p><?php endif; ?>
<?php foreach ($assessments as $a): ?>
  <article class="card">
    <h3>Assessment — <?= fmt_date($a['assessment_date']) ?></h3>
    <dl class="props">
      <dt>Primary disability</dt><dd><?= h($a['primary_disability'] ?? '—') ?></dd>
      <dt>Primary tech</dt><dd><?= h($a['primary_tech']) ?></dd>
      <dt>Hardware</dt><dd><?= h($a['hardware_details'] ?? '—') ?></dd>
      <dt>Software</dt><dd><?= h($a['software_version'] ?? '—') ?></dd>
      <dt>Recorded by</dt><dd><?= h($a['author'] ?? 'Unknown') ?></dd>
    </dl>
    <?php if ($a['summary']): ?><p style="white-space: pre-wrap;"><?= h($a['summary']) ?></p><?php endif; ?>
    <p>
      <?php // The report builder needs the Reports permission; it is offered only to those who have it. ?>
      <?php if (can('reports')): ?><a class="btn btn-secondary btn-sm" href="eval_report.php?assessment=<?= (int)$a['id'] ?>">Build evaluation report<span class="visually-hidden"> for the assessment of <?= h(fmt_date($a['assessment_date'])) ?></span></a><?php endif; ?>
      <?php if ($a['attachment_path']): ?>
      <a class="btn btn-secondary btn-sm" href="download.php?assessment=<?= (int)$a['id'] ?>">Download attachment: <?= h($a['attachment_name']) ?></a>
      <?php endif; ?>
      <?php if (ai_feature_enabled('draft')): ?>
      <form method="post" action="<?= $tabUrl('assessments') ?>" class="inline-form" style="display:inline">
        <?= csrf_field() ?>
        <input type="hidden" name="assessment_id" value="<?= (int)$a['id'] ?>">
        <button type="submit" name="ai_do" value="goals" class="btn btn-secondary btn-sm">Suggest goals with AI<span class="visually-hidden"> for the assessment of <?= h(fmt_date($a['assessment_date'])) ?></span></button>
      </form>
      <?php endif; ?>
    </p>
    <?php if ($aiGoalsDraft !== null && $aiGoalsFor === (int)$a['id']): ?>
    <div class="card" style="background:var(--surface-2,#f4f6fb)">
      <h4>AI goal suggestions (draft)</h4>
      <p class="muted">Copy any of these into a training track's goal form and edit as needed.</p>
      <p style="white-space: pre-wrap;"><?= h($aiGoalsDraft) ?></p>
    </div>
    <?php endif; ?>
  </article>
<?php endforeach; ?>

<?php elseif ($tab === 'tracks'): ?>
<h2>Training tracks</h2>
<div class="page-actions"><a class="btn btn-primary" href="track_edit.php?client_id=<?= $id ?>">Add training track</a></div>
<?php if (!$tracks): ?><p class="muted">No training tracks yet.</p><?php endif; ?>
<?php foreach ($tracks as $t): $r = track_rollup((int)$t['id']); $noAuth = $r['authorized_hours'] <= 0;
  $editAuth = ' <a href="track_edit.php?id=' . (int)$t['id'] . '">Edit track<span class="visually-hidden">: ' . h($t['title']) . '</span></a>'; ?>
  <article class="card">
    <h3><a href="track.php?id=<?= (int)$t['id'] ?>"><?= h($t['title']) ?></a> <?= status_badge($t['status']) ?></h3>
    <dl class="props">
      <dt>Authorization</dt><dd><?= h($t['auth_number']) ?> — <?= h($t['funding_agency']) ?></dd>
      <dt>Period</dt><dd><?= fmt_date($t['start_date']) ?> to <?= fmt_date($t['expiration_date']) ?></dd>
      <dt>Rate</dt><dd><?= fmt_money((float)$t['hourly_rate']) ?>/hr</dd>
      <dt>Hours</dt><dd><?= fmt_hours($r['hours_worked']) ?> used · <?= $noAuth ? 'No authorization entered.' . $editAuth : fmt_hours($r['hours_remaining']) . ' remaining of ' . fmt_hours($r['authorized_hours']) ?></dd>
      <dt>Billing</dt><dd><?= fmt_money($r['total_billed']) ?> logged work value<?= $r['mileage_amount'] > 0 ? ' (incl. ' . fmt_money($r['mileage_amount']) . ' mileage)' : '' ?> · <?= fmt_money($r['invoiced_amount']) ?> on invoices (incl. drafts) · <?= fmt_money($r['submitted_amount'] ?? 0) ?> submitted to funder · <?= $r['authorized_funds'] > 0 ? fmt_money($r['funds_remaining']) . ' of authorized funds remaining' . ($r['expenses_amount'] > 0 ? ' (after ' . fmt_money($r['expenses_amount']) . ' expenses)' : '') : 'No authorized funds entered' ?></dd>
    </dl>
    <?php if (!$noAuth): ?>
    <div class="progress-wrap">
      <label for="tprog-<?= (int)$t['id'] ?>" class="progress-caption">Authorized hours used</label>
      <progress id="tprog-<?= (int)$t['id'] ?>" class="hours" max="100" value="<?= $r['pct_used'] ?>"><?= $r['pct_used'] ?>%</progress>
    </div>
    <?php endif; ?>
  </article>
<?php endforeach; ?>

<?php elseif ($tab === 'documents'): ?>
<?php
$documents = db()->prepare('SELECT d.*, u.name AS uploader FROM client_documents d LEFT JOIN users u ON u.id = d.uploaded_by WHERE d.client_id = ? ORDER BY d.created_at DESC');
$documents->execute([$id]);
$documents = $documents->fetchAll();
?>
<section class="card" aria-labelledby="adddoc-h">
  <h2 id="adddoc-h">Upload a document</h2>
  <form method="post" action="<?= $tabUrl('documents') ?>" enctype="multipart/form-data" class="stacked" novalidate>
    <?= csrf_field() ?><?= web_idem_field() ?>
    <?= form_error_summary(['title' => 'Title', 'document' => 'File'], ['title' => 'doc_title']) ?>
    <p class="hint">Fields marked * are required.</p>
    <div class="field"><label for="doc_title">Title <span class="hint">Defaults to the file name</span></label>
      <input type="text" id="doc_title" name="title" maxlength="190" value="<?= h(old_in('title')) ?>" <?= field_aria('title') ?>><?= field_error('title') ?></div>
    <div class="field"><label for="doc_category">Category <span class="hint">Documents filed under Resource are shared on the client's portal, where the client can open and download them. Use another category for internal records.</span></label>
      <select id="doc_category" name="category"><?= select_options(cms_list_items('doc_categories'), old_in('category') ?: null) ?></select></div>
    <div class="field"><label><input type="checkbox" name="share_portal" value="1"<?= old_in('share_portal') !== '' ? ' checked' : '' ?>> Share it on the client's portal</label></div>
    <div class="field"><label><input type="checkbox" name="share_counselor" value="1"<?= old_in('share_counselor') !== '' ? ' checked' : '' ?>> Share it with their VR counselor on the counselor portal</label></div>
    <div class="field"><label for="document">File <?= required_mark() ?> <span class="hint">PDF, Office, text, or image · 25 MB max</span></label>
      <input type="file" id="document" name="document" aria-required="true" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.rtf,.csv,.png,.jpg,.jpeg" <?= field_aria('document') ?>><?= field_error('document') ?></div>
    <button type="submit" name="add_document" value="1" class="btn btn-primary">Upload</button>
  </form>
</section>
<h2 id="docs-h">Documents (<?= count($documents) ?>)</h2>
<div class="table-scroll" tabindex="0" role="region" aria-label="Client documents">
<table>
  <caption class="visually-hidden">Client documents</caption>
  <thead><tr><th scope="col">Title</th><th scope="col">Category</th><th scope="col">Uploaded</th><th scope="col">By</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
  <tbody>
  <?php if (!$documents): ?><tr><td colspan="5" class="muted">No documents yet.</td></tr><?php endif; ?>
  <?php foreach ($documents as $doc): ?>
    <tr>
      <th scope="row"><?= h($doc['title']) ?><br><span class="muted"><?= h($doc['orig_name']) ?></span></th>
      <?php $onPortal = doc_portal_visible($doc); $withCounselor = (int)($doc['counselor_shared'] ?? 0) === 1; ?>
      <td><?= h($doc['category'] === 'Client Upload' ? 'Shared by client' : $doc['category']) ?><?php $sharedWith = array_filter([$onPortal && $doc['category'] !== 'Client Upload' ? 'the client portal' : '', $withCounselor ? 'the VR counselor' : '']); ?><?= $sharedWith ? '<br><span class="muted">Shared with ' . h(implode(' and ', $sharedWith)) . '</span>' : '' ?></td>
      <td><?= fmt_datetime($doc['created_at']) ?></td>
      <td><?= h($doc['uploader'] ?? ($doc['category'] === 'Client Upload' ? 'The client, on the portal' : 'System')) ?></td>
      <td>
        <a class="btn btn-secondary btn-sm" href="download.php?doc=<?= (int)$doc['id'] ?>">Download<span class="visually-hidden"> <?= h($doc['title']) ?> — document #<?= (int)$doc['id'] ?></span></a>
        <form method="post" action="<?= $tabUrl('documents') ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
          <?php if (!in_array($doc['category'], ['Resource', 'Client Upload'], true)): ?><button type="submit" name="share_doc" value="portal:<?= $onPortal ? '0' : '1' ?>" class="btn btn-secondary btn-sm"><?= $onPortal ? 'Stop sharing with client' : 'Share with client' ?><span class="visually-hidden"> — <?= h($doc['title']) ?></span></button><?php endif; ?>
          <button type="submit" name="share_doc" value="counselor:<?= $withCounselor ? '0' : '1' ?>" class="btn btn-secondary btn-sm"><?= $withCounselor ? 'Stop sharing with counselor' : 'Share with counselor' ?><span class="visually-hidden"> — <?= h($doc['title']) ?></span></button>
        </form>
        <?php if (can('admin') || !in_array($doc['category'], KEY_DOCUMENT_CATEGORIES, true)): ?>
        <form method="post" action="<?= $tabUrl('documents') ?>" class="inline-form"><?= csrf_field() ?>
          <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
          <button type="submit" name="del_document" value="1" class="btn btn-danger btn-sm"
            onclick="return confirm(<?= h(json_encode('Move the document "' . $doc['title'] . '" to the trash? An administrator can restore it for 30 days.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>);">Delete<span class="visually-hidden"> <?= h($doc['title']) ?> — document #<?= (int)$doc['id'] ?></span></button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<?php elseif ($tab === 'history'): ?>
<h2 id="history-h">Case status history (audit trail)</h2>
<div class="table-scroll" tabindex="0" role="region" aria-label="Case status history">
<table>
  <caption class="visually-hidden">Status transitions with timestamps and users</caption>
  <thead><tr>
    <th scope="col">Date &amp; time</th><th scope="col">From</th><th scope="col">To</th>
    <th scope="col">Changed by</th><th scope="col">Note</th>
  </tr></thead>
  <tbody>
  <?php if (!$history): ?><tr><td colspan="5" class="muted">No status changes recorded.</td></tr><?php endif; ?>
  <?php foreach ($history as $hrow): ?>
    <tr>
      <td><?= fmt_datetime($hrow['changed_at']) ?></td>
      <td><?= $hrow['old_status'] ? status_badge($hrow['old_status']) : '<span class="muted">—</span>' ?></td>
      <td><?= status_badge($hrow['new_status']) ?></td>
      <td><?= h($hrow['changed_by_name'] ?? 'System') ?></td>
      <td><?= h($hrow['note'] ?? '') ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php page_footer();
