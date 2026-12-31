import SwiftUI
import QuickLook
import UniformTypeIdentifiers

/// 4.49.0: the time zones a client can be in, with the names the website's client form gives them
/// (the server's US_TIME_ZONES, inc/agencies.php): identifier and name. "" is none picked: the
/// state's usual zone applies, or the office's.
let usTimeZones: [(id: String, name: String)] = [
    ("America/New_York", "Eastern"),
    ("America/Chicago", "Central"),
    ("America/Denver", "Mountain"),
    ("America/Phoenix", "Arizona (Mountain, no daylight saving)"),
    ("America/Los_Angeles", "Pacific"),
    ("America/Anchorage", "Alaska"),
    ("Pacific/Honolulu", "Hawaii"),
    ("America/Puerto_Rico", "Atlantic (Puerto Rico, Virgin Islands)"),
    ("Pacific/Guam", "Chamorro (Guam, Northern Mariana Islands)"),
    ("Pacific/Pago_Pago", "Samoa"),
]
/// The website's words for no zone picked (client_edit.php).
let usTimeZoneNone = "The state's usual zone, or the office's"

/// The states and territories a client can live in (the server's US_STATES, 4.19.0): code and name.
let usStates: [(code: String, name: String)] = [
    ("AL", "Alabama"),
    ("AK", "Alaska"),
    ("AZ", "Arizona"),
    ("AR", "Arkansas"),
    ("CA", "California"),
    ("CO", "Colorado"),
    ("CT", "Connecticut"),
    ("DE", "Delaware"),
    ("DC", "District of Columbia"),
    ("FL", "Florida"),
    ("GA", "Georgia"),
    ("HI", "Hawaii"),
    ("ID", "Idaho"),
    ("IL", "Illinois"),
    ("IN", "Indiana"),
    ("IA", "Iowa"),
    ("KS", "Kansas"),
    ("KY", "Kentucky"),
    ("LA", "Louisiana"),
    ("ME", "Maine"),
    ("MD", "Maryland"),
    ("MA", "Massachusetts"),
    ("MI", "Michigan"),
    ("MN", "Minnesota"),
    ("MS", "Mississippi"),
    ("MO", "Missouri"),
    ("MT", "Montana"),
    ("NE", "Nebraska"),
    ("NV", "Nevada"),
    ("NH", "New Hampshire"),
    ("NJ", "New Jersey"),
    ("NM", "New Mexico"),
    ("NY", "New York"),
    ("NC", "North Carolina"),
    ("ND", "North Dakota"),
    ("OH", "Ohio"),
    ("OK", "Oklahoma"),
    ("OR", "Oregon"),
    ("PA", "Pennsylvania"),
    ("RI", "Rhode Island"),
    ("SC", "South Carolina"),
    ("SD", "South Dakota"),
    ("TN", "Tennessee"),
    ("TX", "Texas"),
    ("UT", "Utah"),
    ("VT", "Vermont"),
    ("VA", "Virginia"),
    ("WA", "Washington"),
    ("WV", "West Virginia"),
    ("WI", "Wisconsin"),
    ("WY", "Wyoming"),
    ("AS", "American Samoa"),
    ("GU", "Guam"),
    ("MP", "Northern Mariana Islands"),
    ("PR", "Puerto Rico"),
    ("VI", "U.S. Virgin Islands"),
]

struct ClientEditSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let existing: ClientInfo?          // nil = create new client
    /// The stored client email is unconfirmed (it came from the public referral form):
    /// clients.email_verified is false. Nothing is emailed to it until staff confirm it.
    private let emailUnconfirmed: Bool
    /// 4.45.0: the record's counselor_verified (false while a counselor address from the public
    /// referral form waits for staff to confirm it; nil from a server that does not report it).
    private let counselorVerified: Bool?
    /// The saved client's id and the result to tell the user. The presenter shows it and
    /// announces it once the sheet has gone: closing the sheet moves VoiceOver focus, which
    /// would cut off an announcement made from here.
    let onSaved: (_ clientId: Int, _ message: String) -> Void

    @State private var name = ""
    @State private var phone = ""
    @State private var email = ""
    @State private var address = ""
    @State private var usState = ""
    /// 4.49.0: the client's time zone when one is picked ("" none: the state's usual zone, or the
    /// office's), as the website's client form. It could be seen in the apps but not set.
    @State private var clientZone = ""
    /// Required for a new client and for one whose state is known (as the website); an older record with none can still be saved.
    /// 4.29.0: compared with the record as last loaded (`base`, Reload's after a conflict), as the save is.
    private var stateRequired: Bool { existing == nil || !(base?.state ?? "").isEmpty }
    @State private var status = "Pending Assessment"
    @State private var statusNote = ""
    /// Closing a case (3.0.35): why, and whether the person was employed at closure.
    @State private var closureReason = ""
    @State private var closureEmployed = ""
    @State private var closureEmployer = ""
    @State private var closureJobTitle = ""
    /// The job start date, when one is recorded.
    @State private var closureJobStartSet = false
    @State private var closureJobStart = Date()
    @State private var closureHours = ""
    @State private var closureWage = ""
    @State private var closureIndependence = ""
    /// Assistive technology at closure (4.25.0): device counts start from the device requests.
    @State private var closureAtRecommended = ""
    @State private var closureAtAcquired = ""
    @State private var closureAtInUse = ""
    @State private var closureAtNote = ""
    /// Office, custom fields and device counts from the record (4.25.0); nil for a new client.
    private let extras: ClientExtras?
    /// The office chosen (0 = no office; for a new client, -1 = the creator's own office, left unsent).
    @State private var officeId = 0
    /// For a new client: the fields and offices from form_options (empty from an older server).
    @State private var newClientFields: [CustomFieldEdit] = []
    @State private var newClientOffices: [OfficeChoice] = []
    /// Custom field answers by field id, as edited.
    @State private var customValues: [Int: String] = [:]
    @State private var counselorName = ""
    @State private var counselorAgency = ""
    @State private var counselorEmail = ""
    @State private var counselorPhone = ""
    @State private var guardianName = ""
    @State private var guardianPhone = ""
    @State private var guardianEmail = ""
    @State private var vrCaseNumber = ""
    @State private var ipeGoal = ""
    /// Date of birth, school (Pre-ETS) and IPE dates (4.34.0), "YYYY-MM-DD" or blank.
    @State private var dob = ""
    @State private var school = ""
    @State private var ipeDate = ""
    @State private var ipeAmendedOn = ""
    /// 4.35.0: the portal language, vision status and age of onset, and the expected return
    /// date from On Hold, as the website's client form. Sent only to a server that reports them
    /// (a 4.34.0 server neither sends nor saves them).
    @State private var language = "en"
    @State private var visionStatus = ""
    @State private var onsetText = ""
    @State private var holdUntilSet = false
    @State private var holdUntil = Date()
    /// The values the form opened with (or Reload brought in), for hasChanges, `orig` and to
    /// send the return date only when changed.
    @State private var opened435: [String]
    @State private var storedHoldUntil: String
    /// The record's 4.35.0 fields as last loaded (`extras`, or Reload's).
    @State private var baseExtras: ClientExtras?
    /// A new client matches one already on file (4.34.0): saving waits for "This is a different person".
    @State private var duplicateRefused = false
    @State private var notDuplicate = false
    @State private var staff: [StaffMember] = []
    /// The staff list could not be loaded: said, with a retry, instead of a picker with no names.
    @State private var staffError: String?
    @State private var assignedTo = 0
    @State private var clientType = "VR"
    @State private var a11yScreenReader = false
    @State private var a11yFormat = ""
    @State private var a11yPrimaryTech = ""
    @State private var a11yContact = ""
    @State private var a11yNotes = ""
    /// Staff confirmed the unconfirmed client email with the client (sent as email_verified).
    @State private var confirmEmail = false
    /// 4.45.0, as the Android app: "I confirmed this email address with the counselor" (sent as
    /// counselor_verified), what "Other" as the closing reason means (closure_note), and the
    /// signed-in person a new client starts assigned to.
    @State private var confirmCounselor = false
    @State private var closureSayWhy = ""
    @State private var selfAssigned = 0
    /// Texts (4.17.0): the agreement as the record has it, and how it was given.
    private let texting: ClientTexting?
    @State private var smsConsent = false
    @State private var smsSource = "In person"
    private static let smsSources = ["In person", "By phone", "In writing", "Referral form", "Client portal"]
    @State private var busy = false
    @State private var error: String?
    static let nameMissing = "Full name: enter the client's name before saving."
    /// The date boxes' unreadable text, which Save refuses (4.43.0).
    @State private var typed = TypedEntries()
    /// The record as last loaded from the server (4.28.0): `existing`, or the one Reload fetched
    /// after a conflict. Its updated_at is sent as loaded_at.
    @State private var base: ClientInfo?
    /// The texting agreement as last loaded (4.28.0): `texting`, or Reload's.
    @State private var textingBase: ClientTexting?
    /// The save was refused because someone else changed the client since it was loaded: Reload is offered.
    @State private var conflict = false
    @State private var reloading = false
    /// The number Reload put in the phone field (4.29.0), so the phone watcher skips that change.
    @State private var phoneFilledByReload: String?
    /// Sent as idem_key when a new client is created (4.28.0), so a retry after a lost reply
    /// does not create the client twice.
    @State private var idem = IdemKey()

    /// The form is filled from the record before it is first drawn, so it is never shown blank
    /// (and can't be saved with defaults) while the staff list is still loading.
    /// `emailVerified`: the record's email_verified (nil from a server that does not report it).
    init(existing: ClientInfo?, emailVerified: Bool? = nil, counselorVerified: Bool? = nil, texting: ClientTexting? = nil, extras: ClientExtras? = nil,
         onSaved: @escaping (_ clientId: Int, _ message: String) -> Void) {
        self.existing = existing
        self.counselorVerified = existing == nil ? nil : counselorVerified
        self.onSaved = onSaved
        _base = State(initialValue: existing)
        _textingBase = State(initialValue: texting)
        self.texting = texting
        self.extras = existing == nil ? nil : extras
        if existing != nil, let extras {
            _officeId = State(initialValue: extras.officeId ?? 0)
            _customValues = State(initialValue: Dictionary(extras.customFieldsEdit.map { ($0.id, $0.value) }, uniquingKeysWith: { a, _ in a }))
            // A new closure starts from the devices the requests record, as on the website.
            if extras.deviceCounts.recommended > 0 { _closureAtRecommended = State(initialValue: String(extras.deviceCounts.recommended)) }
            if extras.deviceCounts.acquired > 0 { _closureAtAcquired = State(initialValue: String(extras.deviceCounts.acquired)) }
        }
        _smsConsent = State(initialValue: texting?.agreed ?? false)
        _smsSource = State(initialValue: texting?.source ?? "In person")
        if existing == nil { _officeId = State(initialValue: -1) }
        let ex = existing == nil ? nil : extras
        let lang = ex?.preferredLanguage == "es" ? "es" : "en"
        let vision = ex?.visionStatus ?? ""
        let onset = ex?.visionOnsetAge.map(String.init) ?? ""
        let until = ex?.onHoldUntil ?? ""
        _language = State(initialValue: lang)
        _visionStatus = State(initialValue: vision)
        _onsetText = State(initialValue: onset)
        if let day = APIDate.strictDay(until) {
            _holdUntilSet = State(initialValue: true)
            _holdUntil = State(initialValue: day)
        }
        _storedHoldUntil = State(initialValue: until)
        _opened435 = State(initialValue: [lang, vision, onset, until])
        _baseExtras = State(initialValue: ex)
        emailUnconfirmed = emailVerified == false
            && !(existing?.email ?? "").trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
        guard let existing else { return }
        _name = State(initialValue: existing.name)
        _phone = State(initialValue: existing.phone ?? "")
        _email = State(initialValue: existing.email ?? "")
        _address = State(initialValue: existing.address ?? "")
        _usState = State(initialValue: existing.state ?? "")
        _clientZone = State(initialValue: existing.timeZone ?? "")
        _status = State(initialValue: existing.status)
        _assignedTo = State(initialValue: existing.assignedTo ?? 0)
        _counselorName = State(initialValue: existing.counselorName ?? "")
        _counselorAgency = State(initialValue: existing.counselorAgency ?? "")
        _counselorEmail = State(initialValue: existing.counselorEmail ?? "")
        _counselorPhone = State(initialValue: existing.counselorPhone ?? "")
        _guardianName = State(initialValue: existing.guardianName ?? "")
        _guardianPhone = State(initialValue: existing.guardianPhone ?? "")
        _guardianEmail = State(initialValue: existing.guardianEmail ?? "")
        _vrCaseNumber = State(initialValue: existing.vrCaseNumber ?? "")
        _ipeGoal = State(initialValue: existing.ipeGoal ?? "")
        _dob = State(initialValue: existing.dob ?? "")
        _school = State(initialValue: existing.school ?? "")
        _ipeDate = State(initialValue: existing.ipeDate ?? "")
        _ipeAmendedOn = State(initialValue: existing.ipeAmendedOn ?? "")
        _clientType = State(initialValue: existing.clientType ?? "VR")
        _a11yScreenReader = State(initialValue: existing.a11yScreenReader ?? false)
        _a11yFormat = State(initialValue: existing.a11yFormat ?? "")
        _a11yPrimaryTech = State(initialValue: existing.a11yPrimaryTech ?? "")
        _a11yContact = State(initialValue: existing.a11yContact ?? "")
        _a11yNotes = State(initialValue: existing.a11yNotes ?? "")
    }

    static var closureReasons: [String] {
        FormOptions.list("closure_reasons", ["Employed", "Goals met", "Declined further services", "Unable to contact", "Moved away",
                                             "Health or medical", "Not eligible", "Transferred to another provider", "Other"])
    }
    /// 4.29.0: against `base`, as the save's checks are, so after Reload the closure fields shown are the ones sent.
    private var statusChanged: Bool { existing != nil && base?.status != status }

    /// The unconfirmed email is still the one in the field: it can be confirmed here. A different
    /// address typed by staff is confirmed by the server when saved.
    private var offersEmailConfirmation: Bool {
        emailUnconfirmed && email.trimmingCharacters(in: .whitespacesAndNewlines)
            == (base?.email ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
    }

    /// Only staff with client access can be assigned a client (save_client refuses anyone else,
    /// as the website's list does); an older server that does not say keeps everyone offered.
    private var clientStaff: [StaffMember] { staff.filter { $0.canClients != false } }

    /// The row for a current assignee the list does not offer.
    private var currentAssigneeLabel: String {
        if staff.isEmpty { return existing == nil && assignedTo == selfAssigned ? "You" : "Current instructor" }
        if let member = staff.first(where: { $0.id == assignedTo }) { return "\(member.name) (current, no client access)" }
        return "Current instructor (inactive)"
    }

    /// Every field as text, to tell whether anything was changed since the form opened.
    private var values: [String] {
        [name, phone, email, address, status, statusNote, counselorName, counselorAgency,
         counselorEmail, counselorPhone, String(assignedTo), clientType, a11yScreenReader ? "1" : "0",
         a11yFormat, a11yPrimaryTech, a11yContact, a11yNotes, confirmEmail ? "1" : "0",
         guardianName, guardianPhone, guardianEmail, vrCaseNumber, ipeGoal, usState,
         dob, school, ipeDate, ipeAmendedOn, clientZone]
    }
    /// The same fields as the form opens with them (see init and the property defaults).
    private static func values(of c: ClientInfo?) -> [String] {
        [c?.name ?? "", c?.phone ?? "", c?.email ?? "", c?.address ?? "", c?.status ?? "Pending Assessment", "",
         c?.counselorName ?? "", c?.counselorAgency ?? "", c?.counselorEmail ?? "", c?.counselorPhone ?? "",
         String(c?.assignedTo ?? 0), c?.clientType ?? "VR", (c?.a11yScreenReader ?? false) ? "1" : "0",
         c?.a11yFormat ?? "", c?.a11yPrimaryTech ?? "", c?.a11yContact ?? "", c?.a11yNotes ?? "", "0",
         c?.guardianName ?? "", c?.guardianPhone ?? "", c?.guardianEmail ?? "", c?.vrCaseNumber ?? "", c?.ipeGoal ?? "", c?.state ?? "",
         c?.dob ?? "", c?.school ?? "", c?.ipeDate ?? "", c?.ipeAmendedOn ?? "", c?.timeZone ?? ""]
    }
    private var originalCustom: [Int: String] {
        Dictionary(customFields.map { ($0.id, $0.value) }, uniquingKeysWith: { a, _ in a })
    }
    /// Custom answers changed in this form: only these are sent.
    private var changedCustom: [Int: String] {
        let original = originalCustom
        return customValues.filter { original[$0.key] != $0.value }
    }
    /// The counselor's address can be confirmed here: one is typed, and it is not confirmed
    /// yet or is not the one on the record.
    private var offersCounselorConfirmation: Bool {
        ClientParity.offersCounselorConfirmation(typed: counselorEmail, stored: base?.counselorEmail, verified: counselorVerified)
    }
    /// The stored counselor address, still unconfirmed and still the one in the field.
    private var counselorStillUnconfirmed: Bool {
        counselorVerified == false && counselorEmail.trimmingCharacters(in: .whitespacesAndNewlines)
            == (base?.counselorEmail ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
    }

    private var closureTyped: Bool {
        confirmCounselor || !closureSayWhy.isEmpty ||
        ![closureJobTitle, closureHours, closureWage, closureIndependence, closureAtInUse, closureAtNote].allSatisfy(\.isEmpty) || closureJobStartSet
    }
    /// The 4.35.0 fields as the form holds them (the return date as yyyy-MM-dd, "" when off).
    private var values435: [String] {
        [language, visionStatus, onsetText.trimmingCharacters(in: .whitespaces), holdUntilSet ? APIDate.day(holdUntil) : ""]
    }
    /// Whether the server takes the 4.35.0 fields: a new client always offers them (an older
    /// server ignores unknown keys); an existing one only when its record reported them.
    private var sends435: Bool { existing == nil || extras?.supports435 == true }
    /// Vision statuses: the organisation's list once form_options has sent it (none before, so a
    /// built-in list never stands in for the organisation's), always with the client's current
    /// one, so it is never cleared without a word.
    private var visionChoices: [String] {
        let list = FormOptions.has("vision_statuses") ? FormOptions.list("vision_statuses", []) : []
        return visionStatus.isEmpty || list.contains(visionStatus) ? list : list + [visionStatus]
    }

    /// The server's today (its time zone), as a day on this phone's calendar: the earliest
    /// expected return date the server accepts.
    static var serverToday: Date {
        Calendar.current.startOfDay(for: APIDate.parseDay(APIDate.dayCentral(Date())) ?? Date())
    }
    /// The website's rule for the age of onset: blank, or a whole number from 0 to 120.
    static func onsetAgeProblem(_ raw: String) -> String? {
        let t = raw.trimmingCharacters(in: .whitespaces)
        if t.isEmpty { return nil }
        guard t.count <= 3, t.allSatisfy(\.isASCII), t.allSatisfy(\.isNumber), let n = Int(t), n <= 120 else {
            return "Age when vision loss began: enter a whole number of years from 0 to 120, or leave it blank."
        }
        return nil
    }

    private var hasChanges: Bool {
        // A new client opens assigned to the signed-in person: that is not a change typed here.
        var opened = Self.values(of: existing)
        if existing == nil && selfAssigned > 0 && opened.count > 10 { opened[10] = String(selfAssigned) }
        return values != opened || smsConsent != (texting?.agreed ?? false) || values435 != opened435
            || officeId != originalOffice || !changedCustom.isEmpty || closureTyped
    }
    private var offices: [OfficeChoice] { existing == nil ? newClientOffices : (extras?.offices ?? []) }
    private var customFields: [CustomFieldEdit] { existing == nil ? newClientFields : (extras?.customFieldsEdit ?? []) }
    private var originalOffice: Int { existing == nil ? -1 : (extras?.officeId ?? 0) }

    @State private var askingDiscard = false

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: existing == nil ? "New client" : "Edit client") {
                if conflict {
                    // 4.28.0: someone else saved this client since it was opened. What was typed
                    // stays in the form; Reload brings in their changes for the fields not edited here.
                    Section {
                        Button {
                            Task { await reload() }
                        } label: {
                            Text(reloading ? "Reloading…" : "Reload the client's saved details, keeping what you typed")
                                .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
                        }
                        .disabled(reloading || busy)
                    }
                }
                // Each name stays visible above its field (a filled-in edit form showed bare values).
                HeadedSection("Client") {
                    CaptionedField(label: "Full name (required)", text: $name, prompt: "Full name", errorName: "Full name")
                        // Once a name is typed, "enter the client's name" no longer stays on the
                        // box until the next Save (round 1).
                        .onValueChange(of: name) { typedName in
                            if error == Self.nameMissing, !typedName.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty { error = nil }
                        }
                    // 4.34.0: a new client who matches someone on file is saved only once this is on.
                    if duplicateRefused {
                        Toggle("This is a different person", isOn: $notDuplicate)
                    }
                    // Typed (4.43.0), MM/DD/YYYY, today or earlier; empty is not recorded.
                    TypedDateField("Date of birth", day: $dob, entries: typed, allowsEmpty: true, latest: Date())
                    if sends435 {
                        Picker("Vision status", selection: $visionStatus) {
                            Text("Not recorded").tag("")
                            ForEach(visionChoices, id: \.self) { Text($0).tag($0) }
                        }
                        CaptionedField(label: "Age when vision loss began (0 to 120, optional)", text: $onsetText,
                                       keyboard: .numberPad, errorName: "Age when vision loss began")
                    }
                    CaptionedField(label: "Phone", text: $phone, keyboard: .phonePad)
                        // A new number needs the client's agreement again (the server clears it too).
                        // 4.29.0: compared with the record as last loaded (Reload's after a conflict), and
                        // not when Reload itself filled in the saved number, so a colleague's recorded
                        // agreement is never withdrawn by the reload.
                        .onValueChange(of: phone) { new in
                            if let filled = phoneFilledByReload {
                                phoneFilledByReload = nil
                                if new == filled { return }
                            }
                            if new.trimmingCharacters(in: .whitespaces) != (base?.phone ?? "").trimmingCharacters(in: .whitespaces) { smsConsent = false }
                        }
                    // Texts (4.17.0), as the website's client form: after STOP, only the client's START turns them back on.
                    if textingBase?.optedOut == true {
                        Text(textingBase?.words ?? "")
                    } else if !phone.trimmingCharacters(in: .whitespaces).isEmpty {
                        Toggle("The client agreed to text messages at this number", isOn: $smsConsent)
                        if smsConsent {
                            Picker("How they agreed", selection: $smsSource) {
                                ForEach(Self.smsSources, id: \.self) { Text($0).tag($0) }
                            }
                        }
                    }
                    CaptionedField(label: "Email", text: $email, keyboard: .emailAddress).textInputAutocapitalization(.never)
                    // An address from the public referral form, not yet checked: said in words,
                    // with the confirmation beside it (as the counselor email on the website).
                    if offersEmailConfirmation {
                        VStack(alignment: .leading, spacing: 4) {
                            // The heading and its explanation as one stop.
                            VStack(alignment: .leading, spacing: 4) {
                                Text("Email not yet confirmed").font(.callout.weight(.semibold))
                                Text("This address came from the public referral form and has not been checked, so no session reminders, outcome survey or portal invitation go to it yet. Confirm it with the client first. Typing a different address also confirms the new one.")
                                    .font(.caption).foregroundStyle(Color.secondaryText)
                            }
                            .accessibilityElement(children: .combine)
                            Toggle("Confirmed with the client", isOn: $confirmEmail)
                                .helpInLabel("Confirms \(email.trimmingCharacters(in: .whitespacesAndNewlines)) as the client's email address when you save.", label: "Confirmed with the client")
                        }
                    }
                    CaptionedField(label: "Address", text: $address)
                    // Required (4.19.0): it sets the client's time zone for reminders and texts.
                    HelpedPicker(stateRequired ? "State (required)" : "State, not recorded yet", errorName: "State", selection: $usState) {
                        Text("Choose a state").tag("")
                        ForEach(usStates, id: \.code) { Text($0.name).tag($0.code) }
                    }
                    // 4.49.0: the website's own field and choices (client_edit.php); a zone no longer
                    // offered stays choosable on a record that has it.
                    Picker("Time zone for the client's emails and portal", selection: $clientZone) {
                        Text(usTimeZoneNone).tag("")
                        ForEach(usTimeZones, id: \.id) { Text($0.name).tag($0.id) }
                        if !clientZone.isEmpty, !usTimeZones.contains(where: { $0.id == clientZone }) { Text(clientZone).tag(clientZone) }
                    }
                }
                HeadedSection("Case status") {
                    Picker("Status", selection: $status) {
                        // A status since removed from the list stays choosable on a record that has it.
                        ForEach(clientStatuses.contains(status) || status.isEmpty ? clientStatuses : clientStatuses + [status], id: \.self) { Text($0) }
                    }
                    if statusChanged {
                        CaptionedField(label: status == "On Hold" ? "Reason for status change (required for On Hold)" : "Reason for status change",
                                       text: $statusNote, errorName: "Reason for status change")
                        Text("Recorded in the audit history.").font(.caption).foregroundStyle(Color.secondaryText)
                    }
                    // 4.35.0: as the website, under the reason; shown while the status is On Hold.
                    if status == "On Hold" && sends435 {
                        // One typed box (4.43.0), the server's today or later; empty is none.
                        TypedDateField("Expected return date", day: .typedDay(on: $holdUntilSet, $holdUntil), entries: typed,
                                       allowsEmpty: true, earliest: Self.serverToday, note: "On Hold only")
                    }
                    if statusChanged {
                        // Said before Save: the email can't be called back once it has gone.
                        if status == "Closed - Rehabilitated" {
                            Label("Saving with this status emails the client an outcome survey, if they have a confirmed email address and were not sent one in the last 30 days.",
                                  systemImage: "envelope")
                                .font(.callout)
                        }
                        if status.hasPrefix("Closed") {
                            HelpedPicker("Why is the case closing?", errorName: "Closing reason", selection: $closureReason) {
                                Text("Choose a reason").tag("")
                                ForEach(Self.closureReasons, id: \.self) { Text($0).tag($0) }
                            }
                            if closureReason == "Other" {
                                CaptionedField(label: "Say why", text: $closureSayWhy, errorName: "Say why")
                            }
                            Picker("Employed at closure?", selection: $closureEmployed) {
                                Text("Not recorded").tag("")
                                Text("Yes").tag("yes")
                                Text("No").tag("no")
                            }
                            if closureEmployed == "yes" {
                                CaptionedField(label: "Employer", text: $closureEmployer)
                                CaptionedField(label: "Job title", text: $closureJobTitle)
                                // One typed box (4.43.0); empty is not recorded.
                                TypedDateField("Job start date", day: .typedDay(on: $closureJobStartSet, $closureJobStart), entries: typed,
                                               allowsEmpty: true)
                                CaptionedField(label: "Hours a week", text: $closureHours, keyboard: .decimalPad)
                                CaptionedField(label: "Hourly wage (dollars)", text: $closureWage, keyboard: .decimalPad)
                            }
                            CaptionedField(label: "Independence outcome (for a goal without a job, such as reading mail or using a phone on their own)",
                                           text: $closureIndependence, lines: 1...4)
                            CaptionedField(label: "Devices recommended", text: $closureAtRecommended, keyboard: .numberPad,
                                           errorName: "Devices recommended")
                            CaptionedField(label: "Devices the client got", text: $closureAtAcquired, keyboard: .numberPad,
                                           errorName: "Devices the client got")
                            Picker("Using their devices at closure?", selection: $closureAtInUse) {
                                Text("Not recorded").tag("")
                                Text("Yes").tag("yes")
                                Text("No").tag("no")
                            }
                            CaptionedField(label: "Technology note (such as a device still on order, or why one is not used)", text: $closureAtNote)
                        }
                    }
                    // Offices (4.22.0): shown only when the organisation uses them.
                    if !offices.isEmpty {
                        Picker("Office", selection: $officeId) {
                            if existing == nil { Text("Your own office").tag(-1) }
                            Text("No office").tag(0)
                            // A closed office the record still has stays choosable.
                            if officeId > 0 && !offices.contains(where: { $0.id == officeId }) {
                                Text(extras?.office ?? "Current office").tag(officeId)
                            }
                            ForEach(offices) { Text($0.name).tag($0.id) }
                        }
                    }
                    if api.scoped {
                        // The server keeps a caseload-only account's clients assigned to it and
                        // ignores any other choice, so none is offered.
                        LabeledContent("Assigned instructor", value: "You")
                        Text("Your account works only its own caseload, so clients you add or edit stay assigned to you.")
                            .font(.caption).foregroundStyle(Color.secondaryText)
                    } else {
                        if let staffError {
                            ErrorBanner(message: staffError)
                            Button { Task { await loadStaff() } } label: {
                                Label("Try loading staff again", systemImage: "arrow.clockwise")
                            }
                        }
                        Picker("Assigned instructor", selection: $assignedTo) {
                            Text("Unassigned").tag(0)
                            // The current assignee stays selectable while the list loads, or when
                            // that person is no longer active.
                            if assignedTo != 0 && !clientStaff.contains(where: { $0.id == assignedTo }) {
                                Text(currentAssigneeLabel).tag(assignedTo)
                            }
                            ForEach(clientStaff) { member in Text(member.name).tag(member.id) }
                        }
                    }
                }
                HeadedSection("Vocational rehabilitation (VR) counselor") {
                    CaptionedField(label: "Counselor name", text: $counselorName)
                    CaptionedField(label: "Agency / district", text: $counselorAgency)
                    CaptionedField(label: "Counselor email", text: $counselorEmail, keyboard: .emailAddress, errorName: "Counselor email").textInputAutocapitalization(.never)
                    // 4.45.0: the website's and the Android app's tick. The reason is in the
                    // switch's own label, not a stop of its own.
                    if offersCounselorConfirmation {
                        Toggle(ClientParity.counselorConfirmLabel, isOn: $confirmCounselor)
                            .helpInLabel(counselorStillUnconfirmed
                                         ? "This address came from the public referral form and has not been confirmed, so no reports or portal link go to it until it is."
                                         : "", label: ClientParity.counselorConfirmLabel)
                    }
                    CaptionedField(label: "Counselor phone", text: $counselorPhone, keyboard: .phonePad)
                }
                HeadedSection("Plan for employment (IPE)") {
                    CaptionedField(label: "VR case or participant number", text: $vrCaseNumber)
                    CaptionedField(label: "IPE employment goal", text: $ipeGoal)
                    TypedDateField("IPE date", day: $ipeDate, entries: typed, allowsEmpty: true, latest: Date())
                    TypedDateField("IPE amended on", day: $ipeAmendedOn, entries: typed, allowsEmpty: true, latest: Date())
                }
                HeadedSection("Parent or guardian") {
                    CaptionedField(label: "Guardian name", text: $guardianName)
                    CaptionedField(label: "Guardian phone", text: $guardianPhone, keyboard: .phonePad)
                    CaptionedField(label: "Guardian email", text: $guardianEmail, keyboard: .emailAddress).textInputAutocapitalization(.never)
                }
                if !customFields.isEmpty {
                    let fields = customFields
                    HeadedSection("More details") {
                        ScopedForEach("custom-field", fields) { field in
                            CustomFieldEditor(field: field, value: Binding(
                                get: { customValues[field.id] ?? "" },
                                set: { customValues[field.id] = $0 }), entries: typed)
                        }
                    }
                }
                HeadedSection("Case type") {
                    Picker("Client type", selection: $clientType) { ForEach(clientTypes, id: \.self) { Text($0) } }
                    if clientType == "Pre-ETS" {
                        CaptionedField(label: "School", text: $school, errorName: "School")
                    }
                }
                HeadedSection("Accessibility & access needs") {
                    Toggle("Uses a screen reader", isOn: $a11yScreenReader)
                    Picker("Preferred format", selection: $a11yFormat) {
                        Text("No preference").tag("")
                        ForEach(a11yFormats, id: \.self) { Text($0).tag($0) }
                    }
                    CaptionedField(label: "Primary assistive technology", text: $a11yPrimaryTech)
                    Picker("Preferred contact", selection: $a11yContact) {
                        // Told apart from the "No preference" choice below, as on the website.
                        Text("No preference recorded").tag("")
                        ForEach(a11yContacts, id: \.self) { Text($0).tag($0) }
                    }
                    CaptionedField(label: "Access notes", text: $a11yNotes, lines: 2...5)
                    if sends435 {
                        Picker("Preferred language (the client's portal and emails use it)", selection: $language) {
                            Text("English").tag("en")
                            Text("Spanish").tag("es")
                        }
                    }
                    // As on the website: the client reads (and can change) these on the portal.
                    Text("Shown to the client on their portal, where they can also change it. Keep internal remarks in case notes.")
                        .font(.caption).foregroundStyle(Color.secondaryText)
                }
            }
            .navigationTitle(existing == nil ? "New client" : "Edit client")
            // The duplicate check was for the name, date of birth, phone and email as sent: a
            // change to any of them is checked again, so "This is a different person" goes.
            .onValueChange(of: [name, dob, phone, email]) { _ in
                if duplicateRefused { duplicateRefused = false; notDuplicate = false }
            }
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    // Not dimmed for a missing name: save() says which field is needed.
                    Button("Save") { Task { await save() } }
                        .disabled(busy)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy,
                                 question: existing == nil ? "Discard this new client?" : "Discard your changes to this client?",
                                 asking: $askingDiscard) { dismiss() }
            .task { await loadStaff() }
            .task { await loadNewClientOptions() }
            .onAppear {
                // 4.45.0: a new client starts assigned to the person adding it, as in the
                // Android app (a caseload-only account's are kept theirs by the server).
                if existing == nil && !api.scoped && selfAssigned == 0 && assignedTo == 0 && api.userId > 0 {
                    selfAssigned = api.userId
                    assignedTo = api.userId
                }
            }
        }
    }

    /// The custom fields and offices a new client can have (form_options, 4.25.0); an older
    /// server, or a failure, leaves both out and the server keeps its defaults.
    private func loadNewClientOptions() async {
        guard existing == nil, let r: NewClientOptions = try? await api.call("form_options") else { return }
        newClientFields = r.customFields
        newClientOffices = r.offices
    }

    private func loadStaff() async {
        guard !api.scoped else { return }
        staffError = nil
        do {
            let response: StaffResponse = try await api.call("staff")
            staff = response.staff
        } catch {
            showFormError("Could not load the staff list, so an instructor can't be chosen. \(error.localizedDescription)", in: &staffError)
        }
    }

    private func save() async {
        if typed.refuses(&error) { return }
        guard !name.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else {
            showFormError(Self.nameMissing, in: &error)
            return
        }
        busy = true; error = nil
        do {
            // Tolerant: once the server says ok, a missing id must not report the save as failed.
            struct SaveResult: Decodable {
                let clientId: Int
                /// True when saving re-opened an archived record (false from an older server).
                let unarchived: Bool
                /// Whether the outcome survey email went out: nil when none was due (or from an
                /// older server); false also when the client has no valid email address.
                let surveySent: Bool?
                /// An older app's save-then-warn (4.34.0 apps are refused first) and the Pre-ETS age note.
                let duplicateWarning: String?
                let advisory: String?
                /// 4.49.0: the phone number changed, so texts are off until the client agrees again (as the website says).
                let smsNote: String?
                private enum CodingKeys: String, CodingKey { case ok, clientId, unarchived, surveySent, duplicateWarning, advisory, smsNote }
                init(from decoder: Decoder) throws {
                    let c = try decoder.container(keyedBy: CodingKeys.self)
                    guard (try? c.decode(Bool.self, forKey: .ok)) == true else {
                        throw DecodingError.dataCorruptedError(forKey: .ok, in: c, debugDescription: "not ok")
                    }
                    clientId = (try? c.decode(Int.self, forKey: .clientId)) ?? 0
                    unarchived = (try? c.decode(Bool.self, forKey: .unarchived)) ?? false
                    surveySent = try? c.decodeIfPresent(Bool.self, forKey: .surveySent)
                    duplicateWarning = (try? c.decodeIfPresent(String.self, forKey: .duplicateWarning)) ?? nil
                    advisory = (try? c.decodeIfPresent(String.self, forKey: .advisory)) ?? nil
                    smsNote = (try? c.decodeIfPresent(String.self, forKey: .smsNote)) ?? nil
                }
            }
            if usState.isEmpty && stateRequired {
                showFormError("State: choose the state the client lives in. It sets their time zone for reminders and texts.", in: &error)
                return
            }
            // 4.49.0: the server saves a time zone only with the state (save_client writes both
            // together), so an older record with no state needs one before its zone can change.
            if usState.isEmpty && clientZone != (base?.timeZone ?? "") {
                showFormError("State: choose the state the client lives in. It sets their time zone for reminders and texts.", in: &error)
                return
            }
            // A new client's required fields are checked here, by name (an existing record sends only what changed).
            if existing == nil, let missing = customFields.first(where: { $0.required && (customValues[$0.id] ?? "").trimmingCharacters(in: .whitespacesAndNewlines).isEmpty }) {
                showFormError("\(missing.label): this is required.", in: &error, field: missing.label)
                return
            }
            // 4.34.0: as the website, going On Hold needs a reason.
            if status == "On Hold" && (base?.status ?? "") != status && statusNote.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
                showFormError("Say why the client is going On Hold (for example, waiting for the authorization).", in: &error, field: "Reason for status change")
                return
            }
            for (value, label) in [(dob, "Date of birth"), (ipeDate, "IPE date"), (ipeAmendedOn, "IPE amended on")] {
                guard !value.isEmpty else { continue }
                guard let day = APIDate.strictDay(value) else {
                    showFormError("\(label): enter the date as year-month-day, such as 2024-05-01, or turn it off.", in: &error); return
                }
                if day > Date() {
                    showFormError("\(label): the date cannot be in the future.", in: &error); return
                }
            }
            if sends435, let problem = Self.onsetAgeProblem(onsetText) {
                showFormError(problem, in: &error, field: "Age when vision loss began")
                return
            }
            if status.hasPrefix("Closed") && (base?.status ?? "") != status && closureReason.isEmpty {
                showFormError("Closing reason: choose why the case is closing.", in: &error)
                return
            }
            if status.hasPrefix("Closed") && (base?.status ?? "") != status {
                for (value, what) in [(closureAtRecommended, "Devices recommended"), (closureAtAcquired, "Devices the client got")] {
                    let t = value.trimmingCharacters(in: .whitespaces)
                    if !t.isEmpty && (t.count > 2 || !t.allSatisfy(\.isASCII) || Int(t) == nil) {
                        showFormError("\(what): enter a whole number from 0 to 99, or leave it blank.", in: &error)
                        return
                    }
                }
                // 4.49.0: hours and money are typed one way in every app (TypedNumber): a comma only as
                // a thousands separator. (The server takes every comma out, so "12,5" was 125.)
                if closureEmployed == "yes" {
                    for (value, what) in [(closureHours, "Hours a week"), (closureWage, "Hourly wage (dollars)")] {
                        if let comma = TypedNumber.commaProblem(moneyInput(value), field: what) {
                            showFormError(comma, in: &error, field: what)
                            return
                        }
                    }
                }
            }
            var body: [String: Any] = [
                "id": existing?.id ?? 0,
                "name": name, "phone": phone, "email": email, "address": address,
                "status": status, "status_note": statusNote, "assigned_to": assignedTo,
                "counselor_name": counselorName, "counselor_agency": counselorAgency,
                "counselor_email": counselorEmail, "counselor_phone": counselorPhone,
                "guardian_name": guardianName, "guardian_phone": guardianPhone, "guardian_email": guardianEmail,
                "vr_case_number": vrCaseNumber, "ipe_goal": ipeGoal,
                "client_type": clientType, "a11y_screen_reader": a11yScreenReader ? 1 : 0,
                "a11y_format": a11yFormat, "a11y_primary_tech": a11yPrimaryTech,
                "a11y_contact": a11yContact, "a11y_notes": a11yNotes,
                // 4.34.0: as the website's form (blank clears).
                "dob": dob, "ipe_date": ipeDate, "ipe_amended_on": ipeAmendedOn,
            ]
            if clientType == "Pre-ETS" { body["school"] = school }
            if sends435 {
                // 4.35.0: as the website's form (blank clears the vision fields).
                body["preferred_language"] = language
                body["vision_status"] = visionStatus
                body["vision_onset_age"] = onsetText.trimmingCharacters(in: .whitespaces)
                // Blank keeps a stored return date (on_hold_input); a date is sent when it is new,
                // so an overdue one already stored never blocks saving other changes.
                let until = status == "On Hold" && holdUntilSet ? APIDate.day(holdUntil) : ""
                body["on_hold_until"] = until == storedHoldUntil && (base?.status ?? "") == status ? "" : until
            }
            if existing == nil {
                // 4.34.0: a possible duplicate is refused until "This is a different person".
                body["dup_check"] = 1
                if notDuplicate { body["not_duplicate"] = 1 }
            }
            if status.hasPrefix("Closed") && (base?.status ?? "") != status {
                body["closure_reason"] = closureReason
                // 4.45.0: "Say why" for the reason Other; without it, the reason for the status change as before.
                let sayWhy = closureSayWhy.trimmingCharacters(in: .whitespacesAndNewlines)
                body["closure_note"] = closureReason == "Other" && !sayWhy.isEmpty ? sayWhy : statusNote
                body["closure_employed"] = closureEmployed
                body["closure_employer"] = closureEmployer
                if closureEmployed == "yes" {
                    body["closure_job_title"] = closureJobTitle
                    body["closure_job_start"] = closureJobStartSet ? APIDate.day(closureJobStart) : ""
                    body["closure_hours"] = closureHours.trimmingCharacters(in: .whitespaces)
                    body["closure_wage"] = closureWage.trimmingCharacters(in: .whitespaces)
                }
                body["closure_independence"] = closureIndependence
                body["closure_at_recommended"] = closureAtRecommended.trimmingCharacters(in: .whitespaces)
                body["closure_at_acquired"] = closureAtAcquired.trimmingCharacters(in: .whitespaces)
                body["closure_at_in_use"] = closureAtInUse
                body["closure_at_note"] = closureAtNote
            }
            // Sent only when changed: an unchanged office (even a closed one) stays as stored.
            // A new client's "Your own office" (-1) is left unsent: the server gives the creator's office.
            if !offices.isEmpty && officeId != originalOffice && officeId >= 0 {
                body["office_id"] = officeId == 0 ? NSNull() : officeId as Any
            }
            let customSent = changedCustom
            if !customSent.isEmpty {
                body["custom"] = Dictionary(uniqueKeysWithValues: customSent.map { (String($0.key), $0.value) })
            }
            // Sent only when staff turned the confirmation on; otherwise the server keeps the
            // stored state (and confirms an address staff typed themselves).
            let emailStaysUnconfirmed = offersEmailConfirmation && !confirmEmail
            if offersEmailConfirmation && confirmEmail { body["email_verified"] = true }
            // 4.45.0: the counselor's address, confirmed by staff (a kept, unconfirmed one stays
            // unconfirmed on the server unless this is sent).
            if offersCounselorConfirmation && confirmCounselor { body["counselor_verified"] = true }
            // Sent only when chosen: a server before 4.19.0 ignores it, and an empty one is refused.
            if !usState.isEmpty { body["state"] = usState }
            // 4.49.0: the time zone, sent only when it was changed here ("" clears it: the state's
            // usual zone applies again); unsent, the server keeps the one stored.
            if clientZone != (base?.timeZone ?? "") { body["time_zone"] = clientZone }
            // Sent only when changed here (4.28.0): a save (after a Reload too) never records or
            // withdraws the texting agreement under this person unless they changed it; unsent,
            // the server keeps it as stored (and clears it for a new number itself).
            if textingBase?.optedOut != true {
                let agreed = smsConsent && !phone.trimmingCharacters(in: .whitespaces).isEmpty
                if agreed != (textingBase?.agreed ?? false)
                    || (agreed && smsSource != (textingBase?.source ?? "In person")) {
                    body["sms_consent"] = agreed
                    body["sms_consent_source"] = smsSource
                }
            }
            // 4.28.0: the record's updated_at as loaded, so the server refuses the save (409)
            // when someone else changed the client since, instead of undoing their change.
            if existing != nil, let loadedAt = base?.updatedAt, !loadedAt.isEmpty {
                body["loaded_at"] = loadedAt
                // The values the form opened with (4.28.0), for the keys sent: a conflict then
                // names the fields the other person changed.
                if let base { body["orig"] = Self.openedValues(of: base, extras: baseExtras).filter { body[$0.key] != nil } }
            }
            // A new client: a retry after a lost reply is recognised and not created twice.
            if existing == nil { body["idem_key"] = idem.key(for: body) }
            var refusedConflict = false
            var refusedDuplicate = false
            var refusedFields: [String: String] = [:]
            let result: SaveResult
            do {
                result = try await api.call("save_client", body: body,
                                            refusal: { reply in
                                                refusedConflict = (reply["conflict"] as? Bool) == true
                                                refusedDuplicate = (reply["duplicate"] as? Bool) == true
                                                refusedFields = (reply["errors"] as? [String: String]) ?? [:]
                                            })
            } catch {
                idem.failed(error)
                if refusedDuplicate {
                    // Nothing was saved: the match is said with Full name, and the switch to
                    // save anyway appears just below it.
                    duplicateRefused = true
                    notDuplicate = false
                    showFormError(refusedFields["name"] ?? error.localizedDescription, in: &self.error, field: "Full name")
                    busy = false
                    return
                }
                if refusedConflict {
                    conflict = true
                    let said = error.localizedDescription
                    showFormError(said + " What you typed is still in the form.", in: &self.error)
                    busy = false
                    return
                }
                // 4.34.0: a refusal about a field whose name differs from the server's words.
                if case APIError.server(let message) = error, let field = Self.refusalField(message, keys: Array(refusedFields.keys)) {
                    showFormError(message, in: &self.error, field: field)
                    busy = false
                    return
                }
                throw error
            }
            idem.answered()
            conflict = false
            // Saving an archived record with an open status re-opens it, as on the website.
            var message = result.unarchived
                ? "Client saved. The archived record was re-opened and is back in the active client lists."
                : "Client saved."
            // Closing a case as rehabilitated emails the outcome survey; a failed send is said,
            // as on the website, so it can be retried. A client with no email address is not
            // surveyed, so that is not reported as a failure.
            if result.surveySent == true {
                message += " An outcome survey was emailed to the client."
            } else if result.surveySent == false && emailStaysUnconfirmed {
                message += " No outcome survey was emailed, because the client's email address is not yet confirmed."
            } else if result.surveySent == false && email.trimmingCharacters(in: .whitespaces).contains("@") {
                message += " The outcome survey email could not be sent. Close the case again later or check the email settings."
            }
            if let warning = result.duplicateWarning, !warning.isEmpty { message += " " + warning }
            if let advisory = result.advisory, !advisory.isEmpty { message += " " + advisory }
            if let texts = result.smsNote, !texts.isEmpty { message += " " + texts }
            onSaved(result.clientId > 0 ? result.clientId : (existing?.id ?? 0), message)
            dismiss()
        } catch {
            showFormError(existing == nil ? IdemKey.message(for: error, what: "the new client") : error.localizedDescription, in: &self.error)
            busy = false
        }
    }

    /// The form field a save_client refusal is about when its words differ from the field's
    /// name ("IPE amendment date: …" is IPE amended on; the future date of birth; On Hold).
    static func refusalField(_ message: String, keys: [String]) -> String? {
        let byKey = ["ipe_amended_on": "IPE amended on", "ipe_date": "IPE date", "dob": "Date of birth", "school": "School",
                     "vision_onset_age": "Age when vision loss began", "on_hold_until": "Expected return date",
                     "status_note": "Reason for status change"]
        if let key = keys.sorted().first(where: { byKey[$0] != nil }) { return byKey[key] }
        if message.hasPrefix("IPE amendment date") { return "IPE amended on" }
        if message.hasPrefix("The date of birth") || message.hasPrefix("Date of birth") { return "Date of birth" }
        if message.hasPrefix("Say why the client is going On Hold") { return "Reason for status change" }
        return nil
    }

    /// The record's values under the keys save_client takes (sent as `orig`, 4.28.0).
    private static func openedValues(of c: ClientInfo, extras: ClientExtras?) -> [String: Any] {
        var values: [String: Any] = [
            // 4.35.0: as the record reported them.
            "preferred_language": extras?.preferredLanguage == "es" ? "es" : "en",
            "vision_status": extras?.visionStatus ?? "",
            "vision_onset_age": extras?.visionOnsetAge.map(String.init) ?? "",
            "on_hold_until": extras?.onHoldUntil ?? "",
        ]
        values.merge(openedCoreValues(of: c)) { a, _ in a }
        return values
    }

    private static func openedCoreValues(of c: ClientInfo) -> [String: Any] {
        [
            "name": c.name, "phone": c.phone ?? "", "email": c.email ?? "", "address": c.address ?? "",
            "status": c.status, "assigned_to": c.assignedTo ?? 0,
            "counselor_name": c.counselorName ?? "", "counselor_agency": c.counselorAgency ?? "",
            "counselor_email": c.counselorEmail ?? "", "counselor_phone": c.counselorPhone ?? "",
            "guardian_name": c.guardianName ?? "", "guardian_phone": c.guardianPhone ?? "", "guardian_email": c.guardianEmail ?? "",
            "vr_case_number": c.vrCaseNumber ?? "", "ipe_goal": c.ipeGoal ?? "",
            "client_type": c.clientType ?? "VR", "a11y_screen_reader": (c.a11yScreenReader ?? false) ? 1 : 0,
            "a11y_format": c.a11yFormat ?? "", "a11y_primary_tech": c.a11yPrimaryTech ?? "",
            "a11y_contact": c.a11yContact ?? "", "a11y_notes": c.a11yNotes ?? "", "state": c.state ?? "",
            "dob": c.dob ?? "", "ipe_date": c.ipeDate ?? "", "ipe_amended_on": c.ipeAmendedOn ?? "", "school": c.school ?? "",
        ]
    }

    /// After a conflict (4.28.0): loads the client as saved now. A field not edited here takes the
    /// saved value (someone else's change); a field edited here keeps what was typed. The next
    /// Save is then checked against this load.
    private func reload() async {
        guard let id = existing?.id, let old = base else { return }
        reloading = true
        defer { reloading = false }
        do {
            let fresh: ClientDetail = try await api.call("client", query: ["id": String(id)])
            let now = fresh.client
            func take<T: Equatable>(_ field: inout T, _ was: T, _ saved: T) { if field == was { field = saved } }
            take(&name, old.name, now.name)
            let phoneBefore = phone
            take(&phone, old.phone ?? "", now.phone ?? "")
            if phone != phoneBefore { phoneFilledByReload = phone }
            take(&email, old.email ?? "", now.email ?? "")
            take(&address, old.address ?? "", now.address ?? "")
            take(&usState, old.state ?? "", now.state ?? "")
            take(&clientZone, old.timeZone ?? "", now.timeZone ?? "")
            take(&status, old.status, now.status)
            take(&assignedTo, old.assignedTo ?? 0, now.assignedTo ?? 0)
            take(&counselorName, old.counselorName ?? "", now.counselorName ?? "")
            take(&counselorAgency, old.counselorAgency ?? "", now.counselorAgency ?? "")
            take(&counselorEmail, old.counselorEmail ?? "", now.counselorEmail ?? "")
            take(&counselorPhone, old.counselorPhone ?? "", now.counselorPhone ?? "")
            take(&guardianName, old.guardianName ?? "", now.guardianName ?? "")
            take(&guardianPhone, old.guardianPhone ?? "", now.guardianPhone ?? "")
            take(&guardianEmail, old.guardianEmail ?? "", now.guardianEmail ?? "")
            take(&vrCaseNumber, old.vrCaseNumber ?? "", now.vrCaseNumber ?? "")
            take(&ipeGoal, old.ipeGoal ?? "", now.ipeGoal ?? "")
            take(&dob, old.dob ?? "", now.dob ?? "")
            take(&school, old.school ?? "", now.school ?? "")
            take(&ipeDate, old.ipeDate ?? "", now.ipeDate ?? "")
            take(&ipeAmendedOn, old.ipeAmendedOn ?? "", now.ipeAmendedOn ?? "")
            take(&clientType, old.clientType ?? "VR", now.clientType ?? "VR")
            take(&a11yScreenReader, old.a11yScreenReader ?? false, now.a11yScreenReader ?? false)
            take(&a11yFormat, old.a11yFormat ?? "", now.a11yFormat ?? "")
            take(&a11yPrimaryTech, old.a11yPrimaryTech ?? "", now.a11yPrimaryTech ?? "")
            take(&a11yContact, old.a11yContact ?? "", now.a11yContact ?? "")
            take(&a11yNotes, old.a11yNotes ?? "", now.a11yNotes ?? "")
            // 4.35.0: language, vision and the return date, the same way.
            let ex = fresh.extras
            let freshLang = ex.preferredLanguage == "es" ? "es" : "en"
            let freshVision = ex.visionStatus ?? ""
            let freshOnset = ex.visionOnsetAge.map(String.init) ?? ""
            let freshUntil = ex.onHoldUntil ?? ""
            take(&language, opened435[0], freshLang)
            take(&visionStatus, opened435[1], freshVision)
            take(&onsetText, opened435[2], freshOnset)
            if values435[3] == opened435[3] {
                if let day = APIDate.strictDay(freshUntil) { holdUntilSet = true; holdUntil = day } else { holdUntilSet = false }
            }
            opened435 = [freshLang, freshVision, freshOnset, freshUntil]
            storedHoldUntil = freshUntil
            baseExtras = ex
            // The texting agreement too: kept only when changed here.
            take(&smsConsent, textingBase?.agreed ?? false, fresh.texting?.agreed ?? false)
            take(&smsSource, textingBase?.source ?? "In person", fresh.texting?.source ?? "In person")
            textingBase = fresh.texting
            base = now
            conflict = false
            let message = "Reloaded. The other person's changes are now in the fields you had not changed; the fields you changed still show what you typed. Check them, then save."
            showFormError(message, in: &self.error)
        } catch {
            showFormError("Could not reload the client. \(error.localizedDescription) What you typed is still in the form.", in: &self.error)
        }
    }
}

// MARK: - Assessments

struct Assessment: Decodable, Identifiable {
    let id: Int
    let assessmentDate: String
    let primaryDisability: String?
    let primaryTech: String
    let hardwareDetails: String?
    let softwareVersion: String?
    let summary: String?
    let author: String?
    /// The report attached to it (4.37.0, S11), downloaded with download_assessment_attachment.
    let attachmentName: String?
    private enum CodingKeys: String, CodingKey { case id, assessmentDate, primaryDisability, primaryTech, hardwareDetails, softwareVersion, summary, author, attachmentName }
    // Tolerant decode so one null field doesn't hide the whole assessments section.
    init(from d: Decoder) throws {
        let c = try d.container(keyedBy: CodingKeys.self)
        id = try c.decode(Int.self, forKey: .id)
        assessmentDate = (try? c.decode(String.self, forKey: .assessmentDate)) ?? ""
        primaryDisability = try? c.decodeIfPresent(String.self, forKey: .primaryDisability)
        primaryTech = (try? c.decode(String.self, forKey: .primaryTech)) ?? ""
        hardwareDetails = try? c.decodeIfPresent(String.self, forKey: .hardwareDetails)
        softwareVersion = try? c.decodeIfPresent(String.self, forKey: .softwareVersion)
        summary = try? c.decodeIfPresent(String.self, forKey: .summary)
        author = try? c.decodeIfPresent(String.self, forKey: .author)
        attachmentName = try? c.decodeIfPresent(String.self, forKey: .attachmentName)
    }
}

struct AssessmentsResponse: Decodable {
    let assessments: [Assessment]
    /// The organisation's technology list (4.35.0), for the form; nil from an older server.
    var techTypes: [String]?
}

struct AssessmentsSection: View {
    @EnvironmentObject var api: API
    let clientId: Int
    /// Changed by the client screen when it refreshes, so this section reloads with it.
    var reloadToken = 0
    @State private var assessments: [Assessment] = []
    /// The technology list the server sent with the assessments (4.35.0).
    @State private var techChoices: [String]?
    @State private var loaded = false
    @State private var loadError: String?
    @State private var retrying = false
    /// The screen's one sheet (ScreenSheets): this section's three sheets open through it, never
    /// from a modifier on the Section, which every row would carry (round 1, IC-1).
    @Environment(\.screenSheets) private var sheets
    /// The result of the record-assessment sheet, said once the sheet has closed.
    @State private var sheetResult: String?
    /// Assessments whose summary is shown in full rather than as a preview.
    @State private var expanded: Set<Int> = []
    @Environment(\.dynamicTypeSize) private var typeSize
    /// 4.37.0: the evaluation report (S7) and the AI goal suggestions (S9) for one assessment,
    /// and its attachment being opened (S11).
    @State private var evalResult: String?
    @StateObject private var attachment = AssessmentAttachmentOpener()
    /// The assessment whose attachment was asked for: its button owns the preview.
    @State private var attachmentFor: Int?

    var body: some View {
        // No count and no "none recorded" until the list has actually arrived: a request that
        // is still running or failed must not read as "this client has no assessments".
        HeadedSection(loaded ? "Tech assessments (\(assessments.count))" : "Tech assessments") {
            if let loadError {
                ErrorBanner(message: "Could not load assessments. \(loadError)")
                // The same button stays (and keeps VoiceOver focus) while the retry runs.
                Button(retrying ? "Loading assessments…" : "Retry loading assessments") { Task { await load(retry: true) } }
                    .disabled(retrying)
            } else if !loaded {
                ProgressView("Loading assessments…")
            } else if assessments.isEmpty {
                Text("No assessments recorded.").foregroundStyle(Color.secondaryText)
            }
            if let attachmentError = attachment.error { ErrorBanner(message: attachmentError) }
            ScopedForEach("assessment", assessments) { a in
                assessmentRow(a)
                // 4.37.0: each assessment's buttons are rows of their own, after its one stop.
                assessmentButtons(a)
            }
            // 4.45.0: recorded only with the clients permission, as on the Android app.
            if api.can("clients") {
                Button { showAdd() } label: { Label("Record a tech assessment", systemImage: "plus") }
            }
        }
        .sectionLoad(id: reloadToken) { await load() }
    }

    /// "Record a tech assessment", as the screen's sheet; its result is said once it has closed.
    private func showAdd() {
        sheets?.open(onDismiss: {
            if let message = sheetResult { announceAfterDismiss(message) }
            sheetResult = nil
        }) {
            AddAssessmentSheet(clientId: clientId, techChoices: techChoices ?? techTypes) {
                sheetResult = "Assessment saved."
                Task { await load() }
            }
        }
    }

    /// The evaluation report of one assessment, as the screen's sheet.
    private func showEvaluation(_ a: Assessment) {
        sheets?.open(onDismiss: {
            if let evalResult { announceAfterDismiss(evalResult) }
            evalResult = nil
        }) {
            EvalReportView(assessmentId: a.id, assessmentDate: formatDate(a.assessmentDate)) { message in evalResult = message }
        }
    }

    /// The AI goal suggestions for one assessment, as the screen's sheet.
    private func showGoals(_ a: Assessment) {
        sheets?.open {
            GoalSuggestionsSheet(clientId: clientId, assessmentId: a.id, assessmentDate: formatDate(a.assessmentDate))
        }
    }

    /// The evaluation report, AI goal suggestions and attachment for one assessment (4.37.0,
    /// S7, S9, S11): visible buttons, each naming the assessment, outside the row's one stop.
    @ViewBuilder private func assessmentButtons(_ a: Assessment) -> some View {
        let date = formatDate(a.assessmentDate)
        if api.can("reports") && api.serverAtLeast(4, 37) {
            Button { showEvaluation(a) } label: { Label("Evaluation report for the assessment of \(date)", systemImage: "doc.richtext") }
        }
        if api.aiHas("draft") && api.serverAtLeast(4, 37) {
            Button { showGoals(a) } label: { Label("Suggest goals with AI for the assessment of \(date)", systemImage: "sparkles") }
        }
        if let name = a.attachmentName, !name.isEmpty {
            Button {
                attachmentFor = a.id
                attachment.open(a.id, name: name, api: api)
            } label: {
                Label(attachment.downloading == a.id ? "Downloading…" : "Download attachment: \(name)", systemImage: "paperclip")
            }
            .disabled(attachment.downloading != nil)
            // The preview belongs to the one button that asked for it (round 1, IC-1).
            .quickLookPreview(Binding(get: { attachmentFor == a.id ? attachment.previewURL : nil },
                                      set: { if $0 == nil && attachmentFor == a.id { attachment.previewURL = nil } }))
        }
    }

    @ViewBuilder private func assessmentRow(_ a: Assessment) -> some View {
                let heading = "\(formatDate(a.assessmentDate)) — \(a.primaryTech)"
                let open = expanded.contains(a.id)
                VStack(alignment: .leading, spacing: 3) {
                VStack(alignment: .leading, spacing: 3) {
                    Text(heading).font(.body.weight(.medium))
                    if let disability = a.primaryDisability, !disability.isEmpty {
                        Text(disability).font(.callout).foregroundStyle(Color.secondaryText)
                    }
                    if let hardware = a.hardwareDetails, !hardware.isEmpty {
                        Text("Hardware: \(hardware)").font(.callout)
                    }
                    if let software = a.softwareVersion, !software.isEmpty {
                        Text("Software: \(software)").font(.callout)
                    }
                    if let summary = a.summary, !summary.isEmpty {
                        // A preview that opens in full: at large text sizes 4 lines held a few words.
                        Text(summary).font(.callout).lineLimit(open ? nil : 4)
                    }
                }
                // One VoiceOver stop per assessment, with the whole summary (never cut short).
                .accessibilityElement(children: .ignore)
                .accessibilityLabel([heading, a.primaryDisability,
                                     a.hardwareDetails.map { "Hardware: \($0)" },
                                     a.softwareVersion.map { "Software: \($0)" },
                                     a.summary]
                    .compactMap { $0 }.filter { !$0.isEmpty && $0 != "Hardware: " && $0 != "Software: " }
                    .joined(separator: ", "))
                    // Outside the one stop above (round 1): inside it the button was not an
                    // element at all, so Switch Control, Voice Control and the keyboard could not
                    // reach what a tap could. Named with its assessment.
                    if let summary = a.summary, !summary.isEmpty,
                       mayTruncate(summary, lines: 4, accessibilitySize: typeSize.isAccessibilitySize) {
                        Button {
                            if open { expanded.remove(a.id) } else { expanded.insert(a.id) }
                        } label: {
                            Text(open ? "Show less" : "Show full summary")
                                .frame(minHeight: 44).contentShape(Rectangle())
                        }
                        .font(.callout).buttonStyle(.borderless)
                        .accessibilityLabel(open ? "Show less of the \(heading) summary" : "Show full summary: \(heading)")
                        .accessibilityInputLabels(open ? ["Show less", "Show less of the \(heading) summary"]
                                                       : ["Show full summary", "Show full summary: \(heading)"])
                    }
                }
                .padding(.vertical, 2)
    }

    private func load(retry: Bool = false) async {
        if retry {
            retrying = true
            announce("Loading assessments.")
        }
        defer { if retry { retrying = false } }
        do {
            let response: AssessmentsResponse = try await api.call("assessments", query: ["client_id": String(clientId)])
            assessments = response.assessments
            if let list = response.techTypes, !list.isEmpty { techChoices = list }
            loaded = true
            loadError = nil
            if retry { announce("Assessments loaded.") }
        } catch {
            // A load replaced by a newer one, or the screen closing, is not a failure to report.
            guard !Task.isCancelled else { return }
            let message = error.localizedDescription
            // The banner speaks when its text changes; the same failure again is said here.
            if retry && loadError == message { announce("Could not load assessments. \(message)") }
            loadError = message
        }
    }
}

struct AddAssessmentSheet: View {
    @EnvironmentObject var api: API
    /// Sent as idem_key (4.28.0), so a retry after a lost reply does not save it twice.
    @State private var idem = IdemKey()
    @Environment(\.dismiss) private var dismiss
    let clientId: Int
    /// The technology choices (the server's tech_types, else the list kept on the phone).
    var techChoices: [String] = techTypes
    let onSaved: () -> Void

    @State private var date = Date()
    @State private var disability = ""
    @State private var tech = ""
    @State private var hardware = ""
    @State private var software = ""
    @State private var summary = ""
    @State private var busy = false
    @State private var error: String?
    @State private var askingDiscard = false
    /// The date box's unreadable text, which Save refuses (4.43.0).
    @State private var typed = TypedEntries()
    /// 4.37.0 (S11): the organisation's assessment templates (nil until loaded or from an older
    /// server), the one chosen, and the one waiting for "Replace what you typed…?".
    @State private var templates: [AssessmentTemplate]?
    @State private var templateId = 0
    @State private var pendingTemplate: AssessmentTemplate?
    /// The report attached (S11): its name and bytes, read when chosen.
    @State private var attachmentName: String?
    @State private var attachmentData: Data?
    @State private var choosingAttachment = false

    private var hasChanges: Bool {
        !disability.isEmpty || (!tech.isEmpty && tech != techChoices.first) || !hardware.isEmpty || !software.isEmpty || !summary.isEmpty
            || attachmentData != nil
    }

    /// The four fields a template fills, as typed now (the technology counts as typed once it is
    /// changed from the list's first choice).
    private var typedTemplateFields: Bool {
        (!tech.isEmpty && tech != techChoices.first) || !hardware.isEmpty || !software.isEmpty || !summary.isEmpty
    }

    /// 2000 through today, as the website's form (it refuses a date in the future).
    private static var dateRange: ClosedRange<Date> {
        let start = Calendar.current.date(from: DateComponents(year: 2000, month: 1, day: 1)) ?? .distantPast
        return start...Date()
    }

    /// The form field each add_assessment `errors` key is about (4.35.0), in the form's order.
    static let errorFields: [(key: String, field: String)] = [
        ("assessment_date", "Assessment date"), ("primary_disability", "Primary disability / needs"),
        ("primary_tech", "Primary focus / tech recommended"), ("hardware_details", "Hardware details"),
        ("software_version", "Software & version"), ("summary", "Assessment summary"),
        ("attachment", "Report attachment"),
    ]

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "Record a tech assessment") {
                if let templates, !templates.isEmpty {
                    // client.php's "Start from a template" (4.37.0, S11).
                    Picker("Start from a template", selection: $templateId) {
                        Text("None").tag(0)
                        ForEach(templates) { Text($0.name).tag($0.id) }
                    }
                    .onValueChange(of: templateId) { id in
                        guard let chosen = templates.first(where: { $0.id == id }) else { return }
                        if typedTemplateFields { pendingTemplate = chosen } else { applyTemplate(chosen, replacing: true) }
                    }
                }
                TypedDateField("Assessment date", date: $date, entries: typed, required: true,
                               earliest: Self.dateRange.lowerBound, latest: Self.dateRange.upperBound)
                CaptionedField(label: "Primary disability / needs", text: $disability, errorName: "Primary disability / needs")
                // The website's labels (client.php's Record a tech assessment).
                HelpedPicker("Primary focus / tech recommended", errorName: "Primary focus / tech recommended", selection: $tech) {
                    // The current choice stays choosable if the list has changed since.
                    ForEach(techChoices.contains(tech) || tech.isEmpty ? techChoices : techChoices + [tech], id: \.self) { Text($0).tag($0) }
                }
                CaptionedField(label: "Hardware details", text: $hardware, errorName: "Hardware details")
                CaptionedField(label: "Software & version", text: $software, errorName: "Software & version")
                CaptionedField(label: "Assessment summary", text: $summary, lines: 4...10, errorName: "Assessment summary")
                Section {
                    Button { choosingAttachment = true } label: {
                        Label("Report attachment (optional; PDF, Word, text, or image, 15 MB max)", systemImage: "paperclip")
                    }
                    .errorField("Report attachment")
                    if let attachmentName {
                        Text("Attachment: \(attachmentName)")
                        Button("Remove attachment") {
                            self.attachmentName = nil; attachmentData = nil
                            announce("Attachment removed.")
                        }
                    }
                }
            }
            .fileImporter(isPresented: $choosingAttachment, allowedContentTypes: assessmentAttachmentTypes) { result in
                pickAttachment(result)
            }
            .confirmationDialog("Replace what you typed with the template \(pendingTemplate?.name ?? "")?",
                                isPresented: Binding(get: { pendingTemplate != nil }, set: { if !$0 { pendingTemplate = nil } }),
                                titleVisibility: .visible) {
                Button("Replace") { if let t = pendingTemplate { applyTemplate(t, replacing: true) }; pendingTemplate = nil }
                // "Keep mine" leaves the form exactly as it is.
                Button("Keep mine", role: .cancel) { pendingTemplate = nil }
            }
            .task {
                if templates == nil, let r: AssessmentTemplatesReply = try? await api.call("assessment_templates") { templates = r.templates }
            }
            .navigationTitle("Record a tech assessment")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { if hasChanges { askingDiscard = true } else { dismiss() } }
                        .disabled(busy)
                }
                ToolbarItem(placement: .confirmationAction) {
                    Button("Save") { Task { await save() } }.disabled(busy)
                }
            }
            .discardChangesGuard(hasChanges: hasChanges, busy: busy, question: "Discard this assessment?",
                                 asking: $askingDiscard) { dismiss() }
            .onAppear { if tech.isEmpty { tech = techChoices.first ?? "Other" } }
        }
    }

    /// Fills the template's four fields: every one when replacing (an empty template field keeps
    /// what is there), otherwise only the empty ones.
    private func applyTemplate(_ t: AssessmentTemplate, replacing: Bool) {
        let filled = assessmentTemplateFill(current: [tech, hardware, software, summary], template: t, replacing: replacing,
                                            techUntouched: tech.isEmpty || tech == techChoices.first)
        tech = filled[0]; hardware = filled[1]; software = filled[2]; summary = filled[3]
        announce("Filled in from the template \(t.name).")
    }

    /// client.php's attachment checks that can be made here: the type and the 15 MB limit.
    private func pickAttachment(_ result: Result<URL, Error>) {
        guard case .success(let url) = result else { return }
        let scoped = url.startAccessingSecurityScopedResource()
        defer { if scoped { url.stopAccessingSecurityScopedResource() } }
        let name = url.lastPathComponent
        if let problem = assessmentAttachmentProblem(name: name, size: (try? url.resourceValues(forKeys: [.fileSizeKey]).fileSize) ?? 0) {
            showFormError(problem, in: &error, field: "Report attachment"); return
        }
        guard let data = try? Data(contentsOf: url) else {
            showFormError("The attachment could not be saved. Choose it again and resend the form.", in: &error, field: "Report attachment"); return
        }
        // The size again from the bytes read (a file provider may not report one).
        if let problem = assessmentAttachmentProblem(name: name, size: data.count) {
            showFormError(problem, in: &error, field: "Report attachment"); return
        }
        attachmentName = name; attachmentData = data
        announce("Attachment chosen: \(name).")
    }

    private func save() async {
        if typed.refuses(&error) { return }
        busy = true; error = nil
        do {
            var body: [String: Any] = [
                "client_id": clientId, "assessment_date": APIDate.day(date),
                "primary_disability": disability, "primary_tech": tech,
                "hardware_details": hardware, "software_version": software, "summary": summary,
            ]
            if let attachmentName, let attachmentData {
                body["attachment"] = ["name": attachmentName, "data": attachmentData.base64EncodedString()]
            }
            body["idem_key"] = idem.key(for: body)
            // 4.35.0: the website's checks, each refusal tied to its field (errors).
            var refusedFields: [String: String] = [:]
            do {
                let _: OKResponse = try await api.call("add_assessment", body: body, refusal: { reply in
                    refusedFields = (reply["errors"] as? [String: String]) ?? [:]
                })
            } catch APIError.server(let message) where !refusedFields.isEmpty {
                idem.failed(APIError.server(message))
                let first = Self.errorFields.first { refusedFields[$0.key] != nil }
                showFormError(first.flatMap { refusedFields[$0.key] } ?? message, in: &self.error, field: first?.field)
                busy = false
                return
            }
            idem.answered()
            // "Assessment saved." is said by the section once this sheet has closed.
            onSaved()
            dismiss()
        } catch APIError.network {
            // The request may have arrived: it isn't known whether the assessment was saved, and
            // saving it again would record it twice.
            showFormError("The connection dropped before the server answered, so it isn't known whether this assessment was saved. Check the client's assessments for \(date.formatted(date: .abbreviated, time: .omitted)) before saving it again.", in: &self.error)
            busy = false
        } catch {
            idem.failed(error)
            showFormError(error.localizedDescription, in: &self.error)
            busy = false
        }
    }
}

// MARK: - Form accessibility shared by the client, note, track, schedule, homework and upload sheets

/// A text field whose name stays visible above it: in a Form the title is only a placeholder,
/// which disappears once the field holds text (always, in an edit form). The field carries the
/// same name for VoiceOver and Voice Control, so the caption is hidden from them.
struct CaptionedField: View {
    let label: String
    @Binding var text: String
    /// Shown in the empty field; the label when nil.
    var prompt: String? = nil
    var lines: ClosedRange<Int>? = nil
    /// Set on the field itself, so it never depends on a modifier reaching inside this view.
    var keyboard: UIKeyboardType = .default
    /// Help text (4.29.0): shown under the field and spoken as the field's hint, so it is part
    /// of the field and never a VoiceOver stop of its own.
    var hint: String? = nil
    /// Spoken as the field's hint only, for help shown elsewhere on the form.
    var spokenHint: String? = nil
    /// The name errors about this field start with ("Full name: …"), when the form ties its
    /// errors to fields (errorField): the error is then shown under the field and said with it.
    var errorName: String? = nil

    var body: some View {
        VStack(alignment: .leading, spacing: 4) {
            Text(label).font(.caption.weight(.semibold)).foregroundStyle(Color.secondaryText)
                .accessibilityHidden(true)
            if let lines {
                ParagraphField(label, text: $text, prompt: prompt ?? label, lines: lines, caption: false)
                    .keyboardType(keyboard)
                    .accessibilityLabel(label)
                    .helpInLabel(hint ?? spokenHint ?? "", label: label)
                    .modifier(OptionalErrorField(name: errorName))
            } else {
                TextField(macCaptionedTitle(label), text: $text, prompt: Text(prompt ?? label))
                    .macCaptioned()
                    .keyboardType(keyboard)
                    // The field's name for VoiceOver and Voice Control, filled or empty (the
                    // 4.26.0 audit found these fields with no label of their own).
                    .accessibilityLabel(label)
                    .helpInLabel(hint ?? spokenHint ?? "", label: label)
                    .modifier(OptionalErrorField(name: errorName))
            }
            if let hint {
                Text(hint).font(.caption).foregroundStyle(Color.secondaryText)
                    .accessibilityHidden(true)
            }
        }
        // The row's id, so the form can scroll to the field (the marker inside is not the row).
        .modifier(RowID(id: errorName.map { FormFieldID(name: $0.lowercased()) }))
    }
}

/// errorField for a name that may be nil, with the row id left to the caller.
struct OptionalErrorField: ViewModifier {
    let name: String?
    func body(content: Content) -> some View {
        if let name { content.modifier(ErrorFieldMarker(name: name, setsID: false)) } else { content }
    }
}

private enum FormErrorRow: Hashable { case banner }

/// The row id of a field marked with `errorField`, so a form can scroll to it.
struct FormFieldID: Hashable { let name: String }

/// The field an error message is about: messages name it first, as "State: choose the state…".
/// Nil for a message that does not start with a short field name.
func errorFieldName(_ message: String) -> String? {
    guard let colon = message.range(of: ": ") else { return nil }
    let name = message[..<colon.lowerBound]
    guard !name.isEmpty, name.count <= 40, !name.contains("."), !name.contains("\n") else { return nil }
    return String(name)
}

/// The error a form shows, and the field it is about, for the fields marked with `errorField`.
struct FormErrorTarget: Equatable {
    var message: String?
    var field: String?
    var token = 0
    /// Set once the banner would have been focused: the field then takes VoiceOver instead.
    var focus = false
}

/// Which error (FormErrorTarget.token) a drawn field has said is its own.
final class FormErrorClaim { var token = 0 }

private struct FormErrorTargetKey: EnvironmentKey { static let defaultValue = FormErrorTarget() }
private struct FormErrorClaimKey: EnvironmentKey { static let defaultValue: FormErrorClaim? = nil }

extension EnvironmentValues {
    var formErrorTarget: FormErrorTarget {
        get { self[FormErrorTargetKey.self] }
        set { self[FormErrorTargetKey.self] = newValue }
    }
    var formErrorClaim: FormErrorClaim? {
        get { self[FormErrorClaimKey.self] }
        set { self[FormErrorClaimKey.self] = newValue }
    }
}

/// Ties a form's error to the field it is about (4.30.0): when the form's error names this field
/// ("Full name: enter…"), the field shows the error under it in words ("Error: …"), the error
/// is part of the field's spoken label, and VoiceOver is moved onto the field instead of the
/// banner, so the message is read once, with the field to correct.
struct ErrorFieldMarker: ViewModifier {
    let name: String
    /// False where the field is inside a row that carries the id itself (CaptionedField).
    var setsID = true
    /// The field's whole spoken name (with its help, if any). Given, the name said with the
    /// error is set once from it on every system: a typed box's format is kept (4.43.0, DL6),
    /// and a switch does not say its name twice (round 1, MR1). A switch always gives it.
    var spokenLabel: String? = nil
    /// A picker whose title says the error itself on the iPhone (PickerTitle): adding the error
    /// to the picker's label from outside made VoiceOver read its name and choice twice
    /// (round 1, WI1). The error is still shown under the picker and VoiceOver still goes to it.
    var titleSaysError = false
    @Environment(\.formErrorTarget) private var target
    @Environment(\.formErrorClaim) private var claim
    @AccessibilityFocusState private var focused: Bool

    private var message: String? {
        guard let field = target.field, field.caseInsensitiveCompare(name) == .orderedSame,
              let message = target.message else { return nil }
        return message
    }

    /// The message without the field's name, which the field's label already says.
    private func detail(_ message: String) -> String { ErrorFieldMarker.detail(message) }

    static func detail(_ message: String) -> String {
        guard let colon = message.range(of: ": ") else { return message }
        let rest = message[colon.upperBound...]
        return rest.prefix(1).uppercased() + rest.dropFirst()
    }

    /// "Error: …" for the field called `name` when the form's error is about it; nil otherwise.
    static func error(in target: FormErrorTarget, for name: String?) -> String? {
        guard let name, let field = target.field, field.caseInsensitiveCompare(name) == .orderedSame,
              let message = target.message else { return nil }
        return "Error: " + detail(message)
    }

    func body(content: Content) -> some View {
        Group {
            if let message {
                VStack(alignment: .leading, spacing: 4) {
                    labelled(content, error: "Error: " + detail(message))
                        .accessibilityFocused($focused)
                    Text("Error: " + detail(message))
                        .font(.caption.weight(.semibold))
                        .foregroundStyle(Color.alertRed)
                        .fixedSize(horizontal: false, vertical: true)
                        .accessibilityHidden(true)      // said with the field
                }
                .onAppear { claim?.token = target.token }
                .onValueChange(of: target.token) { token in claim?.token = token }
                .onValueChange(of: target.focus) { now in if now { focused = true } }
            } else {
                content
            }
        }
        .modifier(RowID(id: setsID ? FormFieldID(name: name.lowercased()) : nil))
    }

    @ViewBuilder private func labelled(_ content: Content, error: String) -> some View {
        if titleSaysError && !Platform.isMac {
            content
        } else if let spokenLabel {
            // The whole name set once (a switch on the Mac kept the label it had already built
            // when the error was added to it, so it said its name twice: round 1, MR1).
            content.accessibilityLabel(SpokenLabel.of(spokenLabel, error: error))
        } else if #available(iOS 18.0, macOS 15.0, *) {
            content.accessibilityLabel { label in
                label
                Text(error)
            }
        } else {
            content.accessibilityLabel(SpokenLabel.of(name, error: error))
        }
    }
}

/// The row id `errorField` scrolls to, for a field inside the row (OptionalErrorField); none for nil.
struct RowID: ViewModifier {
    let id: FormFieldID?
    func body(content: Content) -> some View {
        if let id { content.id(id) } else { content }
    }
}

extension View {
    /// Marks a form field as the one errors starting "<name>: " are about (see ErrorFieldMarker).
    /// `setsID` false: the row around it carries `.id(FormFieldID(name:))` (a Section, say).
    func errorField(_ name: String, setsID: Bool = true, spokenLabel: String? = nil) -> some View {
        modifier(ErrorFieldMarker(name: name, setsID: setsID, spokenLabel: spokenLabel))
    }
}

/// A Form whose first row is its error banner. A Form is a lazy list: a banner inserted above
/// rows the person has scrolled past is never drawn, so it was never heard (a failed Save just
/// went quiet). When an error arrives this scrolls the banner into view, where it is shown, and
/// moves VoiceOver onto it. An error about a field marked with `errorField` is shown under that
/// field too, and VoiceOver goes to the field instead (4.30.0): the message is read once, there.
struct ErrorFocusForm<Content: View>: View {
    /// Whether the form is shown inside a NavigationStack (a sheet's own, or the screen it is
    /// pushed on): its pickers may then open their choices on a screen of their own at the
    /// accessibility text sizes (ReadablePickers). Every form says, so a new one cannot get a
    /// picker that opens nothing.
    let inNavigationStack: Bool
    let error: String?
    /// 4.44.0: the sheet's name (its navigationTitle's words), drawn at the top of the form as a
    /// heading on the Mac, where a sheet has no title bar (MacSheetTitle).
    /// 4.45.0 (IP17): on the iPhone it is drawn there too at the accessibility text sizes, where
    /// the navigation bar's title stays small and a long one ends in "…". For the eye only:
    /// VoiceOver reads the bar's whole title, so this is not a second stop.
    var title: String? = nil
    @ViewBuilder let content: Content
    @AccessibilityFocusState private var bannerFocused: Bool
    @Environment(\.dynamicTypeSize) private var typeSize

    var body: some View {
        ScrollViewReader { proxy in
            Form {
                #if os(macOS)
                if let title { Section { MacSheetTitle(title) } }
                #else
                if let title, typeSize.isAccessibilitySize {
                    Section {
                        Text(title).font(.title3.bold())
                            .fixedSize(horizontal: false, vertical: true)
                            .accessibilityHidden(true)
                    }
                }
                #endif
                if let error {
                    ErrorBanner(message: error)
                        .id(FormErrorRow.banner)
                        .accessibilityFocused($bannerFocused)
                }
                content
            }
            .macScrollingForm()
            .modifier(ReadablePickers(inNavigationStack: inNavigationStack))
            .modifier(ErrorFocusing(error: error, proxy: proxy, bannerID: FormErrorRow.banner, bannerFocused: $bannerFocused))
        }
    }
}

/// The title of a text field that sits under its own caption (`macCaptioned`): none on the Mac,
/// where a hidden title would still be read, so the field's name was said twice; the field's
/// accessibilityLabel names it. The label itself on the iPhone, as before.
func macCaptionedTitle(_ label: String) -> String { Platform.isMac ? "" : label }

extension View {
    /// 4.45.0 (MC3): a Form that scrolls on the Mac. With no style a Mac Form is the "columns"
    /// style, which never scrolls: a form taller than its sheet (New client was 949 points on a
    /// 982-point screen) or its window ran off the edge, where the pointer, a magnifier and the
    /// keyboard's focus could not follow, and "scroll to the error" did nothing. The grouped
    /// style scrolls. As a scrolling form has no height of its own, a sheet is given a size
    /// that fits the screen. Nothing on the iPhone.
    /// A text field under its own caption (CaptionedField and the like) on the Mac (4.45.0): the
    /// scrolling form would draw the field's name again beside it and its text at the far
    /// side, in no visible box. The name is shown once (the caption), the field has a border
    /// and its text starts at the left. Nothing on the iPhone.
    @ViewBuilder func macCaptioned() -> some View {
        #if os(macOS)
        labelsHidden().textFieldStyle(.roundedBorder).multilineTextAlignment(.leading)
        #else
        self
        #endif
    }

    @ViewBuilder func macScrollingForm() -> some View {
        #if os(macOS)
        modifier(MacScrollingForm())
        #else
        self
        #endif
    }
}

#if os(macOS)
private struct MacScrollingForm: ViewModifier {
    func body(content: Content) -> some View {
        let form = content.formStyle(.grouped)
            .frame(minWidth: 520, idealWidth: 580, minHeight: 280, idealHeight: MacFormSize.idealHeight)
        // Newer macOS draws a scrolling sheet's navigation title in a bar above it; the form's
        // own heading (MacSheetTitle) already names the sheet, on every macOS, so not twice.
        if #available(macOS 15.0, *) { form.toolbar(removing: .title) } else { form }
    }
}

enum MacFormSize {
    /// A form sheet's height: room for most forms without scrolling, never taller than the
    /// screen it is on (less the menu bar, the Dock and the window's own title bar).
    @MainActor static var idealHeight: CGFloat {
        let room = (NSApp.mainWindow?.screen ?? NSScreen.main)?.visibleFrame.height ?? 800
        return max(320, min(680, room - 140))
    }
}
#endif

/// What ErrorFocusForm does when an error arrives, for any scrolling screen whose error banner
/// has the id `bannerID` and the focus `bannerFocused`: the banner (or the field marked with
/// `errorField` that the error is about) is scrolled into view and VoiceOver is put on it, which
/// reads the message once.
struct ErrorFocusing<ID: Hashable>: ViewModifier {
    let error: String?
    let proxy: ScrollViewProxy
    let bannerID: ID
    var bannerFocused: AccessibilityFocusState<Bool>.Binding
    @State private var target = FormErrorTarget()
    @State private var claim = FormErrorClaim()

    func body(content: Content) -> some View {
        content
            .environment(\.formErrorTarget, target)
            .environment(\.formErrorClaim, claim)
            .onValueChange(of: error) { message in
                guard let message else { target = FormErrorTarget(token: target.token); return }
                // VoiceOver is put on the banner or the field below, which reads the message.
                claimFormErrorFocus(message)
                let field = formErrorField(for: message) ?? errorFieldName(message)
                target = FormErrorTarget(message: message, field: field, token: target.token + 1)
                let token = target.token
                let animation: Animation? = A11y.isReduceMotionEnabled ? nil : .default
                // After this update's layout, so the banner row exists to scroll to. Scrolling to
                // the field draws it, and a drawn field that the error is about claims it.
                DispatchQueue.main.async {
                    withAnimation(animation) {
                        if let field { proxy.scrollTo(FormFieldID(name: field.lowercased()), anchor: .center) }
                        else { proxy.scrollTo(bannerID, anchor: .top) }
                    }
                }
                Task { @MainActor in
                    try? await Task.sleep(nanoseconds: 400_000_000)
                    guard target.token == token else { return }
                    if field != nil, claim.token == token {
                        target.focus = true
                        return
                    }
                    if field != nil {
                        // No field here is marked with that name: the banner, as before.
                        withAnimation(animation) { proxy.scrollTo(bannerID, anchor: .top) }
                        try? await Task.sleep(nanoseconds: 300_000_000)
                    }
                    bannerFocused.wrappedValue = true
                }
            }
    }
}

extension View {
    /// Swipe-down and the VoiceOver escape gesture (two-finger scrub) ask before throwing away
    /// what was typed, and nothing closes the sheet while a save is running (its result, or its
    /// error, would land on a sheet that is gone). The sheet's Cancel sets `asking` the same way.
    func discardChangesGuard(hasChanges: Bool, busy: Bool, question: String,
                             asking: Binding<Bool>, discard: @escaping () -> Void) -> some View {
        self
            .interactiveDismissDisabled(busy || hasChanges)
            .accessibilityAction(.escape) {
                if busy { announce("Still saving. Wait for it to finish.") }
                else if hasChanges { asking.wrappedValue = true }
                else { discard() }
            }
            .discardQuestion(question, asking: asking, discard: "Discard", onDiscard: discard)
    }

    /// A form's or a screen's own question about what was typed and not saved: `discard`, `keep`
    /// and, on some screens, `save`. The iPhone: the dialog each form had (the same words and
    /// buttons). The Mac (round 2, WM2-2): the app's one alert for such questions
    /// (MacUnsaved.askOwn), so every one has the same keys: Return and Escape keep editing,
    /// Command-D discards, Command-S saves where that is offered, and the alert's own sentence
    /// says so. Before, each was a SwiftUI dialog in which Discard had no key, so without
    /// VoiceOver or "Keyboard navigation" a form could not be left from the keyboard once
    /// something was typed in it.
    func discardQuestion(_ title: String, asking: Binding<Bool>, message: String? = nil, save: String? = nil,
                         discard: String, keep: String = "Keep editing",
                         onSave: @escaping () -> Void = {}, onDiscard: @escaping () -> Void) -> some View {
        modifier(DiscardQuestion(title: title, message: message, save: save, discard: discard, keep: keep,
                                 asking: asking, onSave: onSave, onDiscard: onDiscard))
    }
}

private struct DiscardQuestion: ViewModifier {
    let title: String
    let message: String?
    let save: String?
    let discard: String
    let keep: String
    @Binding var asking: Bool
    let onSave: () -> Void
    let onDiscard: () -> Void
    #if os(macOS)
    /// No window to put the alert on (never, once the app's window is up): the dialog below.
    @State private var fallback = false
    #endif

    @ViewBuilder func body(content: Content) -> some View {
        #if os(macOS)
        content
            .onValueChange(of: asking) { now in
                guard now else { return }
                let asked = MacUnsaved.shared.askOwn(title, lead: message ?? "", keep: keep, save: save, discard: discard) { answer in
                    // The answer first, then the question is over: a screen may still read what
                    // it was asked about while it answers.
                    switch answer {
                    case .keep: break
                    case .save: onSave()
                    case .discard: onDiscard()
                    }
                    asking = false
                }
                if !asked { fallback = true }
            }
            .confirmationDialog(title, isPresented: $fallback, titleVisibility: .visible) {
                if let save { Button(save) { onSave(); asking = false }.keyboardShortcut("s", modifiers: .command) }
                Button(discard, role: .destructive) { onDiscard(); asking = false }.keyboardShortcut("d", modifiers: .command)
                Button(keep, role: .cancel) { asking = false }
            } message: {
                Text(MacUnsaved.fallbackDetail(message ?? "", save: save != nil))
            }
        #else
        if let message {
            content.confirmationDialog(title, isPresented: $asking, titleVisibility: .visible) { buttons } message: { Text(message) }
        } else {
            content.confirmationDialog(title, isPresented: $asking, titleVisibility: .visible) { buttons }
        }
        #endif
    }

    #if !os(macOS)
    @ViewBuilder private var buttons: some View {
        if let save { Button(save, action: onSave) }
        Button(discard, role: .destructive, action: onDiscard)
        Button(keep, role: .cancel) {}
    }
    #endif
}

/// One of the organisation's own fields (4.25.0), drawn by its type. "" is not answered.
struct CustomFieldEditor: View {
    let field: CustomFieldEdit
    @Binding var value: String
    /// The form's date boxes (4.43.0): a date field's unreadable text stops Save.
    let entries: TypedEntries

    private var label: String { field.required ? "\(field.label) (required)" : field.label }
    private var hint: String? { field.hint.isEmpty ? nil : field.hint }

    var body: some View {
        switch field.type {
        case "textarea":
            captioned { ParagraphField(label, text: $value, prompt: field.label, lines: 2...6, caption: false) }
        case "number":
            captioned { TextField(macCaptionedTitle(label), text: $value, prompt: Text(field.label)).keyboardType(.decimalPad).accessibilityLabel(label) }
        case "date":
            // One typed box (4.43.0); empty is not answered. A required one left empty: the
            // form's error is shown and said here.
            TypedDateField(field.label, day: $value, entries: entries, required: field.required, allowsEmpty: true,
                           id: "custom-\(field.id)", hint: hint)
        case "choice", "yesno":
            // The hint and the field's error are said once, with the picker's name (WI1).
            // Round 2 (WI2-4): the organisation's hint is also shown under the menu, as under
            // the other kinds of field; hidden from VoiceOver, which heard it with the name.
            VStack(alignment: .leading, spacing: 4) {
                HelpedPicker(label, help: hint ?? "", errorName: field.label, setsID: false, selection: $value) {
                    Text("Not answered").tag("")
                    // A stored answer since removed from the list stays choosable.
                    ForEach(field.options.contains(value) || value.isEmpty ? field.options : field.options + [value], id: \.self) { Text($0).tag($0) }
                }
                if let hint {
                    Text(hint).font(.caption).foregroundStyle(Color.secondaryText)
                        .fixedSize(horizontal: false, vertical: true)
                        .accessibilityHidden(true)
                }
            }
            // The row's id, as the picker alone carried it (the marker inside is not the row).
            .id(FormFieldID(name: field.label.lowercased()))
        default:
            captioned { TextField(macCaptionedTitle(label), text: $value, prompt: Text(field.label)).accessibilityLabel(label) }
        }
    }

    /// The name stays visible above the field (as CaptionedField); the hint is read with the
    /// field, not as a stop of its own.
    private func captioned<F: View>(@ViewBuilder _ field: () -> F) -> some View {
        VStack(alignment: .leading, spacing: 4) {
            Text(label).font(.caption.weight(.semibold)).foregroundStyle(Color.secondaryText)
                .accessibilityHidden(true)
            field().macCaptioned().helpInLabel(hint ?? "", label: label)
                .errorField(self.field.label, setsID: false)
            if let hint {
                Text(hint).font(.caption).foregroundStyle(Color.secondaryText).accessibilityHidden(true)
            }
        }
        .id(FormFieldID(name: self.field.label.lowercased()))
    }
}

// MARK: - 4.37.0 assessment templates, attachments and AI goal suggestions (S9, S11)

/// One of the organisation's assessment templates (assessment_templates).
struct AssessmentTemplate: Decodable, Identifiable {
    let id: Int
    let name: String
    let primaryTech: String?
    let hardwareDetails: String?
    let softwareVersion: String?
    let summary: String?
}
struct AssessmentTemplatesReply: Decodable { let templates: [AssessmentTemplate] }

/// The template's four fields applied to [technology, hardware, software, summary]: replacing
/// sets every field the template has; otherwise only empty fields are filled.
func assessmentTemplateFill(current: [String], template t: AssessmentTemplate, replacing: Bool, techUntouched: Bool) -> [String] {
    let offered = [t.primaryTech ?? "", t.hardwareDetails ?? "", t.softwareVersion ?? "", t.summary ?? ""]
    return (0..<4).map { i in
        let now = i < current.count ? current[i] : ""
        let from = offered[i]
        guard !from.isEmpty else { return now }
        let empty = i == 0 ? techUntouched : now.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
        return replacing || empty ? from : now
    }
}

/// The attachment types client.php accepts: PDF, Word, text, RTF and PNG or JPEG images.
let assessmentAttachmentExtensions: Set<String> = ["pdf", "doc", "docx", "txt", "rtf", "png", "jpg", "jpeg"]
var assessmentAttachmentTypes: [UTType] {
    [.pdf, .plainText, .rtf, .png, .jpeg]
        + [UTType(filenameExtension: "doc"), UTType(filenameExtension: "docx")].compactMap { $0 }
}

/// client.php's refusal for an attachment's type or size, or nil when it may be sent.
func assessmentAttachmentProblem(name: String, size: Int) -> String? {
    let ext = (name as NSString).pathExtension.lowercased()
    if !assessmentAttachmentExtensions.contains(ext) { return "Attachment type not allowed. Use PDF, Word, text, or image files." }
    if size > 15 * 1024 * 1024 { return "Attachment is too large (15 MB maximum)." }
    if name.count > 190 { return "The attachment's file name is too long (190 characters maximum). Rename the file and choose it again." }
    return nil
}

/// download_assessment_attachment's reply (4.37.0, S11).
struct AssessmentAttachmentReply: Decodable { let name: String?; let mime: String?; let data: String }

/// Downloads an assessment's attachment and opens it in Quick Look (from where it can be shared).
@MainActor
final class AssessmentAttachmentOpener: ObservableObject {
    @Published var previewURL: URL? { didSet { if previewURL == nil, let old = oldValue { try? FileManager.default.removeItem(at: old.deletingLastPathComponent()) } } }
    @Published private(set) var downloading: Int?
    @Published var error: String?

    func open(_ assessmentId: Int, name: String, api: API) {
        guard downloading == nil else { return }
        downloading = assessmentId; error = nil
        announce("Downloading \(name).")
        Task {
            defer { downloading = nil }
            do {
                let r: AssessmentAttachmentReply = try await api.call("download_assessment_attachment", query: ["id": String(assessmentId)])
                guard let data = Data(base64Encoded: r.data), let url = shareableFile(data: data, named: r.name ?? name) else {
                    showFormError("Could not open the attachment \(name).", in: &error); return
                }
                previewURL = url
            } catch {
                showFormError("Could not download \(name). \(error.localizedDescription)", in: &self.error)
            }
        }
    }
}

/// The AI goal suggestions for one assessment (4.37.0, S9), as client.php's card: drafted when
/// the sheet opens, read, and copied into a track's goal form by the person.
struct GoalSuggestionsSheet: View {
    @EnvironmentObject var api: API
    @Environment(\.dismiss) private var dismiss
    let clientId: Int
    let assessmentId: Int
    let assessmentDate: String
    @State private var text: String?
    @State private var incomplete = false
    /// 4.49.0: the server's warning about the draft's wording, read with the result.
    @State private var warning: String?
    @State private var busy = false
    @State private var error: String?
    @State private var reveal = false

    var body: some View {
        RoutedStack {
            ErrorFocusForm(inNavigationStack: true, error: error, title: "AI goal suggestions (draft)") {
                Text("Copy any of these into a training track's goal form and edit as needed.")
                if busy { ProgressView("Drafting…") }
                if let text {
                    AIResultCard(text: text, caption: "AI goal suggestions (draft)",
                                 notice: CaseworkNotes.notice(incomplete ? aiDraftIncomplete : nil, warning: warning), reveal: $reveal)
                    Button {
                        api.copyProtected(text)
                        announce("Suggestions copied.")
                    } label: { Label("Copy suggestions", systemImage: "doc.on.doc") }
                }
                if !busy && text == nil && error != nil {
                    Button("Suggest goals again") { Task { await draft() } }
                }
            }
            .navigationTitle("AI goal suggestions (draft)")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .cancellationAction) { Button("Close") { dismiss() } } }
            .task { if text == nil { await draft() } }
        }
    }

    private func draft() async {
        busy = true; error = nil
        announce("Drafting…")
        defer { busy = false }
        do {
            let r: AIDraftResponse = try await api.call("ai_draft", body: ["type": "goals", "assessment_id": assessmentId, "client_id": clientId])
            incomplete = r.truncated == true
            warning = r.warning
            text = r.text
            revealAIResult(&reveal)
        } catch {
            showFormError(error.localizedDescription, in: &self.error)
        }
    }
}
