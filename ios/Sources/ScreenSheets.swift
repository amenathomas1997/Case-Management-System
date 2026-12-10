import SwiftUI

// 4.45.0 round 1 (IC-1, MR6): one sheet for a whole screen, opened from the sections of its list.
//
// A modifier written on a Section of a List is handed to every row of the section and to its
// header. `.sheet` on "Practice quizzes" was therefore a sheet on each quiz's row, on the two
// buttons and on the heading: one press asked for it once per row. Measured in the simulator
// (iOS 26.5 and 27.2) with a stand-in list: the sheet did not show on the first tap, its content
// appeared five times, and it closed itself about a second later. On the Mac, where a list's rows
// are made and thrown away as the table needs them, the quiz editor was built again while it was
// open (its notice, its error and its conflict state were reset, and "Your unsaved changes were
// restored" was said again).
//
// So a sheet opened from a section is owned by the screen: the screen's list carries
// `.screenSheets()`, once, and a section asks it to open its sheet (`sheets?.open { … }`). One
// press opens one sheet; it is built once; its `onDismiss` runs once; nothing a row does can
// build it again. A confirmation dialog is small and holds nothing typed: it stays on the one
// button that asks for it (never on a Section).
// The tests check that no `.sheet`, `.confirmationDialog`, `.alert`, `.fileImporter` or
// `.quickLookPreview` in the app is written on a Section, a HeadedSection, a Group or a ForEach.

/// The screen's one sheet for its sections.
@MainActor final class ScreenSheets: ObservableObject {
    struct Shown: Identifiable {
        let id: Int
        let content: AnyView
    }

    @Published fileprivate var shown: Shown?
    private var serial = 0
    private var closed: (() -> Void)?

    /// Whether the screen's sheet is open.
    var isOpen: Bool { shown != nil }

    /// Opens `content` as the screen's sheet. A second press while one is open (or closing) opens
    /// nothing. `onDismiss` runs once, after the sheet has closed, however it closed.
    func open<Content: View>(onDismiss: @escaping () -> Void = {}, @ViewBuilder content: () -> Content) {
        guard shown == nil else { return }
        didClose()      // a close that was never reported does not hold up the next sheet
        serial += 1
        closed = onDismiss
        shown = Shown(id: serial, content: AnyView(content()))
    }

    fileprivate func didClose() {
        let run = closed
        closed = nil
        run?()
    }
}

private struct ScreenSheetsKey: EnvironmentKey {
    static let defaultValue: ScreenSheets? = nil
}

extension EnvironmentValues {
    /// The sheet of the screen a section is drawn on; nil where the screen has no `.screenSheets()`.
    var screenSheets: ScreenSheets? {
        get { self[ScreenSheetsKey.self] }
        set { self[ScreenSheetsKey.self] = newValue }
    }
}

private struct ScreenSheetsHost: ViewModifier {
    @StateObject private var sheets = ScreenSheets()

    func body(content: Content) -> some View {
        content
            .environment(\.screenSheets, sheets)
            .sheet(item: Binding(get: { sheets.shown }, set: { if $0 == nil { sheets.shown = nil } }),
                   onDismiss: { sheets.didClose() }) { shown in
                shown.content
            }
    }
}

extension View {
    /// On a screen's list, once: the sections inside open their sheets through it (ScreenSheets).
    func screenSheets() -> some View { modifier(ScreenSheetsHost()) }
}
