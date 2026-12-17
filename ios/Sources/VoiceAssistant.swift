import SwiftUI
import Speech
import AVFoundation
import Combine
#if os(macOS)
import AppKit
#else
import AudioToolbox
#endif

/// Native voice assistant: speech recognition (SFSpeechRecognizer — on this device whenever
/// the recognizer supports it, otherwise through Apple's servers) + spoken replies
/// (AVSpeechSynthesizer), driving the shared server interpreter
/// (api.php?action=voice_command → inc/voice.php, same logic as the website).
/// Hands-free: in conversation mode it re-listens after each spoken reply, and
/// after a confirmation question it listens for "yes"/"no". Every answer can also be given
/// with the on-screen buttons or typed, and a confirmation never runs out: it waits until it
/// is answered or cancelled.
@MainActor
final class SpeechController: NSObject, ObservableObject {
    enum Phase: Equatable { case idle, listening, thinking, speaking, confirming }
    enum ConfirmAnswer: Equatable { case yes, no, unclear }

    @Published var phase: Phase = .idle {
        didSet {
            guard phase != oldValue else { return }
            // The only spoken cue is "Working", posted once the microphone has closed.
            // Listening is cued with a haptic once the engine has started (see startListening):
            // a VoiceOver announcement there is played into the open microphone, and
            // "…yes or no" would answer the confirmation by itself.
            if phase == .thinking {
                A11y.announce("Working")
                if A11y.isVoiceOverRunning { workingCueAt = Date() }
            }
            // Hands-free means nobody touches the screen, and the microphone and the voice do
            // not reset Auto-Lock: keep the phone awake while listening, thinking or speaking
            // (locking sends the app to the background, which stops everything), and hand
            // Auto-Lock back as soon as the assistant is idle.
            #if os(iOS)
            UIApplication.shared.isIdleTimerDisabled = phase != .idle
            #endif
            // While it is not idle, a watch stops it once nobody has tapped for a while.
            if phase == .idle {
                unattendedWatch?.invalidate()
                unattendedWatch = nil
            } else if unattendedWatch == nil {
                unattendedWatch = Timer.scheduledTimer(withTimeInterval: 15, repeats: true) { [weak self] _ in
                    Task { @MainActor in self?.stopIfUnattended() }
                }
            }
        }
    }
    @Published var partial = ""                 // live transcript while listening
    @Published var log: [VoiceTurn] = []        // conversation history shown on screen
    @Published var conversation = false         // hands-free loop
    @Published var errorText: String?
    @Published var authDenied = false
    /// What was refused is speech recognition, not the microphone (the Mac's Open System
    /// Settings button goes to that list).
    private(set) var speechDenied = false
    /// Set when a reply wants the app to open a client record (user taps to go).
    @Published var openClientId: Int?
    @Published var openClientName: String?
    @Published var searchQuery: String?
    /// Set when a reply wants to open a section the app has a screen for (user taps to go).
    @Published var openSection: VoiceSection?
    /// The client (and track) on the screen the assistant was opened from, so "her latest
    /// note" means that client. Sent with every request and told to the interpreter as the
    /// first turn of the conversation.
    private(set) var context: VoiceContext?
    /// A write is waiting for yes or no (the Accept / Decline buttons are shown).
    @Published private(set) var awaitingAnswer = false
    /// The waiting write is the retry of one whose reply was lost.
    @Published private(set) var answerIsRetry = false

    /// Settings (shown under Listening options). Seconds of silence after speech before what was
    /// heard is sent; 0 = only when the microphone button is tapped.
    nonisolated static let pauseKey = "voicePauseSeconds"
    /// With VoiceOver on, replies go through VoiceOver (so they also reach a braille display)
    /// instead of the assistant's own voice.
    nonisolated static let viaVoiceOverKey = "voiceRepliesViaVoiceOver"
    /// The microphone opens by itself when the assistant's screen opens (on unless turned off).
    nonisolated static let autoListenKey = "voiceAutoListen"
    /// 4.45.0 (IP13): on the iPhone, a short sound when the microphone opens, as well as the
    /// haptic. Off unless the person turns it on (Listening options).
    nonisolated static let listenToneKey = "voiceListenTone"
    private var pauseSeconds: Double {
        (UserDefaults.standard.object(forKey: Self.pauseKey) as? Double) ?? 1.8
    }
    private var repliesViaVoiceOver: Bool {
        A11y.isVoiceOverRunning && ((UserDefaults.standard.object(forKey: Self.viaVoiceOverKey) as? Bool) ?? true)
    }

    /// A write the server asked us to confirm, and how many unclear answers it has had.
    private struct PendingConfirm {
        let op: String
        let params: [String: Any]
        /// Sent with a retry-safe write (log_hours, complete_session) on every try of this
        /// confirmation, so a retry after a lost reply is recognised by the server instead of
        /// logging the hours twice.
        var idem = UUID().uuidString.lowercased()
        var unclearAnswers = 0
        /// The offer to retry a write whose outcome is unknown (it may already be saved).
        var isRetry = false
    }

    /// What is said when a pending confirmation is dropped. After a lost reply the write may
    /// already have been saved, so "nothing was saved" would not be true.
    private func droppedText(_ confirm: PendingConfirm?) -> String {
        confirm?.isRetry == true
            ? "Not retried. It may already have been saved, so check before trying again."
            : "Cancelled. Nothing was saved."
    }

    private let recognizer = SFSpeechRecognizer(locale: Locale(identifier: "en-US"))
    // A fresh engine per listen: its input format is read after the session's category and
    // route are final, so a stale cached format can't be handed to installTap.
    private var audioEngine: AVAudioEngine?
    private var tapInstalled = false
    private var request: SFSpeechAudioBufferRecognitionRequest?
    private var task: SFSpeechRecognitionTask?
    private let synth = AVSpeechSynthesizer()
    private var speaking: ObjectIdentifier?     // the utterance whose end drives the next step
    private var silenceTimer: Timer?
    /// The phone is kept awake while the assistant is busy (see phase), and nothing else ends a
    /// listen in "Until I tap the microphone", nor the hands-free loop while people talk nearby.
    /// So it stops once this long has passed since the last tap, typed request or answer button,
    /// and an unattended phone can sleep and the app lock engage.
    private static let unattendedLimit: TimeInterval = 180
    private var lastTouchAt = Date()
    private var unattendedWatch: Timer?
    private var heardSpeech = false
    private var pendingConfirm: PendingConfirm? {
        didSet {
            if awaitingAnswer != (pendingConfirm != nil) { awaitingAnswer = pendingConfirm != nil }
            if answerIsRetry != (pendingConfirm?.isRetry == true) { answerIsRetry = pendingConfirm?.isRetry == true }
        }
    }
    /// The last request or answer was typed or tapped: the microphone is not opened by itself
    /// for what follows (a confirmation waits for the buttons, typing or a tap of the microphone).
    private var typedTurn = false
    /// A reply being read by VoiceOver (repliesViaVoiceOver): its text, and a token that the
    /// end of the announcement (or the fallback timer) must still match to move on.
    private var announcing: UUID?
    private var announcedText = ""
    private var announceWatch: AnyCancellable?
    /// A confirmed write whose reply was lost (it may have been saved). Kept until a definite
    /// answer, so the same write said again goes out with the same key.
    private var uncertainWrite: PendingConfirm?
    private var endLoopAfterSpeaking = false
    private var workingCueAt: Date?
    private var interruptionWatch: AnyCancellable?
    private var routeWatch: AnyCancellable?
    #if os(iOS)
    private let listenCue = UIImpactFeedbackGenerator(style: .medium)
    private let confirmCue = UINotificationFeedbackGenerator()
    #endif
    private weak var api: API?

    /// Bumped whenever a listen ends or everything is cancelled. Recognition callbacks, the
    /// silence timer and network replies carry the value they started with and are dropped
    /// when it no longer matches, so nothing from a finished or cancelled cycle can act.
    private var generation = 0

    // History sent to the server for context (role/text), capped server-side.
    private var history: [[String: String]] = []

    override init() {
        super.init()
        synth.delegate = self
        #if os(iOS)
        // A phone call, Siri or an alarm takes the audio session: stop cleanly instead of
        // leaving the phase stuck on "speaking" or a dead microphone "listening".
        interruptionWatch = NotificationCenter.default
            .publisher(for: AVAudioSession.interruptionNotification)
            .sink { [weak self] note in
                guard let raw = note.userInfo?[AVAudioSessionInterruptionTypeKey] as? UInt,
                      AVAudioSession.InterruptionType(rawValue: raw) == .began else { return }
                Task { @MainActor in
                    guard let self, self.phase != .idle else { return }
                    self.cancelAll()
                }
            }
        // Headphones unplugged or earbuds dropped: iOS moves the audio to the phone's speaker,
        // where a note being read aloud would be heard by everyone nearby. Stop instead.
        routeWatch = NotificationCenter.default
            .publisher(for: AVAudioSession.routeChangeNotification)
            .sink { [weak self] note in
                guard let raw = note.userInfo?[AVAudioSessionRouteChangeReasonKey] as? UInt,
                      AVAudioSession.RouteChangeReason(rawValue: raw) == .oldDeviceUnavailable else { return }
                Task { @MainActor in
                    guard let self, self.phase != .idle else { return }
                    let outputs = AVAudioSession.sharedInstance().currentRoute.outputs
                    guard outputs.contains(where: { $0.portType == .builtInSpeaker || $0.portType == .builtInReceiver }) else { return }
                    // One notice: the headphones, and a confirmation that was waiting.
                    let dropped = self.pendingConfirm
                    self.pendingConfirm = nil
                    self.cancelAll()
                    self.noteAside("Stopped because the headphones disconnected." + (dropped != nil ? " " + self.droppedText(dropped) : ""))
                }
            }
        // A reply read by VoiceOver has finished: only then does the microphone open again.
        announceWatch = NotificationCenter.default
            .publisher(for: UIAccessibility.announcementDidFinishNotification)
            .sink { [weak self] note in
                let said = note.userInfo?[UIAccessibility.announcementStringValueUserInfoKey] as? String
                Task { @MainActor in
                    guard let self, let id = self.announcing, said == nil || said == self.announcedText else { return }
                    self.announcementEnded(id, timedOut: (note.userInfo?[UIAccessibility.announcementWasSuccessfulUserInfoKey] as? Bool) != true)
                }
            }
        #endif
    }

    func attach(_ api: API, context: VoiceContext? = nil) {
        self.api = api
        guard let context, self.context == nil else { return }
        self.context = context
        // Said once, as the person's own first words, so the interpreter resolves "her",
        // "this client" and "this track" to what is on screen.
        remember(role: "user", text: context.spoken)
    }

    // MARK: - Permissions

    func requestAccess() async -> Bool {
        let status = await withCheckedContinuation { (c: CheckedContinuation<SFSpeechRecognizerAuthorizationStatus, Never>) in
            SFSpeechRecognizer.requestAuthorization { c.resume(returning: $0) }
        }
        if status != .authorized {
            authDenied = true
            speechDenied = true
            // 4.45.0: where the switch is on a Mac.
            setError(Platform.isMac
                     ? "Speech Recognition is off for this app. Turn it on in System Settings › Privacy & Security › Speech Recognition, then try again. You can type your request instead."
                     : "Speech Recognition is off. Turn it on in Settings › \(appDisplayName) › Speech Recognition, then try again.")
            return false
        }
        speechDenied = false
        #if os(iOS)
        let micOK = await withCheckedContinuation { (c: CheckedContinuation<Bool, Never>) in
            AVAudioSession.sharedInstance().requestRecordPermission { ok in c.resume(returning: ok) }
        }
        #else
        let micOK = await AVCaptureDevice.requestAccess(for: .audio)
        #endif
        if !micOK {
            authDenied = true
            setError(Platform.isMac
                     ? "Microphone access is off for this app. Turn it on in System Settings › Privacy & Security › Microphone, then try again. You can type your request instead."
                     : "Microphone access is off. Turn it on in Settings › \(appDisplayName) › Microphone, then try again.")
            return false
        }
        authDenied = false
        if !(recognizer?.isAvailable ?? false) {
            setError("Speech recognition isn't available right now — it may need a network connection. Try again in a moment.")
            return false
        }
        // An earlier problem's banner stays until the microphone has actually opened
        // (startListening): cleared here, a repeat of the same failure would be silent.
        return true
    }

    /// One banner for every problem. ErrorBanner speaks when it appears or its text changes;
    /// tapping again into the same problem would be silent, so that repeat is announced here.
    private func setError(_ message: String) {
        if errorText == message { A11y.announce(message) }
        errorText = message
    }

    // MARK: - Listening

    /// The big button: start, finish, or — while a reply is being spoken — cut it short and listen.
    func micTapped() async {
        typedTurn = false
        lastTouchAt = Date()
        switch phase {
        case .listening, .confirming:
            finishListening(submit: true)
        case .speaking:
            startListening()            // stops the speech first; a pending yes/no stays pending
        case .thinking:
            break
        case .idle:
            let gen = generation
            // Ask for permission (if needed), then start — unless something cancelled meanwhile.
            guard await requestAccess(), gen == generation, phase == .idle else { return }
            startListening()
        }
    }

    func startListening() {
        // .speaking is allowed for the hands-free re-listen (started from the synthesizer's
        // didFinish, also after a confirmation question) and for interrupting a reply.
        guard phase == .idle || phase == .speaking || phase == .confirming else { return }
        // A session is being recorded: the assistant's microphone would take the recording's sound
        // device over (on the iPhone it can end the recording), and record what is said to it.
        guard SessionRecorder.current == nil else {
            failToListen("A session is being recorded, so the assistant isn't listening. Stop the recording, then try again.")
            return
        }
        stopSpeaking()
        stopAudio()
        let gen = generation
        partial = ""; heardSpeech = false
        // A new listen supersedes whatever the reply it interrupted meant to do afterwards
        // (an interrupted "Cancelled" reply used to end the hands-free loop one turn later).
        endLoopAfterSpeaking = false
        guard let recognizer, recognizer.isAvailable else {
            failToListen("Speech recognition isn't available right now — it may need a network connection. Try again in a moment.")
            return
        }
        do {
            #if os(iOS)
            let session = AVAudioSession.sharedInstance()
            try session.setCategory(.playAndRecord, mode: .spokenAudio,
                                    options: [.duckOthers, .defaultToSpeaker, .allowBluetoothHFP])
            try? session.setAllowHapticsAndSystemSoundsDuringRecording(true)
            try session.setActive(true)
            #endif

            let req = SFSpeechAudioBufferRecognitionRequest()
            req.shouldReportPartialResults = true
            req.addsPunctuation = true
            // Keep the audio (client names included) on the phone whenever the recognizer can.
            if recognizer.supportsOnDeviceRecognition { req.requiresOnDeviceRecognition = true }

            let engine = AVAudioEngine()
            audioEngine = engine
            let input = engine.inputNode
            let format = input.outputFormat(forBus: 0)
            // A 0-channel / 0-rate input means there's no usable microphone
            // (common on the Simulator) — recognition would capture nothing.
            if format.channelCount == 0 || format.sampleRate == 0 {
                failToListen("No microphone input is available right now.")
                return
            }
            // Capture the request directly so the audio thread never reaches
            // through the main-actor-isolated property.
            input.installTap(onBus: 0, bufferSize: 1024, format: format) { [req] buffer, _ in
                req.append(buffer)
            }
            tapInstalled = true
            engine.prepare()
            try engine.start()
            request = req
            // The microphone is open: only now is an earlier problem's banner cleared and the
            // turn-taking cue played — a haptic, never speech (VoiceOver's voice would be heard
            // by the recognizer). A failure above leaves the banner, so a repeat is announced,
            // and never follows a "listening" cue.
            errorText = nil
            #if os(iOS)
            if pendingConfirm != nil { confirmCue.notificationOccurred(.warning) } else { listenCue.impactOccurred() }
            // 4.45.0 (IP13): the haptic cannot be felt with the phone on a desk, and a braille
            // user got nothing: when chosen in Listening options, a short system sound too
            // (the system's begin-recording sound, or its confirm sound for a yes/no question).
            // Never speech, which the recognizer would hear as the person's words.
            if UserDefaults.standard.bool(forKey: Self.listenToneKey) {
                AudioServicesPlaySystemSound(pendingConfirm != nil ? 1111 : 1113)
            }
            #else
            // 4.44.0: a Mac has no haptics: a short system sound instead (never speech).
            NSSound(named: pendingConfirm != nil ? "Pop" : "Tink")?.play()
            #endif
            // "Listening for your answer" after a confirmation question; otherwise a normal listen.
            phase = pendingConfirm != nil ? .confirming : .listening

            task = recognizer.recognitionTask(with: req) { [weak self] result, error in
                let text = result?.bestTranscription.formattedString
                let isFinal = result?.isFinal ?? false
                let failed = error != nil
                Task { @MainActor in
                    // Callbacks keep arriving after a listen is stopped or cancelled (the
                    // cancellation itself reports an error): only the live listen may act.
                    guard let self, gen == self.generation else { return }
                    if let text {
                        self.partial = text
                        if !text.isEmpty { self.heardSpeech = true }
                        self.resetSilenceTimer(gen)
                        if isFinal { self.finishListening(submit: true); return }
                    }
                    if failed {
                        if self.partial.isEmpty {
                            self.endedWithNothing(Platform.pointerWords("I couldn't make that out. Tap the microphone to try again."))
                        } else {
                            self.finishListening(submit: true)
                        }
                    }
                }
            }
            resetSilenceTimer(gen)
        } catch {
            failToListen("Couldn't start the microphone: \(error.localizedDescription)")
        }
    }

    /// The microphone could not be opened. A confirmation waiting on it is dropped, not left armed.
    private func failToListen(_ message: String) {
        stopAudio()
        var text = message
        if pendingConfirm != nil {
            // The confirmation keeps waiting: the buttons or typing can still answer it.
            text += " Nothing is saved yet. Choose Accept and save, or Decline."
        }
        endLoopAfterSpeaking = false
        phase = .idle
        setError(text)
        releaseAudioSession()
    }

    /// End-of-speech detection. Gives a long window to START talking, then a trailing-silence
    /// cutoff once speech has begun, of the length chosen under Listening options (1.8 seconds
    /// unless changed). "Until I tap" sets no timer: the listen ends with the microphone button.
    private func resetSilenceTimer(_ gen: Int) {
        silenceTimer?.invalidate()
        silenceTimer = nil
        let pause = pauseSeconds
        guard pause > 0 else { return }
        let interval: TimeInterval = heardSpeech ? pause : max(7.0, pause * 3)
        silenceTimer = Timer.scheduledTimer(withTimeInterval: interval, repeats: false) { [weak self] _ in
            Task { @MainActor in
                guard let self, gen == self.generation else { return }
                if self.heardSpeech {
                    self.finishListening(submit: true)
                } else {
                    // Listened the full window and heard nothing audible.
                    self.endedWithNothing(Platform.pointerWords("I didn't hear anything. Tap the microphone and speak after the tap. If this keeps happening, check that Microphone is on in \(Platform.isMac ? "System Settings › Privacy & Security" : "Settings › \(appDisplayName)")."))
                }
            }
        }
    }

    /// A listen ended with nothing to act on. The hands-free loop stops here; a confirmation
    /// that was waiting for an answer keeps waiting for the buttons (never against a clock).
    private func endedWithNothing(_ message: String) {
        stopAudio()
        partial = ""
        if pendingConfirm != nil {
            waitForAnswer(because: "I didn't hear an answer.")
        } else {
            phase = .idle
            setError(message)
            releaseAudioSession()
        }
    }

    private func stopAudio() {
        generation += 1     // whatever is still in flight from this listen is now stale
        silenceTimer?.invalidate(); silenceTimer = nil
        if let engine = audioEngine {
            if tapInstalled { engine.inputNode.removeTap(onBus: 0) }
            if engine.isRunning { engine.stop() }
        }
        tapInstalled = false
        audioEngine = nil
        request?.endAudio(); task?.cancel()
        request = nil; task = nil
    }

    private func stopSpeaking() {
        speaking = nil      // its didFinish / didCancel must not drive anything
        announcing = nil    // nor the end of a reply VoiceOver is reading
        if synth.isSpeaking { synth.stopSpeaking(at: .immediate) }
    }

    private func announcementEnded(_ id: UUID, timedOut: Bool = false) {
        guard announcing == id else { return }
        announcing = nil
        #if os(macOS)
        // 4.45.0, the Mac: macOS VoiceOver never says when it has finished an announcement, so
        // the end here is always the estimated wait (speakOut), as in the Android app. A
        // confirmation question read by VoiceOver waits for the buttons (an open microphone
        // would hear VoiceOver); the question itself has said how to answer (respond), so
        // nothing more is announced. A reply too long for the estimate ends the hands-free
        // loop instead of opening the microphone over VoiceOver.
        if pendingConfirm != nil || timedOut {
            if phase == .speaking {
                endLoopAfterSpeaking = false
                phase = .idle
                releaseAudioSession()
            }
            return
        }
        if phase == .speaking { afterSpeaking() }
        #else
        // Only the fallback timer ended it: VoiceOver may still be reading the question (slow
        // rate, or queued behind other speech), and an open microphone would hear its own
        // "Say yes to save" as the answer. A pending confirmation waits for the buttons instead.
        // Say how to answer, since the question VoiceOver just read asks for a spoken yes.
        if repliesViaVoiceOver && pendingConfirm != nil && phase == .speaking && !timedOut {
            waitForAnswer(because: "Waiting for your answer.")
            return
        }
        if timedOut { endLoopAfterSpeaking = true }
        if phase == .speaking { afterSpeaking() }
        #endif
    }

    /// Ends the current listen. Synchronous on purpose: the phase has left listening by the
    /// time this returns, so a second tap or a late callback cannot run it twice.
    func finishListening(submit: Bool) {
        guard phase == .listening || phase == .confirming else { return }
        let text = partial.trimmingCharacters(in: .whitespacesAndNewlines)
        stopAudio()
        partial = ""
        if submit, !text.isEmpty {
            handle(text)
        } else if pendingConfirm != nil {
            waitForAnswer(because: "I didn't hear an answer.")
        } else {
            phase = .idle
            releaseAudioSession()
        }
    }

    /// The microphone closed with a confirmation still unanswered: it stays waiting, the
    /// microphone stays closed, and the person is told how to answer (the mic is closed, so
    /// VoiceOver can say it).
    private func waitForAnswer(because reason: String) {
        stopAudio()
        partial = ""
        endLoopAfterSpeaking = false
        phase = .idle
        noteAside(Platform.pointerWords("\(reason) Nothing is saved yet. Choose Accept and save, or Decline, or tap the microphone to answer by voice."))
        releaseAudioSession()
    }

    /// The Accept and save / Decline buttons: the same as saying yes or no.
    func answerConfirm(_ accept: Bool) {
        guard pendingConfirm != nil, phase != .thinking else { return }
        lastTouchAt = Date()
        stopAudio()
        stopSpeaking()
        partial = ""
        endLoopAfterSpeaking = false
        typedTurn = true
        errorText = nil
        handle(accept ? "Yes" : "No")
    }

    /// A typed request (or a typed yes / no to a waiting confirmation), handled as if said.
    func submitTyped(_ raw: String) {
        let text = raw.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !text.isEmpty, phase != .thinking else { return }
        lastTouchAt = Date()
        stopAudio()
        stopSpeaking()
        partial = ""
        endLoopAfterSpeaking = false
        typedTurn = true
        errorText = nil
        handle(text)
    }

    /// The watch set up in `phase`: the assistant has gone on with nobody touching the phone for
    /// `unattendedLimit`. A reply being read out is let finish (a long note can take minutes);
    /// the next check after it stops the loop.
    private func stopIfUnattended() {
        guard phase != .idle, phase != .speaking,
              Date().timeIntervalSince(lastTouchAt) >= Self.unattendedLimit else { return }
        // One notice: the stop, and a confirmation that was waiting.
        let dropped = pendingConfirm
        pendingConfirm = nil
        cancelAll()
        noteAside(Platform.pointerWords(Platform.onDevice("Stopped after 3 minutes without a tap, so the phone can lock.")
                  + (dropped != nil ? " " + droppedText(dropped) : "")
                  + " Tap the microphone to carry on."))
    }

    /// The Stop button while a reply is read out. A confirmation being asked keeps waiting for
    /// an answer; anything else stops as Done does.
    func stopTapped() {
        guard pendingConfirm != nil else { cancelAll(); return }
        conversation = false
        stopAudio()
        stopSpeaking()
        partial = ""
        endLoopAfterSpeaking = false
        phase = .idle
        releaseAudioSession()
    }

    /// Stop, Done, leaving the screen, the app going to the background, an audio interruption.
    func cancelAll() {
        conversation = false
        stopAudio()         // also makes any late recognition callback or network reply stale
        partial = ""
        stopSpeaking()
        endLoopAfterSpeaking = false
        let dropped = pendingConfirm
        pendingConfirm = nil
        phase = .idle
        if dropped != nil {
            // The microphone is closed, so VoiceOver can say this safely.
            noteAside(droppedText(dropped))
        }
        releaseAudioSession()
    }

    /// Hands the audio session back (other apps' audio un-ducks) once the assistant is idle —
    /// a beat later, because the session is still busy just after the engine or voice stops.
    private func releaseAudioSession() {
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 400_000_000)
            guard self.phase == .idle else { return }
            #if os(iOS)
            // A recording's own audio session is never ended from here.
            guard SessionRecorder.current == nil else { return }
            try? AVAudioSession.sharedInstance().setActive(false, options: .notifyOthersOnDeactivation)
            #endif
        }
    }

    /// Something the person must know that is not part of the spoken turn-taking: shown in the
    /// transcript and announced by VoiceOver (only ever called with the microphone closed).
    private func noteAside(_ text: String) {
        log.append(VoiceTurn(role: .assistant, text: text))
        A11y.announce(text)
    }

    // MARK: - Confirmation answers

    /// Reads a spoken answer to "shall I save this?". Whole words only, negatives first: any
    /// "no"-word cancels whatever else was said ("no, don't save it", "that's not correct").
    /// A yes only counts in a short answer (four words or fewer) made only of yes-words and
    /// the few words said around them ("yes please", "okay, go ahead", "that's correct").
    /// Everything else is unclear, so the question is asked again.
    nonisolated static func confirmAnswer(_ utterance: String) -> ConfirmAnswer {
        let lowered = utterance.lowercased().replacingOccurrences(of: "’", with: "'")
        let tokens = lowered.split(whereSeparator: { !($0.isLetter || $0.isNumber || $0 == "'") }).map(String.init)
        let words = tokens.map { $0.replacingOccurrences(of: "'", with: "") }.filter { !$0.isEmpty }
        guard !words.isEmpty else { return .unclear }

        let negatives: Set<String> = ["no", "nope", "not", "dont", "cancel", "stop", "never", "nevermind", "wrong", "incorrect"]
        // "don't", "isn't", "can't", "wasn't" …: every "-n't" is a negative ("do not" is caught by "not").
        if tokens.contains(where: { $0.hasSuffix("n't") }) || words.contains(where: negatives.contains) { return .no }

        // The recognizer adds punctuation: "Is it okay?" is a question, not an answer.
        guard words.count <= 4, !utterance.contains("?") else { return .unclear }
        // Every word must be on this list. A correction said with a yes ("OK, make it three",
        // "yes, Tuesday instead", "correct the time"), a number, a hedge or a question ("wait,
        // which one?", "sure, what's that for?") is never taken as a yes (as on the web). Nor is
        // speech the microphone picks up from VoiceOver: "say yes to save" (the end of our own
        // question heard back) or an earlier row read as "You said: Yes".
        let affirmatives: Set<String> = ["yes", "yeah", "yep", "ok", "okay", "sure", "confirm", "correct"]
        let around: Set<String> = ["please", "thanks", "thank", "you", "go", "ahead", "do", "it", "save",
                                   "that", "thats", "is", "right", "fine", "i", "im"]
        guard words.allSatisfy({ affirmatives.contains($0) || around.contains($0) }) else { return .unclear }
        if words.contains(where: affirmatives.contains) { return .yes }
        let phrases = [["go", "ahead"], ["do", "it"], ["save", "it"]]
        for i in words.indices.dropLast() where phrases.contains([words[i], words[i + 1]]) { return .yes }
        return .unclear
    }

    // MARK: - Command handling

    private func handle(_ text: String) {
        log.append(VoiceTurn(role: .user, text: text))

        // Waiting on a yes/no to a confirmation: resolve it here, and never by guessing.
        if var confirm = pendingConfirm {
            switch Self.confirmAnswer(text) {
            case .yes:
                pendingConfirm = nil
                startExecute(confirm)
            case .no:
                pendingConfirm = nil
                respond(action: "answer", speak: confirm.isRetry
                        ? "Okay, not retried. It may already have been saved, so check before trying again."
                        : "Okay, cancelled. Nothing was saved.")
            case .unclear:
                confirm.unclearAnswers += 1
                pendingConfirm = confirm
                if confirm.unclearAnswers == 1 {
                    // Keep the action pending and ask once more.
                    respond(action: "confirm", speak: "Please say yes to save, or no to cancel.")
                } else {
                    // Still pending, but the microphone is not reopened again: the buttons answer it.
                    endLoopAfterSpeaking = true
                    respond(action: "confirm", speak: Platform.pointerWords("I still couldn't tell if that was a yes or a no. Nothing is saved yet. Choose Accept and save, or Decline, or tap the microphone to try again."))
                }
            }
            return
        }

        phase = .thinking
        remember(role: "user", text: text)
        let gen = generation
        Task { await interpret(text, gen: gen) }
    }

    private func remember(role: String, text: String) {
        history.append(["role": role, "text": text])
        if history.count > 40 { history.removeFirst(history.count - 40) }   // only the last 8 are sent
    }

    private func interpret(_ text: String, gen: Int) async {
        do {
            var body: [String: Any] = ["transcript": text]
            if let context { body["context"] = context.params }
            // handle() has just remembered this request, which goes as the transcript: the
            // history is the turns before it.
            let earlier = history.dropLast()
            if !earlier.isEmpty { body["history"] = Array(earlier.suffix(8)) }
            let r = try await api?.callDict("voice_command", body: body) ?? [:]
            guard gen == generation else { return }     // cancelled while waiting: say nothing
            dispatch(r)
        } catch {
            guard gen == generation else { return }
            respond(action: "answer", speak: (error as? APIError)?.errorDescription ?? "Something went wrong.")
        }
    }

    /// Commit a confirmed write by calling back with do=<op> + its params.
    private func startExecute(_ confirm: PendingConfirm) {
        phase = .thinking
        let gen = generation
        Task { await execute(confirm, gen: gen) }
    }

    /// Confirmed writes that are safe to send again after a lost reply: log_hours carries the
    /// confirmation's key, which the server recognises, and complete_session only ever
    /// completes a session that is still open.
    private static let retrySafeOps: Set<String> = ["log_hours", "complete_session"]

    private func execute(_ confirm: PendingConfirm, gen: Int) async {
        guard let api else {
            if gen == generation { respond(action: "answer", speak: "That didn't save. Please try again.") }
            return
        }
        var body = confirm.params
        body["do"] = confirm.op
        // Idempotent write: the confirmation's own key, the same on every retry.
        if Self.retrySafeOps.contains(confirm.op) { body["idem"] = confirm.idem }
        do {
            let r = try await api.callDict("voice_command", body: body)
            if uncertainWrite?.idem == confirm.idem { uncertainWrite = nil }    // a definite answer
            // Cancelled while the save was on its way: no more turn-taking, but the outcome
            // of a write is never dropped silently.
            guard gen == generation else { noteAside((r["speak"] as? String) ?? "Saved."); return }
            dispatch(r)
        } catch APIError.network, APIError.outcomeUnknown, APIError.processing {
            // (4.29.0: "still being processed" too: an earlier try with this key is still running.)
            // No reply, a timeout, a server fault or an unreadable reply: the write may have
            // been saved. Never said as "try again" for a write that is not safe to repeat.
            guard Self.retrySafeOps.contains(confirm.op) else {
                let message = "I couldn't confirm that was saved because the reply was lost. Check before trying again."
                guard gen == generation else { noteAside(message); return }
                respond(action: "answer", speak: message)
                return
            }
            // A retry sends the same key, so it is offered (and asked first); the key is kept
            // until a definite answer, also if the person says the command again instead.
            uncertainWrite = confirm
            let what = confirm.op == "log_hours" ? "the hours were logged" : "the session was completed"
            guard gen == generation else {
                noteAside("I couldn't confirm \(what) because the reply was lost. Check before trying again.")
                return
            }
            var again = confirm
            again.unclearAnswers = 0
            again.isRetry = true
            pendingConfirm = again
            let once = confirm.op == "log_hours" ? "they won't be logged twice" : "it won't be completed twice"
            respond(action: "confirm", speak: "I couldn't confirm \(what) because the reply was lost. Say yes to try again; \(once). Or say no to stop.")
        } catch APIError.server(let refusal) where confirm.isRetry && confirm.op == "complete_session"
                    && (refusal == "That session is not open." || refusal == "That session was already completed.") {
            // A retry after a lost reply finds the session already closed. The server answers a
            // retry whose first try completed it with hours logged by this user as a success, so
            // this refusal means no such log exists (no track, too short, someone else closed or
            // cancelled it): the first try may have completed it, but no hours are claimed.
            if uncertainWrite?.idem == confirm.idem { uncertainWrite = nil }
            let message = "That session is no longer open; the first try may have completed it. Check the schedule, and its hours, before trying anything else."
            guard gen == generation else { noteAside(message); return }
            respond(action: "answer", speak: message)
        } catch {
            // A refusal is a definite answer: nothing was saved by this try.
            if uncertainWrite?.idem == confirm.idem { uncertainWrite = nil }
            let message = (error as? APIError)?.errorDescription ?? "That didn't save."
            guard gen == generation else { noteAside(message); return }
            respond(action: "answer", speak: message)
        }
    }

    private func dispatch(_ r: [String: Any]) {
        let action = (r["action"] as? String) ?? "answer"
        let speak = (r["speak"] as? String) ?? "Okay."
        // Links offered by an earlier turn go: only this reply's client, search or section is offered.
        openClientId = nil; openClientName = nil; searchQuery = nil; openSection = nil

        switch action {
        case "confirm":
            if let op = r["do"] as? String {
                let params = (r["params"] as? [String: Any]) ?? [:]
                var pending = PendingConfirm(op: op, params: params)
                // The same write said again after a lost reply keeps that try's key, so the
                // server recognises it if the first try was saved.
                if let earlier = uncertainWrite, earlier.op == op, NSDictionary(dictionary: earlier.params).isEqual(to: params) {
                    pending.idem = earlier.idem
                    pending.isRetry = true
                }
                pendingConfirm = pending
                respond(action: action, speak: speak)   // speaks, then listens for yes/no
            } else {
                respond(action: "answer", speak: speak)
            }
        case "navigate":
            // The app can open a client record or a search. A website section can't be opened
            // from here, so the server's "Opening …" is not said for something that won't open.
            if let cid = r["client_id"] as? Int {
                openClientId = cid; openClientName = r["client_name"] as? String
                respond(action: action, speak: clientLinkSpeech(speak, name: openClientName, url: (r["url"] as? String) ?? ""))
            } else if let q = r["query"] as? String, !q.isEmpty {
                searchQuery = q
                respond(action: action, speak: speak)
            } else if let section = r["section"] as? String, !section.isEmpty {
                // A section the app has a screen for is offered below the conversation, as a
                // client record is; one it does not have is on the website.
                if let screen = VoiceSection.from(section), let api, !screen.allowed(api) {
                    // 4.45.0: a screen this account may not open is not offered (the link would do nothing).
                    respond(action: "answer", speak: "Your account does not have access to \(screen.title).")
                } else if let screen = VoiceSection.from(section) {
                    openSection = screen
                    respond(action: action, speak: Platform.pointerWords("To go to \(screen.title), tap Open \(screen.title), below the conversation."))
                } else {
                    respond(action: "answer", speak: Platform.pointerWords(Platform.isMac ? "I can't open \(section) from the assistant: that page is on the website. Choose Done, then find it in the sidebar, or on the website." : "I can't open \(section) from the assistant: that page is on the website. Tap Done, then find it under More tools on the Dashboard, or on the website."))
                }
            } else {
                respond(action: action, speak: speak)
            }
        default: // answer, ask, help, none
            // A write the assistant can't finish is answered (nothing saved) with the client
            // it was for: the link to that client's record is still offered, and said.
            if action == "answer", let cid = r["client_id"] as? Int {
                openClientId = cid; openClientName = r["client_name"] as? String
                let record = openClientName.map { "\($0)'s record" } ?? "the client's record"
                respond(action: action, speak: Platform.pointerWords("\(speak) To go to \(record), tap Open \(record), below the conversation."))
            } else {
                respond(action: action, speak: speak)
            }
        }
    }

    /// The server's wording is the website's, where the page opens by itself ("Opening …").
    /// Here nothing opens: a link to the client's record is offered below the conversation, so
    /// the reply says that instead, and says so when the page meant is only on the website.
    private func clientLinkSpeech(_ speak: String, name: String?, url: String) -> String {
        var lead = speak
        if let opening = speak.range(of: "Opening ") { lead = String(speak[..<opening.lowerBound]) }
        lead = lead.trimmingCharacters(in: .whitespaces)
        let record = name.map { "\($0)'s record" } ?? "the client's record"
        var parts = lead.isEmpty ? [] : [lead]
        if !url.isEmpty && !url.hasPrefix("client.php") {
            parts.append("That page is on the website; the app can't open it.")
        }
        parts.append(Platform.pointerWords("To go to \(record), tap Open \(record), below the conversation."))
        return parts.joined(separator: " ")
    }

    /// Log + speak a reply. After speaking: in conversation mode (or when a
    /// confirmation is pending) we re-listen hands-free.
    private func respond(action: String, speak: String) {
        remember(role: "assistant", text: speak)
        var said = speak
        #if os(macOS)
        // 4.45.0: a question VoiceOver reads on the Mac is answered with the buttons or a press
        // of the microphone (announcementEnded), so the question says so itself, once, as the
        // Android app's does. Nothing more is announced after it.
        if pendingConfirm != nil, repliesViaVoiceOver, !said.contains("Choose ") {
            said += Platform.pointerWords(" Choose \(answerIsRetry ? "Accept and try again" : "Accept and save"), or Decline, or tap the microphone to answer by voice.")
        }
        #endif
        log.append(VoiceTurn(role: .assistant, text: said))
        speakOut(said)
    }

    /// How long a reply read by VoiceOver on the Mac is given before the microphone may open
    /// again: about 12 characters a second (a slow VoiceOver rate) after a moment queued behind
    /// "Working". The same estimate as the Android app's (VoiceRules.readerWaitMs).
    nonisolated static func readerWait(_ text: String) -> TimeInterval { 2.5 + Double(text.count) / 12 }
    /// The longest such wait; a longer reply is not followed by the microphone.
    nonisolated static let readerWaitLimit: TimeInterval = 60

    private func speakOut(_ text: String) {
        stopSpeaking()
        phase = .speaking
        guard !text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else {
            // Nothing to say — and the synthesizer may never report the end of an empty utterance.
            afterSpeaking()
            return
        }
        if repliesViaVoiceOver {
            // Through VoiceOver, so the reply also reaches a braille display (synthesizer audio
            // never does), queued after "Working". The microphone opens again only once
            // VoiceOver has finished it; a fallback timer covers an announcement VoiceOver drops.
            let id = UUID()
            announcing = id
            announcedText = text
            workingCueAt = nil
            A11y.announce(text, queued: true)
            // Generous (about 4 characters a second, plus time queued behind "Working"), so
            // it covers slow VoiceOver rates; it never opens the microphone for a confirmation.
            // 4.44.0: on the Mac VoiceOver never says when an announcement has finished, so this
            // is the only end there: about 12 characters a second (a slow VoiceOver rate) after
            // a moment queued behind "Working", at most a minute.
            // 4.45.0: that estimate is the reply's end on the Mac (the microphone may open again
            // after it, in hands-free); a reply longer than the minute it allows is not
            // followed by the microphone at all (announcementEnded).
            #if os(macOS)
            let estimate = Self.readerWait(text)
            let fallback = min(Self.readerWaitLimit, estimate)
            let tooLong = estimate > Self.readerWaitLimit
            #else
            let fallback = min(180, 6 + Double(text.count) / 4)
            let tooLong = true
            #endif
            Task { @MainActor in
                try? await Task.sleep(nanoseconds: UInt64(fallback * 1_000_000_000))
                if self.announcing == id { self.announcementEnded(id, timedOut: tooLong) }
            }
            return
        }
        #if os(iOS)
        // Never while a session is being recorded: it would take the microphone away from it.
        if SessionRecorder.current == nil {
            do {
                let session = AVAudioSession.sharedInstance()
                try session.setCategory(.playback, mode: .spokenAudio, options: [.duckOthers])
                try session.setActive(true)
            } catch { /* best-effort; still attempt to speak */ }
        }
        #endif
        let u = AVSpeechUtterance(string: text)
        u.voice = AVSpeechSynthesisVoice(language: "en-US")
        u.rate = AVSpeechUtteranceDefaultSpeechRate
        // With VoiceOver on, speak in the person's own VoiceOver voice and rate…
        u.prefersAssistiveTechnologySettings = true
        // …and let VoiceOver finish saying "Working" instead of talking over it.
        if A11y.isVoiceOverRunning, let cue = workingCueAt {
            let remaining = 1.0 - Date().timeIntervalSince(cue)
            if remaining > 0 { u.preUtteranceDelay = remaining }
        }
        workingCueAt = nil
        speaking = ObjectIdentifier(u)
        synth.speak(u)
    }

    /// The reply has been spoken: listen again (pending yes/no, or hands-free), or go idle. After
    /// a typed or tapped turn the microphone stays closed: a confirmation waits for the buttons.
    fileprivate func afterSpeaking() {
        let endLoop = endLoopAfterSpeaking
        endLoopAfterSpeaking = false
        if !endLoop && !typedTurn && (pendingConfirm != nil || conversation) {
            startListening()
        } else {
            phase = .idle
            releaseAudioSession()
        }
    }

    fileprivate func utteranceEnded(_ id: ObjectIdentifier, cancelled: Bool) {
        guard speaking == id else { return }    // an utterance we stopped or replaced ourselves
        speaking = nil
        if cancelled {
            // Stopped by the system, not by us: end cleanly rather than stay on "Speaking…".
            if phase == .speaking { cancelAll() }
        } else {
            afterSpeaking()
        }
    }
}

extension SpeechController: AVSpeechSynthesizerDelegate {
    nonisolated func speechSynthesizer(_ synthesizer: AVSpeechSynthesizer, didFinish utterance: AVSpeechUtterance) {
        let id = ObjectIdentifier(utterance)
        Task { @MainActor in self.utteranceEnded(id, cancelled: false) }
    }
    nonisolated func speechSynthesizer(_ synthesizer: AVSpeechSynthesizer, didCancel utterance: AVSpeechUtterance) {
        let id = ObjectIdentifier(utterance)
        Task { @MainActor in self.utteranceEnded(id, cancelled: true) }
    }
}

struct VoiceTurn: Identifiable {
    enum Role { case user, assistant }
    let id = UUID()
    let role: Role
    let text: String
}

/// The record the assistant was opened from (a client screen, or one of their tracks).
struct VoiceContext: Equatable {
    let clientId: Int
    let clientName: String
    var trackId: Int? = nil
    var trackTitle: String? = nil

    /// Sent with each request (`context`), for a server that reads it.
    var params: [String: Any] {
        var p: [String: Any] = ["client_id": clientId, "client_name": clientName]
        if let trackId { p["track_id"] = trackId }
        if let trackTitle { p["track_title"] = trackTitle }
        return p
    }

    /// Told to the interpreter as the person's first words.
    var spoken: String {
        var text = "I'm looking at \(clientName)'s record"
        if let trackTitle, !trackTitle.isEmpty { text += ", on the training track \(trackTitle)" }
        return text + "."
    }
}

/// A website section the server's "navigate" names that the app has a screen of its own for.
enum VoiceSection: Equatable {
    case tab(AppNavigation.Tab)
    case dashboard(AppNavigation.DashboardRoute)

    /// The server's section name (voice_sections in inc/voice.php), or nil for one the app lacks.
    /// 4.45.0: the same sections as the Android app opens (VoiceScreen.kt, SECTION_ROUTES).
    static func from(_ section: String) -> VoiceSection? {
        switch section.lowercased().trimmingCharacters(in: .whitespaces) {
        case "dashboard", "home": return .tab(.dashboard)
        case "clients": return .tab(.clients)
        case "referrals": return .tab(.referrals)
        case "schedule": return .tab(.schedule)
        case "equipment": return .tab(.equipment)
        case "follow-ups", "followups", "device follow-ups": return .dashboard(.followups)
        case "messages": return .dashboard(.messages)
        case "tasks": return .dashboard(.tasks)
        case "bookings": return .dashboard(.bookings)
        case "procurement": return .dashboard(.procurement)
        case "programs": return .dashboard(.programs)
        case "accommodations": return .dashboard(.accommodations)
        case "client requests", "portal requests": return .dashboard(.portalRequests)
        case "contracts": return .dashboard(.contracts)
        case "utilization": return .dashboard(.utilization)
        case "knowledge base", "kb": return .dashboard(.knowledge)
        case "pipeline": return .dashboard(.pipeline)
        case "compliance": return .dashboard(.compliance)
        case "incidents": return .dashboard(.incidents)
        case "invoices": return .dashboard(.invoices)
        case "waitlist": return .dashboard(.waitlist)
        case "alerts": return .dashboard(.alerts)
        case "search": return .dashboard(.search)
        default: return nil
        }
    }

    /// The screen's own name in the app.
    var title: String {
        switch self {
        case .tab(.dashboard): return "Dashboard"
        case .tab(.clients): return "Clients"
        case .tab(.referrals): return "Referrals"
        case .tab(.schedule): return "Schedule"
        case .tab(.equipment): return "Equipment"
        case .dashboard(let route):
            switch route {
            case .followups: return "Device follow-ups"
            case .messages: return "Messages"
            case .tasks: return "Tasks"
            case .docReview: return "Documentation review"
            case .bookings: return "Interpreter and transport bookings"
            case .procurement: return "Device procurement"
            case .programs: return "Pre-ETS programs"
            case .accommodations: return "Worksite accommodations"
            case .portalRequests: return "Client portal requests"
            case .contracts: return "Grants and contracts"
            case .utilization: return "Staff utilization"
            case .knowledge: return "Knowledge base"
            case .pipeline: return "Intake progress"
            case .compliance: return "Compliance"
            case .incidents: return "Incidents and safety"
            case .invoices: return "Invoices"
            case .waitlist: return "Waitlist"
            case .alerts: return "Alerts"
            case .search: return "Search"
            }
        }
    }

    /// Whether this account may open it (the tab's or the screen's own permission).
    @MainActor func allowed(_ api: API) -> Bool {
        switch self {
        case .tab(.dashboard): return true
        case .tab(.clients): return api.can("clients")
        case .tab(.referrals): return api.can("referrals")
        case .tab(.schedule): return api.can("schedule")
        case .tab(.equipment): return api.can("equipment")
        case .dashboard(let route): return route.allowed(api)
        }
    }

    var destination: AppNavigation.Destination {
        switch self {
        case .tab(let tab): return .tab(tab)
        case .dashboard(let route): return .dashboard(route)
        }
    }
}

// MARK: - UI

struct VoiceView: View {
    /// The first lines shown before anything is said (split out so the body type-checks quickly).
    private var emptyLogIntro: String {
        var about = ""
        if let context {
            let track: String = context.trackTitle.map { ", \($0)" } ?? ""
            about = "Asking about \(context.clientName)\(track). "
        }
        let shortcut: String = Platform.isMac ? " (Command-Shift-M)" : ""
        let how: String = Platform.pointerWords("Tap the microphone\(shortcut) and speak, or type below.")
        return about + how + " Try: “What’s my next appointment?”, “Read me Jane’s latest note”, “Log 2 hours for Jane, screen-reader training”, or “What can you do?”"
    }

    @Environment(\.dynamicTypeSize) private var typeSize
    @EnvironmentObject var api: API
    @EnvironmentObject var navigation: AppNavigation
    @Environment(\.dismiss) private var dismiss
    @Environment(\.accessibilityReduceMotion) private var reduceMotion
    #if os(macOS)
    @EnvironmentObject private var lock: AppLock
    #endif
    /// The client (and track) on the screen this was opened from, if any.
    var context: VoiceContext? = nil
    @StateObject private var ctrl = SpeechController()
    @State private var started = false
    @State private var typed = ""
    @AppStorage(SpeechController.pauseKey) private var pauseSeconds: Double = 1.8
    @AppStorage(SpeechController.viaVoiceOverKey) private var repliesViaVoiceOver = true
    @AppStorage(SpeechController.autoListenKey) private var autoListen = true
    @AppStorage(SpeechController.listenToneKey) private var listenTone = false

    var body: some View {
        RoutedStack {
            GeometryReader { screen in
            VStack(spacing: 0) {
                #if os(macOS)
                MacSheetTitle("Voice assistant")
                    .frame(maxWidth: .infinity, alignment: .leading)
                    .padding([.horizontal, .top])
                #endif
                // One banner (and so one announcement) per problem; the permission case adds a way out.
                if let err = ctrl.errorText { ErrorBanner(message: err).padding(.horizontal) }
                if ctrl.authDenied {
                    Button {
                        #if os(iOS)
                        if let url = URL(string: UIApplication.openSettingsURLString) { UIApplication.shared.open(url) }
                        #else
                        let list = ctrl.speechDenied ? "Privacy_SpeechRecognition" : "Privacy_Microphone"
                        if let url = URL(string: "x-apple.systempreferences:com.apple.preference.security?\(list)") { NSWorkspace.shared.open(url) }
                        #endif
                    } label: {
                        Label(Platform.isMac ? "Open System Settings" : "Open Settings", systemImage: "gear")
                    }
                    .borderedButton()
                    .controlSize(.largeTarget)
                    .padding(.top, 8)
                }

                ScrollViewReader { proxy in
                    ScrollView {
                        LazyVStack(alignment: .leading, spacing: 10) {
                            if ctrl.log.isEmpty {
                                Text(emptyLogIntro)
                                    .font(.callout).foregroundStyle(Color.secondaryText).padding(.top, 8)
                            }
                            ForEach(ctrl.log) { turn in
                                turnRow(turn)
                            }
                            if !ctrl.partial.isEmpty {
                                // Full contrast: "not sent yet" is said in words, not by fading it.
                                turnRow(VoiceTurn(role: .user, text: ctrl.partial), draft: true)
                            }
                            // Offer to open a client the assistant resolved.
                            if let cid = ctrl.openClientId {
                                NavigationLink(value: cid) {
                                    Label("Open \(ctrl.openClientName.map { "\($0)’s" } ?? "the client’s") record", systemImage: "person.crop.circle")
                                }
                                .borderedButton()
                                .controlSize(.largeTarget)
                            }
                            if let q = ctrl.searchQuery {
                                #if os(macOS)
                                // A route on the Mac: a result opened from Search then goes on the
                                // same path, and Go › Back returns to Search.
                                OpenButton(value: VoiceSearchRoute(query: q)) {
                                    Label("Search for “\(q)”", systemImage: "magnifyingglass")
                                }
                                .borderedButton()
                                .controlSize(.largeTarget)
                                #else
                                NavigationLink { SearchView(initialQuery: q) } label: {
                                    Label("Search for “\(q)”", systemImage: "magnifyingglass")
                                }
                                .borderedButton()
                                .controlSize(.largeTarget)
                                #endif
                            }
                            // A section the app has a screen for: this sheet closes and the app goes there.
                            if let section = ctrl.openSection {
                                Button {
                                    ctrl.cancelAll()
                                    navigation.request(section.destination)
                                    dismiss()
                                } label: {
                                    Label("Open \(section.title)", systemImage: "arrow.right.circle")
                                }
                                .borderedButton()
                                .controlSize(.largeTarget)
                                .helpInLabel("Closes the assistant and opens that screen.", label: "Open \(section.title)")
                            }
                            Color.clear.frame(height: 1).id("bottom")
                        }
                        .padding(.horizontal)
                    }
                    .onValueChange(of: ctrl.log.count) { _ in
                        if reduceMotion {
                            proxy.scrollTo("bottom", anchor: .bottom)
                        } else {
                            withAnimation { proxy.scrollTo("bottom", anchor: .bottom) }
                        }
                    }
                }

                // 4.29.0: the controls under the conversation scroll when they would not fit.
                VStack(spacing: 0) {
                    statusLine
                    if ctrl.awaitingAnswer { answerButtons }
                    typedEntry
                    controls
                    options
                }
                .modifier(ScrollsWhenCramped(maxHeight: screen.size.height * 0.6))
            }
            }
            .navigationTitle("Voice assistant")
            .navigationBarTitleDisplayMode(.inline)
            // 4.45.0: a Mac sheet is only as large as its content asks, and a scrolling
            // conversation asks for nothing: room for it, as the form sheets have.
            #if os(macOS)
            .modifier(MacVoiceSheetSize())
            .modifier(MacVoiceMenu(ctrl: ctrl, micLabel: micLabel))
            #endif
            .valueDestination(for: Int.self) { id in ClientDetailView(clientId: id) }
            .routeDestination(for: VoiceSearchRoute.self) { route in SearchView(initialQuery: route.query) }
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Done") { ctrl.cancelAll(); dismiss() }
                }
            }
            .task {
                ctrl.attach(api, context: context)
                if !started {
                    started = true
                    let allowed = await ctrl.requestAccess()
                    // Start listening when opened (Account settings): the microphone opens by
                    // itself, once VoiceOver has read the title, so a tap is not needed first.
                    if allowed && autoListen && ctrl.phase == .idle {
                        // Longer with VoiceOver, so its reading of the title is not heard as the request.
                        try? await Task.sleep(nanoseconds: A11y.isVoiceOverRunning ? 2_000_000_000 : 800_000_000)
                        if ctrl.phase == .idle { ctrl.startListening() }
                    }
                }
            }
            .onDisappear { ctrl.cancelAll() }
            // The tabs (and this sheet) now stay alive behind the app lock, so the microphone
            // and the voice must stop when the app leaves the foreground.
            .onReceive(NotificationCenter.default.publisher(for: PlatformNotifications.didEnterBackground)) { _ in
                ctrl.cancelAll()
            }
            #if os(macOS)
            // 4.45.0: the Mac app locks with this sheet kept, hidden, under the lock screen: the
            // microphone and the voice stop as it locks. A question that was waiting for its
            // answer still waits after the unlock (nothing is saved or dropped by the lock).
            .onReceive(lock.$locked) { locked in
                if locked { ctrl.stopTapped() }
            }
            #endif
        }
    }

    private func turnRow(_ turn: VoiceTurn, draft: Bool = false) -> some View {
        HStack {
            if turn.role == .user { Spacer(minLength: 40) }
            VStack(alignment: turn.role == .user ? .trailing : .leading, spacing: 4) {
                Text(turn.text)
                    .font(.callout)
                    .italic(draft)
                    .foregroundStyle(turn.role == .user ? .white : .primary)
                    .padding(10)
                    // White text on a fill that stays navy in both appearances.
                    .background(turn.role == .user ? Color.brandFill : Color(.secondarySystemBackground),
                                in: RoundedRectangle(cornerRadius: 12))
                    .overlay {
                        if draft {
                            RoundedRectangle(cornerRadius: 9)
                                .strokeBorder(Color.white, style: StrokeStyle(lineWidth: 1.5, dash: [5, 4]))
                                .padding(3)
                        }
                    }
                if draft {
                    Text("Still listening — not sent yet")
                        .font(.caption)
                        .foregroundStyle(.primary)
                }
            }
            if turn.role == .assistant { Spacer(minLength: 40) }
        }
        .accessibilityElement(children: .combine)
        .accessibilityLabel(draft ? "Heard so far, not sent yet: \(turn.text)"
                            : turn.role == .user ? "You said: \(turn.text)" : "Assistant said: \(turn.text)")
    }

    @ViewBuilder private var statusLine: some View {
        let (txt, sym): (String, String) = {
            switch ctrl.phase {
            case .listening:  return ("Listening…", "waveform")
            // Read aloud by VoiceOver if touched while the microphone is open, so no answer words here.
            case .confirming: return ("Listening for your answer…", "waveform")
            case .thinking:   return ("Thinking…", "ellipsis")
            case .speaking:   return ("Speaking…", "speaker.wave.2")
            case .idle:
                if ctrl.awaitingAnswer { return ("Waiting for your answer — nothing is saved yet", "questionmark.circle") }
                return (Platform.pointerWords(ctrl.conversation ? "Hands-free on — tap to start" : "Tap to speak"), "mic")
            }
        }()
        Label(txt, systemImage: sym)
            .font(.subheadline.weight(.medium))
            .foregroundStyle(.primary)
            .padding(.vertical, 6)
            .padding(.horizontal)
            .accessibilityLabel(txt)
    }

    /// Answers to a waiting confirmation without speech. VoiceOver reads these names aloud while
    /// the microphone may be open, so they avoid the words that answer by voice ("yes", "save
    /// it", "no", "cancel"…): heard by the recogniser they are unclear, never an answer.
    @ViewBuilder private var answerButtons: some View {
        HStack(spacing: 12) {
            Button { ctrl.answerConfirm(true) } label: {
                Text(ctrl.answerIsRetry ? "Accept and try again" : "Accept and save").frame(maxWidth: .infinity)
            }
            .buttonStyle(.borderedProminent)
            .controlSize(.largeTarget)
            .onBrandLabel()
            .helpInLabel(ctrl.answerIsRetry ? "Sends the entry again with the same key." : "Saves what the assistant just described.", label: ctrl.answerIsRetry ? "Accept and try again" : "Accept and save")
            Button { ctrl.answerConfirm(false) } label: {
                Text("Decline").frame(maxWidth: .infinity)
            }
            .borderedButton()
            .controlSize(.largeTarget)
            .helpInLabel("Nothing more is sent.", label: "Decline")
        }
        .disabled(ctrl.phase == .thinking)
        .padding(.horizontal)
        .padding(.bottom, 6)
    }

    /// A request (or an answer) typed instead of spoken.
    @ViewBuilder private var typedEntry: some View {
        VStack(alignment: .leading, spacing: 4) {
            Text("Type a request").font(.caption.weight(.semibold)).accessibilityHidden(true)
            HStack(spacing: 8) {
                TextField("Type a request", text: $typed)
                    // Named whatever is typed: the title above is only the placeholder (round 1).
                    .accessibilityLabel("Type a request")
                    .textFieldStyle(.roundedBorder)
                    .submitLabel(.send)
                    .onSubmit(sendTyped)
                Button("Send", action: sendTyped)
                    .borderedButton()
                    .controlSize(.largeTarget)
                    .disabled(typed.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty || ctrl.phase == .thinking)
                    .accessibilityLabel("Send typed request")
            }
        }
        .padding(.horizontal)
    }

    private func sendTyped() {
        let text = typed.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !text.isEmpty, ctrl.phase != .thinking else { return }
        typed = ""
        ctrl.submitTyped(text)
    }

    @ViewBuilder private var controls: some View {
        let active = ctrl.phase == .listening || ctrl.phase == .confirming
        let pulsing = active && !reduceMotion
        HStack(spacing: 24) {
            // 4.45.0: on the Mac, Stop is there whenever the assistant is listening, working or
            // speaking, not only while a reply is read out: it stops without sending what was
            // heard, and keeps the window open. A question being asked keeps waiting for its
            // answer (stopTapped). Its shortcut, Command-Shift-S (said in its name), is the
            // Actions menu's "Stop the Voice Assistant" (MacVoice): Command-Period and Escape
            // are the sheet's Done, which stops everything and closes it.
            if ctrl.phase == .speaking || (Platform.isMac && ctrl.phase != .idle) {
                Button { ctrl.stopTapped() } label: {
                    Label("Stop", systemImage: "stop.circle.fill")
                        .font(.title2)
                        .frame(minWidth: 44, minHeight: 44)
                        .contentShape(Rectangle())
                }
                .borderedButton()
                .onMac { $0.accessibilityLabel("Stop, Command-Shift-S") }
            }
            Button {
                Task { await ctrl.micTapped() }
            } label: {
                Image(systemName: active ? "stop.circle.fill" : "mic.circle.fill")
                    .resizable().frame(width: 72, height: 72)
                    .foregroundStyle(active ? Color.red : Color.brand)
                    .scaleEffect(pulsing ? 1.08 : 1.0)
                    .animation(pulsing ? .easeInOut(duration: 0.7).repeatForever(autoreverses: true) : .default, value: pulsing)
            }
            .disabled(ctrl.phase == .thinking)
            .accessibilityLabel(micLabel)
            // Names that stay the same whatever the phase, for Voice Control (4.30.0): the spoken
            // name changes ("Start listening", "Stop listening and send"…).
            .accessibilityInputLabels(["Microphone", "Mic", micLabel])
            // 4.44.0: on the Mac, Command-Shift-M (said in its name), as a tap is on the iPhone.
            .onMac {
                $0.keyboardShortcut("m", modifiers: [.command, .shift])
                    .accessibilityLabel(micLabel + ", Command-Shift-M")
            }
        }
        .padding(.bottom, 8).padding(.top, 6)
    }

    private var pauseChoices: [(label: String, value: Double)] {
        [("1.8 seconds", 1.8), ("3 seconds", 3.0), ("5 seconds", 5.0), (Platform.pointerWords("Until I tap the microphone"), 0.0)]
    }

    private var pausePicker: some View {
        Picker("Pause before sending", selection: $pauseSeconds) {
            ForEach(pauseChoices, id: \.value) { Text($0.label).tag($0.value) }
        }
    }

    /// 4.45.0 (IP13): the iPhone's fourth listening option, off until chosen. The Mac always
    /// plays its sound (it has no haptic), so it has no switch.
    @ViewBuilder private var listeningCueToggle: some View {
        #if os(iOS)
        Toggle("Play a sound when listening starts", isOn: $listenTone)
            .helpInLabel("A short sound when the microphone opens, as well as the tap you can feel.", label: "Play a sound when listening starts")
            .phoneTarget()
        #endif
    }

    /// Hands-free (with its name on screen), how long a pause ends what is being said, and
    /// whether replies go through VoiceOver.
    @ViewBuilder private var options: some View {
        VStack(alignment: .leading, spacing: 4) {
            // 4.45.0 (IP7): outside a form these rows are only as tall as their text or switch
            // (22 and 31 points): each is 44 points tall and the whole row is the target.
            Toggle("Hands-free", isOn: $ctrl.conversation)
                .helpInLabel(Platform.pointerWords("Listens again after each reply, without tapping the microphone."), label: "Hands-free")
                .phoneTarget()
            DisclosureGroup {
                if typeSize.isAccessibilitySize {
                    // At the accessibility text sizes a menu picker cut its choice short in the
                    // middle ("Until I…microphone"), 4.30.0: the label above, and the whole choice
                    // shown on a button that wraps, opening the same choices.
                    VStack(alignment: .leading, spacing: 4) {
                        Text("Pause before sending").accessibilityHidden(true)
                        Menu { pausePicker } label: {
                            Text(pauseChoices.first { $0.value == pauseSeconds }?.label ?? "Choose")
                                .multilineTextAlignment(.leading)
                                .fixedSize(horizontal: false, vertical: true)
                                .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                        }
                        .accessibilityLabel("Pause before sending")
                        .accessibilityValue(pauseChoices.first { $0.value == pauseSeconds }?.label ?? "")
                        .accessibilityInputLabels(["Pause before sending", "Pause"])
                    }
                } else {
                    // One VoiceOver item, "Pause before sending, help, choice": the picker's own
                    // title says the name and the help (PickerTitle). The words drawn beside it
                    // are for the eye. Help added to the row from outside made VoiceOver read
                    // the name and the choice several times over (round 1, WI1).
                    LabeledContent {
                        Picker(selection: $pauseSeconds) {
                            ForEach(pauseChoices, id: \.value) { Text($0.label).tag($0.value) }
                        } label: {
                            PickerTitle("Pause before sending", help: "How long a pause in speech sends what was heard.")
                        }
                        .pickerHelp("How long a pause in speech sends what was heard.", title: "Pause before sending")
                        .labelsHidden()
                    } label: {
                        Text("Pause before sending").accessibilityHidden(true)
                    }
                }
                Toggle("Read replies with VoiceOver", isOn: $repliesViaVoiceOver)
                    .helpInLabel("When VoiceOver is on, replies are read by VoiceOver and shown on a braille display instead of in the assistant's own voice.", label: "Read replies with VoiceOver")
                    .phoneTarget()
                Toggle("Start listening when opened", isOn: $autoListen)
                    .helpInLabel("The microphone opens by itself when the assistant opens.", label: "Start listening when opened")
                    .phoneTarget()
                listeningCueToggle
            } label: {
                Text("Listening options").phoneTarget()
            }
        }
        .padding(.horizontal)
        .padding(.bottom, 8)
    }

    /// What the big button does right now. The confirming label avoids answer words: VoiceOver
    /// reads it aloud when the button is touched, and the microphone is open at that moment.
    private var micLabel: String {
        switch ctrl.phase {
        case .listening: return "Stop listening and send"
        case .confirming: return "Send answer"
        case .speaking: return "Stop speaking and listen"
        case .thinking, .idle: return ctrl.awaitingAnswer ? "Answer by voice" : "Start listening"
        }
    }
}

#if os(macOS)
/// Tells the Actions menu (MacVoice, 4.45.0) what the assistant on screen can do now: its
/// microphone button under its present name, and Stop while there is something to stop.
private struct MacVoiceMenu: ViewModifier {
    @ObservedObject var ctrl: SpeechController
    let micLabel: String
    @State private var id = UUID()

    private func tell() {
        MacVoice.shared.set(id, micTitle: "Voice Assistant: \(micLabel)", micEnabled: ctrl.phase != .thinking, busy: ctrl.phase != .idle,
                            mic: { [ctrl] in Task { await ctrl.micTapped() } },
                            stop: { [ctrl] in ctrl.stopTapped() })
    }

    func body(content: Content) -> some View {
        content
            .onAppear { tell() }
            .onDisappear { MacVoice.shared.clear(id) }
            .onChange(of: ctrl.phase) { tell() }
            .onChange(of: micLabel) { tell() }
    }
}

/// The assistant's sheet on the Mac (4.45.0): the size of a form sheet, and its name once (the
/// heading inside it), not also in the bar newer macOS draws above a scrolling sheet.
private struct MacVoiceSheetSize: ViewModifier {
    func body(content: Content) -> some View {
        let sized = content.frame(minWidth: 520, idealWidth: 580, minHeight: 440, idealHeight: MacFormSize.idealHeight)
        if #available(macOS 15.0, *) { sized.toolbar(removing: .title) } else { sized }
    }
}
#endif

/// The voice assistant's "Search for …" on the Mac (4.44.0).
struct VoiceSearchRoute: Hashable { let query: String }
