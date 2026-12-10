<?php
// The website recorder's server side (4.47.0, inc/recording_web.php): JSON, signed-in staff only.
//   action "consent":  the staff member confirmed everyone agreed; one audit row; returns confirmed_at.
//   action "condense": one part of a long transcript condensed by the AI.
//   action "alive":    keeps the session of someone who is recording.
// No audio is ever sent here: the recording stays in the staff member's browser.
require __DIR__ . '/inc/bootstrap.php';
$user = require_login();
csrf_check();
require_perm('clients');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok' => false, 'error' => 'Use POST.']); exit; }
try {
    $input = json_decode((string)file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input)) throw new JsonException('not an object');
    $action = (string)($input['action'] ?? '');
    if ($action === 'consent') [$status, $reply] = recording_web_consent($input, $user);
    elseif ($action === 'condense') [$status, $reply] = recording_web_condense($input, $user);
    // "alive": sent every few minutes while a recording runs or is being turned into text, so the
    // session of someone who is working is not ended for inactivity.
    elseif ($action === 'alive') [$status, $reply] = [200, ['ok' => true]];
    else [$status, $reply] = [400, ['ok' => false, 'error' => 'Unknown action.']];
    http_response_code($status);
    echo json_encode($reply, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'The request could not be read.']);
} catch (Throwable $e) {
    error_log('Web recording request failed: ' . get_class($e) . ' code=' . $e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'The server had a problem. Your recording is still in this browser. Try again in a moment.']);
}
