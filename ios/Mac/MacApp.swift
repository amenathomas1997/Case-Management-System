import SwiftUI
import AppKit

// 4.41.0: the Mac app's window, sidebar and menus. Every screen in it is the iPhone app's own
// (ios/Sources); only the layout around them is the Mac's.

/// The Mac app's one window and its menu commands.
struct MacScenes: Scene {
    @ObservedObject var api: API
    @ObservedObject var lock: AppLock
    @ObservedObject var navigation: AppNavigation

    var body: some Scene {
        // One window (Window, not WindowGroup): reopening it from the Dock or the Window menu
        // brings back the same one, and its size and place are remembered between launches.
        Window(appDisplayName, id: "main") {
            RootView()
                .foregroundStyle(.primary, Color.secondaryText)
                .headerProminence(.increased)
                .environmentObject(api)
                .environmentObject(lock)
                .environmentObject(navigation)
                .tint(.brand)
                .frame(minWidth: 900, minHeight: 600)
                // 4.42.0: while recording, the time with Pause or Resume and Stop in the menu bar.
                .onAppear { MacRecordingStatusItem.shared.attach(lock: lock) }
        }
        .defaultSize(width: 1180, height: 780)
        .commands { MacCommands(api: api, lock: lock, navigation: navigation) }
    }
}

/// Menu commands. Each one acts on what the window shows; none is offered while the app is
/// locked or signed out.
struct MacCommands: Commands {
    @ObservedObject var api: API
    @ObservedObject var lock: AppLock
    @ObservedObject var navigation: AppNavigation
    @ObservedObject var window = MacMainWindow.shared
    @ObservedObject var text = MacTextState.shared
    /// 4.44.0: Go › Back follows the front navigation stack; File › New the front screen's add
    /// button; the Recording menu the recorder's state.
    @ObservedObject var back = MacBack.shared
    @ObservedObject var newItem = MacNew.shared
    @ObservedObject var recorder = SessionRecorder.macShared

    /// Signed in, unlocked, not asking to sign in again, and not in a client's hands (a
    /// signature or in-person signing is up): no command is offered to a signer.
    private var ready: Bool {
        api.isSignedIn && lock.hasUnlocked && !lock.locked && !api.reauthRequired && !lock.handedOver
    }
    /// Going to another section also waits for an open sheet to close, so nothing in it is lost.
    private var canSwitch: Bool { ready && !window.sheetOpen }

    var body: some Commands {
        // No new windows: the app has one. File › New is the front screen's own add button
        // (New Client, New Session, New Booking), named for it, while one is on screen.
        CommandGroup(replacing: .newItem) {
            Button(newItem.front?.title ?? "New") { newItem.run() }
                .keyboardShortcut("n", modifiers: .command)
                .disabled(!canSwitch || !(newItem.front?.enabled ?? false))
        }
        CommandGroup(after: .appSettings) {
            Button("Sign Out…") { MacActions.shared.request(.signOut) }
                .disabled(!ready)
        }
        // Edit's own Find group is replaced. 4.44.0: Command-F is "Search": on Clients it puts
        // focus in the Clients search field; anywhere else it opens Search (and focuses its field).
        CommandGroup(replacing: .textEditing) {
            Button("Search") { MacActions.shared.request(.search) }
                .keyboardShortcut("f", modifiers: .command)
                .disabled(!canSwitch || !api.can("clients"))
            // The standard spelling and substitution items, sent to the text field being typed in.
            Menu("Spelling and Grammar") {
                Button("Show Spelling and Grammar") { MacTextCommand.send("showGuessPanel:") }
                    .keyboardShortcut(":", modifiers: .command)
                Button("Check Document Now") { MacTextCommand.send("checkSpelling:") }
                    .keyboardShortcut(";", modifiers: .command)
                Divider()
                // On/off items carry a checkmark (VoiceOver reads it) from the text being edited.
                Toggle("Check Spelling While Typing", isOn: text.binding(\.spellingWhileTyping, "toggleContinuousSpellChecking:"))
                    .disabled(!text.editing)
                Toggle("Check Grammar With Spelling", isOn: text.binding(\.grammar, "toggleGrammarChecking:"))
                    .disabled(!text.editing)
                Toggle("Correct Spelling Automatically", isOn: text.binding(\.autoCorrect, "toggleAutomaticSpellingCorrection:"))
                    .disabled(!text.editing)
            }
            Menu("Substitutions") {
                Button("Show Substitutions") { MacTextCommand.send("orderFrontSubstitutionsPanel:") }
                Divider()
                Toggle("Smart Quotes", isOn: text.binding(\.smartQuotes, "toggleAutomaticQuoteSubstitution:"))
                    .disabled(!text.editing)
                Toggle("Smart Dashes", isOn: text.binding(\.smartDashes, "toggleAutomaticDashSubstitution:"))
                    .disabled(!text.editing)
                Toggle("Text Replacement", isOn: text.binding(\.textReplacement, "toggleAutomaticTextReplacement:"))
                    .disabled(!text.editing)
            }
        }
        CommandGroup(replacing: .help) {
            Button("User Guide") { if let url = MacWebPage.userGuide.url { NSWorkspace.shared.open(url) } }
                .disabled(lock.locked || lock.handedOver)
            Button("Privacy Policy") { if let url = MacWebPage.privacyPolicy.url { NSWorkspace.shared.open(url) } }
                .disabled(lock.locked || lock.handedOver)
        }
        #if DEBUG
        CommandMenu("Debug") {
            // Debug builds only: locks at once (no account needed) to try the lock.
            Button("Lock Now") { lock.debugLockForTesting() }
                .keyboardShortcut("l", modifiers: [.command, .control])
        }
        #endif
        CommandMenu("Go") {
            // 4.44.0: back from a pushed screen (a client's record, a referral) to the one it
            // came from, as the toolbar's back button does.
            Button("Back") { MacBack.shared.back() }
                .keyboardShortcut("[", modifiers: .command)
                .disabled(!ready || !back.canGoBack)
            Button("Refresh") { MacRefresh.shared.run() }
                .keyboardShortcut("r", modifiers: .command)
                .disabled(!ready)
            Divider()
            Button("Dashboard") { MacActions.shared.request(.section(.dashboard)) }
                .keyboardShortcut("1", modifiers: .command).disabled(!canSwitch)
            Button("Clients") { MacActions.shared.request(.section(.clients)) }
                .keyboardShortcut("2", modifiers: .command).disabled(!canSwitch || !api.can("clients"))
            Button("Referrals") { MacActions.shared.request(.section(.referrals)) }
                .keyboardShortcut("3", modifiers: .command).disabled(!canSwitch || !api.can("referrals"))
            Button("Schedule") { MacActions.shared.request(.section(.schedule)) }
                .keyboardShortcut("4", modifiers: .command).disabled(!canSwitch || !api.can("schedule"))
            Button("Equipment") { MacActions.shared.request(.section(.equipment)) }
                .keyboardShortcut("5", modifiers: .command).disabled(!canSwitch || !api.can("equipment"))
            Button("Alerts") { MacActions.shared.request(.section(.alerts)) }.disabled(!canSwitch)
            Button("Account settings") { MacActions.shared.request(.section(.account)) }.disabled(!canSwitch)
        }
        // 4.44.0: while a session is being recorded, Pause or Resume and Stop from the keyboard
        // (as the menu bar item and the Dock offer them). Stop works while locked, as there.
        CommandMenu("Recording") {
            Button(MacRecordingControl.pauseOrResumeTitle) { MacRecordingControl.pauseOrResume(lock: lock) }
                .keyboardShortcut("p", modifiers: [.command, .shift])
                .disabled(!MacRecordingControl.canPauseOrResume(lock: lock))
            Button("Stop Recording") { MacRecordingControl.stop(lock: lock) }
                .disabled(!MacRecordingControl.isActive)
        }
    }
}

/// File › New (Command-N), 4.44.0: the add button of the screen in front (the most recently
/// shown one that has one), named for it. A screen offers it with `.macNewCommand`.
@MainActor final class MacNew: ObservableObject {
    static let shared = MacNew()
    struct Item { let id: UUID; let title: String; let enabled: Bool; let action: @MainActor () -> Void }
    @Published private(set) var items: [Item] = []
    var front: Item? { items.last }

    func set(_ item: Item) {
        if let i = items.firstIndex(where: { $0.id == item.id }) { items[i] = item } else { items.append(item) }
    }
    func remove(_ id: UUID) { items.removeAll { $0.id == id } }
    func run() { if let front, front.enabled { front.action() } }
}

struct MacNewCommand: ViewModifier {
    let title: String
    let enabled: Bool
    let action: @MainActor () -> Void
    @State private var id = UUID()
    func body(content: Content) -> some View {
        content
            .onAppear { MacNew.shared.set(.init(id: id, title: title, enabled: enabled, action: action)) }
            .onDisappear { MacNew.shared.remove(id) }
            .onChange(of: enabled) { MacNew.shared.set(.init(id: id, title: title, enabled: enabled, action: action)) }
    }
}

extension View {
    /// Offers File › New `title` (Command-N) while this screen is in front.
    func macNewCommand(_ title: String, enabled: Bool = true, action: @escaping @MainActor () -> Void) -> some View {
        modifier(MacNewCommand(title: title, enabled: enabled, action: action))
    }
}

/// Edit menu text commands, sent along the responder chain to the text being edited.
enum MacTextCommand {
    @MainActor static func send(_ selector: String) {
        NSApp.sendAction(Selector(selector), to: nil, from: nil)
    }
}

/// The text being edited (the key window's NSTextView, which every SwiftUI text field and editor
/// uses while typing): its spelling and substitution settings, for the Edit menu's checkmarks.
/// Read again when a menu opens and as the app handles events (published only when changed).
@MainActor final class MacTextState: ObservableObject {
    static let shared = MacTextState()
    struct Settings: Equatable {
        var spellingWhileTyping = false, grammar = false, autoCorrect = false
        var smartQuotes = false, smartDashes = false, textReplacement = false
    }
    @Published private(set) var editing = false
    @Published private(set) var settings = Settings()
    private var observers: [NSObjectProtocol] = []

    private init() {
        let center = NotificationCenter.default
        observers = [
            center.addObserver(forName: NSMenu.didBeginTrackingNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.refresh() }
            },
            center.addObserver(forName: NSApplication.didUpdateNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.refresh() }
            },
        ]
    }

    func refresh() {
        let view = NSApp.keyWindow?.firstResponder as? NSTextView
        var now = Settings()
        if let view {
            now.spellingWhileTyping = view.isContinuousSpellCheckingEnabled
            now.grammar = view.isGrammarCheckingEnabled
            now.autoCorrect = view.isAutomaticSpellingCorrectionEnabled
            now.smartQuotes = view.isAutomaticQuoteSubstitutionEnabled
            now.smartDashes = view.isAutomaticDashSubstitutionEnabled
            now.textReplacement = view.isAutomaticTextReplacementEnabled
        }
        if editing != (view != nil) { editing = view != nil }
        if settings != now { settings = now }
    }

    /// The checkmark shows the setting; choosing the item sends the standard toggle action.
    func binding(_ key: KeyPath<Settings, Bool>, _ selector: String) -> Binding<Bool> {
        Binding(get: { self.settings[keyPath: key] },
                set: { _ in MacTextCommand.send(selector); self.refresh() })
    }
}

/// What a menu command asks the window to do.
@MainActor final class MacActions: ObservableObject {
    static let shared = MacActions()
    enum Action: Hashable { case section(MacSection), search, signOut }
    @Published var pending: Action?
    /// 4.44.0: Command-F on Clients (focus its search field) and on Search (focus its field).
    @Published var findInClients = 0
    @Published var findInSearch = 0
    func request(_ action: Action) { pending = action }
}

/// Command-R: runs the refresh of the screen in front (the screens' own `.refreshable`, which
/// the iPhone runs with a pull down). The most recently shown screen that can refresh is the
/// one in front: a pushed screen or a sheet above the screen it came from.
@MainActor final class MacRefresh {
    static let shared = MacRefresh()
    private var actions: [(id: UUID, action: @MainActor () async -> Void)] = []
    private var running = false

    func add(_ id: UUID, _ action: @escaping @MainActor () async -> Void) {
        actions.removeAll { $0.id == id }
        actions.append((id, action))
    }
    func remove(_ id: UUID) { actions.removeAll { $0.id == id } }

    func run() {
        guard !running, let top = actions.last else { return }
        running = true
        Task { @MainActor in
            await top.action()
            running = false
        }
    }
}

struct MacRefreshable: ViewModifier {
    let action: @MainActor () async -> Void
    @State private var id = UUID()
    func body(content: Content) -> some View {
        content
            .onAppear { MacRefresh.shared.add(id, action) }
            .onDisappear { MacRefresh.shared.remove(id) }
    }
}



/// The sidebar's sections: the iPhone app's tabs, then its Dashboard's More tools, in the same
/// order and with the same names, then Search, Alerts and Account settings (the Dashboard's
/// toolbar on the iPhone).
enum MacSection: Hashable {
    case dashboard, clients, referrals, schedule, equipment
    case offlineEntries, actionCenter, tasks, alerts, portalRequests, intakeProgress
    case incomingAuthorizations, dataQuality, documentationAudit, invoices, atServices, compliance
    case documentationReview, deviceFollowups, messages, incidents, utilization, procurement
    case programs, accommodations, bookings, contracts, knowledge, agreements, training
    case credentials, glossary, aiTools, search, account
    /// Website pages: choosing one opens it in the browser and the sidebar stays where it was.
    case userGuide, privacyPolicy

    init(_ tab: AppNavigation.Tab) {
        switch tab {
        case .dashboard: self = .dashboard
        case .clients: self = .clients
        case .referrals: self = .referrals
        case .schedule: self = .schedule
        case .equipment: self = .equipment
        }
    }

    var tab: AppNavigation.Tab? {
        switch self {
        case .dashboard: return .dashboard
        case .clients: return .clients
        case .referrals: return .referrals
        case .schedule: return .schedule
        case .equipment: return .equipment
        default: return nil
        }
    }
}

/// The two website pages offered in the sidebar and the Help menu.
enum MacWebPage {
    case userGuide, privacyPolicy
    @MainActor var url: URL? {
        switch self {
        case .userGuide: return workflowURL("help.php#staff-guide")
        case .privacyPolicy: return workflowURL("privacy.php")
        }
    }
}

extension MacSection {
    /// Whether this person may open the section now: the sidebar's own conditions (MacSidebar).
    @MainActor func allowed(_ api: API) -> Bool {
        switch self {
        case .dashboard, .actionCenter, .tasks, .alerts, .knowledge, .agreements, .training, .credentials,
             .glossary, .account, .userGuide, .privacyPolicy: return true
        case .offlineEntries: return api.pendingSync > 0
        case .clients, .portalRequests, .intakeProgress, .compliance, .documentationReview, .deviceFollowups,
             .messages, .incidents, .accommodations, .search: return api.can("clients")
        case .incomingAuthorizations, .dataQuality, .documentationAudit: return api.can("clients") && api.serverAtLeast(4, 38)
        case .referrals: return api.can("referrals")
        case .schedule, .bookings: return api.can("schedule")
        case .equipment: return api.can("equipment")
        case .invoices, .contracts: return api.can("billing")
        case .atServices:
            return api.can("clients") || api.can("equipment") || api.can("schedule") || api.can("admin") || api.can("billing")
        case .utilization: return api.can("analytics")
        case .procurement: return api.can("procurement")
        case .programs: return api.can("programs")
        case .aiTools: return api.aiEnabled
        }
    }
}

/// The signed-in window: the sidebar on the left, the chosen section on the right.
struct MacMainView: View {
    @EnvironmentObject var api: API
    @EnvironmentObject var lock: AppLock
    @EnvironmentObject var navigation: AppNavigation
    @ObservedObject private var actions = MacActions.shared
    @SceneStorage("macSection") private var stored: String = "dashboard"
    @State private var selection: MacSection? = .dashboard
    @ObservedObject private var window = MacMainWindow.shared
    @State private var confirmingSignOut = false
    @State private var unreadAlerts: Int?

    var body: some View {
        NavigationSplitView {
            MacSidebar(selection: $selection, unreadAlerts: unreadAlerts)
                .navigationSplitViewColumnWidth(min: 220, ideal: 260, max: 360)
        } detail: {
            detail(selection ?? .dashboard)
                // A different section starts at its own first screen.
                .id(selection ?? .dashboard)
        }
        // While a client signs, a Mac sheet does not cover its window: the window under the
        // signing sheet is covered (an overlay, so the sheet stays open), hidden from VoiceOver,
        // and has no toolbar or title (AppLock.handOver), however large the window is made.
        .accessibilityHidden(lock.handedOver)
        .overlay {
            if lock.handedOver {
                Color(nsColor: .windowBackgroundColor).ignoresSafeArea()
            }
        }
        .toolbar(lock.handedOver || lock.locked ? .hidden : .automatic, for: .windowToolbar)
        .modifier(SignedInBehaviour())
        .onAppear {
            // The section open last time, if this person may still open it.
            let restored = MacSection(stored: stored).flatMap { $0.allowed(api) ? $0 : nil } ?? .dashboard
            selection = restored
            handle(actions.pending)
        }
        .onValueChange(of: selection) { section in
            if let section, section.webPage == nil { stored = section.storageKey }
            // The iPhone's tab follows, so AppNavigation's requests see where the person is.
            if let tab = section?.tab, navigation.tab != tab { navigation.tab = tab }
        }
        // A tapped reminder, or AppNavigation's other requests: the matching section opens
        // (never while a client is signing: SignedInBehaviour holds the request until then).
        // Every assignment counts, also one to the tab already set, so a reminder for that tab
        // still leaves a More-tools section.
        .onReceive(navigation.$tab.dropFirst()) { tab in
            guard !lock.handedOver else { return }
            if selection?.tab != tab { selection = MacSection(tab) }
        }
        // 4.44.0: a Dashboard screen asked for from outside (a reminder, the voice assistant)
        // is its own section here, so it is never pushed into the Dashboard's stack.
        .onReceive(navigation.$dashboardRoute.dropFirst()) { route in
            guard !lock.handedOver, let route else { return }
            navigation.dashboardRoute = nil
            let section = MacSection(route)
            if section.allowed(api) { selection = section }
        }
        // The website's version is checked again when the Mac wakes (the sidebar's update line).
        .onReceive(NSWorkspace.shared.notificationCenter.publisher(for: NSWorkspace.didWakeNotification)) { _ in
            Task { await api.refreshMe() }
        }
        .onValueChange(of: actions.pending) { handle($0) }
        .task { await loadAlertCount() }
        // Once a day the website's version is checked again (the sidebar's update line).
        .task {
            while !Task.isCancelled {
                try? await Task.sleep(nanoseconds: 24 * 3600 * 1_000_000_000)
                if !Task.isCancelled { await api.refreshMe() }
            }
        }
        // As Account settings' own Sign out (AccountView).
        .alert(Platform.onDevice(api.pendingSync > 0
                   ? "Sign out? \(api.pendingSync) offline entr\(api.pendingSync == 1 ? "y is" : "ies are") still waiting to sync and will stay on this phone."
                   : "Sign out of the app on this iPhone?"), isPresented: $confirmingSignOut) {
            Button("Sign out", role: .destructive) { api.signOut() }
            Button("Cancel", role: .cancel) {}
        } message: {
            // The same words as Account settings' Sign out (AccountView).
            Text(Platform.onDevice("Anything you have not saved is discarded. Entries already saved offline stay on this phone.")
                 + signOutRemoves(prepared: PreparedSignatures.all(owner: api.userId).count)
                 + recordingsRemoved(RecordingStore.countAll()))
        }
    }

    private func handle(_ action: MacActions.Action?) {
        guard let action else { return }
        actions.pending = nil
        // The menus are off in these cases; this also holds if a command slipped through.
        guard !lock.handedOver, !lock.locked else { return }
        switch action {
        case .section(let section):
            guard !window.sheetOpen, section.allowed(api) else { return }
            // 4.44.0: choosing the section already shown goes back to its first screen.
            if selection == section { MacBack.shared.toRoot() } else { selection = section }
        case .search:
            guard !window.sheetOpen, api.can("clients") else { return }
            // 4.44.0: on Clients, Command-F searches the list; on Search it returns to the field.
            switch selection {
            case .clients: MacBack.shared.toRoot(); actions.findInClients += 1
            case .search: MacBack.shared.toRoot(); actions.findInSearch += 1
            default: selection = .search
            }
        case .signOut: confirmingSignOut = true
        }
    }

    private func loadAlertCount() async {
        if let r: AlertCount = try? await api.call("notifications", query: ["count_only": "1"]) { unreadAlerts = r.unread }
    }

    /// The section's screen. The iPhone's tabs bring their own NavigationStack; the More tools
    /// are pushed on the iPhone, so here they get one of their own (4.44.0: a RoutedStack, so
    /// their lists open a row only when asked and Go › Back works in them).
    @ViewBuilder private func detail(_ section: MacSection) -> some View {
        switch section {
        case .dashboard: DashboardView()
        case .clients: ClientsView()
        case .referrals: ReferralsView()
        case .schedule: ScheduleView()
        case .equipment: EquipmentView()
        default: RoutedStack { stacked(section) }
        }
    }

    @ViewBuilder private func stacked(_ section: MacSection) -> some View {
        switch section {
        case .offlineEntries: OfflineEntriesView()
        case .actionCenter: WorkflowActionsView()
        case .tasks: TasksView()
        case .alerts: NotificationsView { unreadAlerts = $0 }
        case .portalRequests: PortalRequestsView()
        case .intakeProgress: PipelineView()
        case .incomingAuthorizations: AuthorizationsView()
        case .dataQuality: DataQualityView()
        case .documentationAudit: DocAuditView()
        case .invoices: InvoicesView()
        case .atServices: ATServicesView()
        case .compliance: ComplianceView()
        case .documentationReview: DocReviewView()
        case .deviceFollowups: FollowupsView()
        case .messages: MessagesView()
        case .incidents: IncidentsView()
        case .utilization: UtilizationView()
        case .procurement: ProcurementView()
        case .programs: ProgramsView()
        case .accommodations: AccommodationsView()
        case .bookings: BookingsView()
        case .contracts: ContractsView()
        case .knowledge: KnowledgeView()
        case .agreements: AgreementsView()
        case .training: TrainingView()
        case .credentials: CredentialsView()
        case .glossary: GlossaryView()
        case .aiTools: AIToolsView()
        case .search: SearchView()
        case .account: AccountView()
        case .userGuide: MacWebPageView(page: .userGuide, title: "User guide")
        case .privacyPolicy: MacWebPageView(page: .privacyPolicy, title: "Privacy policy")
        case .dashboard, .clients, .referrals, .schedule, .equipment: EmptyView()
        }
    }
}

extension MacSection {
    /// The section a Dashboard route (AppNavigation) is on the Mac.
    init(_ route: AppNavigation.DashboardRoute) {
        switch route {
        case .followups: self = .deviceFollowups
        case .messages: self = .messages
        case .tasks: self = .tasks
        case .docReview: self = .documentationReview
        }
    }

    var webPage: MacWebPage? {
        switch self {
        case .userGuide: return .userGuide
        case .privacyPolicy: return .privacyPolicy
        default: return nil
        }
    }

    /// Kept in the window's saved state, so the app reopens at the same section.
    var storageKey: String { String(describing: self) }

    init?(stored: String) {
        let all: [MacSection] = [.dashboard, .clients, .referrals, .schedule, .equipment, .offlineEntries, .actionCenter,
                                 .tasks, .alerts, .portalRequests, .intakeProgress, .incomingAuthorizations, .dataQuality,
                                 .documentationAudit, .invoices, .atServices, .compliance, .documentationReview,
                                 .deviceFollowups, .messages, .incidents, .utilization, .procurement, .programs,
                                 .accommodations, .bookings, .contracts, .knowledge, .agreements, .training,
                                 .credentials, .glossary, .aiTools, .search, .account]
        guard let found = all.first(where: { $0.storageKey == stored }) else { return nil }
        self = found
    }
}

/// The sidebar: the same sections, names and permissions as the iPhone app's tabs and its
/// Dashboard's More tools (DashboardView), with the update line at the foot.
struct MacSidebar: View {
    @EnvironmentObject var api: API
    @Binding var selection: MacSection?
    let unreadAlerts: Int?

    var body: some View {
        List(selection: $selection) {
            Section("Main") {
                row("Dashboard", "gauge.medium", .dashboard)
                if api.can("clients") { row("Clients", "person.2", .clients) }
                if api.can("referrals") { row("Referrals", "tray.and.arrow.down", .referrals) }
                if api.can("schedule") { row("Schedule", "calendar", .schedule) }
                if api.can("equipment") { row("Equipment", "shippingbox", .equipment) }
            }
            Section("More tools") {
                if api.pendingSync > 0 {
                    row("Offline entries (\(api.pendingSync))", "icloud.and.arrow.up", .offlineEntries)
                }
                row("Action center", "checklist", .actionCenter)
                row("Tasks", "checkmark.circle", .tasks)
                row(unreadAlerts.map { $0 > 0 ? "Alerts (\($0) new)" : "Alerts" } ?? "Alerts", "bell", .alerts)
                if api.can("clients") { row("Client portal requests", "tray.full", .portalRequests) }
                if api.can("clients") { row("Intake progress", "chart.bar.doc.horizontal", .intakeProgress) }
                if api.can("clients") && api.serverAtLeast(4, 38) {
                    row("Incoming authorizations", "envelope.open", .incomingAuthorizations)
                    row("Data quality", "checkmark.seal", .dataQuality)
                    row("Documentation audit", "doc.badge.ellipsis", .documentationAudit)
                }
                if api.can("billing") { row("Invoices", "doc.plaintext", .invoices) }
                if api.can("clients") || api.can("equipment") || api.can("schedule") || api.can("admin") || api.can("billing") {
                    row("AT services", "accessibility", .atServices)
                }
                if api.can("clients") { row("Compliance", "checklist", .compliance) }
                if api.can("clients") { row("Documentation review", "doc.text.magnifyingglass", .documentationReview) }
                if api.can("clients") { row("Device follow-ups", "arrow.triangle.2.circlepath", .deviceFollowups) }
                if api.can("clients") { row("Messages", "bubble.left.and.bubble.right", .messages) }
                if api.can("clients") { row("Incidents & safety", "exclamationmark.triangle", .incidents) }
                if api.can("analytics") { row("Staff utilization", "chart.bar.xaxis", .utilization) }
                if api.can("procurement") { row("Device procurement", "shippingbox.and.arrow.backward", .procurement) }
                if api.can("programs") { row("Pre-ETS programs", "person.3.sequence", .programs) }
                if api.can("clients") { row("Worksite accommodations", "building.2", .accommodations) }
                if api.can("schedule") { row("Interpreter / transport bookings", "hands.sparkles", .bookings) }
                if api.can("billing") { row("Grants & contracts", "doc.text.magnifyingglass", .contracts) }
                row("Knowledge base", "book", .knowledge)
                row("My agreements", "signature", .agreements)
                row("My training", "graduationcap", .training)
                row("My credentials", "rosette", .credentials)
                row("Help and glossary", "questionmark.circle", .glossary)
                if MacWebPage.userGuide.url != nil { webRow("User guide", "book.closed", .userGuide) }
                if MacWebPage.privacyPolicy.url != nil { webRow("Privacy policy", "hand.raised", .privacyPolicy) }
                if api.aiEnabled { row("AI tools", "sparkles", .aiTools) }
            }
            Section("You") {
                if api.can("clients") { row("Search", "magnifyingglass", .search) }
                row("Account settings", "person.crop.circle", .account)
            }
        }
        .listStyle(.sidebar)
        .navigationTitle(appDisplayName)
        .safeAreaInset(edge: .bottom) { MacUpdateLine() }
    }

    private func row(_ title: String, _ systemImage: String, _ section: MacSection) -> some View {
        Label(title, systemImage: systemImage).tag(section)
    }

    /// A website page: a row like the others; choosing it shows its Open button (Return), which
    /// opens the page in the default browser.
    private func webRow(_ title: String, _ systemImage: String, _ section: MacSection) -> some View {
        Label(title + " (opens in your browser)", systemImage: systemImage)
            .tag(section)
            .accessibilityAddTraits(.isLink)
    }
}

/// A website page chosen in the sidebar: Return (or the button) opens it in the browser.
struct MacWebPageView: View {
    let page: MacWebPage
    let title: String

    var body: some View {
        VStack(alignment: .leading, spacing: 16) {
            Text(title).font(.title2.bold()).accessibilityAddTraits(.isHeader)
            Text("The \(title.lowercased()) is a page of the website. It opens in your browser.")
            if let url = page.url {
                Button("Open the \(title.lowercased()) in your browser") { NSWorkspace.shared.open(url) }
                    .keyboardShortcut(.defaultAction)
            }
            Spacer()
        }
        .padding(24)
        .frame(maxWidth: .infinity, alignment: .leading)
        .navigationTitle(title)
    }
}

/// "A newer Mac app, <version>, is available." with Download, when the website (the `me`
/// reply's server_version, read at launch, on unlocking, when the Mac wakes and once a day) is a
/// newer major.minor release than this app. Shown, never announced.
struct MacUpdateLine: View {
    @EnvironmentObject var api: API

    static var downloadURL: URL? {
        let raw = (Bundle.main.object(forInfoDictionaryKey: "CMSMacDownloadURL") as? String ?? "")
            .trimmingCharacters(in: .whitespaces)
        guard !raw.isEmpty, let url = URL(string: raw), url.scheme == "https" else { return nil }
        return url
    }

    var body: some View {
        if let server = api.serverVersion, MacUpdate.isNewer(server, than: MacUpdate.appVersion) {
            VStack(alignment: .leading, spacing: 6) {
                Text("A newer Mac app, \(server), is available.")
                    .font(.callout)
                    .fixedSize(horizontal: false, vertical: true)
                if let url = Self.downloadURL {
                    Button("Download") { NSWorkspace.shared.open(url) }
                        .accessibilityLabel("Download the newer Mac app")
                }
            }
            .padding(10)
            .frame(maxWidth: .infinity, alignment: .leading)
            .background(.bar)
        }
    }
}

enum MacUpdate {
    static var appVersion: String {
        Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? ""
    }

    /// Whether `version` ("4.42.0", the `me` reply's server_version) is a later release than
    /// `current` ("4.41.0"). Only the first two numbers count: a website-only patch (4.41.1)
    /// never offers a Mac download.
    static func isNewer(_ version: String, than current: String) -> Bool {
        func parts(_ text: String) -> [Int] {
            Array(text.split(separator: ".").prefix(2).map { Int($0.prefix { $0.isNumber }) ?? 0 })
        }
        let a = parts(version), b = parts(current)
        guard !a.isEmpty, !b.isEmpty else { return false }
        for i in 0..<max(a.count, b.count) {
            let x = i < a.count ? a[i] : 0, y = i < b.count ? b[i] : 0
            if x != y { return x > y }
        }
        return false
    }
}
