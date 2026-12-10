#if os(iOS)
import SwiftUI
import UIKit

// The iPhone's screens covered while the screen is being recorded or mirrored (4.45.0): a screen
// recording, AirPlay or a cable to a display, iPhone Mirroring, or a call's screen sharing. iOS
// says when that starts and stops (UIScreen.isCaptured), so the app draws a plain cover over
// its windows for as long as it lasts; the recording or the other display shows the cover, not
// a client's record.
//
// What it does not do, said in MAC-APP.md and in the setting itself: iOS lets no app block or
// even delay a screenshot, so a screenshot still shows the screen. And it is off until turned
// on (Account settings): a blind person may be relying on a sighted helper who watches the
// mirrored or shared screen, and the cover would hide the app from that helper.
//
// VoiceOver is not interfered with: while VoiceOver is on, the cover is only a picture. It is
// hidden from VoiceOver and lets every touch through, so the app underneath is read and worked
// as before (much as with Screen Curtain), and what is recorded or mirrored is still the cover.
// With VoiceOver off the cover also takes the touches, so nobody works a screen they cannot
// see. The app's own session recording is sound only and has nothing to do with this.

@MainActor
final class CaptureCover {
    static let shared = CaptureCover()
    /// Account settings: off unless turned on on this iPhone.
    nonisolated static let key = "coverWhileScreenCaptured"

    private var window: CoverWindow?
    private var observers: [NSObjectProtocol] = []
    private var shown = false

    static var on: Bool { UserDefaults.standard.bool(forKey: key) }

    /// From the app's start (CaseManagementApp.init): looks again whenever recording or
    /// mirroring starts or stops, a scene comes forward, VoiceOver goes on or off, or the
    /// setting changes.
    func install() {
        guard observers.isEmpty else { return }
        let center = NotificationCenter.default
        for name in [UIScreen.capturedDidChangeNotification, UIScene.didActivateNotification,
                     UIScene.willEnterForegroundNotification, UIScene.didDisconnectNotification,
                     UIAccessibility.voiceOverStatusDidChangeNotification, UserDefaults.didChangeNotification] {
            observers.append(center.addObserver(forName: name, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.refresh() }
            })
        }
    }

    private var scene: UIWindowScene? {
        let scenes = UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }
        return scenes.first { $0.activationState == .foregroundActive }
            ?? scenes.first { $0.activationState != .unattached && $0.activationState != .background }
            ?? scenes.first
    }

    func refresh() {
        guard let scene else { return }
        let wanted = Self.on && scene.screen.isCaptured
        if !wanted {
            if shown {
                shown = false
                window?.isHidden = true
                window = nil
                A11y.announce("The screen is no longer being recorded or mirrored. The app is shown again.")
            }
            return
        }
        // A cover built for a scene that has gone cannot cover anything: a new one is made.
        if window?.windowScene !== scene { window?.isHidden = true; window = nil }
        let voiceOver = UIAccessibility.isVoiceOverRunning
        if window == nil {
            let cover = CoverWindow(windowScene: scene)
            // Above the app's screens, sheets and alerts and the sign-in-again window; below the
            // app lock, which shows nothing of a client and must stay workable.
            cover.windowLevel = UIWindow.Level(rawValue: UIWindow.Level.alert.rawValue + 0.8)
            window = cover
        }
        guard let window else { return }
        if window.rootViewController == nil || window.picture != voiceOver {
            let host = UIHostingController(rootView: CaptureCoverView(voiceOver: voiceOver))
            host.view.backgroundColor = .systemBackground
            window.rootViewController = host
            // With VoiceOver on, only a picture: nothing of it is read and every touch goes through.
            window.picture = voiceOver
            window.isUserInteractionEnabled = !voiceOver
        }
        if window.isHidden { window.isHidden = false }
        if !shown {
            shown = true
            A11y.announce(voiceOver
                ? "The screen is being recorded or mirrored, so the app's screens are covered on it. VoiceOver still reads the app."
                : "The screen is being recorded or mirrored, so the app is covered until that stops.")
        }
    }
}

/// Never the key window: the keyboard and the app lock's own bookkeeping stay with the app's windows.
private final class CoverWindow: UIWindow {
    /// VoiceOver is on: the cover is a picture only, whatever else hides or shows windows (the
    /// app lock hides and gives back every window of the scene).
    var picture = false
    override var canBecomeKey: Bool { false }
    override var accessibilityElementsHidden: Bool {
        get { picture || super.accessibilityElementsHidden }
        set { super.accessibilityElementsHidden = newValue }
    }
}

private struct CaptureCoverView: View {
    let voiceOver: Bool

    var body: some View {
        ZStack {
            Color(.systemBackground).ignoresSafeArea()
            VStack(spacing: 12) {
                Image(systemName: "eye.slash").font(.largeTitle).accessibilityHidden(true)
                Text("Covered while the screen is recorded or mirrored")
                    .font(.title3.bold())
                    .multilineTextAlignment(.center)
                    .accessibilityAddTraits(.isHeader)
                Text(voiceOver
                     ? "VoiceOver still reads and works the app. Stop recording or mirroring to see it again."
                     : "Stop recording or mirroring to see the app again. To show the app while the screen is recorded or mirrored, stop first, then turn this off in Account settings.")
                    .multilineTextAlignment(.center)
            }
            .foregroundStyle(.primary)
            .padding(24)
        }
        // While VoiceOver is on the cover is a picture only (the window is hidden from it too).
        .accessibilityHidden(voiceOver)
    }
}

/// Account settings › this iPhone: the switch for it. It takes effect at once.
struct CaptureCoverSetting: View {
    @AppStorage(CaptureCover.key) private var cover = false

    var body: some View {
        Toggle("Cover the app while the screen is recorded or mirrored", isOn: $cover)
            .helpInLabel("Off to start with, because a person helping you by watching your mirrored or shared screen could not see this app while it is on. VoiceOver still reads the app. iOS lets no app block a screenshot, so a screenshot still shows the screen.", label: "Cover the app while the screen is recorded or mirrored")
            .onValueChange(of: cover) { _ in CaptureCover.shared.refresh() }
    }
}
#endif
