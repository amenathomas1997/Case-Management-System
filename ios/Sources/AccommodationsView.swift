import SwiftUI

struct WorksiteRow: Decodable, Identifiable {
    let id: Int; let employer: String?; let jobTitle: String?; let status: String
    let assessmentDate: String?; let followUpDate: String?; let clientName: String; let clientId: Int
    private enum CodingKeys: String, CodingKey { case id, employer, jobTitle, status, assessmentDate, followUpDate, clientName, clientId }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        employer = try? c.decodeIfPresent(String.self, forKey: .employer)
        jobTitle = try? c.decodeIfPresent(String.self, forKey: .jobTitle)
        status = (try? c.decode(String.self, forKey: .status)) ?? ""
        assessmentDate = try? c.decodeIfPresent(String.self, forKey: .assessmentDate)
        followUpDate = try? c.decodeIfPresent(String.self, forKey: .followUpDate)
        clientName = (try? c.decode(String.self, forKey: .clientName)) ?? ""
        clientId = (try? c.decode(Int.self, forKey: .clientId)) ?? 0
    }
}
/// The server lists the 300 most recently updated assessments; `total` is how many match in
/// all (nil from an older server that does not say).
struct WorksiteRowsResponse: Decodable { let assessments: [WorksiteRow]; let total: Int? }
struct Worksite: Decodable {
    let id: Int; let clientId: Int; let employer: String?; let jobTitle: String?
    let worksiteLocation: String?; let assessmentDate: String?; let jobTasks: String?
    let barriers: String?; let recommendations: String?; let status: String
    let followUpDate: String?; let outcome: String?
    let clientName: String?
    /// When it was last changed (4.28.0), sent back as loaded_at; nil from an older server.
    let updatedAt: String?
}
/// save_worksite's reply, read only for the new updated_at (4.28.0) when the server sends it.
private struct WorksiteSaveStamp: Decodable { let updatedAt: String? }
struct WorksiteResponse: Decodable { let assessment: Worksite }

let worksiteStatuses = ["Scheduled", "Assessed", "Recommendations Sent", "Implemented", "Follow-up", "Closed"]

struct AccommodationsView: View {
    @EnvironmentObject var api: API
    @State private var rows: [WorksiteRow] = []
    /// How many assessments match in all: the server lists only the 300 most recently updated.
    @State private var total: Int?
    /// One client's assessments (nil: everyone's), so one older than the newest 300 can be found.
    @State private var clientFilter: Int?
    @State private var loaded = false
    @State private var error: String?
    @State private var showNew = false
    /// The sheet's confirmation, spoken once the sheet has closed (see announceAfterDismiss).
    @State private var sheetResult: String?

    /// The list stops short of every matching assessment.
    private var isCut: Bool { loaded && (total ?? 0) > rows.count }
    private var cutNotice: String {
        "Showing the \(rows.count) most recently updated of \(total ?? rows.count) assessments. "
            + (clientFilter == nil ? "Choose a client above to find an older one." : "The website lists them all.")
    }

    var body: some View {
        // 4.44.0: on the Mac an assessment opens on Return or VO-Space, not when arrowed onto.
        OpeningList(WorksiteRoute.self) {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            NewRecordClientPicker(title: "Show assessments for", noneLabel: "All clients", includeClosed: true, selection: $clientFilter)
            // Said in words above the rows, so a missing older assessment is not taken as deleted.
            if isCut { Text(cutNotice).font(.callout) }
            // The empty-state claim only after a load has actually returned no rows.
            if loaded && rows.isEmpty {
                Text(clientFilter == nil ? "No worksite assessments yet." : "No worksite assessments for this client.")
            } else if !loaded && error == nil {
                ProgressView("Loading assessments…")
            }
            ScopedForEach("assessment", rows) { r in
                OpenRow(value: WorksiteRoute.assessment(r.id)) {
                    VStack(alignment: .leading, spacing: 3) {
                        Text(r.clientName).font(.body.weight(.semibold))
                        // Primary, not secondary: grey caption text is about 3.4:1 on a white row.
                        Text([r.employer, r.jobTitle].compactMap { $0 }.joined(separator: " · ")).font(.caption)
                        Text(r.status).font(.caption2.weight(.semibold)).foregroundStyle(Color.brand)
                    }
                }
            }
        }
        .routeDestination(for: WorksiteRoute.self) { route in
            switch route {
            case .assessment(let id): WorksiteDetailView(id: id, onChanged: { Task { await load() } })
            case .report(let id, let unsaved):
                BuiltDocumentView(navigationTitle: "Recommendation report", action: "worksite_report", query: ["id": String(id)],
                                  noun: "report", note: unsaved ? "Save the assessment first so the report includes your changes." : nil)
            }
        }
        .navigationTitle("Accommodations")
        .screenRefreshable { await load() }
        .task { await load() }
        .onValueChange(of: clientFilter) { _ in Task { await load(announceCount: true) } }
        .toolbar { ToolbarItem(placement: .primaryAction) { Button { showNew = true } label: { Image(systemName: "plus") }.accessibilityLabel("Add worksite assessment") } }
        .sheet(isPresented: $showNew, onDismiss: announceSheetResult) { WorksiteNewSheet { sheetResult = "Assessment created."; Task { await load() } } }
    }

    private func announceSheetResult() {
        if let message = sheetResult { announceAfterDismiss(message) }
        sheetResult = nil
    }

    /// `announceCount`: the client filter changed, and the rows below it changed with nothing spoken.
    private func load(announceCount: Bool = false) async {
        let filter = clientFilter
        do {
            error = nil
            let r: WorksiteRowsResponse = try await api.call("worksite_assessments", query: filter.map { ["client_id": String($0)] } ?? [:])
            guard filter == clientFilter else { return }   // another client was chosen meanwhile
            let wasCut = isCut
            rows = r.assessments; total = r.total; loaded = true
            if announceCount {
                announce((rows.isEmpty ? "No assessments listed." : "\(rows.count) assessment\(rows.count == 1 ? "" : "s") listed.")
                         + (isCut ? " " + cutNotice : ""))
            } else if isCut && !wasCut {
                // Once when the list first comes back cut short, not on every reload.
                announce(cutNotice)
            }
        } catch {
            guard filter == clientFilter else { return }
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}

struct WorksiteDetailView: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let id: Int
    let onChanged: () -> Void
    @State private var w: Worksite?
    /// The assessment's updated_at as loaded or last saved here (4.28.0), sent as loaded_at so
    /// a save does not undo a change someone else made since.
    @State private var loadedAt: String?
    @State private var error: String?
    @State private var busy = false
    @State private var loading = false
    /// Leaving with unsaved edits (Back, or the VoiceOver escape gesture): asked about first.
    @State private var askingLeave = false

    @State private var employer = ""; @State private var jobTitle = ""; @State private var location = ""
    @State private var jobTasks = ""; @State private var barriers = ""; @State private var recommendations = ""
    @State private var status = "Scheduled"; @State private var outcome = ""
    @State private var hasDate = false; @State private var date = Date()
    @State private var hasFollow = false; @State private var follow = Date()
    /// What the form held when it was loaded or last saved: anything different is unsaved.
    @State private var stored: [String]?
    /// 4.37.0 (S8): "Draft recommendations with AI" running, and its notice (incomplete).
    @State private var drafting = false
    @State private var draftNotice: String?
    /// The date boxes' unreadable text, which Save refuses (4.43.0).
    @State private var typed = TypedEntries()

    /// Every value Save sends, in a fixed order (the dates as the days the pickers show).
    private var current: [String] {
        [employer, jobTitle, location, jobTasks, barriers, recommendations, status, outcome,
         hasDate ? APIDate.day(date) : "", hasFollow ? APIDate.day(follow) : ""]
    }
    private var hasEdits: Bool { stored != nil && current != stored }

    var body: some View {
        // ErrorFocusForm: Save is in the toolbar and the form is long, so a refused save is
        // scrolled to and given VoiceOver focus rather than left in a banner row off screen.
        ErrorFocusForm(inNavigationStack: true, error: error) {
            // The form appears only once the stored assessment has loaded: a blank form saved
            // after a failed load would overwrite the record with empty fields.
            if let w {
                if let name = w.clientName, !name.isEmpty {
                    Section { LabeledContent("Client", value: name) }
                }
                HeadedSection("Worksite") {
                    // Names that stay visible once the stored values fill the fields.
                    WorksiteCaptionedField(label: "Employer", text: $employer)
                    WorksiteCaptionedField(label: "Job title", text: $jobTitle)
                    WorksiteCaptionedField(label: "Worksite location", text: $location)
                    // One typed box (4.43.0); empty is no date.
                    TypedDateField("Assessment date", day: .typedDay(on: $hasDate, $date), entries: typed, allowsEmpty: true)
                }
                HeadedSection("Essential job tasks") { LongTextBox("Essential job tasks", text: $jobTasks, minHeight: 70).accessibilityLabel("Essential job tasks") }
                HeadedSection("Barriers identified") { LongTextBox("Barriers identified", text: $barriers, minHeight: 70).accessibilityLabel("Barriers identified") }
                HeadedSection("Recommended accommodations") {
                    LongTextBox("Recommended accommodations", text: $recommendations, minHeight: 90).accessibilityLabel("Recommended accommodations")
                        .disabled(drafting)
                    // 4.37.0 (S8): accommodations.php's AI draft, from the typed job title, tasks
                    // and barriers; it goes into the field (below what was typed) and is saved only
                    // with Save.
                    if api.aiHas("draft") {
                        Button(drafting ? "Drafting…" : "Draft recommendations with AI") { Task { await draftRecommendations() } }
                            .disabled(drafting || busy)
                    }
                    if let draftNotice { Label(draftNotice, systemImage: "exclamationmark.triangle").font(.callout.weight(.semibold)) }
                }
                HeadedSection("Status & follow-up") {
                    Picker("Status", selection: $status) { ForEach(worksiteStatuses, id: \.self) { Text($0) } }
                    TypedDateField("Follow-up date", day: .typedDay(on: $hasFollow, $follow), entries: typed, allowsEmpty: true)
                }
                HeadedSection("Outcome notes") { LongTextBox("Outcome notes", text: $outcome, minHeight: 60).accessibilityLabel("Outcome notes") }
                // 4.37.0 (S8): the recommendation report, built from the saved assessment.
                Section {
                    #if os(macOS)
                    // A route on the Mac, so Go › Back closes only the report.
                    OpenButton(value: WorksiteRoute.report(id, unsaved: hasEdits)) { Text("Recommendation report") }
                    #else
                    NavigationLink("Recommendation report") {
                        BuiltDocumentView(navigationTitle: "Recommendation report", action: "worksite_report", query: ["id": String(id)],
                                          noun: "report", note: hasEdits ? "Save the assessment first so the report includes your changes." : nil)
                    }
                    #endif
                }
            } else if error == nil || loading {
                ProgressView("Loading assessment…")
            } else {
                Button { Task { await load() } } label: { Label("Try loading the assessment again", systemImage: "arrow.clockwise") }
            }
        }
        .navigationTitle("Assessment")
        .navigationBarTitleDisplayMode(.inline)
        // Load once: coming back to this screen must not replace edits that are not saved yet.
        .task { if w == nil { await load() } }
        // With unsaved edits, Back (and the VoiceOver escape gesture) asks first, as on the
        // Competency screen: leaving would otherwise throw the typed text away in silence.
        .navigationBarBackButtonHidden(hasEdits)
        .toolbar {
            if hasEdits {
                ToolbarItem(placement: .navigationBarLeading) {
                    Button { askingLeave = true } label: { Label("Back", systemImage: "chevron.backward").labelStyle(.titleAndIcon) }
                        .accessibilityHint("Asks what to do with your unsaved changes first.")
                        .disabled(busy)
                }
            }
            ToolbarItem(placement: .confirmationAction) { Button(busy ? "Saving…" : "Save") { Task { await save() } }.disabled(busy || w == nil) }
        }
        .accessibilityAction(.escape) {
            if busy { announce("Still saving. Wait for it to finish.") }
            else if hasEdits { askingLeave = true }
            else { dismiss() }
        }
        .confirmationDialog("Your changes to this assessment are not saved yet.", isPresented: $askingLeave, titleVisibility: .visible) {
            Button("Save, then go back") { Task { if await save(leaving: true) { dismiss() } } }
            Button("Discard changes", role: .destructive) { dismiss() }
            Button("Keep editing", role: .cancel) { }
        }
    }

    /// ai_worksite (4.37.0, S8): the typed fields are sent and nothing is saved; the field gets
    /// the merged text, and the result is said once.
    private func draftRecommendations() async {
        drafting = true; error = nil; draftNotice = nil
        announce("Drafting…")
        defer { drafting = false }
        do {
            let r: WorksiteDraftReply = try await api.call("ai_worksite", method: "POST", body: worksiteAIBody(
                id: id, jobTitle: jobTitle, jobTasks: jobTasks, barriers: barriers, recommendations: recommendations))
            // Merged here, below what was typed; typed text is never replaced.
            if let d = r.draft { recommendations = mergeDraft(recommendations, d) }
            else if recommendations.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty { recommendations = r.text }
            else { recommendations = mergeDraft(recommendations, r.text) }
            var said = r.message ?? "Recommendations drafted. Read and edit them, then save the assessment."
            if r.truncated == true { draftNotice = aiDraftIncomplete; said += " " + aiDraftIncomplete }
            if let left = placeholderNotice(recommendations) { said += " " + left }
            announce(said)
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }

    private func load() async {
        loading = true; defer { loading = false }
        do {
            error = nil
            let r: WorksiteResponse = try await api.call("worksite_assessment", query: ["id": String(id)])
            let a = r.assessment; w = a
            loadedAt = a.updatedAt
            employer = a.employer ?? ""; jobTitle = a.jobTitle ?? ""; location = a.worksiteLocation ?? ""
            jobTasks = a.jobTasks ?? ""; barriers = a.barriers ?? ""; recommendations = a.recommendations ?? ""
            status = a.status; outcome = a.outcome ?? ""
            if let d = a.assessmentDate, let pd = ymd(d) { hasDate = true; date = pd }
            if let d = a.followUpDate, let pd = ymd(d) { hasFollow = true; follow = pd }
            stored = current
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }
    /// True once the assessment is saved; false when the save failed. `leaving`: the screen
    /// closes next, which would cut off a confirmation spoken at once.
    @discardableResult private func save(leaving: Bool = false) async -> Bool {
        guard w != nil else { return false }
        if typed.refuses(&error) { return false }
        busy = true; error = nil
        let sent = current
        var b: [String: Any] = ["id": id, "employer": employer, "job_title": jobTitle, "worksite_location": location,
            "job_tasks": jobTasks, "barriers": barriers, "recommendations": recommendations, "status": status, "outcome": outcome]
        // The same calendar day the pickers show (and the one ymd() read), so a save can't shift it.
        b["assessment_date"] = hasDate ? APIDate.day(date) : ""
        b["follow_up_date"] = hasFollow ? APIDate.day(follow) : ""
        if let loadedAt, !loadedAt.isEmpty { b["loaded_at"] = loadedAt }
        do {
            let stamp: WorksiteSaveStamp = try await api.call("save_worksite", body: b)
            // The next save is checked against this one: the reply's updated_at, else read again.
            if let at = stamp.updatedAt, !at.isEmpty {
                loadedAt = at
            } else {
                let r: WorksiteResponse? = try? await api.call("worksite_assessment", query: ["id": String(id)])
                loadedAt = r?.assessment.updatedAt
            }
            // What was sent is now what is stored, so Back no longer asks about it.
            stored = sent
            busy = false
            if leaving { announceAfterDismiss("Assessment saved.") } else { announce("Assessment saved.") }
            onChanged()
            return true
        } catch { showFormError(error.localizedDescription, in: &self.error) }
        busy = false
        return false
    }
}

struct WorksiteNewSheet: View {
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    let onDone: () -> Void
    @State private var selectedClient: Int?
    @State private var employer = ""; @State private var jobTitle = ""
    @State private var date = Date(); @State private var busy = false; @State private var error: String?
    @State private var typed = TypedEntries()

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "New assessment") {
                NewRecordClientPicker(title: "Client (required)", selection: $selectedClient)
                WorksiteCaptionedField(label: "Employer", text: $employer)
                WorksiteCaptionedField(label: "Job title", text: $jobTitle)
                TypedDateField("Assessment date", date: $date, entries: typed)
            }
            .navigationTitle("New assessment")
            .navigationBarTitleDisplayMode(.inline)
            // A created assessment can't be called back once sent, so the sheet stays until it finishes.
            .toolbar {
                ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() }.disabled(busy) }
                ToolbarItem(placement: .confirmationAction) {
                    Button(busy ? "Creating…" : "Create") { Task { await submit() } }
                        .accessibilityHint(selectedClient == nil ? "Choose a client first." : "")
                        .disabled(busy || selectedClient == nil)
                }
            }
            .interactiveDismissDisabled(busy)
        }
    }
    private func submit() async {
        guard let cid = selectedClient else { return }
        if typed.refuses(&error) { return }
        busy = true; error = nil
        var body: [String: Any] = ["client_id": cid, "employer": employer, "job_title": jobTitle, "assessment_date": APIDate.day(date)]
        body["idem_key"] = idem.key(for: body)
        do { let _: OKResponse = try await api.call("add_worksite", body: body); idem.answered(); onDone(); dismiss() }
        catch APIError.network {
            // The request may have arrived: it isn't known whether the assessment was created, and
            // creating it again would list it twice.
            showFormError("The connection dropped before the server answered, so it isn't known whether this assessment was created. Check the worksite assessments list for \(date.formatted(date: .abbreviated, time: .omitted)) before creating it again.", in: &self.error)
            busy = false
        }
        catch { idem.failed(error); showFormError(IdemKey.message(for: error), in: &self.error); busy = false }
    }
}

/// A text field whose name stays visible above it once it holds text (a placeholder alone
/// disappears). The field carries the same name for VoiceOver, so the caption is hidden.
private struct WorksiteCaptionedField: View {
    let label: String
    @Binding var text: String
    var body: some View {
        VStack(alignment: .leading, spacing: 4) {
            Text(label).font(.caption).accessibilityHidden(true)
            TextField(label, text: $text).accessibilityLabel(label)
        }
    }
}

/// Parse a yyyy-MM-dd (possibly datetime) string into a Date.
func ymd(_ s: String) -> Date? { APIDate.parseDay(s) }

/// ai_worksite's reply (4.37.0, S8): the merged text, the draft alone, and accommodations.php's sentence.
struct WorksiteDraftReply: Decodable { let text: String; let draft: String?; let truncated: Bool?; let message: String? }

/// ai_worksite's body: the typed fields, as accommodations.php posts them.
func worksiteAIBody(id: Int, jobTitle: String, jobTasks: String, barriers: String, recommendations: String) -> [String: Any] {
    ["id": id, "job_title": jobTitle, "job_tasks": jobTasks, "barriers": barriers, "recommendations": recommendations]
}

/// A worksite assessment opened from the list (4.44.0).
enum WorksiteRoute: Hashable { case assessment(Int), report(Int, unsaved: Bool) }
