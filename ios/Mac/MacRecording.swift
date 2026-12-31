import SwiftUI
import AppKit
import Combine

// 4.42.0: recording on the Mac, around the case-note editor's own Record session
// (ClientsView, SessionRecording.swift): what to record, the call extras while recording, the
// menu bar item, the Dock menu, the lock screen's Stop and quitting while recording.

/// "What to record" and "Call sound from", remembered on this Mac.
@MainActor final class MacRecordingChoice: ObservableObject {
    static let shared = MacRecordingChoice()

    struct App: Identifiable, Hashable {
        let id: String      // bundle ID
        let name: String
        let pid: pid_t
    }

    private static let callKey = "macRecordCall"
    private static let sourceKey = "macRecordCallSource"

    /// A call on this Mac (true) or this room (false).
    @Published var call: Bool { didSet { UserDefaults.standard.set(call, forKey: Self.callKey) } }
    /// The chosen app's bundle ID, or "" for all sound on this Mac.
    @Published var sourceID: String {
        didSet { if sourceID != oldValue, !refreshing { UserDefaults.standard.set(sourceID, forKey: Self.sourceKey) } }
    }
    /// The apps running now (each can make sound), by name.
    @Published private(set) var apps: [App] = []
    private var refreshing = false
    private var observers: [NSObjectProtocol] = []

    private init() {
        call = UserDefaults.standard.bool(forKey: Self.callKey)
        sourceID = ""
        refresh()
        let center = NSWorkspace.shared.notificationCenter
        observers = [NSWorkspace.didLaunchApplicationNotification, NSWorkspace.didTerminateApplicationNotification].map {
            center.addObserver(forName: $0, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.refresh() }
            }
        }
    }

    /// The running apps, and the remembered one chosen again if it is running (else All sound).
    func refresh() {
        let own = Bundle.main.bundleIdentifier ?? ""
        apps = NSWorkspace.shared.runningApplications
            .filter { $0.activationPolicy == .regular && $0.bundleIdentifier != nil && $0.bundleIdentifier != own }
            .compactMap { app in app.bundleIdentifier.map { App(id: $0, name: app.localizedName ?? $0, pid: app.processIdentifier) } }
            .sorted { $0.name.localizedStandardCompare($1.name) == .orderedAscending }
        let stored = UserDefaults.standard.string(forKey: Self.sourceKey) ?? ""
        refreshing = true
        sourceID = RecordingRules.rememberedSource(stored, running: apps.map(\.id))
        refreshing = false
    }

    /// The source chosen now.
    var source: MacCallSource {
        guard let app = apps.first(where: { $0.id == sourceID }) else { return .allSound }
        return MacCallSource(bundleID: app.id, pid: app.pid, name: app.name)
    }
}

/// The two quiet pickers above Record session: plain labels, nothing said as they change.
struct MacRecordChoiceView: View {
    @ObservedObject private var choice = MacRecordingChoice.shared

    var body: some View {
        Picker("What to record", selection: $choice.call) {
            Text("This room (microphone)").tag(false)
            Text("A call on this Mac and my microphone").tag(true)
        }
        if choice.call {
            Picker("Call sound from", selection: $choice.sourceID) {
                Text("All sound on this Mac").tag("")
                ForEach(choice.apps) { app in Text(app.name).tag(app.id) }
            }
            .onAppear { choice.refresh() }
        }
    }
}

/// Before and while recording, only when the microphone used is a Bluetooth headset's own: what
/// that does to everything heard in it, and where to choose another. Nothing is here otherwise
/// (the microphone's name is in the consent question). A call is recorded from the Mac's own
/// microphone instead when it has one (4.48.3), so only a room recording, or a Mac with no
/// microphone of its own, is warned.
struct MacMicrophoneNotice: View {
    /// A call (else this room).
    let call: Bool
    @ObservedObject private var microphone = MacMicrophone.shared

    var body: some View {
        if call ? microphone.callBluetooth : microphone.bluetooth, let name = microphone.name {
            Text(RecordingRules.bluetoothWarning(name))
            Button("Open Sound Settings") { MacPrivacySettings.openSound() }
        }
    }
}

/// While a call is recorded: "I said the notice" (with the words to say in its label: one stop),
/// the call playing from the speakers, and why the call's sound is not recorded, when it is not (with
/// Try again, Open System Settings and, when offered, the microphone only). VoiceOver goes to the
/// problem each time it changes (ML2).
struct MacCallRecordingExtras: View {
    @ObservedObject var recorder: SessionRecorder
    @AccessibilityFocusState private var problemFocused: Bool

    var body: some View {
        if recorder.showsCallExtras {
            Toggle(RecordingRules.noticeToggleLabel, isOn: $recorder.noticeSaid)
            if recorder.callOnSpeakers {
                Text(RecordingRules.speakersWarning)
            }
            if let issue = recorder.callIssue {
                // The one problem here: VoiceOver is put on it when it appears or changes.
                Text(issue.message)
                    .accessibilityFocused($problemFocused)
                    .onAppear { focusProblem() }
                    .onValueChange(of: issue.message) { _ in focusProblem() }
                if issue.offersTryAgain {
                    Button("Try again") { recorder.retryCallSound() }
                }
                Button("Open System Settings") { MacPrivacySettings.openSystemAudio() }
                if issue.offersMicrophoneOnly {
                    Button("Carry on with the microphone only") { recorder.carryOnMicrophoneOnly() }
                }
            }
        }
    }

    private func focusProblem() {
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 300_000_000)
            problemFocused = true
        }
    }
}

/// Pause, Resume and Stop for the menus (4.44.0): the menu bar item, the Dock menu, the lock
/// screen and the app's Recording menu (MacApp's MacCommands) all go through these, so each
/// way offers and does the same. Pause and Resume only while recording or paused, and never
/// while the app is locked or in a client's hands; Stop whenever a recording is going (also
/// while locked: VoiceOver then goes back to Unlock).
@MainActor enum MacRecordingControl {
    static var recorder: SessionRecorder { SessionRecorder.macShared }

    /// A recording is going (starting with the notice, recording or paused).
    static var isActive: Bool { recorder.isActive }
    static var isPaused: Bool { recorder.phase == .paused }
    /// "Pause Recording" or "Resume Recording", for a menu item.
    static var pauseOrResumeTitle: String { isPaused ? "Resume Recording" : "Pause Recording" }

    /// Whether Pause or Resume may be chosen now.
    static func canPauseOrResume(lock: AppLock?) -> Bool {
        let live = recorder.phase == .recording || recorder.phase == .paused
        let away = lock.map { $0.locked || $0.handedOver } ?? false
        return live && !away
    }

    static func pauseOrResume(lock: AppLock?) {
        guard canPauseOrResume(lock: lock) else { return }
        if isPaused { recorder.resume() } else { recorder.pause() }
    }

    /// Stops the recording (it reaches its note as the other ways do). While locked, VoiceOver
    /// goes back to the lock screen's Unlock.
    static func stop(lock: AppLock?) {
        guard recorder.isActive else { return }
        recorder.stop()
        if lock?.locked == true {
            NotificationCenter.default.post(name: .macRecordingStoppedOnLock, object: nil)
        }
    }
}

/// The menu bar item while recording (ML3, ML4): an AppKit status item, so its button reads
/// "Recording, 12 minutes" with VoiceOver and it is there exactly while recording. Its menu: the
/// time, "Call sound isn't being recorded" when so, Pause or Resume (not while the app is locked
/// or handed to a client), and Stop recording. It names no client.
@MainActor final class MacRecordingStatusItem: NSObject, NSMenuDelegate {
    static let shared = MacRecordingStatusItem()
    private let recorder = SessionRecorder.macShared
    private var item: NSStatusItem?
    private var watching: [AnyCancellable] = []
    private weak var lock: AppLock?

    func attach(lock: AppLock) {
        self.lock = lock
        guard watching.isEmpty else { return }
        // objectWillChange comes before the change: the item is updated just after.
        let later = { [weak self] in DispatchQueue.main.async { MainActor.assumeIsolated { self?.update() } } }
        watching = [recorder.objectWillChange.sink { _ in later() }, recorder.clock.objectWillChange.sink { _ in later() }]
        update()
    }

    private var locked: Bool { lock.map { $0.locked || $0.handedOver } ?? false }

    private var timeLabel: String {
        recorder.phase == .notice ? "Starting the recording" : RecordingRules.elapsedLabel(recorder.clock.seconds, paused: recorder.phase == .paused)
    }

    private func update() {
        guard recorder.isActive else {
            if let item { NSStatusBar.system.removeStatusItem(item) }
            item = nil
            return
        }
        let item = self.item ?? {
            let made = NSStatusBar.system.statusItem(withLength: NSStatusItem.variableLength)
            let menu = NSMenu()
            menu.delegate = self
            made.menu = menu
            self.item = made
            return made
        }()
        guard let button = item.button else { return }
        let paused = recorder.phase == .paused
        button.image = NSImage(systemSymbolName: paused ? "pause.circle" : "record.circle", accessibilityDescription: nil)
        button.imagePosition = .imageLeading
        button.title = recorder.phase == .notice ? "" : RecordingRules.clock(recorder.clock.seconds)
        let label = timeLabel + (recorder.callStatusLine.map { ". " + $0 } ?? "")
        button.setAccessibilityLabel(label)
        button.toolTip = label
    }

    func menuNeedsUpdate(_ menu: NSMenu) {
        menu.removeAllItems()
        let time = NSMenuItem(title: timeLabel, action: nil, keyEquivalent: "")
        time.isEnabled = false
        menu.addItem(time)
        if let line = recorder.callStatusLine {
            let status = NSMenuItem(title: line, action: nil, keyEquivalent: "")
            status.isEnabled = false
            menu.addItem(status)
        }
        if !locked && (recorder.phase == .recording || recorder.phase == .paused) {
            let toggle = NSMenuItem(title: recorder.phase == .paused ? "Resume" : "Pause", action: #selector(pauseOrResume), keyEquivalent: "")
            toggle.target = self
            menu.addItem(toggle)
        }
        let stop = NSMenuItem(title: "Stop recording", action: #selector(stopRecording), keyEquivalent: "")
        stop.target = self
        menu.addItem(stop)
    }

    @objc private func pauseOrResume() { MacRecordingControl.pauseOrResume(lock: lock) }

    @objc private func stopRecording() { MacRecordingControl.stop(lock: lock) }
}

extension Notification.Name {
    /// The lock screen's Stop recording was chosen: VoiceOver goes to Unlock (ML2).
    static let macRecordingStoppedOnLock = Notification.Name("macRecordingStoppedOnLock")
}

/// On the lock screen while recording: "Recording, 12 minutes", "Call sound isn't being recorded"
/// when so, and Stop recording. Stopping shows nothing of the client; the recording reaches its
/// note when that note is next opened.
struct MacLockRecordingBar: View {
    @ObservedObject var recorder: SessionRecorder
    @ObservedObject var clock: RecordingClock

    var body: some View {
        if recorder.isActive {
            HStack(spacing: 16) {
                Text(recorder.phase == .notice ? "Starting the recording" : RecordingRules.elapsedLabel(clock.seconds, paused: recorder.phase == .paused))
                if let line = recorder.callStatusLine { Text(line) }
                Button("Stop recording") {
                    recorder.stop()
                    NotificationCenter.default.post(name: .macRecordingStoppedOnLock, object: nil)
                }
            }
            .padding(12)
            .frame(maxWidth: .infinity)
            .background(.bar)
        }
    }
}

/// The Dock menu's Stop recording, and quitting while recording.
@MainActor final class MacAppDelegate: NSObject, NSApplicationDelegate {
    private var powerOff: NSObjectProtocol?

    func applicationDidFinishLaunching(_ notification: Notification) {
        // Shutting down or logging out: the recording is stopped cleanly, with no question.
        powerOff = NSWorkspace.shared.notificationCenter.addObserver(forName: NSWorkspace.willPowerOffNotification, object: nil, queue: .main) { _ in
            MainActor.assumeIsolated { if SessionRecorder.macShared.isActive { SessionRecorder.macShared.stopForQuit() } }
        }
    }

    func applicationDockMenu(_ sender: NSApplication) -> NSMenu? {
        guard SessionRecorder.macShared.isActive else { return nil }
        let menu = NSMenu()
        let item = NSMenuItem(title: "Stop recording", action: #selector(stopRecording), keyEquivalent: "")
        item.target = self
        menu.addItem(item)
        return menu
    }

    @objc private func stopRecording() {
        SessionRecorder.macShared.stop()
    }

    /// The quit came from logging out, restarting or shutting down (the quit event's reason).
    private var systemIsEnding: Bool {
        guard let event = NSAppleEventManager.shared().currentAppleEvent, event.eventID == AEEventID(kAEQuitApplication),
              let reason = event.attributeDescriptor(forKeyword: AEKeyword(kAEQuitReason)) ?? event.paramDescriptor(forKeyword: AEKeyword(kAEQuitReason)) else { return false }
        let code = reason.enumCodeValue != 0 ? reason.enumCodeValue : reason.typeCodeValue
        return [kAEShutDown, kAERestart, kAEReallyLogOut, kAELogOut].map { OSType($0) }.contains(code)
    }

    /// Quitting while recording asks once (ML5): before it starts, that nothing is kept; after,
    /// with its length. Logging out, restarting or shutting down stops it cleanly without asking.
    func applicationShouldTerminate(_ sender: NSApplication) -> NSApplication.TerminateReply {
        let recorder = SessionRecorder.macShared
        guard recorder.isActive else { return .terminateNow }
        if systemIsEnding {
            recorder.stopForQuit()
            return .terminateNow
        }
        let question = RecordingRules.quitQuestion(seconds: recorder.clock.seconds, starting: recorder.phase == .notice)
        let alert = NSAlert()
        alert.messageText = question.title
        alert.informativeText = question.detail
        alert.addButton(withTitle: question.quit)
        alert.addButton(withTitle: "Cancel")
        guard alert.runModal() == .alertFirstButtonReturn else { return .terminateCancel }
        // Linked to its note's draft before the app goes, even with the editor open.
        recorder.stopForQuit()
        return .terminateNow
    }
}
