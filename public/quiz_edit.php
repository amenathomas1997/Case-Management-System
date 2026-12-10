<?php
/*
 * Practice quizzes (4.45.0): the staff page. One address for a quiz's whole life:
 *   quiz_edit.php?track=N        write a new quiz by hand
 *   quiz_edit.php?track=N&ai=1   draft one with AI (only while the AI feature is on)
 *   quiz_edit.php?id=N           a draft: edit, tick each question as reviewed, assign
 *                                assigned or closed: read it, see results, close, reopen, copy
 * Every rule is in inc/client_quizzes.php (shared with the portal and the apps). A draft is
 * never visible to the client; assigning is refused there until every question is ticked.
 */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
csrf_check();
$user = require_login();
require_perm('clients');
$uid = (int)$user['id'];

$id = (int)(is_scalar($_GET['id'] ?? 0) ? ($_GET['id'] ?? 0) : 0);
$trackId = (int)(is_scalar($_GET['track'] ?? 0) ? ($_GET['track'] ?? 0) : 0);
$aiMode = $id <= 0 && isset($_GET['ai']);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$quiz = null; $questions = []; $track = null;

/** The page for a quiz or track this person cannot open, or a database not upgraded yet. */
$refuse = function (string $message, int $status = 403) use ($user): never {
    http_response_code($status);
    page_header('Error — Practice quiz', $user, 'clients');
    echo '<h1>Practice quiz</h1>' . error_notice($message);
    page_footer();
    exit;
};
if (!quiz_ready()) $refuse(QUIZ_UPGRADE_MSG, 503);
try {
    if ($id > 0) {
        $quiz = quiz_load($id, $uid);
        $questions = quiz_questions($id);
        $trackId = (int)$quiz['track_id'];
    }
    $track = quiz_track($trackId, $uid);
} catch (DomainException $e) { $refuse($e->getMessage(), 404); }
$client = $track['client'];
$clientName = (string)$client['name'];
$cid = (int)$client['id'];
$back = 'track.php?id=' . $trackId . '#quizzes';
$self = $id > 0 ? 'quiz_edit.php?id=' . $id : 'quiz_edit.php?track=' . $trackId . ($aiMode ? '&ai=1' : '');
if (!$post) record_client_view($uid, $cid, 'practice quiz');
$aiOn = quiz_ai_available();
$isDraft = $quiz === null || $quiz['status'] === 'Draft';
$str = fn(array $src, string $k): string => is_string($src[$k] ?? null) ? $src[$k] : '';

/** What the edit form holds, as inc/client_quizzes.php reads a quiz: a removed question is sent empty, so it is left out. */
$formInput = function (array $src, int $count) use ($str): array {
    $rows = [];
    for ($n = 1; $n <= $count; $n++) {
        $rows[] = $str($src, "q{$n}_remove") === '1' ? []
            : ['id' => $str($src, "q{$n}_id"), 'prompt' => $str($src, "q{$n}_prompt"),
                'options' => [$str($src, "q{$n}_a1"), $str($src, "q{$n}_a2"), $str($src, "q{$n}_a3"), $str($src, "q{$n}_a4")],
                'correct' => $str($src, "q{$n}_correct"), 'explanation' => $str($src, "q{$n}_expl"), 'reviewed' => $str($src, "q{$n}_reviewed") === '1'];
    }
    return ['title' => $str($src, 'title'), 'intro' => $str($src, 'intro'), 'language' => $str($src, 'language'), 'due_date' => $str($src, 'due_date'), 'questions' => $rows];
};

$error = null; $fieldErrors = []; $conflict = false; $focusId = '';
$moved = null;   // [from, to] after Move question N up or down: said once, on the button that takes focus
$assignedMsg = fn(string $title, array $res): string => 'Quiz assigned: “' . $title . '”. It now shows in ' . $clientName . '’s portal. '
    . ($res['emailed'] ? 'They were emailed a link to their portal.' : 'No email was sent: ' . $res['why'] . '. Tell them the quiz is there.');

if ($post) {
    try {
        /* ---- Draft with AI: saved as a draft with nothing ticked, then opened for review ---- */
        if (isset($_POST['ai_draft']) && $id <= 0) {
            $key = web_idem_key($_POST);
            if (($made = web_once_get($key)) !== null) {
                flash('This draft was already made (the form was sent twice), so it was made once.', 'info');
                redirect('quiz_edit.php?id=' . $made);
            }
            $res = quiz_ai_draft($trackId, ['source' => $str($_POST, 'source'), 'topic' => $str($_POST, 'topic'), 'skill_id' => $str($_POST, 'skill_id'),
                'technology' => $str($_POST, 'technology'), 'count' => $str($_POST, 'count'), 'type' => $str($_POST, 'type'), 'language' => $str($_POST, 'language')], $uid);
            if ($res['ok']) {
                web_once_set($key, $res['id']);
                flash('Draft ready. Read each question, change what is wrong, and tick “I reviewed this question”. ' . $clientName . ' cannot see it until you assign it.');
                redirect('quiz_edit.php?id=' . $res['id']);
            }
            if ($res['fields']) $fieldErrors = $res['fields']; else $error = $res['error'];
        }
        /* ---- One more empty question on the form: nothing is saved ---- */
        elseif (isset($_POST['add_question']) && $isDraft) {
            $count = max(1, min(QUIZ_MAX_QUESTIONS, (int)$str($_POST, 'q_count')));
            if ($count < QUIZ_MAX_QUESTIONS) { $_POST['q_count'] = (string)($count + 1); $focusId = 'q' . ($count + 1) . '_prompt'; }
        }
        /* ---- A question moved one place up or down on the form: nothing is saved. Its text, typed or
                saved, its tick and its "remove" go with it, as in the apps; the new order is kept by Save draft. ---- */
        elseif ((isset($_POST['move_up']) || isset($_POST['move_down'])) && $isDraft) {
            $count = max(1, min(QUIZ_MAX_QUESTIONS, (int)$str($_POST, 'q_count')));
            $up = isset($_POST['move_up']);
            $from = (int)$str($_POST, $up ? 'move_up' : 'move_down');
            $to = $from + ($up ? -1 : 1);
            // The first question has no place above it and the last none below: such a request (the
            // page offers no button for it) changes nothing.
            if ($from >= 1 && $from <= $count && $to >= 1 && $to <= $count) {
                foreach (['id', 'prompt', 'a1', 'a2', 'a3', 'a4', 'correct', 'expl', 'reviewed', 'remove'] as $part) {
                    $a = "q{$from}_{$part}"; $b = "q{$to}_{$part}";
                    $va = $_POST[$a] ?? null; $vb = $_POST[$b] ?? null;
                    if ($vb === null) unset($_POST[$a]); else $_POST[$a] = $vb;
                    if ($va === null) unset($_POST[$b]); else $_POST[$b] = $va;
                }
                $moved = [$from, $to];
                // Focus stays with the question: the same button in its new place, or, when it became the
                // first or the last question and that button is gone, the other one.
                $focusId = $up ? ($to > 1 ? "q{$to}_up" : "q{$to}_down") : ($to < $count ? "q{$to}_down" : "q{$to}_up");
            }
        }
        /* ---- Save a draft; then, when asked, assign it or draft one question again ---- */
        elseif ((isset($_POST['save']) || isset($_POST['save_assign']) || isset($_POST['regen'])) && $isDraft) {
            $count = max(1, min(QUIZ_MAX_QUESTIONS, (int)$str($_POST, 'q_count')));
            $in = $formInput($_POST, $count);
            // After an edit conflict the user can save their version over the saved one: that
            // box carries the saved version's token, so a still later change is refused again.
            $token = $str($_POST, 'replace_token') !== '' ? $str($_POST, 'replace_token') : $str($_POST, 'edit_version');
            $key = $id <= 0 ? web_idem_key($_POST) : null;
            if ($id <= 0 && ($made = web_once_get($key)) !== null) {
                flash('This quiz was already saved (the form was sent twice), so it was saved once.', 'info');
                redirect('quiz_edit.php?id=' . $made);
            }
            $already = false;
            $savedId = quiz_save($id, $trackId, $in, $uid, $id > 0 ? $token : null, [], $already);
            if ($id <= 0) web_once_set($key, $savedId);
            if (isset($_POST['save_assign'])) {
                try {
                    $res = quiz_assign($savedId, $uid);
                    flash($assignedMsg(quiz_text($in['title']), $res));
                    redirect($back);
                } catch (QuizReviewException $e) {
                    // The draft itself was saved; the assignment was refused because some questions are not
                    // ticked. Each one is an error of its own "I reviewed this question" box: the saved draft
                    // opens with one error summary that takes focus and links to each of those boxes (the
                    // layout puts the sentence below at the top of that summary), and each box is marked
                    // and described. Every other error on this form is given the same way.
                    $unticked = [];
                    foreach ($e->numbers as $n) $unticked['q' . (int)$n . '_reviewed'] = QUIZ_REVIEW_TICK_MSG;
                    keep_field_errors($unticked);
                    flash('Your changes were saved, but the quiz was not assigned.', 'error');
                    redirect('quiz_edit.php?id=' . $savedId);
                } catch (DomainException $e) {
                    // The draft itself was saved; only the assignment was refused.
                    flash('Your changes were saved, but the quiz was not assigned. ' . $e->getMessage(), 'error');
                    redirect('quiz_edit.php?id=' . $savedId);
                }
            }
            if (isset($_POST['regen'])) {
                $n = (int)$str($_POST, 'regen');
                $qid = (int)$str($_POST, "q{$n}_id");
                $res = $qid > 0 ? quiz_ai_question($savedId, $qid, $uid) : ['ok' => false, 'error' => 'Save the quiz first, then draft that question again.'];
                if ($res['ok']) {
                    $now = 0;
                    foreach (quiz_questions($savedId) as $q) if ($q['id'] === $qid) $now = $q['number'];
                    flash('Your changes were saved, and question ' . $now . ' was drafted again with AI. Read it and tick “I reviewed this question” when it is right.');
                    redirect('quiz_edit.php?id=' . $savedId . '#q' . $now);
                }
                flash('Your changes were saved, but the question was not drafted again. ' . $res['error'], 'error');
                redirect('quiz_edit.php?id=' . $savedId);
            }
            // $already: Save draft was pressed twice. The first press saved exactly this, so it is not
            // called a conflict (the form's version is from before that save) and not saved again.
            if ($already) flash('This quiz was already saved (the form was sent twice), so it was saved once.', 'info');
            else flash('Quiz saved as a draft. ' . $clientName . ' cannot see it until you assign it.');
            redirect('quiz_edit.php?id=' . $savedId);
        }
        elseif (isset($_POST['save']) || isset($_POST['save_assign']) || isset($_POST['regen']) || isset($_POST['add_question']) || isset($_POST['move_up']) || isset($_POST['move_down'])) {
            // The form was opened while this was a draft; someone has assigned it since.
            $error = QUIZ_LOCKED_MSG;
        }
        elseif (isset($_POST['delete']) && $id > 0) {
            $gone = quiz_delete($id, $uid);
            flash('Draft deleted: “' . $gone['title'] . '”.');
            redirect($back);
        }
        elseif (isset($_POST['close']) && $id > 0) {
            quiz_close($id, $uid);
            flash('Quiz closed: “' . $quiz['title'] . '”. ' . $clientName . ' can still read their results.');
            redirect($str($_POST, 'from') === 'track' ? $back : $self);
        }
        elseif (isset($_POST['reopen']) && $id > 0) {
            quiz_reopen($id, $uid);
            flash('Quiz reopened: “' . $quiz['title'] . '”. ' . $clientName . ' can take it again.');
            redirect($str($_POST, 'from') === 'track' ? $back : $self);
        }
        elseif (isset($_POST['copy']) && $id > 0) {
            $key = web_idem_key($_POST);
            if (($made = web_once_get($key)) !== null) {
                flash('This quiz was already copied (the form was sent twice), so it was copied once.', 'info');
                redirect('quiz_edit.php?id=' . $made);
            }
            $to = (int)$str($_POST, 'to_track');
            if ($to <= 0) { keep_input(); keep_field_errors(['to_track' => 'Choose the track to copy this quiz to.']); redirect($self . '#copy-h'); }
            $newId = quiz_copy($id, $to, $uid);
            web_once_set($key, $newId);
            $copy = quiz_load($newId, $uid);
            flash('Copied “' . $copy['title'] . '” to ' . $copy['track_title'] . ' for ' . $copy['client_name'] . ' as a draft. Review it, then assign it.');
            redirect('quiz_edit.php?id=' . $newId);
        }
        elseif (isset($_POST['competency']) && $id > 0) {
            // The same form sent twice (Record pressed twice) is recorded once, as on the curriculum page;
            // and the level the client already has adds no history row (quiz_competency_save()).
            $key = web_idem_key($_POST);
            if (web_once_get($key) !== null) {
                flash('This competency level was already recorded (the form was sent twice), so it was recorded once.', 'info');
                redirect($self . '#competency-h');
            }
            try {
                $info = quiz_competency_save($id, $str($_POST, 'level'), $str($_POST, 'competency_note'), $uid);
                web_once_set($key, $id);
                if ($info['unchanged']) flash(quiz_competency_same_message($info['skill']), 'info');
                else flash('Competency level recorded for “' . $info['skill'] . '”.');
            } catch (QuizFieldsException $e) {
                keep_input();
                keep_field_errors(array_combine(array_map(fn($k) => $k === 'note' ? 'competency_note' : $k, array_keys($e->fields)), array_values($e->fields)));
            }
            redirect($self . '#competency-h');
        }
    } catch (QuizFieldsException $e) {
        $fieldErrors = $e->fields;
    } catch (QuizConflictException $e) {
        $conflict = true; $error = $e->getMessage();
        // The saved version, to say what changed and to carry its token in the "save mine" box.
        $quiz = quiz_load($id, $uid); $questions = quiz_questions($id); $isDraft = $quiz['status'] === 'Draft';
    } catch (DomainException $e) {
        // A small form (close, reopen, copy, delete) answers on the page it was sent from.
        if (!isset($_POST['save']) && !isset($_POST['save_assign']) && !isset($_POST['regen']) && !isset($_POST['ai_draft'])) {
            flash($e->getMessage(), 'error');
            redirect($str($_POST, 'from') === 'track' ? $back : $self);
        }
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Practice quiz save failed: ' . get_class($e) . ' code=' . $e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
        $error = 'Could not save the quiz. Your changes were not confirmed.';
    }
}

$crumbs = [['client.php?id=' . $cid, $clientName], ['track.php?id=' . $trackId, (string)$track['title']]];
$hasError = $error !== null || $fieldErrors;
$whose = '<p>Client: <a href="client.php?id=' . $cid . '">' . h($clientName) . '</a> · Training track: <a href="' . h($back) . '">' . h((string)$track['title']) . '</a>'
    . ($quiz ? ' · Status: ' . status_badge((string)$quiz['status']) : '') . '</p>';
$cancel = '<a class="btn btn-secondary" href="' . h($back) . '">Cancel<span class="visually-hidden"> and return to ' . h((string)$track['title']) . '</span></a>';

/* ============================ Draft with AI ============================ */
if ($aiMode) {
    $title = 'Draft a practice quiz with AI — ' . $clientName;
    page_header(($hasError ? 'Error — ' : '') . $title, $user, 'clients', $crumbs);
    echo '<h1>' . h($title) . '</h1>' . $whose;
    if (!$aiOn) {
        echo '<p>' . h(QUIZ_AI_OFF_MSG) . '</p><p><a class="btn btn-primary" href="quiz_edit.php?track=' . $trackId . '">Write a quiz yourself</a></p>';
        page_footer();
        exit;
    }
    $src = $post ? $_POST : ($GLOBALS['OLD_INPUT'] ?? []);
    $val = fn(string $k, string $default = ''): string => is_string($src[$k] ?? null) ? $src[$k] : $default;
    $skills = quiz_skill_choices();
    $notesWhy = quiz_notes_unavailable_reason($trackId);   // null when session notes can be used
    $sources = ['topic' => 'A topic I type', 'skill' => 'A curriculum skill', 'notes' => 'This track’s last 3 session notes'];
    ?>
<p>The AI writes a draft. Nothing is shown to <?= h($clientName) ?> until you have read every question, corrected it, ticked it as reviewed and assigned the quiz. AI can be wrong, so check each right answer.</p>
<p>What is sent to the AI service: the topic or skill, the technology and the track title. If you choose session notes, the last 3 notes on this track are sent with the client’s name and contact details replaced by placeholders. The client’s name, contact details and record numbers are never sent.</p>
<?php
    if ($fieldErrors) { set_form_errors($fieldErrors); echo form_error_summary(['source' => 'What the quiz is about', 'topic' => 'Topic', 'skill_id' => 'Curriculum skill', 'technology' => 'Technology',
        'count' => 'Number of questions', 'type' => 'Kind of question', 'language' => 'Language of the quiz'], ['source' => 'ai-source', 'topic' => 'ai-topic', 'skill_id' => 'ai-skill',
        'technology' => 'ai-technology', 'count' => 'ai-count', 'type' => 'ai-type', 'language' => 'ai-language']); }
    elseif ($error !== null) echo error_notice($error);
    ?>
<form method="post" action="<?= h($self) ?>" class="stacked" novalidate id="quiz-ai-form"><?= csrf_field() ?><?= web_idem_field() ?>
  <div class="field"><label for="ai-source">What the quiz is about <?= required_mark() ?><?php if ($notesWhy !== null): ?> <span class="hint"><?= h($notesWhy) ?></span><?php endif; ?></label>
    <select id="ai-source" name="source" aria-required="true" <?= field_aria('source') ?>>
      <?php foreach ($sources as $v => $label): if ($v === 'notes' && $notesWhy !== null) continue; if ($v === 'skill' && !$skills) continue; ?>
      <option value="<?= $v ?>"<?= $val('source', 'topic') === $v ? ' selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select><?= field_error('source') ?></div>
  <div class="field"><label for="ai-topic">Topic <span class="hint">Needed when the quiz is about a topic you type. Up to <?= QUIZ_TOPIC_CHARS ?> characters. For example: reading tables with JAWS. Do not type the client’s name.</span></label>
    <textarea id="ai-topic" name="topic" rows="2" <?= field_aria('topic') ?>><?= h($val('topic')) ?></textarea><?= field_error('topic') ?></div>
  <?php if ($skills): ?>
  <div class="field"><label for="ai-skill">Curriculum skill <span class="hint">Needed when the quiz is about a curriculum skill.</span></label>
    <select id="ai-skill" name="skill_id" <?= field_aria('skill_id') ?>><option value="">No skill chosen</option>
      <?php foreach ($skills as $sid => $label): ?><option value="<?= (int)$sid ?>"<?= $val('skill_id') === (string)$sid ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
    </select><?= field_error('skill_id') ?></div>
  <?php endif; ?>
  <div class="field"><label for="ai-technology">Technology <span class="hint">(optional) The screen reader, device or app, up to <?= QUIZ_TECH_CHARS ?> characters. For example: JAWS.</span></label>
    <input type="text" id="ai-technology" name="technology" value="<?= h($val('technology')) ?>" <?= field_aria('technology') ?>><?= field_error('technology') ?></div>
  <div class="grid grid-2">
    <div class="field"><label for="ai-count">Number of questions <?= required_mark() ?></label>
      <select id="ai-count" name="count" aria-required="true" <?= field_aria('count') ?>>
        <?php for ($i = QUIZ_MIN_NEW; $i <= QUIZ_MAX_QUESTIONS; $i++): ?><option value="<?= $i ?>"<?= $val('count', '5') === (string)$i ? ' selected' : '' ?>><?= $i ?> questions</option><?php endfor; ?>
      </select><?= field_error('count') ?></div>
    <div class="field"><label for="ai-type">Kind of question <?= required_mark() ?></label>
      <select id="ai-type" name="type" aria-required="true" <?= field_aria('type') ?>>
        <?php foreach (['choice' => 'Multiple choice', 'truefalse' => 'True or false', 'mix' => 'A mix of both'] as $v => $label): ?><option value="<?= $v ?>"<?= $val('type', 'choice') === $v ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
      </select><?= field_error('type') ?></div>
    <div class="field"><label for="ai-language">Language of the quiz <?= required_mark() ?></label>
      <select id="ai-language" name="language" aria-required="true" <?= field_aria('language') ?>>
        <?php $dl = client_lang($client) === 'es' ? 'es' : 'en'; foreach (['en' => 'English', 'es' => 'Spanish'] as $v => $label): ?><option value="<?= $v ?>"<?= $val('language', $dl) === $v ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
      </select><?= field_error('language') ?></div>
  </div>
  <?php // One status line: it speaks once when the request is sent (drafting takes a while), and nothing else on the page is live. ?>
  <p role="status" id="quiz-ai-status"></p>
  <div class="page-actions"><button type="submit" name="ai_draft" value="1" class="btn btn-primary">Draft the quiz with AI</button> <?= $cancel ?></div>
</form>
<script>document.getElementById('quiz-ai-form').addEventListener('submit', function () { document.getElementById('quiz-ai-status').textContent = 'Drafting the quiz. This can take up to a minute. The draft opens when it is ready.'; });</script>
<?php
    page_footer();
    exit;
}

/* ============================ A draft: write, review, assign ============================ */
if ($isDraft) {
    $title = $quiz ? 'Edit practice quiz: ' . $quiz['title'] . ' — ' . $clientName : 'New practice quiz — ' . $clientName;
    // What was posted, else a form put back after signing in again, else the saved quiz.
    $old = $GLOBALS['OLD_INPUT'] ?? [];
    $src = $post && (isset($_POST['q_count'])) ? $_POST : (isset($old['q_count']) ? $old : null);
    if ($src !== null) {
        $count = max(1, min(QUIZ_MAX_QUESTIONS, (int)$str($src, 'q_count')));
        $form = ['title' => $str($src, 'title'), 'intro' => $str($src, 'intro'), 'language' => $str($src, 'language'), 'due_date' => $str($src, 'due_date')];
        $rows = [];
        for ($n = 1; $n <= $count; $n++) {
            $rows[$n] = ['id' => (int)$str($src, "q{$n}_id"), 'prompt' => $str($src, "q{$n}_prompt"), 'a' => [1 => $str($src, "q{$n}_a1"), $str($src, "q{$n}_a2"), $str($src, "q{$n}_a3"), $str($src, "q{$n}_a4")],
                'correct' => $str($src, "q{$n}_correct"), 'expl' => $str($src, "q{$n}_expl"), 'reviewed' => $str($src, "q{$n}_reviewed") === '1', 'remove' => $str($src, "q{$n}_remove") === '1'];
        }
    } else {
        $form = ['title' => (string)($quiz['title'] ?? ''), 'intro' => (string)($quiz['intro'] ?? ''), 'language' => (string)($quiz['language'] ?? (client_lang($client) === 'es' ? 'es' : 'en')),
            'due_date' => (string)($quiz['due_date'] ?? '')];
        $rows = [];
        foreach ($questions as $q) {
            $rows[$q['number']] = ['id' => $q['id'], 'prompt' => $q['prompt'], 'a' => [1 => $q['options'][0] ?? '', $q['options'][1] ?? '', $q['options'][2] ?? '', $q['options'][3] ?? ''],
                'correct' => (string)$q['correct'], 'expl' => $q['explanation'], 'reviewed' => $q['reviewed'], 'remove' => false];
        }
        for ($n = count($rows) + 1; $n <= ($quiz ? max(1, count($rows)) : QUIZ_MIN_NEW); $n++) {
            $rows[$n] = ['id' => 0, 'prompt' => '', 'a' => [1 => '', '', '', ''], 'correct' => '', 'expl' => '', 'reviewed' => false, 'remove' => false];
        }
        $count = count($rows);
    }
    $formToken = $quiz ? ($src !== null && $str($src, 'edit_version') !== '' ? $str($src, 'edit_version') : quiz_token($quiz, $questions)) : '';
    $qLang = $form['language'] === 'es' ? ' lang="es"' : '';
    // "Save and assign" refused for questions not ticked: one message per unticked box (q3_reviewed), kept
    // across the redirect to the saved draft. Read only when the draft is opened, never after a post, and
    // only for a box that is on the form and still not ticked. An opened draft keeps no other field message.
    $reviewErrors = [];
    if (!$post) {
        foreach (form_errors() as $k => $msg) {
            if (preg_match('/^q(\d+)_reviewed$/', (string)$k, $m) && isset($rows[(int)$m[1]]) && !$rows[(int)$m[1]]['reviewed']) $reviewErrors[$k] = $msg;
        }
        set_form_errors($reviewErrors);
    }
    if ($reviewErrors) $hasError = true;
    page_header(($hasError ? 'Error — ' : '') . $title, $user, 'clients', $crumbs);
    // The heading is the title; a quiz written in Spanish has its own title marked, so the voice changes for it.
    echo '<h1>' . ($quiz ? 'Edit practice quiz: ' . quiz_title_html((string)$quiz['title'], $quiz['language']) . ' — ' . h($clientName) : h($title)) . '</h1>' . $whose;
    ?>
<p><?= h($clientName) ?> cannot see this quiz until you assign it. Read every question, change anything that is wrong, and tick “I reviewed this question” on each one. A quiz can be assigned only when every question is ticked.<?php if ($quiz && $quiz['source'] !== 'manual'): ?> This draft was written by AI and can be wrong: check each right answer.<?php endif; ?></p>
<p>Answers 3 and 4 are optional (a true or false question has two answers). A question left completely empty is left out when you save. To change the order of the questions, use the Move up and Move down buttons on each question: the new order is kept when you save.</p>
<?php
    if ($fieldErrors || $reviewErrors) {
        if ($fieldErrors) set_form_errors($fieldErrors);
        $labels = ['title' => 'Title', 'intro' => 'Introduction', 'language' => 'Language of the quiz', 'due_date' => 'Due date', 'questions' => 'Questions'];
        $anchors = ['questions' => 'q1_prompt'];
        for ($n = 1; $n <= $count; $n++) {
            $labels += ["q{$n}_prompt" => "Question $n", "q{$n}_a1" => "Question $n, answer 1", "q{$n}_a2" => "Question $n, answer 2", "q{$n}_a3" => "Question $n, answer 3",
                "q{$n}_a4" => "Question $n, answer 4", "q{$n}_correct" => "Question $n, right answer", "q{$n}_expl" => "Question $n, explanation", "q{$n}_reviewed" => "Question $n"];
        }
        echo form_error_summary($labels, $anchors);
    } elseif ($conflict) { ?>
<div class="alert alert-error" id="form-errors" tabindex="-1"><span class="visually-hidden">Error: </span>This quiz changed after you opened it, so your changes were not saved. What you typed is still in the form below. The saved version now has the title “<?= quiz_title_html((string)$quiz['title'], $quiz['language']) ?>”, <?= count($questions) ?> question<?= count($questions) === 1 ? '' : 's' ?> and the status <?= h((string)$quiz['status']) ?>.
<?php if ($isDraft): ?>To keep your version, tick “Save my version over the saved one” at the end of the form and save again. Or <?php else: ?>It is no longer a draft, so it cannot be changed. <?php endif; ?><a href="quiz_edit.php?id=<?= $id ?>"><?= $isDraft ? 'discard your changes and load the saved version' : 'Load the saved version' ?></a>.</div>
<?= focus_after_load_script('document.getElementById("form-errors")') ?>
<?php } elseif ($error !== null) echo error_notice($error); ?>
<form method="post" action="<?= h($self) ?>" class="stacked" novalidate><?= csrf_field() ?><?= $quiz ? '' : web_idem_field() ?>
  <input type="hidden" name="edit_version" value="<?= h($formToken) ?>">
  <input type="hidden" name="q_count" value="<?= $count ?>">
  <?php // Enter in a text box sends the form's first submit button: this one, so it saves the draft and never presses a question's AI button. ?>
  <button type="submit" name="save" value="1" hidden></button>
  <div class="field"><label for="title">Title <?= required_mark() ?> <span class="hint">Up to <?= QUIZ_TITLE_CHARS ?> characters. The client sees it.</span></label>
    <input type="text" id="title" name="title" value="<?= h($form['title']) ?>" aria-required="true"<?= $qLang ?> <?= field_aria('title') ?>><?= field_error('title') ?></div>
  <div class="field"><label for="intro">Introduction <span class="hint">(optional) Shown to the client above the questions. Up to <?= number_format(QUIZ_INTRO_CHARS) ?> characters.</span></label>
    <textarea id="intro" name="intro" rows="2"<?= $qLang ?> <?= field_aria('intro') ?>><?= h($form['intro']) ?></textarea><?= field_error('intro') ?></div>
  <div class="grid grid-2">
    <div class="field"><label for="language">Language of the quiz <?= required_mark() ?> <span class="hint">The language the questions are written in, so the client’s screen reader uses the right voice.</span></label>
      <select id="language" name="language" aria-required="true" <?= field_aria('language') ?>>
        <?php foreach (['en' => 'English', 'es' => 'Spanish'] as $v => $label): ?><option value="<?= $v ?>"<?= $form['language'] === $v ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
      </select><?= field_error('language') ?></div>
    <div class="field"><label for="due_date">Due date <span class="hint">(optional)</span></label>
      <input type="date" id="due_date" name="due_date" value="<?= h($form['due_date']) ?>" <?= field_aria('due_date') ?>><?= field_error('due_date') ?></div>
  </div>
  <?= field_error('questions') ?>
  <?php foreach ($rows as $n => $r): ?>
  <fieldset id="q<?= $n ?>">
    <legend><h2 class="legend-h">Question <?= $n ?></h2> <span class="hint">Two to four answers, each up to <?= QUIZ_OPTION_CHARS ?> characters.</span></legend>
    <input type="hidden" name="q<?= $n ?>_id" value="<?= (int)$r['id'] ?>">
    <div class="field"><label for="q<?= $n ?>_prompt">Question <?= required_mark() ?> <span class="hint">Up to <?= number_format(QUIZ_PROMPT_CHARS) ?> characters.</span></label>
      <textarea id="q<?= $n ?>_prompt" name="q<?= $n ?>_prompt" rows="2" aria-required="true"<?= $qLang ?> <?= field_aria("q{$n}_prompt", $n === 1 && has_field_error('questions') ? 'err-questions' : '') ?>><?= h($r['prompt']) ?></textarea><?= field_error("q{$n}_prompt") ?></div>
    <div class="grid grid-2">
      <?php for ($a = 1; $a <= 4; $a++): ?>
      <div class="field"><label for="q<?= $n ?>_a<?= $a ?>">Answer <?= $a ?> <?= $a <= 2 ? required_mark() : '<span class="hint">(optional)</span>' ?></label>
        <input type="text" id="q<?= $n ?>_a<?= $a ?>" name="q<?= $n ?>_a<?= $a ?>" value="<?= h($r['a'][$a]) ?>"<?= $a <= 2 ? ' aria-required="true"' : '' ?><?= $qLang ?> <?= field_aria("q{$n}_a{$a}") ?>><?= field_error("q{$n}_a{$a}") ?></div>
      <?php endfor; ?>
    </div>
    <div class="field"><label for="q<?= $n ?>_correct">Right answer <?= required_mark() ?></label>
      <select id="q<?= $n ?>_correct" name="q<?= $n ?>_correct" aria-required="true" <?= field_aria("q{$n}_correct") ?>><option value="">Choose the right answer</option>
        <?php for ($a = 1; $a <= 4; $a++): ?><option value="<?= $a ?>"<?= $r['correct'] === (string)$a ? ' selected' : '' ?>>Answer <?= $a ?></option><?php endfor; ?>
      </select><?= field_error("q{$n}_correct") ?></div>
    <div class="field"><label for="q<?= $n ?>_expl">Explanation <span class="hint">(optional) Why that answer is right. The client reads it after checking their answers. Up to <?= number_format(QUIZ_EXPLANATION_CHARS) ?> characters.</span></label>
      <textarea id="q<?= $n ?>_expl" name="q<?= $n ?>_expl" rows="2"<?= $qLang ?> <?= field_aria("q{$n}_expl") ?>><?= h($r['expl']) ?></textarea><?= field_error("q{$n}_expl") ?></div>
    <?php // The box has an id so the error summary can link to it; when "Save and assign" was refused for this question, the box is marked and described by its message. ?>
    <div class="field"><label><input type="checkbox" id="q<?= $n ?>_reviewed" name="q<?= $n ?>_reviewed" value="1"<?= $r['reviewed'] ? ' checked' : '' ?> <?= field_aria("q{$n}_reviewed") ?>> I reviewed this question<span class="visually-hidden"> (question <?= $n ?>)</span></label><?= field_error("q{$n}_reviewed") ?></div>
    <?php if ($count > 1): ?>
    <div class="field"><label><input type="checkbox" name="q<?= $n ?>_remove" value="1"<?= $r['remove'] ? ' checked' : '' ?>> Remove question <?= $n ?> when I save</label></div>
    <?php endif; ?>
    <?php if ($count > 1): // Buttons put the questions in order, with no script. The first has no "up" and the last no "down".
      // After a move the new place is said once: it describes the button that takes focus, and nothing on the page is live.
      // The sentence stays on screen beside the buttons but is kept out of a screen reader's reading order (aria-hidden: a
      // description is still read from it), so it is not heard a second time as text after the button; and the description
      // is taken off the button when focus first leaves it (the script after the form), so coming back does not say it again. ?>
    <div class="page-actions">
      <?php if ($n > 1): ?><button type="submit" name="move_up" value="<?= $n ?>" id="q<?= $n ?>_up" class="btn btn-secondary btn-sm"<?= $moved && $focusId === "q{$n}_up" ? ' aria-describedby="quiz-moved"' : '' ?>>Move question <?= $n ?> up</button><?php endif; ?>
      <?php if ($n < $count): ?><button type="submit" name="move_down" value="<?= $n ?>" id="q<?= $n ?>_down" class="btn btn-secondary btn-sm"<?= $moved && $focusId === "q{$n}_down" ? ' aria-describedby="quiz-moved"' : '' ?>>Move question <?= $n ?> down</button><?php endif; ?>
      <?php if ($moved && $moved[1] === $n): ?><span id="quiz-moved" aria-hidden="true">Question <?= (int)$moved[0] ?> is now question <?= (int)$moved[1] ?>.</span><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($aiOn && $quiz && $r['id'] > 0): ?>
    <button type="submit" name="regen" value="<?= $n ?>" class="btn btn-secondary btn-sm" onclick="<?= js_confirm('Draft question ' . $n . ' of “' . $quiz['title'] . '” again with AI? Your other changes are saved first. This question’s text is replaced and its review tick is cleared.') ?>">Draft question <?= $n ?> again with AI</button>
    <?php endif; ?>
  </fieldset>
  <?php endforeach; ?>
  <?php if ($conflict && $isDraft): ?><div class="field"><label><input type="checkbox" name="replace_token" value="<?= h(quiz_token($quiz, $questions)) ?>"> Save my version over the saved one</label></div><?php endif; ?>
  <div class="page-actions">
    <?php if ($count < QUIZ_MAX_QUESTIONS): ?><button type="submit" name="add_question" value="1" class="btn btn-secondary">Add a question</button><?php endif; ?>
    <button type="submit" name="save" value="1" class="btn btn-primary">Save draft</button>
    <?php // The question names the quiz by the title in the Title box now (a new quiz has no saved title, and a
    // renamed one is saved under the new name by this button); the saved title when the box is empty.
    // The apps ask the same sentence. Text is JSON-escaped for the script, then escaped for the attribute.
    $js = fn(string $text): string => h((string)json_encode($text, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE));
    $askAssign = 'var b=document.getElementById(' . $js('title') . '),n=(b?b.value:' . $js('') . ').replace(/\s+/g,' . $js(' ') . ').trim()||' . $js($quiz ? quiz_text((string)$quiz['title']) : '') . ';'
        . 'return confirm(' . $js('Save and assign this quiz to ' . $clientName . '? They will see it in their portal') . '+(n?' . $js(': ') . '+n+' . $js('.') . ':' . $js('.') . '));'; ?>
    <button type="submit" name="save_assign" value="1" class="btn btn-primary" onclick="<?= $askAssign ?>">Save and assign to <?= h($clientName) ?></button>
    <?= $cancel ?>
  </div>
</form>
<?php if ($focusId !== '') echo focus_after_load_script('document.getElementById(' . json_encode($focusId) . ')'); ?>
<?php if ($moved): // "Question 3 is now question 2." is said once: it stops describing the button when focus first leaves it. ?>
<script>(function(){var b=document.getElementById(<?= json_encode($focusId) ?>);if(b)b.addEventListener("blur",function(){b.removeAttribute("aria-describedby");},{once:true});})();</script>
<?php endif; ?>
<?php if ($quiz): ?>
<form method="post" action="<?= h($self) ?>" class="page-actions"><?= csrf_field() ?>
  <button type="submit" name="delete" value="1" class="btn btn-danger" onclick="<?= js_confirm('Delete the draft quiz “' . $quiz['title'] . '” for ' . $clientName . '? This cannot be undone.') ?>">Delete this draft<span class="visually-hidden">: <?= quiz_title_html((string)$quiz['title'], $quiz['language']) ?></span></button>
</form>
<?php endif;
    page_footer();
    exit;
}

/* ============================ Assigned or closed: read it, see results ============================ */
$title = 'Practice quiz: ' . $quiz['title'] . ' — ' . $clientName;
$attempts = quiz_attempts($id);
$qLang = $quiz['language'] === 'es' ? ' lang="es"' : '';
$competency = quiz_competency_info($quiz);
$oldSmall = $GLOBALS['OLD_INPUT'] ?? [];
page_header(($error !== null ? 'Error — ' : '') . $title, $user, 'clients', $crumbs);
$titleHtml = quiz_title_html((string)$quiz['title'], $quiz['language']);
echo '<h1>Practice quiz: ' . $titleHtml . ' — ' . h($clientName) . '</h1>' . $whose;
if ($error !== null) echo error_notice($error);
?>
<p><?php if ($quiz['status'] === 'Assigned'): ?><?= h($clientName) ?> can take this quiz in their portal as many times as they like.<?php else: ?>This quiz is closed. <?= h($clientName) ?> can read their results but can no longer answer it.<?php endif; ?>
 Assigned <?= h(fmt_datetime($quiz['assigned_at'])) ?><?= $quiz['due_date'] ? ', due ' . h(fmt_date($quiz['due_date'])) : '' ?>. Its questions can no longer be changed: to change them, copy the quiz and edit the copy.</p>
<div class="page-actions">
  <form method="post" action="<?= h($self) ?>" class="inline-form"><?= csrf_field() ?>
  <?php if ($quiz['status'] === 'Assigned'): ?>
    <button type="submit" name="close" value="1" class="btn btn-secondary" onclick="<?= js_confirm('Close the quiz “' . $quiz['title'] . '” for ' . $clientName . '? They can still read their results, but can no longer answer it.') ?>">Close this quiz<span class="visually-hidden">: <?= $titleHtml ?></span></button>
  <?php else: ?>
    <button type="submit" name="reopen" value="1" class="btn btn-secondary" onclick="<?= js_confirm('Reopen the quiz “' . $quiz['title'] . '” for ' . $clientName . '? They will be able to take it again.') ?>">Reopen this quiz<span class="visually-hidden">: <?= $titleHtml ?></span></button>
  <?php endif; ?>
  </form>
  <a class="btn btn-secondary" href="<?= h($back) ?>">Back to <?= h((string)$track['title']) ?></a>
</div>

<section class="card" id="results" aria-labelledby="results-h">
  <h2 id="results-h">Results (<?= count($attempts) ?>)</h2>
  <?php if (!$attempts): ?>
  <p><?= h($clientName) ?> has not answered this quiz yet.</p>
  <?php else: $best = max(array_column($attempts, 'score')); ?>
  <p>Latest: <?= h(quiz_score_text($attempts[0]['score'], $attempts[0]['total'])) ?> on <?= h(fmt_datetime($attempts[0]['submitted_at'])) ?>. Best: <?= (int)$best ?> of <?= (int)$attempts[0]['total'] ?>. Every attempt is kept.</p>
  <?php foreach ($attempts as $i => $a): $g = quiz_grade($questions, $a['answers']); ?>
  <details<?= $i === 0 ? ' open' : '' ?>><summary><?= $i === 0 ? 'Latest attempt' : 'Attempt' ?>, <?= h(fmt_datetime($a['submitted_at'])) ?>: <?= h(quiz_score_text($a['score'], $a['total'])) ?></summary>
    <ol>
    <?php foreach ($g['rows'] as $row): ?>
      <li><span<?= $qLang ?>><?= nl2br(h($row['prompt'])) ?></span><br>
        Answered: <?= $row['chosen'] ? '<span' . $qLang . '>' . h($row['options'][$row['chosen'] - 1]) . '</span>' : 'no answer' ?>.
        <strong><?= $row['right'] ? 'Right.' : 'Not right.' ?></strong><?php if (!$row['right']): ?> The right answer: <span<?= $qLang ?>><?= h($row['options'][$row['correct'] - 1] ?? '') ?></span>.<?php endif; ?></li>
    <?php endforeach; ?>
    </ol>
  </details>
  <?php endforeach; ?>
  <?php endif; ?>
</section>

<?php if ($competency): ?>
<section class="card" aria-labelledby="competency-h">
  <h2 id="competency-h">Record competency</h2>
  <p>This quiz was drafted from the curriculum skill “<?= h($competency['skill']) ?>” (<?= h($competency['curriculum']) ?>). <?= $competency['level'] === null ? 'No level is recorded for it yet.' : 'The level recorded now is ' . h((string)(cms_list('competency_levels')[$competency['level']] ?? $competency['level'])) . '.' ?> A quiz score does not set a level: you choose it.</p>
  <?= form_error_summary(['level' => 'Level', 'competency_note' => 'Note']) ?>
  <form method="post" action="<?= h($self) ?>" class="stacked" novalidate><?= csrf_field() ?><?= web_idem_field() ?>
    <div class="field"><label for="level">Level <?= required_mark() ?></label>
      <select id="level" name="level" aria-required="true" <?= field_aria('level') ?>><option value="">Choose a level</option>
        <?php foreach (cms_list('competency_levels') as $v => $label): ?><option value="<?= (int)$v ?>"<?= isset($oldSmall['competency']) && ($oldSmall['level'] ?? '') === (string)$v ? ' selected' : '' ?>><?= h((string)$label) ?></option><?php endforeach; ?>
      </select><?= field_error('level') ?></div>
    <div class="field"><label for="competency_note">Note <span class="hint">(optional) Up to <?= QUIZ_NOTE_CHARS ?> characters. Kept with the level in the client’s competency history.</span></label>
      <textarea id="competency_note" name="competency_note" rows="2" <?= field_aria('competency_note') ?>><?= h(isset($oldSmall['competency']) ? (string)($oldSmall['competency_note'] ?? '') : $competency['note']) ?></textarea><?= field_error('competency_note') ?></div>
    <button type="submit" name="competency" value="1" class="btn btn-primary">Record competency level</button>
  </form>
</section>
<?php endif; ?>

<section class="card" aria-labelledby="questions-h">
  <h2 id="questions-h">Questions (<?= count($questions) ?>)</h2>
  <?php if (trim((string)($quiz['intro'] ?? '')) !== ''): ?><p<?= $qLang ?>><?= nl2br(h((string)$quiz['intro'])) ?></p><?php endif; ?>
  <ol>
  <?php foreach ($questions as $q): ?>
    <li><span<?= $qLang ?>><?= nl2br(h($q['prompt'])) ?></span>
      <ul>
      <?php foreach ($q['options'] as $k => $o): ?><li><span<?= $qLang ?>><?= h($o) ?></span><?= $k + 1 === $q['correct'] ? ' <strong>(the right answer)</strong>' : '' ?></li><?php endforeach; ?>
      </ul>
      <?php if ($q['explanation'] !== ''): ?><p>Explanation: <span<?= $qLang ?>><?= nl2br(h($q['explanation'])) ?></span></p><?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ol>
</section>

<section class="card" aria-labelledby="copy-h">
  <h2 id="copy-h">Copy this quiz</h2>
  <p>The copy is a draft on the track you choose, for this client or another. It has no answers and is not assigned until you assign it.</p>
  <?php
  $tq = db()->prepare("SELECT t.id, t.title, c.name FROM training_tracks t JOIN clients c ON c.id = t.client_id
      WHERE c.archived_at IS NULL AND (t.status = 'Active' OR t.id = ?)" . (caseload_scoped() ? ' AND c.assigned_to = ' . $uid : '') . ' ORDER BY c.name, t.title, t.id LIMIT 500');
  $tq->execute([$trackId]);
  ?>
  <?= form_error_summary(['to_track' => 'Copy to']) ?>
  <form method="post" action="<?= h($self) ?>" class="stacked" novalidate><?= csrf_field() ?><?= web_idem_field() ?>
    <div class="field"><label for="to_track">Copy to <?= required_mark() ?></label>
      <select id="to_track" name="to_track" aria-required="true" <?= field_aria('to_track') ?>><option value="">Choose a track</option>
        <?php foreach ($tq->fetchAll() as $t): ?><option value="<?= (int)$t['id'] ?>"><?= h($t['name'] . ': ' . $t['title']) ?></option><?php endforeach; ?>
      </select><?= field_error('to_track') ?></div>
    <button type="submit" name="copy" value="1" class="btn btn-secondary">Copy as a draft<span class="visually-hidden">: <?= $titleHtml ?></span></button>
  </form>
</section>
<?php page_footer(); ?>
