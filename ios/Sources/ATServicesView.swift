import SwiftUI

struct ATModule: Decodable, Identifiable, Hashable {
    let id: String
    let label: String
    let description: String
    let statuses: [String]
}
struct ATOption: Decodable, Identifiable {
    let value: String
    let label: String
    var id: String { value }
}
struct ATField: Decodable, Identifiable {
    let key: String
    let label: String
    let type: String
    let required: Bool
    let options: [ATOption]
    var id: String { key }
    private enum CodingKeys: String, CodingKey { case key, label, type, required, options }
    // Tolerant decode: a field with no options (or an absent flag) must not fail the
    // whole at_list/at_detail decode and blank the screen.
    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        key = try c.decode(String.self, forKey: .key)
        label = (try? c.decode(String.self, forKey: .label)) ?? ""
        type = (try? c.decode(String.self, forKey: .type)) ?? "text"
        required = (try? c.decode(Bool.self, forKey: .required)) ?? false
        options = (try? c.decode([ATOption].self, forKey: .options)) ?? []
    }
}
struct ATRecord: Decodable, Identifiable {
    let id: Int
    let kind: String
    let title: String
    let status: String
    let version: Int
    let values: [String: String]
    let updatedAt: String
    private enum CodingKeys: String, CodingKey { case id, kind, title, status, version, values, updatedAt }
    // Tolerate a single malformed/absent field so one bad record cannot blank the
    // whole list for a VoiceOver user; only the id is genuinely required.
    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        kind = (try? c.decode(String.self, forKey: .kind)) ?? ""
        title = (try? c.decode(String.self, forKey: .title)) ?? ""
        status = (try? c.decode(String.self, forKey: .status)) ?? ""
        version = (try? c.decode(Int.self, forKey: .version)) ?? 0
        values = (try? c.decode([String: String].self, forKey: .values)) ?? [:]
        updatedAt = (try? c.decode(String.self, forKey: .updatedAt)) ?? ""
    }
}
struct ATCatalogResponse: Decodable { let modules: [ATModule] }
struct ATListResponse: Decodable {
    let records: [ATRecord]
    let fields: [ATField]
    let statuses: [String]
    let description: String
}
struct ATDetailResponse: Decodable {
    let record: ATRecord
    let fields: [ATField]
    let children: [ATRecord]
    let summary: [String: String]
    let statuses: [String]
    let description: String
}
struct ATSaveResponse: Decodable {
    let id: Int
    private enum CodingKeys: String, CodingKey { case ok, id }
    // Tolerant: once the server says ok the record is saved (or the equipment issued); a
    // missing id must not be shown as a failure that invites a second, duplicate save.
    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        guard (try? c.decode(Bool.self, forKey: .ok)) == true else {
            throw DecodingError.dataCorruptedError(forKey: .ok, in: c, debugDescription: "not ok")
        }
        id = (try? c.decode(Int.self, forKey: .id)) ?? 0
    }
}
struct ATIssueChoices: Decodable { let clients: [ATOption]; let equipment: [ATOption] }
struct ATMatch: Decodable, Identifiable {
    let id: Int
    let name: String
    let matched: String
    let missing: String
    let availableHours: Double
    let bookedHours: Double
    let capacityHours: Double
    let availability: String
}
struct ATMatchesResponse: Decodable { let matches: [ATMatch] }
struct ATProfit: Decodable, Identifiable {
    let id: Int
    let title: String
    let client: String
    let service: String
    let funder: String
    let contract: String
    let invoiced: Double
    let received: Double
    let cost: Double
    let margin: Double
    let unpricedHours: Double
}
struct ATProfitResponse: Decodable { let rows: [ATProfit] }

struct ATServicesView: View {
    @EnvironmentObject var api: API
    @State private var modules: [ATModule] = []
    /// Set once the catalog has answered, so "loading" and "none available" are never confused.
    @State private var loaded = false
    @State private var error: String?
    var body: some View {
        // 4.44.0: on the Mac a module opens on Return or VO-Space, not when arrowed onto.
        OpeningList(ATModule.self) {
            if let error { ErrorBanner(message: error) }
            if !loaded && error == nil { ProgressView("Loading AT services…") }
            if loaded && modules.isEmpty && error == nil {
                Text("No AT services are available for your account.")
            }
            ScopedForEach("module", modules) { module in
                OpenRow(value: module) {
                    VStack(alignment: .leading) {
                        Text(module.label).font(.headline)
                        // Primary, not secondary: grey caption text is about 3.4:1 on a white row.
                        Text(module.description).font(.caption)
                    }
                }
            }
        }
        .routeDestination(for: ATModule.self) { module in ATModuleView(module: module) }
        .navigationTitle("AT services").task { await load() }.screenRefreshable { await load() }
    }
    private func load() async {
        do { let response: ATCatalogResponse = try await api.call("at_catalog"); modules = response.modules; error = nil; loaded = true }
        catch { showFormError(error.localizedDescription, in: &self.error) }
    }
}

struct ATModuleView: View {
    @EnvironmentObject var api: API
    let module: ATModule
    @State private var data: ATListResponse?
    @State private var error: String?
    @State private var adding = false
    @State private var search = ""
    /// The sheet's confirmation, spoken once the sheet has closed (see announceAfterDismiss).
    @State private var sheetResult: String?
    private func matching(_ records: [ATRecord]) -> [ATRecord] {
        records.filter { search.isEmpty || ($0.title + " " + $0.status).localizedCaseInsensitiveContains(search) }
    }
    var body: some View {
        OpeningList(ATRoute.self) {
            if let error { ErrorBanner(message: error) }
            if let data {
                let shown = matching(data.records)
                // The date column means different things by kind (a rate's "Effective from", a
                // license's "Renewal date"), so it is named with this kind's own field label.
                let dateLabel = data.fields.first(where: { $0.key == "due_date" })?.label ?? "Due / effective date"
                Section { Text(data.description).font(.callout) }
                if module.id == "trial_option" {
                    // As on the website: a trial option is added from its comparison, which fills
                    // in the client and the comparison (a list of every client's comparisons
                    // could not tell same-named ones apart).
                    Text("To add a trial option, open its device trial comparison and choose Add trial option under Related records.").font(.callout)
                }
                if module.id == "staff_profile" { OpenRow(value: ATRoute.matching) { Text("Find instructor matches") } }
                if module.id == "cost" && (api.can("admin") || api.can("billing")) { OpenRow(value: ATRoute.profitability) { Text("Service profitability") } }
                ScopedForEach("record", shown) { record in
                    OpenRow(value: ATRoute.record(record.id)) {
                        VStack(alignment: .leading) {
                            Text(record.title)
                            // Primary, not secondary (grey caption text is about 3.4:1), and the
                            // date is named and written out rather than left as yyyy-MM-dd.
                            Text(record.status + (record.values["due_date"].flatMap { $0.isEmpty ? nil : " · \(dateLabel): " + formatDate($0) } ?? "")).font(.caption)
                        }
                    }
                }
                if data.records.isEmpty { Text("No records yet.") }
                else if shown.isEmpty { Text("No records match \u{201C}\(search)\u{201D}.") }
            } else if error == nil { ProgressView() }
        }
        // Registered here only: a record's related records (ATRecordView) open the same routes.
        .routeDestination(for: ATRoute.self) { route in
            switch route {
            case .record(let id): ATRecordView(id: id)
            case .matching: ATMatchingView()
            case .profitability: ATProfitabilityView()
            }
        }
        .navigationTitle(module.label).searchable(text: $search)
        .onValueChange(of: search) { _ in Task { await searchChanged() } }
        .toolbar {
            if data != nil && module.id != "trial_option" && (module.id != "resource" || (api.can("templates") || api.can("billing"))) {
                Button { adding = true } label: { Label("Add \(atRecordNoun(module.id))", systemImage: "plus") }
            }
        }
        .task { await load() }.screenRefreshable { await load() }
        .sheet(isPresented: $adding, onDismiss: announceSheetResult) {
            if let data { ATEditSheet(kind: module.id, fields: data.fields, statuses: data.statuses, record: nil, defaults: [:]) { message in sheetResult = message; Task { await load() } } }
        }
    }
    private func announceSheetResult() {
        // Closed without a confirmation (Cancel): reloaded anyway, so a new record whose reply
        // was lost to a dropped connection is in the list before anyone saves it again.
        if let message = sheetResult { announceAfterDismiss(message) } else { Task { await load() } }
        sheetResult = nil
    }
    /// The list filters as you type, which VoiceOver does not hear: once typing pauses, say
    /// how many records match.
    private func searchChanged() async {
        let q = search
        try? await Task.sleep(nanoseconds: 600_000_000)
        guard q == search, !q.isEmpty, let data else { return }
        let n = matching(data.records).count
        announce(n == 0 ? "No records match." : "\(n) record\(n == 1 ? "" : "s") match.")
    }
    private func load() async {
        do { data = try await api.call("at_list", query: ["kind": module.id]); error = nil }
        catch { showFormError(error.localizedDescription, in: &self.error) }
    }
}

/// What a module's list and a record's related records open (4.44.0).
enum ATRoute: Hashable { case record(Int), matching, profitability }

struct ATRecordView: View {
    @EnvironmentObject var api: API
    let id: Int
    @State private var data: ATDetailResponse?
    @State private var error: String?
    @State private var editing = false
    @State private var issuing = false
    @State private var returning = false
    @State private var child: ATChildDraft?
    @State private var working = false
    /// The sheet's confirmation, spoken once the sheet has closed (see announceAfterDismiss).
    @State private var sheetResult: String?
    /// Set once a linked loan's return is recorded; the notice replaces the return button.
    @State private var returnRecorded = false
    /// The comparison report as the server writes it (at_report, which also records that
    /// the report was produced). 4.29.0: asked for only when Share is chosen, and cleared first,
    /// so opening or refreshing the comparison records nothing and an old report is never shared.
    @State private var serverReport: String?
    /// The text being shared (the share sheet is open while set).
    @State private var sharing: ATSharedText?
    @State private var preparingShare = false
    @AccessibilityFocusState private var returnNoticeFocused: Bool
    private var canEdit: Bool {
        guard let r = data?.record else { return false }
        if r.kind == "resource" && !(api.can("templates") || api.can("billing")) { return false }
        if r.kind == "staff_profile" && !(api.can("admin") || api.can("billing")) && r.values["staff_id"] != String(api.userId) { return false }
        return r.kind != "reuse" || r.status != "Redeployed"
    }
    var body: some View {
        // Its related records open through ATModuleView's destination for ATRoute (a record is
        // only ever opened from its module), so nested records do not register it twice.
        OpeningList(ATRoute.self) {
            if let error { ErrorBanner(message: error) }
            if let data {
                Section { LabeledContent("Status", value: data.record.status).font(.headline); Text(data.description).font(.callout) }
                HeadedSection("Record") {
                    ScopedForEach("field", data.fields) { field in
                        if let value = data.record.values[field.key], !value.isEmpty {
                            // The caption is hidden from VoiceOver and its name is spoken with the
                            // value instead, so each field is one swipe that says what it is.
                            // A date is written out ("Oct 15, 2026"), not read as digits and dashes.
                            // Not selectable: these are client records, and a system Copy would go
                            // to the person's other devices and stay on the clipboard indefinitely.
                            let shown = field.options.first(where: { $0.value == value })?.label
                                ?? (field.type == "date" && APIDate.strictDay(value) != nil ? formatDate(value) : value)
                            VStack(alignment: .leading, spacing: 4) {
                                Text(field.label).font(.caption).accessibilityHidden(true)
                                if field.type == "url", let url = URL(string: value), url.scheme == "https" {
                                    Link(value, destination: url).accessibilityLabel("\(field.label): \(value)")
                                }
                                else { Text(shown).accessibilityLabel("\(field.label): \(shown)") }
                            }
                        }
                    }
                }
                if !data.summary.isEmpty {
                    HeadedSection("Current totals / equipment") {
                        ForEach(data.summary.keys.sorted(), id: \.self) { key in
                            // A date ("Return due", "Returned", "Expires") is written out, as in the
                            // Record section, not read as digits and dashes.
                            let value = data.summary[key] ?? ""
                            VStack(alignment: .leading) { Text(key).font(.caption); Text(APIDate.strictDay(value) != nil ? formatDate(value) : value) }
                                .accessibilityElement(children: .combine)
                        }
                    }
                }
                if data.record.kind == "trial" {
                    HeadedSection("Comparison report") {
                        Button { Task { await shareReport(data) } } label: {
                            Label(preparingShare ? "Preparing the report…" : "Share comparison and recommendation", systemImage: "square.and.arrow.up")
                        }
                        .disabled(preparingShare)
                    }
                }
                if let kind = childKind(data.record.kind) {
                    HeadedSection("Related records") {
                        ScopedForEach("child", data.children) { item in
                            // The comparison's recommended option says so in its own name, as on the web card.
                            let recommended = data.record.kind == "trial" && data.record.values["preferred_option"] == String(item.id)
                            OpenRow(value: ATRoute.record(item.id)) { Text(item.title + (recommended ? " (recommended)" : "") + " · " + item.status) }
                        }
                        // As on the website: only a published resource can be assigned (the server lists
                        // published resources only, so a draft's assignment could never be saved).
                        if data.record.kind == "resource" && data.record.status != "Published" {
                            Text("Publish this resource before assigning it to a client.")
                        } else {
                            Button("Add \(atRecordNoun(kind))") { Task { await prepareChild(kind, parent: data.record) } }.disabled(working)
                        }
                    }
                }
                if data.record.kind == "repair" || data.record.kind == "reuse" {
                    // As on the website: return is offered only while the linked loan is still
                    // out, and a new loaner only once it is back (the server refuses a second).
                    let loanOpen = data.record.values["loan_id"] != nil && data.summary["Returned"] == "Not returned"
                    HeadedSection("Equipment") {
                        if !loanOpen && (data.record.kind == "repair" && !["Resolved", "Cancelled"].contains(data.record.status) || data.record.kind == "reuse" && data.record.status == "Ready") {
                            Button("Issue equipment") { issuing = true }
                        }
                        if loanOpen {
                            Button("Return linked equipment") { returning = true }.disabled(working)
                        }
                        if returnRecorded {
                            // Stays on screen, and is where VoiceOver is put once the return button
                            // it was on has gone (an announcement would be cut off by that move).
                            Label { Text("Equipment return recorded.") } icon: {
                                Image(systemName: "checkmark.circle.fill").foregroundStyle(Color.brandTeal)
                            }
                            .accessibilityFocused($returnNoticeFocused)
                        }
                    }
                }
            } else if error == nil { ProgressView() }
        }
        .navigationTitle(data?.record.title ?? "AT record")
        .toolbar {
            if canEdit {
                Button("Edit") { editing = true }
                    .accessibilityLabel("Edit this record").accessibilityInputLabels(["Edit", "Edit this record"])   // named for the Buttons rotor and Voice Control (4.45.0, IP22)
            }
        }
        .task { await load() }.screenRefreshable { await load() }
        .sheet(isPresented: $editing, onDismiss: announceSheetResult) {
            if let data { ATEditSheet(kind: data.record.kind, fields: data.fields, statuses: data.statuses, record: data.record, defaults: [:]) { message in sheetResult = message; Task { await load() } } }
        }
        .sheet(item: $child, onDismiss: announceSheetResult) { draft in ATEditSheet(kind: draft.kind, fields: draft.data.fields, statuses: draft.data.statuses, record: nil, defaults: draft.defaults) { message in sheetResult = message; Task { await load() } } }
        .sheet(item: $sharing) { item in ATActivitySheet(text: item.text) }
        .sheet(isPresented: $issuing, onDismiss: announceSheetResult) { if let data { ATIssueSheet(record: data.record) { message in sheetResult = message; returnRecorded = false; Task { await load() } } } }
        .confirmationDialog("Confirm the equipment has been returned", isPresented: $returning, titleVisibility: .visible) {
            Button("Record return") { Task { await returnEquipment() } }
        }
    }
    /// The reply to at_report: the comparison report's title and text as the website writes them.
    struct ATReportResponse: Decodable { let ok: Bool; let title: String?; let text: String? }
    /// A trial option's fields as the web report (at_report.php) lists them, with the form's
    /// labels from inc/at_catalog.php: each score's label carries its scale.
    private static let trialOptionLines: [(key: String, label: String)] = [
        ("device", "Device / software and version"), ("tested_on", "Trial date"),
        ("task_results", "Results against each comparison goal"),
        ("independence", "Independence (1 = needs full support, 5 = fully independent)"),
        ("ease", "Ease of use (1 = very difficult, 5 = very easy)"), ("preference", "Client preference"),
        ("cost", "Estimated total cost"), ("barriers", "Barriers and support required"),
    ]
    private func comparisonText(_ data: ATDetailResponse) -> String {
        var lines = [data.record.title, "Status: " + data.record.status, "Goals: " + (data.record.values["goals"] ?? ""), "Context: " + (data.record.values["context"] ?? "")]
        // As on the web report: the recommended option is named in its own heading line and at
        // the start of the rationale, not in a bare line after its scores.
        var preferredTitle: String?
        for child in data.children {
            let isPreferred = data.record.values["preferred_option"] == String(child.id)
            if isPreferred { preferredTitle = child.title }
            lines.append("\n" + child.title + " — " + child.status + (isPreferred ? " (recommended)" : ""))
            for (key, label) in Self.trialOptionLines {
                // As on the web report: a blank is "Not recorded", the trial date is written out
                // and the cost is shown as money.
                let value = (child.values[key] ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
                let shown: String
                if value.isEmpty { shown = "Not recorded" }
                else if key == "tested_on", APIDate.strictDay(value) != nil { shown = formatDate(value) }
                else if key == "cost", let amount = Double(value) { shown = money(amount) }
                else { shown = value }
                lines.append(label + ": " + shown)
            }
        }
        lines.append("\nRecommendation rationale:")
        if let preferredTitle { lines.append("Recommended option: " + preferredTitle) }
        let rationale = (data.record.values["rationale"] ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        lines.append(rationale.isEmpty ? "No recommendation finalized." : rationale)
        lines.append("\nScores are recorded staff observations, not a validated clinical assessment.")
        return lines.joined(separator: "\n")
    }
    private func announceSheetResult() {
        // Closed without a confirmation (Cancel): reloaded anyway, so a related record whose
        // reply was lost to a dropped connection is listed before anyone saves it again.
        if let message = sheetResult { announceAfterDismiss(message) } else { Task { await load() } }
        sheetResult = nil
    }
    private func childKind(_ kind: String) -> String? { ["trial": "trial_option", "setup": "outcome", "resource": "learning", "license": "license_seat"][kind] }
    private func load() async {
        do { data = try await api.call("at_detail", query: ["id": String(id)]); error = nil }
        catch { showFormError(error.localizedDescription, in: &self.error) }
    }
    /// Share (4.29.0): the server's own report for the device comparison, asked for now, so
    /// sharing matches the website's report and is recorded there only when it is shared. A
    /// failure is not an error here: the text built on the phone is shared instead.
    private func shareReport(_ data: ATDetailResponse) async {
        preparingShare = true
        defer { preparingShare = false }
        serverReport = nil
        if let r: ATReportResponse = try? await api.call("at_report", body: ["id": id]), r.ok, let text = r.text, !text.isEmpty {
            serverReport = text
        }
        sharing = ATSharedText(text: serverReport ?? comparisonText(data))
    }
    private func prepareChild(_ kind: String, parent: ATRecord) async {
        // Cleared first so the same error coming back is shown (and announced) again.
        working = true; error = nil; defer { working = false }
        do {
            // The child belongs to the parent's client, so its pickers list only that client's records.
            let parentClient = parent.values["client_id"] ?? ""
            var query = ["kind": kind]
            if !parentClient.isEmpty && parentClient != "0" { query["client_id"] = parentClient }
            let response: ATListResponse = try await api.call("at_list", query: query)
            child = ATChildDraft(kind: kind, data: response, defaults: ["parent_id": String(parent.id), "client_id": parentClient])
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }
    private func returnEquipment() async {
        working = true; error = nil; returnRecorded = false; defer { working = false }
        do {
            let _: OKResponse = try await api.call("at_return", body: ["id": id])
            // Reload first (the return button VoiceOver was on is removed), then put VoiceOver on
            // the confirmation, which speaks it, once the list has settled.
            await load()
            returnRecorded = true
            Task { @MainActor in
                try? await Task.sleep(nanoseconds: 500_000_000)
                returnNoticeFocused = true
            }
        }
        catch { showFormError(error.localizedDescription, in: &self.error) }
    }
}
/// What one record of an AT service is called, for button and sheet titles ("Add trial
/// option"), so the person knows what kind of record they are adding or editing.
func atRecordNoun(_ kind: String) -> String {
    [
        "trial": "device trial comparison", "trial_option": "trial option", "funding": "authorization record",
        "setup": "device setup record", "outcome": "post-delivery outcome", "repair": "repair record",
        "staff_profile": "instructor profile", "resource": "learning resource", "learning": "learning assignment",
        "cost": "cost record", "rate": "staff labor rate", "license": "software license",
        "license_seat": "license assignment", "reuse": "device reuse record",
    ][kind] ?? "record"
}

/// A text field whose name stays visible above it once it holds text (a placeholder alone
/// disappears). The field carries the same name for VoiceOver, so the caption is hidden.
private struct ATCaptionedField: View {
    let label: String
    @Binding var text: String
    var body: some View {
        VStack(alignment: .leading) {
            Text(label).font(.caption).accessibilityHidden(true)
            TextField(macCaptionedTitle(label), text: $text).macCaptioned().accessibilityLabel(label)
        }
    }
}

struct ATChildDraft: Identifiable {
    let id = UUID()
    let kind: String
    let data: ATListResponse
    let defaults: [String: String]
}

struct ATEditSheet: View {
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    let kind: String
    let fields: [ATField]
    let statuses: [String]
    let record: ATRecord?
    let defaults: [String: String]
    /// Called with the confirmation to speak once the sheet has closed.
    let onSave: (String) -> Void
    @State private var title = ""
    @State private var status = ""
    @State private var values: [String: String] = [:]
    @State private var error: String?
    @State private var busy = false
    /// The date boxes' unreadable text, which Save refuses (4.43.0).
    @State private var typed = TypedEntries()
    /// 4.45.0 (IP15): what the form held when it opened, so Cancel, a swipe down and the
    /// VoiceOver escape ask before throwing away what was typed since.
    @State private var opened: String?
    @State private var askingDiscard = false
    private var snapshot: String {
        ([title, status] + values.keys.sorted().map { "\($0)=\(values[$0] ?? "")" }).joined(separator: "\u{1F}")
    }
    private var hasChanges: Bool { opened != nil && opened != snapshot }
    var body: some View {
        RoutedStack {
            // ErrorFocusForm: Save is in the toolbar and the form is long, so a refused save is
            // scrolled to and given VoiceOver focus rather than left in a banner row off screen.
            ErrorFocusForm(inNavigationStack: true, error: error, title: (record == nil ? "Add " : "Edit ") + atRecordNoun(kind)) {
                // A caption that stays visible once the title is filled in (a placeholder alone
                // disappears); the field carries the same name for VoiceOver.
                VStack(alignment: .leading) {
                    Text("Title (required)").font(.caption).accessibilityHidden(true)
                    TextField("Title (required)", text: $title).accessibilityLabel("Title (required)")
                }
                Picker("Status", selection: $status) { ForEach(statuses, id: \.self) { Text($0).tag($0) } }
                ScopedForEach("field", fields) { field in
                    let binding = Binding<String>(get: { values[field.key] ?? "" }, set: { values[field.key] = $0 })
                    // What the record was created with and the server refuses to change (its client,
                    // its parent record, a repair or reuse record's device) is shown read-only, as on the website.
                    let fixed = record != nil && (field.key == "client_id" || field.key == "parent_id" || (field.key == "equipment_id" && ["repair", "reuse"].contains(kind)))
                    let label = field.label + (field.required && !fixed ? " (required)" : "")
                    if fixed {
                        let value = values[field.key] ?? ""
                        let shown = value.isEmpty ? "None" : (field.options.first { $0.value == value }?.label ?? "Current selection (not in your list)")
                        VStack(alignment: .leading) {
                            LabeledContent(label, value: shown)
                            Text("Cannot be changed after the record is created.").font(.caption)
                        }
                        // One stop, all of it in the name (round 2, WI2-10: the reason was a
                        // hint before iOS 18 and macOS 15).
                        .rowSummary("\(label): \(shown). Cannot be changed after the record is created.")
                    } else if field.type == "reference" || field.type == "select" {
                        Picker(label, selection: binding) {
                            Text("Choose…").tag("")
                            ForEach(field.options) { Text($0.label).tag($0.value) }
                            if let v = values[field.key], !v.isEmpty, !field.options.contains(where: { $0.value == v }) { Text("Current selection (not in your list; kept if unchanged)").tag(v) }
                        }
                    } else if field.type == "textarea" {
                        // The field carries the same name for VoiceOver, so the caption is not read twice.
                        VStack(alignment: .leading) { Text(label).font(.caption).accessibilityHidden(true); LongTextBox(label, text: binding, minHeight: 90).accessibilityLabel(label) }
                    } else if field.type == "date" {
                        // A typed date (4.43.0), MM/DD/YYYY; empty is no date.
                        TypedDateField(field.label, day: binding, entries: typed, required: field.required && !fixed,
                                       allowsEmpty: true, id: field.key)
                    } else {
                        VStack(alignment: .leading) {
                            Text(label).font(.caption).accessibilityHidden(true)
                            TextField(label, text: binding)
                                .keyboardType(field.type == "money" ? .decimalPad : (["integer", "score"].contains(field.type) ? .numberPad : .default))
                                .autocorrectionDisabled(field.type == "url")
                                .accessibilityLabel(label)
                                .helpInLabel(entryHint(field.type), label: label)
                        }
                    }
                }
                if api.aiHas("draft"), fields.contains(where: { ["text", "textarea"].contains($0.type) }) {
                    ATAIDraftPanel(kind: kind, targets: fields.filter { ["text", "textarea"].contains($0.type) }.map { ATDraftTarget(key: $0.key, label: $0.label) }, context: values.merging(["title": title], uniquingKeysWith: { _, new in new }), recordId: record?.id ?? 0) { key, text in values[key] = text }
                }
            }
            .navigationTitle((record == nil ? "Add " : "Edit ") + atRecordNoun(kind))
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }.disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) { Button("Save") { Task { await save() } }.disabled(busy || title.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty) }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy,
                                 question: "Discard what you typed for this \(atRecordNoun(kind))?",
                                 asking: $askingDiscard) { dismiss() }
            .onAppear {
                guard opened == nil else { return }
                title = record?.title ?? ""; status = record?.status ?? statuses.first ?? ""; values = record?.values ?? defaults
                opened = ([record?.title ?? "", record?.status ?? statuses.first ?? ""]
                          + (record?.values ?? defaults).keys.sorted().map { "\($0)=\((record?.values ?? defaults)[$0] ?? "")" }).joined(separator: "\u{1F}")
            }
        }
    }
    private func entryHint(_ type: String) -> String {
        switch type {
        case "money": return "Digits and a period, like 12.50"
        case "integer": return "A whole number"
        case "score": return "A number from 1 to 5"
        default: return ""
        }
    }

    /// The server's own field rules, checked before sending so a slip is reported at once and
    /// in words (and announced) rather than after a round trip.
    private func validationProblem() -> String? {
        for field in fields {
            let value = (values[field.key] ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
            if value.isEmpty {
                if field.required { return "\(field.label) is required." }
                continue
            }
            switch field.type {
            case "date":
                if APIDate.strictDay(value) == nil { return TypedDateRules.unreadableDate(field.label, today: TypedDay.today) }
            case "money":
                // inc/at_services.php allows one more whole digit than api_money does.
                if checkedAmount(value, maxWholeDigits: 8) == nil { return amountFormatMessage(field.label, maxWholeDigits: 8, typed: value) }
            case "integer":
                let digitsOnly = value.allSatisfy { ("0"..."9").contains($0) }
                if !digitsOnly || !(1...100_000).contains(Int(value) ?? 0) { return "\(field.label): enter a whole number from 1 to 100000." }
            case "score":
                if !["1", "2", "3", "4", "5"].contains(value) { return "\(field.label): choose 1 through 5." }
            default:
                break
            }
        }
        return nil
    }

    private func save() async {
        if typed.refuses(&error) { return }
        if let problem = validationProblem() { showFormError(problem, in: &error); return }
        // Money goes in the server's shape: thousands separators ("1,250.00") are taken out, as
        // validationProblem() accepted it (4.49.0: "12,50" is refused there, TypedNumber).
        var sent = values
        for field in fields where field.type == "money" {
            if let raw = sent[field.key], let amount = checkedAmount(raw, maxWholeDigits: 8) { sent[field.key] = amount }
        }
        busy = true; error = nil; defer { busy = false }
        do {
            var body: [String: Any] = ["kind": kind, "id": record?.id ?? 0, "version": record?.version ?? 0, "title": title, "status": status, "values": sent]
            // A new record (4.28.0): a retry after a lost reply is recognised and not stored twice.
            if record == nil { body["idem_key"] = idem.key(for: body) }
            let _: ATSaveResponse = try await api.call("at_save", body: body)
            idem.answered()
            // Spoken by the presenter once the sheet has gone: closing it moves VoiceOver focus,
            // which would cut off an announcement made here.
            let noun = atRecordNoun(kind)
            onSave(String(noun.prefix(1)).uppercased() + String(noun.dropFirst()) + " saved."); dismiss()
        } catch APIError.network where record == nil {
            // The connection can drop after the server has stored a new record, and at_save has
            // no duplicate check for one, so a second Save could store it twice. (An edit is safe
            // to retry: the version check refuses a repeat.)
            showFormError("The connection dropped before the server answered, so this \(atRecordNoun(kind)) may have been saved. Choose Cancel, then check the list (it reloads when this form closes) before saving it again.", in: &self.error)
        } catch { idem.failed(error); showFormError(error.localizedDescription, in: &self.error) }
    }
}

struct ATIssueSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let record: ATRecord
    /// Called with the confirmation to speak once the sheet has closed.
    let onSave: (String) -> Void
    @State private var choices: ATIssueChoices?
    @State private var client = ""
    @State private var equipment = ""
    @State private var due = ""
    @State private var busy = false
    @State private var error: String?
    @State private var typed = TypedEntries()
    /// 4.45.0: sent as idem_key, so a retry after a lost reply lends the item once.
    @State private var idem = IdemKey()
    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Issue equipment") {
                if choices == nil && error == nil { ProgressView("Loading choices…") }
                if let choices {
                    Picker("Client (required)", selection: $client) { Text("Choose…").tag(""); ForEach(choices.clients) { Text($0.label).tag($0.value) } }
                    if choices.clients.isEmpty { Text("No client can receive this equipment right now.") }
                    Picker("Equipment (required)", selection: $equipment) { Text("Choose…").tag(""); ForEach(choices.equipment) { Text($0.label).tag($0.value) } }
                    if choices.equipment.isEmpty { Text(record.kind == "repair" ? "No loaner is available right now." : "No equipment is available to issue right now.") }
                    // A typed date (4.43.0), empty for none, held to the days the server accepts:
                    // today through five years ahead.
                    TypedDateField("Return date", day: $due, entries: typed, allowsEmpty: true,
                                   earliest: returnDateRange.lowerBound, latest: returnDateRange.upperBound, note: "today to five years ahead")
                }
            }.navigationTitle("Issue equipment")
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() }.disabled(busy) }
                    ToolbarItem(placement: .confirmationAction) {
                        Button("Issue") { Task { await issue() } }
                            .helpInLabel(client.isEmpty || equipment.isEmpty ? "Choose a client and equipment first." : "", label: "Issue")
                            .disabled(busy || client.isEmpty || equipment.isEmpty)
                    }
                }
                .interactiveDismissDisabled(busy)
                .task {
                    do {
                        // Nothing is preselected: both are chosen on purpose, and Issue stays off until they are.
                        choices = try await api.call("at_issue_choices", query: ["id": String(record.id)])
                    } catch { showFormError(error.localizedDescription, in: &self.error) }
                }
        }
    }
    /// Today through five years ahead: the server refuses a loan return date already past, or
    /// in a year more than five years from now.
    private var returnDateRange: ClosedRange<Date> {
        let today = Calendar.current.startOfDay(for: Date())
        return today...(Calendar.current.date(byAdding: .year, value: 5, to: Date()) ?? today)
    }
    private func issue() async {
        if typed.refuses(&error) { return }
        // Cleared first so the same error coming back is shown (and announced) again.
        busy = true; error = nil; defer { busy = false }
        var body: [String: Any] = ["id": record.id, "client_id": Int(client) ?? 0, "equipment_id": Int(equipment) ?? 0, "due_date": due]
        body["idem_key"] = idem.key(for: body)
        do { let _: ATSaveResponse = try await api.call("at_issue", body: body); idem.answered(); onSave("Equipment issued."); dismiss() }
        catch { idem.failed(error); showFormError(IdemKey.message(for: error, what: "the loan"), in: &self.error) }
    }
}

struct ATMatchingView: View {
    @EnvironmentObject var api: API
    @State private var expertise = ""
    @State private var languages = ""
    @State private var areas = ""
    /// 4.37.0 (S22): the week the availability is counted from, as at_services.php's "Week starting".
    @State private var weekStarting = Date()
    @State private var modality = ""
    @State private var matches: [ATMatch] = []
    /// The website's count sentence once a search has answered (nil before the first).
    @State private var countText: String?
    @State private var error: String?
    @State private var busy = false
    @State private var typed = TypedEntries()
    var body: some View {
        ErrorFocusForm(inNavigationStack: true, error: error) {
            HeadedSection("Match instructors") {
                // The website's labels (at_services.php); each field carries its own name for VoiceOver.
                ATCaptionedField(label: "Expertise needed", text: $expertise)
                ATCaptionedField(label: "Language / communication", text: $languages)
                ATCaptionedField(label: "Service area", text: $areas)
                TypedDateField("Week starting", date: $weekStarting, entries: typed)
                Picker("Delivery mode", selection: $modality) { Text("Any").tag(""); Text("In person").tag("In person"); Text("Remote").tag("Remote") }
                Button(busy ? "Finding matches…" : "Find matches") { Task { await search() } }.disabled(busy)
            }
            if let countText {
                Section {
                    Text(countText).font(.body.weight(.semibold))
                    ScopedForEach("match", matches) { match in
                        VStack(alignment: .leading, spacing: 6) {
                            Text(match.name).font(.headline)
                            Text(atMatchLine(match))
                            Text(atMatchHoursLine(match))
                        }
                        // One element per instructor, so a swipe moves from one match to the next.
                        .accessibilityElement(children: .combine)
                    }
                }
            }
        }.navigationTitle("Instructor matching")
    }
    private func search() async {
        if typed.refuses(&error) { return }
        busy = true; error = nil; defer { busy = false }
        do {
            let r: ATMatchesResponse = try await api.call("at_matches", query: ["expertise": expertise, "languages": languages, "areas": areas,
                                                                             "date": APIDate.day(weekStarting), "modality": modality])
            matches = r.matches; error = nil
            let said = atMatchesCount(matches.count)
            countText = said
            announce(said)
        }
        catch {
            let message = error.localizedDescription
            showFormError(message == "Choose a valid matching date." ? "Week starting: \(message)" : message, in: &self.error)
        }
    }
}

/// at_services.php's count sentence for a match search (4.37.0, S22).
func atMatchesCount(_ n: Int) -> String {
    n == 0 ? "No available instructor profiles." : "\(n) matching instructor\(n == 1 ? "" : "s")"
}

/// at_services.php's first line for a match: "Matched: x. Missing: y."
func atMatchLine(_ m: ATMatch) -> String {
    "Matched: \(m.matched.isEmpty ? "None specified" : m.matched). Missing: \(m.missing.isEmpty ? "None" : m.missing)."
}

/// at_services.php's hours line: "<a> estimated hours available of <c> this week. <availability>"
func atMatchHoursLine(_ m: ATMatch) -> String {
    let line = "\(atHoursText(m.availableHours)) estimated hours available of \(atHoursText(m.capacityHours)) this week."
    return m.availability.isEmpty ? line : line + " " + m.availability
}

/// Hours written as PHP writes a float (12, 12.5): no trailing zeros.
func atHoursText(_ h: Double) -> String {
    let rounded = (h * 100).rounded() / 100
    return rounded == rounded.rounded() ? String(Int(rounded)) : String(format: "%g", rounded)
}

/// One group of the profitability report (by service or by linked contract): the server's
/// totals (4.38.0, at_profit_groups), never added up on the phone.
struct ATProfitGroup: Decodable {
    let label: String
    let invoiced: Double
    let received: Double
    let cost: Double
    let margin: Double
    let unpricedHours: Double
    private enum CodingKeys: String, CodingKey { case label, name, service, contract, invoiced, received, cost, margin, unpricedHours }
    init(label: String, invoiced: Double, received: Double, cost: Double, margin: Double, unpricedHours: Double) {
        self.label = label; self.invoiced = invoiced; self.received = received; self.cost = cost; self.margin = margin; self.unpricedHours = unpricedHours
    }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        label = (try? c.decode(String.self, forKey: .label)) ?? (try? c.decode(String.self, forKey: .name))
            ?? (try? c.decode(String.self, forKey: .service)) ?? (try? c.decode(String.self, forKey: .contract)) ?? ""
        invoiced = (try? c.decode(Double.self, forKey: .invoiced)) ?? 0
        received = (try? c.decode(Double.self, forKey: .received)) ?? 0
        cost = (try? c.decode(Double.self, forKey: .cost)) ?? 0
        margin = (try? c.decode(Double.self, forKey: .margin)) ?? 0
        unpricedHours = (try? c.decode(Double.self, forKey: .unpricedHours)) ?? 0
    }
}

/// at_profitability's group totals: each kind sent as a list of rows, or as an object keyed by
/// the group's name (at_profit_groups' own shape), read either way.
struct ATProfitGroups: Decodable {
    let service: [ATProfitGroup]
    let contract: [ATProfitGroup]
    private enum CodingKeys: String, CodingKey { case service, contract }
    private struct Figures: Decodable {
        let invoiced: Double?; let received: Double?; let cost: Double?; let margin: Double?; let unpricedHours: Double?
    }
    private static func read(_ c: KeyedDecodingContainer<CodingKeys>, _ key: CodingKeys) -> [ATProfitGroup] {
        if let list = try? c.decode([ATProfitGroup].self, forKey: key) { return list }
        guard let byName = try? c.decode([String: Figures].self, forKey: key) else { return [] }
        return byName.keys.sorted().compactMap { name in
            byName[name].map { ATProfitGroup(label: name, invoiced: $0.invoiced ?? 0, received: $0.received ?? 0, cost: $0.cost ?? 0,
                                             margin: $0.margin ?? 0, unpricedHours: $0.unpricedHours ?? 0) }
        }
    }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        service = Self.read(c, .service)
        contract = Self.read(c, .contract)
    }
}

/// at_profitability's reply (4.38.0: the website's group totals, intro and footer).
struct ATProfitReport: Decodable {
    let rows: [ATProfit]
    let groups: ATProfitGroups?
    let intro: String?
    let footer: String?
    private enum CodingKeys: String, CodingKey { case rows, groups, intro, footer }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        rows = LenientList.decode(ATProfit.self, from: c, forKey: .rows)
        groups = try? c.decodeIfPresent(ATProfitGroups.self, forKey: .groups)
        intro = try? c.decodeIfPresent(String.self, forKey: .intro)
        footer = try? c.decodeIfPresent(String.self, forKey: .footer)
    }
}

/// The figures of a track or group in the website's words, as one sentence.
func profitFigures(invoiced: Double, received: Double, cost: Double, margin: Double, unpricedHours: Double) -> String {
    var text = "submitted to funder \(money(invoiced)), received \(money(received)), direct cost \(money(cost)), margin \(money(margin))"
    if unpricedHours > 0 { text += ", \(atHours(unpricedHours)) hours missing cost rate" }
    return text
}

/// A track's row: "{client} / {track}: submitted to funder …".
func profitRowText(_ r: ATProfit) -> String {
    "\(r.client) / \(r.title): " + profitFigures(invoiced: r.invoiced, received: r.received, cost: r.cost, margin: r.margin, unpricedHours: r.unpricedHours)
}

/// Hours as the website prints them (no trailing zeros).
private func atHours(_ h: Double) -> String {
    let rounded = (h * 100).rounded() / 100
    return rounded == rounded.rounded() ? String(Int(rounded)) : String(format: "%g", rounded)
}

struct ATProfitabilityView: View {
    @EnvironmentObject var api: API
    @State private var report: ATProfitReport?
    @State private var error: String?
    @State private var grouping = "track"
    /// Set once the report has answered, so "loading" and "nothing to report" are never confused.
    @State private var loaded = false
    private var rows: [ATProfit] { report?.rows ?? [] }
    var body: some View {
        List {
            Text(report?.intro ?? "Submitted and paid invoice totals minus recorded expenses and labor cost. Missing labor rates make the margin incomplete. This excludes unrecorded overhead and unbilled revenue.")
                .font(.callout)
            if let error { ErrorBanner(message: error) }
            Picker("Group by", selection: $grouping) {
                Text("Training track").tag("track")
                Text("Service").tag("service")
                Text("Linked contract").tag("contract")
            }
            if !loaded && error == nil { ProgressView("Loading profitability…") }
            if loaded && rows.isEmpty { Text("No invoiced tracks to report yet.") }
            if grouping == "track" {
                Section {
                    ScopedForEach("row", rows) { row in
                        VStack(alignment: .leading, spacing: 4) {
                            Text("\(row.client) / \(row.title)").font(.body.weight(.semibold))
                            Text("\(row.service) · \(row.funder)").font(.caption)
                            Text(profitFigures(invoiced: row.invoiced, received: row.received, cost: row.cost, margin: row.margin, unpricedHours: row.unpricedHours))
                                .font(.callout)
                        }
                        // One VoiceOver stop for the track's figures.
                        .accessibilityElement(children: .ignore)
                        .accessibilityLabel(profitRowText(row) + ". \(row.service), \(row.funder)")
                    }
                } header: {
                    if !rows.isEmpty { Text("Profitability by training track").font(.headline).foregroundStyle(.primary).textCase(nil).accessibilityAddTraits(.isHeader) }
                }
            } else {
                Section {
                    ScopedIndexedForEach("group", groups) { _, g in
                        Text("\(g.label.isEmpty ? "Not set" : g.label): " + profitFigures(invoiced: g.invoiced, received: g.received, cost: g.cost, margin: g.margin, unpricedHours: g.unpricedHours))
                    }
                } header: {
                    if !rows.isEmpty {
                        Text(grouping == "service" ? "By service" : "By linked contract").font(.headline).foregroundStyle(.primary).textCase(nil)
                            .accessibilityAddTraits(.isHeader)
                    }
                } footer: {
                    if grouping == "contract" {
                        Text(report?.footer ?? "Tracks linked to multiple contracts are grouped as unallocated rather than counted against each contract.").foregroundStyle(Color.secondaryText)
                    }
                }
            }
        }.navigationTitle("Service profitability")
        .modifier(ReadablePickers(inNavigationStack: true))   // choices not cut short at large text sizes
        .task { await load() }.screenRefreshable { await load() }
    }
    /// The server's group totals (4.38.0); only for an older server, which sends none, are they
    /// added up here.
    private var groups: [ATProfitGroup] {
        if let g = report?.groups { return grouping == "service" ? g.service : g.contract }
        let labels = Array(Set(rows.map { grouping == "service" ? $0.service : $0.contract })).sorted()
        return labels.map { label in
            let m = rows.filter { (grouping == "service" ? $0.service : $0.contract) == label }
            return ATProfitGroup(label: label, invoiced: m.reduce(0) { $0 + $1.invoiced }, received: m.reduce(0) { $0 + $1.received },
                                 cost: m.reduce(0) { $0 + $1.cost }, margin: m.reduce(0) { $0 + $1.margin },
                                 unpricedHours: m.reduce(0) { $0 + $1.unpricedHours })
        }
    }
    private func load() async {
        do {
            let r: ATProfitReport = try await api.call("at_profitability"); report = r; error = nil
            if !loaded { announce(r.rows.isEmpty ? "No invoiced tracks to report yet." : "Profitability loaded for \(r.rows.count) track\(r.rows.count == 1 ? "" : "s").") }
            loaded = true
        }
        catch { showFormError(error.localizedDescription, in: &self.error) }
    }
}

struct ATDraftTarget: Identifiable {
    let key: String
    let label: String
    var id: String { key }
}
struct ATAIDraftResponse: Decodable {
    let text: String
    /// The provider stopped at its output limit, so the draft ends before it was finished
    /// (false when an older server does not say).
    let truncated: Bool
    /// 4.49.0: the server's sentence when the draft still says he or she after one more try.
    let warning: String?
    private enum CodingKeys: String, CodingKey { case text, truncated, warning }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        text = try c.decode(String.self, forKey: .text)
        truncated = (try? c.decodeIfPresent(Bool.self, forKey: .truncated))
            ?? (try? c.decodeIfPresent(Int.self, forKey: .truncated)).map { $0 != 0 } ?? false
        warning = ((try? c.decodeIfPresent(String.self, forKey: .warning)) ?? nil)
            .map { $0.trimmingCharacters(in: .whitespacesAndNewlines) }.flatMap { $0.isEmpty ? nil : $0 }
    }
}
struct ATAIDraftPanel: View {
    @EnvironmentObject var api: API
    let kind: String
    let targets: [ATDraftTarget]
    let context: [String: String]
    var recordId: Int = 0
    let apply: (String, String) -> Void
    @State private var field = ""
    @State private var instruction = ""
    @State private var draft = ""
    @State private var draftField = ""
    /// The draft stops before the end (the AI reached its output limit).
    @State private var draftIncomplete = false
    /// 4.49.0: the server's warning about the draft's wording.
    @State private var draftWarning: String?
    /// Each field's own text from before a draft was placed in it, kept until the sheet
    /// closes, so "Restore" always gives back the person's own text (not an earlier draft).
    @State private var previous: [String: String] = [:]
    /// The draft last placed in each field: when the field no longer holds it, the person has
    /// edited it since, and that text is what a later Restore must give back.
    @State private var applied: [String: String] = [:]
    @State private var busy = false
    @State private var error: String?
    @AccessibilityFocusState private var draftFocused: Bool
    var body: some View {
        HeadedSection("Work on this with AI") {
            Text("Draft, simplify, translate or revise. Review the result before applying it; drafting does not save or share the assignment.").font(.caption)
            Picker("Field to draft", selection: $field) { ForEach(targets) { Text($0.label).tag($0.key) } }
            VStack(alignment: .leading) {
                Text("What should AI help with?").font(.caption).accessibilityHidden(true)
                ParagraphField("What should AI help with?", text: $instruction, lines: 2...5, caption: false)
                    .accessibilityLabel("What should AI help with?")
            }
            Button(busy ? "Drafting…" : "Draft with AI") { Task { await generate() } }.disabled(busy || field.isEmpty)
            if let error { ErrorBanner(message: error) }
            if !draftField.isEmpty {
                // The field the draft is for is named, since the picker above may have moved on.
                let target = label(draftField)
                let heading = "AI draft for \(target)\(draftIncomplete ? " (incomplete)" : "") — review and edit"
                // Hidden from VoiceOver: the editor below carries the same words, and VoiceOver
                // is moved onto it when the draft arrives.
                Text(heading).font(.headline).accessibilityHidden(true)
                if draftIncomplete {
                    // In words with an icon, not colour alone, as on the website.
                    Label("The AI stopped before finishing. Check the end, or ask for a shorter draft.", systemImage: "exclamationmark.triangle")
                        .font(.callout.weight(.semibold))
                }
                // 4.49.0: the server's warning about the draft's wording (said once with "AI draft ready").
                if let draftWarning {
                    Label(draftWarning, systemImage: "exclamationmark.triangle").font(.callout.weight(.semibold))
                }
                LongTextBox(heading, text: $draft, minHeight: 140).accessibilityLabel(heading).accessibilityFocused($draftFocused)
                Button("Use this draft for \(target)") {
                    // As on the website: the field's text is kept for Restore on the first draft,
                    // and again whenever it was changed by hand since the last draft went in, so
                    // Restore never throws away the person's own corrections.
                    let current = context[draftField] ?? ""
                    if previous[draftField] == nil || current != applied[draftField] { previous[draftField] = current }
                    apply(draftField, draft); applied[draftField] = draft
                    announce("Draft placed in \(target).")
                }.disabled(busy)
                if let original = previous[draftField] {
                    Button("Restore previous \(target) text") {
                        apply(draftField, original); previous[draftField] = nil; applied[draftField] = nil
                        announce("Previous \(target) text restored.")
                    }.disabled(busy)
                }
            }
        }.onAppear { if field.isEmpty { field = targets.first?.key ?? "" } }
    }
    private func label(_ key: String) -> String { targets.first(where: { $0.key == key })?.label ?? key }
    private func generate() async {
        busy = true; error = nil; defer { busy = false }
        let selected = field
        do {
            let result: ATAIDraftResponse = try await api.call("at_ai_draft", body: ["kind": kind, "field": selected, "values": context, "instruction": instruction, "id": recordId])
            draft = result.text; draftField = selected; draftIncomplete = result.truncated
            draftWarning = result.warning
            // The draft appears below the button with no focus move: say so, then put
            // VoiceOver on it.
            announce((result.truncated
                     ? "AI draft ready, but it is incomplete: the AI stopped before finishing. Check the end, or ask for a shorter draft."
                     : "AI draft ready. Review it before using it.") + CaseworkNotes.added(result.warning))
            Task { try? await Task.sleep(nanoseconds: 900_000_000); draftFocused = true }
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }
}


/// A text handed to the share sheet (4.29.0: the comparison report, fetched when Share is chosen).
struct ATSharedText: Identifiable {
    let id = UUID()
    let text: String
}

/// The system share sheet for a text.
#if os(iOS)
struct ATActivitySheet: UIViewControllerRepresentable {
    let text: String
    func makeUIViewController(context: Context) -> UIActivityViewController {
        UIActivityViewController(activityItems: [text], applicationActivities: nil)
    }
    func updateUIViewController(_ controller: UIActivityViewController, context: Context) {}
}
#else
struct ATActivitySheet: View {
    let text: String
    var body: some View { MacShareSheet(item: .text(text), title: "Share the comparison report") }
}
#endif

/// The Device reuse module of AT services (4.37.0, S1: a retired item returns to service only
/// through a reuse intake). Opens the module when the catalog offers it to this user.
struct ATReuseModuleView: View {
    @EnvironmentObject var api: API
    @State private var module: ATModule?
    @State private var missing = false
    @State private var error: String?
    var body: some View {
        Group {
            if let module { ATModuleView(module: module) }
            else {
                List {
                    if let error { ErrorBanner(message: error) }
                    else if missing { Text("Device reuse is not available to your account. Ask an administrator to start the reuse intake.") }
                    else { ProgressView("Loading AT services…") }
                }
                .navigationTitle("Device reuse")
            }
        }
        .task {
            do {
                let r: ATCatalogResponse = try await api.call("at_catalog")
                module = r.modules.first { $0.id == "reuse" }
                missing = module == nil
            } catch { showFormError(error.localizedDescription, in: &self.error) }
        }
    }
}
