import SwiftUI
import AppKit
import LocalAuthentication

/// The Mac app's lock (4.41.0), with the iPhone's rules (CaseManagementApp.swift, AppLock): a
/// session restored at launch starts locked; the app locks again after 2 minutes away from it
/// (another app in front, the app hidden, the Mac asleep or its screen locked), and at once when
/// the Mac is handed to a client to sign. Touch ID or the Mac's password unlocks.
///
/// While locked the app's window shows nothing but the lock screen, and nothing else of the app
/// can be seen, clicked, typed into or read by VoiceOver: reopening the window from the Dock or
/// the Window menu, or minimising it, still shows only the lock screen, and the window's title
/// (in the Window menu, the Dock's menu and to VoiceOver) is only the app's name.
///
/// 4.44.0: the signed-in window is no longer thrown away under the lock (a VoiceOver user lost
/// their place and what they had typed every time they spent 2 minutes in Zoom). It stays built
/// beneath the lock screen (MacLockCover): drawn at opacity 0 under an opaque lock screen,
/// hidden from VoiceOver, disabled (so no control in it has the keyboard focus or answers a
/// shortcut), not hit by the pointer, and its toolbar hidden. Its title is held at the app's name
/// while locked (holdTitle).
///
/// 4.45.0 (MC1): a sheet or alert open on the window is no longer closed by the lock either.
/// Nearly every form is a sheet, and the lock used to end it and build the window afresh, so a
/// half-written note was gone after 2 minutes in another app, with nothing said. Now each sheet
/// stays open and is hidden where it is (hideOtherWindows: not drawn, not hit by the pointer,
/// its content out of VoiceOver's reach), and comes back exactly as it was after the unlock,
/// with the keyboard focus where it was. As a window with a sheet cannot take the keyboard, the
/// lock screen is then also shown in a window of its own over the app's window (MacLockWindow),
/// which has the keyboard while locked. Nothing is ever built afresh by the lock.
///
/// 4.45.0 round 2 (WM2-0, the lock with a sheet open; written from the code, not tried: no
/// program may be run on the owner's Mac while VoiceOver is on). A hidden sheet is the one
/// place where the app keeps a window nobody can see ordered in while VoiceOver runs, so it is
/// made as dead as a window can be:
/// - it is no longer an accessibility element (it was: a sheet with nothing in it, which
///   VoiceOver could still be sent to, and would have nothing to say in); it is one again
///   after the unlock;
/// - it gives up the keyboard focus itself when it is hidden (before, that was left to AppKit
///   as a side effect of hiding its content);
/// - the lock screen's window takes the keyboard back from it at most LockKeyTakeBacks.most
///   times in LockKeyTakeBacks.span seconds at once, and after that only after a pause: if the
///   system ever gave the keyboard straight back to the sheet, the two windows could have
///   passed it between them without end, each pass a window change VoiceOver is told about;
/// - after the unlock a window that can be seen always has the keyboard: the sheet in front,
///   or, when no sheet is left, the app's window (before: nothing was asked for in that case).
@MainActor
final class AppLock: ObservableObject {
    @Published private(set) var hasUnlocked = false
    @Published private(set) var locked = false
    @Published private(set) var authFailed = false
    @Published private(set) var unavailableReason: String?
    @Published var protectionWarning: String?
    /// The Mac is in a signer's hands (a signature sheet or in-person signing is up).
    @Published private(set) var handedOver = false
    /// 4.45.0: the sheets and alerts hidden by the lock, with what to give back on the unlock.
    private struct HiddenWindow {
        weak var window: NSWindow?
        let alpha: CGFloat
        let ignoredMouse: Bool
        let contentHidden: Bool
        /// Whether the window was an accessibility element (it is not while hidden).
        let element: Bool
        let focus: SavedFocus?
    }
    private var hiddenWindows: [HiddenWindow] = []
    /// How often the lock screen's window has just taken the keyboard back (LockKeyTakeBacks).
    private var takeBacks = LockKeyTakeBacks()
    private var takeBackWaiting = false
    /// The lock screen over the app's window while a hidden sheet is open on it (MacLockWindow).
    private var lockWindow: MacLockWindow? { didSet { lockWindowShown = lockWindow != nil } }
    /// The lock screen is in its own window: the one drawn in the app's window is then only a
    /// cover, hidden from VoiceOver, so Unlock is found once.
    @Published private(set) var lockWindowShown = false
    nonisolated(unsafe) private var lockWindowObservers: [NSObjectProtocol] = []
    /// The window's title while locked: the app's name, whatever the screen underneath sets.
    private var titleObservation: NSKeyValueObservation?
    /// The title the screen underneath set while locked, given back on unlock.
    private var titleUnderLock: String?
    /// What had the keyboard focus when the lock came (the list row, the field being typed in,
    /// with the caret's place): it gets the focus back after the unlock.
    private struct SavedFocus {
        weak var view: NSView?
        var selection: NSRange?
    }
    private var focusBeforeLock: SavedFocus?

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
        lockWindowObservers.forEach(NotificationCenter.default.removeObserver)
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
        // The lock screen's own window has the keyboard, never a sheet hidden under it.
        if locked { lockWindow?.makeKey() }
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
        if !wasLocked, shouldLock, let main = MacMainWindow.shared.window {
            focusBeforeLock = savedFocus(of: main)
        }
        if locked != shouldLock { locked = shouldLock }
        if shouldLock {
            // The title first, so the screen's own title is kept for after the unlock.
            holdTitle()
            hideOtherWindows()
            // A sheet or alert a screen opens while locked (after a load finishes, say) is
            // hidden too: the window under the lock stays alive and can still ask for one.
            MacMainWindow.shared.sheetBegan = { [weak self] in
                // Now if the sheet is already attached, and again once it is.
                self?.hideOtherWindows()
                Task { @MainActor in
                    guard let self, self.locked else { return }
                    self.hideOtherWindows()
                }
            }
        } else if wasLocked {
            MacMainWindow.shared.sheetBegan = nil
            releaseTitle()
            // The sheet that was in front has the keyboard again; in each window the focus goes
            // back to where it was (restoreFocus).
            let shown = showHiddenWindows()
            // A window that can be seen has the keyboard, and so VoiceOver: the sheet in front,
            // or the app's window when no sheet is left (one that ended while it was hidden).
            if let front = shown.front {
                front.makeKey()
            } else if shown.hadLockWindow, let main = MacMainWindow.shared.window, main.isVisible, !main.isKeyWindow {
                main.makeKey()
            }
            restoreFocus(shown.focus)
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

    /// What has the keyboard focus in a window: the view, and for text the caret or selection.
    /// A text field being typed in is found through its field editor.
    private func savedFocus(of window: NSWindow) -> SavedFocus? {
        guard let responder = window.firstResponder, responder !== window else { return nil }
        if let editor = responder as? NSTextView, editor.isFieldEditor, let field = editor.delegate as? NSView {
            return SavedFocus(view: field, selection: editor.selectedRange())
        }
        guard let view = responder as? NSView else { return nil }
        return SavedFocus(view: view, selection: (view as? NSTextView)?.selectedRange())
    }

    /// After the unlock, what had the keyboard focus has it again (once the lock screen has gone
    /// and the windows underneath are enabled: under the lock every control is disabled, which
    /// takes the focus away), if it is still in its window. In a text field the caret goes back
    /// to its place, so typing carries on where it stopped and never replaces the text.
    /// `sheets`: the same for each sheet that was hidden (4.45.0).
    private func restoreFocus(_ sheets: [SavedFocus]) {
        let main = focusBeforeLock
        focusBeforeLock = nil
        guard main != nil || !sheets.isEmpty else { return }
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 300_000_000)
            guard !self.locked else { return }
            for saved in sheets + [main].compactMap({ $0 }) {
                guard let view = saved.view, let window = view.window, window.attachedSheet == nil,
                      window.makeFirstResponder(view) else { continue }
                guard let range = saved.selection,
                      let editor = (view as? NSTextView) ?? (view as? NSControl)?.currentEditor() as? NSTextView,
                      NSMaxRange(range) <= (editor.string as NSString).length else { continue }
                editor.setSelectedRange(range)
            }
        }
    }

    /// The app's window draws only the lock screen while locked (RootView, MacLockCover). Every
    /// sheet and alert on it (and on its sheets: New session, a confirmation, the sign-in sheet,
    /// a file chooser) stays open but hidden: fully transparent, not hit by the pointer, and with
    /// no content for VoiceOver to find; what was typed in it and where the keyboard was are
    /// untouched (4.45.0, MC1). Other panels of the app (Quick Look, the spelling
    /// panel), which hold nothing typed, are closed as before. Nothing is built afresh.
    private func hideOtherWindows() {
        guard locked else { return }
        let main = MacMainWindow.shared.window
        for window in NSApp.windows where window !== main && window !== lockWindow && window.isVisible {
            if window.isSheet || window.sheetParent != nil {
                hide(window)
            } else if window is NSPanel {
                // Quick Look is closed its own way, so the screen that opened it knows it has gone.
                if window.className == "QLPreviewPanel" { window.close() } else { window.orderOut(nil) }
            }
        }
        if let main {
            // A minimised window comes back as the lock screen; nothing else of the app shows.
            main.title = appDisplayName
            if main.attachedSheet != nil { showLockWindow(over: main) }
        }
    }

    private func hide(_ window: NSWindow) {
        guard !hiddenWindows.contains(where: { $0.window === window }) else { return }
        hiddenWindows.append(HiddenWindow(window: window, alpha: window.alphaValue,
                                          ignoredMouse: window.ignoresMouseEvents,
                                          contentHidden: window.contentView?.isHidden ?? false,
                                          element: window.isAccessibilityElement(),
                                          focus: savedFocus(of: window)))
        window.alphaValue = 0
        window.ignoresMouseEvents = true
        // Nothing in it for VoiceOver: a hidden view is not in the accessibility tree. (An
        // override of the window's accessibility children could not be taken back afterwards.)
        // The keyboard focus it gives up is put back after the unlock (restoreFocus).
        window.contentView?.isHidden = true
        // Round 2 (WM2-0): and the window itself is no accessibility element while hidden, so
        // VoiceOver is not offered an empty sheet (a yes or no, given back in showHiddenWindows);
        // and nothing in it keeps the keyboard focus (what had it was saved above).
        window.setAccessibilityElement(false)
        if window.firstResponder !== window { _ = window.makeFirstResponder(nil) }
    }

    /// After the unlock: every hidden sheet is shown again as it was, and the lock screen's own
    /// window goes. Returns the sheet in front (the one to have the keyboard), if one is open,
    /// and what had the keyboard focus in each sheet.
    /// `hadLockWindow`: the lock screen was in its own window, which had the keyboard.
    private func showHiddenWindows() -> (front: NSWindow?, focus: [SavedFocus], hadLockWindow: Bool) {
        var focus: [SavedFocus] = []
        for item in hiddenWindows {
            guard let window = item.window else { continue }
            if let saved = item.focus { focus.append(saved) }
            window.setAccessibilityElement(item.element)
            window.contentView?.isHidden = item.contentHidden
            window.ignoresMouseEvents = item.ignoredMouse
            window.alphaValue = item.alpha
        }
        hiddenWindows = []
        let hadLockWindow = lockWindow != nil
        closeLockWindow()
        takeBacks = LockKeyTakeBacks()
        guard var top = MacMainWindow.shared.window?.attachedSheet else { return (nil, focus, hadLockWindow) }
        while let deeper = top.attachedSheet { top = deeper }
        return (top, focus, hadLockWindow)
    }

    /// The lock screen's window takes the keyboard back from the app's window or a hidden sheet
    /// (LockKeyTakeBacks: at once a few times, then only after a pause, never in a tight loop).
    private func takeKeyBack() {
        guard locked, let lockWindow, !lockWindow.isKeyWindow else { return }
        if takeBacks.allow(at: ProcessInfo.processInfo.systemUptime) {
            lockWindow.makeKey()
            return
        }
        guard !takeBackWaiting else { return }
        takeBackWaiting = true
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: UInt64(LockKeyTakeBacks.pause * 1_000_000_000))
            self.takeBackWaiting = false
            guard self.locked, let lockWindow = self.lockWindow, !lockWindow.isKeyWindow, NSApp.isActive else { return }
            lockWindow.makeKey()
        }
    }

    /// The lock screen in a window of its own, exactly over the app's window and moving with it
    /// (a child window), while a hidden sheet is open: the app's window cannot take the keyboard
    /// or a click while it has a sheet, so its own lock screen (MacLockCover) could not be used.
    private func showLockWindow(over main: NSWindow) {
        if let lockWindow {
            if !lockWindow.isKeyWindow, !authenticating { lockWindow.makeKey() }
            return
        }
        let window = MacLockWindow(contentRect: main.frame, styleMask: [.borderless], backing: .buffered, defer: false)
        window.isReleasedWhenClosed = false
        window.title = appDisplayName
        window.isOpaque = true
        window.backgroundColor = .windowBackgroundColor
        window.hasShadow = false
        window.animationBehavior = .none
        window.contentView = NSHostingView(rootView: MacLockedView(lock: self)
            .frame(maxWidth: .infinity, maxHeight: .infinity)
            .background(Color(nsColor: .windowBackgroundColor).ignoresSafeArea())
            .appForeground()
            .tint(.brand)
            .macTextSize())
        window.setFrame(main.frame, display: false)
        lockWindow = window
        // A child window: shown with the app's window, just above it, wherever that is (never
        // brought in front of another app), and moved, minimised and hidden with it.
        main.addChildWindow(window, ordered: .above)
        let center = NotificationCenter.default
        lockWindowObservers = [
            center.addObserver(forName: NSWindow.didResizeNotification, object: main, queue: .main) { [weak self, weak main] _ in
                MainActor.assumeIsolated {
                    guard let main, let lockWindow = self?.lockWindow else { return }
                    lockWindow.setFrame(main.frame, display: true)
                }
            },
            // The keyboard never goes to a hidden sheet (after the app comes back to the front,
            // say): the lock screen's window takes it back at once.
            center.addObserver(forName: NSWindow.didBecomeKeyNotification, object: nil, queue: .main) { [weak self] note in
                MainActor.assumeIsolated {
                    guard let self, self.locked, let lockWindow = self.lockWindow,
                          let window = note.object as? NSWindow, window !== lockWindow,
                          window === MacMainWindow.shared.window || self.hiddenWindows.contains(where: { $0.window === window })
                    else { return }
                    self.takeKeyBack()
                }
            },
        ]
        // The app's key window (also the one to be key when the app next comes to the front).
        window.makeKey()
    }

    private func closeLockWindow() {
        lockWindowObservers.forEach(NotificationCenter.default.removeObserver)
        lockWindowObservers = []
        guard let window = lockWindow else { return }
        lockWindow = nil
        window.parent?.removeChildWindow(window)
        window.orderOut(nil)
        window.contentView = nil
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

/// How often the lock screen's window may take the keyboard back from a hidden sheet at once
/// (round 2, WM2-0). Foundation only: the tests compile it. Taking it back is right every time
/// (a hidden sheet must never have the keyboard), but each time is a change of key window that
/// VoiceOver is told about, and if the system ever handed the keyboard straight back to the
/// sheet, an unlimited take-back would be a loop with no end. So: `most` times within `span`
/// seconds at once; beyond that the caller waits `pause` seconds and takes it back once.
struct LockKeyTakeBacks {
    static let most = 3
    static let span: TimeInterval = 2
    static let pause: TimeInterval = 0.5
    private(set) var times: [TimeInterval] = []

    /// `now`: seconds on a clock that only goes forward (the system's uptime).
    mutating func allow(at now: TimeInterval) -> Bool {
        times.removeAll { now - $0 >= Self.span || now < $0 }
        guard times.count < Self.most else { return false }
        times.append(now)
        return true
    }
}

/// The lock screen's own window (4.45.0), shown over the app's window while a sheet is open
/// and hidden under the lock (AppLock.showLockWindow): it takes the keyboard, so Return, Space
/// and VoiceOver reach Unlock, and nothing typed goes to the hidden sheet.
final class MacLockWindow: NSWindow {
    override var canBecomeKey: Bool { true }
    override var canBecomeMain: Bool { false }
}

/// The app's one window (set by RootView's MacWindowReader), so the lock knows which window
/// is the app's own and which are others to hide.
@MainActor final class MacMainWindow: ObservableObject {
    static let shared = MacMainWindow()
    weak var window: NSWindow?
    /// A sheet is open on the window: switching sections waits until it closes (L-M1).
    @Published private(set) var sheetOpen = false
    /// Called as a sheet begins on the window or on one of its sheets (AppLock hides it while locked).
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
            // A sheet on a sheet (a confirmation on a form) begins on the sheet, not the window.
            center.addObserver(forName: NSWindow.willBeginSheetNotification, object: nil, queue: .main) { [weak self, weak window] note in
                MainActor.assumeIsolated {
                    guard let parent = note.object as? NSWindow, parent !== window, parent.sheetParent != nil else { return }
                    self?.sheetBegan?()
                }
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
                    .accessibilityHidden(lock.lockWindowShown)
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
    /// Marks the sign-in sheet (hidden under the lock like any other sheet: AppLock).
    nonisolated static let windowID = NSUserInterfaceItemIdentifier("reauthSheet")
    private var sheet: NSWindow?

    func show(_ api: API) {
        guard sheet == nil else { reassert(); return }
        let host = NSHostingController(rootView: LoginView(reauth: true).environmentObject(api).tint(Color.brand)
            .macTextSize()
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

    /// Sign-in is done (or the account signed out): the sheet goes.
    func hide() {
        guard let sheet else { return }
        sheet.sheetParent?.endSheet(sheet)
        sheet.orderOut(nil)
        self.sheet = nil
    }
}
