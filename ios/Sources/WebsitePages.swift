import SwiftUI
import QuickLook

// 4.49.0: website pages in the iPhone and Mac apps (the owner's decision of 2026-12-31: what was
// left on the website is in the apps too). The server runs the website's own page and describes
// it (inc/api_pages.php: pages, page_read, page_save), and the screen that draws the
// administration sections draws these pages as well (AdminSectionView with family .page): this
// file holds only what that screen did not have.
//
//   - A file: a page may answer with a spreadsheet, a ZIP, a PDF or a page to print. It is
//     written straight to the protected temporary folder a downloaded client document is opened
//     from (PreviewStore), offered the same way (the system's preview, with its Share button),
//     and removed when the preview closes, at sign-out and at the next launch.
//   - Opening a page from the app's own screens (WebsitePageLink) and from a link on a page:
//     the page is asked for ONCE, where the person is. A file is offered there and never
//     replaces the screen; a page is handed to the screen that is then pushed (PageHandOff),
//     which shows it without asking the server a second time.
//   - "Reports, billing and more" (WebsitePagesView): the list of pages this person may open.
//   - The label scanner on the iPhone's Equipment screen.
//
// What is kept: nothing but the file while it is being offered. A page's answer lives in its
// screen's memory only, as an administration section's does.

// MARK: - A file answer

/// What became of a file a page answered with: where it is kept, or why it is not.
struct PageFileResult {
    let kept: AdminFileAnswer?
    var problem = ""

    /// The file is not wanted after all (the account changed while it was arriving).
    func discard() {
        if let kept { try? FileManager.default.removeItem(at: kept.url.deletingLastPathComponent()) }
    }
}

extension API {
    /// The answer to a website page request: JSON in memory, as every administration answer,
    /// or a file. Which one is decided by the Content-Disposition header before a byte of the
    /// body is read; a file's bytes go to the protected temporary folder as they arrive and are
    /// never held in memory. Throws only when no answer came at all.
    nonisolated static func pageAnswer(for request: URLRequest) async throws -> (Data, URLResponse, PageFileResult?) {
        let (bytes, response) = try await API.session.bytes(for: request)
        let http = response as? HTTPURLResponse
        let disposition = http?.value(forHTTPHeaderField: "Content-Disposition")
        guard PageRules.isFile(status: http?.statusCode ?? 0, disposition: disposition,
                               contentType: http?.value(forHTTPHeaderField: "Content-Type")) else {
            var data = Data()
            for try await byte in bytes { data.append(byte) }
            return (data, response, nil)
        }
        let name = PageRules.fileName(disposition: disposition)
        let folder = PreviewStore.directory.appendingPathComponent(UUID().uuidString, isDirectory: true)
        let url = folder.appendingPathComponent(name)
        let handle: FileHandle
        do {
            try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
            var attributes: [FileAttributeKey: Any] = [:]
            #if os(iOS)
            // Writable while it arrives even if the phone locks; closed, it is readable only unlocked.
            attributes[.protectionKey] = FileProtectionType.completeUnlessOpen
            #endif
            guard FileManager.default.createFile(atPath: url.path, contents: nil, attributes: attributes) else {
                throw CocoaError(.fileWriteUnknown)
            }
            handle = try FileHandle(forWritingTo: url)
        } catch {
            try? FileManager.default.removeItem(at: folder)
            return (Data(), response, PageFileResult(kept: nil, problem: PageRules.fileNotKept))
        }
        // The connection first, then the disk: which of the two failed is said.
        var buffer = Data()
        buffer.reserveCapacity(pageFileChunk)
        var cut = false
        var full = false
        do {
            for try await byte in bytes {
                buffer.append(byte)
                if buffer.count >= pageFileChunk {
                    do { try handle.write(contentsOf: buffer) } catch { full = true; break }
                    buffer.removeAll(keepingCapacity: true)
                }
            }
        } catch {
            cut = true
        }
        if !cut, !full, !buffer.isEmpty {
            do { try handle.write(contentsOf: buffer) } catch { full = true }
        }
        try? handle.close()
        #if os(iOS)
        if !cut, !full {
            do {
                try FileManager.default.setAttributes([.protectionKey: FileProtectionType.complete], ofItemAtPath: url.path)
            } catch { full = true }
        }
        #endif
        if cut || full {
            try? FileManager.default.removeItem(at: folder)
            return (Data(), response, PageFileResult(kept: nil, problem: cut ? PageRules.fileCutShort : PageRules.fileNotKept))
        }
        return (Data(), response, PageFileResult(kept: AdminFileAnswer(name: name, url: url)))
    }

    /// Whether a website page is offered from one of the app's own screens: the server has the
    /// pages (4.49.0) and the person holds the permission the page asks for (nil: any staff).
    func offersPage(_ permission: String?) -> Bool {
        serverAtLeast(4, 49) && (permission.map { can($0) } ?? true)
    }
}

/// A file is written in pieces of this size as it arrives.
private let pageFileChunk = 64 * 1024

// MARK: - Handing a page to the screen that shows it

/// A page's answer on its way from the screen that asked for it to the screen that shows it,
/// so the server is asked once. Memory only, one at a time, taken once, dropped when the app locks.
@MainActor enum PageHandOff {
    private static var held: (id: UUID, answer: AdminAnswer)?

    static func keep(_ answer: AdminAnswer) -> UUID {
        let id = UUID()
        held = (id, answer)
        // A screen takes it as it opens. One that never opened leaves nothing behind.
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 30_000_000_000)
            if held?.id == id { held = nil }
        }
        return id
    }

    static func take(_ id: UUID) -> AdminAnswer? {
        guard let kept = held, kept.id == id else { return nil }
        held = nil
        return kept.answer
    }

    static func drop() { held = nil }
}

// MARK: - Routes

/// A screen opened from a website page or from a link to one. On the Mac every stack of screens
/// knows how to open it (RoutedStack registers it once, at its root), so a page can be opened
/// from any screen of the app; the Administration list keeps its own route (AdminRoute).
struct WebsiteRoute: Hashable {
    let route: AdminRoute
}

private struct AdminViaPagesKey: EnvironmentKey { static let defaultValue = false }
extension EnvironmentValues {
    /// The screen was opened through a website page (not from the Administration list): on the
    /// Mac its links open through WebsiteRoute, which every stack has.
    var adminViaPages: Bool {
        get { self[AdminViaPagesKey.self] }
        set { self[AdminViaPagesKey.self] = newValue }
    }
}

// MARK: - The screen's opener

/// What one screen needs to open website pages and offer their files: the preview of a file,
/// the push of a page, and which row is waiting for its answer. A screen has one
/// (`.websitePages()` on its list), as it has one sheet for its sections (ScreenSheets).
@MainActor final class WebsitePages: ObservableObject {
    /// The file being offered (the system's preview is open while it is set).
    @Published var previewURL: URL?
    /// iPhone: the screen being pushed.
    @Published var pushed: AdminRoute?
    /// The row whose page is being asked for (its key).
    @Published private(set) var busy: String?
    /// Why a row's page could not be opened, shown under that row.
    @Published var error: String?
    @Published private(set) var errorKey: String?
    /// A step only the website can do, offered as the administration screens offer one.
    @Published var website: AdminWebsiteStep?
    @Published var webPage: WebPage?

    /// The Mac's stack of screens (set by the host).
    weak var router: StackRouter?
    private var previewFolder: URL?
    private var locked = false

    /// Opens a screen from here.
    func push(_ route: AdminRoute) {
        #if os(macOS)
        if let router {
            router.open(WebsiteRoute(route: route))
            return
        }
        #endif
        pushed = route
    }

    /// Offers a file as a downloaded document is offered, and says once that it arrived.
    func offer(_ file: AdminFileAnswer) {
        removePreview()
        previewFolder = file.url.deletingLastPathComponent()
        previewURL = file.url
        // After the preview has taken VoiceOver, so opening it does not cut the sentence off.
        let said = PageRules.downloaded(file.name)
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 700_000_000)
            A11y.announce(said, queued: true)
        }
    }

    /// The preview closed (or the screen went): the file is removed, as a document's is.
    func removePreview() {
        if let folder = previewFolder { try? FileManager.default.removeItem(at: folder) }
        previewFolder = nil
    }

    func lockChanged(_ nowLocked: Bool) {
        locked = nowLocked
        if nowLocked { PageHandOff.drop() }
    }

    /// A row of one of the app's own screens asked for a page. Asked once: a file is offered
    /// here, a page is pushed with its answer, a refusal is shown under the row in the server's words.
    func open(page: String, query: [String: String], part: String?, key: String, title: String, api: API) {
        guard busy == nil else {
            announce("Another page is still being opened. Wait for it.")
            return
        }
        busy = key
        error = nil
        errorKey = nil
        Task {
            let answer = await api.admin("page_read", body: PageRules.readBody(page: page, query: query, part: part), wait: PageRules.wait)
            busy = nil
            if let file = answer.file {
                offer(file)
                return
            }
            if answer.ok {
                // Nothing a page answered is shown or held under the lock.
                guard !locked else {
                    fail(key, PageRules.lockedMeanwhile)
                    return
                }
                push(.page(id: page, query: query, anchor: nil, part: part, handOff: PageHandOff.keep(answer)))
                return
            }
            if AdminJSON.bool(answer.reply, "website_only") {
                website = AdminWebsiteStep(title: title, reason: answer.message.isEmpty ? AdminRules.websiteStep : answer.message,
                                           url: AdminJSON.str(answer.reply, "url"))
                return
            }
            fail(key, answer.message.isEmpty ? "That page could not be opened." : answer.message)
            // The permission may have been taken away: `me` is read again, so the row goes if it was.
            if answer.status == 403 { await api.refreshMe() }
        }
    }

    private func fail(_ key: String, _ message: String) {
        errorKey = key
        showFormError(message, in: &error)
    }

    func open(_ url: String?, with openURL: OpenURLAction) {
        guard let url, !url.isEmpty else { return }
        let result = AdminWeb.open(url, with: openURL)
        if let problem = result.problem { announce(problem) } else if let page = result.page { webPage = page }
    }
}

private struct WebsitePagesKey: EnvironmentKey { static let defaultValue: WebsitePages? = nil }
extension EnvironmentValues {
    /// The opener of the screen a row is drawn on; nil where the screen has no `.websitePages()`.
    var websitePages: WebsitePages? {
        get { self[WebsitePagesKey.self] }
        set { self[WebsitePagesKey.self] = newValue }
    }
}

/// The preview of a file and the push of a page, once per screen, outside its rows.
private struct WebsitePagesCore: ViewModifier {
    @ObservedObject var pages: WebsitePages
    @EnvironmentObject private var lock: AppLock
    @Environment(\.stackRouter) private var router

    func body(content: Content) -> some View {
        content
            .environment(\.websitePages, pages)
            .quickLookPreview($pages.previewURL)
            .onValueChange(of: pages.previewURL) { url in
                if url == nil { pages.removePreview() }
            }
            // A preview still open when the screen goes away keeps its file until it closes;
            // PreviewStore.sweep() removes what is left at sign-out and at the next launch.
            .onDisappear { if pages.previewURL == nil { pages.removePreview() } }
            .pushedDestination(isPresented: Binding(get: { pages.pushed != nil }, set: { if !$0 { pages.pushed = nil } })) {
                if let route = pages.pushed { AdminRouteScreen(route: route).environment(\.adminViaPages, true) }
            }
            .onAppear {
                pages.router = router
                pages.lockChanged(lock.locked)
            }
            .onValueChange(of: lock.locked) { pages.lockChanged($0) }
    }
}

/// With the core: the "done on the website" question for a row of one of the app's own screens
/// (a described page's screen has its own).
private struct WebsitePagesSteps: ViewModifier {
    @ObservedObject var pages: WebsitePages
    @Environment(\.openURL) private var openURL

    func body(content: Content) -> some View {
        content
            .modifier(WebsitePagesCore(pages: pages))
            .confirmationDialog(pages.website?.title ?? "",
                                isPresented: Binding(get: { pages.website != nil }, set: { if !$0 { pages.website = nil } }),
                                titleVisibility: .visible, presenting: pages.website) { step in
                if let url = step.url { Button(AdminRules.openWebsite) { pages.open(url, with: openURL) } }
                Button(step.url == nil ? "OK" : "Cancel", role: .cancel) {}
            } message: { step in
                Text(step.reason)
            }
            .sheet(item: $pages.webPage) { page in
                InAppWebView(url: page.url) { pages.webPage = nil }.ignoresSafeArea()
            }
    }
}

/// A screen that only has rows: the opener is kept here.
private struct WebsitePagesHost: ViewModifier {
    @StateObject private var pages = WebsitePages()
    func body(content: Content) -> some View { content.modifier(WebsitePagesSteps(pages: pages)) }
}

extension View {
    /// On a screen's list, once: its rows (WebsitePageLink) open website pages and files through it.
    func websitePages() -> some View { modifier(WebsitePagesHost()) }
    /// The same for a screen that owns its opener. `steps`: with the "done on the website"
    /// question (one of the app's own screens); a described page's screen has its own.
    @ViewBuilder func websitePages(_ pages: WebsitePages, steps: Bool = false) -> some View {
        if steps { modifier(WebsitePagesSteps(pages: pages)) } else { modifier(WebsitePagesCore(pages: pages)) }
    }
}

// MARK: - A row that opens a page

/// A row of one of the app's own screens that opens a website page in the app, or the file the
/// page answers with (a client's file as a ZIP, an invoice to print). Show it only when
/// `api.offersPage(<the page's permission>)`. Nothing on a screen without `.websitePages()`.
struct WebsitePageLink: View {
    let title: String
    let systemImage: String
    let page: String
    var query: [String: String] = [:]
    var part: String? = nil
    /// The row's whole name where the words drawn do not name the record ("Download invoice 1042").
    var spoken: String? = nil
    @Environment(\.websitePages) private var pages

    var body: some View {
        if let pages { Row(link: self, pages: pages) }
    }

    private struct Row: View {
        let link: WebsitePageLink
        @ObservedObject var pages: WebsitePages
        @EnvironmentObject private var api: API

        private var key: String {
            link.page + "?" + link.query.sorted { $0.key < $1.key }.map { "\($0.key)=\($0.value)" }.joined(separator: "&") + "#" + (link.part ?? "")
        }

        var body: some View {
            let waiting = pages.busy == key
            let name = link.spoken ?? link.title
            Button {
                pages.open(page: link.page, query: link.query, part: link.part, key: key, title: link.title, api: api)
            } label: {
                Label(waiting ? "Please wait…" : link.title, systemImage: link.systemImage)
                    .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .disabled(pages.busy != nil)
            .accessibilityLabel(name)
            .accessibilityInputLabels(link.spoken == nil ? [link.title] : [link.title, name])
            .accessibilityValue(waiting ? "Working" : "")
            if pages.errorKey == key, let error = pages.error { ErrorBanner(message: error) }
        }
    }
}

// MARK: - Reports, billing and more

/// The list of website pages this person may open, under the server's groups. The server has
/// already left out what the account may not open.
struct WebsitePagesView: View {
    @EnvironmentObject var api: API
    @State private var pages: [WebsitePageEntry]?
    @State private var loading = false
    @State private var error: String?

    var body: some View {
        // On the Mac a page opens on Return, a double-click or VO-Space, not when arrowed onto.
        OpeningList(WebsiteRoute.self) {
            if let error {
                ErrorBanner(message: error).listRowSeparator(.hidden)
                Button { Task { await load() } } label: {
                    Text("Try again").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                }
            }
            if let pages {
                if pages.isEmpty { Text(PageRules.noPages) }
                ScopedForEach("group", PageRules.groups(pages)) { group in
                    HeadedSection(group.title.isEmpty ? "Other" : group.title) {
                        ScopedForEach("page-\(group.title)", group.pages) { page in
                            // One stop: the title, then what the page is for.
                            OpenRow(value: WebsiteRoute(route: .page(id: page.id, query: [:], anchor: nil, part: nil, handOff: nil))) {
                                VStack(alignment: .leading, spacing: 3) {
                                    Text(page.title).font(.body.weight(.semibold))
                                    if !page.summary.isEmpty { Text(page.summary).font(.callout) }
                                }
                            }
                        }
                    }
                }
            } else if loading || error == nil {
                ProgressView("Reading the list of pages…")
            }
        }
        #if !os(macOS)
        // The Mac's stacks know this route already (RoutedStack); the iPhone's rows find their screen here.
        .routeDestination(for: WebsiteRoute.self) { AdminRouteScreen(route: $0.route).environment(\.adminViaPages, true) }
        #endif
        .navigationTitle(PageRules.menuTitle)
        .screenRefreshable { await load() }
        .task { await load() }
    }

    private func load() async {
        guard !loading else { return }
        loading = true
        let answer = await api.admin("pages")
        loading = false
        if answer.ok {
            error = nil
            pages = PageRules.parsePages(answer.reply)
        } else {
            showFormError(answer.message, in: &error)
        }
    }
}

// MARK: - A track named by a page

/// The app's own track screen for a link on a website page, which names the track only. A track
/// is opened through its client's record, so the person's active tracks are asked for to find
/// whose it is; a track that is not among them is offered on the website.
struct WebsiteTrackScreen: View {
    let trackId: Int
    @EnvironmentObject var api: API
    @Environment(\.openURL) private var openURL
    @State private var clientId: Int?
    @State private var error: String?
    @State private var webPage: WebPage?

    static let notHere = "That track is not among your active tracks, so it cannot be opened here. Open it on the website."

    var body: some View {
        Group {
            if let clientId {
                TrackByIdView(trackId: trackId, clientId: clientId)
            } else if let error {
                List {
                    ErrorBanner(message: error)
                    if let url = workflowURL(PageRules.trackPath(trackId)) {
                        Button {
                            let result = AdminWeb.open(url.absoluteString, with: openURL)
                            if let problem = result.problem { showFormError(problem, in: &self.error) } else { webPage = result.page }
                        } label: {
                            Text("Open the track on the website").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                        }
                        .accessibilityRemoveTraits(.isButton)
                        .accessibilityAddTraits(.isLink)
                    }
                }
                .navigationTitle("Track")
            } else {
                ProgressView("Loading track…")
            }
        }
        .task { if clientId == nil && error == nil { await load() } }
        .sheet(item: $webPage) { page in
            InAppWebView(url: page.url) { webPage = nil }.ignoresSafeArea()
        }
    }

    private func load() async {
        do {
            let r: TracksResponse = try await api.call("tracks")
            if let found = r.tracks.first(where: { $0.id == trackId }), let owner = found.clientId, owner > 0 {
                clientId = owner
            } else {
                showFormError(Self.notHere, in: &error)
            }
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}

// MARK: - The equipment label scanner (iPhone)

#if os(iOS)
import VisionKit
import AVFoundation

/// Whether a label can be scanned now, asking for the camera the first time.
@MainActor enum LabelScanning {
    /// Nil: the scanner can open. Otherwise the sentence that says why not.
    static func problem() async -> String? {
        guard DataScannerViewController.isSupported else { return PageRules.scanNotSupported }
        switch AVCaptureDevice.authorizationStatus(for: .video) {
        case .authorized: break
        case .notDetermined:
            if !(await AVCaptureDevice.requestAccess(for: .video)) { return PageRules.scanNoCamera }
        default: return PageRules.scanNoCamera
        }
        return DataScannerViewController.isAvailable ? nil : PageRules.scanNoCamera
    }
}

/// The scanner's sheet: Cancel first, the heading, one sentence of help, then the camera. The
/// first QR code that is one of this system's equipment labels ends it with the item's number;
/// any other code is said once to be not a label, and the camera keeps looking.
struct EquipmentLabelScanner: View {
    /// The item number read from a label.
    let read: (Int) -> Void
    @Environment(\.dismiss) private var dismiss
    @State private var refused: String?
    @State private var lastRefused = ""

    var body: some View {
        RoutedStack {
            VStack(alignment: .leading, spacing: 12) {
                Text(PageRules.scanHelp)
                    .font(.callout)
                    .fixedSize(horizontal: false, vertical: true)
                if let refused {
                    Text(refused)
                        .font(.callout.weight(.semibold))
                        .fixedSize(horizontal: false, vertical: true)
                }
                LabelCamera { code in found(code) }
                    .clipShape(RoundedRectangle(cornerRadius: 12))
                    .accessibilityElement()
                    .accessibilityLabel("Camera, looking for a label")
            }
            .padding()
            .navigationTitle(PageRules.scanTitle)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                // The first thing VoiceOver reaches on this screen.
                ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() } }
            }
        }
        .accessibilityAction(.escape) { dismiss() }
    }

    private func found(_ code: String) {
        if let id = PageRules.scanId(code) {
            read(id)
            dismiss()
            return
        }
        // The same code stays in view for many frames: it is said once.
        guard code != lastRefused else { return }
        lastRefused = code
        refused = PageRules.scanNotALabel
        announce(PageRules.scanNotALabel)
    }
}

/// VisionKit's scanner for QR codes. Only the text of a code is handed on; nothing is opened here.
private struct LabelCamera: UIViewControllerRepresentable {
    let found: (String) -> Void

    func makeCoordinator() -> Coordinator { Coordinator(found: found) }

    func makeUIViewController(context: Context) -> DataScannerViewController {
        let scanner = DataScannerViewController(recognizedDataTypes: [.barcode(symbologies: [.qr])], qualityLevel: .balanced,
                                                recognizesMultipleItems: false, isHighFrameRateTrackingEnabled: false,
                                                isGuidanceEnabled: true, isHighlightingEnabled: true)
        scanner.delegate = context.coordinator
        try? scanner.startScanning()
        return scanner
    }

    func updateUIViewController(_ scanner: DataScannerViewController, context: Context) {
        // Started again if the system stopped it (the camera was taken for a moment).
        if !scanner.isScanning { try? scanner.startScanning() }
    }

    static func dismantleUIViewController(_ scanner: DataScannerViewController, coordinator: Coordinator) {
        scanner.stopScanning()
    }

    @MainActor final class Coordinator: NSObject, DataScannerViewControllerDelegate {
        let found: (String) -> Void
        init(found: @escaping (String) -> Void) { self.found = found }

        func dataScanner(_ dataScanner: DataScannerViewController, didAdd addedItems: [RecognizedItem], allItems: [RecognizedItem]) {
            for item in addedItems {
                if case .barcode(let code) = item, let text = code.payloadStringValue { found(text) }
            }
        }
    }
}

/// On the Equipment screen: "Scan an equipment label". The label's item opens as the website's
/// equipment page shows a scanned item (its quick loan, return and service view). Where the
/// camera cannot be used that is said in words, with the Equipment page offered instead.
struct ScanEquipmentLabelRow: View {
    /// Asks the screen to show the scanner (the screen owns the sheet, and opens the item read).
    let scan: () -> Void
    @State private var problem: String?
    @State private var checking = false
    @Environment(\.websitePages) private var pages

    /// The row the opener reports on while the scanned item's page is asked for.
    static let key = "equipment-label"

    /// The scanner read a label: the item opens as the website's equipment page shows a
    /// scanned item. Nothing but the number came from the label.
    @MainActor static func open(item id: Int, with pages: WebsitePages, api: API) {
        pages.open(page: "equipment", query: ["scan": String(id)], part: nil, key: key, title: PageRules.scanTitle, api: api)
    }

    var body: some View {
        if let pages { row(pages) }
    }

    @ViewBuilder private func row(_ pages: WebsitePages) -> some View {
        ScanRow(pages: pages, key: Self.key) { press() }
        if let problem {
            Text(problem).font(.callout).fixedSize(horizontal: false, vertical: true)
            WebsitePageLink(title: PageRules.equipmentPageInstead, systemImage: "shippingbox", page: "equipment")
        }
    }

    private func press() {
        guard !checking else { return }
        checking = true
        Task {
            let why = await LabelScanning.problem()
            checking = false
            if let why {
                problem = why
                announce(why)
            } else {
                problem = nil
                scan()
            }
        }
    }

    /// The button, with the opener's state for the scanned item (waiting, or why it did not open).
    private struct ScanRow: View {
        @ObservedObject var pages: WebsitePages
        let key: String
        let press: () -> Void

        var body: some View {
            let waiting = pages.busy == key
            Button(action: press) {
                Label(waiting ? "Please wait…" : PageRules.scanButton, systemImage: "qrcode.viewfinder")
                    .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
            .disabled(pages.busy != nil)
            .accessibilityLabel(PageRules.scanButton)
            .accessibilityValue(waiting ? "Working" : "")
            if pages.errorKey == key, let error = pages.error { ErrorBanner(message: error) }
        }
    }
}
#endif
