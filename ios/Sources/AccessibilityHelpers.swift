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

/// How a row's words, or a stepper, become one VoiceOver stop. With VoiceOver running the parts
/// are ignored and the label is read. Without it, Voice Control and Switch Control still need
/// what is inside (a stepper's + and −), so the element only contains them.
/// RootView re-renders the app when VoiceOver starts or stops (voiceOverStatusDidChange).
/// 4.45.0 (IP1): this is only ever put on a row's words (or a stepper), never on a row that has
/// buttons in it. Until then an iPhone row with buttons was one stop and its buttons (Edit,
/// Delete, Snooze, Cancel reservation…) were hidden from VoiceOver and offered only on the
/// Actions rotor, which broke the rule "nothing reachable only through the rotor". Now, as on
/// the Mac since 4.44.0, a row's words are one stop (rowSummary) and each of its buttons is the
/// next stop, named with its item; the Actions rotor keeps the same actions as a shortcut.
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
    /// Only on the iPhone (`apply`): the Actions rotor shortcuts on a row's words, or a row's
    /// long-press menu. Since 4.45.0 (IP1) never the row as one stop that hides its buttons: on
    /// both platforms a row is not an element of its own (on the Mac a labelled group around the
    /// row's buttons made VoiceOver say the row and "group", then needed two interactions; on
    /// the iPhone it left the buttons on the rotor only): its text is one item (rowSummary) and
    /// its buttons are items beside it.
    @ViewBuilder func onPhoneRow<V: View>(@ViewBuilder _ apply: (Self) -> V) -> some View {
        #if os(macOS)
        self
        #else
        apply(self)
        #endif
    }

    /// A row's lines of text read as one item, `label`; the row's buttons stay separate items
    /// next to it, each reached by swiping (or Tab) as well as on the Actions rotor. The Mac's
    /// since 4.44.0 (macRowSummary), the iPhone's too since 4.45.0 (IP1).
    func rowSummary(_ label: String) -> some View {
        accessibilityElement(children: .ignore).accessibilityLabel(label)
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

/// A double-tap on a row's words (Tasks, Schedule), which do nothing themselves: say where the
/// actions are, the buttons after the words and the same on the Actions rotor.
func announceRowActions() {
    // On the Mac the row's buttons are in the row itself (VoiceOverRows), so there is nothing to say.
    guard !Platform.isMac else { return }
    A11y.announce("The buttons for this row come next. They are also in the Actions rotor.")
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
    /// The name of the group of segments, with its help. Only the segmented control takes it:
    /// a menu picker says its own title (PickerTitle), and a label put on it from outside took
    /// its choice away or doubled it (round 1, WI1).
    var spokenName: String? = nil
    @Environment(\.dynamicTypeSize) private var typeSize
    func body(content: Content) -> some View {
        if typeSize.isAccessibilitySize {
            content.pickerStyle(.menu).labelsHidden()
                .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
        } else if let spokenName {
            content.pickerStyle(.segmented).accessibilityLabel(spokenName)
        } else {
            content.pickerStyle(.segmented)
        }
    }
}

// MARK: - The iPhone's AAA colours and controls (4.45.0)

extension View {
    /// 4.45.0 (IP2, IP8): a destructive button drawn in a list, a form or a row (not one in a
    /// system dialog or menu) in the app's own red instead of the system's. System red text is
    /// 3.55:1 on white and 3.18:1 on the grouped background. The words are
    /// Color.destructiveLabel; the tint, which a bordered button turns into its fill, is the
    /// dark red Color.alertFill in both appearances, so the words are 7:1 or more on a plain
    /// row and on a bordered button's fill. Measured in the simulator: #6B1212 is 12.2:1 on
    /// a white row and 8.8:1 on the button's fill (#EDD6D6); #FFC2BC is 11.1:1 on a #1C1C1E
    /// row and 9.9:1 on the fill (#3C1C1D); worked out for a #2C2C2E sheet row, 9.1:1 and
    /// 8.5:1. (Color.alertRed as both tint and words was 5.9:1 and 5.4:1 on the fill.) The
    /// role stays, so VoiceOver and the system still know the button is destructive. Nothing
    /// on the Mac, whose buttons the Mac review covered.
    @ViewBuilder func destructiveTint() -> some View {
        #if os(macOS)
        self
        #else
        self.tint(Color.alertFill).foregroundStyle(Color.destructiveLabel)
        #endif
    }
}

// MARK: - Rows of a form folded away until asked for (4.45.0 round 1, MR2)

/// A part of a form that is folded away until the person asks for it.
/// On the iPhone it is a DisclosureGroup, as before. On the Mac a DisclosureGroup inside a Form
/// is a disclosure triangle with no accessibility action that cannot take the keyboard focus
/// (seen in the running app's accessibility tree: pressing it, setting its value and setting
/// "disclosing" all left it closed), so VoiceOver and the keyboard could not open "Generate
/// from messy notes", "More than one session", "Text of the recording" or "The email as
/// received". There it is a real button named with what it does now (`show`, then `hide`), and
/// the rows appear under it.
struct FoldedRows<Label: View, Content: View>: View {
    private let show: String
    private let hide: String
    private let help: String
    private let outside: Binding<Bool>?
    @State private var own = false
    private let content: () -> Content
    private let label: () -> Label

    /// `show`, `hide`: the Mac button's name while the rows are folded away, and while they are
    /// shown. `help`: on the iPhone, shown under the row's name as part of the row, so it is
    /// read with the name on every system (round 2, WI2-10: put on the whole group from
    /// outside it was a hint before iOS 18, and on iOS 18 nothing in the code said whether
    /// the rows inside were given it too). `isExpanded`: the screen's own state, when it opens
    /// the rows itself; otherwise this keeps it.
    init(show: String, hide: String, help: String = "", isExpanded: Binding<Bool>? = nil,
         @ViewBuilder content: @escaping () -> Content, @ViewBuilder label: @escaping () -> Label) {
        self.show = show
        self.hide = hide
        self.help = help
        self.outside = isExpanded
        self.content = content
        self.label = label
    }

    var body: some View {
        let open = outside ?? $own
        #if os(macOS)
        Button(open.wrappedValue ? hide : show) { open.wrappedValue.toggle() }
        if open.wrappedValue { content() }
        #else
        DisclosureGroup(isExpanded: open) { content() } label: {
            if help.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
                label()
            } else {
                VStack(alignment: .leading, spacing: 2) {
                    label()
                    Text(help).font(.caption).foregroundStyle(Color.secondaryText)
                        .fixedSize(horizontal: false, vertical: true)
                }
            }
        }
        #endif
    }
}

// MARK: - Bordered buttons at 7:1 on their own fill (4.45.0 round 1, WI3 and IP8)

/// The colours of a bordered button on the iPhone, worked out from the brand colour so that the
/// words are 7:1 or more against the button's own fill, for any brand colour (the white-label
/// asset CMSBrand can be anything). Foundation only: the tests compile it alone.
///
/// A bordered button draws its fill from its tint: 18% of it over what is behind in the light
/// appearance, 25% in the dark (measured in the simulator, on a pushed screen and in a sheet).
/// With the app's tint the words were the tint too: #C2D0FB on its own fill was 5.87:1 on a
/// dark row and 4.86:1 on a sheet's row, and #1E3A8A 6.81:1 where a button sits on the light
/// grouped background.
/// - Light: the fill keeps the brand; the words are the brand, darkened in steps of a tenth
///   towards black until they are 7:1 on the fill over a white row and over #F2F2F7.
/// - Dark: the words keep the brand where they can; the fill's tint is darkened in steps of a
///   tenth towards black until the words are 7:1 on the fill over black, a #1C1C1E row and a
///   #2C2C2E sheet row; if no fill does it, the words are lightened a tenth towards white and
///   the fills tried again. Black fill with white words always passes, so there is an answer.
/// The default brand: light, words #1B347C on #D6DCEA (8.32:1) and on #CCD1E3 (7.52:1);
/// dark, words #C2D0FB on #2D2F36 (8.72:1, a row), #393B42 (7.29:1, a sheet row) and
/// #181A1F (11.35:1, black).
enum BorderedColours {
    struct RGB: Equatable {
        var r: Double, g: Double, b: Double
        init(_ r: Double, _ g: Double, _ b: Double) { self.r = r; self.g = g; self.b = b }
        static let black = RGB(0, 0, 0)
        static let white = RGB(1, 1, 1)
        func mixed(with other: RGB, _ t: Double) -> RGB {
            RGB(r * (1 - t) + other.r * t, g * (1 - t) + other.g * t, b * (1 - t) + other.b * t)
        }
        /// WCAG relative luminance.
        var luminance: Double {
            func linear(_ c: Double) -> Double { c <= 0.04045 ? c / 12.92 : pow((c + 0.055) / 1.055, 2.4) }
            return 0.2126 * linear(r) + 0.7152 * linear(g) + 0.0722 * linear(b)
        }
    }

    /// WCAG contrast ratio.
    static func contrast(_ a: RGB, _ b: RGB) -> Double {
        let (x, y) = (a.luminance, b.luminance)
        return (max(x, y) + 0.05) / (min(x, y) + 0.05)
    }

    /// How much of its tint a bordered button's fill is.
    static func alpha(dark: Bool) -> Double { dark ? 0.25 : 0.18 }

    /// What a bordered button can sit on: a row, the grouped background, a sheet's row.
    static func backdrops(dark: Bool) -> [RGB] {
        dark ? [RGB(0, 0, 0), RGB(28 / 255, 28 / 255, 30 / 255), RGB(44 / 255, 44 / 255, 46 / 255)]
             : [RGB(1, 1, 1), RGB(242 / 255, 242 / 255, 247 / 255)]
    }

    /// The fill drawn for `tint` over `backdrop`.
    static func fill(tint: RGB, over backdrop: RGB, dark: Bool) -> RGB { backdrop.mixed(with: tint, alpha(dark: dark)) }

    /// The lowest contrast of `label` against the fills `tint` makes over every backdrop.
    static func worst(label: RGB, tint: RGB, dark: Bool) -> Double {
        backdrops(dark: dark).map { contrast(label, fill(tint: tint, over: $0, dark: dark)) }.min() ?? 1
    }

    /// The tint to give the button (its fill comes from it) and the colour of its words.
    static func pick(brand: RGB, dark: Bool, atLeast: Double = 7) -> (tint: RGB, label: RGB) {
        let steps = (0...10).map { Double($0) / 10 }
        if !dark {
            for t in steps {
                let label = brand.mixed(with: .black, t)
                if worst(label: label, tint: brand, dark: false) >= atLeast { return (brand, label) }
            }
            return (brand, .black)
        }
        for t in steps {
            let label = brand.mixed(with: .white, t)
            for s in steps {
                let tint = brand.mixed(with: .black, s)
                if worst(label: label, tint: tint, dark: true) >= atLeast { return (tint, label) }
            }
        }
        return (.black, .white)
    }

    // MARK: Round 2 (WI2-2, WI2-9): the button as the app draws it

    /// What a bordered button sits on while Increase Contrast is on: the system's rows and
    /// grouped backgrounds are then white and #EBEBF0, and black, #242426 and #363638.
    static func backdrops(dark: Bool, increased: Bool) -> [RGB] {
        guard increased else { return backdrops(dark: dark) }
        return dark ? [RGB(0, 0, 0), RGB(36 / 255, 36 / 255, 38 / 255), RGB(54 / 255, 54 / 255, 56 / 255)]
                    : [RGB(1, 1, 1), RGB(235 / 255, 235 / 255, 240 / 255)]
    }

    /// The lowest contrast of `label` against the fills `tint` makes over `backdrops`.
    static func worst(label: RGB, tint: RGB, dark: Bool, over backdrops: [RGB]) -> Double {
        backdrops.map { contrast(label, fill(tint: tint, over: $0, dark: dark)) }.min() ?? 1
    }

    /// `pick`, over the backdrops given (the same search: see the note at the top).
    static func pick(brand: RGB, dark: Bool, over backdrops: [RGB], atLeast: Double = 7) -> (tint: RGB, label: RGB) {
        let steps = (0...10).map { Double($0) / 10 }
        if !dark {
            for t in steps {
                let label = brand.mixed(with: .black, t)
                if worst(label: label, tint: brand, dark: false, over: backdrops) >= atLeast { return (brand, label) }
            }
            return (brand, .black)
        }
        for t in steps {
            let label = brand.mixed(with: .white, t)
            for s in steps {
                let tint = brand.mixed(with: .black, s)
                if worst(label: label, tint: tint, dark: true, over: backdrops) >= atLeast { return (tint, label) }
            }
        }
        return (.black, .white)
    }

    /// The grey that is as light as `colour` (the same WCAG luminance, no hue).
    static func grey(_ colour: RGB) -> RGB {
        let l = colour.luminance
        let c = l <= 0.0031308 ? l * 12.92 : 1.055 * pow(l, 1 / 2.4) - 0.055
        return RGB(c, c, c)
    }

    /// Everything a bordered button is drawn with in one appearance. The app draws the button
    /// itself (BrandBorderedLook) with exactly these colours, each of them opaque, so the
    /// ratios below hold whatever the button sits on and whatever the system's own bordered
    /// style does with a tint or a foreground colour (round 2, WI2-2: the words' colour had
    /// been handed to the system's style and was not measured again).
    struct Drawn: Equatable {
        /// The words and the symbol of a button that can be pressed.
        var label: RGB
        /// Its fill: of the fills the system's style would mix over each backdrop, the one the
        /// words are weakest on, drawn opaque. `label` on it is `atLeast` (7:1) or more.
        var fill: RGB
        /// The fill while the button is held down: half way to white (light) or to black
        /// (dark), away from the words, so the ratio only goes up while it is pressed.
        var pressed: RGB
        /// A button that cannot be pressed now: a grey as light as `fill`, and grey words that
        /// are `dimmedAtLeast` (4.5:1) or more on it. WCAG asks nothing of an inactive
        /// control; the system's own dimmed button is about 1.7:1 and 2.4:1, which a person
        /// with low vision cannot read at all. Not 7:1: at 7:1 a dimmed button's words were as
        /// strong as a live one's, and only the hue told them apart.
        var dimmedLabel: RGB
        var dimmedFill: RGB
        /// With Increase Contrast only: an outline in the colour of the words.
        var border: RGB?
    }

    static let dimmedAtLeast = 4.5

    /// `brand`: the brand colour as the asset gives it for this appearance and contrast (with
    /// Increase Contrast the asset's own darker or lighter pair).
    static func drawn(brand: RGB, dark: Bool, increased: Bool, atLeast: Double = 7) -> Drawn {
        let under = backdrops(dark: dark, increased: increased)
        let picked = pick(brand: brand, dark: dark, over: under, atLeast: atLeast)
        // The local is `chosen`, not `fill`: a local named like the function it is made from is
        // a "circular reference" to Xcode 26 (GitHub's Mac), though Xcode 27 accepts it.
        let fills = under.map { Self.fill(tint: picked.tint, over: $0, dark: dark) }
        let chosen: RGB = fills.min { contrast(picked.label, $0) < contrast(picked.label, $1) } ?? (dark ? .black : .white)
        let away: RGB = picked.label.luminance < chosen.luminance ? .white : .black
        let dimmedFill = grey(chosen)
        let end: RGB = dark ? .white : .black
        var dimmedLabel = end
        for step in 1...20 {
            let candidate = dimmedFill.mixed(with: end, Double(step) / 20)
            if contrast(candidate, dimmedFill) >= dimmedAtLeast { dimmedLabel = candidate; break }
        }
        return Drawn(label: picked.label, fill: chosen, pressed: chosen.mixed(with: away, 0.5),
                     dimmedLabel: dimmedLabel, dimmedFill: dimmedFill, border: increased ? picked.label : nil)
    }
}

/// The size of a bordered button the app draws (round 2, WI2-2), by its control size: the
/// system's own measures for a bordered button, so a button is the size it was. Foundation only.
enum BorderedMetrics {
    struct Size: Equatable {
        var horizontal: Double, vertical: Double, minHeight: Double
        /// The corner before iOS 26 (from iOS 26 a bordered button is a capsule: half its height).
        var corner: Double
        /// Mini and small buttons take the smaller text the system gives them.
        var smallText: Bool
    }
    enum Control { case mini, small, regular, large, extraLarge }
    static func of(_ control: Control) -> Size {
        switch control {
        case .mini: return Size(horizontal: 8, vertical: 4, minHeight: 28, corner: 14, smallText: true)
        case .small: return Size(horizontal: 10, vertical: 4, minHeight: 28, corner: 14, smallText: true)
        case .regular: return Size(horizontal: 12, vertical: 7, minHeight: 34, corner: 8, smallText: false)
        case .large: return Size(horizontal: 20, vertical: 14, minHeight: 50, corner: 12, smallText: false)
        case .extraLarge: return Size(horizontal: 24, vertical: 16, minHeight: 56, corner: 14, smallText: false)
        }
    }
}

#if os(iOS)
/// The brand's bordered-button colours for one appearance, worked out once.
/// Round 2 (WI2-9): one set for each of light and dark, with and without Increase Contrast. The
/// brand is resolved with both traits, so with Increase Contrast it is the asset's own
/// high-contrast colour (#142A6B, #D9E2FD), as everything else in the brand colour is.
@MainActor private enum BrandBorderedColours {
    struct Colours {
        let label: Color, fill: Color, pressed: Color, dimmedLabel: Color, dimmedFill: Color
        let border: Color?
    }
    private static var kept: [String: Colours] = [:]
    static func colours(dark: Bool, increased: Bool) -> Colours {
        let key = (dark ? "dark" : "light") + (increased ? "+contrast" : "")
        if let found = kept[key] { return found }
        let traits = UITraitCollection(traitsFrom: [UITraitCollection(userInterfaceStyle: dark ? .dark : .light),
                                                    UITraitCollection(accessibilityContrast: increased ? .high : .normal)])
        let resolved = UIColor(Color.brand).resolvedColor(with: traits)
        var (r, g, b, a): (CGFloat, CGFloat, CGFloat, CGFloat) = (0, 0, 0, 0)
        resolved.getRed(&r, green: &g, blue: &b, alpha: &a)
        let drawn = BorderedColours.drawn(brand: BorderedColours.RGB(Double(r), Double(g), Double(b)), dark: dark, increased: increased)
        func color(_ c: BorderedColours.RGB) -> Color { Color(red: c.r, green: c.g, blue: c.b) }
        let found = Colours(label: color(drawn.label), fill: color(drawn.fill), pressed: color(drawn.pressed),
                            dimmedLabel: color(drawn.dimmedLabel), dimmedFill: color(drawn.dimmedFill), border: drawn.border.map(color))
        kept[key] = found
        return found
    }
}

/// A brand-coloured bordered button, drawn by the app (round 2, WI2-2 and WI2-9).
///
/// Until now this was the system's `.bordered` style with the brand as its tint and the words'
/// colour handed to it from outside (`foregroundStyle` in round 1, `foregroundColor` in round
/// 2). Whether the system's style draws its words from either is the system's business and
/// cannot be read from the code; if it did not, the dark appearance's words were the darkened
/// tint on its own fill, 2.4:1 on a row and 2.0:1 in a sheet. The owner cannot see a button's
/// colours, so nothing about them is left to the system any more: the words' colour is set on
/// the label itself and the fill is a shape of the app's own, both opaque, both from
/// BorderedColours.drawn. By construction, for the default brand:
///   - light: words #1B347C on #CCD1E3, 7.52:1; dark: #C2D0FB on #393B42, 7.29:1. The same on
///     a row, on the grouped background and on a sheet's row, because the fill is opaque.
///   - Increase Contrast: #142A6B on #C4C8D8, 8.03:1, and #D9E2FD on #44454A, 7.43:1, with an
///     outline in the colour of the words (11:1 or more against a light row, 9:1 a dark one).
///   - a button that cannot be pressed: grey #545454 on #D1D1D1, 4.99:1, and #A7A7A7 on
///     #3B3B3B, 4.64:1 (4.83:1 and 4.66:1 with Increase Contrast). Never the look of a button
///     that can be pressed: grey, not the brand's blue, weaker, and no outline.
///   - held down: the fill fades half way into the row (9.36:1 and 10.93:1): the ratio only
///     goes up.
/// For any other brand colour the same rules give 7:1 or more (the tests run them).
/// One view whether the button is on or off (round 2, IOS2-12): only the colours change, so a
/// button that dims itself when pressed ("Saving…") keeps VoiceOver's cursor.
private struct BrandBorderedLook<Label: View>: View {
    let pressed: Bool
    let label: Label
    @Environment(\.colorScheme) private var scheme
    @Environment(\.colorSchemeContrast) private var contrast
    @Environment(\.isEnabled) private var enabled
    @Environment(\.controlSize) private var controlSize
    @Environment(\.font) private var font

    private var size: BorderedMetrics.Size {
        switch controlSize {
        case .mini: return BorderedMetrics.of(.mini)
        case .small: return BorderedMetrics.of(.small)
        case .regular: return BorderedMetrics.of(.regular)
        case .large: return BorderedMetrics.of(.large)
        default: return BorderedMetrics.of(.extraLarge)
        }
    }

    var body: some View {
        let colours = BrandBorderedColours.colours(dark: scheme == .dark, increased: contrast == .increased)
        let size = self.size
        let corner: CGFloat = { if #available(iOS 26.0, *) { return size.minHeight / 2 } else { return size.corner } }()
        let shape = RoundedRectangle(cornerRadius: corner, style: .continuous)
        label
            // A font the screen gave the button is kept; otherwise the system's for this size.
            .font(font ?? (size.smallText ? .subheadline : nil))
            .foregroundStyle(enabled ? colours.label : colours.dimmedLabel)
            .multilineTextAlignment(.center)
            .padding(.horizontal, size.horizontal)
            .padding(.vertical, size.vertical)
            .frame(minHeight: size.minHeight)
            .background(shape.fill(enabled ? (pressed ? colours.pressed : colours.fill) : colours.dimmedFill))
            .overlay { shape.strokeBorder(enabled ? (colours.border ?? .clear) : .clear, lineWidth: 1) }
            .contentShape(shape)
    }
}

/// The app's own drawing of a bordered button (BrandBorderedLook), as a button style.
private struct BrandBorderedStyle: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        BrandBorderedLook(pressed: configuration.isPressed, label: configuration.label)
    }
}

/// A bordered button with the words at 7:1 on the fill, drawn by the app. A destructive button
/// is left to the system's style: its colours are destructiveTint's.
struct AppBorderedButtonStyle: PrimitiveButtonStyle {
    @ViewBuilder func makeBody(configuration: Configuration) -> some View {
        if configuration.role == .destructive {
            Button(configuration).buttonStyle(.bordered)
        } else {
            Button(configuration).buttonStyle(BrandBorderedStyle())
        }
    }
}
#endif

extension View {
    /// A bordered button in the app's colours: on the iPhone drawn by the app, with the words
    /// 7:1 or more on the button's own fill in both appearances, for any brand colour
    /// (BorderedColours.drawn, BrandBorderedLook). Not for a button with its own tint
    /// (destructiveTint, `.tint`). The Mac's bordered button is the system's push button, unchanged.
    @ViewBuilder func borderedButton() -> some View {
        #if os(macOS)
        buttonStyle(.bordered)
        #else
        buttonStyle(AppBorderedButtonStyle())
        #endif
    }

    /// The same look for the label of a Menu, which takes no button style of the app's own
    /// (round 2, WI2-2): put it on the menu's label, and `borderedMenu()` on the menu. The
    /// label is drawn by the app on the iPhone; the menu dims it itself while it is held.
    @ViewBuilder func borderedMenuLabel() -> some View {
        #if os(macOS)
        self
        #else
        BrandBorderedLook(pressed: false, label: self)
        #endif
    }

    /// On a Menu whose label is `borderedMenuLabel()`: the Mac's own bordered button there;
    /// nothing on the iPhone, where the label has drawn it.
    @ViewBuilder func borderedMenu() -> some View {
        #if os(macOS)
        buttonStyle(.bordered)
        #else
        self
        #endif
    }
}

extension View {
    /// 4.45.0 (IP7): a control laid out outside a form or list on the iPhone, at least 44 points
    /// tall with the whole of that height its target. Nothing on the Mac.
    @ViewBuilder func phoneTarget() -> some View {
        #if os(macOS)
        self
        #else
        self.frame(minHeight: 44).contentShape(Rectangle())
        #endif
    }
}

extension View {
    /// 4.45.0 (IP16): long text that is read, not scanned (a document to sign, an agreement, a
    /// training text, an article, a note, a transcript) on the iPhone: about one and a half
    /// times line spacing instead of the system's 1.2 (the extra grows with the text size), and
    /// lines no wider than about 80 characters, which matters in landscape. Put it on the text
    /// or on the stack that holds its paragraphs (whose own spacing separates them). Nothing on
    /// the Mac.
    func readingText() -> some View { modifier(ReadingText()) }
}

struct ReadingText: ViewModifier {
    /// 0.3 of the body size (17 points) at the standard text size, scaled with the text.
    @ScaledMetric(relativeTo: .body) private var extraLeading: CGFloat = 5
    func body(content: Content) -> some View {
        #if os(macOS)
        content
        #else
        content.lineSpacing(extraLeading).frame(maxWidth: 640, alignment: .leading)
        #endif
    }
}

/// 4.45.0 (IP12): a copy's result on screen. "Copied… cleared from the clipboard in 10 minutes"
/// was only announced, and an announcement does nothing with VoiceOver off, so a sighted person
/// was never told the copy happened or that it expires. Hidden from VoiceOver, which has just
/// been told: the result is still said once.
struct CopiedNotice: View {
    let text: String?
    var body: some View {
        if let text {
            Label(text, systemImage: "checkmark.circle")
                .font(.callout).foregroundStyle(Color.secondaryText)
                .fixedSize(horizontal: false, vertical: true)
                .accessibilityHidden(true)
        }
    }
}

#if !os(macOS)
/// 4.45.0 (IP9): every switch on the iPhone. An "on" switch takes the app's tint, which in the
/// dark appearance is the light blue #C2D0FB: the white knob on it was 1.53:1, so the knob (the
/// only sign of on or off besides the spoken value) could not be made out. Color.switchOn
/// keeps the knob and the track at 3:1 or better against each other and against the row.
struct BrandSwitchStyle: ToggleStyle {
    func makeBody(configuration: Configuration) -> some View {
        Toggle(configuration).toggleStyle(.switch).tint(Color.switchOn)
    }
}

/// 4.45.0 (IP5): a screen's refresh on the iPhone. The pull down stays; a Refresh button in the
/// navigation bar's More menu (Command-R with a keyboard) does the same for a hardware keyboard,
/// Switch Control, Voice Control and anyone who cannot drag, who until now had to leave the
/// screen and come back. One sentence is said when it has finished.
struct PhoneRefreshable: ViewModifier {
    let action: @MainActor @Sendable () async -> Void
    @State private var refreshing = false

    func body(content: Content) -> some View {
        content
            .refreshable { await action() }
            .toolbar {
                ToolbarItem(placement: .secondaryAction) {
                    Button {
                        guard !refreshing else { return }
                        refreshing = true
                        Task { @MainActor in
                            await action()
                            refreshing = false
                            A11y.announce("Finished refreshing.", queued: true)
                        }
                    } label: {
                        Label(refreshing ? "Refreshing…" : "Refresh", systemImage: "arrow.clockwise")
                    }
                    .keyboardShortcut("r", modifiers: .command)
                    .disabled(refreshing)
                    .accessibilityInputLabels(["Refresh"])
                }
            }
    }
}
#endif

// MARK: - The app's text colours, on the root of each window (4.45.0)

extension View {
    /// The app's levels of text colour, set once on the root of each window: the second level (a
    /// LabeledContent's value, a picker's choice, "Loading…", anything in `.secondary`) is
    /// Color.secondaryText, 7:1, instead of the system's grey, about 3.4:1 in the light
    /// appearance (4.26.0).
    ///
    /// 4.45.0: until now this was `.foregroundStyle(.primary, Color.secondaryText)` on the root,
    /// which had two faults, both measured in the running apps.
    ///   - iPhone, dark appearance: the navigation bar's icons (Search, Alerts, Account) and the
    ///     first layer of the tab bar's icons (Dashboard, Clients, Referrals) were drawn black on
    ///     the dark bar (#030202 on #191919, 1.2:1). A bar that is handed any first level, also
    ///     `.primary`, draws it black whatever the appearance; only a bar handed nothing adapts.
    ///     So on the iPhone nothing is set on the root any more. The levels are set inside the
    ///     three things that draw second-level text, through their own styles, which a bar is
    ///     never inside: every LabeledContent, every Form and every ProgressView. In them text is
    ///     drawn exactly as before; the bars are the system's own again.
    ///   - Mac, a window in the background: with only two levels given, the third and fourth were
    ///     Color.secondaryText too, and a button in a window that is not in front is filled with
    ///     the fourth: a dark grey bar with dark words on it (about 1.2:1). The Mac (whose bars
    ///     do not have the iPhone's fault) keeps the levels on the root and now names the third
    ///     as the system's own, so that fill is a light grey again.
    func appForeground() -> some View { modifier(AppForeground()) }

    /// The three levels themselves.
    fileprivate func textLevels() -> some View { foregroundStyle(.primary, Color.secondaryText, .tertiary) }
}

struct AppForeground: ViewModifier {
    func body(content: Content) -> some View {
        #if os(macOS)
        content.textLevels()
        #else
        content
            .labeledContentStyle(SecondaryTextLabeledContent())
            .formStyle(SecondaryTextForm())
            .progressViewStyle(SecondaryTextProgress())
        #endif
    }
}

#if os(iOS)
/// The system's own LabeledContent, Form and ProgressView, with the app's text levels inside.
private struct SecondaryTextLabeledContent: LabeledContentStyle {
    func makeBody(configuration: Configuration) -> some View {
        LabeledContent(configuration).labeledContentStyle(.automatic).textLevels()
    }
}

private struct SecondaryTextForm: FormStyle {
    func makeBody(configuration: Configuration) -> some View {
        Form(configuration).formStyle(.automatic).textLevels()
    }
}

private struct SecondaryTextProgress: ProgressViewStyle {
    func makeBody(configuration: Configuration) -> some View {
        ProgressView(configuration).progressViewStyle(.automatic).textLevels()
    }
}
#endif

extension ControlSize {
    /// A button a screen wants large (4.45.0): `.large` on the iPhone, as always; on the Mac
    /// large too, and extra large once the Text size setting (Mac/MacTextSize.swift) is at
    /// "Larger" or above, so such a button is never smaller than the buttons around it.
    static var largeTarget: ControlSize {
        #if os(macOS)
        MacTextSize.current.largeTarget
        #else
        .large
        #endif
    }
}

// MARK: - Help said with the label (4.45.0)

/// The one place a control's spoken name is put together from its own name, its help and its
/// error: each part once, in that order, whatever is empty left out (round 1: MR1, WI1, W7).
/// Foundation only, so the tests compile it alone.
enum SpokenLabel {
    /// A server sentence put after the app's own words ("To take: " + "Due by October 3, 2027"):
    /// only its first letter is made small. The whole sentence used to be, which turned the
    /// month and weekday names the server now writes out into "october" and "friday" (round 1).
    /// A first word in capitals ("HIPAA …") is left as it is.
    static func continuing(_ sentence: String) -> String {
        guard let first = sentence.first else { return sentence }
        if let second = sentence.dropFirst().first, second.isUppercase { return sentence }
        return first.lowercased() + sentence.dropFirst()
    }

    static func of(_ title: String, help: String = "", error: String? = nil) -> String {
        var parts: [String] = []
        for part in [title, help, error ?? ""] {
            let text = part.trimmingCharacters(in: .whitespacesAndNewlines)
            // A part the name already ends with is not said again (a help that repeats the title).
            if text.isEmpty || parts.contains(text) { continue }
            parts.append(text)
        }
        return parts.joined(separator: ", ")
    }
}

extension View {
    /// Help for a control, said as part of its own name, never as a VoiceOver hint (4.45.0, the
    /// owner's rule "hints go inside labels"; Mac audit MC10 and iPhone audit IP19). A hint is
    /// read only after a pause, and not at all once hints are turned off, so "why is this
    /// dimmed", "asks first" and a field's allowed values could be missed. It adds no stop and
    /// no line. Nothing for an empty text.
    ///
    /// `label`: the control's own name. Give it wherever it is known: the spoken name is then
    /// set once, whole, as "name, help" (SpokenLabel), on every system. Round 1:
    /// - MR1: a switch on the Mac whose label was added to (the closure form below) kept the
    ///   label it had already built, so its name held the title and the help twice, and once
    ///   more each time it was changed. A switch always gives `label`.
    /// - W7 and IP19: before iOS 18 and macOS 15 a label cannot be added to, so without `label`
    ///   the help is still a hint there.
    /// Without `label` the help is added after whatever label the control has (iOS 18, macOS
    /// 15); put it after any `.accessibilityLabel` on the same control.
    /// Never on a menu picker on the iPhone: its name and its choice were then read two to six
    /// times (WI1, measured in the simulator). A picker takes HelpedPicker or PickerTitle.
    ///
    /// Round 2 (WI2-3): the name is now long ("Write a practice quiz, Short quizzes the client
    /// takes in their portal…"), and Voice Control takes what a person may say from the name
    /// unless it is told otherwise. So with `label` the control also keeps a short name to say:
    /// `label` itself, which is what is drawn ("Tap Write a practice quiz"; WCAG 2.5.3).
    /// `inputLabels`: the names to say where `label` is not what is drawn (a row's summary, a
    /// name with its item added), the drawn words first.
    /// Round 2 (WI2-10, W7): every call gives `label` now, so no help is a hint on any system.
    func helpInLabel(_ help: String, label: String? = nil, inputLabels: [String]? = nil) -> some View {
        let short = (inputLabels ?? label.map { [$0] } ?? []).filter { !$0.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }
        return modifier(HelpInLabel(help: help.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty ? nil : Text(help),
                                    whole: label.map { Text(SpokenLabel.of($0, help: help)) },
                                    short: short.map { Text($0) }))
    }

    /// The same for help that carries its own language (a signer's Spanish).
    func helpInLabel(_ help: Text, label: Text? = nil) -> some View {
        modifier(HelpInLabel(help: help, whole: label.map { $0 + Text(", ") + help }, short: label.map { [$0] } ?? []))
    }

    /// A picker's help, outside its title. On the Mac a picker's title is a text of its own and
    /// the pop-up button carries only its choice, so the help is added to the button's label
    /// (helpInLabel). On the iPhone nothing is added here: there the help is said with the
    /// picker's title (PickerTitle), once.
    /// `title`: the picker's title. Round 2 (W7, MC10): before macOS 15 a label cannot be added
    /// to, and the help was a hint there (read late, or never with hints off). There the
    /// button's name is now set whole, "title, help". From macOS 15 nothing changes: the help
    /// is added after the label the button has, as measured in round 1.
    @ViewBuilder func pickerHelp(_ help: String, title: String) -> some View {
        #if os(macOS)
        if #available(macOS 15.0, *) {
            modifier(HelpInLabel(help: help.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty ? nil : Text(help), whole: nil))
        } else {
            helpInLabel(help, label: title)
        }
        #else
        self
        #endif
    }
}

private struct HelpInLabel: ViewModifier {
    let help: Text?
    /// The whole spoken name, when the caller gave the control's own name.
    let whole: Text?
    /// What Voice Control is told the control is called: its drawn name, not the whole one.
    var short: [Text] = []
    func body(content: Content) -> some View {
        if let help {
            if let whole {
                if short.isEmpty {
                    content.accessibilityLabel(whole)
                } else {
                    content.accessibilityLabel(whole).accessibilityInputLabels(short)
                }
            } else if #available(iOS 18.0, macOS 15.0, *) {
                content.accessibilityLabel { label in
                    label
                    help
                }
            } else {
                content.accessibilityHint(help)
            }
        } else {
            content
        }
    }
}

// MARK: - A picker's name, help and error, said once (4.45.0 round 1, WI1)

/// The title of a picker, for `Picker(selection:content:label:)`. On the iPhone a menu picker
/// is one VoiceOver item whose label is its title and its choice; anything added to that label
/// from outside (helpInLabel, an error) made VoiceOver read the title and the choice again for
/// each addition ("Language of the quiz, Language of the quiz, English, English, …"). Measured
/// in the simulator (iOS 26.5 and 27.2): the title's own accessibility label is the one place
/// that is read once, so the help and the field's error go there: "Title, help, Error: …,
/// choice". What is drawn is the title alone. On the Mac the title is drawn and read as it is
/// (pickerHelp and errorField add to the pop-up button there).
struct PickerTitle: View {
    let title: String
    var help = ""
    /// The name errors about this picker start with (its errorField's name).
    var errorName: String? = nil
    @Environment(\.formErrorTarget) private var target

    init(_ title: String, help: String = "", errorName: String? = nil) {
        self.title = title
        self.help = help
        self.errorName = errorName
    }

    var body: some View {
        #if os(macOS)
        Text(title)
        #else
        let said = SpokenLabel.of(title, help: help, error: ErrorFieldMarker.error(in: target, for: errorName))
        // Round 2 (WI2-3): with help or an error in the name, Voice Control is still told the
        // drawn title ("Tap Language of the quiz"). On the title, where the name is set, never
        // on the picker from outside (WI1).
        if said == title { Text(title) } else { Text(title).accessibilityLabel(said).accessibilityInputLabels([title]) }
        #endif
    }
}

/// A picker whose help and error are said once with its name on both platforms: PickerTitle on
/// the iPhone, the pop-up button's label on the Mac. `errorName`: the name the form's errors
/// about it start with (errorField); nil for a picker no error is tied to.
struct HelpedPicker<Selection: Hashable, Content: View>: View {
    private let title: String
    private let help: String
    private let errorName: String?
    private let setsID: Bool
    @Binding private var selection: Selection
    private let content: Content

    init(_ title: String, help: String = "", errorName: String? = nil, setsID: Bool = true,
         selection: Binding<Selection>, @ViewBuilder content: () -> Content) {
        self.title = title
        self.help = help
        self.errorName = errorName
        self.setsID = setsID
        _selection = selection
        self.content = content()
    }

    var body: some View {
        let picker = Picker(selection: $selection) { content } label: { PickerTitle(title, help: help, errorName: errorName) }
            .pickerHelp(help, title: title)
        if let errorName {
            picker.modifier(ErrorFieldMarker(name: errorName, setsID: setsID, titleSaysError: true))
        } else {
            picker
        }
    }
}
