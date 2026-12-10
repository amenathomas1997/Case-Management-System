import AppKit
import SwiftUI

// The Mac app's Tab-into-a-row keys (ios/Mac/MacRowKeys.swift), run for real.
//
// This program is compiled together with the app's own MacRowKeys.swift (run.sh; nothing of it
// is copied here) into a small SwiftUI app with five lists, and drives the same entry point the
// app's key monitor calls (MacRowKeys.handle) with key presses made in this process. A key that
// MacRowKeys hands back is given to the window, as the system would have.
//
// It answers the question nobody could answer on the owner's Mac, where VoiceOver is always on:
// with VoiceOver OFF, does Tab reach the controls inside a list row? MacRowKeys switches itself
// off while VoiceOver runs, so that is the only case it is for. GitHub's macOS runner has a
// window server and no VoiceOver, and runs this after the Mac build.
//
// It disturbs nothing: the process keeps the activation policy a command-line program starts
// with ("prohibited": no Dock icon, no menu bar, and the system will not activate it), its window
// is placed far off every screen, behind everything, and cannot become the key window, and no
// event is posted to the system or to another process. If the process were activated all the
// same, it gives the keyboard back at once and stops.
//
// ONLY ON GITHUB'S TEST MAC (round 2, WM2-0). This program makes an app object and a window
// and moves the keyboard inside its own process. On a person's own Mac that can draw a screen
// reader into a window nobody can see, so it does nothing there, in either mode, however it
// was started (by run.sh or by name): `run()` returns before the first line that touches
// AppKit unless the environment's GITHUB_ACTIONS is "true" (ProbeGuard, Foundation only), and
// then again, before NSApplication.shared, if VoiceOver is running. No other setting opens it,
// and there is no way to run it "as if VoiceOver were off".
//
// The first line printed on GitHub is "VoiceOver: off".
//
// PROBE_UNSERVED=1: the program does not finish launching, so no assistive app can ask it
// anything (the second of run.sh's two runs).
//
// Exit status: 0 when every check passed or nothing was run (SKIPPED), 1 when one failed, 2
// when it could not run, 4 when a check failed and an assistive app began asking this process
// for its accessibility elements during the run. Nothing is run again after a 4: run.sh
// reports it as a failure.

/// Whether this program may do anything at all. Foundation only.
enum ProbeGuard {
    static func allowed(environment: [String: String]) -> Bool { environment["GITHUB_ACTIONS"] == "true" }
    static let skipped = "SKIPPED This probe runs only on GitHub's test Mac. Nothing was run."
    static let skippedVoiceOver = "SKIPPED VoiceOver is running. Nothing was run."
}

@MainActor final class Model: ObservableObject {
    static let shared = Model()
    @Published var selected: [String: Int?] = ["switch": 1, "text": 1, "bare": 1, "late": 1, "boxes": 1]
    @Published var flags: [String: Bool] = [:]
    /// Presses of each button, by its label.
    var presses: [String: Int] = [:]
    @Published var after: [String: String] = [:]
    func pressed(_ label: String) { presses[label, default: 0] += 1 }
}

/// A list whose rows hold a disabled button, a bordered button, a borderless button and a
/// switch (`controls`), or text only; with a text box after it.
struct ProbeList: View {
    let name: String
    let controls: Bool
    @ObservedObject var model = Model.shared

    var body: some View {
        VStack {
            List(selection: Binding(get: { model.selected[name] ?? nil }, set: { model.selected[name] = $0 })) {
                ForEach(0..<4, id: \.self) { i in
                    HStack {
                        Text("\(name) row \(i)")
                        if controls {
                            Button("Off \(i)") { model.pressed("Off \(i)") }.buttonStyle(.bordered).disabled(true)
                            Button("Edit \(i)") { model.pressed("Edit \(i)") }.buttonStyle(.bordered)
                            Button("More \(i)") { model.pressed("More \(i)") }.buttonStyle(.borderless)
                            Toggle("Flag \(i)", isOn: Binding(get: { model.flags["\(name) \(i)"] ?? false },
                                                               set: { model.flags["\(name) \(i)"] = $0 }))
                        }
                    }
                    .tag(i)
                }
            }
            TextField("After \(name)", text: Binding(get: { model.after[name] ?? "" }, set: { model.after[name] = $0 }))
        }
        .frame(width: 420)
    }
}

/// A list with text boxes in its rows, as the Utilization report's From and To dates are: text
/// only, From, To, a Run button, text only, a Note box with a Save note button; a text box after it.
struct BoxList: View {
    @ObservedObject var model = Model.shared
    private func text(_ name: String) -> Binding<String> {
        Binding(get: { model.after[name] ?? "" }, set: { model.after[name] = $0 })
    }
    var body: some View {
        VStack {
            List(selection: Binding(get: { model.selected["boxes"] ?? nil }, set: { model.selected["boxes"] = $0 })) {
                ForEach(0..<6, id: \.self) { i in
                    HStack {
                        Text("boxes row \(i)")
                        if i == 1 { TextField("From", text: text("From")) }
                        if i == 2 { TextField("To", text: text("To")) }
                        if i == 3 { Button("Run") { model.pressed("Run") }.buttonStyle(.bordered) }
                        if i == 5 {
                            TextField("Note", text: text("Note"))
                            Button("Save note") { model.pressed("Save note") }.buttonStyle(.bordered)
                        }
                    }
                    .tag(i)
                }
            }
            TextField("After boxes", text: text("After boxes"))
        }
        .frame(width: 420)
    }
}

/// From the left: a list under the app's own switch (`rowControlsPublished()`, as the app's
/// window root has it); rows without controls, under the same switch; then the first list twice
/// more, outside the switch, as every list was before 4.45.0 round 2; last, under the switch, a
/// list with text boxes in its rows.
struct ProbeRoot: View {
    var body: some View {
        HStack(spacing: 20) {
            HStack(spacing: 20) {
                ProbeList(name: "switch", controls: true)
                ProbeList(name: "text", controls: false)
            }
            .rowControlsPublished()
            ProbeList(name: "bare", controls: true)
            ProbeList(name: "late", controls: true)
            BoxList().rowControlsPublished()
        }
        .padding()
    }
}

/// A window that may sit outside every screen.
final class FarWindow: NSWindow {
    override func constrainFrameRect(_ frameRect: NSRect, to screen: NSScreen?) -> NSRect { frameRect }
    override var canBecomeKey: Bool { false }
    override var canBecomeMain: Bool { false }
}

@MainActor final class Probe {
    let window: NSWindow
    var failures = 0
    var checks = 0

    init(window: NSWindow) { self.window = window }

    func check(_ name: String, _ ok: Bool, _ detail: @autoclosure () -> String = "") {
        checks += 1
        if ok {
            print("PASS \(name)")
        } else {
            failures += 1
            let more = detail()
            print("FAIL \(name)" + (more.isEmpty ? "" : ": \(more)"))
        }
    }

    /// The app's event loop for a while (tasks, layout and SwiftUI's updates run).
    func pump(_ seconds: Double) {
        let end = Date().addingTimeInterval(seconds)
        while Date() < end {
            if let event = NSApp.nextEvent(matching: .any, until: Date().addingTimeInterval(0.01), inMode: .default, dequeue: true) {
                NSApp.sendEvent(event)
            }
        }
    }

    func key(_ code: UInt16, shift: Bool = false, repeated: Bool = false) -> NSEvent {
        let characters: String
        switch code {
        case 0: characters = "a"
        case 48: characters = shift ? "\u{19}" : "\t"
        case 49: characters = " "
        case 36: characters = "\r"
        case 53: characters = "\u{1b}"
        case 123: characters = "\u{F702}"
        case 124: characters = "\u{F703}"
        case 125: characters = "\u{F701}"
        case 126: characters = "\u{F700}"
        default: characters = ""
        }
        var flags: NSEvent.ModifierFlags = shift ? [.shift] : []
        if (123...126).contains(Int(code)) { flags.insert([.numericPad, .function]) }
        return NSEvent.keyEvent(with: .keyDown, location: .zero, modifierFlags: flags, timestamp: ProcessInfo.processInfo.systemUptime,
                                windowNumber: window.windowNumber, context: nil, characters: characters,
                                charactersIgnoringModifiers: characters, isARepeat: repeated, keyCode: code)!
    }

    /// The last key press made here, and what MacRowKeys handed back for it (nil: it used it).
    var lastEvent: NSEvent?
    var lastBack: NSEvent?

    /// One key press, as the app's key monitor treats it: MacRowKeys first; a key it hands back
    /// goes on to the window (the system's own handling). True when MacRowKeys used the key.
    @discardableResult func press(_ code: UInt16, shift: Bool = false, repeated: Bool = false, deliver: Bool = true) -> Bool {
        let event = key(code, shift: shift, repeated: repeated)
        lastEvent = event
        lastBack = MacRowKeys.handle(event)
        guard let back = lastBack else {
            pump(0.05)
            return true
        }
        if deliver { window.sendEvent(back) }
        pump(0.05)
        return false
    }

    /// The same key press that was made, handed back untouched.
    var handedBackUntouched: Bool { lastBack != nil && lastBack === lastEvent }

    enum Place: Equatable { case list, insideList, outside(String) }

    /// Where the keyboard is, relative to a list.
    func place(_ list: NSTableView) -> Place {
        guard let responder = window.firstResponder else { return .outside("nothing") }
        if responder === list { return .list }
        guard let view = responder as? NSView else { return .outside(String(describing: type(of: responder))) }
        if view.isDescendant(of: list) { return .insideList }
        if let text = view as? NSTextView, text.isFieldEditor, let field = text.delegate as? NSTextField {
            if field.isDescendant(of: list) { return .insideList }
            return .outside("text box '\(field.placeholderString ?? "")'")
        }
        return .outside(String(describing: type(of: view)))
    }

    /// The text box of this list that the cursor is in (its name), or nil.
    func box(_ list: NSTableView) -> String? {
        var field = window.firstResponder as? NSTextField
        if let text = window.firstResponder as? NSTextView, text.isFieldEditor { field = text.delegate as? NSTextField }
        guard let field, field.isDescendant(of: list) else { return nil }
        return field.placeholderString ?? ""
    }

    func labels(_ list: NSTableView, row: Int) -> [String] { MacRowKeys.controls(in: list, row: row).map { "\($0.role):\($0.label)" } }

    func focus(_ list: NSTableView) {
        MacRowKeys.end()
        _ = window.makeFirstResponder(list)
        pump(0.05)
    }
}

func tables(_ view: NSView, into found: inout [NSTableView]) {
    if let table = view as? NSTableView { found.append(table) }
    for child in view.subviews { tables(child, into: &found) }
}

@MainActor func run() -> Int32 {
    // Before anything of AppKit is touched: not on a person's own Mac, in either mode.
    guard ProbeGuard.allowed(environment: ProcessInfo.processInfo.environment) else {
        print(ProbeGuard.skipped)
        return 0
    }
    // On GitHub's Mac too: never beside a running VoiceOver, in either mode, and before
    // NSApplication.shared.
    guard !NSWorkspace.shared.isVoiceOverEnabled else {
        print(ProbeGuard.skippedVoiceOver)
        return 0
    }
    print("VoiceOver: off")
    let unserved = ProcessInfo.processInfo.environment["PROBE_UNSERVED"] == "1"
    let system = ProcessInfo.processInfo.operatingSystemVersion
    print("macOS \(system.majorVersion).\(system.minorVersion).\(system.patchVersion); " +
          (unserved ? "not launched as an app: no assistive app can ask this process anything"
                    : "launched as an app that cannot be activated"))

    let app = NSApplication.shared
    // A command-line program starts as "prohibited": it may not be activated. (As an
    // "accessory" a launched probe was once made the active app by the system.)
    if app.activationPolicy() != .prohibited { app.setActivationPolicy(.prohibited) }
    guard app.activationPolicy() == .prohibited else {
        print("FAIL the probe could not make sure it will not be activated; nothing was run")
        return 2
    }
    // Should it be activated all the same: the keyboard goes back at once, and the probe stops.
    NotificationCenter.default.addObserver(forName: NSApplication.didBecomeActiveNotification, object: nil, queue: nil) { _ in
        MainActor.assumeIsolated { NSApp.hide(nil) }
        print("FAIL the probe was activated; it gave the keyboard back and stopped")
        exit(2)
    }
    if !unserved { app.finishLaunching() }

    let window = FarWindow(contentRect: NSRect(x: 0, y: 0, width: 2300, height: 420), styleMask: [.titled], backing: .buffered, defer: false)
    let host = NSHostingView(rootView: ProbeRoot())
    window.contentView = host
    window.ignoresMouseEvents = true
    window.setFrameOrigin(NSPoint(x: -30000, y: -30000))
    if NSScreen.screens.contains(where: { $0.frame.intersects(window.frame) }) {
        print("FAIL the window could not be kept off screen (\(window.frame)); nothing was shown and nothing was run")
        return 2
    }
    // Ordered in behind everything, where no screen is: AppKit's Tab order only counts views in
    // a window that is ordered in.
    window.orderBack(nil)
    host.layoutSubtreeIfNeeded()

    let probe = Probe(window: window)
    probe.pump(0.3)
    var found: [NSTableView] = []
    tables(host, into: &found)
    found.sort { $0.convert($0.bounds, to: nil).minX < $1.convert($1.bounds, to: nil).minX }
    guard found.count == 5 else {
        print("FAIL the five lists were not built (found \(found.count))")
        return 2
    }
    let switched = found[0], textOnly = found[1], bare = found[2], late = found[3], boxes = found[4]

    // MacRowKeys' own gates. Its real VoiceOver test runs (VoiceOver is off, or nothing is run:
    // the top of this function). The window is never the key window (it must not take the
    // keyboard), so "this window has the keyboard" is answered for it. Everything else is the
    // app's code as it ships.
    MacRowKeys.hasKeyboard = { $0 === window }
    MacRowKeys.install()
    // What the system's own Tab does from a list depends on "Keyboard navigation" (System
    // Settings, Keyboard): with it on, Tab also stops on the controls inside the list.
    print("INFO Keyboard navigation (System Settings) is \(app.isFullKeyboardAccessEnabled ? "on" : "off") on this Mac")
    // A key press MacRowKeys held back and then sent on (its `pass`): noted here, then sent on
    // exactly as the app does it.
    var passedOn: [NSEvent] = []
    let appPass = MacRowKeys.pass
    MacRowKeys.pass = { event in
        passedOn.append(event)
        appPass(event)
    }

    let servedAtStart = MacRowKeys.published(bare)

    // 1. The list under the app's switch.
    var waited = 0.0
    while MacRowKeys.controls(in: switched, row: 1).isEmpty, waited < 2.0 {
        probe.pump(0.05)
        waited += 0.05
    }
    let expected = { (row: Int) in ["AXButton:Edit \(row)", "AXButton:More \(row)", "AXCheckBox:Flag \(row)"] }
    probe.check("under the app's switch a row's controls are found (a bordered button, a borderless button, a switch)",
                (0..<4).allSatisfy { probe.labels(switched, row: $0) == expected($0) },
                "found \((0..<4).map { probe.labels(switched, row: $0) })")
    print(String(format: "     (found %.2f s after the window was built)", waited))
    probe.check("a disabled button is not a stop",
                !(0..<4).contains { row in MacRowKeys.controls(in: switched, row: row).contains { $0.label.hasPrefix("Off") } })

    probe.focus(switched)
    probe.check("the list has the keyboard and row 1 is selected", probe.place(switched) == .list && switched.selectedRow == 1,
                "keyboard: \(probe.place(switched)), selected row \(switched.selectedRow)")

    var used = probe.press(48)
    probe.check("Tab from the list enters the first enabled control of the selected row",
                used && MacRowKeys.currentLabel == "Edit 1" && probe.place(switched) == .list,
                "used: \(used), ring on: \(MacRowKeys.currentLabel ?? "nothing"), keyboard: \(probe.place(switched))")

    probe.press(124)
    let right1 = MacRowKeys.currentLabel
    probe.press(124)
    let right2 = MacRowKeys.currentLabel
    probe.press(124)
    let right3 = MacRowKeys.currentLabel
    probe.check("Right Arrow moves along the row and stops at its last control",
                right1 == "More 1" && right2 == "Flag 1" && right3 == "Flag 1", "\(right1 ?? "-"), \(right2 ?? "-"), \(right3 ?? "-")")
    probe.press(123)
    let left1 = MacRowKeys.currentLabel
    probe.press(123)
    let left2 = MacRowKeys.currentLabel
    probe.press(123)
    let left3 = MacRowKeys.currentLabel
    probe.check("Left Arrow moves back and stops at its first control",
                left1 == "More 1" && left2 == "Edit 1" && left3 == "Edit 1", "\(left1 ?? "-"), \(left2 ?? "-"), \(left3 ?? "-")")
    probe.press(48)
    let tab1 = MacRowKeys.currentLabel
    probe.press(48, shift: true)
    let tab2 = MacRowKeys.currentLabel
    probe.check("Tab and Shift-Tab move along the row too", tab1 == "More 1" && tab2 == "Edit 1", "\(tab1 ?? "-"), \(tab2 ?? "-")")

    let model = Model.shared
    used = probe.press(49)
    probe.pump(0.45)
    probe.check("Space presses the button once", used && model.presses["Edit 1"] == 1, "pressed \(model.presses["Edit 1"] ?? 0) times")
    for _ in 0..<3 { probe.press(49, repeated: true) }
    probe.pump(0.45)
    probe.check("Space held down (three key repeats) presses nothing more", model.presses["Edit 1"] == 1,
                "pressed \(model.presses["Edit 1"] ?? 0) times")
    probe.check("the ring stays on the control after the press", MacRowKeys.currentLabel == "Edit 1", MacRowKeys.currentLabel ?? "nothing")
    probe.press(36)
    for _ in 0..<3 { probe.press(36, repeated: true) }
    probe.pump(0.45)
    probe.check("Return presses it once more, also when held down", model.presses["Edit 1"] == 2, "pressed \(model.presses["Edit 1"] ?? 0) times")

    probe.press(124)
    probe.press(49)
    probe.pump(0.45)
    probe.check("Space presses the borderless button once", MacRowKeys.currentLabel == "More 1" && model.presses["More 1"] == 1,
                "ring on \(MacRowKeys.currentLabel ?? "nothing"), pressed \(model.presses["More 1"] ?? 0) times")
    probe.press(124)
    probe.press(49)
    for _ in 0..<2 { probe.press(49, repeated: true) }
    probe.pump(0.45)
    probe.check("Space turns the switch on once (held down, it is not turned back)", model.flags["switch 1"] == true,
                "switch is \(model.flags["switch 1"] == true ? "on" : "off")")
    probe.check("nothing else was pressed", model.presses.keys.sorted() == ["Edit 1", "More 1"], "\(model.presses)")

    probe.press(125)
    probe.pump(0.2)
    let down = MacRowKeys.position
    probe.press(126)
    probe.pump(0.2)
    let up = MacRowKeys.position
    probe.check("Down and Up Arrow go to the row below and above", down?.row == 2 && up?.row == 1,
                "rows \(down?.row ?? -1), \(up?.row ?? -1)")

    used = probe.press(53)
    probe.check("Escape returns to the rows", used && !MacRowKeys.isActive && probe.place(switched) == .list,
                "used: \(used), ring: \(MacRowKeys.isActive), keyboard: \(probe.place(switched))")
    used = probe.press(48, shift: true, deliver: false)
    probe.check("Shift-Tab from the rows is left to the system", !used && !MacRowKeys.isActive)

    probe.press(48)
    let again = MacRowKeys.currentLabel
    probe.press(48)
    probe.press(48)
    let last = MacRowKeys.currentLabel
    used = probe.press(48)
    probe.pump(0.1)
    let left = probe.place(switched)
    var outside = false
    if case .outside = left { outside = true }
    probe.check("Tab after the last control leaves the list", again == "Edit 1" && last == "Flag 1" && !MacRowKeys.isActive && outside,
                "entered at \(again ?? "-"), last \(last ?? "-"), ring: \(MacRowKeys.isActive), keyboard: \(left)")
    print("     (the keyboard went to: \(left))")

    // 2. Rows without controls: Tab is the system's own, at once. (Where the system's Tab then
    // goes is the system's business, and in a window that is not on screen it may go nowhere.)
    probe.check("rows without controls publish their elements and have no control",
                MacRowKeys.published(textOnly) && (0..<4).allSatisfy { MacRowKeys.controls(in: textOnly, row: $0).isEmpty })
    probe.focus(textOnly)
    used = probe.press(48)
    probe.pump(0.1)
    probe.check("Tab in a list whose rows have no controls is handed back to the system untouched, at once",
                !used && probe.handedBackUntouched && !MacRowKeys.isActive && passedOn.isEmpty,
                "used: \(used), ring: \(MacRowKeys.isActive), held back and sent on: \(passedOn.count)")
    print("     (the system's Tab left the keyboard at: \(probe.place(textOnly)))")

    // 3. The same list outside the app's switch: what every list was before the switch.
    let barePublished = MacRowKeys.published(bare)
    let bareControls = !MacRowKeys.controls(in: bare, row: 1).isEmpty
    print("INFO outside the app's switch the rows " + (barePublished ? "have" : "have NOT") + " published their elements" +
          (bareControls ? " and the controls are found" : "") +
          (barePublished ? " (something else made SwiftUI build them: an assistive app, or the system)" :
                           " (this is why the app has the switch)"))
    if bareControls {
        probe.focus(bare)
        used = probe.press(48)
        probe.check("outside the switch, with the elements published by something else, Tab enters the row",
                    used && MacRowKeys.currentLabel == "Edit 1", "used: \(used), ring on: \(MacRowKeys.currentLabel ?? "nothing")")
        probe.press(53)
    } else {
        // What a Tab given straight to the window does from this list (MacRowKeys not asked).
        probe.focus(bare)
        window.sendEvent(probe.key(48))
        probe.pump(0.3)
        let systemResponder = window.firstResponder
        let systemPlace = probe.place(bare)

        probe.focus(bare)
        used = probe.press(48)
        let waiting = probe.lastEvent
        probe.check("outside the switch, with nothing published, the first Tab waits while the rows are asked again",
                    used && !MacRowKeys.isActive && passedOn.isEmpty && probe.place(bare) == .list,
                    "used: \(used), sent on already: \(passedOn.count), keyboard: \(probe.place(bare))")
        probe.pump(0.7)
        probe.check("and the same key press is then sent on to the window, once (never a dead key)",
                    passedOn.count == 1 && passedOn.first === waiting && !MacRowKeys.isActive,
                    "sent on \(passedOn.count) times, ring: \(MacRowKeys.isActive)")
        probe.check("where it does exactly what the system's own Tab does from that list",
                    window.firstResponder === systemResponder && probe.place(bare) == systemPlace,
                    "handed on: \(probe.place(bare)); the system's own: \(systemPlace)")
        print("     (the keyboard went to: \(probe.place(bare)))")
        probe.focus(bare)
        used = probe.press(48)
        probe.pump(0.1)
        probe.check("a later Tab in that list is handed back to the system untouched, at once (never a trap)",
                    !used && probe.handedBackUntouched && passedOn.count == 1, "used: \(used), sent on \(passedOn.count) times")

        // A key pressed while a Tab is waiting (the last list, not asked before): the Tab is sent
        // on first, then the key is looked at; nothing is sent on twice.
        probe.focus(late)
        let before = passedOn.count
        let lateTab = probe.key(48)
        let tabBack = MacRowKeys.handle(lateTab)
        let escape = probe.key(53)
        let escapeBack = MacRowKeys.handle(escape)
        let afterKey = passedOn.count
        probe.pump(0.7)
        probe.check("a key pressed while a Tab is waiting sends the Tab on first, once, and is then the system's own",
                    tabBack == nil && afterKey == before + 1 && passedOn.last === lateTab && escapeBack === escape
                        && passedOn.count == before + 1 && !MacRowKeys.isActive,
                    "Tab used: \(tabBack == nil), sent on \(passedOn.count - before) times, Escape handed back: \(escapeBack === escape)")
    }

    // 5. Text boxes in a list's rows (4.45.0 round 2): AppKit leaves them out of the Tab order.
    waited = 0.0
    while MacRowKeys.controls(in: boxes, row: 3).isEmpty, waited < 2.0 {
        probe.pump(0.05)
        waited += 0.05
    }
    let boxRows = (0..<6).map { probe.labels(boxes, row: $0) }
    probe.check("a text box in a row is a stop, in reading order with the row's buttons",
                boxRows == [[], ["AXTextField:From"], ["AXTextField:To"], ["AXButton:Run"], [], ["AXTextField:Note", "AXButton:Save note"]],
                "found \(boxRows)")
    probe.focus(boxes)
    used = probe.press(48)
    probe.check("Tab from the list puts the cursor in the text box of the selected row, with no ring",
                used && probe.box(boxes) == "From" && !MacRowKeys.isActive,
                "used: \(used), in box: \(probe.box(boxes) ?? "none"), keyboard: \(probe.place(boxes))")
    var typedKey = probe.press(0, deliver: false)
    let letterUntouched = !typedKey && probe.handedBackUntouched
    typedKey = probe.press(49, deliver: false)
    let spaceUntouched = !typedKey && probe.handedBackUntouched
    typedKey = probe.press(125, deliver: false)
    probe.check("in the box a letter, Space and Down Arrow are the box's own (handed back untouched; nothing is pressed)",
                letterUntouched && spaceUntouched && !typedKey && probe.handedBackUntouched && probe.box(boxes) == "From"
                    && Model.shared.presses["Run"] == nil,
                "letter: \(letterUntouched), Space: \(spaceUntouched), in box: \(probe.box(boxes) ?? "none")")
    used = probe.press(48)
    probe.check("Tab in the box goes to the text box of the row below", used && probe.box(boxes) == "To",
                "used: \(used), in box: \(probe.box(boxes) ?? "none"), keyboard: \(probe.place(boxes))")
    used = probe.press(48)
    probe.check("Tab again goes to the button of the row below: the ring, with the keyboard on the list",
                used && MacRowKeys.currentLabel == "Run" && probe.place(boxes) == .list,
                "used: \(used), ring on: \(MacRowKeys.currentLabel ?? "nothing"), keyboard: \(probe.place(boxes))")
    probe.press(49)
    probe.pump(0.4)
    probe.check("Space presses that button once", Model.shared.presses["Run"] == 1, "pressed \(Model.shared.presses["Run"] ?? 0) times")
    used = probe.press(48)
    probe.pump(0.1)
    var leftBoxes = false
    if case .outside = probe.place(boxes) { leftBoxes = true }
    probe.check("Tab after that button leaves the list (the keyboard had been in a text box of a row just before)",
                used && leftBoxes && !MacRowKeys.isActive, "used: \(used), keyboard: \(probe.place(boxes))")
    print("     (the keyboard went to: \(probe.place(boxes)))")
    Model.shared.selected["boxes"] = 5
    probe.pump(0.2)
    probe.focus(boxes)
    used = probe.press(48)
    let inNote = used && probe.box(boxes) == "Note"
    used = probe.press(48)
    let onSave = used && MacRowKeys.currentLabel == "Save note" && probe.place(boxes) == .list
    used = probe.press(48, shift: true)
    probe.check("in a row with a box and a button: Tab to the box, Tab to the button, Shift-Tab back into the box",
                inNote && onSave && used && probe.box(boxes) == "Note" && !MacRowKeys.isActive,
                "box: \(inNote), button: \(onSave), back in box: \(probe.box(boxes) ?? "none")")
    used = probe.press(48, shift: true)
    probe.check("Shift-Tab in a row's first box, under a row without controls, goes back to the list's rows",
                used && probe.place(boxes) == .list && !MacRowKeys.isActive, "used: \(used), keyboard: \(probe.place(boxes))")
    Model.shared.selected["boxes"] = 2
    probe.pump(0.2)
    probe.focus(boxes)
    used = probe.press(48)
    let inTo = used && probe.box(boxes) == "To"
    used = probe.press(48, shift: true)
    probe.check("Shift-Tab in a box goes to the text box of the row above", inTo && used && probe.box(boxes) == "From",
                "in To: \(inTo), used: \(used), in box: \(probe.box(boxes) ?? "none")")
    probe.focus(boxes)

    probe.check("the probe was never activated, and its window stayed off every screen and never took the keyboard",
                !app.isActive && !window.isKeyWindow && !NSScreen.screens.contains { $0.frame.intersects(window.frame) },
                "active: \(app.isActive), key window: \(window.isKeyWindow), frame: \(window.frame)")
    window.orderOut(nil)

    let label = "VoiceOver off: the case this test is for"
    if MacRowKeys.published(bare) != servedAtStart {
        print("INFO an assistive app began asking this process for its elements during the run")
        if probe.failures > 0 {
            print("RESULT DISTURBED (\(probe.failures) of \(probe.checks) checks failed while the rows were being built again). \(label)")
            return 4
        }
    }
    if probe.failures == 0 {
        print("RESULT PASS (\(probe.checks) checks). \(label)")
        return 0
    }
    print("RESULT FAIL (\(probe.failures) of \(probe.checks) checks failed). \(label)")
    return 1
}

@main struct Main {
    static func main() {
        setvbuf(stdout, nil, _IOLBF, 0)
        // Whatever happens, the program ends: nothing is left running.
        let watchdog = DispatchSource.makeTimerSource(queue: .global())
        watchdog.schedule(deadline: .now() + 45)
        watchdog.setEventHandler {
            print("FAIL the probe did not finish in 45 seconds")
            exit(3)
        }
        watchdog.resume()
        let status = MainActor.assumeIsolated { run() }
        exit(status)
    }
}
