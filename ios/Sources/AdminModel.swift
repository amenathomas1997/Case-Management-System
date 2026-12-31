import Foundation

// 4.45.0: administration in the iPhone and Mac apps (the owner's decision: every setting can be
// changed on the phone, software updates included). The server describes each of the website's
// administration pages as blocks (admin_section) and takes a form back exactly as a browser
// would send it (admin_save), so ONE screen draws every section, and a section added or changed
// on the server needs no new app. This file is the part with no screen in it (Foundation only):
// reading the blocks, building what is sent, and the rules for the proof of identity and the
// software update. tests/ios_api_regression.py compiles it by itself and runs it over the
// contract's own examples. The Android app's AdminModel.kt is the same, rule for rule.
//
// What is never kept: nothing here writes anywhere. An administration answer (staff names,
// addresses, configuration) lives in memory for its screen only; a secret field's typed value
// and the proof's password, codes and proof id live in memory until they are of no more use.

// MARK: - Reading the server's JSON

/// A JSON object as the server sent it, read leniently: a missing or wrongly typed key is a
/// default, never a crash, so a later server's additions do not break this app.
enum AdminJSON {
    /// A JSON true or false (JSONSerialization hands both numbers and booleans over as NSNumber).
    static func isBool(_ value: Any?) -> Bool {
        guard let n = value as? NSNumber else { return false }
        return CFGetTypeID(n) == CFBooleanGetTypeID()
    }

    /// A string or a number as text; nil for anything else (null, true, a list, an object).
    static func text(_ value: Any?) -> String? {
        if let s = value as? String { return s }
        if let n = value as? NSNumber, !isBool(n) { return n.stringValue }
        return nil
    }

    /// The text under `key`, or nil when it is missing, null or empty.
    static func str(_ object: [String: Any], _ key: String) -> String? {
        guard let s = text(object[key]), !s.isEmpty else { return nil }
        return s
    }

    static func bool(_ object: [String: Any], _ key: String) -> Bool {
        guard let v = object[key], isBool(v) else { return false }
        return (v as? Bool) ?? false
    }

    static func int(_ object: [String: Any], _ key: String) -> Int? {
        if let n = object[key] as? NSNumber, !isBool(n) { return n.intValue }
        if let s = object[key] as? String { return Int(s) }
        return nil
    }

    static func object(_ value: Any?) -> [String: Any]? { value as? [String: Any] }

    static func objects(_ value: Any?) -> [[String: Any]] {
        (value as? [Any])?.compactMap { $0 as? [String: Any] } ?? []
    }

    static func strings(_ value: Any?) -> [String] {
        (value as? [Any])?.compactMap { text($0) }.filter { !$0.isEmpty } ?? []
    }

    /// An object of texts (a query, the errors by field id). PHP writes an empty one as `[]`.
    static func stringMap(_ value: Any?) -> [String: String] {
        guard let o = value as? [String: Any] else { return [:] }
        var out: [String: String] = [:]
        for (k, v) in o { if let s = text(v) { out[k] = s } }
        return out
    }
}

// MARK: - The proof of identity's status

/// Whether identity is proved right now for this app session, and how this account proves it.
struct AdminProof: Equatable {
    var proved = false
    var secondsLeft = 0
    var lastsMinutes = 10
    /// "authenticator" (the account's authenticator app) or "email" (a code is emailed).
    var codeKind = "authenticator"
    /// The password step was done on this app session and its code is still awaited.
    var codeWaiting = false
    /// For how many more seconds the code can still be entered (0 when none is awaited).
    var codeSecondsLeft = 0
    /// The account signs in with Microsoft: "Confirm with Microsoft instead" is offered as well.
    var microsoft = false
}

func parseAdminProof(_ value: Any?) -> AdminProof? {
    guard let o = AdminJSON.object(value) else { return nil }
    var p = AdminProof()
    p.proved = AdminJSON.bool(o, "proved")
    p.secondsLeft = max(0, AdminJSON.int(o, "seconds_left") ?? 0)
    if let m = AdminJSON.int(o, "lasts_minutes"), m > 0 { p.lastsMinutes = m }
    p.codeKind = AdminJSON.str(o, "code_kind") ?? "authenticator"
    p.codeWaiting = AdminJSON.bool(o, "code_waiting")
    p.codeSecondsLeft = max(0, AdminJSON.int(o, "code_seconds_left") ?? 0)
    p.microsoft = AdminJSON.bool(o, "microsoft")
    return p
}

// MARK: - The list of sections

struct AdminSection: Identifiable, Equatable {
    let id: String
    let title: String
    let summary: String
    let group: String
}

/// A step that needs the browser: its name, why, and the website page (nil: not offered at all).
struct AdminWebsiteOnly: Equatable {
    let title: String
    let reason: String
    let url: String?
}

struct AdminSectionGroup: Identifiable, Equatable {
    let title: String
    let sections: [AdminSection]
    var id: String { title }
}

struct AdminHome {
    let sections: [AdminSection]
    let websiteOnly: [AdminWebsiteOnly]
    let proof: AdminProof?

    /// The sections under their group headings, groups in the order they first appear.
    var groups: [AdminSectionGroup] {
        var order: [String] = []
        for s in sections where !order.contains(s.group) { order.append(s.group) }
        return order.map { g in AdminSectionGroup(title: g, sections: sections.filter { $0.group == g }) }
    }
}

func parseAdminSections(_ reply: [String: Any]) -> AdminHome {
    var seen = Set<String>()
    let sections: [AdminSection] = AdminJSON.objects(reply["sections"]).compactMap { s in
        guard let id = AdminJSON.str(s, "id"), seen.insert(id).inserted else { return nil }
        return AdminSection(id: id, title: AdminJSON.str(s, "title") ?? id, summary: AdminJSON.str(s, "summary") ?? "",
                            group: AdminJSON.str(s, "group") ?? "")
    }
    let website: [AdminWebsiteOnly] = AdminJSON.objects(reply["website_only"]).compactMap { w in
        guard let title = AdminJSON.str(w, "title") else { return nil }
        return AdminWebsiteOnly(title: title, reason: AdminJSON.str(w, "reason") ?? "", url: AdminJSON.str(w, "url"))
    }
    return AdminHome(sections: sections, websiteOnly: website, proof: parseAdminProof(reply["proof"]))
}

// MARK: - One section: its blocks

/// A link: to another section (`section`, with `query`), or to a website page (`url`).
struct AdminLink: Equatable {
    let label: String
    let section: String?
    let query: [String: String]
    let anchor: String?
    let url: String?
    let external: Bool
    /// 4.49.0, on a website page (PageRules): `section` is an administration section
    /// (`family: "admin"`), opened with admin_section.
    var toAdmin = false
    /// 4.49.0: the app's own screen for a record ("client" or "track") and the record's id.
    var native: String? = nil
    var nativeId: Int? = nil
}

struct AdminOption: Equatable {
    let value: String
    let label: String
    let group: String?
    let help: String?
    let disabled: Bool
    /// The option as the menu names it: plain, with its group in front when the menu has groups.
    var shown: String {
        guard let group, !group.trimmingCharacters(in: .whitespaces).isEmpty else { return label }
        return "\(group): \(label)"
    }
}

/// One field of a form. `id` is the server's (errors are keyed by it); `name` is the key it is
/// sent under; `key` tells it apart from every other field on the page (what the person entered
/// is kept by it). `value` is a text value, `values` a multiple choice's, `checked` a toggle's.
struct AdminField: Equatable {
    var type: String
    var id: String
    /// The id, or "<form id>/<id>" when two forms of the page have a field with the same id.
    var key: String
    var name: String
    var label: String
    var help = ""
    var required = false
    var value = ""
    var values: [String] = []
    var checked = false
    var onValue = "1"
    var options: [AdminOption] = []
    var multiple = false
    var placeholder: String?
    var maxLength: Int?
    var min: String?
    var max: String?
    var step: String?
    var lang: String?
    var format: String?
    /// Shown, not edited.
    var readOnly = false
    /// False for a field a browser would not send either (a disabled one).
    var sent = true
    var error: String?
    /// A secret field: whether a value is stored (nil when the page does not say). The value itself never arrives.
    var stored: Bool?
    var accept: [String] = []

    var isSecret: Bool { type == "secret" }
    var isFile: Bool { type == "file" }
}

/// A button of a form. `name` may be nil (nothing extra is sent).
struct AdminAction: Equatable {
    let label: String
    let name: String?
    let value: String
    let style: String
    let confirm: String?
    let proof: Bool
    let disabled: Bool
    let websiteOnly: Bool
    let reason: String?
    let url: String?
    var danger: Bool { style == "danger" }
    var primary: Bool { style == "primary" }
}

struct AdminRowValue: Equatable {
    let label: String
    let text: String
}

struct AdminRow {
    /// Its place on the page, for the screen's own view identity.
    let id: String
    let title: String
    let values: [AdminRowValue]
    let links: [AdminLink]
    let forms: [AdminForm]
    /// The row's text, a line each: its title, then "label: text" for each value.
    var lines: [String] {
        (title.trimmingCharacters(in: .whitespaces).isEmpty ? [] : [title])
            + values.map { $0.label.trimmingCharacters(in: .whitespaces).isEmpty ? $0.text : "\($0.label): \($0.text)" }
    }
}

struct AdminTable {
    let caption: String
    let columns: [String]
    let rows: [AdminRow]
}

/// One thing drawn on a section's screen, top to bottom.
enum AdminItem {
    case heading(level: Int, text: String, anchor: String?)
    case text(String)
    case link(AdminLink)
    case table(AdminTable)
    case form(AdminForm)
    /// An input field, inside a form.
    case input(AdminField)
}

/// An item with its place on the page ("b3", "f2/5", "b4/r1/f3/0"), the screen's view identity.
struct AdminBlock: Identifiable {
    let id: String
    let item: AdminItem
}

/// A form as the server drew it. `section`, `query` and `hidden` go back untouched.
/// `websiteOnly`: it posts to a page the apps do not run; its buttons open `url` on the website.
struct AdminForm {
    let id: String
    let section: String
    let method: String
    let query: [String: String]
    /// Texts, or lists of texts (the page's `name[]` hidden inputs): sent back exactly as they came.
    let hidden: [String: Any]
    let items: [AdminBlock]
    let actions: [AdminAction]
    let websiteOnly: Bool
    let url: String?
    let hasFile: Bool
    /// 4.49.0, on a website page: the form belongs to an administration section
    /// (`family: "admin"`): it is sent with admin_save.
    var toAdmin = false
    /// 4.49.0: the page this form is on was drawn with an administrator's powers (`as_admin`).
    /// The form says so when it is sent (page_save), however long ago it was drawn, so the
    /// server refuses it rather than run it without those powers.
    var drawnAsAdmin = false

    /// Every input field, in reading order.
    var fields: [AdminField] {
        items.compactMap { if case .input(let f) = $0.item { return f } else { return nil } }
    }
    var isFilter: Bool { method == "get" }
    /// The button Command-S presses on the Mac: the form's main step, else its only button.
    var mainAction: AdminAction? {
        let usable = actions.filter { !$0.disabled && !$0.websiteOnly && !$0.danger }
        return usable.first(where: \.primary) ?? (usable.count == 1 ? usable.first : nil)
    }
}

struct AdminMessage: Equatable {
    let text: String
    let type: String
}

/// One section as read: its title, the notices to say on arrival, and its blocks top to bottom.
struct AdminPage {
    let section: String
    let query: [String: String]
    let title: String
    let messages: [AdminMessage]
    let blocks: [AdminBlock]
    let proof: AdminProof?
    /// 4.49.0, a website page read by an administrator: whether it was drawn with their powers
    /// (`as_admin`), and whether it has more to show once they confirm it is them (`admin_parts`).
    var asAdmin = false
    var adminParts = false

    private static func forms(in blocks: [AdminBlock]) -> [AdminForm] {
        blocks.flatMap { block -> [AdminForm] in
            switch block.item {
            case .form(let f): return [f] + forms(in: f.items)
            case .table(let t): return t.rows.flatMap { $0.forms.flatMap { [$0] + forms(in: $0.items) } }
            default: return []
            }
        }
    }
    /// Every form on the page, forms inside table rows included.
    var forms: [AdminForm] { AdminPage.forms(in: blocks) }

    /// The anchors of the page's headings (a save names one to move to).
    var anchors: Set<String> {
        Set(blocks.compactMap { if case .heading(_, _, let a) = $0.item { return a } else { return nil } })
    }
    /// The block of the heading with `anchor`.
    func blockId(anchor: String) -> String? {
        blocks.first { if case .heading(_, _, let a) = $0.item { return a == anchor } else { return false } }?.id
    }
}

func parseAdminLink(_ o: [String: Any]) -> AdminLink? {
    guard let label = AdminJSON.str(o, "label") else { return nil }
    let section = AdminJSON.str(o, "section")
    let url = AdminJSON.str(o, "url")
    if section == nil && url == nil { return nil }
    var link = AdminLink(label: label, section: section, query: AdminJSON.stringMap(o["query"]), anchor: AdminJSON.str(o, "anchor"),
                         url: url, external: AdminJSON.bool(o, "external") || section == nil)
    // 4.49.0: where a link on a website page leads (PageRules.target).
    link.toAdmin = AdminJSON.str(o, "family") == "admin"
    if let native = AdminJSON.str(o, "native"), let id = AdminJSON.int(o, "id"), id > 0 {
        link.native = native
        link.nativeId = id
    }
    return link
}

func parseAdminMessages(_ value: Any?) -> [AdminMessage] {
    AdminJSON.objects(value).compactMap { m in
        AdminJSON.str(m, "text").map { AdminMessage(text: $0, type: AdminJSON.str(m, "type") ?? "success") }
    }
}

func parseAdminAction(_ o: [String: Any]) -> AdminAction? {
    guard let label = AdminJSON.str(o, "label") else { return nil }
    return AdminAction(label: label, name: AdminJSON.str(o, "name"), value: AdminJSON.text(o["value"]) ?? "",
                       style: AdminJSON.str(o, "style") ?? "secondary", confirm: AdminJSON.str(o, "confirm"),
                       proof: AdminJSON.bool(o, "proof"), disabled: AdminJSON.bool(o, "disabled"),
                       websiteOnly: AdminJSON.bool(o, "website_only"), reason: AdminJSON.str(o, "reason"), url: AdminJSON.str(o, "url"))
}

/// Reads blocks. It knows which field ids two forms of the page share, so each field gets a key
/// of its own (what is typed in one form never shows in another).
struct AdminParser {
    static let inputTypes: Set<String> = ["text", "multiline", "number", "toggle", "choice", "date", "time", "datetime", "colour", "secret", "file"]
    static let displayTypes: Set<String> = ["heading", "note", "link", "table", "form"]

    private var shared: Set<String> = []
    /// 4.49.0: the page was drawn with an administrator's powers; each of its forms carries it.
    private var asAdmin = false

    /// `blocks`: the page's blocks as the server sent them.
    init(blocks: Any?, asAdmin: Bool = false) {
        self.asAdmin = asAdmin
        var counts: [String: Int] = [:]
        AdminParser.countFieldIds(AdminJSON.objects(blocks), inForm: false, into: &counts)
        shared = Set(counts.filter { $0.value > 1 }.keys)
    }

    private static func isField(_ o: [String: Any]) -> Bool {
        o["name"] != nil && AdminJSON.str(o, "name") != nil && !displayTypes.contains(AdminJSON.str(o, "type") ?? "")
    }

    private static func countFieldIds(_ items: [[String: Any]], inForm: Bool, into counts: inout [String: Int]) {
        for o in items {
            let type = AdminJSON.str(o, "type") ?? ""
            if inForm, isField(o) {
                let id = AdminJSON.str(o, "id") ?? AdminJSON.str(o, "name") ?? ""
                counts[id, default: 0] += 1
            } else if type == "form" {
                countFieldIds(AdminJSON.objects(o["fields"]), inForm: true, into: &counts)
            } else if type == "table" {
                for row in AdminJSON.objects(o["rows"]) {
                    for form in AdminJSON.objects(row["forms"]) {
                        countFieldIds(AdminJSON.objects(form["fields"]), inForm: true, into: &counts)
                    }
                }
            }
        }
    }

    func field(_ o: [String: Any], formId: String) -> AdminField? {
        guard let name = AdminJSON.str(o, "name") else { return nil }
        // A kind of field this app does not know yet (a later server): typed as text, so it can still be changed.
        let sentType = AdminJSON.str(o, "type") ?? ""
        let type = AdminParser.inputTypes.contains(sentType) ? sentType : "text"
        let id = AdminJSON.str(o, "id") ?? name
        var f = AdminField(type: type, id: id, key: shared.contains(id) ? "\(formId)/\(id)" : id, name: name,
                           label: AdminJSON.str(o, "label") ?? name)
        f.help = AdminJSON.str(o, "help") ?? ""
        f.required = AdminJSON.bool(o, "required")
        let raw = o["value"]
        f.value = AdminJSON.text(raw) ?? ""
        f.values = AdminJSON.strings(raw)
        f.checked = AdminJSON.isBool(raw) && (raw as? Bool) == true
        if o["on_value"] != nil, let on = AdminJSON.text(o["on_value"]) { f.onValue = on }
        f.options = AdminJSON.objects(o["options"]).map { p in
            let value = AdminJSON.text(p["value"]) ?? ""
            return AdminOption(value: value, label: AdminJSON.str(p, "label") ?? value, group: AdminJSON.str(p, "group"),
                               help: AdminJSON.str(p, "help"), disabled: AdminJSON.bool(p, "disabled"))
        }
        f.multiple = AdminJSON.bool(o, "multiple")
        f.placeholder = AdminJSON.str(o, "placeholder")
        if let limits = AdminJSON.object(o["limits"]) {
            if let m = AdminJSON.int(limits, "max_length"), m > 0 { f.maxLength = m }
            f.min = AdminJSON.str(limits, "min")
            f.max = AdminJSON.str(limits, "max")
            f.step = AdminJSON.str(limits, "step")
        }
        f.lang = AdminJSON.str(o, "lang")
        f.format = AdminJSON.str(o, "format")
        let disabled = AdminJSON.bool(o, "disabled")
        f.readOnly = AdminJSON.bool(o, "read_only") || disabled
        // `send` is on every read-only field: false means a browser would leave the box out.
        f.sent = !(disabled || (AdminJSON.isBool(o["send"]) && !AdminJSON.bool(o, "send")))
        f.error = AdminJSON.str(o, "error")
        if AdminJSON.isBool(o["stored"]) { f.stored = AdminJSON.bool(o, "stored") }
        f.accept = AdminJSON.strings(o["accept"])
        return f
    }

    func form(_ o: [String: Any], fallbackId: String) -> AdminForm {
        let id = AdminJSON.str(o, "id") ?? fallbackId
        return AdminForm(id: id, section: AdminJSON.str(o, "section") ?? "", method: AdminJSON.str(o, "method") == "get" ? "get" : "post",
                         query: AdminJSON.stringMap(o["query"]), hidden: AdminJSON.object(o["hidden"]) ?? [:],
                         items: items(o["fields"], inForm: true, path: id, formId: id),
                         actions: AdminJSON.objects(o["actions"]).compactMap(parseAdminAction),
                         websiteOnly: AdminJSON.bool(o, "website_only"), url: AdminJSON.str(o, "url"), hasFile: AdminJSON.bool(o, "has_file"),
                         toAdmin: AdminJSON.str(o, "family") == "admin", drawnAsAdmin: asAdmin)
    }

    func table(_ o: [String: Any], path: String) -> AdminTable {
        let rows = AdminJSON.objects(o["rows"]).enumerated().map { index, r -> AdminRow in
            let rowPath = "\(path)/r\(index)"
            return AdminRow(id: rowPath, title: AdminJSON.str(r, "title") ?? "",
                            values: AdminJSON.objects(r["values"]).compactMap { v in
                                AdminJSON.str(v, "text").map { AdminRowValue(label: AdminJSON.str(v, "label") ?? "", text: $0) }
                            },
                            links: AdminJSON.objects(r["links"]).compactMap(parseAdminLink),
                            forms: AdminJSON.objects(r["forms"]).enumerated().map { form($0.element, fallbackId: "\(rowPath)/f\($0.offset)") })
        }
        return AdminTable(caption: AdminJSON.str(o, "caption") ?? "", columns: AdminJSON.strings(o["columns"]), rows: rows)
    }

    /// The blocks of a page, or the items of a form (`inForm`: fields are read too), in order.
    /// A block type this app does not know is left out; one with words is shown as words.
    func items(_ value: Any?, inForm: Bool, path: String, formId: String = "") -> [AdminBlock] {
        var out: [AdminBlock] = []
        for (index, o) in AdminJSON.objects(value).enumerated() {
            let id = path.isEmpty ? "b\(index)" : "\(path)/\(index)"
            let type = AdminJSON.str(o, "type") ?? ""
            let item: AdminItem?
            // In a form, "text" is a text field (it has a name); a paragraph there is a "note".
            if inForm, AdminParser.isField(o) {
                item = field(o, formId: formId).map { .input($0) }
            } else {
                switch type {
                case "heading":
                    let level = Swift.min(4, Swift.max(2, AdminJSON.int(o, "level") ?? (inForm ? 3 : 2)))
                    item = AdminJSON.str(o, "text").map { .heading(level: level, text: $0, anchor: AdminJSON.str(o, "anchor")) }
                case "text", "note":
                    item = AdminJSON.str(o, "text").map { .text($0) }
                case "link":
                    item = parseAdminLink(o).map { .link($0) }
                case "table":
                    item = .table(table(o, path: id))
                case "form":
                    item = .form(form(o, fallbackId: id))
                default:
                    item = nil
                }
            }
            if let item { out.append(AdminBlock(id: id, item: item)) }
        }
        return out
    }
}

/// The answer to admin_section, or the page a save drew in its own answer (`fallbackSection`
/// and `fallbackQuery`: where it was asked).
func parseAdminPage(_ reply: [String: Any], fallbackSection: String = "", fallbackQuery: [String: String] = [:]) -> AdminPage {
    let asAdmin = AdminJSON.bool(reply, "as_admin")
    let parser = AdminParser(blocks: reply["blocks"], asAdmin: asAdmin)
    return AdminPage(section: AdminJSON.str(reply, "section") ?? fallbackSection,
                     query: reply["query"] != nil ? AdminJSON.stringMap(reply["query"]) : fallbackQuery,
                     title: AdminJSON.str(reply, "title") ?? "", messages: parseAdminMessages(reply["messages"]),
                     blocks: parser.items(reply["blocks"], inForm: false, path: ""), proof: parseAdminProof(reply["proof"]),
                     asAdmin: asAdmin, adminParts: AdminJSON.bool(reply, "admin_parts"))
}

// MARK: - What is sent

/// A file chosen for a file field: memory only, sent once with its form.
struct AdminFile: Equatable {
    let name: String
    let data: Data
}

/// What the person entered in one field, kept by the field's key. Memory only.
enum AdminEntry: Equatable {
    case text(String)
    case flag(Bool)
    case list([String])
    case file(AdminFile)
}

/// Where the website would go after a save.
struct AdminNext: Equatable {
    let section: String
    let query: [String: String]
    let anchor: String?
    /// 4.49.0, after a website page's save: the page went to an administration section.
    var toAdmin = false
}

func parseAdminNext(_ value: Any?) -> AdminNext? {
    guard let o = AdminJSON.object(value), let section = AdminJSON.str(o, "section") else { return nil }
    return AdminNext(section: section, query: AdminJSON.stringMap(o["query"]), anchor: AdminJSON.str(o, "anchor"),
                     toAdmin: AdminJSON.str(o, "family") == "admin")
}

/// 4.49.0: a file a website page answered with (a spreadsheet, a ZIP, a PDF, a page to print):
/// its name, as the server's Content-Disposition gave it, and where it is while it is offered.
struct AdminFileAnswer: Equatable {
    let name: String
    let url: URL
}

/// One administration request's answer. `status` 0 with `network`: no answer came.
struct AdminAnswer {
    var status = 0
    var reply: [String: Any] = [:]
    var network = false
    /// The sentence to show for a refusal: the server's `error`, or why no answer came.
    var message = ""
    /// 4.49.0: the answer was a file (a website page's download), kept where it is offered from.
    var file: AdminFileAnswer? = nil
    /// 4.49.0: the answer was a file that could not be kept on this device (`message` says
    /// why). What the page did to send it is done; there is nothing to open.
    var fileLost = false

    var ok: Bool { (200...299).contains(status) && AdminJSON.bool(reply, "ok") }
    var proof: AdminProof? { parseAdminProof(reply["proof"]) }
    var proofRequired: Bool { status == 403 && AdminJSON.bool(reply, "proof_required") }
    var errors: [String: String] { AdminJSON.stringMap(reply["errors"]) }

    static func lost(_ message: String) -> AdminAnswer { AdminAnswer(status: 0, reply: [:], network: true, message: message) }
}

/// What a save's answer means for the screen.
enum AdminSaveOutcome {
    /// Saved: say `message`, then read `next` (or show `page`, the page as the server drew it in its answer).
    case saved(message: String, next: AdminNext?, page: AdminPage?, proof: AdminProof?)
    /// Refused: nothing was saved and what was typed stays. `errors` are by field id.
    case refused(summary: String, errors: [String: String], proof: AdminProof?)
    /// Identity must be confirmed first; then the same request is sent once more.
    case needsProof(message: String, proof: AdminProof?)
    /// The step is done on the website.
    case website(message: String, url: String?)
    /// The permission was taken away: say so; Administration closes when `me` confirms it.
    case leave(message: String)
    /// The app session ended: the app's own sign-in is asked for. Nothing was saved, nothing is sent again.
    case signedOut(message: String)
    /// No answer came: whether it was saved is not known. Never sent again by the app.
    case unknown(message: String)
    /// The page stopped part way and the server said so (500 with its own sentence, round 1):
    /// it may be half done. Shown as an error, in the server's words; never "saved", never sent
    /// again; the section can be read again to see what was kept.
    case stopped(message: String)
}

/// A save that waits for the proof of identity: the request exactly as it was built when the
/// button was pressed, so confirming identity sends what was typed and nothing is typed again.
/// It is sent once more, never twice: `takeForRetry` gives it the first time only.
final class AdminPendingSave {
    let form: AdminForm
    let action: AdminAction?
    let body: [String: Any]
    private(set) var retried = false

    init(form: AdminForm, action: AdminAction?, body: [String: Any]) {
        self.form = form
        self.action = action
        self.body = body
    }

    func takeForRetry() -> [String: Any]? {
        if retried { return nil }
        retried = true
        return body
    }
}

enum AdminRules {
    static let permission = "admin"

    /// The Administration entry shows only once `me` has said the account holds the Administration permission.
    static func entryShown(permsLoaded: Bool, perms: [String]) -> Bool { permsLoaded && perms.contains(permission) }
    static let noPermission = "Your account does not have the Administration permission. Ask an administrator if you need it."
    static let homeIntro = "Everything an administrator changes on the website can be changed here. A step that changes who can sign in, or what the system runs, first asks you to confirm it is you."
    static let entrySummary = "Settings, users, offices, wording, connections and software update"

    /// How long to wait for an ordinary administration answer, a download, and a step that runs to its end on the server (seconds).
    static let wait: TimeInterval = 60
    static let downloadWait: TimeInterval = 120
    static let longWait: TimeInterval = 600

    /// A save in these sections can run for minutes (a database upgrade, an install from the website's own page).
    static func saveWait(section: String) -> TimeInterval { section == "upgrade" || section == "update" ? longWait : downloadWait }

    /// Under a secret field: only whether one is stored. Nil when the page does not say.
    static func secretNote(stored: Bool?) -> String? {
        switch stored {
        case true?: return "A value is stored. Leave empty to keep it"
        case false?: return "Nothing stored"
        case nil: return nil
        }
    }

    /// One switch of a several-choices field, as it is said: the field's name (with "required"),
    /// then the option, its help and the field's error (round 1, WI11: the switches were named
    /// by the option alone, so "Mondays" out of context said nothing of what it was for).
    static func choiceName(field: String, option: String, help: String?, error: String?) -> String {
        let parts = ["\(field), \(option)", help ?? "", error.map { "Error: \($0)" } ?? ""]
            .map { $0.trimmingCharacters(in: .whitespacesAndNewlines) }.filter { !$0.isEmpty }
        return parts.joined(separator: ", ")
    }

    /// Whether a secret field's own help already says that a value is kept and that leaving the
    /// box empty keeps it ("A key is saved — leave blank to keep it.").
    static func helpSaysStored(_ help: String) -> Bool {
        let h = help.lowercased()
        let kept = h.contains("saved") || h.contains("stored") || h.contains("is set") || h.contains("on file")
        let leave = h.contains("leave") && (h.contains("blank") || h.contains("empty"))
        return kept && leave
    }

    /// A field's hint, read as part of its label: the server's help, an example, and its limits.
    static func hint(_ f: AdminField) -> String? {
        var parts: [String] = []
        // The app's own note about a stored value, unless the page's help already says it (round
        // 1, MR8: the AI key box said "a value is stored, leave it empty" twice, in two wordings).
        if f.isSecret, let note = secretNote(stored: f.stored), !(f.stored == true && helpSaysStored(f.help)) { parts.append(note) }
        var help = f.help.trimmingCharacters(in: .whitespacesAndNewlines)
        while help.hasSuffix(".") { help.removeLast() }
        if !help.isEmpty { parts.append(help) }
        if !f.isSecret, let example = f.placeholder?.trimmingCharacters(in: .whitespacesAndNewlines), !example.isEmpty {
            parts.append("for example \(example)")
        }
        if f.type == "number" {
            switch (f.min, f.max) {
            case let (lo?, hi?): parts.append("from \(lo) to \(hi)")
            case let (lo?, nil): parts.append("\(lo) or more")
            case let (nil, hi?): parts.append("\(hi) or less")
            default: break
            }
        }
        if f.type == "text", let most = f.maxLength, most <= 20 { parts.append("at most \(most) characters") }
        return parts.isEmpty ? nil : parts.joined(separator: "; ")
    }

    /// The field's name as shown and said: the server's label, with "required" in it.
    static func label(_ f: AdminField) -> String {
        guard f.required, !f.readOnly, f.label.range(of: "required", options: .caseInsensitive) == nil else { return f.label }
        return "\(f.label) (required)"
    }

    /// What a field holds now: what the person entered (`entered`, by field key), or what the server sent.
    static func text(_ f: AdminField, _ entered: [String: AdminEntry]) -> String {
        if case .text(let s)? = entered[f.key] { return s }
        return f.isSecret ? "" : f.value
    }
    static func ticked(_ f: AdminField, _ entered: [String: AdminEntry]) -> Bool {
        if case .flag(let b)? = entered[f.key] { return b }
        return f.checked
    }
    static func picked(_ f: AdminField, _ entered: [String: AdminEntry]) -> [String] {
        if case .list(let l)? = entered[f.key] { return l }
        return f.values
    }
    static func file(_ f: AdminField, _ entered: [String: AdminEntry]) -> AdminFile? {
        if case .file(let file)? = entered[f.key] { return file }
        return nil
    }

    /// `entered` with `f` set to `entry`: a value put back to what the server sent is no longer
    /// an entry (nothing is "not saved yet" then), and an emptied secret or file is none either.
    static func setting(_ entry: AdminEntry?, for f: AdminField, in entered: [String: AdminEntry]) -> [String: AdminEntry] {
        var out = entered
        switch entry {
        case nil: out[f.key] = nil
        case .text(let s)?: out[f.key] = (f.isSecret ? s.isEmpty : s == f.value) ? nil : .text(s)
        case .flag(let b)?: out[f.key] = b == f.checked ? nil : .flag(b)
        case .list(let l)?: out[f.key] = l == f.values ? nil : .list(l)
        case .file(let file)?: out[f.key] = .file(file)
        }
        return out
    }

    /// A date-and-time field's value ("2026-12-08T14:30") as its day and its time of day.
    static func dateTimeParts(_ value: String) -> (day: String, time: String) {
        guard let t = value.firstIndex(where: { $0 == "T" || $0 == " " }) else { return (String(value.prefix(10)), "") }
        return (String(value[..<t].prefix(10)), String(value[value.index(after: t)...].prefix(5)))
    }
    /// The value for a day and a time: none without a day; midnight when only the day is given.
    static func dateTime(day: String, time: String) -> String {
        if day.isEmpty { return time.isEmpty ? "" : "T\(time)" }
        return "\(day)T\(time.isEmpty ? "00:00" : time)"
    }

    /// The form as a browser would post it: its hidden values, every field under its own name
    /// (changed or not), and the pressed button. Left out, as a browser leaves them out: a secret
    /// or a file the person did not touch, a toggle that is off, a multiple choice with nothing
    /// ticked, and a disabled field. A read-only field goes back as it came.
    static func post(_ form: AdminForm, action: AdminAction?, entered: [String: AdminEntry]) -> [String: Any] {
        var post: [String: Any] = [:]
        for (k, v) in form.hidden {
            if let s = AdminJSON.text(v) { post[k] = s } else if v is [Any] { post[k] = AdminJSON.strings(v) }
        }
        for f in form.fields where f.sent {
            if f.isSecret {
                // Sent only when something was typed in it: an untouched secret keeps the stored one.
                if case .text(let typed)? = entered[f.key], !typed.isEmpty, !f.readOnly { post[f.name] = typed }
            } else if f.isFile {
                continue
            } else if f.type == "toggle" {
                if f.readOnly ? f.checked : ticked(f, entered) { post[f.name] = f.onValue }
            } else if f.type == "choice", f.multiple {
                let chosen = f.readOnly ? f.values : picked(f, entered)
                if !chosen.isEmpty { post[f.name] = chosen }
            } else if f.type == "choice" {
                let v = f.readOnly ? f.value : text(f, entered)
                // Radio buttons with none chosen send nothing; a menu always sends its choice.
                if !v.isEmpty || f.options.contains(where: { $0.value.isEmpty }) { post[f.name] = v }
            } else {
                post[f.name] = f.readOnly ? f.value : text(f, entered)
            }
        }
        if let name = action?.name { post[name] = action?.value ?? "" }
        return post
    }

    /// The files chosen in `form`, by field name, or nil when there are none.
    static func files(_ form: AdminForm, entered: [String: AdminEntry]) -> [String: Any]? {
        var out: [String: Any] = [:]
        for f in form.fields where f.isFile && f.sent && !f.readOnly {
            if let chosen = file(f, entered) { out[f.name] = ["name": chosen.name, "data": chosen.data.base64EncodedString()] }
        }
        return out.isEmpty ? nil : out
    }

    /// The whole admin_save request for `form` with `action` pressed.
    static func saveBody(_ form: AdminForm, action: AdminAction?, entered: [String: AdminEntry]) -> [String: Any] {
        var body: [String: Any] = ["section": form.section, "query": form.query, "post": post(form, action: action, entered: entered)]
        if let files = files(form, entered: entered) { body["files"] = files }
        return body
    }

    /// The admin_section request for a section and its page's own query.
    static func readBody(section: String, query: [String: String]) -> [String: Any] {
        query.isEmpty ? ["section": section] : ["section": section, "query": query]
    }

    /// A filter form (method get): the section's query to read it again with.
    static func filterQuery(_ form: AdminForm, action: AdminAction?, entered: [String: AdminEntry]) -> [String: String] {
        var q = form.query
        for (k, v) in form.hidden { if let s = v as? String { q[k] = s } }
        for f in form.fields where f.sent && !f.isSecret && !f.isFile {
            if f.multiple {
                // 4.49.0: a group of ticked boxes (a custom report's columns) is one text in the
                // query: each item followed by `listSeparator` (so one item alone still reads as
                // a list: "city" + separator); the server splits it for the page and sends it
                // back the same way, so reading the page again keeps the choice. With nothing
                // ticked the name is left out (also when the query read before held one).
                let chosen = (f.readOnly ? f.values : picked(f, entered)).filter { !$0.isEmpty }
                if chosen.isEmpty { q.removeValue(forKey: f.name) } else { q[f.name] = chosen.map { $0 + listSeparator }.joined() }
                continue
            }
            if f.type == "toggle" { if ticked(f, entered) { q[f.name] = f.onValue } } else { q[f.name] = text(f, entered) }
        }
        if let name = action?.name { q[name] = action?.value ?? "" }
        return q
    }

    /// 4.49.0: what ends each item of a list in a page's query: U+001F, the unit separator
    /// (no value a person can choose holds it).
    static let listSeparator = "\u{1F}"

    /// `entered` without anything typed in `fields`' secret and file fields (after a save returns: never kept).
    static func withoutSecrets(_ fields: [AdminField], _ entered: [String: AdminEntry]) -> [String: AdminEntry] {
        let drop = Set(fields.filter { $0.isSecret || $0.isFile }.map(\.key))
        return entered.filter { !drop.contains($0.key) }
    }

    /// `entered` without `form`'s fields (it was saved: the server's values are the ones to show).
    static func withoutForm(_ form: AdminForm, _ entered: [String: AdminEntry]) -> [String: AdminEntry] {
        let drop = Set(form.fields.map(\.key))
        return entered.filter { !drop.contains($0.key) }
    }

    /// `entered` for a page just read: what belongs to a field no longer on it goes, and so does
    /// a value that is now what the server has (nothing is "not saved yet" about it).
    static func kept(_ entered: [String: AdminEntry], on page: AdminPage) -> [String: AdminEntry] {
        var fields: [String: AdminField] = [:]
        for form in page.forms { for f in form.fields { fields[f.key] = f } }
        var out: [String: AdminEntry] = [:]
        for (key, entry) in entered {
            guard let f = fields[key], !f.readOnly else { continue }
            if let still = setting(entry, for: f, in: [:])[key] { out[key] = still }
        }
        return out
    }

    /// What is typed that reading the section again would replace (text and choices; a tick alone is not).
    static func hasTyped(_ entered: [String: AdminEntry]) -> Bool {
        entered.values.contains { if case .flag = $0 { return false } else { return true } }
    }

    static let proofMarginSeconds = 5

    /// Whether the proof read at `receivedAt` still stands at `now` (with a few seconds in hand for the request).
    static func provedNow(_ proof: AdminProof?, receivedAt: Date, now: Date) -> Bool {
        guard let proof, proof.proved else { return false }
        return now.timeIntervalSince(receivedAt) < Double(proof.secondsLeft - proofMarginSeconds)
    }

    /// Whether the password step read at `receivedAt` is still waiting for its code at `now`:
    /// the proof sheet then opens at the code field, not at the password.
    static func codeStillWaiting(_ proof: AdminProof?, receivedAt: Date, now: Date) -> Bool {
        guard let proof, proof.codeWaiting, !proof.proved else { return false }
        return now.timeIntervalSince(receivedAt) < Double(proof.codeSecondsLeft - proofMarginSeconds)
    }

    /// A proof id as the server makes it (64 hex digits); anything else is not kept or sent.
    static func isProofId(_ s: String?) -> Bool {
        guard let s, s.utf8.count == 64 else { return false }
        return s.utf8.allSatisfy { ($0 >= 48 && $0 <= 57) || ($0 >= 97 && $0 <= 102) }
    }

    /// The proof id an answer to `action` leaves the app holding, given the one it holds (`held`):
    /// the id told once in the answer that says `proved:true`; none after a new password step,
    /// after an answer whose status says nothing is proved, and after `proof_required`.
    static func proofIdAfter(action: String, answer: AdminAnswer, held: String?) -> String? {
        proofIdAfter(action: action, answer: answer, held: held, carried: held)
    }

    /// The same, knowing the id the request carried when it was sent (`carried`). Round 2
    /// (IOS2-17): "nothing is proved" in an answer is about the id that request carried. When a
    /// newer proof was given while the request was on its way (the id held now is another one),
    /// a slow answer to the older request does not make the app forget the new id.
    static func proofIdAfter(action: String, answer: AdminAnswer, held: String?, carried: String?) -> String? {
        if answer.network { return held }
        if answer.status == 401 { return nil }
        let aboutHeld = carried == held
        if answer.proofRequired { return aboutHeld ? nil : held }
        if action == "admin_proof" {
            if answer.ok, AdminJSON.bool(answer.reply, "proved") {
                let id = AdminJSON.str(answer.reply, "proof_id")
                return isProofId(id) ? id : nil
            }
            // The password step was accepted: it ends the proof made before it. A refused step
            // (a wrong password or code) changes nothing about a proof that still stands.
            return answer.ok ? nil : held
        }
        if let proof = answer.proof, !proof.proved { return aboutHeld ? nil : held }
        return held
    }

    /// Whether to ask for the proof before sending: the button says it needs one and none stands. The server checks either way.
    static func askProofFirst(_ action: AdminAction?, proof: AdminProof?, receivedAt: Date, now: Date) -> Bool {
        action?.proof == true && !provedNow(proof, receivedAt: receivedAt, now: now)
    }

    static let proofTitle = "Confirm it is you"
    static let proofCancelled = "Nothing was changed. What you typed is still here."
    static let proofAgain = " It was not sent again. Press the button again to confirm it is you once more."

    /// Why the proof is asked, said in the sheet before anything is typed.
    static func proofWhy(serverMessage: String?, proof: AdminProof?, device: String) -> String {
        let first = (serverMessage?.trimmingCharacters(in: .whitespacesAndNewlines)).flatMap { $0.isEmpty ? nil : $0 }
            ?? "This step changes who can sign in or what the system runs, so the server asks you to confirm it is you first. Nothing has been changed yet."
        let code = proof?.codeKind == "email" ? "the 6-digit code that is emailed to you" : "the 6-digit code from your authenticator app"
        return "\(first) Enter your account password, then \(code). It lasts \(proof?.lastsMinutes ?? 10) minutes, on this \(device) only. What you typed in the form is kept and sent once you have confirmed."
    }

    /// What the code field says it wants.
    /// With its time limit (round 1, WI10: the limit was said nowhere before it ran out): how
    /// long the code can still be entered, as the server gives it.
    static func codeHint(kind: String, emailSent: Bool = true, minutes: Int? = nil) -> String {
        let limit: String = minutes.map { $0 <= 1 ? "about a minute" : "\($0) minutes" } ?? ""
        if kind == "email" {
            let from = emailSent ? "from the email just sent to you" : "from the last email sent to you; no new one was sent"
            return limit.isEmpty ? from : "\(from). It works for \(limit)"
        }
        return limit.isEmpty ? "from your authenticator app" : "from your authenticator app. Enter it within \(limit)"
    }
    static let codeWaitingNotice = "Your password was accepted a moment ago. Enter the 6-digit code to finish."
    static let passwordAgain = "The time to enter the code ran out, so start again with your password. Nothing was changed."
    static let newEmailCode = "To have a new code emailed, enter your password again. Codes sent earlier no longer work."

    /// The six digits of what was typed in the code field ("123 456" counts), or nil when they are not six.
    static func codeDigits(_ typed: String) -> String? {
        let digits = typed.filter { $0.isASCII && $0.isNumber }
        return digits.count == 6 ? digits : nil
    }

    /// A wrong code's message with the tries left, when the server's sentence does not already say them.
    static func withTriesLeft(_ message: String, reply: [String: Any]) -> String {
        guard let left = AdminJSON.int(reply, "tries_left"), left > 0, !message.contains("\(left) tr") else { return message }
        return "\(message) \(left) \(left == 1 ? "try" : "tries") left."
    }

    /// What a refused proof step does to the sheet.
    enum ProofFailure: Equatable {
        /// Shown in the sheet; the person may try again. `toPassword`: the password step was undone.
        case stay(message: String, errors: [String: String], toPassword: Bool)
        /// The sheet closes and the message is shown on the screen (signed out by the server, locked for a while).
        case close(message: String, signedOut: Bool)
    }

    /// `step`: "password" or "code". `microsoft`: the answer to "Confirm with Microsoft instead".
    static func proofFailure(_ answer: AdminAnswer, step: String, microsoft: Bool) -> ProofFailure {
        if answer.network { return .stay(message: answer.message + " Nothing was changed.", errors: [:], toPassword: false) }
        // The server ended the app sessions (too many wrong passwords) or refuses this account: the app's sign-in takes over.
        if answer.status == 401 || (answer.status == 403 && !microsoft) { return .close(message: answer.message, signedOut: true) }
        // Locked for a while (too many wrong codes or tries): said on the screen, the sheet closes.
        if answer.status == 429 { return .close(message: withRetry(answer.message, reply: answer.reply), signedOut: false) }
        let errors = answer.errors
        let noTries = AdminJSON.int(answer.reply, "tries_left").map { $0 <= 0 } ?? false
        // The password step was undone (no tries left) or ran out: back to it.
        let toPassword = step == "code" && (errors["password"] != nil || noTries)
        return .stay(message: withTriesLeft(answer.message, reply: answer.reply), errors: errors, toPassword: toPassword || microsoft)
    }

    static let unknownResult = "No answer came from the server, so it is not known whether this was saved. It was not sent again. "
        + "What you typed is still here. Read the section again to see what the server has now, then save again only if it is needed."
    static let unknownReadAgain = "No answer came from the server, so it is not known whether this was done. It was not sent again. The section below was read again: check it before trying again."
    static let secretsCleared = "Secret fields were emptied: type them again before saving."
    static let signedOutNote = " Nothing was saved and it was not sent again: sign in, then press the button again."

    /// What a save's answer means. `section` and `query`: where the form's page was read.
    static func outcome(_ answer: AdminAnswer, section: String, query: [String: String]) -> AdminSaveOutcome {
        let r = answer.reply
        let proof = answer.proof
        if answer.network { return .unknown(message: unknownResult) }
        if answer.ok {
            let next = parseAdminNext(r["next"])
            let page = next == nil && r["blocks"] != nil ? parseAdminPage(r, fallbackSection: section, fallbackQuery: query) : nil
            // 4.49.0: a website page may answer with an EMPTY message: then the app says nothing
            // of its own (the page it drew, or the page it went to, is what happened).
            let said = (r["message"] as? String) == "" ? "" : (AdminJSON.str(r, "message") ?? "Done.")
            return .saved(message: said, next: next, page: page, proof: proof)
        }
        if answer.status == 401 { return .signedOut(message: answer.message + signedOutNote) }
        if answer.proofRequired { return .needsProof(message: answer.message, proof: proof) }
        if AdminJSON.bool(r, "website_only") { return .website(message: answer.message, url: AdminJSON.str(r, "url")) }
        if answer.status == 403 { return .leave(message: answer.message) }
        // An answer that is not the server's own (a gateway that gave up waiting): it may have been saved.
        if answer.status >= 500, r["ok"] == nil { return .unknown(message: unknownResult) }
        // The server's own 500: the page stopped part way, and its sentence says what to check.
        if answer.status >= 500 { return .stopped(message: answer.message.isEmpty ? stoppedPartWay : answer.message) }
        // Everything else is a refusal in the server's words: a field error, "Nothing was
        // changed: …" (422), a limit with when to try again (429).
        return .refused(summary: withRetry(answer.message, reply: r), errors: answer.errors, proof: proof)
    }

    static let stoppedPartWay = "That step stopped part way with a server error, so it may be half done. Read the section again and check what was saved before you try again."

    /// A wait as a person says it: "in about 14 minutes", "in about a minute".
    static func waitWords(seconds: Int) -> String {
        let minutes = Int((Double(max(seconds, 1)) / 60).rounded(.up))
        return minutes <= 1 ? "in about a minute" : "in about \(minutes) minutes"
    }

    /// A refusal that comes with `retry_after_seconds` (a limit: test emails, emailed codes) says
    /// when to try again. The server's own sentences already do ("The next one can be sent in
    /// about 14 minutes, at 3:42 pm."): then nothing is added, so it is said once.
    static func withRetry(_ message: String, reply: [String: Any]) -> String {
        guard let seconds = AdminJSON.int(reply, "retry_after_seconds"), seconds > 0 else { return message }
        if message.range(of: "in about ", options: .caseInsensitive) != nil { return message }
        let said = message.trimmingCharacters(in: .whitespacesAndNewlines)
        return (said.isEmpty ? "The server did not accept it. Nothing was changed." : said) + " Try again \(waitWords(seconds: seconds))."
    }

    /// The code step, as the password step's answer describes it (round 1).
    struct CodeStep: Equatable {
        let kind: String
        /// How long the code can still be entered; nil when the server did not say.
        let minutes: Int?
        /// False: no new email was sent (the hourly limit); the code already emailed still works.
        let emailSent: Bool
        /// The server's sentence: announced once; kept on screen when no email was sent.
        let message: String
        var hint: String { AdminRules.codeHint(kind: kind, emailSent: emailSent, minutes: minutes) }
        /// What stays on screen above the code box: the server's sentence when no new code was sent.
        var note: String? { emailSent ? nil : message }
    }

    static func codeStep(reply: [String: Any], kind fallback: String) -> CodeStep {
        let kind = AdminJSON.str(reply, "code_kind") ?? fallback
        let minutes = AdminJSON.int(reply, "code_expires_minutes").flatMap { $0 > 0 ? $0 : nil }
        // Only an emailed code can be "not sent"; a server that does not say sent one.
        let sent = kind != "email" || reply["email_sent"] == nil || AdminJSON.bool(reply, "email_sent")
        let fallbackMessage = sent ? "Enter the 6-digit code to finish."
            : "No new code was sent: enter the 6-digit code from the last email, which still works."
        return CodeStep(kind: kind, minutes: minutes, emailSent: sent,
                        message: withRetryForCode(AdminJSON.str(reply, "message") ?? fallbackMessage, reply: reply, sent: sent))
    }

    /// "No new code was sent" says when the next can be, when the server gave the wait and its
    /// sentence does not already say it.
    private static func withRetryForCode(_ message: String, reply: [String: Any], sent: Bool) -> String {
        guard !sent, let seconds = AdminJSON.int(reply, "retry_after_seconds"), seconds > 0,
              message.range(of: "in about ", options: .caseInsensitive) == nil else { return message }
        return message + " The next one can be sent \(waitWords(seconds: seconds))."
    }

    /// The errors that belong to a field of `form` (by field id); the rest are in the summary only.
    static func fieldErrors(_ form: AdminForm, _ errors: [String: String]) -> [String: String] {
        let ids = Set(form.fields.map(\.id))
        return errors.filter { ids.contains($0.key) }
    }

    /// A confirmation's title: the button's own name, which names the item, as a question.
    static func confirmTitle(_ action: AdminAction) -> String {
        var label = action.label
        while let last = label.last, ".? ".contains(last) { label.removeLast() }
        return label + "?"
    }
    static let confirmDefault = "Check that this is what you mean to do: it may not be possible to undo it."

    /// A button whose step is done on the website.
    static func websiteLabel(_ label: String) -> String { "\(label) (on the website)" }
    static let websiteStep = "This step is done on the website. The page opens inside the app; you may need to sign in to the website there."
    static let openWebsite = "Open the website page"
    static let websiteGroup = "Done on the website"

    enum LinkKind: Equatable { case inApp, browser, other }

    /// How `url` from an administration page may be opened: the website's own https page inside
    /// the app; any other https page in the browser; a mail or telephone link by the system.
    /// Nil: not opened (another scheme; plain http unless the server itself is on http, a test build).
    static func linkKind(_ url: String, apiBase: String) -> LinkKind? {
        let u = url.trimmingCharacters(in: .whitespacesAndNewlines)
        let lower = u.lowercased()
        func host(_ s: String) -> String? { URLComponents(string: s)?.host?.lowercased() }
        if lower.hasPrefix("https://") {
            guard let h = host(u) else { return nil }
            return apiBase.lowercased().hasPrefix("https://") && h == host(apiBase) ? .inApp : .browser
        }
        if lower.hasPrefix("http://"), apiBase.lowercased().hasPrefix("http://"), host(u) != nil { return .browser }
        if lower.hasPrefix("mailto:") || lower.hasPrefix("tel:") { return .other }
        return nil
    }
    static let linkRefused = "That link cannot be opened from the app. Open the page on the website."

    /// The largest picture or file sent with a form.
    static let maxFileBytes = 5 * 1024 * 1024
    static let fileTooBig = "That file is larger than 5 MB, so it was not chosen. Choose a smaller one."
    static let fileUnreadable = "That file could not be read. Choose it again."

    /// What a read-only field shows.
    static func readOnlyText(_ f: AdminField) -> String {
        if f.isSecret { return secretNote(stored: f.stored) ?? "Not shown" }
        if f.type == "toggle" { return f.checked ? "Yes" : "No" }
        if f.type == "choice", f.multiple {
            let names = f.options.filter { f.values.contains($0.value) }.map(\.shown)
            return names.isEmpty ? "None" : names.joined(separator: ", ")
        }
        if f.type == "choice" { return f.options.first { $0.value == f.value }?.shown ?? (f.value.isEmpty ? "None" : f.value) }
        return f.value.isEmpty ? "None" : f.value
    }
    static let readOnlyNote = "This cannot be changed here."
}

// MARK: - The screen's rows

/// One row of a section's screen.
enum AdminLineKind {
    case text(String)
    case link(AdminLink)
    /// A table row's text: its title and "label: text" values, read as one item.
    case row(AdminRow)
    /// A table with no rows.
    case empty
    /// Where a form starts: its error summary is shown here after a refused save.
    case formStart(formId: String)
    case field(formId: String, AdminField)
    case action(formId: String, AdminAction)
}

struct AdminLine: Identifiable {
    let id: String
    let kind: AdminLineKind
}

/// The rows under one heading (or under none). The heading is a heading for VoiceOver too.
struct AdminGroup: Identifiable {
    let id: String
    let heading: String?
    let level: Int
    let anchor: String?
    var lines: [AdminLine]
}

/// A page's blocks as the groups of rows the screen draws, top to bottom: a heading starts a
/// group, a table is a group named by its caption and row count, and a table row is its text
/// (one item) followed by its links, fields and buttons, each of which already names the row.
enum AdminLayout {
    static let emptyTable = "Nothing is listed here."

    static func tableHeading(_ t: AdminTable) -> String? {
        t.caption.trimmingCharacters(in: .whitespaces).isEmpty ? nil : "\(t.caption) (\(t.rows.count))"
    }

    static func groups(_ page: AdminPage) -> [AdminGroup] {
        var out: [AdminGroup] = []
        var current = AdminGroup(id: "g0", heading: nil, level: 2, anchor: nil, lines: [])
        func close(heading: String? = nil, level: Int = 2, anchor: String? = nil) {
            if current.heading != nil || !current.lines.isEmpty { out.append(current) }
            current = AdminGroup(id: "g\(out.count)-\(current.lines.count)-\(heading ?? "")", heading: heading, level: level, anchor: anchor, lines: [])
        }
        func add(_ id: String, _ kind: AdminLineKind) { current.lines.append(AdminLine(id: id, kind: kind)) }
        func walk(_ blocks: [AdminBlock], form: AdminForm?) {
            for block in blocks {
                switch block.item {
                case .heading(let level, let text, let anchor):
                    close(heading: text, level: level, anchor: anchor)
                case .text(let text):
                    add(block.id, .text(text))
                case .link(let link):
                    add(block.id, .link(link))
                case .input(let field):
                    // The field's key is in the row's id: a box keeps what is typed in it only while it is the same field.
                    if let form { add("\(block.id)|\(field.key)", .field(formId: form.id, field)) }
                case .form(let inner):
                    walkForm(inner)
                    close()
                case .table(let table):
                    if let heading = tableHeading(table) { close(heading: heading, level: 3) }
                    if table.rows.isEmpty { add(block.id + "/none", .empty) }
                    for row in table.rows {
                        if !row.lines.isEmpty { add(row.id, .row(row)) }
                        for (index, link) in row.links.enumerated() { add("\(row.id)/l\(index)", .link(link)) }
                        for inner in row.forms { walkForm(inner) }
                    }
                    close()
                }
            }
        }
        func walkForm(_ form: AdminForm) {
            add("\(form.id)/start", .formStart(formId: form.id))
            walk(form.items, form: form)
            for (index, action) in form.actions.enumerated() { add("\(form.id)/a\(index)", .action(formId: form.id, action)) }
        }
        walk(page.blocks, form: nil)
        close()
        // Each group its own id, whatever the page repeats.
        var seen: [String: Int] = [:]
        return out.enumerated().map { index, g in
            var g = g
            let n = seen[g.id, default: 0]
            seen[g.id] = n + 1
            if n > 0 { g = AdminGroup(id: "\(g.id)#\(n)", heading: g.heading, level: g.level, anchor: g.anchor, lines: g.lines) }
            return g
        }
    }

    /// The spoken names of the page's buttons whose own label is used more than once on the page
    /// (three plain "Save" on Administration: round 1, MR7), by the button's line id: the label,
    /// then the heading the button is under ("Save: Case note lock"). A label used once, and a
    /// repeated one with no heading above it, keep their own name; so does one whose label and
    /// heading together are still not the only such on the page. What is drawn does not change.
    static func spokenActionNames(_ groups: [AdminGroup]) -> [String: String] {
        var found: [(line: String, label: String, heading: String?)] = []
        var heading: String?
        for group in groups {
            if let own = group.heading?.trimmingCharacters(in: .whitespacesAndNewlines), !own.isEmpty { heading = own }
            for line in group.lines {
                if case .action(_, let action) = line.kind { found.append((line.id, action.label, heading)) }
            }
        }
        var uses: [String: Int] = [:]
        for f in found { uses[f.label.lowercased(), default: 0] += 1 }
        var names: [String: String] = [:]
        var named: [String: Int] = [:]
        for f in found where uses[f.label.lowercased(), default: 0] > 1 {
            guard let heading = f.heading, heading.lowercased() != f.label.lowercased() else { continue }
            let name = "\(f.label): \(heading)"
            names[f.line] = name
            named[name.lowercased(), default: 0] += 1
        }
        // Still not the only one (two same-named buttons under one heading): the plain label stays.
        return names.filter { named[$0.value.lowercased(), default: 0] == 1 }
    }

    /// The group a save's `anchor` names.
    static func group(_ groups: [AdminGroup], anchor: String?) -> AdminGroup? {
        guard let anchor, !anchor.isEmpty else { return nil }
        return groups.first { $0.anchor == anchor }
    }

    /// Round 2 (WI2-6): what a filter's result is told with. Pressing a filter's button reads
    /// the section again with another query, which builds the whole screen again; the button
    /// VoiceOver was on is gone, and nothing was said unless the server happened to send a
    /// message. Now the result is told once:
    /// - `heading`: VoiceOver is put on the heading of the first list of the page, whose words
    ///   already hold the count ("Audit log (37)"); it reads it, once;
    /// - `say`: a page whose list has no heading: one sentence with the number of rows.
    enum FilterLanding: Equatable {
        case heading(group: String)
        case say(String)
    }

    static func filterLanding(_ groups: [AdminGroup]) -> FilterLanding {
        var rows = 0, lists = 0
        for group in groups {
            let own = group.lines.filter { if case .row = $0.kind { return true } else { return false } }.count
            let none = group.lines.contains { if case .empty = $0.kind { return true } else { return false } }
            guard own > 0 || none else { continue }
            if lists == 0, let heading = group.heading, !heading.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
                return .heading(group: group.id)
            }
            lists += 1
            rows += own
        }
        if lists == 0 { return .say("The section was read again with the filter.") }
        return .say(rows == 0 ? "Nothing is listed with this filter." : "\(rows) row\(rows == 1 ? " is" : "s are") listed with this filter.")
    }
}

// MARK: - Software update

struct AdminPackage: Equatable {
    let version: String
    let notes: String
    let websiteFiles: Int
    let jobFiles: Int
    let filesRemoved: Int
    let kept: [String]
    let problems: [String]
    let canInstall: Bool
    let summary: String
}

struct AdminJob: Equatable {
    let state: String
    let step: String
    let from: String
    let to: String
    let finishedAt: String?
    let message: String
}

struct AdminInterrupted: Equatable {
    let from: String
    let to: String
    let at: String
}

struct AdminUpdate: Equatable {
    let installed: String
    let source: String
    let oneButton: Bool
    let available: String?
    let availableNotes: String
    let lastChecked: String?
    let package: AdminPackage?
    let upgradeNeeded: Bool
    let upgradeMessage: String?
    let backupFresh: Bool
    let backupMessage: String
    let interrupted: AdminInterrupted?
    let installing: Bool
    let job: AdminJob?

    var running: Bool { installing || job?.state == "running" }
    var canRestore: Bool { interrupted != nil && !running }
    var canInstall: Bool {
        guard let package else { return false }
        return oneButton && package.canInstall && package.problems.isEmpty && !running
    }
}

func parseAdminUpdate(_ value: Any?) -> AdminUpdate? {
    guard let u = AdminJSON.object(value) else { return nil }
    let package = AdminJSON.object(u["package"]).map { o in
        AdminPackage(version: AdminJSON.str(o, "version") ?? "", notes: AdminJSON.str(o, "notes") ?? "",
                     websiteFiles: AdminJSON.int(o, "website_files") ?? 0, jobFiles: AdminJSON.int(o, "job_files") ?? 0,
                     filesRemoved: AdminJSON.int(o, "files_removed") ?? 0, kept: AdminJSON.strings(o["kept"]),
                     problems: AdminJSON.strings(o["problems"]), canInstall: AdminJSON.bool(o, "can_install"),
                     summary: AdminJSON.str(o, "summary") ?? "")
    }
    let database = AdminJSON.object(u["database"]) ?? [:]
    let backup = AdminJSON.object(u["backup"]) ?? [:]
    return AdminUpdate(
        installed: AdminJSON.str(u, "installed_version") ?? "", source: AdminJSON.str(u, "source") ?? "",
        oneButton: AdminJSON.bool(u, "one_button"), available: AdminJSON.str(u, "available_version"),
        availableNotes: AdminJSON.str(u, "available_notes") ?? "", lastChecked: AdminJSON.str(u, "last_checked"),
        package: package, upgradeNeeded: AdminJSON.bool(database, "upgrade_needed"), upgradeMessage: AdminJSON.str(database, "message"),
        backupFresh: AdminJSON.bool(backup, "fresh"), backupMessage: AdminJSON.str(backup, "message") ?? "",
        interrupted: AdminJSON.object(u["interrupted"]).map {
            AdminInterrupted(from: AdminJSON.str($0, "from") ?? "", to: AdminJSON.str($0, "to") ?? "", at: AdminJSON.str($0, "at") ?? "")
        },
        installing: AdminJSON.bool(u, "installing"),
        job: AdminJSON.object(u["job"]).map {
            AdminJob(state: AdminJSON.str($0, "state") ?? "", step: AdminJSON.str($0, "step") ?? "", from: AdminJSON.str($0, "from") ?? "",
                     to: AdminJSON.str($0, "to") ?? "", finishedAt: AdminJSON.str($0, "finished_at"), message: AdminJSON.str($0, "message") ?? "")
        })
}

/// An install or a restore this device started: which step, the version, when, and for which
/// account. This is ALL that is kept on the device about administration (no answer of the
/// server's, nothing typed, nothing secret), so that after a lost connection or a closed app the
/// Software update screen can say how it ended.
struct AdminUpdateStarted: Equatable {
    let step: String
    let version: String
    let at: Date
    let owner: Int

    /// What is written to the device's settings: these four values and nothing else.
    var stored: String {
        let object: [String: Any] = ["step": step, "version": version, "at": Int(at.timeIntervalSince1970), "owner": owner]
        return (try? JSONSerialization.data(withJSONObject: object, options: [.sortedKeys])).flatMap { String(data: $0, encoding: .utf8) } ?? ""
    }

    /// The marker kept for `owner`, or nil: none kept, one of another account, or one that is not an install or a restore.
    static func parse(_ stored: String?, owner: Int) -> AdminUpdateStarted? {
        guard let stored, !stored.isEmpty, owner > 0, let data = stored.data(using: .utf8),
              let o = (try? JSONSerialization.jsonObject(with: data)) as? [String: Any],
              let step = AdminJSON.str(o, "step"), step == "install" || step == "restore",
              AdminJSON.int(o, "owner") == owner, let at = AdminJSON.int(o, "at") else { return nil }
        return AdminUpdateStarted(step: step, version: AdminJSON.str(o, "version") ?? "", at: Date(timeIntervalSince1970: TimeInterval(at)), owner: owner)
    }
}

/// What to say about what this device started, given the server's status now.
enum AdminUpdateReport: Equatable {
    /// Still going: keep the progress screen and ask again.
    case running
    /// It ended. `ok`: it worked. `canRestore`: the previous files can be put back.
    case ended(ok: Bool, message: String, canRestore: Bool)
}

enum AdminUpdateRules {
    static let pollEvery: TimeInterval = 5
    static let pollFor: TimeInterval = 600

    static let lostConnection = "The connection was lost while the server was working. The install carries on by itself on the server and was not sent again. "
        + "The app is asking the server how it is going."
    static let stillUnknown = "The app could not find out in 10 minutes how it ended. It carries on by itself on the server. "
        + "Open Software update again later: it reads the result and says what happened."
    static let installing = "Installing. This can take a few minutes, and the website is unavailable for a short time while files are replaced. "
        + "It finishes on the server even if the connection is lost or the app is closed; this screen then says what happened."
    static let restoring = "Putting the previous files back. This can take a few minutes. It finishes on the server even if the connection is lost or the app is closed."
    static let backupTick = "There is a backup of the database from today"
    static let backupMissing = "Tick “\(backupTick)” first. Nothing was changed."
    static let appsNote = "After a server update, the apps (phone and Mac) may need their own update."
    static let noBackupFound = "No database backup from today was found on the server."
    static let oneButtonOff = "One-button updates are off, so a new version cannot be downloaded or installed from here. To turn them on, set “Where to check for new versions” to github in Settings, Updates."
    static let checkingOff = "Checking for new versions is turned off in Settings, Updates."

    /// A job's "finished_at" (ISO 8601 with an offset), or nil.
    static func finishedAt(_ job: AdminJob?) -> Date? {
        guard let text = job?.finishedAt else { return nil }
        let f = ISO8601DateFormatter()
        f.formatOptions = [.withInternetDateTime]
        return f.date(from: text)
    }

    /// The server's last job is the one `started` began (not an older one that ended before it).
    private static func jobIsThis(_ started: AdminUpdateStarted, _ job: AdminJob?) -> Bool {
        guard let job, job.step == started.step else { return false }
        if started.step == "install", !job.to.isEmpty, !started.version.isEmpty, job.to != started.version { return false }
        guard let ended = finishedAt(job) else { return true }
        return ended >= started.at.addingTimeInterval(-60)
    }

    /// How what this device started stands now (asked while it runs, after a lost connection,
    /// and on coming back to the screen after the app was closed).
    static func report(_ started: AdminUpdateStarted, _ u: AdminUpdate) -> AdminUpdateReport {
        if u.running { return .running }
        let job = jobIsThis(started, u.job) ? u.job : nil
        func said(_ message: String?, _ otherwise: String) -> String { (message ?? "").isEmpty ? otherwise : (message ?? "") }
        if started.step == "restore" {
            if let job, job.state == "restored" { return .ended(ok: true, message: said(job.message, "The previous files were put back."), canRestore: false) }
            if let job { return .ended(ok: false, message: said(job.message, "The previous files could not be put back."), canRestore: u.interrupted != nil) }
            if u.interrupted == nil {
                return .ended(ok: true, message: "The previous files are back: nothing is waiting to be put back. The server is version \(u.installed).", canRestore: false)
            }
            return .ended(ok: false, message: "The previous files have not been put back yet. Nothing more was changed.", canRestore: true)
        }
        if let job, job.state == "done" { return .ended(ok: true, message: said(job.message, "Updated to version \(u.installed)."), canRestore: false) }
        if let job { return .ended(ok: false, message: said(job.message, "The install did not finish."), canRestore: u.interrupted != nil) }
        if !started.version.isEmpty, u.installed == started.version {
            return .ended(ok: true, message: "Updated: the server is now version \(u.installed).", canRestore: false)
        }
        if u.interrupted != nil {
            return .ended(ok: false, message: "The install of version \(started.version) was cut off part way. Put the previous files back, then try again.", canRestore: true)
        }
        return .ended(ok: false, message: "The install of version \(started.version) did not happen: the server is still version \(u.installed) and no install is running. "
            + "Nothing was changed. Check what is shown below, then try again.", canRestore: false)
    }

    /// What the server's status says when this device holds no marker (an install started elsewhere).
    static func reportWithoutMarker(_ u: AdminUpdate) -> AdminUpdateReport {
        if u.running { return .running }
        let ok = u.job?.state == "done" || u.job?.state == "restored"
        let message = (u.job?.message ?? "").isEmpty ? "It has ended. The server is version \(u.installed)." : (u.job?.message ?? "")
        return .ended(ok: ok, message: message, canRestore: u.canRestore)
    }

    /// Whether to keep asking: the 10 minutes since `startedPolling` are not over.
    static func keepPolling(since startedPolling: Date, now: Date) -> Bool { now.timeIntervalSince(startedPolling) < pollFor }

    /// What an install or restore request's answer means for the screen.
    enum StepResult: Equatable {
        /// Done: the server said so.
        case done(message: String)
        /// No answer, or an answer that is not the server's own: it may well be running. Not sent
        /// again; the server is asked how it is going.
        case watch
        /// Identity must be confirmed first (nothing ran).
        case needsProof(message: String)
        /// Another install is running (nothing was done, the proof is kept): watch that one.
        case alreadyRunning(message: String)
        /// The app session ended: nothing ran.
        case signedOut(message: String)
        /// Refused, or it failed and the server said so: nothing more runs. `leave`: the permission was taken away.
        case failed(message: String, leave: Bool)
    }

    static func stepResult(_ answer: AdminAnswer) -> StepResult {
        if answer.ok { return .done(message: AdminJSON.str(answer.reply, "message") ?? "Done.") }
        if answer.network || (answer.status >= 500 && answer.reply["ok"] == nil) { return .watch }
        if answer.status == 401 { return .signedOut(message: answer.message + " Nothing was changed.") }
        if answer.proofRequired { return .needsProof(message: answer.message) }
        let installing = AdminJSON.bool(AdminJSON.object(answer.reply["update"]) ?? [:], "installing")
        if answer.message.contains("is being installed") || (answer.status == 409 && installing) { return .alreadyRunning(message: answer.message) }
        return .failed(message: answer.message, leave: answer.status == 403)
    }

    /// The install request: sent once, with the version the person was shown.
    static func installBody(version: String, haveBackup: Bool) -> [String: Any] {
        ["step": "install", "confirm": true, "have_backup": haveBackup, "version": version]
    }
    static let restoreBody: [String: Any] = ["step": "restore", "confirm": true]

    /// `a` is a newer version than `b` ("4.45.0" against "4.44.1"), number by number.
    static func newer(_ a: String?, than b: String?) -> Bool {
        func numbers(_ s: String?) -> [Int] {
            (s ?? "").split(whereSeparator: { ". -(".contains($0) }).compactMap { Int($0) }
        }
        let x = numbers(a), y = numbers(b)
        if x.isEmpty || y.isEmpty { return false }
        for i in 0..<Swift.max(x.count, y.count) {
            let p = i < x.count ? x[i] : 0, q = i < y.count ? y[i] : 0
            if p != q { return p > q }
        }
        return false
    }

    /// The plain note about the apps, with both versions when the server's is known.
    static func appsNote(appVersion: String, serverVersion: String?) -> String {
        guard let server = serverVersion, !server.trimmingCharacters(in: .whitespaces).isEmpty else {
            return "\(appsNote) This app is version \(appVersion)."
        }
        if newer(server, than: appVersion) {
            return "\(appsNote) The server is version \(server) and this app is version \(appVersion): update this app from where you installed it."
        }
        return "\(appsNote) The server is version \(server) and this app is version \(appVersion), so this app needs no update now."
    }

    /// Round 2 (IOS2-9): a confirmed step that could not be sent because the status was still
    /// being read (an unlock, a refresh) or another step was finishing. Said, never silent.
    static func notSent(_ confirmed: AdminConfirmedStep) -> String {
        "Nothing was sent: the update status was still being read. When it has been read, press “\(confirmed.yes)” again."
    }
    /// Round 2 (IOS2-3): added to a result kept under the lock when the status could not be read again after the unlock.
    static let notReadAgain = "The status could not be read again after the unlock:"

    static func installTitle(_ version: String) -> String { "Install version \(version)?" }
    static func installYes(_ version: String) -> String { "Install version \(version)" }
    static func installText(_ package: AdminPackage, from: String) -> String {
        ["The server goes from version \(from) to version \(package.version).", package.summary,
         "The website and the apps are unavailable for a short time while files are replaced. You are asked to confirm it is you first."]
            .filter { !$0.trimmingCharacters(in: .whitespaces).isEmpty }.joined(separator: " ")
    }

    static func restoreTitle(_ i: AdminInterrupted) -> String {
        "Put the files of version \(i.from.isEmpty ? "before the update" : i.from) back?"
    }
    static func restoreText(_ i: AdminInterrupted) -> String {
        "The install of version \(i.to.isEmpty ? "the update" : i.to) was cut off part way" + (i.at.isEmpty ? "" : " (\(i.at))")
            + ". This puts the files of version \(i.from.isEmpty ? "before it" : i.from) back as they were. You are asked to confirm it is you first."
    }
    static let restoreYes = "Put the previous files back"

    /// The install the administrator is being asked about: the package on screen when Install
    /// was pressed. Nil without a package.
    static func confirming(install u: AdminUpdate?, haveBackup: Bool) -> AdminConfirmedStep? {
        guard let u, let package = u.package, !package.version.isEmpty else { return nil }
        return AdminConfirmedStep(step: "install", version: package.version, haveBackup: haveBackup,
                                  title: installTitle(package.version), yes: installYes(package.version),
                                  text: installText(package, from: u.installed))
    }

    /// The restore the administrator is being asked about.
    static func confirming(restore cut: AdminInterrupted) -> AdminConfirmedStep {
        AdminConfirmedStep(step: "restore", version: "", haveBackup: false,
                           title: restoreTitle(cut), yes: restoreYes, text: restoreText(cut), restoring: cut)
    }

    /// Why a confirmed step is not sent after all: the server's status, read again since the
    /// confirmation (after an unlock, or behind the proof step), no longer offers what was
    /// confirmed. Nil while it still does. An install: the version named in the question. A
    /// restore (round 2, IOS2-10): the cut-off install named in the question, and no install
    /// running now.
    static func withdrawn(_ confirmed: AdminConfirmedStep, now u: AdminUpdate) -> String? {
        if confirmed.step == "restore" {
            guard let asked = confirmed.restoring else { return nil }
            guard let cut = u.interrupted else {
                return "Nothing is waiting to be put back on the server any more, so the previous files were not put back. Nothing was changed."
            }
            if cut != asked {
                return "What can be put back changed while you were confirming: it is now the files of version \(cut.from.isEmpty ? "before the update" : cut.from), "
                    + "not what you confirmed. Nothing was put back. Read what is shown now, then press “\(restoreYes)” again if you want it."
            }
            if u.running {
                return "An install is running on the server now, so the previous files were not put back. Nothing was sent. Wait for it to end, then read the status again."
            }
            return nil
        }
        guard confirmed.step == "install" else { return nil }
        guard let package = u.package, !package.version.isEmpty else {
            return "Version \(confirmed.version) is no longer downloaded on the server, so it was not installed. Nothing was changed."
        }
        if package.version == confirmed.version { return nil }
        return "The update on the server changed while you were confirming: it now offers version \(package.version), not the version \(confirmed.version) you confirmed. Nothing was installed. Read what version \(package.version) changes, then press Install again if you want it."
    }
}

/// A step the administrator confirmed (round 1, IC-2): made when the question is put, from what
/// is on screen then, and carried unchanged through the question, the proof of identity and a
/// lock. The request is built from it alone. Before, the version was read from the status at the
/// moment of sending, and the status is read again after an unlock and can change behind the
/// proof step: a person who confirmed "Install version 4.45.1?" could have sent 4.45.2.
struct AdminConfirmedStep: Equatable {
    /// "install" or "restore".
    let step: String
    /// For an install: the version named in the question. Empty for a restore.
    let version: String
    let haveBackup: Bool
    /// The question as it was put.
    let title: String
    let yes: String
    let text: String
    /// For a restore (round 2, IOS2-10): the cut-off install named in the question. The restore
    /// is withdrawn when the server no longer shows that one (AdminUpdateRules.withdrawn).
    var restoring: AdminInterrupted? = nil

    /// What is sent, once.
    var body: [String: Any] {
        step == "install" ? AdminUpdateRules.installBody(version: version, haveBackup: haveBackup) : AdminUpdateRules.restoreBody
    }
}

/// Results of Software update and the app lock (round 2, IOS2-3). An install takes minutes and
/// the app locks meanwhile; its result (done, failed, refused, connection lost) then arrives
/// while the lock covers the screen. It used to be shown and "said" under the lock, and the
/// reload after the unlock wiped a failure: the person came back to the old version and not a
/// word. Now a result that arrives while locked is kept here (the latest one), and after the
/// unlock, once the status has been read again, it is shown and said once.
struct AdminLockedResults: Equatable {
    enum Result: Equatable {
        /// A result that is not an error (the notice row).
        case notice(String)
        /// An error (the error summary).
        case failure(String)
    }
    private(set) var held: Result?

    var holding: Bool { held != nil }

    /// A result arrived. It is returned when it is to be shown and said now. While the app is
    /// locked nil is returned and the result is kept, in place of an older one kept before it.
    /// A result that arrives unlocked is newer than anything kept: that is forgotten.
    mutating func arrived(_ result: Result, locked: Bool) -> Result? {
        if locked {
            held = result
            return nil
        }
        held = nil
        return result
    }

    /// After the unlock: the kept result, once (nil when nothing is kept, and the second time).
    /// `readFailure`: the status could not be read again, and why; the kept result and that are
    /// then one error message, the result first.
    mutating func release(readFailure: String? = nil) -> Result? {
        guard let kept = held else { return nil }
        held = nil
        guard let readFailure, !readFailure.isEmpty else { return kept }
        switch kept {
        case .notice(let text), .failure(let text):
            return .failure(text + " " + AdminUpdateRules.notReadAgain + " " + readFailure)
        }
    }
}

// MARK: - Website pages in the apps (4.49.0)

/// 4.49.0: the two families of pages the server describes and the one screen draws: the
/// administration sections (admin_section / admin_save, keyed by `section`) and the rest of the
/// website's pages (page_read / page_save, keyed by `page`).
enum AdminFamily: String, Hashable {
    case admin, page

    /// The administration screens' own sentences say "section"; on a website page the same
    /// sentence says "page", as the server's own messages do.
    func said(_ sentence: String) -> String {
        self == .admin ? sentence : sentence.replacingOccurrences(of: "section", with: "page")
    }
}

/// One page of the list `pages` answers with.
struct WebsitePageEntry: Identifiable, Equatable {
    let id: String
    let title: String
    let summary: String
    let group: String
    /// An administrator page: reading it needs no proof, every save does.
    let admin: Bool
}

struct WebsitePageGroup: Identifiable, Equatable {
    let title: String
    let pages: [WebsitePageEntry]
    var id: String { title }
}

/// 4.49.0: website pages in the apps (inc/api_pages.php): what is asked, what is sent, where a
/// link leads, what a file answer is called, and the words the screens use. Foundation only, as
/// the rest of this file; the Android app's rules are the same.
enum PageRules {
    /// The three actions, sent as the administration actions are: once, never queued, never
    /// kept, with the proof id in its header when one is held.
    static let actions: Set<String> = ["pages", "page_read", "page_save"]

    static let menuTitle = "Reports, billing and more"
    static let menuHint = "Website pages in the app"
    static let noPages = "No more pages are available to your account."
    /// The groups in the order the list shows them; a group a later server adds follows them.
    static let groupOrder = ["Billing", "Reports", "Libraries", "Equipment", "Scheduling", "People", "Administration"]

    /// A report, an export or an AI draft can take a while to start answering (seconds).
    static let wait: TimeInterval = 180

    static func parsePages(_ reply: [String: Any]) -> [WebsitePageEntry] {
        var seen = Set<String>()
        return AdminJSON.objects(reply["pages"]).compactMap { p in
            guard let id = AdminJSON.str(p, "id"), seen.insert(id).inserted else { return nil }
            return WebsitePageEntry(id: id, title: AdminJSON.str(p, "title") ?? id, summary: AdminJSON.str(p, "summary") ?? "",
                                    group: AdminJSON.str(p, "group") ?? "", admin: AdminJSON.bool(p, "admin"))
        }
    }

    /// The pages under their group headings: the groups in `groupOrder`, the pages of a group in
    /// the server's order.
    static func groups(_ pages: [WebsitePageEntry]) -> [WebsitePageGroup] {
        var order = groupOrder
        for p in pages where !order.contains(p.group) { order.append(p.group) }
        return order.compactMap { g in
            let own = pages.filter { $0.group == g }
            return own.isEmpty ? nil : WebsitePageGroup(title: g, pages: own)
        }
    }

    /// The page_read request: the page, its own query, and the one part asked for (a heading's anchor).
    static func readBody(page: String, query: [String: String], part: String? = nil) -> [String: Any] {
        var body: [String: Any] = ["page": page]
        if !query.isEmpty { body["query"] = query }
        if let part, !part.isEmpty { body["part"] = part }
        return body
    }

    /// The page_save request, from the form as admin_save would send it (AdminRules.saveBody):
    /// `page` in place of `section`, and `as_admin` when the form was drawn with an
    /// administrator's powers.
    static func saveBody(_ adminBody: [String: Any], asAdmin: Bool) -> [String: Any] {
        var body = adminBody
        body["page"] = body.removeValue(forKey: "section")
        if asAdmin { body["as_admin"] = true }
        return body
    }

    /// Whether an answer is a file: it says so in its Content-Disposition header and is not
    /// JSON. Decided before anything is read as JSON.
    static func isFile(status: Int, disposition: String?, contentType: String?) -> Bool {
        guard (200...299).contains(status), let disposition, !disposition.trimmingCharacters(in: .whitespaces).isEmpty else { return false }
        return !(contentType ?? "").lowercased().contains("json")
    }

    /// The file's name from the Content-Disposition header (`filename*=UTF-8''…` first, then
    /// `filename="…"`), as a plain name: no folder, never empty.
    static func fileName(disposition: String?) -> String {
        var found = ""
        for part in (disposition ?? "").split(separator: ";").map({ $0.trimmingCharacters(in: .whitespaces) }) {
            let lower = part.lowercased()
            if lower.hasPrefix("filename*=") {
                let value = String(part.dropFirst(10))
                if let mark = value.range(of: "''"), let decoded = String(value[mark.upperBound...]).removingPercentEncoding, !decoded.isEmpty {
                    found = decoded
                    break
                }
            } else if lower.hasPrefix("filename="), found.isEmpty {
                found = String(part.dropFirst(9)).trimmingCharacters(in: CharacterSet(charactersIn: "\" "))
            }
        }
        return plainName(found)
    }

    /// A name that is only a name: what follows the last slash, without control characters, at
    /// most 120 characters; "download" when nothing is left.
    static func plainName(_ raw: String) -> String {
        let last = raw.split(whereSeparator: { $0 == "/" || $0 == "\\" || $0 == ":" }).last.map(String.init) ?? ""
        let clean = String(String.UnicodeScalarView(last.unicodeScalars.filter { !CharacterSet.controlCharacters.contains($0) }))
            .trimmingCharacters(in: .whitespaces)
        if clean.isEmpty || clean == "." || clean == ".." { return "download" }
        return String(clean.prefix(120))
    }

    /// Said once when a file has arrived.
    static func downloaded(_ name: String) -> String { "Downloaded \(name)." }
    static let fileNotKept = "The server sent a file, but it could not be saved on this device to open. Free some space, then ask for it again."
    static let fileCutShort = "The connection was lost while the file was arriving, so it was not kept. Ask for it again."
    static let lockedMeanwhile = "The app locked before the page arrived, so it was not opened. Choose it again."
    static let fileOnlyAgain = "Download it again"

    /// Only the part of a page under the heading with `anchor`, to the next heading of the same
    /// or a higher level (as the server's `part`): a save's answer draws the whole page, and a
    /// screen opened for one part keeps showing that part. A part the page does not have: all of it.
    static func part(_ page: AdminPage, anchor: String?) -> AdminPage {
        guard let anchor, !anchor.isEmpty else { return page }
        var out: [AdminBlock] = []
        var level: Int?
        for block in page.blocks {
            var headingLevel: Int?
            var headingAnchor: String?
            if case .heading(let l, _, let a) = block.item { headingLevel = l; headingAnchor = a }
            if let within = level {
                if let l = headingLevel, l <= within { break }
                out.append(block)
            } else if headingLevel != nil, headingAnchor == anchor {
                level = headingLevel
                out.append(block)
            }
        }
        if out.isEmpty { return page }
        return AdminPage(section: page.section, query: page.query, title: page.title, messages: page.messages, blocks: out,
                         proof: page.proof, asAdmin: page.asAdmin, adminParts: page.adminParts)
    }

    /// An administrator who has not just confirmed it is them sees a page as other staff do.
    static let confirmParts = "Confirm it is you to see the administrator parts of this page"
    static let partsShown = "Confirmed. The administrator parts of this page are shown now."
    static let partsNotShown = "The server did not show the administrator parts of this page. Try confirming again, or use the website."
    static func partsWhy(proof: AdminProof?, device: String) -> String {
        let code = proof?.codeKind == "email" ? "the 6-digit code that is emailed to you" : "the 6-digit code from your authenticator app"
        return "Parts of this page are shown only to an administrator who has just confirmed who they are. Enter your account password, then \(code). It lasts \(proof?.lastsMinutes ?? 10) minutes, on this \(device) only. Confirming changes nothing by itself."
    }

    /// Where a link on a website page leads.
    enum Target: Equatable {
        /// Another website page: read with page_read (a file it answers with is offered in place).
        case page(id: String, query: [String: String], anchor: String?)
        /// An administration section: the administration screens (admin_section / admin_save).
        case admin(section: String, query: [String: String], anchor: String?)
        /// The app's own client or track screen.
        case client(Int)
        case track(Int)
        /// A track for someone who may not open the app's track screen: the website's page.
        case trackWebsite(Int)
        /// A website address: opened as the administration screens open one.
        case url(String)
    }

    /// `mayOpenRecords`: the person may open the app's own client and track screens (the
    /// clients permission). Without it a client opens as the website's page, a track on the website.
    static func target(_ link: AdminLink, mayOpenRecords: Bool) -> Target? {
        if let native = link.native, let id = link.nativeId, id > 0 {
            if native == "client" { return mayOpenRecords ? .client(id) : .page(id: "client", query: ["id": String(id)], anchor: nil) }
            if native == "track" { return mayOpenRecords ? .track(id) : .trackWebsite(id) }
        }
        if let section = link.section {
            return link.toAdmin ? .admin(section: section, query: link.query, anchor: link.anchor)
                : .page(id: section, query: link.query, anchor: link.anchor)
        }
        return link.url.map { .url($0) }
    }

    /// The website's page for a track (its address under the site's own address).
    static func trackPath(_ id: Int) -> String { "track.php?id=\(id)" }

    // The label scanner (iPhone and Android).
    static let scanButton = "Scan an equipment label"
    static let scanTitle = "Scan an equipment label"
    static let scanHelp = "Point the camera at the QR code on the item's label. The item opens as soon as the label is read."
    static let scanRead = "Label read: opening the item."
    static let scanNotALabel = "That code is not one of this system's equipment labels. Point the camera at the QR code printed on the item's label."
    static let scanNoCamera = "The app may not use the camera, so it cannot read a label. Allow the camera for this app in Settings, or open the Equipment page and choose the item there."
    static let scanNotSupported = "This device cannot read a label with its camera. Open the Equipment page and choose the item there."
    static let equipmentPageInstead = "Open the Equipment page instead"

    /// The item an equipment label names: the label's code is the address of the website's
    /// equipment page with `scan=<number>`. Only that number is taken from the code: the
    /// address is never opened and nothing else of it is used (labels are printed by the
    /// organisation's own site, whatever its address was then).
    static func scanId(_ code: String) -> Int? {
        guard let parts = URLComponents(string: code.trimmingCharacters(in: .whitespacesAndNewlines)),
              let scheme = parts.scheme?.lowercased(), scheme == "https" || scheme == "http",
              parts.path.hasSuffix("/equipment.php") else { return nil }
        let values = (parts.queryItems ?? []).filter { $0.name == "scan" }.compactMap(\.value)
        guard values.count == 1, let value = values.first, !value.isEmpty, value.utf8.count <= 9,
              value.utf8.allSatisfy({ $0 >= 48 && $0 <= 57 }), let id = Int(value), id > 0 else { return nil }
        return id
    }
}
