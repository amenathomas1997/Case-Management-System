import SwiftUI
import WebKit

// A page of the website shown inside the Mac app (4.45.0): the user guide and the privacy
// policy, chosen in the sidebar or the Help menu, and a record link's page (the Dashboard, the
// Action center, the AI case briefing, Alerts), shown in a sheet of the window (MacWebSheet).
// Until now each opened in the default browser.
// Inside the app the page is under the app lock with everything else, is not kept in the
// browser's history, and its sign-in to the website is kept in memory only: it goes when the
// app quits and whenever the account changes or signs out.
//
// Only the website's own pages are shown here. A link to anywhere else, and anything the page
// wants to download, opens in the default browser.
//
// 4.45.0 (IC-6): what a page asks through the browser is now shown. A page's confirm(), alert()
// and prompt() and its file chooser had no one to show them, so WebKit answered each as if it
// had been refused: a button of the website that asks "Delete this?" did nothing at all here,
// and "Choose file" opened nothing. Each is now a dialog on the page's own window with named
// buttons (OK, Cancel) and the page's own words, and the file chooser is the Mac's own Open
// panel. Only for the website's own pages: anything else that asks is answered "no".

/// The website sign-in the pages share while the app is open, for one account.
@MainActor
enum MacWebSession {
    private static var owner = 0
    private static var store = WKWebsiteDataStore.nonPersistent()

    static func store(for userId: Int) -> WKWebsiteDataStore {
        if userId != owner {
            owner = userId
            store = .nonPersistent()
        }
        return store
    }
}

/// One page being shown: where it is, whether Back has anywhere to go, and what went wrong.
@MainActor
final class MacWebModel: NSObject, ObservableObject, WKNavigationDelegate, WKUIDelegate {
    @Published private(set) var canGoBack = false
    @Published private(set) var loading = true
    @Published private(set) var error: String?
    /// The page's own title, once it has one (the sheet's heading).
    @Published private(set) var pageTitle = ""
    let web: WKWebView
    private let home: URL
    private var watching: [NSKeyValueObservation] = []

    init(home: URL, userId: Int) {
        self.home = home
        let configuration = WKWebViewConfiguration()
        configuration.websiteDataStore = MacWebSession.store(for: userId)
        web = WKWebView(frame: .zero, configuration: configuration)
        super.init()
        web.navigationDelegate = self
        web.uiDelegate = self
        web.allowsBackForwardNavigationGestures = true
        // The page's words at the Text size chosen for the app (MacTextSize).
        web.pageZoom = MacTextSize.current.scale
        watching = [
            web.observe(\.canGoBack, options: [.new]) { [weak self] view, _ in
                MainActor.assumeIsolated { self?.canGoBack = view.canGoBack }
            },
            web.observe(\.isLoading, options: [.new]) { [weak self] view, _ in
                MainActor.assumeIsolated { self?.loading = view.isLoading }
            },
            web.observe(\.title, options: [.new]) { [weak self] view, _ in
                MainActor.assumeIsolated { self?.pageTitle = view.title ?? "" }
            },
        ]
        web.load(URLRequest(url: home))
    }

    func back() { web.goBack() }
    func reload() {
        error = nil
        if web.url == nil { web.load(URLRequest(url: home)) } else { web.reload() }
    }
    /// The page shown now, in the default browser.
    func openInBrowser() { NSWorkspace.shared.open(web.url ?? home) }

    /// A page of the website itself (https, the same host as the app's server).
    private func isOwnPage(_ url: URL) -> Bool { url.scheme == "https" && url.host == home.host }

    func webView(_ webView: WKWebView, decidePolicyFor navigationAction: WKNavigationAction,
                 decisionHandler: @escaping @MainActor (WKNavigationActionPolicy) -> Void) {
        guard let url = navigationAction.request.url else { decisionHandler(.cancel); return }
        if isOwnPage(url) || url.scheme == "about" {
            decisionHandler(.allow)
        } else {
            // Anywhere else (another site, mailto, tel) is the system's to open, and only when
            // the person followed a link: a page never sends anyone there by itself.
            if navigationAction.navigationType == .linkActivated { NSWorkspace.shared.open(url) }
            decisionHandler(.cancel)
        }
    }

    func webView(_ webView: WKWebView, decidePolicyFor navigationResponse: WKNavigationResponse,
                 decisionHandler: @escaping @MainActor (WKNavigationResponsePolicy) -> Void) {
        // What the page cannot show (a file to download) opens in the browser instead.
        if !navigationResponse.canShowMIMEType, let url = navigationResponse.response.url {
            NSWorkspace.shared.open(url)
            decisionHandler(.cancel)
        } else {
            decisionHandler(.allow)
        }
    }

    /// A link that asks for a new window: the website's own page is shown here, in this one.
    func webView(_ webView: WKWebView, createWebViewWith configuration: WKWebViewConfiguration,
                 for navigationAction: WKNavigationAction, windowFeatures: WKWindowFeatures) -> WKWebView? {
        if let url = navigationAction.request.url {
            if isOwnPage(url) { webView.load(URLRequest(url: url)) } else { NSWorkspace.shared.open(url) }
        }
        return nil
    }

    // MARK: What the page asks (IC-6)

    /// The page that asks is one of the website's own, and there is a window to ask in.
    private func askingWindow(_ frame: WKFrameInfo) -> NSWindow? {
        guard let url = frame.request.url ?? web.url, isOwnPage(url) else { return nil }
        return web.window
    }

    /// alert("…"): the page's words and OK.
    func webView(_ webView: WKWebView, runJavaScriptAlertPanelWithMessage message: String,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping @MainActor () -> Void) {
        guard let window = askingWindow(frame) else { completionHandler(); return }
        let alert = NSAlert()
        alert.messageText = Self.words(message, else: "The page has a message.")
        alert.addButton(withTitle: "OK")
        alert.beginSheetModal(for: window) { _ in MainActor.assumeIsolated { completionHandler() } }
    }

    /// confirm("…"): the page's question, OK and Cancel. Escape is Cancel.
    func webView(_ webView: WKWebView, runJavaScriptConfirmPanelWithMessage message: String,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping @MainActor (Bool) -> Void) {
        guard let window = askingWindow(frame) else { completionHandler(false); return }
        let alert = NSAlert()
        alert.messageText = Self.words(message, else: "The page asks you to confirm.")
        alert.addButton(withTitle: "OK")
        alert.addButton(withTitle: "Cancel")
        alert.beginSheetModal(for: window) { response in
            MainActor.assumeIsolated { completionHandler(response == .alertFirstButtonReturn) }
        }
    }

    /// prompt("…"): the page's question, a text box named by it, OK and Cancel.
    func webView(_ webView: WKWebView, runJavaScriptTextInputPanelWithPrompt prompt: String, defaultText: String?,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping @MainActor (String?) -> Void) {
        guard let window = askingWindow(frame) else { completionHandler(nil); return }
        let question = Self.words(prompt, else: "The page asks for some text.")
        let alert = NSAlert()
        alert.messageText = question
        alert.addButton(withTitle: "OK")
        alert.addButton(withTitle: "Cancel")
        let field = NSTextField(string: defaultText ?? "")
        field.frame = NSRect(x: 0, y: 0, width: 320, height: 24 * MacTextSize.current.scale)
        field.setAccessibilityLabel(question)
        alert.accessoryView = field
        alert.window.initialFirstResponder = field
        alert.beginSheetModal(for: window) { response in
            MainActor.assumeIsolated { completionHandler(response == .alertFirstButtonReturn ? field.stringValue : nil) }
        }
    }

    /// "Choose file" on a page: the Mac's own Open panel, on the page's window.
    func webView(_ webView: WKWebView, runOpenPanelWith parameters: WKOpenPanelParameters,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping @MainActor ([URL]?) -> Void) {
        guard let window = askingWindow(frame) else { completionHandler(nil); return }
        let panel = NSOpenPanel()
        panel.canChooseFiles = true
        panel.canChooseDirectories = parameters.allowsDirectories
        panel.allowsMultipleSelection = parameters.allowsMultipleSelection
        panel.prompt = "Choose"
        panel.message = parameters.allowsMultipleSelection ? "Choose the files for the page." : "Choose the file for the page."
        panel.beginSheetModal(for: window) { response in
            MainActor.assumeIsolated { completionHandler(response == .OK ? panel.urls : nil) }
        }
    }

    /// The page's own words, kept to a length a dialog can show; `fallback` when it sent none.
    private static func words(_ text: String, else fallback: String) -> String {
        let trimmed = text.trimmingCharacters(in: .whitespacesAndNewlines)
        if trimmed.isEmpty { return fallback }
        return trimmed.count > 600 ? String(trimmed.prefix(600)) + "…" : trimmed
    }

    func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        failed(error)
    }

    func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: Error) {
        failed(error)
    }

    private func failed(_ error: Error) {
        // Stopped by the person or by a link opened elsewhere: not a failure.
        if (error as NSError).code == NSURLErrorCancelled { return }
        let message = "The page could not be loaded. Check your connection, then choose Reload."
        self.error = message
        announce(message)
    }
}

private struct MacWebContent: NSViewRepresentable {
    let web: WKWebView
    /// 4.45.0 (W13): under the app lock the page is hidden as a view, which also takes it out of
    /// what VoiceOver can read and what a click can reach. The lock's cover hides the SwiftUI
    /// screens under it, and that does not reach a web view by itself.
    var hidden = false
    func makeNSView(context: Context) -> WKWebView { web.isHidden = hidden; return web }
    func updateNSView(_ view: WKWebView, context: Context) { if view.isHidden != hidden { view.isHidden = hidden } }
}

/// A website page chosen in the sidebar or the Help menu, shown in the window: its name as a
/// heading, Back, Reload and Open in your browser as buttons (and in the Actions menu), then
/// the page itself, which VoiceOver and the keyboard read as they read a page in Safari.
struct MacWebPageView: View {
    let page: MacWebPage
    let title: String
    @EnvironmentObject private var api: API

    var body: some View {
        if let url = page.url {
            MacWebPageShown(title: title, model: MacWebModel(home: url, userId: api.userId))
        } else {
            Text("The \(title.lowercased()) is a page of the website, and this app has no website address for it.")
                .padding(24)
                .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
                .navigationTitle(title)
        }
    }
}

private struct MacWebPageShown: View {
    let title: String
    @StateObject private var model: MacWebModel
    @EnvironmentObject private var lock: AppLock

    init(title: String, model: @autoclosure @escaping () -> MacWebModel) {
        self.title = title
        _model = StateObject(wrappedValue: model())
    }

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            HStack(spacing: 12) {
                Text(title).font(.title2.bold()).accessibilityAddTraits(.isHeader)
                Spacer()
                // Bordered and `.largeTarget` (4.45.0): 44 points or more at the larger Text sizes.
                Group {
                    Button("Back in the page") { model.back() }.disabled(!model.canGoBack)
                    Button("Reload") { model.reload() }
                    Button("Open in your browser") { model.openInBrowser() }
                }
                .buttonStyle(.bordered)
                .controlSize(.largeTarget)
            }
            .padding(.horizontal, 16)
            .padding(.vertical, 10)
            if let error = model.error {
                Text(error).padding(.horizontal, 16).padding(.bottom, 10)
            }
            Divider()
            MacWebContent(web: model.web, hidden: lock.locked)
                .accessibilityLabel(title)
        }
        .navigationTitle(title)
        // Go › Back (Command-[) goes back in the page while it has a page to go back to (W1).
        .macBackAction(canGoBack: model.canGoBack) { model.back() }
        .macCommands([
            MacCommand("Back in the Page", enabled: model.canGoBack) { model.back() },
            MacCommand("Reload the Page") { model.reload() },
            MacCommand("Open the Page in Your Browser") { model.openInBrowser() },
        ])
    }
}

/// A record link's page (4.45.0): a sheet of the app's window with the page's own title as its
/// heading, Back in the page, Reload, Open in your browser and Done as buttons, then the page.
/// Escape or Done closes it. The same rules as the pages above: the website's own pages only,
/// its sign-in kept in memory, a link to anywhere else in the default browser.
struct MacWebSheet: View {
    let onDone: @MainActor () -> Void
    @StateObject private var model: MacWebModel

    init(url: URL, userId: Int, onDone: @escaping @MainActor () -> Void) {
        self.onDone = onDone
        _model = StateObject(wrappedValue: MacWebModel(home: url, userId: userId))
    }

    private var title: String { model.pageTitle.isEmpty ? "Website page" : model.pageTitle }

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            // The heading wraps above the buttons at the larger Text sizes.
            ViewThatFits(in: .horizontal) {
                HStack(spacing: 12) { MacSheetTitle(title); Spacer(); buttons }
                VStack(alignment: .leading, spacing: 8) { MacSheetTitle(title); HStack(spacing: 12) { buttons } }
            }
            .padding(.horizontal, 16)
            .padding(.vertical, 10)
            if let error = model.error {
                Text(error).padding(.horizontal, 16).padding(.bottom, 10)
            }
            Divider()
            MacWebContent(web: model.web)
                .accessibilityLabel(title)
        }
        .frame(minWidth: 640, idealWidth: 860, minHeight: 420, idealHeight: MacFormSize.idealHeight)
        // 4.45.0 (W1): while this sheet is in front, Go › Back (Command-[) is "Back in the page",
        // and is off at the page's first page. It used to pop the screen under the sheet.
        .macBackAction(canGoBack: model.canGoBack) { model.back() }
    }

    // Bordered and `.largeTarget`, so they are 44 points or more at the larger Text sizes.
    @ViewBuilder private var buttons: some View {
        Group {
            Button("Back in the page") { model.back() }.disabled(!model.canGoBack)
            Button("Reload") { model.reload() }
            Button("Open in your browser") { model.openInBrowser() }
            Button("Done") { onDone() }.keyboardShortcut(.cancelAction)
        }
        .buttonStyle(.bordered)
        .controlSize(.largeTarget)
    }
}
