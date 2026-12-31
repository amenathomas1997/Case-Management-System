import SwiftUI

struct Goal: Decodable, Identifiable {
    let id: Int
    let specificGoal: String
    let measurableMetric: String
    let focusArea: String?
    let status: String
    let targetDate: String?
    let progressPct: Int?
    private enum CodingKeys: String, CodingKey { case id, specificGoal, measurableMetric, focusArea, status, targetDate, progressPct }
    // Tolerant decode so one malformed goal can't blank the track's goal list.
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        specificGoal = (try? c.decode(String.self, forKey: .specificGoal)) ?? ""
        measurableMetric = (try? c.decode(String.self, forKey: .measurableMetric)) ?? ""
        focusArea = try? c.decodeIfPresent(String.self, forKey: .focusArea)
        status = (try? c.decode(String.self, forKey: .status)) ?? "Not Started"
        targetDate = try? c.decodeIfPresent(String.self, forKey: .targetDate)
        progressPct = try? c.decodeIfPresent(Int.self, forKey: .progressPct)
    }
    /// A goal known from elsewhere (4.37.0: the progress review's goal list), to record progress on.
    init(id: Int, specificGoal: String, status: String, progressPct: Int?) {
        self.id = id; self.specificGoal = specificGoal; self.measurableMetric = ""; self.focusArea = nil
        self.status = status; self.targetDate = nil; self.progressPct = progressPct
    }
}

struct GoalProgressEntry: Decodable, Identifiable {
    var id: String { "\(createdAt)-\(progressPct)" }
    let progressPct: Int
    let status: String
    let note: String?
    let createdAt: String
    let byName: String?
}
struct GoalProgressResponse: Decodable { let history: [GoalProgressEntry] }

struct GoalsResponse: Decodable { let goals: [Goal] }

struct GoalTemplate: Decodable, Identifiable {
    let id: Int
    let category: String
    let specificGoal: String
    let measurableMetric: String
    let focusArea: String?
}

struct GoalTemplatesResponse: Decodable {
    let templates: [GoalTemplate]
    /// Set by a server that searches: further matches exist beyond the 50 sent.
    let more: Bool?
    /// Every template area, for the area picker (nil from a server that predates search).
    let categories: [String]?
}

/// One expense logged on a track (GET expenses). Only an unbilled one can be deleted.
struct TrackExpense: Decodable, Identifiable {
    let id: Int
    let expenseDate: String
    let description: String
    let amount: Double
    let isBilled: Bool
    private enum CodingKeys: String, CodingKey { case id, expenseDate, description, amount, isBilled }
    // Tolerant decode so one odd row can't blank the expense list. A row whose billed flag
    // can't be read counts as billed, so no Delete is offered that the server would refuse.
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        expenseDate = (try? c.decode(String.self, forKey: .expenseDate)) ?? ""
        description = (try? c.decode(String.self, forKey: .description)) ?? ""
        amount = (try? c.decode(Double.self, forKey: .amount))
            ?? (try? c.decode(String.self, forKey: .amount)).flatMap { Double($0) } ?? 0
        if let flag = try? c.decode(Bool.self, forKey: .isBilled) { isBilled = flag }
        else if let number = try? c.decode(Int.self, forKey: .isBilled) { isBilled = number != 0 }
        else { isBilled = true }
    }
}

// Outside the Decodable struct: tests/ios_models.py compiles the app's models on their own.
extension TrackExpense {
    var amountText: String { String(format: "$%.2f", amount) }
    /// Date, amount and description, so each row's Delete can be told apart.
    var summary: String { "\(formatDate(expenseDate)), \(amountText), \(description)" }
}

struct TrackExpensesResponse: Decodable { let expenses: [TrackExpense] }

/// A goal's objective cut to its first few words, so each goal's controls can be told apart
/// without the whole paragraph being read again for every one of them.
func shortGoalText(_ text: String) -> String {
    guard text.count > 40 else { return text }
    let cut = text.prefix(40)
    if let space = cut.lastIndex(of: " ") { return String(cut[..<space]) + "…" }
    return String(cut) + "…"
}

/// Where a track's screen goes (4.44.0, through the stack it is pushed in): the authorization's
/// burn-down and amendment, or a goal's progress history.
enum TrackRoute: Hashable {
    case amendment(Int)
    case goalHistory(Int, String)
}

struct TrackDetailView: View {
    @EnvironmentObject var api: API
    @Environment(\.stackRouter) private var router
    let track: Track
    let clientName: String

    @State private var goals: [Goal] = []
    @State private var error: String?
    @State private var confirmation: String?
    @State private var savingGoals: Set<Int> = []
    @State private var showingAddGoal = false
    @State private var showingExpense = false
    @State private var showingReport = false
    @State private var showingLogHours = false
    @State private var showingVoice = false
    @State private var recordingGoal: Goal?
    /// The status Record progress opens with when it was opened by the status control.
    @State private var recordingStatus: String?
    @State private var trackNotes: [Note] = []
    /// All of the track's notes, from a server that reports it (nil otherwise).
    @State private var trackNotesTotal: Int?
    /// 4.45.0: when the hours or the funds run out at the recent pace (the amendment figures).
    @State private var runOut: TrackRunOut?
    /// Set once each list has loaded, so "No goals yet." / "No notes" is never said before
    /// the answer arrives (or after it failed).
    @State private var goalsLoaded = false
    @State private var notesLoaded = false
    @State private var trackClientId: Int?
    @State private var showingTrackNote = false
    @State private var editingTrackNote: Note?
    /// A locked note being corrected with an addendum (3.0.36).
    @State private var addendumTrackNote: Note?
    /// Hours logged on this track (3.0.46): an unbilled one can be corrected or deleted.
    @State private var workLogs: [WorkLogEntry] = []
    @State private var workLogsLoaded = false
    /// 4.48.3: the hours could not be loaded: said in their own section, with Try again.
    @State private var workLogsFailed = false
    @State private var correctingLog: WorkLogEntry?
    /// Hours entries whose whole description is shown (4.30.0).
    @State private var expandedLogs: Set<Int> = []
    @State private var deletingLog: WorkLogEntry?
    @State private var expenses: [TrackExpense] = []
    @State private var expensesLoaded = false
    /// The expense waiting for the person to confirm its deletion.
    @State private var deletingExpense: TrackExpense?
    @State private var deletingExpenseBusy = false
    /// After a delete takes an expense row away, VoiceOver is put on the row that takes its
    /// place (0: the "No expenses" line) rather than left wherever it lands.
    @AccessibilityFocusState private var focusedExpense: Int?
    /// After a failure, VoiceOver is put on the error banner (see the list's onChange).
    @AccessibilityFocusState private var errorFocused: Bool
    private static let errorRow = "trackError"
    /// The result of a sheet (goal, progress, note, expense, report), said once the sheet has
    /// closed: closing it moves VoiceOver focus, which cut off a message said from inside it.
    @State private var sheetResult: String?
    /// A status picked on a goal's status control, waiting for the person to confirm it.
    @State private var pendingGoalStatus: PendingGoalStatus?
    /// Notes shown in full rather than as a six-line preview.
    @State private var expandedNotes: Set<Int> = []
    /// The goal whose history VoiceOver's History action opened (the visible History link
    /// navigates on its own).
    @State private var historyGoal: Goal?
    /// Edit track (save_track): the sheet, and the authorization as last saved here, shown in
    /// place of the values this screen was opened with.
    @State private var showingEditTrack = false
    @State private var savedTrack: TrackFormValues?
    /// 4.45.0: File › Write a Practice Quiz on the Mac (the sheet is this screen's, since the
    /// quizzes' own row may not be built while it is below the window), and the count that
    /// makes the Practice quizzes section load again once that sheet has closed.
    @State private var showingNewQuiz = false
    @State private var quizReload = 0
    /// The hours logged on the track as last loaded (4.29.0), so the bar follows Log hours,
    /// corrections and deletions made here instead of the figure the screen opened with.
    @State private var liveHoursWorked: Double?
    /// Every entry on the track (4.29.0, the work_logs reply's total); more than are listed
    /// means older entries are on the website only.
    @State private var workLogsTotal: Int?
    /// 4.49.0: "Show more notes" and "Show more hours" (the server sends 50 notes and 200
    /// entries at a time), and the row VoiceOver is put on when more arrive.
    @State private var notesPaging = ShowMore()
    @State private var hoursPaging = ShowMore()
    @AccessibilityFocusState private var focusedNote: Int?
    @AccessibilityFocusState private var focusedLog: Int?
    @Environment(\.dynamicTypeSize) private var typeSize

    struct PendingGoalStatus {
        let goal: Goal
        let status: String
    }

    var body: some View {
        ScrollViewReader { proxy in
            // 4.44.0: on the Mac the burn-down row opens only when asked, never by arrowing onto
            // it (MacNavigation.swift); pushed in the client's (or Search's) stack.
            OpeningList(TrackRoute.self) {
                if let error {
                    ErrorBanner(message: error).listRowSeparator(.hidden)
                        .id(Self.errorRow)
                        .accessibilityFocused($errorFocused)
                }
                if let confirmation {
                    Text(confirmation).font(.callout.weight(.medium)).foregroundStyle(Color.brandTeal)
                        .listRowSeparator(.hidden)
                }
                HeadedSection("Authorization") {
                    LabeledContent("Service", value: savedTrack?.serviceType ?? track.serviceType ?? "Assistive Technology")
                    LabeledContent("Authorization number", value: savedTrack?.authNumber ?? track.authNumber)
                    if let saved = savedTrack {
                        LabeledContent("Funding agency", value: saved.fundingAgency)
                        LabeledContent("Authorized hours", value: hoursSpoken(saved.authorizedHours))
                    }
                    LabeledContent("Status", value: savedTrack?.status ?? track.status)
                    LabeledContent("Rate", value: String(format: "$%.2f per hour", savedTrack?.hourlyRate ?? track.hourlyRate))
                    if let expiration = savedTrack.map({ $0.expirationDate }) ?? track.expirationDate {
                        LabeledContent("Expires", value: formatDate(expiration))
                    }
                    // 4.45.0: when the hours (or the funds) run out at the recent pace, as the
                    // Android app's track screen and the burn-down say it.
                    if let line = ClientParity.runOutLine(date: runOut?.runOut, basis: runOut?.runOutBasis) {
                        Text(line).font(.callout)
                    }
                    Button { showingEditTrack = true } label: { Label("Edit track", systemImage: "pencil") }
                        .helpInLabel("Title, status, program, authorization, rates and dates.", label: "Edit track")
                    // After Edit track, the bar follows the saved authorization, not the one loaded.
                    // 4.29.0: and the hours logged as last loaded.
                    let authorized = savedTrack?.authorizedHours ?? track.authorizedHours
                    let worked = liveHoursWorked ?? track.hoursWorked
                    let recomputed = savedTrack != nil || liveHoursWorked != nil
                    AuthProgressBar(hoursWorked: worked,
                                    authorizedHours: authorized,
                                    hoursRemaining: recomputed ? max(0, authorized - worked) : track.hoursRemaining,
                                    pctUsed: recomputed ? (authorized > 0 ? worked / authorized * 100 : 0) : track.pctUsed)
                }
                goalsSection
                HeadedSection(notesHeader) {
                    if !notesLoaded {
                        if error == nil { ProgressView("Loading notes…") }
                    } else if trackNotes.isEmpty {
                        Text("No notes on this track yet.").foregroundStyle(Color.secondaryText)
                    }
                    ScopedForEach("note", trackNotes) { note in
                        let open = expandedNotes.contains(note.id)
                        VStack(alignment: .leading, spacing: 3) {
                            HStack(alignment: .top) {
                                // The note's text is one element; Edit stays its own (as the expense
                                // rows' Delete does), so the subject is not read twice.
                                VStack(alignment: .leading, spacing: 3) {
                                    Text(note.subject).font(.body.weight(.semibold))
                                    HStack(spacing: 6) {
                                        Text(note.noteType).font(.caption).foregroundStyle(Color.secondaryText)
                                        if let fmt = note.noteFormat, fmt != "free" {
                                            NoteFormatBadge(format: fmt)
                                        }
                                        Text(formatDateTime(note.createdAt)).font(.caption).foregroundStyle(Color.secondaryText)
                                    }
                                    // 4.45.0: who wrote it, as the client record's notes say.
                                    if let author = note.author, !author.isEmpty {
                                        Text("By \(author)").font(.caption).foregroundStyle(Color.secondaryText)
                                    }
                                    // 4.40.0: the website's one line about a session recording.
                                    if let recorded = note.recordingSummary {
                                        Text(recorded).font(.caption).foregroundStyle(Color.secondaryText)
                                    }
                                    // A preview that opens in full (VoiceOver reads the whole note either way).
                                    Text(note.body).font(.callout).lineLimit(open ? nil : 6).readingText()
                                }
                                // The note's one item, read in full, with its buttons the
                                // items after it (the Mac since 4.44.0, the iPhone since 4.45.0,
                                // IP1); the rotor keeps them as a shortcut.
                                .rowSummary(noteSummary(note))
                                .accessibilityFocused($focusedNote, equals: note.id)
                                .onPhoneRow {
                                    $0.accessibilityActions {
                                        if note.canEdit {
                                            Button("Edit note") { editingTrackNote = note }
                                        } else if note.locked {
                                            Button("Add addendum") { addendumTrackNote = note }
                                        }
                                        if mayTruncate(note.body, lines: 6, accessibilitySize: typeSize.isAccessibilitySize) {
                                            Button(open ? "Show less" : "Show full note") {
                                                if open { expandedNotes.remove(note.id) } else { expandedNotes.insert(note.id) }
                                            }
                                        }
                                    }
                                }
                                Spacer()
                                if note.canEdit {
                                    Button { editingTrackNote = note } label: {
                                        Image(systemName: "pencil")
                                            .frame(minWidth: 44, minHeight: 44)
                                            .contentShape(Rectangle())
                                    }
                                    .buttonStyle(.borderless)
                                    .accessibilityLabel("Edit note: \(note.subject)")
                                } else if note.locked {
                                    Button { addendumTrackNote = note } label: {
                                        Image(systemName: "text.badge.plus")
                                            .frame(minWidth: 44, minHeight: 44)
                                            .contentShape(Rectangle())
                                    }
                                    .buttonStyle(.borderless)
                                    .accessibilityLabel("Add addendum to note: \(note.subject)")
                                }
                            }
                            if mayTruncate(note.body, lines: 6, accessibilitySize: typeSize.isAccessibilitySize) {
                                NoteExpandButton(subject: note.subject, open: open) {
                                    if open { expandedNotes.remove(note.id) } else { expandedNotes.insert(note.id) }
                                }
                            }
                            // 4.49.0: "Draft homework from this note" and "Earlier versions (N)".
                            noteCasework(note)
                        }
                        .padding(.vertical, 2)
                    }
                    // 4.49.0: the next 50, on a server that pages them.
                    ShowMoreRow(noun: CaseworkWords.notesNoun, paging: notesPaging) { Task { await loadMoreNotes() } }
                    // The server sends the newest 50 notes on the track: say so rather than imply that
                    // is all of them.
                    if notesLoaded && notesCapped && !notesPaging.more {
                        Text(trackNotesTotal.map { "Showing the latest \(trackNotes.count) of \($0) notes on this track. The rest are on the website's track page." }
                             ?? "Showing the latest \(trackNotes.count) notes on this track. Older ones are on the website's track page.")
                            .font(.callout).foregroundStyle(Color.secondaryText)
                    }
                    if trackClientId != nil {
                        Button { showingTrackNote = true } label: { Label("Add note on this track", systemImage: "square.and.pencil") }
                    }
                }
                hoursSection
                // 4.45.0: the track's practice quizzes (ClientQuizzes.swift); nothing without
                // client access or on a server older than 4.45.0.
                PracticeQuizzesSection(trackId: track.id,
                                       tracks: [QuizTrackChoice(id: track.id, title: savedTrack?.title ?? track.title)],
                                       clientName: clientName, reloadToken: quizReload)
                expensesSection
                // 4.49.0: what Generate invoice would bill, and the button when the server offers it.
                TrackInvoiceSection(trackId: track.id, reloadToken: invoiceToken,
                                    created: { message in
                                        confirmation = message
                                        // The entries it billed can no longer be corrected or deleted: read them again.
                                        Task { await loadWorkLogs(); await loadExpenses() }
                                    },
                                    failed: { message in showFormError(message, in: &error) })
                HeadedSection("Actions") {
                    // Opens with this track chosen (its unsaved entry, if any, comes back with it).
                    if api.can("clients") {
                        Button { showingLogHours = true } label: {
                            Label("Log hours on this track", systemImage: "clock.badge.checkmark")
                        }
                    }
                    // Sending the report needs the 'reports' permission (as on the website).
                    if api.can("reports") {
                        Button { showingReport = true } label: {
                            Label("Email progress report to the vocational rehabilitation (VR) counselor", systemImage: "paperplane")
                        }
                    }
                    // 4.49.0: the website's progress report page for this track, in the app.
                    if api.offersPage("reports") {
                        WebsitePageLink(title: "Training progress report", systemImage: "doc.text", page: "report",
                                        query: ["track": String(track.id)])
                    }
                    Button { showingExpense = true } label: {
                        Label("Log billable expense", systemImage: "dollarsign.circle")
                    }
                    OpenRow(value: TrackRoute.amendment(track.id)) {
                        Label("Authorization burn-down & amendment", systemImage: "chart.line.downtrend.xyaxis")
                    }
                }
            }
            // 4.49.0: the track's website pages and their files open from this screen.
            .websitePages()
            // 4.49.0: a note's earlier versions and a new invoice open from this screen.
            .caseworkScreens()
            .routeDestination(for: TrackRoute.self) { route in
                switch route {
                case .amendment(let id): AmendmentView(trackId: id)
                case .goalHistory(let id, let text): GoalHistoryView(goalId: id, goalText: text)
                }
            }
            // The banner is the list's first row: a failed goal status, expense delete or reload from
            // further down would otherwise leave it off screen, where a List never draws it (or says
            // it). Scrolled into view once it exists, then VoiceOver is put on it.
            .onValueChange(of: error) { message in
                guard let message else { return }
                claimFormErrorFocus(message)   // VoiceOver is put on the banner, which reads it
                DispatchQueue.main.async { withAnimation(A11y.isReduceMotionEnabled ? nil : .default) { proxy.scrollTo(Self.errorRow, anchor: .top) } }
                Task { @MainActor in
                    try? await Task.sleep(nanoseconds: 400_000_000)
                    errorFocused = true
                }
            }
        }
        .navigationTitle(savedTrack?.title ?? track.title)
        .toolbar {
            // The assistant opened here knows which client and track are on screen.
            if api.aiHas("voice") && api.can("clients") {
                ToolbarItem(placement: .primaryAction) {
                    Button { showingVoice = true } label: { Label("Voice assistant", systemImage: "mic.fill") }
                        .macHelp("Voice assistant")
                        .disabled(trackClientId == nil)
                }
            }
            ToolbarItem(placement: .secondaryAction) {
                Button { showingEditTrack = true } label: { Label("Edit track", systemImage: "pencil") }
                    .macHelp("Edit track")
            }
        }
        // The Actions menu (4.45.0, MC9).
        .macCommands([MacCommand("Edit Track", key: "e") { showingEditTrack = true }]
                     + (api.aiHas("voice") && api.can("clients")
                        ? [MacCommand("Voice Assistant", enabled: trackClientId != nil) { showingVoice = true }] : []))
        #if os(macOS)
        // File › Write a Practice Quiz (Command-N) while a track is in front (4.45.0): the
        // command carries its button's own words ("Write a practice quiz"; round 1, W10).
        .macNewCommand("Write a Practice Quiz", enabled: api.quizzesOffered) { showingNewQuiz = true }
        #endif
        // The practice quizzes section opens its sheet through the screen's one sheet, not from
        // its own rows (round 1, IC-1).
        .screenSheets()
        .sheet(isPresented: $showingNewQuiz, onDismiss: {
            announceSheetResult()
            quizReload += 1
        }) {
            QuizSheet(start: .write, trackId: track.id,
                      tracks: [QuizTrackChoice(id: track.id, title: savedTrack?.title ?? track.title)],
                      clientName: clientName, draftScope: "track-\(track.id)") { message in sheetDone(message) }
        }
        .sheet(isPresented: $showingVoice) {
            VoiceView(context: trackClientId.map {
                VoiceContext(clientId: $0, clientName: clientName, trackId: track.id, trackTitle: track.title)
            })
        }
        .sheet(isPresented: $showingEditTrack, onDismiss: announceSheetResult) {
            TrackEditSheet(trackId: track.id, clientId: nil, clientName: clientName) { message, saved in
                if let saved { savedTrack = saved }
                sheetDone(message)
            }
        }
        .pushedDestination(isPresented: Binding(get: { historyGoal != nil }, set: { if !$0 { historyGoal = nil } })) {
            if let goal = historyGoal {
                GoalHistoryView(goalId: goal.id, goalText: goal.specificGoal)
            }
        }
        .sheet(item: $correctingLog, onDismiss: announceSheetResult) { log in
            CorrectLogSheet(entry: log) { message in
                sheetResult = message
                Task { await loadWorkLogs() }
            }
        }
        .confirmationDialog("Delete the entry \(deletingLog?.summary ?? "")? It moves to the trash, where an administrator can restore it for 30 days.",
                            isPresented: Binding(get: { deletingLog != nil }, set: { if !$0 { deletingLog = nil } }),
                            titleVisibility: .visible, presenting: deletingLog) { log in
            Button("Delete entry", role: .destructive) { Task { await deleteLog(log) } }
            Button("Cancel", role: .cancel) {}
        }
        .confirmationDialog("Delete the expense \(deletingExpense?.summary ?? "")? It moves to the trash, where an administrator can restore it for 30 days.",
                            isPresented: Binding(get: { deletingExpense != nil }, set: { if !$0 { deletingExpense = nil } }),
                            titleVisibility: .visible, presenting: deletingExpense) { expense in
            Button("Delete expense", role: .destructive) { Task { await deleteExpense(expense) } }
            Button("Cancel", role: .cancel) {}
        }
        // A status change rewrites the goal's recorded percent (Achieved is 100%, Not Started 0%)
        // and adds a history entry, so it is confirmed rather than saved by one stray tap; reopening
        // an achieved goal opens Record progress only when the person asks for it here.
        .confirmationDialog(goalStatusQuestion,
                            isPresented: Binding(get: { pendingGoalStatus != nil }, set: { if !$0 { pendingGoalStatus = nil } }),
                            titleVisibility: .visible, presenting: pendingGoalStatus) { pending in
            if pending.goal.status == "Achieved" && pending.status == "In Progress" {
                Button("Record progress") {
                    recordingStatus = pending.status
                    recordingGoal = pending.goal
                }
            } else {
                Button("Mark \(pending.status)") { saveGoalStatus(pending.goal, pending.status) }
            }
            Button("Keep \(pending.goal.status)", role: .cancel) {}
        }
        .screenRefreshable { await load() }
        .task { await load() }
        // Each sheet hands back what to tell the person: shown here, and said once it has closed.
        .sheet(isPresented: $showingTrackNote, onDismiss: announceSheetResult) {
            if let cid = trackClientId {
                AddNoteSheet(clientId: cid, clientName: clientName, tracks: [track], initialTrackId: track.id, existing: nil) { message in
                    sheetDone(message); Task { await load() }
                }
            }
        }
        .sheet(item: $editingTrackNote, onDismiss: announceSheetResult) { note in
            if let cid = trackClientId {
                AddNoteSheet(clientId: cid, tracks: [track], existing: note) { message in
                    sheetDone(message); Task { await load() }
                }
            }
        }
        .sheet(item: $addendumTrackNote, onDismiss: announceSheetResult) { note in
            if let cid = trackClientId {
                AddNoteSheet(clientId: cid, tracks: [track], existing: nil, addendumTo: note) { message in
                    sheetDone(message); Task { await load() }
                }
            }
        }
        // The form says its own results and stays open for another entry.
        // 4.29.0: the hours list and bar are reloaded when it closes, so new entries are heard.
        .sheet(isPresented: $showingLogHours, onDismiss: { Task { await loadWorkLogs() } }) {
            LogHoursView(initialTrackId: track.id)
        }
        .sheet(isPresented: $showingAddGoal, onDismiss: announceSheetResult) {
            AddGoalSheet(trackId: track.id) { sheetDone("Goal added."); Task { await load() } }
        }
        .sheet(isPresented: $showingExpense, onDismiss: announceSheetResult) {
            ExpenseSheet(trackId: track.id) { message in sheetDone(message); Task { await loadExpenses() } }
        }
        .sheet(isPresented: $showingReport, onDismiss: announceSheetResult) {
            SendReportSheet(trackId: track.id, clientName: clientName) { message in sheetDone(message) }
        }
        .sheet(item: $recordingGoal, onDismiss: announceSheetResult) { goal in
            GoalProgressSheet(goal: goal, initialStatus: recordingStatus) { message in sheetDone(message); Task { await load() } }
        }
    }

    /// track_notes sends at most the newest 50.
    private var notesCapped: Bool {
        if let total = trackNotesTotal { return total > trackNotes.count }
        return trackNotes.count >= 50
    }

    private var notesHeader: String {
        guard notesLoaded else { return "Case notes for this track" }
        // 4.49.0: with more to show, how many are listed of how many there are.
        if notesPaging.more { return CaseworkWords.counted(CaseworkWords.trackNotesHeading, shown: trackNotes.count, total: trackNotesTotal) }
        if notesCapped { return "Case notes for this track (latest \(trackNotes.count)\(trackNotesTotal.map { " of \($0)" } ?? ""))" }
        return "Case notes for this track (\(trackNotes.count))"
    }

    private func sheetDone(_ message: String) {
        confirmation = message
        sheetResult = message
    }

    /// 4.49.0: a note's casework buttons (its own function, to keep the body quick to type-check).
    private func noteCasework(_ note: Note) -> some View {
        NoteCaseworkButtons(note: note, track: track,
                            failed: { message in showFormError(message, in: &error) },
                            assigned: { message in sheetDone(message) },
                            closed: { announceSheetResult() })
    }

    /// 4.49.0: changes when the track's hours or expenses do, so the Invoice group reads its figures again.
    private var invoiceToken: String {
        "\(workLogsTotal ?? workLogs.count)-\(expenses.count)-\(liveHoursWorked ?? -1)"
    }

    /// 4.49.0: the next 50 notes of the track (track_notes with notes_offset).
    private func loadMoreNotes() async {
        guard notesPaging.begin() else { return }
        let token = notesPaging.token
        do {
            let r: TrackNotesResponse = try await api.call("track_notes", query: ["track_id": String(track.id), "notes_offset": String(notesPaging.next)])
            guard notesPaging.token == token else { return }
            let fresh = ShowMore.fresh(r.notes, known: trackNotes)
            trackNotes += fresh
            trackNotesTotal = r.notesTotal ?? trackNotesTotal
            let listed = (r.notesOffset ?? notesPaging.next) + r.notes.count
            notesPaging.ended(more: (trackNotesTotal ?? 0) > listed, count: r.notes.count, offset: r.notesOffset)
            showedMore(fresh.count) { focusedNote = fresh.first?.id }
        } catch {
            guard notesPaging.token == token else { return }
            showMoreFailed(&notesPaging, error)
        }
    }

    /// 4.49.0: the next page of the hours logged (work_logs with offset).
    private func loadMoreHours() async {
        guard hoursPaging.begin() else { return }
        let token = hoursPaging.token
        do {
            let r: WorkLogsResponse = try await api.call("work_logs", query: ["track_id": String(track.id), "offset": String(hoursPaging.next)])
            guard hoursPaging.token == token else { return }
            let fresh = ShowMore.fresh(r.logs, known: workLogs)
            workLogs += fresh
            workLogsTotal = r.total ?? workLogsTotal
            hoursPaging.ended(more: r.more, count: r.logs.count, offset: r.offset)
            showedMore(fresh.count) { focusedLog = fresh.first?.id }
        } catch {
            guard hoursPaging.token == token else { return }
            showMoreFailed(&hoursPaging, error)
        }
    }

    private func announceSheetResult() {
        if let message = sheetResult { announceAfterDismiss(message) }
        sheetResult = nil
    }

    /// A goal row as VoiceOver reads it: position, objective, how it is measured, target,
    /// then progress and status.
    private func goalSummary(_ goal: Goal) -> String {
        var parts = ["\(goalPosition(goal)): \(goal.specificGoal)"]
        if !goal.measurableMetric.isEmpty { parts.append("Measured by: \(goal.measurableMetric)") }
        if let target = goal.targetDate { parts.append("Target: \(formatDate(target))") }
        parts.append("\(goal.progressPct ?? 0) percent, \(goal.status)")
        return parts.joined(separator: ". ")
    }

    /// A track note as VoiceOver reads it: subject, type, format, date, then the whole text.
    private func noteSummary(_ note: Note) -> String {
        var parts = [note.subject, note.noteType]
        if let fmt = note.noteFormat, fmt != "free" { parts.append("Format: \(noteFormatDescription(fmt))") }
        parts.append(formatDateTime(note.createdAt) + ((note.author ?? "").isEmpty ? "" : ", by \(note.author!)"))
        if let recorded = note.recordingSummary { parts.append(recorded) }
        parts.append(note.body)
        return parts.joined(separator: ". ")
    }

    /// "Goal 2 of 5": the position the user hears in the list, not the database id.
    private func goalPosition(_ goal: Goal) -> String {
        guard let i = goals.firstIndex(where: { $0.id == goal.id }) else { return "Goal" }
        return "Goal \(i + 1) of \(goals.count)"
    }

    private var goalStatusQuestion: String {
        guard let pending = pendingGoalStatus else { return "" }
        let short = "\(goalPosition(pending.goal)): \(shortGoalText(pending.goal.specificGoal))"
        let pct = pending.goal.progressPct ?? 0
        switch pending.status {
        case "Achieved": return "Mark “\(short)” achieved? Its progress is recorded as 100%."
        case "Not Started": return "Mark “\(short)” Not Started? Its progress is reset from \(pct)% to 0%."
        default:
            return pending.goal.status == "Achieved"
                ? "Reopen “\(short)”? Record progress opens so you can enter how complete it is now."
                : "Mark “\(short)” In Progress? Its progress stays at \(pct)%."
        }
    }

    /// The control shows the saved status; picking another asks first (see the dialog).
    private func statusBinding(for goal: Goal) -> Binding<String> {
        Binding(
            get: { goal.status },
            set: { newValue in
                guard !savingGoals.contains(goal.id), newValue != goal.status else { return }
                pendingGoalStatus = PendingGoalStatus(goal: goal, status: newValue)
            }
        )
    }

    private func saveGoalStatus(_ goal: Goal, _ newValue: String) {
        guard !savingGoals.contains(goal.id) else { return }
        savingGoals.insert(goal.id)
        Task {
            defer { savingGoals.remove(goal.id) }
            confirmation = nil
            error = nil
            do {
                let _: OKResponse = try await api.call("update_goal", body: ["id": goal.id, "status": newValue])
                confirmation = newValue == "Achieved" ? "Goal marked achieved 🎉" : "Goal updated."
                announce(confirmation!)
                await load()
            } catch {
                showFormError(error.localizedDescription, in: &self.error)
            }
        }
    }

    private func load() async {
        do {
            error = nil
            let response: GoalsResponse = try await api.call("goals", query: ["track_id": String(track.id)])
            goals = response.goals
            goalsLoaded = true
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
        // Preserve already loaded notes while making a failed refresh visible.
        do {
            let r: TrackNotesResponse = try await api.call("track_notes", query: ["track_id": String(track.id)])
            trackNotes = r.notes
            trackNotesTotal = r.notesTotal
            trackClientId = r.clientId
            notesLoaded = true
            // 4.49.0: more can be shown where the server pages the track's notes.
            notesPaging = ShowMore(more: api.serverAtLeast(4, 49) && (r.notesTotal ?? 0) > r.notes.count,
                                   count: r.notes.count, offset: r.notesOffset)
        } catch {
            // The same failure as the goals' (no connection, say) is not said twice.
            if self.error != error.localizedDescription { showFormError(error.localizedDescription, in: &self.error) }
        }
        await loadExpenses()
        await loadWorkLogs()
        // 4.45.0: the projected run-out, from the burn-down's own figures. Left out when it
        // cannot be read (no connection, a track with no authorization): never an error here.
        if let reply: TrackRunOut = try? await api.call("amendment", query: ["track": String(track.id)]) { runOut = reply }
    }

    /// Hours logged on this track, each correctable or deletable while unbilled (3.0.46). Its
    /// The track's SMART goals (its own property, to keep the body quick to type-check).
    @ViewBuilder private var goalsSection: some View {
        HeadedSection(goalsLoaded ? "SMART goals (\(goals.count))" : "SMART goals") {
            if !goalsLoaded {
                if error == nil { ProgressView("Loading goals…") }
            } else if goals.isEmpty {
                Text("No goals yet.").foregroundStyle(Color.secondaryText)
            }
            ScopedForEach("goal", goals) { goal in
                let short = "\(goalPosition(goal)): \(shortGoalText(goal.specificGoal))"
                VStack(alignment: .leading, spacing: 4) {
                    VStack(alignment: .leading, spacing: 4) {
                        Text(goal.specificGoal).font(.body.weight(.medium))
                        Text(goal.measurableMetric).font(.callout).foregroundStyle(Color.secondaryText)
                        if let target = goal.targetDate {
                            Text("Target: \(formatDate(target))").font(.caption).foregroundStyle(Color.secondaryText)
                        }
                    }
                    // The goal is one item, read in full; its controls are items after it (the
                    // Mac since 4.44.0, the iPhone since 4.45.0, IP1: there every control was
                    // only on the Actions rotor). The rotor keeps them as a shortcut (a status
                    // change still asks first, as the status control does).
                    .rowSummary(goalSummary(goal))
                    .onPhoneRow {
                        $0.accessibilityActions {
                            Button("Record progress") { recordingStatus = nil; recordingGoal = goal }
                            if !savingGoals.contains(goal.id) {
                                ForEach(goalStatuses.filter { $0 != goal.status }, id: \.self) { status in
                                    Button("Mark \(status)") { statusBinding(for: goal).wrappedValue = status }
                                }
                            }
                            Button("History") { if let router { router.open(TrackRoute.goalHistory(goal.id, goal.specificGoal)) } else { historyGoal = goal } }
                        }
                    }
                    let pct = goal.progressPct ?? 0
                    ProgressView(value: Double(pct), total: 100) {
                        Text("\(pct)% · \(goal.status)").font(.caption).foregroundStyle(Color.secondaryText)
                    }
                    // Each control names its goal briefly: the full objective is the text just
                    // above, and the Buttons rotor and Voice Control still tell goals apart.
                    .accessibilityLabel("Progress, \(short)")
                    .accessibilityValue("\(pct) percent, \(goal.status)")
                    // The goal's stop just above already ends with the percent and status: on
                    // the iPhone the bar is not one more stop per goal (4.45.0, IP1).
                    .onPhoneRow { $0.accessibilityHidden(true) }
                    // The name and the help are the picker's own title (PickerTitle): said once
                    // with the choice when it is a menu (the largest text sizes), and the name
                    // of the group of segments otherwise (round 1, WI1).
                    Picker(selection: statusBinding(for: goal)) {
                        ForEach(goalStatuses, id: \.self) { Text($0) }
                    } label: {
                        PickerTitle("Status, \(short)", help: "Asks before saving: a new status changes the recorded progress.")
                    }
                    .modifier(SegmentedUnlessLargeText(spokenName: "Status, \(short), Asks before saving: a new status changes the recorded progress."))
                    .disabled(savingGoals.contains(goal.id))
                    // Body-size text and 44-point targets (caption-size controls were about 16 points tall).
                    HStack {
                        Button { recordingStatus = nil; recordingGoal = goal } label: {
                            Label("Record progress", systemImage: "chart.line.uptrend.xyaxis")
                                .frame(minHeight: 44).contentShape(Rectangle())
                        }
                        .buttonStyle(.borderless)
                        .accessibilityLabel("Record progress, \(short)")
                        .accessibilityInputLabels(["Record progress", "Record progress, \(short)"])
                        Spacer()
                        OpenButton(value: TrackRoute.goalHistory(goal.id, goal.specificGoal)) {
                            Text("History").frame(minWidth: 44, minHeight: 44).contentShape(Rectangle())
                        }
                        .accessibilityLabel("History, \(short)")
                        .accessibilityInputLabels(["History", "History, \(short)"])
                    }
                }
                .padding(.vertical, 3)
            }
            Button { showingAddGoal = true } label: { Label("Add goal", systemImage: "plus") }
        }
    }

    /// Billable expenses on this track (its own property, to keep the body quick to type-check).
    @ViewBuilder private var expensesSection: some View {
        HeadedSection(expensesLoaded ? "Billable expenses (\(expenses.count))" : "Billable expenses") {
            if !expensesLoaded {
                if error == nil { ProgressView("Loading expenses…") }
            } else if expenses.isEmpty {
                Text("No expenses logged on this track.").foregroundStyle(Color.secondaryText)
                    .accessibilityFocused($focusedExpense, equals: 0)
            }
            ScopedForEach("expense", expenses) { expense in
                HStack {
                    VStack(alignment: .leading, spacing: 2) {
                        Text("\(expense.amountText) · \(expense.description)").font(.body)
                        // Billed or not is said in words, not shown by the Delete button alone.
                        Text("\(formatDate(expense.expenseDate)) · \(expense.isBilled ? "On an invoice" : "Not yet billed")")
                            .font(.caption).foregroundStyle(Color.secondaryText)
                    }
                    .rowSummary(expenseSpoken(expense))
                    .accessibilityFocused($focusedExpense, equals: expense.id)
                    .onPhoneRow {
                        $0.accessibilityActions {
                            if !expense.isBilled && !deletingExpenseBusy {
                                Button("Delete expense", role: .destructive) { deletingExpense = expense }
                            }
                        }
                    }
                    Spacer()
                    // An expense already on an invoice stays (the invoice totals would no longer match).
                    if !expense.isBilled {
                        // The darker alert red (system red text was 3.5:1), on a 44-point target.
                        Button(role: .destructive) { deletingExpense = expense } label: {
                            Text("Delete").foregroundStyle(Color.alertRed)
                                .frame(minWidth: 44, minHeight: 44).contentShape(Rectangle())
                        }
                        .buttonStyle(.borderless)
                        .disabled(deletingExpenseBusy)
                        .accessibilityLabel("Delete expense: \(expense.summary)")
                        .accessibilityInputLabels(["Delete", "Delete expense"])
                    }
                }
                .padding(.vertical, 2)
                // VoiceOver: the expense is one stop and Delete (which asks first) the button
                // after it, on the iPhone as on the Mac (4.45.0, IP1); also on the Actions rotor.
            }
        }
    }

    /// What VoiceOver reads for an expense: amount, description, date and whether it is billed.
    private func expenseSpoken(_ expense: TrackExpense) -> String {
        "\(expense.amountText), \(expense.description). \(formatDate(expense.expenseDate)). \(expense.isBilled ? "On an invoice" : "Not yet billed")"
    }

    /// own property: inside the screen's body it made the expression too slow to type-check.
    @ViewBuilder private var hoursSection: some View {
        HeadedSection(!workLogsLoaded ? "Hours logged"
                : hoursPaging.more ? CaseworkWords.counted("Hours logged", shown: workLogs.count, total: workLogsTotal)
                : (workLogsTotal ?? 0) > workLogs.count ? "Hours logged (latest \(workLogs.count) of \(workLogsTotal ?? 0))"
                : "Hours logged (\(workLogs.count))") {
            if workLogsLoaded && workLogs.isEmpty {
                Text("No hours logged on this track.").foregroundStyle(Color.secondaryText)
            }
            if !workLogsLoaded && workLogsFailed {
                Text("The hours logged could not be loaded.")
                Button("Try again") { Task { await loadWorkLogs() } }
                    .accessibilityLabel("Try again: load the hours logged")
            }
            if workLogsLoaded, !hoursPaging.more, let total = workLogsTotal, total > workLogs.count {
                Text("Older entries are on the track's page on the website.").font(.callout).foregroundStyle(Color.secondaryText)
            }
            ScopedForEach("hours", workLogs) { log in
                let open = expandedLogs.contains(log.id)
                // Two lines of the description, or all of it at the accessibility text sizes or
                // when opened with Show full description (4.30.0: the rest could not be seen).
                let cut = !typeSize.isAccessibilitySize && mayTruncate(log.description, lines: 2, accessibilitySize: false)
                VStack(alignment: .leading, spacing: 2) {
                    VStack(alignment: .leading, spacing: 2) {
                        Text(log.summary).font(.body)
                        Text(log.description).font(.caption).foregroundStyle(Color.secondaryText)
                            .lineLimit(cut && !open ? 2 : nil)
                    }
                    // On the Mac (4.44.0) the entry is one item (its whole description), its
                    // buttons items beside it.
                    .rowSummary(log.summary + ". " + log.description)
                    .accessibilityFocused($focusedLog, equals: log.id)
                    .onPhoneRow {
                        $0.accessibilityActions {
                            if !log.isBilled {
                                Button("Correct hours or miles") { correctingLog = log }
                                Button("Delete entry", role: .destructive) { deletingLog = log }
                            }
                        }
                    }
                    .onMac { $0.contextMenu {
                        if !log.isBilled {
                            Button("Correct hours or miles") { correctingLog = log }
                            Button("Delete entry", role: .destructive) { deletingLog = log }
                        }
                    } }
                    if cut {
                        let visible = open ? "Show less" : "Show full description"
                        Button {
                            if open { expandedLogs.remove(log.id) } else { expandedLogs.insert(log.id) }
                        } label: {
                            Text(visible).frame(minHeight: 44).contentShape(Rectangle())
                        }
                        .font(.callout).buttonStyle(.borderless)
                        .accessibilityLabel(open ? "Show less of the entry \(log.summary)" : "Show full description: \(log.summary)")
                        .accessibilityInputLabels([visible])
                    }
                    // Visible buttons (4.30.0): Correct and Delete were only in the long-press
                    // menu and on the Actions rotor.
                    if !log.isBilled {
                        let layout = typeSize.isAccessibilitySize
                            ? AnyLayout(VStackLayout(alignment: .leading, spacing: 8))
                            : AnyLayout(HStackLayout(spacing: 8))
                        layout {
                            Button { correctingLog = log } label: {
                                Label("Correct", systemImage: "pencil")
                            }
                            .accessibilityLabel("Correct hours or miles: \(log.summary)")
                            .accessibilityInputLabels(["Correct", "Correct hours"])
                            Button(role: .destructive) { deletingLog = log } label: {
                                Label("Delete", systemImage: "trash")
                            }.destructiveTint()
                            .tint(Color.alertRed)
                            .accessibilityLabel("Delete entry: \(log.summary)")
                            .accessibilityInputLabels(["Delete", "Delete entry"])
                        }
                        .borderedButton()   // the destructive one keeps destructiveTint (the style leaves that role alone)
                        .controlSize(.largeTarget)
                        .padding(.top, 4)
                    }
                    // 4.49.0: the client's signature on a signed entry, asked for each time.
                    if log.hasSignature && api.serverAtLeast(4, 49) {
                        WorkLogSignatureButton(logId: log.id, entry: log.summary)
                    }
                }
                .padding(.vertical, 2)
                // The entry's words are one stop (its whole description) and Correct and Delete
                // (each asking first) the buttons after it, on the iPhone as on the Mac (4.45.0,
                // IP1: with VoiceOver they were only on the Actions rotor). The rotor and the
                // long-press menu keep them too.
                .onPhoneRow {
                    $0.contextMenu {
                            if !log.isBilled {
                                Button("Correct hours or miles") { correctingLog = log }
                                Button("Delete entry", role: .destructive) { deletingLog = log }
                            }
                        }
                }
            }
            // 4.49.0: the next page of entries.
            ShowMoreRow(noun: "hours", paging: hoursPaging) { Task { await loadMoreHours() } }
        }
    }

    private func loadWorkLogs() async {
        do {
            let r: WorkLogsResponse = try await api.call("work_logs", query: ["track_id": String(track.id)])
            workLogs = r.logs
            workLogsTotal = r.total
            hoursPaging = ShowMore(more: r.more, count: r.logs.count, offset: r.offset)
            workLogsLoaded = true
            workLogsFailed = false
            // The track's hours logged (4.29.0): the sum of its entries when all are listed (as
            // the server's own total is), else the track as the client record reports it now.
            let complete = r.total.map { $0 <= r.logs.count } ?? (r.logs.count < (r.limit ?? 200))
            if complete {
                liveHoursWorked = r.logs.reduce(0) { $0 + $1.hours }
            } else if let cid = trackClientId,
                      let detail: ClientDetail = try? await api.call("client", query: ["id": String(cid)]),
                      let now = detail.tracks.first(where: { $0.id == track.id }) {
                liveHoursWorked = now.hoursWorked
            }
        } catch {
            workLogsFailed = true
            if self.error == nil { showFormError(error.localizedDescription, in: &self.error) }
        }
    }

    private func deleteLog(_ log: WorkLogEntry) async {
        error = nil; confirmation = nil
        do {
            let r: TaskSaveResult = try await api.call("delete_log", body: ["id": log.id])
            confirmation = r.message ?? "Entry deleted."
            await loadWorkLogs()
            announce(confirmation ?? "")
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    /// Leaves an error already on screen in place (a refused delete says more than a failed reload).
    private func loadExpenses() async {
        do {
            let r: TrackExpensesResponse = try await api.call("expenses", query: ["track_id": String(track.id)])
            expenses = r.expenses
            expensesLoaded = true
        } catch {
            if self.error == nil { showFormError(error.localizedDescription, in: &self.error) }
        }
    }

    private func deleteExpense(_ expense: TrackExpense) async {
        deletingExpenseBusy = true
        defer { deletingExpenseBusy = false }
        confirmation = nil
        error = nil
        // The row shown in its place: the next one, else the one before it.
        let index = expenses.firstIndex(where: { $0.id == expense.id })
        let rest = expenses.filter { $0.id != expense.id }
        let next = index.flatMap { rest.isEmpty ? nil : rest[min($0, rest.count - 1)].id }
        var message: String?
        do {
            let _: OKResponse = try await api.call("delete_expense", body: ["id": expense.id])
            message = "Expense of \(expense.amountText) on \(formatDate(expense.expenseDate)) moved to the trash."
            confirmation = message
        } catch {
            // The server says why: not found (already deleted), or already on an invoice.
            showFormError(error.localizedDescription, in: &self.error)
        }
        // Either way the list shows what the server now holds.
        await loadExpenses()
        // The deleted row took the Delete button VoiceOver was on with it: VoiceOver is put on
        // the row in its place, then the result is said (said before, it was cut off).
        guard let message else { return }
        try? await Task.sleep(nanoseconds: 150_000_000)   // let the reloaded rows appear first
        if let next, expenses.contains(where: { $0.id == next }) { focusedExpense = next }
        else if expenses.isEmpty && expensesLoaded { focusedExpense = 0 }
        announceAfterDismiss(message)
    }
}

struct TrackNotesResponse: Decodable {
    let clientId: Int
    let notes: [Note]
    /// All of the track's notes (`notes` holds the newest 50); nil from a server that does not report it.
    var notesTotal: Int?
    /// 4.49.0: where this page starts (track_notes with notes_offset); nil from an older server.
    var notesOffset: Int?
}

/// Authorization burn-down with a counselor amendment letter (web v2.52 parity).
struct AmendmentView: View {
    @EnvironmentObject var api: API
    let trackId: Int
    @State private var data: AmendmentResponse?
    /// The counselor email on file waits for staff to confirm it on the client's record, so the
    /// letter is not offered for emailing to it (see AmendmentReply).
    @State private var counselorUnconfirmed = false
    @State private var letter = ""
    /// The letter as the server last supplied it, to tell whether the person has edited it.
    @State private var serverLetter = ""
    @State private var confirmingRedraft = false
    @State private var error: String?
    @State private var aiBusy = false
    /// 4.37.0 (S13): the website's separate box. An edited letter is kept; the AI draft is shown
    /// below it, and can be used as the letter (the person's letter can then be put back).
    @State private var aiDraftText: String?
    @State private var letterBeforeDraft: String?
    /// An AI letter replaced the filled-in one: a reload keeps it.
    @State private var aiLetterKept = false
    /// Record the request as sent (amendment_request.php's form).
    @State private var sentOn = Date()
    @State private var sentTo = ""
    @State private var sentToFilled = false
    @State private var extraHours = ""
    @State private var extraDollars = ""
    @State private var asksNewEnd = false
    @State private var newEnd = Date()
    @State private var recording = false
    @State private var recordIdem = IdemKey()
    @State private var recordNote: String?
    /// The reply being recorded for each awaiting request: its status, date and note.
    @State private var replyStatus: [Int: String] = [:]
    @State private var replyDate: [Int: Date] = [:]
    @State private var replyNote: [Int: String] = [:]
    @State private var replying: Int?
    /// The date boxes' unreadable text (4.43.0): Record request as sent refuses its own, and
    /// each Record reply its row's.
    @State private var requestDates = TypedEntries()
    @State private var replyDates = TypedEntries()
    /// The approved change to enter on the track: the request and the reason to prefill.
    @State private var enteringChange: AmendmentChange?
    @State private var reasonPrefills: [Int: String] = [:]
    @State private var sheetResult: String?

    /// A 4.37.0 server: it keeps an edited letter and sends the AI draft separately, and has the
    /// request history.
    private var recordsRequests: Bool { data?.history != nil }

    var body: some View {
        ErrorFocusForm(inNavigationStack: true, error: error) {
            if let d = data {
                // When mileage and expenses use the funds up before the hours, the server's run-out
                // date and the letter are about funds: the figures here say the same.
                let byFunds = d.fundsLimit == true && d.suggestFunds != nil
                HeadedSection("Burn-down") {
                    LabeledContent("Hours used", value: String(format: "%.2f of %.2f hours (%d%%)", d.worked, d.authorized, d.pct))
                    LabeledContent("Hours remaining", value: String(format: "%.2f hours", d.remaining))
                    if let auth = d.fundsAuthorized, auth > 0, let used = d.fundsUsed, let left = d.fundsRemaining {
                        LabeledContent("Funds used", value: "\(money(used)) of \(money(auth))" + (d.fundsPct.map { " (\($0)%)" } ?? ""))
                        LabeledContent("Funds remaining", value: money(left))
                    }
                    if byFunds {
                        Text("The authorized funds, not the hours, are the limit: mileage and expenses are using them up faster, so they run out before the hours do.")
                            .font(.callout)
                        if let spend = d.weeklySpend, spend > 0 { LabeledContent("Recent spending", value: "\(money(spend)) per week") }
                    } else if d.weeklyRate > 0 {
                        LabeledContent("Recent pace", value: String(format: "%.2f hours per week", d.weeklyRate))
                    }
                    if let r = d.runOut { LabeledContent(byFunds ? "Projected run-out of funds" : "Projected run-out of hours", value: r) }
                    if let e = d.expiration { LabeledContent(d.expired == true ? "Expired on" : "Expires", value: e) }
                    if d.expired == true { Text("The authorization has already expired, so no run-out date is projected.").font(.callout) }
                    LabeledContent("Suggested top-up", value: byFunds
                                   ? "\(money(d.suggestFunds ?? 0)) in additional authorized funds"
                                   : "\(d.suggestAdd) hours")
                }
                HeadedSection("Amendment request letter") {
                    if !d.aiNote.isEmpty { Text(d.aiNote).font(.caption).foregroundStyle(Color.secondaryText) }
                    ParagraphField("Letter", text: $letter, lines: 8...30, caption: false)
                        .errorField("Letter")
                    if api.aiHas("draft") {
                        // A 4.37.0 server keeps an edited letter and sends its draft separately;
                        // an older one replaces the letter, so an edited one is asked about first.
                        Button {
                            if letter != serverLetter && !recordsRequests { confirmingRedraft = true } else { Task { await draftAI() } }
                        } label: {
                            Label(aiBusy ? "Drafting…" : "Draft with AI", systemImage: "sparkles")
                        }.disabled(aiBusy)
                    }
                    if let restore = letterBeforeDraft {
                        Button("Restore my letter") {
                            letter = restore; letterBeforeDraft = nil
                            announce("Your letter is back.")
                        }
                    }
                    // Only to a counselor email staff have confirmed: one typed into the public
                    // referral form may not be the counselor's, and the letter names the client.
                    if counselorUnconfirmed {
                        Text("Counselor email not confirmed — confirm it on the client's profile before emailing this letter.")
                            .font(.callout)
                    } else if let email = d.counselorEmail, !email.isEmpty {
                        let subject = "Authorization amendment request — \(d.client)"
                        if let url = mailtoURL(email, subject: subject, body: letter) {
                            Link(destination: url) { Label("Email counselor", systemImage: "paperplane") }
                        }
                    }
                    // The letter names the client: the copy stays on this phone (not Handoff),
                    // is cleared from the clipboard after 10 minutes, and at sign-out.
                    Button {
                        api.copyProtected(letter)
                        announce("Letter copied. The copy is cleared from the clipboard in 10 minutes.")
                    } label: {
                        Label("Copy letter", systemImage: "doc.on.doc")
                    }
                    .disabled(letter.isEmpty)
                }
                if let draft = aiDraftText {
                    HeadedSection("AI draft") {
                        Text(draft).font(.callout)
                        Button("Use the AI draft as the letter") {
                            letterBeforeDraft = letter
                            letter = draft
                            aiDraftText = nil
                            announce("The AI draft is now the letter. Review and edit it before sending.")
                        }
                    }
                }
                if recordsRequests {
                    recordSection(d)
                    historySection(d)
                }
            } else if error == nil { ProgressView() }
        }
        .navigationTitle("Burn-down")
        // 4.45.0 (MC4): an edited letter is asked about before the Mac leaves this screen.
        .macUnsavedChanges(data != nil && letter != serverLetter, what: "your changes to the amendment request letter")
        .navigationBarTitleDisplayMode(.inline)
        .confirmationDialog("Replace the letter with a new AI draft? Your edits to it will be lost.",
                            isPresented: $confirmingRedraft, titleVisibility: .visible) {
            // Only for an older server (aiDraftText == nil): a 4.37.0 server never replaces an
            // edited letter, so it is not asked there.
            if aiDraftText == nil {
                Button("Replace with a new draft", role: .destructive) { Task { await draftAI() } }
            }
            Button("Keep my letter", role: .cancel) {}
        }
        .sheet(item: $enteringChange, onDismiss: {
            if let sheetResult { announceAfterDismiss(sheetResult) }
            sheetResult = nil
            Task { await load() }
        }) { change in
            TrackEditSheet(trackId: trackId, clientId: nil, clientName: data?.client ?? "",
                           amendRequest: change.requestId, reasonPrefill: change.reason) { message, _ in sheetResult = message }
        }
        .task { await load() }
    }

    /// "Record the request as sent" (4.37.0, S13), as amendment_request.php.
    @ViewBuilder private func recordSection(_ d: AmendmentResponse) -> some View {
        HeadedSection("Record the request as sent") {
            Text("After you send the letter, record it here. It is kept on the track as a case note, and a follow-up task reminds you if no reply comes.")
            TypedDateField("Date sent", date: $sentOn, entries: requestDates, required: true, latest: Date())
            CaptionedField(label: "Sent to", text: $sentTo, errorName: "Sent to")
            KeyboardCaptionedField(label: "Additional hours requested", text: $extraHours, keyboard: .decimalPad, errorName: "Additional hours requested")
            KeyboardCaptionedField(label: "Additional dollars requested", text: $extraDollars, keyboard: .decimalPad, errorName: "Additional dollars requested")
            // One typed box (4.43.0); empty is no new end date requested.
            TypedDateField("New end date requested", day: .typedDay(on: $asksNewEnd, $newEnd), entries: requestDates, allowsEmpty: true)
            Button(recording ? "Recording…" : "Record request as sent") { Task { await recordRequest() } }
                .disabled(recording)
            if let recordNote { Text(recordNote).font(.callout.weight(.medium)) }
        }
    }

    /// "Requests and replies (N)": each request's line, the reply form for one awaiting a reply,
    /// and "Enter the approved change on the track" for an approval not yet entered.
    @ViewBuilder private func historySection(_ d: AmendmentResponse) -> some View {
        let rows = d.history ?? []
        HeadedSection("Requests and replies (\(rows.count))") {
            if let waiting = d.waitingText, !waiting.isEmpty { Text(waiting).font(.callout) }
            if rows.isEmpty { Text("No amendment requests recorded yet.").foregroundStyle(Color.secondaryText) }
            ScopedForEach("amendment", rows) { row in
                Text(row.text)
                if row.awaiting == true {
                    HelpedPicker("Reply (required)", errorName: "Reply \(row.id)", selection: Binding(get: { replyStatus[row.id] ?? "" }, set: { replyStatus[row.id] = $0 })) {
                        Text("Choose the reply").tag("")
                        ForEach(d.replyStatuses ?? ["Approved", "Partly approved", "Denied", "Withdrawn"], id: \.self) { Text($0).tag($0) }
                    }
                    TypedDateField("Date of the reply", date: Binding(get: { replyDate[row.id] ?? Date() }, set: { replyDate[row.id] = $0 }),
                                   entries: replyDates, latest: Date(), id: "reply-\(row.id)", errorName: "Date of the reply \(row.id)")
                    CaptionedField(label: "Note", text: Binding(get: { replyNote[row.id] ?? "" }, set: { replyNote[row.id] = $0 }))
                    Button(replying == row.id ? "Recording…" : "Record reply") { Task { await recordReply(row) } }
                        .disabled(replying != nil)
                }
                if row.needsChange == true {
                    Button("Enter the approved change on the track") {
                        enteringChange = AmendmentChange(requestId: row.id, reason: reasonPrefills[row.id] ?? row.reasonPrefill ?? amendmentReasonFallback(row))
                    }
                }
            }
        }
    }

    private func show(_ reply: AmendmentReply) {
        data = reply.data; letter = reply.data.letter; serverLetter = reply.data.letter
        counselorUnconfirmed = reply.counselorUnconfirmed
        if !sentToFilled { sentTo = reply.data.sentToDefault ?? ""; sentToFilled = true }
    }

    private func load() async {
        do {
            error = nil
            let reply: AmendmentReply = try await api.call("amendment", query: ["track": String(trackId)])
            // A reload keeps a letter being edited, and an AI letter that replaced the filled-in
            // one (the server would send its own wording again).
            let editing = data != nil && letter != serverLetter
            let typed = letter, kept = serverLetter
            show(reply)
            if editing || aiLetterKept { letter = typed; serverLetter = kept }
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    private func draftAI() async {
        aiBusy = true; error = nil
        defer { aiBusy = false }
        announce("Drafting…")
        let edited = letter != serverLetter
        var body: [String: Any] = ["track": trackId, "ai_draft": 1]
        if edited { body["letter"] = letter }
        do {
            let reply: AmendmentReply = try await api.call("amendment", body: body)
            if edited, let draft = reply.data.aiDraftText, !draft.isEmpty {
                // The website's separate box: the letter stays as typed.
                let typed = letter
                data = reply.data
                counselorUnconfirmed = reply.counselorUnconfirmed
                letter = typed
                aiDraftText = draft
                announce(reply.data.aiNote.isEmpty ? "Your letter is unchanged. The AI draft is in a separate box below it — review it, and use it only if you want it." : reply.data.aiNote)
            } else if edited && recordsRequests {
                // No separate draft came back (the AI failed): the typed letter stays, still
                // counted as edited, and is never replaced without asking.
                let typed = letter, kept = serverLetter
                data = reply.data
                counselorUnconfirmed = reply.counselorUnconfirmed
                letter = typed; serverLetter = kept
                announce(reply.data.aiNote.isEmpty ? "No AI draft was made. Your letter is unchanged." : reply.data.aiNote)
            } else {
                show(reply)
                aiDraftText = nil
                aiLetterKept = true
                announce(reply.data.aiNote.isEmpty ? "Letter updated." : reply.data.aiNote)
            }
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    private func recordRequest() async {
        if requestDates.refuses(&error) { return }
        // amendment_request.php's sentence, said here before anything is sent.
        if Calendar.current.startOfDay(for: sentOn) > Calendar.current.startOfDay(for: Date()) {
            showFormError("Enter the date the request was sent (today or earlier).", in: &error, field: "Date sent"); return
        }
        // 4.49.0: hours and money are typed one way in every app (TypedNumber): a comma only as a
        // thousands separator, taken out before it is sent. (The server takes every comma out of
        // the dollars, so "12,50" was 1250.)
        for (value, what) in [(extraHours, "Additional hours requested"), (moneyInput(extraDollars), "Additional dollars requested")] {
            if let comma = TypedNumber.commaProblem(value, field: what) {
                showFormError(comma, in: &error, field: what); return
            }
        }
        recording = true; error = nil; recordNote = nil
        defer { recording = false }
        var body = amendmentRecordBody(trackId: trackId, requestedOn: APIDate.day(sentOn), sentTo: sentTo, hours: TypedNumber.plain(extraHours) ?? extraHours,
                                       amount: TypedNumber.plain(moneyInput(extraDollars)) ?? extraDollars, newEnd: asksNewEnd ? APIDate.day(newEnd) : "", letter: letter)
        body["idem_key"] = recordIdem.key(for: body)
        var refused: [String: String] = [:]
        do {
            let r: AmendmentRecordReply = try await api.call("record_amendment", method: "POST", body: body, refusal: { refused = refusalFields($0) })
            recordIdem.answered()
            let message = r.message ?? "Recorded: amendment requested."
            recordNote = message
            extraHours = ""; extraDollars = ""; asksNewEnd = false
            announce(message)
            await load()
        } catch {
            recordIdem.failed(error)
            let names = ["requested_on": "Date sent", "sent_to": "Sent to", "hours": "Additional hours requested",
                         "amount": "Additional dollars requested", "new_end": "New end date requested", "letter": "Letter"]
            showFormError(IdemKey.message(for: error, what: "the request"), in: &self.error,
                          field: refusedFieldName(refused, order: ["requested_on", "sent_to", "hours", "amount", "new_end", "letter"], names: names))
        }
    }

    private func recordReply(_ row: AmendmentHistoryRow) async {
        if replyDates.refuses(&error, only: ["reply-\(row.id)"]) { return }
        if Calendar.current.startOfDay(for: replyDate[row.id] ?? Date()) > Calendar.current.startOfDay(for: Date()) {
            showFormError("Enter the date of the reply (today or earlier).", in: &error, field: "Date of the reply \(row.id)"); return
        }
        replying = row.id; error = nil
        defer { replying = nil }
        var refused: [String: String] = [:]
        do {
            let r: AmendmentReplyResult = try await api.call("amendment_reply", method: "POST", body: [
                "track_id": trackId, "request_id": row.id, "status": replyStatus[row.id] ?? "",
                "replied_on": APIDate.day(replyDate[row.id] ?? Date()), "note": replyNote[row.id] ?? "",
            ], refusal: { refused = refusalFields($0) })
            if let prefill = r.reasonPrefill, !prefill.isEmpty { reasonPrefills[row.id] = prefill }
            replyStatus[row.id] = nil; replyNote[row.id] = nil; replyDate[row.id] = nil
            announce(r.message ?? "Reply recorded.")
            await load()
        } catch {
            showFormError(error.localizedDescription, in: &self.error,
                          field: refusedFieldName(refused, order: ["status", "replied_on"], names: ["status": "Reply \(row.id)", "replied_on": "Date of the reply \(row.id)"]))
        }
    }
}

/// record_amendment's reply.
struct AmendmentRecordReply: Decodable { let id: Int?; let message: String? }

/// amendment_reply's reply: the website's sentence, and for an approval the reason to prefill.
struct AmendmentReplyResult: Decodable { let message: String?; let needsChange: Bool?; let reasonPrefill: String?; let requestId: Int? }

/// The approved change being entered on the track, from its request.
struct AmendmentChange: Identifiable {
    let requestId: Int
    let reason: String
    var id: Int { requestId }
}

/// record_amendment's body (4.37.0, S13): the letter is the one in the Letter box.
func amendmentRecordBody(trackId: Int, requestedOn: String, sentTo: String, hours: String, amount: String, newEnd: String, letter: String) -> [String: Any] {
    ["track_id": trackId, "requested_on": requestedOn, "sent_to": sentTo.trimmingCharacters(in: .whitespacesAndNewlines),
     "hours": hours.trimmingCharacters(in: .whitespacesAndNewlines), "amount": amount.trimmingCharacters(in: .whitespacesAndNewlines),
     "new_end": newEnd, "letter": letter]
}

/// track_edit.php's prefilled reason, for a row the server sent without one.
func amendmentReasonFallback(_ row: AmendmentHistoryRow) -> String {
    "VR \((row.status ?? "approved").lowercased()) the amendment requested \(formatDate(row.requestedOn ?? ""))"
}

/// The amendment reply, with whether its counselor email waits for staff to confirm it: 3.0.21
/// servers leave an unconfirmed address out of counselor_email and say so with
/// counselor_email_unconfirmed; a server that sends the address with counselor_verified false
/// is treated the same. Neither flag (an older server) leaves the address as sent.
private struct AmendmentReply: Decodable {
    let data: AmendmentResponse
    let counselorUnconfirmed: Bool
    private enum Keys: String, CodingKey { case counselorEmailUnconfirmed, counselorVerified }
    init(from d: Decoder) throws {
        let reply = try AmendmentResponse(from: d)
        data = reply
        let c = try? d.container(keyedBy: Keys.self)
        // A flag as a boolean or as 0/1, depending on how the server writes it.
        func flag(_ key: Keys) -> Bool? {
            if let value = try? c?.decodeIfPresent(Bool.self, forKey: key) { return value }
            if let number = try? c?.decodeIfPresent(Int.self, forKey: key) { return number != 0 }
            return nil
        }
        let hasAddress = !(reply.counselorEmail ?? "").trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
        counselorUnconfirmed = flag(.counselorEmailUnconfirmed) == true
            || (flag(.counselorVerified) == false && hasAddress)
    }
}

struct GoalProgressSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let goal: Goal
    let onDone: (String) -> Void
    @State private var status: String
    @State private var pct: Double
    /// The person moved the slider: from then on a status change leaves the percent alone.
    @State private var pctEntered = false
    @State private var note = ""
    /// One key per entry, so a resend (offline queue or a lost reply) is recorded once (4.8.0).
    @State private var idemKey = UUID().uuidString
    @State private var busy = false
    @State private var error: String?
    @State private var askingDiscard = false
    /// The status the sheet opened with, to tell whether anything was changed.
    private let startStatus: String

    init(goal: Goal, initialStatus: String? = nil, onDone: @escaping (String) -> Void) {
        self.goal = goal; self.onDone = onDone
        let start = initialStatus ?? goal.status
        startStatus = start
        _status = State(initialValue: start)
        _pct = State(initialValue: GoalProgressSheet.followingPct(status: start, goal: goal))
    }

    /// The percent a status change implies until one is entered, as on the website: Achieved is
    /// 100%; Not Started (from another status) is 0%; otherwise the goal's current percent.
    private static func followingPct(status: String, goal: Goal) -> Double {
        if status == "Achieved" { return 100 }
        if status == "Not Started" && goal.status != "Not Started" { return 0 }
        return Double(goal.progressPct ?? 0)
    }

    /// Reopened from Achieved: its 100% no longer holds, so a percent must be entered first.
    private var needsNewPct: Bool {
        goal.status == "Achieved" && status == "In Progress" && !pctEntered
    }
    private static let reopenMessage = "This goal was 100% complete while Achieved. Set Progress percent to how complete it is now, then save."

    private var hasChanges: Bool { !note.isEmpty || pctEntered || status != startStatus }

    private var pctBinding: Binding<Double> {
        Binding(get: { pct }, set: { pct = $0.rounded(); pctEntered = true })
    }

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Record progress") {
                Text(goal.specificGoal).font(.callout)
                Picker("Status", selection: $status) { ForEach(goalStatuses, id: \.self) { Text($0) } }
                    // The slider follows the status until a percent is entered (Achieved is always
                    // stored as 100%, so the slider says so too).
                    .onValueChange(of: status) { newStatus in
                        if newStatus == "Achieved" || !pctEntered {
                            pct = GoalProgressSheet.followingPct(status: newStatus, goal: goal)
                        }
                        if needsNewPct { announce(Self.reopenMessage) }
                    }
                VStack(alignment: .leading) {
                    // Any whole percent, as on the website: the slider for a quick setting, the
                    // stepper to adjust it one percent at a time.
                    Stepper(value: pctBinding, in: 0...100, step: 1) {
                        Text("Progress: \(Int(pct))%")
                    }
                    .voiceOverAdjustable("Progress percent, in steps of 1", value: "\(Int(pct)) percent",
                                         binding: pctBinding, in: 0...100, step: 1)
                    Slider(value: pctBinding, in: 0...100, step: 1)
                        .accessibilityLabel("Progress percent")
                        .accessibilityValue("\(Int(pct)) percent")
                    if needsNewPct {
                        Text(Self.reopenMessage).font(.callout)
                    }
                }
                CaptionedField(label: "Progress note (optional)", text: $note, lines: 2...5)
            }
            .navigationTitle("Record progress")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) { Button("Save") { Task { await save() } }.disabled(busy || needsNewPct) }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this progress entry?",
                                 asking: $askingDiscard) { dismiss() }
            .onAppear { if needsNewPct { announce(Self.reopenMessage) } }
        }
    }
    private func save() async {
        busy = true; error = nil
        do {
            // The confirmation states the percent the server stored, which can differ from the
            // slider (Achieved is always 100%).
            struct Stored: Decodable {
                let progressPct: Int?
                /// 4.37.0 (S10): the website's sentence, 'Progress recorded for goal "…": P% (S).'
                let message: String?
                private enum CodingKeys: String, CodingKey { case progressPct, message }
                init(from d: Decoder) throws {
                    let c = try d.container(keyedBy: CodingKeys.self)
                    progressPct = try? c.decodeIfPresent(Int.self, forKey: .progressPct)
                    message = try? c.decodeIfPresent(String.self, forKey: .message)
                }
            }
            var body: [String: Any] = ["id": goal.id, "status": status, "progress_pct": Int(pct), "note": note, "idem_key": idemKey]
            // Reopening an achieved goal and deliberately setting 100% again keeps it there (the
            // website's "Record again to keep it at 100%"); without this the server refuses it.
            if goal.status == "Achieved" && status != "Achieved" && pctEntered && Int(pct) == 100 {
                body["reopen_confirmed"] = 1
            }
            do {
                let stored: Stored = try await api.call("update_goal", body: body)
                // Said by the track screen once this sheet has closed (closing it would cut it off).
                onDone(stored.message ?? "Progress recorded — \(stored.progressPct ?? Int(pct))%."); dismiss()
            } catch APIError.network {
                // No signal (4.8.0): kept on this phone and recorded when it is back online.
                // What the goal was when this was written, and when, so a newer entry by someone
                // else is not overwritten when this one is sent later.
                var queued = body
                queued["expected_status"] = goal.status
                queued["expected_pct"] = goal.progressPct.map { String($0) } ?? ""
                queued["recorded_at"] = ISO8601DateFormatter().string(from: Date())
                try api.enqueue("update_goal", body: queued, label: "Goal progress: \(Int(pct))%")
                onDone(Platform.onDevice("No signal. This progress entry is kept on this iPhone and recorded when you are back online.")); dismiss()
            }
        } catch { showFormError(error.localizedDescription, in: &self.error); busy = false }
    }
}

struct GoalHistoryView: View {
    @EnvironmentObject var api: API
    let goalId: Int
    let goalText: String
    @State private var history: [GoalProgressEntry] = []
    /// 4.45.0: every entry on the goal (the server lists the latest 100); nil from an older server.
    @State private var total: Int?
    @State private var loaded = false
    @State private var error: String?
    /// 4.49.0: "Show more history", and the entry VoiceOver is put on when more arrive (by position).
    @State private var paging = ShowMore()
    @AccessibilityFocusState private var focusedEntry: Int?

    var body: some View {
        List {
            // Which goal this is: the title stays short, and goal text can be long.
            Text(goalText).font(.callout.weight(.semibold))
                .accessibilityLabel("Goal: \(goalText)")
                .accessibilityAddTraits(.isHeader)
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            if loaded, !paging.more, let cut = ClientParity.historyCutLine(shown: history.count, total: total) {
                Text(cut).font(.callout)
            }
            // 4.49.0: with more to show, how many are listed of how many there are.
            if loaded, paging.more {
                Text(CaseworkWords.counted("Progress history", shown: history.count, total: total))
                    .font(.headline).accessibilityAddTraits(.isHeader)
            }
            if !loaded && error == nil {
                ProgressView("Loading history…")
            } else if loaded && history.isEmpty {
                Text("No progress recorded yet.").foregroundStyle(Color.secondaryText)
            }
            ForEach(Array(history.enumerated()), id: \.offset) { index, h in
                VStack(alignment: .leading, spacing: 2) {
                    Text("\(h.progressPct)% · \(h.status)").font(.body.weight(.semibold))
                    Text("\(formatDateTime(h.createdAt))\(h.byName != nil ? " · \(h.byName!)" : "")").font(.caption).foregroundStyle(Color.secondaryText)
                    if let n = h.note, !n.isEmpty { Text(n).font(.callout) }
                }.padding(.vertical, 2)
                // 4.49.0: one item per entry, so VoiceOver can be put on the first of a new page.
                .accessibilityElement(children: .combine)
                .accessibilityFocused($focusedEntry, equals: index)
            }
            ShowMoreRow(noun: "history", paging: paging) { Task { await loadMore() } }
        }
        .navigationTitle("Progress history")
        .navigationBarTitleDisplayMode(.inline)
        .task {
            do {
                error = nil
                let r: GoalHistoryReply = try await api.call("goal_progress", query: ["goal": String(goalId)])
                history = r.history; total = r.total; loaded = true
                paging = ShowMore(more: r.more, count: r.history.count, offset: r.offset)
                // Said once: how many are listed, and of how many when the list is cut.
                if !r.history.isEmpty { announceAfterDismiss(ClientParity.historyAnnouncement(shown: r.history.count, total: r.total)) }
            }
            catch { showFormError(error.localizedDescription, in: &self.error) }
        }
    }

    /// 4.49.0: the next page of entries (goal_progress with offset). The entries carry no ids:
    /// the page is added as the server sent it, in its order.
    private func loadMore() async {
        guard paging.begin() else { return }
        let token = paging.token
        do {
            let r: GoalHistoryReply = try await api.call("goal_progress", query: ["goal": String(goalId), "offset": String(paging.next)])
            guard paging.token == token else { return }
            let first = history.count
            history += r.history
            total = r.total ?? total
            paging.ended(more: r.more, count: r.history.count, offset: r.offset)
            showedMore(r.history.count) { focusedEntry = first }
        } catch {
            guard paging.token == token else { return }
            showMoreFailed(&paging, error)
        }
    }
}

struct AddGoalSheet: View {
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    let trackId: Int
    let onSaved: () -> Void

    @State private var specific = ""
    @State private var metric = ""
    @State private var focus = ""
    @State private var hasTarget = false
    @State private var targetDate = Calendar.current.date(byAdding: .month, value: 2, to: Date()) ?? Date()
    @State private var busy = false
    @State private var error: String?
    @State private var askingDiscard = false
    /// The date box's unreadable text, which Add refuses (4.43.0).
    @State private var typed = TypedEntries()

    private var hasChanges: Bool { !specific.isEmpty || !metric.isEmpty || !focus.isEmpty || hasTarget }

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Add goal") {
                // Thousands of templates: searched by area and keyword, 50 at a time, each shown
                // in full — never one long menu.
                #if os(macOS)
                // 4.45.0 (MC6, MC8): a route on the Mac. A plain link pushed the templates inside
                // this sheet where nothing led back: a sheet has no Back button, Go › Back was
                // off (the push was not on the stack's path) and the screen had no Cancel, so
                // the only way out was to pick a template. The picker now also has its own Back.
                OpenButton(value: GoalFormRoute.templates) {
                    Label("Start from a template…", systemImage: "text.badge.plus")
                }
                #else
                NavigationLink { templatePicker } label: {
                    Label("Start from a template…", systemImage: "text.badge.plus")
                }
                #endif
                // Each name stays visible once a template fills the fields in.
                CaptionedField(label: "Specific objective (required)", text: $specific, prompt: "Specific objective", lines: 2...5, errorName: "Specific objective")
                CaptionedField(label: "Measurable criteria (required)", text: $metric, prompt: "Measurable criteria", lines: 2...5, errorName: "Measurable criteria")
                CaptionedField(label: "Focus area", text: $focus)
                // One typed box (4.43.0); empty is no target date.
                TypedDateField("Target date", day: .typedDay(on: $hasTarget, $targetDate), entries: typed, allowsEmpty: true)
            }
            .navigationTitle("Add goal")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    // Not dimmed for a missing field: save() says which one is needed.
                    Button("Add") { Task { await save() } }
                        .accessibilityLabel("Add goal").accessibilityInputLabels(["Add", "Add goal"])   // named for the Buttons rotor and Voice Control (4.45.0, IP22)
                        .disabled(busy)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this goal?",
                                 asking: $askingDiscard) { dismiss() }
            .macRouteDestination(for: GoalFormRoute.self) { _ in templatePicker }
        }
    }

    private var templatePicker: some View {
        GoalTemplatePicker { template in
            specific = template.specificGoal
            metric = template.measurableMetric
            focus = template.focusArea ?? ""
            // Said once the picker has closed: the pop moves VoiceOver focus, which
            // cut off an announcement made as it closed.
            announceAfterDismiss("Template filled in. Review the goal before adding it.")
        }
    }

    private func save() async {
        if typed.refuses(&error) { return }
        if specific.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
            showFormError("Specific objective: say what the client will be able to do.", in: &error)
            return
        }
        if metric.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
            showFormError("Measurable criteria: say how progress on this goal is measured.", in: &error)
            return
        }
        busy = true; error = nil
        do {
            var body: [String: Any] = [
                "track_id": trackId, "specific_goal": specific, "measurable_metric": metric,
                "focus_area": focus, "target_date": hasTarget ? APIDate.day(targetDate) : "",
            ]
            body["idem_key"] = idem.key(for: body)
            let _: OKResponse = try await api.call("add_goal", body: body)
            idem.answered()
            // "Goal added." is said by the track screen once this sheet has closed.
            onSaved()
            dismiss()
        } catch APIError.network {
            // The request may have arrived: it isn't known whether the goal was added, and
            // adding it again would list it twice.
            showFormError("The connection dropped before the server answered, so it isn't known whether this goal was added. Check the track's goals for “\(specific.trimmingCharacters(in: .whitespacesAndNewlines))” before adding it again.", in: &self.error)
            busy = false
        } catch {
            idem.failed(error)
            showFormError(error.localizedDescription, in: &self.error)
            busy = false
        }
    }
}

/// The Add goal sheet's one pushed screen on the Mac (4.45.0).
enum GoalFormRoute: Hashable { case templates }

/// Goal templates searched the way the website's picker works (track.php): an area plus words
/// that must each match, at most 50 at a time, each template shown in full.
struct GoalTemplatePicker: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let onPick: (GoalTemplate) -> Void

    @State private var query = ""
    @State private var category = ""
    @State private var categories: [String] = []
    @State private var results: [GoalTemplate] = []
    @State private var more = false
    @State private var loaded = false
    @State private var error: String?
    @State private var requestID = UUID()
    /// The search that waits for typing to pause. Submitting cancels it: firing after the
    /// submitted search started, it replaced that search, whose result count was then not said.
    @State private var debounce: Task<Void, Never>?

    var body: some View {
        // 4.45.0 (MC5): on the Mac the arrow keys move through the templates and Return picks one.
        ChoosingList(Int.self, choose: { id in
            guard let template = results.first(where: { $0.id == id }) else { return }
            onPick(template)
            dismiss()
        }) {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            if !categories.isEmpty {
                Picker("Area", selection: $category) {
                    Text("All areas").tag("")
                    ForEach(categories, id: \.self) { Text($0).tag($0) }
                }
                // 4.45.0 (W3): on the Mac the row's own pop-up menu, named "Area" (no style is
                // set: an explicit menu style drops the name). As a link it pushed a list of
                // areas that had no Cancel, and the keyboard could not reach it; a row's controls
                // are now reached with Tab from the list (MacRowKeys) and Escape closes the menu.
                #if os(macOS)
                .accessibilityLabel("Area")
                #else
                .pickerStyle(.navigationLink)
                #endif
            }
            Section {
                if !loaded && error == nil {
                    ProgressView("Loading templates…")
                } else if loaded && results.isEmpty {
                    Text("No templates match. Try other words or another area.").foregroundStyle(Color.secondaryText)
                }
                ScopedForEach("template", results) { template in
                    ChoiceRow(value: template.id) {
                        VStack(alignment: .leading, spacing: 3) {
                            Text(template.specificGoal).foregroundStyle(.primary)
                            Text(template.measurableMetric).font(.callout).foregroundStyle(Color.secondaryText)
                            Text(template.category).font(.caption).foregroundStyle(Color.secondaryText)
                        }
                    }
                }
            } header: {
                // What choosing one does is said and shown once, in the heading (round 2,
                // WI2-10): it was a hint on each of up to 50 rows before iOS 18 and macOS 15,
                // and said after every row on newer systems.
                Text(loaded ? "Matching templates (\(results.count)\(more ? "+" : "")): choosing one fills in the goal form"
                            : "Matching templates").macSectionHeading()
                    .accessibilityAddTraits(.isHeader)      // a heading on the Mac too (4.45.0, MC11)
            } footer: {
                if more { Text("Showing the first 50 matches. Add words or choose an area to narrow them.").foregroundStyle(Color.secondaryText) }
            }
        }
        .navigationTitle("Goal templates")
        .navigationBarTitleDisplayMode(.inline)
        #if os(macOS)
        // Always a way back to the goal without picking a template (4.45.0, MC6).
        .toolbar {
            // Escape presses it (W3).
            ToolbarItem(placement: .cancellationAction) { Button("Back to the goal") { dismiss() }.keyboardShortcut(.cancelAction) }
        }
        // 4.45.0 (W3): a search field that is always shown above the templates. `.searchable`
        // puts its field in a toolbar, which a Mac sheet may not have. Return searches.
        .macChooserSearch(text: $query, prompt: "Tool, task or keyword") {
            debounce?.cancel()
            Task { await load(announceResult: true) }
        }
        #else
        .searchable(text: $query, placement: .navigationBarDrawer(displayMode: .always), prompt: "Tool, task or keyword")
        .onSubmit(of: .search) {
            debounce?.cancel()
            Task { await load(announceResult: true) }
        }
        #endif
        .onValueChange(of: query) { typed in
            // Searches once typing pauses, not on every keystroke. The list updates without a
            // word: a count spoken after each pause cut off VoiceOver's echo of the letter just
            // typed. The count is said when the search is submitted or the area changes.
            debounce?.cancel()
            debounce = Task {
                try? await Task.sleep(nanoseconds: 400_000_000)
                guard !Task.isCancelled, typed == query else { return }
                await load(announceResult: false)
            }
        }
        .onValueChange(of: category) { _ in Task { await load(announceResult: true) } }
        .task { if !loaded { await load(announceResult: false) } }
    }

    private func load(announceResult: Bool) async {
        let q = query.trimmingCharacters(in: .whitespacesAndNewlines)
        let area = category
        let current = UUID()
        requestID = current
        do {
            error = nil
            var params: [String: String] = [:]
            if !q.isEmpty { params["q"] = q }
            if !area.isEmpty { params["category"] = area }
            let response: GoalTemplatesResponse = try await api.call("goal_templates", query: params)
            guard requestID == current else { return }   // a newer search replaced this one
            var matching = response.templates
            if response.more == nil {
                // A server that predates search sends every template: filter and cap them here
                // the same way (every word must match the objective, area or focus).
                let words = q.split(whereSeparator: \.isWhitespace).prefix(6).map(String.init)
                matching = matching.filter { t in
                    (area.isEmpty || t.category == area) && words.allSatisfy { w in
                        [t.specificGoal, t.category, t.focusArea ?? ""].contains {
                            $0.range(of: w, options: [.caseInsensitive, .diacriticInsensitive]) != nil
                        }
                    }
                }
                if categories.isEmpty { categories = Array(Set(response.templates.map(\.category))).sorted() }
            }
            results = Array(matching.prefix(50))
            more = (response.more ?? false) || matching.count > 50
            if let list = response.categories { categories = list }
            loaded = true
            if announceResult {
                announce(results.isEmpty ? "No templates match." : "\(results.count)\(more ? " or more" : "") templates.")
            }
        } catch {
            guard requestID == current else { return }
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}

struct ExpenseSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let trackId: Int
    let onDone: (String) -> Void

    @State private var date = Date()
    @State private var descriptionText = ""
    @State private var amount = ""
    @State private var busy = false
    @State private var error: String?
    @State private var askingDiscard = false
    /// One key for this expense, sent on every try (see save).
    @State private var idemKey = UUID().uuidString
    /// The server's authorization problem with this expense (expired, not yet started, or the
    /// track not Active), shown with the switch that logs it anyway, as Log hours does. Offered
    /// only after the server named it, and withdrawn when the date changes.
    @State private var authorizationIssue: String?
    @State private var authorizationAck = false
    /// The date box's unreadable text, which Log refuses (4.43.0).
    @State private var typed = TypedEntries()

    private var hasChanges: Bool { !descriptionText.isEmpty || !amount.isEmpty }

    /// The end of add_expense's refusal of an expense outside the authorization (3.0.21
    /// servers): the app answers it with the "Log it anyway" switch instead.
    private static let authorizationConfirmSuffix = "Log it on the website to confirm."

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Log expense") {
                // Just after the error banner (the next thing VoiceOver reaches from it), with the
                // problem it answers next to it, as the website's expense form offers it.
                if let authorizationIssue {
                    VStack(alignment: .leading, spacing: 4) {
                        Text(authorizationIssue).font(.callout)
                        Toggle("Log it anyway (the authorization is being renewed or amended)", isOn: $authorizationAck)
                    }
                }
                // Up to today: the server refuses an expense dated in the future.
                TypedDateField("Date", date: $date, entries: typed, latest: Date())
                CaptionedField(label: "Description (required)", text: $descriptionText, prompt: "Description", errorName: "Description")
                CaptionedField(label: "Amount in US dollars (required)", text: $amount, prompt: "12.50", keyboard: .decimalPad,
                               hint: "Included on the next invoice generated for this authorization.", errorName: "Amount")
            }
            .navigationTitle("Log expense")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    // Not dimmed for a missing or mistyped field: save() says what is wrong instead.
                    Button("Log") { Task { await save() } }
                        .disabled(busy)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this expense?",
                                 asking: $askingDiscard) { dismiss() }
            // The authorization problem was for the date it was sent with.
            .onValueChange(of: date) { _ in clearAuthorizationIssue() }
        }
    }

    private func clearAuthorizationIssue() {
        // The banner telling the person to use the switch goes with it.
        if let issue = authorizationIssue, error?.hasPrefix(issue) == true { error = nil }
        authorizationIssue = nil
        authorizationAck = false
    }

    private func save() async {
        if typed.refuses(&error) { return }
        if descriptionText.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
            showFormError("Description: say what the expense was for.", in: &error)
            return
        }
        if amount.trimmingCharacters(in: .whitespaces).isEmpty {
            showFormError("Amount: enter the amount in dollars, like 12.50.", in: &error)
            return
        }
        // A billable amount: anything that isn't a plain number is reported, never sent as 0.
        guard let amountText = checkedAmount(amount), let value = Double(amountText) else {
            showFormError(amountFormatMessage("Amount", typed: amount), in: &error)
            return
        }
        // The server refuses $0.00 with a message about required fields; said here instead.
        guard value > 0 else {
            showFormError("Amount: enter more than $0.00.", in: &error)
            return
        }
        busy = true; error = nil
        do {
            // Sent as the checked text, exactly as typed, rather than through a Double. The same
            // key on every try of this expense, so a server that keeps it (3.0.21 and later)
            // recognises a retry after a lost reply instead of billing the expense twice.
            var body: [String: Any] = [
                "track_id": trackId, "date": APIDate.day(date),
                "description": descriptionText, "amount": amountText,
                "idem_key": idemKey,
            ]
            // Only once the person turned it on, in answer to the server's authorization problem.
            if authorizationIssue != nil && authorizationAck { body["authorization_ack"] = true }
            let result: SaveAck = try await api.call("add_expense", body: body)
            // Said by the track screen once this sheet has closed (closing it would cut it off).
            onDone(result.deduplicated == true
                   ? "This expense was already logged from an earlier try, so it was not logged twice."
                   : String(format: "Expense of $%.2f logged.", value))
            dismiss()
        } catch APIError.network {
            // No signal, or a lost reply (4.8.0): kept on this phone and sent again with the same
            // key, which the server recognises, so the expense is logged once.
            var queued: [String: Any] = ["track_id": trackId, "date": APIDate.day(date), "description": descriptionText, "amount": amountText, "idem_key": idemKey]
            if authorizationIssue != nil && authorizationAck { queued["authorization_ack"] = true }
            do {
                try api.enqueue("add_expense", body: queued, label: "Expense: \(descriptionText.prefix(40))")
                onDone(Platform.onDevice("No signal. This expense is kept on this iPhone and logged when you are back online."))
                dismiss()
            } catch {
                showFormError(error.localizedDescription, in: &self.error)
                busy = false
            }
        } catch APIError.server(let message) where message.hasSuffix(Self.authorizationConfirmSuffix) {
            // Outside the authorization (expired, not yet started, or the track not Active): the
            // server names the problem, and the expense is logged only once the person says to.
            let problem = message.dropLast(Self.authorizationConfirmSuffix.count).trimmingCharacters(in: .whitespaces)
            authorizationIssue = problem
            authorizationAck = false
            showFormError(problem + Platform.pointerWords(" To log this expense anyway (the authorization is being renewed or amended), turn on “Log it anyway” just below this message, then tap Log again."), in: &self.error)
            busy = false
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
            busy = false
        }
    }
}

struct SendReportSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let trackId: Int
    let clientName: String
    let onDone: (String) -> Void

    /// The website's report form (4.34.0 report_form); nil while loading, or from an older
    /// server, which sends the whole progress report to the counselor on file.
    @State private var reportForm: ReportFormResponse?
    @State private var formLoaded = false
    /// report_form failed for another reason than an older server (no signal, say): nothing is
    /// sent until it loads, so the report never goes out as the older, whole-history one.
    @State private var formLoadFailed = false
    @State private var recipient = ""
    @State private var intro = ""
    @State private var reportKind = "progress"
    @State private var sincePeriod = true
    @State private var barriers = ""
    @State private var recommendations = ""
    @State private var copyToMe = true
    @State private var sharePortal = false
    @State private var signature = ""
    @State private var busy = false
    @State private var aiBusy = false
    @State private var previewBusy = false
    @State private var preview: ReportPreview?
    /// A placeholder the AI draft still holds, as the server words it.
    @State private var placeholderWarning: String?
    /// 4.49.1: the server's warning about the wording of the drafted message (it still says he
    /// or she), and of the drafted barriers and recommendations: each shown above its boxes.
    @State private var introWarning: String?
    @State private var sectionsWarning: String?
    @State private var error: String?
    @State private var askingDiscard = false
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not email the report twice.
    @State private var idem = IdemKey()

    private var hasChanges: Bool {
        !intro.isEmpty || !signature.isEmpty || !barriers.isEmpty || !recommendations.isEmpty
            || (reportForm != nil && recipient != (reportForm?.recipient ?? ""))
    }

    /// What the report is built from, for the preview, the AI drafts and the send.
    private var reportFields: [String: Any] {
        var fields: [String: Any] = ["track_id": trackId, "intro": intro]
        guard let reportForm else { return fields }
        fields["report_kind"] = reportKind
        fields["period"] = (reportForm.lastReportAt != nil && sincePeriod) ? 1 : 0
        fields["barriers"] = barriers
        fields["recommendations"] = recommendations
        return fields
    }

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Email report") {
                if !formLoaded {
                    ProgressView("Loading the report form…")
                } else if formLoadFailed {
                    Button { Task { await loadForm() } } label: {
                        Label("Try loading the report form again", systemImage: "arrow.clockwise")
                    }
                } else if let reportForm {
                    newFormBody(reportForm)
                } else {
                    Text("Sends the full progress report for \(clientName) — authorization status, goals, and session log — to the VR counselor on file, with a receipt-confirmation link.")
                        .font(.callout)
                    CaptionedField(label: "Personal message (optional)", text: $intro, lines: 2...5)
                }
                HeadedSection("Electronic signature") {
                    // The exact name the server requires stays visible above the field once
                    // typing starts (a placeholder alone disappeared).
                    CaptionedField(label: "Signature (required): type your full name (\(api.userName))", text: $signature,
                                   prompt: api.userName,
                                   hint: "The signature and timestamp are included on the report and recorded on the client's file.",
                                   errorName: "Signature")
                        .autocorrectionDisabled()
                }
            }
            .navigationTitle("Email report")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    // Not dimmed while the signature is empty (4.30.0): Send then says what is
                    // missing, on the field.
                    Button("Send") { Task { await send() } }
                        .accessibilityLabel("Send report by email").accessibilityInputLabels(["Send", "Send report by email"])   // named for the Buttons rotor and Voice Control (4.45.0, IP22)
                        .disabled(busy || !formLoaded || formLoadFailed)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this report message and signature?",
                                 asking: $askingDiscard) { dismiss() }
            .sheet(item: $preview) { shown in ReportPreviewSheet(text: shown.text) }
            .task { if !formLoaded { await loadForm() } }
        }
    }

    /// The website's report form (4.34.0): who it goes to, the kind, the period, barriers and
    /// recommendations with AI drafts, copies, and a preview.
    @ViewBuilder private func newFormBody(_ form: ReportFormResponse) -> some View {
        HeadedSection("Report for \(clientName)") {
            // 4.45.0: an address not confirmed yet is said in the field's own help (no stop of
            // its own), in the Android app's and the website's words.
            CaptionedField(label: "Send to (required)", text: $recipient, keyboard: .emailAddress,
                           hint: form.counselorVerified == false ? ClientParity.counselorUnconfirmed : nil, errorName: "Send to")
                .textInputAutocapitalization(.never)
                .autocorrectionDisabled()
            // Quiet: two plain choices.
            Picker("Report", selection: $reportKind) {
                Text("Progress report").tag("progress")
                Text("Final report (closing: adds skill levels, devices and the closure)").tag("final")
            }
            if let last = form.lastReportAt, !last.isEmpty {
                Toggle("Cover only the period since the last report (\(formatDate(last))); totals stay for the whole authorization", isOn: $sincePeriod)
            }
        }
        HeadedSection("Message") {
            // 4.49.1: said once with "Draft added below your message".
            DraftWarningLabel(warning: introWarning)
            CaptionedField(label: "Personal message (optional)", text: $intro, lines: 2...6, hint: placeholderWarning, errorName: "Personal message")
            if api.aiHas("draft") {
                Button { Task { await draftIntro() } } label: {
                    Label(aiBusy ? "Drafting…" : "Draft with AI", systemImage: "sparkles")
                }
                .disabled(aiBusy || busy)
            }
        }
        HeadedSection("Barriers and recommendations") {
            // 4.49.1: said once with "Barriers and recommendations drafted".
            DraftWarningLabel(warning: sectionsWarning)
            CaptionedField(label: "Barriers (optional)", text: $barriers, lines: 2...6, errorName: "Barriers")
            CaptionedField(label: "Recommendations (optional)", text: $recommendations, lines: 2...6, errorName: "Recommendations")
            if api.aiHas("draft") {
                Button { Task { await draftSections() } } label: {
                    Label(aiBusy ? "Drafting…" : "Draft barriers and recommendations with AI", systemImage: "sparkles")
                }
                .disabled(aiBusy || busy)
            }
        }
        HeadedSection("Copies") {
            if let mine = form.myEmail, !mine.isEmpty {
                Toggle("Send a copy to me (\(mine))", isOn: $copyToMe)
            }
            if form.canSharePortal == true {
                Toggle("Also put a copy in the client's portal", isOn: $sharePortal)
            }
            Button { Task { await showPreview() } } label: {
                Text(previewBusy ? "Building the preview…" : "Preview the report")
            }
            .disabled(previewBusy || busy)
        }
    }

    private func loadForm() async {
        formLoaded = false
        do {
            let r: ReportFormResponse = try await api.call("report_form", query: ["track_id": String(trackId)])
            reportForm = r
            recipient = r.recipient ?? ""
            sincePeriod = r.lastReportAt != nil
            formLoadFailed = false
            if error != nil { error = nil; announce("Report form loaded.") }
        } catch APIError.server(let message) where message == "Unknown action." {
            reportForm = nil     // an older server: the report as it always was
            formLoadFailed = false
        } catch {
            formLoadFailed = true
            showFormError("Could not load the report form. \(error.localizedDescription) Try again below; nothing has been sent.", in: &self.error)
        }
        formLoaded = true
    }

    /// The cover message drafted by AI (ai_draft report_intro), added below what is typed.
    private func draftIntro() async {
        aiBusy = true; error = nil
        defer { aiBusy = false }
        do {
            var body = reportFields
            body["type"] = "report_intro"
            body["text"] = intro
            let r: ReportIntroDraft = try await api.call("ai_draft", body: body)
            intro = appendDraftBelow(intro, r.text)
            placeholderWarning = (r.placeholderWarning ?? "").isEmpty ? nil : r.placeholderWarning
            var said = "Draft added below your message. Review it before sending."
            if r.truncated == true { said += " The draft stopped before the end." }
            if let warning = placeholderWarning { said += " " + warning }
            introWarning = CaseworkNotes.notice(nil, warning: r.warning)
            announce(said + CaseworkNotes.added(r.warning))
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    /// Barriers and recommendations drafted by AI (ai_draft report_sections), added below what is typed.
    private func draftSections() async {
        aiBusy = true; error = nil
        defer { aiBusy = false }
        do {
            var body = reportFields
            body["type"] = "report_sections"
            let r: ReportSectionsDraft = try await api.call("ai_draft", body: body)
            barriers = appendDraftBelow(barriers, r.barriers ?? "")
            recommendations = appendDraftBelow(recommendations, r.recommendations ?? "")
            var said = "Barriers and recommendations drafted below what you typed. Review them before sending."
            if r.truncated == true { said += " The draft stopped before the end." }
            sectionsWarning = CaseworkNotes.notice(nil, warning: r.warning)
            announce(said + CaseworkNotes.added(r.warning))
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    private func showPreview() async {
        previewBusy = true; error = nil
        defer { previewBusy = false }
        do {
            let r: ReportPreviewResponse = try await api.call("report_preview", body: reportFields)
            preview = ReportPreview(text: r.text)
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    private func send() async {
        if reportForm != nil && !recipient.contains("@") {
            showFormError("Send to: enter the counselor's email address in the form name@example.com.", in: &error); return
        }
        guard !signature.trimmingCharacters(in: .whitespaces).isEmpty else {
            showFormError("Signature: type your full name to sign the report.", in: &error); return
        }
        busy = true; error = nil
        do {
            var body: [String: Any] = reportFields
            body["signature"] = signature
            if let reportForm {
                body["recipient"] = recipient.trimmingCharacters(in: .whitespaces)
                body["cc_self"] = (copyToMe && !(reportForm.myEmail ?? "").isEmpty) ? 1 : 0
                body["share_portal"] = (sharePortal && reportForm.canSharePortal == true) ? 1 : 0
            }
            body["idem_key"] = idem.key(for: body)
            let result: ReportSendResult = try await api.call("send_report", body: body)
            idem.answered()
            // Said by the track screen once this sheet has closed: heard there, it is not sent twice.
            // 4.45.0: the report is named by its subject, as the Android app's confirmation.
            let message = ClientParity.reportSentMessage(subject: result.reportSubject, sentTo: result.sentTo, copied: result.copied,
                                                         portalShared: result.portalShared, askedPortal: sharePortal,
                                                         releaseWarning: result.releaseWarning)
            onDone(message)
            dismiss()
        } catch APIError.network {
            // The request may have arrived and the email gone (the server sends it before it
            // answers): sending again could email the counselor twice.
            // The key is kept (4.28.0): sending again unchanged is recognised and not emailed twice.
            let subject = reportKind == "final" && reportForm != nil ? "Final report emailed to VRC" : "Training report emailed to VRC"
            showFormError("The connection dropped before the server answered, so it isn't known whether the report was sent. Check the client's notes for “\(subject)” before sending it again.", in: &self.error)
            busy = false
        } catch {
            idem.failed(error)
            // 4.45.0: tied to the field the refusal is about (the signature, the recipient).
            let refusal = error.localizedDescription
            showFormError(refusal, in: &self.error, field: ClientParity.reportField(refusal))
            busy = false
        }
    }
}

/// report_form's reply (4.34.0).
struct ReportFormResponse: Decodable {
    let recipient: String?
    let lastReportAt: String?
    let myEmail: String?
    let canSharePortal: Bool?
    let counselorVerified: Bool?
}

struct ReportPreviewResponse: Decodable { let text: String }

struct ReportIntroDraft: Decodable {
    let text: String
    let truncated: Bool?
    let placeholderWarning: String?
    /// 4.49.1: the server's sentence when the draft still says he or she after one more try.
    var warning: String? = nil
}

struct ReportSectionsDraft: Decodable {
    let barriers: String?
    let recommendations: String?
    let truncated: Bool?
    /// 4.49.1: the server's sentence when the draft still says he or she after one more try.
    var warning: String? = nil
}

/// send_report's reply. Tolerant: the report has gone out once the server says ok; a missing
/// address in the reply must not look like a failure (a retry would email it twice).
struct ReportSendResult: Decodable {
    let sentTo: String
    let copied: Bool?
    let portalShared: Bool?
    let releaseWarning: String?
    let reportSubject: String?
    private enum CodingKeys: String, CodingKey { case ok, sentTo, copied, portalShared, releaseWarning, reportSubject }
    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        guard (try? c.decode(Bool.self, forKey: .ok)) == true else {
            throw DecodingError.dataCorruptedError(forKey: .ok, in: c, debugDescription: "not ok")
        }
        sentTo = (try? c.decode(String.self, forKey: .sentTo)) ?? ""
        copied = (try? c.decodeIfPresent(Bool.self, forKey: .copied)) ?? nil
        portalShared = (try? c.decodeIfPresent(Bool.self, forKey: .portalShared)) ?? nil
        releaseWarning = (try? c.decodeIfPresent(String.self, forKey: .releaseWarning)) ?? nil
        reportSubject = (try? c.decodeIfPresent(String.self, forKey: .reportSubject)) ?? nil
    }
}

/// The report as it will be sent, shown before sending.
struct ReportPreview: Identifiable {
    let id = UUID()
    let text: String
}

struct ReportPreviewSheet: View {
    let text: String
    @Environment(\.dismiss) private var dismiss
    var body: some View {
        RoutedStack {
            ScrollView {
                #if os(macOS)
                MacSheetTitle("Report preview")
                    .frame(maxWidth: .infinity, alignment: .leading)
                    .padding([.horizontal, .top])
                #endif
                Text(text)
                    .font(.callout)
                    .textSelection(.enabled)
                    .readingText()   // 4.45.0 (IP16)
                    .frame(maxWidth: .infinity, alignment: .leading)
                    .padding()
            }
            .navigationTitle("Report preview")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .confirmationAction) { Button("Done") { dismiss() } } }
        }
    }
}

/// An AI draft goes below what was typed, never in its place.
func appendDraftBelow(_ typed: String, _ draft: String) -> String {
    let d = draft.trimmingCharacters(in: .whitespacesAndNewlines)
    guard !d.isEmpty else { return typed }
    let t = typed.trimmingCharacters(in: .whitespacesAndNewlines)
    return t.isEmpty ? d : t + "\n\n" + d
}

// MARK: - Add or edit a training track (save_track, the website's track_edit.php)

struct TrackBundleChoice: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let categories: [String]
    /// False for the track's own bundle when it is retired or no longer offered for this client
    /// type: it stays on the track but cannot be chosen anew.
    let available: Bool
}
struct TrackCadenceChoice: Decodable, Hashable { let value: String; let label: String }

struct TrackFormValues: Decodable {
    let id: Int
    let clientId: Int
    let title: String
    let serviceType: String
    let rsaCategory: String?
    let bundleId: Int?
    let status: String
    let reportCadence: String
    let authNumber: String
    let fundingAgency: String
    let authorizedHours: Double
    let hourlyRate: Double
    let mileageRate: Double
    let startDate: String?
    let expirationDate: String?
    /// The saved version (4.29.0), sent back as save_track's loaded_at; nil from an older server.
    let updatedAt: String?
    /// Who pays ("vr", "private" or "none") and the dollar authorization (4.29.0 servers send them).
    var billingMode: String?
    var authorizedAmount: Double?
}

/// One "Who pays" choice (4.34.0 save_track GET).
struct BillingModeChoice: Decodable, Hashable {
    let value: String
    let label: String
}

/// A new track's starting values (4.34.0), as the website's form starts them.
struct TrackNewDefaults: Decodable {
    let billingMode: String?
    let hourlyRate: String?
}

struct TrackFormResponse: Decodable {
    let track: TrackFormValues?
    let clientName: String?
    let serviceTypes: [String]
    let statuses: [String]
    let cadences: [TrackCadenceChoice]
    let rsaCategories: [String]
    let bundles: [TrackBundleChoice]
    /// 4.34.0: Who pays, the personal rate Private pay starts at, each service type's RSA
    /// category, and a new track's defaults; nil from an older server.
    var billingModes: [BillingModeChoice]?
    var privateRate: String?
    var rsaDefaults: [String: String]?
    var defaults: TrackNewDefaults?

    /// The RSA category a service type starts with: the server's rule (rsa_default_for), or for
    /// an older server the first category, as before.
    func rsaDefault(for serviceType: String) -> String {
        if let category = rsaDefaults?[serviceType], rsaCategories.contains(category) { return category }
        return rsaCategories.contains("Rehabilitation Technology") ? "Rehabilitation Technology" : (rsaCategories.first ?? "")
    }
}

/// Money typed as on the website (4.34.0): "$4,500" or "4 500.00" is 4500 (the dollar sign,
/// spaces and thousands commas are dropped); a single comma before the cents stays a decimal comma.
func moneyInput(_ raw: String) -> String {
    var text = raw.replacingOccurrences(of: "$", with: "").replacingOccurrences(of: " ", with: "")
        .trimmingCharacters(in: .whitespacesAndNewlines)
    if text.range(of: "^[0-9]{1,3}(,[0-9]{3})+(\\.[0-9]{1,2})?$", options: .regularExpression) != nil {
        text = text.replacingOccurrences(of: ",", with: "")
    }
    return text
}

struct TrackSaveResult: Decodable {
    let id: Int?
    let message: String?
    let duplicate: Bool?
    let track: TrackFormValues?
}

/// A number with up to `decimals` places, typed with a period ("" when blank), nil when it is
/// not in that shape. 4.49.0: a comma only as a thousands separator (TypedNumber).
private func trackNumberText(_ raw: String, whole: Int, decimals: Int) -> String? {
    guard let text = TypedNumber.plain(raw) else { return nil }
    if text.isEmpty { return "" }
    return text.range(of: "^[0-9]{1,\(whole)}(\\.[0-9]{1,\(decimals)})?$", options: .regularExpression) != nil ? text : nil
}

private func trackNumberString(_ value: Double, decimals: Int) -> String {
    let text = String(format: "%.\(decimals)f", value)
    // 12.50 shows as 12.5 and 12.00 as 12, as typed.
    guard text.contains(".") else { return text }
    var trimmed = text
    while trimmed.hasSuffix("0") { trimmed.removeLast() }
    if trimmed.hasSuffix(".") { trimmed.removeLast() }
    return trimmed
}

/// Create a training track for a client, or edit one: the website's track form, with the same
/// validation, authorization checks and amendment rules (a new rate also re-prices work not yet
/// invoiced and Draft invoices, as the server reports). What was typed is kept on this phone
/// until it is saved.
struct TrackEditSheet: View {
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    /// The track to edit, or nil for a new track for `clientId`.
    let trackId: Int?
    let clientId: Int?
    let clientName: String
    /// Opened from an approved amendment request (4.37.0, S13): sent as amend_request, so the
    /// change is linked to it, with the amendment reason filled in as track_edit.php does.
    var amendRequest: Int? = nil
    var reasonPrefill: String? = nil
    /// Started from an incoming authorization email (4.38.0, T6): the fields start_authorization_track
    /// filled in, the email's id (sent as incoming_auth, so the email is marked "Track created"),
    /// and the website's heading ("New training track for …, filled in from authorization …").
    var prefill: [String: String]? = nil
    var incomingAuth: Int? = nil
    var heading: String? = nil
    /// The counselor notices from start_authorization_track (4.38.0): shown at the top of the
    /// form and said once it has opened.
    var notices: [String] = []
    let onSaved: (String, TrackFormValues?) -> Void

    @State private var form: TrackFormResponse?
    @State private var loadError: String?
    @State private var error: String?
    @State private var busy = false
    @State private var askingDiscard = false
    /// The date boxes' unreadable text, which Save refuses (4.43.0).
    @State private var typed = TypedEntries()
    /// The form's values as loaded (or as Reload brought them in): what counts as changed here.
    @State private var original: [String: String] = [:]
    /// The track as last loaded from the server (4.29.0): its updated_at is sent as loaded_at
    /// and its values as orig, so a save never reverses a colleague's change made meanwhile.
    @State private var opened: TrackFormValues?
    /// The save was refused because someone else changed the track since it was loaded: Reload is offered.
    @State private var conflict = false
    @State private var reloading = false

    @State private var title = ""
    @State private var serviceType = "Assistive Technology"
    @State private var bundleId = 0
    @State private var rsaCategory = ""
    @State private var status = "Active"
    @State private var cadence = "monthly"
    @State private var authNumber = ""
    @State private var fundingAgency = "State VR"
    @State private var hours = ""
    @State private var rate = ""
    @State private var mileage = "0"
    @State private var reason = ""
    @State private var startDate = ""
    @State private var expirationDate = ""
    /// Who pays and the dollar authorization (4.34.0).
    @State private var billingMode = "vr"
    @State private var authorizedAmount = ""
    /// The service type the RSA category was last defaulted for, so a change moves the default.
    @State private var defaultedFor = ""

    private var draftKey: String { trackId.map { "track-edit-\($0)" } ?? "track-new-\(clientId ?? 0)" }

    private var fields: [String: String] {
        ["title": title, "service_type": serviceType, "bundle_id": String(bundleId), "rsa_category": rsaCategory, "status": status,
         "report_cadence": cadence, "auth_number": authNumber, "funding_agency": fundingAgency, "authorized_hours": hours,
         "hourly_rate": rate, "mileage_rate": mileage, "amendment_reason": reason, "start_date": startDate, "expiration_date": expirationDate,
         "billing_mode": billingMode, "authorized_amount": authorizedAmount]
    }
    /// Whether the server offers Who pays (4.34.0); an older one keeps every app track VR.
    private var offersBilling: Bool { !(form?.billingModes ?? []).isEmpty }
    private var hasChanges: Bool { form != nil && fields != original }
    /// Only the fields changed here (4.29.0): all that a draft keeps and restores.
    private var changedFields: [String: String] { fields.filter { original[$0.key] != $0.value } }
    /// Marks a draft that holds only changed fields (4.29.0). An edit draft without it is from
    /// an earlier build that kept every field, rates and hours included, and is not restored.
    private static let draftFormat = "_changed_only"

    var body: some View {
        RoutedStack {
            Group {
                if let form {
                    ErrorFocusForm(inNavigationStack: true, error: error, title: trackId == nil ? "Add training track" : "Edit track") { formBody(form) }
                } else if let loadError {
                    List { ErrorBanner(message: loadError); Button("Try again") { Task { await load() } } }
                } else {
                    ProgressView("Loading the track form…")
                }
            }
            .navigationTitle(trackId == nil ? "Add training track" : "Edit track")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { DraftStore.clear(key: draftKey, owner: api.userId); dismiss() } }.disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    Button(busy ? "Saving…" : (trackId == nil ? "Create" : "Save")) { Task { await save() } }
                        .disabled(busy || form == nil)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: trackId == nil ? "Discard this new track?" : "Discard your changes to this track?",
                                 asking: $askingDiscard) {
                DraftStore.clear(key: draftKey, owner: api.userId); dismiss()
            }
            // Only real edits are kept (4.29.0: only the fields changed, with what each was when
            // loaded): the loaded server values are never saved as a draft, or a later open could
            // restore them over newer values and re-price work.
            .onValueChange(of: fields) { _ in
                guard form != nil else { return }
                let changed = changedFields
                if changed.isEmpty { DraftStore.clear(key: draftKey, owner: api.userId); return }
                var draft = changed
                for key in changed.keys { draft["was." + key] = original[key] ?? "" }
                draft[Self.draftFormat] = "1"
                DraftStore.save(draft, key: draftKey, owner: api.userId)
            }
            .task { if form == nil { await load() } }
            // Said once the sheet is up (a message said while it opens is cut off).
            .onAppear { if !notices.isEmpty { announceAfterDismiss(notices.joined(separator: " ")) } }
        }
    }

    @ViewBuilder private func formBody(_ form: TrackFormResponse) -> some View {
        if conflict {
            // 4.29.0: someone else saved this track since it was opened. What was typed stays in
            // the form; Reload brings in their changes for the fields not edited here.
            Section {
                Button {
                    Task { await reload() }
                } label: {
                    Text(reloading ? "Reloading…" : "Reload the track's saved details, keeping what you typed")
                        .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                }
                .disabled(reloading || busy)
            }
        }
        Section {
            ForEach(Array(notices.enumerated()), id: \.offset) { _, n in Text(n).font(.callout.weight(.semibold)) }
            if let heading, !heading.isEmpty, trackId == nil {
                Text(heading).font(.callout.weight(.semibold))
            }
            Text("For \(form.clientName ?? clientName). Fields marked required must be filled in.").font(.callout)
        }
        HeadedSection("Track") {
            CaptionedField(label: "Track title (required)", text: $title, prompt: "For example, Screen Reader Training — JAWS", errorName: "Track title")
            HelpedPicker("Service type", errorName: "Service type", selection: $serviceType) { ForEach(form.serviceTypes, id: \.self) { Text($0).tag($0) } }
                .onValueChange(of: serviceType) { now in
                    // As the website's form: the RSA category follows the service type unless it was changed.
                    if bundleId == 0, rsaCategory.isEmpty || rsaCategory == form.rsaDefault(for: defaultedFor) {
                        rsaCategory = form.rsaDefault(for: now)
                    }
                    defaultedFor = now
                }
            HelpedPicker("Service bundle", errorName: "Service bundle", selection: $bundleId) {
                Text("No bundle: single RSA category").tag(0)
                ForEach(form.bundles) { b in Text(b.name).tag(b.id) }
            }
            if let chosen = form.bundles.first(where: { $0.id == bundleId }) {
                Text("\(chosen.name): \(chosen.categories.joined(separator: ", "))").font(.callout).foregroundStyle(Color.secondaryText)
                if !chosen.available {
                    Text("This bundle is no longer offered; it stays on this track until you choose another.").font(.callout)
                }
            } else {
                HelpedPicker("Single RSA service category", errorName: "Single RSA service category", selection: $rsaCategory) {
                    ForEach(form.rsaCategories, id: \.self) { Text($0).tag($0) }
                }
            }
            HelpedPicker("Status", errorName: "Status", selection: $status) { ForEach(form.statuses, id: \.self) { Text($0).tag($0) } }
            HelpedPicker("Automatic progress reports", errorName: "Automatic progress reports", selection: $cadence) {
                ForEach(form.cadences, id: \.value) { Text($0.label).tag($0.value) }
            }
        }
        HeadedSection("Service authorization") {
            if let modes = form.billingModes, !modes.isEmpty {
                // Quiet: plain labels, as the website's Who pays.
                HelpedPicker("Who pays", errorName: "Who pays", selection: $billingMode) {
                    ForEach(modes, id: \.value) { Text($0.label).tag($0.value) }
                }
                .onValueChange(of: billingMode) { now in
                    if now == "private", rate.trimmingCharacters(in: .whitespaces).isEmpty || rate == "0",
                       let personal = form.privateRate, (Double(personal) ?? 0) > 0 {
                        rate = personal
                    }
                }
            }
            CaptionedField(label: billingMode == "vr" ? "Authorization number (required)" : "Authorization number (optional)", text: $authNumber,
                           errorName: "Authorization number")
            if billingMode == "vr" {
                CaptionedField(label: "Funding agency (required)", text: $fundingAgency, errorName: "Funding agency")
            } else {
                // The server names the payer itself for these (track_edit.php), so nothing is typed.
                LabeledContent("Funding agency (set by Who pays)", value: billingMode == "private" ? "Private pay" : "No charge")
            }
            CaptionedField(label: billingMode == "vr" ? "Authorized hours, total granted (required)" : "Authorized hours, total granted",
                           text: $hours, keyboard: .decimalPad, errorName: "Authorized hours")
            if offersBilling && billingMode == "vr" {
                CaptionedField(label: "Authorized dollar amount (optional)", text: $authorizedAmount, prompt: "For example, 4500.00",
                               keyboard: .decimalPad, errorName: "Authorized dollar amount")
            }
            // 4.29.0: what a new rate does is part of the rate fields (their hint) and shown once,
            // under the amendment reason, never as a VoiceOver stop of its own.
            CaptionedField(label: billingMode == "none" ? "Hourly billing rate in dollars (no charge)" : "Hourly billing rate in dollars (required)",
                           text: $rate, prompt: "For example, 85.00", keyboard: .decimalPad,
                           spokenHint: trackId == nil ? nil : Self.newRateHelp, errorName: "Hourly billing rate")
            CaptionedField(label: "Mileage rate in dollars per mile", text: $mileage, prompt: "0 when travel is not billable", keyboard: .decimalPad,
                           spokenHint: trackId == nil ? nil : Self.newRateHelp, errorName: "Mileage rate")
            if trackId != nil {
                CaptionedField(label: "Amendment reason", text: $reason, prompt: "Why the authorization changed", lines: 1...3,
                               hint: Self.newRateHelp, errorName: "Amendment reason")
            }
            // Typed (4.43.0), MM/DD/YYYY; empty is no date.
            TypedDateField("Start date", day: $startDate, entries: typed, allowsEmpty: true)
            TypedDateField("Expiration date", day: $expirationDate, entries: typed, allowsEmpty: true)
        }
    }

    /// save_track's `errors` keys in the order their fields are on the form.
    /// 4.45.0: every field of the form, the pickers too, as the Android app ties them.
    private static let errorOrder = ["title", "service_type", "bundle_id", "rsa_category", "status", "report_cadence",
                                     "billing_mode", "auth_number", "funding_agency", "authorized_hours",
                                     "authorized_amount", "hourly_rate", "mileage_rate", "amendment_reason", "start_date", "expiration_date"]

    /// The form's field each of save_track's `errors` keys is about.
    private static let errorFields: [String: String] = [
        "title": "Track title", "auth_number": "Authorization number", "funding_agency": "Funding agency",
        "authorized_hours": "Authorized hours", "hourly_rate": "Hourly billing rate", "mileage_rate": "Mileage rate",
        "authorized_amount": "Authorized dollar amount", "billing_mode": "Who pays",
        "start_date": "Start date", "expiration_date": "Expiration date",
        "service_type": "Service type", "bundle_id": "Service bundle", "rsa_category": "Single RSA service category",
        "status": "Status", "report_cadence": "Automatic progress reports", "amendment_reason": "Amendment reason",
    ]

    /// The form's fields as the server has them for `t` (blank where the form would offer a default).
    private static func values(of t: TrackFormValues, rsaDefault: String) -> [String: String] {
        ["title": t.title, "service_type": t.serviceType, "bundle_id": String(t.bundleId ?? 0),
         "rsa_category": t.rsaCategory ?? rsaDefault, "status": t.status, "report_cadence": t.reportCadence,
         "auth_number": t.authNumber, "funding_agency": t.fundingAgency,
         "authorized_hours": trackNumberString(t.authorizedHours, decimals: 2), "hourly_rate": trackNumberString(t.hourlyRate, decimals: 2),
         "mileage_rate": trackNumberString(t.mileageRate, decimals: 3), "start_date": t.startDate ?? "", "expiration_date": t.expirationDate ?? "",
         "billing_mode": t.billingMode ?? "vr",
         "authorized_amount": t.authorizedAmount.map { String(format: "%.2f", $0) } ?? ""]
    }

    private static let newRateHelp = "A new hourly or mileage rate also applies to work on this track not yet invoiced, and re-prices its Draft invoices; submitted and paid invoices keep what they billed."

    /// The fields' readable names, as the server names them in a conflict.
    private static let fieldNames: [String: String] = [
        "title": "Track title", "service_type": "Service type", "rsa_category": "RSA service category", "bundle_id": "Service bundle",
        "status": "Status", "report_cadence": "Automatic progress reports", "auth_number": "Authorization number",
        "funding_agency": "Funding agency", "authorized_hours": "Authorized hours", "hourly_rate": "Hourly billing rate",
        "mileage_rate": "Mileage rate", "start_date": "Start date", "expiration_date": "Expiration date",
        "billing_mode": "Who pays", "authorized_amount": "Authorized dollar amount",
    ]

    private static func words(_ names: [String]) -> String {
        switch names.count {
        case 0: return ""
        case 1: return names[0]
        case 2: return names[0] + " and " + names[1]
        default: return names.dropLast().joined(separator: ", ") + " and " + names[names.count - 1]
        }
    }

    private func apply(_ values: [String: String]) {
        title = values["title"] ?? title
        serviceType = values["service_type"] ?? serviceType
        bundleId = Int(values["bundle_id"] ?? "") ?? bundleId
        rsaCategory = values["rsa_category"] ?? rsaCategory
        status = values["status"] ?? status
        cadence = values["report_cadence"] ?? cadence
        authNumber = values["auth_number"] ?? authNumber
        fundingAgency = values["funding_agency"] ?? fundingAgency
        hours = values["authorized_hours"] ?? hours
        rate = values["hourly_rate"] ?? rate
        mileage = values["mileage_rate"] ?? mileage
        reason = values["amendment_reason"] ?? reason
        startDate = values["start_date"] ?? startDate
        expirationDate = values["expiration_date"] ?? expirationDate
        billingMode = values["billing_mode"] ?? billingMode
        authorizedAmount = values["authorized_amount"] ?? authorizedAmount
    }

    private func load() async {
        loadError = nil
        var query: [String: String] = [:]
        if let trackId { query["id"] = String(trackId) } else if let clientId { query["client_id"] = String(clientId) }
        do {
            let r: TrackFormResponse = try await api.call("save_track", query: query)
            if let t = r.track {
                apply(Self.values(of: t, rsaDefault: r.rsaDefault(for: t.serviceType)))
                opened = t
            } else {
                serviceType = r.serviceTypes.contains("Assistive Technology") ? "Assistive Technology" : (r.serviceTypes.first ?? "")
                // 4.34.0: the service type's own RSA category (rsa_default_for), and the website's
                // new-track Who pays and rate (a quoted fee, or VR first when the client has a case).
                rsaCategory = r.rsaDefault(for: serviceType)
                if let mode = r.defaults?.billingMode, (r.billingModes ?? []).contains(where: { $0.value == mode }) { billingMode = mode }
                if let startRate = r.defaults?.hourlyRate, !startRate.isEmpty { rate = startRate }
            }
            defaultedFor = serviceType
            original = fields
            form = r
            restoreDraft()
            // From an authorization email (4.38.0): the server's prefill, after the defaults, so
            // it counts as typed here (the discard question asks before it is lost).
            if trackId == nil, let prefill { apply(prefill); defaultedFor = serviceType }
            // From an approved amendment request (4.37.0): the reason as track_edit.php fills it.
            if let reasonPrefill, reason.isEmpty { reason = reasonPrefill }
        } catch { showFormError(error.localizedDescription, in: &loadError) }
    }

    /// Puts back only the fields changed here before (4.29.0). A field someone else has changed
    /// since the draft was kept is still restored, but named, so it is checked before saving.
    private func restoreDraft() {
        guard let draft = DraftStore.load(key: draftKey, owner: api.userId) else { return }
        // An edit draft from an earlier build kept every field: it is not restored over newer values.
        guard draft[Self.draftFormat] != nil || trackId == nil else {
            DraftStore.clear(key: draftKey, owner: api.userId); return
        }
        let typed = draft.filter { !$0.key.hasPrefix("was.") && $0.key != Self.draftFormat
                                   && (Self.fieldNames[$0.key] != nil || $0.key == "amendment_reason") }
            .filter { original[$0.key] != $0.value }
        guard !typed.isEmpty else { DraftStore.clear(key: draftKey, owner: api.userId); return }
        apply(typed)
        let movedOn = typed.keys.filter { key in draft["was." + key].map { $0 != original[key] } ?? false }
            .compactMap { Self.fieldNames[$0] }.sorted()
        if movedOn.isEmpty {
            announceAfterDismiss("Your unsaved changes to this track were restored.")
        } else {
            showFormError("Your unsaved changes to this track were restored. Someone else has changed \(Self.words(movedOn)) since you typed them; check those fields before saving.", in: &error)
        }
    }

    /// After a conflict (4.29.0): loads the track as saved now. A field not edited here takes the
    /// saved value (someone else's change); a field edited here keeps what was typed. The next
    /// Save is then checked against this load.
    private func reload() async {
        guard let trackId, form != nil else { return }
        reloading = true
        defer { reloading = false }
        do {
            let r: TrackFormResponse = try await api.call("save_track", query: ["id": String(trackId)])
            guard let t = r.track else { throw APIError.server("The track could not be found.") }
            let typed = changedFields
            let saved = Self.values(of: t, rsaDefault: r.rsaDefault(for: t.serviceType))
            apply(saved)
            apply(typed)
            // The amendment reason is not a saved field: it counts as changed only when typed.
            original = saved.merging(["amendment_reason": original["amendment_reason"] ?? ""]) { a, _ in a }
            opened = t
            self.form = r
            conflict = false
            // Said as news, not as an error (4.29.0).
            error = nil
            announce("Reloaded. The other person's changes are now in the fields you had not changed; the fields you changed still show what you typed. Check them, then save.")
        } catch {
            showFormError("Could not reload the track. \(error.localizedDescription) What you typed is still in the form.", in: &self.error)
        }
    }

    private func save() async {
        if typed.refuses(&error) { return }
        // 4.49.0: each number's comma that is not a thousands separator is said in the one sentence for it.
        guard let hoursText = trackNumberText(hours, whole: 5, decimals: 2) else {
            showFormError(TypedNumber.commaProblem(hours, field: "Authorized hours") ?? "Authorized hours: enter a number such as 40 or 12.5.", in: &error); return
        }
        guard let rateText = checkedAmount(moneyInput(rate), maxWholeDigits: 6) else {
            showFormError(amountFormatMessage("Hourly billing rate", maxWholeDigits: 6, typed: moneyInput(rate)), in: &error); return
        }
        guard let amountText = checkedAmount(moneyInput(authorizedAmount), maxWholeDigits: 8) else {
            showFormError(amountFormatMessage("Authorized dollar amount", maxWholeDigits: 8, typed: moneyInput(authorizedAmount)), in: &error); return
        }
        guard let mileageText = trackNumberText(mileage, whole: 3, decimals: 3) else {
            showFormError(TypedNumber.commaProblem(mileage, field: "Mileage rate") ?? "Mileage rate: enter dollars per mile with up to 3 decimals, such as 0.655, or 0.", in: &error); return
        }
        busy = true; error = nil
        var body: [String: Any] = ["title": title, "service_type": serviceType, "bundle_id": bundleId, "status": status,
                                   "report_cadence": cadence, "auth_number": authNumber, "funding_agency": fundingAgency,
                                   "authorized_hours": hoursText, "hourly_rate": rateText, "mileage_rate": mileageText,
                                   "start_date": startDate, "expiration_date": expirationDate, "rsa_category": rsaCategory]
        if let trackId { body["id"] = trackId; body["amendment_reason"] = reason } else if let clientId { body["client_id"] = clientId }
        if let amendRequest, trackId != nil { body["amend_request"] = amendRequest }
        if let incomingAuth, trackId == nil { body["incoming_auth"] = incomingAuth }
        // 4.34.0: Who pays and the dollar authorization (blank clears it), on a server that offers them.
        if offersBilling {
            body["billing_mode"] = billingMode
            body["authorized_amount"] = billingMode == "vr" ? amountText : ""
        }
        // 4.29.0: the version loaded and the values the form opened with, so the server refuses
        // the save (409) when someone else changed the track since, instead of reversing their
        // amendment and re-pricing work. orig is the server's own values, not the form's defaults.
        if trackId != nil, let opened, let loadedAt = opened.updatedAt, !loadedAt.isEmpty {
            body["loaded_at"] = loadedAt
            var orig = Self.values(of: opened, rsaDefault: "")
            orig = orig.filter { body[$0.key] != nil }
            body["orig"] = orig
        }
        // A new track (4.28.0): a retry after a lost reply is recognised and not created twice.
        if trackId == nil { body["idem_key"] = idem.key(for: body) }
        var refusedConflict = false
        var changedNames: [String] = []
        var refusedFields: [String: String] = [:]
        do {
            let r: TrackSaveResult = try await api.call("save_track", body: body, refusal: { reply in
                refusedConflict = (reply["conflict"] as? Bool) == true
                changedNames = (reply["changed"] as? [String]) ?? []
                refusedFields = (reply["errors"] as? [String: String]) ?? [:]
            })
            idem.answered()
            conflict = false
            DraftStore.clear(key: draftKey, owner: api.userId)
            onSaved(r.message ?? (trackId == nil ? "Training track created." : "Training track updated."), r.track)
            dismiss()
        } catch {
            idem.failed(error)
            busy = false
            if refusedConflict {
                conflict = true
                let said = changedNames.isEmpty
                    ? "Someone else changed this track since you opened it."
                    : "Someone else changed \(Self.words(changedNames)) since you opened this track."
                showFormError(said + " Nothing was saved. Reload to bring in their changes; what you typed stays in the form.", in: &self.error)
                return
            }
            // A refusal about one field is tied to it (4.34.0: "Hourly rate must be greater
            // than zero." to Hourly billing rate).
            // Several at once: the summary has the server's whole text, and the first field in the
            // form's order is the one tied (VoiceOver goes there).
            if case APIError.server(let message) = error,
               let key = Self.errorOrder.first(where: { refusedFields[$0] != nil }) {
                showFormError(message, in: &self.error, field: Self.errorFields[key])
                return
            }
            if case APIError.server(let message) = error, message.hasPrefix("Hourly rate") {
                showFormError(message, in: &self.error, field: "Hourly billing rate")
                return
            }
            showFormError(trackId == nil ? IdemKey.message(for: error, what: "the track") : error.localizedDescription, in: &self.error)
        }
    }
}

/// One work entry on a track (work_logs, 3.0.46).
struct WorkLogEntry: Decodable, Identifiable {
    let id: Int
    let workDate: String
    let hours: Double
    let mileage: Double
    let description: String
    let isBilled: Bool
    /// 4.49.0: the client signed this entry ("View signature"); false from an older server.
    let hasSignature: Bool
    private enum CodingKeys: String, CodingKey { case id, workDate, hours, mileage, description, isBilled, hasSignature }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        workDate = (try? c.decode(String.self, forKey: .workDate)) ?? ""
        hours = (try? c.decode(Double.self, forKey: .hours)) ?? 0
        mileage = (try? c.decode(Double.self, forKey: .mileage)) ?? 0
        description = (try? c.decode(String.self, forKey: .description)) ?? ""
        isBilled = (try? c.decode(Bool.self, forKey: .isBilled)) ?? false
        hasSignature = (try? c.decodeIfPresent(Bool.self, forKey: .hasSignature)) ?? false
    }
}
extension WorkLogEntry {
    var summary: String {
        "\(formatDate(workDate)): \(hours.formatted()) hours" + (mileage > 0 ? ", \(mileage.formatted()) miles" : "") + (isBilled ? ", on an invoice" : ", not yet billed")
    }
}
/// `total` (4.29.0): every entry on the track, of which at most `limit` are listed (nil from an older server).
/// 4.49.0: `offset` and `more` when the server pages the list ("Show more hours").
struct WorkLogsResponse: Decodable { let logs: [WorkLogEntry]; let total: Int?; let limit: Int?; let offset: Int?; let more: Bool? }

/// Correct an unbilled entry's hours and miles, with a reason (correct_log, 3.0.46).
struct CorrectLogSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let entry: WorkLogEntry
    let onSaved: (String) -> Void
    @State private var hours: String
    @State private var miles: String
    @State private var reason = ""
    @State private var busy = false
    @State private var error: String?

    init(entry: WorkLogEntry, onSaved: @escaping (String) -> Void) {
        self.entry = entry
        self.onSaved = onSaved
        // 4.29.0: without grouping ("1000", not "1,000", which was saved as 1 mile).
        _hours = State(initialValue: String(format: "%g", entry.hours))
        _miles = State(initialValue: String(format: "%g", entry.mileage))
    }

    /// 4.45.0 (IP15): Cancel, a swipe down and the VoiceOver escape ask before throwing away a
    /// correction that has been typed.
    @State private var askingDiscard = false
    private var hasChanges: Bool {
        hours != String(format: "%g", entry.hours) || miles != String(format: "%g", entry.mileage)
            || !reason.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
    }

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Correct entry") {
                HeadedSection("Entry of \(formatDate(entry.workDate))") {
                    CaptionedField(label: "Hours, 0 to 24", text: $hours, keyboard: .decimalPad, errorName: "Hours")
                    CaptionedField(label: "Miles, 0 to 1000", text: $miles, keyboard: .decimalPad, errorName: "Miles")
                    CaptionedField(label: "Reason for the correction", text: $reason)
                }
            }
            .navigationTitle("Correct entry")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }.disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) { Button(busy ? "Saving…" : "Save") { Task { await save() } }.disabled(busy) }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this correction?",
                                 asking: $askingDiscard) { dismiss() }
        }
    }

    private func save() async {
        // Read as Log hours reads them (4.29.0): digits with a period as the decimal point.
        // 4.49.0: a comma only as a thousands separator ("1,000" miles is 1000, never 1), and one
        // that is anything else is said in the one sentence for it (TypedNumber).
        guard let h = Self.parsedHours(hours) else {
            showFormError(TypedNumber.commaProblem(hours, field: "Hours") ?? "Hours: enter 0 to 24 hours in digits, like 1.5 or 2.75. Use a period for the decimal point.", in: &error); return
        }
        guard let mileageText = checkedAmount(miles, maxWholeDigits: 4),
              mileageText.isEmpty || mileageText.range(of: "^[0-9]+(\\.[0-9]0?)?$", options: .regularExpression) != nil,
              (Double(mileageText) ?? 0) <= 1000 else {
            showFormError(TypedNumber.commaProblem(miles, field: "Miles") ?? "Miles: enter the miles driven, from 0 to 1000, in digits with at most one decimal place, like 12.5. Use a period for the decimal point; no units.", in: &error)
            return
        }
        let m = Double(mileageText) ?? 0
        busy = true; error = nil
        defer { busy = false }
        do {
            let r: TaskSaveResult = try await api.call("correct_log", body: ["id": entry.id, "hours": h, "mileage": m, "reason": reason])
            onSaved(r.message ?? "Entry corrected.")
            dismiss()
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    /// Hours from 0 to 24 with up to two decimals, typed with a period (4.49.0: a comma only as
    /// a thousands separator, TypedNumber).
    private static func parsedHours(_ raw: String) -> Double? {
        guard let text = TypedNumber.plain(raw),
              text.range(of: "^[0-9]{1,2}(\\.[0-9]{1,2})?$|^\\.[0-9]{1,2}$", options: .regularExpression) != nil,
              let value = Double(text), (0...24).contains(value) else { return nil }
        return value
    }
}

/// A mailto: link for an address the app shows (4.27.0: the one way every Mail link is built).
/// Everything but ASCII letters, digits and -._~ is percent-encoded (the address keeps its
/// single @): an address taken as it is (from the public referral form, such as
/// "evil%40evil.com?@example.org") could otherwise send the email somewhere else or add
/// recipients or headers. Nil for an address with no single @, which is then shown as text.
func mailtoURL(_ to: String, subject: String? = nil, body: String? = nil) -> URL? {
    let plain = CharacterSet(charactersIn: "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~")
    let trimmed = to.trimmingCharacters(in: .whitespacesAndNewlines)
    guard trimmed.filter({ $0 == "@" }).count == 1,
          let address = trimmed.addingPercentEncoding(withAllowedCharacters: plain.union(CharacterSet(charactersIn: "@"))),
          !address.hasPrefix("@"), !address.hasSuffix("@") else { return nil }
    var fields: [String] = []
    if let subject {
        guard let text = subject.addingPercentEncoding(withAllowedCharacters: plain) else { return nil }
        fields.append("subject=\(text)")
    }
    if let body {
        guard let text = body.addingPercentEncoding(withAllowedCharacters: plain) else { return nil }
        fields.append("body=\(text)")
    }
    return URL(string: "mailto:\(address)" + (fields.isEmpty ? "" : "?" + fields.joined(separator: "&")))
}
