import SwiftUI
#if os(macOS)
import AppKit
#endif

// 4.44.0: lists that open a row only when asked, on the Mac.
//
// On the Mac a SwiftUI List is a table, and a NavigationLink row in it opens as soon as it is
// *selected*: by a click, an arrow key, or the VoiceOver cursor (keyboard focus follows it). A
// VoiceOver or keyboard user arrowing into Clients was taken straight into the first client and
// could never read the list (WCAG 3.2.1 On Focus, 2.1.1 Keyboard).
//
// The pieces below keep each iPhone screen exactly as it was (a plain NavigationStack and
// NavigationLink rows), and on the Mac:
//   - RoutedStack is the section's NavigationStack, driven by a StackRouter (a NavigationPath).
//   - OpeningList<V> is a List whose rows are selected by arrowing and opened by Return,
//     double-click or VoiceOver's press (VO-Space), never by being selected.
//   - OpenRow(value:) is a row that opens `value` through the stack's navigationDestination(for:).
//   - Go › Back (Command-[) goes one step back in the window in front (MacBack).
//
// 4.45.0: the controls inside a row (W2, MC5). A Mac list is one Tab stop: Tab never went to a
// button, a switch, a pop-up menu or a link inside a row unless the person had turned on
// "Keyboard navigation" in System Settings, so without VoiceOver a row's Edit, Delete, Move or
// Publish could not be reached from the keyboard at all. One mechanism now serves every list of
// the app (MacRowKeys, ios/Mac/MacRowKeys.swift; no screen had to change):
//   - Tab from a list goes to the first control of the selected row (or of the nearest row on
//     screen that has one), and a ring is drawn round it;
//   - Tab and Shift-Tab, or Right and Left, move along the row's controls; Down and Up go to the
//     row below or above that has controls; Space or Return presses the control;
//   - Tab after the row's last control leaves the list; Shift-Tab before its first, or Escape,
//     goes back to the rows.
// It finds a row's controls through the row's accessibility elements, so it needs nothing from
// a screen. The one thing a row type must do is say when the row itself is the "button": OpenRow,
// ChoiceRow and the sidebar's rows carry MacRowKeys.rowIdentifier, so the row (opened with
// Return) is not taken for one of its controls. While VoiceOver runs the mechanism is off:
// VoiceOver reaches a row's controls itself (VO-Right) and presses them (VO-Space).
// Rules for screens:
//   - Register destinations with .navigationDestination(for: Route.self) on the List (or other
//     view outside the rows), never inside a row or another lazy container.
//   - A route that needs data from the screen (a closure to reload, a name) is an enum case
//     with associated values that are Hashable; build the destination view in the switch.
//   - A button inside a row that opens a screen calls `router.open(route)` on the Mac
//     (StackRouter from the environment) and stays a NavigationLink on the iPhone, or uses
//     OpenButton below.

/// The stack's router, if the view is inside a RoutedStack. A view shown in a plain
/// NavigationStack has none: OpenRow and OpenButton then fall back to NavigationLink(value:)
/// (which still opens through navigationDestination(for:)), so nothing crashes.
private struct StackRouterKey: EnvironmentKey { static let defaultValue: StackRouter? = nil }
extension EnvironmentValues {
    var stackRouter: StackRouter? {
        get {
            #if os(macOS)
            // 4.44.1: inside a NavigationSplitView the environment set on a NavigationStack does
            // not reach the screens it pushes (the client record had no router, so its rows fell
            // back to links that opened when VoiceOver selected them). routeDestination hands the
            // router on; a screen pushed another way uses the front stack's.
            self[StackRouterKey.self] ?? FrontRouter.current
            #else
            self[StackRouterKey.self]
            #endif
        }
        set { self[StackRouterKey.self] = newValue }
    }
}

#if os(macOS)
/// The router of the stack in front (the one shown last: a sheet's is in front of its window's).
enum FrontRouter {
    nonisolated(unsafe) static weak var current: StackRouter?
}

/// navigationDestination(for:) that hands the stack's router to the screen it builds.
private struct RoutedDestination<V: Hashable, D: View>: ViewModifier {
    @Environment(\.stackRouter) private var router
    let destination: (V) -> D
    func body(content: Content) -> some View {
        content.navigationDestination(for: V.self) { value in
            destination(value).environment(\.stackRouter, router)
        }
    }
}
#endif

/// Where the screens of a route type are built (`routeDestination(for:)`). On the Mac it is the
/// stack's navigationDestination(for:). On the iPhone the screens stay pushed exactly as before
/// 4.44.0, by NavigationLinks with a destination (closure links): OpenRow and OpenButton find the
/// screen here. A value pushed onto an iPhone stack from inside a screen that a closure link
/// opened would pop that screen, or find no destination.
struct RouteResolvers {
    fileprivate var builders: [ObjectIdentifier: (AnyHashable) -> AnyView] = [:]
    func screen<V: Hashable>(for value: V) -> AnyView? { builders[ObjectIdentifier(V.self)]?(AnyHashable(value)) }
    func has<V: Hashable>(_ type: V.Type) -> Bool { builders[ObjectIdentifier(type)] != nil }
}
private struct RouteResolversKey: EnvironmentKey { static let defaultValue = RouteResolvers() }
extension EnvironmentValues {
    var routeResolvers: RouteResolvers {
        get { self[RouteResolversKey.self] }
        set { self[RouteResolversKey.self] = newValue }
    }
}

extension View {
    /// navigationDestination(for:) for value links the iPhone already had before 4.44.0 (a
    /// client's id): unchanged on the iPhone; on the Mac the screen is handed the stack's router.
    @ViewBuilder func valueDestination<V: Hashable, D: View>(for type: V.Type,
                                                            @ViewBuilder destination: @escaping (V) -> D) -> some View {
        #if os(macOS)
        modifier(RoutedDestination(destination: destination))
        #else
        navigationDestination(for: type, destination: destination)
        #endif
    }

    /// routeDestination for a route only the Mac uses (4.45.0): the iPhone keeps a closure link
    /// there, so it gets nothing.
    @ViewBuilder func macRouteDestination<V: Hashable, D: View>(for type: V.Type,
                                                               @ViewBuilder destination: @escaping (V) -> D) -> some View {
        #if os(macOS)
        modifier(RoutedDestination(destination: destination))
        #else
        self
        #endif
    }

    /// The screens for a route type. Put it on the List (or another view around the rows),
    /// never inside a row. Mac: navigationDestination(for:). iPhone: closure links in the rows.
    @ViewBuilder func routeDestination<V: Hashable, D: View>(for type: V.Type,
                                                            @ViewBuilder destination: @escaping (V) -> D) -> some View {
        #if os(macOS)
        modifier(RoutedDestination(destination: destination))
        #else
        // The value destination too, so a row that can't see the resolvers (a screen pushed
        // further on) still opens its screen rather than nothing.
        navigationDestination(for: type, destination: destination)
            .transformEnvironment(\.routeResolvers) { r in
                r.builders[ObjectIdentifier(type)] = { value in
                    if let v = value.base as? V { return AnyView(destination(v)) }
                    return AnyView(EmptyView())
                }
            }
        #endif
    }
}

/// The path of one navigation stack. On the iPhone it is present but not bound to the stack
/// (the iPhone keeps its NavigationLinks), so call `open` only on the Mac or through OpenButton.
@MainActor final class StackRouter: ObservableObject {
    @Published var path = NavigationPath()
    func open<V: Hashable>(_ value: V) { path.append(value) }
    var canGoBack: Bool { !path.isEmpty }
    func back() { if !path.isEmpty { path.removeLast() } }
    func toRoot() { if !path.isEmpty { path.removeLast(path.count) } }
}

/// A section's (or sheet's) NavigationStack. Use it wherever a screen that the Mac shows has
/// `NavigationStack { … }` today.
struct RoutedStack<Content: View>: View {
    @StateObject private var router = StackRouter()
    private let content: Content
    init(@ViewBuilder content: () -> Content) { self.content = content() }

    var body: some View {
        #if os(macOS)
        // 4.49.0: every stack can open a website page, and the screens a page links to
        // (WebsiteRoute, WebsitePages.swift): registered here once, at the stack's root, so a
        // page opens from any screen and Go › Back knows of it.
        NavigationStack(path: $router.path) {
            content.navigationDestination(for: WebsiteRoute.self) { value in
                AdminRouteScreen(route: value.route)
                    .environment(\.adminViaPages, true)
                    .environment(\.stackRouter, router)
            }
            // 4.49.0: and a casework screen (a note's earlier versions, practice updates, a new
            // invoice: CaseworkRoute, CaseworkViews.swift), opened by a button inside a row.
            .navigationDestination(for: CaseworkRoute.self) { route in
                CaseworkRouteScreen(route: route).environment(\.stackRouter, router)
            }
        }
            .environment(\.stackRouter, router)
            .modifier(MacBackTarget(router: router))
        #else
        NavigationStack { content }
        #endif
    }
}

/// A List whose rows (OpenRow, tagged with a value of type V) are selected by arrowing and
/// opened by Return, double-click or VoiceOver's press. On the iPhone, a plain List.
/// Selection stays on the row after Back, so focus comes back to the row that was opened.
struct OpeningList<V: Hashable, Content: View>: View {
    @Environment(\.stackRouter) private var router
    @State private var selection: V?
    private let content: Content
    init(_ type: V.Type, @ViewBuilder content: () -> Content) { self.content = content() }

    var body: some View {
        #if os(macOS)
        List(selection: $selection) { content }
            .contextMenu(forSelectionType: V.self, menu: { _ in EmptyView() },
                         primaryAction: { values in if let v = values.first { router?.open(v) } })
            .modifier(MacListSelection(selection: selection))
        #else
        List { content }
        #endif
    }
}

/// A row of an OpeningList that opens `value`. VoiceOver reads its parts as one item, a button.
/// On the iPhone it is the NavigationLink(value:) it always was.
struct OpenRow<V: Hashable, Label: View>: View {
    private let value: V
    private let label: Label
    #if os(macOS)
    @Environment(\.stackRouter) private var router
    #else
    @Environment(\.routeResolvers) private var routes
    #endif
    init(value: V, @ViewBuilder label: () -> Label) { self.value = value; self.label = label() }

    var body: some View {
        #if os(macOS)
        if let router {
        label
            .frame(maxWidth: .infinity, alignment: .leading)
            .contentShape(Rectangle())
            .accessibilityElement(children: .combine)
            .accessibilityAddTraits(.isButton)
            .accessibilityAction { router.open(value) }
            // Opened with Return, so not one of the row's own controls (MacRowKeys).
            .accessibilityIdentifier(MacRowKeys.rowIdentifier)
            .modifier(MacRowHighlight(value: AnyHashable(value)))
            .tag(value)
        } else {
            NavigationLink(value: value) { label }
        }
        #else
        if routes.has(V.self) { NavigationLink { routes.screen(for: value) } label: { label } }
        else { NavigationLink(value: value) { label } }
        #endif
    }
}

/// A button (not a whole row) that opens `value`: inside a row with other controls, or
/// outside a List. On the iPhone, a NavigationLink(value:).
struct OpenButton<V: Hashable, Label: View>: View {
    private let value: V
    private let label: Label
    #if os(macOS)
    @Environment(\.stackRouter) private var router
    #else
    @Environment(\.routeResolvers) private var routes
    #endif
    init(value: V, @ViewBuilder label: () -> Label) { self.value = value; self.label = label() }

    var body: some View {
        #if os(macOS)
        if let router { Button { router.open(value) } label: { label } } else { NavigationLink(value: value) { label } }
        #else
        if routes.has(V.self) { NavigationLink { routes.screen(for: value) } label: { label } }
        else { NavigationLink(value: value) { label } }
        #endif
    }
}

/// A list to choose one thing from, after which the screen closes (the client chooser, the goal
/// templates), 4.45.0 (MC5). Its rows were plain buttons in a List: on the Mac a List is a
/// table, the arrow keys stopped on none of its rows, and Tab does not reach a button inside a
/// table row, so without VoiceOver nothing in it could be chosen from the keyboard. On the Mac
/// its ChoiceRows are now selected by arrowing and chosen by Return, a click or VoiceOver's
/// press, as rows are opened in an OpeningList. On the iPhone: the List of buttons it was.
struct ChoosingList<V: Hashable, Content: View>: View {
    @State private var highlighted: V?
    private let choose: (V) -> Void
    private let content: Content
    init(_ type: V.Type, choose: @escaping (V) -> Void, @ViewBuilder content: () -> Content) {
        self.choose = choose
        self.content = content()
    }

    var body: some View {
        #if os(macOS)
        List(selection: $highlighted) { content }
            .contextMenu(forSelectionType: V.self, menu: { _ in EmptyView() },
                         primaryAction: { values in if let value = values.first { choose(value) } })
            .environment(\.chooseRow, ChooseRow { value in if let value = value.base as? V { choose(value) } })
            .modifier(MacListSelection(selection: highlighted))
        #else
        List { content }
            .environment(\.chooseRow, ChooseRow { value in if let value = value.base as? V { choose(value) } })
        #endif
    }
}

/// What a ChoosingList does with the row chosen.
struct ChooseRow { let action: (AnyHashable) -> Void }
private struct ChooseRowKey: EnvironmentKey { static let defaultValue = ChooseRow { _ in } }
extension EnvironmentValues {
    var chooseRow: ChooseRow {
        get { self[ChooseRowKey.self] }
        set { self[ChooseRowKey.self] = newValue }
    }
}

/// One choice of a ChoosingList. `selected`: the choice in force now (said as selected).
struct ChoiceRow<V: Hashable, Label: View>: View {
    @Environment(\.chooseRow) private var chooseRow
    private let value: V
    private let selected: Bool
    private let label: Label
    init(value: V, selected: Bool = false, @ViewBuilder label: () -> Label) {
        self.value = value
        self.selected = selected
        self.label = label()
    }

    var body: some View {
        #if os(macOS)
        label
            .frame(maxWidth: .infinity, alignment: .leading)
            .contentShape(Rectangle())
            .simultaneousGesture(TapGesture().onEnded { chooseRow.action(AnyHashable(value)) })
            .accessibilityElement(children: .combine)
            .accessibilityAddTraits(selected ? [.isButton, .isSelected] : .isButton)
            .accessibilityAction { chooseRow.action(AnyHashable(value)) }
            // Chosen with Return, so not one of the row's own controls (MacRowKeys).
            .accessibilityIdentifier(MacRowKeys.rowIdentifier)
            .modifier(MacRowHighlight(value: AnyHashable(value)))
            .tag(value)
        #else
        Button { chooseRow.action(AnyHashable(value)) } label: { label }
            .accessibilityAddTraits(selected ? .isSelected : [])
        #endif
    }
}

/// A List section whose title is a heading on both platforms (on the Mac a List's section
/// titles are not headings, so VO-Command-H could not jump between them).
struct HeadedSection<Content: View>: View {
    private let title: String
    private let content: Content
    init(_ title: String, @ViewBuilder content: () -> Content) { self.title = title; self.content = content() }
    var body: some View {
        #if os(macOS)
        // 4.45.0: at the Text size chosen. macOS draws a list's section title at its own small
        // size whatever font the list is given, so a heading stayed at 11 points beside rows at
        // 175 percent (measured in the running app). At Standard it is the system's own.
        Section { content } header: { Text(title).font(MacTextSize.sectionHeading).accessibilityAddTraits(.isHeader) }
        #else
        Section { content } header: { Text(title).accessibilityAddTraits(.isHeader) }
        #endif
    }
}

/// A sheet's name, shown and read as a heading at the top of the sheet on the Mac, where a
/// sheet has no title bar and `.navigationTitle` is never drawn or spoken. Nothing on the iPhone.
struct MacSheetTitle: View {
    let title: String
    init(_ title: String) { self.title = title }
    var body: some View {
        #if os(macOS)
        Text(title).font(.title2.bold()).accessibilityAddTraits(.isHeader)
        #endif
    }
}

#if os(macOS)
/// The selected row of the list a row is in, and whether that list has the keyboard (4.45.0).
struct MacRowSelection: Equatable {
    var value: AnyHashable?
    var focused = false
}
private struct MacRowSelectionKey: EnvironmentKey { static let defaultValue = MacRowSelection() }
extension EnvironmentValues {
    var macRowSelection: MacRowSelection {
        get { self[MacRowSelectionKey.self] }
        set { self[MacRowSelectionKey.self] = newValue }
    }
}

/// On the List of an OpeningList or ChoosingList: tells its rows which one is selected and
/// whether the list has the keyboard, so each draws its own highlight (MacRowHighlight).
private struct MacListSelection<V: Hashable>: ViewModifier {
    let selection: V?
    @FocusState private var focused: Bool
    @Environment(\.controlActiveState) private var active
    func body(content: Content) -> some View {
        content
            .focused($focused)
            .environment(\.macRowSelection,
                         MacRowSelection(value: selection.map { AnyHashable($0) }, focused: focused && active == .key))
    }
}

/// 4.45.0 (W4): the highlight of the selected row of an OpeningList or ChoosingList, drawn by
/// the row itself so that every line of it reaches 7:1.
///
/// The system's highlight could not: it fills the row with the accent colour and turns only the
/// system's own text styles white. The app's second-level text is a fixed colour (#45454F), which
/// stayed dark on the blue: 1.73:1, measured from the drawn pixels, on the very lines a person
/// reads to choose a goal template. White on that blue is itself only 4.19:1 measured (5.5:1 by
/// the colour values), and a selected row in a list without the keyboard (grey fill) left the
/// second line at 5.54:1.
///
/// The row now draws its highlight in place of the system's:
///   - the list has the keyboard: a dark navy fill (#14213D) with the row's content shown in its
///     dark-appearance colours, in the light and the dark appearance alike. Measured from the
///     pixels: first line 13.7:1, second line 9.8:1, red text 8.7:1. By the colour values: white
///     16.0:1, #D1D1D6 10.5:1, #FFB0A9 9.1:1. In the dark appearance, where the list behind is
///     dark too, a 2 point white outline marks the row (16:1 against the fill).
///   - the list does not have the keyboard (or the window is behind another): the row keeps the
///     list's plain background and its usual colours (the same contrast as every other row, 7:1 or
///     more) inside a 2 point outline in the text colour (12:1 or more against the background).
/// So the selected row is never told apart by colour alone, and the difference between "the
/// list has the keyboard" and "it does not" stays visible (WCAG 1.4.1, 1.4.6, 1.4.11, 2.4.7).
struct MacRowHighlight: ViewModifier {
    let value: AnyHashable
    @Environment(\.macRowSelection) private var selection
    @Environment(\.colorScheme) private var scheme
    /// #14213D.
    static let fill = Color(.sRGB, red: 0x14 / 255.0, green: 0x21 / 255.0, blue: 0x3D / 255.0, opacity: 1)

    func body(content: Content) -> some View {
        let selected = selection.value == value
        let keyboard = selected && selection.focused
        // One path for every state, so a row's own state is kept as the selection moves.
        content
            .environment(\.colorScheme, keyboard ? .dark : scheme)
            .listRowBackground(selected ? MacRowFill(keyboard: keyboard, dark: scheme == .dark) : nil)
    }
}

/// The selected row's background (MacRowHighlight).
private struct MacRowFill: View {
    let keyboard: Bool
    let dark: Bool
    var body: some View {
        RoundedRectangle(cornerRadius: 5)
            .fill(keyboard ? MacRowHighlight.fill : Color(nsColor: .controlBackgroundColor))
            .overlay(RoundedRectangle(cornerRadius: 5)
                .strokeBorder(keyboard ? Color.white : Color.primary, lineWidth: keyboard && !dark ? 0 : 2))
    }
}

/// Tells a view which window it is in (a section's stack is in the app's window, a sheet's
/// stack in the sheet), and again when that changes.
private struct MacWindowOf: NSViewRepresentable {
    let found: @MainActor (NSWindow) -> Void
    func makeNSView(context: Context) -> NSView { Reader(found: found) }
    func updateNSView(_ view: NSView, context: Context) {}
    final class Reader: NSView {
        let found: @MainActor (NSWindow) -> Void
        init(found: @escaping @MainActor (NSWindow) -> Void) {
            self.found = found
            super.init(frame: .zero)
        }
        required init?(coder: NSCoder) { fatalError("not used") }
        override func viewDidMoveToWindow() {
            super.viewDidMoveToWindow()
            // Leaving a window (a sheet closing) is not reported: until the view is gone it
            // still counts as that sheet's, never as the app's window's. Told on the next turn
            // of the run loop: this is called while SwiftUI is building the view.
            guard let window else { return }
            DispatchQueue.main.async { [found] in MainActor.assumeIsolated { found(window) } }
        }
    }
}

/// Go › Back (Command-[) and a screen's own Back: one step back in the window in front.
///
/// 4.45.0 (W1): "in front" is now the window the person is looking at: the app's window, or the
/// sheet on top of it (the last sheet, when a sheet has a sheet). Until now Back popped the
/// stack that was shown last, whatever was over it. A confirmation ("not saved yet"), an alert
/// and a website page shown in a sheet have no stack of their own, so Command-[ pressed while
/// one was up popped the screen underneath: pressed twice on a form with unsaved changes it
/// discarded them (the second press went past the question), and in a website page it threw
/// away the screen under the page. Back is now off unless the window in front has something to
/// go back to: a stack of screens, or a website page's own history (`macBackAction`).
@MainActor final class MacBack: ObservableObject {
    static let shared = MacBack()
    @Published private(set) var canGoBack = false
    /// How many sheets are open on the app's window, one on another (the menus follow it).
    @Published private(set) var sheetDepth = 0

    private struct Target {
        let id: UUID
        weak var router: StackRouter?
        /// A website page's own Back (no router).
        var can: (@MainActor () -> Bool)?
        var go: (@MainActor () -> Void)?
    }
    private var targets: [Target] = []
    /// The window each stack or page is in, by its id (told by MacWindowOf, before or after the
    /// stack itself appears).
    private final class WindowBox { weak var window: NSWindow?; init(_ window: NSWindow) { self.window = window } }
    private var windows: [UUID: WindowBox] = [:]
    private var observers: [NSObjectProtocol] = []

    private init() {
        let center = NotificationCenter.default
        observers = [
            // A sheet, alert or confirmation is about to cover the window: Back is off at once,
            // and is worked out again once the sheet is up (its own stack may then be in front).
            center.addObserver(forName: NSWindow.willBeginSheetNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated {
                    guard let self else { return }
                    if self.canGoBack { self.canGoBack = false }
                    self.opening += 1
                    Task { @MainActor in
                        try? await Task.sleep(nanoseconds: 50_000_000)
                        self.opening -= 1
                        self.refresh()
                    }
                }
            },
            center.addObserver(forName: NSWindow.didEndSheetNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated {
                    self?.refresh()
                    Task { @MainActor in self?.refresh() }
                }
            },
        ]
    }
    /// Sheets that are on their way up (between "will begin" and being attached).
    private var opening = 0

    func add(_ id: UUID, _ router: StackRouter) {
        targets.removeAll { $0.id == id }
        targets.append(Target(id: id, router: router))
        refresh()
    }
    /// A website page's own history as what Back does (MacWebView).
    func add(_ id: UUID, can: @escaping @MainActor () -> Bool, go: @escaping @MainActor () -> Void) {
        targets.removeAll { $0.id == id }
        targets.append(Target(id: id, can: can, go: go))
        refresh()
    }
    func setWindow(_ id: UUID, _ window: NSWindow) {
        windows = windows.filter { $0.value.window != nil }
        windows[id] = WindowBox(window)
        refresh()
    }
    func remove(_ id: UUID) { targets.removeAll { $0.id == id }; refresh() }

    /// The window in front: the app's window, or the sheet on top of it.
    var frontWindow: NSWindow? {
        guard var window = MacMainWindow.shared.window else { return nil }
        while let sheet = window.attachedSheet { window = sheet }
        return window
    }
    /// A sheet, alert or confirmation is open on the app's window (or is just opening).
    var sheetInFront: Bool { opening > 0 || MacMainWindow.shared.window?.attachedSheet != nil }

    /// Whether a target belongs to `window`. One that has not been told its window yet counts as
    /// the app's own window, never as a sheet; one whose window is gone belongs nowhere.
    private func belongs(_ target: Target, to window: NSWindow?) -> Bool {
        if let box = windows[target.id] { return box.window != nil && box.window === window }
        return window === MacMainWindow.shared.window
    }
    /// Whether the stack of screens in `window` (the app's window when nil) has a screen to go
    /// back to, whatever is in front of it now.
    func stackCanGoBack(in window: NSWindow?) -> Bool {
        let window = window ?? MacMainWindow.shared.window
        return targets.last(where: { $0.router != nil && belongs($0, to: window) })?.router?.canGoBack ?? false
    }

    /// What Back acts on, in the window in front: a website page that has a page to go back to,
    /// otherwise the window's stack of screens. Nil while a sheet that has neither is in front.
    private var front: Target? {
        guard answering != nil || opening == 0 else { return nil }
        let window = answering?.window ?? frontWindow
        let own = targets.filter { belongs($0, to: window) }
        return own.last(where: { $0.router == nil && can($0) }) ?? own.last(where: { $0.router != nil }) ?? own.last
    }
    private func can(_ target: Target) -> Bool { target.router?.canGoBack ?? target.can?() ?? false }

    func refresh() {
        let now = front.map { can($0) } ?? false
        if canGoBack != now { canGoBack = now }
        var depth = 0
        var window = MacMainWindow.shared.window
        while let sheet = window?.attachedSheet { depth += 1; window = sheet }
        if sheetDepth != depth { sheetDepth = depth }
        // A screen pushed without being handed a router uses the stack in front.
        FrontRouter.current = front?.router ?? targets.last(where: { $0.router != nil })?.router
    }

    /// Set while "Discard changes" runs: the window the question was asked about. The question
    /// itself is still the sheet in front at that moment, and Back must act on the window under
    /// it, as it was asked to before the question went up.
    private struct Answering { weak var window: NSWindow? }
    private var answering: Answering?
    func whileAnswering(for window: NSWindow?, _ action: @MainActor () -> Void) {
        answering = Answering(window: window)
        action()
        answering = nil
        refresh()
    }

    /// One step back in the window in front; nothing when it has nowhere to go back to.
    func back() {
        guard let target = front, can(target) else { refresh(); return }
        if let router = target.router { router.back() } else { target.go?() }
        refresh()
    }
    /// Choosing the section already shown goes back to its first screen (the app's window's
    /// stack; never called with a sheet open).
    func toRoot() {
        let main = MacMainWindow.shared.window
        targets.last(where: { $0.router != nil && belongs($0, to: main) })?.router?.toRoot()
        refresh()
    }
}

/// 4.45.0 (MC4): changes not yet saved on a screen (a pushed screen or a section's first screen;
/// a sheet's form has its own Cancel, which asks). Go › Back, the toolbar's Back, the Go menu's
/// sections, Command-1 to 5, Search and the sidebar used to leave such a screen and drop what
/// was typed without a word. They now go through `leaving`, which asks first. A screen says it
/// holds unsaved changes with `.macUnsavedChanges`.
///
/// W1: the question is never skipped. While any sheet, alert or confirmation is in front
/// (the question itself included) Back does nothing unless that sheet has its own stack of
/// screens, and then it asks about that stack's screen; a section is never changed under a sheet
/// while a screen holds unsaved changes.
@MainActor final class MacUnsaved: ObservableObject {
    static let shared = MacUnsaved()
    struct Item {
        let id: UUID
        var what: String
        /// The screen is the one shown (not under another pushed screen).
        var visible: Bool
        /// The screen's own "not saved yet" question for Back (Save, Discard, Keep editing).
        var askBack: (@MainActor () -> Void)?
        /// The window the screen is in (the app's window when not yet known).
        weak var window: NSWindow?
        var hasWindow = false
    }
    private var items: [Item] = []
    /// The question is up (MacMainView shows it).
    @Published var asking = false
    /// What the question names: "your changes to this assessment".
    @Published private(set) var what = ""
    private var pending: (@MainActor () -> Void)?

    /// A screen has changes (or its words for them changed). It keeps its place in the order.
    fileprivate func add(_ item: Item) {
        var new = item
        if let window = windows[item.id]?.window { new.window = window; new.hasWindow = true }
        if let i = items.firstIndex(where: { $0.id == item.id }) { items[i] = new } else { items.append(new) }
    }
    func setVisible(_ id: UUID, _ visible: Bool) {
        if let i = items.firstIndex(where: { $0.id == id }) { items[i].visible = visible }
    }
    /// The window of a screen that uses `.macUnsavedChanges`, known before it has changes.
    fileprivate func setWindow(_ id: UUID, _ window: NSWindow) {
        windows[id] = WindowBox(window: window)
        if let i = items.firstIndex(where: { $0.id == id }) { items[i].window = window; items[i].hasWindow = true }
    }
    /// The screen's changes are saved or discarded.
    func remove(_ id: UUID) { items.removeAll { $0.id == id } }
    /// The screen is gone.
    fileprivate func forget(_ id: UUID) { items.removeAll { $0.id == id }; windows[id] = nil }
    /// Some screen holds changes that are not saved (the Text size setting's "Quit and reopen"
    /// is not offered then).
    var hasAny: Bool { !items.isEmpty }

    private final class WindowBox { weak var window: NSWindow?; init(window: NSWindow) { self.window = window } }
    private var windows: [UUID: WindowBox] = [:]
    /// A screen whose window is not known yet counts as the app's window's, never a sheet's.
    private func belongs(_ item: Item, to window: NSWindow?) -> Bool {
        if item.hasWindow { return item.window === window }
        return window === MacMainWindow.shared.window
    }

    /// Runs `action`, which leaves the screen in front (`backOnly`: Back, which keeps the screens
    /// under it) or every screen of the section. With unsaved changes there it asks first:
    /// through the screen's own question for Back, otherwise "Discard changes" or "Keep editing".
    func leaving(backOnly: Bool = false, _ action: @escaping @MainActor () -> Void) {
        let back = MacBack.shared
        if backOnly {
            // Back belongs to the window in front. With nothing to go back to there (a
            // confirmation, an alert, a website page at its first page) it does nothing at all:
            // it never reaches the screen underneath.
            back.refresh()
            guard back.canGoBack else { return }
            let front = back.frontWindow
            guard let item = items.last(where: { $0.visible && belongs($0, to: front) }) else { action(); return }
            if let askBack = item.askBack { askBack(); return }
            // "Discard changes" is pressed while the question is still the sheet in front: Back
            // then acts on the window it was asked about.
            ask(item.what, on: front) { [weak front] in MacBack.shared.whileAnswering(for: front, action) }
            return
        }
        // Another section, Search, a reminder: these replace the app's window's screens.
        guard let item = items.last(where: { belongs($0, to: MacMainWindow.shared.window) }) else { action(); return }
        // Under a sheet the question could not be shown, so nothing is left and nothing is lost.
        guard !back.sheetInFront else { return }
        ask(item.what, on: MacMainWindow.shared.window, action)
    }

    /// The question's keys, said in the question's own sentence under its title (round 2,
    /// WM2-2): read with the question, by eye and by VoiceOver, and no stop is added.
    nonisolated static let keysNote = "Return or Escape keeps editing. Command-D discards."
    /// The same for a question that also offers to save.
    nonisolated static let keysNoteWithSave = "Return or Escape keeps editing. Command-S saves. Command-D discards."
    nonisolated static func detail(_ lead: String, save: Bool = false) -> String {
        let note = save ? keysNoteWithSave : keysNote
        return lead.isEmpty ? note : "\(lead) \(note)"
    }
    /// What the SwiftUI dialog says, which is only shown when no window is known: its own keys.
    nonisolated static func fallbackDetail(_ lead: String, save: Bool = false) -> String {
        let note = save ? "Command-S saves. Command-D discards." : "Command-D discards."
        return lead.isEmpty ? note : "\(lead) \(note)"
    }
    nonisolated static let keepLead = "To keep them, choose Keep editing, then save."
    /// What the person chose at the question.
    enum Answer { case keep, save, discard }
    /// The question is up as an alert (showAlert): it is not asked twice.
    private var alertUp = false

    private func ask(_ what: String, on window: NSWindow?, _ action: @escaping @MainActor () -> Void) {
        guard !asking, !alertUp else { return }
        if let window {
            // Round 2 (WM2-2): the same question with the same keys wherever it is asked. It
            // was an AppKit alert with Return, Escape and Command-D only on a sheet's own stack
            // of screens; in the app's window (Administration, AI tools, a message's draft, the
            // assessments) it was a SwiftUI dialog in which Discard changes had no key.
            // A sheet's own stack: the answer runs while the question is still the sheet in
            // front (the caller's whileAnswering). The app's window: once the question has gone,
            // as the SwiftUI dialog's answer did.
            showAlert(title: "Leave without saving \(what)?", lead: Self.keepLead, discard: "Discard changes", on: window,
                      later: window === MacMainWindow.shared.window) { if $0 == .discard { action() } }
            return
        }
        // No window is known (never, once the app's window is up): the SwiftUI dialog (MacMainView).
        self.what = what
        pending = action
        asking = true
    }

    /// A screen's or a form's own question about what was typed ("Discard this letter?", "What
    /// you typed in … is not saved yet."), asked the same way, with the same keys, on the
    /// window in front (round 2, WM2-2): every such question of the app comes through here
    /// (the `discardQuestion` modifier). `save`: a third answer some screens offer. `answer` is
    /// called once, after the question has gone. False when there is no window to ask on: the
    /// caller then shows its own dialog.
    func askOwn(_ title: String, lead: String = "", keep: String = "Keep editing", save: String? = nil, discard: String,
                _ answer: @escaping @MainActor (Answer) -> Void) -> Bool {
        guard let window = MacBack.shared.frontWindow else { return false }
        // Another such question is already up: this one is answered "keep".
        guard !asking, !alertUp else { answer(.keep); return true }
        showAlert(title: title, lead: lead, keep: keep, save: save, discard: discard, on: window, later: true, answer)
        return true
    }

    /// `keep` (Return, Escape), `save` where there is one (Command-S) or `discard` (Command-D),
    /// as a sheet on `window`. `later`: the answer is handed on once the question has gone, so
    /// that what it does (a sheet closed, another section, Search) never meets a sheet that is
    /// still closing.
    private func showAlert(title: String, lead: String, keep keepTitle: String = "Keep editing", save saveTitle: String? = nil,
                           discard discardTitle: String, on window: NSWindow, later: Bool,
                           _ answer: @escaping @MainActor (Answer) -> Void) {
        let alert = NSAlert()
        alert.messageText = title
        alert.informativeText = Self.detail(lead, save: saveTitle != nil)
        let keep = alert.addButton(withTitle: keepTitle)
        let save = saveTitle.map { alert.addButton(withTitle: $0) }
        let discard = alert.addButton(withTitle: discardTitle)
        discard.hasDestructiveAction = true
        // Round 2 (IOS2-11): Escape keeps editing, as Return does; Command-D discards.
        // Before, Escape did nothing here and Discard changes had no key at all.
        MacAlertKeys.give(alert, safe: keep, other: discard, save: save)
        alertUp = true
        let hasSave = save != nil
        alert.beginSheetModal(for: window) { response in
            MainActor.assumeIsolated {
                self.alertUp = false
                let chosen: Answer
                switch response {
                case .alertSecondButtonReturn: chosen = hasSave ? .save : .discard
                case .alertThirdButtonReturn: chosen = hasSave ? .discard : .keep
                default: chosen = .keep
                }
                if later { DispatchQueue.main.async { MainActor.assumeIsolated { answer(chosen) } } } else { answer(chosen) }
            }
        }
    }
    func discard() {
        let action = pending
        pending = nil
        action?()
    }
    func keep() { pending = nil }
}

private struct MacUnsavedChanges: ViewModifier {
    let has: Bool
    let what: String
    let askBack: (@MainActor () -> Void)?
    @StateObject private var token = Token()
    @ObservedObject private var back = MacBack.shared
    /// Gone when the screen is (popped, or its section replaced), not when it is only covered.
    @MainActor final class Token: ObservableObject {
        let id = UUID()
        weak var window: NSWindow?
        deinit { let id = id; Task { @MainActor in MacUnsaved.shared.forget(id) } }
    }
    @State private var visible = false
    func body(content: Content) -> some View {
        content
            .onAppear { visible = true; update() }
            .onDisappear { visible = false; MacUnsaved.shared.setVisible(token.id, false) }
            .onChange(of: has) { update() }
            .onChange(of: what) { update() }
            .background(MacWindowOf { [token] window in
                token.window = window
                MacUnsaved.shared.setWindow(token.id, window)
            }.accessibilityHidden(true))
            // 4.45.0 (IC-5): the toolbar's own Back button popped the screen without passing
            // through `leaving`, so on a screen with no Back of its own (the amendment letter, AI
            // tools' text) it dropped what was typed with no question while Command-[ asked.
            // While such a screen holds changes the system's button is replaced by one that asks.
            // A screen with its own question (`askBack`) already shows its own Back.
            .navigationBarBackButtonHidden(ownBack)
            .toolbar {
                if ownBack {
                    ToolbarItem(placement: .navigation) {
                        Button { MacUnsaved.shared.leaving(backOnly: true) { MacBack.shared.back() } } label: {
                            Label("Back", systemImage: "chevron.backward").labelStyle(.titleAndIcon)
                        }
                        .help("Back. Asks first: what you entered here is not saved.")
                    }
                }
            }
    }
    /// This screen replaces the toolbar's Back: it holds changes, has no question of its own,
    /// is the screen shown, and its stack has a screen to go back to (also while a question or
    /// another sheet is over it, so the button does not come and go under the sheet).
    private var ownBack: Bool { has && askBack == nil && visible && back.stackCanGoBack(in: token.window) }
    private func update() {
        if has { MacUnsaved.shared.add(.init(id: token.id, what: what, visible: visible, askBack: askBack)) }
        else { MacUnsaved.shared.remove(token.id) }
    }
}

/// 4.45.0 (MC9): the commands of the screen in front, for the menu bar's Actions menu. A screen's
/// main actions (Add note, Edit client, Filters, Add equipment…) were toolbar buttons only, which
/// the keyboard reaches only through a system shortcut few people know. The most recently shown
/// screen that offers commands is the one in front, as for File › New.
@MainActor final class MacScreenCommands: ObservableObject {
    static let shared = MacScreenCommands()
    struct Group { let id: UUID; var commands: [MacCommand] }
    @Published private(set) var groups: [Group] = []
    var front: [MacCommand] { groups.last?.commands ?? [] }

    func set(_ id: UUID, _ commands: [MacCommand]) {
        if let i = groups.firstIndex(where: { $0.id == id }) { groups[i].commands = commands }
        else { groups.append(Group(id: id, commands: commands)) }
    }
    func remove(_ id: UUID) { groups.removeAll { $0.id == id } }
}

/// What a screen's menu commands do, as the screen last built them (4.45.0, IC-3).
///
/// The menu used to keep the closures a screen handed it and took new ones only when a command's
/// name or enabled state changed. A closure that had captured a value (which form's Save, which
/// record) went on acting on the old value when only that value changed: on an Administration
/// page with several "Save" buttons, Command-S after editing the second form saved the first.
/// The menu's item now only names the command: when it is chosen, the action run is the one the
/// screen built last, looked up here. A screen's body puts its newest commands in the box each
/// time it is evaluated, so there is no moment at which the menu holds an older action.
@MainActor final class MacLatestCommands: ObservableObject {
    var commands: [MacCommand] = []
    func run(_ title: String) {
        guard let command = commands.first(where: { $0.title == title }), command.enabled else { return }
        command.action()
    }
}

private struct MacCommandsModifier: ViewModifier {
    let commands: [MacCommand]
    @State private var id = UUID()
    @StateObject private var latest = MacLatestCommands()
    func body(content: Content) -> some View {
        // Not state the view draws from: only what the menu's items look up when chosen.
        let _ = (latest.commands = commands)
        content
            .onAppear { register() }
            .onDisappear { MacScreenCommands.shared.remove(id) }
            .onChange(of: commands.map(\.signature)) { register() }
    }
    /// The menu's items: each command's name, key and enabled state, with an action that runs
    /// whatever the screen's newest command of that name does.
    private func register() {
        MacScreenCommands.shared.set(id, commands.map { command in
            MacCommand(command.title, key: command.key, shift: command.shift, enabled: command.enabled) { [latest] in
                latest.run(command.title)
            }
        })
    }
}

struct MacBackTarget: ViewModifier {
    @ObservedObject var router: StackRouter
    @State private var id = UUID()
    func body(content: Content) -> some View {
        content
            .onAppear { MacBack.shared.add(id, router) }
            .onDisappear { MacBack.shared.remove(id) }
            .onChange(of: router.path.count) { MacBack.shared.refresh() }
            // Which window this stack is in: the app's, or a sheet (W1).
            .background(MacWindowOf { [id] window in MacBack.shared.setWindow(id, window) }.accessibilityHidden(true))
    }
}

/// A website page's own history as Go › Back (Command-[) while the page is in front (W1).
private struct MacBackAction: ViewModifier {
    let canGoBack: Bool
    let back: @MainActor () -> Void
    @State private var id = UUID()
    @StateObject private var latest = Latest()
    @MainActor final class Latest: ObservableObject {
        var can = false
        var back: @MainActor () -> Void = {}
    }
    func body(content: Content) -> some View {
        let _ = (latest.can = canGoBack, latest.back = back)
        content
            .onAppear { MacBack.shared.add(id, can: { [latest] in latest.can }, go: { [latest] in latest.back() }) }
            .onDisappear { MacBack.shared.remove(id) }
            .onChange(of: canGoBack) { MacBack.shared.refresh() }
            .background(MacWindowOf { [id] window in MacBack.shared.setWindow(id, window) }.accessibilityHidden(true))
    }
}

/// The search field of a chooser in a Mac sheet (4.45.0, W3): a text field that is always
/// shown, above the list, with its name shown above it. `.searchable` puts its field in the
/// window's toolbar, and a sheet has no toolbar to hold it on every macOS the app supports, so
/// the client chooser could open with every client and no way to search, and the goal templates
/// (thousands, 50 shown) could not be searched at all. Return in the field runs `onSubmit`.
private struct MacChooserSearch: ViewModifier {
    @Binding var text: String
    let prompt: String
    let onSubmit: @MainActor () -> Void
    func body(content: Content) -> some View {
        // Above the list, inside the list's own space: the list stays the screen's one
        // flexible view. (In a stack beside the list, a screen pushed in a sheet gave the list
        // no height at all: seen in the running app.)
        content.safeAreaInset(edge: .top, spacing: 0) {
            VStack(alignment: .leading, spacing: 4) {
                Text(prompt).font(.callout).accessibilityHidden(true)
                TextField("", text: $text)
                    .textFieldStyle(.roundedBorder)
                    .accessibilityLabel(prompt)
                    .onSubmit { onSubmit() }
            }
            .padding(.horizontal)
            .padding(.vertical, 8)
            .frame(maxWidth: .infinity, alignment: .leading)
            .background(.bar)
        }
        // A height of its own: a list has none to offer, and a sheet takes the size of the
        // screen it shows, so a chooser pushed in a sheet shrank the sheet until the list
        // was half a point tall (measured in the running app: the templates could not be seen).
        .frame(minHeight: 360, idealHeight: MacFormSize.idealHeight)
    }
}
#endif

/// One command a screen offers in the Mac's Actions menu (`.macCommands`): the same action as
/// one of its toolbar buttons, under the same name. `key` is pressed with Command (and Shift
/// when `shift`). Nothing on the iPhone.
struct MacCommand: Identifiable {
    let title: String
    var key: Character?
    var shift: Bool
    var enabled: Bool
    let action: @MainActor () -> Void
    var id: String { title }
    init(_ title: String, key: Character? = nil, shift: Bool = false, enabled: Bool = true,
         action: @escaping @MainActor () -> Void) {
        self.title = title
        self.key = key
        self.shift = shift
        self.enabled = enabled
        self.action = action
    }
    fileprivate var signature: String { "\(title)|\(enabled)|\(key.map(String.init) ?? "")|\(shift)" }
}

extension View {
    /// The Mac's Actions menu while this screen is in front (4.45.0): its main actions, also
    /// its toolbar's, by name, some with a shortcut. Nothing on the iPhone.
    @ViewBuilder func macCommands(_ commands: [MacCommand]) -> some View {
        #if os(macOS)
        modifier(MacCommandsModifier(commands: commands))
        #else
        self
        #endif
    }

    /// The name of a toolbar button that shows only an icon, shown when the pointer rests on it
    /// (4.45.0, MC9). Mac only: on the iPhone `help` would be read as a VoiceOver hint; on the
    /// Mac it is the button's help tag, as the system's own toolbar buttons have.
    @ViewBuilder func macHelp(_ name: String) -> some View {
        #if os(macOS)
        help(name)
        #else
        self
        #endif
    }

    /// Says this screen of the Mac's window (not a sheet) holds changes that are not saved, so
    /// Go › Back, another section and Search ask before leaving it (4.45.0, MacUnsaved). `what`
    /// names them in the question: "your changes to this assessment". `askBack` shows the
    /// screen's own question for Back, when it has one. Nothing on the iPhone.
    @ViewBuilder func macUnsavedChanges(_ has: Bool, what: String, askBack: (@MainActor () -> Void)? = nil) -> some View {
        #if os(macOS)
        modifier(MacUnsavedChanges(has: has, what: what, askBack: askBack))
        #else
        self
        #endif
    }

    /// Loads a section of a List (a client's documents, homework, assessments) when it first
    /// shows and whenever `id` changes. The load is not cancelled when the row leaves the screen:
    /// on the Mac a List shows a row below the window only for a moment while it measures it, the
    /// cancelled load left the section at "Loading…" until someone scrolled to it, and VoiceOver
    /// then had the row replaced under its cursor (4.44.1). A newer load still cancels the one
    /// before it, so an old reply never replaces newer rows.
    func sectionLoad<ID: Equatable>(id: ID, _ load: @escaping @MainActor () async -> Void) -> some View {
        modifier(SectionLoad(id: id, load: load))
    }

    /// On a section header that a screen builds itself (`Section { … } header: { Text("…") }`):
    /// the Mac's Text size (4.45.0, MR3). `HeadedSection` and `Section("…")` already have it.
    /// Nothing on the iPhone, where Dynamic Type sizes the header.
    @ViewBuilder func macSectionHeading() -> some View {
        #if os(macOS)
        font(MacTextSize.sectionHeading)
        #else
        self
        #endif
    }

    /// On the Mac: Go › Back (Command-[) goes back in this website page while it is in front
    /// (4.45.0, W1). Nothing on the iPhone.
    @ViewBuilder func macBackAction(canGoBack: Bool, _ back: @escaping @MainActor () -> Void) -> some View {
        #if os(macOS)
        modifier(MacBackAction(canGoBack: canGoBack, back: back))
        #else
        self
        #endif
    }

    /// On the Mac: a search field that is always shown above a chooser's list, in place of
    /// `.searchable` (4.45.0, W3). The iPhone keeps `.searchable` at the call site.
    @ViewBuilder func macChooserSearch(text: Binding<String>, prompt: String,
                                       onSubmit: @escaping @MainActor () -> Void = {}) -> some View {
        #if os(macOS)
        modifier(MacChooserSearch(text: text, prompt: prompt, onSubmit: onSubmit))
        #else
        self
        #endif
    }

    /// navigationDestination(isPresented:) whose screen, on the Mac, is handed the stack's router
    /// (see RoutedDestination). Unchanged on the iPhone.
    @ViewBuilder func pushedDestination<D: View>(isPresented: Binding<Bool>,
                                                 @ViewBuilder destination: @escaping () -> D) -> some View {
        #if os(macOS)
        modifier(RoutedPush(isPresented: isPresented, destination: destination))
        #else
        navigationDestination(isPresented: isPresented, destination: destination)
        #endif
    }
}

private struct SectionLoad<ID: Equatable>: ViewModifier {
    let id: ID
    let load: @MainActor () async -> Void
    @State private var running: Task<Void, Never>?
    func body(content: Content) -> some View {
        content.task(id: id) {
            running?.cancel()
            let mine = Task { @MainActor in await load() }
            running = mine
            await mine.value
        }
    }
}

#if os(macOS)
private struct RoutedPush<D: View>: ViewModifier {
    @Environment(\.stackRouter) private var router
    @Binding var isPresented: Bool
    let destination: () -> D
    func body(content: Content) -> some View {
        content.navigationDestination(isPresented: $isPresented) {
            destination().environment(\.stackRouter, router)
        }
    }
}
#endif

/// ForEach for rows of a List that holds more than one kind of record (4.44.1). On the Mac a
/// List is one table, and its rows are told apart by id across the whole table: a document
/// numbered 1 and a note numbered 1 in the same list were taken for the same row, so the
/// document's row showed (and VoiceOver read) the note. Each kind gets its own `scope`, unique
/// within the screen: ScopedForEach("document", documents) { … }.
struct ScopedForEach<Item: Identifiable, Row: View>: View {
    private struct Scoped: Identifiable { let id: String; let item: Item }
    private let rows: [Scoped]
    private let row: (Item) -> Row
    init(_ scope: String, _ items: [Item], @ViewBuilder row: @escaping (Item) -> Row) {
        rows = items.map { Scoped(id: "\(scope)-\($0.id)", item: $0) }
        self.row = row
    }
    var body: some View { ForEach(rows) { row($0.item) } }
}
