import SwiftUI

// 4.45.0: Software update in the iPhone and Mac apps: what is installed, what is available and
// what it changes, check, download, install and put the previous files back, from the server's
// own facts (admin_update_status, admin_update).
//
// An install runs to its end on the server whatever happens to this device. So an install or a
// restore is sent ONCE and never again by the app: if no answer comes, the screen asks the
// server how it is going every five seconds, for up to ten minutes; and if the app is closed
// meanwhile, the next time this screen opens it reads the status and says what happened
// (API.adminUpdateStarted: the step, the version, the time and the account's number, the only
// thing about administration kept on the device).

@MainActor final class AdminUpdateModel: ObservableObject {
    @Published private(set) var update: AdminUpdate?
    @Published private(set) var loading = false
    @Published var error: String?
    /// The result of the last step, said once (VoiceOver is put on it).
    @Published private(set) var notice: String?
    @Published private(set) var noticeSerial = 0
    /// The step being sent now: check, download, install or restore.
    @Published private(set) var busy: String?
    /// No answer came (or the app was closed): the server is being asked how it is going.
    @Published private(set) var watching = false
    @Published private(set) var watchingStep = "install"
    /// "There is a backup of the database from today", ticked by the person each time.
    @Published var haveBackup = false
    /// The step being asked about (the question on screen), and then the step that was
    /// confirmed: what is sent comes from it alone (round 1, IC-2).
    @Published var asking: AdminConfirmedStep?
    @Published var proofRequest: AdminProofRequest?
    /// The permission was taken away.
    @Published private(set) var closed = false

    private var proof: AdminProof?
    private var proofAt = Date()
    private var codeWaitingUntil: Date?
    private var proofAnswered = true
    /// Confirmed, waiting for the proof of identity.
    private var pendingStep: AdminConfirmedStep?
    private var poll: Task<Void, Never>?
    private var shown = false
    private var locked = false
    private var dropped = false
    /// Round 2 (IOS2-3): a result that arrived while the app was locked, kept until the unlock.
    private var results = AdminLockedResults()
    /// Raised once the status has been read again after an unlock (round 2, WI2-5).
    @Published private(set) var restored = 0
    /// Counts the errors shown: a status read clears only an error that was there before it began.
    private var errorSerial = 0
    /// Round 2 (IOS2-8): the screen has been left (another section, Back from the menu, a tab).
    private var gone = false

    static let backupLabel = AdminUpdateRules.backupTick + " (required)"

    /// An install or a restore is under way (being sent, or followed after a lost connection).
    var working: Bool { busy == "install" || busy == "restore" || watching }
    var idle: Bool { busy == nil && !watching && !loading && !closed }
    var workingWords: String { (busy ?? watchingStep) == "restore" ? AdminUpdateRules.restoring : AdminUpdateRules.installing }

    private func note(_ p: AdminProof?) {
        guard let p else { return }
        proof = p
        proofAt = Date()
        if p.proved || !p.codeWaiting { codeWaitingUntil = nil }
    }

    /// An error: shown in the summary, which takes VoiceOver. While the app is locked it is kept
    /// instead, and shown and said once after the unlock (IOS2-3).
    private func fail(_ message: String) {
        let text = message.isEmpty ? "The server did not accept it. Nothing was changed." : message
        guard case .failure(let now)? = results.arrived(.failure(text), locked: locked) else { return }
        errorSerial += 1
        showFormError(now, in: &error)
    }

    /// A result that is not an error: shown, and VoiceOver is put on it once. Kept while locked, as an error is.
    private func say(_ message: String) {
        guard case .notice(let now)? = results.arrived(.notice(message), locked: locked) else { return }
        notice = now
        noticeSerial += 1
    }

    /// After the unlock: the result that arrived under the lock, shown and said once.
    /// `readFailure`: the status could not be read again; one message says both.
    private func releaseHeld(readFailure: String? = nil) {
        guard !locked, let kept = results.release(readFailure: readFailure) else { return }
        switch kept {
        case .failure(let text):
            notice = nil
            fail(text)
        case .notice(let text):
            say(text)
        }
    }

    /// What the server answered is not held under the lock.
    private func show(_ u: AdminUpdate?) {
        guard let u else { return }
        if locked { dropped = true } else { update = u }
        // The status was read again while a question was open or a confirmed install waited for
        // the proof: if the server no longer offers that version, it is not sent.
        if let waiting = pendingStep ?? asking, let why = AdminUpdateRules.withdrawn(waiting, now: u) {
            pendingStep = nil
            asking = nil
            proofAnswered = true
            proofRequest = nil
            haveBackup = false
            notice = nil
            fail(why)
        }
    }

    func appeared(_ api: API) async {
        gone = false
        if !shown {
            shown = true
            await load(api)
        } else if update != nil || api.adminUpdateStarted != nil, idle, proofRequest == nil, !locked {
            // Also with no status on screen when this device started something whose end it has
            // not said (the screen was left while the request was out, IOS2-8).
            await load(api)
        }
    }

    /// Reads the status; and when this device started something it has not read the end of,
    /// says how it ended (or keeps asking). `afterUnlock`: the read that follows an unlock,
    /// which then shows and says the result that arrived under the lock (IOS2-3).
    func load(_ api: API, afterUnlock: Bool = false) async {
        guard !loading else { return }
        loading = true
        let errorsBefore = errorSerial
        let answer = await api.admin("admin_update_status")
        loading = false
        // Round 2 (IOS2-16): the screen went away while the status was being read, which ends
        // the request. That is not "no connection": nothing is said, and the next visit reads again.
        if Task.isCancelled, !answer.ok {
            shown = false
            return
        }
        note(answer.proof)
        guard answer.ok, let u = parseAdminUpdate(answer.reply["update"]) else {
            let message = answer.ok ? "The server sent no update status. Update the server, or use the website." : answer.message
            let matters = update == nil || !answer.ok
            if afterUnlock, results.holding {
                releaseHeld(readFailure: matters ? message : nil)
            } else if matters {
                fail(message)
            }
            if answer.status == 403 {
                closed = true
                update = nil
                await api.refreshMe()
            }
            return
        }
        // Only an error that was there before this read began is cleared: one raised while it
        // was under way ("Nothing was sent…", IOS2-9) stays.
        if errorSerial == errorsBefore { error = nil }
        show(u)
        if afterUnlock { releaseHeld() }
        guard busy == nil, !watching else { return }
        if let begun = api.adminUpdateStarted {
            switch AdminUpdateRules.report(begun, u) {
            case .running: watch(api, step: begun.step)
            case .ended(let ok, let message, _): ended(api, ok: ok, message: message)
            }
        } else if u.running {
            watch(api, step: "install")
        }
    }

    private func ended(_ api: API, ok: Bool, message: String) {
        api.clearAdminUpdateStarted()
        if ok {
            error = nil
            say(message + " " + AdminUpdateRules.appsNote)
        } else {
            notice = nil
            fail(message)
        }
        haveBackup = false
        // The server's version is read again (the note about the apps compares it with this app's).
        Task { await api.refreshMe() }
    }

    /// Asks the server how it is going, every five seconds for up to ten minutes. Never sends the step again.
    func watch(_ api: API, step: String) {
        guard poll == nil else { return }
        watching = true
        watchingStep = step
        let since = Date()
        poll = Task { [weak self] in
            while true {
                try? await Task.sleep(nanoseconds: UInt64(AdminUpdateRules.pollEvery * 1_000_000_000))
                guard let self, !Task.isCancelled else { return }
                if !AdminUpdateRules.keepPolling(since: since, now: Date()) {
                    self.stopWatching()
                    self.notice = nil
                    self.fail(AdminUpdateRules.stillUnknown)
                    return
                }
                let answer = await api.admin("admin_update_status")
                // While files are replaced the server may not answer, or answer "maintenance": asked again.
                if answer.status == 401 || answer.status == 403 {
                    self.stopWatching()
                    self.fail(answer.message)
                    return
                }
                guard answer.ok, let u = parseAdminUpdate(answer.reply["update"]) else { continue }
                self.show(u)
                let report = api.adminUpdateStarted.map { AdminUpdateRules.report($0, u) } ?? AdminUpdateRules.reportWithoutMarker(u)
                if case .ended(let ok, let message, _) = report {
                    self.stopWatching()
                    self.ended(api, ok: ok, message: message)
                    return
                }
            }
        }
    }

    private func stopWatching() {
        watching = false
        poll = nil
    }

    /// The screen went away: the server is no longer asked from here (what was started carries
    /// on there, and the marker lets the next visit say how it ended).
    func left() {
        gone = true
        poll?.cancel()
        stopWatching()
    }

    /// Check for a new version, or download and check the newest package: safe to press again.
    func simple(_ api: API, step: String) {
        guard idle else { return }
        busy = step
        error = nil
        notice = nil
        Task {
            let answer = await api.admin("admin_update", body: ["step": step], wait: AdminRules.downloadWait)
            busy = nil
            note(answer.proof)
            show(parseAdminUpdate(answer.reply["update"]))
            if answer.ok {
                say(AdminJSON.str(answer.reply, "message") ?? "Done.")
            } else {
                // A limit says when to try again (retry_after_seconds), once.
                fail(answer.network ? answer.message + " It was not sent again." : AdminRules.withRetry(answer.message, reply: answer.reply))
                if answer.status == 403, !answer.proofRequired {
                    closed = true
                    await api.refreshMe()
                }
            }
        }
    }

    /// Install was pressed: the backup tick is asked for first, then the confirmation.
    func askInstall() {
        guard idle else { return }
        guard haveBackup else {
            showFormError(AdminUpdateRules.backupMissing, in: &error, field: AdminUpdateModel.backupLabel)
            return
        }
        error = nil
        // The question names the package on screen now; that version is what a Yes installs.
        asking = AdminUpdateRules.confirming(install: update, haveBackup: haveBackup)
    }

    /// "Put the previous files back" was pressed: asked first.
    func askRestore() {
        // Round 2 (IOS2-10): only while the server offers it (nothing is running), and the
        // question keeps which cut-off install it is about.
        guard idle, let u = update, u.canRestore, let cut = u.interrupted else { return }
        error = nil
        asking = AdminUpdateRules.confirming(restore: cut)
    }

    /// Install the downloaded package, or put the previous files back: after the confirmation
    /// (`confirmed` is the question that was answered), and the proof of identity.
    func start(_ api: API, confirmed: AdminConfirmedStep) {
        guard idle else {
            // Round 2 (IOS2-9): the question has closed, and nothing can be sent while the
            // status is being read (the reload after an unlock, a refresh): said, not silent.
            if !closed { fail(AdminUpdateRules.notSent(confirmed)) }
            return
        }
        // What was confirmed is no longer what the server shows (as far as this screen knows).
        if let u = update, let why = AdminUpdateRules.withdrawn(confirmed, now: u) {
            notice = nil
            fail(why)
            return
        }
        error = nil
        notice = nil
        if !AdminRules.provedNow(proof, receivedAt: proofAt, now: Date()) || !api.holdsAdminProof {
            askProof(step: confirmed, message: nil)
        } else {
            run(api, step: confirmed, retried: false)
        }
    }

    private func askProof(step: AdminConfirmedStep, message: String?) {
        pendingStep = step
        proofAnswered = false
        let waiting = AdminRules.codeStillWaiting(proof, receivedAt: proofAt, now: Date())
            || (codeWaitingUntil.map { $0.timeIntervalSinceNow > Double(AdminRules.proofMarginSeconds) } ?? false)
        proofRequest = AdminProofRequest(why: AdminRules.proofWhy(serverMessage: message, proof: proof, device: Platform.deviceWord),
                                         proof: proof, startAtCode: waiting)
    }

    func codeAwaited(seconds: Int) {
        codeWaitingUntil = seconds > 0 ? Date().addingTimeInterval(TimeInterval(seconds)) : nil
    }

    func proofEnded(_ end: AdminProofEnd, api: API) {
        guard !proofAnswered else { return }
        proofAnswered = true
        proofRequest = nil
        let step = pendingStep
        pendingStep = nil
        switch end {
        case .proved(let now):
            codeWaitingUntil = nil
            note(now)
            if let step { run(api, step: step, retried: true) }
        case .cancelled:
            say("Nothing was changed.")
        case .refused(let message, let signedOut):
            codeWaitingUntil = nil
            fail(message)
            if signedOut { Task { await api.refreshMe() } }
        }
    }

    func proofSheetClosed(api: API) { proofEnded(.cancelled, api: api) }

    private func run(_ api: API, step confirmed: AdminConfirmedStep, retried: Bool) {
        // Built from what was confirmed, never from the status as it is now.
        let step = confirmed.step
        let body = confirmed.body
        busy = step
        // Noted before it is sent: if the app is closed now, the next visit reads how it ended.
        api.noteAdminUpdateStarted(step: step, version: confirmed.version)
        Task {
            // Sent once. Whatever comes back, the app never sends it a second time by itself.
            let answer = await api.admin("admin_update", body: body, wait: AdminRules.longWait)
            busy = nil
            note(answer.proof)
            // Round 2 (IOS2-8): the screen was left while the one request was out (Go › Back, the
            // sidebar, a tab). Its answer would be told to a screen nobody sees, and the note of
            // what was started would be cleared with it. The note stays instead: the next time
            // the screen opens it reads the status and says how it ended (or that nothing ran).
            if gone { return }
            switch AdminUpdateRules.stepResult(answer) {
            case .done(let message):
                show(parseAdminUpdate(answer.reply["update"]))
                ended(api, ok: true, message: message)
            case .watch:
                // It may well be running. Not sent again: the server is asked how it is going.
                say(AdminUpdateRules.lostConnection)
                watch(api, step: step)
            case .needsProof(let message):
                api.clearAdminUpdateStarted()
                if retried { fail(message + AdminRules.proofAgain) } else { askProof(step: confirmed, message: message) }
            case .alreadyRunning(let message):
                // Another install is already running: this one did nothing. Its progress is followed.
                api.clearAdminUpdateStarted()
                say(message)
                watch(api, step: "install")
            case .signedOut(let message):
                api.clearAdminUpdateStarted()
                fail(message)
            case .failed(let message, let leave):
                // Refused, or it failed and the server said so: nothing more runs.
                api.clearAdminUpdateStarted()
                show(parseAdminUpdate(answer.reply["update"]))
                if leave {
                    closed = true
                    update = nil
                    fail(message)
                    await api.refreshMe()
                } else {
                    await load(api)
                    fail(message)
                }
            }
        }
    }

    /// The app locked or unlocked: the server's answer and the proof status do not stay under
    /// the lock; the status is read again after the unlock.
    func lockChanged(_ nowLocked: Bool, api: API) {
        locked = nowLocked
        if nowLocked {
            proof = nil
            if update != nil {
                update = nil
                dropped = true
            }
        } else if dropped || results.holding || (shown && update == nil && !closed) {
            dropped = false
            let kept = results.holding
            Task {
                // A result that arrived under the lock (IOS2-3) is said once the unlock has put
                // VoiceOver back in the window (said at once, the unlock would cut it off), and
                // after the status has been read again, so that the reload cannot wipe it.
                if kept { try? await Task.sleep(nanoseconds: 700_000_000) }
                await load(api, afterUnlock: true)
                releaseHeld()
                // Round 2 (WI2-5): the rows were taken away under the lock and are built again
                // here; the screen then puts the person back on the row they were on. Not when
                // a kept result or an error has just taken VoiceOver: that comes first.
                if !kept, update != nil, error == nil { restored += 1 }
            }
        }
    }
}

private enum AdminUpdateRow: Hashable { case error, notice }

struct AdminUpdateView: View {
    @EnvironmentObject var api: API
    @EnvironmentObject var lock: AppLock
    @StateObject private var model = AdminUpdateModel()
    @AccessibilityFocusState private var bannerFocused: Bool
    @AccessibilityFocusState private var noticeFocused: Bool
    /// Round 2 (WI2-5): the row VoiceOver is on, the row the keyboard is in and the rows on
    /// screen, to put the person back after a lock (the status is dropped under the lock and
    /// read again after it, so its rows are built again), as a section's screen does.
    @AccessibilityFocusState private var spokenRow: String?
    @FocusState private var keyRow: String?
    @State private var place = AdminPlace()

    private var appVersion: String { Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "" }

    /// Every row this screen can show, from the top (AdminUpdateRows). Rows not shown now are
    /// never on screen, so they do no harm in the list.
    private static let rowOrder: [String] = AdminUpdateRows.order

    /// After an unlock, once the status is shown again: the list is scrolled to the row the
    /// person was on, and the keyboard and VoiceOver are put back on it. Nothing is said:
    /// VoiceOver reads the row it lands on.
    private func putBack(_ proxy: ScrollViewProxy) {
        guard let was = place.takeLocked() else { return }
        guard let row = was.keys ?? was.spoken ?? was.top else { return }
        DispatchQueue.main.async {
            // The backup tick's row carries the id its error is scrolled to (errorField).
            if row == AdminUpdateRows.tick.id {
                proxy.scrollTo(FormFieldID(name: AdminUpdateModel.backupLabel.lowercased()), anchor: .center)
            } else {
                proxy.scrollTo(row, anchor: .center)
            }
        }
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 450_000_000)
            if let keys = was.keys { keyRow = keys }
            if let spoken = was.spoken { spokenRow = spoken }
        }
    }

    var body: some View {
        ScrollViewReader { proxy in
            Form {
                top
                if let u = model.update { facts(u) }
            }
            .environment(\.adminPlacing, AdminPlacing(place: place, spoken: $spokenRow, keys: $keyRow))
            .onValueChange(of: model.restored) { _ in putBack(proxy) }
            .macScrollingForm()
            .modifier(ErrorFocusing(error: model.error, proxy: proxy, bannerID: AdminUpdateRow.error, bannerFocused: $bannerFocused))
            .onValueChange(of: model.noticeSerial) { _ in
                // The result is read once: VoiceOver is put on it.
                let animation: Animation? = A11y.isReduceMotionEnabled ? nil : .default
                DispatchQueue.main.async { withAnimation(animation) { proxy.scrollTo(AdminUpdateRow.notice, anchor: .top) } }
                Task { @MainActor in
                    try? await Task.sleep(nanoseconds: 450_000_000)
                    noticeFocused = true
                }
            }
        }
        .navigationTitle("Software update")
        .navigationBarTitleDisplayMode(.inline)
        .screenRefreshable { if model.idle { await model.load(api) } }
        .task { await model.appeared(api) }
        .onDisappear { model.left() }
        .onValueChange(of: keyRow) { place.keys($0) }
        .onValueChange(of: spokenRow) { place.spoken($0) }
        .onValueChange(of: lock.locked) { locked in
            // Where the person is, noted before the rows go.
            if locked { place.lock(order: Self.rowOrder) }
            model.lockChanged(locked, api: api)
        }
        // While the one install request is on its way, the screen stays: its answer says how it went.
        .navigationBarBackButtonHidden(model.busy == "install" || model.busy == "restore")
        // Said once the question that was just answered has closed: said at once, VoiceOver's
        // move back from the question cut it off (round 1, WI6).
        .onValueChange(of: model.working) { now in if now { announceAfterDismiss(model.workingWords) } }
        // One question for install and restore, made of the step as it was when the button was
        // pressed (AdminConfirmedStep): the version it names is the version a Yes sends, whatever
        // the status says by then (round 1, IC-2). The same titles as before:
        // AdminUpdateRules.installTitle($0.version) and AdminUpdateRules.restoreTitle($0).
        .confirmationDialog(model.asking?.title ?? "",
                            isPresented: Binding(get: { model.asking != nil }, set: { if !$0 { model.asking = nil } }),
                            titleVisibility: .visible, presenting: model.asking) { confirmed in
            Button(confirmed.yes) { model.start(api, confirmed: confirmed) }
            Button("Cancel", role: .cancel) {}
        } message: { confirmed in
            Text(confirmed.text)
        }
        .sheet(item: $model.proofRequest, onDismiss: { model.proofSheetClosed(api: api) }) { request in
            AdminProofSheet(request: request, codeAwaited: { model.codeAwaited(seconds: $0) }) { model.proofEnded($0, api: api) }
        }
    }

    @ViewBuilder private var top: some View {
        if model.error != nil || model.notice != nil || model.working || model.update == nil {
            Section {
                if let error = model.error {
                    ErrorBanner(message: error)
                        .id(AdminUpdateRow.error)
                        .accessibilityFocused($bannerFocused)
                }
                if let notice = model.notice {
                    Text(notice)
                        .font(.callout.weight(.medium))
                        .frame(maxWidth: .infinity, alignment: .leading)
                        .fixedSize(horizontal: false, vertical: true)
                        .id(AdminUpdateRow.notice)
                        .accessibilityFocused($noticeFocused)
                }
                if model.working {
                    HStack(alignment: .firstTextBaseline, spacing: 12) {
                        ProgressView().accessibilityHidden(true)
                        Text(model.workingWords).fixedSize(horizontal: false, vertical: true)
                    }
                    .accessibilityElement(children: .combine)
                }
                if model.update == nil, !model.working {
                    if model.loading || (model.error == nil && !model.closed) {
                        ProgressView("Reading the software update status…")
                    } else if !model.closed {
                        plainButton("Try again") { Task { await model.load(api) } }
                    }
                }
            }
        }
    }

    private func plainButton(_ title: String, bold: Bool = false, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            Text(title).fontWeight(bold ? .semibold : .regular)
                .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
        }
    }

    private func heading(_ title: String) -> some View {
        Text(title).font(.headline).foregroundStyle(.primary).textCase(nil).accessibilityAddTraits(.isHeader)
    }

    /// Release notes: the "**" of bold are not read out; headings, list items and paragraphs are.
    /// Each paragraph is a row with its own id ("<scope>-<position>"), noted for the lock.
    private func notes(_ text: String, scope: String) -> some View {
        KBBlocksView(text: text.replacingOccurrences(of: "**", with: ""), scope: scope)
    }

    @ViewBuilder private func facts(_ u: AdminUpdate) -> some View {
        let checked = u.lastChecked.map { "Last checked for a new version \($0)" } ?? "Not checked for a new version yet"
        Section {
            VStack(alignment: .leading, spacing: 3) {
                Text("Installed version: \(u.installed)").font(.body.weight(.semibold))
                Text(checked).font(.callout)
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            .rowSummary("Installed version: \(u.installed). \(checked)")
            .placed(.installed)
        }
        if !model.working {
            newVersion(u)
            if let package = u.package { downloaded(package, u) }
            if u.upgradeNeeded {
                Section {
                    Text(u.upgradeMessage ?? "The database needs the changes of the installed version.").placed(.upgrade)
                    AdminUpdateLink(title: "Open Database upgrade", section: "upgrade").placed(.upgradeLink)
                } header: { heading("Database upgrade") }
            }
            // Round 2 (IOS2-10): offered only while the server can do it (no install running).
            if let cut = u.interrupted, u.canRestore {
                Section {
                    Text(AdminUpdateRules.restoreText(cut)).placed(.cut)
                    plainButton(AdminUpdateRules.restoreYes) { model.askRestore() }
                        .disabled(!model.idle)
                        .helpInLabel("Asks first.", label: AdminUpdateRules.restoreYes)
                        .placed(.restore)
                } header: { heading("An install was cut off part way") }
            }
            if let job = u.job {
                let lines = [job.message.isEmpty ? "State: \(job.state)" : job.message,
                             job.to.isEmpty ? nil : "From version \(job.from) to version \(job.to)"].compactMap { $0 }
                Section {
                    VStack(alignment: .leading, spacing: 3) {
                        ScopedIndexedForEach("job", lines) { _, line in Text(line).fixedSize(horizontal: false, vertical: true) }
                    }
                    .frame(maxWidth: .infinity, alignment: .leading)
                    .rowSummary(lines.map { $0.hasSuffix(".") ? String($0.dropLast()) : $0 }.joined(separator: ". "))
                    .placed(.job)
                } header: { heading("The last install or restore started from an app") }
            }
            Section {
                Text(AdminUpdateRules.appsNote(appVersion: appVersion, serverVersion: api.serverVersion)).placed(.apps)
            } header: { heading("The apps") }
            Section {
                plainButton("Read the status again") { Task { await model.load(api) } }
                    .disabled(!model.idle)
                    .placed(.again)
            }
        }
    }

    @ViewBuilder private func newVersion(_ u: AdminUpdate) -> some View {
        Section {
            Group {
                if let available = u.available {
                    Text("Version \(available) is available.")
                } else {
                    Text("No newer version is known.")
                }
            }
            .placed(.newVersion)
            if u.source == "off" { Text(AdminUpdateRules.checkingOff).placed(.checkingOff) }
            plainButton(model.busy == "check" ? "Checking…" : "Check for a new version") { model.simple(api, step: "check") }
                .disabled(!model.idle)
                .accessibilityLabel("Check for a new version")
                .accessibilityValue(model.busy == "check" ? "Working" : "")
                .placed(.check)
            if !u.oneButton {
                Text(AdminUpdateRules.oneButtonOff).placed(.oneButtonOff)
                AdminUpdateLink(title: "Open Settings", section: "settings").placed(.settings)
            } else if let available = u.available, u.package?.version != available {
                plainButton(model.busy == "download" ? "Downloading and checking… this can take a minute" : "Download and check version \(available)") {
                    model.simple(api, step: "download")
                }
                .disabled(!model.idle)
                .accessibilityLabel("Download and check version \(available)")
                .accessibilityValue(model.busy == "download" ? "Working: this can take a minute" : "")
                .placed(.download)
            }
        } header: { heading("New version") }
        if let available = u.available, !u.availableNotes.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
            Section { notes(u.availableNotes, scope: AdminUpdateRows.offeredNotes) } header: { heading("What version \(available) changes") }
        }
    }

    @ViewBuilder private func downloaded(_ package: AdminPackage, _ u: AdminUpdate) -> some View {
        Section {
            if !package.summary.isEmpty { Text(package.summary).placed(.packageSummary) }
            if !package.kept.isEmpty { Text("Kept as they are: " + package.kept.joined(separator: ", ") + ".").placed(.packageKept) }
            if !package.canInstall || !package.problems.isEmpty {
                Text("Version \(package.version) cannot be installed. " + package.problems.joined(separator: " "))
                    .font(.body.weight(.semibold))
                    .foregroundStyle(Color.alertRed)
                    .placed(.packageProblems)
            }
        } header: { heading("Version \(package.version) is downloaded") }
        let ownNotes = package.notes.trimmingCharacters(in: .whitespacesAndNewlines)
        if !ownNotes.isEmpty, ownNotes != u.availableNotes.trimmingCharacters(in: .whitespacesAndNewlines) {
            Section { notes(package.notes, scope: AdminUpdateRows.packageNotes) } header: { heading("What version \(package.version) changes") }
        }
        if package.canInstall, package.problems.isEmpty, u.oneButton {
            Section {
                // A backup that is not from today is said plainly before the tick.
                Group {
                    if u.backupFresh {
                        Text(u.backupMessage)
                    } else {
                        Text(u.backupMessage.isEmpty ? AdminUpdateRules.noBackupFound : u.backupMessage)
                            .font(.body.weight(.semibold))
                            .foregroundStyle(Color.alertRed)
                    }
                }
                .placed(.backup)
                // Its place is noted; its id in the list stays the one its error is scrolled to.
                Toggle(AdminUpdateModel.backupLabel, isOn: $model.haveBackup)
                    .errorField(AdminUpdateModel.backupLabel, spokenLabel: AdminUpdateModel.backupLabel)
                    .adminPlaced(AdminUpdateRows.tick.id)
                plainButton(AdminUpdateRules.installYes(package.version), bold: true) { model.askInstall() }
                    .disabled(!model.idle)
                    .helpInLabel("Asks first, then asks you to confirm it is you.", label: AdminUpdateRules.installYes(package.version))
                    .placed(.install)
            } header: { heading("Install version \(package.version)") }
        }
    }
}

/// The rows of Software update that keep the person's place across the lock (round 2, WI2-5),
/// from the top of the screen down. Foundation only: the tests compile it alone.
enum AdminUpdateRows: String, CaseIterable {
    case installed, newVersion, checkingOff, check, oneButtonOff, settings, download
    case packageSummary, packageKept, packageProblems, backup, tick, install
    case upgrade, upgradeLink, cut, restore, job, apps, again

    /// The scopes of the two release-note texts: each paragraph's row is "<scope>-<position>".
    static let offeredNotes = "update-offered-notes"
    static let packageNotes = "update-package-notes"
    /// More paragraphs than any release's notes have.
    static let mostParagraphs = 400

    var id: String { "update-" + rawValue }

    /// Every row id, in the order the screen draws them.
    static var order: [String] {
        var ids: [String] = []
        for row in allCases {
            ids.append(row.id)
            if row == .download { ids += (0..<mostParagraphs).map { "\(offeredNotes)-\($0)" } }
            if row == .packageProblems { ids += (0..<mostParagraphs).map { "\(packageNotes)-\($0)" } }
        }
        return ids
    }
}

private extension View {
    /// A row of Software update: its id in the list (scrolled to after an unlock) and its place noted.
    func placed(_ row: AdminUpdateRows) -> some View { id(row.id).adminPlaced(row.id) }
}

/// A link from Software update to another administration section (Settings, Database upgrade).
private struct AdminUpdateLink: View {
    let title: String
    let section: String
    /// 4.49.0: Software update was reached through a website page, in a stack that is not
    /// Administration's own: on the Mac the link opens through the route every stack has.
    @Environment(\.adminViaPages) private var viaPages
    var body: some View {
        let route = AdminRoute.section(id: section, query: [:], anchor: nil)
        #if os(macOS)
        if viaPages {
            OpenButton(value: WebsiteRoute(route: route)) { Text(title).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading) }
        } else {
            OpenButton(value: route) { Text(title).frame(maxWidth: .infinity, minHeight: 44, alignment: .leading) }
        }
        #else
        NavigationLink { AdminRouteScreen(route: route).environment(\.adminViaPages, viaPages) } label: { Text(title) }
        #endif
    }
}
