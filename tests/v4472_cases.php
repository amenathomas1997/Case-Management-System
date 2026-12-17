<?php
// Included by full_schema.php after v447_cases.php, against its synthetic database only: 4.47.2, the
// AI's empty and cut-off replies of 2026-12-17. The provider is never called: its transport is
// substituted, here by one that answers as Anthropic's API does (the other files' stand-ins use the
// OpenAI shape). Every setting and the temporary core are put back at the end.
$settings4472 = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$core4472 = file_get_contents($tmp . '/core.php');
$aiSource4472 = file_get_contents($root . '/public/inc/ai.php');
$aiStart4472 = strpos($aiSource4472, 'function ai_http('); $aiEnd4472 = $aiStart4472 === false ? false : strpos($aiSource4472, "/**\n * Send a system", $aiStart4472);
if ($aiStart4472 === false || $aiEnd4472 === false) throw new RuntimeException('Test harness: could not locate ai_http() in inc/ai.php. Refusing to continue: the real network transport would be used.');
try {
// Claude 5 models reason first, inside max_tokens: short answers came back empty.
$ask4472 = fn(string $model, int $room): array => ai_anthropic_request($model, 'System', 'Prompt', $room);
$new4472 = $ask4472('claude-sonnet-5', 1400);
check($new4472 === ['model' => 'claude-sonnet-5', 'max_tokens' => 1400 + AI_REASONING_TOKENS, 'system' => 'System', 'messages' => [['role' => 'user', 'content' => 'Prompt']], 'output_config' => ['effort' => 'low']]
    && $ask4472('claude-opus-5-5', 700)['max_tokens'] === 700 + AI_REASONING_TOKENS && $ask4472('anthropic.claude-haiku-5-5', 700)['output_config'] === ['effort' => 'low'],
    'AI: a Claude 5 model gets room to reason on top of the room for its answer, and is asked to keep the reasoning short');
foreach (['claude-sonnet-4-5', 'claude-haiku-4-5', 'claude-opus-4-8', 'claude-3-5-sonnet-latest', 'claude-sonnet-50'] as $old4472)
    if ($ask4472($old4472, 1400) !== ['model' => $old4472, 'max_tokens' => 1400, 'system' => 'System', 'messages' => [['role' => 'user', 'content' => 'Prompt']]]) throw new RuntimeException("$old4472: the request changed, though this model does not reason unasked.");
// A stand-in that behaves as the live service did: 2,500 tokens of reasoning before the first word.
$thinks4472 = 'function ai_http(string $url,array $headers,string $body): array { $b = json_decode($body, true); $left = $b["max_tokens"] - 2500;'
    . ' $c = [["type"=>"thinking","thinking"=>"","signature"=>"x"]]; if ($left > 0) $c[] = ["type"=>"text","text"=>"Room " . $left];'
    . ' return [200,["content"=>$c,"stop_reason"=>$left > 600 ? "end_turn" : "max_tokens"],""]; }' . "\n\n";
file_put_contents($tmp . '/ai4472t.php', substr($aiSource4472, 0, $aiStart4472) . $thinks4472 . substr($aiSource4472, $aiEnd4472));
file_put_contents($tmp . '/core.php', swap_required(var_export($root . '/public/inc', true) . " . '/ai.php'", var_export($tmp . '/ai4472t.php', true), $core4472, 'the temporary core.php (AI transport stub)'));
foreach (['ai_enabled' => '1', 'ai_api_key' => $secrets['ai'], 'ai_provider' => 'anthropic', 'ai_base_url' => '', 'ai_model' => ''] as $k => $v)
    $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$k, $v]);
file_put_contents($tmp . '/v4472_think.php', '<?php require ' . var_export($tmp . '/bootstrap.php', true) . '; $o = []; foreach ([700, 1400, 2400, 4096] as $n) $o[$n] = ai_generate("System", "Prompt", $n); $o["empty"] = ai_done("", true); echo json_encode($o);');
$p4472t = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=' . $tmp . '/ai4472.log', __DIR__ . '/full_schema.php', 'page', $tmp . '/v4472_think.php', '[]'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$out4472 = stream_get_contents($pipes[1]); $err4472 = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p4472t);
$d4472 = json_decode($out4472, true);
if (!is_array($d4472)) throw new RuntimeException('AI reasoning check: ' . $err4472 . $out4472);
$whole4472 = array_filter([700, 1400, 2400, 4096], fn($n) => $d4472[$n]['ok'] === true && $d4472[$n]['truncated'] === false && $d4472[$n]['text'] === 'Room ' . ($n + AI_REASONING_TOKENS - 2500));
check(count($whole4472) === 4, 'AI: from a model that reasons first, the voice assistant, a progress review, a briefing and a long translation each get a whole answer');
check($d4472['empty']['ok'] === false && str_starts_with($d4472['empty']['error'], 'The AI service ran out of room before it wrote an answer.'),
    'AI: a reply with no text because the limit was reached says so, not just that it was empty');
} finally {
    file_put_contents($tmp . '/core.php', $core4472);
    foreach (['v4472_think.php', 'ai4472t.php', 'ai4472.log'] as $f) @unlink($tmp . '/' . $f);
    $db->exec('DELETE FROM settings');
    $restore4472 = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings4472 as $name => $value) $restore4472->execute([$name, $value]);
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings4472 && file_get_contents($tmp . '/core.php') === $core4472, 'v4.47.2: every setting and the temporary core are as they were before this file');
