import SwiftUI
import Combine
#if os(iOS)
import UIKit
#else
import AppKit
import ImageIO
#endif

// 4.41.0: the iPhone app's screens also build the Mac app (target CaseManagementMac in
// project.yml). Everything that differs between the two is here, so the shared screens stay as
// they are: on the iPhone each helper does exactly what the screens did before; on the Mac it
// does the Mac's equivalent, or nothing where the Mac has no such thing.

/// Which device the app runs on, for the few places that say it or behave differently.
enum Platform {
    #if os(macOS)
    static let isMac = true
    /// The device's name in sentences: "this Mac".
    static let deviceWord = "Mac"
    #else
    static let isMac = false
    static let deviceWord = "iPhone"
    #endif

    /// Sentences that name the device, said for the one the app runs on: unchanged on the
    /// iPhone; on the Mac "this iPhone" and "this phone" are "this Mac", and the iPhone's
    /// Settings are System Settings.
    static func onDevice(_ text: String) -> String {
        #if os(macOS)
        var out = text
        // Longer phrases first, so "the iPhone's Settings" is not caught by "the iPhone".
        for (from, to) in [("in the iPhone's Settings", "in System Settings"), ("iOS is not allowing", "macOS is not allowing"),
                           ("set a passcode in Settings", "set a login password in System Settings"),
                           ("Set a passcode in Settings", "Set a login password in System Settings"),
                           ("has no passcode", "has no login password"),
                           ("Not signed in to the mobile app on any phone", "Not signed in to the app on any device"),
                           ("if a phone was lost", "if a device was lost"),
                           ("an iPhone that", "a Mac that"),
                           ("this iPhone", "this Mac"), ("This iPhone", "This Mac"), ("this phone", "this Mac"),
                           ("This phone", "This Mac"), ("the iPhone", "the Mac"), ("the phone", "the Mac"),
                           // The signing screen's Spanish (the Mac as "el Mac", so "en él" still agrees).
                           ("Este teléfono", "Este Mac"), ("este teléfono", "este Mac"), ("el teléfono", "el Mac")] {
            out = out.replacingOccurrences(of: from, with: to)
        }
        return out
        #else
        return text
        #endif
    }

    /// 4.44.0: sentences that say how to act on the screen, said for the device: unchanged on
    /// the iPhone; on the Mac, which has no touch screen, "tap" is "click" and "double-tap" is
    /// "choose" (with Return, a double-click or VO-Space).
    static func pointerWords(_ text: String) -> String {
        #if os(macOS)
        var out = text
        for (from, to) in [("Double-tap", "Choose"), ("double-tap", "choose"), ("Double tap", "Choose"), ("double tap", "choose"),
                           ("Tapping", "Clicking"), ("tapping", "clicking"), ("Tapped", "Clicked"), ("tapped", "clicked"),
                           ("Taps", "Clicks"), ("taps", "clicks"), ("Tap", "Click"), ("tap", "click")] {
            out = out.replacingOccurrences(of: "\\b\(from)\\b", with: to, options: .regularExpression)
        }
        return out
        #else
        return text
        #endif
    }

    /// A website page the iPhone shows inside the app (SFSafariViewController). Returns false
    /// when the caller is to show it inside the app: always on the iPhone, and from 4.45.0 on
    /// the Mac for the website's own pages (record links in the Dashboard, the Action center,
    /// the briefing and Alerts: InAppWebView is the in-window page there, Mac/MacWebView.swift).
    /// On the Mac any other address, and every page when `always` (Account's links: a passkey
    /// can only be added in a browser), opens in the default browser and this returns true.
    @MainActor static func openInBrowserOnMac(_ url: URL, always: Bool = false) -> Bool {
        #if os(macOS)
        if !always, url.scheme == "https", url.host == API.base.host { return false }
        NSWorkspace.shared.open(url)
        return true
        #else
        return false
        #endif
    }

    /// Copies text kept on this device only (no Universal Clipboard) for ten minutes.
    @MainActor static func copyLocalOnly(_ text: String) {
        #if os(iOS)
        UIPasteboard.general.setItems([["public.utf8-plain-text": text]],
                                      options: [.localOnly: true, .expirationDate: Date().addingTimeInterval(600)])
        #else
        MacPasteboard.copy(text)
        #endif
    }
}

extension View {
    /// A screen's refresh: a pull down on the iPhone (SwiftUI's refreshable, as before 4.41.0)
    /// and, since 4.45.0 (IP5), a Refresh button in the navigation bar's More menu, for anyone
    /// who cannot drag (PhoneRefreshable); on the Mac, which has no pull to refresh, Go › Refresh
    /// (Command-R, Mac/MacApp.swift).
    func screenRefreshable(action: @escaping @MainActor @Sendable () async -> Void) -> some View {
        #if os(macOS)
        modifier(MacRefreshable(action: action))
        #else
        modifier(PhoneRefreshable(action: action))
        #endif
    }
}

extension View {
    /// SwiftUI's one-value onChange, as the iPhone app (iOS 16) has always used it; macOS 14
    /// replaced it with the two-value form, which the Mac uses (4.41.0).
    func onValueChange<V: Equatable>(of value: V, perform action: @escaping (V) -> Void) -> some View {
        #if os(macOS)
        onChange(of: value) { _, newValue in action(newValue) }
        #else
        onChange(of: value, perform: action)
        #endif
    }
}

/// App life-cycle notifications. On the Mac "background" is the app being hidden (Command-H).
enum PlatformNotifications {
    #if os(iOS)
    static let didEnterBackground = UIApplication.didEnterBackgroundNotification
    static let didBecomeActive = UIApplication.didBecomeActiveNotification
    #else
    static let didEnterBackground = NSApplication.didHideNotification
    static let didBecomeActive = NSApplication.didBecomeActiveNotification
    #endif
}

/// Accessibility calls that differ between UIKit and AppKit. On the iPhone these are the
/// UIAccessibility calls the screens made before 4.41.0.
enum A11y {
    static var isVoiceOverRunning: Bool {
        #if os(iOS)
        UIAccessibility.isVoiceOverRunning
        #else
        NSWorkspace.shared.isVoiceOverEnabled
        #endif
    }

    static var isReduceMotionEnabled: Bool {
        #if os(iOS)
        UIAccessibility.isReduceMotionEnabled
        #else
        NSWorkspace.shared.accessibilityDisplayShouldReduceMotion
        #endif
    }

    /// Fires when VoiceOver starts or stops.
    static var voiceOverStatusChanges: AnyPublisher<Void, Never> {
        #if os(iOS)
        NotificationCenter.default.publisher(for: UIAccessibility.voiceOverStatusDidChangeNotification)
            .map { _ in () }.eraseToAnyPublisher()
        #else
        NSWorkspace.shared.publisher(for: \.isVoiceOverEnabled).dropFirst()
            .map { _ in () }.receive(on: RunLoop.main).eraseToAnyPublisher()
        #endif
    }

    /// Says `text` with VoiceOver (nothing when it is not running). `queued`: after whatever
    /// VoiceOver is reading now, instead of cutting it off.
    static func announce(_ text: String, queued: Bool = false) {
        #if os(iOS)
        if queued {
            UIAccessibility.post(notification: .announcement,
                                 argument: NSAttributedString(string: text, attributes: [.accessibilitySpeechQueueAnnouncement: true]))
        } else {
            UIAccessibility.post(notification: .announcement, argument: text)
        }
        #else
        MacAccessibility.announce(text, priority: queued ? .medium : .high)
        #endif
    }

    /// A new screen (iPhone: VoiceOver starts at its top and says `text`); the Mac says `text`.
    static func screenChanged(saying text: String) {
        #if os(iOS)
        UIAccessibility.post(notification: .screenChanged, argument: text)
        #else
        MacAccessibility.announce(text, priority: .high)
        #endif
    }

    /// An announcement whose parts carry their own language (speechString).
    static func announce(_ text: NSAttributedString) {
        #if os(iOS)
        UIAccessibility.post(notification: .announcement, argument: text)
        #else
        MacAccessibility.announce(text.string, priority: .high)
        #endif
    }
}

#if os(macOS)
/// VoiceOver on the Mac: an announcement is posted for the app's main window. 4.42.0: while
/// another app is in front (a recording's call in Zoom), it is posted for the app itself at high
/// priority, so it can still be said.
enum MacAccessibility {
    static func announce(_ text: String, priority: NSAccessibilityPriorityLevel) {
        let post = {
            let inFront = NSApp.isActive
            let element: Any = inFront ? (NSApp.mainWindow ?? NSApp as Any) : NSApp as Any
            NSAccessibility.post(element: element, notification: .announcementRequested,
                                 userInfo: [.announcement: text, .priority: (inFront ? priority : .high).rawValue])
        }
        if Thread.isMainThread { post() } else { DispatchQueue.main.async(execute: post) }
    }
}

/// The Mac's clipboard has no "this device only" or expiry: client text copied by the app is
/// cleared after ten minutes (and at sign-out, API.clearIdentity) unless something else has
/// been copied since.
@MainActor enum MacPasteboard {
    static private(set) var lastCopy: Int?

    @discardableResult
    static func copy(_ text: String) -> Int {
        let board = NSPasteboard.general
        board.clearContents()
        board.setString(text, forType: .string)
        // Marked so clipboard managers do not keep it or show it (nspasteboard.org). Universal
        // Clipboard cannot be turned off for one item: macOS offers that only as a setting.
        board.setData(Data(), forType: NSPasteboard.PasteboardType("org.nspasteboard.ConcealedType"))
        board.setData(Data(), forType: NSPasteboard.PasteboardType("org.nspasteboard.TransientType"))
        let count = board.changeCount
        lastCopy = count
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 600_000_000_000)
            clear(ifStill: count)
        }
        return count
    }

    /// Empties the clipboard if the copy numbered `count` is still the last thing on it.
    static func clear(ifStill count: Int?) {
        guard let count, NSPasteboard.general.changeCount == count else { return }
        NSPasteboard.general.clearContents()
        if lastCopy == count { lastCopy = nil }
    }
}

// MARK: - iOS-only modifiers and types, as nothing (or their Mac equivalent) on the Mac

/// navigationBarTitleDisplayMode: the Mac has no large titles.
enum NavigationBarItem {
    enum TitleDisplayMode { case automatic, inline, large }
}

/// The iPhone's keyboards: the Mac has its own keyboard.
enum UIKeyboardType {
    case `default`, asciiCapable, numbersAndPunctuation, URL, numberPad, phonePad, namePhonePad,
         emailAddress, decimalPad, twitter, webSearch, asciiCapableNumberPad
}

/// The iPhone keyboard's capitals (the Mac has none to set).
struct TextInputAutocapitalization {
    static let never = Self(), words = Self(), sentences = Self(), characters = Self()
}

/// A picker on a screen of its own: a menu on the Mac.
extension PickerStyle where Self == MenuPickerStyle {
    static var navigationLink: MenuPickerStyle { .menu }
}

/// The search field's placement (the Mac puts it in the toolbar).
enum MacSearchDrawerMode { case automatic, always }

extension SearchFieldPlacement {
    static func navigationBarDrawer(displayMode: MacSearchDrawerMode) -> SearchFieldPlacement { .automatic }
}

extension ToolbarItemPlacement {
    static var navigationBarLeading: ToolbarItemPlacement { .cancellationAction }
    static var navigationBarTrailing: ToolbarItemPlacement { .primaryAction }
    static var topBarLeading: ToolbarItemPlacement { .cancellationAction }
    static var topBarTrailing: ToolbarItemPlacement { .primaryAction }
}

extension View {
    func navigationBarTitleDisplayMode(_ mode: NavigationBarItem.TitleDisplayMode) -> some View { self }
    func keyboardType(_ type: UIKeyboardType) -> some View { self }
    func navigationBarHidden(_ hidden: Bool) -> some View { self }
    func textInputAutocapitalization(_ style: TextInputAutocapitalization?) -> some View { self }
    /// A full-screen cover is a sheet on the Mac.
    func fullScreenCover<Content: View>(isPresented: Binding<Bool>, onDismiss: (() -> Void)? = nil,
                                        @ViewBuilder content: @escaping () -> Content) -> some View {
        sheet(isPresented: isPresented, onDismiss: onDismiss, content: content)
    }
    func fullScreenCover<Item: Identifiable, Content: View>(item: Binding<Item?>, onDismiss: (() -> Void)? = nil,
                                                            @ViewBuilder content: @escaping (Item) -> Content) -> some View {
        sheet(item: item, onDismiss: onDismiss, content: content)
    }
}

/// The iPhone's system colours, as the Mac's.
extension NSColor {
    static var systemBackground: NSColor { .windowBackgroundColor }
    static var secondarySystemBackground: NSColor { .controlBackgroundColor }
    static var tertiarySystemBackground: NSColor { .textBackgroundColor }
    static var systemGroupedBackground: NSColor { .windowBackgroundColor }
    static var secondarySystemGroupedBackground: NSColor { .controlBackgroundColor }
    static var systemGray5: NSColor { .quaternaryLabelColor }
    static var systemGray6: NSColor { .controlBackgroundColor }
    static var label: NSColor { .labelColor }
    static var secondaryLabel: NSColor { .secondaryLabelColor }
}

/// Colours: the Mac's NSColor, with the iPhone's light/dark colour (`UIColor { traits in … }`).
typealias UIColor = NSColor

struct MacTraits {
    enum Style { case light, dark }
    let userInterfaceStyle: Style
}

extension NSColor {
    convenience init(dynamicProvider: @escaping (MacTraits) -> NSColor) {
        self.init(name: nil) { appearance in
            let dark = appearance.bestMatch(from: [.aqua, .darkAqua]) == .darkAqua
            return dynamicProvider(MacTraits(userInterfaceStyle: dark ? .dark : .light))
        }
    }
}

/// A part of an announcement read in its own language (speechString).
extension NSAttributedString.Key {
    static var accessibilitySpeechLanguage: NSAttributedString.Key { .accessibilityLanguage }
}

/// Text content types the iPhone's fields name.
typealias UITextContentType = NSTextContentType

/// Images: the Mac's NSImage, with the two UIImage calls the app uses.
typealias UIImage = NSImage

extension NSImage {
    func jpegData(compressionQuality: CGFloat) -> Data? {
        guard let tiff = tiffRepresentation, let bitmap = NSBitmapImageRep(data: tiff) else { return nil }
        return bitmap.representation(using: .jpeg, properties: [.compressionFactor: compressionQuality])
    }
    func pngData() -> Data? {
        guard let tiff = tiffRepresentation, let bitmap = NSBitmapImageRep(data: tiff) else { return nil }
        return bitmap.representation(using: .png, properties: [:])
    }
}

/// The Mac has no camera picker: "Take a photo" is not offered (PhotosPicker and Choose a file are).
enum UIImagePickerController {
    enum SourceType { case camera, photoLibrary }
    static func isSourceTypeAvailable(_ source: SourceType) -> Bool { false }
}

/// The share sheet on the Mac: a sheet with the system Share menu and Done.
struct MacShareSheet: View {
    enum Item { case text(String), file(URL) }
    let item: Item
    let title: String
    @Environment(\.dismiss) private var dismiss
    var body: some View {
        VStack(alignment: .leading, spacing: 16) {
            Text(title).font(.headline).accessibilityAddTraits(.isHeader)
            HStack {
                switch item {
                case .text(let text): ShareLink(item: text) { Label("Share…", systemImage: "square.and.arrow.up") }
                case .file(let url): ShareLink(item: url) { Label("Share…", systemImage: "square.and.arrow.up") }
                }
                Spacer()
                Button("Done") { dismiss() }.keyboardShortcut(.defaultAction)
            }
        }
        .padding(20)
        .frame(minWidth: 360)
    }
}

/// A signature's strokes drawn as a PNG (white, black ink 3 points wide, `scale` applied), for
/// the Mac; the iPhone draws it with UIGraphicsImageRenderer where it always has.
func signaturePNG(_ strokes: [[CGPoint]], scale: CGFloat, size: CGSize) -> Data? {
    // Drawn at 2x (a Retina Mac's pixels), as the iPhone draws at its screen's scale.
    let pixels: CGFloat = 2
    let width = Int(size.width * pixels), height = Int(size.height * pixels)
    guard let context = CGContext(data: nil, width: width, height: height, bitsPerComponent: 8, bytesPerRow: 0,
                                  space: CGColorSpaceCreateDeviceRGB(),
                                  bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue) else { return nil }
    context.scaleBy(x: pixels, y: pixels)
    context.setFillColor(CGColor(red: 1, green: 1, blue: 1, alpha: 1))
    context.fill(CGRect(origin: .zero, size: size))
    // Drawn top-down, as on the iPhone.
    context.translateBy(x: 0, y: size.height)
    context.scaleBy(x: 1, y: -1)
    context.setStrokeColor(CGColor(red: 0, green: 0, blue: 0, alpha: 1))
    context.setLineWidth(3)
    context.setLineCap(.butt)
    context.setLineJoin(.miter)
    for stroke in strokes {
        guard let first = stroke.first else { continue }
        context.beginPath()
        context.move(to: CGPoint(x: first.x * scale, y: first.y * scale))
        for p in stroke.dropFirst() { context.addLine(to: CGPoint(x: p.x * scale, y: p.y * scale)) }
        context.strokePath()
    }
    guard let image = context.makeImage() else { return nil }
    let data = NSMutableData()
    guard let destination = CGImageDestinationCreateWithData(data as CFMutableData, "public.png" as CFString, 1, nil) else { return nil }
    CGImageDestinationAddImage(destination, image, nil)
    guard CGImageDestinationFinalize(destination) else { return nil }
    return data as Data
}
#endif
