import SwiftUI

struct ReferralRow: Decodable, Identifiable {
    let id: Int
    let clientName: String
    let reason: String
    let status: String
    let createdAt: String
    let counselorName: String
    let counselorAgency: String
    let referralSource: String?
    let incomeBracket: String?
    let quotedFee: String?
    let assignedName: String?
    /// 4.37.0 (S19): referrals.php's contact line ("Contact overdue since …" / "Contact by …").
    let contactText: String?
    let contactOverdue: Bool

    private enum CodingKeys: String, CodingKey { case id, clientName, reason, status, createdAt, counselorName, counselorAgency, referralSource, incomeBracket, quotedFee, assignedName, contactText, contactOverdue }
    // Tolerant decode: a self-referral (no counselor) or any null field must not blank the
    // whole Referrals list for a VoiceOver user. Only id is required.
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        clientName = (try? c.decode(String.self, forKey: .clientName)) ?? ""
        reason = (try? c.decode(String.self, forKey: .reason)) ?? ""
        status = (try? c.decode(String.self, forKey: .status)) ?? ""
        createdAt = (try? c.decode(String.self, forKey: .createdAt)) ?? ""
        counselorName = (try? c.decode(String.self, forKey: .counselorName)) ?? ""
        counselorAgency = (try? c.decode(String.self, forKey: .counselorAgency)) ?? ""
        referralSource = try? c.decodeIfPresent(String.self, forKey: .referralSource)
        incomeBracket = try? c.decodeIfPresent(String.self, forKey: .incomeBracket)
        quotedFee = try? c.decodeIfPresent(String.self, forKey: .quotedFee)
        assignedName = try? c.decodeIfPresent(String.self, forKey: .assignedName)
        contactText = try? c.decodeIfPresent(String.self, forKey: .contactText)
        contactOverdue = (try? c.decodeIfPresent(Bool.self, forKey: .contactOverdue)) ?? false
    }

    var isSelfReferral: Bool { referralSource == "self" }
    var feeText: String {
        guard let fee = Double(quotedFee ?? "") else { return "" }
        return fee > 0 ? String(format: "$%.2f per hour", fee) : "Free"
    }
}

struct ReferralsResponse: Decodable {
    let referrals: [ReferralRow]
    /// How many referrals match in all (3.0.12 servers send at most 100 rows); nil from an
    /// older server, which does not say.
    let total: Int?
    /// 4.37.0 (S19): referrals.php's heading for the status shown ("Open referrals" and so on).
    let heading: String?
    /// 4.49.0: where this page starts and whether more remain ("Show more referrals").
    let offset: Int?
    let more: Bool?
    private enum CodingKeys: String, CodingKey { case referrals, total, heading, offset, more }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        referrals = try c.decode([ReferralRow].self, forKey: .referrals)
        total = try? c.decodeIfPresent(Int.self, forKey: .total)
        heading = try? c.decodeIfPresent(String.self, forKey: .heading)
        offset = try? c.decodeIfPresent(Int.self, forKey: .offset)
        more = try? c.decodeIfPresent(Bool.self, forKey: .more)
    }
}

struct ReferralDetail: Decodable {
    let id: Int
    let reason: String
    let noteType: String
    let subject: String
    let body: String
    let counselorName: String
    let counselorAgency: String
    let counselorEmail: String
    let counselorPhone: String
    let clientName: String
    let clientDob: String?
    let clientPhone: String?
    let clientEmail: String?
    let clientAddress: String?
    let status: String
    let assignedTo: Int?
    let assignedName: String?
    let clientId: Int?
    let createdAt: String
    let referralSource: String?
    let incomeBracket: String?
    let quotedFee: String?
    // School, family and other community referrals (shown as on the website).
    let school: String?
    let gradeLevel: String?
    let guardianName: String?
    let guardianPhone: String?
    let relationship: String?
    let contactFirst: String?
    let consentConfirmed: Bool?
    let preetsServices: String?
    /// 4.45.0: the reference number the referrer was given (nil when the server sends none).
    let reference: String?

    private enum CodingKeys: String, CodingKey { case reference, id, reason, noteType, subject, body, counselorName, counselorAgency, counselorEmail, counselorPhone, clientName, clientDob, clientPhone, clientEmail, clientAddress, status, assignedTo, assignedName, clientId, createdAt, referralSource, incomeBracket, quotedFee, school, gradeLevel, guardianName, guardianPhone, relationship, contactFirst, consentConfirmed, preetsServices }
    // Tolerant decode: a self-referral nulls the counselor fields; that must not blank the
    // referral detail screen. Only id is required.
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        reason = (try? c.decode(String.self, forKey: .reason)) ?? ""
        noteType = (try? c.decode(String.self, forKey: .noteType)) ?? ""
        subject = (try? c.decode(String.self, forKey: .subject)) ?? ""
        body = (try? c.decode(String.self, forKey: .body)) ?? ""
        counselorName = (try? c.decode(String.self, forKey: .counselorName)) ?? ""
        counselorAgency = (try? c.decode(String.self, forKey: .counselorAgency)) ?? ""
        counselorEmail = (try? c.decode(String.self, forKey: .counselorEmail)) ?? ""
        counselorPhone = (try? c.decode(String.self, forKey: .counselorPhone)) ?? ""
        clientName = (try? c.decode(String.self, forKey: .clientName)) ?? ""
        clientDob = try? c.decodeIfPresent(String.self, forKey: .clientDob)
        clientPhone = try? c.decodeIfPresent(String.self, forKey: .clientPhone)
        clientEmail = try? c.decodeIfPresent(String.self, forKey: .clientEmail)
        clientAddress = try? c.decodeIfPresent(String.self, forKey: .clientAddress)
        status = (try? c.decode(String.self, forKey: .status)) ?? ""
        assignedTo = try? c.decodeIfPresent(Int.self, forKey: .assignedTo)
        assignedName = try? c.decodeIfPresent(String.self, forKey: .assignedName)
        clientId = try? c.decodeIfPresent(Int.self, forKey: .clientId)
        createdAt = (try? c.decode(String.self, forKey: .createdAt)) ?? ""
        referralSource = try? c.decodeIfPresent(String.self, forKey: .referralSource)
        incomeBracket = try? c.decodeIfPresent(String.self, forKey: .incomeBracket)
        quotedFee = try? c.decodeIfPresent(String.self, forKey: .quotedFee)
        school = try? c.decodeIfPresent(String.self, forKey: .school)
        gradeLevel = try? c.decodeIfPresent(String.self, forKey: .gradeLevel)
        guardianName = try? c.decodeIfPresent(String.self, forKey: .guardianName)
        guardianPhone = try? c.decodeIfPresent(String.self, forKey: .guardianPhone)
        relationship = try? c.decodeIfPresent(String.self, forKey: .relationship)
        contactFirst = try? c.decodeIfPresent(String.self, forKey: .contactFirst)
        // A tinyint: 0/1 as a number, a string or a boolean, depending on the database driver.
        if let flag = try? c.decode(Bool.self, forKey: .consentConfirmed) { consentConfirmed = flag }
        else if let number = try? c.decode(Int.self, forKey: .consentConfirmed) { consentConfirmed = number != 0 }
        else if let text = try? c.decode(String.self, forKey: .consentConfirmed) { consentConfirmed = text == "1" }
        else { consentConfirmed = nil }
        preetsServices = try? c.decodeIfPresent(String.self, forKey: .preetsServices)
        let ref = ((try? c.decodeIfPresent(String.self, forKey: .reference)) ?? nil)?.trimmingCharacters(in: .whitespacesAndNewlines)
        reference = (ref ?? "").isEmpty ? nil : ref
    }

    var isSelfReferral: Bool { referralSource == "self" }
    /// counselor (the default), self, school, medical, family, agency or other.
    var source: String { (referralSource ?? "").isEmpty ? "counselor" : referralSource! }
    var feeText: String {
        guard let fee = Double(quotedFee ?? "") else { return "" }
        return fee > 0 ? String(format: "$%.2f per hour", fee) : "Free"
    }
}

/// convert_referral's reply: the held flags are absent from an older server.
struct ConvertReferralResponse: Decodable {
    let ok: Bool
    let counselorEmailHeld: Bool?
    let clientEmailHeld: Bool?
    /// True (3.0.21 servers) when the client's email was copied but waits for staff to confirm it.
    let clientEmailUnconfirmed: Bool?
    /// 4.45.0: the client record made, opened straight away (nil from a server that does not say).
    let clientId: Int?
}

struct ReferralDetailResponse: Decodable {
    let referral: ReferralDetail
    /// Existing clients or other referrals that may be the same person ("Existing client: …"),
    /// sent beside the referral: empty when nothing matches, nil from a server that does not check.
    let possibleDuplicates: [String]?
    /// 3.0.35 servers: the clients on file this referral can be attached to, and the reasons a
    /// referral can be closed with (empty from older servers, which offer neither).
    let duplicateClients: [DuplicateClient]
    let closeReasons: [String]
    private enum CodingKeys: String, CodingKey { case referral, possibleDuplicates, duplicateClients, closeReasons }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        referral = try c.decode(ReferralDetail.self, forKey: .referral)
        possibleDuplicates = try? c.decodeIfPresent([String].self, forKey: .possibleDuplicates)
        duplicateClients = (try? c.decodeIfPresent([DuplicateClient].self, forKey: .duplicateClients)) ?? []
        closeReasons = (try? c.decodeIfPresent([String].self, forKey: .closeReasons)) ?? []
    }
}

struct DuplicateClient: Decodable, Identifiable { let id: Int; let name: String; let status: String }

struct StaffMember: Decodable, Identifiable {
    let id: Int
    let name: String
    /// Whether the person may work the referral queue (nil from a server that does not say).
    let canReferrals: Bool?
    /// Whether the person may open client records, so only they are offered as a client's
    /// assigned instructor (nil from a server that does not say).
    let canClients: Bool?
    private enum CodingKeys: String, CodingKey { case id, name, canReferrals, canClients }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        name = (try? c.decode(String.self, forKey: .name)) ?? ""
        canReferrals = try? c.decodeIfPresent(Bool.self, forKey: .canReferrals)
        canClients = try? c.decodeIfPresent(Bool.self, forKey: .canClients)
    }
}
struct StaffResponse: Decodable { let staff: [StaffMember] }

func statusColor(_ status: String) -> Color {
    switch status {
    case "New": return .orange
    case "Reviewed": return .brand
    case "Converted": return .brandTeal
    case "Closed": return .secondary
    default: return .secondary
    }
}

/// The Referrals toolbar's screens (4.44.0), opened through the stack's path so Go › Back
/// (Command-[) returns from them on the Mac.
enum ReferralsRoute: Hashable {
    case waitlist, counselors
}

struct ReferralsView: View {
    @EnvironmentObject var api: API
    @State private var referrals: [ReferralRow] = []
    /// How many referrals the server has in all, when it sent only some of them.
    @State private var total: Int?
    @State private var loaded = false
    @State private var error: String?
    /// 4.37.0 (S19): referrals.php's two filters, Open (New or Reviewed) and All referrals first.
    @State private var statusFilter = "open"
    @State private var whoFilter = "all"
    @State private var heading: String?
    /// 4.49.0: "Show more referrals", and the referral VoiceOver is put on when more arrive.
    @State private var paging = ShowMore()
    @AccessibilityFocusState private var focusedReferral: Int?
    /// 4.49.0: "Add a referral" (a name and a reason, entered by staff) and its result.
    @State private var showingAdd = false
    @State private var sheetResult: String?
    @State private var confirmation: String?

    var body: some View {
        // 4.44.0: on the Mac a referral is selected by arrowing (or VoiceOver) and opened only
        // by Return, double-click or VO-Space (OpeningList).
        RoutedStack {
            OpeningList(Int.self) {
                if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
                if let confirmation {
                    Text(confirmation).font(.callout.weight(.medium)).foregroundStyle(Color.brandTeal)
                }
                Section {
                    Picker("Status", selection: $statusFilter) {
                        ForEach(referralStatusFilters, id: \.value) { Text($0.label).tag($0.value) }
                    }
                    Picker("Show", selection: $whoFilter) {
                        ForEach(referralWhoFilters, id: \.value) { Text($0.label).tag($0.value) }
                    }
                }
                if loaded, let heading {
                    Text(heading).font(.headline).accessibilityAddTraits(.isHeader)
                }
                // "Nothing here" only once the list has actually arrived.
                if !loaded && error == nil {
                    ProgressView("Loading referrals…")
                } else if loaded && referrals.isEmpty && error == nil {
                    Text("No referrals yet. Counselors submit them through the public referral portal.")
                        .foregroundStyle(Color.secondaryText)
                }
                // The server sends the newest 100 (open ones first): said, so the list is not
                // taken for all of them.
                if loaded, !paging.more, let total, let cut = referralsCutText(shown: referrals.count, total: total) {
                    Text(cut).font(.callout).foregroundStyle(Color.secondaryText)
                }
                ScopedForEach("referral", referrals) { referral in
                    OpenRow(value: referral.id) {
                        VStack(alignment: .leading, spacing: 3) {
                            HStack {
                                Text(referral.clientName).font(.body.weight(.semibold))
                                Spacer()
                                // The status is in words, in the primary text colour (orange text
                                // was 2.2:1); the tinted capsule only decorates it.
                                Text(referral.status)
                                    .font(.caption.weight(.semibold))
                                    .padding(.horizontal, 8).padding(.vertical, 3)
                                    .background(statusColor(referral.status).opacity(0.15), in: Capsule())
                                    .foregroundStyle(.primary)
                            }
                            Text(referral.reason).font(.callout).foregroundStyle(Color.secondaryText).lineLimit(2)
                            if referral.isSelfReferral {
                                Text("Self-referral · \(referral.feeText)")
                                    .font(.caption.weight(.semibold)).foregroundStyle(Color.brandTeal)
                            } else {
                                Text("\(referral.counselorName) · \(referral.counselorAgency)")
                                    .font(.caption).foregroundStyle(Color.secondaryText)
                            }
                            if let assigned = referral.assignedName {
                                Text("Assigned to \(assigned)").font(.caption).foregroundStyle(Color.brandTeal)
                            }
                            if let contact = referral.contactText, !contact.isEmpty {
                                Text(contact).font(.caption.weight(referral.contactOverdue ? .semibold : .regular))
                                    .foregroundStyle(referral.contactOverdue ? Color.alertRed : Color.secondaryText)
                            }
                        }
                        .padding(.vertical, 2)
                        // One stop per referral, read in order with pauses between the parts.
                        .accessibilityElement(children: .combine)
                    }
                    .accessibilityFocused($focusedReferral, equals: referral.id)
                }
                // 4.49.0: the next 100, on a server that pages them.
                ShowMoreRow(noun: "referrals", paging: paging) { Task { await loadMore() } }
            }
            .navigationTitle("Referrals")
            .toolbar {
                // 4.49.0: a referral entered by staff (the server's add_referral).
                if api.can("referrals") && api.serverAtLeast(4, 49) {
                    Button { showingAdd = true } label: { Label(CaseworkWords.addReferral, systemImage: "plus") }
                        .macHelp(CaseworkWords.addReferral)
                }
                OpenButton(value: ReferralsRoute.waitlist) {
                    Label("Waitlist", systemImage: "list.bullet.clipboard")
                }
                .macHelp("Waitlist")
                // Managing counselor portal access needs the admin permission (as on the server).
                if api.can("admin") {
                    OpenButton(value: ReferralsRoute.counselors) {
                        Label("Counselor portal", systemImage: "person.crop.rectangle.badge.plus")
                    }
                    .macHelp("Counselor portal")
                }
            }
            .routeDestination(for: ReferralsRoute.self) { route in
                switch route {
                case .waitlist: WaitlistView()
                case .counselors: CounselorsView()
                }
            }
            .valueDestination(for: Int.self) { id in
                // The list is refreshed after a review, assignment or conversion: going back does
                // not reload it, and a referral handed to a colleague must leave it.
                ReferralDetailView(referralId: id) { Task { await load() } }
            }
            .sheet(isPresented: $showingAdd, onDismiss: {
                if let message = sheetResult { announceAfterDismiss(message) }
                sheetResult = nil
            }) {
                AddReferralSheet { message in
                    confirmation = message
                    sheetResult = message
                    Task { await load() }
                }
            }
            .screenRefreshable { await load() }
            .task { await load() }
            .onValueChange(of: statusFilter) { _ in Task { await load(announcing: true) } }
            .onValueChange(of: whoFilter) { _ in Task { await load(announcing: true) } }
            .modifier(ReadablePickers(inNavigationStack: true))
        }
    }

    /// `announcing`: a filter changed, so the new count is said once.
    private func load(announcing: Bool = false) async {
        do {
            error = nil
            let response: ReferralsResponse = try await api.call("referrals", query: referralsQuery(status: statusFilter, who: whoFilter))
            referrals = response.referrals
            total = response.total
            heading = response.heading
            paging = ShowMore(more: response.more, count: response.referrals.count, offset: response.offset)
            loaded = true
            if announcing { announce(referralsCountSentence(statusFilter, count: response.total ?? response.referrals.count)) }
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }

    /// 4.49.0: the next page for the filters shown (referrals with offset).
    private func loadMore() async {
        guard paging.begin() else { return }
        let token = paging.token
        do {
            var query = referralsQuery(status: statusFilter, who: whoFilter)
            query["offset"] = String(paging.next)
            let r: ReferralsResponse = try await api.call("referrals", query: query)
            guard paging.token == token else { return }
            let fresh = ShowMore.fresh(r.referrals, known: referrals)
            referrals += fresh
            total = r.total ?? total
            paging.ended(more: r.more, count: r.referrals.count, offset: r.offset)
            showedMore(fresh.count) { focusedReferral = fresh.first?.id }
        } catch {
            guard paging.token == token else { return }
            showMoreFailed(&paging, error)
        }
    }
}

/// referrals.php's Status and Show choices (4.37.0, S19).
let referralStatusFilters: [(value: String, label: String)] = [
    ("open", "Open (New or Reviewed)"), ("converted", "Converted"), ("closed", "Closed without a client"), ("all", "All statuses"),
]
let referralWhoFilters: [(value: String, label: String)] = [("all", "All referrals"), ("me", "Assigned to me"), ("unassigned", "Unassigned")]

/// The referrals query for the filters chosen.
func referralsQuery(status: String, who: String) -> [String: String] {
    ["status": status, "who": who]
}

/// referrals.php's line when only the newest are listed, or nil when all are.
func referralsCutText(shown: Int, total: Int) -> String? {
    total > shown ? "Showing the newest \(shown) of \(total) matching referrals. Narrow the filters to find older ones." : nil
}

/// Said once when a filter changes: "4 open referrals."
func referralsCountSentence(_ status: String, count: Int) -> String {
    let kind = ["open": "open ", "converted": "converted ", "closed": "closed "][status] ?? ""
    return "\(count) \(kind)referral\(count == 1 ? "" : "s")."
}

/// 4.45.0: the client record a referral became, opened from the referral on the Mac.
struct ReferralClientRoute: Hashable { let clientId: Int }

struct ReferralDetailView: View {
    @EnvironmentObject var api: API
    let referralId: Int
    /// Called after the referral changed (reviewed, assigned, converted), so the list follows.
    var onChanged: () -> Void = {}
    @State private var detail: ReferralDetail?
    /// The server's duplicate check for this referral (nil from a server that does not check).
    @State private var duplicates: [String]?
    @State private var duplicateClients: [DuplicateClient] = []
    @State private var closeReasons: [String] = []
    @State private var closeReason = ""
    @State private var closeNote = ""
    @State private var attachTarget: DuplicateClient?
    @State private var staff: [StaffMember] = []
    @State private var error: String?
    @State private var confirmation: String?
    @State private var showConvertConfirm = false
    /// 4.45.0: closing can email the referrer, and an email cannot be unsent, so it asks first.
    @State private var showCloseConfirm = false
    /// 4.45.0: the client record made by Convert, opened as soon as it exists.
    @State private var convertedClientId: Int?
    static func closeReferralTitle(_ name: String) -> String { "Close the referral for \(name)?" }
    static func closeReferralText(_ reason: String) -> String {
        "Reason: \(reason). The referrer may be emailed that it was closed, and that email cannot be unsent. The referral itself can be reopened."
    }
    /// The converter has checked the counselor email from the public form (as the website's
    /// tick box): only then is it made the counselor of record that receives reports.
    @State private var confirmCounselorEmail = false
    @State private var busy = false
    /// A caseload-only account handed the referral to a colleague: it can no longer open it,
    /// so the screen keeps only the confirmation.
    @State private var handedOff = false
    /// The assignee picked in "Assigned to", waiting for the person to confirm the change.
    @State private var pendingAssignee: Int?
    /// After Mark as reviewed or Convert removes the button VoiceOver was on, VoiceOver is put
    /// on the referral's status rather than left wherever it lands.
    @AccessibilityFocusState private var statusFocused: Bool
    /// After a hand-off removes every row (and the picker VoiceOver was on), VoiceOver is put
    /// on the confirmation, the only row left.
    @AccessibilityFocusState private var confirmationFocused: Bool

    var body: some View {
        List {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            if let confirmation {
                Text(confirmation).font(.callout.weight(.medium)).foregroundStyle(Color.brandTeal)
                    .listRowSeparator(.hidden)
                    .accessibilityFocused($confirmationFocused)
            }
            if let detail, !handedOff {
                // As on the website: anyone this might already be, before converting.
                // Not after converting: the new client would match the referral it came from.
                if let dupes = duplicates, !dupes.isEmpty, detail.status != "Converted" {
                    HeadedSection("Possible duplicate — check before converting") {
                        // By position: two matches can read the same (same name, status and day).
                        ForEach(dupes.enumerated().map { (id: "duplicate-\($0.offset)", text: $0.element) }, id: \.id) { Text($0.text) }
                    }
                } else if duplicates != nil && detail.status != "Converted" {
                    HeadedSection("Duplicate check") {
                        Text("No existing client or other referral matches this name, phone or email.")
                    }
                }
                HeadedSection("Referral") {
                    LabeledContent("Status", value: detail.status)
                        .accessibilityFocused($statusFocused)
                    LabeledContent("Received", value: formatDateTime(detail.createdAt))
                    if let reference = detail.reference { LabeledContent("Reference number", value: reference) }
                    LabeledContent("Reason", value: detail.reason)
                    LabeledContent("Type", value: detail.noteType)
                    VStack(alignment: .leading, spacing: 4) {
                        Text(detail.subject).font(.body.weight(.semibold))
                        Text(detail.body).font(.callout)
                    }
                    .accessibilityElement(children: .combine)
                }
                if detail.isSelfReferral {
                    HeadedSection("Self-referral") {
                        LabeledContent("Source", value: "Referred themselves")
                        LabeledContent("Income", value: detail.incomeBracket ?? "Not given")
                        LabeledContent("Fee determination", value: detail.feeText)
                    }
                } else if detail.source == "counselor" {
                    HeadedSection("Counselor") {
                        LabeledContent("Name", value: detail.counselorName)
                        LabeledContent("Agency", value: detail.counselorAgency)
                        LabeledContent("Email", value: detail.counselorEmail)
                        LabeledContent("Phone", value: detail.counselorPhone)
                    }
                } else {
                    // School, family, medical, agency or other: who referred, and for a minor or a
                    // family referral, who to contact first (as the website shows it).
                    HeadedSection("\(detail.source.capitalized) referral") {
                        LabeledContent("Referred by", value: [detail.counselorName, detail.counselorAgency].filter { !$0.isEmpty }.joined(separator: " — "))
                        if !detail.counselorEmail.isEmpty { LabeledContent("Email", value: detail.counselorEmail) }
                        if !detail.counselorPhone.isEmpty { LabeledContent("Phone", value: detail.counselorPhone) }
                        if detail.source == "school" {
                            LabeledContent("School", value: (detail.school ?? "").isEmpty ? "Not given"
                                           : detail.school! + ((detail.gradeLevel ?? "").isEmpty ? "" : " · Grade \(detail.gradeLevel!)"))
                            LabeledContent("Parent/guardian", value: (detail.guardianName ?? "").isEmpty ? "Not given"
                                           : detail.guardianName! + ((detail.guardianPhone ?? "").isEmpty ? "" : " · \(detail.guardianPhone!)"))
                            if let services = detail.preetsServices, !services.isEmpty {
                                LabeledContent("Pre-ETS services", value: services)
                            }
                        }
                        if detail.source == "family" {
                            LabeledContent("Relationship", value: (detail.relationship ?? "").isEmpty ? "Not given" : detail.relationship!)
                            LabeledContent("Contact first", value: detail.contactFirst == "referrer" ? "The referrer" : "The client")
                        }
                        LabeledContent("Consent", value: detail.consentConfirmed == true
                                       ? "Client or guardian aware and agreed to contact"
                                       : (detail.source == "school" ? "Via guardian contact" : "Not confirmed"))
                    }
                }
                HeadedSection("Prospective client") {
                    LabeledContent("Name", value: detail.clientName)
                    if let dob = detail.clientDob { LabeledContent("Date of birth", value: formatDate(dob)) }
                    if let phone = detail.clientPhone, !phone.isEmpty { LabeledContent("Phone", value: phone) }
                    if let email = detail.clientEmail, !email.isEmpty { LabeledContent("Email", value: email) }
                    if let address = detail.clientAddress, !address.isEmpty { LabeledContent("Address", value: address) }
                }
                HeadedSection("Actions") {
                    if detail.status == "Converted" {
                        Text("This referral follows the assigned instructor on the client record.")
                    } else {
                        Picker("Assigned to", selection: assignmentBinding) {
                            Text("Unassigned").tag(0)
                            // The current assignee stays shown even if no longer active (or no longer
                            // has the referral queue).
                            if let current = detail.assignedTo, current != 0, !referralStaff.contains(where: { $0.id == current }) {
                                Text(detail.assignedName ?? "Current assignee").tag(current)
                            }
                            ForEach(referralStaff) { member in
                                Text(member.name).tag(member.id)
                            }
                        }
                    }
                    if detail.status == "New" {
                        Button("Mark as reviewed") { Task { await review() } }
                    }
                    if detail.status != "Converted" {
                        if hasCounselorEmailToConfirm {
                            VStack(alignment: .leading, spacing: 4) {
                                Toggle("I have confirmed that \(detail.counselorEmail.trimmingCharacters(in: .whitespacesAndNewlines)) belongs to this person's VR counselor",
                                       isOn: $confirmCounselorEmail)
                                    // 4.29.0: the explanation is the switch's hint, not a stop of its own.
                                    // 4.44.0: on the Mac (where a hint is spoken late or not at all)
                                    // the visible explanation is read instead.
                                    .helpInLabel(Platform.isMac ? "" : Self.counselorEmailHelp, label: "I have confirmed that \(detail.counselorEmail.trimmingCharacters(in: .whitespacesAndNewlines)) belongs to this person's VR counselor")
                                Text(Self.counselorEmailHelp)
                                    .font(.caption).foregroundStyle(Color.secondaryText)
                                    .accessibilityHidden(!Platform.isMac)
                            }
                        }
                        Button("Convert to client") { showConvertConfirm = true }
                            .font(.body.weight(.semibold))
                    } else {
                        Text("Converted to a client record ✓").foregroundStyle(Color.brandTeal)
                        // 4.45.0: the record it became, one step away.
                        if let cid = detail.clientId, cid > 0, api.can("clients") {
                            Button("Open \(detail.clientName)'s client record") { convertedClientId = cid }
                        }
                    }
                }
                // A repeat referral joins the record already on file (3.0.35 servers).
                if (detail.status == "New" || detail.status == "Reviewed") && !duplicateClients.isEmpty {
                    HeadedSection("Already on file") {
                        ScopedForEach("duplicate-client", duplicateClients) { dc in
                            Button("Attach to \(dc.name) (\(dc.status))") { attachTarget = dc }
                                .disabled(busy)
                                .helpInLabel(Platform.isMac ? "" : Self.attachHelp, label: "Attach to \(dc.name) (\(dc.status))")
                        }
                        if Platform.isMac {
                            Text(Self.attachHelp).font(.caption).foregroundStyle(Color.secondaryText)
                        }
                    }
                }
                // Not becoming a client: closed with a reason; the referrer is emailed the outcome.
                if (detail.status == "New" || detail.status == "Reviewed") && !closeReasons.isEmpty {
                    HeadedSection("Close without creating a client") {
                        Picker("Reason (required)", selection: $closeReason) {
                            Text("Choose a reason").tag("")
                            ForEach(closeReasons, id: \.self) { Text($0).tag($0) }
                        }
                        CaptionedField(label: "Note for the record (required for Other; never emailed)", text: $closeNote)
                        Button("Close referral") { showCloseConfirm = true }
                            .disabled(busy || closeReason.isEmpty)
                            // A dimmed button says why (4.30.0).
                            .helpInLabel(Platform.isMac ? "" : (closeReason.isEmpty && !busy
                                ? "Choose a reason above first."
                                : Self.closeHelp), label: "Close referral")
                        if closeReason.isEmpty {
                            Text("Close referral is turned on once a reason is chosen.")
                                .font(.caption).foregroundStyle(Color.secondaryText)
                                .accessibilityHidden(!Platform.isMac)      // the button's hint says it (not on the Mac)
                        }
                        if Platform.isMac {
                            Text(Self.closeHelp).font(.caption).foregroundStyle(Color.secondaryText)
                        }
                    }
                }
                if detail.status == "Closed" {
                    Section { Button("Reopen this referral") { Task { await reopenReferral() } }.disabled(busy) }
                }
            } else if error == nil && !handedOff {
                ProgressView()
            }
        }
        .navigationTitle(detail?.clientName ?? "Referral")
        .modifier(ReadablePickers(inNavigationStack: true))   // choices not cut short at large text sizes
        // Picking a name only proposes it: a stray double-tap while browsing the list must not
        // reassign the referral (for a caseload-only account, out of reach for good).
        .confirmationDialog(assignQuestion,
                            isPresented: Binding(get: { pendingAssignee != nil }, set: { if !$0 { pendingAssignee = nil } }),
                            titleVisibility: .visible, presenting: pendingAssignee) { userId in
            Button(userId == 0 ? "Unassign" : "Assign to \(staffName(userId))") { Task { await assign(userId) } }
            Button("Keep the current assignment", role: .cancel) {}
        }
        .confirmationDialog("Convert this referral into a client record? The referral is saved as the client's intake note.",
                            isPresented: $showConvertConfirm, titleVisibility: .visible) {
            Button("Convert to client") { Task { await convert() } }
            Button("Cancel", role: .cancel) {}
        } message: {
            Text(convertNote)
        }
        .confirmationDialog("Attach this referral to \(attachTarget?.name ?? "this client")'s existing record instead of creating a new one?",
                            isPresented: Binding(get: { attachTarget != nil }, set: { if !$0 { attachTarget = nil } }), titleVisibility: .visible) {
            Button("Attach to the existing record") { if let t = attachTarget { Task { await attach(t) } } }
            Button("Cancel", role: .cancel) {}
        } message: {
            Text("A closed record is reopened to Pending Assessment, with the referral's intake note.")
        }
        .confirmationDialog(Self.closeReferralTitle(detail?.clientName ?? "this person"), isPresented: $showCloseConfirm, titleVisibility: .visible) {
            Button("Close the referral") { Task { await closeReferral() } }
            Button("Keep it open", role: .cancel) {}
        } message: {
            Text(Self.closeReferralText(closeReason))
        }
        // On the stack's path on the Mac (the record's own rows open on it, and Go › Back
        // returns here); pushed on the iPhone.
        .opensCreated($convertedClientId, route: { ReferralClientRoute(clientId: $0) }) { id in ClientDetailView(clientId: id) }
        .macRouteDestination(for: ReferralClientRoute.self) { route in ClientDetailView(clientId: route.clientId) }
        .screenRefreshable { await load() }
        .task { await load() }
        .disabled(busy)
    }

    /// Only staff who can work the referral queue (the server refuses anyone else, as the
    /// website's list does); an older server that does not say keeps everyone offered.
    private var referralStaff: [StaffMember] {
        staff.filter { $0.canReferrals != false }
    }

    /// A VR counselor referral with an email: converting keeps it unconfirmed unless the
    /// converter ticks the confirmation (the server's own test: source counselor, email set).
    /// 4.44.0: said by the hint on the iPhone; shown (and read) on the Mac.
    private static let attachHelp = "Adds this referral to their existing record instead of creating a new one. A closed record is reopened."
    private static let closeHelp = "The referrer is emailed the outcome with the reference number and a general reason, and no client details."
    private static let counselorEmailHelp = "This email was typed into the public referral form and has not been verified. Once confirmed on the client record, it receives monthly progress reports and can be invited to the counselor portal. Check it against the authorization paperwork or the agency first; leave this off to convert with it unconfirmed."

    private var hasCounselorEmailToConfirm: Bool {
        guard let detail else { return false }
        return detail.source == "counselor" && !detail.counselorEmail.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
    }

    /// The convert question's detail: the duplicate check, then what happens to the counselor email.
    private var convertNote: String {
        guard hasCounselorEmailToConfirm else { return duplicateCheckNote }
        return duplicateCheckNote + (confirmCounselorEmail
            ? " The counselor email is confirmed as genuine."
            : " The counselor email is kept unconfirmed.")
    }

    /// Converting always creates a new client: say what the duplicate check found.
    private var duplicateCheckNote: String {
        guard let dupes = duplicates else {
            return "Check the Clients tab for an existing record of this person first."
        }
        return dupes.isEmpty
            ? "No existing client or other referral matches this name, phone or email."
            : "Possible duplicate: " + dupes.joined(separator: "; ") + ". Check before converting."
    }

    /// The picker shows the saved assignee; a new choice waits for the confirmation dialog.
    private var assignmentBinding: Binding<Int> {
        Binding(
            get: { detail?.assignedTo ?? 0 },
            set: { newValue in
                guard newValue != (detail?.assignedTo ?? 0) else { return }
                pendingAssignee = newValue
            }
        )
    }

    private func staffName(_ userId: Int) -> String {
        staff.first(where: { $0.id == userId })?.name
            ?? (userId == detail?.assignedTo ? detail?.assignedName : nil)
            ?? "the chosen staff member"
    }

    private var assignQuestion: String {
        guard let userId = pendingAssignee else { return "" }
        if userId == 0 { return "Unassign this referral? It goes back to the unassigned queue." }
        var question = "Assign this referral to \(staffName(userId))?"
        if api.scoped && userId != api.userId {
            question += " It leaves your list, and you won't be able to open it again."
        }
        return question
    }

    private func load() async {
        do {
            error = nil
            let response: ReferralDetailResponse = try await api.call("referral", query: ["id": String(referralId)])
            detail = response.referral
            duplicates = response.possibleDuplicates
            duplicateClients = response.duplicateClients
            closeReasons = response.closeReasons
            if staff.isEmpty {
                let s: StaffResponse = try await api.call("staff")
                staff = s.staff
            }
        } catch {
            // Said as well as shown: the banner is the list's first row, not drawn (or heard)
            // while the person is down at the actions.
            showFormError(error.localizedDescription, in: &self.error)
        }
    }

    private func assign(_ userId: Int) async {
        busy = true
        confirmation = nil
        do {
            error = nil
            let _: OKResponse = try await api.call("assign_referral", body: ["id": referralId, "user_id": userId])
            // Only what is known: the server emails the assignee only in some cases and does
            // not report whether the email went.
            let name = staffName(userId)
            var message = userId == 0 ? "Unassigned." : "Assigned to \(name)."
            if api.scoped && userId != 0 && userId != api.userId {
                // A caseload-only account can't open a referral assigned to someone else, so a
                // reload would only fail: the hand-off is the last thing this screen shows.
                message += " It is now on their caseload and leaves your list."
                handedOff = true
                confirmation = message
                onChanged()
                busy = false
                // The picker VoiceOver was on is gone with the other rows: VoiceOver is put on the
                // confirmation, which reads it (announced before that, the focus move cut it off).
                try? await Task.sleep(nanoseconds: 150_000_000)   // let the remaining row appear first
                confirmationFocused = true
                return
            } else {
                confirmation = message
                announce(message)
                await load()
            }
            onChanged()
        } catch { showFormError(error.localizedDescription, in: &self.error) }
        busy = false
    }

    private func closeReferral() async {
        busy = true
        defer { busy = false }
        do {
            error = nil
            struct CloseResult: Decodable { let emailed: Bool? }
            let result: CloseResult = try await api.call("close_referral", body: ["id": referralId, "reason": closeReason, "note": closeNote])
            let said = "Referral closed: \(closeReason)." + (result.emailed == true ? " The referrer was emailed the outcome." : " No outcome email was sent.")
            closeReason = ""; closeNote = ""
            await load()
            onChanged()
            await confirmAfterReload(said)
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    private func reopenReferral() async {
        busy = true
        defer { busy = false }
        do {
            error = nil
            let _: OKResponse = try await api.call("reopen_referral", body: ["id": referralId])
            await load()
            onChanged()
            await confirmAfterReload("Referral reopened as New.")
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    private func attach(_ target: DuplicateClient) async {
        busy = true
        defer { busy = false }
        do {
            error = nil
            struct AttachResult: Decodable { let reopened: Bool? }
            let result: AttachResult = try await api.call("attach_referral", body: ["id": referralId, "client_id": target.id])
            await load()
            onChanged()
            await confirmAfterReload("Referral attached to \(target.name)'s record" + (result.reopened == true ? ", which was reopened to Pending Assessment." : "."))
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }

    private func review() async {
        busy = true
        confirmation = nil
        do {
            error = nil
            // 4.37.0 (S18): the server's sentence ("Referral marked as reviewed." or "Nothing was
            // changed: …" when it is no longer New).
            let reply: MessageReply = try await api.call("review_referral", body: ["id": referralId])
            confirmation = reply.message ?? "Marked as reviewed."
            await load()
            onChanged()
            busy = false
            await confirmAfterReload(confirmation!)
        } catch { showFormError(error.localizedDescription, in: &self.error) }
        busy = false
    }

    /// The reload took away the button VoiceOver was on (Mark as reviewed, Convert to client):
    /// VoiceOver is put on the status, then the result is said. Said before that focus move,
    /// it was cut off by it.
    private func confirmAfterReload(_ message: String) async {
        try? await Task.sleep(nanoseconds: 150_000_000)   // let the reloaded rows appear first
        statusFocused = true
        announceAfterDismiss(message)
    }

    private func convert() async {
        busy = true
        confirmation = nil
        do {
            error = nil
            var payload: [String: Any] = ["id": referralId]
            if hasCounselorEmailToConfirm && confirmCounselorEmail { payload["confirm_counselor_email"] = 1 }
            // Only `ok` is required; requiring the new client's id could report a completed
            // conversion as a failure. The held flags say what was not copied as it stood.
            let r: ConvertReferralResponse = try await api.call("convert_referral", body: payload)
            // 4.45.0: the new record opens next (it was "find them on the Clients tab").
            let newId = (r.clientId ?? 0) > 0 && api.can("clients") ? r.clientId : nil
            var message = newId != nil ? "Client record made. It is open now; Back returns to the referral." : "Client created — find them on the Clients tab."
            if r.counselorEmailHeld == true {
                message += " The counselor's email is kept unconfirmed: no progress reports or portal link go to it until it is confirmed on the client's edit page on the website."
            }
            if r.clientEmailHeld == true {
                message += " The referral's client email was not one valid address, so it was left off the client record."
            }
            if r.clientEmailUnconfirmed == true {
                message += " The client's email is kept unconfirmed: no reminders, surveys or portal link go to it until it is confirmed on the client's record."
            }
            confirmation = message
            await load()
            onChanged()
            busy = false
            if let newId {
                // Said once the record has opened: said before, the move would cut it off.
                convertedClientId = newId
                announceAfterDismiss(message)
            } else {
                await confirmAfterReload(confirmation!)
            }
        } catch { showFormError(error.localizedDescription, in: &self.error) }
        busy = false
    }
}
