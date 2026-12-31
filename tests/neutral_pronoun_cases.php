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
    . ' elseif (str_contains($s, "[DISABILITY]")) $t = "[DISABILITY]$who has low vision.[/DISABILITY][TECH]Screen Reader[/TECH][HARDWARE]$who uses $whose phone.[/HARDWARE][SOFTWARE]VoiceOver[/SOFTWARE][SUMMARY]$who reads with VoiceOver.[/SUMMARY][INSTRUMENTS]None[/INSTRUMENTS]";'
    . ' elseif (str_contains($s, "{\"items\":[")) { $u = json_decode((string)($b["messages"][0]["content"] ?? ""), true); $t = json_encode(["items" => [["type" => "fact", "text" => "$who practised on $whose phone.", "sources" => [is_array($u) ? (string)array_key_first($u) : "N0"]]]]); }'
    . ' elseif (str_contains($s, "Title: <a short title")) $t = "Title: Rotor practice\nInstructions:\n1. $who practises on $whose phone.\nMinutes: 10\nDue in days: 7";'
    . ' elseif (str_contains($s, "Lesson: <short lesson title>")) $t = "Lesson: Start\nObjectives:\n- $who opens $whose laptop.\nSteps to complete the task:\n1. Press Insert.\nHow you know it\'s done:\n- The laptop speaks.";'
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

    // 4.49.0 (the 2026-12-31 audit, item 24): the drafts that were left. Suggested goals, device recommendations, the
    // case briefing, AT field drafts, the homework draft and the curriculum plan are called as the pages and the apps
    // call them; the progress review and the intake draft are drafted on their own pages.
    $adminNP = $db->query('SELECT role, group_id FROM users WHERE id = 1')->fetch();
    $db->exec("UPDATE users SET role = 'admin', group_id = NULL WHERE id = 1");
    $db->exec("INSERT INTO clients (name, assigned_to, status) VALUES ('Corvina Testwell', 1, 'Active')"); $c449NP = (int)$db->lastInsertId();
    $db->exec("INSERT INTO training_tracks (client_id, title, auth_number, funding_agency, hourly_rate, status) VALUES ($c449NP, 'NP449 screen reader track', 'NP449', 'State VR', 50, 'Active')"); $t449NP = (int)$db->lastInsertId();
    $db->exec("INSERT INTO smart_goals (track_id, specific_goal, measurable_metric, status, progress_pct) VALUES ($t449NP, 'Read a web page by headings', 'Synthetic measure', 'In Progress', 40)");
    $db->exec("INSERT INTO client_notes (client_id, track_id, note_type, note_format, subject, body, author_id) VALUES ($c449NP, $t449NP, 'Case Note', 'free', 'NP449 session', 'Synthetic: practised the rotor on the phone.', 1)"); $n449NP = (int)$db->lastInsertId();
    $incNP = var_export($root . '/public/inc', true);
    $more449NP = '$GLOBALS["CURRENT_PERMS"] = array_keys(PERMISSION_KEYS); $GLOBALS["CURRENT_SCOPED"] = false;'
        . ' foreach (["workflows", "at_ai", "curriculum_ai", "risk_ai"] as $f) require_once ' . $incNP . ' . "/$f.php";'
        . ' $c = db()->query("SELECT * FROM clients WHERE id = ' . $c449NP . '")->fetch(); $o = [];'
        . ' $o["goals"] = assessment_goals_ai(["primary_disability" => "Low vision", "primary_tech" => "Screen Reader", "hardware_details" => "", "software_version" => "", "summary" => "Synthetic summary"], $c, 1);'
        . ' $o["recommend"] = recommend_ai($c, "Disability: low vision", 1);'
        . ' $o["briefing"] = workflow_briefing(' . $c449NP . ', 1);'
        . ' $o["at"] = at_ai_draft("homework", "instructions", ["track_id" => "' . $t449NP . '", "instructions" => "Synthetic practice"], 1, "Use short steps");'
        . ' $o["homework"] = homework_draft_from_note(db()->query("SELECT * FROM client_notes WHERE id = ' . $n449NP . '")->fetch(), db()->query("SELECT * FROM training_tracks WHERE id = ' . $t449NP . '")->fetch(), 1);'
        . ' $o["curriculum"] = curriculum_ai_draft("JAWS", "Beginner", "", 1);'
        . ' $o["risk_system"] = risk_ai_system(); $o["curriculum_rule"] = curriculum_ai_neutral_rule();'
        . ' echo json_encode($o);';
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'ai-%'");
    $g = $runNP($more449NP);
    $cleanNP = 'The client practised on the client\'s phone.';
    $docNP = fn(array $r): int => count(array_filter($r['prompts'], fn($s) => str_contains($s, ai_neutral_doc_rule())));
    check($g['goals']['ok'] === true && $g['goals']['text'] === $cleanNP && $g['goals']['gender_warning'] === null
        && $g['recommend']['ok'] === true && $g['recommend']['text'] === $cleanNP && $g['recommend']['gender_warning'] === null
        && $g['briefing']['items'][0]['text'] === $cleanNP && $g['briefing']['warning'] === null
        && $g['at']['ok'] === true && $g['at']['text'] === $cleanNP && $g['at']['warning'] === null
        && $g['homework']['ok'] === true && $g['homework']['title'] === 'Rotor practice' && $g['homework']['instructions'] === '1. The client practises on the client\'s phone.' && $g['homework']['gender_warning'] === null
        && $g['curriculum']['ok'] === true && str_contains($g['curriculum']['text'], '- The client opens the client\'s laptop.') && $g['curriculum']['gender_warning'] === null
        && count($g['prompts']) === 12 && $docNP($g) === 10
        && count(array_filter($g['prompts'], fn($s) => str_contains($s, $g['curriculum_rule']))) === 2
        && count(array_filter($g['prompts'], fn($s) => str_contains($s, 'Your last draft used he, his.'))) === 6
        && count(array_filter($g['prompts'], fn($s) => str_contains($s, 'This is written to the learner, so "you" is right for the learner.'))) === 2,
        '4.49.0: suggested goals, device recommendations, the case briefing, AT field drafts, the homework draft and the curriculum plan are all told never to use he or she, a draft that does is asked for once more, and the draft without them is the one kept');
    check(str_contains($g['curriculum_rule'], 'he, him, his, himself, she, her, hers or herself') && str_contains($g['curriculum_rule'], '"the learner"')
        && str_ends_with($g['risk_system'], ' Where the next rule says to call a person "the client", use that client\'s token.'),
        '4.49.0: a curriculum plan says "the learner" and "the instructor"; the risk flags keep each client\'s token where the rule says "the client"');
    touch($stubbornNP);
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'ai-%'");
    $h = $runNP($more449NP);
    check($h['goals']['gender_warning'] === $docWarnNP && $h['recommend']['gender_warning'] === $docWarnNP && $h['briefing']['warning'] === $docWarnNP && $h['at']['warning'] === $docWarnNP
        && $h['at']['text'] === 'He practised on his phone.' && $h['homework']['ok'] === true && $h['homework']['gender_warning'] === $docWarnNP
        && $h['curriculum']['gender_warning'] === 'The draft still uses he, his: change it to "the learner" or "the instructor" before you create the curriculum.'
        && count($h['prompts']) === 12,
        '4.49.0: when the second draft still says he or his, each of these drafts is kept and says which words to change');
    @unlink($stubbornNP);
    // The pages: the progress review and the intake draft say it with their result; one more try, then clean.
    putenv('CMS_TEST_SESSION_ADD=' . json_encode(['credential_version' => credential_version($db->query('SELECT * FROM users WHERE id=1')->fetch())]));
    $pageNP = function (string $name, array $query, array $post) use ($renderPage, $logNP): array {
        @unlink($logNP);
        $res = $renderPage($name, $query, $post);
        if ($res[2] !== '') throw new RuntimeException("$name.php wrote to stderr: " . $res[2]);
        return [$res[1], is_file($logNP) ? array_map(fn($l) => json_decode($l, true), file($logNP, FILE_IGNORE_NEW_LINES)) : []];
    };
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'ai-%'");
    [$htmlNP, $sentNP] = $pageNP('progress_review', ['client' => (string)$c449NP], ['generate' => '1']);
    check(str_contains($htmlNP, 'The client practised on the client') && !str_contains($htmlNP, 'He practised') && str_contains($htmlNP, 'Review drafted — apply any progress updates below.') && !str_contains($htmlNP, 'still uses')
        && count($sentNP) === 2 && str_contains($sentNP[0], ai_neutral_doc_rule()) && str_contains($sentNP[1], 'Your last draft used he, his.'),
        '4.49.0: the progress review is told never to use he or she and is asked for once more when it does');
    [$htmlNP, $sentNP] = $pageNP('intake', ['client' => (string)$c449NP], ['generate' => '1', 'goals' => 'Read mail', 'limitations' => 'Low vision', 'tried' => 'A phone', 'context' => 'Office work']);
    check(str_contains($htmlNP, 'The client reads with VoiceOver.') && !str_contains($htmlNP, 'still uses') && count($sentNP) === 2 && str_contains($sentNP[0], ai_neutral_doc_rule()),
        '4.49.0: the intake draft is told never to use he or she and is asked for once more when it does');
    touch($stubbornNP);
    [$htmlNP] = $pageNP('progress_review', ['client' => (string)$c449NP], ['generate' => '1']);
    [$html2NP] = $pageNP('intake', ['client' => (string)$c449NP], ['generate' => '1', 'goals' => 'Read mail', 'limitations' => 'Low vision', 'tried' => 'A phone', 'context' => 'Office work']);
    check(substr_count($htmlNP, 'Review drafted — apply any progress updates below. ' . h($docWarnNP)) === 1 && substr_count($html2NP, h($docWarnNP)) === 1,
        '4.49.0: a progress review or intake draft that still says he or his says so once, with its result');
    @unlink($stubbornNP);
    // The other pages and the apps' replies carry the same warning (their drafts are checked above).
    $srcNP = fn(string $f): string => (string)file_get_contents($root . '/public/' . $f);
    $apiNP = $srcNP('api.php');
    check(str_contains($srcNP('client.php'), "flash('Goal suggestions drafted — copy any you want into a training track.' . (!empty(\$res['gender_warning']) ? ' ' . \$res['gender_warning'] : ''))")
        && str_contains($srcNP('recommend.php'), "create a device request for any you want to pursue.' . (!empty(\$res['gender_warning'])")
        && str_contains($srcNP('risk.php'), "ai_run_neutral('risk', risk_ai_system()") && str_contains($srcNP('risk.php'), "(AI triage)\".' . (!empty(\$res['gender_warning'])")
        && str_contains($srcNP('ask.php'), "ai_run_neutral('ask',") && str_contains($srcNP('ask.php'), "under the heading \"Answer\".' . (!empty(\$res['gender_warning'])")
        && str_contains($srcNP('curriculum_ai.php'), 'curriculum_ai_draft((string)$tech, $level, (string)$focus, (int)$user[\'id\'])') && str_contains($srcNP('curriculum_ai.php'), "and create it.' . (!empty(\$res['gender_warning'])")
        && str_contains($srcNP('track.php'), "'warning' => \$d['gender_warning'] ?? null") && str_contains($srcNP('workflows.php'), "<?=h(\$briefing['warning'])?>")
        && str_contains($srcNP('assets/at-ai.js'), "(typeof result.warning === 'string' && result.warning !== '' ? ' ' + result.warning : '')"),
        '4.49.0: suggested goals, recommendations, risk flags, caseload answers, the curriculum plan, the homework draft, the briefing and AT field drafts each show the warning with their result on the website');
    check(substr_count($apiNP, "ai_run('") === 1 && str_contains($apiNP, "ai_run('kb',")
        && str_contains($apiNP, "ai_run_neutral('intake',") && str_contains($apiNP, "ai_run_neutral('progress', progress_ai_system()") && str_contains($apiNP, "ai_run_neutral('risk', risk_ai_system()") && str_contains($apiNP, "ai_run_neutral('ask',")
        && str_contains($apiNP, 'curriculum_ai_draft($tech, $curLevel, $curFocus, $userId)')
        && substr_count($apiNP, "'warning' => \$res['gender_warning'] ?? null") >= 9,
        '4.49.0: the apps\' intake, progress review, risk flags, caseload answer, curriculum, suggested goals and recommendations replies are drafted under the same rule and carry "warning"; only the knowledge base answer, which is not about a client, is left');
    $db->exec("DELETE FROM client_notes WHERE client_id = $c449NP"); $db->exec("DELETE FROM smart_goals WHERE track_id = $t449NP");
    $db->exec("DELETE FROM training_tracks WHERE id = $t449NP"); $db->exec("DELETE FROM clients WHERE id = $c449NP");
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$adminNP['role'], $adminNP['group_id']]);
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'ai-%'");
    putenv('CMS_TEST_SESSION_ADD');
} finally {
    file_put_contents($tmp . '/core.php', $coreNP);
    foreach (['np_page.php', 'aiNP.php', 'np.log', 'np_prompts.log', 'np_stubborn'] as $f) @unlink($tmp . '/' . $f);
    $db->exec('DELETE FROM settings');
    $restoreNP = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settingsNP as $name => $value) $restoreNP->execute([$name, $value]);
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settingsNP && file_get_contents($tmp . '/core.php') === $coreNP, 'Neutral pronouns: every setting and the temporary core are as they were before this file');
