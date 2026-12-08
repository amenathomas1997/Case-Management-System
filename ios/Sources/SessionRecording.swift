import SwiftUI
import AVFoundation
import Combine
import CryptoKit
import Speech

// 4.40.0: record a session on the iPhone and turn it into a case note. The speech is turned into
// text ON THIS iPHONE ONLY (SpeechAnalyzer/SpeechTranscriber on iOS 26 and later; on iOS 16 to 25
// SFSpeechRecognizer with requiresOnDeviceRecognition). The audio never leaves the phone: it is
// kept in Application Support/Recordings (file protection completeUnlessOpen, not backed up) for
// the server's keep_days (30), then deleted. Only the transcript TEXT goes to the AI, through the
// note generator, when the staff member chooses Generate. Consent is confirmed every time.

/// The server's settings for recording (me.recording, 4.40.0); nil from an older server.
struct RecordingSettings: Decodable, Equatable {
    let enabled: Bool
    let spokenNotice: Bool
    let keepDays: Int
    /// Days a recording is kept until the server says (RecordingRules.defaultKeepDays reads it).
    static let defaultKeepDays = 30
    private enum CodingKeys: String, CodingKey { case enabled, spokenNotice, keepDays }
    init(enabled: Bool, spokenNotice: Bool, keepDays: Int) {
        self.enabled = enabled; self.spokenNotice = spokenNotice; self.keepDays = keepDays
    }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        enabled = (try? c.decode(Bool.self, forKey: .enabled)) ?? false
        spokenNotice = (try? c.decode(Bool.self, forKey: .spokenNotice)) ?? true
        let days = (try? c.decode(Int.self, forKey: .keepDays)) ?? Self.defaultKeepDays
        keepDays = days > 0 ? days : Self.defaultKeepDays
    }
}

/// A note's recording as the server returns it with notes (4.40.0). `summary` is the website's
/// own sentence ("Drafted from a session recording made in the … on …"), shown as it is.
struct NoteRecording: Decodable {
    let recordedAt: String?
    let durationSeconds: Int?
    let consentConfirmedAt: String?
    let spokenNotice: Bool?
    let app: String?
    let recordedByName: String?
    let summary: String?
}

/// recording_consent's reply: when the server noted the confirmation (its own time).
struct RecordingConsentReply: Decodable {
    let ok: Bool
    let confirmedAt: String?
}

/// ai_condense_transcript's reply (C1): one part of a long transcript, condensed.
struct CondensedPartReply: Decodable {
    let ok: Bool
    let text: String
}

// MARK: - Pure rules (compiled and run by tests/ios_api_regression.py)

enum RecordingRules {
    /// The longest recording (6 hours); add_note refuses longer.
    static let maxSeconds = 6 * 3600
    /// Each part handed to SFSpeechRecognizer (iOS 16-25) is at most this long…
    static let partSeconds = 50.0
    /// …cut at the quietest moment in its last 3 seconds, measured in blocks of a tenth of a second.
    static let quietSearchSeconds = 3.0
    static let quietBlockSeconds = 0.1
    /// Until the server says (me.recording.keep_days).
    static let defaultKeepDays = RecordingSettings.defaultKeepDays
    /// Free space (F5): uncompressed audio takes about 115 MB an hour while recording, so 800 MB to
    /// start (6 hours, with room to spare), and a clean stop below 150 MB (room to convert it).
    static let minStartBytes: Int64 = 800_000_000
    static let minGoOnBytes: Int64 = 150_000_000
    static let noSpaceMessage = Platform.onDevice("There isn't enough free space on this iPhone to record. Free up space and try again.")
    /// A transcript longer than this goes to the AI in condensed parts first (C1).
    static let plainLimit = 20_000
    static let condensePartChars = 18_000
    static let maxCondenseParts = 20
    /// The Record session label (F6): one inline sentence with VoiceOver, no extra stop.
    static func recordLabel(voiceOver: Bool) -> String {
        voiceOver ? "Record session (with VoiceOver, wear headphones so its speech isn't recorded)" : "Record session"
    }
    static let tooLongMessage = "That recording is too long to turn into one note. Split the session into shorter recordings."
    /// The app's own fixed phrases, taken out of a transcript if the microphone heard them (I-f).
    /// "This session is being recorded for case notes." stays: it documents the notice.
    static let ownPhrases = ["Recording paused. Choose Resume to go on.", "Recording paused. Choose Resume to go on",
                             "Recording started.", "Recording started"]

    /// "YYYY-MM-DD HH:MM:SS" in the site's time zone, as add_note's recording fields take it.
    static func siteTimestamp(_ date: Date, zone: TimeZone) -> String {
        let f = DateFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.calendar = Calendar(identifier: .gregorian)
        f.timeZone = zone
        f.dateFormat = "yyyy-MM-dd HH:mm:ss"
        return f.string(from: date)
    }

    /// Whether a recording started at `startedAt` is past the days it is kept.
    static func isExpired(startedAt: Date, now: Date, keepDays: Int) -> Bool {
        now.timeIntervalSince(startedAt) >= Double(max(1, keepDays)) * 86_400
    }

    /// Days until it is deleted, a part day counted as a day (a new one: keepDays; 0 once due).
    static func daysLeft(startedAt: Date, now: Date, keepDays: Int) -> Int {
        let left = Double(max(1, keepDays)) * 86_400 - now.timeIntervalSince(startedAt)
        return left <= 0 ? 0 : Int((left / 86_400).rounded(.up))
    }

    /// Root-mean-square loudness of each block of `blockSize` samples.
    static func rmsBlocks(_ samples: [Float], blockSize: Int) -> [Float] {
        guard blockSize > 0 else { return [] }
        var out: [Float] = []
        var i = 0
        while i < samples.count {
            let end = min(samples.count, i + blockSize)
            var sum: Float = 0
            for j in i..<end { sum += samples[j] * samples[j] }
            out.append((sum / Float(end - i)).squareRoot())
            i = end
        }
        return out
    }

    /// Where the part starting at `start` ends (exclusive): the end of the file when at most 50
    /// seconds are left; otherwise the middle of the quietest block among `quietBlocks` (the last
    /// 3 seconds of the 50-second window), never past the window. No loudness known: the window's end.
    static func partEnd(start: Int64, total: Int64, sampleRate: Double, quietBlocks: [Float], blockFrames: Int64) -> Int64 {
        let window = max(1, Int64((sampleRate * partSeconds).rounded(.down)))
        if total - start <= window { return total }
        let limit = start + window
        guard blockFrames > 0, let quietest = quietBlocks.indices.min(by: { quietBlocks[$0] < quietBlocks[$1] }) else { return limit }
        let searchStart = limit - Int64(quietBlocks.count) * blockFrames
        let cut = searchStart + Int64(quietest) * blockFrames + blockFrames / 2
        return min(limit, max(start + 1, cut))
    }

    /// The duration kept: the longer of the recorder's own time and the wall clock while recording.
    static func recordedDuration(recorderSeconds: Double, wallSeconds: Double) -> Int {
        let best = max(recorderSeconds.isFinite ? recorderSeconds : 0, wallSeconds.isFinite ? wallSeconds : 0)
        return max(1, min(maxSeconds, Int(best.rounded())))
    }

    /// A recording that was not stopped cleanly (the app closed): its length from the audio file,
    /// or the last minute saved when the file says less.
    static func recoveredDuration(frames: Int64, sampleRate: Double, saved: Int) -> Int {
        let fromFile = sampleRate > 0 ? Int(Double(max(0, frames)) / sampleRate) : 0
        return max(1, min(maxSeconds, max(saved, fromFile)))
    }

    /// Enough free space to start a recording / to go on with one.
    static func enoughToStart(_ available: Int64?) -> Bool { available.map { $0 >= minStartBytes } ?? true }
    static func enoughToGoOn(_ available: Int64?) -> Bool { available.map { $0 >= minGoOnBytes } ?? true }

    /// recording_consent's refusals that stop a recording starting (I-k): 403, 404 and 422 only.
    static func consentRefuses(status: Int) -> Bool { [403, 404, 422].contains(status) }

    /// Where me.recording is kept for the app opening offline (I-j): per server and user.
    static func settingsKey(server: String, user: Int) -> String { "recordingSettings|\(server)|\(user)" }

    /// Whether the transcript is condensed in parts before the note is drafted (C1).
    static func needsCondensing(_ text: String) -> Bool { text.unicodeScalars.count > plainLimit }

    /// A long transcript in parts of at most `maxChars` characters: each cut after the last sentence
    /// or line end in the second half of its window, else at the last space, else at the limit.
    static func splitTranscript(_ text: String, maxChars: Int = condensePartChars) -> [String] {
        let s = Array(text.unicodeScalars)
        func isSpace(_ c: Unicode.Scalar) -> Bool { CharacterSet.whitespacesAndNewlines.contains(c) }
        func piece(_ a: Int, _ b: Int) -> String {
            var v = String.UnicodeScalarView()
            v.append(contentsOf: s[a..<b])
            return String(v).trimmingCharacters(in: .whitespacesAndNewlines)
        }
        var out: [String] = []
        var start = 0
        while start < s.count {
            while start < s.count, isSpace(s[start]) { start += 1 }
            if start >= s.count { break }
            if s.count - start <= maxChars { out.append(piece(start, s.count)); break }
            let windowEnd = start + maxChars
            let half = start + maxChars / 2
            var cut: Int?
            var i = windowEnd - 1
            while i >= half {
                let c = s[i]
                if c == "\n" || ((c == "." || c == "!" || c == "?") && isSpace(s[i + 1])) { cut = i + 1; break }
                i -= 1
            }
            if cut == nil {
                i = windowEnd - 1
                while i > start { if s[i] == " " { cut = i; break }; i -= 1 }
            }
            let end = cut ?? windowEnd
            out.append(piece(start, end))
            start = end
        }
        return out.filter { !$0.isEmpty }
    }

    /// The key finished condensed parts are kept under: the SHA-256 of the transcript sent.
    static func transcriptKey(_ text: String) -> String {
        SHA256.hash(data: Data(text.utf8)).map { String(format: "%02x", $0) }.joined()
    }

    /// "Condensing the recording, part N of M…"
    static func condensingStatus(part: Int, of parts: Int) -> String { "Condensing the recording, part \(part) of \(parts)…" }

    /// A transcript without the app's own phrases the microphone may have picked up.
    static func removingOwnPhrases(_ text: String) -> String {
        var t = text
        for phrase in ownPhrases { t = t.replacingOccurrences(of: phrase, with: "", options: .caseInsensitive) }
        t = t.replacingOccurrences(of: "[ \\t]{2,}", with: " ", options: .regularExpression)
        return t.trimmingCharacters(in: .whitespacesAndNewlines)
    }

    /// "1 hour 5 minutes", "2 hours", "12 minutes", "under a minute" (as the website words it).
    static func durationWords(_ seconds: Int) -> String {
        let total = max(0, seconds)
        let h = total / 3600, m = (total % 3600) / 60
        if h == 0 && m == 0 { return "under a minute" }
        var parts: [String] = []
        if h > 0 { parts.append("\(h) hour\(h == 1 ? "" : "s")") }
        if m > 0 { parts.append("\(m) minute\(m == 1 ? "" : "s")") }
        return parts.joined(separator: " ")
    }

    /// Said once when a recording stops.
    static func stoppedMessage(_ seconds: Int) -> String { "Recording stopped, " + durationWords(seconds) }

    /// The recording panel's time as VoiceOver reads it when focused (it is not announced).
    static func elapsedLabel(_ seconds: Int, paused: Bool) -> String {
        (paused ? "Recording paused, " : "Recording, ") + durationWords(seconds)
    }

    /// The time shown on the panel: "0:12:34".
    static func clock(_ seconds: Int) -> String {
        let s = max(0, seconds)
        return String(format: "%d:%02d:%02d", s / 3600, (s % 3600) / 60, s % 60)
    }

    /// The transcript after any typed text, with a blank line between.
    static func appending(_ transcript: String, to existing: String) -> String {
        let typed = existing.trimmingCharacters(in: .whitespacesAndNewlines)
        let text = transcript.trimmingCharacters(in: .whitespacesAndNewlines)
        if typed.isEmpty { return text }
        if text.isEmpty { return existing }
        return typed + "\n\n" + text
    }

    /// The parts of a transcript joined with one space, empty parts left out.
    static func joinParts(_ parts: [String]) -> String {
        parts.map { $0.trimmingCharacters(in: .whitespacesAndNewlines) }.filter { !$0.isEmpty }.joined(separator: " ")
    }

    /// The language the speech is in: Spanish (United States) when the phone's first language is
    /// Spanish, otherwise English (United States).
    static func speechLocale(preferred: [String]) -> String {
        (preferred.first ?? "en").lowercased().hasPrefix("es") ? "es-US" : "en-US"
    }

    /// The confirmation time sent with the note: the server's when it answered, else the phone's.
    /// Never after the recording started (a phone clock behind the server's would otherwise make
    /// add_note refuse it); both are in the site format, so they compare as text.
    static func consentTime(server: String?, local: String, recordedAt: String) -> String {
        let chosen = (server?.count == 19 ? server! : local)
        return chosen > recordedAt ? recordedAt : chosen
    }
}

// MARK: - Settings kept for opening offline (I-j)

enum RecordingSettingsCache {
    /// me.recording and whether the AI draft feature was on, for this server and user.
    static func save(_ settings: RecordingSettings?, draft: Bool, server: String, user: Int) {
        let key = RecordingRules.settingsKey(server: server, user: user)
        guard user > 0 else { return }
        guard let settings else { UserDefaults.standard.removeObject(forKey: key); return }
        UserDefaults.standard.set(["enabled": settings.enabled, "spoken_notice": settings.spokenNotice,
                                   "keep_days": settings.keepDays, "draft": draft], forKey: key)
    }

    static func load(server: String, user: Int) -> (settings: RecordingSettings, draft: Bool)? {
        guard user > 0, let kept = UserDefaults.standard.dictionary(forKey: RecordingRules.settingsKey(server: server, user: user)),
              let data = try? JSONSerialization.data(withJSONObject: kept) else { return nil }
        let d = JSONDecoder()
        d.keyDecodingStrategy = .convertFromSnakeCase
        guard let settings = try? d.decode(RecordingSettings.self, from: data) else { return nil }
        return (settings, kept["draft"] as? Bool ?? false)
    }
}

extension API {
    /// Record session may be started: the server allows it and the AI draft feature is there (I-h),
    /// as last known for this server and user when the app opened offline (I-j).
    /// Never on the Mac in 4.41.0 (no Record session there; 4.42.0 brings recording to the Mac).
    var recordingAllowed: Bool { !Platform.isMac && recording?.enabled == true && recordingDraft }
}

// MARK: - Storage

/// What is kept beside a recording's audio (<uuid>.json).
struct RecordingMeta: Codable, Identifiable, Equatable {
    var id: String
    var owner: Int
    var server: String
    var clientId: Int
    var clientName: String
    var trackId: Int?
    var sessionId: Int?
    /// When the recording started, in the site format (sent as recorded_at).
    var recordedAt: String
    /// The same moment, for working out when it is deleted.
    var startedAt: Date
    var durationSeconds: Int
    var consentConfirmedAt: String
    var spokenNotice: Bool
    var transcript: String?
    /// The transcript covers the whole recording; false after Stop, a time limit or background
    /// time ending (the text so far is kept, and "Turn the whole recording into text again" offered).
    var transcriptComplete: Bool?
    /// The note drafted from it was saved (or kept offline to send), and its id when known (C4).
    var noteSaved: Bool = false
    var noteId: Int?
    /// Stopped cleanly; false while recording (I-a: a recording left unfinished is recovered at launch).
    var finished: Bool?
    /// It was not stopped cleanly: the app closed while recording.
    var closedEarly: Bool?
    /// Condensed parts (C1), kept for Try again: valid for the transcript with this SHA-256.
    var condensedKey: String?
    var condensedParts: [String]?

    /// Only part of the recording is text.
    var transcriptPartial: Bool { transcript != nil && transcriptComplete == false }

    /// add_note's `recording` object (S6).
    var notePayload: [String: Any] {
        ["recorded_at": recordedAt, "duration_seconds": max(1, min(durationSeconds, RecordingRules.maxSeconds)),
         "consent_confirmed_at": consentConfirmedAt, "spoken_notice": spokenNotice]
    }
}

/// The recordings kept on this iPhone: Application Support/Recordings/<uuid>.caf and <uuid>.json,
/// protected completeUnlessOpen (a recording carries on with the phone locked) and excluded from
/// backups. Never uploaded. Recorded as uncompressed audio in a CAF file, which stays readable if
/// the app is closed mid-recording (fixed-size packets); converted to AAC (<uuid>.m4a) once it
/// has stopped, and the CAF file deleted when the AAC file opens (F5).
enum RecordingStore {
    static let keepDaysKey = "recordingKeepDays"
    /// What is recorded into (crash-safe), and what it is kept as.
    static let audioExtension = "caf"
    static let keptExtension = "m4a"
    /// 16 kHz mono 16-bit linear PCM: about 115 MB an hour.
    static let recordSettings: [String: Any] = [
        AVFormatIDKey: Int(kAudioFormatLinearPCM),
        AVSampleRateKey: 16_000,
        AVNumberOfChannelsKey: 1,
        AVLinearPCMBitDepthKey: 16,
        AVLinearPCMIsFloatKey: false,
        AVLinearPCMIsBigEndianKey: false,
    ]
    /// The kept copy: AAC mono, about 11 MB an hour.
    static let keptSettings: [String: Any] = [
        AVFormatIDKey: Int(kAudioFormatMPEG4AAC),
        AVSampleRateKey: 16_000,
        AVNumberOfChannelsKey: 1,
        AVEncoderBitRateKey: 24_000,
    ]

    static var directory: URL {
        FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appendingPathComponent("Recordings", isDirectory: true)
    }

    /// The folder, made and protected if it is not there yet.
    @discardableResult
    static func prepareDirectory() -> URL {
        let dir = directory
        try? FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true,
                                                 attributes: [.protectionKey: FileProtectionType.completeUnlessOpen])
        protect(dir)
        return dir
    }

    static func cafURL(_ id: String) -> URL { directory.appendingPathComponent(id + "." + audioExtension) }
    static func m4aURL(_ id: String) -> URL { directory.appendingPathComponent(id + "." + keptExtension) }
    /// The recording to play or turn into text: the AAC copy once made, else the CAF file.
    static func audioURL(_ id: String) -> URL {
        let kept = m4aURL(id)
        return FileManager.default.fileExists(atPath: kept.path) ? kept : cafURL(id)
    }
    static func metaURL(_ id: String) -> URL { directory.appendingPathComponent(id + ".json") }

    /// File protection completeUnlessOpen and no backup, on a file or the folder.
    static func protect(_ url: URL) {
        try? FileManager.default.setAttributes([.protectionKey: FileProtectionType.completeUnlessOpen], ofItemAtPath: url.path)
        var target = url
        var values = URLResourceValues()
        values.isExcludedFromBackup = true
        try? target.setResourceValues(values)
    }

    /// Free space for important use on this iPhone's storage; nil when it cannot be read.
    static func availableBytes() -> Int64? {
        let home = URL(fileURLWithPath: NSHomeDirectory())
        return (try? home.resourceValues(forKeys: [.volumeAvailableCapacityForImportantUsageKey]))?.volumeAvailableCapacityForImportantUsage
    }

    /// Writes the metadata (a new file, so it works with the phone locked too).
    static func save(_ meta: RecordingMeta) {
        prepareDirectory()
        let encoder = JSONEncoder()
        encoder.dateEncodingStrategy = .secondsSince1970
        guard let data = try? encoder.encode(meta) else { return }
        let url = metaURL(meta.id)
        try? data.write(to: url, options: [.atomic, .completeFileProtectionUnlessOpen])
        protect(url)
    }

    static func load(_ id: String) -> RecordingMeta? {
        guard let data = try? Data(contentsOf: metaURL(id)) else { return nil }
        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .secondsSince1970
        return try? decoder.decode(RecordingMeta.self, from: data)
    }

    /// This account's recordings, newest first.
    static func all(owner: Int) -> [RecordingMeta] {
        let names = (try? FileManager.default.contentsOfDirectory(atPath: directory.path)) ?? []
        return names.filter { $0.hasSuffix(".json") }
            .compactMap { load(String($0.dropLast(5))) }
            .filter { $0.owner == owner && FileManager.default.fileExists(atPath: audioURL($0.id).path) }
            .sorted { $0.startedAt > $1.startedAt }
    }

    static func delete(_ id: String) {
        try? FileManager.default.removeItem(at: cafURL(id))
        try? FileManager.default.removeItem(at: m4aURL(id))
        try? FileManager.default.removeItem(at: metaURL(id))
    }

    /// The days a recording is kept: the server's, or the last one it said, or 30.
    static var keepDays: Int {
        let kept = UserDefaults.standard.integer(forKey: keepDaysKey)
        return kept > 0 ? kept : RecordingRules.defaultKeepDays
    }

    /// A recording the app closed during (I-a, F5): its length from the CAF file, marked "stopped
    /// when the app closed", and converted to AAC like any other; a CAF file left from a stopped
    /// recording whose conversion did not finish is converted too. At launch and on coming back to
    /// the front (the files can only be read with the phone unlocked); never the one being made now.
    @MainActor static func recoverUnfinished() {
        #if os(iOS)
        guard UIApplication.shared.isProtectedDataAvailable else { return }
        #endif
        let active = SessionRecorder.current?.activeId
        let fm = FileManager.default
        let names = (try? fm.contentsOfDirectory(atPath: directory.path)) ?? []
        for name in names where name.hasSuffix(".json") {
            let id = String(name.dropLast(5))
            guard id != active, var meta = load(id) else { continue }
            if meta.finished == false {
                if let file = try? AVAudioFile(forReading: cafURL(id)) {
                    meta.durationSeconds = RecordingRules.recoveredDuration(frames: file.length, sampleRate: file.fileFormat.sampleRate,
                                                                            saved: meta.durationSeconds)
                } else {
                    meta.durationSeconds = max(1, meta.durationSeconds)
                }
                meta.finished = true
                meta.closedEarly = true
                save(meta)
            }
            if fm.fileExists(atPath: cafURL(id).path) { convertWhenReady(id) }
        }
    }

    /// Conversions to AAC under way, by recording id.
    @MainActor private static var conversions: [String: Task<Void, Never>] = [:]

    /// Converts a stopped recording's CAF file to AAC once the phone is unlocked, in background
    /// time that ends (and stops the conversion, leaving the CAF file for next time) if it runs out.
    @MainActor static func convertWhenReady(_ id: String) {
        guard conversions[id] == nil, FileManager.default.fileExists(atPath: cafURL(id).path) else { return }
        let time = BackgroundTime()
        conversions[id] = Task { @MainActor in
            defer { conversions[id] = nil; time.end() }
            do { try await waitForProtectedData() } catch { return }
            time.begin("Saving a recording") { conversions[id]?.cancel() }
            let caf = cafURL(id), m4a = m4aURL(id)
            let converted = await convertToAAC(from: caf, to: m4a)
            // Deleted (or every recording removed) meanwhile: nothing is left behind.
            guard FileManager.default.fileExists(atPath: metaURL(id).path) else {
                try? FileManager.default.removeItem(at: caf)
                try? FileManager.default.removeItem(at: m4a)
                return
            }
            if converted {
                protect(m4a)
                try? FileManager.default.removeItem(at: caf)
            } else {
                try? FileManager.default.removeItem(at: m4a)
            }
        }
    }

    /// Waits for a conversion under way (the text is made from the kept copy).
    @MainActor static func finishConversion(_ id: String) async {
        await conversions[id]?.value
    }

    /// The CAF file written out as AAC, then opened again to check it holds the same length
    /// (within a second). Off the main thread; stops when its task is cancelled.
    nonisolated static func convertToAAC(from source: URL, to target: URL) async -> Bool {
        try? FileManager.default.removeItem(at: target)
        guard let input = try? AVAudioFile(forReading: source), input.length > 0 else { return false }
        let frames = input.length
        let rate = input.fileFormat.sampleRate
        do {
            try writeAAC(input, to: target)
            let check = try AVAudioFile(forReading: target)
            let kept = Double(check.length) / check.fileFormat.sampleRate
            return check.length > 0 && abs(kept - Double(frames) / rate) < 1
        } catch {
            return false
        }
    }

    /// Writes in 10-second pieces; the output file is closed when this returns.
    nonisolated private static func writeAAC(_ input: AVAudioFile, to target: URL) throws {
        let format = input.processingFormat
        let output = try AVAudioFile(forWriting: target, settings: keptSettings,
                                     commonFormat: format.commonFormat, interleaved: format.isInterleaved)
        let chunk = AVAudioFrameCount(max(1, format.sampleRate * 10))
        guard let buffer = AVAudioPCMBuffer(pcmFormat: format, frameCapacity: chunk) else { throw CancellationError() }
        while input.framePosition < input.length {
            if Task.isCancelled { throw CancellationError() }
            try input.read(into: buffer, frameCount: chunk)
            if buffer.frameLength == 0 { break }
            try output.write(from: buffer)
        }
    }

    /// Deletes recordings older than the days they are kept (at launch and on coming back to the
    /// foreground). A recording still being made is left alone.
    @MainActor static func sweep(now: Date = Date()) {
        let days = keepDays
        let active = SessionRecorder.current?.activeId
        let fm = FileManager.default
        let names = (try? fm.contentsOfDirectory(atPath: directory.path)) ?? []
        for name in names {
            let url = directory.appendingPathComponent(name)
            let id = (name as NSString).deletingPathExtension
            if id == active { continue }
            let started = load(id)?.startedAt
                ?? (try? fm.attributesOfItem(atPath: url.path))?[.creationDate] as? Date
                ?? now
            if RecordingRules.isExpired(startedAt: started, now: now, keepDays: days) {
                try? fm.removeItem(at: url)
            }
        }
    }

    /// Every recording on this iPhone: signing out, a lost-phone wipe and a different server.
    @MainActor static func removeAll() {
        SessionRecorder.current?.abandon()
        try? FileManager.default.removeItem(at: directory)
    }

    static func count(owner: Int) -> Int { all(owner: owner).count }

    /// Every recording on this iPhone, every account's (signing out and a different server remove them all).
    static func countAll() -> Int {
        let names = (try? FileManager.default.contentsOfDirectory(atPath: directory.path)) ?? []
        return Set(names.filter { $0.hasSuffix("." + audioExtension) || $0.hasSuffix("." + keptExtension) }
            .map { ($0 as NSString).deletingPathExtension }).count
    }

    /// Waits until protected files can be read again (the phone unlocked); cancellable (I-c).
    @MainActor static func waitForProtectedData() async throws {
        #if os(iOS)
        while !UIApplication.shared.isProtectedDataAvailable {
            try await Task.sleep(nanoseconds: 1_000_000_000)
        }
        #endif
    }
}

/// Background time that always ends: when the work finishes, or when iOS says time is up (F4),
/// after telling the work to stop.
@MainActor final class BackgroundTime {
    #if os(macOS)
    // The Mac does not suspend an app in the background (4.41.0; recording comes to the Mac in 4.42.0).
    func begin(_ name: String, onExpiry: @escaping @MainActor () -> Void) {}
    func end() {}
    #else
    private var id: UIBackgroundTaskIdentifier = .invalid

    func begin(_ name: String, onExpiry: @escaping @MainActor () -> Void) {
        end()
        id = UIApplication.shared.beginBackgroundTask(withName: name) {
            MainActor.assumeIsolated {
                onExpiry()
                self.end()
            }
        }
    }

    func end() {
        guard id != .invalid else { return }
        UIApplication.shared.endBackgroundTask(id)
        id = .invalid
    }
    #endif
}

// MARK: - Recording

/// The seconds recorded so far, published on its own so only the recording panel redraws.
@MainActor final class RecordingClock: ObservableObject {
    @Published var seconds = 0
}

/// Records one session to 16 kHz mono 16-bit audio in a CAF file with AVAudioRecorder (converted
/// to AAC once stopped). Pauses (never resumes by
/// itself) on an interruption, stops at 6 hours or when space runs out, and keeps going with the
/// phone locked (UIBackgroundModes audio).
@MainActor final class SessionRecorder: NSObject, ObservableObject {
    enum Phase: Equatable { case idle, notice, recording, paused, stopped }
    enum StopReason { case staff, limit, failed, noSpace, cancelled, couldNotStart }

    /// The recorder making a recording now, so removing every recording can stop it first.
    static weak var current: SessionRecorder?

    @Published private(set) var phase: Phase = .idle
    /// Goes up each time a recording really starts (VoiceOver moves to Stop then).
    @Published private(set) var startedCount = 0
    let clock = RecordingClock()
    private(set) var meta: RecordingMeta?
    private var recorder: AVAudioRecorder?
    /// Made and ready, waiting for "Recording started" to be said before record() (I-f).
    private var pending: AVAudioRecorder?
    private var pendingWait: Task<Void, Never>?
    private var timer: Timer?
    private let synth = AVSpeechSynthesizer()
    private var noticeFallback: Task<Void, Never>?
    private var observers: [NSObjectProtocol] = []
    private var interrupted = false
    /// Paused by a call or Siri (said again when the app comes back to the front).
    private var pausedByInterruption = false
    /// "Recording paused…" already said for this interruption (F9: once each).
    private var pausedSaid = false
    /// The last whole minute whose length was saved (F8).
    private var lastSavedMinute = 0
    /// Wall-clock time spent recording (I-b), so a recorder that loses time does not shorten it.
    private var wallBefore: TimeInterval = 0
    private var segmentStart: Date?
    /// Told when the recording stops, with what was kept.
    var onStop: ((RecordingMeta, StopReason) -> Void)?

    var activeId: String? { phase == .idle || phase == .stopped ? nil : meta?.id }
    var isActive: Bool { phase == .notice || phase == .recording || phase == .paused }

    private var wallSeconds: TimeInterval { wallBefore + (segmentStart.map { Date().timeIntervalSince($0) } ?? 0) }
    private var seconds: Int { RecordingRules.recordedDuration(recorderSeconds: recorder?.currentTime ?? 0, wallSeconds: wallSeconds) }

    override init() {
        super.init()
        synth.delegate = self
    }

    /// Starts: the spoken notice first when asked for, then the recording.
    func begin(_ newMeta: RecordingMeta, spokenNotice: Bool) throws {
        #if os(iOS)
        let session = AVAudioSession.sharedInstance()
        // The ordinary mode (F6): voice processing could quieten the client's own voice. The app's
        // own phrases are kept out by waiting for them and taking them out of the text; with
        // VoiceOver, headphones keep its speech out (the Record session label says so). A headset's
        // microphone works (Bluetooth hands-free).
        try session.setCategory(.playAndRecord, mode: .default, options: [.allowBluetoothHFP, .defaultToSpeaker])
        try session.setActive(true)
        #endif
        meta = newMeta
        lastSavedMinute = 0
        wallBefore = 0
        segmentStart = nil
        SessionRecorder.current = self
        watchSession()
        phase = .notice
        if spokenNotice {
            let u = AVSpeechUtterance(string: "This session is being recorded for case notes.")
            u.voice = AVSpeechSynthesisVoice(language: RecordingRules.speechLocale(preferred: Locale.preferredLanguages))
            synth.speak(u)
            // Never stuck on the notice if the synthesizer does not report back.
            noticeFallback = Task { @MainActor [weak self] in
                try? await Task.sleep(nanoseconds: 10_000_000_000)
                if self?.phase == .notice, self?.pending == nil { self?.prepareRecorder() }
            }
        } else {
            prepareRecorder()
        }
    }

    fileprivate func noticeFinished() {
        noticeFallback?.cancel()
        if phase == .notice, pending == nil, recorder == nil { prepareRecorder() }
    }

    /// The recorder is made, then "Recording started" is said, and only then does it record, so
    /// the announcement is not in the recording (3 seconds at most waiting for VoiceOver).
    private func prepareRecorder() {
        guard let current = meta else { return }
        let dir = RecordingStore.prepareDirectory()
        let url = dir.appendingPathComponent(current.id + "." + RecordingStore.audioExtension)
        guard let r = try? AVAudioRecorder(url: url, settings: RecordingStore.recordSettings), r.prepareToRecord() else {
            finish(.couldNotStart); return
        }
        r.delegate = self
        pending = r
        #if os(iOS)
        guard UIAccessibility.isVoiceOverRunning else { beginRecording(); return }
        observers.append(NotificationCenter.default.addObserver(forName: UIAccessibility.announcementDidFinishNotification,
                                                                object: nil, queue: .main) { [weak self] note in
            let said = note.userInfo?[UIAccessibility.announcementStringValueUserInfoKey] as? String
            guard said == "Recording started" else { return }
            MainActor.assumeIsolated { self?.beginRecording() }
        })
        #else
        guard A11y.isVoiceOverRunning else { beginRecording(); return }
        #endif
        announce("Recording started")
        pendingWait = Task { @MainActor [weak self] in
            try? await Task.sleep(nanoseconds: 3_000_000_000)
            self?.beginRecording()
        }
    }

    private func beginRecording() {
        pendingWait?.cancel()
        guard phase == .notice, let r = pending, var current = meta else { return }
        pending = nil
        guard r.record() else { finish(.couldNotStart); return }
        recorder = r
        RecordingStore.protect(r.url)
        // When it really started, in the site's time.
        let now = Date()
        segmentStart = now
        current.startedAt = now
        current.recordedAt = RecordingRules.siteTimestamp(now, zone: APIDate.central)
        current.consentConfirmedAt = RecordingRules.consentTime(server: nil, local: current.consentConfirmedAt, recordedAt: current.recordedAt)
        current.finished = false
        meta = current
        RecordingStore.save(current)
        phase = .recording
        clock.seconds = 0
        startedCount += 1
        startTimer()
        if !A11y.isVoiceOverRunning { announce("Recording started") }
    }

    func pause() {
        guard phase == .recording, let recorder else { return }
        recorder.pause()
        endSegment()
        phase = .paused
        saveDuration()
    }

    func resume() {
        guard phase == .paused, let recorder else { return }
        #if os(iOS)
        try? AVAudioSession.sharedInstance().setActive(true)
        #endif
        interrupted = false
        pausedByInterruption = false
        if recorder.record() {
            segmentStart = Date()
            phase = .recording
        }
    }

    func stop() { finish(.staff) }

    /// Every recording is being removed (sign-out, wipe): stop without telling the editor.
    func abandon() {
        onStop = nil
        noticeFallback?.cancel()
        pendingWait?.cancel()
        synth.stopSpeaking(at: .immediate)
        pending = nil
        recorder?.stop()
        recorder = nil
        endSession()
        phase = .idle
        meta = nil
    }

    private func endSegment() {
        if let start = segmentStart { wallBefore += Date().timeIntervalSince(start) }
        segmentStart = nil
    }

    /// Stops. Uses the metadata in memory (I-c: never re-reads a protected file, the phone may be
    /// locked); what was recorded is kept whatever the reason.
    private func finish(_ reason: StopReason) {
        noticeFallback?.cancel()
        pendingWait?.cancel()
        if phase == .notice { synth.stopSpeaking(at: .immediate) }
        let kept = seconds
        let hadRecorder = recorder != nil
        endSegment()
        recorder?.stop()
        recorder = nil
        pending = nil
        endSession()
        guard var current = meta else { phase = .idle; return }
        if !hadRecorder {
            // Nothing was recorded (it could not start, or it was stopped before it began).
            RecordingStore.delete(current.id)
            meta = nil
            phase = .idle
            let why: StopReason = reason == .staff ? .cancelled : .couldNotStart
            if why == .cancelled { announce("Recording cancelled.") }
            onStop?(current, why)
            return
        }
        current.durationSeconds = kept
        current.finished = true
        RecordingStore.save(current)
        RecordingStore.convertWhenReady(current.id)
        meta = current
        phase = .stopped
        clock.seconds = kept
        onStop?(current, reason)
    }

    private func saveDuration() {
        guard var current = meta, recorder != nil else { return }
        current.durationSeconds = seconds
        meta = current
        RecordingStore.save(current)
    }

    private func startTimer() {
        timer?.invalidate()
        let t = Timer(timeInterval: 1, repeats: true) { [weak self] _ in
            MainActor.assumeIsolated { self?.tick() }
        }
        RunLoop.main.add(t, forMode: .common)
        timer = t
    }

    private func tick() {
        guard recorder != nil, phase == .recording else { return }
        let now = seconds
        if clock.seconds != now { clock.seconds = now }
        if now >= RecordingRules.maxSeconds { finish(.limit); return }
        if now / 60 > lastSavedMinute {
            // Each new minute (F8: never missed when a second is skipped): the length saved, and
            // the free space checked (I-b).
            lastSavedMinute = now / 60
            saveDuration()
            if !RecordingRules.enoughToGoOn(RecordingStore.availableBytes()) { finish(.noSpace) }
        }
    }

    private func endSession() {
        timer?.invalidate(); timer = nil
        observers.forEach(NotificationCenter.default.removeObserver)
        observers = []
        #if os(iOS)
        try? AVAudioSession.sharedInstance().setActive(false, options: .notifyOthersOnDeactivation)
        #endif
        if SessionRecorder.current === self { SessionRecorder.current = nil }
    }

    private func watchSession() {
        observers.forEach(NotificationCenter.default.removeObserver)
        #if os(macOS)
        observers = []
        #else
        let center = NotificationCenter.default
        observers = [
            center.addObserver(forName: AVAudioSession.interruptionNotification, object: nil, queue: .main) { [weak self] note in
                let raw = note.userInfo?[AVAudioSessionInterruptionTypeKey] as? UInt
                MainActor.assumeIsolated { self?.interruption(raw.flatMap(AVAudioSession.InterruptionType.init(rawValue:))) }
            },
            center.addObserver(forName: AVAudioSession.mediaServicesWereResetNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.finish(.failed) }
            },
            // I-l: still paused by a call when the app comes back, and not yet said: said now.
            center.addObserver(forName: UIApplication.didBecomeActiveNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.sayPaused() }
            },
        ]
        #endif
    }

    #if os(iOS)
    /// A call or Siri: the recording pauses and stays paused until Resume is chosen.
    private func interruption(_ type: AVAudioSession.InterruptionType?) {
        switch type {
        case .began:
            if phase == .recording {
                recorder?.pause()
                endSegment()
                phase = .paused
                interrupted = true
                pausedByInterruption = true
                pausedSaid = false
                saveDuration()
            }
        case .ended:
            if interrupted && phase == .paused {
                interrupted = false
                if UIApplication.shared.applicationState == .active { sayPaused() }
            }
        default: break
        }
    }
    #endif

    /// Said once for each interruption (F9), when the app is in front to hear it.
    private func sayPaused() {
        guard phase == .paused, pausedByInterruption, !pausedSaid else { return }
        pausedSaid = true
        announce("Recording paused. Choose Resume to go on.")
    }

    /// The recorder stopped or failed by itself: a failed stop that keeps what was recorded (I-b).
    fileprivate func recorderFailed(_ which: ObjectIdentifier) {
        guard let recorder, ObjectIdentifier(recorder) == which else { return }
        finish(.failed)
    }

    enum RecordingError: LocalizedError {
        case couldNotStart
        var errorDescription: String? { "The recording could not start. Check that no other app is using the microphone, then try again." }
    }
}

extension SessionRecorder: AVAudioRecorderDelegate {
    nonisolated func audioRecorderEncodeErrorDidOccur(_ recorder: AVAudioRecorder, error: Error?) {
        let which = ObjectIdentifier(recorder)
        Task { @MainActor in self.recorderFailed(which) }
    }
    nonisolated func audioRecorderDidFinishRecording(_ recorder: AVAudioRecorder, successfully flag: Bool) {
        // A stop the app asked for has already let go of the recorder, so this is ignored then.
        let which = ObjectIdentifier(recorder)
        Task { @MainActor in self.recorderFailed(which) }
    }
}

extension SessionRecorder: AVSpeechSynthesizerDelegate {
    nonisolated func speechSynthesizer(_ synthesizer: AVSpeechSynthesizer, didFinish utterance: AVSpeechUtterance) {
        Task { @MainActor in self.noticeFinished() }
    }
    nonisolated func speechSynthesizer(_ synthesizer: AVSpeechSynthesizer, didCancel utterance: AVSpeechUtterance) {
        Task { @MainActor in self.noticeFinished() }
    }
}

// MARK: - On-device transcription

enum TranscriptionError: LocalizedError {
    case notOnDevice, notAllowed, noSpeech, unreadable, timedOut
    var errorDescription: String? {
        switch self {
        case .notOnDevice: return Platform.onDevice("This iPhone can't turn speech into text on the phone itself, so the recording was not turned into text. It is kept on this iPhone.")
        case .notAllowed: return "Speech Recognition is off for \(appDisplayName). Turn it on in Settings › \(appDisplayName) › Speech Recognition, then choose Turn the recording into text."
        case .noSpeech: return "No speech was found in the recording."
        case .unreadable: return "The recording could not be read. It may have been cut short."
        case .timedOut: return "Part of the recording took too long to turn into text. The text so far is in the session notes box; choose Turn the recording into text to try again."
        }
    }
}

/// Whether this iPhone can record sessions (I1, I-i).
enum RecordingCapability: Equatable {
    case yes, no
    /// iOS 26: the speech model is not on the phone and it is offline; the language's name.
    case needsModel(String)
}

/// Turns a recording into text on this iPhone only. Nothing here sends audio anywhere.
enum OnDeviceTranscriber {
    static var locale: Locale { Locale(identifier: RecordingRules.speechLocale(preferred: Locale.preferredLanguages)) }
    /// Per part on iOS 16-25 (I-d).
    static let partTimeout: UInt64 = 120_000_000_000

    /// Whether this iPhone can turn speech in the app's language into text on the phone itself
    /// (iOS 26: SpeechTranscriber supports the language and its model is installed or can be,
    /// starting the download when online; iOS 16-25: the recognizer supports on-device recognition).
    @MainActor static func capability(online: Bool) async -> RecordingCapability {
        if #available(iOS 26, macOS 26, *) {
            guard SpeechTranscriber.isAvailable,
                  let supported = await SpeechTranscriber.supportedLocale(equivalentTo: locale) else { return .no }
            let module = SpeechTranscriber(locale: supported, preset: .transcription)
            switch await AssetInventory.status(forModules: [module]) {
            case .unsupported: return .no
            case .installed, .downloading: return .yes
            case .supported:
                guard online else {
                    return .needsModel(Locale.current.localizedString(forIdentifier: locale.identifier) ?? locale.identifier)
                }
                // The model only (no audio is sent), started now so it is there when the recording stops.
                Task.detached {
                    if let request = try? await AssetInventory.assetInstallationRequest(supporting: [module]) {
                        try? await request.downloadAndInstall()
                    }
                }
                return .yes
            @unknown default: return .no
            }
        }
        return SFSpeechRecognizer(locale: locale)?.supportsOnDeviceRecognition == true ? .yes : .no
    }

    /// Microphone permission, asked for the first time it is needed.
    static func microphoneAllowed() async -> Bool {
        #if os(iOS)
        await withCheckedContinuation { (c: CheckedContinuation<Bool, Never>) in
            AVAudioSession.sharedInstance().requestRecordPermission { c.resume(returning: $0) }
        }
        #else
        await AVCaptureDevice.requestAccess(for: .audio)
        #endif
    }

    /// Speech Recognition permission: needed for SFSpeechRecognizer (iOS 16-25 only; not asked on iOS 26).
    static func speechAllowed() async -> Bool {
        let status = SFSpeechRecognizer.authorizationStatus()
        if status == .authorized { return true }
        if status != .notDetermined { return false }
        let answer = await withCheckedContinuation { (c: CheckedContinuation<SFSpeechRecognizerAuthorizationStatus, Never>) in
            SFSpeechRecognizer.requestAuthorization { c.resume(returning: $0) }
        }
        return answer == .authorized
    }

    /// The text of a recording. `progress` gets how far it is (0 to 1) and the text so far, so a
    /// stop keeps what was made. Cancelling the task stops it.
    static func transcribe(_ url: URL, progress: @escaping @MainActor (Double, String) -> Void) async throws -> String {
        let text: String
        if #available(iOS 26, macOS 26, *) {
            text = try await withAnalyzer(url, progress: progress)
        } else {
            text = try await withRecognizer(url, progress: progress)
        }
        return RecordingRules.removingOwnPhrases(text)
    }

    @available(iOS 26, macOS 26, *)
    private static func withAnalyzer(_ url: URL, progress: @escaping @MainActor (Double, String) -> Void) async throws -> String {
        guard SpeechTranscriber.isAvailable,
              let supported = await SpeechTranscriber.supportedLocale(equivalentTo: locale) else { throw TranscriptionError.notOnDevice }
        let transcriber = SpeechTranscriber(locale: supported, preset: .transcription)
        // The language model, if not on the phone yet (a download of the model only; no audio is sent).
        if let request = try await AssetInventory.assetInstallationRequest(supporting: [transcriber]) {
            try await request.downloadAndInstall()
        }
        let file: AVAudioFile
        do { file = try AVAudioFile(forReading: url) } catch { throw TranscriptionError.unreadable }
        let total = Double(file.length) / max(1, file.processingFormat.sampleRate)
        let analyzer = SpeechAnalyzer(modules: [transcriber])
        let collector = Task { () -> String in
            var parts: [String] = []
            for try await result in transcriber.results {
                parts.append(String(result.text.characters))
                let reached = CMTimeGetSeconds(CMTimeRangeGetEnd(result.range))
                let soFar = RecordingRules.removingOwnPhrases(RecordingRules.joinParts(parts))
                await progress(total > 0 && reached.isFinite ? min(1, reached / total) : 0, soFar)
            }
            return RecordingRules.joinParts(parts)
        }
        try await withTaskCancellationHandler {
            do {
                if let end = try await analyzer.analyzeSequence(from: file) {
                    try await analyzer.finalizeAndFinish(through: end)
                } else {
                    await analyzer.cancelAndFinishNow()
                }
            } catch {
                collector.cancel()
                throw error
            }
        } onCancel: {
            collector.cancel()
            Task { await analyzer.cancelAndFinishNow() }
        }
        try Task.checkCancellation()
        return try await collector.value
    }

    /// iOS 16-25: the file in parts of at most 50 seconds, each cut at the quietest moment of its
    /// last 3 seconds (I-e), each recognised on the phone only.
    private static func withRecognizer(_ url: URL, progress: @escaping @MainActor (Double, String) -> Void) async throws -> String {
        guard let recognizer = SFSpeechRecognizer(locale: locale), recognizer.supportsOnDeviceRecognition else { throw TranscriptionError.notOnDevice }
        guard await speechAllowed() else { throw TranscriptionError.notAllowed }
        let file: AVAudioFile
        do { file = try AVAudioFile(forReading: url) } catch { throw TranscriptionError.unreadable }
        let format = file.processingFormat
        let rate = format.sampleRate
        let total = file.length
        let blockFrames = max(1, Int64(rate * RecordingRules.quietBlockSeconds))
        var texts: [String] = []
        var start: Int64 = 0
        while start < total {
            try Task.checkCancellation()
            let window = Int64(rate * RecordingRules.partSeconds)
            var quiet: [Float] = []
            if total - start > window {
                let searchFrames = Int64(rate * RecordingRules.quietSearchSeconds)
                quiet = loudness(file, from: start + window - searchFrames, count: searchFrames, blockFrames: blockFrames)
            }
            let end = RecordingRules.partEnd(start: start, total: total, sampleRate: rate, quietBlocks: quiet, blockFrames: blockFrames)
            let count = AVAudioFrameCount(end - start)
            guard let buffer = AVAudioPCMBuffer(pcmFormat: format, frameCapacity: count) else { throw TranscriptionError.unreadable }
            file.framePosition = start
            do { try file.read(into: buffer, frameCount: count) } catch { throw TranscriptionError.unreadable }
            let request = SFSpeechAudioBufferRecognitionRequest()
            // The audio never leaves the phone: on-device recognition only, always.
            request.requiresOnDeviceRecognition = true
            request.shouldReportPartialResults = false
            request.addsPunctuation = true
            request.taskHint = .dictation
            request.append(buffer)
            request.endAudio()
            texts.append(try await recognize(recognizer, request))
            start = end
            await progress(Double(start) / Double(max(1, total)), RecordingRules.removingOwnPhrases(RecordingRules.joinParts(texts)))
        }
        return RecordingRules.joinParts(texts)
    }

    /// The loudness of each block of the frames from `from` (the first channel).
    private static func loudness(_ file: AVAudioFile, from: Int64, count: Int64, blockFrames: Int64) -> [Float] {
        guard count > 0, let buffer = AVAudioPCMBuffer(pcmFormat: file.processingFormat, frameCapacity: AVAudioFrameCount(count)) else { return [] }
        file.framePosition = from
        guard (try? file.read(into: buffer, frameCount: AVAudioFrameCount(count))) != nil,
              let channel = buffer.floatChannelData?[0] else { return [] }
        let samples = Array(UnsafeBufferPointer(start: channel, count: Int(buffer.frameLength)))
        return RecordingRules.rmsBlocks(samples, blockSize: Int(blockFrames))
    }

    /// One recognition, answered once: its text, a timeout after 120 seconds, or a cancel.
    private final class Recognition: @unchecked Sendable {
        private let lock = NSLock()
        private var continuation: CheckedContinuation<String, Error>?
        private var outcome: Result<String, Error>?
        var task: SFSpeechRecognitionTask?

        func wait(_ c: CheckedContinuation<String, Error>) {
            lock.lock()
            if let outcome { lock.unlock(); c.resume(with: outcome); return }
            continuation = c
            lock.unlock()
        }

        func finish(_ result: Result<String, Error>) {
            lock.lock()
            guard outcome == nil else { lock.unlock(); return }
            outcome = result
            let c = continuation
            continuation = nil
            let t = task
            lock.unlock()
            if case .failure = result { t?.cancel() }
            c?.resume(with: result)
        }
    }

    private static func recognize(_ recognizer: SFSpeechRecognizer, _ request: SFSpeechAudioBufferRecognitionRequest) async throws -> String {
        let one = Recognition()
        return try await withTaskCancellationHandler {
            try await withCheckedThrowingContinuation { (c: CheckedContinuation<String, Error>) in
                one.wait(c)
                one.task = recognizer.recognitionTask(with: request) { result, error in
                    if let result, result.isFinal {
                        one.finish(.success(result.bestTranscription.formattedString))
                    } else if let error {
                        // A part with no speech in it (a silence) is not a failure.
                        let code = (error as NSError).code
                        one.finish(code == 1110 || code == 203 ? .success("") : .failure(error))
                    }
                }
                Task {
                    try? await Task.sleep(nanoseconds: partTimeout)
                    one.finish(.failure(TranscriptionError.timedOut))
                }
            }
        } onCancel: {
            one.finish(.failure(CancellationError()))
        }
    }
}

// MARK: - The recording panel in the case-note editor

/// The elapsed time and Pause/Resume while recording. The time is a label that updates silently
/// and is read when focused ("Recording, 12 minutes"). Stop is the editor's own (it takes focus).
struct RecordingPanel: View {
    @ObservedObject var recorder: SessionRecorder
    @ObservedObject var clock: RecordingClock

    var body: some View {
        let paused = recorder.phase == .paused
        if recorder.phase == .notice {
            Text("Saying that the session is being recorded…")
        } else {
            Text("\(paused ? "Paused" : "Recording") \(RecordingRules.clock(clock.seconds))")
                .font(.title3.monospacedDigit())
                .accessibilityLabel(RecordingRules.elapsedLabel(clock.seconds, paused: paused))
            Button {
                if paused { recorder.resume() } else { recorder.pause() }
            } label: {
                Label(paused ? "Resume" : "Pause", systemImage: paused ? "record.circle" : "pause.circle")
                    .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
            }
        }
    }
}

/// Says `message` after whatever VoiceOver is saying now, instead of cutting it off.
@MainActor func announceQueued(_ message: String) {
    A11y.announce(message, queued: true)
}

/// The first of two answers (recording_consent's reply, or 5 seconds passing).
@MainActor final class FirstAnswer<T> {
    private var continuation: CheckedContinuation<T, Never>?
    func wait(_ start: () -> Void) async -> T {
        await withCheckedContinuation { c in continuation = c; start() }
    }
    func give(_ value: T) { continuation?.resume(returning: value); continuation = nil }
}

enum ConsentAnswer { case confirmed(String?), refused(String), unanswered }

extension API {
    /// recording_consent (S3), waited for at most 5 seconds: a slow or missing answer never holds
    /// the recording up (the note carries the confirmation instead). Only a 403, 404 or 422 refuses
    /// (I-k); anything else (a server fault, account changed, no signal, unknown action) records anyway.
    func confirmRecordingConsent(_ body: [String: Any]) async -> ConsentAnswer {
        let first = FirstAnswer<ConsentAnswer>()
        return await first.wait {
            Task { @MainActor in
                guard let (status, reply) = try? await self.postWithStatus("recording_consent", body: body) else {
                    first.give(.unanswered); return
                }
                if (200..<300).contains(status), reply["ok"] as? Bool == true {
                    first.give(.confirmed(reply["confirmed_at"] as? String))
                } else if RecordingRules.consentRefuses(status: status) {
                    first.give(.refused((reply["error"] as? String) ?? "Session recording is turned off. An administrator can turn it on in AI assistant settings."))
                } else {
                    first.give(.unanswered)
                }
            }
            Task { @MainActor in
                try? await Task.sleep(nanoseconds: 5_000_000_000)
                first.give(.unanswered)
            }
        }
    }
}

// MARK: - Swipe-down while recording (I-m)

/// Tells the sheet's owner when a swipe down was refused (interactive dismiss is off while there
/// is something to lose), so it can ask instead. SwiftUI's own delegate keeps every other call.
#if os(macOS)
/// The Mac's sheets are not swiped down: nothing to watch (4.41.0).
struct DismissAttemptWatcher: View {
    let onAttempt: () -> Void
    var body: some View { EmptyView() }
}
#else
struct DismissAttemptWatcher: UIViewControllerRepresentable {
    let onAttempt: () -> Void

    func makeUIViewController(context: Context) -> Watcher { Watcher() }
    func updateUIViewController(_ controller: Watcher, context: Context) {
        controller.onAttempt = onAttempt
        controller.install()
    }

    final class Watcher: UIViewController {
        var onAttempt: (() -> Void)?
        private var relay: Relay?

        override func viewDidAppear(_ animated: Bool) {
            super.viewDidAppear(animated)
            install()
        }

        func install() {
            guard let controller = presentationController, !(controller.delegate is Relay) else { return }
            let relay = Relay(original: controller.delegate, watcher: self)
            self.relay = relay
            controller.delegate = relay
        }
    }

    final class Relay: NSObject, UIAdaptivePresentationControllerDelegate {
        weak var original: UIAdaptivePresentationControllerDelegate?
        weak var watcher: Watcher?
        init(original: UIAdaptivePresentationControllerDelegate?, watcher: Watcher) {
            self.original = original
            self.watcher = watcher
        }
        override func responds(to aSelector: Selector!) -> Bool {
            super.responds(to: aSelector) || (original?.responds(to: aSelector) ?? false)
        }
        override func forwardingTarget(for aSelector: Selector!) -> Any? {
            original?.responds(to: aSelector) == true ? original : nil
        }
        func presentationControllerDidAttemptToDismiss(_ presentationController: UIPresentationController) {
            watcher?.onAttempt?()
            original?.presentationControllerDidAttemptToDismiss?(presentationController)
        }
    }
}
#endif

// MARK: - Recordings on this iPhone (Account)

/// "<client>, <date>, <duration>, deleted in <n> days" (", stopped when the app closed",
/// ", note saved" when they apply).
func recordingSummary(_ meta: RecordingMeta, now: Date = Date()) -> String {
    let left = RecordingRules.daysLeft(startedAt: meta.startedAt, now: now, keepDays: RecordingStore.keepDays)
    let deleted = left == 0 ? "deleted today" : "deleted in \(left) day\(left == 1 ? "" : "s")"
    var text = "\(meta.clientName.isEmpty ? "Client" : meta.clientName), \(formatDateTime(meta.recordedAt)), \(RecordingRules.durationWords(meta.durationSeconds))"
    if meta.closedEarly == true { text += ", stopped when the app closed" }
    text += ", \(deleted)"
    if meta.noteSaved { text += ", note saved" }
    return text
}

struct RecordingsView: View {
    @EnvironmentObject var api: API
    @State private var recordings: [RecordingMeta] = []
    @State private var playing: RecordingMeta?
    @State private var writing: RecordingMeta?
    @State private var askingAnother: RecordingMeta?
    @State private var deleting: RecordingMeta?
    @State private var message: String?
    @State private var sheetResult: String?
    /// Turning a recording with only part of its text into text again, from the start.
    @State private var redoing: RecordingMeta?
    @State private var redoProgress = 0.0
    @State private var redoTask: Task<Void, Never>?

    var body: some View {
        List {
            if recordings.isEmpty {
                Text(Platform.onDevice("No recordings on this iPhone."))
            }
            ForEach(recordings) { meta in
                Section {
                    // The summary is one stop; each button is its own (no rotor-only actions).
                    Text(recordingSummary(meta))
                    Button { playing = meta } label: {
                        Label("Play", systemImage: "play.circle").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    .accessibilityLabel("Play, \(meta.clientName), \(formatDateTime(meta.recordedAt))")
                    Button {
                        // C4: a note from it was saved already: asked first.
                        if meta.noteSaved { askingAnother = meta } else { writing = meta }
                    } label: {
                        Label("Write the note", systemImage: "square.and.pencil").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    .accessibilityLabel("Write the note, \(meta.clientName), \(formatDateTime(meta.recordedAt))")
                    if redoing?.id == meta.id {
                        ProgressView(value: redoProgress) {
                            Text(Platform.onDevice("Turning the recording into text on this iPhone…"))
                        }
                        .accessibilityValue("\(Int((redoProgress * 100).rounded())) percent")
                        Button { redoTask?.cancel() } label: {
                            Label("Stop turning into text", systemImage: "stop.circle").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                        }
                    } else if meta.transcriptPartial {
                        Button { redo(meta) } label: {
                            Label("Turn the whole recording into text again", systemImage: "text.bubble")
                                .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                        }
                        .disabled(redoing != nil)
                        .accessibilityLabel("Turn the whole recording into text again, \(meta.clientName), \(formatDateTime(meta.recordedAt))")
                    }
                    Button(role: .destructive) { deleting = meta } label: {
                        Label("Delete", systemImage: "trash").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    .accessibilityLabel("Delete, \(meta.clientName), \(formatDateTime(meta.recordedAt))")
                }
            }
            if let message {
                Section { Text(message) }
            }
        }
        .navigationTitle(Platform.onDevice("Recordings on this iPhone"))
        .onAppear(perform: reload)
        .onDisappear { redoTask?.cancel() }
        .sheet(item: $playing) { meta in RecordingPlayerView(meta: meta) }
        .sheet(item: $writing, onDismiss: {
            reload()
            if let sheetResult { announceAfterDismiss(sheetResult) }
            sheetResult = nil
        }) { meta in
            RecordingNoteSheet(meta: meta) { result in
                sheetResult = result
                message = result
            }
        }
        .alert("A note from this recording was already saved. Write another note from it?",
               isPresented: Binding(get: { askingAnother != nil }, set: { if !$0 { askingAnother = nil } }),
               presenting: askingAnother) { meta in
            Button("Write another") { writing = meta }
            Button("Cancel", role: .cancel) {}
        }
        .confirmationDialog(deleting.map { "Delete the recording of \($0.clientName) from \(formatDateTime($0.recordedAt))?" } ?? "Delete the recording?",
                            isPresented: Binding(get: { deleting != nil }, set: { if !$0 { deleting = nil } }),
                            titleVisibility: .visible, presenting: deleting) { meta in
            Button("Delete the recording", role: .destructive) {
                RecordingStore.delete(meta.id)
                reload()
                let said = "The recording of \(meta.clientName) from \(formatDateTime(meta.recordedAt)) was deleted."
                message = said
                announce(said)
            }
            Button("Cancel", role: .cancel) {}
        } message: { _ in
            Text(Platform.onDevice("It is removed from this iPhone and cannot be recovered. A note already saved from it is not changed."))
        }
    }

    private func reload() {
        RecordingStore.sweep()
        recordings = RecordingStore.all(owner: api.userId)
    }

    /// The whole recording made into text again from the start; the saved part is replaced when
    /// it finishes (or by a longer part if stopped again).
    private func redo(_ meta: RecordingMeta) {
        redoing = meta
        redoProgress = 0
        redoTask = Task { @MainActor in
            var soFar = ""
            var expired = false
            let time = BackgroundTime()
            defer { time.end(); redoing = nil; redoTask = nil; reload() }
            do {
                try await RecordingStore.waitForProtectedData()
                await RecordingStore.finishConversion(meta.id)
                try Task.checkCancellation()
                time.begin("Turning a recording into text") { expired = true; redoTask?.cancel() }
                announce(Platform.onDevice("Turning the recording into text on this iPhone…"))
                let text = try await OnDeviceTranscriber.transcribe(RecordingStore.audioURL(meta.id)) { done, partial in
                    redoProgress = done
                    soFar = partial
                }
                guard !text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else { throw TranscriptionError.noSpeech }
                var updated = RecordingStore.load(meta.id) ?? meta
                updated.transcript = text
                updated.transcriptComplete = true
                RecordingStore.save(updated)
                let said = "The whole recording of \(meta.clientName) is now text. Choose Write the note to use it."
                message = said
                announce(said)
            } catch {
                var updated = RecordingStore.load(meta.id) ?? meta
                if soFar.count > (updated.transcript ?? "").count {
                    updated.transcript = soFar
                    updated.transcriptComplete = false
                    RecordingStore.save(updated)
                }
                let said: String
                if expired { said = "Turning the recording into text stopped because the app was in the background too long. The longest text made so far is kept." }
                else if Task.isCancelled || error is CancellationError { said = "Stopped. The longest text made so far is kept." }
                else { said = "Recording: " + error.localizedDescription }
                message = said
                announce(said)
            }
        }
    }
}

/// Plays a recording: play or pause, 15 seconds back or forward, and the position as one
/// adjustable value (swipe up or down to move 15 seconds).
struct RecordingPlayerView: View {
    let meta: RecordingMeta
    @Environment(\.dismiss) private var dismiss
    @State private var player: AVAudioPlayer?
    @State private var position: Double = 0
    @State private var playingNow = false
    @State private var error: String?
    private let tick = Timer.publish(every: 0.5, on: .main, in: .common).autoconnect()

    private var length: Double { player?.duration ?? Double(meta.durationSeconds) }

    var body: some View {
        NavigationStack {
            ErrorFocusForm(inNavigationStack: true, error: error) {
                Section {
                    Text("\(meta.clientName), \(formatDateTime(meta.recordedAt)), \(RecordingRules.durationWords(meta.durationSeconds))")
                    Button { toggle() } label: {
                        Label(playingNow ? "Pause" : "Play", systemImage: playingNow ? "pause.circle" : "play.circle")
                            .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    Button { skip(-15) } label: {
                        Label("Back 15 seconds", systemImage: "gobackward.15").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    Button { skip(15) } label: {
                        Label("Forward 15 seconds", systemImage: "goforward.15").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    Slider(value: Binding(get: { position }, set: { seek($0) }), in: 0...max(1, length))
                        .accessibilityLabel("Position")
                        .accessibilityValue("\(spoken(position)) of \(spoken(length))")
                        .accessibilityAdjustableAction { direction in
                            switch direction {
                            case .increment: skip(15)
                            case .decrement: skip(-15)
                            @unknown default: break
                            }
                        }
                }
            }
            .navigationTitle("Recording")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) { Button("Done") { dismiss() } }
            }
            .onAppear(perform: load)
            .onDisappear {
                player?.stop()
                #if os(iOS)
                try? AVAudioSession.sharedInstance().setActive(false, options: .notifyOthersOnDeactivation)
                #endif
            }
            .onReceive(tick) { _ in
                guard let player else { return }
                position = player.currentTime
                if playingNow && !player.isPlaying { playingNow = false }
            }
        }
    }

    private func spoken(_ seconds: Double) -> String {
        let s = Int(seconds)
        let h = s / 3600, m = (s % 3600) / 60, sec = s % 60
        var parts: [String] = []
        if h > 0 { parts.append("\(h) hour\(h == 1 ? "" : "s")") }
        if m > 0 { parts.append("\(m) minute\(m == 1 ? "" : "s")") }
        if sec > 0 || parts.isEmpty { parts.append("\(sec) second\(sec == 1 ? "" : "s")") }
        return parts.joined(separator: " ")
    }

    private func load() {
        do {
            #if os(iOS)
            try AVAudioSession.sharedInstance().setCategory(.playback, mode: .spokenAudio)
            #endif
            player = try AVAudioPlayer(contentsOf: RecordingStore.audioURL(meta.id))
            player?.prepareToPlay()
        } catch {
            showFormError("The recording could not be opened. It may have been cut short.", in: &self.error)
        }
    }

    private func toggle() {
        guard let player else { return }
        if player.isPlaying { player.pause(); playingNow = false }
        else {
            #if os(iOS)
            try? AVAudioSession.sharedInstance().setActive(true)
            #endif
            playingNow = player.play()
        }
    }

    private func skip(_ seconds: Double) { seek(position + seconds) }

    private func seek(_ to: Double) {
        guard let player else { return }
        let target = min(max(0, to), player.duration)
        player.currentTime = target
        position = target
    }
}

/// "Write the note" from Recordings on this iPhone: the client's tracks are read first (the copy
/// kept on the phone with no signal), then the case-note editor opens with the recording.
struct RecordingNoteSheet: View {
    @EnvironmentObject var api: API
    let meta: RecordingMeta
    let onSaved: (String) -> Void
    @State private var tracks: [Track]?
    @Environment(\.dismiss) private var dismiss

    var body: some View {
        if let tracks {
            AddNoteSheet(clientId: meta.clientId, clientName: meta.clientName, tracks: tracks,
                         initialTrackId: meta.trackId ?? 0, existing: nil, sessionId: meta.sessionId,
                         recording: meta, onSaved: onSaved)
        } else {
            NavigationStack {
                ProgressView("Opening the case note…")
                    .frame(maxWidth: .infinity, maxHeight: .infinity)
                    .navigationTitle("Case note")
                    .navigationBarTitleDisplayMode(.inline)
                    .toolbar { ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() } } }
            }
            .task {
                let id = meta.clientId
                let loaded: (value: ClientDetail, savedAt: Date?)? = try? await api.callCached("client", query: ["id": String(id)], cacheKey: "client-\(id)")
                if tracks == nil { tracks = loaded?.value.tracks ?? [] }
            }
            .task {
                try? await Task.sleep(nanoseconds: SessionNoteSheet.tracksTimeout)
                if tracks == nil && !Task.isCancelled { tracks = [] }
            }
        }
    }
}
