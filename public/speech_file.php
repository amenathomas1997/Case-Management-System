<?php
// Serves the speech files to the website's recorder (4.47.0, inc/speech_files.php): the software
// and model that turn a recording into text in the staff member's own browser. Signed-in staff
// only. Also serves the recorder's worker script (f=worker), so that it, like every file here,
// carries the headers the recorder page needs to run the model on several processor cores.
require __DIR__ . '/inc/bootstrap.php';
$user = require_login();
require_perm('clients');
// These files are large: let this person's other requests go on while one is sent.
session_write_close();

$asked = is_string($_GET['f'] ?? null) ? $_GET['f'] : '';
if ($asked === 'worker') { $path = __DIR__ . '/assets/speech-worker.js'; $type = 'text/javascript; charset=UTF-8'; $tag = APP_VERSION; }
else {
    $name = speech_request_name($asked);
    $path = $name !== null && speech_have($name) ? speech_path($name) : null;
    $type = $name !== null ? (string)speech_manifest()[$name][3] : '';
    $tag = $name !== null ? substr((string)speech_manifest()[$name][1], 0, 16) : '';
}
header('Content-Security-Policy: ' . csp_policy_recorder());
header('Cross-Origin-Embedder-Policy: require-corp');
header('Cross-Origin-Resource-Policy: same-origin');
if ($path === null || !is_file($path)) {
    // The library asks for optional files a model may not have; a plain 404 is its answer.
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Not found.';
    exit;
}
$etag = '"' . $tag . '"';
header('Cache-Control: private, max-age=31536000, immutable');
header('ETag: ' . $etag);
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
header('Content-Type: ' . $type);
header('Content-Length: ' . filesize($path));
while (ob_get_level() > 0) ob_end_clean();
readfile($path);
