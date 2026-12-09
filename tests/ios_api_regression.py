"""Run the production API queue logic on macOS with isolated storage/network adapters."""
from pathlib import Path
import re
import subprocess
import tempfile

root = Path(__file__).resolve().parents[1]

# Static checks on public/api.php for rules the app relies on (no database needed).
api_php = (root / 'public/api.php').read_text()


def api_case(name):
    """Source of one `case 'name':` block of api.php's action switch."""
    start = api_php.index("\n    case '%s':" % name)
    following = re.search(r"\n    (?:case '|default:)", api_php[start + 1:])
    return api_php[start:start + 1 + following.start()] if following else api_php[start:]


def static_check(ok, label):
    if not ok:
        raise SystemExit('FAIL: ' + label)
    print('PASS: ' + label)


no_rate = re.compile(r"hourly_rate.*?<= 0\)\s*\{?\s*fail\('This track has no hourly rate\.[^']*', 422\)", re.S)
choices = api_case('client_choices')
static_check(re.search(r"\$choicesRefOnly = !can\('clients'\) && !can\('schedule'\) && !can\('equipment'\) && !can\('procurement'\)", choices)
             and re.search(r"if \(\$choicesRefOnly\) \{.*?r\.status = 'Converted'", choices, re.S),
             'client_choices gives a referrals-only account only clients converted from referrals')
static_check(re.search(r"if \(\$cid <= 0\) fail\([^;]*, 422\);\s*api_require_client\(\$cid, \$userId\)", api_case('ai_generate_note')),
             'ai_generate_note refuses a missing client_id (needed to redact that client) with a 422')
static_check(no_rate.search(api_case('log_hours')), 'log_hours refuses a track with no hourly rate with a 422')
static_check(no_rate.search(api_case('complete_session')), 'complete_session refuses a track with no hourly rate with a 422')
too_big = re.search(r"\(int\)\(\$_SERVER\['CONTENT_LENGTH'\] \?\? 0\) > \$postMax\) \{\s*fail\([^;]*, 413\)", api_php)
static_check(too_big and too_big.start() < api_php.index("file_get_contents('php://input')"),
             'api.php answers 413 when the request is larger than post_max_size, before reading it')
draft = api_case('ai_draft')
static_check("'truncated' => !empty($res['truncated'])" in draft and not re.search(r",\s*900\s*,", draft),
             'ai_draft reports a truncated draft and sizes its output budget instead of a fixed 900 tokens')
log_hours = api_case('log_hours')
static_check('$sigPath ? ($signedNameIn' not in log_hours,
             'log_hours keeps a typed signed name even when no signature is drawn')
# 4.35.0: the check moved into inc/work_logs.php's visit_choice_problem(), shared with complete_session.
work_logs_php = (root / 'public/inc/work_logs.php').read_text()
static_check(re.search(r"fail\('RSA category this visit: .*?is not offered on this track\..*?, 422\)", log_hours, re.S)
             or (re.search(r"visit_choice_problem\([^;]*\)\)\s*fail_field\(\$visitProblem\[0\], \$visitProblem\[1\]\)", log_hours)
                 and re.search(r"\['rsa_category', 'RSA category this visit: .*?is not offered on this track\.", work_logs_php, re.S)),
             'log_hours refuses an RSA category the track does not offer with a 422, naming the field')
static_check("fail('Not found.', 404)" not in api_php,
             'api.php never answers a bare "Not found." 404 (the message names what was not found)')
static_check('### ' not in api_case('ai_kb'),
             'ai_kb sends article context without markdown headings')

# 4.30.0 accessibility rules for the iPhone app's SwiftUI (static, no simulator needed).
swift_sources = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}


def modifier_chain(lines, i):
    """The line at i and the modifier (or comment) lines that follow it."""
    chain = [lines[i]]
    for line in lines[i + 1:i + 14]:
        stripped = line.strip()
        if stripped.startswith('.') or stripped.startswith('//'):
            chain.append(line)
        else:
            break
    return chain


missing_on_brand = []
for name, text in swift_sources.items():
    lines = text.split('\n')
    for i, line in enumerate(lines):
        if '.buttonStyle(.borderedProminent)' in line and not any('.onBrandLabel()' in c for c in modifier_chain(lines, i)):
            missing_on_brand.append('%s:%d' % (name, i + 1))
static_check(not missing_on_brand,
             'every .borderedProminent button sets .onBrandLabel() (dark text on the dark appearance\'s light-blue fill)'
             + ('' if not missing_on_brand else ': missing at ' + ', '.join(missing_on_brand)))
helpers = swift_sources['AccessibilityHelpers.swift']
adjustable = helpers[helpers.index('func voiceOverAdjustable'):helpers.index('enum VoiceOverRows')]
static_check('accessibilityElement(children: VoiceOverRows.children)' in adjustable and 'accessibilityHint' not in adjustable,
             'a stepper is one adjustable element only while VoiceOver runs (Voice Control keeps + and -), with no hint repeating "adjustable"')
static_check(not any(re.search(r'withAnimation \{ proxy\.scrollTo\((errorRow|[A-Za-z.]*[Ee]rror)', t) for t in swift_sources.values()),
             'scrolling to an error honours Reduce Motion')
static_check(not any('Swipe up or down for actions.' in t for t in swift_sources.values()),
             'no row hint repeats the "Actions available" VoiceOver already says')
static_check(not any('.pickerStyle(.segmented)' in t for n, t in swift_sources.items() if n != 'AccessibilityHelpers.swift'),
             'segmented pickers become menus at the accessibility text sizes (SegmentedUnlessLargeText)')
app_swift = swift_sources['CaseManagementApp.swift']
show_error = app_swift[app_swift.index('@MainActor func showFormError(_ message: String'):app_swift.index('/// showFormError for a message marked')]
static_check('formErrorClaimed != serial' in show_error,
             'showFormError does not announce an error a screen reads out by focusing its banner or field')
focusing = swift_sources['ClientEditSheet.swift']
static_check('claimFormErrorFocus(message)' in focusing and 'FormFieldID(name: field.lowercased())' in focusing,
             'ErrorFocusForm claims the error and moves VoiceOver to the field it is about')
for name in ('TrainingView.swift', 'AgreementsView.swift'):
    text = swift_sources[name]
    static_check('announce(error' not in text and 'announce(self.error' not in text and re.search(r'announce\([^)]*\)\s*\n?\s*dismiss\(\)', text) is None,
                 name + ' uses showFormError for errors and announceAfterDismiss for results said as it closes')

# 4.31.0: confirming a session leads straight to its case note (static, no simulator needed).
schedule_swift = swift_sources['ScheduleView.swift']
complete_sheet = schedule_swift[schedule_swift.index('struct CompleteSessionSheet: View {'):schedule_swift.index('private struct SigningStep')]
static_check('Session note' not in complete_sheet and '$note' not in complete_sheet,
             'the Complete session sheet has no session note box (the full case note opens next)')
static_check('session_note' not in schedule_swift,
             'the Schedule never sends session_note with complete_session')
static_check('noteAfterSheet = request' in schedule_swift and 'noteAfterUnlock = request' in schedule_swift
             and re.search(r'if let request = try await complete\(session\) \{.*?openNote\(request\)', schedule_swift, re.S),
             'after Complete without signature, a signed completion (once unlocked) and the no-track confirmation, the case note opens')
static_check('SessionNoteSheet(request: request)' in schedule_swift and 'Notes to write' in schedule_swift
             and 'focusedNote = t.sessionId' in schedule_swift,
             'the Schedule lists Notes to write and, when the editor is left unsaved, puts VoiceOver on that session\'s row')
clients_swift = swift_sources['ClientsView.swift']
add_note = clients_swift[clients_swift.index('struct AddNoteSheet: View {'):clients_swift.index('// MARK: - Parity helpers')]
static_check(re.search(r'var initialSubject: String\? = nil\s*\n\s*var sessionId: Int\? = nil', add_note)
             and 'if let sessionId { payload["session_id"] = sessionId }' in add_note,
             'AddNoteSheet takes initialSubject and sessionId (defaulted, so existing callers are unchanged) and sends session_id with add_note')
static_check(add_note.index('payload["session_id"]') < add_note.index('try api.enqueue("add_note", body: payload'),
             'a session\'s note kept offline is queued with its session_id')
static_check('.accessibilityFocused($focusedField, equals: 0)' in add_note and '.accessibilityFocused($focusedField, equals: 100 + i)' in add_note
             and 'A11y.announce(message, queued: true)' in add_note,
             'a session\'s note puts VoiceOver on the first field to write, then says where it is (queued, not cutting off the field)')
# 4.33.0: Generate structured note works from rough notes typed or dictated straight into the note.
static_check(re.search(r'private var generatorSource: String \{.*?\(\[body_\] \+ sections\)', add_note, re.S)
             and 'let source = generatorSource' in add_note and '"text": source' in add_note,
             'Generate structured note works from the raw-notes box or, when it is empty, from the note as typed')
gen_button = re.search(r'Label\(genBusy \? "Generating[^"]*" : "Generate structured note", systemImage: "wand.and.stars"\)\s*\}(\.disabled\([^)]*\))', add_note)
static_check(gen_button is not None and gen_button.group(1) == '.disabled(genBusy)',
             'the Generate structured note button is dimmed only while generating, never for an empty raw-notes box')
static_check('showFormError(Platform.pointerWords("Raw notes:' in add_note and add_note.index('showFormError(Platform.pointerWords("Raw notes:') < add_note.index('"text": source')
             and '.errorField("Raw notes")' in add_note,
             'Generate with nothing to work from says so at the Raw notes field instead of sending nothing')
session_notes = swift_sources['SessionNotes.swift']
static_check('try? await api.callCached("notes_to_write"' in session_notes and 'guard api.can("clients")' in session_notes,
             'notes_to_write is optional: an older server (Unknown action) or no clients permission hides Notes to write')
static_check('body["idem_key"] = key' in schedule_swift and 'if !IdemKey.keeps(error) { completionKeys[session.id] = nil }' in schedule_swift
             and 'completionKeys[session.id] = UUID().uuidString' in schedule_swift,
             'complete_session sends one retry key per Complete session sheet, kept after no answer or "still being processed"')
static_check(re.search(r'if case APIError\.server = error, api\.can\("clients"\),\s*let item = notesShown\.first\(where: \{ \$0\.sessionId == session\.id \}\).*?return request', schedule_swift, re.S),
             'a retry answered "already closed" opens that session\'s case note from Notes to write instead of only an error')
static_check('Button(request.cancelLabel) { dismiss() }' in session_notes and 'var cancelLabel = "Cancel"' in session_notes and 'tracksTimeout' in session_notes and 'if tracks == nil && !Task.isCancelled { tracks = [] }' in session_notes,
             'opening a session\'s case note can be cancelled and opens without the track list after a short timeout')
dashboard_swift = swift_sources['DashboardView.swift']
static_check('notesToWrite = await loadNotesToWrite(api)' in dashboard_swift and 'NoteToWriteRow(item: item)' in dashboard_swift,
             'the Dashboard shows Notes to write with Write it now')
project_yml = (root / 'ios/project.yml').read_text()
static_check(project_yml.count('MARKETING_VERSION: "4.44.1"') == 3 and project_yml.count('CURRENT_PROJECT_VERSION: "76"') == 3,
             'the app, widget and Mac app are version 4.44.1 (76)')

# 4.34.0: the iPhone app behaves as the website does (PARITY-AUDIT-2026-11-19, plan P1-P43; static).
api_swift = swift_sources['API.swift']
add_note = clients_swift[clients_swift.index('struct AddNoteSheet: View {'):clients_swift.index('// MARK: - Parity helpers')]
static_check(re.search(r'refusal: \{ reply in[^}]*reply\["locked"\]', add_note) and 'Your changes are in the addendum form below.' in add_note
             and 'becomeAddendum(to:' in add_note and 'payload["addendum_to"] = parent.id' in add_note,
             'P1: an edit refused because the note locked becomes an addendum with the typed text kept, as the website does')
static_check('func addendumSubjectFor' in clients_swift and 'subject.hasPrefix("Addendum: ") ? subject' in clients_swift,
             'P1: an addendum\'s subject is "Addendum: <subject>", never doubled')
free_text_msg = ('Free text is chosen as the note format, but the structured sections still hold text that a free-text note does not keep. '
                 'Move anything you need from the sections into the narrative box and clear them, or choose a structured format again.')
static_check(free_text_msg in clients_swift and 'sectionsLost(format: noteFormat, sections: sections)' in add_note
             and 'showFormError(freeTextSectionsMessage, in: &error, field: "Note")' in add_note,
             'P2: free text with section text is refused with the website\'s words, tied to the note, before anything is sent')
static_check('payload["sec\\(i + 1)"] = text' in add_note, 'P2: a free-text note sends sections that hold text, so the server check applies too')
edit_sheet = swift_sources['ClientEditSheet.swift']
client_save = edit_sheet[edit_sheet.index('    private func save() async {'):edit_sheet.index('    /// The form field a save_client refusal is about')]
client_body = client_save[client_save.index('var body: [String: Any] = ['):client_save.index('if existing == nil {\n                // 4.34.0: a possible duplicate')]
static_check(all('"%s": %s' % (k, v) in client_body for k, v in (('dob', 'dob'), ('ipe_date', 'ipeDate'), ('ipe_amended_on', 'ipeAmendedOn')))
             and 'if clientType == "Pre-ETS" { body["school"] = school }' in client_body
             and '(required for On Hold)' in edit_sheet
             and 'Say why the client is going On Hold (for example, waiting for the authorization).' in edit_sheet,
             'P3: the client form sends date of birth, school, IPE dates and requires a reason for On Hold, as the website')
static_check('LabeledContent("Date of birth"' in clients_swift and 'LabeledContent("Client type"' in clients_swift,
             'P3: the client screen shows date of birth and client type')
static_check('body["dup_check"] = 1' in edit_sheet and 'body["not_duplicate"] = 1' in edit_sheet
             and 'Toggle("This is a different person"' in edit_sheet and 'refusedDuplicate = (reply["duplicate"] as? Bool) == true' in edit_sheet
             and re.search(r'showFormError\(refusedFields\["name"\] \?\? error\.localizedDescription, in: &self\.error, field: "Full name"\)', client_save)
             and 'message += " " + advisory' in client_save and 'message += " " + warning' in client_save,
             'P4: a new client matching someone on file is refused until "This is a different person"; advisory and old warning said')
save_ack = clients_swift[clients_swift.index('struct SaveAck: Decodable {'):clients_swift.index('func noteSavedMessage')]
static_check(re.search(r'^\s*var warning: String\?$', save_ack, re.M) and re.search(r'^\s*var homeworkCreated: Int\?$', save_ack, re.M) and 'added to the client portal.' in clients_swift
             and 'onSaved(noteSavedMessage(result))' in add_note,
             'P5: "Note saved." says the homework added and the session warning')
static_check('body["consent_seen"] = seen' in clients_swift and 'var pendingId: Int?' in clients_swift
             and 'reply["consent_changed"]' in clients_swift
             and 'fields["guardian_name"] != nil ? "Guardian name" : (fields["guardian_email"] != nil ? "Guardian email" : nil)' in clients_swift,
             'P6: a consent request sends consent_seen, reloads after consent_changed, and ties guardian errors to their fields')
search_swift = swift_sources['SearchView.swift']
static_check('var capped: Bool?' in search_swift and '(first \\(items.count) shown, more match)' in search_swift
             and 'hit.kind == "goal", let trackId = hit.trackId' in search_swift and 'hit.kind == "invoice"' in search_swift,
             'P7: search groups say when more matched, a goal opens its track, an invoice is a plain row')
complete_sheet = schedule_swift[schedule_swift.index('struct CompleteSessionSheet: View {'):schedule_swift.index('private struct SigningStep')]
static_check('body["outcome"] = outcome.value' in schedule_swift and '"completed_logged"' in schedule_swift and '"completed_separate"' in schedule_swift
             and 'Completed — log hours as well' in complete_sheet and 'Completed, hours already logged' in complete_sheet
             and 'reply["logged_hours"]' in schedule_swift and 'signature: sig, signedName: name, entries: refusal.entries' in complete_sheet,
             'P9: completing sends the outcome and, when hours are logged that day, offers the website\'s two choices keeping the signature')
move_sheet = schedule_swift[schedule_swift.index('struct MoveSessionSheet: View {'):]
# 4.43.0: the new start is a typed date box and time box; a refused time is tied to the date box.
static_check('ErrorFocusForm(inNavigationStack: true, error: error, title: "Move session")' in move_sheet and 'TypedDateTimeFields("New start", date: $start, entries: typed)' in move_sheet
             and 'field: aboutDate ? "New start date" : nil' in move_sheet,
             'P9: the Move session sheet uses ErrorFocusForm with its date tied')
track_swift = swift_sources['TrackDetailView.swift']
static_check('body["billing_mode"] = billingMode' in track_swift and 'body["authorized_amount"]' in track_swift
             and 'rsaDefaults' in track_swift and 'r.rsaDefault(for: serviceType)' in track_swift and 'r.defaults?.billingMode' in track_swift
             and '"hourly_rate": "Hourly billing rate"' in track_swift and 'func moneyInput' in track_swift
             and 'showFormError(message, in: &self.error, field: Self.errorFields[key])' in track_swift
             and re.search(r'\.onValueChange\(of: serviceType\) \{ now in.*?rsaCategory = form\.rsaDefault\(for: now\)', track_swift, re.S),
             'P11: the track form offers Who pays and the dollar amount, starts from the website\'s defaults and ties the rate error')
# 4.38.0: the date refusal is tied through NewSessionSheet's errors map; 4.43.0: to the typed
# "Session date" box (TypedDateTimeFields marks its date box with that name).
static_check('refusedDuplicate = ($0["duplicate"] as? Bool) == true' in schedule_swift
             and '"date": "Session date"' in schedule_swift and 'Self.errorOrder.first(where: { refusedFields[$0] != nil })' in schedule_swift
             and 'TypedDateTimeFields("Session", date: $date, entries: typed)' in schedule_swift,
             'P12: a session already booked is said as information; a series overlapping one is tied to the date')
static_check('if forSchedule, let bookable = row.bookable { return bookable }' in api_swift and 'var bookable: Bool?' in api_swift
             and 'clientPickerChoices(forSchedule: true)' in schedule_swift,
             'P13: the booking picker offers only clients the server marks bookable (no Waitlist), others unchanged')
static_check(re.search(r'if started \{\s*Button \{\s*pendingOutcome = SessionOutcome\(session: session, to: "No Show"\)', schedule_swift)
             and re.search(r'if started \{\s*Button\("No-show"\)', schedule_swift),
             'P15: Record a no-show is offered only once the session has started')
log_hours_swift = swift_sources['LogHoursView.swift']
static_check('step: 0.25' not in log_hours_swift and 'Stepper(' not in log_hours_swift
             and 'Hours (0 with miles for travel only' in log_hours_swift
             and 'Enter the hours worked, or write a session note to save the note on its own.' in log_hours_swift
             and 'result.reminder' in log_hours_swift,
             'P16: hours are typed with two decimals (0 with miles for travel, blank for a note only) and the homework reminder is said')
static_check('Recorded. Because the device is no longer in use, a case note and a follow-up task were created.' in swift_sources['FollowupsView.swift'],
             'P18: a "No" follow-up says what it created')
static_check('The task needs a title: say what needs doing.' in swift_sources['TasksView.swift'],
             'P20: the task title error is the website\'s')
static_check('reported by \\(who)' in swift_sources['IncidentsView.swift'], 'P22: each incident says who reported it')
static_check('"Adult": "client turned 18 on"' in swift_sources['ComplianceView.swift'],
             'P23: a guardian consent from before the client turned 18 is listed as the website lists it')
agreements_swift = swift_sources['AgreementsView.swift']
static_check('await api.refreshMe()' in agreements_swift and 'field: aboutName ? "Name" : nil' in agreements_swift
             and 'nameRefused = ((reply["errors"] as? [String: Any])?["signed_name"]) != nil' in agreements_swift
             and 'localizedCaseInsensitiveContains("name")' not in agreements_swift,
             'P24: signing the last agreement lifts the access hold at once')
account_swift = swift_sources['AccountView.swift']
static_check('Both work.' not in account_swift and 'Email codes keep working' not in account_swift
             and 'codes are no longer emailed.' in account_swift and 'Once it is on, sign-in codes are no longer emailed.' in account_swift,
             'P25: My Account says codes are no longer emailed once an authenticator is on')
ai_swift = swift_sources['AIToolsView.swift']
static_check('caseloadCut' in ai_swift and 'AINotice.ask(truncated: r.truncated, caseloadCut: r.caseloadCut)' in ai_swift
             and 'only part of the caseload fit in one question' in ai_swift,
             'P28: Ask your caseload says when the answer stopped early or only part of the caseload fit')
static_check('"Draft lesson plan"' in ai_swift and 'Save it as a curriculum on the website: AI tools › Curriculum generator.' in ai_swift
             and 'AINotice.curriculumIncomplete' in ai_swift,
             'P31: the curriculum generator drafts the website\'s lesson plan')
static_check('periodFrom' in ai_swift and 'Period: \\(formatDate(from)) to \\(formatDate(to)).' in ai_swift and 'AINotice.riskIncomplete' in ai_swift,
             'P32: risk flags say their period and when the list was cut off')
static_check('aiRedaction' in api_swift and 'Client identifiers are stripped before client data is sent to the provider.' in ai_swift
             and 'Identifier redaction is currently off.' in ai_swift,
             'P33: the AI tools say whether client identifiers are stripped')
static_check('AINotice.progressIncomplete' in ai_swift, 'P34: the progress review says when it stopped early')
report_sheet = track_swift[track_swift.index('struct SendReportSheet: View {'):track_swift.index('struct ReportFormResponse')]
static_check(all(k in report_sheet for k in ('"report_kind"', '"barriers"', '"recommendations"', '"report_intro"', '"report_sections"',
                                             '"report_form"', '"report_preview"', '"cc_self"', '"share_portal"', 'releaseWarning'))
             and 'appendDraftBelow(intro, r.text)' in report_sheet,
             'P35: the report form matches the website (kind, period, barriers, recommendations, copies, preview, AI drafts below typed text)')
static_check('Request reopened. Status updated to' in swift_sources['ProcurementView.swift'],
             'P36: reopening a device request says the step it returned to')
equipment_swift = swift_sources['EquipmentView.swift']
loan_sheet = equipment_swift[equipment_swift.index('struct LoanSheet: View {'):equipment_swift.index('var loanConditions')]
static_check('loanDueDays' in loan_sheet and 'value: 60' not in loan_sheet
             and 'TypedDateField("Return due", day: .typedDay(on: Binding(get: { !noReturnDate }, set: { noReturnDate = !$0 }), $dueDate)' in loan_sheet
             and 'noReturnDate ? "" :' in loan_sheet and 'FormOptions.saveNumbers(obj["numbers"] as? [String: Any] ?? [:])' in api_swift
             and 'FormOptions.number("loan_due_days", 60)' in api_swift and 'Condition when returned: Unchanged' in equipment_swift,
             'P37: a loan\'s return date follows the administrator\'s loan period, can be left blank, and returns offer the condition list')
static_check('b["needed_until"]' in equipment_swift and 'The item is now held for the client who has waited longest on its waitlist.' in equipment_swift,
             'P38: a reservation can say needed until, and a cancel says when the waitlist moved up')
invoices_swift = swift_sources['InvoicesView.swift']
static_check('"submitted_on"' in invoices_swift and 'body["idem_key"] = idem.key(for: body)' in invoices_swift
             and 'Its due date is set from the payment terms.' in invoices_swift
             and 'Status, balances, and marking drafts submitted' in dashboard_swift,
             'P41: marking an invoice submitted asks for the date sent, with a retry key, and says the due date')
static_check('30 days' not in dashboard_swift and 'authSoonDays' in dashboard_swift,
             'P42: the dashboard says the administrator\'s "ending soon" days, never a fixed 30')
clients_response = api_swift[api_swift.index('struct ClientsResponse: Decodable {'):api_swift.index('struct ClientInfo: Decodable')]
static_check('var total: Int?' in clients_response and 'Showing the first \\(shown) of \\(websiteNumber(all)) matching clients, in name order.' in clients_swift
             and 'clientsHeading(shown: clients.count, total: total' in clients_swift,
             'P43: the client list says "first 200 of N" from the server\'s total')
static_check('"hw_due_"' in add_note and 'let sentRows = sentHomeworkRows(homework)' in add_note and 'let row = sentRows[n - 1]' in add_note
             and 'field: "Homework \\(row) due date"' in add_note
             and 'items.enumerated().filter { $0.element.include && !$0.element.title.isEmpty }.map { $0.offset + 1 }' in clients_swift,
             'P43: a refused homework due date (numbered among the items sent) is tied to that item\'s row on the form')
static_check(re.search(r'else if let text = refusedFields\["note_content"\] \{\s*showFormError\(text, in: &self\.error, field: "Note"\)', add_note),
             'P2: the server\'s note_content refusal is tied to the note')
choose_fn = complete_sheet[complete_sheet.index('private func choose('):complete_sheet.index('var body: some View')]
static_check('try await onDone(details, choice.signature, choice.signedName, outcome)' in choose_fn and 'guard let now = checked() else { return }' in choose_fn
             and 'if let details, outcome.value != CompletionOutcome.alreadyLoggedValue {' in schedule_swift
             and 'Completed — log hours as well' in complete_sheet and 'Completed, log new hours' not in schedule_swift,
             'P9: a choice sends its outcome with the Hours and Miles checked again; "hours already logged" sends no hours or miles; the website\'s wording')
static_check('let aboutDate = refusedFields["start_at"] != nil || refusedFields["date"] != nil\n' in move_sheet,
             'P9: a Move refusal is tied to New start only when the server names the date')
static_check(re.search(r'let key = Self\.errorOrder\.first\(where: \{ refusedFields\[\$0\] != nil \}\)', track_swift)
             and 'Funding agency (set by Who pays)' in track_swift,
             'P11: several track errors show the whole server text with the first field tied; Funding agency is set by Who pays when not VR')
consent_sheet = clients_swift[clients_swift.index('struct ConsentRequestSheet: View {'):clients_swift.index('extension ClientRelease {')]
static_check('showFormError(message, in: &self.error, field: field)' in consent_sheet and '.disabled(busy || needsReload)' in consent_sheet
             and 'The consent could not be reloaded, so sending stays off.' in consent_sheet,
             'P6: guardian errors keep the whole server text with the first field tied; a failed reload after consent_changed keeps Send off')
static_check(re.search(r'let field = \[\("hours", "Hours"\), \("mileage", "Mileage"\), \("description", "Description"\)\]', log_hours_swift)
             and 'showFormError(error.localizedDescription, in: &self.error, field: field)' in log_hours_swift,
             'P16: several hours errors keep the whole server text with the first field tied')

# 4.35.0: field casework in the iPhone app (plan-4350 Q1-Q13, IPHONE parts; static). Each check
# reads the request the app sends and the reply fields it reads, not comments.
api_swift = swift_sources['API.swift']
schedule_swift = swift_sources['ScheduleView.swift']
clients_swift = swift_sources['ClientsView.swift']
edit_sheet = swift_sources['ClientEditSheet.swift']
portal_swift = swift_sources['PortalRequestsView.swift']


def between(text, start, end):
    """The source from `start` through `end` (both must be there)."""
    a = text.index(start)
    b = text.index(end, a + len(start))
    return text[a:b + len(end)]


def coding_keys(text, struct, indent=''):
    """The CodingKeys cases of a struct (not of a type nested in it), as a set of names; `indent`
    is the struct's own indentation (a struct nested in another)."""
    body = between(text, '\n%sstruct %s: ' % (indent, struct), '\n%s}\n' % indent)
    m = re.search(r'\n%s    (?:private )?enum CodingKeys: String, CodingKey \{ case ([^}]*)\}' % indent, body)
    return set(k.strip() for k in m.group(1).replace('\n', ' ').split(',')) if m else set()


group_sheet = between(schedule_swift, 'struct GroupSessionSheet: View {', 'struct GroupAttendanceSheet: View {')
group_body = between(group_sheet, 'static func groupBody(', 'private func submit()')
group_submit = between(group_sheet, 'private func submit()', '\n    }\n}\n')
static_check('try await api.call("schedule_group", body: body, refusal: { reply in' in group_submit
             and all(k in group_body for k in ('"client_ids": clientIds', '"tracks": Dictionary(uniqueKeysWithValues: tracks.map { (String($0.key), $0.value) })',
                                                '"staff_id": staffId', '"date": APIDate.dayCentral(start)', '"time": APIDate.timeCentral(start)',
                                                '"duration": duration', '"location": location', '"notes": notes',
                                                '"is_remote": isRemote ? 1 : 0', '"meeting_url": meetingUrl'))
             and 'if approved, let warningsHash { body["authorization_ack_hash"] = warningsHash }' in group_submit
             and 'body["idem_key"] = idem.key(for: body)' in group_submit
             and all('reply["%s"]' % k in group_submit for k in ('errors', 'authorization_warnings', 'authorization_hash', 'duplicate')),
             'Q1: Schedule a group session sends schedule_group with the clients, each one\'s track, the time in the server\'s zone, the approval hash and a retry key')
static_check('let r: GroupChoicesResponse = try await api.call("group_choices")' in group_sheet
             and coding_keys(schedule_swift, 'GroupChoicesResponse') == {'clients', 'staff', 'defaultStaffId'}
             and coding_keys(schedule_swift, 'GroupChoiceClient') == {'id', 'name', 'tracks'}
             and 'staffId = r.defaultStaffId ??' in group_sheet
             and 'Label("Schedule a group session", systemImage: "person.3")' in schedule_swift
             and 'let _: GroupChoicesResponse = try await api.call("group_choices")' in schedule_swift,
             'Q1: the group form reads group_choices (clients with their tracks, instructors, the default one); the button shows only on a server that has it')
static_check('Toggle("I reviewed these warnings and approve this group booking despite them", isOn: $approved)' in group_sheet
             and 'warnings = refusedWarnings' in group_submit and 'warningsHash = refusedHash' in group_submit
             and re.search(r'if refusedDuplicate \{\s*onDone\(message\)\s*dismiss\(\)', group_submit)
             and 'if key.hasPrefix("track_"), let cid = Int(key.dropFirst(6))' in group_sheet and 'return "Training track for \\(c.name)"' in group_sheet
             and '.errorField("Training track for \\(client.name)")' in group_sheet and 'Toggle(label, isOn: on).errorField("Clients")' in group_sheet
             and '"clients": "Clients", "staff_id": "Instructor"' in group_sheet
             and 'showFormError(text, in: &self.error, field: fieldName(key))' in group_submit
             and '— no active training track, so no hours will be logged' in group_sheet,
             'Q1: warnings are approved by their hash, an already-booked group is information, and errors.clients / errors.track_<id> are tied to their fields')
attend_sheet = between(schedule_swift, 'struct GroupAttendanceSheet: View {', '\n}\n')
static_check('try await api.call("group_session", query: ["group_uid": groupUid])' in attend_sheet
             and {'startAt', 'started', 'canRecord', 'defaultHours', 'members'} <= coding_keys(schedule_swift, 'GroupSessionResponse')
             and {'sessionId', 'clientName', 'trackId', 'trackTitle'} <= coding_keys(schedule_swift, 'GroupSessionMember')
             and 'attended = Set(r.members.map(\\.sessionId))' in attend_sheet and 'hoursText = r.defaultHours' in attend_sheet
             and 'Label("Record attendance for the group", systemImage: "person.3.fill")' in schedule_swift
             and 'recordingGroup = GroupRef(id: uid)' in schedule_swift,
             'Q2: Record attendance for the group (a visible button) reads group_session: every member ticked, the website\'s hours prefilled')
attend_submit = between(attend_sheet, 'private func submit()', '\n    }\n')
static_check('try await api.call("complete_group", body: body, refusal: { reply in' in attend_submit
             and '"group_uid": groupUid' in attend_submit and '"listed": group.members.map(\\.sessionId)' in attend_submit
             and '"attended": group.members.map(\\.sessionId).filter { attended.contains($0) }' in attend_submit
             and '"hours": hours' in attend_submit and 'body["idem_key"] = idem.key(for: body)' in attend_submit
             and 'if let text = refusedFields["hours"] {\n                showFormError(text, in: &self.error, field: "Hours")' in attend_submit
             and {'message', 'notesToWrite'} <= coding_keys(schedule_swift, 'GroupCompleteReply')
             and 'onDone(r.message ??' in attend_submit and 'Self.notesWithMembers(r.notesToWrite, group: group))' in attend_submit,
             'Q2: complete_group sends who was listed and who attended with the hours and a retry key; errors.hours is tied; the reply\'s message and notes are read')
static_check('" will be recorded as No Show, with no hours logged."' in attend_sheet.replace('"\\(total - attended) will be recorded', '" will be recorded')
             and 'Record attendance for this group session? \\(attended) of \\(total) clients attended and will be marked Completed' in attend_sheet
             and 'logged to their training track and billed. ' in attend_sheet
             and '.confirmationDialog(confirmText, isPresented: $confirming' in attend_sheet
             and 'groupNoteAfterSheet = groupNoteRequest(0, lead: message)' in schedule_swift
             and re.search(r'private func afterGroupSheet\(\) \{.*?openNote\(request\)', schedule_swift, re.S),
             'Q2: recording asks with the website\'s sentence, and the first attended client\'s case note opens afterwards')
complete_sheet = between(schedule_swift, 'struct CompleteSessionSheet: View {', 'private struct SigningStep')
complete_fn = between(schedule_swift, '    private func complete(_ session: Session,', '\nstruct NewSessionSheet: View {')
static_check('if let goalId = details.goalId { body["goal_id"] = goalId }' in complete_fn
             and 'if let category = details.category { body["rsa_category"] = category }' in complete_fn
             and 'refusedFields = (reply["errors"] as? [String: String]) ?? [:]' in complete_fn
             and 'refusedFields["goal_id"] != nil ? "Goal worked on" : (refusedFields["rsa_category"] != nil ? "Service delivered" : nil)' in complete_fn
             and 'Picker("Goal worked on", selection: $goalId)' in complete_sheet and 'Picker("Service delivered", selection: $category)' in complete_sheet
             and '.errorField("Goal worked on")' in complete_sheet and '.errorField("Service delivered")' in complete_sheet
             and 'try? await api.call("goals", query: ["track_id": String(trackId)])' in complete_sheet
             and 'r.tracks.first(where: { $0.id == trackId })?.visitCategories' in complete_sheet
             and 'categories.count > 1 && !category.isEmpty ? category : nil' in complete_sheet
             and complete_sheet.count('catch let refusal as FieldRefusal') == 2,
             'Q3: completing a session offers Goal worked on and Service delivered as the website, sends goal_id / rsa_category, and ties their refusals')
row_fn = between(schedule_swift, '    private func sessionRow(_ session: Session) -> some View {', '    private struct CheckInResult')
# Drawn after the row's rotor, outside its one VoiceOver stop (review item 4).
visible = row_fn[row_fn.index("// 4.35.0: outside the row's one VoiceOver stop"):]
static_check(all(re.search(r'Button \{\s*%s\s*\} label: \{\s*Label\("%s"' % (re.escape(action), label), visible)
                 for action, label in (('movingSession = session', 'Move session'),
                                       ('cancellingMore = (session, "cancel_series")', 'Cancel the series'),
                                       ('cancellingMore = (session, "cancel_group")', 'Cancel the whole group')))
             and '.accessibilityLabel("Move \\(name)")' in visible and 'Cancel the whole group: the group \\(name)' in visible
             and 'Cancel this group session on \\(date) for every client in it? Each client is sent a calendar cancellation.' in schedule_swift
             and 'Cancel this session with \\(client) on \\(date) and every later session in its weekly series?' in schedule_swift
             and 'Button("Move session") { movingSession = session }' in row_fn[row_fn.index('.accessibilityActions {'):],
             'Q5: Move session, Cancel the series and Cancel the whole group are visible buttons naming the session (kept on the rotor too), asking with the website\'s words')
offer_sheet = between(portal_swift, 'struct OfferTimesSheet: View {', '\n}\n')
offer_submit = between(offer_sheet, 'private func submit()', '\n    }\n')
static_check('try await api.call("offer_times", query: ["id": String(requestId)])' in offer_sheet
             and coding_keys(portal_swift, 'OfferTimesForm') == {'request', 'canOffer', 'staff', 'defaults', 'lengths', 'keepsLength', 'tracks', 'offered'}
             and {'staffId', 'minutes', 'remote', 'location', 'trackId'} <= coding_keys(portal_swift, 'OfferDefaults', indent='    ')
             and 'try await api.call("offer_times", body: body, refusal: { reply in' in offer_submit
             and all(k in offer_submit for k in ('"id": requestId', '"times": sent.map(\\.time)', '"minutes": minutes', '"staff_id": staffId',
                                                  '"track_id": form.keepsLength ? 0 : trackId', '"remote": remote ? 1 : 0', '"location":'))
             and 'body["idem_key"] = idem.key(for: body)' in offer_submit
             and 'APIDate.dayCentral($0) + " " + APIDate.timeCentral($0)' in offer_sheet
             and 'static let timeFields = ["First choice date", "Second choice date", "Third choice date"]' in offer_sheet
             and 'TypedDateTimeFields("First choice", date: $first, entries: typed, required: true, earliest: Date())' in offer_sheet
             and 'showFormError(text, in: &self.error, field: Self.timeErrorField(key, sent: sent) ?? Self.fieldNames[key])' in offer_submit,
             'Q6: Offer times reads the offer form\'s defaults and sends up to three "Y-m-d H:i" times with length, instructor, track, remote, location and a retry key; errors tied')
static_check('Text("Offer these times")' in offer_sheet and 'They choose one in their portal.' in offer_sheet
             and 'Text("The session keeps its length.")' in offer_sheet
             and {'canOffer', 'offered'} <= coding_keys(portal_swift, 'PortalRequestItem')
             and 'canOffer = SessionNoteTarget.flag(c, .canOffer) ?? false' in portal_swift
             and 'if r.canOffer {' in portal_swift and '"Offer times" : "Offer different times"' in portal_swift,
             'Q6: an open appointment or reschedule request offers Offer times (a visible button) and lists the times offered')
assess_sheet = between(edit_sheet, 'struct AddAssessmentSheet: View {', '\n}\n')
static_check('try await api.call("add_assessment", body: body, refusal: { reply in' in assess_sheet
             and 'refusedFields = (reply["errors"] as? [String: String]) ?? [:]' in assess_sheet
             and '("assessment_date", "Assessment date")' in assess_sheet and '("hardware_details", "Hardware details")' in assess_sheet
             and '("software_version", "Software & version")' in assess_sheet and '("summary", "Assessment summary")' in assess_sheet
             and 'showFormError(first.flatMap { refusedFields[$0.key] } ?? message, in: &self.error, field: first?.field)' in assess_sheet
             and 'TypedDateField("Assessment date", date: $date, entries: typed, required: true,' in assess_sheet and 'errorName: "Hardware details"' in assess_sheet
             and 'var techTypes: [String]?' in between(edit_sheet, 'struct AssessmentsResponse: Decodable {', '\n}\n')
             and 'if let list = response.techTypes, !list.isEmpty { techChoices = list }' in edit_sheet,
             'Q7: Record a tech assessment ties add_assessment\'s errors to their fields and uses the server\'s technology list')
after_section = between(clients_swift, 'struct AfterClosureSection: View {', 'struct PhoneSurveySheet: View {')
phone_sheet = between(clients_swift, 'struct PhoneSurveySheet: View {', 'struct FollowupCheckSheet: View {')
fu_sheet = clients_swift[clients_swift.index('struct FollowupCheckSheet: View {'):]
static_check('afterClosure' in coding_keys(api_swift, 'ClientDetail')
             and coding_keys(api_swift, 'AfterClosureState') == {'surveys', 'followups', 'byPhone'}
             and {'id', 'intervalDays', 'dueOn', 'status', 'dueNow', 'text'} <= coding_keys(api_swift, 'ClosureFollowup')
             and 'if let after = detail.afterClosure {' in clients_swift
             and 'try await api.call("send_survey", body: body)' in after_section and 'body["idem_key"] = sendIdem.key(for: body)' in after_section
             and "Email the outcome survey to \\(client)?" in after_section and 'Email the survey (client prefers phone or post)' in after_section
             and 'if fu.status == "Pending" && fu.dueNow {' in after_section and 'Label("Record the \\(fu.label)"' in after_section
             and 'Label("Enter survey answers taken by phone"' in after_section,
             'Q9: the client record shows After closure from after_closure: Email the survey (asking first), answers by phone, and each due follow-up check')
static_check('try await api.call("phone_survey", body: body, refusal: { reply in' in phone_sheet
             and '["client_id": clientId, "satisfaction": sat, "goals_met": goals, "comments": comments]' in phone_sheet
             and 'if let text = refusedFields["satisfaction"] { showFormError(text, in: &self.error, field: "Satisfaction") }' in phone_sheet
             and 'else if let text = refusedFields["goals_met"] { showFormError(text, in: &self.error, field: "Goals met") }' in phone_sheet
             and 'try await api.call("closure_followup", body: body, refusal: { reply in' in fu_sheet
             and all(k in fu_sheet for k in ('"followup_id": followup.id', '"still_employed": employed', '"still_using_tech": usingTech',
                                              '"independent": independent', '"needs_service": needsService', '"notes": notes'))
             and fu_sheet.count('body["idem_key"] = idem.key(for: body)') == 1 and phone_sheet.count('body["idem_key"] = idem.key(for: body)') == 1
             and '" A re-referral task will be added."' in fu_sheet and 'Text("Not asked").tag("")' in fu_sheet,
             'Q9: phone survey answers and follow-up checks send the website\'s fields with retry keys; rating errors are tied')
client_save = between(edit_sheet, '    private func save() async {', '    /// The form field a save_client refusal is about')
static_check(all(k in client_save for k in ('body["preferred_language"] = language', 'body["vision_status"] = visionStatus',
                                            'body["vision_onset_age"] = onsetText.trimmingCharacters(in: .whitespaces)', 'body["on_hold_until"] ='))
             and 'if sends435 {' in client_save
             and {'preferredLanguage', 'visionStatus', 'visionOnsetAge', 'onHoldReason', 'onHoldUntil', 'createdAt', 'attendance'} <= coding_keys(api_swift, 'ClientExtras')
             and 'supports435 = c.contains(.preferredLanguage)' in api_swift
             and '"vision_onset_age": "Age when vision loss began", "on_hold_until": "Expected return date"' in edit_sheet
             and 'Picker("Preferred language (the client\'s portal and emails use it)", selection: $language)' in edit_sheet
             and 'Picker("Vision status", selection: $visionStatus)' in edit_sheet and 'Text("Not recorded").tag("")' in edit_sheet
             and 'TypedDateField("Expected return date", day: .typedDay(on: $holdUntilSet, $holdUntil), entries: typed,' in edit_sheet
             and 'Age when vision loss began: enter a whole number of years from 0 to 120, or leave it blank.' in edit_sheet,
             'Q10: the client form offers language, vision status and onset age, and the On Hold return date, sends them only to a server that reports them, and ties their errors')
static_check(all('LabeledContent("%s"' % k in clients_swift for k in ('VR case number', 'IPE goal', 'IPE date', 'Counselor agency',
                                                                     'Guardian email', 'Vision', 'Attendance', 'Client since'))
             and 'Expected back \\(formatDate(u)).' in clients_swift
             and 'Self.onHoldLine(reason: detail.extras.onHoldReason, until: detail.extras.onHoldUntil)' in clients_swift
             and coding_keys(api_swift, 'ClientAttendance') == {'completed', 'noShow', 'cancelled'}
             and '\\(completed) completed, \\(noShow) no-show' in api_swift,
             'Q11: the client detail shows the website\'s overview: On Hold line, VR case, IPE, agency, guardian email, vision, attendance, client since')
clients_list = between(clients_swift, 'struct ClientListQuery: Equatable {', 'struct ClientDetailView: View {')
static_check('var q: [String: String] = ["with_filters": "1"]' in clients_list
             and all('q["%s"] =' % k in clients_list for k in ('status', 'who', 'type', 'agency', 'school', 'office'))
             and 'api.call("clients", query: Self.clientsQuery(f, search: q))' in clients_list
             and coding_keys(api_swift, 'ClientListFilters') == {'who', 'statuses', 'whoChoices', 'types', 'agencies', 'offices'}
             and 'filters = (try? c.decodeIfPresent(ClientListFilters.self, forKey: .filters)) ?? nil' in api_swift
             and 'try await api.call("clients_filter", body: ["who": who], refusal: { reply in' in clients_list
             and 'field: refusedFields["who"] != nil ? "Caseload" : nil' in clients_list
             and 'ForEach(choices.whoChoices, id: \\.value) { Text($0.label).tag($0.value) }' in clients_list
             and all('Picker("%s"' % k in clients_list for k in ('Case status', 'Caseload', 'Client type', 'Funding agency', 'Office'))
             and '"Filters, \\(filtersOn) on"' in clients_list and 'Clients matching the filters (\\(all))' in clients_list
             and 'matching clients, in name order. Search by name or narrow the filters to find the rest.' in clients_list,
             'Q13: the client list offers the website\'s filters, sends only those set with with_filters, remembers the caseload with clients_filter, and says the filtered count')
static_check('All clients (' not in clients_swift, 'Q13: the client list heading is never a hard-coded "All clients (N)"')

# 4.35.0 review round: each key the app reads must be one the server sends (read from the server
# files themselves), and the fixes of the independent review and the parity decisions.
api_435_php = (root / 'public/inc/api_435.php').read_text()
client_list_php = (root / 'public/inc/client_list.php').read_text()
outcome_php = (root / 'public/inc/outcome_followups.php').read_text()
client_fields_php = (root / 'public/inc/client_fields.php').read_text()
api_parity_php = (root / 'public/inc/api_parity.php').read_text()


def sends(php, *keys):
    """Every key is written as a reply key ('key' =>) in the server source."""
    return all("'%s' =>" % k in php for k in keys)


static_check(sends(api_435_php, 'clients', 'staff', 'default_staff_id', 'tracks', 'group_uid', 'sessions_created', 'no_track', 'invite_sent',
                   'authorization_warnings', 'authorization_hash', 'duplicate')
             and "'group_choices' =>" in api_435_php and "'schedule_group' =>" in api_435_php
             and re.search(r"\$input\['client_ids'\]", api_435_php) and re.search(r"\$input\['tracks'\]", api_435_php)
             and re.search(r"\$input\['authorization_ack_hash'\]", api_435_php),
             'Q1 (server): group_choices and schedule_group send and read the keys the app uses')
static_check(sends(api_435_php, 'start_at', 'started', 'instructor', 'can_record', 'default_hours', 'members', 'session_id', 'client_id',
                   'client_name', 'track_id', 'track_title', 'completed', 'message', 'notes_to_write', 'note_subject')
             and all(re.search(r"\$input\['%s'\]" % k, api_435_php) for k in ('group_uid', 'listed', 'attended', 'hours'))
             and "$_GET['group_uid']" in api_435_php,
             'Q2 (server): group_session and complete_group send and read the keys the app uses')
static_check(sends(api_435_php, 'request', 'can_offer', 'defaults', 'lengths', 'keeps_length', 'offered', 'staff_name', 'minutes', 'remote', 'location')
             and sends(api_parity_php, 'can_offer', 'offered')
             and "$timeErrs['time' . $n]" in api_435_php and 'foreach ([1, 2, 3] as $n)' in api_435_php
             and all(re.search(r"\$input\['%s'\]" % k, api_435_php) for k in ('times', 'staff_id', 'minutes', 'track_id', 'remote', 'location')),
             'Q6 (server): offer_times sends the form and reads the offer the app sends; its timeN is the Nth time sent')
static_check("'tech_types' => array_values(cms_list_items('tech_types'))" in api_php
             and sends(outcome_php, 'surveys', 'followups', 'by_phone', 'due_now', 'text')
             and "'after_closure' => after_closure_state(" in api_php
             and "'attendance' => $client['attendance']" in api_php
             and "['completed' => $attendance['done'], 'no_show' => $attendance['noshow'], 'cancelled' => $attendance['cancelled']]" in api_php
             and all(k in api_php for k in ('preferred_language, vision_status, vision_onset_age, on_hold_reason, on_hold_until, created_at FROM clients',))
             and "$errors['vision_onset_age']" in client_fields_php,
             'Q7/Q9/Q10/Q11 (server): tech_types, after_closure (surveys, followups, by_phone, due_now, text), attendance and the client fields are sent')
static_check(sends(api_435_php, 'who') and "'who' => 'Caseload: choose one of the listed caseloads.'" in api_435_php
             and sends(client_list_php, 'statuses', 'who_choices', 'types', 'agencies', 'offices', 'value', 'label')
             and "$clientsReply['filters'] = ['who' => $whoApi] + client_list_filters(" in api_php
             and "['', 'Everyone\\'s clients']" in client_list_php
             and "'notes' => 'Notes are too long (1,000 characters maximum).'" in api_435_php
             and "['satisfaction' => 'Satisfaction', 'goals_met' => 'Goals met']" in api_435_php,
             'Q9/Q13 (server): the client list filters, clients_filter and the follow-up notes error are what the app reads')

# Review item 1: time errors are tied to the field the time came from.
static_check('static func timeErrorField(_ key: String, sent: [(field: String, time: String)]) -> String? {' in offer_sheet
             and 'return n <= sent.count ? sent[n - 1].field : timeFields.first' in offer_sheet
             and '"times": sent.map(\\.time)' in offer_sheet
             and 'field: Self.timeErrorField(key, sent: sent) ?? Self.fieldNames[key]' in offer_sheet
             and '"time1": "First time"' not in offer_sheet,
             'Review 1: offer_times\'s timeN error is tied to the Nth time sent (Third time when only the first and third are offered)')
# Review item 2 and the walk-through of every note.
static_check('static func notesWithMembers(_ notes: [SessionNoteTarget], group: GroupSessionResponse) -> [SessionNoteTarget] {' in attend_sheet
             and 'trackId: n.trackId ?? m?.trackId' in attend_sheet and 'startAt: n.startAt ?? group.startAt' in attend_sheet
             and 'Self.notesWithMembers(r.notesToWrite, group: group)' in attend_sheet
             and '"Next: \\(name), \\(index + 1) of \\(total)."' in schedule_swift
             and 'cancelLabel: "Skip for now")' in schedule_swift
             and 'if groupNoteIndex + 1 < groupNotes.count {' in schedule_swift
             # 4.40.0: a recording in progress is asked about first (Stop recording?); 4.42.0 this note's.
             and re.search(r'Button\(cancelLabel\) \{\s*if recordingHere \{ askingStopToLeave = true \}\s*else if hasChanges \{ askingDiscard = true \} else \{ dismiss\(\) \}', clients_swift)
             and 'cancelLabel: request.cancelLabel, onSaved: onSaved)' in swift_sources['SessionNotes.swift'],
             'Review 2: each note after a group is linked to the member\'s track and session, and every note is walked through ("Next: …, N of M", Skip for now)')
# Review item 3: Reload refreshes the 4.35.0 fields and orig carries them.
reload_fn = between(edit_sheet, '    private func reload() async {', '\n    }\n')
opened_fn = between(edit_sheet, 'private static func openedValues(of c: ClientInfo, extras: ClientExtras?)', '\n    }\n')
static_check(all(k in reload_fn for k in ('take(&language, opened435[0], freshLang)', 'take(&visionStatus, opened435[1], freshVision)',
                                          'take(&onsetText, opened435[2], freshOnset)', 'storedHoldUntil = freshUntil',
                                          'opened435 = [freshLang, freshVision, freshOnset, freshUntil]', 'baseExtras = ex'))
             and all('"%s":' % k in opened_fn for k in ('preferred_language', 'vision_status', 'vision_onset_age', 'on_hold_until'))
             and 'Self.openedValues(of: base, extras: baseExtras)' in edit_sheet,
             'Review 3: Reload after a conflict refreshes language, vision and the return date, and orig carries them')
# Review item 4: the new buttons are outside the row's one VoiceOver stop.
row_tail = row_fn[row_fn.index('.accessibilityActions {'):]
rotor = row_tail[:row_tail.index('// 4.35.0: outside the row\'s one VoiceOver stop')]
outside = row_tail[len(rotor):]
static_check(all('Label("%s"' % k in outside for k in ('Move session', 'Cancel the series', 'Cancel the whole group', 'Record attendance for the group'))
             and all('Button("%s")' % k in rotor for k in ('Move session', 'Cancel the whole group', 'Record attendance for the group'))
             and '.accessibilityElement(children: Self.summaryChildren)' not in outside
             and row_fn.index('.accessibilityElement(children: Self.summaryChildren)') < row_fn.index('let moreLayout'),
             'Review 4: Move session, Cancel the series, Cancel the whole group and Record attendance are reached by swiping (outside the row\'s one stop) and on the rotor')
portal_row = between(portal_swift, '    @ViewBuilder private func row(_ r: PortalRequestItem, statuses: [String]) -> some View {', '\n    }\n')
static_check(portal_row.index('.accessibilityElement(children: VoiceOverRows.children)') < portal_row.index('Label(r.offered.isEmpty ? "Offer times" : "Offer different times"')
             and 'Button(r.offered.isEmpty ? "Offer times" : "Offer different times") { offering = r }' in portal_row
             and '+ r.clientName + ", " + r.typeLabel.lowercased() + " request")' in portal_row,
             'Review 4: Offer times is reached by swiping (after the request\'s one stop), names the client, and stays on the rotor')
summary_stop = row_fn[:row_fn.index('.accessibilityElement(children: Self.summaryChildren)')]
after_stop = row_fn[row_fn.index('.accessibilityActions {'):]
after_rotor = after_stop[after_stop.index("// 4.35.0: Check in and the outcomes are separate buttons"):]
static_check(all('Label("%s"' % k not in summary_stop for k in ('Check in', 'Mark completed', 'Cancel session', 'No-show'))
             and all(re.search(r'Button \{\s*%s\s*\} label: \{\s*Label\("%s"' % (re.escape(a), l), after_rotor)
                     for a, l in (('Task { await self.checkIn(session) }', 'Check in'), ('markCompleted(session)', 'Mark completed'),
                                  ('pendingOutcome = SessionOutcome(session: session, to: "Cancelled")', 'Cancel session'),
                                  ('pendingOutcome = SessionOutcome(session: session, to: "No Show")', 'No-show')))
             and all(k in after_rotor for k in ('.accessibilityLabel("Check in to \\(name)")', '.accessibilityLabel("Mark \\(name) completed")',
                                                '.accessibilityLabel("Cancel \\(name)")', '.accessibilityLabel("Mark \\(name) as a no-show")'))
             and all('Button("%s")' % k in after_stop[:after_stop.index("// 4.35.0: Check in")] for k in ('Check in', 'Mark completed', 'Cancel session', 'No-show'))
             and '.accessibilityAction { announceRowActions() }' in row_fn,
             'Review 4: Check in, Mark completed, Cancel session and No-show are buttons after the row\'s one VoiceOver stop, each naming the session, also on the rotor; the row\'s double-tap only says how to reach them')
after_links = after_stop[after_stop.index("// 4.35.0: the row's links, also after its one VoiceOver stop"):]
static_check(all(k not in summary_stop for k in ('Link("Join online"', 'Link(destination: url)', 'NavigationLink('))
             and 'Link("Join online", destination: url)' in after_links and '.accessibilityLabel("Join \\(name) online")' in after_links
             and 'Link(destination: url) { Text("\\(location), directions")' in after_links
             and '.accessibilityLabel("Directions to \\(location), for the \\(name)")' in after_links
             and 'OpenButton(value: ScheduleRoute.client(cid))' in after_links
             and ".accessibilityLabel(\"Open \\(session.client)'s record, from the \\(name)\")" in after_links
             and all(k in after_stop[:after_stop.index("// 4.35.0: the row's links")] for k in ('Button("Join online")', 'Button("Directions to \\(location)")', "Button(\"Open \\(session.client)'s record\")")),
             'Review 4: Join online, Directions and Open the client\'s record are links after the row\'s one VoiceOver stop, each naming the session, and stay on the rotor')
# Review items 5-12.
static_check('cacheKey: f.who.map { "clients-who-\\($0)" } ?? "clients")' in clients_list and 'if q.isEmpty && !f.narrows {' in clients_list,
             'Review 5: a chosen caseload has its own saved copy, shown with no signal')
static_check('.interactiveDismissDisabled(busy || hasChanges)' in fu_sheet and '.interactiveDismissDisabled(busy || hasChanges)' in offer_sheet
             and '|| !Calendar.current.isDate(day, inSameDayAs: openedDay)' in group_sheet and 'from: time) != Calendar.current.dateComponents' in group_sheet,
             'Review 6: unsaved follow-up checks and offers are not lost to a swipe; a changed group date or time counts as a change')
static_check('notes.trimmingCharacters(in: .whitespacesAndNewlines).unicodeScalars.count > 1000' in fu_sheet
             and '"Notes are too long (1,000 characters maximum)."' in fu_sheet
             and 'if let text = refusedFields["notes"] { showFormError(text, in: &self.error, field: "Notes") }' in fu_sheet,
             'Review 7: follow-up notes are counted as the server counts them, with its sentence, and errors.notes is tied to Notes')
static_check('"^([0-9]+\\\\.?[0-9]*|\\\\.[0-9]+)$"' in attend_sheet and 'is_numeric($raw)' in (root / 'public/inc/session_group.php').read_text(),
             'Review 8: the group hours accept what the server\'s session_group_hours_input accepts (".5", "3.125")')
static_check('Calendar.current.startOfDay(for: APIDate.parseDay(APIDate.dayCentral(Date())) ?? Date())' in edit_sheet
             and 'allowsEmpty: true, earliest: Self.serverToday, note: "On Hold only")' in edit_sheet,
             'Review 9: the earliest return date is the server\'s today')
static_check('FormOptions.has("vision_statuses") ? FormOptions.list("vision_statuses", []) : []' in edit_sheet
             and 'visionStatus.isEmpty || list.contains(visionStatus) ? list : list + [visionStatus]' in edit_sheet
             and 'static func has(_ name: String) -> Bool' in api_swift,
             'Review 10: vision choices wait for the organisation\'s list and always keep the client\'s current value')
probe_fn = between(schedule_swift, '    private func probeGroups() async {', '\n    }\n')
static_check('Self.supportsGroups(serverVersion: api.serverVersion)' in probe_fn
             and 'catch APIError.server(let message) where message == "Unknown action." {\n            groupSupported = false' in probe_fn
             and probe_fn.count('groupSupported = false') == 1
             and 'private var groupsOffered: Bool { groupSupported != false }' in schedule_swift
             and 'return major > 4 || (major == 4 && minor >= 35)' in schedule_swift,
             'Review 11: the group buttons hide only for a server before 4.35 (its release, or "Unknown action."), never after another failure')
static_check('showFormError(Self.warningsBanner, in: &self.error)' in group_submit
             and 'Check the warnings below, then turn on the approval and tap Schedule group session again.' in group_sheet
             and 'message + " To book it anyway' not in group_submit,
             'Review 12: the group warnings are read once, in their section; the banner points to them')
# Parity decisions.
static_check(re.search(r'Text\("Yes"\)\.tag\("yes"\)\s*Text\("No"\)\.tag\("no"\)\s*Text\("Not asked"\)\.tag\(""\)', fu_sheet)
             and 'Save the \\(label) for \\(client)? It cannot be recorded again.' in fu_sheet
             and 'Self.surveyQuestion(client: clientName, byPhone: state.byPhone)' in after_section
             and '(byPhone ? " They prefer phone or post' in after_section
             and '"Offer \\(times.count == 1 ? "this time" : "these times") to \\(client): \\(times.map(formatDateTime).joined(separator: "; "))? They choose one in their portal."' in offer_sheet
             and 'Button("Offer these times") { Task { await submit() } }' in offer_sheet and 'Button("Not yet", role: .cancel)' in offer_sheet,
             'Parity: follow-up answers Yes, No, Not asked; the follow-up, survey and offer questions as the Android app asks them')
clients_php = (root / 'public/clients.php').read_text()
static_check('matching clients, in name order. Search by name or narrow the filters to find the rest.' in clients_php
             and 'Showing the first \\(shown) of \\(websiteNumber(all)) matching clients, in name order. Search by name or narrow the filters to find the rest.' in clients_list
             and '[!f.status.isEmpty, !who.isEmpty,' in clients_list
             and 'weekly series? The client is sent a calendar cancellation.' in schedule_swift
             and "weekly series? The client is sent a calendar cancellation." in (root / 'public/schedule.php').read_text(),
             'Parity: the "first N" line is clients.php\'s sentence; the badge counts any caseload but Everyone\'s; cancel-series asks as the website')
schedule_php = (root / 'public/schedule.php').read_text()
static_check(all(label in schedule_php for label in ('Group session instructor', 'Group session date', 'Group session start time',
                                                    'Group session duration (hours)', 'Group session location', 'Group session notes',
                                                    'Group session is remote / telepractice', 'Schedule group session'))
             and all(label in group_sheet for label in ('Picker("Group session instructor"', 'TypedDateField("Group session date", date: $day, entries: typed, required: true, errorName: "Date")',
                                                       'TypedTimeField("Group session start time", date: $time, entries: typed, required: true, errorName: "Start time")', 'label: "Group session duration (hours) (required)"',
                                                       'label: "Group session location"', 'label: "Group session notes"',
                                                       'Toggle("Group session is remote / telepractice"', '"Schedule group session"'))
             and "old_in('g_time', '10:00')" in schedule_php and 'bySettingHour: 10, minute: 0' in group_sheet,
             'Parity: the group form uses schedule.php\'s labels, button and 10:00 start')
client_php = (root / 'public/client.php').read_text()
static_check(all(l in client_php for l in ('Primary focus / tech recommended', 'Assessment summary', 'Record a tech assessment', 'maxlength="2000"'))
             and 'Picker("Primary focus / tech recommended"' in assess_sheet and 'label: "Assessment summary"' in assess_sheet
             and 'Label("Record a tech assessment"' in edit_sheet
             and 'comments.unicodeScalars.count > 2000' in phone_sheet,
             'Parity: tech assessment labels are client.php\'s; phone survey comments are limited to 2000 characters as the website')
static_check('if message.hasPrefix("IPE amendment date") { return "IPE amended on" }' in edit_sheet
             and 'message.hasPrefix("The date of birth")' in edit_sheet
             and re.search(r'\.onValueChange\(of: \[name, dob, phone, email\]\) \{ _ in\s*if duplicateRefused \{ duplicateRefused = false; notDuplicate = false \}', edit_sheet),
             'P3/P4: IPE amendment and date-of-birth refusals are tied to their fields; changing the details resets "This is a different person"')
static_check('Button { Task { await loadForm() } }' in report_sheet and '.disabled(busy || !formLoaded || formLoadFailed)' in report_sheet,
             'P35: a report form that fails to load (not an older server) offers Try again and sends nothing meanwhile')
static_check('status409 = (reply["changed"] as? Bool) == true' in invoices_swift and 'contains("no longer a draft")' not in invoices_swift
             and 'dateRefused = fields["submitted_on"] != nil' in invoices_swift,
             'P41: a draft changed meanwhile is told by changed:true; the date error by its key, the words only as a fallback')
reservation_sheet = equipment_swift[equipment_swift.index('struct ReservationSheet: View {'):]
static_check('if hasUntil && hasFrom && APIDate.day(until) < APIDate.day(from) {' in reservation_sheet and 'Needed until: choose the day' in reservation_sheet,
             'P38: Needed until before Needed from is refused on the phone, tied to Needed until')

# 4.36.0: the daily workspace and safety in the iPhone app (plan-4360, IPHONE parts of R1-R26;
# static). Each check reads the request the app sends and the reply keys it reads, and that the
# server files send and read the same keys.
def php(path):
    p = root / 'public' / path
    return p.read_text() if p.exists() else ''


def no_hint(text):
    return '.accessibilityHint(' not in text


def php_case(text, name):
    """One `case 'name':` block of a PHP switch, up to the next case at the same indentation."""
    m = re.search(r"\n([ \t]*)case '%s':" % re.escape(name), text)
    if not m:
        return ''
    rest = text[m.end():]
    nxt = re.search(r"\n%s(?:case '|default:)" % re.escape(m.group(1)), rest)
    return text[m.start():m.end() + (nxt.start() if nxt else len(rest))]


def php_function(text, name):
    """The body of a PHP function, from its signature to the closing brace at the start of a line."""
    i = text.find('function %s(' % name)
    return text[i:text.index('\n}\n', i) + 3] if i >= 0 else ''


def swift_func(text, signature):
    """A Swift function from its signature to its closing brace at the signature's indentation."""
    i = text.index(signature)
    indent = text[text.rindex('\n', 0, i) + 1:i]
    indent = indent[:len(indent) - len(indent.lstrip())]
    return text[i:text.index('\n' + indent + '}\n', i) + len(indent) + 2]


def announced_once(fn):
    """The function says its result once: one announce call (errors go through showFormError)."""
    return len(re.findall(r'\bannounce(?:AfterDismiss)?\(', fn)) == 1


def outside_one_stop(fn, element_open, buttons):
    """`buttons` sit after the block that carries .accessibilityElement (the row's one stop), at
    the same nesting level, and none is inside it (read from the indentation, not text order)."""
    lines = fn.split('\n')
    start = next(i for i, l in enumerate(lines) if element_open in l)
    indent = len(lines[start]) - len(lines[start].lstrip())
    close = next(i for i in range(start + 1, len(lines)) if lines[i].strip() == '}' and len(lines[i]) - len(lines[i].lstrip()) == indent)
    inner = '\n'.join(lines[start + 1:close])
    chain_end = close + 1
    while chain_end < len(lines) and (lines[chain_end].strip().startswith('.') or lines[chain_end].strip().startswith('//')
                                      or len(lines[chain_end]) - len(lines[chain_end].lstrip()) > indent):
        chain_end += 1
    chain = '\n'.join(lines[close:chain_end])
    after = '\n'.join(lines[chain_end:])
    return ('.accessibilityElement(' in chain and 'Button(' not in inner
            and all(b in after for b in buttons))


def model_keys(text, struct):
    """The CodingKeys cases of a top-level struct (private or not), or its stored `let`/`var`
    names when it has no CodingKeys (a synthesized Decodable)."""
    m = re.search(r'\n(?:private )?struct %s: [^\n]*\{\n(.*?)\n\}\n' % re.escape(struct), text, re.S)
    if not m:
        return set()
    body = m.group(1)
    ck = re.search(r'enum CodingKeys: String, CodingKey \{\s*((?:case [^\n]*\n?\s*)+)\}', body)
    if ck:
        return set(k.strip() for k in re.sub(r'\bcase\b', ',', ck.group(1)).replace('\n', ' ').split(',') if k.strip())
    return set(re.findall(r'(?:let|var) (\w+):', body))


api_account_php = php('inc/api_account.php')
api_436_php = php('inc/api_436.php')
records_privacy_php = php('inc/records_privacy.php')
account_swift = swift_sources['AccountView.swift']
incidents_swift = swift_sources['IncidentsView.swift']
dashboard_swift = swift_sources['DashboardView.swift']
tasks_swift = swift_sources['TasksView.swift']
alerts_swift = swift_sources['NotificationsView.swift']
messages_swift = swift_sources['MessagesView.swift']
followups_swift = swift_sources['FollowupsView.swift']
compliance_swift = swift_sources['ComplianceView.swift']
login_swift = swift_sources['LoginView.swift']
agreements_swift = swift_sources['AgreementsView.swift']
training_swift = swift_sources['TrainingView.swift']
search_swift = swift_sources['SearchView.swift']

# R1: phones signed in to the app.
phones = between(account_swift, '@ViewBuilder private func phonesSection(', '} header: { sectionHeader("Phones and Macs signed in to the app") }\n        }\n    }')
device_action = swift_func(account_swift, 'private func deviceAction(_ device: AppDevice, lost: Bool) async {')
lost_sheet = between(account_swift, 'private struct ReportLostSheet: View {', '\n}\n')
lost_report = swift_func(lost_sheet, 'private func report() async {')
device_case = php_case(api_account_php, 'device_action')
devices_fn = php_function(api_436_php + api_account_php, 'api_account_devices')
static_check('try await api.call("app_devices")' in account_swift
             and 'var body: [String: Any] = ["device_id": device.id, "lost": lost]' in device_action and 'password' not in device_action
             and 'body["idem_key"] = deviceIdem.key(for: body)' in device_action
             and 'try await api.call("device_action", method: "POST", body: body)' in device_action
             and 'deviceAction(device, lost: false)' in account_swift and 'deviceAction(device, lost: true)' not in account_swift
             and model_keys(account_swift, 'AppDevice') >= {'id', 'name', 'text', 'thisPhone', 'canSignOut', 'canReportLost'}
             and sends(devices_fn, 'id', 'name', 'text', 'this_phone', 'can_sign_out', 'can_report_lost')
             and sends(php_case(api_account_php, 'app_devices'), 'intro', 'devices') and sends(device_case, 'lost', 'message', 'devices')
             and 'app_device_action(' in device_case and 'function app_device_line(' in records_privacy_php,
             'R1: app_devices and device_action are sent and read as those actions answer; plain sign-out sends no password')
static_check('var body: [String: Any] = ["device_id": device.id, "lost": true]' in lost_report
             and lost_report.index('body["idem_key"] = idem.key(for: body)') < lost_report.index('body["password"] = password')
             and lost_report.index('body["password"] = password') < lost_report.index('password = ""') < lost_report.index('try await api.call("device_action"')
             and '"Enter your password to confirm this change. Nothing was changed."' in lost_report
             and '@AppStorage' not in lost_sheet and 'DraftStore' not in lost_sheet
             and 'try await api.call("device_action", method: "POST", body: body, refusal:' in lost_report
             and 'refusedFields["password"] ?? message' in lost_report and 'field: refusedFields["password"] != nil ? "Your password" : nil' in lost_report
             and 'SecureCaptionedField(label: "Your password (required)", text: $password, content: .password)' in lost_sheet
             and '.errorField("Your password")' in lost_sheet and no_hint(lost_sheet)
             and re.search(r"if \(\$lost\) \{\s*\$pwErr = api_account_reauth\(\$userId, \$input\['password'\]", device_case)
             and "'password' => $pwErr" in device_case,
             'R1: Report lost and wipe sends the account password (never kept, not in the retry key), and its refusal is said on that field')
static_check(re.search(r'canSignOut = !thisPhone && ', account_swift) and re.search(r'canReportLost = !thisPhone && ', account_swift)
             and device_case.index("$devId === (int)$tok['id']") < device_case.index('app_device_action(')
             and ('This is the phone you are using. Use Sign out to sign out of it.' in device_case
                  or "app_device_noun($tok) . ' you are using. Use Sign out to sign out of it.'" in device_case)
             and "'can_sign_out' => !$this_phone" in devices_fn and "'can_report_lost' => !$this_phone" in devices_fn,
             'R1: the phone in use is never offered Sign out or Report lost (app and server), and the server refuses it before acting')
static_check(all(t in account_swift for t in ('"Phones and Macs signed in to the app"', 'Button("Sign out \\(device.name)")',
                                              'Button("Report lost and wipe \\(device.name)", role: .destructive)',
                                              '"Sign \\($0.name) out of the app?"', 'Button("Sign it out", role: .destructive)',
                                              '"Whoever uses it has to sign in again. Entries not yet sent from it stay on it."',
                                              'Text("Report \\(device.name) lost?")', 'Text(busy ? "Reporting…" : "Report lost and wipe")',
                                              'Entries not yet sent are lost.', '"Not signed in to the mobile app on any phone."',
                                              'Text("Phones and Macs signed in to the app: \\(s.appSessions)")',
                                              'Button("Report a privacy incident for \\(lostDeviceName)")',
                                              'PrivacyIncidentPrefill(kind: "Lost or stolen device", what: "\\(lostDeviceName) was lost or stolen.")'))
             and no_hint(phones) and '.accessibilityActions' not in phones
             and outside_one_stop(phones, 'VStack(alignment: .leading, spacing: 2) {', ['Button("Sign out \\(device.name)")', 'Button("Report lost and wipe \\(device.name)"']),
             'R1: the phones section reads as the website (the count on an older server); each phone\'s buttons are outside its one stop, none rotor-only')
static_check(announced_once(device_action) and 'announceAfterDismiss(message)' in account_swift and 'announce(' not in lost_report,
             'R1: a phone\'s sign-out or lost report is said once')

# R2: report a privacy incident.
privacy_sheet = between(incidents_swift, 'struct PrivacyIncidentSheet: View {', '\n}\n')
privacy_save = between(privacy_sheet, 'private func save() async {', '\n    }\n')
static_check('try await api.call("privacy_incident_choices")' in privacy_sheet
             and all(k in privacy_save for k in ('"kind": kind', '"discovered_on": APIDate.day(discovered)',
                                                  '"occurred_on": knowsOccurred ? APIDate.day(occurred) : ""', '"client_id": clientId ?? 0',
                                                  '"description": description', '"info_involved": involved', 'body["idem_key"] = idem.key(for: body)'))
             and 'try await api.call("report_privacy_incident", method: "POST", body: body, refusal:' in privacy_save
             and all(k in privacy_save for k in ('"kind": "Kind"', '"discovered_on": "Date discovered"', '"occurred_on": "Date it happened"',
                                                  '"client_id": "Client affected"', '"description": "What happened"', '"info_involved": "Information involved"'))
             and "'report_privacy_incident' => 'clients'" in api_436_php
             and sends(php_case(api_436_php, 'privacy_incident_choices'), 'kinds', 'clients')
             and sends(php_case(api_436_php, 'report_privacy_incident'), 'notice_deadline', 'message')
             and all("'%s'" % k in php_case(api_436_php, 'report_privacy_incident') for k in ('kind', 'discovered_on', 'occurred_on', 'description', 'info_involved', 'client_id'))
             and 'privacy_incident_report(' in php('privacy_incidents.php'),
             'R2: the privacy incident report sends the website\'s fields and ties each refusal to its field')
static_check(all(t in incidents_swift for t in ('"Report a privacy incident"', '"Kind (required)"', 'Text("Choose a kind").tag("")',
                                                'TypedDateField("Date discovered", date: $discovered, entries: typed, required: true, latest: Date())',
                                                'TypedDateField("Date it happened", day: .typedDay(on: $knowsOccurred, $occurred), entries: typed,',
                                                'title: "Client affected, if one", noneLabel: "None"',
                                                'label: "What happened (required)"', 'label: "Information involved"', '"Report incident"',
                                                'An administrator assesses it.', '"Choose what kind of incident it is."', '"Describe what happened."',
                                                '"What happened is too long (5,000 characters maximum)."',
                                                '"Keep the information involved to 500 characters or fewer."'))
             and no_hint(privacy_sheet) and "'Choose what kind of incident it is.'" in records_privacy_php
             and 'if hasTypedText { confirmingDiscard = true } else { dismiss() }' in privacy_sheet
             and '.interactiveDismissDisabled(busy || hasTypedText)' in privacy_sheet
             and '"Discard this privacy incident report? What you typed will be lost."' in privacy_sheet,
             'R2: the privacy incident form has the website\'s fields, order and sentences, with no hint')

# R3: mobile number and alert emails.
mobile = between(account_swift, '@ViewBuilder private func mobileSection(', '} header: { sectionHeader("How alerts reach you") }')
alert_save = between(account_swift, 'private func saveAlertSettings(_ body: [String: Any]) async {', '\n    }\n')
static_check('saveAlertSettings(["mobile": mobileText.trimmingCharacters(in: .whitespacesAndNewlines),' in mobile
             and '"alert_sms": s.smsEnabled == true && alertSmsOn])' in mobile
             and 'saveAlertSettings(["alert_email": alertEmailChoice])' in mobile
             and 'try await api.call("save_alert_settings", method: "POST", body: body, refusal:' in alert_save
             and 'refusedFields["mobile"] != nil ? "Mobile number"' in alert_save and 'refusedFields["alert_email"] != nil ? "Email me about alerts"' in alert_save
             and model_keys(account_swift, 'AccountSummary') >= {'mobile', 'alertSms', 'smsEnabled', 'alertEmail', 'alertEmailChoices', 'calendar', 'meetings'}
             and sends(php_function(api_account_php, 'api_account_alert_fields'), 'mobile', 'alert_sms', 'sms_enabled', 'alert_email')
             and "'alert_email_choices' =>" in php_case(api_account_php, 'account')
             and sends(php_case(api_account_php, 'save_alert_settings'), 'message', 'mobile', 'alert_sms', 'alert_email')
             and "array_key_exists('mobile', $input)" in php_case(api_account_php, 'save_alert_settings')
             and "array_key_exists('alert_email', $input)" in php_case(api_account_php, 'save_alert_settings')
             and "'save_alert_settings'" in api_account_php
             and 'api_account_reauth(' not in between(api_account_php, "case 'save_alert_settings': {", "\n    }\n")
             and 'account_mobile_save(' in php('account.php') and 'account_alert_email_save(' in php('account.php'),
             'R3: save_alert_settings sends only the part saved, with no password, and its refusals are tied to the field')
load_fn = swift_func(account_swift, 'private func load() async {')
static_check('if !alertFieldsSeeded {' in load_fn and 'if body["mobile"] != nil {' in alert_save
             and 'if body["alert_email"] != nil { alertEmailChoice' in alert_save and announced_once(alert_save)
             and 'if let mobileMessage { Text(mobileMessage) }' in account_swift and 'if let alertEmailMessage { Text(alertEmailMessage) }' in account_swift,
             'R3: a reload never replaces what is being typed; a save resets only its own part, and its result is shown and said once')
static_check(all(t in mobile for t in ('"Your mobile number"', 'label: "Mobile number (optional; for urgent alerts by text and test texts)"',
                                       '"Text me when an urgent alert comes in (at most one text every 15 minutes, never with client details)"',
                                       '"Save mobile number"', 'Picker("Email me about alerts"', '"Save alert emails"', '.textContentType(.telephoneNumber)'))
             and '("now", "Urgent ones at once, and daily"), ("daily", "Once a day"), ("off", "Never")' in account_swift
             and no_hint(mobile) and '.onChange' not in mobile and '.onValueChange' not in mobile,
             'R3: the mobile and alert sections use the website\'s labels, a quiet picker and no hint')

# R5: calendar and online meetings, read-only.
connections = between(account_swift, '@ViewBuilder private func connectionsSection(', '} header: { sectionHeader("Calendar and online meetings") }')
body_order = between(account_swift, 'accountSection(summary)\n', 'passkeySection(summary)')
static_check([l.strip() for l in body_order.split('\n') if l.strip() and not l.strip().startswith('//')][1:] ==
             ['passwordSection(summary)', 'twoStepSection(summary)', 'mobileSection(summary)', 'alertEmailSection(summary)',
              'if summary.canSchedule { calendarSection(summary) }', 'connectionsSection(summary)', 'availabilitySection',
              'phonesSection(summary)', 'passkeySection(summary)'],
             'Parity: My account sections follow account.php top to bottom')
static_check('let rows = (s.meetings ?? []).map(\\.text) + (s.calendar.map { [$0.text] } ?? [])' in connections
             and '"account.php#calendar-h"' in connections and '"account.php#meetings-h"' in connections and 'hint: nil' in connections
             and 'text' in model_keys(account_swift, 'AccountCalendarStatus') and 'text' in model_keys(account_swift, 'AccountMeetingStatus')
             and sends(php('inc/account_actions.php'), 'calendar', 'meetings', 'text', 'provider', 'state')
             and 'account_connections(' in php('account.php'),
             'R5: Calendar and online meetings shows the server\'s sentences and links to the website')

# R6: My availability.
availability = between(account_swift, 'struct AvailabilityView: View {', '\n}\n')
avail_add = between(availability, 'private func add() async {', '\n    }\n')
static_check('try await api.call("availability")' in availability
             and '["weekday": weekday, "from": hhmm(from), "to": hhmm(to), "mode": mode,' in avail_add
             and '"location": inPerson ? location.trimmingCharacters(in: .whitespacesAndNewlines) : ""' in avail_add
             and 'body["idem_key"] = idem.key(for: body)' in avail_add and 'f.dateFormat = "HH:mm"' in availability
             and 'try await api.call("add_availability", method: "POST", body: body, refusal:' in avail_add
             and '["weekday": "Day", "from": "From", "to": "To", "location": "Where"]' in avail_add
             and 'try await api.call("remove_availability", method: "POST", body: ["id": block.id])' in availability
             and sends(php_case(api_436_php, 'availability'), 'intro', 'hours', 'days')
             and sends(php_case(api_436_php, 'add_availability'), 'message', 'hours') and sends(php_case(api_436_php, 'remove_availability'), 'message', 'hours')
             and sends(php_function(api_436_php, 'api_436_hours'), 'id', 'text')
             and all("'%s'" % k in php_case(api_436_php, 'add_availability') for k in ('weekday', 'from', 'to', 'mode', 'location'))
             and "'availability_add_for(" not in availability and 'availability_add_for(' in php('availability.php') and 'availability_remove(' in php('availability.php'),
             'R6: availability, add_availability (HH:mm times, retry key) and remove_availability are sent as the server reads them')
static_check(all(t in availability for t in ('Picker("Day"', 'TypedTimeField("From", date: $from, entries: typed)', 'TypedTimeField("To", date: $to, entries: typed)', 'Picker("How"', 'Text("Online").tag("online")',
                                             'Text("In person").tag("in_person")', 'label: "Where, for in person (required)"', '"Add these hours"',
                                             'AvailabilityView.time(9)', 'AvailabilityView.time(12)', 'if let result { Section { Text(result) } }',
                                             '"Hours (\\(hours.count))"', 'Text("None yet.")', 'Button("Remove \\(block.text)", role: .destructive)',
                                             '"Remove \\($0.text)?"', 'Button("Keep them", role: .cancel)', '"Sessions already booked in them stay booked."',
                                             '.navigationTitle("My availability")'))
             and 'NavigationLink { AvailabilityView() } label: { Text("My availability") }' in account_swift and no_hint(availability),
             'R6: My availability has the website\'s fields, steps and confirmation')
static_check(announced_once(swift_func(availability, 'private func add() async {')) and announced_once(swift_func(availability, 'private func remove(_ block: AvailabilityBlock) async {'))
             and 'hhmm(from)' in avail_add and 'from = ' not in avail_add,
             'R6: adding or removing hours is said once and shown; From and To stay as chosen after adding')

# R7: sign-in help.
api_auth_at = api_php.index('Authentication for everything else') if 'Authentication for everything else' in api_php else -1
static_check('parts.queryItems = [URLQueryItem(name: "action", value: "sign_in_options")]' in login_swift
             and 'struct SignInOptions: Decodable {\n            let ok: Bool; let microsoft: Bool' in login_swift
             and 'microsoftOnWebsite = options?.ok == true && options?.microsoft == true' in login_swift
             and 'Authorization' not in swift_func(login_swift, 'private func loadSignInOptions() async {')
             and '"Signed in with Microsoft on the website? Set a password with Forgot your password first."' in login_swift
             and "'sign_in_options'" in api_php and 0 <= api_php.index("'sign_in_options'") < api_auth_at
             and "'microsoft' =>" in api_php
             and '"This server does not offer privacy incident reports from the app yet."' in incidents_swift
             and '"This server does not offer My availability in the app yet. Use My availability on the website."' in account_swift
             and all(t in tasks_swift for t in ('"overdue": "overdue"', '"today": "due today"', '"week": "due in the next 7 days"', '"none": "with no due date"'))
             and '.task(id: serverAddress) {' in login_swift and 'API.apiURL(fromAddress: serverAddress)' in login_swift,
             'R7: the sign-in step asks sign_in_options (before the token check) and tells a Microsoft user how to get a password')

# R9-R12: dashboard.
# The dashboard case adds its 4.36.0 parts from api_dashboard_436() (api.php), read here with it.
dashboard_case = api_case('dashboard') + (between(api_php, 'function api_dashboard_436(', '\n}\n')
                                          if 'function api_dashboard_436(' in api_php and 'api_dashboard_436(' in api_case('dashboard') else '')
static_check(model_keys(api_swift, 'DashboardData') >= {'today', 'todayHeading', 'tasks', 'weekText', 'agreementsNeeded', 'trainingNeeded', 'credentialsDue'}
             and model_keys(api_swift, 'DashboardTodayItem') >= {'kind', 'count', 'text', 'sessions'}
             and model_keys(api_swift, 'DashboardTasks') >= {'items', 'total', 'heading'} and 'line' in model_keys(api_swift, 'DashboardTask')
             and 'clientId' in model_keys(api_swift, 'ExpiringTrack')
             and sends(dashboard_case, 'today', 'today_heading', 'tasks', 'week_text', 'agreements_needed', 'training_needed', 'credentials_due',
                       'kind', 'count', 'text', 'sessions', 'items', 'total', 'heading', 'line', 'name', 'words')
             and 'c.id AS client_id' in dashboard_case
             and 'dashboard_today(' in dashboard_case and 'dashboard_my_tasks(' in dashboard_case
             and 'dashboard_today(' in php('index.php') and 'dashboard_my_tasks(' in php('index.php'),
             'R9-R12: the dashboard reads today, today_heading, tasks, week_text, the banners and client_id as the server sends them')
static_check(all(t in dashboard_swift for t in ('TasksView(due: "overdue")', 'TasksView(due: "today")', 'case "sessions":', 'case "messages":',
                                                'case "followups":', 'case "portal_requests":', 'Text("Nothing due today.")', '"Open the task list"',
                                                'data.weekText', 'credentialsDue', 'SectionLink("agreements") { AgreementsView() } label: { dashboardRow("My agreements") }',
                                                'SectionLink("training") { TrainingView() } label: { dashboardRow("My training") }',
                                                '"A credential to renew"', '"\\(creds.count) credentials to renew"', '"Please read it and answer the questions."',
                                                '"An agreement to sign"', '"\\(n) agreements to sign"', '"Please read and sign it."', '"Please read and sign them."',
                                                '"Training to take"', '"\\(n) trainings to take"', 'list.map { $0.name + ", " + $0.words }.joined(separator: "; ") + "."',
                                                'if let clientId = track.clientId, clientId > 0 {'))
             and not re.search(r'NavigationLink \{ AgreementsView\(\) \} label: \{\s*Text\("Client records open once you finish', dashboard_swift),
             'R9-R12: Today, My tasks, Your week and the banners open their screens; the hold banner is words plus two links; expiring rows open the client')
index_php = php('index.php')
static_check(all(t in index_php for t in ("'A credential to renew'", "' credentials to renew'", "'Training to take'", "' trainings to take'",
                                          'Please read it and answer the questions.', "'An agreement to sign'", "' agreements to sign'", 'Please read and sign')),
             'R11: the banner headings and sentences are index.php\'s')

# R13-R15: tasks.
row_buttons = between(tasks_swift, '@ViewBuilder private func rowButtonList(_ task: TaskItem) -> some View {', '\n    }\n')
rotor_part = between(tasks_swift, '.accessibilityActions {\n                if !queuedTasks.contains(task.id) {', '\n            }\n')
bulk = between(tasks_swift, 'struct BulkCompleteSheet: View {', '\n}\n')
static_check('if wantsDue != "any" { query["due"] = wantsDue }' in tasks_swift and 'Picker("Filter: due date", selection: $due)' in tasks_swift
             and all(l in tasks_swift for l in ('("any", "Any due date")', '("overdue", "Overdue")', '("today", "Due today (open)")',
                                                 '("week", "Next 7 days (open)")', '("none", "No due date")'))
             and '"Showing the first 300 matches. Narrow your filters to find more specific tasks."' in tasks_swift
             and '"No tasks match these filters."' in tasks_swift
             and all("'%s'" % v in php('inc/task_filters.php') for v in ('overdue', 'today', 'week', 'none')),
             'R13: the due filter sends the website\'s values (task_filters) with its labels and sentences')
row_fn = swift_func(tasks_swift, '@ViewBuilder private func row(_ task: TaskItem) -> some View {')
static_check(all('Button("%s"' % b in row_buttons for b in ('Open client record', 'Open referral', 'Edit', 'Delete'))
             and outside_one_stop(row_fn, '            VStack(alignment: .leading, spacing: 4) {', ['rowButtons(task)'])
             and 'Button("Open referral")' in rotor_part and 'Button("Open client record")' in rotor_part
             and tasks_swift.index('rowButtons(task)') > tasks_swift.index('.accessibilityActions {\n                if !queuedTasks'),
             'R14: Open client record, Open referral, Edit and Delete are visible buttons outside the row\'s one stop (and on the rotor)')
static_check('try await api.call("delete_task", method: "POST", body: ["id": task.id])' in tasks_swift
             and '"Delete the task “\\($0.title)” permanently?"' in tasks_swift and 'Button("Keep it", role: .cancel)' in tasks_swift
             and 'var body: [String: Any] = ["task_ids": chosenIds]' in bulk
             and 'private var chosenIds: [Int] { tasks.map(\\.id).filter { chosen.contains($0) } }' in bulk
             and '@State private var tasks: [TaskItem]' in bulk and '_tasks = State(initialValue: tasks)' in bulk
             and 'bulkTasks = openShown' in tasks_swift and 'BulkCompleteSheet(tasks: bulkTasks,' in tasks_swift
             and 'tasks = await reload()' in bulk and 'if tasks.isEmpty { Text("No open tasks.") }' in bulk
             and 'body["idem_key"] = idem.key(for: body)' in bulk and 'try await api.call("complete_tasks", method: "POST", body: body)' in bulk
             and '"Complete the chosen tasks (\\(chosenIds.count))"' in bulk and '"Nothing was completed: choose at least one open task."' in bulk
             and 'Text("Open tasks")' in bulk and '.navigationTitle("Complete several tasks")' in bulk
             and 'canDelete' in tasks_swift and sends(php_case(api_parity_php, 'tasks'), 'can_delete')
             and sends(php_case(api_436_php, 'complete_tasks'), 'completed', 'message') and "$input['task_ids']" in php_case(api_436_php, 'complete_tasks')
             and "$input['id']" in php_case(api_436_php, 'delete_task')
             and announced_once(swift_func(tasks_swift, 'private func delete(_ task: TaskItem) async {'))
             and re.search(r"API_ARRAY_INPUT_KEYS[^;]*'task_ids'", api_php)
             and 'task_delete(' in php('tasks.php') and 'tasks_bulk_done(' in php('tasks.php'),
             'R15: delete_task (asked first) and complete_tasks (task_ids, retry key) are sent as the server reads them; the choices are fixed while the sheet is open')

# R16-R17: alerts.
static_check(all(t in alerts_swift for t in ('case "followups.php":', 'case "schedule.php":', 'return .thread(id, query["channel"] == "counselor" ? "counselor" : "client")',
                                             'return .tasks(query["due"] ?? "any")', 'case .tasks(let due): TasksView(due: due)',
                                             'return .referrals', 'case .referrals: ReferralsView()')),
             'R16: alerts open follow-ups, the schedule, one conversation and the filtered task list, as Android does')
static_check('try await api.call("mark_notifications_unread", method: "POST",' in alerts_swift
             and 'body: ["ids": offer.undo.ids, "stamp": offer.undo.stamp]' in alerts_swift
             and 'undo' in model_keys(alerts_swift, 'AlertsMarked') and 'just marked read as unread again' in alerts_swift
             and 'Date().timeIntervalSince(madeAt) < AlertsUndoOffer.lifetime' in alerts_swift
             and sends(php_case(api_parity_php, 'mark_notifications_read'), 'undo', 'ids', 'stamp', 'count')
             and sends(php_case(api_parity_php, 'mark_notifications_unread'), 'restored', 'message')
             and "$input['stamp']" in php_case(api_parity_php, 'mark_notifications_unread') and "$input['ids']" in php_case(api_parity_php, 'mark_notifications_unread')
             and 'alerts_mark_read(' in php('notifications.php') and 'alerts_undo(' in php('notifications.php'),
             'R17: the undo sends the batch\'s ids and stamp from the server\'s undo, for 15 minutes')
static_check('static let lifetime: TimeInterval = 15 * 60' in alerts_swift and '.task(id: undoOffer?.madeAt) {' in alerts_swift
             and 'try? await Task.sleep(nanoseconds: UInt64(offer.secondsLeft * 1_000_000_000))' in alerts_swift
             and 'if phase == .active, let offer = undoOffer, !offer.stillOffered { undoOffer = nil }' in alerts_swift
             and 'if let undoOffer, undoOffer.stillOffered {' in alerts_swift
             and announced_once(swift_func(alerts_swift, 'private func undoMarkRead(_ offer: AlertsUndoOffer) async {')),
             'R17: the undo button goes at 15 minutes (a timer, and a check on returning to the app); its result is said once')

# R18-R19: messages.
static_check({'lastBody', 'lastSenderLabel'} <= model_keys(messages_swift, 'MessageThreadSummary')
             and {'total', 'unreadTotal'} <= model_keys(messages_swift, 'MessageThreadSummaries')
             and 'unread first, then the most recent' in messages_swift and '"\\(unreadTotal) unread."' in messages_swift
             and sends(api_case('message_threads'), 'last_body', 'last_sender_label', 'total', 'unread_total')
             and '$totalUnread ?> unread.' in php('messages.php'),
             'R18: the conversation list reads the preview and totals the server sends')
static_check('noticed' in model_keys(messages_swift, 'PostMessageResponse')
             and '" They were emailed that a message is waiting."' in messages_swift
             and 'counselorUnconfirmed' in api_swift and 'r.counselorUnconfirmed == true' in messages_swift
             and sends(api_case('post_message'), 'noticed') and sends(api_case('message_thread'), 'counselor_unconfirmed', 'counselor_unconfirmed_text'),
             'R19: a sent message says they were emailed; the counselor-unconfirmed sentence shows before typing')

# R20: device follow-ups.
static_check(all(t in followups_swift for t in ('"Due now"', '"Upcoming"', '"Flagged abandoned"', 'answered yes or no', 'f.outcome',
                                                '"Recently recorded (\\(d.recent.count))"', '"\\(f.clientName), \\(f.equipmentName), \\(f.intervalDays)-day: \\(outcome)"'))
             and {'clientReported', 'outcome'} <= model_keys(api_swift, 'Followup')
             and 'let dueTotal: Int?' in api_swift and 'let upcomingTotal: Int?' in api_swift
             and sends(api_case('followups'), 'due_total', 'upcoming_total', 'client_reported', 'outcome')
             and re.search(r'followup_outcome_(?:text|html)\(', php('followups.php'))
             and 'function followup_outcome_text(' in php('inc/device_followups.php'),
             'R20: the follow-up tiles and Recently recorded rows use the website\'s words and the server\'s totals and outcomes')

# R22-R23: compliance.
compliance_case = api_case('compliance')
compliance_php_inc = php('inc/compliance_data.php')
static_check(all(t in compliance_swift for t in ('"Releases of information (', '"Privacy notice not recorded (', '"Overdue equipment loans (',
                                                 '"Device follow-ups due (', '"Contracts at risk (', '"Equipment service due (', '"Consents to renew',
                                                 '"Minors and Pre-ETS students with no guardian consent requested (', '"Expiring, expired or withdrawn (',
                                                 '"No release or consent on file (', '"Progress reports due (',
                                                 '"Nothing needs attention right now."', '"All caught up."', '"No service due."', '"No follow-ups are due."',
                                                 '"No loans are overdue."', '"No consents need attention."', '"No releases need attention."',
                                                 'expired > 0 ? ", \\(expired) expired" : ""'))
             and all(compliance_swift.index(a) < compliance_swift.index(b) for a, b in (
                 ('"Authorizations at risk', '"Progress reports due'), ('"Progress reports due', '"Equipment service due'),
                 ('"Equipment service due', '"Device follow-ups due'), ('"Device follow-ups due', '"Overdue equipment loans'),
                 ('"Overdue equipment loans', '"Contracts at risk'), ('consentsSection\n', '"Releases of information'),
                 ('"Releases of information', '"Privacy notice not recorded')))
             and 'compliance_data(' in php('compliance.php') and ('compliance_data(' in compliance_case or 'compliance_api_reply(' in compliance_case)
             and 'track_rollup(' not in compliance_case
             and all("'%s' =>" % k in compliance_php_inc or "$out['%s'] =" % k in compliance_php_inc for k in ('followups_due', 'followups_due_total', 'loans_overdue', 'contracts_risk', 'consents', 'releases_risk',
                       'no_release', 'minors_no_consent', 'no_notice', 'counts', 'validity_days', 'client_id', 'funds_used', 'authorized_funds', 'text')),
             'R22: Compliance shows every website section in its order, from the keys the server sends; the API holds no copy')
static_check('    struct ComplianceRows<Row: Decodable>: Decodable {' in between(compliance_swift, 'struct ComplianceResponse: Decodable {', '\n}\n')
             and 'if let row = try? list.decode(Row.self) { out.append(row) } else { _ = try? list.decode(Skip.self) }' in compliance_swift
             and all('ComplianceRows<%s>' % t in compliance_swift for t in ('ComplianceAuth', 'ComplianceReport', 'ComplianceFollowupDue', 'ComplianceLoanOverdue',
                                                                             'ComplianceContractRisk', 'ConsentDueItem', 'ComplianceReleaseRisk', 'ComplianceClientRow'))
             and '"Showing the first \\(fu.count) of \\(total) checks due, oldest first."' in compliance_swift
             and "Send the renewal from the client's page." in compliance_swift
             and 'checks due, oldest first.' in php('compliance.php') and "Send the renewal from the client's page." in php('compliance.php'),
             'R22: each compliance section decodes row by row (one odd row never blanks the screen); the cut-off and consents lines are compliance.php\'s')
static_check('struct TrackByIdView: View {' in search_swift and 'private struct TrackByIdView' not in search_swift
             and 'TrackByIdView(trackId: trackId, clientId: clientId)' in compliance_swift
             # 4.44.0: each row is an OpenRow whose ComplianceRoute the List's destination opens.
             and 'OpenRow(value: ComplianceRoute.equipment(l.id, name: l.name, list: "loans"))' in compliance_swift
             and 'EquipmentDetailView(itemId: id, itemName: name)' in compliance_swift
             and 'OpenRow(value: ComplianceRoute.contract(c.id))' in compliance_swift and 'ContractDetail(id: id' in compliance_swift
             and 'OpenRow(value: ComplianceRoute.client(clientId, list: list))' in compliance_swift and 'ClientDetailView(clientId: id)' in compliance_swift
             and '"Funds: \\(money(used)) of \\(money(authorized)) (\\(pct)%\\(pct >= 100 ? ", used up" : "")), \\(money(remaining)) remaining"' in compliance_swift,
             'R23: compliance rows open their track, item, contract or client; the funds line is the website\'s')

# R24-R26: agreements, training, credentials.
static_check('c["corrections_text"] as? String' in agreements_swift
             and re.search(r'if let sid = a\["signature_id"\] as\? Int \{\s*#if os\(macOS\)[^#]*OpenButton\(value: AgreementRoute\.signedCopy\(sid\)\)[^#]*#else\s*NavigationLink\("Read your signed copy"\)', agreements_swift)
             and "'corrections_text' =>" in php('inc/api_more.php') and 'staff_agreement_corrections_text(' in php('agreements.php'),
             'R24: the signed copy is offered whenever there is a signature, with the corrections note')
static_check('($0["state"] as? String) != "done"' in training_swift,
             'R25: "N of M to take" counts every module not done, as the website')
cred_save = between(training_swift, 'private func save() async {\n        let name = type', '\n    }\n')
static_check(all(k in cred_save for k in ('"type": type', '"other_name": type == "Other" ? name : ""', '"issued_on": issuedOn', '"expires_on": expiresOn',
                                          '"notes": notes.trimmingCharacters(in: .whitespacesAndNewlines)', 'if id == 0 { body["idem_key"] = idem.key(for: body) }',
                                          'try await api.call("save_credential", method: "POST", body: body, refusal:'))
             and 'label: "Notes, optional"' in training_swift
             and all(t in training_swift for t in ('"Date issued: enter the date issued as a real date, not in the future."',
                                                   '"Expires on: enter the expiry date as a real date, or leave it empty if it does not expire."',
                                                   '"Expires on: the expiry date is before the date issued."'))
             and '["type": "Credential", "other_name": "Its name", "issued_on": "Date issued",' in training_swift
             and all("'%s'" % k in php('inc/staff_credentials.php') for k in ('type', 'other_name', 'issued_on', 'expires_on', 'number', 'issuer', 'notes'))
             and 'staff_credential_input(' in php('credentials.php') and 'staff_credential_input(' in php('inc/api_more.php'),
             'R26: a credential sends type, other_name and notes with a retry key, checks dates as the website, and ties refusals to fields')

# 4.37.0: services, equipment and reports in the iPhone app (plan-4370, IPHONE parts of S1-S11,
# S13-S19, S21-S26; static). Each check reads the request the app sends and the reply keys it
# decodes, and that the server files read and send the same keys; the page calls the shared
# helper the API uses; and the structure the owner's rules need (buttons outside a row's one
# stop, one announcement, confirmations that name the item, no hints in new views).
def struct_keys(text, name):
    """The decoded keys of a struct, one-line or not: its CodingKeys cases, or its stored
    let/var names at the struct's own level (nested types left out)."""
    m = re.search(r'\n(?:private )?struct %s: [^\n{]*\{' % re.escape(name), '\n' + text)
    if not m:
        return set()
    i = m.end() - 1   # in '\n' + text: index of '{' is one more in text
    src = '\n' + text
    depth, j = 0, i
    while True:
        if src[j] == '{':
            depth += 1
        elif src[j] == '}':
            depth -= 1
            if depth == 0:
                break
        j += 1
    body = src[i + 1:j]
    ck = re.search(r'enum CodingKeys: String, CodingKey \{\s*case ([^}]*)\}', body)
    if ck:
        return set(k.strip() for k in re.sub(r'\bcase\b', ',', ck.group(1)).replace('\n', ' ').split(',') if k.strip())
    flat, d = [], 0
    for ch in body:
        if ch == '{':
            d += 1
        elif ch == '}':
            d -= 1
        elif d == 0:
            flat.append(ch)
    return set(re.findall(r'\b(?:let|var) `?(\w+)`?\s*:', ''.join(flat)))


def snake(name):
    return re.sub(r'([A-Z])', lambda m: '_' + m.group(1).lower(), name)


def decodes(text, struct, *keys):
    """The struct decodes every key (camelCase, as convertFromSnakeCase gives them)."""
    return set(keys) <= struct_keys(text, struct)


def reads_input(php_src, *keys):
    """The server source names every key the app sends ($input['k'], $_GET['k'], or a key list
    or reader such as $in('k') the action reads its input through)."""
    return all("'%s'" % k in php_src for k in keys)


def titles_name_item(text, first_words):
    """Every confirmationDialog whose title starts with one of `first_words` interpolates the item."""
    found = re.findall(r'confirmationDialog\(\s*"([^"\n]*(?:\\\([^)]*\)[^"\n]*)*)"', text)
    picked = [f for f in found if any(f.startswith(w) for w in first_words)]
    return bool(picked) and all('\\(' in f for f in picked)


api_437_php = php('inc/api_437.php')
equipment_status_php = php('inc/equipment_status.php')


def act437(name):
    return php_case(api_437_php, name)


def perm437(action, perm):
    return ("'%s' => '%s'" % (action, perm)) in api_437_php


equipment_swift = swift_sources['EquipmentView.swift']
procurement_swift = swift_sources['ProcurementView.swift']
parity_swift = swift_sources['Parity437.swift']
eval_swift = swift_sources['EvalReportView.swift']
letters_swift = swift_sources['LettersView.swift']
accommodations_swift = swift_sources['AccommodationsView.swift']
programs_swift = swift_sources['ProgramsView.swift']
referrals_swift = swift_sources['ReferralsView.swift']
knowledge_swift = swift_sources['KnowledgeView.swift']
upload_swift = swift_sources['UploadDocumentSheet.swift']
documents_swift = swift_sources['DocumentsAndHomework.swift']
sign_swift = swift_sources['DocumentsToSign.swift']
at_swift = swift_sources['ATServicesView.swift']
new_views_437 = {'EvalReportView.swift': eval_swift, 'LettersView.swift': letters_swift, 'Parity437.swift': parity_swift}

static_check(all(no_hint(t) for t in new_views_437.values()),
             '4.37.0: the new views carry no accessibilityHint (hints sit inside the labels)')

# S1: equipment status.
status_section = swift_func(equipment_swift, '@ViewBuilder private func statusSection(_ d: EquipmentDetailResponse) -> some View {')
set_status = swift_func(equipment_swift, 'private func setStatus(_ to: String, confirmRetire: Bool) async {')
static_check(decodes(equipment_swift, 'EquipmentDetailResponse', 'onLoan', 'inWorkflow', 'holds', 'statusActions', 'retireText', 'manageable')
             and decodes(equipment_swift, 'EquipmentStatusReply', 'status', 'message')
             and 'try await api.call("set_equipment_status", method: "POST",' in set_status
             and 'body: ["equipment_id": itemId, "to": to, "confirm_retire": confirmRetire]' in set_status
             and announced_once(set_status) and 'showFormError(error.localizedDescription, in: &self.error)' in set_status
             and all(s in equipment_swift for s in ('case "Repair": return (to, "Mark in repair")', 'case "Available": return (to, "Back in service")',
                                                    'case "Retired": return (to, "Retire \\(name)")'))
             and 'if b.to == "Retired" { confirmingRetire = true } else { Task { await setStatus(b.to, confirmRetire: false) } }' in status_section
             and 'Button("Retire \\(data?.item.name ?? itemName)", role: .destructive) { Task { await setStatus("Retired", confirmRetire: true) } }' in equipment_swift
             and 'Button("Keep \\(data?.item.name ?? itemName) in service", role: .cancel) {}' in equipment_swift
             and titles_name_item(equipment_swift, ['Retire '])
             and 'A retired item can no longer be loaned out or reserved. It returns to service only through a Device reuse intake, which records its inspection, sanitizing and data wipe.' in equipment_swift
             and 'This item is retired. Start a Device reuse intake for it in AT services to put it back into service.' in status_section
             # 4.44.0: the reuse intake opens through the stack's path (EquipmentReuseRoute).
             and 'OpenButton(value: EquipmentReuseRoute.intake)' in status_section and 'ATReuseModuleView()' in equipment_swift and 'module = r.modules.first { $0.id == "reuse" }' in at_swift
             and perm437('set_equipment_status', 'equipment') and reads_input(act437('set_equipment_status') + equipment_status_php, 'equipment_id', 'to', 'confirm_retire')
             and sends(act437('set_equipment_status'), 'status', 'message', 'item')
             and 'status_actions' in api_case('equipment_detail')
             and sends(api_case('equipment_detail') + equipment_status_php, 'on_loan', 'in_workflow', 'holds', 'status_actions', 'retire_text', 'manageable')
             and 'equipment_set_status(' in php('equipment.php') and 'equipment_retire_preview(' in php('equipment.php')
             and 'equipment_set_status(' in act437('set_equipment_status'),
             'S1: Mark in repair, Back in service and Retire (asked first, naming the item) send set_equipment_status as the server reads it; the page and the API share equipment_set_status()')
static_check('Section {\n                ForEach(buttons, id: \\.to) { b in' in status_section and '.accessibilityElement(' not in status_section
             and 'LabeledContent("Status", value: d.item.status)' in equipment_swift
             and equipment_swift.index('LabeledContent("Status", value: d.item.status)') < equipment_swift.index('statusSection(d)'),
             'S1: the status buttons are separate stops in a section after the status rows, none rotor-only')

# S2: retired items listed under Not available.
item_groups = between(equipment_swift, 'private var itemGroups:', '\n    }\n')
static_check('api.call("equipment", query: ["include_retired": "1"])' in equipment_swift
             and 'retired' in struct_keys(equipment_swift, 'EquipmentItem')
             and 'buckets[3] = buckets[3].filter { !$0.item.retired } + buckets[3].filter { $0.item.retired }' in item_groups
             and 'zip(["Overdue", "On loan", "Available", "Not available"], buckets)' in item_groups
             and '"\\(item.name), retired"' in equipment_swift and 'if item.retired { parts.append("retired") }' in equipment_swift
             and 'Text("Not scheduled (retired)")' in equipment_swift
             and '$0.status != "Retired"' in equipment_swift
             and reads_input(api_case('equipment'), 'include_retired') and "'retired' =>" in api_case('equipment') + equipment_status_php
             and 'equipment_list_status_sql(' in api_case('equipment') and 'equipment_list_status_sql(' in php('equipment.php'),
             'S2: the list asks for retired items, lists them last under "Not available" ending ", retired", and the reservation picker still leaves them out')

# S3: purchase date, useful life and AT type.
add_eq = between(equipment_swift, 'struct AddEquipmentSheet: View {', '\n}\n')
static_check(all(s in add_eq for s in ('Picker("AT Act type", selection: $atType)', 'Text("Guessed from the category").tag("")',
                                       'TypedDateField("Purchase date", day: .typedDay(on: $knowsPurchaseDate, $purchaseDate), entries: typed, allowsEmpty: true,',
                                       'label: "Useful life in months (optional; 1 to 600, default 36)"', 'errorName: "Useful life"',
                                       'refusal: { refused = refusalFields($0) }', '"useful_life_months": "Useful life"', '"purchase_date": "Purchase date"'))
             and add_eq.index('"Value in USD') < add_eq.index('"AT Act type"') < add_eq.index('TypedDateField("Purchase date"') < add_eq.index('"Useful life in months')
             and 'var extras: [String: Any] = ["at_type": atType, "purchase_date": purchaseDate]' in equipment_swift
             and 'if !life.isEmpty { extras["useful_life_months"] = life }' in equipment_swift
             and 'FormOptions.list("at_types",' in equipment_swift
             and 'equipment_input(' in api_case('add_equipment') and 'equipment_input(' in php('equipment.php')
             and "'at_types'" in php('inc/api_more.php')
             and all("'%s'" % k in equipment_status_php for k in ('useful_life_months', 'purchase_date', 'at_type')),
             'S3: a new item sends the AT type, purchase date and useful life in the website\'s order, and ties the server\'s equipment_input() refusals to their fields')

# S4: device requests.
close_sheet = between(procurement_swift, 'struct DeviceCloseSheet: View {', '\n}\n')
close_submit = swift_func(close_sheet, 'private func submit() async {')
update_case = api_case('device_request_update')
static_check('notes' in struct_keys(procurement_swift, 'DeviceRequest') and 'Text("Note: \\(n)")' in procurement_swift
             and decodes(procurement_swift, 'DeviceUpdateReply', 'status', 'message', 'notes')
             and 'body: ["id": request.id, "op": "status", "to": to, "notes": reason]' in close_submit
             and 'if reason.unicodeScalars.count > 500 { showFormError("Reason: use 500 characters or fewer.", in: &error, field: "Reason"); return }' in close_submit
             and 'field: refused["notes"] != nil ? "Reason" : nil' in close_submit
             and 'label: "Reason (optional; up to 500 characters)"' in close_sheet and 'Text("It is closed until someone reopens it.")' in close_sheet
             and 'Button("Keep request open")' in close_sheet and '"Close \\(device) as \\(to == "Denied" ? "denied" : "cancelled")?"' in procurement_swift
             and 'reason = request.notes ?? ""' in close_sheet
             and 'Toggle("Also add to the loaner inventory", isOn: $addToInventory)' in procurement_swift
             and 'canEquipment ? ["add_to_inventory": addToInventory] : [:]' in procurement_swift
             and 'onDone(r.message)' in procurement_swift and 'sheetResult = message ?? act.savedMessage' in procurement_swift
             and 'action: "device_letter", query: ["id": String(id)], noun: "letter"' in procurement_swift
             and 'Change the justification on the request, then open the letter again.' in procurement_swift
             and 'Label("Share the \\(noun) (HTML file)"' in parity_swift and 'Label("Copy \\(noun)"' in parity_swift
             and decodes(parity_swift, 'BuiltDocumentReply', 'title', 'text', 'html', 'file', 'releaseWarning')
             and reads_input(update_case, 'add_to_inventory') and 'device_delivery_inventory(' in update_case and 'device_close_note(' in update_case
             and "'message' =>" in update_case
             and perm437('device_letter', 'procurement') and sends(act437('device_letter'), 'title', 'text', 'html', 'file')
             and 'device_delivery_inventory(' in php('procurement.php') and 'device_letter_doc(' in php('procurement.php'),
             'S4: deny and cancel send the reason (500 characters), delivery offers the loaner inventory with the equipment permission, and the justification letter is shared as the website\'s HTML')

# S5: Draft justification with AI.
new_request = between(procurement_swift, 'struct DeviceNewSheet: View {', '\n}\n')
draft_just = swift_func(new_request, 'private func draftJustification() async {')
static_check('Button(drafting ? "Drafting…" : "Draft justification with AI")' in new_request
             and 'api.aiHas("draft") && selectedClient != nil && !deviceName.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty' in new_request
             and '"type": "justification", "client_id": cid, "device_name": deviceName' in draft_just and '"category": category, "text": justification' in draft_just
             and decodes(procurement_swift, 'JustificationDraftReply', 'text', 'draft', 'truncated', 'shortened')
             and 'Justification drafted. Review and edit it before creating the request.' in draft_just
             and 'justification = mergeDraft(justification, r.draft ?? r.text)' in draft_just and 'aiDraftIncomplete' in draft_just
             and 'justification =' not in draft_just.replace('justification = mergeDraft(justification, r.draft ?? r.text)', '')
             and '.accessibilityLabel("Justification of need")\n                        .disabled(drafting)' in new_request
             and len(re.findall(r'\bannounce\(', draft_just)) == 2 and 'announce("Drafting…")' in draft_just
             and 'Section("Justification of need")' in new_request
             and 'Justification of need: use 4,000 characters or fewer (you entered' in new_request
             and "'justification'" in api_case('ai_draft') and 'device_justification_ai(' in api_case('ai_draft')
             and 'device_justification_ai(' in php('procurement.php') and 'device_justification_ai(' in php('recommend.php')
             and 'device_request_input(' in api_case('add_device_request'),
             'S5: Draft justification with AI sends the typed fields as ai_draft justification, keeps typed text and says "Drafting…" and the result once; the website shares device_justification_ai()')

# S6: recommendations.
ai_swift = swift_sources['AIToolsView.swift']
recommend_view = between(ai_swift, 'struct AIRecommendView: View {', '\n}\n')
static_check('Label("Start a device request for \\(clientName.isEmpty ? "this client" : clientName)"' in recommend_view
             and 'if api.can("procurement")' in recommend_view
             and 'DeviceNewSheet(client: clientId, justification: startRequestPrefill(result ?? ""))' in recommend_view
             and 'Review the recommendations, then start a device request for any you want to pursue.' in ai_swift
             and 'guard scalars.count > 4000 else { return t }' in ai_swift and 'incomplete = r.truncated' in recommend_view
             and 'Create a device request on the website' not in ai_swift
             and 'recommend_context(' in api_case('ai_recommend') and 'Current AT:' not in api_case('ai_recommend')
             and 'recommend_context(' in php('recommend.php'),
             'S6: the recommendations offer "Start a device request for <client>" with the text prefilled (4,000 characters); the API uses recommend.php\'s recommend_context()')

# S7: the formal AT evaluation report.
eval_send = swift_func(eval_swift, 'private func send() async {')
eval_draft = swift_func(eval_swift, 'private func draft() async {')
static_check(all(s in eval_swift for s in ('try await api.call("eval_report", query: ["assessment_id": String(assessmentId)])',
                                           'try await api.call("ai_eval_draft", method: "POST"', '"sections": evalSectionsBody(texts)',
                                           'Button(drafting ? "Drafting…" : "Draft narrative with AI")',
                                           'Button(sending ? "Sending…" : "Email signed report to counselor")',
                                           'label: "Email to (required to email)"', 'Electronic signature: type your full name (\\(reply.signer ?? api.userName)) (required to email)',
                                           'Button("Email signed report") { Task { await send() } }', 'Text("It is signed by you and logged on the client\'s file.")',
                                           '"Email the signed evaluation report to \\(to.trimmingCharacters(in: .whitespacesAndNewlines))?"',
                                           '“Draft narrative with AI” fills only the sections above that are empty or still hold the prefilled text; a section you have written in is kept as it is. To have it drafted, clear it first. Review and edit every section before sending.',
                                           'Button(sharing ? "Preparing…" : "Share accessible HTML")', '"html": true]',
                                           '("background", "Background"), ("findings", "Evaluation findings")',
                                           '("recommendations", "Recommendations"), ("justification", "Justification of need")'))
             and 'try await api.call("send_eval_report", method: "POST", body: body, refusal: { refused = refusalFields($0) })' in eval_send
             and eval_send.index('body["idem_key"] = idem.key(for: body)') < eval_send.index('api.call("send_eval_report"')
             and 'onSent(r.message' in eval_send and 'announce(' not in eval_send and 'idem.failed(error)' in eval_send
             and len(re.findall(r'\bannounce\(', eval_draft)) == 2
             and decodes(eval_swift, 'EvalReportReply', 'assessment', 'sections', 'to', 'counselorVerified', 'signer', 'releaseWarning', 'ai')
             and decodes(eval_swift, 'EvalSection', 'key', 'label', 'text', 'default')
             and decodes(eval_swift, 'EvalDraftReply', 'sections', 'message', 'truncated')
             and perm437('eval_report', 'reports') and perm437('ai_eval_draft', 'reports') and perm437('send_eval_report', 'reports')
             and sends(act437('eval_report'), 'assessment', 'sections', 'to', 'counselor_verified', 'signer', 'release_warning', 'ai', 'html', 'file')
             and reads_input(act437('send_eval_report') + php_function(api_437_php, 'api_437_eval_posted') + php_function(api_437_php, 'api_437_eval_load'), 'assessment_id', 'sections', 'to', 'signature')
             and 'eval_send(' in act437('send_eval_report') and 'eval_ai_draft(' in act437('ai_eval_draft')
             and 'eval_ai_draft(' in php('eval_report.php') and 'eval_send(' in php('eval_report.php')
             and "'send_eval_report'" in api_php[api_php.index('const API_IDEM_ACTIONS'):api_php.index(';', api_php.index('const API_IDEM_ACTIONS'))],
             'S7: the evaluation report loads, drafts, emails (asked first, naming the recipient, with a retry key) and shares as eval_report.php; the page and the API share eval_send() and eval_ai_draft()')

# S8: worksite AI and the recommendation report.
worksite_draft = swift_func(accommodations_swift, 'private func draftRecommendations() async {')
static_check('Button(drafting ? "Drafting…" : "Draft recommendations with AI")' in accommodations_swift
             and 'try await api.call("ai_worksite", method: "POST", body: worksiteAIBody(' in worksite_draft
             and '["id": id, "job_title": jobTitle, "job_tasks": jobTasks, "barriers": barriers, "recommendations": recommendations]' in accommodations_swift
             and 'Recommendations drafted. Read and edit them, then save the assessment.' in worksite_draft
             and len(re.findall(r'\bannounce\(', worksite_draft)) == 2 and 'save_worksite' not in worksite_draft
             and 'NavigationLink("Recommendation report")' in accommodations_swift and 'action: "worksite_report", query: ["id": String(id)]' in accommodations_swift
             and 'Save the assessment first so the report includes your changes.' in accommodations_swift
             and decodes(accommodations_swift, 'WorksiteDraftReply', 'text', 'draft', 'truncated', 'message')
             and perm437('ai_worksite', 'clients') and perm437('worksite_report', 'clients')
             and sends(act437('worksite_report'), 'title', 'text', 'html', 'file', 'release_warning')
             and reads_input(act437('ai_worksite'), 'id', 'job_title', 'job_tasks', 'barriers', 'recommendations')
             and 'worksite_report_doc(' in php('accommodations.php') and 'worksite_report_doc(' in act437('worksite_report'),
             'S8: Draft recommendations with AI sends the typed fields and saves nothing; the recommendation report is the website\'s worksite_report_doc()')

# S9: goal suggestions per assessment; Format with AI.
assess_section = between(edit_sheet, 'struct AssessmentsSection: View {', '\nstruct AddAssessmentSheet: View {')
goals_sheet = between(edit_sheet, 'struct GoalSuggestionsSheet: View {', '\n}\n')
format_fn = swift_func(clients_swift, 'private func formatWithAI() async {')
static_check('Label("Suggest goals with AI for the assessment of \\(date)"' in assess_section and 'if api.aiHas("draft")' in assess_section
             and '["type": "goals", "assessment_id": assessmentId, "client_id": clientId]' in goals_sheet
             and all(s in goals_sheet for s in ('caption: "AI goal suggestions (draft)"', 'Copy any of these into a training track\'s goal form and edit as needed.',
                                                'Label("Copy suggestions"')) and 'api.copyProtected(text)' in goals_sheet
             and 'Label(formatBusy ? "Formatting…" : "Format with AI"' in clients_swift
             and 'noteFormatBody(clientId: clientId, format: noteFormat, body: body_, sections: sections)' in format_fn
             and '["type": "format", "client_id": clientId, "format": format, "body": body,' in parity_swift
             and 'showFormError("Type the session notes first, then format them.", in: &error, field: "Narrative")' in format_fn
             and 'sections = applyFormatted(sentSections, r.sections)' in format_fn and 'return drafted.isEmpty ? (i < old.count ? old[i] : "") : new[i]' in parity_swift
             and 'Formatted as \\(noteFormat) — review each section, then save.' in format_fn
             and decodes(parity_swift, 'NoteFormatReply', 'sections', 'message')
             and 'LIMIT 8' not in api_case('ai_draft') and 'assessment_goals_ai(' in api_case('ai_draft') and 'note_format_ai(' in api_case('ai_draft')
             and 'case_summary_context(' in php('client.php') and 'assessment_goals_ai(' in php('client.php'),
             'S9: each assessment has "Suggest goals with AI for the assessment of <date>"; the note editor\'s Format with AI fills only the sections the AI gives; the API uses client.php\'s helpers')

# S7/S9/S11 structure: the assessment buttons sit after the row's one stop, never inside it.
assess_row = swift_func(assess_section, '@ViewBuilder private func assessmentRow(_ a: Assessment) -> some View {')
assess_buttons = swift_func(assess_section, '@ViewBuilder private func assessmentButtons(_ a: Assessment) -> some View {')
static_check('.accessibilityElement(children: .ignore)' in assess_row
             and not any(s in assess_row for s in ('Evaluation report for', 'Suggest goals with AI', 'Download attachment'))
             and 'assessmentRow(a)\n                // 4.37.0: each assessment\'s buttons are rows of their own, after its one stop.\n                assessmentButtons(a)' in assess_section
             and all(s in assess_buttons for s in ('Evaluation report for the assessment of \\(date)', 'Suggest goals with AI for the assessment of \\(date)',
                                                    '"Download attachment: \\(name)"'))
             and 'if api.can("reports")' in assess_buttons,
             'S7, S9, S11: the evaluation report, goal suggestions and attachment buttons are rows after the assessment\'s one stop, each naming the assessment')

# S10: record progress per goal from the review.
progress_view = between(ai_swift, 'struct AIProgressReviewView: View {', '\n}\n')
static_check('Reviews recent notes and sessions against each active goal. Record any progress below.' in progress_view
             and 'Section("Record progress")' in progress_view and 'Button("Record progress for \\(String(g.text.prefix(60)))")' in progress_view
             and '"\\(g.text), \\(g.track ?? ""): \\(g.pct ?? 0)% (\\(g.status))"' in ai_swift
             and 'GoalProgressSheet(goal: goal)' in progress_view and 'announceAfterDismiss(recorded)' in progress_view
             and decodes(ai_swift, 'ReviewGoal', 'id', 'text', 'trackId', 'track', 'status', 'pct')
             and decodes(ai_swift, 'ProgressReviewReply', 'text', 'truncated', 'goals')
             and 'Incomplete: this review was cut short, so goals after the last one it mentions were not reviewed.' in ai_swift
             and "'goals' =>" in api_case('ai_progress') and 'goal_progress_record(' in api_case('update_goal')
             and 'goal_progress_record(' in php('progress_review.php')
             and 'onDone(stored.message ??' in swift_sources['TrackDetailView.swift'],
             'S10: the progress review lists each goal with "Record progress for <goal>", recorded through update_goal with the website\'s message')

# S11: assessment templates and attachments.
add_assess = between(edit_sheet, 'struct AddAssessmentSheet: View {', '\n}\n')
static_check('try? await api.call("assessment_templates")' in add_assess and 'Picker("Start from a template", selection: $templateId)' in add_assess
             and 'Text("None").tag(0)' in add_assess and 'if typedTemplateFields { pendingTemplate = chosen } else { applyTemplate(chosen, replacing: true) }' in add_assess
             and '"Replace what you typed with the template \\(pendingTemplate?.name ?? "")?"' in add_assess
             and 'Button("Replace")' in add_assess and 'Button("Keep mine", role: .cancel) { pendingTemplate = nil }' in add_assess
             and 'Label("Report attachment (optional; PDF, Word, text, or image, 15 MB max)"' in add_assess
             and 'Button("Remove attachment")' in add_assess
             and 'body["attachment"] = ["name": attachmentName, "data": attachmentData.base64EncodedString()]' in add_assess
             and add_assess.index('body["attachment"]') < add_assess.index('body["idem_key"] = idem.key(for: body)')
             and '("attachment", "Report attachment")' in add_assess
             and 'Attachment type not allowed. Use PDF, Word, text, or image files.' in edit_sheet and 'Attachment is too large (15 MB maximum).' in edit_sheet
             and 'try await api.call("download_assessment_attachment", query: ["id": String(assessmentId)])' in edit_sheet
             and decodes(edit_sheet, 'AssessmentTemplate', 'id', 'name', 'primaryTech', 'hardwareDetails', 'softwareVersion', 'summary')
             and decodes(edit_sheet, 'AssessmentAttachmentReply', 'name', 'mime', 'data') and 'attachmentName' in struct_keys(edit_sheet, 'Assessment')
             and perm437('assessment_templates', 'clients') and perm437('download_assessment_attachment', 'clients')
             and sends(act437('download_assessment_attachment'), 'name', 'mime', 'data') and "'templates' =>" in act437('assessment_templates')
             and "'attachment'" in api_php[api_php.index('const API_ARRAY_INPUT_KEYS'):api_php.index(';', api_php.index('const API_ARRAY_INPUT_KEYS'))]
             and 'tech_assessment_attachment_store(' in api_case('add_assessment') and 'tech_assessment_attachment_store(' in php('client.php')
             and "'attachment_name'" in api_case('assessments'),
             'S11: the assessment form starts from a template (asking before replacing typed text) and sends the attachment as the server reads it; rows download it')

# S13: the amendment request recorded and its reply.
track_swift = swift_sources['TrackDetailView.swift']
amend_view = between(track_swift, 'struct AmendmentView: View {', '\n}\n')
record_fn = swift_func(amend_view, 'private func recordRequest() async {')
reply_fn = swift_func(amend_view, 'private func recordReply(_ row: AmendmentHistoryRow) async {')
redraft = between(amend_view, '.confirmationDialog("Replace the letter with a new AI draft? Your edits to it will be lost.",', 'Button("Keep my letter", role: .cancel) {}')
static_check(all(s in amend_view for s in ('Section("Record the request as sent")',
                                           'After you send the letter, record it here. It is kept on the track as a case note, and a follow-up task reminds you if no reply comes.',
                                           'TypedDateField("Date sent", date: $sentOn, entries: requestDates, required: true, latest: Date())', 'label: "Sent to"', 'label: "Additional hours requested"',
                                           'label: "Additional dollars requested"', 'TypedDateField("New end date requested", day: .typedDay(on: $asksNewEnd, $newEnd)',
                                           'Button(recording ? "Recording…" : "Record request as sent")', 'Section("Requests and replies (\\(rows.count))")',
                                           'Picker("Reply (required)"', 'Text("Choose the reply").tag("")', 'TypedDateField("Date of the reply", date: Binding(get: { replyDate[row.id] ?? Date() }',
                                           'Button(replying == row.id ? "Recording…" : "Record reply")', 'Button("Enter the approved change on the track")',
                                           'Section("AI draft")', 'Button("Use the AI draft as the letter")', 'Button("Restore my letter")',
                                           'amendRequest: change.requestId, reasonPrefill: change.reason'))
             and 'try await api.call("record_amendment", method: "POST", body: body, refusal:' in record_fn
             and record_fn.index('body["idem_key"] = recordIdem.key(for: body)') < record_fn.index('api.call("record_amendment"')
             and '"track_id": trackId, "request_id": row.id, "status": replyStatus[row.id] ?? ""' in reply_fn and 'api.call("amendment_reply", method: "POST"' in reply_fn
             and '["track_id": trackId, "requested_on": requestedOn, "sent_to":' in track_swift and '"new_end": newEnd, "letter": letter]' in track_swift
             and 'if edited { body["letter"] = letter }' in amend_view
             and re.search(r'if aiDraftText == nil \{\s*Button\("Replace with a new draft", role: \.destructive\)', redraft)
             and track_swift.count('Replace with a new draft') == 1
             and 'if let amendRequest, trackId != nil { body["amend_request"] = amendRequest }' in track_swift
             and decodes(swift_sources['API.swift'], 'AmendmentResponse', 'history', 'waitingText', 'replyStatuses', 'sentToDefault', 'today', 'aiDraftText')
             and decodes(swift_sources['API.swift'], 'AmendmentHistoryRow', 'id', 'requestedOn', 'status', 'text', 'awaiting', 'needsChange')
             and decodes(track_swift, 'AmendmentReplyResult', 'message', 'needsChange', 'reasonPrefill', 'requestId')
             and perm437('record_amendment', 'clients') and perm437('amendment_reply', 'clients')
             and reads_input(act437('record_amendment') + php('inc/amendments.php'), 'track_id', 'requested_on', 'sent_to', 'hours', 'amount', 'new_end', 'letter')
             and reads_input(act437('amendment_reply') + php('inc/amendments.php'), 'track_id', 'request_id', 'status', 'replied_on', 'note')
             and sends(act437('amendment_reply'), 'message', 'needs_change', 'reason_prefill', 'request_id')
             and sends(api_case('amendment'), 'history', 'waiting_text', 'reply_statuses', 'sent_to_default', 'today', 'ai_draft_text')
             and 'amendment_ai_draft(' in api_case('amendment')
             and 'amendment_ai_draft(' in php('amendment_request.php') and 'amendment_row_text(' in php('amendment_request.php')
             and "'record_amendment'" in api_php[api_php.index('const API_IDEM_ACTIONS'):api_php.index(';', api_php.index('const API_IDEM_ACTIONS'))],
             'S13: the request is recorded as sent (retry key) and its reply recorded; an edited letter keeps its words with the AI draft in a separate box ("Replace with a new draft" only for an older server); the approved change opens the track edit with amend_request')

# S14: letters.
letter_save = swift_func(letters_swift, 'private func save(_ how: String) async {')
letter_draft = swift_func(letters_swift, 'private func draft() async {')
static_check(all(s in letters_swift for s in ('try await api.call("letters", query: query)', 'Picker("Letter", selection: letterKey)',
                                              'Filled in from the record. Check it and change anything before saving; \\"[not on file]\\" marks details the record does not have.',
                                              'label: "Title (optional; blank uses the letter\'s name)"', 'Text("English").tag("en")', 'Text("Spanish").tag("es")',
                                              '"Language of the letter (this client prefers Spanish; the wording below is in English, so choose Spanish if you write it in Spanish)"',
                                              'label: "Letter (required)"', 'Button(drafting ? "Drafting…" : "Draft the letter with AI")',
                                              'Toggle("Let the client read it in their portal", isOn: $toPortal)',
                                              'Button(saving ? "Saving…" : "Save to the client\'s documents") { Task { await save("doc") } }',
                                              'Button("Keep as a case note") { Task { await save("note") } }', 'ShareLink(item: file) { Label("Share the letter"',
                                              'api.copyProtected(letterBody)', 'Label("Copy letter"', '.navigationTitle("Write a letter")',
                                              '"Language of the letter (the wording below is in English)"',
                                              '"Open the \\(name) instead? Your changes to this letter are lost."', 'Button("Open it", role: .destructive)',
                                              'Button("Keep my letter", role: .cancel)', 'Button("Use the AI draft as the letter")'))
             and '["client_id": clientId, "how": how, "key": key, "title": title.trimmingCharacters(in: .whitespacesAndNewlines), "body": body,' in letters_swift
             and 'ShareLink(item: letterBody' not in letters_swift
             and letters_swift.index('Toggle("Let the client read it in their portal"') < letters_swift.index('"Save to the client\'s documents"')
                 < letters_swift.index('Label("Copy letter"') < letters_swift.index('"Draft the letter with AI"')
             and '"lang": lang, "to_portal": how == "doc" && toPortal]' in letters_swift
             and 'try await api.call("save_letter", method: "POST", body: body, refusal:' in letter_save
             and letter_save.index('body["idem_key"] = idem.key(for: body)') < letter_save.index('api.call("save_letter"')
             and 'The letter is empty. Write the letter, or open it again to start from the filled-in wording.' in letter_save
             and '["client_id": clientId, "key": key, "body": letterBody, "edited": wasEdited]' in letter_draft and 'api.call("ai_letter", method: "POST"' in letter_draft
             and 'if r.separate == true || wasEdited {' in letter_draft and len(re.findall(r'\bannounce\(', letter_draft)) == 2
             and decodes(letters_swift, 'LettersReply', 'letters', 'key', 'title', 'body', 'lang', 'prefersSpanish', 'ai')
             and decodes(letters_swift, 'LetterDraftReply', 'text', 'separate', 'message', 'truncated')
             and decodes(letters_swift, 'LetterSaveReply', 'message', 'documentId')
             and 'LetterView(clientId: clientId' in clients_swift and 'Label("Write a letter", systemImage: "envelope.open")' in clients_swift
             and perm437('letters', 'clients') and perm437('ai_letter', 'clients') and perm437('save_letter', 'clients')
             and sends(act437('letters'), 'letters', 'key', 'title', 'body', 'lang', 'prefers_spanish', 'ai')
             and sends(act437('ai_letter'), 'text', 'separate', 'message', 'truncated')
             and reads_input(act437('save_letter') + php('inc/portal_history.php'), 'client_id', 'how', 'title', 'body', 'lang', 'to_portal')
             and 'letter_save(' in act437('save_letter') and 'letter_ai_draft(' in act437('ai_letter')
             and 'letter_ai_draft(' in php('letters.php') and 'letter_save(' in php('letters.php')
             and "'save_letter'" in api_php[api_php.index('const API_IDEM_ACTIONS'):api_php.index(';', api_php.index('const API_IDEM_ACTIONS'))],
             'S14: Write a letter opens the website\'s seven letters, drafts with AI (a separate box once edited), and saves to the documents or as a note with a retry key')

# S15: paper release, withdrawals and the privacy notice.
release_sheet = between(sign_swift, 'struct ReleaseRequestSheet: View {', '\n}\n')
static_check(all(s in release_sheet for s in ('Picker("How", selection: $method)', 'Text("Email it to sign").tag("Email")',
                                              'Text("Record a paper release").tag("Paper")', 'TypedDateField("Date signed", date: $signedOn, entries: typed, required: true, latest: Date(), note: "paper releases only")',
                                              '"Record paper release"', 'if method == "Paper" { Task { await send() } } else { confirming = true }'))
             and 'method == "Paper" ? ["method": "Paper", "signed_on": signedOn] : ["method": "Email"]' in sign_swift
             and all(s in clients_swift for s in ('"withdraw_release", ["client_id": clientId, "release_id": r.id]',
                                                  '"withdraw_consent", ["client_id": clientId, "consent_id": id]',
                                                  '"record_privacy_notice", ["client_id": clientId, "how": privacyHow]',
                                                  'Button("Record consent withdrawn", role: .destructive) { confirmingConsentWithdraw = true }',
                                                  'Button("Record withdrawn: \\(r.recipientName)", role: .destructive)',
                                                  '"Record that the release for \\(withdrawingRelease?.recipientName ?? "this recipient") is withdrawn?"',
                                                  'Text("Nothing more is shared under it.")', 'Button("Record withdrawn", role: .destructive)',
                                                  '"Record that \\(name) has withdrawn the guardian consent signed on \\(date)?"',
                                                  'Text("The consent stops counting as current, and a new one can then be requested.")',
                                                  'Section("Privacy notice")', 'Picker("Privacy notice given", selection: $privacyHow)',
                                                  'Text("Choose how").tag("")', 'Button(recordsBusy ? "Recording…" : "Record notice given")'))
             and decodes(swift_sources['API.swift'], 'ClientRelease', 'text', 'canWithdraw', 'withdrawnAt')
             and decodes(swift_sources['API.swift'], 'ClientPrivacyNotice', 'givenAt', 'how', 'text')
             and {'privacyNotice', 'privacyNoticeMethods', 'portalLink'} <= coding_keys(swift_sources['API.swift'], 'ClientDetail')
             and 'signedId' in struct_keys(clients_swift, 'ConsentState')
             and reads_input(php('inc/api_425.php') + records_privacy_php, 'method', 'signed_on')
             and perm437('withdraw_release', 'clients') and perm437('withdraw_consent', 'clients') and perm437('record_privacy_notice', 'clients')
             and reads_input(act437('withdraw_consent'), 'client_id', 'consent_id') and reads_input(act437('withdraw_release'), 'client_id', 'release_id')
             and sends(api_case('client') + records_privacy_php, 'can_withdraw', 'withdrawn_at', 'privacy_notice', 'privacy_notice_methods')
             and "'signed_id' =>" in php('inc/api_parity.php')
             and 'consent_withdraw(' in php('client.php') and 'privacy_notice_record(' in php('client.php'),
             'S15: a paper release is recorded with its date, releases and the guardian consent are recorded withdrawn (asked first, naming them), and the privacy notice is recorded as the website does')
releases_block = between(clients_swift, 'ScopedForEach("release", detail.releases) { r in', 'if detail.extras.supports425 {')
static_check('Text(r.text ?? r.summary).font(.callout)' in releases_block and '.accessibilityElement(' not in releases_block
             and '.accessibilityActions' not in releases_block,
             'S15: each release\'s withdraw button is a visible stop after its line, none rotor-only')

# S16: documents to the trash, share on upload, no HEIC.
allowed = re.search(r'static let allowedExtensions = \[([^\]]*)\]', upload_swift).group(1)
upload_fn = swift_func(upload_swift, 'private func upload() async {')
trash_fn = swift_func(documents_swift, 'private func moveToTrash(_ document: ClientDocument) async {')
static_check('heic' not in allowed and 'static let pickTypes: [UTType] = importTypes + [.heic, .heif]' in upload_swift
             and 'UIImage(data: data)?.jpegData(compressionQuality: 0.9)' in upload_swift and '+ ".jpg"' in upload_swift
             and 'Toggle("Share it on the client\'s portal", isOn: $sharePortal)' in upload_swift
             and 'Toggle("Share it with their VR counselor on the counselor portal", isOn: $shareCounselor)' in upload_swift
             and '["share_portal": category == "Resource" || portal, "share_counselor": counselor]' in upload_swift
             and 'body.merge(share) { $1 }' in upload_fn and 'keyed.merge(share) { $1 }' in upload_fn
             and 'That file type is not allowed. Use PDF, Office, text, or image files.' in upload_swift
             and 'canDelete' in struct_keys(documents_swift, 'ClientDocument')
             and 'try await api.call("delete_document", method: "POST", body: ["id": document.id])' in trash_fn and announced_once(trash_fn)
             and 'Label(deleting == document.id ? "Moving to the trash…" : "Move \\(document.title) to the trash"' in documents_swift
             and 'confirmationDialog("Move the document \\"\\(trashing?.title ?? "")\\" to the trash?"' in documents_swift
             and 'Button("Move to trash", role: .destructive)' in documents_swift and 'Button("Keep it", role: .cancel)' in documents_swift
             and 'Text("An administrator can restore it for 30 days.")' in documents_swift
             and perm437('delete_document', 'clients') and 'document_delete(' in act437('delete_document')
             and reads_input(api_case('upload_document'), 'share_portal', 'share_counselor') and 'DOCUMENT_UPLOAD_EXTENSIONS' in api_case('upload_document')
             and "'heic'" not in api_case('upload_document') and "'can_delete' =>" in api_case('documents')
             and 'document_delete(' in php('client.php'),
             'S16: HEIC is not sent (a HEIC photo goes as a JPEG), uploads share as client.php\'s ticks, and a document moves to the trash after the website\'s question')

# S17: the portal link's state and turning it off.
static_check('if let link = detail.portalLink, !link.text.isEmpty { Text(link.text) }' in clients_swift
             and 'portalConfirmText(detail.portalLink, fallback:' in clients_swift and 'link?.confirmText' in clients_swift
             and 'if detail.portalLink?.state == "active" {' in clients_swift
             and '.confirmationDialog("Turn off \\(detail.client.name)\'s portal link?", isPresented: $confirmingPortalOff' in clients_swift
             and 'Button("Turn off portal link", role: .destructive) { Task { await revokePortalLink() } }' in clients_swift
             and 'Text("Every link already sent stops working.")' in clients_swift
             and 'await recordWrite("revoke_portal_link", ["client_id": clientId], place: "portal")' in clients_swift
             and decodes(swift_sources['API.swift'], 'PortalLinkState', 'state', 'until', 'text', 'confirmText')
             and perm437('revoke_portal_link', 'clients') and 'portal_link_revoke(' in act437('revoke_portal_link')
             and "'portal_link' =>" in api_case('client') and 'portal_link_sent_message(' in api_case('send_portal_link')
             and 'portal_link_confirm_text(' in php('client.php') + php('inc/client_notices.php'),
             'S17: the portal link\'s state and the website\'s confirmation words are shown, and "Turn off portal link" asks first, naming the client')
record_write = swift_func(clients_swift, 'private func recordWrite(_ action: String, _ body: [String: Any], place: String) async -> Bool {')
privacy_fn = swift_func(clients_swift, 'private func recordPrivacyNotice() async {')
static_check(announced_once(record_write) and 'showActionError(error.localizedDescription, at: place)' in record_write
             and 'showFormError' not in record_write and 'try await api.call(action, method: "POST", body: body)' in record_write
             and '.accessibilityFocused($actionErrorFocus, equals: place)' in clients_swift
             and all('actionErrorRow("%s")' % p in clients_swift for p in ('consent', 'portal', 'release', 'privacy'))
             and all('place: "%s")' % p in clients_swift for p in ('consent', 'portal', 'release', 'privacy'))
             and clients_swift.index('Picker("Privacy notice given"') < clients_swift.index('actionErrorRow("privacy")') < clients_swift.index('"Record notice given"')
             and 'if await recordWrite("record_privacy_notice", ["client_id": clientId, "how": privacyHow], place: "privacy") { privacyHow = "" }' in privacy_fn,
             'S15, S17: each record write says the server\'s sentence once; a refusal is shown and focused beside its action, and the privacy method is cleared only once recorded')

# S18: the review message and the timeline.
review_fn = swift_func(referrals_swift, 'private func review() async {')
timeline_view = between(clients_swift, 'struct ClientTimelineView: View {', '\n}\n')
static_check('let reply: MessageReply = try await api.call("review_referral", body: ["id": referralId])' in review_fn
             and 'confirmation = reply.message ?? "Marked as reviewed."' in review_fn
             and 'reply = try await api.call("client_timeline", query: ["client_id": String(clientId)])' in timeline_view
             and 'HeadedSection("Time in each status")' in timeline_view and 'Text("Events (\\(reply.total ?? reply.events.count)), newest first")' in timeline_view
             and 'id: "month-\\($0.offset)"' in timeline_view and 'HeadedSection(group.month) {' in timeline_view
             and decodes(clients_swift, 'ClientTimelineReply', 'statusDays', 'events', 'total')
             and decodes(clients_swift, 'TimelineEvent', 'date', 'month', 'kind', 'text')
             and 'case .timeline: ClientTimelineView(clientId: clientId, clientName: detail.client.name)' in clients_swift
             and perm437('client_timeline', 'clients') and sends(act437('client_timeline'), 'status_days', 'events', 'total')
             and sends(api_case('review_referral'), 'changed', 'message') and 'referral_mark_reviewed(' in api_case('review_referral')
             and 'referral_mark_reviewed(' in php('referrals.php'),
             'S18: Mark as reviewed says the server\'s sentence; Timeline shows "Time in each status" and the events under month headings, read-only')

# S19: referral filters and the contact date.
ref_load = swift_func(referrals_swift, 'private func load(announcing: Bool = false) async {')
static_check(all(s in referrals_swift for s in ('Picker("Status", selection: $statusFilter)', 'Picker("Show", selection: $whoFilter)',
                                                '("open", "Open (New or Reviewed)"), ("converted", "Converted"), ("closed", "Closed without a client"), ("all", "All statuses")',
                                                '("all", "All referrals"), ("me", "Assigned to me"), ("unassigned", "Unassigned")',
                                                '["status": status, "who": who]', '@State private var statusFilter = "open"',
                                                'Showing the newest \\(shown) of \\(total) matching referrals. Narrow the filters to find older ones.'))
             and 'api.call("referrals", query: referralsQuery(status: statusFilter, who: whoFilter))' in ref_load
             and announced_once(ref_load) and 'if announcing {' in ref_load
             and 'the rest are on the website\'s Referrals page' not in referrals_swift
             and 'Text(heading).font(.headline)' in referrals_swift and '(\\(total ?? referrals.count))' not in referrals_swift
             and decodes(referrals_swift, 'ReferralRow', 'contactText', 'contactOverdue') and decodes(referrals_swift, 'ReferralsResponse', 'heading')
             and '.onValueChange(of: statusFilter)' in referrals_swift and '.pickerStyle(' not in referrals_swift
             and reads_input(api_case('referrals'), 'who') and sends(api_case('referrals'), 'heading', 'limit')
             and 'contact_text' in api_case('referrals') + php('inc/referral_request.php')
             and 'referral_who_sql(' in api_case('referrals') and 'referral_who_sql(' in php('referrals.php'),
             'S19: Referrals has the website\'s Status (open first) and Show filters, quiet, says the new count once, and shows each referral\'s contact date')

# S21: Pre-ETS cohorts.
new_cohort = between(programs_swift, 'struct CohortNewSheet: View {', '\n}\n')
cohort_change = swift_func(programs_swift, 'private func cohortChange(_ action: String, _ body: [String: Any]) async {')
static_check(all(s in new_cohort for s in ('label: "Cohort name (required)"', 'label: "School / district"', 'Picker("Coordinator", selection: $coordinatorId)',
                                           'Text("None").tag(0)', 'TypedDateField("Start date", day: .typedDay(on: $hasStart, $startDate), entries: typed, allowsEmpty: true)',
                                           'TypedDateField("End date", day: .typedDay(on: $hasEnd, $endDate), entries: typed, allowsEmpty: true)',
                                           'label: "Notes (optional)"', 'Button("Create cohort")', 'try? await api.call("cohort_choices")',
                                           'coordinatorId: coordinators == nil ? nil : coordinatorId', 'Notes: use 2,000 characters or fewer.',
                                           'The end date cannot be before the start date.'))
             and 'if let coordinatorId { body["coordinator_id"] = coordinatorId }' in programs_swift
             and '["name": name, "school": school, "start_date": startDate, "end_date": endDate, "notes": notes]' in programs_swift
             and all(s in programs_swift for s in ('Button("Delete session: \\(s.activity), \\(formatDate(s.sessionDate))", role: .destructive) { deletingSession = s }',
                                                   '"Delete the session \\(activity), \\(date), and its attendance?"', 'Text("Its hours come out of the report.")',
                                                   'Button("Delete session", role: .destructive)', 'Button("Keep it", role: .cancel)',
                                                   'Button(active ? "Archive cohort" : "Reactivate cohort")', 'Text("Active cohorts").tag("active")',
                                                   'Text("Archived cohorts").tag("archived")', '"No archived cohorts." : "No active cohorts."',
                                                   'api.call("cohorts", query: ["show": show])', '"Coordinator: \\(n)"',
                                                   '["cohort_id": id, "session_id": s.id]', '["cohort_id": id, "active": active]'))
             and announced_once(cohort_change)
             and decodes(programs_swift, 'CohortSession', 'text', 'canDelete') and decodes(programs_swift, 'CohortDetailResponse', 'coordinatorName', 'notes', 'active')
             and decodes(programs_swift, 'CohortRow', 'coordinator', 'startDate', 'endDate')
             and perm437('cohort_choices', 'programs') and perm437('delete_cohort_session', 'programs') and perm437('set_cohort_active', 'programs')
             and reads_input(act437('delete_cohort_session') + php('inc/programs.php'), 'cohort_id', 'session_id') and reads_input(act437('set_cohort_active') + php('inc/programs.php'), 'cohort_id', 'active')
             and sends(act437('cohort_choices'), 'coordinators', 'activities')
             and 'cohort_input(' in api_case('add_cohort') and 'cohort_input(' in php('programs.php')
             and '$acts = [' not in api_case('log_cohort_session'),
             'S21: a new cohort has the coordinator, dates and notes; a logged session is deleted after the website\'s question; cohorts are archived or reactivated and listed by Show')
sessions_block = between(programs_swift, 'Section("Recent sessions") {', 'if let active = d.active {')
static_check('.accessibilityElement(children: .combine)\n                            // 4.37.0 (S21): a visible button after the session\'s one stop.\n                            if s.canDelete {' in sessions_block,
             'S21: each session\'s Delete button is its own stop after the session\'s one stop')

# S22: instructor matching.
matching = between(at_swift, 'struct ATMatchingView: View {', '\n}\n')
static_check(all(s in matching for s in ('label: "Expertise needed"', 'label: "Language / communication"', 'label: "Service area"',
                                         'TypedDateField("Week starting", date: $weekStarting, entries: typed)',
                                         'Picker("Delivery mode", selection: $modality)', '"date": APIDate.day(weekStarting)'))
             and 'estimated hours available of \\(atHoursText(m.capacityHours)) this week.' in at_swift
             and '"Matched: \\(m.matched.isEmpty ? "None specified" : m.matched). Missing: \\(m.missing.isEmpty ? "None" : m.missing)."' in at_swift
             and 'n == 0 ? "No available instructor profiles." : "\\(n) matching instructor\\(n == 1 ? "" : "s")"' in at_swift
             and announced_once(swift_func(matching, 'private func search() async {'))
             and 'Suggestions for the next 7 days' not in at_swift
             and "$need['date']" in php('inc/at_services.php') and "'capacity_hours'" in php('inc/at_services.php'),
             'S22: matching has the website\'s fields with Week starting (sent as date), its row sentences and its count, said once')

# S23: knowledge base general knowledge.
kb_view = between(ai_swift, 'struct KBAskView: View {', '\n}\n')
static_check('Toggle("If no article covers it, answer from general knowledge (marked as not agency procedure)", isOn: $general)' in kb_view
             and 'body: ["question": question, "general": general]' in kb_view and 'steps = (reply["steps"] as? [String]) ?? []' in kb_view
             and 'let message = ([error.localizedDescription] + steps).joined(separator: " ")' in kb_view
             and 'general ? "Answer (general knowledge, not from your articles)" : "Answer"' in ai_swift
             and 'showFormError("Type a question to ask.", in: &error, field: "Your question")' in kb_view
             and decodes(ai_swift, 'KBAnswerReply', 'text', 'sources', 'general')
             and reads_input(api_case('ai_kb'), 'general') and "'steps' =>" in api_case('ai_kb') and 'kb_general_answer(' in api_case('ai_kb')
             and 'kb_general_answer(' in php('kb_ask.php'),
             'S23: the knowledge-base assistant can answer from general knowledge (captioned so), and a question no article covers says the website\'s three steps as one message')

# S24: translate into another language.
translate_view = between(ai_swift, 'struct TranslateView: View {', '\n}\n')
static_check('static let other = "Other (type below)"' in translate_view and 'Text(Self.other).tag(Self.other)' in translate_view
             and 'label: "Other language (letters, spaces, hyphens, apostrophes, periods and parentheses; up to 40 characters)"' in translate_view
             and 'errorName: "Other language"' in translate_view and '.errorField("Text to translate")' in translate_view
             and 'choice == TranslateView.other ? typed.trimmingCharacters(in: .whitespacesAndNewlines) : choice' in ai_swift
             and all(s in ai_swift for s in ('"Paste the text to translate."', '"Type the language to translate into."',
                                              '"The language name can use only letters, spaces, hyphens, apostrophes, periods and parentheses (40 characters maximum)."',
                                              'content.unicodeScalars.count'))
             and 'translate_input_errors(' in api_case('ai_translate') and 'translate_input_errors(' in php('translate.php'),
             'S24: Translate offers "Other (type below)" with the typed language, checks as translate.php does and ties errors to their fields')

# S25: remediation for a client's preferred format.
remediate_view = between(ai_swift, 'struct RemediateView: View {', '\n}\n')
static_check(all(s in ai_swift for s in ('("plain", "Plain language (6th–8th grade)")', '("simplify", "Simplify (shorter sentences)")',
                                         '("largeprint", "Format for large print / low vision")', '("alt", "Alt text for an image (describe it below)")',
                                         '"Targeting the client\'s preferred format: \\(f)."', 'if let clientId, clientId > 0 { body["client_id"] = clientId }',
                                         '"Paste some content first."', 'Shorten the content to 20,000 characters or fewer (it has'))
             and 'remediateBody(mode: mode, content: content, clientId: clientId)' in remediate_view and '.errorField("Content")' in remediate_view
             and decodes(ai_swift, 'RemediateReply', 'text', 'truncated', 'format')
             and 'Label("Make a document accessible for \\(detail.client.name)"' in clients_swift
             and 'RemediateView(clientId: clientId, clientFormat: detail.client.a11yFormat)' in clients_swift
             and 'Provide content.' not in api_case('ai_remediate') and 'remediate_prompt(' in api_case('ai_remediate')
             and reads_input(api_case('ai_remediate'), 'client_id') and 'remediate_prompt(' in php('remediate.php'),
             'S25: remediation uses the website\'s modes and refusals, and from a client targets the client\'s preferred format')

# S26: knowledge base screens.
static_check(all(s in knowledge_swift for s in ('Text(kbMeta(category: a.category, updated: a.updatedAt, author: a.author))',
                                                'updated.flatMap { $0.isEmpty ? nil : "updated " + formatDate($0) }',
                                                '"Article (plain text; blank lines separate paragraphs; start a line with ## for a heading, - for a bullet, 1. for a numbered step; up to 60,000 characters)"',
                                                'Toggle("Publish to client portals (visible to clients)", isOn: $isPublic)',
                                                'Button("Delete permanently", role: .destructive)', '.confirmationDialog("Delete this article permanently?"',
                                                'Text("It does not go to the trash, so this cannot be undone.")',
                                                'Label("Ask the knowledge base", systemImage: "book.closed")', 'if api.aiHas("kb") {',
                                                '"No articles yet." : "No articles match your search."', 'Text("Shared with clients")'))
             and 'separator: " · "' in knowledge_swift,
             'S26: the knowledge base shows "<category> · updated <date> · <author>", the website\'s editor label, tick and delete words, and Ask the knowledge base')

# Confirmations in the new code name the item (S1, S7, S13, S15, S16, S17, S21).
static_check(titles_name_item(equipment_swift, ['Retire'])
             and titles_name_item(clients_swift, ['Record that the release', 'Turn off'])
             and 'confirmationDialog("Move the document \\"\\(trashing?.title ?? "")\\" to the trash?"' in documents_swift
             and 'confirmationDialog(evalConfirmTitle(to)' in eval_swift
             and 'confirmationDialog(consentWithdrawTitle(name: c.signedName ?? "the guardian", date: formatDate(c.signedAt))' in clients_swift
             and 'confirmationDialog(deleteSessionTitle(activity: deletingSession?.activity ?? "", date: formatDate(deletingSession?.sessionDate))' in programs_swift
             and 'confirmationDialog(switchLetterQuestion(name(pendingKey ?? ""))' in letters_swift,
             '4.37.0: every new confirmation names the item it acts on')

static_check('.confirmationDialog("Discard this letter?", isPresented: $askingDiscard, titleVisibility: .visible)' in letters_swift
             and 'Text("What you changed in this letter is not saved.")' in letters_swift
             and 'Button("Discard", role: .destructive) { dismiss() }' in letters_swift and 'Button("Keep editing", role: .cancel) {}' in letters_swift
             and 'Enter the date the request was sent (today or earlier).' in record_fn
             and record_fn.index('today or earlier') < record_fn.index('api.call("record_amendment"')
             and 'Enter the date of the reply (today or earlier).' in reply_fn
             and 'This photo is too large for the phone to convert. Save it as a JPEG first, or upload it from the website.' in upload_swift
             and 'That photo is larger than 25 MB, the most that can be uploaded.' in upload_swift,
             '4.37.0: the letter discard question, the amendment date sentences and the photo conversion message read as Android and the website')

# 4.37.0 review fixes, run for real: the app's own models and helpers are compiled and run on
# the server's reply shapes (no simulator needed).
def swift_decl(text, head):
    """A top-level Swift declaration starting with `head` ("struct X:", "func f("), braces matched."""
    i = text.index('\n' + head) + 1
    j = text.index('{', i)
    depth = 0
    while True:
        if text[j] == '{':
            depth += 1
        elif text[j] == '}':
            depth -= 1
            if depth == 0:
                return text[i:j + 1]
        j += 1


# Item 2 (edited letter): with no separate draft the typed letter and serverLetter are kept, so
# it still counts as edited; show(reply) is not reached on that path.
draft_ai = swift_func(amend_view, 'private func draftAI() async {')
edited_path = between(draft_ai, '} else if edited && recordsRequests {', '} else {')
static_check('let typed = letter, kept = serverLetter' in edited_path and 'letter = typed; serverLetter = kept' in edited_path
             and 'show(reply)' not in edited_path
             and draft_ai.index('if edited, let draft = reply.data.aiDraftText, !draft.isEmpty {') < draft_ai.index('} else if edited && recordsRequests {')
             and 'if editing || aiLetterKept { letter = typed; serverLetter = kept }' in amend_view,
             'S13: an edited letter whose AI draft did not come is kept and still counts as edited; a reload keeps a letter being edited or an AI letter')

run_src = 'import Foundation\n' + '\n'.join([
    swift_decl(swift_sources['API.swift'], 'struct LenientList:'),
    swift_decl(programs_swift, 'struct CohortMember:'),
    swift_decl(programs_swift, 'struct CohortSession:'),
    swift_decl(programs_swift, 'struct CohortInfo:'),
    swift_decl(programs_swift, 'struct CohortDetailResponse:'),
    swift_decl(eval_swift, 'struct EvalSection:'),
    swift_decl(eval_swift, 'func evalApplyDraft('),
    swift_decl(parity_swift, 'func mergeDraft('),
    swift_decl(parity_swift, 'func firstPlaceholder('),
    swift_decl(ai_swift, 'func startRequestPrefill('),
]) + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
let d = JSONDecoder(); d.keyDecodingStrategy = .convertFromSnakeCase
// Item 1: the cohort reply as api.php sends it: the raw row (active 1, dates as text) inside
// cohort, the coordinator, notes and a bool active beside it; one odd session row.
let cohortJSON = """
{"ok":true,"cohort":{"id":4,"name":"Synthetic Cohort","school":null,"coordinator_id":2,"start_date":"2026-09-01","end_date":null,"notes":"Synthetic note","active":1},
 "members":[{"id":7,"name":"Synthetic Client"}],
 "sessions":[{"id":9,"session_date":"2026-10-01","activity":"Workplace Readiness","topic":null,"duration_min":60,"present_n":"1","present_names":["Synthetic Client"],"absent_names":[],"text":"Oct 1, 2026, 60 min","can_delete":true},
             {"id":"odd"}],
 "available":[],"sessions_total":51,"total":51,"limit":50,"coordinator_name":"Synthetic Instructor","notes":"Synthetic note","active":true}
"""
let cohort = try! d.decode(CohortDetailResponse.self, from: Data(cohortJSON.utf8))
check(cohort.active == true && cohort.coordinatorName == "Synthetic Instructor" && cohort.notes == "Synthetic note"
      && cohort.cohort.startDate == "2026-09-01" && cohort.sessions.count == 1 && cohort.sessions[0].canDelete
      && cohort.sessions[0].presentN == 1 && cohort.sessionsTotal == 51,
      "S21: the cohort reply decodes as the server sends it (coordinator, notes and active beside the raw row; an odd session row skipped)")
let archived = try! d.decode(CohortDetailResponse.self, from: Data(#"{"cohort":{"id":4,"name":"X","active":"0"},"members":[],"sessions":[],"available":[],"active":0}"#.utf8))
check(archived.active == false, "S21: active sent as 0 reads as archived")
let older = try! d.decode(CohortDetailResponse.self, from: Data(#"{"cohort":{"id":4,"name":"X"},"members":[],"sessions":[],"available":[]}"#.utf8))
check(older.active == nil && older.coordinatorName == nil, "S21: a 4.36.0 cohort reply still decodes (no archive offered)")
// Item 4: drafts never cut or replace typed text.
check(mergeDraft("", "Draft") == "Draft" && mergeDraft("Typed text  \n", "Draft") == "Typed text\nDraft",
      "S5, S8: a draft fills an empty field, or goes below typed text after one line break")
let long = String(repeating: "x", count: 3990)
check(mergeDraft(long, String(repeating: "y", count: 50)).count == 3990 + 1 + 50, "S5: a merged justification is never cut (the save refuses over 4,000)")
let drafted = try! d.decode([EvalSection].self, from: Data(#"[{"key":"background","label":"Background","text":"AI background","default":false},{"key":"findings","label":"Evaluation findings","text":"AI findings","default":false},{"key":"recommendations","label":"Recommendations","text":"AI recs","default":false}]"#.utf8))
let applied = evalApplyDraft(current: ["background": "Prefilled background", "findings": "My own findings", "recommendations": ""],
                             defaults: ["background": "Prefilled background"], drafted: drafted)
check(applied["background"] == "AI background" && applied["findings"] == "My own findings" && applied["recommendations"] == "AI recs",
      "S7: the AI fills only empty or prefilled sections; a section written in keeps exactly what was typed")
check(firstPlaceholder("Dear [not on file], see [CLIENT].") == "[CLIENT]" && firstPlaceholder("Only [not on file] here.") == nil,
      "AI drafts: any bracketed tag but [not on file] is named as a placeholder")
let rec = startRequestPrefill(String(repeating: "a", count: 3000) + "\n" + String(repeating: "b", count: 2000))
check(rec.unicodeScalars.count == 3000 && !rec.contains("b"), "S6: the request prefill is at most 4,000 characters, cut at a line end")
'''
with tempfile.TemporaryDirectory(prefix='cms-437-') as tmp437:
    (Path(tmp437) / 'main.swift').write_text(run_src)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(tmp437) / 'm'), str(Path(tmp437) / 'main.swift'), '-o', str(Path(tmp437) / 't')], check=True)
    run = subprocess.run([str(Path(tmp437) / 't')], capture_output=True, text=True)
    print(run.stdout, end='')
    static_check(run.returncode == 0, '4.37.0: the cohort decode, draft merges and placeholder rules run as the app runs them')

# 4.38.0: billing and administration in the iPhone app (plan-4380, IPHONE parts of T1-T16;
# static). Each check reads what the app sends and the reply keys it decodes, and that the server
# files read and send the same keys; the page calls the shared helper the API uses and the API
# holds no copy; and the owner's structure rules (buttons outside a row's one stop, confirmations
# that name the item, no hints in new views, money only formatted).
api_438_php = php('inc/api_438.php')
api_php = (root / 'public/api.php').read_text()
api_parity_php = php('inc/api_parity.php')
billing_php = php('inc/billing.php')


def act438(name):
    return php_case(api_438_php, name)


def perm438(action, perm):
    return ("'%s' => '%s'" % (action, perm)) in api_438_php


def api_case438(name):
    return php_case(api_php, name)


invoices_swift = swift_sources['InvoicesView.swift']
auth_swift = swift_sources['AuthorizationsView.swift']
dq_swift = swift_sources['DataQualityView.swift']
counselors_swift = swift_sources['CounselorsView.swift']
contracts_swift = swift_sources['ContractsView.swift']
bookings_swift = swift_sources['BookingsView.swift']
util_swift = swift_sources['UtilizationView.swift']
at_swift = swift_sources['ATServicesView.swift']
search_swift = swift_sources['SearchView.swift']
notifications_swift = swift_sources['NotificationsView.swift']
account_swift = swift_sources['AccountView.swift']
dashboard_swift = swift_sources['DashboardView.swift']
schedule_swift = swift_sources['ScheduleView.swift']
track_swift = swift_sources['TrackDetailView.swift']
invoices_case = php_case(api_parity_php, 'invoices')
new_sheet = between(schedule_swift, 'struct NewSessionSheet: View {', '/// What the Complete session step records with the outcome.')
new_views_438 = {'AuthorizationsView.swift': auth_swift, 'DataQualityView.swift': dq_swift, 'InvoicesView.swift': invoices_swift,
                 # The shared client picker after BookingsView's screens (NewRecordClientPicker) is not this release's.
                 'ContractsView.swift': contracts_swift, 'BookingsView.swift': bookings_swift.split('// MARK: - Client choice for new records')[0],
                 'UtilizationView.swift': util_swift,
                 'CounselorsView.swift': counselors_swift}
static_check(all(no_hint(t) for t in new_views_438.values()),
             '4.38.0: the new and rewritten views carry no accessibilityHint (hints sit inside the labels)')

# T1: the website's row text, money formatted only.
static_check(decodes(invoices_swift, 'InvoiceItem', 'owedText', 'dateLines', 'daysOverdue')
             and 'if let owed = inv.owedText, !owed.isEmpty { return owed }' in invoices_swift
             and 'if let lines = inv.dateLines { return lines.joined(separator: ", ") }' in invoices_swift
             and '"$%.2f"' not in invoices_swift and 'String(format: "$' not in invoices_swift and 'money(inv.totalAmount)' in invoices_swift
             and '"\\(inv.trackTitle) · Authorization \\(inv.authNumber ?? "none")"' in invoices_swift
             and '"Newer invoices"' in invoices_swift and '"Older invoices"' in invoices_swift
             and '"Invoices (page \\(d.page) of \\(d.pages), \\(d.total) in all)"' in invoices_swift
             and 'days outstanding' not in invoices_swift
             and sends(invoices_case, 'owed_text', 'date_lines', 'days_overdue')
             and 'invoice_owed_text(' in invoices_case and 'invoice_balance(' in invoices_case and 'invoice_owed_text(' in php('invoices.php'),
             'T1: invoice rows show the server\'s owed sentence and date lines, money through money(); the API and the page share invoice_owed_text()')
inv_row = swift_func(invoices_swift, 'private func invoiceRow(_ inv: InvoiceItem) -> some View {')
static_check(outside_one_stop(inv_row, 'let row = VStack(alignment: .leading, spacing: 3) {', ['Open invoice \\(inv.invoiceNumber)', 'Button { pendingSubmit = inv }'])
             and 'accessibilityHidden(UIAccessibility.isVoiceOverRunning)' not in inv_row,
             'T1, T5: Open invoice and Mark submitted are visible buttons after the row\'s one stop, reachable by swiping with VoiceOver')

# T2: filters and one invoice.
inv_query = swift_decl(invoices_swift, 'func invoicesQuery(')
static_check(all('("%s", ' % k in inv_query for k in ('status', 'agency', 'month', 'q')) and 'return ["id": String(invoiceId)]' in inv_query
             and '"Invoice month (year and month it was created, as YYYY-MM)"' in invoices_swift and '"Invoice number or client"' in invoices_swift
             and '"Apply filters"' in invoices_swift and '"Clear filters"' in invoices_swift and '"All agencies"' in invoices_swift
             and '"\\(kept) (no invoices)"' in invoices_swift
             and '"Showing one invoice."' in invoices_swift and '"That invoice was not found, or it is not on your caseload."' in invoices_swift
             and '"Show all invoices"' in invoices_swift
             and decodes(invoices_swift, 'InvoicesResponse', 'filters', 'agencies', 'heading', 'requested', 'found')
             and sends(invoices_case, 'filters', 'agencies', 'heading', 'requested', 'found') and 'invoice_list_filters(' in invoices_case
             and 'case .invoice(let id): InvoicesView(invoiceId: id)' in search_swift and 'return api.can("billing") ? .invoice(hit.id) : nil' in search_swift and 'Invoices are worked on the Invoices screen' not in search_swift
             and 'function invoice_filter_sql' not in php('invoices.php') and 'function invoice_filter_sql' in billing_php,
             'T2: the website\'s filters and one invoice by id; a search result opens it; the filter helpers live in billing.php')

# T3: outstanding.
static_check(decodes(invoices_swift, 'InvoiceAgingRow', 'overdue', 'partPaid')
             and '"Outstanding (submitted and not yet settled)"' in invoices_swift and '"Nothing is outstanding."' in invoices_swift
             and 'text += ", \\(money(overdue)) past due"' in invoices_swift
             and sends(invoices_case, 'overdue', 'part_paid') and 'invoice_aging(' in invoices_case and 'invoice_aging(' in php('invoices.php'),
             'T3: each agency says owed, past due and part-paid from the server\'s invoice_aging(), as the page')

# T4: several drafts.
bulk = between(invoices_swift, 'struct BulkSubmitInvoicesSheet: View {', '\n}\n')
static_check('"submit_invoices"' in bulk and '"invoice_ids": ids' in invoices_swift and '"submitted_on": submittedOn' in invoices_swift
             and 'body["idem_key"] = idem.key(for: body)' in bulk
             and all(t in bulk for t in ('"Choose all shown drafts"', '"Choose none"', '"Date they were sent"', '"Mark the chosen invoices submitted"',
                                          '"Mark them submitted"', '"Keep them as drafts"', '"This starts the aging clock on each and cannot be undone."',
                                          '.errorField("Draft invoices")', 'TypedDateField("Date they were sent", date: $sentOn, entries: typed, latest: Date())'))
             and '"Mark \\(n) invoice\\(n == 1 ? "" : "s") submitted as sent on \\(date)?"' in invoices_swift
             and 'confirmationDialog(invoiceBulkConfirmTitle(chosen.count, date:' in bulk
             and '"Mark several drafts submitted"' in invoices_swift and '.prefix(200)' in invoices_swift
             and 'notice = message; announceAfterDismiss(message)' in invoices_swift and 'if let notice { Text(notice)' in invoices_swift
             and '.disabled(reloadingAfterBulk)' in invoices_swift and 'Task { await load(); reloadingAfterBulk = false }' in invoices_swift
             and '"A draft can be marked submitted here. Recording payments and write-offs, and closing denied invoices, are on the website."' in invoices_swift
             and perm438('submit_invoices', 'billing') and reads_input(act438('submit_invoices'), 'invoice_ids', 'submitted_on')
             and sends(act438('submit_invoices'), 'changed', 'refused', 'message')
             and "'submit_invoices'" in api_php[api_php.index('API_IDEM_ACTIONS'):api_php.index('API_IDEM_ACTIONS') + 4000]
             and "'invoice_ids'" in api_php[api_php.index('API_ARRAY_INPUT_KEYS'):api_php.index('API_ARRAY_INPUT_KEYS') + 1500]
             and 'invoice_bulk_submit(' in php('invoices.php') and 'invoice_bulk_submit(' in act438('submit_invoices'),
             'T4: several drafts are marked with the website\'s bulk rules, a retry key and a confirmation naming the count and date')

# T5: the invoice document.
static_check('action: "invoice_document"' in invoices_swift and 'query: ["invoice_id": String(inv.id)], noun: "invoice"' in invoices_swift
             and 'noun.prefix(1).uppercased() + noun.dropFirst() + " copied."' in swift_sources['Parity437.swift']
             and perm438('invoice_document', 'billing') and sends(act438('invoice_document'), 'title', 'text', 'html', 'file')
             and reads_input(act438('invoice_document'), 'invoice_id') and 'invoice_document(' in php('invoice_pdf.php')
             and 'invoice_document(' in act438('invoice_document'),
             'T5: an invoice opens as the website\'s accessible document, to share or copy ("Invoice copied.")')

# T6: incoming authorizations.
start_fn = swift_func(auth_swift, 'private func start(_ r: IncomingAuthReview) async {')
static_check(all(('"%s"' % a) in auth_swift for a in ('incoming_authorizations', 'incoming_authorization', 'read_authorization_email',
                                                      'start_authorization_track', 'dismiss_authorization'))
             and '"Keep it waiting"' in auth_swift and '"Another client, chosen below"' in auth_swift
             and 'confirmationDialog("Dismiss authorization \\(review?.authNumber ?? "") without starting a track?"' in auth_swift
             and '"The authorization email, including the line Authorization Number (required)"' in auth_swift
             and '"Which client is this for? (required)"' in auth_swift and '"No authorization emails are waiting."' in auth_swift
             and '"Read the email"' in auth_swift and '"Start the track from this authorization"' in auth_swift and '"The email as received"' in auth_swift
             and '["id": id, "client_id": choice != 0 ? choice : other, "set_counselor": setCounselor]' in auth_swift
             and 'body["idem_key"] = startIdem.key(for: body)' in start_fn
             and 'announce(reply.notices' not in start_fn and 'notices: reply.notices)' in start_fn and 'notices: s.notices)' in auth_swift
             and 'ForEach(Array(notices.enumerated()), id: \\.offset) { _, n in Text(n)' in track_swift
             and '.onAppear { if !notices.isEmpty { announceAfterDismiss(notices.joined(separator: " ")) } }' in track_swift
             and '.errorField("Another client")' in auth_swift
             and 'AuthorizationReviewView(emailId: row.id, onDismissed: dismissedHere)' in auth_swift
             and re.search(r'if let onDismissed \{\s*onDismissed\(message\)\s*dismissView\(\)', auth_swift) is not None
             and 'notice = message' in swift_func(auth_swift, 'private func dismissedHere(_ message: String) {')
             and 'Text("The budget is now \\(money(current)).")' in contracts_swift
             and 'current: data?.contract.amount ?? 0' in contracts_swift and 'choice == 0 ? "Another client" : "Which client is this for?"' in auth_swift
             and 'prefill: s.prefill, incomingAuth: emailId' in auth_swift
             and 'if let incomingAuth, trackId == nil { body["incoming_auth"] = incomingAuth }' in track_swift
             and 'if trackId == nil, let prefill { apply(prefill)' in track_swift
             and decodes(auth_swift, 'IncomingAuthReview', 'statusText', 'notApproved', 'already', 'details', 'matches', 'presetClientId',
                         'otherClients', 'counselor', 'emailText')
             and sends(api_438_php, 'status_text', 'not_approved', 'already', 'details', 'matches', 'preset_client_id', 'other_clients',
                       'counselor', 'email_text', 'notices', 'prefill', 'heading')
             and reads_input(act438('start_authorization_track'), 'id', 'client_id', 'set_counselor')
             and reads_input(act438('read_authorization_email'), 'email_text')
             and all(perm438(a, 'clients') for a in ('incoming_authorizations', 'incoming_authorization', 'read_authorization_email',
                                                      'start_authorization_track', 'dismiss_authorization'))
             and 'case "authorizations.php":' in notifications_swift and 'case .authorization(let id): AuthorizationReviewView(emailId: id)' in notifications_swift
             and 'MoreToolLink(title: "Incoming authorizations"' in dashboard_swift
             and 'incoming_authorization_start(' in php('authorizations.php') and 'UPDATE incoming_authorizations' not in php('authorizations.php'),
             'T6: authorization emails are listed, pasted, reviewed, started with the prefill (incoming_auth sent) or dismissed; the alert opens them')

# T7, T8: several sessions at once and the meeting link.
plan_body = swift_decl(schedule_swift, 'func sessionPlanBody(')
schedule_case = api_case438('schedule_session')
static_check(all('"%s"' % k in plan_body for k in ('plan_pattern', 'plan_days', 'plan_until', 'plan_dates', 'plan_ok'))
             and 'default: return [:]' in plan_body and '"plan_preview"' in new_sheet and 'request["meeting_make"] = meetingMake' in new_sheet
             and 'hasPrefix("Authorization review:")' not in schedule_swift and 'authorizationReviewPrefix' not in schedule_swift
             and '"I reviewed these warnings and approve this booking despite them."' in new_sheet and 'Section("Check before booking")' in new_sheet
             and '"location": location,' in new_sheet and '"location": isRemote ? "" : location' not in new_sheet
             and '"More than one session: several days a week, a list of dates, or the whole authorization"' in new_sheet
             and 'TypedDateField("Last date", day: .typedDay(on: $planUntilSet, $planUntil), entries: typed, allowsEmpty: true,' in new_sheet and '"Dates (one per line, month/day/year, optionally with a time)"' in new_sheet and 'TypedDateRules.dateLines(planDates, today: TypedDay.today)' in new_sheet
             and '"Book these \\(planPreview.sessions.count) sessions"' in new_sheet and '"The sessions this books (\\(n))"' in schedule_swift
             and '"Make the meeting link (in the instructor\'s own connected account, instead of typing one)"' in new_sheet
             and '[PlanPatternOption(key: "", label: "No")] + providers' in schedule_swift
             and 'if isRemote && meetingMake.isEmpty {' in new_sheet and '.errorField("Training track")' in new_sheet
             and '"Days of the week (several days, or the whole authorization) (required)"' in new_sheet and '"meeting_url": isRemote && meetingMake.isEmpty ? link : ""' in new_sheet
             and 'result.meetingWhy' in new_sheet and 'result.message ??' in new_sheet
             and all(s in new_sheet for s in ('"Enter a number of weeks from 1 to 26 (1 is a single session)."', '"Give the last date, or a number of weeks from 1 to 52."',
                                               '"Choose at least one day of the week."', '"Write at least one date, one per line."'))
             and decodes(schedule_swift, 'BookingOptions', 'planPatterns', 'weekdays', 'maxSessions', 'meetingProviders')
             and sends(act438('booking_options'), 'plan_patterns', 'weekdays', 'max_sessions', 'meeting_providers') and perm438('booking_options', 'schedule')
             and 'session_plan(' in schedule_case and "'+' . $w . ' week'" not in schedule_case
             and "'plan_preview' =>" in schedule_case and sends(schedule_case, 'meeting_why', 'series_words', 'message')
             and reads_input(schedule_case, 'meeting_make') and "'mobile')" in schedule_case and 'session_make_meeting(' in schedule_case
             and 'session_plan_lines(' in php('schedule.php') and 'session_meeting_make_error(' in php('schedule.php')
             and "'plan_days'" in api_php[api_php.index('API_ARRAY_INPUT_KEYS'):api_php.index('API_ARRAY_INPUT_KEYS') + 1500],
             'T7, T8: the booking form sends the website\'s plan fields and the meeting provider, shows the preview, approves either kind of warning, and keeps a remote location')

# T9: the counselor portal.
static_check(decodes(counselors_swift, 'CounselorRow', 'statusLines') and 'if let lines = c.statusLines { return lines }' in counselors_swift
             and 'confirmation = r.message ??' in counselors_swift and decodes(counselors_swift, 'PortalSendReply', 'message', 'expiresAt')
             and '"Email a portal link to \\(pendingSend?.displayName ?? "")?"' in counselors_swift and 'Text("Any previous link stops working.")' in counselors_swift
             and '"Turn off the portal link for \\(pendingRevoke?.displayName ?? "")?"' in counselors_swift
             and 'Text("It stops working at once, and they need a new link to get back in.")' in counselors_swift
             and 'VoiceOverRows.children' not in counselors_swift
             and "'status_lines'" in api_php and 'vrc_portal_send(' in api_case438('send_vrc_portal') and 'vrc_portal_send(' in php('counselors.php')
             and sends(api_case438('send_vrc_portal'), 'message', 'expires_at')
             and 'Each new browser session asks for a 6-digit code emailed to you. Keep this link private.' not in api_php,
             'T9: counselors show the server\'s status lines and sentences; the link buttons sit outside the row\'s one stop; one shared send helper')

# T10, T11: contracts.
detail = between(contracts_swift, 'struct ContractDetail: View {', '\nstruct ContractDeliverableSheet')
static_check('moneyInput(raw)' in contracts_swift and 'checkedAmount(' not in contracts_swift and '{1,10}' in contracts_swift
             and '"Budget in dollars (for example 50000 or 50,000.00)"' in contracts_swift
             and '"Amount in dollars (required; for example 1250 or 1,250.00)"' in contracts_swift
             and '"Notes (optional; up to 500 characters)"' in contracts_swift and '"Notes (optional; up to 2,000 characters)"' in contracts_swift
             and 'deliverableStatuses.filter { $0 != current }' in contracts_swift and 'deliverableStatusChoices(del.status)' in detail
             and decodes(contracts_swift, 'ContractResponse', 'pct', 'remaining', 'overBudget', 'daysText')
             and decodes(contracts_swift, 'ContractRow', 'pct', 'openDeliverables', 'endsText')
             and decodes(contracts_swift, 'ContractDeliverable', 'notes', 'overdue') and decodes(contracts_swift, 'ContractSpend', 'by')
             and sends(api_case438('contract'), 'pct', 'remaining', 'over_budget', 'days_text') and sends(api_case438('contracts'), 'pct', 'open_deliverables', 'ends_text')
             and 'function contract_money_in' not in php('contracts.php'),
             'T10: contract money as the website types it (10 digits, $ and commas), the server\'s percent, remainder and end phrase, deliverable notes')
static_check(all('"op": "%s"' % op in contracts_swift for op in ('set_budget', 'set_active', 'delete_deliverable', 'delete_spend'))
             and '["show": wanted]' in contracts_swift and '"Active contracts"' in contracts_swift and '"Closed contracts"' in contracts_swift
             and '"Change budget"' in contracts_swift and '"Budget in dollars (required)"' in contracts_swift and '"Save budget"' in contracts_swift
             and '"Close contract"' in detail and '"Reopen contract"' in detail and 'Button("Keep it", role: .cancel)' in detail
             and '"Remove the deliverable \\(title)?"' in contracts_swift and '"Remove the spend entry \\(money(amount)) on \\(formatDate(date))?"' in contracts_swift
             and 'confirmationDialog(contractRemoveTitle(deliverable:' in detail and 'confirmationDialog(contractRemoveTitle(spendAmount:' in detail
             and 'b["idem_key"] = opIdem.key(for: b)' in detail
             and all("'%s'" % op in api_case438('contract_update') for op in ('set_budget', 'set_active', 'delete_deliverable', 'delete_spend'))
             and reads_input(api_case438('contracts'), 'show') and reads_input(api_case438('add_contract') + php('inc/contracts.php'), 'notes')
             and 'contract_set_budget(' in php('contracts.php'),
             'T11: change budget, close and reopen, remove a deliverable or spend (named in the question), the closed list and contract notes')
del_row = swift_func(contracts_swift, '@ViewBuilder private func deliverableRow(_ del: ContractDeliverable) -> some View {')
static_check(outside_one_stop(del_row, 'VStack(alignment: .leading, spacing: 2) {', ['Menu {', 'Button("Remove", role: .destructive)']),
             'T10, T11: a deliverable\'s status menu and Remove are visible after its one stop')

# T12: bookings.
book_row = swift_func(bookings_swift, '@ViewBuilder private func row(_ b: Booking) -> some View {')
static_check('["view": "cancelled"]' in bookings_swift and 'case "past": return ["past": "1"]' in bookings_swift
             and 'pastList = p.bookings.filter { !upcomingIds.contains($0.id) }' in bookings_swift
             and '.disabled(busy)' in book_row and 'guard !busy else { return }' in swift_func(bookings_swift, 'private func setStatus(_ b: Booking, _ to: String) async {')
             and decodes(bookings_swift, 'Booking', 'typeLabel', 'whenText') and 'Cancelled bookings are removed from this list.' not in bookings_swift
             and '"Upcoming"' in bookings_swift and '"Including past"' in bookings_swift and '"Cancelled bookings"' in bookings_swift
             and '"No cancelled bookings."' in bookings_swift and '"Cancel the \\(label) booking for \\(client)?"' in bookings_swift
             and 'Text(newServer ? "It moves to the cancelled list, where it can be restored."' in bookings_swift
             and 'TypedDateField("Booking date", day: .typedDay(on: $whenKnown, $neededAt), entries: typed, allowsEmpty: true)' in bookings_swift
             and 'if whenKnown { body["needed_at"]' in bookings_swift
             and '"Estimated cost in dollars (optional; up to 99,999,999.99)"' in bookings_swift and '{1,8}' in bookings_swift
             and 'checkedAmount(' not in bookings_swift and '"booking_type_labels"' in bookings_swift
             and outside_one_stop(book_row, 'VStack(alignment: .leading, spacing: 3) {', ['Menu {'])
             and sends(api_case438('bookings'), 'type_label', 'when_text') and reads_input(api_case438('bookings'), 'view')
             and "'booking_type_labels' =>" in php('inc/api_more.php')
             and 'booking_set_status(' in php('access_bookings.php') and 'const BOOKING_TYPE_LABELS' not in php('access_bookings.php'),
             'T12: bookings show the cancelled list with restore, the website\'s label and wording, an 8-digit cost and an optional date')

# T13: utilization.
util_case = api_case438('utilization')
static_check('"Team utilization"' in util_swift and '" at or above target"' in util_swift and '["period": preset]' in util_swift
             and 'on target is 85%' not in util_swift.lower() and 'utilBand' not in util_swift
             and all(t in util_swift for t in ('"Billable hours delivered"', '"Billable value"', '"Weeks in period"', '"Staff utilization"',
                                                '"Summary for \\(formatDate(d.from)) to \\(formatDate(d.to))"', ': no target"'))
             and 'String(format: "$' not in util_swift and 'money(r.value)' in util_swift
             and decodes(util_swift, 'UtilizationReply', 'period', 'presets', 'notes', 'weeks', 'footer', 'scopedNote')
             and decodes(util_swift, 'UtilStaffRow', 'atOrAbove')
             and sends(util_case, 'period', 'presets', 'notes', 'weeks', 'footer', 'scoped_note', 'at_or_above')
             and 'utilization_report(' in util_case and 'report_period(' in util_case and 'SUM(CASE WHEN w.invoice_id IS NULL' not in util_case,
             'T13: utilization uses the remembered period and the website\'s wording and figures; the API calls the shared helper')

# T14: service profitability.
static_check('"submitted to funder \\(money(invoiced))' in at_swift and 'hours missing cost rate' in at_swift
             and 'groups: ATProfitGroups?' in at_swift and 'if let g = report?.groups' in at_swift
             and 'specifier: "%.2f"' not in at_swift and '"Training track"' in at_swift and '"Linked contract"' in at_swift
             and '"No invoiced tracks to report yet."' in at_swift
             # at_api.php writes its arrays without spaces ('groups'=>).
             and all(re.search(r"'%s'\s*=>" % k, php('inc/at_api.php')) for k in ('groups', 'intro', 'footer', 'label', 'unpriced_hours'))
             and 'at_profit_groups(' in php('inc/at_api.php'),
             'T14: profitability uses the server\'s group totals and the website\'s words, money through money()')

# T15: data quality and the documentation audit.
static_check('"data_quality"' in dq_swift and '"doc_audit"' in dq_swift and '"None."' in dq_swift and '"What this checks"' in dq_swift
             and all(t in dq_swift for t in ('"Active clients"', '"With gaps"', '"Total findings"'))
             and '"\\(heading) (\\(n))"' in dq_swift and '👍' not in dq_swift
             and decodes(dq_swift, 'DocAuditReply', 'intro', 'active', 'withGaps', 'totalFindings', 'rows', 'checks', 'footnote', 'empty')
             and sends(act438('doc_audit'), 'intro', 'active', 'with_gaps', 'total_findings', 'rows', 'checks', 'footnote', 'empty')
             and sends(act438('data_quality'), 'scoped', 'summary', 'sections') and perm438('data_quality', 'clients') and perm438('doc_audit', 'clients')
             and 'MoreToolLink(title: "Data quality", subtitle: "Likely duplicate clients and records to tidy before a report is due."' in dashboard_swift
             and 'doc_audit_findings(' in php('doc_audit.php'),
             'T15: data quality and the documentation audit are listed read-only as the website, each row opening its client')

# T16: the organisation's name.
static_check('org = me.org' in swift_sources['API.swift'] and 'let org: String?' in swift_sources['API.swift']
             and 'Text("Organisation: \\(org)")' in account_swift
             and '.accessibilityElement(children: .combine)' in between(account_swift, 'private func accountSection(', 'header: { sectionHeader("Your account") }')
             and account_swift.index('Text("Organisation: \\(org)")') < account_swift.index('LabeledContent("Name", value: s.name)')
             and "'org' => brand('org')" in api_case438('me'),
             'T16: Account shows the organisation\'s name from me first')

# T4, T6, T11, T12: every new confirmation names the item.
static_check(titles_name_item(auth_swift, ['Dismiss']) and titles_name_item(counselors_swift, ['Email', 'Turn off']),
             '4.38.0: every new confirmation names the item it acts on')

# 4.38.0: a retry key reused with different details (the server's 409 with idem_conflict true) is
# never a success: call and callDict throw it with the server's sentence, the form's IdemKey takes a
# fresh key (only network and processing keep it), and an offline entry that gets it is kept with
# the reason (checked before the check-in 409 that counts as done).
api_swift_438 = swift_sources['API.swift']
call_fn = swift_func(api_swift_438, 'func call<T: Decodable>(_ action: String, method: String = "GET",')
dict_fn = swift_func(api_swift_438, 'func callDict(_ action: String, method: String = "GET",')
keeps_fn = swift_func(swift_sources['DocumentsToSign.swift'], 'static func keeps(_ error: Error) -> Bool {')
queue_src = api_swift_438[api_swift_438.index('var refused: [UUID: String] = [:]'):]
static_check('let idemConflict: Bool? }' in api_swift_438 and 'case idemConflict(String)' in api_swift_438
             and 'throw APIError.idemConflict(errorBody.error ?? APIError.idemConflictMessage)' in call_fn
             and call_fn.index('throw APIError.idemConflict') < call_fn.index('return try decoder.decode(T.self, from: data)')
             and '(obj["idem_conflict"] as? Bool) == true' in dict_fn and 'throw APIError.idemConflict(' in dict_fn
             and 'idemConflict' not in keeps_fn and 'case APIError.network, APIError.processing: return true' in keeps_fn
             and 'refused[item.id] = body.error ?? APIError.idemConflictMessage' in queue_src
             and queue_src.index('body.idemConflict == true') < queue_src.index('item.action == "check_in_session"')
             and 'done.insert(item.id)' not in between(queue_src, 'body.idemConflict == true', 'item.action == "check_in_session"')
             and "'idem_conflict' => true" in php('inc/api_parity.php')
             and 'This was already sent once with different details, and that earlier send may have been saved.' in api_swift_438,
             '4.38.0: a retry key reused with different details is said with the server\'s sentence, never a success; the form gets a fresh key; an offline entry keeps it as its reason')

# Run for real: the app's own models and helpers, compiled on the server's reply shapes.
run438 = 'import Foundation\n' + '\n'.join([
    'func formatDate(_ raw: String?) -> String { raw ?? "—" }',
    'func formatDateTime(_ raw: String) -> String { raw }',
    'func hoursSpoken(_ h: Double) -> String { "\\(h) hours" }',
    swift_decl(swift_sources['API.swift'], 'struct LenientList:'),
    swift_decl(swift_sources['ProcurementView.swift'], 'func money('),
    swift_decl(track_swift, 'func moneyInput('),
    swift_decl(util_swift, 'func utilHours('),
    swift_decl(util_swift, 'struct UtilStaffRow:'), swift_decl(util_swift, 'struct UtilPreset:'), swift_decl(util_swift, 'struct UtilizationReply:'),
    swift_decl(util_swift, 'func utilizationRowTitle('), swift_decl(util_swift, 'func utilizationRowDetail('),
    swift_decl(invoices_swift, 'struct InvoiceItem:'), swift_decl(invoices_swift, 'struct InvoiceAgingRow:'),
    swift_decl(invoices_swift, 'struct InvoiceFilters:'), swift_decl(invoices_swift, 'struct InvoicesResponse:'),
    swift_decl(invoices_swift, 'func invoiceStatusLine('), swift_decl(invoices_swift, 'func invoiceDatesLine('),
    swift_decl(invoices_swift, 'func invoiceAmountLine('),
    swift_decl(invoices_swift, 'func invoiceAgingLine('), swift_decl(invoices_swift, 'func invoicesQuery('),
    swift_decl(invoices_swift, 'func invoiceAgencyChoices('), swift_decl(invoices_swift, 'func invoiceFirstDrafts('),
    swift_decl(invoices_swift, 'func invoiceBulkConfirmTitle('),
    swift_decl(auth_swift, 'struct AuthDetail:'), swift_decl(auth_swift, 'struct AuthMatch:'), swift_decl(auth_swift, 'struct AuthOtherClient:'),
    swift_decl(auth_swift, 'struct AuthCounselor:'), swift_decl(auth_swift, 'struct IncomingAuthReview:'), swift_decl(auth_swift, 'struct StartAuthReply:'),
    swift_decl(auth_swift, 'func authClientChoices('), swift_decl(auth_swift, 'func startAuthBody('),
    swift_decl(schedule_swift, 'struct PlanPatternOption:'), swift_decl(schedule_swift, 'struct PlanWeekday:'),
    swift_decl(schedule_swift, 'struct BookingOptions:'), swift_decl(schedule_swift, 'func sessionPlanBody('),
    swift_decl(schedule_swift, 'func sessionPlanWeeksLimit('),
    swift_decl(contracts_swift, 'func contractMoneyText('), swift_decl(contracts_swift, 'struct ContractRow:'),
    swift_decl(contracts_swift, 'func contractRowLines('), swift_decl(bookings_swift, 'func bookingCostText('),
    swift_decl(bookings_swift, 'func bookingsQuery('), swift_decl(auth_swift, 'func authNoMatchText('),
    swift_decl(at_swift, 'struct ATProfitGroup:'), swift_decl(at_swift, 'struct ATProfitGroups:'),
]) + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
let d = JSONDecoder(); d.keyDecodingStrategy = .convertFromSnakeCase
let invJSON = """
{"ok":true,"invoices":[{"id":9,"invoice_number":"INV-0009","status":"Submitted","client_id":3,"client_name":"Synthetic Client","track_title":"Synthetic Track",
 "auth_number":null,"funding_agency":"Synthetic VR","hours":12.5,"total_amount":1250.01,"paid_amount":100.0,"balance":1149.99,"short_paid":true,
 "written_off":0.01,"due_date":"2026-11-16","closed_reason":null,"days_outstanding":40,"created_at":"2026-10-01","submitted_at":"2026-10-10","paid_at":"2026-10-20",
 "can_open_client":true,"owed_text":"$1,149.99 owed (part-paid), 3 days past due","date_lines":["Created Oct 1, 2026","Submitted Oct 10, 2026","Due Nov 16, 2026"],"days_overdue":3},
 {"id":10,"invoice_number":"INV-0010","status":"Draft","created_at":"2026-09-01","owed_text":null,"date_lines":["Created Sep 1, 2026"],"days_overdue":null},
 {"id":11,"invoice_number":"INV-0011","status":"Draft","created_at":"2026-08-01","date_lines":[]}, {"id":"odd"}],
 "status":"","total":3,"page":1,"pages":1,
 "outstanding":[{"funding_agency":"Synthetic VR","count":2,"amount":12500000.0,"oldest_days":40,"overdue":0,"part_paid":1},
                {"funding_agency":"","count":1,"amount":50.5,"oldest_days":null,"overdue":50.5,"part_paid":0}],
 "unbilled":10.0,"filters":{"status":"","agency":"Synthetic VR","month":"","q":""},"agencies":["Synthetic VR"],"heading":"All invoices for Synthetic VR","requested":false,"found":null}
"""
let inv = try! d.decode(InvoicesResponse.self, from: Data(invJSON.utf8))
check(inv.invoices.count == 3 && inv.heading == "All invoices for Synthetic VR" && inv.filters?.agency == "Synthetic VR" && inv.agencies == ["Synthetic VR"],
      "T1, T2: the invoices reply decodes as the server sends it (one odd row skipped)")
check(invoiceStatusLine(inv.invoices[0]) == "$1,149.99 owed (part-paid), 3 days past due"
      && invoiceDatesLine(inv.invoices[0]) == "Created Oct 1, 2026, Submitted Oct 10, 2026, Due Nov 16, 2026"
      && invoiceStatusLine(inv.invoices[1]) == "Draft" && invoiceAmountLine(inv.invoices[0]) == "$1,250.01, 12.5 hours",
      "T1: the row shows the server's sentence and date lines; the amount line only formats the server's total and hours")
check(invoiceAgingLine(inv.outstanding[0]) == "Synthetic VR: $12,500,000.00 owed, $0.00 past due. 2 invoices (1 part-paid), oldest 40 days."
      && invoiceAgingLine(try! d.decode(InvoiceAgingRow.self, from: Data(#"{"funding_agency":"B","count":1,"amount":1,"oldest_days":1,"overdue":0}"#.utf8))) == "B: $1.00 owed, $0.00 past due. 1 invoice, oldest 1 day."
      && invoiceAgingLine(inv.outstanding[1]) == "No agency: $50.50 owed, $50.50 past due. 1 invoice.",
      "T3: each agency's line says the past-due amount ($0.00 too), part-paid only when there is some, 1 invoice")
let olderJSON = #"{"invoices":[{"id":1,"invoice_number":"INV-1","status":"Paid","balance":5,"short_paid":true,"created_at":"2026-01-01"}],"total":1,"page":1,"pages":1,"outstanding":[{"funding_agency":"A","count":1,"amount":5}],"unbilled":0}"#
let older = try! d.decode(InvoicesResponse.self, from: Data(olderJSON.utf8))
check(older.heading == nil && invoiceStatusLine(older.invoices[0]) == "Paid: $5.00 still owed" && invoiceAgingLine(older.outstanding[0]) == "A: $5.00 owed. 1 invoice.",
      "T1, T3: a 4.37.0 server's reply still reads (no filters, its own part-paid line)")
check(invoicesQuery(status: "Draft", agency: " ", month: "2026-10", q: "", page: 2, invoiceId: nil) == ["page": "2", "status": "Draft", "month": "2026-10"]
      && invoicesQuery(status: "Draft", agency: "X", month: "", q: "", page: 1, invoiceId: 7) == ["id": "7"],
      "T2: blank filters are left out; one invoice by id sends only the id")
let choices = invoiceAgencyChoices(["Synthetic VR"], kept: "Old Agency")
check(choices.count == 2 && choices[1].label == "Old Agency (no invoices)" && invoiceAgencyChoices(["A"], kept: "A").count == 1,
      "T2: a kept agency not on the list reads \"(no invoices)\"")
let drafts = invoiceFirstDrafts(inv.invoices)
check(drafts.map(\.id) == [11, 10] && invoiceBulkConfirmTitle(2, date: "Nov 19, 2026") == "Mark 2 invoices submitted as sent on Nov 19, 2026?",
      "T4: drafts oldest first; the confirmation names the count and the date")
let reviewJSON = """
{"ok":true,"id":5,"auth_number":"A-123","status":"New","track_id":null,"status_text":null,"not_approved":true,"already":["Already on a track: X for Y."],
 "details":[{"label":"Client name in the email","value":"Synthetic Client"},{"label":"Amount","value":"$1,000.00"}],
 "matches":[{"id":3,"text":"Synthetic Client (Active)"}],"preset_client_id":3,"other_clients":[{"id":3,"name":"Synthetic Client"},{"id":4,"name":"Other Client"}],
 "counselor":{"text":"Synthetic Counselor c@example.test","confirmed":false,"preticked":false},"email_text":"Authorization Number: A-123"}
"""
let review = try! d.decode(IncomingAuthReview.self, from: Data(reviewJSON.utf8))
check(review.notApproved && review.details.count == 2 && review.presetClientId == 3 && review.counselor?.confirmed == false && review.otherClients.count == 2,
      "T6: the review decodes as api_438 sends it")
let started = try! d.decode(StartAuthReply.self, from: Data(#"{"ok":true,"client_id":3,"notices":["n"],"prefill":{"title":"AT","authorized_hours":"10","incoming_auth":"5"},"heading":"New training track for Synthetic Client"}"#.utf8))
check(started.clientId == 3 && started.prefill["authorized_hours"] == "10" && started.prefill["incoming_auth"] == "5",
      "T6: the start reply's prefill reads as strings")
let ch = authClientChoices(review.matches)
check(ch.last?.label == "Another client, chosen below" && ch.last?.tag == 0
      && (startAuthBody(id: 5, choice: 0, other: 4, setCounselor: true)["client_id"] as? Int) == 4
      && (startAuthBody(id: 5, choice: 3, other: 4, setCounselor: false)["client_id"] as? Int) == 3,
      "T6: \"Another client, chosen below\" is last; the other client is sent only when it is chosen")
let opts = try! d.decode(BookingOptions.self, from: Data(#"{"ok":true,"plan_patterns":[{"key":"weekly","label":"Once, or weekly on the same day"},{"key":"days","label":"On several days each week"}],"weekdays":[{"n":1,"label":"Monday"}],"max_sessions":100,"meeting_providers":[{"key":"zoom","label":"In Zoom"}]}"#.utf8))
check(opts.planPatterns.count == 2 && opts.weekdays[0].n == 1 && opts.meetingProviders[0].label == "In Zoom", "T7, T8: booking_options decodes")
check(sessionPlanBody(pattern: "weekly", days: [1], until: "2026-12-01", dates: "x", ok: "h").isEmpty
      && (sessionPlanBody(pattern: "days", days: [1, 3], until: nil, dates: "", ok: nil)["plan_days"] as? [Int]) == [1, 3]
      && sessionPlanBody(pattern: "days", days: [1], until: nil, dates: "", ok: nil)["plan_until"] == nil
      && (sessionPlanBody(pattern: "dates", days: [1], until: nil, dates: "2026-11-03", ok: "abc")["plan_ok"] as? String) == "abc"
      && sessionPlanBody(pattern: "dates", days: [1], until: nil, dates: "2026-11-03", ok: nil)["plan_days"] == nil
      && sessionPlanWeeksLimit("days") == 52 && sessionPlanWeeksLimit("weekly") == 26,
      "T7: weekly sends no plan fields (a 4.37.0 body); each pattern only its own; 52 weeks only for several days")
check(contractMoneyText("$12,500,000.00") == "12500000.00" && contractMoneyText("12,50") == nil && contractMoneyText("12345678901") == nil
      && contractMoneyText("") == "" && bookingCostText("12,345,678.90") == "12345678.90" && bookingCostText("123,456,789.00") == nil,
      "T10, T12: contract money takes $ and commas up to 10 digits, refuses 12,50; a booking cost up to 8 digits")
let crow = try! d.decode(ContractRow.self, from: Data(#"{"id":1,"name":"C","amount":10000,"spent":2900,"status":"Active","end_date":"2026-12-01","pct":29,"open_deliverables":1,"ends_text":"— ending soon"}"#.utf8))
check(contractRowLines(crow) == ["$2,900.00 of $10,000.00 (29%)", "ends 2026-12-01 — ending soon", "1 open deliverable"],
      "T10: a contract's list lines use the server's percent and end phrase")
check(bookingsQuery("past") == ["past": "1"] && bookingsQuery("upcoming")["view"] == "upcoming" && bookingsQuery("cancelled") == ["view": "cancelled"],
      "T12: the history is asked for with past=1 and no view (view=past would list the upcoming bookings again)")
check(authNoMatchText("not given") == "Add the client first, or choose another client below."
      && authNoMatchText("") == "Add the client first, or choose another client below."
      && authNoMatchText("Synthetic Client") == "No client record is named Synthetic Client. Add the client first, or choose another client below.",
      "T6: no \"named not given\": the name is said only when the email gives one")
let util = try! d.decode(UtilizationReply.self, from: Data(#"{"ok":true,"from":"2026-10-01","to":"2026-12-31","period":"this_quarter","presets":[{"key":"this_quarter","label":"This quarter"}],"notes":[],"org_util":100,"weeks":13.1,"caseload_scoped":false,"scoped_note":null,"footer":"F","total_delivered":10,"total_value":1250.005,"former_staff_delivered":0,"former_staff_value":0,"no_target_delivered":0,"rows":[{"name":"Synthetic Instructor","weekly":10,"delivered":131,"value":1250.01,"clients":1,"expected":131,"util":100,"no_target":false,"at_or_above":true},{"name":"No Target","weekly":0,"delivered":2,"value":0,"clients":1,"expected":0,"util":0,"no_target":true,"at_or_above":false}]}"#.utf8))
check(utilizationRowTitle(util.rows[0]) == "Synthetic Instructor: 100% at or above target" && utilizationRowTitle(util.rows[1]) == "No Target: no target"
      && utilizationRowDetail(util.rows[0]) == "131 of 131 expected hours · 1 client · $1,250.01 value" && util.weeks == 13.1 && util.period == "this_quarter",
      "T13: utilization rows read as the website's, the server's value formatted")
let groups = try! d.decode(ATProfitGroups.self, from: Data(#"{"service":[{"label":"Assistive Technology","invoiced":1250.01,"received":100,"cost":50,"margin":1200.01,"unpriced_hours":2}],"contract":{"Unallocated":{"invoiced":5,"received":0,"cost":0,"margin":5,"unpriced_hours":0}}}"#.utf8))
check(groups.service.first?.label == "Assistive Technology" && groups.service.first?.margin == 1200.01 && groups.contract.first?.label == "Unallocated",
      "T14: the server's group totals read as a list or keyed by name, never added here")
'''
with tempfile.TemporaryDirectory(prefix='cms-438-') as tmp438:
    (Path(tmp438) / 'main.swift').write_text(run438)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(tmp438) / 'm'), str(Path(tmp438) / 'main.swift'), '-o', str(Path(tmp438) / 't')], check=True)
    run = subprocess.run([str(Path(tmp438) / 't')], capture_output=True, text=True)
    print(run.stdout, end='')
    static_check(run.returncode == 0, '4.38.0: the invoice, authorization, booking, contract, utilization and profitability models and helpers run as the app runs them')

source = (root / 'ios/Sources/API.swift').read_text()
source = source.split('extension Color {')[0]
source = source.replace('import SwiftUI', '').replace(': ObservableObject', '')
source = source.replace('@Published ', '')
source = re.sub(r'@AppStorage\("[^" ]+"\) ', '', source)
source = source.replace('URLSession.shared', 'testSession')
a = source.index('    private var queueURL: URL {')
b = source.index('    private func loadQueue()', a)
source = source[:a] + '    private var queueURL: URL { testQueueURL }\n' + source[b:]
# Do not inspect or migrate any real Application Support or Documents files.
source = source.replace('FileManager.default.urls(for: .documentDirectory, in: .userDomainMask)[0]', 'testQueueURL.deletingLastPathComponent().appendingPathComponent("legacy")')
# Nor any real Application Support folder (the lost-phone wipe removes Drafts and OfflineCache there).
source = source.replace('FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]', 'testQueueURL.deletingLastPathComponent().appendingPathComponent("support")')
source = source.replace('UserDefaults.standard', 'testDefaults')
prefix = r'''
import Foundation
import CryptoKit
let testDefaults = UserDefaults(suiteName: "cms-queue-tests-" + UUID().uuidString)!
let testQueueURL = URL(fileURLWithPath: ProcessInfo.processInfo.environment["CMS_QUEUE_TEST_PATH"]!)
enum Keychain {
    static func save(_ value: String, for key: String) {}
    static func load(_ key: String) -> String { "" }
}
// API.swift built for macOS takes its Mac branches (4.41.0): the Mac clipboard is not touched here.
@MainActor enum MacPasteboard {
    static func copy(_ text: String) -> Int { 0 }
    static func clear(ifStill count: Int?) {}
}
// The iPhone's wording is checked here; the Mac's is checked with PlatformCompat.swift itself.
enum Platform { static func onDevice(_ text: String) -> String { text } }
final class StubProtocol: URLProtocol, @unchecked Sendable {
    static var status = 200
    static var count = 0
    static var json: String?            // a reply body other than the default ones
    static var urls: [String] = []      // every request's address, in order
    static var offline = false          // fail every request as with no signal
    static var bodies: [Data] = []      // every request's body, in order
    override class func canInit(with request: URLRequest) -> Bool { true }
    override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
    override func startLoading() {
        Self.count += 1
        Self.urls.append(request.url?.absoluteString ?? "")
        if let body = request.httpBody {
            Self.bodies.append(body)
        } else if let stream = request.httpBodyStream {
            stream.open()
            var data = Data()
            var buffer = [UInt8](repeating: 0, count: 4096)
            while stream.hasBytesAvailable {
                let n = stream.read(&buffer, maxLength: buffer.count)
                if n <= 0 { break }
                data.append(buffer, count: n)
            }
            stream.close()
            Self.bodies.append(data)
        } else {
            Self.bodies.append(Data())
        }
        if Self.offline {
            client?.urlProtocol(self, didFailWithError: URLError(.notConnectedToInternet))
            return
        }
        let response = HTTPURLResponse(url: request.url!, statusCode: Self.status, httpVersion: nil, headerFields: nil)!
        client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
        let json = Self.json ?? (Self.status == 200 ? #"{"ok":true}"# : #"{"ok":false,"error":"Rejected for test"}"#)
        client?.urlProtocol(self, didLoad: Data(json.utf8))
        client?.urlProtocolDidFinishLoading(self)
    }
    override func stopLoading() {}
}
let testSession: URLSession = {
    let config = URLSessionConfiguration.ephemeral
    config.protocolClasses = [StubProtocol.self]
    return URLSession(configuration: config)
}()
'''
# The voice assistant's reading of a spoken answer to "shall I save this?", taken
# unchanged from VoiceAssistant.swift into a stand-in type (the real one needs the
# speech and audio frameworks), so it is checked as the app ships it.
voice = (root / 'ios/Sources/VoiceAssistant.swift').read_text()
c = voice.index('    nonisolated static func confirmAnswer(_ utterance: String) -> ConfirmAnswer {')
d = voice.index('\n    }\n', c) + len('\n    }\n')
# Stand-ins for the offline read cache and local notifications (API.swift only calls these
# members; the real types need UIKit and UserNotifications).
prefix += '''
enum OfflineCache {
    static func save(_ data: Data, key: String, owner: Int) {}
    static func load(key: String, owner: Int) -> (data: Data, savedAt: Date)? { nil }
    static func removeAll(owner: Int) {}
    static func remove(key: String, owner: Int) {}
}
final class LocalNotifications { static let shared = LocalNotifications(); func clearScheduled() {} }
'''
# 4.40.0: session recordings (the real store needs file protection and AVFoundation); the reply
# types are the app's own.
_rec = (root / 'ios/Sources/SessionRecording.swift').read_text()
prefix += '''
enum RecordingStore {
    static let keepDaysKey = "recordingKeepDays"
    static var directory: URL { testQueueURL.deletingLastPathComponent().appendingPathComponent("support").appendingPathComponent("Recordings") }
    static func sweep() {}
    static func removeAll() { try? FileManager.default.removeItem(at: directory) }
}
''' + '\n'.join(swift_decl(_rec, head) for head in ('struct RecordingSettings:', 'struct NoteRecording:', 'struct TimedText:', 'enum RecordingRules {',
                                                     'enum RecordingSettingsCache {')) + '\n'
prefix += ('enum SpeechController {\n    enum ConfirmAnswer: Equatable { case yes, no, unclear }\n'
           + voice[c:d].replace('nonisolated static func', 'static func', 1) + '}\n')
suffix = r'''
@main struct QueueTests {
    @MainActor static func main() async throws {
        func check(_ ok: Bool, _ label: String) {
            guard ok else { fatalError(label) }
            print("PASS: " + label)
        }
        // A spoken answer counts as yes only when it is a short yes and nothing else: a
        // correction, a question, or our own question heard back is asked again.
        // The organisation's address (4.6.0): https only, never another host than the one typed.
        let addr: (String) -> String? = { API.apiURL(fromAddress: $0)?.absoluteString }
        check(addr("cms.example.org") == "https://cms.example.org/api.php" && addr("example.org/cms") == "https://example.org/cms/api.php"
              && addr("HTTPS://Example.ORG/cms/login.php") == "https://example.org/cms/api.php" && addr("example.org/cms/API.PHP") == "https://example.org/cms/api.php"
              && addr("example.org:8443") == "https://example.org:8443/api.php", "An organisation's address becomes its https API address")
        // 4.28.0: https's own port written out is the same server as no port.
        check(addr("cms.example.org:443") == "https://cms.example.org/api.php" && addr("https://CMS.example.org:443/cms/") == "https://cms.example.org/cms/api.php",
              "\":443\" typed with the address gives the same server address as without it")
        for bad in ["http://cms.example.org", "ftp://x.org", "https:/x.org", "http//x.org", "good.org@evil.com", "x.org\\@evil.com", "", "cms example org", "localhostish"] {
            check(addr(bad) == nil, "\"\(bad)\" is refused as an organisation's address")
        }
        for said in ["OK, make it three", "Correct the time", "Yes, Tuesday instead", "You said: Yes", "Say yes to save", "Is it okay?"] {
            check(SpeechController.confirmAnswer(said) == .unclear, "\"\(said)\" is not taken as a yes to save")
        }
        for said in ["Yes please", "Okay, go ahead", "That's correct"] {
            check(SpeechController.confirmAnswer(said) == .yes, "\"\(said)\" confirms the save")
        }
        for said in ["No, don't save it", "That's not correct"] {
            check(SpeechController.confirmAnswer(said) == .no, "\"\(said)\" cancels the save")
        }
        // 4.31.0: the case note opened after a completion, from a 4.31.0 server's reply or an older one's.
        let snake = JSONDecoder(); snake.keyDecodingStrategy = .convertFromSnakeCase
        let sessionJSON = #"{"id":41,"start_at":"2026-10-20 14:00:00","end_at":"2026-10-20 15:30:00","status":"Scheduled","track_id":7,"client":"Jane Doe","client_id":9}"#
        let scheduled = try snake.decode(Session.self, from: Data(sessionJSON.utf8))
        let newReply = try snake.decode(CompleteSessionReply.self, from: Data(#"{"ok":true,"hours_logged":1.5,"client_id":9,"client_name":"Jane Doe","track_id":7,"session_id":41,"session_date":"2026-10-20","note_subject":"Session on 10/20/2026","note_pending":true}"#.utf8))
        let fromNew = SessionNoteTarget.afterCompletion(newReply, session: scheduled)
        check(fromNew?.sessionId == 41 && fromNew?.clientId == 9 && fromNew?.trackId == 7 && fromNew?.noteSubject == "Session on 10/20/2026"
              && newReply.notePending == true && fromNew?.contextLine == "Case note for Jane Doe, session on 10/20/2026",
              "complete_session's 4.31.0 reply opens the note with its subject (the organisation's date format), track and session")
        let oldReply = try snake.decode(CompleteSessionReply.self, from: Data(#"{"ok":true,"hours_logged":1.5}"#.utf8))
        let fromOld = SessionNoteTarget.afterCompletion(oldReply, session: scheduled)
        check(fromOld?.noteSubject == "Session on Oct 20" && fromOld?.trackId == 7 && fromOld?.sessionId == 41 && fromOld?.clientName == "Jane Doe"
              && fromOld?.contextLine == "Case note for Jane Doe, session on Oct 20",
              "an older server's complete_session reply still opens the note, with \"Session on Oct 20\" worked out on the phone")
        let noClient = try snake.decode(Session.self, from: Data(#"{"id":42,"start_at":"2026-10-20 14:00:00","client":"X"}"#.utf8))
        check(SessionNoteTarget.afterCompletion(oldReply, session: noClient) == nil && SessionNoteTarget.fallbackSubject(day: "not a day") == "Session",
              "no note opens when the client is not known, and an unreadable day gives the subject \"Session\"")
        let noTrack = try snake.decode(CompleteSessionReply.self, from: Data(#"{"ok":true,"hours_logged":0,"client_id":9,"track_id":null,"session_id":"43"}"#.utf8))
        check(SessionNoteTarget.afterCompletion(noTrack, session: noClient)?.trackId == nil && noTrack.sessionId == 43,
              "a session with no track opens its note with no track chosen")
        let toWrite = try snake.decode(NotesToWriteResponse.self, from: Data(#"{"ok":true,"total":3,"notes":[{"session_id":41,"client_id":9,"client_name":"Jane Doe","track_id":7,"session_date":"2026-10-20","start_at":"2026-10-20 14:00:00","note_subject":"Session on Oct 20"},{"client_id":2},{"session_id":40,"client_id":"8","client_name":"Sam Lee","start_at":"2026-10-19 09:00:00"}]}"#.utf8))
        check(toWrite.notes.map(\.sessionId) == [41, 40] && toWrite.total == 3 && toWrite.notes[1].noteSubject == "Session on Oct 19" && toWrite.notes[1].clientId == 8,
              "notes_to_write is read row by row (an unreadable row is left out) with its total")
        let pending = try snake.decode(Session.self, from: Data(#"{"id":44,"status":"Completed","client":"J","note_pending":1}"#.utf8))
        check(pending.notePending == true && scheduled.notePending == nil, "a schedule session's note_pending is read when the server sends it")
        let api = API()
        let body: [String: Any] = ["idem_key": UUID().uuidString, "client_id": 1, "subject": "Synthetic test"]
        do { try api.enqueue("add_note", body: body, label: "Test"); fatalError("Unverified enqueue accepted") }
        catch { check(true, "Offline writes require a verified account") }
        api.userId = 1; api.token = "test-one"
        try api.enqueue("add_note", body: body, label: "Test")
        try api.enqueue("add_note", body: body, label: "Test")
        check(api.pendingSync == 1, "Duplicate enqueue retains one stable entry")
        api.syncNoticeDismissed = true
        try api.enqueue("add_note", body: body, label: "Test")
        check(!api.syncNoticeDismissed, "A new offline save restores the dismissed sync notice")
        StubProtocol.status = 403
        await api.flushQueue()
        check(api.pendingSync == 1 && api.syncError != nil, "Rejected entries remain stored with a visible error")
        let attempts = StubProtocol.count
        api.userId = 2; api.token = "test-two"
        await api.flushQueue()
        check(StubProtocol.count == attempts, "Another account cannot replay the original user's entries")
        check(api.pendingSync == 0, "Another account's entries are not counted as pending for this one")
        api.userId = 1; api.token = "test-one"
        StubProtocol.status = 200
        await api.flushQueue()
        check(api.pendingSync == 0, "Confirmed success removes the queued entry")
        let legacy = API.PendingCall(action: "add_note", body: try JSONSerialization.data(withJSONObject: body), label: "Legacy", owner: 0)
        var legacyJSON = try JSONSerialization.jsonObject(with: JSONEncoder().encode([legacy])) as! [[String: Any]]
        legacyJSON[0].removeValue(forKey: "owner")
        try JSONSerialization.data(withJSONObject: legacyJSON).write(to: testQueueURL)
        let beforeLegacy = StubProtocol.count
        await api.flushQueue()
        // An entry with no owner is never this account's to upload, so it is not
        // counted as pending; it stays in the queue file and is reported.
        let storedLegacy = try JSONSerialization.jsonObject(with: Data(contentsOf: testQueueURL)) as! [[String: Any]]
        check(storedLegacy.count == 1 && api.pendingSync == 0 && api.syncError != nil && StubProtocol.count == beforeLegacy, "Unknown-owner entries remain stored without being uploaded")
        try Data("broken queue".utf8).write(to: testQueueURL)
        do { try api.enqueue("add_note", body: body, label: "Test"); fatalError("Corrupt queue overwritten") }
        catch { check(try String(contentsOf: testQueueURL, encoding: .utf8) == "broken queue", "Corrupt queue is preserved instead of silently replaced") }
        // A write that fails (the queue's folder is read-only, so the atomic write cannot
        // create its file) is returned to the form, and the stored queue is left as it was.
        // The queue reads back fine, so only the write can fail here.
        try Data("[]".utf8).write(to: testQueueURL)
        let queueFolder = testQueueURL.deletingLastPathComponent().path
        let pendingBeforeWrite = api.pendingSync
        try FileManager.default.setAttributes([.posixPermissions: 0o500], ofItemAtPath: queueFolder)
        var writeRefused = false
        do { try api.enqueue("add_note", body: body, label: "Test") } catch { writeRefused = true }
        try FileManager.default.setAttributes([.posixPermissions: 0o700], ofItemAtPath: queueFolder)
        let storedAfterWrite = try String(contentsOf: testQueueURL, encoding: .utf8)
        if getuid() == 0 {
            print("SKIPPED: a failed queue write cannot be simulated as root")
        } else {
            check(writeRefused && storedAfterWrite == "[]" && api.pendingSync == pendingBeforeWrite,
                  "A failed queue write is returned to the form and leaves the stored queue unchanged")
        }
        api.aiEnabled = true; api.aiFeatures = ["draft"]
        api.syncNoticeDismissed = true
        api.clearIdentity()
        check(!api.syncNoticeDismissed, "Signing out resets notice dismissal for the next account")
        check(api.userId == 0 && api.token.isEmpty && !api.aiEnabled && api.aiFeatures.isEmpty, "Sign-out clears identity and cached AI permissions")

        // A refused upload keeps its reason; the notice names the entry and is not re-set.
        try FileManager.default.removeItem(at: testQueueURL)
        let refusedId = UUID().uuidString
        api.userId = 2; api.token = "test-two"
        try api.enqueue("add_note", body: ["idem_key": refusedId, "client_id": 1, "subject": "Synthetic other"], label: "Other account note")
        api.userId = 1; api.token = "test-one"
        try api.enqueue("add_note", body: ["idem_key": refusedId, "client_id": 1, "subject": "Synthetic refused"], label: "Refused note")
        try api.enqueue("add_note", body: ["idem_key": UUID().uuidString, "client_id": 1, "subject": "Synthetic second"], label: "Second note")
        StubProtocol.status = 403
        await api.flushQueue()
        let refusedEntries = try api.ownQueuedEntries()
        check(refusedEntries.count == 2 && refusedEntries.allSatisfy { $0.lastError == "Rejected for test" }, "A refused upload keeps the server's reason with the entry")
        check(api.syncError?.contains("Refused note") == true, "The sync notice names the refused entry")
        let firstNotice = api.syncError
        await api.flushQueue()
        let afterSecondFlush = try api.ownQueuedEntries()
        check(api.syncError == firstNotice && afterSecondFlush.count == 2, "The same refusal twice leaves the sync notice unchanged")
        try api.discardQueued(UUID(uuidString: refusedId)!)
        let afterDiscard = try JSONSerialization.jsonObject(with: Data(contentsOf: testQueueURL)) as! [[String: Any]]
        let ownAfterDiscard = try api.ownQueuedEntries()
        check(afterDiscard.count == 2 && ownAfterDiscard.map(\.label) == ["Second note"]
              && afterDiscard.contains { ($0["label"] as? String) == "Other account note" },
              "Discarding an entry removes only the signed-in account's entry with that id")
        check(api.syncError?.contains("Second note") == true && api.syncError?.contains("Refused note") == false, "The sync notice follows the discard")

        // A refused session (401) asks for sign-in again without losing the account or its queue.
        StubProtocol.status = 401
        await api.flushQueue()
        let afterRefusedSession = try api.ownQueuedEntries()
        check(api.reauthRequired && api.userId == 1 && api.token == "test-one" && afterRefusedSession.count == 1,
              "A 401 during upload asks for sign-in again and keeps the account and its offline entries")
        // No await follows: the refresh-and-upload task started by a same-account sign-in never runs here.
        api.finishSignIn(token: "test-one-again", userId: 1, name: "Test")
        let afterSameSignIn = try api.ownQueuedEntries()
        check(!api.reauthRequired && api.userId == 1 && api.token == "test-one-again" && afterSameSignIn.count == 1,
              "The same account signing in again clears the sign-in request and keeps its offline entries")
        api.reauthRequired = true
        api.finishSignIn(token: "test-three", userId: 3, name: "Other")
        let afterSwitch = try JSONSerialization.jsonObject(with: Data(contentsOf: testQueueURL)) as! [[String: Any]]
        check(!api.reauthRequired && api.userId == 3 && api.token == "test-three" && api.syncError == nil
              && api.pendingSync == 0 && afterSwitch.count == 2,
              "Another account signing in starts afresh and leaves the first account's entries stored")

        // 4.27.0: an old offline entry is sent first; only what is still here afterwards (refused,
        // or another account's) is removed once over 30 days old, and the notice names it.
        let fortyDays = Date().addingTimeInterval(-40 * 86400)
        let oldSent = API.PendingCall(action: "add_note", body: try JSONSerialization.data(withJSONObject: body), label: "Old sendable note",
                                      owner: 3, savedAt: fortyDays)
        try JSONEncoder().encode([oldSent]).write(to: testQueueURL)
        StubProtocol.status = 200
        StubProtocol.urls = []
        await api.flushQueue()
        check(try api.ownQueuedEntries().isEmpty && StubProtocol.urls.filter { $0.contains("action=add_note") }.count == 1 && api.syncError == nil,
              "An offline entry over 30 days old is still sent when the server can be reached, not dropped first")
        let oldRefused = API.PendingCall(action: "add_note", body: try JSONSerialization.data(withJSONObject: body), label: "Old note",
                                         owner: 3, savedAt: fortyDays)
        let otherOld = API.PendingCall(action: "add_note", body: try JSONSerialization.data(withJSONObject: body), label: "Someone else's note",
                                       owner: 9, savedAt: fortyDays)
        try JSONEncoder().encode([oldRefused, otherOld]).write(to: testQueueURL)
        StubProtocol.status = 403
        StubProtocol.urls = []
        await api.flushQueue()
        let leftAfterExpiry = try JSONSerialization.jsonObject(with: Data(contentsOf: testQueueURL)) as! [Any]
        check(leftAfterExpiry.isEmpty && StubProtocol.urls.filter { $0.contains("action=add_note") }.count == 1
              && api.syncError?.contains("Old note") == true && api.syncError?.contains("30 days") == true,
              "An offline entry over 30 days old that is still not accepted is removed after the try, and the notice says so")

        // 4.28.0: with no signal, a server fault (5xx), a 429 or a refused redirect the server was
        // never reached, so an old entry is kept, not expired.
        for (label, status, offline) in [("no signal", 200, true), ("a 503", 503, false), ("a 429", 429, false), ("a refused redirect", 302, false)] {
            let oldUnsent = API.PendingCall(action: "add_note", body: try JSONSerialization.data(withJSONObject: body), label: "Old unsent note",
                                            owner: 3, savedAt: fortyDays)
            try JSONEncoder().encode([oldUnsent]).write(to: testQueueURL)
            StubProtocol.status = status
            StubProtocol.offline = offline
            StubProtocol.urls = []
            api.syncNoticeDismissed = true
            await api.flushQueue()
            StubProtocol.offline = false
            let kept = try api.ownQueuedEntries()
            check(kept.map(\.label) == ["Old unsent note"] && StubProtocol.urls.filter { $0.contains("action=add_note") }.count == 1
                  && api.syncError?.contains("30 days") != true,
                  "An offline entry over 30 days old is kept after an upload that got \(label) (the server was not reached)")
        }
        try FileManager.default.removeItem(at: testQueueURL)
        StubProtocol.status = 200

        // 4.27.0: a redirect is followed only to the same https host and port (none written is 443),
        // and a refused one is explained instead of "Unexpected response from the server."
        check(RedirectGuard.port(of: URL(string: "https://a.example.org/x")!) == RedirectGuard.port(of: URL(string: "https://a.example.org:443/y")!)
              && RedirectGuard.port(of: URL(string: "https://a.example.org:8443/x")!) != 443,
              "A redirect's port written or not counts as the same when it is https's own")

        // 4.27.0: changing the server address keeps the offline entries until a sign-in to a
        // really different server works; the same server however typed loses nothing.
        try api.enqueue("add_note", body: ["idem_key": UUID().uuidString, "client_id": 1, "subject": "Synthetic kept"], label: "Kept note")
        check(api.entriesLostBySigningIn(to: API.apiURL(fromAddress: "HTTPS://Example.INVALID/")!) == 0,
              "The same server typed differently would remove no offline entries")
        api.switchServer(to: "other.example.org")
        check(api.token.isEmpty && FileManager.default.fileExists(atPath: testQueueURL.path)
              && api.entriesLostBySigningIn(to: API.apiURL(fromAddress: "other.example.org")!) == 1,
              "Changing the server address ends the session and keeps the offline entries before sign-in")
        api.finishSignIn(token: "test-four", userId: 4, name: "New server")
        check(((try? JSONSerialization.jsonObject(with: Data(contentsOf: testQueueURL)) as? [Any]) ?? []).isEmpty,
              "Signing in to a different server removes the previous server's offline entries")

        // 4.29.0: "still being processed" (409 with processing true) is its own error, so the
        // screens keep their retry key; an offline entry that gets it is kept, not marked refused.
        StubProtocol.status = 409
        StubProtocol.json = #"{"ok":false,"processing":true,"error":"This is still being processed. Try again in a moment."}"#
        do { let _: OKResponse = try await api.call("add_note", body: ["idem_key": "x"]); fatalError("A processing reply was taken for an answer") }
        catch APIError.processing(let said) { check(said.contains("still being processed"), "A 409 with processing true is reported as still being processed (the retry key is kept)") }
        catch { fatalError("A processing reply gave \(error)") }
        try api.enqueue("add_note", body: ["idem_key": UUID().uuidString, "client_id": 1, "subject": "Synthetic processing"], label: "Processing note")
        await api.flushQueue()
        let afterProcessing = try api.ownQueuedEntries()
        check(afterProcessing.count == 1 && afterProcessing[0].lastError == nil && api.syncError?.contains("still being processed") == true,
              "An offline entry answered \"still being processed\" stays queued with its key and is not marked refused")
        // 4.29.0: a queued note is sent with the time it was saved on the phone (recorded_at);
        // one kept longer than the server accepts goes without it.
        StubProtocol.json = nil
        StubProtocol.status = 200
        StubProtocol.bodies = []
        await api.flushQueue()
        let sentNote = StubProtocol.bodies.compactMap { try? JSONSerialization.jsonObject(with: $0) as? [String: Any] }
            .first { ($0["subject"] as? String) == "Synthetic processing" }
        let recordedAt = (sentNote?["recorded_at"] as? String).flatMap { ISO8601DateFormatter().date(from: $0) }
        let leftAfterNote = try api.ownQueuedEntries()
        check(recordedAt.map { abs($0.timeIntervalSince(afterProcessing[0].savedAt ?? .distantPast)) < 2 } == true && leftAfterNote.isEmpty,
              "A queued note is sent with recorded_at, the time it was saved on the phone")
        let eightDays = API.PendingCall(action: "add_note", body: try JSONSerialization.data(withJSONObject: ["subject": "old"]), label: "Old",
                                        owner: 4, savedAt: Date().addingTimeInterval(-8 * 86400))
        let hoursEntry = API.PendingCall(action: "log_hours", body: try JSONSerialization.data(withJSONObject: ["hours": 1]), label: "Hours",
                                         owner: 4, savedAt: Date())
        check(API.uploadBody(eightDays) == eightDays.body && API.uploadBody(hoursEntry) == hoursEntry.body,
              "recorded_at is left out for a note older than the server accepts, and never added to other entries")

        StubProtocol.status = 302
        do { let _: OKResponse = try await api.call("me"); fatalError("A refused redirect was taken for an answer") }
        catch { check(error.localizedDescription == API.redirectRefused, "A refused redirect says the server's address may have changed") }
        StubProtocol.status = 200

        // 4.27.0: a 401 that says this phone was reported lost wipes it during an upload too,
        // and the server is told once the wipe is done.
        try api.enqueue("add_note", body: ["idem_key": UUID().uuidString, "client_id": 1, "subject": "Synthetic wiped"], label: "Wiped note")
        StubProtocol.status = 401
        StubProtocol.json = #"{"ok":false,"wipe":true,"error":"This phone was reported lost."}"#
        StubProtocol.urls = []
        await api.flushQueue()
        try await Task.sleep(nanoseconds: 500_000_000)
        StubProtocol.json = nil
        check(api.userId == 0 && api.token.isEmpty && !api.reauthRequired && !FileManager.default.fileExists(atPath: testQueueURL.path)
              && api.sessionNotice?.contains("reported lost") == true,
              "A wipe answer during an upload removes the offline entries and signs out, instead of asking to sign in again")
        check(StubProtocol.urls.contains { $0.contains("action=wipe_done") && $0.hasPrefix("https://other.example.org/") },
              "After a wipe the app tells the server (wipe_done)")
    }
}
'''
with tempfile.TemporaryDirectory(prefix='cms-swift-tests-') as tmp:
    path = Path(tmp)
    swift = path / 'QueueTests.swift'
    swift.write_text(prefix + source + suffix)
    subprocess.run(['swiftc', '-module-cache-path', str(path / 'modules'), '-parse-as-library', str(swift), '-o', str(path / 'tests')], check=True)
    import os
    # The queue sits in a folder of its own, which the test makes read-only for a moment.
    (path / 'queue').mkdir()
    subprocess.run([str(path / 'tests')], env={**os.environ, 'CMS_QUEUE_TEST_PATH': str(path / 'queue' / 'queue.json')}, check=True)

# 4.39.0: Sign in with Microsoft in the iPhone app (plan-4390 items 1, 2, 8; RFC 8252 with PKCE).
ms_swift = swift_sources['MicrosoftSignIn.swift']
ms_login = swift_func(login_swift, 'private func signInWithMicrosoft() async {')
static_check('ASWebAuthenticationSession(url: url, callbackURLScheme: scheme)' in ms_swift
             and 'session.prefersEphemeralWebBrowserSession = true' in ms_swift
             and 'session.presentationContextProvider = self' in ms_swift
             and 'ASWebAuthenticationPresentationContextProviding' in ms_swift
             and 'func presentationAnchor(for session: ASWebAuthenticationSession) -> ASPresentationAnchor' in ms_swift
             and 'isKeyWindow' in ms_swift,
             '4.39.0: the Microsoft sign-in opens an ephemeral ASWebAuthenticationSession with a presentation context (the key window)')
static_check('(Bundle.main.bundleIdentifier ?? "").lowercased()' in ms_swift and 'Private.xcconfig' not in ms_swift
             and 'microsoftBrowser.open(start, scheme: appId)' in ms_login,
             '4.39.0: the app id and callback scheme are the bundle id, lower-cased, read at run time')
static_check('SecRandomCopyBytes(kSecRandomDefault' in ms_swift and 'SHA256.hash(data: Data(verifier.utf8))' in ms_swift
             and '.replacingOccurrences(of: "+", with: "-")' in ms_swift and '.replacingOccurrences(of: "/", with: "_")' in ms_swift
             and '.replacingOccurrences(of: "=", with: "")' in ms_swift and 'import CryptoKit' in ms_swift,
             '4.39.0: the verifier is random (SecRandomCopyBytes) and the challenge is base64url(SHA-256) without padding')
static_check('url.scheme?.lowercased() == appId' in ms_swift and 'url.host == "sso"' in ms_swift
             and '$0.name == "state" })?.value == pendingState' in ms_swift and 'guard let pendingState, !pendingState.isEmpty' in ms_swift
             and 'guard wasPending, let code = MicrosoftSignIn.callbackCode(url, appId: appId, pendingState: state) else {\n                microsoftCancelled()' in ms_login,
             '4.39.0: the return address must be this app, host sso, with the pending state; anything else is ignored')
static_check('api.call("sso_exchange", body: [' in ms_login and '"code": code, "code_verifier": verifier, "device_name": API.deviceName' in ms_login
             and 'let result: VerifyResult = try await api.call("sso_exchange"' in ms_login
             and 'api.finishSignIn(token: result.token, userId: result.userId, name: result.name)' in ms_login
             and 'api.finishSignIn(token: result.token, userId: result.userId, name: result.name)' in swift_func(login_swift, 'private func verify() async {'),
             '4.39.0: sso_exchange sends code, verifier and device name, and a success goes on exactly as verify does')
static_check(ms_login.index('pendingVerifier = nil') < ms_login.index('switch outcome')
             and ms_login.index('pendingState = nil') < ms_login.index('switch outcome'),
             '4.39.0: the verifier and state are cleared after one use or a cancel')
cancel_part = between(ms_login, 'case .cancelled:', 'case .failed:')
ms_cancelled = swift_func(login_swift, 'private func microsoftCancelled() {')
static_check('microsoftCancelled()' in cancel_part and 'error' not in cancel_part + ms_cancelled and 'announce(' not in cancel_part + ms_cancelled
             and 'microsoftButtonFocused = true' in ms_cancelled and 'Task.sleep' in ms_cancelled
             and '.accessibilityFocused($microsoftButtonFocused)' in login_swift
             # I2: cleared before the sheet opens, so setting it after a cancel is a change.
             and ms_login.index('microsoftButtonFocused = false') < ms_login.index('microsoftBrowser.open('),
             '4.39.0: closing the sign-in sheet says nothing and puts VoiceOver back on the Microsoft button')
static_check('showMicrosoftError(error.localizedDescription)' in ms_login[ms_login.index('case .returned(let url):'):]
             and announced_once(ms_login),
             '4.39.0: a refusal or network failure goes into the screen\'s one error banner, said once')
ms_button = between(login_swift, 'if showsMicrosoftButton {', '.accessibilityFocused($microsoftButtonFocused)')
static_check('BusyLabel(title: "Sign in with Microsoft", busy: microsoftBusy)' in ms_button and '.buttonStyle(.bordered)' in ms_button
             and '.accessibilityLabel("Sign in with Microsoft")' in ms_button and 'accessibilityHint' not in ms_button
             and login_swift.index('BusyLabel(title: "Continue"') < login_swift.index('if showsMicrosoftButton {') < login_swift.index('Forgot your password? Reset it')
             and 'if microsoftOnWebsite && optionsCurrent && !showsMicrosoftButton {' in login_swift
             and 'microsoftInApp = microsoftOnWebsite && options?.microsoftApp == true' in login_swift
             and 'case ok, microsoft, microsoftApp = "microsoft_app"' in login_swift,
             '4.39.0: the button shows below the password sign-in only when sign_in_options says microsoft_app; the 4.36.0 line otherwise')
static_check('action != "sso_exchange"' in between(api_swift, 'action != "login", action != "verify"', 'try await waitForSignIn()'),
             '4.39.0: a refused sso_exchange (401) is its own refusal, not an expired session to sign in again for')
static_check('useTypedServer(microsoft: true)' in ms_login and 'useTypedServer(microsoft: false)' in swift_func(login_swift, 'private func login() async {')
             and 'if change.microsoft {' in login_swift,
             '4.39.0: a build that asks for the server checks it (and asks about offline entries) before Microsoft too')
# 4.39.0 review fixes (I1-I6).
ms_error = swift_func(login_swift, 'private func showMicrosoftError(_ message: String) {')
static_check(ms_login.startswith('private func signInWithMicrosoft() async {\n        // 4.39.0 review (I1)')
             and ms_login.index('guard !microsoftBusy, !busy else { return }') < ms_login.index('microsoftBusy = true') < ms_login.index('error = nil')
             # Every return before the sheet opens (after the first guard) clears busy first.
             and all('microsoftBusy = false' in '\n'.join(pre[max(0, k - 2):k + 1])
                     for pre in [ms_login.split('\n')[:ms_login.split('\n').index('        pendingVerifier = verifier')]]
                     for k, line in enumerate(pre) if 'return' in line and not line.strip().startswith('//') and 'guard !microsoftBusy, !busy' not in line)
             and 'guard showsMicrosoftButton else { microsoftBusy = false; return }' in ms_login
             and 'guard useTypedServer(microsoft: true) else { microsoftBusy = false; return }' in ms_login
             and 'let wasPending = pendingState == state && pendingVerifier == verifier' in ms_login
             and 'expectedState' not in ms_login
             and 'guard session == nil else { return .failed }' in ms_swift,
             'I1: one Microsoft sign-in at a time (busy set first and cleared on every early return), checked against its own state; one sheet at a time')
static_check('error = nil' in ms_error and 'Task.sleep(nanoseconds: 500_000_000)' in ms_error
             and ms_error.index('error = nil') < ms_error.index('Task.sleep') < ms_error.index('error = message')
             and ms_login.count('showMicrosoftError(') == 3 and 'self.error =' not in ms_login and '\n            error = "' not in ms_login,
             'I3: a Microsoft error is shown after the sheet has gone, and the same message again is said again')
static_check('guard wasPending, let code = MicrosoftSignIn.callbackCode(' in ms_login,
             'I4: an answer with no usable code is treated as closing the sheet')
load_opts = swift_func(login_swift, 'private func loadSignInOptions() async {')
static_check('private var optionsCurrent: Bool { !asksForServer || optionsAddress == serverAddress }' in login_swift
             and 'optionsAddress = typed' in load_opts and load_opts.index('guard !asksForServer || typed == serverAddress else { return }') < load_opts.index('optionsAddress = typed')
             and 'microsoftInApp && optionsCurrent && MicrosoftSignIn.appIdIsValid(MicrosoftSignIn.appId)' in login_swift,
             'I5: the Microsoft button waits until the options are read for the address now typed')
static_check('id.count <= 100 && id.range(of: #"^[a-z][a-z0-9-]*(\\.[a-z0-9-]+)+$"#, options: .regularExpression) != nil' in ms_swift,
             'I6: the app id is checked against the server\'s pattern; one it refuses gets the 4.36.0 line instead of the button')

# verify is an `if ($action === 'verify')` block before the token check; sso_exchange sits next to it.
exch_at = api_php.find("$action === 'sso_exchange'")
if exch_at >= 0 or "case 'sso_exchange':" in api_php:
    exch = api_php[exch_at:api_php.index('\n}\n', exch_at)] if exch_at >= 0 else api_case('sso_exchange')
    static_check(all("'%s'" % k in exch for k in ('code', 'code_verifier', 'device_name'))
                 and all("'%s' =>" % k in exch for k in ('token', 'name', 'role', 'user_id')),
                 '4.39.0: sso_exchange reads code, code_verifier and device_name and answers as verify does')
    static_check("'microsoft_app'" in api_php, '4.39.0: sign_in_options can say microsoft_app')
else:
    print('SKIP: 4.39.0 sso_exchange is not in public/api.php yet (server part)')

run439 = between(ms_swift, 'enum MicrosoftSignIn {', '\n/// The system sign-in sheet.') + \
    r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
check(MicrosoftSignIn.challenge(for: "dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk") == "E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM",
      "PKCE: the challenge matches RFC 7636 appendix B")
let v1 = MicrosoftSignIn.makeVerifier()!, v2 = MicrosoftSignIn.makeVerifier()!
let allowed = Set("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~")
check(v1.count == 64 && v1.allSatisfy { allowed.contains($0) } && v1 != v2 && MicrosoftSignIn.challenge(for: v1).count == 43,
      "PKCE: a verifier is 64 allowed characters, new each time, with a 43-character challenge")
let st = MicrosoftSignIn.makeState()!
check(st.count == 32 && st.allSatisfy { "0123456789abcdef".contains($0) }, "PKCE: the state is 32 hex characters")
let start = MicrosoftSignIn.startURL(website: URL(string: "https://cms.example.test/cms/")!, appId: "org.example.cms", challenge: "c", state: st)!
check(start.absoluteString == "https://cms.example.test/cms/sso.php?start=1&app=org.example.cms&app_challenge=c&app_state=" + st,
      "the sign-in starts at the website's sso.php with the app id, challenge and state")
let id = "org.example.cms"
check(MicrosoftSignIn.callbackCode(URL(string: "org.example.cms://sso?code=abc&state=" + st)!, appId: id, pendingState: st) == "abc",
      "the pending sign-in's answer gives its code")
check(MicrosoftSignIn.callbackCode(URL(string: "org.example.other://sso?code=abc&state=" + st)!, appId: id, pendingState: st) == nil
      && MicrosoftSignIn.callbackCode(URL(string: "org.example.cms://other?code=abc&state=" + st)!, appId: id, pendingState: st) == nil
      && MicrosoftSignIn.callbackCode(URL(string: "org.example.cms://sso?code=abc&state=0000")!, appId: id, pendingState: st) == nil
      && MicrosoftSignIn.callbackCode(URL(string: "org.example.cms://sso?code=abc&state=" + st)!, appId: id, pendingState: nil) == nil
      && MicrosoftSignIn.callbackCode(URL(string: "org.example.cms://sso?state=" + st)!, appId: id, pendingState: st) == nil,
      "a wrong scheme, wrong host, wrong state, no pending sign-in or no code is ignored")
check(MicrosoftSignIn.appIdIsValid("org.example.cms") && MicrosoftSignIn.appIdIsValid("org.my-agency.cms") && MicrosoftSignIn.appIdIsValid("a.b")
      && !MicrosoftSignIn.appIdIsValid("org") && !MicrosoftSignIn.appIdIsValid("Org.example.cms") && !MicrosoftSignIn.appIdIsValid("1org.example")
      && !MicrosoftSignIn.appIdIsValid("org.example_cms.app") && !MicrosoftSignIn.appIdIsValid("org." + String(repeating: "a", count: 97)),
      "I6: the app id follows the server's pattern, at most 100 characters")
'''
with tempfile.TemporaryDirectory(prefix='cms-439-') as tmp439:
    (Path(tmp439) / 'main.swift').write_text('import Foundation\nimport CryptoKit\n' + run439)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(tmp439) / 'm'), str(Path(tmp439) / 'main.swift'), '-o', str(Path(tmp439) / 't')], check=True)
    run = subprocess.run([str(Path(tmp439) / 't')], capture_output=True, text=True)
    print(run.stdout, end='')
    static_check(run.returncode == 0, '4.39.0: the PKCE pair, start address and return check run as the app runs them')


# 4.40.0: record a session on the iPhone, turned into text on the phone only, drafted into a case
# note (plan-4400 I1-I10 and the review fixes C1-C4, I-a to I-o). Static checks of what the app
# sends and reads, matched against the server files when the server part is there, and the pure
# helpers compiled and run.
swift_sources = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
rec_swift = swift_sources['SessionRecording.swift']
api_swift = swift_sources['API.swift']
clients_swift = swift_sources['ClientsView.swift']
account_swift = swift_sources['AccountView.swift']
login_swift = swift_sources['LoginView.swift']
app_swift = swift_sources['CaseManagementApp.swift']
note_sheet = between(clients_swift, 'struct AddNoteSheet: View {', '\n// MARK: - Parity helpers')
project_yml = (root / 'ios/project.yml').read_text()
info_plist = (root / 'ios/Info.plist').read_text()
api_php = (root / 'public/api.php').read_text()
recordings_php = php('inc/recordings.php')

# I10: the reply keys the app reads, as the server sends them.
static_check('var recording: RecordingSettings?' in between(api_swift, 'struct MeResponse: Decodable {', '\n}\n')
             and coding_keys(rec_swift, 'RecordingSettings') == {'enabled', 'spokenNotice', 'keepDays', 'calls'}
             and 'recording = me.recording' in swift_func(api_swift, 'func refreshMe() async {')
             and 'recording = nil' in swift_func(api_swift, 'func clearIdentity() {'),
             '4.40.0 I1: me.recording (enabled, spoken_notice, keep_days; 4.42.0 calls) is read, and forgotten with the account')
static_check('reply["confirmed_at"] as? String' in rec_swift
             and 'let summary: String?' in between(rec_swift, 'struct NoteRecording: Decodable {', '\n}\n')
             and 'recording = try? c.decodeIfPresent(NoteRecording.self, forKey: .recording)' in api_swift
             and ', recording }' in between(api_swift, 'struct Note: Decodable, Identifiable {', '\n}\n')
             and 'let text: String' in between(rec_swift, 'struct CondensedPartReply: Decodable {', '\n}\n')
             and 'var id: Int?' in between(clients_swift, 'struct SaveAck: Decodable {', '\n}\n'),
             '4.40.0 I8/C1/C4: confirmed_at, a note\'s recording.summary, ai_condense_transcript\'s text and add_note\'s id are read')
if recordings_php and "case 'recording_consent':" in api_php:
    settings_fn = php_function(recordings_php, 'recording_app_settings')
    static_check("'recording' => recording_app_settings()" in api_case('me')
                 and all("'%s' =>" % k in settings_fn for k in ('enabled', 'spoken_notice', 'keep_days')),
                 '4.40.0 S2: the server\'s me sends recording with enabled, spoken_notice and keep_days')
    consent = api_case('recording_consent')
    static_check("'confirmed_at' =>" in consent and all("$input['%s']" % k in consent for k in ('client_id', 'track_id', 'session_id')),
                 '4.40.0 S3: recording_consent reads client_id, track_id and session_id and answers confirmed_at')
    static_check("'summary' => recording_summary(" in php_function(recordings_php, 'recording_api')
                 and "$noteRow['recording'] = recording_api(" in api_case('client')
                 and "$noteRow['recording'] = recording_api(" in api_case('track_notes'),
                 '4.40.0 S7: the client and track_notes notes carry recording with its summary')
    static_check("($input['source'] ?? null) === 'recording'" in api_case('ai_generate_note'),
                 '4.40.0 S4: ai_generate_note reads source "recording"')
    rec_input = php_function(recordings_php, 'recording_input')
    static_check(all("$raw['%s']" % k in rec_input for k in ('recorded_at', 'duration_seconds', 'consent_confirmed_at', 'spoken_notice'))
                 and "recording_input($input['recording'])" in api_case('add_note'),
                 '4.40.0 S6: add_note reads recording with the four fields the app sends')
    if "case 'ai_condense_transcript':" in api_php:
        condense = api_case('ai_condense_transcript')
        static_check(all("$input['%s']" % k in condense for k in ('client_id', 'text', 'part', 'parts')) and "'text' =>" in condense,
                     '4.40.0 C1: ai_condense_transcript reads client_id, text, part and parts and answers text')
    else:
        print('SKIP: 4.40.0 C1 ai_condense_transcript is not in public/api.php yet (server part)')
    static_check(re.search(r"'id' => ", api_case('add_note')) is not None, '4.40.0 C4: add_note answers the new note\'s id')
else:
    print('SKIP: 4.40.0 server part (inc/recordings.php, recording_consent) is not in public/ yet')

# What the app sends.
payload_fn = between(rec_swift, 'var notePayload: [String: Any] {', '\n    }\n')
static_check(all('"%s":' % k in payload_fn for k in ('recorded_at', 'duration_seconds', 'consent_confirmed_at', 'spoken_notice'))
             and 'if addendumParent == nil, let attached, api.recording != nil { payload["recording"] = attached.notePayload }' in note_sheet
             and note_sheet.index('payload["recording"] = attached.notePayload') < note_sheet.index('try api.enqueue("add_note", body: payload'),
             '4.40.0 I6/I-j: a note from a recording sends add_note\'s recording object (kept offline too), never to a server that never sent recording')
generate = swift_func(note_sheet, 'private func generate() async {')
condense_fn = swift_func(note_sheet, 'private func condensedTranscript(_ text: String) async throws -> String? {')
static_check('genBody["source"] = "recording"' in generate and 'if transcriptInBox &&' in generate
             and 'guard let condensed = try await condensedTranscript(source)' in generate
             and generate.index('condensedTranscript(source)') < generate.index('api.call("ai_generate_note", body: genBody)'),
             '4.40.0 C1: Generate sends source "recording" with the transcript, condensed first when it is long')
static_check('guard RecordingRules.needsCondensing(text) else { return text }' in condense_fn
             and 'guard parts.count <= RecordingRules.maxCondenseParts else { throw APIError.server(RecordingRules.tooLongMessage) }' in condense_fn
             and condense_fn.index('RecordingRules.maxCondenseParts') < condense_fn.index('api.call("ai_condense_transcript"')
             and '"client_id": clientId, "text": part, "part": i + 1, "parts": parts.count' in condense_fn
             and 'where done[i].isEmpty' in condense_fn and 'kept.condensedKey = key' in condense_fn and 'kept.condensedParts = done' in condense_fn
             and 'if Task.isCancelled' in condense_fn and len(re.findall(r'\bannounce\(', condense_fn)) == 3
             and 'Button("Stop condensing") { genTask?.cancel() }' in note_sheet,
             '4.40.0 C1: parts are condensed one after another (21 or more refused without calling the server), kept by the transcript\'s SHA-256, stoppable between parts, announced at start and end')
consent_fn = swift_func(note_sheet, 'private func consentGiven() async {')
confirm_fn = swift_func(rec_swift, 'func confirmRecordingConsent(_ body: [String: Any]) async -> ConsentAnswer {')
static_check('"client_id": clientId, "idem_key": UUID().uuidString' in consent_fn and 'body["track_id"] = attachTrackId' in consent_fn
             and 'body["session_id"] = sessionId' in consent_fn
             and 'self.postWithStatus("recording_consent", body: body)' in confirm_fn
             and 'RecordingRules.consentRefuses(status: status)' in confirm_fn
             and 'Task.sleep(nanoseconds: 5_000_000_000)' in confirm_fn and confirm_fn.count('first.give(.unanswered)') >= 3,
             '4.40.0 I3/I-k: recording_consent is sent with a retry key, never waited for over 5 seconds; only 403/404/422 refuses')

# I1/I6/I-i: on the device only.
capability = swift_func(rec_swift, '@MainActor static func capability(online: Bool) async -> RecordingCapability {')
static_check(not re.search(r'requiresOnDeviceRecognition\s*=\s*false', ''.join(swift_sources.values()))
             and 'request.requiresOnDeviceRecognition = true' in rec_swift
             and 'recognizer.supportsOnDeviceRecognition else { throw TranscriptionError.notOnDevice }' in rec_swift
             and 'SFSpeechURLRecognitionRequest' not in rec_swift,
             '4.40.0 I1: requiresOnDeviceRecognition is never false; a recognizer without on-device recognition is refused')
static_check('SpeechTranscriber(locale: supported, preset: .transcription)' in rec_swift and 'SpeechAnalyzer(modules: [transcriber])' in rec_swift
             and 'case .supported:' in capability and 'guard online else {' in capability
             and 'downloadAndInstall()' in capability and 'return .needsModel(' in capability
             and 'Recording needs the speech model for \\(language). Connect to the internet once so the iPhone can download it.' in note_sheet
             # 4.42.0 MM5: and on macOS 14 and 15 (SFSpeechRecognizer there too) it is asked.
             and 'if #unavailable(iOS 26, macOS 26) {' in swift_func(note_sheet, 'private func prepareToRecord() async {'),
             '4.40.0 I-i: iOS 26 downloads a missing speech model when online, says so when offline, and asks no Speech Recognition permission')
recognizer_fn = swift_func(rec_swift, 'private static func withRecognizer(')
static_check('RecordingRules.partEnd(start: start, total: total, sampleRate: rate, quietBlocks: quiet, blockFrames: blockFrames)' in recognizer_fn
             and 'static let partSeconds = 50.0' in rec_swift and 'static let quietSearchSeconds = 3.0' in rec_swift
             and 'static let partTimeout: UInt64 = 120_000_000_000' in rec_swift and 'TranscriptionError.timedOut' in rec_swift
             and 'onCancel:' in swift_func(rec_swift, 'private static func recognize('),
             '4.40.0 I-e/I-d: iOS 16-25 parts of at most 50 seconds cut at the quietest moment, each with a 120-second limit, cancellable')
static_check('Recording needs an iPhone that can turn speech into text on the phone itself. This iPhone can\'t, so recording is off.' in note_sheet
             and 'editNote == nil && addendumParent == nil && (api.recordingAllowed || attached != nil)' in note_sheet
             # 4.42.0: the Mac too (4.41.0 had !Platform.isMac here); the iPhone's rule is unchanged.
             and 'var recordingAllowed: Bool { recording?.enabled == true && recordingDraft }' in rec_swift
             and 'recordingDraft = aiHas("draft")' in api_swift
             and note_sheet.index('if recordingOffered || (Platform.isMac && recordingHere) {') < note_sheet.index('if generatorShown {')
             and 'body_ = RecordingRules.appending' not in note_sheet,
             '4.40.0 I1/I2/I-h: Record session only for a new note with the AI draft feature; the transcript never goes into the note itself')

# I-h/I-j: drafts and kept settings.
save_draft = swift_func(note_sheet, 'private func saveDraft() {')
restore_draft = swift_func(note_sheet, 'private func restoreDraft() {')
static_check('fields["recording_id"] = attached.id' in save_draft and 'fields["transcript_in_box"]' in save_draft
             and 'messy' not in save_draft and '.transcript' not in save_draft
             and 'RecordingStore.load(id)' in restore_draft and 'insertTranscript(text)' in restore_draft,
             '4.40.0 I-h: a draft keeps the recording\'s id and the box flag, not the transcript, which is reloaded from the recording')
static_check('RecordingSettingsCache.load(server: API.base.absoluteString, user: userId)' in api_swift
             and 'RecordingSettingsCache.save(me.recording, draft: recordingDraft, server: API.base.absoluteString, user: me.id)' in api_swift,
             '4.40.0 I-j: me.recording is kept per server and user for opening offline (removed when a server stops sending it)')

# I5/I-a/I-b/I-c: storage and recording.
static_check('.completeFileProtectionUnlessOpen' in rec_swift and 'FileProtectionType.completeUnlessOpen' in rec_swift
             and 'values.isExcludedFromBackup = true' in rec_swift
             and 'static let audioExtension = "caf"' in rec_swift
             and 'RecordingStore.protect(r.url)' in swift_func(rec_swift, 'private func beginRecording() {'),
             '4.40.0 I5/I-a: recordings are AAC in CAF files, protected completeUnlessOpen and excluded from backups')
recover = swift_func(rec_swift, '@MainActor static func recoverUnfinished() {')
static_check('meta.finished == false' in recover and 'RecordingRules.recoveredDuration(frames: file.length' in recover
             and 'meta.closedEarly = true' in recover and 'guard id != active' in recover
             and app_swift.index('RecordingStore.recoverUnfinished()') < app_swift.index('await api.refreshMe()')
             and 'stopped when the app closed' in rec_swift,
             '4.40.0 I-a: a recording the app closed during is recovered at launch with its length from the audio file')
finish_fn = swift_func(rec_swift, 'private func finish(_ reason: StopReason) {')
tick_fn = swift_func(rec_swift, 'private func tick() {')
static_check('RecordingRules.enoughToStart(RecordingStore.availableBytes())' in swift_func(note_sheet, 'private func prepareToRecord() async {')
             and 'RecordingRules.enoughToGoOn(RecordingStore.availableBytes())' in tick_fn and 'finish(.noSpace)' in tick_fn
             and 'volumeAvailableCapacityForImportantUsageKey' in rec_swift
             and 'audioRecorderDidFinishRecording' in rec_swift and 'recorderFailed(which)' in rec_swift
             and 'RecordingRules.recordedDuration(recorderSeconds:' in rec_swift
             and 'RecordingStore.load' not in finish_fn
             and 'RecordingStore.load' not in swift_func(note_sheet, 'private func recordingStopped(')
             and 'RecordingStore.load' not in swift_func(note_sheet, 'private func markRecordingSaved(id: Int?) {'),
             '4.40.0 I-b/I-c: free space checked before and each minute; a failed recorder keeps what was recorded; a stop never re-reads a protected file')
transcribe_fn = swift_func(note_sheet, 'private func transcribe(_ meta: RecordingMeta, again: Bool = false) async {')
static_check('try await RecordingStore.waitForProtectedData()' in transcribe_fn
             and transcribe_fn.index('waitForProtectedData') < transcribe_fn.index('OnDeviceTranscriber.transcribe(')
             and 'isProtectedDataAvailable' in rec_swift
             and 'Button { transcribeTask?.cancel() }' in note_sheet and 'Stop turning into text' in note_sheet
             and 'transcribeTask?.cancel()' in between(note_sheet, '.onDisappear {', '.background(DismissAttemptWatcher')
             and 'insertTranscript(partial)' in transcribe_fn,
             '4.40.0 I-c/I-d: transcription waits for the phone to be unlocked, runs in a background task, can be stopped (keeping the text so far) and stops when the editor closes')

# I-f/I-g/I-l/I-m/I-n.
begin_fn = swift_func(rec_swift, 'func begin(_ newMeta: RecordingMeta, spokenNotice: Bool) throws {')
prepare_fn = swift_func(rec_swift, 'private func prepareRecorder() {')
static_check('.voiceChat' not in rec_swift and 'EchoCancelled' not in rec_swift and 'mode: .default' in begin_fn
             and '.allowBluetoothHFP' in begin_fn and '.defaultToSpeaker' in begin_fn
             and 'UIAccessibility.announcementDidFinishNotification' in prepare_fn and 'announce("Recording started")' in prepare_fn
             and 'Task.sleep(nanoseconds: 3_000_000_000)' in prepare_fn and 'r.record()' not in prepare_fn
             and 'r.record()' in swift_func(rec_swift, 'private func beginRecording() {')
             and 'RecordingRules.removingOwnPhrases(text)' in rec_swift,
             '4.40.0 I-f/F6: the ordinary audio mode (no voice processing or echo cancellation); recording starts only after "Recording started" was said; the app\'s own phrases are taken out')
static_check('RecordingRules.recordLabel(voiceOver: voiceOverOn)' in note_sheet and '.onReceive(A11y.voiceOverStatusChanges)' in note_sheet,
             '4.40.0 F6: the Record session label asks for headphones while VoiceOver is on')
static_check('.accessibilityFocused($recordingFocus, equals: .stop)' in note_sheet and '.accessibilityFocused($recordingFocus, equals: .recorded)' in note_sheet
             and '.accessibilityFocused($recordingFocus, equals: .box)' in note_sheet
             and 'recordingFocus = .box' in transcribe_fn
             and swift_func(note_sheet, 'private func recordingStopped(').index('recordingFocus = .recorded') < swift_func(note_sheet, 'private func recordingStopped(').index('announceQueued(said)'),
             '4.40.0 I-g: VoiceOver goes to Stop, then the Recorded line (before the stop is said), then the session notes box')
say_paused = swift_func(rec_swift, 'private func sayPaused() {')
static_check('UIApplication.didBecomeActiveNotification' in rec_swift and 'self?.sayPaused()' in rec_swift
             and 'guard phase == .paused, pausedByInterruption, !pausedSaid else { return }' in say_paused and 'pausedSaid = true' in say_paused
             and rec_swift.count('announce("Recording paused. Choose Resume to go on.")') == 1
             and 'pausedSaid = false' in between(rec_swift, 'case .began:', 'case .ended:')
             and 'announce("Recording cancelled.")' in finish_fn,
             '4.40.0 I-l/F9: still paused by a call is said once per interruption, on return if not before; a stop during the notice says Recording cancelled')
static_check('.background(DismissAttemptWatcher { if recordingHere { askingStopToLeave = true } })' in note_sheet
             and 'presentationControllerDidAttemptToDismiss' in rec_swift
             and 'if asking && recordingHere { askingDiscard = false; askingStopToLeave = true }' in note_sheet,
             '4.40.0 I-m: a swipe down or the escape gesture while recording asks Stop recording?')
static_check(account_swift.count('recordingsRemoved(RecordingStore.countAll())') == 2 and 'RecordingStore.count(owner' not in between(account_swift, 'confirmingSignOut, titleVisibility', 'func accountSection'),
             '4.40.0 I-n: the sign-out confirmations count every recording on the phone')

# F5: crash-safe recording, kept as AAC.
store_src = between(rec_swift, 'enum RecordingStore {', '\n// MARK: - Recording')
record_settings = between(store_src, 'static let recordSettings: [String: Any] = [', ']\n')
convert_fn = swift_func(store_src, '@MainActor static func convertWhenReady(_ id: String) {')
static_check(all(x in record_settings for x in ('AVFormatIDKey: Int(kAudioFormatLinearPCM)', 'AVSampleRateKey: 16_000', 'AVNumberOfChannelsKey: 1',
                                                 'AVLinearPCMBitDepthKey: 16', 'AVLinearPCMIsFloatKey: false'))
             and 'AVAudioRecorder(url: url, settings: RecordingStore.recordSettings)' in rec_swift
             and 'kAudioFormatMPEG4AAC' in between(store_src, 'static let keptSettings', ']\n') and 'static let keptExtension = "m4a"' in store_src,
             '4.40.0 F5: recorded as 16 kHz mono 16-bit linear PCM in CAF (readable after a crash), kept as AAC in M4A')
static_check('RecordingStore.convertWhenReady(current.id)' in finish_fn
             and 'try await waitForProtectedData()' in convert_fn and ': await convertToAAC(from: caf, to: m4a)' in convert_fn
             and 'if converted {' in convert_fn and 'try? fm.removeItem(at: caf)' in between(convert_fn, 'if converted {', '} else {')
             and 'let check = try AVAudioFile(forReading: target)' in store_src
             and 'convertWhenReady(id)' in recover and 'await RecordingStore.finishConversion(meta.id)' in transcribe_fn
             and 'try? FileManager.default.removeItem(at: m4aURL(id))' in swift_func(store_src, 'static func delete(_ id: String) {'),
             '4.40.0 F5: a stopped recording is converted to AAC, checked to open, then the CAF deleted; leftovers converted at launch; text made from the kept copy')
static_check('time.begin("Turning a recording into text")' in transcribe_fn
             and transcribe_fn.index('waitForProtectedData') < transcribe_fn.index('time.begin(')
             and 'transcribeTask?.cancel()' in between(transcribe_fn, 'time.begin(', 'announceQueued(')
             and 'onExpiry()' in rec_swift and 'UIApplication.shared.endBackgroundTask(id)' in rec_swift
             and 'beginBackgroundTask' not in note_sheet and rec_swift.count('beginBackgroundTask') == 1
             and 'time.begin("Saving a recording") { conversions[id]?.cancel() }' in convert_fn,
             '4.40.0 F4: every background time ends when iOS says so, stopping the work; none is held while waiting for the phone to unlock')
static_check('keepTranscript(partial, of: meta, complete: false)' in between(transcribe_fn, '} catch {', 'if transcribeExpired')
             and 'updated.transcript = text' in swift_func(note_sheet, 'private func keepTranscript(_ text: String, of meta: RecordingMeta, complete: Bool) {'),
             '4.40.0 F7: text made before a stop, time limit or background expiry is kept with the recording')
static_check('if now / 60 > lastSavedMinute {' in tick_fn and 'lastSavedMinute = now / 60' in tick_fn and '% 60 == 0' not in tick_fn
             and 'lastSavedMinute = 0' in begin_fn,
             '4.40.0 F8: the length is saved and space checked whenever a new whole minute has passed')
static_check('catch APIError.server(let message) where condensedNow && message == RecordingRules.tooLongMessage {' in generate
             and 'clearCondensedParts()' in generate
             and 'kept.condensedParts = nil' in swift_func(note_sheet, 'private func clearCondensedParts() {'),
             '4.40.0 F2: still too long after condensing clears the kept parts so trying again condenses afresh')

recordings_view = between(rec_swift, 'struct RecordingsView: View {', '\n}\n')
replace_fn = swift_func(note_sheet, 'private func replaceTranscript(_ text: String) {')
static_check('var transcriptComplete: Bool?' in rec_swift
             and 'var transcriptPartial: Bool { transcript != nil && transcriptComplete == false }' in rec_swift
             and 'keepTranscript(text, of: meta, complete: true)' in transcribe_fn and 'keepTranscript(partial, of: meta, complete: false)' in transcribe_fn
             and 'updated.transcriptComplete = complete' in swift_func(note_sheet, 'private func keepTranscript(_ text: String, of meta: RecordingMeta, complete: Bool) {')
             and 'startTranscription(attached, again: true)' in note_sheet and note_sheet.count('Turn the whole recording into text again') == 1
             and 'messy.replaceSubrange(range, with: text)' in replace_fn and 'pendingReplacement = text' in replace_fn
             and 'Replace the text from this recording in the session notes box?' in note_sheet
             and 'Button("Replace")' in note_sheet and 'boxTranscript = text' in swift_func(note_sheet, 'private func insertTranscript(_ text: String) {')
             and 'meta.transcriptPartial' in recordings_view and 'Turn the whole recording into text again' in recordings_view
             and 'updated.transcriptComplete = true' in swift_func(recordings_view, 'private func redo(_ meta: RecordingMeta) {'),
             '4.40.0: a recording with only part of its text offers Turn the whole recording into text again (editor and Recordings), replacing the saved part and the part in the box, or asking first')

# I5: deletion.
static_check('RecordingStore.removeAll()' in swift_func(api_swift, 'func signOut() {')
             and 'RecordingStore.removeAll()' in swift_func(api_swift, 'private func removeEveryAccountsData() -> Bool {')
             and 'removeEveryAccountsData()' in swift_func(api_swift, 'func wipeThisPhone(confirming sessionToken: String) {')
             and 'removeEveryAccountsData()' in swift_func(api_swift, 'func finishSignIn(token newToken: String, userId newId: Int?, name: String) {')
             and app_swift.count('RecordingStore.sweep()') >= 2,
             '4.40.0 I5: signing out, a lost-phone wipe and a different server delete every recording; old ones go at launch and on foreground')
static_check('its saved lists and session recordings' in account_swift and 'n(recordings, "session recording", "session recordings")' in login_swift,
             '4.40.0 I5: the lost-phone and server-change confirmations say recordings go too')

# C4: a note already saved.
static_check('A note from this recording was already saved. Write another note from it?' in rec_swift and 'Button("Write another")' in rec_swift
             and 'if meta.noteSaved { askingAnother = meta } else { writing = meta }' in rec_swift
             and 'if meta.noteSaved { text += ", note saved" }' in rec_swift
             and 'markRecordingSaved(id: result.id)' in note_sheet and 'if let id { kept.noteId = id }' in note_sheet,
             '4.40.0 C4: the note id is kept; writing another note from a recording asks first; the row says note saved')

# I3/I4: wording.
static_check('"Record this session with \\(clientName.isEmpty ? "this client" : clientName)?"' in note_sheet
             and 'Only continue if everyone on this session agreed to be recorded. The recording stays on this iPhone and is deleted after' in note_sheet
             # 4.42.0: through consentButton, "Everyone agreed, record" on the iPhone (call false).
             and 'Button(RecordingRules.consentButton(call: recordingCall))' in note_sheet and '.keyboardShortcut(.defaultAction)' in note_sheet
             and 'call ? "Everyone on the call agreed, record" : "Everyone agreed, record"' in rec_swift
             and '"This session is being recorded for case notes."' in rec_swift,
             '4.40.0 I3: the consent question, its buttons and the spoken notice use the shared wording')
static_check('announce("Recording paused. Choose Resume to go on.")' in rec_swift
             and '"Recording stopped, " + durationWords(seconds)' in rec_swift
             and 'announceQueued(Platform.onDevice("Turning the recording into text on this iPhone…"))' in note_sheet
             and 'announceQueued("The recording is now text in the session notes box.")' in note_sheet
             and 'Stop recording? The recording so far is kept on this iPhone.' in note_sheet
             and 'Button("Stop and leave"' in note_sheet and 'Button("Keep recording"' in note_sheet
             and 'kAudioFormatMPEG4AAC' in rec_swift and 'AVNumberOfChannelsKey: 1' in rec_swift
             and 'if now >= RecordingRules.maxSeconds { finish(.limit); return }' in tick_fn
             and 'record()' not in between(rec_swift, 'case .ended:', 'default: break'),
             '4.40.0 I4: the shared wording; AAC mono; 6-hour limit; an interruption never resumes by itself')
static_check(no_hint(rec_swift) and '.accessibilityActions' not in rec_swift
             and 'RecordingRules.elapsedLabel(clock.seconds, paused: paused)' in rec_swift
             and 'No recordings on this iPhone.' in rec_swift
             and '.accessibilityAdjustableAction' in between(rec_swift, 'struct RecordingPlayerView: View {', '\nstruct RecordingNoteSheet'),
             '4.40.0 I7: no hints or rotor-only actions; the time is a silent label; the player position is adjustable')

# I9: Info.plist and project.yml.
mic = 'The microphone is used to record sessions you choose to record and for the hands-free voice assistant. Recordings stay on this iPhone.'
speech = 'Speech recognition turns session recordings into text on this iPhone; recordings never leave it. Spoken commands for the voice assistant are recognized on this iPhone when it supports that; otherwise they are sent to Apple to be recognized.'
static_check(mic in project_yml and speech in project_yml and mic in info_plist and speech in info_plist
             and re.search(r'UIBackgroundModes:\n\s+- audio', project_yml)
             and re.search(r'<key>UIBackgroundModes</key>\s*<array>\s*<string>audio</string>', info_plist),
             '4.40.0 I9: the microphone and speech descriptions, and background audio, in project.yml and Info.plist')

run440 = 'import Foundation\nimport CryptoKit\nenum Platform { static func onDevice(_ text: String) -> String { text } }\n' + '\n'.join([
    swift_decl(rec_swift, 'struct RecordingSettings:'),
    swift_decl(rec_swift, 'struct NoteRecording:'),
    swift_decl(rec_swift, 'struct RecordingConsentReply:'),
    swift_decl(rec_swift, 'struct CondensedPartReply:'),
    swift_decl(rec_swift, 'struct TimedText:'),
    swift_decl(rec_swift, 'enum RecordingRules {'),
    swift_decl(rec_swift, 'enum RecordingSettingsCache {'),
]) + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
let d = JSONDecoder(); d.keyDecodingStrategy = .convertFromSnakeCase
struct Me: Decodable { var recording: RecordingSettings? }
let me = try! d.decode(Me.self, from: Data(#"{"ok":true,"recording":{"enabled":true,"spoken_notice":false,"keep_days":30}}"#.utf8))
check(me.recording == RecordingSettings(enabled: true, spokenNotice: false, keepDays: 30), "me.recording decodes as the server sends it")
check(try! d.decode(Me.self, from: Data(#"{"ok":true}"#.utf8)).recording == nil, "a 4.39.0 me has no recording (no Record session)")
check(try! d.decode(RecordingConsentReply.self, from: Data(#"{"ok":true,"confirmed_at":"2026-12-08 14:05:09"}"#.utf8)).confirmedAt == "2026-12-08 14:05:09",
      "recording_consent's confirmed_at is read")
check(try! d.decode(CondensedPartReply.self, from: Data(#"{"ok":true,"text":"Condensed."}"#.utf8)).text == "Condensed.", "ai_condense_transcript's text is read")
let nr = try! d.decode(NoteRecording.self, from: Data(#"{"recorded_at":"2026-12-08 14:05:00","duration_seconds":3900,"consent_confirmed_at":"2026-12-08 14:04:30","spoken_notice":true,"app":"iPhone app","recorded_by_name":"Synthetic Staff","summary":"Drafted from a session recording made in the iPhone app on Dec 8, 2026 (1 hour 5 minutes)."}"#.utf8))
check(nr.summary?.hasPrefix("Drafted from a session recording") == true && nr.durationSeconds == 3900, "a note's recording and its summary are read")
let chicago = TimeZone(identifier: "America/Chicago")!
check(RecordingRules.siteTimestamp(Date(timeIntervalSince1970: 1_796_000_000), zone: chicago) == "2026-11-29 18:53:20",
      "timestamps are YYYY-MM-DD HH:MM:SS in the site's time zone")
let start = Date(timeIntervalSince1970: 1_800_000_000)
check(!RecordingRules.isExpired(startedAt: start, now: start.addingTimeInterval(29 * 86_400 + 86_399), keepDays: 30)
      && RecordingRules.isExpired(startedAt: start, now: start.addingTimeInterval(30 * 86_400), keepDays: 30),
      "a recording is deleted once it is 30 days old, not before")
check(RecordingRules.daysLeft(startedAt: start, now: start, keepDays: 30) == 30
      && RecordingRules.daysLeft(startedAt: start, now: start.addingTimeInterval(29.5 * 86_400), keepDays: 30) == 1
      && RecordingRules.daysLeft(startedAt: start, now: start.addingTimeInterval(31 * 86_400), keepDays: 30) == 0,
      "deleted in n days counts a part day as a day")

// I-e: parts of at most 50 seconds, cut at the quietest block of the last 3 seconds.
let rate = 22_050.0
let block = Int64(rate * 0.1)
let window = Int64(rate * 50)
var quiet = [Float](repeating: 0.5, count: 30); quiet[12] = 0.01
let cut = RecordingRules.partEnd(start: 0, total: Int64(rate * 125), sampleRate: rate, quietBlocks: quiet, blockFrames: block)
check(cut == window - 30 * block + 12 * block + block / 2 && cut <= window && cut > window - Int64(rate * 3),
      "a part is cut in the middle of the quietest block in the last 3 seconds of its 50")
check(RecordingRules.partEnd(start: 0, total: Int64(rate * 125), sampleRate: rate, quietBlocks: [], blockFrames: block) == window
      && RecordingRules.partEnd(start: 0, total: window, sampleRate: rate, quietBlocks: quiet, blockFrames: block) == window
      && RecordingRules.partEnd(start: 100, total: 100 + window - 1, sampleRate: rate, quietBlocks: quiet, blockFrames: block) == 100 + window - 1,
      "no loudness known: the 50-second limit; 50 seconds or less left: the end of the file")
var at: Int64 = 0, partsSeen = 0
let total = Int64(rate * 600)
while at < total {
    let next = RecordingRules.partEnd(start: at, total: total, sampleRate: rate, quietBlocks: quiet, blockFrames: block)
    if next <= at || next - at > window { check(false, "every part moves on and is at most 50 seconds") }
    at = next; partsSeen += 1
}
check(at == total && partsSeen >= 12, "the parts together are exactly the whole file")
check(RecordingRules.rmsBlocks([0, 0, 1, -1, 0.5], blockSize: 2) == [0, 1, 0.5], "loudness per block")

// C1: the split rule.
let sentence = "This is a sentence about the session. "   // 38 characters
let long = String(repeating: sentence, count: 1200)        // 45,600 characters
check(RecordingRules.needsCondensing(long) && !RecordingRules.needsCondensing(String(repeating: "a", count: 20_000)),
      "only a transcript over 20,000 characters is condensed")
let pieces = RecordingRules.splitTranscript(long)
check(pieces.count == 3 && pieces.allSatisfy { $0.unicodeScalars.count <= 18_000 } && pieces.dropLast().allSatisfy { $0.hasSuffix(".") },
      "parts are at most 18,000 characters, cut after a sentence end")
check(pieces.joined(separator: " ") == long.trimmingCharacters(in: .whitespaces), "the parts together are the whole transcript")
// A sentence end only in the first half is not used: the last space is.
let early = "Short start. " + String(repeating: "word ", count: 5000)
let earlyParts = RecordingRules.splitTranscript(early)
check(earlyParts[0].unicodeScalars.count > 9_000 && earlyParts[0].hasSuffix("word") && earlyParts.allSatisfy { $0.unicodeScalars.count <= 18_000 },
      "a sentence end in the first half of the window is not used; the last space is")
let lineEnds = String(repeating: "x", count: 12_000) + "\n" + String(repeating: "y", count: 12_000)
check(RecordingRules.splitTranscript(lineEnds).first == String(repeating: "x", count: 12_000), "a line end in the second half is a cut")
let noBreaks = String(repeating: "z", count: 40_000)
check(RecordingRules.splitTranscript(noBreaks).map { $0.count } == [18_000, 18_000, 4_000], "no sentence end or space: a hard cut at 18,000")
check(RecordingRules.splitTranscript(String(repeating: "z", count: 18_000 * 20)).count == 20
      && RecordingRules.splitTranscript(String(repeating: "z", count: 18_000 * 20 + 1)).count == 21
      && RecordingRules.maxCondenseParts == 20,
      "20 parts are condensed (6 hours fits); a 21st means the transcript is refused before anything is sent")
check(RecordingRules.tooLongMessage == "That recording is too long to turn into one note. Split the session into shorter recordings.",
      "the too-long message is the server's")
check(RecordingRules.transcriptKey("abc") == "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad"
      && RecordingRules.transcriptKey("abc") != RecordingRules.transcriptKey("abd"),
      "finished parts are kept under the transcript's SHA-256")
check(RecordingRules.condensingStatus(part: 2, of: 5) == "Condensing the recording, part 2 of 5…", "the condensing status")

// I-a/I-b: durations and space.
check(RecordingRules.recoveredDuration(frames: Int64(rate * 754), sampleRate: rate, saved: 720) == 754
      && RecordingRules.recoveredDuration(frames: 0, sampleRate: rate, saved: 720) == 720
      && RecordingRules.recoveredDuration(frames: 0, sampleRate: 0, saved: 0) == 1
      && RecordingRules.recoveredDuration(frames: Int64(rate * 30_000), sampleRate: rate, saved: 0) == 21_600,
      "a recording the app closed during takes its length from the file (at least the last minute saved, at most 6 hours)")
check(RecordingRules.recordedDuration(recorderSeconds: 100, wallSeconds: 130) == 130
      && RecordingRules.recordedDuration(recorderSeconds: 140.4, wallSeconds: 130) == 140
      && RecordingRules.recordedDuration(recorderSeconds: 0, wallSeconds: 0) == 1,
      "the length is the longer of the recorder's time and the wall clock")
check(!RecordingRules.enoughToStart(799_999_999) && RecordingRules.enoughToStart(800_000_000) && RecordingRules.enoughToStart(nil)
      && !RecordingRules.enoughToGoOn(149_999_999) && RecordingRules.enoughToGoOn(150_000_000),
      "800 MB free to start, 150 MB to go on")
check(RecordingRules.recordLabel(voiceOver: true) == "Record session (with VoiceOver, wear headphones so its speech isn't recorded)"
      && RecordingRules.recordLabel(voiceOver: false) == "Record session", "the Record session label")

// I-k, I-j, I-f.
check([403, 404, 422].allSatisfy { RecordingRules.consentRefuses(status: $0) }
      && ![200, 401, 409, 500, 502, 0].contains { RecordingRules.consentRefuses(status: $0) },
      "only 403, 404 and 422 from recording_consent stop a recording starting")
check(RecordingRules.settingsKey(server: "https://a.example/api.php", user: 7) != RecordingRules.settingsKey(server: "https://b.example/api.php", user: 7)
      && RecordingRules.settingsKey(server: "https://a.example/api.php", user: 7) != RecordingRules.settingsKey(server: "https://a.example/api.php", user: 8),
      "settings are kept per server and per user")
let suite = "cms-440-" + UUID().uuidString
RecordingSettingsCache.save(RecordingSettings(enabled: true, spokenNotice: false, keepDays: 30), draft: true, server: suite, user: 7)
let kept = RecordingSettingsCache.load(server: suite, user: 7)
check(kept?.settings == RecordingSettings(enabled: true, spokenNotice: false, keepDays: 30) && kept?.draft == true
      && RecordingSettingsCache.load(server: suite, user: 8) == nil,
      "kept settings come back for the same server and user only")
RecordingSettingsCache.save(nil, draft: false, server: suite, user: 7)
check(RecordingSettingsCache.load(server: suite, user: 7) == nil, "a server that stops sending recording leaves nothing kept")
check(RecordingRules.removingOwnPhrases("Recording started. We practised VoiceOver. recording paused. choose resume to go on. This session is being recorded for case notes.")
      == "We practised VoiceOver. This session is being recorded for case notes.",
      "the app's own phrases are taken out of a transcript; the notice stays")
check(RecordingRules.durationWords(3900) == "1 hour 5 minutes" && RecordingRules.durationWords(30) == "under a minute"
      && RecordingRules.stoppedMessage(720) == "Recording stopped, 12 minutes"
      && RecordingRules.elapsedLabel(720, paused: false) == "Recording, 12 minutes" && RecordingRules.clock(3754) == "1:02:34",
      "durations and the panel's time")
check(RecordingRules.appending("Transcript.", to: "Typed.\n") == "Typed.\n\nTranscript." && RecordingRules.joinParts(["One.", " ", "Two. "]) == "One. Two.",
      "the transcript goes after typed text with a blank line; parts are joined")
check(RecordingRules.speechLocale(preferred: ["es-MX"]) == "es-US" && RecordingRules.speechLocale(preferred: []) == "en-US", "Spanish or English (United States)")
check(RecordingRules.consentTime(server: "2026-12-08 14:07:00", local: "2026-12-08 14:05:00", recordedAt: "2026-12-08 14:05:20") == "2026-12-08 14:05:20",
      "the confirmation time is never after the recording started")
'''
with tempfile.TemporaryDirectory(prefix='cms-440-') as tmp440:
    (Path(tmp440) / 'main.swift').write_text(run440)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(tmp440) / 'm'), str(Path(tmp440) / 'main.swift'), '-o', str(Path(tmp440) / 't')], check=True)
    run = subprocess.run([str(Path(tmp440) / 't')], capture_output=True, text=True)
    print(run.stdout, end='')
    static_check(run.returncode == 0, '4.40.0: the split rule, part cache key, quiet cuts, crash-recovery length, refusals and kept settings run as the app runs them')

# 4.41.0 (M7): the Mac app
import re as _re441
ios441 = Path('ios')
proj441 = (ios441 / 'project.yml').read_text()
mac_target = proj441.split('  CaseManagementMac:', 1)[1] if '  CaseManagementMac:' in proj441 else ''
static_check('platform: macOS' in mac_target and 'path: Sources' in mac_target and 'path: Mac' in mac_target
             and 'AppIntents.swift' in mac_target and 'WidgetShared.swift' in mac_target,
             '4.41.0: a native Mac target shares the iPhone Sources (widget and iPhone-only App Intents left out)')
static_check('macOS: "14.2"' in proj441, '4.41.0: the Mac app needs macOS 14.2 or later')
static_check(all(k in mac_target for k in ('com.apple.security.app-sandbox: true', 'com.apple.security.network.client: true',
             'com.apple.security.files.user-selected.read-write: true', 'com.apple.security.files.downloads.read-write: true',
             'com.apple.security.device.audio-input: true', 'keychain-access-groups', 'ENABLE_HARDENED_RUNTIME: YES')),
             '4.41.0: the Mac app is sandboxed with hardened runtime and only the entitlements it needs')
static_check('CaseManagementMac:' in proj441.split('schemes:', 1)[1] if 'schemes:' in proj441 else False,
             '4.41.0: a shared CaseManagementMac scheme builds it')
rec441 = (ios441 / 'Sources' / 'SessionRecording.swift').read_text()
acct441 = (ios441 / 'Sources' / 'AccountView.swift').read_text()
api441 = (ios441 / 'Sources' / 'API.swift').read_text()
# 4.42.0 replaces 4.41.0's "never on the Mac": the same server and AI draft gate on both.
static_check('!Platform.isMac' not in between(rec441, 'var recordingAllowed: Bool', '\n')
             and 'var recordingAllowed: Bool { recording?.enabled == true && recordingDraft }' in rec441,
             '4.42.0 R1: recording is offered on the Mac, with the server\'s recording.enabled and the AI note generator as on the iPhone')
static_check(_re441.search(r'#if os\(iOS\)[^#]*RecordingsView', acct441) is None
             and 'LabeledContent(Platform.onDevice("Recordings on this iPhone")' in acct441,
             '4.42.0 R7: Recordings on this Mac (Account) on the Mac too')
static_check('if key == "voice" { return false }' in api441.split('func aiHas', 1)[1].split('\n    }', 1)[0],
             '4.41.0: the voice assistant is not offered on the Mac')
raw441 = [p.name for p in (ios441 / 'Sources').glob('*.swift') if p.name != 'PlatformCompat.swift'
          and 'UIAccessibility.post(notification: .announcement' in p.read_text()]
static_check(not raw441, '4.41.0: shared views announce through A11y, not a raw UIAccessibility announcement (' + ', '.join(raw441) + ')')
static_check('"Mac \\(version) (\\(build))"' in api441, '4.41.0: the Mac app sends "Mac <version> (<build>)" as X-App-Version')
rel441 = (ios441 / 'mac-release.sh').read_text()
static_check('notarytool submit' in rel441 and '--keychain-profile "$PROFILE"' in rel441 and '--wait' in rel441
             and 'stapler staple' in rel441 and 'ditto -c -k --keepParent' in rel441 and 'developer-id' in (ios441 / 'MacExportOptions.plist').read_text(),
             '4.41.0: the Mac release script signs with Developer ID, notarizes, staples and zips')
# --apple-id only where the script offers to save the profile: Apple's own tool asks for the password.
static_check('--password' not in rel441 and all('notarytool store-credentials' in l for l in rel441.split('\n') if '--apple-id' in l)
             # Never a password, secret or token variable echoed (the words may appear in instructions).
             and not _re441.search(r'(echo|printf)[^\n]*\$\{?\w*(PASSWORD|SECRET|TOKEN)', rel441, _re441.I),
             '4.41.0: the release script uses the keychain profile and never prints a notary password')
mac441 = (ios441 / 'Mac' / 'MacApp.swift').read_text()
static_check('A newer Mac app, ' in mac441 and 'CMSMacDownloadURL' in mac441 and 'minWidth: 900, minHeight: 600' in mac441,
             '4.41.0: the Mac window is at least 900 by 600 and the sidebar offers a newer Mac app')

# 4.41.0: nothing on the Mac calls it an iPhone or a phone. Every shared string that names the
# device goes through Platform.onDevice (or the signing screen's t/said/tx, which use it), or a
# Platform.isMac choice; iOS-only code (#if os(iOS), or the #else of #if os(macOS)) may say iPhone.
def _ios_only441(lines):
    out, stack = set(), []
    for i, l in enumerate(lines):
        s = l.strip()
        if s.startswith('#if'):
            stack.append('ios' if s == '#if os(iOS)' else ('mac' if s == '#if os(macOS)' else 'other')); continue
        if s.startswith('#else') and stack:
            stack[-1] = {'ios': 'mac', 'mac': 'ios'}.get(stack[-1], 'other'); continue
        if s.startswith('#endif') and stack:
            stack.pop(); continue
        if 'ios' in stack: out.add(i)
    return out
def _literals441(line):
    res, i, n = [], 0, len(line)
    def string(j):
        j += 1
        while j < n:
            if line[j] == '\\' and j + 1 < n and line[j + 1] == '(':
                j = interp(j + 2); continue
            if line[j] == '\\': j += 2; continue
            if line[j] == '"': return j + 1
            j += 1
        return n
    def interp(j):
        depth = 1
        while j < n:
            c = line[j]
            if c == '"': j = string(j); continue
            if c == '(': depth += 1
            elif c == ')':
                depth -= 1
                if depth == 0: return j + 1
            j += 1
        return n
    while i < n:
        if line.startswith('//', i): break
        if line[i] == '"':
            e = string(i); res.append((i, e)); i = e
        else: i += 1
    return res
_dev441 = _re441.compile(r"iPhone|[Tt]his phone|the phone|any phone|teléfono")
_bare441 = []
for _p in sorted((ios441 / 'Sources').glob('*.swift')):
    if _p.name == 'PlatformCompat.swift': continue
    _lines = _p.read_text().split('\n'); _skip = _ios_only441(_lines)
    for _i, _l in enumerate(_lines):
        if _i in _skip or _l.strip().startswith('//'): continue
        for _s, _e in _literals441(_l):
            if not _dev441.search(_l[_s:_e]): continue
            # Earlier lines count only when this line carries on the same expression.
            _cont = _l.strip().startswith(('?', ':', '+', '"', '&&', '||'))
            _ctx = (('\n'.join(_lines[max(0, _i - 2):_i]) + '\n') if _cont else '') + _l[:_s]
            if not _re441.search(r'Platform\.onDevice\(|\bsaid\(|\btx\(|\bt\(|Platform\.isMac \?', _ctx):
                _bare441.append(f'{_p.name}:{_i + 1}')
static_check(not _bare441, '4.41.0: every shared string that names the device goes through Platform.onDevice (' + ', '.join(_bare441[:8]) + ')')
static_check('private func t(_ en: String, _ es: String) -> String { Platform.onDevice(spanish ? es : en) }'
             in (ios441 / 'Sources' / 'DocumentsToSign.swift').read_text(), '4.41.0: the signing screen words the device for the Mac in English and Spanish')
_od441 = '''
check(Platform.onDevice("Entries stay on this phone. This iPhone has no passcode, so set a passcode in Settings.")
      == "Entries stay on this Mac. This Mac has no login password, so set a login password in System Settings.", "device, passcode and Settings")
check(Platform.onDevice("Turn on Notifications in the iPhone's Settings. Hand the phone to Jo Sample.") == "Turn on Notifications in System Settings. Hand the Mac to Jo Sample.",
      "the iPhone's Settings and the phone")
check(Platform.onDevice("Not signed in to the mobile app on any phone.") == "Not signed in to the app on any device.", "the devices list")
check(Platform.onDevice("Este teléfono no tiene conexión. Por favor, devuelva el teléfono.") == "Este Mac no tiene conexión. Por favor, devuelva el Mac.", "Spanish")
check(Platform.onDevice("Enter survey answers taken by phone") == "Enter survey answers taken by phone", "a phone call is still a phone")
'''
with tempfile.TemporaryDirectory(prefix='cms-441-') as tmp441:
    # swiftc here builds for macOS, so onDevice takes its Mac branch.
    _fn441 = swift_func((ios441 / 'Sources' / 'PlatformCompat.swift').read_text(), 'static func onDevice(_ text: String) -> String {')
    (Path(tmp441) / 'main.swift').write_text('import Foundation\nfunc check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }\n'
                                            + 'enum Platform {\n    ' + _fn441 + '\n}\n' + _od441)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(tmp441) / 'm'), str(Path(tmp441) / 'main.swift'), '-o', str(Path(tmp441) / 't')], check=True)
    _r = subprocess.run([str(Path(tmp441) / 't')], capture_output=True, text=True)
    print(_r.stdout, end='')
    static_check(_r.returncode == 0, '4.41.0: on the Mac the device is called this Mac, with System Settings and a login password')

# 4.41.0 review fixes (L-H1, L-H2, L-M1..M5, low)
lock441 = (ios441 / 'Mac' / 'MacAppLock.swift').read_text()
app441 = (ios441 / 'Sources' / 'CaseManagementApp.swift').read_text()
mac441 = (ios441 / 'Mac' / 'MacApp.swift').read_text()
root441 = between(app441, 'struct RootView: View {', '.onAppear {')
# 4.44.0: the signed-in window stays built under the lock (MacLockCover), not drawn, read, hit or
# focused; the lock screen covers it and the title is held at the app's name (see the 4.44.0 block).
static_check('MacLockCover(lock: lock, covered: lock.locked || (api.isSignedIn && !lock.hasUnlocked))' in root441
             and root441.index('MacLockCover(') < root441.index('#else\n            content')
             and 'MacLockedView(lock: lock)' in between(lock441, 'struct MacLockCover', '\n}\n')
             and '.navigationTitle(appDisplayName)' in lock441 and '.toolbar(.hidden, for: .windowToolbar)' in lock441
             and 'lockWindow' not in lock441 and 'hiddenWindows' not in lock441 and 'orderFront' not in lock441
             and 'for window in NSApp.windows where window !== main && window.isVisible' in lock441,
             'L-H1: while locked the Mac window draws only the lock screen (no sidebar, sheet, toolbar or record title); other windows are put away, nothing is brought back')
static_check('.keyboardShortcut(.defaultAction)' in between(lock441, 'struct MacUnlockButton', '\n}\n')
             and '.focused($focused)' in lock441 and '.accessibilityFocused($voiceOverFocused)' in lock441
             and '.modifier(MacUnlockButton())' in app441,
             'L-H1: Return chooses Unlock, which has the keyboard and VoiceOver focus')
cmds441 = between(mac441, 'struct MacCommands: Commands {', '\n}\n')
static_check('&& !lock.handedOver' in cmds441 and 'private var canSwitch: Bool { ready && !window.sheetOpen }' in cmds441
             # 4.44.0: File › New (Command-N) is the ninth command that waits for an open sheet.
             and cmds441.count('.disabled(!canSwitch') == 9 and cmds441.count('.disabled(!ready)') == 2,
             'L-H2/L-M1: no menu command while a client is signing; no section change while a sheet is open')
static_check('if signedIn && unlocked { lockNow() }' in between(lock441, 'func endHandOver()', '\n    }\n')
             and 'return !lock.locked && !lock.handedOver && !macWindow.sheetOpen' in app441
             and 'guard !lock.handedOver else { return }' in mac441,
             'L-H2: a signing screen closed any way but its own close() locks the Mac; reminders and other requests wait')
static_check('Timer(timeInterval: TimeInterval(Self.graceSeconds)' in lock441 and 'RunLoop.main.add(timer, forMode: .common)' in lock441 and 'private func awayTimeUp()' in lock441
             and '"com.apple.screenIsUnlocked"' in lock441 and '"com.apple.screenIsLocked"' in lock441 and 'screensDidSleepNotification' in lock441,
             'L-M2: the Mac locks when 2 minutes away are up, even with the window on screen')
static_check('nonisolated static var phoneCanKeepClientData: Bool {\n        LAContext().canEvaluatePolicy(.deviceOwnerAuthentication, error: nil)\n    }'
             in (ios441 / 'Sources' / 'API.swift').read_text(),
             'L-M3: a Mac with no login password keeps no client data, as an iPhone with no passcode')
static_check('static var hidesRowButtons' in (ios441 / 'Sources' / 'PlatformCompat.swift').read_text()
             and not any('accessibilityHidden(A11y.isVoiceOverRunning)' in p.read_text() for p in (ios441 / 'Sources').glob('*.swift')),
             'L-M4: no button is hidden from VoiceOver on the Mac')
static_check('webRow("User guide", "book.closed", .userGuide)' in mac441 and '.tag(section)' in between(mac441, 'private func webRow(', '\n    }\n')
             and 'CommandGroup(replacing: .help)' in cmds441 and 'CommandGroup(replacing: .textEditing)' in cmds441,
             'L-M5/low: the website rows are sidebar rows and Help menu items; Command-F is only Search Clients')
static_check(' (macOS \\(os.majorVersion).\\(os.minorVersion))' in (ios441 / 'Sources' / 'API.swift').read_text()
             and 'SCDynamicStoreCopyComputerName(nil, nil)' in (ios441 / 'Sources' / 'API.swift').read_text(),
             'low: the Mac is named "<computer name> (macOS X.Y)"')
static_check('NSMicrophoneUsageDescription: The microphone is used to record sessions you choose to record. Recordings stay on this Mac.' in proj441
             and 'NSSpeechRecognitionUsageDescription: Speech recognition turns session recordings into text on this Mac; recordings never leave it.' in proj441
             and 'voice assistant' not in between(proj441, 'path: Mac/Info.plist', 'ITSAppUsesNonExemptEncryption'),
             'low: the Mac usage texts')
static_check('PRODUCT_NAME: CaseManagementMac' in mac_target or 'PRODUCT_NAME: CaseManagementMac' in proj441.split('  CaseManagementMac:', 1)[1],
             'low: the scheme names the product it builds (CaseManagementMac.app)')
static_check('org.nspasteboard.ConcealedType' in (ios441 / 'Sources' / 'PlatformCompat.swift').read_text()
             and 'org.nspasteboard.TransientType' in (ios441 / 'Sources' / 'PlatformCompat.swift').read_text(),
             'low: copied client text is marked concealed and transient on the Mac')
static_check('grep -F "($TEAM)\\""' in rel441 and 'OUT="$START/$1"' in rel441 and 'SAFE_NAME="${NAME//\\//-}"' in rel441
             and '(submission $ID)' in rel441, 'low: the release script checks the team, reads the folder from where it was run, and names a failed submission')
_upd441 = swift_func(mac441, 'static func isNewer(_ version: String, than current: String) -> Bool {')
with tempfile.TemporaryDirectory(prefix='cms-441u-') as tmpu:
    (Path(tmpu) / 'main.swift').write_text('import Foundation\nfunc check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }\n'
        + 'enum MacUpdate {\n    ' + _upd441 + '\n}\n'
        + 'check(!MacUpdate.isNewer("4.41.1", than: "4.41.0") && !MacUpdate.isNewer("4.41.0", than: "4.41.0"), "a website-only patch never offers the Mac app")\n'
        + 'check(MacUpdate.isNewer("4.42.0", than: "4.41.0") && MacUpdate.isNewer("5.0.0", than: "4.41.0") && MacUpdate.isNewer("4.10.0", than: "4.9.3"), "a newer major.minor does, compared as numbers")\n'
        + 'check(!MacUpdate.isNewer("4.40.9", than: "4.41.0") && !MacUpdate.isNewer("", than: "4.41.0"), "an older or missing version does not")\n')
    subprocess.run(['swiftc', '-module-cache-path', str(Path(tmpu) / 'm'), str(Path(tmpu) / 'main.swift'), '-o', str(Path(tmpu) / 't')], check=True)
    _ru = subprocess.run([str(Path(tmpu) / 't')], capture_output=True, text=True)
    print(_ru.stdout, end='')
    static_check(_ru.returncode == 0, 'low: the update line compares only major.minor of server_version')

static_check(all(s in cmds441 for s in ('Menu("Spelling and Grammar")', 'Button("Show Spelling and Grammar") { MacTextCommand.send("showGuessPanel:") }',
             '.keyboardShortcut(":", modifiers: .command)', 'Button("Check Document Now") { MacTextCommand.send("checkSpelling:") }',
             '.keyboardShortcut(";", modifiers: .command)', 'Toggle("Check Spelling While Typing", isOn: text.binding(\\.spellingWhileTyping, "toggleContinuousSpellChecking:"))',
             'Toggle("Smart Quotes", isOn: text.binding(\\.smartQuotes, "toggleAutomaticQuoteSubstitution:"))',
             '"toggleContinuousSpellChecking:"', '"toggleGrammarChecking:"',
             '"toggleAutomaticSpellingCorrection:"', 'Menu("Substitutions")', '"orderFrontSubstitutionsPanel:"',
             '"toggleAutomaticQuoteSubstitution:"', '"toggleAutomaticDashSubstitution:"', '"toggleAutomaticTextReplacement:"'))
             and 'NSApp.sendAction(Selector(selector), to: nil, from: nil)' in mac441
             and cmds441.count('.keyboardShortcut("f"') == 1,
             'low: Edit keeps Spelling and Grammar and Substitutions; Command-F is only Search Clients')
static_check(cmds441.count('.disabled(!text.editing)') == 6 and 'NSApp.keyWindow?.firstResponder as? NSTextView' in mac441
             and 'NSMenu.didBeginTrackingNotification' in mac441 and 'view.isAutomaticTextReplacementEnabled' in mac441,
             'low: the six on/off Edit items show whether they are on for the text being edited, and are off with no text field')

# 4.41.0 lock re-review
static_check('.accessibilityHidden(lock.handedOver)' in mac441 and 'if lock.handedOver {\n                Color(nsColor: .windowBackgroundColor).ignoresSafeArea()' in mac441
             and '.toolbar(lock.handedOver || lock.locked ? .hidden : .automatic, for: .windowToolbar)' in mac441
             and 'titleVisibility = .hidden' in between(lock441, 'func handOver()', '\n    }\n')
             and 'if lock.locked {\n                Color(nsColor' not in mac441,
             'H1: while a client signs, the window under the sheet is covered, hidden from VoiceOver, with no toolbar or title')
static_check('return !lock.locked && !lock.handedOver' in between(app441 := (ios441 / 'Sources' / 'CaseManagementApp.swift').read_text(), 'private var mayAskToSignIn: Bool {', '\n    }\n')
             and 'if api.reauthRequired, mayAskToSignIn { reauth.show(api) }' in app441
             and 'if needed { if mayAskToSignIn { reauth.show(api) } } else { reauth.hide() }' in app441
             and 'if !locked, mayAskToSignIn, api.reauthRequired { reauth.show(api) }' in app441,
             'M1: the Mac never asks to sign in again over the lock or a signing screen; it asks once unlocked')
_cb441 = between(lock441, 'private func cameBack(', '\n    }\n')
static_check('guard !authenticating, awaySince == nil' in lock441 and 'guard !authenticating else { return }' in _cb441
             and 'needsPrompt = true' not in _cb441 and 'awaySince = nil' in between(lock441, 'private func markUnlocked()', '\n    }\n'),
             'M2: the unlock prompt is not counted as going away, a cancelled prompt is not asked again by itself, and unlocking clears time away')
static_check('NSApplication.willBecomeActiveNotification' in lock441 and 'NSApplication.willUnhideNotification' in lock441
             and 'self?.lockIfAwayTooLong()' in lock441, 'M3: the 2-minute check runs before the window draws again')
static_check('guard let self, !self.screenLocked else { return }' in lock441 and 'window is NSPanel || window.isSheet' in lock441
             and 'deinit {' in lock441 and 'removeObserver' in between(lock441, 'deinit {', '\n    }\n')
             and mac441.count('.disabled(lock.locked || lock.handedOver)') == 2
             and '.onReceive(navigation.$tab.dropFirst())' in mac441
             and 'recordingsRemoved(RecordingStore.countAll())' in between(mac441, 'struct MacMainView: View {', '\n    private func handle('),
             'L1/L2/L5/L6/L7/L8: screen lock, windows put away, Help menu, same-tab reminders, sign-out words, observers removed')

# 4.42.0 (R1-R11): the Mac app records calls (a Core Audio process tap and the microphone) and the room.
ios442 = Path('ios')
rec442 = (ios442 / 'Sources' / 'SessionRecording.swift').read_text()
notes442 = (ios442 / 'Sources' / 'ClientsView.swift').read_text()
cap442 = (ios442 / 'Mac' / 'MacCallCapture.swift').read_text()
ui442 = (ios442 / 'Mac' / 'MacRecording.swift').read_text()
lock442 = (ios442 / 'Mac' / 'MacAppLock.swift').read_text()
macapp442 = (ios442 / 'Mac' / 'MacApp.swift').read_text()
app442 = (ios442 / 'Sources' / 'CaseManagementApp.swift').read_text()
proj442 = (ios442 / 'project.yml').read_text()
macplist442 = (ios442 / 'Mac' / 'Info.plist').read_text()
mac_target442 = proj442.split('  CaseManagementMac:', 1)[1].split('\n  CaseManagementWidget:', 1)[0]
consent442 = swift_func(notes442, 'private func consentGiven() async {')

# R1: on, sandboxed, the usage description, the entitlement.
# 4.42.0 final fix 8: it names all sound on this Mac too.
capture_text = ('Sound from the call app you choose (for example Zoom, FaceTime, Teams or Remote Incident Manager), or all sound on this Mac '
                'if you choose that, is recorded with your microphone when you record a session. Recordings stay on this Mac.')
static_check('NSAudioCaptureUsageDescription: ' + capture_text in mac_target442
             and '<key>NSAudioCaptureUsageDescription</key>\n\t<string>' + capture_text + '</string>' in macplist442
             and 'NSMicrophoneUsageDescription: The microphone is used to record sessions you choose to record. Recordings stay on this Mac.' in mac_target442
             and 'NSSpeechRecognitionUsageDescription:' in mac_target442
             and 'com.apple.security.device.audio-input: true' in mac_target442 and 'com.apple.security.app-sandbox: true' in mac_target442
             and 'ENABLE_HARDENED_RUNTIME: YES' in mac_target442 and 'ENABLE_APP_SANDBOX: YES' in mac_target442
             and 'NSAudioCaptureUsageDescription' not in proj442.split('  CaseManagementMac:', 1)[0],
             '4.42.0 R1: the Mac app stays sandboxed with hardened runtime, has the microphone entitlement and says why it records call sound')

# R1/R11: the iPhone is unchanged.
static_check('var recordingAllowed: Bool { recording?.enabled == true && recordingDraft }' in rec442
             and '@StateObject private var recorder = SessionRecorder.forEditor()' in notes442
             and '#else\n        return SessionRecorder()\n        #endif' in swift_func(rec442, 'static func forEditor() -> SessionRecorder {')
             and 'if recordingHere && !Platform.isMac { leaving = true; recorder.stop() }' in notes442
             and 'recorder.isActive && (!Platform.isMac || (' in notes442
             and between(consent442, '#if os(macOS)', '#endif').count('modeFields') == 1
             and 'speak = false' in between(consent442, '#if os(macOS)\n        meta.mode', '#endif')
             and 'return false' in between(notes442, 'private var recordingCall: Bool {', '\n    }\n').split('#else', 1)[1],
             '4.42.0 R1/R9: the iPhone keeps its own recorder, stops when the editor closes, speaks the notice and sends no mode')

# R2: the quiet pickers.
static_check('Picker("What to record", selection: $choice.call)' in ui442 and 'Text("This room (microphone)").tag(false)' in ui442
             and 'Text("A call on this Mac and my microphone").tag(true)' in ui442
             and 'Picker("Call sound from", selection: $choice.sourceID)' in ui442 and 'Text("All sound on this Mac").tag("")' in ui442
             and 'ForEach(choice.apps) { app in Text(app.name).tag(app.id) }' in ui442
             and 'announce' not in between(ui442, 'struct MacRecordChoiceView: View {', '\n}\n')
             and 'onChange' not in between(ui442, 'struct MacRecordChoiceView: View {', '\n}\n')
             and '$0.activationPolicy == .regular' in ui442 and 'RecordingRules.rememberedSource(stored, running: apps.map(\\.id))' in ui442
             and 'if callsOffered { MacRecordChoiceView() }' in notes442,
             '4.42.0 R2: What to record and Call sound from are quiet pickers with plain app names, remembered (All sound when that app is not running)')

# R3: the tap, the excluded processes, the real-time thread and the teardown.
static_check(all(s in cap442 for s in ('CATapDescription(monoGlobalTapButExcludeProcesses: processes)', 'CATapDescription(monoMixdownOfProcesses: processes)',
                                       'description.muteBehavior = .unmuted', 'description.isPrivate = true', 'AudioHardwareCreateProcessTap(description, &created)',
                                       'kAudioAggregateDeviceTapListKey: [[kAudioSubTapUIDKey: tapUID', 'kAudioAggregateDeviceIsPrivateKey: true',
                                       'AudioDeviceCreateIOProcIDWithBlock(&proc, device, nil)', 'AudioDeviceStart(device, proc)',
                                       'kAudioHardwarePropertyProcessObjectList', 'kAudioProcessPropertyBundleID', 'kAudioProcessPropertyPID',
                                       'kAudioHardwarePropertyDefaultOutputDevice', 'self?.rebuild()', 'kAudioTapPropertyDescription')),
             '4.42.0 R3: a private, unmuted Core Audio process tap in a private aggregate device, rebuilt when the output device changes')
excl442 = swift_func(cap442, 'static func excluded(from list: [Entry]) -> [AudioObjectID] {')
static_check('RecordingRules.excludedFromAllSound($0.bundleID, own: own)' in excl442 and '$0.pid == me' in excl442
             and 'let me = getpid()' in excl442 and 'Bundle.main.bundleIdentifier' in excl442
             and all('"' + b + '"' in between(rec442, 'static let excludedSoundBundleIDs', ']\n')
                     for b in ('com.apple.VoiceOver', 'com.apple.speech', 'com.apple.speech.speechsynthesisd', 'com.apple.speech.synthesis.SpeechSynthesisServer', 'com.apple.sirittsd'))
             and '"com.apple.facetime": ["com.apple.avconferenced"]' in rec442,
             '4.42.0 R2/R3: All sound leaves out this app, VoiceOver and the system\'s speech (found by bundle ID at run time); FaceTime takes in avconferenced')
# The block's body (after its parameters).
ioproc442 = between(cap442, 'AudioDeviceCreateIOProcIDWithBlock(&proc, device, nil) {', '\n        }\n').split(' in\n', 1)[1]
ring_write442 = swift_func(cap442, 'func write(_ source: UnsafePointer<Float>, frames: Int, stride: Int, hostTime: UInt64) {')
_forbidden442 = ('Array(', 'append', '.write(from', 'Dispatch', 'lock', 'NSLock', 'print(', 'String(', 'allocate', 'self.', 'self?', 'try', 'Data(', 'AVAudio', '[Float]')
static_check(ioproc442.count('ring.write(') == 1 and not any(f in ioproc442 for f in _forbidden442)
             and not any(f in ring_write442 for f in _forbidden442) and 'cms_atomic_store(counters, written + Int64(count))' in ring_write442
             and 'static inline void cms_atomic_store' in (ios442 / 'Mac' / 'MacAudioAtomics.h').read_text()
             and 'memory_order_release' in (ios442 / 'Mac' / 'MacAudioAtomics.h').read_text()
             and 'SWIFT_OBJC_BRIDGING_HEADER: Mac/MacAudioAtomics.h' in mac_target442
             and 'samples = .allocate(capacity: size)' in between(cap442, 'init(capacity: Int) {', '\n    }\n'),
             '4.42.0 R3: the real-time IOProc only copies into a ring buffer allocated before it starts (no allocation, lock, file work or messaging), with release/acquire atomics')
teardown442 = swift_func(cap442, 'private func destroyAggregate() {') + swift_func(cap442, 'private func destroyTap() {')
static_check(teardown442.index('AudioDeviceStop(') < teardown442.index('AudioDeviceDestroyIOProcID(') < teardown442.index('AudioHardwareDestroyAggregateDevice(')
             < teardown442.index('AudioHardwareDestroyProcessTap(')
             and swift_func(cap442, 'private func destroyTap() {').index('destroyAggregate()') < swift_func(cap442, 'private func destroyTap() {').index('AudioHardwareDestroyProcessTap(')
             and 'AudioObjectRemovePropertyListenerBlock' in teardown442
             and 'capture?.stop()' in swift_func(cap442, 'func stop() {\n        guard state != .stopped') if 'func stop() {\n        guard state != .stopped' in cap442 else False,
             '4.42.0 R3: the tap is taken down in reverse order (stop, IOProc, aggregate device, tap) on stop, failure and quit')
static_check('func applicationShouldTerminate(_ sender: NSApplication) -> NSApplication.TerminateReply {' in ui442
             and 'alert.messageText = question.title' in ui442 and 'recorder.stopForQuit()\n        return .terminateNow' in ui442
             and '@NSApplicationDelegateAdaptor(MacAppDelegate.self)' in app442,
             '4.42.0 R6: quitting while recording asks once, then stops cleanly')
static_check('static let recordSettings' in rec442 and 'try AVAudioFile(forWriting: url, settings: RecordingStore.recordSettings, commonFormat: .pcmFormatFloat32' in cap442
             and 'MacCallWriter' in cap442 and 'let queue = DispatchQueue(label: "cms.recording.writer"' in cap442,
             '4.42.0 R3/R4: both channels are written on a serial queue as 16 kHz mono 16-bit linear PCM CAF files, as the iPhone records')

# R3: the permission.
static_check('Button("Open System Settings") { MacPrivacySettings.openSystemAudio() }' in ui442
             and 'Button("Carry on with the microphone only") { recorder.carryOnMicrophoneOnly() }' in ui442
             and 'x-apple.systempreferences:com.apple.preference.security?Privacy_AudioCapture' in cap442
             and '.accessibilityFocused($problemFocused)' in ui442
             and 'RecordingRules.callStartFailedMessage(appName: appDisplayName)' in cap442
             and 'RecordingRules.noCallSoundMessage(appName: appDisplayName)' in cap442,
             '4.42.0 R3: a call sound that cannot be recorded (or is silent) says so once, with Open System Settings; never silently')

# R4: the microphone in call mode.
static_check('try input.setVoiceProcessingEnabled(true)' in cap442
             and 'AVAudioVoiceProcessingOtherAudioDuckingConfiguration(\n                enableAdvancedDucking: false, duckingLevel: .min)' in cap442
             and 'makeEngine(voiceProcessing: false)' in cap442 and 'Wear headphones.' in rec442 and 'Text(RecordingRules.echoWarning)' in ui442
             and 'AVAudioRecorder(url: url, settings: RecordingStore.recordSettings)' in rec442,
             '4.42.0 R4: call mode records the microphone with echo cancellation (ducking at its least), without it if it fails (headphones suggested); the room as before')

# R5: the notice.
static_check('Toggle(RecordingRules.noticeToggleLabel, isOn: $recorder.noticeSaid)' in ui442
             and 'announceQueued(RecordingRules.sayNotice)' in rec442
             and 'if answeredNotice { current.spokenNotice = noticeSaid }' in rec442
             and 'noticeSaid' not in consent442 and 'meta.spokenNotice = false' in consent442,
             '4.42.0 R5/MH1: in a call the staff member says the notice (announced once); spoken_notice is "I said the notice", which starts unticked')

# R6: while recording.
static_check('NSStatusBar.system.statusItem(withLength: NSStatusItem.variableLength)' in ui442
             # 4.44.0: through MacRecordingControl, which the Recording menu uses too.
             and '@objc private func stopRecording() { MacRecordingControl.stop(lock: lock) }' in between(ui442, 'final class MacRecordingStatusItem:', '\n}\n')
             and 'recorder.stop()' in between(ui442, '@MainActor enum MacRecordingControl {', '\n}\n')
             and 'MacRecordingStatusItem.shared.attach(lock: lock)' in macapp442 and 'MenuBarExtra' not in macapp442
             and 'MacLockRecordingBar(recorder: SessionRecorder.macShared, clock: SessionRecorder.macShared.clock)' in lock442
             and 'recorder.stop()' in between(ui442, 'struct MacLockRecordingBar: View {', '\n}\n')
             and 'RecordingRules.elapsedLabel(clock.seconds, paused: recorder.phase == .paused)' in ui442
             and 'func applicationDockMenu(_ sender: NSApplication) -> NSMenu?' in ui442 and 'title: "Stop recording"' in ui442
             and 'beginActivity(options: [.idleSystemSleepDisabled, .userInitiated]' in rec442
             and 'static let macShared = SessionRecorder()' in rec442,
             '4.42.0 R6: the menu bar item, the Dock menu and the lock screen each stop the recording; the Mac stays awake; the recorder outlives the locked editor')

# R7: storage.
static_check('AVNumberOfChannelsKey: 2' in between(rec442, 'static let keptCallSettings', ']\n')
             and 'convertCallToAAC(mic: caf, call: call, to: m4a)' in rec442 and 'check.fileFormat.channelCount == 2' in rec442
             and 'try? fm.removeItem(at: call)' in between(swift_func(rec442, '@MainActor static func convertWhenReady(_ id: String) {'), 'if converted {', '} else {')
             and 'var isCall = load(id)?.isCall == true && hasFrames(call)' in rec442
             and 'for suffix in channelSuffixes { try? FileManager.default.removeItem(at: channelURL(id, suffix)) }' in rec442
             and '.map { recordingId(fileName: $0) }).count' in rec442 and 'let id = recordingId(fileName: name)' in rec442
             and 'var mode: String? = nil' in rec442 and 'var callSource: String? = nil' in rec442,
             '4.42.0 R7: a call is kept as two-channel AAC (microphone, call), the CAF files kept until it converts; channel files are counted, swept and deleted with their recording')

# R8, R9: transcription and the requests.
static_check('guard Platform.isMac, RecordingStore.hasCallChannel(meta) else {' in rec442
             and 'OnDeviceTranscriber.transcribe(meta) { done, soFar in' in notes442 and 'OnDeviceTranscriber.transcribe(meta) { done, partial in' in rec442
             and rec442.count('request.requiresOnDeviceRecognition = true') == 2 and 'requiresOnDeviceRecognition = false' not in rec442,
             '4.42.0 R8: a call is made into text one channel at a time on the Mac only (never server recognition), merged into labelled lines')
static_check('for (key, value) in RecordingRules.modeFields(mode: mode, callSource: callSource) { payload[key] = value }' in rec442
             and 'for (key, value) in RecordingRules.modeFields(mode: mode, callSource: source.name) { body[key] = value }' in consent442
             and consent442.index('modeFields') < consent442.index('await api.confirmRecordingConsent(body)')
             and 'if let mode = attached?.mode { partBody["mode"] = mode }' in notes442
             and 'if let mode = attached?.mode { genBody["mode"] = mode }' in between(notes442, 'genBody["source"] = "recording"', 'guard let condensed')
             and 'let mode: String?\n    let callSource: String?' in rec442,
             '4.42.0 R9: mode and call_source go to recording_consent and add_note\'s recording; mode to ai_condense_transcript and ai_generate_note; the reply fields are optional')

# R10: the Mac's wording.
static_check('static func consentButton(call: Bool) -> String { call ? "Everyone on the call agreed, record" : "Everyone agreed, record" }' in rec442
             and 'announceQueued(linked ? RecordingRules.stoppedElsewhereMessage(kept) : RecordingRules.stoppedToRecordingsMessage(kept))' in rec442
             and 'System Settings › Privacy & Security › Microphone' in notes442,
             '4.42.0 R10: the Mac\'s consent button and wording')

# 4.42.0 review fixes (fixes-4420.md, MAC).
resume442 = between(cap442, 'case .paused:\n            guard let engine else { return false }', 'case .ready:')
static_check(resume442.index('engine.start()') < resume442.index('writer.ring.setPaused(false)')
             and 'guard (try? engine.start()) != nil else { return false }' in resume442
             and 'announce("The recording could not go on. It is still paused.' in rec442,
             '4.42.0 CH3: on resume the microphone starts first; the call is taken again only after, and a failed start stays paused and says so')
noticefn442 = swift_func(rec442, 'private func noticeChanged() {')
static_check('@Published var noticeSaid = false { didSet { noticeChanged() } }' in rec442
             and 'current.spokenNotice = noticeSaid' in noticefn442 and 'RecordingStore.save(current)' in noticefn442
             and 'noticeSaid = false' in swift_func(rec442, 'func begin(_ newMeta: RecordingMeta, spokenNotice: Bool) throws {')
             and 'let answeredNotice = startedAsCall' in rec442 and 'noticeSaid = true' not in rec442 + ui442 + notes442,
             '4.42.0 MH1: "I said the notice" starts unticked every time, is saved with the recording as it changes, and is the note\'s spoken_notice')
carry442 = swift_func(rec442, 'func carryOnMicrophoneOnly() {')
static_check('if !kept {\n            current.mode = "room"' in carry442 and 'focusStopRequests += 1' in carry442 and 'callSoundDropped = true' in carry442
             and 'var showsCallExtras: Bool { isActive && startedAsCall }' in rec442 and 'if recorder.showsCallExtras {' in ui442
             and 'return writer.callRecorded' in cap442 and 'var callRecorded: Bool { ring.everHeard }' in cap442
             and '.onValueChange(of: recorder.focusStopRequests)' in notes442,
             '4.42.0 MH2/CH2: the microphone only keeps any call sound recorded (else it becomes the room), keeps the notice toggle and moves VoiceOver to Stop')
rebuild442 = swift_func(cap442, 'private func rebuild(attempt: Int = 0) {')
static_check('destroyTap()' not in rebuild442 and 'destroyAggregate()' in rebuild442 and '(attempt == 0 ? 0.5 : 2)' in rebuild442
             and 'report(.deviceChanged(retrying: true))' in rebuild442 and 'report(.deviceChanged(retrying: false))' in rebuild442
             and 'case startFailed' in cap442 and 'case silent(offerMicrophoneOnly: Bool)' in cap442,
             '4.42.0 CH2: a fault is told apart from silence; a failed rebuild keeps the tap and tries again after 0.5 and 2 seconds, then on the next output change')
static_check('keepForItsNote(&current)' in rec442 and 'current.awaitingNote = true' in rec442 and 'fields["recording_id"] = current.id' in rec442
             and 'attachStoppedElsewhere()' in notes442 and 'meta.awaitingNote == true, !meta.noteSaved' in notes442
             and 'recordingStopped(meta, reason)' in swift_func(notes442, 'private func attachStoppedElsewhere() {')
             and 'return RecordingRules.noteDraftKey(clientId: clientId, sessionId: sessionId)' in notes442,
             '4.42.0 MH3: a recording stopped with its note closed reaches that note when it is next opened (also after a relaunch, through its draft)')
issue442 = swift_func(rec442, 'private func callIssueChanged(_ issue: MacCallIssue?) {')
static_check('announceQueued(' in issue442 and 'NSApp.isActive' in issue442 and 'RecordingRules.callSoundBackMessage' in issue442
             and 'if let line = recorder.callStatusLine { Text(line) }' in ui442 and 'if let line = recorder.callStatusLine {' in swift_func(ui442, 'func menuNeedsUpdate(_ menu: NSMenu) {'),
             '4.42.0 MH4: call-sound problems show on the lock screen and in the menu bar menu, are said once when no editor is in front, and clear when it returns')
static_check('&& editNote == nil && addendumParent == nil))' in notes442 and 'if recordingOffered || (Platform.isMac && recordingHere) {' in notes442
             and notes442.index('} else if let attached {') < notes442.index('Text("Another session is being recorded.')
             and 'Label("Stop recording", systemImage: "stop.circle")' in between(notes442, 'Text("Another session is being recorded.', '} else if canRecord == .yes {'),
             '4.42.0 MM1/MM2: only a new note\'s editor records; Stop stays while recording; an attached recording comes first; another session\'s recording can be stopped')
static_check('Button("Try again") { recorder.retryCallSound() }' in ui442 and 'func retryNow() {' in cap442
             and 'Privacy_AudioCapture' in cap442 and 'Privacy_ScreenCapture' not in cap442.split('enum MacPrivacySettings', 1)[1].split('\n', 3)[3],
             '4.42.0 MM4: Try again makes a new tap; System Settings opens at System Audio Recording')
static_check('guard let self, !self.voiceProcessingOff else { return }' in rec442 and 'announceQueued(RecordingRules.echoWarning)' in rec442
             and '.onValueChange(of: issue.message) { _ in focusProblem() }' in ui442
             and 'NotificationCenter.default.post(name: .macRecordingStoppedOnLock, object: nil)' in ui442
             and '.onReceive(NotificationCenter.default.publisher(for: .macRecordingStoppedOnLock))' in lock442,
             '4.42.0 ML1/ML2: the echo warning is said once; VoiceOver moves when the problem changes and after the lock screen\'s Stop')
static_check('button.setAccessibilityLabel(label)' in ui442 and 'NSStatusBar.system.removeStatusItem(item)' in ui442
             and 'if !locked && (recorder.phase == .recording || recorder.phase == .paused) {' in ui442 and '$0.locked || $0.handedOver' in ui442,
             '4.42.0 ML3/ML4: the menu bar item reads its time with VoiceOver, is there exactly while recording, and offers only Stop while locked')
static_check('kAEQuitReason' in ui442 and 'NSWorkspace.willPowerOffNotification' in ui442 and 'RecordingRules.quitQuestion(seconds:' in ui442
             and 'NSWorkspace.willSleepNotification' in rec442 and 'NSWorkspace.didWakeNotification' in rec442,
             '4.42.0 ML5/ML6: quitting names the length (or nothing kept), logging out or shutting down stops without asking; sleep is not counted')
static_check('if current.isCall && callChoice == nil {\n            current.mode = "room"' in rec442
             and 'guard Platform.isMac, RecordingStore.hasCallChannel(meta) else {' in rec442,
             '4.42.0 ML9: a call with no source, or with no call channel, is made into text as one voice')
static_check('private var callsOffered: Bool { api.recording?.calls == true }' in notes442 and 'return callsOffered && MacRecordingChoice.shared.call' in notes442
             and '"calls": settings.calls' in rec442,
             '4.42.0: call mode only when the server says me.recording.calls')
static_check('kAudioTapPropertyFormat), (output, kAudioDevicePropertyNominalSampleRate)' in cap442 and '(aggregate, kAudioDevicePropertyNominalSampleRate)' in cap442
             and 'kAudioDevicePropertyIOProcStreamUsage' in cap442 and 'kAudioStreamPropertyVirtualFormat' in cap442
             and 'Self.lastInputFormat(device) ?? Self.tapFormat(tap)' in cap442,
             '4.42.0 CH1: a change of rate or format rebuilds; the rate is the tap stream\'s own; the output device\'s inputs are left off')
static_check('func beginSegment(host: UInt64) {' in cap442 and 'writer.beginSegment(host: mach_absolute_time())' in cap442
             and 'host: time.isHostTimeValid ? time.hostTime : 0' in cap442 and 'time.mFlags.contains(.hostTimeValid) ? time.mHostTime : 0' in cap442
             and 'if let anchor = ring.anchor() {' in cap442 and 'padMic' not in cap442,
             '4.42.0 CM1: both channels are placed by host time (start, resume, rebuild, microphone restart, a full ring)')
static_check('if source.bundleID != nil && processes.isEmpty { return }' in cap442 and 'guard tap != kAudioObjectUnknown, let description = tapDescription else { makeTap(); return }' in cap442
             and 'if status == noErr { appliedProcesses = processes }' in cap442,
             '4.42.0 CM2/CL2: an app with nothing playing yet waits for the process list (never called a refusal); the list compares with what was applied')
static_check('writer.ring.resetHeard()' in swift_func(cap442, 'private func rebuilt() {') and 'startSilenceCheck()' in swift_func(cap442, 'private func rebuilt() {')
             and 'silent >= Double(RecordingRules.silentDropSeconds)' in cap442,
             '4.42.0 CM3: silence is watched again after a rebuild; the microphone only is offered after 60 seconds of it')
tapstop442 = between(cap442, '    func stop() {\n        writer.ring.setPaused(true)', '\n    }\n')
static_check('queue.async' in tapstop442 and 'queue.sync' not in tapstop442 and 'capture?.stop()' in cap442,
             '4.42.0 CL3: stopping never waits on the tap\'s queue (macOS may be asking for permission on it)')
static_check(rec442.count('pending?.stop()') == 2 and 'try? FileManager.default.removeItem(at: micURL)' in cap442
             and 'guard throttle.due() else { return }' in rec442 and 'catch TranscriptionError.unreadable {\n            return []' in rec442,
             '4.42.0 CL5/CL6/CL7/CL8: the notice phase\'s recorder is stopped; no lone microphone file; merges at most once a second; an unreadable channel is silent')

# 4.42.0 final fixes (re-review).
finish442 = swift_func(rec442, 'private func finish(_ reason: StopReason) {')
static_check('func stopForQuit() {' in rec442 and 'if onStop == nil || quitting {' in finish442
             and 'linked = keepForItsNote(&current)' in finish442
             and finish442.index('keepForItsNote(&current)') < finish442.index('RecordingStore.save(current)') < finish442.index('onStop?(current, reason)')
             and ui442.count('stopForQuit()') == 3 and 'recorder.stop()\n        return .terminateNow' not in ui442,
             '4.42.0 final 1: quitting, logging out or shutting down links the recording to its note\'s draft at once, even with the editor open')
keep442 = swift_func(rec442, 'private func keepForItsNote(_ current: inout RecordingMeta) -> Bool {')
attach442 = swift_func(notes442, 'private func attachStoppedElsewhere() {')
static_check('RecordingRules.draftTakesRecording(draftRecordingId: fields["recording_id"], newId: current.id' in keep442
             and 'fields["transcript_in_box"] = ""' in keep442
             and keep442.index('else { return false }') < keep442.index('current.awaitingNote = true')
             and 'guard editNote == nil, addendumParent == nil, recording == nil else { return }' in attach442
             and 'attached == nil || attached?.id == id' in attach442 and 'meta.server == API.base.absoluteString' in attach442
             and 'SessionRecorder.StopReason(keptName: meta.stopReason)' in attach442 and 'current.stopReason = reason.keptName' in finish442
             and 'RecordingRules.stoppedToRecordingsMessage(kept)' in finish442,
             '4.42.0 final 2: a recording stopped elsewhere never replaces one attached or in a draft; its stop reason and server are kept')
convert442 = swift_func(rec442, '@MainActor static func convertWhenReady(_ id: String) {')
static_check('var isCall = load(id)?.isCall == true && hasFrames(call)' in convert442 and 'await !hasSound(call)' in convert442
             and 'kept.mode = "room"' in convert442 and 'try? fm.removeItem(at: call)' in between(convert442, 'if converted {', '} else {')
             and 'guard meta.isCall else { return false }' in swift_func(rec442, 'nonisolated static func hasCallChannel(_ meta: RecordingMeta) -> Bool {')
             and 'if current.isCall && !callHeard {\n            current.mode = "room"' in finish442
             and 'var callRecorded: Bool { ring.everHeard }' in cap442 and 'cms_atomic_store(counters + 8, 1)' in cap442
             and 'resetHeard' not in between(cap442, 'var everHeard: Bool', '\n'),
             '4.42.0 final 3: one rule: a call if and only if call sound was heard; a room recording is one channel and its call file is dropped')
static_check('try mic.pad(to: min(at, self.padLimit(rate: mic.sampleRate)), slack: self.slack)' in cap442
             and 'try call.pad(to: min(at, padLimit(rate: call.sampleRate)), slack: slack)' in cap442
             and 'segmentFrame + Int64(((Date().timeIntervalSince(segmentWall) + 5) * rate).rounded())' in cap442
             and 'queue.sync { [self] in' in swift_func(cap442, 'func beginSegment(host: UInt64) {'),
             '4.42.0 final 4/5: no silence pad goes past the wall-clock time since the stretch began plus 5 seconds; a resume\'s stretch begins before the ring takes sound')
static_check('case stoppedHearing' in cap442 and 'lastHeard = watchSeconds' in cap442 and 'watchSeconds += min(3,' in cap442
             and 'RecordingRules.appClosedMessage(name)' in cap442 and 'NSWorkspace.didTerminateApplicationNotification' in cap442
             and 'inFront ? priority : .high' in (ios442 / 'Sources' / 'PlatformCompat.swift').read_text(),
             '4.42.0 final 6/7/9: silence is watched all through (by the clock); the chosen app quitting is said once; announcements reach VoiceOver from behind')

run442 = 'import Foundation\nimport CryptoKit\nenum Platform { static func onDevice(_ text: String) -> String { text } }\n' + '\n'.join([
    swift_decl(rec442, 'struct NoteRecording:'),
    swift_decl(rec442, 'struct TimedText:'),
    swift_decl(rec442, 'enum RecordingRules {'),
    swift_decl(rec442, 'struct RecordingSettings:'),
    swift_decl(rec442, 'struct RecordingMeta:'),
]) + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
func t(_ s: Double, _ e: Double, _ x: String) -> TimedText { TimedText(start: s, end: e, text: x) }
// R8: the labelled merge.
let merged = RecordingRules.mergeLabelled(
    staff: [t(0, 1.5, "Hello, can you hear me?"), t(1.6, 2.4, "Good."), t(9, 10, "Open the Start menu."), t(12.5, 13, "Then press Enter.")],
    others: [t(3, 4, "Yes, I can."), t(4.2, 5, "JAWS says"), t(5.1, 6, "Start menu, open."), t(9, 9.5, "Okay.")])
check(merged == "Staff member: Hello, can you hear me? Good.\nOthers on the call: Yes, I can. JAWS says Start menu, open.\nStaff member: Open the Start menu.\nOthers on the call: Okay.\nStaff member: Then press Enter.",
      "the channels merge in time order; a new line when the speaker changes or after a pause over 2 seconds; the staff member first at the same moment")
check(RecordingRules.mergeLabelled(staff: [t(0, 1, "Recording started."), t(1.2, 2, "  ")], others: []) == "", "the app's own phrases and empty pieces leave no line")
check(RecordingRules.mergeLabelled(staff: [], others: [t(0, 1, "One."), t(3.5, 4, "Two.")]) == "Others on the call: One.\nOthers on the call: Two.", "a pause over 2 seconds starts a new line")
check(RecordingRules.mergeLabelled(staff: [], others: [t(0, 1, "One."), t(3, 4, "Two.")]) == "Others on the call: One. Two.", "a pause of 2 seconds does not")
// R9: the request fields.
check(RecordingRules.modeFields(mode: nil, callSource: "zoom.us").isEmpty, "the iPhone sends no mode and no call_source")
check(RecordingRules.modeFields(mode: "room", callSource: "zoom.us") as? [String: String] == ["mode": "room"], "the room never sends call_source")
check(RecordingRules.modeFields(mode: "call", callSource: " zoom.us\n") as? [String: String] == ["mode": "call", "call_source": "zoom.us"], "a call sends mode and the app's name")
check(RecordingRules.callSourceText(String(repeating: "é", count: 70)).unicodeScalars.count == 60
      && RecordingRules.callSourceText("Zoom\u{200B}\u{0007} Workplace") == "Zoom Workplace" && RecordingRules.callSourceText("\n") == "another app",
      "call_source is plain text of 1 to 60 characters")
var meta = RecordingMeta(id: "x", owner: 1, server: "s", clientId: 2, clientName: "Synthetic Client", trackId: nil, sessionId: nil,
                         recordedAt: "2026-12-08 10:00:00", startedAt: Date(), durationSeconds: 60, consentConfirmedAt: "2026-12-08 09:59:50", spokenNotice: true)
check(Set(meta.notePayload.keys) == ["recorded_at", "duration_seconds", "consent_confirmed_at", "spoken_notice"], "an iPhone recording's add_note object is as in 4.40.0")
meta.mode = "call"; meta.callSource = "FaceTime"
check(meta.notePayload["mode"] as? String == "call" && meta.notePayload["call_source"] as? String == "FaceTime", "a Mac call's add_note object has mode and call_source")
let enc = JSONEncoder(); let dec = JSONDecoder()
let old = try! JSONSerialization.jsonObject(with: try! enc.encode(meta)) as! [String: Any]
var oldOnly = old; oldOnly.removeValue(forKey: "mode"); oldOnly.removeValue(forKey: "callSource")
check((try? dec.decode(RecordingMeta.self, from: JSONSerialization.data(withJSONObject: oldOnly)))?.mode == nil, "a recording kept by 4.40.0 or 4.41.0 still opens (as the room)")
let d = JSONDecoder(); d.keyDecodingStrategy = .convertFromSnakeCase
let callNote = try! d.decode(NoteRecording.self, from: Data(#"{"summary":"Drafted.","mode":"call","call_source":"zoom.us"}"#.utf8))
let roomNote = try! d.decode(NoteRecording.self, from: Data(#"{"summary":"Drafted."}"#.utf8))
check(callNote.callSource == "zoom.us" && callNote.mode == "call" && roomNote.mode == nil, "recording_api's mode and call_source are read when sent, optional otherwise")
// R2/R3: the processes.
let own = "org.example.cms.mac"
check(["com.apple.VoiceOver", "com.apple.speech", "com.apple.speech.speechsynthesisd", "com.apple.speech.synthesis.SpeechSynthesisServer",
       "com.apple.sirittsd", "org.example.cms.mac", "com.example.VoiceOverAudioSplit"].allSatisfy { RecordingRules.excludedFromAllSound($0, own: own) }
      && !["us.zoom.xos", "com.apple.FaceTime", "com.apple.avconferenced", "com.microsoft.teams2", "com.pneumasolutions.rim", "", "com.apple.Safari"]
          .contains { RecordingRules.excludedFromAllSound($0, own: own) },
      "All sound leaves out this app, VoiceOver and the system's speech, and nothing a call plays")
check(RecordingRules.playsSoundFor("com.apple.avconferenced", app: "com.apple.FaceTime") && RecordingRules.playsSoundFor("com.microsoft.teams2.helper", app: "com.microsoft.teams2")
      && RecordingRules.playsSoundFor("com.pneumasolutions.rim.helper.Plugin", app: "com.pneumasolutions.rim") && RecordingRules.playsSoundFor("us.zoom.xos", app: "us.zoom.xos")
      && !RecordingRules.playsSoundFor("com.apple.avconferenced", app: "us.zoom.xos") && !RecordingRules.playsSoundFor("com.microsoft.teams2x", app: "com.microsoft.teams2"),
      "a chosen app takes in its helpers (FaceTime: avconferenced) and nothing else")
check(RecordingRules.rememberedSource("us.zoom.xos", running: ["us.zoom.xos"]) == "us.zoom.xos" && RecordingRules.rememberedSource("us.zoom.xos", running: []) == "",
      "the remembered app, or All sound when it is not running")
check(RecordingRules.consentButton(call: false) == "Everyone agreed, record" && RecordingRules.consentButton(call: true) == "Everyone on the call agreed, record", "the consent buttons")
// 4.42.0 review fixes.
check(RecordingRules.noCallSoundMessage(appName: "CMS").hasPrefix("No call sound yet.") && RecordingRules.noCallSoundMessage(appName: "CMS").contains("turn on CMS under System Audio Recording Only")
      && RecordingRules.noCallSoundMessage(appName: "CMS").contains("reopening ends this recording")
      && RecordingRules.callStartFailedMessage(appName: "CMS").hasPrefix("Call sound couldn't be recorded. Choose Try again.")
      && RecordingRules.deviceChangedMessage(retrying: true) == "Call sound stopped being recorded because the sound device changed. Trying again…",
      "CH2/CM3/MM4: silence, a fault and a device change each have their own words; reopening is said to end the recording")
check(RecordingRules.silentCallSeconds == 20 && RecordingRules.silentDropSeconds == 60, "CM3: no call sound shown after 20 seconds, the microphone only offered after 60")
check(RecordingRules.playsSoundFor("org.mozilla.plugincontainer", app: "org.mozilla.firefox")
      && RecordingRules.playsSoundFor("com.google.Chrome.helper.renderer", app: "com.google.Chrome.app.abcdef")
      && RecordingRules.playsSoundFor("com.microsoft.edgemac.helper", app: "com.microsoft.edgemac.app.xyz")
      && RecordingRules.playsSoundFor("com.brave.Browser.helper", app: "com.brave.Browser.app.xyz")
      && !RecordingRules.playsSoundFor("com.google.Chrome.helper", app: "com.microsoft.edgemac.app.xyz"),
      "CM2: Firefox takes in its plugin-container; a Chromium web app its browser's helpers")
let procs: [(pid: Int32, bundleID: String)] = [(10, "com.apple.WebKit.GPU"), (11, "us.zoom.xos"), (12, "com.apple.Safari")]
check(RecordingRules.soundProcesses(app: "us.zoom.xos", pid: 11, in: procs) == [1]
      && RecordingRules.soundProcesses(app: "org.example.webviewapp", pid: 99, in: procs) == [0]
      && RecordingRules.soundProcesses(app: "us.zoom.xos", pid: 11, in: [(pid: Int32(12), bundleID: "com.apple.Safari")]).isEmpty,
      "CM2: an app with no audio process of its own takes in WebKit's GPU process; with none at all the tap waits")
check(RecordingRules.noteDraftKey(clientId: 4, sessionId: 9) == "note-4-session-9" && RecordingRules.noteDraftKey(clientId: 4, sessionId: nil) == "note-4",
      "MH3: a recording stopped elsewhere is named in its note's own draft")
check(RecordingRules.stoppedElsewhereMessage(600).hasSuffix(". Open the note to write it.") && !RecordingRules.stoppedElsewhereMessage(600).contains("Synthetic"),
      "MH3: the stop said with no note open names no client")
check(RecordingRules.noticeToggleLabel.hasPrefix("Say: \u{201C}This session is being recorded for case notes.\u{201D}"), "ML1: the words to say are in the toggle's label (one stop)")
check(RecordingRules.quitQuestion(seconds: 2520, starting: false).title == "Stop the 42-minute recording and quit?"
      && RecordingRules.quitQuestion(seconds: 30, starting: false).title == "Stop the recording and quit?"
      && RecordingRules.quitQuestion(seconds: 0, starting: true).detail == "Nothing has been recorded yet, so nothing is kept.",
      "ML5: quitting names the recording's length, or says nothing is kept before it starts")
check(RecordingRules.callStatusLine == "Call sound isn't being recorded", "MH4: the menu bar and lock screen line names no client")
check(RecordingRules.draftTakesRecording(draftRecordingId: nil, newId: "b", otherUnsaved: { _ in true })
      && RecordingRules.draftTakesRecording(draftRecordingId: "b", newId: "b", otherUnsaved: { _ in true })
      && !RecordingRules.draftTakesRecording(draftRecordingId: "a", newId: "b", otherUnsaved: { _ in true })
      && RecordingRules.draftTakesRecording(draftRecordingId: "a", newId: "b", otherUnsaved: { _ in false }),
      "final 2: a draft keeps another unsaved recording; it takes one when it names none, the same one, or one already saved or gone")
check(RecordingRules.stoppedToRecordingsMessage(60).hasSuffix(". Open Recordings to write its note."), "final 2: the second recording waits in Recordings")
check(RecordingRules.appClosedMessage("Zoom") == "Zoom closed; recording all sound on this Mac is not started automatically.", "final 7: the chosen app closing is said plainly")
let sd = JSONDecoder(); sd.keyDecodingStrategy = .convertFromSnakeCase
let withCalls = try! sd.decode(RecordingSettings.self, from: Data(#"{"enabled":true,"spoken_notice":true,"keep_days":30,"calls":true}"#.utf8))
let noCalls = try! sd.decode(RecordingSettings.self, from: Data(#"{"enabled":true,"spoken_notice":true,"keep_days":30}"#.utf8))
check(withCalls.calls && !noCalls.calls, "me.recording.calls is read; missing (an older server) means only the room")
var waiting = meta; waiting.awaitingNote = true
let waitingJSON = try! JSONSerialization.jsonObject(with: try! enc.encode(waiting)) as! [String: Any]
var waitingOld = waitingJSON; waitingOld.removeValue(forKey: "awaitingNote")
check((try? dec.decode(RecordingMeta.self, from: JSONSerialization.data(withJSONObject: waitingJSON)))?.awaitingNote == true
      && (try? dec.decode(RecordingMeta.self, from: JSONSerialization.data(withJSONObject: waitingOld)))?.awaitingNote == nil,
      "MH3: a recording waiting for its note is remembered; older recordings still open")
'''
with tempfile.TemporaryDirectory(prefix='cms-442-') as tmp442:
    (Path(tmp442) / 'main.swift').write_text(run442)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(tmp442) / 'm'), str(Path(tmp442) / 'main.swift'), '-o', str(Path(tmp442) / 't')], check=True)
    _r442 = subprocess.run([str(Path(tmp442) / 't')], capture_output=True, text=True)
    print(_r442.stdout, end='')
    static_check(_r442.returncode == 0, '4.42.0 R8/R9/R11: the labelled merge, the request fields and the process lists run as the app runs them')

# 4.43.0: typed date and time boxes replace every date and time picker (the owner, a VoiceOver
# user, asked for them). The parse tables match the Android app's (TypedDates unit tests).
typed_swift = swift_sources['TypedDates.swift']
mac_sources = {p.name: p.read_text() for p in sorted((root / 'ios/Mac').glob('*.swift'))}
static_check(not any('DatePicker' in t for t in list(swift_sources.values()) + list(mac_sources.values())),
             '4.43.0: no DatePicker is left in the iPhone or Mac app')
static_check('struct OptionalDayField' not in app_swift and not any('OptionalDayField(' in t for t in swift_sources.values()),
             '4.43.0: the switch-and-picker OptionalDayField is gone (one box that may be left empty instead)')
box_users = {n: t for n, t in swift_sources.items() if n != 'TypedDates.swift'
             and re.search(r'\bTyped(?:DateField|TimeField|DateTimeFields)\(', t)}
# Per form (each top-level struct drawing a box), not only per file; a struct handed the form's
# TypedEntries (CustomFieldEditor) draws boxes for a form that refuses with it.
missing_safety = []
for n, t in box_users.items():
    for part in re.split(r'\n(?=struct )', t):
        if re.search(r'\bTyped(?:DateField|TimeField|DateTimeFields)\(', part) and 'let entries: TypedEntries' not in part \
                and ('TypedEntries()' not in part or '.refuses(&' not in part):
            missing_safety.append(n + ' ' + part.split('\n', 1)[0])
static_check(len(box_users) >= 23 and not missing_safety,
             '4.43.0: every form with a date or time box keeps a TypedEntries and refuses to save with it'
             + ('' if not missing_safety else ': missing in ' + ', '.join(missing_safety)))
date_field = between(typed_swift, 'struct TypedDateField: View {', '\n}\n')
time_field = between(typed_swift, 'struct TypedTimeField: View {', '\n}\n')
frame = between(typed_swift, 'private struct TypedBoxFrame<Field: View>: View {', '\n}\n')
text_field = between(typed_swift, 'private struct TypedBoxTextField: View {', '\n}\n')
token = between(typed_swift, 'final class TypedBoxToken: ObservableObject {', '\n}\n')
static_check('TypedDateRules.dateLabel(name, required: required, allowsEmpty: allowsEmpty, note: note, noteAfterFormat: noteAfterFormat)' in date_field
             and 'TypedDateRules.timeLabel(name, required: required)' in time_field
             and all(k in f for f in (date_field, time_field) for k in ('TypedBoxTextField(text: $text, focused: $focused, submit: leave)',
                                                                        '.onValueChange(of: focused) { now in if !now { leave() } }',
                                                                        'A11y.announce(message, queued: true)'))
             and all(k in text_field for k in ('TextField("", text: $text)', '.keyboardType(.numbersAndPunctuation)', '.autocorrectionDisabled()', '.onSubmit(submit)'))
             and 'prompt:' not in typed_swift
             and '.accessibilityLabel(error.map { "\\(label), \\($0)" } ?? label)' in frame and '.errorField(errorName, setsID: false, spokenLabel: label)' in frame
             and 'content.accessibilityLabel("\\(spokenLabel ?? name), \\(error)")' in edit_sheet
             and 'Text(label).font(.caption.weight(.semibold))' in frame and '.accessibilityHidden(true)      // said with the box' in frame,
             '4.43.0: each box is one text field labelled with its format, its error said with it and announced once on leaving')
# DH1: a box's report lasts as long as the box (its TypedBoxToken), never cleared when it scrolls
# away, and the bound value is loaded only on first appearing. DH2: a changed date never rewrites
# text the box could not read.
static_check('onDisappear' not in typed_swift and 'deinit' in token
             and all('@StateObject private var token = TypedBoxToken()' in f and 'if !loaded {' in f and 'token.report(entries, ' in f
                     and 'entries.report(' not in f for f in (date_field, time_field)),
             '4.43.0 DH1: a box scrolled out of view keeps its text and keeps blocking Save until it is readable or the box is gone')
static_check('case .time(let t) = TypedDateRules.readTime(text)' in time_field and 'case .unreadable: return' in date_field,
             '4.43.0 DH2: a changed date never rewrites an unreadable time (or date); the text and its report stay')
static_check('init(_ name: String, date: Binding<Date>, entries: TypedEntries, required: Bool = true' in date_field
             and 'entries: TypedEntries, required: Bool = true' in time_field
             and 'TypedDay.bound(earliest)' in date_field and 'isDateInToday' in typed_swift
             and "that time doesn't exist on that day because the clocks change. Choose another time." in typed_swift,
             '4.43.0 DM3/DM4/DL8: a date or time box is required unless told otherwise; today bounds are the site\'s today; a skipped spring-forward time is refused')
util_swift = swift_sources['UtilizationView.swift']
static_check('.modifier(ErrorFocusing(error: error, proxy: proxy, bannerID: "utilizationError", bannerFocused: $bannerFocused))' in util_swift
             and re.search(r'\.screenRefreshable \{\s*if typed\.refuses\(&error\) \{ return \}\s*await load\(\)', util_swift),
             '4.43.0 DL1: Utilization refuses a refresh with an unreadable date, and a refusal takes VoiceOver to it')
static_check('choose a valid date' not in ''.join(swift_sources.values())
             and 'note: "today to five years ahead"' in swift_sources['ATServicesView.swift']
             and 'note: "On Hold only"' in edit_sheet and 'note: "paper releases only"' in swift_sources['DocumentsToSign.swift']
             and 'note: "or a number of weeks in Repeat weekly", noteAfterFormat: true' in schedule_swift
             and 'TypedDateRules.dateLines(' in schedule_swift,
             '4.43.0 DL3/DL4/DL8: hints are inside their labels; Dates, one per line are typed dates; no stale "choose a valid date"')
# Saving safety for one form of each kind: a date (Log hours), a time (My availability) and a
# date and time (New session): the refusal comes before anything is sent.
for kind, text, struct, sig, call in (
        ('date', swift_sources['LogHoursView.swift'], 'struct LogHoursView: View {', '    private func submit() async {', 'api.call('),
        ('time', swift_sources['AccountView.swift'], 'struct AvailabilityView: View {', '    private func add() async {', 'api.call('),
        ('date and time', schedule_swift, 'struct NewSessionSheet: View {', '    private func submit() async {', 'api.call(')):
    body_ = swift_func(text[text.index(struct):], sig)
    static_check('if typed.refuses(&error) { return }' in body_ and body_.index('typed.refuses(&error)') < body_.index(call),
                 '4.43.0: a %s box holding unreadable text stops the save before anything is sent' % kind)
static_check('TypedDateField("Date", date: $date, entries: typed,' in swift_sources['LogHoursView.swift']
             and 'TypedTimeField("From", date: $from, entries: typed)' in swift_sources['AccountView.swift']
             and 'TypedDateTimeFields("Session", date: $date, entries: typed)' in schedule_swift,
             '4.43.0: those three forms hand their boxes the TypedEntries their save consults')

run443 = 'import Foundation\n' + swift_decl(typed_swift, 'enum TypedDateRules {') + '\n' + r'''
var formError: String?
var formField: String?
@MainActor func showFormError(_ message: String, in error: inout String?, field: String? = nil) { error = message; formField = field }
''' + swift_decl(typed_swift, 'final class TypedEntries {') + r'''
func check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }
typealias R = TypedDateRules
let today = R.Day(year: 2026, month: 12, day: 8)
func d(_ y: Int, _ m: Int, _ day: Int) -> R.DateReading { .day(R.Day(year: y, month: m, day: day)) }
// The shared case table (tests/typed_dates_cases.json), which the Android app's tests read too:
// every case, run as the app reads it.
func day(_ iso: Any?) -> R.Day? { (iso as? String).flatMap { R.day(iso: $0) } }
let table = try! JSONSerialization.jsonObject(with: Data(contentsOf: URL(fileURLWithPath: CommandLine.arguments[1]))) as! [String: Any]
let cases = table["cases"] as! [[String: Any]]
var dateCases = 0, timeCases = 0
for c in cases {
    let input = c["input"] as! String, want = c["expect"] as! String
    let got: String
    if (c["kind"] as! String) == "date" {
        got = R.code(R.dateOutcome(input, today: day(c["today"])!, earliest: day(c["earliest"]), latest: day(c["latest"])))
        dateCases += 1
    } else {
        got = R.code(R.readTime(input))
        timeCases += 1
    }
    let bounds = (c["earliest"].map { " from \($0)" } ?? "") + (c["latest"].map { " until \($0)" } ?? "")
    check(got == want, "\(c["kind"]!) \"\(input)\"\(bounds) is \(want)" + (got == want ? "" : " (got \(got))"))
}
check(dateCases >= 70 && timeCases >= 30, "the shared case table covers dates and times (\(dateCases) and \(timeCases) cases)")
check(R.readDate("", today: today) == .empty && R.readDate("   ", today: today) == .empty && R.readTime(" ") == .empty, "an empty box is empty")
check(R.checkDate("1/5/85", name: "Date of birth", today: today, latest: today) == .day(R.Day(year: 1985, month: 1, day: 5))
      && R.checkDate("1/5/85", name: "Due date", today: today) == .day(R.Day(year: 2085, month: 1, day: 5)),
      "Date of birth reads 1/5/85 as 1985; a box with no latest bound as 2085")
check(R.checkDate("12/9/2026", name: "Incident date", today: today, latest: today) == .problem("Incident date: must be today or earlier."),
      "a date after the latest allowed is refused, naming the field")
check(R.checkDate("12/7/2026", name: "Expected return date", today: today, earliest: today) == .problem("Expected return date: must be today or later."),
      "a date before the earliest allowed is refused")
check(R.checkDate("12/9/2026", name: "Needed until", today: today, earliest: R.Day(year: 2026, month: 12, day: 10)) == .problem("Needed until: must be 12/10/2026 or later.")
      && R.checkDate("12/9/2026", name: "Date", today: today, latest: R.Day(year: 2026, month: 12, day: 1)) == .problem("Date: must be 12/01/2026 or earlier."),
      "a bound that is not today is said as its date")
check(R.checkDate("1/1/1999", name: "Date", today: today, earliest: R.Day(year: 2000, month: 1, day: 1), latest: today)
      == .problem("Date: must be from 01/01/2000 to 12/08/2026."), "a two-sided range is said with both dates")
check(R.checkDate("2/30/2026", name: "Assessment date", today: today) == .problem("Assessment date: enter a date such as 12/08/2026."),
      "an impossible date gets the example error")
check(R.checkDate("1/1/1800", name: "Date", today: today, latest: today) == .problem("Date: enter a date such as 12/08/2026."),
      "a year outside 1900 to 2100 is a slip, whatever the range")
check(R.checkDate("", name: "Due date", today: today, allowsEmpty: true) == .empty
      && R.checkDate("", name: "Date", today: today) == .problem("Date: enter a date such as 12/08/2026."), "only a box that may be left empty may be empty")
let lines = R.dateLines("12/8 2030\n\n12/8 1430\nDec 9 2026 2:30 pm\n12/10/2026\n 1/5/27 9:15 am ", today: today)
check(lines.problem == nil && lines.lines ?? [] == ["2026-12-08 20:30", "", "2026-12-08 14:30", "2026-12-09 14:30", "2026-12-10", "2027-01-05 09:15"],
      "Dates, one per line: typed dates, each maybe with a time, go in the server's form (in 12/8 2030 the 2030 is 8:30 PM)" + (lines.problem ?? "") + "\(lines.lines ?? [])")
check(R.dateLines("12/8/2026\n12/8/2026 9", today: today).problem == "Dates: \"12/8/2026 9\" needs AM or PM after its time, for example 11/03/2026 2:30 PM."
      && R.dateLines("12/8/2026\nnext tuesday", today: today).problem == "Dates: \"next tuesday\" could not be read. Write each date as 11/03/2026, or with a time as 11/03/2026 2:30 PM."
      && R.dateLines("1/1/1800", today: today).problem != nil,
      "Dates, one per line: a line that can't be read is refused, naming it")
check(R.checkTime("2:30", name: "Start time") == .problem("Start time: add AM or PM, for example 2:30 PM."), "AM or PM is asked for, never guessed")
check(R.checkTime("later", name: "From") == .problem("From: enter a time such as 2:30 PM."), "an unreadable time gets the example error")
check(R.shown(R.Time(hour: 14, minute: 30)) == "2:30 PM" && R.shown(R.Time(hour: 0, minute: 5)) == "12:05 AM" && R.shown(R.Time(hour: 12, minute: 0)) == "12:00 PM",
      "times are shown as 2:30 PM")
check(R.shown(today) == "12/08/2026" && R.iso(today) == "2026-12-08" && R.day(iso: "2026-12-08 10:00:00") == today && R.day(iso: "2026-02-30") == nil,
      "dates are shown as MM/DD/YYYY and sent as YYYY-MM-DD")
check(R.dateLabel("Assessment date") == "Assessment date (month/day/year)"
      && R.dateLabel("Assessment date", required: true) == "Assessment date (required, month/day/year)"
      && R.dateLabel("Due date", allowsEmpty: true) == "Due date (month/day/year, leave empty for none)"
      && R.timeLabel("Start time") == "Start time (for example 2:30 PM)"
      && R.dateLabel("Last date", allowsEmpty: true, note: "or a number of weeks in Repeat weekly", noteAfterFormat: true)
         == "Last date (month/day/year, or a number of weeks in Repeat weekly, leave empty for none)"
      && R.dateLabel("Date signed", required: true, note: "paper releases only") == "Date signed (required, paper releases only, month/day/year)"
      && R.dateLabel("Expected return date", allowsEmpty: true, note: "On Hold only") == "Expected return date (On Hold only, month/day/year, leave empty for none)",
      "labels carry the format hint, and any note, inside them")
// Saving safety, as the forms use it: a box reports its unreadable text, and Save is refused
// with the form's one error naming the box, until the text is readable.
@MainActor func runSafety() {
let entries = TypedEntries()
func report(_ id: String, _ c: R.DateCheck) { if case .problem(let m) = c { entries.report(id, m, field: id) } else { entries.report(id, nil) } }
func reportTime(_ id: String, _ c: R.TimeCheck) { if case .problem(let m) = c { entries.report(id, m, field: id) } else { entries.report(id, nil) } }
report("Date", R.checkDate("13/45", name: "Date", today: today))
check(entries.refuses(&formError) && formError == "Date: enter a date such as 12/08/2026." && formField == "Date",
      "a date box holding unreadable text stops Save, naming the box")
report("Date", R.checkDate("12/1/2026", name: "Date", today: today)); formError = nil
check(!entries.refuses(&formError) && formError == nil, "once the date is readable Save goes ahead")
reportTime("From", R.checkTime("9", name: "From"))
check(entries.refuses(&formError) && formError == "From: add AM or PM, for example 2:30 PM.", "a time box holding unreadable text stops Save")
reportTime("From", R.checkTime("9 am", name: "From")); formError = nil
report("Session date", R.checkDate("12/40", name: "Session date", today: today)); reportTime("Session time", R.checkTime("2:30", name: "Session time"))
check(entries.refuses(&formError) && formError == "Session date: enter a date such as 12/08/2026.", "a date and time form names its first unreadable box")
report("Session date", R.checkDate("12/10", name: "Session date", today: today)); formError = nil
check(entries.refuses(&formError) && formError == "Session time: add AM or PM, for example 2:30 PM.", "then its time box")
reportTime("Session time", R.checkTime("2:30 pm", name: "Session time")); formError = nil
check(!entries.refuses(&formError), "with every box readable the form saves")
entries.report("reply-1", "Date of the reply: must be today or earlier.", field: "Date of the reply 1")
check(!entries.refuses(&formError, only: ["reply-2"]) && entries.refuses(&formError, only: ["reply-1"]) && formField == "Date of the reply 1",
      "a row's own save consults only its row's box")
}
MainActor.assumeIsolated { runSafety() }
'''
with tempfile.TemporaryDirectory(prefix='cms-443-') as tmp443:
    (Path(tmp443) / 'main.swift').write_text(run443)
    subprocess.run(['swiftc', '-module-cache-path', str(Path(tmp443) / 'm'), str(Path(tmp443) / 'main.swift'), '-o', str(Path(tmp443) / 't')], check=True)
    _r443 = subprocess.run([str(Path(tmp443) / 't'), str(root / 'tests/typed_dates_cases.json')], capture_output=True, text=True)
    print(_r443.stdout, end='')
    static_check(_r443.returncode == 0, '4.43.0: the typed date and time parse tables and the saving safety run as the apps run them')

# ---------------------------------------------------------------------------------------------
# 4.44.0 Mac accessibility: the Mac app with VoiceOver and the keyboard (WCAG 2.2 AA).
# On the Mac a List is a table and a NavigationLink row opens as soon as it is selected (by an
# arrow key or the VoiceOver cursor): arrowing into Clients opened the first client at once.
# Lists now select by arrowing and open only on Return, double-click or VO-Space
# (MacNavigation.swift: RoutedStack, OpeningList, OpenRow, OpenButton); the iPhone keeps its
# NavigationLinks.
src444 = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
mac444 = (root / 'ios/Mac/MacApp.swift').read_text()
nav444 = src444['MacNavigation.swift']

def blocks444(text, opener):
    """The braces-balanced body after each `opener` (e.g. 'OpeningList(Int.self) {')."""
    found, start = [], 0
    while True:
        i = text.find(opener, start)
        if i < 0:
            return found
        j = text.index('{', i + len(opener) - 1)
        depth, k = 0, j
        while True:
            if text[k] == '{':
                depth += 1
            elif text[k] == '}':
                depth -= 1
                if depth == 0:
                    break
            k += 1
        found.append(text[j:k + 1])
        start = k

opening444 = [(name, body) for name, text in src444.items()
              for body in blocks444(text, 'OpeningList(') if name != 'MacNavigation.swift']
static_check(opening444 and all('NavigationLink' not in body for _, body in opening444),
             '4.44.0: no NavigationLink inside an OpeningList (a row that opened on selection)'
             + ''.join(' [%s]' % name for name, body in opening444 if 'NavigationLink' in body))
static_check('NavigationLink(value: value) { label }' in between(nav444, 'struct OpenRow', '\n}\n')
             and 'List(selection: $selection) { content }' in nav444 and 'primaryAction: { values in if let v = values.first { router?.open(v) } }' in nav444
             and '.accessibilityAction { router.open(value) }' in nav444 and '.tag(value)' in nav444,
             '4.44.0: on the Mac an OpenRow is selected by arrowing and opened by Return, double-click or VO-Space; on the iPhone it is the NavigationLink it was')

clients444 = src444['ClientsView.swift']
list444 = between(clients444, 'struct ClientsView: View {', 'struct ClientFiltersSheet: View {')
record444 = between(clients444, 'struct ClientDetailView: View {', 'private struct ClientRecord: Decodable')
static_check('RoutedStack {\n            OpeningList(Int.self) {' in list444 and 'OpenRow(value: client.id) {' in list444
             and 'NavigationLink' not in list444 and '.valueDestination(for: Int.self) { id in' in list444
             and '.accessibilityElement(children: .combine)' in between(list444, 'OpenRow(value: client.id) {', '\n                }\n'),
             '4.44.0: Clients is an OpeningList; arrowing or VoiceOver selects a client, her record opens only when asked; a row reads "Name, Status" as one item')
static_check('#if os(macOS)\n                if filters != nil {\n                    Button { showingFilters = true }' in list444
             and '#if !os(macOS)\n                if filters != nil {' in list444,
             '4.44.0: on the Mac Filters is in the toolbar, not a list row')
static_check('.searchable(text: $search, isPresented: $searchFocused, prompt: "Search clients")' in list444
             and 'MacActions.shared.$findInClients' in list444 and '.macNewCommand("New Client"' in list444,
             '4.44.0: Command-F puts focus in the Clients search field; Command-N is New Client')
static_check('OpeningList(ClientRoute.self) {' in record444 and '.routeDestination(for: ClientRoute.self) { route in clientRouteScreen(route) }' in record444
             and 'NavigationLink' not in record444 and 'enum ClientRoute: Hashable {' in clients444
             and all('OpenRow(value: ClientRoute.%s' % k in record444 for k in ('signatures', 'scored', 'competency', 'history', 'timeline', 'track(track.id)'))
             and all('HeadedSection("%s")' % k in record444 for k in ('Contact', 'Client portal', 'Releases of information', 'Progress tools', 'Training tracks'))
             and 'HeadedSection(notesHeader)' in record444,
             '4.44.0: reading down a client record never leaves it (ClientRoute links open when asked); its section titles are headings')
note444 = between(record444, 'HeadedSection(notesHeader) {', '// The record carries the newest 50 notes')
static_check(note444.index('#if os(macOS)') < note444.index('.accessibilityElement(children: .ignore)') < note444.index('.accessibilityLabel(noteSummary(note))')
             and '#if !os(macOS)\n                        // VoiceOver: the whole note is one stop' in note444,
             '4.44.0: on the Mac a note is one element with its Edit button as a sibling, not a labelled group to interact with')

titles444 = {'ClientsView.swift': ['"Filter clients"', '"AI case summary"', '"Survey answers by phone"', '"Follow-up check"',
                                   'editNote != nil ? "Edit note"'],
             'ClientEditSheet.swift': ['existing == nil ? "New client" : "Edit client"', '"Record a tech assessment"', '"AI goal suggestions (draft)"'],
             'ScheduleView.swift': ['"New session"', '"Complete session"', '"Move session"', '"Schedule a group session"', '"Record attendance"'],
             'BookingsView.swift': ['"New booking"'], 'WaitlistView.swift': ['"Update waitlist entry"']}
form444 = between(src444['ClientEditSheet.swift'], 'struct ErrorFocusForm<Content: View>: View {', '\n}\n')
static_check('var title: String? = nil' in form444 and '#if os(macOS)\n                if let title { Section { MacSheetTitle(title) } }\n                #endif' in form444
             and all('ErrorFocusForm(inNavigationStack: true, error: error, title: ' + t in src444[f] for f, ts in titles444.items() for t in ts)
             and all('ErrorFocusForm(inNavigationStack: true, error: error) {' not in src444[f] for f in titles444),
             '4.44.0: every sheet in Clients, Schedule, Bookings and Waitlist shows and reads its name as a heading on the Mac')

search444 = src444['SearchView.swift']
static_check('enum SearchRoute: Hashable {' in search444 and 'OpeningList(SearchRoute.self) {' in search444
             and '.routeDestination(for: SearchRoute.self) { route in' in search444 and 'case .client(let id): ClientDetailView(clientId: id)' in search444
             and 'NavigationLink' not in search444 and 'HeadedSection(group.heading)' in search444
             and '.searchable(text: $query, isPresented: $fieldFocused' in search444 and 'MacActions.shared.$findInSearch' in search444,
             '4.44.0: Search results open on the Mac (clients and notes too, through SearchRoute), only when asked; focus starts in the search field')

static_check('Button("Back") { MacBack.shared.back() }\n                .keyboardShortcut("[", modifiers: .command)\n                .disabled(!ready || !back.canGoBack)' in mac444
             and 'if selection == section { MacBack.shared.toRoot() } else { selection = section }' in mac444
             and 'default: RoutedStack { stacked(section) }' in mac444 and 'NavigationStack {' not in mac444,
             '4.44.0: Go › Back is Command-[; choosing the section shown returns to its first screen; every section has a RoutedStack')
static_check('Button("Search") { MacActions.shared.request(.search) }\n                .keyboardShortcut("f", modifiers: .command)' in mac444
             and 'case .clients: MacBack.shared.toRoot(); actions.findInClients += 1' in mac444 and 'Search Clients' not in mac444,
             '4.44.0: Command-F is "Search": the Clients field on Clients, the Search section elsewhere')
static_check('.keyboardShortcut("n", modifiers: .command)' in mac444 and 'final class MacNew: ObservableObject' in mac444
             and 'CommandMenu("Recording")' in mac444 and '.keyboardShortcut("p", modifiers: [.command, .shift])' in mac444
             and 'Button("Stop Recording") { MacRecordingControl.stop(lock: lock) }' in mac444
             and 'MacRecordingControl.pauseOrResume(lock: lock)' in mac444 and 'recorder.pause()' not in mac444,
             '4.44.0: File › New is the front screen\'s add button; a Recording menu pauses, resumes and stops from the keyboard')
static_check('let section = MacSection(route)' in mac444 and 'navigation.dashboardRoute = nil' in mac444
             and '#if !os(macOS)\n            // Opened from outside the screens' in src444['DashboardView.swift'],
             '4.44.0: a reminder or the voice assistant opens its section on the Mac, never a screen pushed into the Dashboard')

dash444 = src444['DashboardView.swift']
actions444 = between(dash444, 'struct WorkflowActionsView: View {', '    private func load() async {')
static_check('RoutedStack {\n            ScrollView {' in dash444 and 'OpeningList(ActionCenterRoute.self) {' in actions444 and 'NavigationLink' not in actions444
             and 'Button { MacActions.shared.request(.section(.schedule)) } label: { dashboardRow(text) }' in dash444
             and 'NavigationLink { ScheduleView() }' in between(dash444, 'private func scheduleLink(', '\n    }\n')
             and 'Record links open the website in your browser' in actions444,
             '4.44.0: the Action center opens rows only when asked; on the Mac the Today lines go to the Schedule section (no second stack inside the Dashboard)')

refs444 = src444['ReferralsView.swift']
static_check('RoutedStack {\n            OpeningList(Int.self) {' in refs444 and 'OpenRow(value: referral.id) {' in refs444
             and 'OpenButton(value: ReferralsRoute.waitlist)' in refs444 and 'NavigationLink' not in between(refs444, 'struct ReferralsView: View {', 'private func load(announcing')
             and '.accessibilityHint(Platform.isMac ? "" : Self.counselorEmailHelp)' in refs444 and '.accessibilityHidden(!Platform.isMac)' in refs444,
             '4.44.0: Referrals is an OpeningList and its Waitlist opens on the path; on the Mac the help is read, not left in hints')
sched444 = src444['ScheduleView.swift']
static_check('RoutedStack {\n            ScrollViewReader { proxy in' in sched444 and 'OpenButton(value: ScheduleRoute.client(cid))' in sched444
             and 'NavigationLink(destination: ClientDetailView' not in sched444
             and '#if os(macOS)\n        .ignore\n        #else\n        VoiceOverRows.children' in sched444
             and all('.accessibilityAddTraits(.isHeader)' in between(sched444, k, '}') for k in ('Text("Notes to write', 'Text("Ended — awaiting', 'Text("\\(group.title) (')),
             '4.44.0: Schedule opens a record with a button in the row; on the Mac a session is one element with its buttons after it; day titles are headings')
wait444 = src444['WaitlistView.swift']
mac_wait444 = between(wait444, '    @ViewBuilder private func row(_ item: WaitlistItem) -> some View {', '#else')
static_check('Double-tap' not in mac_wait444 and 'accessibilityHint' not in mac_wait444 and 'updateButton(item)' in mac_wait444
             and '.accessibilityElement(children: .ignore)' in mac_wait444,
             '4.44.0: on the Mac a waitlist entry is one element with Update after it, and no "Double-tap" hint')
_keys444 = set(re.findall(r'onMac\("(\w+)"\)', dash444)) | set(re.findall(r'SectionLink\("(\w+)"\)', dash444))
_valid444 = set(re.findall(r'\.(\w+)', between(mac444, 'let all: [MacSection] = [', ']')))
static_check(len(_keys444) >= 25 and _keys444 <= _valid444 and 'NavigationLink {' not in between(dash444, 'var body: some View {\n        // 4.44.0: a RoutedStack', '.valueDestination(for: Int.self)')
             .replace('NavigationLink { ScheduleView() }', ''),
             '4.44.0: on the Mac each Dashboard link to a tool opens its sidebar section (a valid MacSection key), never a push without the path %s' % sorted(_keys444 - _valid444))
_picker444 = between(src444['BookingsView.swift'], 'struct NewRecordClientPicker: View {', 'private func load() async {')
static_check('#if os(macOS)\n        Button { choosing = true } label:' in _picker444 and 'MacSheetTitle("Choose: \\(title)")' in _picker444,
             '4.44.0: on the Mac the client picker row is a button that opens the list in a sheet, not a link row that opens on selection')

# 4.44.0 Mac accessibility: TOOLS (the tool screens). Builder TOOLS's checks; NAV's block, when
# it is added, starts "4.44.0 Mac accessibility" above these.
tools444 = {n: swift_sources[n] for n in (
    'AIToolsView.swift', 'ATServicesView.swift', 'AccommodationsView.swift', 'AgreementsView.swift', 'ComplianceView.swift',
    'ContractsView.swift', 'CompetencyView.swift', 'CounselorsView.swift', 'DataQualityView.swift', 'DocReviewView.swift',
    'DocumentsAndHomework.swift', 'EvalReportView.swift', 'FollowupsView.swift', 'IncidentsView.swift', 'InvoicesView.swift',
    'KnowledgeView.swift', 'LettersView.swift', 'LogHoursView.swift', 'PipelineView.swift', 'PortalRequestsView.swift',
    'ProcurementView.swift', 'ProgramsView.swift', 'ScoredAssessmentsView.swift', 'TasksView.swift', 'TrainingView.swift',
    'UploadDocumentSheet.swift', 'UtilizationView.swift', 'AuthorizationsView.swift', 'Parity437.swift', 'SessionNotes.swift')}


def _ifdef_at444(text, pos):
    """The `#if` line whose block holds `pos`, or '' outside any (innermost, #else flips it)."""
    stack = []
    for m in re.finditer(r'^\s*(#if [^\n]*|#else|#endif)', text[:pos], re.M):
        tok = m.group(1)
        if tok.startswith('#if'):
            stack.append(tok.strip())
        elif tok == '#else' and stack:
            top = stack.pop()
            stack.append('#if !(' + top[4:] + ')')
        elif tok == '#endif' and stack:
            stack.pop()
    return stack[-1] if stack else ''


# Lists whose rows were NavigationLinks open a row only when asked on the Mac: an OpeningList of
# the screen's route, OpenRow rows, and one navigationDestination for that route on the List.
_routes444 = [('AIToolsView.swift', 'AIToolRoute'), ('ATServicesView.swift', 'ATModule'), ('ATServicesView.swift', 'ATRoute'),
              ('AccommodationsView.swift', 'WorksiteRoute'), ('AgreementsView.swift', 'AgreementRoute'),
              ('ComplianceView.swift', 'ComplianceRoute'), ('ContractsView.swift', 'ContractRoute'),
              ('DataQualityView.swift', 'ClientCheckRoute'), ('DocReviewView.swift', 'DocReviewRoute'),
              ('KnowledgeView.swift', 'KnowledgeRoute'), ('PipelineView.swift', 'PipelineRoute'),
              ('ProcurementView.swift', 'DeviceRoute'), ('ProgramsView.swift', 'CohortRoute'),
              ('ScoredAssessmentsView.swift', 'ScoredRoute'), ('TrainingView.swift', 'TrainingRoute')]
static_check(all('OpeningList(%s.self) {' % r in tools444[f] and '.routeDestination(for: %s.self) { ' % r in tools444[f]
                 and ('OpenRow(value: %s' % r in tools444[f] or (r == 'ATModule' and 'OpenRow(value: module) {' in tools444[f]))
                 for f, r in _routes444),
             '4.44.0: every tool list whose rows opened a screen is an OpeningList with OpenRow rows and one destination for its route')
# The NavigationLinks left are inside a Form (button-like on the Mac) or the iPhone's own branch.
_links444 = [(f, m.start()) for f, t in tools444.items() for m in re.finditer(r'NavigationLink[ ({]', t)]
_allowed444 = ('NavigationLink("Recommendation report")', 'NavigationLink("Read your signed copy")',
               'NavigationLink { AuthorizationReviewView(')
static_check(all(tools444[f][p:p + 60].startswith(_allowed444) or (f == 'InvoicesView.swift' and _ifdef_at444(tools444[f], p) == '#if !(os(macOS))')
                 for f, p in _links444)
             and len(_links444) == 5,
             '4.44.0: no List row in the tool screens is a NavigationLink on the Mac (the few left are in a Form, or the iPhone\'s invoice rows)')
static_check(not any(re.search(r'(?<!Headed)Section\("', t) for t in tools444.values())
             and all('HeadedSection("%s")' % h in tools444[f] for f, h in (('IncidentsView.swift', 'What happened (required)'),
                                                                        ('ScoredAssessmentsView.swift', 'History'), ('ProcurementView.swift', 'Quotes'),
                                                                        ('FollowupsView.swift', 'Upcoming'), ('ATServicesView.swift', 'Related records')))
             and '.accessibilityAddTraits(.isHeader).accessibilityFocused($dueHeaderFocused)' in tools444['FollowupsView.swift']
             and 'Text("Students (\\(d.members.count))").accessibilityAddTraits(.isHeader)' in tools444['ProgramsView.swift'],
             '4.44.0: the tool screens\' section titles are headings on the Mac too (HeadedSection, or the heading trait)')

# Long text: one LongTextBox, a TextEditor on both (coordinator decision: a multi-line field on
# the Mac lets Return save the sheet mid-paragraph; Control-Tab leaves a text view).
_long444 = between(tools444['AIToolsView.swift'], 'struct LongTextBox: View {', '\n}\n')
static_check(not any('TextEditor(' in t for n, t in swift_sources.items() if n != 'AIToolsView.swift')
             and tools444['AIToolsView.swift'].count('TextEditor(') == 1
             and 'TextEditor(text: $text).frame(minHeight: minHeight)' in _long444
             and 'TextField(' not in _long444 and '#if' not in _long444
             and sum(t.count('LongTextBox(') for t in tools444.values()) == 10,
             '4.44.0: every long text box is a LongTextBox, a TextEditor on the iPhone and the Mac (Return never saves the sheet mid-paragraph)')

# Rows with buttons: on the Mac the words are one item and the buttons the next items, never a
# labelled group around them; on the iPhone each row is still one stop with its rotor actions.
_rowfiles444 = ('IncidentsView.swift', 'FollowupsView.swift', 'PortalRequestsView.swift', 'DocumentsAndHomework.swift',
                'ProcurementView.swift', 'ProgramsView.swift')
static_check(all(_ifdef_at444(tools444[f], m.start()) == '#if !os(macOS)'
                 for f in _rowfiles444 for m in re.finditer(r'\.accessibilityElement\(children: VoiceOverRows\.children\)', tools444[f]))
             and all(re.search(r'#if os\(macOS\)\s*(//[^\n]*\n\s*)*\.accessibility(Element\(children: \.ignore\)|Label\(|Focused\()', tools444[f])
                     for f in _rowfiles444)
             and '.accessibilityElement(children: RowSummary.children)' in tools444['TasksView.swift']
             and re.search(r'enum RowSummary \{.*?#if os\(macOS\)\s*\.ignore\s*#else\s*VoiceOverRows\.children\s*#endif', tools444['AIToolsView.swift'], re.S),
             '4.44.0: on the Mac a tool row\'s words are one item with its buttons beside it (Incidents, Follow-ups, Client requests, Homework, Quotes, Cohort students, Tasks)')
_inv444 = between(tools444['InvoicesView.swift'], '    private func invoiceRow(_ inv: InvoiceItem) -> some View {', '\n    }\n')
static_check(_ifdef_at444(_inv444, _inv444.index('OpenButton(value: InvoiceRoute.document(inv.id, number: inv.invoiceNumber))')) == '#if os(macOS)'
             and '.accessibilityLabel("Open invoice \\(inv.invoiceNumber), \\(invoiceAmountLine(inv)), \\(invoiceStatusLine(inv))")' in _inv444
             and 'OpenButton(value: InvoiceRoute.client(inv.clientId))' in _inv444
             and '.routeDestination(for: InvoiceRoute.self) { route in' in tools444['InvoicesView.swift'],
             '4.44.0: on the Mac each invoice is one row, its summary then Open client record, Open invoice (with amount and status) and Mark submitted')
static_check('if let router { router.open(route); return }' in tools444['TasksView.swift'] and '.routeDestination(for: TaskRoute.self)' in tools444['TasksView.swift']
             and not any(re.search(r'EnvironmentObject[^\n]*StackRouter', t) for t in tools444.values())
             and 'OpenButton(value: PortalRoute.client(r.clientId))' in tools444['PortalRequestsView.swift']
             and 'OpenRow(value: DocReviewRoute.note(client: item.clientId, note: item.noteId))' in tools444['DocReviewView.swift'],
             '4.44.0: on the Mac Tasks, Client requests and Documentation review open a client on the section\'s path, so Go > Back returns')

# Sheets: the Mac has no title bar, so each sheet's form draws its name (its navigationTitle's words).
_untitled444 = [f for f, t in tools444.items()
                if re.search(r'NavigationStack \{\s*(//[^\n]*\n\s*)*ErrorFocusForm\(inNavigationStack: true, error: error\) \{', t)]
static_check(not _untitled444
             and 'ErrorFocusForm(inNavigationStack: true, error: error, title: "Report incident")' in tools444['IncidentsView.swift']
             and 'ErrorFocusForm(inNavigationStack: true, error: error, title: existing == nil ? "Add task" : "Edit task")' in tools444['TasksView.swift']
             and 'Section { MacSheetTitle("Record follow-up") }' in tools444['FollowupsView.swift']
             and 'MacSheetTitle("Case note")' in tools444['SessionNotes.swift']
             and 'title: id > 0 ? (credential["name"] as? String ?? "Credential") : "Add a credential")' in tools444['TrainingView.swift'],
             '4.44.0: every tool sheet shows and says its name at the top on the Mac %s' % _untitled444)

# ---------------------------------------------------------------------------------------------
# 4.44.0 Mac accessibility: SHELL (the window shell, lock, sign-in, rows, Alerts, Messages,
# Equipment, tracks, Account, recording, the voice assistant). Builder SHELL's checks.
sh444 = {p.name: p.read_text() for p in sorted((root / 'ios/Sources').glob('*.swift'))}
lock444 = (root / 'ios/Mac/MacAppLock.swift').read_text()
rec444 = (root / 'ios/Mac/MacRecording.swift').read_text()
root444 = between(sh444['CaseManagementApp.swift'], 'struct RootView: View {', '.onAppear {')
cover444 = between(lock444, 'struct MacLockCover<Content: View>: View {', '\n}\n')

# The lock keeps the signed-in window (4.41.0's guarantees hold: nothing of it drawn, read, hit,
# focused or titled while locked; sheets, alerts and panels still closed, and never shown again).
static_check(all(m in cover444 for m in ('.opacity(covered ? 0 : 1)', '.accessibilityHidden(covered)', '.allowsHitTesting(!covered)',
                                         '.disabled(covered)', 'MacLockedView(lock: lock)', 'Color(nsColor: .windowBackgroundColor).ignoresSafeArea()'))
             and cover444.index('content\n') < cover444.index('if covered {')
             and 'MacMainView().id(api.userId).id(lock.closedWindows)' in root444 and 'MainTabs().id(api.userId)' in root444,
             '4.44.0: the Mac window stays built under the lock, invisible, hidden from VoiceOver, disabled and not hit; the lock screen is opaque above it')
_put444 = between(lock444, 'private func putAwayOtherWindows() {', '\n    }\n')
static_check('if let parent = window.sheetParent { parent.endSheet(window) }' in _put444 and 'window.orderOut(nil)' in _put444
             and 'if window.identifier != ReauthPresenter.windowID { closedOne = true }' in _put444 and 'if closedOne { closedWindows += 1 }' in _put444
             and 'window.identifier = Self.windowID' in lock444,
             '4.44.0: a lock still closes every sheet, alert and panel; one that closed any builds the window afresh, so SwiftUI cannot show it again')
static_check("main.observe(\\.title" in lock444 and 'guard locked, window.title != appDisplayName else { return }' in lock444
             and 'window.title = appDisplayName' in lock444 and 'titleObservation?.invalidate()' in between(lock444, 'private func releaseTitle()', '\n    }\n')
             and 'holdTitle()' in between(lock444, 'private func refresh() {', '\n    }\n'),
             '4.44.0: while locked the window title (Window menu, Dock menu, VoiceOver) stays the app\'s name, whatever the screen underneath sets')
static_check('focusBeforeLock = responder' in lock444 and 'main.makeFirstResponder(responder)' in lock444,
             '4.44.0: after the unlock, what had the keyboard focus has it again')

# Rows: on the Mac the words are one item and the buttons the items beside them.
helpers444 = sh444['AccessibilityHelpers.swift']
static_check('func onPhoneRow<V: View>(@ViewBuilder _ apply: (Self) -> V) -> some View {\n        #if os(macOS)\n        self\n        #else\n        apply(self)'
             in helpers444 and 'self.accessibilityElement(children: .ignore).accessibilityLabel(label)' in between(helpers444, 'func macRowSummary(', '\n    }\n'),
             '4.44.0: onPhoneRow keeps the iPhone row as it was; macRowSummary makes a Mac row\'s words one item')
_shellrows444 = ('EquipmentView.swift', 'TrackDetailView.swift', 'DocumentsToSign.swift', 'AccountView.swift')
_bare444 = [(f, sh444[f][:m.start()].count('\n') + 1) for f in _shellrows444
            for m in re.finditer(r'\.accessibilityElement\(children: VoiceOverRows\.children\)', sh444[f])
            if '.onPhoneRow {' not in sh444[f][max(0, m.start() - 120):m.start()]]
static_check(not _bare444 and sum(sh444[f].count('.onPhoneRow {') for f in _shellrows444) == 10
             and sum(sh444[f].count('.macRowSummary(') for f in _shellrows444) >= 8,
             '4.44.0: Equipment, tracks, Documents to sign and Account rows are no labelled groups on the Mac %s' % _bare444)
alerts444 = between(sh444['NotificationsView.swift'], '@ViewBuilder private func row(_ item: AlertItem) -> some View {', '\n    }\n')
_macalert444 = alerts444[alerts444.index('#if os(macOS)'):alerts444.index('#else')]
static_check('Label("Mark as read", systemImage: "checkmark.circle")' in _macalert444 and 'VoiceOverRows' not in _macalert444
             and 'Opens in your browser' in _macalert444 and 'accessibilityHint' not in _macalert444
             and 'case .schedule?: MacActions.shared.request(.section(.schedule)); return' in sh444['NotificationsView.swift'],
             '4.44.0: on the Mac an alert is its own button with a visible Mark as read beside it; Schedule and Referrals open their sections')

# Lists that opened a screen on selection: an OpeningList with OpenRow rows (or OpenButton in a row).
msgs444 = sh444['MessagesView.swift']
equip444 = sh444['EquipmentView.swift']
track444 = sh444['TrackDetailView.swift']
static_check(msgs444.count('OpeningList(MessageRoute.self) {') == 2 and msgs444.count('.routeDestination(for: MessageRoute.self) { route in') == 2
             and 'NavigationLink' not in msgs444 and 'RoutedStack {\n            OpeningList(MessageRoute.self) {' in msgs444
             and '.onMac { $0.keyboardShortcut(.return, modifiers: .command) }' in msgs444 and 'Command-Return sends' in msgs444,
             '4.44.0: Messages and Message a client open a conversation only when asked on the Mac; Command-Return sends')
static_check('RoutedStack {\n            ScrollViewReader { proxy in\n                OpeningList(EquipmentRoute.self) {' in equip444
             and 'OpenRow(value: EquipmentRoute.reservations)' in equip444 and 'OpenButton(value: EquipmentRoute.detail(item.id, item.name))' in equip444
             and '.routeDestination(for: EquipmentRoute.self) { route in' in equip444
             and 'NavigationLink' not in equip444 and 'OpenButton(value: EquipmentReuseRoute.intake)' in equip444
             and '.routeDestination(for: EquipmentReuseRoute.self) { _ in ATReuseModuleView() }' in equip444,
             '4.44.0: Equipment is an OpeningList (Reservations a row, Service & details a button in each item); reuse intake is on the path too')
static_check('OpeningList(TrackRoute.self) {' in track444 and 'OpenRow(value: TrackRoute.amendment(track.id))' in track444
             and 'OpenButton(value: TrackRoute.goalHistory(goal.id, goal.specificGoal))' in track444
             and '.routeDestination(for: TrackRoute.self) { route in' in track444
             and 'NavigationLink { AmendmentView' not in track444 and 'NavigationLink { GoalHistoryView' not in track444,
             '4.44.0: a track\'s burn-down opens only when asked on the Mac, and a goal\'s History is a button, through the client\'s stack')
_mine444 = ('EquipmentView.swift', 'TrackDetailView.swift', 'DocumentsToSign.swift', 'MessagesView.swift', 'NotificationsView.swift',
            'AccountView.swift', 'SignatureView.swift', 'SessionRecording.swift', 'VoiceAssistant.swift', 'LoginView.swift')
static_check(not any(re.search(r'(?<!Headed)Section\("', sh444[f]) for f in _mine444)
             and not [f for f in _mine444 if re.search(r'NavigationStack \{\s*(//[^\n]*\n\s*)*ErrorFocusForm\(inNavigationStack: true, error: error\) \{', sh444[f])]
             and 'MacSheetTitle("Message a client")' in msgs444 and 'MacSheetTitle("Choose a document")' in msgs444
             and 'MacSheetTitle("Client signature")' in sh444['SignatureView.swift'] and 'MacSheetTitle("Voice assistant")' in sh444['VoiceAssistant.swift']
             and 'MacSheetTitle("Report preview")' in track444 and 'title: "Loan out")' in equip444,
             '4.44.0: the shell\'s sheets say their names at the top on the Mac, and their section titles are headings')

# Sign in from the keyboard.
login444 = sh444['LoginView.swift']
static_check(login444.count('.onMac { $0.keyboardShortcut(.defaultAction) }') == 2 and '.onMac { $0.onSubmit { submitLogin() } }' in login444
             and '.onMac { $0.onSubmit { submitCode() } }' in login444 and 'firstFieldFocused = .password' in login444
             and 'guard !busy, codeDigits.count == 6 else { return }' in login444,
             '4.44.0: on the Mac Return in the password signs in and in the code verifies; Continue and Verify are the default buttons')

# Recording: one API for every menu; Space plays the recording.
ctl444 = between(rec444, '@MainActor enum MacRecordingControl {', '\n}\n')
static_check('static func pauseOrResume(lock: AppLock?)' in ctl444 and 'static func stop(lock: AppLock?)' in ctl444
             and 'static func canPauseOrResume(lock: AppLock?) -> Bool' in ctl444 and 'static var pauseOrResumeTitle: String' in ctl444
             and 'NotificationCenter.default.post(name: .macRecordingStoppedOnLock, object: nil)' in ctl444
             and '.keyboardShortcut(.space, modifiers: [])' in sh444['SessionRecording.swift'],
             '4.44.0: Pause, Resume and Stop go through MacRecordingControl (menu bar, Recording menu); Space plays or pauses a recording')

# The voice assistant on the Mac.
voice444 = sh444['VoiceAssistant.swift']
static_check('NSSound(named: pendingConfirm != nil ? "Pop" : "Tink")?.play()' in voice444
             and 'let fallback = min(60, 2.5 + Double(text.count) / 12)' in voice444 and 'let fallback = min(180, 6 + Double(text.count) / 4)' in voice444
             and '$0.keyboardShortcut("m", modifiers: [.command, .shift])' in voice444
             and voice444.count('Platform.pointerWords(') == 13
             and all('pointerWords(' in line or line.strip().startswith(('//', '+ "'))
                     for line in voice444.split('\n') if re.search(r'"[^"]*\b[Tt]ap (the|Open|Done|to)\b', line)),
             '4.44.0: the Mac assistant cues listening with a sound, waits a reply\'s length for VoiceOver, has Command-Shift-M, and says click, not tap')
with tempfile.TemporaryDirectory(prefix='cms-444-') as tmp444:
    _pw444 = swift_func(sh444['PlatformCompat.swift'], 'static func pointerWords(_ text: String) -> String {')
    (Path(tmp444) / 'main.swift').write_text(
        'import Foundation\nfunc check(_ ok: Bool, _ label: String) { if !ok { print("FAIL: " + label); exit(1) }; print("PASS: " + label) }\n'
        + 'enum Platform {\n    ' + _pw444 + '\n}\n'
        + 'check(Platform.pointerWords("Tap the microphone and speak after the tap.") == "Click the microphone and speak after the click.", "tap is click")\n'
        + 'check(Platform.pointerWords("Double-tap for details, tapping twice.") == "Choose for details, clicking twice.", "double-tap is choose")\n'
        + 'check(Platform.pointerWords("Tape and taps") == "Tape and clicks", "only whole words")\n')
    subprocess.run(['swiftc', '-module-cache-path', str(Path(tmp444) / 'm'), str(Path(tmp444) / 'main.swift'), '-o', str(Path(tmp444) / 't')], check=True)
    _r444 = subprocess.run([str(Path(tmp444) / 't')], capture_output=True, text=True)
    print(_r444.stdout, end='')
    static_check(_r444.returncode == 0, '4.44.0: Platform.pointerWords says click and choose on the Mac')

# Hints that the Mac may never read; an error never silent.
static_check('Draw the signature here with the trackpad or mouse' in sh444['SignatureView.swift']
             and '.onMac { $0.accessibilityLabel(title + ", opens in your browser") }' in sh444['AccountView.swift']
             and 'MacAccessibility.announce(message, priority: .low)' not in between(sh444['CaseManagementApp.swift'], '@MainActor func claimFormErrorFocus(', '\n}\n')
             and 'macFocusIsOnError' not in sh444['CaseManagementApp.swift'],
             '4.44.0: the signature pad, web links and disabled buttons say on the Mac what the iPhone left in hints; an error is said once (no second announcement on the Mac)')

# Review fixes: the iPhone keeps its closure links; the Mac routes never mix with closure pushes; the lock.
_mn = (root / 'ios/Sources/MacNavigation.swift').read_text()
static_check('func routeDestination<' in _mn and 'routes.has(V.self)' in _mn and 'NavigationLink { routes.screen(for: value) }' in _mn,
             '4.44.0: on the iPhone OpenRow and OpenButton are closure links, as before 4.44.0')
_src444 = {f.name: f.read_text() for f in (root / 'ios/Sources').glob('*.swift')}
_new_value_dest = [n for n, t in _src444.items() if n != 'MacNavigation.swift'
                   and re.search(r'\.navigationDestination\(for: (?!Int\.self)\w+\.self\)', t)]
static_check(not _new_value_dest, '4.44.0: every new route type uses routeDestination (iPhone closure links): ' + ', '.join(_new_value_dest))
static_check('OpenButton(value: AgreementRoute.signedCopy(sid))' in _src444['AgreementsView.swift']
             and 'OpenButton(value: WorksiteRoute.report(' in _src444['AccommodationsView.swift']
             and 'OpenButton(value: VoiceSearchRoute(query: q))' in _src444['VoiceAssistant.swift'],
             '4.44.0: on the Mac a screen opened from a routed screen is a route too, so Back closes only it')
_lk = (root / 'ios/Mac/MacAppLock.swift').read_text()
static_check('MacMainWindow.shared.sheetBegan = {' in _lk and 'self?.sheetBegan?()' in _lk
             and _lk.index('holdTitle()\n            putAwayOtherWindows()') > 0
             and 'lock.handedOver || lock.locked ? .hidden : .automatic' in (root / 'ios/Mac/MacApp.swift').read_text(),
             '4.44.0: a sheet opened while locked is put away, the toolbar is hidden and the title kept for the unlock')

# 4.44.1 Mac accessibility: found with the real Mac app and its accessibility tree (static).
_nav4441 = _src444['MacNavigation.swift']
_all4441 = {n: t for n, t in swift_sources.items() if n != 'MacNavigation.swift'}
static_check('private struct RoutedDestination<V: Hashable, D: View>: ViewModifier' in _nav4441
             and 'destination(value).environment(\\.stackRouter, router)' in _nav4441
             and 'self[StackRouterKey.self] ?? FrontRouter.current' in _nav4441
             and 'FrontRouter.current = routers.last?.router' in _nav4441
             and not [n for n, t in _all4441.items() if '.navigationDestination(' in t]
             and 'destination().environment(\\.stackRouter, router)' in _nav4441
             and sum(t.count('.pushedDestination(isPresented:') for t in _all4441.values()) == 10
             and sum(t.count('.valueDestination(for: Int.self)') for t in _all4441.values()) == 4,
             '4.44.1: a pushed screen (the client record) is handed its stack\'s router, so its rows are not links that open when VoiceOver selects them')
static_check('func sectionLoad<ID: Equatable>(id: ID' in _nav4441
             and 'running?.cancel()\n            let mine = Task { @MainActor in await load() }' in _nav4441
             and not [n for n, t in _all4441.items() if '.task(id: reloadToken)' in t]
             and swift_sources['DocumentsAndHomework.swift'].count('.sectionLoad(id: reloadToken) { await load() }') == 2
             and '.sectionLoad(id: reloadToken) { await load() }' in swift_sources['ClientEditSheet.swift'],
             '4.44.1: a client\'s Documents, Homework and Assessments load even when their row is below the window')
_rec4441 = swift_sources['ClientsView.swift']
static_check('struct ScopedForEach<Item: Identifiable, Row: View>: View' in _nav4441
             and 'rows = items.map { Scoped(id: "\\(scope)-\\($0.id)", item: $0) }' in _nav4441
             and 'ScopedForEach("document", documents)' in swift_sources['DocumentsAndHomework.swift']
             and 'ScopedForEach("homework", ' in swift_sources['DocumentsAndHomework.swift']
             and 'ScopedForEach("assessment", assessments)' in swift_sources['ClientEditSheet.swift']
             and all(('ScopedForEach("%s", ' % s) in _rec4441 for s in ('release', 'track', 'note', 'client'))
             and all(('ScopedForEach("%s", ' % s) in swift_sources['TrackDetailView.swift'] for s in ('note', 'goal', 'expense', 'hours'))
             and not re.search(r'(?<![A-Za-z])ForEach\((documents|homework|assessments|shownNotes|detail\.tracks|detail\.releases|trackNotes|goals|expenses|workLogs)[,)]', ''.join(_all4441.values())),
             '4.44.1: rows of different kinds in one Mac list keep their own identity (a document is not read as the note with the same number)')
