import SwiftUI
import AppKit
import ObjectiveC

// 4.45.0 (Mac audit MC7 and MC13): the Mac app's own Text size setting.
//
// macOS has no Dynamic Type: `.dynamicTypeSize` changes nothing on the Mac, body text stays at 13
// points and a standard button is 24 points tall. The setting (Account settings › This Mac › Text
// size) has four steps above Standard. One step scales together:
//   - every text style the screens use (Font.body, .caption, .title2 …: the names below stand in
//     front of SwiftUI's own for the Mac target, so no screen had to change);
//   - the text of the system's controls (push buttons, pop-up menus, segmented controls, date
//     fields, text fields), through the one number AppKit sizes them by
//     (NSFont.systemFontSize(for:)); their bezels grow with it;
//   - the controls themselves (`controlSize`: large at the first step, extra large from the second)
//     and the least height of a list row, so that from "Very large" a standard button and a row
//     are at least 44 points tall (WCAG 2.5.5). Measured, a push button's height at Standard,
//     Large, Larger, Very large, Largest: 24, 31, 40, 44, 47 points. A pop-up menu, a date field
//     and a segmented control stop at 36 points (the tallest macOS draws them); their text grows.
//     A button a screen sizes itself asks for `.controlSize(.largeTarget)`, which follows the step
//     (a plain `.controlSize(.large)` stays large: 28, 31, 32, 36, 39 points).
// The window's title bar, toolbar and menus are drawn by macOS at its own size, and so are alerts.
//
// When it applies: at the next launch, never to a running window. The sizes are read by AppKit
// and SwiftUI as each control is made, so a change made live would need every open screen to be
// built again, and a screen built again has lost what was typed in it (measured before this was
// written: swapping text styles live rebuilt the open form). The setting therefore says "takes
// effect when the app next opens", and offers "Quit and reopen" only while nothing typed could be
// lost.

/// The steps of the Text size setting.
enum MacTextSize: Int, CaseIterable, Identifiable {
    case standard = 0, large, larger, veryLarge, largest

    static let key = "macTextSize"
    var id: Int { rawValue }

    /// How much larger than Standard.
    var scale: CGFloat {
        switch self {
        case .standard: return 1
        case .large: return 1.15
        case .larger: return 1.3
        case .veryLarge: return 1.5
        case .largest: return 1.75
        }
    }

    /// Plain option names (a quiet pop-up: nothing but the name is read).
    var title: String {
        switch self {
        case .standard: return "Standard"
        case .large: return "Large, 115 percent"
        case .larger: return "Larger, 130 percent"
        case .veryLarge: return "Very large, 150 percent"
        case .largest: return "Largest, 175 percent"
        }
    }

    /// The size this launch runs at: read once, before the first window, and never again.
    static let current: MacTextSize = MacTextSize(rawValue: UserDefaults.standard.integer(forKey: key)) ?? .standard

    /// The size chosen in the setting (the next launch's).
    static var chosen: MacTextSize {
        get { MacTextSize(rawValue: UserDefaults.standard.integer(forKey: key)) ?? .standard }
        set { UserDefaults.standard.set(newValue.rawValue, forKey: key) }
    }

    /// A control with no size of its own.
    var controlSize: ControlSize {
        switch self {
        case .standard: return .regular
        case .large: return .large
        default: return .extraLarge
        }
    }

    /// `ControlSize.largeTarget` (a button a screen wants large) at this step: large, as the
    /// screens always asked, until the step's own size is larger still.
    var largeTarget: ControlSize { self == .standard || self == .large ? .large : .extraLarge }

    /// The least height of a list row: the system's own at Standard, 44 points from "Very large".
    var minRowHeight: CGFloat? {
        switch self {
        case .standard: return nil
        case .large: return 30
        case .larger: return 36
        case .veryLarge, .largest: return 44
        }
    }

    /// The font of a list's section title (4.45.0, MR3): the system's own at Standard (nil), the
    /// step's headline above it. macOS draws a section title at its own small size whatever
    /// font the list has, so the title must be given one itself.
    static var sectionHeading: Font? { current == .standard ? nil : .headline }

    /// The font of a sidebar row's name and icon: the sidebar's own at Standard (nil).
    static var sidebarRow: Font? { current == .standard ? nil : .body }

    /// Called once, first thing at launch (CaseManagementApp.init), before any window exists.
    @MainActor static func install() {
        guard current != .standard, !installed else { return }
        installed = true
        MacControlFont.scale = current.scale
        // AppKit asks NSFont.systemFontSize(for:) for the text size of each control it makes;
        // answering with the scaled size is what makes a button's or a pop-up's own text larger
        // (a SwiftUI `.font` does not reach them: measured).
        guard let meta = object_getClass(NSFont.self),
              let original = class_getInstanceMethod(meta, #selector(NSFont.systemFontSize(for:))),
              let scaled = class_getInstanceMethod(meta, #selector(NSFont.cms_scaledSystemFontSize(for:))) else { return }
        method_exchangeImplementations(original, scaled)
        MacToolbarSearch.keepSystemSize()
    }
    @MainActor private static var installed = false

    /// Opens the app again and quits this one, for "Quit and reopen". False when macOS would not
    /// open it (the caller then says how to do it by hand).
    @MainActor static func reopen(failed: @escaping @MainActor () -> Void) {
        let configuration = NSWorkspace.OpenConfiguration()
        configuration.createsNewApplicationInstance = true
        NSWorkspace.shared.openApplication(at: Bundle.main.bundleURL, configuration: configuration) { _, error in
            let ok = error == nil
            DispatchQueue.main.async {
                MainActor.assumeIsolated { if ok { NSApp.terminate(nil) } else { failed() } }
            }
        }
    }
}

/// The scale AppKit's controls are made at (set once at launch, before any control exists).
enum MacControlFont {
    nonisolated(unsafe) static var scale: CGFloat = 1
    /// The system's own size, for what must stay at it (only once install has exchanged the two).
    static func unscaledSize(for controlSize: NSControl.ControlSize) -> CGFloat {
        NSFont.cms_scaledSystemFontSize(for: controlSize)
    }
}

extension NSFont {
    /// Stands in for systemFontSize(for:) once MacTextSize.install has exchanged the two, so the
    /// call inside is the system's own.
    @objc class func cms_scaledSystemFontSize(for controlSize: NSControl.ControlSize) -> CGFloat {
        (cms_scaledSystemFontSize(for: controlSize) * MacControlFont.scale).rounded()
    }
}

// MARK: - Text styles

/// The Mac's text styles at the size chosen. At Standard each is SwiftUI's own style, untouched.
/// Sizes and weights: the macOS text styles (Human Interface Guidelines, Typography).
extension Font {
    private static func scaled(_ style: Font.TextStyle, _ size: CGFloat, _ weight: Font.Weight = .regular) -> Font {
        let step = MacTextSize.current
        return step == .standard ? .system(style) : .system(size: (size * step.scale).rounded(), weight: weight)
    }
    static var largeTitle: Font { scaled(.largeTitle, 26) }
    static var title: Font { scaled(.title, 22) }
    static var title2: Font { scaled(.title2, 17) }
    static var title3: Font { scaled(.title3, 15) }
    static var headline: Font { scaled(.headline, 13, .bold) }
    static var subheadline: Font { scaled(.subheadline, 11) }
    static var body: Font { scaled(.body, 13) }
    static var callout: Font { scaled(.callout, 12) }
    static var footnote: Font { scaled(.footnote, 10) }
    static var caption: Font { scaled(.caption, 10) }
    static var caption2: Font { scaled(.caption2, 10, .medium) }
}

/// A list section named by a string, `Section("Contact") { … }`, at the Text size chosen
/// (4.45.0, MR3). This stands in front of SwiftUI's own for the Mac target, as the text styles
/// above do, so that no screen had to change: the title is the same words with the step's
/// heading font (nothing at Standard). `HeadedSection` does the same and also makes the title a
/// heading; a header a screen builds itself asks for `.macSectionHeading()`.
///
/// Round 2 (older finding): the title is a heading for VoiceOver too. It was not: VO-Command-H
/// stopped on the `HeadedSection` titles and skipped these 134 on the same screens, the
/// sidebar's "Main", "More tools" and "You" among them. The title is now `MacSectionTitle`,
/// the same words and font with the heading trait, once (`HeadedSection` and
/// `.macSectionHeading()` headers do not come through here, so none is a heading twice).
extension Section where Parent == MacSectionTitle, Content: View, Footer == EmptyView {
    init(_ title: String, @ViewBuilder content: () -> Content) {
        self.init(content: content, header: { MacSectionTitle(title: title) })
    }
}

/// A `Section("…")` title on the Mac: the words at the Text size's heading font, a heading.
struct MacSectionTitle: View {
    let title: String
    var body: some View {
        Text(title).font(MacTextSize.sectionHeading).accessibilityAddTraits(.isHeader)
    }
}

/// Checked by the compiler with every Mac build: a plain `Section("…") { … }`, written with
/// nothing that says which kind is wanted, is the stand-in above and not SwiftUI's own. If it
/// were SwiftUI's, the second line would not compile.
@MainActor private func sectionTitlesAreTheStandIn() {
    let section = Section("") { EmptyView() }
    let _: Section<MacSectionTitle, EmptyView, EmptyView> = section
}

// MARK: - Control sizes

extension View {
    /// On the root of each of the app's windows (the main window, the lock, sign in again): the
    /// step's control size and least row height. Nothing at Standard.
    @ViewBuilder func macTextSize() -> some View {
        let step = MacTextSize.current
        if step == .standard {
            self
        } else {
            // The font too: a switch's, a stepper's and a field's own words follow it.
            self.font(.body)
                .environment(\.controlSize, step.controlSize)
                .environment(\.defaultMinListRowHeight, step.minRowHeight ?? 24)
                // In a list's row the name beside a pop-up, a value or a checkbox is drawn at the
                // system's size whatever font the row is given: these give the name the step's.
                .labeledContentStyle(MacScaledLabeledContent())
                .toggleStyle(MacScaledToggle())
        }
    }
}

private struct MacScaledLabeledContent: LabeledContentStyle {
    func makeBody(configuration: Configuration) -> some View {
        LabeledContent { configuration.content } label: { configuration.label.font(.body) }
            .labeledContentStyle(.automatic)
    }
}

private struct MacScaledToggle: ToggleStyle {
    func makeBody(configuration: Configuration) -> some View {
        Toggle(isOn: configuration.$isOn) { configuration.label.font(.body) }.toggleStyle(.automatic)
    }
}

/// The search field in a window's toolbar keeps the system's size: the toolbar does not grow
/// with the step, so larger words in it were cut off at both ends (seen at 150 percent).
/// SwiftUI makes that field itself and gives it the window's font each time it updates, so the
/// field is corrected as it joins its window and whenever it is handed a font.
@MainActor
enum MacToolbarSearch {
    private static var installed = false

    static func keepSystemSize() {
        guard !installed, MacTextSize.current != .standard else { return }
        installed = true
        // Both are added to NSSearchField itself, so no other kind of view is touched.
        let moved = #selector(NSView.viewDidMoveToWindow)
        if let method = class_getInstanceMethod(NSSearchField.self, moved) {
            typealias Moved = @convention(c) (AnyObject, Selector) -> Void
            let inherited = unsafeBitCast(method_getImplementation(method), to: Moved.self)
            let block: @convention(block) (NSSearchField) -> Void = { field in
                inherited(field, moved)
                MainActor.assumeIsolated {
                    if let font = field.font, let size = systemSize(under: font.pointSize, for: field) { field.font = .systemFont(ofSize: size) }
                }
            }
            replace(method, moved, imp_implementationWithBlock(block))
        }
        let setFont = #selector(setter: NSControl.font)
        if let method = class_getInstanceMethod(NSSearchField.self, setFont) {
            typealias SetFont = @convention(c) (AnyObject, Selector, NSFont?) -> Void
            let inherited = unsafeBitCast(method_getImplementation(method), to: SetFont.self)
            let block: @convention(block) (NSSearchField, NSFont?) -> Void = { field, font in
                let given = font?.pointSize ?? 0
                let size = MainActor.assumeIsolated { systemSize(under: given, for: field) }
                inherited(field, setFont, size.map { NSFont.systemFont(ofSize: $0) } ?? font)
            }
            replace(method, setFont, imp_implementationWithBlock(block))
        }
    }

    private static func replace(_ method: Method, _ selector: Selector, _ replacement: IMP) {
        if !class_addMethod(NSSearchField.self, selector, replacement, method_getTypeEncoding(method)) {
            method_setImplementation(method, replacement)
        }
    }

    /// The system's size, when the field is in a toolbar and was given a larger one.
    private static func systemSize(under given: CGFloat, for field: NSSearchField) -> CGFloat? {
        guard field.window != nil else { return nil }
        var ancestor = field.superview, inToolbar = false
        while let view = ancestor, !inToolbar {
            inToolbar = String(describing: type(of: view)).contains("Toolbar")
            ancestor = view.superview
        }
        let size = MacControlFont.unscaledSize(for: field.controlSize)
        return inToolbar && given > size ? size : nil
    }
}

// MARK: - The setting

/// Account settings › This Mac › Text size. Choosing a size changes nothing on screen: it is
/// kept for the next launch, the line under it says so, and "Quit and reopen" is offered only
/// while nothing typed could be lost (`nothingTyped`: the Account screen's own fields are empty).
struct MacTextSizeSetting: View {
    let nothingTyped: Bool
    @AppStorage(MacTextSize.key) private var chosen = MacTextSize.standard.rawValue
    @ObservedObject private var unsaved = MacUnsaved.shared
    @ObservedObject private var recorder = SessionRecorder.macShared
    @State private var failed = false

    private var changed: Bool { chosen != MacTextSize.current.rawValue }

    /// Why the app cannot be reopened from here now, or nil when it can.
    private var blocked: String? {
        if recorder.isActive { return "A session is being recorded: stop the recording before you quit." }
        if unsaved.hasAny { return "A screen holds changes that are not saved: save or discard them before you quit." }
        if !nothingTyped { return "Something is typed on this screen: finish or clear it before you quit." }
        return nil
    }

    var body: some View {
        Picker("Text size", selection: $chosen) {
            ForEach(MacTextSize.allCases) { size in
                Text(size.title).tag(size.rawValue)
            }
        }
        // The name is given once, with its help (MR1). Nothing is announced when a size is
        // chosen (W9): VoiceOver reads the pop-up's new value, whose name already says "Takes
        // effect when the app next opens", and the line below says the rest.
        .helpInLabel("Takes effect when the app next opens.", label: "Text size")
        .onChange(of: chosen) { _, _ in failed = false }
        Text(changed
             ? "The new text size takes effect when the app next opens. Nothing changes until then, so nothing you have typed is lost."
             : "Makes text, fields, buttons, rows, the sidebar and section headings larger together. A new size takes effect when the app next opens. The title bar, toolbar, menus and alerts stay at the Mac's own size.")
            .font(.callout)
        if changed {
            if let blocked {
                Text(blocked + " The new size is used the next time the app opens.").font(.callout)
            } else {
                Button("Quit and reopen now") {
                    MacTextSize.reopen {
                        failed = true
                        announce("The app could not reopen itself. Quit it with Command-Q and open it again.")
                    }
                }
                .helpInLabel("The app closes and opens again at the new text size. You unlock it again.", label: "Quit and reopen now")
            }
            if failed {
                Text("The app could not reopen itself. Quit it with Command-Q and open it again.").font(.callout)
            }
        }
    }
}
