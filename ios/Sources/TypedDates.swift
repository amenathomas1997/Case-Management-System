import SwiftUI

// MARK: - 4.43.0 typed date and time boxes
//
// The owner, a VoiceOver user, found the date and time pickers hard to use: every date and time
// in the iPhone and Mac apps is now typed into a text box, one box per date and one per time,
// read back as MM/DD/YYYY or "2:30 PM", with one error when the app can't read it. The rules
// (what is read, what is refused, the labels and the messages) are in TypedDateRules, the same
// as the Android app's; the boxes are TypedDateField and TypedTimeField. A form never saves
// while one of its boxes holds text it could not read: the boxes report that text to the form's
// TypedEntries, and the form's save refuses with its one error (TypedEntries.problem).

/// What the date and time boxes read and refuse, and how they label and word their errors.
/// Pure (Foundation only), so tests/ios_api_regression.py compiles and runs it.
enum TypedDateRules {
    struct Day: Equatable, Hashable, Comparable {
        let year: Int
        let month: Int
        let day: Int
        static func < (a: Day, b: Day) -> Bool { (a.year, a.month, a.day) < (b.year, b.month, b.day) }
    }

    struct Time: Equatable {
        let hour: Int      // 0 to 23
        let minute: Int
    }

    enum DateReading: Equatable { case empty, day(Day), unreadable }
    enum TimeReading: Equatable { case empty, time(Time), needsAmPm, unreadable }
    /// A box's text checked against its field: a day (or time) to keep, empty, or the error.
    enum DateCheck: Equatable { case empty, day(Day), problem(String) }
    enum TimeCheck: Equatable { case empty, time(Time), problem(String) }

    /// Years outside these are typing slips (0226, 20266), whatever the field allows.
    static let earliestYear = 1900
    static let latestYear = 2100

    private static let monthNames = ["january", "february", "march", "april", "may", "june", "july",
                                     "august", "september", "october", "november", "december"]

    static func daysIn(month: Int, year: Int) -> Int {
        switch month {
        case 2: return (year % 4 == 0 && year % 100 != 0) || year % 400 == 0 ? 29 : 28
        case 4, 6, 9, 11: return 30
        default: return 31
        }
    }

    static func isReal(_ d: Day) -> Bool {
        d.month >= 1 && d.month <= 12 && d.day >= 1 && d.day <= daysIn(month: d.month, year: d.year)
    }

    /// The month a name or its first three letters or more stands for ("dec", "sept", "december").
    static func month(named token: String) -> Int? {
        guard token.count >= 3 else { return nil }
        for (i, name) in monthNames.enumerated() where name.hasPrefix(token) {
            return i + 1
        }
        return nil
    }

    /// The day `offset` days from `d` (today, yesterday and tomorrow).
    static func adding(_ offset: Int, to d: Day) -> Day {
        var c = DateComponents()
        c.year = d.year; c.month = d.month; c.day = d.day
        var calendar = Calendar(identifier: .gregorian)
        calendar.timeZone = TimeZone(identifier: "UTC") ?? .current
        guard let date = calendar.date(from: c),
              let moved = calendar.date(byAdding: .day, value: offset, to: date) else { return d }
        let m = calendar.dateComponents([.year, .month, .day], from: moved)
        return Day(year: m.year ?? d.year, month: m.month ?? d.month, day: m.day ?? d.day)
    }

    private static func number(_ token: Substring, digits: ClosedRange<Int>) -> Int? {
        guard digits.contains(token.count), token.allSatisfy({ $0.isASCII && $0.isNumber }) else { return nil }
        return Int(token)
    }

    /// The year as typed ("26" or "2026"), or nil when none was typed.
    private static func tokensYear(_ s: String) -> Substring? {
        let tokens = s.replacingOccurrences(of: "\\s*[,./-]\\s*|\\s+", with: "|", options: .regularExpression)
            .split(separator: "|", omittingEmptySubsequences: false)
        guard tokens.count == 3, !(s.split(separator: "-").first?.count == 4) else { return nil }
        return tokens[2]
    }

    private static func year(_ token: Substring?, today: Day) -> Int? {
        guard let token else { return today.year }
        if token.count == 2, let y = number(token, digits: 2...2) { return 2000 + y }
        return number(token, digits: 4...4)
    }

    /// Reads a typed date (US month/day order). `today` is today in the site's time zone: the
    /// year of "12/8", and the day of "today", "yesterday" and "tomorrow".
    /// A two-digit year is 20yy, or 19yy when 20yy would be after `latest` (a date of birth, or
    /// anything "today or earlier"); with no latest it is always 20yy.
    static func readDate(_ raw: String, today: Day, latest: Day? = nil) -> DateReading {
        let s = raw.trimmingCharacters(in: .whitespacesAndNewlines).lowercased()
        if s.isEmpty { return .empty }
        if s.contains("|") { return .unreadable }
        switch s {
        case "today": return .day(today)
        case "yesterday": return .day(adding(-1, to: today))
        case "tomorrow": return .day(adding(1, to: today))
        default: break
        }
        var found: Day?
        // ISO: 2026-12-08.
        let iso = s.split(separator: "-", omittingEmptySubsequences: false)
        if iso.count == 3, iso[0].count == 4 {
            if let y = number(iso[0], digits: 4...4), let m = number(iso[1], digits: 1...2), let d = number(iso[2], digits: 1...2) {
                found = Day(year: y, month: m, day: d)
            } else {
                return .unreadable
            }
        } else {
            // One separator between parts: a / - . or comma (spaces around it allowed), or spaces.
            // "12//8" has an empty part and is refused.
            let tokens = s.replacingOccurrences(of: "\\s*[,./-]\\s*|\\s+", with: "|", options: .regularExpression)
                .split(separator: "|", omittingEmptySubsequences: false)
            guard tokens.count == 2 || tokens.count == 3, !tokens.contains(where: \.isEmpty) else { return .unreadable }
            let third = tokens.count == 3 ? tokens[2] : nil
            if let m = number(tokens[0], digits: 1...2), let d = number(tokens[1], digits: 1...2) {
                // 12/8/2026, 12-8-26, 12.8.2026, 12 8 2026, 12/8
                guard let y = year(third, today: today) else { return .unreadable }
                found = Day(year: y, month: m, day: d)
            } else if let m = month(named: String(tokens[0])), let d = number(tokens[1], digits: 1...2) {
                // Dec 8 2026, December 8, 2026, Dec 8
                guard let y = year(third, today: today) else { return .unreadable }
                found = Day(year: y, month: m, day: d)
            } else if let d = number(tokens[0], digits: 1...2), let m = month(named: String(tokens[1])) {
                // 8 Dec 2026, 8 December
                guard let y = year(third, today: today) else { return .unreadable }
                found = Day(year: y, month: m, day: d)
            }
        }
        guard var day = found, isReal(day) else { return .unreadable }
        let typedYear = tokensYear(s)
        if typedYear?.count == 2, let latest, day > latest {
            let earlier = Day(year: day.year - 100, month: day.month, day: day.day)
            if isReal(earlier) { day = earlier }
        }
        return .day(day)
    }

    /// Reads a typed time: 2:30 PM, 2:30pm, 2:30 p, 230p, 2 pm, noon, midnight, or a 24-hour
    /// time (14:30, 1430, 00:15). A 12-hour time with no AM or PM ("2:30", "9") is never guessed.
    static func readTime(_ raw: String) -> TimeReading {
        let s = raw.lowercased().filter { $0 != " " && $0 != "." && $0 != "\t" }
        if s.isEmpty { return .empty }
        if s == "noon" { return .time(Time(hour: 12, minute: 0)) }
        if s == "midnight" { return .time(Time(hour: 0, minute: 0)) }
        var body = Substring(s)
        var suffix: Character?
        for ending in ["am", "pm", "a", "p"] where body.hasSuffix(ending) {
            suffix = ending.first
            body = body.dropLast(ending.count)
            break
        }
        let hourText: Substring, minuteText: Substring?
        if let colon = body.firstIndex(of: ":") {
            hourText = body[..<colon]
            minuteText = body[body.index(after: colon)...]
            guard minuteText?.count == 2 else { return .unreadable }
        } else if body.count >= 3 {
            hourText = body.dropLast(2)
            minuteText = body.suffix(2)
        } else {
            hourText = body
            minuteText = nil
        }
        guard let hour = number(hourText, digits: 1...2) else { return .unreadable }
        var minute = 0
        if let minuteText {
            guard let m = number(minuteText, digits: 2...2), m <= 59 else { return .unreadable }
            minute = m
        }
        if let suffix {
            guard (1...12).contains(hour) else { return .unreadable }
            let h = suffix == "p" ? hour % 12 + 12 : hour % 12
            return .time(Time(hour: h, minute: minute))
        }
        if hour == 0 || (13...23).contains(hour) { return .time(Time(hour: hour, minute: minute)) }
        if (1...12).contains(hour) { return .needsAmPm }
        return .unreadable
    }

    /// MM/DD/YYYY, as every date box shows its date.
    static func shown(_ d: Day) -> String { String(format: "%02d/%02d/%04d", d.month, d.day, d.year) }
    /// "2:30 PM", as every time box shows its time.
    static func shown(_ t: Time) -> String {
        let h = t.hour % 12 == 0 ? 12 : t.hour % 12
        return String(format: "%d:%02d %@", h, t.minute, t.hour < 12 ? "AM" : "PM")
    }
    /// yyyy-MM-dd, as the server takes it.
    static func iso(_ d: Day) -> String { String(format: "%04d-%02d-%02d", d.year, d.month, d.day) }
    /// The day of a yyyy-MM-dd value (its first ten characters), if it is a real one.
    static func day(iso raw: String) -> Day? {
        let parts = raw.prefix(10).split(separator: "-", omittingEmptySubsequences: false)
        guard raw.count >= 10, parts.count == 3, let y = number(parts[0], digits: 4...4),
              let m = number(parts[1], digits: 2...2), let d = number(parts[2], digits: 2...2) else { return nil }
        let day = Day(year: y, month: m, day: d)
        return isReal(day) ? day : nil
    }

    /// The box's label: the field's name with the format inside it, so there is no separate hint.
    /// `note`: more the field needs said, inside the same brackets ("paper releases only"),
    /// before the format, or after it with `noteAfterFormat`.
    static func dateLabel(_ name: String, required: Bool = false, allowsEmpty: Bool = false,
                          note: String? = nil, noteAfterFormat: Bool = false) -> String {
        var parts = ["month/day/year"]
        if let note { if noteAfterFormat { parts.append(note) } else { parts.insert(note, at: 0) } }
        if required { parts.insert("required", at: 0) } else if allowsEmpty { parts.append("leave empty for none") }
        return "\(name) (\(parts.joined(separator: ", ")))"
    }
    static func timeLabel(_ name: String, required: Bool = false) -> String {
        required ? "\(name) (required, for example 2:30 PM)" : "\(name) (for example 2:30 PM)"
    }

    static func unreadableDate(_ name: String, today: Day) -> String { "\(name): enter a date such as \(shown(today))." }
    static func unreadableTime(_ name: String) -> String { "\(name): enter a time such as 2:30 PM." }
    static func needsAmPm(_ name: String) -> String { "\(name): add AM or PM, for example 2:30 PM." }

    /// The range a field allows, in words: "today or earlier", "01/01/2000 to today"…
    static func rangeWords(earliest: Day?, latest: Day?, today: Day) -> String {
        func word(_ d: Day) -> String { d == today ? "today" : shown(d) }
        switch (earliest, latest) {
        case let (e?, l?): return "from \(shown(e)) to \(shown(l))"
        case let (e?, nil): return "\(word(e)) or later"
        case let (nil, l?): return "\(word(l)) or earlier"
        default: return ""
        }
    }

    /// What a date box's text comes to for its range: the day, or why not. The shared case
    /// table (tests/typed_dates_cases.json) names these as a YYYY-MM-DD date or an error code.
    enum DateOutcome: Equatable { case empty, day(Day), unreadable, tooEarly, tooLate }

    static func dateOutcome(_ text: String, today: Day, earliest: Day? = nil, latest: Day? = nil) -> DateOutcome {
        switch readDate(text, today: today, latest: latest) {
        case .empty: return .empty
        case .unreadable: return .unreadable
        case .day(let d):
            // A year outside 1900 to 2100 is a slip, whatever the field allows.
            guard (earliestYear...latestYear).contains(d.year) else { return .unreadable }
            if let e = earliest, d < e { return .tooEarly }
            if let l = latest, d > l { return .tooLate }
            return .day(d)
        }
    }

    /// The table's code for an outcome: "2026-12-08", "unreadable", "too_early" or "too_late".
    static func code(_ outcome: DateOutcome) -> String {
        switch outcome {
        case .empty: return "empty"
        case .day(let d): return iso(d)
        case .unreadable: return "unreadable"
        case .tooEarly: return "too_early"
        case .tooLate: return "too_late"
        }
    }

    /// The table's code for a time: "14:30", "needs_ampm" or "unreadable".
    static func code(_ reading: TimeReading) -> String {
        switch reading {
        case .empty: return "empty"
        case .time(let t): return String(format: "%02d:%02d", t.hour, t.minute)
        case .needsAmPm: return "needs_ampm"
        case .unreadable: return "unreadable"
        }
    }

    /// A date box's text checked for its field: unreadable text, or a day outside the field's
    /// range, is the error the box shows and the form refuses to save with.
    static func checkDate(_ text: String, name: String, today: Day, earliest: Day? = nil, latest: Day? = nil,
                          allowsEmpty: Bool = false) -> DateCheck {
        switch dateOutcome(text, today: today, earliest: earliest, latest: latest) {
        case .empty:
            return allowsEmpty ? .empty : .problem(unreadableDate(name, today: today))
        case .unreadable:
            return .problem(unreadableDate(name, today: today))
        case .tooEarly, .tooLate:
            return .problem("\(name): must be \(rangeWords(earliest: earliest, latest: latest, today: today)).")
        case .day(let d):
            return .day(d)
        }
    }

    static func checkTime(_ text: String, name: String, allowsEmpty: Bool = false) -> TimeCheck {
        switch readTime(text) {
        case .empty: return allowsEmpty ? .empty : .problem(unreadableTime(name))
        case .unreadable: return .problem(unreadableTime(name))
        case .needsAmPm: return .problem(needsAmPm(name))
        case .time(let t): return .time(t)
        }
    }

    /// "Dates, one per line" (the New session form's list of dates): each line a date, maybe
    /// with a time, in the server's form ("2026-12-08" or "2026-12-08 14:30"); a blank line stays
    /// blank, so the server's line numbers are the lines typed. Nil lines and the error naming the
    /// first line that can't be read. A numeric date's year must use the same separator as its
    /// month and day: in "12/8 2030" the 2030 is a time (8:30 PM).
    static func dateLines(_ text: String, today: Day) -> (lines: [String]?, problem: String?) {
        var out: [String] = []
        for raw in text.trimmingCharacters(in: .whitespacesAndNewlines).components(separatedBy: .newlines) {
            let line = raw.trimmingCharacters(in: .whitespaces)
            if line.isEmpty { out.append(""); continue }
            let parts = line.split(whereSeparator: { $0 == " " || $0 == "\t" }).map(String.init)
            var found: String?
            var needsAmPmLine = false
            for n in stride(from: parts.count, through: 1, by: -1) {
                let datePart = parts[..<n].joined(separator: " ")
                if datePart.range(of: "^[0-9]{1,2}\\s*[/.,-]\\s*[0-9]{1,2}\\s+[0-9]+$", options: .regularExpression) != nil { continue }
                guard case .day(let d) = dateOutcome(datePart, today: today) else { continue }
                let rest = parts[n...].joined(separator: " ")
                if rest.isEmpty { found = iso(d); break }
                switch readTime(rest) {
                case .time(let t): found = iso(d) + " " + String(format: "%02d:%02d", t.hour, t.minute)
                case .needsAmPm: needsAmPmLine = true
                default: break
                }
                if found != nil || needsAmPmLine { break }
            }
            if let found { out.append(found); continue }
            if needsAmPmLine {
                return (nil, "Dates: \"\(line)\" needs AM or PM after its time, for example 11/03/2026 2:30 PM.")
            }
            return (nil, "Dates: \"\(line)\" could not be read. Write each date as 11/03/2026, or with a time as 11/03/2026 2:30 PM.")
        }
        return (out, nil)
    }
}

/// The date and time boxes of one form that hold text they could not read (4.43.0). The form
/// keeps one (`@State private var typed = TypedEntries()`), hands it to each of its boxes, and
/// its save starts with `if typed.refuses(&error) { return }`: nothing is saved while a box holds
/// text it could not read, and the form's one error names the box and takes VoiceOver to it.
final class TypedEntries {
    private var problems: [String: (message: String, field: String)] = [:]
    private var order: [String] = []

    /// A box's error and the field name it is shown under, or nil once its text is readable
    /// (or the box has gone).
    func report(_ id: String, _ message: String?, field: String = "") {
        if let message {
            if !order.contains(id) { order.append(id) }
            problems[id] = (message, field)
        } else {
            problems[id] = nil
        }
    }

    /// The first box's error, in the order the boxes first had one.
    var problem: String? { order.lazy.compactMap { self.problems[$0]?.message }.first }

    /// Shows the first box's error as the form's error (showFormError: in the banner, under the
    /// box, VoiceOver taken to the box) and says true; false when every box is readable.
    /// `only`: just these boxes (one row's, where each row of a list saves on its own).
    @MainActor func refuses(_ error: inout String?, only: [String]? = nil) -> Bool {
        guard let id = order.first(where: { problems[$0] != nil && (only?.contains($0) ?? true) }),
              let p = problems[id] else { return false }
        showFormError(p.message, in: &error, field: p.field.isEmpty ? nil : p.field)
        return true
    }
}

/// Today in the site's time zone, and dates on this device's calendar, as TypedDateRules days.
enum TypedDay {
    static var today: TypedDateRules.Day {
        TypedDateRules.day(iso: APIDate.dayCentral(Date())) ?? TypedDateRules.Day(year: 2026, month: 1, day: 1)
    }
    /// The calendar day `date` falls on here (the day a date picker showed).
    static func of(_ date: Date) -> TypedDateRules.Day? { TypedDateRules.day(iso: APIDate.day(date)) }

    /// A box's bound as a day: one that is today here is the site's today, so "today or
    /// earlier" and "today or later" always let today through, wherever the device is.
    static func bound(_ date: Date?) -> TypedDateRules.Day? {
        guard let date else { return nil }
        return Calendar.current.isDateInToday(date) ? today : of(date)
    }

    /// Whether `time` exists on `date`'s day here (not in the hour the clocks skip in spring).
    static func exists(_ time: TypedDateRules.Time, on date: Date) -> Bool {
        Self.time(of: moving(date, to: time)) == time
    }

    /// `date` moved to `day`, its time of day kept (a date-and-time's date box).
    static func moving(_ date: Date, to day: TypedDateRules.Day) -> Date {
        let calendar = Calendar.current
        var c = calendar.dateComponents([.hour, .minute, .second], from: date)
        c.year = day.year; c.month = day.month; c.day = day.day
        return calendar.date(from: c) ?? date
    }

    /// `date` at `time` on the same day (a time box).
    static func moving(_ date: Date, to time: TypedDateRules.Time) -> Date {
        let calendar = Calendar.current
        var c = calendar.dateComponents([.year, .month, .day], from: date)
        c.hour = time.hour; c.minute = time.minute; c.second = 0
        return calendar.date(from: c) ?? date
    }

    static func time(of date: Date) -> TypedDateRules.Time {
        let c = Calendar.current.dateComponents([.hour, .minute], from: date)
        return TypedDateRules.Time(hour: c.hour ?? 0, minute: c.minute ?? 0)
    }
}

extension Binding where Value == String {
    /// A Date as the yyyy-MM-dd day it falls on here; a typed day moves it, its time kept.
    static func typedDay(_ date: Binding<Date>) -> Binding<String> {
        Binding(get: { APIDate.day(date.wrappedValue) },
                set: { if let d = TypedDateRules.day(iso: $0) { date.wrappedValue = TypedDay.moving(date.wrappedValue, to: d) } })
    }

    /// An optional date kept as a switch and a date (hasDue and due): empty is the switch off.
    static func typedDay(on: Binding<Bool>, _ date: Binding<Date>) -> Binding<String> {
        Binding(get: { on.wrappedValue ? APIDate.day(date.wrappedValue) : "" },
                set: {
                    if let d = TypedDateRules.day(iso: $0) {
                        date.wrappedValue = TypedDay.moving(date.wrappedValue, to: d)
                        on.wrappedValue = true
                    } else if $0.isEmpty {
                        on.wrappedValue = false
                    }
                })
    }
}

/// Keeps a box's report in its form's TypedEntries for as long as the box exists (4.43.0, DH1):
/// a box scrolled out of a long form still holds its text, so Save stays refused. The report is
/// cleared only when the box itself goes (switched off, or the form closed), when this is freed.
final class TypedBoxToken: ObservableObject {
    private var entries: TypedEntries?
    private var key = ""

    /// Reports for `key` (and clears an earlier key the box was given).
    func report(_ entries: TypedEntries, _ key: String, _ message: String?, field: String) {
        if let old = self.entries, !self.key.isEmpty, self.key != key { old.report(self.key, nil) }
        self.entries = entries
        self.key = key
        entries.report(key, message, field: field)
    }

    deinit { if !key.isEmpty { entries?.report(key, nil) } }
}

/// The caption, field and error every typed box draws.
private struct TypedBoxFrame<Field: View>: View {
    let label: String
    let errorName: String
    let shownError: String?
    /// Help an organisation wrote for its own field: spoken as the box's hint and shown under it.
    var hint: String? = nil
    @ViewBuilder let field: Field
    @Environment(\.formErrorTarget) private var formTarget

    /// The form's error is about this box: the form shows and says it (errorField), not the box.
    private var formShowsError: Bool {
        formTarget.message != nil && formTarget.field?.caseInsensitiveCompare(errorName) == .orderedSame
    }

    private func detail(_ message: String) -> String {
        guard let colon = message.range(of: ": ") else { return message }
        let rest = message[colon.upperBound...]
        return rest.prefix(1).uppercased() + rest.dropFirst()
    }

    var body: some View {
        let error = formShowsError ? nil : shownError.map { "Error: " + detail($0) }
        VStack(alignment: .leading, spacing: 4) {
            Text(label).font(.caption.weight(.semibold)).foregroundStyle(Color.secondaryText)
                .accessibilityHidden(true)
            field
                .accessibilityLabel(error.map { "\(label), \($0)" } ?? label)
                .helpInLabel(hint ?? "", label: error.map { "\(label), \($0)" } ?? label, inputLabels: [label])
                .errorField(errorName, setsID: false, spokenLabel: SpokenLabel.of(label, help: hint ?? ""))
            if let hint {
                Text(hint).font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
            }
            if let error {
                Text(error)
                    .font(.caption.weight(.semibold))
                    .foregroundStyle(Color.alertRed)
                    .fixedSize(horizontal: false, vertical: true)
                    .accessibilityHidden(true)      // said with the box
            }
        }
        .id(FormFieldID(name: errorName.lowercased()))
    }
}

/// The text field inside a box: no placeholder (DL5), so the format is heard once, in the label.
private struct TypedBoxTextField: View {
    @Binding var text: String
    var focused: FocusState<Bool>.Binding
    let submit: () -> Void

    var body: some View {
        TextField("", text: $text)
            .macCaptioned()     // 4.45.0: a visible box on the Mac's scrolling forms
            .keyboardType(.numbersAndPunctuation)
            .textInputAutocapitalization(.never)
            .autocorrectionDisabled()
            .focused(focused)
            .onSubmit(submit)
    }
}

/// A typed date (4.43.0): one text box, labelled "<name> (month/day/year)", showing MM/DD/YYYY.
/// The bound yyyy-MM-dd value ("" = none, for a box that may be left empty) changes only when
/// the text is a whole, readable date the field allows; on leaving the box (or Return) readable
/// text is rewritten as MM/DD/YYYY, and unreadable text gets its error, shown under the box,
/// said with it, and announced once. Use `Binding.typedDay` for a Date.
struct TypedDateField: View {
    let name: String
    @Binding var day: String
    let entries: TypedEntries
    var required = false
    var allowsEmpty = false
    var earliest: Date? = nil
    var latest: Date? = nil
    /// Registry key: the name when nil (two boxes of one name in a list).
    var id: String? = nil
    /// The name the form's errors about this box start with, when not its name ("Date of the reply 12").
    var errorName: String? = nil
    /// An organisation's help for its own field (CustomFieldEditor).
    var hint: String? = nil
    /// More the label says, inside its brackets ("paper releases only"); after the format with `noteAfterFormat`.
    var note: String? = nil
    var noteAfterFormat = false
    /// A further check of a readable day (a date-and-time's range): its error, or nil.
    var momentProblem: ((TypedDateRules.Day) -> String?)? = nil
    /// Checked again when this changes (the moment a date-and-time's time box moves).
    var recheck: Date? = nil

    @State private var text = ""
    @State private var shownError: String?
    @State private var announced: String?
    @State private var loaded = false
    @FocusState private var focused: Bool
    @StateObject private var token = TypedBoxToken()

    init(_ name: String, day: Binding<String>, entries: TypedEntries, required: Bool = false, allowsEmpty: Bool = false,
         earliest: Date? = nil, latest: Date? = nil, id: String? = nil, errorName: String? = nil, hint: String? = nil,
         note: String? = nil, noteAfterFormat: Bool = false) {
        self.name = name
        self._day = day
        self.entries = entries
        self.required = required
        self.allowsEmpty = allowsEmpty
        self.earliest = earliest
        self.latest = latest
        self.id = id
        self.errorName = errorName
        self.hint = hint
        self.note = note
        self.noteAfterFormat = noteAfterFormat
    }

    /// A Date's day (its time kept). Required by default (DM3): a Date always has a value.
    init(_ name: String, date: Binding<Date>, entries: TypedEntries, required: Bool = true,
         earliest: Date? = nil, latest: Date? = nil, id: String? = nil, errorName: String? = nil, note: String? = nil,
         momentProblem: ((TypedDateRules.Day) -> String?)? = nil, recheck: Date? = nil) {
        self.init(name, day: .typedDay(date), entries: entries, required: required,
                  earliest: earliest, latest: latest, id: id, errorName: errorName, note: note)
        self.momentProblem = momentProblem
        self.recheck = recheck
    }

    private var key: String { id ?? name }
    private var label: String {
        TypedDateRules.dateLabel(name, required: required, allowsEmpty: allowsEmpty, note: note, noteAfterFormat: noteAfterFormat)
    }
    private var latestDay: TypedDateRules.Day? { TypedDay.bound(latest) }

    private func check(_ text: String) -> TypedDateRules.DateCheck {
        let result = TypedDateRules.checkDate(text, name: name, today: TypedDay.today,
                                              earliest: TypedDay.bound(earliest), latest: latestDay,
                                              allowsEmpty: allowsEmpty)
        // The day the form already holds is never refused (a stored date of birth after today
        // stays as it is, as the date picker allowed): only what is typed is held to the range.
        if case .problem = result, case .day(let typed) = TypedDateRules.readDate(text, today: TypedDay.today, latest: latestDay),
           typed == TypedDateRules.day(iso: day) {
            return .day(typed)
        }
        if case .day(let d) = result, let problem = momentProblem?(d) { return .problem(problem) }
        return result
    }

    /// The text for the bound value: MM/DD/YYYY, empty, or a stored value that is not a day as it is.
    private var boundText: String {
        TypedDateRules.day(iso: day).map(TypedDateRules.shown) ?? day
    }

    /// A stored value that is not a calendar day, left as it is: kept, never refused, as before.
    private func isStoredAsIs(_ text: String) -> Bool {
        !day.isEmpty && TypedDateRules.day(iso: day) == nil && text == day
    }

    private func typed(_ text: String) {
        switch check(text) {
        case .day(let d):
            if TypedDateRules.day(iso: day) != d { day = TypedDateRules.iso(d) }
            token.report(entries, key, nil, field: errorName ?? name)
            shownError = nil
        case .empty:
            if !day.isEmpty { day = "" }
            token.report(entries, key, nil, field: errorName ?? name)
            shownError = nil
        case .problem(let message):
            // The error shown stays until the text is readable (it is shown on leaving the box).
            token.report(entries, key, isStoredAsIs(text) ? nil : message, field: errorName ?? name)
        }
    }

    private func leave() {
        switch check(text) {
        case .day(let d):
            text = TypedDateRules.shown(d)
            shownError = nil
        case .empty:
            shownError = nil
        case .problem(let message):
            guard !isStoredAsIs(text) else { shownError = nil; return }
            shownError = message
            if announced != message + "\u{1}" + text {
                announced = message + "\u{1}" + text
                A11y.announce(message, queued: true)
            }
        }
    }

    var body: some View {
        TypedBoxFrame(label: label, errorName: errorName ?? name, shownError: shownError, hint: hint) {
            TypedBoxTextField(text: $text, focused: $focused, submit: leave)
        }
        .onAppear {
            // The bound value only the first time (DH1): a box scrolled back into view keeps
            // what the person typed, and reports it again.
            if !loaded {
                text = boundText
                loaded = true
            }
            typed(text)
        }
        .onValueChange(of: text) { now in if loaded { typed(now) } }
        .onValueChange(of: focused) { now in if !now { leave() } }
        .onValueChange(of: recheck) { _ in if loaded { typed(text) } }
        .onValueChange(of: day) { _ in
            // Set by the form (a draft restored, a template applied): shown, unless being typed,
            // and never over text the box could not read (DH2), which stays with its error.
            guard !focused else { return }
            switch TypedDateRules.readDate(text, today: TypedDay.today, latest: latestDay) {
            case .unreadable: return
            case .day(let d) where TypedDateRules.iso(d) == day: return
            case .empty where day.isEmpty: return
            default: break
            }
            text = boundText
            shownError = nil
        }
    }
}

/// A typed time (4.43.0): one text box, labelled "<name> (required, for example 2:30 PM)",
/// showing "2:30 PM". As TypedDateField: the bound Date's time of day changes only when the text
/// is a whole time that exists that day; unreadable text, or a 12-hour time with no AM or PM,
/// gets its error.
struct TypedTimeField: View {
    let name: String
    @Binding var date: Date
    let entries: TypedEntries
    var required = true
    var id: String? = nil
    var errorName: String? = nil
    /// A further check of a readable time (a date-and-time's range): its error, or nil.
    var momentProblem: ((TypedDateRules.Time) -> String?)? = nil

    @State private var text = ""
    @State private var shownError: String?
    @State private var announced: String?
    @State private var loaded = false
    @FocusState private var focused: Bool
    @StateObject private var token = TypedBoxToken()

    /// Required by default (DM3): a time box always holds a time.
    init(_ name: String, date: Binding<Date>, entries: TypedEntries, required: Bool = true, id: String? = nil,
         errorName: String? = nil, momentProblem: ((TypedDateRules.Time) -> String?)? = nil) {
        self.name = name
        self._date = date
        self.entries = entries
        self.required = required
        self.id = id
        self.errorName = errorName
        self.momentProblem = momentProblem
    }

    private var key: String { id ?? name }
    private var label: String { TypedDateRules.timeLabel(name, required: required) }

    private func check(_ text: String) -> TypedDateRules.TimeCheck {
        let result = TypedDateRules.checkTime(text, name: name)
        guard case .time(let t) = result else { return result }
        // The hour the clocks skip in spring (DL8) is not a time that day.
        if !TypedDay.exists(t, on: date) {
            return .problem("\(name): that time doesn't exist on that day because the clocks change. Choose another time.")
        }
        if let problem = momentProblem?(t) { return .problem(problem) }
        return result
    }

    private func typed(_ text: String) {
        let own = errorName ?? name
        switch check(text) {
        case .time(let t):
            if TypedDay.time(of: date) != t { date = TypedDay.moving(date, to: t) }
            token.report(entries, key, nil, field: own)
            shownError = nil
        case .empty:
            token.report(entries, key, nil, field: own)
        case .problem(let message):
            // A range error names the date box (TypedDateTimeFields), and VoiceOver is taken there.
            token.report(entries, key, message, field: message.hasPrefix(own + ": ") ? own : (errorFieldName(message) ?? own))
        }
    }

    private func leave() {
        switch check(text) {
        case .time(let t):
            text = TypedDateRules.shown(t)
            shownError = nil
        case .empty:
            shownError = nil
        case .problem(let message):
            shownError = message
            if announced != message + "\u{1}" + text {
                announced = message + "\u{1}" + text
                A11y.announce(message, queued: true)
            }
        }
    }

    var body: some View {
        TypedBoxFrame(label: label, errorName: errorName ?? name, shownError: shownError) {
            TypedBoxTextField(text: $text, focused: $focused, submit: leave)
        }
        .onAppear {
            if !loaded {
                text = TypedDateRules.shown(TypedDay.time(of: date))
                loaded = true
            }
            typed(text)
        }
        .onValueChange(of: text) { now in if loaded { typed(now) } }
        .onValueChange(of: focused) { now in if !now { leave() } }
        .onValueChange(of: date) { _ in
            // The date moved (the form, or this pair's date box). Only text that reads as a time
            // is rewritten to the form's time (DH2): unreadable text, and its report, stay.
            guard loaded else { return }
            if !focused, case .time(let t) = TypedDateRules.readTime(text), t != TypedDay.time(of: date) {
                text = TypedDateRules.shown(TypedDay.time(of: date))
                shownError = nil
                return
            }
            typed(text)     // a time refused only for that day (its range, the clocks) is checked again
        }
    }
}

/// A typed time that may be left empty (4.45.0, an administration form's time fields): one text
/// box, labelled "<name> (for example 2:30 PM)", bound to the time as the server takes it
/// ("14:30", or "" for none). As TypedTimeField otherwise: the value changes only when the text
/// is a whole time; unreadable text, or a 12-hour time with no AM or PM, keeps the value and
/// gets its error, shown under the box, said with it, and announced once.
struct TypedOptionalTimeField: View {
    let name: String
    @Binding var time: String
    let entries: TypedEntries
    var required = false
    var id: String? = nil
    var errorName: String? = nil
    var hint: String? = nil

    @State private var text = ""
    @State private var shownError: String?
    @State private var announced: String?
    @State private var loaded = false
    @FocusState private var focused: Bool
    @StateObject private var token = TypedBoxToken()

    init(_ name: String, time: Binding<String>, entries: TypedEntries, required: Bool = false, id: String? = nil,
         errorName: String? = nil, hint: String? = nil) {
        self.name = name
        self._time = time
        self.entries = entries
        self.required = required
        self.id = id
        self.errorName = errorName
        self.hint = hint
    }

    private var key: String { id ?? name }
    private var label: String {
        required ? TypedDateRules.timeLabel(name, required: true) : "\(name) (for example 2:30 PM, leave empty for none)"
    }

    /// "14:30" (or "14:30:00") as a time, if it is one.
    private static func stored(_ value: String) -> TypedDateRules.Time? {
        let parts = value.split(separator: ":")
        guard parts.count >= 2, let h = Int(parts[0]), let m = Int(parts[1]), (0...23).contains(h), (0...59).contains(m) else { return nil }
        return TypedDateRules.Time(hour: h, minute: m)
    }
    private static func value(_ t: TypedDateRules.Time) -> String { String(format: "%02d:%02d", t.hour, t.minute) }

    /// The text for the bound value: "2:30 PM", empty, or a stored value that is not a time as it is.
    private var boundText: String { Self.stored(time).map { TypedDateRules.shown($0) } ?? time }

    private func typed(_ text: String) {
        let own = errorName ?? name
        switch TypedDateRules.checkTime(text, name: name, allowsEmpty: true) {
        case .time(let t):
            if Self.stored(time) != t { time = Self.value(t) }
            token.report(entries, key, nil, field: own)
            shownError = nil
        case .empty:
            if !time.isEmpty { time = "" }
            token.report(entries, key, nil, field: own)
            shownError = nil
        case .problem(let message):
            // A stored value that is not a time is left as it is, never refused.
            token.report(entries, key, text == time && !time.isEmpty ? nil : message, field: own)
        }
    }

    private func leave() {
        switch TypedDateRules.checkTime(text, name: name, allowsEmpty: true) {
        case .time(let t):
            text = TypedDateRules.shown(t)
            shownError = nil
        case .empty:
            shownError = nil
        case .problem(let message):
            guard !(text == time && !time.isEmpty) else { shownError = nil; return }
            shownError = message
            if announced != message + "\u{1}" + text {
                announced = message + "\u{1}" + text
                A11y.announce(message, queued: true)
            }
        }
    }

    var body: some View {
        TypedBoxFrame(label: label, errorName: errorName ?? name, shownError: shownError, hint: hint) {
            TypedBoxTextField(text: $text, focused: $focused, submit: leave)
        }
        .onAppear {
            if !loaded {
                text = boundText
                loaded = true
            }
            typed(text)
        }
        .onValueChange(of: text) { now in if loaded { typed(now) } }
        .onValueChange(of: focused) { now in if !now { leave() } }
        .onValueChange(of: time) { _ in
            // Set by the form (the section read again): shown, unless being typed, and never
            // over text the box could not read, which stays with its error.
            guard loaded, !focused else { return }
            switch TypedDateRules.readTime(text) {
            case .unreadable, .needsAmPm: return
            case .time(let t) where Self.value(t) == time: return
            case .empty where time.isEmpty: return
            default: break
            }
            text = boundText
            shownError = nil
        }
    }
}

/// A date and time (4.43.0): a date box "<name> date" and a time box "<name> time", both
/// required. A range that applied to the moment still applies; its error names the date box.
struct TypedDateTimeFields: View {
    let name: String
    @Binding var date: Date
    let entries: TypedEntries
    var required = true
    /// The moment must be at or after this (now, for a time offered to a client); nil: any.
    var earliest: Date? = nil

    init(_ name: String, date: Binding<Date>, entries: TypedEntries, required: Bool = true, earliest: Date? = nil) {
        self.name = name
        self._date = date
        self.entries = entries
        self.required = required
        self.earliest = earliest
    }

    /// The date box's name, which every range error names.
    private var dateName: String { "\(name) date" }

    private func tooEarly(_ moment: Date) -> String? {
        guard let earliest, moment < earliest else { return nil }
        // An earliest of about now (a time offered must be in the future) is said as now.
        let words = abs(earliest.timeIntervalSinceNow) < 600 ? "now"
            : TypedDay.of(earliest).map { TypedDateRules.shown($0) + " " + TypedDateRules.shown(TypedDay.time(of: earliest)) } ?? "now"
        return "\(dateName): must be \(words) or later."
    }

    var body: some View {
        TypedDateField(dateName, date: $date, entries: entries, required: required, earliest: earliest,
                       momentProblem: earliest == nil ? nil : { day in tooEarly(TypedDay.moving(date, to: day)) },
                       recheck: date)
        TypedTimeField("\(name) time", date: $date, entries: entries, required: required,
                       momentProblem: earliest == nil ? nil : { time in tooEarly(TypedDay.moving(date, to: time)) })
    }
}
