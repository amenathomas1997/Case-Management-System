<?php
// Speech files for recording on the website (4.47.0): the open-source software and model that
// turn a recording into text inside the staff member's browser, so the audio never leaves their
// computer. The list is inc/speech_manifest.php. An administrator has the server download the
// files once into the private folder (speech/), each checked against its SHA-256; speech_file.php
// then serves them to signed-in staff.

const SPEECH_MODEL_ID = 'onnx-community/whisper-base.en';
/** One Install press downloads until about this many seconds have passed, then says how far it got. */
const SPEECH_INSTALL_SECONDS = 25;

/** Tests only (command line): a value from the environment, as the updater's hooks are read. */
function speech_test_env(string $name): ?string {
    if (PHP_SAPI !== 'cli') return null;
    $v = getenv($name);
    return $v !== false && $v !== '' ? $v : null;
}

/** The files: name => [address, SHA-256, bytes, content type]. Tests: CMS_TEST_SPEECH_MANIFEST names a JSON file to use instead. */
function speech_manifest(): array {
    static $m = null;
    if (($fake = speech_test_env('CMS_TEST_SPEECH_MANIFEST')) !== null) return (array)json_decode((string)@file_get_contents($fake), true);
    return $m ??= require __DIR__ . '/speech_manifest.php';
}

/** The private folder the files are kept in. */
function speech_dir(): string {
    $base = (string)($GLOBALS['CMS_PRIVATE_DIR'] ?? dirname((string)cfg('upload_dir')));
    $dir = rtrim($base, '/') . '/speech';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}

/** Where a file of the list is kept ("model/onnx/x.onnx" is kept as model__onnx__x.onnx), or null for a name not in the list. */
function speech_path(string $name): ?string {
    if (!isset(speech_manifest()[$name])) return null;
    return speech_dir() . '/' . str_replace('/', '__', $name);
}

/** Whether a file is there with the size the list gives (its checksum was checked when it was downloaded). */
function speech_have(string $name): bool {
    $p = speech_path($name);
    if ($p === null) return false;
    clearstatcache(true, $p);
    return is_file($p) && filesize($p) === (int)speech_manifest()[$name][2];
}

/** ['total', 'installed', 'ready', 'bytes' (all files), 'missing' (names)]. */
function speech_status(): array {
    $m = speech_manifest();
    $missing = array_values(array_filter(array_keys($m), fn($n) => !speech_have($n)));
    return ['total' => count($m), 'installed' => count($m) - count($missing), 'ready' => $m !== [] && $missing === [],
        'bytes' => array_sum(array_map(fn($f) => (int)$f[2], $m)), 'missing' => $missing];
}

/** Whether the website's recorder can turn speech into text: every file is installed. */
function speech_ready(): bool {
    static $ready = null;
    return $ready ??= speech_status()['ready'];
}

/** "105 MB" for the administrator's page. */
function speech_size_words(int $bytes): string {
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 0) . ' MB' : number_format(max(1, $bytes / 1024), 0) . ' KB';
}

/**
 * Download one address into a file. Returns [HTTP status, error words or '']. HTTPS only, and only
 * the hosts the list names (a redirect may go to the model host's own storage, also HTTPS); what
 * arrives is trusted only after its SHA-256 matches. Tests: CMS_TEST_SPEECH_SOURCE (JSON
 * address => local file) answers instead of the network.
 */
function speech_http(string $url, string $saveTo, int $seconds): array {
    if (($fake = speech_test_env('CMS_TEST_SPEECH_SOURCE')) !== null) {
        $map = (array)json_decode($fake, true);
        if (!isset($map[$url]) || !is_file((string)$map[$url])) return [404, ''];
        return copy((string)$map[$url], $saveTo) ? [200, ''] : [0, 'the file could not be written'];
    }
    if (!preg_match('~^https://(cdn\.jsdelivr\.net|huggingface\.co)/~', $url)) return [0, 'the address is not one this site downloads from'];
    if (!function_exists('curl_init')) return [0, 'this server\'s PHP has no curl extension'];
    $fh = @fopen($saveTo, 'wb');
    if ($fh === false) return [0, 'the file could not be written'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => max(20, $seconds), CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'case-management-speech-install', CURLOPT_FAILONERROR => false]);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $ok === false ? curl_error($ch) : '';
    curl_close($ch);
    fclose($fh);
    return [$status, $err];
}

/**
 * Download the files that are missing, one after another, until all are there or about $seconds
 * have passed (so one page request never runs long on a slow connection; pressing Install again
 * goes on from the next file). A file is kept only if its size and SHA-256 match the list.
 * Returns speech_status() plus 'error' (words for the administrator, or null) and 'downloaded' (names).
 */
function speech_install_step(int $seconds = SPEECH_INSTALL_SECONDS): array {
    $started = microtime(true);
    $done = []; $error = null;
    $lock = @fopen(speech_dir() . '/lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return speech_status() + ['error' => 'Another download of the speech files is running. Wait a minute, then look at this page again.', 'downloaded' => []];
    }
    try {
        foreach (speech_manifest() as $name => [$url, $sha, $bytes]) {
            if (speech_have($name)) continue;
            $left = $seconds - (microtime(true) - $started);
            if ($done !== [] && $left < 3) break;
            @set_time_limit(max(60, (int)$seconds * 4));
            $path = (string)speech_path($name);
            $part = $path . '.part';
            // Each file gets the time a slow connection needs: the wait is between files, not inside one.
            [$status, $why] = speech_http((string)$url, $part, max(120, (int)$seconds * 4));
            clearstatcache(true, $part);
            if ($status !== 200 || !is_file($part)) {
                @unlink($part);
                $error = 'The file ' . $name . ' could not be downloaded (' . ($why !== '' ? $why : 'the server answered ' . ($status ?: 'nothing')) . '). Nothing was changed for it. Try again.';
                break;
            }
            if (filesize($part) !== (int)$bytes || !hash_equals(strtolower((string)$sha), (string)hash_file('sha256', $part))) {
                @unlink($part);
                $error = 'The file ' . $name . ' arrived but is not the file this version expects (its size or checksum is different), so it was not kept. Try again; if it happens again, the speech files cannot be installed until the website is updated.';
                break;
            }
            if (!@rename($part, $path)) { @unlink($part); $error = 'The file ' . $name . ' could not be saved in the private folder.'; break; }
            @chmod($path, 0600);
            $done[] = $name;
        }
    } finally {
        flock($lock, LOCK_UN); fclose($lock);
    }
    return speech_status() + ['error' => $error, 'downloaded' => $done];
}

/** What the administrator is told after an Install press. */
function speech_install_words(array $r): array {
    if ($r['error'] !== null) return [$r['error'] . ' ' . $r['installed'] . ' of ' . $r['total'] . ' speech files are installed.', 'error'];
    if ($r['ready']) return ['The speech files are installed (' . $r['total'] . ' files, ' . speech_size_words((int)$r['bytes']) . '). Staff can now record on the website in Chrome or Edge.', 'success'];
    return [$r['installed'] . ' of ' . $r['total'] . ' speech files are installed so far. Choose Install the speech files again to go on.', 'success'];
}

/**
 * The name in the list for what the browser asks for (speech_file.php?f=...): the library's own
 * files by name, and the model's as "onnx-community/whisper-base.en/<file>" (it may put a slash first).
 * Null for anything else, including the optional files the library looks for and this model does not have.
 */
function speech_request_name(string $asked): ?string {
    $asked = ltrim($asked, '/');
    if (str_starts_with($asked, SPEECH_MODEL_ID . '/')) $asked = 'model/' . substr($asked, strlen(SPEECH_MODEL_ID) + 1);
    return isset(speech_manifest()[$asked]) ? $asked : null;
}
