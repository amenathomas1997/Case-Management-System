import SwiftUI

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
//   - Go › Back (Command-[) pops the front stack (MacBack).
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
        NavigationStack(path: $router.path) { content }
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

/// A List section whose title is a heading on both platforms (on the Mac a List's section
/// titles are not headings, so VO-Command-H could not jump between them).
struct HeadedSection<Content: View>: View {
    private let title: String
    private let content: Content
    init(_ title: String, @ViewBuilder content: () -> Content) { self.title = title; self.content = content() }
    var body: some View {
        Section { content } header: { Text(title).accessibilityAddTraits(.isHeader) }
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
/// Go › Back (Command-[): pops the front navigation stack, the one shown last (a sheet's
/// stack is in front of its window's).
@MainActor final class MacBack: ObservableObject {
    static let shared = MacBack()
    @Published private(set) var canGoBack = false
    private var routers: [(id: UUID, router: StackRouter)] = []

    func add(_ id: UUID, _ router: StackRouter) {
        routers.removeAll { $0.id == id }
        routers.append((id, router))
        refresh()
    }
    func remove(_ id: UUID) { routers.removeAll { $0.id == id }; refresh() }
    func refresh() {
        canGoBack = routers.last?.router.canGoBack ?? false
        FrontRouter.current = routers.last?.router
    }
    func back() { routers.last?.router.back(); refresh() }
    /// Choosing the section already shown goes back to its first screen.
    func toRoot() { routers.last?.router.toRoot(); refresh() }
}

struct MacBackTarget: ViewModifier {
    @ObservedObject var router: StackRouter
    @State private var id = UUID()
    func body(content: Content) -> some View {
        content
            .onAppear { MacBack.shared.add(id, router) }
            .onDisappear { MacBack.shared.remove(id) }
            .onChange(of: router.path.count) { MacBack.shared.refresh() }
    }
}
#endif

extension View {
    /// Loads a section of a List (a client's documents, homework, assessments) when it first
    /// shows and whenever `id` changes. The load is not cancelled when the row leaves the screen:
    /// on the Mac a List shows a row below the window only for a moment while it measures it, the
    /// cancelled load left the section at "Loading…" until someone scrolled to it, and VoiceOver
    /// then had the row replaced under its cursor (4.44.1). A newer load still cancels the one
    /// before it, so an old reply never replaces newer rows.
    func sectionLoad<ID: Equatable>(id: ID, _ load: @escaping @MainActor () async -> Void) -> some View {
        modifier(SectionLoad(id: id, load: load))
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
