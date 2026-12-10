<?php
// Included by full_schema.php after v445_quiz_cases.php, against its synthetic database only:
// 4.45.0, practice quizzes as the client meets them (portal.php, portal_quiz.php) and what
// their answers leave for staff (results, timeline, progress report, export, the text notice).
// Every portal request runs as an anonymous visitor holding only a portal link. Uses the
// made-up people, the quizzes and the helpers of v445_quiz_cases.php, and puts back every
// setting, the administrator's account and the temporary core at the end.
try {
$cleanP445q = fn(int $code, string $err): bool => $code === 0 && !preg_match('/Fatal error|Warning|Notice|Uncaught|Deprecated/', $err);
// A portal page; the session file a POST leaves (its flash) is returned fourth.
$portal445q = function (string $page, array $query, ?array $post = null, array $session = []) use ($anon, $tmp, $cleanP445q): array {
    foreach (glob($tmp . '/sess_*') ?: [] as $f) @unlink($f);
    $res = $anon($page, $query, $post, $session);
    if (!$cleanP445q($res[0], $res[2])) throw new RuntimeException("$page.php as a portal visitor: " . $res[2]);
    $res[3] = implode('', array_map(fn($f) => (string)file_get_contents($f), glob($tmp . '/sess_*') ?: []));
    return $res;
};
$attempts445q = fn(int $quiz): array => $db->query("SELECT id, answers, score, total, submitted_at FROM client_quiz_attempts WHERE quiz_id = $quiz ORDER BY id")->fetchAll();
$db->exec("DELETE FROM login_attempts WHERE email LIKE 'portal-quiz-%' OR email LIKE 'portal-cap-%'");
// The other client has a portal link of their own, and an assigned quiz of their own.
$db->prepare('INSERT INTO portal_tokens (client_id, token, expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 30 DAY))')->execute([$cB445q, $tokB445q = bin2hex(random_bytes(24))]);
$db->exec("UPDATE client_quizzes SET status = 'Assigned', assigned_at = NOW(), reviewed_by = 1, reviewed_at = NOW() WHERE id = $other445q");
$otherQ445q = (int)$one445q("SELECT id FROM client_quiz_questions WHERE quiz_id = $other445q");
$hq445q = array_map('intval', $db->query("SELECT id FROM client_quiz_questions WHERE quiz_id = $hand445q ORDER BY sort")->fetchAll(PDO::FETCH_COLUMN));
$f1 = 'q_' . $hq445q[0]; $f2 = 'q_' . $hq445q[1];

/* ---- P1: what the portal lists ---- */
[$code, $out] = $portal445q('portal', ['t' => $tokA445q]);
check(str_contains($out, '<h3 id="quiz-h">Practice quizzes</h3>')
    && str_contains($out, 'href="portal_quiz.php?t=' . $tokA445q . '&amp;quiz=' . $hand445q . '&amp;lang=en"><span>Practice quiz: <span lang="en">V445Q headings quiz</span></span></a>')
    && str_contains($out, '2 questions') && str_contains($out, 'Not started yet.') && str_contains($out, 'V445Q app quiz, edited'),
    'P1: the portal lists each assigned quiz under Practice quizzes as a link named with the quiz, with how many questions it has and that it is not started');
check(!str_contains($out, 'V445Q AI tables quiz') && !str_contains($out, 'V445Q AI notes quiz') && !str_contains($out, 'quiz=' . $ai445q . '&') && !str_contains($out, 'OTHER-CASELOAD') && !str_contains($out, 'XPLAIN'),
    'P1: a draft (an AI draft included) is not in the portal, nor is another client\'s quiz, nor any explanation');

/* ---- P2: the questions page holds no right answer ---- */
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q]);
$pTitle445q = 'Practice quiz: V445Q headings quiz';
check(str_contains($out, '<title lang="en">' . $pTitle445q . ' — ') && str_contains($out, '<h1>Practice quiz: <span lang="en">V445Q headings quiz</span></h1>')
    && substr_count($out, '<fieldset') === 2 && str_contains($out, '<legend><h2 class="legend-h">Question 1 of 2</h2> <span class="hint">(required)</span> <span lang="en">Which key moves to the next heading?</span></legend>')
    && substr_count($out, 'type="radio"') === 5 && str_contains($out, '<input type="radio" id="q-' . $hq445q[0] . '-1" name="' . $f1 . '" value="1"> <span lang="en">H</span>')
    && str_contains($out, 'There is no time limit.') && str_contains($out, 'This quiz has 2 questions.') && str_contains($out, 'Back to My training'),
    'P2: the quiz page has the link\'s words as its title and heading, one group per question with its number and “required” in the legend, plain radio buttons, and says there is no time limit');
check(!str_contains($out, 'XPLAIN') && !str_contains($out, 'explanation') && !preg_match('/data-|correct|aria-live|role="(alert|status|timer)"|setTimeout|setInterval|<meta[^>]+refresh/i', $main445q($out))
    && !str_contains($main445q($out), 'checked'),
    'P2: before checking, the page has no explanation, no marker of the right answer, no live region and no timer, and no answer is pre-selected');
check(substr_count($out, ' role="radiogroup" aria-required="true"') === 2 && (bool)preg_match('~<fieldset id="q-' . $hq445q[0] . '" role="radiogroup" aria-required="true"\s*>~', $out)
    && !str_contains($main445q($out), 'aria-invalid') && !str_contains($main445q($out), 'aria-describedby'),
    'P2: each question is a radio group marked required, as the site\'s other radio groups are, and nothing is marked invalid or described before a check');
check(strpos($out, 'name="save_later"') < strpos($out, 'name="check"') && str_contains($out, '>Save and finish later</button>') && str_contains($out, '>Check my answers</button>') && str_contains($out, 'name="csrf"'),
    'P2: Save and finish later comes first (so Enter never checks the answers by accident), then Check my answers; the form carries the portal\'s form check');
// Proof, not inspection: two quizzes that differ only in which answer is right and in the
// explanation give byte-identical pages before checking (ids and titles aside).
$twin445q = [];
foreach ([1, 3] as $i => $right) {
    $db->prepare("INSERT INTO client_quizzes (track_id, title, status, assigned_at, reviewed_by, reviewed_at, created_by) VALUES (?, 'V445Q twin', 'Assigned', '2026-11-01 10:00:00', 1, '2026-11-01 10:00:00', 1)")->execute([$tA2445q]);
    $twin445q[$i] = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO client_quiz_questions (quiz_id, sort, prompt, options, correct, explanation, reviewed) VALUES (?, 1, 'Which twin answer?', '[\"Alpha\",\"Beta\",\"Gamma\"]', ?, ?, 1)")
        ->execute([$twin445q[$i], $right, $right === 1 ? 'XPLAIN-TWIN-A because alpha.' : 'XPLAIN-TWIN-C: a much longer reason why gamma is the right one.']);
}
$norm445q = function (string $html, int $quiz) use ($db): string {
    $qid = (int)$db->query("SELECT id FROM client_quiz_questions WHERE quiz_id = $quiz")->fetchColumn();
    $html = (string)preg_replace('/name="csrf" value="[^"]*"/', 'name="csrf" value=""', $html);
    return str_replace(["quiz=$quiz", "q-$qid", "q_$qid"], ['quiz=N', 'q-N', 'q_N'], $html);
};
[, $twinA] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$twin445q[0]]);
[, $twinC] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$twin445q[1]]);
check(str_contains($twinA, 'Which twin answer?') && $norm445q($twinA, $twin445q[0]) === $norm445q($twinC, $twin445q[1]),
    'P2: two quizzes that differ only in the right answer and the explanation give exactly the same page before checking');
$db->exec('DELETE FROM client_quizzes WHERE id IN (' . implode(',', $twin445q) . ')');

/* ---- P3: only this client's own assigned quizzes; ids that can be guessed leak nothing ---- */
$gone445q = function (string $html): string { return (string)preg_replace(['/quiz=-?\d+/', '/name="csrf" value="[^"]*"/'], ['quiz=N', ''], $html); };
[, $none] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => '999999']);
check(str_contains($none, '<h1>Quiz not available</h1>') && str_contains($none, 'Back to My training') && !str_contains($none, '<fieldset'), 'P3: a quiz number that does not exist gives a plain Quiz not available page with a way back');
foreach (['another client\'s assigned quiz' => $other445q, 'this client\'s own draft' => $ai445q, 'quiz number 0' => 0, 'a negative number' => -5] as $what => $qid) {
    [, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$qid]);
    check($gone445q($out) === $gone445q($none) && !str_contains($out, 'OTHER-CASELOAD') && !str_contains($out, 'Other caseload question') && !str_contains($out, 'V445Q AI'),
        "P3: $what gives exactly the page a number that does not exist gives");
    [, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$qid, 'results' => '1']);
    check($gone445q(str_replace('&amp;results=1', '', $out)) === $gone445q($none) && str_contains($out, 'Quiz not available'), "P3: and so does its results address ($what)");
}
[, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => ['x' => '1']]);
check(str_contains($out, 'Quiz not available'), 'P3: a quiz number that is not a number is not available either');
// The other client's own link opens their own quiz, so the quiz above is really there.
[, $out] = $portal445q('portal_quiz', ['t' => $tokB445q, 'quiz' => (string)$other445q]);
check(str_contains($out, 'Other caseload question?') && !str_contains($out, 'Quiz not available'), 'P3: that quiz opens for the client it belongs to');
// Answers posted with one client's link to another client's quiz: nothing is stored.
[$code, $out, , $sess] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$other445q], ['q_' . $otherQ445q => '1', 'check' => '1']);
check($attempts445q($other445q) === [] && !str_contains($out, 'Other caseload') && str_contains($sess, 'This quiz is no longer available.'), 'P3: answers sent with one client\'s link to another client\'s quiz are refused and nothing is stored');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokB445q, 'quiz' => (string)$hand445q], [$f1 => '1', $f2 => '1', 'check' => '1']);
check($attempts445q($hand445q) === [], 'P3: and the other way round');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$ai445q], ['q_' . $aiQ445q[0] => '1', 'q_' . $aiQ445q[1] => '1', 'q_' . $aiQ445q[2] => '1', 'check' => '1']);
check($attempts445q($ai445q) === [], 'P3: a draft cannot be answered even by its own client');
// No working link: nothing about any quiz, and nothing stored.
foreach (['a made-up link' => bin2hex(random_bytes(24)), 'a link that is too short' => 'abc123', 'no link' => '', 'an expired link' => $tokA445q] as $what => $tok) {
    // A client has one link: theirs is expired for the last round, and put back after it.
    if ($what === 'an expired link') $db->exec("UPDATE portal_tokens SET expires_at = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE client_id = $cA445q");
    [$code, $out] = $portal445q('portal_quiz', ['t' => $tok, 'quiz' => (string)$hand445q]);
    check(!str_contains($out, 'V445Q') && !str_contains($out, '<fieldset'), "P3: $what shows nothing of the quiz (the visitor is sent to the portal's own link page)");
    [$code, $out] = $portal445q('portal_quiz', ['t' => $tok, 'quiz' => (string)$hand445q], [$f1 => '1', $f2 => '1', 'check' => '1']);
    check($attempts445q($hand445q) === [], "P3: and answers sent with $what are not stored");
}
$db->exec("UPDATE portal_tokens SET expires_at = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE client_id = $cA445q");
[$code, $out] = $portal445q('portal_quiz', ['t' => ['x' => $tokA445q], 'quiz' => (string)$hand445q]);
check(!str_contains($out, 'V445Q'), 'P3: a link that is not text is refused');
$db->exec("UPDATE clients SET archived_at = NOW() WHERE id = $cA445q");
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q]);
check(!str_contains($out, 'V445Q'), 'P3: an archived client\'s link shows nothing, as on the portal');
$db->exec("UPDATE clients SET archived_at = NULL WHERE id = $cA445q");
// The portal's own form check: a form sent without the page's token stores nothing.
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '1', $f2 => '1', 'check' => '1', 'csrf' => 'not-the-token']);
check($attempts445q($hand445q) === [], 'P3: answers sent without the page\'s own form token are not stored');

/* ---- P4: checking with a question unanswered ---- */
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '2', 'check' => '1']);
$rows = $attempts445q($hand445q);
check(count($rows) === 1 && $rows[0]['submitted_at'] === null && json_decode($rows[0]['answers'], true) === [(string)$hq445q[0] => 2], 'P4: checking with a question unanswered checks nothing, and keeps the answers given so far');
check(str_contains($out, '<title lang="en">Error — ' . $pTitle445q) && substr_count($out, 'id="form-error-summary"') === 1 && str_contains($out, 'href="#q-' . $hq445q[1] . '-1"') && str_contains($out, 'Question 2: Choose an answer.')
    && substr_count($out, 'Choose an answer.') === 2 && !str_contains($out, 'id="err-' . $f1 . '"')
    && str_contains($out, 'id="q-' . $hq445q[0] . '-2" name="' . $f1 . '" value="2" checked') && !str_contains($out, 'XPLAIN') && !str_contains($out, 'role="alert"'),
    'P4: the page says Error in its title, has one error summary that links to the unanswered question\'s first radio button, says the message in the summary and at the question only, and keeps the answer already chosen');
// Round 2 (W2-3): the message is tied to the question's group, once, as the site's other radio groups are. On each
// radio button it was read again at every arrow press, and still after an answer was chosen.
check(str_contains($out, '<fieldset id="q-' . $hq445q[1] . '" role="radiogroup" aria-required="true" aria-invalid="true" aria-describedby="err-' . $f2 . '">')
    && (bool)preg_match('~<fieldset id="q-' . $hq445q[1] . '"[^>]*>\s*<legend>.*?</legend>\s*<p class="field-error" id="err-' . $f2 . '">Choose an answer\.</p>~s', $out)
    && substr_count($out, 'aria-invalid="true"') === 1 && substr_count($out, 'aria-describedby="err-' . $f2 . '"') === 1
    && (bool)preg_match('~<fieldset id="q-' . $hq445q[0] . '" role="radiogroup" aria-required="true"\s*>~', $out),
    'P4: the unanswered question\'s group is marked invalid and described by the message, which stands right after the legend; the answered question\'s group is not');
check(!preg_match('/<input type="radio"[^>]*aria-(invalid|describedby)/', $out) && str_contains($out, '<input type="radio" id="q-' . $hq445q[1] . '-1" name="' . $f2 . '" value="1">')
    && substr_count($out, 'type="radio"') === 5,
    'P4: no radio button carries the message or an invalid mark (nothing is said again at each arrow press), and the summary\'s link still lands on the first radio button');
check((bool)preg_match('/id="form-error-summary"[^>]*tabindex="-1"/', $out) || (bool)preg_match('/tabindex="-1"[^>]*id="form-error-summary"/', $out), 'P4: the error summary can take focus');

/* ---- P5: save and finish later ---- */
[$code, $out, , $sess] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '3', 'save_later' => '1']);
$rows = $attempts445q($hand445q);
check(count($rows) === 1 && $rows[0]['submitted_at'] === null && json_decode($rows[0]['answers'], true) === [(string)$hq445q[0] => 3] && str_contains($sess, 'Your answers are saved. You can come back and finish this quiz later.'),
    'P5: Save and finish later keeps the answers in the same unfinished attempt (no second row) and says they are saved');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q]);
check(str_contains($out, 'The answers you saved earlier are marked below.') && str_contains($out, 'id="q-' . $hq445q[0] . '-3" name="' . $f1 . '" value="3" checked') && substr_count($main445q($out), ' checked') === 1,
    'P5: coming back later (a new browser session, only the link) shows the saved answers marked');
[$code, $out] = $portal445q('portal', ['t' => $tokA445q]);
check(str_contains($out, 'You saved answers to finish later.'), 'P5: the portal says the quiz has answers saved to finish later');
[$code, $out] = $portal445q('quiz_edit', ['id' => (string)$hand445q]);   // an anonymous visitor on the staff page
check(!str_contains($out, 'V445Q headings quiz'), 'P5: the staff page shows nothing to a visitor who is not signed in');
[$st, $d] = $req445q('GET', 'quiz', [], ['id' => (string)$hand445q]);
check($d['quiz']['attempts'] === [] && $d['quiz']['in_progress'] === true, 'P5: staff see that answers are in progress, and no attempt yet');
// Answers that are not this quiz's: ignored, never stored.
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '9', $f2 => ['1'], 'q_' . $otherQ445q => '1', 'q_999999' => '2', 'save_later' => '1']);
check(json_decode($attempts445q($hand445q)[0]['answers'], true) === [], 'P5: an answer number the question does not have, a list, and another quiz\'s question are all left out');

/* ---- P6: checking, the results, and taking it again ---- */
$auditSubmit445q = $audits445q('quiz.submit');
$db->exec("DELETE FROM notifications WHERE user_id = 1");
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '1', $f2 => '2', 'check' => '1']);
$rows = $attempts445q($hand445q);
check(count($rows) === 1 && $rows[0]['submitted_at'] !== null && (int)$rows[0]['score'] === 1 && (int)$rows[0]['total'] === 2 && json_decode($rows[0]['answers'], true) === [(string)$hq445q[0] => 1, (string)$hq445q[1] => 2],
    'P6: Check my answers grades the attempt on the server: 1 of 2 right');
check($audits445q('quiz.submit', 'client answered in the portal: 1 of 2 right') === $auditSubmit445q + 1
    && (int)$one445q("SELECT COUNT(*) FROM audit_log WHERE id > $auditFrom445q AND action = 'quiz.submit' AND user_id IS NULL AND entity = 'quiz' AND entity_id = $hand445q") === 1
    && str_contains((string)$one445q("SELECT CONCAT(message, ' ', link) FROM notifications WHERE user_id = 1 ORDER BY id DESC LIMIT 1"), $nameA445q . ' answered the practice quiz “V445Q headings quiz”: 1 of 2 right quiz_edit.php?id=' . $hand445q . '#results'),
    'P6: the audit log has quiz.submit with no staff member, and the client\'s instructor is told the score with a link to the results');
// Check my answers pressed twice (or the form sent again by the browser): the same answers within a minute are the same attempt.
$notes445q = fn(): int => (int)$one445q("SELECT COUNT(*) FROM notifications WHERE user_id = 1 AND message LIKE '%answered the practice quiz “V445Q headings quiz”%'");
$n445q = $notes445q();
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '1', $f2 => '2', 'check' => '1']);
$rows2 = $attempts445q($hand445q);
check(count($rows2) === 1 && $rows2[0]['id'] === $rows[0]['id'] && $rows2[0]['submitted_at'] === $rows[0]['submitted_at'] && $audits445q('quiz.submit') === $auditSubmit445q + 1 && $notes445q() === $n445q && $n445q === 1,
    'P6: the same answers checked twice in a row are one attempt, one audit entry and one alert to the instructor');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q, 'results' => '1']);
check(str_contains($out, '<title lang="en">Quiz results: V445Q headings quiz — ') && str_contains($out, '<h1 id="quiz-result" tabindex="-1">You got 1 of 2 right: <span lang="en">V445Q headings quiz</span></h1>')
    && substr_count($out, 'You got 1 of 2 right') === 1 && str_contains($out, 'document.getElementById("quiz-result")') && !preg_match('/aria-live|role="(alert|status)"/', $main445q($out)),
    'P6: the results page\'s title names the page and the quiz; the score is in the heading only, and is announced once, by moving focus to that heading (no live region, and not in the title as well)');
// Round 2 (W2-1): the answer ends its own sentence before the verdict, as on the staff page and in the apps
// ("Your answer: H. Right."): bold is not spoken, so "H Right." was heard as one answer.
check(str_contains($out, '<p>Your answer: <span lang="en">H</span>. <strong>Right.</strong></p>')
    && str_contains($out, '<p>Your answer: <span lang="en">False</span>. <strong>Not right.</strong> The right answer: <span lang="en">True</span>.</p>')
    && !preg_match('~</span> <strong>~', $main445q($out)),
    'P6: the client\'s answer and the verdict are separate sentences ("Your answer: H. Right." and "Your answer: False. Not right. The right answer: True.")');
[$code, $outEs445q] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q, 'results' => '1', 'lang' => 'es']);
check(str_contains($outEs445q, '<p><span lang="es">Su respuesta:</span> <span lang="en">H</span>. <strong><span lang="es">Correcta.</span></strong></p>')
    && str_contains($outEs445q, '<p><span lang="es">Su respuesta:</span> <span lang="en">False</span>. <strong><span lang="es">No es correcta.</span></strong> <span lang="es">La respuesta correcta:</span> <span lang="en">True</span>.</p>'),
    'P6: and in Spanish ("Su respuesta: H. Correcta." and "Su respuesta: False. No es correcta. La respuesta correcta: True.")');
check(str_contains($out, 'The right answer: <span lang="en">True</span>') && substr_count($out, 'The right answer:') === 1
    && str_contains($out, 'Why: <span lang="en">XPLAIN-ONE: H moves to the next heading.</span>') && str_contains($out, 'XPLAIN-TWO')
    && str_contains($out, '>Take the quiz again</a>') && !str_contains($out, 'type="radio"'),
    'P6: each question says in words whether the answer was right, gives the right answer only where it was not, and the explanation; then offers to take the quiz again');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q]);
check(str_contains($out, 'Your latest score: 1 of 2 right.') && str_contains($out, 'See your latest results') && !str_contains($main445q($out), 'checked') && !str_contains($out, 'XPLAIN') && substr_count($out, 'type="radio"') === 5,
    'P6: taking it again starts with no answer marked and, again, no right answers in the page');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '1', $f2 => '1', 'check' => '1']);
$rows = $attempts445q($hand445q);
check(count($rows) === 2 && (int)$rows[1]['score'] === 2 && (int)$rows[0]['score'] === 1 && $rows[0]['submitted_at'] !== null, 'P6: a second try is a new attempt; the first one is kept as it was');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q, 'results' => '1']);
check(str_contains($out, 'You got 2 of 2 right') && str_contains($out, '<h2 id="earlier-h">Your earlier attempts</h2>') && str_contains($out, ': 1 of 2 right</li>') && !str_contains($out, 'The right answer:'),
    'P6: the results show the latest attempt and list the earlier ones with their scores');
[$code, $out] = $portal445q('portal', ['t' => $tokA445q]);
check(str_contains($out, 'Your latest score: 2 of 2 right. You can take it again.') && str_contains($out, 'Your quiz results (1)')
    && str_contains($out, 'quiz=' . $hand445q . '&amp;results=1&amp;lang=en"><span>Quiz results: <span lang="en">V445Q headings quiz</span></span></a>') && !str_contains($out, 'XPLAIN'),
    'P6: the portal shows the latest score beside the quiz and lists it under the client\'s history with a link to the results');
// What staff then see.
[$code, $out] = $page445q('quiz_edit', ['id' => (string)$hand445q]);
check(str_contains($out, '<h2 id="results-h">Results (2)</h2>') && str_contains($out, 'Latest: 2 of 2 right') && str_contains($out, 'Best: 2 of 2.') && str_contains($out, '<strong>Not right.</strong> The right answer: <span>True</span>.')
    && (bool)preg_match('/<details open><summary>Latest attempt, [^<]+: 2 of 2 right<\/summary>/', $out),
    'P6: the staff page shows every attempt with each answer, right or not in words, latest first');
[$st, $d] = $req445q('GET', 'quiz', [], ['id' => (string)$hand445q]);
check(count($d['quiz']['attempts']) === 2 && $d['quiz']['attempts'][0]['score_text'] === '2 of 2 right' && $d['quiz']['attempts'][1]['answers'][1] === ['question_id' => $hq445q[1], 'number' => 2, 'chosen' => 2, 'correct' => 1, 'right' => false]
    && $d['quiz']['in_progress'] === false,
    'P6: the apps get every attempt with each question\'s chosen and right answer');
[$st, $d] = $req445q('GET', 'quizzes', [], ['track' => (string)$tA445q]);
$row445q = array_values(array_filter($d['quizzes'], fn($r) => $r['id'] === $hand445q))[0];
check($row445q['attempts'] === 2 && $row445q['latest_text'] === '2 of 2 right' && $row445q['best_score'] === 2, 'P6: and the list has the number of attempts, the latest score in words and the best');
[$code, $out] = $page445q('track', ['id' => (string)$tA445q]);
check(str_contains($out, '2 of 2 right'), 'P6: the track page shows the latest score');
[$st, $d] = $req445q('GET', 'client_timeline', [], ['client_id' => (string)$cA445q]);
$texts445q = array_column($d['events'], 'text');
check(in_array('Practice quiz assigned: V445Q headings quiz', $texts445q, true) && in_array('Practice quiz answered: V445Q headings quiz, 2 of 2 right', $texts445q, true) && in_array('Practice quiz answered: V445Q headings quiz, 1 of 2 right', $texts445q, true)
    && !array_filter($texts445q, fn($t) => str_contains($t, 'V445Q AI')),
    'P6: the client\'s timeline has the quiz assigned and each answered attempt, and no draft');
$lines445q = quiz_report_lines($tA445q);
check(count(array_filter($lines445q, fn($l) => str_contains($l, 'V445Q headings quiz') && str_contains($l, '2 of 2 right'))) === 1 && !array_filter($lines445q, fn($l) => str_contains($l, 'V445Q AI') || str_contains($l, 'XPLAIN'))
    && quiz_report_lines($tA445q, date('Y-m-d', strtotime('+1 day'))) === [] && quiz_report_lines($tB445q) === [],
    'P6: the progress report has one line per answered quiz with its latest score, nothing for drafts, and nothing outside the report\'s period');
[$code, $out] = $page445q('report', ['track' => (string)$tA445q]);
check(str_contains($out, 'Practice quizzes') && str_contains($out, 'V445Q headings quiz') && str_contains($out, '2 of 2 right'), 'P6: the training progress report page has a Practice quizzes section');
require_once $root . '/public/inc/client_export.php';
$export445q = null;
try { $export445q = client_export_records($db, $cA445q); } catch (Throwable $e) { $export445q = ['error' => get_class($e) . ': ' . $e->getMessage()]; }
check(isset($export445q['client_quizzes'], $export445q['client_quiz_questions'], $export445q['client_quiz_attempts'])
    && in_array('V445Q headings quiz', array_column($export445q['client_quizzes'], 'title'), true) && count(array_filter($export445q['client_quiz_attempts'], fn($a) => (int)$a['quiz_id'] === $hand445q)) === 2
    && !in_array('V445Q-OTHER-CASELOAD quiz', array_column($export445q['client_quizzes'], 'title'), true),
    'P6: the client\'s record export has their quizzes, questions and attempts, and no other client\'s' . (isset($export445q['error']) ? ': ' . $export445q['error'] : ''));

/* ---- P7: what the AI or a staff member typed is text everywhere the client reads it ---- */
$db->prepare("INSERT INTO client_quizzes (track_id, title, intro, language, status, assigned_at, reviewed_by, reviewed_at, created_by) VALUES (?, ?, ?, 'es', 'Assigned', NOW(), 1, NOW(), 1)")
    ->execute([$tA445q, 'V445Q <img src=x onerror=alert(1)> título', "Primera línea <b>fuerte</b>\nSegunda línea"]);
$xss445q = (int)$db->lastInsertId();
$db->prepare("INSERT INTO client_quiz_questions (quiz_id, sort, prompt, options, correct, explanation, reviewed) VALUES (?, 1, ?, ?, 2, ?, 1)")
    ->execute([$xss445q, '¿Qué tecla <script>alert("p")</script> abre la lista?', json_encode(['"><svg onload=alert(2)>', 'Insert+F6']), 'XPLAIN-ES </p><script>alert(3)</script>']);
$xq445q = (int)$db->lastInsertId();
[$code, $portalHtml] = $portal445q('portal', ['t' => $tokA445q]);
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$xss445q]);
check(!preg_match('/<img src=x|<script>alert\(|<svg onload|<b>fuerte/', $out . $portalHtml) && str_contains($out, '&lt;script&gt;alert(&quot;p&quot;)&lt;/script&gt;') && str_contains($out, '&quot;&gt;&lt;svg onload=alert(2)&gt;')
    && str_contains($out, "&lt;b&gt;fuerte&lt;/b&gt;<br />\nSegunda línea") && str_contains($portalHtml, 'V445Q &lt;img src=x onerror=alert(1)&gt; título'),
    'P7: markup in a quiz\'s title, introduction, question and answers is shown as text in the portal and on the quiz page');
check(str_contains($out, '<h1>Practice quiz: <span lang="es">V445Q &lt;img') && str_contains($out, '<span lang="es">¿Qué tecla') && str_contains($out, '<span lang="es">Insert+F6</span>') && str_contains($out, '<html lang="en"')
    && str_contains($portalHtml, 'Practice quiz: <span lang="es">V445Q'),
    'P7: a quiz written in Spanish is marked lang="es" on an English page, so a screen reader changes voice for it');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$xss445q], ['q_' . $xq445q => '1', 'check' => '1']);
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$xss445q, 'results' => '1']);
check(!preg_match('/<img src=x|<script>alert\(|<svg onload/', $out) && str_contains($out, 'XPLAIN-ES &lt;/p&gt;&lt;script&gt;alert(3)&lt;/script&gt;') && str_contains($out, 'You got 0 of 1 right'), 'P7: and on the results page, the explanation included');
// The repeat guard is for a double press only: the same answers given again later are a new attempt, and
// answers saved for later in between make the next check a new attempt too.
$db->exec("UPDATE client_quiz_attempts SET submitted_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE), saved_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE quiz_id = $xss445q");
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$xss445q], ['q_' . $xq445q => '1', 'check' => '1']);
check(count($attempts445q($xss445q)) === 2, 'P7: the same answers checked again more than a minute later are a new attempt');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$xss445q], ['q_' . $xq445q => '1', 'save_later' => '1']);
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$xss445q], ['q_' . $xq445q => '1', 'check' => '1']);
$rowsX445q = $attempts445q($xss445q);
check(count($rowsX445q) === 3 && $rowsX445q[2]['submitted_at'] !== null, 'P7: answers saved for later and then checked are a new attempt, even with the same answers a moment after the last check');
[$code, $out] = $page445q('quiz_edit', ['id' => (string)$xss445q]);
check(!preg_match('/<img src=x|<script>alert\(|<svg onload/', $out) && str_contains($out, '<span lang="es">¿Qué tecla'), 'P7: and on the staff page, where the Spanish quiz text is marked too');
[$code, $out] = $page445q('track', ['id' => (string)$tA445q]);
check(!str_contains($out, '<img src=x'), 'P7: and in the track page\'s list');
// Round 2 (W2-1): an answer whose own text ends a sentence gets no second full stop, and a question with no
// answer in a checked attempt (which the page itself never stores) says so in words. A quiz made here and removed.
$db->prepare("INSERT INTO client_quizzes (track_id, title, status, assigned_at, reviewed_by, reviewed_at, created_by) VALUES (?, 'V445Q stops quiz', 'Assigned', NOW(), 1, NOW(), 1)")->execute([$tA2445q]);
$stops445q = (int)$db->lastInsertId();
$stopQ445q = [];
foreach ([['What does Insert+T do?', ['It reads the window title.', 'It closes the window!'], 1], ['Is H a quick key?', ['Yes', 'No'], 1]] as $i => [$prompt, $options, $right]) {
    $db->prepare('INSERT INTO client_quiz_questions (quiz_id, sort, prompt, options, correct, reviewed) VALUES (?,?,?,?,?,1)')->execute([$stops445q, $i + 1, $prompt, json_encode($options), $right]);
    $stopQ445q[] = (int)$db->lastInsertId();
}
$db->prepare('INSERT INTO client_quiz_attempts (quiz_id, answers, score, total, saved_at, submitted_at) VALUES (?,?,0,2,NOW(),NOW())')->execute([$stops445q, json_encode([(string)$stopQ445q[0] => 2])]);
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$stops445q, 'results' => '1']);
[$code, $outEs445q] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$stops445q, 'results' => '1', 'lang' => 'es']);
check(str_contains($out, '<p>Your answer: <span lang="en">It closes the window!</span> <strong>Not right.</strong> The right answer: <span lang="en">It reads the window title.</span></p>')
    && str_contains($out, '<p>You did not answer this question. <strong>Not right.</strong> The right answer: <span lang="en">Yes</span>.</p>')
    && str_contains($outEs445q, '<p><span lang="es">No respondió esta pregunta.</span> <strong><span lang="es">No es correcta.</span></strong> <span lang="es">La respuesta correcta:</span> <span lang="en">Yes</span>.</p>'),
    'P7: an answer that ends its own sentence is not given a second full stop, and a question left without an answer says so in words, in English and Spanish');
$db->exec("DELETE FROM client_quizzes WHERE id = $stops445q");

/* ---- P8: Spanish ---- */
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q, 'lang' => 'es']);
check(str_contains($out, '<html lang="es"') && str_contains($out, '<title lang="es">Cuestionario de práctica: V445Q headings quiz — ') && str_contains($out, 'Cuestionario de práctica') && str_contains($out, 'Pregunta 1 de 2')
    && str_contains($out, '(obligatorio)') && str_contains($out, 'Guardar y terminar después') && str_contains($out, 'Revisar mis respuestas') && str_contains($out, 'No hay límite de tiempo.') && str_contains($out, 'Volver a Mi capacitación')
    && str_contains($out, '<span lang="en">Which key moves to the next heading?</span>') && str_contains($out, '<span lang="en">H</span>') && str_contains($out, 'Su puntaje más reciente: 2 de 2 correctas.'),
    'P8: the Spanish quiz page has every string in Spanish, its title too, and the English quiz text marked lang="en"');
$es445q = (string)preg_replace('/<span lang="en">.*?<\/span>|<(script|style)\b.*?<\/\1>/s', '', $main445q($out));
check(!preg_match('/\b(Question|Check my|Save and|required|There is|quiz|answers?|Back to|Due)\b/', strip_tags($es445q)), 'P8: and no English interface word is left unmarked between its heading and the end of the form');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q, 'lang' => 'es'], [$f1 => '1', 'check' => '1']);
check(str_contains($out, 'Pregunta 2') && str_contains($out, 'Elija una respuesta.') && str_contains($out, 'href="#q-' . $hq445q[1] . '-1"'), 'P8: a question left unanswered is named in Spanish in the error summary and at the question');
$db->exec("DELETE FROM client_quiz_attempts WHERE quiz_id = $hand445q AND submitted_at IS NULL");
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q, 'results' => '1', 'lang' => 'es']);
check(str_contains($out, '<title lang="es">Resultados del cuestionario: V445Q headings quiz — ') && substr_count($out, 'Obtuvo 2 de 2 correctas') === 1 && str_contains($out, 'Obtuvo 2 de 2 correctas: <span lang="en">V445Q headings quiz</span></h1>') && str_contains($out, 'Su respuesta:')
    && str_contains($out, 'Correcta.') && str_contains($out, 'Por qué:') && str_contains($out, 'Sus intentos anteriores') && str_contains($out, '1 de 2 correctas') && str_contains($out, 'Responder el cuestionario otra vez') && str_contains($out, 'Revisado el'),
    'P8: the Spanish results page says the score, right or not, why, and the earlier attempts in Spanish');
[$code, $out] = $portal445q('portal', ['t' => $tokA445q, 'lang' => 'es']);
check(str_contains($out, 'Cuestionarios de práctica') && str_contains($out, 'Cuestionario de práctica') && str_contains($out, '2 preguntas') && str_contains($out, 'Su puntaje más reciente: 2 de 2 correctas.') && str_contains($out, 'Puede responderlo otra vez.')
    && str_contains($out, 'Resultados de sus cuestionarios') && str_contains($out, 'lang=es">'),
    'P8: the Spanish portal lists the quizzes and their results in Spanish, and its links keep the language');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => '999999', 'lang' => 'es']);
check(str_contains($out, 'Cuestionario no disponible') && str_contains($out, 'Este cuestionario no está disponible.'), 'P8: Quiz not available is in Spanish too');
[$code, $out] = $portal445q('help', ['lang' => 'es']);
check(str_contains($out, 'Responder los cuestionarios de práctica que le asigne su instructor.'), 'P8: the Spanish help page says the portal has practice quizzes');
// A client whose record says Spanish gets the Spanish page without choosing it.
$db->exec("UPDATE clients SET preferred_language = 'es' WHERE id = $cA445q");
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q]);
check(str_contains($out, '<html lang="es"') && str_contains($out, 'Pregunta 1 de 2'), 'P8: a client whose record says Spanish gets the quiz page in Spanish from their link alone');
$db->exec("UPDATE clients SET preferred_language = 'en' WHERE id = $cA445q");

/* ---- P9: limits on saving and checking ---- */
$key445p = 'portal-quiz-' . $cA445q;
$db->exec("DELETE FROM login_attempts WHERE email = '$key445p'");
$fill445q = $db->prepare('INSERT INTO login_attempts (ip, email, success) VALUES (?,?,1)');
for ($i = 0; $i < 30; $i++) $fill445q->execute(['192.0.2.44', $key445p]);
$before = count($attempts445q($hand445q));
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '1', $f2 => '1', 'check' => '1']);
check(count($attempts445q($hand445q)) === $before && str_contains($out, 'You have saved or checked answers many times in a few minutes.') && str_contains($out, 'id="q-' . $hq445q[0] . '-1" name="' . $f1 . '" value="1" checked')
    && substr_count($out, 'id="form-error-summary"') === 1 && !str_contains($out, 'XPLAIN'),
    'P9: after 30 saves or checks in ten minutes the next one is refused in plain words, keeps the answers marked, and stores nothing');
$db->exec("UPDATE login_attempts SET attempted_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE email = '$key445p'");
for ($i = 0; $i < 170; $i++) $fill445q->execute(['192.0.2.44', $key445p]);
$db->exec("UPDATE login_attempts SET attempted_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE email = '$key445p'");
$db->exec("DELETE FROM notifications WHERE user_id = 1");
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '1', $f2 => '1', 'check' => '1']);
[$code, $out2] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '1', $f2 => '1', 'save_later' => '1']);
check(count($attempts445q($hand445q)) === $before && str_contains($out, 'You have reached today&#039;s limit for this.') && str_contains($out2, 'today&#039;s limit')
    && (int)$one445q("SELECT COUNT(*) FROM notifications WHERE message LIKE 'Portal daily limit reached (quiz answers) for $nameA445q%'") >= 1
    && (int)$one445q("SELECT COUNT(*) FROM login_attempts WHERE email = 'portal-cap-$key445p'") === 1,
    'P9: after 200 in a day the client is told to try tomorrow, nothing is stored, and the administrators are told once');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q]);
check(substr_count($out, 'type="radio"') === 5, 'P9: reading the quiz is not limited');
$db->exec("DELETE FROM login_attempts WHERE email IN ('$key445p', 'portal-cap-$key445p')");

/* ---- P10: a closed quiz, and a closed case ---- */
[$st, $d] = $req445q('POST', 'close_quiz', ['id' => $hand445q]);
[$code, $out, , $sess] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '2', $f2 => '2', 'check' => '1']);
check(count($attempts445q($hand445q)) === $before && str_contains($sess, 'This quiz is closed, so answers can no longer be saved or checked.'), 'P10: a closed quiz takes no more answers');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q]);
check(str_contains($out, 'You got 2 of 2 right') && str_contains($out, 'This quiz is closed. You can read your results, but you can no longer answer it.') && !str_contains($out, 'type="radio"') && !str_contains($out, 'Take the quiz again'),
    'P10: a closed quiz opens on the client\'s results, says it is closed, and has no form or Take the quiz again');
[$code, $out] = $portal445q('portal', ['t' => $tokA445q]);
check(!str_contains($out, 'quiz=' . $hand445q . '&amp;lang=en"><span>Practice quiz') && str_contains($out, 'quiz=' . $hand445q . '&amp;results=1') && str_contains($out, 'Closed. You can read your results.'),
    'P10: the portal no longer lists it to take, and keeps its results in the history');
[$st, $d] = $req445q('POST', 'close_quiz', ['id' => $app445q]);
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$app445q]);
check($gone445q($out) === $gone445q($none), 'P10: a closed quiz the client never answered is not available');
[$st, $d] = $req445q('POST', 'reopen_quiz', ['id' => $hand445q]);
[$st, $d] = $req445q('POST', 'reopen_quiz', ['id' => $app445q]);
// A saved, unfinished attempt is not kept when the quiz is closed.
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$app445q], ['save_later' => '1']);
check(count($attempts445q($app445q)) === 1, 'P10: (an unfinished attempt is saved)');
[$st, $d] = $req445q('POST', 'close_quiz', ['id' => $app445q]);
check($attempts445q($app445q) === [], 'P10: closing a quiz drops answers that were saved but never checked');
[$st, $d] = $req445q('POST', 'reopen_quiz', ['id' => $app445q]);
// The case closes: the portal is read-only, as it is for homework.
$db->exec("UPDATE clients SET status = 'Closed - Successful' WHERE id = $cA445q");
[$code, $out, , $sess] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q], [$f1 => '2', $f2 => '2', 'check' => '1']);
check(count($attempts445q($hand445q)) === $before && str_contains($sess, 'Your training has ended. You can still read your quiz results, but you can no longer answer quizzes.'), 'P10: with the case closed, answers are refused and nothing is stored');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$hand445q]);
check(str_contains($out, 'You got 2 of 2 right') && str_contains($out, 'Your training has ended.') && !str_contains($out, 'type="radio"') && !str_contains($out, 'Take the quiz again'), 'P10: with the case closed, an answered quiz shows its results, read-only');
[$code, $out] = $portal445q('portal_quiz', ['t' => $tokA445q, 'quiz' => (string)$app445q]);
check(str_contains($out, 'Your training has ended.') && !str_contains($out, 'type="radio"') && !str_contains($out, 'name="check"') && !str_contains($out, 'XPLAIN'), 'P10: and a quiz never answered shows no form and no answers');
[$st, $d] = $req445q('POST', 'assign_quiz', ['id' => $ai445q, 'idem_key' => $key445q()]);
$db->exec("UPDATE client_quiz_questions SET reviewed = 1 WHERE quiz_id = $ai445q");
[$st, $d] = $req445q('POST', 'assign_quiz', ['id' => $ai445q, 'idem_key' => $key445q()]);
check($st === 422 && str_contains($d['error'], 'case is closed') && $quizRow445q($ai445q)['status'] === 'Draft', 'P10: a quiz cannot be assigned to a client whose case is closed');
$db->exec("UPDATE clients SET status = 'Active Training' WHERE id = $cA445q");

/* ---- P11: the text notice (cron), by homework's rules ---- */
putenv('CMS_TEST_SMS=ok');
$db->exec("INSERT INTO settings(name,value) VALUES ('cfg.sms.account_sid','AC-synthetic'),('cfg.sms.auth_token','synthetic-token'),('cfg.sms.from','+15155550100') ON DUPLICATE KEY UPDATE value=VALUES(value)");
$db->exec("UPDATE clients SET sms_consent_at = NOW(), sms_consent_source = 'By phone', sms_opted_out_at = NULL, state = 'IA' WHERE id = $cA445q");
$db->exec("UPDATE client_quizzes SET sms_notified = 0, assigned_at = NOW() WHERE id IN ($hand445q, $app445q)");
$db->exec("UPDATE client_quizzes SET sms_notified = 0, assigned_at = NOW() WHERE id = $other445q");   // a client who never agreed to texts
$db->exec("DELETE FROM sms_log WHERE purpose = 'quiz'");
$cronRun('session_reminders.php', true);
$texts445p = $db->query("SELECT client_id, body FROM sms_log WHERE purpose = 'quiz'")->fetchAll();
check(count($texts445p) === 1 && (int)$texts445p[0]['client_id'] === $cA445q && str_contains($texts445p[0]['body'], 'new practice quizzes in your') && str_contains($texts445p[0]['body'], 'Reply STOP')
    && !str_contains($texts445p[0]['body'], 'V445Q') && !str_contains($texts445p[0]['body'], 'http'),
    'P11: new quizzes are one text to a client who agreed to texts, without the quiz, its title or a link');
check((int)$one445q("SELECT COUNT(*) FROM client_quizzes WHERE sms_notified = 0 AND status <> 'Draft'") === 0 && (int)$one445q("SELECT sms_notified FROM client_quizzes WHERE id = $ai445q") === 0,
    'P11: every assigned quiz is marked (the one for a client who takes no texts too, so a later agreement never texts an old quiz); a draft is not');
$cronRun('session_reminders.php', true);
check((int)$one445q("SELECT COUNT(*) FROM sms_log WHERE purpose = 'quiz'") === 1, 'P11: running the job again texts nobody twice');
[$code, $out] = $page445q('sms', []);
check(str_contains($out, 'New practice quiz'), 'P11: the Text messages page names the text\'s purpose in words');
putenv('CMS_TEST_SMS');
} finally {
    file_put_contents($tmp . '/core.php', $originalCore445q);
    @unlink($queueFile445q); @unlink($logFile445q);
    $db->prepare('UPDATE users SET role = ?, group_id = ? WHERE id = 1')->execute([$admin445q['role'], $admin445q['group_id']]);
    $db->exec('DELETE FROM settings');
    $restore445q = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach ($settings445q as $name => $value) $restore445q->execute([$name, $value]);
    $db->exec('DELETE FROM `groups` WHERE name LIKE ' . $db->quote('V445Q %'));
    $db->exec("DELETE FROM login_attempts WHERE email LIKE 'idem:%' OR email LIKE 'ai-%' OR email LIKE 'portal-quiz-%' OR email LIKE 'portal-cap-%'");
    putenv('CMS_TEST_INPUT'); putenv('CMS_TEST_SMS');
}
check($db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR) == $settings445q && file_get_contents($tmp . '/core.php') === $originalCore445q, 'v445 quizzes: every setting and the temporary core are as they were before these files');
