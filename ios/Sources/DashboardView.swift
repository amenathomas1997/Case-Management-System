import SwiftUI
import SafariServices

struct DashboardView: View {
    @EnvironmentObject var api: API
    @Environment(\.dynamicTypeSize) private var typeSize
    @EnvironmentObject var navigation: AppNavigation
    @State private var data: DashboardData?
    @State private var error: String?
    @State private var showingVoice = false
    /// Log hours, opened by the "Log hours" Siri shortcut (AppNavigation.quickAction).
    @State private var showingLogHours = false
    /// Offline entries is on screen: its link stays while it is, or emptying the queue (Retry
    /// now, Discard, or a background sync) would remove the link and pop the screen mid-status.
    @State private var offlineEntriesOpen = false
    /// Unread alerts (the website's Alerts count); nil until known.
    @State private var unreadAlerts: Int?
    @State private var webPage: WebPage?
    /// Referral deadlines over 90 days (4.25.0); nil when not allowed or not available.
    @State private var referralDeadlines: ReferralDeadlinePanel?
    /// Completed sessions whose case note is not written yet (notes_to_write, 4.31.0); nil from
    /// an older server or without the clients permission, which hides the section.
    @State private var notesToWrite: NotesToWriteResponse?
    /// The case-note editor opened from Notes to write, and its result once saved.
    @State private var noteRequest: SessionNoteRequest?
    @State private var noteSavedMessage: String?

    private func openQuickAction() {
        guard let action = navigation.quickAction else { return }
        navigation.quickAction = nil
        webPage = nil
        switch action {
        case .logHours: showingVoice = false; showingLogHours = true
        case .voice: showingLogHours = false; showingVoice = true
        }
    }

    var body: some View {
        // 4.44.0: a RoutedStack, so Go › Back (Command-[) works here on the Mac.
        RoutedStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 16) {
                    if let error { ErrorBanner(message: error) }
                    if let notice = api.updateNotice {
                        Text(notice).font(.callout.weight(.medium))
                    }
                    if !api.accessHold.isEmpty {
                        // 4.16.0: client records wait until these are done. 4.36.0: the words, then
                        // both pages as links of their own (the hold may be training, not agreements).
                        Text("Client records open once you finish: " + api.accessHold.joined(separator: ", ") + ".").font(.callout.weight(.semibold))
                        SectionLink("agreements") { AgreementsView() } label: { dashboardRow("My agreements") }
                            .buttonStyle(.plain)
                        SectionLink("training") { TrainingView() } label: { dashboardRow("My training") }
                            .buttonStyle(.plain)
                    }
                    if let data {
                        bannerRows(data)
                        todayPanel(data)
                        // 4.31.0: sessions completed without their case note, each with Write it now.
                        if let notes = notesToWrite, !notes.notes.isEmpty {
                            Text("Notes to write (\(max(notes.total, notes.notes.count)))")
                                .font(.headline)
                                .padding(.top, 8)
                                .accessibilityAddTraits(.isHeader)
                            ForEach(notes.notes.prefix(10)) { item in
                                NoteToWriteRow(item: item) {
                                    noteSavedMessage = nil
                                    noteRequest = SessionNoteRequest(target: item, arrival: item.contextLine + ".")
                                }
                                .padding(12)
                                .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
                            }
                            if max(notes.total, notes.notes.count) > 10 {
                                Text("Showing the 10 newest. The Schedule lists them all.")
                                    .font(.callout).foregroundStyle(Color.secondaryText)
                            }
                        }
                        // Your week (4.36.0), after Notes to write as on the website: one stop.
                        if let week = data.weekText, !week.isEmpty {
                            Text(week).font(.callout)
                        }
                        // As on the website, a figure the account has no permission for is left
                        // out (the server sends 0 for it, which would read as a fact).
                        // One column at the accessibility text sizes (4.30.0), as Utilization's
                        // tiles: in two, the figures and captions broke mid-number and mid-word.
                        LazyVGrid(columns: typeSize.isAccessibilitySize ? [GridItem(.flexible())]
                                                                        : [GridItem(.flexible()), GridItem(.flexible())],
                                  spacing: 12) {
                            if api.can("clients") {
                                StatTile(number: "\(data.activeClients)", label: "Active training")
                                StatTile(number: "\(data.pendingClients)", label: "Pending assessment")
                            }
                            if api.can("referrals") {
                                StatTile(number: "\(data.newReferrals)", label: "New referrals")
                            }
                            if api.can("billing") {
                                // As on the website: the amount also counts unbilled mileage and
                                // expenses, and covers only the caseload of a caseload-scoped account.
                                StatTile(number: String(format: "%.2f", data.unbilledHours),
                                         label: String(format: "Unbilled hours %@ ($%.2f with mileage and expenses)",
                                                       api.scoped ? "on your caseload" : "across all tracks", data.unbilledAmount))
                            }
                        }
                        myTasksPanel(data)
                        // 4.45.0: the website's referral-deadline panel in full (it was one line):
                        // contacted, waiting and overdue, and assessed, for the last 90 days.
                        if api.can("referrals"), let deadlines = referralDeadlines, deadlines.worthShowing {
                            Text("Referral deadlines, last 90 days")
                                .font(.headline)
                                .padding(.top, 8)
                                .accessibilityAddTraits(.isHeader)
                            Text(deadlines.contactedLine).font(.callout.weight(.medium))
                                .frame(maxWidth: .infinity, alignment: .leading)
                            SectionLink("referrals") { ReferralsView() } label: { dashboardRow(deadlines.waitingLine) }
                                .buttonStyle(.plain)
                                .accessibilityLabel(deadlines.waitingLine + " Opens Referrals.")
                            Text(deadlines.assessedLine).font(.callout.weight(.medium))
                                .frame(maxWidth: .infinity, alignment: .leading)
                        }

                        if api.can("clients") {
                            Text(data.authSoonDays.map { "Expired or expiring within \($0) days" } ?? "Authorizations ending soon")
                                .font(.headline)
                                .padding(.top, 8)
                                .accessibilityAddTraits(.isHeader)
                            if data.expiring.isEmpty {
                                Text(data.authSoonDays.map { "No authorizations have expired or expire in the next \($0) days." } ?? "No authorizations have expired or are ending soon.")
                                    .foregroundStyle(Color.secondaryText)
                            } else {
                                ForEach(data.expiring) { track in
                                    let row = VStack(alignment: .leading, spacing: 2) {
                                        Text(track.client).font(.body.weight(.semibold))
                                        // The words say which it is: the lapsed ones are not shown by colour.
                                        Text("\(track.title) — \(track.isExpired == true ? "expired" : "expires") \(formatDate(track.expirationDate))")
                                            .font(.callout)
                                            .foregroundStyle(Color.secondaryText)
                                    }
                                    .frame(maxWidth: .infinity, alignment: .leading)
                                    .padding(12)
                                    .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
                                    .accessibilityElement(children: .combine)
                                    // 4.36.0: opens the client, as the website's row links do.
                                    if let clientId = track.clientId, clientId > 0 {
                                        NavigationLink(value: clientId) { row }
                                            .buttonStyle(.plain)
                                    } else {
                                        row
                                    }
                                }
                                // The list holds the 10 soonest; say so when there are more.
                                if let total = data.expiringTotal, total > data.expiring.count {
                                    Text("Showing the \(data.expiring.count) soonest of \(total). Compliance lists them all.")
                                        .font(.callout).foregroundStyle(Color.secondaryText)
                                } else if data.expiringTotal == nil && data.expiring.count >= 10 {
                                    Text("Showing the \(data.expiring.count) soonest. Compliance lists them all.")
                                        .font(.callout).foregroundStyle(Color.secondaryText)
                                }
                            }
                        }
                        if !data.recentReferrals.isEmpty {
                            Text("Recent referrals").font(.headline).padding(.top, 8)
                                .accessibilityAddTraits(.isHeader)
                            ForEach(data.recentReferrals) { referral in
                                VStack(alignment: .leading, spacing: 2) {
                                    Text("\(referral.clientName) — \(referral.reason)").font(.callout.weight(.medium))
                                    Text("\(referral.status) · \(formatDateTime(referral.createdAt))")
                                        .font(.caption).foregroundStyle(Color.secondaryText)
                                }
                                .frame(maxWidth: .infinity, alignment: .leading)
                                .padding(10)
                                .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
                                .accessibilityElement(children: .combine)
                            }
                        }
                        if !data.recentNotes.isEmpty {
                            Text("Latest notes").font(.headline).padding(.top, 8)
                                .accessibilityAddTraits(.isHeader)
                            ForEach(data.recentNotes) { note in
                                let row = VStack(alignment: .leading, spacing: 2) {
                                    Text("\(note.clientName): \(note.subject)").font(.callout.weight(.medium))
                                    Text("\(note.noteType) · \(formatDateTime(note.createdAt))")
                                        .font(.caption).foregroundStyle(Color.secondaryText)
                                }
                                .frame(maxWidth: .infinity, alignment: .leading)
                                .padding(10)
                                .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
                                // One stop, as the linked version is.
                                .accessibilityElement(children: .combine)
                                // Opening a client record needs the clients permission.
                                if api.can("clients") {
                                    NavigationLink(value: note.clientId) { row }
                                        .buttonStyle(.plain)
                                } else {
                                    row
                                }
                            }
                        }
                    } else if error == nil {
                        ProgressView().frame(maxWidth: .infinity).padding(40)
                    }

                    Text("More tools").font(.headline).padding(.top, 12)
                        .accessibilityAddTraits(.isHeader)
                    // Entries kept on this phone (no signal, or refused by the server): see, retry,
                    // copy or discard them.
                    if api.pendingSync > 0 || offlineEntriesOpen {
                        MoreToolLink(title: api.pendingSync > 0 ? "Offline entries (\(api.pendingSync))" : "Offline entries (none waiting)",
                                     subtitle: Platform.onDevice("Kept on this phone until they upload"),
                                     systemImage: "icloud.and.arrow.up") {
                            OfflineEntriesView()
                                .onAppear { offlineEntriesOpen = true }
                                .onDisappear { offlineEntriesOpen = false }
                        }.onMac("offlineEntries")
                    }
                    MoreToolLink(title: "Action center",
                                 subtitle: api.can("clients") && api.aiHas("briefing") ? "Priorities and AI case briefings" : "Priorities",
                                 systemImage: "checklist") { WorkflowActionsView() }.onMac("actionCenter")
                    MoreToolLink(title: "Tasks", subtitle: "Follow-ups: overdue, today and upcoming", systemImage: "checkmark.circle") { TasksView() }.onMac("tasks")
                    MoreToolLink(title: unreadAlerts.map { $0 > 0 ? "Alerts (\($0) new)" : "Alerts" } ?? "Alerts",
                                 subtitle: "Things that happened while you were away", systemImage: "bell") {
                        NotificationsView { unreadAlerts = $0 }
                    }.onMac("alerts")
                    if api.can("clients") { MoreToolLink(title: "Client portal requests", subtitle: "Appointments, changes and device help clients asked for", systemImage: "tray.full") { PortalRequestsView() }.onMac("portalRequests") }
                    if api.can("clients") { MoreToolLink(title: "Intake progress", subtitle: "Referrals and clients by stage", systemImage: "chart.bar.doc.horizontal") { PipelineView() }.onMac("intakeProgress") }
                    // 4.38.0 (T6, T15): shown by a server that has them.
                    if api.can("clients") && api.serverAtLeast(4, 38) {
                        MoreToolLink(title: "Incoming authorizations", subtitle: "Approved authorization emails: paste or forward one, match the client and start the track.",
                                     systemImage: "envelope.open") { AuthorizationsView() }.onMac("incomingAuthorizations")
                        MoreToolLink(title: "Data quality", subtitle: "Likely duplicate clients and records to tidy before a report is due.",
                                     systemImage: "checkmark.seal") { DataQualityView() }.onMac("dataQuality")
                        MoreToolLink(title: "Documentation audit", systemImage: "doc.badge.ellipsis") { DocAuditView() }.onMac("documentationAudit")
                    }
                    if api.can("billing") { MoreToolLink(title: "Invoices", subtitle: "Status, balances, and marking drafts submitted", systemImage: "doc.plaintext") { InvoicesView() }.onMac("invoices") }
                    // AT services offers only modules the user holds a permission for, so the link
                    // is shown only when at least one of them is available.
                    if api.can("clients") || api.can("equipment") || api.can("schedule") || api.can("admin") || api.can("billing") {
                        MoreToolLink(title: "AT services", subtitle: "Assistive technology services", systemImage: "accessibility") { ATServicesView() }.onMac("atServices")
                    }
                    // Compliance and the voice assistant read client records (the server's
                    // 'clients' permission), like the other client tools below.
                    if api.can("clients") { MoreToolLink(title: "Compliance", systemImage: "checklist") { ComplianceView() }.onMac("compliance") }
                    if api.can("clients") { MoreToolLink(title: "Documentation review", subtitle: "Notes flagged for review", systemImage: "doc.text.magnifyingglass") { DocReviewView() }.onMac("documentationReview") }
                    if api.can("clients") { MoreToolLink(title: "Device follow-ups", systemImage: "arrow.triangle.2.circlepath") { FollowupsView() }.onMac("deviceFollowups") }
                    if api.can("clients") { MoreToolLink(title: "Messages", systemImage: "bubble.left.and.bubble.right") { MessagesView() }.onMac("messages") }
                    if api.can("clients") { MoreToolLink(title: "Incidents & safety", systemImage: "exclamationmark.triangle") { IncidentsView() }.onMac("incidents") }
                    if api.can("analytics") { MoreToolLink(title: "Staff utilization", systemImage: "chart.bar.xaxis") { UtilizationView() }.onMac("utilization") }
                    if api.can("procurement") { MoreToolLink(title: "Device procurement", systemImage: "shippingbox.and.arrow.backward") { ProcurementView() }.onMac("procurement") }
                    if api.can("programs") { MoreToolLink(title: "Pre-ETS programs", subtitle: "Pre-employment transition services", systemImage: "person.3.sequence") { ProgramsView() }.onMac("programs") }
                    if api.can("clients") { MoreToolLink(title: "Worksite accommodations", systemImage: "building.2") { AccommodationsView() }.onMac("accommodations") }
                    if api.can("schedule") { MoreToolLink(title: "Interpreter / transport bookings", systemImage: "hands.sparkles") { BookingsView() }.onMac("bookings") }
                    if api.can("billing") { MoreToolLink(title: "Grants & contracts", systemImage: "doc.text.magnifyingglass") { ContractsView() }.onMac("contracts") }
                    MoreToolLink(title: "Knowledge base", systemImage: "book") { KnowledgeView() }.onMac("knowledge")
                    MoreToolLink(title: "My agreements", subtitle: "Staff agreements to read and sign", systemImage: "signature") { AgreementsView() }.onMac("agreements")
                    MoreToolLink(title: "My training", subtitle: "Training to read and pass", systemImage: "graduationcap") { TrainingView() }.onMac("training")
                    MoreToolLink(title: "My credentials", subtitle: "Certifications and their expiry dates", systemImage: "rosette") { CredentialsView() }.onMac("credentials")
                    MoreToolLink(title: "Help and glossary", subtitle: "What the abbreviations and terms mean", systemImage: "questionmark.circle") { GlossaryView() }.onMac("glossary")
                    if let url = workflowURL("help.php#staff-guide") {
                        WebPageLink(url: url, page: $webPage) { webToolRow("User guide", subtitle: "The staff guide on the website, opened in the app", systemImage: "book.closed") }
                    }
                    if let url = workflowURL("privacy.php") {
                        WebPageLink(url: url, page: $webPage) { webToolRow("Privacy policy", subtitle: "Opened in the app", systemImage: "hand.raised") }
                    }
                    if api.aiEnabled { MoreToolLink(title: "AI tools", systemImage: "sparkles") { AIToolsView() }.onMac("aiTools") }
                    if api.aiHas("voice") && api.can("clients") {
                        Button { showingVoice = true } label: {
                            HStack {
                                Label("Voice assistant", systemImage: "mic.fill")
                                Spacer()
                                Image(systemName: "chevron.right").font(.caption).foregroundStyle(.tertiary)
                                    .accessibilityHidden(true)
                            }
                            .padding(12).frame(maxWidth: .infinity, alignment: .leading)
                            .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
                        }.buttonStyle(.plain)
                    }
                    // 4.49.0: the rest of the website's pages (invoice bookkeeping, period reports,
                    // libraries, downloads), for everyone, on a server that has them. The list
                    // shows only the pages this account may open.
                    if api.serverAtLeast(4, 49) {
                        MoreToolLink(title: PageRules.menuTitle, subtitle: PageRules.menuHint, systemImage: "doc.richtext") { WebsitePagesView() }.onMac("websitePages")
                    }
                    // 4.45.0: everything the website's administration pages change, for an account
                    // that `me` has said holds the Administration permission (never shown before then).
                    if api.showsAdministration {
                        MoreToolLink(title: "Administration", subtitle: AdminRules.entrySummary, systemImage: "gearshape.2") { AdminHomeView() }.onMac("administration")
                    }
                }
                .padding()
            }
            .navigationTitle(api.userName.isEmpty ? "Dashboard" : "Hi, \(api.userName.components(separatedBy: " ").first ?? "")")
            .valueDestination(for: Int.self) { id in ClientDetailView(clientId: id) }
            #if !os(macOS)
            // Opened from outside the screens: a tapped reminder, or the voice assistant's "open …".
            // (On the Mac each of these is a section of its own: MacMainView opens it there.)
            .pushedDestination(isPresented: Binding(get: { navigation.dashboardRoute != nil },
                                                        set: { if !$0 { navigation.dashboardRoute = nil } })) {
                if let route = navigation.dashboardRoute { route.screen }
            }
            #endif
            .toolbar {
                if api.aiHas("voice") && api.can("clients") {
                    Button { showingVoice = true } label: { Label("Voice assistant", systemImage: "mic.fill") }
                        .macHelp("Voice assistant")
                }
                if api.can("clients") {
                    SectionLink("search") { SearchView() } label: {
                        Label("Search", systemImage: "magnifyingglass")
                    }
                    .macHelp("Search")
                }
                SectionLink("alerts") { NotificationsView { unreadAlerts = $0 } } label: {
                    Label("Alerts", systemImage: (unreadAlerts ?? 0) > 0 ? "bell.badge" : "bell")
                }
                .accessibilityLabel("Alerts")
                .accessibilityValue(unreadAlerts.map { $0 == 0 ? "none new" : "\($0) new" } ?? "")
                .macHelp("Alerts")
                // Sign out is on the Account screen (with password, two-step sign-in and passkeys).
                SectionLink("account") { AccountView() } label: {
                    Label("Account", systemImage: "person.crop.circle")
                }
                .macHelp("Account settings")
            }
            // The Actions menu (4.45.0, MC9); Search, Alerts and Account settings are in Go.
            .macCommands(api.aiHas("voice") && api.can("clients") ? [MacCommand("Voice Assistant") { showingVoice = true }] : [])
            .sheet(isPresented: $showingVoice) { VoiceView() }
            .sheet(isPresented: $showingLogHours) { LogHoursView() }
            .sheet(item: $noteRequest, onDismiss: {
                let message = noteSavedMessage ?? "Case note not written yet. It stays under Notes to write."
                noteSavedMessage = nil
                Task { notesToWrite = await loadNotesToWrite(api); announceAfterDismiss(message) }
            }) { request in
                SessionNoteSheet(request: request) { message in noteSavedMessage = message }
            }
            .sheet(item: $webPage) { page in
                InAppWebView(url: page.url) { webPage = nil }.ignoresSafeArea()
            }
            .screenRefreshable { await load() }
            .task { await load() }
            .onAppear { Task { await loadAlertCount() }; openQuickAction() }
            // A Siri shortcut ("Log hours in…", "Open the voice assistant in…"): AppNavigation
            // has already checked the permission, so the sheet opens as the button would.
            .onValueChange(of: navigation.quickAction) { _ in openQuickAction() }
        }
    }

    /// A More tools row that opens a website page in the in-app browser.
    /// A dashboard row that opens another screen: one stop, its words, and a chevron.
    private func dashboardRow(_ text: String) -> some View {
        HStack {
            Text(text).font(.callout.weight(.medium)).multilineTextAlignment(.leading)
            Spacer()
            Image(systemName: "chevron.right").font(.caption).foregroundStyle(.tertiary)
                .accessibilityHidden(true)
        }
        .padding(12)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
        .contentShape(Rectangle())
    }

    /// A banner as the website's: its heading, then its sentence, the row opening the page
    /// (the website's "Open My …" link). One stop.
    private func bannerRow(_ heading: String, _ sentence: String) -> some View {
        HStack {
            VStack(alignment: .leading, spacing: 2) {
                Text(heading).font(.callout.weight(.semibold))
                Text(sentence).font(.callout)
            }
            .multilineTextAlignment(.leading)
            Spacer()
            Image(systemName: "chevron.right").font(.caption).foregroundStyle(.tertiary)
                .accessibilityHidden(true)
        }
        .padding(12)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
        .contentShape(Rectangle())
        .accessibilityElement(children: .combine)
    }

    /// The website's banners, in its order (4.36.0): credentials to renew, training to take,
    /// agreements to sign, each with index.php's heading and sentence and opening its page.
    /// Absent from an older server.
    @ViewBuilder private func bannerRows(_ d: DashboardData) -> some View {
        if let creds = d.credentialsDue, !creds.isEmpty {
            SectionLink("credentials") { CredentialsView() } label: {
                bannerRow(creds.count == 1 ? "A credential to renew" : "\(creds.count) credentials to renew", credentialsBannerText(creds))
            }
            .buttonStyle(.plain)
        }
        if let n = d.trainingNeeded, n > 0 {
            SectionLink("training") { TrainingView() } label: {
                bannerRow(n == 1 ? "Training to take" : "\(n) trainings to take", "Please read it and answer the questions.")
            }
            .buttonStyle(.plain)
        }
        if let n = d.agreementsNeeded, n > 0 {
            SectionLink("agreements") { AgreementsView() } label: {
                bannerRow(n == 1 ? "An agreement to sign" : "\(n) agreements to sign", n == 1 ? "Please read and sign it." : "Please read and sign them.")
            }
            .buttonStyle(.plain)
        }
    }

    /// The Today panel (4.36.0), as the website's: the server's heading and lines, each opening
    /// the screen it counts, with today's sessions as rows of their own under their line.
    @ViewBuilder private func todayPanel(_ d: DashboardData) -> some View {
        if let items = d.today {
            Text(d.todayHeading ?? "Today")
                .font(.headline)
                .accessibilityAddTraits(.isHeader)
            if items.isEmpty {
                Text("Nothing due today.").foregroundStyle(Color.secondaryText)
            }
            ForEach(items) { item in
                todayLink(item)
                ForEach(item.sessions) { session in
                    scheduleLink(session.text)
                        .padding(.leading, 16)
                }
            }
        }
    }

    @ViewBuilder private func todayLink(_ item: DashboardTodayItem) -> some View {
        switch item.kind {
        case "tasks_overdue":
            SectionLink("tasks") { TasksView(due: "overdue") } label: { dashboardRow(item.text) }.buttonStyle(.plain)
        case "tasks_today":
            SectionLink("tasks") { TasksView(due: "today") } label: { dashboardRow(item.text) }.buttonStyle(.plain)
        case "sessions":
            scheduleLink(item.text)
        case "messages":
            SectionLink("messages") { MessagesView() } label: { dashboardRow(item.text) }.buttonStyle(.plain)
        case "followups":
            SectionLink("deviceFollowups") { FollowupsView() } label: { dashboardRow(item.text) }.buttonStyle(.plain)
        case "portal_requests":
            SectionLink("portalRequests") { PortalRequestsView() } label: { dashboardRow(item.text) }.buttonStyle(.plain)
        default:
            Text(item.text).font(.callout.weight(.medium))
        }
    }

    /// A Today line that opens the Schedule. On the Mac the Schedule is its own section (with its
    /// own navigation stack), so the row goes there instead of pushing a second stack inside
    /// the Dashboard's (4.44.0).
    @ViewBuilder private func scheduleLink(_ text: String) -> some View {
        #if os(macOS)
        Button { MacActions.shared.request(.section(.schedule)) } label: { dashboardRow(text) }
            .buttonStyle(.plain)
        #else
        NavigationLink { ScheduleView() } label: { dashboardRow(text) }.buttonStyle(.plain)
        #endif
    }

    /// My tasks (4.36.0), after the tiles as on the website: the server's heading and lines,
    /// each opening the task list, then "Open the task list".
    @ViewBuilder private func myTasksPanel(_ d: DashboardData) -> some View {
        if let tasks = d.tasks, !tasks.items.isEmpty {
            Text(tasks.heading)
                .font(.headline)
                .padding(.top, 8)
                .accessibilityAddTraits(.isHeader)
            ForEach(tasks.items) { task in
                SectionLink("tasks") { TasksView() } label: { dashboardRow(task.line) }
                    .buttonStyle(.plain)
            }
            SectionLink("tasks") { TasksView() } label: { dashboardRow("Open the task list") }
                .buttonStyle(.plain)
        }
    }

    private func webToolRow(_ title: String, subtitle: String, systemImage: String) -> some View {
        HStack {
            Label {
                VStack(alignment: .leading, spacing: 2) {
                    Text(title)
                    Text(subtitle).font(.caption).foregroundStyle(Color.secondaryText)
                }
            } icon: { Image(systemName: systemImage) }
            Spacer()
            Image(systemName: "safari").font(.caption).foregroundStyle(.tertiary).accessibilityHidden(true)
        }
        .padding(12)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
        .accessibilityElement(children: .combine)
    }

    private func load() async {
        do {
            error = nil
            data = try await api.call("dashboard")
        } catch {
            self.error = error.localizedDescription
        }
        // Optional: an older server, or no access, leaves it out without a word.
        notesToWrite = await loadNotesToWrite(api)
        if api.can("referrals") {
            referralDeadlines = try? await api.call("referral_deadlines")
        }
        await loadAlertCount()
    }

    /// Unread alerts for the toolbar and More tools; left as it was when it cannot be read.
    private func loadAlertCount() async {
        if let r: AlertCount = try? await api.call("notifications", query: ["count_only": "1"]) { unreadAlerts = r.unread }
    }
}

/// A Dashboard link to a screen that is a sidebar section on the Mac (4.44.0). On the iPhone it
/// is the NavigationLink it always was. On the Mac it opens that section (`macSection` is its
/// MacSection storage key, such as "tasks"): pushed inside the Dashboard, a screen whose own
/// rows open on the stack's path would lose its place on Back (a path push pops a screen that
/// was pushed without one).
/// referral_deadlines in full (4.45.0), as the website's Dashboard panel: of the referrals
/// received in the last 90 days, how many were contacted on time or late, how many still wait
/// (and are overdue now), and how many were assessed on time or late. Absent counts read as 0.
struct ReferralDeadlinePanel: Decodable {
    let referrals: Int, contactedOnTime: Int, contactedLate: Int, waiting: Int, overdueNow: Int
    let assessedOnTime: Int, assessedLate: Int
    private enum CodingKeys: String, CodingKey { case referrals, contactedOnTime, contactedLate, waiting, overdueNow, assessedOnTime, assessedLate }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        func n(_ k: CodingKeys) -> Int { (try? c.decode(Int.self, forKey: k)) ?? Int((try? c.decode(String.self, forKey: k)) ?? "") ?? 0 }
        referrals = n(.referrals); contactedOnTime = n(.contactedOnTime); contactedLate = n(.contactedLate)
        waiting = n(.waiting); overdueNow = n(.overdueNow); assessedOnTime = n(.assessedOnTime); assessedLate = n(.assessedLate)
    }
    var worthShowing: Bool { referrals > 0 || overdueNow > 0 }
    var contactedLine: String { "\(referrals) referral\(referrals == 1 ? "" : "s"). Contacted on time: \(contactedOnTime), late: \(contactedLate)." }
    var waitingLine: String { "Waiting for contact: \(waiting), overdue now: \(overdueNow)." }
    var assessedLine: String { "Assessed on time: \(assessedOnTime), late: \(assessedLate)." }
}

struct SectionLink<Destination: View, Label: View>: View {
    private let macSection: String
    private let destination: () -> Destination
    private let label: Label
    init(_ macSection: String, @ViewBuilder destination: @escaping () -> Destination, @ViewBuilder label: () -> Label) {
        self.macSection = macSection
        self.destination = destination
        self.label = label()
    }
    var body: some View {
        #if os(macOS)
        if let section = MacSection(stored: macSection) {
            Button { MacActions.shared.request(.section(section)) } label: { label }
        } else {
            NavigationLink { destination() } label: { label }
        }
        #else
        NavigationLink { destination() } label: { label }
        #endif
    }
}

struct MoreToolLink<Destination: View>: View {
    let title: String
    /// A short line under the title, such as what an abbreviation stands for.
    var subtitle: String? = nil
    let systemImage: String
    @ViewBuilder let destination: () -> Destination
    /// 4.44.0: the sidebar section this tool is on the Mac (MacSection's storage key), opened
    /// there instead of being pushed inside the Dashboard. Set with `.onMac(_:)`.
    var macSection = ""
    func onMac(_ section: String) -> Self { var copy = self; copy.macSection = section; return copy }
    var body: some View {
        SectionLink(macSection) { destination() } label: {
            HStack {
                Label {
                    VStack(alignment: .leading, spacing: 2) {
                        Text(title)
                        if let subtitle {
                            Text(subtitle).font(.caption).foregroundStyle(Color.secondaryText)
                        }
                    }
                } icon: {
                    Image(systemName: systemImage)
                }
                Spacer()
                // Decorative: the row is already a link that opens a screen.
                Image(systemName: "chevron.right").font(.caption).foregroundStyle(.tertiary)
                    .accessibilityHidden(true)
            }
            .padding(12)
            .frame(maxWidth: .infinity, alignment: .leading)
            .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
        }
        .buttonStyle(.plain)
    }
}

struct StatTile: View {
    let number: String
    let label: String
    var body: some View {
        VStack(alignment: .leading, spacing: 4) {
            Text(number)
                .font(.title.bold().monospacedDigit())
                .foregroundStyle(.primary)
            Text(label)
                .font(.caption)
                .foregroundStyle(Color.secondaryText)
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .padding(14)
        .background(.tileFill, in: RoundedRectangle(cornerRadius: 12))
        .accessibilityElement(children: .combine)
    }
}

/// Entries kept on this phone because there was no signal, or because the server refused them:
/// the signed-in account's own only, each with what it says and what the server said, to retry,
/// copy (to enter it on the website) or discard.
struct OfflineEntriesView: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    /// Presented as a sheet (from the sync notice), so it needs its own Done button.
    var inSheet = false
    @State private var entries: [API.PendingCall] = []
    @State private var error: String?
    @State private var busy = false
    @State private var status: String?
    /// What the last copy said, shown under its button (4.45.0, IP12).
    @State private var copied: (id: UUID, message: String)?
    @State private var discarding: API.PendingCall?

    var body: some View {
        List {
            if let error { ErrorBanner(message: error).listRowSeparator(.hidden) }
            Section {
                Button { Task { await retry() } } label: {
                    Label(busy ? "Retrying…" : "Retry now", systemImage: "arrow.clockwise")
                        .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                }
                .disabled(busy || entries.isEmpty)
                // On the Mac a hint is spoken late or not at all, so what it does is in the name.
                .accessibilityLabel(Platform.isMac ? "Retry now: upload every entry listed here again" : "Retry now")
                .accessibilityValue(busy ? "Uploading" : "")
                .helpInLabel(Platform.isMac ? "" : "Tries again to upload every entry listed here.", label: Platform.isMac ? "Retry now: upload every entry listed here again" : "Retry now")
                if let status {
                    Text(status).foregroundStyle(Color.secondaryText)
                }
            } footer: {
                // 4.45.0 (IP10): the 30-day limit is said before it runs out, not only afterwards.
                Text(Platform.onDevice("Entries stay on this phone until the server accepts them. There is a 30-day limit: an entry that has waited that long is removed from this phone. Only your own entries are listed."))
                    .foregroundStyle(Color.secondaryText)
            }
            if entries.isEmpty && error == nil {
                Text(Platform.onDevice("No offline entries are waiting on this phone."))
            }
            ScopedForEach("offline-entry", entries) { entry in
                Section {
                    VStack(alignment: .leading, spacing: 4) {
                        Text(entry.kind + (entry.savedAt.map { Platform.onDevice(", kept on this phone ") + $0.formatted(date: .abbreviated, time: .shortened) } ?? ""))
                            .foregroundStyle(Color.secondaryText)
                        if let why = entry.lastError {
                            Label("Not accepted: \(why)", systemImage: "exclamationmark.triangle.fill")
                                .foregroundStyle(Color.alertRed)
                        } else {
                            Text("Waiting to upload")
                        }
                    }
                    .accessibilityElement(children: .combine)
                    // Not selectable: the system Copy would put the client record on the clipboard
                    // with no expiry and offer it to other devices. Copy text below is the way.
                    // Its buttons are also on the Actions rotor here, so they are reached from the
                    // text without flicking on (Discard still asks first).
                    Text(entry.readableText)
                        .fixedSize(horizontal: false, vertical: true)
                        .accessibilityActions {
                            Button("Copy text") { copy(entry) }
                            Button("Discard", role: .destructive) { discarding = entry }
                        }
                    Button { copy(entry) } label: {
                        Label("Copy text", systemImage: "doc.on.doc")
                            .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    .accessibilityLabel("Copy text of \(entry.label)")
                    if copied?.id == entry.id { CopiedNotice(text: copied?.message) }
                    Button(role: .destructive) { discarding = entry } label: {
                        Label("Discard", systemImage: "trash")
                            .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }.destructiveTint()
                    .accessibilityLabel("Discard \(entry.label)")
                } header: {
                    Text(entry.label)
                        .font(.headline)
                        .foregroundStyle(.primary)
                        .textCase(nil)
                        .accessibilityAddTraits(.isHeader)
                }
            }
        }
        .navigationTitle("Offline entries")
        .toolbar {
            if inSheet {
                ToolbarItem(placement: .confirmationAction) { Button("Done") { dismiss() } }
            }
        }
        .confirmationDialog("Discard this offline entry?",
                            isPresented: Binding(get: { discarding != nil }, set: { if !$0 { discarding = nil } }),
                            titleVisibility: .visible, presenting: discarding) { entry in
            Button("Discard “\(entry.label)”", role: .destructive) { discard(entry) }
            Button("Keep it", role: .cancel) {}
        } message: { entry in
            Text(Platform.onDevice("“\(entry.label)” has not reached the server. Discarding deletes it from this phone and it cannot be recovered. Copy the text first if you still need it."))
        }
        .task { load() }
        .onValueChange(of: api.pendingSync) { _ in refreshAfterSync() }
        .onValueChange(of: api.syncError) { _ in refreshAfterSync() }
    }

    /// The queue changed outside Retry now (an upload started by returning to the app): the list
    /// is reloaded, and a status said earlier is brought up to date instead of left stale.
    private func refreshAfterSync() {
        load()
        if status != nil && !busy { status = outcome() }
    }

    /// What the list holds after an upload.
    private func outcome() -> String {
        let refused = entries.filter { $0.lastError != nil }.count
        if entries.isEmpty {
            return "All offline entries uploaded."
        } else if refused > 0 {
            return Platform.onDevice("\(entries.count) still on this phone; the server did not accept \(refused). The reason is under each one.")
        } else {
            return Platform.onDevice("\(entries.count) still on this phone; they could not upload yet. Check your connection and try again.")
        }
    }

    private func load() {
        do {
            entries = try api.ownQueuedEntries()
            if error != nil { error = nil }
        } catch {
            entries = []
            showFormError(Platform.onDevice("Could not read the offline entries on this phone. They have not been discarded."), in: &self.error)
        }
    }

    private func retry() async {
        busy = true
        status = nil
        // Waits for an upload that is already running (returning to the app starts one), so
        // this reports how that went.
        await api.flushQueue()
        load()
        busy = false
        let message = outcome()
        status = message
        announce(message)
    }

    /// The copy stays on this phone (not Handoff) and is cleared from the clipboard after
    /// 10 minutes, or at sign-out: it is a client record.
    private func copy(_ entry: API.PendingCall) {
        api.copyProtected(entry.readableText)
        let message = "Copied “\(entry.label)”. The copy is cleared from the clipboard in 10 minutes."
        copied = (entry.id, message)   // shown under the button (4.45.0, IP12)
        announce(message)
    }

    private func discard(_ entry: API.PendingCall) {
        // An earlier upload status no longer applies (an emptied list was discarded, not uploaded).
        status = nil
        do {
            try api.discardQueued(entry.id)
            load()
            announce("Discarded “\(entry.label)”.")
        } catch {
            showFormError(Platform.onDevice("Could not discard “\(entry.label)”. It is still saved on this phone."), in: &self.error)
        }
    }
}

/// The website's help glossary, in the app: what the abbreviations and terms used on these
/// screens mean.
struct GlossaryView: View {
    private static let terms: [(term: String, meaning: String)] = [
        ("AAC — augmentative and alternative communication", "Ways to communicate besides speech, such as a device that speaks the words a person chooses."),
        ("AI — artificial intelligence", "Software that drafts or summarizes text. Staff review and edit every draft before it is saved or sent."),
        ("AT — assistive technology", "Tools or software that help a person perform an activity."),
        ("Authorization", "Approval for a service, often with an allowed number of hours or a spending limit."),
        ("BIRP note", "A note format in four parts: Behavior, Intervention, Response, Plan."),
        ("Caseload", "The clients assigned to a staff member."),
        ("CCTV — closed-circuit television magnifier", "A video magnifier: a camera that shows print or objects enlarged on a screen."),
        ("Consent", "A person's agreement to the activity described in a form."),
        ("Deliverable", "A specific item or result required by a contract."),
        ("IPE — individualized plan for employment", "A plan describing an employment goal and the services intended to help reach it."),
        ("NPS — Net Promoter Score", "A survey measure based on how likely people say they are to recommend a service."),
        ("OTP — one-time password", "A temporary sign-in code. You can paste it into the code field."),
        ("PAIP note", "A note format in four parts: Purpose, Assessment, Intervention, Plan."),
        ("PO — purchase order", "A funder's or agency's written order for a purchase; its number is recorded with an equipment request."),
        ("Passkey", "A sign-in method that uses your device to approve access instead of typing an account password."),
        ("Pre-ETS — pre-employment transition services", "Services that help students with disabilities prepare for work and further education."),
        ("ROI — release of information", "In consent records, permission to share the information described in the release."),
        ("RSA — Rehabilitation Services Administration", "The agency name used in the app's service categories and reporting."),
        ("SMART goal", "A goal that is specific, measurable, achievable, relevant, and time-bound."),
        ("SOAP note", "A note format in four parts: Subjective, Objective, Assessment, Plan."),
        ("Telepractice", "A session provided remotely, such as through a video call."),
        ("Unbilled hours", "Hours logged on a track that are not on an invoice yet. The Dashboard's dollar amount beside them also counts mileage and expenses not invoiced yet."),
        ("VR — vocational rehabilitation", "Services intended to help people with disabilities prepare for, find, or keep work."),
        ("VRC — vocational rehabilitation counselor", "A counselor who helps plan and coordinate vocational rehabilitation services."),
    ]

    var body: some View {
        List {
            Section {
                ForEach(Self.terms, id: \.term) { item in
                    VStack(alignment: .leading, spacing: 4) {
                        Text(item.term).font(.body.weight(.semibold))
                            .accessibilityAddTraits(.isHeader)
                        Text(item.meaning).foregroundStyle(Color.secondaryText).readingText()
                    }
                    .padding(.vertical, 2)
                }
            } header: {
                Text("Common terms").font(.headline).foregroundStyle(.primary).textCase(nil)
                    .accessibilityAddTraits(.isHeader)
            }
            Section {
                Link(destination: URL(string: "help.php", relativeTo: API.base)!.absoluteURL) {
                    Label(Platform.isMac ? "Help and glossary on the website (opens in your browser)" : "Help and glossary on the website",
                          systemImage: "safari")
                        .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                }
                .helpInLabel(Platform.isMac ? "" : "Opens the website in Safari: filling in forms, reading and navigation, and keeping your work.",
                             label: "Help and glossary on the website")
            }
        }
        .navigationTitle("Help and glossary")
    }
}

// Workflow navigation shares the same permission-filtered API as the website.
private struct WorkflowActionResponse: Decodable { let items: [WorkflowAction] }
private struct WorkflowAction: Decodable { let kind: String; let title: String; let due: String?; let url: String }
func workflowURL(_ path: String) -> URL? {
    guard let url = URL(string: path, relativeTo: API.base)?.absoluteURL,
          url.scheme == "https", url.host == API.base.host else { return nil }
    return url
}

/// A website page opened from a record link. It is shown inside the app, not in Safari: it stays
/// under the app lock and the app-switcher cover, closes with sign-out, is not kept in Safari's
/// history, and its website data is cleared whenever the account changes (RootView).
struct WebPage: Identifiable {
    let url: URL
    var id: String { url.absoluteString }
}

#if os(iOS)
struct InAppWebView: UIViewControllerRepresentable {
    let url: URL
    let onDone: @MainActor () -> Void

    func makeUIViewController(context: Context) -> SFSafariViewController {
        let page = SFSafariViewController(url: url)
        page.delegate = context.coordinator
        return page
    }

    func updateUIViewController(_ page: SFSafariViewController, context: Context) {}

    func makeCoordinator() -> Coordinator { Coordinator(onDone: onDone) }

    final class Coordinator: NSObject, SFSafariViewControllerDelegate {
        let onDone: @MainActor () -> Void
        init(onDone: @escaping @MainActor () -> Void) { self.onDone = onDone }
        /// Its Done button: the sheet that holds it closes too.
        func safariViewControllerDidFinish(_ controller: SFSafariViewController) {
            MainActor.assumeIsolated { onDone() }
        }
    }
}
#else
/// On the Mac (4.45.0) a record link's page is shown in a sheet of the app's own window
/// (MacWebSheet, Mac/MacWebView.swift), as the User guide is shown in the window: under the app
/// lock, the website's own pages only, with Back in the page, Reload, Open in your browser and
/// Done. Until 4.45.0 these links opened the default browser.
struct InAppWebView: View {
    let url: URL
    let onDone: @MainActor () -> Void
    @EnvironmentObject private var api: API
    var body: some View {
        MacWebSheet(url: url, userId: api.userId, onDone: onDone)
    }
}
#endif

/// A record link: opens the page in InAppWebView and is announced as a link.
struct WebPageLink<Content: View>: View {
    let url: URL
    @Binding var page: WebPage?
    @ViewBuilder let content: () -> Content
    var body: some View {
        Button { if !Platform.openInBrowserOnMac(url) { page = WebPage(url: url) } } label: { content() }
            .accessibilityRemoveTraits(.isButton)
            .accessibilityAddTraits(.isLink)
    }
}

/// As on the website: a date before today (the server's day) is past due.
private func isOverdue(_ due: String) -> Bool {
    String(due.prefix(10)) < APIDate.dayCentral(Date())
}

/// What an Action center row opens (4.44.0): the AI case briefing, or the Tasks screen from
/// the task row at `index` (each row its own value, so selecting one does not mark them all).
enum ActionCenterRoute: Hashable {
    case briefing
    case tasks(Int)
}

struct WorkflowActionsView: View {
    @EnvironmentObject var api: API
    @State private var items: [WorkflowAction] = []
    @State private var loaded = false
    @State private var error: String?
    @State private var webPage: WebPage?
    var body: some View {
        // 4.44.0: rows open only when asked on the Mac (OpeningList), so the list can be read.
        OpeningList(ActionCenterRoute.self) {
            if let error { ErrorBanner(message: error) }
            // Only where the briefing AI feature is on: otherwise every step would end in "turned off".
            if api.can("clients") && api.aiHas("briefing") { OpenRow(value: ActionCenterRoute.briefing) { Text("AI case briefing") } }
            if let url = workflowURL("workflows.php") {
                WebPageLink(url: url, page: $webPage) { Text("All workflow tools on the website") }
            }
            // 4.45.0: inside the app on the Mac too (a sheet of the window), no longer the browser.
            Text("Record links open the website inside the app, where you may need to sign in.")
                .font(.caption).foregroundStyle(Color.secondaryText)
            if !loaded && error == nil { ProgressView("Loading action items…") }
            if loaded && items.isEmpty { Text("No action items found.") }
            ForEach(items.enumerated().map { (id: "action-\($0.offset)", index: $0.offset, item: $0.element) }, id: \.id) { entry in
                let index = entry.index
                let item = entry.item
                if item.url.hasPrefix("tasks.php") {
                    // Tasks open in the app's own Tasks screen (add, edit and complete there).
                    OpenRow(value: ActionCenterRoute.tasks(index)) {
                        VStack(alignment: .leading) {
                            Text(item.title)
                            Text(item.kind + (item.due.map { " · " + formatDate($0) + (isOverdue($0) ? " (overdue)" : "") } ?? ""))
                                .font(.caption).foregroundStyle(Color.secondaryText)
                        }
                    }
                } else if let url = workflowURL(item.url) {
                    WebPageLink(url: url, page: $webPage) {
                        VStack(alignment: .leading) {
                            Text(item.title)
                            // Past due is said in words, as on the website.
                            Text(item.kind + (item.due.map { " · " + formatDate($0) + (isOverdue($0) ? " (overdue)" : "") } ?? ""))
                                .font(.caption).foregroundStyle(Color.secondaryText)
                        }
                    }
                }
            }
        }
        .routeDestination(for: ActionCenterRoute.self) { route in
            switch route {
            case .briefing: WorkflowBriefingView()
            case .tasks: TasksView()
            }
        }
        .navigationTitle("Action center")
        .task { await load() }
        .screenRefreshable { await load() }
        .sheet(item: $webPage) { page in
            InAppWebView(url: page.url) { webPage = nil }.ignoresSafeArea()
        }
    }
    private func load() async {
        do { error = nil; let r: WorkflowActionResponse = try await api.call("workflow_actions"); items = r.items; loaded = true }
        catch { showFormError(error.localizedDescription, in: &self.error) }
    }
}
private struct BriefSource: Decodable { let label: String; let url: String }
private struct BriefItem: Decodable { let text: String; let type: String; let sources: [String: BriefSource] }
private struct BriefResponse: Decodable {
    let items: [BriefItem]
    /// 4.45.0: how many records were left out of the briefing to fit (0 from an older server).
    let omitted: Int
    /// 4.49.0: the server's sentence when the briefing still says he or she after one more try.
    let warning: String?
    private enum CodingKeys: String, CodingKey { case items, omitted, warning }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        items = try c.decode([BriefItem].self, forKey: .items)
        omitted = (try? c.decode(Int.self, forKey: .omitted)) ?? 0
        warning = ((try? c.decodeIfPresent(String.self, forKey: .warning)) ?? nil)
            .map { $0.trimmingCharacters(in: .whitespacesAndNewlines) }.flatMap { $0.isEmpty ? nil : $0 }
    }
}
/// "3 older or lower-priority records were left out to fit, so the evidence is incomplete."
func briefingOmittedText(_ omitted: Int) -> String? {
    omitted > 0 ? "\(omitted) older or lower-priority record\(omitted == 1 ? " was" : "s were") left out to fit, so the evidence is incomplete." : nil
}
struct WorkflowBriefingView: View {
    @EnvironmentObject var api: API
    @State private var selected: Int?
    @State private var adapt = false
    @State private var busy = false
    @State private var error: String?
    @State private var items: [BriefItem] = []
    /// 4.45.0: records left out of the briefing, said with "Briefing ready" and shown above it.
    @State private var omitted = 0
    /// 4.49.0: the server's warning about the briefing's wording.
    @State private var briefWarning: String?
    @State private var webPage: WebPage?
    /// What the last copy said, shown under its button (4.45.0, IP12).
    @State private var copied: (what: String, message: String)?
    var body: some View {
        Form {
            if let error { ErrorBanner(message: error) }
            // A searchable list of every client the account may choose (closed ones too, as on
            // the website), not a menu of the first 200 names.
            NewRecordClientPicker(title: "Client", noneLabel: "Choose a client", includeClosed: true, selection: $selected)
                .disabled(busy)
            Toggle("Suggest homework adaptations", isOn: $adapt).disabled(busy)
            Button(busy ? "Drafting…" : "Generate briefing") { Task { await generate() } }
                .disabled(selected == nil || busy)
            Text("AI output is a draft. Verify each claim using the linked records. Nothing is saved or assigned by generating a briefing.")
                .font(.callout)
            if !items.isEmpty, let left = briefingOmittedText(omitted) {
                Label(left, systemImage: "exclamationmark.triangle").font(.callout.weight(.semibold))
            }
            // 4.49.0: the server's warning about the briefing's wording (said once with "Briefing ready").
            if !items.isEmpty, let briefWarning {
                Label(briefWarning, systemImage: "exclamationmark.triangle").font(.callout.weight(.semibold))
            }
            ForEach(items.enumerated().map { (id: "brief-\($0.offset)", index: $0.offset, item: $0.element) }, id: \.id) { entry in
                let index = entry.index
                let item = entry.item
                let kind = item.type == "fact" ? "Record summary" : "Proposed next step"
                HeadedSection(kind) {
                    // Not selectable: the system Copy would keep these client facts on the
                    // clipboard with no expiry and offer them to other devices.
                    Text(item.text)
                        .accessibilityAction(named: "Copy text") { copy(item.text, what: "\(kind.lowercased()) \(index + 1)") }
                    Button { copy(item.text, what: "\(kind.lowercased()) \(index + 1)") } label: {
                        Label("Copy text", systemImage: "doc.on.doc")
                    }
                    .accessibilityLabel("Copy text of \(kind.lowercased()) \(index + 1)")
                    if copied?.what == "\(kind.lowercased()) \(index + 1)" { CopiedNotice(text: copied?.message) }
                    ForEach(item.sources.keys.sorted().map { (id: "source-\(index)-\($0)", key: $0) }, id: \.id) { sourceKey in
                        let key = sourceKey.key
                        if let source = item.sources[key], let url = workflowURL(source.url) {
                            WebPageLink(url: url, page: $webPage) { Text(source.label) }
                        }
                    }
                }
            }
        }
        .macScrollingForm()
        .navigationTitle("AI case briefing")
        .onValueChange(of: selected) { _ in items = []; omitted = 0; briefWarning = nil }
        .sheet(item: $webPage) { page in
            InAppWebView(url: page.url) { webPage = nil }.ignoresSafeArea()
        }
    }
    private func generate() async {
        guard !busy, let selected else { return }
        busy = true; error = nil; items = []; omitted = 0; briefWarning = nil
        defer { busy = false }
        do {
            let r: BriefResponse = try await api.call("workflow_briefing", body: ["client_id": selected, "adapt": adapt])
            items = r.items; omitted = r.omitted; briefWarning = r.warning
            announce("Briefing ready. Verify its claims against the linked records." + (briefingOmittedText(r.omitted).map { " " + $0 } ?? "")
                     + CaseworkNotes.added(r.warning))
        } catch { showFormError(error.localizedDescription, in: &self.error) }
    }
    /// The copy stays on this phone (not Handoff) and is cleared from the clipboard after
    /// 10 minutes, or at sign-out: it is about a client.
    private func copy(_ text: String, what: String) {
        api.copyProtected(text)
        let message = "Copied the \(what). The copy is cleared from the clipboard in 10 minutes."
        copied = (what, message)   // shown under the button (4.45.0, IP12)
        announce(message)
    }
}

/// "Driver's license, expires in 10 days; CPR card, expired." (index.php's credentials banner sentence, 4.36.0).
func credentialsBannerText(_ list: [DashboardCredentialDue]) -> String {
    list.map { $0.name + ", " + $0.words }.joined(separator: "; ") + "."
}
