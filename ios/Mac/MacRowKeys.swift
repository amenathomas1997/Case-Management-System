import AppKit
import Combine
import SwiftUI

// 4.45.0 (W2, MC5): the buttons, switches, pop-up menus and links inside the rows of a list, from
// the keyboard, on the Mac.
//
// On the Mac every SwiftUI List is a table. Tab stops on the table, the arrow keys move between
// the rows that can be selected, and nothing reaches a control drawn inside a row: Tab passes
// over it unless "Keyboard navigation" is turned on in System Settings, and a row that only holds
// buttons cannot even be selected. Edit note, Close (a practice quiz), Record withdrawn, Load
// older notes, a row's switch or pop-up menu were for the pointer, VoiceOver and Full Keyboard
// Access only. The owner's rule is that everything on the Mac is reachable from the keyboard.
//
// This is one mechanism for every list of the app (the window's and every sheet's), with nothing
// for a screen to adopt:
//   - With the keyboard in a list, Tab goes to the first control of the selected row, or of the
//     nearest row on screen that has one. A ring is drawn around that control.
//   - Tab and Shift-Tab (or Right and Left Arrow) move along the row's controls. Tab after the
//     last one leaves the list for the next field, as Tab does from any list; Shift-Tab before
//     the first one, or Escape, goes back to the list's rows.
//   - Up and Down Arrow go to the row above or below that has controls (also a row the arrow
//     keys cannot select, such as "Load older notes").
//   - Space or Return presses the control: a button is pressed, a switch is turned, a pop-up or
//     pull-down menu opens (and is then worked with the arrow keys and Return, as any menu), a
//     link is followed.
// A row that opens as a whole (OpenRow, ChoiceRow, a sidebar row) is not one of its controls:
// Return on the selected row opens it, as before. It is marked with `rowIdentifier`.
//
// How the controls are found: through the row's own accessibility elements (the role, the place
// on screen and the press action of each), so a new button in any row is covered the day it is
// written. The keyboard focus stays on the list throughout.
//
// 4.45.0 round 2 (IOS2-1): SwiftUI builds those elements only while it believes an assistive app
// is in use (the environment's `accessibilityEnabled`). With VoiceOver off and nothing else
// asking, a row answers with no elements at all, and asking for them from inside the app does
// not make SwiftUI build them (measured: a row view with no children, however often it is
// asked). So the app says so itself: `rowControlsPublished()` below sets that environment value
// for everything under the window's root (lists in sheets inherit it), and the elements are then
// built with the rows. tests/mac_rowkeys_probe compiles this file into a small app and runs it
// on a Mac whose VoiceOver is off (GitHub's runner).
//
// When no control can be found, for whatever reason, Tab is the system's own Tab: the key is
// handed on untouched, at once when the rows have published elements and none is a control, and
// otherwise after asking again for a quarter of a second (the same key press is then sent on to
// the window). Tab is never swallowed for nothing.
//
// 4.45.0 round 2 (older finding): a text box inside a row. AppKit leaves a text field that is in
// a table's row out of the Tab order (measured: Tab from the list went past it to the field after
// the list, with "Keyboard navigation" on too), so the From and To dates of the Utilization
// report, the invoice filters and a referral's note could be reached with the pointer or
// VoiceOver only. A text box is now a stop like a row's other controls, found as the view it is
// (not through accessibility):
//   - Tab from the list puts the cursor in the text box of the selected row, as it puts the ring
//     on a button. No ring: the box shows its own.
//   - In the box every key is the box's own, except Tab and Shift-Tab: they go to the row's next
//     or previous control. After the row's last control Tab goes to the first control of the row
//     below when that row has one (From, then To, then Run report), and otherwise leaves the
//     list; Shift-Tab before the first goes to the last control of the row above when it has one,
//     and otherwise back to the list's rows.
//   - This also holds for a box that was clicked into.
// From the ring nothing changes: Tab after a row's last control leaves the list.
//
// While VoiceOver is running none of this applies: VoiceOver reaches a row's controls with its
// own keys, and a ring that its cursor is not on would mislead (VO-Space would press something
// else). Tab then does what the system does.
//
// MacKeys (MacApp.swift) hands every key press of the app to `handle` first.
extension View {
    /// Has SwiftUI build the accessibility elements of everything inside, whether or not an
    /// assistive app is running: MacRowKeys finds a row's controls through them. On the window's
    /// root (MacScenes); a sheet's lists inherit it.
    ///
    /// Round 2 (WM2-0): only while VoiceOver is off. With VoiceOver on, nothing here applies
    /// (MacRowKeys hands every key on), so the value is left exactly as the system gives it and
    /// a VoiceOver user's app is, on this point, what 4.44.1 was. The value follows VoiceOver
    /// being switched on or off; the views inside are the same views either way (one modifier,
    /// no branch), so nothing is built again and nothing typed is lost when it changes.
    func rowControlsPublished() -> some View { modifier(RowControlsPublished()) }
}

private struct RowControlsPublished: ViewModifier {
    @State private var voiceOver = NSWorkspace.shared.isVoiceOverEnabled

    func body(content: Content) -> some View {
        content
            .transformEnvironment(\.accessibilityEnabled) { enabled in
                if MacRowKeys.publishes(voiceOver: voiceOver) { enabled = true }
            }
            .onReceive(NSWorkspace.shared.publisher(for: \.isVoiceOverEnabled).receive(on: RunLoop.main)) { voiceOver = $0 }
    }
}

@MainActor enum MacRowKeys {
    /// Whether the app itself says "build the rows' accessibility elements" (rowControlsPublished):
    /// only while VoiceOver is off.
    nonisolated static func publishes(voiceOver: Bool) -> Bool { !voiceOver }

    /// The accessibility identifier of a row that opens as a whole (set by OpenRow, ChoiceRow and
    /// the sidebar's rows): it is not one of the row's controls.
    nonisolated static let rowIdentifier = "cms.row"

    /// One control of a row.
    struct Control {
        let element: NSObject
        let role: String
        let label: String
        /// On screen (the screen's coordinates, as accessibility gives them).
        let frame: NSRect
        /// A text box: the keyboard goes into it, instead of the ring going around it.
        var field: NSTextField? = nil
    }

    /// The roles that are pressed: a button, a switch or checkbox, a pop-up menu, a pull-down
    /// menu, a link, a radio button, a disclosure triangle.
    private static let roles: Set<String> = ["AXButton", "AXCheckBox", "AXPopUpButton", "AXMenuButton", "AXLink",
                                              "AXRadioButton", "AXDisclosureTriangle"]

    /// The list whose controls have the ring (nil: the keys are the list's own).
    private static weak var table: NSTableView?
    private static var row = -1
    private static var index = 0
    private static let ring = MacRowRing()
    /// Where the ring last was, so Tab after a sheet closes comes back to the same control.
    private static weak var lastTable: NSTableView?
    private static var lastRow = -1
    private static var lastIndex = 0
    private static var lastSelection = -1
    /// Looking for the next row with controls (rows are being scrolled to and built): keys wait.
    private static var seeking = false
    /// Lists whose rows had published no elements when Tab was pressed, and were asked again
    /// (see `enter`): once for each list.
    private static let asked = NSHashTable<NSTableView>.weakObjects()
    /// The Tab that is waiting while a list's rows are asked again (see `enter`).
    private static var pending: (event: NSEvent, list: NSTableView, task: Task<Void, Never>)?
    /// How long after the Tab the rows are asked again (nanoseconds, one after the other).
    private static let retryWaits: [UInt64] = [60_000_000, 180_000_000]
    /// The key (Space, Return or Enter) that pressed a row's control and is still held down: its
    /// repeats press nothing, here or wherever the keyboard has gone since (IOS2-6).
    private static var heldKey: UInt16?
    /// The waiting Tab is being sent on: `handle` leaves it alone if it comes back here.
    private static var passing = false
    private static var observers: [Any] = []
    /// Whether VoiceOver is running. Replaced in the stand-alone probe when it runs on a Mac
    /// whose VoiceOver is on.
    static var voiceOverRunning: () -> Bool = { NSWorkspace.shared.isVoiceOverEnabled }
    /// Whether this window is the one being typed in. Replaced in the stand-alone probe, whose
    /// window stays off screen and is never made the key window.
    static var hasKeyboard: (NSWindow) -> Bool = { $0.isKeyWindow }
    /// Sends a key press that was held back on to its window, as the system would have.
    static var pass: (NSEvent) -> Void = { event in (event.window ?? NSApp.keyWindow)?.sendEvent(event) }

    /// The ring is on a control (the probe and the tests read these).
    static var isActive: Bool { table != nil }
    static var position: (row: Int, index: Int)? { table == nil ? nil : (row, index) }
    static var currentLabel: String? {
        guard let table else { return nil }
        let found = controls(in: table, row: row)
        return index < found.count ? found[index].label : nil
    }

    /// Once, at launch: a click anywhere, the list losing the keyboard, or its row going away
    /// takes the ring down.
    static func install() {
        guard observers.isEmpty else { return }
        if let monitor = NSEvent.addLocalMonitorForEvents(matching: [.leftMouseDown, .rightMouseDown, .otherMouseDown], handler: { event in
            MainActor.assumeIsolated { end() }
            return event
        }) { observers.append(monitor) }
        observers.append(NotificationCenter.default.addObserver(forName: NSApplication.didUpdateNotification, object: nil, queue: .main) { _ in
            MainActor.assumeIsolated { check() }
        })
    }

    /// A key press, before the app sees it. Nil when it was used here.
    static func handle(_ event: NSEvent) -> NSEvent? {
        guard event.type == .keyDown, !passing else { return event }
        // A key that pressed a row's control and is held down presses once: its repeats are
        // dropped, also after the press took the ring down, removed the row or opened a sheet
        // (a repeated Return would otherwise open the selected row or press the sheet's button).
        if event.isARepeat, heldKey == event.keyCode { return nil }
        if !event.isARepeat { heldKey = nil }
        // A key pressed while a Tab waits for a list's rows: the Tab goes on first, as the
        // system's own, and then this key is looked at where the keyboard now is.
        if pending != nil { settle() }
        guard !voiceOverRunning(),
              event.modifierFlags.intersection([.command, .control, .option]).isEmpty,
              let window = event.window ?? NSApp.keyWindow else {
            end(forget: false)
            return event
        }
        // The cursor is in a text box of a list's row: Tab and Shift-Tab move as among a row's
        // controls; every other key is the box's own.
        if let field = editedField(window.firstResponder), let list = enclosingList(field) {
            end(forget: false)
            guard event.keyCode == 48 else { return event }
            return tab(from: field, in: list, back: event.modifierFlags.contains(.shift), event)
        }
        guard let list = window.firstResponder as? NSTableView else {
            end(forget: false)
            return event
        }
        if let active = table, active !== list { end() }
        if seeking { return nil }
        let shift = event.modifierFlags.contains(.shift)
        switch event.keyCode {
        case 48:        // Tab
            if table == nil {
                // Shift-Tab from a list goes to the field before it, as always.
                return shift ? event : enter(list, event)
            }
            return step(shift ? -1 : 1, leaving: true, event)
        case 124:       // Right Arrow
            return table == nil ? event : step(1, leaving: false, event)
        case 123:       // Left Arrow
            return table == nil ? event : step(-1, leaving: false, event)
        case 125, 126:  // Down Arrow, Up Arrow
            guard table != nil else { return event }
            seek(event.keyCode == 125 ? 1 : -1, from: row, budget: 400)
            return nil
        case 49, 36, 76:    // Space, Return, Enter
            guard table != nil else { return event }
            // Once for each press of the key, however long it is held (IOS2-6).
            if !event.isARepeat {
                heldKey = event.keyCode
                press()
            }
            return nil
        case 53:        // Escape: back to the list's rows
            guard table != nil else { return event }
            end()
            return nil
        default:
            end()
            return event
        }
    }

    // MARK: Finding a row's controls

    /// The controls of a row that is built (on screen or just off it), in reading order.
    static func controls(in table: NSTableView, row: Int) -> [Control] {
        guard row >= 0, row < table.numberOfRows,
              let view = table.rowView(atRow: row, makeIfNecessary: false) else { return [] }
        var found: [Control] = []
        collect(view, depth: 0, into: &found)
        // The row's text boxes, each put where it is read: before the first control that comes
        // after it. The order of the other controls is not changed.
        var fields: [Control] = []
        collectFields(view, depth: 0, into: &fields)
        for field in fields.sorted(by: { precedes($0.frame, $1.frame) }) {
            let place = found.firstIndex { precedes(field.frame, $0.frame) } ?? found.count
            found.insert(field, at: place)
        }
        return found
    }

    /// The text boxes of a row that can be typed in: found as views, because a text field is a
    /// view of its own in the row whether or not SwiftUI has published the row's elements.
    private static func collectFields(_ view: NSView, depth: Int, into found: inout [Control]) {
        guard depth < 40, !view.isHidden else { return }
        if let field = view as? NSTextField {
            guard field.isEditable, field.isEnabled, field.acceptsFirstResponder, let window = field.window else { return }
            let frame = window.convertToScreen(field.convert(field.bounds, to: nil))
            guard frame.width > 0, frame.height > 0 else { return }
            var label = field.accessibilityLabel() ?? ""
            if label.isEmpty { label = field.placeholderString ?? "" }
            found.append(Control(element: field, role: "AXTextField", label: label, frame: frame, field: field))
            return
        }
        for child in view.subviews { collectFields(child, depth: depth + 1, into: &found) }
    }

    /// Whether `a` is read before `b` (the screen's coordinates: up is greater): the one on the
    /// line above, or the one further left on the same line.
    static func precedes(_ a: NSRect, _ b: NSRect) -> Bool {
        let overlap = min(a.maxY, b.maxY) - max(a.minY, b.minY)
        if overlap > min(a.height, b.height) / 2 { return a.minX < b.minX }
        return a.midY > b.midY
    }

    /// The text field being typed in: the first responder is the field, or the editor AppKit
    /// puts over it.
    private static func editedField(_ responder: NSResponder?) -> NSTextField? {
        if let field = responder as? NSTextField { return field }
        if let editor = responder as? NSTextView, editor.isFieldEditor {
            // Text being composed (an input method's marked text): its Tab is the input method's.
            if editor.hasMarkedText() { return nil }
            return editor.delegate as? NSTextField
        }
        return nil
    }

    private static func enclosingList(_ view: NSView) -> NSTableView? {
        var above = view.superview
        while let current = above {
            if let list = current as? NSTableView { return list }
            above = current.superview
        }
        return nil
    }

    private static func collect(_ object: NSObject, depth: Int, into found: inout [Control]) {
        guard depth < 40 else { return }
        let role = text(object, "accessibilityRole")
        if roles.contains(role) {
            // A control that is off, or the row itself (opened with Return), is not a stop.
            guard flag(object, "isAccessibilityEnabled"), text(object, "accessibilityIdentifier") != rowIdentifier else { return }
            let frame = rect(object, "accessibilityFrame")
            guard frame.width > 0, frame.height > 0 else { return }
            var label = text(object, "accessibilityLabel")
            if label.isEmpty { label = text(object, "accessibilityTitle") }
            if label.isEmpty { label = text(object, "accessibilityValue") }
            found.append(Control(element: object, role: role, label: label, frame: frame))
            return
        }
        for child in children(object) { collect(child, depth: depth + 1, into: &found) }
    }

    // SwiftUI's accessibility elements answer these messages but do not declare the protocol,
    // so each is sent by name, and only to an object that answers it.
    private static func value(_ object: NSObject, _ name: String) -> Any? {
        let selector = NSSelectorFromString(name)
        guard object.responds(to: selector) else { return nil }
        return object.perform(selector)?.takeUnretainedValue()
    }
    private static func text(_ object: NSObject, _ name: String) -> String { (value(object, name) as? String) ?? "" }
    private static func children(_ object: NSObject) -> [NSObject] {
        ((value(object, "accessibilityChildren") as? [Any]) ?? []).compactMap { $0 as? NSObject }
    }
    private static func flag(_ object: NSObject, _ name: String) -> Bool {
        let selector = NSSelectorFromString(name)
        guard object.responds(to: selector), let method = object.method(for: selector) else { return false }
        typealias Function = @convention(c) (AnyObject, Selector) -> Bool
        return unsafeBitCast(method, to: Function.self)(object, selector)
    }
    private static func rect(_ object: NSObject, _ name: String) -> NSRect {
        let selector = NSSelectorFromString(name)
        guard object.responds(to: selector), let method = object.method(for: selector) else { return .zero }
        typealias Function = @convention(c) (AnyObject, Selector) -> NSRect
        return unsafeBitCast(method, to: Function.self)(object, selector)
    }

    /// Whether SwiftUI has published the accessibility elements of the list's rows on screen. A
    /// row whose elements are built answers with at least one element that is not a view (its
    /// text, if nothing else); a row whose elements are not built answers with none.
    static func published(_ list: NSTableView) -> Bool {
        let visible = list.rows(in: list.visibleRect)
        guard visible.length > 0 else { return false }
        for candidate in visible.location..<(visible.location + visible.length) {
            if let view = list.rowView(atRow: candidate, makeIfNecessary: false), hasElement(view, depth: 0) { return true }
        }
        return false
    }

    private static func hasElement(_ object: NSObject, depth: Int) -> Bool {
        guard depth < 40 else { return false }
        if !(object is NSView) { return true }
        return children(object).contains { hasElement($0, depth: depth + 1) }
    }

    // MARK: Moving

    /// Tab in a list: to the control the ring was last on (if the list's selection has not moved
    /// since), else the first control of the selected row, else of the nearest built row that has
    /// one (after it first, then before it). No row with a control: Tab is the system's own.
    private static func enter(_ list: NSTableView, _ event: NSEvent) -> NSEvent? {
        if let start = startRow(list) {
            begin(list, row: start.row, index: start.index)
            return nil
        }
        // Nothing found. If the rows have published their elements and none is a control (most
        // lists: rows that open as a whole), or the list has no rows, or this list has been
        // asked again before, the key goes on to the system untouched.
        guard !asked.contains(list), list.rows(in: list.visibleRect).length > 0, !published(list) else { return event }
        // The rows have published nothing (yet). The Tab waits while they are asked again, and
        // then either enters the row or is sent on to the window as the same key press.
        asked.add(list)
        let task = Task { @MainActor in
            for wait in retryWaits {
                try? await Task.sleep(nanoseconds: wait)
                guard !Task.isCancelled, let waiting = pending, waiting.list === list else { return }
                guard table == nil, list.window?.firstResponder === list else {
                    // The keyboard has been taken elsewhere (a click): the Tab is dropped.
                    pending = nil
                    return
                }
                if let start = startRow(list) {
                    pending = nil
                    begin(list, row: start.row, index: start.index)
                    return
                }
                if published(list) { break }
            }
            if !Task.isCancelled, pending?.list === list { settle() }
        }
        pending = (event, list, task)
        return nil
    }

    /// The waiting Tab goes on to its window, as the system's own Tab.
    private static func settle() {
        guard let waiting = pending else { return }
        pending = nil
        waiting.task.cancel()
        guard waiting.list.window?.firstResponder === waiting.list else { return }
        passing = true
        pass(waiting.event)
        passing = false
    }

    private static func startRow(_ list: NSTableView) -> (row: Int, index: Int)? {
        if lastTable === list, lastSelection == list.selectedRow {
            let count = controls(in: list, row: lastRow).count
            if count > 0 { return (lastRow, min(lastIndex, count - 1)) }
        }
        let visible = list.rows(in: list.visibleRect)
        guard visible.length > 0 else { return nil }
        let first = visible.location, last = visible.location + visible.length - 1
        let selected = list.selectedRow
        let from = selected >= first && selected <= last ? selected : first
        for candidate in Array(from...last) + Array((first..<from).reversed()) where !controls(in: list, row: candidate).isEmpty {
            return (candidate, 0)
        }
        return nil
    }

    /// The keyboard goes to the control at `newIndex` of `newRow`: the ring around a button, a
    /// switch or a menu, with the keyboard on the list; the cursor into a text box.
    private static func begin(_ list: NSTableView, row newRow: Int, index newIndex: Int) {
        let found = controls(in: list, row: newRow)
        guard !found.isEmpty, let window = list.window else { end(); return }
        let place = min(max(newIndex, 0), found.count - 1)
        if let field = found[place].field {
            end()
            list.scrollRowToVisible(newRow)
            window.makeFirstResponder(field)
            return
        }
        if window.firstResponder !== list, !window.makeFirstResponder(list) { end(); return }
        table = list
        row = newRow
        index = place
        // Round 2 (WM2-3): the row is brought into view first, for a ring as for a text box. Tab
        // took any row that was partly in view (cut off at the bottom, or under the toolbar), so
        // the ring could be drawn where it could not be seen while Space pressed its button.
        list.scrollRowToVisible(newRow)
        show()
    }

    /// Tab or Shift-Tab with the cursor in a text box of a row.
    private static func tab(from field: NSTextField, in list: NSTableView, back: Bool, _ event: NSEvent) -> NSEvent? {
        let at = list.row(for: field)
        let found = controls(in: list, row: at)
        // A box this file does not count as a stop (it is off, or not in a row): the system's Tab.
        guard at >= 0, let place = found.firstIndex(where: { $0.field === field }) else { return event }
        if back {
            if place > 0 { begin(list, row: at, index: place - 1); return nil }
            // The row above, when it has controls (To, back to From): its last one.
            let above = controls(in: list, row: at - 1)
            if !above.isEmpty { begin(list, row: at - 1, index: above.count - 1); return nil }
            // Back to the list's rows, as Shift-Tab before a row's first button.
            return list.window?.makeFirstResponder(list) == true ? nil : event
        }
        if place + 1 < found.count { begin(list, row: at, index: place + 1); return nil }
        // The row below, when it has controls (From, then To, then Run report): its first one.
        if !controls(in: list, row: at + 1).isEmpty { begin(list, row: at + 1, index: 0); return nil }
        return leave(list, forward: true) ? nil : event
    }

    /// Along the row. `leaving`: Tab past the last control leaves the list, Shift-Tab before the
    /// first goes back to its rows; the arrow keys stop at the ends.
    private static func step(_ by: Int, leaving: Bool, _ event: NSEvent) -> NSEvent? {
        guard let list = table else { return event }
        let count = controls(in: list, row: row).count
        let next = index + by
        if next < 0 {
            if leaving { end() }
            return nil
        }
        if next >= count {
            guard leaving else { return nil }
            end()
            return leave(list, forward: true) ? nil : event
        }
        begin(list, row: row, index: next)
        return nil
    }

    /// The keyboard to the first field after the list (not to anything inside it).
    @discardableResult private static func leave(_ list: NSTableView, forward: Bool) -> Bool {
        guard let window = list.window else { return false }
        if let (last, view) = keyViewAfter(list) {
            window.selectKeyView(following: last)
            // With "Keyboard navigation" on, the view after `last` may be passed over for one
            // inside the list: then the view itself is given the keyboard.
            if inside(window.firstResponder, list) { return window.makeFirstResponder(view) }
            return true
        }
        // The window's Tab order is not known at this moment: AppKit works it out again when it
        // is next needed, and until then the list answers that nothing follows it (measured
        // after the keyboard came back to the list from a text box in a row). AppKit's own step
        // from the list works it out; the order is then read again if that step stayed inside.
        let before = window.firstResponder
        window.selectKeyView(following: list)
        if window.firstResponder !== before, !inside(window.firstResponder, list) { return true }
        if let (_, view) = keyViewAfter(list), window.makeFirstResponder(view) { return true }
        // Still nowhere to go: the keyboard is put back, and the key is the system's.
        if window.firstResponder !== before { window.makeFirstResponder(before) }
        return false
    }

    /// The first view after the list in the window's Tab order that is not inside the list, and
    /// the view just before it.
    private static func keyViewAfter(_ list: NSTableView) -> (last: NSView, view: NSView)? {
        var last: NSView = list
        var next = list.nextValidKeyView
        var steps = 0
        while let view = next, steps < 1000 {
            if view !== list, !view.isDescendant(of: list) { return (last, view) }
            last = view
            next = view.nextValidKeyView
            steps += 1
        }
        return nil
    }

    /// Whether the keyboard is on the list or on something inside it.
    private static func inside(_ responder: NSResponder?, _ list: NSTableView) -> Bool {
        guard let view = responder as? NSView else { return responder == nil }
        return view === list || view.isDescendant(of: list)
    }

    /// To the next row (after or before) that has controls. A row that is not built yet is
    /// scrolled to first, and looked at on the next turn of the run loop.
    private static func seek(_ by: Int, from start: Int, budget: Int) {
        guard let list = table else { return }
        var candidate = start + by
        var left = budget
        while candidate >= 0, candidate < list.numberOfRows, left > 0 {
            if list.rowView(atRow: candidate, makeIfNecessary: false) == nil {
                // A page at a time: the row not built yet goes to the top of the list (going
                // down) or to its foot (going up), which builds the rows after or before it.
                let target = list.rect(ofRow: candidate), visible = list.visibleRect
                list.scroll(NSPoint(x: visible.minX, y: max(0, by > 0 ? target.minY : target.maxY - visible.height)))
                let remaining = left - 1, resume = candidate - by
                seeking = true
                ring.removeFromSuperview()
                Task { @MainActor in
                    try? await Task.sleep(nanoseconds: 50_000_000)
                    seeking = false
                    guard table === list else { return }
                    seek(by, from: resume, budget: remaining)
                }
                return
            }
            let count = controls(in: list, row: candidate).count
            if count > 0 {
                list.scrollRowToVisible(candidate)
                begin(list, row: candidate, index: min(index, count - 1))
                return
            }
            candidate += by
            left -= 1
        }
        // No such row: the ring goes back to where it was.
        list.scrollRowToVisible(row)
        if list.rowView(atRow: row, makeIfNecessary: false) == nil {
            // Its row was scrolled away while looking: shown again on the next turn.
            seeking = true
            Task { @MainActor in
                try? await Task.sleep(nanoseconds: 50_000_000)
                seeking = false
                if table === list { show() }
            }
        } else {
            show()
        }
        NSSound.beep()
    }

    // MARK: Pressing

    private static func press() {
        guard let list = table else { return }
        let found = controls(in: list, row: row)
        guard index < found.count else { end(); return }
        let control = found[index]
        var done = flag(control.element, "accessibilityPerformPress")
        if !done, control.role == "AXPopUpButton" || control.role == "AXMenuButton" {
            done = flag(control.element, "accessibilityPerformShowMenu")
        }
        if !done { NSSound.beep() }
        // If the press opens a sheet, Tab in the list afterwards comes back to this control.
        lastTable = list
        lastRow = row
        lastIndex = index
        lastSelection = list.selectedRow
        // The press may have changed the row (a switch), removed it (Mark completed) or opened a
        // sheet: the ring is put back on what is there now, or taken down.
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 300_000_000)
            check()
            if table != nil { show() }
        }
    }

    // MARK: The ring

    private static func show() {
        guard let list = table, let window = list.window,
              let view = list.rowView(atRow: row, makeIfNecessary: false) else { end(); return }
        let found = controls(in: list, row: row)
        guard !found.isEmpty else { end(); return }
        index = min(max(index, 0), found.count - 1)
        // The row changed under the ring and a text box is where the button was: the ring goes
        // down. The cursor is put into a box only by Tab or an arrow key (`begin`).
        guard found[index].field == nil else { end(forget: false); return }
        let inWindow = window.convertFromScreen(found[index].frame)
        let frame = view.convert(inWindow, from: nil).insetBy(dx: -6, dy: -6).intersection(view.bounds)
        if ring.superview !== view { view.addSubview(ring, positioned: .above, relativeTo: nil) }
        ring.frame = frame
        ring.needsDisplay = true
    }

    /// Takes the ring down: the keys are the list's own again. `forget`: the person left the
    /// row's controls themselves (Tab, Escape, another key), so the place is not kept.
    static func end(forget: Bool = true) {
        if forget { lastTable = nil }
        guard table != nil || ring.superview != nil else { return }
        table = nil
        ring.removeFromSuperview()
    }

    /// After every event: the ring goes when its list no longer has the keyboard, its window is
    /// not the one being typed in, or its row has been replaced.
    private static func check() {
        guard !seeking else { return }
        guard let list = table else {
            if ring.superview != nil { ring.removeFromSuperview() }
            return
        }
        guard let window = list.window, hasKeyboard(window), window.attachedSheet == nil,
              window.firstResponder === list, !voiceOverRunning(),
              let view = ring.superview as? NSTableRowView, list.row(for: view) == row else {
            end(forget: false)
            return
        }
    }
}

/// The ring around the control the keyboard is on: two rings, white outside and black inside, so
/// one of them shows against any row (plain, selected, light or dark): 2 points each (WCAG 2.4.7,
/// 2.4.11 and 2.4.13: at least 3:1 against what is next to it, whatever that is).
final class MacRowRing: NSView {
    override var isFlipped: Bool { true }
    override var isOpaque: Bool { false }
    override func hitTest(_ point: NSPoint) -> NSView? { nil }
    override func isAccessibilityElement() -> Bool { false }
    override func draw(_ dirtyRect: NSRect) {
        let outer = NSBezierPath(roundedRect: bounds.insetBy(dx: 1, dy: 1), xRadius: 7, yRadius: 7)
        outer.lineWidth = 2
        NSColor.white.setStroke()
        outer.stroke()
        let inner = NSBezierPath(roundedRect: bounds.insetBy(dx: 3, dy: 3), xRadius: 5, yRadius: 5)
        inner.lineWidth = 2
        NSColor.black.setStroke()
        inner.stroke()
    }
}
