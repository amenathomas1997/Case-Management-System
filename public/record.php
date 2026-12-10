<?php
// Record a session on the website (4.47.0): in Chrome or Edge, the room's microphone or a call's
// sound with the microphone. The audio stays in this browser (encrypted, 30 days); speech is
// turned into text in the browser; only the text goes on to the note form. See inc/recording_web.php.
// record.php?client=ID[&track=ID][&session=ID] records for that client; record.php alone lists
// the recordings kept in this browser.
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
$user = require_login();
require_perm('clients');

$cid = (int)(is_string($_GET['client'] ?? null) ? $_GET['client'] : 0);
$client = null; $track = null; $sessionId = 0;
if ($cid > 0) {
    $client = recording_web_client($cid, $user);
    if ($client === null) { flash('That client was not found, or is not on your caseload.', 'error'); redirect('clients.php'); }
    [$trackId, $tErr] = recording_web_owned('training_tracks', $_GET['track'] ?? 0, $cid, 'training track');
    [$sessionId, $sErr] = recording_web_owned('scheduled_sessions', $_GET['session'] ?? 0, $cid, 'session');
    if ($tErr !== null || $sErr !== null) { flash((string)($tErr ?? $sErr), 'error'); redirect('client.php?id=' . $cid . '&tab=notes'); }
    if ($trackId > 0) { $tq = db()->prepare('SELECT id, title FROM training_tracks WHERE id = ?'); $tq->execute([$trackId]); $track = $tq->fetch() ?: null; }
}
$blocked = recording_web_blocked_words(can('admin'));
// The model runs on several processor cores only on a page isolated from other origins; every
// file this page loads is this site's own. The policy also lets the model's WebAssembly compile.
if ($blocked === null) {
    header('Content-Security-Policy: ' . csp_policy_recorder());
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Embedder-Policy: require-corp');
    header('Permissions-Policy: microphone=(self), display-capture=(self)');
}
$title = $client !== null ? 'Record a session with ' . $client['name'] : 'Recordings in this browser';
page_header($title, $user, 'clients', $client !== null ? [['clients.php', 'Clients'], ['client.php?id=' . $cid . '&tab=notes', (string)$client['name']]] : []);
?>
<h1><?= h($title) ?></h1>
<?php if ($blocked !== null):
    // Nothing can be recorded, but what this browser already keeps can still be played and deleted.
    echo '<p class="alert alert-error">' . h($blocked) . '</p>';
    echo recorder_markup(['client_id' => 0, 'user_id' => (int)$user['id'], 'offered' => false]);
?>
<p><a href="<?= $client !== null ? 'client.php?id=' . $cid . '&amp;tab=notes' : 'clients.php' ?>"><?= $client !== null ? 'Back to ' . h($client['name']) . '\'s notes' : 'Back to Clients' ?></a></p>
<script>window.__csrf=window.__csrf||<?= json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="assets/recorder-core.js?v=<?= h(APP_VERSION) ?>"></script>
<script src="assets/recorder-store.js?v=<?= h(APP_VERSION) ?>"></script>
<script src="assets/recorder-speech.js?v=<?= h(APP_VERSION) ?>"></script>
<script src="assets/recorder.js?v=<?= h(APP_VERSION) ?>"></script>
<?php else:
    $m = speech_manifest();
    $v = fn(string $name): string => 'speech_file.php?f=' . rawurlencode($name) . '&v=' . substr((string)$m[$name][1], 0, 16);
    $speech = ['worker' => 'speech_file.php?f=worker&v=' . rawurlencode(APP_VERSION), 'lib' => $v('transformers.min.js'),
        'mjs' => $v('ort-wasm-simd-threaded.asyncify.mjs'), 'wasm' => $v('ort-wasm-simd-threaded.asyncify.wasm'), 'models' => 'speech_file.php?f='];
    echo recorder_markup(['client_id' => $cid, 'client_name' => (string)($client['name'] ?? ''), 'track_id' => (int)($track['id'] ?? 0), 'track_title' => (string)($track['title'] ?? ''),
        'session_id' => $sessionId, 'user_id' => (int)$user['id'], 'calls' => recording_mode_ready(), 'spoken_notice' => recording_spoken_notice(),
        'note_action' => 'client.php?id=' . $cid . '&tab=notes#addnote-h', 'csrf_html' => csrf_field()]);
?>
<p><a href="<?= $client !== null ? 'client.php?id=' . $cid . '&amp;tab=notes' : 'clients.php' ?>"><?= $client !== null ? 'Back to ' . h($client['name']) . '\'s notes' : 'Back to Clients' ?></a><?php if ($client !== null): ?> · <a href="record.php">All recordings in this browser</a><?php endif; ?></p>
<script>window.__recSpeech=<?= json_encode($speech, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>;window.__csrf=window.__csrf||<?= json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="assets/recorder-core.js?v=<?= h(APP_VERSION) ?>"></script>
<script src="assets/recorder-store.js?v=<?= h(APP_VERSION) ?>"></script>
<script src="assets/recorder-speech.js?v=<?= h(APP_VERSION) ?>"></script>
<script src="assets/recorder.js?v=<?= h(APP_VERSION) ?>"></script>
<?php endif;
page_footer();
