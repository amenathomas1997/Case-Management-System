<?php
declare(strict_types=1);
// The AI curriculum generator's lesson plan (4.34.0): its prompt, its limits and how the plan's
// plain text is read back as lessons and skills. Shared by the website (curriculum_ai.php) and the
// app (api.php ai_curriculum), so both draft the same plan for the same request.

/** Most text accepted per request (sent to the AI provider or stored as skills). */
const CURRICULUM_AI_MAX_CHARS = 20000;
/** The reply budget: a whole lesson plan with its steps. */
const CURRICULUM_AI_TOKENS = 4000;
/** The learner levels offered. */
const CURRICULUM_AI_LEVELS = ['Beginner', 'Intermediate', 'Advanced'];

function curriculum_ai_system(): string {
    return ai_system_base() . ' You design training curricula for assistive technology instruction. Produce an ordered lesson plan for the given technology and learner level: '
        . 'a sequence of lessons, each teaching concrete skills a learner can demonstrate. Write it in exactly this plain-text layout, with no preamble or commentary, and a blank line between lessons:'
        . "\nLesson: <short lesson title>"
        . "\nObjectives:\n- <one objective per line, each a single skill the learner can demonstrate, at most 300 characters>"
        . "\nSteps to complete the task:\n1. <numbered, learner-facing steps in order: what the learner does, naming the keystrokes, gestures, settings or app features where relevant (for example the JAWS or VoiceOver command, the braille display key, or the menu in the app)>"
        . "\nHow you know it's done:\n- <one or two success criteria>"
        . ' Keep every objective on one line, and use only those four labels.';
}

/** 4.49.0: a lesson plan never says he or she (the owner's rule for AI drafts, in a plan's own words: it is about any learner, not one client). */
function curriculum_ai_neutral_rule(): string {
    return ' Never use gendered pronouns for anyone: not he, him, his, himself, she, her, hers or herself. '
        . 'Write "the learner" and "the instructor", or "you" in the steps, and repeat those words instead of a pronoun.';
}

/**
 * 4.49.0: the lesson plan, drafted and logged as before, for the website and the app alike. A plan
 * that still uses he, she or another gendered pronoun is asked for once more, naming the words,
 * when there is time and an AI call to spare (as ai_run_neutral() does); the one with fewer is
 * kept. The caller has checked the AI usage limit. Returns ai_generate()'s result with
 * 'gender_warning': what staff are told when some are left, or null.
 */
function curriculum_ai_draft(string $tech, string $level, string $focus, int $userId): array {
    $system = curriculum_ai_system() . curriculum_ai_neutral_rule();
    $prompt = curriculum_ai_prompt($tech, $level, $focus);
    $ask = function (string $sys) use ($prompt, $tech, $focus, $userId): array {
        $started = microtime(true);
        $res = ai_generate($sys, $prompt, CURRICULUM_AI_TOKENS);
        // Outcome, provider time and cut-off are logged as ai_run() logs them.
        ai_log_usage('curriculum', mb_strlen($tech) + mb_strlen($focus), $res['ok'] ? mb_strlen($res['text']) : 0, false, $userId,
            (bool)$res['ok'], (int)round((microtime(true) - $started) * 1000), !empty($res['truncated']));
        return $res;
    };
    $began = microtime(true);
    $res = $ask($system);
    if (!$res['ok'] || !empty($res['truncated'])) return $res + ['gender_warning' => null];
    $found = ai_gendered_words((string)$res['text']);
    if ($found && microtime(true) - $began < AI_NEUTRAL_RETRY_WITHIN && ai_rate_limit($userId)) {
        $again = $ask($system . ' Your last draft used ' . implode(', ', $found) . '. This draft must use none of them.');
        if (!empty($again['ok']) && empty($again['truncated']) && count($left = ai_gendered_words((string)$again['text'])) < count($found)) { $res = $again; $found = $left; }
    }
    return $res + ['gender_warning' => $found ? 'The draft still uses ' . implode(', ', $found) . ': change it to "the learner" or "the instructor" before you create the curriculum.' : null];
}

function curriculum_ai_prompt(string $tech, string $level, string $focus): string {
    return "Technology: {$tech}\nLevel: {$level}\nFocus / notes: " . (trim($focus) ?: '[none]');
}

/**
 * The plan's plain text as lessons: each "Lesson: <title>" block with its
 * Objectives, Steps to complete the task and How you know it's done lines. Text
 * that does not follow the layout gives no lessons (it is then shown as is).
 */
function curriculum_parse_plan(string $text): array {
    $lessons = []; $cur = null; $sect = '';
    foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
        $t = trim($line);
        if ($t === '') continue;
        if (preg_match('/^lesson(?:\s*\d+)?\s*:\s*(.+)$/iu', $t, $m)) {
            if ($cur) $lessons[] = $cur;
            $cur = ['title' => trim($m[1]), 'objectives' => [], 'steps' => [], 'done' => []]; $sect = '';
            continue;
        }
        if ($cur === null) continue;
        if (preg_match('/^objectives?\s*:\s*(.*)$/iu', $t, $m)) { $sect = 'objectives'; $t = trim($m[1]); }
        elseif (preg_match('/^steps(?:\s+to complete the task)?\s*:\s*(.*)$/iu', $t, $m)) { $sect = 'steps'; $t = trim($m[1]); }
        elseif (preg_match('/^how you know it\W?s done\s*:\s*(.*)$/iu', $t, $m)) { $sect = 'done'; $t = trim($m[1]); }
        if ($t === '' || $sect === '') continue;
        $t = preg_replace('/^(?:[-*•]|\d{1,3}[.)])\s+/u', '', $t);
        if ($t !== '') $cur[$sect][] = $t;
    }
    if ($cur) $lessons[] = $cur;
    return $lessons;
}

/** The curriculum's skills from a plan: the objectives, one per line (a lesson with none gives its
 *  title); a reply not in the lesson layout is used line by line. */
function curriculum_skills_text(string $planText): string {
    $lessons = curriculum_parse_plan($planText);
    $lines = [];
    foreach ($lessons as $ls) foreach ($ls['objectives'] ?: [$ls['title']] as $o) $lines[] = $o;
    return $lessons ? implode("\n", $lines) : $planText;
}
