import SwiftUI

/// The owner's one rule for what any device keeps for reading with no signal (4.45.0; the
/// Android app's CachePolicy.kt is the same): at most 30 client records, the ones opened most
/// recently, and nothing older than 14 days. A copy past 14 days is removed when the app opens
/// and refused when it is read, so one that got old while the app stayed open is not shown.
enum CachePolicy {
    static let maxClients = 30
    static let maxAge: TimeInterval = 14 * 24 * 3600
    private static let day: TimeInterval = 24 * 3600

    /// Said in Account settings, where the app says what it keeps on the device.
    static let statement = "With no signal the app shows the last copy it has of your lists and of the \(maxClients) client records you opened most recently. A copy more than 14 days old is not shown and is removed."

    /// Kept under their own time limit, not the 14 days: documents prepared for signing with
    /// no signal carry the time each one runs out (OfflineSigning), and removing the file early
    /// would lose a document a client is waiting to sign.
    static let ownExpiry: Set<String> = ["prepared-signatures"]

    /// A client record's copy: "client-<id>".
    static func isClientRecord(_ key: String) -> Bool {
        guard key.hasPrefix("client-") else { return false }
        let id = key.dropFirst("client-".count)
        return !id.isEmpty && id.allSatisfy { $0.isASCII && $0.isNumber }
    }

    /// Whether a copy saved at `savedAt` may still be shown at `now`: not past 14 days, and not
    /// dated more than a day ahead (a device clock that was wrong).
    static func usable(savedAt: Date, now: Date = Date()) -> Bool {
        now.timeIntervalSince(savedAt) <= maxAge && savedAt.timeIntervalSince(now) <= day
    }

    /// The kept copies to remove, given when each was saved. `checkAge` is false after an
    /// ordinary save, when only the number of client records is held to the limit.
    static func toDrop(saved: [String: Date], now: Date = Date(), checkAge: Bool = true) -> Set<String> {
        var drop = Set<String>()
        if checkAge {
            for (key, at) in saved where !ownExpiry.contains(key) && !usable(savedAt: at, now: now) { drop.insert(key) }
        }
        let clients = saved.filter { isClientRecord($0.key) && !drop.contains($0.key) }
            .sorted { $0.value != $1.value ? $0.value > $1.value : $0.key < $1.key }
        for (key, _) in clients.dropFirst(maxClients) { drop.insert(key) }
        return drop
    }
}

/// The last server reply for a list the app can show with no signal (the client list, the
/// schedule, due follow-ups), kept on this phone for the account that loaded it. Protected
/// like the offline queue and drafts: Application Support, complete file protection, not
/// backed up; removed at sign-out (API.signOut). Read only when the server can't be reached
/// (API.callCached), and shown read-only with when it was saved.
enum OfflineCache {
    private static func url(_ key: String, owner: Int) -> URL? {
        guard owner > 0, !key.isEmpty else { return nil }
        let safe = String(key.unicodeScalars.map {
            CharacterSet.alphanumerics.contains($0) || $0 == "-" || $0 == "_" ? Character($0) : "_"
        })
        var dir = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appendingPathComponent("OfflineCache", isDirectory: true)
        try? FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true)
        var values = URLResourceValues()
        values.isExcludedFromBackup = true
        try? dir.setResourceValues(values)
        dir.appendPathComponent(String(owner), isDirectory: true)
        try? FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true)
        return dir.appendingPathComponent(safe + ".json")
    }

    static func save(_ data: Data, key: String, owner: Int) {
        // Nothing is kept on a phone without a passcode (3.0.39).
        guard API.phoneCanKeepClientData, let url = url(key, owner: owner) else { return }
        #if os(iOS)
        try? data.write(to: url, options: [.atomic, .completeFileProtection])
        #else
        try? data.write(to: url, options: [.atomic])
        #endif
        // 4.45.0: at most 30 client records, the ones opened most recently.
        if CachePolicy.isClientRecord(key) { trim(owner: owner, checkAge: false) }
    }

    /// When each kept copy of one account was saved, by the name it is kept under.
    private static func saved(owner: Int) -> [String: Date] {
        guard owner > 0 else { return [:] }
        let dir = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appendingPathComponent("OfflineCache", isDirectory: true)
            .appendingPathComponent(String(owner), isDirectory: true)
        var found: [String: Date] = [:]
        for name in (try? FileManager.default.contentsOfDirectory(atPath: dir.path)) ?? [] where name.hasSuffix(".json") {
            let at = (try? FileManager.default.attributesOfItem(atPath: dir.appendingPathComponent(name).path))?[.modificationDate] as? Date
            // One whose date cannot be read counts as too old.
            found[String(name.dropLast(".json".count))] = at ?? .distantPast
        }
        return found
    }

    /// Removes what the rule no longer allows for one account.
    static func trim(owner: Int, checkAge: Bool = true, now: Date = Date()) {
        for key in CachePolicy.toDrop(saved: saved(owner: owner), now: now, checkAge: checkAge) { remove(key: key, owner: owner) }
    }

    /// When the app opens: every account's copies past the rule are removed (4.45.0).
    static func trimAll() { for owner in owners() { trim(owner: owner) } }

    /// The saved reply and when it was saved, or nil when there is none for this account.
    static func load(key: String, owner: Int) -> (data: Data, savedAt: Date)? {
        guard let url = url(key, owner: owner), let data = try? Data(contentsOf: url) else { return nil }
        let savedAt = (try? FileManager.default.attributesOfItem(atPath: url.path))?[.modificationDate] as? Date ?? Date()
        // A copy over 14 days old is refused here, when it is read, and removed: the client may
        // have moved to someone else (30 days from 4.0.0; 14, the rule on every device, 4.45.0).
        if !CachePolicy.ownExpiry.contains(key), !CachePolicy.usable(savedAt: savedAt) {
            try? FileManager.default.removeItem(at: url)
            return nil
        }
        return (data, savedAt)
    }

    /// One kept copy, removed when the server refuses it (a client no longer on this caseload).
    static func remove(key: String, owner: Int) {
        guard let url = url(key, owner: owner) else { return }
        try? FileManager.default.removeItem(at: url)
    }

    /// The accounts this phone keeps anything for (4.27.0).
    static func owners() -> [Int] {
        let root = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appendingPathComponent("OfflineCache", isDirectory: true)
        let names = (try? FileManager.default.contentsOfDirectory(atPath: root.path)) ?? []
        return names.compactMap(Int.init).filter { $0 > 0 }
    }

    /// Everything kept for one account: sign-out removes it with the drafts.
    static func removeAll(owner: Int) {
        guard owner > 0 else { return }
        let dir = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appendingPathComponent("OfflineCache", isDirectory: true)
            .appendingPathComponent(String(owner), isDirectory: true)
        try? FileManager.default.removeItem(at: dir)
    }
}

/// The notice over a list shown from the copy kept on this phone: when it was saved, and that
/// nothing can be changed. Said when it appears (and again when a later load still fails).
/// Round 2 (found with WI2-1): the notice is the first row of a list, and a list draws a row
/// again each time it is scrolled back into view, so the same sentence was said again every
/// time the person came back to the top. The sentence last said is remembered (OfflineNoticeSaid):
/// the same one is not said twice running by a row being drawn again. A later load that still
/// fails says it again, as before, and so does another list or another saved time.
struct OfflineNotice: View {
    let savedAt: Date

    var text: String {
        "Showing data saved at \(savedAt.formatted(date: .abbreviated, time: .shortened)); changes are not possible offline"
    }

    var body: some View {
        Label { Text(text) } icon: { Image(systemName: "wifi.slash").accessibilityHidden(true) }
            .font(.callout.weight(.medium))
            .frame(maxWidth: .infinity, alignment: .leading)
            .padding(12)
            .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
            .accessibilityElement(children: .combine)
            .onAppear { if OfflineNoticeSaid.shouldSay(text, last: OfflineNoticeSaid.last) { say() } }
            .onValueChange(of: savedAt) { _ in say() }
    }

    private func say() {
        OfflineNoticeSaid.last = text
        announce(text)
    }
}

/// The offline notice last said (see OfflineNotice). Foundation only: the tests compile the rule.
enum OfflineNoticeSaid {
    @MainActor static var last: String?
    /// A row drawn again says its sentence only when it is not the one said last.
    static func shouldSay(_ text: String, last: String?) -> Bool { text != last }
}
