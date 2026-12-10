import AppKit

/// The keys of a two-button question shown as an AppKit alert on a sheet (4.45.0 round 2,
/// IOS2-11): "Leave without saving …?" asked from a sheet's own stack of screens
/// (MacUnsaved.ask).
///
/// AppKit gives an alert's first button Return and its other buttons no key; Escape works only
/// for a button titled Cancel. So at that question Escape did nothing, and without "Keyboard
/// navigation" or VoiceOver "Discard changes" could not be pressed from the keyboard at all.
/// Now, as in the system's own "Don't Save" questions:
///   Return and Escape   the safe answer (Keep editing)
///   Command-D           the other answer (Discard changes)
///   Command-S           a third answer, where the question has one (Save, then go back)
///
/// The first button cannot hold both Return and Escape (AppKit puts Return back on the default
/// button whenever the alert is laid out), so Escape belongs to a button of no size inside the
/// alert that presses the first one. It is not an accessibility element and takes no keyboard
/// focus: VoiceOver and Tab find the same two buttons as before, with no extra stop.
/// Checked by a compiled test that sends these keys to this alert without showing it
/// (tests/ios_api_regression.py, "4.45.0 round 2").
@MainActor enum MacAlertKeys {
    static func give(_ alert: NSAlert, safe: NSButton, other: NSButton, otherKey: String = "d", save: NSButton? = nil) {
        other.keyEquivalent = otherKey
        other.keyEquivalentModifierMask = [.command]
        save?.keyEquivalent = "s"
        save?.keyEquivalentModifierMask = [.command]
        // The alert's views exist after this; a later layout keeps the button added below.
        alert.layout()
        let escape = NSButton(frame: .zero)
        escape.title = ""
        escape.isBordered = false
        escape.keyEquivalent = "\u{1b}"
        escape.refusesFirstResponder = true
        escape.setAccessibilityElement(false)
        escape.cell?.setAccessibilityElement(false)
        escape.target = safe
        escape.action = #selector(NSButton.performClick(_:))
        alert.window.contentView?.addSubview(escape)
    }
}
