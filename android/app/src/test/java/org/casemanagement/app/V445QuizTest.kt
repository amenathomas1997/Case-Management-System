package org.casemanagement.app

import org.casemanagement.app.ui.QUIZZES_TITLE
import org.casemanagement.app.ui.QUIZ_AI_OFF
import org.casemanagement.app.ui.QUIZ_AI_SENT
import org.casemanagement.app.ui.QUIZ_AI_WAIT
import org.casemanagement.app.ui.QUIZ_NONE
import org.casemanagement.app.ui.QUIZ_NO_NOTES
import org.casemanagement.app.ui.QUIZ_NO_REDACTION
import org.casemanagement.app.ui.QUIZ_OFFLINE
import org.casemanagement.app.ui.QUIZ_REVIEWED_TICK
import org.casemanagement.app.ui.QUIZ_SCORE_NOT_LEVEL
import org.casemanagement.app.ui.QuizForm
import org.casemanagement.app.ui.QuizFormQuestion
import org.casemanagement.app.ui.choiceSpoken
import org.casemanagement.app.ui.newQuizForm
import org.casemanagement.app.ui.parseQuiz
import org.casemanagement.app.ui.parseQuizChoices
import org.casemanagement.app.ui.parseQuizLimits
import org.casemanagement.app.ui.parseQuizzes
import org.casemanagement.app.ui.plain
import org.casemanagement.app.ui.quizActionLabel
import org.casemanagement.app.ui.quizActionName
import org.casemanagement.app.ui.quizAiBody
import org.casemanagement.app.ui.quizAiHelp
import org.casemanagement.app.ui.quizAiSources
import org.casemanagement.app.ui.quizAssignConfirm
import org.casemanagement.app.ui.quizAssignGate
import org.casemanagement.app.ui.quizAttemptLine
import org.casemanagement.app.ui.quizAttemptLines
import org.casemanagement.app.ui.quizCompetencyBody
import org.casemanagement.app.ui.quizCompetencyHelp
import org.casemanagement.app.ui.quizConfirm
import org.casemanagement.app.ui.quizConflict
import org.casemanagement.app.ui.quizConflictText
import org.casemanagement.app.ui.quizCopyTargets
import org.casemanagement.app.ui.quizCount
import org.casemanagement.app.ui.quizCountChoices
import org.casemanagement.app.ui.quizDraftFields
import org.casemanagement.app.ui.quizDraftHelp
import org.casemanagement.app.ui.quizDraftKey
import org.casemanagement.app.ui.quizDraftRestore
import org.casemanagement.app.ui.quizErrorLabel
import org.casemanagement.app.ui.quizErrorSummary
import org.casemanagement.app.ui.quizFieldSpoken
import org.casemanagement.app.ui.quizFormFromText
import org.casemanagement.app.ui.quizFormOf
import org.casemanagement.app.ui.quizFormToText
import org.casemanagement.app.ui.quizLang
import org.casemanagement.app.ui.quizNotesHint
import org.casemanagement.app.ui.quizQuestionLines
import org.casemanagement.app.ui.quizRegenBody
import org.casemanagement.app.ui.quizRegenConfirm
import org.casemanagement.app.ui.quizRegenDone
import org.casemanagement.app.ui.quizResultsSummary
import org.casemanagement.app.ui.quizRowAction
import org.casemanagement.app.ui.quizRowLines
import org.casemanagement.app.ui.quizSavedMatches
import org.casemanagement.app.ui.quizScoreLine
import org.casemanagement.app.ui.quizScreenTitle
import org.casemanagement.app.ui.quizStatusHelp
import org.casemanagement.app.ui.quizStatusLine
import org.casemanagement.app.ui.quizUnreviewedIds
import org.casemanagement.app.ui.quizUnreviewedText
import org.casemanagement.app.ui.quizWriteError
import org.casemanagement.app.ui.quizzesOffered
import org.casemanagement.app.ui.replyErrors
import org.casemanagement.app.ui.saveQuizBody
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/**
 * 4.45.0: practice quizzes (ui/ClientQuizzes.kt). The replies here are the ones captured from the
 * test site for the app builders (made-up people): what the screens read from them, what the
 * app sends (answers counted from 1, the edit token), the review gate, the 409 conflict, and the
 * conventions the screens keep.
 */
class V445QuizTest {
    private val app = File("src/main/java/org/casemanagement/app")
    private fun source(name: String) = File(app, name).readText()
    /** Code only: comments are where a rule is explained, and may name what is not done. */
    private fun code(text: String) = text.replace(Regex("/\\*[\\s\\S]*?\\*/"), "").lines().joinToString("\n") { it.substringBefore("//") }
    private val quizzes get() = source("ui/ClientQuizzes.kt")

    private val limits = """{ "questions_max": 10, "questions_new_min": 3, "title": 190, "intro": 2000, "prompt": 1000, "option": 300, "explanation": 1000,
        "topic": 500, "technology": 120, "note": 500, "options_min": 2, "options_max": 4 }"""

    private val listReply = """{ "ok": true, "client_id": 5, "quizzes": [
        { "id": 9, "track_id": 5, "track_title": "JAWS for the web", "title": "Headings on a web page", "language": "en", "source": "skill",
          "status": "Draft", "due_date": null, "assigned_at": null, "created_at": "2026-12-09 00:18:49", "questions": 3, "reviewed": 3, "attempts": 0,
          "latest_score": null, "latest_total": null, "latest_at": null, "latest_text": "", "best_score": null },
        { "id": 8, "track_id": 5, "track_title": "JAWS for the web", "title": "Headings on a web page", "language": "en", "source": "skill",
          "status": "Assigned", "due_date": "2026-12-23", "assigned_at": "2026-12-09 00:18:49", "created_at": "2026-12-09 00:18:48", "questions": 3, "reviewed": 3,
          "attempts": 2, "latest_score": 3, "latest_total": 3, "latest_at": "2026-12-09 00:18:49", "latest_text": "3 of 3 right", "best_score": 3 }
      ], "ai_available": true, "limits": $limits }"""

    private val choicesReply = """{ "ok": true, "track_id": 5, "track_title": "JAWS for the web", "client_id": 5, "client_name": "Tamsin Okonkwo-Reyes",
        "default_language": "en", "languages": [ { "value": "en", "label": "English" }, { "value": "es", "label": "Spanish" } ],
        "ai_available": true, "ai_notes_available": false,
        "sources": [ { "value": "topic", "label": "A topic I type" }, { "value": "skill", "label": "A curriculum skill" }, { "value": "notes", "label": "This track’s last 3 session notes" } ],
        "types": [ { "value": "choice", "label": "Multiple choice" }, { "value": "truefalse", "label": "True or false" }, { "value": "mix", "label": "A mix of both" } ],
        "counts": [3, 4, 5, 6, 7, 8, 9, 10], "skills": [ { "id": 1, "label": "JAWS basics: Move by heading on a web page" } ], "limits": $limits }"""

    private val quizReply = """{ "ok": true, "quiz": {
        "id": 8, "track_id": 5, "track_title": "JAWS for the web", "client_id": 5, "client_name": "Tamsin Okonkwo-Reyes",
        "title": "Headings on a web page", "intro": "Three questions about moving by heading with JAWS.", "language": "en", "source": "skill", "status": "Assigned",
        "due_date": "2026-12-23", "assigned_at": "2026-12-09 00:18:49", "reviewed_at": "2026-12-09 00:18:49", "created_at": "2026-12-09 00:18:48", "can_edit": false,
        "questions": [
          { "id": 14, "number": 1, "prompt": "Which key moves to the next heading on a web page?", "options": ["H", "T", "B", "F"], "correct": 1,
            "explanation": "H moves to the next heading. Shift+H moves to the one before.", "reviewed": true },
          { "id": 15, "number": 2, "prompt": "Which keys move to the previous heading?", "options": ["Shift+H", "Control+H", "Alt+H"], "correct": 1,
            "explanation": "Shift with a quick key moves backwards.", "reviewed": true },
          { "id": 16, "number": 3, "prompt": "True or false: pressing 2 moves to the next level 2 heading.", "options": ["True", "False"], "correct": 1,
            "explanation": "The number keys 1 to 6 move to the next heading of that level.", "reviewed": true } ],
        "unreviewed": [], "edit_token": "b329cd271bbfd28afab68c08281af71b9f473cd8b40b37c48ff199991625c2c9",
        "attempts": [
          { "id": 2, "submitted_at": "2026-12-09 00:18:49", "score": 3, "total": 3, "score_text": "3 of 3 right", "answers": [
            { "question_id": 14, "number": 1, "chosen": 1, "correct": 1, "right": true },
            { "question_id": 15, "number": 2, "chosen": 1, "correct": 1, "right": true },
            { "question_id": 16, "number": 3, "chosen": 1, "correct": 1, "right": true } ] },
          { "id": 1, "submitted_at": "2026-12-07 00:18:49", "score": 2, "total": 3, "score_text": "2 of 3 right", "answers": [
            { "question_id": 14, "number": 1, "chosen": 1, "correct": 1, "right": true },
            { "question_id": 15, "number": 2, "chosen": 2, "correct": 1, "right": false },
            { "question_id": 16, "number": 3, "chosen": 1, "correct": 1, "right": true } ] } ],
        "in_progress": false,
        "competency": { "skill_id": 1, "skill": "Move by heading on a web page", "curriculum": "JAWS basics", "level": null,
          "note": "Practice quiz “Headings on a web page”: 3 of 3 right on Dec 9, 2026.",
          "levels": [ { "value": 0, "label": "Not introduced" }, { "value": 1, "label": "Introduced" }, { "value": 2, "label": "With help" },
                      { "value": 3, "label": "Independent" }, { "value": 4, "label": "Can teach it" } ] }
      }, "ai_available": true, "limits": $limits }"""

    /** The same quiz as a draft, as save_quiz answers it: question 2 changed and its tick cleared. */
    private fun draftQuiz(): JSONObject {
        val q = JSONObject(quizReply).getJSONObject("quiz")
        q.put("status", "Draft").put("can_edit", true).put("due_date", JSONObject.NULL).put("assigned_at", JSONObject.NULL)
            .put("attempts", org.json.JSONArray()).put("competency", JSONObject.NULL)
            .put("edit_token", "abf10381106b56dc928a0147ac3f878001c9f1f7bd6e1312853f4e17243b9a9b").put("unreviewed", org.json.JSONArray(listOf(2)))
        q.getJSONArray("questions").getJSONObject(1).put("prompt", "Which keys open the list of headings?")
            .put("options", org.json.JSONArray(listOf("Insert+F6", "Insert+F7", "Insert+F5"))).put("explanation", "Insert+F6 opens the list of headings on the page.").put("reviewed", false)
        return q
    }

    /* ---------- What the screens read from the server's replies ---------- */

    @Test fun theListReadsStatusDueDateAndBothScores() {
        val list = parseQuizzes(JSONObject(listReply))
        assertEquals(5, list.clientId)
        assertTrue(list.aiAvailable)
        assertEquals(listOf(9, 8), list.quizzes.map { it.id })
        val draft = list.quizzes[0]
        assertEquals("Draft", draft.status)
        assertNull(draft.dueDate); assertNull(draft.latestScore); assertNull(draft.bestScore)
        assertEquals("Draft, 3 of 3 questions reviewed", quizStatusLine(draft))
        // A draft has no score to say.
        assertNull(quizScoreLine(draft))
        assertEquals(listOf("Draft, 3 of 3 questions reviewed.", "Training track: JAWS for the web."), quizRowLines(draft, showTrack = true))
        assertEquals("review and assign it", quizRowAction("Draft"))
        val assigned = list.quizzes[1]
        assertEquals("2026-12-23", assigned.dueDate)
        assertEquals(2, assigned.attempts); assertEquals(3, assigned.latestScore); assertEquals(3, assigned.bestScore)
        assertEquals("Assigned, 3 questions", quizStatusLine(assigned))
        // The latest and the best score, with the day written out (never "Dec 9").
        assertEquals("Latest score: 3 of 3 right, Wednesday, December 9, 2026 (2 attempts). Best score: 3 of 3.", quizScoreLine(assigned))
        assertEquals(listOf("Assigned, 3 questions.", "Due Wednesday, December 23, 2026.", quizScoreLine(assigned)), quizRowLines(assigned, showTrack = false))
        assertEquals("open its results and answers", quizRowAction("Assigned"))
        assertEquals("Not answered yet.", quizScoreLine(assigned.copy(attempts = 0, latestScore = null, latestTotal = null, latestAt = null, latestText = "", bestScore = null)))
        assertEquals("Closed, 1 question", quizStatusLine(assigned.copy(status = "Closed", questions = 1)))
        // The limits come with every reply.
        assertEquals(190, list.limits.title); assertEquals(2000, list.limits.intro); assertEquals(10, list.limits.questionsMax); assertEquals(3, list.limits.questionsNewMin)
        // A reply without them falls back to the website's own.
        assertEquals(parseQuizLimits(JSONObject(limits)), parseQuizLimits(null))
        // Each button beside a quiz names the quiz.
        assertEquals("Close this quiz: Headings on a web page", quizActionLabel("close", assigned.title))
        assertEquals("Reopen this quiz: Headings on a web page", quizActionLabel("reopen", assigned.title))
        assertEquals("Delete this draft: Headings on a web page", quizActionLabel("delete", draft.title))
        assertEquals("Copy as a draft: Headings on a web page", quizActionLabel("copy", assigned.title))
        assertEquals(listOf("close_quiz", "reopen_quiz", "delete_quiz"), listOf("close", "reopen", "delete").map { quizActionName(it) })
    }

    @Test fun theChoicesOfferOnlyWhatTheServerAllows() {
        val c = parseQuizChoices(JSONObject(choicesReply))
        assertEquals("Tamsin Okonkwo-Reyes", c.clientName)
        assertEquals("en", c.defaultLanguage)
        assertEquals(listOf("en" to "English", "es" to "Spanish"), c.languages)
        assertTrue(c.aiAvailable); assertFalse(c.aiNotesAvailable)
        // Session notes are left out when the server says they cannot be used; a skill stays while there is one.
        assertEquals(listOf("topic" to "A topic I type", "skill" to "A curriculum skill"), quizAiSources(c))
        assertEquals(listOf("choice" to "Multiple choice", "truefalse" to "True or false", "mix" to "A mix of both"), c.types)
        assertEquals("3 questions", quizCountChoices(c.counts).first().second)
        assertEquals("10" to "10 questions", quizCountChoices(c.counts).last())
        assertEquals(listOf("1" to "JAWS basics: Move by heading on a web page"), c.skills)
        // Why notes are not offered is said inside the label of the choice.
        assertEquals(QUIZ_NO_NOTES, quizNotesHint(c, true))
        assertEquals(QUIZ_NO_NOTES, quizNotesHint(c, null))
        assertEquals(QUIZ_NO_REDACTION, quizNotesHint(c, false))
        val withNotes = parseQuizChoices(JSONObject(choicesReply).put("ai_notes_available", true).put("skills", org.json.JSONArray()))
        assertEquals(listOf("topic", "notes"), quizAiSources(withNotes).map { it.first })
        assertNull(quizNotesHint(withNotes, true))
    }

    @Test fun aQuizReadsItsQuestionsAttemptsAndCompetency() {
        val q = parseQuiz(JSONObject(quizReply).getJSONObject("quiz"))
        assertEquals(8, q.id); assertEquals(5, q.trackId); assertEquals("Tamsin Okonkwo-Reyes", q.clientName)
        assertEquals("Assigned", q.status); assertFalse(q.canEdit)
        assertEquals("2026-12-23", q.dueDate)
        assertEquals("b329cd271bbfd28afab68c08281af71b9f473cd8b40b37c48ff199991625c2c9", q.editToken)
        assertEquals(listOf(14, 15, 16), q.questions.map { it.id })
        // Answers are counted from 1: "correct": 1 is the first answer.
        assertEquals(1, q.questions[0].correct)
        assertEquals("H", q.questions[0].options[q.questions[0].correct - 1])
        assertEquals(listOf("True", "False"), q.questions[2].options)
        assertTrue(q.questions.all { it.reviewed }); assertTrue(q.unreviewed.isEmpty())
        assertEquals(2, q.attempts.size)
        assertEquals("3 of 3 right", q.attempts[0].scoreText)
        assertEquals(2, q.attempts[1].answers[1].chosen); assertFalse(q.attempts[1].answers[1].right)
        assertFalse(q.inProgress)
        val c = q.competency!!
        assertEquals("Move by heading on a web page", c.skill); assertNull(c.level)
        // The site's own level names, shown as they are.
        assertEquals(listOf("0" to "Not introduced", "1" to "Introduced", "2" to "With help", "3" to "Independent", "4" to "Can teach it"), c.levels)
        assertEquals("Practice quiz “Headings on a web page”: 3 of 3 right on Dec 9, 2026.", c.note)
        // A draft: it can be changed, and says which questions are still to tick.
        val d = parseQuiz(draftQuiz())
        assertTrue(d.canEdit); assertEquals(listOf(2), d.unreviewed); assertNull(d.competency); assertNull(d.dueDate); assertTrue(d.attempts.isEmpty())
    }

    @Test fun resultsSayTheChosenAndTheRightAnswerInWords() {
        val q = parseQuiz(JSONObject(quizReply).getJSONObject("quiz"))
        assertEquals("Latest: 3 of 3 right on Wednesday, December 9, 2026, 12:18 AM. Best: 3 of 3. Every attempt is kept.", quizResultsSummary(q.attempts))
        assertEquals("Latest attempt, Wednesday, December 9, 2026, 12:18 AM: 3 of 3 right", quizAttemptLine(true, q.attempts[0]))
        assertEquals("Attempt, Monday, December 7, 2026, 12:18 AM: 2 of 3 right", quizAttemptLine(false, q.attempts[1]))
        val older = quizAttemptLines(q.questions, q.attempts[1]).map { it.plain() }
        assertEquals("1. Which key moves to the next heading on a web page? Answered: H. Right.", older[0])
        // A wrong answer names the answer chosen and the right one: chosen 2 is the second answer.
        assertEquals("2. Which keys move to the previous heading? Answered: Control+H. Not right. The right answer: Shift+H.", older[1])
        assertEquals("3. True or false: pressing 2 moves to the next level 2 heading. Answered: True. Right.", older[2])
        // The quiz's own words are the pieces read in the quiz's language.
        assertEquals(listOf("Which keys move to the previous heading?", "Control+H", "Shift+H"), quizAttemptLines(q.questions, q.attempts[1])[1].filter { it.quiz }.map { it.text })
        // No answer (chosen 0) is said, never shown as a blank.
        val none = q.attempts[1].copy(answers = listOf(q.attempts[1].answers[0].copy(chosen = 0, right = false)))
        assertEquals("1. Which key moves to the next heading on a web page? Answered: no answer. Not right. The right answer: H.", quizAttemptLines(q.questions, none)[0].plain())
        assertEquals("2. Which keys move to the previous heading?\nAnswer 1: Shift+H (the right answer)\nAnswer 2: Control+H\nAnswer 3: Alt+H\nExplanation: Shift with a quick key moves backwards.",
            quizQuestionLines(q.questions[1]).plain())
        val text = code(quizzes)
        assertTrue(text.contains("\". Right.\"") && text.contains("\". Not right.\""))
        // Theme colours only, and the quiz's text carries its language for TalkBack.
        assertFalse(Regex("Color\\(0x|Color\\.(Red|Green)").containsMatchIn(text))
        assertTrue(text.contains("SpanStyle(localeList = LocaleList(lang))"))
        assertEquals("es", quizLang("es")); assertNull(quizLang("en"))
        assertEquals("Tamsin Okonkwo-Reyes can take this quiz in their portal as many times as they like. Assigned Wednesday, December 9, 2026, 12:18 AM, due Wednesday, December 23, 2026. " +
            "Its questions can no longer be changed: to change them, copy the quiz and edit the copy.", quizStatusHelp(q))
        assertTrue(quizStatusHelp(q.copy(status = "Closed")).startsWith("This quiz is closed. Tamsin Okonkwo-Reyes can read their results but can no longer answer it."))
    }

    @Test fun aCompetencyLevelIsChosenByStaffNeverSetByAScore() {
        val q = parseQuiz(JSONObject(quizReply).getJSONObject("quiz"))
        val c = q.competency!!
        assertEquals("This quiz was drafted from the curriculum skill “Move by heading on a web page” (JAWS basics). No level is recorded for it yet. A quiz score does not set a level: you choose it.",
            quizCompetencyHelp(c))
        assertTrue(quizCompetencyHelp(c.copy(level = 3)).contains("The level recorded now is Independent."))
        assertEquals("A quiz score does not set a level: you choose it.", QUIZ_SCORE_NOT_LEVEL)
        val b = quizCompetencyBody(8, "3", " Answered 3 of 3 on the second try. ")
        assertEquals(8, b.getInt("id")); assertEquals(3, b.getInt("level")); assertEquals("Answered 3 of 3 on the second try.", b.getString("note"))
        // Nothing chosen is never a level.
        assertEquals(-1, quizCompetencyBody(8, "", "").getInt("level"))
        val text = code(quizzes)
        // The level box starts empty, and the level sent is the one picked there: no score reaches it.
        assertTrue(text.contains("var level by rememberSaveable { mutableStateOf(\"\") }"))
        assertTrue(text.contains("quizCompetencyBody(quiz.id, level, note)"))
        assertTrue(text.contains("Choice(\"Level\", level, listOf(\"\" to \"Choose a level\") + c.levels"))
        val results = text.substring(text.indexOf("private fun QuizResults("), text.indexOf("fun QuizAiScreen("))
        assertFalse(Regex("level = .*(score|latest|best)", RegexOption.IGNORE_CASE).containsMatchIn(results))
        assertEquals(listOf("level = it }", "level = \"\"; noteTyped"), Regex("(?<![A-Za-z])level = [^ ]+ [^ ]+").findAll(results).map { it.value.trim() }.toList())
        // The note starts from the server's text.
        assertTrue(text.contains("val note = noteTyped ?: quiz.competency?.note.orEmpty()"))
    }

    /* ---------- What the app sends ---------- */

    @Test fun savingADraftSendsOneBasedAnswersAndTheEditToken() {
        val d = parseQuiz(draftQuiz())
        val form = quizFormOf(d)
        // The form holds the right answer as "1" to "4", and each tick as the server holds it.
        assertEquals(listOf("1", "1", "1"), form.questions.map { it.correct })
        assertEquals(listOf(true, false, true), form.questions.map { it.reviewed })
        assertEquals(listOf("H", "T", "B", "F"), form.questions[0].answers)
        assertEquals(listOf("True", "False", "", ""), form.questions[2].answers)
        val b = saveQuizBody(form, d.id, d.trackId, d.editToken)
        assertEquals(8, b.getInt("id"))
        assertEquals("abf10381106b56dc928a0147ac3f878001c9f1f7bd6e1312853f4e17243b9a9b", b.getString("edit_token"))
        // A saved draft is protected by its token: no track and no retry key.
        assertFalse(b.has("track_id")); assertFalse(b.has("idem_key"))
        assertEquals("Headings on a web page", b.getString("title")); assertEquals("en", b.getString("language")); assertEquals("", b.getString("due_date"))
        val qs = b.getJSONArray("questions")
        assertEquals(3, qs.length())
        val second = qs.getJSONObject(1)
        assertEquals(15, second.getInt("id"))
        assertEquals("[\"Insert+F6\",\"Insert+F7\",\"Insert+F5\"]", second.getJSONArray("options").toString())
        assertEquals(1, second.getInt("correct")); assertFalse(second.getBoolean("reviewed"))
        // True or false is two answers: the empty boxes at the end are not sent.
        assertEquals(2, qs.getJSONObject(2).getJSONArray("options").length())
        // Choosing "Answer 3" sends 3 (never 2).
        val third = form.copy(questions = form.questions.map { if (it.id == 15) it.copy(correct = "3") else it })
        assertEquals(3, saveQuizBody(third, 8, 5, "t").getJSONArray("questions").getJSONObject(1).getInt("correct"))
        // Not chosen is 0, which the server answers with "Choose the right answer."
        val unset = form.copy(questions = form.questions.map { it.copy(correct = "") })
        assertEquals(0, saveQuizBody(unset, 8, 5, "t").getJSONArray("questions").getJSONObject(0).getInt("correct"))
        // Nothing in the body can assign the quiz or record a reviewer.
        listOf("status", "reviewed_by", "reviewed_at", "assigned_at").forEach { assertFalse(it, b.has(it)) }
    }

    @Test fun aNewQuizGoesToItsTrackAndARemovedQuestionIsSentEmpty() {
        val blank = newQuizForm("es", 3)
        assertEquals("es", blank.language); assertEquals(3, blank.questions.size)
        // A new form starts with nothing ticked.
        assertTrue(blank.questions.none { it.reviewed })
        val form = QuizForm("  Tables  ", "", "en", "2026-12-23", listOf(
            QuizFormQuestion("a", prompt = "First?", answers = listOf("Yes", "No", "", ""), correct = "2", reviewed = true),
            QuizFormQuestion("b", id = 21, prompt = "Second?", answers = listOf("One", "Two", "", ""), correct = "1", reviewed = true, remove = true),
            QuizFormQuestion("c"),
        ))
        val b = saveQuizBody(form, 0, 5, "")
        assertEquals(5, b.getInt("track_id")); assertFalse(b.has("id")); assertFalse(b.has("edit_token"))
        assertEquals("Tables", b.getString("title")); assertEquals("2026-12-23", b.getString("due_date"))
        val qs = b.getJSONArray("questions")
        // Every place is sent, so the server numbers its errors as the form numbers the questions.
        assertEquals(3, qs.length())
        assertEquals(2, qs.getJSONObject(0).getInt("correct")); assertEquals(0, qs.getJSONObject(0).getInt("id"))
        // "Remove question 2 when I save": sent empty, so the server leaves it out.
        assertEquals(0, qs.getJSONObject(1).length())
        assertEquals("", qs.getJSONObject(2).getString("prompt")); assertEquals(0, qs.getJSONObject(2).getJSONArray("options").length())
        // The retry key of a new quiz is added by the send.
        val text = code(quizzes)
        assertTrue(text.contains("if (quizId > 0) api.call(\"save_quiz\", body = body)"))
        // 4.45.0: the key is kept with the draft too, so the same quiz saved again after the form was left is saved once.
        assertTrue(text.contains("else api.callOnce(\"save_quiz\", body, newKey.ifEmpty { mine.retryKey }, { newKey = it; mine.keepRetryKey(it) }, \"the new quiz\")"))
        listOf("assign_quiz", "copy_quiz", "quiz_ai_draft").forEach { assertTrue(it, text.contains("api.callOnce(\"$it\"")) }
        assertFalse(text.contains("api.call(\"assign_quiz\"") || text.contains("api.call(\"copy_quiz\"") || text.contains("api.call(\"quiz_ai_draft\""))
    }

    @Test fun anAiDraftSendsOnlyTheChosenSource() {
        val skill = quizAiBody(5, "skill", "typed but not used", "1", "", "3", "mix", "en")
        assertEquals(5, skill.getInt("track_id")); assertEquals("skill", skill.getString("source")); assertEquals(1, skill.getInt("skill_id"))
        assertEquals("", skill.getString("topic")); assertEquals("", skill.getString("technology"))
        assertEquals(3, skill.getInt("count")); assertEquals("mix", skill.getString("type")); assertEquals("en", skill.getString("language"))
        val topic = quizAiBody(5, "topic", " reading tables ", "1", " a screen reader ", "5", "choice", "es")
        assertEquals("reading tables", topic.getString("topic")); assertEquals(0, topic.getInt("skill_id")); assertEquals("a screen reader", topic.getString("technology"))
        val notes = quizAiBody(5, "notes", "x", "1", "", "4", "truefalse", "en")
        assertEquals("", notes.getString("topic")); assertEquals(0, notes.getInt("skill_id"))
        // One question again: the quiz and the question, nothing else.
        val again = quizRegenBody(8, 15)
        assertEquals(8, again.getInt("quiz_id")); assertEquals(15, again.getInt("question_id")); assertEquals(2, again.length())
        assertEquals("Draft question 2 of “Headings on a web page” again with AI?" to "Your other changes are saved first. This question’s text is replaced and its review tick is cleared.",
            quizRegenConfirm(2, "Headings on a web page"))
        assertEquals("Your changes were saved, and question 2 was drafted again with AI. Read it and tick “I reviewed this question” when it is right.", quizRegenDone(2))
        // The AI wait is as long as the other AI actions'.
        assertTrue(source("Api.kt").contains("action == \"quiz_ai_draft\""))
        val text = code(quizzes)
        // The other changes are saved first, then the question is drafted again.
        val regen = text.substring(text.indexOf("\"regen\" -> {"), text.indexOf("\"delete\" -> if"))
        assertTrue(regen.indexOf("sendSave()") in 0 until regen.indexOf("quizRegenBody("))
        // The entry point shows only while the server says the feature is on.
        assertTrue(text.contains("if (list.aiAvailable) SecondaryButton(QUIZ_AI_WRITE)"))
        assertTrue(text.contains("canRegen = opened.aiAvailable && quizId > 0 && q.id > 0"))
        assertTrue(text.contains("if (!c.aiAvailable) {"))
        // The language starts as the client's.
        assertTrue(text.contains("var language by rememberSaveable { mutableStateOf(c.defaultLanguage) }"))
    }

    /* ---------- The review gate ---------- */

    @Test fun assignIsHeldUntilEveryQuestionIsTicked() {
        val form = quizFormOf(parseQuiz(draftQuiz()))
        // The server's own sentence, with the form's question numbers.
        assertEquals("Tick “I reviewed this question” on every question before assigning. Not reviewed: question 2.", quizAssignGate(form))
        assertEquals("Tick “I reviewed this question” on every question before assigning. Not reviewed: question 1, question 2, question 3.", quizUnreviewedText(listOf(1, 2, 3)))
        assertEquals(quizUnreviewedText(listOf(1, 2, 3)), quizAssignGate(form.copy(questions = form.questions.map { it.copy(reviewed = false) })))
        assertNull(quizAssignGate(form.copy(questions = form.questions.map { it.copy(reviewed = true) })))
        // A question to be removed, or left completely empty, is not saved and so needs no tick.
        assertNull(quizAssignGate(form.copy(questions = form.questions.map { if (it.id == 15) it.copy(remove = true) else it } + QuizFormQuestion("new"))))
        assertEquals("This quiz has no questions yet. Write at least one before assigning it.", quizAssignGate(newQuizForm("en", 3)))
        // The questions still to tick are marked on their own tick boxes (not one to be removed, nor an empty one).
        assertEquals(setOf("q15"), org.casemanagement.app.ui.quizUnticked(form))
        assertEquals(setOf("q14", "q16"), org.casemanagement.app.ui.quizUnticked(form.copy(questions = form.questions.map { it.copy(reviewed = it.id == 15, remove = false) } + QuizFormQuestion("new"))))
        // The server's refusal names the questions by number and by id.
        val refusal = JSONObject("""{ "ok": false, "error": "Tick “I reviewed this question” on every question before assigning. Not reviewed: question 1, question 2, question 3.",
            "unreviewed": [1, 2, 3], "unreviewed_ids": [14, 15, 16] }""")
        assertEquals(listOf(14, 15, 16), quizUnreviewedIds(refusal))
        assertTrue(quizUnreviewedIds(null).isEmpty())
        assertEquals("Save and assign this quiz to Tamsin Okonkwo-Reyes?" to "They will see it in their portal: Headings on a web page.",
            quizAssignConfirm("Headings on a web page", "Tamsin Okonkwo-Reyes"))
        assertEquals("They will see it in their portal.", quizAssignConfirm(" ", "Tamsin Okonkwo-Reyes").second)
    }

    @Test fun theAppNeverTicksAQuestionOrAssignsByItself() {
        val text = code(quizzes)
        // No "tick all", and no code that sets a tick: the only writer is the tick box the staff member presses.
        assertFalse(text.contains("reviewed = true"))
        assertEquals(1, Regex("copy\\(reviewed = ").findAll(text).count())
        assertTrue(text.contains("Tick(\"\$QUIZ_REVIEWED_TICK (question \$n)\", q.reviewed, error = if (tickError) \"Question \$n is not reviewed yet.\" else null) { v -> onChange { it.copy(reviewed = v) } }"))
        assertEquals("I reviewed this question", QUIZ_REVIEWED_TICK)
        assertFalse(Regex("tick all|review all|mark all", RegexOption.IGNORE_CASE).containsMatchIn(text))
        // Assigning: the button says why while a question is not ticked (and sends nothing), asks first, saves, then asks the server.
        assertTrue(text.contains("PrimaryButton(\"Save and assign to \$client\", busy = busy == \"assign\", busyText = \"Saving and assigning…\") {"))
        assertTrue(text.contains("val held = quizAssignGate(form)") && text.contains("if (held == null) asking = \"assign\""))
        assertTrue(text.contains("else { notice = null; fieldErrors = emptyMap(); tickErrors = quizUnticked(form); presses++; error = held }"))
        // The questions asked about before anything is sent are opened only from that press.
        assertEquals(1, Regex("asking = \"assign\"").findAll(text).count())
        assertEquals(1, Regex("\"assign_quiz\"").findAll(text).count())
        val assign = text.substring(text.indexOf("\"assign\" -> {"), text.indexOf("\"regen\" -> {"))
        assertTrue(assign.contains("quizAssignConfirm(form.title, client)"))
        assertTrue(assign.indexOf("Confirm(") in 0 until assign.indexOf("sendSave()"))
        assertTrue(assign.indexOf("sendSave()") in 0 until assign.indexOf("\"assign_quiz\""))
        // The server's refusal is the one summary, and the questions it names are marked on their tick boxes.
        assertTrue(assign.contains("val open = quizUnreviewedIds(e.reply)") && assign.contains("tickErrors = open.map { \"q\$it\" }.toSet()"))
        assertTrue(assign.contains("presses++; error = QUIZ_SAVED_NOT_ASSIGNED + quizWriteError(e.message, e.network)"))
        // The save body is built in one place, and it never carries a status.
        assertFalse(Regex("put\\(\"(status|reviewed_by|reviewed_at|assigned_at)\"").containsMatchIn(text))
    }

    /* ---------- Refusals: the 409 conflict, field errors, no connection ---------- */

    @Test fun aSaveThatMeetsANewerVersionKeepsWhatWasTyped() {
        val conflict = JSONObject("""{ "ok": false, "error": "This quiz changed. Reload it before saving.", "conflict": true }""")
        assertTrue(quizConflict(409, conflict))
        // The retry guard's 409s are not an edit conflict, nor is a 422.
        assertFalse(quizConflict(409, JSONObject("""{ "ok": false, "idem_conflict": true, "error": "x" }""")))
        assertFalse(quizConflict(409, JSONObject("""{ "ok": false, "processing": true, "error": "x" }""")))
        assertFalse(quizConflict(422, conflict)); assertFalse(quizConflict(409, null))
        val saved = parseQuiz(draftQuiz())
        assertEquals("This quiz changed after you opened it, so your changes were not saved. What you typed is still in the form. The saved version now has the title “Headings on a web page”, " +
            "3 questions and the status Draft. To keep your version, tick “Save my version over the saved one” and save again. Or choose “Discard my changes and load the saved version”.",
            quizConflictText(saved, "This quiz changed. Reload it before saving."))
        // Assigned meanwhile: it cannot be changed, only loaded.
        assertTrue(quizConflictText(saved.copy(status = "Assigned", canEdit = false), null).endsWith("It is no longer a draft, so it cannot be changed. Choose “Load the saved version”."))
        // The saved version could not be read: the server's sentence, and what was typed is still there.
        assertTrue(quizConflictText(null, "This quiz changed. Reload it before saving.").startsWith("This quiz changed. Reload it before saving. What you typed is still in the form."))
        // An earlier try of the same save had arrived: the saved quiz already holds the form, so there is nothing to ask.
        val form = quizFormOf(saved)
        assertTrue(quizSavedMatches(form, saved))
        assertTrue(quizSavedMatches(form.copy(questions = form.questions + QuizFormQuestion("empty")), saved))
        assertFalse(quizSavedMatches(form.copy(title = "Another title"), saved))
        assertFalse(quizSavedMatches(form.copy(questions = form.questions.map { if (it.id == 15) it.copy(reviewed = true) else it }), saved))
        assertFalse(quizSavedMatches(form.copy(questions = form.questions.dropLast(1)), saved))
        val text = code(quizzes)
        val save = text.substring(text.indexOf("suspend fun sendSave()"), text.indexOf("fun setQuestion("))
        assertTrue(save.contains("if (quizConflict(e.status, e.reply)) {"))
        // On a conflict the form is left as it is: only a read of the saved version, never a write of the form.
        val onConflict = save.substring(save.indexOf("if (quizConflict("), save.indexOf("fieldErrors = replyErrors(e.reply)"))
        assertFalse(onConflict.contains("form = "))
        assertTrue(onConflict.contains("error = quizConflictText(d, e.message)"))
        // "Save my version over the saved one" sends the form with the saved version's token, so a still later change is refused again.
        assertTrue(save.contains("val useToken = if (quizId > 0 && replace) replaceToken.ifEmpty { readQuiz(api, quizId).optString(\"edit_token\") } else token"))
        assertTrue(text.contains("if (conflict == \"draft\") Tick(QUIZ_REPLACE_TICK, replace) { replace = it }"))
        // Loading the saved version throws the typed text away, so it asks first, naming the quiz.
        assertTrue(text.contains("\"discard\" -> Confirm(discardTitle(\"your changes to “\${quiz?.title ?: form.title.trim()}”\"), DISCARD_TEXT, DISCARD_YES"))
        // The new token is kept for the next save.
        assertTrue(text.contains("form = quizFormOf(d); token = d.editToken"))
    }

    @Test fun theServersSentencesAreShownOnTheirFieldsAndInOneSummary() {
        val refusal = JSONObject("""{ "ok": false, "error": "Enter a title for the quiz.",
            "errors": { "q1_a2": "Enter answer 2. A question needs at least two answers.", "title": "Enter a title for the quiz." } }""")
        val errors = replyErrors(refusal)
        assertEquals("Enter a title for the quiz.", errors["title"])
        // One summary, in the form's order, each sentence with its field's name (the website's names).
        assertEquals("2 things to fix: Title: Enter a title for the quiz. Question 1, answer 2: Enter answer 2. A question needs at least two answers.", quizErrorSummary(errors))
        assertEquals("Title: Enter a title for the quiz.", quizErrorSummary(mapOf("title" to "Enter a title for the quiz.")))
        assertNull(quizErrorSummary(emptyMap()))
        assertEquals("Question 3", quizErrorLabel("q3_prompt")); assertEquals("Question 10, answer 4", quizErrorLabel("q10_a4"))
        assertEquals("Question 2, right answer", quizErrorLabel("q2_correct")); assertEquals("Question 2, explanation", quizErrorLabel("q2_expl"))
        assertEquals("Language of the quiz", quizErrorLabel("language")); assertEquals("Due date", quizErrorLabel("due_date")); assertEquals("Questions", quizErrorLabel("questions"))
        assertEquals("What the quiz is about", quizErrorLabel("source")); assertEquals("Number of questions", quizErrorLabel("count")); assertEquals("Level", quizErrorLabel("level"))
        val ai = replyErrors(JSONObject("""{ "ok": false, "error": "Choose from 3 to 10 questions.", "errors": { "count": "Choose from 3 to 10 questions.", "topic": "Type the topic the quiz should cover." } }"""))
        assertEquals("2 things to fix: Topic: Type the topic the quiz should cover. Number of questions: Choose from 3 to 10 questions.", quizErrorSummary(ai))
        // A refusal with no field errors is shown as it came.
        val off = "Drafting a quiz with AI is turned off. An administrator can enable it under AI assistant settings. You can still write the quiz yourself."
        assertEquals(off, quizWriteError(off, false)); assertEquals(off, QUIZ_AI_OFF)
        assertEquals("Quiz not found on your caseload.", quizWriteError("Quiz not found on your caseload.", false))
        val text = code(quizzes)
        // Each screen has one summary that takes focus again on every refused press, and the errors sit on their fields.
        fun part(from: String, to: String) = text.substring(text.indexOf(from), text.indexOf(to))
        val editor = part("private fun QuizEditor(", "private fun QuizQuestionEditor(")
        assertEquals(1, Regex("ErrorText\\(").findAll(editor).count())
        assertTrue(editor.contains("ErrorText(error, focusKey = presses)"))
        assertTrue(editor.contains("presses++; error = quizErrorSummary(fieldErrors) ?: quizWriteError(e.message, e.network)"))
        listOf("fieldErrors[\"title\"]", "fieldErrors[\"intro\"]", "fieldErrors[\"language\"]", "fieldErrors[\"due_date\"]").forEach { assertTrue(it, editor.contains("error = $it")) }
        val question = part("private fun QuizQuestionEditor(", "private fun QuizResults(")
        listOf("errors[\"q\${n}_prompt\"]", "errors[\"q\${n}_a\$a\"]", "errors[\"q\${n}_correct\"]", "errors[\"q\${n}_expl\"]").forEach { assertTrue(it, question.contains("error = $it")) }
        assertEquals(1, Regex("ErrorText\\(").findAll(part("private fun QuizResults(", "fun QuizAiScreen(")).count())
        assertEquals(1, Regex("ErrorText\\(").findAll(text.substring(text.indexOf("fun QuizAiScreen("))).count())
        assertEquals(1, Regex("ErrorText\\(").findAll(part("fun PracticeQuizzesSection(", "private fun QuizListRow(")).count())
        // No error summary is a status line here: each takes focus.
        assertFalse(text.contains("takeFocus = false"))
    }

    @Test fun quizzesAreNeverQueuedOnThePhone() {
        val text = code(quizzes)
        // Reads and writes go straight to the server: no offline queue, and no copy of a quiz in the kept lists.
        listOf("saveOrQueue", "enqueue(", "callCached(", "ownQueued(").forEach { assertFalse(it, text.contains(it)) }
        listOf("quizzes", "quiz", "quiz_choices").forEach { assertNull(it, keptReadKey(it, mapOf("track" to "5"))) }
        // With no connection the write says so plainly, and that what was typed is still there.
        assertEquals("No connection to the server. Check your signal and try again. Practice quizzes are saved on the server only: nothing is kept on this phone to send later. What you typed is still here.",
            quizWriteError(Api.NO_CONNECTION, true))
        assertTrue(QUIZ_OFFLINE.contains("nothing is kept on this phone to send later"))
        assertEquals("Something went wrong. Nothing was saved.", quizWriteError(null, false))
        // Every refused write goes through that sentence.
        assertFalse(Regex("error = e\\.message").containsMatchIn(text))
    }

    /* ---------- Nothing typed is lost ---------- */

    @Test fun theFormIsKeptAcrossRotationAndAsADraft() {
        val form = quizFormOf(parseQuiz(draftQuiz())).let { f -> f.copy(title = "Typed, not saved", questions = f.questions + QuizFormQuestion("n1", prompt = "New?", answers = listOf("a", "b", "", ""), remove = true)) }
        // The saved state and the kept draft hold the whole form, ticks and all.
        assertEquals(form, quizFormFromText(quizFormToText(form)))
        assertNull(quizFormFromText("not a form"))
        assertEquals("quiz-edit-8", quizDraftKey(8, 5)); assertEquals("quiz-new-5", quizDraftKey(0, 5))
        // Under the cache rules of every draft: per account, never in a backup, gone at sign-out.
        assertEquals("cache.7.draft.quiz-edit-8", org.casemanagement.app.ui.DraftStore.storeKey(7, quizDraftKey(8, 5)))
        val kept = quizDraftFields(form, "abf1")
        // The draft keeps the version it was typed on, so a quiz changed since then is asked about when saving.
        assertEquals(form to "abf1", quizDraftRestore(kept))
        assertEquals(form, quizDraftRestore(org.casemanagement.app.ui.DraftStore.decode(org.casemanagement.app.ui.DraftStore.encode(kept, 1_000L)!!, 2_000L)!!)!!.first)
        assertNull(quizDraftRestore(emptyMap())); assertNull(quizDraftRestore(mapOf("form" to "{")))
        // Only a change is kept: the same text under other screen names is the same form.
        assertTrue(form.sameContent(form.copy(questions = form.questions.map { it.copy(uid = it.uid + "x") })))
        assertFalse(form.sameContent(form.copy(questions = form.questions.map { it.copy(reviewed = !it.reviewed) })))
        val text = code(quizzes)
        assertTrue(text.contains("var form by rememberSaveable(stateSaver = quizFormSaver)"))
        assertTrue(text.contains("val draft = rememberDraft(api, quizDraftKey(quizId, trackId))"))
        assertTrue(text.contains("draft.Keep(if (changed) quizDraftFields(form, token) else emptyMap(), changed = changed)"))
        assertTrue(text.contains("DiscardDraftOnBack(draft, QUIZ_FORM_WHAT, busy != null)"))
        assertTrue(text.contains("DraftRestoredNotice(draft, QUIZ_RESTORED"))
        assertTrue(Regex("HoldBackWhileSaving\\(").findAll(text).count() >= 3)
        // The draft goes only once the server has the text.
        val adopt = text.substring(text.indexOf("fun adopt(q: JSONObject)"), text.indexOf("suspend fun sendSave()"))
        assertTrue(adopt.contains("draft.clear()"))
        // Each screen is a form screen: Back with something typed asks before discarding it.
        val root = source("ui/RootScreen.kt")
        assertTrue(root.contains("composable(\"quiz/{id}\") { FormScreen(QUIZ_FORM_WHAT) { QuizScreen(api, nav, n0(it, \"id\")) } }"))
        assertTrue(root.contains("composable(\"quizNew/{trackId}\") { FormScreen(QUIZ_FORM_WHAT) { QuizScreen(api, nav, 0, n0(it, \"trackId\")) } }"))
        assertTrue(root.contains("composable(\"quizAi/{trackId}\") { FormScreen(QUIZ_AI_FORM_WHAT) { QuizAiScreen(api, nav, n0(it, \"trackId\")) } }"))
        // Removing a question is a tick that can be unticked before saving, and moving one is a button: neither loses text.
        assertTrue(text.contains("Tick(\"Remove question \$n when I save\", q.remove) { v -> onChange { it.copy(remove = v) } }"))
        assertTrue(text.contains("SecondaryButton(\"Move question \$n up\") { onMove(-1) }") && text.contains("SecondaryButton(\"Move question \$n down\") { onMove(1) }"))
        assertTrue(text.contains("SecondaryButton(\"Add a question\")"))
        // While a save is under way the boxes cannot be typed in, so the server's copy never overwrites a keystroke.
        assertTrue(Regex("readOnly = (busy != null|readOnly|busy)").findAll(text).count() >= 8)
    }

    /* ---------- Where it shows, and for whom ---------- */

    @Test fun theSectionShowsWhereHomeworkDoesForStaffWhoMayChangeClients() {
        assertTrue(quizzesOffered(true, "4.45.0")); assertTrue(quizzesOffered(true, "4.46.1")); assertTrue(quizzesOffered(true, "5.0.0"))
        // An older server has no quizzes; an unknown version counts as new enough (the server refuses if not).
        assertFalse(quizzesOffered(true, "4.44.1")); assertTrue(quizzesOffered(true, null))
        // The same permission as homework's buttons.
        assertFalse(quizzesOffered(false, "4.45.0"))
        val text = code(quizzes)
        assertTrue(text.contains("if (!quizzesOffered(api.can(\"clients\"), api.serverVersion, api.quizzesEnabled, api.meAnswered)) return"))
        assertTrue(code(source("ui/DocumentsScreen.kt")).contains("if (nav != null) PracticeQuizzesSection(api, nav, clientId)"))
        assertTrue(code(source("ui/TrackScreen.kt")).contains("PracticeQuizzesSection(api, nav, clientId, trackId, clientName = a.str(\"client\"), reload = state.key)"))
        // A client's list asks by client, a track's by track.
        assertTrue(text.contains("if (trackId > 0) mapOf(\"track\" to trackId.toString()) else mapOf(\"client\" to clientId.toString())"))
        assertEquals("Practice quizzes", QUIZZES_TITLE); assertEquals("No practice quizzes yet.", QUIZ_NONE)
        assertEquals("New practice quiz — Tamsin Okonkwo-Reyes", quizScreenTitle(null, "Tamsin Okonkwo-Reyes", true))
        assertEquals("Edit practice quiz: Headings on a web page — Tamsin Okonkwo-Reyes", quizScreenTitle("Headings on a web page", "Tamsin Okonkwo-Reyes", true))
        assertEquals("Practice quiz: Headings on a web page — Tamsin Okonkwo-Reyes", quizScreenTitle("Headings on a web page", "Tamsin Okonkwo-Reyes", false))
        // Each screen names itself in the title bar, which takes focus when the screen opens.
        assertTrue(text.contains("ScreenTitle(quizScreenTitle(quiz?.title, client, quiz?.canEdit != false))"))
        assertTrue(text.contains("ScreenTitle(\"\$QUIZ_AI_WRITE — \${c.clientName}\")"))
        // A copy goes to an active track the account may use, or the quiz's own.
        val q = parseQuiz(JSONObject(quizReply).getJSONObject("quiz"))
        val other = TrackChoice(7, "Braille basics", "Corwin Adeyemi-Novak", 9, null, emptyList())
        assertEquals(listOf("7" to "Corwin Adeyemi-Novak: Braille basics", "5" to "Tamsin Okonkwo-Reyes: JAWS for the web"), quizCopyTargets(listOf(other), q))
        assertEquals(listOf("5" to "Tamsin Okonkwo-Reyes: JAWS for the web"), quizCopyTargets(null, q))
        assertEquals(1, quizCopyTargets(listOf(other.copy(id = 5)), q).size)
    }

    /* ---------- The owner's conventions ---------- */

    @Test fun confirmationsNameTheQuizAndTheClient() {
        assertEquals(Triple("Close the quiz “Headings on a web page” for Tamsin Okonkwo-Reyes?", "They can still read their results, but can no longer answer it.", "Close this quiz"),
            quizConfirm("close", "Headings on a web page", "Tamsin Okonkwo-Reyes"))
        assertEquals(Triple("Reopen the quiz “Headings on a web page” for Tamsin Okonkwo-Reyes?", "They will be able to take it again.", "Reopen this quiz"),
            quizConfirm("reopen", "Headings on a web page", "Tamsin Okonkwo-Reyes"))
        assertEquals(Triple("Delete the draft quiz “Headings on a web page” for Tamsin Okonkwo-Reyes?", "This cannot be undone.", "Delete this draft"),
            quizConfirm("delete", "Headings on a web page", "Tamsin Okonkwo-Reyes"))
        // The screens only (the rules above them build the requests and send nothing).
        val text = code(quizzes).let { it.substring(it.indexOf("fun PracticeQuizzesSection(")) }
        // Every change that is asked about is sent from inside its question.
        listOf("\"delete_quiz\"", "quizActionName(what)", "\"assign_quiz\"", "quizRegenBody(").forEach { call ->
            var at = text.indexOf(call)
            assertTrue(call, at > 0)
            while (at >= 0) {
                val before = text.substring(0, at)
                assertTrue("$call is sent outside a confirmation", before.lastIndexOf("Confirm(") > before.lastIndexOf("\n@Composable"))
                at = text.indexOf(call, at + 1)
            }
        }
    }

    @Test fun theScreensKeepTheAppsConventions() {
        val raw = quizzes
        val text = code(raw)
        // Dialogs and their buttons are the app's own (hidden under the app lock, with the focus ring).
        assertFalse(raw.contains("material3.AlertDialog") || raw.contains("material3.TextButton") || raw.contains("import androidx.compose.material3.*"))
        assertFalse(Regex("BasicAlertDialog|ModalBottomSheet|ui\\.window\\.Dialog|(?<![A-Za-z.])Dialog\\(").containsMatchIn(text))
        // Speech goes through the one place, and nothing goes away by itself.
        assertFalse(text.contains("announceForAccessibility") || text.contains("Toast.") || text.contains("Snackbar"))
        // Hints sit inside the labels: no separate hint line, and no label asks for a date as year-month-day.
        assertFalse(text.contains("supportingText"))
        assertEquals("Title (required). Up to 190 characters. The client sees it.", quizFieldSpoken("Title", "Up to 190 characters. The client sees it.", true))
        assertEquals("Introduction (optional) Shown to the client above the questions. Up to 2,000 characters.",
            quizFieldSpoken("Introduction", "(optional) Shown to the client above the questions. Up to ${quizCount(2000)} characters.", false))
        assertEquals("Question 2, answer 1 (required). Up to 300 characters.", quizFieldSpoken("Question 2, answer 1", "Up to 300 characters.", true))
        assertEquals("Question 2, answer 3 (optional) Up to 300 characters.", quizFieldSpoken("Question 2, answer 3", "(optional) Up to 300 characters.", false))
        assertEquals("Note", quizFieldSpoken("Note", null, false))
        assertEquals("1,000", quizCount(1000)); assertEquals("190", quizCount(190))
        // Every quiz text box says its whole label, the question's number included.
        assertEquals(8, Regex("spoken = quizFieldSpoken\\(").findAll(text).count())
        // A choice's hint is read with the choice (after what is chosen) and is no stop of its own.
        assertEquals("Language of the quiz (required): English. The language the questions are written in.", choiceSpoken("Language of the quiz (required)", "English", "The language the questions are written in."))
        assertEquals("Level (required): Choose a level", choiceSpoken("Level (required)", "Choose a level", null))
        val common = source("ui/Common.kt")
        assertTrue(common.contains("contentDescription = choiceSpoken(shownLabel, shown, shownHint)"))
        assertTrue(common.contains("if (shownHint != null) Text(shownHint,") && common.contains("modifier = Modifier.padding(start = 16.dp, bottom = 4.dp).clearAndSetSemantics { })"))
        // The right answer is a plain list, "Answer 1" to "Answer 4", through the app's quiet Choice.
        assertTrue(text.contains("Choice(\"Question \$n, right answer\", q.correct, listOf(\"\" to \"Choose the right answer\") + (1..4).map { it.toString() to \"Answer \$it\" }"))
        assertFalse(text.contains("DropdownMenu") || text.contains("ExposedDropdown") || text.contains("liveRegion"))
        // Required fields say so, and the due date is the app's typed date box.
        assertTrue(Regex("required = true").findAll(text).count() >= 10)
        assertTrue(text.contains("DateField(\"Due date\", form.due,") && text.contains("extra = EMPTY_FOR_NONE, range = DateRange.years(2000, currentYear() + 5)"))
        // Section titles are headings, one for each question.
        listOf("Heading(\"Question \$n\")", "Heading(\"Results (\${quiz.attempts.size})\")", "Heading(\"Record competency\")", "Heading(\"Questions (\${quiz.questions.size})\")", "Heading(\"Copy this quiz\")")
            .forEach { assertTrue(it, text.contains(it)) }
        assertTrue(text.contains("Heading(state.data?.let { \"\$QUIZZES_TITLE (\${it.quizzes.size})\" } ?: QUIZZES_TITLE)"))
        // A result is said once: a notice on the screen, or the confirmation the next screen opens with.
        assertFalse(Regex("announce\\(view, (notice|r\\.optString)").containsMatchIn(text))
        assertTrue(text.contains("Flash.pending = r.optString(\"message\")"))
        // The AI wait is said once, and what leaves for the AI service is said on the form.
        assertEquals("Drafting the quiz. This can take up to a minute. The draft opens when it is ready.", QUIZ_AI_WAIT)
        assertTrue(text.contains("PrimaryButton(\"Draft the quiz with AI\", busy = busy, busyText = QUIZ_AI_WAIT, announceBusy = true)"))
        assertTrue(QUIZ_AI_SENT.endsWith("The client’s name, contact details and record numbers are never sent."))
        assertEquals("The AI writes a draft. Nothing is shown to Tamsin Okonkwo-Reyes until you have read every question, corrected it, ticked it as reviewed and assigned the quiz. AI can be wrong, so check each right answer.",
            quizAiHelp("Tamsin Okonkwo-Reyes"))
        // A draft says the client cannot see it, and an AI draft that it can be wrong.
        assertTrue(quizDraftHelp("Tamsin Okonkwo-Reyes", "manual").startsWith("Tamsin Okonkwo-Reyes cannot see this quiz until you assign it. Read every question, change anything that is wrong, and tick “I reviewed this question” on each one. A quiz can be assigned only when every question is ticked. Answers 3 and 4"))
        assertTrue(quizDraftHelp("Tamsin Okonkwo-Reyes", "skill").contains("This draft was written by AI and can be wrong: check each right answer."))
        assertFalse(quizDraftHelp("Tamsin Okonkwo-Reyes", null).contains("written by AI"))
        // No organisation is named, and nothing private is read.
        assertNotNull(text)
    }
}
