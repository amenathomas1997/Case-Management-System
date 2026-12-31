import SwiftUI

// 4.49.0: the screens of the daily-casework actions (inc/api_449.php). Their words, replies and
// rules are in CaseworkRules.swift. None of their sends is kept for later or queued: each needs
// the server's answer, so with no connection the screen says so and keeps what was typed.

// MARK: - Shared parts

/// 4.49.0: the "Show more" button at the end of a paged list, with a failure shown under it.
struct ShowMoreRow: View {
    let noun: String
    let paging: ShowMore
    let action: () -> Void

    var body: some View {
        if paging.more {
            let name = paging.busy ? CaseworkWords.wait : CaseworkWords.showMore(noun)
            Button(action: action) {
                Label(name, systemImage: "arrow.down.circle")
                    .frame(minHeight: 44, alignment: .leading)
                    .contentShape(Rectangle())
            }
            .disabled(paging.busy)
            .accessibilityLabel(name)
            .accessibilityValue(paging.busy ? CaseworkWords.working : "")
        }
        // Said once when it happens (showMoreFailed); shown here, by the button.
        if let problem = paging.error { ErrorBanner(message: problem, announces: false) }
    }
}

/// 4.49.0: more rows arrived. VoiceOver is put on the first of them once it is drawn, and how
/// many were added is said once, after the row has been read. Nothing new: only said.
@MainActor func showedMore(_ count: Int, focus: @escaping @MainActor () -> Void) {
    let words = CaseworkWords.added(count)
    guard count > 0 else { announce(words); return }
    Task { @MainActor in
        try? await Task.sleep(nanoseconds: 350_000_000)
        focus()
        A11y.announce(words, queued: true)
    }
}

/// 4.49.0: "Show more" failed: the reason is shown under the button and said once.
@MainActor func showMoreFailed(_ paging: inout ShowMore, _ error: Error) {
    let reason = error.localizedDescription
    paging.failed(reason)
    announce(reason)
}

/// The box a field refusal is about: the first of the reply's `errors` this form has a box for.
func caseworkField(_ reply: [String: Any], _ name: (String) -> String?) -> String? {
    guard let errors = reply["errors"] as? [String: Any] else { return nil }
    return errors.keys.sorted().compactMap(name).first
}

/// A time of the server's as this device's clock shows it; the raw value when it cannot be read.
func caseworkTime(_ raw: String) -> String {
    APIDate.parseDateTimeCentral(raw)?.formatted(date: .omitted, time: .shortened) ?? raw
}

extension View {
    /// 4.49.0: a text box that takes no more than `most` characters (the server's limit, so its
    /// refusal is never met). Text pasted past the limit is cut, and that is said.
    func keeps(_ text: Binding<String>, to most: Int) -> some View {
        onValueChange(of: text.wrappedValue) { now in
            guard now.count > most else { return }
            text.wrappedValue = String(now.prefix(most))
            announce("This box takes \(most) characters. The rest was left out.")
        }
    }
}

/// A button after a row's words: its visible words, and a name that says which row it is for.
struct CaseworkRowButton: View {
    let visible: String
    let name: String
    var systemImage: String? = nil
    var busy = false
    let action: () -> Void

    var body: some View {
        let shown = busy ? CaseworkWords.wait : visible
        Button(action: action) {
            Group {
                if let systemImage { Label(shown, systemImage: systemImage) } else { Text(shown) }
            }
            .font(.callout)
            .frame(minHeight: 44, alignment: .leading)
            .contentShape(Rectangle())
        }
        .buttonStyle(.borderless)
        .disabled(busy)
        .accessibilityLabel(busy ? CaseworkWords.wait : name)
        .accessibilityValue(busy ? CaseworkWords.working : "")
        .accessibilityInputLabels([visible, name])
    }
}

/// A form's own button, as a row of the form: the server's words can be long, so it is not in
/// the title bar. While it waits it reads "Please wait…".
struct CaseworkFormButton: View {
    let title: String
    let busy: Bool
    let action: () -> Void

    var body: some View {
        Button(action: action) {
            Text(busy ? CaseworkWords.wait : title)
                .frame(maxWidth: .infinity, minHeight: 44)
        }
        .borderedButton()
        .disabled(busy)
        .accessibilityValue(busy ? CaseworkWords.working : "")
    }
}

// MARK: - An AI draft's warning

/// 4.49.1: the server's warning about an AI draft's wording (it still says he or she after one
/// more try), shown with the draft as the 4.49.0 drafts show theirs: in words with an icon,
/// just above the box the draft went into. It is said once, with the draft's result.
struct DraftWarningLabel: View {
    let warning: String?
    var body: some View {
        if let warning {
            Label(warning, systemImage: "exclamationmark.triangle").font(.callout.weight(.semibold))
        }
    }
}

// MARK: - Opening a casework screen from another screen

/// The opener of the screen a casework button is drawn on (`.caseworkScreens()`), as
/// WebsitePages is for the website's pages: on the Mac the stack's router opens the screen
/// (every stack knows CaseworkRoute, MacNavigation.swift); on the iPhone it is pushed from here.
@MainActor final class CaseworkScreens: ObservableObject {
    @Published var pushed: CaseworkRoute?
    weak var router: StackRouter?

    func open(_ route: CaseworkRoute) {
        #if os(macOS)
        if let router {
            router.open(route)
            return
        }
        #endif
        pushed = route
    }
}

private struct CaseworkScreensKey: EnvironmentKey { static let defaultValue: CaseworkScreens? = nil }
extension EnvironmentValues {
    /// Nil where the screen has no `.caseworkScreens()`.
    var caseworkScreens: CaseworkScreens? {
        get { self[CaseworkScreensKey.self] }
        set { self[CaseworkScreensKey.self] = newValue }
    }
}

private struct CaseworkScreensHost: ViewModifier {
    @StateObject private var screens = CaseworkScreens()
    @Environment(\.stackRouter) private var router

    func body(content: Content) -> some View {
        content
            .environment(\.caseworkScreens, screens)
            .pushedDestination(isPresented: Binding(get: { screens.pushed != nil }, set: { if !$0 { screens.pushed = nil } })) {
                if let route = screens.pushed { CaseworkRouteScreen(route: route) }
            }
            .onAppear { screens.router = router }
    }
}

extension View {
    /// On a screen, once, outside its rows: the casework buttons inside open their screens through it.
    func caseworkScreens() -> some View { modifier(CaseworkScreensHost()) }
}

/// A button that opens a casework screen.
struct CaseworkLink<Label: View>: View {
    let route: CaseworkRoute
    @ViewBuilder let label: () -> Label
    @Environment(\.caseworkScreens) private var screens

    var body: some View {
        Button { screens?.open(route) } label: { label() }
    }
}

/// The screen of a route.
struct CaseworkRouteScreen: View {
    let route: CaseworkRoute

    var body: some View {
        switch route {
        case .practice(let clientId, let homeworkId, let title):
            PracticeUpdatesView(clientId: clientId, homeworkId: homeworkId, homeworkTitle: title)
        case .versions(let noteId, let subject):
            NoteVersionsView(noteId: noteId, subject: subject)
        case .invoice(let id, let number):
            BuiltDocumentView(navigationTitle: number.isEmpty ? "Invoice" : "Invoice \(number)", action: "invoice_document",
                              query: ["invoice_id": String(id)], noun: "invoice", note: nil)
        case .client(let id):
            ClientDetailView(clientId: id)
        case .track(let id, let clientId):
            TrackByIdView(trackId: id, clientId: clientId)
        }
    }
}

// MARK: - Closed sessions

/// The Schedule's closed sessions (completed, no-show, cancelled), newest first, filtered as
/// the website's list is, a page at a time.
struct ClosedSessionsView: View {
    @EnvironmentObject var api: API
    @State private var sessions: [ClosedSession] = []
    @State private var reply: ClosedSessionsReply?
    @State private var total: Int?
    @State private var paging = ShowMore()
    @State private var error: String?
    /// The filters as chosen, and as last sent.
    @State private var draft = ClosedFilters()
    @State private var applied = ClosedFilters()
    @State private var typed = TypedEntries()
    /// Counts "Clear filters", so the date boxes are drawn afresh, empty.
    @State private var cleared = 0
    @State private var clients: [ClientRow] = []
    @State private var busy = false
    @State private var noteRequest: SessionNoteRequest?
    @State private var noteSaved: String?
    @State private var confirmation: String?
    @AccessibilityFocusState private var focused: Int?

    var body: some View {
        ErrorFocusForm(inNavigationStack: true, error: error) {
            if let confirmation {
                Text(confirmation).font(.callout.weight(.medium)).foregroundStyle(Color.brandTeal)
            }
            filterSection
            Section {
                if let reply {
                    if sessions.isEmpty {
                        Text(reply.emptyText).foregroundStyle(Color.secondaryText)
                            .accessibilityFocused($focused, equals: -1)
                    }
                    ScopedForEach("closed-session", sessions) { session in row(session) }
                    ShowMoreRow(noun: CaseworkWords.closedNoun, paging: paging) { Task { await loadMore() } }
                } else if error == nil {
                    ProgressView(CaseworkWords.closedLoading)
                }
            } header: {
                Text(reply == nil ? CaseworkWords.closedTitle : CaseworkWords.counted(CaseworkWords.closedTitle, shown: sessions.count, total: total))
                    .macSectionHeading().accessibilityAddTraits(.isHeader)
            }
        }
        .navigationTitle(CaseworkWords.closedTitle)
        .navigationBarTitleDisplayMode(.inline)
        .caseworkScreens()
        .sheet(item: $noteRequest, onDismiss: afterNote) { request in
            SessionNoteSheet(request: request) { message in noteSaved = message }
        }
        .screenRefreshable { await load() }
        .task {
            await load()
            // The Client filter's choices; without them the filter offers "All clients" only.
            if clients.isEmpty, let rows = try? await api.clientPickerChoices() { clients = rows }
        }
    }

    @ViewBuilder private var filterSection: some View {
        Section {
            HelpedPicker("Client", errorName: "Client", selection: $draft.clientId) {
                Text(CaseworkWords.allClients).tag(0)
                ForEach(clients) { Text($0.name).tag($0.id) }
            }
            if let offices = reply?.offices, !offices.isEmpty {
                HelpedPicker("Office", errorName: "Office", selection: $draft.officeId) {
                    Text(CaseworkWords.allOffices).tag(0)
                    ForEach(offices) { Text($0.name).tag($0.id) }
                }
            }
            HelpedPicker("Status", errorName: "Status", selection: $draft.status) {
                Text(CaseworkWords.allStatuses).tag("")
                ForEach(reply?.statuses ?? [], id: \.self) { Text($0).tag($0) }
            }
            TypedDateField("From", day: $draft.from, entries: typed, allowsEmpty: true).id("from-\(cleared)")
            TypedDateField("To", day: $draft.to, entries: typed, allowsEmpty: true).id("to-\(cleared)")
            Toggle(CaseworkWords.taughtByMe, isOn: $draft.mine)
            CaseworkFormButton(title: CaseworkWords.applyFilters, busy: busy) { Task { await apply() } }
            if reply?.filtered == true || !applied.isEmpty {
                Button(CaseworkWords.clearFilters) { Task { await clear() } }
                    .disabled(busy)
            }
        } header: {
            Text(CaseworkWords.filters).macSectionHeading().accessibilityAddTraits(.isHeader)
        }
    }

    private func when(_ s: ClosedSession) -> String {
        s.endAt.isEmpty ? formatDateTime(s.startAt) : "\(formatDateTime(s.startAt)) to \(caseworkTime(s.endAt))"
    }

    @ViewBuilder private func row(_ s: ClosedSession) -> some View {
        let when = when(s)
        let checkedIn = s.checkedInAt.map(caseworkTime)
        VStack(alignment: .leading, spacing: 4) {
            VStack(alignment: .leading, spacing: 3) {
                Text(s.client).font(.body.weight(.semibold))
                Text("\(s.status) · \(when)").font(.callout)
                if let time = s.clientTime { Text("Client's time \(time)").font(.caption).foregroundStyle(Color.secondaryText) }
                if let who = s.instructor { Text("With \(who)").font(.caption).foregroundStyle(Color.secondaryText) }
                if let track = s.trackTitle { Text(track).font(.caption).foregroundStyle(Color.secondaryText) }
                if let place = s.location ?? (s.isRemote ? "Remote" : nil) { Text(place).font(.caption).foregroundStyle(Color.secondaryText) }
                if let checkedIn { Text("Checked in at \(checkedIn)").font(.caption).foregroundStyle(Color.secondaryText) }
                if s.notePending { Text(CaseworkWords.noteNotWritten).font(.caption.weight(.semibold)) }
                if let notes = s.notes { Text("Session notes: \(notes)").font(.callout) }
            }
            // The session is one item, read in full; its buttons are the items after it.
            .rowSummary(s.spoken(when: when, checkedIn: checkedIn))
            .accessibilityFocused($focused, equals: s.id)
            if s.canWriteNote && api.can("clients") {
                CaseworkRowButton(visible: CaseworkWords.writeNow,
                                  name: "\(CaseworkWords.writeNow): the case note for \(s.client), \(formatDateTime(s.startAt))",
                                  systemImage: "square.and.pencil") { writeNote(s) }
            }
            if api.can("clients") {
                if let track = s.trackId, s.workLogId != nil {
                    CaseworkLink(route: .track(id: track, clientId: s.clientId)) {
                        Label(CaseworkWords.openTrack, systemImage: "list.bullet.rectangle")
                            .font(.callout).frame(minHeight: 44, alignment: .leading).contentShape(Rectangle())
                    }
                    .buttonStyle(.borderless)
                    .accessibilityLabel("\(CaseworkWords.openTrack) for \(s.client)" + (s.trackTitle.map { ": \($0)" } ?? ""))
                    .accessibilityInputLabels([CaseworkWords.openTrack])
                }
                CaseworkLink(route: .client(s.clientId)) {
                    Label(CaseworkWords.openClient, systemImage: "person.crop.circle")
                        .font(.callout).frame(minHeight: 44, alignment: .leading).contentShape(Rectangle())
                }
                .buttonStyle(.borderless)
                .accessibilityLabel("Open the client record for \(s.client)")
                .accessibilityInputLabels([CaseworkWords.openClient, "Open the client record for \(s.client)"])
            }
        }
        .padding(.vertical, 2)
    }

    private func writeNote(_ s: ClosedSession) {
        let target = SessionNoteTarget(sessionId: s.id, clientId: s.clientId, clientName: s.client, trackId: s.trackId,
                                       sessionDate: String(s.startAt.prefix(10)), startAt: s.startAt, noteSubject: nil)
        noteSaved = nil
        noteRequest = SessionNoteRequest(target: target, arrival: target.contextLine + ".")
    }

    /// The editor closed: a saved note is said once, and the list is read again (the session no
    /// longer waits for its note).
    private func afterNote() {
        guard let message = noteSaved else { return }
        noteSaved = nil
        confirmation = message
        announceAfterDismiss(message)
        Task { await load() }
    }

    private func apply() async {
        if typed.refuses(&error) { return }
        applied = draft
        busy = true
        await load(announcing: true)
        busy = false
    }

    private func clear() async {
        draft = ClosedFilters()
        applied = draft
        typed = TypedEntries()
        cleared += 1
        busy = true
        await load(announcing: true)
        busy = false
    }

    /// The first page for the filters last applied. `announcing`: the filters changed, so the
    /// count (or the server's empty text) is said once.
    private func load(announcing: Bool = false) async {
        let sent = applied
        var field: String?
        do {
            error = nil
            let r: ClosedSessionsReply = try await api.call("closed_sessions", query: sent.query(offset: 0),
                                                            refusal: { field = caseworkField($0, ClosedFilters.fieldName) })
            guard sent == applied else { return }
            reply = r
            sessions = r.sessions
            total = r.total
            paging = ShowMore(more: r.more, count: r.sessions.count, offset: r.offset)
            if announcing { announce(r.sessions.isEmpty ? r.emptyText : CaseworkWords.closedCount(r.total ?? r.sessions.count)) }
        } catch {
            guard sent == applied else { return }
            showFormError(error.localizedDescription, in: &self.error, field: field)
        }
    }

    private func loadMore() async {
        guard paging.begin() else { return }
        let token = paging.token
        do {
            let r: ClosedSessionsReply = try await api.call("closed_sessions", query: applied.query(offset: paging.next))
            guard paging.token == token else { return }
            let fresh = ShowMore.fresh(r.sessions, known: sessions)
            sessions += fresh
            total = r.total ?? total
            paging.ended(more: r.more, count: r.sessions.count, offset: r.offset)
            showedMore(fresh.count) { focused = fresh.first?.id }
        } catch {
            guard paging.token == token else { return }
            showMoreFailed(&paging, error)
        }
    }
}

// MARK: - Several ended sessions at once

/// The Schedule's bulk form (close_sessions_choices, close_sessions): its words, its
/// confirmation and who was left out are the server's.
struct CloseSessionsSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    /// The server's sentence and who was left out: shown and said by the Schedule once the sheet has gone.
    let onDone: (String) -> Void
    @State private var choices: CloseSessionsChoices?
    @State private var chosen: Set<Int> = []
    @State private var to = ""
    @State private var error: String?
    @State private var busy = false
    @State private var confirming = false

    private var title: String { choices?.title ?? CaseworkWords.bulkTitle }
    private var button: String { choices?.button ?? CaseworkWords.bulkButton }

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: title) {
                if let c = choices {
                    Section {
                        if c.sessions.isEmpty { Text("No ended sessions are waiting for an outcome.").foregroundStyle(Color.secondaryText) }
                        ForEach(c.sessions) { s in chooser(s, first: s.id == c.sessions.first?.id, group: c.sessionsLabel) }
                    } header: {
                        Text(c.sessionsLabel).macSectionHeading().accessibilityAddTraits(.isHeader)
                    }
                    HelpedPicker(c.toLabel, errorName: c.toLabel, selection: $to) {
                        ForEach(c.toChoices, id: \.value) { Text($0.label).tag($0.value) }
                    }
                    CaseworkFormButton(title: c.button, busy: busy) { submit(c) }
                        .confirmationDialog(c.confirm, isPresented: $confirming, titleVisibility: .visible) {
                            Button(c.button) { Task { await send() } }
                            Button("Cancel", role: .cancel) {}
                        }
                } else if error == nil {
                    ProgressView(CaseworkWords.bulkLoading)
                }
            }
            .navigationTitle(title)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() }.disabled(busy) }
            }
            .interactiveDismissDisabled(busy)
            .task { await load() }
        }
    }

    /// One session's switch. The first carries the group's error ("choose at least one session").
    @ViewBuilder private func chooser(_ s: CloseSessionsChoices.Ended, first: Bool, group: String) -> some View {
        let toggle = Toggle(s.label, isOn: Binding(get: { chosen.contains(s.id) },
                                                   set: { on in if on { chosen.insert(s.id) } else { chosen.remove(s.id) } }))
        if first { toggle.errorField(group, spokenLabel: s.label) } else { toggle }
    }

    private func submit(_ c: CloseSessionsChoices) {
        guard !chosen.isEmpty else {
            showFormError(CaseworkWords.bulkNone, in: &error, field: c.sessionsLabel)
            return
        }
        confirming = true
    }

    private func load() async {
        do {
            let c: CloseSessionsChoices = try await api.call("close_sessions_choices")
            choices = c
            // A session recorded elsewhere meanwhile is no longer a choice.
            chosen = chosen.intersection(c.sessions.map(\.id))
            if !c.toChoices.contains(where: { $0.value == to }) { to = c.toDefault }
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }

    private func send() async {
        guard let c = choices, !busy else { return }
        busy = true
        error = nil
        defer { busy = false }
        var skipped: [CloseSessionsResult.Skipped] = []
        var field: String?
        do {
            let r: CloseSessionsResult = try await api.call("close_sessions", body: ["session_ids": chosen.sorted(), "to": to], refusal: { reply in
                skipped = CloseSessionsResult.skipped(inRefusal: reply)
                field = caseworkField(reply) { $0 == "to" ? c.toLabel : $0 == "session_ids" ? c.sessionsLabel : nil }
            })
            onDone(CloseSessionsResult.said(r.message ?? "\(r.recorded) recorded.", skipped: r.skipped))
            dismiss()
        } catch {
            let said = CloseSessionsResult.said(error.localizedDescription, skipped: skipped)
            // Nothing was recorded: what can still be chosen is read again, behind the sentence.
            if !skipped.isEmpty { await load() }
            showFormError(said, in: &self.error, field: field)
        }
    }
}

// MARK: - Homework practice updates and staff feedback

struct PracticeUpdatesView: View {
    @EnvironmentObject var api: API
    let clientId: Int
    var homeworkId: Int? = nil
    var homeworkTitle: String? = nil
    @State private var updates: [PracticeUpdate] = []
    @State private var reply: PracticeReply?
    @State private var total: Int?
    @State private var paging = ShowMore()
    @State private var error: String?
    @State private var confirmation: String?
    @State private var editing: PracticeUpdate?
    @State private var sheetResult: String?
    @AccessibilityFocusState private var focused: Int?

    private var title: String {
        homeworkTitle.map { "\(CaseworkWords.practiceTitle): \($0)" } ?? CaseworkWords.practiceTitle
    }

    var body: some View {
        List {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            if let confirmation {
                Text(confirmation).font(.callout.weight(.medium)).foregroundStyle(Color.brandTeal)
            }
            if let reply {
                Text(reply.note).font(.callout)
                HeadedSection(CaseworkWords.counted(CaseworkWords.practiceTitle, shown: updates.count, total: total)) {
                    if updates.isEmpty { Text(reply.emptyText).foregroundStyle(Color.secondaryText) }
                    ScopedForEach("practice", updates) { update in row(update) }
                    ShowMoreRow(noun: CaseworkWords.practiceNoun, paging: paging) { Task { await loadMore() } }
                }
            } else if error == nil {
                ProgressView(CaseworkWords.practiceLoading)
            }
        }
        .navigationTitle(title)
        .navigationBarTitleDisplayMode(.inline)
        .sheet(item: $editing, onDismiss: afterSheet) { update in
            PracticeFeedbackSheet(update: update, label: reply?.feedbackLabel ?? CaseworkWords.feedbackLabel,
                                  most: reply?.feedbackMax ?? 2000) { message, saved in
                sheetResult = message
                if let saved, let i = updates.firstIndex(where: { $0.id == saved.id }) { updates[i] = saved }
            }
        }
        .screenRefreshable { await load() }
        .task { await load() }
    }

    @ViewBuilder private func row(_ u: PracticeUpdate) -> some View {
        let reported = formatDate(u.createdAt)
        VStack(alignment: .leading, spacing: 4) {
            VStack(alignment: .leading, spacing: 3) {
                Text(u.homeworkTitle).font(.body.weight(.semibold))
                Text("\(u.line) · reported \(reported)").font(.caption).foregroundStyle(Color.secondaryText)
                if let notes = u.notes { Text(notes).font(.callout) }
                if let feedback = u.staffFeedback {
                    Text("Feedback: \(feedback)").font(.callout)
                    let who = [u.feedbackBy.map { "By \($0)" }, u.feedbackAt.map(formatDateTime)].compactMap { $0 }.joined(separator: " · ")
                    if !who.isEmpty { Text(who).font(.caption).foregroundStyle(Color.secondaryText) }
                } else {
                    Text(CaseworkWords.noFeedback).font(.caption).foregroundStyle(Color.secondaryText)
                }
            }
            .rowSummary(u.spoken(reported: reported, feedbackWhen: u.feedbackAt.map(formatDateTime)))
            .accessibilityFocused($focused, equals: u.id)
            CaseworkRowButton(visible: u.feedbackButton, name: u.feedbackButtonName(reported: reported),
                              systemImage: "text.bubble") { editing = u }
        }
        .padding(.vertical, 2)
    }

    private var query: [String: String] {
        homeworkId.map { ["homework_id": String($0)] } ?? ["client_id": String(clientId)]
    }

    /// The feedback sheet closed: its result is shown and said once, and VoiceOver goes back to the update.
    private func afterSheet() {
        guard let message = sheetResult else { return }
        sheetResult = nil
        confirmation = message
        announceAfterDismiss(message)
    }

    private func load() async {
        do {
            error = nil
            let r: PracticeReply = try await api.call("homework_practice", query: query)
            reply = r
            updates = r.updates
            total = r.total
            paging = ShowMore(more: r.more, count: r.updates.count, offset: r.offset)
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }

    private func loadMore() async {
        guard paging.begin() else { return }
        let token = paging.token
        do {
            var q = query
            q["offset"] = String(paging.next)
            let r: PracticeReply = try await api.call("homework_practice", query: q)
            guard paging.token == token else { return }
            let fresh = ShowMore.fresh(r.updates, known: updates)
            updates += fresh
            total = r.total ?? total
            paging.ended(more: r.more, count: r.updates.count, offset: r.offset)
            showedMore(fresh.count) { focused = fresh.first?.id }
        } catch {
            guard paging.token == token else { return }
            showMoreFailed(&paging, error)
        }
    }
}

struct PracticeFeedbackSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let update: PracticeUpdate
    let label: String
    let most: Int
    /// The server's sentence and the update as it now is.
    let onSaved: (String, PracticeUpdate?) -> Void
    @State private var text = ""
    @State private var opened = false
    @State private var error: String?
    @State private var busy = false
    @State private var askingDiscard = false

    private var typed: String { text.trimmingCharacters(in: .whitespacesAndNewlines) }
    private var hasChanges: Bool { opened && typed != (update.staffFeedback ?? "").trimmingCharacters(in: .whitespacesAndNewlines) }
    private var button: String { update.staffFeedback == nil ? CaseworkWords.saveFeedback : CaseworkWords.updateFeedback }

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: label) {
                Text(update.heading(reported: formatDate(update.createdAt))).font(.callout)
                if let notes = update.notes { Text(notes).font(.callout).foregroundStyle(Color.secondaryText) }
                CaptionedField(label: "\(label) (required)", text: $text, prompt: label, lines: 3...10, errorName: label)
                    .keeps($text, to: most)
            }
            .navigationTitle(label)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }.disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    Button(busy ? CaseworkWords.wait : button) { Task { await save() } }.disabled(busy)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard the feedback you typed?",
                                 asking: $askingDiscard) { dismiss() }
            .task {
                guard !opened else { return }
                text = update.staffFeedback ?? ""
                opened = true
            }
        }
    }

    private func save() async {
        guard !typed.isEmpty else {
            showFormError(CaseworkWords.feedbackEmpty, in: &error, field: label)
            return
        }
        busy = true
        error = nil
        defer { busy = false }
        var field: String?
        do {
            let r: PracticeFeedbackReply = try await api.call("homework_feedback", body: ["practice_id": update.id, "feedback": typed],
                                                              refusal: { field = caseworkField($0) { $0 == "feedback" ? label : nil } })
            onSaved(r.message ?? CaseworkWords.feedbackSaved, r.update)
            dismiss()
        } catch {
            showFormError(error.localizedDescription, in: &self.error, field: field)
        }
    }
}

// MARK: - A note's casework buttons

/// After a note on the track screen and the client record: "Draft homework from this note"
/// (the track screen, with the AI feature on) and "Earlier versions (N)" (a note that was edited).
struct NoteCaseworkButtons: View {
    @EnvironmentObject var api: API
    @Environment(\.caseworkScreens) private var screens
    @Environment(\.screenSheets) private var sheets
    let note: Note
    /// The track homework is drafted for; nil where none is drafted (the client record).
    var track: Track? = nil
    /// A refusal of the draft: the screen's error summary.
    var failed: (String) -> Void = { _ in }
    /// The Assign homework form's result, and that the form has closed (the screen then says it).
    var assigned: (String) -> Void = { _ in }
    var closed: () -> Void = {}
    @State private var drafting = false

    private var offersDraft: Bool {
        track != nil && api.can("clients") && api.aiHas("homework_draft") && api.serverAtLeast(4, 49)
    }

    var body: some View {
        if offersDraft {
            CaseworkRowButton(visible: CaseworkWords.draftHomework, name: "\(CaseworkWords.draftHomework): \(note.subject)",
                              systemImage: "sparkles", busy: drafting) { Task { await draft() } }
        }
        if note.versions > 0 {
            CaseworkLink(route: .versions(noteId: note.id, subject: note.subject)) {
                Text(CaseworkWords.earlierVersions(note.versions))
                    .font(.callout).frame(minHeight: 44, alignment: .leading).contentShape(Rectangle())
            }
            .buttonStyle(.borderless)
            .accessibilityLabel("\(CaseworkWords.earlierVersions(note.versions)): \(note.subject)")
            .accessibilityInputLabels([CaseworkWords.earlierVersions(note.versions), "Earlier versions"])
        }
    }

    /// Asks for the draft, then opens the app's Assign homework form filled with it. Nothing is
    /// saved until Assign.
    private func draft() async {
        guard let track, !drafting else { return }
        drafting = true
        defer { drafting = false }
        announce(CaseworkWords.draftingHomework)
        do {
            let d: HomeworkDraft = try await api.call("ai_homework_draft", body: ["track_id": track.id, "note_id": note.id])
            sheets?.open(onDismiss: closed) {
                AssignHomeworkSheet(tracks: [track], draft: d) { message in assigned(message) }
            }
        } catch {
            failed(error.localizedDescription)
        }
    }
}

// MARK: - Documentation review: why a flagged note is acceptable

struct DocReviewAckSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    /// The note as it is listed now (its fingerprint is refreshed after a stale refusal).
    @State var item: DocReviewItem
    /// Reads the list again and returns this note as it now stands, or nil when it is no longer listed.
    let reload: () async -> DocReviewItem?
    /// The review was recorded: the server's sentence.
    let onDone: (String) -> Void
    /// The note changed and is no longer listed: the server's sentence, for the list's error summary.
    let onGone: (String) -> Void
    @State private var rationale = ""
    @State private var error: String?
    @State private var busy = false
    @State private var askingDiscard = false

    private var typed: String { rationale.trimmingCharacters(in: .whitespacesAndNewlines) }
    private static let box = "Why is this flag acceptable"

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: CaseworkWords.ackTitle) {
                Text("\(item.clientName), \(item.subject.isEmpty ? "(No subject)" : item.subject)").font(.body.weight(.semibold))
                if !item.flaggedFor.isEmpty { Text("Flagged for \(item.flaggedFor)").font(.callout) }
                CaptionedField(label: "\(CaseworkWords.ackLabel) (required)", text: $rationale, prompt: CaseworkWords.ackLabel,
                               lines: 3...10, errorName: Self.box)
                    .keeps($rationale, to: CaseworkWords.ackMax)
            }
            .navigationTitle(CaseworkWords.ackTitle)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if typed.isEmpty { dismiss() } else { askingDiscard = true } }.disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    Button(busy ? CaseworkWords.wait : CaseworkWords.ackTitle) { Task { await save() } }.disabled(busy)
                }
            }
            .discardChangesGuard(hasChanges: !typed.isEmpty, busy: busy, question: "Discard the reason you typed?",
                                 asking: $askingDiscard) { dismiss() }
        }
    }

    private func save() async {
        guard !typed.isEmpty else {
            showFormError(CaseworkWords.ackEmpty, in: &error, field: Self.box)
            return
        }
        busy = true
        error = nil
        defer { busy = false }
        var stale = false
        var field: String?
        do {
            let r: CaseworkMessage = try await api.call("doc_review_ack",
                                                        body: ["note_id": item.noteId, "fingerprint": item.fingerprint, "rationale": typed],
                                                        refusal: { reply in
                stale = (reply["stale"] as? Bool) == true
                field = caseworkField(reply) { $0 == "rationale" ? Self.box : nil }
            })
            onDone(r.message ?? "Review recorded.")
            dismiss()
        } catch {
            let message = error.localizedDescription
            guard stale else {
                showFormError(message, in: &self.error, field: field)
                return
            }
            // The note was edited since the list was read: the list is read again. Still
            // flagged, the form stays with what was typed and takes the note as it now is.
            if let fresh = await reload() {
                item = fresh
                showFormError(message, in: &self.error)
            } else {
                onGone(message)
                dismiss()
            }
        }
    }
}

// MARK: - A referral added by staff

struct AddReferralSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    /// The server's sentence, said by the Referrals screen once the sheet has gone.
    let onDone: (String) -> Void
    @State private var name = ""
    @State private var reason = ""
    @State private var error: String?
    @State private var busy = false
    @State private var askingDiscard = false
    /// Sent as idem_key, so trying again after a lost reply does not add the referral twice.
    @State private var idem = IdemKey()

    private var hasChanges: Bool { !(name + reason).trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: CaseworkWords.addReferral) {
                CaptionedField(label: CaseworkWords.referralName, text: $name, prompt: "Name", errorName: "Name")
                    .keeps($name, to: CaseworkWords.referralNameMax)
                CaptionedField(label: CaseworkWords.referralReason, text: $reason, prompt: "Reason", lines: 2...6, errorName: "Reason")
                    .keeps($reason, to: CaseworkWords.referralReasonMax)
            }
            .navigationTitle(CaseworkWords.addReferral)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }.disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    Button(busy ? CaseworkWords.wait : CaseworkWords.referralSave) { Task { await save() } }.disabled(busy)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: CaseworkWords.referralDiscard,
                                 asking: $askingDiscard) { dismiss() }
        }
    }

    private func save() async {
        if let problem = ReferralEntry.problem(name: name) {
            showFormError(problem.message, in: &error, field: problem.field)
            return
        }
        busy = true
        error = nil
        defer { busy = false }
        var body = ReferralEntry.body(name: name, reason: reason)
        body["idem_key"] = idem.key(for: body)
        var field: String?
        do {
            let r: CaseworkMessage = try await api.call("add_referral", body: body,
                                                        refusal: { field = caseworkField($0, ReferralEntry.fieldName) })
            idem.answered()
            onDone(r.message ?? "Referral created.")
            dismiss()
        } catch {
            idem.failed(error)
            showFormError(IdemKey.message(for: error, what: "the referral"), in: &self.error, field: field)
        }
    }
}

// MARK: - A draft invoice from a track

/// The track screen's Invoice group: what Generate invoice would bill (the server's sentence),
/// and the button when the server offers it. Not shown to an older server or without client access.
struct TrackInvoiceSection: View {
    @EnvironmentObject var api: API
    @Environment(\.caseworkScreens) private var screens
    let trackId: Int
    /// Changes when the track's hours or expenses change, so the figures are read again.
    let reloadToken: String
    /// The server's sentence once an invoice is made: the track screen shows it.
    let created: (String) -> Void
    /// A refusal: the track screen's error summary.
    let failed: (String) -> Void
    @State private var preview: InvoicePreview?
    @State private var problem: String?
    @State private var busy = false
    @State private var confirming = false
    /// Sent as idem_key, so trying again after a lost reply does not make a second invoice.
    @State private var idem = IdemKey()

    var body: some View {
        if api.serverAtLeast(4, 49) && api.can("clients") {
            HeadedSection(CaseworkWords.invoiceHeading) {
                if let preview {
                    if !preview.summary.isEmpty { Text(preview.summary).font(.callout) }
                    if preview.canGenerate {
                        Button { confirming = true } label: {
                            Label(busy ? CaseworkWords.wait : preview.button, systemImage: "doc.badge.plus")
                        }
                        .disabled(busy)
                        .accessibilityValue(busy ? CaseworkWords.working : "")
                        .confirmationDialog(preview.confirm, isPresented: $confirming, titleVisibility: .visible) {
                            Button(CaseworkWords.invoiceGenerate) { Task { await generate() } }
                            Button("Cancel", role: .cancel) {}
                        }
                    }
                } else if let problem {
                    Text(problem)
                    Button(CaseworkWords.invoiceRetry) { Task { await load() } }
                        .accessibilityLabel(CaseworkWords.invoiceRetryName)
                } else {
                    ProgressView(CaseworkWords.invoiceLoading)
                }
            }
            .sectionLoad(id: reloadToken) { await load() }
        }
    }

    private func load() async {
        do {
            let p: InvoicePreview = try await api.call("invoice_preview", query: ["track_id": String(trackId)])
            preview = p
            problem = nil
        } catch {
            // What was read before stays on screen; with nothing read, the reason and Try again.
            if preview == nil { problem = error.localizedDescription }
        }
    }

    private func generate() async {
        guard !busy else { return }
        busy = true
        defer { busy = false }
        var body: [String: Any] = ["track_id": trackId]
        body["idem_key"] = idem.key(for: body)
        do {
            let made: GeneratedInvoice = try await api.call("generate_invoice", body: body)
            idem.answered()
            let message = made.message ?? "Draft invoice created."
            created(message)
            await load()
            // The new invoice opens; the sentence is said once the new screen has taken VoiceOver.
            if made.id > 0 { screens?.open(.invoice(id: made.id, number: made.invoiceNumber)) }
            Task { @MainActor in
                try? await Task.sleep(nanoseconds: 700_000_000)
                A11y.announce(message, queued: true)
            }
        } catch {
            idem.failed(error)
            failed(IdemKey.message(for: error, what: "the invoice"))
        }
    }
}

// MARK: - Client requests: several closed at once

struct CloseRequestsSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    /// The open requests that can be closed together (never a records request).
    let requests: [PortalRequestItem]
    /// The server's sentence, said by the list once the sheet has gone.
    let onDone: (String) -> Void
    /// Nothing was changed because the requests are no longer open: the list is read again behind the form.
    let onStale: () -> Void
    @State private var chosen: Set<Int> = []
    @State private var to = CaseworkWords.closeChoices[0]
    @State private var error: String?
    @State private var busy = false

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: CaseworkWords.closeSeveral) {
                Section {
                    ForEach(requests) { r in chooser(r, first: r.id == requests.first?.id) }
                } header: {
                    Text(CaseworkWords.openRequests).macSectionHeading().accessibilityAddTraits(.isHeader)
                }
                HelpedPicker(CaseworkWords.setThemTo, errorName: CaseworkWords.setThemTo, selection: $to) {
                    ForEach(CaseworkWords.closeChoices, id: \.self) { Text($0).tag($0) }
                }
                CaseworkFormButton(title: CaseworkWords.closeChosen, busy: busy) { Task { await send() } }
            }
            .navigationTitle(CaseworkWords.closeSeveral)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() }.disabled(busy) }
            }
            .interactiveDismissDisabled(busy)
        }
    }

    @ViewBuilder private func chooser(_ r: PortalRequestItem, first: Bool) -> some View {
        let label = RequestClosing.choice(client: r.clientName, type: r.typeLabel, sent: formatDate(r.createdAt))
        let toggle = Toggle(label, isOn: Binding(get: { chosen.contains(r.id) },
                                                 set: { on in if on { chosen.insert(r.id) } else { chosen.remove(r.id) } }))
        if first { toggle.errorField(CaseworkWords.openRequests, spokenLabel: label) } else { toggle }
    }

    private func send() async {
        guard !busy else { return }
        guard !chosen.isEmpty else {
            showFormError(CaseworkWords.closeNone, in: &error, field: CaseworkWords.openRequests)
            return
        }
        busy = true
        error = nil
        defer { busy = false }
        var field: String?
        var changedNothing = false
        do {
            let r: CaseworkMessage = try await api.call("portal_requests_close", body: ["request_ids": chosen.sorted(), "to": to], refusal: { reply in
                changedNothing = reply["closed"] != nil
                field = caseworkField(reply) { $0 == "to" ? CaseworkWords.setThemTo : $0 == "request_ids" ? CaseworkWords.openRequests : nil }
            })
            onDone(r.message ?? "Requests set to \(to).")
            dismiss()
        } catch {
            if changedNothing { onStale() }
            showFormError(error.localizedDescription, in: &self.error, field: field)
        }
    }
}

// MARK: - Earlier versions of a note

struct NoteVersionsView: View {
    @EnvironmentObject var api: API
    let noteId: Int
    let subject: String
    @State private var reply: NoteVersionsReply?
    @State private var error: String?

    var body: some View {
        List {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            if let reply {
                Text("\(reply.subject.isEmpty ? subject : reply.subject), written \(formatDateTime(reply.createdAt))").font(.callout)
                if reply.versions.isEmpty { Text(CaseworkWords.versionsEmpty).foregroundStyle(Color.secondaryText) }
                ScopedForEach("note-version", reply.versions) { version in
                    HeadedSection(version.subject) {
                        VStack(alignment: .leading, spacing: 4) {
                            if !version.line.isEmpty { Text(version.line).font(.caption).foregroundStyle(Color.secondaryText) }
                            Text(version.body).font(.callout).readingText()
                        }
                        // One item per version: its line, then all of its text.
                        .accessibilityElement(children: .combine)
                    }
                }
            } else if error == nil {
                ProgressView(CaseworkWords.versionsLoading)
            }
        }
        .navigationTitle(reply?.heading ?? "Earlier versions")
        .navigationBarTitleDisplayMode(.inline)
        .screenRefreshable { await load() }
        .task { await load() }
    }

    private func load() async {
        do {
            error = nil
            reply = try await api.call("note_versions", query: ["note_id": String(noteId)])
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}

// MARK: - AI quality

struct AIQualityView: View {
    @EnvironmentObject var api: API
    @State private var reply: AIQualityReply?
    @State private var requests: [AIQualityRequest] = []
    @State private var error: String?
    @State private var confirmation: String?
    @State private var rating: AIQualityRequest?
    @State private var sheetResult: String?
    @AccessibilityFocusState private var focused: Int?

    var body: some View {
        List {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            if let confirmation {
                Text(confirmation).font(.callout.weight(.medium)).foregroundStyle(Color.brandTeal)
            }
            if let reply {
                if let intro = reply.intro { Text(intro).font(.callout) }
                if reply.isAdmin {
                    HeadedSection(CaseworkWords.qualityLast30) {
                        if reply.summary.isEmpty { Text("No AI requests in the last 30 days.").foregroundStyle(Color.secondaryText) }
                        ScopedIndexedForEach("ai-summary", reply.summary) { _, line in Text(line).font(.callout) }
                    }
                    HeadedSection(CaseworkWords.qualityStaff) {
                        if reply.staffFeedback.isEmpty { Text(CaseworkWords.qualityNoStaff).foregroundStyle(Color.secondaryText) }
                        ScopedIndexedForEach("ai-staff", reply.staffFeedback) { _, line in Text(line).font(.callout) }
                    }
                }
                HeadedSection(CaseworkWords.qualityHeading(requests.count)) {
                    if requests.isEmpty { Text(CaseworkWords.qualityEmpty).foregroundStyle(Color.secondaryText) }
                    ScopedForEach("ai-request", requests) { request in row(request) }
                }
            } else if error == nil {
                ProgressView(CaseworkWords.qualityLoading)
            }
        }
        .navigationTitle(CaseworkWords.qualityTitle)
        .navigationBarTitleDisplayMode(.inline)
        .sheet(item: $rating, onDismiss: afterSheet) { request in
            AIRatingSheet(request: request, form: reply) { message, rated, comment in
                sheetResult = message
                if let i = requests.firstIndex(where: { $0.id == request.id }) {
                    requests[i].rating = rated
                    requests[i].comment = comment
                }
            }
        }
        .screenRefreshable { await load() }
        .task { await load() }
    }

    @ViewBuilder private func row(_ r: AIQualityRequest) -> some View {
        VStack(alignment: .leading, spacing: 4) {
            VStack(alignment: .leading, spacing: 3) {
                Text(r.title).font(.body.weight(.medium))
                if !r.detail.isEmpty { Text(r.detail).font(.caption).foregroundStyle(Color.secondaryText) }
                if let rated = r.rating {
                    Text("Rated \(rated)").font(.callout)
                    if !r.comment.isEmpty { Text("Feedback: \(r.comment)").font(.callout) }
                } else {
                    Text(CaseworkWords.notRated).font(.caption).foregroundStyle(Color.secondaryText)
                }
            }
            .rowSummary(r.spoken)
            .accessibilityFocused($focused, equals: r.id)
            CaseworkRowButton(visible: r.rateButton, name: r.rateButtonName, systemImage: "hand.thumbsup") { rating = r }
        }
        .padding(.vertical, 2)
    }

    private func afterSheet() {
        guard let message = sheetResult else { return }
        sheetResult = nil
        confirmation = message
        announceAfterDismiss(message)
    }

    private func load() async {
        do {
            error = nil
            let r: AIQualityReply = try await api.call("ai_quality")
            reply = r
            requests = r.requests
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}

struct AIRatingSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let request: AIQualityRequest
    /// The server's labels, choices and limit.
    let form: AIQualityReply?
    /// The server's sentence, the rating and the comment as saved.
    let onSaved: (String, String, String) -> Void
    @State private var rating = ""
    @State private var comment = ""
    @State private var opened = false
    @State private var error: String?
    @State private var busy = false
    @State private var askingDiscard = false

    private var ratingLabel: String { form?.ratingLabel ?? CaseworkWords.ratingLabel }
    private var commentLabel: String { form?.commentLabel ?? CaseworkWords.commentLabel }
    private var typed: String { comment.trimmingCharacters(in: .whitespacesAndNewlines) }
    private var hasChanges: Bool { opened && (rating != (request.rating ?? "") || typed != request.comment.trimmingCharacters(in: .whitespacesAndNewlines)) }

    var body: some View {
        let title = CaseworkWords.ratingTitle(request.id)
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: title) {
                Text(request.title).font(.callout)
                if !request.detail.isEmpty { Text(request.detail).font(.caption).foregroundStyle(Color.secondaryText) }
                HelpedPicker("\(ratingLabel) (required)", errorName: ratingLabel, selection: $rating) {
                    Text(CaseworkWords.chooseRating).tag("")
                    ForEach(form?.ratings ?? [], id: \.self) { Text($0).tag($0) }
                }
                CaptionedField(label: commentLabel, text: $comment, prompt: "Feedback", lines: 2...8, errorName: "Feedback")
                    .keeps($comment, to: form?.commentMax ?? 1000)
            }
            .navigationTitle(title)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }.disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    Button(busy ? CaseworkWords.wait : (form?.button ?? CaseworkWords.saveFeedback)) { Task { await save() } }.disabled(busy)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this rating?",
                                 asking: $askingDiscard) { dismiss() }
            .task {
                guard !opened else { return }
                rating = request.rating ?? ""
                comment = request.comment
                opened = true
            }
        }
    }

    private func save() async {
        guard !rating.isEmpty else {
            showFormError(CaseworkWords.ratingMissing, in: &error, field: ratingLabel)
            return
        }
        busy = true
        error = nil
        defer { busy = false }
        var field: String?
        do {
            let r: CaseworkMessage = try await api.call("ai_quality_rate", body: ["usage_id": request.id, "rating": rating, "comment": typed],
                                                        refusal: { field = caseworkField($0) { $0 == "rating" ? ratingLabel : $0 == "comment" ? "Feedback" : nil } })
            onSaved(r.message ?? "Feedback saved.", rating, typed)
            dismiss()
        } catch {
            showFormError(error.localizedDescription, in: &self.error, field: field)
        }
    }
}

// MARK: - A work entry's signature

/// "View signature" after a signed work entry. The picture is asked for each time and held only
/// while its sheet is open: never written to the device, never in the offline copy.
struct WorkLogSignatureButton: View {
    @Environment(\.screenSheets) private var sheets
    let logId: Int
    /// The entry's own summary line, which the button's name ends with.
    let entry: String

    var body: some View {
        CaseworkRowButton(visible: CaseworkWords.viewSignature, name: "\(CaseworkWords.viewSignature): \(entry)",
                          systemImage: "signature") {
            sheets?.open { WorkLogSignatureSheet(logId: logId) }
        }
    }
}

struct WorkLogSignatureSheet: View {
    @EnvironmentObject var api: API
    @EnvironmentObject private var lock: AppLock
    @Environment(\.dismiss) private var dismiss
    let logId: Int
    @State private var signature: WorkLogSignature?
    @State private var error: String?

    var body: some View {
        RoutedStack {
            List {
                #if os(macOS)
                MacSheetTitle(CaseworkWords.signatureTitle)
                #endif
                if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
                if let signature {
                    if !signature.text.isEmpty { Text(signature.text) }
                    if let picture = Self.picture(signature) {
                        picture.resizable().scaledToFit()
                            .frame(maxWidth: .infinity, maxHeight: 240)
                            // On white in both appearances: a signature is dark ink.
                            .padding(8).background(Color.white)
                            .accessibilityLabel(signature.alt)
                    } else {
                        Text(CaseworkWords.signatureUnreadable)
                    }
                } else if error == nil {
                    ProgressView(CaseworkWords.signatureLoading)
                }
            }
            .navigationTitle(CaseworkWords.signatureTitle)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .confirmationAction) { Button("Done") { dismiss() } } }
            .task { await load() }
            // Nothing of the client's stays on screen or in memory under the lock.
            .onValueChange(of: lock.locked) { locked in
                if locked {
                    signature = nil
                    dismiss()
                }
            }
        }
    }

    private static func picture(_ signature: WorkLogSignature) -> Image? {
        guard let data = signature.imageData else { return nil }
        #if os(macOS)
        return NSImage(data: data).map { Image(nsImage: $0) }
        #else
        return UIImage(data: data).map { Image(uiImage: $0) }
        #endif
    }

    private func load() async {
        do {
            signature = try await api.call("work_log_signature", query: ["id": String(logId)])
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}
