<?php
declare(strict_types=1);
// The apps' 4.45.0 actions: practice quizzes a staff member delivers to a client in the client
// portal (inc/client_quizzes.php, the same library quiz_edit.php uses, so the rules, the
// sentences and the audit entries are the website's). Called from api.php for an action it does
// not handle; null means "not mine". Every action needs client access and the client on the
// caller's caseload. The review gate is the library's: assign_quiz is refused until every
// question is ticked as reviewed, and nothing here can make a draft visible another way.
// quiz_ai_draft, a new save_quiz, assign_quiz, copy_quiz and quiz_competency are in API_IDEM_ACTIONS.
// A save of an existing draft sent again after a lost reply is answered as saved (quiz_save()).

/** Each action's permission. */
const API_445_PERMS = [
    'quizzes' => 'clients', 'quiz' => 'clients', 'quiz_choices' => 'clients',
    'quiz_ai_draft' => 'clients', 'save_quiz' => 'clients', 'assign_quiz' => 'clients', 'close_quiz' => 'clients',
    'reopen_quiz' => 'clients', 'copy_quiz' => 'clients', 'delete_quiz' => 'clients', 'quiz_competency' => 'clients',
];

/** The actions that only read (GET). */
const API_445_READS = ['quizzes', 'quiz', 'quiz_choices'];

/** The sizes the apps show beside each field and check before sending. */
function api_445_limits(): array {
    return ['questions_max' => QUIZ_MAX_QUESTIONS, 'questions_new_min' => QUIZ_MIN_NEW, 'title' => QUIZ_TITLE_CHARS, 'intro' => QUIZ_INTRO_CHARS,
        'prompt' => QUIZ_PROMPT_CHARS, 'option' => QUIZ_OPTION_CHARS, 'explanation' => QUIZ_EXPLANATION_CHARS, 'topic' => QUIZ_TOPIC_CHARS,
        'technology' => QUIZ_TECH_CHARS, 'note' => QUIZ_NOTE_CHARS, 'options_min' => 2, 'options_max' => 4];
}

/** One row of a track's quiz list. client_name: the client the quiz is for (every row of one list has the same). */
function api_445_row(array $r, string $trackTitle = '', string $clientName = ''): array {
    return ['id' => (int)$r['id'], 'track_id' => (int)$r['track_id'], 'track_title' => $trackTitle, 'client_name' => $clientName, 'title' => (string)$r['title'], 'language' => (string)$r['language'],
        'source' => (string)$r['source'], 'status' => (string)$r['status'], 'due_date' => $r['due_date'], 'assigned_at' => $r['assigned_at'], 'created_at' => (string)$r['created_at'],
        'questions' => (int)$r['questions'], 'reviewed' => (int)$r['reviewed'], 'attempts' => (int)$r['attempts'],
        'latest_score' => $r['latest_score'], 'latest_total' => $r['latest_total'], 'latest_at' => $r['latest_at'],
        'latest_text' => $r['latest_score'] !== null ? quiz_score_text((int)$r['latest_score'], (int)$r['latest_total']) : '',
        'best_score' => $r['best_score'] !== null ? (int)$r['best_score'] : null];
}

/** One quiz in full, as the apps read it: its questions with the right answers (staff only), its checked attempts and its version. */
function api_445_quiz(int $id, int $userId): array {
    $quiz = quiz_load($id, $userId);
    $questions = quiz_questions($id);
    [$unreviewed] = quiz_unreviewed($questions);
    $attempts = [];
    foreach (quiz_attempts($id) as $a) {
        $g = quiz_grade($questions, $a['answers']);
        $attempts[] = ['id' => $a['id'], 'submitted_at' => $a['submitted_at'], 'score' => $a['score'], 'total' => $a['total'], 'score_text' => quiz_score_text($a['score'], $a['total']),
            'answers' => array_map(fn($row) => ['question_id' => $row['id'], 'number' => $row['number'], 'chosen' => $row['chosen'], 'correct' => $row['correct'], 'right' => $row['right']], $g['rows'])];
    }
    $open = db()->prepare('SELECT COUNT(*) FROM client_quiz_attempts WHERE quiz_id = ? AND submitted_at IS NULL');
    $open->execute([$id]);
    // For a quiz drafted from a curriculum skill that the client has answered: the skill, its level
    // now, a note to start from, and the levels to choose from (the staff member chooses; no score sets one).
    $competency = quiz_competency_info($quiz);
    if ($competency) {
        $competency['levels'] = [];
        foreach (cms_list('competency_levels') as $value => $label) $competency['levels'][] = ['value' => (int)$value, 'label' => (string)$label];
    }
    return ['id' => (int)$quiz['id'], 'track_id' => (int)$quiz['track_id'], 'track_title' => (string)$quiz['track_title'], 'client_id' => (int)$quiz['client_id'],
        'client_name' => (string)$quiz['client_name'], 'title' => (string)$quiz['title'], 'intro' => (string)($quiz['intro'] ?? ''), 'language' => (string)$quiz['language'],
        'source' => (string)$quiz['source'], 'status' => (string)$quiz['status'], 'due_date' => $quiz['due_date'], 'assigned_at' => $quiz['assigned_at'],
        'reviewed_at' => $quiz['reviewed_at'], 'created_at' => (string)$quiz['created_at'], 'can_edit' => $quiz['status'] === 'Draft',
        'questions' => $questions, 'unreviewed' => $unreviewed, 'edit_token' => quiz_token($quiz, $questions),
        'attempts' => $attempts, 'in_progress' => (int)$open->fetchColumn() > 0, 'competency' => $competency];
}

/** The sentence after a quiz is assigned (the website's flash, word for word). A repeated request
 *  that no longer knows why no email went out says so without a reason: it never gives another one. */
function api_445_assigned_message(string $title, string $clientName, array $res): string {
    $why = is_string($res['why'] ?? null) ? $res['why'] : '';
    return 'Quiz assigned: “' . $title . '”. It now shows in ' . $clientName . '’s portal. '
        . ($res['emailed'] ? 'They were emailed a link to their portal.' : 'No email was sent' . ($why !== '' ? ': ' . $why : '') . '. Tell them the quiz is there.');
}

/** Why no email went out, from a first reply as it was kept: its words when they fitted, else the
 *  words of its short name (why_code, which always fits), else '' (never a reason made up here). */
function api_445_kept_why(array $prev): string {
    if (is_string($prev['why'] ?? null) && $prev['why'] !== '') return $prev['why'];
    return QUIZ_NOTIFY_WHY[is_string($prev['why_code'] ?? null) ? $prev['why_code'] : ''] ?? '';
}

/**
 * A repeated create or assign (the same idem_key, after a lost reply): api_idem_end keeps only the
 * first reply's short values, so the quiz and its sentence are rebuilt here. Called by the retry
 * guard (inc/api_parity.php); other actions get $prev unchanged.
 */
function api_445_repeat(string $action, array $input, int $userId, array $prev): array {
    if (!in_array($action, ['quiz_ai_draft', 'save_quiz', 'copy_quiz', 'assign_quiz'], true) || empty($prev['id'])) return $prev;
    try { $quiz = api_445_quiz((int)$prev['id'], $userId); }
    catch (DomainException $e) { return $prev; }   // deleted or moved off the caseload since: the first reply's short values
    $message = match ($action) {
        'quiz_ai_draft' => !empty($prev['question_id']) ? 'Question drafted again. Read it and tick “I reviewed this question” when it is right.'
            : 'Draft ready: ' . count($quiz['questions']) . ' questions. Read each one, change what is wrong, and tick “I reviewed this question”. The client cannot see it until you assign it.',
        'save_quiz' => 'Quiz saved as a draft. The client cannot see it until you assign it.',
        'copy_quiz' => 'Copied “' . $quiz['title'] . '” to ' . $quiz['track_title'] . ' for ' . $quiz['client_name'] . ' as a draft.',
        'assign_quiz' => api_445_assigned_message($quiz['title'], $quiz['client_name'], ['emailed' => !empty($prev['emailed']), 'why' => api_445_kept_why($prev)]),
    };
    // The repeat carries the first reply's fields: why and why_code as they were (the kept reply may hold only one of them).
    $again = $action === 'assign_quiz' ? ['emailed' => !empty($prev['emailed']), 'why' => !empty($prev['emailed']) ? '' : api_445_kept_why($prev),
        'why_code' => !empty($prev['emailed']) ? '' : quiz_notify_why_code(api_445_kept_why($prev))] : [];
    return ['ok' => true] + $again + $prev + ['message' => $message, 'quiz' => $quiz, 'repeat' => true];
}

function api_445(string $action, array $input, int $userId): ?array {
    if (!array_key_exists($action, API_445_PERMS)) return null;
    $perm = API_445_PERMS[$action];
    if (!can($perm)) {
        // Held back only until required agreements or training are done (4.16.0), as api.php says it.
        if (!empty($GLOBALS['ACCESS_HOLD']) && in_array($perm, (array)($GLOBALS['PERMS_BEFORE_HOLD'] ?? []), true)) {
            return ['ok' => false, 'error' => 'Client records open once you finish: ' . implode(', ', $GLOBALS['ACCESS_HOLD']) . '. Open My agreements and My training.', 'status' => 403];
        }
        return ['ok' => false, 'error' => 'Your account does not have access to that area. Ask an administrator if you need it.', 'status' => 403];
    }
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    if (!in_array($action, API_445_READS, true) && !$post) return ['ok' => false, 'error' => 'Use POST for changes.', 'status' => 405];
    if (!quiz_ready()) return ['ok' => false, 'error' => QUIZ_UPGRADE_MSG, 'status' => 422];
    $q = fn(string $k) => $input[$k] ?? $_GET[$k] ?? null;
    $id = fn(string $k): int => api_437_id($q($k));
    // A quiz that is not on file and one on another instructor's caseload answer alike: 404.
    $missing = ['ok' => false, 'error' => 'Quiz not found on your caseload.', 'status' => 404];

    try {
        switch ($action) {
            /* ---- A track's quizzes, or every quiz of one client ---- */
            case 'quizzes': {
                $trackId = $id('track'); $clientId = $id('client');
                $tracks = [];
                if ($trackId > 0) {
                    $clientId = api_require_track($trackId, $userId);
                    $t = db()->prepare('SELECT id, title FROM training_tracks WHERE id = ?');
                    $t->execute([$trackId]);
                    $tracks = $t->fetchAll();
                } elseif ($clientId > 0) {
                    api_require_client($clientId, $userId);
                    $t = db()->prepare('SELECT id, title FROM training_tracks WHERE client_id = ? ORDER BY id');
                    $t->execute([$clientId]);
                    $tracks = $t->fetchAll();
                } else {
                    return ['ok' => false, 'error' => 'Give a track or a client.', 'status' => 422];
                }
                // The client's name goes with the list and with each quiz, so a screen can name whose quizzes these are.
                $cn = db()->prepare('SELECT name FROM clients WHERE id = ?');
                $cn->execute([$clientId]);
                $clientName = (string)$cn->fetchColumn();
                $rows = [];
                foreach ($tracks as $t) foreach (quiz_list((int)$t['id']) as $r) $rows[] = api_445_row($r, (string)$t['title'], $clientName);
                return ['ok' => true, 'client_id' => $clientId, 'client_name' => $clientName, 'quizzes' => $rows, 'ai_available' => quiz_ai_available(), 'limits' => api_445_limits()];
            }

            /* ---- What the "new quiz" and "draft with AI" forms offer for a track ---- */
            case 'quiz_choices': {
                $trackId = $id('track');
                $clientId = api_require_track($trackId, $userId);
                $track = quiz_track($trackId, $userId);
                $ai = quiz_ai_available();
                // Why session notes cannot be used (null when they can): AI off, redaction off, or no notes on the track.
                $notesWhy = quiz_notes_unavailable_reason($trackId);
                $skills = [];
                foreach (quiz_skill_choices() as $sid => $label) $skills[] = ['id' => $sid, 'label' => $label];
                return ['ok' => true, 'track_id' => $trackId, 'track_title' => (string)$track['title'], 'client_id' => $clientId, 'client_name' => (string)$track['client']['name'],
                    'default_language' => client_lang($track['client']) === 'es' ? 'es' : 'en',
                    'languages' => [['value' => 'en', 'label' => 'English'], ['value' => 'es', 'label' => 'Spanish']],
                    'ai_available' => $ai,
                    // Session notes leave only with redaction on, and only when the track has notes.
                    'ai_notes_available' => $notesWhy === null, 'notes_unavailable_reason' => $notesWhy,
                    'sources' => [['value' => 'topic', 'label' => 'A topic I type'], ['value' => 'skill', 'label' => 'A curriculum skill'], ['value' => 'notes', 'label' => 'This track’s last 3 session notes']],
                    'types' => [['value' => 'choice', 'label' => 'Multiple choice'], ['value' => 'truefalse', 'label' => 'True or false'], ['value' => 'mix', 'label' => 'A mix of both']],
                    'counts' => range(QUIZ_MIN_NEW, QUIZ_MAX_QUESTIONS), 'skills' => $skills, 'limits' => api_445_limits()];
            }

            /* ---- One quiz with its questions, right answers and attempts ---- */
            case 'quiz': {
                return ['ok' => true, 'quiz' => api_445_quiz($id('id'), $userId), 'ai_available' => quiz_ai_available(), 'limits' => api_445_limits()];
            }

            /* ---- A draft written by AI (saved as a Draft, nothing ticked), or one question drafted again ---- */
            case 'quiz_ai_draft': {
                $questionId = $id('question_id');
                if ($questionId > 0) {
                    $quizId = $id('quiz_id');
                    $res = quiz_ai_question($quizId, $questionId, $userId);
                    if (!$res['ok']) return ['ok' => false, 'error' => $res['error'], 'status' => 422];
                    return ['ok' => true, 'id' => $quizId, 'question_id' => $questionId, 'message' => 'Question drafted again. Read it and tick “I reviewed this question” when it is right.',
                        'quiz' => api_445_quiz($quizId, $userId)];
                }
                $trackId = $id('track_id');
                api_require_track($trackId, $userId);
                $res = quiz_ai_draft($trackId, $input, $userId);
                if (!$res['ok']) return $res['fields'] ? api_435_fields($res['fields']) : ['ok' => false, 'error' => $res['error'], 'status' => 422];
                $quiz = api_445_quiz($res['id'], $userId);
                return ['ok' => true, 'id' => $res['id'], 'message' => 'Draft ready: ' . count($quiz['questions']) . ' questions. Read each one, change what is wrong, and tick “I reviewed this question”. The client cannot see it until you assign it.',
                    'quiz' => $quiz];
            }

            /* ---- Save a draft (new, or an existing one with the version it was opened on) ---- */
            case 'save_quiz': {
                $quizId = $id('id');
                $trackId = $id('track_id');
                if ($quizId <= 0) api_require_track($trackId, $userId);
                $token = is_string($input['edit_token'] ?? null) ? $input['edit_token'] : null;
                if ($quizId > 0 && $token === null) return ['ok' => false, 'error' => 'Send the edit_token this quiz was opened with.', 'status' => 422];
                $already = false;
                try {
                    $saved = quiz_save($quizId, $trackId, $input, $userId, $token, [], $already);
                } catch (QuizConflictException $e) {
                    return ['ok' => false, 'error' => $e->getMessage(), 'conflict' => true, 'status' => 409];
                }
                // $already: this exact save went through before (the reply was lost and the app sent it again):
                // answered as saved, with the quiz and its edit token as they are now, and "repeat" as for an idem_key.
                return ['ok' => true, 'id' => $saved, 'message' => 'Quiz saved as a draft. The client cannot see it until you assign it.', 'quiz' => api_445_quiz($saved, $userId)]
                    + ($already ? ['repeat' => true] : []);
            }

            /* ---- Assign: refused until every question is ticked as reviewed ---- */
            case 'assign_quiz': {
                $quizId = $id('id');
                $due = is_string($input['due_date'] ?? null) ? $input['due_date'] : null;
                try {
                    $res = quiz_assign($quizId, $userId, $due);
                } catch (QuizReviewException $e) {
                    return ['ok' => false, 'error' => $e->getMessage(), 'unreviewed' => $e->numbers, 'unreviewed_ids' => $e->ids, 'status' => 422];
                }
                $quiz = api_445_quiz($quizId, $userId);
                // why_code: the reason's short name ('' when the email went), which a repeat of this request keeps (api_445_repeat).
                return ['ok' => true, 'id' => $quizId, 'status_now' => 'Assigned', 'emailed' => $res['emailed'], 'why' => $res['why'], 'why_code' => quiz_notify_why_code((string)$res['why']),
                    'message' => api_445_assigned_message($quiz['title'], $quiz['client_name'], $res), 'quiz' => $quiz];
            }

            case 'close_quiz': {
                $quiz = quiz_close($id('id'), $userId);
                return ['ok' => true, 'id' => (int)$quiz['id'], 'status_now' => 'Closed', 'message' => 'Quiz closed: “' . $quiz['title'] . '”. ' . $quiz['client_name'] . ' can still read their results.',
                    'quiz' => api_445_quiz((int)$quiz['id'], $userId)];
            }

            case 'reopen_quiz': {
                try {
                    $quiz = quiz_reopen($id('id'), $userId);
                } catch (QuizReviewException $e) {
                    return ['ok' => false, 'error' => $e->getMessage(), 'unreviewed' => $e->numbers, 'unreviewed_ids' => $e->ids, 'status' => 422];
                }
                return ['ok' => true, 'id' => (int)$quiz['id'], 'status_now' => 'Assigned', 'message' => 'Quiz reopened: “' . $quiz['title'] . '”. ' . $quiz['client_name'] . ' can take it again.',
                    'quiz' => api_445_quiz((int)$quiz['id'], $userId)];
            }

            /* ---- Copy to a track (this client's or another's): the copy is a Draft ---- */
            case 'copy_quiz': {
                $trackId = $id('track_id');
                api_require_track($trackId, $userId);
                $newId = quiz_copy($id('id'), $trackId, $userId);
                $quiz = api_445_quiz($newId, $userId);
                return ['ok' => true, 'id' => $newId, 'message' => 'Copied “' . $quiz['title'] . '” to ' . $quiz['track_title'] . ' for ' . $quiz['client_name'] . ' as a draft.', 'quiz' => $quiz];
            }

            /* ---- Delete: drafts only ---- */
            case 'delete_quiz': {
                $quiz = quiz_delete($id('id'), $userId);
                return ['ok' => true, 'id' => (int)$quiz['id'], 'message' => 'Draft deleted: “' . $quiz['title'] . '”.'];
            }

            /* ---- A competency level for the skill a quiz was drafted from (chosen by the staff member) ---- */
            case 'quiz_competency': {
                $info = quiz_competency_save($id('id'), $input['level'] ?? null, $input['note'] ?? '', $userId);
                // unchanged: the client already has this level, so no history row was added (a repeat without an idem_key ends here too).
                return ['ok' => true, 'skill_id' => $info['skill_id'], 'level' => $info['saved_level'], 'unchanged' => $info['unchanged'],
                    'message' => $info['unchanged'] ? quiz_competency_same_message($info['skill']) : 'Competency level recorded for “' . $info['skill'] . '”.'];
            }
        }
    } catch (QuizFieldsException $e) {
        return api_435_fields($e->fields);
    } catch (DomainException $e) {
        // The library's own "not found" and "not on your caseload" answer 404; any other refusal is the request's.
        $m = $e->getMessage();
        if (in_array($m, ['Quiz not found on your caseload.', 'Client not found on your caseload.', 'Training track not found.'], true)) return ['error' => $m] + $missing;
        return ['ok' => false, 'error' => $m, 'status' => 422];
    }
    return null;
}
