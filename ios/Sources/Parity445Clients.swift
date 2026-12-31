import SwiftUI

// 4.45.0 parity (I1, clients and tracks): what the Android app had on these screens and the
// iPhone and the Mac did not. The rules that are words or payloads are here, apart from the
// screens, so the regression checks can read them.

enum ClientParity {
    // MARK: Logged hours

    /// "Client's typed name" on Log hours, as the Android app labels it.
    static let hoursSignedNameLabel = "Client's typed name (optional; counts as their acknowledgement)"
    /// The server keeps at most 120 characters of a typed name.
    static let signedNameLimit = 120

    /// log_hours' one-message refusals, by the field their words start with (the Android app's
    /// LOG_HOURS_ERROR_FIELDS): the form's field each is about.
    static let logHoursMessageFields: [(start: String, field: String)] = [
        ("Goal this session advanced", "Goal this session advanced"),
        ("RSA category this visit", "RSA category this visit"),
        ("Service this visit", "Service this visit"),
        ("Work date", "Date"),
        ("The signature could not be saved", "Client signature"),
        ("Signed name", "Client's typed name"),
        // 4.49.0: the note's subject (log_hours session_subject).
        ("The session note subject", "Session note subject"),
    ]
    /// log_hours' `errors` keys in the form's order, with the form's field for each.
    static let logHoursKeyFields: [(key: String, field: String)] = [
        ("track", "Training track"), ("service_type", "Service this visit"), ("rsa_category", "RSA category this visit"),
        ("goal_id", "Goal this session advanced"), ("date", "Date"), ("hours", "Hours"), ("mileage", "Mileage"),
        ("description", "Description"), ("session_subject", "Session note subject"),
        ("session_note", "Session note"), ("signed_name", "Client's typed name"),
    ]

    /// The form field a log_hours refusal is about: the first of its `errors` keys in the form's
    /// order, else the field its one message starts with; nil when it names none.
    static func logHoursField(errors: [String: String], message: String) -> String? {
        if let named = logHoursKeyFields.first(where: { errors[$0.key] != nil }) { return named.field }
        return logHoursMessageFields.first(where: { message.hasPrefix($0.start) })?.field
    }

    // MARK: The emailed report

    static let counselorUnconfirmed = "The counselor's email address has not been confirmed yet. Check it before sending."

    /// The form field a send_report refusal is about (the Android app's reportFieldErrors).
    static func reportField(_ message: String) -> String? {
        if message.contains("to sign the report") { return "Signature" }
        if message.contains("valid recipient") || message.contains("counselor email") { return "Send to" }
        if message.contains("personal message") { return "Personal message" }
        return nil
    }

    /// What send_report's reply says, in one confirmation, naming the report by its subject.
    static func reportSentMessage(subject: String?, sentTo: String, copied: Bool?, portalShared: Bool?,
                                  askedPortal: Bool, releaseWarning: String?) -> String {
        let named = (subject ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        let what = named.isEmpty ? "The report" : "“\(named)”"
        var message = sentTo.isEmpty ? "\(what) was signed and emailed." : "\(what) was signed and emailed to \(sentTo)."
        if copied == true { message += " A copy was sent to you." }
        if portalShared == true { message += " A copy is in the client's portal." }
        else if portalShared == false && askedPortal { message += " The copy could not be put in the client's portal." }
        if let warning = releaseWarning, !warning.isEmpty { message += " " + warning }
        return message
    }

    // MARK: The track

    /// "At the recent pace the hours run out around Dec 1, 2026." (amendment's run_out and
    /// run_out_basis), as the Android app's track screen; nil when no date is projected.
    static func runOutLine(date: String?, basis: String?) -> String? {
        guard let date, !date.trimmingCharacters(in: .whitespaces).isEmpty else { return nil }
        return "At the recent pace the \(basis == "funds" ? "funds" : "hours") run out around \(formatDate(date))."
    }

    /// A goal's history cut at the server's limit: "Showing the latest 100 of 240 entries. …".
    static func historyCutLine(shown: Int, total: Int?) -> String? {
        guard let total, total > shown else { return nil }
        return "Showing the latest \(shown) of \(total) entries. The older ones are on the website."
    }

    /// What is said once a goal's history has loaded.
    static func historyAnnouncement(shown: Int, total: Int?) -> String {
        if let total, total > shown { return "Latest \(shown) of \(total) progress entries." }
        return "\(shown) progress \(shown == 1 ? "entry" : "entries")."
    }

    // MARK: The client record

    /// "IPE date" with its amendment: "May 1, 2026, amended Sep 3, 2026".
    static func ipeDateText(date: String, amendedOn: String?) -> String {
        let amended = (amendedOn ?? "").trimmingCharacters(in: .whitespaces)
        return formatDate(date) + (amended.isEmpty ? "" : ", amended \(formatDate(amended))")
    }

    /// A track row's second line on the record: its authorization, status and when it ends.
    /// 4.48.3: said after hours are logged: where the entry can be seen, corrected or deleted.
    static let hoursEntryPlace = "The entry is on the track's page, under Hours logged."

    static func trackRowLine(authNumber: String, status: String, expiration: String?) -> String {
        var parts: [String] = []
        if !authNumber.isEmpty { parts.append("Authorization \(authNumber)") }
        parts.append(status)
        if let ends = expiration, !ends.trimmingCharacters(in: .whitespaces).isEmpty { parts.append("ends \(formatDate(ends))") }
        return parts.joined(separator: " · ")
    }

    /// The record offers the AI case briefing as the Android app does: with the clients
    /// permission, where the organisation has the briefing feature.
    @MainActor static func offersBriefing(_ api: API) -> Bool { api.can("clients") && api.aiHas("briefing") }

    // MARK: Editing a structured note

    static let narrativeEditLabel = "Narrative (optional; left blank keeps the narrative already saved)"
    static let nothingChanged = "Nothing changed, so the note was not saved again."
    static let sectionsRestored = "Your sections are back."

    // MARK: The counselor's email

    static let counselorConfirmLabel = "I confirmed this email address with the counselor"

    /// Whether the client form offers the counselor confirmation (the Android app's rule): an
    /// address is typed, and it is either not confirmed yet or not the one on the record.
    static func offersCounselorConfirmation(typed: String, stored: String?, verified: Bool?) -> Bool {
        let now = typed.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !now.isEmpty else { return false }
        return verified == false || now != (stored ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
    }

    // MARK: Documents signed with no signal

    static let preparedExpired = "Prepared more than two days ago, so it can no longer be signed. Prepare it again."
    static let sendNowAllSent = "Sent. The server has every signature taken here."
    static var sendNowNotYet: String { Platform.onDevice("Not sent yet: there may be no signal. They are still kept on this phone.") }

    /// What staff are told after a document handed over to sign came back unsigned (the Android
    /// app's withdrawUnsigned).
    static func withdrawnUnsigned(_ title: String) -> String { "\(title) was not signed, so the request was withdrawn." }
    static func signedNotWithdrawn(_ title: String) -> String { "\(title) was signed, so it was not withdrawn." }
    static func alreadyWithdrawn(_ title: String) -> String { "\(title) was not signed; it had already been withdrawn." }
    static func couldNotWithdraw(_ title: String) -> String {
        "\(title) was not signed and could not be withdrawn, so it is still waiting to be signed here. Withdraw it from the client's Documents to sign if it is not needed."
    }
}

/// goal_progress' reply with its total (4.29.0 servers): every entry on the goal, of which at
/// most 100 are listed; nil from an older server.
struct GoalHistoryReply: Decodable {
    let history: [GoalProgressEntry]
    let total: Int?
    /// 4.49.0: where this page starts and whether older entries remain ("Show more history").
    let offset: Int?
    let more: Bool?
    private enum CodingKeys: String, CodingKey { case history, total, offset, more }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        history = try c.decode([GoalProgressEntry].self, forKey: .history)
        total = SessionNoteTarget.int(c, .total)
        offset = SessionNoteTarget.int(c, .offset)
        more = SessionNoteTarget.flag(c, .more)
    }
}

/// The part of the amendment reply the track screen shows: when the hours (or the funds) run
/// out at the recent pace. Tolerant: a track with no authorization has none.
struct TrackRunOut: Decodable {
    let runOut: String?
    let runOutBasis: String?
    private enum CodingKeys: String, CodingKey { case runOut, runOutBasis }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        runOut = (try? c.decodeIfPresent(String.self, forKey: .runOut)) ?? nil
        runOutBasis = (try? c.decodeIfPresent(String.self, forKey: .runOutBasis)) ?? nil
    }
}

/// update_note's reply: `unchanged` when the note already held exactly what was sent.
struct NoteUpdateReply: Decodable {
    let unchanged: Bool
    let message: String?
    private enum CodingKeys: String, CodingKey { case ok, unchanged, message }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        guard (try? c.decode(Bool.self, forKey: .ok)) == true else {
            throw DecodingError.dataCorruptedError(forKey: .ok, in: c, debugDescription: "not ok")
        }
        unchanged = SessionNoteTarget.flag(c, .unchanged) ?? false
        message = (try? c.decodeIfPresent(String.self, forKey: .message)) ?? nil
    }
}

// MARK: - AI case briefing for one client

private struct ClientBriefSource: Decodable { let label: String; let url: String }
private struct ClientBriefItem: Decodable {
    let text: String
    let type: String
    let sources: [String: ClientBriefSource]
    private enum CodingKeys: String, CodingKey { case text, type, sources }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        text = (try? c.decode(String.self, forKey: .text)) ?? ""
        type = (try? c.decode(String.self, forKey: .type)) ?? ""
        sources = (try? c.decode([String: ClientBriefSource].self, forKey: .sources)) ?? [:]
    }
}
private struct ClientBriefReply: Decodable {
    let items: [ClientBriefItem]
    let omitted: Int
    /// 4.49.0: the server's sentence when the briefing still says he or she after one more try.
    let warning: String?
    private enum CodingKeys: String, CodingKey { case items, omitted, warning }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        items = try c.decode([ClientBriefItem].self, forKey: .items)
        omitted = SessionNoteTarget.int(c, .omitted) ?? 0
        warning = ((try? c.decodeIfPresent(String.self, forKey: .warning)) ?? nil)
            .map { $0.trimmingCharacters(in: .whitespacesAndNewlines) }.flatMap { $0.isEmpty ? nil : $0 }
    }
}

/// The AI case briefing opened from a client's record (workflow_briefing), for that client: no
/// client to choose, as the Android app's "AI case briefing" button on the record. A draft
/// summary of the records with a link to each source; nothing is saved by generating it.
struct ClientBriefingView: View {
    @EnvironmentObject var api: API
    let clientId: Int
    let clientName: String
    @State private var adapt = false
    @State private var busy = false
    @State private var error: String?
    @State private var items: [ClientBriefItem]?
    @State private var omitted = 0
    /// 4.49.0: the server's warning about the briefing's wording, shown above it.
    @State private var briefWarning: String?
    @State private var webPage: WebPage?
    /// What the last copy said, shown under its button.
    @State private var copied: (what: String, message: String)?

    private struct Entry: Identifiable {
        let id: String
        let number: Int
        let kind: String
        let item: ClientBriefItem
    }
    private struct SourceEntry: Identifiable { let id: String; let label: String; let url: URL }

    /// The record summaries, then the proposed next steps, each numbered within its kind.
    private func entries(fact: Bool) -> [Entry] {
        let kind = fact ? "Record summary" : "Proposed next step"
        return (items ?? []).filter { ($0.type == "fact") == fact }.enumerated().map {
            Entry(id: "\(fact ? "fact" : "step")-\($0.offset)", number: $0.offset + 1, kind: kind, item: $0.element)
        }
    }

    private func sources(_ entry: Entry) -> [SourceEntry] {
        entry.item.sources.keys.sorted().compactMap { key in
            guard let source = entry.item.sources[key], let url = workflowURL(source.url) else { return nil }
            return SourceEntry(id: "\(entry.id)-\(key)", label: source.label, url: url)
        }
    }

    var body: some View {
        List {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            Section {
                Toggle("Suggest homework adaptations", isOn: $adapt).disabled(busy)
                Button { Task { await generate() } } label: {
                    Label(busy ? "Drafting… This can take up to a minute." : "Generate briefing", systemImage: "sparkles")
                }
                .disabled(busy)
                .accessibilityLabel(busy ? "Drafting the briefing" : "Generate briefing for \(clientName)")
                .accessibilityInputLabels(["Generate briefing"])
                Text("AI output is a draft. Verify each claim using the linked records. Nothing is saved or assigned by generating a briefing.")
                    .font(.callout)
            }
            if items != nil, omitted > 0 {
                Text("\(omitted) older or lower-priority records were left out to fit, so the evidence is incomplete.")
                    .font(.callout.weight(.medium))
            }
            // 4.49.0: said once with "Briefing ready".
            if items != nil, let briefWarning {
                Label(briefWarning, systemImage: "exclamationmark.triangle").font(.callout.weight(.semibold))
            }
            if let items, items.isEmpty {
                Text("The briefing came back empty. Generate it again.").foregroundStyle(Color.secondaryText)
            }
            briefSection(entries(fact: true), title: "From the records")
            briefSection(entries(fact: false), title: "Proposed next steps")
        }
        .navigationTitle("AI case briefing")
        .navigationBarTitleDisplayMode(.inline)
        .onValueChange(of: adapt) { _ in items = nil; copied = nil; briefWarning = nil }
        .macCommands([MacCommand("Generate Briefing", enabled: !busy) { Task { await generate() } }])
        .sheet(item: $webPage) { page in
            InAppWebView(url: page.url) { webPage = nil }.ignoresSafeArea()
        }
    }

    @ViewBuilder private func briefSection(_ list: [Entry], title: String) -> some View {
        if !list.isEmpty {
            HeadedSection("\(title) (\(list.count))") {
                ScopedForEach("brief", list) { entry in
                    let what = "\(entry.kind.lowercased()) \(entry.number)"
                    // Not selectable: the system Copy would keep these client facts on the
                    // clipboard with no expiry and offer them to other devices.
                    Text(entry.item.text).readingText()
                        .rowSummary("\(entry.kind) \(entry.number): \(entry.item.text)")
                    Button { copy(entry.item.text, what: what) } label: {
                        Label("Copy text", systemImage: "doc.on.doc")
                    }
                    .accessibilityLabel("Copy text of \(what)")
                    .accessibilityInputLabels(["Copy text", "Copy \(what)"])
                    if copied?.what == what { CopiedNotice(text: copied?.message) }
                    ScopedForEach("brief-source", sources(entry)) { source in
                        WebPageLink(url: source.url, page: $webPage) { Text("Source: \(source.label)") }
                    }
                }
            }
        }
    }

    private func generate() async {
        guard !busy else { return }
        busy = true; error = nil; items = nil; copied = nil
        defer { busy = false }
        announce("Drafting the briefing. This can take up to a minute.")
        do {
            let r: ClientBriefReply = try await api.call("workflow_briefing", body: ["client_id": clientId, "adapt": adapt])
            items = r.items
            omitted = r.omitted
            briefWarning = r.warning
            var said = "Briefing ready. Verify its claims against the linked records."
            if r.omitted > 0 { said += " \(r.omitted) older or lower-priority records were left out to fit, so the evidence is incomplete." }
            announce(said + CaseworkNotes.added(r.warning))
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }

    /// The copy stays on this device (not Handoff) and is cleared from the clipboard after
    /// 10 minutes, or at sign-out: it is about a client.
    private func copy(_ text: String, what: String) {
        api.copyProtected(text)
        let message = "Copied the \(what). The copy is cleared from the clipboard in 10 minutes."
        copied = (what, message)
        announce(message)
    }
}

/// A flag in a refusal's reply (JSON true, 1 or "1").
enum SigningOutcome {
    static func flag(_ value: Any?) -> Bool {
        if let b = value as? Bool { return b }
        if let n = value as? NSNumber { return n.intValue != 0 }
        if let t = value as? String { return t == "1" || t.lowercased() == "true" }
        return false
    }
}
