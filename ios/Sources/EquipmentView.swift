import SwiftUI

struct EquipmentItem: Decodable, Identifiable {
    let id: Int
    let name: String
    let category: String
    let serial: String?
    let itemCondition: String
    let status: String
    let loanId: Int?
    let loanedAt: String?
    let dueDate: String?
    let borrower: String?
    let borrowerId: Int?
    let overdue: Bool
    /// A reservation holds the item (for any caseload). The client is not named, so the app
    /// can only warn that lending it to someone else moves that hold to the waitlist.
    let held: Bool
    /// Retired (4.37.0, S2): listed last under "Not available" when the list is asked with
    /// include_retired; false from an older server, which leaves retired items out.
    let retired: Bool
    private enum CodingKeys: String, CodingKey { case id, name, category, serial, itemCondition, status, loanId, loanedAt, dueDate, borrower, borrowerId, overdue, held, retired }
    // Tolerant decode so one malformed item can't blank the whole Equipment list.
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        name = (try? c.decode(String.self, forKey: .name)) ?? ""
        category = (try? c.decode(String.self, forKey: .category)) ?? ""
        serial = try? c.decodeIfPresent(String.self, forKey: .serial)
        itemCondition = (try? c.decode(String.self, forKey: .itemCondition)) ?? ""
        status = (try? c.decode(String.self, forKey: .status)) ?? ""
        loanId = try? c.decodeIfPresent(Int.self, forKey: .loanId)
        loanedAt = try? c.decodeIfPresent(String.self, forKey: .loanedAt)
        dueDate = try? c.decodeIfPresent(String.self, forKey: .dueDate)
        borrower = try? c.decodeIfPresent(String.self, forKey: .borrower)
        borrowerId = try? c.decodeIfPresent(Int.self, forKey: .borrowerId)
        overdue = (try? c.decode(Bool.self, forKey: .overdue)) ?? false
        held = (try? c.decode(Bool.self, forKey: .held)) ?? false
        retired = (try? c.decode(Bool.self, forKey: .retired)) ?? (status == "Retired")
    }
}

struct EquipmentResponse: Decodable { let equipment: [EquipmentItem] }

/// An equipment row with its list identity (see EquipmentView.keyedItems).
private struct KeyedEquipmentItem { let key: String; let item: EquipmentItem }

struct EquipmentView: View {
    @EnvironmentObject var api: API
    @State private var items: [EquipmentItem] = []
    /// Set once the list has loaded, so "No equipment tracked yet." is never claimed before then.
    @State private var loaded = false
    @State private var error: String?
    @State private var confirmation: String?
    @State private var loaningItem: EquipmentItem?
    @State private var showingAdd = false
    /// Loans whose return is being sent, so a second tap cannot send it again.
    @State private var returning: Set<Int> = []
    /// A sheet's success message, announced once the sheet has gone (see announceAfterDismiss).
    @State private var sheetResult: String?
    /// The loan whose return is waiting for confirmation: a return cannot be undone.
    @State private var pendingReturn: EquipmentItem?
    /// After a return or a loan, VoiceOver is put back on the item, whose button is gone
    /// (errorFocus: the error banner, after a failure).
    @AccessibilityFocusState private var focusedItem: Int?
    private let errorFocus = -1
    private let errorRow = "equipmentError"
    /// The row to scroll into view before VoiceOver is put on it (see reveal).
    @State private var scrollTarget: String?
    /// The item just loaned out, put back under VoiceOver once its sheet has gone.
    @State private var loanedItem: Int?
    /// A reload asked for from the retry button is in flight: the button stays (and keeps
    /// VoiceOver focus) but is dimmed until the result is known.
    @State private var retrying = false
    /// Narrows the list on this phone (the server sends every item).
    @State private var search = ""
    /// The item whose Service & details page VoiceOver opened from its row (the row's default action).
    @State private var detailItem: EquipmentItem?
    /// 4.49.0: this screen's opener for the equipment website pages and their files.
    @StateObject private var pages = WebsitePages()
    /// 4.49.0: the label scanner is open, and the item number it read (the iPhone; Android has its own scanner since 4.49.1).
    @State private var scanning = false
    @State private var readLabel: Int?

    var body: some View {
        // 4.44.0: on the Mac a row opens only when asked (Return, a double-click or VoiceOver's
        // press), never by arrowing onto it (MacNavigation.swift). The iPhone as before.
        RoutedStack {
            ScrollViewReader { proxy in
                OpeningList(EquipmentRoute.self) {
                    if let error {
                        ErrorBanner(message: error).listRowSeparator(.hidden)
                            .id(errorRow)
                            .accessibilityFocused($focusedItem, equals: errorFocus)
                        // A button as well as pull-to-refresh, which needs a drag.
                        if items.isEmpty {
                            Button { Task { await load() } } label: { Label(retrying ? "Loading equipment…" : "Try loading equipment again", systemImage: "arrow.clockwise") }
                                .disabled(retrying)
                        }
                    }
                    if let confirmation {
                        Text(confirmation).font(.callout.weight(.medium)).foregroundStyle(Color.brandTeal)
                            .listRowSeparator(.hidden)
                    }
                    OpenRow(value: EquipmentRoute.reservations) {
                        Label("Reservations & waitlist", systemImage: "calendar.badge.clock")
                    }
                    // 4.49.0: the website's equipment pages, in the app; on the iPhone a label's
                    // QR code is read with the camera and its item opens as the website shows a
                    // scanned item.
                    if api.offersPage("equipment") {
                        #if os(iOS)
                        ScanEquipmentLabelRow { scanning = true }
                        #endif
                        WebsitePageLink(title: "Import equipment", systemImage: "square.and.arrow.down", page: "equipment_import")
                        WebsitePageLink(title: "QR labels", systemImage: "qrcode", page: "equipment_labels")
                        WebsitePageLink(title: "Equipment page (loan from a scanned label, correct a last service date)",
                                        systemImage: "shippingbox", page: "equipment")
                    }
                    if !loaded && error == nil {
                        ProgressView("Loading equipment…")
                    } else if loaded && items.isEmpty && error == nil {
                        Text("No equipment tracked yet. Use Add equipment to add an item.")
                            .foregroundStyle(Color.secondaryText)
                    }
                    if loaded && !items.isEmpty && !trimmedSearch.isEmpty && shownItems.isEmpty {
                        Text("No equipment matches “\(trimmedSearch)”.")
                            .foregroundStyle(Color.secondaryText)
                    }
                    // By where each item is (Overdue, On loan, Available, then the rest), each a
                    // heading the VoiceOver rotor can jump to.
                    ForEach(itemGroups, id: \.title) { group in
                        HeadedSection("\(group.title) (\(group.entries.count))") {
                            ForEach(group.entries, id: \.key) { entry in itemRow(entry) }
                        }
                    }
                }
                .routeDestination(for: EquipmentRoute.self) { route in
                    switch route {
                    case .reservations: ReservationsView()
                    case .detail(let id, let name): EquipmentDetailView(itemId: id, itemName: name)
                    }
                }
                // The banner is the list's first row: a failed return from an item further down
                // would otherwise leave it off screen, where a List never draws it, so it was
                // neither seen nor heard. Scroll it into view once it exists, then put VoiceOver on it.
                .onValueChange(of: error) { message in
                    guard let message else { return }
                    claimFormErrorFocus(message)   // VoiceOver is put on the banner, which reads it
                    DispatchQueue.main.async { withAnimation(A11y.isReduceMotionEnabled ? nil : .default) { proxy.scrollTo(errorRow, anchor: .top) } }
                    Task { @MainActor in
                        try? await Task.sleep(nanoseconds: 400_000_000)
                        focusedItem = errorFocus
                    }
                }
                .onValueChange(of: scrollTarget) { key in
                    guard let key else { return }
                    scrollTarget = nil
                    DispatchQueue.main.async { withAnimation(A11y.isReduceMotionEnabled ? nil : .default) { proxy.scrollTo(key, anchor: .center) } }
                }
            }
            .pushedDestination(isPresented: Binding(get: { detailItem != nil }, set: { if !$0 { detailItem = nil } })) {
                if let item = detailItem { EquipmentDetailView(itemId: item.id, itemName: item.name) }
            }
            // 4.49.0: the equipment website pages and their files open from this screen.
            .websitePages(pages, steps: true)
            #if os(iOS)
            // 4.49.0: the label scanner. What it read is said once, when the sheet has gone,
            // and the item's page is asked for.
            .sheet(isPresented: $scanning, onDismiss: {
                guard let id = readLabel else { return }
                readLabel = nil
                announceAfterDismiss(PageRules.scanRead)
                ScanEquipmentLabelRow.open(item: id, with: pages, api: api)
            }) {
                EquipmentLabelScanner { id in readLabel = id }
            }
            #endif
            .navigationTitle("Equipment")
            .searchable(text: $search, prompt: "Search name, serial, borrower")
            .onValueChange(of: search) { _ in Task { await searchChanged() } }
            .screenRefreshable { confirmation = nil; await load() }
            .task { await load() }
            .toolbar { ToolbarItem(placement: .primaryAction) { Button { showingAdd = true } label: { Image(systemName: "plus") }.accessibilityLabel("Add equipment").macHelp("Add equipment") } }
            #if os(macOS)
            // File › Add Equipment (Command-N) while the list is in front (4.45.0, MC9).
            .macNewCommand("Add Equipment") { showingAdd = true }
            #endif
            .sheet(item: $loaningItem, onDismiss: afterLoan) { item in
                LoanSheet(item: item) { message in
                    error = nil
                    confirmation = message
                    sheetResult = message
                    loanedItem = item.id
                }
            }
            .sheet(isPresented: $showingAdd, onDismiss: announceSheetResult) {
                AddEquipmentSheet { error = nil; confirmation = "Item added."; sheetResult = "Item added."; Task { await load() } }
            }
            // A return closes the loan for good (lending it again starts a new loan with new
            // dates), so it takes a second, deliberate step.
            .confirmationDialog(
                "Mark \(pendingReturn?.name ?? "this item") returned\(pendingReturn?.borrower.map { " from \($0)" } ?? "")?",
                isPresented: Binding(get: { pendingReturn != nil }, set: { if !$0 { pendingReturn = nil } }),
                titleVisibility: .visible
            ) {
                // The condition when returned (4.34.0, as the website's list): Unchanged first, then
                // the organisation's conditions; a changed one also changes the item's own condition.
                Button("Condition when returned: Unchanged") {
                    if let item = pendingReturn { Task { await returnItem(item) } }
                    pendingReturn = nil
                }
                ForEach(equipmentConditions, id: \.self) { condition in
                    Button("Condition when returned: \(condition)") {
                        if let item = pendingReturn { Task { await returnItem(item, condition: condition) } }
                        pendingReturn = nil
                    }
                }
                Button("Keep on loan", role: .cancel) { pendingReturn = nil }
            }
        }
    }

    /// List identity: the equipment id, so a return or a loan updates the item's row in place
    /// and VoiceOver keeps its place. Only an item with more than one open loan (older data),
    /// which appears once per loan, adds the loan id to stay unique; a loan outside the user's
    /// caseload comes without its id, so those rows are told apart by their place instead.
    private var keyedItems: [KeyedEquipmentItem] {
        var count: [Int: Int] = [:]
        for i in items { count[i.id, default: 0] += 1 }
        var masked: [Int: Int] = [:]
        return items.map { item in
            guard count[item.id, default: 0] > 1 else { return KeyedEquipmentItem(key: "\(item.id)", item: item) }
            if let loanId = item.loanId { return KeyedEquipmentItem(key: "\(item.id)-\(loanId)", item: item) }
            let n = masked[item.id, default: 0]
            masked[item.id] = n + 1
            return KeyedEquipmentItem(key: "\(item.id)-masked-\(n)", item: item)
        }
    }


    /// One item: its name (a heading), status, details, loan and actions.
    @ViewBuilder
    private func itemRow(_ entry: KeyedEquipmentItem) -> some View {
        let item = entry.item
        VStack(alignment: .leading, spacing: 4) {
            // The item's lines; on the Mac read as one item beside the buttons (macRowSummary).
            VStack(alignment: .leading, spacing: 4) {
            HStack {
                Text(item.retired ? "\(item.name), retired" : item.name).font(.body.weight(.semibold))
                Spacer()
                Text(item.status)
                    .font(.caption.weight(.semibold))
                    .padding(.horizontal, 8).padding(.vertical, 3)
                    .background((item.status == "Available" ? Color.brandTeal : Color.brand).opacity(0.15), in: Capsule())
                    .foregroundStyle(item.status == "Available" ? Color.brandTeal : Color.brand)
            }
            // Detail lines in the 7:1 secondary-text colour (system secondary is about 3.4:1).
            // The condition is shown with or without a serial, so an item that needs
            // repair never looks ready to lend.
            let details = [item.serial.flatMap { $0.isEmpty ? nil : "Serial \($0)" },
                           item.itemCondition.isEmpty ? nil : "Condition: \(item.itemCondition)"].compactMap { $0 }
            if !details.isEmpty {
                Text(details.joined(separator: " · ")).font(.caption).foregroundStyle(Color.secondaryText)
            }
            if item.held && item.status == "Available" {
                Label("Held by a reservation", systemImage: "calendar.badge.clock")
                    .font(.caption).foregroundStyle(Color.secondaryText)
            }
            if item.borrower != nil {
                // Overdue is said in words and with an icon, not only shown in red; the
                // red is Color.alertRed (system red text was 3.6:1).
                HStack(alignment: .firstTextBaseline, spacing: 4) {
                    if item.overdue {
                        Image(systemName: "exclamationmark.triangle.fill").accessibilityHidden(true)
                    }
                    Text(loanLine(item))
                        .font(.callout)
                        .fontWeight(item.overdue ? .semibold : .regular)
                }
                .foregroundStyle(item.overdue ? Color.alertRed : Color.secondaryText)
            }
            }
            .rowSummary(itemSpokenLabel(item))
            .accessibilityFocused($focusedItem, equals: item.id)
            // The buttons below are the next stops (4.45.0, IP1: on the iPhone they were only
            // on the Actions rotor); the rotor keeps them as a shortcut.
            .onPhoneRow {
                $0.accessibilityActions {
                    if let loanId = item.loanId, item.borrowerId != nil {
                        if !returning.contains(loanId) {
                            Button("Mark returned") { pendingReturn = item }
                        }
                    } else if item.status == "Available" {
                        Button("Loan out") { loaningItem = item }
                    }
                    Button("Service and details") { detailItem = item }
                }
            }
            // A loan outside the user's caseload is masked (no borrower id) and the
            // server refuses its return, so no button is offered for it. Any open loan
            // can be returned, whatever the item's status says. Both buttons are large
            // controls (44 points or more) and keep their visible words speakable.
            if let loanId = item.loanId, item.borrowerId != nil {
                Button {
                    pendingReturn = item
                } label: {
                    Label("Mark returned", systemImage: "arrow.uturn.backward.circle")
                }
                .borderedButton()
                .controlSize(.largeTarget)
                .padding(.top, 4)
                .disabled(returning.contains(loanId))
                .accessibilityLabel("Mark \(item.name) returned")
                .accessibilityInputLabels(["Mark returned", "Mark \(item.name) returned"])
            } else if item.status == "Available" {
                Button {
                    loaningItem = item
                } label: {
                    Label("Loan out", systemImage: "arrow.up.forward.circle")
                }
                .borderedButton()
                .controlSize(.largeTarget)
                .padding(.top, 4)
                .accessibilityLabel("Loan \(item.name) out")
                .accessibilityInputLabels(["Loan out", "Loan \(item.name) out"])
            }
            OpenButton(value: EquipmentRoute.detail(item.id, item.name)) {
                Text("Service & details").font(.body)
                    .frame(minHeight: 44, alignment: .leading)
                    .contentShape(Rectangle())
            }
            // Names the item, so the links in the list are told apart.
            .accessibilityLabel("Service and details for \(item.name)")
            .accessibilityInputLabels(["Service & details", "Service and details for \(item.name)"])
        }
        .padding(.vertical, 4)
        // VoiceOver: the item's lines are one stop and its buttons (Mark returned or Loan out,
        // Service & details) the stops after it, on the iPhone as on the Mac (4.45.0, IP1).
        .id(entry.key)
    }

    /// What VoiceOver reads for an item row: name, status, details, hold and loan, in the
    /// order they are shown.
    private func itemSpokenLabel(_ item: EquipmentItem) -> String {
        // A retired item's row ends ", retired" (4.37.0, S2), so its status is not said twice.
        var parts = item.retired ? [item.name] : [item.name, item.status]
        if let s = item.serial, !s.isEmpty { parts.append("Serial \(s)") }
        if !item.itemCondition.isEmpty { parts.append("Condition: \(item.itemCondition)") }
        if item.held && item.status == "Available" { parts.append("Held by a reservation") }
        if item.borrower != nil { parts.append(loanLine(item)) }
        if item.retired { parts.append("retired") }
        return parts.filter { !$0.isEmpty }.joined(separator: ", ")
    }

    private var trimmedSearch: String { search.trimmingCharacters(in: .whitespacesAndNewlines) }

    /// The items matching the search, by name, category, serial or tag, borrower, status or
    /// condition (all of them when nothing is typed).
    private var shownItems: [KeyedEquipmentItem] {
        let q = trimmedSearch
        guard !q.isEmpty else { return keyedItems }
        return keyedItems.filter { entry in
            let i = entry.item
            return [i.name, i.category, i.serial ?? "", i.borrower ?? "", i.status, i.itemCondition]
                .contains { $0.localizedCaseInsensitiveContains(q) }
        }
    }

    /// The shown items in sections: Overdue, On loan, Available, then any other status (in
    /// repair, retired and the like) under "Not available", retired ones last (4.37.0, S2, as
    /// equipment.php lists them). Empty sections are left out.
    private var itemGroups: [(title: String, entries: [KeyedEquipmentItem])] {
        var buckets: [[KeyedEquipmentItem]] = [[], [], [], []]
        for entry in shownItems {
            let item = entry.item
            if item.overdue { buckets[0].append(entry) }
            else if item.borrower != nil || item.loanId != nil { buckets[1].append(entry) }
            else if item.status == "Available" { buckets[2].append(entry) }
            else { buckets[3].append(entry) }
        }
        buckets[3] = buckets[3].filter { !$0.item.retired } + buckets[3].filter { $0.item.retired }
        return zip(["Overdue", "On loan", "Available", "Not available"], buckets)
            .filter { !$0.1.isEmpty }
            .map { (title: $0.0, entries: $0.1) }
    }

    /// Waits for a pause in typing, then says how many items match: focus stays in the field.
    private func searchChanged() async {
        let q = search
        try? await Task.sleep(nanoseconds: 350_000_000)
        guard q == search, loaded, !trimmedSearch.isEmpty else { return }
        let n = shownItems.count
        announce(n == 0 ? "No equipment found." : "\(n) item\(n == 1 ? "" : "s") found.")
    }

    private func announceSheetResult() {
        if let message = sheetResult { announceAfterDismiss(message) }
        sheetResult = nil
    }

    /// The loan sheet has gone: reload, then put VoiceOver on the item (its Loan out button is
    /// gone, and the row has moved up among the items on loan) and say the result.
    private func afterLoan() {
        guard let itemId = loanedItem, let message = sheetResult else { announceSheetResult(); return }
        loanedItem = nil; sheetResult = nil
        Task {
            await load()
            await reveal(itemId, saying: message)
        }
    }

    /// After a return or a loan has rebuilt the item's row, puts VoiceOver back on it, then says
    /// the result (after the focus move, so it is not cut off). The row has usually moved (items
    /// on loan are listed first), and a List never draws an off-screen row, which then cannot
    /// take focus: it is scrolled into view first. After a failed reload the error banner has
    /// focus instead.
    private func reveal(_ itemId: Int, saying message: String) async {
        if error == nil, let key = shownItems.first(where: { $0.item.id == itemId })?.key {
            scrollTarget = key
            try? await Task.sleep(nanoseconds: 400_000_000)
            focusedItem = itemId
        }
        announceAfterDismiss(message)
    }

    private func load() async {
        // After a failure the banner and its retry button stay in place, keeping VoiceOver
        // focus, until the reload succeeds; the result is then said (2.4.3, 4.1.3).
        let retry = error != nil
        retrying = retry
        defer { retrying = false }
        do {
            // Retired items too (4.37.0, S2), listed last under "Not available"; an older server
            // ignores the flag and leaves them out.
            let response: EquipmentResponse = try await api.call("equipment", query: ["include_retired": "1"])
            items = response.equipment
            loaded = true
            error = nil
            if retry { announce("Equipment loaded: \(items.count) item\(items.count == 1 ? "" : "s").") }
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }

    private func loanLine(_ item: EquipmentItem) -> String {
        let borrower = item.borrower ?? ""
        let who = item.borrowerId == nil ? borrower : "With \(borrower)"
        guard let due = item.dueDate else { return item.overdue ? "\(who) · Overdue" : who }
        return item.overdue ? "\(who) · Overdue: was due back \(formatDate(due))" : "\(who) · due back \(formatDate(due))"
    }

    private func returnItem(_ item: EquipmentItem, condition: String = "") async {
        guard let loanId = item.loanId, !returning.contains(loanId) else { return }
        returning.insert(loanId)
        defer { returning.remove(loanId) }
        do {
            error = nil; confirmation = nil
            let _: OKResponse = try await api.call("return_equipment", body: ["loan_id": loanId, "condition_in": condition])
            let message = "\(item.name) marked returned."
            confirmation = message
            await load()
            // Back on the item once its row has been rebuilt, then the result.
            await reveal(item.id, saying: message)
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}

struct LoanSheet: View {
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    let item: EquipmentItem
    let onDone: (String) -> Void

    @State private var selectedClient: Int?
    @State private var dueDate = LoanSheet.defaultDue
    /// No return date at all (4.34.0: sends due_date "", as the website's blank date).
    @State private var noReturnDate = false
    @State private var notes = ""
    /// The hand-off (4.0.0): the condition as it goes out, and the client's typed name accepting the loan agreement.
    @State private var conditionOut = ""
    @State private var acceptedName = ""
    /// Why the item is lent and who borrows it (4.25.0, for the AT Act report); "" = not recorded.
    @State private var purpose = ""
    @State private var borrowerType = ""
    @State private var busy = false
    @State private var error: String?
    @State private var askingDiscard = false
    /// The date box's unreadable text, which Loan refuses (4.43.0).
    @State private var typed = TypedEntries()

    static let purposes: [(key: String, label: String)] = [
        ("decision", "To help decide which device to get"),
        ("loaner", "As a loaner while a device is repaired or funding is awaited"),
        ("accommodation", "As a short-term accommodation"),
        ("training", "For training, self-education or professional development"),
    ]
    static let borrowerTypes: [(key: String, label: String)] = [
        ("individual", "A person with a disability"),
        ("family", "A family member or guardian"),
        ("education", "Someone from education"),
        ("employment", "Someone from employment"),
        ("health", "Someone from health or rehabilitation"),
        ("community", "Someone from community living"),
        ("technology", "A technology professional"),
    ]

    /// The return date the sheet starts with: today plus the administrator's loan period
    /// (form_options numbers.loan_due_days, 4.34.0; 60 days from an older server).
    private static var defaultDue: Date { Calendar.current.date(byAdding: .day, value: loanDueDays, to: Date()) ?? Date() }
    /// Today through 31 December five years on: the website refuses a return date before today
    /// (the loan would be overdue at once), and the server refuses a year more than five ahead.
    private static var dueRange: ClosedRange<Date> {
        let calendar = Calendar.current
        let today = calendar.startOfDay(for: Date())
        let year = calendar.component(.year, from: today) + 5
        let last = calendar.date(from: DateComponents(year: year, month: 12, day: 31)) ?? today
        return today...max(today, last)
    }

    private var hasChanges: Bool {
        selectedClient != nil || !Calendar.current.isDate(dueDate, inSameDayAs: Self.defaultDue) || noReturnDate
            || !notes.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
            || !purpose.isEmpty || !borrowerType.isEmpty
    }

    var body: some View {
        RoutedStack {
            // The error banner is the form's first row; it is scrolled into view and given
            // VoiceOver focus when a problem is reported (see ErrorFocusForm).
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Loan out") {
                LabeledContent("Item", value: item.name)
                if item.held {
                    // As on the website's scan page; the reserved client is not named here.
                    Text("This item is held by a reservation. Lending it to that client fulfils the hold; lending it to anyone else moves the hold to the waitlist and notifies the staff member who made it.")
                        .font(.callout)
                }
                NewRecordClientPicker(title: "Client (required)", selection: $selectedClient)
                // One typed box (4.43.0); empty is what the "No return date" switch was.
                TypedDateField("Return due", day: .typedDay(on: Binding(get: { !noReturnDate }, set: { noReturnDate = !$0 }), $dueDate),
                               entries: typed, allowsEmpty: true, earliest: Self.dueRange.lowerBound, latest: Self.dueRange.upperBound)
                // A visible name that stays once the field holds text.
                CaptionedField(label: "Notes (optional)", text: $notes)
                Picker("Condition as it goes out", selection: $conditionOut) {
                    Text("Not recorded").tag("")
                    ForEach(loanConditions, id: \.self) { Text($0).tag($0) }
                }
                CaptionedField(label: "Client's name, typed by the client, accepting the loan agreement", text: $acceptedName)
                Picker("Purpose", selection: $purpose) {
                    Text("Not recorded").tag("")
                    ForEach(Self.purposes, id: \.key) { Text($0.label).tag($0.key) }
                }
                Picker("Who is borrowing", selection: $borrowerType) {
                    Text("Not recorded").tag("")
                    ForEach(Self.borrowerTypes, id: \.key) { Text($0.label).tag($0.key) }
                }
            }
            .navigationTitle("Loan out")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                // Not while saving: the loan would still be made, with no word of it here.
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    Button("Loan") { Task { await submit() } }
                        .disabled(busy || selectedClient == nil)
                        .helpInLabel(selectedClient == nil ? "Choose a client first." : "", label: "Loan")
                        .onMac { $0.accessibilityLabel(selectedClient == nil ? "Loan, choose a client first" : "Loan") }
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this loan?",
                                 asking: $askingDiscard) { dismiss() }
        }
    }

    private func submit() async {
        guard let clientId = selectedClient else { return }
        if typed.refuses(&error) { return }
        busy = true; error = nil
        do {
            var body: [String: Any] = [
                "equipment_id": item.id, "client_id": clientId,
                "due_date": noReturnDate ? "" : APIDate.day(dueDate), "notes": notes,
                "condition_out": conditionOut, "accepted_name": acceptedName,
            ]
            if !purpose.isEmpty { body["purpose"] = purpose }
            if !borrowerType.isEmpty { body["borrower_type"] = borrowerType }
            body["idem_key"] = idem.key(for: body)
            let _: OKResponse = try await api.call("loan_equipment", body: body)
            idem.answered()
            onDone("\(item.name) loaned out.")
            dismiss()
        } catch {
            idem.failed(error)
            busy = false
            showFormError(IdemKey.message(for: error, what: "the loan"), in: &self.error)
        }
    }
}

/// The conditions an item can be in (equipment.item_condition).
var loanConditions: [String] { FormOptions.list("equipment_conditions", ["New", "Good", "Fair", "Needs Repair"]) }

// MARK: - Equipment lifecycle: service history, reservations, add item

struct MaintenanceEntry: Decodable, Identifiable {
    var id: String { "\(serviceDate)-\(serviceType)-\(cost ?? 0)" }
    let serviceDate: String; let serviceType: String; let notes: String?; let cost: Double?; let byName: String?
}
struct EquipmentFull: Decodable {
    let id: Int; let name: String; let category: String; let serial: String?; let itemCondition: String
    let status: String; let lastServiceDate: String?; let maintenanceIntervalDays: Int?
    let value: Double?; let purchaseDate: String?; let usefulLifeMonths: Int?; let bookValue: Double?
    /// 4.45.0: the item's notes, shown on its detail (nil when there are none).
    let notes: String?
}
struct EquipmentDetailResponse: Decodable {
    let item: EquipmentFull; let maintenance: [MaintenanceEntry]
    /// 4.37.0 (S1): the status moves the website offers this item ("Available", "Repair",
    /// "Retired"; none on loan or from Retired), whether it is on loan or in an AT repair or
    /// reuse workflow, the reservations a retirement cancels and the confirmation's sentence about
    /// them. All nil from an older server, which offers no status buttons.
    let onLoan: Bool?
    let inWorkflow: Bool?
    let holds: Int?
    let statusActions: [String]?
    let retireText: String?
    let manageable: Bool?
    /// 4.45.0: every service entry there is (the server lists the latest 50); nil from an older server.
    let maintenanceTotal: Int?
    /// 4.49.0: where this page of service entries starts and whether older ones remain.
    let offset: Int?
    let more: Bool?
}

/// "Service history (latest 50 of 72)" when the list stops short, else "Service history (3)".
func countedHeading(_ label: String, shown: Int, total: Int?) -> String {
    if let total, total > shown { return "\(label) (latest \(shown) of \(total))" }
    return "\(label) (\(shown))"
}

/// set_equipment_status's reply (4.37.0, S1).
struct EquipmentStatusReply: Decodable { let status: String?; let message: String? }

/// The status buttons for the moves the server offers, in its order (4.37.0, S1).
func equipmentStatusButtons(_ actions: [String], name: String) -> [(to: String, label: String)] {
    actions.compactMap { to in
        switch to {
        case "Repair": return (to, "Mark in repair")
        case "Available": return (to, "Back in service")
        case "Retired": return (to, "Retire \(name)")
        default: return nil
        }
    }
}

/// The retire confirmation's message: equipment.php's first sentence, then its sentence about
/// the reservations and waitlist entries (retire_text).
func equipmentRetireMessage(_ retireText: String?) -> String {
    let first = "A retired item can no longer be loaned out or reserved. It returns to service only through a Device reuse intake, which records its inspection, sanitizing and data wipe."
    let more = (retireText ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
    return more.isEmpty ? first : first + " " + more
}

var maintenanceTypes: [String] { FormOptions.list("maintenance_types", ["Maintenance", "Calibration", "Repair", "Inspection", "Cleaning", "Other"]) }
var equipmentCategoriesApp: [String] { FormOptions.list("equipment_categories", ["Braille Display", "Screen Reader License", "Magnifier", "Tablet/Phone", "Computer", "Keyboard/Input", "Audio", "Other"]) }
var equipmentConditions: [String] { FormOptions.list("equipment_conditions", ["New", "Good", "Fair", "Needs Repair"]) }

/// A service interval typed as whole days from 0 to 3650, the range the server and the website
/// accept; nil when the text is not one (nothing is rounded or clamped).
private func parsedIntervalDays(_ raw: String) -> Int? {
    let t = raw.trimmingCharacters(in: .whitespacesAndNewlines)
    guard !t.isEmpty, t.count <= 4, t.allSatisfy({ ("0"..."9").contains($0) }), let n = Int(t), n <= 3650 else { return nil }
    return n
}
private let intervalFormatMessage = "Service interval: enter a whole number of days from 0 to 3650, like 7, 14 or 365 (0 means no service schedule)."

struct EquipmentDetailView: View {
    @EnvironmentObject var api: API
    let itemId: Int
    let itemName: String
    @State private var data: EquipmentDetailResponse?
    /// 4.49.0: older service entries fetched with "Show more service history" (shown after the
    /// item's own page), and the entry VoiceOver is put on when more arrive (by position).
    @State private var moreService: [MaintenanceEntry] = []
    @State private var servicePaging = ShowMore()
    @AccessibilityFocusState private var focusedService: Int?
    @State private var error: String?
    /// The service interval as typed, in whole days (0 turns the schedule off).
    @State private var intervalText = ""
    /// The interval last read from or saved to the server, so a reload only replaces the field
    /// when it holds no unsaved change (nil until the first load).
    @State private var savedIntervalText: String?
    @State private var savingInterval = false
    /// Says the interval was saved; cleared as soon as the interval is changed again.
    @State private var intervalNote: String?
    /// Why the interval was not saved, shown and spoken beside the field (the list's error
    /// banner is usually scrolled off screen here, where it is neither drawn nor heard).
    @State private var intervalError: String?
    @State private var logging = false
    @State private var reserving = false
    /// A sheet's success message, announced once the sheet has gone (see announceAfterDismiss).
    @State private var sheetResult: String?
    /// 4.37.0 (S1): a status change being sent, the retirement waiting for its confirmation, and
    /// the last change's result (shown under the buttons and said once).
    @State private var changingStatus = false
    @State private var confirmingRetire = false
    @State private var statusNote: String?

    var body: some View {
        // The error banner is the form's first row; a refused status change is scrolled into view
        // and given VoiceOver focus there (see ErrorFocusForm).
        ErrorFocusForm(inNavigationStack: true, error: error) {
            if error != nil {
                // A button as well as pull-to-refresh, which needs a drag.
                if data == nil {
                    Button { Task { await load() } } label: { Label("Try loading details again", systemImage: "arrow.clockwise") }
                }
            }
            if data == nil && error == nil { ProgressView("Loading details…") }
            if let d = data {
                Section {
                    LabeledContent("Status", value: d.item.status)
                    LabeledContent("Condition", value: d.item.itemCondition)
                    // 4.45.0: the category and the item's notes, as the website and the Android app.
                    if !d.item.category.isEmpty { LabeledContent("Category", value: d.item.category) }
                    if let s = d.item.serial, !s.isEmpty { LabeledContent("Serial", value: s) }
                    LabeledContent("Last service", value: d.item.lastServiceDate.map { formatDate($0) } ?? "None logged")
                    if let n = d.item.notes?.trimmingCharacters(in: .whitespacesAndNewlines), !n.isEmpty {
                        VStack(alignment: .leading, spacing: 2) {
                            Text("Notes").font(.caption).foregroundStyle(Color.secondaryText)
                            Text(n).font(.callout)
                        }
                        .accessibilityElement(children: .ignore)
                        .accessibilityLabel("Notes: \(n)")
                    }
                }
                statusSection(d)
                if d.item.value != nil || d.item.bookValue != nil {
                    HeadedSection("Asset value") {
                        if let v = d.item.value { LabeledContent("Purchase value", value: String(format: "$%.2f", v)) }
                        if let p = d.item.purchaseDate, !p.isEmpty { LabeledContent("Purchased", value: formatDate(p)) }
                        if let life = d.item.usefulLifeMonths {
                            LabeledContent("Useful life", value: life <= 0 ? "Non-depreciating" : "\(life) months")
                        }
                        if let bv = d.item.bookValue {
                            LabeledContent("Current book value", value: String(format: "$%.2f", bv))
                        }
                    }
                }
                if d.item.status == "Retired" {
                    // As equipment.php: a retired item has no service schedule.
                    HeadedSection("Maintenance schedule") { Text("Not scheduled (retired)") }
                } else {
                HeadedSection("Maintenance schedule") {
                    // Any whole number of days, as the website and server accept (a weekly clean,
                    // a yearly calibration), typed rather than stepped in fixed amounts.
                    KeyboardCaptionedField(label: "Service every (days, 0 for no schedule)",
                                           text: Binding(get: { intervalText }, set: { intervalText = $0; intervalNote = nil; intervalError = nil }),
                                           keyboard: .numberPad,
                                           // Shown under the box and said in its name (round 2, WI2-10).
                                           hint: "Whole days from 0 to 3650. A change is kept only after Save interval.",
                                           // The error, while there is one, is read with the field it is about.
                                           spokenError: intervalError.map { "Error: \($0)" })
                        .disabled(savingInterval)
                    Button(savingInterval ? "Saving interval…" : "Save interval") { Task { await saveInterval() } }
                        .disabled(savingInterval)
                    if let intervalError {
                        // Said in words and with an icon, not only shown in red.
                        Label { Text("Error: \(intervalError)") } icon: { Image(systemName: "exclamationmark.triangle.fill").accessibilityHidden(true) }
                            .font(.callout.weight(.medium)).foregroundStyle(Color.alertRed)
                    }
                    if let intervalNote { Text(intervalNote).font(.callout.weight(.medium)) }
                }
                }
                Section {
                    Button { logging = true } label: { Label("Log a service", systemImage: "wrench.and.screwdriver") }
                    // A retired item cannot be reserved (the server refuses it too).
                    if d.item.status != "Retired" {
                        Button { reserving = true } label: { Label("Reserve for a client", systemImage: "calendar.badge.plus") }
                    }
                }
                // 4.45.0: how many entries there are in all, and where the older ones are.
                // 4.49.0: with a server that pages them, the older entries are shown here on request.
                let service = d.maintenance + moreService
                let paged = servicePaging.more || !moreService.isEmpty
                HeadedSection(paged ? CaseworkWords.counted("Service history", shown: service.count, total: d.maintenanceTotal)
                              : countedHeading("Service history", shown: d.maintenance.count, total: d.maintenanceTotal)) {
                    if d.maintenance.isEmpty { Text("No service logged.").foregroundStyle(Color.secondaryText) }
                    if !paged, (d.maintenanceTotal ?? 0) > d.maintenance.count {
                        Text("The older entries are on the website's equipment page.").font(.callout)
                    }
                    ForEach(Array(service.enumerated()), id: \.offset) { index, m in
                        VStack(alignment: .leading, spacing: 2) {
                            Text("\(m.serviceType) · \(formatDate(m.serviceDate))").font(.body.weight(.semibold))
                            if let c = m.cost { Text("Cost \(money(c))").font(.caption).foregroundStyle(Color.secondaryText) }
                            if let by = m.byName, !by.isEmpty { Text("By \(by)").font(.caption).foregroundStyle(Color.secondaryText) }
                            if let n = m.notes, !n.isEmpty { Text(n).font(.callout) }
                        }
                        // One stop per service entry.
                        .accessibilityElement(children: .combine)
                        .accessibilityFocused($focusedService, equals: index)
                    }
                    ShowMoreRow(noun: "service history", paging: servicePaging) { Task { await loadMoreService() } }
                }
            }
        }
        .routeDestination(for: EquipmentReuseRoute.self) { _ in ATReuseModuleView() }
        .navigationTitle(itemName)
        .navigationBarTitleDisplayMode(.inline)
        .screenRefreshable { await load() }
        .task { await load() }
        .sheet(isPresented: $logging, onDismiss: announceSheetResult) { LogServiceSheet(itemId: itemId) { message in sheetResult = message; Task { await load() } } }
        .sheet(isPresented: $reserving, onDismiss: announceSheetResult) { ReservationSheet(fixedItemId: itemId) { message in sheetResult = message; Task { await load() } } }
        // Retiring asks first, naming the item, as equipment.php's confirmation page does.
        .confirmationDialog("Retire \(data?.item.name ?? itemName)?", isPresented: $confirmingRetire, titleVisibility: .visible) {
            Button("Retire \(data?.item.name ?? itemName)", role: .destructive) { Task { await setStatus("Retired", confirmRetire: true) } }
            Button("Keep \(data?.item.name ?? itemName) in service", role: .cancel) {}
        } message: {
            Text(equipmentRetireMessage(data?.retireText))
        }
    }

    /// 4.37.0 (S1): Mark in repair, Back in service and Retire, as the website's status choices.
    /// Each is its own button (a stop of its own), below the status rows.
    @ViewBuilder private func statusSection(_ d: EquipmentDetailResponse) -> some View {
        let buttons = equipmentStatusButtons(d.statusActions ?? [], name: d.item.name)
        if d.item.status == "Retired" && d.statusActions != nil {
            Section {
                Text("This item is retired. Start a Device reuse intake for it in AT services to put it back into service.")
                if api.can("clients") || api.can("equipment") || api.can("schedule") || api.can("admin") || api.can("billing") {
                    // 4.44.0: a value on the stack's path (the reuse module's own rows add to it).
                    OpenButton(value: EquipmentReuseRoute.intake) { Text("Device reuse intake in AT services") }
                }
            }
        } else if d.manageable == false {
            // As equipment.php's row: the status is changed by the staff the item is assigned to.
            Section { Text("This item is managed by the assigned staff.") }
        } else if !buttons.isEmpty {
            Section {
                ForEach(buttons, id: \.to) { b in
                    Button(changingStatus ? "Changing status…" : b.label, role: b.to == "Retired" ? .destructive : nil) {
                        if b.to == "Retired" { confirmingRetire = true } else { Task { await setStatus(b.to, confirmRetire: false) } }
                    }
                    .disabled(changingStatus)
                }
                if let statusNote { Text(statusNote).font(.callout.weight(.medium)) }
            }
        } else if let statusNote {
            Section { Text(statusNote).font(.callout.weight(.medium)) }
        }
    }

    private func setStatus(_ to: String, confirmRetire: Bool) async {
        guard !changingStatus else { return }
        changingStatus = true; error = nil; statusNote = nil
        defer { changingStatus = false }
        do {
            let r: EquipmentStatusReply = try await api.call("set_equipment_status", method: "POST",
                                                             body: ["equipment_id": itemId, "to": to, "confirm_retire": confirmRetire])
            let message = r.message ?? "Status updated."
            statusNote = message
            announce(message)
            await load()
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
    private func announceSheetResult() {
        if let message = sheetResult { announceAfterDismiss(message) }
        sheetResult = nil
    }
    /// 4.49.0: the next page of service entries (equipment_detail with offset). The entries
    /// carry no ids: the page is added as the server sent it, in its order.
    private func loadMoreService() async {
        guard servicePaging.begin() else { return }
        let token = servicePaging.token
        do {
            let r: EquipmentDetailResponse = try await api.call("equipment_detail", query: ["id": String(itemId), "offset": String(servicePaging.next)])
            guard servicePaging.token == token else { return }
            let first = (data?.maintenance.count ?? 0) + moreService.count
            moreService += r.maintenance
            servicePaging.ended(more: r.more, count: r.maintenance.count, offset: r.offset)
            showedMore(r.maintenance.count) { focusedService = first }
        } catch {
            guard servicePaging.token == token else { return }
            showMoreFailed(&servicePaging, error)
        }
    }

    private func load() async {
        do {
            error = nil
            let d: EquipmentDetailResponse = try await api.call("equipment_detail", query: ["id": String(itemId)])
            data = d
            moreService = []
            servicePaging = ShowMore(more: d.more, count: d.maintenance.count, offset: d.offset)
            // A reload after a sheet or a save keeps an interval typed but not yet saved.
            let server = String(d.item.maintenanceIntervalDays ?? 0)
            if savedIntervalText == nil || intervalText == savedIntervalText { intervalText = server }
            savedIntervalText = server
        }
        catch { showFormError(error.localizedDescription, in: &self.error) }
    }
    private func saveInterval() async {
        // Each refusal is spoken once, here (the line beside the field does not announce itself).
        guard let days = parsedIntervalDays(intervalText) else {
            intervalNote = nil; intervalError = intervalFormatMessage; announce(intervalFormatMessage); return
        }
        savingInterval = true; intervalError = nil; intervalNote = nil
        do {
            let _: OKResponse = try await api.call("set_equipment_interval", body: ["equipment_id": itemId, "interval": days])
            intervalText = String(days); savedIntervalText = intervalText
            // Said as soon as the save succeeds, so a failed refresh below is not heard as a failed save.
            let message = days == 0 ? "Service schedule turned off." : "Service interval saved: every \(days) day\(days == 1 ? "" : "s")."
            intervalNote = message; announce(message)
            savingInterval = false
            await load()
        } catch {
            let message = "Service interval not saved. \(error.localizedDescription)"
            intervalError = message; announce(message); savingInterval = false
        }
    }
}

struct LogServiceSheet: View {
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    let itemId: Int; let onDone: (String) -> Void
    @State private var type = "Maintenance"; @State private var date = Date(); @State private var notes = ""; @State private var cost = ""
    @State private var busy = false; @State private var error: String?
    @State private var askingDiscard = false
    @State private var typed = TypedEntries()
    private var hasChanges: Bool {
        type != "Maintenance" || !Calendar.current.isDateInToday(date)
            || [notes, cost].contains { !$0.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }
    }
    var body: some View {
        RoutedStack {
            // The error banner is the form's first row; it is scrolled into view and given
            // VoiceOver focus when a problem is reported (see ErrorFocusForm).
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Log service") {
                Picker("Type", selection: $type) { ForEach(maintenanceTypes, id: \.self) { Text($0) } }
                // A service cannot be logged in the future: a later date would push "last
                // serviced" ahead and hide the item from the service-due list.
                TypedDateField("Date", date: $date, entries: typed, latest: Date())
                // Visible names that stay once a field holds text.
                CaptionedField(label: "Notes", text: $notes)
                KeyboardCaptionedField(label: "Cost (digits, like 12.50)", text: $cost, keyboard: .decimalPad, errorName: "Cost")
            }
            .navigationTitle("Log service").navigationBarTitleDisplayMode(.inline)
            .toolbar {
                // Not while saving: the service would still be logged, with no word of it here.
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) { Button("Save") { Task { await submit() } }.disabled(busy) }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this service entry?",
                                 asking: $askingDiscard) { dismiss() }
        }
    }
    private func submit() async {
        if typed.refuses(&error) { return }
        guard let costText = checkedAmount(cost) else { showFormError(amountFormatMessage("Cost", typed: cost), in: &error); return }
        busy = true; error = nil
        var body: [String: Any] = ["equipment_id": itemId, "service_type": type, "service_date": APIDate.day(date), "notes": notes, "cost": costText]
        body["idem_key"] = idem.key(for: body)
        do { let _: OKResponse = try await api.call("equipment_service", body: body); idem.answered(); onDone("Service logged."); dismiss() }
        catch APIError.network {
            // The request may have arrived: it isn't known whether the service was logged, and
            // saving it again would log it twice.
            busy = false
            showFormError("The connection dropped before the server answered, so it isn't known whether this service was logged. Check the item's service history for \(type) on \(date.formatted(date: .abbreviated, time: .omitted)) before saving it again.", in: &self.error)
        }
        catch { idem.failed(error); busy = false; showFormError(IdemKey.message(for: error), in: &self.error) }
    }
}

struct Reservation: Decodable, Identifiable {
    let id: Int; let status: String; let neededFrom: String?; let neededUntil: String?; let notes: String?
    let itemName: String; let itemStatus: String; let clientName: String; let clientId: Int
}
struct ReservationsResponse: Decodable { let reservations: [Reservation] }

/// Where Equipment's list goes (4.44.0, RoutedStack): Reservations & waitlist, or an item's
/// Service & details.
enum EquipmentRoute: Hashable {
    case reservations
    case detail(Int, String)
}

/// A retired item's Device reuse intake (4.44.0), opened from Service & details wherever that
/// screen is pushed (Equipment, Compliance), so the reuse module's own rows stay on one path.
enum EquipmentReuseRoute: Hashable {
    case intake
}

struct ReservationsView: View {
    @EnvironmentObject var api: API

    /// What VoiceOver reads for a reservation: item, client and status, and when it is needed.
    private func reservationSpoken(_ r: Reservation) -> String {
        [r.itemName, "\(r.clientName), \(r.status)", r.neededFrom.map { "Needed from \(formatDate($0))" }]
            .compactMap { $0 }.joined(separator: ", ")
    }
    @State private var reservations: [Reservation] = []
    /// Set once the list has loaded, so "No active reservations." is never claimed before then.
    @State private var loaded = false
    @State private var error: String?
    @State private var adding = false
    @State private var pendingCancel: Reservation?
    /// A sheet's success message, announced once the sheet has gone (see announceAfterDismiss).
    @State private var sheetResult: String?
    /// After a cancel takes a reservation off the list, VoiceOver is put on the one that took
    /// its place (-1: the empty-list text; errorFocus: the error banner, after a failure).
    @AccessibilityFocusState private var focusedReservation: Int?
    private let errorFocus = -2
    private let errorRow = "reservationsError"
    var body: some View {
        ScrollViewReader { proxy in
            List {
                if let error {
                    ErrorBanner(message: error).listRowSeparator(.hidden)
                        .id(errorRow)
                        .accessibilityFocused($focusedReservation, equals: errorFocus)
                    // A button as well as pull-to-refresh, which needs a drag.
                    if reservations.isEmpty {
                        Button { Task { await load() } } label: { Label("Try loading reservations again", systemImage: "arrow.clockwise") }
                    }
                }
                if !loaded && error == nil { ProgressView("Loading reservations…") }
                if loaded && reservations.isEmpty && error == nil {
                    Text("No active reservations.").foregroundStyle(Color.secondaryText)
                        .accessibilityFocused($focusedReservation, equals: -1)
                }
                ScopedForEach("reservation", reservations) { r in
                    VStack(alignment: .leading, spacing: 2) {
                        VStack(alignment: .leading, spacing: 2) {
                            Text(r.itemName).font(.body.weight(.semibold))
                            // The 7:1 secondary-text colour (system secondary is about 3.4:1).
                            Text("\(r.clientName) · \(r.status)").font(.caption).foregroundStyle(Color.secondaryText)
                            if let f = r.neededFrom { Text("Needed from \(formatDate(f))").font(.caption).foregroundStyle(Color.secondaryText) }
                        }
                        .rowSummary(reservationSpoken(r))
                        .accessibilityFocused($focusedReservation, equals: r.id)
                        .onPhoneRow { $0.accessibilityAction(named: "Cancel reservation") { pendingCancel = r } }
                        // A visible single-tap way to cancel, as well as the swipe action below.
                        Button { pendingCancel = r } label: { Label("Cancel reservation", systemImage: "xmark.circle") }
                            .borderedButton()
                            .controlSize(.largeTarget)
                            .padding(.top, 4)
                            .accessibilityLabel("Cancel reservation of \(r.itemName) for \(r.clientName)")
                            .accessibilityInputLabels(["Cancel reservation", "Cancel reservation of \(r.itemName) for \(r.clientName)"])
                    }
                    // VoiceOver: the lines are one stop and Cancel reservation (confirmed first)
                    // the button after it, on the iPhone as on the Mac (4.45.0, IP1: it was only
                    // on the Actions rotor); the rotor keeps it as a shortcut.
                    // Confirmed first: a cancelled waitlist place cannot be given back.
                    .swipeActions(allowsFullSwipe: false) {
                        Button { pendingCancel = r } label: {
                            Label("Cancel reservation of \(r.itemName) for \(r.clientName)", systemImage: "xmark.circle")
                        }
                        // White on #9B1C1C is 8.2:1 (system red was 3.55:1).
                        .tint(Color.alertFill)
                    }
                }
            }
            // The banner is the list's first row: a failed cancel from a reservation further down
            // would otherwise leave it off screen, where a List never draws it, so it was neither
            // seen nor heard. Scroll it into view once it exists, then put VoiceOver on it.
            .onValueChange(of: error) { message in
                guard let message else { return }
                claimFormErrorFocus(message)   // VoiceOver is put on the banner, which reads it
                DispatchQueue.main.async { withAnimation(A11y.isReduceMotionEnabled ? nil : .default) { proxy.scrollTo(errorRow, anchor: .top) } }
                Task { @MainActor in
                    try? await Task.sleep(nanoseconds: 400_000_000)
                    focusedReservation = errorFocus
                }
            }
        }
        .confirmationDialog(
            "Cancel the reservation of \(pendingCancel?.itemName ?? "") for \(pendingCancel?.clientName ?? "")? A waitlist place cannot be given back.",
            isPresented: Binding(get: { pendingCancel != nil }, set: { if !$0 { pendingCancel = nil } }),
            titleVisibility: .visible
        ) {
            Button("Cancel reservation", role: .destructive) {
                if let r = pendingCancel { Task { await cancel(r.id) } }
                pendingCancel = nil
            }
            Button("Keep reservation", role: .cancel) { pendingCancel = nil }
        }
        .navigationTitle("Reservations")
        .navigationBarTitleDisplayMode(.inline)
        .screenRefreshable { await load() }
        .task { await load() }
        .toolbar { ToolbarItem(placement: .primaryAction) { Button { adding = true } label: { Image(systemName: "plus") }.accessibilityLabel("Add reservation").macHelp("Add reservation") } }
        #if os(macOS)
        // File › Add Reservation (Command-N) while this screen is in front (4.45.0, MC9).
        .macNewCommand("Add Reservation") { adding = true }
        #endif
        .sheet(isPresented: $adding, onDismiss: announceSheetResult) { ReservationSheet(fixedItemId: nil) { message in sheetResult = message; Task { await load() } } }
    }
    private func announceSheetResult() {
        if let message = sheetResult { announceAfterDismiss(message) }
        sheetResult = nil
    }
    private func load() async {
        // The error (and its retry button) stays until a reload succeeds, so VoiceOver focus is
        // not dropped by the retry itself; a successful retry is said.
        let retry = error != nil
        do {
            let r: ReservationsResponse = try await api.call("reservations"); reservations = r.reservations; loaded = true; error = nil
            if retry { announce("Reservations loaded: \(reservations.count).") }
        }
        catch { showFormError(error.localizedDescription, in: &self.error) }
    }
    private func cancel(_ id: Int) async {
        let index = reservations.firstIndex(where: { $0.id == id }) ?? 0
        do {
            error = nil
            struct CancelReply: Decodable { let promoted: Bool? }
            let reply: CancelReply = try await api.call("cancel_reservation", body: ["reservation_id": id])
            await load()
            // The cancelled row (where VoiceOver was) has gone: put VoiceOver on the reservation
            // now in its place, then confirm, after the focus move so it is not cut off.
            if !reservations.contains(where: { $0.id == id }) {
                focusedReservation = reservations.isEmpty ? -1 : reservations[min(index, reservations.count - 1)].id
            }
            // 4.34.0: the waitlist moved up, as the website says it.
            announceAfterDismiss(reply.promoted == true
                ? "Reservation cancelled. The item is now held for the client who has waited longest on its waitlist."
                : "Reservation cancelled.")
        }
        catch { showFormError(error.localizedDescription, in: &self.error) }
    }
}

struct ReservationSheet: View {
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    let fixedItemId: Int?
    /// Called with the message for the parent to announce once the sheet has gone.
    let onDone: (String) -> Void
    @State private var items: [EquipmentItem] = []
    @State private var itemsError: String?
    @State private var selectedItem: Int?
    @State private var selectedClient: Int?
    @State private var hasFrom = false; @State private var from = Date()
    /// Needed until (4.34.0, as the website): today or later, or not set.
    @State private var hasUntil = false; @State private var until = Date()
    @State private var notes = ""; @State private var busy = false; @State private var error: String?
    @State private var askingDiscard = false
    /// The date boxes' unreadable text, which Reserve refuses (4.43.0).
    @State private var typed = TypedEntries()

    private var hasChanges: Bool {
        (fixedItemId == nil && selectedItem != nil) || selectedClient != nil || hasFrom || hasUntil
            || !notes.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
    }

    var body: some View {
        RoutedStack {
            // The error banner is the form's first row; it is scrolled into view and given
            // VoiceOver focus when a problem is reported (see ErrorFocusForm).
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Reserve item") {
                if fixedItemId == nil {
                    Picker("Item", selection: $selectedItem) {
                        Text("Choose…").tag(nil as Int?)
                        ForEach(reservableItems) { i in Text("\(i.name) (\(i.status))").tag(i.id as Int?) }
                    }
                    if let itemsError {
                        ErrorBanner(message: itemsError)
                        Button { Task { await loadItems() } } label: { Label("Try loading items again", systemImage: "arrow.clockwise") }
                    }
                }
                NewRecordClientPicker(title: "Client (required)", selection: $selectedClient)
                // One typed box each (4.43.0); empty is not set.
                TypedDateField("Needed from", day: .typedDay(on: $hasFrom, $from), entries: typed, allowsEmpty: true)
                TypedDateField("Needed until", day: .typedDay(on: $hasUntil, $until), entries: typed, allowsEmpty: true,
                               earliest: Calendar.current.startOfDay(for: Date()))
                // A visible name that stays once the field holds text.
                CaptionedField(label: "Notes", text: $notes)
            }
            .navigationTitle("Reserve item").navigationBarTitleDisplayMode(.inline)
            .toolbar {
                // Not while saving: the reservation would still be made, with no word of it here.
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    Button("Reserve") { Task { await submit() } }
                        .disabled(busy || selectedClient == nil || (fixedItemId == nil && selectedItem == nil))
                        .helpInLabel(fixedItemId == nil && selectedItem == nil ? "Choose an item first."
                            : (selectedClient == nil ? "Choose a client first." : ""), label: "Reserve")
                        // On the Mac (4.44.0) why it is unavailable is in its name: a hint may never be read.
                        .onMac { $0.accessibilityLabel(fixedItemId == nil && selectedItem == nil ? "Reserve, choose an item first"
                            : (selectedClient == nil ? "Reserve, choose a client first" : "Reserve")) }
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this reservation?",
                                 asking: $askingDiscard) { dismiss() }
            .task { if fixedItemId == nil && items.isEmpty { await loadItems() } }
        }
    }
    /// One entry per item (an item with two open loans is listed twice by the equipment action).
    private var reservableItems: [EquipmentItem] {
        var seen = Set<Int>()
        return items.filter { $0.status != "Retired" && seen.insert($0.id).inserted }
    }
    private func loadItems() async {
        // The error and its retry button stay until the list loads; a successful retry is said.
        let retry = itemsError != nil
        do {
            let e: EquipmentResponse = try await api.call("equipment"); items = e.equipment; itemsError = nil
            if retry { announce("Equipment list loaded: \(items.count) item\(items.count == 1 ? "" : "s").") }
        }
        catch { showFormError("Could not load the equipment list. \(error.localizedDescription)", in: &itemsError) }
    }
    private func submit() async {
        guard let cid = selectedClient else { return }
        let eid = fixedItemId ?? selectedItem ?? 0
        if typed.refuses(&error) { return }
        // 4.34.0: as the website, the end of the need cannot come before its start.
        if hasUntil && hasFrom && APIDate.day(until) < APIDate.day(from) {
            showFormError("Needed until: choose the day the need ends, on or after Needed from (\(from.formatted(date: .abbreviated, time: .omitted))).", in: &error)
            return
        }
        busy = true; error = nil
        var b: [String: Any] = ["equipment_id": eid, "client_id": cid, "notes": notes]
        if hasFrom { b["needed_from"] = APIDate.day(from) }
        if hasUntil { b["needed_until"] = APIDate.day(until) }
        b["idem_key"] = idem.key(for: b)
        do {
            let r: ReservationResult = try await api.call("add_reservation", body: b)
            idem.answered()
            // The server puts the request on the waitlist when the item is out or already held.
            onDone(r.status == "Waitlist"
                ? "Added to the waitlist. The item is not available now."
                : (r.status == "Reserved" ? "Item reserved." : "Reservation saved."))
            dismiss()
        }
        catch { idem.failed(error); busy = false; showFormError(IdemKey.message(for: error, what: "the reservation"), in: &self.error) }
    }
}

/// add_reservation's reply: `status` is "Reserved" or "Waitlist".
struct ReservationResult: Decodable {
    let status: String?
    private enum CodingKeys: String, CodingKey { case status }
    // Tolerant: once the server says ok the reservation exists; an unexpected status must not
    // be shown as a failure that invites a duplicate.
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        status = try? c.decodeIfPresent(String.self, forKey: .status)
    }
}

struct AddEquipmentSheet: View {
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    let onDone: () -> Void
    @State private var name = ""; @State private var category = "Other"; @State private var serial = ""
    @State private var condition = "Good"; @State private var value = ""; @State private var interval = ""; @State private var notes = ""
    /// 4.37.0 (S3), as equipment.php's add form: the AT Act type ("" = guessed from the category),
    /// the purchase date when known, and the useful life in months (blank = 36).
    @State private var atType = ""
    @State private var knowsPurchaseDate = false
    @State private var purchaseDate = Date()
    @State private var usefulLife = ""
    @State private var busy = false; @State private var error: String?
    @State private var askingDiscard = false
    /// The date box's unreadable text, which Add refuses (4.43.0).
    @State private var typed = TypedEntries()
    private var hasChanges: Bool {
        category != "Other" || condition != "Good" || !atType.isEmpty || knowsPurchaseDate
            || [name, serial, value, interval, notes, usefulLife].contains { !$0.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }
    }
    private var purchaseRange: ClosedRange<Date> {
        let start = Calendar(identifier: .gregorian).date(from: DateComponents(year: 1970, month: 1, day: 1)) ?? .distantPast
        return start...Date()
    }
    var body: some View {
        RoutedStack {
            // The error banner is the form's first row; it is scrolled into view and given
            // VoiceOver focus when a problem is reported (see ErrorFocusForm).
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Add equipment") {
                // Visible names that stay once a field holds text.
                CaptionedField(label: "Item name (required)", text: $name, errorName: "Item name")
                Picker("Category", selection: $category) { ForEach(equipmentCategoriesApp, id: \.self) { Text($0) } }
                CaptionedField(label: "Serial #", text: $serial)
                    .textInputAutocapitalization(.never)
                    .autocorrectionDisabled()
                Picker("Condition", selection: $condition) { ForEach(equipmentConditions, id: \.self) { Text($0) } }
                KeyboardCaptionedField(label: "Value in USD (digits, like 12.50)", text: $value, keyboard: .decimalPad, errorName: "Value")
                // 4.37.0 (S3): the website's order after the value.
                Picker("AT Act type", selection: $atType) {
                    Text("Guessed from the category").tag("")
                    ForEach(equipmentATTypes, id: \.self) { Text($0).tag($0) }
                }
                // One typed box (4.43.0); empty is not known.
                TypedDateField("Purchase date", day: .typedDay(on: $knowsPurchaseDate, $purchaseDate), entries: typed, allowsEmpty: true,
                               earliest: purchaseRange.lowerBound, latest: purchaseRange.upperBound)
                KeyboardCaptionedField(label: "Useful life in months (optional; 1 to 600, default 36)", text: $usefulLife,
                                       keyboard: .numberPad, errorName: "Useful life")
                // Any whole number of days, as on the website; left empty (or 0) for no schedule.
                KeyboardCaptionedField(label: "Service interval in days (optional)", text: $interval, keyboard: .numberPad,
                                       hint: "Whole days from 0 to 3650. Leave empty or enter 0 for no service schedule.")
                CaptionedField(label: "Notes", text: $notes)
            }
            .navigationTitle("Add equipment").navigationBarTitleDisplayMode(.inline)
            .toolbar {
                // Not while saving: the item would still be added, with no word of it here.
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                // Left enabled: a missing name is explained by the error banner, not a dimmed button.
                ToolbarItem(placement: .confirmationAction) {
                    Button("Add") { Task { await submit() } }.disabled(busy)
                        .accessibilityLabel("Add equipment").accessibilityInputLabels(["Add", "Add equipment"])   // named for the Buttons rotor and Voice Control (4.45.0, IP22)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this new item?",
                                 asking: $askingDiscard) { dismiss() }
        }
    }
    private func submit() async {
        if typed.refuses(&error) { return }
        if name.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
            showFormError("Item name: enter the item's name.", in: &error); return
        }
        guard let valueText = checkedAmount(value) else { showFormError(amountFormatMessage("Value", typed: value), in: &error); return }
        let intervalDays: Int
        if interval.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty { intervalDays = 0 }
        else if let days = parsedIntervalDays(interval) { intervalDays = days }
        else { showFormError(intervalFormatMessage, in: &error); return }
        busy = true; error = nil
        var body: [String: Any] = ["name": name, "category": category, "serial": serial, "condition": condition, "value": valueText, "maintenance_interval_days": intervalDays, "notes": notes]
        body.merge(equipmentAddExtras(atType: atType, purchaseDate: knowsPurchaseDate ? APIDate.day(purchaseDate) : "", usefulLife: usefulLife)) { $1 }
        body["idem_key"] = idem.key(for: body)
        var refused: [String: String] = [:]
        do { let _: OKResponse = try await api.call("add_equipment", body: body, refusal: { refused = refusalFields($0) }); idem.answered(); onDone(); dismiss() }
        // (confirmation + VoiceOver announce, after the sheet has gone, handled by the parent's AddEquipmentSheet closure)
        catch APIError.network {
            // The request may have arrived: it isn't known whether the item was added, and
            // adding it again would list it twice.
            busy = false
            showFormError("The connection dropped before the server answered, so it isn't known whether this item was added. Check the equipment list for “\(name.trimmingCharacters(in: .whitespacesAndNewlines))” before adding it again.", in: &self.error)
        }
        catch APIError.server(let message) {
            // Refusals are tied to their fields (4.37.0, S3: the server's equipment_input() messages).
            idem.answered(); busy = false
            let names = ["name": "Item name", "value": "Value", "purchase_date": "Purchase date", "useful_life_months": "Useful life"]
            let order = ["name", "serial", "value", "purchase_date", "useful_life_months", "maintenance_interval_days", "notes"]
            showFormError(message, in: &self.error, field: refusedFieldName(refused, order: order, names: names))
        }
        catch { idem.failed(error); busy = false; showFormError(IdemKey.message(for: error), in: &self.error) }
    }
}

/// The AT Act types (form_options.lists.at_types; the website's ten when an older server sends none).
var equipmentATTypes: [String] {
    FormOptions.list("at_types", ["Vision", "Hearing", "Speech communication", "Learning, cognition and developmental",
                                  "Mobility, seating and positioning", "Daily living", "Environmental adaptations",
                                  "Vehicle modification and transportation", "Computers and related", "Recreation, sports and leisure"])
}

/// add_equipment's 4.37.0 keys (S3): the AT type ("" lets the server guess it from the category),
/// the purchase date ("" when not known) and the useful life, left out when blank (36 then).
func equipmentAddExtras(atType: String, purchaseDate: String, usefulLife: String) -> [String: Any] {
    var extras: [String: Any] = ["at_type": atType, "purchase_date": purchaseDate]
    let life = usefulLife.trimmingCharacters(in: .whitespacesAndNewlines)
    if !life.isEmpty { extras["useful_life_months"] = life }
    return extras
}
