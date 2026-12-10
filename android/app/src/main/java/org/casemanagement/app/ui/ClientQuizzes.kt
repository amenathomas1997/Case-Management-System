package org.casemanagement.app.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.intl.LocaleList
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.dp
import androidx.navigation.NavHostController
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.casemanagement.app.Api
import org.casemanagement.app.ApiException
import org.casemanagement.app.TrackChoice
import org.casemanagement.app.objects
import org.casemanagement.app.parseTracks
import org.casemanagement.app.str
import org.json.JSONArray
import org.json.JSONObject
import java.util.Locale

/*
 * 4.45.0: practice quizzes. Staff write a quiz for a client on a training track (by hand, or as a
 * draft written by AI), read every question and tick it as reviewed, and assign it; the client
 * answers it in the client portal (the website only); staff see every attempt. The server holds
 * every rule (public/inc/client_quizzes.php through api.php: quizzes, quiz, quiz_choices,
 * save_quiz, quiz_ai_draft, assign_quiz, close_quiz, reopen_quiz, copy_quiz, delete_quiz,
 * quiz_competency), and its sentences are shown as they come.
 *
 * The review gate is the server's and nothing here works around it: a draft is never shown to the
 * client, only assign_quiz makes it visible, and that is refused until every question is ticked.
 * The app never ticks a question for the staff member (there is no "tick all"): each tick is a
 * tick box they press, an AI draft arrives with none ticked, and drafting one question again
 * clears that question's tick on the server.
 *
 * Answers are numbered from 1 everywhere, as the server numbers them. Quizzes are read from the
 * server and saved to it: nothing is queued on the phone to send later (a save with no connection
 * says so and keeps what was typed in the form).
 */

/* ============================ Rules, wording and request bodies (nothing here touches Android) ============================ */

/** The first server release with practice quizzes: an older one is not shown the section. */
const val QUIZ_SERVER = "4.45"

const val QUIZZES_TITLE = "Practice quizzes"
const val QUIZZES_HELP = "Short quizzes the client takes in their portal, as often as they like. A draft is not shown to the client until every question is ticked as reviewed and the quiz is assigned."
const val QUIZ_WRITE = "Write a practice quiz"
const val QUIZ_AI_WRITE = "Draft a practice quiz with AI"
const val QUIZ_NONE = "No practice quizzes yet."
const val QUIZ_NO_TRACK = "This client has no active training track, so a practice quiz cannot be written yet."
const val QUIZ_TRACKS_NOT_LOADED = "The client’s training tracks could not be loaded, so a track cannot be chosen. Open the training track and write the quiz from there, or try again."
const val QUIZ_TRACKS_LOADING = "The client’s training tracks are still loading. Try again in a moment."
const val QUIZ_REVIEWED_TICK = "I reviewed this question"
const val QUIZ_FORM_HELP = "Answers 3 and 4 are optional (a true or false question has two answers). A question left completely empty is left out when you save."
const val QUIZ_FORM_WHAT = "what you typed in this practice quiz"
const val QUIZ_AI_FORM_WHAT = "what you typed for this AI draft"
const val QUIZ_RESTORED = "Your unsaved changes to this practice quiz were restored."
const val QUIZ_RESTORED_STALE = " The saved quiz has changed since you typed them, so saving will ask which version to keep."
const val QUIZ_AI_RESTORED = "What you typed for this AI draft was restored."
/** Said with a write that found no connection: quizzes are never queued on the phone. */
const val QUIZ_OFFLINE = "Practice quizzes are saved on the server only: nothing is kept on this phone to send later. What you typed is still here."
const val QUIZ_SAVED = "Quiz saved as a draft. The client cannot see it until you assign it."
const val QUIZ_SAVED_NOT_ASSIGNED = "Your changes were saved, but the quiz was not assigned. "
const val QUIZ_SAVED_NOT_REGEN = "Your changes were saved, but the question was not drafted again. "
const val QUIZ_REPLACE_TICK = "Save my version over the saved one"
const val QUIZ_LOAD_SAVED = "Load the saved version"
const val QUIZ_DISCARD_AND_LOAD = "Discard my changes and load the saved version"
const val QUIZ_AI_WAIT = "Drafting the quiz. This can take up to a minute. The draft opens when it is ready."
const val QUIZ_AI_SENT = "What is sent to the AI service: the topic or skill, the technology and the track title. If you choose session notes, the last 3 notes on this track are sent with the client’s name and contact details replaced by placeholders. The client’s name, contact details and record numbers are never sent."
const val QUIZ_AI_OFF = "Drafting a quiz with AI is turned off. An administrator can enable it under AI assistant settings. You can still write the quiz yourself."
const val QUIZ_NO_NOTES = "This track has no session notes yet."
const val QUIZ_NO_REDACTION = "Session notes cannot be used while identifier redaction is turned off in AI assistant settings."
const val QUIZ_COPY_HELP = "The copy is a draft on the track you choose, for this client or another. It has no answers and is not assigned until you assign it."
const val QUIZ_COPY_NEEDS_TRACK = "Choose the track to copy this quiz to."
const val QUIZ_SCORE_NOT_LEVEL = "A quiz score does not set a level: you choose it."

/**
 * Shown only to staff who may change client records, on a server that has practice quizzes.
 * 4.45.0: the server says so itself ([enabled]: me.quizzes_enabled, false while its database has not
 * had the 4.45.0 upgrade): when it says no, the sections are not shown at all, in place of an
 * upgrade error on every client. When it has answered ([answered]) without saying, it is a server
 * from before practice quizzes: not shown. Until it has answered, what it said last time is used
 * ([enabled], kept), and failing that its version (an unknown version counts as new enough).
 */
fun quizzesOffered(canClients: Boolean, serverVersion: String?, enabled: Boolean? = null, answered: Boolean = false): Boolean = when {
    !canClients -> false
    enabled != null -> enabled
    answered -> false
    else -> serverAtLeast(serverVersion, QUIZ_SERVER)
}

/** The sizes the server allows (every list and quiz reply carries them); the built-in ones are the website's. */
data class QuizLimits(
    val questionsMax: Int = 10, val questionsNewMin: Int = 3, val title: Int = 190, val intro: Int = 2000, val prompt: Int = 1000,
    val option: Int = 300, val explanation: Int = 1000, val topic: Int = 500, val technology: Int = 120, val note: Int = 500,
)

fun parseQuizLimits(o: JSONObject?): QuizLimits {
    val d = QuizLimits()
    if (o == null) return d
    fun n(key: String, built: Int) = o.optInt(key, built).takeIf { it > 0 } ?: built
    return QuizLimits(n("questions_max", d.questionsMax), n("questions_new_min", d.questionsNewMin), n("title", d.title), n("intro", d.intro), n("prompt", d.prompt),
        n("option", d.option), n("explanation", d.explanation), n("topic", d.topic), n("technology", d.technology), n("note", d.note))
}

private fun JSONObject.intOrNull(key: String): Int? = if (has(key) && !isNull(key)) optInt(key) else null
private fun JSONObject.textOf(key: String): String = str(key) ?: ""
private fun JSONArray?.ints(): List<Int> = if (this == null) emptyList() else List(length()) { optInt(it) }
private fun JSONArray?.choices(value: String = "value"): List<Pair<String, String>> = objects().map { it.optString(value) to it.optString("label") }

/** One row of a quiz list (quizzes). */
data class QuizRow(
    val id: Int, val trackId: Int, val trackTitle: String, val title: String, val language: String, val source: String, val status: String,
    val dueDate: String?, val assignedAt: String?, val questions: Int, val reviewed: Int, val attempts: Int,
    val latestScore: Int?, val latestTotal: Int?, val latestAt: String?, val latestText: String, val bestScore: Int?,
)

class QuizList(val clientId: Int, val quizzes: List<QuizRow>, val aiAvailable: Boolean, val limits: QuizLimits)

fun parseQuizzes(r: JSONObject): QuizList = QuizList(
    r.optInt("client_id"),
    r.optJSONArray("quizzes").objects().map { q ->
        QuizRow(q.optInt("id"), q.optInt("track_id"), q.textOf("track_title"), q.textOf("title"), q.textOf("language"), q.textOf("source"), q.textOf("status"),
            q.str("due_date"), q.str("assigned_at"), q.optInt("questions"), q.optInt("reviewed"), q.optInt("attempts"),
            q.intOrNull("latest_score"), q.intOrNull("latest_total"), q.str("latest_at"), q.textOf("latest_text"), q.intOrNull("best_score"))
    },
    r.optBoolean("ai_available"), parseQuizLimits(r.optJSONObject("limits")),
)

/** A question as the server holds it: [correct] counts the answers from 1. */
data class QuizQuestion(val id: Int, val number: Int, val prompt: String, val options: List<String>, val correct: Int, val explanation: String, val reviewed: Boolean)

/** One answer of an attempt: [chosen] counts from 1, and is 0 when the question had no answer. */
data class QuizAnswer(val questionId: Int, val number: Int, val chosen: Int, val correct: Int, val right: Boolean)

data class QuizAttempt(val id: Int, val submittedAt: String?, val score: Int, val total: Int, val scoreText: String, val answers: List<QuizAnswer>)

/** For a quiz drafted from a curriculum skill that the client has answered: the skill, its level now and the site's own level names. */
data class QuizCompetency(val skillId: Int, val skill: String, val curriculum: String, val level: Int?, val note: String, val levels: List<Pair<String, String>>)

/** One quiz in full (quiz, and the "quiz" of every reply that changes one). */
data class QuizDetail(
    val id: Int, val trackId: Int, val trackTitle: String, val clientId: Int, val clientName: String, val title: String, val intro: String,
    val language: String, val source: String, val status: String, val dueDate: String?, val assignedAt: String?, val canEdit: Boolean,
    val questions: List<QuizQuestion>, val unreviewed: List<Int>, val editToken: String, val attempts: List<QuizAttempt>, val inProgress: Boolean,
    val competency: QuizCompetency?,
)

fun parseQuiz(q: JSONObject): QuizDetail = QuizDetail(
    q.optInt("id"), q.optInt("track_id"), q.textOf("track_title"), q.optInt("client_id"), q.textOf("client_name"), q.textOf("title"), q.textOf("intro"),
    q.textOf("language"), q.textOf("source"), q.textOf("status"), q.str("due_date")?.take(10), q.str("assigned_at"),
    // A reply that does not say (it always does) is read by the status: only a draft can be changed.
    if (q.has("can_edit")) q.optBoolean("can_edit") else q.optString("status") == "Draft",
    q.optJSONArray("questions").objects().mapIndexed { i, x ->
        QuizQuestion(x.optInt("id"), x.optInt("number", i + 1), x.textOf("prompt"),
            x.optJSONArray("options").let { a -> if (a == null) emptyList() else List(a.length()) { a.optString(it) } },
            x.optInt("correct"), x.textOf("explanation"), x.optBoolean("reviewed"))
    },
    q.optJSONArray("unreviewed").ints(), q.textOf("edit_token"),
    q.optJSONArray("attempts").objects().map { a ->
        QuizAttempt(a.optInt("id"), a.str("submitted_at"), a.optInt("score"), a.optInt("total"),
            a.textOf("score_text").ifEmpty { "${a.optInt("score")} of ${a.optInt("total")} right" },
            a.optJSONArray("answers").objects().map { x -> QuizAnswer(x.optInt("question_id"), x.optInt("number"), x.optInt("chosen"), x.optInt("correct"), x.optBoolean("right")) })
    },
    q.optBoolean("in_progress"),
    q.optJSONObject("competency")?.let { c ->
        QuizCompetency(c.optInt("skill_id"), c.textOf("skill"), c.textOf("curriculum"), c.intOrNull("level"), c.textOf("note"), c.optJSONArray("levels").choices())
    },
)

/** What the "new quiz" and "draft with AI" forms offer for a track (quiz_choices). */
class QuizChoices(
    val trackId: Int, val trackTitle: String, val clientId: Int, val clientName: String, val defaultLanguage: String,
    val languages: List<Pair<String, String>>, val aiAvailable: Boolean, val aiNotesAvailable: Boolean,
    val sources: List<Pair<String, String>>, val types: List<Pair<String, String>>, val counts: List<Int>, val skills: List<Pair<String, String>>,
    val limits: QuizLimits,
    /** 4.45.0: the server's own sentence for why session notes cannot be used (notes_unavailable_reason); null when they can, or it does not say. */
    val notesUnavailableReason: String? = null,
)

val QUIZ_LANGUAGES = listOf("en" to "English", "es" to "Spanish")

fun parseQuizChoices(r: JSONObject): QuizChoices = QuizChoices(
    r.optInt("track_id"), r.textOf("track_title"), r.optInt("client_id"), r.textOf("client_name"), r.textOf("default_language").ifEmpty { "en" },
    r.optJSONArray("languages").choices().ifEmpty { QUIZ_LANGUAGES }, r.optBoolean("ai_available"), r.optBoolean("ai_notes_available"),
    r.optJSONArray("sources").choices(), r.optJSONArray("types").choices(), r.optJSONArray("counts").ints(), r.optJSONArray("skills").choices("id"),
    parseQuizLimits(r.optJSONObject("limits")),
    if (r.isNull("notes_unavailable_reason")) null else r.optString("notes_unavailable_reason").trim().takeIf { it.isNotEmpty() },
)

/**
 * The sources the AI form offers: session notes only when the server says they may be used, a
 * curriculum skill only when there is one to choose.
 */
fun quizAiSources(c: QuizChoices): List<Pair<String, String>> =
    c.sources.filter { (v, _) -> (v != "notes" || c.aiNotesAvailable) && (v != "skill" || c.skills.isNotEmpty()) }

/**
 * Why session notes are not offered, said in the label of "What the quiz is about" (null when they
 * are). 4.45.0: the server's own sentence when it sends one (notes_unavailable_reason: AI off,
 * redaction off, or no notes on the track): it knows which. Only without it, the app's own wording,
 * from what "me" says about identifier redaction ([redaction]; null when it did not say).
 */
fun quizNotesHint(c: QuizChoices, redaction: Boolean?): String? = when {
    c.aiNotesAvailable -> null
    !c.notesUnavailableReason.isNullOrBlank() -> c.notesUnavailableReason
    redaction == false -> QUIZ_NO_REDACTION
    else -> QUIZ_NO_NOTES
}

fun quizCountChoices(counts: List<Int>): List<Pair<String, String>> = counts.map { it.toString() to "$it questions" }

/** quiz_ai_draft for a new draft (the retry key is added by the send). Only the chosen source's own field is sent. */
fun quizAiBody(trackId: Int, source: String, topic: String, skillId: String, technology: String, count: String, type: String, language: String): JSONObject =
    JSONObject().put("track_id", trackId).put("source", source)
        .put("skill_id", if (source == "skill") skillId.toIntOrNull() ?: 0 else 0)
        .put("topic", if (source == "topic") topic.trim() else "")
        .put("technology", technology.trim()).put("count", count.toIntOrNull() ?: 0).put("type", type).put("language", language)

/** quiz_ai_draft for one question drafted again (its tick is cleared by the server). */
fun quizRegenBody(quizId: Int, questionId: Int): JSONObject = JSONObject().put("quiz_id", quizId).put("question_id", questionId)

/* ---------- The form ---------- */

/**
 * One question on the form: [answers] always holds four boxes, [correct] is "" (not chosen) or
 * "1" to "4", and [remove] is "Remove question n when I save". [uid] names the question on this
 * screen only (a saved question's follows its id, so it stays the same when the quiz is read again).
 */
data class QuizFormQuestion(
    val uid: String, val id: Int = 0, val prompt: String = "", val answers: List<String> = listOf("", "", "", ""), val correct: String = "",
    val explanation: String = "", val reviewed: Boolean = false, val remove: Boolean = false,
) {
    /** Nothing typed at all: the server leaves such a question out. */
    val empty: Boolean get() = prompt.isBlank() && answers.all { it.isBlank() } && explanation.isBlank()
}

data class QuizForm(val title: String = "", val intro: String = "", val language: String = "en", val due: String = "", val questions: List<QuizFormQuestion> = emptyList()) {
    /** The same text, choices and ticks in the same order (the questions' screen names aside). */
    fun sameContent(other: QuizForm): Boolean = plain() == other.plain()
    private fun plain() = copy(questions = questions.map { it.copy(uid = "") })
}

fun newQuizUid(): String = "n" + java.util.UUID.randomUUID().toString().take(12)

/** A new quiz's form: the client's language and the fewest questions a new quiz starts with, all empty. Nothing is ticked. */
fun newQuizForm(language: String, questions: Int): QuizForm =
    QuizForm(language = if (language == "es") "es" else "en", questions = List(questions.coerceIn(1, 10)) { QuizFormQuestion(newQuizUid()) })

/** The form of a saved quiz, each tick as the server holds it (an AI draft arrives with none). */
fun quizFormOf(q: QuizDetail): QuizForm = QuizForm(
    q.title, q.intro, if (q.language == "es") "es" else "en", q.dueDate ?: "",
    q.questions.map { x ->
        QuizFormQuestion("q${x.id}", x.id, x.prompt, List(4) { x.options.getOrElse(it) { "" } }, if (x.correct in 1..4) x.correct.toString() else "", x.explanation, x.reviewed)
    }.ifEmpty { listOf(QuizFormQuestion(newQuizUid())) },
)

/** The form as text, for the screen's saved state and the draft kept on the phone. */
fun quizFormToText(f: QuizForm): String = JSONObject().put("title", f.title).put("intro", f.intro).put("language", f.language).put("due", f.due)
    .put("questions", JSONArray(f.questions.map { q ->
        JSONObject().put("uid", q.uid).put("id", q.id).put("prompt", q.prompt).put("answers", JSONArray(q.answers)).put("correct", q.correct)
            .put("explanation", q.explanation).put("reviewed", q.reviewed).put("remove", q.remove)
    })).toString()

/** The form back from [quizFormToText]; null when it cannot be read (then nothing is restored). */
fun quizFormFromText(s: String): QuizForm? = try {
    val o = JSONObject(s)
    val questions = o.optJSONArray("questions").objects().take(10).map { q ->
        val a = q.optJSONArray("answers")
        QuizFormQuestion(q.optString("uid").ifEmpty { newQuizUid() }, q.optInt("id"), q.optString("prompt"), List(4) { a?.optString(it).orEmpty() },
            q.optString("correct").takeIf { it in listOf("1", "2", "3", "4") } ?: "", q.optString("explanation"), q.optBoolean("reviewed"), q.optBoolean("remove"))
    }
    QuizForm(o.optString("title"), o.optString("intro"), if (o.optString("language") == "es") "es" else "en", o.optString("due"),
        questions.ifEmpty { listOf(QuizFormQuestion(newQuizUid())) })
} catch (e: Exception) { null }

/** Where a quiz form's unsaved text is kept on the phone (DraftStore): one for each saved draft, one for a new quiz on each track. */
fun quizDraftKey(quizId: Int, trackId: Int): String = if (quizId > 0) "quiz-edit-$quizId" else "quiz-new-$trackId"

/** What is kept: the form, and the version of the saved quiz it was typed on ("" for a new quiz). */
fun quizDraftFields(form: QuizForm, token: String): Map<String, String> = mapOf("form" to quizFormToText(form), "token" to token)

/** The kept form and the version it was typed on, or null when there is none to put back. */
fun quizDraftRestore(kept: Map<String, String>): Pair<QuizForm, String>? =
    kept["form"]?.takeIf { it.isNotBlank() }?.let { quizFormFromText(it) }?.let { it to kept["token"].orEmpty() }

/** One question as save_quiz takes it: its answers without the empty boxes at the end, and the right answer counted from 1 (0: not chosen). */
fun quizQuestionBody(q: QuizFormQuestion): JSONObject = JSONObject().put("id", q.id).put("prompt", q.prompt.trim())
    .put("options", JSONArray(q.answers.take(4).map { it.trim() }.dropLastWhile { it.isEmpty() }))
    .put("correct", q.correct.toIntOrNull()?.takeIf { it in 1..4 } ?: 0).put("explanation", q.explanation.trim()).put("reviewed", q.reviewed)

/**
 * save_quiz: a saved draft goes with the [editToken] it was opened with, a new one with its track
 * (the send adds its retry key). The questions are the whole list in the form's order; one ticked
 * for removal is sent empty, as the website sends it, so the server leaves it out and still
 * numbers its errors as the form numbers the questions. Nothing here can assign a quiz.
 */
fun saveQuizBody(form: QuizForm, quizId: Int, trackId: Int, editToken: String): JSONObject {
    val b = JSONObject()
    if (quizId > 0) b.put("id", quizId).put("edit_token", editToken) else b.put("track_id", trackId)
    return b.put("title", form.title.trim()).put("intro", form.intro.trim()).put("language", form.language).put("due_date", form.due.trim())
        .put("questions", JSONArray(form.questions.map { if (it.remove) JSONObject() else quizQuestionBody(it) }))
}

/** The server's sentence for questions not yet ticked. */
fun quizUnreviewedText(numbers: List<Int>): String =
    "Tick “I reviewed this question” on every question before assigning. Not reviewed: " + numbers.joinToString(", ") { "question $it" } + "."

/**
 * Why the form cannot be assigned yet, or null when every question that will be saved is ticked.
 * The numbers are the form's. This only says it sooner: the server refuses the same.
 */
fun quizAssignGate(form: QuizForm): String? {
    val kept = form.questions.mapIndexedNotNull { i, q -> if (q.remove || q.empty) null else (i + 1) to q }
    if (kept.isEmpty()) return "This quiz has no questions yet. Write at least one before assigning it."
    val open = kept.filter { !it.second.reviewed }.map { it.first }
    return if (open.isEmpty()) null else quizUnreviewedText(open)
}

/** The screen names of the questions that will be saved and are not ticked yet: each is marked on its tick box. */
fun quizUnticked(form: QuizForm): Set<String> = form.questions.filter { !it.remove && !it.empty && !it.reviewed }.map { it.uid }.toSet()

/** The ids of the questions assign_quiz (or reopen_quiz) named as not reviewed. */
fun quizUnreviewedIds(reply: JSONObject?): List<Int> = reply?.optJSONArray("unreviewed_ids").ints().filter { it > 0 }

/** save_quiz refused because the quiz was saved from somewhere else since it was opened. */
fun quizConflict(status: Int, reply: JSONObject?): Boolean = status == 409 && reply?.optBoolean("conflict") == true

/**
 * Whether the saved quiz already holds what the form would save (an earlier try of this save
 * arrived though its reply was lost): then there is no conflict to ask about.
 */
fun quizSavedMatches(form: QuizForm, saved: QuizDetail): Boolean {
    val mine = form.questions.filter { !it.remove && !it.empty }
    if (form.title.trim() != saved.title || form.intro.trim() != saved.intro.trim() || form.language != saved.language || form.due.trim() != (saved.dueDate ?: "")) return false
    if (mine.size != saved.questions.size) return false
    return mine.zip(saved.questions).all { (m, s) ->
        m.prompt.trim() == s.prompt.trim() && m.answers.map { it.trim() }.dropLastWhile { it.isEmpty() } == s.options &&
            (m.correct.toIntOrNull() ?: 0) == s.correct && m.explanation.trim() == s.explanation.trim() && m.reviewed == s.reviewed
    }
}

/** What is said when a save met a newer saved version ([saved]: that version, when it could be read). */
fun quizConflictText(saved: QuizDetail?, serverMessage: String?): String {
    if (saved == null) return (serverMessage?.takeIf { it.isNotBlank() } ?: "This quiz changed. Reload it before saving.") +
        " What you typed is still in the form. To keep your version, tick “$QUIZ_REPLACE_TICK” and save again. Or choose “$QUIZ_DISCARD_AND_LOAD”."
    val n = saved.questions.size
    return "This quiz changed after you opened it, so your changes were not saved. What you typed is still in the form. The saved version now has the title “${saved.title}”, " +
        "$n question${if (n == 1) "" else "s"} and the status ${saved.status}. " +
        if (saved.canEdit) "To keep your version, tick “$QUIZ_REPLACE_TICK” and save again. Or choose “$QUIZ_DISCARD_AND_LOAD”."
        else "It is no longer a draft, so it cannot be changed. Choose “$QUIZ_LOAD_SAVED”."
}

/** A refused write as it is shown: the server's sentence as it came; with no connection, also that nothing is kept to send later. */
fun quizWriteError(message: String?, network: Boolean): String {
    val m = message?.takeIf { it.isNotBlank() } ?: "Something went wrong. Nothing was saved."
    return if (network) "$m $QUIZ_OFFLINE" else m
}

/** The name of the field an error belongs to, as the website's error summary names it. */
fun quizErrorLabel(key: String): String {
    Regex("^q(\\d+)_(prompt|a([1-4])|correct|expl)$").matchEntire(key)?.let { m ->
        val n = m.groupValues[1]
        return when (m.groupValues[2]) {
            "prompt" -> "Question $n"
            "correct" -> "Question $n, right answer"
            "expl" -> "Question $n, explanation"
            else -> "Question $n, answer ${m.groupValues[3]}"
        }
    }
    return mapOf("title" to "Title", "intro" to "Introduction", "language" to "Language of the quiz", "due_date" to "Due date", "questions" to "Questions",
        "source" to "What the quiz is about", "topic" to "Topic", "skill_id" to "Curriculum skill", "technology" to "Technology",
        "count" to "Number of questions", "type" to "Kind of question", "level" to "Level", "note" to "Note", "to_track" to "Copy to")[key] ?: key
}

/** Where a field stands on its form, so the summary lists the errors in the order the fields come. */
fun quizErrorRank(key: String): Int {
    val top = listOf("title", "intro", "language", "due_date", "source", "topic", "skill_id", "technology", "count", "type", "level", "note", "to_track", "questions")
    Regex("^q(\\d+)_(.+)$").matchEntire(key)?.let { m ->
        val part = listOf("prompt", "a1", "a2", "a3", "a4", "correct", "expl").indexOf(m.groupValues[2]).let { if (it < 0) 9 else it }
        return 100 + (m.groupValues[1].toIntOrNull() ?: 0) * 10 + part
    }
    return top.indexOf(key).let { if (it < 0) 99 else it }
}

/** The one summary of a refused save: each of the server's sentences with its field's name, in the form's order. Null when there are none. */
fun quizErrorSummary(errors: Map<String, String>): String? =
    errorSummary(errors.entries.sortedBy { quizErrorRank(it.key) }.map { quizErrorLabel(it.key) + ": " + it.value })

/** A number as the website writes it in a hint: 2,000. */
fun quizCount(n: Int): String = String.format(Locale.US, "%,d", n)

/**
 * A quiz field's spoken label with its hint inside it (no stop of its own):
 * "Question 2, answer 1 (required). Up to 300 characters.", "Introduction (optional) Shown to the client above the questions."
 */
fun quizFieldSpoken(label: String, hint: String?, required: Boolean): String {
    val name = if (required) "$label (required)" else label
    val h = hint?.trim().orEmpty()
    return when {
        h.isEmpty() -> name
        h.startsWith("(") -> "$name $h"
        else -> "$name. $h"
    }
}

/* ---------- The list ---------- */

/** "Draft, 2 of 3 questions reviewed", "Assigned, 3 questions". */
fun quizStatusLine(q: QuizRow): String =
    if (q.status == "Draft") "Draft, ${q.reviewed} of ${q.questions} question${if (q.questions == 1) "" else "s"} reviewed"
    else "${q.status}, ${q.questions} question${if (q.questions == 1) "" else "s"}"

/** The latest and the best score of an assigned or closed quiz, in words; null for a draft. */
fun quizScoreLine(q: QuizRow): String? = when {
    q.status == "Draft" -> null
    q.attempts <= 0 -> "Not answered yet."
    else -> "Latest score: ${q.latestText.ifEmpty { "${q.latestScore ?: 0} of ${q.latestTotal ?: 0} right" }}, ${dayText(q.latestAt)} " +
        "(${q.attempts} attempt${if (q.attempts == 1) "" else "s"}). Best score: ${q.bestScore ?: q.latestScore ?: 0} of ${q.latestTotal ?: 0}."
}

/** A list row's lines under the title: status, due date, scores, and the track when the list is a client's. */
fun quizRowLines(q: QuizRow, showTrack: Boolean): List<String> = listOfNotNull(
    quizStatusLine(q) + ".", q.dueDate?.let { "Due " + dayText(it) + "." }, quizScoreLine(q),
    q.trackTitle.takeIf { showTrack && it.isNotBlank() }?.let { "Training track: $it." },
)

/** What pressing a list row does, said by TalkBack after the row. */
fun quizRowAction(status: String): String = if (status == "Draft") "review and assign it" else "open its results and answers"

/** The buttons beside a quiz, each naming the quiz it acts on. */
fun quizActionLabel(what: String, title: String): String = when (what) {
    "close" -> "Close this quiz: $title"
    "reopen" -> "Reopen this quiz: $title"
    "delete" -> "Delete this draft: $title"
    else -> "Copy as a draft: $title"
}

/** The question asked before closing, reopening or deleting (the website's words): its title, its text and its Yes button. */
fun quizConfirm(what: String, title: String, client: String): Triple<String, String, String> = when (what) {
    "close" -> Triple("Close the quiz “$title” for $client?", "They can still read their results, but can no longer answer it.", "Close this quiz")
    "reopen" -> Triple("Reopen the quiz “$title” for $client?", "They will be able to take it again.", "Reopen this quiz")
    else -> Triple("Delete the draft quiz “$title” for $client?", "This cannot be undone.", "Delete this draft")
}

fun quizActionName(what: String): String = when (what) { "close" -> "close_quiz"; "reopen" -> "reopen_quiz"; else -> "delete_quiz" }

/** The question asked before assigning: it names the client and the quiz. */
fun quizAssignConfirm(title: String, client: String): Pair<String, String> =
    "Save and assign this quiz to $client?" to "They will see it in their portal" + (title.trim().takeIf { it.isNotEmpty() }?.let { ": $it" } ?: "") + "."

/** The question asked before a question is drafted again: it names the question and the quiz. */
fun quizRegenConfirm(n: Int, title: String): Pair<String, String> =
    "Draft question $n of “$title” again with AI?" to "Your other changes are saved first. This question’s text is replaced and its review tick is cleared."

fun quizRegenDone(n: Int?): String =
    "Your changes were saved, and " + (if (n != null) "question $n was" else "the question was") + " drafted again with AI. Read it and tick “$QUIZ_REVIEWED_TICK” when it is right."

/* ---------- One quiz ---------- */

/** The screen's own title, the client named. */
fun quizScreenTitle(quizTitle: String?, client: String, draft: Boolean): String = when {
    quizTitle == null -> "New practice quiz — $client"
    draft -> "Edit practice quiz: $quizTitle — $client"
    else -> "Practice quiz: $quizTitle — $client"
}

fun quizWhoLine(client: String, track: String, status: String?): String =
    "Client: $client. Training track: $track." + (status?.takeIf { it.isNotBlank() }?.let { " Status: $it." } ?: "")

/** What a draft's screen says first: the client cannot see it, and every question is read and ticked before it can be assigned. */
fun quizDraftHelp(client: String, source: String?): String =
    "$client cannot see this quiz until you assign it. Read every question, change anything that is wrong, and tick “$QUIZ_REVIEWED_TICK” on each one. " +
        "A quiz can be assigned only when every question is ticked." +
        (if (source != null && source.isNotEmpty() && source != "manual") " This draft was written by AI and can be wrong: check each right answer." else "") + " " + QUIZ_FORM_HELP

fun quizAiHelp(client: String): String =
    "The AI writes a draft. Nothing is shown to $client until you have read every question, corrected it, ticked it as reviewed and assigned the quiz. AI can be wrong, so check each right answer."

/** A date and time written out, with its year ("Wednesday, December 9, 2026, 12:18 AM"). */
fun quizWhen(stamp: String?): String = listOf(dayText(stamp), timeText(stamp)).filter { it.isNotBlank() }.joinToString(", ")

/** What an assigned or closed quiz's screen says first. */
fun quizStatusHelp(q: QuizDetail): String =
    (if (q.status == "Assigned") "${q.clientName} can take this quiz in their portal as many times as they like."
    else "This quiz is closed. ${q.clientName} can read their results but can no longer answer it.") +
        (q.assignedAt?.let { " Assigned " + quizWhen(it) + (q.dueDate?.let { d -> ", due " + dayText(d) } ?: "") + "." } ?: "") +
        " Its questions can no longer be changed: to change them, copy the quiz and edit the copy."

/** "Latest: 3 of 3 right on …. Best: 3 of 3. Every attempt is kept." ([attempts] newest first). */
fun quizResultsSummary(attempts: List<QuizAttempt>): String {
    val latest = attempts.firstOrNull() ?: return ""
    return "Latest: ${latest.scoreText} on ${quizWhen(latest.submittedAt)}. Best: ${attempts.maxOf { it.score }} of ${latest.total}. Every attempt is kept."
}

fun quizAttemptLine(latest: Boolean, a: QuizAttempt): String = (if (latest) "Latest attempt" else "Attempt") + ", " + quizWhen(a.submittedAt) + ": " + a.scoreText

/** A piece of a line: [quiz] marks the quiz's own text (read in the quiz's language), the rest is the app's. */
data class QuizSeg(val text: String, val quiz: Boolean = false)

fun List<QuizSeg>.plain(): String = joinToString("") { it.text }

/**
 * One line for each question of an attempt: the question, the answer chosen and the right
 * answer, always in words ("Right." or "Not right."), never by colour or a mark alone.
 */
fun quizAttemptLines(questions: List<QuizQuestion>, a: QuizAttempt): List<List<QuizSeg>> = a.answers.map { x ->
    val q = questions.firstOrNull { it.id == x.questionId } ?: questions.firstOrNull { it.number == x.number }
    val chosen = q?.options?.getOrNull(x.chosen - 1)
    buildList {
        add(QuizSeg("${x.number}. "))
        if (q != null) { add(QuizSeg(q.prompt, quiz = true)); add(QuizSeg(" ")) }
        add(QuizSeg("Answered: "))
        if (x.chosen >= 1 && chosen != null) add(QuizSeg(chosen, quiz = true)) else add(QuizSeg(if (x.chosen >= 1) "answer ${x.chosen}" else "no answer"))
        add(QuizSeg(if (x.right) ". Right." else ". Not right."))
        if (!x.right) {
            add(QuizSeg(" The right answer: "))
            q?.options?.getOrNull(x.correct - 1)?.let { add(QuizSeg(it, quiz = true)) } ?: add(QuizSeg("answer ${x.correct}"))
            add(QuizSeg("."))
        }
    }
}

/** A question as staff read it: its answers numbered from 1, the right one said in words, and its explanation. */
fun quizQuestionLines(q: QuizQuestion): List<QuizSeg> = buildList {
    add(QuizSeg("${q.number}. ")); add(QuizSeg(q.prompt, quiz = true))
    q.options.forEachIndexed { i, o ->
        add(QuizSeg("\nAnswer ${i + 1}: ")); add(QuizSeg(o, quiz = true))
        if (i + 1 == q.correct) add(QuizSeg(" (the right answer)"))
    }
    if (q.explanation.isNotBlank()) { add(QuizSeg("\nExplanation: ")); add(QuizSeg(q.explanation, quiz = true)) }
}

fun quizCompetencyHelp(c: QuizCompetency): String =
    "This quiz was drafted from the curriculum skill “${c.skill}” (${c.curriculum}). " +
        (if (c.level == null) "No level is recorded for it yet." else "The level recorded now is " + (c.levels.firstOrNull { it.first == c.level.toString() }?.second ?: c.level.toString()) + ".") +
        " " + QUIZ_SCORE_NOT_LEVEL

/** quiz_competency: the level the staff member chose (never one worked out from a score) and their note. */
fun quizCompetencyBody(quizId: Int, level: String, note: String): JSONObject =
    JSONObject().put("id", quizId).put("level", level.trim().toIntOrNull() ?: -1).put("note", note.trim())

/** The tracks a quiz can be copied to: the active ones this account may use, and the quiz's own. */
fun quizCopyTargets(tracks: List<TrackChoice>?, q: QuizDetail): List<Pair<String, String>> {
    val list = (tracks ?: emptyList()).map { it.id.toString() to (if (it.client.isBlank()) it.title else it.client + ": " + it.title) }
    return if (list.any { it.first == q.trackId.toString() }) list else list + (q.trackId.toString() to q.clientName + ": " + q.trackTitle)
}

/** The quiz's own text is marked with its language for TalkBack when it is not English, as the website marks it with lang. */
fun quizLang(language: String?): String? = if (language == "es") "es" else null

/* ============================ Screens ============================ */

private val quizFormSaver = Saver<QuizForm, String>(save = { quizFormToText(it) }, restore = { quizFormFromText(it) })

private val idSetSaver = Saver<Set<Int>, String>(save = { org.casemanagement.app.idsToText(it) }, restore = { org.casemanagement.app.idsFromText(it) })

private fun segText(segs: List<QuizSeg>, lang: String?): AnnotatedString = buildAnnotatedString {
    segs.forEach { s -> if (s.quiz && !lang.isNullOrBlank()) withStyle(SpanStyle(localeList = LocaleList(lang))) { append(s.text) } else append(s.text) }
}

private fun quizRoute(kind: String, trackId: Int): String = if (kind == "ai") "quizAi/$trackId" else "quizNew/$trackId"

/**
 * The "Practice quizzes" section, where homework is shown: on a client's Documents and homework
 * (every track's quizzes: [trackId] 0) and on a training track (that track's). Each quiz is one
 * row (status, due date, latest and best score) that opens it, with its own buttons after it,
 * each naming the quiz. [clientName] is for the questions asked before a change; [reload] changes
 * when the screen around it is refreshed.
 */
@Composable
fun PracticeQuizzesSection(api: Api, nav: NavHostController, clientId: Int, trackId: Int = 0, clientName: String? = null, reload: Any? = null) {
    if (!quizzesOffered(api.can("clients"), api.serverVersion, api.quizzesEnabled, api.meAnswered)) return
    val state = rememberLoaded(clientId, trackId) {
        parseQuizzes(api.call("quizzes", if (trackId > 0) mapOf("track" to trackId.toString()) else mapOf("client" to clientId.toString())))
    }
    // The screen around it was refreshed: the list is read again, and stays shown meanwhile.
    val seen = remember { arrayOf(reload) }
    LaunchedEffect(reload) { if (seen[0] != reload) { seen[0] = reload; state.reload() } }
    // On a client's record a new quiz needs one of the client's active tracks (null: they could not be read).
    val tracks = rememberLoaded<List<TrackChoice>?>(clientId, trackId) {
        if (trackId > 0) emptyList() else try { parseTracks(api.call("tracks")).filter { it.clientId == clientId } } catch (e: ApiException) { if (e.status == 401) throw e; null }
    }
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    var busy by remember { mutableStateOf(false) }
    var askId by rememberSaveable { mutableIntStateOf(0) }
    var askWhat by rememberSaveable { mutableStateOf("") }
    var pickFor by rememberSaveable { mutableStateOf("") }
    val scope = rememberCoroutineScope()
    // The client's name for the questions asked: the screen's own, else the name on one of the client's tracks.
    val who = clientName?.takeIf { it.isNotBlank() } ?: tracks.data?.firstOrNull()?.client?.takeIf { it.isNotBlank() } ?: "this client"

    fun start(kind: String) {
        error = null
        if (trackId > 0) { nav.navigate(quizRoute(kind, trackId)); return }
        val own = tracks.data
        when {
            own == null -> { presses++; error = if (tracks.loading) QUIZ_TRACKS_LOADING else QUIZ_TRACKS_NOT_LOADED }
            own.isEmpty() -> { presses++; error = QUIZ_NO_TRACK }
            own.size == 1 -> nav.navigate(quizRoute(kind, own[0].id))
            else -> pickFor = kind
        }
    }

    Heading(state.data?.let { "$QUIZZES_TITLE (${it.quizzes.size})" } ?: QUIZZES_TITLE)
    Show(state, "practice quizzes") { list ->
        Text(QUIZZES_HELP)
        NoticeText(notice)
        ErrorText(error, focusKey = presses)
        SecondaryButton(QUIZ_WRITE) { start("new") }
        // Only while the server says AI drafting of quizzes is on.
        if (list.aiAvailable) SecondaryButton(QUIZ_AI_WRITE) { start("ai") }
        if (list.quizzes.isEmpty()) Text(QUIZ_NONE)
        list.quizzes.forEach { q ->
            key(q.id) {
                QuizListRow(q, showTrack = trackId == 0) { nav.navigate("quiz/${q.id}") }
                val what = when (q.status) { "Draft" -> "delete"; "Assigned" -> "close"; else -> "reopen" }
                SecondaryButton(quizActionLabel(what, q.title)) { askWhat = what; askId = q.id }
            }
        }
    }

    state.data?.quizzes?.firstOrNull { askId != 0 && it.id == askId }?.let { q ->
        val what = askWhat
        val (title, text, yes) = quizConfirm(what, q.title, who)
        Confirm(title, text, yes, {
            if (busy) return@Confirm
            busy = true; error = null; notice = null
            scope.launch {
                try {
                    // Sent now or not at all: a quiz change is never kept on the phone to send later.
                    notice = api.call(quizActionName(what), body = JSONObject().put("id", q.id)).optString("message").ifEmpty { "Done." }
                    state.reload()
                } catch (e: ApiException) { presses++; error = quizWriteError(e.message, e.network) } finally { busy = false }
            }
        }, { askId = 0 }, no = if (what == "delete") "Keep the draft" else "Cancel")
    }
    if (pickFor.isNotEmpty()) AlertDialog(
        onDismissRequest = { pickFor = "" },
        title = { Text((if (pickFor == "ai") QUIZ_AI_WRITE else QUIZ_WRITE) + ": choose the training track", modifier = Modifier.semantics { heading() }) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                tracks.data.orEmpty().forEach { t ->
                    TextButton(onClick = { val kind = pickFor; pickFor = ""; nav.navigate(quizRoute(kind, t.id)) }) { Text(t.title) }
                }
            }
        },
        confirmButton = { TextButton(onClick = { pickFor = "" }) { Text("Cancel") } },
    )
}

/** One quiz in a list: one stop, read as its lines in order (the title in the quiz's language); a double tap opens it. */
@Composable
private fun QuizListRow(q: QuizRow, showTrack: Boolean, onClick: () -> Unit) {
    Column(
        // clickable merges the lines into one stop, and TalkBack says "double tap to <action>" itself.
        Modifier.fillMaxWidth().heightIn(min = 48.dp).focusRingRow()
            .clickable(role = Role.Button, onClickLabel = quizRowAction(q.status), onClick = onClick)
            .padding(vertical = 10.dp),
    ) {
        Text(inLanguage(q.title, quizLang(q.language)), style = MaterialTheme.typography.bodyLarge, fontWeight = FontWeight.SemiBold, color = MaterialTheme.colorScheme.onSurface)
        quizRowLines(q, showTrack).forEach { Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant) }
    }
    HorizontalDivider()
}

/** What the quiz screen opens with: a saved quiz, or what a new one needs (the client, the track, the client's language, the limits). */
class QuizOpened(val quiz: JSONObject?, val trackId: Int, val trackTitle: String, val clientName: String, val defaultLanguage: String, val aiAvailable: Boolean, val limits: QuizLimits)

private suspend fun openQuiz(api: Api, quizId: Int, trackId: Int): QuizOpened {
    if (quizId > 0) {
        val r = api.call("quiz", mapOf("id" to quizId.toString()))
        val q = r.optJSONObject("quiz") ?: throw ApiException("Unexpected response from the server.")
        return QuizOpened(q, q.optInt("track_id"), q.optString("track_title"), q.optString("client_name"), q.optString("language"), r.optBoolean("ai_available"), parseQuizLimits(r.optJSONObject("limits")))
    }
    val c = parseQuizChoices(api.call("quiz_choices", mapOf("track" to trackId.toString())))
    return QuizOpened(null, c.trackId.takeIf { it > 0 } ?: trackId, c.trackTitle, c.clientName, c.defaultLanguage, c.aiAvailable, c.limits)
}

/** Reads one quiz again as the server holds it now. */
private suspend fun readQuiz(api: Api, id: Int): JSONObject =
    api.call("quiz", mapOf("id" to id.toString())).optJSONObject("quiz") ?: throw ApiException("Unexpected response from the server.")

/**
 * One practice quiz: a new one ([quizId] 0, on [trackId]) or a draft is the form to write, review
 * and assign it; an assigned or closed one shows its results and questions. Opened in a
 * [FormScreen], so Back with something typed asks first.
 */
@Composable
fun QuizScreen(api: Api, nav: NavHostController, quizId: Int, trackId: Int = 0) {
    val state = rememberLoaded(quizId, trackId) { openQuiz(api, quizId, trackId) }
    Show(state, "the practice quiz") { opened ->
        // The quiz as the server last sent it ("" until a new one is first saved), kept across rotation with the form.
        var baseText by rememberSaveable { mutableStateOf(opened.quiz?.toString() ?: "") }
        val quiz = remember(baseText) { if (baseText.isEmpty()) null else try { parseQuiz(JSONObject(baseText)) } catch (e: Exception) { null } }
        // Coming back to an assigned or closed quiz shows it as it is now (new attempts); a draft's form is the editor's to judge.
        LaunchedEffect(opened) {
            val fresh = opened.quiz?.toString() ?: return@LaunchedEffect
            if (quiz != null && !quiz.canEdit && fresh != baseText) baseText = fresh
        }
        val client = quiz?.clientName?.takeIf { it.isNotBlank() } ?: opened.clientName
        ScreenTitle(quizScreenTitle(quiz?.title, client, quiz?.canEdit != false))
        if (quiz != null && !quiz.canEdit) QuizResults(api, nav, quiz, opened.limits) { baseText = it.toString() }
        else QuizEditor(api, nav, opened, quiz, client) { baseText = it.toString() }
    }
}

private class QuizSaved(val quiz: QuizDetail, val message: String)

/**
 * The form of a new quiz or a draft: title, introduction, language, due date and one section for
 * each question, with "I reviewed this question" on each. What is typed is kept across rotation
 * and the app lock (saved state), on the phone as a draft until it is saved (Drafts.kt), and Back
 * asks before discarding it.
 */
@Composable
private fun QuizEditor(api: Api, nav: NavHostController, opened: QuizOpened, quiz: QuizDetail?, client: String, setBase: (JSONObject) -> Unit) {
    val quizId = quiz?.id ?: 0
    val trackId = quiz?.trackId?.takeIf { it > 0 } ?: opened.trackId
    val limits = opened.limits
    val edits = LocalFormEdits.current
    val view = LocalView.current
    val dates = LocalTypedEntries.current
    val scope = rememberCoroutineScope()
    val draft = rememberDraft(api, quizDraftKey(quizId, trackId))
    // The form as the server holds it (a new quiz: empty questions, nothing ticked).
    val openedForm = remember(quiz) { quiz?.let { quizFormOf(it) } ?: newQuizForm(opened.defaultLanguage, limits.questionsNewMin) }
    // Text kept from last time, with the version of the saved quiz it was typed on.
    val kept = remember { quizDraftRestore(draft.initial)?.takeIf { !it.first.sameContent(openedForm) } }
    var form by rememberSaveable(stateSaver = quizFormSaver) { mutableStateOf(kept?.first ?: openedForm) }
    // The version the form was typed on: a kept draft keeps its own, so a quiz changed since then is asked about when saving.
    var token by rememberSaveable { mutableStateOf(if (quizId > 0) kept?.second?.takeIf { it.isNotEmpty() } ?: quiz?.editToken.orEmpty() else "") }
    val staleDraft = remember { kept != null && quizId > 0 && kept.second.isNotEmpty() && kept.second != quiz?.editToken }
    var fieldErrors by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    // The questions the server named as not reviewed, by their screen names.
    var tickErrors by remember { mutableStateOf<Set<String>>(emptySet()) }
    var error by remember { mutableStateOf<String?>(null) }
    var notice by remember { mutableStateOf<String?>(null) }
    var presses by remember { mutableIntStateOf(0) }
    var busy by remember { mutableStateOf<String?>(null) }
    // 4.28.0: a new quiz, an assignment and a question drafted again are each sent once even when a reply was lost (see sendOnce).
    var newKey by rememberSaveable { mutableStateOf("") }
    var assignKey by rememberSaveable { mutableStateOf("") }
    var regenKey by rememberSaveable { mutableStateOf("") }
    // After a 409: "draft" (the saved version can still be changed) or "locked" (it was assigned meanwhile).
    var conflict by rememberSaveable { mutableStateOf("") }
    var replaceToken by rememberSaveable { mutableStateOf("") }
    var replace by rememberSaveable { mutableStateOf(false) }
    var asking by rememberSaveable { mutableStateOf("") }
    var regenUid by rememberSaveable { mutableStateOf("") }
    var focusUid by remember { mutableStateOf<String?>(null) }

    val changed = !form.sameContent(openedForm)
    key(draft) { draft.Keep(if (changed) quizDraftFields(form, token) else emptyMap(), changed = changed) }
    DiscardDraftOnBack(draft, QUIZ_FORM_WHAT, busy != null)
    HoldBackWhileSaving(busy != null)
    // One wait is said for a question drafted again; a save that answers at once stays quiet.
    Announce(if (busy == "ai") AI_DRAFTING_WAIT else null, key = busy == "ai")

    /** The server's copy becomes the form: after a save, a question drafted again, or loading the saved version. */
    fun adopt(q: JSONObject) {
        val d = parseQuiz(q)
        setBase(q)
        form = quizFormOf(d); token = d.editToken
        fieldErrors = emptyMap(); tickErrors = emptySet(); conflict = ""; replace = false; replaceToken = ""
        // Saved: the draft kept on the phone goes. A saved draft's form stays in use for the next change.
        draft.clear(); draft.restored = false
        if (quizId > 0) draft.reopen()
        edits?.dirty = false
    }
    // Opened again with nothing typed here: the form follows the quiz as it is now.
    LaunchedEffect(opened) {
        val fresh = opened.quiz ?: return@LaunchedEffect
        if (quizId > 0 && !changed && fresh.optString("edit_token") != token && busy == null) adopt(fresh)
    }

    /** Saves the form as a draft; null when it was refused (the reason is then on the screen). */
    suspend fun sendSave(): QuizSaved? {
        dates.summary()?.let { dates.showAll(); presses++; error = it; return null }
        return try {
            // "Save my version over the saved one": sent with the saved version's own token, so a still later change is refused again.
            val useToken = if (quizId > 0 && replace) replaceToken.ifEmpty { readQuiz(api, quizId).optString("edit_token") } else token
            val body = saveQuizBody(form, quizId, trackId, useToken)
            // 4.45.0: the save and the removal of the draft kept on this phone finish together in the scope that outlives
            // this screen (Saving.kt, finishTogether), so a form left while it saves leaves no draft that would be saved
            // as a second quiz. A new quiz's retry key is kept with its draft: the same quiz saved again is added once.
            val mine = draft
            val r = api.writeAndSettle("Practice quiz: " + form.title.trim().take(40), said = { it.optString("message").ifEmpty { QUIZ_SAVED } },
                settled = { if (it.optJSONObject("quiz") != null) mine.clear() }) {
                if (quizId > 0) api.call("save_quiz", body = body)
                else api.callOnce("save_quiz", body, newKey.ifEmpty { mine.retryKey }, { newKey = it; mine.keepRetryKey(it) }, "the new quiz")
            }
            val q = r.optJSONObject("quiz") ?: throw ApiException("Unexpected response from the server.")
            adopt(q)
            QuizSaved(parseQuiz(q), r.optString("message").ifEmpty { QUIZ_SAVED })
        } catch (e: ApiException) {
            if (quizConflict(e.status, e.reply)) {
                // The saved version: to say what it holds now, and its token for "Save my version over the saved one".
                val now = try { readQuiz(api, quizId) } catch (x: ApiException) { null }
                val d = now?.let { parseQuiz(it) }
                // An earlier try of this very save had arrived (its reply was lost): nothing to ask.
                if (now != null && d != null && d.canEdit && quizSavedMatches(form, d)) { adopt(now); return QuizSaved(d, QUIZ_SAVED) }
                conflict = if (d != null && !d.canEdit) "locked" else "draft"
                replaceToken = d?.editToken.orEmpty(); replace = false
                presses++; error = quizConflictText(d, e.message)
                return null
            }
            // The server's sentences, each on its field and all of them in the one summary.
            fieldErrors = replyErrors(e.reply)
            presses++; error = quizErrorSummary(fieldErrors) ?: quizWriteError(e.message, e.network)
            null
        }
    }

    fun setQuestion(uid: String, change: (QuizFormQuestion) -> QuizFormQuestion) {
        if (busy != null) return
        form = form.copy(questions = form.questions.map { if (it.uid == uid) change(it) else it })
    }
    fun move(i: Int, by: Int) {
        if (busy != null) return
        val j = i + by
        if (j !in form.questions.indices) { announce(view, "Question ${i + 1} is already the ${if (by < 0) "first" else "last"} question."); return }
        form = form.copy(questions = form.questions.toMutableList().also { it.add(j, it.removeAt(i)) })
        // Errors are numbered by place: after a move they would sit on the wrong question.
        fieldErrors = fieldErrors.filterKeys { !it.startsWith("q") }
        edits?.dirty = true
        announce(view, "Question ${i + 1} is now question ${j + 1}.")
    }

    Page {
        Text(quizWhoLine(client, opened.trackTitle.ifBlank { quiz?.trackTitle.orEmpty() }, quiz?.status))
        Text(quizDraftHelp(client, quiz?.source))
        if (kept != null) DraftRestoredNotice(draft, QUIZ_RESTORED + if (staleDraft) QUIZ_RESTORED_STALE else "")
        // 4.45.0 (3.1.2): what is typed for the client (title, introduction, questions, answers, explanations) is marked
        // with the quiz's language, so a Spanish quiz is read back in the Spanish voice while it is reviewed. The labels
        // and hints stay in the app's language.
        val quizLanguage = quizLang(form.language)
        val titleHint = "Up to ${quizCount(limits.title)} characters. The client sees it."
        Field("Title", form.title, { if (busy == null) form = form.copy(title = it) }, hint = titleHint, error = fieldErrors["title"], required = true,
            spoken = quizFieldSpoken("Title", titleHint, true), readOnly = busy != null, valueLang = quizLanguage)
        val introHint = "(optional) Shown to the client above the questions. Up to ${quizCount(limits.intro)} characters."
        Field("Introduction", form.intro, { if (busy == null) form = form.copy(intro = it) }, hint = introHint, error = fieldErrors["intro"], singleLine = false, minLines = 2,
            spoken = quizFieldSpoken("Introduction", introHint, false), readOnly = busy != null, valueLang = quizLanguage)
        Choice("Language of the quiz", form.language, QUIZ_LANGUAGES, error = fieldErrors["language"], required = true,
            hint = "The language the questions are written in, so the client’s screen reader uses the right voice.") { if (busy == null) form = form.copy(language = it) }
        DateField("Due date", form.due, { if (busy == null) form = form.copy(due = it) }, extra = EMPTY_FOR_NONE, range = DateRange.years(2000, currentYear() + 5), error = fieldErrors["due_date"])

        val count = form.questions.size
        form.questions.forEachIndexed { i, q ->
            key(q.uid) {
                QuizQuestionEditor(
                    n = i + 1, q = q, count = count, limits = limits, errors = fieldErrors, tickError = q.uid in tickErrors, readOnly = busy != null, lang = quizLanguage,
                    canRegen = opened.aiAvailable && quizId > 0 && q.id > 0, takeFocus = focusUid == q.uid, onFocused = { focusUid = null },
                    onChange = { change -> setQuestion(q.uid, change); if (q.uid in tickErrors) tickErrors = tickErrors - q.uid },
                    onMove = { by -> move(i, by) },
                    onRegen = { if (busy == null) { regenUid = q.uid; asking = "regen" } },
                )
            }
        }
        if (count < limits.questionsMax) SecondaryButton("Add a question") {
            if (busy != null) return@SecondaryButton
            val q = QuizFormQuestion(newQuizUid())
            form = form.copy(questions = form.questions + q)
            edits?.dirty = true
            // The new question's box takes focus, so it is the next thing typed in.
            focusUid = q.uid
        }

        if (conflict == "draft") Tick(QUIZ_REPLACE_TICK, replace) { replace = it }
        NoticeText(notice, lang = null)
        // The one summary: it takes focus each time a save is refused.
        ErrorText(error, focusKey = presses)
        if (conflict != "locked") {
            PrimaryButton("Save draft", busy = busy == "save", busyText = "Saving…") {
                if (busy != null) return@PrimaryButton
                busy = "save"; error = null; notice = null
                scope.launch { try { sendSave()?.let { notice = it.message } } finally { busy = null } }
            }
            // Kept enabled with its reason (a disabled button says nothing about why): a press while a question is not ticked
            // sends nothing, says which in the one summary, which takes focus, and marks each on its tick box.
            PrimaryButton("Save and assign to $client", busy = busy == "assign", busyText = "Saving and assigning…") {
                if (busy != null) return@PrimaryButton
                val held = quizAssignGate(form)
                if (held == null) asking = "assign"
                else { notice = null; fieldErrors = emptyMap(); tickErrors = quizUnticked(form); presses++; error = held }
            }
        }
        if (conflict.isNotEmpty()) SecondaryButton(if (conflict == "locked") QUIZ_LOAD_SAVED else QUIZ_DISCARD_AND_LOAD) { if (busy == null) asking = "discard" }
        if (quizId > 0 && quiz != null) SecondaryButton(quizActionLabel("delete", quiz.title)) { if (busy == null) asking = "delete" }
    }

    when (asking) {
        "assign" -> {
            val (title, text) = quizAssignConfirm(form.title, client)
            Confirm(title, text, "Save and assign", {
                if (busy != null) return@Confirm
                busy = "assign"; error = null; notice = null
                scope.launch {
                    try {
                        // Saved first, as the website's button does; then assigned, which the server refuses until every question is ticked.
                        val saved = sendSave() ?: return@launch
                        try {
                            // 4.45.0: finished in the scope that outlives this screen, so leaving while it is sent does not drop its answer.
                            val r = api.writeAndSettle("Practice quiz: " + saved.quiz.title.take(40), said = { it.optString("message").ifEmpty { "Quiz assigned." } }, settled = { }) {
                                api.callOnce("assign_quiz", JSONObject().put("id", saved.quiz.id), assignKey, { assignKey = it }, "the assignment")
                            }
                            Flash.pending = r.optString("message").ifEmpty { "Quiz assigned." }
                            nav.popBackStack()
                        } catch (e: ApiException) {
                            val open = quizUnreviewedIds(e.reply)
                            if (open.isNotEmpty()) {
                                // The ticks as the server holds them now, and the questions it named marked on their tick boxes.
                                try { adopt(readQuiz(api, saved.quiz.id)) } catch (x: ApiException) { }
                                tickErrors = open.map { "q$it" }.toSet()
                            }
                            presses++; error = QUIZ_SAVED_NOT_ASSIGNED + quizWriteError(e.message, e.network)
                        }
                    } finally { busy = null }
                }
            }, { asking = "" })
        }
        "regen" -> {
            val n = form.questions.indexOfFirst { it.uid == regenUid } + 1
            val target = form.questions.getOrNull(n - 1)
            if (target != null) {
                val (title, text) = quizRegenConfirm(n, quiz?.title ?: form.title.trim())
                Confirm(title, text, "Draft question $n again", {
                    if (busy != null) return@Confirm
                    busy = "ai"; error = null; notice = null
                    scope.launch {
                        try {
                            // The other changes are saved first, as the website does; then only this question's text is replaced.
                            val saved = sendSave() ?: return@launch
                            try {
                                val r = api.callOnce("quiz_ai_draft", quizRegenBody(saved.quiz.id, target.id), regenKey, { regenKey = it }, "the request to draft the question again")
                                val q = r.optJSONObject("quiz") ?: throw ApiException("Unexpected response from the server.")
                                adopt(q)
                                notice = quizRegenDone(parseQuiz(q).questions.firstOrNull { it.id == target.id }?.number)
                            } catch (e: ApiException) { presses++; error = QUIZ_SAVED_NOT_REGEN + quizWriteError(e.message, e.network) }
                        } finally { busy = null }
                    }
                }, { asking = "" })
            }
        }
        "delete" -> if (quiz != null) {
            val (title, text, yes) = quizConfirm("delete", quiz.title, client)
            Confirm(title, text, yes, {
                if (busy != null) return@Confirm
                busy = "delete"; error = null; notice = null
                scope.launch {
                    try {
                        val r = api.writeAndSettle("Practice quiz: " + quiz.title.take(40), said = { it.optString("message").ifEmpty { "Draft deleted." } }, settled = { draft.clear() }) {
                            api.call("delete_quiz", body = JSONObject().put("id", quiz.id))
                        }
                        edits?.dirty = false
                        Flash.pending = r.optString("message").ifEmpty { "Draft deleted." }
                        nav.popBackStack()
                    } catch (e: ApiException) { presses++; error = quizWriteError(e.message, e.network) } finally { busy = null }
                }
            }, { asking = "" }, no = "Keep the draft")
        }
        "discard" -> Confirm(discardTitle("your changes to “${quiz?.title ?: form.title.trim()}”"), DISCARD_TEXT, DISCARD_YES, {
            if (busy != null) return@Confirm
            busy = "load"; error = null; notice = null
            scope.launch {
                try { adopt(readQuiz(api, quizId)); notice = "The saved version is loaded." }
                catch (e: ApiException) { presses++; error = quizWriteError(e.message, e.network) } finally { busy = null }
            }
        }, { asking = "" }, no = DISCARD_NO)
    }
}

/**
 * One question's section: a heading, the question, answers 1 to 4, the right answer (a quiet
 * list of "Answer 1" to "Answer 4"), the explanation, the review tick, and its buttons. Every
 * label names the question, so a field met out of order still says which question it is.
 */
@Composable
private fun QuizQuestionEditor(
    n: Int, q: QuizFormQuestion, count: Int, limits: QuizLimits, errors: Map<String, String>, tickError: Boolean, readOnly: Boolean, lang: String?,
    canRegen: Boolean, takeFocus: Boolean, onFocused: () -> Unit, onChange: ((QuizFormQuestion) -> QuizFormQuestion) -> Unit,
    onMove: (Int) -> Unit, onRegen: () -> Unit,
) {
    val promptFocus = remember { FocusRequester() }
    LaunchedEffect(takeFocus) {
        if (!takeFocus) return@LaunchedEffect
        delay(200)
        try { promptFocus.requestFocus() } catch (e: IllegalStateException) { /* not placed yet */ }
        onFocused()
    }
    Heading("Question $n")
    if (!q.remove) {
        val promptHint = "Up to ${quizCount(limits.prompt)} characters."
        Field("Question", q.prompt, { v -> onChange { it.copy(prompt = v) } }, modifier = Modifier.focusRequester(promptFocus), hint = promptHint,
            // "Write at least one question." belongs to the first question's box.
            error = errors["q${n}_prompt"] ?: errors["questions"].takeIf { n == 1 }, singleLine = false, minLines = 2, required = true,
            spoken = quizFieldSpoken("Question $n", promptHint, true), readOnly = readOnly, valueLang = lang)
        for (a in 1..4) {
            val hint = (if (a <= 2) "" else "(optional) ") + "Up to ${quizCount(limits.option)} characters."
            Field("Answer $a", q.answers.getOrElse(a - 1) { "" }, { v -> onChange { x -> x.copy(answers = List(4) { k -> if (k == a - 1) v else x.answers.getOrElse(k) { "" } }) } },
                hint = hint, error = errors["q${n}_a$a"], required = a <= 2, spoken = quizFieldSpoken("Question $n, answer $a", hint, a <= 2), readOnly = readOnly, valueLang = lang)
        }
        // A plain list: "Answer 1" to "Answer 4", nothing said while moving through it. The value is counted from 1, as the server counts.
        Choice("Question $n, right answer", q.correct, listOf("" to "Choose the right answer") + (1..4).map { it.toString() to "Answer $it" },
            error = errors["q${n}_correct"], required = true) { v -> onChange { it.copy(correct = v) } }
        val explHint = "(optional) Why that answer is right. The client reads it after checking their answers. Up to ${quizCount(limits.explanation)} characters."
        Field("Explanation", q.explanation, { v -> onChange { it.copy(explanation = v) } }, hint = explHint, error = errors["q${n}_expl"], singleLine = false, minLines = 2,
            spoken = quizFieldSpoken("Question $n, explanation", explHint, false), readOnly = readOnly, valueLang = lang)
        // Only the staff member ticks this, one question at a time.
        Tick("$QUIZ_REVIEWED_TICK (question $n)", q.reviewed, error = if (tickError) "Question $n is not reviewed yet." else null) { v -> onChange { it.copy(reviewed = v) } }
    }
    // The website's own control: unticking it before saving brings the question back with its text.
    if (count > 1) Tick("Remove question $n when I save", q.remove) { v -> onChange { it.copy(remove = v) } }
    if (canRegen && !q.remove) SecondaryButton("Draft question $n again with AI") { onRegen() }
    if (count > 1) {
        SecondaryButton("Move question $n up") { onMove(-1) }
        SecondaryButton("Move question $n down") { onMove(1) }
    }
}

/**
 * An assigned or closed quiz: close or reopen it, every attempt with its date and score (latest
 * and best said first), each answer beside the right one in words, "Record competency" for a quiz
 * drafted from a curriculum skill (the level is chosen here, never set by a score), the questions,
 * and a copy as a new draft.
 */
@Composable
private fun QuizResults(api: Api, nav: NavHostController, quiz: QuizDetail, limits: QuizLimits, setBase: (JSONObject) -> Unit) {
    val lang = quizLang(quiz.language)
    val client = quiz.clientName
    val edits = LocalFormEdits.current
    val scope = rememberCoroutineScope()
    var notice by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var errs by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    var presses by remember { mutableIntStateOf(0) }
    var busy by remember { mutableStateOf<String?>(null) }
    var asking by rememberSaveable { mutableStateOf("") }
    // The attempts whose answers are shown: the latest to start with.
    var open by rememberSaveable(stateSaver = idSetSaver) { mutableStateOf(setOfNotNull(quiz.attempts.firstOrNull()?.id)) }
    var level by rememberSaveable { mutableStateOf("") }
    // The note starts from the server's text and follows it (a newer attempt) until the staff member types their own.
    var noteTyped by rememberSaveable { mutableStateOf<String?>(null) }
    val note = noteTyped ?: quiz.competency?.note.orEmpty()
    var copyTo by rememberSaveable { mutableStateOf("") }
    var copyKey by rememberSaveable { mutableStateOf("") }
    val tracks = rememberLoaded(quiz.id) { try { parseTracks(api.call("tracks")) } catch (e: ApiException) { if (e.status == 401) throw e; null } }
    HoldBackWhileSaving(busy != null)

    Page {
        Text(quizWhoLine(client, quiz.trackTitle, quiz.status))
        Text(quizStatusHelp(quiz))
        NoticeText(notice)
        ErrorText(error, focusKey = presses)
        val change = if (quiz.status == "Assigned") "close" else "reopen"
        SecondaryButton(quizActionLabel(change, quiz.title)) { if (busy == null) asking = change }

        Heading("Results (${quiz.attempts.size})")
        if (quiz.attempts.isEmpty()) Text("$client has not answered this quiz yet.")
        else {
            Text(quizResultsSummary(quiz.attempts))
            quiz.attempts.forEachIndexed { i, a ->
                val shown = a.id in open
                ListRow(listOf(quizAttemptLine(i == 0, a)), action = if (shown) "hide the answers" else "show the answers", state = if (shown) "expanded" else "collapsed",
                    onClick = { open = if (shown) open - a.id else open + a.id })
                // Right or not right is said in words on each line.
                if (shown) quizAttemptLines(quiz.questions, a).forEach { line -> Text(segText(line, lang), modifier = Modifier.padding(vertical = 4.dp)) }
            }
        }

        quiz.competency?.let { c ->
            Heading("Record competency")
            Text(quizCompetencyHelp(c))
            Choice("Level", level, listOf("" to "Choose a level") + c.levels, error = errs["level"], required = true) { if (busy == null) level = it }
            val noteHint = "(optional) Up to ${quizCount(limits.note)} characters. Kept with the level in the client’s competency history."
            Field("Note", note, { if (busy == null) noteTyped = it }, hint = noteHint, error = errs["note"], singleLine = false, minLines = 2,
                spoken = quizFieldSpoken("Note", noteHint, false), readOnly = busy != null)
            PrimaryButton("Record competency level", busy = busy == "level", busyText = "Saving…", missing = stillNeeded(missingNames("Level" to level.isEmpty()))) {
                if (busy != null) return@PrimaryButton
                busy = "level"; error = null; notice = null; errs = emptyMap()
                scope.launch {
                    try {
                        val r = api.call("quiz_competency", body = quizCompetencyBody(quiz.id, level, note))
                        notice = r.optString("message").ifEmpty { "Competency level recorded." }
                        level = ""; noteTyped = null; edits?.dirty = false
                        // The level on record now, said above the form.
                        try { setBase(readQuiz(api, quiz.id)) } catch (x: ApiException) { }
                    } catch (e: ApiException) {
                        errs = replyErrors(e.reply)
                        presses++; error = quizErrorSummary(errs) ?: quizWriteError(e.message, e.network)
                    } finally { busy = null }
                }
            }
        }

        Heading("Questions (${quiz.questions.size})")
        if (quiz.intro.isNotBlank()) Text(inLanguage(quiz.intro, lang), modifier = Modifier.padding(vertical = 4.dp))
        quiz.questions.forEach { q -> Text(segText(quizQuestionLines(q), lang), modifier = Modifier.padding(vertical = 4.dp)) }

        Heading("Copy this quiz")
        Text(QUIZ_COPY_HELP)
        Choice("Copy to", copyTo, listOf("" to "Choose a track") + quizCopyTargets(tracks.data, quiz), error = errs["to_track"], required = true) { if (busy == null) copyTo = it }
        SecondaryButton(quizActionLabel("copy", quiz.title)) {
            if (busy != null) return@SecondaryButton
            error = null; notice = null
            val to = copyTo.toIntOrNull() ?: 0
            if (to <= 0) { errs = mapOf("to_track" to QUIZ_COPY_NEEDS_TRACK); presses++; error = QUIZ_COPY_NEEDS_TRACK; return@SecondaryButton }
            busy = "copy"; errs = emptyMap()
            scope.launch {
                try {
                    // 4.28.0: copied once even when a reply was lost (see sendOnce). The copy is a draft: it opens for review.
                    val r = api.callOnce("copy_quiz", JSONObject().put("id", quiz.id).put("track_id", to), copyKey, { copyKey = it }, "the copy")
                    edits?.dirty = false
                    Flash.pending = r.optString("message").ifEmpty { "Copied as a draft." }
                    nav.navigate("quiz/${r.optInt("id")}")
                } catch (e: ApiException) { presses++; error = quizWriteError(e.message, e.network) } finally { busy = null }
            }
        }
    }

    if (asking == "close" || asking == "reopen") {
        val what = asking
        val (title, text, yes) = quizConfirm(what, quiz.title, client)
        Confirm(title, text, yes, {
            if (busy != null) return@Confirm
            busy = what; error = null; notice = null
            scope.launch {
                try {
                    val r = api.call(quizActionName(what), body = JSONObject().put("id", quiz.id))
                    notice = r.optString("message").ifEmpty { "Done." }
                    r.optJSONObject("quiz")?.let(setBase)
                } catch (e: ApiException) { presses++; error = quizWriteError(e.message, e.network) } finally { busy = null }
            }
        }, { asking = "" })
    }
}

/**
 * "Draft a practice quiz with AI": what the quiz is about (a typed topic, a curriculum skill, or
 * the track's last session notes when the server allows them), how many questions, their kind
 * and the quiz's language (the client's to start with). The draft is saved by the server as a
 * draft with nothing ticked and opens in the form for review; a refusal is shown as it comes.
 */
@Composable
fun QuizAiScreen(api: Api, nav: NavHostController, trackId: Int) {
    val state = rememberLoaded(trackId) { parseQuizChoices(api.call("quiz_choices", mapOf("track" to trackId.toString()))) }
    Show(state, "the AI draft form") { c ->
        ScreenTitle("$QUIZ_AI_WRITE — ${c.clientName}")
        if (!c.aiAvailable) {
            Page {
                Text(QUIZ_AI_OFF)
                SecondaryButton("Write a quiz yourself") { nav.navigate("quizNew/$trackId") { popUpTo("quizAi/{trackId}") { inclusive = true } } }
            }
            return@Show
        }
        val draft = rememberDraft(api, "quiz-ai-$trackId")
        val sources = quizAiSources(c)
        var source by rememberSaveable { mutableStateOf(sources.firstOrNull { it.first == "topic" }?.first ?: sources.firstOrNull()?.first ?: "topic") }
        var topic by rememberSaveable { mutableStateOf(draft["topic"]) }
        var skill by rememberSaveable { mutableStateOf("") }
        var technology by rememberSaveable { mutableStateOf(draft["technology"]) }
        var count by rememberSaveable { mutableStateOf((c.counts.firstOrNull { it == 5 } ?: c.counts.firstOrNull() ?: 5).toString()) }
        var type by rememberSaveable { mutableStateOf(c.types.firstOrNull { it.first == "choice" }?.first ?: c.types.firstOrNull()?.first ?: "choice") }
        var language by rememberSaveable { mutableStateOf(c.defaultLanguage) }
        var idem by rememberSaveable { mutableStateOf("") }
        var errs by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
        var error by remember { mutableStateOf<String?>(null) }
        var presses by remember { mutableIntStateOf(0) }
        var busy by remember { mutableStateOf(false) }
        val edits = LocalFormEdits.current
        val scope = rememberCoroutineScope()
        draft.Keep(mapOf("topic" to topic, "technology" to technology), changed = topic.isNotBlank() || technology.isNotBlank())
        DiscardDraftOnBack(draft, QUIZ_AI_FORM_WHAT, busy)
        HoldBackWhileSaving(busy)
        Page {
            Text(quizWhoLine(c.clientName, c.trackTitle, null))
            Text(quizAiHelp(c.clientName))
            Text(QUIZ_AI_SENT)
            if (draft.initial.values.any { it.isNotBlank() }) DraftRestoredNotice(draft, QUIZ_AI_RESTORED)
            Choice("What the quiz is about", source, sources, error = errs["source"], required = true, hint = quizNotesHint(c, api.aiRedaction)) { if (!busy) source = it }
            if (source == "topic") {
                val topicHint = "Up to ${quizCount(c.limits.topic)} characters. For example: reading tables with JAWS. Do not type the client’s name."
                Field("Topic", topic, { topic = it }, hint = topicHint, error = errs["topic"], singleLine = false, minLines = 2, required = true,
                    spoken = quizFieldSpoken("Topic", topicHint, true), readOnly = busy)
            }
            if (source == "skill") Choice("Curriculum skill", skill, listOf("" to "No skill chosen") + c.skills, error = errs["skill_id"], required = true) { if (!busy) skill = it }
            val techHint = "(optional) The screen reader, device or app, up to ${quizCount(c.limits.technology)} characters. For example: JAWS."
            Field("Technology", technology, { technology = it }, hint = techHint, error = errs["technology"], spoken = quizFieldSpoken("Technology", techHint, false), readOnly = busy)
            Choice("Number of questions", count, quizCountChoices(c.counts), error = errs["count"], required = true) { if (!busy) count = it }
            Choice("Kind of question", type, c.types, error = errs["type"], required = true) { if (!busy) type = it }
            Choice("Language of the quiz", language, c.languages, error = errs["language"], required = true) { if (!busy) language = it }
            ErrorText(error, focusKey = presses)
            // The wait is said once; nothing on the screen is timed.
            PrimaryButton("Draft the quiz with AI", busy = busy, busyText = QUIZ_AI_WAIT, announceBusy = true) {
                if (busy) return@PrimaryButton
                busy = true; error = null; errs = emptyMap()
                scope.launch {
                    try {
                        // 4.28.0: drafted once even when a reply was lost (see sendOnce).
                        // 4.45.0: the draft goes with the request itself, in the scope that outlives this screen (Saving.kt, finishTogether);
                        // its retry key is kept with the draft, so the same request sent again makes one quiz.
                        val body = quizAiBody(trackId, source, topic, skill, technology, count, type, language)
                        val r = api.writeAndSettle(QUIZ_AI_WRITE, said = { it.optString("message").ifEmpty { "Draft ready. Open the client's practice quizzes to review it." } }, settled = { draft.clear() }) {
                            api.callOnce("quiz_ai_draft", body, idem.ifEmpty { draft.retryKey }, { idem = it; draft.keepRetryKey(it) }, "the request for the draft")
                        }
                        edits?.dirty = false
                        // The draft is saved with nothing ticked: it opens in the form, where every question is read and ticked.
                        Flash.pending = r.optString("message").ifEmpty { "Draft ready. Read each question, change what is wrong, and tick “$QUIZ_REVIEWED_TICK”." }
                        nav.navigate("quiz/${r.optInt("id")}") { popUpTo("quizAi/{trackId}") { inclusive = true } }
                    } catch (e: ApiException) {
                        errs = replyErrors(e.reply)
                        presses++; error = quizErrorSummary(errs) ?: quizWriteError(e.message, e.network)
                    } finally { busy = false }
                }
            }
        }
    }
}
