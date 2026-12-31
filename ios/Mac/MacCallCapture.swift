import Foundation
import AVFoundation
import CoreAudio
import AppKit

// 4.42.0: the Mac records a call: the sound of the call app (Zoom, FaceTime, Microsoft Teams,
// Remote Incident Manager, a browser…) through a Core Audio process tap (macOS 14.2), and the
// staff member's microphone through AVAudioEngine, as it is: never with voice processing (see
// makeEngine). Each is written as 16 kHz mono 16-bit linear PCM in its own CAF file (readable if the app is closed
// mid-recording, as on the iPhone), and the two become one AAC file of two channels when the
// recording stops (RecordingStore.convertCallToAAC). Nothing here sends audio anywhere.
//
// Threads: Core Audio calls the tap's IOProc on its real-time thread, which only copies samples
// into MacSampleRing (memory allocated before it starts; no allocation, lock, file work or
// Objective-C call). MacCallWriter's serial queue takes them out, converts them and writes the
// files. MacTapCapture's serial queue makes, rebuilds and takes down the tap and its aggregate
// device. MacCallRecorder (the main actor) runs the microphone and holds them together.
//
// Time (CM1): both channels are kept on one timeline of host time (mach_absolute_time, which stops
// while the Mac sleeps). Each microphone buffer carries its host time, and the tap's IOProc stores
// the host time of its latest buffer beside the ring; whichever file is behind where its samples
// belong is padded with silence (at the start, on resume, after the device was rebuilt or the
// microphone restarted, and for samples lost when the ring was full).

/// Where a call's sound comes from.
struct MacCallSource: Equatable {
    /// nil: all sound on this Mac, less this app, VoiceOver and the system's speech.
    let bundleID: String?
    /// The chosen app's process.
    let pid: pid_t?
    /// The app's name as shown, and sent as call_source.
    let name: String

    static let allSound = MacCallSource(bundleID: nil, pid: nil, name: RecordingRules.allSoundSource)
}

/// Why a call's sound is not being recorded (CH2): its tap or device could not be made or started,
/// the sound device changed (trying again, or waiting for Try again), or only silence so far
/// (which is also what macOS gives an app it does not allow).
enum MacCallIssue: Equatable {
    case startFailed
    case deviceChanged(retrying: Bool)
    case silent(offerMicrophoneOnly: Bool)
    /// Call sound was heard, then nothing for a minute.
    case stoppedHearing

    var message: String {
        switch self {
        case .startFailed: return RecordingRules.callStartFailedMessage(appName: appDisplayName)
        case .deviceChanged(let retrying): return RecordingRules.deviceChangedMessage(retrying: retrying)
        case .silent: return RecordingRules.noCallSoundMessage(appName: appDisplayName)
        case .stoppedHearing: return RecordingRules.callSoundStoppedMessage
        }
    }
    /// Try again is offered (not while trying again by itself).
    var offersTryAgain: Bool { self != .deviceChanged(retrying: true) }
    /// "Carry on with the microphone only" is offered: at once for a fault; for silence only after
    /// 60 seconds of it (CM3).
    var offersMicrophoneOnly: Bool {
        switch self {
        case .startFailed, .deviceChanged(retrying: false), .stoppedHearing: return true
        case .deviceChanged(retrying: true): return false
        case .silent(let offer): return offer
        }
    }
    var isSilence: Bool {
        switch self {
        case .silent, .stoppedHearing: return true
        default: return false
        }
    }
}

/// Core Audio's list of processes that use audio, with each one's PID and bundle ID.
enum MacAudioProcesses {
    struct Entry {
        let object: AudioObjectID
        let pid: pid_t
        let bundleID: String
    }

    private static func address(_ selector: AudioObjectPropertySelector) -> AudioObjectPropertyAddress {
        AudioObjectPropertyAddress(mSelector: selector, mScope: kAudioObjectPropertyScopeGlobal, mElement: kAudioObjectPropertyElementMain)
    }

    /// Every process object (kAudioHardwarePropertyProcessObjectList).
    static func list() -> [Entry] {
        let system = AudioObjectID(kAudioObjectSystemObject)
        var where_ = address(kAudioHardwarePropertyProcessObjectList)
        var size: UInt32 = 0
        guard AudioObjectGetPropertyDataSize(system, &where_, 0, nil, &size) == noErr, size > 0 else { return [] }
        var ids = [AudioObjectID](repeating: AudioObjectID(kAudioObjectUnknown), count: Int(size) / MemoryLayout<AudioObjectID>.size)
        guard AudioObjectGetPropertyData(system, &where_, 0, nil, &size, &ids) == noErr else { return [] }
        return ids.prefix(Int(size) / MemoryLayout<AudioObjectID>.size).map {
            Entry(object: $0, pid: pid(of: $0), bundleID: bundleID(of: $0))
        }
    }

    static func pid(of object: AudioObjectID) -> pid_t {
        var where_ = address(kAudioProcessPropertyPID)
        var value: pid_t = -1
        var size = UInt32(MemoryLayout<pid_t>.size)
        return AudioObjectGetPropertyData(object, &where_, 0, nil, &size, &value) == noErr ? value : -1
    }

    static func bundleID(of object: AudioObjectID) -> String {
        var where_ = address(kAudioProcessPropertyBundleID)
        var value: Unmanaged<CFString>?
        var size = UInt32(MemoryLayout<Unmanaged<CFString>?>.size)
        let status = withUnsafeMutablePointer(to: &value) { AudioObjectGetPropertyData(object, &where_, 0, nil, &size, $0) }
        guard status == noErr, let value else { return "" }
        return value.takeRetainedValue() as String
    }

    /// "All sound on this Mac": the processes left out (this app, and the bundle IDs of
    /// RecordingRules.excludedFromAllSound: VoiceOver and the system's speech).
    static func excluded(from list: [Entry]) -> [AudioObjectID] {
        let own = Bundle.main.bundleIdentifier ?? ""
        let me = getpid()
        return list.filter { $0.pid == me || RecordingRules.excludedFromAllSound($0.bundleID, own: own) }.map(\.object)
    }

    /// One app: its own process and the processes that play its sound (RecordingRules.playsSoundFor:
    /// its helpers, and for FaceTime avconferenced, which plays FaceTime's calls).
    static func included(for source: MacCallSource, in list: [Entry]) -> [AudioObjectID] {
        guard let app = source.bundleID else { return [] }
        let chosen = RecordingRules.soundProcesses(app: app, pid: source.pid, in: list.map { (pid: $0.pid, bundleID: $0.bundleID) })
        return chosen.map { list[$0].object }
    }

    /// The processes the tap takes in (one app) or leaves out (all sound).
    static func tapList(for source: MacCallSource) -> [AudioObjectID] {
        let all = list()
        return source.bundleID == nil ? excluded(from: all) : included(for: source, in: all)
    }
}

/// Samples from the tap's real-time thread to the writer queue: one writer, one reader, a fixed
/// buffer allocated here. The counters use the acquire/release atomics of MacAudioAtomics.h.
final class MacSampleRing: @unchecked Sendable {
    private let capacity: Int
    private let mask: Int
    private let samples: UnsafeMutablePointer<Float>
    /// 0 written, 1 read, 2 sound heard since the last reset (a sample not 0), 3 paused,
    /// 4 samples dropped (full), 5 anchor sequence (odd while it changes), 6 the anchor's sample
    /// index, 7 its host time (the latest buffer's first sample), 8 any sound ever heard.
    private let counters: UnsafeMutablePointer<Int64>

    /// `capacity` is rounded up to a power of two.
    init(capacity: Int) {
        var size = 1
        while size < capacity { size <<= 1 }
        self.capacity = size
        mask = size - 1
        samples = .allocate(capacity: size)
        samples.initialize(repeating: 0, count: size)
        counters = .allocate(capacity: 9)
        counters.initialize(repeating: 0, count: 9)
    }

    deinit {
        samples.deallocate()
        counters.deallocate()
    }

    var heardSound: Bool { cms_atomic_load(counters + 2) != 0 }
    /// Call sound was heard at any time in this recording (never reset): the recording is a call.
    var everHeard: Bool { cms_atomic_load(counters + 8) != 0 }
    /// The silence watch starts again (after the device was rebuilt).
    func resetHeard() { cms_atomic_store(counters + 2, 0) }
    var dropped: Int64 { cms_atomic_load(counters + 4) }
    var readPosition: Int64 { cms_atomic_load(counters + 1) }
    func setPaused(_ paused: Bool) { cms_atomic_store(counters + 3, paused ? 1 : 0) }
    var isPaused: Bool { cms_atomic_load(counters + 3) != 0 }

    /// The real-time thread: copies the first channel of `frames` frames (`stride` samples apart)
    /// and notes the host time of the first (0: not known). Only reads and writes memory
    /// allocated in init.
    func write(_ source: UnsafePointer<Float>, frames: Int, stride: Int, hostTime: UInt64) {
        if cms_atomic_load(counters + 3) != 0 { return }
        let written = cms_atomic_load(counters)
        let read = cms_atomic_load(counters + 1)
        let room = capacity - Int(written - read)
        let count = frames < room ? frames : room
        var index = Int(written)
        var heard = false
        var i = 0
        while i < count {
            let sample = source[i * stride]
            if sample != 0 { heard = true }
            samples[index & mask] = sample
            index += 1
            i += 1
        }
        if count < frames { cms_atomic_store(counters + 4, cms_atomic_load(counters + 4) + Int64(frames - count)) }
        if heard && cms_atomic_load(counters + 2) == 0 { cms_atomic_store(counters + 2, 1) }
        if heard && cms_atomic_load(counters + 8) == 0 { cms_atomic_store(counters + 8, 1) }
        if count > 0 && hostTime != 0 {
            let sequence = cms_atomic_load(counters + 5)
            cms_atomic_store(counters + 5, sequence + 1)
            cms_atomic_store(counters + 6, written)
            cms_atomic_store(counters + 7, Int64(bitPattern: hostTime))
            cms_atomic_store(counters + 5, sequence + 2)
        }
        cms_atomic_store(counters, written + Int64(count))
    }

    /// The writer queue: the latest buffer's first sample index and host time, if known.
    func anchor() -> (index: Int64, hostTime: UInt64)? {
        for _ in 0..<4 {
            let before = cms_atomic_load(counters + 5)
            if before == 0 { return nil }
            if before & 1 != 0 { continue }
            let index = cms_atomic_load(counters + 6)
            let host = cms_atomic_load(counters + 7)
            if cms_atomic_load(counters + 5) == before { return (index, UInt64(bitPattern: host)) }
        }
        return nil
    }

    /// The writer queue: up to `max` samples into `target`; how many.
    func read(into target: UnsafeMutablePointer<Float>, max: Int) -> Int {
        let written = cms_atomic_load(counters)
        let read = cms_atomic_load(counters + 1)
        let count = min(Int(written - read), max)
        var index = Int(read)
        for i in 0..<count {
            target[i] = samples[index & mask]
            index += 1
        }
        cms_atomic_store(counters + 1, read + Int64(count))
        return count
    }
}

/// One CAF file of 16 kHz mono 16-bit linear PCM (RecordingStore.recordSettings), written from
/// mono float samples at any rate. Used on the writer queue only.
final class MacPCMWriter {
    private var file: AVAudioFile?
    private let output: AVAudioFormat
    private var input: AVAudioFormat?
    private var converter: AVAudioConverter?
    /// Frames written (at 16 kHz).
    private(set) var frames: Int64 = 0

    init(url: URL) throws {
        let file = try AVAudioFile(forWriting: url, settings: RecordingStore.recordSettings, commonFormat: .pcmFormatFloat32, interleaved: false)
        self.file = file
        output = file.processingFormat
    }

    var sampleRate: Double { output.sampleRate }

    func append(_ samples: UnsafePointer<Float>, count: Int, rate: Double) throws {
        guard count > 0, rate > 0, let file else { return }
        if input?.sampleRate != rate {
            input = AVAudioFormat(standardFormatWithSampleRate: rate, channels: 1)
            converter = input.flatMap { AVAudioConverter(from: $0, to: output) }
        }
        guard let input, let buffer = AVAudioPCMBuffer(pcmFormat: input, frameCapacity: AVAudioFrameCount(count)),
              let channel = buffer.floatChannelData?[0] else { return }
        channel.update(from: samples, count: count)
        buffer.frameLength = AVAudioFrameCount(count)
        if rate == output.sampleRate {
            try file.write(from: buffer)
            frames += Int64(count)
            return
        }
        let capacity = AVAudioFrameCount(Double(count) * output.sampleRate / rate) + 64
        guard let converter, let converted = AVAudioPCMBuffer(pcmFormat: output, frameCapacity: capacity) else { return }
        var given = false
        var failure: NSError?
        converter.convert(to: converted, error: &failure) { _, status in
            if given { status.pointee = .noDataNow; return nil }
            given = true
            status.pointee = .haveData
            return buffer
        }
        if let failure { throw failure }
        if converted.frameLength > 0 {
            try file.write(from: converted)
            frames += Int64(converted.frameLength)
        }
    }

    /// Silence, to keep the two channels in time.
    func appendSilence(frames count: Int64) throws {
        guard count > 0, let file, let buffer = AVAudioPCMBuffer(pcmFormat: output, frameCapacity: AVAudioFrameCount(min(count, 160_000))) else { return }
        var left = count
        while left > 0 {
            let part = AVAudioFrameCount(min(left, Int64(buffer.frameCapacity)))
            if let channel = buffer.floatChannelData?[0] { channel.update(repeating: 0, count: Int(part)) }
            buffer.frameLength = part
            try file.write(from: buffer)
            frames += Int64(part)
            left -= Int64(part)
        }
    }

    /// Pads to `target` frames when more than `slack` behind it.
    func pad(to target: Int64, slack: Int64) throws {
        if target - frames > slack { try appendSilence(frames: target - frames) }
    }

    /// Closes the file (AVAudioFile closes when let go).
    func close() { file = nil }
}

/// The writer queue: the microphone's samples (from AVAudioEngine's tap) and the call's (from the
/// ring) converted and written to their CAF files, on one timeline of host time (CM1).
final class MacCallWriter: @unchecked Sendable {
    let queue = DispatchQueue(label: "cms.recording.writer", qos: .userInitiated)
    let ring = MacSampleRing(capacity: 1 << 20)   // about 20 seconds at 48 kHz
    private var mic: MacPCMWriter?
    private var call: MacPCMWriter?
    private var timer: DispatchSourceTimer?
    private let scratchCount = 16_384
    private let scratch: UnsafeMutablePointer<Float>
    /// The tap's sample rate (set before each start of its device).
    private var tapRate: Double = 48_000
    /// The timeline: the host time a stretch of recording began (the start, each resume) and the
    /// frame both files were at then.
    private var segmentHost: UInt64 = 0
    private var segmentFrame: Int64 = 0
    /// The wall-clock time the stretch began: no padding goes past it plus 5 seconds, so a wrong
    /// host time can never fill the disk.
    private var segmentWall = Date()
    private var failed = false
    /// 20 ms: a file this far behind its place is padded.
    private let slack: Int64 = 320
    /// Told on the main queue: a file could not be written; the microphone's seconds so far.
    var onError: (@Sendable () -> Void)?
    /// The microphone's seconds written so far, and the loudest moment of its latest samples.
    var onMic: (@Sendable (Double, Float) -> Void)?

    init() {
        scratch = .allocate(capacity: scratchCount)
    }

    deinit { scratch.deallocate() }

    /// Both files, or neither (CL6: the microphone's is removed when the call's cannot be made).
    func open(micURL: URL, callURL: URL) -> Bool {
        queue.sync {
            do {
                mic = try MacPCMWriter(url: micURL)
                call = try MacPCMWriter(url: callURL)
                return true
            } catch {
                mic = nil
                call = nil
                try? FileManager.default.removeItem(at: micURL)
                try? FileManager.default.removeItem(at: callURL)
                return false
            }
        }
    }

    /// Takes the call's samples out of the ring ten times a second.
    func start() {
        queue.sync {
            guard timer == nil else { return }
            let t = DispatchSource.makeTimerSource(queue: queue)
            t.schedule(deadline: .now() + .milliseconds(100), repeating: .milliseconds(100))
            t.setEventHandler { [weak self] in self?.drain() }
            t.resume()
            timer = t
        }
    }

    /// A stretch of recording begins (the start, a resume) at `host`: both files are brought to
    /// the same length first, so the microphone can be padded too. Waited for, so it is done
    /// before the ring takes call sound again.
    func beginSegment(host: UInt64) {
        queue.sync { [self] in
            drain()
            guard let mic, let call, !failed else { return }
            let target = max(mic.frames, call.frames)
            do {
                try mic.pad(to: target, slack: 0)
                try call.pad(to: target, slack: 0)
            } catch {
                fail()
                return
            }
            segmentFrame = target
            segmentHost = host
            segmentWall = Date()
        }
    }

    /// The furthest a file may be padded to now: the stretch's start plus the wall-clock time
    /// since, plus 5 seconds.
    private func padLimit(rate: Double) -> Int64 {
        segmentFrame + Int64(((Date().timeIntervalSince(segmentWall) + 5) * rate).rounded())
    }

    /// Where a sample at `host` belongs on the timeline (nil: not known).
    private func place(of host: UInt64, rate: Double) -> Int64? {
        guard segmentHost != 0, host >= segmentHost else { return nil }
        let seconds = AVAudioTime.seconds(forHostTime: host) - AVAudioTime.seconds(forHostTime: segmentHost)
        return segmentFrame + Int64((seconds * rate).rounded())
    }

    func appendMic(_ samples: [Float], rate: Double, host: UInt64) {
        queue.async { [weak self] in
            guard let self, let mic = self.mic, !self.failed else { return }
            do {
                // A gap (the microphone restarted, its device changed) becomes silence.
                if host != 0, let at = self.place(of: host, rate: mic.sampleRate) {
                    try mic.pad(to: min(at, self.padLimit(rate: mic.sampleRate)), slack: self.slack)
                }
                try samples.withUnsafeBufferPointer { buffer in
                    if let base = buffer.baseAddress { try mic.append(base, count: buffer.count, rate: rate) }
                }
            } catch {
                self.fail()
                return
            }
            let seconds = Double(mic.frames) / mic.sampleRate
            self.onMic?(seconds, samples.reduce(0) { max($0, abs($1)) })
        }
    }

    /// The tap's device is (re)starting at `rate`: what is in the ring is written at the old rate first.
    func setTapRate(_ rate: Double) {
        queue.sync {
            drain()
            if rate > 0 { tapRate = rate }
        }
    }

    /// Whether call sound was heard (not only silence or padding): the recording is a call.
    var callRecorded: Bool { ring.everHeard }

    private func drain() {
        guard let call, !failed else { return }
        while true {
            let position = ring.readPosition
            let count = ring.read(into: scratch, max: scratchCount)
            guard count > 0 else { break }
            do {
                // The call's samples go where their host time puts them (after a start, a resume,
                // a rebuilt device or samples lost when the ring was full: silence before them).
                if let anchor = ring.anchor() {
                    let offset = Double(position - anchor.index) / tapRate
                    let host = AVAudioTime.seconds(forHostTime: anchor.hostTime) + offset
                    if host > 0, let at = place(of: AVAudioTime.hostTime(forSeconds: host), rate: call.sampleRate) {
                        try call.pad(to: min(at, padLimit(rate: call.sampleRate)), slack: slack)
                    }
                }
                try call.append(scratch, count: count, rate: tapRate)
            } catch {
                fail()
                return
            }
        }
    }

    private func fail() {
        guard !failed else { return }
        failed = true
        onError?()
    }

    /// Stops: the last samples written and both files closed. Waits until done (file work only).
    func finish() {
        queue.sync {
            timer?.cancel()
            timer = nil
            drain()
            mic?.close()
            call?.close()
            mic = nil
            call = nil
        }
    }
}

/// The tap and the private aggregate device that holds it, on their own serial queue. Nothing
/// here is waited for on the main thread (CL3).
final class MacTapCapture: @unchecked Sendable {
    private let queue = DispatchQueue(label: "cms.recording.tap", qos: .userInitiated)
    private let source: MacCallSource
    private let writer: MacCallWriter
    private var tap = AudioObjectID(kAudioObjectUnknown)
    private var tapDescription: CATapDescription?
    /// The processes last set on the tap successfully (CL2).
    private var appliedProcesses: [AudioObjectID] = []
    private var aggregate = AudioObjectID(kAudioObjectUnknown)
    private var procID: AudioDeviceIOProcID?
    /// The output device the aggregate was made around, and the rates it started with.
    private var outputDevice = AudioObjectID(kAudioObjectUnknown)
    private var startedTapRate: Double = 0
    private var startedOutputRate: Double = 0
    /// 4.48.3: the default output (where the call is heard) when it is not the clock, and the tap's own rate.
    private var heardDevice = AudioObjectID(kAudioObjectUnknown)
    private var startedHeardRate: Double = 0
    private var startedOwnTapRate: Double = 0
    private var systemListeners: [(AudioObjectPropertyAddress, AudioObjectPropertyListenerBlock)] = []
    private var deviceListeners: [(AudioObjectID, AudioObjectPropertyAddress, AudioObjectPropertyListenerBlock)] = []
    private var retry: DispatchWorkItem?
    private var reported: MacCallIssue?
    /// Stopped, and which Try again is the latest: set at once from any thread (4.48.3), so work
    /// queued behind a Core Audio call that is not answering (each waits 30 seconds) is skipped
    /// rather than run, one after another, after the recording stopped or after a newer Try again.
    private let flags = NSLock()
    private var stoppedFlag = false
    private var retryRound = 0
    private var stopped: Bool { flags.lock(); defer { flags.unlock() }; return stoppedFlag }
    /// Told on the main queue: why the call's sound is not recorded, or nil once it is again.
    var onIssue: (@Sendable (MacCallIssue?) -> Void)?
    /// Told on the main queue when the device was made again (the silence watch starts again).
    var onRebuilt: (@Sendable () -> Void)?

    init(source: MacCallSource, writer: MacCallWriter) {
        self.source = source
        self.writer = writer
    }

    private static func address(_ selector: AudioObjectPropertySelector, _ scope: AudioObjectPropertyScope = kAudioObjectPropertyScopeGlobal) -> AudioObjectPropertyAddress {
        AudioObjectPropertyAddress(mSelector: selector, mScope: scope, mElement: kAudioObjectPropertyElementMain)
    }

    /// Makes the tap (the first time, macOS asks for System Audio Recording permission) and
    /// starts it; for one app with no process playing sound yet, it waits for one (CM2).
    func start() {
        queue.async { [self] in
            guard !stopped else { return }
            listenSystem()
            makeTap()
        }
    }

    /// Try again: a new tap and device.
    func retryNow() {
        flags.lock(); retryRound += 1; let round = retryRound; flags.unlock()
        queue.async { [self] in
            flags.lock(); let latest = round == retryRound; flags.unlock()
            guard !stopped, latest else { return }
            retry?.cancel()
            destroyAggregate()
            destroyTap()
            reported = nil
            makeTap()
        }
    }

    /// The call is no longer recorded ("Carry on with the microphone only"), or the recording
    /// stops. Not waited for: the ring takes nothing more from now, and the tap is taken down on
    /// its own queue (it may be busy with macOS's permission question).
    func stop() {
        writer.ring.setPaused(true)
        flags.lock(); stoppedFlag = true; flags.unlock()
        queue.async { [self] in
            retry?.cancel()
            retry = nil
            for (address, block) in systemListeners {
                var where_ = address
                AudioObjectRemovePropertyListenerBlock(AudioObjectID(kAudioObjectSystemObject), &where_, queue, block)
            }
            systemListeners = []
            destroyAggregate()
            destroyTap()
        }
    }

    private func report(_ issue: MacCallIssue?) {
        guard issue != reported else { return }
        reported = issue
        let tell = onIssue
        DispatchQueue.main.async { tell?(issue) }
    }

    private func makeTap() {
        guard !stopped, tap == kAudioObjectUnknown else { return }
        let processes = MacAudioProcesses.tapList(for: source)
        // One app with nothing playing sound yet: the process-list listener makes the tap later.
        // Never reported as a refusal (the silence watch speaks if nothing comes).
        if source.bundleID != nil && processes.isEmpty { return }
        let description = source.bundleID == nil
            ? CATapDescription(monoGlobalTapButExcludeProcesses: processes)
            : CATapDescription(monoMixdownOfProcesses: processes)
        description.name = "Session recording"
        // The call is still heard as usual; the tap is this app's alone.
        description.muteBehavior = .unmuted
        description.isPrivate = true
        var created = AudioObjectID(kAudioObjectUnknown)
        guard AudioHardwareCreateProcessTap(description, &created) == noErr, created != kAudioObjectUnknown else {
            report(.startFailed)
            return
        }
        tap = created
        tapDescription = description
        appliedProcesses = processes
        if startAggregate() {
            report(nil)
        } else {
            // The tap is kept; Try again or a device change makes the device again.
            destroyAggregate()
            report(.startFailed)
        }
    }

    /// The aggregate device: the default output device (its clock) and the tap, private to this
    /// app. Not auto-started by the tap: the device runs from the start, so silence from the call
    /// is recorded as silence. The output device's own inputs (a headset's microphone) are left
    /// off (CH1), so a Bluetooth headset is not switched to its hands-free profile.
    ///
    /// 4.48.3: when the default output is Bluetooth, the Mac's built-in output is the clock instead
    /// (Self.clockDevice). The tap still takes the call's sound wherever it plays (the AirPods), and
    /// nothing is played on the speakers; but a device made around AirPods in their hands-free mode
    /// was found (2026-12-31) to leave every Core Audio call on it unanswered for 30 seconds and then
    /// fail, so the call was never recorded while the call itself went on.
    private func startAggregate() -> Bool {
        guard tap != kAudioObjectUnknown, let output = Self.clockDevice(),
              let outputUID = Self.string(output, kAudioDevicePropertyDeviceUID), let tapUID = Self.string(tap, kAudioTapPropertyUID) else { return false }
        let description: [String: Any] = [
            kAudioAggregateDeviceNameKey: "Session recording",
            kAudioAggregateDeviceUIDKey: UUID().uuidString,
            kAudioAggregateDeviceMainSubDeviceKey: outputUID,
            kAudioAggregateDeviceIsPrivateKey: true,
            kAudioAggregateDeviceIsStackedKey: false,
            kAudioAggregateDeviceTapAutoStartKey: false,
            kAudioAggregateDeviceSubDeviceListKey: [[kAudioSubDeviceUIDKey: outputUID]],
            kAudioAggregateDeviceTapListKey: [[kAudioSubTapUIDKey: tapUID, kAudioSubTapDriftCompensationKey: true]],
        ]
        var device = AudioObjectID(kAudioObjectUnknown)
        guard !stopped, AudioHardwareCreateAggregateDevice(description as CFDictionary, &device) == noErr, device != kAudioObjectUnknown else { return false }
        aggregate = device
        // Stopped while that call waited: nothing more is asked of a sound service that is slow to answer.
        guard !stopped else { return false }
        // The tap's stream is the aggregate's last input stream: its rate and format, as the
        // IOProc gets them (CH1), else the tap's own.
        guard let format = Self.lastInputFormat(device) ?? Self.tapFormat(tap), format.mFormatID == kAudioFormatLinearPCM,
              format.mFormatFlags & kAudioFormatFlagIsFloat != 0, format.mBitsPerChannel == 32, format.mSampleRate > 0 else { return false }
        writer.setTapRate(format.mSampleRate)
        // The real-time IOProc: only copies the last input buffer (the tap) into the ring with its
        // host time: no allocation, lock, file work or Objective-C call.
        let ring = writer.ring
        var proc: AudioDeviceIOProcID?
        let made = AudioDeviceCreateIOProcIDWithBlock(&proc, device, nil) { _, input, inputTime, _, _ in
            let buffers = UnsafeMutableAudioBufferListPointer(UnsafeMutablePointer(mutating: input))
            guard buffers.count > 0 else { return }
            let last = buffers[buffers.count - 1]
            guard let data = last.mData else { return }
            let channels = Int(max(1, last.mNumberChannels))
            let time = inputTime.pointee
            let host = time.mFlags.contains(.hostTimeValid) ? time.mHostTime : 0
            ring.write(data.assumingMemoryBound(to: Float.self), frames: Int(last.mDataByteSize) / (4 * channels), stride: channels, hostTime: host)
        }
        guard made == noErr, let proc else { return false }
        procID = proc
        guard !stopped else { return false }
        Self.useOnlyLastInput(device, proc)
        // Stopped while the calls above waited: not started (the caller takes the device down).
        guard !stopped, AudioDeviceStart(device, proc) == noErr else { return false }
        outputDevice = output
        startedTapRate = format.mSampleRate
        startedOutputRate = Self.nominalRate(output)
        // 4.48.3: the clock may not be the device the call plays on (a Bluetooth headset): that
        // one's rate, and the tap's own, are watched too (a headset changes rate as a call starts).
        heardDevice = Self.number(AudioObjectID(kAudioObjectSystemObject), kAudioHardwarePropertyDefaultOutputDevice) ?? output
        startedHeardRate = Self.nominalRate(heardDevice)
        startedOwnTapRate = Self.tapFormat(tap)?.mSampleRate ?? 0
        listenDevice(output)
        return true
    }

    /// Takes the device down: stop, the IOProc, the aggregate device (the tap stays).
    private func destroyAggregate() {
        for (object, address, block) in deviceListeners {
            var where_ = address
            AudioObjectRemovePropertyListenerBlock(object, &where_, queue, block)
        }
        deviceListeners = []
        if aggregate != kAudioObjectUnknown, let procID { AudioDeviceStop(aggregate, procID) }
        if aggregate != kAudioObjectUnknown, let procID { AudioDeviceDestroyIOProcID(aggregate, procID) }
        procID = nil
        if aggregate != kAudioObjectUnknown { AudioHardwareDestroyAggregateDevice(aggregate) }
        aggregate = kAudioObjectUnknown
    }

    /// The tap, after its device (reverse order: stop, IOProc, aggregate device, tap).
    private func destroyTap() {
        destroyAggregate()
        if tap != kAudioObjectUnknown { AudioHardwareDestroyProcessTap(tap) }
        tap = kAudioObjectUnknown
        tapDescription = nil
        appliedProcesses = []
    }

    /// The default output changed (headphones plugged in), or its rate or the tap's format did:
    /// the device is made again around the tap, which is kept. If that fails it is tried again
    /// after half a second and after 2 seconds, then on the next change of output (CH2).
    private func rebuild(attempt: Int = 0) {
        guard !stopped else { return }
        retry?.cancel()
        retry = nil
        guard tap != kAudioObjectUnknown else { makeTap(); return }
        destroyAggregate()
        if startAggregate() {
            report(nil)
            let tell = onRebuilt
            DispatchQueue.main.async { tell?() }
            return
        }
        destroyAggregate()
        guard attempt < 2 else {
            report(.deviceChanged(retrying: false))
            return
        }
        report(.deviceChanged(retrying: true))
        let work = DispatchWorkItem { [weak self] in self?.rebuild(attempt: attempt + 1) }
        retry = work
        queue.asyncAfter(deadline: .now() + (attempt == 0 ? 0.5 : 2), execute: work)
    }

    /// Apps started or quit (or VoiceOver did): the processes taken in or left out are found again;
    /// a tap waiting for its app's first sound is made.
    private func processesChanged() {
        guard !stopped else { return }
        guard tap != kAudioObjectUnknown, let description = tapDescription else { makeTap(); return }
        let processes = MacAudioProcesses.tapList(for: source)
        guard processes != appliedProcesses, !(source.bundleID != nil && processes.isEmpty) else { return }
        description.processes = processes
        var where_ = Self.address(kAudioTapPropertyDescription)
        var object = description
        let status = withUnsafeMutablePointer(to: &object) {
            AudioObjectSetPropertyData(tap, &where_, 0, nil, UInt32(MemoryLayout<CATapDescription>.size), $0)
        }
        if status == noErr { appliedProcesses = processes } else { description.processes = appliedProcesses }
    }

    private func listenSystem() {
        guard systemListeners.isEmpty else { return }
        let system = AudioObjectID(kAudioObjectSystemObject)
        let output: AudioObjectPropertyListenerBlock = { [weak self] _, _ in self?.rebuild() }
        let processes: AudioObjectPropertyListenerBlock = { [weak self] _, _ in self?.processesChanged() }
        for (selector, block) in [(kAudioHardwarePropertyDefaultOutputDevice, output), (kAudioHardwarePropertyProcessObjectList, processes)] {
            var where_ = Self.address(selector)
            if AudioObjectAddPropertyListenerBlock(system, &where_, queue, block) == noErr {
                systemListeners.append((where_, block))
            }
        }
    }

    /// CH1: a change of the tap's format, or of the output's or the aggregate's sample rate.
    private func listenDevice(_ output: AudioObjectID) {
        let changed: AudioObjectPropertyListenerBlock = { [weak self] _, _ in self?.formatMayHaveChanged() }
        var watched = [(tap, kAudioTapPropertyFormat), (output, kAudioDevicePropertyNominalSampleRate),
                       (aggregate, kAudioDevicePropertyNominalSampleRate)]
        if heardDevice != output { watched.append((heardDevice, kAudioDevicePropertyNominalSampleRate)) }
        for (object, selector) in watched {
            var where_ = Self.address(selector)
            if AudioObjectAddPropertyListenerBlock(object, &where_, queue, changed) == noErr {
                deviceListeners.append((object, where_, changed))
            }
        }
    }

    /// Made again only when a rate really changed (the notice can come for other reasons).
    private func formatMayHaveChanged() {
        guard !stopped, aggregate != kAudioObjectUnknown else { return }
        let tapRate = (Self.lastInputFormat(aggregate) ?? Self.tapFormat(tap))?.mSampleRate ?? 0
        if tapRate != startedTapRate || Self.nominalRate(outputDevice) != startedOutputRate
            || Self.nominalRate(heardDevice) != startedHeardRate || (Self.tapFormat(tap)?.mSampleRate ?? 0) != startedOwnTapRate { rebuild() }
    }

    private static func nominalRate(_ device: AudioObjectID) -> Double {
        var where_ = address(kAudioDevicePropertyNominalSampleRate)
        var rate: Float64 = 0
        var size = UInt32(MemoryLayout<Float64>.size)
        return AudioObjectGetPropertyData(device, &where_, 0, nil, &size, &rate) == noErr ? rate : 0
    }

    /// Only the aggregate's last input stream (the tap) is used by the IOProc
    /// (kAudioDevicePropertyIOProcStreamUsage); the others give it no buffer.
    private static func useOnlyLastInput(_ device: AudioObjectID, _ proc: AudioDeviceIOProcID) {
        var where_ = address(kAudioDevicePropertyIOProcStreamUsage, kAudioObjectPropertyScopeInput)
        var size: UInt32 = 0
        guard AudioObjectGetPropertyDataSize(device, &where_, 0, nil, &size) == noErr,
              Int(size) >= MemoryLayout<AudioHardwareIOProcStreamUsage>.size,
              let flagsOffset = MemoryLayout<AudioHardwareIOProcStreamUsage>.offset(of: \.mStreamIsOn) else { return }
        let raw = UnsafeMutableRawPointer.allocate(byteCount: Int(size), alignment: MemoryLayout<AudioHardwareIOProcStreamUsage>.alignment)
        defer { raw.deallocate() }
        raw.initializeMemory(as: UInt8.self, repeating: 0, count: Int(size))
        let usage = raw.bindMemory(to: AudioHardwareIOProcStreamUsage.self, capacity: 1)
        usage.pointee.mIOProc = unsafeBitCast(proc, to: UnsafeMutableRawPointer.self)
        guard AudioObjectGetPropertyData(device, &where_, 0, nil, &size, raw) == noErr else { return }
        let count = Int(usage.pointee.mNumberStreams)
        guard count > 1, flagsOffset + count * MemoryLayout<UInt32>.size <= Int(size) else { return }
        let flags = (raw + flagsOffset).assumingMemoryBound(to: UInt32.self)
        for i in 0..<count { flags[i] = i == count - 1 ? 1 : 0 }
        _ = AudioObjectSetPropertyData(device, &where_, 0, nil, size, raw)
    }

    /// The aggregate's clock: the default output, or the Mac's built-in output when the default is
    /// Bluetooth and the Mac has one (4.48.3).
    private static func clockDevice() -> AudioObjectID? {
        guard let output = defaultOutputDevice() else { return nil }
        guard let transport = number(output, kAudioDevicePropertyTransportType), RecordingRules.isBluetooth(transport: transport) else { return output }
        return builtInOutputDevice() ?? output
    }

    /// The first output device whose transport is built-in (the Mac's speakers or headphone jack).
    private static func builtInOutputDevice() -> AudioObjectID? {
        let system = AudioObjectID(kAudioObjectSystemObject)
        var where_ = address(kAudioHardwarePropertyDevices)
        var size: UInt32 = 0
        guard AudioObjectGetPropertyDataSize(system, &where_, 0, nil, &size) == noErr, size > 0 else { return nil }
        var devices = [AudioObjectID](repeating: 0, count: Int(size) / MemoryLayout<AudioObjectID>.size)
        guard AudioObjectGetPropertyData(system, &where_, 0, nil, &size, &devices) == noErr else { return nil }
        return devices.first { device in
            guard number(device, kAudioDevicePropertyTransportType) == kAudioDeviceTransportTypeBuiltIn else { return false }
            var streams = address(kAudioDevicePropertyStreams, kAudioObjectPropertyScopeOutput)
            var streamSize: UInt32 = 0
            return AudioObjectGetPropertyDataSize(device, &streams, 0, nil, &streamSize) == noErr && streamSize > 0
        }
    }

    private static func number(_ object: AudioObjectID, _ selector: AudioObjectPropertySelector) -> UInt32? {
        var where_ = address(selector)
        var found: UInt32 = 0
        var size = UInt32(MemoryLayout<UInt32>.size)
        return AudioObjectGetPropertyData(object, &where_, 0, nil, &size, &found) == noErr ? found : nil
    }

    private static func defaultOutputDevice() -> AudioObjectID? {
        var where_ = address(kAudioHardwarePropertyDefaultOutputDevice)
        var device = AudioDeviceID(kAudioObjectUnknown)
        var size = UInt32(MemoryLayout<AudioDeviceID>.size)
        guard AudioObjectGetPropertyData(AudioObjectID(kAudioObjectSystemObject), &where_, 0, nil, &size, &device) == noErr,
              device != kAudioObjectUnknown else { return nil }
        return device
    }

    private static func string(_ object: AudioObjectID, _ selector: AudioObjectPropertySelector) -> String? {
        var where_ = address(selector)
        var value: Unmanaged<CFString>?
        var size = UInt32(MemoryLayout<Unmanaged<CFString>?>.size)
        let status = withUnsafeMutablePointer(to: &value) { AudioObjectGetPropertyData(object, &where_, 0, nil, &size, $0) }
        guard status == noErr, let value else { return nil }
        return value.takeRetainedValue() as String
    }

    private static func tapFormat(_ tap: AudioObjectID) -> AudioStreamBasicDescription? {
        var where_ = address(kAudioTapPropertyFormat)
        var format = AudioStreamBasicDescription()
        var size = UInt32(MemoryLayout<AudioStreamBasicDescription>.size)
        guard AudioObjectGetPropertyData(tap, &where_, 0, nil, &size, &format) == noErr, format.mSampleRate > 0 else { return nil }
        return format
    }

    /// The virtual format of the device's last input stream.
    private static func lastInputFormat(_ device: AudioObjectID) -> AudioStreamBasicDescription? {
        var where_ = address(kAudioDevicePropertyStreams, kAudioObjectPropertyScopeInput)
        var size: UInt32 = 0
        guard AudioObjectGetPropertyDataSize(device, &where_, 0, nil, &size) == noErr, size >= UInt32(MemoryLayout<AudioStreamID>.size) else { return nil }
        var streams = [AudioStreamID](repeating: 0, count: Int(size) / MemoryLayout<AudioStreamID>.size)
        guard AudioObjectGetPropertyData(device, &where_, 0, nil, &size, &streams) == noErr, let last = streams.last else { return nil }
        var formatWhere = address(kAudioStreamPropertyVirtualFormat)
        var format = AudioStreamBasicDescription()
        var formatSize = UInt32(MemoryLayout<AudioStreamBasicDescription>.size)
        guard AudioObjectGetPropertyData(last, &formatWhere, 0, nil, &formatSize, &format) == noErr, format.mSampleRate > 0 else { return nil }
        return format
    }
}

/// A call recorded on the Mac: the microphone (channel 1) and the call's sound (channel 2), each
/// in its own CAF file. SessionRecorder drives it as it drives AVAudioRecorder.
@MainActor
final class MacCallRecorder: SessionAudioSource {
    /// The microphone's file: the recording's own CAF file (RecordingStore.cafURL).
    let url: URL
    let callURL: URL
    let source: MacCallSource
    private(set) var currentTime: TimeInterval = 0
    /// The microphone or a file failed: SessionRecorder stops and keeps what was recorded.
    var onFailure: (() -> Void)?
    /// Why the call's sound is not recorded, or nil when it is.
    var onCallIssue: ((MacCallIssue?) -> Void)?
    /// Whether the call plays from speakers, so the microphone also picks it up (said when the
    /// recording starts and when the sound output changes).
    var onSpeakers: ((Bool) -> Void)?

    private enum State { case ready, recording, paused, stopped }
    private var state = State.ready
    private let writer = MacCallWriter()
    private var capture: MacTapCapture?
    private var engine: AVAudioEngine?
    private var engineObserver: NSObjectProtocol?
    /// The loudest moment since takePeak().
    private var micPeak: Float = 0
    /// The microphone is being started again after the sound device changed; which tries are
    /// current (a newer change starts them afresh).
    private var restartRound = 0
    /// The engine's microphone is being listened to (not after a device change left none).
    private var micTapped = false
    /// The microphone's name as last used, to say when it changes while recording.
    private var micName: String?
    /// 4.48.3: the engine's input was set to the Mac's own microphone (not the default one).
    private var ownMicrophone = false
    private var silenceTimer: Timer?
    /// The silence watch's own clock (6): seconds recorded by the clock (not the microphone),
    /// not counting pauses or sleep; when it (re)started; when call sound was last heard.
    private var watchSeconds: TimeInterval = 0
    private var watchTick: Date?
    private var silenceFrom: TimeInterval = 0
    private var lastHeard: TimeInterval?
    /// The chosen app quit (said once; the recording stays on that app, which may come back).
    private var appObserver: NSObjectProtocol?
    private var saidAppClosed = false
    private var callDropped = false
    /// From the tap (start, device changes) and from the silence watch.
    private var tapIssue: MacCallIssue?
    private var silenceIssue: MacCallIssue?
    private var shown: MacCallIssue?

    init(micURL: URL, callURL: URL, source: MacCallSource) {
        url = micURL
        self.callURL = callURL
        self.source = source
    }

    /// The files and the microphone made ready; false if either cannot be.
    func prepare() -> Bool {
        guard writer.open(micURL: url, callURL: callURL) else { return false }
        writer.onError = { [weak self] in
            DispatchQueue.main.async { MainActor.assumeIsolated { self?.failed() } }
        }
        writer.onMic = { [weak self] seconds, peak in
            DispatchQueue.main.async {
                MainActor.assumeIsolated {
                    guard let self else { return }
                    self.currentTime = seconds
                    self.micPeak = max(self.micPeak, peak)
                }
            }
        }
        MacMicrophone.shared.allowOwn()
        guard let made = makeEngine() else { writer.finish(); return false }
        engine = made
        return true
    }

    /// Starts (or goes on after a pause). On a resume the microphone starts first, and the call's
    /// sound is taken again only once it has (CH3): if it cannot start, nothing is recorded and it
    /// stays paused.
    func record() -> Bool {
        switch state {
        case .paused:
            // The microphone went while paused: a new engine for the one there is now.
            // 4.48.3: or the microphone a call is taken from is no longer this engine's.
            if let old = engine, !micTapped || !Self.hasMicrophone(old.inputNode) || !engineHasCallMicrophone(old), !replaceEngine() { return false }
            guard let engine else { return false }
            writer.beginSegment(host: mach_absolute_time())
            guard (try? engine.start()) != nil else { return false }
            writer.ring.setPaused(false)
            state = .recording
            return true
        case .ready:
            writer.beginSegment(host: mach_absolute_time())
            guard startMicrophone() else { writer.finish(); return false }
            writer.start()
            state = .recording
            startCapture()
            onSpeakers?(MacSoundOutput.playsFromSpeakers)
            return true
        case .recording:
            return true
        case .stopped:
            return false
        }
    }

    func takePeak() -> Float {
        defer { micPeak = 0 }
        return micPeak
    }

    func pause() {
        guard state == .recording else { return }
        writer.ring.setPaused(true)
        engine?.pause()
        state = .paused
    }

    /// Stops and closes both files: the tap taken down on its own queue (stop, IOProc, aggregate
    /// device, tap; not waited for), the microphone stopped, the last samples written.
    func stop() {
        guard state != .stopped else { return }
        state = .stopped
        restartRound += 1
        silenceTimer?.invalidate()
        silenceTimer = nil
        if let appObserver { NSWorkspace.shared.notificationCenter.removeObserver(appObserver) }
        appObserver = nil
        capture?.stop()
        capture = nil
        if let engineObserver { NotificationCenter.default.removeObserver(engineObserver) }
        engineObserver = nil
        engine?.inputNode.removeTap(onBus: 0)
        engine?.stop()
        engine = nil
        writer.finish()
    }

    /// Call sound was heard in this recording: it is a call (one rule: a call if and only if).
    var callHeard: Bool { writer.callRecorded }

    /// The call's sound is no longer recorded; the microphone goes on. Whether call sound was
    /// heard (then it is kept and the recording stays a call; silence alone becomes the room).
    @discardableResult
    func dropCallSound() -> Bool {
        callDropped = true
        silenceTimer?.invalidate()
        silenceTimer = nil
        capture?.stop()
        capture = nil
        tapIssue = nil
        silenceIssue = nil
        shown = nil
        return writer.callRecorded
    }

    /// Try again: a new tap; the silence watch starts again.
    func retryCallSound() {
        guard state == .recording || state == .paused, !callDropped else { return }
        tapIssue = nil
        silenceIssue = nil
        show()
        if let capture { capture.retryNow() } else { startCapture() }
        writer.ring.resetHeard()
        startSilenceCheck()
    }

    // MARK: The microphone

    /// AVAudioEngine's input only, as macOS gives it; nil with no microphone. Its first channel
    /// goes to the writer queue.
    ///
    /// Never voice processing (echo cancellation) here. It takes over the sound device that the
    /// call and VoiceOver are playing on: on a real call it turned every other app's sound down (to 18% as
    /// it started, 63% at best after that, with ducking at its least) and stopped the call app's and
    /// VoiceOver's sound while it started. A call must sound the same recorded or not; the cost is
    /// that a call played from speakers is also picked up by the microphone (headphones are advised
    /// then). The output is not used either. A Bluetooth headset's own microphone still puts that
    /// headset into its hands-free quality whoever opens it, so it is warned of (MacMicrophone).
    private func makeEngine() -> AVAudioEngine? {
        // 4.48.3: the Mac's own microphone when the default is a Bluetooth headset's (MacMicrophone),
        // set before the input's format is read. Only the input is used, so no sound device is made
        // around the headset's output and the headset stays at full quality. If it cannot be set,
        // or is not kept, the default microphone is used and said to be (MacMicrophone.ownRefused).
        MacMicrophone.shared.refresh()
        var engine = AVAudioEngine()
        ownMicrophone = false
        if let device = MacMicrophone.shared.callDevice {
            if Self.use(device, for: engine) {
                ownMicrophone = true
            } else {
                MacMicrophone.shared.refuseOwn()
                engine = AVAudioEngine()
            }
        }
        guard Self.hasMicrophone(engine.inputNode) else { return nil }
        installMicTap(engine.inputNode)
        engine.prepare()
        return engine
    }

    /// The device the engine's input is taken from, or nil if it cannot be asked.
    private static func inputDevice(of engine: AVAudioEngine) -> AudioObjectID? {
        guard let unit = engine.inputNode.audioUnit else { return nil }
        var device = AudioObjectID(kAudioObjectUnknown)
        var size = UInt32(MemoryLayout<AudioObjectID>.size)
        guard AudioUnitGetProperty(unit, kAudioOutputUnitProperty_CurrentDevice, kAudioUnitScope_Global, 0, &device, &size) == noErr else { return nil }
        return device
    }

    /// Sets the engine's input to this device (not set again when it already is, so no change is
    /// reported for nothing). True only when the engine then really has it and reads it at the
    /// device's own sample rate: a format left over from another device would stop the app when
    /// the tap is installed.
    private static func use(_ device: AudioObjectID, for engine: AVAudioEngine) -> Bool {
        guard let unit = engine.inputNode.audioUnit else { return false }
        if inputDevice(of: engine) != device {
            var wanted = device
            guard AudioUnitSetProperty(unit, kAudioOutputUnitProperty_CurrentDevice, kAudioUnitScope_Global, 0, &wanted, UInt32(MemoryLayout<AudioObjectID>.size)) == noErr,
                  inputDevice(of: engine) == device else { return false }
        }
        let format = engine.inputNode.outputFormat(forBus: 0)
        let rate = MacMicrophone.sampleRate(device)
        return format.channelCount > 0 && format.sampleRate > 0 && (rate <= 0 || abs(format.sampleRate - rate) < 1)
    }

    /// No input device gives a format of no channels, and a tap on that stops the app.
    private static func hasMicrophone(_ input: AVAudioInputNode) -> Bool {
        let format = input.outputFormat(forBus: 0)
        return format.channelCount > 0 && format.sampleRate > 0
    }

    private func installMicTap(_ input: AVAudioInputNode) {
        let writer = self.writer
        micTapped = true
        input.installTap(onBus: 0, bufferSize: 4096, format: nil) { buffer, time in
            // AVAudioEngine's tap is not the real-time thread: the samples are copied here and
            // written on the writer queue, with their host time (CM1).
            guard let channel = buffer.floatChannelData?[0], buffer.frameLength > 0 else { return }
            writer.appendMic(Array(UnsafeBufferPointer(start: channel, count: Int(buffer.frameLength))), rate: buffer.format.sampleRate,
                             host: time.isHostTimeValid ? time.hostTime : 0)
        }
    }

    private func startMicrophone() -> Bool {
        guard let engine, (try? engine.start()) != nil else { return false }
        MacMicrophone.shared.refresh()
        micName = MacMicrophone.shared.callName
        // 4.48.3: the consent question said the Mac's own microphone; it could not be used.
        if MacMicrophone.shared.ownRefused, let name = micName {
            announceQueued(RecordingRules.macOwnMicrophoneRefused(name))
        }
        watchEngine()
        return true
    }

    /// The input device changed (a headset plugged in): the microphone is started again; the
    /// time it missed becomes silence by its host time.
    private func watchEngine() {
        if let engineObserver { NotificationCenter.default.removeObserver(engineObserver) }
        engineObserver = NotificationCenter.default.addObserver(forName: .AVAudioEngineConfigurationChange, object: engine, queue: .main) { [weak self] _ in
            MainActor.assumeIsolated { self?.restartMicrophone() }
        }
    }

    /// A headset being plugged in or turned on can change the device several times over a few
    /// seconds, with no microphone in between: it is tried at once, then for 10 seconds
    /// (RecordingRules.microphoneRetryDelays), and only then is the recording stopped and kept.
    private func restartMicrophone() {
        guard state == .recording || state == .paused else { return }
        restartRound += 1
        tryMicrophone(round: restartRound, attempt: 0)
    }

    private func tryMicrophone(round: Int, attempt: Int) {
        guard round == restartRound, state == .recording || state == .paused else { return }
        if microphoneRestarted(newEngine: attempt > 0) {
            guard state == .recording else { return }
            let waited = RecordingRules.microphoneRetryDelays.prefix(attempt).reduce(0, +)
            MacMicrophone.shared.refresh()
            let name = MacMicrophone.shared.callName
            if let name, name != micName {
                announceQueued((waited >= 2 ? RecordingRules.microphoneBack + " " : "")
                               + RecordingRules.microphoneChangedMessage(name, bluetooth: MacMicrophone.shared.callBluetooth))
            } else if waited >= 2 {
                announceQueued(RecordingRules.microphoneBack)
            }
            micName = name
            return
        }
        guard attempt < RecordingRules.microphoneRetryDelays.count else {
            // While paused nothing is lost: Resume tries again, and says so if it cannot.
            if state == .recording { failed() }
            return
        }
        DispatchQueue.main.asyncAfter(deadline: .now() + RecordingRules.microphoneRetryDelays[attempt]) { [weak self] in
            MainActor.assumeIsolated { self?.tryMicrophone(round: round, attempt: attempt + 1) }
        }
    }

    /// Whether the microphone is there and, unless paused, running again. A later try uses a new
    /// engine: one made before the change can keep the old device's format.
    private func microphoneRestarted(newEngine: Bool) -> Bool {
        // 4.48.3: the microphone a call is taken from is found again (a headset connected during
        // the call makes its microphone the default): the Mac's own is set again on this engine,
        // and a new engine is made when that fails or when the default is wanted again.
        MacMicrophone.shared.refresh()
        let wanted = MacMicrophone.shared.callDevice
        if newEngine || (wanted == nil && ownMicrophone) {
            guard replaceEngine() else { return false }
        } else {
            guard let engine else { return false }
            engine.inputNode.removeTap(onBus: 0)
            micTapped = false
            if let wanted {
                guard Self.use(wanted, for: engine) else { return replaceEngine() && (state != .recording || (try? self.engine?.start()) != nil) }
                ownMicrophone = true
            }
            guard Self.hasMicrophone(engine.inputNode) else { return false }
            installMicTap(engine.inputNode)
        }
        guard state == .recording else { return true }
        return (try? engine?.start()) != nil
    }

    /// The engine records from the microphone a call is taken from now (MacMicrophone.callDevice).
    private func engineHasCallMicrophone(_ engine: AVAudioEngine) -> Bool {
        MacMicrophone.shared.refresh()
        guard let wanted = MacMicrophone.shared.callDevice else { return !ownMicrophone }
        return ownMicrophone && Self.inputDevice(of: engine) == wanted
    }

    private func replaceEngine() -> Bool {
        guard let made = makeEngine() else { return false }
        engine?.inputNode.removeTap(onBus: 0)
        engine?.stop()
        engine = made
        watchEngine()
        return true
    }

    // MARK: The call's sound

    private func failed() {
        guard state != .stopped else { return }
        onFailure?()
    }

    private func startCapture() {
        let capture = MacTapCapture(source: source, writer: writer)
        capture.onIssue = { [weak self] issue in
            MainActor.assumeIsolated { self?.tapIssueChanged(issue) }
        }
        capture.onRebuilt = { [weak self] in
            MainActor.assumeIsolated { self?.rebuilt() }
        }
        self.capture = capture
        capture.start()
        startSilenceCheck()
        watchChosenApp()
    }

    /// 7: the chosen app quit: said once. The recording stays on that app (its processes may come
    /// back); All sound is never started by itself.
    private func watchChosenApp() {
        guard appObserver == nil, let bundleID = source.bundleID else { return }
        let name = source.name
        appObserver = NSWorkspace.shared.notificationCenter.addObserver(forName: NSWorkspace.didTerminateApplicationNotification, object: nil, queue: .main) { [weak self] note in
            let app = note.userInfo?[NSWorkspace.applicationUserInfoKey] as? NSRunningApplication
            guard app?.bundleIdentifier == bundleID else { return }
            MainActor.assumeIsolated {
                guard let self, self.state != .stopped, !self.callDropped, !self.saidAppClosed else { return }
                self.saidAppClosed = true
                announceQueued(RecordingRules.appClosedMessage(name))
            }
        }
    }

    private func tapIssueChanged(_ issue: MacCallIssue?) {
        guard state != .stopped, !callDropped else { return }
        tapIssue = issue
        show()
    }

    /// CM3: after the device was made again, silence is watched for again.
    private func rebuilt() {
        guard state != .stopped, !callDropped else { return }
        writer.ring.resetHeard()
        silenceIssue = nil
        show()
        startSilenceCheck()
        onSpeakers?(MacSoundOutput.playsFromSpeakers)
    }

    /// The silence watch, every 2 seconds and for the whole recording (6): no call sound for 20
    /// seconds of recording at the start is "No call sound yet" (the microphone only offered after
    /// 60); call sound heard and then none for 60 seconds is "Call sound stopped being recorded".
    /// Each clears when call sound is heard. Time is the clock's while recording.
    private func startSilenceCheck() {
        silenceTimer?.invalidate()
        silenceFrom = watchSeconds
        lastHeard = nil
        watchTick = Date()
        let timer = Timer(timeInterval: 2, repeats: true) { [weak self] _ in
            MainActor.assumeIsolated { self?.checkSilence() }
        }
        RunLoop.main.add(timer, forMode: .common)
        silenceTimer = timer
    }

    private func checkSilence() {
        let now = Date()
        // At most 3 seconds a tick, so sleep is not counted; pauses are not counted either.
        if state == .recording, let tick = watchTick { watchSeconds += min(3, max(0, now.timeIntervalSince(tick))) }
        watchTick = now
        guard state == .recording, !callDropped else { return }
        if writer.ring.heardSound {
            writer.ring.resetHeard()
            lastHeard = watchSeconds
            silenceIssue = nil
            show()
            return
        }
        if let heard = lastHeard {
            if watchSeconds - heard >= Double(RecordingRules.silentDropSeconds) {
                silenceIssue = .stoppedHearing
                show()
            }
            return
        }
        let silent = watchSeconds - silenceFrom
        if silent >= Double(RecordingRules.silentCallSeconds) {
            silenceIssue = .silent(offerMicrophoneOnly: silent >= Double(RecordingRules.silentDropSeconds))
            show()
        }
    }

    /// A fault comes before silence.
    private func show() {
        let issue = tapIssue ?? silenceIssue
        guard issue != shown else { return }
        shown = issue
        onCallIssue?(issue)
    }
}

/// Where the Mac plays its sound. Only asks Core Audio; changes nothing.
enum MacSoundOutput {
    /// The default output is a loudspeaker (RecordingRules.playsFromSpeakers).
    static var playsFromSpeakers: Bool {
        guard let transport = value(defaultOutput, kAudioDevicePropertyTransportType, kAudioObjectPropertyScopeGlobal) else { return false }
        return RecordingRules.playsFromSpeakers(transport: transport,
                                                dataSource: value(defaultOutput, kAudioDevicePropertyDataSource, kAudioObjectPropertyScopeOutput))
    }

    private static var defaultOutput: AudioObjectID {
        value(AudioObjectID(kAudioObjectSystemObject), kAudioHardwarePropertyDefaultOutputDevice, kAudioObjectPropertyScopeGlobal)
            ?? AudioObjectID(kAudioObjectUnknown)
    }

    private static func value(_ object: AudioObjectID, _ selector: AudioObjectPropertySelector, _ scope: AudioObjectPropertyScope) -> UInt32? {
        var where_ = AudioObjectPropertyAddress(mSelector: selector, mScope: scope, mElement: kAudioObjectPropertyElementMain)
        var found: UInt32 = 0
        var size = UInt32(MemoryLayout<UInt32>.size)
        return AudioObjectGetPropertyData(object, &where_, 0, nil, &size, &found) == noErr ? found : nil
    }
}

/// The Mac's microphone: the default input in System Settings, Sound, which a room recording uses.
/// A call uses it too, except that when it is a Bluetooth headset's own microphone and the Mac has
/// a microphone of its own, the call is recorded from the Mac's (4.48.3): opening the headset's
/// microphone drops everything heard in it, the call and VoiceOver included, to phone-call quality,
/// and the call's sound device made around a headset in that state was found to stop answering
/// (2026-12-31, AirPods and Remote Incident Manager). Only asks Core Audio; changes nothing and opens nothing.
@MainActor final class MacMicrophone: ObservableObject {
    static let shared = MacMicrophone()
    @Published private(set) var name: String?
    @Published private(set) var bluetooth = false
    /// The Mac's own (built-in) microphone, when it has one.
    @Published private(set) var builtInName: String?
    private(set) var builtInDevice = AudioObjectID(kAudioObjectUnknown)

    /// The Mac's own microphone could not be used for the call being recorded (said, and the
    /// default one is used and warned of); a new recording tries it afresh.
    @Published private(set) var ownRefused = false
    func refuseOwn() { if !ownRefused { ownRefused = true } }
    func allowOwn() { if ownRefused { ownRefused = false } }

    /// The device a call's microphone is taken from instead of the default, or nil for the default.
    var callDevice: AudioObjectID? { bluetooth && !ownRefused && builtInDevice != AudioObjectID(kAudioObjectUnknown) ? builtInDevice : nil }
    /// The name of the microphone a call is recorded from.
    var callName: String? { callDevice != nil ? builtInName : name }
    /// A call's microphone is a Bluetooth headset's (the Mac has no microphone of its own).
    var callBluetooth: Bool { bluetooth && callDevice == nil }

    private static func address(_ selector: AudioObjectPropertySelector) -> AudioObjectPropertyAddress {
        AudioObjectPropertyAddress(mSelector: selector, mScope: kAudioObjectPropertyScopeGlobal, mElement: kAudioObjectPropertyElementMain)
    }

    private init() {
        refresh()
        var where_ = Self.address(kAudioHardwarePropertyDefaultInputDevice)
        AudioObjectAddPropertyListenerBlock(AudioObjectID(kAudioObjectSystemObject), &where_, .main) { [weak self] _, _ in
            MainActor.assumeIsolated { self?.refresh() }
        }
    }

    func refresh() {
        let device = Self.number(AudioObjectID(kAudioObjectSystemObject), kAudioHardwarePropertyDefaultInputDevice) ?? AudioObjectID(kAudioObjectUnknown)
        let found = device == AudioObjectID(kAudioObjectUnknown) ? nil : Self.text(device, kAudioObjectPropertyName)
        let blue = Self.number(device, kAudioDevicePropertyTransportType).map { RecordingRules.isBluetooth(transport: $0) } ?? false
        if name != found { name = found }
        if bluetooth != blue { bluetooth = blue }
        let own = Self.builtInMicrophone()
        builtInDevice = own?.id ?? AudioObjectID(kAudioObjectUnknown)
        if builtInName != own?.name { builtInName = own?.name }
    }

    /// The first input device whose transport is built-in (a MacBook's or an iMac's microphone).
    private static func builtInMicrophone() -> (id: AudioObjectID, name: String)? {
        var where_ = address(kAudioHardwarePropertyDevices)
        var size: UInt32 = 0
        let system = AudioObjectID(kAudioObjectSystemObject)
        guard AudioObjectGetPropertyDataSize(system, &where_, 0, nil, &size) == noErr, size > 0 else { return nil }
        var devices = [AudioObjectID](repeating: 0, count: Int(size) / MemoryLayout<AudioObjectID>.size)
        guard AudioObjectGetPropertyData(system, &where_, 0, nil, &size, &devices) == noErr else { return nil }
        for device in devices where number(device, kAudioDevicePropertyTransportType) == kAudioDeviceTransportTypeBuiltIn {
            var streams = AudioObjectPropertyAddress(mSelector: kAudioDevicePropertyStreams, mScope: kAudioObjectPropertyScopeInput, mElement: kAudioObjectPropertyElementMain)
            var streamSize: UInt32 = 0
            guard AudioObjectGetPropertyDataSize(device, &streams, 0, nil, &streamSize) == noErr, streamSize > 0,
                  let found = text(device, kAudioObjectPropertyName) else { continue }
            return (device, found)
        }
        return nil
    }

    private static func number(_ object: AudioObjectID, _ selector: AudioObjectPropertySelector) -> UInt32? {
        var where_ = address(selector)
        var found: UInt32 = 0
        var size = UInt32(MemoryLayout<UInt32>.size)
        return AudioObjectGetPropertyData(object, &where_, 0, nil, &size, &found) == noErr ? found : nil
    }

    /// A device's sample rate, or 0 when it cannot be asked.
    static func sampleRate(_ device: AudioObjectID) -> Double {
        var where_ = address(kAudioDevicePropertyNominalSampleRate)
        var rate: Float64 = 0
        var size = UInt32(MemoryLayout<Float64>.size)
        return AudioObjectGetPropertyData(device, &where_, 0, nil, &size, &rate) == noErr ? rate : 0
    }

    private static func text(_ object: AudioObjectID, _ selector: AudioObjectPropertySelector) -> String? {
        var where_ = address(selector)
        var value: Unmanaged<CFString>?
        var size = UInt32(MemoryLayout<Unmanaged<CFString>?>.size)
        let status = withUnsafeMutablePointer(to: &value) { AudioObjectGetPropertyData(object, &where_, 0, nil, &size, $0) }
        guard status == noErr, let found = value?.takeRetainedValue() as String?, !found.isEmpty else { return nil }
        return found
    }
}

/// System Settings, Privacy & Security, Screen & System Audio Recording, at System Audio
/// Recording Only (the Privacy_AudioCapture anchor of System Settings' Privacy & Security
/// extension; Privacy_ScreenCapture is the screen part).
enum MacPrivacySettings {
    static let systemAudioURL = URL(string: "x-apple.systempreferences:com.apple.preference.security?Privacy_AudioCapture")!

    /// System Settings, Sound (its Input is where the microphone is chosen).
    static let soundURL = URL(string: "x-apple.systempreferences:com.apple.Sound-Settings.extension")!

    @MainActor static func openSound() {
        NSWorkspace.shared.open(soundURL)
    }

    @MainActor static func openSystemAudio() {
        NSWorkspace.shared.open(systemAudioURL)
    }
}
