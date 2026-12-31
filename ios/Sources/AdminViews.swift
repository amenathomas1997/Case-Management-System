import SwiftUI
import UniformTypeIdentifiers

// 4.45.0: Administration in the iPhone and Mac apps (the owner's decision: every setting the
// website's administration pages change can be changed here, software updates included).
//
// The server describes each page as blocks (AdminModel.swift reads them), so ONE screen,
// AdminSectionView, draws all of them: headings, text, links, tables as rows, and forms whose
// fields are drawn by their type. A step that changes who can sign in, or what the system runs,
// first asks "Confirm it is you" (AdminProofSheet). Software update has a screen of its own
// (AdminUpdateView.swift).
//
// What is kept: nothing. What the server answered, what is typed, a secret, the proof's password
// and codes live in these screens' memory only: no draft, no offline copy, no setting, no
// keychain item, no log, no pasteboard, no state restoration. The server's answer is dropped
// when the app locks and read again after the unlock; what was typed stays in memory under the
// lock, so nothing typed is lost.

// MARK: - Routes

/// What an Administration row opens.
enum AdminRoute: Hashable {
    /// A section, with the page's own query (which user, which template) and the heading to go to.
    case section(id: String, query: [String: String], anchor: String?)
    /// A step done on the website: its name, why, and the page (nil: not offered at all).
    case website(title: String, reason: String, url: String?)
    /// 4.49.0: a website page (page_read / page_save), with its own query, the heading to go
    /// to, the one part of it asked for, and the answer already read for it (PageHandOff).
    case page(id: String, query: [String: String], anchor: String?, part: String?, handOff: UUID?)
    /// 4.49.0: the app's own screen for a client or a track that a website page links to.
    case client(Int)
    case track(Int)

    static func link(_ link: AdminLink) -> AdminRoute? {
        link.section.map { .section(id: $0, query: link.query, anchor: link.anchor) }
    }
}

/// The screen of a route. Software update has its own; every other section is the generic one.
struct AdminRouteScreen: View {
    let route: AdminRoute
    var body: some View {
        switch route {
        case .section(let id, let query, let anchor):
            if id == "update" { AdminUpdateView() } else { AdminSectionView(section: id, query: query, anchor: anchor) }
        case .website(let title, let reason, let url):
            AdminWebsiteStepView(title: title, reason: reason, url: url)
        // 4.49.0: a website page is drawn by the same screen, asked for as a page.
        case .page(let id, let query, let anchor, let part, let handOff):
            AdminSectionView(section: id, query: query, anchor: anchor, family: .page, part: part, handOff: handOff)
        case .client(let id):
            ClientDetailView(clientId: id)
        case .track(let id):
            WebsiteTrackScreen(trackId: id)
        }
    }
}

/// A link to another section, inside a section's screen. On the Mac it opens through the
/// stack's router (the destination is registered once, on the Administration list); on the
/// iPhone it is the closure link every pushed screen uses.
private struct AdminOpenLink<Label: View>: View {
    let route: AdminRoute
    @ViewBuilder let label: () -> Label
    /// 4.49.0: this screen was opened through a website page, in a stack that is not
    /// Administration's own: on the Mac the link opens through the route every stack has.
    @Environment(\.adminViaPages) private var viaPages
    var body: some View {
        #if os(macOS)
        if viaPages { OpenButton(value: WebsiteRoute(route: route)) { label() } } else { OpenButton(value: route) { label() } }
        #else
        NavigationLink { AdminRouteScreen(route: route).environment(\.adminViaPages, viaPages) } label: { label() }
        #endif
    }
}

/// Opening a website page an administration screen names: the website's own https page inside
/// the app (the in-app browser on the iPhone, the in-window page on the Mac); anything else in
/// the system's browser; a link that is neither is refused in words.
@MainActor enum AdminWeb {
    /// The page to show inside the app, or the reason it cannot be opened; neither when the
    /// system's browser took it.
    static func open(_ raw: String, with openURL: OpenURLAction) -> (page: WebPage?, problem: String?) {
        let text = raw.trimmingCharacters(in: .whitespacesAndNewlines)
        guard let kind = AdminRules.linkKind(text, apiBase: API.base.absoluteString), let url = URL(string: text) else {
            return (nil, AdminRules.linkRefused)
        }
        switch kind {
        case .inApp: return (WebPage(url: url), nil)
        case .browser, .other:
            openURL(url)
            return (nil, nil)
        }
    }
}

// MARK: - The list of sections

struct AdminHomeView: View {
    @EnvironmentObject var api: API
    @EnvironmentObject var lock: AppLock
    @State private var home: AdminHome?
    @State private var loading = false
    @State private var error: String?
    /// An install this device started and has not said the end of.
    @State private var started = false
    /// Round 2 (WI2-5): the row VoiceOver is on and the rows on screen, to put the person back
    /// after a lock (the rows are taken away under the lock and built again after it).
    @AccessibilityFocusState private var spokenRow: String?
    @State private var place = AdminPlace()
    @State private var restored = 0

    var body: some View {
        ScrollViewReader { proxy in list.onValueChange(of: restored) { _ in putBack(proxy) } }
            .onValueChange(of: spokenRow) { place.spoken($0) }
    }

    /// The rows' ids from the top, as the list gives them (ScopedForEach).
    private var rowOrder: [String] {
        guard let home else { return [] }
        return home.groups.flatMap { group in group.sections.map { "section-\(group.title)-\($0.id)" } }
            + home.websiteOnly.indices.map { "website-\($0)" }
    }

    /// After an unlock, once the sections are listed again: the list is scrolled to the row the
    /// person was on and VoiceOver is put back on it. Nothing is said: VoiceOver reads the row
    /// it lands on. A row that is no longer listed is left alone.
    private func putBack(_ proxy: ScrollViewProxy) {
        guard let was = place.takeLocked() else { return }
        let rows = Set(rowOrder)
        guard let row = [was.spoken, was.top].compactMap({ $0 }).first(where: { rows.contains($0) }) else { return }
        DispatchQueue.main.async { proxy.scrollTo(row, anchor: .center) }
        guard let spoken = was.spoken, rows.contains(spoken) else { return }
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 450_000_000)
            spokenRow = spoken
        }
    }

    private var list: some View {
        // On the Mac a section opens on Return, a double-click or VO-Space, not when arrowed onto.
        OpeningList(AdminRoute.self) {
            if !api.showsAdministration {
                Text(AdminRules.noPermission)
            } else {
                if let error {
                    ErrorBanner(message: error).listRowSeparator(.hidden)
                    Button { Task { await load() } } label: {
                        Text("Try again").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                }
                Text(AdminRules.homeIntro)
                if let home {
                    ScopedForEach("group", home.groups) { group in
                        HeadedSection(group.title.isEmpty ? "Other" : group.title) {
                            ScopedForEach("section-\(group.title)", group.sections) { section in
                                sectionRow(section).adminPlaced("section-\(group.title)-\(section.id)")
                            }
                        }
                    }
                    if !home.websiteOnly.isEmpty {
                        HeadedSection(AdminRules.websiteGroup) {
                            ScopedIndexedForEach("website", home.websiteOnly) { index, step in
                                OpenRow(value: AdminRoute.website(title: step.title, reason: step.reason, url: step.url)) {
                                    VStack(alignment: .leading, spacing: 3) {
                                        Text(step.title).font(.body.weight(.semibold))
                                        Text(step.reason).font(.callout)
                                    }
                                }
                                .adminPlaced("website-\(index)")
                            }
                        }
                    }
                } else if loading || error == nil {
                    ProgressView("Reading the administration sections…")
                }
            }
        }
        .environment(\.adminPlacing, AdminPlacing(place: place, spoken: $spokenRow))
        .routeDestination(for: AdminRoute.self) { AdminRouteScreen(route: $0) }
        .navigationTitle("Administration")
        .screenRefreshable { await load() }
        .task { await load() }
        // Back from Software update: its note is gone once the result was read there.
        .onAppear { started = api.adminUpdateStarted != nil }
        // The server's answer does not stay under the lock; it is read again after the unlock,
        // and the person is then put back on the row they were on (round 2, WI2-5).
        .onValueChange(of: lock.locked) { locked in
            if locked {
                // Where the person is, noted before the rows go.
                place.lock(order: rowOrder)
                home = nil
            } else {
                Task {
                    await load()
                    if home != nil { restored += 1 }
                }
            }
        }
    }

    @ViewBuilder private func sectionRow(_ section: AdminSection) -> some View {
        let note = section.id == "update" && started
            ? Platform.onDevice("An install was started from this phone: open this to hear what happened") : nil
        OpenRow(value: AdminRoute.section(id: section.id, query: [:], anchor: nil)) {
            VStack(alignment: .leading, spacing: 3) {
                Text(section.title).font(.body.weight(.semibold))
                if !section.summary.isEmpty { Text(section.summary).font(.callout) }
                if let note { Text(note).font(.callout.weight(.semibold)) }
            }
        }
    }

    private func load() async {
        guard api.showsAdministration, !loading, !lock.locked else { return }
        loading = true
        let answer = await api.admin("admin_sections")
        loading = false
        started = api.adminUpdateStarted != nil
        guard !lock.locked else { return }
        if answer.ok {
            error = nil
            home = parseAdminSections(answer.reply)
        } else {
            showFormError(answer.message, in: &error)
            // The permission may have been taken away: `me` is read again, so the entry goes if it was.
            if answer.status == 403 { await api.refreshMe() }
        }
    }
}

/// A step that needs the browser (the installer, QuickBooks' own sign-in, a file to download):
/// why, and the website page when there is one.
struct AdminWebsiteStepView: View {
    let title: String
    let reason: String
    let url: String?
    @Environment(\.openURL) private var openURL
    @State private var webPage: WebPage?
    @State private var error: String?

    var body: some View {
        ErrorFocusForm(inNavigationStack: true, error: error) {
            Section {
                Text(reason.isEmpty ? AdminRules.websiteStep : reason)
                if let url {
                    Button {
                        let result = AdminWeb.open(url, with: openURL)
                        if let problem = result.problem { showFormError(problem, in: &error) } else { webPage = result.page }
                    } label: {
                        Text(AdminRules.openWebsite).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    .accessibilityLabel("\(AdminRules.openWebsite): \(title)")
                    .accessibilityRemoveTraits(.isButton)
                    .accessibilityAddTraits(.isLink)
                } else {
                    Text("This is not offered in the app.")
                }
            } header: {
                Text(title).font(.headline).foregroundStyle(.primary).textCase(nil).accessibilityAddTraits(.isHeader)
            }
        }
        .navigationTitle(title)
        .navigationBarTitleDisplayMode(.inline)
        .sheet(item: $webPage) { page in
            InAppWebView(url: page.url) { webPage = nil }.ignoresSafeArea()
        }
    }
}

// MARK: - One section: its model

/// A button pressed, waiting for its confirmation.
struct AdminPress: Identifiable {
    let id = UUID()
    let form: AdminForm
    let action: AdminAction
}

/// A step done on the website: its name, why, and the page to open.
struct AdminWebsiteStep: Identifiable {
    let id = UUID()
    let title: String
    let reason: String
    let url: String?
}

/// Where VoiceOver goes once a page is shown: the notice at the top, or a group's heading.
struct AdminFocus: Equatable {
    let serial: Int
    let group: String?
}

/// One section's screen, in memory only (see the note at the top of this file).
@MainActor final class AdminSectionModel: ObservableObject {
    private(set) var section: String
    private(set) var query: [String: String]
    private var anchor: String?
    /// 4.49.0: an administration section, or one of the website's other pages (the same screen,
    /// asked for and sent with the page actions).
    private(set) var family: AdminFamily
    /// 4.49.0: the one part of the page this screen was opened for (a heading's anchor).
    private var part: String?
    /// 4.49.0: the answer the screen that opened this one already read for it (taken once).
    private var handOff: UUID?
    /// 4.49.0: the screen's opener: a file a page answers with is offered through it, and a
    /// page a link leads to is pushed through it.
    weak var pages: WebsitePages?

    @Published private(set) var page: AdminPage?
    @Published private(set) var groups: [AdminGroup] = []
    /// The spoken names of buttons whose label is used more than once on the page, by line id
    /// (AdminLayout.spokenActionNames).
    private(set) var actionNames: [String: String] = [:]
    /// Raised once the section has been read again after an unlock: the screen puts the person
    /// back on the row they were on (round 1: WI5, W11).
    @Published private(set) var restored = 0
    @Published private(set) var loading = false
    /// The one error summary, and the form it belongs to (nil: the page's own, at the top).
    @Published var error: String?
    @Published private(set) var errorForm: String?
    /// The server's error for a field, by the field's key.
    @Published private(set) var fieldErrors: [String: String] = [:]
    /// A save's confirmation or a notice of the page's, and the heading it is said with (nil: at the top).
    @Published private(set) var notice: String?
    @Published private(set) var noticeGroup: String?
    /// What the person typed or chose, by field key. Memory only.
    @Published private(set) var entered: [String: AdminEntry] = [:]
    /// The button being sent: its form's id and its label.
    @Published private(set) var busy: String?
    @Published var confirming: AdminPress?
    @Published var proofRequest: AdminProofRequest?
    @Published var website: AdminWebsiteStep?
    @Published var webPage: WebPage?
    /// No answer came to a save: reading the section again is offered.
    @Published private(set) var offersReread = false
    @Published var askingReread = false
    @Published private(set) var focus: AdminFocus?
    /// The permission was taken away: nothing more can be pressed here.
    @Published private(set) var closed = false
    @Published var pickingFile = false
    /// A section the server pointed to instead of the one asked for (offered, never followed by itself).
    @Published private(set) var offered: AdminNext?
    /// 4.49.0: the link whose page is being asked for (its row's id).
    @Published private(set) var following: String?
    /// 4.49.0: the page this screen was opened for answered with a file (its name): there is
    /// no page to draw, and the file is not asked for again unless the person asks.
    @Published private(set) var fileOnly: String?
    /// 4.49.0: "Confirm it is you" was asked to see the administrator parts, not to send a form.
    private var partsProof = false
    /// 4.49.0: the read after that proof is on its way. A page that holds more for an
    /// administrator as a file (a client's file) answers it with the file: the few words that
    /// asked for the proof then go, and the screen is the one of a page that was only a file.
    private var partsRead = false
    /// 4.49.0: the last read was answered with a file (or one that could not be kept), not a page.
    private var fileAnswered = false
    /// 4.49.0: the title of the page a file took the place of.
    private var titleKept = ""

    private var proof: AdminProof?
    private var proofAt = Date()
    /// The password step was accepted in the proof sheet: its code can still be entered until then.
    private var codeWaitingUntil: Date?
    private var pending: AdminPendingSave?
    private var proofAnswered = true
    private var typed: [String: TypedEntries] = [:]
    private var forms: [String: AdminForm] = [:]
    private var lastEditedForm: String?
    private var fileTarget: (field: AdminField, form: String)?
    private var focusSerial = 0
    private var shown = false
    private var locked = false
    /// The answer was dropped because the app locked: read again on unlock.
    private var dropped = false

    init(section: String, query: [String: String], anchor: String?, family: AdminFamily = .admin, part: String? = nil, handOff: UUID? = nil) {
        self.section = section
        self.query = query
        self.anchor = anchor
        self.family = family
        self.part = part
        self.handOff = handOff
    }

    /// The screen's identity: another section or query read in place is another form (nothing a
    /// box of the page before held, or where it was scrolled to, is carried over).
    var identity: String { section + "?" + query.sorted { $0.key < $1.key }.map { "\($0.key)=\($0.value)" }.joined(separator: "&") }

    var hasEdits: Bool { !entered.isEmpty }
    var title: String { page?.title ?? titleKept }
    func form(_ id: String) -> AdminForm? { forms[id] }
    func busyKey(_ form: AdminForm, _ action: AdminAction) -> String { form.id + "/" + action.label }
    var idle: Bool { busy == nil && !loading && !closed && following == nil }
    /// 4.49.0: whether the page on screen has more for an administrator who confirms it is them.
    var offersAdminParts: Bool { family == .page && page?.adminParts == true }
    /// 4.49.0: the screen a server's "go here instead" opens.
    func route(for next: AdminNext) -> AdminRoute {
        family == .page && !next.toAdmin ? .page(id: next.section, query: next.query, anchor: next.anchor, part: nil, handOff: nil)
            : .section(id: next.section, query: next.query, anchor: next.anchor)
    }

    /// The date and time boxes of one form: text one of them could not read stops only that form's buttons.
    func entries(_ formId: String) -> TypedEntries {
        if let e = typed[formId] { return e }
        let e = TypedEntries()
        typed[formId] = e
        return e
    }

    private func note(_ p: AdminProof?) {
        guard let p else { return }
        proof = p
        proofAt = Date()
        if p.proved || !p.codeWaiting { codeWaitingUntil = nil }
    }

    func set(_ entry: AdminEntry?, for field: AdminField, form: String) {
        entered = AdminRules.setting(entry, for: field, in: entered)
        lastEditedForm = form
    }

    // MARK: Reading

    /// The screen came into view: read the first time; read again quietly on coming back to it
    /// (a screen opened from it may have changed what it lists), unless something is typed here.
    func appeared(_ api: API) async {
        if !shown {
            shown = true
            await load(api)
        } else if page != nil, !hasEdits, idle, proofRequest == nil, !locked {
            await load(api, quiet: true)
        }
    }

    func refresh(_ api: API) async {
        guard idle, !locked else { return }
        await load(api)
    }

    /// Reads the section. `keepNotice`: a save's confirmation stays. `anchor`: the heading to
    /// move to. `quiet`: nothing is said or moved (coming back to the screen). `afterFilter`:
    /// a filter's button asked for it: the result is told once (round 2, WI2-6).
    /// 4.49.0: `fileRevertsTo`: where the screen was before a filter asked for this read; a
    /// file answer puts it back (a file never replaces the page on screen). `landOnTop`: nothing
    /// is said by the app (a save answered with an empty message): VoiceOver is put on the
    /// page's first heading, which is the page's own words.
    func load(_ api: API, keepNotice: Bool = false, anchor: String? = nil, quiet: Bool = false, afterFilter: Bool = false,
              fileRevertsTo was: (section: String, query: [String: String])? = nil, landOnTop: Bool = false) async {
        guard !loading else { return }
        loading = true
        fileAnswered = false
        let asked = (section, query)
        let answer: AdminAnswer
        if let id = handOff, let held = PageHandOff.take(id) {
            // Read a moment ago by the screen that opened this one: not asked for twice.
            answer = held
        } else if family == .admin {
            answer = await api.admin("admin_section", body: AdminRules.readBody(section: section, query: query))
        } else {
            answer = await api.admin("page_read", body: PageRules.readBody(page: section, query: query, part: part), wait: PageRules.wait)
        }
        handOff = nil
        loading = false
        guard asked == (section, query) else { return }
        if answer.file != nil || answer.fileLost {
            // The page on screen is still the one it was.
            fileAnswered = true
            if let was { (section, query) = (was.section, was.query) }
            if let file = answer.file { took(file) } else { fail(nil, answer.message) }
            return
        }
        if answer.ok {
            if !quiet, errorForm == nil { error = nil }
            offered = nil
            fileOnly = nil
            show(parseAdminPage(answer.reply, fallbackSection: section, fallbackQuery: query),
                 anchor: anchor ?? self.anchor, keepNotice: keepNotice, quiet: quiet, afterFilter: afterFilter, landOnTop: landOnTop)
            self.anchor = nil
        } else {
            note(answer.proof)
            if quiet, page != nil { return }      // what is shown stays; the next press says what is wrong
            offered = parseAdminNext(answer.reply["next"])
            // 4.49.0: a page only the website can show: its address is offered, as for a step.
            if family == .page, AdminJSON.bool(answer.reply, "website_only") {
                website = AdminWebsiteStep(title: title.isEmpty ? PageRules.menuTitle : title,
                                           reason: answer.message.isEmpty ? AdminRules.websiteStep : answer.message,
                                           url: AdminJSON.str(answer.reply, "url"))
            }
            fail(nil, answer.message)
            // The permission may have been taken away: `me` is read again, so the entry goes if it was.
            if answer.status == 403 {
                leave()
                await api.refreshMe()
            }
        }
    }

    /// 4.49.0: a file arrived: it is offered as a downloaded document is, and said once
    /// (WebsitePages.offer). The page on screen stays as it is.
    private func took(_ file: AdminFileAnswer) {
        guard let pages else {
            PageFileResult(kept: file).discard()
            return
        }
        if partsRead, let shownPage = page {
            // 4.49.0: asked for after "Confirm it is you": the page was only the words that
            // asked for the proof, and the file is what it is. They are not left on screen
            // with their button: the screen offers the file again instead (fileOnly).
            titleKept = shownPage.title
            page = nil
            groups = []
            actionNames = [:]
            forms = [:]
            entered = [:]
        }
        if page == nil { fileOnly = file.name }
        error = nil
        errorForm = nil
        notice = PageRules.downloaded(file.name)
        noticeGroup = nil
        pages.offer(file)
    }

    private func show(_ drawn: AdminPage, anchor: String?, keepNotice: Bool, quiet: Bool = false, afterFilter: Bool = false, landOnTop: Bool = false) {
        // 4.49.0: a screen opened for one part of a page keeps showing that part.
        let p = family == .page ? PageRules.part(drawn, anchor: part) : drawn
        note(p.proof)
        // Under the lock nothing the server answered is held: it is read again after the unlock.
        if locked {
            dropped = true
            return
        }
        page = p
        groups = AdminLayout.groups(p)
        actionNames = AdminLayout.spokenActionNames(groups)
        forms = Dictionary(p.forms.map { ($0.id, $0) }, uniquingKeysWith: { first, _ in first })
        typed = typed.filter { forms[$0.key] != nil }
        entered = AdminRules.kept(entered, on: p)
        if quiet { return }
        let target = AdminLayout.group(groups, anchor: anchor)
        if !keepNotice {
            let said = p.messages.filter { $0.type != "error" }.map(\.text).joined(separator: " ")
            notice = said.isEmpty ? nil : said
        }
        noticeGroup = notice == nil ? nil : target?.id
        let problems = p.messages.filter { $0.type == "error" }.map(\.text).joined(separator: " ")
        if !problems.isEmpty {
            fail(nil, problems)
        } else if notice != nil || target != nil {
            // The confirmation is read once, where the person now is: with the heading the save
            // pointed to, or as the notice at the top.
            focusSerial += 1
            focus = AdminFocus(serial: focusSerial, group: target?.id)
        } else if afterFilter {
            // A filter built the screen again and the server sent no message of its own: the
            // result is told once, by the heading that holds the count, which takes VoiceOver,
            // or in one sentence where the list has no heading (AdminLayout.filterLanding).
            switch AdminLayout.filterLanding(groups) {
            case .heading(let group):
                focusSerial += 1
                focus = AdminFocus(serial: focusSerial, group: group)
            case .say(let sentence):
                // 4.49.0: on a website page the sentence says "page".
                let words = family.said(sentence)
                A11y.announce(words, queued: true)
            }
        } else if landOnTop, let first = groups.first(where: { $0.heading != nil }) {
            focusSerial += 1
            focus = AdminFocus(serial: focusSerial, group: first.id)
        }
    }

    private func leave() {
        closed = true
        page = nil
        groups = []
        forms = [:]
        entered = [:]
        pending = nil
    }

    /// The app locked or unlocked. Locked: the server's answer and the proof status are dropped
    /// (the proof id goes in API.dropAdminProof); what was typed stays in memory. Unlocked: the
    /// section is read again.
    func lockChanged(_ nowLocked: Bool, api: API) {
        locked = nowLocked
        if nowLocked {
            proof = nil
            // A save still on its way keeps its form until it is answered; the page is then
            // dropped as soon as it is (dropUnderLock, round 1, IC-7).
            if page != nil, busy == nil { dropUnderLock() }
        } else if dropped || (shown && page == nil && !closed && fileOnly == nil) {
            dropped = false
            // Quietly: nothing is said twice. The rows were taken away under the lock and are
            // built again here, so the screen then puts VoiceOver, the keyboard and the scroll
            // position back on the row the person was on (`restored`).
            Task {
                await load(api, quiet: true)
                if page != nil { restored += 1 }
            }
        }
    }

    /// Under the lock nothing the server answered stays: the page and its rows go (what was
    /// typed stays in memory, as before), and the section is read again after the unlock.
    private func dropUnderLock() {
        guard locked, page != nil else { return }
        page = nil
        groups = []
        actionNames = [:]
        dropped = true
    }

    private func fail(_ form: AdminForm?, _ message: String, fields: [String: String] = [:]) {
        errorForm = form?.id
        var byKey: [String: String] = [:]
        if let form {
            for f in form.fields { if let e = fields[f.id] { byKey[f.key] = e } }
        }
        fieldErrors = byKey
        showFormError(message.isEmpty ? "The server did not accept it. Nothing was saved." : message, in: &error)
    }

    /// Empties the secret and file fields of `form`; true when something typed was emptied.
    private func clearSecrets(_ form: AdminForm) -> Bool {
        let kept = AdminRules.withoutSecrets(form.fields, entered)
        let cleared = kept.count != entered.count
        entered = kept
        return cleared
    }

    // MARK: Pressing a button

    func press(_ form: AdminForm, _ action: AdminAction, api: API) {
        guard idle, !action.disabled else { return }
        error = nil
        errorForm = nil
        fieldErrors = [:]
        offersReread = false
        notice = nil
        noticeGroup = nil
        if action.websiteOnly || form.websiteOnly {
            website = AdminWebsiteStep(title: action.label, reason: action.reason ?? AdminRules.websiteStep, url: action.url ?? form.url)
            return
        }
        // A date or time box of this form holds text it could not read: nothing is sent, and
        // the error names the box (VoiceOver is taken to it).
        if let blocked = entries(form.id).problem {
            fail(form, blocked)
            return
        }
        if form.isFilter {
            // 4.49.0: a filter of an administration section met on a website page opens that section.
            if family == .page, form.toAdmin, !form.section.isEmpty {
                pages?.push(.section(id: form.section, query: AdminRules.filterQuery(form, action: action, entered: entered), anchor: nil))
                return
            }
            // A filter: the section is read again with the form's values as its query.
            // 4.49.0: on a website page the answer may be a file (a report's spreadsheet): it
            // is offered, and the screen stays where it was.
            let was = (section: section, query: query)
            if !form.section.isEmpty { section = form.section }
            if section != was.section { part = nil }
            query = AdminRules.filterQuery(form, action: action, entered: entered)
            if family == .admin {
                Task { await load(api, afterFilter: true) }
            } else {
                Task { await load(api, afterFilter: true, fileRevertsTo: was) }
            }
            return
        }
        // A destructive step always asks first, in the server's words when it sent them.
        if action.confirm != nil || action.danger {
            confirming = AdminPress(form: form, action: action)
            return
        }
        begin(form, action, api: api)
    }

    /// Builds the request from what is typed now, and sends it (after the proof of identity when the step needs one).
    func begin(_ form: AdminForm, _ action: AdminAction, api: API) {
        guard idle else { return }
        let p = AdminPendingSave(form: form, action: action, body: AdminRules.saveBody(form, action: action, entered: entered))
        if AdminRules.askProofFirst(action, proof: proof, receivedAt: proofAt, now: Date()) || (action.proof && !api.holdsAdminProof) {
            askProof(p, message: nil)
        } else {
            send(p, p.body, api: api)
        }
    }

    private func askProof(_ p: AdminPendingSave, message: String?) {
        pending = p
        proofAnswered = false
        let waiting = AdminRules.codeStillWaiting(proof, receivedAt: proofAt, now: Date())
            || (codeWaitingUntil.map { $0.timeIntervalSinceNow > Double(AdminRules.proofMarginSeconds) } ?? false)
        proofRequest = AdminProofRequest(why: AdminRules.proofWhy(serverMessage: message, proof: proof, device: Platform.deviceWord),
                                         proof: proof, startAtCode: waiting)
    }

    /// 4.49.0: "Confirm it is you to see the administrator parts of this page": the same proof
    /// of identity, after which the page is read again with an administrator's powers.
    func askProofForParts() {
        guard idle, proofRequest == nil, offersAdminParts else { return }
        pending = nil
        partsProof = true
        proofAnswered = false
        let waiting = AdminRules.codeStillWaiting(proof, receivedAt: proofAt, now: Date())
            || (codeWaitingUntil.map { $0.timeIntervalSinceNow > Double(AdminRules.proofMarginSeconds) } ?? false)
        proofRequest = AdminProofRequest(why: PageRules.partsWhy(proof: proof, device: Platform.deviceWord), proof: proof, startAtCode: waiting)
    }

    private func readWithParts(_ api: API) async {
        partsRead = true
        fileAnswered = false
        await load(api)
        partsRead = false
        // 4.49.0: the answer was the file itself (said once as it is offered), or a file that
        // could not be kept (its own error is on screen): nothing about "administrator parts".
        guard !fileAnswered, page != nil else { return }
        if page?.asAdmin == true {
            notice = PageRules.partsShown
            noticeGroup = nil
            focusSerial += 1
            focus = AdminFocus(serial: focusSerial, group: nil)
        } else {
            fail(nil, PageRules.partsNotShown)
        }
    }

    /// The proof sheet's password step was accepted: its code may be entered for this long.
    func codeAwaited(seconds: Int) {
        codeWaitingUntil = seconds > 0 ? Date().addingTimeInterval(TimeInterval(seconds)) : nil
    }

    /// The proof sheet ended.
    func proofEnded(_ end: AdminProofEnd, api: API) {
        guard !proofAnswered else { return }
        proofAnswered = true
        proofRequest = nil
        switch end {
        case .proved(let now):
            codeWaitingUntil = nil
            note(now)
            if partsProof {
                partsProof = false
                pending = nil
                Task { await readWithParts(api) }
                return
            }
            // Sent once more, exactly as it was built when the button was pressed: nothing is typed again.
            if let waiting = pending, let body = waiting.takeForRetry() { send(waiting, body, api: api) } else { pending = nil }
        case .cancelled:
            pending = nil
            partsProof = false
            notice = AdminRules.proofCancelled
            noticeGroup = nil
            announceAfterDismiss(AdminRules.proofCancelled)
        case .refused(let message, let signedOut):
            pending = nil
            partsProof = false
            codeWaitingUntil = nil
            fail(nil, message)
            // The server ended the app's sessions: asking `me` brings the app's own sign-in.
            if signedOut { Task { await api.refreshMe() } }
        }
    }

    /// The proof sheet went away by itself (swiped down): as Cancel.
    func proofSheetClosed(api: API) { proofEnded(.cancelled, api: api) }

    private func send(_ p: AdminPendingSave, _ body: [String: Any], api: API) {
        let form = p.form
        busy = p.action.map { busyKey(form, $0) } ?? form.id
        Task {
            // Sent once. Whatever comes back, the app never sends it a second time by itself.
            // 4.49.0: a website page's form goes to page_save, saying whether it was drawn with
            // an administrator's powers; a form of an administration section met on such a page
            // goes to admin_save, as ever.
            let toAdmin = family == .admin || form.toAdmin
            let answer = toAdmin
                ? await api.admin("admin_save", body: body, wait: AdminRules.saveWait(section: form.section))
                : await api.admin("page_save", body: PageRules.saveBody(body, asAdmin: form.drawnAsAdmin), wait: PageRules.wait)
            busy = nil
            if answer.file != nil || answer.fileLost {
                // 4.49.0: the page answered with a file: what it did is done, the file is
                // offered, and the page on screen stays (a secret typed in the form is gone).
                // A file that could not be kept here is said, and nothing is sent again.
                pending = nil
                _ = clearSecrets(form)
                if let file = answer.file { took(file) } else { fail(nil, answer.message) }
                dropUnderLock()
                return
            }
            await ended(AdminRules.outcome(answer, section: section, query: query), p, api: api)
            // The app locked while this was on its way: the page it was sent from goes now.
            dropUnderLock()
        }
    }

    private func ended(_ outcome: AdminSaveOutcome, _ p: AdminPendingSave, api: API) async {
        let form = p.form
        switch outcome {
        case .saved(let message, let next, let drawn, let now):
            pending = nil
            note(now)
            // The saved form shows the server's values again; a secret typed in it is gone with the rest.
            entered = AdminRules.withoutForm(form, entered)
            error = nil
            errorForm = nil
            fieldErrors = [:]
            // 4.49.0: a website page may answer with an empty message: nothing of the app's own
            // is said then; the page it drew, or went to, is shown.
            notice = message.isEmpty ? nil : message
            noticeGroup = nil
            if let drawn {
                // The page answered by drawing itself (what a database upgrade did, a connection test's results).
                show(drawn, anchor: nil, keepNotice: true, landOnTop: message.isEmpty)
            } else {
                if let next {
                    // 4.49.0: a website page that went to an administration section is that section from here on.
                    if next.toAdmin { family = .admin }
                    if next.section != section || family == .admin { part = nil }
                    section = next.section
                    query = next.query
                }
                await load(api, keepNotice: true, anchor: next?.anchor, landOnTop: message.isEmpty)
            }
        case .refused(let summary, let errors, let now):
            pending = nil
            note(now)
            let cleared = clearSecrets(form)
            fail(form, summary + (cleared ? " " + AdminRules.secretsCleared : ""), fields: AdminRules.fieldErrors(form, errors))
        case .needsProof(let message, let now):
            note(now)
            if p.retried {
                pending = nil
                fail(form, message + AdminRules.proofAgain)
            } else {
                askProof(p, message: message)
            }
        case .website(let message, let url):
            pending = nil
            website = AdminWebsiteStep(title: p.action?.label ?? "This step", reason: message, url: url)
        case .leave(let message):
            leave()
            fail(nil, message)
            await api.refreshMe()
        case .signedOut(let message):
            pending = nil
            fail(form, message)
        case .unknown(let message):
            pending = nil
            let cleared = clearSecrets(form)
            if !AdminRules.hasTyped(entered) {
                // Nothing typed that reading again would replace (a tick and a button): read it now, as the server has it.
                entered = [:]
                await load(api, keepNotice: true)
                fail(nil, family.said(AdminRules.unknownReadAgain))
            } else {
                offersReread = true
                fail(form, family.said(message) + (cleared ? " " + AdminRules.secretsCleared : ""))
            }
        case .stopped(let message):
            // The server said the page stopped part way: its sentence is the error, once. Not
            // saved as far as anyone knows, and not sent again. With nothing typed the section
            // is read again now, so what the server kept is on screen; otherwise it is offered.
            pending = nil
            notice = nil
            let cleared = clearSecrets(form)
            if !AdminRules.hasTyped(entered) {
                entered = [:]
                await load(api, keepNotice: true)
                fail(nil, message)
            } else {
                offersReread = true
                fail(form, message + (cleared ? " " + AdminRules.secretsCleared : ""))
            }
        }
    }

    /// Reads the section again as the server has it now: what was typed in it is replaced.
    func readAgain(_ api: API) {
        entered = [:]
        fieldErrors = [:]
        error = nil
        errorForm = nil
        offersReread = false
        notice = nil
        Task { await load(api) }
    }

    /// Leaving the screen with unsaved changes was confirmed: nothing typed is kept anywhere.
    func discard() {
        entered = [:]
        pending = nil
    }

    // MARK: A link to another website page (4.49.0)

    /// A link on a website page to another one. The page is asked for once, from here: a file
    /// (a spreadsheet, an invoice to print) is offered and this screen stays; a page is handed
    /// to the screen that is then pushed; a refusal is this screen's error, in the server's words.
    func follow(page id: String, query: [String: String], anchor: String?, label: String, line: String, api: API) {
        guard idle, !locked else { return }
        error = nil
        errorForm = nil
        fieldErrors = [:]
        notice = nil
        noticeGroup = nil
        following = line
        Task {
            let answer = await api.admin("page_read", body: PageRules.readBody(page: id, query: query), wait: PageRules.wait)
            following = nil
            note(answer.proof)
            if let file = answer.file {
                took(file)
            } else if answer.ok {
                // Nothing a page answered is shown or held under the lock.
                if locked { fail(nil, PageRules.lockedMeanwhile) }
                else { pages?.push(.page(id: id, query: query, anchor: anchor, part: nil, handOff: PageHandOff.keep(answer))) }
            } else if AdminJSON.bool(answer.reply, "website_only") {
                website = AdminWebsiteStep(title: label, reason: answer.message.isEmpty ? AdminRules.websiteStep : answer.message,
                                           url: AdminJSON.str(answer.reply, "url"))
            } else {
                fail(nil, answer.message.isEmpty ? "That page could not be opened." : answer.message)
                if answer.status == 403 { await api.refreshMe() }
            }
        }
    }

    // MARK: Website pages, files, the Mac's Save command

    func open(_ url: String?, with openURL: OpenURLAction) {
        guard let url, !url.isEmpty else { return }
        let result = AdminWeb.open(url, with: openURL)
        if let problem = result.problem { fail(nil, problem) } else if let page = result.page { webPage = page }
    }

    func chooseFile(for field: AdminField, form: String) {
        fileTarget = (field, form)
        pickingFile = true
    }

    var fileTypes: [UTType] {
        let types = (fileTarget?.field.accept ?? []).compactMap { a -> UTType? in
            a.hasPrefix(".") ? UTType(filenameExtension: String(a.dropFirst())) : UTType(mimeType: a)
        }
        return types.isEmpty ? [.data] : types
    }

    /// The file chosen for a file field: read into memory (never copied anywhere), 5 MB at most.
    func picked(_ result: Result<[URL], Error>) {
        guard let target = fileTarget, case .success(let urls) = result, let url = urls.first else { return }
        fileTarget = nil
        let scoped = url.startAccessingSecurityScopedResource()
        defer { if scoped { url.stopAccessingSecurityScopedResource() } }
        guard let data = try? Data(contentsOf: url) else {
            fail(nil, AdminRules.fileUnreadable)
            return
        }
        guard data.count <= AdminRules.maxFileBytes else {
            fail(nil, AdminRules.fileTooBig)
            return
        }
        set(.file(AdminFile(name: url.lastPathComponent, data: data)), for: target.field, form: target.form)
        announce("\(url.lastPathComponent) chosen.")
    }

    /// The form Command-S saves on the Mac: the one last typed in, else the page's only form with a main button.
    var saveTarget: (form: AdminForm, action: AdminAction)? {
        guard let page else { return nil }
        let candidates = page.forms.filter { !$0.isFilter && !$0.websiteOnly && $0.mainAction != nil }
        if let id = lastEditedForm, let f = candidates.first(where: { $0.id == id }), let a = f.mainAction { return (f, a) }
        if candidates.count == 1, let a = candidates[0].mainAction { return (candidates[0], a) }
        return nil
    }
}

// MARK: - One section: its screen

/// Where the person is on a section's screen: the row VoiceOver is on, the row the keyboard is
/// in, the heading VoiceOver is on and the rows on screen. A plain object the screen writes to
/// as the focus moves, so noting it never redraws the screen. Row ids only: nothing of the page.
/// When the app locks, the rows are taken away, and the lock itself takes the focus away first,
/// so what counts is where the focus was until a moment before the lock.
final class AdminPlace {
    struct Locked {
        let keys: String?
        let spoken: String?
        let heading: String?
        /// The first row that was on screen.
        let top: String?
    }

    private var keysNow: (id: String, at: Date?)?
    private var spokenNow: (id: String, at: Date?)?
    private var headingNow: (id: String, at: Date?)?
    private var visible: Set<String> = []
    private var locked: Locked?

    /// A focus that left this long before the lock was taken by the lock, not by the person.
    private static let grace: TimeInterval = 3

    func appeared(_ id: String) { visible.insert(id) }
    func disappeared(_ id: String) { visible.remove(id) }
    func keys(_ id: String?) { keysNow = Self.next(keysNow, id) }
    func spoken(_ id: String?) { spokenNow = Self.next(spokenNow, id) }
    func heading(_ id: String?) { headingNow = Self.next(headingNow, id) }

    /// The focus moved to `id`, or left (nil): the place it left is remembered with the time.
    private static func next(_ was: (id: String, at: Date?)?, _ id: String?) -> (id: String, at: Date?)? {
        if let id { return (id, nil) }
        guard let was else { return nil }
        return was.at == nil ? (was.id, Date()) : was
    }

    private static func held(_ place: (id: String, at: Date?)?, now: Date) -> String? {
        guard let place else { return nil }
        if let left = place.at, now.timeIntervalSince(left) > grace { return nil }
        return place.id
    }

    /// The app is locking. `order`: the page's rows from the top.
    func lock(order: [String]) {
        guard locked == nil else { return }
        let now = Date()
        let spoken = Self.held(spokenNow, now: now)
        locked = Locked(keys: Self.held(keysNow, now: now), spoken: spoken,
                        heading: spoken == nil ? Self.held(headingNow, now: now) : nil,
                        top: order.first { visible.contains($0) })
        visible = []
    }

    /// Where the person was when the app locked, once.
    func takeLocked() -> Locked? {
        defer { locked = nil }
        return locked
    }
}

/// Round 2 (WI2-5): what a row of any administration screen needs to note where the person is,
/// handed down by its screen: the screen's AdminPlace and its focus states. Software update
/// and the Administration list keep the place across the lock with it, as a section's own
/// screen already did (round 1, WI5 named all three screens; only that one was done).
struct AdminPlacing {
    let place: AdminPlace
    let spoken: AccessibilityFocusState<String?>.Binding
    /// The keyboard's place, on a screen whose rows can hold it.
    var keys: FocusState<String?>.Binding? = nil
}

private struct AdminPlacingKey: EnvironmentKey { static let defaultValue: AdminPlacing? = nil }

extension EnvironmentValues {
    var adminPlacing: AdminPlacing? {
        get { self[AdminPlacingKey.self] }
        set { self[AdminPlacingKey.self] = newValue }
    }
}

/// A row whose place is noted under `id` (its id in the list, which the screen scrolls to):
/// whether it is on screen, and whether VoiceOver or the keyboard is on it. Nothing on a screen
/// that hands down no AdminPlacing.
private struct AdminPlacedRow: ViewModifier {
    let id: String
    @Environment(\.adminPlacing) private var placing
    func body(content: Content) -> some View {
        if let placing {
            if let keys = placing.keys {
                content
                    .focused(keys, equals: id)
                    .accessibilityFocused(placing.spoken, equals: id)
                    .onAppear { placing.place.appeared(id) }
                    .onDisappear { placing.place.disappeared(id) }
            } else {
                content
                    .accessibilityFocused(placing.spoken, equals: id)
                    .onAppear { placing.place.appeared(id) }
                    .onDisappear { placing.place.disappeared(id) }
            }
        } else {
            content
        }
    }
}

extension View {
    func adminPlaced(_ id: String) -> some View { modifier(AdminPlacedRow(id: id)) }
}

private enum AdminRowID: Hashable { case error, notice }

/// Any administration section, drawn from the server's description of its page.
struct AdminSectionView: View {
    @EnvironmentObject var api: API
    @EnvironmentObject var lock: AppLock
    @Environment(\.dismiss) private var dismiss
    @Environment(\.openURL) private var openURL
    @StateObject private var model: AdminSectionModel
    @AccessibilityFocusState private var bannerFocused: Bool
    @AccessibilityFocusState private var noticeFocused: Bool
    @AccessibilityFocusState private var focusedGroup: String?
    /// The row VoiceOver is on and the row the keyboard is in, to put them back after a lock
    /// (the rows are taken away under the lock and built again after it: round 1, WI5 and W11).
    @AccessibilityFocusState private var spokenLine: String?
    @FocusState private var keyLine: String?
    @State private var place = AdminPlace()
    @State private var askingLeave = false

    /// 4.49.0: the screen's opener for files and for pages its links lead to (WebsitePages.swift).
    @StateObject private var pages = WebsitePages()

    init(section: String, query: [String: String] = [:], anchor: String? = nil,
         family: AdminFamily = .admin, part: String? = nil, handOff: UUID? = nil) {
        _model = StateObject(wrappedValue: AdminSectionModel(section: section, query: query, anchor: anchor,
                                                              family: family, part: part, handOff: handOff))
    }

    private var title: String { model.title.isEmpty ? (model.family == .admin ? "Administration" : PageRules.menuTitle) : model.title }

    var body: some View {
        ScrollViewReader { proxy in
            Form {
                top
                ScopedForEach("group", model.groups) { group in
                    Section {
                        if model.noticeGroup == group.id, let notice = model.notice {
                            // Said with the heading above, which takes VoiceOver: not a second stop.
                            noticeText(notice).accessibilityHidden(true)
                        }
                        ScopedForEach("line", group.lines) { line in
                            row(line)
                                .focused($keyLine, equals: line.id)
                                .accessibilityFocused($spokenLine, equals: line.id)
                                .onAppear { place.appeared(line.id) }
                                .onDisappear { place.disappeared(line.id) }
                        }
                    } header: {
                        if let heading = group.heading { header(heading, group) }
                    }
                }
            }
            .macScrollingForm()
            .modifier(ReadablePickers(inNavigationStack: true))
            .modifier(ErrorFocusing(error: model.error, proxy: proxy, bannerID: AdminRowID.error, bannerFocused: $bannerFocused))
            .id(model.identity)
            .onValueChange(of: model.focus) { target in
                guard let target else { return }
                move(to: target, proxy: proxy)
            }
            .onValueChange(of: model.restored) { _ in putBack(proxy) }
        }
        .onValueChange(of: keyLine) { place.keys($0) }
        .onValueChange(of: spokenLine) { place.spoken($0) }
        .onValueChange(of: focusedGroup) { place.heading($0) }
        .navigationTitle(title)
        .navigationBarTitleDisplayMode(.inline)
        .screenRefreshable { await model.refresh(api) }
        .task {
            model.pages = pages
            await model.appeared(api)
        }
        // 4.49.0: a file a page answers with is previewed, and a page a link leads to is pushed, from here.
        .websitePages(pages)
        .onValueChange(of: lock.locked) { locked in
            // Where the person is, noted before the rows go.
            if locked { place.lock(order: model.groups.flatMap { $0.lines.map(\.id) }) }
            model.lockChanged(locked, api: api)
        }
        // With something typed and not saved, Back (and the VoiceOver escape gesture) asks first.
        .navigationBarBackButtonHidden(model.hasEdits)
        .macUnsavedChanges(model.hasEdits, what: "what you typed in \(title)", askBack: { askingLeave = true })
        .toolbar {
            if model.hasEdits {
                ToolbarItem(placement: .navigationBarLeading) {
                    Button { askingLeave = true } label: { Label("Back", systemImage: "chevron.backward").labelStyle(.titleAndIcon) }
                        .helpInLabel("Asks what to do with what you typed first.", label: "Back")
                }
            }
        }
        .accessibilityAction(.escape) { if model.hasEdits { askingLeave = true } else { dismiss() } }
        .macCommands(commands)
        // On the Mac the app's one alert for such questions (round 2, WM2-2: Return and Escape
        // keep editing, Command-D discards, said in the question's own words); before, a dialog
        // in which the discard had no key. The iPhone's dialog as it was.
        .discardQuestion("What you typed in \(title) is not saved yet.", asking: $askingLeave, discard: "Discard what I typed") {
            model.discard()
            dismiss()
        }
        .confirmationDialog(model.confirming.map { AdminRules.confirmTitle($0.action) } ?? "",
                            isPresented: Binding(get: { model.confirming != nil }, set: { if !$0 { model.confirming = nil } }),
                            titleVisibility: .visible, presenting: model.confirming) { press in
            Button(press.action.label, role: press.action.danger ? .destructive : nil) { model.begin(press.form, press.action, api: api) }
            Button("Cancel", role: .cancel) {}
        } message: { press in
            Text(press.action.confirm ?? AdminRules.confirmDefault)
        }
        .confirmationDialog(model.website?.title ?? "",
                            isPresented: Binding(get: { model.website != nil }, set: { if !$0 { model.website = nil } }),
                            titleVisibility: .visible, presenting: model.website) { step in
            if let url = step.url { Button(AdminRules.openWebsite) { model.open(url, with: openURL) } }
            Button(step.url == nil ? "OK" : "Cancel", role: .cancel) {}
        } message: { step in
            Text(step.reason)
        }
        .confirmationDialog(model.family.said("Read the section again?"), isPresented: $model.askingReread, titleVisibility: .visible) {
            Button("Read it again", role: .destructive) { model.readAgain(api) }
            Button("Keep what I typed", role: .cancel) {}
        } message: {
            Text(model.family.said("What you typed in this section is replaced by what the server has now."))
        }
        .sheet(item: $model.proofRequest, onDismiss: { model.proofSheetClosed(api: api) }) { request in
            AdminProofSheet(request: request, codeAwaited: { model.codeAwaited(seconds: $0) }) { model.proofEnded($0, api: api) }
        }
        .sheet(item: $model.webPage) { page in
            InAppWebView(url: page.url) { model.webPage = nil }.ignoresSafeArea()
        }
        .fileImporter(isPresented: $model.pickingFile, allowedContentTypes: model.fileTypes, allowsMultipleSelection: false) {
            model.picked($0)
        }
    }

    /// On the Mac, Command-S presses the main button of the form being filled in (under that
    /// button's own name in the Actions menu).
    private var commands: [MacCommand] {
        guard let target = model.saveTarget else { return [] }
        return [MacCommand(target.action.label, key: "s", enabled: model.idle && !target.action.disabled) {
            model.press(target.form, target.action, api: api)
        }]
    }

    /// After an unlock, once the section is on screen again: the list is scrolled to the row the
    /// person was on, and the keyboard and VoiceOver are put back on it (a heading, if VoiceOver
    /// was on one). Nothing is said: VoiceOver reads the row it lands on. A row that is no
    /// longer on the page is left alone.
    private func putBack(_ proxy: ScrollViewProxy) {
        guard let was = place.takeLocked() else { return }
        let lines = Set(model.groups.flatMap { $0.lines.map(\.id) })
        let line = [was.keys, was.spoken, was.top].compactMap { $0 }.first { lines.contains($0) }
        let heading = was.heading.flatMap { id in model.groups.contains { $0.id == id } ? id : nil }
        DispatchQueue.main.async {
            if let line { proxy.scrollTo("line-\(line)", anchor: .center) }
            else if let heading { proxy.scrollTo("head-\(heading)", anchor: .top) }
        }
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 450_000_000)
            if let keys = was.keys, lines.contains(keys) { keyLine = keys }
            if let spoken = was.spoken, lines.contains(spoken) { spokenLine = spoken }
            else if let heading { focusedGroup = heading }
        }
    }

    private func move(to target: AdminFocus, proxy: ScrollViewProxy) {
        let animation: Animation? = A11y.isReduceMotionEnabled ? nil : .default
        let group = target.group.flatMap { id in model.groups.first { $0.id == id } }
        DispatchQueue.main.async {
            withAnimation(animation) {
                if let group {
                    if let first = group.lines.first { proxy.scrollTo("line-\(first.id)", anchor: .center) }
                    else { proxy.scrollTo("head-\(group.id)", anchor: .top) }
                } else {
                    proxy.scrollTo(AdminRowID.notice, anchor: .top)
                }
            }
        }
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 450_000_000)
            guard model.focus == target else { return }
            if let group { focusedGroup = group.id } else { noticeFocused = true }
        }
    }

    // MARK: The top of the page

    @ViewBuilder private var top: some View {
        if model.error != nil || model.notice != nil || model.page == nil || model.offersReread || model.offered != nil || model.offersAdminParts {
            Section {
                if let error = model.error, model.errorForm == nil {
                    ErrorBanner(message: error)
                        .id(AdminRowID.error)
                        .accessibilityFocused($bannerFocused)
                }
                if let notice = model.notice, model.noticeGroup == nil {
                    noticeText(notice)
                        .id(AdminRowID.notice)
                        .accessibilityFocused($noticeFocused)
                }
                // 4.49.0: an administrator who has not just confirmed it is them sees a website
                // page as other staff do; the page says when it has more for them.
                if model.offersAdminParts {
                    Button { model.askProofForParts() } label: {
                        Text(PageRules.confirmParts).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    .disabled(!model.idle)
                }
                if model.page == nil {
                    if model.loading {
                        ProgressView(model.family.said("Reading this section…"))
                    } else if let name = model.fileOnly {
                        // 4.49.0: the page was a file: there is nothing to draw here.
                        Button { Task { await model.load(api) } } label: {
                            Text(PageRules.fileOnlyAgain).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                        }
                        .accessibilityLabel("\(PageRules.fileOnlyAgain): \(name)")
                        .accessibilityInputLabels([PageRules.fileOnlyAgain])
                    } else if model.error == nil && !model.closed {
                        ProgressView(model.family.said("Reading this section…"))
                    } else if !model.closed {
                        Button { Task { await model.load(api) } } label: {
                            Text("Try again").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                        }
                    }
                    if let next = model.offered {
                        AdminOpenLink(route: model.route(for: next)) {
                            Text(model.family.said("Open the section the website would show instead"))
                        }
                    }
                }
                if model.offersReread {
                    let again = model.family.said("Read this section again from the server")
                    Button { model.askingReread = true } label: {
                        Text(again).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    .helpInLabel(model.family.said("Asks first: what you typed in this section is replaced."), label: again)
                }
            }
        }
    }

    private func noticeText(_ notice: String) -> some View {
        Text(notice)
            .font(.callout.weight(.medium))
            .frame(maxWidth: .infinity, alignment: .leading)
            .fixedSize(horizontal: false, vertical: true)
    }

    private func header(_ heading: String, _ group: AdminGroup) -> some View {
        let said = model.noticeGroup == group.id ? model.notice.map { "\($0) \(heading)" } : nil
        return Text(heading)
            .font(group.level <= 2 ? .headline : .subheadline.weight(.semibold))
            .foregroundStyle(.primary)
            .textCase(nil)
            .accessibilityAddTraits(.isHeader)
            .accessibilityHeading(group.level <= 2 ? .h2 : (group.level == 3 ? .h3 : .h4))
            .accessibilityLabel(said ?? heading)
            .accessibilityFocused($focusedGroup, equals: group.id)
            .id("head-\(group.id)")
    }

    // MARK: Rows

    @ViewBuilder private func row(_ line: AdminLine) -> some View {
        switch line.kind {
        case .text(let text):
            Text(text).fixedSize(horizontal: false, vertical: true)
        case .link(let link):
            if model.family == .page { pageLinkRow(link, line: line.id) } else { linkRow(link) }
        case .row(let row):
            // The row's text is one stop; its links and buttons are the next ones, each named with the row.
            VStack(alignment: .leading, spacing: 3) {
                ScopedIndexedForEach("cell", row.lines) { index, text in
                    Text(text).font(index == 0 ? .body.weight(.semibold) : .callout)
                        .fixedSize(horizontal: false, vertical: true)
                }
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            .rowSummary(row.lines.joined(separator: ", "))
        case .empty:
            Text(AdminLayout.emptyTable)
        case .formStart(let formId):
            if model.errorForm == formId, let error = model.error {
                ErrorBanner(message: error)
                    .id(AdminRowID.error)
                    .accessibilityFocused($bannerFocused)
            }
        case .field(let formId, let field):
            AdminFieldView(field: field, formId: formId, entries: model.entries(formId), model: model)
        case .action(let formId, let action):
            if let form = model.form(formId) { actionButton(form, action, spoken: model.actionNames[line.id]) }
        }
    }

    @ViewBuilder private func linkRow(_ link: AdminLink) -> some View {
        if let route = AdminRoute.link(link) {
            AdminOpenLink(route: route) {
                Text(link.label).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
        } else {
            Button { model.open(link.url, with: openURL) } label: {
                Text(link.label).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .accessibilityRemoveTraits(.isButton)
            .accessibilityAddTraits(.isLink)
        }
    }

    /// 4.49.0: a link on a website page (PageRules.target): another page is asked for from
    /// here, so a file it answers with is offered in place; an administration section and the
    /// app's own client and track screens open as screens; a track for someone who may not
    /// open the app's track screen, and any other address, open as website pages.
    @ViewBuilder private func pageLinkRow(_ link: AdminLink, line: String) -> some View {
        switch PageRules.target(link, mayOpenRecords: api.can("clients")) {
        case .page(let id, let query, let anchor)?:
            let waiting = model.following == line
            Button { model.follow(page: id, query: query, anchor: anchor, label: link.label, line: line, api: api) } label: {
                Text(waiting ? "Please wait…" : link.label).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .disabled(!model.idle)
            .accessibilityLabel(link.label)
            .accessibilityInputLabels([link.label])
            .accessibilityValue(waiting ? "Working" : "")
            .accessibilityRemoveTraits(.isButton)
            .accessibilityAddTraits(.isLink)
        case .admin(let section, let query, let anchor)?:
            AdminOpenLink(route: .section(id: section, query: query, anchor: anchor)) {
                Text(link.label).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
        case .client(let id)?:
            AdminOpenLink(route: .client(id)) {
                Text(link.label).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
        case .track(let id)?:
            AdminOpenLink(route: .track(id)) {
                Text(link.label).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
        case .trackWebsite(let id)?:
            Button { model.open(workflowURL(PageRules.trackPath(id))?.absoluteString, with: openURL) } label: {
                Text(link.label).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .accessibilityRemoveTraits(.isButton)
            .accessibilityAddTraits(.isLink)
        case .url(let url)?:
            Button { model.open(url, with: openURL) } label: {
                Text(link.label).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .accessibilityRemoveTraits(.isButton)
            .accessibilityAddTraits(.isLink)
        case nil:
            EmptyView()
        }
    }

    /// `spoken`: the button's name with the heading it is under, when its own label is used
    /// more than once on the page ("Save: Case note lock"; round 1, MR7). What is drawn, and
    /// what Voice Control is told, stay the server's label.
    @ViewBuilder private func actionButton(_ form: AdminForm, _ action: AdminAction, spoken: String?) -> some View {
        let website = action.websiteOnly || form.websiteOnly
        let sending = model.busy == model.busyKey(form, action)
        let shown = website ? AdminRules.websiteLabel(action.label) : action.label
        let name = website ? AdminRules.websiteLabel(spoken ?? action.label) : (spoken ?? action.label)
        let button = Button(role: action.danger ? .destructive : nil) { model.press(form, action, api: api) } label: {
            Text(sending ? "Please wait…" : shown)
                .fontWeight(action.primary ? .semibold : .regular)
                .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
        }
        .disabled(action.disabled || !model.idle)
        .accessibilityLabel(name)
        .accessibilityInputLabels([shown, name])
        .accessibilityValue(sending ? "Working" : "")
        .helpInLabel(action.disabled ? "Not available now." : "", label: name, inputLabels: [shown, name])
        if action.danger { button.destructiveTint() } else { button }
    }
}

// MARK: - One field, by its type

/// The server's error for one field, handed to the form's own error marking (errorField): the
/// error is shown under the field in words and is part of the field's spoken name. Each field
/// has its own, so several fields can show an error at once; VoiceOver goes to the one error
/// summary, which is read once.
private struct AdminFieldError: ViewModifier {
    let error: String?
    let name: String
    func body(content: Content) -> some View {
        // A field with no error of the server's is left to the form's own marking (a date or
        // time box whose text could not be read takes VoiceOver itself).
        content
            .transformEnvironment(\.formErrorTarget) { target in
                if let error { target = FormErrorTarget(message: "Field: \(error)", field: name, token: 1) }
            }
            .transformEnvironment(\.formErrorClaim) { claim in
                if error != nil { claim = nil }
            }
    }
}

/// One field. Its label is the server's (with "required" in it); its help, an example and its
/// limits are read as part of the label and shown under it, never a stop of their own; its
/// error is the server's for this field id.
struct AdminFieldView: View {
    let field: AdminField
    let formId: String
    /// The date and time boxes of the field's form: text one of them could not read stops that
    /// form's buttons (AdminSectionModel.press).
    let entries: TypedEntries
    @ObservedObject var model: AdminSectionModel

    private var label: String { AdminRules.label(field) }
    private var hint: String? { AdminRules.hint(field) }
    private var error: String? { model.fieldErrors[field.key] ?? field.error }

    private var text: Binding<String> {
        Binding(get: { AdminRules.text(field, model.entered) },
                set: { new in
                    let kept = field.maxLength.map { String(new.prefix($0)) } ?? new
                    model.set(.text(kept), for: field, form: formId)
                })
    }

    var body: some View {
        Group {
            if field.readOnly { readOnly } else { editable }
        }
        .modifier(AdminFieldError(error: error, name: errorName))
    }

    /// The name the form's error marking knows this field by (a date-and-time's is its date box).
    private var errorName: String { field.type == "datetime" ? "\(field.label), date" : field.label }

    /// Shown, not changed: one stop that says so.
    private var readOnly: some View {
        let shown: String = {
            if field.type == "date", let day = TypedDateRules.day(iso: field.value) { return TypedDateRules.shown(day) }
            return AdminRules.readOnlyText(field)
        }()
        let lines = ["\(field.label): \(shown)", hint, AdminRules.readOnlyNote].compactMap { $0 }
        return VStack(alignment: .leading, spacing: 3) {
            Text("\(field.label): \(shown)").fixedSize(horizontal: false, vertical: true)
            if let hint { Text(hint).font(.caption).foregroundStyle(Color.secondaryText) }
            Text(AdminRules.readOnlyNote).font(.caption).foregroundStyle(Color.secondaryText)
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .rowSummary(lines.joined(separator: ". "))
    }

    @ViewBuilder private var editable: some View {
        switch field.type {
        case "toggle":
            // The help is shown under the switch and said in its name: no stop of its own.
            VStack(alignment: .leading, spacing: 3) {
                Toggle(label, isOn: Binding(get: { AdminRules.ticked(field, model.entered) },
                                            set: { model.set(.flag($0), for: field, form: formId) }))
                    .helpInLabel(hint ?? "", label: label)
                    .errorField(errorName, spokenLabel: SpokenLabel.of(label, help: hint ?? ""))
                if let hint {
                    Text(hint).font(.caption).foregroundStyle(Color.secondaryText)
                        .fixedSize(horizontal: false, vertical: true)
                        .accessibilityHidden(true)
                }
            }
        case "choice":
            if field.multiple { manyChoices } else { oneChoice }
        case "date":
            TypedDateField(field.label, day: text, entries: entries, required: field.required, allowsEmpty: true,
                           earliest: field.min.flatMap(APIDate.parseDay), latest: field.max.flatMap(APIDate.parseDay),
                           id: field.key, hint: hint)
        case "time":
            TypedOptionalTimeField(field.label, time: text, entries: entries, required: field.required, id: field.key, hint: hint)
        case "datetime":
            // One value to the server ("2026-12-08T14:30"), typed as a date box and a time box.
            TypedDateField("\(field.label), date", day: dateTimeDay, entries: entries, required: field.required,
                           allowsEmpty: true, id: field.key + "/date", hint: hint)
            TypedOptionalTimeField("\(field.label), time", time: dateTimeTime, entries: entries, required: field.required,
                                   id: field.key + "/time")
        case "file":
            fileRows
        case "secret":
            secretBox
        case "multiline":
            CaptionedField(label: label, text: text, prompt: "", lines: 3...12, hint: hint, errorName: errorName)
        default:
            CaptionedField(label: label, text: text, prompt: "", keyboard: keyboard, hint: hint, errorName: errorName)
                .textInputAutocapitalization(plainTyping ? .never : nil)
                .autocorrectionDisabled(plainTyping)
        }
    }

    /// An address, a number or a colour is typed as it is: no capital letters or corrections.
    private var plainTyping: Bool { field.type == "number" || field.type == "colour" || field.format != nil }

    private var keyboard: UIKeyboardType {
        if field.type == "number" {
            if (field.min ?? "").hasPrefix("-") { return .numbersAndPunctuation }
            return (field.step ?? "1").contains(".") || field.step == "any" ? .decimalPad : .numberPad
        }
        if field.type == "colour" { return .asciiCapable }
        switch field.format {
        case "email": return .emailAddress
        case "tel": return .phonePad
        case "url": return .URL
        case "digits": return .numberPad
        case "decimal": return .decimalPad
        default: return .default
        }
    }

    private var dateTimeDay: Binding<String> {
        Binding(get: { AdminRules.dateTimeParts(AdminRules.text(field, model.entered)).day },
                set: { day in
                    let time = AdminRules.dateTimeParts(AdminRules.text(field, model.entered)).time
                    model.set(.text(AdminRules.dateTime(day: day, time: time)), for: field, form: formId)
                })
    }
    private var dateTimeTime: Binding<String> {
        Binding(get: { AdminRules.dateTimeParts(AdminRules.text(field, model.entered)).time },
                set: { time in
                    let day = AdminRules.dateTimeParts(AdminRules.text(field, model.entered)).day
                    model.set(.text(AdminRules.dateTime(day: day, time: time)), for: field, form: formId)
                })
    }

    /// One choice among several: a quiet menu with the options' own plain names.
    /// Round 2 (WI2-4): the server's help is shown under the menu, as under every other kind of
    /// field. It was only said (with the menu's name), so a person reading the screen never
    /// saw the sentence that explains the choices. Hidden from VoiceOver, which has heard it
    /// with the name: no stop of its own.
    private var oneChoice: some View {
        let value = AdminRules.text(field, model.entered)
        let options = field.options.filter { !$0.disabled || $0.value == value }
        let known = options.contains { $0.value == value }
        return VStack(alignment: .leading, spacing: 3) {
            HelpedPicker(label, help: hint ?? "", errorName: errorName, setsID: false, selection: text) {
                // What is chosen now is always in the menu, so the menu never shows nothing.
                if !known { Text(value.isEmpty ? "Not chosen" : value).tag(value) }
                ScopedIndexedForEach("option", options) { _, option in
                    Text(option.shown.isEmpty ? "None" : option.shown).tag(option.value)
                }
            }
            if let hint {
                Text(hint).font(.caption).foregroundStyle(Color.secondaryText)
                    .fixedSize(horizontal: false, vertical: true)
                    .accessibilityHidden(true)
            }
        }
        // The row's id, as the picker alone carried it (the marker inside is not the row).
        .id(FormFieldID(name: errorName.lowercased()))
    }

    /// Several choices: the field's name, then a switch for each option.
    @ViewBuilder private var manyChoices: some View {
        let picked = AdminRules.picked(field, model.entered)
        VStack(alignment: .leading, spacing: 3) {
            Text(label).font(.subheadline.weight(.semibold))
            if let hint { Text(hint).font(.caption).foregroundStyle(Color.secondaryText) }
            if let error {
                Text("Error: \(error)").font(.caption.weight(.semibold)).foregroundStyle(Color.alertRed)
                    .fixedSize(horizontal: false, vertical: true)
            }
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .rowSummary([label, hint, error.map { "Error: \($0)" }].compactMap { $0 }.joined(separator: ". "))
        ScopedIndexedForEach("choice-\(field.key)", field.options.filter { !$0.disabled || picked.contains($0.value) }) { _, option in
            let name = [option.shown, option.help].compactMap { $0 }.joined(separator: ", ")
            Toggle(name, isOn: Binding(get: { AdminRules.picked(field, model.entered).contains(option.value) },
                                       set: { on in
                                           var now = AdminRules.picked(field, model.entered).filter { $0 != option.value }
                                           if on { now.append(option.value) }
                                           // In the page's own order, as a browser sends them.
                                           let order = field.options.map(\.value)
                                           now.sort { (order.firstIndex(of: $0) ?? 0) < (order.firstIndex(of: $1) ?? 0) }
                                           model.set(.list(now), for: field, form: formId)
                                       }))
            // Said with the field it belongs to, "required" and the field's error (round 1,
            // WI11); the option's own words are what is drawn and what Voice Control is told.
            .accessibilityLabel(AdminRules.choiceName(field: label, option: option.shown, help: option.help, error: error))
            .accessibilityInputLabels([option.shown])
        }
    }

    /// A secret: a secure box that always starts empty. What is stored never arrives; only
    /// whether something is stored is said. What is typed is sent with its form and then gone.
    private var secretBox: some View {
        VStack(alignment: .leading, spacing: 4) {
            Text(label).font(.caption.weight(.semibold)).foregroundStyle(Color.secondaryText)
                .accessibilityHidden(true)
            SecureField(macCaptionedTitle(label), text: text)
                .macCaptioned()
                .textInputAutocapitalization(.never)
                .autocorrectionDisabled()
                .accessibilityLabel(label)
                .helpInLabel(hint ?? "", label: label)
                .errorField(errorName, setsID: false)
            if let hint {
                Text(hint).font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
            }
        }
    }

    /// A file: chosen from Files into memory, sent once with its form.
    @ViewBuilder private var fileRows: some View {
        let chosen = AdminRules.file(field, model.entered)
        Button { model.chooseFile(for: field, form: formId) } label: {
            VStack(alignment: .leading, spacing: 3) {
                Text("Choose a file for: \(label)")
                Text(chosen.map { "\($0.name) chosen" } ?? "None chosen").font(.caption).foregroundStyle(Color.secondaryText)
                if let hint { Text(hint).font(.caption).foregroundStyle(Color.secondaryText) }
            }
            .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
        }
        .accessibilityLabel("Choose a file for: \(label): \(chosen.map { "\($0.name) chosen" } ?? "none chosen")")
        .helpInLabel(hint ?? "", label: "Choose a file for: \(label): \(chosen.map { "\($0.name) chosen" } ?? "none chosen")",
                     inputLabels: ["Choose a file for: \(label)"])
        .errorField(errorName)
        if chosen != nil {
            Button(role: .destructive) {
                model.set(nil, for: field, form: formId)
                announce("File removed.")
            } label: {
                Text("Remove the file chosen for: \(field.label)").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .destructiveTint()
        }
    }
}

// MARK: - Confirm it is you

/// What the proof sheet is opened with: why it is asked, the status last read, and whether the
/// password step is already done on this app session (its code is still awaited).
struct AdminProofRequest: Identifiable {
    let id = UUID()
    let why: String
    let proof: AdminProof?
    let startAtCode: Bool
}

enum AdminProofEnd {
    /// Proved: the app holds the proof id now (in memory). The status the server sent with it.
    case proved(AdminProof?)
    case cancelled
    /// Refused in a way the sheet cannot go on from: said on the screen. `signedOut`: the server ended the app's sessions.
    case refused(String, signedOut: Bool)
}

/// "Confirm it is you": the account password, then the 6-digit code as a request of its own.
/// The password and the code are typed each time, are in memory only while they are being sent
/// (the boxes are emptied as each request leaves), and are never filled in or kept by the app;
/// the system's own password filling, which the person starts, may offer the password.
struct AdminProofSheet: View {
    @EnvironmentObject var api: API
    @EnvironmentObject var lock: AppLock
    let request: AdminProofRequest
    /// The password step was accepted: for how many seconds its code can be entered.
    let codeAwaited: (Int) -> Void
    let ended: (AdminProofEnd) -> Void

    private enum Step { case password, code }
    private enum Box: Hashable { case password, code }
    static let passwordLabel = "Your account password"
    static let codeLabel = "6-digit code"

    @State private var step: Step
    @State private var codeKind: String
    @State private var password = ""
    @State private var code = ""
    @State private var busy = false
    @State private var error: String?
    @State private var note: String?
    /// How long the code can still be entered, and whether a new code was emailed (round 1:
    /// WI10, and the server's "no new code was sent" answer).
    @State private var codeMinutes: Int?
    @State private var emailSent = true
    @State private var microsoft = MicrosoftBrowser()
    @FocusState private var focused: Box?

    init(request: AdminProofRequest, codeAwaited: @escaping (Int) -> Void, ended: @escaping (AdminProofEnd) -> Void) {
        self.request = request
        self.codeAwaited = codeAwaited
        self.ended = ended
        _step = State(initialValue: request.startAtCode ? .code : .password)
        _codeKind = State(initialValue: request.proof?.codeKind ?? "authenticator")
        _note = State(initialValue: request.startAtCode ? AdminRules.codeWaitingNotice : nil)
    }

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: AdminRules.proofTitle) {
                Section {
                    Text(request.why).fixedSize(horizontal: false, vertical: true)
                    if let note { Text(note).font(.callout.weight(.medium)).fixedSize(horizontal: false, vertical: true) }
                }
                if step == .password { passwordStep } else { codeStep }
            }
            .navigationTitle(AdminRules.proofTitle)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { ended(.cancelled) }.disabled(busy)
                }
            }
        }
        // Nothing closes the sheet while a step is being checked (its answer would land nowhere).
        .interactiveDismissDisabled(busy)
        .accessibilityAction(.escape) { if busy { announce("Still checking. Wait for it to finish.") } else { ended(.cancelled) } }
        .onValueChange(of: lock.locked) { locked in
            // Under the lock nothing typed here stays; after it the server says whether the code is still awaited.
            password = ""
            code = ""
            if !locked, step == .code { Task { await comeBack() } }
        }
    }

    @ViewBuilder private var passwordStep: some View {
        Section {
            VStack(alignment: .leading, spacing: 4) {
                Text(Self.passwordLabel).font(.caption.weight(.semibold)).foregroundStyle(Color.secondaryText)
                    .accessibilityHidden(true)
                SecureField(macCaptionedTitle(Self.passwordLabel), text: $password)
                    .macCaptioned()
                    .textContentType(.password)
                    .focused($focused, equals: .password)
                    .onSubmit { Task { await sendPassword() } }
                    .accessibilityLabel(Self.passwordLabel)
                    .errorField(Self.passwordLabel)
            }
            Button { Task { await sendPassword() } } label: {
                Text(busy ? "Checking…" : "Continue").fontWeight(.semibold)
                    .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .disabled(busy)
            .accessibilityLabel("Continue")
            .accessibilityValue(busy ? "Working" : "")
        }
        if request.proof?.microsoft == true {
            Section {
                Button { Task { await confirmWithMicrosoft() } } label: {
                    Text("Confirm with Microsoft instead").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                }
                .disabled(busy)
                .helpInLabel("Opens Microsoft's sign-in page, which asks for your password again. Nobody is signed in or out of this app.", label: "Confirm with Microsoft instead")
            }
        }
    }

    @ViewBuilder private var codeStep: some View {
        let hint = AdminRules.codeHint(kind: codeKind, emailSent: emailSent, minutes: codeMinutes)
        Section {
            VStack(alignment: .leading, spacing: 4) {
                Text(Self.codeLabel).font(.caption.weight(.semibold)).foregroundStyle(Color.secondaryText)
                    .accessibilityHidden(true)
                TextField(macCaptionedTitle(Self.codeLabel), text: $code, prompt: Text(""))
                    .macCaptioned()
                    .keyboardType(.numberPad)
                    .textContentType(.oneTimeCode)
                    .focused($focused, equals: .code)
                    .onSubmit { Task { await sendCode() } }
                    .accessibilityLabel(Self.codeLabel)
                    .helpInLabel(hint, label: Self.codeLabel)
                    .errorField(Self.codeLabel, spokenLabel: SpokenLabel.of(Self.codeLabel, help: hint))
                Text(hint).font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
            }
            Button { Task { await sendCode() } } label: {
                Text(busy ? "Checking…" : "Confirm").fontWeight(.semibold)
                    .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .disabled(busy)
            .accessibilityLabel("Confirm")
            .accessibilityValue(busy ? "Working" : "")
        }
        Section {
            if codeKind == "email" {
                Button { toPassword(AdminRules.newEmailCode) } label: {
                    Text("Email a new code").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                }
                .disabled(busy)
                .helpInLabel("Asks for your password again first.", label: "Email a new code")
            }
            Button { toPassword(nil) } label: {
                Text("Start again with the password").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .disabled(busy)
        }
    }

    private func toPassword(_ why: String?) {
        step = .password
        code = ""
        error = nil
        note = why
        if let why { announce(why) }
        focusSoon(.password)
    }

    /// The keyboard (and VoiceOver with it) goes to the box of the step now shown.
    private func focusSoon(_ box: Box, saying message: String? = nil) {
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 400_000_000)
            focused = box
            if let message { A11y.announce(message, queued: true) }
        }
    }

    private func sendPassword() async {
        guard !busy else { return }
        // Taken out of the box as it is sent: it is nowhere once the request has left.
        let typed = password
        guard !typed.isEmpty else {
            showFormError("Enter your account password.", in: &error, field: Self.passwordLabel)
            return
        }
        password = ""
        busy = true
        error = nil
        let answer = await api.admin("admin_proof", body: ["password": typed])
        busy = false
        handle(answer, step: "password", microsoft: false)
    }

    private func sendCode() async {
        guard !busy else { return }
        guard let digits = AdminRules.codeDigits(code) else {
            showFormError("Enter the 6-digit code first.", in: &error, field: Self.codeLabel)
            return
        }
        code = ""
        busy = true
        error = nil
        // Its own request: the server remembers that the password step was done on this app session.
        let answer = await api.admin("admin_proof", body: ["code": digits])
        busy = false
        handle(answer, step: "code", microsoft: false)
    }

    private func handle(_ answer: AdminAnswer, step sent: String, microsoft: Bool) {
        if answer.ok {
            if AdminJSON.bool(answer.reply, "proved") {
                guard api.holdsAdminProof else {
                    toPassword(nil)
                    showFormError("The server confirmed it is you, but the app could not keep that (it locked meanwhile, or the answer was not complete). Nothing was changed. Confirm again.", in: &error)
                    return
                }
                ended(.proved(answer.proof))
                return
            }
            // The password was accepted: the code is asked for next, as a request of its own.
            let next = AdminRules.codeStep(reply: answer.reply, kind: codeKind)
            codeKind = next.kind
            codeMinutes = next.minutes
            emailSent = next.emailSent
            codeAwaited(min(600, max(60, (next.minutes ?? 10) * 60)))
            // No new code was emailed (the hourly limit): the server's sentence stays on screen,
            // saying to use the code already sent and when the next can be sent. Said once.
            note = next.note
            error = nil
            step = .code
            focusSoon(.code, saying: next.message)
            return
        }
        switch AdminRules.proofFailure(answer, step: sent, microsoft: microsoft) {
        case .close(let message, let signedOut):
            codeAwaited(0)
            ended(.refused(message, signedOut: signedOut))
        case .stay(let message, let errors, let back):
            if back, step == .code {
                step = .password
                codeAwaited(0)
                note = nil
            }
            let field: String? = step == .password ? (errors["password"] != nil ? Self.passwordLabel : nil)
                : (errors["code"] != nil ? Self.codeLabel : nil)
            showFormError(message, in: &error, field: field)
        }
    }

    /// After the app's own unlock: the server says whether the code is still awaited (the
    /// password is then not asked again), or the sheet starts again with the password.
    private func comeBack() async {
        let answer = await api.admin("admin_proof_status")
        guard answer.ok, let now = answer.proof else { return }
        codeKind = now.codeKind
        if now.codeWaiting {
            codeAwaited(now.codeSecondsLeft)
            codeMinutes = now.codeSecondsLeft > 0 ? Int((Double(now.codeSecondsLeft) / 60).rounded(.up)) : nil
            focusSoon(.code)
        } else {
            codeAwaited(0)
            toPassword(AdminRules.passwordAgain)
        }
    }

    /// The app's own "Sign in with Microsoft" page, to prove it is you: the answer goes to
    /// admin_proof, never to the sign-in, so nobody is signed in or out and no session changes.
    private func confirmWithMicrosoft() async {
        guard !busy else { return }
        busy = true
        error = nil
        let appId = MicrosoftSignIn.appId
        guard MicrosoftSignIn.appIdIsValid(appId), let verifier = MicrosoftSignIn.makeVerifier(), let state = MicrosoftSignIn.makeState(),
              let start = MicrosoftSignIn.startURL(website: API.base, appId: appId,
                                                   challenge: MicrosoftSignIn.challenge(for: verifier), state: state) else {
            busy = false
            showFormError("Confirming with Microsoft could not start. Use your password and code instead. Nothing was changed.", in: &error)
            return
        }
        let outcome = await microsoft.open(start, scheme: appId)
        switch outcome {
        case .cancelled:
            busy = false
            announce("Microsoft's page was closed. Nothing was changed.")
        case .failed:
            busy = false
            showFormError("Confirming with Microsoft could not start. Use your password and code instead. Nothing was changed.", in: &error)
        case .returned(let url):
            guard let code = MicrosoftSignIn.callbackCode(url, appId: appId, pendingState: state) else {
                busy = false
                showFormError("Microsoft did not confirm that it is you. Use your password and code instead. Nothing was changed.", in: &error)
                return
            }
            let answer = await api.admin("admin_proof", body: ["microsoft_code": code, "code_verifier": verifier])
            busy = false
            handle(answer, step: "password", microsoft: true)
        }
    }
}
