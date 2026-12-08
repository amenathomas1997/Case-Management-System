import SwiftUI
#if os(iOS)
import UIKit
#endif

extension View {
    /// A stepper as one VoiceOver element: swipe up or down to change it, instead of
    /// flicking past its label to separate Decrement and Increment buttons. Only while VoiceOver
    /// is running (4.30.0): Voice Control, Switch Control and Full Keyboard Access need the
    /// stepper's own + and − buttons, which one element hid ("Tap Increment" did nothing).
    /// No hint: VoiceOver already says "adjustable".
    func voiceOverAdjustable<V: Strideable>(_ label: String, value: String, binding: Binding<V>,
                                            in range: ClosedRange<V>, step: V.Stride) -> some View {
        accessibilityElement(children: VoiceOverRows.children)
            .accessibilityLabel(label)
            .accessibilityValue(value)
            .accessibilityAdjustableAction { direction in
                switch direction {
                case .increment: binding.wrappedValue = Swift.min(range.upperBound, binding.wrappedValue.advanced(by: step))
                case .decrement: binding.wrappedValue = Swift.max(range.lowerBound, binding.wrappedValue.advanced(by: -step))
                @unknown default: break
                }
            }
    }
}

/// How a list row that is one VoiceOver stop (its buttons on the Actions rotor) exposes its
/// children. With VoiceOver running the row's parts are ignored, as before. Without it, Voice
/// Control and Switch Control still need the row's own buttons, so the row only contains them.
/// RootView re-renders the app when VoiceOver starts or stops (voiceOverStatusDidChange).
/// On the Mac (4.41.0) the row always contains its buttons: there VoiceOver and the keyboard
/// (Tab, Full Keyboard Access) reach them in the row, never only through an actions menu.
/// 4.44.0: a Mac row whose text and buttons were one labelled group is instead its text as one
/// item and its buttons beside it (onPhoneRow, macRowSummary).
enum VoiceOverRows {
    static var children: AccessibilityChildBehavior {
        #if os(macOS)
        .contain
        #else
        UIAccessibility.isVoiceOverRunning ? .ignore : .contain
        #endif
    }
}

extension View {
    /// 4.44.0: a list row's own accessibility on the iPhone only: there the row stays one
    /// VoiceOver stop with its actions on the Actions rotor (`apply`, exactly as before). On the
    /// Mac the row is not an element of its own (a labelled group around the row's buttons made
    /// VoiceOver say the row and "group", then needed two interactions and read every line again
    /// before a button): its text is one item (macRowSummary) and its buttons are items beside it.
    @ViewBuilder func onPhoneRow<V: View>(@ViewBuilder _ apply: (Self) -> V) -> some View {
        #if os(macOS)
        self
        #else
        apply(self)
        #endif
    }

    /// 4.44.0: on the Mac, a row's lines of text read as one item, `label` (the words the iPhone
    /// reads for the whole row); the row's buttons stay separate items next to it. Nothing on the
    /// iPhone, where the whole row is the one stop (onPhoneRow).
    @ViewBuilder func macRowSummary(_ label: String) -> some View {
        #if os(macOS)
        self.accessibilityElement(children: .ignore).accessibilityLabel(label)
        #else
        self
        #endif
    }

    /// Only on the Mac (`apply`); the iPhone unchanged.
    @ViewBuilder func onMac<V: View>(@ViewBuilder _ apply: (Self) -> V) -> some View {
        #if os(macOS)
        apply(self)
        #else
        self
        #endif
    }
}

/// Hours as VoiceOver should say them: "1 and a half hours", not "1.50".
func hoursSpoken(_ hours: Double) -> String {
    let whole = Int(hours), part = hours - Double(whole)
    let fraction = part == 0.25 ? "a quarter" : part == 0.5 ? "a half" : part == 0.75 ? "three quarters" : nil
    if let fraction { return whole == 0 ? "\(fraction) of an hour" : "\(whole) and \(fraction) hours" }
    if part != 0 { return String(format: "%g hours", hours) }   // e.g. 12.33 hours
    return whole == 1 ? "1 hour" : "\(whole) hours"
}

/// A double-tap on a row whose only actions are on the Actions rotor: say so, rather than
/// letting VoiceOver tap whatever button sits at the row's centre.
func announceRowActions() {
    // On the Mac the row's buttons are in the row itself (VoiceOverRows), so there is nothing to say.
    guard !Platform.isMac else { return }
    A11y.announce("Swipe up or down to choose an action.")
}

/// At the accessibility text sizes a menu picker's choice is cut short in the middle
/// ("Activ…aining", found in the 4.26.0 Dynamic Type check): there the pickers in a form open
/// their choices on a screen of their own instead, with the label and the whole choice shown.
/// Only in a form inside a NavigationStack (that style needs one to push its screen): ErrorFocusForm
/// says so with `inNavigationStack`; elsewhere pickers keep the menu style. The choice is made
/// once, when the form first appears, so changing the text size with a form open does not
/// rebuild it (its scroll position and focus stay).
/// Controls fixed below a conversation (4.29.0): at the accessibility text sizes, or in
/// landscape, they can be taller than the screen, which squeezed the conversation to nothing
/// and pushed the last controls (Send, the microphone, Accept and try again) out of reach.
/// There they scroll within at most `maxHeight`; otherwise they are laid out as before.
struct ScrollsWhenCramped: ViewModifier {
    let maxHeight: CGFloat
    @Environment(\.dynamicTypeSize) private var typeSize
    @Environment(\.verticalSizeClass) private var verticalSizeClass

    func body(content: Content) -> some View {
        if typeSize.isAccessibilitySize || verticalSizeClass == .compact {
            ScrollView { content }
                .frame(maxHeight: max(120, maxHeight))
        } else {
            content
        }
    }
}

struct ReadablePickers: ViewModifier {
    let inNavigationStack: Bool
    @Environment(\.dynamicTypeSize) private var typeSize
    @State private var decided: Bool?

    func body(content: Content) -> some View {
        let push = decided ?? (inNavigationStack && typeSize.isAccessibilitySize)
        Group {
            if push {
                content.pickerStyle(.navigationLink)
            } else {
                content
            }
        }
        .onAppear { if decided == nil { decided = push } }
    }
}

/// A segmented picker that grows with the text (4.30.0): segment titles stay at one fixed size
/// whatever the text size, so at the accessibility sizes the picker is a menu button instead,
/// whose text is the person's size. Its label stays hidden, as a segmented picker's is.
struct SegmentedUnlessLargeText: ViewModifier {
    @Environment(\.dynamicTypeSize) private var typeSize
    func body(content: Content) -> some View {
        if typeSize.isAccessibilitySize {
            content.pickerStyle(.menu).labelsHidden()
                .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
        } else {
            content.pickerStyle(.segmented)
        }
    }
}
