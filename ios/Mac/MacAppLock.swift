import SwiftUI
import AppKit
import LocalAuthentication

/// The Mac app's lock (4.41.0), with the iPhone's rules (CaseManagementApp.swift, AppLock): a
/// session restored at launch starts locked; the app locks again after 2 minutes away from it
/// (another app in front, the app hidden, the Mac asleep or its screen locked), and at once when
/// the Mac is handed to a client to sign. Touch ID or the Mac's password unlocks.
///
/// While locked the app's window shows nothing but the lock screen, and every other window of
/// the app (a sheet, an alert, Quick Look, the sign-in sheet) is put away. So the lock does not
/// depend on hiding windows: reopening the window from the Dock or the Window menu, or
/// minimising it, still shows only the lock screen, and the window's title (in the Window menu,
/// the Dock's menu and to VoiceOver) is only the app's name.
///
/// 4.44.0: the signed-in window is no longer thrown away under the lock (a VoiceOver user lost
/// their place and what they had typed every time they spent 2 minutes in Zoom). It stays built
/// beneath the lock screen (MacLockCover): drawn at opacity 0 under an opaque lock screen,
/// hidden from VoiceOver, disabled (so no control in it has the keyboard focus or answers a
/// shortcut), not hit by the pointer, and its toolbar hidden. Its title is held at the app's name
/// while locked (holdTitle). A sheet, alert or panel is a window of its own, so it is still
/// closed; as SwiftUI would show a closed sheet again, a lock that closes one also builds the
/// window afresh (closedWindows), which loses the open screens as before 4.44.0.
@MainActor
final class AppLock: ObservableObject {
    @Published private(set) var hasUnlocked = false
    @Published private(set) var locked = false
    @Published private(set) var authFailed = false
    @Published private(set) var unavailableReason: String?
    @Published var protectionWarning: String?
    /// The Mac is in a signer's hands (a signature sheet or in-person signing is up).
    @Published private(set) var handedOver = false
    /// Counts the locks that had to close a sheet, alert or panel of the app's window: RootView
    /// builds the signed-in window afresh when it changes (4.44.0), so SwiftUI, whose state still
    /// says the sheet is open, never shows it again over the lock screen.
    @Published private(set) var closedWindows = 0
    /// The window's title while locked: the app's name, whatever the screen underneath sets.
    private var titleObservation: NSKeyValueObservation?
    /// The title the screen underneath set while locked, given back on unlock.
    private var titleUnderLock: String?
    /// What had the keyboard focus when the lock came (the list row, the field being typed in):
    /// it gets the focus back after the unlock.
    private weak var focusBeforeLock: NSResponder?

    /// A signing screen opened: the window behind its sheet is covered (MacMainView) and its
    /// title hidden, so the signer sees only what they sign.
    func handOver() {
        handedOver = true
        MacMainWindow.shared.window?.titleVisibility = .hidden
    }
    /// The signing screen has gone. The staff member's own close() locks first (lockNow); any
    /// other way it went (Escape, the window closed, the app hidden) locks here, so the Mac is
    /// never given back to the signer unlocked.
    func endHandOver() {
        guard handedOver else { return }
        handedOver = false
        MacMainWindow.shared.window?.titleVisibility = .visible
        if signedIn && unlocked { lockNow() }
    }

    private static let graceSeconds: Int64 = 120
    private static let warnedKey = "noPasscodeWarningShown"

    private var signedIn = false
    private var unlocked = false
    private var started = false
    private var needsPrompt = false
    private var authenticating = false
    /// The Mac's screen is locked (com.apple.screenIsLocked until screenIsUnlocked): the display
    /// waking under the login window is not the person coming back.
    private var screenLocked = false
    private var awaySince: ContinuousClock.Instant?
    /// Locks when 2 minutes away are up, even if the window stays on screen (L-M2).
    private var awayTimer: Timer?
    nonisolated(unsafe) private var observers: [NSObjectProtocol] = []
    nonisolated(unsafe) private var workspaceObservers: [NSObjectProtocol] = []
    nonisolated(unsafe) private var distributedObservers: [NSObjectProtocol] = []

    private(set) lazy var unlockHint: String = {
        let context = LAContext()
        _ = context.canEvaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, error: nil)
        return context.biometryType == .touchID
            ? "Unlock with Touch ID or your Mac password."
            : "Unlock with your Mac password."
    }()

    init() {
        let center = NotificationCenter.default
        let workspace = NSWorkspace.shared.notificationCenter
        let distributed = DistributedNotificationCenter.default()
        observers = [
            center.addObserver(forName: NSApplication.didResignActiveNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.wentAway() }
            },
            // Before the window draws again (becoming active, unhidden): lock first if the 2
            // minutes are up, so no record shows for a moment.
            center.addObserver(forName: NSApplication.willBecomeActiveNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.lockIfAwayTooLong() }
            },
            center.addObserver(forName: NSApplication.willUnhideNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.lockIfAwayTooLong() }
            },
            center.addObserver(forName: NSApplication.didBecomeActiveNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.cameBack() }
            },
        ]
        workspaceObservers = [
            workspace.addObserver(forName: NSWorkspace.screensDidSleepNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.wentAway() }
            },
            workspace.addObserver(forName: NSWorkspace.sessionDidResignActiveNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.wentAway() }
            },
            workspace.addObserver(forName: NSWorkspace.screensDidWakeNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated {
                    guard let self, !self.screenLocked else { return }
                    self.cameBack(onlyIfActive: true)
                }
            },
            workspace.addObserver(forName: NSWorkspace.sessionDidBecomeActiveNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.cameBack(onlyIfActive: true) }
            },
        ]
        distributedObservers = [
            distributed.addObserver(forName: Notification.Name("com.apple.screenIsLocked"), object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated {
                    self?.screenLocked = true
                    self?.wentAway()
                }
            },
            distributed.addObserver(forName: Notification.Name("com.apple.screenIsUnlocked"), object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated {
                    self?.screenLocked = false
                    self?.cameBack(onlyIfActive: true)
                }
            },
        ]
    }

    deinit {
        observers.forEach(NotificationCenter.default.removeObserver)
        workspaceObservers.forEach(NSWorkspace.shared.notificationCenter.removeObserver)
        distributedObservers.forEach(DistributedNotificationCenter.default().removeObserver)
    }

    // MARK: Session

    func start(signedIn: Bool) {
        guard !started else { return }
        started = true
        self.signedIn = signedIn
        needsPrompt = signedIn
        refresh()
        promptIfNeeded()
    }

    func signedInChanged(_ nowSignedIn: Bool) {
        signedIn = nowSignedIn
        if nowSignedIn {
            markUnlocked()
            warnIfDeviceCannotLock()
        } else {
            unlocked = false
            hasUnlocked = false
            authFailed = false
            unavailableReason = nil
            needsPrompt = false
            refresh()
        }
    }

    func lockNow() {
        guard signedIn, unlocked else { return }
        unlocked = false
        authFailed = false
        needsPrompt = true
        refresh()
        promptIfNeeded()
    }

    // MARK: Away and back

    /// The app went to the background, the display slept or the screen locked: the 2 minutes
    /// start (once), and a timer locks when they are up even if the window stays on screen.
    private func wentAway() {
        // The unlock prompt itself makes the app inactive: that is not going away.
        guard !authenticating, awaySince == nil else { return }
        awaySince = .now
        awayTimer?.invalidate()
        let timer = Timer(timeInterval: TimeInterval(Self.graceSeconds), repeats: false) { [weak self] _ in
            MainActor.assumeIsolated { self?.awayTimeUp() }
        }
        // Common modes, so it also fires while a menu is open or a window is being dragged.
        RunLoop.main.add(timer, forMode: .common)
        awayTimer = timer
    }

    private func awayTimeUp() {
        guard awaySince != nil, signedIn, unlocked else { return }
        unlocked = false
        authFailed = false
        needsPrompt = true
        refresh()
    }

    /// About to be shown again: locks at once if the 2 minutes passed (the prompt comes with
    /// didBecomeActive).
    private func lockIfAwayTooLong() {
        guard !authenticating, let since = awaySince, signedIn, unlocked,
              ContinuousClock.now - since >= .seconds(Self.graceSeconds) else { return }
        unlocked = false
        authFailed = false
        needsPrompt = true
        refresh()
    }

    /// Back in front (the app active again, the screen unlocked or the display awake): locks if
    /// the 2 minutes passed, then asks to unlock once. A prompt that was cancelled or failed is
    /// not asked again by itself: the Unlock button stays.
    private func cameBack(onlyIfActive: Bool = false) {
        // The unlock prompt closing makes the app active again: that is not coming back.
        guard !authenticating else { return }
        if onlyIfActive && !NSApp.isActive { return }
        awayTimer?.invalidate()
        awayTimer = nil
        lockIfAwayTooLong()
        awaySince = nil
        refresh()
        promptIfNeeded()
    }

    // MARK: Unlocking

    private func promptIfNeeded() {
        guard signedIn, !unlocked, needsPrompt, !authenticating, NSApp.isActive else { return }
        needsPrompt = false
        Task { await authenticate() }
    }

    /// Touch ID with the Mac's password as the fallback. Also the Unlock button's action.
    func authenticate() async {
        guard signedIn, !unlocked, !authenticating else { return }
        authenticating = true
        defer { authenticating = false }
        let context = LAContext()
        var error: NSError?
        guard context.canEvaluatePolicy(.deviceOwnerAuthentication, error: &error) else {
            guard error?.code == LAError.Code.passcodeNotSet.rawValue else {
                let reason = "This Mac can't check Touch ID or your password right now, so your client records stay locked. Wait a while, then choose Unlock."
                authFailed = true
                unavailableReason = reason
                Task {
                    try? await Task.sleep(nanoseconds: 600_000_000)
                    if self.locked { announce(reason) }
                }
                return
            }
            warnDeviceCannotLock(error)
            markUnlocked()
            return
        }
        unavailableReason = nil
        UserDefaults.standard.removeObject(forKey: Self.warnedKey)
        var ok = false
        do {
            ok = try await context.evaluatePolicy(.deviceOwnerAuthentication, localizedReason: "unlock your client records")
        } catch {
            ok = false
        }
        guard signedIn else { return }
        if ok {
            markUnlocked()
        } else {
            authFailed = true
            Task {
                try? await Task.sleep(nanoseconds: 600_000_000)
                if self.locked { announce("Unlock didn't succeed. Use the Unlock button to try again.") }
            }
        }
    }

    private func markUnlocked() {
        // However long the prompt stayed open, the person has just unlocked: no time away counts.
        awaySince = nil
        awayTimer?.invalidate()
        awayTimer = nil
        unlocked = true
        hasUnlocked = true
        authFailed = false
        unavailableReason = nil
        needsPrompt = false
        refresh()
    }

    private func warnIfDeviceCannotLock() {
        var error: NSError?
        if LAContext().canEvaluatePolicy(.deviceOwnerAuthentication, error: &error) {
            UserDefaults.standard.removeObject(forKey: Self.warnedKey)
        } else {
            warnDeviceCannotLock(error)
        }
    }

    private func warnDeviceCannotLock(_ error: NSError?) {
        guard !UserDefaults.standard.bool(forKey: Self.warnedKey) else { return }
        UserDefaults.standard.set(true, forKey: Self.warnedKey)
        if error?.code == LAError.Code.passcodeNotSet.rawValue {
            protectionWarning = "This Mac has no login password, so the app cannot lock itself. Anyone who uses this Mac can open client records. Set a login password in System Settings, Users & Groups, to protect them."
        } else {
            protectionWarning = "This Mac could not check Touch ID or your password just now. When the app next locks, it stays locked until the Mac can check them again."
        }
    }

    // MARK: Locking the window

    private func refresh() {
        let shouldLock = signedIn && !unlocked
        let wasLocked = locked
        if !wasLocked, shouldLock, let main = MacMainWindow.shared.window,
           let responder = main.firstResponder, responder !== main {
            focusBeforeLock = responder
        }
        if locked != shouldLock { locked = shouldLock }
        if shouldLock {
            // The title first, so the screen's own title is kept for after the unlock.
            holdTitle()
            putAwayOtherWindows()
            // A sheet or alert a screen opens while locked (after a load finishes, say) is put
            // away too: the window under the lock stays alive and can still ask for one.
            MacMainWindow.shared.sheetBegan = { [weak self] in
                Task { @MainActor in
                    guard let self, self.locked else { return }
                    self.putAwayOtherWindows()
                }
            }
        } else if wasLocked {
            releaseTitle()
            restoreFocus()
        }
    }

    /// While locked, the window's title is the app's name: the screen kept underneath may set
    /// its own (a client's name) at any time, and the title is read in the Window menu, the
    /// Dock's menu and by VoiceOver.
    private func holdTitle() {
        guard let main = MacMainWindow.shared.window else { return }
        if titleObservation == nil {
            titleObservation = main.observe(\.title, options: [.new]) { [weak self] window, _ in
                MainActor.assumeIsolated { self?.keepLockTitle(window) }
            }
        }
        keepLockTitle(main)
    }

    private func keepLockTitle(_ window: NSWindow) {
        guard locked, window.title != appDisplayName else { return }
        titleUnderLock = window.title
        window.title = appDisplayName
    }

    private func releaseTitle() {
        titleObservation?.invalidate()
        titleObservation = nil
        if let title = titleUnderLock, let main = MacMainWindow.shared.window, !handedOver {
            main.title = title
        }
        titleUnderLock = nil
    }

    /// After the unlock, what had the keyboard focus has it again (once the lock screen has gone
    /// and the window underneath is enabled), if it is still in the window.
    private func restoreFocus() {
        guard let responder = focusBeforeLock else { return }
        focusBeforeLock = nil
        Task { @MainActor [weak responder] in
            try? await Task.sleep(nanoseconds: 300_000_000)
            guard !self.locked, let responder, let main = MacMainWindow.shared.window,
                  main.attachedSheet == nil else { return }
            let inWindow = (responder as? NSView)?.window === main
            if inWindow { main.makeFirstResponder(responder) }
        }
    }

    /// The app's window draws only the lock screen while locked (RootView, MacLockCover); every
    /// other window of the app (a sheet, an alert, a Quick Look panel) is put away. The sign-in
    /// sheet (ReauthPresenter) comes back after the unlock; any other window put away means the
    /// signed-in window is built afresh (closedWindows), so SwiftUI cannot show it again.
    private func putAwayOtherWindows() {
        let main = MacMainWindow.shared.window
        var closedOne = false
        // Panels (Quick Look), sheets and windows attached to the app's window; never AppKit's
        // own windows (such as the full-screen title bar).
        for window in NSApp.windows where window !== main && window.isVisible
            && (window is NSPanel || window.isSheet || (main != nil && window.sheetParent === main)) {
            if let parent = window.sheetParent { parent.endSheet(window) }
            window.orderOut(nil)
            if window.identifier != ReauthPresenter.windowID { closedOne = true }
        }
        if closedOne { closedWindows += 1 }
        if let main {
            // A minimised window comes back as the lock screen; nothing else of the app shows.
            main.title = appDisplayName
        }
    }

    #if DEBUG
    /// Debug builds only: lock at once with no account signed in, to try the lock (MacCommands).
    func debugLockForTesting() {
        signedIn = true
        unlocked = false
        hasUnlocked = true
        needsPrompt = false
        refresh()
    }
    #endif
}

/// The app's one window (set by RootView's MacWindowReader), so the lock knows which window
/// is the app's own and which are others to put away.
@MainActor final class MacMainWindow: ObservableObject {
    static let shared = MacMainWindow()
    weak var window: NSWindow?
    /// A sheet is open on the window: switching sections waits until it closes (L-M1).
    @Published private(set) var sheetOpen = false
    /// Called as a sheet begins on the window (AppLock puts it away while locked).
    var sheetBegan: (() -> Void)?
    private var observers: [NSObjectProtocol] = []

    func attach(_ window: NSWindow) {
        guard self.window !== window else { return }
        self.window = window
        let center = NotificationCenter.default
        observers.forEach(center.removeObserver)
        observers = [
            center.addObserver(forName: NSWindow.willBeginSheetNotification, object: window, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.sheetOpen = true; self?.sheetBegan?() }
            },
            center.addObserver(forName: NSWindow.didEndSheetNotification, object: window, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.sheetOpen = window.attachedSheet != nil }
            },
        ]
        sheetOpen = window.attachedSheet != nil
    }
}

/// Finds the NSWindow a SwiftUI view is in.
struct MacWindowReader: NSViewRepresentable {
    func makeNSView(context: Context) -> NSView { Reader() }
    func updateNSView(_ nsView: NSView, context: Context) {}
    final class Reader: NSView {
        override func viewDidMoveToWindow() {
            super.viewDidMoveToWindow()
            if let window { MacMainWindow.shared.attach(window) }
        }
    }
}

/// The app's window with the lock over it (4.44.0): while `covered`, the window's content stays
/// built underneath, but is not drawn (opacity 0, under the opaque lock screen), not read by
/// VoiceOver, not hit by the pointer, and disabled, so nothing in it has the keyboard focus or
/// answers a keyboard shortcut. Its toolbar is hidden by the lock screen (MacLockedView).
struct MacLockCover<Content: View>: View {
    @ObservedObject var lock: AppLock
    let covered: Bool
    @ViewBuilder let content: Content

    var body: some View {
        ZStack {
            content
                .opacity(covered ? 0 : 1)
                .accessibilityHidden(covered)
                .allowsHitTesting(!covered)
                .disabled(covered)
            if covered {
                MacLockedView(lock: lock)
                    .frame(maxWidth: .infinity, maxHeight: .infinity)
                    .background(Color(nsColor: .windowBackgroundColor).ignoresSafeArea())
                    .contentShape(Rectangle())
            }
        }
    }
}

/// The window while the app is locked: the lock screen and nothing else, titled with the app's
/// name, no toolbar. Return chooses Unlock, which also has the keyboard and VoiceOver focus.
struct MacLockedView: View {
    @ObservedObject var lock: AppLock

    var body: some View {
        LockOverlay(lock: lock)
            // 4.42.0: a recording carries on while locked; it can be stopped here.
            .safeAreaInset(edge: .bottom) {
                MacLockRecordingBar(recorder: SessionRecorder.macShared, clock: SessionRecorder.macShared.clock)
            }
            .navigationTitle(appDisplayName)
            .toolbar(.hidden, for: .windowToolbar)
    }
}

/// The Unlock button on the Mac: the default button (Return), with the focus when it appears.
struct MacUnlockButton: ViewModifier {
    @FocusState private var focused: Bool
    @AccessibilityFocusState private var voiceOverFocused: Bool

    func body(content: Content) -> some View {
        content
            .keyboardShortcut(.defaultAction)
            .focusable()
            .focused($focused)
            .accessibilityFocused($voiceOverFocused)
            .onAppear {
                focused = true
                Task {
                    try? await Task.sleep(nanoseconds: 300_000_000)
                    voiceOverFocused = true
                }
            }
            // 4.42.0: the lock screen's Stop recording goes away: VoiceOver comes back here.
            .onReceive(NotificationCenter.default.publisher(for: .macRecordingStoppedOnLock)) { _ in
                Task {
                    try? await Task.sleep(nanoseconds: 300_000_000)
                    voiceOverFocused = true
                }
            }
    }
}

/// Sign-in after the server refused the session (API.reauthRequired), as a sheet on the app's
/// window (above any sheet already open there), so every open screen and anything typed in it
/// stays underneath and nothing below can be used until it is done.
@MainActor
final class ReauthPresenter: ObservableObject {
    /// Marks the sign-in sheet, which the lock puts away and gives back (AppLock).
    nonisolated static let windowID = NSUserInterfaceItemIdentifier("reauthSheet")
    private var sheet: NSWindow?

    func show(_ api: API) {
        guard sheet == nil else { reassert(); return }
        let host = NSHostingController(rootView: LoginView(reauth: true).environmentObject(api).tint(Color.brand)
            .frame(minWidth: 480, minHeight: 520))
        let window = NSWindow(contentViewController: host)
        window.title = "Sign in again"
        window.identifier = Self.windowID
        sheet = window
        reassert()
    }

    /// Puts the sign-in sheet on the app's window (again after the app lock gave it back).
    func reassert() {
        guard let sheet, sheet.sheetParent == nil else { return }
        let main = MacMainWindow.shared.window ?? NSApp.windows.first { $0.isVisible && $0.sheetParent == nil
            && $0.level == .normal && $0 !== sheet && $0.canBecomeMain }
        guard var parent = main else { return }
        while let deeper = parent.attachedSheet { parent = deeper }
        parent.beginSheet(sheet)
    }

    /// While the app is locked the sign-in sheet is put away with everything else (AppLock); the
    /// unlock puts it back (reassert).
    func hide() {
        guard let sheet else { return }
        sheet.sheetParent?.endSheet(sheet)
        sheet.orderOut(nil)
        self.sheet = nil
    }
}
