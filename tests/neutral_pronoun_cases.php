<?php
// Included by full_schema.php after v448_cases.php, against its synthetic database only: case notes, reports and
// letters the AI drafts never call anyone he or she (owner, 2026-12-29). The provider is never called: its transport is
// substituted by one that answers as Anthropic's API does, uses he and his until it is told which words
// it used, and records every instruction it was given. Every setting and the temporary core are put back.
$settingsNP = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$coreNP = file_get_contents($tmp . '/core.php');
$aiSourceNP = file_get_contents($root . '/public/inc/ai.php');
$aiStartNP = strpos($aiSourceNP, 'function ai_http('); $aiEndNP = $aiStartNP === false ? false : strpos($aiSourceNP, "/**\n * Send a system", $aiStartNP);
if ($aiStartNP === false || $aiEndNP === false) throw new RuntimeException('Test harness: could not locate ai_http() in inc/ai.php. Refusing to continue: the real network transport would be used.');

// The words found, and the words that are not pronouns.
check(ai_gendered_words('He showed her his phone; she’s learning. HIMSELF and Herself, hers.') === ['he', 'her', 'his', 'she', 'himself', 'herself', 'hers']
    && ai_gendered_words('The client and the clinician used the Hershey helper, then the shelf, theme, whisper and Hemingway; the client\'s mother helped.') === [],
    'Case notes: he, him, his, she, her, hers and the -self words are found in any case, and words that only contain them are not');
check(str_contains(ai_neutral_rule(), '"the client"') && str_contains(ai_neutral_rule(), '"the clinician"') && str_contains(ai_neutral_rule(), 'he, him, his, himself, she, her, hers or herself'),
    'Case notes: the AI is told to say "the client" and "the clinician" and never he, him, his, himself, she, her, hers or herself');

$logNP = $tmp . '/np_prompts.log'; $stubbornNP = $tmp . '/np_stubborn';
$stubNP = 'function ai_http(string $url,array $headers,string $body): array { $b = json_decode($body, true); $s = (string)$b["system"];'
    . ' file_put_contents(' . var_export($logNP, true) . ', json_encode($s) . "\n", FILE_APPEND);'
    . ' $clean = str_contains($s, "Your last draft used") && !file_exists(' . var_export($stubbornNP, true) . ');'
    . ' $who = $clean ? "The client" : "He"; $whose = $clean ? "the client\'s" : "his";'
    . ' if (str_contains($s, "\"sections\"")) $t = json_encode(["sections" => ["$who practised VoiceOver gestures on $whose phone.", "The clinician demonstrated the rotor.", "$who used the rotor without help.", "Practise daily."], "questions" => ["Which phone model?"], "homework" => []]);'
    . ' elseif (str_contains($s, "[S1]")) $t = "[S1]$who practised on $whose phone.[/S1][S2]The clinician demonstrated.[/S2][S3]Done.[/S3][S4]Practise.[/S4]";'
    . ' elseif (str_contains($s, "BARRIERS:")) $t = "BARRIERS:\\n- $who missed $whose sessions.\\nRECOMMENDATIONS:\\n- $who keeps practising.";'
    . ' elseif (str_contains($s, "[BACKGROUND]")) $t = "[BACKGROUND]$who uses $whose phone.[/BACKGROUND][FINDINGS]$who reads with VoiceOver.[/FINDINGS][RECOMMENDATIONS]A braille display.[/RECOMMENDATIONS][JUSTIFICATION]$who needs it for work.[/JUSTIFICATION]";'
    . ' else $t = "$who practised on $whose phone.";'
    . ' return [200,["content"=>[["type"=>"text","text"=>$t]],"stop_reason"=>"end_turn"],""]; }' . "\n\n";
try {
    file_put_contents($tmp . '/aiNP.php', substr($aiSourceNP, 0, $aiStartNP) . $stubNP . substr($aiSourceNP, $aiEndNP));
    file_put_contents($tmp . '/core.php', swap_required(var_export($root . '/public/inc', true) . " . '/ai.php'", var_export($tmp . '/aiNP.php', true), $coreNP, 'the temporary core.php (AI transport stub)'));
    foreach (['ai_enabled' => '1', 'ai_api_key' => $secrets['ai'], 'ai_provider' => 'anthropic', 'ai_base_url' => '', 'ai_model' => 'claude-opus-5-5'] as $k => $v)
        $db->prepare('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$k, $v]);
    $uidNP = (int)$db->query('SELECT MIN(id) FROM users')->fetchColumn();
    $runNP = function (string $code) use ($tmp, $logNP): array {
        @unlink($logNP);
        file_put_contents($tmp . '/np_page.php', '<?php require ' . var_export($tmp . '/bootstrap.php', true) . '; ' . $code);
        $p = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=' . $tmp . '/np.log', __DIR__ . '/full_schema.php', 'page', $tmp . '/np_page.php', '[]'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
        $d = json_decode($out, true);
        if (!is_array($d)) throw new RuntimeException('Neutral pronoun check: ' . $err . $out);
        $d['prompts'] = is_file($logNP) ? array_map(fn($l) => json_decode($l, true), file($logNP, FILE_IGNORE_NEW_LINES)) : [];
        return $d;
    };
    $client = "['id' => 0, 'first_name' => 'Testa', 'last_name' => 'Madeup']";

    // The structured note generator (also the recording's note): asked once more, then clean.
    $a = $runNP('echo json_encode(ai_generate_case_note("pt practiced vo gestures on his phone, I showed rotor", "BIRP", ' . $client . ', ' . $uidNP . '));');
    check($a['ok'] === true && $a['sections'][0] === 'The client practised VoiceOver gestures on the client\'s phone.' && $a['sections'][2] === 'The client used the rotor without help.'
        && $a['questions'] === ['Which phone model?'] && count($a['prompts']) === 2
        && str_contains($a['prompts'][0], ai_neutral_rule()) && str_contains($a['prompts'][1], 'Your last draft used he, his. This draft must use none of them.'),
        'Case notes: a structured note that says he or his is asked for once more, naming the words, and the note without them is the one shown');

    // A model that keeps using them: the note is kept and staff are told first among the questions.
    touch($stubbornNP);
    $b = $runNP('echo json_encode(ai_generate_case_note("notes", "SOAP", ' . $client . ', ' . $uidNP . '));');
    check($b['ok'] === true && $b['sections'][0] === 'He practised VoiceOver gestures on his phone.' && count($b['prompts']) === 2
        && $b['questions'] === ['The draft still uses he, his: change it to "the client" or "the clinician" before saving.', 'Which phone model?'],
        'Case notes: when the second draft still says he or his, the note is kept and the first question tells staff which words to change');

    // Format with AI and the note clean-up say it in their message; the condensed parts of a recording get the rule.
    $c = $runNP('$f = note_format_ai("PAIP", "notes", ["", "", "", ""], ' . $client . ', ' . $uidNP . '); $r = ai_run_neutral("draft", ai_system_base(), "notes", 500, ' . $client . ', ' . $uidNP . ');'
        . ' $p = function_exists("recording_condense_part") ? recording_condense_part("he said hello", 1, 1, ' . $client . ', ' . $uidNP . ') : null; echo json_encode(["format" => $f, "cleanup" => $r, "part" => $p]);');
    check($c['format']['ok'] === true && str_ends_with($c['format']['message'], ' The draft still uses he, his: change it to "the client" or "the clinician" before saving.')
        && $c['cleanup']['gendered'] === ['he', 'his'] && $c['cleanup']['gender_warning'] === ai_gendered_warning(['he', 'his'])
        && $c['part'] !== null && count(array_filter($c['prompts'], fn($s) => str_contains($s, ai_neutral_rule()))) === count($c['prompts']) && count($c['prompts']) === 5,
        'Case notes: Format with AI, the note clean-up and the condensed parts of a long recording are all told never to use he or she, and a draft that still does says so');
    @unlink($stubbornNP);
    $d = $runNP('echo json_encode(ai_run_neutral("draft", ai_system_base(), "notes", 500, ' . $client . ', ' . $uidNP . '));');
    check($d['ok'] === true && $d['text'] === 'The client practised on the client\'s phone.' && $d['gendered'] === [] && $d['gender_warning'] === null,
        'Case notes: a clean second draft carries no warning');

    // Reports and letters (owner, 2026-12-29): the same rule, worded for documents, and the same second try.
    check(str_contains(ai_neutral_doc_rule(), '"the client"') && str_contains(ai_neutral_doc_rule(), '"the clinician"') && str_contains(ai_neutral_doc_rule(), '[CLIENT]')
        && str_contains(ai_neutral_doc_rule(), '"you" is right') && str_contains(ai_neutral_doc_rule(), 'he, him, his, himself, she, her, hers or herself'),
        'Reports and letters: the AI is told never to use he or she, to say "the client" and "the clinician" or keep the [CLIENT] tag, and to say "you" in a letter to the client');
    $cidNP = (int)$db->query('SELECT MIN(id) FROM clients')->fetchColumn();
    $aidNP = (int)$db->query('SELECT MIN(id) FROM tech_assessments')->fetchColumn();
    $docsNP = '$c = db()->query("SELECT * FROM clients WHERE id = ' . $cidNP . '")->fetch(); $o = [];'
        . ' $o["cover"] = report_ai_cover_note("Client: [CLIENT]", $c, ' . $uidNP . ', false);'
        . ' $o["sections"] = report_ai_sections("Client: [CLIENT]", $c, ' . $uidNP . ', true);'
        . ' $o["narrative"] = report_ai_narrative("annual outcome report", "Clients served: 4", ' . $uidNP . ');'
        . ' $o["worksite"] = worksite_ai_recommendations(["job_title" => "Clerk", "job_tasks" => "Typing", "barriers" => "Small print"], $c, ' . $uidNP . ');'
        . ' $o["justification"] = device_justification_ai($c, "Braille display", "", "", ' . $uidNP . ');'
        . ' $o["summary"] = case_summary_ai($c, "Tracks: one", ' . $uidNP . ');'
        . ' $o["letter"] = letter_ai_draft(' . $cidNP . ', "welcome", ' . $uidNP . ');'
        . ' $o["amendment"] = amendment_ai_draft(["client" => "Testa Madeup", "counselor_name" => "Pat Example", "counselor_email" => "pat@example.test"], "Hours used: 9", "Sam Sample", ' . $uidNP . ');'
        . ($aidNP ? ' $o["eval"] = eval_ai_draft(eval_load(' . $aidNP . '), [], ' . $uidNP . ');' : '')
        . ' echo json_encode($o);';
    $e = $runNP($docsNP);
    $nDocsNP = $aidNP ? 9 : 8;
    check($e['cover']['ok'] === true && $e['cover']['text'] === 'The client practised on the client\'s phone.' && $e['cover']['gender_warning'] === null
        && $e['sections']['barriers'] === 'The client missed the client\'s sessions.' && $e['sections']['recommendations'] === 'The client keeps practising.'
        && $e['narrative']['text'] === 'The client practised on the client\'s phone.' && $e['worksite']['text'] === 'The client practised on the client\'s phone.'
        && $e['justification']['text'] === 'The client practised on the client\'s phone.' && $e['summary']['text'] === 'The client practised on the client\'s phone.'
        && $e['letter']['text'] === 'The client practised on the client\'s phone.' && $e['amendment']['text'] === 'The client practised on the client\'s phone.'
        && (!$aidNP || ($e['eval']['ok'] === true && in_array('The client uses the client\'s phone.', $e['eval']['sections'], true) && !str_contains($e['eval']['message'], 'still uses')))
        && count($e['prompts']) === 2 * $nDocsNP
        && count(array_filter($e['prompts'], fn($s) => str_contains($s, ai_neutral_doc_rule()))) === 2 * $nDocsNP
        && count(array_filter($e['prompts'], fn($s) => str_contains($s, 'Your last draft used he, his.'))) === $nDocsNP,
        'Reports and letters: cover notes, barriers and recommendations, report narratives, worksite recommendations, the device justification, the case summary, letters, the amendment request' . ($aidNP ? ' and the AT evaluation report' : '') . ' are all told never to use he or she, a draft that does is asked for once more, and the draft without them is the one kept');
    touch($stubbornNP);
    $f = $runNP($docsNP);
    $docWarnNP = 'The draft still uses he, his: change it to the client\'s name, "the client" or "the clinician" before you use it.';
    check($f['letter']['ok'] === true && $f['letter']['gender_warning'] === $docWarnNP && $f['sections']['gender_warning'] === $docWarnNP
        && $f['cover']['gender_warning'] === $docWarnNP && $f['amendment']['gender_warning'] === $docWarnNP && $f['summary']['gender_warning'] === $docWarnNP
        && $f['justification']['gender_warning'] === $docWarnNP && $f['worksite']['gender_warning'] === $docWarnNP && $f['narrative']['gender_warning'] === $docWarnNP
        && (!$aidNP || str_ends_with($f['eval']['message'], ' ' . $docWarnNP)),
        'Reports and letters: when the second draft still says he or his, the draft is kept and staff are told which words to change to the client\'s name, "the client" or "the clinician"');
    @unlink($stubbornNP);
} finally {
    file_put_contents($tmp . '/core.php', $coreNP);
    foreach (['np_page.php', 'aiNP.php', 'np.log', 'np_prompts.log', 'np_stubborn'] as $f) @unlink($tmp . '/' . $f);
    $db->exec('DELETE FROM settings');
    $restoreNP = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settingsNP as $name => $value) $restoreNP->execute([$name, $value]);
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settingsNP && file_get_contents($tmp . '/core.php') === $coreNP, 'Neutral pronouns: every setting and the temporary core are as they were before this file');
