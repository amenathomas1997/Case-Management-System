import SwiftUI
import AppKit

// Screenshots and screen sharing (4.45.0), as the Android app keeps its screens out of
// screenshots: every window of the Mac app (the main window, its sheets, the lock screen) is
// marked as not to be shared, so a screenshot, a screen recording or a call's screen sharing
// leaves the app's windows out.
//
// What this does not do, said in MAC-APP.md too: it is a request to macOS, not a lock. Capture
// tools built on Apple's newer capture service may still show the windows on recent macOS, and
// nothing stops a photo of the screen. It does not touch VoiceOver (which reads the app through
// the accessibility interface, not the picture of the window) or the app's own session
// recording (sound only: the microphone and a call's sound, never the screen).
//
// It is off until turned on on this Mac, and can be turned off again (Account settings, This Mac), for the times someone helps
// through screen sharing or a screen recognition tool has to read the window: such tools work
// from the picture of the window, which this hides from them.

@MainActor
enum MacCaptureProtection {
    static let key = "macHideFromCapture"
    private static var installed = false
    nonisolated(unsafe) private static var observers: [NSObjectProtocol] = []

    /// Off unless turned on on this Mac: on by default it would hide the app from a screen
    /// recognition tool or a person helping through screen sharing, which a blind user relies on.
    static var on: Bool { UserDefaults.standard.bool(forKey: key) }

    /// From the app's start: every window the app has or opens later is marked.
    static func install() {
        guard !installed else { return }
        installed = true
        let center = NotificationCenter.default
        // After each event the app handles, when it becomes active, and as a window takes the
        // keyboard: a sheet or the lock screen is marked as soon as it exists.
        for name in [NSApplication.didUpdateNotification, NSApplication.didBecomeActiveNotification,
                     NSWindow.didBecomeKeyNotification] {
            observers.append(center.addObserver(forName: name, object: nil, queue: .main) { _ in
                MainActor.assumeIsolated { apply() }
            })
        }
    }

    static func apply() {
        guard let app = NSApp else { return }
        let wanted: NSWindow.SharingType = on ? .none : .readOnly
        for window in app.windows where window.sharingType != wanted { window.sharingType = wanted }
    }
}

/// Account settings › This Mac: the switch for it. It takes effect at once; nothing typed is touched.
struct MacCaptureSetting: View {
    @AppStorage(MacCaptureProtection.key) private var hidden = false

    var body: some View {
        Toggle("Keep this app out of screenshots and screen sharing", isOn: $hidden)
            .helpInLabel("Off to start with. While it is on, a person helping you through screen sharing and screen recognition tools cannot see this app. Some capture tools on recent macOS may show the app even when this is on.", label: "Keep this app out of screenshots and screen sharing")
            .onValueChange(of: hidden) { _ in MacCaptureProtection.apply() }
    }
}
