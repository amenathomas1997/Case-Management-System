<?php
// For tests/recorder_browser.cjs only (command line, on the CI machine): downloads the speech
// files into a folder with the website's own installer (speech_install_step() of
// inc/speech_files.php), so the same code that an administrator's Install button runs is tried
// against the real hosts, with every file checked against its SHA-256.
//   php tests/recorder_browser/fetch.php /path/to/folder
if (PHP_SAPI !== 'cli' || !isset($argv[1])) { fwrite(STDERR, "Usage: php tests/recorder_browser/fetch.php FOLDER\n"); exit(2); }
$inc = dirname(__DIR__, 2) . '/public/inc';
if (!is_dir($argv[1]) && !mkdir($argv[1], 0700, true)) { fwrite(STDERR, "The folder could not be made.\n"); exit(2); }
$GLOBALS['CMS_PRIVATE_DIR'] = realpath($argv[1]);
require $inc . '/speech_files.php';
for ($round = 1; $round <= 12; $round++) {
    $r = speech_install_step(120);
    foreach ($r['downloaded'] as $name) echo "downloaded and checked: $name\n";
    if ($r['ready']) { echo 'READY: ' . $r['total'] . ' files, ' . speech_size_words((int)$r['bytes']) . ', in ' . speech_dir() . "\n"; exit(0); }
    if ($r['error'] !== null) { fwrite(STDERR, $r['error'] . "\n"); if ($round >= 3) exit(1); sleep(5); }
}
fwrite(STDERR, "The speech files were not all downloaded.\n");
exit(1);
