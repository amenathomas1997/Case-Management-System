<?php
// For tests/recorder_browser.cjs only (command line): prints, as JSON, the recorder's real markup
// (recorder_markup() of inc/recording_web.php) for a synthetic client, the content policy the
// recorder page is sent with, and the list of speech files. No database and no configuration.
if (PHP_SAPI !== 'cli') exit(1);
$inc = dirname(__DIR__, 2) . '/public/inc';
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
define('APP_VERSION', preg_match("/const APP_VERSION = '([^']+)'/", (string)file_get_contents($inc . '/core.php'), $m) ? $m[1] : '0');
require $inc . '/security.php';
require $inc . '/recordings.php';
require $inc . '/speech_files.php';
require $inc . '/recording_web.php';
$page = fn(array $more) => recorder_markup($more + ['client_id' => 7, 'client_name' => 'Synthetic Client', 'track_id' => 3, 'track_title' => 'Synthetic track', 'session_id' => 0,
    'user_id' => 1, 'calls' => true, 'spoken_notice' => false, 'note_action' => 'client.php?id=7&tab=notes#addnote-h', 'csrf_html' => '<input type="hidden" name="csrf" value="synthetic-csrf">']);
echo json_encode(['client' => $page([]), 'list' => $page(['client_id' => 0, 'client_name' => '']), 'csp' => csp_policy_recorder(),
    'manifest' => require $inc . '/speech_manifest.php', 'model' => SPEECH_MODEL_ID, 'version' => APP_VERSION], JSON_THROW_ON_ERROR);
