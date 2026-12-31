import SwiftUI

// What a session also changes, drafted with its note (4.46.0; the server's inc/session_updates.php).
// "Generate structured note" asks for updates, and the same reply drafts progress on the client's
// open goals, follow-up tasks for the staff member and, for a recording with a track, the
// session's hours. Every draft is reviewed in the note form (changed, or switched off) and is
// sent with the note (add_note's goal_updates, tasks and session_hours), also from the offline queue.

// MARK: - Models and rules (Foundation only)

/// Progress on one of the client's goals, as the generator drafted it. `goalId` to `currentPct`
/// say which goal and where it stands; `status`, `pctText` and `note` are the staff member's to change.
struct GenGoalUpdate: Decodable, Identifiable, Hashable {
    var id = UUID()
    let goalId: Int
    let goal: String
    let track: String
    let currentStatus: String
    let currentPct: Int
    var status: String
    var progressPct: Int
    var note: String
    var include: Bool = true
    /// The percent as typed in its box ("" until the form fills it from progressPct).
    var pctText: String = ""
    enum CodingKeys: String, CodingKey { case goalId, goal, track, currentStatus, currentPct, status, progressPct, note }
}

/// A follow-up task for the staff member, as the generator drafted it.
struct GenTask: Decodable, Identifiable, Hashable {
    var id = UUID()
    var title: String
    var due: String
    var include: Bool = true
    enum CodingKeys: String, CodingKey { case title, due }
}

/// The hours the server suggests for a recording: its length to the quarter hour, on the day it was recorded.
struct GenHours: Decodable, Hashable {
    let hours: Double
    let date: String
    let description: String
}

/// 4.48.3: session_hours_suggest's reply: the recording's hours for a track chosen after the draft,
/// or why none (hours already logged that day).
struct SessionHoursSuggestion: Decodable {
    let hours: GenHours?
    let hoursNote: String?
}

/// The hours as the note form holds them: typed text, so a half-typed number is never lost.
struct SessionHoursDraft: Hashable {
    var include = true
    var hoursText: String
    var description: String
    let date: String
}

/// 4.49.0: the three drafts as they are kept with a new note's own draft on this device (the
/// same DraftStore file, so the same 14 days and the same protection): the reviewed goal progress,
/// the follow-up tasks and the suggested hours came back empty when the app closed, and nothing
/// said so. `trackId` is the note's track (the hours are logged on it); `recordingId` the
/// recording the hours belong to (they are put back only with that recording).
struct KeptSessionUpdates: Codable, Equatable {
    struct Goal: Codable, Equatable {
        let goalId: Int
        let goal: String
        let track: String
        let currentStatus: String
        let currentPct: Int
        let status: String
        let progressPct: Int
        let note: String
        let include: Bool
        let pctText: String
    }
    struct FollowUp: Codable, Equatable {
        let title: String
        let due: String
        let include: Bool
    }
    struct Hours: Codable, Equatable {
        let include: Bool
        let hoursText: String
        let description: String
        let date: String
    }
    var goals: [Goal] = []
    var tasks: [FollowUp] = []
    var hours: Hours?
    var hoursNote: String?
    var trackId = 0
    var hoursTrackAsked = 0
    var draftedRecording = false
    var recordingId: String?

    var goalUpdates: [GenGoalUpdate] {
        goals.map { GenGoalUpdate(goalId: $0.goalId, goal: $0.goal, track: $0.track, currentStatus: $0.currentStatus, currentPct: $0.currentPct,
                                  status: $0.status, progressPct: $0.progressPct, note: $0.note, include: $0.include, pctText: $0.pctText) }
    }
    var genTasks: [GenTask] { tasks.map { GenTask(title: $0.title, due: $0.due, include: $0.include) } }
    var hoursDraft: SessionHoursDraft? {
        hours.map { SessionHoursDraft(include: $0.include, hoursText: $0.hoursText, description: $0.description, date: $0.date) }
    }
}

/// The rules of the three drafts, kept apart from the form so they can be checked on their own.
enum SessionUpdateRules {
    /// 4.49.0: the note draft's field that holds the three drafts (KeptSessionUpdates, as JSON).
    static let draftField = "session_updates"

    /// 4.49.0: the three drafts as the note's draft keeps them: one JSON text, or "" when there
    /// is nothing to keep (the field is then left out of the draft).
    static func kept(goals: [GenGoalUpdate], tasks: [GenTask], hours: SessionHoursDraft?, hoursNote: String?,
                     trackId: Int, hoursTrackAsked: Int, draftedRecording: Bool, recordingId: String?) -> String {
        let note = hoursNote?.trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
        guard !goals.isEmpty || !tasks.isEmpty || hours != nil || !note.isEmpty else { return "" }
        let keep = KeptSessionUpdates(
            goals: goals.map { .init(goalId: $0.goalId, goal: $0.goal, track: $0.track, currentStatus: $0.currentStatus, currentPct: $0.currentPct,
                                     status: $0.status, progressPct: $0.progressPct, note: $0.note, include: $0.include, pctText: $0.pctText) },
            tasks: tasks.map { .init(title: $0.title, due: $0.due, include: $0.include) },
            hours: hours.map { .init(include: $0.include, hoursText: $0.hoursText, description: $0.description, date: $0.date) },
            hoursNote: note.isEmpty ? nil : note, trackId: trackId, hoursTrackAsked: hoursTrackAsked,
            draftedRecording: draftedRecording, recordingId: recordingId)
        let encoder = JSONEncoder()
        encoder.outputFormatting = [.sortedKeys]
        guard let data = try? encoder.encode(keep) else { return "" }
        return String(data: data, encoding: .utf8) ?? ""
    }

    /// 4.49.0: the three drafts read back from the note's draft, or nil (none kept, or unreadable).
    static func restored(_ text: String?) -> KeptSessionUpdates? {
        guard let text, !text.isEmpty, let data = text.data(using: .utf8) else { return nil }
        return try? JSONDecoder().decode(KeptSessionUpdates.self, from: data)
    }

    /// 4.49.0: what is added to "Your unsaved note for this client was restored." when the drafts
    /// came back with it ("" when none did): " Also restored: goal progress, follow-up tasks and
    /// suggested hours.", naming only those that came back.
    static func restoredWords(goals: Int, tasks: Int, hours: Bool) -> String {
        var parts: [String] = []
        if goals > 0 { parts.append("goal progress") }
        if tasks > 0 { parts.append("follow-up tasks") }
        if hours { parts.append("suggested hours") }
        guard let last = parts.last else { return "" }
        let list = parts.count == 1 ? last : parts.dropLast().joined(separator: ", ") + " and " + last
        return " Also restored: \(list)."
    }

    /// 4.48.3: the hours for a track chosen after the draft could not be asked for.
    static let hoursNotSuggested = "The session's hours could not be suggested for this track. Log them on the track after saving."
    /// A typed percent: a whole number from 0 to 100, or nil.
    static func percent(_ text: String) -> Int? {
        let t = text.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !t.isEmpty, t.count <= 3, t.allSatisfy({ $0.isASCII && $0.isNumber }), let n = Int(t), (0...100).contains(n) else { return nil }
        return n
    }

    /// Typed hours: more than 0 and at most 24, to two decimals, or nil. 4.49.0: a period is the
    /// decimal mark and a comma only a thousands separator (TypedNumber), so "1,5" is refused.
    static func hours(_ text: String) -> Double? {
        guard let t = TypedNumber.plain(text) else { return nil }
        guard !t.isEmpty, t.allSatisfy({ $0.isASCII && ($0.isNumber || $0 == ".") }), let h = Double(t) else { return nil }
        let rounded = (h * 100).rounded() / 100
        return rounded >= 0.01 && rounded <= 24 ? rounded : nil
    }

    /// Hours as the box shows them: "1.25", "1", "0.5".
    static func hoursText(_ hours: Double) -> String {
        var s = String(format: "%.2f", hours)
        while s.hasSuffix("0") { s.removeLast() }
        if s.hasSuffix(".") { s.removeLast() }
        return s
    }

    /// The form's row number (1-based) of each goal that is sent, in the order sent: the server
    /// numbers its refusals among those (goal_pct_N), as it does homework's.
    static func sentGoalRows(_ goals: [GenGoalUpdate]) -> [Int] {
        goals.enumerated().filter { $0.element.include }.map { $0.offset + 1 }
    }

    /// The same for tasks: switched on and with a title.
    static func sentTaskRows(_ tasks: [GenTask]) -> [Int] {
        tasks.enumerated().filter { $0.element.include && !$0.element.title.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }.map { $0.offset + 1 }
    }

    /// What stops Save before anything is sent: the field's name and the whole message
    /// ("Goal 2 percent complete: enter…"), or nil when every switched-on row can be sent.
    static func problem(goals: [GenGoalUpdate], hours: SessionHoursDraft?) -> (field: String, message: String)? {
        for (i, g) in goals.enumerated() where g.include && percent(g.pctText) == nil {
            let field = "Goal \(i + 1) percent complete"
            return (field, "\(field): enter a whole number from 0 to 100, or switch this goal off.")
        }
        if let h = hours, h.include {
            // 4.49.0: a comma that is not a thousands separator, in the one sentence for it.
            if let comma = TypedNumber.commaProblem(h.hoursText, field: "Hours worked") { return ("Hours worked", comma) }
            if SessionUpdateRules.hours(h.hoursText) == nil {
                return ("Hours worked", "Hours worked: enter a number more than 0 and no more than 24, such as 1.5, or switch the hours off.")
            }
            if h.description.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
                return ("Hours description", "Hours description: describe the activity, for the hours on the invoice.")
            }
        }
        return nil
    }

    /// add_note's goal_updates: the switched-on goals (problem() has passed, so each percent reads).
    static func goalPayload(_ goals: [GenGoalUpdate]) -> [[String: Any]] {
        goals.filter { $0.include }.map {
            // expected_*: where the goal stood when this was drafted. If someone has recorded progress
            // since (a note kept offline for days), the server keeps the newer progress and puts
            // this entry into the goal's history.
            ["goal_id": $0.goalId, "status": $0.status, "progress_pct": percent($0.pctText) ?? $0.progressPct,
             "note": $0.note.trimmingCharacters(in: .whitespacesAndNewlines),
             "expected_status": $0.currentStatus, "expected_pct": $0.currentPct]
        }
    }

    /// add_note's tasks: switched on and titled.
    static func taskPayload(_ tasks: [GenTask]) -> [[String: Any]] {
        tasks.filter { $0.include && !$0.title.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }.map {
            ["title": $0.title.trimmingCharacters(in: .whitespacesAndNewlines), "due": $0.due]
        }
    }

    /// add_note's hours, or nil when they are switched off or there are none.
    static func hoursPayload(_ draft: SessionHoursDraft?) -> [String: Any]? {
        guard let draft, draft.include, let h = hours(draft.hoursText) else { return nil }
        return ["hours": h, "description": draft.description.trimmingCharacters(in: .whitespacesAndNewlines)]
    }

    /// The server's refusal of a row, tied to the row's own field on this form: its field name
    /// and the message starting with that name. The server numbers the rows it was sent;
    /// `goalRows` and `taskRows` are their row numbers here. Nil for any other refusal.
    static func refusal(_ errors: [String: String], goalRows: [Int], taskRows: [Int]) -> (field: String?, message: String)? {
        func detail(_ text: String) -> String { text.range(of: ": ").map { String(text[$0.upperBound...]) } ?? text }
        func row(_ key: String, _ prefix: String, _ rows: [Int]) -> Int? {
            guard key.hasPrefix(prefix), let n = Int(key.dropFirst(prefix.count)), n >= 1, n <= rows.count else { return nil }
            return rows[n - 1]
        }
        for key in errors.keys.sorted() {
            let text = errors[key] ?? ""
            if let r = row(key, "goal_status_", goalRows) { return ("Goal \(r) status", "Goal \(r) status: " + detail(text)) }
            if let r = row(key, "goal_pct_", goalRows) { return ("Goal \(r) percent complete", "Goal \(r) percent complete: " + detail(text)) }
            if let r = row(key, "goal_note_", goalRows) { return ("Goal \(r) progress note", "Goal \(r) progress note: " + detail(text)) }
            if let r = row(key, "goal_", goalRows) { return (nil, "Goal \(r): " + detail(text)) }
            if let r = row(key, "task_title_", taskRows) { return ("Task \(r) title", "Task \(r) title: " + detail(text)) }
            if let r = row(key, "task_due_", taskRows) { return ("Task \(r) due date", "Task \(r) due date: " + detail(text)) }
            if key == "hours" { return ("Hours worked", "Hours worked: " + detail(text)) }
            if key == "hours_description" { return ("Hours description", "Hours description: " + detail(text)) }
            if key == "goal_updates" || key == "tasks" { return (nil, text) }
        }
        return nil
    }

    /// What "Generate structured note" adds to its spoken summary ("" when nothing was drafted).
    /// `updatesNote`: why no goals or tasks were drafted (long notes), as the server says it.
    static func drafted(goals: Int, tasks: Int, hours: Double?, hoursNote: String?, updatesNote: String? = nil) -> String {
        var s = ""
        if let note = updatesNote?.trimmingCharacters(in: .whitespacesAndNewlines), !note.isEmpty { s += " " + note }
        if goals > 0 { s += " Progress drafted for \(goals) goal\(goals == 1 ? "" : "s")." }
        if tasks > 0 { s += " \(tasks) follow-up task\(tasks == 1 ? "" : "s") drafted." }
        if let hours { s += " \(hoursText(hours)) hour\(hours == 1 ? "" : "s") suggested." }
        // 4.49.0: a note can come with suggested hours (hours are already logged that day), and is said with them.
        if let note = hoursNote?.trimmingCharacters(in: .whitespacesAndNewlines), !note.isEmpty { s += " " + note }
        return s
    }

    /// What is sent for the three drafts, as one text: to tell whether a retry of a note that was
    /// already saved carried changes to them (the form then says they are not in the saved note).
    static func signature(goals: [GenGoalUpdate], tasks: [GenTask], hours: SessionHoursDraft?) -> String {
        let g = goalPayload(goals).map { "\($0["goal_id"] ?? 0)|\($0["status"] ?? "")|\($0["progress_pct"] ?? 0)|\($0["note"] ?? "")" }
        let t = taskPayload(tasks).map { "\($0["title"] ?? "")|\($0["due"] ?? "")" }
        let h = hoursPayload(hours).map { "\($0["hours"] ?? 0)|\($0["description"] ?? "")" } ?? ""
        return (g + ["-"] + t + ["-", h]).joined(separator: "\n")
    }

    /// The lines an offline entry shows for these (Offline entries; `obj` is add_note's body).
    static func readableLines(_ obj: [String: Any]) -> [String] {
        var lines: [String] = []
        for g in (obj["goal_updates"] as? [[String: Any]]) ?? [] {
            let pct = (g["progress_pct"] as? NSNumber)?.stringValue ?? ""
            lines.append("Goal progress: \((g["status"] as? String) ?? ""), \(pct)%")
        }
        for t in (obj["tasks"] as? [[String: Any]]) ?? [] {
            if let title = t["title"] as? String, !title.isEmpty { lines.append("Task: \(title)") }
        }
        if let h = obj["session_hours"] as? [String: Any], let n = h["hours"] as? NSNumber { lines.append("Hours: \(hoursText(n.doubleValue))") }
        return lines
    }
}

// MARK: - Note form rows

/// The note form's rows for the three drafts: one section each, shown only when it has something.
/// Every row's switch says what it does and where the goal stands, in its own name; the fields
/// under it are shown while it is on, each named with its row ("Goal 2 status").
struct SessionUpdateSections: View {
    @Binding var goals: [GenGoalUpdate]
    @Binding var tasks: [GenTask]
    @Binding var hours: SessionHoursDraft?
    /// Why no hours are suggested (they are already logged for that day), when the server says so.
    let hoursNote: String?
    /// The track the note is attached to, where the hours go.
    let hoursTrack: String?
    /// The form's own record of unreadable date text: Save refuses with it (the form's typed.refuses).
    let entries: TypedEntries
    @Environment(\.dynamicTypeSize) private var typeSize

    var body: some View {
        Group {
            if !goals.isEmpty {
                Section {
                    ForEach($goals) { $g in
                        goalRow($g, number: (goals.firstIndex { $0.id == g.id } ?? 0) + 1)
                    }
                } header: { Text("Goal progress from this session").macSectionHeading().accessibilityAddTraits(.isHeader) }
            }
            if !tasks.isEmpty {
                Section {
                    ForEach($tasks) { $t in
                        taskRow($t, number: (tasks.firstIndex { $0.id == t.id } ?? 0) + 1)
                    }
                } header: { Text("Follow-up tasks for you").macSectionHeading().accessibilityAddTraits(.isHeader) }
            }
            if hours != nil || !(hoursNote ?? "").isEmpty {
                Section {
                    if let hoursNote, !hoursNote.isEmpty, hours == nil {
                        Text(hoursNote).font(.callout)
                    }
                    if hours != nil { hoursRows }
                    // 4.49.0: a note that comes with suggested hours is shown under them.
                    if let hoursNote, !hoursNote.isEmpty, hours != nil {
                        Text(hoursNote).font(.callout)
                    }
                } header: { Text("Session hours").macSectionHeading().accessibilityAddTraits(.isHeader) }
            }
        }
    }

    @ViewBuilder private func goalRow(_ g: Binding<GenGoalUpdate>, number: Int) -> some View {
        let goal = g.wrappedValue
        let name = "Record progress on goal \(number): \(goal.goal)"
        VStack(alignment: .leading, spacing: 4) {
            // The goal and where it stands are drawn above the switch and said in its name, so
            // VoiceOver has one stop for the row's heading, not three.
            Text(goal.goal).accessibilityHidden(true)
            Text("\(goal.track). Now \(goal.currentStatus), \(goal.currentPct)%.")
                .font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
            Toggle("Record progress", isOn: g.include)
                .accessibilityLabel(name)
                .helpInLabel("On \(goal.track). Now \(goal.currentStatus), \(goal.currentPct) percent. Recorded when you save the note.", label: name,
                             inputLabels: ["Record progress", "Record progress on goal \(number)"])
                .accessibilityInputLabels(["Record progress", "Record progress on goal \(number)"])
            if goal.include {
                // Choosing Achieved fills in 100, as the goal's own progress sheet does.
                Picker("Goal \(number) status", selection: Binding(get: { g.wrappedValue.status }, set: { new in
                    g.wrappedValue.status = new
                    if new == "Achieved" { g.wrappedValue.pctText = "100" }
                })) {
                    ForEach(goalStatuses, id: \.self) { Text($0).tag($0) }
                }
                .errorField("Goal \(number) status")
                CaptionedField(label: "Goal \(number) percent complete", text: g.pctText, keyboard: .numberPad, errorName: "Goal \(number) percent complete")
                CaptionedField(label: "Goal \(number) progress note", text: g.note, lines: 1...4, errorName: "Goal \(number) progress note")
                    .font(.callout)
            }
        }
    }

    @ViewBuilder private func taskRow(_ t: Binding<GenTask>, number: Int) -> some View {
        let task = t.wrappedValue
        let named = task.title.isEmpty ? "task \(number), untitled" : "task \(number): \(task.title)"
        // At the accessibility text sizes the switch goes below the title, as homework's does.
        let rowLayout = typeSize.isAccessibilitySize
            ? AnyLayout(VStackLayout(alignment: .leading, spacing: 4))
            : AnyLayout(HStackLayout())
        VStack(alignment: .leading, spacing: 4) {
            rowLayout {
                CaptionedField(label: "Task \(number) title", text: t.title, errorName: "Task \(number) title")
                Toggle("Add", isOn: t.include)
                    .fixedSize()
                    .accessibilityLabel("Add \(named)")
                    .helpInLabel("Adds it to your own tasks when you save the note.", label: "Add \(named)", inputLabels: ["Add", "Add task \(number)"])
                    .accessibilityInputLabels(["Add", "Add task \(number)"])
            }
            if task.include {
                TypedDateField("Task \(number) due date", day: t.due, entries: entries, allowsEmpty: true)
                    .font(.callout)
            }
        }
    }

    @ViewBuilder private var hoursRows: some View {
        let draft = hours ?? SessionHoursDraft(hoursText: "", description: "", date: "")
        let day = APIDate.parseDay(draft.date).map { $0.formatted(date: .abbreviated, time: .omitted) } ?? draft.date
        let whereTo = (hoursTrack.map { "on \($0) " } ?? "") + "for \(day)"
        Toggle("Log hours", isOn: Binding(get: { hours?.include ?? false }, set: { hours?.include = $0 }))
            .accessibilityLabel("Log this session's hours")
            .helpInLabel("Logged \(whereTo) when you save the note.", label: "Log this session's hours", inputLabels: ["Log hours", "Log this session's hours"])
            .accessibilityInputLabels(["Log hours", "Log this session's hours"])
        if draft.include {
            CaptionedField(label: "Hours worked", text: Binding(get: { hours?.hoursText ?? "" }, set: { hours?.hoursText = $0 }),
                           keyboard: .decimalPad, hint: "From the recording's length, to the quarter hour.", errorName: "Hours worked")
            CaptionedField(label: "Hours description", text: Binding(get: { hours?.description ?? "" }, set: { hours?.description = $0 }),
                           lines: 1...3, hint: "For the hours on the invoice.", errorName: "Hours description")
        }
    }
}
