import Foundation

// 4.49.0: the daily-casework screens the apps gained on the server's new actions
// (inc/api_449.php): closed sessions, several ended sessions recorded at once, homework practice
// and feedback, homework drafted from a note, the documentation review's rationale, a referral
// added by staff, a draft invoice from a track, a records copy published and several requests
// closed, earlier versions of a note, AI quality, a work entry's signature, and "Show more" on
// the lists the apps used to cut short.
//
// This file holds their words, their replies and their rules, with nothing of the screen in it
// (Foundation only), so the tests compile it and run it. The screens are in CaseworkViews.swift.
// Wherever the server sends a label, a message, an empty text or a confirmation, the screen shows
// the server's; the words here are the app's own and the fallbacks for a value the server left out.

// MARK: - Words

enum CaseworkWords {
    // "Show more", one pattern for every paged list.
    static func showMore(_ noun: String) -> String { "Show more \(noun)" }
    static let wait = "Please wait…"
    static let working = "Working"
    /// Said once when more rows arrive (focus is on the first of them), or when none did.
    static func added(_ count: Int) -> String { count > 0 ? "\(count) more shown." : "No more to show." }
    /// A row read as one item: its parts as sentences, each ending once (a part that already
    /// ends a sentence gets no second full stop); empty parts are left out.
    static func sentences(_ parts: [String]) -> String {
        parts.map { $0.trimmingCharacters(in: .whitespacesAndNewlines) }.filter { !$0.isEmpty }
            .map { ".!?".contains($0.last ?? " ") ? $0 : $0 + "." }.joined(separator: " ")
    }
    /// "Hours logged (50 of 120)" while rows remain on the server, "Hours logged (120)" when all are listed.
    static func counted(_ heading: String, shown: Int, total: Int?) -> String {
        if let total, total > shown { return "\(heading) (\(shown) of \(total))" }
        return "\(heading) (\(shown))"
    }

    // Closed sessions.
    static let closedTitle = "Closed sessions"
    static let closedLoading = "Loading closed sessions…"
    static let closedNoun = "closed sessions"
    static let filters = "Filters"
    static let allClients = "All clients"
    static let allOffices = "All offices"
    static let allStatuses = "All statuses"
    static let taughtByMe = "Sessions I taught"
    static let applyFilters = "Apply filters"
    static let clearFilters = "Clear filters"
    static let noClosed = "No closed sessions yet."
    static let noteNotWritten = "Note not written yet"
    static let writeNow = "Write it now"
    static let openTrack = "Open the track"
    static let openClient = "Open client record"
    static func closedCount(_ n: Int) -> String { n == 1 ? "1 closed session." : "\(n) closed sessions." }

    // Several ended sessions at once.
    static let bulkTitle = "Record several as no-show or cancelled"
    static let bulkLoading = "Loading the sessions…"
    static let bulkNone = "Nothing was recorded: choose at least one session."
    static let bulkButton = "Record the chosen sessions"
    static let bulkConfirm = "Record the chosen sessions? Each client's counselor is emailed about a no-show."

    // Homework practice and feedback.
    static let practiceTitle = "Practice updates"
    static let practiceRow = "Practice updates and feedback"
    static let practiceLoading = "Loading practice updates…"
    static let practiceNoun = "practice updates"
    static let practiceEmpty = "No practice updates for this client yet."
    static let practiceNote = "Client reports do not mark homework complete."
    static let feedbackLabel = "Feedback for the client"
    static let noFeedback = "No feedback yet"
    static let giveFeedback = "Give feedback"
    static let updateFeedback = "Update feedback"
    static let saveFeedback = "Save feedback"
    static let feedbackEmpty = "Write the feedback first."
    static let feedbackSaved = "Feedback saved. The client sees it in their portal."

    // Homework drafted from a note.
    static let draftHomework = "Draft homework from this note"
    static let draftingHomework = "Drafting homework from the note…"
    static let aiDraftHeading = "AI draft"

    // Documentation review.
    static let ackButton = "Record why this note is acceptable"
    static let ackTitle = "Record review"
    static let ackLabel = "Why is this flag acceptable?"
    static let ackEmpty = "Explain why the note is acceptable (up to 1000 characters)."
    static let ackStale = "This note was edited after the page was opened, so the review was not recorded. Read the note text again, then record the review."
    static let ackMax = 1000

    // A referral added by staff.
    static let addReferral = "Add a referral"
    static let referralName = "Name (required)"
    static let referralReason = "Reason (optional)"
    static let referralSave = "Add referral"
    static let referralNoName = "Who is the referral for?"
    static let referralDiscard = "Discard this referral?"
    static let referralNameMax = 120
    static let referralReasonMax = 255

    // A draft invoice from a track.
    static let invoiceHeading = "Invoice"
    static let invoiceLoading = "Reading what can be invoiced…"
    static let invoiceGenerate = "Generate invoice"
    static let invoiceRetry = "Try again"
    static let invoiceRetryName = "Try again: read what can be invoiced"

    // Client requests.
    static let publishCopy = "Publish a copy to the portal"
    static let closeSeveral = "Close several requests at once"
    static let openRequests = "Open requests"
    static let setThemTo = "Set them to"
    static let closeChosen = "Close the chosen requests"
    static let closeNone = "Tick at least one open request."
    static let closeChoices = ["Done", "Declined"]

    // Notes.
    static let notesNoun = "notes"
    static let trackNotesHeading = "Case notes for this track"
    static func earlierVersions(_ n: Int) -> String { "Earlier versions (\(n))" }
    static let versionsLoading = "Loading earlier versions…"
    static let versionsEmpty = "No earlier versions."

    // Pre-ETS group sessions: who was there, as the website's line.
    static func attendance(present: [String], absent: [String]) -> String {
        var line = present.isEmpty ? "Present: nobody." : "Present: " + present.joined(separator: ", ") + "."
        if !absent.isEmpty { line += " Absent: " + absent.joined(separator: ", ") + "." }
        return line
    }

    // Log hours.
    static let noteSubject = "Session note subject (optional)"
    static let noteSubjectMax = 255

    // AI quality.
    static let qualityTitle = "AI quality"
    static let qualityHint = "Rate AI results"
    static let qualityLoading = "Loading AI requests…"
    static let qualityEmpty = "No AI requests yet."
    static let qualityLast30 = "Last 30 days"
    static let qualityStaff = "Staff feedback"
    static let qualityNoStaff = "No staff feedback yet."
    static func qualityHeading(_ n: Int) -> String { "AI requests (\(n))" }
    static let notRated = "Not rated yet"
    static let rate = "Rate"
    static let changeRating = "Change rating"
    static let chooseRating = "Choose a rating"
    static let ratingLabel = "Rating"
    static let commentLabel = "Feedback (no client information)"
    static let ratingMissing = "Rating: choose Helpful, Incorrect, Missing information or Accessibility issue."
    static func ratingTitle(_ id: Int) -> String { "AI request #\(id)" }

    // A work entry's signature.
    static let viewSignature = "View signature"
    static let signatureTitle = "Signature"
    static let signatureLoading = "Loading the signature…"
    static let signatureUnreadable = "The signature could not be shown. Try again."
}

// MARK: - Show more

/// Where a paged list stands: whether the server holds more rows, where the next page starts,
/// and the state of the "Show more" button. A list loaded afresh takes a new one, so a page
/// asked for before the reload is recognised (its `token` no longer matches) and dropped.
struct ShowMore: Equatable {
    private(set) var more = false
    private(set) var next = 0
    private(set) var busy = false
    private(set) var error: String?
    private(set) var token = UUID()

    init() {}
    /// After a first page of `count` rows. An older server sends no `more`: nothing further is offered.
    init(more: Bool?, count: Int, offset: Int? = nil) {
        self.more = more ?? false
        next = (offset ?? 0) + count
    }

    /// The button was pressed: false when there is nothing to fetch or a fetch is under way.
    mutating func begin() -> Bool {
        guard more, !busy else { return false }
        busy = true
        error = nil
        return true
    }
    /// A page of `count` rows arrived, starting at `offset` (the server's; where this one asked from when it does not say).
    mutating func ended(more: Bool?, count: Int, offset: Int? = nil) {
        busy = false
        // A page with nothing in it ends the list, whatever was said: the button must not ask for it for ever.
        self.more = (more ?? false) && count > 0
        next = (offset ?? next) + count
    }
    mutating func failed(_ reason: String) {
        busy = false
        error = reason
    }

    /// The rows of `page` not already listed, each once: a row added on the server meanwhile
    /// shifts the pages by one, and a row is never listed twice.
    static func fresh<Row: Identifiable>(_ page: [Row], known: [Row]) -> [Row] {
        var seen = Set(known.map(\.id))
        return page.filter { seen.insert($0.id).inserted }
    }
}

// MARK: - Reading replies

/// One row of a list, or nothing when it cannot be read.
struct CaseworkRow<Row: Decodable>: Decodable {
    let row: Row?
    init(from decoder: Decoder) throws { row = try? Row(from: decoder) }
}

struct CaseworkKey: CodingKey {
    let stringValue: String
    var intValue: Int? { nil }
    init(_ name: String) { stringValue = name }
    init?(stringValue: String) { self.stringValue = stringValue }
    init?(intValue: Int) { return nil }
}

/// A reply's fields read one by one, so one odd value never blanks a whole screen (the app's
/// decoder turns the server's snake_case names into camelCase: the names here are camelCase).
struct CaseworkFields {
    private let c: KeyedDecodingContainer<CaseworkKey>
    init(_ decoder: Decoder) throws { c = try decoder.container(keyedBy: CaseworkKey.self) }

    func int(_ name: String) -> Int? {
        let key = CaseworkKey(name)
        if let n = try? c.decodeIfPresent(Int.self, forKey: key) { return n }
        if let t = try? c.decodeIfPresent(String.self, forKey: key) { return Int(t.trimmingCharacters(in: .whitespaces)) }
        return nil
    }
    /// Text, never empty: nil for null, a missing key or "".
    func text(_ name: String) -> String? {
        guard let t = try? c.decodeIfPresent(String.self, forKey: CaseworkKey(name)) else { return nil }
        return t.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty ? nil : t
    }
    func flag(_ name: String) -> Bool? {
        let key = CaseworkKey(name)
        if let b = try? c.decodeIfPresent(Bool.self, forKey: key) { return b }
        if let n = try? c.decodeIfPresent(Int.self, forKey: key) { return n != 0 }
        if let t = try? c.decodeIfPresent(String.self, forKey: key) { return t == "1" || t == "true" }
        return nil
    }
    /// A list read row by row: a row that cannot be read is left out, the rest are kept.
    func list<Row: Decodable>(_ name: String, of type: Row.Type = Row.self) -> [Row] {
        let rows = (try? c.decodeIfPresent([CaseworkRow<Row>].self, forKey: CaseworkKey(name))) ?? []
        return rows.compactMap(\.row)
    }
    func texts(_ name: String) -> [String] { list(name, of: String.self) }
}

/// A reply that is only the server's sentence.
struct CaseworkMessage {
    let message: String?
    init(from decoder: Decoder) throws { message = try CaseworkFields(decoder).text("message") }
}

// MARK: - Closed sessions (closed_sessions)

struct ClosedSession: Identifiable, Equatable {
    let id: Int
    let startAt: String
    let endAt: String
    let status: String
    let clientId: Int
    let client: String
    let instructor: String?
    let trackId: Int?
    let trackTitle: String?
    let location: String?
    let isRemote: Bool
    let notes: String?
    let checkedInAt: String?
    let clientTime: String?
    let notePending: Bool
    let canWriteNote: Bool
    let workLogId: Int?

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        guard let id = f.int("id") else {
            throw DecodingError.dataCorrupted(.init(codingPath: decoder.codingPath, debugDescription: "a session with no id"))
        }
        self.id = id
        startAt = f.text("startAt") ?? ""
        endAt = f.text("endAt") ?? ""
        status = f.text("status") ?? ""
        clientId = f.int("clientId") ?? 0
        client = f.text("client") ?? ""
        instructor = f.text("instructor")
        trackId = f.int("trackId").flatMap { $0 > 0 ? $0 : nil }
        trackTitle = f.text("trackTitle")
        location = f.text("location")
        isRemote = f.flag("isRemote") ?? false
        notes = f.text("notes")
        checkedInAt = f.text("checkedInAt")
        clientTime = f.text("clientTime")
        notePending = f.flag("notePending") ?? false
        canWriteNote = f.flag("canWriteNote") ?? false
        workLogId = f.int("workLogId").flatMap { $0 > 0 ? $0 : nil }
    }

    /// The row as one item, in the order the screen draws it. `when`, `checkedIn`: the app's own
    /// wording of the times (the caller formats them).
    func spoken(when: String, checkedIn: String?) -> String {
        var parts = [client, status, when]
        if let clientTime { parts.append("client's time \(clientTime)") }
        if let instructor { parts.append("with \(instructor)") }
        if let trackTitle { parts.append(trackTitle) }
        if let location { parts.append(location) } else if isRemote { parts.append("Remote") }
        if let checkedIn { parts.append("checked in at \(checkedIn)") }
        if notePending { parts.append(CaseworkWords.noteNotWritten) }
        if let notes { parts.append("Session notes: \(notes)") }
        return parts.filter { !$0.isEmpty }.joined(separator: ", ")
    }
}

struct ClosedOffice: Identifiable, Equatable {
    let id: Int
    let name: String
    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        id = f.int("id") ?? 0
        name = f.text("name") ?? ""
    }
}

struct ClosedSessionsReply {
    let sessions: [ClosedSession]
    let total: Int?
    let offset: Int?
    let more: Bool?
    let statuses: [String]
    let offices: [ClosedOffice]
    let filtered: Bool
    let emptyText: String

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        sessions = f.list("sessions")
        total = f.int("total")
        offset = f.int("offset")
        more = f.flag("more")
        let sent = f.texts("statuses")
        statuses = sent.isEmpty ? ["Completed", "No Show", "Cancelled"] : sent
        offices = f.list("offices", of: ClosedOffice.self).filter { $0.id > 0 && !$0.name.isEmpty }
        filtered = f.flag("filtered") ?? false
        emptyText = f.text("emptyText") ?? CaseworkWords.noClosed
    }
}

/// The filters of the closed sessions list, as they are sent.
struct ClosedFilters: Equatable {
    var clientId = 0
    var officeId = 0
    var status = ""
    var from = ""
    var to = ""
    var mine = false

    var isEmpty: Bool { self == ClosedFilters() }

    /// The query for one page; `offset` 0 is the first.
    func query(offset: Int) -> [String: String] {
        var q: [String: String] = [:]
        if clientId > 0 { q["client_id"] = String(clientId) }
        if officeId > 0 { q["office_id"] = String(officeId) }
        if !status.isEmpty { q["status"] = status }
        if !from.isEmpty { q["from"] = from }
        if !to.isEmpty { q["to"] = to }
        if mine { q["mine"] = "1" }
        if offset > 0 { q["offset"] = String(offset) }
        return q
    }

    /// The filter box a field refusal belongs to (the names the form's errors are tied to).
    static func fieldName(_ serverField: String) -> String? {
        switch serverField {
        case "office_id": return "Office"
        case "status": return "Status"
        case "from": return "From"
        case "to": return "To"
        default: return nil
        }
    }
}

// MARK: - Several ended sessions at once (close_sessions_choices, close_sessions)

struct CloseSessionsChoices {
    struct Ended: Identifiable {
        let id: Int
        let label: String
        init(from decoder: Decoder) throws {
            let f = try CaseworkFields(decoder)
            id = f.int("id") ?? 0
            label = f.text("label") ?? f.text("client") ?? "Session #\(f.int("id") ?? 0)"
        }
    }
    struct Choice: Hashable {
        let value: String
        let label: String
        init(value: String, label: String) { self.value = value; self.label = label }
        init(from decoder: Decoder) throws {
            let f = try CaseworkFields(decoder)
            value = f.text("value") ?? ""
            label = f.text("label") ?? value
        }
    }
    let sessions: [Ended]
    let offered: Bool
    let title: String
    let sessionsLabel: String
    let toLabel: String
    let toChoices: [Choice]
    let toDefault: String
    let button: String
    let confirm: String

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        sessions = f.list("sessions", of: Ended.self).filter { $0.id > 0 }
        offered = (f.flag("offered") ?? false) && !sessions.isEmpty
        title = f.text("title") ?? CaseworkWords.bulkTitle
        sessionsLabel = f.text("sessionsLabel") ?? "Sessions"
        toLabel = f.text("toLabel") ?? "Record them as"
        let sent = f.list("toChoices", of: Choice.self).filter { !$0.value.isEmpty }
        toChoices = sent.isEmpty ? [Choice(value: "No Show", label: "No show"), Choice(value: "Cancelled", label: "Cancelled")] : sent
        let first = f.text("toDefault") ?? ""
        toDefault = toChoices.contains { $0.value == first } ? first : (toChoices.first?.value ?? "No Show")
        button = f.text("button") ?? CaseworkWords.bulkButton
        confirm = f.text("confirm") ?? CaseworkWords.bulkConfirm
    }
}

/// close_sessions's answer: the same fields whether some were recorded (200) or none (409).
struct CloseSessionsResult {
    struct Skipped: Equatable {
        let name: String
        let why: String
        init(name: String, why: String) { self.name = name; self.why = why }
        init(from decoder: Decoder) throws {
            let f = try CaseworkFields(decoder)
            name = f.text("name") ?? "Session #\(f.int("id") ?? 0)"
            why = f.text("why") ?? ""
        }
    }
    let recorded: Int
    let skipped: [Skipped]
    let message: String?

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        recorded = f.int("recorded") ?? 0
        skipped = f.list("skipped")
        message = f.text("message")
    }

    /// The sessions left out, from a refusal (409: nothing was recorded).
    static func skipped(inRefusal reply: [String: Any]) -> [Skipped] {
        ((reply["skipped"] as? [[String: Any]]) ?? []).compactMap { row in
            let name = (row["name"] as? String) ?? ""
            let why = (row["why"] as? String) ?? ""
            return name.isEmpty && why.isEmpty ? nil : Skipped(name: name, why: why)
        }
    }

    /// The server's sentence, then each session left out and why: one sentence each.
    static func said(_ sentence: String, skipped: [Skipped]) -> String {
        ([sentence] + skipped.map(line)).filter { !$0.isEmpty }.joined(separator: " ")
    }
    static func line(_ s: Skipped) -> String {
        let why = s.why.trimmingCharacters(in: .whitespaces)
        if why.isEmpty { return s.name.hasSuffix(".") ? s.name : s.name + "." }
        return "\(s.name): \(why)" + (".!?".contains(why.last ?? " ") ? "" : ".")
    }
}

// MARK: - Homework practice and feedback (homework_practice, homework_feedback)

struct PracticeUpdate: Identifiable, Equatable {
    let id: Int
    let homeworkId: Int
    let homeworkTitle: String
    let notes: String?
    let createdAt: String
    let line: String
    let staffFeedback: String?
    let feedbackAt: String?
    let feedbackBy: String?

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        guard let id = f.int("id") else {
            throw DecodingError.dataCorrupted(.init(codingPath: decoder.codingPath, debugDescription: "an update with no id"))
        }
        self.id = id
        homeworkId = f.int("homeworkId") ?? 0
        homeworkTitle = f.text("homeworkTitle") ?? "Homework"
        notes = f.text("notes")
        createdAt = f.text("createdAt") ?? ""
        line = f.text("line") ?? "\(f.int("minutes") ?? 0) minutes — \(f.text("difficulty") ?? "")"
        staffFeedback = f.text("staffFeedback")
        feedbackAt = staffFeedback == nil ? nil : f.text("feedbackAt")
        feedbackBy = staffFeedback == nil ? nil : f.text("feedbackBy")
    }

    /// The first words of the row and of its sheet. `reported`: the day, in the app's wording.
    func heading(reported: String) -> String { "\(homeworkTitle), \(line), reported \(reported)" }

    /// The row as one item. `feedbackWhen`: when the feedback was given, in the app's wording.
    func spoken(reported: String, feedbackWhen: String?) -> String {
        var parts = [heading(reported: reported)]
        if let notes { parts.append(notes) }
        if let staffFeedback {
            parts.append("Feedback: \(staffFeedback)")
            parts.append([feedbackBy.map { "By \($0)" }, feedbackWhen].compactMap { $0 }.joined(separator: ", "))
        } else {
            parts.append(CaseworkWords.noFeedback)
        }
        return CaseworkWords.sentences(parts)
    }

    var feedbackButton: String { staffFeedback == nil ? CaseworkWords.giveFeedback : CaseworkWords.updateFeedback }
    func feedbackButtonName(reported: String) -> String { "\(feedbackButton) on \(homeworkTitle), reported \(reported)" }
}

struct PracticeReply {
    let updates: [PracticeUpdate]
    let total: Int?
    let offset: Int?
    let more: Bool?
    let note: String
    let emptyText: String
    let feedbackLabel: String
    let feedbackMax: Int

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        updates = f.list("updates")
        total = f.int("total")
        offset = f.int("offset")
        more = f.flag("more")
        note = f.text("note") ?? CaseworkWords.practiceNote
        emptyText = f.text("emptyText") ?? CaseworkWords.practiceEmpty
        feedbackLabel = f.text("feedbackLabel") ?? CaseworkWords.feedbackLabel
        feedbackMax = max(1, f.int("feedbackMax") ?? 2000)
    }
}

struct PracticeFeedbackReply {
    let message: String?
    let update: PracticeUpdate?
    private enum CodingKeys: String, CodingKey { case message, update }
    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        message = try? c.decodeIfPresent(String.self, forKey: .message)
        update = try? c.decodeIfPresent(PracticeUpdate.self, forKey: .update)
    }
}

// MARK: - Homework drafted from a note (ai_homework_draft)

/// What fills the Assign homework form; nothing is saved until Assign.
struct HomeworkDraft: Equatable {
    let title: String
    let instructions: String
    /// yyyy-MM-dd, or nil for no due date.
    let dueDate: String?
    let message: String
    let warning: String?

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        title = f.text("title") ?? ""
        instructions = f.text("instructions") ?? ""
        dueDate = f.text("dueDate")
        message = f.text("message") ?? "Review and change the draft before assigning. Nothing is saved until you choose Assign."
        warning = f.text("warning")
    }

    /// Said once as the form opens: the server's sentence, then its warning.
    var said: String { [message, warning].compactMap { $0 }.joined(separator: " ") }
}

// MARK: - A referral added by staff (add_referral)

enum ReferralEntry {
    /// The first thing wrong with what was typed and the box it is about, or nil.
    static func problem(name: String) -> (message: String, field: String)? {
        name.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty ? (CaseworkWords.referralNoName, "Name") : nil
    }
    static func body(name: String, reason: String) -> [String: Any] {
        ["name": name.trimmingCharacters(in: .whitespacesAndNewlines), "reason": reason.trimmingCharacters(in: .whitespacesAndNewlines)]
    }
    /// The box a field refusal belongs to.
    static func fieldName(_ serverField: String) -> String? {
        switch serverField {
        case "name": return "Name"
        case "reason": return "Reason"
        default: return nil
        }
    }
}

// MARK: - A draft invoice from a track (invoice_preview, generate_invoice)

struct InvoicePreview: Equatable {
    let summary: String
    let canGenerate: Bool
    let button: String
    let confirm: String

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        summary = f.text("summary") ?? ""
        button = f.text("button") ?? CaseworkWords.invoiceGenerate
        confirm = f.text("confirm") ?? "Create a draft invoice from this track's unbilled work?"
        canGenerate = f.flag("canGenerate") ?? false
    }
}

struct GeneratedInvoice {
    let id: Int
    let invoiceNumber: String
    let message: String?
    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        id = f.int("id") ?? 0
        invoiceNumber = f.text("invoiceNumber") ?? ""
        message = f.text("message")
    }
}

// MARK: - Client requests (portal_request_publish, portal_requests_close)

enum RequestClosing {
    /// "Jane Doe, Appointment, Dec 28, 2026": one request among the ones that can be closed together.
    static func choice(client: String, type: String, sent: String) -> String {
        [client, type, sent].filter { !$0.isEmpty }.joined(separator: ", ")
    }
    static func publishName(client: String, type: String) -> String {
        "\(CaseworkWords.publishCopy) for \(client), \(type.lowercased()) request"
    }
    /// The bulk form is offered when more than one listed request can be closed that way (as the website).
    static func offered(_ closable: Int) -> Bool { closable > 1 }
}

// MARK: - Earlier versions of a note (note_versions)

struct NoteVersion: Identifiable, Equatable {
    let id: Int
    let subject: String
    let body: String
    let line: String
    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        id = f.int("id") ?? 0
        subject = f.text("subject") ?? "(No subject)"
        body = f.text("body") ?? ""
        line = f.text("line") ?? ""
    }
}

struct NoteVersionsReply {
    let subject: String
    let createdAt: String
    let versions: [NoteVersion]
    let heading: String
    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        subject = f.text("subject") ?? ""
        createdAt = f.text("createdAt") ?? ""
        versions = f.list("versions")
        heading = f.text("heading") ?? CaseworkWords.earlierVersions(versions.count)
    }
}

// MARK: - AI quality (ai_quality, ai_quality_rate)

struct AIQualityRequest: Identifiable, Equatable {
    let id: Int
    let title: String
    let detail: String
    var rating: String?
    var comment: String

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        guard let id = f.int("id") else {
            throw DecodingError.dataCorrupted(.init(codingPath: decoder.codingPath, debugDescription: "a request with no id"))
        }
        self.id = id
        title = f.text("title") ?? "#\(id) \(f.text("feature") ?? "")"
        detail = f.text("detail") ?? ""
        rating = f.text("rating")
        comment = f.text("comment") ?? ""
    }

    /// The row as one item: the server's two lines, then how it is rated.
    var spoken: String {
        var parts = [title, detail]
        if let rating {
            parts.append("Rated \(rating)")
            if !comment.isEmpty { parts.append("Feedback: \(comment)") }
        } else {
            parts.append(CaseworkWords.notRated)
        }
        return CaseworkWords.sentences(parts)
    }
    var rateButton: String { rating == nil ? CaseworkWords.rate : CaseworkWords.changeRating }
    var rateButtonName: String { rating == nil ? "Rate AI request #\(id)" : "Change the rating of AI request #\(id)" }
}

struct AIQualityReply {
    let requests: [AIQualityRequest]
    let intro: String?
    let ratings: [String]
    let ratingLabel: String
    let commentLabel: String
    let commentMax: Int
    let button: String
    let isAdmin: Bool
    let summary: [String]
    let staffFeedback: [String]

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        requests = f.list("requests")
        intro = f.text("intro")
        let sent = f.texts("ratings")
        ratings = sent.isEmpty ? ["Helpful", "Incorrect", "Missing information", "Accessibility issue"] : sent
        ratingLabel = f.text("ratingLabel") ?? CaseworkWords.ratingLabel
        commentLabel = f.text("commentLabel") ?? CaseworkWords.commentLabel
        commentMax = max(1, f.int("commentMax") ?? 1000)
        button = f.text("button") ?? CaseworkWords.saveFeedback
        isAdmin = f.flag("isAdmin") ?? false
        summary = f.texts("summary")
        staffFeedback = f.texts("staffFeedback")
    }
}

// MARK: - A work entry's signature (work_log_signature)

struct WorkLogSignature {
    let text: String
    let alt: String
    /// The picture, as the server sent it (base64). Held only while its sheet is open.
    let data: String

    init(from decoder: Decoder) throws {
        let f = try CaseworkFields(decoder)
        text = f.text("text") ?? ""
        alt = f.text("alt") ?? "The client's signature"
        data = f.text("data") ?? ""
    }
    /// The picture's bytes, or nil when they cannot be read.
    var imageData: Data? {
        let bytes = Data(base64Encoded: data, options: .ignoreUnknownCharacters)
        return (bytes?.isEmpty ?? true) ? nil : bytes
    }
}

// MARK: - AI warnings and suggested hours

enum CaseworkNotes {
    /// An AI result's notice with the server's `warning` after it (4.49.0: the draft still says
    /// he or she after one more try): one text, read once with the result.
    static func notice(_ notice: String?, warning: String?) -> String? {
        let parts = [notice, warning].compactMap { $0?.trimmingCharacters(in: .whitespacesAndNewlines) }.filter { !$0.isEmpty }
        return parts.isEmpty ? nil : parts.joined(separator: " ")
    }
    /// A sentence added to what is said, with a space before it; "" when there is none.
    static func added(_ sentence: String?) -> String {
        let s = sentence?.trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
        return s.isEmpty ? "" : " " + s
    }

    /// 4.49.1: how the server's warning about a draft's wording begins (ai_gendered_warning).
    static let warningStart = "The draft still uses "
    /// 4.49.1: the warning of "Format with AI". Its reply has no `warning` of its own: the
    /// server puts the warning at the end of its one sentence (`message`), so it is taken from
    /// there to be shown with the sections. A server that sends `warning` is believed first.
    static func formatWarning(message: String?, warning: String?) -> String? {
        if let sent = notice(nil, warning: warning) { return sent }
        guard let message, let at = message.range(of: warningStart) else { return nil }
        return notice(nil, warning: String(message[at.lowerBound...]))
    }
    /// 4.49.1: what is said for a result whose sentence may already end with the warning: the
    /// warning is added only when the sentence does not hold it, so it is heard once.
    static func said(_ sentence: String, warning: String?) -> String {
        guard let w = notice(nil, warning: warning), !sentence.contains(w) else { return sentence }
        return sentence + " " + w
    }
}

// MARK: - Decoding

// Each reply above reads itself in its `init(from:)`. That they are Decodable is declared here,
// apart from the types: tests/ios_models.py lifts every `struct X: Decodable` out of its file
// without the helpers beside it (CaseworkFields, CaseworkWords), so these are left to the checks
// in tests/ios_api_regression.py, which compile this whole file and run it on the server's replies.
extension CaseworkMessage: Decodable {}
extension ClosedSession: Decodable {}
extension ClosedOffice: Decodable {}
extension ClosedSessionsReply: Decodable {}
extension CloseSessionsChoices: Decodable {}
extension CloseSessionsChoices.Ended: Decodable {}
extension CloseSessionsChoices.Choice: Decodable {}
extension CloseSessionsResult: Decodable {}
extension CloseSessionsResult.Skipped: Decodable {}
extension PracticeUpdate: Decodable {}
extension PracticeReply: Decodable {}
extension PracticeFeedbackReply: Decodable {}
extension HomeworkDraft: Decodable {}
extension InvoicePreview: Decodable {}
extension GeneratedInvoice: Decodable {}
extension NoteVersion: Decodable {}
extension NoteVersionsReply: Decodable {}
extension AIQualityRequest: Decodable {}
extension AIQualityReply: Decodable {}
extension WorkLogSignature: Decodable {}

// MARK: - Where a casework button leads

/// The screens a casework button opens from another screen (CaseworkViews.swift builds them).
enum CaseworkRoute: Hashable {
    /// A client's practice updates; `homeworkId` for one assignment's (with its title).
    case practice(clientId: Int, homeworkId: Int?, title: String?)
    case versions(noteId: Int, subject: String)
    case invoice(id: Int, number: String)
    case client(Int)
    case track(id: Int, clientId: Int)
}
