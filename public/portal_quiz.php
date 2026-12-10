<?php
/*
 * Practice quizzes in the client portal (4.45.0): one quiz, answered by the client whose
 * private portal link this is.
 *   portal_quiz.php?t=<portal link>&quiz=N            the questions (all on one page)
 *   portal_quiz.php?t=<portal link>&quiz=N&results=1  the latest checked attempt
 * The link is the portal's own (portal_tokens), with the same rules as portal.php: an expired or
 * replaced link, or an archived client, gets the portal's "Link not recognized" page. The quiz
 * must be on one of this client's tracks and be assigned (or closed, with results to read):
 * anything else, another client's quiz included, gives the same "not available" page.
 * The questions page never holds a right answer or an explanation: they are read from the
 * database only after the client's answers have been checked. No time limit.
 */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
enable_public_translation();
register_translations(quiz_portal_translations());

$rawToken = $_GET['t'] ?? '';
$token = is_string($rawToken) ? preg_replace('/[^a-f0-9]/', '', $rawToken) : '';
$client = null;
if (strlen($token) === 48) {
    // The portal's own lookup (portal.php): a live link of a client who is not archived.
    $stmt = db()->prepare('SELECT c.*, au.id AS active_owner FROM portal_tokens p JOIN clients c ON c.id = p.client_id
        LEFT JOIN users au ON au.id = c.assigned_to AND au.is_active = 1
        WHERE p.token = ? AND (p.expires_at IS NULL OR p.expires_at > NOW()) AND c.archived_at IS NULL');
    $stmt->execute([$token]);
    $client = $stmt->fetch() ?: null;
    if ($client) portal_link_touch('portal_tokens', 'token', $token);
    if ($client && !isset($_SESSION['lang']) && client_lang($client) === 'es') $_SESSION['lang'] = 'es';
}
// No working link: the portal's own page says so and offers a new link. Nothing about any quiz is said.
if (!$client) redirect('portal.php?lang=' . page_lang());

$tz = client_zone($client);
$cid = (int)$client['id'];
$quizId = (int)(is_scalar($_GET['quiz'] ?? 0) ? ($_GET['quiz'] ?? 0) : 0);
$home = 'portal.php?t=' . $token . '&lang=' . page_lang();
$self = 'portal_quiz.php?t=' . $token . '&quiz=' . $quizId . '&lang=' . page_lang();
$caseClosed = str_starts_with((string)$client['status'], 'Closed');
$closedMsg = 'Your training has ended. You can still read your quiz results, but you can no longer answer quizzes. To start training again, contact your instructor.';
$quiz = quiz_portal_load($quizId, $cid);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$notice = null;   // a refusal that is not the client's mistake (a limit), said once at the top
$picked = null;   // the answers to show in the form: what was just sent, else what was saved

if ($post) {
    // A stale form token (the page sat open past the session) brings the client back here with
    // their answers marked again: csrf_check() does that for the portal's pages.
    csrf_check();
    if (!$quiz) { flash_ui('This quiz is no longer available.', 'error'); redirect($home . '#quiz-h'); }
    if ($caseClosed) { flash_ui($closedMsg, 'error'); redirect($self); }
    if ($quiz['status'] !== 'Assigned') { flash_ui('This quiz is closed, so answers can no longer be saved or checked.', 'error'); redirect($self . '&results=1'); }
    $questions = quiz_portal_questions($quizId);
    $raw = [];
    foreach ($questions as $q) { $v = $_POST['q_' . $q['id']] ?? null; if (is_string($v)) $raw[$q['id']] = $v; }
    $picked = quiz_portal_answers($questions, $raw);
    $submit = isset($_POST['check']);
    $limit = quiz_portal_rate($client);
    if ($limit !== '') {
        $notice = $limit === 'day' ? 'You have reached today\'s limit for this. Please try again tomorrow, or contact your instructor.'
            : 'You have saved or checked answers many times in a few minutes. Please wait a few minutes and try again. The answers you chose are still marked below.';
    } else {
        try {
            $missing = [];
            if ($submit) foreach ($questions as $q) if (!isset($picked[$q['id']])) $missing['q_' . $q['id']] = 'Choose an answer.';
            if ($missing) {
                // What was answered so far is kept, so nothing is lost if the page is left now.
                quiz_portal_store($quizId, $client, $picked, false);
                set_form_errors($missing);
            } else {
                quiz_portal_store($quizId, $client, $picked, $submit);
                if ($submit) redirect($self . '&results=1');
                flash_ui('Your answers are saved. You can come back and finish this quiz later.');
                redirect($home . '#quiz-h');
            }
        } catch (DomainException $e) {
            flash_ui($e->getMessage(), 'error');
            redirect($quiz ? $self : $home);
        } catch (Throwable $e) {
            error_log('Quiz answers not saved: ' . get_class($e) . ' code=' . $e->getCode());
            $notice = 'Could not save your answers. Please try again.';
        }
    }
}

record_client_view(null, $cid, 'client portal');
$backLink = '<p class="page-actions back-link"><a class="tap" href="' . h($home) . '#quiz-h"><span aria-hidden="true">&larr; </span>' . t('Back to My training') . '</a></p>';
// The quiz's own words are in the language it was written in, marked so a screen reader changes voice.
$qLang = $quiz ? ' lang="' . ($quiz['language'] === 'es' ? 'es' : 'en') . '"' : '';
$qText = fn(string $s): string => '<span' . $qLang . '>' . nl2br(h($s)) . '</span>';
/** The full stop after an answer shown in a sentence: none when the answer's own text already ends one. */
$stop = fn(string $s): string => preg_match('/[.!?…]\s*$/u', $s) ? '' : '.';
/** A page title with the quiz's name: its Spanish is registered, so the title, the heading and the link in the portal say the same thing. */
$named = function (string $label) use ($quiz): string {
    $title = $label . ': ' . $quiz['title'];
    register_translations([$title => __($label) . ': ' . $quiz['title']]);
    return $title;
};

/* ---- Not this client's, not assigned, or not there: one page for all three ---- */
if (!$quiz) {
    http_response_code(404);
    page_header('Quiz not available');
    echo lang_toggle();
    echo '<div class="card"><h1>' . t('Quiz not available') . '</h1><p>'
        . t('This quiz is not available. It may have been closed or replaced. Your quizzes are listed on your portal page.') . '</p>' . $backLink . '</div>';
    page_footer();
    exit;
}

$attempts = quiz_attempts($quizId, 20);
$wantResults = isset($_GET['results']) || $quiz['status'] === 'Closed' || ($caseClosed && $attempts);

/* ---- The latest checked attempt: read only after the answers were checked ---- */
if ($wantResults && $attempts && !$post) {
    $questions = quiz_questions($quizId);
    $latest = $attempts[0];
    $g = quiz_grade($questions, $latest['answers']);
    // The title names the page ("Quiz results: the quiz", the words of the portal's link to it). The
    // score is in the heading only: a screen reader reads the title when the page loads and then the
    // heading that takes focus, so a score in both was heard twice.
    $heading = sprintf(__('You got %1$d of %2$d right'), $latest['score'], $latest['total']);
    page_header($named('Quiz results'));
    echo lang_toggle();
    ?>
<?= $backLink ?>
<?php // The result is announced once, by moving focus to this heading: nothing on the page is a live region. ?>
<h1 id="quiz-result" tabindex="-1"><?= h($heading) ?>: <span<?= $qLang ?>><?= h((string)$quiz['title']) ?></span></h1>
<?= focus_after_load_script('(document.getElementById("flash-messages")?null:document.getElementById("quiz-result"))') ?>
<p><?= t('Checked on') ?> <?= quiz_portal_when($latest['submitted_at'], true, $tz) ?>.</p>
<?php if ($quiz['status'] === 'Closed'): ?><p><?= t('This quiz is closed. You can read your results, but you can no longer answer it.') ?></p>
<?php elseif ($caseClosed): ?><p><?= t($closedMsg) ?></p><?php endif; ?>
<?php foreach ($g['rows'] as $row): ?>
<section class="card" aria-labelledby="r-<?= (int)$row['id'] ?>">
  <h2 id="r-<?= (int)$row['id'] ?>"><?= h(sprintf(__('Question %1$d of %2$d'), $row['number'], $g['total'])) ?></h2>
  <p><?= $qText($row['prompt']) ?></p>
  <?php // Right or not is said in words, never by colour or a symbol alone. The answer ends its own sentence
  // before the verdict, as on the staff page and in the apps ("Your answer: Down Arrow. Right."): bold is
  // not spoken, so without the full stop "Down Arrow Right." was heard as one answer.
  $chosen = $row['chosen'] ? (string)$row['options'][$row['chosen'] - 1] : ''; $correct = (string)($row['options'][$row['correct'] - 1] ?? ''); ?>
  <p><?php if ($chosen !== ''): ?><?= t('Your answer:') ?> <?= $qText($chosen) ?><?= $stop($chosen) ?><?php else: ?><?= t('You did not answer this question.') ?><?php endif; ?> <strong><?= t($row['right'] ? 'Right.' : 'Not right.') ?></strong><?php if (!$row['right']): ?> <?= t('The right answer:') ?> <?= $qText($correct) ?><?= $stop($correct) ?><?php endif; ?></p>
  <?php if ($row['explanation'] !== ''): ?><p><?= t('Why:') ?> <?= $qText($row['explanation']) ?></p><?php endif; ?>
</section>
<?php endforeach; ?>
<?php if (count($attempts) > 1): ?>
<section class="card" aria-labelledby="earlier-h">
  <h2 id="earlier-h"><?= t('Your earlier attempts') ?></h2>
  <ul><?php foreach (array_slice($attempts, 1) as $a): ?><li><?= quiz_portal_when($a['submitted_at'], true, $tz) ?>: <?= h(sprintf(__('%1$d of %2$d right'), $a['score'], $a['total'])) ?></li><?php endforeach; ?></ul>
</section>
<?php endif; ?>
<div class="page-actions">
  <?php if ($quiz['status'] === 'Assigned' && !$caseClosed): ?><a class="btn btn-primary" href="<?= h($self) ?>"><?= t('Take the quiz again') ?></a><?php endif; ?>
  <a class="btn btn-secondary" href="<?= h($home) ?>#quiz-h"><?= t('Back to My training') ?></a>
</div>
<?php
    page_footer();
    exit;
}

/* ---- The questions: all on one page, one group per question ---- */
$questions = $questions ?? quiz_portal_questions($quizId);
$total = count($questions);
$canAnswer = $quiz['status'] === 'Assigned' && !$caseClosed;
$saved = [];
if ($picked === null) {
    // A form put back after the session lapsed (csrf_check kept it), else what was saved to finish later.
    $old = $GLOBALS['OLD_INPUT'] ?? [];
    $raw = [];
    foreach ($questions as $q) if (is_string($old['q_' . $q['id']] ?? null)) $raw[$q['id']] = $old['q_' . $q['id']];
    $saved = $canAnswer ? quiz_portal_progress($quizId) : [];
    $picked = $raw ? quiz_portal_answers($questions, $raw) : $saved;
}
$title = $named('Practice quiz');
page_header($title);   // page_header() itself starts the title with "Error" when a question was left unanswered
echo lang_toggle();
$labels = []; $anchors = [];
foreach ($questions as $q) { $labels['q_' . $q['id']] = 'Question ' . $q['number']; $anchors['q_' . $q['id']] = 'q-' . $q['id'] . '-1'; }
?>
<?= $backLink ?>
<h1><?= t('Practice quiz') ?>: <span<?= $qLang ?>><?= h((string)$quiz['title']) ?></span></h1>
<?php if (trim((string)($quiz['intro'] ?? '')) !== ''): ?><p><?= $qText((string)$quiz['intro']) ?></p><?php endif; ?>
<p><?= h($total === 1 ? __('This quiz has 1 question.') : sprintf(__('This quiz has %d questions.'), $total)) ?>
 <?= t('There is no time limit. You can save your answers and finish later, and you can take this quiz as many times as you like.') ?><?php if ($quiz['due_date']): ?>
 <?= t('Due:') ?> <?= quiz_portal_when((string)$quiz['due_date'], false) ?>.<?php endif; ?></p>
<?php if ($attempts): ?><p><?= h(sprintf(__('Your latest score: %1$d of %2$d right.'), $attempts[0]['score'], $attempts[0]['total'])) ?> <a class="tap" href="<?= h($self) ?>&amp;results=1"><?= t('See your latest results') ?></a></p><?php endif; ?>
<?php if (!$canAnswer): ?>
<p><?= t($caseClosed ? $closedMsg : 'This quiz is closed. You can read your results, but you can no longer answer it.') ?></p>
<?php else: ?>
<?php if ($notice !== null): // Not something the client got wrong: said plainly, once, by moving focus to it. ?>
<div class="alert alert-info" tabindex="-1" id="form-error-summary"><p><?= t($notice) ?></p></div>
<?= focus_after_load_script('document.getElementById("form-error-summary")') ?>
<?php else: ?><?= form_error_summary($labels, $anchors) ?><?php endif; ?>
<?php if ($saved && !$post && !form_errors()): ?><p><?= t('The answers you saved earlier are marked below.') ?></p><?php endif; ?>
<form method="post" action="<?= h($self) ?>" class="stacked" novalidate>
  <?= csrf_field() ?>
  <?php // An unanswered question's message is tied to the question's group, the way this site ties every
  // radio group's message (the portal's "Are you still using it?" and offered times): the group is marked
  // invalid and described by the message, which stands right after the legend. Nothing is on the radio
  // buttons themselves: a description on each one was read again at every arrow press, and still after an
  // answer was chosen. The summary's link still lands on the first radio button.
  foreach ($questions as $q): $f = 'q_' . $q['id']; ?>
  <fieldset id="q-<?= (int)$q['id'] ?>" role="radiogroup" aria-required="true" <?= field_aria($f) ?>>
    <legend><h2 class="legend-h"><?= h(sprintf(__('Question %1$d of %2$d'), $q['number'], $total)) ?></h2> <span class="hint"><?= t('(required)') ?></span> <?= $qText($q['prompt']) ?></legend>
    <?= field_error($f) ?>
    <?php foreach ($q['options'] as $k => $o): $n = $k + 1; ?>
    <div class="field"><label><input type="radio" id="q-<?= (int)$q['id'] ?>-<?= $n ?>" name="<?= h($f) ?>" value="<?= $n ?>"<?= ($picked[$q['id']] ?? 0) === $n ? ' checked' : '' ?>> <span<?= $qLang ?>><?= h($o) ?></span></label></div>
    <?php endforeach; ?>
  </fieldset>
  <?php endforeach; ?>
  <div class="page-actions">
    <?php // First in the form, so Enter in a group saves and never checks the answers by accident. ?>
    <button type="submit" name="save_later" value="1" class="btn btn-secondary"><?= t('Save and finish later') ?></button>
    <button type="submit" name="check" value="1" class="btn btn-primary"><?= t('Check my answers') ?></button>
  </div>
</form>
<?php endif; ?>
<?php page_footer(); ?>
