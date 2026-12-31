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
    /// 4.42.0: the server can take a call recorded on the Mac (its database has the columns).
    /// Missing (an older server): the Mac offers only the room.
    let calls: Bool
    /// Days a recording is kept until the server says (RecordingRules.defaultKeepDays reads it).
    static let defaultKeepDays = 30
    private enum CodingKeys: String, CodingKey { case enabled, spokenNotice, keepDays, calls }
    init(enabled: Bool, spokenNotice: Bool, keepDays: Int, calls: Bool = false) {
        self.enabled = enabled; self.spokenNotice = spokenNotice; self.keepDays = keepDays; self.calls = calls
    }
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        enabled = (try? c.decode(Bool.self, forKey: .enabled)) ?? false
        spokenNotice = (try? c.decode(Bool.self, forKey: .spokenNotice)) ?? true
        let days = (try? c.decode(Int.self, forKey: .keepDays)) ?? Self.defaultKeepDays
        keepDays = days > 0 ? days : Self.defaultKeepDays
        calls = (try? c.decodeIfPresent(Bool.self, forKey: .calls)) ?? false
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
    /// 4.42.0: "room" or "call", and for a call the app its sound came from (nil from older servers).
    let mode: String?
    let callSource: String?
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
    /// The part had to be cut to fit (an older server does not say).
    var shortened: Bool? = nil
}

// MARK: - Pure rules (compiled and run by tests/ios_api_regression.py)

/// A piece of a transcript with where it is in the recording, in seconds (4.42.0: a call recorded
/// on the Mac is made into text one channel at a time, then the two are merged in time order).
struct TimedText: Equatable {
    let start: Double
    let end: Double
    let text: String
}

enum RecordingRules {
    /// The longest recording (6 hours); add_note refuses longer.
    static let maxSeconds = 6 * 3600
    /// 4.45.0 (IP11): the limit is said before it is reached, not only after the recording has
    /// stopped: in the consent question, and from 10 minutes before the end on the panel (and
    /// once to VoiceOver).
    static let limitWarningSeconds = maxSeconds - 600
    /// The Android app's sentence ("One recording can be up to 6 hours long."), then what
    /// happens at the limit (round 1: the three apps state the limit the same way).
    static let limitInConsent = "One recording can be up to 6 hours long; it stops by itself then and is kept."
    static let limitWarning = "10 minutes of recording left. It stops by itself at 6 hours and is kept."
    /// The panel's line in the last 10 minutes; nil before then.
    static func limitNotice(_ seconds: Int) -> String? {
        guard seconds >= limitWarningSeconds else { return nil }
        let left = max(1, Int((Double(maxSeconds - seconds) / 60).rounded(.up)))
        return "The recording stops by itself at 6 hours: \(left) minute\(left == 1 ? "" : "s") left. It is kept."
    }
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
                             "Recording started.", "Recording started", noMicrophoneSound,
                             // 4.49.0: what is said about the microphone while recording, apart from the device's name.
                             microphoneBack,
                             "While its microphone is used, everything you hear in it, including the call and VoiceOver, drops to phone-call quality.",
                             "To avoid that, choose another microphone in System Settings, Sound, Input."]
    /// 4.49.0: the app's own sentences that carry a microphone's name ("Now recording from
    /// <name>.", the Mac's "The microphone is <name>, a Bluetooth device." and "The Mac's own
    /// microphone could not be used. Recording from <name>."). They are found by their fixed
    /// words at the start of a sentence and taken out to the end of that sentence: at most 60
    /// characters of a name, and nothing when no sentence end follows within them, so what a
    /// person said ("the client is now recording from memory") is never cut away by guess.
    private static let sentenceStart = "(?:^|(?<=[.!?]\\s{1,3})|(?<=\\n))"
    static let ownPatterns = [sentenceStart + "The Mac['’]s own microphone could not be used[.!?]? Recording from [^.!?\\n]{1,60}[.!?]",
                              sentenceStart + "Now recording from [^.!?\\n]{1,60}[.!?]",
                              sentenceStart + "The microphone is [^.!?\\n]{1,60},? a Bluetooth device[.!?]"]

    // MARK: After 4.47.1 (the recording audit)

    /// The microphone watch, the same on every platform: its loudest moment stays below this part
    /// of full scale for a minute of recording. An open microphone in a quiet room is above it; a
    /// muted or dead one gives nothing.
    static let microphoneQuietPeak: Float = 0.0005
    static let microphoneQuietSeconds = 60
    static let noMicrophoneSound = "No sound has come from the microphone for a minute. Check that it is not muted and that it is the right one."
    /// Shown in the menu bar's menu and on the lock screen.
    static let noMicrophoneSoundLine = "No sound from the microphone"

    struct MicrophoneWatch: Equatable {
        private(set) var quietSeconds = 0
        private(set) var silent = false
        /// Another stretch of `seconds` recorded, with its loudest moment. True: say it now (once
        /// for each silence; sound clears it, and it can be said again after that).
        mutating func recorded(seconds: Int, peak: Float) -> Bool {
            if peak >= RecordingRules.microphoneQuietPeak {
                quietSeconds = 0
                silent = false
                return false
            }
            quietSeconds += max(0, seconds)
            guard !silent, quietSeconds >= RecordingRules.microphoneQuietSeconds else { return false }
            silent = true
            return true
        }
    }

    static let noticeNotSpoken = "The notice was not spoken. Say it yourself."
    static let pausedBySleep = "Recording paused because the Mac was asleep. Choose Resume to go on."
    static let couldNotResume = "The recording could not go on. It is still paused. Check the microphone, then choose Resume again."
    /// Part of a long transcript was cut to fit when it was condensed (the website's sentence).
    static let shortenedNotice = "Part of this long recording was shortened to fit. Check the note against the recording's text."

    /// The Mac's microphone (its default input), by name, in the consent question.
    static func microphoneLine(_ name: String) -> String { "Microphone: \(name)." }
    /// Opening a Bluetooth headset's own microphone puts the headset into its phone-call quality,
    /// for every app, whichever app opens it.
    static func isBluetooth(transport: UInt32) -> Bool {
        ["blue", "blea"].contains { name in transport == name.utf8.reduce(0) { $0 << 8 | UInt32($1) } }
    }
    static func bluetoothWarning(_ name: String) -> String {
        "The microphone is \(name), a Bluetooth device. While its microphone is used, everything you hear in it, including the call and VoiceOver, drops to phone-call quality. To avoid that, choose another microphone in System Settings, Sound, Input."
    }
    /// 4.48.3: a call on the Mac whose default microphone is a Bluetooth headset's is recorded from
    /// the Mac's own microphone, in the consent question.
    static func macMicrophoneInsteadLine(_ builtIn: String, headset: String) -> String {
        "Microphone: \(builtIn). The Mac's own microphone is used so the sound in \(headset) stays at full quality."
    }
    #if os(iOS)
    /// 4.49.0: the iPhone records a session from its own microphone while a Bluetooth headset
    /// plays the sound (it never opens the headset's hands-free microphone), in the consent question.
    static func phoneMicrophoneInsteadLine(_ own: String, headset: String) -> String {
        "Microphone: \(own). The iPhone's own microphone is used so the sound in \(headset) stays at full quality."
    }
    #endif
    /// 4.48.3: said when the Mac's own microphone could not be used for a call after all.
    static func macOwnMicrophoneRefused(_ name: String) -> String {
        "The Mac's own microphone could not be used. Recording from \(name). " + bluetoothWarning(name)
    }
    /// Said when the microphone changed while recording.
    static func microphoneChangedMessage(_ name: String, bluetooth: Bool) -> String {
        "Now recording from \(name)." + (bluetooth ? " " + bluetoothWarning(name) : "")
    }
    /// Seconds between tries to start the microphone again after the sound device changed (10 in all).
    static let microphoneRetryDelays = [0.5, 1, 1.5, 2, 2, 3]
    /// Said when it came back only after some seconds: those are missing from the recording.
    static let microphoneBack = "The microphone stopped for a few seconds because the sound device changed. It is recording again."

    /// Recordings found cut short at launch: said and shown once.
    static func cutShortMessage(count: Int, clientName: String, seconds: Int) -> String {
        let place = Platform.onDevice("It is under Account, Recordings on this iPhone.")
        if count == 1 {
            return "Your recording\(clientName.isEmpty ? "" : " with \(clientName)") ended early because the app closed. \(durationWords(seconds).prefix(1).uppercased() + durationWords(seconds).dropFirst()) of it is kept. " + place
        }
        return "\(count) of your recordings ended early because the app closed. What was recorded is kept. " + place.replacingOccurrences(of: "It is", with: "They are")
    }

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
        // 4.49.0: the sentences with a microphone's name first (the fixed halves of the same
        // announcements are among the phrases below).
        for pattern in ownPatterns { t = t.replacingOccurrences(of: pattern, with: "", options: [.regularExpression, .caseInsensitive]) }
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

    // MARK: 4.42.0: the Mac records a call (its sound and the microphone) or the room

    /// The two speakers of a call's transcript: channel 1 (the microphone) and channel 2 (the call).
    static let staffLabel = "Staff member:"
    static let othersLabel = "Others on the call:"
    /// One speaker's speech goes on a new line after a pause longer than this (seconds).
    static let linePause = 2.0
    /// call_source: the app's name as the server takes it, at most this many characters.
    static let callSourceMaxChars = 60
    /// call_source for "All sound on this Mac".
    static let allSoundSource = "all apps on this Mac"
    /// The call-mode notice the staff member says (the app cannot speak into the call).
    static let sayNotice = "Say: \u{201C}This session is being recorded for case notes.\u{201D}"
    /// Seconds of only silence from the call before the app says it may not be allowed to record it.
    static let silentCallSeconds = 20

    /// The consent question's button.
    static func consentButton(call: Bool) -> String { call ? "Everyone on the call agreed, record" : "Everyone agreed, record" }

    /// The two channels' text merged in time order, one line per turn: "Staff member: …" or
    /// "Others on the call: …". A new line each time the speaker changes, or after a pause of
    /// over 2 seconds; the app's own phrases are taken out and empty lines dropped. At the same
    /// moment the staff member comes first.
    static func mergeLabelled(staff: [TimedText], others: [TimedText]) -> String {
        let pieces = (staff.map { (who: 0, piece: $0) } + others.map { (who: 1, piece: $0) })
            .enumerated()
            .sorted { a, b in
                if a.element.piece.start != b.element.piece.start { return a.element.piece.start < b.element.piece.start }
                if a.element.who != b.element.who { return a.element.who < b.element.who }
                return a.offset < b.offset
            }
            .map { $0.element }
        var lines: [(who: Int, text: String)] = []
        var lastEnd = -Double.infinity
        for (who, piece) in pieces {
            let text = piece.text.trimmingCharacters(in: .whitespacesAndNewlines)
            if text.isEmpty { continue }
            if let last = lines.last, last.who == who, piece.start - lastEnd <= linePause {
                lines[lines.count - 1].text = last.text + " " + text
                lastEnd = max(lastEnd, piece.end)
            } else {
                lines.append((who, text))
                lastEnd = piece.end
            }
        }
        return lines.compactMap { line -> String? in
            let text = removingOwnPhrases(line.text)
            return text.isEmpty ? nil : (line.who == 0 ? staffLabel : othersLabel) + " " + text
        }.joined(separator: "\n")
    }

    /// The app's name as call_source: plain text (no control, format, private-use or separator
    /// characters), trimmed, cut to 60 characters.
    static func callSourceText(_ name: String?) -> String {
        var plain = String.UnicodeScalarView()
        plain.append(contentsOf: (name ?? "").unicodeScalars.filter { scalar in
            switch scalar.properties.generalCategory {
            case .control, .format, .privateUse, .surrogate, .lineSeparator, .paragraphSeparator: return false
            default: return true
            }
        })
        let trimmed = String(plain).trimmingCharacters(in: .whitespacesAndNewlines)
        var cut = String.UnicodeScalarView()
        cut.append(contentsOf: trimmed.unicodeScalars.prefix(callSourceMaxChars))
        let text = String(cut).trimmingCharacters(in: .whitespacesAndNewlines)
        return text.isEmpty ? "another app" : text
    }

    /// How a recording was made, for recording_consent and add_note's recording object: nothing
    /// from the iPhone (no mode: the server takes the room, as before); the Mac sends "room", or
    /// "call" with call_source (never call_source for the room: the server refuses it).
    static func modeFields(mode: String?, callSource: String?) -> [String: Any] {
        guard let mode else { return [:] }
        guard mode == "call" else { return ["mode": "room"] }
        return ["mode": "call", "call_source": callSourceText(callSource)]
    }

    /// "All sound on this Mac" leaves out the app itself, VoiceOver and the system's speech. These
    /// bundle IDs are matched against Core Audio's process list at run time (exactly, or as the
    /// start of a helper's ID): VoiceOver; the speech synthesis daemon (signed "com.apple.speech",
    /// com.apple.speech.speechsynthesisd); the older System Speech server; and Siri's voices,
    /// which the system's speech can use. Any process whose bundle ID names VoiceOver is left out
    /// too (VoiceOver's helpers, and tools that play its speech on another output).
    static let excludedSoundBundleIDs = ["com.apple.VoiceOver", "com.apple.speech", "com.apple.speech.speechsynthesisd",
                                         "com.apple.speech.synthesis.SpeechSynthesisServer", "com.apple.sirittsd"]

    static func excludedFromAllSound(_ bundleID: String, own: String) -> Bool {
        let id = bundleID.lowercased()
        guard !id.isEmpty else { return false }
        let mine = own.lowercased()
        if !mine.isEmpty && (id == mine || id.hasPrefix(mine + ".")) { return true }
        if id.contains("voiceover") { return true }
        return excludedSoundBundleIDs.contains { id == $0.lowercased() || id.hasPrefix($0.lowercased() + ".") }
    }

    /// Processes that play an app's sound for it: FaceTime's calls are played by avconferenced;
    /// Safari's pages by WebKit's processes (shared with other apps that show web pages, such as
    /// Mail and Messages); Firefox's pages by its plugin-container processes.
    static let soundHelpers: [String: [String]] = [
        "com.apple.facetime": ["com.apple.avconferenced"],
        "com.apple.safari": ["com.apple.webkit.gpu", "com.apple.webkit.webcontent"],
        "org.mozilla.firefox": ["org.mozilla.plugincontainer"],
        "org.mozilla.firefoxdeveloperedition": ["org.mozilla.plugincontainer"],
        "org.mozilla.nightly": ["org.mozilla.plugincontainer"],
    ]
    /// Chromium browsers: a web app installed from one (com.google.Chrome.app.<id>) plays its
    /// sound through the browser's helpers (com.google.Chrome.helper…).
    static let chromiumBrowsers = ["com.google.chrome", "com.microsoft.edgemac", "com.brave.browser"]
    /// An app that shows a call in a web view (WKWebView) and has no audio process of its own:
    /// its sound is played by WebKit's GPU process (which also plays other apps' web pages).
    static let webViewSoundProcesses = ["com.apple.webkit.gpu"]

    /// Whether a process (by bundle ID) plays sound for the chosen app: the app itself, its
    /// helpers (IDs that start with the app's, such as com.microsoft.teams2.helper or
    /// com.pneumasolutions.rim.helper.Plugin), a system helper above, or a Chromium web app's
    /// browser helpers.
    static func playsSoundFor(_ processBundleID: String, app: String) -> Bool {
        let p = processBundleID.lowercased(), a = app.lowercased()
        guard !p.isEmpty, !a.isEmpty else { return false }
        if p == a || p.hasPrefix(a + ".") { return true }
        if (soundHelpers[a] ?? []).contains(p) { return true }
        return chromiumBrowsers.contains { a.hasPrefix($0 + ".app.") && p.hasPrefix($0 + ".helper") }
    }

    /// The processes (by index in `processes`: each one's PID and bundle ID) whose sound is the
    /// chosen app's: its own process, its helpers; when it has none of its own, WebKit's GPU
    /// process (an app with a web view). Empty: nothing to record yet (the tap waits).
    static func soundProcesses(app: String, pid: Int32?, in processes: [(pid: Int32, bundleID: String)]) -> [Int] {
        let own = processes.indices.filter { i in
            (pid.map { $0 > 0 && $0 == processes[i].pid } ?? false) || playsSoundFor(processes[i].bundleID, app: app)
        }
        if !own.isEmpty { return own }
        return processes.indices.filter { webViewSoundProcesses.contains(processes[$0].bundleID.lowercased()) }
    }

    /// The remembered "Call sound from" choice, or "" (All sound) when that app is not running.
    static func rememberedSource(_ stored: String, running: [String]) -> String {
        running.contains(stored) ? stored : ""
    }

    /// Where a stopped recording's note draft is kept (the case-note editor's own key, for a new
    /// note: never an edit or an addendum), so the recording reaches the note after a relaunch.
    static func noteDraftKey(clientId: Int, sessionId: Int?) -> String {
        if let sessionId { return "note-\(clientId)-session-\(sessionId)" }
        return "note-\(clientId)"
    }

    /// "I said the notice": the words to say are in its label, so it is one stop.
    static let noticeToggleLabel = sayNotice + " I said it"
    /// Said once when a call being recorded plays from the speakers.
    static let speakersWarning = "The call is playing from the speakers, so your microphone may record it as your words too. Wear headphones."
    /// Whether an output is a loudspeaker, from Core Audio's transport type and data source codes:
    /// the Mac's own or wired speakers, a display or AirPlay. A USB or Bluetooth device cannot be
    /// told from a headset, so nothing is said for it.
    static func playsFromSpeakers(transport: UInt32, dataSource: UInt32?) -> Bool {
        func code(_ text: String) -> UInt32 { text.utf8.reduce(0) { $0 << 8 | UInt32($1) } }
        if transport == code("bltn") { return dataSource == code("ispk") || dataSource == code("espk") }
        return [code("hdmi"), code("dprt"), code("airp")].contains(transport)
    }
    /// Shown in the menu bar's menu and on the lock screen (no client data) while the call's sound
    /// is not being recorded.
    static let callStatusLine = "Call sound isn't being recorded"
    /// After a call-sound problem, once it is heard again.
    static let callSoundBackMessage = "Call sound is being recorded again."
    /// Seconds of only silence before the microphone only is offered.
    static let silentDropSeconds = 60

    /// What reopening the app means for the recording (macOS can ask for it after the permission
    /// is turned on).
    static let reopenNote = "If macOS asks to quit and reopen the app, reopening ends this recording; what was recorded so far is kept."

    /// The tap or its device could not be made or started (not a refusal: macOS gives a refused
    /// app silence, see noCallSoundMessage).
    static func callStartFailedMessage(appName: String) -> String {
        "Call sound couldn't be recorded. Choose Try again. If it still isn't recorded, open System Settings, Privacy & Security, Screen & System Audio Recording, and check that \(appName) is turned on under System Audio Recording Only. " + reopenNote
    }

    /// The sound device changed and the call's sound could not be picked up again (yet).
    static func deviceChangedMessage(retrying: Bool) -> String {
        retrying
            ? "Call sound stopped being recorded because the sound device changed. Trying again…"
            : "Call sound isn't being recorded because the sound device changed. Choose Try again, or change the sound output back."
    }

    /// After 20 seconds of only silence from the call: it may not have started, or the Mac may not
    /// allow it to be recorded (macOS gives an app that is not allowed only silence).
    static func noCallSoundMessage(appName: String) -> String {
        "No call sound yet. The call may not have started, or System Audio Recording may be off: open System Settings, Privacy & Security, Screen & System Audio Recording, and turn on \(appName) under System Audio Recording Only, then choose Try again. " + reopenNote
    }

    /// Stopped from the menu bar, the Dock or the lock screen, with no case note open for it.
    static func stoppedElsewhereMessage(_ seconds: Int) -> String {
        stoppedMessage(seconds) + ". Open the note to write it."
    }

    /// Stopped with no note open, when its note's draft already holds another recording.
    static func stoppedToRecordingsMessage(_ seconds: Int) -> String {
        stoppedMessage(seconds) + ". Open Recordings to write its note."
    }

    /// Whether a note's draft takes a stopped recording: it names none, names this one, or names
    /// one that is gone or whose note was saved. Never another unsaved recording.
    static func draftTakesRecording(draftRecordingId: String?, newId: String, otherUnsaved: (String) -> Bool) -> Bool {
        guard let existing = draftRecordingId, !existing.isEmpty, existing != newId else { return true }
        return !otherUnsaved(existing)
    }

    /// The chosen call app quit mid-recording (said once; nothing switches by itself).
    static func appClosedMessage(_ name: String) -> String {
        "\(name) closed; recording all sound on this Mac is not started automatically."
    }

    /// Call sound was heard, then none for a minute.
    static let callSoundStoppedMessage = "Call sound stopped being recorded: nothing has come from the call for a minute. If the call is still going, choose Try again."

    /// Quitting while recording: the question, what it means, and the button that quits.
    static func quitQuestion(seconds: Int, starting: Bool) -> (title: String, detail: String, quit: String) {
        if starting {
            return ("Quit before the recording starts?", "Nothing has been recorded yet, so nothing is kept.", "Quit")
        }
        let minutes = seconds / 60
        let title = minutes < 1 ? "Stop the recording and quit?" : "Stop the \(minutes)-minute recording and quit?"
        return (title, "What was recorded is kept on this Mac.", "Stop and Quit")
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
                                   "keep_days": settings.keepDays, "calls": settings.calls, "draft": draft], forKey: key)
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
    /// The same on the Mac from 4.42.0 (4.41.0 never offered it there).
    var recordingAllowed: Bool { recording?.enabled == true && recordingDraft }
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
    /// false: found cut short at launch and its owner has not been told yet (nil: nothing to tell).
    var closedEarlySaid: Bool? = nil
    /// Condensed parts (C1), kept for Try again: valid for the transcript with this SHA-256.
    var condensedKey: String?
    var condensedParts: [String]?
    /// One of the kept parts was cut to fit.
    var condensedShortened: Bool? = nil
    /// 4.42.0: how it was made on the Mac: "room" (the microphone) or "call" (the call's sound on
    /// channel 2, the microphone on channel 1); nil on the iPhone (the room). For a call, the name
    /// of the app its sound came from.
    var mode: String? = nil
    var callSource: String? = nil
    /// 4.42.0 (the Mac): stopped with no case note open for it (from the menu bar, the Dock or the
    /// lock screen); its note's editor attaches it when it next opens, as if Stop were chosen there.
    var awaitingNote: Bool? = nil
    /// Why it stopped when no case note was open ("limit", "noSpace", "failed"; nil: Stop), so its
    /// note's editor says the same as it would have said then.
    var stopReason: String? = nil

    /// Only part of the recording is text.
    var transcriptPartial: Bool { transcript != nil && transcriptComplete == false }
    var isCall: Bool { mode == "call" }

    /// add_note's `recording` object (S6), with mode and call_source from the Mac (4.42.0).
    var notePayload: [String: Any] {
        var payload: [String: Any] = ["recorded_at": recordedAt, "duration_seconds": max(1, min(durationSeconds, RecordingRules.maxSeconds)),
                                      "consent_confirmed_at": consentConfirmedAt, "spoken_notice": spokenNotice]
        for (key, value) in RecordingRules.modeFields(mode: mode, callSource: callSource) { payload[key] = value }
        return payload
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
    /// A call recorded on the Mac (4.42.0), kept as AAC in two channels: 1 the microphone (the
    /// staff member), 2 the call's sound (the others on the call); about 18 MB an hour.
    static let keptCallSettings: [String: Any] = [
        AVFormatIDKey: Int(kAudioFormatMPEG4AAC),
        AVSampleRateKey: 16_000,
        AVNumberOfChannelsKey: 2,
        AVEncoderBitRateKey: 40_000,
    ]
    /// A call's sound is recorded beside the microphone's CAF file as <uuid>-call.caf; the two
    /// channels are written out as <uuid>-staff.caf and <uuid>-others.caf while they are turned
    /// into text, then deleted.
    static let callSuffix = "-call"
    static let channelSuffixes = ["-call", "-staff", "-others"]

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
    /// The call's sound while it is recorded (4.42.0, the Mac).
    static func callURL(_ id: String) -> URL { directory.appendingPathComponent(id + callSuffix + "." + audioExtension) }
    /// A channel of a call written out to be turned into text (deleted after).
    static func channelURL(_ id: String, _ suffix: String) -> URL { directory.appendingPathComponent(id + suffix + "." + audioExtension) }
    /// The recording a file in the folder belongs to: its name without the extension and any
    /// channel suffix.
    static func recordingId(fileName: String) -> String {
        let base = (fileName as NSString).deletingPathExtension
        for suffix in channelSuffixes where base.hasSuffix(suffix) { return String(base.dropLast(suffix.count)) }
        return base
    }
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
        for suffix in channelSuffixes { try? FileManager.default.removeItem(at: channelURL(id, suffix)) }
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
                if let file = (try? AVAudioFile(forReading: cafURL(id))) ?? (try? AVAudioFile(forReading: callURL(id))) {
                    meta.durationSeconds = RecordingRules.recoveredDuration(frames: file.length, sampleRate: file.fileFormat.sampleRate,
                                                                            saved: meta.durationSeconds)
                } else {
                    meta.durationSeconds = max(1, meta.durationSeconds)
                }
                meta.finished = true
                meta.closedEarly = true
                meta.closedEarlySaid = false
                save(meta)
            }
            if fm.fileExists(atPath: cafURL(id).path) || fm.fileExists(atPath: callURL(id).path) { convertWhenReady(id) }
        }
    }

    /// This account's recordings found cut short and not yet told, newest first; marked as told.
    @MainActor static func takeCutShort(owner: Int) -> [RecordingMeta] {
        let found = all(owner: owner).filter { $0.closedEarlySaid == false }
        for var meta in found {
            meta.closedEarlySaid = nil
            save(meta)
        }
        return found
    }

    /// Conversions to AAC under way, by recording id.
    @MainActor private static var conversions: [String: Task<Void, Never>] = [:]

    /// Converts a stopped recording's CAF file to AAC once the phone is unlocked, in background
    /// time that ends (and stops the conversion, leaving the CAF file for next time) if it runs out.
    @MainActor static func convertWhenReady(_ id: String) {
        let fm = FileManager.default
        guard conversions[id] == nil, fm.fileExists(atPath: cafURL(id).path) || fm.fileExists(atPath: callURL(id).path) else { return }
        let time = BackgroundTime()
        conversions[id] = Task { @MainActor in
            defer { conversions[id] = nil; time.end() }
            do { try await waitForProtectedData() } catch { return }
            time.begin("Saving a recording") { conversions[id]?.cancel() }
            let caf = cafURL(id), m4a = m4aURL(id), call = callURL(id)
            // 4.42.0: one rule: a recording is a call if and only if call sound was heard. A call
            // becomes one file of two channels (the microphone, then the call); a recording of
            // the room is the microphone only, and any call file (padding) is dropped. A call
            // left by a closed app whose call file holds only silence becomes the room here.
            var isCall = load(id)?.isCall == true && hasFrames(call)
            if isCall, await !hasSound(call) {
                isCall = false
                if var kept = load(id) {
                    kept.mode = "room"
                    kept.callSource = nil
                    save(kept)
                }
            }
            let converted = isCall ? await convertCallToAAC(mic: caf, call: call, to: m4a) : await convertToAAC(from: caf, to: m4a)
            // Deleted (or every recording removed) meanwhile: nothing is left behind.
            guard fm.fileExists(atPath: metaURL(id).path) else {
                try? fm.removeItem(at: caf)
                try? fm.removeItem(at: call)
                try? fm.removeItem(at: m4a)
                return
            }
            if converted {
                protect(m4a)
                try? fm.removeItem(at: caf)
                try? fm.removeItem(at: call)
            } else {
                try? fm.removeItem(at: m4a)
            }
        }
    }

    /// A CAF file that holds any audio.
    nonisolated static func hasFrames(_ url: URL) -> Bool {
        ((try? AVAudioFile(forReading: url))?.length ?? 0) > 0
    }

    /// Whether a CAF file holds any sound (a sample not 0), read in 10-second pieces.
    nonisolated static func hasSound(_ url: URL) async -> Bool {
        guard let file = try? AVAudioFile(forReading: url),
              let buffer = AVAudioPCMBuffer(pcmFormat: file.processingFormat, frameCapacity: 160_000) else { return false }
        while file.framePosition < file.length {
            if Task.isCancelled { return true }
            guard (try? file.read(into: buffer, frameCount: 160_000)) != nil, buffer.frameLength > 0,
                  let data = buffer.floatChannelData?[0] else { return false }
            for i in 0..<Int(buffer.frameLength) where data[i] != 0 { return true }
        }
        return false
    }

    /// The recording has a call's channel (4.42.0, the Mac): it is a call (call sound was heard),
    /// and its call CAF file holds audio or its kept copy has two channels. A recording of the
    /// room is one channel, whatever call file is beside it.
    nonisolated static func hasCallChannel(_ meta: RecordingMeta) -> Bool {
        guard meta.isCall else { return false }
        if hasFrames(callURL(meta.id)) { return true }
        return ((try? AVAudioFile(forReading: m4aURL(meta.id)))?.fileFormat.channelCount ?? 0) >= 2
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

    /// A call (4.42.0): the microphone's and the call's CAF files written out as one AAC file of
    /// two channels (1 the microphone, 2 the call), the shorter padded with silence, then opened
    /// again to check it has both channels and the longer one's length (within a second).
    nonisolated static func convertCallToAAC(mic: URL, call: URL, to target: URL) async -> Bool {
        try? FileManager.default.removeItem(at: target)
        let staff = try? AVAudioFile(forReading: mic)
        let others = try? AVAudioFile(forReading: call)
        guard let first = staff ?? others else { return false }
        let rate = first.processingFormat.sampleRate
        let frames = max(staff?.length ?? 0, others?.length ?? 0)
        guard frames > 0, (staff?.processingFormat.sampleRate ?? rate) == rate, (others?.processingFormat.sampleRate ?? rate) == rate,
              let stereo = AVAudioFormat(standardFormatWithSampleRate: rate, channels: 2) else { return false }
        do {
            try writeCallAAC(staff, others, frames: frames, format: stereo, to: target)
            let check = try AVAudioFile(forReading: target)
            let kept = Double(check.length) / check.fileFormat.sampleRate
            return check.length > 0 && check.fileFormat.channelCount == 2 && abs(kept - Double(frames) / rate) < 1
        } catch {
            return false
        }
    }

    /// In 10-second pieces; the output file is closed when this returns.
    nonisolated private static func writeCallAAC(_ staff: AVAudioFile?, _ others: AVAudioFile?, frames: Int64,
                                                 format: AVAudioFormat, to target: URL) throws {
        let output = try AVAudioFile(forWriting: target, settings: keptCallSettings, commonFormat: .pcmFormatFloat32, interleaved: false)
        let chunk = AVAudioFrameCount(max(1, format.sampleRate * 10))
        guard let out = AVAudioPCMBuffer(pcmFormat: format, frameCapacity: chunk),
              let left = out.floatChannelData?[0], let right = out.floatChannelData?[1] else { throw CancellationError() }
        func reader(_ file: AVAudioFile?) -> AVAudioPCMBuffer? {
            file.flatMap { AVAudioPCMBuffer(pcmFormat: $0.processingFormat, frameCapacity: chunk) }
        }
        let a = reader(staff), b = reader(others)
        var done: Int64 = 0
        while done < frames {
            if Task.isCancelled { throw CancellationError() }
            let count = AVAudioFrameCount(min(Int64(chunk), frames - done))
            for (file, buffer, channel) in [(staff, a, left), (others, b, right)] {
                var got = 0
                if let file, let buffer, file.framePosition < file.length {
                    try file.read(into: buffer, frameCount: min(count, AVAudioFrameCount(file.length - file.framePosition)))
                    got = Int(buffer.frameLength)
                    if let data = buffer.floatChannelData?[0] { channel.update(from: data, count: got) }
                }
                if got < Int(count) { (channel + got).update(repeating: 0, count: Int(count) - got) }
            }
            out.frameLength = count
            try output.write(from: out)
            done += Int64(count)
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
            let id = recordingId(fileName: name)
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
            .map { recordingId(fileName: $0) }).count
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

/// What records a session's audio: AVAudioRecorder (the iPhone, and the room on the Mac), or on the
/// Mac a call's sound with the microphone (MacCallRecorder, 4.42.0). Both write 16 kHz mono 16-bit
/// linear PCM in CAF files, readable if the app is closed mid-recording.
@MainActor protocol SessionAudioSource: AnyObject {
    var url: URL { get }
    var currentTime: TimeInterval { get }
    func record() -> Bool
    func pause()
    func stop()
    /// The microphone's loudest moment (0 to 1) since this was last asked.
    func takePeak() -> Float
}

extension AVAudioRecorder: SessionAudioSource {
    func takePeak() -> Float {
        updateMeters()
        return pow(10, peakPower(forChannel: 0) / 20)
    }
}

#if os(iOS)
/// 4.49.0: the iPhone's microphone for a session recording. A connected Bluetooth headset's own
/// (hands-free) microphone was chosen by the system, which put the headset into phone-call
/// quality for everything heard in it, VoiceOver included, as on the Mac before 4.48.3. The
/// recording now never allows the hands-free route: it is made with the iPhone's own microphone
/// (or a wired or USB one that is plugged in) while sound still plays to the headset at full
/// quality (A2DP). The microphone is named in the consent question, and a change while recording
/// is said once (SessionRecorder.routeChanged).
enum PhoneMicrophone {
    /// The recording's sound options: Bluetooth for listening only (A2DP), never hands-free; the
    /// speaker, not the earpiece, when nothing else is connected. Nothing is ducked.
    static let options: AVAudioSession.CategoryOptions = [.allowBluetoothA2DP, .defaultToSpeaker]

    /// The microphone the recording uses (the route's input): its name as iOS gives it, its
    /// identity, and whether it is the iPhone's own.
    struct Input: Equatable {
        let name: String
        let uid: String
        let own: Bool
    }

    static func input(_ session: AVAudioSession = .sharedInstance()) -> Input? {
        guard let port = session.currentRoute.inputs.first else { return nil }
        return Input(name: port.portName, uid: port.uid, own: port.portType == .builtInMic)
    }

    /// The Bluetooth headset the sound plays to, by name, or nil.
    static func headset(_ session: AVAudioSession = .sharedInstance()) -> String? {
        session.currentRoute.outputs.first { [.bluetoothA2DP, .bluetoothLE, .bluetoothHFP].contains($0.portType) }?.portName
    }

    /// The end of the consent question: which microphone a recording started now would use
    /// ("" when iOS does not say). The recording's own sound settings are put on for the moment
    /// it takes to read that, and what was set before is put back: nothing is switched on.
    static func consentLine() -> String {
        let session = AVAudioSession.sharedInstance()
        let before = (session.category, session.mode, session.categoryOptions)
        guard (try? session.setCategory(.playAndRecord, mode: .default, options: options)) != nil else { return "" }
        defer { try? session.setCategory(before.0, mode: before.1, options: before.2) }
        // Not yet in the route while nothing is switched on: from the list, a wired or USB
        // microphone that is plugged in (iOS records from it), else the iPhone's own.
        let listed = session.availableInputs ?? []
        let likely = listed.first { $0.portType == .headsetMic || $0.portType == .usbAudio } ?? listed.first { $0.portType == .builtInMic }
        guard let mic = input(session) ?? likely.map({ Input(name: $0.portName, uid: $0.uid, own: $0.portType == .builtInMic) }) else { return "" }
        if mic.own, let headset = headset(session) { return RecordingRules.phoneMicrophoneInsteadLine(mic.name, headset: headset) }
        return RecordingRules.microphoneLine(mic.name)
    }
}
#endif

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
    private var recorder: SessionAudioSource?
    /// Made and ready, waiting for "Recording started" to be said before record() (I-f).
    private var pending: SessionAudioSource?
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
    #if os(iOS)
    /// 4.49.0: the microphone in use (its identity), to say once when it changes while recording.
    private var microphoneUID: String?
    #endif
    /// The last whole minute whose length was saved (F8).
    private var lastSavedMinute = 0
    /// The 10-minute warning has been said for this recording (4.45.0, IP11).
    private var saidLimitWarning = false
    /// Wall-clock time spent recording (I-b), so a recorder that loses time does not shorten it.
    private var wallBefore: TimeInterval = 0
    private var segmentStart: Date?
    /// Told when the recording stops, with what was kept.
    var onStop: ((RecordingMeta, StopReason) -> Void)?
    /// Goes up when VoiceOver should go to the editor's Stop (the controls it was on went away).
    @Published private(set) var focusStopRequests = 0
    /// No sound from the microphone for a minute (the panel shows it until sound is heard).
    @Published private(set) var microphoneSilent = false
    private var microphoneWatch = RecordingRules.MicrophoneWatch()
    private var watchedSeconds = 0
    /// Why it is paused, or why Resume did not work, shown on the panel until it goes on.
    @Published private(set) var pausedNote: String?
    /// The app was to say the notice and could not (the panel says so).
    @Published private(set) var noticeNotSpoken = false

    var activeId: String? { phase == .idle || phase == .stopped ? nil : meta?.id }
    var isActive: Bool { phase == .notice || phase == .recording || phase == .paused }

    #if os(macOS)
    /// 4.42.0: the Mac's one recorder. It belongs to the app, not to a case-note editor, so a
    /// recording carries on while the app is locked (the window then shows only the lock screen)
    /// and can be stopped from the menu bar, the Dock or the lock screen.
    static let macShared = SessionRecorder()
    /// Where a call's sound comes from; set by the editor before begin() for a call.
    var callChoice: MacCallSource?
    /// The recording began as a call: the app did not speak the notice, so spoken_notice is the
    /// staff member's "I said the notice" (MH1), whatever becomes of the call's sound.
    @Published private(set) var startedAsCall = false
    /// "I said the notice": unticked at the start of every call, never ticked for the staff
    /// member; each change is saved with the recording at once, so a crash keeps the answer.
    @Published var noticeSaid = false { didSet { noticeChanged() } }
    /// Why the call's sound is not being recorded, or nil.
    @Published private(set) var callIssue: MacCallIssue?
    /// "Carry on with the microphone only" was chosen: the call's sound is no longer recorded.
    @Published private(set) var callSoundDropped = false
    /// The call plays from the speakers (headphones are suggested; said once a recording).
    @Published private(set) var callOnSpeakers = false
    private var saidSpeakers = false
    /// Keeps the Mac from idle sleep while recording.
    private var activity: NSObjectProtocol?
    /// The Mac went to sleep while recording: that time is not counted (ML6).
    private var asleep = false
    /// The app is quitting (stopForQuit).
    private var quitting = false
    private var workspaceObservers: [NSObjectProtocol] = []
    var isCallRecording: Bool { isActive && meta?.isCall == true }
    /// The call's extras (the notice, problems) are shown.
    var showsCallExtras: Bool { isActive && startedAsCall }
    /// Shown in the menu bar's menu and on the lock screen while the call's sound is not recorded.
    var callStatusLine: String? {
        let lines = [callIssue == nil ? nil : RecordingRules.callStatusLine, microphoneSilent ? RecordingRules.noMicrophoneSoundLine : nil].compactMap { $0 }
        return lines.isEmpty ? nil : lines.joined(separator: ". ")
    }
    #endif

    /// The recorder a case-note editor uses: its own on the iPhone (as before); on the Mac the
    /// app's one recorder (macShared).
    static func forEditor() -> SessionRecorder {
        #if os(macOS)
        return macShared
        #else
        return SessionRecorder()
        #endif
    }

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
        // VoiceOver, headphones keep its speech out (the Record session label says so).
        // 4.49.0: never a Bluetooth headset's hands-free microphone (PhoneMicrophone.options): the
        // iPhone's own records while the headset keeps playing at full quality.
        try session.setCategory(.playAndRecord, mode: .default, options: PhoneMicrophone.options)
        try session.setActive(true)
        // The microphone the recording starts with: a change from it is said (routeChanged).
        microphoneUID = PhoneMicrophone.input(session)?.uid
        #endif
        meta = newMeta
        #if os(macOS)
        startedAsCall = newMeta.isCall
        callSoundDropped = false
        callIssue = nil
        noticeSaid = false
        asleep = false
        #endif
        lastSavedMinute = 0
        saidLimitWarning = false
        microphoneWatch = RecordingRules.MicrophoneWatch()
        microphoneSilent = false
        watchedSeconds = 0
        pausedNote = nil
        noticeNotSpoken = false
        interrupted = false
        pausedByInterruption = false
        pausedSaid = false
        wallBefore = 0
        segmentStart = nil
        SessionRecorder.current = self
        watchSession()
        phase = .notice
        if spokenNotice {
            // Yes only once it has really been said to the end (noticeFinished).
            meta?.spokenNotice = false
            let u = AVSpeechUtterance(string: "This session is being recorded for case notes.")
            u.voice = AVSpeechSynthesisVoice(language: RecordingRules.speechLocale(preferred: Locale.preferredLanguages))
            synth.speak(u)
            // Never stuck on the notice if the synthesizer does not report back.
            noticeFallback = Task { @MainActor [weak self] in
                try? await Task.sleep(nanoseconds: 10_000_000_000)
                self?.noticeFinished(spoken: false)
            }
        } else {
            prepareRecorder()
        }
    }

    fileprivate func noticeFinished(spoken: Bool) {
        guard phase == .notice, pending == nil, recorder == nil else { return }
        noticeFallback?.cancel()
        meta?.spokenNotice = spoken
        noticeNotSpoken = !spoken
        // Not left to start late, over the recording.
        if !spoken { synth.stopSpeaking(at: .immediate) }
        prepareRecorder()
    }

    /// The recorder is made, then "Recording started" is said, and only then does it record, so
    /// the announcement is not in the recording (3 seconds at most waiting for VoiceOver).
    private func prepareRecorder() {
        guard var current = meta else { return }
        #if os(macOS)
        // ML9: a call with no source chosen is recorded as the room (one channel).
        if current.isCall && callChoice == nil {
            current.mode = "room"
            current.callSource = nil
            meta = current
        }
        #endif
        let dir = RecordingStore.prepareDirectory()
        guard let r = makeSource(current, in: dir) else {
            finish(.couldNotStart); return
        }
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

    /// The recorder for this recording: AVAudioRecorder for the room; on the Mac, the call's sound
    /// and the microphone for a call (4.42.0).
    private func makeSource(_ current: RecordingMeta, in dir: URL) -> SessionAudioSource? {
        #if os(macOS)
        if current.isCall, let choice = callChoice {
            let call = MacCallRecorder(micURL: RecordingStore.cafURL(current.id), callURL: RecordingStore.callURL(current.id), source: choice)
            call.onFailure = { [weak self, weak call] in
                guard let call else { return }
                self?.recorderFailed(ObjectIdentifier(call))
            }
            call.onCallIssue = { [weak self] issue in self?.callIssueChanged(issue) }
            call.onSpeakers = { [weak self] onSpeakers in
                guard let self, self.callOnSpeakers != onSpeakers else { return }
                self.callOnSpeakers = onSpeakers
                guard onSpeakers, !self.saidSpeakers else { return }
                self.saidSpeakers = true
                announceQueued(RecordingRules.speakersWarning)
            }
            return call.prepare() ? call : nil
        }
        #endif
        let url = dir.appendingPathComponent(current.id + "." + RecordingStore.audioExtension)
        guard let r = try? AVAudioRecorder(url: url, settings: RecordingStore.recordSettings), r.prepareToRecord() else { return nil }
        r.delegate = self
        r.isMeteringEnabled = true
        return r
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
        if noticeNotSpoken { announceQueued(RecordingRules.noticeNotSpoken) }
        #if os(macOS)
        activity = ProcessInfo.processInfo.beginActivity(options: [.idleSystemSleepDisabled, .userInitiated], reason: "Recording a session")
        if current.isCall {
            RecordingStore.protect(RecordingStore.callURL(current.id))
            // The app cannot speak into the call: the staff member says the notice (said once).
            announceQueued(RecordingRules.sayNotice)
        }
        #endif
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
        var ready = true
        #if os(iOS)
        // Refused while a phone call has the microphone.
        ready = (try? AVAudioSession.sharedInstance().setActive(true)) != nil
        #endif
        if ready && recorder.record() {
            interrupted = false
            pausedByInterruption = false
            pausedNote = nil
            segmentStart = Date()
            phase = .recording
        } else {
            // CH3: still paused (nothing is recorded while Paused shows), and said on every
            // device. Still during a call: "Recording paused" is said again once it has ended.
            if interrupted { pausedSaid = false }
            pausedNote = RecordingRules.couldNotResume
            announce(RecordingRules.couldNotResume)
        }
    }

    func stop() { finish(.staff) }

    #if os(macOS)
    /// The call's sound stopped being recorded (or none came yet), or it is heard again (nil).
    /// Moving to it in the editor reads it; it is also said once when no editor is in front.
    private func callIssueChanged(_ issue: MacCallIssue?) {
        guard showsCallExtras, !callSoundDropped, callIssue != issue else { return }
        let had = callIssue != nil
        let sameWords = callIssue?.message == issue?.message
        callIssue = issue
        let editorInFront = onStop != nil && NSApp.isActive
        if let issue {
            // Said once: not again when only what is offered changes (the microphone only, at 60 s).
            if !editorInFront && !sameWords { announceQueued(onStop == nil ? RecordingRules.callStatusLine + "." : issue.message) }
        } else if had {
            announceQueued(RecordingRules.callSoundBackMessage)
        }
    }

    private func noticeChanged() {
        guard startedAsCall, var current = meta, current.spokenNotice != noticeSaid else { return }
        current.spokenNotice = noticeSaid
        meta = current
        // Saved at once while recording (in the notice phase it is saved when recording starts).
        if recorder != nil { RecordingStore.save(current) }
    }

    /// Try again: a new tap for the call's sound.
    func retryCallSound() {
        guard isCallRecording, !callSoundDropped else { return }
        callIssue = nil
        (recorder as? MacCallRecorder)?.retryCallSound()
    }

    /// "Carry on with the microphone only": the call's sound stops being recorded. If any was
    /// recorded it is kept (CH2) and the recording stays a call; otherwise it becomes a recording
    /// of the room (one channel). "I said the notice" stays, and VoiceOver goes to Stop.
    func carryOnMicrophoneOnly() {
        guard isCallRecording, var current = meta else { return }
        // One rule: a call only if call sound was heard; silence alone becomes the room.
        let kept = ((recorder as? MacCallRecorder)?.dropCallSound() ?? false) || ((pending as? MacCallRecorder)?.dropCallSound() ?? false)
        if !kept {
            current.mode = "room"
            current.callSource = nil
        }
        meta = current
        if recorder != nil { RecordingStore.save(current) }
        callIssue = nil
        callSoundDropped = true
        focusStopRequests += 1
        Task { @MainActor in
            try? await Task.sleep(nanoseconds: 900_000_000)
            announceQueued(kept ? "Only the microphone is recorded from now on. The call sound recorded so far is kept." : "Only the microphone is recorded now.")
        }
    }

    /// A stopped recording no case note was open for: marked to be attached by its note's
    /// editor, and named in that note's draft so it is found after a relaunch (MH3).
    /// Whether it was linked: a draft already naming another recording whose note is not saved
    /// is left alone, and this one waits in Recordings on this Mac. Written at once (also when
    /// the app is quitting, so the link is there after a relaunch).
    @discardableResult
    private func keepForItsNote(_ current: inout RecordingMeta) -> Bool {
        let key = RecordingRules.noteDraftKey(clientId: current.clientId, sessionId: current.sessionId)
        var fields = DraftStore.load(key: key, owner: current.owner) ?? [:]
        guard RecordingRules.draftTakesRecording(draftRecordingId: fields["recording_id"], newId: current.id,
                                                 otherUnsaved: { RecordingStore.load($0).map { !$0.noteSaved } ?? false }) else { return false }
        current.awaitingNote = true
        if fields["recording_id"] != current.id {
            fields["recording_id"] = current.id
            // The box's transcript flag belonged to the draft's earlier recording.
            fields["transcript_in_box"] = ""
        }
        DraftStore.save(fields, key: key, owner: current.owner)
        return true
    }

    /// Quitting, logging out or shutting down: stopped now, and linked to its note's draft at
    /// once even with the editor open (its own draft write would come too late).
    func stopForQuit() {
        quitting = true
        finish(.staff)
        quitting = false
    }
    #endif

    /// Every recording is being removed (sign-out, wipe): stop without telling the editor.
    func abandon() {
        onStop = nil
        noticeFallback?.cancel()
        pendingWait?.cancel()
        synth.stopSpeaking(at: .immediate)
        #if os(macOS)
        pending?.stop()
        #endif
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
        #if os(macOS)
        // One rule: a call only if call sound was heard.
        let callHeard = (recorder as? MacCallRecorder)?.callHeard ?? false
        #endif
        endSegment()
        recorder?.stop()
        recorder = nil
        #if os(macOS)
        // CL5: a recorder made in the notice phase is stopped too (its files closed).
        pending?.stop()
        #endif
        pending = nil
        #if os(macOS)
        let answeredNotice = startedAsCall
        #endif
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
        #if os(macOS)
        // A call (MH1): spoken_notice is whether the staff member ticked "I said the notice",
        // also after "Carry on with the microphone only"; never yes by default.
        if answeredNotice { current.spokenNotice = noticeSaid }
        if current.isCall && !callHeard {
            current.mode = "room"
            current.callSource = nil
        }
        // MH3: no case note is open for it (or the app is quitting): its note's editor attaches
        // it when it next opens.
        var linked = true
        if onStop == nil || quitting {
            current.stopReason = reason.keptName
            linked = keepForItsNote(&current)
        }
        #endif
        RecordingStore.save(current)
        RecordingStore.convertWhenReady(current.id)
        meta = current
        phase = .stopped
        clock.seconds = kept
        #if os(macOS)
        // Stopped from the menu bar, the Dock or the lock screen with no case note open for it:
        // said once (no client's name), after VoiceOver has moved to what is left on screen.
        if onStop == nil {
            Task { @MainActor in
                try? await Task.sleep(nanoseconds: 700_000_000)
                announceQueued(linked ? RecordingRules.stoppedElsewhereMessage(kept) : RecordingRules.stoppedToRecordingsMessage(kept))
            }
        }
        #endif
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
        watchMicrophone(now)
        if now >= RecordingRules.maxSeconds { finish(.limit); return }
        if now >= RecordingRules.limitWarningSeconds, !saidLimitWarning {
            // Once, after whatever VoiceOver is saying; the panel shows the same from now on.
            saidLimitWarning = true
            announceQueued(RecordingRules.limitWarning)
        }
        if now / 60 > lastSavedMinute {
            // Each new minute (F8: never missed when a second is skipped): the length saved, and
            // the free space checked (I-b).
            lastSavedMinute = now / 60
            saveDuration()
            if !RecordingRules.enoughToGoOn(RecordingStore.availableBytes()) { finish(.noSpace) }
        }
    }

    /// A muted or dead microphone: said once and shown, until sound is heard again.
    private func watchMicrophone(_ now: Int) {
        guard let recorder, now > watchedSeconds else { return }
        let sayIt = microphoneWatch.recorded(seconds: now - watchedSeconds, peak: recorder.takePeak())
        watchedSeconds = now
        if microphoneSilent != microphoneWatch.silent { microphoneSilent = microphoneWatch.silent }
        if sayIt { announceQueued(RecordingRules.noMicrophoneSound) }
    }

    private func endSession() {
        timer?.invalidate(); timer = nil
        microphoneSilent = false
        pausedNote = nil
        noticeNotSpoken = false
        #if os(macOS)
        if let activity { ProcessInfo.processInfo.endActivity(activity) }
        activity = nil
        callIssue = nil
        callOnSpeakers = false
        saidSpeakers = false
        callChoice = nil
        startedAsCall = false
        callSoundDropped = false
        workspaceObservers.forEach(NSWorkspace.shared.notificationCenter.removeObserver)
        workspaceObservers = []
        #endif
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
        // ML6: time asleep is not counted (the audio's own clock stops too).
        workspaceObservers.forEach(NSWorkspace.shared.notificationCenter.removeObserver)
        let workspace = NSWorkspace.shared.notificationCenter
        workspaceObservers = [
            workspace.addObserver(forName: NSWorkspace.willSleepNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.wentToSleep() }
            },
            workspace.addObserver(forName: NSWorkspace.didWakeNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.wokeUp() }
            },
        ]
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
            // 4.49.0: a microphone plugged in or taken away while recording is said, once.
            center.addObserver(forName: AVAudioSession.routeChangeNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.routeChanged() }
            },
        ]
        #endif
    }

    #if os(macOS)
    /// The Mac sleeps (a closed lid): the recording pauses, and stays paused when it wakes until
    /// Resume is chosen, as after a call on the iPhone: who is in the room may have changed.
    private func wentToSleep() {
        guard phase == .recording || phase == .notice, !asleep else { return }
        asleep = true
        if phase == .recording { pause() }
    }

    private func wokeUp() {
        guard asleep else { return }
        asleep = false
        // It had not begun yet: it does not begin now.
        if phase == .notice { finish(.staff); return }
        if phase == .recording { pause() }
        guard phase == .paused else { return }
        pausedNote = RecordingRules.pausedBySleep
        announceQueued(RecordingRules.pausedBySleep)
    }
    #endif

    #if os(iOS)
    /// 4.49.0: the sound route changed while a recording is being made. When the microphone is
    /// another one now (a wired headset plugged in, or taken out), its name is said once, after
    /// whatever VoiceOver is saying; headphones connected only for listening change nothing here.
    private func routeChanged() {
        guard isActive, let now = PhoneMicrophone.input() else { return }
        guard now.uid != microphoneUID else { return }
        let first = microphoneUID == nil
        microphoneUID = now.uid
        // Not known when the recording began: nothing changed that could be said.
        if !first { announceQueued(RecordingRules.microphoneChangedMessage(now.name, bluetooth: false)) }
    }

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

extension SessionRecorder.StopReason {
    /// Kept with a recording stopped while no note was open ("limit", "noSpace", "failed"; nil:
    /// Stop), and read back by its note's editor.
    var keptName: String? {
        switch self {
        case .limit: return "limit"
        case .noSpace: return "noSpace"
        case .failed: return "failed"
        default: return nil
        }
    }
    init(keptName: String?) {
        switch keptName {
        case "limit": self = .limit
        case "noSpace": self = .noSpace
        case "failed": self = .failed
        default: self = .staff
        }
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
        Task { @MainActor in self.noticeFinished(spoken: true) }
    }
    nonisolated func speechSynthesizer(_ synthesizer: AVSpeechSynthesizer, didCancel utterance: AVSpeechUtterance) {
        Task { @MainActor in self.noticeFinished(spoken: false) }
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

    /// One recognition, answered once: its text (or timed pieces), a timeout after 120 seconds, or a cancel.
    private final class Recognition<Value>: @unchecked Sendable {
        private let lock = NSLock()
        private var continuation: CheckedContinuation<Value, Error>?
        private var outcome: Result<Value, Error>?
        var task: SFSpeechRecognitionTask?

        func wait(_ c: CheckedContinuation<Value, Error>) {
            lock.lock()
            if let outcome { lock.unlock(); c.resume(with: outcome); return }
            continuation = c
            lock.unlock()
        }

        func finish(_ result: Result<Value, Error>) {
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
        let one = Recognition<String>()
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

    // MARK: 4.42.0: a call recorded on the Mac, one channel at a time

    /// The text of a recording: a call recorded on the Mac is labelled by speaker (channel 1 the
    /// staff member's microphone, channel 2 the call); anything else as before.
    /// A recording with no call channel (the room, or a call whose sound never came: ML9) is
    /// turned into text as one voice.
    static func transcribe(_ meta: RecordingMeta, progress: @escaping @MainActor (Double, String) -> Void) async throws -> String {
        guard Platform.isMac, RecordingStore.hasCallChannel(meta) else {
            return try await transcribe(RecordingStore.audioURL(meta.id), progress: progress)
        }
        return try await transcribeCall(meta.id, progress: progress)
    }

    /// The labelled text so far at most once a second (CL7): merging is redone from the start
    /// each time, so it is not done for every piece.
    @MainActor private final class Throttle {
        private var last = Date.distantPast
        func due() -> Bool {
            let now = Date()
            guard now.timeIntervalSince(last) >= 1 else { return false }
            last = now
            return true
        }
    }

    /// One channel's timed text; a channel that cannot be read counts as silent (CL8), so the
    /// other is still made into text.
    private static func channelText(_ url: URL, progress: @escaping @MainActor (Double, [TimedText]) -> Void) async throws -> [TimedText] {
        guard FileManager.default.fileExists(atPath: url.path) else { return [] }
        do {
            return try await timedText(url, progress: progress)
        } catch TranscriptionError.unreadable {
            return []
        }
    }

    /// Each channel made into timed text on the Mac only, then merged in time order ("Staff
    /// member:" and "Others on the call:" lines). The kept AAC file's channels are written out to
    /// two CAF files beside it for this and deleted after; before it is made, the CAF files.
    private static func transcribeCall(_ id: String, progress: @escaping @MainActor (Double, String) -> Void) async throws -> String {
        let fm = FileManager.default
        let staffURL: URL, othersURL: URL
        var written: [URL] = []
        defer { for url in written { try? fm.removeItem(at: url) } }
        if fm.fileExists(atPath: RecordingStore.m4aURL(id).path) {
            staffURL = RecordingStore.channelURL(id, "-staff")
            othersURL = RecordingStore.channelURL(id, "-others")
            written = [staffURL, othersURL]
            do { try splitChannels(RecordingStore.m4aURL(id), into: [staffURL, othersURL]) } catch { throw TranscriptionError.unreadable }
            written.forEach(RecordingStore.protect)
        } else {
            staffURL = RecordingStore.cafURL(id)
            othersURL = RecordingStore.callURL(id)
        }
        let throttle = await Throttle()
        let staff = try await channelText(staffURL) { done, pieces in
            guard throttle.due() else { return }
            progress(done / 2, RecordingRules.mergeLabelled(staff: pieces, others: []))
        }
        let others = try await channelText(othersURL) { done, pieces in
            guard throttle.due() else { return }
            progress(0.5 + done / 2, RecordingRules.mergeLabelled(staff: staff, others: pieces))
        }
        return RecordingRules.mergeLabelled(staff: staff, others: others)
    }

    /// A two-channel file written out as one mono CAF file per channel (16 kHz 16-bit, as recorded).
    private static func splitChannels(_ source: URL, into targets: [URL]) throws {
        let input = try AVAudioFile(forReading: source)
        let format = input.processingFormat
        guard Int(format.channelCount) >= targets.count,
              let mono = AVAudioFormat(standardFormatWithSampleRate: format.sampleRate, channels: 1) else { throw TranscriptionError.unreadable }
        let outputs = try targets.map {
            try AVAudioFile(forWriting: $0, settings: RecordingStore.recordSettings, commonFormat: .pcmFormatFloat32, interleaved: false)
        }
        let chunk = AVAudioFrameCount(max(1, format.sampleRate * 10))
        guard let buffer = AVAudioPCMBuffer(pcmFormat: format, frameCapacity: chunk),
              let one = AVAudioPCMBuffer(pcmFormat: mono, frameCapacity: chunk), let target = one.floatChannelData?[0] else { throw TranscriptionError.unreadable }
        while input.framePosition < input.length {
            try Task.checkCancellation()
            try input.read(into: buffer, frameCount: chunk)
            if buffer.frameLength == 0 { break }
            for (channel, output) in outputs.enumerated() {
                guard let data = buffer.floatChannelData?[channel] else { continue }
                target.update(from: data, count: Int(buffer.frameLength))
                one.frameLength = buffer.frameLength
                try output.write(from: one)
            }
        }
    }

    /// One channel's speech as timed pieces, on the device only (as transcribe).
    private static func timedText(_ url: URL, progress: @escaping @MainActor (Double, [TimedText]) -> Void) async throws -> [TimedText] {
        if #available(iOS 26, macOS 26, *) {
            return try await timedWithAnalyzer(url, progress: progress)
        }
        return try await timedWithRecognizer(url, progress: progress)
    }

    @available(iOS 26, macOS 26, *)
    private static func timedWithAnalyzer(_ url: URL, progress: @escaping @MainActor (Double, [TimedText]) -> Void) async throws -> [TimedText] {
        guard SpeechTranscriber.isAvailable,
              let supported = await SpeechTranscriber.supportedLocale(equivalentTo: locale) else { throw TranscriptionError.notOnDevice }
        let transcriber = SpeechTranscriber(locale: supported, preset: .transcription)
        // The language model, if not on the Mac yet (a download of the model only; no audio is sent).
        if let request = try await AssetInventory.assetInstallationRequest(supporting: [transcriber]) {
            try await request.downloadAndInstall()
        }
        let file: AVAudioFile
        do { file = try AVAudioFile(forReading: url) } catch { throw TranscriptionError.unreadable }
        let total = Double(file.length) / max(1, file.processingFormat.sampleRate)
        let analyzer = SpeechAnalyzer(modules: [transcriber])
        let collector = Task { () -> [TimedText] in
            var pieces: [TimedText] = []
            for try await result in transcriber.results {
                let start = CMTimeGetSeconds(result.range.start)
                let end = CMTimeGetSeconds(CMTimeRangeGetEnd(result.range))
                pieces.append(TimedText(start: start.isFinite ? start : 0, end: end.isFinite ? end : 0, text: String(result.text.characters)))
                await progress(total > 0 && end.isFinite ? min(1, end / total) : 0, pieces)
            }
            return pieces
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

    /// macOS 14 and 15: in parts of at most 50 seconds cut at quiet moments, as withRecognizer,
    /// each word with its time in the recording.
    private static func timedWithRecognizer(_ url: URL, progress: @escaping @MainActor (Double, [TimedText]) -> Void) async throws -> [TimedText] {
        guard let recognizer = SFSpeechRecognizer(locale: locale), recognizer.supportsOnDeviceRecognition else { throw TranscriptionError.notOnDevice }
        guard await speechAllowed() else { throw TranscriptionError.notAllowed }
        let file: AVAudioFile
        do { file = try AVAudioFile(forReading: url) } catch { throw TranscriptionError.unreadable }
        let format = file.processingFormat
        let rate = format.sampleRate
        let total = file.length
        let blockFrames = max(1, Int64(rate * RecordingRules.quietBlockSeconds))
        var pieces: [TimedText] = []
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
            // The audio never leaves the Mac: on-device recognition only, always.
            request.requiresOnDeviceRecognition = true
            request.shouldReportPartialResults = false
            request.addsPunctuation = true
            request.taskHint = .dictation
            request.append(buffer)
            request.endAudio()
            let offset = Double(start) / rate
            pieces += try await recognizeTimed(recognizer, request).map {
                TimedText(start: offset + $0.start, end: offset + $0.end, text: $0.text)
            }
            start = end
            await progress(Double(start) / Double(max(1, total)), pieces)
        }
        return pieces
    }

    private static func recognizeTimed(_ recognizer: SFSpeechRecognizer, _ request: SFSpeechAudioBufferRecognitionRequest) async throws -> [TimedText] {
        let one = Recognition<[TimedText]>()
        return try await withTaskCancellationHandler {
            try await withCheckedThrowingContinuation { (c: CheckedContinuation<[TimedText], Error>) in
                one.wait(c)
                one.task = recognizer.recognitionTask(with: request) { result, error in
                    if let result, result.isFinal {
                        one.finish(.success(result.bestTranscription.segments.map {
                            TimedText(start: $0.timestamp, end: $0.timestamp + $0.duration, text: $0.substring)
                        }))
                    } else if let error {
                        // A part with no speech in it (a silence) is not a failure.
                        let code = (error as NSError).code
                        one.finish(code == 1110 || code == 203 ? .success([]) : .failure(error))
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
            // Each said once when it happens; shown for as long as it is so.
            if paused, let note = recorder.pausedNote { Text(note) }
            if recorder.microphoneSilent { Text(RecordingRules.noMicrophoneSound) }
            if recorder.noticeNotSpoken { Text(RecordingRules.noticeNotSpoken) }
            // 4.45.0 (IP11): the 6-hour limit, shown for the last 10 minutes (said once then).
            if let notice = RecordingRules.limitNotice(clock.seconds) {
                Label(notice, systemImage: "exclamationmark.triangle").font(.callout.weight(.semibold))
            }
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

/// Open while a recording is being started (the wait for recording_consent); closed by Cancel and
/// by the form going away. An object, so it can be read after the form has gone.
@MainActor final class RecordingStartGate {
    private(set) var isOpen = false
    func open() { isOpen = true }
    func close() { isOpen = false }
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
    if meta.isCall { text += ", a call with sound from \(meta.callSource ?? RecordingRules.allSoundSource)" }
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
            ScopedForEach("recording", recordings) { meta in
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
                    }.destructiveTint()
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
                let text = try await OnDeviceTranscriber.transcribe(meta) { done, partial in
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
    /// The recording's text is shown (4.45.0, IP14).
    @State private var showingText = false

    private var length: Double { player?.duration ?? Double(meta.durationSeconds) }

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Recording") {
                Section {
                    Text("\(meta.clientName), \(formatDateTime(meta.recordedAt)), \(RecordingRules.durationWords(meta.durationSeconds))")
                    Button { toggle() } label: {
                        Label(playingNow ? "Pause" : "Play", systemImage: playingNow ? "pause.circle" : "play.circle")
                            .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    // 4.44.0: on the Mac Space plays or pauses, as in other players; its name says so.
                    .onMac {
                        $0.keyboardShortcut(.space, modifiers: [])
                            .accessibilityLabel(playingNow ? "Pause (Space)" : "Play (Space)")
                    }
                    Button { skip(-15) } label: {
                        Label("Back 15 seconds", systemImage: "gobackward.15").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    Button { skip(15) } label: {
                        Label("Forward 15 seconds", systemImage: "goforward.15").frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                    }
                    // 4.45.0 (IP14): the position in words above the slider, which had no visible
                    // name or time. Hidden from VoiceOver: the slider says the same as its value.
                    Text("Position: \(spoken(position)) of \(spoken(length))")
                        .font(.callout.monospacedDigit())
                        .accessibilityHidden(true)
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
                // 4.45.0 (IP14): the text the app already holds, beside the sound, for anyone who
                // cannot hear the recording. It was reachable only through "Write the note".
                // Not selectable: a system Copy would have no expiry (it may name the client).
                if let transcript = meta.transcript?.trimmingCharacters(in: .whitespacesAndNewlines), !transcript.isEmpty {
                    Section {
                        // A button on the Mac, where a folded group in a form cannot be opened
                        // from the keyboard or by VoiceOver (FoldedRows; round 1, MR2).
                        FoldedRows(show: "Show the text of the recording", hide: "Hide the text of the recording", isExpanded: $showingText) {
                            Text(transcript).font(.callout).readingText()
                        } label: {
                            Text("Text of the recording").frame(minHeight: 44, alignment: .leading)
                        }
                    } footer: {
                        Text(meta.transcriptComplete == false
                             ? "Turned into text on this device. The text is not complete yet."
                             : "Turned into text on this device; it may contain mistakes.")
                            .foregroundStyle(Color.secondaryText)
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
            RoutedStack {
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
