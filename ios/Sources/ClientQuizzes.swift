import SwiftUI

// 4.45.0: practice quizzes. A staff member writes a short quiz for a client on a training
// track, or has AI draft one, reads and ticks every question, and assigns it. The client answers
// it in the client portal (the website only), as often as they like, and every attempt is kept.
// The apps are for staff: write, draft with AI, review, assign, read the results.
//
// The rules are the server's (public/inc/client_quizzes.php, through public/inc/api_445.php):
//   - A quiz is a Draft, Assigned or Closed. Only assign_quiz makes a draft visible, and the
//     server refuses it until every question is ticked "I reviewed this question". The app shows
//     one tick per question, never ticks one itself, and has no "tick all".
//   - Numbers of answers are 1-based everywhere: correct 1 is the first answer.
//   - A draft is saved with the edit token it was opened with; a quiz changed elsewhere since
//     answers 409 with conflict true, and what was typed stays in the form.
//   - Writes need a connection: nothing about a quiz waits in the offline queue.
//
// The first part of this file is Foundation only (the models and QuizRules), so that
// tests/ios_api_regression.py and tests/ios_models.py can build it alone.

// MARK: - Models and rules (Foundation only)

/// A number the server may send as a number or as text (a database value passed through).
struct QuizNumber: Decodable, Equatable {
    let value: Int?
    init(from d: Decoder) throws {
        let c = try d.singleValueContainer()
        if let i = try? c.decode(Int.self) { value = i }
        else if let s = try? c.decode(String.self) { value = Int(s.trimmingCharacters(in: .whitespaces)) }
        else if let x = try? c.decode(Double.self) { value = Int(x) }
        else { value = nil }
    }
}

/// A yes or no the server may send as true, 1 or "1".
struct QuizFlag: Decodable, Equatable {
    let value: Bool
    init(from d: Decoder) throws {
        let c = try d.singleValueContainer()
        if let b = try? c.decode(Bool.self) { value = b }
        else if let i = try? c.decode(Int.self) { value = i != 0 }
        else if let s = try? c.decode(String.self) { value = s == "1" || s == "true" }
        else { value = false }
    }
}

/// The sizes the server allows (every list and quiz reply carries them), said inside each
/// field's label. The defaults are the server's own, for a reply that leaves one out.
struct QuizLimits: Decodable, Equatable {
    var questionsMax = 10
    var questionsNewMin = 3
    var title = 190
    var intro = 2000
    var prompt = 1000
    var option = 300
    var explanation = 1000
    var topic = 500
    var technology = 120
    var note = 500
    var optionsMin = 2
    var optionsMax = 4
    private enum CodingKeys: String, CodingKey {
        case questionsMax, questionsNewMin, title, intro, prompt, option, explanation, topic, technology, note, optionsMin, optionsMax
    }
    init() {}
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        func n(_ k: CodingKeys, _ fallback: Int) -> Int {
            let v = ((try? c.decodeIfPresent(QuizNumber.self, forKey: k)) ?? nil)?.value ?? fallback
            return v > 0 ? v : fallback
        }
        questionsMax = n(.questionsMax, 10)
        questionsNewMin = n(.questionsNewMin, 3)
        title = n(.title, 190)
        intro = n(.intro, 2000)
        prompt = n(.prompt, 1000)
        option = n(.option, 300)
        explanation = n(.explanation, 1000)
        topic = n(.topic, 500)
        technology = n(.technology, 120)
        note = n(.note, 500)
        optionsMin = n(.optionsMin, 2)
        optionsMax = n(.optionsMax, 4)
    }
}

/// One row of `quizzes`: a quiz of a track with its ticks, attempts and its latest and best score.
struct PracticeQuizRow: Decodable, Identifiable, Equatable {
    let id: Int
    let trackId: Int
    let trackTitle: String
    let title: String
    /// The language the quiz is written in: "en" or "es".
    let language: String
    /// "manual", or "topic", "skill" or "notes" for a quiz AI drafted.
    let source: String
    /// "Draft", "Assigned" or "Closed".
    let status: String
    let dueDate: String?
    let assignedAt: String?
    let createdAt: String
    /// How many questions it has, and how many of them are ticked as reviewed.
    let questions: Int
    let reviewed: Int
    /// Checked attempts only.
    let attempts: Int
    let latestScore: Int?
    let latestTotal: Int?
    let latestAt: String?
    /// "3 of 3 right"; empty with no attempt.
    let latestText: String
    let bestScore: Int?
    /// The client the quiz is for, as the server names them (round 1); empty from an older server.
    let clientName: String
    private enum CodingKeys: String, CodingKey {
        case id, trackId, trackTitle, title, language, source, status, dueDate, assignedAt, createdAt, questions, reviewed, attempts
        case latestScore, latestTotal, latestAt, latestText, bestScore, clientName
    }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        func number(_ k: CodingKeys) -> Int? { ((try? c.decodeIfPresent(QuizNumber.self, forKey: k)) ?? nil)?.value }
        func text(_ k: CodingKeys) -> String { ((try? c.decodeIfPresent(String.self, forKey: k)) ?? nil) ?? "" }
        func day(_ k: CodingKeys) -> String? { let s = text(k); return s.isEmpty ? nil : s }
        guard let id = number(.id) else {
            throw DecodingError.dataCorruptedError(forKey: .id, in: c, debugDescription: "A quiz needs its id.")
        }
        self.id = id
        trackId = number(.trackId) ?? 0
        trackTitle = text(.trackTitle)
        title = text(.title)
        language = text(.language)
        source = text(.source)
        status = text(.status)
        dueDate = day(.dueDate)
        assignedAt = day(.assignedAt)
        createdAt = text(.createdAt)
        questions = number(.questions) ?? 0
        reviewed = number(.reviewed) ?? 0
        attempts = number(.attempts) ?? 0
        latestScore = number(.latestScore)
        latestTotal = number(.latestTotal)
        latestAt = day(.latestAt)
        latestText = text(.latestText)
        bestScore = number(.bestScore)
        clientName = text(.clientName)
    }
}

/// `quizzes`: a track's quizzes, or every quiz of one client. Drafts first, then assigned, then closed.
struct QuizListResponse: Decodable {
    let quizzes: [PracticeQuizRow]
    /// AI drafting is on (the `quiz` AI feature): the "Draft with AI" entry is shown.
    let aiAvailable: Bool
    let limits: QuizLimits
    /// The client the list is for (round 1); empty from an older server.
    let clientName: String
    private enum CodingKeys: String, CodingKey { case quizzes, aiAvailable, limits, clientName }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        clientName = ((try? c.decodeIfPresent(String.self, forKey: .clientName)) ?? nil) ?? ""
        quizzes = try c.decode([PracticeQuizRow].self, forKey: .quizzes)
        aiAvailable = ((try? c.decodeIfPresent(QuizFlag.self, forKey: .aiAvailable)) ?? nil)?.value ?? false
        limits = ((try? c.decodeIfPresent(QuizLimits.self, forKey: .limits)) ?? nil) ?? QuizLimits()
    }
}

/// One choice of a picker, shown with the server's label as it is.
struct QuizChoice: Decodable, Hashable, Identifiable {
    let value: String
    let label: String
    var id: String { value }
}

/// A curriculum skill a quiz can be drafted from: "Curriculum: skill".
struct QuizSkill: Decodable, Hashable, Identifiable {
    let id: Int
    let label: String
}

/// `quiz_choices`: what the "new quiz" and "draft with AI" forms offer for a track.
struct QuizChoicesResponse: Decodable {
    let trackId: Int
    let trackTitle: String
    let clientId: Int
    let clientName: String
    /// The client's language: the quiz's language starts as this.
    let defaultLanguage: String
    let languages: [QuizChoice]
    let aiAvailable: Bool
    /// False: the track has no session notes, or identifier redaction is off; the "notes" source is left out.
    let aiNotesAvailable: Bool
    /// Why session notes are not offered, in the server's words (round 1); nil when they are,
    /// and from an older server.
    let notesUnavailableReason: String?
    let sources: [QuizChoice]
    let types: [QuizChoice]
    let counts: [Int]
    let skills: [QuizSkill]
    let limits: QuizLimits
    private enum CodingKeys: String, CodingKey {
        case trackId, trackTitle, clientId, clientName, defaultLanguage, languages, aiAvailable, aiNotesAvailable, sources, types, counts, skills, limits
        case notesUnavailableReason
    }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        func number(_ k: CodingKeys) -> Int { ((try? c.decodeIfPresent(QuizNumber.self, forKey: k)) ?? nil)?.value ?? 0 }
        func text(_ k: CodingKeys) -> String { ((try? c.decodeIfPresent(String.self, forKey: k)) ?? nil) ?? "" }
        func flag(_ k: CodingKeys) -> Bool { ((try? c.decodeIfPresent(QuizFlag.self, forKey: k)) ?? nil)?.value ?? false }
        func choices(_ k: CodingKeys) -> [QuizChoice] { ((try? c.decodeIfPresent([QuizChoice].self, forKey: k)) ?? nil) ?? [] }
        trackId = number(.trackId)
        trackTitle = text(.trackTitle)
        clientId = number(.clientId)
        clientName = text(.clientName)
        let language = text(.defaultLanguage)
        defaultLanguage = language.isEmpty ? "en" : language
        languages = choices(.languages)
        aiAvailable = flag(.aiAvailable)
        aiNotesAvailable = flag(.aiNotesAvailable)
        let reason = text(.notesUnavailableReason).trimmingCharacters(in: .whitespacesAndNewlines)
        notesUnavailableReason = reason.isEmpty ? nil : reason
        sources = choices(.sources)
        types = choices(.types)
        counts = ((try? c.decodeIfPresent([Int].self, forKey: .counts)) ?? nil) ?? []
        skills = ((try? c.decodeIfPresent([QuizSkill].self, forKey: .skills)) ?? nil) ?? []
        limits = ((try? c.decodeIfPresent(QuizLimits.self, forKey: .limits)) ?? nil) ?? QuizLimits()
    }
}

/// One question as the server holds it. `correct` is 1-based: 1 is the first answer.
struct QuizQuestion: Decodable, Identifiable, Equatable {
    let id: Int
    let number: Int
    let prompt: String
    let options: [String]
    let correct: Int
    let explanation: String
    let reviewed: Bool
    private enum CodingKeys: String, CodingKey { case id, number, prompt, options, correct, explanation, reviewed }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        func number(_ k: CodingKeys) -> Int { ((try? c.decodeIfPresent(QuizNumber.self, forKey: k)) ?? nil)?.value ?? 0 }
        func text(_ k: CodingKeys) -> String { ((try? c.decodeIfPresent(String.self, forKey: k)) ?? nil) ?? "" }
        id = number(.id)
        self.number = number(.number)
        prompt = text(.prompt)
        options = ((try? c.decodeIfPresent([String].self, forKey: .options)) ?? nil) ?? []
        correct = number(.correct)
        explanation = text(.explanation)
        reviewed = ((try? c.decodeIfPresent(QuizFlag.self, forKey: .reviewed)) ?? nil)?.value ?? false
    }
}

/// One answer of a checked attempt. `chosen` and `correct` are 1-based; `chosen` 0 is no answer.
struct QuizAnswer: Decodable, Equatable {
    let questionId: Int
    let number: Int
    let chosen: Int
    let correct: Int
    let right: Bool
    private enum CodingKeys: String, CodingKey { case questionId, number, chosen, correct, right }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        func number(_ k: CodingKeys) -> Int { ((try? c.decodeIfPresent(QuizNumber.self, forKey: k)) ?? nil)?.value ?? 0 }
        questionId = number(.questionId)
        self.number = number(.number)
        chosen = number(.chosen)
        correct = number(.correct)
        right = ((try? c.decodeIfPresent(QuizFlag.self, forKey: .right)) ?? nil)?.value ?? false
    }
}

/// One checked attempt. The newest is first in the quiz's list.
struct QuizAttempt: Decodable, Identifiable, Equatable {
    let id: Int
    let submittedAt: String
    let score: Int
    let total: Int
    /// "3 of 3 right", the server's words.
    let scoreText: String
    let answers: [QuizAnswer]
    private enum CodingKeys: String, CodingKey { case id, submittedAt, score, total, scoreText, answers }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        func number(_ k: CodingKeys) -> Int { ((try? c.decodeIfPresent(QuizNumber.self, forKey: k)) ?? nil)?.value ?? 0 }
        id = number(.id)
        submittedAt = ((try? c.decodeIfPresent(String.self, forKey: .submittedAt)) ?? nil) ?? ""
        score = number(.score)
        total = number(.total)
        let text = ((try? c.decodeIfPresent(String.self, forKey: .scoreText)) ?? nil) ?? ""
        scoreText = text.isEmpty ? "\(score) of \(total) right" : text
        answers = ((try? c.decodeIfPresent([QuizAnswer].self, forKey: .answers)) ?? nil) ?? []
    }
}

/// A competency level of the site's own list (an administrator can reword them): shown as it is.
struct QuizLevel: Decodable, Hashable, Identifiable {
    let value: Int
    let label: String
    var id: Int { value }
}

/// For a quiz drafted from a curriculum skill that the client has answered: the skill, the level
/// on record now and a note to start from. The level is always chosen by the staff member.
struct QuizCompetency: Decodable, Equatable {
    let skillId: Int
    let skill: String
    let curriculum: String
    /// The level on record now; nil: none.
    let level: Int?
    let note: String
    let levels: [QuizLevel]
    private enum CodingKeys: String, CodingKey { case skillId, skill, curriculum, level, note, levels }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        skillId = ((try? c.decodeIfPresent(QuizNumber.self, forKey: .skillId)) ?? nil)?.value ?? 0
        skill = ((try? c.decodeIfPresent(String.self, forKey: .skill)) ?? nil) ?? ""
        curriculum = ((try? c.decodeIfPresent(String.self, forKey: .curriculum)) ?? nil) ?? ""
        level = ((try? c.decodeIfPresent(QuizNumber.self, forKey: .level)) ?? nil)?.value
        note = ((try? c.decodeIfPresent(String.self, forKey: .note)) ?? nil) ?? ""
        levels = ((try? c.decodeIfPresent([QuizLevel].self, forKey: .levels)) ?? nil) ?? []
    }
}

/// One quiz in full: its questions with the right answers (for staff), its checked attempts and
/// the edit token of this version.
struct PracticeQuiz: Decodable, Identifiable, Equatable {
    let id: Int
    let trackId: Int
    let trackTitle: String
    let clientId: Int
    let clientName: String
    let title: String
    let intro: String
    let language: String
    let source: String
    let status: String
    let dueDate: String?
    let assignedAt: String?
    let createdAt: String
    /// True only for a draft: an assigned or closed quiz is copied to change it.
    let canEdit: Bool
    let questions: [QuizQuestion]
    /// The numbers of the questions still to tick.
    let unreviewed: [Int]
    let editToken: String
    let attempts: [QuizAttempt]
    /// The client saved answers to finish later (not an attempt yet).
    let inProgress: Bool
    let competency: QuizCompetency?
    private enum CodingKeys: String, CodingKey {
        case id, trackId, trackTitle, clientId, clientName, title, intro, language, source, status, dueDate, assignedAt, createdAt
        case canEdit, questions, unreviewed, editToken, attempts, inProgress, competency
    }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        func number(_ k: CodingKeys) -> Int? { ((try? c.decodeIfPresent(QuizNumber.self, forKey: k)) ?? nil)?.value }
        func text(_ k: CodingKeys) -> String { ((try? c.decodeIfPresent(String.self, forKey: k)) ?? nil) ?? "" }
        func day(_ k: CodingKeys) -> String? { let s = text(k); return s.isEmpty ? nil : s }
        func flag(_ k: CodingKeys) -> Bool? { ((try? c.decodeIfPresent(QuizFlag.self, forKey: k)) ?? nil)?.value }
        guard let id = number(.id) else {
            throw DecodingError.dataCorruptedError(forKey: .id, in: c, debugDescription: "A quiz needs its id.")
        }
        self.id = id
        trackId = number(.trackId) ?? 0
        trackTitle = text(.trackTitle)
        clientId = number(.clientId) ?? 0
        clientName = text(.clientName)
        title = text(.title)
        intro = text(.intro)
        let language = text(.language)
        self.language = language.isEmpty ? "en" : language
        source = text(.source)
        status = text(.status)
        dueDate = day(.dueDate)
        assignedAt = day(.assignedAt)
        createdAt = text(.createdAt)
        // The questions decide what a staff member reviews and assigns: a reply without them is
        // refused, never shown as a quiz with no questions.
        questions = try c.decode([QuizQuestion].self, forKey: .questions)
        // Without can_edit, only a draft can be edited (the server's own rule).
        canEdit = flag(.canEdit) ?? (status == "Draft")
        unreviewed = ((try? c.decodeIfPresent([Int].self, forKey: .unreviewed)) ?? nil) ?? questions.filter { !$0.reviewed }.map(\.number)
        editToken = text(.editToken)
        attempts = ((try? c.decodeIfPresent([QuizAttempt].self, forKey: .attempts)) ?? nil) ?? []
        inProgress = flag(.inProgress) ?? false
        competency = (try? c.decodeIfPresent(QuizCompetency.self, forKey: .competency)) ?? nil
    }
}

/// `quiz`: one quiz in full.
struct QuizResponse: Decodable {
    let quiz: PracticeQuiz
    let aiAvailable: Bool
    let limits: QuizLimits
    private enum CodingKeys: String, CodingKey { case quiz, aiAvailable, limits }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        quiz = try c.decode(PracticeQuiz.self, forKey: .quiz)
        aiAvailable = ((try? c.decodeIfPresent(QuizFlag.self, forKey: .aiAvailable)) ?? nil)?.value ?? false
        limits = ((try? c.decodeIfPresent(QuizLimits.self, forKey: .limits)) ?? nil) ?? QuizLimits()
    }
}

/// The reply to a change (save_quiz, quiz_ai_draft, assign_quiz, close_quiz, reopen_quiz,
/// copy_quiz, delete_quiz, quiz_competency): the server's sentence to say once, and the quiz as
/// it is now (with its new edit token) where the action leaves one.
struct QuizWriteReply: Decodable {
    let id: Int?
    let message: String?
    let quiz: PracticeQuiz?
    let statusNow: String?
    /// assign_quiz: whether the client was emailed, and why not.
    let emailed: Bool?
    let why: String?
    /// quiz_ai_draft for one question: the question drafted again.
    let questionId: Int?
    /// The same idem_key was sent again: the work was done once and this is the first reply again.
    let repeated: Bool
    /// quiz_competency: the level recorded.
    let level: Int?
    private enum CodingKeys: String, CodingKey { case id, message, quiz, statusNow, emailed, why, questionId, repeated = "repeat", level }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        func number(_ k: CodingKeys) -> Int? { ((try? c.decodeIfPresent(QuizNumber.self, forKey: k)) ?? nil)?.value }
        func text(_ k: CodingKeys) -> String? { (try? c.decodeIfPresent(String.self, forKey: k)) ?? nil }
        id = number(.id)
        message = text(.message)
        // A quiz that is sent but cannot be read is an error, not "no quiz": the form would
        // otherwise keep an old edit token.
        quiz = try c.decodeIfPresent(PracticeQuiz.self, forKey: .quiz)
        statusNow = text(.statusNow)
        emailed = ((try? c.decodeIfPresent(QuizFlag.self, forKey: .emailed)) ?? nil)?.value
        why = text(.why)
        questionId = number(.questionId)
        repeated = ((try? c.decodeIfPresent(QuizFlag.self, forKey: .repeated)) ?? nil)?.value ?? false
        level = number(.level)
    }
}

/// One question as the edit form holds it. `answers` always has four places ("" is not used);
/// `correct` is 1 to 4, or 0 while none is chosen. `uid` is the form's own name for the question,
/// kept while it moves up and down; `serverId` is 0 for a question not saved yet.
struct QuizFormQuestion: Codable, Equatable, Identifiable {
    var uid: String
    var serverId = 0
    var prompt = ""
    var answers = ["", "", "", ""]
    var correct = 0
    var explanation = ""
    var reviewed = false
    /// "Remove question n when I save": the question stays in the form until the save, which
    /// leaves it out (the website's tick; nothing is removed at once).
    var remove = false
    var id: String { uid }

    init(uid: String = UUID().uuidString) { self.uid = uid }

    /// Nothing typed at all: the server leaves such a question out, it does not refuse it.
    var isBlank: Bool {
        func empty(_ s: String) -> Bool { s.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }
        return empty(prompt) && answers.allSatisfy(empty) && empty(explanation)
    }
    /// Not part of the quiz once saved: ticked to be removed, or left completely empty.
    var isLeftOut: Bool { remove || isBlank }
}

/// What the edit form holds. `dueDate` is yyyy-MM-dd or "" for none.
struct QuizForm: Codable, Equatable {
    var title = ""
    var intro = ""
    var language = "en"
    var dueDate = ""
    var questions: [QuizFormQuestion] = [QuizFormQuestion()]
}

/// Whether "Save and assign" sends anything as the form stands. While a question is not ticked
/// nothing is sent: the form shows the server's own sentence naming the questions, in its one
/// error summary, and marks each tick. The server decides again when it is sent (assign_quiz).
struct QuizGate: Equatable {
    let canAssign: Bool
    /// The server's sentence, with the form's numbers: "Tick “I reviewed this question” on every
    /// question before assigning. Not reviewed: question 1, question 3."
    let reason: String
    /// The form's numbers (1-based places) of the questions not ticked.
    let unreviewed: [Int]
}

/// A refusal read from the server's reply.
struct QuizRefusal: Equatable {
    /// The one summary: the server's sentence, or every field's sentence with its field's name.
    var summary = ""
    /// The field a single sentence is about (the form puts VoiceOver on that field); nil when
    /// there is none or more than one.
    var field: String?
    /// Each refused field's sentence by the field's name.
    var fields: [String: String] = [:]
    /// save_quiz with an old edit token (409, conflict true).
    var conflict = false
    /// assign_quiz or reopen_quiz with questions not ticked: their numbers and ids.
    var unreviewed: [Int] = []
    var unreviewedIds: [Int] = []
}

/// The practice quiz rules the screens share: what is sent, what a refusal means, and the words.
enum QuizRules {
    // MARK: Words (the website's, word for word: public/quiz_edit.php, inc/client_quizzes.php)

    static let name = "Practice quizzes"
    static let empty = "No practice quizzes yet."
    static let write = "Write a practice quiz"
    static let draftWithAI = "Draft a practice quiz with AI"
    static let reviewedTick = "I reviewed this question"
    static let optionalAnswers = "Answers 3 and 4 are optional (a true or false question has two answers). A question left completely empty is left out when you save."
    static let aiDrafting = "Drafting the quiz. This can take up to a minute. The draft opens when it is ready."
    static let aiSends = "What is sent to the AI service: the topic or skill, the technology and the track title. If you choose session notes, the last 3 notes on this track are sent with the client’s name and contact details replaced by placeholders. The client’s name, contact details and record numbers are never sent."
    /// Whether practice quizzes are offered to this person. The server says so with "me"
    /// (`quizzes_enabled`, round 1); a 4.45.0 server that does not say is asked by permission.
    static func offered(serverSays: Bool?, canClients: Bool, server445: Bool) -> Bool {
        if let serverSays { return serverSays }
        return canClients && server445
    }

    /// Why session notes are not among the choices: the server's own sentence where it sends
    /// one (`notes_unavailable_reason`, round 1), else the app's reading of the settings.
    static func notesHelp(available: Bool, reason: String?, redaction: Bool?) -> String {
        if available { return "" }
        if let said = reason?.trimmingCharacters(in: .whitespacesAndNewlines), !said.isEmpty { return said }
        return redaction == false ? notesNeedRedaction : noNotesYet
    }

    static let noNotesYet = "This track has no session notes yet."
    static let notesNeedRedaction = "Session notes cannot be used while identifier redaction is turned off in AI assistant settings."
    static let scoreSetsNoLevel = "A quiz score does not set a level: you choose it."
    static let copyHelp = "The copy is a draft on the track you choose, for this client or another. It has no answers and is not assigned until you assign it."
    /// Round 2 (WI2-7): where VoiceOver goes in the list when the quiz it was on has left it
    /// (a draft deleted, from the list or from its sheet). The button VoiceOver was on went
    /// with the row, and nothing was focused. Now: the quiz that took its place; after the last
    /// one, the quiz before it; with no quiz left, "Write a practice quiz" where a quiz can be
    /// written, else the line that says there are none.
    enum ListLanding: Hashable {
        case quiz(Int)
        case write
        case empty
    }

    /// `place`: where the quiz was in the list before it left. `remaining`: the ids listed now.
    static func landing(afterRemovingAt place: Int?, remaining: [Int], canWrite: Bool) -> ListLanding {
        guard !remaining.isEmpty else { return canWrite ? .write : .empty }
        return .quiz(remaining[Swift.min(Swift.max(place ?? 0, 0), remaining.count - 1)])
    }

    static let listHelp = "Short quizzes the client takes in their portal, as often as they like. A draft is not shown to the client until every question is ticked as reviewed and the quiz is assigned."
    static let restoredDraft = "Your unsaved changes from earlier were restored. Cancel, then Discard, removes them. Unsaved changes are kept on this device for 14 days."
    static let savedNotAssigned = "Your changes were saved, but the quiz was not assigned. "
    static let savedNotDrafted = "Your changes were saved, but the question was not drafted again. "

    /// A change the server never answered. Nothing about a quiz waits in the offline queue: a
    /// change is made only while connected, and the words say so.
    enum Unanswered { case create, save, change }
    /// "Practice quizzes are saved on the server only…", naming this device.
    static var serverOnly: String {
        #if os(macOS)
        let device = "Mac"
        #else
        let device = "iPhone"
        #endif
        return "Practice quizzes are saved on the server only: nothing is kept on this \(device) to send later."
    }
    static func unanswered(_ kind: Unanswered) -> String {
        let rule = serverOnly
        switch kind {
        case .create:
            // The same idem_key goes with an unchanged repeat, so the server saves it once.
            return "No answer came from the server, so it isn’t known whether the quiz was saved. \(rule) What you typed is still here. Check your connection, then try again without changing anything: a repeat of the same request is recognised and not saved twice."
        case .save:
            // Saved or not, saving the same text again is safe: the server answers an identical
            // save with success ("repeat": true) and makes nothing twice. Only a save that differs
            // from what the server now holds is refused as a conflict (round 1, IC-9).
            return "No answer came from the server, so it isn’t known whether your changes were saved. \(rule) What you typed is still here. Check your connection and save again without changing anything: a save that already went through is recognised and nothing is saved twice."
        case .change:
            return "No answer came from the server, so it isn’t known whether that was done. \(rule) Check your connection, then look at the quiz before trying again."
        }
    }

    // MARK: A request whose answer never came (round 2: IOS2-4, IOS2-15)

    /// What "Save and assign" does when it is pressed. Before, it always saved first: after an
    /// assign whose answer was lost but which the server had done, that save was refused ("no
    /// longer a draft", with the advice to make a copy), the kept retry key never reached assign_quiz, and the advice
    /// led to a second copy of the quiz for the client.
    enum AssignStep: Equatable {
        /// Save the form, then assign: the usual way, as on the website.
        case saveThenAssign
        /// The earlier assign got no answer and nothing was changed since: assign_quiz goes
        /// again with the same retry key, without a save. The server recognises the repeat and
        /// answers what it answered the first time (or assigns now, if the first never arrived).
        case assignAgain
        /// The earlier assign got no answer and the form was changed since: the server is asked
        /// first whether the quiz is still a draft (`assignStep(afterCheck:)`).
        case checkFirst
    }
    /// `unanswered`: the last assign_quiz for this quiz got no answer. `hasChanges`: the form
    /// differs from what was last saved.
    static func assignStep(unanswered: Bool, hasChanges: Bool) -> AssignStep {
        guard unanswered else { return .saveThenAssign }
        return hasChanges ? .checkFirst : .assignAgain
    }
    /// After asking the server: still a draft, so the earlier assign never arrived and the usual
    /// way applies; no longer a draft, so it did arrive and the repeat is sent for its answer.
    static func assignStep(afterCheck stillDraft: Bool) -> AssignStep { stillDraft ? .saveThenAssign : .assignAgain }

    /// No answer came to assign_quiz. Never "was not assigned": that is not known.
    static var assignUnknown: String {
        "Your changes were saved. No answer came from the server to the assign request, so it isn’t known whether the quiz was assigned. \(serverOnly) "
            + "Check your connection, then press Save and assign again without changing anything: if the quiz was already assigned, that is recognised and the client is not given it twice."
    }
    /// The form was changed after an assign that got no answer, and the server cannot be asked whether it is still a draft.
    static let assignStillUnknown = "It still isn’t known whether the quiz was assigned by your earlier try: the server could not be asked. Nothing was sent. Check your connection, then try again."
    /// The earlier assign did arrive: an assigned quiz cannot be changed, so nothing is saved, and nothing is copied.
    static func assignedByEarlierTry(_ clientName: String) -> String {
        "This quiz was assigned by your earlier try: its answer was lost, but the server did it. An assigned quiz cannot be changed, so what you changed since then was not saved. "
            + "Press “Save and assign to \(them(clientName))” again to hear what the server answered, or Cancel."
    }
    /// Added to the server's sentence when the form held changes made after the assign that went through.
    static let changesAfterAssign = " What you changed after your first try was not saved: an assigned quiz cannot be changed."
    /// No answer came to "Draft question n again with AI" (`timedOut`: the app stopped waiting for the AI service).
    static func regenerateUnknown(_ number: Int, timedOut: Bool) -> String {
        "Your changes were saved. " + (timedOut ? "The AI service took longer than this app waits" : "No answer came from the server")
            + ", so it isn’t known whether question \(number) was drafted again. Press “Draft question \(number) again with AI” again without changing anything: "
            + "a request that already went through is recognised, and the question is not drafted a second time."
    }
    /// The app stopped waiting for a new AI draft. The server may still finish it: the retry key is kept (IOS2-15).
    static let aiDraftTimedOut = "The AI service took longer than this app waits, so it isn’t known whether the quiz was drafted. What you typed is still here. "
        + "Try again without changing anything: if the draft was made, it opens, and it is not drafted a second time."

    /// What the form says after save_quiz answered 409 with conflict true. `saved` is the quiz
    /// as the server holds it now; nil when it could not be fetched.
    static func conflictText(_ saved: PracticeQuiz?) -> String {
        var text = "This quiz changed after you opened it, so your changes were not saved. What you typed is still in the form below."
        if let saved {
            let n = saved.questions.count
            text += " The saved version now has the title “\(saved.title)”, \(n) question\(n == 1 ? "" : "s") and the status \(saved.status)."
            if !saved.canEdit { text += " It is no longer a draft, so it cannot be changed." }
        }
        return text
    }

    /// What a quiz can be drafted from, as offered: without session notes when they cannot be
    /// used (no notes on the track, or identifier redaction is off) and without the curriculum
    /// skill when no skill is set up. The server refuses those either way.
    static func sources(_ choices: QuizChoicesResponse) -> [QuizChoice] {
        choices.sources.filter { ($0.value != "notes" || choices.aiNotesAvailable) && ($0.value != "skill" || !choices.skills.isEmpty) }
    }

    /// The language picker's choices: the server's, or English and Spanish when it sent none;
    /// the quiz's own language stays choosable when it is not among them.
    static func languageChoices(_ server: [QuizChoice], current: String) -> [QuizChoice] {
        var out = server.isEmpty ? [QuizChoice(value: "en", label: "English"), QuizChoice(value: "es", label: "Spanish")] : server
        if !current.isEmpty, !out.contains(where: { $0.value == current }) { out.append(QuizChoice(value: current, label: current)) }
        return out
    }
    static func languageName(_ code: String, among choices: [QuizChoice] = []) -> String {
        languageChoices(choices, current: code).first { $0.value == code }?.label ?? code
    }

    /// "This client" where the client's name is not known.
    static func who(_ clientName: String) -> String {
        clientName.trimmingCharacters(in: .whitespaces).isEmpty ? "This client" : clientName
    }
    static func them(_ clientName: String) -> String {
        clientName.trimmingCharacters(in: .whitespaces).isEmpty ? "this client" : clientName
    }

    // Results. The server's `message` is said where it sends one; these are the website's
    // sentences for when it sends none, and for a question drafted again (the website's flash,
    // which says the other changes were saved, as all three clients do).
    static func savedDraft(_ clientName: String) -> String { "Quiz saved as a draft. \(who(clientName)) cannot see it until you assign it." }
    static func draftReady(_ clientName: String) -> String {
        "Draft ready. Read each question, change what is wrong, and tick “I reviewed this question”. \(who(clientName)) cannot see it until you assign it."
    }
    static func regenerated(_ number: Int) -> String {
        "Your changes were saved, and question \(number) was drafted again with AI. Read it and tick “I reviewed this question” when it is right."
    }
    static func removeTick(_ number: Int) -> String { "Remove question \(number) when I save" }
    static func unreviewedSentence(_ numbers: [Int]) -> String {
        "Tick “I reviewed this question” on every question before assigning. Not reviewed: "
            + numbers.map { "question \($0)" }.joined(separator: ", ") + "."
    }
    static let notTicked = "Not ticked as reviewed."

    static func titleNew(_ clientName: String) -> String { "New practice quiz — \(them(clientName))" }
    static func titleAI(_ clientName: String) -> String { "Draft a practice quiz with AI — \(them(clientName))" }
    static func titleEdit(_ title: String, _ clientName: String) -> String { "Edit practice quiz: \(title) — \(them(clientName))" }
    static func titleRead(_ title: String, _ clientName: String) -> String { "Practice quiz: \(title) — \(them(clientName))" }

    static func draftNotice(_ clientName: String, ai: Bool) -> String {
        "\(who(clientName)) cannot see this quiz until you assign it. Read every question, change anything that is wrong, and tick “I reviewed this question” on each one. A quiz can be assigned only when every question is ticked."
            + (ai ? " This draft was written by AI and can be wrong: check each right answer." : "")
    }
    static func aiNotice(_ clientName: String) -> String {
        "The AI writes a draft. Nothing is shown to \(them(clientName)) until you have read every question, corrected it, ticked it as reviewed and assigned the quiz. AI can be wrong, so check each right answer."
    }
    static func assignedNotice(_ clientName: String) -> String { "\(who(clientName)) can take this quiz in their portal as many times as they like." }
    static func closedNotice(_ clientName: String) -> String { "This quiz is closed. \(who(clientName)) can read their results but can no longer answer it." }
    static let lockedNotice = "Its questions can no longer be changed: to change them, copy the quiz and edit the copy."
    static func noResults(_ clientName: String) -> String { "\(who(clientName)) has not answered this quiz yet." }

    static func askAssign(title: String, clientName: String) -> String {
        "Save and assign this quiz to \(them(clientName))? They will see it in their portal" + (title.isEmpty ? "." : ": \(title).")
    }
    static func askDelete(title: String, clientName: String) -> String { "Delete the draft quiz “\(title)” for \(them(clientName))? This cannot be undone." }
    static func askClose(title: String, clientName: String) -> String {
        "Close the quiz “\(title)” for \(them(clientName))? They can still read their results, but can no longer answer it."
    }
    static func askReopen(title: String, clientName: String) -> String { "Reopen the quiz “\(title)” for \(them(clientName))? They will be able to take it again." }
    static func askRegenerate(number: Int, title: String) -> String {
        "Draft question \(number) of “\(title)” again with AI? Your other changes are saved first. This question’s text is replaced and its review tick is cleared."
    }
    /// 1,000 as the website writes it.
    static func grouped(_ n: Int) -> String {
        n >= 1000 ? "\(n / 1000)," + String(String(1000 + n % 1000).dropFirst()) : String(n)
    }

    // Hints, said inside each field's label (the owner's rule: a hint adds no stop).
    static func titleHint(_ l: QuizLimits) -> String { "Up to \(grouped(l.title)) characters. The client sees it." }
    static func introHint(_ l: QuizLimits) -> String { "(optional) Shown to the client above the questions. Up to \(grouped(l.intro)) characters." }
    static let languageHint = "The language the questions are written in, so the client’s screen reader uses the right voice."
    static func questionGroupHint(_ l: QuizLimits) -> String { "Two to four answers, each up to \(grouped(l.option)) characters." }
    static func promptHint(_ l: QuizLimits) -> String { "Up to \(grouped(l.prompt)) characters." }
    static func explanationHint(_ l: QuizLimits) -> String {
        "(optional) Why that answer is right. The client reads it after checking their answers. Up to \(grouped(l.explanation)) characters."
    }
    static func topicHint(_ l: QuizLimits) -> String {
        "Needed when the quiz is about a topic you type. Up to \(grouped(l.topic)) characters. For example: reading tables with JAWS. Do not type the client’s name."
    }
    static func technologyHint(_ l: QuizLimits) -> String { "(optional) The screen reader, device or app, up to \(grouped(l.technology)) characters. For example: JAWS." }
    static let skillHint = "Needed when the quiz is about a curriculum skill."
    static func noteHint(_ l: QuizLimits) -> String { "(optional) Up to \(grouped(l.note)) characters. Kept with the level in the client’s competency history." }

    // MARK: Field names (the names errors are tied to; the website's summary uses the same)

    static func promptName(_ n: Int) -> String { "Question \(n)" }
    static func answerName(_ n: Int, _ a: Int) -> String { "Question \(n), answer \(a)" }
    static func correctName(_ n: Int) -> String { "Question \(n), right answer" }
    static func explanationName(_ n: Int) -> String { "Question \(n), explanation" }
    static func reviewedName(_ n: Int) -> String { "Question \(n), reviewed" }

    /// A question's key of the server's `errors` ("q2_a1"): the question's number among those
    /// sent, and the part.
    private static func questionKey(_ key: String) -> (number: Int, part: String)? {
        guard key.hasPrefix("q"), let bar = key.firstIndex(of: "_"),
              let n = Int(key[key.index(after: key.startIndex)..<bar]), n > 0 else { return nil }
        return (n, String(key[key.index(after: bar)...]))
    }

    /// The form's numbers of the questions save_quiz sends, in order: the server numbers its
    /// `q{n}` errors by place among those sent, and a question ticked "remove when I save" is not sent.
    static func sentNumbers(_ form: QuizForm) -> [Int] {
        form.questions.enumerated().filter { !$0.element.remove }.map { $0.offset + 1 }
    }

    /// The name of the field a key of the server's `errors` is about; nil for a key this app
    /// does not know (its sentence is still in the summary). `numbers`: sentNumbers, so a
    /// question's error is named with the number the form shows.
    static func fieldName(_ key: String, numbers: [Int] = []) -> String? {
        switch key {
        case "title": return "Title"
        case "intro": return "Introduction"
        case "language": return "Language of the quiz"
        case "due_date": return "Due date"
        case "questions": return "Questions"
        case "source": return "What the quiz is about"
        case "topic": return "Topic"
        case "skill_id": return "Curriculum skill"
        case "technology": return "Technology"
        case "count": return "Number of questions"
        case "type": return "Kind of question"
        case "level": return "Level"
        case "note": return "Note"
        case "to_track", "track_id": return "Copy to"
        default: break
        }
        guard let q = questionKey(key) else { return nil }
        let n = q.number <= numbers.count ? numbers[q.number - 1] : q.number
        switch q.part {
        case "prompt": return promptName(n)
        case "a1": return answerName(n, 1)
        case "a2": return answerName(n, 2)
        case "a3": return answerName(n, 3)
        case "a4": return answerName(n, 4)
        case "correct": return correctName(n)
        case "expl": return explanationName(n)
        default: return nil
        }
    }

    /// Where a key of `errors` comes in the form, so the summary reads in the form's order.
    static func fieldOrder(_ key: String) -> Int {
        let head = ["title", "intro", "language", "due_date", "source", "topic", "skill_id", "technology", "count", "type", "level", "note", "questions"]
        if let i = head.firstIndex(of: key) { return i }
        guard let q = questionKey(key) else { return 100_000 }
        let parts = ["prompt", "a1", "a2", "a3", "a4", "correct", "expl"]
        return 100 + q.number * 10 + (parts.firstIndex(of: q.part) ?? 9)
    }

    // MARK: Refusals

    /// What a refusal (the reply with ok false) says. One refused field: its sentence with the
    /// field's name first, and VoiceOver goes to that field. Several: one summary naming each
    /// field, which takes VoiceOver, and each field shows its own sentence. `fallback` is the
    /// error's own text when the reply could not be read; `numbers` is sentNumbers for a save.
    static func refusal(_ reply: [String: Any]?, fallback: String, numbers: [Int] = []) -> QuizRefusal {
        var out = QuizRefusal()
        let sentence = (reply?["error"] as? String).flatMap { $0.isEmpty ? nil : $0 } ?? fallback
        out.summary = sentence
        out.conflict = (reply?["conflict"] as? Bool) == true
        out.unreviewed = ints(reply?["unreviewed"])
        out.unreviewedIds = ints(reply?["unreviewed_ids"])
        let errors = ((reply?["errors"] as? [String: Any]) ?? [:]).compactMapValues { $0 as? String }.filter { !$0.value.isEmpty }
        let keys = errors.keys.sorted { (fieldOrder($0), $0) < (fieldOrder($1), $1) }
        if keys.count == 1, let key = keys.first, let text = errors[key] {
            if let name = fieldName(key, numbers: numbers) {
                out.summary = "\(name): \(text)"
                // "Questions" is no one field: its sentence stays with the summary.
                if key != "questions" { out.field = name; out.fields[name] = text }
            } else {
                out.summary = text
            }
        } else if keys.count > 1 {
            var lines: [String] = []
            for key in keys {
                guard let text = errors[key] else { continue }
                if let name = fieldName(key, numbers: numbers) {
                    lines.append("\(name): \(text)")
                    if key != "questions" { out.fields[name] = text }
                } else {
                    lines.append(text)
                }
            }
            // A full stop, not a colon, after the opening words: a message that starts with a
            // short name and a colon is read by the forms as being about the field of that name.
            out.summary = "Please fix the following. " + lines.joined(separator: " ")
        }
        return out
    }

    private static func ints(_ value: Any?) -> [Int] {
        ((value as? [Any]) ?? []).compactMap { ($0 as? NSNumber)?.intValue ?? ($0 as? String).flatMap { Int($0) } }
    }

    /// The form's ticks an "unreviewed" refusal is about, by field name: by the questions' ids
    /// where the form knows them, else by their numbers among the questions the quiz keeps.
    static func unreviewedFields(_ refusal: QuizRefusal, in form: QuizForm) -> [String: String] {
        var out: [String: String] = [:]
        let kept = form.questions.enumerated().filter { !$0.element.isLeftOut }
        for (place, item) in kept.enumerated() {
            let byId = item.element.serverId > 0 && refusal.unreviewedIds.contains(item.element.serverId)
            let byNumber = refusal.unreviewedIds.isEmpty && refusal.unreviewed.contains(place + 1)
            if byId || byNumber { out[reviewedName(item.offset + 1)] = notTicked }
        }
        return out
    }

    // MARK: The assign gate

    /// "Save and assign" sends nothing while a question the quiz keeps is not ticked. (A question
    /// left completely empty, or ticked to be removed, is not part of the saved quiz.) A form with
    /// no question at all is sent: the server says what is missing, in its own words.
    static func assignGate(_ form: QuizForm) -> QuizGate {
        let unticked = form.questions.enumerated().filter { !$0.element.isLeftOut && !$0.element.reviewed }.map { $0.offset + 1 }
        if unticked.isEmpty { return QuizGate(canAssign: true, reason: "", unreviewed: []) }
        return QuizGate(canAssign: false, reason: unreviewedSentence(unticked), unreviewed: unticked)
    }

    /// Each unticked box of the gate, by field name, to mark it.
    static func gateFields(_ gate: QuizGate) -> [String: String] {
        var out: [String: String] = [:]
        for n in gate.unreviewed { out[reviewedName(n)] = notTicked }
        return out
    }

    // MARK: What is sent

    /// save_quiz. A new quiz: `track_id` (the caller adds a fresh idem_key). An existing draft:
    /// `id` and the edit token it was opened with. The whole list of questions in order, each
    /// with its id (0: new), its four answer places and its 1-based right answer. A question
    /// ticked "remove when I save" is left out; one the form holds empty is sent (the server
    /// leaves it out), so the server's `q{n}` field names follow sentNumbers.
    /// Nothing here can assign a quiz: `status` and the reviewer are never sent.
    static func saveBody(_ form: QuizForm, quizId: Int?, trackId: Int, editToken: String?) -> [String: Any] {
        var body: [String: Any] = [
            "title": form.title, "intro": form.intro, "language": form.language, "due_date": form.dueDate,
            "questions": form.questions.filter { !$0.remove }.map { q -> [String: Any] in
                ["id": q.serverId, "prompt": q.prompt, "options": Array((q.answers + ["", "", "", ""]).prefix(4)),
                 "correct": q.correct, "explanation": q.explanation, "reviewed": q.reviewed]
            },
        ]
        if let quizId, quizId > 0 {
            body["id"] = quizId
            body["edit_token"] = editToken ?? ""
        } else {
            body["track_id"] = trackId
        }
        return body
    }

    /// quiz_ai_draft for a new draft (the caller adds a fresh idem_key).
    static func aiBody(trackId: Int, source: String, topic: String, skillId: Int?, technology: String, count: Int, type: String, language: String) -> [String: Any] {
        var body: [String: Any] = ["track_id": trackId, "source": source, "topic": source == "topic" ? topic : "",
                                   "technology": technology, "count": count, "type": type, "language": language]
        if source == "skill", let skillId, skillId > 0 { body["skill_id"] = skillId }
        return body
    }

    /// quiz_ai_draft for one question drafted again (the caller adds a fresh idem_key).
    static func regenerateBody(quizId: Int, questionId: Int) -> [String: Any] { ["quiz_id": quizId, "question_id": questionId] }

    /// What the form holds, as text, to tell whether anything was changed (the questions' own
    /// names in the form are left out).
    static func signature(_ form: QuizForm) -> String {
        let body = saveBody(form, quizId: nil, trackId: 0, editToken: nil)
        guard let data = try? JSONSerialization.data(withJSONObject: body, options: [.sortedKeys]) else { return "" }
        return String(decoding: data, as: UTF8.self)
    }

    // MARK: The form and the server's quiz

    static func formQuestion(_ q: QuizQuestion, uid: String = UUID().uuidString) -> QuizFormQuestion {
        var out = QuizFormQuestion(uid: uid)
        out.serverId = q.id
        out.prompt = q.prompt
        out.answers = Array((q.options + ["", "", "", ""]).prefix(4))
        out.correct = (1...4).contains(q.correct) ? q.correct : 0
        out.explanation = q.explanation
        out.reviewed = q.reviewed
        return out
    }

    /// The form for a quiz as the server holds it. `old` is the form that was just saved (or
    /// opened): a question keeps its name in the form, so the screen keeps its place. A question
    /// is matched by its id, else (one saved for the first time) by its place among the written
    /// questions.
    static func form(from quiz: PracticeQuiz, keeping old: QuizForm? = nil) -> QuizForm {
        var form = QuizForm()
        form.title = quiz.title
        form.intro = quiz.intro
        form.language = quiz.language
        form.dueDate = quiz.dueDate.map { String($0.prefix(10)) } ?? ""
        let written = (old?.questions ?? []).filter { !$0.isLeftOut }
        var used = Set<String>()
        form.questions = quiz.questions.enumerated().map { place, q in
            var uid: String?
            if let match = written.first(where: { $0.serverId == q.id && q.id > 0 }) { uid = match.uid }
            else if written.count == quiz.questions.count, written[place].serverId == 0 { uid = written[place].uid }
            if let found = uid, used.contains(found) { uid = nil }
            let question = formQuestion(q, uid: uid ?? UUID().uuidString)
            used.insert(question.uid)
            return question
        }
        // A draft always shows one question to write in.
        if form.questions.isEmpty { form.questions = [QuizFormQuestion()] }
        return form
    }

    /// After one question was drafted again: only that question's text is replaced and its tick
    /// cleared. Nothing else in the form is touched. False when the question is not in the form
    /// or not in the reply.
    @discardableResult
    static func applyRegenerated(_ form: inout QuizForm, from quiz: PracticeQuiz, questionId: Int) -> Bool {
        guard questionId > 0, let fresh = quiz.questions.first(where: { $0.id == questionId }),
              let i = form.questions.firstIndex(where: { $0.serverId == questionId }) else { return false }
        var question = formQuestion(fresh, uid: form.questions[i].uid)
        question.reviewed = false   // drafting a question again always clears its tick
        form.questions[i] = question
        return true
    }

    /// Moves the question at `index` one place up (-1) or down (+1); false at either end.
    @discardableResult
    static func move(_ form: inout QuizForm, at index: Int, by step: Int) -> Bool {
        let to = index + step
        guard form.questions.indices.contains(index), form.questions.indices.contains(to), step != 0 else { return false }
        form.questions.swapAt(index, to)
        return true
    }

    // MARK: Words about a quiz

    /// A list row's lines after the title: status and ticks, the due date, the latest and best
    /// score. `day` writes a yyyy-MM-dd date in words.
    static func rowLines(_ row: PracticeQuizRow, showTrack: Bool, day: (String) -> String) -> [String] {
        var lines: [String] = []
        if row.status == "Draft" {
            lines.append("Draft, \(row.reviewed) of \(row.questions) question\(row.questions == 1 ? "" : "s") reviewed")
        } else {
            lines.append("\(row.status), \(row.questions) question\(row.questions == 1 ? "" : "s")")
        }
        if let due = row.dueDate { lines.append("Due \(day(due))") }
        if row.status == "Draft" {
            lines.append("Not assigned")
        } else if row.attempts == 0 {
            lines.append("Not answered yet")
        } else {
            var latest = "Latest: " + (row.latestText.isEmpty ? "\(row.latestScore ?? 0) of \(row.latestTotal ?? 0) right" : row.latestText)
            if let at = row.latestAt { latest += ", \(day(String(at.prefix(10))))" }
            latest += " (\(row.attempts) attempt\(row.attempts == 1 ? "" : "s"))"
            lines.append(latest)
            if let best = row.bestScore { lines.append("Best: \(best) of \(row.latestTotal ?? row.questions)") }
        }
        if showTrack, !row.trackTitle.isEmpty { lines.append("Track: \(row.trackTitle)") }
        return lines
    }

    /// "Latest: 3 of 3 right on Dec 9, 2026. Best: 3 of 3. Every attempt is kept."
    static func resultsSummary(_ attempts: [QuizAttempt], dateTime: (String) -> String) -> String {
        guard let latest = attempts.first else { return "" }
        let best = attempts.map(\.score).max() ?? latest.score
        return "Latest: \(latest.scoreText) on \(dateTime(latest.submittedAt)). Best: \(best) of \(latest.total). Every attempt is kept."
    }

    /// "Latest attempt, Dec 9, 2026: 3 of 3 right" (the newest) or "Attempt, …".
    static func attemptTitle(_ attempt: QuizAttempt, latest: Bool, dateTime: (String) -> String) -> String {
        "\(latest ? "Latest attempt" : "Attempt"), \(dateTime(attempt.submittedAt)): \(attempt.scoreText)"
    }

    /// One answer of an attempt in words (never colour alone): what was answered, "Right." or
    /// "Not right.", and the right answer when it was not. Answers are 1-based; 0 is no answer.
    /// The parts are apart so the quiz's own text can carry the quiz's language.
    struct AnswerWords: Equatable {
        let prompt: String
        /// The answer chosen; nil: no answer.
        let chosen: String?
        let right: Bool
        /// The right answer's text, given only when the answer was not right.
        let rightAnswer: String?
        var verdict: String { right ? "Right." : "Not right." }
    }
    static func answerWords(_ answer: QuizAnswer, in questions: [QuizQuestion]) -> AnswerWords {
        let question = questions.first { $0.id == answer.questionId } ?? questions.first { $0.number == answer.number }
        let options = question?.options ?? []
        func option(_ n: Int) -> String? { n >= 1 && n <= options.count ? options[n - 1] : nil }
        return AnswerWords(prompt: question?.prompt ?? "Question \(answer.number)",
                           chosen: option(answer.chosen), right: answer.right,
                           rightAnswer: answer.right ? nil : option(answer.correct))
    }

    /// The copy list's choices: this quiz's own track first, then the caller's active tracks
    /// ("Client: track"), each once.
    static func copyChoices(own: (id: Int, label: String), tracks: [(id: Int, client: String, title: String)]) -> [(id: Int, label: String)] {
        var out = [own]
        for t in tracks where t.id != own.id && !out.contains(where: { $0.id == t.id }) {
            out.append((t.id, "\(t.client): \(t.title)"))
        }
        return out
    }
}

// MARK: - Screens

/// A training track a quiz can be written on or copied to, as a picker shows it.
struct QuizTrackChoice: Identifiable, Hashable {
    let id: Int
    let title: String
}

/// What a quiz sheet opens with: a new quiz written by hand, the "draft with AI" form, or a quiz
/// that exists (a draft opens in the editor, an assigned or closed quiz with its results).
enum QuizStart: Identifiable, Hashable {
    case write
    case draftWithAI
    case open(Int)
    var id: String {
        switch self {
        case .write: return "write"
        case .draftWithAI: return "ai"
        case .open(let id): return "quiz-\(id)"
        }
    }
}

/// What the sheet shows now. One screen follows another in place (the AI's draft opens in the
/// editor; a copy opens from the quiz it was copied from), each starting afresh.
private enum QuizScreen {
    case opening(Int)
    case failed(Int, String)
    case write
    case draftWithAI
    case edit(PracticeQuiz, aiAvailable: Bool, limits: QuizLimits, languages: [QuizChoice])
    case read(PracticeQuiz, limits: QuizLimits)
}

/// The quiz's own text (a title, a question, an answer) marked with the quiz's language, so
/// VoiceOver reads a Spanish quiz with a Spanish voice; the app's own words around it are not marked.
private func quizText(_ text: String, language: String) -> AttributedString {
    var out = AttributedString(text)
    if !language.isEmpty { out.languageIdentifier = language }
    return out
}

/// A button's name that ends with a quiz's title, "Review and assign: <title>" (round 2,
/// WI2-8): one name, one stop, with the title marked with the quiz's language, so VoiceOver
/// says a Spanish title with a Spanish voice here as it does in the row above. These names
/// were plain text, read in the app's language. (A system question's title cannot carry a
/// language; those stay as they are.)
private func quizNamed(_ words: String, _ title: String, language: String) -> Text {
    Text(AttributedString(words + ": ") + quizText(title, language: language))
}

/// What to say when a quiz request failed: the server's sentence, or, when no answer came, that
/// quizzes are changed only while connected (nothing is queued).
private func quizFailure(_ error: Error, _ kind: QuizRules.Unanswered) -> String {
    if case APIError.network = error { return QuizRules.unanswered(kind) }
    return error.localizedDescription
}

/// After a request that drafts with AI failed (round 2, IOS2-15): the retry key is kept when no
/// answer came, when the server is still working on it, and also when the app's own time limit
/// ended the wait. The server may finish after that; a new key would then draft (and count) a
/// second time. Returns whether it is unknown that the request was done.
@MainActor private func quizDraftFailed(_ error: Error, _ idem: inout IdemKey) -> Bool {
    if API.isAITimeout(error) { return true }
    idem.failed(error)
    return IdemKey.keeps(error)
}

/// Shows a refusal in a form: one refused field gets the error and VoiceOver (the forms' usual
/// way); several are listed in the one summary, which takes VoiceOver, and each field shows its
/// own sentence (QuizFieldError). `prefix` comes before the summary ("Your changes were saved, but…").
@MainActor private func showQuizRefusal(_ refusal: QuizRefusal, prefix: String = "", error: inout String?, fields: inout [String: String]) {
    if prefix.isEmpty, let field = refusal.field {
        fields = [:]
        showFormError(refusal.summary, in: &error, field: field)
    } else {
        fields = refusal.fields
        showFormError(prefix + refusal.summary, in: &error)
    }
}

/// One of several refused fields: its sentence is shown under it in words and is part of its
/// spoken name, while VoiceOver goes to the form's one error summary (the pattern of the
/// administration forms). A field with no sentence of its own is left to the form's marking.
private struct QuizFieldError: ViewModifier {
    let error: String?
    let name: String
    func body(content: Content) -> some View {
        content
            .transformEnvironment(\.formErrorTarget) { target in
                if let error { target = FormErrorTarget(message: "Field: \(error)", field: name, token: 1) }
            }
            .transformEnvironment(\.formErrorClaim) { claim in
                if error != nil { claim = nil }
            }
    }
}

private extension View {
    func quizFieldError(_ errors: [String: String], _ name: String) -> some View {
        modifier(QuizFieldError(error: errors[name], name: name))
    }
}

/// A result shown at the top of a quiz sheet. The one a screen opens with takes VoiceOver, which
/// reads it once; one that arrives while the screen is open is announced by its screen instead.
private struct QuizNotice: View {
    let text: String
    let takesFocus: Bool
    /// Called when this notice has taken VoiceOver (round 2, IOS2-5): the screen then never
    /// lets it take VoiceOver again. The notice a screen opens with ("Draft ready…") comes back
    /// each time a later result is cleared, and it used to take VoiceOver again 0.7 seconds
    /// later, away from the new error that was being read.
    var taken: () -> Void = {}
    @AccessibilityFocusState private var focused: Bool
    var body: some View {
        Text(text).font(.callout.weight(.semibold))
            .fixedSize(horizontal: false, vertical: true)
            .accessibilityFocused($focused)
            .task {
                guard takesFocus else { return }
                try? await Task.sleep(nanoseconds: 700_000_000)
                guard !Task.isCancelled else { return }
                focused = true
                taken()
            }
    }
}

extension API {
    /// Whether practice quizzes are offered to the person signed in (QuizRules.offered).
    var quizzesOffered: Bool {
        QuizRules.offered(serverSays: quizzesEnabled, canClients: can("clients"), server445: serverAtLeast(4, 45))
    }
}

// MARK: The list of a track's or a client's quizzes

/// "Practice quizzes": on a client's record (every quiz of the client, with its track) under
/// Homework, and on a track's screen. Each quiz with its status, due date and latest and best
/// score; its buttons are named with the quiz. Shown to staff with client access, on a server
/// that has quizzes (4.45.0). Read from the server each time, as Homework is: no kept copy.
struct PracticeQuizzesSection: View {
    @EnvironmentObject var api: API
    /// On a client's record: the client. Nil on a track's screen.
    var clientId: Int? = nil
    /// On a track's screen: the track. Nil on a client's record.
    var trackId: Int? = nil
    /// The tracks a new quiz can be written on here.
    let tracks: [QuizTrackChoice]
    var clientName = ""
    /// Changed by the screen around it when it refreshes, so this section reloads with it.
    var reloadToken = 0

    @State private var quizzes: [PracticeQuizRow] = []
    @State private var aiAvailable = false
    @State private var loaded = false
    @State private var error: String?
    /// The screen's one sheet (ScreenSheets): the quiz sheet is opened through it, never from a
    /// modifier on this Section, which every row of the section would carry (round 1, IC-1).
    @Environment(\.screenSheets) private var sheets
    /// The client's name as the server gives it with the list (4.45.0 round 1); until it has,
    /// and on a server that does not send it, the name the screen around this section knows.
    @State private var serverClient = ""
    /// The result of a sheet, said once the sheet has closed.
    @State private var sheetResult: String?
    /// The quiz and the change ("delete", "close", "reopen") being asked about.
    @State private var asking: String?
    @State private var busy = false
    /// After Close or Reopen leaves with the reload, VoiceOver is put on that quiz's words.
    /// After a delete (round 2, WI2-7) on what took the quiz's place (QuizRules.landing).
    @AccessibilityFocusState private var focusedSpot: QuizRules.ListLanding?

    /// Whether this person is offered practice quizzes: what the server says (`quizzes_enabled`
    /// with "me", round 1) where it says so; an older 4.45.0 server is asked by permission.
    private var offered: Bool { api.quizzesOffered }
    private var shownClient: String { serverClient.isEmpty ? clientName : serverClient }
    /// The client a quiz is for, in a question that names them.
    private func client(of quiz: PracticeQuizRow) -> String { quiz.clientName.isEmpty ? shownClient : quiz.clientName }

    var body: some View {
        if offered {
            HeadedSection(loaded ? "\(QuizRules.name) (\(quizzes.count))" : QuizRules.name) {
                if let error { ErrorBanner(message: error) }
                if !loaded && error == nil {
                    // Always a row while loading, so the section never reads as "no quizzes".
                    ProgressView("Loading practice quizzes…")
                } else if loaded && quizzes.isEmpty {
                    Text(QuizRules.empty).foregroundStyle(Color.secondaryText)
                        .accessibilityFocused($focusedSpot, equals: .empty)
                }
                ScopedForEach("quiz", quizzes) { quiz in
                    quizRow(quiz)
                }
                if !tracks.isEmpty {
                    Button { open(.write) } label: { Label(QuizRules.write, systemImage: "plus") }
                        .helpInLabel(QuizRules.listHelp, label: QuizRules.write)
                        .accessibilityFocused($focusedSpot, equals: .write)
                    // Only when the server says AI drafting is on (the "quiz" AI feature).
                    if aiAvailable {
                        Button { open(.draftWithAI) } label: { Label(QuizRules.draftWithAI, systemImage: "sparkles") }
                            .helpInLabel("AI writes a draft for you to read, correct and tick before the client can see it.", label: QuizRules.draftWithAI)
                    }
                }
            }
            .sectionLoad(id: reloadToken) { await load() }
        }
    }

    /// Opens the quiz sheet, once, as the screen's sheet. A sheet's result is said once it has
    /// closed (closing it cut off a message said inside), and the list is read again.
    private func open(_ start: QuizStart) {
        // The quiz opened, and where it is in the list now (round 2, WI2-7).
        let opened: Int? = { if case .open(let id) = start { return id } else { return nil } }()
        let place = opened.flatMap { id in quizzes.firstIndex { $0.id == id } }
        sheets?.open(onDismiss: {
            let message = sheetResult
            sheetResult = nil
            guard let opened, message != nil else {
                if let message { announceAfterDismiss(message) }
                // Reloaded however the sheet closes: a draft saved in it, a quiz closed or copied.
                Task { await load() }
                return
            }
            // A quiz was opened and something was done to it. The list is read again first:
            // if the quiz has left it (Delete this draft), the button VoiceOver came back to
            // went with its row, so VoiceOver is put on what took its place, and only then is
            // the result said, once (said first, the move would cut it off).
            Task {
                await load()
                if loaded, error == nil, !quizzes.contains(where: { $0.id == opened }) {
                    try? await Task.sleep(nanoseconds: 150_000_000)
                    focusedSpot = QuizRules.landing(afterRemovingAt: place, remaining: quizzes.map(\.id), canWrite: !tracks.isEmpty)
                }
                if let message { announceAfterDismiss(message) }
            }
        }) {
            QuizSheet(start: start, trackId: trackId, tracks: tracks, clientName: shownClient,
                      draftScope: trackId.map { "track-\($0)" } ?? "client-\(clientId ?? 0)") { message in sheetResult = message }
        }
    }

    /// One quiz: its words as one item, then its buttons, each named with the quiz.
    @ViewBuilder private func quizRow(_ quiz: PracticeQuizRow) -> some View {
        let lines = QuizRules.rowLines(quiz, showTrack: trackId == nil, day: { formatDate($0) })
        let draft = quiz.status == "Draft"
        let openText = draft ? "Review and assign" : "Results and answers"
        VStack(alignment: .leading, spacing: 3) {
            VStack(alignment: .leading, spacing: 3) {
                Text(quizText(quiz.title, language: quiz.language)).font(.body.weight(.medium))
                Text(lines.joined(separator: "\n")).font(.callout).foregroundStyle(Color.secondaryText)
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            // The quiz's words are one item, read in full with the title in the quiz's language;
            // the buttons below are the next items (and on the iPhone's Actions rotor).
            .accessibilityElement(children: .ignore)
            .accessibilityLabel(Text(quizText(quiz.title, language: quiz.language) + AttributedString(". " + lines.joined(separator: ". ") + ".")))
            .accessibilityFocused($focusedSpot, equals: .quiz(quiz.id))
            .onPhoneRow {
                $0.accessibilityActions {
                    Button(openText) { open(.open(quiz.id)) }
                    if draft { Button("Delete draft") { asking = "delete-\(quiz.id)" } }
                    else if quiz.status == "Assigned" { Button("Close") { asking = "close-\(quiz.id)" } }
                    else { Button("Reopen") { asking = "reopen-\(quiz.id)" } }
                }
            }
            Button(openText) { open(.open(quiz.id)) }
                .font(.callout)
                .borderedButton()
                .controlSize(.largeTarget)   // at least 44 points tall
                .accessibilityLabel(quizNamed(openText, quiz.title, language: quiz.language))
                .accessibilityInputLabels([openText, "\(openText) \(quiz.title)"])
            if draft {
                // Deleting cannot be undone: asked first, naming the quiz and the client.
                Button("Delete draft", role: .destructive) { asking = "delete-\(quiz.id)" }
                    .font(.callout)
                    .buttonStyle(.bordered)
                    .controlSize(.largeTarget)
                    .destructiveTint()
                    .disabled(busy)
                    .accessibilityLabel(quizNamed("Delete draft", quiz.title, language: quiz.language))
                    .accessibilityInputLabels(["Delete draft", "Delete draft \(quiz.title)"])
                    .confirmationDialog(QuizRules.askDelete(title: quiz.title, clientName: client(of: quiz)),
                                        isPresented: asked("delete-\(quiz.id)"), titleVisibility: .visible) {
                        Button("Delete draft", role: .destructive) { Task { await change("delete_quiz", quiz, done: "Draft deleted.") } }
                        Button("Cancel", role: .cancel) {}
                    }
            } else if quiz.status == "Assigned" {
                Button("Close") { asking = "close-\(quiz.id)" }
                    .font(.callout)
                    .borderedButton()
                    .controlSize(.largeTarget)
                    .disabled(busy)
                    .accessibilityLabel(quizNamed("Close the quiz", quiz.title, language: quiz.language))
                    .accessibilityInputLabels(["Close", "Close \(quiz.title)"])
                    .confirmationDialog(QuizRules.askClose(title: quiz.title, clientName: client(of: quiz)),
                                        isPresented: asked("close-\(quiz.id)"), titleVisibility: .visible) {
                        Button("Close this quiz") { Task { await change("close_quiz", quiz, done: "Quiz closed.") } }
                        Button("Cancel", role: .cancel) {}
                    }
            } else {
                Button("Reopen") { asking = "reopen-\(quiz.id)" }
                    .font(.callout)
                    .borderedButton()
                    .controlSize(.largeTarget)
                    .disabled(busy)
                    .accessibilityLabel(quizNamed("Reopen the quiz", quiz.title, language: quiz.language))
                    .accessibilityInputLabels(["Reopen", "Reopen \(quiz.title)"])
                    .confirmationDialog(QuizRules.askReopen(title: quiz.title, clientName: client(of: quiz)),
                                        isPresented: asked("reopen-\(quiz.id)"), titleVisibility: .visible) {
                        Button("Reopen this quiz") { Task { await change("reopen_quiz", quiz, done: "Quiz reopened.") } }
                        Button("Cancel", role: .cancel) {}
                    }
            }
        }
        .padding(.vertical, 2)
    }

    private func asked(_ what: String) -> Binding<Bool> {
        Binding(get: { asking == what }, set: { if !$0 && asking == what { asking = nil } })
    }

    private func load() async {
        guard offered else { return }
        do {
            let query = trackId.map { ["track": String($0)] } ?? ["client": String(clientId ?? 0)]
            let reply: QuizListResponse = try await api.call("quizzes", query: query)
            quizzes = reply.quizzes
            aiAvailable = reply.aiAvailable
            serverClient = reply.clientName
            loaded = true
            error = nil
        } catch {
            // A load replaced by a newer one, or the screen closing, is not a failure to report.
            guard !Task.isCancelled else { return }
            showFormError(error.localizedDescription, in: &self.error)
        }
    }

    /// Close, reopen or delete from the list. Needs the server's answer: nothing is queued.
    private func change(_ action: String, _ quiz: PracticeQuizRow, done: String) async {
        guard !busy else { return }
        busy = true
        defer { busy = false }
        // Cleared first so a repeat of the same failure is shown (and announced) again.
        error = nil
        var refused: [String: Any]?
        do {
            // Where the quiz is in the list before the change (round 2, WI2-7).
            let place = quizzes.firstIndex { $0.id == quiz.id }
            let reply: QuizWriteReply = try await api.call(action, body: ["id": quiz.id], refusal: { refused = $0 })
            // The reload replaces the button VoiceOver was on: VoiceOver is put on the quiz's
            // words when it is still listed; after a delete, on what took its place
            // (QuizRules.landing), never left on a row that has gone. Then the result is said once.
            await load()
            try? await Task.sleep(nanoseconds: 150_000_000)
            if quizzes.contains(where: { $0.id == quiz.id }) {
                focusedSpot = .quiz(quiz.id)
            } else if loaded, error == nil {
                focusedSpot = QuizRules.landing(afterRemovingAt: place, remaining: quizzes.map(\.id), canWrite: !tracks.isEmpty)
            }
            announceAfterDismiss(reply.message ?? done)
        } catch {
            showFormError(QuizRules.refusal(refused, fallback: quizFailure(error, .change)).summary, in: &self.error)
        }
    }
}

// MARK: The sheet

/// A practice quiz in a sheet: written by hand, drafted with AI, reviewed and assigned, or read
/// with its results. A sheet, as Homework's, so what is typed survives the lock (the sheet stays
/// built under the lock screen) and an unsaved draft is kept on the device (DraftStore).
struct QuizSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let start: QuizStart
    /// The track the sheet was opened on (a track's screen); nil on a client's record, where a
    /// new quiz chooses among `tracks`.
    var trackId: Int? = nil
    let tracks: [QuizTrackChoice]
    var clientName = ""
    /// Where a new quiz's unsaved text is kept for: "track-12" or "client-5".
    var draftScope = ""
    /// The result to tell the person, said by the screen below once the sheet has gone.
    let onDone: (String) -> Void

    @State private var screen: QuizScreen = .opening(0)
    /// The result the next screen opens with ("Draft ready: 5 questions…").
    @State private var notice: String?
    /// A new number for each screen, so each starts with its own fields.
    @State private var serial = 0
    @State private var started = false

    var body: some View {
        RoutedStack {
            content.id(serial)
        }
        .task {
            guard !started else { return }
            started = true
            switch start {
            case .write: show(.write, nil)
            case .draftWithAI: show(.draftWithAI, nil)
            case .open(let id): await open(id, notice: nil)
            }
        }
    }

    @ViewBuilder private var content: some View {
        switch screen {
        case .opening:
            QuizWaitScreen(error: nil, retry: nil)
        case .failed(let id, let message):
            QuizWaitScreen(error: message) { Task { await open(id, notice: nil) } }
        case .write:
            QuizEditForm(existing: nil, fixedTrack: trackId, tracks: tracks, knownClient: clientName, draftScope: draftScope,
                         notice: notice, startAI: false, startLimits: QuizLimits(), startLanguages: [],
                         reopen: { id in Task { await open(id, notice: nil) } }, onDone: onDone)
        case .draftWithAI:
            QuizAIDraftForm(fixedTrack: trackId, tracks: tracks, knownClient: clientName, show: show)
        case .edit(let quiz, let aiAvailable, let limits, let languages):
            QuizEditForm(existing: quiz, fixedTrack: quiz.trackId, tracks: tracks, knownClient: clientName, draftScope: draftScope,
                         notice: notice, startAI: aiAvailable, startLimits: limits, startLanguages: languages,
                         reopen: { id in Task { await open(id, notice: nil) } }, onDone: onDone)
        case .read(let quiz, let limits):
            QuizReadView(opened: quiz, limits: limits, notice: notice,
                         openQuiz: { id in Task { await open(id, notice: nil) } })
        }
    }

    private func show(_ next: QuizScreen, _ notice: String?) {
        self.notice = notice
        screen = next
        serial += 1
    }

    /// Loads a quiz and shows it: a draft in the editor, an assigned or closed quiz with its results.
    private func open(_ id: Int, notice: String?) async {
        show(.opening(id), nil)
        do {
            let reply: QuizResponse = try await api.call("quiz", query: ["id": String(id)])
            if reply.quiz.canEdit {
                // The languages a quiz can be written in come with the track's choices; without
                // them the editor offers English, Spanish and the quiz's own.
                let choices: QuizChoicesResponse? = try? await api.call("quiz_choices", query: ["track": String(reply.quiz.trackId)])
                show(.edit(reply.quiz, aiAvailable: reply.aiAvailable, limits: reply.limits, languages: choices?.languages ?? []), notice)
            } else {
                show(.read(reply.quiz, limits: reply.limits), notice)
            }
        } catch {
            show(.failed(id, error.localizedDescription), nil)
        }
    }
}

/// While a quiz loads, and when it could not be loaded (with Try again).
private struct QuizWaitScreen: View {
    @Environment(\.dismiss) private var dismiss
    let error: String?
    var retry: (() -> Void)? = nil
    var body: some View {
        ErrorFocusForm(inNavigationStack: true, error: error, title: "Practice quiz") {
            if error == nil { ProgressView("Loading the quiz…") }
            if let retry { Button("Try again", action: retry) }
        }
        .navigationTitle("Practice quiz")
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() } }
        }
    }
}

// MARK: Draft with AI

/// "Draft a practice quiz with AI": from a topic that is typed, a curriculum skill or the
/// track's recent session notes, as the server offers them for the track (quiz_choices). The
/// server's refusals are shown as they come. What comes back is a draft with nothing ticked,
/// opened in the editor: a staff member reads, corrects and ticks every question before assigning.
private struct QuizAIDraftForm: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let fixedTrack: Int?
    let tracks: [QuizTrackChoice]
    let knownClient: String
    let show: (QuizScreen, String?) -> Void

    @State private var trackId: Int?
    @State private var choices: QuizChoicesResponse?
    @State private var choicesError: String?
    @State private var source = "topic"
    @State private var topic = ""
    @State private var skillId: Int?
    @State private var technology = ""
    @State private var count = 5
    @State private var type = "choice"
    @State private var language = "en"
    @State private var busy = false
    @State private var error: String?
    @State private var fieldErrors: [String: String] = [:]
    @State private var askingDiscard = false
    /// Sent as idem_key, so a retry after a lost reply does not draft (and save) a second quiz.
    @State private var idem = IdemKey()
    @State private var started = false

    private var clientName: String { choices?.clientName ?? knownClient }
    private var limits: QuizLimits { choices?.limits ?? QuizLimits() }
    private var title: String { QuizRules.titleAI(clientName) }
    private var hasChanges: Bool {
        !topic.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty || !technology.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
    }
    /// Why session notes are not among the choices: said once, with the picker's name, on the
    /// iPhone and the Mac alike (HelpedPicker), and shown under it. The server's own sentence
    /// where it sends one.
    private var notesHelp: String {
        guard let choices else { return "" }
        return QuizRules.notesHelp(available: choices.aiNotesAvailable, reason: choices.notesUnavailableReason, redaction: api.aiRedaction)
    }

    var body: some View {
        ErrorFocusForm(inNavigationStack: true, error: error, title: title) {
            Group {
                Section {
                    if busy { ProgressView(QuizRules.aiDrafting) }
                    Text(QuizRules.aiNotice(clientName) + " " + QuizRules.aiSends)
                        .font(.callout)
                        .fixedSize(horizontal: false, vertical: true)
                    if fixedTrack == nil && tracks.count > 1 {
                        HelpedPicker("Training track (required)", errorName: "Training track", selection: $trackId) {
                            Text("Choose…").tag(nil as Int?)
                            ForEach(tracks) { track in Text(track.title).tag(track.id as Int?) }
                        }
                    }
                    if choices == nil {
                        if let choicesError {
                            Text(choicesError).font(.callout)
                            Button("Try again") { Task { await loadChoices(for: trackId) } }
                        } else if trackId != nil {
                            ProgressView("Loading the choices…")
                        }
                    }
                }
                if let choices {
                    if choices.aiAvailable {
                        aboutSection(choices)
                        shapeSection(choices)
                    } else {
                        Section { Text("AI drafting is turned off. You can still write a practice quiz yourself.").font(.callout) }
                    }
                }
            }
            .disabled(busy)
        }
        .navigationTitle(title)
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            ToolbarItem(placement: .cancellationAction) {
                Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                    .disabled(busy)
            }
        }
        .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard what you typed for this AI draft?",
                             asking: $askingDiscard) { dismiss() }
        .task {
            guard !started else { return }
            started = true
            trackId = fixedTrack ?? (tracks.count == 1 ? tracks.first?.id : nil)
        }
        // The track this task was started for goes with it: the task started before the track
        // was known asks for nothing (it used to read the track set a moment later and send a
        // request that the next task then repeated: round 1, IC-4).
        .task(id: trackId) { [id = trackId] in await loadChoices(for: id) }
    }

    @ViewBuilder private func aboutSection(_ choices: QuizChoicesResponse) -> some View {
        Section {
            VStack(alignment: .leading, spacing: 4) {
                HelpedPicker("What the quiz is about (required)", help: notesHelp, errorName: "What the quiz is about", selection: $source) {
                    ForEach(QuizRules.sources(choices)) { choice in Text(choice.label).tag(choice.value) }
                }
                .quizFieldError(fieldErrors, "What the quiz is about")
                if !notesHelp.isEmpty {
                    // Said with the picker; shown here for the eye.
                    Text(notesHelp).font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
                }
            }
            if source == "topic" {
                CaptionedField(label: "Topic (required)", text: $topic, prompt: "Topic", lines: 2...5,
                               hint: QuizRules.topicHint(limits), errorName: "Topic")
                    .quizFieldError(fieldErrors, "Topic")
            } else if source == "skill" {
                VStack(alignment: .leading, spacing: 4) {
                    HelpedPicker("Curriculum skill (required)", help: QuizRules.skillHint, errorName: "Curriculum skill", selection: $skillId) {
                        Text("Choose a skill").tag(nil as Int?)
                        ForEach(choices.skills) { skill in Text(skill.label).tag(skill.id as Int?) }
                    }
                    .quizFieldError(fieldErrors, "Curriculum skill")
                    // Said with the picker (WI7); shown here for the eye, not a stop of its own.
                    Text(QuizRules.skillHint).font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
                }
            }
            CaptionedField(label: "Technology", text: $technology, hint: QuizRules.technologyHint(limits), errorName: "Technology")
                .quizFieldError(fieldErrors, "Technology")
        }
    }

    @ViewBuilder private func shapeSection(_ choices: QuizChoicesResponse) -> some View {
        Section {
            HelpedPicker("Number of questions (required)", errorName: "Number of questions", selection: $count) {
                ForEach(choices.counts, id: \.self) { n in Text("\(n) questions").tag(n) }
            }
            .quizFieldError(fieldErrors, "Number of questions")
            HelpedPicker("Kind of question (required)", errorName: "Kind of question", selection: $type) {
                ForEach(choices.types) { choice in Text(choice.label).tag(choice.value) }
            }
            .quizFieldError(fieldErrors, "Kind of question")
            VStack(alignment: .leading, spacing: 4) {
                HelpedPicker("Language of the quiz (required)", help: QuizRules.languageHint, errorName: "Language of the quiz", selection: $language) {
                    ForEach(QuizRules.languageChoices(choices.languages, current: language)) { choice in Text(choice.label).tag(choice.value) }
                }
                .quizFieldError(fieldErrors, "Language of the quiz")
                // Said with the picker (WI7); shown here for the eye, not a stop of its own.
                Text(QuizRules.languageHint).font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
            }
        }
        Section {
            Button("Draft the quiz with AI") { Task { await draft() } }
                .helpInLabel("Takes up to a minute. The draft opens for you to review; the client cannot see it.", label: "Draft the quiz with AI")
        }
    }

    private func loadChoices(for wanted: Int?) async {
        // Only for the track chosen now, and not again for a track whose choices are here (the
        // form appears again when a picker's own screen closes).
        guard let trackId = wanted, trackId == self.trackId else { return }
        if let choices, choices.trackId == trackId, choicesError == nil { return }
        choicesError = nil
        do {
            let reply: QuizChoicesResponse = try await api.call("quiz_choices", query: ["track": String(trackId)])
            guard !Task.isCancelled else { return }
            let first = choices == nil
            choices = reply
            // The first time: the client's language, five questions where offered, the first
            // source and kind. A later reload (another track) keeps what was chosen where it can.
            if first { language = reply.defaultLanguage }
            let offered = QuizRules.sources(reply)
            if !offered.contains(where: { $0.value == source }) { source = offered.first?.value ?? "topic" }
            if !reply.types.contains(where: { $0.value == type }) { type = reply.types.first?.value ?? "choice" }
            if !reply.counts.contains(count) { count = reply.counts.contains(5) ? 5 : (reply.counts.first ?? 5) }
            if let skillId, !reply.skills.contains(where: { $0.id == skillId }) { self.skillId = nil }
        } catch {
            guard !Task.isCancelled else { return }
            choices = nil
            choicesError = "The choices for this track could not be loaded. " + quizFailure(error, .change)
            announce(choicesError ?? "")
        }
    }

    private func draft() async {
        guard let trackId else {
            showFormError("Training track: choose the track this quiz is for.", in: &error)
            return
        }
        // One run at a time: two presses in the same moment draft once (round 1, IC-8).
        guard !busy else { return }
        busy = true
        defer { busy = false }
        error = nil
        fieldErrors = [:]
        announce(QuizRules.aiDrafting)
        var body = QuizRules.aiBody(trackId: trackId, source: source, topic: topic, skillId: skillId, technology: technology,
                                    count: count, type: type, language: language)
        body["idem_key"] = idem.key(for: body)
        var refused: [String: Any]?
        do {
            let reply: QuizWriteReply = try await api.call("quiz_ai_draft", body: body, refusal: { refused = $0 })
            idem.answered()
            guard let quiz = reply.quiz else { throw APIError.server("Unexpected response from the server.") }
            // The draft opens in the editor, nothing ticked; its result is read once there.
            show(.edit(quiz, aiAvailable: true, limits: choices?.limits ?? QuizLimits(), languages: choices?.languages ?? []),
                 reply.message ?? QuizRules.draftReady(quiz.clientName))
        } catch {
            // The retry key is kept after the app's own time limit too: the server may finish
            // the draft after it, and a new key would draft a second quiz (IOS2-15).
            _ = quizDraftFailed(error, &idem)
            let fallback = API.isAITimeout(error) ? QuizRules.aiDraftTimedOut : quizFailure(error, .create)
            showQuizRefusal(QuizRules.refusal(refused, fallback: fallback), error: &self.error, fields: &fieldErrors)
        }
    }
}

// MARK: The editor (a draft)

/// One question of the editor: its text, two to four answers, the right answer, an explanation,
/// its "I reviewed this question" tick, its "Remove question n when I save" tick and its buttons. Every field is named with the question's
/// number, so it is told apart out of context (the Form Controls rotor, Voice Control, Tab).
private struct QuizQuestionSection: View {
    @Binding var question: QuizFormQuestion
    let number: Int
    let count: Int
    let quizTitle: String
    let limits: QuizLimits
    let errors: [String: String]
    let move: (Int) -> Void
    /// Nil where a question cannot be drafted again: AI is off, or the question is not saved yet.
    let regenerate: (() -> Void)?
    /// Where VoiceOver and the keyboard are put after this question was moved or added; nil
    /// otherwise. `landed` is called once they are there.
    var landing: QuizLanding? = nil
    var landed: (QuizLanding) -> Void = { _ in }

    @State private var askingRegenerate = false
    @AccessibilityFocusState private var spoken: QuizLanding.Spot?
    @FocusState private var keys: QuizLanding.Spot?

    /// Puts VoiceOver and the keyboard on `spot` of this question when it is the landing place,
    /// then says the result once, after the control's own name (round 1: WI4, W5, MR4).
    private func land(on spot: QuizLanding.Spot) async {
        guard let landing, landing.uid == question.uid, landing.spot == spot else { return }
        // The list has just been put in its new order and scrolled: wait for the row.
        try? await Task.sleep(nanoseconds: 350_000_000)
        guard !Task.isCancelled else { return }
        keys = spot
        spoken = spot
        try? await Task.sleep(nanoseconds: 300_000_000)
        // A newer move ended this task (round 2, IOS2-13): its words are not said in place of
        // the newer move's, and the newer landing is not cleared.
        guard !Task.isCancelled else { return }
        A11y.announce(landing.words, queued: true)
        // Last: clearing the landing ends this task. Only this landing is cleared.
        landed(landing)
    }

    private func answer(_ place: Int) -> Binding<String> {
        Binding(get: { question.answers.indices.contains(place) ? question.answers[place] : "" },
                set: { text in
                    while question.answers.count <= place { question.answers.append("") }
                    question.answers[place] = text
                })
    }

    var body: some View {
        HeadedSection("Question \(number)") {
            CaptionedField(label: "\(QuizRules.promptName(number)) (required)", text: $question.prompt, prompt: "Question", lines: 2...6,
                           hint: QuizRules.promptHint(limits) + " " + QuizRules.questionGroupHint(limits),
                           errorName: QuizRules.promptName(number))
                .quizFieldError(errors, QuizRules.promptName(number))
                // A question just added: the keyboard and VoiceOver go to its first box.
                .focused($keys, equals: .prompt)
                .accessibilityFocused($spoken, equals: .prompt)
                .id(QuizLanding.RowID(uid: question.uid, spot: .prompt))
                .task(id: landing) { await land(on: .prompt) }
            answerField(1)
            answerField(2)
            answerField(3)
            answerField(4)
            // A quiet picker: plain choices, "Answer 1" to "Answer 4" (1 is the first answer).
            HelpedPicker("\(QuizRules.correctName(number)) (required)", errorName: QuizRules.correctName(number), selection: $question.correct) {
                Text("Choose the right answer").tag(0)
                Text("Answer 1").tag(1)
                Text("Answer 2").tag(2)
                Text("Answer 3").tag(3)
                Text("Answer 4").tag(4)
            }
            .quizFieldError(errors, QuizRules.correctName(number))
            CaptionedField(label: QuizRules.explanationName(number), text: $question.explanation, prompt: "Explanation", lines: 2...6,
                           hint: QuizRules.explanationHint(limits), errorName: QuizRules.explanationName(number))
                .quizFieldError(errors, QuizRules.explanationName(number))
            // Ticked by a person, one question at a time: the app never ticks it, and has no "tick all".
            Toggle(QuizRules.reviewedTick, isOn: $question.reviewed)
                .accessibilityLabel("\(QuizRules.reviewedTick) (question \(number))")
                // The whole name is set once when there is an error too (MR1: the switch said
                // "I reviewed this question" twice on the Mac).
                .errorField(QuizRules.reviewedName(number), spokenLabel: "\(QuizRules.reviewedTick) (question \(number))")
                .quizFieldError(errors, QuizRules.reviewedName(number))
            // Buttons, not dragging, put the questions in order.
            // After a move the focus stays with the question: on the same button while it still
            // has one, on its other move button once it is first or last.
            if number > 1 {
                Button("Move question \(number) up") { move(-1) }
                    .focused($keys, equals: .up)
                    .accessibilityFocused($spoken, equals: .up)
                    .id(QuizLanding.RowID(uid: question.uid, spot: .up))
                    .task(id: landing) { await land(on: .up) }
            }
            if number < count {
                Button("Move question \(number) down") { move(1) }
                    .focused($keys, equals: .down)
                    .accessibilityFocused($spoken, equals: .down)
                    .id(QuizLanding.RowID(uid: question.uid, spot: .down))
                    .task(id: landing) { await land(on: .down) }
            }
            if count > 1 {
                // The website's tick: the question stays until the save, which leaves it out.
                Toggle(QuizRules.removeTick(number), isOn: $question.remove)
            }
            if let regenerate, !question.remove {
                // Asked first: the question's text is replaced and its tick cleared (the server
                // clears it too). The rest of the quiz is saved first and is not touched.
                Button("Draft question \(number) again with AI") { askingRegenerate = true }
                    .helpInLabel("Asks first. Replaces this question’s text and clears its review tick.", label: "Draft question \(number) again with AI")
                    .confirmationDialog(QuizRules.askRegenerate(number: number, title: quizTitle),
                                        isPresented: $askingRegenerate, titleVisibility: .visible) {
                        Button("Draft question \(number) again") { regenerate() }
                        Button("Cancel", role: .cancel) {}
                    }
            }
        }
    }

    private func answerField(_ place: Int) -> some View {
        let name = QuizRules.answerName(number, place)
        return CaptionedField(label: "\(name) (\(place <= 2 ? "required" : "optional"))", text: answer(place - 1),
                              prompt: "Answer \(place)", errorName: name)
            .quizFieldError(errors, name)
    }
}

/// Where the focus goes after a question was moved or added in the editor (round 1: WI4, W5,
/// MR4). Moving left VoiceOver on a button that had changed its name or gone, and the keyboard
/// focus nowhere; the result was only announced.
struct QuizLanding: Equatable {
    enum Spot: Hashable { case prompt, up, down }
    struct RowID: Hashable {
        let uid: String
        let spot: Spot
    }
    /// The question, by its form id.
    let uid: String
    let spot: Spot
    /// Said once, after the control's own name: "Question 2 is now question 1."
    let words: String
    /// A new number for each landing, so the same move twice is two landings.
    let serial: Int

    /// The move button that keeps the focus after the question at `index` (from 0) of `count`
    /// moved by `step` (-1 up, 1 down): the same button while the question still has it, else
    /// its other one (the first question has no "up", the last no "down").
    static func spot(afterMoving index: Int, by step: Int, count: Int) -> Spot {
        let now = index + step
        if step < 0 { return now > 0 ? .up : .down }
        return now < count - 1 ? .down : .up
    }
}

/// The editor of a draft: a new quiz written by hand, or a draft opened to review (one a person
/// wrote, or one AI drafted). Title, introduction, language, due date and a section for each
/// question; Save draft; Save and assign once every question is ticked; Delete this draft.
/// Saved with the edit token the draft was opened with: a quiz changed elsewhere since is
/// refused (409), what was typed stays, and the saved version can be loaded or replaced.
private struct QuizEditForm: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    /// The draft as it was opened; nil for a quiz not saved yet.
    let existing: PracticeQuiz?
    let fixedTrack: Int?
    let tracks: [QuizTrackChoice]
    let knownClient: String
    let draftScope: String
    /// The result this screen opens with (the AI's "Draft ready…"), read once.
    let notice: String?
    let startAI: Bool
    let startLimits: QuizLimits
    let startLanguages: [QuizChoice]
    /// Loads a quiz again from the server and shows it (the saved version, after a conflict).
    let reopen: (Int) -> Void
    let onDone: (String) -> Void

    /// The draft as the server holds it now (after each save); nil until a new quiz is saved.
    @State private var quiz: PracticeQuiz?
    @State private var form = QuizForm()
    /// The form as it opened or was last saved (QuizRules.signature), to tell whether anything changed.
    @State private var openedForm: String?
    /// The edit token of the version this form holds.
    @State private var editToken = ""
    @State private var trackId: Int?
    @State private var choices: QuizChoicesResponse?
    @State private var choicesError: String?
    @State private var error: String?
    @State private var fieldErrors: [String: String] = [:]
    @State private var busy = false
    /// What is being waited for, shown at the top ("Drafting question 2 again…").
    @State private var working: String?
    /// The result of the last change made here, shown at the top and announced once.
    @State private var status: String?
    @State private var restoredDraft = false
    /// Set after save_quiz answered "this quiz changed": the saved version, when it could be fetched.
    @State private var conflicted = false
    @State private var savedElsewhere: PracticeQuiz?
    /// The date box's unreadable text, which every save refuses.
    @State private var typed = TypedEntries()
    @State private var askingDiscard = false
    @State private var askingAssign = false
    @State private var askingDelete = false
    /// Sent as idem_key with a new quiz, with assign and with a question drafted again, so a
    /// retry after a lost reply is not done twice.
    @State private var saveIdem = IdemKey()
    @State private var assignIdem = IdemKey()
    @State private var regenerateIdem = IdemKey()
    /// Round 2 (IOS2-4): the last assign_quiz got no answer, so it is not known whether the quiz
    /// is assigned; and the question (its server id) whose "draft again" got no answer.
    @State private var assignUnanswered = false
    @State private var regenerateUnanswered: Int?
    /// Round 2 (IOS2-5): the notice this screen opened with has taken VoiceOver, or a later
    /// result or error has been shown: it never takes VoiceOver again.
    @State private var noticeTaken = false
    /// Where the focus goes after a move or "Add a question"; nil once it is there.
    @State private var landing: QuizLanding?
    @State private var landings = 0

    private var clientName: String { quiz?.clientName ?? choices?.clientName ?? knownClient }
    private var them: String { QuizRules.them(clientName) }
    private var limits: QuizLimits { choices?.limits ?? startLimits }
    private var aiAvailable: Bool { choices?.aiAvailable ?? startAI }
    private var languages: [QuizChoice] { QuizRules.languageChoices(choices?.languages ?? startLanguages, current: form.language) }
    private var title: String {
        quiz.map { QuizRules.titleEdit($0.title, clientName) } ?? QuizRules.titleNew(clientName)
    }
    private var hasChanges: Bool { openedForm.map { $0 != QuizRules.signature(form) } ?? false }
    /// A new quiz is written once its track's choices (the languages, the sizes) are here.
    private var ready: Bool { quiz != nil || choices != nil }
    private var draftKey: String { quiz.map { "quiz-\($0.id)" } ?? "quiz-new-\(draftScope)" }

    var body: some View {
        // The form is a lazy list: the row the focus is going to is scrolled into view first.
        ScrollViewReader { proxy in
            form(proxy)
        }
    }

    private func form(_ proxy: ScrollViewProxy) -> some View {
        ErrorFocusForm(inNavigationStack: true, error: error, title: title) {
            Group {
                topSection
                if ready {
                    detailsSection
                    ScopedIndexedForEach("quiz-question", form.questions, key: { $0.uid }) { index, question in
                        QuizQuestionSection(question: binding(question.uid), number: index + 1, count: form.questions.count,
                                            quizTitle: form.title, limits: limits, errors: shownFieldErrors,
                                            move: { step in move(question.uid, by: step) },
                                            regenerate: aiAvailable && quiz != nil && question.serverId > 0
                                                ? { Task { await regenerate(question.uid) } } : nil,
                                            landing: landing?.uid == question.uid ? landing : nil,
                                            landed: { done in if landing == done { landing = nil } })
                    }
                    endSection
                }
            }
            .disabled(busy)
        }
        .onValueChange(of: landing) { next in
            guard let next else { return }
            proxy.scrollTo(QuizLanding.RowID(uid: next.uid, spot: next.spot), anchor: .center)
        }
        .navigationTitle(title)
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            ToolbarItem(placement: .cancellationAction) {
                Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                    .disabled(busy)
            }
            ToolbarItem(placement: .confirmationAction) {
                // Not dimmed for a missing title or answer: the server says which is needed.
                Button("Save draft") { Task { await saveDraft() } }
                    .disabled(busy || !ready)
            }
        }
        .discardChangesGuard(hasChanges: hasChanges, busy: busy,
                             question: quiz == nil ? "Discard this practice quiz?" : "Discard your changes to this practice quiz?",
                             asking: $askingDiscard) {
            DraftStore.clear(key: draftKey, owner: api.userId)
            dismiss()
        }
        .task { begin() }
        // The track this task was started for goes with it (round 1, IC-4: quiz_choices was
        // asked for twice when the form opened with its track known).
        .task(id: trackId) { [id = trackId] in await loadChoices(for: id) }
        // What is typed is kept on this device until it is saved or discarded (DraftStore).
        .onValueChange(of: form) { _ in keepDraft() }
        // Once a result or an error has been shown, the notice the screen opened with is old
        // news: it stays on screen but no longer takes VoiceOver (IOS2-5).
        .onValueChange(of: status != nil || error != nil) { shown in if shown { noticeTaken = true } }
    }

    // MARK: Sections

    @ViewBuilder private var topSection: some View {
        Section {
            if let working { ProgressView(working) }
            if let status {
                QuizNotice(text: status, takesFocus: false)
            } else if let notice {
                QuizNotice(text: notice, takesFocus: !noticeTaken) { noticeTaken = true }
            }
            if restoredDraft {
                Text(QuizRules.restoredDraft).font(.callout)
            }
            if conflicted {
                // After "this quiz changed": what was typed is still in the form. The saved
                // version replaces it only when the person says so.
                if savedElsewhere?.canEdit != false {
                    Button("Save my version over the saved one") { Task { await saveOver() } }
                        .helpInLabel("Replaces the saved version with what is in this form.", label: "Save my version over the saved one")
                }
                Button(savedElsewhere?.canEdit == false ? "Load the saved version" : "Discard my changes and load the saved version") {
                    loadSaved()
                }
                .helpInLabel("Replaces what you typed with the saved version.", label: savedElsewhere?.canEdit == false ? "Load the saved version" : "Discard my changes and load the saved version")
            }
            Text(QuizRules.draftNotice(clientName, ai: (quiz?.source ?? "manual") != "manual") + " " + QuizRules.optionalAnswers)
                .font(.callout)
                .fixedSize(horizontal: false, vertical: true)
            if quiz == nil && fixedTrack == nil && tracks.count > 1 {
                HelpedPicker("Training track (required)", errorName: "Training track", selection: $trackId) {
                    Text("Choose…").tag(nil as Int?)
                    ForEach(tracks) { track in Text(track.title).tag(track.id as Int?) }
                }
            }
            if !ready {
                if let choicesError {
                    Text(choicesError).font(.callout)
                    Button("Try again") { Task { await loadChoices(for: trackId) } }
                } else if trackId != nil {
                    ProgressView("Loading…")
                }
            }
        }
    }

    @ViewBuilder private var detailsSection: some View {
        Section {
            CaptionedField(label: "Title (required)", text: $form.title, prompt: "Title", hint: QuizRules.titleHint(limits), errorName: "Title")
                .quizFieldError(fieldErrors, "Title")
            CaptionedField(label: "Introduction", text: $form.intro, lines: 2...6, hint: QuizRules.introHint(limits), errorName: "Introduction")
                .quizFieldError(fieldErrors, "Introduction")
            VStack(alignment: .leading, spacing: 4) {
                HelpedPicker("Language of the quiz (required)", help: QuizRules.languageHint, errorName: "Language of the quiz", selection: $form.language) {
                    ForEach(languages) { choice in Text(choice.label).tag(choice.value) }
                }
                .quizFieldError(fieldErrors, "Language of the quiz")
                // Said with the picker (WI7); shown here for the eye, not a stop of its own.
                Text(QuizRules.languageHint).font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
            }
            // One typed box; empty is no due date.
            TypedDateField("Due date", day: $form.dueDate, entries: typed, allowsEmpty: true)
                .quizFieldError(fieldErrors, "Due date")
        }
    }

    @ViewBuilder private var endSection: some View {
        Section {
            if form.questions.count < limits.questionsMax {
                Button { addQuestion() } label: { Label("Add a question", systemImage: "plus") }
            } else {
                Text("A quiz has up to \(limits.questionsMax) questions.").font(.callout).foregroundStyle(Color.secondaryText)
            }
        }
        HeadedSection("Assign") {
            // Never dimmed: pressed while a question is not ticked, it sends nothing and says
            // which questions, in the form's one error summary. The server decides again.
            Button("Save and assign to \(them)") { pressAssign() }
                .helpInLabel("Every question must be ticked as reviewed. Asks first.", label: "Save and assign to \(them)")
                .confirmationDialog(QuizRules.askAssign(title: form.title.trimmingCharacters(in: .whitespacesAndNewlines), clientName: clientName),
                                    isPresented: $askingAssign, titleVisibility: .visible) {
                    Button("Save and assign") { Task { await assign() } }
                    Button("Cancel", role: .cancel) {}
                }
            if let quiz {
                Button("Delete this draft", role: .destructive) { askingDelete = true }
                    .destructiveTint()
                    .confirmationDialog(QuizRules.askDelete(title: quiz.title, clientName: clientName),
                                        isPresented: $askingDelete, titleVisibility: .visible) {
                        Button("Delete this draft", role: .destructive) { Task { await delete(quiz) } }
                        Button("Cancel", role: .cancel) {}
                    }
            }
        }
    }

    // MARK: The form

    private func binding(_ uid: String) -> Binding<QuizFormQuestion> {
        Binding(get: { form.questions.first { $0.uid == uid } ?? QuizFormQuestion(uid: uid) },
                set: { changed in
                    if let i = form.questions.firstIndex(where: { $0.uid == uid }) { form.questions[i] = changed }
                })
    }

    private func begin() {
        guard openedForm == nil else { return }
        if let existing {
            quiz = existing
            editToken = existing.editToken
            form = QuizRules.form(from: existing)
            trackId = existing.trackId
        } else {
            trackId = fixedTrack ?? (tracks.count == 1 ? tracks.first?.id : nil)
        }
        openedForm = QuizRules.signature(form)
        restoreDraft()
    }

    /// The choices of the quiz's track: the client's name and language, the languages a quiz can
    /// be written in, the sizes allowed, and whether a question can be drafted again with AI.
    private func loadChoices(for wanted: Int?) async {
        // Only for the track chosen now, and not again for a track whose choices are here.
        guard let trackId = wanted, trackId == self.trackId, existing == nil || choices == nil else { return }
        if existing != nil && !startLanguages.isEmpty { return }   // the sheet fetched them with the quiz
        if let choices, choices.trackId == trackId, choicesError == nil { return }
        choicesError = nil
        do {
            let reply: QuizChoicesResponse = try await api.call("quiz_choices", query: ["track": String(trackId)])
            guard !Task.isCancelled else { return }
            // A new quiz starts in the client's language, while nothing has been typed.
            let untouched = quiz == nil && choices == nil && openedForm == QuizRules.signature(form)
            choices = reply
            if untouched {
                form.language = reply.defaultLanguage
                openedForm = QuizRules.signature(form)
            }
        } catch {
            guard !Task.isCancelled else { return }
            // An existing draft is edited without them (English, Spanish and its own language).
            guard quiz == nil else { return }
            choicesError = "This track’s quiz settings could not be loaded. " + quizFailure(error, .change)
            announce(choicesError ?? "")
        }
    }

    private func restoreDraft() {
        guard let kept = DraftStore.load(key: draftKey, owner: api.userId), let json = kept["form"],
              let restored = try? JSONDecoder().decode(QuizForm.self, from: Data(json.utf8)),
              !restored.questions.isEmpty, QuizRules.signature(restored) != QuizRules.signature(form) else { return }
        form = restored
        // The token the text was typed against: if the quiz was changed since, saving says so
        // (and offers the saved version) instead of replacing it unseen.
        if quiz != nil, let token = kept["token"], !token.isEmpty { editToken = token }
        if quiz == nil, fixedTrack == nil, let track = Int(kept["track"] ?? ""), tracks.contains(where: { $0.id == track }) { trackId = track }
        restoredDraft = true
        announceAfterDismiss("Your unsaved changes to this practice quiz were restored.")
    }

    private func keepDraft() {
        guard openedForm != nil else { return }
        guard hasChanges, let data = try? JSONEncoder().encode(form) else {
            DraftStore.clear(key: draftKey, owner: api.userId)
            return
        }
        DraftStore.save(["form": String(decoding: data, as: UTF8.self), "token": editToken, "track": trackId.map(String.init) ?? ""],
                        key: draftKey, owner: api.userId)
    }

    private func addQuestion() {
        guard form.questions.count < limits.questionsMax else { return }
        let added = QuizFormQuestion()
        form.questions.append(added)
        // The keyboard and VoiceOver go to the new question's first box; the result is said once.
        landings += 1
        landing = QuizLanding(uid: added.uid, spot: .prompt, words: "Question \(form.questions.count) added.", serial: landings)
    }

    private func move(_ uid: String, by step: Int) {
        guard let index = form.questions.firstIndex(where: { $0.uid == uid }), QuizRules.move(&form, at: index, by: step) else { return }
        // The focus stays with the question that moved, and its new place is said once.
        landings += 1
        landing = QuizLanding(uid: uid, spot: QuizLanding.spot(afterMoving: index, by: step, count: form.questions.count),
                              words: "Question \(index + 1) is now question \(index + 1 + step).", serial: landings)
    }

    // MARK: Saving

    /// The form now holds this saved version (its ids, its edit token), and nothing is unsaved.
    private func adopt(_ saved: PracticeQuiz) {
        // A new quiz's unsaved text was kept under the place it was written from.
        DraftStore.clear(key: draftKey, owner: api.userId)
        quiz = saved
        editToken = saved.editToken
        form = QuizRules.form(from: saved, keeping: form)
        openedForm = QuizRules.signature(form)
        conflicted = false
        savedElsewhere = nil
        restoredDraft = false
        DraftStore.clear(key: draftKey, owner: api.userId)
    }

    /// Sends the form (save_quiz). The server's sentence when it saved, and the form then holds
    /// the saved version; nil when it did not, with the error shown. The caller holds `busy`.
    private func save(knownDraft: Bool = false) async -> String? {
        // An older result does not stay above a new error (round 2, IOS2-14).
        status = nil
        if typed.refuses(&error) { return nil }
        guard let track = quiz?.trackId ?? trackId else {
            showFormError("Training track: choose the track this quiz is for.", in: &error)
            return nil
        }
        // Round 2 (IOS2-4): an assign got no answer. If the server did it, the quiz is no longer
        // a draft and this save would be refused with the advice to copy the quiz, which would
        // give the client the quiz twice. The server is asked first; when the quiz is assigned,
        // that is said, and nothing is saved or copied.
        if assignUnanswered, !knownDraft, let id = quiz?.id,
           let now: QuizResponse = try? await api.call("quiz", query: ["id": String(id)]), !now.quiz.canEdit {
            fieldErrors = [:]
            showFormError(QuizRules.assignedByEarlierTry(clientName), in: &error)
            return nil
        }
        error = nil
        fieldErrors = [:]
        let isNew = quiz == nil
        // The form's numbers of the questions sent: the server's errors are named with them.
        let sent = QuizRules.sentNumbers(form)
        var body = QuizRules.saveBody(form, quizId: quiz?.id, trackId: track, editToken: editToken)
        if isNew { body["idem_key"] = saveIdem.key(for: body) }
        var refused: [String: Any]?
        do {
            let reply: QuizWriteReply = try await api.call("save_quiz", body: body, refusal: { refused = $0 })
            if isNew { saveIdem.answered() }
            guard let saved = reply.quiz else { throw APIError.server("Unexpected response from the server.") }
            adopt(saved)
            return reply.message ?? QuizRules.savedDraft(saved.clientName)
        } catch {
            if isNew { saveIdem.failed(error) }
            let refusal = QuizRules.refusal(refused, fallback: quizFailure(error, isNew ? .create : .save), numbers: sent)
            if refusal.conflict {
                await showConflict()
            } else {
                showQuizRefusal(refusal, error: &self.error, fields: &fieldErrors)
            }
            return nil
        }
    }

    private func saveDraft() async {
        // One run at a time: Return and a click landing together save once (round 1, IC-8).
        guard !busy else { return }
        busy = true
        defer { busy = false }
        guard let message = await save() else { return }
        status = message
        announce(message)
    }

    /// "This quiz changed": what was typed stays; the saved version is fetched to say what it
    /// holds now, and to offer saving over it (with its token) or loading it.
    private func showConflict() async {
        var saved: PracticeQuiz?
        if let id = quiz?.id, let reply: QuizResponse = try? await api.call("quiz", query: ["id": String(id)]) { saved = reply.quiz }
        savedElsewhere = saved
        conflicted = true
        showFormError(QuizRules.conflictText(saved), in: &error)
    }

    /// "Save my version over the saved one": the form is sent again with the saved version's token.
    private func saveOver() async {
        guard !busy else { return }
        busy = true
        defer { busy = false }
        if savedElsewhere == nil, let id = quiz?.id, let reply: QuizResponse = try? await api.call("quiz", query: ["id": String(id)]) {
            savedElsewhere = reply.quiz
        }
        guard let saved = savedElsewhere else {
            showFormError("The saved version could not be loaded, so it was not replaced. " + QuizRules.unanswered(.change), in: &error)
            return
        }
        editToken = saved.editToken
        guard let message = await save() else { return }
        status = message
        announce(message)
    }

    /// "Load the saved version": what was typed here is given up, as the button says.
    private func loadSaved() {
        guard let id = quiz?.id else { return }
        DraftStore.clear(key: draftKey, owner: api.userId)
        reopen(id)
    }

    // MARK: Assign, draft again, delete

    /// Save and assign. The server refuses while a question is not ticked, naming the questions:
    /// its sentence is the form's one error summary, which takes VoiceOver, and each tick it
    /// names is marked.
    /// The errors the question sections show: "Not ticked as reviewed." leaves a box as soon as
    /// it is ticked, so a ticked box is never read with an error that no longer holds.
    private var shownFieldErrors: [String: String] {
        var shown = fieldErrors
        for (index, question) in form.questions.enumerated() where question.reviewed {
            if shown[QuizRules.reviewedName(index + 1)] == QuizRules.notTicked { shown[QuizRules.reviewedName(index + 1)] = nil }
        }
        return shown
    }

    private func pressAssign() {
        let gate = QuizRules.assignGate(form)
        guard gate.canAssign else {
            // Nothing is sent. The server's sentence, with the numbers this form shows; each
            // unticked box is marked, and VoiceOver goes to the summary.
            status = nil
            fieldErrors = QuizRules.gateFields(gate)
            error = nil
            showFormError(gate.reason, in: &error)
            return
        }
        // Every question is ticked now: an earlier "not reviewed" refusal no longer holds.
        if !fieldErrors.isEmpty { fieldErrors = [:]; error = nil }
        askingAssign = true
    }

    private func assign() async {
        guard !busy else { return }
        busy = true
        defer { busy = false }
        // "Save and assign": the form is saved first, as on the website. The one exception
        // (round 2, IOS2-4): the last assign got no answer. Then the same request goes again
        // with its retry key, which the server recognises (QuizRules.AssignStep).
        var step = QuizRules.assignStep(unanswered: assignUnanswered && quiz != nil, hasChanges: hasChanges)
        var changesLost = false
        if step == .checkFirst {
            guard let id = quiz?.id, let now: QuizResponse = try? await api.call("quiz", query: ["id": String(id)]) else {
                status = nil
                fieldErrors = [:]
                showFormError(QuizRules.assignStillUnknown, in: &error)
                return
            }
            step = QuizRules.assignStep(afterCheck: now.quiz.canEdit)
            changesLost = step == .assignAgain
        }
        if step == .saveThenAssign {
            guard await save(knownDraft: true) != nil else { return }
        }
        guard let id = quiz?.id else { return }
        status = nil
        error = nil
        fieldErrors = [:]
        var body: [String: Any] = ["id": id]
        body["idem_key"] = assignIdem.key(for: body)
        var refused: [String: Any]?
        do {
            let reply: QuizWriteReply = try await api.call("assign_quiz", body: body, refusal: { refused = $0 })
            assignIdem.answered()
            assignUnanswered = false
            assigned(reply.message ?? "Quiz assigned to \(them).", changesLost: changesLost)
        } catch {
            assignIdem.failed(error)
            // No answer, or the server is still working on the first try: not known.
            assignUnanswered = IdemKey.keeps(error)
            if assignUnanswered {
                showFormError(QuizRules.assignUnknown, in: &self.error)
                return
            }
            let refusal = QuizRules.refusal(refused, fallback: quizFailure(error, .change))
            if step == .assignAgain {
                // The repeat was refused, not recognised (the server no longer holds the first
                // answer). If the quiz is assigned, that is the truth to tell; never the advice to make a copy.
                if let now: QuizResponse = try? await api.call("quiz", query: ["id": String(id)]), now.quiz.status == "Assigned" {
                    assigned("Quiz assigned to \(them).", changesLost: changesLost)
                } else {
                    fieldErrors = QuizRules.unreviewedFields(refusal, in: form)
                    showFormError(refusal.summary, in: &self.error)
                }
                return
            }
            fieldErrors = QuizRules.unreviewedFields(refusal, in: form)
            showFormError(QuizRules.savedNotAssigned + refusal.summary, in: &self.error)
        }
    }

    /// The quiz is assigned: the sheet closes, and the list says the server's sentence.
    private func assigned(_ message: String, changesLost: Bool) {
        DraftStore.clear(key: draftKey, owner: api.userId)
        // Said by the list once this sheet has closed (closing it would cut it off).
        onDone(message + (changesLost ? QuizRules.changesAfterAssign : ""))
        dismiss()
    }

    /// "Draft question n again with AI": the rest of the quiz is saved first, then only that
    /// question's text is replaced and its tick cleared. Nothing typed elsewhere is touched.
    private func regenerate(_ uid: String) async {
        guard !busy, let place = form.questions.firstIndex(where: { $0.uid == uid }) else { return }
        busy = true
        working = "Drafting question \(place + 1) again. This can take up to a minute."
        defer { busy = false; working = nil }
        // "Your other changes are saved first", as on the website. The one exception (round 2,
        // IOS2-4): this question's last try got no answer and nothing was changed since. Then the
        // same request goes again with its retry key; a save first would be refused as a
        // conflict if the server did draft the question the first time.
        let again = form.questions[place].serverId > 0 && regenerateUnanswered == form.questions[place].serverId && !hasChanges
        if !again {
            guard await save() != nil else { return }
        }
        // The question's number now: saving leaves out empty and removed questions before it.
        guard let quizId = quiz?.id, let now = form.questions.firstIndex(where: { $0.uid == uid }),
              form.questions[now].serverId > 0 else {
            showFormError("Your changes were saved, but that question is no longer in the quiz, so it was not drafted again.", in: &error)
            return
        }
        let number = now + 1
        let questionId = form.questions[now].serverId
        error = nil
        fieldErrors = [:]
        announceAIWork("Drafting question \(number) again")
        var body = QuizRules.regenerateBody(quizId: quizId, questionId: questionId)
        body["idem_key"] = regenerateIdem.key(for: body)
        var refused: [String: Any]?
        do {
            let reply: QuizWriteReply = try await api.call("quiz_ai_draft", body: body, refusal: { refused = $0 })
            regenerateIdem.answered()
            regenerateUnanswered = nil
            guard let fresh = reply.quiz, QuizRules.applyRegenerated(&form, from: fresh, questionId: reply.questionId ?? questionId) else {
                throw APIError.server("Unexpected response from the server.")
            }
            quiz = fresh
            editToken = fresh.editToken
            // Everything else was saved a moment ago, so the form is the saved version again.
            openedForm = QuizRules.signature(QuizRules.form(from: fresh))
            // The website's sentence, so the website and the apps agree.
            let message = QuizRules.regenerated(number)
            status = message
            announce(message)
        } catch {
            // The key is kept when no answer came, and after the app's own time limit (IOS2-15).
            let unknown = quizDraftFailed(error, &regenerateIdem)
            regenerateUnanswered = unknown ? questionId : nil
            status = nil
            if unknown {
                showFormError(QuizRules.regenerateUnknown(number, timedOut: API.isAITimeout(error)), in: &self.error)
            } else {
                let refusal = QuizRules.refusal(refused, fallback: quizFailure(error, .change))
                showFormError(QuizRules.savedNotDrafted + refusal.summary, in: &self.error)
            }
        }
    }

    private func delete(_ quiz: PracticeQuiz) async {
        guard !busy else { return }
        busy = true
        defer { busy = false }
        error = nil
        var refused: [String: Any]?
        do {
            let reply: QuizWriteReply = try await api.call("delete_quiz", body: ["id": quiz.id], refusal: { refused = $0 })
            DraftStore.clear(key: draftKey, owner: api.userId)
            onDone(reply.message ?? "Draft deleted.")
            dismiss()
        } catch {
            showFormError(QuizRules.refusal(refused, fallback: quizFailure(error, .change)).summary, in: &self.error)
        }
    }
}

// MARK: An assigned or closed quiz: results, competency, questions, copy

/// An assigned or closed quiz. Its questions can no longer be changed (it is copied to change
/// it). Every attempt with its date and score and, question by question, what was answered and
/// the right answer, in words; for a quiz drafted from a curriculum skill, "Record competency",
/// where the staff member chooses the level (a score never sets one); Close or Reopen; and Copy
/// as a draft, to a track of this client or another.
private struct QuizReadView: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let opened: PracticeQuiz
    let limits: QuizLimits
    /// The result this screen opens with, read once.
    let notice: String?
    /// Loads another quiz in this sheet (the copy just made).
    let openQuiz: (Int) -> Void

    @State private var quiz: PracticeQuiz?
    @State private var error: String?
    @State private var fieldErrors: [String: String] = [:]
    @State private var busy = false
    /// The result of the last change made here, shown at the top and announced once.
    @State private var status: String?
    /// Whether the result shown takes VoiceOver (Close and Reopen, whose button has just gone
    /// and whose question has only just closed), and a new number for each such result.
    @State private var statusTakesFocus = false
    @State private var statusSerial = 0
    /// The attempts whose answers are shown (the latest, to start with).
    @State private var shownAttempts: Set<Int> = []
    /// Record competency: the level chosen (none to start with, whatever the score) and the note.
    @State private var level: Int?
    @State private var note = ""
    @State private var noteAsOpened = ""
    /// Copy: the track chosen, the tracks offered, and the copy just made.
    @State private var copyTo: Int?
    @State private var copyTracks: [QuizTrackChoice] = []
    @State private var copiedId: Int?
    @State private var askingClose = false
    @State private var askingReopen = false
    @State private var askingDiscard = false
    /// The copy to open once the unrecorded competency level is given up.
    @State private var openAfterDiscard: Int?
    @State private var copyIdem = IdemKey()
    @State private var started = false
    /// Round 2 (IOS2-5): the notice this screen opened with takes VoiceOver once only.
    @State private var noticeTaken = false

    private var shown: PracticeQuiz { quiz ?? opened }
    private var clientName: String { shown.clientName }
    private var title: String { QuizRules.titleRead(shown.title, clientName) }
    /// A level chosen or a note changed, and not recorded yet.
    private var hasChanges: Bool { shown.competency != nil && (level != nil || note != noteAsOpened) }

    var body: some View {
        ErrorFocusForm(inNavigationStack: true, error: error, title: title) {
            Group {
                aboutSection
                resultsSection
                if let competency = shown.competency { competencySection(competency) }
                questionsSection
                copySection
            }
            .disabled(busy)
        }
        .navigationTitle(title)
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            // "Done", not "Close": Close here is what is done to the quiz.
            ToolbarItem(placement: .cancellationAction) {
                Button("Done") { if hasChanges { askingDiscard = true } else { dismiss() } }
                    .disabled(busy)
            }
        }
        .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard the competency level you have not recorded?",
                             asking: $askingDiscard) {
            if let id = openAfterDiscard { openQuiz(id) } else { dismiss() }
        }
        // "Keep editing" after "Open the copy": a later Done closes the sheet, as it says. (After
        // this turn of the run loop, so Discard, pressed in the same one, still opens the copy.)
        .onValueChange(of: askingDiscard) { asking in
            if !asking { DispatchQueue.main.async { openAfterDiscard = nil } }
        }
        .task { await begin() }
    }

    // MARK: Sections

    @ViewBuilder private var aboutSection: some View {
        let quiz = shown
        Section {
            if let status {
                // A new notice for each result that takes VoiceOver, so each is read. Once
                // (round 2, WI2-1): the notice moves VoiceOver when its row is drawn, and a
                // form draws a row again each time it is scrolled back into view, so "Quiz
                // closed." pulled VoiceOver up and was read again whenever the person came
                // back to the top. Having taken VoiceOver it no longer does.
                QuizNotice(text: status, takesFocus: statusTakesFocus) { statusTakesFocus = false }
                    .id("status-\(statusSerial)")
            } else if let notice {
                QuizNotice(text: notice, takesFocus: !noticeTaken) { noticeTaken = true }
            }
            Text(about(quiz)).font(.callout).fixedSize(horizontal: false, vertical: true)
            if quiz.status == "Assigned" {
                Button("Close this quiz") { askingClose = true }
                    .helpInLabel("Asks first.", label: "Close this quiz")
                    .confirmationDialog(QuizRules.askClose(title: quiz.title, clientName: clientName),
                                        isPresented: $askingClose, titleVisibility: .visible) {
                        Button("Close this quiz") { Task { await change("close_quiz", done: "Quiz closed.") } }
                        Button("Cancel", role: .cancel) {}
                    }
            } else if quiz.status == "Closed" {
                Button("Reopen this quiz") { askingReopen = true }
                    .helpInLabel("Asks first.", label: "Reopen this quiz")
                    .confirmationDialog(QuizRules.askReopen(title: quiz.title, clientName: clientName),
                                        isPresented: $askingReopen, titleVisibility: .visible) {
                        Button("Reopen this quiz") { Task { await change("reopen_quiz", done: "Quiz reopened.") } }
                        Button("Cancel", role: .cancel) {}
                    }
            }
        }
    }

    /// The quiz's state in one item: who can do what, the track, the language, the dates.
    private func about(_ quiz: PracticeQuiz) -> String {
        var parts = [quiz.status == "Closed" ? QuizRules.closedNotice(clientName) : QuizRules.assignedNotice(clientName), QuizRules.lockedNotice]
        parts.append("Track: \(quiz.trackTitle).")
        parts.append("Language: \(QuizRules.languageName(quiz.language)).")
        if let due = quiz.dueDate { parts.append("Due \(formatDate(due)).") }
        if let assigned = quiz.assignedAt { parts.append("Assigned \(formatDate(String(assigned.prefix(10)))).") }
        return parts.joined(separator: " ")
    }

    @ViewBuilder private var resultsSection: some View {
        let quiz = shown
        HeadedSection("Results (\(quiz.attempts.count))") {
            if quiz.attempts.isEmpty {
                Text(QuizRules.noResults(clientName))
            } else {
                Text(QuizRules.resultsSummary(quiz.attempts, dateTime: { formatDateTime($0) }))
                    .fixedSize(horizontal: false, vertical: true)
                ScopedIndexedForEach("quiz-attempt", quiz.attempts, key: { String($0.id) }) { place, attempt in
                    attemptRows(attempt, latest: place == 0, in: quiz)
                }
            }
        }
    }

    /// One attempt: its date and score, a button that shows or hides its answers, and the
    /// answers, each one item in words.
    @ViewBuilder private func attemptRows(_ attempt: QuizAttempt, latest: Bool, in quiz: PracticeQuiz) -> some View {
        let name = QuizRules.attemptTitle(attempt, latest: latest, dateTime: { formatDateTime($0) })
        let open = shownAttempts.contains(attempt.id)
        let visible = open ? "Hide the answers" : "Show the answers"
        VStack(alignment: .leading, spacing: 4) {
            Text(name).font(.body.weight(.medium))
                .frame(maxWidth: .infinity, alignment: .leading)
                .rowSummary(name)
            Button(visible) {
                if open { shownAttempts.remove(attempt.id) } else { shownAttempts.insert(attempt.id) }
                announce(open ? "Answers hidden." : "\(attempt.answers.count) answer\(attempt.answers.count == 1 ? "" : "s") shown below.")
            }
            .font(.callout)
            .borderedButton()
            .controlSize(.largeTarget)
            .accessibilityLabel("\(visible): \(name)")
            .accessibilityInputLabels([visible, "\(visible) \(formatDateTime(attempt.submittedAt))"])
        }
        if open {
            ScopedIndexedForEach("quiz-answer-\(attempt.id)", attempt.answers, key: { "\($0.questionId)-\($0.number)" }) { _, answer in
                answerRow(answer, in: quiz)
            }
        }
    }

    /// "Question 2: … Answered: … Right." or "… Not right. The right answer: …" The words say
    /// it; the symbol only decorates them. The quiz's own text is read in the quiz's language.
    private func answerRow(_ answer: QuizAnswer, in quiz: PracticeQuiz) -> some View {
        let words = QuizRules.answerWords(answer, in: quiz.questions)
        var text = AttributedString("Question \(answer.number): ")
        text += quizText(words.prompt, language: quiz.language)
        text += AttributedString("\nAnswered: ")
        text += words.chosen.map { quizText($0, language: quiz.language) } ?? AttributedString("no answer")
        text += AttributedString(". \(words.verdict)")
        if let right = words.rightAnswer {
            text += AttributedString(" The right answer: ")
            text += quizText(right, language: quiz.language)
            text += AttributedString(".")
        }
        return HStack(alignment: .firstTextBaseline, spacing: 6) {
            Image(systemName: words.right ? "checkmark.circle" : "xmark.circle").accessibilityHidden(true)
            Text(text).fixedSize(horizontal: false, vertical: true)
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(Text(text))
    }

    @ViewBuilder private func competencySection(_ competency: QuizCompetency) -> some View {
        let current = competency.level.map { now in
            "The level recorded now is \(competency.levels.first { $0.value == now }?.label ?? String(now))."
        } ?? "No level is recorded for it yet."
        HeadedSection("Record competency") {
            Text("This quiz was drafted from the curriculum skill “\(competency.skill)” (\(competency.curriculum)). \(current) \(QuizRules.scoreSetsNoLevel)")
                .font(.callout).fixedSize(horizontal: false, vertical: true)
            // Nothing is chosen to start with: the level is the staff member's own judgement.
            HelpedPicker("Level (required)", errorName: "Level", selection: $level) {
                Text("Choose a level").tag(nil as Int?)
                ForEach(competency.levels) { choice in Text(choice.label).tag(choice.value as Int?) }
            }
            .quizFieldError(fieldErrors, "Level")
            CaptionedField(label: "Note", text: $note, lines: 2...5, hint: QuizRules.noteHint(limits), errorName: "Note")
                .quizFieldError(fieldErrors, "Note")
            Button("Record competency level") { Task { await recordCompetency() } }
        }
    }

    @ViewBuilder private var questionsSection: some View {
        let quiz = shown
        HeadedSection("Questions (\(quiz.questions.count))") {
            if !quiz.intro.isEmpty {
                Text(quizText(quiz.intro, language: quiz.language)).fixedSize(horizontal: false, vertical: true)
            }
            ScopedIndexedForEach("quiz-read-question", quiz.questions, key: { String($0.id) }) { _, question in
                questionRow(question, language: quiz.language)
            }
        }
    }

    /// One question as the client sees it, with the right answer marked in words.
    private func questionRow(_ question: QuizQuestion, language: String) -> some View {
        var text = AttributedString("Question \(question.number): ")
        text += quizText(question.prompt, language: language)
        for (place, option) in question.options.enumerated() {
            text += AttributedString("\nAnswer \(place + 1): ")
            text += quizText(option, language: language)
            if place + 1 == question.correct { text += AttributedString(" (the right answer)") }
            text += AttributedString(".")
        }
        if !question.explanation.isEmpty {
            text += AttributedString("\nExplanation: ")
            text += quizText(question.explanation, language: language)
        }
        return Text(text).fixedSize(horizontal: false, vertical: true)
            .frame(maxWidth: .infinity, alignment: .leading)
            .accessibilityElement(children: .ignore)
            .accessibilityLabel(Text(text))
    }

    @ViewBuilder private var copySection: some View {
        let quiz = shown
        HeadedSection("Copy this quiz") {
            VStack(alignment: .leading, spacing: 4) {
                HelpedPicker("Copy to (required)", help: QuizRules.copyHelp, errorName: "Copy to", selection: $copyTo) {
                    Text("Choose a track").tag(nil as Int?)
                    ForEach(copyTracks) { track in Text(track.title).tag(track.id as Int?) }
                }
                .quizFieldError(fieldErrors, "Copy to")
                // Said with the picker; shown here for the eye.
                Text(QuizRules.copyHelp).font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
            }
            Button("Copy as a draft") { Task { await copy() } }
                .accessibilityLabel(quizNamed("Copy as a draft", quiz.title, language: quiz.language))
                .accessibilityInputLabels(["Copy as a draft"])
            if let copiedId {
                Button("Open the copy") {
                    if hasChanges { openAfterDiscard = copiedId; askingDiscard = true } else { openQuiz(copiedId) }
                }
                .helpInLabel("Opens the new draft here, to review and assign.", label: "Open the copy")
            }
        }
    }

    // MARK: Loading and changes

    private func begin() async {
        guard !started else { return }
        started = true
        quiz = opened
        note = opened.competency?.note ?? ""
        noteAsOpened = note
        if let latest = opened.attempts.first { shownAttempts = [latest.id] }
        let own = (id: opened.trackId, label: "\(opened.clientName): \(opened.trackTitle)")
        copyTracks = [QuizTrackChoice(id: own.id, title: own.label)]
        // The caller's active tracks, for this client or another. Without them (no connection),
        // the quiz's own track is still offered.
        if let reply: TracksResponse = try? await api.call("tracks") {
            copyTracks = QuizRules.copyChoices(own: own, tracks: reply.tracks.map { (id: $0.id, client: $0.client, title: $0.title) })
                .map { QuizTrackChoice(id: $0.id, title: $0.label) }
        }
    }

    /// The quiz as the server holds it now (after a level was recorded: the level on record).
    private func reload() async {
        guard let reply: QuizResponse = try? await api.call("quiz", query: ["id": String(shown.id)]) else { return }
        quiz = reply.quiz
    }

    /// Close or reopen. Needs the server's answer: nothing is queued.
    private func change(_ action: String, done: String) async {
        guard !busy else { return }
        busy = true
        defer { busy = false }
        // An older result does not stay above a new error (round 2, IOS2-14).
        status = nil
        error = nil
        fieldErrors = [:]
        var refused: [String: Any]?
        do {
            let reply: QuizWriteReply = try await api.call(action, body: ["id": shown.id], refusal: { refused = $0 })
            if let fresh = reply.quiz { quiz = fresh } else { await reload() }
            // The button that was pressed is gone (Close became Reopen) and the question that
            // asked first has only just closed: an announcement made now was cut off (WI6).
            // VoiceOver is put on the result at the top instead, which reads it, once.
            status = reply.message ?? done
            statusTakesFocus = true
            statusSerial += 1
        } catch {
            showFormError(QuizRules.refusal(refused, fallback: quizFailure(error, .change)).summary, in: &self.error)
        }
    }

    /// Records the level the staff member chose for the quiz's skill, with the note.
    private func recordCompetency() async {
        guard let level else {
            fieldErrors = [:]
            showFormError("Level: choose the level you assessed. A quiz score does not set one.", in: &error, field: "Level")
            return
        }
        guard !busy else { return }
        busy = true
        defer { busy = false }
        status = nil
        error = nil
        fieldErrors = [:]
        var refused: [String: Any]?
        do {
            let reply: QuizWriteReply = try await api.call("quiz_competency", body: ["id": shown.id, "level": level, "note": note],
                                                           refusal: { refused = $0 })
            await reload()
            self.level = nil
            note = shown.competency?.note ?? ""
            noteAsOpened = note
            let message = reply.message ?? "Competency level recorded."
            statusTakesFocus = false
            status = message
            announce(message)
        } catch {
            showQuizRefusal(QuizRules.refusal(refused, fallback: quizFailure(error, .change)), error: &self.error, fields: &fieldErrors)
        }
    }

    /// Copies the quiz to the chosen track as a draft: no answers, not assigned.
    private func copy() async {
        guard let copyTo else {
            fieldErrors = [:]
            showFormError("Copy to: choose the track to copy this quiz to.", in: &error, field: "Copy to")
            return
        }
        guard !busy else { return }
        busy = true
        defer { busy = false }
        status = nil
        error = nil
        fieldErrors = [:]
        var body: [String: Any] = ["id": shown.id, "track_id": copyTo]
        body["idem_key"] = copyIdem.key(for: body)
        var refused: [String: Any]?
        do {
            let reply: QuizWriteReply = try await api.call("copy_quiz", body: body, refusal: { refused = $0 })
            copyIdem.answered()
            copiedId = reply.quiz?.id ?? reply.id
            let message = (reply.message ?? "Copied as a draft.") + (copiedId != nil ? " “Open the copy” is the next button." : "")
            statusTakesFocus = false
            status = message
            announce(message)
        } catch {
            copyIdem.failed(error)
            showQuizRefusal(QuizRules.refusal(refused, fallback: quizFailure(error, .create)), error: &self.error, fields: &fieldErrors)
        }
    }
}
