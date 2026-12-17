<?php
// Included by full_schema.php after v446_cases.php, against its synthetic database only: 4.47.0,
// recording on the website (inc/recording_web.php, inc/speech_files.php, record.php,
// recording_web.php, speech_file.php and the note form of client.php). The browser's own part
// (the recorder's scripts) is tested by tests/recorder.test.cjs and, in a real browser, by
// tests/recorder_browser.cjs. Here: the speech files' list and installer (no network: the
// installer's own test hooks answer), what each page sends and refuses, the headers a real web
// request gets (PHP's own web server on 127.0.0.1), and that a note drafted from a recording made
// on the website is saved, described and audited as one. The AI provider is never called: its
// transport is substituted as v446 does. Synthetic people only; every setting, the temporary
// core and the private speech folder are put back at the end.
$GLOBALS['CURRENT_PERMS'] = array_keys(PERMISSION_KEYS); $GLOBALS['CURRENT_SCOPED'] = false;
$settings447 = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$admin447 = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
$db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
$cred447 = credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch());
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => $cred447]));
$auditFrom447 = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$audits447 = fn(string $action, string $like = '%'): int => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $auditFrom447 . ' AND action=' . $db->quote($action) . ' AND detail LIKE ' . $db->quote($like))->fetchColumn();
$lastAudit447 = fn(string $action): string => (string)$db->query('SELECT detail FROM audit_log WHERE id > ' . $auditFrom447 . ' AND action=' . $db->quote($action) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
$one447 = fn(string $sql) => $db->query($sql)->fetchColumn();
$uuid447 = fn(): string => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
$setting447 = function (string $name, ?string $value) use ($db): void {
    if ($value === null) { $db->prepare('DELETE FROM settings WHERE name = ?')->execute([$name]); return; }
    $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$name, $value]);
};

// The substituted AI transport (as v446): each request body is kept, each reply comes from a queue.
$originalCore447 = file_get_contents($tmp . '/core.php');
$aiSource447 = file_get_contents($root . '/public/inc/ai.php');
$aiStart447 = strpos($aiSource447, 'function ai_http('); $aiEnd447 = $aiStart447 === false ? false : strpos($aiSource447, "/**\n * Send a system", $aiStart447);
if ($aiStart447 === false || $aiEnd447 === false) throw new RuntimeException('Test harness: could not locate ai_http() in inc/ai.php. Refusing to continue: the real network transport would be used.');
$queueFile447 = $tmp . '/ai447_queue.json'; $logFile447 = $tmp . '/ai447_sent.jsonl';
$stub447 = 'function ai_http(string $url,array $headers,string $body): array { file_put_contents(' . var_export($logFile447, true) . ', $body . "\n", FILE_APPEND);'
    . ' $q = json_decode((string)@file_get_contents(' . var_export($queueFile447, true) . '), true) ?: []; $r = array_shift($q) ?? ["content" => "Synthetic reply", "finish" => "stop"];'
    . ' file_put_contents(' . var_export($queueFile447, true) . ', json_encode($q));'
    . ' return [200,["choices"=>[["message"=>["content"=>$r["content"]],"finish_reason"=>$r["finish"]]]],""]; }' . "\n\n";
file_put_contents($tmp . '/ai447.php', substr($aiSource447, 0, $aiStart447) . $stub447 . substr($aiSource447, $aiEnd447));
file_put_contents($tmp . '/core.php', swap_required(var_export($root . '/public/inc', true) . " . '/ai.php'", var_export($tmp . '/ai447.php', true), $originalCore447, 'the temporary core.php (AI transport stub)'));
$queue447 = function (array $replies) use ($queueFile447, $logFile447): void {
    file_put_contents($queueFile447, json_encode(array_map(fn($r) => is_array($r) ? $r : ['content' => $r, 'finish' => 'stop'], $replies)));
    @unlink($logFile447);
};
$sent447 = function () use ($logFile447): array {
    $out = [];
    foreach (array_filter(explode("\n", (string)@file_get_contents($logFile447))) as $line) {
        $b = json_decode($line, true);
        $out[] = [(string)($b['messages'][0]['content'] ?? ''), (string)($b['messages'][1]['content'] ?? '')];
    }
    return $out;
};
$reply447 = fn(array $more = []): string => json_encode(['sections' => ['Synthetic behavior', 'Synthetic intervention', 'Synthetic response', 'Synthetic plan'], 'questions' => [], 'homework' => []] + $more);
$page447 = function (string $name, array $query, ?array $post = null) use ($renderPage, $tmp): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $renderPage($name, $query, $post);
    if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
    $sess = '';
    foreach (glob($tmp . '/sess_*') ?: [] as $f) $sess .= (string)file_get_contents($f);
    return [$res[0], $res[1], $sess];
};

$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('Persephone Larkwhistle', 1, 'Active')"); $c447 = (int)$db->lastInsertId();
$db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('Thaddeus Wrenfield', 2, 'Active')"); $other447 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate, status) VALUES (?, 'V447 screen reader track', 'V447', 'State VR', 50, 'Active')")->execute([$c447]); $t447 = (int)$db->lastInsertId();
$db->prepare("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate, status) VALUES (?, 'V447 other client track', 'V447', 'State VR', 50, 'Active')")->execute([$other447]); $tOther447 = (int)$db->lastInsertId();
$notes447 = fn(int $client): int => (int)$db->query("SELECT COUNT(*) FROM client_notes WHERE client_id = $client")->fetchColumn();
$recs447 = fn(): int => (int)$db->query('SELECT COUNT(*) FROM note_recordings')->fetchColumn();
$speechDir447 = $tmp . '/speech';
$speechBefore447 = is_dir($speechDir447);
$srv447 = null;

try {
foreach (['ai_enabled' => '1', 'ai_api_key' => $secrets['ai'], 'ai_provider' => 'openai', 'ai_base_url' => '', 'ai_model' => '', 'ai_redact' => '1', 'ai_feat_draft' => '1', 'recording_enabled' => '1', 'recording_spoken_notice' => '1'] as $k => $v) $setting447($k, $v);

/* ---- W1: the list of speech files ---- */
$m447 = require $root . '/public/inc/speech_manifest.php';
$mOk447 = count($m447) === 10;
foreach ($m447 as $name => $f) {
    $mOk447 = $mOk447 && is_string($name) && count($f) === 4 && preg_match('~^https://(cdn\.jsdelivr\.net|huggingface\.co)/~', (string)$f[0]) === 1
        && preg_match('/^[0-9a-f]{64}$/D', (string)$f[1]) === 1 && is_int($f[2]) && $f[2] > 0 && is_string($f[3]) && $f[3] !== ''
        // A fixed version or commit in every address: a file can never change under its checksum's name.
        && (preg_match('~@\d+\.\d+\.\d+[^/]*/~', (string)$f[0]) === 1 || preg_match('~/resolve/[0-9a-f]{40}/~', (string)$f[0]) === 1);
}
check($mOk447 && isset($m447['transformers.min.js'], $m447['ort-wasm-simd-threaded.asyncify.mjs'], $m447['ort-wasm-simd-threaded.asyncify.wasm'], $m447['model/config.json'], $m447['model/onnx/encoder_model_quantized.onnx'], $m447['model/onnx/decoder_model_merged_quantized.onnx'])
    && $m447['ort-wasm-simd-threaded.asyncify.wasm'][3] === 'application/wasm' && str_starts_with($m447['transformers.min.js'][3], 'text/javascript'),
    'W1: the speech list names 10 files, each from cdn.jsdelivr.net or huggingface.co over HTTPS at a fixed version or commit, with its SHA-256, size and content type');
check(speech_request_name('transformers.min.js') === 'transformers.min.js' && speech_request_name('/onnx-community/whisper-base.en/config.json') === 'model/config.json'
    && speech_request_name('onnx-community/whisper-base.en/onnx/encoder_model_quantized.onnx') === 'model/onnx/encoder_model_quantized.onnx'
    && speech_request_name('onnx-community/whisper-base.en/added_tokens.json') === null && speech_request_name('../config.php') === null
    && speech_request_name('model/../../config.php') === null && speech_request_name('') === null && speech_path('../config.php') === null,
    'W1: the browser\'s request names map to the list (the model\'s files by the model\'s name), and nothing outside the list has a path');
check(speech_http('http://cdn.jsdelivr.net/npm/x.js', $tmp . '/never447', 5) === [0, 'the address is not one this site downloads from']
    && speech_http('https://example.invalid/x.js', $tmp . '/never447', 5) === [0, 'the address is not one this site downloads from']
    && speech_http('https://cdn.jsdelivr.net.example.invalid/x.js', $tmp . '/never447', 5)[0] === 0 && !file_exists($tmp . '/never447'),
    'W1: the downloader refuses plain HTTP and every host but the two the list names, before anything is fetched');

/* ---- W2: before the files are installed ---- */
check(speech_status()['ready'] === false && speech_status()['installed'] === 0 && speech_status()['total'] === 10 && speech_status()['bytes'] === array_sum(array_column($m447, 2)),
    'W2: with nothing downloaded the status says 0 of 10 files');
[$code, $html] = $page447('record', ['client' => (string)$c447]);
check($code === 0 && str_contains($html, '<p class="alert alert-error">Recording on the website needs the speech files, which are not installed yet. Install them in Administration, AI assistant, Speech files for recording on the website.</p>')
    && !str_contains($html, 'id="rec-setup"') && !str_contains($html, 'id="rec-note-form"') && !str_contains($html, '__recSpeech') && !str_contains($html, 'Cross-Origin')
    && str_contains($html, '<h2 id="rec-list-h" tabindex="-1">Recordings in this browser</h2>') && str_contains($html, '&quot;offered&quot;:false') && str_contains($html, 'assets/recorder.js'),
    'W2: the recorder page says the speech files are not installed and where an administrator installs them; nothing can be recorded, but what the browser already keeps is still listed, to play or delete');
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes']);
check($code === 0 && !str_contains($html, 'record.php') && str_contains($html, 'id="addnote-h"'), 'W2: the note form has no Record this session link until the speech files are installed');
$size447 = speech_size_words((int)array_sum(array_column($m447, 2)));
[$code, $html] = $page447('ai', []);
check($code === 0 && str_contains($html, '<h2 id="speech-h" tabindex="-1">Speech files for recording on the website</h2>')
    && str_contains($html, '<strong>Status:</strong> Not installed. Recording on the website is not offered until it is.')
    && str_contains($html, '<button type="submit" name="speech_install" value="1" class="btn btn-primary">Install the speech files (' . $size447 . ')</button>')
    && str_contains($html, 'downloads it once from cdn.jsdelivr.net and huggingface.co, checks every file') && str_contains($html, '<legend>Session recording</legend>'),
    'W2: the AI assistant page says the speech files are not installed, what they are and where they come from, with one Install button that gives the size (' . $size447 . ')');

/* ---- W3: the installer (its test hooks answer instead of the network) ---- */
$fake447 = $tmp . '/fake447'; mkdir($fake447, 0700);
$fa447 = str_repeat('a', 1200); $fb447 = '{"synthetic":true}'; $fc447 = random_bytes(4096);
file_put_contents($fake447 . '/a.js', $fa447); file_put_contents($fake447 . '/b.json', $fb447);
$fakeList447 = ['a.js' => ['https://cdn.jsdelivr.net/npm/synthetic@1.0.0/a.js', hash('sha256', $fa447), strlen($fa447), 'text/javascript; charset=UTF-8'],
    'model/b.json' => ['https://huggingface.co/synthetic/resolve/' . str_repeat('0', 40) . '/b.json', hash('sha256', $fb447), strlen($fb447), 'application/json'],
    'model/onnx/c.onnx' => ['https://huggingface.co/synthetic/resolve/' . str_repeat('0', 40) . '/onnx/c.onnx', hash('sha256', $fc447), strlen($fc447), 'application/octet-stream']];
file_put_contents($fake447 . '/manifest.json', json_encode($fakeList447));
$source447 = [$fakeList447['a.js'][0] => $fake447 . '/a.js', $fakeList447['model/b.json'][0] => $fake447 . '/b.json', $fakeList447['model/onnx/c.onnx'][0] => $fake447 . '/c.onnx'];
putenv('CMS_TEST_SPEECH_MANIFEST=' . $fake447 . '/manifest.json'); putenv('CMS_TEST_SPEECH_SOURCE=' . json_encode($source447));
$r447 = speech_install_step();
check($r447['downloaded'] === ['a.js', 'model/b.json'] && $r447['installed'] === 2 && $r447['total'] === 3 && $r447['ready'] === false && $r447['missing'] === ['model/onnx/c.onnx']
    && $r447['error'] === 'The file model/onnx/c.onnx could not be downloaded (the server answered 404). Nothing was changed for it. Try again.'
    && speech_install_words($r447) === [$r447['error'] . ' 2 of 3 speech files are installed.', 'error']
    && file_get_contents($speechDir447 . '/a.js') === $fa447 && file_get_contents($speechDir447 . '/model__b.json') === $fb447 && (fileperms($speechDir447 . '/a.js') & 0777) === 0600
    && (fileperms($speechDir447) & 0777) === 0700 && glob($speechDir447 . '/*.part') === [],
    'W3: a file the source does not have stops the install with its name; the files before it are kept (private folder, readable only by the site), and no partial file is left');
file_put_contents($fake447 . '/c.onnx', strrev($fc447) === $fc447 ? $fc447 . 'x' : strrev($fc447));
$r447 = speech_install_step();
check($r447['downloaded'] === [] && $r447['installed'] === 2 && str_starts_with((string)$r447['error'], 'The file model/onnx/c.onnx arrived but is not the file this version expects (its size or checksum is different), so it was not kept.')
    && !file_exists($speechDir447 . '/model__onnx__c.onnx') && glob($speechDir447 . '/*.part') === [],
    'W3: a file of the right size whose SHA-256 is different is not kept, and the administrator is told why');
$held447 = fopen($speechDir447 . '/lock', 'c'); flock($held447, LOCK_EX);
$r447 = speech_install_step();
flock($held447, LOCK_UN); fclose($held447);
check($r447['downloaded'] === [] && $r447['error'] === 'Another download of the speech files is running. Wait a minute, then look at this page again.', 'W3: a second install while one is running does nothing and says so');
file_put_contents($fake447 . '/c.onnx', $fc447);
$before447 = $audits447('speech.install');
[$code, , $sess] = $page447('ai', [], ['speech_install' => '1']);
check($code === 0 && speech_status()['ready'] === true && hash_file('sha256', $speechDir447 . '/model__onnx__c.onnx') === hash('sha256', $fc447)
    && str_contains($sess, 'The speech files are installed (3 files, ') && str_contains($sess, 'Staff can now record on the website in Chrome or Edge.')
    && $audits447('speech.install') === $before447 + 1 && $lastAudit447('speech.install') === '1 speech file downloaded for recording on the website (3 of 3 installed)',
    'W3: the Install button downloads what is missing, says the files are installed, and writes one audit row');
[$code, , $sess] = $page447('ai', [], ['speech_install' => '1']);
check($code === 0 && str_contains($sess, 'The speech files were already installed. Nothing was downloaded.') && $audits447('speech.install') === $before447 + 1, 'W3: pressing Install again downloads nothing and says so');
[$code, $html] = $page447('ai', []);
check($code === 0 && str_contains($html, '<strong>Status:</strong> Installed (3 files).') && !str_contains($html, 'name="speech_install"'), 'W3: once installed, the page says so and the Install button is gone');
putenv('CMS_TEST_SPEECH_MANIFEST'); putenv('CMS_TEST_SPEECH_SOURCE');
foreach (['a.js', 'model__b.json', 'model__onnx__c.onnx'] as $f) @unlink($speechDir447 . '/' . $f);
check(speech_status()['installed'] === 0 && speech_status()['total'] === 10, 'W3: without the test hooks the real list is back, with nothing installed');

// From here the real list's files are "installed": files of the listed sizes (empty space; one small one with content).
foreach ($m447 as $name => $f) { $fh = fopen((string)speech_path($name), 'wb'); ftruncate($fh, (int)$f[2]); fclose($fh); }
$cfgBody447 = str_pad('{"synthetic":"config"}', (int)$m447['model/config.json'][2], ' ');
file_put_contents((string)speech_path('model/config.json'), $cfgBody447);
check(speech_status()['ready'] === true, 'W3: files of the listed sizes count as installed');

/* ---- W4: the recorder page ---- */
[$code, $html] = $page447('record', ['client' => (string)$c447, 'track' => (string)$t447]);
$cfg447 = preg_match('~<div id="recorder" data-config="([^"]*)">~', $html, $mm) ? json_decode(html_entity_decode($mm[1], ENT_QUOTES | ENT_HTML5), true) : null;
check($code === 0 && is_array($cfg447) && $cfg447 == ['clientId' => $c447, 'clientName' => 'Persephone Larkwhistle', 'trackId' => $t447, 'trackTitle' => 'V447 screen reader track', 'sessionId' => 0, 'userId' => 1,
        'calls' => true, 'spokenNotice' => true, 'keepDays' => 30, 'maxSeconds' => 21600, 'condenseOver' => 20000, 'partChars' => 18000, 'maxParts' => 20, 'textLimit' => 24000, 'offered' => true,
        'model' => 'onnx-community/whisper-base.en', 'version' => APP_VERSION, 'tooLong' => RECORDING_TOO_LONG_MSG],
    'W4: the recorder page gives its script the client, the track, the site\'s limits (30 days, 6 hours, 20 parts of 18,000 characters) and the model\'s name');
check(str_contains($html, '<h1>Record a session with Persephone Larkwhistle</h1>')
    && str_contains($html, '<label><input type="radio" name="rec_mode" value="room" checked> This room, with this computer\'s microphone</label>')
    && str_contains($html, '<label><input type="radio" name="rec_mode" value="call"> A call on this computer, together with my microphone (Zoom, Teams, FaceTime, Remote Incident Manager or another program)</label>')
    && str_contains($html, '<label for="rec-source">Program the call is in <span aria-hidden="true">*</span><span class="visually-hidden"> (required)</span><span class="hint"> For example Zoom. It is written on the note.</span></label>')
    && str_contains($html, 'aria-describedby="rec-source-err"><p class="field-error" id="rec-source-err" hidden></p>')
    && str_contains($html, '<div id="rec-errors" class="alert alert-error" tabindex="-1" hidden></div>')
    && str_contains($html, 'turn on the choice named Also share system audio') && str_contains($html, 'Only the sound is recorded, never the picture.')
    && str_contains($html, "When you choose the button, this computer says: \u{201C}This session is being recorded for case notes.\u{201D} Then the recording starts.")
    && str_contains($html, '<button type="button" id="rec-start" class="btn btn-primary">Everyone agreed, record</button>')
    && str_contains($html, 'The audio is never sent to the website or to the AI: it is kept in this browser, encrypted, for 30 days and then deleted.')
    && str_contains($html, '<div id="rec-status" class="visually-hidden" role="status" aria-live="polite"></div>')
    && substr_count(substr($html, (int)strpos($html, '<div id="recorder"'), (int)strpos($html, 'id="rec-status"') - (int)strpos($html, '<div id="recorder"')), 'role="alert"') === 0,
    'W4: the recorder page names the client, labels both choices and the call\'s program (required, hint inside the label, its error tied to it), says what is kept where, and has one polite status region');
check(str_contains($html, '<form method="post" action="client.php?id=' . $c447 . '&amp;tab=notes#addnote-h" id="rec-note-form" autocomplete="off"><input type="hidden" name="csrf" value="')
    && str_contains($html, '<input type="hidden" name="ai_do" value="generate"><input type="hidden" name="from_recording" value="1"><input type="hidden" name="body" value=""><input type="hidden" name="track_id" value="' . $t447 . '">')
    && str_contains($html, '<input type="hidden" name="rec_at" value=""><input type="hidden" name="rec_seconds" value="0"><input type="hidden" name="rec_consent" value=""><input type="hidden" name="rec_spoken" value="0"><input type="hidden" name="rec_mode" value="room"><input type="hidden" name="rec_source" value=""><input type="hidden" name="rec_id" value="">')
    && preg_match('~<script>window\.__recSpeech=(\{.*?\});window\.__csrf=~', $html, $mm) === 1 && ($sp447 = json_decode($mm[1], true)) !== null
    && $sp447['worker'] === 'speech_file.php?f=worker&v=' . rawurlencode(APP_VERSION) && $sp447['models'] === 'speech_file.php?f='
    && $sp447['lib'] === 'speech_file.php?f=transformers.min.js&v=' . substr($m447['transformers.min.js'][1], 0, 16)
    && $sp447['wasm'] === 'speech_file.php?f=ort-wasm-simd-threaded.asyncify.wasm&v=' . substr($m447['ort-wasm-simd-threaded.asyncify.wasm'][1], 0, 16)
    && preg_match('~assets/recorder-core\.js\?v=[^"]+"></script>\s*<script src="assets/recorder-store\.js\?v=[^"]+"></script>\s*<script src="assets/recorder-speech\.js\?v=[^"]+"></script>\s*<script src="assets/recorder\.js\?v=~', $html) === 1,
    'W4: Write the note posts to the client\'s note form (generate, with the recording\'s details), and the page loads its four scripts in order with the speech files\' addresses, each named by its checksum');
$setting447('recording_spoken_notice', '0');
[$code, $html] = $page447('record', ['client' => (string)$c447]);
check($code === 0 && str_contains($html, "<p id=\"rec-notice\">Before you choose the button, say: \u{201C}This session is being recorded for case notes.\u{201D}</p>") && str_contains($html, '&quot;spokenNotice&quot;:false') && str_contains($html, '&quot;trackId&quot;:0'),
    'W4: with the spoken notice turned off, the page asks the staff member to say it');
$setting447('recording_spoken_notice', '1');
[$code, $html] = $page447('record', []);
check($code === 0 && str_contains($html, '<h1>Recordings in this browser</h1>') && !str_contains($html, 'id="rec-setup"') && !str_contains($html, 'id="rec-note-form"')
    && str_contains($html, '<h2 id="rec-list-h" tabindex="-1">Recordings in this browser</h2>') && str_contains($html, '<ul id="rec-items" class="plain-list"></ul>') && str_contains($html, '&quot;clientId&quot;:0'),
    'W4: opened without a client, the page lists the recordings kept in this browser and offers no recorder');
[$code, , $sess] = $page447('record', ['client' => '999999']);
check($code === 0 && str_contains($sess, 'That client was not found, or is not on your caseload.'), 'W4: a client that does not exist is refused');
[$code, , $sess] = $page447('record', ['client' => (string)$c447, 'track' => (string)$tOther447]);
check($code === 0 && str_contains($sess, 'That training track belongs to a different client.'), 'W4: another client\'s training track is refused');
[$code, , $sess] = $page447('record', ['client' => (string)$c447, 'session' => '999999']);
check($code === 0 && str_contains($sess, 'That session was not found.'), 'W4: a session that does not exist is refused');
$setting447('recording_enabled', '0');
[$code, $html] = $page447('record', ['client' => (string)$c447]);
check($code === 0 && str_contains($html, '<p class="alert alert-error">' . h(RECORDING_OFF_MSG) . '</p>') && !str_contains($html, 'id="rec-setup"') && !str_contains($html, 'id="rec-note-form"')
    && str_contains($html, 'id="rec-items"') && str_contains($html, '&quot;offered&quot;:false'),
    'W4: with session recording turned off the page says so and records nothing; recordings already kept in the browser can still be played and deleted');
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes']);
check($code === 0 && !str_contains($html, 'record.php') && preg_match('~<script src="assets/recording-purge\.js\?v=[^"]+" defer data-days="30"></script>~', $html) === 1,
    'W4: with session recording turned off, the note form has no Record link, and staff pages still load the script that deletes recordings after 30 days (one made before must not outlive its days)');
$setting447('recording_enabled', '1');
// The AI drafts the note from the text: with it off, a recording would lead nowhere, so none is offered.
$setting447('ai_enabled', '0');
[$code, $html] = $page447('record', ['client' => (string)$c447]);
[$code2, $html2] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes']);
$setting447('ai_enabled', '1');
check($code === 0 && $code2 === 0 && str_contains($html, '<p class="alert alert-error">Recording on the website needs the AI assistant, which drafts the note from the recording&#039;s text and is turned off. Turn it on in Administration, AI assistant.</p>')
    && !str_contains($html, 'id="rec-setup"') && !str_contains($html2, 'record.php'),
    'W4: with the AI assistant turned off the recorder is not offered, and the page says why');
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes']);
check($code === 0 && str_contains($html, '<a class="btn btn-secondary" href="record.php?client=' . $c447 . '">Record this session<span class="visually-hidden">: opens the recorder, in Chrome or Edge. Speech is turned into text on this computer and comes back here as a drafted note.</span></a>')
    && preg_match('~<script src="assets/recording-purge\.js\?v=[^"]+" defer data-days="30"></script>~', $html) === 1,
    'W4: the note form offers Record this session (its explanation inside the link), and staff pages load the script that deletes recordings after 30 days');
// The track page offers it too, in Case notes for this track, with the track carried to the recorder; and not while the recorder is off.
[$code, $html] = $page447('track', ['id' => (string)$t447]);
$setting447('ai_enabled', '0');
[$code2, $html2] = $page447('track', ['id' => (string)$t447]);
$setting447('ai_enabled', '1');
$notesAt447 = strpos($html, '<h2 id="tnotes-h">'); $goalsAt447 = strpos($html, '<section id="goals"');
$linkAt447 = strpos($html, '<a class="btn btn-secondary" href="record.php?client=' . $c447 . '&amp;track=' . $t447 . '">Record this session<span class="visually-hidden">: opens the recorder for this track, in Chrome or Edge. Speech is turned into text on this computer and comes back as a drafted note for this track.</span></a>');
check($code === 0 && $code2 === 0 && $notesAt447 !== false && $goalsAt447 !== false && $linkAt447 !== false && $linkAt447 > $notesAt447 && $linkAt447 < $goalsAt447
    && substr_count($html, 'record.php') === 1 && !str_contains($html2, 'record.php') && str_contains($html2, '<h2 id="tnotes-h">'),
    'W4: the track page offers Record this session under Case notes for this track, for this client and track, and not while the recorder is off');

/* ---- W5: real web requests (PHP's own web server on 127.0.0.1): headers, the worker, the JSON endpoint ---- */
// Under a web server the site keeps its sessions in its own folder beside the private one; here the
// copies are told to use the server's (config 'session_files' => 'system'), which is this test's own folder.
@mkdir($tmp . '/web447', 0700); @mkdir($tmp . '/websess447', 0700);
file_put_contents($tmp . '/web447/core.php', swap_required("'timezone' => 'America/Chicago',", "'timezone' => 'America/Chicago', 'session_files' => 'system',", (string)file_get_contents($tmp . '/core.php'), 'the temporary core.php (session folder)'));
file_put_contents($tmp . '/web447/bootstrap.php', swap_required('require ' . var_export($tmp . '/core.php', true) . ';', 'require ' . var_export($tmp . '/web447/core.php', true) . ';', (string)file_get_contents($tmp . '/bootstrap.php'), 'the temporary bootstrap.php'));
foreach (['record', 'recording_web', 'speech_file'] as $name447) {
    $src447 = swap_required("require __DIR__ . '/inc/bootstrap.php';", 'require ' . var_export($tmp . '/web447/bootstrap.php', true) . ';', file_get_contents($root . '/public/' . $name447 . '.php'), "public/$name447.php");
    file_put_contents($tmp . '/web447/' . $name447 . '.php', str_replace('__DIR__', var_export($root . '/public', true), $src447));
    assert_isolated_page($tmp . '/web447/' . $name447 . '.php');
}
file_put_contents($tmp . '/v447_router.php', '<?php $name = basename((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), ".php");'
    . ' if (!in_array($name, ["record", "recording_web", "speech_file"], true)) { http_response_code(404); exit("no such test page"); }'
    . ' $_SERVER["HTTPS"] = "on"; $_SERVER["HTTP_HOST"] = "example.invalid"; $_SERVER["SCRIPT_NAME"] = "/" . $name . ".php";'
    . ' session_name("cmssession"); session_start();'
    . ' $_SESSION = isset($_SERVER["HTTP_X_TEST_ANON"]) ? [] : ["user_id" => 1, "otp_verified" => true, "credential_version" => ' . var_export($cred447, true) . ', "last_activity" => time(), "csrf" => "synthetic-csrf"];'
    . ' session_write_close(); require ' . var_export($tmp . '/web447', true) . ' . "/" . $name . ".php";');
$srvLog447 = $tmp . '/v447_server.log';
$web447 = null;
for ($try447 = 0; $try447 < 3 && $web447 === null; $try447++) {
    $probe447 = stream_socket_server('tcp://127.0.0.1:0');
    $port447 = (int)substr(strrchr((string)stream_socket_get_name($probe447, false), ':'), 1);
    fclose($probe447);
    $srv447 = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'sendmail_path=/usr/bin/true', '-d', 'session.save_path=' . $tmp . '/websess447', '-S', '127.0.0.1:' . $port447, $tmp . '/v447_router.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $srvLog447, 'a'], 2 => ['file', $srvLog447, 'a']], $srvPipes447);
    $until447 = microtime(true) + 15; $up447 = false;
    while (!$up447 && microtime(true) < $until447) { $c = @fsockopen('127.0.0.1', $port447, $en, $es, 0.5); if ($c) { fclose($c); $up447 = true; } else usleep(100000); }
    if (!$up447) { proc_terminate($srv447); proc_close($srv447); $srv447 = null; continue; }
    $web447 = function (string $method, string $path, array $headers = [], ?string $body = null) use ($port447): array {
        $sock = fsockopen('127.0.0.1', $port447, $en, $es, 5);
        stream_set_timeout($sock, 60);
        $req = "$method $path HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n";
        foreach ($headers as $k => $v) $req .= "$k: $v\r\n";
        if ($body !== null) $req .= 'Content-Length: ' . strlen($body) . "\r\n";
        fwrite($sock, $req . "\r\n" . ($body ?? ''));
        [$head, $content] = array_pad(explode("\r\n\r\n", (string)stream_get_contents($sock), 2), 2, '');
        fclose($sock);
        $h = [];
        foreach (array_slice(explode("\r\n", $head), 1) as $line) { [$k, $v] = array_pad(explode(':', $line, 2), 2, ''); $h[strtolower(trim($k))] = trim($v); }
        return [(int)(preg_match('~^HTTP/\S+ (\d{3})~', $head, $m) ? $m[1] : 0), $h, $content];
    };
}
if ($web447 === null) throw new RuntimeException('v447: PHP\'s own web server could not be started on 127.0.0.1.');
$json447 = fn(array $body, array $headers = []) => $web447('POST', '/recording_web.php', $headers + ['Content-Type' => 'application/json', 'X-CSRF-Token' => 'synthetic-csrf'], json_encode($body));

[$st, $h, $body] = $web447('GET', '/record.php?client=' . $c447);
$csp447 = "default-src 'self'; script-src 'self' 'unsafe-inline' 'wasm-unsafe-eval'; worker-src 'self'; connect-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; media-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
check($st === 200 && ($h['content-security-policy'] ?? '') === $csp447 && ($h['cross-origin-opener-policy'] ?? '') === 'same-origin' && ($h['cross-origin-embedder-policy'] ?? '') === 'require-corp'
    && ($h['permissions-policy'] ?? '') === 'microphone=(self), display-capture=(self)' && str_contains($body, 'id="recorder"'),
    'W5: the recorder page is sent isolated from other sites (so the model can use several processor cores), may use only this site\'s microphone and screen-sound sharing, and may load and connect to this site only');
$setting447('recording_enabled', '0');
[$st, $h] = $web447('GET', '/record.php?client=' . $c447);
$setting447('recording_enabled', '1');
check($st === 200 && !isset($h['cross-origin-embedder-policy']) && ($h['content-security-policy'] ?? '') !== $csp447 && !str_contains((string)($h['permissions-policy'] ?? ''), 'display-capture=(self)'),
    'W5: with recording off, the page keeps the site\'s ordinary headers and asks for no microphone or sharing');
[$st, $h, $body] = $web447('GET', '/speech_file.php?f=worker&v=1');
check($st === 200 && $body === file_get_contents($root . '/public/assets/speech-worker.js') && str_starts_with((string)($h['content-type'] ?? ''), 'text/javascript')
    && ($h['cross-origin-embedder-policy'] ?? '') === 'require-corp' && ($h['cross-origin-resource-policy'] ?? '') === 'same-origin' && ($h['content-security-policy'] ?? '') === $csp447
    && ($h['cache-control'] ?? '') === 'private, max-age=31536000, immutable',
    'W5: the speech worker script is served with the headers an isolated page needs and the same content policy');
[$st, $h, $body] = $web447('GET', '/speech_file.php?f=' . rawurlencode('/onnx-community/whisper-base.en/config.json'));
$etag447 = '"' . substr($m447['model/config.json'][1], 0, 16) . '"';
check($st === 200 && $body === $cfgBody447 && ($h['content-type'] ?? '') === $m447['model/config.json'][3] && (int)($h['content-length'] ?? 0) === strlen($cfgBody447) && ($h['etag'] ?? '') === $etag447
    && ($h['cross-origin-resource-policy'] ?? '') === 'same-origin' && ($h['cache-control'] ?? '') === 'private, max-age=31536000, immutable',
    'W5: a model file is served under the name the speech software asks for, with its type, length and a checksum tag, cached privately');
[$st, , $body] = $web447('GET', '/speech_file.php?f=' . rawurlencode('/onnx-community/whisper-base.en/config.json'), ['If-None-Match' => $etag447]);
check($st === 304 && $body === '', 'W5: a browser that already has the file is told it has not changed');
[$st, $h, $body] = $web447('GET', '/speech_file.php?f=transformers.min.js');
check($st === 200 && strlen($body) === (int)$m447['transformers.min.js'][2] && str_starts_with((string)($h['content-type'] ?? ''), 'text/javascript'), 'W5: the speech library is served whole, as a script');
$nf447 = [];
foreach (['onnx-community/whisper-base.en/added_tokens.json', '../config.php', 'model/../../config.php', '', 'worker.js', 'lock'] as $bad447) $nf447[] = $web447('GET', '/speech_file.php?f=' . rawurlencode($bad447))[0];
check($nf447 === [404, 404, 404, 404, 404, 404], 'W5: a file not in the list (an optional model file, a path outside the folder, the lock file) is not found: ' . json_encode($nf447));
unlink((string)speech_path('model/tokenizer.json'));
[$st] = $web447('GET', '/speech_file.php?f=' . rawurlencode('onnx-community/whisper-base.en/tokenizer.json'));
[$st2, $h2447, $body2] = $web447('GET', '/record.php?client=' . $c447);
$fh = fopen((string)speech_path('model/tokenizer.json'), 'wb'); ftruncate($fh, (int)$m447['model/tokenizer.json'][2]); fclose($fh);
check($st === 404 && $st2 === 200 && str_contains($body2, 'Recording on the website needs the speech files, which are not installed yet.') && !str_contains($body2, 'id="rec-setup"') && !isset($h2447['cross-origin-embedder-policy']),
    'W5: with one speech file missing it is not served and the recorder is not offered');
[$st, $h] = $web447('GET', '/speech_file.php?f=worker', ['X-Test-Anon' => '1']);
[$st2, $h2] = $web447('GET', '/record.php?client=' . $c447, ['X-Test-Anon' => '1']);
check(in_array($st, [302, 303], true) && str_contains((string)($h['location'] ?? ''), 'login.php') && in_array($st2, [302, 303], true) && str_contains((string)($h2['location'] ?? ''), 'login.php'),
    'W5: someone who is not signed in gets neither the speech files nor the recorder, only the way to sign in');

$ab447 = $audits447('recording.consent');
[$st, , $body] = $json447(['action' => 'consent', 'client_id' => $c447, 'track_id' => $t447, 'session_id' => 0, 'mode' => 'room']);
$d447 = json_decode($body, true);
check($st === 200 && ($d447['ok'] ?? null) === true && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', (string)($d447['confirmed_at'] ?? '')) === 1 && abs(strtotime($d447['confirmed_at']) - time()) < 120
    && $audits447('recording.consent') === $ab447 + 1 && $lastAudit447('recording.consent') === 'Recording started on the website; the staff member confirmed everyone on the session agreed to be recorded.',
    'W5: starting a recording records that everyone agreed, once, in the audit log, and gives back the website\'s own time: ' . json_encode($lastAudit447('recording.consent')));
[$st, , $body] = $json447(['action' => 'consent', 'client_id' => $c447, 'mode' => 'call', 'call_source' => 'Zoom']);
check($st === 200 && $audits447('recording.consent') === $ab447 + 2 && str_starts_with($lastAudit447('recording.consent'), 'Recording started on the website; the staff member confirmed everyone on the call agreed to be recorded') && str_contains($lastAudit447('recording.consent'), 'Zoom'),
    'W5: a call\'s start is audited with the program the call is in: ' . json_encode($lastAudit447('recording.consent')));
[$st, , $body] = $json447(['action' => 'consent', 'client_id' => $c447, 'mode' => 'call']);
$d447 = json_decode($body, true);
check($st === 422 && ($d447['ok'] ?? null) === false && ($d447['field'] ?? null) === 'call_source' && is_string($d447['error'] ?? null) && $d447['error'] !== '' && $audits447('recording.consent') === $ab447 + 2,
    'W5: a call with no program named is refused on that field, and nothing is audited: ' . json_encode($d447['error'] ?? null));
$ref447 = [];
foreach ([[['action' => 'consent', 'client_id' => 999999, 'mode' => 'room'], 404, 'That client was not found, or is not on your caseload.'],
          [['action' => 'consent', 'client_id' => $c447, 'track_id' => $tOther447, 'mode' => 'room'], 422, 'That training track belongs to a different client.'],
          [['action' => 'consent', 'client_id' => $c447, 'session_id' => 999999, 'mode' => 'room'], 422, 'That session was not found.'],
          [['action' => 'condense', 'client_id' => $c447, 'part' => 1, 'parts' => 21, 'text' => 'x', 'mode' => 'room'], 422, RECORDING_TOO_LONG_MSG],
          [['action' => 'condense', 'client_id' => $c447, 'part' => 3, 'parts' => 2, 'text' => 'x', 'mode' => 'room'], 422, 'The part number must be a whole number from 1 to 2.'],
          [['action' => 'condense', 'client_id' => $c447, 'part' => 1, 'parts' => 2, 'text' => '   ', 'mode' => 'room'], 422, 'That part of the recording has no text.'],
          [['action' => 'condense', 'client_id' => $c447, 'part' => 1, 'parts' => 2, 'text' => str_repeat('a', 18001), 'mode' => 'room'], 422, 'That part of the recording is too long (maximum 18,000 characters).'],
          [['action' => 'condense', 'client_id' => 999999, 'part' => 1, 'parts' => 1, 'text' => 'x', 'mode' => 'room'], 404, 'That client was not found, or is not on your caseload.'],
          [['action' => 'upload', 'client_id' => $c447], 400, 'Unknown action.']] as [$in447, $want447, $words447]) {
    [$st, , $body] = $json447($in447);
    $d447 = json_decode($body, true);
    if ($st !== $want447 || ($d447['ok'] ?? null) !== false || ($d447['error'] ?? null) !== $words447) $ref447[] = [$in447['action'], $st, $d447['error'] ?? $body];
}
check($ref447 === [] && $audits447('recording.consent') === $ab447 + 2 && $sent447() === [],
    'W5: an unknown client, another client\'s track, a missing session, too many or too long parts, and an unknown action are each refused in words, with nothing audited and nothing sent to the AI: ' . json_encode($ref447));
$queue447(['Condensed synthetic part.']);
$ad447 = $audits447('ai.draft');
[$st, , $body] = $json447(['action' => 'condense', 'client_id' => $c447, 'part' => 2, 'parts' => 3, 'text' => 'Persephone Larkwhistle practised reading a web page by headings.', 'mode' => 'call']);
$d447 = json_decode($body, true); $s447 = $sent447();
check($st === 200 && $d447 === ['ok' => true, 'text' => 'Condensed synthetic part.', 'shortened' => false] && count($s447) === 1 && str_contains($s447[0][1], 'practised reading a web page by headings.') && !str_contains($s447[0][0] . $s447[0][1], 'Larkwhistle')
    && $audits447('ai.draft') >= $ad447 + 1 && $lastAudit447('ai.draft') === 'recording of a call condensed, part 2 of 3 (website)',
    'W5: one part of a long recording\'s text is condensed by the AI with the client\'s name redacted, and audited as part 2 of 3 from the website');
[$st, , $body] = $json447(['action' => 'alive']);
check($st === 200 && json_decode($body, true) === ['ok' => true], 'W5: the recorder\'s keep-alive is answered, so the session of someone recording is not ended for inactivity');
[$st, , $body] = $json447(['action' => 'consent', 'client_id' => $c447, 'mode' => 'room'], ['X-CSRF-Token' => 'wrong-token']);
[$st2, , $body2] = $json447(['action' => 'consent', 'client_id' => $c447, 'mode' => 'room'], ['X-Test-Anon' => '1']);
[$st3, , $body3] = $web447('POST', '/recording_web.php', ['Content-Type' => 'application/json', 'X-CSRF-Token' => 'synthetic-csrf'], '{"action":');
[$st4, , $body4] = $web447('GET', '/recording_web.php', ['X-CSRF-Token' => 'synthetic-csrf', 'Sec-Fetch-Mode' => 'cors']);
check($st === 403 && $st2 === 401 && is_array(json_decode($body2, true)) && $st3 === 400 && (json_decode($body3, true)['error'] ?? null) === 'The request could not be read.'
    && $st4 === 405 && $audits447('recording.consent') === $ab447 + 2,
    'W5: a wrong request token (403), no sign-in (401, as JSON), a request that cannot be read (400) and a GET (405) are refused, and nothing is audited: ' . json_encode([$st, $st2, $st3, $st4]));
$setting447('recording_enabled', '0');
[$st, , $body] = $json447(['action' => 'consent', 'client_id' => $c447, 'mode' => 'room']);
$setting447('recording_enabled', '1');
check($st === 422 && (json_decode($body, true)['error'] ?? null) === RECORDING_OFF_MSG && $audits447('recording.consent') === $ab447 + 2, 'W5: with recording turned off, a start is refused and not audited');
$srvErr447 = array_values(array_filter(explode("\n", (string)file_get_contents($srvLog447)), fn(string $l): bool => (bool)preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)|Uncaught|Stack trace/', $l)));
check($srvErr447 === [], 'W5: none of those web requests made PHP warn or fail: ' . json_encode(array_slice($srvErr447, 0, 3)));

/* ---- W6: the note form: a note drafted from a recording made on the website ---- */
$recAt447 = date('Y-m-d H:i:s', time() - 3600);
$recId447 = $uuid447();
$recFields447 = fn(array $more = []) => $more + ['rec_at' => $recAt447, 'rec_seconds' => '2700', 'rec_consent' => $recAt447, 'rec_spoken' => '0', 'rec_mode' => 'call', 'rec_source' => 'Zoom', 'rec_id' => $recId447];
$text447 = "Staff member: Synthetic transcript sentence about reading by headings.\nOthers on the call: Synthetic reply from the client.";
$queue447([$reply447()]);
$ad447 = $audits447('ai.draft');
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447(['ai_do' => 'generate', 'from_recording' => '1', 'body' => $text447, 'track_id' => (string)$t447]));
$s447 = $sent447();
check($code === 0 && count($s447) === 1 && str_contains($s447[0][0] . $s447[0][1], recording_call_prompt_rule()) && str_contains($s447[0][1], 'Synthetic transcript sentence about reading by headings.')
    && $audits447('ai.draft') >= $ad447 + 1 && $lastAudit447('ai.draft') === 'case-note generate (BIRP) from a recording of a call made on the website, ' . number_format(mb_strlen($text447)) . ' characters',
    'W6: Write the note sends the recording\'s text to the note generator, tells the AI the text is a call labelled by speaker, and audits it as from a recording made on the website');
check(str_contains($html, '<input type="hidden" name="rec_at" value="' . $recAt447 . '"><input type="hidden" name="rec_seconds" value="2700"><input type="hidden" name="rec_consent" value="' . $recAt447 . '"><input type="hidden" name="rec_spoken" value="0"><input type="hidden" name="rec_mode" value="call"><input type="hidden" name="rec_source" value="Zoom"><input type="hidden" name="rec_id" value="' . $recId447 . '">')
    && str_contains($html, '<p class="muted" id="note-rec-line">This note is being drafted from a recording of a call made on the website on ' . h(fmt_date_words($recAt447)) . ' (45 minutes). The text of the recording is not saved in the note; it stays with the recording in the browser it was made in.</p>')
    && preg_match('~<textarea id="body" name="body"[^>]*></textarea>~', $html) === 1 && !str_contains($html, 'Synthetic transcript sentence') && str_contains($html, 'Synthetic behavior')
    && str_contains($html, 'The text of the recording is not saved in the note; it stays with the recording in this browser.') && !str_contains($html, 'Your pasted notes are still in the narrative box')
    && !str_contains($html, 'Record this session') && str_contains($html, '<details id="addnote" open>'),
    'W6: the note form opens with the drafted sections, the recording\'s details carried in hidden fields and one line saying what the note is drafted from; the recording\'s text is not in the form');
$nb447 = $notes447($c447); $rb447 = $recs447(); $an447 = $audits447('note.recording');
[$code, , $sess] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447(['add_note' => '1', 'subject' => 'V447 call note', 'note_type' => 'Case Note', 'note_format' => 'free', 'body' => 'Synthetic note from a call recording', 'track_id' => (string)$t447, 'idem_key' => $uuid447()]));
$noteCall447 = (int)$one447("SELECT id FROM client_notes WHERE client_id = $c447 AND subject = 'V447 call note'");
$row447 = $db->query("SELECT * FROM note_recordings WHERE note_id = $noteCall447")->fetch();
check($code === 0 && $notes447($c447) === $nb447 + 1 && $recs447() === $rb447 + 1 && is_array($row447) && $row447['app'] === 'website' && (int)$row447['recorded_by'] === 1 && $row447['recorded_at'] === $recAt447
    && (int)$row447['duration_seconds'] === 2700 && $row447['consent_confirmed_at'] === $recAt447 && (int)$row447['spoken_notice'] === 0 && $row447['mode'] === 'call' && $row447['call_source'] === 'Zoom'
    && $audits447('note.recording') === $an447 + 1 && str_starts_with($lastAudit447('note.recording'), 'Case note drafted from a recording of a call made on the website on ') && str_ends_with($lastAudit447('note.recording'), 'Sound from Zoom and the staff member\'s microphone.')
    && str_contains($sess, 'recording_saved') && str_contains($sess, $recId447) && str_contains($sess, 'Note added.')
    && !str_contains((string)$one447("SELECT body FROM client_notes WHERE id = $noteCall447"), 'Synthetic transcript sentence'),
    'W6: saving the note stores the recording\'s details with it as made on the website (the call\'s program too), audits it, and keeps the recording\'s id for the browser: ' . json_encode($lastAudit447('note.recording')));
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => $cred447, 'recording_saved' => $recId447]));
[$code, $html, $sess] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes']);
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => $cred447]));
check($code === 0 && preg_match('~<script src="assets/recording-purge\.js\?v=[^"]+" defer data-days="30" data-saved="' . $recId447 . '"></script>~', $html) === 1 && !str_contains($sess, 'recording_saved'),
    'W6: the next page tells the browser, once, which of its recordings now has a saved note');
$line447 = 'Drafted from a recording of a call made on the website on ' . fmt_date_words($recAt447) . ' (45 minutes), with the sound from Zoom and the staff member\'s microphone. Everyone on the call agreed to be recorded (confirmed by Test Admin at '
    . date('g:i A', strtotime($recAt447)) . '). The recording stayed in the browser on that computer.';
check(str_contains($html, '<p class="note-recording">' . h($line447) . '</p>') && recording_summary(recordings_for_notes([$noteCall447])[$noteCall447]) === $line447,
    'W6: the note shows where its recording was made and stayed, on the website and to the apps: ' . json_encode($line447));
// A room recording, with the spoken notice.
$recRoom447 = $uuid447();
[$code, , $sess] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], ['add_note' => '1', 'subject' => 'V447 room note', 'note_type' => 'Case Note', 'note_format' => 'free', 'body' => 'Synthetic note from a room recording', 'track_id' => '0', 'idem_key' => $uuid447(),
    'rec_at' => $recAt447, 'rec_seconds' => '59', 'rec_consent' => $recAt447, 'rec_spoken' => '1', 'rec_mode' => 'room', 'rec_source' => '', 'rec_id' => $recRoom447]);
$noteRoom447 = (int)$one447("SELECT id FROM client_notes WHERE client_id = $c447 AND subject = 'V447 room note'");
$row447 = $db->query("SELECT * FROM note_recordings WHERE note_id = $noteRoom447")->fetch();
check($code === 0 && is_array($row447) && $row447['app'] === 'website' && $row447['mode'] === 'room' && $row447['call_source'] === null && (int)$row447['spoken_notice'] === 1 && (int)$row447['duration_seconds'] === 59
    && recording_summary(recordings_for_notes([$noteRoom447])[$noteRoom447]) === 'Drafted from a session recording made on the website on ' . fmt_date_words($recAt447) . ' (under a minute). Everyone on the session agreed to be recorded (confirmed by Test Admin at '
        . date('g:i A', strtotime($recAt447)) . '). The recording stayed in the browser on that computer.'
    && str_starts_with($lastAudit447('note.recording'), 'Case note drafted from a session recording made on the website on '),
    'W6: a recording of the room is saved and described the same way, with whether the notice was spoken');
// Refusals: nothing is saved, and the reason is on the note's content.
$nb447 = $notes447($c447); $rb447 = $recs447();
$bad447 = [];
foreach ([['rec_seconds' => '0'], ['rec_seconds' => '21601'], ['rec_at' => 'yesterday'], ['rec_at' => date('Y-m-d H:i:s', time() + 86400), 'rec_consent' => date('Y-m-d H:i:s', time() + 86400)],
          ['rec_consent' => ''], ['rec_source' => ''], ['rec_source' => "Zoom\nTeams"]] as $wrong447) {
    [$code, , $sess] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447($wrong447 + ['add_note' => '1', 'subject' => 'V447 refused', 'note_type' => 'Case Note', 'note_format' => 'free', 'body' => 'Synthetic refused note', 'idem_key' => $uuid447()]));
    if ($code !== 0 || !str_contains($sess, 'details did not arrive as they should, so the note was not saved.') || !str_contains($sess, 'note_content') || !str_contains($sess, 'rec_consent')) $bad447[] = $wrong447;
}
check($bad447 === [] && $notes447($c447) === $nb447 && $recs447() === $rb447,
    'W6: a recording with a wrong length, time, agreement time or call program is refused on the note, nothing is saved, and what was typed is kept: ' . json_encode($bad447));
[$code, , $sess] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447(['add_note' => '1', 'subject' => 'V447 addendum', 'note_type' => 'Case Note', 'note_format' => 'free', 'body' => 'Synthetic addendum', 'addendum_to' => (string)$noteCall447, 'idem_key' => $uuid447()]));
check($code === 0 && str_contains($sess, 'A session recording cannot be attached to an addendum. Save it as a new note instead.') && $notes447($c447) === $nb447 && $recs447() === $rb447, 'W6: an addendum cannot carry a recording');
[$code, , $sess] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447(['add_note' => '1', 'note_id' => (string)$noteRoom447, 'subject' => 'V447 room note edited', 'note_type' => 'Case Note', 'note_format' => 'free', 'body' => 'Synthetic edited note', 'rec_id' => $uuid447()]));
check($code === 0 && $one447("SELECT subject FROM client_notes WHERE id = $noteRoom447") === 'V447 room note edited' && $recs447() === $rb447 && (int)$one447("SELECT COUNT(*) FROM note_recordings WHERE note_id = $noteRoom447") === 1 && !str_contains($sess, 'recording_saved'),
    'W6: editing a note never adds a recording to it');
// What was typed comes back with the recording's details after a refused save.
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => $cred447, 'old_input' => $recFields447(['subject' => 'V447 kept', 'body' => 'Synthetic kept note', 'note_type' => 'Case Note', 'note_format' => 'free'])]));
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes']);
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => $cred447]));
check($code === 0 && str_contains($html, '<input type="hidden" name="rec_id" value="' . $recId447 . '">') && str_contains($html, 'id="note-rec-line"') && str_contains($html, 'Synthetic kept note') && !str_contains($html, 'Record this session'),
    'W6: after a refused save the form still carries the recording\'s details with what was typed');
// Drafting refused or failed: nothing of the recording stays in the form.
$queue447([]);
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447(['ai_do' => 'generate', 'from_recording' => '1', 'body' => $text447, 'rec_at' => 'yesterday']));
check($code === 0 && $sent447() === [] && str_contains($html, 'details did not arrive as they should, so no note was drafted. Open the recording again from Recordings in this browser and choose Write the note.')
    && !str_contains($html, 'name="rec_at"') && !str_contains($html, 'Synthetic transcript sentence')
    && str_contains($html, '<p id="note-rec-line">No note was drafted from the recording. The recording and its text are still in that browser: open <a href="record.php">Recordings in this browser</a> and choose Write the note.</p>'),
    'W6: recording details that are wrong draft nothing, send nothing to the AI, and leave neither the text nor the details in the note form, which says where the recording is');
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447(['ai_do' => 'generate', 'from_recording' => '1', 'body' => str_repeat('Synthetic word. ', 1501)]));
check($code === 0 && $sent447() === [] && str_contains($html, h(RECORDING_TOO_LONG_MSG)) && !str_contains($html, 'name="rec_at"'), 'W6: text over 24,000 characters is refused before the AI is asked');
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447(['ai_do' => 'generate', 'from_recording' => '1', 'body' => '   ']));
check($code === 0 && $sent447() === [] && str_contains($html, 'The recording has no text, so no note was drafted.') && !str_contains($html, 'name="rec_at"'), 'W6: a recording with no text drafts nothing');
$queue447(['This is not the JSON the generator asks for.', 'This is not the JSON the generator asks for.']);
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447(['ai_do' => 'generate', 'from_recording' => '1', 'body' => $text447]));
check($code === 0 && count($sent447()) >= 1 && str_contains($html, 'The recording and its text are still in this browser: open Recordings in this browser to try again.')
    && !str_contains($html, 'name="rec_at"') && !str_contains($html, 'Synthetic transcript sentence'),
    'W6: when the AI\'s answer cannot be used, the form keeps nothing of the recording and says the recording is still in the browser');
// The recorder's own post that was not drafted, however it reached the form: the text is never left in the narrative box.
$setting447('ai_enabled', '0');
$queue447([]);
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], $recFields447(['ai_do' => 'generate', 'from_recording' => '1', 'body' => $text447]));
$setting447('ai_enabled', '1');
check($code === 0 && $sent447() === [] && str_contains($html, 'The AI assistant is turned off, so nothing was drafted. The recording and its text are still in this browser.')
    && !str_contains($html, 'name="rec_at"') && !str_contains($html, 'Synthetic transcript sentence') && str_contains($html, 'No note was drafted from the recording.'),
    'W6: with the AI turned off after the page was opened, the recording\'s text does not land in the narrative box and its details leave the form');
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => $cred447, 'old_input' => $recFields447(['ai_do' => 'generate', 'from_recording' => '1', 'body' => $text447])]));
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes']);
putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => $cred447]));
check($code === 0 && !str_contains($html, 'name="rec_at"') && !str_contains($html, 'Synthetic transcript sentence') && str_contains($html, 'No note was drafted from the recording.'),
    'W6: the recorder\'s post kept across a sign-in or a refused token (never drafted) leaves neither its text nor its details in the note form');
// Pasted notes (no recording) behave as before.
$queue447([$reply447()]);
[$code, $html] = $page447('client', ['id' => (string)$c447, 'tab' => 'notes'], ['ai_do' => 'generate', 'note_format' => 'BIRP', 'body' => 'Rough synthetic pasted notes', 'subject' => 'V447 pasted']);
check($code === 0 && str_contains($html, 'Rough synthetic pasted notes</textarea>') && str_contains($html, 'Your pasted notes are still in the narrative box') && !str_contains($html, 'name="rec_at"')
    && !str_contains($sent447()[0][0] . $sent447()[0][1], recording_call_prompt_rule()) && $lastAudit447('ai.draft') === 'case-note generate (BIRP)',
    'W6: notes pasted by hand are drafted exactly as before: they stay in the narrative box and nothing about a recording is added');
check(recording_made_where('website') === 'on the website' && recording_made_where('Mac app') === 'in the Mac app' && recording_stayed_words('website') === 'The recording stayed in the browser on that computer.'
    && recording_stayed_words('Mac app') === 'The recording stayed on that Mac.' && recording_stayed_words('iPhone app') === 'The recording stayed on that phone.',
    'W6: the apps\' recordings are described as before');
} finally {
    if (is_resource($srv447)) { proc_terminate($srv447); proc_close($srv447); }
    putenv('CMS_TEST_SPEECH_MANIFEST'); putenv('CMS_TEST_SPEECH_SOURCE');
    foreach (glob($speechDir447 . '/*') ?: [] as $f) @unlink($f);
    if (!$speechBefore447) @rmdir($speechDir447);
    foreach (glob($tmp . '/fake447/*') ?: [] as $f) @unlink($f);
    @rmdir($tmp . '/fake447');
    foreach (array_merge(glob($tmp . '/websess447/*') ?: [], glob($tmp . '/web447/*') ?: []) as $f) @unlink($f);
    @rmdir($tmp . '/websess447'); @rmdir($tmp . '/web447');
    file_put_contents($tmp . '/core.php', $originalCore447);
    @unlink($queueFile447); @unlink($logFile447);
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin447['role'], $admin447['group_id']]);
    $db->exec('DELETE FROM settings');
    $restore447 = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings447 as $name => $value) $restore447->execute([$name, $value]);
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'idem:%' OR email LIKE 'ai-%'");
    putenv('CMS_TEST_SESSION_ADD'); putenv('CMS_TEST_INPUT'); putenv('CMS_TEST_ANON'); putenv('CMS_TEST_SESSION');
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings447 && file_get_contents($tmp . '/core.php') === $originalCore447 && !is_dir($tmp . '/fake447'),
    'v447: every setting, the temporary core and the private speech folder are as they were before this file');
